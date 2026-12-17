// Tests of a page's title for search results in the editor's right panel (seo-core.mjs,
// docs/design/wp-import.md §12.9): kept as the server keeps it, refused as it refuses it.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { oneAtATime, SEO_TITLE_MAX, seoAfterSave, seoAsked, seoChanges, seoState, seoTitleHint, seoTitleProblem, seoTitleValue } from './seo-core.mjs';

test('one line, trimmed, as the server keeps it', () => {
  assert.equal(seoTitleValue('  合成の祭について \n| 合成の祭\t'), '合成の祭について | 合成の祭');
  assert.equal(seoTitleValue(''), '');
  assert.equal(seoTitleValue(undefined), '');
});

test('refused as Api::seoTitleOk refuses it: over 120 characters, a character that turns the writing', () => {
  assert.equal(SEO_TITLE_MAX, 120);
  assert.equal(seoTitleProblem(''), null);
  assert.equal(seoTitleProblem('あ'.repeat(120)), null);
  // Counted as characters (code points), as the server counts them: 120 emoji are 240 UTF-16 units.
  assert.equal(seoTitleProblem('😀'.repeat(120)), null);
  assert.match(seoTitleProblem('あ'.repeat(121)), /120 文字以内/);
  for (const c of ['‪', '‮', '⁦', '⁩', '\u0001', '\u007f']) {
    assert.match(seoTitleProblem(`合成${c}題名`), /書字方向を変える文字や表示されない文字/, JSON.stringify(c));
  }
  // The marks right-to-left writing needs stay.
  assert.equal(seoTitleProblem('合成‏題名‎'), null);
});

test('the note under the field: what an empty one writes, and how many characters', () => {
  assert.equal(seoTitleHint(''), '空のときは「ページのタイトル – サイトの名前」になります');
  assert.equal(seoTitleHint('合成の祭について'), '8 / 120 文字（サイトの名前は付けません）');
  // A site's top page, and its translations' (rendering.md §5.2): the site's name alone, as titleHint says.
  assert.equal(seoTitleHint('', { top: true }), '空のときは「サイトの名前」になります');
  assert.equal(seoTitleHint('合成', { top: true }), '2 / 120 文字（サイトの名前は付けません）');
});

// After a save (#267): what the server keeps becomes what was read; the fields show it only where they
// still have what was sent, so what was typed while the save was on its way is kept (and sent next).
test('seoAfterSave: the fields keep what was typed after the save was sent', () => {
  const answer = { seoTitle: 'B のタイトル', noindex: true };
  // Nothing typed meanwhile: the fields show the server's (another tab's title, say).
  assert.deepEqual(seoAfterSave({ seoTitle: '', noindex: false }, answer, { seoTitle: '', noindex: false }), { read: answer, show: answer });
  // Typed meanwhile: the field keeps it, what was read is the server's, so the next save sends it.
  const typed = seoAfterSave({ seoTitle: '', noindex: false }, answer, { seoTitle: 'A が打った', noindex: false });
  assert.deepEqual(typed, { read: answer, show: { seoTitle: 'A が打った', noindex: true } });
  assert.deepEqual(seoChanges(typed.show, typed.read), { seoTitle: 'A が打った' });
  // The box changed meanwhile: kept the same way.
  const ticked = seoAfterSave({ seoTitle: '', noindex: false }, { seoTitle: '', noindex: false }, { seoTitle: '', noindex: true });
  assert.deepEqual(ticked, { read: { seoTitle: '', noindex: false }, show: { seoTitle: '', noindex: true } });
  assert.deepEqual(seoChanges(ticked.show, ticked.read), { noindex: true });
  // The same words with other spaces are what was sent (the field is shown as the server keeps them).
  assert.deepEqual(seoAfterSave({ seoTitle: ' 合成 ', noindex: false }, { seoTitle: '合成' }, { seoTitle: ' 合成 ', noindex: false }).show, { seoTitle: '合成', noindex: false });
  // An answer without them (none set): empty and false.
  assert.deepEqual(seoAfterSave({ seoTitle: '', noindex: false }, {}, { seoTitle: '', noindex: false }).read, { seoTitle: '', noindex: false });
});

// Two tabs of one page (the review of #253, I3): what one did is not put back by the other's save of
// its title, because only what was changed in a tab since it read them is sent (wp-import.md §12.9).
test('seoChanges: only what changed since the page was read is sent with a save of its names', () => {
  const read = { seoTitle: '', noindex: false };
  // Tab A saves its title: neither is sent, so tab B's noindex (on the server now) stays.
  assert.deepEqual(seoChanges({ seoTitle: '', noindex: false }, read), {});
  // Tab A changes them: each sent.
  assert.deepEqual(seoChanges({ seoTitle: '合成 | 合成の祭', noindex: false }, read), { seoTitle: '合成 | 合成の祭' });
  assert.deepEqual(seoChanges({ seoTitle: '', noindex: true }, read), { noindex: true });
  assert.deepEqual(seoChanges({ seoTitle: '  合成  ', noindex: true }, { seoTitle: 'x', noindex: false }), { seoTitle: '合成', noindex: true });
  // Taken off: sent as empty and false.
  assert.deepEqual(seoChanges({ seoTitle: '', noindex: false }, { seoTitle: '合成', noindex: true }), { seoTitle: '', noindex: false });
  // A title the server would refuse is not sent (it keeps its own).
  assert.deepEqual(seoChanges({ seoTitle: 'あ'.repeat(121), noindex: false }, read), {});
  // The same words typed with other spaces are no change.
  assert.deepEqual(seoChanges({ seoTitle: ' 合成  の祭 ', noindex: false }, { seoTitle: '合成 の祭', noindex: false }), {});
});

// The night's e2e (2026-12-12, docs/design/e2e-checks.md §1.4 の 1): the title typed, then the box clicked at
// once. The field's change and the box's change each save; the second is sent before the first answers.
// A server that keeps what each save sends, as Api's meta does (a key left out is kept).
function server(start) {
  let kept = { ...start };
  return {
    take(changes) {
      kept = { ...kept, ...changes };
      return { ...(kept.seoTitle ? { seoTitle: kept.seoTitle } : {}), ...(kept.noindex ? { noindex: true } : {}) };
    },
    get kept() { return kept; },
  };
}

test('seoState: two saves crossing (the second sent before the first answers) leave "not shown" on, seen and kept', () => {
  const srv = server({ seoTitle: '', noindex: false });
  const state = seoState({});
  let fields = { seoTitle: '重なる検索タイトル', noindex: false };
  const a = state.body(fields); // the field's change
  fields = { ...fields, noindex: true }; // the box clicked at once
  const b = state.body(fields); // the box's change, sent before a's answer
  assert.deepEqual(b.changes, { seoTitle: '重なる検索タイトル', noindex: true });
  const answerA = srv.take(a.changes);
  const answerB = srv.take(b.changes);
  fields = { ...fields, ...state.saved(answerA, a, fields) };
  assert.equal(fields.noindex, true, 'the first answer does not untick what the second save sent');
  fields = { ...fields, ...state.saved(answerB, b, fields) };
  assert.deepEqual(fields, { seoTitle: '重なる検索タイトル', noindex: true });
  assert.deepEqual(srv.kept, { seoTitle: '重なる検索タイトル', noindex: true });
  // The next save, of the title only: nothing that turns "not shown" off.
  fields = { ...fields, seoTitle: '重なる検索タイトル（改）' };
  const c = state.body(fields);
  assert.deepEqual(c.changes, { seoTitle: '重なる検索タイトル（改）' });
  fields = { ...fields, ...state.saved(srv.take(c.changes), c, fields) };
  assert.deepEqual([fields, srv.kept], [{ seoTitle: '重なる検索タイトル（改）', noindex: true }, { seoTitle: '重なる検索タイトル（改）', noindex: true }]);
});

test('seoState: the answers coming back the other way round, what is seen and sent next still match what was ticked', () => {
  const srv = server({ seoTitle: '', noindex: false });
  const state = seoState({});
  let fields = { seoTitle: 'タイトル', noindex: false };
  const a = state.body(fields);
  fields = { ...fields, noindex: true };
  const b = state.body(fields);
  const answerA = srv.take(a.changes);
  const answerB = srv.take(b.changes);
  fields = { ...fields, ...state.saved(answerB, b, fields) };
  fields = { ...fields, ...state.saved(answerA, a, fields) };
  assert.equal(fields.noindex, true);
  // What the next save sends never turns it off: at most what is ticked, again.
  const c = state.body({ ...fields, seoTitle: 'タイトル（改）' });
  assert.notEqual(c.changes.noindex, false);
  srv.take(c.changes);
  assert.equal(srv.kept.noindex, true);
});

test('seoState: read as the page was given, and only what changed sent', () => {
  const state = seoState({ seoTitle: '前から', noindex: true });
  assert.deepEqual(state.body({ seoTitle: '前から', noindex: true }).changes, {});
  assert.deepEqual(state.body({ seoTitle: '前から', noindex: false }).changes, { noindex: false });
});

// The request to publish (review.mjs's window, review-core's askSearchNote) says the two as the right
// panel's fields have them: the fields are kept while a block's settings take the panel, and each save's
// answer has set them; the page's names as the editor read them are not what the server keeps after a save.
test('seoAsked: the two the request to publish tells, as the fields have them after the last save', () => {
  const asRead = { seoTitle: '', noindex: false };
  const state = seoState(asRead);
  // "Not shown in search engines" ticked and the title typed, then saved: the server keeps both.
  const sent = { seoTitle: ' 合成の祭について ', noindex: true };
  const fields = state.saved({ seoTitle: '合成の祭について', noindex: true }, state.body(sent), sent);
  assert.deepEqual(seoAsked(fields), { seoTitle: '合成の祭について', noindex: true });
  assert.notDeepEqual(seoAsked(fields), seoAsked(asRead));
  // As the server keeps the title: one line, trimmed; none set is empty and false.
  assert.deepEqual(seoAsked({ seoTitle: '  合成\n| 合成の祭 ', noindex: false }), { seoTitle: '合成 | 合成の祭', noindex: false });
  assert.deepEqual(seoAsked({ seoTitle: '', noindex: false }), { seoTitle: '', noindex: false });
});

test('oneAtATime: each job starts after the one before it ends, failed or not, in the order given', async () => {
  const inTurn = oneAtATime();
  const seen = [];
  const wait = (ms) => new Promise((r) => setTimeout(r, ms));
  const first = inTurn(async () => { seen.push('a start'); await wait(30); seen.push('a end'); return 'a'; });
  const second = inTurn(async () => { seen.push('b start'); throw new Error('b'); });
  const third = inTurn(async () => { seen.push('c start'); return 'c'; });
  assert.equal(await first, 'a');
  await assert.rejects(second, /b/);
  assert.equal(await third, 'c');
  assert.deepEqual(seen, ['a start', 'a end', 'b start', 'c start']);
});
