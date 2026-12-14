// The list of uploaded pictures and PDFs (GET /api/media, docs/design/media.md): what the window to
// choose one and the media page show, decided with no DOM so node can test it. The DOM is in
// media-library.mjs. Its words are in the tables (words/<language>/media.json, docs/design/admin-english.md).

import { words, wordsLocale } from './words.mjs';

/** How many tiles are shown at first, and added by 「さらに表示」 (media.md §2.5). */
export const PAGE_SIZE = 60;
/** A file's name in media/, as the server gives it (Media::FILE). */
const FILE = /^[0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf)$/;
// The keys of the words, read when shown: every admin page loads this module (admin-nav.mjs asks
// whether media-library.mjs loads), and only the pages naming the group "media" have its table.
// "history": the versions kept, which the editor's 「履歴」 lists and restores (editor.mjs).
const HOW_WORDS = { published: 'media.how.published', scheduled: 'media.how.scheduled', draft: 'media.how.draft', history: 'media.how.history' };
// As the site's settings name their fields (settings-core.mjs).
const SETTING_WORDS = { icon: 'media.setting.icon', image: 'media.setting.image' };

/**
 * The files of the list's answer, each as the server says it, those not as it says them left out
 * (an answer from something else in front of the API says nothing to choose from).
 */
export function readFiles(res) {
  if (res?.ok !== true || !Array.isArray(res.files)) return null;
  const files = [];
  for (const f of res.files) {
    if (!f || typeof f.file !== 'string' || !FILE.test(f.file) || f.src !== `../media/${f.file}`) continue;
    const size = (v) => (Number.isInteger(v) && v >= 1 && v <= 20000 ? v : null);
    files.push({
      file: f.file,
      src: f.src,
      kind: f.file.endsWith('.pdf') ? 'document' : 'image',
      name: typeof f.name === 'string' && f.name !== '' ? f.name : null,
      bytes: Number.isInteger(f.bytes) && f.bytes >= 0 ? f.bytes : 0,
      width: size(f.width),
      height: size(f.height),
      at: Number.isFinite(f.at) ? f.at : 0,
      usedBy: Array.isArray(f.usedBy) ? f.usedBy.filter((u) => u && typeof u.id === 'string') : [],
      settings: Array.isArray(f.settings) ? f.settings.filter((s) => typeof s === 'string') : [],
    });
  }
  return files;
}

/** The name shown: the one it was uploaded with, else its name in media/. */
export const shownName = (f) => f.name ?? f.file;

// Compared as typed: full-width letters and digits as half-width, upper case as lower (NFKC).
const fold = (text) => String(text ?? '').normalize('NFKC').toLowerCase();

/**
 * The files whose name (or name in media/) has every word of `query` (split at spaces), of `kind`
 * ('image', 'document' or 'all'), in the order given. With `share` (a field whose picture is shared:
 * the site's icon and share picture, a post's featured picture), no WebP: not every service shows one
 * when a page is shared (media.md §10.2 の 3).
 */
export function filterFiles(files, { query = '', kind = 'all', share = false } = {}) {
  const typed = fold(query).split(/\s+/).filter(Boolean);
  return files.filter((f) => (kind === 'all' || f.kind === kind) && !(share && /\.webp$/i.test(f.file)) && typed.every((w) => fold(shownName(f)).includes(w) || f.file.includes(w)));
}

/** Said in the window to choose a picture for sharing, which shows no WebP. */
export const shareNote = () => words('media.share-note');

/** 「48 KB」「1.2 MB」: as the screens say a file's size. */
export function sizeWords(bytes) {
  if (bytes < 1000) return words('media.size.bytes', { count: bytes });
  if (bytes < 1_000_000) return `${Math.round(bytes / 1000)} KB`;
  return `${(Math.round(bytes / 100_000) / 10).toFixed(1)} MB`;
}

/** 「2026年12月2日」 in `timeZone` (the browser's when not given), in the screen's language. */
export function dateWords(ms, timeZone) {
  return new Intl.DateTimeFormat(wordsLocale(), { year: 'numeric', month: 'long', day: 'numeric', ...(timeZone ? { timeZone } : {}) }).format(new Date(ms));
}

/** 「600×584」, or '' for a PDF or a picture whose size is not known. */
export const dimensionWords = (f) => (f.width && f.height ? `${f.width}×${f.height}` : '');

/** Whether `value` (a field's: ../media/x.png, /media/x.png) is the file `f`. */
export const isValueOf = (value, f) => typeof value === 'string' && value !== '' && (value === f.src || value === `/media/${f.file}` || value.endsWith(`/media/${f.file}`));

/** A tile's name for reading aloud: 「logo.png、600×584、48 KB、選択中」. */
export function tileLabel(f, current = '') {
  return [shownName(f), f.kind === 'document' ? 'PDF' : dimensionWords(f), sizeWords(f.bytes), isValueOf(current, f) ? words('media.current') : ''].filter(Boolean).join(words('common.list.separator'));
}

/** 「未使用」「3 ページで使用中」「サイト設定で使用中」「2 ページとサイト設定で使用中」. */
export function usageSummary(f) {
  const pages = f.usedBy.length;
  const settings = f.settings.length > 0;
  if (pages === 0 && !settings) return words('media.usage.none');
  if (pages === 0) return words('media.usage.settings');
  return words(settings ? 'media.usage.pages-settings' : 'media.usage.pages', { count: pages });
}

/** The lines of where a file is used: 「トップ（公開中・下書き）」「古いページ（下書き・ゴミ箱）」「サイト設定（アイコン）」. */
export function usageLines(f) {
  const lines = f.usedBy.map((u) => {
    const how = (Array.isArray(u.how) ? u.how : []).filter((h) => Object.hasOwn(HOW_WORDS, h)).map((h) => words(HOW_WORDS[h]));
    if (u.deleted) how.push(words('media.how.trash'));
    const title = u.title || u.id;
    return how.length > 0 ? words('media.use.line', { title, how: how.join(words('media.use.separator')) }) : title;
  });
  const settings = f.settings.filter((s) => Object.hasOwn(SETTING_WORDS, s)).map((s) => words(SETTING_WORDS[s]));
  if (settings.length > 0) lines.push(words('media.use.settings', { what: settings.join(words('media.use.separator')) }));
  if (f.settings.includes('site')) lines.push(words('media.setting.hidden'));
  return lines;
}

/**
 * Why `f` cannot be deleted, or null when it can (media.md §2.4): used by a page or the settings.
 * One used by past versions alone says so, as the reason is not seen in the pages.
 */
export function cannotDelete(f) {
  if (f.usedBy.length === 0 && f.settings.length === 0) return null;
  const onlyPast = f.settings.length === 0 && f.usedBy.every((u) => !u.deleted && Array.isArray(u.how) && u.how.length > 0 && u.how.every((h) => h === 'history'));
  // 「完全に削除」, the button's own words: no trash to take it back from (wording.md rule 5).
  if (onlyPast) return words('media.cannot-delete.history');
  return words('media.cannot-delete.in-use');
}

/** The question before deleting (media.md §4.3). */
export const deleteQuestion = (f) => words('media.delete.question', { name: shownName(f) });

/** The words of a refusal to delete (409 and the rest), from the server's answer. */
export function deleteRefusal(res) {
  if (res?.reason === 'in-use') return words('media.delete.in-use');
  if (res?.reason === 'not-found') return words('media.delete.not-found');
  if (res?.reason === 'edition') return words('media.delete.edition');
  if (res?.reason === 'not-a-file') return words('media.delete.not-a-file');
  return null;
}

/**
 * What choosing `f` gives the field, in the form of an upload's answer: `src` (../media/…) for an Image
 * block with the size kept for it, a data type's image field, a button's or a link's href; and for a
 * setting (`target` 'setting') also `value`, its path from the site's top (/media/…, as
 * settings-core.mjs mediaSetting makes it). `file` and `name` say which it was.
 */
export function chosenValue(f, target) {
  return {
    file: f.file,
    name: f.name ?? null,
    src: f.src,
    ...(target === 'image' && f.width && f.height ? { width: f.width, height: f.height } : {}),
    ...(target === 'setting' ? { value: `/media/${f.file}` } : {}),
  };
}

/** The words of an upload refused (as the fields' own). */
export function uploadRefusal(res, kind) {
  if (kind === 'document') return { 'not-pdf': words('media.upload.not-pdf'), 'too-large': words('media.upload.pdf-too-large') }[res?.reason] ?? null;
  return {
    'not-image': words('media.upload.not-image'),
    'too-large': words('media.upload.too-large'),
    // Its head says too many pixels (media.md §10.2 の 7): only a GIF goes as it is, so seldom said.
    'too-many-pixels': words('media.upload.too-many-pixels'),
  }[res?.reason] ?? null;
}

/** The words of a list that could not be read: the server's own (a refusal), else what to do. */
export function listRefusal(res) {
  if (typeof res?.message === 'string' && res.message !== '') return res.message;
  if (res?.reason === 'network') return words('media.list.network');
  if (res?.reason === 'method' || res?.reason === 'not-found') return words('media.list.unavailable');
  return words('media.list.failed');
}

/** 「12 件」 and, filtered, 「12 件中 3 件」. */
export const countWords = (shown, all) => (shown === all ? words('media.count.all', { count: all }) : words('media.count.filtered', { all, shown }));

/** What is said when nothing is shown: none uploaded yet, or none for the words typed. */
export function emptyWords({ all, query, kind }) {
  // One sentence for each kind (admin-english.md §2.5): none uploaded, none for the words, none of the kind.
  const [none, forQuery, ofKind] = EMPTY[kind] ?? EMPTY.all;
  if (all === 0) return words(none);
  return query.trim() !== '' ? words(forQuery, { query: query.trim() }) : words(ofKind);
}

const EMPTY = {
  image: ['media.empty.none-image', 'media.empty.query-image', 'media.empty.kind-image'],
  document: ['media.empty.none-document', 'media.empty.query-document', 'media.empty.kind-document'],
  all: ['media.empty.none-all', 'media.empty.query-all', 'media.empty.kind-all'],
};
