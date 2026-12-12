// The words and the grouping of the screen for the site's source as a zip (source.html,
// docs/design/site-export.md §7): what the server's check says of each file, in the admin's words,
// and why a zip or a download was refused. No DOM here, so node tests it (source-core.test.mjs).

import { sizeLabel } from './operations-core.mjs';
import { addressShown } from './posts-core.mjs';

export { sizeLabel };

/** What each part's id is called. */
const PARTS = { 'part-header': 'ヘッダー', 'part-footer': 'フッター', 'part-404': '見つからないときのページ' };
const LANGS = { en: '英語', ja: '日本語' };
const KINDS = { page: 'ページ', other: 'ページ', part: '共通パーツ', post: '記事', entry: 'データ', media: '画像', settings: '設定' };

/** The groups of the check, in the order the screen shows them, each with its heading. */
export const GROUPS = [
  { key: 'problem', title: 'インポートできないもの', states: ['error', 'conflict', 'refused'] },
  { key: 'change', title: '変更されるもの', states: ['change'] },
  { key: 'new', title: '新しく作成されるもの', states: ['new'] },
  { key: 'kept', title: 'インポートしない変更', states: ['kept'] },
  { key: 'missing', title: 'zip に無いもの（削除しません）', states: ['missing'] },
  { key: 'unread', title: '読み込めないファイル', states: ['unread'] },
  { key: 'same', title: '変更なし', states: ['same'] },
];

/** The check's items by group, the empty groups left out; each group's items as they came. */
export function groupItems(items) {
  return GROUPS.map((g) => ({ ...g, items: (items ?? []).filter((it) => g.states.includes(it?.state)) })).filter((g) => g.items.length > 0);
}

/** How many files putting the zip back would write. */
export const importable = (items) => (items ?? []).filter((it) => it?.state === 'change' || it?.state === 'new').length;

/** One line of counts: 「変更 3 件・新規 2 件・インポートできない 1 件・変更なし 10 件」. */
export function summaryLine(items) {
  const count = (states) => (items ?? []).filter((it) => states.includes(it?.state)).length;
  const parts = [
    ['変更', count(['change'])],
    ['新規', count(['new'])],
    ['インポートできない', count(['error', 'conflict', 'refused'])],
    ['インポートしない変更', count(['kept'])],
    ['zip に無い', count(['missing'])],
    ['読み込めない', count(['unread'])],
    ['変更なし', count(['same'])],
  ].filter(([, n]) => n > 0);
  return parts.length === 0 ? 'zip にファイルがありません。' : parts.map(([w, n]) => `${w} ${n} 件`).join('・');
}

/**
 * What a file is, as the list names it: the page it goes to as the site has it (its title, and a
 * page's address: the server says them, never the manifest; review 2026-12-10), else what it is.
 */
export function itemLabel(item) {
  const kind = item?.kind === 'media' && /\.pdf$/.test(item.file ?? '') ? 'PDF' : KINDS[item?.kind] ?? 'ファイル';
  if (item?.kind === 'part') {
    const lang = /^part-(header|footer)-([a-z]{2})$/.exec(item.id ?? '');
    const name = PARTS[item.id] ?? (lang ? `${PARTS[`part-${lang[1]}`]}（${LANGS[lang[2]] ?? lang[2]}）` : item.id ?? item.file);
    return `${kind}: ${name}`;
  }
  const where = (item?.kind === 'page' || item?.kind === 'other') && typeof item.path === 'string' ? `（${addressShown(item.path)}）` : '';
  if (typeof item?.title === 'string' && item.title !== '') return `${kind}: ${item.title}${where}`;
  if (item?.kind === 'settings') return `${kind}: ${item.file}`;
  return item?.kind in KINDS ? `${kind}: ${item.file}` : item?.file ?? '';
}

/** Words for what the server's parser said of a page, as the editor says them: 「3 行 1 列: …」. */
function sourceWords(error) {
  if (error?.code === 'too-large') return 'ファイルが大きすぎます（2 MB まで）。';
  if (Number.isInteger(error?.line)) return `${error.line} 行 ${error.column} 列: ${error.message ?? error.code}`;
  if (error?.code === 'E_DATA_JSON') return 'データとして読めません（JSON の形が違います）。';
  if (error?.code === 'E_DATA_FIELD') return `「${error.field}」という項目は、このデータの種類にありません。`;
  if (error?.code === 'E_DATA_VALUE') return `「${error.field}」の値が正しくありません（入力形式・長さ・選択肢を確認してください）。`;
  if (error?.code === 'no-type') return `データの種類「${error.field}」がありません。`;
  return 'ソースに誤りがあります。';
}

/** Why a file is refused or not read, or what is said of it, in words; '' for nothing to say. */
export function itemNote(item) {
  const reason = item?.reason;
  switch (item?.state) {
    case 'error':
      return sourceWords(item.error);
    case 'conflict':
      return 'エクスポートしたあとに編集画面で変更されています。上書きしないため、インポートしません。もう一度エクスポートしてから編集してください。';
    case 'missing':
      return item.kind === 'settings' || item.kind === 'media' ? 'zip にありません。' : 'zip にありません。サイトからは削除しません。';
    case 'kept':
      if (reason === 'unused') return 'どのページからも、画像やリンクとして使われていない画像・PDF です（本文や <!-- --> のコメントにファイル名を書いただけでは、使っていることになりません）。インポートでは追加しません。';
      return 'インポートでは変更しません。サイト設定・色・スタイル・データの種類・フォントの画面で変更してください。';
    case 'same':
      return reason === 'already' ? 'インポート済みです。' : '';
    case 'change':
    case 'new':
      return newWords(item);
    default:
      return refusalWords(item);
  }
}

function newWords(item) {
  const notes = [];
  if (item.state === 'new' && item.kind === 'post' && item.date) notes.push(`日付 ${item.date}`);
  if (item.state === 'new' && item.kind === 'media') notes.push('ページで画像やリンクとして使われているため、そのページをインポートできたら、サイトの画像・PDF のフォルダに追加します（エディタで追加したときと同じ）');
  if (Array.isArray(item.meta) && item.meta.length > 0) notes.push(metaWords(item.meta));
  if (Array.isArray(item.missingMedia) && item.missingMedia.length > 0) notes.push(`使っている画像がサイトにありません（${item.missingMedia.join('、')}）。画像は編集画面から追加してください`);
  return notes.join('。');
}

const META = { title: 'タイトル', description: '説明', date: '日付', path: 'アドレス', featured: 'アイキャッチ画像', seoTitle: '検索結果のタイトル', noindex: '検索エンジンに表示しない' };

/** The titles and such the manifest says otherwise than the site: never put back. */
export function metaWords(keys) {
  return `manifest.json の${keys.map((k) => META[k] ?? k).join('・')}はインポートでは変更しません。編集画面で変更してください`;
}

function refusalWords(item) {
  const forPost = item?.kind === 'post';
  return {
    deleted: 'ゴミ箱にあります。ゴミ箱から復元してからインポートしてください。',
    moved: `ファイルの名前（${addressShown(item?.fileAddress ?? '')}）と、書き込み先のページのアドレス（${addressShown(item?.path ?? '')}）が違います。取り違えて書き込まないため、インポートしません。ファイルの名前を変えたときは元に戻し、ページのアドレスを変えたときはエクスポートし直してください。`,
    'too-many-new': '一度に作成できる数を超えました。このインポートのあとで、もう一度同じ zip をインポートしてください。',
    gone: 'サイトにありません（エクスポートしたあとに削除されたか、別のサイトの zip です）。',
    kind: 'サイトでは別の種類です。manifest.json の内容が変わっています。',
    translation: '翻訳ページはファイルからは作成できません。日本語のページを作成したあと、ページ一覧の「英語版を作成」から作成してください。',
    path: 'ファイル名をページのアドレスにできません。英小文字・数字・ハイフンで、フォルダは 3 階層までにしてください。',
    'path-taken': 'このアドレスは、ほかのページ（ゴミ箱を含む）が使っています。',
    'not-site': 'このサイトの種類では、ファイルからページを作成できません。',
    'not-blog': 'このサイトにはブログがありません。',
    id: forPost ? 'ファイル名を記事の名前にできません。英小文字・数字・ハイフンで、top・part-・data- で始まらない名前にしてください。' : 'ファイル名をデータの名前にできません。英小文字・数字とハイフンにしてください。',
    exists: 'この名前はすでに使われています（ゴミ箱を含む）。',
    part: 'この名前の共通パーツはありません（header・footer など）。',
    'no-type': 'このデータの種類はありません。先に「データの種類」で追加してください。',
    'manifest-item': 'manifest.json のこのファイルの項目を読めません。',
    unknown: 'WebGenEngine のエクスポートに無い種類のファイルです。',
    name: 'ファイル名を読めません（UTF-8 ではない名前）。',
    'too-large': 'ファイルが大きすぎます。',
    encoding: '文字コードが UTF-8 ではありません。UTF-8 で保存し直してください。',
    media: '画像の中身とファイル名が合いません。新しい画像は編集画面から追加してください。',
  }[item?.reason] ?? '';
}

/** Why the server refused a zip as a whole, in words. `limit` is the server's limit in bytes. */
export function zipRefusal(res, limit) {
  const which = typeof res?.entry === 'string' && res.entry !== '' ? `zip の中の「${res.entry}」: ` : '';
  if (res?.reason === 'too-large') return `ファイルが大きすぎます。このサーバーで読み込めるのは ${sizeLabel(res.limit ?? limit)} までです。画像を含めずにエクスポートした zip を使ってください。`;
  if (res?.reason === 'manifest') {
    return {
      missing: 'manifest.json がありません。WebGenEngine でエクスポートした zip を、ファイルを減らさずに使ってください。',
      names: 'zip の中のファイル名を読めません（日本語などの名前を、文字コードを記録せずに圧縮した zip です）。フォルダやファイルの名前を英数字に戻してから、圧縮し直してください。',
      json: 'manifest.json を読めません。書き換えずに使ってください。',
      format: 'WebGenEngine でエクスポートした zip ではありません。',
      version: '新しい版の WebGenEngine でエクスポートした zip です。この版では読み込めません。',
      files: 'manifest.json を読めません。書き換えずに使ってください。',
    }[res.problem] ?? 'manifest.json を読めません。';
  }
  if (res?.reason === 'failed') return 'サーバーでエラーが起きたため、確認できませんでした。しばらくしてから、もう一度試してください。';
  if (res?.reason !== 'zip') return null;
  const remake = 'エクスプローラーでフォルダを右クリックし、「送る」→「圧縮 (zip 形式) フォルダー」でもう一度作成してください。';
  const words = {
    'too-large': `ファイルが大きすぎます。このサーバーで読み込めるのは ${sizeLabel(limit)} までです。`,
    'not-zip': 'zip ファイルとして読めません。この画面でエクスポートした zip ファイル（編集したあと、もう一度圧縮したものを含む）を選択してください。',
    backslash: `フォルダの区切りに「\\」を使った zip です（Windows PowerShell 5.1 の Compress-Archive が作る形）。${remake}`,
    zip64: `この形式の zip（大きなファイル用の形式）は読み込めません。${remake}`,
    'multi-disk': `分割された zip は読み込めません。${remake}`,
    encrypted: 'パスワード付きの zip は読み込めません。パスワードを付けずに、もう一度作成してください。',
    flags: `この形式の zip は読み込めません。${remake}`,
    method: `この圧縮方式の zip は読み込めません。${remake}`,
    'no-zlib': 'このサーバーでは圧縮された zip を読み込めません。サーバー管理者に相談してください。',
    name: '安全のため読み込めません。ファイル名に使えない文字か、フォルダの外を指す名前があります。',
    symlink: '安全のため読み込めません。リンクなど、通常のファイルでないものが入っています。',
    duplicate: '安全のため読み込めません。同じ名前のファイル（大文字と小文字だけが違う名前を含む）が 2 つあります。',
    'too-many': '中のファイルが多すぎます。',
    'entry-too-large': '中のファイルが大きすぎます。',
    'total-too-large': '中のファイルが合計で大きすぎます。',
    layout: `zip ファイルが壊れているか、読み込めない形です。${remake}`,
    mismatch: `zip ファイルが壊れているか、読み込めない形です。${remake}`,
    overlap: '安全のため読み込めません。中のファイルが重なり合っています。',
    corrupt: 'zip ファイルが壊れています。もう一度作成してください。',
    crc: 'zip ファイルが壊れています（中身が合いません）。もう一度作成してください。',
  };
  return which + (words[res.zip] ?? 'zip ファイルを読み込めません。');
}

/** Why a file is not sent at all: larger than the server takes. Null when it may be sent. */
export function fileRefusal(size, limit) {
  if (!Number.isFinite(size) || !Number.isFinite(limit) || size <= limit) return null;
  return `ファイルが大きすぎます（${sizeLabel(size)}）。このサーバーで読み込めるのは ${sizeLabel(limit)} までです。画像を含めずにエクスポートした zip を使ってください。`;
}

/** Why the download was not made, in words (what was too large: the sources, the pictures, the zip). */
export function exportRefusal(res) {
  if (res?.reason !== 'too-large') return res?.reason === 'failed' ? 'サーバーでエラーが起きたため、ダウンロードできませんでした。しばらくしてから、もう一度試してください。' : null;
  if (res.what === 'sources') return sourcesTooLarge(res.bytes, res.limit);
  if (res.what === 'zip') return `zip ファイルが ${sizeLabel(res.bytes)} になり、このサーバーの上限（${sizeLabel(res.limit)}）を超えます。画像を含めずにダウンロードしてください。`;
  return `画像を含めると ${sizeLabel(res.bytes)} になり、このサーバーの上限（${sizeLabel(res.limit)}）を超えます。画像を含めずにダウンロードしてください。`;
}

/** The sources of a choice larger than an export of this server can hold: why it cannot be had, or null. */
export function sourcesTooLarge(bytes, limit) {
  if (!Number.isFinite(bytes) || !Number.isFinite(limit) || bytes <= limit) return null;
  return `ページの合計が ${sizeLabel(bytes)} あり、このサーバーで一度にエクスポートできる大きさ（${sizeLabel(limit)}）を超えます。いまの版では分けてエクスポートできません。サーバー管理者に相談してください。`;
}

/** What is said after a download whose zip left pages out (two pages with one file's name). */
export function skippedNote(count) {
  const n = Number.parseInt(String(count ?? '0'), 10);
  return n > 0 ? `${n} 件のページは、ほかのページとファイルの名前が重なるため含めていません（zip の manifest.json の skipped に一覧があります）。アドレスを変えてから、もう一度ダウンロードしてください。` : '';
}

/** The line about the pictures' choice: how large they make the zip, and whether it can be. */
export function mediaNote(media, limit) {
  if (!media || media.count === 0) return { text: '（使っている画像・PDF はありません）', disabled: true };
  const text = `（${media.count} 個・約 ${sizeLabel(media.bytes)}）`;
  if (Number.isFinite(limit) && media.bytes > limit) return { text: `${text}。このサーバーの上限（${sizeLabel(limit)}）を超えるため含められません`, disabled: true };
  return { text, disabled: false };
}

/** What putting back did, in a line, and what failed with why. */
export function resultLine(res) {
  const done = res?.done ?? 0;
  const failed = res?.failed ?? 0;
  if (done === 0 && failed === 0) return 'インポートする変更はありませんでした。';
  const head = done > 0 ? `${done} 件を下書きとしてインポートしました。公開中のページは変わっていません。公開するには、ページ一覧から各ページを開いて「公開」を押します。` : '';
  return failed > 0 ? `${head}${failed} 件はインポートできませんでした（下の一覧）。` : head;
}

/** Why one file failed while being put back. */
export function failedWords(result) {
  return {
    conflict: '保存の直前に、ほかの人が変更しました。もう一度エクスポートしてから編集してください。',
    'path-taken': 'このアドレスは、ほかのページが使っています。',
    exists: 'この名前はすでに使われています。',
    invalid: result?.error ? sourceWords(result.error) : 'ソースに誤りがあります。',
    'invalid-path': 'アドレスにできない名前です。',
    'invalid-title': 'タイトルにできない見出しです。',
    'not-loaded': 'サイトにありません。',
    deleted: 'ゴミ箱にあります。',
    changed: '確認のあとに zip の中身が変わりました。もう一度ファイルを選択してください。',
    'not-used': '使っているページをインポートできなかったため、追加しませんでした。',
  }[result?.reason] ?? 'インポートできませんでした。';
}

/** The file name a download says (Content-Disposition), or a plain one. */
export function filenameOf(disposition) {
  const m = /filename="([A-Za-z0-9._-]+)"/.exec(String(disposition ?? ''));
  return m ? m[1] : 'webgenengine-source.zip';
}
