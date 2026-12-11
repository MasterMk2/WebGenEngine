"""The migration plugin in a WordPress of its own (run-wp.sh starts it, and runs this on Windows).

docs/design/classic-theme-import.md §5.1, §7. With Playwright's Chromium, in a profile of its own that is
thrown away, against the WordPress at --base only (any other request is refused and listed):
  - an administrator runs the export on the screen (Tools → WebGenEngine へエクスポート) and downloads the
    zip; WGE's check (check-export.mjs, wp-export-core.mjs) takes it whole, and its files are taken out
    for WGE's import check of the WXR files (run-wp.sh does that);
  - each page measured with the section marks measures the same as without them, but for the marks;
  - the marks are only written for the request of the screen (its nonce, an administrator): not with
    another nonce, not for a visitor with the screen's nonce;
  - who may not export (a visitor, an editor, a role with "export" but not "manage_options") reaches
    neither the screen, its requests, the download nor the marks, with the administrator's nonce or with
    their own (the test's mu-plugin gives it); a request without the nonce, or a GET, is refused;
  - no nonce and no measuring address is anywhere in the zip (page links carry the address's query on),
    not even where a site's script wrote the addresses into words, labels or links, percent-encoded or in
    base64 (the review's second round);
  - the frame is sent on to an address for one request, with nothing of the nonce; a measured page is
    written with nothing of the measuring's arguments left in the request, as a visitor's from before
    init, and not to be cached;
  - the job's files on a server that does not read .htaccess, or does not run PHP, give nothing in the
    clear;
  - (--phase cleanup) the frame's cookie not sent back: no page measured; a file planted in a finished
    job: the download refused.

Usage: python -B -P e2e.py --base http://127.0.0.1:8792 --secrets <secrets.json> --out <folder> --mode latest
(-B: Python writes no bytecode beside the tests.)
Writes <folder>/results.json and <folder>/export.zip; exits 1 when something failed.
"""

import argparse
import base64
import json
import re
import subprocess
import sys
import time
from pathlib import Path
from urllib.parse import parse_qsl, unquote, urlencode, urljoin, urlsplit, urlunsplit

from playwright.sync_api import sync_playwright

HERE = Path(__file__).resolve().parent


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
    """A string as it is, percent-decoded again and again, and its base64 runs decoded (a site's script
    can write an address in any of these)."""
    out = [s]
    cur = s
    for _ in range(8):
        nxt = unquote(cur)
        if nxt == cur:
            break
        out.append(nxt)
        cur = nxt
    if depth < 2:
        for v in list(out):
            for m in re.finditer(r'[A-Za-z0-9+/_-]{16,}={0,2}', v):
                t = m.group(0).replace('-', '+').replace('_', '/')
                try:
                    d = base64.b64decode(t + '=' * (-len(t) % 4)).decode('utf-8')
                except (ValueError, UnicodeDecodeError):
                    continue
                out += variants(d, depth + 1)
    return out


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
  const out = [];
  for (const t of started.targets) {
    out.push({ key: `${t.page}-${t.width}`, marked: await load(t.measure, t), bare: await load(`${t.measure}&wge_nomarks=1`, t) });
  }
  await post({ do: 'cancel', job: started.job });
  return { out, measure: started.targets[0].measure, url: started.targets[0].url, nonce: config.nonce };
}"""


def login(page, base, user, password):
    page.goto(f'{base}/wp-login.php')
    page.fill('#user_login', user)
    page.fill('#user_pass', password)
    page.click('#wp-submit')
    page.wait_for_load_state('load')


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
        browser = p.chromium.launch()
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
    a = ap.parse_args()
    base = a.base.rstrip('/')
    alt = a.alt.rstrip('/')
    if a.phase == 'cleanup':
        return cleanup_phase(a, base)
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
        browser = p.chromium.launch()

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
                        script_ran = script_ran or (b'here-share-b64' in data and b'frame-share-1' in data)
                        # Any string of the page (words, labels, every attribute), percent-decoded and
                        # base64-decoded: the site's script copies the addresses so (the mu-plugin).
                        hidden = set()
                        for s in strings_of(json.loads(data)):
                            for v in variants(s):
                                hidden.update(w for w in ('wge_measure', '_wpnonce', own['measure']) if w in v)
                        leaks += [f'{name}: {w} (decoded)' for w in sorted(hidden)]
            check(leaks == [], f'nonces, admin addresses or settings not for showing in the zip: {leaks[:12]}')
            check(script_ran, 'the test\'s site script ran in the measured pages (its copies of the page\'s and of the frame\'s address are there)')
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
            # kept by any cache.
            raw_bad = []
            for m in summary.get('measured', []):
                if m.get('width') != 1280 or not m.get('url'):
                    continue
                u = m['url'] + ('&' if '?' in m['url'] else '?') + 'wge_measure=1&_wpnonce=' + own['measure']
                r = admin.request.get(u)
                html = r.text()
                html = re.sub(r'<p class="wge-test-early">.*?</p>', '', html, flags=re.S)
                html = re.sub(r'<div class="wge-test-js".*?</div>', '', html, flags=re.S)
                raw_bad += [f'{m["page"]}: {w}' for w in ('wge-test-links', 'wge-test-server-args', 'wge-test-early-user', 'wge-test-cache-missing', 'wge_measure', '_wpnonce', own['measure']) if w in html]
                raw_bad += [f'{m["page"]}: {x}' for x in re.findall(r'<p class="wge-test-(?:server-args|early-user|cache-missing)">(.*?)</p>', r.text())]
                if '<!-- wge:' not in html:
                    raw_bad.append(f'{m["page"]}: no marks')
                if own['measure'] in r.url or 'wge_measure' in r.url:
                    raw_bad.append(f'{m["page"]}: the frame\'s address has the nonce ({r.url})')
                cache = r.headers.get('cache-control', '')
                if 'no-store' not in cache or 'private' not in cache:
                    raw_bad.append(f'{m["page"]}: Cache-Control {cache}')
            results['raw_pages_bad'] = raw_bad
            check(raw_bad == [], f'a measured page as the server writes it (before the screen\'s clean()): {raw_bad[:16]}')
            # The address the frame is sent on to is for one request: asked again, or with a mark the
            # server did not give, it is refused to the administrator (never measured as them), and is an
            # ordinary page to a visitor.
            u = summary['measured'][0]['url']
            u = u + ('&' if '?' in u else '?')
            first = admin.request.get(u + 'wge_measure=1&_wpnonce=' + own['measure'], max_redirects=0)
            to = urljoin(u, first.headers.get('location', '')) if first.headers.get('location') else ''
            frame_bad = []
            if first.status != 302 or 'wge_frame=' not in to or '_wpnonce' in to or 'wge_measure' in to:
                frame_bad.append(f'the measuring address: {first.status} -> {to}')
            else:
                once = admin.request.get(to, max_redirects=0)
                if once.status != 200 or '<!-- wge:' not in once.text():
                    frame_bad.append(f'the frame\'s address, the first time: {once.status}')
                again = admin.request.get(to, max_redirects=0)
                if again.status != 403 or '<!-- wge:' in again.text() or 'wpadminbar' in again.text():
                    frame_bad.append(f'the frame\'s address, again: {again.status}')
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
                if a.mode == 'latest':
                    check(summary['plugins'] == {'yoast': True, 'cf7': True, 'acf': True}, f'the plugins\' data: {summary["plugins"]}')
                    check('お問い合わせ' in (summary['forms'] or []), f'the forms: {summary["forms"]}')
                    check('商品の情報' in (summary['groups'] or []), f'the field groups: {summary["groups"]}')

        # ---------------------------------------------- the marks: what they change, and who gets them
        both = page.evaluate(MEASURE_BOTH)
        for one in both['out']:
            check(json.dumps(strip_marks(one['marked']['body'])) == json.dumps(strip_marks(one['bare']['body'])), f'{one["key"]}: the page measures otherwise without its marks')
            check(len(marks_of(one['marked']['body'])) > 0 and marks_of(one['bare']['body']) == [], f'{one["key"]}: marks with, none without')
        results['marks_compared'] = len(both['out'])
        marked = admin.request.get(both['measure']).text()
        check('<!-- wge:content -->' in marked and 'id="wpadminbar"' not in marked, 'the screen\'s request: marks, no admin bar')
        plain = admin.request.get(both['url']).text()
        check('<!-- wge:' not in plain and 'id="wpadminbar"' in plain, 'an administrator\'s ordinary request: no marks (and the admin bar)')
        forged = admin.request.get(both['measure'].split('_wpnonce=')[0] + '_wpnonce=0123456789').text()
        check('<!-- wge:' not in forged, 'another nonce: no marks')

        # ---------------------------------------------- who may not
        anon = browser.new_context()
        guard(anon)
        r = anon.request.get(both['measure'])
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
            r = ctx.request.post(f'{base}/wp-admin/admin-post.php', form={'action': 'wge_exporter_download', 'nonce': own['exporter'], 'job': 'a' * 32})
            check(r.status == 403, f'{who}: a download with their own nonce {r.status}')
            page_url = both['url'] + ('&' if '?' in both['url'] else '?') + f'wge_measure=1&_wpnonce={own["measure"]}'
            r = ctx.request.get(page_url)
            check('<!-- wge:' not in r.text(), f'{who}: a measuring request with their own nonce has marks')
            ctx.close()
        results['measure_nonce'] = both['measure'].split('_wpnonce=')[1]
        browser.close()

    results['outside'] = sorted(set(outside))
    results['failures'] = failures
    (out / 'results.json').write_text(json.dumps(results, ensure_ascii=False, indent=1), encoding='utf-8')
    print(json.dumps({k: results.get(k) for k in ('mode', 'seconds', 'steps_ms', 'zip_name', 'marks_compared', 'outside', 'failures')}, ensure_ascii=False, indent=1))
    return 1 if failures else 0


if __name__ == '__main__':
    sys.exit(main())
