import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { applyLook, keepLook, LOOK_KEY, LOOKS, readLook } from './look.mjs';

const memory = () => {
  const m = new Map();
  return { getItem: (k) => (m.has(k) ? m.get(k) : null), setItem: (k, v) => m.set(k, String(v)), removeItem: (k) => m.delete(k), m };
};
const refusing = () => ({ getItem() { throw new Error('denied'); }, setItem() { throw new Error('denied'); }, removeItem() { throw new Error('denied'); } });
const element = () => {
  const attrs = new Map();
  return { setAttribute: (k, v) => attrs.set(k, v), removeAttribute: (k) => attrs.delete(k), getAttribute: (k) => attrs.get(k) ?? null, attrs };
};

test('a look is kept on this browser and put on the page; automatic keeps nothing', () => {
  const storage = memory();
  const root = element();
  assert.equal(readLook(storage), 'auto');
  assert.equal(keepLook('dark', { storage, root }), true);
  assert.equal(storage.getItem(LOOK_KEY), 'dark');
  assert.equal(root.getAttribute('data-look'), 'dark');
  assert.equal(readLook(storage), 'dark');
  keepLook('light', { storage, root });
  assert.equal(root.getAttribute('data-look'), 'light');
  keepLook('auto', { storage, root });
  assert.equal(storage.m.has(LOOK_KEY), false, 'automatic leaves nothing kept');
  assert.equal(root.getAttribute('data-look'), null);
  assert.equal(readLook(storage), 'auto');
  // Anything else is automatic.
  keepLook('sepia', { storage, root });
  assert.equal(storage.m.has(LOOK_KEY), false);
  storage.setItem(LOOK_KEY, 'Dark');
  assert.equal(readLook(storage), 'auto');
  assert.deepEqual(LOOKS, ['auto', 'light', 'dark']);
});

test('a browser that refuses its storage: the page still takes the look, and it is said not to be kept', () => {
  const root = element();
  assert.equal(readLook(refusing()), 'auto');
  assert.equal(keepLook('dark', { storage: refusing(), root }), false);
  assert.equal(root.getAttribute('data-look'), 'dark');
  applyLook('auto', root);
  assert.equal(root.getAttribute('data-look'), null);
});

test('look-boot.js puts the kept look on the page before it is drawn, with look.mjs\'s key, and follows other tabs', () => {
  const src = readFileSync(new URL('./look-boot.js', import.meta.url), 'utf8');
  assert.match(src, new RegExp(`var KEY = '${LOOK_KEY}';`));
  const run = (stored, { refuse = false } = {}) => {
    const root = element();
    const listeners = {};
    const storage = refuse ? refusing() : memory();
    if (!refuse && stored !== undefined) storage.setItem(LOOK_KEY, stored);
    runInNewContext(src, { document: { documentElement: root }, window: { localStorage: storage, addEventListener: (type, f) => { listeners[type] = f; } } });
    return { root, listeners };
  };
  assert.equal(run('dark').root.getAttribute('data-look'), 'dark');
  assert.equal(run('light').root.getAttribute('data-look'), 'light');
  assert.equal(run(undefined).root.getAttribute('data-look'), null);
  assert.equal(run('blue').root.getAttribute('data-look'), null);
  assert.equal(run(undefined, { refuse: true }).root.getAttribute('data-look'), null, 'storage refused: no error, the device\'s look');
  // Chosen in another tab: taken at once; another key is not.
  const { root, listeners } = run('dark');
  listeners.storage({ key: 'other', newValue: 'light' });
  assert.equal(root.getAttribute('data-look'), 'dark');
  listeners.storage({ key: LOOK_KEY, newValue: 'light' });
  assert.equal(root.getAttribute('data-look'), 'light');
  listeners.storage({ key: LOOK_KEY, newValue: null });
  assert.equal(root.getAttribute('data-look'), null);
});

test('every page of the editor reads look-boot.js in its head, before its stylesheet is used', () => {
  const dir = new URL('.', import.meta.url);
  const pages = readdirSync(dir).filter((f) => f.endsWith('.html'));
  assert.ok(pages.length >= 20);
  for (const f of pages) {
    const html = readFileSync(new URL(f, dir), 'utf8');
    const head = html.slice(0, html.indexOf('</head>'));
    assert.match(head, /<script src="look-boot\.js"><\/script>/, f);
    // Before any module (they run after the page is drawn) and right after the stylesheet.
    assert.ok(head.indexOf('look-boot.js') < (head.indexOf('type="module"') === -1 ? Infinity : head.indexOf('type="module"')), f);
  }
});

test('editor.css: the dark colours are the same for the device\'s choice and for the person\'s, and name every light one', () => {
  const css = readFileSync(new URL('./editor.css', import.meta.url), 'utf8');
  const block = (re) => {
    const m = re.exec(css);
    assert.ok(m, String(re));
    return Object.fromEntries([...m[1].matchAll(/(--[a-z-]+|color-scheme):\s*([^;]+);/g)].map((x) => [x[1], x[2].trim()]));
  };
  const light = block(/^:root \{([\s\S]*?)^\}/m);
  // Both dark blocks are for screens only: a printed page (the recovery codes) stays light.
  const device = block(/^@media screen and \(prefers-color-scheme: dark\) \{\n {2}:root:not\(\[data-look="light"\]\) \{([\s\S]*?)\n {2}\}\n\}/m);
  const chosen = block(/^@media screen \{\n {2}:root\[data-look="dark"\] \{([\s\S]*?)\n {2}\}\n\}/m);
  assert.equal([...css.matchAll(/data-look="dark"|prefers-color-scheme: dark/g)].length, 2, 'no other dark block');
  assert.deepEqual(device, chosen);
  assert.equal(chosen['color-scheme'], 'dark');
  assert.equal(light['color-scheme'], 'light');
  // Every colour of the light look has its dark one, but those that stay (the frames' paper, the font).
  const stay = ['--canvas', '--mono'];
  assert.deepEqual(Object.keys(light).filter((k) => !stay.includes(k)).sort(), Object.keys(chosen).sort());
  // What stands on the site's paper has every light colour again (the light look whatever the editor's).
  const paper = block(/^\.overlay, \.insert-point, \.walk-to, \.cti-old-box, \.cti-frame-box \{([\s\S]*?)^\}/m);
  assert.deepEqual(paper, Object.fromEntries(Object.entries(light).filter(([k]) => k !== '--mono')));
  // No colour of a screen is written as a value outside these (but those kept on purpose: a QR code's
  // white, printing, the light look fixed on the site's paper, and what is drawn over the old site's outline).
  const body = css.slice(css.indexOf('.overlay, .insert-point'));
  const rest = body.slice(body.indexOf('}') + 1).replace(/\/\*[\s\S]*?\*\//g, '');
  // A colour in a declaration (property: … #rrggbb), not an id in a selector (#add-user).
  const hex = [...rest.matchAll(/^.*(?:\{|;|^)\s*[a-z-]+\s*:[^;{}]*#[0-9a-fA-F]{3,8}(?![-\w]).*$/gm)].map((m) => m[0].trim().split(' {')[0]);
  assert.deepEqual(hex, [
    '.box.target', '.guide', '.guide.align.v', '.guide.align.h', '.enroll-qr', 'body.printing-codes',
    '.cti-box', '.cti-box.cti-picture', '.cti-mark',
  ]);
});
