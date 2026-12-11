// Builds the migration plugin's zip for WordPress's "Upload Plugin" (docs/design/classic-theme-import.md
// §1.4.6): dist/wge-exporter-<version>.zip, the folder wge-exporter/ with packages/wp-exporter/ in it but
// its tests. The same files give the same zip (the entries' dates are fixed). The plugin's version must
// be the same in its header, its constant and readme.txt's stable tag.
//
//   node tools/build-wp-exporter.mjs
//
// Publishing the zip (a GitHub release) is the owner's call each time; this only builds it.

import { mkdirSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { join, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { crc32, deflateRawSync } from 'node:zlib';

const root = fileURLToPath(new URL('..', import.meta.url));
const plugin = join(root, 'packages', 'wp-exporter');
const main = readFileSync(join(plugin, 'wge-exporter.php'), 'utf8');
const readme = readFileSync(join(plugin, 'readme.txt'), 'utf8');
const versions = [
  /^\s*\*\s*Version:\s*(\S+)/m.exec(main)?.[1],
  /define\(\s*'WGE_EXPORTER_VERSION',\s*'([^']+)'\s*\)/.exec(main)?.[1],
  /^Stable tag:\s*(\S+)/m.exec(readme)?.[1],
];
if (new Set(versions).size !== 1 || versions[0] === undefined) {
  console.error(`the versions differ: header ${versions[0]}, constant ${versions[1]}, readme ${versions[2]}`);
  process.exit(1);
}
const version = versions[0];
// The classic-measure.js the plugin carries is WGE's measuring, byte for byte.
if (!readFileSync(join(plugin, 'assets', 'classic-measure.js')).equals(readFileSync(join(root, 'packages', 'editor', 'classic-measure.mjs')))) {
  console.error('packages/wp-exporter/assets/classic-measure.js is not a copy of packages/editor/classic-measure.mjs');
  process.exit(1);
}

const walk = (d) => readdirSync(d).sort().flatMap((n) => {
  const p = join(d, n);
  return statSync(p).isDirectory() ? (n === 'tests' && d === plugin ? [] : walk(p)) : [p];
});
const files = walk(plugin).map((p) => ({ name: `wge-exporter/${relative(plugin, p).split(sep).join('/')}`, data: readFileSync(p) }));

// 2026-01-01 00:00 in MS-DOS's date and time.
const DOS_TIME = 0;
const DOS_DATE = ((2026 - 1980) << 9) | (1 << 5) | 1;
const locals = [];
const centrals = [];
let offset = 0;
for (const f of files) {
  const name = Buffer.from(f.name, 'utf8');
  const packed = deflateRawSync(f.data, { level: 9 });
  const crc = crc32(f.data);
  const local = Buffer.alloc(30);
  local.writeUInt32LE(0x04034b50, 0);
  local.writeUInt16LE(20, 4);
  local.writeUInt16LE(0x0800, 6);
  local.writeUInt16LE(8, 8);
  local.writeUInt16LE(DOS_TIME, 10);
  local.writeUInt16LE(DOS_DATE, 12);
  local.writeUInt32LE(crc, 14);
  local.writeUInt32LE(packed.length, 18);
  local.writeUInt32LE(f.data.length, 22);
  local.writeUInt16LE(name.length, 26);
  locals.push(local, name, packed);
  const central = Buffer.alloc(46);
  central.writeUInt32LE(0x02014b50, 0);
  central.writeUInt16LE(20, 4);
  central.writeUInt16LE(20, 6);
  central.writeUInt16LE(0x0800, 8);
  central.writeUInt16LE(8, 10);
  central.writeUInt16LE(DOS_TIME, 12);
  central.writeUInt16LE(DOS_DATE, 14);
  central.writeUInt32LE(crc, 16);
  central.writeUInt32LE(packed.length, 20);
  central.writeUInt32LE(f.data.length, 24);
  central.writeUInt16LE(name.length, 28);
  central.writeUInt32LE(offset, 42);
  centrals.push(central, name);
  offset += 30 + name.length + packed.length;
}
const directory = Buffer.concat(centrals);
const end = Buffer.alloc(22);
end.writeUInt32LE(0x06054b50, 0);
end.writeUInt16LE(files.length, 8);
end.writeUInt16LE(files.length, 10);
end.writeUInt32LE(directory.length, 12);
end.writeUInt32LE(offset, 16);
const zip = Buffer.concat([...locals, directory, end]);
mkdirSync(join(root, 'dist'), { recursive: true });
const out = join(root, 'dist', `wge-exporter-${version}.zip`);
writeFileSync(out, zip);
console.log(`dist/wge-exporter-${version}.zip: ${files.length} files, ${zip.length} bytes`);
