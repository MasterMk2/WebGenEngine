import test from 'node:test';
import assert from 'node:assert/strict';
import { askButton, askSearchNote, barWords, cleanText, countChanges, entryLines, entrySummary, foldDiff, incompleteWords, lineDiff, markOf, offersAsk, ownToSee, rawHtmlWords, REFUSED, reviewsAnswered, settingsLines, waiting } from './review-core.mjs';
import { encode } from './data-core.mjs';

test('a request says how many of its Html go out as written (rendering.md §7.23.5)', () => {
  assert.equal(rawHtmlWords(2), '管理者が許可した HTML（2 個）は、公開すると書いたとおりに公開されます（スクリプトも動きます）。許可できるのは管理者だけで、内容が変わると許可は解除されます。');
});

const when = (at) => `t${at}`;

test('a note is one line of 200 characters at most, as the server keeps it', () => {
  assert.equal(cleanText('  見て\nください\t ね '), '見て ください ね');
  assert.equal(cleanText(''), '');
  assert.equal(cleanText('', true), null);
  assert.equal(cleanText(' \n ', true), null);
  assert.equal(cleanText('あ'.repeat(200)), 'あ'.repeat(200));
  assert.equal(cleanText('あ'.repeat(201)), null);
  assert.equal(cleanText('😀'.repeat(200)), '😀'.repeat(200), 'characters, not UTF-16 units');
  assert.equal(cleanText('a\u0000b'), null);
  assert.equal(cleanText(1), null);
});

test('the lines changed: taken out before put in, the rest the same', () => {
  const before = 'a\nb\nc\nd\n';
  const after = 'a\nB\nc\nd\ne\n';
  assert.deepEqual(lineDiff(before, after), [
    { kind: 'same', text: 'a' },
    { kind: 'del', text: 'b' },
    { kind: 'add', text: 'B' },
    { kind: 'same', text: 'c' },
    { kind: 'same', text: 'd' },
    { kind: 'add', text: 'e' },
  ]);
  assert.deepEqual(lineDiff('x\n', 'x\n'), [{ kind: 'same', text: 'x' }], 'the line end at the end makes no line');
  assert.deepEqual(lineDiff('', 'x\ny\n'), [{ kind: 'add', text: 'x' }, { kind: 'add', text: 'y' }]);
  assert.deepEqual(lineDiff('x\n', ''), [{ kind: 'del', text: 'x' }]);
});

test('a line moved is one taken out and one put in, and the common lines are kept', () => {
  const diff = lineDiff('1\n2\n3\n4\n', '2\n3\n1\n4\n');
  assert.deepEqual(countChanges(diff), { del: 1, add: 1 });
  assert.deepEqual(diff.filter((l) => l.kind === 'same').map((l) => l.text), ['2', '3', '4']);
});

test('read back, the diff gives both versions', () => {
  const before = Array.from({ length: 60 }, (_, i) => `line ${i % 7}`).join('\n');
  const after = Array.from({ length: 55 }, (_, i) => `line ${(i * 3) % 5}`).join('\n');
  const diff = lineDiff(before, after);
  assert.equal(diff.filter((l) => l.kind !== 'add').map((l) => l.text).join('\n'), before);
  assert.equal(diff.filter((l) => l.kind !== 'del').map((l) => l.text).join('\n'), after);
});

test('past the limit of steps, the rest is shown taken out and put in whole', () => {
  const before = 'top\na\nb\nc\nend\n';
  const after = 'top\nc\nb\na\nend\n';
  assert.deepEqual(lineDiff(before, after, 4), [
    { kind: 'same', text: 'top' },
    { kind: 'del', text: 'a' }, { kind: 'del', text: 'b' }, { kind: 'del', text: 'c' },
    { kind: 'add', text: 'c' }, { kind: 'add', text: 'b' }, { kind: 'add', text: 'a' },
    { kind: 'same', text: 'end' },
  ]);
  // A page of 3,000 lines rewritten is answered at once.
  const big = Array.from({ length: 3000 }, (_, i) => `<Text>${i}</Text>`).join('\n');
  const other = Array.from({ length: 3000 }, (_, i) => `<Text>${i + 1}x</Text>`).join('\n');
  const started = Date.now();
  assert.equal(lineDiff(big, other).length, 6000);
  assert.ok(Date.now() - started < 2000);
});

test('unchanged lines far from a change are folded, with three lines kept beside it', () => {
  const before = Array.from({ length: 20 }, (_, i) => `${i}`).join('\n');
  const after = before.replace('\n10\n', '\nten\n');
  const folded = foldDiff(lineDiff(before, after));
  assert.deepEqual(folded.map((l) => (l.kind === 'fold' ? `fold ${l.lines.length}` : `${l.kind} ${l.text}`)), [
    'fold 7', 'same 7', 'same 8', 'same 9', 'del 10', 'add ten', 'same 11', 'same 12', 'same 13', 'fold 6',
  ]);
  // A fold that would hide one line shows it instead.
  const short = foldDiff(lineDiff('a\nb\nc\nd\ne\n', 'a\nb\nc\nd\nE\n'));
  assert.ok(short.every((l) => l.kind !== 'fold'));
  assert.deepEqual(foldDiff(lineDiff('a\n', 'a\n')), [{ kind: 'same', text: 'a' }]);
});

const open = { id: 3, page: 'about', state: 'open', by: 'wr', at: 30, note: '', changed: false, mine: true };

test('what waits for an editor, and what a writer should see', () => {
  const reviews = [
    { ...open, id: 1, page: 'a', at: 50 },
    { ...open, id: 2, page: 'b', at: 10, mine: false },
    { ...open, id: 3, page: 'c', state: 'rejected', at: 20 },
    { ...open, id: 4, page: 'd', state: 'published', at: 40 },
    { ...open, id: 5, page: 'e', state: 'withdrawn', at: 60 },
  ];
  assert.deepEqual(waiting(reviews).map((r) => r.id), [2, 1]);
  assert.deepEqual(ownToSee(reviews).map((r) => r.id), [1, 3]);
});

test('the marks in the list, in words', () => {
  assert.deepEqual(markOf(open), { text: '公開依頼中', tone: 'waiting' });
  assert.equal(markOf({ ...open, changed: true }).text, '公開依頼中（依頼後に変更あり）');
  assert.deepEqual(markOf({ ...open, state: 'rejected' }), { text: '差し戻し', tone: 'rejected' });
  assert.equal(markOf({ ...open, state: 'published' }).text, '依頼は公開済み');
  assert.equal(markOf({ ...open, state: 'withdrawn' }), null);
  assert.equal(markOf(null), null);
});

test('the line in the editor says who, when and why, to the one who asked, an editor, another writer', () => {
  assert.equal(barWords(open, { canPublish: false, when }).text, '公開を依頼しています（t30）。編集者か管理者が確認します。');
  assert.equal(barWords(open, { canPublish: true, when }).text, '公開を依頼しています（t30）。編集者か管理者が確認します。', 'one\'s own, where the role is not known (behind a front)');
  assert.match(barWords({ ...open, changed: true }, { canPublish: false, when }).text, /依頼後に変更しました。確認されるのは依頼したときの内容です/);
  const theirs = { ...open, mine: false, note: '見て' };
  assert.equal(barWords(theirs, { canPublish: true, when }).text, '公開の依頼があります（wr、t30）。ひとこと：「見て」公開すると、この依頼は完了します。差し戻すときは一覧の「確認待ち」から操作します。');
  assert.equal(barWords(theirs, { canPublish: false, when }).text, '公開の依頼があります（wr、t30）。ひとこと：「見て」編集者か管理者が確認します。');
  const rejected = { ...open, state: 'rejected', decidedBy: 'ed', decidedAt: 40, reason: '写真を足して' };
  assert.equal(barWords(rejected, { canPublish: false, when }).text, '差し戻されました（ed、t40）。理由：「写真を足して」修正してから、もう一度依頼してください。');
  assert.equal(barWords({ ...rejected, mine: false }, { canPublish: true, when }).text, '差し戻されました（ed、t40）。理由：「写真を足して」');
  assert.equal(barWords({ ...open, state: 'published', decidedBy: null, decidedAt: 50, asRequested: true }, { canPublish: false, when }).text, '依頼した内容が公開されました（t50）。');
  assert.match(barWords({ ...open, state: 'published', decidedBy: 'ed', decidedAt: 50, asRequested: false }, { canPublish: false, when }).text, /ほかの内容が公開されました（ed、t50）/);
  assert.equal(barWords({ ...open, state: 'withdrawn' }, { canPublish: false, when }), null);
});

test('the writer\'s button: ask, ask again after writing, or asked', () => {
  assert.deepEqual(askButton(null), { text: '公開を依頼', disabled: false });
  assert.deepEqual(askButton(open), { text: '依頼済み', disabled: true });
  assert.deepEqual(askButton({ ...open, changed: true }), { text: '依頼し直す', disabled: false });
  assert.deepEqual(askButton({ ...open, mine: false }), { text: '公開を依頼', disabled: false });
  assert.deepEqual(askButton({ ...open, state: 'rejected' }), { text: '公開を依頼', disabled: false });
});

test('requests are offered only where the server answers them (a front may not relay their ways)', () => {
  assert.equal(reviewsAnswered({ wge: 1, ok: true, reviews: [] }), true);
  // A front that does not relay GET /api/reviews: its refusal, a page not of the API, no answer.
  assert.equal(reviewsAnswered({ wge: 1, ok: false, reason: 'not-found', message: 'ページが見つかりません。' }), false);
  assert.equal(reviewsAnswered({ ok: false, reason: 'blocked' }), false);
  assert.equal(reviewsAnswered({ ok: false, reason: 'network' }), false);
  assert.equal(reviewsAnswered({ ok: true }), false);
  // After a publish refused for the right to publish: the offer to ask, where requests are answered.
  const forbidden = { ok: false, reason: 'forbidden', message: '公開する権限がありません。' };
  assert.equal(offersAsk(forbidden, true), true);
  assert.equal(offersAsk(forbidden, false), false);
  assert.equal(offersAsk({ ok: false, reason: 'stale' }, true), false);
  assert.equal(offersAsk(undefined, true), false);
});

test('the window that publishes a request says the page\'s settings: its title, address, description, title for search results and whether search engines show it (review.md §5)', () => {
  const address = (path) => `/${path.replace(/(^|\/)index\.html$/, '$1')}`;
  const words = (lines) => lines.map((l) => [l.label, l.value, l.note ?? '', l.tone ?? '']);
  // A writer's page never published, its settings as the writer left them: all of them go out with it.
  const page = { id: 'about', title: '私たちについて', description: '合成の祭の紹介', path: 'about.html', livePath: null, seoTitle: '合成の祭について', noindex: true };
  assert.deepEqual(words(settingsLines(page, { first: true, address })), [
    ['タイトル', '私たちについて', '', ''],
    ['アドレス', '/about.html', '', ''],
    ['説明文', '合成の祭の紹介', '', ''],
    ['検索結果のタイトル', '合成の祭について', '', ''],
    ['検索エンジンでの表示', '検索エンジンに表示しない', '公開しても検索結果に表示されず、サイトマップにも入りません。', 'warn'],
  ]);
  // None set: said so, nothing to watch for.
  assert.deepEqual(words(settingsLines({ id: 'x', title: '', description: '', path: 'x.html', livePath: null }, { first: true, address })), [
    ['タイトル', '（タイトルなし）', '', ''],
    ['アドレス', '/x.html', '', ''],
    ['説明文', 'なし', '', ''],
    ['検索結果のタイトル', 'なし（タイトルを使います）', '', ''],
    ['検索エンジンでの表示', '表示する', '', ''],
  ]);
  // Published already: the address to move to is said against the one on the site now; the rest are
  // those of the page on the site (they are written to it when saved).
  const moving = settingsLines({ ...page, noindex: undefined, livePath: 'old/about.html' }, { first: false, address });
  assert.deepEqual(words(moving)[1], ['アドレス', '/about.html', '公開中は /old/about.html です。公開すると変わります。', 'changed']);
  assert.deepEqual(words(settingsLines({ ...page, livePath: 'about.html' }, { first: false, address }))[1], ['アドレス', '/about.html', '', '']);
  // A post: no address of its own to set.
  assert.deepEqual(words(settingsLines({ id: '20261201-a', title: '記事', description: '', seoTitle: '記事を読む', kind: 'post' }, { first: true, address })).map((l) => l[0]), ['タイトル', '説明文', '検索結果のタイトル', '検索エンジンでの表示']);
  // A page not in the list (deleted meanwhile): nothing said.
  assert.deepEqual(settingsLines(undefined, { first: true, address }), []);
});

test('the window that asks to publish says the two for search engines where set, so the writer sees what the editor will', () => {
  assert.equal(askSearchNote({ noindex: true, seoTitle: '合成の祭について' }), '検索結果のタイトルは「合成の祭について」です。「検索エンジンに表示しない」にしているため、公開されても検索結果に表示されません。');
  assert.equal(askSearchNote({ noindex: true }), '「検索エンジンに表示しない」にしているため、公開されても検索結果に表示されません。');
  assert.equal(askSearchNote({ noindex: false, seoTitle: '合成の祭について' }), '検索結果のタイトルは「合成の祭について」です。');
  assert.equal(askSearchNote({ noindex: false }), null);
  assert.equal(askSearchNote({ noindex: false, seoTitle: '' }), null);
  assert.equal(askSearchNote(null), null);
});

// A data type's thing (data.md §3), synthetic: every kind of field a request may change.
const eventType = {
  id: 'event', label: '企画', title: 'name',
  fields: [
    { name: 'name', label: 'タイトル', type: 'text', required: true, max: 120, translate: true },
    { name: 'place', label: '会場', type: 'text', required: true, max: 120 },
    { name: 'memo', label: 'メモ', type: 'longtext', required: false, max: 2000, translate: true },
    { name: 'seats', label: '定員', type: 'int', required: false },
    { name: 'photo', label: '写真', type: 'image', required: false },
    { name: 'host', label: '主催', type: 'ref', to: 'group', required: false },
  ],
};
const groups = { 'group/choir': '合成の合唱団' };
const refTitle = (to, key) => groups[`${to}/${key}`] ?? null;
const fieldWords = (lines) => lines.map((l) => [l.label, l.value, l.image ?? '', l.note ?? '', l.tone ?? '']);

test('a thing asked for the first time is shown field by field, as the window that publishes it says it (review.md §5)', () => {
  const asked = encode(eventType, { name: '合成の夕べ', place: '第 2 会場', memo: '一行目\n二行目', seats: 40, photo: '../media/0123456789abcdef.jpg', host: 'choir' });
  assert.deepEqual(fieldWords(entryLines(eventType, null, asked, { refTitle })), [
    ['タイトル', '合成の夕べ', '', '', ''],
    ['会場', '第 2 会場', '', '', ''],
    ['メモ', '一行目\n二行目', '', '', ''],
    ['定員', '40', '', '', ''],
    ['写真', '画像あり', '../media/0123456789abcdef.jpg', '', ''],
    ['主催', '合成の合唱団', '', '', ''],
  ]);
  // Empty fields say so; a reference to a thing not known is said by its name.
  assert.deepEqual(fieldWords(entryLines(eventType, null, encode(eventType, { name: '合成の夕べ', host: 'gone' }))).map((l) => l[1]), ['合成の夕べ', 'なし', 'なし', 'なし', 'なし', '#gone']);
  assert.equal(entrySummary(entryLines(eventType, null, asked), true), null, 'a first publish: the heading says so');
});

test('against the thing on the site, each field that would change says what it is there now', () => {
  const live = encode(eventType, { name: '合成の夕べ', place: '第 1 会場', memo: 'そのまま', seats: 40, photo: '../media/0123456789abcdef.jpg' });
  const asked = encode(eventType, { name: '合成の夕べ', place: '第 2 会場', memo: 'そのまま', seats: 0, photo: '../media/fedcba9876543210.png', host: 'choir' });
  const lines = entryLines(eventType, live, asked, { refTitle });
  assert.deepEqual(fieldWords(lines), [
    ['タイトル', '合成の夕べ', '', '', ''],
    ['会場', '第 2 会場', '', '公開中は「第 1 会場」です。公開すると変わります。', 'changed'],
    ['メモ', 'そのまま', '', '', ''],
    ['定員', '0', '', '公開中は「40」です。公開すると変わります。', 'changed'],
    ['写真', '画像あり', '../media/fedcba9876543210.png', '公開中は別の画像です。公開すると変わります。', 'changed'],
    ['主催', '合成の合唱団', '', '公開中は空欄です。公開すると変わります。', 'changed'],
  ]);
  assert.equal(entrySummary(lines, false), '4 個の項目を変更しています。');
  // A field emptied, and a picture taken off: what is on the site is said.
  const emptied = entryLines(eventType, live, encode(eventType, { name: '合成の夕べ', place: '第 1 会場', seats: 40 }));
  assert.deepEqual(fieldWords(emptied).filter((l) => l[4] === 'changed'), [
    ['メモ', 'なし', '', '公開中は「そのまま」です。公開すると変わります。', 'changed'],
    ['写真', 'なし', '', '公開中は「画像あり」です。公開すると変わります。', 'changed'],
  ]);
  assert.equal(entrySummary(entryLines(eventType, live, live), false), '違いはありません。');
});

test('a thing\'s translations are shown in each language either version has, named with the language (i18n.md §6)', () => {
  const langName = (lang) => ({ en: 'English' })[lang] ?? lang;
  const live = encode(eventType, { name: '合成の夕べ', place: '第 1 会場' }, { en: { name: 'Synthetic evening' } });
  const asked = encode(eventType, { name: '合成の夕べ', place: '第 1 会場' }, { en: { name: 'Synthetic night', memo: 'Doors at six' } });
  assert.deepEqual(fieldWords(entryLines(eventType, live, asked, { langName })).slice(6), [
    ['タイトル（English）', 'Synthetic night', '', '公開中は「Synthetic evening」です。公開すると変わります。', 'changed'],
    ['メモ（English）', 'Doors at six', '', '公開中は空欄です。公開すると変わります。', 'changed'],
  ]);
  // Without translations in either, no line of them.
  assert.equal(entryLines(eventType, null, encode(eventType, { name: '合成の夕べ' })).length, eventType.fields.length);
});

test('a thing\'s request refused for a required field says which in the window that publishes it', () => {
  assert.equal(incompleteWords('会場'), '「会場」が入力されていないため、公開できません。差し戻すか、データを開いて入力してから公開してください。');
  // Things may be asked for now (review.md §4.7): no words of the refusal the server no longer gives.
  assert.equal(Object.hasOwn(REFUSED, 'entry'), false);
});
