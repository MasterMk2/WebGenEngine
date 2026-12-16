// Tests of the migration plugin's zip on the screen 「WordPress からインポート」 (docs/design/classic-
// theme-import.md E3a): the zip read by its central directory only (each local header checked against
// it, each file taken out to its declared size and no further, the bytes taken out checked), refusing a
// size declared too small or too large, a local header that says otherwise, a name with "..", ZIP64,
// files over each other; then checkExport → inferClassicTheme → what the screen sends and writes,
// with the sample export (packages/source/fixtures/wp-export/) zipped here in four ways.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { deflateRawSync } from 'node:zlib';
import { createSourceFormat } from '../source/js/source-format.mjs';
import {
  classicPlan, contentTotals, crc32, dayWords, draftChoices, extract, inflateRaw, nowWords, openExport, pageViews, pictureRows, pluginLines, previewParts, readDirectory,
  reportGroups, skeleton, sourcesOf, tooLargeWords, writePlan, wxrBody, wxrSends,
} from './classic-import-core.mjs';
import * as core from './classic-import-core.mjs';
import { applyHanded, handedTheme, handOver, HAND_MINUTES } from './classic-handoff-core.mjs';
import { inferClassicTheme } from './classic-theme-core.mjs';
import { checkExport, LIMITS, sha256 } from './wp-export-core.mjs';

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const schema = JSON.parse(read('../source/schema.json'));
const defaults = JSON.parse(read('../source/theme.default.json'));
const fonts = JSON.parse(read('../source/fonts.json')).fonts;
const fmt = createSourceFormat(schema);
const DATE = '2026-12-11';
const HEAD = `<!-- WordPress のテーマ（従来型）から変換（試験提供）・${DATE} -->\n`;

// The sample export's files, by their names in the zip.
const ROOT = new URL('../source/fixtures/wp-export/', import.meta.url);
function sampleFiles() {
  const out = [];
  const walk = (dir, prefix) => {
    for (const name of readdirSync(new URL(dir, ROOT)).sort()) {
      const rel = `${prefix}${name}`;
      if (statSync(new URL(rel, ROOT)).isDirectory()) walk(`${rel}/`, `${rel}/`);
      else out.push({ name: rel, bytes: new Uint8Array(readFileSync(new URL(rel, ROOT))) });
    }
  };
  walk('./', '');
  return out;
}

/**
 * A zip of files [{ name, bytes, method (0 stored, 8 deflate), descriptor }] as the plugin writes one
 * (each local header, its data, a data descriptor when asked, then the central directory). `tweak(cd,
 * entries)` may change the central directory's fields before it is written.
 */
function zip(files, { method = 8, descriptor = true, folders = [], tweakCentral = null, tweakLocal = null } = {}) {
  const chunks = [];
  let offset = 0;
  const central = [];
  const push = (b) => {
    chunks.push(b);
    offset += b.length;
  };
  for (const name of folders) files = [{ name, bytes: new Uint8Array(0), method: 0, descriptor: false }, ...files];
  for (const f of files) {
    const m = f.method ?? method;
    const d = f.descriptor ?? descriptor;
    const nameBytes = new TextEncoder().encode(f.name);
    const data = m === 8 ? new Uint8Array(deflateRawSync(f.bytes)) : f.bytes;
    const crc = crc32(f.bytes);
    const e = { name: f.name, nameBytes, method: m, flags: d ? 8 : 0, crc, packed: data.length, size: f.bytes.length, local: offset };
    tweakLocal?.(e);
    const head = Buffer.alloc(30);
    head.writeUInt32LE(0x04034b50, 0);
    head.writeUInt16LE(20, 4);
    head.writeUInt16LE(e.flags, 6);
    head.writeUInt16LE(e.method, 8);
    head.writeUInt32LE(d ? 0 : e.crc, 14);
    head.writeUInt32LE(d ? 0 : e.packed, 18);
    head.writeUInt32LE(d ? 0 : e.size, 22);
    head.writeUInt16LE(e.nameBytes.length, 26);
    push(new Uint8Array(head));
    push(e.nameBytes);
    push(data);
    if (d) {
      const dd = Buffer.alloc(16);
      dd.writeUInt32LE(0x08074b50, 0);
      dd.writeUInt32LE(crc, 4);
      dd.writeUInt32LE(data.length, 8);
      dd.writeUInt32LE(f.bytes.length, 12);
      push(new Uint8Array(dd));
    }
    central.push({ name: f.name, nameBytes: new TextEncoder().encode(f.name), method: m, flags: d ? 8 : 0, crc, packed: data.length, size: f.bytes.length, local: e.local, disk: 0 });
  }
  tweakCentral?.(central);
  const cdStart = offset;
  for (const c of central) {
    const b = Buffer.alloc(46);
    b.writeUInt32LE(0x02014b50, 0);
    b.writeUInt16LE(20, 4);
    b.writeUInt16LE(20, 6);
    b.writeUInt16LE(c.flags, 8);
    b.writeUInt16LE(c.method, 10);
    b.writeUInt32LE(c.crc, 16);
    b.writeUInt32LE(c.packed, 20);
    b.writeUInt32LE(c.size, 24);
    b.writeUInt16LE(c.nameBytes.length, 28);
    b.writeUInt16LE(c.disk, 34);
    b.writeUInt32LE(c.local, 42);
    push(new Uint8Array(b));
    push(c.nameBytes);
  }
  const eocd = Buffer.alloc(22);
  eocd.writeUInt32LE(0x06054b50, 0);
  eocd.writeUInt16LE(central.length, 8);
  eocd.writeUInt16LE(central.length, 10);
  eocd.writeUInt32LE(offset - cdStart, 12);
  eocd.writeUInt32LE(cdStart, 16);
  push(new Uint8Array(eocd));
  const out = new Uint8Array(offset);
  let at = 0;
  for (const c of chunks) {
    out.set(c, at);
    at += c.length;
  }
  return out;
}

/** A reader of bytes as the page reads a File (a slice at a time), counting what it was asked. */
function reader(bytes) {
  const asked = [];
  const read = async (start, end) => {
    asked.push([start, end]);
    return bytes.slice(start, end);
  };
  return { read, asked };
}

const open = (bytes, opts) => {
  const r = reader(bytes);
  return openExport(r.read, bytes.length, opts).then((got) => ({ got, asked: r.asked }));
};

// ------------------------------------------------------------ the zip

test('the sample export opens in four ways: deflated or stored, with or without data descriptors, folders too', async () => {
  const files = sampleFiles();
  for (const [method, descriptor] of [[8, true], [0, false], [8, false], [0, true]]) {
    const bytes = zip(files, { method, descriptor, folders: ['content/', 'pages/'] });
    const { got, asked } = await open(bytes);
    assert.equal(got.ok, true, `${method}/${descriptor}: ${got.why}`);
    assert.deepEqual(got.refused, []);
    assert.deepEqual(got.wxr, ['content/wxr-001.xml', 'content/wxr-002.xml']);
    assert.deepEqual(Object.keys(got.pages).sort(), ['front-1280', 'front-375', 'list-1280', 'page-1280', 'single-1280', 'single-375']);
    // The WXR files' bytes as they were (the rest is read, its bytes not kept: L2 below).
    for (const f of files.filter((x) => x.name.startsWith('content/wxr-'))) assert.deepEqual(got.files.get(f.name), f.bytes, f.name);
    assert.deepEqual(got.site, JSON.parse(new TextDecoder().decode(files.find((f) => f.name === 'site/site.json').bytes)));
    // Read a slice at a time: the end (for the directory), then each file's header and data.
    const largest = Math.max(...files.map((f) => (method === 8 ? deflateRawSync(f.bytes).length : f.bytes.length)));
    assert.ok(asked.every(([s, e]) => e - s <= Math.max(22 + 0xffff, largest)), 'read a slice at a time');
  }
});

test('a zip the plugin made mixed (some stored, some deflated) opens', async () => {
  const files = sampleFiles().map((f, i) => ({ ...f, method: i % 2 === 0 ? 8 : 0 }));
  const { got } = await open(zip(files));
  assert.equal(got.ok, true, got.why);
});

test('a size declared too small: taken out to it and no further, then refused', async () => {
  const files = sampleFiles();
  let inflated = 0;
  const counting = async (data, limit) => {
    const r = await inflateRaw(data, limit);
    if (r.ok) inflated += r.bytes.length;
    return r;
  };
  let declared = 0;
  const bytes = zip(files, { tweakCentral: (cd) => {
    const c = cd.find((x) => x.name === 'content/wxr-001.xml');
    // Smaller than it inflates to, yet no smaller than its data (else it is no deflate of that size).
    c.size = c.packed + 10;
    declared = c.size;
  } });
  const real = files.find((f) => f.name === 'content/wxr-001.xml').bytes.length;
  assert.ok(declared < real);
  const { got } = await open(bytes, { inflate: counting });
  assert.equal(got.ok, false);
  assert.equal(got.code, 'over');
  assert.match(got.why, /content\/wxr-001\.xml/);
  // The files before it, each to its own size; nothing of the WXR kept past its declared size.
  assert.ok(inflated <= files.filter((f) => f.name < 'content/wxr-001.xml').reduce((n, f) => n + f.bytes.length, 0));
  // Data much larger than the size declared is no deflate of it: refused before inflating.
  let tried = 0;
  const tiny = zip(files, { tweakCentral: (cd) => { cd.find((x) => x.name === 'content/wxr-001.xml').size = 10; } });
  const r = await open(tiny, { inflate: async (d, l) => { tried += 1; return inflateRaw(d, l); } });
  assert.equal(r.got.code, 'local');
  assert.equal(tried, files.filter((f) => f.name < 'content/wxr-001.xml').length);
});

test('a size declared too large: refused (the bytes taken out, not the declared size, count)', async () => {
  const bytes = zip(sampleFiles(), { tweakCentral: (cd) => { cd.find((c) => c.name === 'site/site.json').size += 7; } });
  const { got } = await open(bytes);
  assert.equal(got.ok, false);
  assert.equal(got.code, 'size');
  const stored = zip(sampleFiles(), { method: 0, descriptor: true, tweakCentral: (cd) => { cd.find((c) => c.name === 'site/site.json').size += 7; } });
  assert.equal((await open(stored)).got.code, 'local');
});

test('a declared size that agrees with the zip but not the manifest: checkExport refuses it by the bytes taken out', async () => {
  const files = sampleFiles().map((f) => (f.name === 'site/menus.json' ? { ...f, bytes: new Uint8Array([...f.bytes, 0x20]) } : f));
  const { got } = await open(zip(files));
  assert.equal(got.ok, false);
  assert.equal(got.code, 'size');
  assert.match(got.why, /menus\.json の大きさが目録と一致しません/);
});

test('the central directory and a local header that disagree: refused', async () => {
  const name = await open(zip(sampleFiles(), { tweakLocal: (e) => { if (e.name === 'site/site.json') e.nameBytes = new TextEncoder().encode('site/sitf.json'); } }));
  assert.equal(name.got.code, 'local');
  assert.match(name.got.why, /site\/site\.json/);
  const method = await open(zip(sampleFiles(), { tweakLocal: (e) => { if (e.name === 'manifest.json') e.method = 0; } }));
  assert.equal(method.got.code, 'local');
  const sizes = await open(zip(sampleFiles(), { descriptor: false, tweakLocal: (e) => { if (e.name === 'site/widgets.json') e.size += 1; } }));
  assert.equal(sizes.got.code, 'local');
  const flags = await open(zip(sampleFiles(), { tweakLocal: (e) => { if (e.name === 'site/widgets.json') e.flags |= 1; } }));
  assert.equal(flags.got.code, 'local');
});

test('names out of the list ("..", a leading "/", "\\") and unknown ones: refused before anything is taken out', async () => {
  for (const bad of ['../manifest.json', 'content/../manifest.json', '/manifest.json', 'site\\site.json', 'pages/front-1280.json.exe']) {
    let inflated = 0;
    const files = [...sampleFiles(), { name: bad, bytes: new TextEncoder().encode('{}') }];
    const { got } = await open(zip(files), { inflate: async (d, l) => { inflated += 1; return inflateRaw(d, l); } });
    assert.equal(got.ok, false, bad);
    assert.equal(got.code, 'name', bad);
    assert.equal(inflated, 0, bad);
  }
});

test('not a zip, ZIP64, spread over disks, a directory past its end, files over each other: refused', async () => {
  assert.equal((await open(new TextEncoder().encode('not a zip at all, only words'))).got.code, 'not-zip');
  assert.equal((await open(new Uint8Array(10))).got.code, 'not-zip');
  const good = zip(sampleFiles());
  const z64 = good.slice();
  new DataView(z64.buffer).setUint16(z64.length - 22 + 10, 0xffff, true);
  new DataView(z64.buffer).setUint16(z64.length - 22 + 8, 0xffff, true);
  assert.equal((await open(z64)).got.code, 'zip64');
  const big = zip(sampleFiles(), { tweakCentral: (cd) => { cd[0].size = 0xffffffff; } });
  assert.equal((await open(big)).got.code, 'zip64');
  const disks = zip(sampleFiles(), { tweakCentral: (cd) => { cd[1].disk = 1; } });
  assert.equal((await open(disks)).got.code, 'disks');
  const past = good.slice();
  new DataView(past.buffer).setUint32(past.length - 22 + 16, 3, true);
  assert.equal((await open(past)).got.code, 'not-zip');
  // The first file's data said to run over the next one's local header.
  const over = zip(sampleFiles(), { tweakCentral: (cd) => { cd[0].packed = cd[1].local - cd[0].local; } });
  const { got } = await open(over);
  assert.equal(got.ok, false);
  assert.equal(got.code, 'local');
});

test('a broken deflate and a wrong CRC: refused; the reader as it is given', async () => {
  const files = sampleFiles();
  const bytes = zip(files, { descriptor: true });
  const dir = await readDirectory(reader(bytes).read, bytes.length);
  assert.equal(dir.ok, true);
  const e = dir.entries.find((x) => x.name === 'manifest.json');
  const r = reader(bytes);
  const place = { start: e.local + 30 + e.nameBytes.length, end: e.local + 30 + e.nameBytes.length + e.compressedSize };
  assert.equal((await extract(r.read, e, place)).ok, true);
  const cut = await extract(async (s, end) => bytes.slice(s, end).map((b, i) => (i > 5 ? 0xff : b)), e, place);
  assert.equal(cut.ok, false);
  assert.ok(['broken', 'over', 'size'].includes(cut.code), cut.code);
  const crc = await extract(r.read, { ...e, crc: (e.crc + 1) >>> 0 }, place);
  assert.equal(crc.code, 'size');
  assert.equal((await inflateRaw(new Uint8Array(deflateRawSync(Buffer.alloc(5000))), 100)).code, 'over');
});

// ------------------------------------------------------------ what the screen sends and writes

async function sample() {
  const { got } = await open(zip(sampleFiles()));
  assert.equal(got.ok, true, got.why);
  return got;
}
const planOf = (checked) => classicPlan(checked, { schema, defaults, current: defaults, fonts, date: DATE });
// A post's body as the blog writes it (blog.md §7): what a layout's Content takes.
const POST_BODY = fmt.parse('<Section padding="lg" width="narrow">\n  <Stack gap="md">\n    <Heading level="1">題名</Heading>\n    <Text>本文です。</Text>\n  </Stack>\n</Section>\n');

test('checkExport → inferClassicTheme → the drafts: each parses as itself, the trial\'s comment at its head', async () => {
  const checked = await sample();
  const plan = planOf(checked);
  // The sample's theme: a post, a list and a top page in their layouts, the post's and the top page's
  // with the sidebar; its page is the body alone (no layout: layout-plain).
  for (const area of ['header', 'footer', 'post', 'posts', 'front']) {
    const src = plan.drafts[area];
    assert.equal(typeof src, 'string', area);
    assert.ok(src.startsWith(HEAD), `${area}: ${src.slice(0, 80)}`);
    assert.equal(fmt.serializeCanonical(fmt.parse(src)), src, area);
  }
  assert.equal(plan.drafts.page, null);
  assert.match(plan.notMade.page, /本文だけのため、作成していません/);
  assert.deepEqual(plan.drafts.sidebars.map((s) => [s.name, s.label]), [['sidebar', 'サイドバー']]);
  assert.ok(plan.drafts.sidebars[0].source.startsWith(HEAD));
  assert.ok(!('top' in plan.drafts), 'the top page\'s body is not written (§2.9.6 の 1)');
  assert.ok(plan.changes.length > 0);
  // What is sent: the areas chosen, and the sidebars the layouts chosen use (each once).
  const side = [{ name: 'sidebar', label: 'サイドバー', source: plan.drafts.sidebars[0].source }];
  assert.deepEqual(sourcesOf(plan.drafts, new Set(['header'])), { header: plan.drafts.header, footer: null, post: null, posts: null, page: null, front: null, parts: [] });
  for (const kind of ['post', 'posts', 'front']) assert.match(plan.drafts[kind], /<Part name="sidebar" \/>/, kind);
  assert.deepEqual(sourcesOf(plan.drafts, new Set(['post', 'front'])).parts, side);
  assert.deepEqual(sourcesOf(plan.drafts), { header: plan.drafts.header, footer: plan.drafts.footer, post: plan.drafts.post, posts: plan.drafts.posts, page: null, front: plan.drafts.front, parts: side });
  assert.ok(core.anyDraft(plan.drafts));
  assert.ok(!core.anyDraft({ header: null, footer: null, post: null, posts: null, page: null, front: null, sidebars: [] }));
});

test('the report by area: in order, with how many places, a line to choose said only (left as it is, the editor)', async () => {
  const groups = reportGroups([
    { code: 'round-space', area: 'header', kind: 'round', title: 'a', why: 'b', next: '', count: 3, page: 'front-1280', rect: { x: 0, y: 0, w: 1, h: 1 } },
    { code: 'choose-align', area: 'footer', kind: 'choose', title: 'c', why: '左揃えにしました', next: '左揃え・中央揃え・右揃えから選択してください。', count: 1 },
    { code: 'sidebar', area: 'sidebar', kind: 'skip', title: 'd', why: 'e', next: 'f', count: 1 },
    { code: 'x', area: 'page', kind: 'guess', title: 'g', why: 'h', next: '', count: 1 },
    { code: 'y', area: 'unknown-area', kind: 'skip', title: 'i', why: 'j', next: '', count: 1 },
    { code: 'z', area: 'top', kind: 'skip', title: 'k', why: 'l', next: '', count: 1 },
    { code: 'w', area: 'layout-front', kind: 'skip', title: 'm', why: 'n', next: '', count: 1 },
  ]);
  // The sidebar and the layouts are written now (E3b); the top page's body made from the measured page is not.
  assert.deepEqual(groups.map((g) => [g.area, g.unused]), [['page', false], ['header', false], ['footer', false], ['sidebar', false], ['layout-front', false], ['top', true], ['unknown-area', false]]);
  assert.equal(groups[1].lines[0].many, '（3 か所）');
  assert.equal(groups[1].lines[0].tag, '近い値');
  assert.equal(groups[2].lines[0].tag, '要確認');
  assert.match(groups[2].lines[0].next, /インポートしたあと、必要ならエディタで揃え/);
  const plan = planOf(await sample());
  assert.ok(plan.groups.length > 0);
  assert.ok(plan.groups.every((g) => g.lines.every((l) => typeof l.title === 'string' && typeof l.tag === 'string')));
});

test('the pictures of the drafts, each once with its old address; the pages measured and why not', async () => {
  // The header's, the layouts' and the sidebar's; not the top page's body (not written). A box's key
  // is its place in its own page: the same key on two pages is two pictures, the same box in two
  // areas (the top page's body and its layout) one.
  const rows = pictureRows([
    { url: 'https://shop.example.com/logo.png', alt: 'ロゴ', area: 'header', key: '0/1', logo: true, page: 'single-1280' },
    { url: 'https://shop.example.com/a.jpg', alt: 'a', area: 'top', key: '0/2', page: 'front-1280' },
    { url: 'https://shop.example.com/a.jpg', alt: 'a', area: 'layout-front', key: '0/2', page: 'front-1280' },
    { url: 'https://shop.example.com/b.jpg', alt: 'b', area: 'sidebar', key: '0/3', page: 'single-1280' },
    { url: 'https://shop.example.com/c.jpg', alt: 'c', area: 'layout-post', key: '0/2', page: 'single-1280' },
    { url: 'https://shop.example.com/b.jpg', alt: 'b', area: 'layout-post', key: '0/3', page: 'single-1280' },
  ]);
  assert.deepEqual(rows, [
    { url: 'https://shop.example.com/logo.png', alt: 'ロゴ', logo: true, where: 'ヘッダー' },
    { url: 'https://shop.example.com/a.jpg', alt: 'a', logo: false, where: 'レイアウト（トップ）' },
    { url: 'https://shop.example.com/b.jpg', alt: 'b', logo: false, where: 'サイドバー・レイアウト（記事）' },
    { url: 'https://shop.example.com/c.jpg', alt: 'c', logo: false, where: 'レイアウト（記事）' },
  ]);
  const checked = await sample();
  const views = pageViews(checked);
  assert.deepEqual(views.map((v) => v.kind), ['front', 'single', 'page', 'list']);
  assert.ok(views[0].widths[1280].box !== null && views[0].widths[375].box !== null);
  assert.match(views[2].widths[375].note, /時間内に読み込めませんでした/);
  assert.match(views[3].widths[375].note, /測らない設定/);
  const refused = { ...checked, pages: { ...checked.pages, 'list-1280': undefined }, refused: [{ name: 'pages/list-1280.json', code: 'page', why: 'x' }] };
  delete refused.pages['list-1280'];
  assert.match(pageViews(refused)[3].widths[1280].note, /正しくないため/);
});

test('an outline of a page: lines and words only, the outer boxes first, at most max', async () => {
  const checked = await sample();
  const s = skeleton(checked.pages['front-1280']);
  assert.equal(s.width, 1280);
  assert.ok(s.height > 0 && s.boxes.length > 10);
  assert.ok(s.boxes.every((b, i) => i === 0 || b.depth >= s.boxes[i - 1].depth));
  assert.ok(s.boxes.every((b) => b.w > 0 && b.h > 0 && b.words.length <= 60));
  assert.ok(s.boxes.some((b) => b.kind === 'link') && s.boxes.some((b) => b.words !== ''));
  const few = skeleton(checked.pages['front-1280'], 5);
  assert.equal(few.boxes.length, 5);
  assert.equal(few.more, s.boxes.length - 5);
  assert.deepEqual(skeleton(null).boxes, []);
});

test('what is sent for each WXR file: the file with the table of addresses and Yoast SEO\'s data, counted against the limit', async () => {
  const checked = await sample();
  const sends = wxrSends(checked, 8 * 1024 * 1024);
  assert.deepEqual(sends.items.map((i) => i.name), checked.wxr);
  assert.equal(sends.extras.links, checked.links);
  assert.equal(sends.extras.yoast, checked.plugins.yoast);
  assert.ok(sends.extraBytes > 0);
  assert.deepEqual(sends.tooLarge, []);
  const small = wxrSends(checked, sends.items[0].bytes.length + sends.extraBytes - 1);
  assert.ok(small.tooLarge.includes('content/wxr-001.xml'));
  assert.match(tooLargeWords(small, 1000, (n) => `${n} バイト`), /content\/wxr-001\.xml.*--import-wxr --links --yoast --aioseo/);
  assert.equal(tooLargeWords(sends, 1, String), null);
  const body = wxrBody('wge-export-shop.zip', sends.items[0], 'QUJD', sends.extras, true);
  assert.deepEqual(Object.keys(body), ['name', 'data', 'dryRun', 'links', 'yoast'], 'no "aioseo" when the export has none');
  // All in One SEO's data (wp-plugin-data.md §10.3): sent with each file, and counted.
  const aioseo = { version: 1, plugin: '4.9.8', posts: [{ id: 10, type: 'post', title: '', description: '説明。', noindex: false, canonical: '' }], unread: 0 };
  const withAioseo = wxrSends({ ...checked, plugins: { ...checked.plugins, aioseo } }, 8 * 1024 * 1024);
  assert.equal(withAioseo.extras.aioseo, aioseo);
  assert.equal(withAioseo.extraBytes, sends.extraBytes + new TextEncoder().encode(JSON.stringify(aioseo)).length);
  assert.deepEqual(Object.keys(wxrBody('wge-export-shop.zip', sends.items[0], 'QUJD', withAioseo.extras, true)), ['name', 'data', 'dryRun', 'links', 'yoast', 'aioseo']);
  assert.equal(body.name, 'wge-export-shop.zip / content/wxr-001.xml');
  // Without plugins/yoast.json, null (the import reads none).
  assert.equal(wxrSends({ ...checked, plugins: { yoast: null } }, 1e9).extras.yoast, null);
  // The fixed pages' width the theme's pages say (B14): "narrow" sent with each file, and counted; anything else none.
  const narrow = wxrSends(checked, 8 * 1024 * 1024, null, 0, 'narrow');
  assert.equal(narrow.extraBytes, sends.extraBytes + '"narrow"'.length);
  assert.deepEqual(Object.keys(wxrBody('wge-export-shop.zip', sends.items[0], 'QUJD', narrow.extras, true)), ['name', 'data', 'dryRun', 'links', 'yoast', 'pageWidth']);
  assert.equal(wxrBody('wge-export-shop.zip', sends.items[0], 'QUJD', narrow.extras, true).pageWidth, 'narrow');
  for (const other of [null, 'normal', 'wide', 'full', 3]) assert.equal(wxrSends(checked, 1e9, null, 0, other).extras.pageWidth, null, String(other));
  // Whether the site let search engines in (site.json's blogPublic, the review of #253 I1): sent with
  // each file when the export says it (0 or 1), and counted; an older export's none, as before.
  for (const v of [0, 1]) {
    const told = wxrSends({ ...checked, site: { ...checked.site, blogPublic: v } }, 8 * 1024 * 1024);
    assert.equal(told.extras.blogPublic, v);
    assert.equal(told.extraBytes, sends.extraBytes + 1);
    assert.equal(wxrBody('wge-export-shop.zip', sends.items[0], 'QUJD', told.extras, true).blogPublic, v);
  }
  assert.equal(sends.extras.blogPublic, null);
  assert.ok(!('blogPublic' in body), 'none when the export does not say it');
});

test('the imports taken together, and whether they make the top page', () => {
  const t = contentTotals([
    { counts: { create: 3, createPosts: 2, createPages: 1, exists: 1, skip: 0, images: 2, notes: 4 }, items: [{ id: 'top', action: 'create' }] },
    { counts: { create: 2, createPosts: 2, createPages: 0, exists: 0, skip: 1, images: 0, notes: 0 }, items: [] },
  ]);
  assert.deepEqual(t, { create: 5, posts: 4, pages: 1, exists: 1, skip: 1, images: 2, notes: 4, top: true });
  assert.equal(contentTotals([{ counts: {}, items: [{ id: 'top', action: 'exists' }] }]).top, false);
});

test('the preview of each kind: the header and footer around the layout of its kind, or the fixed look and why', async () => {
  const plan = planOf(await sample());
  const at = (kind) => previewParts(plan, kind);
  assert.deepEqual(['front', 'single', 'list'].map((k) => [at(k).kind, at(k).main]), [['front', plan.drafts.front], ['post', plan.drafts.post], ['posts', plan.drafts.posts]]);
  assert.deepEqual(at('single').sidebars, plan.drafts.sidebars);
  assert.equal(at('single').content, '記事の本文');
  // No page layout (the theme's page is its body alone): the fixed look, and why.
  assert.equal(at('page').main, null);
  assert.match(at('page').explain, /^ページのレイアウト：元のテーマの固定ページは本文だけのため/);
  assert.match(at('page').note, /ページの本文/);
  // No top page's layout: the page's, as the server does.
  const noFront = previewParts({ ...plan, drafts: { ...plan.drafts, front: null, page: 'P' } }, 'front');
  assert.equal(noFront.main, 'P');
  assert.match(noFront.explain, /ページのレイアウトで表示しています/);
  assert.match(previewParts({ ...plan, drafts: { ...plan.drafts, front: null } }, 'front').explain, /^トップページのレイアウト：/);
});

test('the preview drawn as the server writes a page in its layout: the sidebar in place of its Part, the boxes it fills as frames', async () => {
  const { createRenderer } = await import('../source/js/render.mjs');
  const { createTemplates } = await import('../source/js/templates.mjs');
  const { createParts } = await import('../source/js/parts.mjs');
  const plan = planOf(await sample());
  const renderer = createRenderer(schema, defaults, read('../source/render/base.css'));
  const sheet = renderer.stylesheet({ forms: true, layout: true });
  assert.ok(sheet.length > renderer.stylesheet({ forms: true }).length, 'the layouts\' styles (Aside, sizes) are in');
  for (const kind of ['front', 'single', 'list']) {
    const parts = previewParts(plan, kind);
    const defs = Object.fromEntries(parts.sidebars.map((s) => [s.name, fmt.parse(s.source)]));
    const options = { inert: true, parts: defs, partsLenient: true, layoutLabel: core.frameWords, contentHtml: `<p class="wpi-preview-main">${parts.content}</p>` };
    const doc = core.previewDocument(parts, { fragment: (src) => renderer.renderFragment(fmt.parse(src), '  ', options), stylesheet: sheet });
    assert.ok(doc.startsWith('<!doctype html><html lang="ja"><head><meta http-equiv="Content-Security-Policy"'), kind);
    // The footer's words in their measured places around its link (texts; classic-theme-import.md §2.8.5).
    assert.ok(plan.drafts.footer.includes('© 2026 <Link href="/">合成の商店</Link>. All rights reserved.'), plan.drafts.footer);
    assert.match(doc, /© 2026 <a [^>]*>合成の商店<\/a>\. All rights reserved\./, kind);
    assert.ok(!/<script|<link|<Part|<Content/i.test(doc), kind);
    if (kind === 'list') {
      assert.match(doc, /（ここに記事の一覧が入ります）/);
      assert.ok(!doc.includes('wpi-preview-main">'), 'a list has no body of its own');
    } else {
      assert.match(doc, new RegExp(`<p class="wpi-preview-main">${parts.content}</p>`));
      // The sidebar, expanded as the server expands it: its words, in the layout's Aside.
      const side = fmt.parse(plan.drafts.sidebars[0].source);
      const expanded = createParts(schema).expandParts(createTemplates(schema).expandTemplate(fmt.parse(parts.main), POST_BODY), defs);
      assert.ok(!JSON.stringify(expanded).includes('"type":"Part"'));
      assert.ok(side.children.length > 0 && doc.includes('<aside'), kind);
      assert.match(doc, /最近の記事|カテゴリー|アーカイブ|サイドバー/, kind);
    }
    if (kind === 'single') assert.match(doc, /2026年12月11日（見本の日付）/);
  }
});

const IDS = { header: 'part-header', footer: 'part-footer', top: 'top', post: 'part-post', posts: 'part-posts', page: 'part-page', front: 'part-front' };
const part = (area, action, now, more = {}) => ({ id: IDS[area], area, action, now, ...more });
// A sidebar as the server's check names it (area "part").
const side = (name, action, now, more = {}) => ({ id: `part-${name}`, area: 'part', name, label: 'サイドバー', action, now, ...more });
const NONE = { state: 'none', revision: null };
// Drafts with a sidebar: the post's layout uses it, the list's does not.
const SIDE_DRAFTS = {
  header: 'h', footer: 'f', post: '<Content />\n<Aside>\n  <Part name="sidebar" />\n</Aside>\n', posts: '<PostList />\n', page: null, front: null,
  sidebars: [{ name: 'sidebar', label: 'サイドバー', source: 's', page: 'single-1280' }],
};

test('the drafts to choose: made, replaced without asking, replaced only when chosen, the same, refused, not made', () => {
  const drafts = { header: 'h', footer: 'f', post: null, posts: null, page: null, front: null, sidebars: [] };
  const choices = draftChoices([
    part('header', 'create', NONE),
    part('footer', 'replace', { state: 'draft', revision: 3 }, { confirm: true }),
  ], drafts, '', { post: '元のテーマの記事は本文だけのため、作成していません（今の WebGenEngine の形のままです）。' });
  assert.deepEqual(choices.map((c) => [c.area, c.can, c.checked, c.confirm]), [['header', true, true, false], ['footer', true, false, true], ['post', false, false, false], ['posts', false, false, false], ['page', false, false, false], ['front', false, false, false]]);
  assert.match(choices[1].reason, /インポート前の下書き/);
  assert.equal(choices[1].line, '今のフッター：下書きがあります（公開していません）。');
  // A layout not made says why (the conversion's report: layout-plain, layout-same, no-content…).
  assert.match(choices[2].reason, /本文だけのため、作成していません/);
  assert.equal(choices[3].reason, 'レイアウト（記事一覧）は作成していません。');
  const more = draftChoices([part('header', 'same', { state: 'draft', revision: 1 }), part('footer', 'refused', NONE, { message: '断りの文。' })], drafts);
  assert.deepEqual(more.slice(0, 2).map((c) => [c.can, c.checked]), [[false, false], [false, false]]);
  assert.equal(more[1].reason, '断りの文。');
  assert.equal(nowWords('top', { state: 'published' }), '今のトップページ：公開中です。');
  assert.equal(nowWords('post', { state: 'untouched' }), '今のレイアウト（記事）：作成したときのまま（何も入力されていません）。');
});

test('a layout and the sidebar it uses: chosen together; a sidebar that cannot be written keeps the layout from being written', () => {
  const ok = draftChoices([part('post', 'create', NONE), part('posts', 'create', NONE), side('sidebar', 'create', NONE)], SIDE_DRAFTS);
  const post = ok.find((c) => c.area === 'post');
  assert.deepEqual([post.can, post.checked], [true, true]);
  assert.match(post.reason, /^レイアウト（記事）の下書きを作成します（公開はしません）。サイドバー（共通パーツ「サイドバー」。ソースでの名前：sidebar）の下書きも作成します。$/);
  assert.equal(ok.find((c) => c.area === 'posts').reason, 'レイアウト（記事一覧）の下書きを作成します（公開はしません）。');
  for (const [sidebar, why] of [
    [side('sidebar', 'refused', NONE, { message: 'このサイトでは、共通パーツを作成できません。' }), /作成できないため、このレイアウトも作成できません。このサイトでは、共通パーツを作成できません。/],
    [side('sidebar', 'replace', { state: 'draft', revision: 2 }, { confirm: true }), /名前を決められませんでした/],
    [null, /確認できませんでした/],
  ]) {
    const c = draftChoices([part('post', 'create', NONE), ...(sidebar ? [sidebar] : [])], SIDE_DRAFTS).find((x) => x.area === 'post');
    assert.deepEqual([c.can, c.checked], [false, false]);
    assert.match(c.reason, why);
  }
  // A part of that name, even one never saved since it was made (a part is made with its words): never
  // replaced (the screen renames the sidebar; still there after the rounds, the layout waits). The same: kept.
  const untouched = draftChoices([part('post', 'create', NONE), side('sidebar', 'replace', { state: 'untouched', revision: 0 }, { confirm: false })], SIDE_DRAFTS)[2];
  assert.deepEqual([untouched.can, untouched.checked], [false, false]);
  assert.match(untouched.reason, /名前を決められませんでした/);
  assert.match(draftChoices([part('post', 'create', NONE), side('sidebar', 'same', { state: 'published', revision: 1 })], SIDE_DRAFTS)[2].reason, /今の下書きと同じ内容です/);
});

test('a sidebar whose name the site has: the next name, the layouts written so; the same zip again keeps the name it got', () => {
  const tried = new Set();
  // "sidebar" is someone's part (they wrote in it); "sidebar-2" a plugin's.
  const first = core.renameSidebars(SIDE_DRAFTS, [side('sidebar', 'replace', { state: 'draft', revision: 4 }, { confirm: true })], tried);
  assert.equal(first.renamed, 1);
  assert.deepEqual(first.drafts.sidebars.map((s) => [s.name, s.from]), [['sidebar-2', 'sidebar']]);
  assert.match(first.drafts.post, /<Part name="sidebar-2" \/>/);
  assert.equal(SIDE_DRAFTS.post.includes('sidebar-2'), false, 'the drafts given are not changed');
  const doc = fmt.parse(first.drafts.post);
  assert.equal(fmt.serializeCanonical(doc), first.drafts.post);
  const second = core.renameSidebars(first.drafts, [side('sidebar-2', 'refused', NONE, { reason: 'part-plugin', message: 'x' })], tried);
  assert.deepEqual(second.drafts.sidebars.map((s) => [s.name, s.from]), [['sidebar-3', 'sidebar']]);
  assert.match(second.drafts.post, /<Part name="sidebar-3" \/>/);
  // Free, or the same as its draft (the same zip again): kept.
  for (const p of [side('sidebar-3', 'create', NONE), side('sidebar-3', 'same', { state: 'published', revision: 1 })]) {
    assert.equal(core.renameSidebars(second.drafts, [p], tried).renamed, 0, p.action);
  }
  // A part of that name never saved since it was made: renamed too (a part is made with its words, by
  // 「共通パーツとして保存…」, unlike the header; PageStore::load leaves draft_saved_at null).
  const kept = core.renameSidebars(second.drafts, [side('sidebar-3', 'replace', { state: 'untouched', revision: 0 }, { confirm: false })], tried);
  assert.deepEqual(kept.drafts.sidebars.map((s) => s.name), ['sidebar-4']);
  const words = draftChoices([part('post', 'create', NONE), side('sidebar-3', 'create', NONE)], second.drafts).find((c) => c.area === 'post').reason;
  assert.match(words, /ソースでの名前：sidebar-3。同じ名前「sidebar」の共通パーツがすでにあるため/);
  // Not a layout's own part refused by another reason: not renamed (said as the sidebar refused).
  assert.equal(core.renameSidebars(SIDE_DRAFTS, [side('sidebar', 'refused', NONE, { reason: 'invalid' })]).renamed, 0);
  assert.equal(core.RENAME_ROUNDS, 5);
  // The name to show, as the server takes a part's (Api::partLabelOk: one line, 1–40 characters).
  assert.equal(core.partLabel('  ウィジェット\n エリア\t'), 'ウィジェット エリア');
  assert.equal(core.partLabel(''), 'サイドバー');
  const long = core.partLabel('𠮷'.repeat(50));
  assert.equal([...long].length, 40);
  assert.ok(long.endsWith('…'));
});

test('L-1 (the review of E3b): a sidebar\'s name to show keeps nothing that turns, hides or brackets the words around it', async () => {
  // As the server holds it (Plugins::wordsProblem, and no 「」 in an import's: Api::partLabelValid).
  for (const [from, to] of [
    ['\u{202E}ーバドイサ', 'ーバドイサ'], ['サ\u{200B}イド', 'サイド'], ['\u{0085}x', 'x'], ['サイド\u{2028}バー', 'サイド バー'], ['\u{2066}x\u{2069}', 'x'],
    ['」を置き換えます「', '』を置き換えます『'], ['\u{FEFF}', 'サイドバー'], ['\u{2800}', 'サイドバー'], ['\u{00AD}ウィ\u{FE0F}ジェット\u{E0041}', 'ウィジェット'],
  ]) assert.equal(core.partLabel(from), to, JSON.stringify(from));
  // From the export: an area's name and a sidebar's aria-label with them. Neither the part's name to show
  // nor the layouts' Aside (read aloud on the site) keeps them.
  const checked = await sample();
  const odd = (s) => `\u{202E}${s}\u{200B}\u{2066}\u{FE0F}」`;
  for (const a of checked.widgets?.areas ?? []) a.name = odd(a.name ?? '');
  for (const page of Object.values(checked.pages)) {
    const walk = (n) => {
      if (n?.attrs && typeof n.attrs['aria-label'] === 'string') n.attrs['aria-label'] = odd(n.attrs['aria-label']);
      for (const k of n?.kids ?? []) walk(k);
    };
    walk(page.body);
  }
  const plan = planOf(checked);
  const bad = /[\u{0080}-\u{009F}\u{061C}\u{200B}-\u{200F}\u{202A}-\u{202E}\u{2066}-\u{2069}\u{2028}\u{2029}\u{FEFF}]/u;
  assert.ok(plan.drafts.sidebars.length > 0);
  for (const s of plan.drafts.sidebars) assert.ok(!bad.test(s.label) && !/[「」]/.test(s.label), JSON.stringify(s.label));
  for (const kind of ['post', 'posts', 'front']) {
    const asides = [...plan.drafts[kind].matchAll(/aria-label="([^"]*)"/g)].map((m) => m[1]);
    assert.ok(asides.length > 0 && asides.every((l) => !bad.test(l)), `${kind}: ${JSON.stringify(asides)}`);
  }
  // Nor any other name read aloud the conversion writes (the menus' Nav in the header and footer, the
  // sidebars'): the server refuses a source with one (WpThemeParts::componentsOutside).
  const named = [plan.drafts.header, plan.drafts.footer, ...plan.drafts.sidebars.map((s) => s.source)].flatMap((src) => [...src.matchAll(/aria-label="([^"]*)"/g)].map((m) => m[1]));
  assert.ok(named.length > 0 && named.every((l) => !bad.test(l) && !/\u{FE0F}/u.test(l)), JSON.stringify(named));
});

test('what is written: as the check saw it, stopped when someone changed a part, a layout or a sidebar since', () => {
  const seen = [part('header', 'create', NONE), part('footer', 'replace', { state: 'draft', revision: 2 }, { confirm: true }), part('post', 'create', NONE), part('posts', 'create', NONE), side('sidebar', 'create', NONE)];
  const all = new Set(['header', 'footer', 'post', 'posts']);
  const ok = writePlan(seen, seen, SIDE_DRAFTS, all);
  assert.deepEqual(ok, {
    ok: true,
    sources: { header: 'h', footer: 'f', post: SIDE_DRAFTS.post, posts: SIDE_DRAFTS.posts, page: null, front: null, parts: [{ name: 'sidebar', label: 'サイドバー', source: 's' }] },
    expected: { 'part-header': null, 'part-footer': 2, 'part-post': null, 'part-posts': null, 'part-sidebar': null },
    confirm: ['part-footer'],
    count: 5,
  });
  // The list's layout only: no sidebar sent.
  const some = writePlan(seen, seen, SIDE_DRAFTS, new Set(['posts']));
  assert.deepEqual(some.sources.parts, []);
  assert.deepEqual(some.expected, { 'part-posts': null });
  // The footer, or the sidebar, saved by another screen since the check: nothing written.
  const moved = writePlan(seen, [seen[0], part('footer', 'replace', { state: 'draft', revision: 3 }, { confirm: true }), ...seen.slice(2)], SIDE_DRAFTS, all);
  assert.equal(moved.ok, false);
  assert.match(moved.why, /ほかの画面でフッターが変更されました/);
  const sideMoved = writePlan(seen, [...seen.slice(0, 4), side('sidebar', 'replace', { state: 'draft', revision: 0 }, { confirm: true })], SIDE_DRAFTS, all);
  assert.match(sideMoved.why, /ほかの画面で共通パーツ「サイドバー」が変更されました/);
  // A part the server would replace is never sent from here, even one as it was made the check saw so
  // (the review of E3b, L-2: the screen gives a sidebar another name instead).
  const asMadeSide = side('sidebar', 'replace', { state: 'untouched', revision: 0 }, { confirm: true });
  const replaced = writePlan([...seen.slice(0, 4), asMadeSide], [...seen.slice(0, 4), asMadeSide], SIDE_DRAFTS, all);
  assert.equal(replaced.ok, false);
  assert.match(replaced.why, /ほかの画面で共通パーツ「サイドバー」が変更されました/);
  // The same by now: not sent; refused: said.
  const same = writePlan(seen, [part('header', 'same', NONE), ...seen.slice(1, 4), side('sidebar', 'same', NONE)], SIDE_DRAFTS, all);
  assert.equal(same.sources.header, null);
  assert.deepEqual(same.sources.parts, []);
  assert.equal(same.count, 3);
  assert.equal(writePlan(seen, [...seen.slice(0, 4), side('sidebar', 'refused', NONE, { message: 'だめ。' })], SIDE_DRAFTS, all).why, 'だめ。');
  assert.equal(writePlan(seen, [], SIDE_DRAFTS, all).ok, false);
});

test('the top page\'s body: WordPress\'s front page\'s (the import of the posts and pages), never sent from here', () => {
  // The check of the posts and pages says where WordPress's front page goes (WpImport's notes).
  const became = { items: [{ id: 'top', action: 'create', title: 'ようこそ', notes: [{ kind: 'became-top' }] }] };
  const page = { items: [{ id: 'post-1', action: 'create', title: 'x', notes: [] }, { id: 'home', action: 'create', title: 'ホーム', notes: [{ kind: 'front-page' }] }] };
  assert.deepEqual(core.frontPageOf([became]), { kind: 'top', id: 'top', title: 'ようこそ', asMade: false });
  assert.deepEqual(core.frontPageOf([{ items: [] }, page]), { kind: 'page', id: 'home', title: 'ホーム' });
  assert.equal(core.frontPageOf([{ items: [{ id: 'home', action: 'exists', notes: [] }] }]), null);
  assert.match(core.frontPageWords(core.frontPageOf([became])), /^トップページの本文は、記事とページのインポートで WordPress のトップページから作成します。$/);
  // In place of the top page as it was made (WpImport's "replaces", §3.11): said, with where its draft is kept.
  const asMade = { items: [{ ...became.items[0], replaces: 'top-as-made' }] };
  assert.equal(core.frontPageOf([asMade]).asMade, true);
  assert.match(core.frontPageWords(core.frontPageOf([asMade])), /^トップページは作成したときのまま（何も入力されていません）のため、記事とページのインポートで、本文を WordPress のトップページのものに置き換えます。置き換える前の下書きは、エディタの公開履歴に「インポート前の下書き」として残ります。$/);
  assert.match(core.frontPageWords(core.frontPageOf([asMade]), true), /置き換えました（記事とページのインポート）。置き換える前の下書きは、エディタの公開履歴に「インポート前の下書き」として残っています。$/);
  const words = core.frontPageWords(core.frontPageOf([page]));
  assert.match(words, /^このサイトのトップページにはすでに内容があるため、WordPress のトップページの本文は、ページ「ホーム」に作成します。トップページに使うには、エディタでページ「ホーム」の「ソース」を開いて内容をコピーし、トップページの「ソース」に貼り付けてください。$/);
  assert.match(core.frontPageWords(core.frontPageOf([page]), true), /ページ「ホーム」に作成しました。/);
  assert.equal(core.frontPageWords(null), '');
  // Nothing of the top page in what is sent, whatever is chosen.
  const drafts = { ...SIDE_DRAFTS, top: 't' };
  assert.ok(!('top' in sourcesOf(drafts)));
  assert.ok(!('top' in sourcesOf(drafts, new Set(['top', 'header']))));
});

test('the major plugins\' data: Yoast SEO with the posts and pages, Contact Form 7 and ACF in sections of their own', async () => {
  const checked = await sample();
  const lines = pluginLines(checked);
  assert.match(lines[0], /^Yoast SEO のデータ（記事・ページ 5 件）/);
  // As the import does since B11 (wp-import.md §12.9): the title for search results is put in, not only reported.
  assert.match(lines[0], /検索結果用のタイトルを「検索結果のタイトル」に入れ/);
  assert.doesNotMatch(lines[0], /報告だけ/);
  assert.equal(lines.length, 1, 'Contact Form 7 and ACF are said in their own sections (cf7-import-core.mjs, acf-import-core.mjs)');
  // A site that discouraged search engines (blogPublic 0, the review of #253 I1): said once, with the SEO plugins' data.
  const hidden = pluginLines({ ...checked, site: { ...checked.site, blogPublic: 0 } });
  assert.equal(hidden.length, 2);
  assert.equal(hidden[1], 'WordPress の設定で「検索エンジンがサイトをインデックスしないようにする」が選ばれていたため、SEO プラグインのデータの「検索結果に表示しない」は使いません（記事・ページごとに決めた値は使います）。');
  assert.equal(pluginLines({ ...checked, site: { ...checked.site, blogPublic: 1 } }).length, 1);
  assert.equal(pluginLines({ site: { blogPublic: 0 }, plugins: { yoast: null, aioseo: null } }).length, 1, 'without their data, nothing of it');
  assert.deepEqual(pluginLines({ plugins: { yoast: null, cf7: null, acf: null } }), ['主要プラグイン（Yoast SEO・All in One SEO・Contact Form 7・ACF）のデータはありません。']);
  // All in One SEO's: the posts and pages it has, and those whose values were not read.
  const aioseo = pluginLines({ plugins: { aioseo: { posts: [{}, {}], unread: 3 } } });
  assert.match(aioseo[0], /^All in One SEO のデータ（記事・ページ 2 件）/);
  assert.match(aioseo[0], /検索結果用のタイトルを「検索結果のタイトル」に入れ/);
  assert.doesNotMatch(aioseo[0], /報告だけ/);
  assert.match(aioseo[1], /読めなかった記事・ページが 3 件/);
  assert.equal(pluginLines({ plugins: { aioseo: { posts: [], unread: 0 } } }).length, 1);
  assert.deepEqual(pluginLines({ plugins: { yoast: null, cf7: { forms: [] }, acf: null } }), []);
  assert.deepEqual(pluginLines({ plugins: { yoast: null, cf7: null, acf: { groups: [] } } }), []);
  assert.equal(dayWords(new Date(2026, 11, 1)), '2026-12-01');
});

// ------------------------------------------------------------ handed to 「色・スタイル」

test('the theme\'s values handed to the theme screen: only the values and fonts, within the hour, checked again on its draft', async () => {
  const plan = planOf(await sample());
  const now = 1_796_958_000_000;
  const raw = handOver(plan.result.theme, now);
  assert.ok(!raw.includes('shop.example.com') && !raw.includes('"pages"'), 'no page, no address of the old site');
  const handed = handedTheme(raw, now + 60_000);
  assert.equal(handed.values.length, plan.changes.length);
  assert.equal(handedTheme(raw, now + (HAND_MINUTES + 1) * 60_000), null);
  assert.equal(handedTheme('{"at":1,"values":[{"key":"__proto__","to":"x","basis":""}],"fonts":[]}', 1), null);
  assert.equal(handedTheme('not json', now), null);
  assert.equal(handedTheme(JSON.stringify({ at: now, values: [{ key: 'color.primary', to: 'x'.repeat(600), basis: '' }], fonts: [] }), now), null);
  // On the screen's draft as it was read: the same changes.
  const onDefaults = applyHanded(defaults, handed, { schema, defaults });
  assert.deepEqual(onDefaults.changes.map((c) => [c.key, c.to]), plan.changes.map((c) => [c.key, c.to]));
  assert.equal(onDefaults.refusal, null);
  // A draft with one of them already: that one is the same; "from" is the draft's.
  const first = plan.changes[0];
  const [g, n] = first.key.split('.');
  const draft = JSON.parse(JSON.stringify(defaults));
  if (n === undefined) draft[g] = first.to;
  else draft[g] = { ...(draft[g] ?? {}), [n]: first.to };
  const on = applyHanded(draft, handed, { schema, defaults });
  assert.ok(on.same.includes(first.key));
  assert.equal(on.changes.length, plan.changes.length - 1);
  // A value the theme does not take: left out, said.
  const bad = applyHanded(defaults, { values: [{ key: 'color.primary', to: 'not a colour', basis: '' }, { key: 'decor.heading2', to: 'plain', basis: '' }], fonts: [] }, { schema, defaults });
  assert.deepEqual(bad.changes, []);
  assert.equal(bad.report.length, 1);
  assert.deepEqual(bad.same, ['decor.heading2']);
});

// ------------------------------------------------------------ the review of E3a (2026-12-11)

test('M1: the converted preview is a sandboxed frame (allow-same-origin only) under a CSP of its own', () => {
  // As every other preview of the editor (editor.mjs, theme-palette.mjs, design.html, index.html).
  assert.equal(core.PREVIEW_SANDBOX, 'allow-same-origin');
  assert.equal(core.PREVIEW_CSP, "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'");
  const head = `<!doctype html><html lang="ja"><head><meta http-equiv="Content-Security-Policy" content="${core.PREVIEW_CSP}">`;
  const doc = core.previewDocument({ header: 'H', main: null, note: '<b>&"\'', footer: 'F' }, { fragment: (src) => `<p>${src}</p>\n`, stylesheet: '.x { }' });
  assert.ok(doc.startsWith(head), doc.slice(0, 200));
  assert.match(doc, /<header class="wge-site-header">\n<p>H<\/p>\n<\/header>/);
  assert.match(doc, /<p class="wpi-preview-main">&#60;b&#62;&#38;&#34;&#39;<\/p>/);
  assert.match(doc, /<footer class="wge-site-footer">\n<p>F<\/p>\n<\/footer>/);
  assert.ok(core.previewDocument({ header: null, main: 'M', note: '', footer: null }, { fragment: (s) => s, stylesheet: '' }).includes('<main class="wge-page">\nM</main>'));
  assert.ok(core.PREVIEW_FAILED.startsWith(head));
  // The screen makes the frame so, and writes nothing else into it.
  const screen = read('./classic-import.mjs');
  const frames = [...screen.matchAll(/h\('iframe', \{[^}]*\}\)/g)].map((m) => m[0]);
  assert.equal(frames.length, 1);
  assert.match(frames[0], /sandbox: PREVIEW_SANDBOX/);
  assert.match(frames[0], /inert: true/);
  const writes = [...screen.matchAll(/srcdoc = ([^;]+);/g)].map((m) => m[1].trim());
  // (E3b: the layouts' styles too.)
  assert.deepEqual(writes.sort(), ['PREVIEW_FAILED', 'previewDocument(parts, { fragment, stylesheet: renderer.stylesheet({ forms: true, layout: true }) })'].sort());
});

test('L1: a page of thousands of marks is refused before the conversion, which then ends at once', { timeout: 60_000 }, async () => {
  // The review's page (logo-marks): 9,000 pictures in the header, 4,000 boxes of 200 marks each (empty
  // logo ranges). Each picture looked through every range: 187 s in Node, 29 s of a frozen screen.
  const S = { display: 'block', fontSize: '16px', color: 'rgb(0, 0, 0)' };
  const kids = Array.from({ length: 9000 }, (_, i) => ({ key: `0/0/${i}`, tag: 'img', attrs: { src: `https://shop.example.com/i${i}.png`, alt: '' }, rect: { x: (i % 40) * 30, y: 10 + Math.floor(i / 40), w: 28, h: 20 }, s: S }));
  const marks = Array.from({ length: 200 }, (_, j) => ({ at: 0, mark: j % 2 ? '/logo' : 'logo' }));
  const holders = Array.from({ length: 4000 }, (_, i) => ({ key: `0/1/${i + 1}`, tag: 'div', rect: { x: 0, y: 100, w: 1, h: 1 }, s: S, marks }));
  const box = {
    version: 1, viewport: 1280, page: 'front', url: 'https://shop.example.com/', media: [], size: { w: 1280, h: 700 },
    body: { key: '0', tag: 'body', rect: { x: 0, y: 0, w: 1280, h: 700 }, s: S, kids: [
      { key: '0/0', tag: 'header', cls: 'site-header', rect: { x: 0, y: 0, w: 1280, h: 100 }, s: S, kids },
      { key: '0/1', tag: 'main', cls: 'site-main', rect: { x: 0, y: 100, w: 1280, h: 500 }, s: S, kids: [{ key: '0/1/0', tag: 'p', rect: { x: 0, y: 100, w: 1280, h: 30 }, s: S, text: '本文' }, ...holders] },
    ] },
  };
  const files = new Map(sampleFiles().map((f) => [f.name, f.bytes]));
  const bytes = new TextEncoder().encode(JSON.stringify(box));
  files.set('pages/front-1280.json', bytes);
  const manifest = JSON.parse(new TextDecoder().decode(files.get('manifest.json')));
  manifest.files = manifest.files.map((f) => (f.path === 'pages/front-1280.json' ? { ...f, size: bytes.length, sha256: sha256(bytes) } : f));
  files.set('manifest.json', new TextEncoder().encode(JSON.stringify(manifest)));
  const checked = checkExport(files);
  assert.equal(checked.ok, true);
  assert.deepEqual(checked.refused.map((r) => r.name), ['pages/front-1280.json']);
  assert.match(checked.refused[0].why, /印の数/);
  // And the conversion's own check (it reads pages that did not come through checkExport too).
  const t = Date.now();
  const result = inferClassicTheme({ ...checked, pages: { ...checked.pages, 'front-1280': box } }, { schema, defaults, fonts: null, date: DATE });
  assert.ok(result.report.some((l) => l.code === 'page-refused' && l.page === 'front-1280'));
  assert.ok(Date.now() - t < 10_000, `${Date.now() - t} ms`);
});

test('L2: what is kept after the check is the WXR files only; at most 20 of them are checked before the import', async () => {
  const { got } = await open(zip(sampleFiles()));
  assert.deepEqual([...got.files.keys()], got.wxr);
  assert.equal(core.CHECK_FILES, 20);
  const items = Array.from({ length: 23 }, (_, i) => ({ name: `content/wxr-${String(i + 1).padStart(3, '0')}.xml`, bytes: new Uint8Array(1) }));
  assert.deepEqual(core.checkedItems({ items }), { check: items.slice(0, 20), rest: 3 });
  assert.deepEqual(core.checkedItems({ items: items.slice(0, 2) }), { check: items.slice(0, 2), rest: 0 });
  assert.match(core.restWords(3), /21 個目からの 3 個は、事前チェックを省きました/);
});

test('I1: only the keys of the theme the conversion sets are taken from the hand-over', () => {
  const now = 1_796_958_000_000;
  const raw = (key, to = 'x') => JSON.stringify({ at: now, values: [{ key, to, basis: '' }], fonts: [] });
  for (const key of ['font.stylesheet', 'font.body', 'font.heading', 'logo.width', 'constructor.prototype', 'color.__proto__', 'space.md', 'decor.cards']) assert.equal(handedTheme(raw(key), now), null, key);
  for (const key of ['color.primary', 'color.on-inverse', 'fontSize.lg', 'width.narrow', 'radius', 'breakpoint', 'decor.header', 'decor.heading2', 'decor.heading3', 'font.lineHeight']) assert.notEqual(handedTheme(raw(key), now), null, key);
});

test('I2: the server takes for these drafts only the parts the conversion makes (a layout\'s own parts in layouts only)', () => {
  // The lists the server holds (WpThemeParts::SOURCE_COMPONENTS for the header, the footer and the
  // sidebars; with LAYOUT_COMPONENTS for the layouts), and every part the conversion made of every
  // sample: each of the latter is in the former. (The conversion makes parts from its roles too, not
  // only by name in its code: the samples, not a search of the code, bind the lists.)
  const php = read('../server/WpThemeParts.php');
  const list = (name) => {
    const m = new RegExp(`const ${name} = \\[([^\\]]*)\\]`).exec(php);
    assert.ok(m, `WpThemeParts::${name}`);
    return new Set([...m[1].matchAll(/'([A-Za-z]+)'/g)].map((x) => x[1]));
  };
  const allowed = list('SOURCE_COMPONENTS');
  const inLayouts = new Set([...allowed, ...list('LAYOUT_COMPONENTS')]);
  for (const risky of ['Html', 'Embed', 'Form', 'Field', 'Submit', 'Collection', 'Part', 'Content', 'PostTitle', 'Aside']) assert.ok(!allowed.has(risky), risky);
  for (const risky of ['Html', 'Embed', 'Form', 'Field', 'Submit', 'Collection']) assert.ok(!inLayouts.has(risky), risky);
  const used = new Set();
  const usedInLayouts = new Set();
  // And what the server holds of their attributes (the review of E3b, information): no slot, every
  // picture the placeholder (WpContent::PLACEHOLDER), no name read aloud that turns or hides words.
  const odd = [];
  const walkTypes = (n, into = used) => {
    if (n.type !== 'text' && n.type !== 'comment' && n.type !== 'document') into.add(n.type);
    const p = n.props ?? {};
    if ('slot' in p || (n.type === 'Image' && p.src !== 'sample/photo.svg') || (typeof p['aria-label'] === 'string' && /[\p{Cf}\u{0080}-\u{009F}\u{2028}\u{2029}]/u.test(p['aria-label']))) odd.push(`${n.type} ${JSON.stringify(p)}`);
    for (const k of n.children ?? []) walkTypes(k, into);
  };
  assert.match(php, /WpContent::PLACEHOLDER/);
  const { cases } = JSON.parse(read('../source/fixtures/classic-theme/cases.json'));
  for (const c of cases) {
    const at = (f) => JSON.parse(read(`../source/fixtures/${c.dir}/${f}`));
    const data = { manifest: c.files.manifest ? at(c.files.manifest) : null, site: c.files.site ? at(c.files.site) : null, menus: c.files.menus ? at(c.files.menus) : null, widgets: c.files.widgets ? at(c.files.widgets) : null, pages: {} };
    for (const [name, f] of Object.entries(c.files.pages)) data.pages[name] = at(f);
    const r = inferClassicTheme(data, { schema, defaults, fonts, date: DATE });
    for (const src of [r.header?.source, r.footer?.source, r.top?.source, ...(r.sidebars ?? []).map((s) => s.source)]) if (src) walkTypes(fmt.parse(src));
    for (const l of Object.values(r.layouts ?? {})) if (l) walkTypes(fmt.parse(l.source), usedInLayouts);
  }
  assert.ok(used.size >= 8, [...used].join(' '));
  assert.deepEqual([...used].filter((t) => !allowed.has(t)), []);
  // The samples' layouts use the layouts' own parts (each in the list, none unused by them all but
  // those the conversion places by role only on pages the samples do not have).
  assert.ok(['Content', 'Aside', 'Part', 'PostList'].every((t) => usedInLayouts.has(t)), [...usedInLayouts].join(' '));
  assert.deepEqual([...usedInLayouts].filter((t) => !inLayouts.has(t)), []);
  assert.deepEqual(odd, []);
});
