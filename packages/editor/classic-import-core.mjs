// The migration plugin's zip on the screen 「WordPress からインポート」 (docs/design/classic-theme-import.md
// §2.7, §3.5, E3a and E3b of §7), without the DOM: the zip opened in the browser (nothing of it sent as
// it is), checked (wp-export-core.mjs), the classic theme's look inferred (classic-theme-core.mjs), and
// what the screen shows and sends made of it — each WXR file's request to the import as it is (with the
// table of addresses and Yoast SEO's data), the report by area, the pictures, the pages' outlines, the
// drafts of the header, the footer, the layouts and their sidebars, and what is written and confirmed.
//
// The zip is the user's file and not trusted (§1.4.7, "E3a の決まり"): only its central directory's
// entries are used; each local header must say the same name, method and encryption (and, without a
// data descriptor, the same sizes); a file is taken out to its declared size and no further, and
// refused when it comes out larger or smaller; the bytes taken out, not the declared sizes, go to
// checkExport. No ZIP64, no file spread over disks, no file whose data overlaps another's or the
// directory. Reading is through read(start, end) → Uint8Array, so that a File is read a slice at a
// time on the page and a Buffer in the tests.

import { formsBytes, mentionsCf7 } from './cf7-import-core.mjs';
import { inferClassicTheme, plainLabel } from './classic-theme-core.mjs';
import { previewFailed } from './preview-core.mjs';
import { checkEntries, checkExport, LIMITS, shownName } from './wp-export-core.mjs';

// The previews' frame and document, shared with the block theme's (preview-core.mjs).
export { PREVIEW_CSP, PREVIEW_SANDBOX, previewDocument } from './preview-core.mjs';

const AGAIN = '移行用プラグインでもう一度エクスポートし、作成された zip を選択してください。';
const refuse = (code, why) => ({ ok: false, code, why });
const notZip = () => refuse('not-zip', `zip の形式ではありません。${AGAIN}`);

// ------------------------------------------------------------ the zip

const SIG = { eocd: 0x06054b50, central: 0x02014b50, local: 0x04034b50, zip64: 0x06064b50, zip64Locator: 0x07064b50 };
// The end of central directory record and the longest comment after it.
const EOCD = 22;
const TAIL = EOCD + 0xffff;
// The directory read at most: the entries allowed, each with a name and an extra field.
const MAX_DIRECTORY = LIMITS.entries * (46 + 1024);

const u16 = (b, i) => b[i] | (b[i + 1] << 8);
const u32 = (b, i) => (b[i] | (b[i + 1] << 8) | (b[i + 2] << 16) | (b[i + 3] << 24)) >>> 0;

let crcTable = null;
/** The CRC-32 of bytes, as a zip keeps it. */
export function crc32(bytes) {
  if (crcTable === null) {
    crcTable = new Uint32Array(256);
    for (let n = 0; n < 256; n++) {
      let c = n;
      for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
      crcTable[n] = c >>> 0;
    }
  }
  let c = 0xffffffff;
  for (let i = 0; i < bytes.length; i++) c = crcTable[(c ^ bytes[i]) & 0xff] ^ (c >>> 8);
  return (c ^ 0xffffffff) >>> 0;
}

/**
 * The zip's entries as its central directory says them ([{ name, size, compressedSize, method,
 * encrypted, flags, crc, local, nameBytes }]), or a refusal. read(start, end) gives bytes; size is the
 * zip's. Nothing of a file's data is read here.
 */
export async function readDirectory(read, size) {
  if (!(Number.isInteger(size) && size >= EOCD)) return notZip();
  if (size > LIMITS.zipBytes) return refuse('zip-too-large', 'zip が大きすぎます（1 GB まで）。');
  const from = Math.max(0, size - TAIL);
  const tail = await read(from, size);
  let at = -1;
  for (let i = tail.length - EOCD; i >= 0; i--) {
    if (u32(tail, i) === SIG.eocd && i + EOCD + u16(tail, i + 20) === tail.length) {
      at = i;
      break;
    }
  }
  if (at < 0) return notZip();
  if (at >= 20 && u32(tail, at - 20) === SIG.zip64Locator) return refuse('zip64', `この zip は読めない形式（ZIP64）です。${AGAIN}`);
  const disk = u16(tail, at + 4);
  const cdDisk = u16(tail, at + 6);
  const onDisk = u16(tail, at + 8);
  const count = u16(tail, at + 10);
  const cdSize = u32(tail, at + 12);
  const cdOffset = u32(tail, at + 16);
  if (count === 0xffff || cdSize === 0xffffffff || cdOffset === 0xffffffff) return refuse('zip64', `この zip は読めない形式（ZIP64）です。${AGAIN}`);
  if (disk !== 0 || cdDisk !== 0 || onDisk !== count) return refuse('disks', `複数のファイルに分けた zip は読めません。${AGAIN}`);
  if (count > LIMITS.entries) return refuse('too-many-files', `zip の中のファイルが多すぎます（${LIMITS.entries} 個まで）。`);
  const eocdAt = from + at;
  if (cdOffset + cdSize !== eocdAt || cdSize > MAX_DIRECTORY) return notZip();
  const cd = await read(cdOffset, eocdAt);
  if (cd.length !== cdSize) return notZip();
  const names = new TextDecoder('utf-8', { fatal: false });
  const entries = [];
  let p = 0;
  for (let n = 0; n < count; n++) {
    if (p + 46 > cd.length || u32(cd, p) !== SIG.central) return notZip();
    const nameLength = u16(cd, p + 28);
    const extraLength = u16(cd, p + 30);
    const commentLength = u16(cd, p + 32);
    const end = p + 46 + nameLength + extraLength + commentLength;
    if (end > cd.length) return notZip();
    const compressedSize = u32(cd, p + 20);
    const fileSize = u32(cd, p + 24);
    const local = u32(cd, p + 42);
    if (compressedSize === 0xffffffff || fileSize === 0xffffffff || local === 0xffffffff) return refuse('zip64', `この zip は読めない形式（ZIP64）です。${AGAIN}`);
    if (u16(cd, p + 34) !== 0) return refuse('disks', `複数のファイルに分けた zip は読めません。${AGAIN}`);
    const flags = u16(cd, p + 8);
    const nameBytes = cd.slice(p + 46, p + 46 + nameLength);
    entries.push({
      name: names.decode(nameBytes), size: fileSize, compressedSize, method: u16(cd, p + 10), encrypted: (flags & 1) === 1,
      flags, crc: u32(cd, p + 16), local, nameBytes,
    });
    p = end;
  }
  if (p !== cd.length) return notZip();
  return { ok: true, entries, directory: cdOffset };
}

const sameBytes = (a, b) => a.length === b.length && a.every((x, i) => x === b[i]);

/**
 * Where an entry's data is, by its local header, which must say what the central directory says:
 * { ok: true, start, end } or a refusal. The sizes are the central directory's; the local header's
 * are compared only when the entry has no data descriptor (where they are 0).
 */
export async function locate(read, entry, directory) {
  const shown = shownName(entry.name);
  const broken = refuse('local', `zip の中のファイル（${shown}）の情報が一致しません。zip が壊れている可能性があります。${AGAIN}`);
  if (entry.local + 30 > directory) return broken;
  const head = await read(entry.local, entry.local + 30);
  if (head.length !== 30 || u32(head, 0) !== SIG.local) return broken;
  const flags = u16(head, 6);
  const nameLength = u16(head, 26);
  const extraLength = u16(head, 28);
  if (u16(head, 8) !== entry.method || (flags & 1) !== (entry.flags & 1) || (flags & 8) !== (entry.flags & 8)) return broken;
  if ((flags & 8) === 0 && (u32(head, 14) !== entry.crc || u32(head, 18) !== entry.compressedSize || u32(head, 22) !== entry.size)) return broken;
  const start = entry.local + 30 + nameLength + extraLength;
  const end = start + entry.compressedSize;
  if (end > directory) return broken;
  const name = await read(entry.local + 30, entry.local + 30 + nameLength);
  if (!sameBytes(name, entry.nameBytes)) return broken;
  return { ok: true, start, end };
}

/**
 * Raw deflate data inflated to at most `limit` bytes: { ok: true, bytes } (fewer when the data ends
 * first), { ok: false, code: 'over' } once more would come out (stopped there), or { ok: false, code:
 * 'broken' }. Uses the platform's DecompressionStream (the browsers', and Node's in the tests).
 */
export async function inflateRaw(data, limit) {
  if (typeof DecompressionStream !== 'function') return { ok: false, code: 'no-stream' };
  let stream;
  try {
    stream = new DecompressionStream('deflate-raw');
  } catch {
    return { ok: false, code: 'no-stream' };
  }
  const writer = stream.writable.getWriter();
  const reader = stream.readable.getReader();
  const writing = writer.write(data).then(() => writer.close()).catch(() => {});
  const out = new Uint8Array(limit);
  let n = 0;
  try {
    for (;;) {
      const { done, value } = await reader.read();
      if (done) break;
      if (n + value.length > limit) {
        await reader.cancel().catch(() => {});
        await writing;
        return { ok: false, code: 'over' };
      }
      out.set(value, n);
      n += value.length;
    }
  } catch {
    await writing;
    return { ok: false, code: 'broken' };
  }
  await writing;
  return { ok: true, bytes: n === limit ? out : out.slice(0, n) };
}

/**
 * One file taken out of the zip, to its declared size and no further: { ok: true, bytes } or a
 * refusal. A stored file is its data; a deflated one is inflated (inflate(data, limit), inflateRaw by
 * default); either must come out at exactly its declared size and CRC-32.
 */
export async function extract(read, entry, place, inflate = inflateRaw) {
  const shown = shownName(entry.name);
  // Deflate makes data a little larger at worst: more than that is no deflate of this size.
  if (entry.method === 0 ? entry.compressedSize !== entry.size : entry.compressedSize > entry.size + Math.ceil(entry.size / 100) + 1024) {
    return refuse('local', `zip の中のファイル（${shown}）の情報が一致しません。zip が壊れている可能性があります。${AGAIN}`);
  }
  const data = await read(place.start, place.end);
  if (data.length !== entry.compressedSize) return notZip();
  let bytes = data;
  if (entry.method === 8) {
    const got = await inflate(data, entry.size);
    if (!got.ok && got.code === 'no-stream') return refuse('no-stream', 'このブラウザでは zip を開けません。最新の Chrome・Edge・Firefox・Safari で開いてください。');
    if (!got.ok && got.code === 'over') return refuse('over', `zip の中のファイル（${shown}）は、目録の大きさより大きく展開されるため、読み込みを止めました。${AGAIN}`);
    if (!got.ok) return refuse('broken', `zip の中のファイル（${shown}）を展開できません。zip が壊れている可能性があります。${AGAIN}`);
    bytes = got.bytes;
  }
  if (bytes.length !== entry.size || crc32(bytes) !== entry.crc) return refuse('size', `zip の中のファイル（${shown}）の内容が一致しません。zip が壊れている可能性があります。${AGAIN}`);
  return { ok: true, bytes };
}

/**
 * The migration plugin's zip opened and checked: its central directory, checkEntries (names, declared
 * sizes, ratios), each file taken out to its declared size, then checkExport with the bytes taken out.
 * checkExport's answer ({ ok: false, code, why } or { ok: true, manifest, wxr, … }) with `files` (the
 * Map of the bytes taken out, the WXR files' among them); onProgress(done, total) as files come out,
 * onCheck(fraction) as checkExport goes (its onProgress, 0 to 1).
 */
export async function openExport(read, size, { inflate = inflateRaw, onProgress = null, onCheck = null } = {}) {
  const dir = await readDirectory(read, size);
  if (!dir.ok) return dir;
  const listed = checkEntries(dir.entries.map((e) => ({ name: e.name, size: e.size, compressedSize: e.compressedSize, method: e.method, encrypted: e.encrypted })), size);
  if (!listed.ok) return listed;
  // The data of no two files, nor of a file and the directory, overlap (a file read twice is a bomb).
  const places = [];
  for (const e of dir.entries) {
    if (!listed.files.includes(e.name)) continue;
    const place = await locate(read, e, dir.directory);
    if (!place.ok) return place;
    places.push({ e, place });
  }
  const sorted = [...places].sort((a, b) => a.e.local - b.e.local);
  for (let i = 1; i < sorted.length; i++) {
    if (sorted[i].e.local < sorted[i - 1].place.end) return refuse('local', `zip の中のファイルが重なっています。zip が壊れている可能性があります。${AGAIN}`);
  }
  const files = new Map();
  let done = 0;
  for (const { e, place } of places) {
    const got = await extract(read, e, place, inflate);
    if (!got.ok) return got;
    files.set(e.name, got.bytes);
    onProgress?.(++done, places.length);
  }
  const entries = dir.entries.map((e) => ({ name: e.name, size: e.size, compressedSize: e.compressedSize, method: e.method, encrypted: e.encrypted }));
  const checked = checkExport(files, { entries, zipBytes: size, onProgress: onCheck });
  if (!checked.ok) return checked;
  // Only the WXR files' bytes are kept (sent to the import); the rest is read already (the review of E3a, L2).
  return { ...checked, files: new Map(checked.wxr.map((name) => [name, files.get(name)])) };
}

// ------------------------------------------------------------ the posts and pages (the WXR files)

const jsonBytes = (v) => (v === null || v === undefined ? 0 : new TextEncoder().encode(JSON.stringify(v)).length);

/**
 * What is sent to the import for each WXR file of a checked export (classic-theme-import.md §2.7: the
 * import as it is, one file after another, each with the table of addresses, §7 D0, and Yoast SEO's
 * data, D1, and All in One SEO's, wp-plugin-data.md §10.3): { items: [{ name, bytes, forms }], extras:
 * { links, yoast, aioseo }, extraBytes, tooLarge: [names] }.
 * `forms` (wp-plugin-data.md D2c): Contact Form 7's forms as toImport makes them, sent only with the
 * files that name Contact Form 7 (mentionsCf7; null for the others). `acf` (D3c): the bytes of the
 * "acf" sent with every file (acf-import-core.mjs acfBytes; 0 without ACF). `limit` is the server's
 * (GET /api/import's limits.bytes), counted as it counts them: the file and what goes with it.
 * `pageWidth` (B14, classic-theme-import.md §3.7.7): the fixed pages' sections' width the theme's
 * measured pages say (classic-theme-core.mjs's pageWidth: "narrow", or null for normal), sent with each.
 */
export function wxrSends(checked, limit, forms = null, acf = 0, pageWidth = null) {
  // Whether the site let search engines in (site.json's blogPublic, the review of #253 I1): 0 or 1 when
  // the export says it, else none (an older export, as before).
  const blogPublic = checked.site?.blogPublic === 0 || checked.site?.blogPublic === 1 ? checked.site.blogPublic : null;
  const extras = { links: checked.links ?? null, yoast: checked.plugins?.yoast ?? null, aioseo: checked.plugins?.aioseo ?? null, pageWidth: pageWidth === 'narrow' ? 'narrow' : null, blogPublic };
  const extraBytes = jsonBytes(extras.links) + jsonBytes(extras.yoast) + jsonBytes(extras.aioseo) + (extras.pageWidth ? jsonBytes(extras.pageWidth) : 0) + (blogPublic === null ? 0 : 1);
  const sent = forms && forms.length > 0 ? forms : null;
  const items = (checked.wxr ?? []).map((name) => {
    const bytes = checked.files.get(name);
    return { name, bytes, forms: sent !== null && mentionsCf7(bytes) ? sent : null };
  });
  return { items, extras, extraBytes, tooLarge: tooLargeOf(items, extraBytes, limit, acf) };
}

/** The files too large with what goes with each (`acf`: the bytes of the "acf" sent with every file). */
export const tooLargeOf = (items, extraBytes, limit, acf = 0) => (Number.isFinite(limit) ? items.filter((i) => i.bytes.length + extraBytes + formsBytes(i.forms) + acf > limit).map((i) => i.name) : []);

/** The WXR files checked before the import at most (each is sent once to check, and again to import). */
export const CHECK_FILES = 20;

/** The WXR files checked before the import (the first CHECK_FILES), and how many are not. */
export const checkedItems = (sends) => ({ check: sends.items.slice(0, CHECK_FILES), rest: Math.max(0, sends.items.length - CHECK_FILES) });

/** What the check says of the files it did not check. */
export const restWords = (rest) => `ファイルが多いため、${CHECK_FILES + 1} 個目からの ${rest} 個は、事前チェックを省きました。インポートのときに作成します。`;

/**
 * The body of POST /api/import for one WXR file of the zip (its data in base64), with the forms when it
 * names them, ACF's "acf" when there is one (acf-import-core.mjs: acfEmpty at the first check) and All
 * in One SEO's data only when the export has it, the fixed pages' width only when it is not normal (B14).
 */
export const wxrBody = (zipName, item, data, extras, dryRun, acf = null) => ({ name: `${zipName} / ${item.name}`, data, dryRun, links: extras.links, yoast: extras.yoast, ...(extras.aioseo ? { aioseo: extras.aioseo } : {}), ...(extras.pageWidth ? { pageWidth: extras.pageWidth } : {}), ...(item.forms ? { forms: item.forms } : {}), ...(acf ? { acf } : {}), ...(extras.blogPublic === 0 || extras.blogPublic === 1 ? { blogPublic: extras.blogPublic } : {}) });

/**
 * The WXR files' checks (or imports) taken together: how many posts and pages are made, whether there
 * is anything to make, and whether the import makes the site's top page (WordPress's front page
 * becomes it where the site has none yet, wp-import.md §2.2).
 */
export function contentTotals(reports) {
  const t = { create: 0, posts: 0, pages: 0, exists: 0, skip: 0, images: 0, notes: 0, top: false };
  for (const r of reports) {
    const c = r?.counts ?? {};
    t.create += c.create ?? 0;
    t.posts += c.createPosts ?? 0;
    t.pages += c.createPages ?? 0;
    t.exists += c.exists ?? 0;
    t.skip += c.skip ?? 0;
    t.images += c.images ?? 0;
    t.notes += c.notes ?? 0;
    if ((r?.items ?? []).some((i) => i.id === 'top' && i.action === 'create')) t.top = true;
  }
  return t;
}

/** Why the posts and pages cannot be imported from this screen (a file too large), or null. */
export function tooLargeWords(sends, limit, sizeLabel) {
  if (sends.tooLarge.length === 0) return null;
  return `${sends.tooLarge.join('・')} は、アドレスの対応表・SEO プラグインのデータと合わせると大きすぎるため、画面からはインポートできません（このサーバーでは ${sizeLabel(limit)} まで）。記事とページは、サーバー管理者がコマンドラインでインポートできます（詳細: --import-wxr --links --yoast --aioseo）。`;
}

// ------------------------------------------------------------ the theme's look

/** The areas of the report in the order the screen lists them, in its words. */
export const REPORT_AREAS = [
  ['page', '測ったページ'], ['header', 'ヘッダー'], ['footer', 'フッター'], ['theme', '色とスタイル'],
  ['sidebar', 'サイドバー'], ['layout-post', '記事のレイアウト'], ['layout-posts', '記事一覧のレイアウト'], ['layout-page', 'ページのレイアウト'], ['layout-front', 'トップページのレイアウト'],
  ['top', 'トップページの本文'],
];
/**
 * The areas whose conversion is not written (E3b, §2.9.6 の 1): the top page's body made from the
 * measured page. The top page's layout is written, and its body is WordPress's front page's (the import
 * of the posts and pages).
 */
export const UNUSED_AREAS = new Set(['top']);
/** A report line's kind, as a short tag. */
export const KIND_WORDS = { skip: '未変換', guess: '推定', round: '近い値', choose: '要確認' };
/** The pages measured, in the screen's words. */
export const PAGE_WORDS = { front: 'トップページ', single: '記事', page: '固定ページ', list: '記事一覧' };
/** Why a page was not measured (manifest.json's measured[].reason). */
const UNMEASURED = {
  'no-page': 'WordPress に該当するページがありませんでした',
  skipped: '測らない設定でエクスポートしました',
  'frame-refused': 'サイトがページを枠の中で開くことを断りました',
  timeout: '時間内に読み込めませんでした',
  'too-large': '測った結果が大きすぎました',
  error: '測る途中でエラーが起きました',
};
const PAGE_KINDS = ['front', 'single', 'page', 'list'];

/**
 * A sidebar's name to show, as the server takes an import's (Api::partLabelValid): one line, 40
 * characters at most, nothing that turns or hides the words around it, and none of the brackets the
 * screens put a part's name in (plainLabel; the review of E3b, L-1).
 */
export function partLabel(title) {
  const line = plainLabel(title).replace(/\s+/gu, ' ').trim();
  const words = [...line];
  return words.length === 0 ? 'サイドバー' : words.length > 40 ? `${words.slice(0, 39).join('')}…` : line;
}

/**
 * The look of the classic theme from a checked export (classic-theme-import.md §2.8, §2.9): what
 * inferClassicTheme made, the drafts this version writes (the header, the footer, the layouts of the
 * post, the list of posts, the page and the top page, and the sidebars the layouts put in their Aside;
 * not the top page's body, which is WordPress's front page's: §2.9.6 の 1), the report by area, the
 * pictures, the pages and the major plugins' data. opts as inferClassicTheme's (schema, defaults,
 * current, fonts, date).
 */
export function classicPlan(checked, opts) {
  const result = inferClassicTheme(checked, opts);
  const layout = (kind) => result.layouts?.[kind]?.source ?? null;
  return {
    result,
    drafts: {
      header: result.header?.source ?? null, footer: result.footer?.source ?? null,
      post: layout('post'), posts: layout('posts'), page: layout('page'), front: layout('front'),
      sidebars: (result.sidebars ?? []).map((s) => ({ name: s.name, label: partLabel(s.title), source: s.source, page: s.page ?? null })),
    },
    groups: reportGroups(result.report),
    images: pictureRows(result.images),
    pages: pageViews(checked),
    changes: result.theme?.changes ?? [],
    fonts: result.theme?.fonts ?? [],
    notMade: notMadeWords(result),
  };
}

/** Why each layout was not made (the report's layout-plain, layout-same, no-content, no-list, no-layout): { post, posts, page, front }. */
export function notMadeWords(result) {
  const out = {};
  for (const kind of LAYOUT_KINDS) {
    if (result.layouts?.[kind]) continue;
    const line = (result.report ?? []).find((l) => l.area === `layout-${kind}` && ['layout-plain', 'layout-same', 'no-content', 'no-list'].includes(l.code));
    // 「レイアウト（記事・記事一覧）」: the kinds not measured, named in its title.
    const unmeasured = (result.report ?? []).find((l) => l.code === 'no-layout' && (/（(.*)）/.exec(l.title)?.[1] ?? '').split('・').includes(LAYOUT_KIND_WORDS[kind]));
    const said = line ?? unmeasured;
    out[kind] = said ? `${said.why}。${said.next ?? ''}` : '作成していません（理由は「変換できなかった箇所」にあります）。';
  }
  return out;
}

/**
 * The report's lines by area, in REPORT_AREAS's order (an area not known after them): [{ area, words,
 * later, lines: [{ code, kind, tag, title, why, next, count, many, page, rect }] }]. A line said in
 * several places says how many (「（3 か所）」). A line to choose from (choose) is only said here: what
 * was put stays (left-aligned where nothing decides), to change in the editor.
 */
export function reportGroups(report) {
  const known = new Map(REPORT_AREAS);
  const by = new Map();
  for (const l of report ?? []) {
    if (!by.has(l.area)) by.set(l.area, []);
    by.get(l.area).push({
      code: l.code, kind: l.kind, tag: KIND_WORDS[l.kind] ?? l.kind, title: l.title, why: l.why,
      next: l.kind === 'choose' && l.code === 'choose-align' ? 'インポートしたあと、必要ならエディタで揃え（左・中央・右）を変更してください。' : l.next,
      count: l.count ?? 1, many: (l.count ?? 1) > 1 ? `（${l.count} か所）` : '', page: l.page ?? null, rect: l.rect ?? null,
    });
  }
  const areas = [...REPORT_AREAS.map(([a]) => a), ...[...by.keys()].filter((a) => !known.has(a))];
  return areas.filter((a) => by.has(a)).map((area) => ({ area, words: known.get(area) ?? area, unused: UNUSED_AREAS.has(area), lines: by.get(area) }));
}

const PICTURE_WORDS = {
  header: 'ヘッダー', footer: 'フッター', sidebar: 'サイドバー',
  'layout-post': 'レイアウト（記事）', 'layout-posts': 'レイアウト（記事一覧）', 'layout-page': 'レイアウト（ページ）', 'layout-front': 'レイアウト（トップ）',
};

/**
 * The pictures the drafts of this version get as the placeholder (the header's, the footer's, the
 * layouts' and the sidebars'; not the top page's body, which is not written), each once, with its old
 * address: [{ url, alt, logo, where }]. A box's key is its place in the page it was measured on
 * (`page`), so the same key on two pages is two pictures, and the same box in two areas one.
 */
export function pictureRows(images) {
  const out = [];
  const at = new Map();
  for (const img of images ?? []) {
    if (!(img.area in PICTURE_WORDS)) continue;
    const words = { [img.area]: PICTURE_WORDS[img.area] };
    const k = `${img.page ?? ''} ${img.key}`;
    if (at.has(k)) {
      const row = at.get(k);
      if (!row.where.includes(words[img.area])) row.where.push(words[img.area]);
      continue;
    }
    const row = { url: img.url ?? '', alt: img.alt ?? '', logo: img.logo === true, where: [words[img.area]] };
    at.set(k, row);
    out.push(row);
  }
  return out.map((r) => ({ ...r, where: r.where.join('・') }));
}

/**
 * Each kind of page at each width: [{ kind, words, widths: { 1280: { name, box, note }, 375: … } }].
 * box is the measured page (null when it was not measured or was refused, note then says why).
 */
export function pageViews(checked) {
  const measured = checked.manifest?.measured ?? [];
  const refused = new Set((checked.refused ?? []).map((r) => r.name));
  return PAGE_KINDS.map((kind) => {
    const widths = {};
    for (const width of [1280, 375]) {
      const name = `${kind}-${width}`;
      const box = checked.pages?.[name] ?? null;
      let note = '';
      if (box === null) {
        const m = measured.find((x) => x.page === kind && x.width === width);
        if (refused.has(`pages/${name}.json`)) note = '測った結果の内容が正しくないため、使いませんでした。';
        else if (m && m.ok === false) note = `測っていません（${UNMEASURED[m.reason] ?? m.reason}）。`;
        else note = '測っていません。';
      }
      widths[width] = { name, box, note };
    }
    return { kind, words: PAGE_WORDS[kind], widths };
  });
}

/**
 * A measured page as an outline to draw with lines and words (never its HTML): its size and up to
 * `max` boxes, the outer ones first: [{ key, x, y, w, h, depth, kind ('picture' | 'link' | 'field' |
 * 'box'), words }]. words: the box's own words, one line of 60 characters at most.
 */
export function skeleton(page, max = 2000) {
  const width = Number(page?.size?.w) > 0 ? Number(page.size.w) : Number(page?.viewport) || 1280;
  const height = Number(page?.size?.h) > 0 ? Number(page.size.h) : 0;
  const boxes = [];
  const queue = page?.body ? [[page.body, 0]] : [];
  let more = 0;
  // Read through in order, not taken off the front (shift() moves all the rest: 19,000 children of one
  // box made it a square; the review of #185).
  for (let i = 0; i < queue.length; i++) {
    const [n, depth] = queue[i];
    const r = n.rect ?? {};
    const visible = r.w > 0 && r.h > 0 && r.x + r.w > 0 && r.x < width && r.y + r.h > 0 && (height === 0 || r.y < height);
    if (visible && depth > 0) {
      if (boxes.length < max) {
        const tag = String(n.tag ?? '');
        const kind = ['img', 'picture', 'svg', 'video', 'iframe', 'canvas'].includes(tag) ? 'picture'
          : ['a', 'button'].includes(tag) ? 'link' : ['input', 'select', 'textarea'].includes(tag) ? 'field' : 'box';
        const raw = typeof n.text === 'string' ? n.text.replace(/\s+/g, ' ').trim() : '';
        boxes.push({ key: n.key, x: r.x, y: r.y, w: r.w, h: r.h, depth, kind, words: raw.length > 60 ? `${raw.slice(0, 59)}…` : raw });
      } else more += 1;
    }
    for (const k of n.kids ?? []) queue.push([k, depth + 1]);
  }
  return { width, height: height || Math.max(0, ...boxes.map((b) => b.y + b.h)), boxes, more };
}

/** The converted preview's document when it could not be drawn (the frame and document: preview-core.mjs). */
export const PREVIEW_FAILED = previewFailed('プレビューを表示できませんでした。インポートしたあと、エディタで確認してください。');

/** The kinds of layouts (classic-theme-import.md §3.7), in the order the screen lists them. */
export const LAYOUT_KINDS = ['post', 'posts', 'page', 'front'];
// Each kind as the conversion's report names it (classic-theme-core.mjs LAYOUT_WORDS).
const LAYOUT_KIND_WORDS = { post: '記事', posts: '記事一覧', page: 'ページ', front: 'トップページ' };
// The layout a measured page is drawn in, by the kind of the page.
const LAYOUT_OF_PAGE = { front: 'front', single: 'post', page: 'page', list: 'posts' };
// A layout's words in its frames, in the preview (layout-core.mjs frameWords, without the editor's).
const FRAME_WORDS = {
  Content: '（ここに本文が入ります）', PostTitle: '記事のタイトル（見本）', PostDate: '2026年12月11日（見本の日付）', PostPager: '‹ 前の記事（見本）　次の記事 ›（見本）',
  ListTitle: '一覧の見出し（見本）', PostList: '（ここに記事の一覧が入ります）', RecentPosts: '最近の記事（見本）',
};

/** The words in a layout's frame in the preview (render.mjs layoutLabel): sample values, said as such. */
export function frameWords(type, props = {}) {
  if (type === 'PostTerms') return props.kind === 'tags' ? 'タグ：見本のタグ' : 'カテゴリー：見本のカテゴリー';
  if (type === 'TermList') return props.kind === 'tags' ? 'タグの一覧（見本）' : 'カテゴリーの一覧（見本）';
  return FRAME_WORDS[type] ?? type;
}

/**
 * What the preview shows for a kind of measured page (front, single, page, list): the header, the
 * layout it is drawn in (main: its source, with the sidebars' definitions; or null and a note, where
 * no layout was made: the fixed look stays) and the footer. explain: what to say under the preview.
 * The top page without a layout of its own is drawn in the page's (as the server does, §8.3 の 4).
 */
export function previewParts(plan, kind) {
  const layoutKind = LAYOUT_OF_PAGE[kind];
  let main = plan.drafts[layoutKind] ?? null;
  let explain = '';
  if (main === null && layoutKind === 'front' && (plan.drafts.page ?? null) !== null) {
    main = plan.drafts.page;
    explain = 'トップページのレイアウトは作成していないため、ページのレイアウトで表示しています（トップページには、ページのレイアウトが使われます）。';
  } else if (main === null) {
    explain = `${LAYOUT_KIND_WORDS[layoutKind]}のレイアウト：${plan.notMade?.[layoutKind] ?? '作成していません。'}`;
  }
  const note = main === null ? `${LAYOUT_KIND_WORDS[layoutKind]}の本文（今の決まった見た目で表示されます）` : '';
  // What the layout's Content shows: the page's body, which this preview does not have.
  const content = layoutKind === 'post' ? '記事の本文' : layoutKind === 'front' ? 'トップページの本文' : 'ページの本文';
  return { header: plan.drafts.header, main, note, footer: plan.drafts.footer, kind: layoutKind, sidebars: plan.drafts.sidebars ?? [], explain, content };
}

// ------------------------------------------------------------ what is written

/** Each area written as a draft, in the screen's words (wording.md §3.8 for the layouts). */
export const DRAFT_AREAS = [['header', 'ヘッダー'], ['footer', 'フッター'], ['post', 'レイアウト（記事）'], ['posts', 'レイアウト（記事一覧）'], ['page', 'レイアウト（ページ）'], ['front', 'レイアウト（トップ）']];
const AREA_NAME = Object.fromEntries(DRAFT_AREAS);
// What each is as the server's check names it (its id).
const AREA_IDS = { header: 'part-header', footer: 'part-footer', top: 'top', post: 'part-post', posts: 'part-posts', page: 'part-page', front: 'part-front' };

/** The parts a source names (<Part name="…">), each once, in order. */
export function partNamesIn(source) {
  return [...new Set([...String(source ?? '').matchAll(/<Part name="([a-z0-9-]+)"/g)].map((m) => m[1]))];
}

/** The sidebars the layouts chosen use (all the layouts made when `chosen` is null). */
export function sidebarsUsed(drafts, chosen = null) {
  const names = new Set();
  for (const kind of LAYOUT_KINDS) {
    if (drafts[kind] && (chosen === null || chosen.has(kind))) for (const n of partNamesIn(drafts[kind])) names.add(n);
  }
  return (drafts.sidebars ?? []).filter((s) => names.has(s.name));
}

/**
 * The sources sent to check or write the drafts: { header, footer, post, posts, page, front: each made
 * and chosen, or null for "not this one"; parts: [{ name, label, source }], the sidebars the chosen
 * layouts use }. Never the top page's body (§2.9.6 の 1).
 */
export function sourcesOf(drafts, chosen = null) {
  const out = {};
  for (const [area] of DRAFT_AREAS) out[area] = (drafts[area] ?? null) !== null && (chosen === null || chosen.has(area)) ? drafts[area] : null;
  out.parts = sidebarsUsed(drafts, chosen).map((s) => ({ name: s.name, label: s.label, source: s.source }));
  return out;
}

/** Whether any draft was made (the header, the footer or a layout). */
export const anyDraft = (drafts) => DRAFT_AREAS.some(([area]) => (drafts?.[area] ?? null) !== null);

/** How many times the screen checks again with other names for the sidebars (renameSidebars). */
export const RENAME_ROUNDS = 5;

/**
 * Whether the server's check says another part of the site has the name of the sidebar `name`: any
 * part of that name the import would replace, or a plugin's. A part people make is never replaced by
 * the import, even one never saved since it was made ("untouched"): unlike the header, a part is made
 * with its words (「共通パーツとして保存…」 makes it so). One the same as the sidebar is kept (the same
 * zip again makes no new part).
 */
export function nameTaken(parts, name) {
  const p = (parts ?? []).find((x) => x.area === 'part' && x.name === name);
  return p !== undefined && (p.action === 'replace' || (p.action === 'refused' && p.reason === 'part-plugin'));
}

/**
 * The sidebars renamed where the check says their names are taken (classic-theme-import.md §2.9.7): each
 * gets the next name not tried ("sidebar-2", "sidebar-3"…), and the layouts' <Part name> are written so.
 * `tried`: the names given before (a Set, added to). The screen checks again with these, up to
 * RENAME_ROUNDS times. Each sidebar keeps its first name as `from`. { drafts, renamed: count }.
 */
export function renameSidebars(drafts, parts, tried = new Set()) {
  const sidebars = drafts.sidebars ?? [];
  for (const s of sidebars) tried.add(s.name);
  const map = new Map();
  for (const s of sidebars) {
    if (!nameTaken(parts, s.name)) continue;
    const base = (s.from ?? s.name).replace(/-[0-9]+$/, '');
    let n = 2;
    while (tried.has(`${base}-${n}`)) n += 1;
    tried.add(`${base}-${n}`);
    map.set(s.name, `${base}-${n}`);
  }
  if (map.size === 0) return { drafts, renamed: 0 };
  const rename = (src) => (src == null ? src : src.replace(/<Part name="([a-z0-9-]+)"/g, (m, n) => (map.has(n) ? `<Part name="${map.get(n)}"` : m)));
  const out = { ...drafts, sidebars: sidebars.map((s) => (map.has(s.name) ? { ...s, name: map.get(s.name), from: s.from ?? s.name } : s)) };
  for (const kind of LAYOUT_KINDS) out[kind] = rename(drafts[kind] ?? null);
  return { drafts: out, renamed: map.size };
}

/** What one of the site's parts, layouts (or its top page) is now, as one line; `area` or a part's name to show. */
export function nowWords(area, now) {
  const name = area === 'top' ? 'トップページ' : AREA_NAME[area] ?? area;
  switch (now?.state) {
    case 'none': return `今の${name}：まだありません。`;
    case 'untouched': return `今の${name}：作成したときのまま（何も入力されていません）。`;
    case 'draft': return `今の${name}：下書きがあります（公開していません）。`;
    case 'published': return `今の${name}：公開中です。`;
    case 'changed': return `今の${name}：公開中です（公開していない変更があります）。`;
    default: return '';
  }
}

/** A sidebar in the screen's words: 共通パーツ「サイドバー」. */
const partWords = (s) => `共通パーツ「${s.label}」`;

/**
 * What the check says of the sidebars a layout uses: { ok, words } (ok: the layout can be written with
 * them; words: one sentence for each). A sidebar refused, not checked, or whose name the site has (after
 * RENAME_ROUNDS other names) keeps the layout from being written: without it the layout could not be
 * published (part-missing).
 */
export function sidebarWords(parts, used, unchecked = '') {
  const words = [];
  let ok = true;
  for (const s of used) {
    const p = (parts ?? []).find((x) => x.area === 'part' && x.name === s.name) ?? null;
    const named = `サイドバー（${partWords(s)}。ソースでの名前：${s.name}${s.from ? `。同じ名前「${s.from}」の共通パーツがすでにあるため` : ''}）`;
    if (p === null) {
      ok = false;
      words.push(unchecked || `${named}を確認できませんでした。`);
    } else if (nameTaken(parts, s.name)) {
      ok = false;
      words.push(`サイドバーの共通パーツの名前を決められませんでした（「${s.from ?? s.name}」から ${RENAME_ROUNDS} 個の名前が、すでにある共通パーツと同じでした）。`);
    } else if (p.action === 'refused') {
      ok = false;
      words.push(`${named}を作成できないため、このレイアウトも作成できません。${p.message ?? ''}`);
    } else if (p.action === 'same') {
      words.push(`${named}は、今の下書きと同じ内容です。`);
    } else {
      words.push(`${named}の下書きも作成します。`);
    }
  }
  return { ok, words: words.join('') };
}

/**
 * The choices of the drafts, from the server's check (its parts) and the drafts made: [{ area, words,
 * can, checked, confirm, action, line, reason }] for the header, the footer and each layout. One that
 * would replace a draft someone wrote in (or a published one) is not chosen at first, and choosing it is
 * saying so (confirm). One the same as its draft, refused, not made (why, from `notMade`: layout-plain,
 * layout-same, no-content…), or whose sidebar cannot be written, cannot be chosen, with why. A layout
 * chosen writes the sidebars it uses with it. `unchecked`: why the server could not check one made.
 */
export function draftChoices(parts, drafts, unchecked = '', notMade = {}) {
  return DRAFT_AREAS.map(([area, words]) => {
    const p = (parts ?? []).find((x) => x.area === area) ?? null;
    const base = { area, words, can: false, checked: false, confirm: false, action: p?.action ?? 'none', line: p ? nowWords(area, p.now) : '', reason: '' };
    const layout = LAYOUT_KINDS.includes(area);
    if ((drafts[area] ?? null) === null) return { ...base, reason: layout ? (notMade[area] ?? `${words}は作成していません。`) : `${words}は作成していません（理由は「変換できなかった箇所」にあります）。` };
    if (p === null) return { ...base, reason: unchecked || `${words}を確認できませんでした。` };
    const side = layout ? sidebarWords(parts, sidebarsUsed(drafts, new Set([area])), unchecked) : { ok: true, words: '' };
    const blocked = (why) => ({ ...base, reason: `${why}${side.words}` });
    switch (p.action) {
      case 'create':
        return side.ok ? { ...base, can: true, checked: true, reason: `${words}の下書きを作成します（公開はしません）。${side.words}` } : blocked('');
      case 'replace':
        if (!side.ok) return blocked('');
        if (!p.confirm) return { ...base, can: true, checked: true, reason: `今の${words}（作成したときのまま）を、この内容の下書きに置き換えます。${side.words}` };
        return { ...base, can: true, checked: false, confirm: true, reason: `選択すると、今の下書きを置き換えます。置き換える前の下書きは、エディタの公開履歴に「インポート前の下書き」として残ります。${p.now?.state === 'published' || p.now?.state === 'changed' ? `公開中の${layout ? 'レイアウト' : 'ページ'}は、公開するまで変わりません。` : ''}${side.words}` };
      case 'same': return { ...base, reason: '今の下書きと同じ内容のため、変更しません。' };
      case 'refused': return { ...base, reason: p.message || `${words}はインポートできません。` };
      default: return { ...base, reason: `${words}は変更しません。` };
    }
  });
}

/**
 * What is sent to write the drafts chosen, from the check the admin saw (`seen`: its parts) and the
 * check made just before writing (`fresh`), after the posts and pages were imported: { ok: true,
 * sources, expected, confirm, count } or { ok: false, why }. A part, layout or sidebar changed between
 * the two by someone else stops it (nothing written; check again). The top page's body is never written
 * here (§2.9.6 の 1), so the import of the posts and pages making the top page changes nothing of it.
 */
export function writePlan(seen, fresh, drafts, chosen) {
  const sources = sourcesOf(drafts, chosen);
  const expected = {};
  const confirm = [];
  let count = 0;
  const one = (id, words, part = false) => {
    const before = (seen ?? []).find((p) => p.id === id);
    const now = (fresh ?? []).find((p) => p.id === id);
    if (!before || !now) return `${words}を確認できませんでした。もう一度ファイルを選択して、事前チェックからやり直してください。何も作成していません。`;
    const moved = before.now?.revision !== now.now?.revision || before.now?.state !== now.now?.state;
    // A part people made is never replaced from here (nameTaken gives the sidebar another name; the
    // review of E3b, L-2): one the server would replace stops it, whatever the check said.
    if (moved || (part && now.action === 'replace')) return `事前チェックのあとで、ほかの画面で${words}が変更されました。もう一度ファイルを選択して、事前チェックからやり直してください。テーマの見た目は何も作成していません。`;
    if (now.action === 'refused') return now.message || `${words}はインポートできません。`;
    if (now.action !== 'create' && now.action !== 'replace') return null;
    expected[id] = now.now?.revision ?? null;
    if (now.confirm) confirm.push(id);
    count += 1;
    return true;
  };
  for (const [area, words] of DRAFT_AREAS) {
    if (sources[area] === null) continue;
    const r = one(AREA_IDS[area], words);
    if (typeof r === 'string') return { ok: false, why: r };
    if (r === null) sources[area] = null;
  }
  const kept = [];
  for (const s of sources.parts) {
    const r = one(`part-${s.name}`, partWords(s), true);
    if (typeof r === 'string') return { ok: false, why: r };
    if (r === true) kept.push(s);
  }
  sources.parts = kept;
  return { ok: true, sources, expected, confirm, count };
}

/**
 * What becomes of WordPress's front page, from the check (or the import) of the posts and pages
 * (WpImport's notes became-top and front-page): { kind: 'top', asMade } when it becomes the site's top
 * page (asMade: in place of the top page as it was made, which nobody wrote in: WpImport's "replaces",
 * §3.11); { kind: 'page', id, title } when the site has one someone wrote in and it becomes a page;
 * null otherwise (no front page of its own, or imported before). The top page's body is not made from
 * the theme any more.
 */
export function frontPageOf(reports) {
  for (const r of reports ?? []) {
    for (const i of r?.items ?? []) {
      if (i.action !== 'create') continue;
      const notes = (i.notes ?? []).map((n) => n.kind);
      if (i.id === 'top' && notes.includes('became-top')) return { kind: 'top', id: 'top', title: i.title ?? '', asMade: i.replaces === 'top-as-made' };
      if (notes.includes('front-page')) return { kind: 'page', id: i.id, title: i.title || i.id };
    }
  }
  return null;
}

/** What to say of the top page's body (frontPageOf), at the check (`done` false) or after the import. */
export function frontPageWords(front, done = false) {
  if (front === null) return '';
  if (front.kind === 'top' && front.asMade) {
    return done
      ? 'トップページは作成したときのまま（何も入力されていません）だったため、本文を WordPress のトップページのものに置き換えました（記事とページのインポート）。置き換える前の下書きは、エディタの公開履歴に「インポート前の下書き」として残っています。'
      : 'トップページは作成したときのまま（何も入力されていません）のため、記事とページのインポートで、本文を WordPress のトップページのものに置き換えます。置き換える前の下書きは、エディタの公開履歴に「インポート前の下書き」として残ります。';
  }
  if (front.kind === 'top') return done ? 'トップページの本文は、WordPress のトップページから作成しました（記事とページのインポート）。' : 'トップページの本文は、記事とページのインポートで WordPress のトップページから作成します。';
  return `${done ? `このサイトのトップページにはすでに内容があったため、WordPress のトップページの本文は、ページ「${front.title}」に作成しました。` : `このサイトのトップページにはすでに内容があるため、WordPress のトップページの本文は、ページ「${front.title}」に作成します。`}トップページに使うには、エディタでページ「${front.title}」の「ソース」を開いて内容をコピーし、トップページの「ソース」に貼り付けてください。`;
}

/** The major plugins' data in the export, as one line each (Contact Form 7 and ACF: sections of their own). */
export function pluginLines(checked) {
  const p = checked.plugins ?? {};
  const lines = [];
  // What the import does with them (WpImport, wp-import.md §12.9 since B11): the description, the title
  // for search results and the noindex put in; a Yoast title with variables left is not (its note says so).
  if (p.yoast) lines.push(`Yoast SEO のデータ（記事・ページ ${p.yoast.posts.length} 件）は、記事とページのインポートで使います（説明文を各ページの説明文に、検索結果用のタイトルを「検索結果のタイトル」に入れ、「検索結果に表示しない」の設定も使います。置き換えられない変数が残るタイトルは入れません）。`);
  // All in One SEO's (wp-plugin-data.md §10.3): the posts and pages whose values were not read, said.
  if (p.aioseo) {
    lines.push(`All in One SEO のデータ（記事・ページ ${p.aioseo.posts.length} 件）は、記事とページのインポートで使います（説明文を各ページの説明文に、検索結果用のタイトルを「検索結果のタイトル」に入れ、「検索結果に表示しない」の設定も使います）。`);
    if (p.aioseo.unread > 0) lines.push(`All in One SEO の値を読めなかった記事・ページが ${p.aioseo.unread} 件あります。それらは抜粋か、ほかの SEO プラグインの説明文を使います。WordPress の画面で確認してください（All in One SEO の版が古いと読めないことがあります）。`);
  }
  // A site that discouraged search engines (site.json's blogPublic 0, the review of #253 I1): the SEO
  // plugins' noindex written out for each post may say only that, so it is not used; said once.
  if ((p.yoast || p.aioseo) && checked.site?.blogPublic === 0) {
    lines.push('WordPress の設定で「検索エンジンがサイトをインデックスしないようにする」が選ばれていたため、SEO プラグインのデータの「検索結果に表示しない」は使いません（記事・ページごとに決めた値は使います）。');
  }
  // (Contact Form 7's forms and ACF's fields have sections of their own below: cf7-import-core.mjs,
  // D2c; acf-import-core.mjs, D3c.)
  const refused = (checked.refused ?? []).filter((r) => r.name.startsWith('plugins/'));
  for (const r of refused) lines.push(r.why);
  if (lines.length === 0 && !p.cf7 && !p.acf) lines.push('主要プラグイン（Yoast SEO・All in One SEO・Contact Form 7・ACF）のデータはありません。');
  return lines;
}

/** The files of the export not read (refused alone: checkExport's refused), but the plugins' (pluginLines says those). */
export const refusedLines = (checked) => (checked.refused ?? []).filter((r) => !r.name.startsWith('plugins/')).map((r) => r.why);

/** A day as the drafts' comment says it (2026-12-11), in local time. */
export function dayWords(d) {
  const pad = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}
