// Tests of what the screen says and sends for a block theme's header and footer (theme-parts-core.mjs,
// docs/design/theme-import.md §11). The reports are written as the server answers (test-theme-parts.php).
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { KIND_LABELS } from './import-core.mjs';
import {
  actionWords, AREA_WORDS, canImport, confirmNeeded, folderFiles, hasLayouts, ignoredLines, importBody, nowWords, partFiles, partHref, partWords, previewPlan, previewSources, resultLines,
  SITE_EDITOR_MAX, siteEditorFiles, siteEditorWords, templateFiles, THEME_LIMITS, themeFilesProblem, themeSummary,
} from './theme-parts-core.mjs';
import { previewParts } from './classic-import-core.mjs';

const header = { id: 'part-header', area: 'header', file: 'header.html', now: { state: 'draft', revision: 3 }, source: '<Text>h</Text>\n', action: 'replace', confirm: true, notes: [], images: [], imageCount: 0 };
const footer = { id: 'part-footer', area: 'footer', file: 'footer.html', now: { state: 'none', revision: null }, source: '<Text>f</Text>\n', action: 'create', confirm: false, notes: [], images: [], imageCount: 1 };
const report = {
  ok: true,
  dryRun: true,
  files: [{ name: 'header.html', kind: 'part', slug: 'header' }, { name: 'footer.html', kind: 'part', slug: 'footer' }, { name: 'header.php', kind: 'pattern', slug: 'x/header', title: 'Header' }, { name: 'notes.txt', kind: 'ignored', reason: 'パーツ（.html）とパターン（.php）のほかは読み込みません。' }],
  assign: { header: 'header.html', footer: 'footer.html' },
  site: { pages: true, blog: true, name: '合成の喫茶店', menu: 5, more: 0 },
  langs: [],
  parts: [header, footer],
  counts: { write: 2, notes: 0, images: 1 },
};

test('the files chosen: sent only when they may be', () => {
  const f = (name, size) => ({ name, size });
  assert.equal(themeFilesProblem([]), 'ファイルを選択してください。');
  // (300 since a theme's whole folder is chosen, theme-import.md §12.2: 40 before.)
  assert.match(themeFilesProblem(Array.from({ length: 301 }, (_, i) => f(`p${i}.html`, 10))), /300 個まで/);
  assert.equal(themeFilesProblem(Array.from({ length: 300 }, (_, i) => f(`p${i}.html`, 10))), null);
  assert.equal(themeFilesProblem([f('header.html', 1_000_001)]), '「header.html」は大きすぎます（1 つのファイルは 1 MB まで）。');
  assert.match(themeFilesProblem([f('a.html', 900_000), f('b.html', 900_000)], { total: 1_500_000 }), /合わせて 1\.5 MB まで/);
  assert.match(themeFilesProblem([f('header.php', 10)]), /パターン（\.php）だけでは作成できません/);
  assert.match(themeFilesProblem([f('odd.html', Number.NaN)]), /大きすぎます/);
  assert.equal(themeFilesProblem([f('header.html', 10), f('Footer.HTML', 10), f('header.php', 10)]), null);
  assert.equal(themeFilesProblem([f('a.html', 10)], undefined), null);
  assert.deepEqual(THEME_LIMITS, { files: 300, bytes: 1_000_000, total: 4_000_000 });
});

test('what each part is now, and what the import does to it', () => {
  assert.equal(nowWords('header', { state: 'none' }), '今のヘッダー：まだありません。');
  assert.equal(nowWords('footer', { state: 'untouched' }), '今のフッター：作成したときのまま（何も入力されていません）。');
  assert.equal(nowWords('header', { state: 'draft' }), '今のヘッダー：下書きがあります（公開していません）。');
  assert.equal(nowWords('header', { state: 'published' }), '今のヘッダー：公開中です。');
  assert.equal(nowWords('header', { state: 'changed' }), '今のヘッダー：公開中です（公開していない変更があります）。');
  assert.equal(nowWords('header', undefined), '');
  assert.equal(actionWords(footer), 'フッターの下書きを作成します（公開はしません）。');
  assert.equal(actionWords(header), '今のヘッダーの下書きを置き換えます。置き換える前の下書きは、エディタの公開履歴に「インポート前の下書き」として残ります。');
  assert.match(actionWords({ ...header, now: { state: 'published', revision: 0 } }), /公開中のヘッダーは、公開するまで変わりません。$/);
  assert.equal(actionWords({ ...header, confirm: false, now: { state: 'untouched', revision: 0 } }), '今のヘッダー（作成したときのまま）を、この内容の下書きに置き換えます。');
  assert.equal(actionWords({ ...header, action: 'same' }), '今のヘッダーの下書きと同じ内容のため、変更しません。');
  assert.equal(actionWords({ ...header, action: 'none', file: null }), 'ヘッダーにするファイルを選択していないため、ヘッダーは変更しません。');
  assert.equal(actionWords({ ...header, action: 'refused', message: '部品が多すぎるため、インポートできません' }), '部品が多すぎるため、インポートできません');
  assert.equal(actionWords({ ...header, action: 'refused', message: '' }), 'ヘッダーはインポートできません。');
  assert.deepEqual(AREA_WORDS, { header: 'ヘッダー', footer: 'フッター', post: 'レイアウト（記事）', posts: 'レイアウト（記事一覧）', page: 'レイアウト（ページ）', front: 'レイアウト（トップ）' });
});

test('「下書きとしてインポート」: pressed only with something to write, each written draft confirmed', () => {
  assert.deepEqual(confirmNeeded(report).map((p) => p.id), ['part-header']);
  assert.deepEqual(canImport(report), { ok: false, reason: 'ヘッダーを置き換えるときは、「今の下書きを置き換える」を選択してください。' });
  assert.deepEqual(canImport(report, new Set(['part-header'])), { ok: true, reason: '' });
  const both = { ...report, parts: [header, { ...footer, action: 'replace', confirm: true, now: { state: 'published', revision: 0 } }] };
  assert.equal(canImport(both, new Set()).reason, 'ヘッダーとフッターを置き換えるときは、「今の下書きを置き換える」を選択してください。');
  assert.deepEqual(canImport({ ...report, counts: { write: 0 } }), { ok: false, reason: '作成・変更するヘッダー・フッターがありません。' });
  assert.equal(canImport(null).ok, false);
});

test('what is sent to write: the check\'s files and choice, the states it saw, the parts confirmed', () => {
  const files = [{ name: 'header.html', text: 'h' }];
  assert.deepEqual(importBody(files, report, new Set(['part-header', 'part-footer'])), { files, assign: report.assign, dryRun: false, expected: { 'part-header': 3, 'part-footer': null }, confirm: ['part-header'] });
  assert.deepEqual(importBody(files, report, new Set()).confirm, []);
  const same = { ...report, parts: [{ ...header, action: 'same' }, { ...footer, action: 'refused' }] };
  assert.deepEqual(importBody(files, same).expected, {});
});

test('the check\'s summary, the files not read, the preview, the result', () => {
  assert.deepEqual(themeSummary(report), [
    'パーツ 2 個・パターン 1 個を読み込みました。読み込まなかったファイルが 1 個あります（下の一覧）。',
    'フッターの下書きを作成します。ヘッダーの下書きを置き換えます。公開はしません。',
    '画像 1 枚は仮の写真になります。仮の写真のままでは公開できないので、エディタで差し替えてください。',
  ]);
  const created = { ...report, parts: [{ ...header, action: 'create', imageCount: 2 }, { ...footer, action: 'same' }] };
  assert.deepEqual(themeSummary(created).slice(1), ['ヘッダーの下書きを作成します。公開はしません。', '画像 2 枚は仮の写真になります。仮の写真のままでは公開できないので、エディタで差し替えてください。']);
  assert.deepEqual(themeSummary({ files: [{ name: 'h.html', kind: 'part' }], parts: [{ ...header, action: 'same' }], counts: { write: 0, images: 0 }, langs: ['en'] }), [
    'パーツ 1 個を読み込みました。',
    '作成・変更するヘッダー・フッターはありません。',
    '英語のヘッダー・フッターは変換しません（主な言語のものだけを作成します）。',
  ]);
  assert.deepEqual(ignoredLines(report), ['notes.txt：パーツ（.html）とパターン（.php）のほかは読み込みません。']);
  assert.deepEqual(partFiles(report), ['header.html', 'footer.html']);
  assert.deepEqual(previewSources(report), { header: '<Text>h</Text>\n', footer: '<Text>f</Text>\n' });
  assert.deepEqual(previewSources({ parts: [{ ...header, action: 'refused', source: undefined }, { ...footer, action: 'same' }] }), { header: null, footer: '<Text>f</Text>\n' });
  assert.deepEqual(resultLines({ written: [{ id: 'part-header', area: 'header', replaced: true }, { id: 'part-footer', area: 'footer', replaced: false }] }), ['ヘッダーの下書きを置き換えました。', 'フッターの下書きを作成しました。']);
  assert.deepEqual(resultLines({ written: [] }), ['ヘッダー・フッターは変更していません。']);
  assert.equal(partHref('part-header'), 'index.html#p=part-header');
});

test('every kind of a theme\'s note the server says has a label on the screen', () => {
  const php = readFileSync(new URL('../server/WpContent.php', import.meta.url), 'utf8');
  const kinds = [...php.matchAll(/^\s*'(theme-[a-z-]+)' => '/gm)].map((m) => m[1]);
  // (23: the seven of the templates made layouts, theme-import.md §12, and a theme's audio and video (B8),
  // after the fifteen of the parts.)
  assert.equal(kinds.length, 23);
  for (const kind of kinds) assert.ok(KIND_LABELS[kind], kind);
});

// ------------------------------------------------------------ a theme's templates (theme-import.md §12)

test('a theme\'s folder: its parts, templates and patterns sent, named with their folders; the rest not', () => {
  const f = (path) => ({ name: path.split('/').pop(), path, size: 10 });
  const { picked, skipped } = folderFiles([
    f('my-theme/parts/header.html'), f('my-theme/Templates/Single.html'), f('my-theme/patterns/hero.php'), f('my-theme/block-templates/page.html'),
    f('my-theme/theme.json'), f('my-theme/functions.php'), f('my-theme/parts/notes.txt'), f('my-theme/patterns/sub/x.php'), f('my-theme/style.css'), { name: 'header.html', size: 1 },
  ]);
  assert.deepEqual(picked.map((p) => p.name), ['parts/header.html', 'templates/Single.html', 'patterns/hero.php', 'block-templates/page.html']);
  assert.equal(skipped, 6);
  // A folder's files may be sent; a template alone too (no part needed).
  assert.equal(themeFilesProblem([{ name: 'templates/single.html', size: 10 }]), null);
  assert.match(themeFilesProblem([{ name: 'patterns/hero.php', size: 10 }]), /パターン（\.php）だけでは作成できません/);
});

test('a theme\'s folder: its own theme.json and the folder\'s name kept apart for its colours (theme-import.md §13), never among those sent', () => {
  const f = (path) => ({ name: path.split('/').pop(), path, size: 10 });
  const got = folderFiles([f('my-theme/parts/header.html'), f('my-theme/styles/theme.json'), f('my-theme/theme.json'), f('my-theme/sub/theme.json')]);
  assert.deepEqual(got.picked.map((p) => p.name), ['parts/header.html']);
  assert.equal(got.theme.path, 'my-theme/theme.json');
  assert.equal(got.folder, 'my-theme');
  assert.equal(got.skipped, 3);
  // Without one right in the folder (nested ones are a style's or a plugin's): none; files chosen one by one: no folder.
  assert.equal(folderFiles([f('my-theme/styles/theme.json')]).theme, null);
  assert.deepEqual([folderFiles([{ name: 'theme.json', size: 1 }]).theme, folderFiles([{ name: 'theme.json', size: 1 }]).folder], [null, '']);
});

test('the site editor\'s templates and parts: published, of the theme most are of, each once, a hundred at most', () => {
  const it = (type, slug, o = {}) => ({ type, slug, status: 'publish', theme: 'tt5', text: `<!-- ${slug} -->`, ...o });
  const taken = siteEditorFiles([
    it('wp_template', 'single'), it('wp_template_part', 'header'), it('wp_template', 'single', { text: 'again' }), it('wp_template', 'page', { status: 'draft' }),
    it('wp_template', 'home', { theme: 'other' }), it('wp_navigation', 'menu'), it('wp_template', '../x'), it('wp_template', 'big', { text: 'あ'.repeat(400_000) }), it('wp_template_part', 'footer', { text: 5 }),
  ]);
  assert.deepEqual(taken.files, [{ name: 'templates/single.html', text: '<!-- single -->', edited: true }, { name: 'parts/header.html', text: '<!-- header -->', edited: true }]);
  assert.equal(taken.theme, 'tt5');
  assert.equal(taken.otherThemes, 1);
  assert.equal(siteEditorWords(taken), 'サイトエディターで変更したテンプレート・パーツ 2 個（テーマ「tt5」）を、テーマのファイルより先に使います。ほかのテーマの 1 個は使いません。');
  assert.equal(siteEditorWords(siteEditorFiles([])), 'エクスポートファイルに、サイトエディターで変更したテンプレート・パーツはありませんでした。');
  const many = siteEditorFiles(Array.from({ length: 150 }, (_, i) => it('wp_template', `t${i}`)));
  assert.equal(many.files.length, SITE_EDITOR_MAX);
  assert.equal(SITE_EDITOR_MAX, 100);
});

test('the layouts and the sidebars in the screen\'s words; the preview as the classic theme\'s', () => {
  const at = (area, o) => ({ id: `part-${area}`, area, now: { state: 'none', revision: null }, ...o });
  const report = {
    files: [{ name: 'parts/header.html', kind: 'part' }, { name: 'templates/single.html', kind: 'template', edited: true }, { name: 'templates/home.html', kind: 'template' }, { name: 'patterns/x.php', kind: 'pattern' }],
    assign: { header: 'parts/header.html', footer: null, post: 'templates/single.html', posts: 'templates/home.html', page: null, front: 'templates/front-page.html' },
    parts: [
      at('header', { action: 'create', source: 'H\n' }), at('footer', { action: 'none' }), at('post', { action: 'create', source: 'P\n' }),
      at('posts', { action: 'replace', confirm: true, source: 'L\n', now: { state: 'draft', revision: 2 } }), at('page', { action: 'none' }),
      at('front', { action: 'refused', reason: 'plain', message: 'テンプレートは本文だけのため、レイアウト（トップ）は作成しません（今の決まった見た目と同じです）。' }),
      { id: 'part-sidebar', area: 'part', name: 'sidebar', label: 'サイドバー', action: 'create', confirm: false, source: 'S\n', now: { state: 'none', revision: null } },
    ],
    counts: { write: 4 },
  };
  assert.ok(hasLayouts(report));
  assert.equal(partWords(report.parts[6]), '共通パーツ「サイドバー」');
  assert.equal(nowWords('posts', { state: 'draft' }), '今のレイアウト（記事一覧）：下書きがあります（公開していません）。');
  assert.equal(nowWords('part', { state: 'none' }, partWords(report.parts[6])), '今の共通パーツ「サイドバー」：まだありません。');
  assert.equal(actionWords(report.parts[4]), 'レイアウト（ページ）にするテンプレートを選択していないため、レイアウト（ページ）は変更しません。');
  assert.equal(actionWords(report.parts[6]), '共通パーツ「サイドバー」の下書きを作成します（公開はしません）。');
  assert.match(actionWords(report.parts[5]), /本文だけ/);
  assert.deepEqual(templateFiles(report), ['templates/single.html', 'templates/home.html']);
  assert.deepEqual(canImport(report), { ok: false, reason: 'レイアウト（記事一覧）を置き換えるときは、「今の下書きを置き換える」を選択してください。' });
  assert.deepEqual(canImport({ ...report, counts: { write: 0 } }), { ok: false, reason: '作成・変更するヘッダー・フッター・レイアウトがありません。' });
  assert.deepEqual(themeSummary(report).slice(0, 2), [
    'パーツ 1 個・テンプレート 2 個・パターン 1 個を読み込みました。そのうち 1 個はサイトエディターで変更したものです。',
    'ヘッダー・レイアウト（記事）・共通パーツ「サイドバー」の下書きを作成します。レイアウト（記事一覧）の下書きを置き換えます。公開はしません。',
  ]);
  // The preview: each kind of page drawn in its layout, or the fixed look and why.
  const plan = previewPlan(report);
  assert.deepEqual(plan.drafts, { header: 'H\n', footer: null, post: 'P\n', posts: 'L\n', page: null, front: null, sidebars: [{ name: 'sidebar', source: 'S\n' }] });
  assert.equal(previewParts(plan, 'single').main, 'P\n');
  assert.equal(previewParts(plan, 'page').explain, 'ページのレイアウト：テンプレートを選択していません。');
  assert.match(previewParts(plan, 'front').explain, /^トップページのレイアウト：テンプレートは本文だけ/);
  // What was done: each part in its words (a sidebar by its name to show).
  assert.deepEqual(resultLines({ ...report, written: [{ id: 'part-post', area: 'post', replaced: false }, { id: 'part-sidebar', area: 'part', replaced: true }] }), ['レイアウト（記事）の下書きを作成しました。', '共通パーツ「サイドバー」の下書きを置き換えました。']);
  assert.deepEqual(resultLines({ ...report, written: [] }), ['ヘッダー・フッター・レイアウトは変更していません。']);
  // The body sent to write: each layout and the sidebar with the revision the check saw.
  assert.deepEqual(importBody([], report, new Set(['part-posts'])).expected, { 'part-header': null, 'part-post': null, 'part-posts': 2, 'part-sidebar': null });
});
