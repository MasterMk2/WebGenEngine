// Opens a zip the migration plugin wrote and checks it as WGE does (packages/editor/wp-export-core.mjs
// checkExport, with the zip's own central directory), then takes its files out to a folder (only when
// the check passes) so that the WXR files can be put through WGE's import check. Prints a summary as
// JSON; exits 1 when the zip is refused or a file of it is.
//
//   node packages/wp-exporter/tests/check-export.mjs <export.zip> <folder>
//
// The zip is read here with node:zlib, by its central directory (no zip64: the test's zips are small).

import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { inflateRawSync } from 'node:zlib';
import { checkExport } from '../../editor/wp-export-core.mjs';

const [zipPath, outDir] = process.argv.slice(2);
const zip = readFileSync(zipPath);

let eocd = -1;
for (let i = zip.length - 22; i >= Math.max(0, zip.length - 65557); i--) {
  if (zip.readUInt32LE(i) === 0x06054b50) {
    eocd = i;
    break;
  }
}
if (eocd < 0) {
  console.log(JSON.stringify({ ok: false, why: 'not a zip' }));
  process.exit(1);
}
const count = zip.readUInt16LE(eocd + 10);
let at = zip.readUInt32LE(eocd + 16);
const entries = [];
const files = new Map();
for (let i = 0; i < count; i++) {
  if (zip.readUInt32LE(at) !== 0x02014b50) throw new Error('broken central directory');
  const flags = zip.readUInt16LE(at + 8);
  const method = zip.readUInt16LE(at + 10);
  const packed = zip.readUInt32LE(at + 20);
  const size = zip.readUInt32LE(at + 24);
  const nameLength = zip.readUInt16LE(at + 28);
  const extraLength = zip.readUInt16LE(at + 30);
  const commentLength = zip.readUInt16LE(at + 32);
  const local = zip.readUInt32LE(at + 42);
  const name = zip.toString('utf8', at + 46, at + 46 + nameLength);
  entries.push({ name, size, compressedSize: packed, method, encrypted: (flags & 1) === 1 });
  const start = local + 30 + zip.readUInt16LE(local + 26) + zip.readUInt16LE(local + 28);
  const raw = zip.subarray(start, start + packed);
  if (!name.endsWith('/')) files.set(name, new Uint8Array(method === 0 ? raw : inflateRawSync(raw)));
  at += 46 + nameLength + extraLength + commentLength;
}

const r = checkExport(files, { entries, zipBytes: zip.length });
const summary = {
  ok: r.ok && r.refused.length === 0,
  code: r.code,
  why: r.why,
  names: entries.map((e) => e.name),
  methods: [...new Set(entries.map((e) => e.method))],
};
if (r.ok) {
  Object.assign(summary, {
    refused: r.refused,
    wxr: r.wxr,
    pages: Object.keys(r.pages),
    plugins: Object.fromEntries(Object.entries(r.plugins).map(([k, v]) => [k, v !== null])),
    measured: r.manifest.measured,
    warnings: r.manifest.warnings,
    theme: r.manifest.theme,
    links: r.links?.items.length ?? null,
    menus: r.menus?.menus.map((m) => ({ name: m.name, items: m.items.length })) ?? null,
    widgets: r.widgets?.areas.map((a) => ({ id: a.id, widgets: a.widgets.map((w) => w.id) })) ?? null,
    forms: r.plugins.cf7?.forms.map((f) => f.title) ?? null,
    groups: r.plugins.acf?.groups.map((g) => g.title) ?? null,
    yoast: r.plugins.yoast?.posts.length ?? null,
    marks: Object.fromEntries(Object.entries(r.pages).map(([k, box]) => {
      const out = [];
      const walk = (n) => {
        for (const m of n.marks ?? []) out.push(m.mark);
        (n.kids ?? []).forEach(walk);
      };
      walk(box.body);
      return [k, out];
    })),
  });
  for (const [name, bytes] of files) {
    const path = join(outDir, ...name.split('/'));
    mkdirSync(dirname(path), { recursive: true });
    writeFileSync(path, bytes);
  }
}
console.log(JSON.stringify(summary, null, 1));
process.exit(summary.ok ? 0 : 1);
