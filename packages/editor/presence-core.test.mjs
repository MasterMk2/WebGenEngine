// Who else has a page open (presence-core.mjs, docs/design/editor-ux.md §6.1).
// Run: node --test packages/editor/presence-core.test.mjs

import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as core from './presence-core.mjs';

// What saving does when both save (§3.3: the later one chooses which to keep), said after the names.
const AFTER = 'がこのページを編集中です。相手が先に保存した場合は、あなたが保存するときに、どちらの内容を残すか選べます。';

test('the line above the editor: who else has this page open, by name', () => {
  assert.equal(core.presenceWords({ ok: true, others: [], elsewhere: false }), '');
  assert.equal(core.presenceWords({ ok: true, others: ['hanako'], elsewhere: false }), `hanako さん${AFTER}`);
  assert.equal(core.presenceWords({ ok: true, others: ['hanako', 'taro'], elsewhere: false }), `hanako さん、taro さん${AFTER}`);
  assert.equal(core.presenceWords({ ok: true, others: ['a1', 'b2', 'c3'], elsewhere: false }), `a1 さん、b2 さん、c3 さん${AFTER}`);
  // More than three: three names and how many more.
  assert.equal(core.presenceWords({ ok: true, others: ['a1', 'b2', 'c3', 'd4', 'e5'], elsewhere: false }), `a1 さん、b2 さん、c3 さんほか 2 人${AFTER}`);
  // One's own other tab: said apart, never as someone else.
  assert.equal(core.presenceWords({ ok: true, others: [], elsewhere: true }), 'このページを別のタブ（または別の端末）でも開いています。');
  assert.equal(core.presenceWords({ ok: true, others: ['hanako'], elsewhere: true }), `hanako さん${AFTER}このページを別のタブ（または別の端末）でも開いています。`);
});

test('what the server said is read with care: names of their form only, nothing else shown', () => {
  assert.equal(core.presenceWords(null), '');
  assert.equal(core.presenceWords({ ok: false, reason: 'not-found' }), '');
  assert.equal(core.presenceWords({ ok: true, others: 'hanako', elsewhere: 'yes' }), '');
  assert.equal(core.presenceWords({ ok: true, others: ['<b>x</b>', 'hanako'], elsewhere: false }), `hanako さん${AFTER}`);
  assert.deepEqual(core.namesOf({ others: ['taro', 'hanako', 'taro', 42] }), ['taro', 'hanako']);
});

test('what an answer does to the line: written, kept as it was, or no more beats', () => {
  // The server's own answer: the line is written from it.
  assert.equal(core.presenceStep(200, { wge: 1, ok: true, others: [], elsewhere: false }), 'show');
  // No such way here (a front, router.php: 404), signed out (401), not allowed (403), a way of another
  // method (405): nothing more is sent, the line is taken away.
  for (const status of [401, 403, 404, 405]) assert.equal(core.presenceStep(status, null), 'stop');
  // The server's error for a while (5xx, an answer not the API's), or not reached: the line as it was,
  // so that a screen reader does not say it again when it comes back.
  for (const status of [500, 502, 503, 504]) assert.equal(core.presenceStep(status, null), 'keep');
  assert.equal(core.presenceStep(200, null), 'keep');
  assert.equal(core.presenceStep(200, { ok: false }), 'keep');
  assert.equal(core.presenceStep(0, null), 'keep');
});

test('the mark in the list of pages', () => {
  assert.equal(core.presenceMark([]), '');
  assert.equal(core.presenceMark(['hanako']), '編集中：hanako さん');
  assert.equal(core.presenceMark(['hanako', 'taro']), '編集中：hanako さん、taro さん');
  assert.equal(core.presenceMark(['a1', 'b2', 'c3', 'd4']), '編集中：a1 さん、b2 さん、c3 さんほか 1 人');
  assert.equal(core.presenceMark(undefined), '');
});

test('a tab\'s mark: made in memory, of the form the server takes', () => {
  const a = core.newTab();
  const b = core.newTab();
  assert.match(a, /^[A-Za-z0-9_-]{22}$/);
  assert.notEqual(a, b);
});
