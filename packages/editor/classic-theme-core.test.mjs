// Tests of inferring a classic theme's look from its measured pages (docs/design/classic-theme-
// import.md §2.8, E2a): the hand-made samples (packages/source/fixtures/classic-theme/cases.json and
// the migration plugin's sample export) give the sources, theme values and report written there;
// every source reads back as itself; every box showing words or a picture is used or reported; the
// sections come out the same with and without the plugin's marks, and with names only.
//
// WGE_CLASSIC_CORE (a path beside this file) tests another copy of the core instead: how the broken
// copies of §2.8 were run.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { validateTheme } from '../source/js/render.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { pageProblem, readFile } from './wp-export-core.mjs';

const { cleanWords, groupGaps, inferClassicTheme, linkTarget, nearestToken, uncovered } = await import(new URL(process.env.WGE_CLASSIC_CORE ?? './classic-theme-core.mjs', import.meta.url));

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const schema = JSON.parse(read('../source/schema.json'));
const defaults = JSON.parse(read('../source/theme.default.json'));
const fonts = JSON.parse(read('../source/fonts.json')).fonts;
const fmt = createSourceFormat(schema);
const { cases } = JSON.parse(read('../source/fixtures/classic-theme/cases.json'));
const DATE = '2026-12-11';
const HEAD = `<!-- WordPress のテーマ（従来型）から変換（試験提供）・${DATE} -->`;
const plain = (v) => JSON.parse(JSON.stringify(v));
const opts = { schema, defaults, fonts, date: DATE };

// A case's files read as the export's checker reads them (each must be one it takes).
const EXPORT_NAMES = { site: 'site/site.json', menus: 'site/menus.json', widgets: 'site/widgets.json' };
function load(c) {
  const at = (f) => readFileSync(new URL(`../source/fixtures/${c.dir}/${f}`, import.meta.url));
  const data = { manifest: null, site: null, menus: null, widgets: null, pages: {} };
  if (c.files.manifest) data.manifest = JSON.parse(at(c.files.manifest).toString('utf8'));
  for (const k of ['site', 'menus', 'widgets']) {
    if (!c.files[k]) continue;
    const r = readFile(EXPORT_NAMES[k], new Uint8Array(at(c.files[k])), { wxrFiles: 2 });
    assert.ok(r.ok, `${c.dir}/${c.files[k]}: ${r.why}`);
    data[k] = r.value;
  }
  for (const [name, f] of Object.entries(c.files.pages)) {
    const r = readFile(`pages/${name}.json`, new Uint8Array(at(f)));
    assert.ok(r.ok, `${c.dir}/${f}: ${r.why}`);
    data.pages[name] = r.value;
  }
  return data;
}
const lineOf = (l) => `${l.code}/${l.area}/${l.kind}: ${l.title}`;
const sourceOf = (lines) => (lines === null ? null : `${HEAD}\n${lines.join('\n')}\n`);
const roundTrips = (src) => fmt.serializeCanonical(fmt.parse(src)) === src;

// What the sources hold, read back by the parser: their words, and the pictures' alternative texts.
function shownWords(r) {
  const out = [];
  const visit = (n) => {
    if (n.type === 'text') out.push(n.value);
    if (n.props?.alt) out.push(n.props.alt);
    (n.children ?? []).forEach(visit);
  };
  for (const part of [r.header, r.footer, r.top].filter(Boolean)) visit(fmt.parse(part.source));
  return out.join(' | ');
}
// Every box said to be used shows up: its own words in a source, its picture in the list of pictures.
// (Not the core's own bookkeeping read back: the sources themselves, parsed again.)
function usedShows(data, r) {
  const words = shownWords(r);
  const missing = [];
  for (const [name, keys] of Object.entries(r.used)) {
    const byKey = new Map();
    const walk = (n) => {
      byKey.set(n.key, n);
      (n.kids ?? []).forEach(walk);
    };
    walk(data.pages[name].body);
    for (const k of keys) {
      const box = byKey.get(k);
      const own = cleanWords(box.text);
      if (box.tag === 'img' ? !r.images.some((i) => i.key === k) : own !== '' && !words.includes(own)) missing.push(`${name} ${k} ${own}`);
    }
  }
  return missing;
}

// ------------------------------------------------------------ the samples

for (const c of cases) {
  test(`sample: ${c.name}`, () => {
    const data = load(c);
    const r = inferClassicTheme(data, opts);
    assert.equal(r.reference, c.reference);
    assert.equal(r.header?.source ?? null, sourceOf(c.header), 'header');
    assert.equal(r.footer?.source ?? null, sourceOf(c.footer), 'footer');
    assert.equal(r.top?.source ?? null, sourceOf(c.top), 'top');
    if (c.top !== null) assert.deepEqual(r.top.sections.map((s) => s.inside), c.topSections);
    for (const part of [r.header, r.footer, r.top].filter(Boolean)) assert.ok(roundTrips(part.source), part.source);
    // The theme: these values change, these were read and are as they were, and it is a theme.
    assert.deepEqual(Object.fromEntries(r.theme.changes.map((x) => [x.key, x.to])), c.changes);
    assert.deepEqual([...r.theme.same].sort(), [...c.same].sort());
    assert.equal(r.theme.refusal, null);
    validateTheme(schema, r.theme.theme);
    for (const x of r.theme.changes) assert.ok(x.basis.length > 0, x.key);
    assert.equal(r.theme.fonts.find((f) => f.slot === 'body')?.candidate?.id, c.font);
    // The report: every line, each with why; nothing left over; every box used or reported.
    assert.deepEqual(r.report.map(lineOf).sort(), [...c.report].sort());
    for (const l of r.report) assert.ok(l.why.length > 0 && ['skip', 'guess', 'round', 'choose'].includes(l.kind), lineOf(l));
    assert.deepEqual(uncovered(data, r), []);
    assert.ok(!r.report.some((l) => l.code === 'unhandled'));
    assert.deepEqual(usedShows(data, r), []);
    assert.equal(r.images.length, c.images);
  });
}

test('the same input gives the same result, and the input is not changed', () => {
  const data = load(cases[0]);
  const before = plain(data);
  const a = inferClassicTheme(data, opts);
  const b = inferClassicTheme(data, opts);
  assert.deepEqual(a, b);
  assert.deepEqual(data, before);
});

// ------------------------------------------------------------ the sections without the plugin's marks

const P0 = cases[0];
const stripped = (data, change) => {
  const out = plain(data);
  for (const box of Object.values(out.pages)) {
    const walk = (n) => {
      change(n);
      (n.kids ?? []).forEach(walk);
    };
    walk(box.body);
  }
  return out;
};
const noMarks = (n) => delete n.marks;
const noLandmarks = (n) => {
  noMarks(n);
  if (['header', 'footer', 'main', 'aside', 'section', 'article'].includes(n.tag)) n.tag = 'div';
};
const noNames = (n) => {
  noLandmarks(n);
  delete n.id;
  delete n.cls;
};

test('without the marks: the same sections from the landmarks, and said', () => {
  const data = load(P0);
  const marked = inferClassicTheme(data, opts);
  const bare = stripped(data, noMarks);
  const r = inferClassicTheme(bare, opts);
  assert.equal(r.header.source, marked.header.source);
  assert.equal(r.footer.source, marked.footer.source);
  assert.equal(r.top.source, marked.top.source);
  assert.ok(r.report.some((l) => l.code === 'no-marks'));
  assert.ok(!marked.report.some((l) => l.code === 'no-marks'));
  // The sidebar is found by its landmark, its widgets' names unknown.
  assert.ok(r.report.some((l) => l.code === 'sidebar' && l.title === 'サイドバー'));
  assert.deepEqual(uncovered(bare, r), []);
  assert.ok(!r.report.some((l) => l.code === 'unhandled'));
  assert.deepEqual(usedShows(bare, r), []);
});

test('without marks or landmarks: the names, matched whole (#primary is not #primary-menu)', () => {
  const data = load(P0);
  const marked = inferClassicTheme(data, opts);
  const bare = stripped(data, noLandmarks);
  const r = inferClassicTheme(bare, opts);
  assert.equal(r.header.source, marked.header.source);
  assert.equal(r.footer.source, marked.footer.source);
  assert.equal(r.top.source, marked.top.source);
  assert.ok(r.report.some((l) => l.code === 'sidebar'));
  assert.deepEqual(uncovered(bare, r), []);
  assert.ok(!r.report.some((l) => l.code === 'unhandled'));
  assert.deepEqual(usedShows(bare, r), []);
});

test('without marks, landmarks or names: the first band is the header and the last the footer', () => {
  const data = load(P0);
  const marked = inferClassicTheme(data, opts);
  const bare = stripped(data, noNames);
  const r = inferClassicTheme(bare, opts);
  assert.equal(r.header.source, marked.header.source);
  assert.equal(r.footer.source, marked.footer.source);
  // Nothing says which column is a sidebar: it is converted with the body, and nothing is lost.
  assert.ok(!r.report.some((l) => l.code === 'sidebar'));
  assert.ok(r.top.source.includes('年末年始は 12 月 29 日から休みます。'));
  assert.ok(roundTrips(r.top.source));
  assert.deepEqual(uncovered(bare, r), []);
  assert.ok(!r.report.some((l) => l.code === 'unhandled'));
  assert.deepEqual(usedShows(bare, r), []);
});

test('bands that are more than wrappers: their own words, a lone line, a menu of their own', () => {
  const data = load(P0);
  const marked = inferClassicTheme(data, opts);
  const footer = (box) => box.body.kids[1].kids[2];
  // The footer's own words beside its boxes.
  // (On every page: a page whose footer differs from the others' is not the one the parts come from.)
  const words = plain(data);
  for (const [name, box] of Object.entries(words.pages)) if (name.endsWith('-1280')) footer(box).text = '営業時間は 10 時から 18 時';
  let r = inferClassicTheme(words, opts);
  assert.equal(r.reference, 'front-1280');
  assert.ok(r.footer.source.includes('<Text>営業時間は 10 時から 18 時</Text>'));
  assert.ok(r.report.some((l) => l.code === 'words-order' && l.area === 'footer'));
  assert.deepEqual(usedShows(words, r), []);
  // A lone line, and a menu of its own, below the footer: each its own section of the footer.
  const more = plain(data);
  for (const [name, box] of Object.entries(more.pages)) {
    if (!name.endsWith('-1280')) continue;
    const site = box.body.kids[1];
    const y = footer(box).rect.y + footer(box).rect.h;
    site.kids.push({ key: '0/1/3', tag: 'p', cls: 'legal', rect: { x: 90, y, w: 1100, h: 20 }, s: { fontSize: '12px', textAlign: 'center' }, text: '登録番号 T0000000000000' });
    site.kids.push({ key: '0/1/4', tag: 'nav', attrs: { 'aria-label': 'サイトマップ' }, rect: { x: 90, y: y + 24, w: 1100, h: 28 }, kids: [
      { key: '0/1/4/0', tag: 'a', attrs: { href: 'https://shop.example.com/sitemap/' }, rect: { x: 90, y: y + 24, w: 96, h: 28 }, s: { display: 'inline' }, text: 'サイトマップ' }] });
  }
  r = inferClassicTheme(more, opts);
  assert.equal(r.reference, 'front-1280');
  assert.ok(r.footer.source.startsWith(marked.footer.source.trimEnd()));
  assert.ok(r.footer.source.includes('<Text size="sm" align="center">登録番号 T0000000000000</Text>'));
  assert.ok(r.footer.source.includes('<Nav aria-label="サイトマップ" narrow="list" current="auto">'));
  assert.deepEqual(uncovered(more, r), []);
  assert.deepEqual(usedShows(more, r), []);
  assert.ok(!r.report.some((l) => l.code === 'unhandled'));
});

test('a slider by its boxes run off the side, a menu whose location has another name', () => {
  const c = cases.find((x) => x.dir.endsWith('center-logo'));
  const data = load(c);
  const plainSlider = plain(data);
  const walk = (n) => {
    if (n.cls === 'hero-slider') n.cls = 'hero';
    (n.kids ?? []).forEach(walk);
  };
  walk(plainSlider.pages['front-1280'].body);
  const r = inferClassicTheme(plainSlider, opts);
  assert.ok(r.report.some((l) => l.code === 'slider' && l.area === 'top'));
  assert.equal(r.top.source, inferClassicTheme(data, opts).top.source);
  // The plugin's location names are the theme's own: a menu above the body is the header's.
  const p0 = load(P0);
  const renamed = plain(p0);
  for (const box of Object.values(renamed.pages)) {
    const rename = (n) => {
      for (const m of n.marks ?? []) if (m.mark === 'menu primary') m.mark = 'menu global';
      (n.kids ?? []).forEach(rename);
    };
    rename(box.body);
  }
  renamed.menus.locations[0].location = 'global';
  assert.equal(inferClassicTheme(renamed, opts).header.source, inferClassicTheme(p0, opts).header.source);
});

test('a header unlike the other pages\' is said, and the one most pages share is used', () => {
  const data = load(P0);
  const changed = plain(data);
  const walk = (n) => {
    if (n.cls === 'site-description') n.text = 'トップだけの文';
    (n.kids ?? []).forEach(walk);
  };
  walk(changed.pages['front-1280'].body);
  const r = inferClassicTheme(changed, opts);
  assert.equal(r.reference, 'page-1280');
  assert.ok(r.header.source.includes('町の小さなお店です'));
  assert.ok(r.report.some((l) => l.code === 'part-differs' && l.page === 'front-1280' && l.area === 'header'));
  assert.deepEqual(uncovered(changed, r), []);
  assert.ok(!r.report.some((l) => l.code === 'unhandled'));
  assert.deepEqual(usedShows(changed, r), []);
});

test('the front page showing posts: no top page, said', () => {
  const data = load(P0);
  const posts = plain(data);
  posts.site.front = { show: 'posts' };
  const r = inferClassicTheme(posts, opts);
  assert.equal(r.top, null);
  assert.ok(r.report.some((l) => l.code === 'front-posts'));
  assert.deepEqual(uncovered(posts, r), []);
  assert.ok(!r.report.some((l) => l.code === 'unhandled'));
});

test('a page whose boxes are not the export\'s shape is not read, and said', () => {
  const data = load(P0);
  const bad = plain(data);
  bad.pages['front-1280'].body.kids[0].key = '0/9/9';
  assert.notEqual(pageProblem(bad.pages['front-1280'], { page: 'front', width: 1280 }), null);
  const r = inferClassicTheme(bad, opts);
  assert.ok(r.report.some((l) => l.code === 'page-refused' && l.page === 'front-1280'));
  // The other pages still give the parts (of the same ones, the fixed page's first).
  assert.equal(r.reference, 'page-1280');
  assert.deepEqual(uncovered(bad, r), []);
  assert.ok(r.header !== null && roundTrips(r.header.source));
});

test('nothing measured: nothing made, and said', () => {
  for (const data of [null, {}, { pages: {} }, { pages: { 'front-375': null } }]) {
    const r = inferClassicTheme(data, opts);
    assert.equal(r.header, null);
    assert.equal(r.footer, null);
    assert.equal(r.top, null);
    assert.equal(r.theme, null);
    assert.ok(r.report.some((l) => l.code === 'no-pages'));
  }
});

// ------------------------------------------------------------ what must not get through

test('hostile words and addresses: written as words, refused or kept as another site\'s', () => {
  const c = cases.find((x) => x.dir.endsWith('hostile'));
  const r = inferClassicTheme(load(c), opts);
  const all = [r.header, r.footer, r.top].map((p) => p.source).join('\n');
  assert.ok(!/javascript:/i.test(all));
  assert.ok(!all.includes('#top'));
  // The sample's links of schemes that run are gone (the measuring does not write them and the export's
  // check refuses a page with one: wp-export-core.test.mjs); the core still refuses them (linkTarget).
  const front = readFileSync(new URL(`../source/fixtures/${c.dir}/front-1280.json`, import.meta.url), 'utf8');
  assert.ok(!/javascript:/i.test(front));
  // Every comment is the head or a picture's, closed once.
  for (const m of all.matchAll(/<!--([\s\S]*?)-->/g)) assert.ok(!m[1].includes('--') || m[1].includes('%3E') || m[1].includes('WordPress のテーマ'), m[0]);
  assert.ok(!/<script/i.test(all.replace(/&lt;script/g, '')));
  // The look-alike domain is another site: kept whole, never made this site's path.
  assert.ok(all.includes('href="https://shop.example.com.evil.example/"'));
  const doc = fmt.parse(r.top.source);
  assert.equal(doc.children.filter((n) => n.type !== 'comment').length, 1);
});

// ------------------------------------------------------------ the rules

test('the nearest token: a tie goes to the smaller (align.md §4.1)', () => {
  const scale = [['none', 0], ['xs', 4], ['sm', 8], ['md', 16], ['lg', 32], ['xl', 48]];
  assert.equal(nearestToken(12, scale).name, 'sm');
  assert.equal(nearestToken(24, scale).name, 'md');
  assert.equal(nearestToken(13, scale).name, 'md');
  assert.equal(nearestToken(40, scale).name, 'lg');
  assert.equal(nearestToken(100, scale).name, 'xl');
  assert.equal(nearestToken(0, scale).name, 'none');
});

test('gaps: one group within 25%, else cut at the large gaps', () => {
  assert.deepEqual(groupGaps([22, 26]), { gap: 24, parts: [0, 1, 2] });
  assert.deepEqual(groupGaps([16, 16, 16]), { gap: 16, parts: [0, 1, 2, 3] });
  assert.deepEqual(groupGaps([12, 4]), { gap: 12, parts: [0, { gap: 4, parts: [1, 2] }] });
  assert.deepEqual(groupGaps([4, 24, 4]), { gap: 24, parts: [{ gap: 4, parts: [0, 1] }, { gap: 4, parts: [2, 3] }] });
  assert.deepEqual(groupGaps([]), { gap: null, parts: [0] });
});

test('links: this site\'s pages by origin and path, others kept, the rest refused', () => {
  const home = 'https://shop.example.com';
  assert.deepEqual(linkTarget('https://shop.example.com/company/', home), { href: '/company/' });
  assert.deepEqual(linkTarget('https://shop.example.com', home), { href: '/' });
  assert.deepEqual(linkTarget('/contact/?a=1#form', home, 'https://shop.example.com/x/'), { href: '/contact/?a=1#form' });
  assert.deepEqual(linkTarget('https://shop.example.com.evil.example/', home), { href: 'https://shop.example.com.evil.example/' });
  assert.deepEqual(linkTarget('http://shop.example.com/a/', home), { href: 'http://shop.example.com/a/' });
  assert.deepEqual(linkTarget('https://example.org/x y', home), { href: 'https://example.org/x%20y' });
  assert.deepEqual(linkTarget('mailto:info@example.com', home), { href: 'mailto:info@example.com' });
  assert.ok(linkTarget('javascript:alert(1)', home).refused);
  assert.ok(linkTarget('JaVaScRiPt:alert(1)', home).refused);
  assert.ok(linkTarget('data:text/html,x', home).refused);
  assert.ok(linkTarget('#top', home).refused);
  assert.ok(linkTarget('', home).refused);
  // A site in a folder: only what is under it is this site's.
  assert.deepEqual(linkTarget('https://example.com/shop/about/', 'https://example.com/shop'), { href: '/about/' });
  assert.deepEqual(linkTarget('https://example.com/shopping/', 'https://example.com/shop'), { href: 'https://example.com/shopping/' });
});

test('measured words: no control characters, no lone surrogates, one space for a run', () => {
  assert.equal(cleanWords(' a\u0007b \n\t c '), 'a b c');
  assert.equal(cleanWords('x\ud800y'), 'x\ufffdy');
  assert.equal(cleanWords('\ud83d\ude00'), '\ud83d\ude00');
  assert.equal(cleanWords(null), '');
});
