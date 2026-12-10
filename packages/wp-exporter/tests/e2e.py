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
  - no nonce and no measuring address is anywhere in the zip (page links carry the address's query on).

Usage: python -P e2e.py --base http://127.0.0.1:8792 --secrets <secrets.json> --out <folder> --mode latest
Writes <folder>/results.json and <folder>/export.zip; exits 1 when something failed.
"""

import argparse
import json
import subprocess
import sys
import time
from pathlib import Path
from urllib.parse import parse_qsl, urlencode, urlsplit, urlunsplit

from playwright.sync_api import sync_playwright

HERE = Path(__file__).resolve().parent


def strip_marks(node):
    """A box without its marks, and its links without the measuring's query (page links carry it on)."""
    node = {k: v for k, v in node.items() if k != 'marks'}
    href = node.get('attrs', {}).get('href')
    if href and '?' in href:
        parts = urlsplit(href)
        query = urlencode([(k, v) for k, v in parse_qsl(parts.query, keep_blank_values=True) if k not in ('wge_measure', 'wge_nomarks', '_wpnonce')])
        node['attrs'] = dict(node['attrs'], href=urlunsplit(parts._replace(query=query)))
    if 'kids' in node:
        node['kids'] = [strip_marks(k) for k in node['kids']]
    return node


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


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--base', required=True)
    ap.add_argument('--secrets', required=True)
    ap.add_argument('--out', required=True)
    ap.add_argument('--mode', default='latest')
    a = ap.parse_args()
    base = a.base.rstrip('/')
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
            if url == base or url.startswith(base + '/'):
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
        check(not progress.startswith('エクスポートできませんでした'), f'the export: {progress}')
        zip_path = out / 'export.zip'
        if not failures:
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
            # No nonce of the administrator's, and no measuring address, anywhere in the zip.
            leaks = []
            for f in (out / 'extracted').rglob('*'):
                if f.is_file():
                    data = f.read_bytes()
                    leaks += [f'{f.relative_to(out / "extracted")}: {w}' for w in (b'_wpnonce', b'wge_measure') if w in data]
            check(leaks == [], f'nonces or measuring addresses in the zip: {leaks}')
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
