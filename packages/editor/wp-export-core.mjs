// The migration plugin's export, as WGE reads it (docs/design/classic-theme-import.md §1.4.2, §2.3,
// §2.7): which files the zip may hold and under which names, the manifest and how each file must
// agree with it (its size and SHA-256), and the shape of each JSON file — the site, its menus and
// widgets, the table of the split WXR files' items, the measured pages (the boxes' JSON) and the
// major plugins' data. Apart from the page and from the zip itself: whoever opens the zip (the
// screen, E3a) hands its files here as bytes, so the tests run it without a browser.
//
// The zip is the user's and not trusted, even though WGE's own plugin made it: a site's scripts can
// change what was measured, and anyone can hand over a zip that only looks like one. So nothing is
// read before its size is bounded, every name is one of a closed list, every file must be the one
// the manifest lists (size and SHA-256: this finds a broken zip, it does not stop a forged one), and
// each JSON file is bounded in depth, number of values and length of strings, with keys that could
// reach an object's prototype refused. The WXR files are only counted, named and hashed here; the
// server's import reads them as it reads any WXR (wp-import.md §2.6).
//
// What is refused: a zip whose container is wrong (an unknown format, a name not on the list, a file
// the manifest does not list or lists otherwise, a file that must be there and is not) is refused
// whole. A JSON file that is wrong inside is refused alone and listed with why; the rest is read.
// Why is in words (words/ja|en/wp-export.json), but for the place in a file, which is as it is named there.

import { words } from './words.mjs';

/** The version of the export's format this reads (manifest.json's "format"). */
export const FORMAT = 1;
/** The pages measured (classic-theme-import.md §1.4.1) and the widths they are measured at. */
export const PAGES = ['front', 'single', 'page', 'list'];
export const WIDTHS = [1280, 375];
/** Why a page was not measured (manifest.json's measured[].reason). */
export const MEASURE_REASONS = ['no-page', 'skipped', 'frame-refused', 'timeout', 'too-large', 'error'];
/** The major plugins whose data the export may carry (classic-theme-import.md §1.5). */
export const PLUGINS = ['yoast', 'aioseo', 'cf7', 'acf'];

/**
 * The computed styles a box may carry (§2.3), in this order. A key left out has the value of
 * STYLE_DEFAULTS (when it has one), so the measuring leaves out what most boxes share; a border's
 * colour is there only when that border is wider than 0. Any other key refuses the page.
 */
export const STYLE_KEYS = [
  'display', 'position', 'float',
  'flexDirection', 'flexWrap', 'justifyContent', 'alignItems', 'rowGap', 'columnGap', 'gridTemplateColumns', 'textAlign',
  'marginTop', 'marginRight', 'marginBottom', 'marginLeft', 'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft', 'maxWidth',
  'fontSize', 'fontWeight', 'fontFamily', 'lineHeight', 'color',
  'backgroundColor', 'backgroundImage', 'borderRadius', 'boxShadow',
  'borderTopWidth', 'borderTopColor', 'borderBottomWidth', 'borderBottomColor', 'borderLeftWidth', 'borderLeftColor',
];
/** The value of a style left out of a box (as getComputedStyle says it in Chromium). */
export const STYLE_DEFAULTS = {
  position: 'static', float: 'none',
  flexDirection: 'row', flexWrap: 'nowrap', justifyContent: 'normal', alignItems: 'normal', rowGap: 'normal', columnGap: 'normal', gridTemplateColumns: 'none',
  marginTop: '0px', marginRight: '0px', marginBottom: '0px', marginLeft: '0px',
  paddingTop: '0px', paddingRight: '0px', paddingBottom: '0px', paddingLeft: '0px', maxWidth: 'none',
  backgroundColor: 'rgba(0, 0, 0, 0)', backgroundImage: 'none', borderRadius: '0px', boxShadow: 'none',
  borderTopWidth: '0px', borderBottomWidth: '0px', borderLeftWidth: '0px',
};
/** The attributes a box may carry (§2.3). */
export const ATTR_KEYS = ['role', 'href', 'src', 'alt', 'aria-controls', 'aria-expanded', 'aria-label', 'aria-current', 'type'];
/**
 * The section marks (§1.4.3): what the plugin wrote around WordPress's output as HTML comments
 * (<!-- wge:menu primary -->), as a box's marks[].mark says them without "wge:" ("menu primary",
 * "/menu"). Those with an argument say which: a menu's location (or "#" and the menu's id when it
 * has none), a widget area's id, a widget's id.
 */
export const MARKS = { content: false, excerpt: false, logo: false, menu: true, sidebar: true, widget: true };
const MARK = /^(\/?)([a-z]+)(?: ([A-Za-z0-9_.:#-]{1,100}))?$/;

/** How much is read (§2.3, §2.7). Sizes in bytes. */
export const LIMITS = {
  // The zip as a whole, before anything is taken out of it.
  zipBytes: 1024 * 1024 * 1024,
  entries: 1100,
  totalBytes: 2 * 1024 * 1024 * 1024,
  // A file larger than ratioFrom may be at most ratio times its compressed size (a zip bomb).
  ratio: 200,
  ratioFrom: 1024 * 1024,
  // All the files, past ratioTotalFrom, at most ratioTotal times the zip's own size: many files of
  // 1 MB or less have no ratio of their own (the review of E3a, L2).
  ratioTotal: 50,
  ratioTotalFrom: 16 * 1024 * 1024,
  wxrFiles: 999,
  // The WXR files the screen holds and sends, one by one: the plugin writes 300 items (about 3 MB) a
  // file, so a site of 5,000 posts has some 17 (the review of E3a, L2).
  wxrCount: 100,
  wxrTotalBytes: 512 * 1024 * 1024,
  // One file of each kind.
  bytes: {
    manifest: 1024 * 1024, wxr: 64 * 1024 * 1024, links: 32 * 1024 * 1024,
    site: 8 * 1024 * 1024, menus: 8 * 1024 * 1024, widgets: 16 * 1024 * 1024,
    page: 32 * 1024 * 1024, yoast: 32 * 1024 * 1024, aioseo: 32 * 1024 * 1024, cf7: 16 * 1024 * 1024, acf: 16 * 1024 * 1024,
  },
  // Each JSON file's shape: nesting, values in all, one array's length, one string's length.
  shape: {
    manifest: { depth: 6, values: 50000, array: 5000, string: 4096 },
    links: { depth: 4, values: 2000000, array: 200000, string: 4096 },
    site: { depth: 32, values: 200000, array: 20000, string: 2000000 },
    menus: { depth: 8, values: 500000, array: 50000, string: 100000 },
    widgets: { depth: 32, values: 500000, array: 50000, string: 2000000 },
    yoast: { depth: 8, values: 1000000, array: 200000, string: 100000 },
    aioseo: { depth: 8, values: 1000000, array: 200000, string: 100000 },
    cf7: { depth: 16, values: 200000, array: 10000, string: 2000000 },
    acf: { depth: 64, values: 500000, array: 20000, string: 200000 },
  },
  // A measured page (§2.3). marks: a box's; marksPage: the whole page's (a page the plugin measures has
  // some tens; the conversion looks through them for each box. The review of E3a, L1).
  page: { elements: 20000, depth: 64, text: 500, id: 200, cls: 1000, value: 2048, marks: 200, marksPage: 1000, media: 500, mediaText: 500, coordinate: 10000000 },
  // How deep ACF's fields may nest (sub_fields, layouts).
  acfNesting: 16,
  // The post types site.json lists at most (the plugin writes as many: WGE_Exporter_Site::POST_TYPES).
  postTypes: 200,
};

const FORBIDDEN = new Set(['__proto__', 'constructor', 'prototype']);
const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const own = (o, k) => Object.prototype.hasOwnProperty.call(o, k);

/** A name as the screen shows it: at most 80 characters. */
export function shownName(name) {
  const t = quotable(String(name ?? ''));
  return t.length > 80 ? `${t.slice(0, 79)}…` : t;
}

// What of the file's own words (a name, a key) a reason quotes: letters, digits and a few signs; any
// other character (markup, quotes, control and direction characters) as "?". A reason (why) is still
// text, for the screen's textContent, never for markup.
const quotable = (s) => s.replace(/[^\p{L}\p{N} ._\-/()#:@+]/gu, '?');

/** A key of the file as a reason's place quotes it: quotable, 40 characters at most. */
const quoteKey = (k) => {
  const t = quotable(String(k));
  return t.length > 40 ? `${t.slice(0, 39)}…` : t;
};

// ------------------------------------------------------------ SHA-256

const K = Uint32Array.from([
  0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
  0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
  0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
  0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
  0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
  0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
  0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
  0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
]);

/**
 * The SHA-256 of bytes (a Uint8Array), as 64 lowercase hex digits. Here rather than crypto.subtle,
 * which is not there on a page served over plain http and answers only later.
 */
export function sha256(bytes) {
  const h = Uint32Array.from([0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19]);
  const w = new Uint32Array(64);
  const block = (b, off) => {
    for (let i = 0; i < 16; i++) {
      const j = off + i * 4;
      w[i] = ((b[j] << 24) | (b[j + 1] << 16) | (b[j + 2] << 8) | b[j + 3]) >>> 0;
    }
    for (let i = 16; i < 64; i++) {
      const a = w[i - 15];
      const c = w[i - 2];
      const s0 = ((a >>> 7) | (a << 25)) ^ ((a >>> 18) | (a << 14)) ^ (a >>> 3);
      const s1 = ((c >>> 17) | (c << 15)) ^ ((c >>> 19) | (c << 13)) ^ (c >>> 10);
      w[i] = (w[i - 16] + s0 + w[i - 7] + s1) >>> 0;
    }
    let A = h[0]; let B = h[1]; let C = h[2]; let D = h[3]; let E = h[4]; let F = h[5]; let G = h[6]; let H = h[7];
    for (let i = 0; i < 64; i++) {
      const s1 = ((E >>> 6) | (E << 26)) ^ ((E >>> 11) | (E << 21)) ^ ((E >>> 25) | (E << 7));
      const t1 = (H + s1 + ((E & F) ^ (~E & G)) + K[i] + w[i]) >>> 0;
      const s0 = ((A >>> 2) | (A << 30)) ^ ((A >>> 13) | (A << 19)) ^ ((A >>> 22) | (A << 10));
      const t2 = (s0 + ((A & B) ^ (A & C) ^ (B & C))) >>> 0;
      H = G; G = F; F = E; E = (D + t1) >>> 0; D = C; C = B; B = A; A = (t1 + t2) >>> 0;
    }
    h[0] += A; h[1] += B; h[2] += C; h[3] += D; h[4] += E; h[5] += F; h[6] += G; h[7] += H;
  };
  const n = bytes.length;
  const full = n - (n % 64);
  for (let off = 0; off < full; off += 64) block(bytes, off);
  const rest = n - full;
  const tail = new Uint8Array(rest < 56 ? 64 : 128);
  tail.set(bytes.subarray(full));
  tail[rest] = 0x80;
  const bits = n * 8;
  const hi = Math.floor(bits / 0x100000000);
  const lo = bits >>> 0;
  const end = tail.length;
  tail[end - 8] = hi >>> 24; tail[end - 7] = hi >>> 16; tail[end - 6] = hi >>> 8; tail[end - 5] = hi;
  tail[end - 4] = lo >>> 24; tail[end - 3] = lo >>> 16; tail[end - 2] = lo >>> 8; tail[end - 1] = lo;
  block(tail, 0);
  if (end === 128) block(tail, 64);
  let hex = '';
  for (const v of h) hex += v.toString(16).padStart(8, '0');
  return hex;
}

// ------------------------------------------------------------ names

const NAMES = [
  [/^manifest\.json$/, () => ({ kind: 'manifest' })],
  [/^content\/wxr-([0-9]{3})\.xml$/, (m) => (m[1] === '000' ? null : { kind: 'wxr', number: Number(m[1]) })],
  [/^content\/links\.json$/, () => ({ kind: 'links' })],
  [/^site\/(site|menus|widgets)\.json$/, (m) => ({ kind: m[1] })],
  [/^pages\/(front|single|page|list)-(1280|375)\.json$/, (m) => ({ kind: 'page', page: m[1], width: Number(m[2]) })],
  [/^plugins\/(yoast|aioseo|cf7|acf)\.json$/, (m) => ({ kind: m[1] })],
];
/** The folders the zip may name on their own (a zip tool's entries for them; nothing is in them). */
export const FOLDERS = ['content/', 'site/', 'pages/', 'plugins/'];

/**
 * What a file of the export is, by its name: { kind, number?, page?, width? }, or null when the name
 * is not one of the export's. The names are a closed list: no "..", no leading "/", no "\", nothing
 * else.
 */
export function fileKind(name) {
  if (typeof name !== 'string') return null;
  for (const [re, make] of NAMES) {
    const m = re.exec(name);
    if (m !== null) return make(m);
  }
  return null;
}

const refuse = (code, why) => ({ ok: false, code, why });
// A zip that another export would put right: what to do said after why.
const refuseAgain = (code, why) => refuse(code, [why, words('wp-export.again')].join(words('common.sentence.separator')));

/**
 * Before anything is taken out of the zip: its entries as its central directory says them
 * ([{ name, size, compressedSize?, method?, encrypted? }]) and the zip's own size. { ok: true, files }
 * (the names of the files, without the folders) or { ok: false, code, why }.
 */
export function checkEntries(entries, zipBytes = 0) {
  if (!Array.isArray(entries)) return refuseAgain('not-zip', words('wp-export.zip.format'));
  if (!(Number.isFinite(zipBytes) && zipBytes <= LIMITS.zipBytes)) return refuse('zip-too-large', words('wp-export.zip.too-large'));
  if (entries.length > LIMITS.entries) return refuse('too-many-files', words('wp-export.zip.too-many', { max: LIMITS.entries }));
  const seen = new Set();
  const files = [];
  let total = 0;
  let wxrCount = 0;
  let wxrTotal = 0;
  const MB = (n) => `${Math.round(n / (1024 * 1024))} MB`;
  for (const e of entries) {
    const name = isObject(e) && typeof e.name === 'string' ? e.name : '';
    const shown = shownName(name);
    if (seen.has(name)) return refuseAgain('duplicate', words('wp-export.zip.duplicate', { file: shown }));
    seen.add(name);
    // A folder's entry holds nothing (a stored or deflated empty entry: 0 bytes, at most 2 packed).
    if (FOLDERS.includes(name)) {
      if (e.size !== 0 || (e.compressedSize !== undefined && !(Number.isInteger(e.compressedSize) && e.compressedSize >= 0 && e.compressedSize <= 2))) {
        return refuseAgain('not-zip', words('wp-export.zip.format'));
      }
      continue;
    }
    const kind = fileKind(name);
    if (kind === null) return refuseAgain('name', words('wp-export.zip.unknown', { file: shown }));
    if (e.encrypted === true) return refuseAgain('encrypted', words('wp-export.zip.encrypted', { file: shown }));
    if (e.method !== undefined && e.method !== 0 && e.method !== 8) return refuseAgain('method', words('wp-export.zip.method', { file: shown }));
    const size = e.size;
    if (!(Number.isInteger(size) && size >= 0)) return refuseAgain('not-zip', words('wp-export.zip.format'));
    if (size > LIMITS.bytes[kind.kind === 'page' ? 'page' : kind.kind]) return refuse('too-large', words('wp-export.zip.file-too-large', { file: shown }));
    if (e.compressedSize !== undefined) {
      const packed = e.compressedSize;
      if (!(Number.isInteger(packed) && packed >= 0)) return refuseAgain('not-zip', words('wp-export.zip.format'));
      if (size > LIMITS.ratioFrom && size > packed * LIMITS.ratio) return refuse('ratio', words('wp-export.zip.ratio', { file: shown }));
    }
    total += size;
    if (total > LIMITS.totalBytes) return refuse('total', words('wp-export.zip.total'));
    if (kind.kind === 'wxr' && kind.number > LIMITS.wxrFiles) return refuseAgain('name', words('wp-export.zip.unknown', { file: shown }));
    if (kind.kind === 'wxr') {
      wxrTotal += size;
      if (++wxrCount > LIMITS.wxrCount) return refuse('wxr-many', words('wp-export.zip.wxr-many', { max: LIMITS.wxrCount }));
      if (wxrTotal > LIMITS.wxrTotalBytes) return refuse('wxr-total', words('wp-export.zip.wxr-total', { limit: MB(LIMITS.wxrTotalBytes) }));
    }
    files.push(name);
  }
  // All that comes out, against the zip itself (each file of 1 MB or less has no ratio of its own).
  if (zipBytes > 0 && total > LIMITS.ratioTotalFrom && total > zipBytes * LIMITS.ratioTotal) {
    return refuseAgain('ratio-total', words('wp-export.zip.ratio-total', { max: LIMITS.ratioTotal }));
  }
  return { ok: true, files };
}

// ------------------------------------------------------------ JSON

// The text of bytes that must be UTF-8 (a byte order mark at the start is skipped), or null.
function utf8(bytes) {
  try {
    return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
  } catch {
    return null;
  }
}

// What is wrong with the shape of a parsed file, walked without recursion; null when nothing.
function shapeProblem(root, limits) {
  const stack = [[root, 1]];
  let count = 0;
  while (stack.length > 0) {
    const [v, depth] = stack.pop();
    if (++count > limits.values) return { code: 'too-many', what: words('wp-export.detail.too-many') };
    if (depth > limits.depth) return { code: 'too-deep', what: words('wp-export.detail.too-deep') };
    if (typeof v === 'string') {
      if (v.length > limits.string) return { code: 'too-long', what: words('wp-export.detail.too-long') };
    } else if (typeof v === 'number') {
      if (!Number.isFinite(v)) return { code: 'value', what: words('wp-export.detail.unreadable') };
    } else if (Array.isArray(v)) {
      if (v.length > limits.array) return { code: 'too-many', what: words('wp-export.detail.too-many') };
      for (const x of v) stack.push([x, depth + 1]);
    } else if (isObject(v)) {
      for (const k of Object.keys(v)) {
        if (FORBIDDEN.has(k)) return { code: 'forbidden-key', what: words('wp-export.detail.forbidden-key') };
        if (k.length > 1000) return { code: 'too-long', what: words('wp-export.detail.long-key') };
        stack.push([v[k], depth + 1]);
      }
    }
  }
  return null;
}

/** A JSON file's bytes parsed, bounded by limits: { ok: true, value } or { ok: false, code, what }. */
function parseJson(bytes, limits) {
  const text = utf8(bytes);
  if (text === null) return { ok: false, code: 'encoding', what: words('wp-export.detail.encoding') };
  let value;
  try {
    value = JSON.parse(text);
  } catch {
    return { ok: false, code: 'json', what: words('wp-export.detail.not-json') };
  }
  if (limits !== null) {
    const problem = shapeProblem(value, limits);
    if (problem !== null) return { ok: false, ...problem };
  }
  return { ok: true, value };
}

// A value of the wrong shape: thrown by the checks below with where it is, caught by readFile.
class Wrong extends Error {
  constructor(where) {
    super(where);
    this.where = where;
  }
}
const wrong = (where) => {
  throw new Wrong(where);
};
const obj = (v, where) => (isObject(v) ? v : wrong(where));
const arr = (v, where, max = Infinity) => (Array.isArray(v) && v.length <= max ? v : wrong(where));
const str = (v, where, max) => (typeof v === 'string' && v.length <= max ? v : wrong(where));
const int = (v, where, min = 0, max = Number.MAX_SAFE_INTEGER) => (Number.isInteger(v) && v >= min && v <= max ? v : wrong(where));
const bool = (v, where) => (typeof v === 'boolean' ? v : wrong(where));
const opt = (o, k, check) => (own(o, k) && o[k] !== null ? check(o[k]) : null);
const oneOf = (v, list, where) => (list.includes(v) ? v : wrong(where));
const only = (o, keys, where) => {
  for (const k of Object.keys(o)) if (!keys.includes(k)) wrong(`${where}.${quoteKey(k)}`);
  return o;
};
const HTTP = /^https?:\/\/[^\s]+$/;
// A link of a page or a menu: no scheme (a path, "#…"), or one of these. Browsers read a scheme past
// white space and control characters ("java\tscript:"), so those are taken out before it is read.
const SCHEMES = new Set(['http', 'https', 'mailto', 'tel']);
const linkOk = (v) => {
  const m = /^([a-z][a-z0-9+.-]*):/i.exec(v.replace(/[\u0000- \u007f]+/g, ''));
  return m === null || SCHEMES.has(m[1].toLowerCase());
};
const link = (v, where, max = 2048) => (typeof v === 'string' && v.length <= max && linkOk(v) ? v : wrong(where));
const url = (v, where) => (typeof v === 'string' && v.length <= 2048 && HTTP.test(v) ? v : wrong(where));
// A segment of a list's path, decoded (site.json's postTypes): see CHECKS.site.
const segmentOk = (s) => {
  let d;
  try {
    d = decodeURIComponent(s);
  } catch {
    return false;
  }
  return d !== '' && !d.startsWith('.') && !/[\u0000- \u007f/\\%?#]/.test(d);
};
const urlOrEmpty = (v, where) => (v === '' ? v : url(v, where));
/**
 * A path from the home address as the plugin writes a list's (site.json's postTypes[].archive) or where a
 * category's or tag's address starts (links.json's terms): segments of letters, digits and "_%.-" (not
 * "." nor ".."), each ending with "/"; no "//" (another host's address as a browser reads it). Each
 * segment read as a browser and a server read it, decoded (the review of #207): UTF-8, not starting with
 * "." (".", "..", ".htaccess"), no "/", "\", "%" (encoded twice), "?", "#", space nor control character.
 */
const homePath = (v) => typeof v === 'string' && v.length <= 201 && /^\/(?:(?!\.\.?\/)[A-Za-z0-9_%.-]+\/)+$/.test(v) && v.split('/').slice(1, -1).every(segmentOk);
const version = (v, where) => str(v, where, 50);

// ------------------------------------------------------------ the manifest

const MANIFEST_KEYS = ['format', 'exporter', 'created', 'wordpress', 'php', 'site', 'theme', 'plugins', 'files', 'measured', 'warnings'];
const WARNING_CODE = /^[a-z][a-z0-9-]{0,63}$/;
const SHA = /^[0-9a-f]{64}$/;

function checkManifest(m) {
  only(obj(m, 'manifest'), MANIFEST_KEYS, 'manifest');
  version(m.exporter, 'exporter');
  str(m.created, 'created', 40);
  version(m.wordpress, 'wordpress');
  version(m.php, 'php');
  const site = only(obj(m.site, 'site'), ['url', 'language', 'timezone'], 'site');
  url(site.url, 'site.url');
  str(site.language, 'site.language', 35);
  str(site.timezone, 'site.timezone', 100);
  const theme = only(obj(m.theme, 'theme'), ['name', 'version', 'stylesheet', 'template', 'parent', 'block'], 'theme');
  str(theme.name, 'theme.name', 200);
  version(theme.version, 'theme.version');
  str(theme.stylesheet, 'theme.stylesheet', 200);
  str(theme.template, 'theme.template', 200);
  opt(theme, 'parent', (v) => str(v, 'theme.parent', 200));
  bool(theme.block, 'theme.block');
  arr(m.plugins, 'plugins', 1000).forEach((p, i) => {
    only(obj(p, `plugins[${i}]`), ['slug', 'name', 'version'], `plugins[${i}]`);
    str(p.slug, `plugins[${i}].slug`, 200);
    str(p.name, `plugins[${i}].name`, 200);
    version(p.version, `plugins[${i}].version`);
  });
  const paths = new Set();
  arr(m.files, 'files', LIMITS.entries).forEach((f, i) => {
    only(obj(f, `files[${i}]`), ['path', 'size', 'sha256'], `files[${i}]`);
    const kind = fileKind(f.path);
    if (kind === null || kind.kind === 'manifest' || paths.has(f.path)) wrong(`files[${i}].path`);
    paths.add(f.path);
    int(f.size, `files[${i}].size`);
    if (typeof f.sha256 !== 'string' || !SHA.test(f.sha256)) wrong(`files[${i}].sha256`);
  });
  const measured = new Set();
  arr(m.measured, 'measured', PAGES.length * WIDTHS.length).forEach((p, i) => {
    const at = `measured[${i}]`;
    only(obj(p, at), ['page', 'width', 'ok', 'reason', 'url'], at);
    oneOf(p.page, PAGES, `${at}.page`);
    oneOf(p.width, WIDTHS, `${at}.width`);
    if (measured.has(`${p.page}-${p.width}`)) wrong(at);
    measured.add(`${p.page}-${p.width}`);
    if (bool(p.ok, `${at}.ok`)) {
      if (own(p, 'reason')) wrong(`${at}.reason`);
    } else {
      oneOf(p.reason, MEASURE_REASONS, `${at}.reason`);
    }
    opt(p, 'url', (v) => url(v, `${at}.url`));
  });
  arr(m.warnings, 'warnings', 200).forEach((w, i) => {
    only(obj(w, `warnings[${i}]`), ['code', 'message'], `warnings[${i}]`);
    if (typeof w.code !== 'string' || !WARNING_CODE.test(w.code)) wrong(`warnings[${i}].code`);
    str(w.message, `warnings[${i}].message`, 1000);
  });
}

/**
 * manifest.json's bytes read: { ok: true, manifest } or { ok: false, code, why }. A format this does
 * not know is refused before anything else of it is looked at.
 */
export function readManifest(bytes) {
  if (!(bytes instanceof Uint8Array) || bytes.length > LIMITS.bytes.manifest) return refuseAgain('manifest', words('wp-export.manifest.too-large'));
  const parsed = parseJson(bytes, LIMITS.shape.manifest);
  if (!parsed.ok) return refuseAgain('manifest', words('wp-export.manifest.unread', { detail: parsed.what }));
  const m = parsed.value;
  if (!isObject(m) || !Number.isInteger(m.format)) return refuseAgain('manifest', words('wp-export.manifest.unread', { detail: 'format' }));
  if (m.format > FORMAT) return refuse('format-new', words('wp-export.manifest.newer', { version: m.format }));
  if (m.format !== FORMAT) return refuseAgain('format', words('wp-export.manifest.other', { version: m.format }));
  try {
    checkManifest(m);
  } catch (e) {
    if (!(e instanceof Wrong)) throw e;
    return refuseAgain('manifest', words('wp-export.manifest.wrong', { detail: e.where }));
  }
  return { ok: true, manifest: m };
}

// ------------------------------------------------------------ a measured page (§2.3)

const PAGE_KEYS = ['version', 'viewport', 'height', 'page', 'url', 'media', 'size', 'truncated', 'body'];
const NODE_KEYS = ['key', 'tag', 'id', 'cls', 'attrs', 'rect', 's', 'text', 'texts', 'marks', 'kids'];
const TAG = /^[a-z][a-z0-9-]{0,63}$/;
const KEY = /^0(?:\/(?:0|[1-9][0-9]{0,5}))*$/;
const STYLE_SET = new Set(STYLE_KEYS);
const ATTR_SET = new Set(ATTR_KEYS);

/** Whether a box's mark ("menu primary", "/menu") is one of the marks (MARKS). */
export function markOk(mark) {
  if (typeof mark !== 'string') return false;
  const m = MARK.exec(mark);
  if (m === null || !own(MARKS, m[2])) return false;
  const closing = m[1] === '/';
  const arg = m[3] !== undefined;
  return closing ? !arg : arg === MARKS[m[2]];
}

const coordinate = (v, where, min) => (typeof v === 'number' && Number.isFinite(v) && v >= min && v <= LIMITS.page.coordinate ? v : wrong(where));

function checkNode(n, where, depth) {
  const L = LIMITS.page;
  only(obj(n, where), NODE_KEYS, where);
  if (typeof n.key !== 'string' || n.key.length > 512 || !KEY.test(n.key)) wrong(`${where}.key`);
  if (typeof n.tag !== 'string' || !TAG.test(n.tag)) wrong(`${where}.tag`);
  opt(n, 'id', (v) => str(v, `${where}.id`, L.id));
  opt(n, 'cls', (v) => str(v, `${where}.cls`, L.cls));
  opt(n, 'attrs', (a) => {
    for (const [k, v] of Object.entries(obj(a, `${where}.attrs`))) {
      if (!ATTR_SET.has(k)) wrong(`${where}.attrs.${quoteKey(k)}`);
      str(v, `${where}.attrs.${k}`, L.value);
    }
    // A link of a scheme that runs is refused (the measuring never writes one); a picture is http(s).
    opt(a, 'href', (v) => link(v, `${where}.attrs.href`, L.value));
    opt(a, 'src', (v) => (/^https?:\/\//i.test(v) ? v : wrong(`${where}.attrs.src`)));
  });
  const r = only(obj(n.rect, `${where}.rect`), ['x', 'y', 'w', 'h'], `${where}.rect`);
  coordinate(r.x, `${where}.rect.x`, -L.coordinate);
  coordinate(r.y, `${where}.rect.y`, -L.coordinate);
  coordinate(r.w, `${where}.rect.w`, 0);
  coordinate(r.h, `${where}.rect.h`, 0);
  opt(n, 's', (s) => {
    for (const [k, v] of Object.entries(obj(s, `${where}.s`))) {
      if (!STYLE_SET.has(k)) wrong(`${where}.s.${quoteKey(k)}`);
      str(v, `${where}.s.${k}`, L.value);
    }
  });
  opt(n, 'text', (v) => str(v, `${where}.text`, L.text));
  const kids = own(n, 'kids') ? arr(n.kids, `${where}.kids`, L.elements) : [];
  // The own text in its places among the children (texts[].at, as marks), 500 characters in all.
  opt(n, 'texts', (texts) => {
    let last = 0;
    let total = 0;
    arr(texts, `${where}.texts`, kids.length + 1).forEach((t, i) => {
      only(obj(t, `${where}.texts[${i}]`), ['at', 'text'], `${where}.texts[${i}]`);
      last = int(t.at, `${where}.texts[${i}].at`, last, kids.length);
      if (str(t.text, `${where}.texts[${i}].text`, L.text) === '') wrong(`${where}.texts[${i}].text`);
      total += t.text.length;
    });
    if (total > L.text) wrong(`${where}.texts`);
  });
  opt(n, 'marks', (marks) => {
    let last = 0;
    arr(marks, `${where}.marks`, L.marks).forEach((m, i) => {
      only(obj(m, `${where}.marks[${i}]`), ['at', 'mark'], `${where}.marks[${i}]`);
      last = int(m.at, `${where}.marks[${i}].at`, last, kids.length);
      if (!markOk(m.mark)) wrong(`${where}.marks[${i}].mark`);
    });
  });
  if (depth > L.depth) wrong(words('wp-export.detail.depth', { where }));
  let index = -1;
  for (const k of kids) {
    // A child's key is its parent's and its own place among the parent's elements, in order.
    const key = isObject(k) && typeof k.key === 'string' ? k.key : '';
    if (!key.startsWith(`${n.key}/`)) wrong(`${where}.kids`);
    const place = Number(key.slice(n.key.length + 1));
    if (!(Number.isInteger(place) && place > index)) wrong(`${where}.kids`);
    index = place;
  }
  return kids;
}

/**
 * A measured page (a parsed box JSON, §2.3) checked: null when it is right, or where it is wrong.
 * expect: { page, width } from its file's name, which it must say too.
 */
export function pageProblem(box, expect = null) {
  const L = LIMITS.page;
  try {
    only(obj(box, 'page'), PAGE_KEYS, 'page');
    if (box.version !== 1) wrong('version');
    oneOf(box.viewport, WIDTHS, 'viewport');
    oneOf(box.page, PAGES, 'page');
    if (expect !== null && (box.page !== expect.page || box.viewport !== expect.width)) wrong('page');
    opt(box, 'height', (v) => int(v, 'height', 1, 100000));
    url(box.url, 'url');
    arr(box.media, 'media', L.media).forEach((m, i) => str(m, `media[${i}]`, L.mediaText));
    opt(box, 'size', (s) => {
      only(obj(s, 'size'), ['w', 'h'], 'size');
      coordinate(s.w, 'size.w', 0);
      coordinate(s.h, 'size.h', 0);
    });
    opt(box, 'truncated', (v) => bool(v, 'truncated'));
    if (box.body?.key !== '0') wrong('body.key');
    // Walked without recursion: [node, where, depth].
    const stack = [[box.body, 'body', 1]];
    let count = 0;
    let marks = 0;
    while (stack.length > 0) {
      const [n, where, depth] = stack.pop();
      if (++count > L.elements) wrong(words('wp-export.detail.elements'));
      const kids = checkNode(n, where, depth);
      marks += Array.isArray(n.marks) ? n.marks.length : 0;
      if (marks > L.marksPage) wrong(words('wp-export.detail.marks'));
      for (let i = kids.length - 1; i >= 0; i--) stack.push([kids[i], `${where}.kids[${i}]`, depth + 1]);
    }
  } catch (e) {
    if (!(e instanceof Wrong)) throw e;
    return e.where;
  }
  return null;
}

/** A box's style (one of STYLE_KEYS): its own, or the default left out (STYLE_DEFAULTS), or "". */
export function styleOf(node, key) {
  const s = isObject(node?.s) ? node.s : {};
  if (own(s, key)) return s[key];
  return STYLE_DEFAULTS[key] ?? '';
}

// ------------------------------------------------------------ the other files

const ID = (v, where) => int(v, where, 1);
const SLUG = /^[A-Za-z0-9_.:#-]{1,100}$/;
const slug = (v, where) => (typeof v === 'string' && SLUG.test(v) ? v : wrong(where));

// Each checks what readers rely on (the outside: versions, lists, ids, names) and lets the rest
// through as bounded JSON (the shape limits): keys it does not know are kept and not read.
const CHECKS = {
  links(d, ctx) {
    obj(d, 'links');
    if (d.version !== 1) wrong('version');
    url(d.base, 'base');
    // Where the categories' and the tags' addresses start (redirects.md §2.2; an export of an older plugin
    // has none, and a site without pretty addresses null): each a path from the home address (homePath).
    opt(d, 'terms', (t) => {
      obj(t, 'terms');
      for (const k of ['category', 'tag']) opt(t, k, (v) => (homePath(v) ? v : wrong(`terms.${k}`)));
    });
    const ids = new Set();
    arr(d.items, 'items').forEach((it, i) => {
      const at = `items[${i}]`;
      obj(it, at);
      if (ids.has(ID(it.id, `${at}.id`))) wrong(`${at}.id`);
      ids.add(it.id);
      if (typeof it.type !== 'string' || !/^[a-z0-9_-]{1,20}$/.test(it.type)) wrong(`${at}.type`);
      str(it.status, `${at}.status`, 20);
      str(it.guid, `${at}.guid`, 2048);
      urlOrEmpty(it.link, `${at}.link`);
      str(it.date, `${at}.date`, 19);
      str(it.name, `${at}.name`, 400);
      int(it.parent, `${at}.parent`);
      int(it.file, `${at}.file`, 1, ctx.wxrFiles);
    });
  },
  site(d) {
    obj(d, 'site');
    if (d.version !== 1) wrong('version');
    str(d.name, 'name', 1000);
    str(d.tagline, 'tagline', 1000);
    url(d.home, 'home');
    url(d.siteurl, 'siteurl');
    const front = obj(d.front, 'front');
    oneOf(front.show, ['posts', 'page'], 'front.show');
    for (const k of ['page', 'posts']) opt(front, k, (p) => ID(obj(p, `front.${k}`).id, `front.${k}.id`));
    int(d.postsPerPage, 'postsPerPage', 0, 10000);
    opt(d, 'logo', (l) => url(obj(l, 'logo').url, 'logo.url'));
    opt(d, 'icon', (l) => url(obj(l, 'icon').url, 'icon.url'));
    const theme = obj(d.theme, 'theme');
    str(theme.name, 'theme.name', 200);
    str(theme.stylesheet, 'theme.stylesheet', 200);
    bool(theme.block, 'theme.block');
    opt(d, 'mods', (v) => obj(v, 'mods'));
    opt(d, 'customCss', (v) => str(v, 'customCss', LIMITS.shape.site.string));
    const pages = obj(d.pages, 'pages');
    for (const k of Object.keys(pages)) {
      oneOf(k, PAGES, `pages.${k}`);
      opt(pages, k, (p) => {
        obj(p, `pages.${k}`);
        url(p.url, `pages.${k}.url`);
        str(p.title, `pages.${k}.title`, 1000);
        int(p.id, `pages.${k}.id`);
      });
    }
    // Whether the site let search engines in (wp-plugin-data.md §10.1, the review of #253 I1): 0 or 1
    // only; an export of an older plugin has none (read as before).
    opt(d, 'blogPublic', (v) => oneOf(v, [0, 1], 'blogPublic'));
    // The post types registered (wp-plugin-data.md §10.1; an export of an older plugin has none): each
    // name once, its label, whether it has a list, the list's path or null.
    opt(d, 'postTypes', (v) => {
      const names = new Set();
      arr(v, 'postTypes', LIMITS.postTypes).forEach((t, i) => {
        const at = `postTypes[${i}]`;
        obj(t, at);
        if (typeof t.name !== 'string' || !/^[a-z0-9_-]{1,20}$/.test(t.name) || names.has(t.name)) wrong(`${at}.name`);
        names.add(t.name);
        str(t.label, `${at}.label`, 1000);
        bool(t.hasArchive, `${at}.hasArchive`);
        // A path from the home address (homePath), or null.
        if (t.archive !== null && !homePath(t.archive)) wrong(`${at}.archive`);
      });
    });
  },
  menus(d) {
    obj(d, 'menus');
    if (d.version !== 1) wrong('version');
    const menuIds = new Set();
    arr(d.menus, 'menus').forEach((m, i) => {
      const at = `menus[${i}]`;
      obj(m, at);
      if (menuIds.has(ID(m.id, `${at}.id`))) wrong(`${at}.id`);
      menuIds.add(m.id);
      str(m.name, `${at}.name`, 1000);
      const items = new Map();
      arr(m.items, `${at}.items`).forEach((it, j) => {
        const where = `${at}.items[${j}]`;
        obj(it, where);
        if (items.has(ID(it.id, `${where}.id`))) wrong(`${where}.id`);
        items.set(it.id, int(it.parent, `${where}.parent`));
        int(it.order, `${where}.order`);
        str(it.title, `${where}.title`, 1000);
        link(it.url, `${where}.url`);
        str(it.type, `${where}.type`, 100);
      });
      // Every parent is an item of the same menu, and following parents ends at the top.
      for (const [id, parent] of items) {
        let p = parent;
        let steps = 0;
        while (p !== 0) {
          if (!items.has(p) || ++steps > items.size || p === id) wrong(words('wp-export.detail.parent', { where: `${at}.items`, id }));
          p = items.get(p);
        }
      }
    });
    arr(d.locations, 'locations').forEach((l, i) => {
      obj(l, `locations[${i}]`);
      slug(l.location, `locations[${i}].location`);
      str(l.label, `locations[${i}].label`, 1000);
      opt(l, 'menu', (id) => (menuIds.has(id) ? id : wrong(`locations[${i}].menu`)));
    });
  },
  widgets(d) {
    obj(d, 'widgets');
    if (d.version !== 1) wrong('version');
    const seen = new Set();
    arr(d.areas, 'areas').forEach((a, i) => {
      const at = `areas[${i}]`;
      obj(a, at);
      slug(a.id, `${at}.id`);
      str(a.name, `${at}.name`, 1000);
      arr(a.widgets, `${at}.widgets`).forEach((w, j) => {
        const where = `${at}.widgets[${j}]`;
        obj(w, where);
        if (seen.has(slug(w.id, `${where}.id`))) wrong(`${where}.id`);
        seen.add(w.id);
        str(w.type, `${where}.type`, 100);
        str(w.name, `${where}.name`, 1000);
        if (w.mark !== `widget ${w.id}`) wrong(`${where}.mark`);
        opt(w, 'settings', (v) => obj(v, `${where}.settings`));
      });
    });
    int(d.inactive, 'inactive');
  },
  yoast(d) {
    obj(d, 'yoast');
    if (d.version !== 1) wrong('version');
    version(d.plugin, 'plugin');
    obj(d.titles, 'titles');
    const ids = new Set();
    arr(d.posts, 'posts').forEach((p, i) => {
      const at = `posts[${i}]`;
      obj(p, at);
      if (ids.has(ID(p.id, `${at}.id`))) wrong(`${at}.id`);
      ids.add(p.id);
      str(p.title, `${at}.title`, 10000);
      str(p.description, `${at}.description`, 10000);
      bool(p.noindex, `${at}.noindex`);
    });
  },
  // All in One SEO's values as it writes them (wp-plugin-data.md §10.3): yoast.json's posts, each with
  // its canonical address ('' or http(s), as a link is read), and how many could not be read.
  aioseo(d) {
    obj(d, 'aioseo');
    if (d.version !== 1) wrong('version');
    version(d.plugin, 'plugin');
    const ids = new Set();
    arr(d.posts, 'posts').forEach((p, i) => {
      const at = `posts[${i}]`;
      obj(p, at);
      if (ids.has(ID(p.id, `${at}.id`))) wrong(`${at}.id`);
      ids.add(p.id);
      if (typeof p.type !== 'string' || !/^[a-z0-9_-]{0,20}$/.test(p.type)) wrong(`${at}.type`);
      str(p.title, `${at}.title`, 10000);
      str(p.description, `${at}.description`, 10000);
      bool(p.noindex, `${at}.noindex`);
      if (p.canonical !== '' && /[\u0000-\u001f\u007f]/.test(url(p.canonical, `${at}.canonical`))) wrong(`${at}.canonical`);
    });
    int(d.unread, 'unread');
  },
  cf7(d) {
    obj(d, 'cf7');
    if (d.version !== 1) wrong('version');
    version(d.plugin, 'plugin');
    const ids = new Set();
    arr(d.forms, 'forms').forEach((f, i) => {
      const at = `forms[${i}]`;
      obj(f, at);
      if (ids.has(ID(f.id, `${at}.id`))) wrong(`${at}.id`);
      ids.add(f.id);
      str(f.title, `${at}.title`, 1000);
      str(f.shortcode, `${at}.shortcode`, 2000);
      const props = obj(f.properties, `${at}.properties`);
      opt(props, 'form', (v) => str(v, `${at}.properties.form`, LIMITS.shape.cf7.string));
      for (const k of ['mail', 'mail_2']) opt(props, k, (v) => obj(v, `${at}.properties.${k}`));
      opt(props, 'messages', (v) => {
        for (const [k, s] of Object.entries(obj(v, `${at}.properties.messages`))) str(s, `${at}.properties.messages.${quoteKey(k)}`, 10000);
      });
    });
  },
  acf(d) {
    obj(d, 'acf');
    if (d.version !== 1) wrong('version');
    version(d.plugin, 'plugin');
    const keys = new Set();
    const fields = (list, where, depth) => {
      if (depth > LIMITS.acfNesting) wrong(where);
      arr(list, where).forEach((f, i) => {
        const at = `${where}[${i}]`;
        obj(f, at);
        if (keys.has(str(f.key, `${at}.key`, 100)) || f.key === '') wrong(`${at}.key`);
        keys.add(f.key);
        str(f.name, `${at}.name`, 200);
        str(f.label, `${at}.label`, 1000);
        str(f.type, `${at}.type`, 64);
        opt(f, 'sub_fields', (v) => fields(v, `${at}.sub_fields`, depth + 1));
        opt(f, 'layouts', (v) => {
          const layouts = Array.isArray(v) ? v : Object.values(obj(v, `${at}.layouts`));
          layouts.forEach((l, j) => opt(obj(l, `${at}.layouts[${j}]`), 'sub_fields', (s) => fields(s, `${at}.layouts[${j}].sub_fields`, depth + 1)));
        });
      });
    };
    arr(d.groups, 'groups').forEach((g, i) => {
      const at = `groups[${i}]`;
      obj(g, at);
      if (keys.has(str(g.key, `${at}.key`, 100)) || g.key === '') wrong(`${at}.key`);
      keys.add(g.key);
      str(g.title, `${at}.title`, 1000);
      fields(g.fields, `${at}.fields`, 1);
      opt(g, 'location', (v) => arr(v, `${at}.location`));
    });
    for (const k of ['postTypes', 'taxonomies']) opt(d, k, (v) => arr(v, k).forEach((x, i) => obj(x, `${k}[${i}]`)));
  },
};

/**
 * One JSON file of the export read (its bytes and its name's kind, fileKind): { ok: true, value } or
 * { ok: false, code, why }. ctx: { wxrFiles } (how many WXR files the export has).
 */
export function readFile(name, bytes, ctx = { wxrFiles: LIMITS.wxrFiles }) {
  const kind = fileKind(name);
  const shown = shownName(name);
  if (kind === null || kind.kind === 'wxr' || kind.kind === 'manifest') return refuse('name', words('wp-export.file.unknown', { file: shown }));
  const k = kind.kind;
  if (!(bytes instanceof Uint8Array) || bytes.length > LIMITS.bytes[k]) return refuse('too-large', words('wp-export.file.too-large', { file: shown }));
  const parsed = parseJson(bytes, k === 'page' ? null : LIMITS.shape[k]);
  if (!parsed.ok) return refuse(parsed.code, words('wp-export.file.unread', { file: shown, detail: parsed.what }));
  if (k === 'page') {
    const where = pageProblem(parsed.value, kind);
    return where === null ? { ok: true, value: parsed.value } : refuse('page', words('wp-export.file.wrong', { file: shown, detail: where }));
  }
  try {
    CHECKS[k](parsed.value, ctx);
  } catch (e) {
    if (!(e instanceof Wrong)) throw e;
    return refuse('content', words('wp-export.file.wrong', { file: shown, detail: e.where }));
  }
  return { ok: true, value: parsed.value };
}

// ------------------------------------------------------------ the whole export

const REQUIRED = ['content/links.json', 'site/site.json', 'site/menus.json', 'site/widgets.json'];

/**
 * The export's files taken out of the zip (a Map of name → Uint8Array, the folders left out) checked
 * against each other and the manifest, and each JSON file read. entries (optional): the zip's central
 * directory as checkEntries takes it, when the files came from a zip.
 *
 * { ok: false, code, why } when the export is refused whole; else { ok: true, manifest, wxr (the WXR
 * files' names in order), links, site, menus, widgets, pages ({ "front-1280": box, … }), plugins
 * ({ yoast, cf7, acf }), refused ([{ name, code, why }]: the JSON files not read) }. A file not read
 * is null in its place.
 * onProgress (optional): called with how far the check is, from 0 to 1, as each file is hashed and
 * read (by their bytes), for the screen's progress (classic-theme-import.md §3.8, B15).
 */
export function checkExport(files, { entries = null, zipBytes = 0, onProgress = null } = {}) {
  if (!(files instanceof Map)) return refuseAgain('not-zip', words('wp-export.zip.format'));
  const listed = checkEntries(entries ?? [...files].map(([name, bytes]) => ({ name, size: bytes?.length ?? -1 })), zipBytes);
  if (!listed.ok) return listed;
  for (const name of files.keys()) {
    if (FOLDERS.includes(name)) continue;
    if (!listed.files.includes(name)) return refuseAgain('unlisted', words('wp-export.zip.not-listed', { file: shownName(name) }));
  }
  if (!files.has('manifest.json')) return refuse('no-manifest', words('wp-export.manifest.missing'));
  const read = readManifest(files.get('manifest.json'));
  if (!read.ok) return read;
  const { manifest } = read;

  // How far the check is, by bytes: each file hashed, then each but the WXR files read.
  const sizeOf = (f) => files.get(f.path)?.length ?? 0;
  const all = manifest.files.reduce((n, f) => n + sizeOf(f) * (fileKind(f.path).kind === 'wxr' ? 1 : 2), 0) || 1;
  let done = 0;
  const step = (bytes) => {
    done += bytes?.length ?? 0;
    if (typeof onProgress === 'function') onProgress(Math.min(1, done / all));
  };

  // Every file is the one the manifest lists, and the manifest lists every file.
  const byPath = new Map(manifest.files.map((f) => [f.path, f]));
  for (const name of listed.files) {
    if (name === 'manifest.json') continue;
    if (!byPath.has(name)) return refuseAgain('unlisted', words('wp-export.manifest.not-listed', { file: shownName(name) }));
  }
  for (const f of manifest.files) {
    const bytes = files.get(f.path);
    const shown = shownName(f.path);
    if (bytes === undefined) return refuseAgain('missing', words('wp-export.manifest.no-file', { file: shown }));
    if (bytes.length !== f.size) return refuseAgain('size', words('wp-export.manifest.size', { file: shown }));
    if (sha256(bytes) !== f.sha256) return refuseAgain('sha256', words('wp-export.manifest.hash', { file: shown }));
    step(bytes);
  }

  // The files that are always there: the WXR files numbered from 001 with no gap, and the site's.
  const wxr = listed.files.filter((n) => fileKind(n).kind === 'wxr').sort();
  if (wxr.length === 0) return refuseAgain('required', words('wp-export.zip.no-wxr'));
  if (wxr.some((n, i) => fileKind(n).number !== i + 1)) return refuseAgain('required', words('wp-export.zip.wxr-gap'));
  for (const name of REQUIRED) {
    if (!files.has(name)) return refuseAgain('required', words('wp-export.zip.no-file', { file: name }));
  }
  // A page is there when, and only when, the manifest says it was measured.
  for (const p of manifest.measured) {
    if (p.ok !== files.has(`pages/${p.page}-${p.width}.json`)) return refuseAgain('measured', words('wp-export.zip.measured'));
  }
  for (const name of listed.files) {
    const kind = fileKind(name);
    if (kind.kind === 'page' && !manifest.measured.some((p) => p.page === kind.page && p.width === kind.width)) {
      return refuseAgain('measured', words('wp-export.zip.measured'));
    }
  }

  const out = { ok: true, manifest, wxr, links: null, site: null, menus: null, widgets: null, pages: {}, plugins: { yoast: null, aioseo: null, cf7: null, acf: null }, refused: [] };
  const ctx = { wxrFiles: wxr.length };
  for (const name of listed.files) {
    const kind = fileKind(name);
    if (kind.kind === 'manifest' || kind.kind === 'wxr') continue;
    const r = readFile(name, files.get(name), ctx);
    step(files.get(name));
    if (!r.ok) {
      out.refused.push({ name, code: r.code, why: r.why });
      continue;
    }
    if (kind.kind === 'page') out.pages[`${kind.page}-${kind.width}`] = r.value;
    else if (PLUGINS.includes(kind.kind)) out.plugins[kind.kind] = r.value;
    else out[kind.kind] = r.value;
  }
  if (typeof onProgress === 'function') onProgress(1);
  return out;
}
