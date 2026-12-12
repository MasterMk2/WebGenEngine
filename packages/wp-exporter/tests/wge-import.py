"""The migration plugin's zip through WGE's 「WordPress からインポート」, in a temporary Playwright profile
(wge-import.sh starts the WGE site and runs this). What the screen offers is taken as it is offered (the
defaults), the import is run, and what WGE then holds is read back: the posts and pages as drafts, the
Contact Form 7 forms where the pages had them, the data types and items of ACF, the posts' tables of ACF
values, and the drafts of the header, the footer, the layouts and the sidebar. With --originals (e2e.py's
screenshots of the WordPress pages), the converted pages are published in this throwaway site and drawn
at 1280px and 375px beside the originals (classic-theme-import.md §5.1).

With --no-site-url (the site without its address, its forms off) the screen must say why the rules and the
recipients are not made, and none is made.

python -B -P wge-import.py --base <WGE> --zip <zip> --secrets <secrets.json> --out <folder> --container <name> [--originals <folder>] [--no-site-url]
Writes <folder>/results.json (and the screenshots); exits 1 when something failed.
"""

import argparse
import json
import os
import re
import subprocess
import sys
from pathlib import Path

from playwright.sync_api import sync_playwright

# The database as the import left it, read with the container's PHP (nothing written).
PAGES_PHP = r'''$db = new PDO("sqlite:/app/data/wge.sqlite");
$rows = $db->query("SELECT p.id, p.published, p.draft_source, m.title FROM pages p LEFT JOIN page_meta m ON m.id = p.id ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC);
$out = [];
foreach ($rows as $r) {
    $s = (string) $r["draft_source"];
    preg_match_all('/<Form name="([a-z0-9-]+)"/', $s, $f);
    preg_match_all('/<Heading level="[1-6]">([^<]*)<\/Heading>/', $s, $hh);
    $out[] = ["id" => $r["id"], "title" => $r["title"], "published" => $r["published"], "forms" => $f[1], "acfTable" => str_contains($s, "WordPress のカスタムフィールド（ACF）"), "rows" => substr_count($s, "<HeaderCell"), "fields" => (json_decode($s, true)["fields"] ?? null), "headings" => $hh[1], "head" => mb_substr($s, 0, 400)];
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);'''

CHOICES_JS = """() => Object.fromEntries([...document.querySelectorAll('#zip-choices input')].map((b) => [b.value, {
  checked: b.checked, disabled: b.disabled,
  label: document.querySelector(`label[for="${b.id}"]`)?.textContent ?? '',
  why: document.getElementById(b.getAttribute('aria-describedby'))?.textContent ?? '' }]))"""

INPUTS_JS = """(sel) => [...document.querySelectorAll(sel)].map((b) => ({ id: b.id, value: b.value, checked: b.checked, disabled: b.disabled,
  data: { ...b.dataset }, label: document.querySelector(`label[for="${b.id}"]`)?.innerText ?? '' }))"""


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--base', required=True)
    ap.add_argument('--zip', required=True)
    ap.add_argument('--secrets', required=True)
    ap.add_argument('--out', required=True)
    ap.add_argument('--container', required=True)
    ap.add_argument('--originals', default='')
    ap.add_argument('--no-site-url', action='store_true')
    a = ap.parse_args()
    base = a.base.rstrip('/')
    out = Path(a.out)
    shots = out / 'shots'
    shots.mkdir(parents=True, exist_ok=True)
    secrets = json.loads(Path(a.secrets).read_text(encoding='utf-8'))
    results = {'steps': [], 'console': [], 'outside': []}

    def check(ok, what, detail=''):
        results['steps'].append({'ok': bool(ok), 'what': what, 'detail': detail if not ok else ''})

    def db_pages():
        r = subprocess.run(['wsl', '-d', 'Ubuntu', '-e', 'docker', 'exec', a.container, 'php', '-r', PAGES_PHP], capture_output=True, text=True, encoding='utf-8')
        return json.loads(r.stdout or '[]')

    with sync_playwright() as p:
        exe = os.environ.get('WGE_TEST_CHROMIUM', '')
        browser = p.chromium.launch(executable_path=exe) if exe else p.chromium.launch()
        context = browser.new_context(viewport={'width': 1280, 'height': 900})
        page = context.new_page()

        def route(r):
            if r.request.url == base or r.request.url.startswith(base + '/') or r.request.url.startswith(('data:', 'blob:', 'about:')):
                r.continue_()
            else:
                results['outside'].append(r.request.url)
                r.abort()
        context.route('**/*', route)
        results['refused'] = []
        page.on('response', lambda r: results['refused'].append(f'{r.status} {r.request.method} {r.url[len(base):]}') if r.status >= 400 else None)
        page.on('console', lambda m: results['console'].append(f'{m.type}: {m.text}') if m.type in ('error', 'warning') else None)
        page.on('pageerror', lambda e: results['console'].append(f'pageerror: {e}'))

        def api(path, body=None):
            return page.evaluate("""async ([path, body]) => {
              const init = body === null ? { cache: 'no-store' } : { method: 'POST', cache: 'no-store', headers: { 'content-type': 'application/json', 'x-wge-request': '1' }, body: JSON.stringify(body) };
              const r = await fetch('/api' + path, init);
              return { status: r.status, body: await r.json().catch(() => null) };
            }""", [path, body])

        # Straight to the import (the editor's first page would open, and so make, the top page).
        page.goto(f'{base}/editor/login.html#next=import.html')
        page.fill('#login-name', secrets['user'])
        page.fill('#login-password', secrets['password'])
        page.click('#login-submit')
        page.wait_for_url(lambda u: 'login.html' not in u, timeout=30000)
        page.wait_for_load_state('networkidle')
        results['console'].clear()
        results['refused'].clear()

        # ---------------------------------------------- what the screen offers
        page.goto(f'{base}/editor/import.html')
        page.wait_for_selector('#choose:not([hidden])')
        page.set_input_files('#file', a.zip)
        page.wait_for_selector('#zip-check:not([hidden])', timeout=180000)
        page.wait_for_timeout(1500)
        page.evaluate("document.querySelectorAll('#zip-check details').forEach((d) => { d.open = true; })")
        page.wait_for_timeout(300)
        offered = {}
        for sec in ('zip-about', 'zip-content', 'zip-plugins', 'zip-forms', 'zip-acf', 'zip-choices', 'zip-privacy'):
            offered[sec] = page.inner_text(f'#{sec}') if page.is_visible(f'#{sec}') else None
        offered['zip-theme'] = page.evaluate("document.getElementById('zip-theme')?.innerText ?? null")
        offered['choices'] = page.evaluate(CHOICES_JS)
        offered['forms_inputs'] = page.evaluate(INPUTS_JS, '#zip-forms input')
        offered['acf_inputs'] = page.evaluate(INPUTS_JS, '#zip-acf input, #zip-acf select')
        results['offered'] = offered
        page.screenshot(path=str(shots / 'check-1280.png'), full_page=True)
        check(page.is_visible('#zip-run') and page.is_enabled('#zip-run'), 'the check shown, the import can be run', json.dumps({k: (v or '')[:200] for k, v in offered.items() if isinstance(v, str)}, ensure_ascii=False))

        # ---------------------------------------------- what a person would add to the defaults
        # Every data type offered and every form's rule (a type with a field of personal data, or a rule,
        # is not chosen at first): so that each kind of thing is made and can be read back.
        results['chosen_more'] = page.evaluate("""() => [...document.querySelectorAll('#zip-acf input[data-acf-type], #zip-forms input[data-cf7-rule]')]
          .filter((b) => !b.checked && !b.disabled).map((b) => { b.click(); return [b.id, b.checked]; })""")
        page.wait_for_timeout(800)

        # ---------------------------------------------- the import
        page.focus('#zip-run')
        page.keyboard.press('Enter')
        page.wait_for_selector('#zip-result:not([hidden])', timeout=300000)
        page.wait_for_timeout(1000)
        # Every list opened (what could not be converted, the addresses, what was not taken in).
        page.evaluate("document.querySelectorAll('#zip-result details').forEach((d) => { d.open = true; })")
        page.wait_for_timeout(300)
        result = page.inner_text('#zip-result')
        results['result'] = result
        results['result_links'] = page.evaluate("[...document.querySelectorAll('#zip-result a')].map((x) => [x.textContent, x.getAttribute('href')])")
        page.screenshot(path=str(shots / 'result-1280.png'), full_page=True)
        check('できませんでした' not in result, 'the result says nothing failed', result[:1500])
        # What the screen itself met (this script's own reads below may be refused where nothing is).
        results['screen_console'] = list(results['console'])
        results['screen_refused'] = list(results['refused'])
        errors = [c for c in results['screen_console'] if c.startswith(('error', 'pageerror'))]
        if a.no_site_url:
            # The forms' ways answer 404 without the site's address (the browser logs each): those only.
            expected = {'404 GET /api/rules', '404 GET /api/inquiries/notify'}
            check(set(results['screen_refused']) <= expected, 'without the site\'s address: only the forms\' ways refused (404)', json.dumps(results['screen_refused']))
            errors = [c for c in errors if 'status of 404' not in c]
        check(not errors, 'no error in the console, from signing in to the result', json.dumps([results['screen_console'], results['screen_refused']], ensure_ascii=False)[:600])

        # ---------------------------------------------- what WGE holds now
        listed = api('/pages')['body'] or {}
        results['listed'] = {k: [x.get('id') for x in v] if isinstance(v, list) else v for k, v in listed.items() if k != 'ok'}
        results['types'] = (api('/types')['body'] or {}).get('types')
        results['rules'] = (api('/rules')['body'] or {}).get('rules')
        pages = db_pages()
        results['pages'] = pages
        drafts = [x for x in pages if x['published'] in (None, 0, '0')]
        check(len(pages) > 0 and all(x['published'] in (None, 0, '0') for x in pages if not x['id'].startswith(('part-', 'header', 'footer'))), 'what the import made is not published', json.dumps([[x['id'], x['published']] for x in pages if x['published'] not in (None, 0, '0')]))
        results['drafts'] = len(drafts)
        seeded(a, results, pages, check, api)

        # ---------------------------------------------- the converted pages beside the originals
        if a.originals:
            results['side_by_side'] = side_by_side(browser, api, a.container, page, base, Path(a.originals), out, Path(a.zip), pages, check)

        others = sorted(set(results['outside']))
        check(others == [], 'no request to another host', json.dumps(others))
        browser.close()

    results['failures'] = [f"{s['what']}: {s['detail']}" for s in results['steps'] if not s['ok']]
    (out / 'results.json').write_text(json.dumps(results, ensure_ascii=False, indent=1), encoding='utf-8')
    for s in results['steps']:
        print(('ok   ' if s['ok'] else 'FAIL ') + s['what'] + ('' if s['ok'] else f" :: {s['detail'][:600]}"))
    print(f"{sum(1 for s in results['steps'] if s['ok'])} passed, {len(results['failures'])} failed")
    return 1 if results['failures'] else 0


def seeded(a, results, pages, check, api):
    """What seed.php made, when the zip has it (run-wp.sh latest, its plugins active): the forms where the
    pages had them, the data type and its items, the posts' table; each read back from WGE."""
    import zipfile
    with zipfile.ZipFile(a.zip) as z:
        names = set(z.namelist())
        cf7 = json.loads(z.read('plugins/cf7.json')) if 'plugins/cf7.json' in names else None
        acf = json.loads(z.read('plugins/acf.json')) if 'plugins/acf.json' in names else None
        site = json.loads(z.read('site/site.json'))
        links = json.loads(z.read('content/links.json')) if 'content/links.json' in names else {}
    # Where the categories' and tags' addresses start on the old site (links.json's terms, redirects.md
    # §2.2): the terms' old addresses kept there, none at WordPress's defaults when the bases differ.
    terms = links.get('terms')
    if isinstance(terms, dict):
        from urllib.parse import unquote
        rows = [r for r in ((api('/redirects')['body'] or {}).get('redirects') or []) if r.get('kind') == 'term']
        results['term_redirects'] = {'terms': terms, 'from': [r.get('from') for r in rows]}
        for kind, default in (('category', '/category/'), ('tag', '/tag/')):
            base = terms.get(kind)
            if base is None:
                continue
            base = unquote(base)
            check(any(str(r.get('from', '')).startswith(base) for r in rows) and (base == default or not any(str(r.get('from', '')).startswith(default) for r in rows)),
                  f'the {kind} redirects at the base the old site set ({base})', json.dumps(results['term_redirects'], ensure_ascii=False)[:500])
    results['zip_plugins'] = {
        'cf7_forms': [f.get('title') for f in cf7['forms']] if cf7 else None,
        'acf_groups': [g.get('title') for g in acf['groups']] if acf else None,
        'acf_postTypes': acf.get('postTypes') if acf else None,
        'acf_taxonomies': acf.get('taxonomies') if acf else None,
        'site_postTypes': site.get('postTypes'),
    }
    by_title = {x['title']: x for x in pages if x.get('title')}
    result = results.get('result', '')
    if cf7 and any(f.get('title') == '全部の欄のフォーム' for f in cf7['forms']):
        contact = by_title.get('連絡先') or {}
        inquiry = by_title.get('お問い合わせフォーム') or {}
        check(contact.get('forms'), 'Contact Form 7: the form whose shortcode 連絡先 has, put there as a Form', json.dumps(contact, ensure_ascii=False)[:300])
        check(inquiry.get('forms'), 'Contact Form 7: the form whose block (as the block editor saved it) お問い合わせフォーム has, put there as a Form', json.dumps(inquiry, ensure_ascii=False)[:300])
        rules = ((results.get('rules') or {}).get('rules')) or []
        results['rules_made'] = [[r.get('id'), (r.get('on') or {}).get('form')] for r in rules]
        if a.no_site_url:
            # §3.12 の 5: the screen says why, at the check; nothing chosen, nothing made, the server says why too.
            forms = (results.get('offered') or {}).get('zip-forms') or ''
            check('公開サイトのアドレスが設定されていないため、フォームのルールは作成しません。' in forms and '公開サイトのアドレスが設定されていないため、通知の宛先は追加しません。' in forms and '（設定名: settings.php の siteUrl）' in forms, 'Contact Form 7 without the site\'s address: the check says why no rule and no recipient is made (§3.12 の 5)', forms[:800])
            there = api('/rules')
            check(there['status'] == 404 and (there['body'] or {}).get('reason') == 'no-site-url' and rules == [], 'and the server says why (404, no-site-url); no rule made', json.dumps(there, ensure_ascii=False)[:400])
        else:
            check(len(rules) >= 2, 'Contact Form 7: the rules chosen made, one a form put', json.dumps(results['rules_made'], ensure_ascii=False))
    if acf and any(g.get('title') == '商品の詳細' for g in acf['groups']):
        declared = ((results.get('types') or {}).get('types')) or []
        results['types_declared'] = [[t.get('id'), t.get('label'), [f.get('id') for f in t.get('fields', [])]] for t in declared]
        product = [t for t in declared if t.get('label') == '商品' or t.get('id') == 'product']
        check(len(product) == 1, 'ACF: the post type 商品 declared as a data type', json.dumps(results['types_declared'], ensure_ascii=False)[:600])
        items = [x for x in pages if x['id'].startswith('data-')]
        results['items'] = {x['id']: {'title': x['title'], 'published': x['published'], 'fields': x['fields']} for x in items}
        # (An item's title is among its fields, not the page's meta.)
        check(sorted(str((x['fields'] or {}).get('title')) for x in items) == ['ホットココア', '麦茶'] and all(x['published'] in (None, 0, '0') for x in items), 'ACF: the two items made as drafts', json.dumps(sorted(results['items']), ensure_ascii=False))
        lists = [x['id'] for x in pages if x['id'].endswith('index') and x['id'].startswith(('product', 'products'))]
        results['item_lists'] = lists
        check(len(lists) == 1, 'ACF: the items\' list page made as a draft', json.dumps([x['id'] for x in pages]))
        post = by_title.get('はじめての記事') or {}
        check(post.get('acfTable'), 'ACF: the post\'s values as a table at the end of its draft', json.dumps(post, ensure_ascii=False)[:300])
        # §3.12 の 3: 「関連の記事」 names はじめての記事, of another of the export's WXR files: said as such.
        check('別の WordPress のエクスポートファイルにあるため' in result and '「関連の記事」：参照先（記事・ファイル・カテゴリーなど）がエクスポートファイルに無いため' not in result, 'ACF: a reference to a post of another of the export\'s files said as such, not as missing (§3.12 の 3)', result[result.find('確認が要るデータ'):][:600])
        # §3.12 の 4: 「一覧へのリンク」 (page_link) pointed to the old site's list, made here at /products/.
        links = {k: (v['fields'] or {}).get('page_link_v') for k, v in results['items'].items()}
        check(links and all(v == '/products/' for v in links.values()), 'ACF: a page link to the old list read as the list made here (§3.12 の 4)', json.dumps(links, ensure_ascii=False))
    # §3.12 の 1: the header made, also where a plugin puts boxes beside the theme's wrapper.
    check('ヘッダーの下書きを作成しました' in result and 'ヘッダーが見つからなかった' not in result, 'the theme: the header made (§3.12 の 1)', result[:600])
    # §3.12 の 2: WordPress's front page a page: its title once, in the top page's text, not again in the top's layout.
    front = site.get('front') or {}
    title = ((front.get('page') or {}).get('title')) if front.get('show') == 'page' else None
    if title:
        heads = {x['id']: x.get('headings') or [] for x in pages if x['id'] in ('top', 'part-front')}
        check(sum(h.count(title) for h in heads.values()) == 1, f'the top page\'s title 「{title}」 once, in its text, not again in the top\'s layout (§3.12 の 2)', json.dumps(heads, ensure_ascii=False))


def side_by_side(browser, api, container, page, base, originals, outdir, zip_path, pages, check):
    """The converted pages as a visitor would see them once published (classic-theme-import.md §5.1): the
    colours handed to 「色・スタイル」 put in and saved, the sidebars, the header, the footer, the layouts
    and the pages measured published in this throwaway site, each drawn from the files the server wrote
    (served here from the container under a made-up origin), at 1280px and 375px, and set beside the
    WordPress page of the same width (e2e.py --phase wge's originals). Nothing of this machine is in the
    pictures (the pictures are put in as data, the labels are words)."""
    import base64
    import zipfile
    done = {'published': {}, 'pictures': []}
    # The colours, as a person puts them in.
    page.goto(f'{base}/editor/theme.html')
    page.wait_for_selector('#form:not([hidden])', timeout=30000)
    page.wait_for_timeout(1000)
    btn = page.locator('#import button:has-text("この内容を反映")')
    if btn.count() == 1:
        btn.click()
        page.wait_for_timeout(500)
        page.click('#save')
        page.wait_for_timeout(2500)
        done['theme'] = page.inner_text('#save-status')
    check('保存しました' in done.get('theme', ''), 'B18: the colours handed put in and saved', done.get('theme', '(not offered)'))

    def publish(pid):
        r = api(f'/pages/{pid}/load', {'initialSource': '<Text>x</Text>\n'})
        rev = ((r['body'] or {}).get('draft') or {}).get('revision')
        p = api(f'/pages/{pid}/publish', {'revision': rev})
        done['published'][pid] = p['status'] if p['status'] == 200 else f"{p['status']} {(p['body'] or {}).get('reason')}"
        return p['status'] == 200

    ids = [x['id'] for x in pages]
    for pid in [i for i in ids if i.startswith('part-sidebar')] + ['part-header', 'part-footer', 'part-post', 'part-posts', 'part-page', 'part-front']:
        if pid in ids:
            publish(pid)
    # The measured pages: which WordPress address is which page here (the WXR files' titles and links).
    with zipfile.ZipFile(zip_path) as z:
        manifest = json.loads(z.read('manifest.json'))
        links = {}
        for n in z.namelist():
            if n.startswith('content/wxr-'):
                for title, link in re.findall(r'<item>\s*<title>(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?</title>\s*<link>(.*?)</link>', z.read(n).decode('utf-8'), re.S):
                    links[link.strip()] = title.strip()
    by_title = {x['title']: x['id'] for x in pages if x.get('title')}
    where = {}
    for m in manifest.get('measured', []):
        if m.get('ok') and m['page'] not in where:
            if m['page'] == 'front':
                where['front'] = ('top', '/')
            elif m['page'] == 'list':
                where['list'] = (None, '/blog/')
            else:
                pid = by_title.get(links.get(m['url'], ''))
                where[m['page']] = (pid, None)
    for pid in [x['id'] for x in pages if x['id'][:2] == '20']:
        publish(pid)
    for kind, (pid, _) in where.items():
        if pid and pid not in done['published']:
            publish(pid)
    listed = api('/pages')['body'] or {}
    # A site page's address is said with it; a post's is under the blog (/blog/<id>/).
    addresses = {x.get('id'): x.get('path') for x in listed.get('sitePages') or []}
    addresses.update({x.get('id'): f"/blog/{x.get('id')}/" for x in listed.get('pages') or []})
    done['where'] = {k: [pid, addr or addresses.get(pid)] for k, (pid, addr) in where.items()}

    # The site as written, served from the container.
    def serve(route):
        path = route.request.url.split('://', 1)[1].split('/', 1)[1] if '/' in route.request.url.split('://', 1)[1] else ''
        path = '/' + path.split('?')[0]
        file = '/app/data/site' + path + ('index.html' if path.endswith('/') else '')
        r = subprocess.run(['wsl', '-d', 'Ubuntu', '-e', 'docker', 'exec', container, 'cat', file], capture_output=True)
        if r.returncode != 0:
            done.setdefault('not_in_site', []).append(path)
            route.fulfill(status=404, body='')
            return
        kind = {'.css': 'text/css', '.js': 'text/javascript', '.svg': 'image/svg+xml', '.png': 'image/png', '.jpg': 'image/jpeg', '.webp': 'image/webp', '.woff2': 'font/woff2'}
        route.fulfill(status=200, body=r.stdout, content_type=next((v for k, v in kind.items() if file.endswith(k)), 'text/html; charset=utf-8'))
    view_ctx = browser.new_context()
    view_ctx.route('**/*', lambda r: serve(r) if r.request.url.startswith('http://wge-site.test/') else (done.setdefault('elsewhere', []).append(r.request.url[:120]), r.abort()))
    view = view_ctx.new_page()
    (outdir / 'converted').mkdir(exist_ok=True)
    (outdir / 'b18').mkdir(exist_ok=True)
    for kind, (pid, addr) in sorted(done['where'].items()):
        if not addr:
            continue
        for width in (1280, 375):
            view.set_viewport_size({'width': width, 'height': 812 if width < 600 else 800})
            view.goto('http://wge-site.test' + (addr if addr.startswith('/') else '/' + addr))
            view.wait_for_load_state('load')
            view.wait_for_timeout(400)
            conv = outdir / 'converted' / f'{kind}-{width}.png'
            view.screenshot(path=str(conv), full_page=True)
            orig = originals / f'{kind}-{width}.png'
            if not orig.exists():
                continue
            both = browser.new_page(viewport={'width': width * 2 + 48, 'height': 800})
            pic = lambda f: 'data:image/png;base64,' + base64.b64encode(f.read_bytes()).decode('ascii')
            both.set_content(f"""<!doctype html><meta charset="utf-8"><style>body{{margin:0;font:14px sans-serif;background:#ddd}}
              .row{{display:flex;gap:16px;padding:16px;align-items:flex-start}} figure{{margin:0;background:#fff}} figcaption{{padding:6px 8px;background:#333;color:#fff}}
              img{{display:block;width:{width}px}}</style>
              <div class="row"><figure><figcaption>元のページ（WordPress・{kind}・{width}px）</figcaption><img src="{pic(orig)}"></figure>
              <figure><figcaption>変換後（WebGenEngine・{kind}・{width}px）</figcaption><img src="{pic(conv)}"></figure></div>""")
            both.wait_for_timeout(300)
            out_png = outdir / 'b18' / f'{kind}-{width}.png'
            both.screenshot(path=str(out_png), full_page=True)
            both.close()
            done['pictures'].append(out_png.name)
    view_ctx.close()
    check(len(done['pictures']) >= 4, 'B18: the originals and the converted pages set side by side (1280px and 375px)', json.dumps(done, ensure_ascii=False)[:600])
    return done


if __name__ == '__main__':
    sys.exit(main())
