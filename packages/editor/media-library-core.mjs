// The list of uploaded pictures and PDFs (GET /api/media, docs/design/media.md): what the window to
// choose one and the media page show, decided with no DOM so node can test it. The DOM is in
// media-library.mjs.

/** How many tiles are shown at first, and added by 「さらに表示」 (media.md §2.5). */
export const PAGE_SIZE = 60;
/** A file's name in media/, as the server gives it (Media::FILE). */
const FILE = /^[0-9a-f]{16}\.(?:jpg|png|gif|webp|pdf)$/;
// "history": the versions kept, which the editor's 「履歴」 lists and restores (editor.mjs).
const HOW_WORDS = { published: '公開中', scheduled: '予約', draft: '下書き', history: '履歴' };
// As the site's settings name their fields (settings-core.mjs).
const SETTING_WORDS = { icon: 'アイコン', image: '共有用の画像' };
// "site": a value kept in site.json that the server's settings file hides, used again if it is taken out of that file.
const SETTING_HIDDEN = 'サイト設定で保存した画像（今は設定ファイルの値が使われています）';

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
  const words = fold(query).split(/\s+/).filter(Boolean);
  return files.filter((f) => (kind === 'all' || f.kind === kind) && !(share && /\.webp$/i.test(f.file)) && words.every((w) => fold(shownName(f)).includes(w) || f.file.includes(w)));
}

/** Said in the window to choose a picture for sharing, which shows no WebP. */
export const shareNote = 'この欄では WebP の画像を使わないため、表示していません（SNS などでの共有やアイコンで表示されないことがあるため）。';

/** 「48 KB」「1.2 MB」: as the screens say a file's size. */
export function sizeWords(bytes) {
  if (bytes < 1000) return `${bytes} バイト`;
  if (bytes < 1_000_000) return `${Math.round(bytes / 1000)} KB`;
  return `${(Math.round(bytes / 100_000) / 10).toFixed(1)} MB`;
}

/** 「2026年12月2日」 in `timeZone` (the browser's when not given). */
export function dateWords(ms, timeZone) {
  return new Intl.DateTimeFormat('ja-JP', { year: 'numeric', month: 'long', day: 'numeric', ...(timeZone ? { timeZone } : {}) }).format(new Date(ms));
}

/** 「600×584」, or '' for a PDF or a picture whose size is not known. */
export const dimensionWords = (f) => (f.width && f.height ? `${f.width}×${f.height}` : '');

/** Whether `value` (a field's: ../media/x.png, /media/x.png) is the file `f`. */
export const isValueOf = (value, f) => typeof value === 'string' && value !== '' && (value === f.src || value === `/media/${f.file}` || value.endsWith(`/media/${f.file}`));

/** A tile's name for reading aloud: 「logo.png、600×584、48 KB、選択中」. */
export function tileLabel(f, current = '') {
  return [shownName(f), f.kind === 'document' ? 'PDF' : dimensionWords(f), sizeWords(f.bytes), isValueOf(current, f) ? '選択中' : ''].filter(Boolean).join('、');
}

/** 「未使用」「3 ページで使用中」「サイト設定で使用中」「2 ページとサイト設定で使用中」. */
export function usageSummary(f) {
  const pages = f.usedBy.length;
  const settings = f.settings.length > 0;
  if (pages === 0 && !settings) return '未使用';
  if (pages === 0) return 'サイト設定で使用中';
  return settings ? `${pages} ページとサイト設定で使用中` : `${pages} ページで使用中`;
}

/** The lines of where a file is used: 「トップ（公開中・下書き）」「古いページ（下書き・ゴミ箱）」「サイト設定（アイコン）」. */
export function usageLines(f) {
  const lines = f.usedBy.map((u) => {
    const how = (Array.isArray(u.how) ? u.how : []).map((h) => HOW_WORDS[h]).filter(Boolean);
    if (u.deleted) how.push('ゴミ箱');
    return `${u.title || u.id}${how.length > 0 ? `（${how.join('・')}）` : ''}`;
  });
  const settings = f.settings.map((s) => SETTING_WORDS[s]).filter(Boolean);
  if (settings.length > 0) lines.push(`サイト設定（${settings.join('・')}）`);
  if (f.settings.includes('site')) lines.push(SETTING_HIDDEN);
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
  if (onlyPast) return 'ページの履歴に残っているため、完全に削除できません。履歴から版を復元したときに表示できるよう残しています。';
  return '使用中のため、完全に削除できません。使っているページやサイト設定で別のファイルに変えるか取り除くと、完全に削除できます（履歴やゴミ箱に残っている間も使用中です）。';
}

/** The question before deleting (media.md §4.3). */
export const deleteQuestion = (f) => `「${shownName(f)}」を完全に削除しますか。公開サイトからもすぐに見えなくなり、元に戻せません。バックアップには、古いバックアップが整理されるまで残ります。`;

/** The words of a refusal to delete (409 and the rest), from the server's answer. */
export function deleteRefusal(res) {
  if (res?.reason === 'in-use') return '使用中になったため、削除できませんでした。一覧を再読み込みしました。';
  if (res?.reason === 'not-found') return 'このファイルはすでにありません。一覧を再読み込みしました。';
  if (res?.reason === 'edition') return 'エディションのあるサーバーでは、ファイルを削除できません。';
  if (res?.reason === 'not-a-file') return 'このファイルは WebGenEngine 以外で置かれたため、ここからは削除できません。';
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
  if (kind === 'document') return { 'not-pdf': 'この形式は使えません。PDF を選んでください。', 'too-large': 'PDF が大きすぎます（2.5MB まで）。' }[res?.reason] ?? null;
  return {
    'not-image': 'この画像は使えません。JPEG・PNG・WebP・GIF の画像を選んでください。',
    'too-large': '画像が大きすぎます（2.5MB まで）。',
    // Its head says too many pixels (media.md §10.2 の 7): only a GIF goes as it is, so seldom said.
    'too-many-pixels': '画像の縦横が大きすぎます（4,000 万画素、1 辺 20,000px まで）。小さくしてから選んでください。',
  }[res?.reason] ?? null;
}

/** The words of a list that could not be read: the server's own (a refusal), else what to do. */
export function listRefusal(res) {
  if (typeof res?.message === 'string' && res.message !== '') return res.message;
  if (res?.reason === 'network') return 'サーバーに接続できませんでした。接続を確認して、再読み込みしてください。';
  if (res?.reason === 'method' || res?.reason === 'not-found') return 'このサーバーでは、メディアを使えません。';
  return 'メディアを読み込めませんでした。再読み込みしてください。';
}

/** 「12 件」 and, filtered, 「12 件中 3 件」. */
export const countWords = (shown, all) => (shown === all ? `${all} 件` : `${all} 件中 ${shown} 件`);

/** What is said when nothing is shown: none uploaded yet, or none for the words typed. */
export function emptyWords({ all, query, kind }) {
  // Latin letters with a space either side, as the screens write 「PDF を選択…」.
  const what = kind === 'document' ? ' PDF ' : kind === 'image' ? '画像' : 'ファイル';
  if (all === 0) return `まだアップロードした${what}はありません。「新しくアップロード…」から追加できます。`;
  return query.trim() !== '' ? `「${query.trim()}」に合う${what}はありません。` : `${what}はありません。`.trimStart();
}
