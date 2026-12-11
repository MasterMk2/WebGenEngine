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
import { applyHanded, handedTheme, handOver, HAND_MINUTES } from './classic-handoff-core.mjs';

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
    for (const f of files) assert.deepEqual(got.files.get(f.name), f.bytes, f.name);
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

test('checkExport → inferClassicTheme → the drafts: each parses as itself, the trial\'s comment at its head', async () => {
  const checked = await sample();
  const plan = planOf(checked);
  for (const area of ['header', 'footer', 'top']) {
    const src = plan.drafts[area];
    assert.equal(typeof src, 'string', area);
    assert.ok(src.startsWith(HEAD), `${area}: ${src.slice(0, 80)}`);
    assert.equal(fmt.serializeCanonical(fmt.parse(src)), src, area);
  }
  assert.ok(plan.changes.length > 0);
  assert.deepEqual(sourcesOf(plan.drafts, new Set(['header', 'top'])), { header: plan.drafts.header, footer: null, top: plan.drafts.top });
  assert.deepEqual(sourcesOf(plan.drafts), plan.drafts);
});

test('the report by area: in order, with how many places, a line to choose said only (left as it is, the editor)', async () => {
  const groups = reportGroups([
    { code: 'round-space', area: 'header', kind: 'round', title: 'a', why: 'b', next: '', count: 3, page: 'front-1280', rect: { x: 0, y: 0, w: 1, h: 1 } },
    { code: 'choose-align', area: 'footer', kind: 'choose', title: 'c', why: '左揃えにしました', next: '左揃え・中央揃え・右揃えから選択してください。', count: 1 },
    { code: 'sidebar', area: 'sidebar', kind: 'skip', title: 'd', why: 'e', next: 'f', count: 1 },
    { code: 'x', area: 'page', kind: 'guess', title: 'g', why: 'h', next: '', count: 1 },
    { code: 'y', area: 'unknown-area', kind: 'skip', title: 'i', why: 'j', next: '', count: 1 },
  ]);
  assert.deepEqual(groups.map((g) => [g.area, g.later]), [['page', false], ['header', false], ['footer', false], ['sidebar', true], ['unknown-area', false]]);
  assert.equal(groups[1].lines[0].many, '（3 か所）');
  assert.equal(groups[1].lines[0].tag, '近い値');
  assert.equal(groups[2].lines[0].tag, '要確認');
  assert.match(groups[2].lines[0].next, /インポートしたあと、必要ならエディタで揃え/);
  const plan = planOf(await sample());
  assert.ok(plan.groups.length > 0);
  assert.ok(plan.groups.every((g) => g.lines.every((l) => typeof l.title === 'string' && typeof l.tag === 'string')));
});

test('the pictures of the drafts, each once with its old address; the pages measured and why not', async () => {
  const rows = pictureRows([
    { url: 'https://shop.example.com/logo.png', alt: 'ロゴ', area: 'header', key: '0/1', logo: true },
    { url: 'https://shop.example.com/a.jpg', alt: 'a', area: 'top', key: '0/2' },
    { url: 'https://shop.example.com/a.jpg', alt: 'a', area: 'layout-front', key: '0/2' },
    { url: 'https://shop.example.com/b.jpg', alt: 'b', area: 'sidebar', key: '0/3' },
    { url: 'https://shop.example.com/a.jpg', alt: 'a', area: 'top', key: '0/2' },
  ]);
  assert.deepEqual(rows, [{ url: 'https://shop.example.com/logo.png', alt: 'ロゴ', logo: true, where: 'ヘッダー' }, { url: 'https://shop.example.com/a.jpg', alt: 'a', logo: false, where: 'トップページの本文' }]);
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
  assert.match(tooLargeWords(small, 1000, (n) => `${n} バイト`), /content\/wxr-001\.xml.*--import-wxr --links --yoast/);
  assert.equal(tooLargeWords(sends, 1, String), null);
  const body = wxrBody('wge-export-shop.zip', sends.items[0], 'QUJD', sends.extras, true);
  assert.deepEqual(Object.keys(body), ['name', 'data', 'dryRun', 'links', 'yoast']);
  assert.equal(body.name, 'wge-export-shop.zip / content/wxr-001.xml');
  // Without plugins/yoast.json, null (the import reads none).
  assert.equal(wxrSends({ ...checked, plugins: { yoast: null } }, 1e9).extras.yoast, null);
});

test('the imports taken together, and whether they make the top page', () => {
  const t = contentTotals([
    { counts: { create: 3, createPosts: 2, createPages: 1, exists: 1, skip: 0, images: 2, notes: 4 }, items: [{ id: 'top', action: 'create' }] },
    { counts: { create: 2, createPosts: 2, createPages: 0, exists: 0, skip: 1, images: 0, notes: 0 }, items: [] },
  ]);
  assert.deepEqual(t, { create: 5, posts: 4, pages: 1, exists: 1, skip: 1, images: 2, notes: 4, top: true });
  assert.equal(contentTotals([{ counts: {}, items: [{ id: 'top', action: 'exists' }] }]).top, false);
});

test('the preview of each kind: the header and footer, the top page\'s body, a note for the layouts to come', async () => {
  const plan = planOf(await sample());
  assert.equal(previewParts(plan, 'front').main, plan.drafts.top);
  const single = previewParts(plan, 'single');
  assert.equal(single.main, null);
  assert.match(single.note, /記事のレイアウトは次の版で反映します/);
  assert.match(previewParts(plan, 'page').note, /ページのレイアウト/);
  assert.match(previewParts({ drafts: { ...plan.drafts, top: null } }, 'front').note, /作成していません/);
});

const part = (area, action, now, more = {}) => ({ id: { header: 'part-header', footer: 'part-footer', top: 'top' }[area], area, action, now, ...more });

test('the drafts to choose: made, replaced without asking, replaced only when chosen, the same, refused, not made', () => {
  const drafts = { header: 'h', footer: 'f', top: null };
  const choices = draftChoices([
    part('header', 'create', { state: 'none', revision: null }),
    part('footer', 'replace', { state: 'draft', revision: 3 }, { confirm: true }),
    part('top', 'none', { state: 'untouched', revision: 0 }),
  ], drafts);
  assert.deepEqual(choices.map((c) => [c.area, c.can, c.checked, c.confirm]), [['header', true, true, false], ['footer', true, false, true], ['top', false, false, false]]);
  assert.match(choices[1].reason, /インポート前の下書き/);
  assert.match(choices[2].reason, /作成していません/);
  assert.equal(choices[1].line, '今のフッター：下書きがあります（公開していません）。');
  const more = draftChoices([part('header', 'same', { state: 'draft', revision: 1 }), part('footer', 'refused', { state: 'none', revision: null }, { message: '断りの文。' }), part('top', 'replace', { state: 'untouched', revision: 0 }, { confirm: false })], { header: 'h', footer: 'f', top: 't' });
  assert.deepEqual(more.map((c) => [c.can, c.checked]), [[false, false], [false, false], [true, true]]);
  assert.equal(more[1].reason, '断りの文。');
  assert.equal(nowWords('top', { state: 'published' }), '今のトップページ：公開中です。');
});

test('what is written: as the check saw it, stopped when someone changed a part since, but the top page this import made', () => {
  const drafts = { header: 'h', footer: 'f', top: 't' };
  const seen = [part('header', 'create', { state: 'none', revision: null }), part('footer', 'replace', { state: 'draft', revision: 2 }, { confirm: true }), part('top', 'create', { state: 'none', revision: null })];
  const all = new Set(['header', 'footer', 'top']);
  const ok = writePlan(seen, seen, drafts, all);
  assert.deepEqual(ok, { ok: true, sources: drafts, expected: { 'part-header': null, 'part-footer': 2, top: null }, confirm: ['part-footer'], count: 3 });
  const some = writePlan(seen, seen, drafts, new Set(['header']));
  assert.deepEqual(some.sources, { header: 'h', footer: null, top: null });
  assert.deepEqual(some.expected, { 'part-header': null });
  // The footer saved by another screen since the check: nothing written.
  const moved = writePlan(seen, [seen[0], part('footer', 'replace', { state: 'draft', revision: 3 }, { confirm: true }), seen[2]], drafts, all);
  assert.equal(moved.ok, false);
  assert.match(moved.why, /ほかの画面でフッターが変更されました/);
  // The top page made by this import's posts and pages (WordPress's front page): replaced, as chosen.
  const fresh = [seen[0], seen[1], part('top', 'replace', { state: 'draft', revision: 0 }, { confirm: true })];
  assert.equal(writePlan(seen, fresh, drafts, all).ok, false);
  const made = writePlan(seen, fresh, drafts, all, true);
  assert.equal(made.ok, true);
  assert.deepEqual(made.expected, { 'part-header': null, 'part-footer': 2, top: 0 });
  assert.deepEqual(made.confirm, ['part-footer', 'top']);
  // The same by now: not sent; refused: said.
  const same = writePlan(seen, [part('header', 'same', { state: 'none', revision: null }), seen[1], seen[2]], drafts, all);
  assert.equal(same.sources.header, null);
  assert.equal(same.count, 2);
  assert.equal(writePlan(seen, [seen[0], seen[1], part('top', 'refused', { state: 'none', revision: null }, { message: 'だめ。' })], drafts, all).why, 'だめ。');
  assert.equal(writePlan(seen, [], drafts, all).ok, false);
});

test('the major plugins\' data: Yoast SEO with the posts and pages, Contact Form 7 and ACF later', async () => {
  const checked = await sample();
  const lines = pluginLines(checked);
  assert.match(lines[0], /^Yoast SEO のデータ（記事・ページ 5 件）/);
  assert.equal(lines[1], 'Contact Form 7 のフォーム（1 個）と ACF のフィールドグループ（1 個）は、次の版で対応します。');
  assert.deepEqual(pluginLines({ plugins: { yoast: null, cf7: null, acf: null } }), ['主要プラグイン（Yoast SEO・Contact Form 7・ACF）のデータはありません。']);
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
