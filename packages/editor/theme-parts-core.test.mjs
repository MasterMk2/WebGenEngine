// Tests of what the screen says and sends for a block theme's header and footer (theme-parts-core.mjs,
// docs/design/theme-import.md §11). The reports are written as the server answers (test-theme-parts.php).
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { KIND_LABELS } from './import-core.mjs';
import {
  actionWords, AREA_WORDS, canImport, confirmNeeded, ignoredLines, importBody, nowWords, partFiles, partHref, previewSources, resultLines, THEME_LIMITS, themeFilesProblem, themeSummary,
} from './theme-parts-core.mjs';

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
  assert.match(themeFilesProblem(Array.from({ length: 41 }, (_, i) => f(`p${i}.html`, 10))), /40 個まで/);
  assert.equal(themeFilesProblem([f('header.html', 1_000_001)]), '「header.html」は大きすぎます（1 つのファイルは 1 MB まで）。');
  assert.match(themeFilesProblem([f('a.html', 900_000), f('b.html', 900_000)], { total: 1_500_000 }), /合わせて 1\.5 MB まで/);
  assert.match(themeFilesProblem([f('header.php', 10)]), /パターン（\.php）だけでは作成できません/);
  assert.match(themeFilesProblem([f('odd.html', Number.NaN)]), /大きすぎます/);
  assert.equal(themeFilesProblem([f('header.html', 10), f('Footer.HTML', 10), f('header.php', 10)]), null);
  assert.equal(themeFilesProblem([f('a.html', 10)], undefined), null);
  assert.deepEqual(THEME_LIMITS, { files: 40, bytes: 1_000_000, total: 4_000_000 });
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
  assert.deepEqual(AREA_WORDS, { header: 'ヘッダー', footer: 'フッター' });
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
  // (21: the six of the templates made layouts, theme-import.md §12, after the fifteen of the parts.)
  assert.equal(kinds.length, 21);
  for (const kind of kinds) assert.ok(KIND_LABELS[kind], kind);
});
