// What the screen 「WordPress からインポート」 says of an export's check and of an import (docs/design/
// wp-import.md §7), without the DOM: the summary's lines, each page's places to fix grouped by kind,
// the pictures, the old and new addresses, what was not taken in. The server's report is the source;
// these only put it in words (the notes' sentences are the server's own).

/** What each kind of note is called in a page's list (short; the server's sentence follows it). */
export const KIND_LABELS = {
  shortcode: 'ショートコード',
  html: 'カスタム HTML',
  code: 'コード',
  'list-complex': '入れ子のリスト',
  'table-complex': '結合セルのある表',
  dl: '定義リスト',
  dynamic: '自動で作られるブロック',
  'plugin-block': 'プラグインのブロック',
  reusable: '再利用ブロック',
  'reusable-missing': '再利用ブロック（中身なし）',
  nextpage: '改ページ',
  embed: '埋め込み',
  iframe: '埋め込み（インポートしていない）',
  media: '音声・動画',
  file: 'ファイル',
  'old-link': '旧サイトへのリンク',
  'old-file': '旧サイトのファイル',
  'unsafe-link': '使えないリンク',
  script: 'スクリプトなど',
  form: 'フォーム',
  deep: '深い入れ子',
  heading1: '見出し 1',
  cover: 'カバー',
  invalid: '変換できなかった部品',
  more: 'ほかの修正箇所',
  'title-empty': 'タイトルなし',
  'title-long': '長いタイトル',
  'description-long': '長い説明文',
  'yoast-variables': 'Yoast SEO の変数',
  'yoast-title': 'Yoast SEO のタイトル',
  'yoast-title-variables': 'Yoast SEO のタイトル（変数）',
  'ssp-variables': 'SEO SIMPLE PACK のスニペットタグ',
  'ssp-title': 'SEO SIMPLE PACK のタイトル',
  'ssp-title-variables': 'SEO SIMPLE PACK のタイトル（スニペットタグ）',
  'aioseo-title': 'All in One SEO のタイトル',
  'seo-other': '使わなかった説明文',
  'seo-title-other': '使わなかった検索結果のタイトル',
  'seo-title-long': '長い検索結果のタイトル',
  'seo-noindex': '検索エンジンに表示しない',
  'date-missing': '日付なし',
  'was-private': '非公開',
  'was-protected': 'パスワード保護',
  'was-future': '予約投稿',
  'page-builder': 'ページビルダー',
  'path-changed': 'アドレスの変更',
  'path-taken': 'アドレスの重複',
  'front-page': 'トップページ',
  'became-top': 'トップページ',
  'terms-kept': 'カテゴリー・タグ（付けていない）',
  'terms-cut': 'カテゴリー・タグ（多い分）',
  'unread-block': 'ブロックの区切り（読めない所）',
  // A theme's header and footer (theme-import.md §11).
  'theme-logo': 'ロゴ',
  'theme-tagline': 'キャッチフレーズ',
  'theme-no-name': 'サイト名',
  'theme-nav': 'メニュー',
  'theme-nav-many': 'メニュー（多い分）',
  'theme-nav-link': 'メニューの項目',
  'theme-nav-empty': 'メニュー（項目なし）',
  'theme-nav-none': 'メニュー（ページなし）',
  'theme-submenu': 'サブメニュー',
  'theme-nav-post': 'メニュー（ナビゲーション）',
  'theme-nav-ref': 'メニュー（ナビゲーションなし）',
  'theme-nav-unmatched': 'メニュー（項目が対応しない）',
  'theme-link': 'リンク',
  'theme-social': 'ソーシャルアイコン',
  'theme-color': '背景色',
  'theme-part-missing': 'パーツ（ファイルなし）',
  'theme-pattern-missing': 'パターン（ファイルなし）',
  'theme-php': 'PHP の処理',
  // A theme's templates made layouts (theme-import.md §12).
  'theme-template-twice': 'レイアウトの部品（2 つ目から）',
  'theme-template-kind': 'レイアウトに置けないブロック',
  'theme-page-title': 'ページのタイトル',
  'theme-post-template': '記事の一覧の表示',
  'theme-title-added': '記事のタイトル',
  'theme-sidebar': 'サイドバー',
  'theme-header-footer': 'ヘッダー・フッター（テンプレートの中）',
  'theme-media': '音声・動画（テーマのファイル）',
  // Contact Form 7's forms put in the pages (WpContent::FORM_MESSAGES; wp-plugin-data.md §2.10, D2c).
  'cf7-inline': 'Contact Form 7（文の途中）',
  'cf7-missing': 'Contact Form 7（見つからないフォーム）',
  'cf7-limit': 'Contact Form 7（6 つ目から）',
  'cf7-twice': 'Contact Form 7（同じフォームの 2 回目）',
  'cf7-old': 'Contact Form 7（古い形式）',
  'cf7-in-part': 'Contact Form 7（共通パーツの中）',
  'cf7-moved': 'Contact Form 7（置いた位置）',
  'cf7-total': 'Contact Form 7（多い分）',
  // ACF's values in a table at the end of a post's or a page's draft (ImportData::MESSAGES; wp-plugin-data.md §9.11, D3c).
  'acf-table': 'カスタムフィールドの表',
  'acf-value': 'カスタムフィールドの値',
  'acf-table-left': 'カスタムフィールドの表（追加していない）',
  'acf-lines': 'カスタムフィールドの表（行が多い）',
};

// What each becomes here: WordPress's 固定ページ is a page of the site (ページ), as the list says it.
const TYPE_WORDS = { post: '記事', page: 'ページ' };
const STATUS_WORDS = { publish: '公開', draft: '下書き', pending: '承認待ち', private: '非公開', future: '予約' };

/** 「記事」「ページ」. */
export const typeWord = (type) => TYPE_WORDS[type] ?? type;

/** WordPress's status in its own words (「公開」…), or as it was. */
export const statusWord = (status) => STATUS_WORDS[status] ?? status;

/** Bytes as people read them (「8 MB」「320 KB」). */
export function sizeLabel(bytes) {
  if (bytes >= 1024 * 1024) return `${Math.round((bytes / (1024 * 1024)) * 10) / 10} MB`;
  if (bytes >= 1024) return `${Math.round(bytes / 1024)} KB`;
  return `${bytes} バイト`;
}

/** Why a chosen file is not sent (too big, empty), or null. `limit` is the server's limits.bytes. */
export function fileProblem(file, limit) {
  if (!file) return 'ファイルを選択してください。';
  if (file.size === 0) return 'ファイルが空です。WordPress でもう一度エクスポートしてください。';
  if (Number.isFinite(limit) && file.size > limit) {
    // As the server says it (WpImport's tooLarge); the kinds are named as WordPress's export screen names them.
    return `ファイルが大きすぎます（${sizeLabel(file.size)}。画面からは ${sizeLabel(limit)} まで）。WordPress の「ツール → エクスポート」で、期間や種類（投稿・固定ページ）を分けてエクスポートしてください。大きなファイルは、サーバー管理者がコマンドラインでインポートできます（詳細: --import-wxr）。`;
  }
  return null;
}

/**
 * The summary of a check or an import, one line each: what is (or was) made, what was taken in
 * before, what is not, the pictures, the places to fix. `done`: the import has happened.
 */
export function summaryLines(report, done) {
  const c = report.counts;
  const lines = [];
  const made = [];
  // As counted: a report too large lists some pages, or none (WpImport's fitReport). One kept before
  // 2026-12-11 has no counts by kind: its list, as it was.
  const madeOf = (kind, n) => n ?? report.items.filter((i) => i.action === 'create' && i.kind === kind).length;
  const posts = madeOf('post', c.createPosts);
  const pages = madeOf('page', c.createPages);
  if (posts > 0) made.push(`記事 ${posts} 件`);
  if (pages > 0) made.push(`ページ ${pages} 件`);
  lines.push(made.length === 0
    ? (done ? '作成したものはありません。' : '作成するものはありません。')
    : `${made.join('と')}を下書きで${done ? '作成しました' : '作成します'}（公開はしません）。`);
  if (c.exists > 0) lines.push(`前にインポート済みのもの ${c.exists} 件は${done ? '作成していません' : '作成しません'}。`);
  if (c.skip > 0) lines.push(`インポートできないもの ${c.skip} 件があります（理由は下の一覧）。`);
  if (c.images > 0) lines.push(`画像 ${c.images} 枚は仮の写真${done ? 'にしました' : 'で入ります'}。仮の写真のままでは公開できないので、ページごとに差し替えてください。`);
  if (c.notes > 0) lines.push(`修正が必要な箇所が ${c.notes} か所あります。`);
  // The pages made with a page builder, by their count (wp-import.md §4.4): not to be lost among each page's notes.
  const built = builtPages(report);
  if (built > 0) lines.push(`ページビルダーで作られたページが ${built} 件あります。ビルダーの配置・部品・見た目は変換できないため、本文に残っていた文と画像だけを${done ? 'インポートしました' : 'インポートします'}（一覧の「ページビルダー」）。`);
  if (report.listsDropped) {
    // Still too large without its pages: the lists of names went too (their numbers stay, termLines).
    lines.push('報告が大きいため、ページの一覧と、インポートしなかったもの（フォーム・カスタムフィールドなど）の一覧は省きました。');
  } else {
    if (report.trimmed) lines.push('報告が大きいため、ページごとの修正が必要な箇所と画像、カテゴリーとタグの名前は、一部だけを表示しています（件数はすべて数えています）。');
    if (report.itemsTrimmed) lines.push(report.items.length > 0 ? '報告が大きいため、下の一覧には一部のページだけを表示しています。' : '報告が大きいため、ページの一覧は省きました。');
  }
  return lines;
}

/** Whether the check found anything to make (「下書きとしてインポート」 can be pressed). */
export const hasWork = (report) => report.counts.create > 0;

/** The label of the check's list: how many are made and not, as counted (the list may show some). */
export function checkListLabel(report) {
  const c = report.counts;
  const not = c.exists + c.skip;
  return `作成するものの一覧（${c.create} 件）${not > 0 ? `・作成しないもの（${not} 件）` : ''}`;
}

/** What the list of the pages made says when it lists none: none made, or a report too large to list them. */
export const noPagesWords = (report) => (report.counts.create > 0 ? '報告が大きいため、ページの一覧は省きました。' : '作成したページはありません。');

/**
 * A page's notes grouped by kind, in the order they first come: its label, how many, the server's
 * sentence, and up to `max` details with where they are (「見出し「…」の下」).
 */
export function groupNotes(notes, max = 3) {
  const groups = new Map();
  for (const n of notes) {
    const g = groups.get(n.kind) ?? { kind: n.kind, label: KIND_LABELS[n.kind] ?? n.kind, message: n.message, count: 0, details: [] };
    g.count += 1;
    if (g.details.length < max && (n.detail || n.near)) g.details.push(detailLine(n));
    groups.set(n.kind, g);
  }
  return [...groups.values()];
}

/** One note's detail and place, as a line. */
export function detailLine(note) {
  const where = note.near ? `見出し「${note.near}」の下` : '';
  if (note.detail && where) return `${note.detail}（${where}）`;
  return note.detail || where;
}

/** The pages made (or to be made), with what to fix on each first and those with nothing after. */
export function madeItems(report) {
  const made = report.items.filter((i) => i.action === 'create');
  const work = (i) => i.notes.length + imagesOf(i);
  return [...made.filter((i) => work(i) > 0), ...made.filter((i) => work(i) === 0)];
}

/** How many pictures a page has (the report lists the first 50 of them). */
export const imagesOf = (item) => item.imageCount ?? item.images?.length ?? 0;

/** The items not made, with why (taken in before, or not taken in). */
export const otherItems = (report) => report.items.filter((i) => i.action !== 'create');

/** A page's link in the editor. */
export const editorHref = (item) => `index.html#p=${encodeURIComponent(item.id)}`;

/** A page's line under its title: kind, WordPress's status, who wrote it, the new address. */
export function itemMeta(item) {
  const parts = [typeWord(item.type)];
  if (item.status) parts.push(`WordPress では${statusWord(item.status)}`);
  if (item.author) parts.push(`作成者：${item.author}`);
  if (item.address) parts.push(item.address);
  return parts.join('・');
}

/** The old and new addresses of what was (or will be) at a new address, the changed ones first. */
export function addressRows(report) {
  const rows = report.items
    .filter((i) => i.action !== 'skip' && i.address)
    .map((i) => ({ title: i.title, type: typeWord(i.type), old: readable(i.oldPath ?? i.oldUrl), oldUrl: i.oldUrl, address: i.address, same: i.same === true }));
  return [...rows.filter((r) => !r.same), ...rows.filter((r) => r.same)];
}

/** An address as people read it: %e4%bc%9a… as the words it is (as it was, when it is not that). */
export function readable(address) {
  try {
    return decodeURI(address);
  } catch {
    return address;
  }
}

/** Every picture of the report, with the page it is on. */
export function imageRows(report) {
  const rows = [];
  for (const i of report.items) {
    for (const img of i.images ?? []) {
      // (A picture of ACF's: the field's name, wp-plugin-data.md §9.11 の 9.)
      const where = img.where === 'featured' ? 'アイキャッチ' : img.where === 'acf' ? `カスタムフィールド「${img.near ?? ''}」` : (img.near ? `見出し「${img.near}」の下` : '本文');
      rows.push({ page: i.title, id: i.id, url: img.url, alt: img.alt, where });
    }
    const more = imagesOf(i) - (i.images?.length ?? 0);
    if (more > 0) rows.push({ page: i.title, id: i.id, url: `ほか ${more} 枚（一覧は 1 ページ 50 枚まで）`, alt: '', where: '' });
  }
  return rows;
}

/** What the export has that was not taken in, one line each. */
export function othersLines(others) {
  const lines = [];
  if (others.comments > 0) lines.push(`コメント ${others.comments} 件（WebGenEngine にはまだコメントの機能がありません）`);
  if (others.forms?.length > 0) lines.push(`Contact Form 7 のフォーム ${others.forms.length} 個（${others.forms.join('、')}）。お問い合わせフォームの部品で作成してください`);
  if (others.menus > 0) lines.push(`メニューの項目 ${others.menus} 個。ヘッダーのメニューで作成してください`);
  if (others.customFields?.length > 0) lines.push(`カスタムフィールド：${others.customFields.map((f) => `${f.key}（${f.count} 件）`).join('、')}`);
  if (others.types?.length > 0) lines.push(`ほかの投稿タイプ：${others.types.map((t) => `${t.type}（${t.count} 件）`).join('、')}`);
  if (others.theme > 0) lines.push(`テーマ・設定のデータ ${others.theme} 件`);
  const statuses = Object.entries(others.statuses ?? {}).filter(([, n]) => n > 0);
  if (statuses.length > 0) lines.push(`WordPress のゴミ箱などにあるもの ${statuses.reduce((s, [, n]) => s + n, 0)} 件`);
  return lines;
}

/** Why a category or tag was not made (Taxonomy's reasons). */
const TERM_REASONS = { 'too-many': 'カテゴリー・タグはそれぞれ 2,000 個まで', 'too-many-at-once': '1 回のインポートで作成するのは、それぞれ 500 個まで', 'invalid-name': '名前が空' };

/** Names, 30 at most, then how many more (of total, when the report lists only some). */
const someNames = (names, total = names.length) => total > Math.min(30, names.length) ? `${names.slice(0, 30).join('、')} ほか ${total - Math.min(30, names.length)} 個` : names.join('、');

/**
 * The file's categories and tags and what the import does with them (wp-import.md §8): made or
 * there already, given to how many posts, what is left out or cut. done: said of an import made
 * (else of the check). How many: the result's numbers, as a report too large lists some names or
 * none (WpImport's fitReport). A report of before 2026-12-10 has no "result": the names alone.
 */
export function termLines(terms, done = true) {
  const r = terms?.result;
  const isDefault = (t) => r?.default && t.slug === 'uncategorized';
  const cats = (terms?.category ?? []).filter((t) => !isDefault(t)).map((t) => t.name);
  const tags = (terms?.post_tag ?? []).map((t) => t.name);
  const catCount = r?.category?.count ?? cats.length;
  const tagCount = r?.tag?.count ?? tags.length;
  if (catCount === 0 && tagCount === 0 && !r?.default) return [];
  if (r && !r.usable) return ['このサイトでは、カテゴリーとタグを付けられません。'];
  const given = r && r.posts > 0;
  const counted = (label, names, total, n) => {
    if (total === 0) return [];
    const how = given ? `（${done ? '作成' : '新しく作成'} ${n.made} 個・既存 ${n.found} 個）` : '';
    return [`${label} ${total} 個${how}${names.length > 0 ? `：${someNames(names, total)}` : ''}`];
  };
  const lines = [...counted('カテゴリー', cats, catCount, r?.category), ...counted('タグ', tags, tagCount, r?.tag)];
  if ((catCount > 0 && cats.length === 0) || (tagCount > 0 && tags.length === 0)) lines.push('報告が大きいため、カテゴリーとタグの名前の一覧は省きました。');
  if (!r) return lines;
  if (given) lines.push(`記事 ${r.posts} 件に${done ? '付けました' : '付けます'}。`);
  else if (catCount > 0 || tagCount > 0) lines.push(`カテゴリーとタグを付ける記事が無いため、${done ? '作成していません' : '作成しません'}（インポート済みの記事には、カテゴリーとタグが 1 つも無いときだけ付けます）。`);
  if (given && r.unused > 0) lines.push(`記事に使われていないカテゴリー・タグ ${r.unused} 個は、作成${done ? 'していません' : 'しません'}。`);
  if (given && r.deepCut > 0) lines.push(`階層が 10 段を超える ${r.deepCut} 個は、一番上の階層に作成${done ? 'しました' : 'します'}。`);
  if (r.default) lines.push(`WordPress の既定のカテゴリー「未分類」は作成${done ? 'していません' : 'しません'}。`);
  if (given && r.shortened > 0) lines.push(`名前が 80 文字を超える ${r.shortened} 個は、80 文字で切り${done ? 'ました' : 'ます'}。`);
  if (given && r.cut > 0) lines.push(`カテゴリー 20 個・タグ 50 個を超える記事 ${r.cut} 件は、多い分を付け${done ? 'ていません' : 'ません'}。`);
  if (r.skippedCount > 0) {
    const named = r.skipped.map((s) => `${s.name}（${TERM_REASONS[s.reason] ?? s.reason}）`);
    lines.push(`作成${done ? 'できなかった' : 'できない'}もの ${r.skippedCount} 個：${someNames(named)}${r.skippedCount > named.length ? ` ほか ${r.skippedCount - named.length} 個` : ''}`);
  }
  if (r.rebuilt === true) lines.push(`公開中の記事 ${r.published} 件のページと、カテゴリー・タグの一覧のページを更新しました。`);
  if (r.rebuilt === false) lines.push('公開中のページへの反映に失敗しました。カテゴリーとタグを付けた公開中の記事を開いて、もう一度公開してください。');
  return lines;
}

/**
 * What the import does with the old addresses (redirects.md §2), one line each: the redirects made
 * (or to make), those made before, those sent on by a page only, those that cannot be, those past the
 * limit. Null redirects (a report of before 2026-12-11, or a site that keeps none): nothing.
 */
export function redirectLines(r, done) {
  if (!r) return [];
  const lines = [];
  if (r.made > 0) lines.push(`旧アドレスからの転送を ${r.made} 件${done ? '作成しました' : '作成します'}。転送先を公開すると、転送が始まります。`);
  if (r.kept > 0) lines.push(`旧アドレスからの転送 ${r.kept} 件は、前のインポートで作成済みです。`);
  if (r.pageOnly > 0) lines.push(`転送のうち ${r.pageOnly} 件は、日本語などを含むアドレスのためサーバーの設定に書けず、案内ページだけで転送します。`);
  if (r.none > 0) lines.push(`「?」を含むアドレス（?p=12 など）と、別のサイトのアドレス ${r.none} 件は、転送できません。`);
  if (r.full > 0) lines.push(`転送は 10,000 件までのため、${r.full} 件は作成${done ? 'できませんでした' : 'できません'}。`);
  return lines;
}

/** The note above the old and new addresses: whether the import sends the old ones on. */
export function addressHint(report) {
  if (!report.redirects) return '同じドメインで WebGenEngine に切り替えるとき、アドレスが変わるページは旧アドレスからの転送をサーバーで設定してください。';
  return 'アドレスが変わるものは、旧アドレスからの転送を作成しました。転送先を公開すると、旧アドレスを開いた人を新しいアドレスへ移動させます。';
}

/** What to do next after an import, from its report. */
export function nextSteps(report) {
  // A report too large to list the pages made (noPagesWords) sends to the list of posts and pages.
  const unlisted = report.counts.create > 0 && madeItems(report).length === 0;
  const steps = [unlisted ? '作成した記事・ページを一覧の画面から開き、修正が必要な箇所を確認してから公開してください。' : '下の一覧から各ページを開き、修正が必要な箇所を確認してから公開してください。'];
  if (report.counts.images > 0) steps.push('仮の写真は、選択して設定欄の「画像を選択…」か「メディアから選択…」で差し替えます。旧サイトの画像を先に「メディア」の画面でまとめてアップロードしておくと、「メディアから選択…」で選べます（旧サイトの画像のアドレスは下の「画像の一覧」にあります）。');
  if (report.redirects) {
    if (report.redirects.made + report.redirects.kept > 0) steps.push('旧アドレスからの転送は、転送先を公開すると始まります。「アドレスの転送」の画面で確認・削除できます。');
  } else if (addressRows(report).some((r) => !r.same)) steps.push('アドレスが変わったページは、旧アドレスからの転送をサーバーで設定してください（「アドレスの対応表」）。');
  if (report.others?.menus > 0) steps.push('メニューはインポートしていません。ヘッダーのメニューを作成してください。');
  if (builtPages(report) > 0) steps.push('ページビルダーで作られたページは、元のページと比べて、エディタで部品を追加してください。');
  return steps;
}

/** The pages made with a page builder, as counted (the report's notes by kind: its list may show some). */
const builtPages = (report) => Number(report?.noteKinds?.['page-builder'] ?? 0);

/** A past import's line: when, who, which file, how many made. */
export function runLabel(run, now = new Date()) {
  const d = new Date(run.at);
  const pad = (n) => String(n).padStart(2, '0');
  const day = d.getFullYear() === now.getFullYear() ? `${d.getMonth() + 1}月${d.getDate()}日` : `${d.getFullYear()}年${d.getMonth() + 1}月${d.getDate()}日`;
  const who = run.by === '#command-line' ? 'コマンドライン' : run.by;
  return `${day} ${pad(d.getHours())}:${pad(d.getMinutes())}　${run.file}（${who}・作成 ${run.created} 件${run.already > 0 ? `・インポート済み ${run.already} 件` : ''}）`;
}

/** The words for the server's refusal of a check or an import. */
export function refusalWords(res) {
  if (typeof res?.message === 'string' && res.message !== '') return res.message;
  if (res?.reason === 'forbidden') return 'この画面は管理者だけが利用できます。';
  if (res?.reason === 'network') return 'サーバーに接続できませんでした。接続を確認して、もう一度試してください。ファイルは選択したままです。';
  if (res?.reason === 'blocked') return 'サーバーに拒否されました。サーバーの防御機能（WAF）が止めたか、ファイルが大きすぎた可能性があります。';
  return 'インポートできませんでした。もう一度試してください。';
}

// An import's mark, as the server makes it (WpImport.php, ImportSteps::ID): 16 random bytes as hex.
const STEP_MARK = /^[0-9a-f]{32}$/;

/**
 * A check or an import sent (POST /api/import, `body`), then, where the server's time limit is short
 * and it reads and converts in steps (wp-import.md §13), each next request by the mark it answered
 * (POST /api/import/steps/{mark}) until the last, which brings the report; `onStep` is told how far it
 * is ({ done, total }) between them. The last answer is given as it came: the report, or a refusal
 * (one halfway: the server kept nothing). An answer not as the server makes it (a mark not of its
 * form, no further than the one before) stops it there, said as an import that failed.
 *
 * A next request stopped by the server (an answer not the API's, 5xx: its time limit, a gateway that
 * gave up) is sent again once by its mark: stopped before the COMMIT, it writes again; after, the
 * server answers what was written. Stopped again, or refused by another answer not the API's (a WAF),
 * the import is cancelled (another admin's need not wait 15 minutes) and, where stopped, said so: as
 * one that may have been written, never as a WAF's refusal (the review of #319). The first request
 * stopped is never sent again (it has no mark, and may have written).
 */
export async function inSteps(call, body, onStep = () => {}) {
  let res = await call('/import', body);
  if (stoppedHere(res)) return stopped(body);
  let before = -1;
  while (res?.ok === true && res.more === true) {
    const { step, done, total } = res;
    if (typeof step !== 'string' || !STEP_MARK.test(step)) return { ok: false, reason: 'steps' };
    if (!Number.isInteger(done) || !Number.isInteger(total) || done <= before || done > total) {
      await call(`/import/steps/${step}/cancel`, {});
      return { ok: false, reason: 'steps' };
    }
    before = done;
    onStep({ done, total });
    res = await call(`/import/steps/${step}`, {});
    if (stoppedHere(res)) res = await call(`/import/steps/${step}`, {});
    if (res?.reason === 'blocked') {
      await call(`/import/steps/${step}/cancel`, {});
      if (stoppedHere(res)) return stopped(body);
    }
  }
  return res;
}

// An answer not the API's of a status 5xx: the request stopped by the server (its time limit).
const stoppedHere = (res) => res?.reason === 'blocked' && Number.isInteger(res.status) && res.status >= 500;

function stopped(body) {
  const message = body?.dryRun === true
    ? 'サーバーの時間の上限などで、事前チェックが途中で止まりました。何も作成していません。もう一度試してください。'
    : 'サーバーの時間の上限などで、インポートが途中で止まりました。最後の書き込みの途中で止まったときは、作成されていることがあります。記事・ページの一覧か、この画面を開き直して「過去のインポート」で確かめてから、もう一度試してください。';
  return { ok: false, reason: 'stopped', message };
}

/** How far an import in steps is: the pages converted of those to make (「4 / 12 件」), or '' when not said. */
export function stepWords(step) {
  const { done, total } = step ?? {};
  if (!Number.isInteger(done) || !Number.isInteger(total) || total <= 0) return '';
  return `${Math.min(Math.max(done, 0), total)} / ${total} 件`;
}
