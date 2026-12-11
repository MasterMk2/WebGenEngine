"""Measures the synthetic page (measure/page.html) in Chromium as the migration plugin does, and checks it.

docs/design/classic-theme-import.md §1.4.3, §2.3. A parent page opens the synthetic page in a same-origin
iframe at 1280px and 375px and measures it with packages/editor/classic-measure.mjs; then:
  - each result passes WGE's check (wp-export-core.mjs pageProblem, run in the same page);
  - each result is the expected one (measure/expected-<width>.json; --update writes them);
  - the page with its section marks taken out measures the same, but for the marks (the marks do not
    change how the page looks);
  - the page's own scripts, which replace getBoundingClientRect, firstChild and getComputedStyle, and its
    <form name="body">, change nothing;
  - no request leaves the made-up origin (https://site.test, served from the files here).

Local only (not in CI; classic-theme-import.md §7). Playwright for Python with its own Chromium, in a
profile of its own that is thrown away. Usage: python -B -P packages/wp-exporter/tests/measure-page.py [--update]
(-B: Python writes no bytecode beside the tests.)
"""

import json
import re
import sys
from pathlib import Path

from playwright.sync_api import sync_playwright

HERE = Path(__file__).resolve().parent
PACKAGES = HERE.parent.parent
ORIGIN = 'https://site.test'
PARENT = """<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>
<script type="module">
import { measure } from '/classic-measure.mjs';
import { pageProblem } from '/wp-export-core.mjs';
const fonts = Object.getOwnPropertyDescriptor(Document.prototype, 'fonts').get;
const ready = Object.getOwnPropertyDescriptor(FontFaceSet.prototype, 'ready').get;
window.measureAt = (src, width, height) => new Promise((resolve, reject) => {
  const frame = document.createElement('iframe');
  frame.style.cssText = `width:${width}px;height:${height}px;border:0`;
  frame.addEventListener('load', async () => {
    try {
      const doc = frame.contentDocument;
      await ready.call(fonts.call(doc));
      await new Promise((r) => setTimeout(r, 100));
      const box = measure(doc, { page: 'front', url: `${location.origin}${src}`, viewport: width, height });
      // The page's own script did replace what a measuring through the page's names would use.
      const patched = frame.contentWindow.Element.prototype.getBoundingClientRect.call(doc.documentElement).width === 1;
      resolve({ box, problem: pageProblem(box, { page: 'front', width }), patched });
    } catch (e) {
      reject(String(e));
    } finally {
      frame.remove();
    }
  }, { once: true });
  frame.src = src;
  document.body.append(frame);
});
window.measureReady = true;
</script></body></html>"""


def strip_marks(node):
    node = {k: v for k, v in node.items() if k != 'marks'}
    if 'kids' in node:
        node['kids'] = [strip_marks(k) for k in node['kids']]
    return node


def marks_of(node, out=None):
    out = [] if out is None else out
    out.extend(m['mark'] for m in node.get('marks', []))
    for k in node.get('kids', []):
        marks_of(k, out)
    return out


def main():
    update = '--update' in sys.argv
    page = (HERE / 'measure' / 'page.html').read_text(encoding='utf-8')
    plain = re.sub(r'<!-- /?wge:[^>]*-->', '', page)
    files = {
        '/parent.html': ('text/html', PARENT),
        '/page.html': ('text/html', page),
        '/page-plain.html': ('text/html', plain),
        '/classic-measure.mjs': ('text/javascript', (PACKAGES / 'editor' / 'classic-measure.mjs').read_text(encoding='utf-8')),
        '/wp-export-core.mjs': ('text/javascript', (PACKAGES / 'editor' / 'wp-export-core.mjs').read_text(encoding='utf-8')),
    }
    elsewhere = []
    failures = []

    def route(r):
        url = r.request.url
        path = url[len(ORIGIN):].split('?')[0] if url.startswith(ORIGIN + '/') else None
        if path in files:
            kind, body = files[path]
            r.fulfill(status=200, content_type=f'{kind}; charset=utf-8', body=body)
        else:
            elsewhere.append(url)
            r.abort()

    with sync_playwright() as p:
        browser = p.chromium.launch()
        context = browser.new_context(viewport={'width': 1400, 'height': 1000})
        context.route('**/*', route)
        tab = context.new_page()
        tab.goto(f'{ORIGIN}/parent.html')
        tab.wait_for_function('window.measureReady === true')
        results = {}
        for width, height in ((1280, 800), (375, 812)):
            got = tab.evaluate('([w, h]) => measureAt("/page.html", w, h)', [width, height])
            bare = tab.evaluate('([w, h]) => measureAt("/page-plain.html", w, h)', [width, height])
            results[width] = got['box']
            if not got['patched']:
                failures.append(f'{width}px: the script of the page did not run (nothing was tried against the measuring)')
            if got['problem'] is not None:
                failures.append(f'{width}px: the check refuses it at {got["problem"]}')
            bare_box = dict(bare['box'], url=got['box']['url'])
            if json.dumps(strip_marks(bare_box['body'])) != json.dumps(strip_marks(got['box']['body'])) or bare_box['size'] != got['box']['size']:
                failures.append(f'{width}px: the page without its marks measures otherwise')
            if marks_of(bare['box']['body']):
                failures.append(f'{width}px: marks read from a page without them')
            expected_file = HERE / 'measure' / f'expected-{width}.json'
            text = json.dumps(got['box'], ensure_ascii=False, indent=1) + '\n'
            if update:
                expected_file.write_text(text, encoding='utf-8', newline='\n')
            elif expected_file.read_text(encoding='utf-8') != text:
                failures.append(f'{width}px: not the expected boxes ({expected_file.name})')
        browser.close()

    # The menu's marks are around the menu's container: at 1280px a box stands between them, at 375px
    # (the container folded) none does, and the toggle is there.
    def menu_span(node):
        at = {m['mark']: m['at'] for m in node.get('marks', [])}
        if 'menu primary' in at:
            return at['/menu'] - at['menu primary'], [k.get('cls', '') for k in node.get('kids', [])]
        for k in node.get('kids', []):
            found = menu_span(k)
            if found is not None:
                return found
        return None
    wide, narrow = menu_span(results[1280]['body']), menu_span(results[375]['body'])
    if wide is None or narrow is None or wide[0] != 1 or narrow[0] != 0 or narrow[1] != ['menu-toggle']:
        failures.append(f'the menu\'s marks: at 1280px {wide}, at 375px {narrow}')
    if elsewhere:
        failures.append(f'requests outside {ORIGIN}: {elsewhere}')
    count = lambda n: 1 + sum(count(k) for k in n.get('kids', []))
    for width in (1280, 375):
        print(f'{width}px: {count(results[width]["body"])} boxes, marks {marks_of(results[width]["body"])}, media {results[width]["media"]}')
    for f in failures:
        print('FAIL', f)
    print('measure-page:', 'updated' if update else ('ok' if not failures else f'{len(failures)} failed'))
    return 1 if failures else 0


if __name__ == '__main__':
    sys.exit(main())
