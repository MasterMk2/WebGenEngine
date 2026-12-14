// Tests for what the window to choose an uploaded file and the media page show (media-library-core.mjs,
// docs/design/media.md §4). Run: node --test packages/editor/*.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  cannotDelete, chosenValue, countWords, dateWords, deleteQuestion, deleteRefusal, dimensionWords, emptyWords, filterFiles, isValueOf,
  listRefusal, PAGE_SIZE, readFiles, shareNote, shownName, sizeWords, tileLabel, uploadRefusal, usageLines, usageSummary,
} from './media-library-core.mjs';
import { uploadName } from './media-core.mjs';

const answer = {
  wge: 1,
  ok: true,
  deletable: true,
  files: [
    { file: '0123456789abcdef.png', src: '../media/0123456789abcdef.png', kind: 'image', name: 'ロゴ（横）.png', bytes: 48213, width: 600, height: 584, at: 1764644400000, pages: 1, usedBy: [{ id: 'part-header', title: 'ヘッダー', kind: 'part', how: ['published', 'draft'] }], settings: [] },
    { file: 'fedcba9876543210.pdf', src: '../media/fedcba9876543210.pdf', kind: 'document', name: '申込書 2026.pdf', bytes: 1_234_567, at: 1764644300000, pages: 0, usedBy: [], settings: [] },
    { file: '00000000000000aa.jpg', src: '../media/00000000000000aa.jpg', kind: 'image', name: null, bytes: 999, width: 1600, height: 1200, at: 1764644200000, pages: 0, usedBy: [], settings: ['icon'] },
    // Not as the server says them: left out.
    { file: '../etc/passwd', src: '../media/../etc/passwd' },
    { file: '0123456789ABCDEF.png', src: '../media/0123456789ABCDEF.png' },
    { file: '1111111111111111.png', src: '/media/1111111111111111.png' },
    null,
  ],
};

test('the files of the list, those not as the server says them left out', () => {
  const files = readFiles(answer);
  assert.deepEqual(files.map((f) => f.file), ['0123456789abcdef.png', 'fedcba9876543210.pdf', '00000000000000aa.jpg']);
  assert.equal(files[1].kind, 'document');
  assert.equal(files[1].width, null);
  assert.equal(files[2].name, null);
  assert.equal(readFiles({ ok: false, reason: 'method' }), null);
  assert.equal(readFiles({ ok: true }), null);
  assert.equal(readFiles(null), null);
});

test('names, sizes, dates and the tile\'s name read aloud', () => {
  const [logo, pdf, photo] = readFiles(answer);
  assert.equal(shownName(logo), 'ロゴ（横）.png');
  assert.equal(shownName(photo), '00000000000000aa.jpg');
  assert.equal(sizeWords(999), '999 バイト');
  assert.equal(sizeWords(48213), '48 KB');
  assert.equal(sizeWords(1_234_567), '1.2 MB');
  assert.equal(sizeWords(2_500_000), '2.5 MB');
  assert.equal(dimensionWords(logo), '600×584');
  assert.equal(dimensionWords(pdf), '');
  assert.equal(dateWords(Date.UTC(2026, 11, 1, 20, 0), 'Asia/Tokyo'), '2026年12月2日');
  assert.equal(tileLabel(logo), 'ロゴ（横）.png、600×584、48 KB');
  assert.equal(tileLabel(pdf), '申込書 2026.pdf、PDF、1.2 MB');
  assert.equal(tileLabel(logo, '../media/0123456789abcdef.png'), 'ロゴ（横）.png、600×584、48 KB、選択中');
});

test('the value a field holds is told as the file it names', () => {
  const [logo] = readFiles(answer);
  assert.equal(isValueOf('../media/0123456789abcdef.png', logo), true);
  assert.equal(isValueOf('/media/0123456789abcdef.png', logo), true);
  assert.equal(isValueOf('../../media/0123456789abcdef.png', logo), true);
  assert.equal(isValueOf('../media/0123456789abcdee.png', logo), false);
  assert.equal(isValueOf('', logo), false);
  assert.equal(isValueOf(undefined, logo), false);
});

test('looked for by every word typed, full-width and upper case as typed, and by kind', () => {
  const files = readFiles(answer);
  assert.deepEqual(filterFiles(files).map((f) => f.file), files.map((f) => f.file));
  assert.deepEqual(filterFiles(files, { query: 'ロゴ' }).map((f) => f.file), ['0123456789abcdef.png']);
  assert.deepEqual(filterFiles(files, { query: '２０２６　申込' }).map((f) => f.file), ['fedcba9876543210.pdf']);
  assert.deepEqual(filterFiles(files, { query: 'PDF' }).map((f) => f.file), ['fedcba9876543210.pdf']);
  assert.deepEqual(filterFiles(files, { query: '00000000000000aa' }).map((f) => f.file), ['00000000000000aa.jpg']);
  assert.deepEqual(filterFiles(files, { kind: 'image' }).map((f) => f.file), ['0123456789abcdef.png', '00000000000000aa.jpg']);
  assert.deepEqual(filterFiles(files, { kind: 'document', query: 'ロゴ' }), []);
  // For a picture to share (the site's icon and share picture, a post's featured picture): no WebP (media.md §10.2 の 3).
  const withWebp = [...files, { ...files[0], file: '1111111111111111.webp', src: '../media/1111111111111111.webp', name: 'ロゴ.webp' }];
  assert.deepEqual(filterFiles(withWebp, { kind: 'image', query: 'ロゴ' }).map((f) => f.file), ['0123456789abcdef.png', '1111111111111111.webp']);
  assert.deepEqual(filterFiles(withWebp, { kind: 'image', query: 'ロゴ', share: true }).map((f) => f.file), ['0123456789abcdef.png']);
  assert.deepEqual(filterFiles([{ ...files[0], file: '2222222222222222.WEBP' }], { share: true }), []);
  // Said for the icon too, which a WebP may not show as (media.md §10.2 の 3).
  assert.equal(shareNote(), 'この欄では WebP の画像を使わないため、表示していません（SNS などでの共有やアイコンで表示されないことがあるため）。');
  // A name given decomposed (as a Mac gives it) is composed when uploaded, so it is found as typed.
  assert.equal(uploadName({ name: 'ガイド.png'.normalize('NFD') }), 'ガイド.png');
  assert.equal(uploadName({}), '');
});

test('where a file is used, and why it cannot be deleted', () => {
  const [logo, pdf, photo] = readFiles(answer);
  assert.equal(usageSummary(logo), '1 ページで使用中');
  assert.equal(usageSummary(pdf), '未使用');
  assert.equal(usageSummary(photo), 'サイト設定で使用中');
  assert.equal(usageSummary({ usedBy: [{ id: 'a' }, { id: 'b' }], settings: ['image'] }), '2 ページとサイト設定で使用中');
  assert.deepEqual(usageLines(logo), ['ヘッダー（公開中・下書き）']);
  assert.deepEqual(usageLines(photo), ['サイト設定（アイコン）']);
  assert.deepEqual(usageLines({ usedBy: [{ id: 'old', title: '古いページ', how: ['draft'], deleted: true }, { id: 'x', title: '', how: ['scheduled', 'history'] }], settings: ['image'] }), ['古いページ（下書き・ゴミ箱）', 'x（予約・履歴）', 'サイト設定（共有用の画像）']);
  assert.deepEqual(usageLines({ usedBy: [], settings: ['site'] }), ['サイト設定で保存した画像（今は設定ファイルの値が使われています）']);
  assert.equal(cannotDelete(pdf), null);
  assert.match(cannotDelete(logo), /^使用中のため/);
  assert.match(cannotDelete(photo), /^使用中のため/);
  assert.match(cannotDelete({ usedBy: [{ id: 'news', how: ['history'] }], settings: [] }), /^ページの履歴に残っている/);
  assert.match(cannotDelete({ usedBy: [{ id: 'news', how: ['history'], deleted: true }], settings: [] }), /^使用中のため/);
  assert.match(deleteQuestion(pdf), /^「申込書 2026\.pdf」を完全に削除しますか。.*元に戻せません。.*バックアップ/);
  assert.match(deleteRefusal({ reason: 'in-use' }), /使用中/);
  assert.match(deleteRefusal({ reason: 'not-found' }), /すでにありません/);
  assert.match(deleteRefusal({ reason: 'edition' }), /エディション/);
  assert.equal(deleteRefusal({ reason: 'storage' }), null);
});

test('what choosing gives each field, in the form of an upload\'s answer', () => {
  const [logo, pdf, photo] = readFiles(answer);
  assert.deepEqual(chosenValue(logo, 'image'), { file: logo.file, name: 'ロゴ（横）.png', src: '../media/0123456789abcdef.png', width: 600, height: 584 });
  assert.deepEqual(chosenValue(pdf, 'document'), { file: pdf.file, name: '申込書 2026.pdf', src: '../media/fedcba9876543210.pdf' });
  assert.deepEqual(chosenValue(photo, 'setting'), { file: photo.file, name: null, src: '../media/00000000000000aa.jpg', value: '/media/00000000000000aa.jpg' });
  assert.deepEqual(chosenValue({ ...logo, width: null, height: null }, 'image'), { file: logo.file, name: 'ロゴ（横）.png', src: logo.src });
});

test('counts, nothing to show, and refusals', () => {
  assert.equal(PAGE_SIZE, 60);
  assert.equal(countWords(3, 3), '3 件');
  assert.equal(countWords(1, 3), '3 件中 1 件');
  assert.match(emptyWords({ all: 0, query: '', kind: 'image' }), /^まだアップロードした画像はありません。「新しくアップロード…」/);
  assert.equal(emptyWords({ all: 4, query: ' ロゴ ', kind: 'document' }), '「ロゴ」に合う PDF はありません。');
  assert.equal(emptyWords({ all: 0, query: '', kind: 'document' }), 'まだアップロードした PDF はありません。「新しくアップロード…」から追加できます。');
  assert.equal(emptyWords({ all: 2, query: '', kind: 'document' }), 'PDF はありません。');
  assert.equal(emptyWords({ all: 4, query: '', kind: 'all' }), 'ファイルはありません。');
  assert.equal(listRefusal({ message: 'ログインしてください。' }), 'ログインしてください。');
  assert.match(listRefusal({ reason: 'method' }), /使えません/);
  assert.match(listRefusal({ reason: 'network' }), /接続/);
  assert.match(uploadRefusal({ reason: 'too-large' }, 'image'), /2\.5MB/);
  // Too many pixels for its head (media.md §10.2 の 7): said with the limit.
  assert.equal(uploadRefusal({ reason: 'too-many-pixels' }, 'image'), '画像の縦横が大きすぎます（4,000 万画素、1 辺 20,000px まで）。小さくしてから選んでください。');
  assert.match(uploadRefusal({ reason: 'not-pdf' }, 'document'), /PDF/);
  assert.equal(uploadRefusal({ reason: 'storage' }, 'image'), null);
});
