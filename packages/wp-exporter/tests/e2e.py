"""The migration plugin in a WordPress of its own (run-wp.sh starts it, and runs this on Windows).

docs/design/classic-theme-import.md §5.1, §7. With Playwright's Chromium, in a profile of its own that is
thrown away, against the WordPress at --base only (any other request is refused and listed):
  - an administrator runs the export on the screen (Tools → WebGenEngine へエクスポート) and downloads the
    zip; WGE's check (check-export.mjs, wp-export-core.mjs) takes it whole, and its files are taken out
    for WGE's import check of the WXR files (run-wp.sh does that);
  - each page measured with the section marks measures the same as without them, but for the marks;
  - the marks are only written for the frame's address the screen got (an administrator's, its cookie):
    not at the measuring's former address (?wge_measure=1 and a nonce, any nonce), not for a visitor;
  - who may not export (a visitor, an editor, a role with "export" but not "manage_options") reaches
    neither the screen, its requests, the download nor the marks, with the administrator's nonce or with
    their own (the test's mu-plugin gives it); a request without the nonce, or a GET, is refused;
  - no nonce and no measuring address is anywhere in the zip (page links carry the address's query on),
    not even where a site's script wrote the addresses into words, labels or links, percent-encoded or in
    base64 (the review's second round);
  - the frame's address is for one request, with nothing of the nonce; a measured page is
    written with nothing of the measuring's arguments left in the request, as a visitor's from before
    init, and not to be cached;
  - the job's files on a server that does not read .htaccess, or does not run PHP, give nothing in the
    clear;
  - (--phase cleanup) the frame's cookie not sent back: no page measured; a file planted in a finished
    job: the download refused.
  - the review's third round: the screen gets the frame's address from the server, with no nonce in it
    (also as a site's script reads it from the screen); the measuring's former address measures nothing;
    a page is measured from its head to its end, and not at all when another plugin sets the user on
    the way (--phase cleanup too); the screen's nonce, copied by a site's script, does not reach the zip.
  - the review's fourth round: the page's two metas carry the values the screen was given for the frame
    in their places (metas a post carries, or the server's moved out of their places, do not make a page
    measured, --phase cleanup); a measured page's request
    carries none of the signed-in user's cookies (a plugin that reads the log-in cookie finds no one); a
    job gives a bounded number of frames.
  - the review's fifth round: a page whose head a plugin closes early in wp_head (an element of the body
    at priority -100) is still measured: the start meta comes first (--phase cleanup).
  - --phase wge (--seed <seed.json>): the export WGE's import is tried with (wge-import.sh), from the site
    with the test plugin's own words and links off: Contact Form 7's block put by the block editor, an ACF
    item saved again through its edit screen, the requests' times and memory, the pages measured drawn as
    a visitor sees them (out/originals/). Writes out/export.zip and out/results-wge.json.

Usage: python -B -P e2e.py --base http://127.0.0.1:8792 --secrets <secrets.json> --out <folder> --mode latest
(-B: Python writes no bytecode beside the tests.)
Writes <folder>/results.json and <folder>/export.zip; exits 1 when something failed.
"""

import argparse
import base64
import json
import os
import re
import subprocess
import sys
import time
from pathlib import Path
from urllib.parse import parse_qsl, unquote, urlencode, urljoin, urlsplit, urlunsplit

from playwright.sync_api import sync_playwright

HERE = Path(__file__).resolve().parent


def launch(p):
    """Playwright's Chromium; another build on disk when WGE_TEST_CHROMIUM names its executable (when the
    one this Playwright pins is not installed), passed on from WSL with WSLENV."""
    exe = os.environ.get('WGE_TEST_CHROMIUM', '')
    return p.chromium.launch(executable_path=exe) if exe else p.chromium.launch()


def strip_marks(node):
    """A box without its marks, and its links without the measuring's query (page links carry it on);
    without what the test's mu-plugin writes of the page's own address either (it differs)."""
    node = {k: v for k, v in node.items() if k != 'marks'}
    href = node.get('attrs', {}).get('href')
    if href and '?' in href:
        parts = urlsplit(href)
        query = urlencode([(k, v) for k, v in parse_qsl(parts.query, keep_blank_values=True) if k not in ('wge_measure', 'wge_nomarks', '_wpnonce', 'wge_frame')])
        node['attrs'] = dict(node['attrs'], href=urlunsplit(parts._replace(query=query)))
    if 'kids' in node:
        node['kids'] = [strip_marks(k) for k in node['kids'] if not re.search(r'wge-test-(js|early)', k.get('cls') or '')]
    return node


def variants(s, depth=0):
    """A string as it is, percent-decoded again and again, without its white space (base64 cut by line
    breaks), and its base64 runs (at each of the 4 places a run can start) and hex runs decoded, three
    levels down (a site's script can write an address in any of these)."""
    out = [s]
    cur = s
    for _ in range(8):
        nxt = unquote(cur)
        if nxt == cur:
            break
        out.append(nxt)
        cur = nxt
    out += [re.sub(r'\s+', '', v) for v in list(out) if re.search(r'\s', v)]
    if depth < 3:
        for v in list(out):
            for m in re.finditer(r'[A-Za-z0-9+/_-]{16,}={0,2}', v):
                run = m.group(0).replace('-', '+').replace('_', '/').rstrip('=')
                for skip in range(4):
                    t = run[skip:]
                    t = t[:-1] if len(t) % 4 == 1 else t + '=' * (-len(t) % 4)
                    try:
                        d = base64.b64decode(t).decode('latin-1')
                    except ValueError:
                        continue
                    out += variants(d, depth + 1)
            for m in re.finditer(r'[0-9a-fA-F]{32,}', v):
                h = m.group(0)[: len(m.group(0)) // 2 * 2]
                for skip in (0, 1):
                    try:
                        out += variants(bytes.fromhex(h[skip:len(h) - skip]).decode('latin-1'), depth + 1)
                    except ValueError:
                        continue
    return out


def hidden_in(text, needles):
    """Which of the needles a string carries, in any of its variants."""
    found = set()
    for v in variants(text):
        found.update(w for w in needles if w and w in v)
    return found


def strings_of(v):
    """Every string of a JSON value (its keys too)."""
    if isinstance(v, str):
        yield v
    elif isinstance(v, dict):
        for k, x in v.items():
            yield k
            yield from strings_of(x)
    elif isinstance(v, list):
        for x in v:
            yield from strings_of(x)


def marks_of(node, out=None):
    out = [] if out is None else out
    out.extend(m['mark'] for m in node.get('marks', []))
    for k in node.get('kids', []):
        marks_of(k, out)
    return out


MEASURE_BOTH = """async () => {
  const config = JSON.parse(document.getElementById('wge-exporter-config').textContent);
  const { measure } = await import(new URL('../wp-content/plugins/wge-exporter/assets/classic-measure.js', config.ajax).href);
  const post = async (fields) => {
    const body = new FormData();
    body.append('action', 'wge_exporter');
    body.append('nonce', config.nonce);
    for (const [k, v] of Object.entries(fields)) body.append(k, v);
    const r = await fetch(config.ajax, { method: 'POST', body, credentials: 'same-origin' });
    return (await r.json()).data;
  };
  const pages = {};
  for (const kind of ['front', 'single', 'page', 'list']) pages[kind] = document.getElementById(`wge-page-${kind}`).options[0].value;
  const started = await post({ do: 'start', pages: JSON.stringify(pages) });
  const load = (src, t) => new Promise((resolve) => {
    const frame = document.createElement('iframe');
    frame.style.cssText = `width:${t.width}px;height:${t.height}px;border:0`;
    frame.addEventListener('load', async () => {
      await new Promise((r) => setTimeout(r, 500));
      const box = measure(frame.contentDocument, { page: t.page, url: t.url, viewport: t.width, height: t.height });
      frame.remove();
      resolve(box);
    }, { once: true });
    frame.src = src;
    document.body.append(frame);
  });
  // The frame's address, as the screen gets it: from the server, one page at a time (the review's third
  // round); a plugin without that is asked at its targets' measuring address (how the tests ran on the
  // code before).
  const frameOf = async (t) => {
    const got = await post({ do: 'frame', job: started.job, page: t.page });
    return got && typeof got.url === 'string' ? got.url : t.measure;
  };
  const out = [];
  for (const t of started.targets) {
    const marked = await load(await frameOf(t), t);
    const bare = await load(`${await frameOf(t)}&wge_nomarks=1`, t);
    out.push({ key: `${t.page}-${t.width}`, marked, bare });
  }
  await post({ do: 'cancel', job: started.job });
  return { out, url: started.targets[0].url, nonce: config.nonce };
}"""

# The measured pages (1280px, or only the first) as the server writes them, asked for as the screen asks
# for them: a job started, the frame's address got (as frameOf above), then the page itself. Returns, for
# each, the address the screen got, where the page was, its status, its Cache-Control and its HTML.
RAW_PAGES = """async (onlyFirst) => {
  const config = JSON.parse(document.getElementById('wge-exporter-config').textContent);
  const post = async (fields) => {
    const body = new FormData();
    body.append('action', 'wge_exporter');
    body.append('nonce', config.nonce);
    for (const [k, v] of Object.entries(fields)) body.append(k, v);
    const r = await fetch(config.ajax, { method: 'POST', body, credentials: 'same-origin' });
    return (await r.json()).data;
  };
  const pages = {};
  for (const kind of ['front', 'single', 'page', 'list']) pages[kind] = document.getElementById(`wge-page-${kind}`).options[0].value;
  const started = await post({ do: 'start', pages: JSON.stringify(pages) });
  const out = [];
  for (const t of started.targets) {
    if (t.width !== 1280) continue;
    const got = await post({ do: 'frame', job: started.job, page: t.page });
    const given = got && typeof got.url === 'string' ? got.url : t.measure;
    const r = await fetch(given, { credentials: 'same-origin' });
    out.push({ page: t.page, url: t.url, given, head: String(got?.head ?? ''), end: String(got?.end ?? ''), at: r.url, status: r.status, cache: r.headers.get('cache-control') || '', html: await r.text() });
    if (onlyFirst) break;
  }
  await post({ do: 'cancel', job: started.job });
  return out;
}"""

START = """async () => {
  const config = JSON.parse(document.getElementById('wge-exporter-config').textContent);
  const body = new FormData();
  body.append('action', 'wge_exporter');
  body.append('nonce', config.nonce);
  body.append('do', 'start');
  const pages = {};
  for (const kind of ['front', 'single', 'page', 'list']) pages[kind] = document.getElementById(`wge-page-${kind}`).options[0].value;
  body.append('pages', JSON.stringify(pages));
  const r = await fetch(config.ajax, { method: 'POST', body, credentials: 'same-origin' });
  return (await r.json()).data;
}"""


def is_measured(html, head, end):
    """Whether the server wrote the page in measuring, from its start to its end: its two metas, with the
    values the screen was given for this frame (the review's fourth round), the first in the head, the
    second after it."""
    if not head or not end:
        return False
    parts = html.split('</head>', 1)
    return len(parts) == 2 and f'<meta name="wge-measure" content="{head}"' in parts[0] and f'<meta name="wge-measure-end" content="{end}"' in parts[1]


def login(page, base, user, password):
    page.goto(f'{base}/wp-login.php')
    page.fill('#user_login', user)
    page.fill('#user_pass', password)
    page.click('#wp-submit')
    page.wait_for_load_state('load')


CF7_BLOCK = """async ([id, hash, title]) => {
  const ready = () => window.wp?.data && window.wp?.blocks?.getBlockType?.('contact-form-7/contact-form-selector');
  for (let i = 0; i < 120 && !ready(); i++) await new Promise((r) => setTimeout(r, 500));
  const type = window.wp.blocks.getBlockType('contact-form-7/contact-form-selector');
  if (!type) return { error: 'no block type contact-form-7/contact-form-selector' };
  const defs = type.attributes;
  const attrs = {};
  if ('id' in defs) attrs.id = id;
  if ('hash' in defs) attrs.hash = hash;
  if ('title' in defs) attrs.title = title;
  window.wp.data.dispatch('core/block-editor').insertBlocks(window.wp.blocks.createBlock('contact-form-7/contact-form-selector', attrs));
  await window.wp.data.dispatch('core/editor').savePost();
  for (let i = 0; i < 120 && (window.wp.data.select('core/editor').isSavingPost() || window.wp.data.select('core/edit-post').isSavingMetaBoxes()); i++) await new Promise((r) => setTimeout(r, 500));
  return { attributes: Object.fromEntries(Object.entries(defs).map(([k, v]) => [k, { type: v.type ?? null, default: v.default ?? null }])), given: attrs };
}"""

SAVE_AGAIN = """async () => {
  for (let i = 0; i < 120 && !(window.wp?.data?.select('core/editor')?.getCurrentPostId?.()); i++) await new Promise((r) => setTimeout(r, 500));
  await new Promise((r) => setTimeout(r, 1500));
  const boxes = window.wp.data.select('core/edit-post').hasMetaBoxes?.() ?? null;
  await window.wp.data.dispatch('core/editor').savePost();
  for (let i = 0; i < 120 && (window.wp.data.select('core/editor').isSavingPost() || window.wp.data.select('core/edit-post').isSavingMetaBoxes()); i++) await new Promise((r) => setTimeout(r, 500));
  return { metaBoxes: boxes };
}"""


def wge_phase(a, base):
    """The export WGE's import is tried with (wge-import.sh), from a quiet site (the test plugin's own words
    and links off): Contact Form 7's block put in a page with the block editor, an ACF item saved again
    through its edit screen, the export through the screen with its requests' times and memory recorded,
    and the WordPress pages measured, drawn as a visitor sees them at 1280px and 375px (originals/)."""
    import zipfile
    secrets = json.loads(Path(a.secrets).read_text(encoding='utf-8'))
    seed = json.loads(Path(a.seed).read_text(encoding='utf-8')) if a.seed else {}
    out = Path(a.out)
    (out / 'originals').mkdir(parents=True, exist_ok=True)
    ajax = f'{base}/wp-admin/admin-ajax.php'
    failures = []
    results = {'mode': a.mode, 'phase': 'wge', 'outside': []}

    def check(ok, what):
        if not ok:
            failures.append(what)

    def keep_in(context):
        context.set_default_timeout(120000)
        context.set_default_navigation_timeout(120000)

        def route(r):
            if r.request.url == base or r.request.url.startswith(base + '/'):
                r.continue_()
            else:
                results['outside'].append(r.request.url)
                r.abort()
        context.route('**/*', route)

    with sync_playwright() as p:
        browser = launch(p)
        admin = browser.new_context(viewport={'width': 1400, 'height': 1000}, accept_downloads=True)
        keep_in(admin)
        page = admin.new_page()
        login(page, base, secrets['user'], secrets['password'])
        test = lambda **form: admin.request.post(ajax, form={'action': 'wge_test', **form}).json()
        test(do='quiet', on='1')
        # The large site's run (run-wp.sh latest <more posts>) is for the export's times and memory alone.
        small = int(seed.get('more') or 0) == 0
        results['more'] = int(seed.get('more') or 0)

        # Contact Form 7's block, put by the block editor (its own save writes the markup).
        if small and seed.get('inquiry') and seed.get('formAll'):
            page.goto(f'{base}/wp-admin/post.php?post={seed["inquiry"]}&action=edit')
            put = page.evaluate(CF7_BLOCK, [seed['formAll'], seed.get('formAllHash', ''), '全部の欄のフォーム'])
            saved = test(do='content', id=str(seed['inquiry']))['content'] or ''
            results['cf7_block'] = {**put, 'saved': saved}
            check('<!-- wp:contact-form-7/contact-form-selector' in saved, f'the block editor saved the form\'s block: {json.dumps(put, ensure_ascii=False)[:300]} {saved[-400:]}')

        # An ACF item saved again through its edit screen: its values as the screen writes them.
        if small and seed.get('products'):
            pid = seed['products'][0]
            before = test(do='meta', id=str(pid))['meta']
            page.goto(f'{base}/wp-admin/post.php?post={pid}&action=edit')
            again = page.evaluate(SAVE_AGAIN)
            after = test(do='meta', id=str(pid))['meta']
            results['acf_saved'] = {'metaBoxes': again.get('metaBoxes'), 'before': before, 'after': after,
                                    'changed': {k: [before.get(k), after.get(k)] for k in sorted(set(before) | set(after)) if before.get(k) != after.get(k)}}
            check(again.get('metaBoxes') is not False and len(after) >= len(before), f'the item saved again through its edit screen: {json.dumps(results["acf_saved"], ensure_ascii=False)[:400]}')

        # The export through the screen, its requests recorded.
        test(do='record', on='1')
        steps = []

        def finished(req):
            if req.url == ajax and req.method == 'POST' and 'name="do"\r\n\r\nstep' in (req.post_data or ''):
                t = req.timing
                steps.append(round(t['responseEnd'] - t['requestStart']) if t['responseEnd'] > 0 else -1)
        page.on('requestfinished', finished)
        page.goto(f'{base}/wp-admin/tools.php?page=wge-exporter')
        started = time.time()
        page.click('#wge-start')
        page.wait_for_function("!document.getElementById('wge-result').hidden || document.getElementById('wge-progress').textContent.startsWith('エクスポートできませんでした')", timeout=20 * 60 * 1000)
        results['seconds'] = round(time.time() - started, 1)
        results['steps_ms'] = steps
        progress = page.inner_text('#wge-progress')
        check(not progress.startswith('エクスポートできませんでした'), f'the export: {progress}')
        zip_path = out / 'export.zip'
        if not progress.startswith('エクスポートできませんでした'):
            with page.expect_download() as d:
                page.click('#wge-download button')
            d.value.save_as(zip_path)
        results['requests'] = test(do='requests')['requests']
        test(do='record', on='')
        reqs = results['requests']
        results['request_most'] = {
            'ms': max((r['ms'] for r in reqs if r['do'] != 'download'), default=0),
            'download_ms': max((r['ms'] for r in reqs if r['do'] == 'download'), default=0),
            'peak_mb': round(max((r['peak'] for r in reqs), default=0) / 1048576, 1),
            'memory_limit': sorted({r['memory'] for r in reqs}),
            'max_execution_time': sorted({r['time'] for r in reqs}),
            'count': len(reqs),
        }

        # The pages measured, as a visitor sees them (the originals to set beside the converted ones).
        if small and zip_path.exists():
            with zipfile.ZipFile(zip_path) as z:
                manifest = json.loads(z.read('manifest.json'))
            results['measured'] = [{k: m.get(k) for k in ('page', 'width', 'ok', 'url')} for m in manifest.get('measured', [])]
            visitor = browser.new_context()
            keep_in(visitor)
            shot = visitor.new_page()
            for m in manifest.get('measured', []):
                if not m.get('url'):
                    continue
                shot.set_viewport_size({'width': int(m['width']), 'height': 812 if int(m['width']) < 600 else 800})
                shot.goto(m['url'])
                shot.wait_for_load_state('load')
                shot.evaluate('document.fonts ? document.fonts.ready.then(() => true) : true')
                shot.wait_for_timeout(500)
                shot.screenshot(path=str(out / 'originals' / f'{m["page"]}-{m["width"]}.png'), full_page=True)
            visitor.close()
        test(do='quiet', on='')
        browser.close()

    results['outside'] = sorted(set(results['outside']))
    results['failures'] = failures
    (out / 'results-wge.json').write_text(json.dumps(results, ensure_ascii=False, indent=1), encoding='utf-8')
    print(json.dumps({k: results.get(k) for k in ('seconds', 'request_most', 'failures')}, ensure_ascii=False, indent=1))
    return 1 if failures else 0


def cleanup_phase(a, base):
    """No job folder is left after an export that failed or a tab closed in the middle; opening the screen
    removes an old job and schedules the clean-up again (run-wp.sh made the old job, unscheduled WP-Cron and
    checks those two after this)."""
    secrets = json.loads(Path(a.secrets).read_text(encoding='utf-8'))
    out = Path(a.out)
    ajax = f'{base}/wp-admin/admin-ajax.php'
    failures = []
    results = {'mode': a.mode, 'phase': 'cleanup'}

    def check(ok, what):
        if not ok:
            failures.append(what)

    with sync_playwright() as p:
        browser = launch(p)
        admin = browser.new_context(viewport={'width': 1400, 'height': 1000})
        admin.set_default_timeout(120000)
        admin.set_default_navigation_timeout(120000)
        # Only what goes elsewhere is routed (and stopped): a request of a closing tab that is routed can be
        # dropped with the tab (the cancel's beacon), which is not what is tested here.
        admin.route(lambda u: not u.startswith(base + '/'), lambda r: r.abort())
        page = admin.new_page()
        login(page, base, secrets['user'], secrets['password'])
        jobs = lambda: admin.request.post(ajax, form={'action': 'wge_test', 'do': 'jobs'}).json()['jobs']
        screen = f'{base}/wp-admin/tools.php?page=wge-exporter'

        # An export that fails on the server (a WXR file with more items than it was given).
        page.goto(screen)
        admin.request.post(ajax, form={'action': 'wge_test', 'do': 'break', 'on': '1'})
        page.click('#wge-start')
        page.wait_for_function("document.getElementById('wge-progress').textContent.startsWith('エクスポートできませんでした') || !document.getElementById('wge-result').hidden", timeout=10 * 60 * 1000)
        results['failed_with'] = page.inner_text('#wge-progress')
        check(results['failed_with'].startswith('エクスポートできませんでした'), f'the broken export failed: {results["failed_with"]}')
        page.wait_for_timeout(2000)
        results['after_failure'] = jobs()
        check(results['after_failure'] == 0, f'job folders after a failed export: {results["after_failure"]}')
        admin.request.post(ajax, form={'action': 'wge_test', 'do': 'break', 'on': ''})

        def done(tab):
            tab.wait_for_function("document.getElementById('wge-progress').textContent.startsWith('エクスポートできませんでした') || !document.getElementById('wge-result').hidden", timeout=10 * 60 * 1000)
            return tab.inner_text('#wge-result') if tab.is_visible('#wge-result') else tab.inner_text('#wge-progress')

        # The review's second round: the frame's cookie not sent back (the mu-plugin drops it when asked):
        # no page is measured, as the administrator or otherwise, and the screen says so.
        admin.request.post(ajax, form={'action': 'wge_test', 'do': 'dropcookie', 'on': '1'})
        page.goto(screen)
        page.click('#wge-start')
        said = done(page)
        results['without_cookie'] = said.count('測定できませんでした')
        check(results['without_cookie'] == 8, f'pages measured without the frame\'s cookie (8 must fail): {said[:300]}')
        admin.request.post(ajax, form={'action': 'wge_test', 'do': 'dropcookie', 'on': ''})

        # The review's third round: another plugin that sets the user on template_redirect ("late"), or
        # while the posts are written and none again after ("midway"): no page is measured, and the
        # screen says so.
        results['user_set_again'] = {}
        for how in ('late', 'midway'):
            admin.request.post(ajax, form={'action': 'wge_test', 'do': 'userback', 'how': how})
            page.goto(screen)
            page.click('#wge-start')
            said = done(page)
            results['user_set_again'][how] = said.count('測定できませんでした')
            check(results['user_set_again'][how] == 8, f'pages measured while another plugin sets the user ({how}; 8 must fail): {said[:300]}')
        # The review's fourth round: the same "late" plugin, while every post carries the two metas of a
        # measured page (as an editor may write them): still no page is measured.
        admin.request.post(ajax, form={'action': 'wge_test', 'do': 'userback', 'how': 'late'})
        admin.request.post(ajax, form={'action': 'wge_test', 'do': 'postmetas', 'on': '1'})
        page.goto(screen)
        page.click('#wge-start')
        said = done(page)
        results['user_set_again']['late, metas in posts'] = said.count('測定できませんでした')
        check(results['user_set_again']['late, metas in posts'] == 8, f'pages measured while another plugin sets the user and the posts carry the metas (8 must fail): {said[:300]}')
        admin.request.post(ajax, form={'action': 'wge_test', 'do': 'postmetas', 'on': ''})
        admin.request.post(ajax, form={'action': 'wge_test', 'do': 'userback', 'how': ''})
        # The review's fourth round: the server's own metas, with the frame's values, out of their places
        # (the mu-plugin moves the first into the body, or the last into the head): not measured. Only the
        # front page (two widths), to keep the run short.
        results['metas_moved'] = {}
        for how in ('start', 'end'):
            admin.request.post(ajax, form={'action': 'wge_test', 'do': 'movemetas', 'how': how})
            page.goto(screen)
            for kind in ('single', 'page', 'list'):
                page.select_option(f'#wge-page-{kind}', 'none')
            page.click('#wge-start')
            said = done(page)
            results['metas_moved'][how] = said.count('測定できませんでした')
            check(results['metas_moved'][how] == 2, f'front pages measured with the {how} meta out of its place (2 must fail): {said[:300]}')
        admin.request.post(ajax, form={'action': 'wge_test', 'do': 'movemetas', 'how': ''})
        # The review's fifth round: a plugin that prints an element of the body in wp_head at -100 (the
        # parser closes the head there): the start meta comes before it, and the front pages are measured.
        admin.request.post(ajax, form={'action': 'wge_test', 'do': 'headdiv', 'on': '1'})
        page.goto(screen)
        for kind in ('single', 'page', 'list'):
            page.select_option(f'#wge-page-{kind}', 'none')
        page.click('#wge-start')
        said = done(page)
        results['head_div'] = {'ready': '準備ができました' in said, 'not_measured': said.count('測定できませんでした')}
        check(results['head_div'] == {'ready': True, 'not_measured': 0}, f'front pages with a div printed in the head at -100 (both must be measured): {said[:300]}')
        admin.request.post(ajax, form={'action': 'wge_test', 'do': 'headdiv', 'on': ''})

        # A file put in the finished job as the plugin never writes one: the download refuses the job (a
        # page that says so) rather than leaving the file out of the zip.
        page.goto(screen)
        page.click('#wge-start')
        done(page)
        planted = admin.request.post(ajax, form={'action': 'wge_test', 'do': 'plant'}).json().get('planted', [])
        got = {'download': False}
        page.once('download', lambda d: got.__setitem__('download', True))
        try:
            with page.expect_navigation(timeout=30000):
                page.click('#wge-download button')
            said = page.inner_text('body')
        except Exception:  # noqa: BLE001 - a download is no navigation: the wait runs out
            said = ''
        results['tampered'] = {'planted': planted, 'download': got['download'], 'said': said[:200]}
        check(len(planted) == 1 and not got['download'] and 'zip ファイルを作成できませんでした' in said, f'a download of a job with a planted file: {results["tampered"]}')

        def measuring(tab):
            tab.goto(screen)
            tab.click('#wge-start')
            tab.wait_for_function("document.getElementById('wge-progress').textContent.startsWith('ページを測定しています')")

        def settled():
            # The cancel is a beacon: it may come a little after the screen is gone.
            n = jobs()
            for _ in range(20):
                if n == 0:
                    break
                page.wait_for_timeout(500)
                n = jobs()
            return n

        # The screen left for another page while the pages are measured (pagehide: the cancel's beacon).
        tab = admin.new_page()
        measuring(tab)
        tab.goto(f'{base}/wp-admin/')
        results['after_leave'] = settled()
        check(results['after_leave'] == 0, f'job folders after the screen was left: {results["after_leave"]}')
        tab.close()

        # The tab closed while the pages are measured: the same beacon, from a tab the tests' browser is
        # closing, which it did not always send (WordPress 6.0 on PHP's own server: the server never saw
        # it). Recorded, not a failure: what is left goes within the hour (the clean-up).
        tab = admin.new_page()
        measuring(tab)
        tab.close(run_before_unload=True)
        results['after_close'] = settled()
        browser.close()

    results['failures'] = failures
    (out / 'results-cleanup.json').write_text(json.dumps(results, ensure_ascii=False, indent=1), encoding='utf-8')
    print(json.dumps(results, ensure_ascii=False, indent=1))
    return 1 if failures else 0


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--base', required=True)
    ap.add_argument('--secrets', required=True)
    ap.add_argument('--out', required=True)
    ap.add_argument('--mode', default='latest')
    ap.add_argument('--alt', default='')
    ap.add_argument('--phase', default='main')
    ap.add_argument('--seed', default='')
    a = ap.parse_args()
    base = a.base.rstrip('/')
    alt = a.alt.rstrip('/')
    if a.phase == 'cleanup':
        return cleanup_phase(a, base)
    if a.phase == 'wge':
        return wge_phase(a, base)
    secrets = json.loads(Path(a.secrets).read_text(encoding='utf-8'))
    out = Path(a.out)
    out.mkdir(parents=True, exist_ok=True)
    failures = []
    results = {'mode': a.mode}
    outside = []
    ajax = f'{base}/wp-admin/admin-ajax.php'

    def check(ok, what):
        if not ok:
            failures.append(what)

    def guard(context):
        # A WordPress of many posts, in Docker on a busy machine, can be slow to answer.
        context.set_default_timeout(120000)
        context.set_default_navigation_timeout(120000)

        def route(r):
            url = r.request.url
            if url == base or url.startswith(base + '/') or (alt and url.startswith(alt + '/')):
                r.continue_()
            else:
                outside.append(url)
                r.abort()
        context.route('**/*', route)

    with sync_playwright() as p:
        browser = launch(p)

        # ---------------------------------------------- the export, by an administrator
        admin = browser.new_context(viewport={'width': 1400, 'height': 1000}, accept_downloads=True)
        guard(admin)
        page = admin.new_page()
        steps = []

        def finished(req):
            if req.url == ajax and req.method == 'POST' and 'name="do"\r\n\r\nstep' in (req.post_data or ''):
                t = req.timing
                steps.append(round(t['responseEnd'] - t['requestStart']) if t['responseEnd'] > 0 else -1)
        page.on('requestfinished', finished)
        login(page, base, secrets['user'], secrets['password'])
        page.goto(f'{base}/wp-admin/tools.php?page=wge-exporter')
        text = page.inner_text('.wge-exporter')
        check('コメントを書いた人のメールアドレスと IP アドレス、作成者のメールアドレスが含まれます' in text, 'the screen says what personal data the zip has')
        check('WebGenEngine は、コメントと、メールアドレス・IP アドレスをインポートしません' in text, 'the screen says WGE does not take them in')
        check('画像などのメディアのファイルは zip に含まれません' in text, 'the screen says the media files are not in the zip')
        started = time.time()
        page.click('#wge-start')
        page.wait_for_function("!document.getElementById('wge-result').hidden || document.getElementById('wge-progress').textContent.startsWith('エクスポートできませんでした')", timeout=20 * 60 * 1000)
        results['seconds'] = round(time.time() - started, 1)
        results['steps_ms'] = steps
        progress = page.inner_text('#wge-progress')
        exported = not progress.startswith('エクスポートできませんでした')
        check(exported, f'the export: {progress}')
        zip_path = out / 'export.zip'
        # The job's files, asked for by a visitor at their addresses on a server that does not read
        # .htaccess (PHP runs there), and at /raw/ (the same files served without PHP, as a server that
        # does not run PHP in wp-content would), while the zip is ready and not yet downloaded (the
        # temporary folder is wp-content/). What is given must hold nothing of the export in the clear.
        if alt and exported:
            files = admin.request.post(ajax, form={'action': 'wge_test', 'do': 'files'}).json()
            results['temp_base'] = files['base']
            check(len(files['urls']) > 0, f'the jobs are under the site ({files["base"]}), so their addresses can be asked for')
            pre = browser.new_context()
            guard(pre)
            clear = (b'@example.com', b'<rss', b'<?xml', b'"version"', b'"format"', b'"step"', b'"files"', b'"body"', b'"items"', b'"menus"', b'"areas"', b'"pages"', b'"home"')
            exposed = []
            asked = 0
            for u in files['urls']:
                path = u[len(base):]
                for where in (alt + path, alt + '/raw/' + path.split('/wp-content/', 1)[-1]):
                    asked += 1
                    r = pre.request.get(where, max_redirects=0)
                    body = r.body()
                    if r.status == 200 and any(w in body for w in clear):
                        exposed.append(f'{where[len(alt):]}: {len(body)} bytes')
            results['direct'] = {'asked': asked, 'exposed': exposed}
            check(exposed == [], f'what a server without .htaccess, or without PHP, gives of the job\'s files in the clear: {exposed[:8]}')
            pre.close()
        if exported:
            results['result_text'] = page.inner_text('#wge-result')
            with page.expect_download() as d:
                page.click('#wge-download button')
            d.value.save_as(zip_path)
            results['zip_name'] = d.value.suggested_filename
            check(results['zip_name'].startswith('wge-export-') and results['zip_name'].endswith('.zip'), f'the zip\'s name: {results["zip_name"]}')
            proc = subprocess.run(['node', str(HERE / 'check-export.mjs'), str(zip_path), str(out / 'extracted')], capture_output=True, text=True, encoding='utf-8')
            try:
                summary = json.loads(proc.stdout)
            except ValueError:
                summary = {'ok': False, 'why': proc.stdout + proc.stderr}
            results['check'] = summary
            check(summary.get('ok') is True, f'WGE\'s check of the zip: {summary.get("code")} {summary.get("why")} {summary.get("refused")}')
            # No nonce of the administrator's (the measuring's, in any encoding, or another), no measuring
            # address, no setting kept for something else than showing, anywhere in the zip; and in the
            # measured pages, nothing of the signed-in administrator (log-out and admin addresses).
            own = admin.request.post(ajax, form={'action': 'wge_test_nonces'}).json()
            anywhere = (b'_wpnonce', b'wge_measure', own['measure'].encode(), b'WGE-TEST-THEME-MOD-SECRET', b'WGE-TEST-WIDGET-SECRET')
            in_pages = (b'security=', b'my_nonce', b'wp-login.php', b'/wp-admin/')
            leaks = []
            kept_link = False
            script_ran = False
            for f in (out / 'extracted').rglob('*'):
                if f.is_file():
                    data = f.read_bytes()
                    name = str(f.relative_to(out / 'extracted')).replace('\\', '/')
                    leaks += [f'{name}: {w.decode()}' for w in anywhere if w in data]
                    if name.startswith('pages/'):
                        leaks += [f'{name}: {w.decode()}' for w in in_pages if w in data]
                        kept_link = kept_link or b'wge_fav=1' in data
                        script_ran = script_ran or (b'here-share-b64' in data and b'frame-share-1' in data and b'screen-frame-share-1' in data and b'screen-nonce-share-1' in data)
                        # Any string of the page (words, labels, every attribute), decoded every way the
                        # site's script writes them (the mu-plugin): neither the measuring's nonce nor the
                        # screen's.
                        hidden = set()
                        for s in strings_of(json.loads(data)):
                            hidden |= hidden_in(s, ('wge_measure', '_wpnonce', own['measure'], own['exporter']))
                        leaks += [f'{name}: {w} (decoded)' for w in sorted(hidden)]
            check(leaks == [], f'nonces, admin addresses or settings not for showing in the zip: {leaks[:12]}')
            check(script_ran, 'the test\'s site script ran in the measured pages (its copies of the page\'s, the frame\'s, the screen\'s frame\'s address and of the screen\'s nonce are there)')
            # The review's third round: the address of the screen's own iframe, as a site's script reads it
            # from the screen, has no nonce.
            src = page.evaluate("() => localStorage.getItem('wge_test_frame_src')") or ''
            results['screen_frame_src'] = re.sub(r'=[0-9a-f]{10,}', '=…', src)
            check(src != '' and 'wge_frame=' in src and '_wpnonce' not in src and 'wge_measure' not in src, f'the screen\'s iframe src, as a site\'s script reads it: {results["screen_frame_src"]}')
            # The link with arguments named like nonces is kept, without them (mu-plugin, "favourite").
            check(kept_link, 'a link of this site with nonce-like arguments is kept without them')
            # The server's side alone, before the screen's clean(): a measured page is written as a visitor
            # sees it (none of the links the mu-plugin writes for a signed-in user) and without the
            # measuring's arguments (a list's page links carry the address's query on). The links the
            # mu-plugin keeps from before the plugin takes the arguments out are left aside.
            # The review's second round: the frame is sent on to an address without the nonce (so that the
            # page's own address, which its scripts read, has none); the server holds nothing of the
            # measuring's arguments when it writes the page (any value of the request: REDIRECT_QUERY_STRING,
            # the cookie's header...); the user is a visitor before init already; the page is not to be
            # kept by any cache. The review's third round: the screen gets the frame's address from the
            # server with nothing of a nonce in it, and the page is measured from its head to its end.
            raw_bad = []
            for one in page.evaluate(RAW_PAGES, False):
                html = re.sub(r'<p class="wge-test-early">.*?</p>', '', one['html'], flags=re.S)
                html = re.sub(r'<div class="wge-test-js".*?</div>', '', html, flags=re.S)
                raw_bad += [f'{one["page"]}: {w}' for w in ('wge-test-links', 'wge-test-server-args', 'wge-test-early-user', 'wge-test-cache-missing', 'wge-test-user-at-footer', 'wge-test-cookie-user', 'wge-test-login-cookie', 'wge_measure', '_wpnonce', own['measure'], 'wpadminbar') if w in html]
                raw_bad += [f'{one["page"]}: {x}' for x in re.findall(r'<p class="wge-test-(?:server-args|early-user|cache-missing|user-at-footer|cookie-user|login-cookie)">(.*?)</p>', one['html'])]
                if '<!-- wge:' not in html or not is_measured(html, one['head'], one['end']):
                    raw_bad.append(f'{one["page"]}: not measured from its head to its end (marks, and the metas wge-measure in the head and wge-measure-end after it, with this frame\'s values)')
                for label, address in (('the address the screen got', one['given']), ('the frame\'s address', one['at'])):
                    if own['measure'] in address or 'wge_measure' in address or '_wpnonce' in address:
                        raw_bad.append(f'{one["page"]}: {label} has the nonce ({re.sub(r"=[0-9a-f]{10,}", "=…", address)})')
                if 'no-store' not in one['cache'] or 'private' not in one['cache']:
                    raw_bad.append(f'{one["page"]}: Cache-Control {one["cache"]}')
            results['raw_pages_bad'] = raw_bad
            check(raw_bad == [], f'a measured page as the server writes it (before the screen\'s clean()): {raw_bad[:16]}')
            # The frame's address is the server's, for one request: given with an HttpOnly cookie in the
            # answer to the screen's request (admin-ajax, its nonce); asked again, or with a mark the server
            # did not give, it is refused to the administrator (never measured as them), and is an ordinary
            # page to a visitor. The measuring's former address (?wge_measure=1 and a nonce) measures nothing.
            u = summary['measured'][0]['url']
            u = u + ('&' if '?' in u else '?')
            frame_bad = []
            started = page.evaluate(START)
            got = admin.request.post(ajax, form={'action': 'wge_exporter', 'nonce': own['exporter'], 'do': 'frame', 'job': started['job'], 'page': 'front'})
            given = (got.json().get('data') or {}) if got.status == 200 else {}
            to = given.get('url', '')
            cookie = ' '.join(h['value'] for h in got.headers_array if h['name'].lower() == 'set-cookie')
            if not to or 'wge_frame=' not in to or '_wpnonce' in to or 'wge_measure' in to or 'HttpOnly' not in cookie:
                frame_bad.append(f'the frame\'s address from the server: {got.status} {to[:80]} {re.sub(r"=[0-9a-f]{20,}", "=…", cookie)[:120]}')
            else:
                once = admin.request.get(to, max_redirects=0)
                if once.status != 200 or not is_measured(once.text(), given.get('head', ''), given.get('end', '')):
                    frame_bad.append(f'the frame\'s address, the first time: {once.status}')
                again = admin.request.get(to, max_redirects=0)
                if again.status != 403 or '<!-- wge:' in again.text() or 'wpadminbar' in again.text():
                    frame_bad.append(f'the frame\'s address, again: {again.status}')
            r = admin.request.post(ajax, form={'action': 'wge_exporter', 'nonce': own['exporter'], 'do': 'frame', 'job': started['job'], 'page': 'nothing'})
            if r.status == 200:
                frame_bad.append('a frame for a page the job did not choose: 200')
            # The review's fourth round: a job gives a bounded number of frames (its pages, widths, a few
            # times each), not as many as it is asked for.
            allowed = len(started['targets']) * 3
            more = sum(1 for _ in range(allowed + 6) if admin.request.post(ajax, form={'action': 'wge_exporter', 'nonce': own['exporter'], 'do': 'frame', 'job': started['job'], 'page': 'front'}).status == 200)
            results['frames_given'] = {'allowed': allowed, 'asked': allowed + 6, 'given': more + 1}
            if more + 1 > allowed:
                frame_bad.append(f'frames given to one job: {more + 1} of {allowed + 7} asked (at most {allowed})')
            admin.request.post(ajax, form={'action': 'wge_exporter', 'nonce': own['exporter'], 'do': 'cancel', 'job': started['job']})
            former = admin.request.get(u + 'wge_measure=1&_wpnonce=' + own['measure'], max_redirects=0)
            if former.status != 200 or '<!-- wge:' in former.text() or '<meta name="wge-measure"' in former.text():
                frame_bad.append(f'the measuring\'s former address: {former.status} {former.headers.get("location", "")[:60]}')
            bogus = admin.request.get(u + 'wge_frame=0123456789abcdef', max_redirects=0)
            if bogus.status != 403 or '<!-- wge:' in bogus.text():
                frame_bad.append(f'a frame\'s address the server did not give, to the administrator: {bogus.status}')
            stranger = browser.new_context()
            guard(stranger)
            r = stranger.request.get(u + 'wge_frame=0123456789abcdef', max_redirects=0)
            if r.status != 200 or '<!-- wge:' in r.text():
                frame_bad.append(f'a frame\'s address the server did not give, to a visitor: {r.status}')
            stranger.close()
            results['frame_bad'] = frame_bad
            check(frame_bad == [], f'the frame\'s address: {frame_bad}')
            # A menu item whose address is of a scheme that runs (seed.php) is written without it.
            menus = json.loads((out / 'extracted' / 'site' / 'menus.json').read_text(encoding='utf-8'))
            scripted = [it for m in menus.get('menus', []) for it in m.get('items', []) if it.get('title') == 'スクリプト']
            check(len(scripted) == 1 and scripted[0].get('url') == '', f'a menu item of javascript: is written without its address: {scripted}')
            if summary.get('ok'):
                measured = {f'{m["page"]}-{m["width"]}': m for m in summary['measured']}
                check(all(m['ok'] for m in measured.values()), f'every page measured: {measured}')
                check(len(summary['wxr']) >= 2, f'the content split: {summary["wxr"]}')
                marks = summary['marks']
                for key, want in (('front-1280', ['logo', 'menu primary', 'content', 'sidebar footer-1', 'widget block-3', 'menu footer']),
                                  ('single-1280', ['content', 'sidebar sidebar-1', 'widget text-2', 'widget recent-posts-2']),
                                  ('list-1280', ['excerpt'])):
                    check(all(w in marks.get(key, []) for w in want), f'{key}: marks {marks.get(key)}, wanted {want}')
                # (min-plugins: WordPress 6.0 and PHP 7.4 with the plugins' older versions, run-wp.sh's WGE_TEST_MIN_PLUGINS.)
                if a.mode in ('latest', 'min-plugins'):
                    check(summary['plugins'] == {'yoast': True, 'aioseo': False, 'cf7': True, 'acf': True}, f'the plugins\' data: {summary["plugins"]}')
                    check('お問い合わせ' in (summary['forms'] or []), f'the forms: {summary["forms"]}')
                    check('商品の情報' in (summary['groups'] or []), f'the field groups: {summary["groups"]}')

        # ---------------------------------------------- the marks: what they change, and who gets them
        both = page.evaluate(MEASURE_BOTH)
        for one in both['out']:
            check(json.dumps(strip_marks(one['marked']['body'])) == json.dumps(strip_marks(one['bare']['body'])), f'{one["key"]}: the page measures otherwise without its marks')
            check(len(marks_of(one['marked']['body'])) > 0 and marks_of(one['bare']['body']) == [], f'{one["key"]}: marks with, none without')
        results['marks_compared'] = len(both['out'])
        admin_own = admin.request.post(ajax, form={'action': 'wge_test_nonces'}).json()
        front = page.evaluate(RAW_PAGES, True)[0]
        check('<!-- wge:content -->' in front['html'] and 'id="wpadminbar"' not in front['html'], 'the screen\'s request: marks, no admin bar')
        plain = admin.request.get(both['url']).text()
        check('<!-- wge:' not in plain and 'id="wpadminbar"' in plain, 'an administrator\'s ordinary request: no marks (and the admin bar)')
        measuring_url = both['url'] + ('&' if '?' in both['url'] else '?') + 'wge_measure=1&_wpnonce='
        forged = admin.request.get(measuring_url + '0123456789').text()
        check('<!-- wge:' not in forged, 'another nonce: no marks')

        # ---------------------------------------------- another plugin that decides the user again
        # The review's third round (the test's mu-plugin, option wge_test_user_back): a filter after the
        # plugin's that takes the user back is overruled (the page is a visitor's); a plugin that sets the
        # user on template_redirect, or while the posts are written and none again after, gives a page
        # that is not measured (the screen says so: --phase cleanup).
        back = {}
        for how in ('restore', 'late', 'midway'):
            admin.request.post(ajax, form={'action': 'wge_test', 'do': 'userback', 'how': how})
            one = page.evaluate(RAW_PAGES, True)[0]
            back[how] = {'status': one['status'], 'measured': is_measured(one['html'], one['head'], one['end']), 'head_meta': '<meta name="wge-measure"' in one['html'], 'user_at_footer': re.findall(r'<p class="wge-test-user-at-footer">(\d+)</p>', one['html'])}
        admin.request.post(ajax, form={'action': 'wge_test', 'do': 'userback', 'how': ''})
        results['user_back'] = back
        check(back['restore']['measured'] and back['restore']['user_at_footer'] == [], f'a filter that takes the user back: {back["restore"]}')
        for how in ('late', 'midway'):
            # A page with the measuring's meta in its head must have been written for no user at all.
            check(not back[how]['measured'] and (not back[how]['head_meta'] or back[how]['user_at_footer'] == []), f'a plugin that sets the user ({how}): {back[how]}')

        # ---------------------------------------------- who may not
        anon = browser.new_context()
        guard(anon)
        r = anon.request.get(measuring_url + admin_own['measure'])
        check('<!-- wge:' not in r.text(), 'a visitor with the screen\'s nonce: no marks')
        r = anon.request.post(ajax, form={'action': 'wge_exporter', 'do': 'start', 'nonce': both['nonce']})
        check(r.status == 400 and r.text().strip() == '0', f'a visitor\'s request: {r.status} {r.text()[:80]}')
        r = anon.request.post(f'{base}/wp-admin/admin-post.php', form={'action': 'wge_exporter_download', 'nonce': both['nonce'], 'job': 'a' * 32}, max_redirects=0)
        check(r.status != 200 or r.headers.get('content-type', '').find('zip') < 0, f'a visitor\'s download: {r.status}')
        r = admin.request.post(ajax, form={'action': 'wge_exporter', 'do': 'start'})
        check(r.status == 403 and r.json().get('data', {}).get('code') == 'nonce', f'no nonce: {r.status} {r.text()[:120]}')
        r = admin.request.post(ajax, form={'action': 'wge_exporter', 'do': 'start', 'nonce': 'bad'})
        check(r.status == 403, f'a bad nonce: {r.status}')
        r = admin.request.get(f'{ajax}?action=wge_exporter&do=start&nonce={both["nonce"]}')
        check(r.status == 405, f'a GET: {r.status}')
        r = admin.request.post(ajax, form={'action': 'wge_exporter', 'do': 'start', 'nonce': both['nonce'], 'pages[]': 'x'})
        check(r.status == 400, f'pages sent as a list: {r.status} {r.text()[:120]}')
        r = admin.request.post(f'{base}/wp-admin/admin-post.php', form={'action': 'wge_exporter_download', 'nonce': 'bad', 'job': 'a' * 32})
        check(r.status == 403, f'a download with a bad nonce: {r.status}')
        r = admin.request.post(f'{base}/wp-admin/admin-post.php', form={'action': 'wge_exporter_download', 'nonce': both['nonce'], 'job': 'a' * 32})
        check(r.status == 404, f'a download of no job: {r.status}')
        for who in ('editor', 'exporter'):
            ctx = browser.new_context()
            guard(ctx)
            tab = ctx.new_page()
            login(tab, base, who, secrets[f'{who}Password'])
            resp = tab.goto(f'{base}/wp-admin/tools.php?page=wge-exporter')
            check(resp.status == 403 and 'wge-exporter-config' not in tab.content(), f'{who}: the screen {resp.status}')
            r = ctx.request.post(ajax, form={'action': 'wge_exporter', 'do': 'start', 'nonce': both['nonce']})
            check(r.status == 403, f'{who}: a request with the administrator\'s nonce {r.status}')
            # With nonces that are right for them (the test's mu-plugin gives them): the capability refuses.
            own = ctx.request.post(ajax, form={'action': 'wge_test_nonces'}).json()
            r = ctx.request.post(ajax, form={'action': 'wge_exporter', 'do': 'start', 'nonce': own['exporter']})
            check(r.status == 403 and r.json().get('data', {}).get('code') == 'forbidden', f'{who}: a request with their own nonce {r.status} {r.text()[:120]}')
            r = ctx.request.post(ajax, form={'action': 'wge_exporter', 'do': 'frame', 'nonce': own['exporter'], 'job': 'a' * 32, 'page': 'front'})
            check(r.status == 403, f'{who}: a frame asked for with their own nonce {r.status}')
            r = ctx.request.post(f'{base}/wp-admin/admin-post.php', form={'action': 'wge_exporter_download', 'nonce': own['exporter'], 'job': 'a' * 32})
            check(r.status == 403, f'{who}: a download with their own nonce {r.status}')
            page_url = both['url'] + ('&' if '?' in both['url'] else '?') + f'wge_measure=1&_wpnonce={own["measure"]}'
            r = ctx.request.get(page_url)
            check('<!-- wge:' not in r.text(), f'{who}: a measuring request with their own nonce has marks')
            ctx.close()
        browser.close()

    results['outside'] = sorted(set(outside))
    results['failures'] = failures
    (out / 'results.json').write_text(json.dumps(results, ensure_ascii=False, indent=1), encoding='utf-8')
    print(json.dumps({k: results.get(k) for k in ('mode', 'seconds', 'steps_ms', 'zip_name', 'marks_compared', 'outside', 'failures')}, ensure_ascii=False, indent=1))
    return 1 if failures else 0


if __name__ == '__main__':
    sys.exit(main())
