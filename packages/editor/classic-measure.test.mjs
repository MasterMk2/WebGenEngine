// Tests of measuring a page (classic-measure.mjs; docs/design/classic-theme-import.md §1.4.3, §2.3)
// without a browser: a small tree stands for the DOM, given to measure() as the browser's functions
// would be. What a browser computes (the boxes, the styles) is checked on a synthetic page with
// Playwright, by hand (packages/wp-exporter/tests/measure-page.py). Here: the section marks, which
// elements are written and under which keys, the text, the styles left out, the limits, and that the
// migration plugin's copy of the file is this file.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { ATTR_KEYS, LIMITS, measure, readMark, STYLE_DEFAULTS, STYLE_KEYS, VERSION } from './classic-measure.mjs';
import * as core from './wp-export-core.mjs';
import { cleanWords, runsOf } from './classic-theme-core.mjs';

// ------------------------------------------------------------ a tree for the DOM

// el(tag, { attrs, rect: [x, y, w, h], style }, kids); text(s); comment(s).
const el = (tag, o = {}, kids = []) => ({ type: 1, tag, attrs: o.attrs ?? {}, rect: o.rect ?? [0, 0, 10, 10], style: o.style ?? {}, kids });
const text = (data) => ({ type: 3, data });
const comment = (data) => ({ type: 8, data });
const BASE_STYLE = { display: 'block', visibility: 'visible', fontSize: '16px', fontWeight: '400', fontFamily: 'serif', lineHeight: 'normal', color: 'rgb(0, 0, 0)', textAlign: 'start' };

function fakeDom(html, { scroll = [0, 0], media = [] } = {}) {
  const link = (n, parent, i) => {
    n.parent = parent;
    n.i = i;
    (n.kids ?? []).forEach((k, j) => link(k, n, j));
  };
  link(html, null, 0);
  const body = html.kids.find((k) => k.type === 1 && k.tag === 'body') ?? null;
  const [sx, sy] = scroll;
  return {
    root: () => html,
    body: () => body,
    first: (n) => n.kids?.[0] ?? null,
    next: (n) => n.parent?.kids[n.i + 1] ?? null,
    type: (n) => n.type,
    tag: (n) => n.tag,
    attr: (n, name) => (Object.prototype.hasOwnProperty.call(n.attrs, name) ? n.attrs[name] : null),
    data: (n) => n.data,
    rect: (n) => ({ x: n.rect[0] - sx, y: n.rect[1] - sy, w: n.rect[2], h: n.rect[3] }),
    size: (n) => ({ w: n.rect[2], h: n.rect[3] }),
    style: (n) => (key) => n.style[key] ?? BASE_STYLE[key] ?? STYLE_DEFAULTS[key] ?? '',
    imageSrc: (n) => n.attrs['data-current'] ?? '',
    resolve: (href, base) => {
      try {
        return new URL(href, base).href;
      } catch {
        return null;
      }
    },
    media: () => media,
  };
}

const page = (bodyKids, o = {}) => el('html', { rect: [0, 0, 1280, 2000] }, [el('head', {}, [el('title')]), el('body', { rect: [0, 0, 1280, 2000], ...o }, bodyKids)]);
const run = (html, opts = {}) => measure(null, { page: 'front', url: 'https://shop.example.com/', viewport: 1280, height: 800, dom: fakeDom(html, opts), ...opts });
const keys = (box) => {
  const out = [];
  const walk = (n) => {
    out.push(n.key);
    (n.kids ?? []).forEach(walk);
  };
  walk(box.body);
  return out;
};
const find = (box, key) => {
  let found = null;
  const walk = (n) => {
    if (n.key === key) found = n;
    (n.kids ?? []).forEach(walk);
  };
  walk(box.body);
  return found;
};
const valid = (box) => core.pageProblem(box, { page: box.page, width: box.viewport });

// ------------------------------------------------------------ the same rules as the check

test('the lists are the check\'s: styles, defaults, attributes, limits', () => {
  assert.deepEqual(STYLE_KEYS, core.STYLE_KEYS);
  assert.deepEqual(STYLE_DEFAULTS, core.STYLE_DEFAULTS);
  assert.deepEqual(ATTR_KEYS, core.ATTR_KEYS);
  for (const k of ['elements', 'depth', 'text', 'id', 'cls', 'value', 'marks', 'media', 'mediaText']) assert.equal(LIMITS[k], core.LIMITS.page[k], k);
  assert.equal(VERSION, 1);
});

test('marks: what the plugin writes is read, and is what the check takes', () => {
  assert.equal(readMark('wge:content'), 'content');
  assert.equal(readMark(' /wge:content '), '/content');
  assert.equal(readMark('wge:menu primary'), 'menu primary');
  assert.equal(readMark('wge:menu #4'), 'menu #4');
  assert.equal(readMark('wge:widget nav_menu-3'), 'widget nav_menu-3');
  assert.equal(readMark('/wge:widget'), '/widget');
  for (const t of ['wge:menu', 'wge:content x', '/wge:menu primary', 'wge:slider', 'menu primary', 'wge: content', 'wge:menu a b', ' more ', '', null, 'WGE:content']) {
    assert.equal(readMark(t), null, String(t));
  }
  for (const name of Object.keys(core.MARKS)) {
    const open = core.MARKS[name] ? `${name} a-1` : name;
    assert.equal(readMark(`wge:${open}`), open);
    assert.equal(core.markOk(open), true);
    assert.equal(readMark(`/wge:${name}`), `/${name}`);
    assert.equal(core.markOk(`/${name}`), true);
  }
});

// ------------------------------------------------------------ what is written

test('measure: keys follow the document, hidden elements leave gaps', () => {
  const box = run(page([
    el('header', { rect: [0, 0, 1280, 80] }, [
      el('button', { rect: [0, 0, 40, 40], style: { display: 'none' } }, [text('メニュー')]),
      el('nav', { rect: [600, 0, 600, 80] }, [el('a', { attrs: { href: '/about/' }, rect: [600, 20, 80, 20] }, [text('会社概要')])]),
    ]),
    el('script', {}, [text('alert(1)')]),
    el('main', { rect: [0, 80, 1280, 400] }, [el('p', { rect: [0, 80, 1280, 40] }, [text('本文')])]),
  ]));
  assert.deepEqual(keys(box), ['0', '0/0', '0/0/1', '0/0/1/0', '0/2', '0/2/0']);
  assert.equal(find(box, '0/0/1/0').attrs.href, 'https://shop.example.com/about/');
  assert.equal(valid(box), null);
});

test('measure: marks stand between the children, and come up from what is not written', () => {
  const box = run(page([
    comment('wge:sidebar sidebar-1'),
    comment(' an ordinary comment '),
    // A widget whose box has no size: it is not written, its marks stand in its place.
    el('div', { rect: [0, 0, 0, 0] }, [comment('wge:widget empty-1'), comment('/wge:widget')]),
    el('section', { rect: [0, 0, 300, 100] }, [comment('wge:widget text-2'), el('p', { rect: [0, 0, 300, 20] }, [text('お知らせ')]), comment('/wge:widget')]),
    // What is hidden takes its marks with it: a folded menu is not where the menu is. Keys count
    // elements only: the section is the body's second element.
    el('div', { style: { display: 'none' } }, [comment('wge:menu primary'), el('ul'), comment('/wge:menu')]),
    comment('/wge:sidebar'),
  ]));
  assert.deepEqual(box.body.marks, [
    { at: 0, mark: 'sidebar sidebar-1' }, { at: 0, mark: 'widget empty-1' }, { at: 0, mark: '/widget' }, { at: 1, mark: '/sidebar' },
  ]);
  assert.deepEqual(find(box, '0/1').marks, [{ at: 0, mark: 'widget text-2' }, { at: 1, mark: '/widget' }]);
  assert.equal(valid(box), null);
});

test('measure: text, visibility, sizes', () => {
  const long = 'あ'.repeat(LIMITS.text + 10);
  const box = run(page([
    el('p', { rect: [0, 0, 100, 20] }, [text('  一行目\n\t二行目  '), el('br', { rect: [0, 0, 0, 0] }), text(' 続き ')]),
    el('p', { rect: [0, 20, 100, 20] }, [text(long)]),
    // visibility: hidden — its own text is not shown, a child made visible is.
    el('div', { rect: [0, 40, 100, 20], style: { visibility: 'hidden' } }, [text('見えない'), el('span', { rect: [0, 40, 50, 20], style: { visibility: 'visible' } }, [text('見える')])]),
    el('div', { rect: [0, 60, 100, 20], style: { visibility: 'hidden' } }, [text('見えない')]),
    el('span', { rect: [0, 80, 0, 0] }),
    el('hr', { rect: [0, 80, 100, 1] }),
    el('a', { cls: 'skip', attrs: { href: '#primary', class: '  skip-link   screen-reader-text ' }, rect: [-1, -1, 1, 1], style: { position: 'absolute' } }, [text('コンテンツへスキップ')]),
  ]));
  assert.equal(find(box, '0/0').text, '一行目 二行目 続き');
  assert.equal(find(box, '0/1').text.length, LIMITS.text);
  assert.equal(find(box, '0/2').text, undefined);
  assert.equal(find(box, '0/2/0').text, '見える');
  assert.equal(find(box, '0/3'), null);
  assert.equal(find(box, '0/4'), null);
  assert.deepEqual(find(box, '0/5').rect, { x: 0, y: 80, w: 100, h: 1 });
  const skip = find(box, '0/6');
  assert.equal(skip.attrs.href, '#primary');
  assert.equal(skip.cls, 'skip-link screen-reader-text');
  assert.equal(skip.s.position, 'absolute');
  assert.equal(valid(box), null);
});

test('measure: text in its places among the children', () => {
  const box = run(page([
    el('p', { rect: [0, 0, 300, 20] }, [
      text('\n  © 2026 '), el('a', { attrs: { href: '/' }, rect: [60, 0, 40, 20] }, [text('合成の商店')]),
      text('. Powered by '), el('span', { style: { display: 'none' } }, [text('隠れた')]), comment('wge:logo'),
      el('a', { attrs: { href: 'https://wordpress.org/' }, rect: [150, 0, 70, 20] }, [text('WordPress')]), text('.\n'),
    ]),
    el('div', { rect: [0, 20, 300, 40] }, [text('\n  '), el('p', { rect: [0, 20, 300, 20] }, [text('一')]), text('\n  '), el('p', { rect: [0, 40, 300, 20] }, [text('二')]), text('\n')]),
    el('p', { rect: [0, 60, 300, 20] }, [text('子の無い文')]),
  ]));
  const p = find(box, '0/0');
  assert.equal(p.text, '© 2026 . Powered by .');
  assert.deepEqual(p.texts, [{ at: 0, text: '© 2026 ' }, { at: 1, text: '. Powered by ' }, { at: 2, text: '.' }]);
  assert.deepEqual(p.marks, [{ at: 1, mark: 'logo' }]);
  // Only white space between blocks: nothing. No children: text alone.
  assert.equal(find(box, '0/1').texts, undefined);
  assert.equal(find(box, '0/2').texts, undefined);
  assert.equal(valid(box), null);
  const long = run(page([el('p', { rect: [0, 0, 300, 20] }, [text('あ'.repeat(400)), el('b', { rect: [0, 0, 10, 10] }, [text('x')]), text('い'.repeat(400))])]));
  const cut = find(long, '0/0').texts;
  assert.equal(cut.reduce((n, t) => n + t.text.length, 0), LIMITS.text);
  assert.equal(valid(long), null);
});

test('measure: the text in its places as written is what the inference takes (runsOf), and where it is not', () => {
  const box = run(page([
    el('p', { rect: [0, 0, 300, 20] }, [
      text('\n  (c) 2026 '), el('a', { attrs: { href: '/' }, rect: [60, 0, 40, 20] }, [text('Shop')]),
      text('. Powered by '), el('a', { attrs: { href: 'https://wordpress.org/' }, rect: [150, 0, 70, 20] }, [text('WordPress')]), text('.\n'),
    ]),
    // "a<b>x</b> <i>y</i>b": the space alone between the two is not written; the runs still spell the text.
    el('p', { rect: [0, 20, 300, 20] }, [text('a'), el('b', { rect: [10, 20, 10, 20] }, [text('x')]), text(' '), el('i', { rect: [30, 20, 10, 20] }, [text('y')]), text('b')]),
    // Cut at 500 characters, the text and the runs each their own way: not taken (placed as before).
    el('p', { rect: [0, 40, 300, 20] }, [text(`${'x'.repeat(400)} `), el('b', { rect: [0, 40, 10, 10] }, [text('z')]), text(` ${'y'.repeat(400)}`)]),
  ]));
  assert.equal(valid(box), null);
  const taken = (key) => {
    const p = find(box, key);
    return runsOf(p, p.kids.length, cleanWords(p.text));
  };
  assert.deepEqual(taken('0/0'), find(box, '0/0').texts);
  assert.deepEqual(taken('0/1'), [{ at: 0, text: 'a' }, { at: 2, text: 'b' }]);
  assert.equal(find(box, '0/1').text, 'a b');
  assert.equal(find(box, '0/2').text.length, LIMITS.text);
  assert.equal(taken('0/2'), null);
});

test('measure: styles left out when they are the default, a border\'s colour with its width', () => {
  const box = run(page([
    el('div', { rect: [0, 0, 100, 20], style: { borderBottomWidth: '1px', borderBottomColor: 'rgb(1, 2, 3)', borderTopColor: 'rgb(4, 5, 6)', marginTop: '8px', backgroundColor: 'rgb(255, 255, 255)' } }),
  ]));
  const s = find(box, '0/0').s;
  assert.equal(s.borderBottomColor, 'rgb(1, 2, 3)');
  assert.equal(s.borderTopColor, undefined);
  assert.equal(s.marginTop, '8px');
  assert.equal(s.marginBottom, undefined);
  assert.equal(s.position, undefined);
  assert.equal(s.display, 'block');
  assert.equal(s.color, 'rgb(0, 0, 0)');
  assert.equal(core.styleOf(find(box, '0/0'), 'marginBottom'), '0px');
});

test('measure: addresses — links resolved, pictures only from http(s), long ones left out', () => {
  const box = run(page([
    el('img', { attrs: { src: 'data:image/png;base64,AAAA', alt: '写真', 'data-current': 'https://shop.example.com/a-640.jpg' }, rect: [0, 0, 100, 100] }),
    el('img', { attrs: { src: 'data:image/png;base64,AAAA' }, rect: [0, 100, 100, 100] }),
    el('a', { attrs: { href: `/${'x'.repeat(LIMITS.value)}` }, rect: [0, 200, 100, 20] }, [text('長い')]),
    el('a', { attrs: { href: 'mailto:shop@example.com', onclick: 'x()' }, rect: [0, 220, 100, 20] }, [text('メール')]),
  ]));
  assert.deepEqual(find(box, '0/0').attrs, { src: 'https://shop.example.com/a-640.jpg', alt: '写真' });
  assert.equal(find(box, '0/1').attrs, undefined);
  assert.equal(find(box, '0/2').attrs, undefined);
  assert.deepEqual(find(box, '0/3').attrs, { href: 'mailto:shop@example.com' });
});

test('measure: links of schemes that run are not written (the check refuses them)', () => {
  const box = run(page([
    el('a', { attrs: { href: 'javascript:alert(1)' }, rect: [0, 0, 100, 20] }, [text('a')]),
    el('a', { attrs: { href: ' java\tscript:x' }, rect: [0, 20, 100, 20] }, [text('b')]),
    el('a', { attrs: { href: 'data:text/html,x' }, rect: [0, 40, 100, 20] }, [text('c')]),
    el('a', { attrs: { href: 'tel:0120000000' }, rect: [0, 60, 100, 20] }, [text('d')]),
  ]));
  assert.equal(find(box, '0/0').attrs, undefined);
  assert.equal(find(box, '0/1').attrs, undefined);
  assert.equal(find(box, '0/2').attrs, undefined);
  assert.deepEqual(find(box, '0/3').attrs, { href: 'tel:0120000000' });
  assert.equal(valid(box), null);
});

test('measure: coordinates from the page\'s top, however it is scrolled', () => {
  const html = page([el('div', { rect: [10, 300, 100, 20] })]);
  const a = run(html);
  const b = run(html, { scroll: [0, 250] });
  assert.deepEqual(find(a, '0/0').rect, { x: 10, y: 300, w: 100, h: 20 });
  assert.deepEqual(find(b, '0/0').rect, find(a, '0/0').rect);
  const c = run(page([el('div', { rect: [10.04, 300.06, 100.25, 20] })]));
  assert.deepEqual(find(c, '0/0').rect, { x: 10, y: 300.1, w: 100.3, h: 20 });
});

test('measure: the page and its media', () => {
  const box = run(page([el('div')]), { media: ['(max-width: 768px)', 'print'] });
  assert.equal(box.version, 1);
  assert.equal(box.page, 'front');
  assert.equal(box.viewport, 1280);
  assert.equal(box.height, 800);
  assert.equal(box.url, 'https://shop.example.com/');
  assert.deepEqual(box.media, ['(max-width: 768px)', 'print']);
  assert.deepEqual(box.size, { w: 1280, h: 2000 });
  assert.equal(box.truncated, undefined);
});

test('measure: past the limits the page is cut and says so, and still passes the check', () => {
  const many = run(page(Array.from({ length: LIMITS.elements + 5 }, () => el('span', { rect: [0, 0, 1, 1] }))));
  assert.equal(many.truncated, true);
  assert.equal(keys(many).length, LIMITS.elements);
  assert.equal(valid(many), null);
  let deep = el('div', { rect: [0, 0, 1, 1] });
  for (let i = 0; i < LIMITS.depth + 5; i++) deep = el('div', { rect: [0, 0, 1, 1] }, [deep]);
  const tall = run(page([deep]));
  assert.equal(tall.truncated, true);
  assert.equal(Math.max(...keys(tall).map((k) => k.split('/').length)), LIMITS.depth);
  assert.equal(valid(tall), null);
  const marks = run(page(Array.from({ length: LIMITS.marks + 1 }, () => comment('wge:logo'))));
  assert.equal(marks.body.marks.length, LIMITS.marks);
  assert.equal(marks.truncated, true);
  assert.equal(valid(marks), null);
});

test('the plugin carries this file, byte for byte', () => {
  const mine = readFileSync(new URL('./classic-measure.mjs', import.meta.url));
  const copy = readFileSync(new URL('../wp-exporter/assets/classic-measure.js', import.meta.url));
  assert.ok(mine.equals(copy), 'packages/wp-exporter/assets/classic-measure.js is not a copy of packages/editor/classic-measure.mjs');
});
