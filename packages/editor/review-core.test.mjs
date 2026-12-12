import test from 'node:test';
import assert from 'node:assert/strict';
import { askButton, barWords, cleanText, countChanges, foldDiff, lineDiff, markOf, offersAsk, ownToSee, rawHtmlWords, reviewsAnswered, waiting } from './review-core.mjs';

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
