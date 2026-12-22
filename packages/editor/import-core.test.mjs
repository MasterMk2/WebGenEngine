// node --test packages/editor/import-core.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
  KIND_LABELS, addressRows, checkListLabel, detailLine, editorHref, fileProblem, groupNotes, hasWork, imageRows, imagesOf, itemMeta, madeItems, nextSteps, noPagesWords, otherItems,
  othersLines, refusalWords, runLabel, sizeLabel, statusWord, summaryLines, termLines, typeWord, redirectLines, addressHint, inSteps, stepWords,
} from './import-core.mjs';

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
/** A word as the Japanese table has it (words/ja/<group>.json). */
const japanese = (key) => JSON.parse(read(`./words/ja/${key.split('.')[0]}.json`))[key];
const english = (key) => JSON.parse(read(`./words/en/${key.split('.')[0]}.json`))[key];

// A report in the server's shape (WpImport.php, wp-import.md §5), made up.
const note = (kind, detail = '', near = '') => ({ kind, message: `${kind} の説明`, detail, near });
const report = {
  counts: { posts: 3, pages: 3, create: 4, exists: 1, skip: 1, images: 3, notes: 5 },
  items: [
    { wp: 1, type: 'post', kind: 'post', status: 'publish', title: '記事 1', author: '合成 店長', action: 'create', id: '20240510-ab12', address: '/blog/20240510-ab12/', oldUrl: 'https://old.example.com/2024/05/10/one/', oldPath: '/2024/05/10/one/', notes: [note('shortcode', '[gallery]', '見出し'), note('shortcode', '[box]', '見出し'), note('old-link', 'https://old.example.com/x/')], images: [{ url: 'https://old.example.com/a.jpg', alt: 'a', where: 'featured', near: '' }, { url: 'https://old.example.com/b.jpg', alt: '', where: 'body', near: '見出し' }] },
    { wp: 2, type: 'post', kind: 'post', status: 'draft', title: '記事 2', author: '', action: 'create', id: '20240511-cd34', address: '/blog/20240511-cd34/', oldUrl: 'https://old.example.com/?p=2', oldPath: '/?p=2', notes: [], images: [] },
    { wp: 3, type: 'page', kind: 'page', status: 'publish', title: '会社案内', action: 'create', id: 'company-index', address: '/company/', oldUrl: 'https://old.example.com/company/', oldPath: '/company/', same: true, notes: [], images: [] },
    { wp: 4, type: 'page', kind: 'page', status: 'private', title: '会社概要', action: 'create', id: 'page-4-index', address: '/page-4/', oldUrl: 'https://old.example.com/%e4%bc%9a/', oldPath: '/%e4%bc%9a/', same: false, notes: [note('path-changed', '/%e4%bc%9a/'), note('was-private')], images: [{ url: 'https://old.example.com/c.jpg', alt: 'c', where: 'body', near: '' }] },
    { wp: 5, type: 'page', kind: 'page', status: 'publish', title: '前から', action: 'exists', reason: 'exists', message: '前にインポート済みです。', id: 'about-index', address: '/about/', oldUrl: 'https://old.example.com/about/', oldPath: '/about/', same: true, notes: [], images: [] },
    { wp: 6, type: 'post', status: 'publish', title: '重複', action: 'skip', reason: 'duplicate', message: '同じ記事・ページがファイルの中に 2 つあります。最初のものだけをインポートします。', oldUrl: 'https://old.example.com/six/', notes: [], images: [] },
  ],
  others: { comments: 2, attachments: 3, reusable: 0, menus: 4, theme: 1, forms: ['お問い合わせ'], customFields: [{ key: 'price', count: 2 }], types: [{ type: 'event', count: 1 }], statuses: { trash: 2 } },
  terms: { category: [{ name: 'お知らせ', slug: 'news', parent: '', description: '' }], post_tag: [{ name: 'イベント', slug: 'event', parent: '', description: '' }, { name: '季節', slug: '%e5%ad%a3', parent: '', description: '' }], other: [] },
};

test('the summary says what is made, what was before, what is not, the pictures and the places to fix', () => {
  assert.deepEqual(summaryLines(report, false), [
    '記事 2 件とページ 2 件を下書きで作成します（公開はしません）。',
    '前にインポート済みのもの 1 件は作成しません。',
    'インポートできないもの 1 件があります（理由は下の一覧）。',
    '画像 3 枚は仮の写真で入ります。仮の写真のままでは公開できないので、ページごとに差し替えてください。',
    '修正が必要な箇所が 5 か所あります。',
  ]);
  assert.equal(summaryLines(report, true)[0], '記事 2 件とページ 2 件を下書きで作成しました（公開はしません）。');
  // After the import, what became of the pictures is said as done.
  assert.equal(summaryLines(report, true)[3], '画像 3 枚は仮の写真にしました。仮の写真のままでは公開できないので、ページごとに差し替えてください。');
  const none = { counts: { posts: 1, pages: 0, create: 0, exists: 1, skip: 0, images: 0, notes: 0 }, items: [report.items[4]] };
  assert.deepEqual(summaryLines(none, false), ['作成するものはありません。', '前にインポート済みのもの 1 件は作成しません。']);
  assert.equal(hasWork(report), true);
  assert.equal(hasWork(none), false);
});

test('a page\'s notes are grouped by kind, with how many and where', () => {
  const groups = groupNotes(report.items[0].notes);
  assert.deepEqual(groups.map((g) => [g.kind, g.label, g.count]), [['shortcode', 'ショートコード', 2], ['old-link', '旧サイトへのリンク', 1]]);
  assert.deepEqual(groups[0].details, ['[gallery]（見出し「見出し」の下）', '[box]（見出し「見出し」の下）']);
  assert.equal(groups[0].message, 'shortcode の説明');
  assert.equal(groupNotes([note('a', 'x'), note('a', 'y'), note('a', 'z')], 2)[0].details.length, 2);
  assert.equal(detailLine(note('x', '', '見出し')), '見出し「見出し」の下');
  assert.equal(detailLine(note('x')), '');
});

test('the pages made list those with something to fix first', () => {
  assert.deepEqual(madeItems(report).map((i) => i.wp), [1, 4, 2, 3]);
  assert.deepEqual(otherItems(report).map((i) => i.wp), [5, 6]);
  assert.equal(editorHref(report.items[0]), 'index.html#p=20240510-ab12');
  assert.equal(itemMeta(report.items[0]), '記事・WordPress では公開・作成者：合成 店長・/blog/20240510-ab12/');
  assert.equal(itemMeta(report.items[3]), 'ページ・WordPress では非公開・/page-4/');
});

test('addresses: the changed ones first, those taken in before too, not the ones left out', () => {
  const rows = addressRows(report);
  assert.deepEqual(rows.map((r) => [r.old, r.address, r.same]), [
    ['/2024/05/10/one/', '/blog/20240510-ab12/', false],
    ['/?p=2', '/blog/20240511-cd34/', false],
    ['/会/', '/page-4/', false],
    ['/company/', '/company/', true],
    ['/about/', '/about/', true],
  ]);
});

test('the pictures with their page and where they are', () => {
  assert.deepEqual(imageRows(report).map((r) => [r.page, r.url, r.where]), [
    ['記事 1', 'https://old.example.com/a.jpg', 'アイキャッチ'],
    ['記事 1', 'https://old.example.com/b.jpg', '見出し「見出し」の下'],
    ['会社概要', 'https://old.example.com/c.jpg', '本文'],
  ]);
});

test('what was not taken in, categories and tags, and what to do next', () => {
  assert.deepEqual(othersLines(report.others), [
    'コメント 2 件（WebGenEngine にはまだコメントの機能がありません）',
    'Contact Form 7 のフォーム 1 個（お問い合わせ）。お問い合わせフォームの部品で作成してください',
    'メニューの項目 4 個。ヘッダーのメニューで作成してください',
    'カスタムフィールド：price（2 件）',
    'ほかの投稿タイプ：event（1 件）',
    'テーマ・設定のデータ 1 件',
    'WordPress のゴミ箱などにあるもの 2 件',
  ]);
  assert.deepEqual(othersLines({ comments: 0, forms: [], menus: 0, customFields: [], types: [], theme: 0, statuses: {} }), []);
  assert.deepEqual(termLines(report.terms), ['カテゴリー 1 個：お知らせ', 'タグ 2 個：イベント、季節']);
  const steps = nextSteps(report);
  assert.equal(steps.length, 4);
  assert.match(steps[1], /^仮の写真は、選択して設定欄の「画像を選択…」か「メディアから選択…」で差し替えます。/);
  assert.match(steps[2], /転送/);
  assert.deepEqual(nextSteps({ counts: { images: 0 }, items: [report.items[2]], others: { menus: 0 } }), ['下の一覧から各ページを開き、修正が必要な箇所を確認してから公開してください。']);
});

test('the pages made with a page builder are said in the summary and what to do next, by their count (wp-import.md §4.4)', () => {
  const built = { ...report, counts: { ...report.counts, notes: 9 }, noteKinds: { ...report.noteKinds, 'page-builder': 2 } };
  const line = 'ページビルダーで作られたページが 2 件あります。ビルダーの配置・部品・見た目は変換できないため、本文に残っていた文と画像だけを';
  assert.ok(summaryLines(built, false).includes(`${line}インポートします（一覧の「ページビルダー」）。`));
  assert.ok(summaryLines(built, true).includes(`${line}インポートしました（一覧の「ページビルダー」）。`));
  assert.equal(nextSteps(built).at(-1), 'ページビルダーで作られたページは、元のページと比べて、エディタで部品を追加してください。');
  // None, or a report of before (no counts by kind): no line.
  assert.ok(!summaryLines(report, true).some((l) => l.includes('ページビルダー')) && !nextSteps(report).some((l) => l.includes('ページビルダー')));
  assert.ok(!summaryLines({ ...report, noteKinds: undefined }, true).some((l) => l.includes('ページビルダー')));
  assert.equal(KIND_LABELS['page-builder'], 'ページビルダー');
});

test('a chosen file: too big or empty is said before it is sent', () => {
  assert.equal(fileProblem({ size: 100 }, 1000), null);
  assert.match(fileProblem({ size: 9 * 1024 * 1024 }, 8 * 1024 * 1024), /^ファイルが大きすぎます（9 MB。画面からは 8 MB まで）/);
  assert.match(fileProblem({ size: 0 }, 1000), /空/);
  assert.match(fileProblem(null, 1000), /選択/);
  assert.equal(sizeLabel(512), '512 バイト');
  assert.equal(sizeLabel(320 * 1024), '320 KB');
  assert.equal(sizeLabel(1.5 * 1024 * 1024), '1.5 MB');
});

test('words: kinds, statuses, past imports, refusals', () => {
  assert.equal(typeWord('post'), '記事');
  assert.equal(typeWord('page'), 'ページ');
  assert.equal(statusWord('future'), '予約');
  assert.equal(statusWord('odd'), 'odd');
  const at = new Date(2026, 11, 10, 9, 5).getTime();
  assert.equal(runLabel({ at, by: 'chief', file: 'export.xml', created: 12, already: 0 }, new Date(2026, 11, 11)), '12月10日 09:05　export.xml（chief・作成 12 件）');
  assert.equal(runLabel({ at, by: '#command-line', file: 'a.xml', created: 0, already: 12 }, new Date(2027, 0, 1)), '2026年12月10日 09:05　a.xml（コマンドライン・作成 0 件・インポート済み 12 件）');
  assert.equal(refusalWords({ ok: false, reason: 'import-invalid', message: '壊れています' }), '壊れています');
  assert.match(refusalWords({ ok: false, reason: 'network' }), /接続/);
  assert.match(refusalWords({ ok: false, reason: 'forbidden' }), /管理者/);
});

test('every kind has a label', () => {
  for (const kind of ['shortcode', 'html', 'old-link', 'path-changed', 'was-private', 'became-top']) assert.ok(KIND_LABELS[kind], kind);
});

test('pictures of a page: the report lists 50, counts all; a trimmed report says so', () => {
  const big = { ...report.items[0], images: report.items[0].images, imageCount: 120 };
  assert.equal(imagesOf(big), 120);
  assert.equal(imagesOf(report.items[1]), 0);
  const rows = imageRows({ items: [big] });
  assert.equal(rows.length, 3);
  assert.equal(rows[2].url, 'ほか 118 枚（一覧は 1 ページ 50 枚まで）');
  assert.match(summaryLines({ ...report, trimmed: true }, true).at(-1), /一部だけを表示/);
  assert.equal(KIND_LABELS['terms-kept'], 'カテゴリー・タグ（付けていない）');
});

test('categories and tags: made, given, left out, as the check and the import say', () => {
  const result = { usable: true, category: { count: 1, made: 1, found: 0 }, tag: { count: 2, made: 1, found: 1 }, skipped: [{ kind: 'tag', name: 'タグ2001', reason: 'too-many' }], skippedCount: 1, shortened: 1, default: true, cut: 1, posts: 3, published: 1, rebuilt: true };
  const terms = { category: [{ name: '未分類', slug: 'uncategorized' }, { name: 'お知らせ', slug: 'news' }], post_tag: [{ name: 'イベント', slug: 'event' }, { name: '季節', slug: '%e5' }], result };
  assert.deepEqual(termLines(terms, false), [
    'カテゴリー 1 個（新しく作成 1 個・既存 0 個）：お知らせ',
    'タグ 2 個（新しく作成 1 個・既存 1 個）：イベント、季節',
    '記事 3 件に付けます。',
    'WordPress の既定のカテゴリー「未分類」は作成しません。',
    '名前が 80 文字を超える 1 個は、80 文字で切ります。',
    'カテゴリー 20 個・タグ 50 個を超える記事 1 件は、多い分を付けません。',
    '作成できないもの 1 個：タグ2001（カテゴリー・タグはそれぞれ 2,000 個まで）',
    '公開中の記事 1 件のページと、カテゴリー・タグの一覧のページを更新しました。',
  ]);
  assert.equal(termLines(terms, true)[2], '記事 3 件に付けました。');
  assert.deepEqual(termLines({ ...terms, result: { ...result, posts: 0, rebuilt: undefined, skippedCount: 0 } }, true).slice(2, 3), ['カテゴリーとタグを付ける記事が無いため、作成していません（インポート済みの記事には、カテゴリーとタグが 1 つも無いときだけ付けます）。']);
  // A trimmed report lists some names; the numbers are the result's.
  assert.equal(termLines({ category: [], post_tag: [{ name: 'a', slug: 'a' }, { name: 'b', slug: 'b' }], result: { ...result, category: { count: 0, made: 0, found: 0 }, tag: { count: 5000, made: 2000, found: 0 } } })[0], 'タグ 5000 個（作成 2000 個・既存 0 個）：a、b ほか 4998 個');
  assert.deepEqual(termLines({ ...terms, result: { ...result, usable: false } }), ['このサイトでは、カテゴリーとタグを付けられません。']);
  assert.match(termLines({ ...terms, result: { ...result, rebuilt: false } }).at(-1), /反映に失敗/);
  const many = Array.from({ length: 35 }, (_, i) => ({ name: `t${i}`, slug: `t${i}` }));
  assert.match(termLines({ category: [], post_tag: many })[0], /^タグ 35 個：t0、.*t29 ほか 5 個$/);
  assert.deepEqual(termLines({ category: [], post_tag: [], other: [] }), []);
});

test('categories and tags only the posts use are made: the rest, levels and the limit of one import said', () => {
  const result = { usable: true, category: { count: 3000, made: 10, found: 0 }, tag: { count: 550, made: 500, found: 0 }, skipped: [{ kind: 'tag', name: '記事10のタグ0', reason: 'too-many-at-once' }], skippedCount: 50, unused: 2990, deepCut: 1, shortened: 0, default: false, cut: 0, posts: 11, published: 0 };
  const lines = termLines({ category: [{ name: 'c0', slug: 'c0' }], post_tag: [{ name: 't0', slug: 't0' }], result }, true);
  assert.ok(lines.includes('記事に使われていないカテゴリー・タグ 2990 個は、作成していません。'));
  assert.ok(lines.includes('階層が 10 段を超える 1 個は、一番上の階層に作成しました。'));
  assert.ok(lines.includes('作成できなかったもの 50 個：記事10のタグ0（1 回のインポートで作成するのは、それぞれ 500 個まで） ほか 49 個'));
  assert.equal(KIND_LABELS['unread-block'], 'ブロックの区切り（読めない所）');
});

test('the redirects of the old addresses (redirects.md §2): made, made before, by a page only, none, past the limit', () => {
  const r = { made: 7, kept: 2, pageOnly: 3, none: 2, full: 1 };
  assert.deepEqual(redirectLines(r, false), [
    '旧アドレスからの転送を 7 件作成します。転送先を公開すると、転送が始まります。',
    '旧アドレスからの転送 2 件は、前のインポートで作成済みです。',
    '転送のうち 3 件は、日本語などを含むアドレスのためサーバーの設定に書けず、案内ページだけで転送します。',
    '「?」を含むアドレス（?p=12 など）と、別のサイトのアドレス 2 件は、転送できません。',
    '転送は 10,000 件までのため、1 件は作成できません。',
  ]);
  assert.equal(redirectLines(r, true)[0], '旧アドレスからの転送を 7 件作成しました。転送先を公開すると、転送が始まります。');
  assert.deepEqual(redirectLines({ made: 0, kept: 0, pageOnly: 0, none: 0, full: 0 }, true), []);
  // A report of before (or of a site that keeps none): nothing said, and the old advice stays.
  assert.deepEqual(redirectLines(undefined, true), []);
  assert.match(addressHint(report), /サーバーで設定してください/);
  assert.match(nextSteps(report)[2], /サーバーで設定/);
  const withRedirects = { ...report, redirects: r };
  assert.match(addressHint(withRedirects), /転送を作成しました/);
  assert.ok(nextSteps(withRedirects).some((s) => s.includes('「アドレスの転送」の画面')) && !nextSteps(withRedirects).some((s) => s.includes('サーバーで設定')));
});

test('a report too large lists no page and no name: what is made, and the categories and tags, are said from its numbers (third review, L2)', () => {
  // As WpImport's fitReport leaves the review's file (9,000 other taxonomies, one post): no page, no name, the numbers whole.
  const result = { usable: true, category: { count: 1, made: 1, found: 0 }, tag: { count: 1, made: 1, found: 0 }, skipped: [], skippedCount: 0, unused: 0, deepCut: 0, shortened: 0, default: false, cut: 0, posts: 1, published: 0 };
  const dropped = {
    counts: { posts: 1, pages: 0, create: 1, createPosts: 1, createPages: 0, exists: 0, skip: 0, images: 0, notes: 0 },
    items: [], trimmed: true, itemsTrimmed: true, listsDropped: true,
    others: { comments: 0, attachments: 0, reusable: 0, menus: 0, theme: 0, forms: [], customFields: [], types: [], statuses: [] },
    terms: { category: [], post_tag: [], other: [], result },
  };
  assert.deepEqual(summaryLines(dropped, false), [
    '記事 1 件を下書きで作成します（公開はしません）。',
    '報告が大きいため、ページの一覧と、インポートしなかったもの（フォーム・カスタムフィールドなど）の一覧は省きました。',
  ]);
  assert.equal(summaryLines(dropped, true)[0], '記事 1 件を下書きで作成しました（公開はしません）。');
  assert.equal(hasWork(dropped), true);
  assert.deepEqual(termLines(dropped.terms, true), [
    'カテゴリー 1 個（作成 1 個・既存 0 個）',
    'タグ 1 個（作成 1 個・既存 0 個）',
    '報告が大きいため、カテゴリーとタグの名前の一覧は省きました。',
    '記事 1 件に付けました。',
  ]);
  assert.equal(termLines(dropped.terms, false)[0], 'カテゴリー 1 個（新しく作成 1 個・既存 0 個）');
  // A published post given them, and the site not written again: said too.
  assert.match(termLines({ ...dropped.terms, result: { ...result, published: 1, rebuilt: false } }, true).at(-1), /反映に失敗/);
  // The list's label and its empty line say the numbers too, not the list's length.
  assert.equal(checkListLabel(dropped), '作成するものの一覧（1 件）');
  assert.equal(checkListLabel(report), '作成するものの一覧（4 件）・作成しないもの（2 件）');
  assert.equal(noPagesWords(dropped), '報告が大きいため、ページの一覧は省きました。');
  assert.equal(noPagesWords({ ...dropped, counts: { ...dropped.counts, create: 0, createPosts: 0 } }), '作成したページはありません。');
  // The pages listed in none (the names kept): said apart.
  assert.deepEqual(summaryLines({ ...dropped, listsDropped: false }, true).slice(1), [
    '報告が大きいため、ページごとの修正が必要な箇所と画像、カテゴリーとタグの名前は、一部だけを表示しています（件数はすべて数えています）。',
    '報告が大きいため、ページの一覧は省きました。',
  ]);
  // What to do next does not send to a list left out.
  assert.equal(nextSteps(dropped)[0], '作成した記事・ページを一覧の画面から開き、修正が必要な箇所を確認してから公開してください。');
  assert.equal(nextSteps(report)[0], '下の一覧から各ページを開き、修正が必要な箇所を確認してから公開してください。');
  // A report kept before the numbers by kind (2026-12-11) is counted from its list, as it was.
  assert.equal(summaryLines({ ...report, counts: { ...report.counts, createPosts: undefined, createPages: undefined } }, true)[0], '記事 2 件とページ 2 件を下書きで作成しました（公開はしません）。');
});

test('the screen says what the server says (third review, L3): インポート・エクスポート, the details after the sentence', () => {
  const html = read('./import.html');
  assert.doesNotMatch(html, /書き出/);
  // The migration plugin's zip is chosen in the same field (classic-theme-import.md E3a).
  assert.match(html, /<label for="file"[^>]*>WordPress のエクスポートファイル（\.xml）、または移行用プラグインの zip<\/label>/);
  assert.doesNotMatch(fileProblem({ size: 0 }, 1000), /書き出/);
  const big = fileProblem({ size: 9 * 1024 * 1024 }, 8 * 1024 * 1024);
  assert.doesNotMatch(big, /書き出/);
  assert.ok(big.endsWith('大きなファイルは、サーバー管理者がコマンドラインでインポートできます（詳細: --import-wxr）。'), big);
  // When this PHP cannot read an export (or a theme's files), the screen says the server's own refusal.
  const tables = (lang) => ({ ...JSON.parse(read(`../server/words/${lang}/import.json`)), ...JSON.parse(read(`../server/words/${lang}/import-theme.json`)) });
  const refusal = (file, lang) => tables(lang)[read(`../server/${file}`).match(/refusal\('import-unavailable', Words::say\('([^']+)'\)\)/)[1]];
  for (const [screen, key, server] of [['./import.mjs', 'import.status.no-reader', 'WpImport.php'], ['./theme-parts.mjs', 'theme-parts.unavailable', 'WpThemeParts.php']]) {
    const said = refusal(server, 'ja');
    assert.doesNotMatch(said.split('（詳細:')[0], /XML|DOM|HTML/, server);
    assert.ok(read(screen).includes(`words('${key}')`), `${screen} says ${key}`);
    assert.equal(japanese(key), said, `${screen} says ${said}`);
    assert.equal(english(key), refusal(server, 'en'), `${screen} says it in English too`);
  }
  // The note of a frame not taken in is named apart from an embed made a link, in words.
  assert.doesNotMatch(KIND_LABELS.iframe, /iframe/i);
  assert.notEqual(KIND_LABELS.iframe, KIND_LABELS.embed);
});

test('the screen\'s own line of the placeholder photos ends as the server\'s notes beside it do (third review, L7)', () => {
  for (const [file, key] of [['./import.mjs', 'import.fix.placeholder-line'], ['./theme-parts.mjs', 'theme-parts.part.placeholder-line']]) {
    assert.ok(read(file).includes(`wordsParts('${key}'`), `${file} says ${key}`);
    assert.match(japanese(key), /：公開する前に、本物の(?:写真|画像)に差し替えてください。$/, file);
  }
});

// An import in steps (wp-import.md §13): where the server's time limit is short, it answers "more" with
// its mark until the last request, which brings the report. A server that does not need it answers at once.
const MARK = 'a1'.repeat(16);
/** A made-up `call` answering in turn; the requests it was asked kept. */
function caller(answers) {
  const asked = [];
  const call = async (path, body) => {
    asked.push([path, body]);
    return answers.shift() ?? { ok: false, reason: 'network' };
  };
  return { call, asked };
}

test('an import in steps: each next request by its mark, how far it is said, the last answer as it came', async () => {
  const body = { name: 'export.xml', data: 'PD94', dryRun: false };
  const last = { ok: true, run: 3, report: { counts: { create: 5 } } };
  const { call, asked } = caller([{ ok: true, more: true, step: MARK, done: 2, total: 5 }, { ok: true, more: true, step: MARK, done: 5, total: 5 }, last]);
  const seen = [];
  const res = await inSteps(call, body, (s) => seen.push(s));
  assert.equal(res, last);
  assert.deepEqual(asked, [['/import', body], [`/import/steps/${MARK}`, {}], [`/import/steps/${MARK}`, {}]]);
  assert.deepEqual(seen, [{ done: 2, total: 5 }, { done: 5, total: 5 }]);
  // At once (no record of the limits): one request, nothing said of steps.
  const once = caller([last]);
  const none = [];
  assert.equal(await inSteps(once.call, body, (s) => none.push(s)), last);
  assert.equal(once.asked.length, 1);
  assert.deepEqual(none, []);
});

test('an import in steps: a refusal or a lost connection halfway is the answer; an answer not as the server makes it stops it', async () => {
  const busy = { ok: false, reason: 'import-busy', message: 'インポートの途中で、ほかの画面でページが作成されたか、サイトの設定が変わりました。' };
  const halfway = caller([{ ok: true, more: true, step: MARK, done: 1, total: 3 }, busy]);
  assert.equal(await inSteps(halfway.call, {}), busy);
  const lost = caller([{ ok: true, more: true, step: MARK, done: 1, total: 3 }, { ok: false, reason: 'network' }]);
  assert.equal((await inSteps(lost.call, {})).reason, 'network');
  // A mark not of the form is never put in a path.
  const odd = caller([{ ok: true, more: true, step: '../x', done: 1, total: 3 }]);
  const res = await inSteps(odd.call, {});
  assert.equal(res.ok, false);
  assert.equal(odd.asked.length, 1);
  assert.equal(refusalWords(res), 'インポートできませんでした。もう一度試してください。');
  // No further than the answer before (the server always goes on): cancelled there, not asked again.
  const stuck = caller([{ ok: true, more: true, step: MARK, done: 2, total: 3 }, { ok: true, more: true, step: MARK, done: 2, total: 3 }, { ok: true }]);
  assert.equal((await inSteps(stuck.call, {})).ok, false);
  assert.deepEqual(stuck.asked.slice(1), [[`/import/steps/${MARK}`, {}], [`/import/steps/${MARK}/cancel`, {}]]);
  const uncounted = caller([{ ok: true, more: true, step: MARK, done: 2 }, { ok: true }]);
  assert.equal((await inSteps(uncounted.call, {})).ok, false);
  assert.deepEqual(uncounted.asked.slice(1), [[`/import/steps/${MARK}/cancel`, {}]]);
});

test('an import in steps stopped by the server (a 5xx not the API\'s: its time limit): sent again once by its mark, then cancelled and said as stopped (the review of #319)', async () => {
  const more = { ok: true, more: true, step: MARK, done: 2, total: 2 };
  const last = { ok: true, run: 3, report: { counts: { create: 2 } } };
  const gateway = { ok: false, reason: 'blocked', status: 504 };
  // Once: the same request again (before COMMIT it writes again; after, the server answers what was written).
  const once = caller([more, gateway, last]);
  assert.equal(await inSteps(once.call, { dryRun: false }), last);
  assert.deepEqual(once.asked.slice(1), [[`/import/steps/${MARK}`, {}], [`/import/steps/${MARK}`, {}]]);
  // Twice: cancelled (another admin does not wait 15 minutes), said as stopped, not as a WAF's refusal.
  const twice = caller([more, gateway, { ok: false, reason: 'blocked', status: 502 }, { ok: true }]);
  const res = await inSteps(twice.call, { dryRun: false });
  assert.equal(res.ok, false);
  assert.equal(res.reason, 'stopped');
  assert.deepEqual(twice.asked.slice(1), [[`/import/steps/${MARK}`, {}], [`/import/steps/${MARK}`, {}], [`/import/steps/${MARK}/cancel`, {}]]);
  const words = refusalWords(res);
  assert.match(words, /時間/);
  assert.match(words, /過去のインポート/);
  assert.doesNotMatch(words, /WAF/);
  // The check writes nothing: said so.
  const check = caller([more, gateway, gateway, { ok: true }]);
  const checked = await inSteps(check.call, { dryRun: true });
  assert.equal(checked.reason, 'stopped');
  assert.match(refusalWords(checked), /事前チェック/);
  assert.match(refusalWords(checked), /何も作成していません/);
  // The first request stopped (no mark yet): never sent again (it may have written), said as stopped.
  const first = caller([gateway]);
  const firstRes = await inSteps(first.call, { dryRun: false });
  assert.equal(firstRes.reason, 'stopped');
  assert.equal(first.asked.length, 1);
  assert.match(refusalWords(firstRes), /過去のインポート/);
  // A WAF's refusal (403) of a next request: not sent again, cancelled, said as before.
  const waf = caller([more, { ok: false, reason: 'blocked', status: 403 }, { ok: true }]);
  assert.equal((await inSteps(waf.call, {})).reason, 'blocked');
  assert.deepEqual(waf.asked.slice(1), [[`/import/steps/${MARK}`, {}], [`/import/steps/${MARK}/cancel`, {}]]);
  // The API's own failure (in its form): the server cleared it; as it came, not sent again.
  const failed = { ok: false, reason: 'import-failed', message: 'インポートの途中でサーバーのエラーが起きたため、インポートできませんでした。' };
  const own = caller([more, failed]);
  assert.equal(await inSteps(own.call, {}), failed);
  assert.equal(own.asked.length, 2);
});

test('how far an import in steps is: the pages converted of those to make', () => {
  assert.equal(stepWords({ done: 4, total: 12 }), '4 / 12 件');
  assert.equal(stepWords({ done: 12, total: 12 }), '12 / 12 件');
  assert.equal(stepWords({ done: 13, total: 12 }), '12 / 12 件');
  assert.equal(stepWords({ done: 0, total: 0 }), '');
  assert.equal(stepWords({ done: '4', total: 12 }), '');
  assert.equal(stepWords(null), '');
});

test('the screens send a check or an import through inSteps (wp-import.md §13), never POST /api/import alone', () => {
  for (const file of ['./import.mjs', './classic-import.mjs']) {
    const source = read(file);
    assert.doesNotMatch(source, /call\('\/import', /, file);
    assert.match(source, /inSteps\(call, /, file);
  }
});
