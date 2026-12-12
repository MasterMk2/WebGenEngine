// Tests of the migration plugin's export as WGE checks it (docs/design/classic-theme-import.md §1.4.2,
// §2.3, §2.7): the SHA-256, the names, the zip's sizes, the manifest and how the files agree with it,
// and each JSON file's shape. The sample is the synthetic export in packages/source/fixtures/wp-export/
// (its pages and its manifest's list are written by tools/wp-export-fixture.mjs); the broken samples
// are made here from it.

import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash, randomBytes } from 'node:crypto';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
  checkEntries, checkExport, fileKind, FORMAT, LIMITS, markOk, MARKS, pageProblem, readFile, readManifest, sha256, STYLE_DEFAULTS, STYLE_KEYS, styleOf,
} from './wp-export-core.mjs';

const dir = fileURLToPath(new URL('../source/fixtures/wp-export/', import.meta.url));
const enc = new TextEncoder();
const dec = new TextDecoder();
const hex = (bytes) => createHash('sha256').update(bytes).digest('hex');

function sample() {
  const files = new Map();
  const walk = (d) => {
    for (const n of readdirSync(d)) {
      const p = join(d, n);
      if (statSync(p).isDirectory()) walk(p);
      else files.set(relative(dir, p).split(sep).join('/'), new Uint8Array(readFileSync(p)));
    }
  };
  walk(dir);
  return files;
}
const json = (files, name) => JSON.parse(dec.decode(files.get(name)));
const bytesOf = (value) => enc.encode(typeof value === 'string' ? value : JSON.stringify(value));

// The sample with one file changed (or removed: bytes null), and the manifest changed to agree, so
// that what is tested is the file itself and not its hash.
function withFile(name, bytes, { list = true } = {}) {
  const files = sample();
  const manifest = json(files, 'manifest.json');
  manifest.files = manifest.files.filter((f) => f.path !== name);
  if (bytes === null) files.delete(name);
  else {
    files.set(name, bytes);
    if (list) manifest.files.push({ path: name, size: bytes.length, sha256: hex(bytes) });
  }
  files.set('manifest.json', bytesOf(manifest));
  return files;
}
const withJson = (name, change) => {
  const value = json(sample(), name);
  return withFile(name, bytesOf(change(value) ?? value));
};
const withManifest = (change) => {
  const files = sample();
  const manifest = json(files, 'manifest.json');
  files.set('manifest.json', bytesOf(change(manifest) ?? manifest));
  return files;
};
const refusedOf = (result, name) => result.refused.find((r) => r.name === name);

// ------------------------------------------------------------ SHA-256

test('sha256: the same as node:crypto, around the block edges and beyond', () => {
  for (const n of [0, 1, 3, 55, 56, 57, 63, 64, 65, 119, 120, 127, 128, 129, 1000, 4096]) {
    const bytes = new Uint8Array(randomBytes(n));
    assert.equal(sha256(bytes), hex(bytes), `length ${n}`);
  }
  assert.equal(sha256(enc.encode('abc')), 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
  const big = new Uint8Array(randomBytes(300000));
  assert.equal(sha256(big), hex(big));
});

// ------------------------------------------------------------ the sample

test('sample: the export is read whole, every file as it is', () => {
  const r = checkExport(sample());
  assert.equal(r.ok, true, r.why);
  assert.deepEqual(r.refused, []);
  assert.deepEqual(r.wxr, ['content/wxr-001.xml', 'content/wxr-002.xml']);
  assert.deepEqual(Object.keys(r.pages).sort(), ['front-1280', 'front-375', 'list-1280', 'page-1280', 'single-1280', 'single-375']);
  assert.equal(r.manifest.format, FORMAT);
  assert.equal(r.site.name, '合成の商店');
  assert.equal(r.menus.menus[0].items.length, 5);
  assert.equal(r.widgets.areas[0].widgets[1].mark, 'widget recent-posts-2');
  assert.equal(r.links.items.find((i) => i.id === 20).file, 2);
  assert.equal(r.plugins.cf7.forms[0].title, 'お問い合わせ');
  assert.equal(r.plugins.acf.groups[0].fields[2].sub_fields.length, 2);
  assert.equal(r.plugins.yoast.posts.length, 5);
  // The manifest's hashes are node:crypto's (the fixture's tool) and agree with this one.
  for (const f of r.manifest.files) assert.equal(f.sha256, sha256(sample().get(f.path)));
});

test('sample: the pages carry the marks the plugin writes, in the order of the page', () => {
  const r = checkExport(sample());
  const marks = [];
  const walk = (n) => {
    for (const m of n.marks ?? []) marks.push(m.mark);
    for (const k of n.kids ?? []) walk(k);
  };
  walk(r.pages['front-1280'].body);
  assert.deepEqual(marks, ['logo', '/logo', 'menu primary', '/menu', 'content', '/content', 'sidebar sidebar-1', 'widget text-2', '/widget', 'widget recent-posts-2', '/widget', '/sidebar', 'menu footer', '/menu']);
  // At 375px the menu is folded: its container is hidden, its marks stay around nothing.
  const nav = r.pages['front-375'].body.kids[1].kids[0].kids[1];
  assert.equal(nav.id, 'site-navigation');
  assert.deepEqual(nav.marks, [{ at: 1, mark: 'menu primary' }, { at: 1, mark: '/menu' }]);
  assert.deepEqual(nav.kids.map((k) => k.cls), ['menu-toggle']);
  // The same element has the same key at both widths: the header's toggle and menu.
  const byKey = (box) => {
    const m = new Map();
    const w = (n) => {
      m.set(n.key, n);
      (n.kids ?? []).forEach(w);
    };
    w(box.body);
    return m;
  };
  const wide = byKey(r.pages['front-1280']);
  const small = byKey(r.pages['front-375']);
  assert.equal(wide.get('0/1/0/1').id, 'site-navigation');
  assert.equal(small.get('0/1/0/1/0').cls, 'menu-toggle');
  assert.equal(wide.has('0/1/0/1/0'), false);
  assert.equal(wide.get('0/1/0/1/1').cls, 'menu-main-container');
});

// ------------------------------------------------------------ names

test('names: a closed list', () => {
  assert.deepEqual(fileKind('manifest.json'), { kind: 'manifest' });
  assert.deepEqual(fileKind('content/wxr-001.xml'), { kind: 'wxr', number: 1 });
  assert.deepEqual(fileKind('content/wxr-999.xml'), { kind: 'wxr', number: 999 });
  assert.deepEqual(fileKind('pages/list-375.json'), { kind: 'page', page: 'list', width: 375 });
  assert.deepEqual(fileKind('plugins/acf.json'), { kind: 'acf' });
  for (const name of ['content/wxr-000.xml', 'content/wxr-1.xml', 'content/wxr-0001.xml', 'content/../manifest.json', '../manifest.json', '/manifest.json',
    'pages\\front-1280.json', 'pages/front-1024.json', 'pages/archive-1280.json', 'plugins/elementor.json', 'Manifest.json', 'site/site.json/', 'site/site.json ', 'manifest.json\0', '', null]) {
    assert.equal(fileKind(name), null, String(name));
  }
});

test('entries: names, folders, duplicates, methods', () => {
  const ok = (entries) => checkEntries(entries);
  assert.deepEqual(ok([{ name: 'content/', size: 0 }, { name: 'manifest.json', size: 10 }]), { ok: true, files: ['manifest.json'] });
  assert.equal(ok([{ name: 'content/../manifest.json', size: 1 }]).code, 'name');
  assert.equal(ok([{ name: '../evil.json', size: 1 }]).code, 'name');
  assert.equal(ok([{ name: '/manifest.json', size: 1 }]).code, 'name');
  assert.equal(ok([{ name: 'notes.txt', size: 1 }]).code, 'name');
  assert.equal(ok([{ name: 'manifest.json', size: 1 }, { name: 'manifest.json', size: 1 }]).code, 'duplicate');
  assert.equal(ok([{ name: 'manifest.json', size: 1, method: 12 }]).code, 'method');
  assert.equal(ok([{ name: 'manifest.json', size: 1, encrypted: true }]).code, 'encrypted');
  assert.equal(ok([{ name: 'manifest.json', size: -1 }]).code, 'not-zip');
  assert.equal(ok('x').code, 'not-zip');
});

test('entries: sizes of a file, of all, of the zip, and the ratio of a zip bomb', () => {
  assert.equal(checkEntries([{ name: 'site/site.json', size: LIMITS.bytes.site + 1 }]).code, 'too-large');
  assert.equal(checkEntries([{ name: 'pages/front-1280.json', size: LIMITS.bytes.page }]).ok, true);
  assert.equal(checkEntries([{ name: 'pages/front-1280.json', size: LIMITS.bytes.page + 1 }]).code, 'too-large');
  // (2 GB in all is reached no more: the WXR files are bounded first, below.)
  const many = Array.from({ length: 40 }, (_, i) => ({ name: `content/wxr-${String(i + 1).padStart(3, '0')}.xml`, size: LIMITS.bytes.wxr }));
  assert.equal(checkEntries(many).code, 'wxr-total');
  assert.equal(checkEntries(Array.from({ length: LIMITS.entries + 1 }, () => ({ name: 'content/', size: 0 }))).code, 'too-many-files');
  assert.equal(checkEntries([], LIMITS.zipBytes + 1).code, 'zip-too-large');
  // 32 MB out of 100 KB is a bomb; 2 MB out of 100 KB is JSON that compresses well.
  assert.equal(checkEntries([{ name: 'pages/front-1280.json', size: 32 * 1024 * 1024, compressedSize: 100 * 1024 }]).code, 'ratio');
  assert.equal(checkEntries([{ name: 'pages/front-1280.json', size: 2 * 1024 * 1024, compressedSize: 100 * 1024 }]).ok, true);
  // A small file may compress as well as it does.
  assert.equal(checkEntries([{ name: 'site/site.json', size: 100000, compressedSize: 10 }]).ok, true);
});

test('entries: what a small zip may make the screen hold and send (the review of E3a, L2)', () => {
  const wxr = (n, size, packed) => Array.from({ length: n }, (_, i) => ({ name: `content/wxr-${String(i + 1).padStart(3, '0')}.xml`, size, ...(packed === undefined ? {} : { compressedSize: packed }) }));
  const MiB = 1024 * 1024;
  assert.deepEqual([LIMITS.wxrCount, LIMITS.wxrTotalBytes, LIMITS.ratioTotal, LIMITS.ratioTotalFrom], [100, 512 * MiB, 50, 16 * MiB]);
  // The review's zips: 999 WXR files of 1 MiB in 3.9 MB (each at most 1 MiB, so no ratio of its own),
  // and 31 of 64 MiB in 12.8 MB (each under 200 times).
  assert.equal(checkEntries(wxr(999, MiB, 4000), 3_900_000).code, 'wxr-many');
  assert.equal(checkEntries(wxr(31, 64 * MiB, 400_000), 12_800_000).code, 'wxr-total');
  // WXR files the plugin writes (300 items, about 3 MB each): a site of 5,000 posts is some 17.
  assert.equal(checkEntries(wxr(LIMITS.wxrCount, 3 * MiB, MiB), 100 * MiB).ok, true);
  assert.equal(checkEntries(wxr(LIMITS.wxrCount + 1, 3 * MiB, MiB), 101 * MiB).code, 'wxr-many');
  assert.equal(checkEntries(wxr(8, 64 * MiB, 8 * MiB), 64 * MiB).ok, true);
  assert.equal(checkEntries(wxr(9, 64 * MiB, 8 * MiB), 72 * MiB).code, 'wxr-total');
  // All that comes out of the zip, against the zip's own size (past 16 MB): 50 times at most.
  assert.equal(checkEntries(wxr(5, 10 * MiB, 200 * 1024), Math.round(0.9 * MiB)).code, 'ratio-total');
  assert.equal(checkEntries(wxr(5, 10 * MiB, 200 * 1024), Math.round(1.1 * MiB)).ok, true);
  assert.equal(checkEntries(wxr(1, 15 * MiB, 100 * 1024), 100 * 1024).ok, true);
  // Without the zip's size (files handed over as they are), only the other limits.
  assert.equal(checkEntries(wxr(5, 10 * MiB)).ok, true);
  for (const r of [checkEntries(wxr(101, 1)), checkEntries(wxr(9, 64 * MiB)), checkEntries(wxr(5, 10 * MiB, 1), MiB)]) assert.ok(r.why.endsWith('。'), r.why);
});

// ------------------------------------------------------------ the manifest

test('manifest: a format this does not know, and a manifest that is not one', () => {
  assert.equal(checkExport(withManifest((m) => { m.format = 2; })).code, 'format-new');
  assert.match(checkExport(withManifest((m) => { m.format = 2; })).why, /WebGenEngine を更新/);
  assert.equal(checkExport(withManifest((m) => { m.format = 0; })).code, 'format');
  assert.equal(checkExport(withManifest((m) => { m.format = '1'; })).code, 'manifest');
  assert.equal(checkExport(withManifest((m) => { m.extra = 1; })).code, 'manifest');
  assert.equal(checkExport(withManifest((m) => { m.site.url = 'javascript:alert(1)'; })).code, 'manifest');
  assert.equal(checkExport(withManifest((m) => { m.files[0].sha256 = 'X'.repeat(64); })).code, 'manifest');
  assert.equal(checkExport(withManifest((m) => { m.files.push({ ...m.files[0] }); })).code, 'manifest');
  assert.equal(checkExport(withManifest((m) => { m.files.push({ path: 'manifest.json', size: 1, sha256: '0'.repeat(64) }); })).code, 'manifest');
  assert.equal(checkExport(withManifest((m) => { m.measured[0].reason = 'timeout'; })).code, 'manifest');
  assert.equal(checkExport(withManifest((m) => { m.measured[5].reason = 'later'; })).code, 'manifest');
  assert.equal(checkExport(withManifest((m) => { m.measured.push({ page: 'front', width: 1280, ok: true }); })).code, 'manifest');
  assert.equal(checkExport(withManifest((m) => { m.warnings[0].code = 'Not A Code'; })).code, 'manifest');
  const files = sample();
  files.set('manifest.json', enc.encode('{"format": 1, "__proto__": {"x": 1}}'));
  assert.equal(checkExport(files).code, 'manifest');
  files.set('manifest.json', enc.encode('{ not json'));
  assert.equal(checkExport(files).code, 'manifest');
  files.set('manifest.json', new Uint8Array([0x7b, 0xff, 0x7d]));
  assert.equal(checkExport(files).code, 'manifest');
  files.set('manifest.json', new Uint8Array(LIMITS.bytes.manifest + 1));
  assert.equal(readManifest(files.get('manifest.json')).code, 'manifest');
  files.delete('manifest.json');
  assert.equal(checkExport(files).code, 'no-manifest');
  assert.equal({}.x, undefined);
});

test('manifest: every file as listed, and nothing else', () => {
  // A byte changed, its size the same: the SHA-256 differs.
  const files = sample();
  const site = files.get('site/site.json').slice();
  site[20] = site[20] === 0x61 ? 0x62 : 0x61;
  files.set('site/site.json', site);
  assert.equal(checkExport(files).code, 'sha256');
  const longer = sample();
  longer.set('site/menus.json', bytesOf(`${dec.decode(longer.get('site/menus.json'))} `));
  assert.equal(checkExport(longer).code, 'size');
  // A file of a right name that the manifest does not list.
  assert.equal(checkExport(withFile('plugins/yoast.json', sample().get('plugins/yoast.json'), { list: false })).code, 'unlisted');
  // A file the manifest lists and the zip does not have.
  const gone = sample();
  gone.delete('plugins/acf.json');
  assert.equal(checkExport(gone).code, 'missing');
  // A name not of the export, even listed.
  const odd = sample();
  odd.set('notes.txt', enc.encode('x'));
  assert.equal(checkExport(odd).code, 'name');
  const up = sample();
  up.set('content/../site/site.json', enc.encode('{}'));
  assert.equal(checkExport(up).code, 'name');
});

test('manifest: the files that are always there', () => {
  assert.equal(checkExport(withFile('content/links.json', null)).code, 'required');
  assert.equal(checkExport(withFile('site/widgets.json', null)).code, 'required');
  const none = withFile('content/wxr-001.xml', null);
  const m = json(none, 'manifest.json');
  m.files = m.files.filter((f) => f.path !== 'content/wxr-002.xml');
  none.delete('content/wxr-002.xml');
  none.set('manifest.json', bytesOf(m));
  assert.equal(checkExport(none).code, 'required');
  // A gap in the numbers: 001 and 003.
  const files = withFile('content/wxr-002.xml', null);
  const bytes = sample().get('content/wxr-002.xml');
  const m2 = json(files, 'manifest.json');
  m2.files.push({ path: 'content/wxr-003.xml', size: bytes.length, sha256: hex(bytes) });
  files.set('content/wxr-003.xml', bytes);
  files.set('manifest.json', bytesOf(m2));
  assert.equal(checkExport(files).code, 'required');
  // The plugins' files and the pages are not always there.
  const r = checkExport(withFile('plugins/yoast.json', null));
  assert.equal(r.ok, true);
  assert.equal(r.plugins.yoast, null);
});

test('manifest: a page is there when, and only when, it says it was measured', () => {
  assert.equal(checkExport(withManifest((m) => { m.measured[0] = { page: 'front', width: 1280, ok: false, reason: 'timeout' }; })).code, 'measured');
  assert.equal(checkExport(withManifest((m) => { m.measured[5] = { page: 'page', width: 375, ok: true }; })).code, 'measured');
  assert.equal(checkExport(withManifest((m) => { m.measured = m.measured.filter((p) => !(p.page === 'list' && p.width === 1280)); })).code, 'measured');
});

// ------------------------------------------------------------ the JSON files

test('json files: one that is wrong is refused alone, with why', () => {
  const r = checkExport(withFile('site/menus.json', bytesOf('{ not json')));
  assert.equal(r.ok, true);
  assert.equal(r.menus, null);
  assert.match(refusedOf(r, 'site/menus.json').why, /JSON の形式ではありません/);
  assert.equal(r.site.name, '合成の商店');
  const latin1 = checkExport(withFile('site/site.json', new Uint8Array([0x7b, 0x22, 0xe9, 0x22, 0x3a, 0x31, 0x7d])));
  assert.equal(refusedOf(latin1, 'site/site.json').code, 'encoding');
  // A byte order mark is read past.
  const bom = new Uint8Array([0xef, 0xbb, 0xbf, ...sample().get('site/widgets.json')]);
  assert.equal(checkExport(withFile('site/widgets.json', bom)).widgets.areas.length, 2);
});

test('json files: depth, number of values, length, and keys that reach a prototype', () => {
  const deep = (n) => {
    let v = 1;
    for (let i = 0; i < n; i++) v = { a: v };
    return v;
  };
  assert.equal(refusedOf(checkExport(withJson('site/site.json', (s) => { s.mods.deep = deep(LIMITS.shape.site.depth); })), 'site/site.json').code, 'too-deep');
  assert.equal(checkExport(withJson('site/site.json', (s) => { s.mods.deep = deep(LIMITS.shape.site.depth - 4); })).refused.length, 0);
  assert.equal(refusedOf(checkExport(withJson('plugins/yoast.json', (y) => { y.titles.list = Array.from({ length: LIMITS.shape.yoast.array + 1 }, () => 0); })), 'plugins/yoast.json').code, 'too-many');
  assert.equal(refusedOf(checkExport(withJson('plugins/acf.json', (a) => { a.groups[0].description = 'x'.repeat(LIMITS.shape.acf.string + 1); })), 'plugins/acf.json').code, 'too-long');
  for (const name of ['site/site.json', 'site/menus.json', 'site/widgets.json', 'content/links.json', 'plugins/cf7.json']) {
    const text = dec.decode(sample().get(name)).replace('"version": 1', '"__proto__": {"polluted": true}, "version": 1');
    const r = checkExport(withFile(name, bytesOf(text)));
    assert.equal(refusedOf(r, name).code, 'forbidden-key', name);
  }
  const box = dec.decode(sample().get('pages/front-1280.json')).replace('"key":"0/1"', '"constructor":1,"key":"0/1"');
  assert.equal(refusedOf(checkExport(withFile('pages/front-1280.json', bytesOf(box))), 'pages/front-1280.json').code, 'page');
  assert.equal({}.polluted, undefined);
  assert.equal(readFile('content/wxr-001.xml', new Uint8Array(1)).code, 'name');
});

test('json files: what readers rely on', () => {
  const refused = (name, change) => refusedOf(checkExport(withJson(name, change)), name);
  assert.match(refused('content/links.json', (l) => { l.items[0].file = 3; }).why, /items\[0\]\.file/);
  assert.match(refused('content/links.json', (l) => { l.items[1].id = l.items[0].id; }).why, /items\[1\]\.id/);
  assert.ok(refused('content/links.json', (l) => { l.version = 2; }));
  assert.ok(refused('site/site.json', (s) => { s.home = 'ftp://shop.example.com'; }));
  assert.ok(refused('site/site.json', (s) => { s.pages.archive = s.pages.list; }));
  assert.ok(refused('site/menus.json', (m) => { m.menus[0].items[0].parent = 42; m.menus[0].items[2].parent = 40; m.menus[0].items[1].parent = 42; }));
  assert.ok(refused('site/menus.json', (m) => { m.menus[0].items[1].parent = 99; }));
  assert.ok(refused('site/menus.json', (m) => { m.locations[0].menu = 99; }));
  assert.ok(refused('site/widgets.json', (w) => { w.areas[0].widgets[0].mark = 'widget text-9'; }));
  assert.ok(refused('site/widgets.json', (w) => { w.areas[1].widgets[0].id = 'text-2'; }));
  assert.ok(refused('plugins/cf7.json', (c) => { c.forms[0].properties.messages.mail_sent_ok = 1; }));
  assert.ok(refused('plugins/acf.json', (a) => { a.groups[0].fields[2].sub_fields[0].key = a.groups[0].fields[0].key; }));
  assert.ok(refused('plugins/yoast.json', (y) => { y.posts[0].noindex = 'no'; }));
  // Keys a reader does not know are kept and not read.
  const r = checkExport(withJson('plugins/cf7.json', (c) => { c.forms[0].properties.extra = { anything: [1, 'two'] }; }));
  assert.deepEqual(r.refused, []);
});

test('aioseo.json: All in One SEO\'s values (wp-plugin-data.md §10.3), each checked as the server checks them again', () => {
  const aioseo = {
    version: 1, plugin: '4.9.8', unread: 2,
    posts: [
      { id: 10, type: 'post', title: '', description: '春のセールのご案内。', noindex: false, canonical: 'https://shop.example.com/2026/12/hello/' },
      { id: 2, type: 'page', title: '会社概要 | 合成の商店', description: '', noindex: true, canonical: '' },
    ],
  };
  assert.deepEqual(fileKind('plugins/aioseo.json'), { kind: 'aioseo' });
  const ok = checkExport(withFile('plugins/aioseo.json', bytesOf(aioseo)));
  assert.deepEqual(ok.refused, []);
  assert.deepEqual(ok.plugins.aioseo, aioseo);
  assert.equal(checkExport(sample()).plugins.aioseo, null, 'the sample has none');
  const refused = (change) => {
    const a = structuredClone(aioseo);
    change(a);
    return refusedOf(checkExport(withFile('plugins/aioseo.json', bytesOf(a))), 'plugins/aioseo.json');
  };
  assert.match(refused((a) => { a.posts[1].id = 10; }).why, /posts\[1\]\.id/, 'an id twice');
  for (const canonical of ['javascript:alert(1)', 'data:text/html,x', '//evil.example.com/', '/relative/', 'https://shop.example.com/a\u0000b', 'https://shop.example.com/a\u007fb', `https://shop.example.com/${'a'.repeat(2048)}`, null]) {
    assert.ok(refused((a) => { a.posts[0].canonical = canonical; }), `canonical ${JSON.stringify(canonical)}`);
  }
  assert.ok(refused((a) => { a.posts[0].title = 'x'.repeat(10001); }));
  assert.ok(refused((a) => { a.posts[0].description = 1; }));
  assert.ok(refused((a) => { a.posts[0].noindex = 'no'; }));
  assert.ok(refused((a) => { a.posts[0].type = 'Post?'; }));
  assert.ok(refused((a) => { delete a.unread; }), 'how many were not read is always said');
  assert.ok(refused((a) => { a.unread = -1; }));
  assert.ok(refused((a) => { a.version = 2; }));
});

test('site.json: blogPublic, 0 or 1 (the review of #253, I1); an export of an older plugin without it read as before', () => {
  for (const v of [0, 1]) {
    const ok = checkExport(withJson('site/site.json', (s) => { s.blogPublic = v; }));
    assert.deepEqual(ok.refused, []);
    assert.equal(ok.site.blogPublic, v);
  }
  assert.equal(checkExport(sample()).site.blogPublic, undefined, 'the sample has none: read as before');
  // (null is read as none, as every optional value of the files is: opt.)
  for (const bad of ['0', '1', 2, -1, true, 0.5]) {
    assert.match(refusedOf(checkExport(withJson('site/site.json', (s) => { s.blogPublic = bad; })), 'site/site.json').why, /blogPublic/, JSON.stringify(bad));
  }
});

test('site.json: the post types registered (wp-plugin-data.md §10.1), and an export of an older plugin without them', () => {
  const types = [
    { name: 'product', label: '商品', hasArchive: true, archive: '/products/' },
    { name: 'staff', label: 'スタッフ', hasArchive: false, archive: null },
    { name: 'news-jp', label: 'ニュース', hasArchive: true, archive: '/%E3%83%8B%E3%83%A5%E3%83%BC%E3%82%B9/' },
    { name: 'plain', label: '', hasArchive: true, archive: null },
  ];
  const ok = checkExport(withJson('site/site.json', (s) => { s.postTypes = types; }));
  assert.deepEqual(ok.refused, []);
  assert.deepEqual(ok.site.postTypes, types);
  assert.equal(checkExport(sample()).site.postTypes, undefined, 'the sample has none: read as before');
  const refused = (change) => refusedOf(checkExport(withJson('site/site.json', (s) => { s.postTypes = types.map((t) => ({ ...t })); change(s.postTypes); })), 'site/site.json');
  assert.match(refused((t) => { t[1].name = 'product'; }).why, /postTypes\[1\]\.name/, 'a name twice');
  for (const name of ['', 'Product', 'a'.repeat(21), '__proto__x?', 1]) assert.ok(refused((t) => { t[0].name = name; }), `name ${String(name)}`);
  assert.match(refused((t) => { t[0].label = 'x'.repeat(1001); }).why, /postTypes\[0\]\.label/);
  assert.ok(refused((t) => { t[0].hasArchive = 'yes'; }));
  for (const archive of ['products/', '//evil.example.com/', '/a//b/', '/../', '/a/./', '/products', '/a b/', 'javascript:alert(1)', '/<b>/', `/${'a'.repeat(200)}/`, '', '/', 1]) {
    assert.ok(refused((t) => { t[0].archive = archive; }), `archive ${String(archive)}`);
  }
  // Read as a browser and a server read it, decoded (the review of #207): no "." nor ".." nor a name
  // starting with "." (.htaccess), no "/", "\", "%" (encoded twice), space or control character, no
  // encoding that is not UTF-8. Refused early, with where.
  for (const archive of ['/%2e%2e/x/', '/x/%2E%2E/', '/%2E/', '/%2F/', '/..%2F/', '/a%5Cb/', '/x%00/', '/x%7F/', '/a%20b/', '/.htaccess/', '/%2Ehtaccess/', '/x/.../', '/%252e%252e/', '/%E3%81/', '/%FF/', '/a%3Fb/', '/a%23b/']) {
    assert.match(refused((t) => { t[0].archive = archive; })?.why ?? '', /postTypes\[0\]\.archive/, `archive ${archive}`);
  }
  // What a WordPress may well have: a Japanese name (with "・"), capitals and "_", several segments, a dot inside.
  for (const archive of ['/%E3%83%8B%E3%83%A5%E3%83%BC%E3%82%B9%E3%83%BB%E5%91%8A%E7%9F%A5/', '/Product_List/', '/shop/items/', '/v1.2/']) {
    assert.deepEqual(checkExport(withJson('site/site.json', (s) => { s.postTypes = [{ ...types[0], archive }]; })).refused, [], `archive ${archive}`);
  }
  assert.ok(refused((t) => { t.length = 0; for (let i = 0; i <= LIMITS.postTypes; i++) t.push({ name: `t${i}`, label: '', hasArchive: false, archive: null }); }), `more than ${LIMITS.postTypes}`);
  assert.ok(refused((t) => { t[0] = 'product'; }));
});

test('links.json: where the categories\' and tags\' addresses start (redirects.md §2.2), and an export of an older plugin without it', () => {
  const terms = { category: '/topics/', tag: '/%E8%A9%B1%E9%A1%8C/' };
  const ok = checkExport(withJson('content/links.json', (l) => { l.terms = terms; }));
  assert.deepEqual(ok.refused, []);
  assert.deepEqual(ok.links.terms, terms);
  assert.equal(checkExport(sample()).links.terms, undefined, 'the sample has none: read as before');
  // A site without pretty addresses (null), one of the two said, an empty object, "index.php/" and a front.
  for (const t of [{ category: null, tag: null }, { tag: '/label/' }, {}, { category: '/index.php/category/', tag: '/archives/tag/' }]) {
    assert.deepEqual(checkExport(withJson('content/links.json', (l) => { l.terms = t; })).refused, [], JSON.stringify(t));
  }
  const refused = (change) => refusedOf(checkExport(withJson('content/links.json', (l) => { l.terms = { ...terms }; change(l.terms); })), 'content/links.json');
  // What the plugin never writes: not a path from the home address as a list's (homePath).
  for (const base of ['topics/', '//evil.example.com/', '/a//b/', '/../', '/%2e%2e/', '/topics', '/a b/', '/a%20b/', '/a%25b/', '/%E3%81/', '/.htaccess/', 'javascript:alert(1)', '/', '', 1, ['/x/']]) {
    assert.match(refused((t) => { t.category = base; })?.why ?? '', /terms\.category/, `category ${String(base)}`);
  }
  assert.match(refused((t) => { t.tag = '/x?y/'; })?.why ?? '', /terms\.tag/);
  assert.ok(refusedOf(checkExport(withJson('content/links.json', (l) => { l.terms = '/topics/'; })), 'content/links.json'));
});

// ------------------------------------------------------------ a measured page

const box = () => json(sample(), 'pages/front-1280.json');
const pageRefused = (change) => {
  const b = box();
  change(b);
  return pageProblem(b, { page: 'front', width: 1280 });
};
const node = (key, kids) => ({ key, tag: 'div', rect: { x: 0, y: 0, w: 1, h: 1 }, ...(kids ? { kids } : {}) });

test('page: the sample is right, and says the page and width of its name', () => {
  assert.equal(pageProblem(box(), { page: 'front', width: 1280 }), null);
  assert.equal(pageProblem(box(), { page: 'front', width: 375 }), 'page');
  assert.equal(pageProblem(box(), { page: 'single', width: 1280 }), 'page');
  assert.match(refusedOf(checkExport(withFile('pages/single-1280.json', sample().get('pages/front-1280.json'))), 'pages/single-1280.json').why, /詳細: page/);
});

test('page: elements, depth, text, values', () => {
  let deep = node(`0${'/0'.repeat(LIMITS.page.depth)}`);
  for (let d = LIMITS.page.depth - 1; d >= 0; d--) deep = node(`0${'/0'.repeat(d)}`, [deep]);
  assert.match(pageRefused((b) => { b.body = deep; }), /深さ/);
  let fits = node(`0${'/0'.repeat(LIMITS.page.depth - 1)}`);
  for (let d = LIMITS.page.depth - 2; d >= 0; d--) fits = node(`0${'/0'.repeat(d)}`, [fits]);
  assert.equal(pageRefused((b) => { b.body = fits; }), null);
  const wide = (n) => node('0', Array.from({ length: n }, (_, i) => node(`0/${i}`)));
  assert.equal(pageRefused((b) => { b.body = wide(LIMITS.page.elements - 1); }), null);
  assert.match(pageRefused((b) => { b.body = wide(LIMITS.page.elements); }), /要素の数/);
  assert.match(pageRefused((b) => { b.body.kids[0].text = 'あ'.repeat(LIMITS.page.text + 1); }), /text/);
  assert.match(pageRefused((b) => { b.body.rect.w = -1; }), /rect\.w/);
  assert.match(pageRefused((b) => { b.body.rect.x = Infinity; }), /rect\.x/);
  assert.match(pageRefused((b) => { b.body.rect.y = '0'; }), /rect\.y/);
  assert.match(pageRefused((b) => { b.body.rect.y = LIMITS.page.coordinate + 1; }), /rect\.y/);
  assert.match(pageRefused((b) => { b.body.tag = 'DIV'; }), /tag/);
  assert.match(pageRefused((b) => { b.body.tag = 'a b'; }), /tag/);
  assert.match(pageRefused((b) => { b.url = 'javascript:alert(1)'; }), /url/);
  assert.match(pageRefused((b) => { b.version = 2; }), /version/);
  assert.match(pageRefused((b) => { b.media = Array.from({ length: LIMITS.page.media + 1 }, () => 'x'); }), /media/);
  assert.match(pageRefused((b) => { b.extra = 1; }), /extra/);
});

test('page: the closed lists of styles and attributes', () => {
  assert.match(pageRefused((b) => { b.body.s.transform = 'none'; }), /s\.transform/);
  assert.match(pageRefused((b) => { b.body.s.color = 1; }), /s\.color/);
  assert.match(pageRefused((b) => { b.body.kids[0].attrs.onclick = 'x'; }), /attrs\.onclick/);
  assert.match(pageRefused((b) => { b.body.kids[0].attrs.href = 'x'.repeat(LIMITS.page.value + 1); }), /attrs\.href/);
  assert.match(pageRefused((b) => { b.body.kids[0].data = 1; }), /data/);
  // A style left out is its default; what has none is "".
  const b = box();
  assert.equal(styleOf(b.body, 'position'), 'static');
  assert.equal(styleOf(b.body, 'backgroundColor'), 'rgb(250, 250, 250)');
  assert.equal(styleOf(b.body, 'borderTopColor'), '');
  for (const k of Object.keys(STYLE_DEFAULTS)) assert.ok(STYLE_KEYS.includes(k), k);
});

test('page: keys follow the document, and marks stand between the children', () => {
  assert.match(pageRefused((b) => { b.body.key = '1'; }), /body\.key/);
  assert.match(pageRefused((b) => { b.body.kids[1].key = '0/0'; }), /kids/);
  assert.match(pageRefused((b) => { b.body.kids[1].key = '0/7/1'; }), /kids/);
  assert.match(pageRefused((b) => { b.body.kids[0].key = '0/01'; }), /key|kids/);
  assert.equal(pageRefused((b) => { b.body.kids[1].key = '0/5'; b.body.kids[1].kids = []; }), null);
  assert.match(pageRefused((b) => { b.body.marks = [{ at: 3, mark: 'content' }]; }), /marks\[0\]\.at/);
  assert.equal(pageRefused((b) => { b.body.marks = [{ at: 2, mark: 'content' }, { at: 2, mark: '/content' }]; }), null);
  assert.match(pageRefused((b) => { b.body.marks = [{ at: 2, mark: 'content' }, { at: 1, mark: '/content' }]; }), /marks\[1\]\.at/);
  assert.match(pageRefused((b) => { b.body.marks = [{ at: 0, mark: 'slider' }]; }), /mark/);
  assert.match(pageRefused((b) => { b.body.marks = Array.from({ length: LIMITS.page.marks + 1 }, () => ({ at: 0, mark: 'logo' })); }), /marks/);
});

test('page: the marks of the whole page are bounded too, not only each box\'s (the review of E3a, L1)', () => {
  // The review's page: thousands of boxes of 200 marks each made the conversion stop the screen for
  // half a minute (each picture looked through every range). A page the plugin writes has some tens.
  assert.equal(LIMITS.page.marksPage, 1000);
  const holders = (marks) => {
    const out = [];
    for (let left = marks, i = 0; left > 0; i++, left -= LIMITS.page.marks) {
      out.push({ ...node(`0/${10 + i}`), marks: Array.from({ length: Math.min(LIMITS.page.marks, left) }, (_, j) => ({ at: 0, mark: j % 2 ? '/logo' : 'logo' })) });
    }
    return out;
  };
  let had = 0;
  const count = (n) => {
    had += (n.marks ?? []).length;
    (n.kids ?? []).forEach(count);
  };
  count(box().body);
  assert.ok(had > 0 && had < 100, `the sample's page has ${had}`);
  assert.equal(pageRefused((b) => { b.body.kids.push(...holders(LIMITS.page.marksPage - had)); }), null);
  assert.match(pageRefused((b) => { b.body.kids.push(...holders(LIMITS.page.marksPage - had + 1)); }), /印の数/);
});

test('page: text in its places among the children', () => {
  // The sample's footer line made "© 合成の商店。Powered by <a>WordPress</a>." (the sample itself is
  // left as E2a's case reads it).
  const footer = (b) => {
    const info = b.body.kids[1].kids[2].kids[1];
    assert.equal(info.cls, 'site-info');
    info.text = '© 合成の商店。Powered by .';
    info.kids = [{ key: `${info.key}/0`, tag: 'a', attrs: { href: 'https://wordpress.org/' }, rect: { x: 660, y: 1000, w: 70, h: 20 }, s: { display: 'inline' }, text: 'WordPress' }];
    return info;
  };
  assert.equal(pageRefused((b) => { footer(b).texts = [{ at: 0, text: '© 合成の商店。Powered by ' }, { at: 1, text: '.' }]; }), null);
  const at = (texts) => pageRefused((b) => { footer(b).texts = texts; });
  assert.equal(at([{ at: 1, text: 'x' }]), null);
  assert.match(at([{ at: 2, text: 'x' }]), /texts\[0\]\.at/);
  assert.match(at([{ at: 1, text: 'x' }, { at: 0, text: 'y' }]), /texts\[1\]\.at/);
  assert.match(at([{ at: 0, text: '' }]), /texts\[0\]\.text/);
  assert.match(at([{ at: 0, text: 'x', extra: 1 }]), /texts\[0\]\.extra/);
  assert.match(at([{ at: 0, text: 'あ'.repeat(300) }, { at: 1, text: 'い'.repeat(201) }]), /texts$/);
  assert.match(at([{ at: 0, text: 'a' }, { at: 0, text: 'b' }, { at: 1, text: 'c' }]), /texts/);
});

// The review of the plugin (2026-12-11): a folder's entry declaring a size, the reason quoting the file,
// and links of schemes that run.
test('entries: a folder\'s entry is empty', () => {
  const base = [{ name: 'manifest.json', size: 10 }];
  assert.equal(checkEntries([...base, { name: 'content/', size: 0, compressedSize: 0 }]).ok, true);
  assert.equal(checkEntries([...base, { name: 'content/', size: 4 * 1024 * 1024 * 1024 - 1, compressedSize: 1024 }]).code, 'not-zip');
  assert.equal(checkEntries([...base, { name: 'pages/', size: 0, compressedSize: 5 }]).code, 'not-zip');
});

test('why: a key of the file is quoted short, as text', () => {
  const quoted = (key) => {
    const b = box();
    b.body.attrs = { [key]: 'x' };
    const r = readFile('pages/front-1280.json', bytesOf(b));
    assert.equal(r.ok, false);
    return r.why;
  };
  const why = quoted(`<img src=x onerror=alert(1)>${'k'.repeat(100000)}`);
  assert.ok(why.length < 300, `why is ${why.length} characters`);
  assert.equal(why.includes('<img'), false);
  assert.equal(/[\u0000-\u001f‮<>"']/.test(quoted('\u0000‮<b>"x\'').replace(/。$/, '')), false);
});

test('links: schemes that run are refused, in a page and in the menus', () => {
  for (const href of ['javascript:alert(1)', 'JavaScript:alert(1)', ' javascript:x', 'java\tscript:x', 'vbscript:x', 'data:text/html,x', 'file:///etc/passwd']) {
    assert.match(pageRefused((b) => { b.body.kids[0].attrs.href = href; }) ?? '', /attrs\.href/, href);
  }
  for (const href of ['#primary', 'https://shop.example.com/a?b=1', 'http://x.example.com/', 'mailto:shop@example.com', 'tel:0120000000']) {
    assert.equal(pageRefused((b) => { b.body.kids[0].attrs.href = href; }), null, href);
  }
  assert.match(pageRefused((b) => { b.body.kids[0].attrs.src = 'data:image/png;base64,AAAA'; }) ?? '', /attrs\.src/);
  assert.match(pageRefused((b) => { b.body.kids[0].attrs.src = '/a.png'; }) ?? '', /attrs\.src/);
  const menu = (url) => refusedOf(checkExport(withJson('site/menus.json', (m) => { m.menus[0].items[0].url = url; })), 'site/menus.json');
  assert.ok(menu('javascript:alert(1)'));
  assert.ok(menu('data:text/html,x'));
  for (const url of ['', '#', '/about/', 'https://shop.example.com/', 'mailto:shop@example.com']) assert.equal(menu(url), undefined, url);
});

test('marks: their names and arguments', () => {
  for (const m of ['content', '/content', 'excerpt', '/excerpt', 'logo', '/logo', 'menu primary', 'menu #4', '/menu', 'sidebar sidebar-1', '/sidebar', 'widget text-2', 'widget nav_menu-3', '/widget']) {
    assert.equal(markOk(m), true, m);
  }
  for (const m of ['menu', 'sidebar', 'widget', 'content x', 'logo 1', '/menu primary', 'wge:content', ' content', 'content ', 'menu a b', 'menu a-->', 'menu <b>', `menu ${'a'.repeat(101)}`, 'slider', '', null]) {
    assert.equal(markOk(m), false, String(m));
  }
  assert.deepEqual(Object.keys(MARKS), ['content', 'excerpt', 'logo', 'menu', 'sidebar', 'widget']);
});
