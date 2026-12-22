// node --test packages/editor/source-core.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { exportRefusal, failedWords, fileRefusal, filenameOf, groupItems, importable, itemLabel, itemNote, mediaNote, resultLine, skippedNote, sourcesTooLarge, summaryLine, zipRefusal } from './source-core.mjs';

const server = (file) => readFileSync(new URL(`../server/${file}`, import.meta.url), 'utf8');

test('the check is shown in groups: what cannot be put back first, unchanged last', () => {
  const items = [
    { file: 'pages/index.wge', state: 'same' },
    { file: 'pages/a.wge', state: 'change' },
    { file: 'pages/b.wge', state: 'error' },
    { file: 'pages/c.wge', state: 'new' },
    { file: 'posts/x.wge', state: 'missing' },
    { file: 'notes.txt', state: 'unread' },
    { file: 'site.json', state: 'kept' },
    { file: 'pages/d.wge', state: 'conflict' },
    { file: 'pages/e.wge', state: 'refused' },
  ];
  assert.deepEqual(groupItems(items).map((g) => [g.key, g.items.map((i) => i.file)]), [
    ['problem', ['pages/b.wge', 'pages/d.wge', 'pages/e.wge']],
    ['change', ['pages/a.wge']],
    ['new', ['pages/c.wge']],
    ['kept', ['site.json']],
    ['missing', ['posts/x.wge']],
    ['unread', ['notes.txt']],
    ['same', ['pages/index.wge']],
  ]);
  assert.equal(importable(items), 2);
  assert.equal(summaryLine(items), '変更 1 件・新規 1 件・インポートできない 3 件・インポートしない変更 1 件・zip に無い 1 件・読み込めない 1 件・変更なし 1 件');
  assert.equal(summaryLine([{ state: 'same' }, { state: 'same' }]), '変更なし 2 件');
  assert.equal(summaryLine([]), 'zip にファイルがありません。');
  assert.deepEqual(groupItems(undefined), []);
});

test('each file is named as the admin knows it', () => {
  assert.equal(itemLabel({ kind: 'page', title: 'アクセス', file: 'pages/access.wge' }), 'ページ: アクセス');
  // The server's title and address for the page written (review 2026-12-10), never the manifest's.
  assert.equal(itemLabel({ kind: 'page', title: 'トップ', path: 'index.html', file: 'pages/news.wge' }), 'ページ: トップ（/）');
  // The address as the list of pages writes it: a last index.html left off.
  assert.equal(itemLabel({ kind: 'page', title: '料金', path: 'price/index.html', file: 'pages/price/index.wge' }), 'ページ: 料金（/price/）');
  assert.equal(itemLabel({ kind: 'page', title: 'アクセス', path: 'access.html', file: 'pages/access.wge' }), 'ページ: アクセス（/access.html）');
  assert.equal(itemLabel({ kind: 'media', file: 'media/0123456789abcdef.pdf' }), 'PDF: media/0123456789abcdef.pdf');
  assert.equal(itemLabel({ kind: 'page', file: 'pages/guide/map.wge' }), 'ページ: pages/guide/map.wge');
  assert.equal(itemLabel({ kind: 'part', id: 'part-header' }), '共通パーツ: ヘッダー');
  assert.equal(itemLabel({ kind: 'part', id: 'part-footer-en' }), '共通パーツ: フッター（英語）');
  assert.equal(itemLabel({ kind: 'part', id: 'part-404' }), '共通パーツ: 見つからないときのページ');
  assert.equal(itemLabel({ kind: 'post', title: '新しい記事' }), '記事: 新しい記事');
  assert.equal(itemLabel({ kind: 'entry', title: 'コーラス' }), 'データ: コーラス');
  assert.equal(itemLabel({ kind: 'settings', file: 'site.json' }), '設定: site.json');
  assert.equal(itemLabel({ kind: 'media', file: 'media/0123456789abcdef.png' }), '画像: media/0123456789abcdef.png');
  assert.equal(itemLabel({ file: 'notes.txt', state: 'unread' }), 'notes.txt');
});

test('what is said of each file: the parser\'s line and column, as the editor says them', () => {
  assert.equal(itemNote({ state: 'error', error: { code: 'E_UNKNOWN_COMPONENT', line: 3, column: 1, message: '<Txt> という部品はありません' } }), '3 行 1 列: <Txt> という部品はありません');
  assert.equal(itemNote({ state: 'error', error: { code: 'E_DATA_FIELD', field: 'nope' } }), '「nope」という項目は、このデータの種類にありません。');
  assert.match(itemNote({ state: 'error', error: { code: 'E_DATA_VALUE', field: 'name' } }), /「name」の値/);
  // A post's featured picture (blog.md §15) the manifest says otherwise: said by its name, never put back.
  assert.equal(itemNote({ state: 'change', kind: 'post', meta: ['description', 'featured'] }), 'manifest.json の説明・アイキャッチ画像はインポートでは変更しません。編集画面で変更してください');
  // A title for search results and "not shown in search engines" (wp-import.md §12.9): by their names too.
  assert.equal(itemNote({ state: 'change', kind: 'page', meta: ['seoTitle', 'noindex'] }), 'manifest.json の検索結果のタイトル・検索エンジンに表示しないはインポートでは変更しません。編集画面で変更してください');
  assert.match(itemNote({ state: 'conflict' }), /エクスポートしたあとに編集画面で変更されています/);
  assert.equal(itemNote({ state: 'missing', kind: 'page' }), 'zip にありません。サイトからは削除しません。');
  assert.equal(itemNote({ state: 'same' }), '');
  assert.equal(itemNote({ state: 'same', reason: 'already' }), 'インポート済みです。');
  assert.equal(itemNote({ state: 'new', kind: 'page', path: 'company.html', missingMedia: ['0123456789abcdef.png'] }), '使っている画像がサイトにありません（0123456789abcdef.png）。画像は編集画面から追加してください');
  assert.match(itemNote({ state: 'new', kind: 'media', file: 'media/0123456789abcdef.pdf' }), /画像・PDF のフォルダに追加します/);
  assert.equal(itemNote({ state: 'refused', reason: 'moved', kind: 'page', fileAddress: 'news.html', path: 'index.html' }).startsWith('ファイルの名前（/news.html）と、書き込み先のページのアドレス（/）が違います。'), true);
  assert.equal(itemNote({ state: 'refused', reason: 'moved', kind: 'page', fileAddress: 'price/index.html', path: 'fees/index.html' }).startsWith('ファイルの名前（/price/）と、書き込み先のページのアドレス（/fees/）が違います。'), true);
  assert.match(itemNote({ state: 'kept', reason: 'unused', kind: 'media' }), /使われていない画像・PDF/);
  // The source's <!-- --> is a コメント, as the parser's refusals call it (wording.md §3.6), written so that
  // it is not read as a blog's comments.
  assert.match(itemNote({ state: 'kept', reason: 'unused', kind: 'media' }), /<!-- --> のコメント/);
  assert.doesNotMatch(itemNote({ state: 'kept', reason: 'unused', kind: 'media' }), /注釈/);
  assert.match(itemNote({ state: 'refused', reason: 'too-many-new', kind: 'page' }), /もう一度同じ zip/);
  assert.equal(itemNote({ state: 'change', kind: 'page', meta: ['title', 'path'] }), 'manifest.json のタイトル・アドレスはインポートでは変更しません。編集画面で変更してください');
  assert.match(itemNote({ state: 'refused', reason: 'id', kind: 'post' }), /記事の名前/);
  assert.match(itemNote({ state: 'refused', reason: 'id', kind: 'entry' }), /データの名前/);
});

test('every reason the server gives for a file has words (SiteSource.php)', () => {
  const source = server('SiteSource.php');
  const reasons = new Set([...source.matchAll(/'state' => '(refused|unread|kept)', 'reason' => '([a-z-]+)'/g)].map((m) => `${m[1]}:${m[2]}`));
  for (const m of source.matchAll(/'(not-site|path|translation|path-taken|not-blog|id|exists|part|no-type)'/g)) reasons.add(`refused:${m[1]}`);
  assert.ok(reasons.size >= 18 && reasons.has('refused:moved') && reasons.has('kept:unused') && reasons.has('refused:too-many-new'), [...reasons].join(' '));
  for (const r of reasons) {
    const [state, reason] = r.split(':');
    assert.notEqual(itemNote({ state, reason, kind: 'page' }), '', r);
  }
});

test('every reason a zip is refused for has words (Zip.php), naming the file in it', () => {
  const reasons = new Set([...server('Zip.php').matchAll(/new ZipError\('([a-z0-9-]+)'/g)].map((m) => m[1]));
  reasons.add('backslash');
  assert.ok(reasons.size >= 18, [...reasons].join(' '));
  for (const reason of reasons) {
    const words = zipRefusal({ reason: 'zip', zip: reason }, 6_000_000);
    assert.ok(words && words !== 'zip ファイルを読み込めません。', reason);
    assert.doesNotMatch(words, /[a-z]{2,}-[a-z]/, `${reason}: no code in the words`);
  }
  assert.equal(zipRefusal({ reason: 'zip', zip: 'symlink', entry: 'pages/x.wge' }, 1), 'zip の中の「pages/x.wge」: 安全のため読み込めません。リンクなど、通常のファイルでないものが入っています。');
  assert.match(zipRefusal({ reason: 'zip', zip: 'backslash' }, 1), /PowerShell 5\.1/);
  // What to do next is said, not only what is wrong.
  assert.equal(zipRefusal({ reason: 'zip', zip: 'not-zip' }, 1), 'zip ファイルとして読めません。この画面でエクスポートした zip ファイル（編集したあと、もう一度圧縮したものを含む）を選択してください。');
  assert.match(zipRefusal({ reason: 'manifest', problem: 'version' }, 1), /新しい版/);
  assert.match(zipRefusal({ reason: 'too-large', limit: 6 * 1024 * 1024 }, 1), /6\.0 MB/);
  assert.equal(zipRefusal({ reason: 'forbidden' }, 1), null);
});

test('a file larger than the server takes is not sent', () => {
  assert.equal(fileRefusal(100, 200), null);
  assert.equal(fileRefusal(200, 200), null);
  assert.equal(fileRefusal(5 * 1024 * 1024, 4 * 1024 * 1024), 'ファイルが大きすぎます（5.0 MB）。このサーバーで読み込めるのは 4.0 MB までです。画像を含めずにエクスポートした zip を使ってください。');
});

test('the pictures\' choice says how large, and cannot be had past the limit', () => {
  assert.deepEqual(mediaNote({ count: 0, bytes: 0 }, 100), { text: '（使っている画像・PDF はありません）', disabled: true });
  assert.deepEqual(mediaNote({ count: 2, bytes: 1536 }, 10_000), { text: '（2 個・約 1.5 KB）', disabled: false });
  assert.equal(mediaNote({ count: 2, bytes: 20_000 }, 10_000).disabled, true);
  assert.match(mediaNote({ count: 2, bytes: 20_000 }, 10_000).text, /上限/);
  assert.match(exportRefusal({ reason: 'too-large', bytes: 20 * 1024 * 1024, limit: 16 * 1024 * 1024 }), /20\.0 MB.*16\.0 MB/);
  assert.equal(exportRefusal({ reason: 'bad-request' }), null);
  // The drafts larger than an export can hold: said before the button, and by the server (review 2026-12-10).
  assert.equal(sourcesTooLarge(10, 20), null);
  assert.match(sourcesTooLarge(60 * 1024 * 1024, 34 * 1024 * 1024), /60\.0 MB.*34\.0 MB/);
  assert.equal(exportRefusal({ reason: 'too-large', what: 'sources', bytes: 60 * 1024 * 1024, limit: 34 * 1024 * 1024 }), sourcesTooLarge(60 * 1024 * 1024, 34 * 1024 * 1024));
  assert.match(exportRefusal({ reason: 'failed' }), /サーバーでエラー/);
  assert.equal(skippedNote('0'), '');
  assert.match(skippedNote('2'), /^2 件のページは/);
});

test('what putting back did', () => {
  assert.equal(resultLine({ done: 0, failed: 0 }), 'インポートする変更はありませんでした。');
  assert.match(resultLine({ done: 3, failed: 0 }), /^3 件を下書きとしてインポートしました。公開中のページは変わっていません。/);
  assert.match(resultLine({ done: 3, failed: 1 }), /1 件はインポートできませんでした/);
  assert.equal(resultLine({ done: 0, failed: 2 }), '2 件はインポートできませんでした（下の一覧）。');
  assert.match(failedWords({ reason: 'conflict' }), /ほかの人が変更しました/);
  assert.equal(failedWords({ reason: 'invalid', error: { code: 'E_BAD_ENTITY', line: 1, column: 4, message: '& は &amp; と書いてください' } }), '1 行 4 列: & は &amp; と書いてください');
  assert.equal(failedWords({ reason: 'other' }), 'インポートできませんでした。');
  assert.match(failedWords({ reason: 'changed' }), /zip の中身が変わりました/);
  assert.match(failedWords({ reason: 'not-used' }), /使っているページをインポートできなかった/);
});

test('the file name the download says, or a plain one', () => {
  assert.equal(filenameOf('attachment; filename="webgenengine-draft-20261209-1530.zip"'), 'webgenengine-draft-20261209-1530.zip');
  assert.equal(filenameOf('attachment; filename="../x"'), 'webgenengine-source.zip');
  assert.equal(filenameOf(null), 'webgenengine-source.zip');
});

test('what the parser and the edits refuse is said in the language of the screen (admin-english.md §36)', () => {
  // As an editor of each language: words.mjs read, then the source's own code; a line as editor.mjs says it.
  const print = `
    import { readFileSync } from 'node:fs';
    import { words } from './packages/editor/words.mjs';
    import { textOf } from './packages/source/js/messages.mjs';
    import { createSourceFormat, SourceError, EditError } from './packages/source/js/source-format.mjs';
    import { createTemplates } from './packages/source/js/templates.mjs';
    const schema = JSON.parse(readFileSync('./packages/source/schema.json', 'utf8'));
    const format = createSourceFormat(schema);
    const body = /\\nfunction describeError\\(e, field = null\\) \\{\\n([\\s\\S]*?)\\n\\}/.exec(readFileSync('./packages/editor/editor.mjs', 'utf8'))[1];
    const describeError = new Function('words', 'SourceError', 'EditError', 'e', 'field', body).bind(null, words, SourceError, EditError);
    const thrown = (run) => { try { run(); } catch (e) { return e; } throw new Error('nothing refused'); };
    const page = format.parse('<Embed src="/a/" title="t" />\\n');
    const ja = /[\\u3040-\\u30ff\\u3400-\\u9fff\\uff01-\\uff60]/;
    const plain = ({ word, with: values = {} }) => ({ word, with: Object.fromEntries(Object.entries(values).map(([k, v]) => [k, v !== null && typeof v === 'object' ? plain(v) : ja.test(v) ? 'x' : v])) });
    console.log(JSON.stringify({
      parsed: describeError(thrown(() => format.parse('<Section>\\n  <Txt>a</Txt>\\n</Section>\\n')), null),
      edited: describeError(thrown(() => format.edit.setProp(page, [0], 'nope', 'x')), null),
      field: describeError(thrown(() => format.edit.setProp(page, [0], 'src', 'https://other.example/')), { name: 'src', words: 'FIELD' }),
      layout: createTemplates(schema).templateProblem(format.parse('<PostDate />\\n'), null).message,
      every: JSON.parse(readFileSync('./packages/source/fixtures/words/errors.json', 'utf8')).map((c) => textOf(plain(c.expect.words))),
    }));`;
  const cwd = new URL('../../', import.meta.url);
  const [ja, en] = ['ja', 'en'].map((lang) => JSON.parse(execFileSync(process.execPath, ['--input-type=module', '-e', print], { cwd, env: { ...process.env, WGE_LANG: lang }, encoding: 'utf8' })));
  assert.match(ja.parsed, /^2 行 3 列: <Txt> という部品はありません/);
  assert.match(en.parsed, /2.*3.*There is no block named <Txt>/);
  assert.equal(ja.edited, 'Embed に nope という属性はありません');
  assert.equal(en.edited, 'Embed has no attribute named nope');
  assert.equal(ja.field, '「FIELD」には、決まった地図・動画のサービスか、このサイトのページだけを埋め込めます');
  assert.equal(en.field, '“FIELD” can only embed the supported map and video services, or pages of this site');
  assert.match(ja.layout, /^「日付」は/);
  assert.match(en.layout, /^“Date” can be used only in these layouts: /);
  const japanese = /[\u3040-\u30ff\u3400-\u9fff\uff01-\uff60]/;
  assert.ok(ja.every.length > 150 && ja.every.every((text) => japanese.test(text)), 'every word in Japanese');
  assert.deepEqual([en.parsed, en.edited, en.field, en.layout, ...en.every].filter((text) => japanese.test(text) || text.includes('source-errors.')), [], 'and in English with none left');
});
