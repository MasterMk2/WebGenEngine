// Tests of inferring a classic theme's look from its measured pages (docs/design/classic-theme-
// import.md §2.8, E2a; §2.9, E2b): the hand-made samples (packages/source/fixtures/classic-theme/
// cases.json and the migration plugin's sample export) give the sources, layouts, sidebars, theme
// values and report written there; every source reads back as itself; every layout is one of its kind
// (templateProblem) and every sidebar a part (definitionProblem); every box showing words or a picture
// is used, filled by the server or reported; no layout or sidebar holds the words of one post; the
// sections come out the same with and without the plugin's marks, and with names only.
//
// WGE_CLASSIC_CORE (a path beside this file) tests another copy of the core instead: how the broken
// copies of §2.8 and §2.9 were run.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createParts } from '../source/js/parts.mjs';
import { validateTheme } from '../source/js/render.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { createTemplates } from '../source/js/templates.mjs';
import { pageProblem, readFile } from './wp-export-core.mjs';

const { cleanWords, columnSizes, groupGaps, headingLook, inferClassicTheme, linkTarget, nearestToken, runsOf, uncovered } = await import(new URL(process.env.WGE_CLASSIC_CORE ?? './classic-theme-core.mjs', import.meta.url));

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const schema = JSON.parse(read('../source/schema.json'));
const defaults = JSON.parse(read('../source/theme.default.json'));
const fonts = JSON.parse(read('../source/fonts.json')).fonts;
const fmt = createSourceFormat(schema);
const templates = createTemplates(schema);
const parts = createParts(schema);
const KINDS = ['post', 'posts', 'page', 'front'];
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

// Every source made: the parts, the top page, the layouts and the sidebars.
const layoutsOf = (r) => KINDS.map((k) => r.layouts?.[k]).filter(Boolean);
const sourcesOf = (r) => [r.header, r.footer, r.top, ...layoutsOf(r), ...(r.sidebars ?? [])].filter(Boolean).map((p) => p.source);
// What sources hold, read back by the parser: their words, and the pictures' alternative texts.
function wordsIn(sources) {
  const out = [];
  const visit = (n) => {
    if (n.type === 'text') out.push(n.value);
    if (n.props?.alt) out.push(n.props.alt);
    (n.children ?? []).forEach(visit);
  };
  for (const src of sources) visit(fmt.parse(src));
  return out.join(' | ');
}
const shownWords = (r) => wordsIn(sourcesOf(r));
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
      // (Words measured in their places among the children (texts): each run shows up in its place.)
      const runs = Array.isArray(box.texts) && box.texts.length > 0 ? box.texts.map((t) => cleanWords(t.text)) : [own];
      if (box.tag === 'img' ? !r.images.some((i) => i.key === k) : own !== '' && !runs.every((w) => words.includes(w))) missing.push(`${name} ${k} ${own}`);
    }
  }
  return missing;
}

// A post's body as the blog writes it (blog.md §7), and a page's: what a layout's Content takes.
const POST = fmt.parse('<Section padding="lg" width="narrow">\n  <Stack gap="md">\n    <Heading level="1">題名</Heading>\n    <Text>本文です。</Text>\n  </Stack>\n</Section>\n');
// The layouts and sidebars, held to the rules the server holds them to when they are saved (each
// layout one of its kind, each sidebar a part's definition and no layout's), and put together as the
// server writes a page: the page in its layout, then the sidebars in place of their Parts.
function layoutsHold(r) {
  const defs = Object.fromEntries((r.sidebars ?? []).map((s) => [s.name, fmt.parse(s.source)]));
  for (const [name, def] of Object.entries(defs)) {
    assert.equal(templates.templateProblem(def, null), null, `sidebar ${name}`);
    assert.equal(parts.definitionProblem(def), null, `sidebar ${name}`);
  }
  for (const kind of KINDS) {
    const l = r.layouts?.[kind];
    if (!l) continue;
    assert.ok(roundTrips(l.source), l.source);
    const doc = fmt.parse(l.source);
    assert.equal(templates.templateProblem(doc, kind), null, `${kind}: ${l.source}`);
    const page = templates.expandTemplate(doc, kind === 'posts' ? null : POST);
    const whole = parts.expandParts(page, defs);
    assert.ok(!JSON.stringify(whole).includes('"type":"Part"'), kind);
    assert.ok(!JSON.stringify(whole).includes('"type":"Content"'), kind);
  }
}
const rolesOf = (r) => (r.roles ?? []).map((x) => `${x.page} ${x.key} ${x.part}`).sort();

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
    // The fixed pages' sections' width for the import of the posts and pages (B14): normal (null) unless said.
    assert.equal(r.pageWidth, c.pageWidth ?? null, 'pageWidth');
    for (const part of [r.header, r.footer, r.top].filter(Boolean)) assert.ok(roundTrips(part.source), part.source);
    // The layouts and sidebars (E2b): as written, of their kind, and put together without a fault.
    for (const kind of KINDS) {
      const want = c.layouts[kind];
      const got = r.layouts[kind];
      assert.equal(got?.source ?? null, want === null ? null : sourceOf(want.source), `layout ${kind}`);
      if (want !== null) assert.equal(got.sidebar, want.sidebar, `layout ${kind}: sidebar`);
    }
    assert.deepEqual(r.sidebars.map((s) => [s.name, s.source]), c.sidebars.map((s) => [s.name, sourceOf(s.source)]));
    layoutsHold(r);
    assert.deepEqual(rolesOf(r), [...c.roles].sort());
    // No layout, sidebar, header or footer holds the words of one post or page (they are filled).
    const kept = wordsIn(sourcesOf(r).filter((s) => s !== r.top?.source));
    for (const w of c.dynamic) assert.ok(!kept.includes(w), `「${w}」`);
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

// The first three headings' sizes (fontSize.h1-h3, rendering.md §8): the pages' own headings, out of
// the header and footer bands found (not by their tags), a sidebar, a list's posts and what a layout
// leaves out of a post (its comments, related posts).
test('heading sizes: the pages\' own, not the site\'s header or footer, a sidebar, a list\'s posts or comments', () => {
  const basis = (r, key) => r.theme.changes.find((x) => x.key === key)?.basis ?? null;
  const p0 = load(cases.find((x) => x.dir === 'wp-export'));
  // The titles of the post and the page (in their entry-header) and of the list (page-header): 30px, three.
  const r = inferClassicTheme(p0, opts);
  assert.equal(basis(r, 'fontSize.h1'), '見出し 1 でいちばん多い大きさ（30px・3 か所）');
  // Not the sidebar's widget titles (18px, six), which are no headings once converted.
  assert.equal(basis(r, 'fontSize.h2'), '見出し 2 でいちばん多い大きさ（28px・1 か所）');
  // The site's name as a heading 1 on every page, in a header that is no <header>: its band all the same.
  const titled = stripped(p0, (n) => {
    if (n.id === 'masthead') n.tag = 'div';
    if (n.cls === 'site-title') n.tag = 'h1';
  });
  assert.equal(basis(inferClassicTheme(titled, opts), 'fontSize.h1'), '見出し 1 でいちばん多い大きさ（30px・3 か所）');
  // A post's comments and related posts (their h2 in the body's size) and a list's posts' titles are not counted.
  const ns = inferClassicTheme(load(cases.find((x) => x.dir === 'classic-theme/no-sidebar')), opts);
  assert.equal(basis(ns, 'fontSize.h2'), '見出し 2 でいちばん多い大きさ（26px・1 か所）');
});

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
  // The layouts find the post's text by its name (.entry-content) and the sidebar by its landmark;
  // with no widget marks, the latest posts are the links as measured.
  assert.equal(r.layouts.post.source, marked.layouts.post.source);
  assert.equal(r.layouts.posts.source, marked.layouts.posts.source);
  assert.equal(r.layouts.front.source, marked.layouts.front.source);
  assert.deepEqual(r.sidebars.map((s) => s.name), ['sidebar']);
  assert.ok(!r.sidebars[0].source.includes('<RecentPosts'));
  assert.deepEqual(uncovered(bare, r), []);
  assert.ok(!r.report.some((l) => l.code === 'unhandled'));
  assert.deepEqual(usedShows(bare, r), []);
  layoutsHold(r);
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
  layoutsHold(r);
});

// Boxes a plugin puts in the body beside the theme's wrapper (a banner placed over the top, a line after
// the page): found in a real export (classic-theme-import.md §3.12, 1). Each page's body gets both.
const besideWrapper = (data) => {
  const out = plain(data);
  for (const box of Object.values(out.pages)) {
    const s = { display: 'block', fontSize: '12px', fontWeight: '400', lineHeight: '18px', color: 'rgb(51, 51, 51)' };
    const end = Math.max(...box.body.kids.map((k) => k.rect.y + k.rect.h));
    const n = box.body.kids.length;
    box.body.kids.push(
      { key: `0/${n}`, tag: 'div', cls: 'banner-over', rect: { x: 0, y: 0, w: 200, h: 20 }, s: { ...s, position: 'absolute' }, text: 'お知らせの帯' },
      { key: `0/${n + 1}`, tag: 'p', cls: 'plugin-credit', rect: { x: 0, y: end, w: box.viewport, h: 18 }, s, text: 'このサイトはプラグインを使っています' },
    );
    box.body.rect.h = end + 18;
  }
  return out;
};

test('boxes beside the theme\'s wrapper in the body: the same header, the wrapper\'s sections still found', () => {
  const data = load(P0);
  const base = inferClassicTheme(data, opts);
  const beside = besideWrapper(data);
  const r = inferClassicTheme(beside, opts);
  assert.ok(r.header, `the header made: ${r.report.filter((l) => l.code === 'no-header').map(lineOf)}`);
  assert.equal(r.header.source, base.header.source);
  assert.ok(r.footer);
  assert.equal(r.layouts.post.source, base.layouts.post.source);
  assert.ok(!r.report.some((l) => l.code === 'no-header'));
  // The banner placed over the page is said, once; the line after the page is the footer's last.
  assert.deepEqual(r.report.filter((l) => l.code === 'overlay').map((l) => l.title), ['「お知らせの帯」']);
  assert.ok(r.footer.source.includes('このサイトはプラグインを使っています'), r.footer.source);
  assert.deepEqual(uncovered(beside, r), []);
});

// A long page: the theme's content row 9 in 10 of the wrapper's height, its header and footer each
// under 1 in 10. They are the theme's own rows, not boxes beside it: the wrapper is not gone through
// to the content row (the review of the fix of §3.12's 1). The content row and its columns grown, what is
// after it moved down.
const tall = (data, by = 3000) => {
  const out = plain(data);
  for (const box of Object.values(out.pages)) {
    const path = [box.body];
    while (path.at(-1).kids.length === 1 && path.at(-1).kids[0].kids.length > 0) path.push(path.at(-1).kids[0]);
    const wrap = path.at(-1);
    if (wrap.kids.length < 2) continue;
    const mid = [...wrap.kids].sort((a, b) => b.rect.h - a.rect.h)[0];
    const end = mid.rect.y + mid.rect.h;
    const grow = (n, bottom) => {
      n.rect.h += by;
      for (const k of n.kids ?? []) if (Math.abs(k.rect.y + k.rect.h - bottom) < 60) grow(k, k.rect.y + k.rect.h);
    };
    const down = (n) => {
      n.rect.y += by;
      (n.kids ?? []).forEach(down);
    };
    grow(mid, end);
    for (const k of wrap.kids) if (k !== mid && k.rect.y >= end - 1) down(k);
    for (const n of path) n.rect.h += by;
  }
  return out;
};
for (const name of ['footer-widgets', 'no-sidebar']) {
  test(`a long page (${name}): the theme's header, footer and layouts as on a short one`, () => {
    const data = load(cases.find((c) => c.dir.endsWith(`/${name}`)));
    const base = inferClassicTheme(data, opts);
    const r = inferClassicTheme(tall(data), opts);
    assert.equal(r.header?.source, base.header?.source);
    assert.equal(r.footer?.source, base.footer?.source);
    for (const k of Object.keys(base.layouts)) assert.equal(r.layouts[k]?.source ?? null, base.layouts[k]?.source ?? null, k);
  });
}
test('a long page with boxes beside the theme\'s wrapper: the same header and layouts as without them', () => {
  const long = tall(load(P0));
  const base = inferClassicTheme(long, opts);
  const r = inferClassicTheme(besideWrapper(long), opts);
  assert.equal(r.header?.source, base.header?.source);
  for (const k of Object.keys(base.layouts)) assert.equal(r.layouts[k]?.source ?? null, base.layouts[k]?.source ?? null, k);
  assert.deepEqual(r.report.filter((l) => l.code === 'overlay').map((l) => l.title), ['「お知らせの帯」']);
});

// The top page's title outside its text (a theme's entry-title over a static front page): in WGE the
// top page's own text holds it, as its first heading 1 (the import from WordPress's front page), so the
// top page's layout must not write it again (classic-theme-import.md §3.12, 2).
const withFrontTitle = (data, words) => {
  const out = plain(data);
  for (const [name, box] of Object.entries(out.pages)) {
    if (!name.startsWith('front-')) continue;
    const find = (n) => ((n.marks ?? []).some((m) => m.mark === 'content') ? n : (n.kids ?? []).map(find).find(Boolean) ?? null);
    const findParent = (n, kid) => ((n.kids ?? []).includes(kid) ? n : (n.kids ?? []).map((k) => findParent(k, kid)).find(Boolean) ?? null);
    const content = find(box.body);
    const article = findParent(box.body, content);
    // (After its other boxes in the list, as the export's keys go; drawn above the text.)
    article.kids.push({ key: `${article.key}/${article.kids.length}`, tag: 'h1', cls: 'entry-title', rect: { x: content.rect.x, y: content.rect.y - 44, w: content.rect.w, h: 40 }, s: { display: 'block', fontSize: '30px', fontWeight: '700', lineHeight: '40px', color: 'rgb(51, 51, 51)' }, text: words });
  }
  return out;
};

test('the top page\'s title over its text: not written again in the top page\'s layout (its text holds it)', () => {
  const data = load(P0);
  const title = data.site.front.page.title;
  const r = inferClassicTheme(withFrontTitle(data, title), opts);
  assert.ok(r.layouts.front, 'the top page\'s layout made');
  assert.ok(r.layouts.front.source.includes('<Content'), r.layouts.front.source);
  assert.ok(!r.layouts.front.source.includes(title), r.layouts.front.source);
  assert.ok(!r.report.some((l) => l.code === 'heading1' && l.title.includes(title)), r.report.filter((l) => l.code === 'heading1').map(lineOf).join('\n'));
  // Another heading 1 there (not the page's title) is the theme's own: kept, as a heading 2, and said.
  const other = inferClassicTheme(withFrontTitle(data, '季節のおすすめ'), opts);
  assert.ok(other.layouts.front.source.includes('季節のおすすめ'), other.layouts.front.source);
  assert.ok(other.report.some((l) => l.code === 'heading1' && l.title.includes('季節のおすすめ')));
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
  // Nothing says where a post's own text is: no layout of a post or a page, said; the list's posts
  // are still found by their boxes of one shape.
  assert.equal(r.layouts.post, null);
  assert.equal(r.layouts.page, null);
  assert.ok(r.report.some((l) => l.code === 'no-content' && l.area === 'layout-post'));
  assert.ok(r.layouts.posts.source.includes('<PostList view="cards" columns="3" thumb="top" />'));
  assert.deepEqual(r.sidebars, []);
  assert.ok(r.top.source.includes('年末年始は 12 月 29 日から休みます。'));
  assert.ok(roundTrips(r.top.source));
  assert.deepEqual(uncovered(bare, r), []);
  assert.ok(!r.report.some((l) => l.code === 'unhandled'));
  assert.deepEqual(usedShows(bare, r), []);
  layoutsHold(r);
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

// ------------------------------------------------------------ layouts and sidebars (E2b)

const LEFT = cases.find((x) => x.dir.endsWith('left-sidebar'));
const pagesWith = (data, change) => {
  const out = plain(data);
  for (const [name, box] of Object.entries(out.pages)) {
    const walk = (n) => {
      change(n, name);
      (n.kids ?? []).forEach(walk);
    };
    walk(box.body);
  }
  return out;
};
const checked = (data, r) => {
  assert.deepEqual(uncovered(data, r), []);
  assert.ok(!r.report.some((l) => l.code === 'unhandled'));
  assert.deepEqual(usedShows(data, r), []);
  layoutsHold(r);
};

test('a post whose title was not found still gets one, before its text, and it is said', () => {
  const data = pagesWith(load(P0), (n, name) => {
    if (name === 'single-1280' && n.kids) n.kids = n.kids.filter((k) => k.tag !== 'h1');
  });
  const r = inferClassicTheme(data, opts);
  assert.ok(r.layouts.post.source.includes('<PostTitle />\n'));
  assert.ok(r.layouts.post.source.indexOf('<PostTitle />') < r.layouts.post.source.indexOf('<Content />'));
  assert.ok(r.report.some((l) => l.code === 'no-title' && l.area === 'layout-post'));
  checked(data, r);
});

test('a post\'s names by what it is (category-social, tag-related) do not make it one post\'s own box', () => {
  const data = load(LEFT);
  const marked = inferClassicTheme(data, opts);
  const named = pagesWith(data, (n, name) => {
    if (name === 'single-1280' && n.tag === 'article') n.cls = 'post type-post category-social tag-related hentry';
  });
  const r = inferClassicTheme(named, opts);
  assert.equal(r.layouts.post.source, marked.layouts.post.source);
  assert.ok(!r.report.some((l) => l.area === 'layout-post' && l.code === 'layout-extra'));
  checked(named, r);
});

test('the latest posts: a number WordPress takes as its default, and one over 20', () => {
  for (const [number, count] of [[0, '5'], ['', '5'], [30, '20'], [12, '12']]) {
    const data = load(LEFT);
    data.widgets.areas[0].widgets.find((w) => w.type === 'recent-posts').settings.number = number;
    const r = inferClassicTheme(data, opts);
    assert.ok(r.sidebars[0].source.includes(`<RecentPosts view="titles" count="${count}" />`), String(number));
    const line = r.report.find((l) => l.code === 'widget-part' && l.title.includes('最近の記事'));
    assert.equal(line.why.includes('20 件までにしました'), number === 30, String(number));
    checked(data, r);
  }
});

test('a tag cloud is the list of tags, its sizes not kept, and said', () => {
  const data = load(LEFT);
  const w = data.widgets.areas[0].widgets.find((x) => x.type === 'categories');
  w.type = 'tag_cloud';
  w.settings = { title: 'カテゴリー', taxonomy: 'post_tag' };
  const r = inferClassicTheme(data, opts);
  assert.ok(r.sidebars[0].source.includes('<TermList kind="tags" />'));
  assert.ok(r.report.some((l) => l.code === 'widget-part' && l.title === 'ウィジェット「カテゴリー」→ タグの一覧' && l.why.includes('文字の大きさ')));
  checked(data, r);
});

test('a sidebar unlike the one on the post\'s page is said, and the post\'s is the part', () => {
  const data = pagesWith(load(LEFT), (n, name) => {
    if (name === 'list-1280' && n.text === '10 時から 19 時') n.text = '10 時から 17 時';
  });
  const r = inferClassicTheme(data, opts);
  assert.ok(r.sidebars[0].source.includes('10 時から 19 時'));
  assert.ok(r.report.some((l) => l.code === 'sidebar-differs' && l.page === 'list-1280'));
  // Its own words are reported, not lost, and not said to be used (they are in no source).
  assert.deepEqual(uncovered(data, r), []);
  assert.deepEqual(usedShows(data, r), []);
});

test('breadcrumbs above a post, by their label or by nothing: said; their links are not the post\'s category', () => {
  const marked = inferClassicTheme(load(LEFT), opts);
  for (const attrs of [{ 'aria-label': 'パンくずリスト' }, undefined]) {
    const data = pagesWith(load(LEFT), (n, name) => {
      if (name !== 'single-1280' || n.tag !== 'main') return;
      // Before the post, as themes put them: home > the post's category.
      n.kids.unshift({ key: `${n.key}/0`, tag: 'nav', ...(attrs ? { attrs } : {}), rect: { x: 392, y: 100, w: 788, h: 24 }, kids: [
        { key: `${n.key}/0/0`, tag: 'a', attrs: { href: 'https://books.example.com/' }, rect: { x: 392, y: 100, w: 48, h: 24 }, text: 'ホーム' },
        { key: `${n.key}/0/1`, tag: 'a', attrs: { href: 'https://books.example.com/category/event/' }, rect: { x: 452, y: 100, w: 64, h: 24 }, text: 'イベント' }] });
      // The keys after it move one along.
      const shift = (k, from, to) => { k.key = to + k.key.slice(from.length); (k.kids ?? []).forEach((x) => shift(x, from, to)); };
      n.kids.slice(1).forEach((k, i) => shift(k, k.key, `${n.key}/${i + 1}`));
    });
    const r = inferClassicTheme(data, opts);
    assert.equal(r.layouts.post.source, marked.layouts.post.source, JSON.stringify(attrs));
    assert.ok(r.report.some((l) => l.area === 'layout-post' && l.code === 'layout-extra' && (attrs ? l.title === 'パンくずリスト' : l.title.startsWith('「ホーム'))), JSON.stringify(attrs));
    checked(data, r);
  }
});

test('a box of one post that no name says what it is: said, not written in the layout', () => {
  const data = pagesWith(load(LEFT), (n, name) => {
    if (name === 'single-1280' && n.tag === 'article') {
      n.kids.push({ key: `${n.key}/4`, tag: 'div', cls: 'reading-time', rect: { x: 392, y: 588, w: 788, h: 24 }, text: 'この記事は 3 分で読めます' });
    }
  });
  const r = inferClassicTheme(data, opts);
  assert.ok(!r.layouts.post.source.includes('3 分で読めます'));
  assert.ok(r.report.some((l) => l.code === 'layout-extra' && l.area === 'layout-post' && l.title === '「この記事は 3 分で読めます」'));
  checked(data, r);
});

test('the columns: the nearest of the ratios, a tie to the more even (align.md §4.1)', () => {
  assert.equal(columnSizes(760, 300).sizes, '3-1');
  assert.equal(columnSizes(260, 788).sizes, '1-3');
  assert.equal(columnSizes(300, 600).sizes, '1-2');
  assert.equal(columnSizes(640, 320).sizes, '2-1');
  assert.equal(columnSizes(500, 500).sizes, null);
  // 7:5 stands as far from 2:1 as from one width each: the more even.
  assert.equal(columnSizes(700, 500).sizes, null);
  assert.equal(columnSizes(260, 788).off <= 4, true);
  assert.equal(columnSizes(760, 300).off > 4, true);
});

test('a heading\'s look: a ground before a line, a line on the start side before one under', () => {
  assert.deepEqual(headingLook(2, { ground: true, start: 4, under: 0 }), { look: 'band', dropped: ['左の線'] });
  assert.deepEqual(headingLook(2, { ground: false, start: 4, under: 0 }), { look: 'bar', dropped: [] });
  assert.deepEqual(headingLook(2, { ground: false, start: 0, under: 2 }), { look: 'rule', dropped: [] });
  assert.deepEqual(headingLook(2, { ground: false, start: 1, under: 0 }), { look: 'plain', dropped: [] });
  assert.deepEqual(headingLook(3, { ground: true, start: 0, under: 0 }), { look: 'plain', dropped: ['背景色'] });
  assert.deepEqual(headingLook(3, { ground: true, start: 3, under: 1 }), { look: 'bar', dropped: ['背景色', '下の線'] });
  assert.deepEqual(headingLook(3, { ground: false, start: 0, under: 1 }), { look: 'rule', dropped: [] });
});

test('headings with no look leave the theme\'s as it is; the theme screen\'s draft is changed back', () => {
  const data = pagesWith(load(LEFT), (n) => {
    if (['h2', 'h3'].includes(n.tag) && n.s) for (const k of ['borderLeftWidth', 'borderLeftColor', 'borderBottomWidth', 'borderBottomColor']) delete n.s[k];
  });
  const r = inferClassicTheme(data, opts);
  assert.ok(!r.theme.changes.some((x) => x.key.startsWith('decor.')));
  assert.ok(r.theme.same.includes('decor.heading2') && r.theme.same.includes('decor.heading3'));
  const current = { ...plain(defaults), decor: { heading2: 'band' } };
  const again = inferClassicTheme(data, { ...opts, current });
  const change = again.theme.changes.find((x) => x.key === 'decor.heading2');
  assert.deepEqual([change.from, change.to], ['band', 'plain']);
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

test('links: this site\'s address never becomes another host\'s ("//", "\\" after the root; the review of E3a, L3)', () => {
  const home = 'https://shop.example.com';
  // Read as this site's page, "//127.0.0.1:8799/x" would be published as a link to another host.
  for (const raw of ['https://shop.example.com//127.0.0.1:8799/x', 'https://shop.example.com/\\127.0.0.1:8799/x', 'https://shop.example.com/\\\\127.0.0.1:8799/x', 'https://shop.example.com///127.0.0.1:8799/x']) {
    const got = linkTarget(raw, home, 'https://shop.example.com/');
    assert.deepEqual(got, { href: '/127.0.0.1:8799/x' }, raw);
  }
  assert.deepEqual(linkTarget('https://example.com/shop//evil.example/x', 'https://example.com/shop'), { href: '/evil.example/x' });
  assert.deepEqual(linkTarget('//shop.example.com//evil.example/', home, 'https://shop.example.com/a/'), { href: '/evil.example/' });
  // Inside the path, as it was.
  assert.deepEqual(linkTarget('https://shop.example.com/a//b', home), { href: '/a//b' });
  for (const raw of ['https://shop.example.com//127.0.0.1:8799/x', 'https://shop.example.com/\\evil.example/']) assert.ok(!linkTarget(raw, home).href.startsWith('//'), raw);
});

test('measured words: no control characters, no lone surrogates, one space for a run', () => {
  assert.equal(cleanWords(' a\u0007b \n\t c '), 'a b c');
  assert.equal(cleanWords('x\ud800y'), 'x\ufffdy');
  assert.equal(cleanWords('\ud83d\ude00'), '\ud83d\ude00');
  assert.equal(cleanWords(null), '');
});

// ------------------------------------------------------------ words in their places (texts; classic-theme-import.md 2.8.5)

// (The words are the P0 sample's own, read from it: the footer's line is "(c) 2026 <a>shop</a>. All rights reserved.")
const boxAt = (b, key) => (b.key === key ? b : (b.kids ?? []).map((k) => boxAt(k, key)).find(Boolean) ?? null);
const INFO = '0/1/2/1';
const infoLine = (r) => r.footer.source.split('\n').find((l) => l.includes('All rights reserved') || l.includes('Powered by')) ?? '';
const ORDER = (r) => r.report.filter((l) => l.code === 'words-order').map((l) => l.area);
const each = (data, key, change) => stripped(data, (n) => n.key === key && change(n));
const TEXT_SM = '    <Text size="sm" align="center">';

test('words in their places among the links (texts): the footer as written; measured before texts, as before', () => {
  const data = load(P0);
  const info = boxAt(data.pages['front-1280'].body, INFO);
  const [before, after] = info.texts.map((t) => t.text);
  const shop = info.kids[0].text;
  const r = inferClassicTheme(data, opts);
  assert.equal(infoLine(r), `${TEXT_SM}${before}<Link href="/">${shop}</Link>${after}</Text>`);
  assert.deepEqual(ORDER(r), []);
  // The same boxes measured before texts (the plugin's earlier exports): its words first, said, as before.
  const old = inferClassicTheme(stripped(data, (n) => delete n.texts), opts);
  assert.equal(infoLine(old), `${TEXT_SM}${info.text}<Link href="/">${shop}</Link></Text>`);
  assert.deepEqual(ORDER(old), ['footer']);
  for (const k of ['header', 'top']) assert.equal(old[k].source, r[k].source, k);
  assert.deepEqual(KINDS.map((k) => old.layouts[k]?.source ?? null), KINDS.map((k) => r.layouts[k]?.source ?? null));
  assert.deepEqual(old.theme.changes, r.theme.changes);
  // Two links, "(c) 2026 <a>shop</a>. Powered by <a>WordPress</a>", every page's footer alike.
  const two = each(data, INFO, (n) => {
    n.text = `${before.trim()} . Powered by`;
    n.texts = [{ at: 0, text: before }, { at: 1, text: '. Powered by ' }];
    n.kids.push({ ...n.kids[0], key: `${INFO}/1`, attrs: { href: 'https://wordpress.org/' }, text: 'WordPress' });
  });
  const r2 = inferClassicTheme(two, opts);
  assert.equal(r2.reference, 'front-1280');
  assert.equal(infoLine(r2), `${TEXT_SM}${before}<Link href="/">${shop}</Link>. Powered by <Link href="https://wordpress.org/">WordPress</Link></Text>`);
  assert.deepEqual(ORDER(r2), []);
  const old2 = inferClassicTheme(stripped(two, (n) => delete n.texts), opts);
  assert.equal(infoLine(old2), `${TEXT_SM}${before.trim()} . Powered by<Link href="/">${shop}</Link><Link href="https://wordpress.org/">WordPress</Link></Text>`);
  assert.deepEqual(ORDER(old2), ['footer']);
  for (const [d, x] of [[data, r], [two, r2]]) {
    assert.ok(roundTrips(x.footer.source));
    assert.deepEqual(uncovered(d, x), []);
    assert.deepEqual(usedShows(d, x), []);
    layoutsHold(x);
  }
});

test('texts that do not hold: the export\'s check refuses the page, or the core leaves them and places the words as before', () => {
  const data = load(P0);
  const info = boxAt(data.pages['front-1280'].body, INFO);
  const [before, after] = info.texts.map((t) => t.text);
  const all = `${before}${after}`;
  const kids = info.kids.length;
  assert.deepEqual(runsOf(info, kids, info.text), info.texts);
  const oldLine = infoLine(inferClassicTheme(stripped(data, (n) => delete n.texts), opts));
  // [what, texts, refused by the export's check (pageProblem): the page is left out, said]
  const spoofs = [
    ['an at past the children', [{ at: 0, text: before }, { at: 2, text: after }], true],
    ['an at going back', [{ at: 1, text: before }, { at: 0, text: after }], true],
    ['an at not a whole number', [{ at: 0.5, text: before }, { at: 1, text: after }], true],
    ['an at in words', [{ at: '0', text: before }, { at: 1, text: after }], true],
    ['more runs than places', [{ at: 0, text: before }, { at: 1, text: after }, { at: 1, text: 'x' }], true],
    ['a thousand runs', Array.from({ length: 1000 }, (_, i) => ({ at: Math.min(i, kids), text: 'x' })), true],
    ['an empty run', [{ at: 0, text: all }, { at: 1, text: '' }], true],
    ['past 500 characters', [{ at: 0, text: `${all}${' '.repeat(600)}` }], true],
    ['not a run', [{ at: 0, text: 5 }, after], true],
    ['not a list', { at: 0, text: all }, true],
    ['two runs in one place (overlapping)', [{ at: 0, text: before }, { at: 0, text: after }], false],
    ['other words than its text', [{ at: 0, text: 'Log in ' }, { at: 1, text: after }], false],
    ['a run of spaces alone', [{ at: 0, text: all }, { at: 1, text: '   ' }], false],
  ];
  for (const [what, texts, refused] of spoofs) {
    assert.equal(runsOf({ texts }, kids, info.text), null, what);
    const d = plain(data);
    boxAt(d.pages['front-1280'].body, INFO).texts = texts;
    assert.equal(pageProblem(d.pages['front-1280'], { page: 'front', width: 1280 }) !== null, refused, what);
    const r = inferClassicTheme(d, opts);
    if (refused) {
      assert.ok(r.report.some((l) => l.code === 'page-refused' && l.page === 'front-1280'), what);
      assert.notEqual(r.reference, 'front-1280', what);
    } else {
      assert.equal(r.reference, 'front-1280', what);
      assert.equal(infoLine(r), oldLine, what);
      assert.deepEqual(ORDER(r), ['footer'], what);
    }
    assert.ok(!wordsIn(sourcesOf(r)).includes('Log in'), what);
  }
  // Its words in other places, spelled the same (as a measuring could write them): there; no word added.
  const moved = plain(data);
  boxAt(moved.pages['front-1280'].body, INFO).texts = [{ at: 1, text: all }];
  assert.equal(infoLine(inferClassicTheme(moved, opts)), `${TEXT_SM}<Link href="/">${info.kids[0].text}</Link>${all}</Text>`);
  // Spelled the same but for spaces: a run of spaces alone is not written ("a<b>x</b> <i>y</i>b"); taken.
  assert.deepEqual(runsOf({ texts: [{ at: 0, text: 'a' }, { at: 2, text: 'b' }] }, 2, 'a b'), [{ at: 0, text: 'a' }, { at: 2, text: 'b' }]);
  // A box cut at 500 characters (its text and its runs each cut their own way): placed as before.
  const x = 'x'.repeat(250);
  const y = 'y'.repeat(300);
  assert.equal(runsOf({ texts: [{ at: 0, text: `${x} ` }, { at: 1, text: ` ${y}`.slice(0, 249) }] }, 1, `${x} ${y}`.slice(0, 500)), null);
  // Words of markup and quotes: words, escaped in the source and read back as written.
  const marked = each(data, INFO, (n) => {
    n.texts = [{ at: 0, text: `${before}<b onclick="x"> ` }, { at: 1, text: after }];
    n.text = cleanWords(n.texts.map((t) => t.text).join(''));
  });
  const r = inferClassicTheme(marked, opts);
  assert.equal(r.reference, 'front-1280');
  assert.ok(infoLine(r).includes('&lt;b onclick="x"&gt; <Link href="/">'), infoLine(r));
  assert.ok(roundTrips(r.footer.source));
  assert.ok(wordsIn([r.footer.source]).includes('<b onclick="x">'));
});

test('words in their places around a line break, a strong of its own words and a link refused', () => {
  const data = load(P0);
  const d = plain(data);
  const p = boxAt(d.pages['front-1280'].body, '0/1/1/0/0/0/1');
  const at = (i, o) => ({ key: `${p.key}/${i}`, rect: { x: 100, y: 200, w: 40, h: 20 }, s: { display: 'inline' }, ...o });
  p.texts = [{ at: 0, text: 'start ' }, { at: 1, text: ' before break ' }, { at: 2, text: ' after break ' }, { at: 3, text: ' end' }];
  p.text = cleanWords(p.texts.map((t) => t.text).join(''));
  p.kids = [
    at(0, { tag: 'strong', text: 'bold before after', texts: [{ at: 0, text: 'bold before ' }, { at: 1, text: ' after' }], kids: [at('0/0', { tag: 'em', text: 'italic' })] }),
    at(1, { tag: 'br' }),
    at(2, { tag: 'a', attrs: { href: '#top' }, text: 'in page' }),
  ];
  assert.equal(pageProblem(d.pages['front-1280'], { page: 'front', width: 1280 }), null);
  const r = inferClassicTheme(d, opts);
  const line = (x) => x.top.source.split('\n').find((l) => l.includes('start')) ?? '';
  assert.equal(line(r).trim(), '<Text align="center">start <Strong>bold before <Em>italic</Em> after</Strong> before break<Br />after break in page end</Text>');
  assert.ok(roundTrips(r.top.source));
  assert.ok(r.report.some((l) => l.code === 'link' && l.area === 'top'));
  assert.deepEqual(ORDER(r), []);
  // Before texts: its words first, then its children's, said (the strong's too, in the same line).
  const old = inferClassicTheme(stripped(d, (n) => delete n.texts), opts);
  assert.equal(line(old).trim(), '<Text align="center">start before break after break end <Strong>bold before after <Em>italic</Em></Strong><Br /> in page</Text>');
  assert.deepEqual(ORDER(old), ['footer', 'top']);
  assert.equal(old.report.find((l) => l.code === 'words-order' && l.area === 'top').keys.length, 2);
});

test('a sidebar\'s words (E2b) in their places too; measured before texts, as before', () => {
  const c = cases.find((x) => x.dir === 'classic-theme/left-sidebar');
  // The text widget's paragraph, on every page measured: "Open <strong>10:00</strong> to 19:00".
  const hours = (n) => {
    if (!String(n.cls ?? '').split(' ').includes('textwidget')) return;
    const p = n.kids[0];
    p.texts = [{ at: 0, text: 'Open ' }, { at: 1, text: ' to 19:00' }];
    p.text = 'Open to 19:00';
    p.kids = [{ key: `${p.key}/0`, tag: 'strong', rect: { ...p.rect, w: 40 }, s: { display: 'inline' }, text: '10:00' }];
  };
  const d = stripped(load(c), hours);
  const line = (r) => r.sidebars.map((s) => s.source).join('\n').split('\n').find((l) => l.includes('19:00'))?.trim();
  const r = inferClassicTheme(d, opts);
  assert.equal(line(r), '<Text size="sm">Open <Strong>10:00</Strong> to 19:00</Text>');
  assert.deepEqual(ORDER(r), []);
  layoutsHold(r);
  const old = inferClassicTheme(stripped(d, (n) => delete n.texts), opts);
  assert.equal(line(old), '<Text size="sm">Open to 19:00 <Strong>10:00</Strong></Text>');
  assert.deepEqual(ORDER(old), ['sidebar']);
});

test('a button\'s words, "<strong>Free</strong> trial": in their places; measured before texts, its own first (as before)', () => {
  const data = load(P0);
  const d = plain(data);
  const a = boxAt(d.pages['front-1280'].body, '0/1/1/0/0/0/2/0');
  a.text = 'trial';
  a.texts = [{ at: 1, text: ' trial' }];
  a.kids = [{ key: `${a.key}/0`, tag: 'strong', rect: { ...a.rect, w: 40 }, s: { display: 'inline' }, text: 'Free' }];
  const button = (r) => r.top.source.split('\n').find((l) => l.includes('<Button')).trim();
  assert.equal(button(inferClassicTheme(d, opts)), '<Button href="/contact/">Free trial</Button>');
  assert.equal(button(inferClassicTheme(stripped(d, (n) => delete n.texts), opts)), '<Button href="/contact/">trial Free</Button>');
});

test('a box\'s words beside its boxes: before them all or after them all, there; between them, first and said (as before)', () => {
  const data = load(P0);
  const placed = (at) => {
    const d = plain(data);
    const box = boxAt(d.pages['front-1280'].body, '0/1/1/0/0/0');
    box.text = 'Preface';
    if (at !== null) box.texts = [{ at, text: 'Preface' }];
    const r = inferClassicTheme(d, opts);
    const lines = r.top.source.split('\n');
    return [lines.findIndex((l) => l.includes('Preface')) < lines.findIndex((l) => l.includes('<Heading')), ORDER(r)];
  };
  assert.deepEqual(placed(0), [true, []]);
  assert.deepEqual(placed(3), [false, []]);
  assert.deepEqual(placed(1), [true, ['top']]);
  assert.deepEqual(placed(null), [true, ['top']], 'without texts: as before');
});

// ------------------------------------------------------------ the top page's latest posts (B14)

// The left sidebar's sample with a band of news between its hero and its text: a heading, a list of
// posts (each a date and a link), a link to them all. The posts' table (links.json) as the screen passes it.
// columns: 2 puts a column of the blog's posts beside the news, each column its heading and list.
const NEWS_POSTS = [['/2026/12/third/', '2026-12-03'], ['/2026/12/second/', '2026-12-02'], ['/2026/12/first/', '2026-12-01']];
const BLOG_POSTS = [['/2026/11/c/', '2026-11-03'], ['/2026/11/b/', '2026-11-02'], ['/2026/11/a/', '2026-11-01']];
function withNews({ hrefs = NEWS_POSTS.map(([h]) => h), table = 'posts', item = {}, pictures = false, inContent = false, columns = 1 } = {}) {
  const c = cases.find((x) => x.dir === 'classic-theme/left-sidebar');
  const data = plain(load(c));
  const page = data.pages['front-1280'];
  const shift = (n, dy) => {
    n.rect.y += dy;
    (n.kids ?? []).forEach((k) => shift(k, dy));
  };
  const site = page.body.kids[0];
  // A box's key is its parent's and its place (the export's check): given from the top down.
  const keyed = (n, key) => {
    n.key = key;
    (n.kids ?? []).forEach((k, i) => keyed(k, `${key}/${i}`));
    return n;
  };
  // The list at (x, y), w wide: its items one under another, each its picture, date and link.
  const text = site.kids[2].kids[0].kids[0].kids[0];
  const [x0, y0, w0] = inContent ? [text.rect.x, text.rect.y, text.rect.w] : [100, 352, 1080];
  const row = Math.min(28, inContent ? Math.floor(text.rect.h / hrefs.length) : 28);
  const li = (href, i, x = x0, w = w0) => ({
    tag: 'li', cls: item.cls ?? '', rect: { x, y: y0 + row * i, w, h: row },
    kids: [
      ...(pictures ? [{ tag: 'img', attrs: { src: `https://books.example.com/wp-content/uploads/${i}.jpg`, alt: '' }, rect: { x, y: y0 + row * i, w: 40, h: row } }] : []),
      { tag: 'time', rect: { x: x + 50, y: y0 + row * i, w: 100, h: row }, text: `2026年12月${3 - (i % 3)}日` },
      { tag: 'a', attrs: { href: `https://books.example.com${href}` }, rect: { x: x + 160, y: y0 + row * i, w: 300, h: row }, text: `測ったときの記事 ${i + 1}` },
    ],
  });
  const list = { tag: 'ul', rect: { x: x0, y: y0, w: w0, h: row * hrefs.length }, kids: hrefs.map((h, i) => li(h, i)) };
  if (inContent) {
    // In the page's own text instead, before the mark that ends it (the import of the pages writes it): never the layout's.
    text.kids.push(keyed(list, `${text.key}/${text.kids.length}`));
    text.marks = text.marks.map((m) => (m.mark === '/content' ? { ...m, at: text.kids.length } : m));
  } else {
    const H = 40 + 28 * hrefs.length + 40;
    const band = {
      tag: 'section', cls: 'front-news', rect: { x: 0, y: 296, w: 1280, h: H },
      kids: [
        { tag: 'h2', rect: { x: 100, y: 312, w: 1080, h: 32 }, text: 'お知らせ' },
        list,
        { tag: 'a', attrs: { href: 'https://books.example.com/news/' }, rect: { x: 100, y: 352 + 28 * hrefs.length + 8, w: 120, h: 24 }, text: '一覧を見る' },
      ],
    };
    if (columns === 2) {
      // Two columns of one shape side by side, each a heading and a list: each column holds three posts.
      const column = (title, hs, x) => ({
        tag: 'div', cls: 'col', rect: { x, y: 312, w: 520, h: 40 + 28 * hs.length },
        kids: [{ tag: 'h2', rect: { x, y: 312, w: 520, h: 32 }, text: title }, { tag: 'ul', rect: { x, y: 352, w: 520, h: 28 * hs.length }, kids: hs.map((h, i) => li(h, i, x, 520)) }],
      });
      band.kids = [{ tag: 'div', cls: 'row', rect: { x: 100, y: 312, w: 1080, h: 40 + 28 * hrefs.length }, kids: [column('お知らせ', hrefs, 100), column('ブログ', BLOG_POSTS.map(([h]) => h), 660)] }];
    }
    for (const n of site.kids.slice(2)) shift(n, H);
    page.body.rect.h += H;
    site.rect.h += H;
    site.kids.splice(2, 0, band);
    site.kids.forEach((k, i) => keyed(k, `${site.key}/${i}`));
  }
  if (table === 'posts') data.links = { version: 1, base: 'https://books.example.com', items: [...NEWS_POSTS, ...BLOG_POSTS].map(([h, d], i) => ({ id: 10 + i, type: 'post', status: 'publish', link: `https://books.example.com${h}`, date: `${d} 09:00:00` })) };
  if (table === 'pages') data.links = { version: 1, base: 'https://books.example.com', items: NEWS_POSTS.map(([h, d], i) => ({ id: 10 + i, type: 'page', status: 'publish', link: `https://books.example.com${h}`, date: `${d} 09:00:00` })) };
  return data;
}
const frontOf = (data) => {
  const r = inferClassicTheme(data, opts);
  return { r, front: r.layouts.front?.source ?? '', said: r.report.filter((l) => l.code === 'front-recent') };
};

test('the top page\'s list of the latest posts (B14): RecentPosts, its count the posts measured, their titles not kept, said', () => {
  const data = withNews();
  const { r, front, said } = frontOf(data);
  assert.match(front, /<RecentPosts view="rows" thumb="none" count="3" \/>/, front);
  assert.ok(front.includes('<Heading level="2">お知らせ</Heading>') && front.includes('一覧を見る'), 'its heading and its link as measured');
  assert.ok(!front.includes('測ったときの記事'), 'no title of a post measured');
  assert.equal(said.length, 1);
  assert.equal(said[0].title, '記事の並び（3 件）→ 最近の記事: 行（画像なし）');
  assert.match(said[0].why, /^WebGenEngine の「最近の記事」の部品にしました（3 件）。測ったときの記事のタイトルは使わず、公開した記事を新しい順に表示します。説明文のある記事は、説明文も表示されます。見た目は WebGenEngine の形になります$/);
  layoutsHold(r);
  assert.deepEqual(uncovered(data, r), []);
  assert.ok(rolesOf(r).includes('front-1280 0/0/2/1 RecentPosts'), rolesOf(r).join(', '));
});

test('the latest posts: other orders, pictures, many, without the table: said or as the class says', () => {
  // Not the latest in their order (a category's, fixed ones): converted, said.
  assert.match(frontOf(withNews({ hrefs: [NEWS_POSTS[1][0], NEWS_POSTS[0][0]] })).said[0].why, /元の並びは、最新の記事の順と違います/);
  // With pictures: as a list's look (rows, the picture first).
  assert.match(frontOf(withNews({ pictures: true })).front, /<RecentPosts view="rows" thumb="start" count="3" \/>/);
  // More than 20: 20, said (22 posts, each another one: the same post twice is no list, the review of #225).
  const hrefs22 = Array.from({ length: 22 }, (_, i) => `/2026/10/p${i}/`);
  const data22 = withNews({ hrefs: hrefs22 });
  data22.links.items.push(...hrefs22.map((h, i) => ({ id: 100 + i, type: 'post', status: 'publish', link: `https://books.example.com${h}`, date: `2026-10-01 ${String(i).padStart(2, '0')}:00:00` })));
  const many = frontOf(data22);
  assert.match(many.front, /count="20"/);
  assert.match(many.said[0].why, /元の 22 件は、20 件までにしました/);
  // Without the table: WordPress's class for a post (post_class()) tells them; without it, nothing changes.
  assert.match(frontOf(withNews({ table: null, item: { cls: 'post-12 post type-post status-publish hentry' } })).front, /<RecentPosts/);
  assert.ok(!frontOf(withNews({ table: null })).front.includes('<RecentPosts'));
});

test('no list of posts: links to pages, two of one shape that are not posts, the page\'s own text: as measured', () => {
  for (const [what, data] of [['links to pages', withNews({ table: 'pages' })], ['links to no post', withNews({ hrefs: ['/about/', '/access/', '/shop/'] })], ['a page\'s class', withNews({ table: null, item: { cls: 'type-page' } })]]) {
    const { r, front, said } = frontOf(data);
    assert.ok(!front.includes('<RecentPosts') && said.length === 0, `${what}: ${front}`);
    assert.ok(front.includes('測ったときの記事 1'), `${what}: converted as measured`);
    assert.deepEqual(uncovered(data, r), [], what);
  }
  // A list in the page's own text is the page's (Content): never the layout's, never RecentPosts.
  const inText = frontOf(withNews({ inContent: true }));
  assert.ok(!inText.front.includes('<RecentPosts') && !inText.front.includes('測ったときの記事') && inText.said.length === 0, inText.front);
  // One post alone is no list.
  assert.ok(!frontOf(withNews({ hrefs: [NEWS_POSTS[0][0]] })).front.includes('<RecentPosts'));
});

test('the latest posts: a box of more than one post is no item (two columns side by side: a list in each, their headings kept)', () => {
  // The row of the two columns is of two boxes of one shape that link to posts, but each holds three:
  // each column's list is taken, not the row (the columns' headings would be lost unsaid).
  for (const [what, data] of [['the table', withNews({ columns: 2 })], ['the class', withNews({ columns: 2, table: null, item: { cls: 'post type-post hentry' } })]]) {
    const { r, front, said } = frontOf(data);
    assert.equal((front.match(/<RecentPosts view="rows" thumb="none" count="3" \/>/g) ?? []).length, 2, `${what}: ${front}`);
    assert.ok(front.includes('<Heading level="2">お知らせ</Heading>') && front.includes('<Heading level="2">ブログ</Heading>'), `${what}: the headings kept`);
    assert.ok(!front.includes('測ったときの記事'), what);
    // Said for each (the same line twice is said once, counted twice: §3.4).
    assert.equal(said.reduce((n, l) => n + l.count, 0), 2, what);
    layoutsHold(r);
    assert.deepEqual(uncovered(data, r), [], what);
  }
  // The blog's column is not the latest three (the news are): said, with the table.
  assert.deepEqual(frontOf(withNews({ columns: 2 })).said.map((l) => /最新の記事の順と違います/.test(l.why)), [false, true]);
});

test('the fixed pages\' width (B14): normal where a sidebar stands beside the text, however narrow its column', () => {
  // The left sidebar's post page given as its fixed page: its column (788px) is the narrow width the theme takes.
  const c = cases.find((x) => x.dir === 'classic-theme/left-sidebar');
  const data = plain(load(c));
  const asPage = (page) => ({ ...plain(page), page: 'page', url: 'https://books.example.com/about/' });
  data.pages['page-1280'] = asPage(data.pages['single-1280']);
  const beside = inferClassicTheme(data, opts);
  assert.equal(beside.layouts.page?.sidebar, 'start', 'the sidebar beside the text');
  assert.equal(beside.pageWidth, null);
  assert.ok(!beside.report.some((l) => l.code === 'page-width'));
  // Without the sidebar: narrow, said.
  const page = data.pages['page-1280'];
  const row = page.body.kids[0].kids[1];
  const before = row.kids.length;
  row.kids = row.kids.filter((k) => !(k.marks ?? []).some((m) => m.mark.startsWith('sidebar')));
  assert.equal(row.kids.length, before - 1, 'the sidebar taken out');
  const alone = inferClassicTheme(data, opts);
  assert.equal(alone.pageWidth, 'narrow');
  assert.deepEqual(alone.report.filter((l) => l.code === 'page-width').map(lineOf), ['page-width/layout-page/guess: 固定ページの本文の幅 788px → 狭い（788px）']);
});

// The review of #225 (round 12): a band after the P0 sample's top page's content, of shapes that read
// like a list of posts and are not, and of ones that are, with the export's table of addresses
// (links.json) as the screen hands it. The boxes as the review's PoC (b14/shapes*.mjs) makes them.
const P0_POSTS = ['https://shop.example.com/2026/12/third/', 'https://shop.example.com/2026/12/second/', 'https://shop.example.com/2026/12/hello/'];
const BAND_STYLE = { display: 'block', fontSize: '16px', color: 'rgb(51, 51, 51)', lineHeight: '24px' };
function bandBox(spec, key, x, y, w, h) {
  const [tag, props = {}, kids = []] = spec;
  const n = { key, tag, rect: { x, y, w, h }, s: { ...BAND_STYLE, ...(props.s ?? {}) } };
  for (const k of ['id', 'cls', 'text', 'marks']) if (props[k] !== undefined) n[k] = props[k];
  if (props.attrs) n.attrs = props.attrs;
  if (kids.length > 0) {
    const across = props.across ?? kids.length;
    const rowsOf = Math.ceil(kids.length / across);
    n.kids = kids.map((k, i) => bandBox(k, `${key}/${i}`, x + (i % across) * (w / across), y + Math.floor(i / across) * (h / rowsOf), w / across - 4, h / rowsOf - 4));
  }
  return n;
}
const bA = (href, text, kids = []) => ['a', { attrs: { href }, text, s: { display: 'inline' } }, kids];
const bImg = (src) => ['img', { attrs: { src, alt: 'x' } }];
const bNews = (words = 'お知らせ') => ['ul', { cls: 'news' }, P0_POSTS.map((p, i) => ['li', {}, [bA(p, `${words} ${i}`), ['time', { text: `2026-12-0${3 - i}` }]]])];
function p0Band(spec, { frontWidgets = false } = {}) {
  const data = plain(load(cases.find((x) => x.dir === 'wp-export')));
  data.links = JSON.parse(read('../source/fixtures/wp-export/content/links.json'));
  // A widget area of the top page's own, with the latest posts (5) in it (b14/shapes3.mjs).
  if (frontWidgets) data.widgets.areas.push({ id: 'front-1', name: 'トップのウィジェット', description: '', widgets: [{ id: 'recent-posts-9', type: 'recent-posts', name: '最近の投稿', mark: 'widget recent-posts-9', settings: { title: '新着', number: 5, show_date: false } }] });
  data.pages['front-1280'].body.kids[1].kids.push(bandBox(['section', { cls: 'front-extra' }, [spec]], '0/1/3', 90, 560, 1100, 30));
  return data;
}

test('the review of #225, low 1: boxes that link to posts but are not a list of the latest posts are converted as measured, their words kept', () => {
  const not = {
    'feature cards (a heading, words, a link each to a post)': [['div', { cls: 'features', across: 3 }, P0_POSTS.map((p, i) => ['div', { cls: 'feature' }, [['h3', { text: `強み ${i}` }], ['p', { text: `当社の強みの説明 ${i}` }], bA(p, '詳しく見る')]])], '強み 0'],
    'a sentence with two posts\' links in it': [['p', { cls: 'lead', text: '新しい記事を書きました。ぜひご覧ください。' }, [bA(P0_POSTS[0], '冬の新作'), bA(P0_POSTS[1], '営業日のお知らせ')]], '新しい記事を書きました'],
    'a menu of posts without the plugin\'s mark (nav > ul > li > a)': [['nav', { cls: 'pickup-navigation', attrs: { 'aria-label': 'おすすめ' } }, [['ul', { cls: 'menu', across: 3 }, P0_POSTS.map((p, i) => ['li', { cls: 'menu-item' }, [bA(p, `おすすめ ${i}`)]])]]], 'おすすめ 0'],
    'banners all to one post': [['div', { cls: 'banners', across: 3 }, [0, 1, 2].map((i) => ['div', { cls: 'banner' }, [bA(P0_POSTS[0], '', [bImg(`https://shop.example.com/b${i}.jpg`)])]])], null],
    'two buttons to two posts': [['div', { cls: 'wp-block-buttons', across: 2 }, [0, 1].map((i) => ['div', { cls: 'wp-block-button' }, [['a', { cls: 'wp-block-button__link', attrs: { href: P0_POSTS[i] }, text: `ボタン ${i}`, s: { display: 'inline-block', paddingTop: '10px', paddingLeft: '20px', backgroundColor: 'rgb(0, 0, 128)' } }]]])], 'ボタン 0'],
  };
  for (const [what, [spec, words]] of Object.entries(not)) {
    const r = inferClassicTheme(p0Band(spec), opts);
    const front = r.layouts.front?.source ?? '';
    assert.ok(!front.includes('<RecentPosts') && !r.report.some((l) => l.code === 'front-recent'), `${what}: ${front}`);
    if (words !== null) assert.ok(front.includes(words), `${what}: its words kept: ${front}`);
  }
  // A list of the latest posts still is one: a news list (a date each), cards of posts (a picture, a title).
  const news = inferClassicTheme(p0Band(bNews()), opts).layouts.front.source;
  assert.match(news, /<RecentPosts view="rows" thumb="none" count="3" \/>/);
  const cards = inferClassicTheme(p0Band(['div', { cls: 'posts', across: 3 }, P0_POSTS.map((p, i) => ['article', { cls: 'post type-post status-publish' }, [bA(p, '', [bImg(`https://shop.example.com/i${i}.jpg`)]), ['h2', { text: `記事 ${i}` }, [bA(p, `記事 ${i}`)]]]])]), opts).layouts.front.source;
  assert.match(cards, /<RecentPosts view="cards" columns="3" thumb="start" count="3" \/>/);
});

test('the review of #225, low 2: the latest posts of a widget on the top page are the widget\'s (its number), not a list measured', () => {
  const spec = ['div', { cls: 'front-widgets', marks: [{ at: 0, mark: 'sidebar front-1' }, { at: 0, mark: 'widget recent-posts-9' }, { at: 2, mark: '/widget' }, { at: 2, mark: '/sidebar' }] }, [['h2', { cls: 'widget-title', text: '新着' }], ['ul', {}, P0_POSTS.map((p, i) => ['li', {}, [bA(p, `新着 ${i}`)]])]]];
  const r = inferClassicTheme(p0Band(spec, { frontWidgets: true }), opts);
  const front = r.layouts.front.source;
  assert.ok(front.includes('<RecentPosts view="titles" count="5" />') && !front.includes('count="3"'), front);
  assert.ok(!r.report.some((l) => l.code === 'front-recent' && l.area === 'layout-front'), r.report.map(lineOf).join('\n'));
});

test('the review of #225, information 1: at most 4 lists of the latest posts on the top page; the others as measured, said', () => {
  const r = inferClassicTheme(p0Band(['div', { cls: 'many' }, [1, 2, 3, 4, 5, 6].map((i) => bNews(`欄 ${i}`))]), opts);
  const front = r.layouts.front.source;
  assert.equal((front.match(/<RecentPosts /g) ?? []).length, 4, front);
  assert.ok(front.includes('欄 5 0') && front.includes('欄 6 0'), 'the fifth and sixth as measured');
  const said = r.report.filter((l) => l.code === 'front-recent-many');
  assert.equal(said.length, 1, r.report.map(lineOf).join('\n'));
  assert.deepEqual(uncovered(p0Band(['div', { cls: 'many' }, [1, 2, 3, 4, 5, 6].map((i) => bNews(`欄 ${i}`))]), r), []);
});
