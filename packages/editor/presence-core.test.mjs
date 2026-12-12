// Who else has a page open (presence-core.mjs, docs/design/editor-ux.md §6.1).
// Run: node --test packages/editor/presence-core.test.mjs

import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as core from './presence-core.mjs';

test('the line above the editor: who else has this page open, by name', () => {
  assert.equal(core.presenceWords({ others: [], elsewhere: false }), '');
  assert.equal(core.presenceWords({ others: ['hanako'], elsewhere: false }), 'hanako さんがこのページを編集中です。同じところを直すと、保存のときにお知らせします。');
  assert.equal(core.presenceWords({ others: ['hanako', 'taro'], elsewhere: false }), 'hanako さん、taro さんがこのページを編集中です。同じところを直すと、保存のときにお知らせします。');
  assert.equal(core.presenceWords({ others: ['a1', 'b2', 'c3'], elsewhere: false }), 'a1 さん、b2 さん、c3 さんがこのページを編集中です。同じところを直すと、保存のときにお知らせします。');
  // More than three: three names and how many more.
  assert.equal(core.presenceWords({ others: ['a1', 'b2', 'c3', 'd4', 'e5'], elsewhere: false }), 'a1 さん、b2 さん、c3 さんほか 2 人がこのページを編集中です。同じところを直すと、保存のときにお知らせします。');
  // One's own other tab: said apart, never as someone else.
  assert.equal(core.presenceWords({ others: [], elsewhere: true }), 'このページを別のタブ（または別の端末）でも開いています。');
  assert.equal(core.presenceWords({ others: ['hanako'], elsewhere: true }), 'hanako さんがこのページを編集中です。同じところを直すと、保存のときにお知らせします。このページを別のタブ（または別の端末）でも開いています。');
});

test('what the server said is read with care: names of their form only, nothing else shown', () => {
  assert.equal(core.presenceWords(null), '');
  assert.equal(core.presenceWords({ ok: false, reason: 'not-found' }), '');
  assert.equal(core.presenceWords({ others: 'hanako', elsewhere: 'yes' }), '');
  assert.equal(core.presenceWords({ others: ['<b>x</b>', 'hanako'], elsewhere: false }), 'hanako さんがこのページを編集中です。同じところを直すと、保存のときにお知らせします。');
  assert.deepEqual(core.namesOf({ others: ['taro', 'hanako', 'taro', 42] }), ['taro', 'hanako']);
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
