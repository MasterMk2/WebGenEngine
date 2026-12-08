import { test } from 'node:test';
import assert from 'node:assert/strict';
import { changedText, describePlugin, originText } from './plugins-core.mjs';

test('a plugin that is off offers to be turned on with its rights', () => {
  const d = describePlugin({ state: 'off', permissions: [{ id: 'data-types', label: '…' }] });
  assert.equal(d.state, '無効');
  assert.deepEqual(d.action, { kind: 'enable', text: '上の権限を許可して有効にする', primary: true });
});

test('one that is on offers to be turned off, not as the main button', () => {
  assert.deepEqual(describePlugin({ state: 'on' }).action, { kind: 'disable', text: '無効にする', primary: false });
});

test('changed rights ask for a new approval, saying what was approved', () => {
  const d = describePlugin({ state: 'changed', approved: [] });
  assert.equal(d.action.kind, 'enable');
  assert.match(d.note, /前に許可した権限: なし/);
  assert.match(describePlugin({ state: 'changed', approved: ['data-types'] }).note, /data-types/);
});

test('one that cannot be turned on says why and who can fix it, with no button', () => {
  for (const state of ['broken', 'clash']) {
    const d = describePlugin({ state, problem: { key: 'types', message: '型「event」は、types.json の型と同じ名前です' } });
    assert.equal(d.action, null);
    assert.match(d.note, /^types: 型「event」/);
    assert.match(d.note, /サーバー管理者/);
  }
});

test('where a plugin is from (plugins.md §9): WebGenEngine\'s own, a copy of it, one of its names with other bytes', () => {
  assert.equal(originText({ bundled: true, from: 'wge' }), 'WebGenEngine に同梱');
  assert.match(originText({ bundled: true }), /同梱（サーバー管理者が置いたコピー）/);
  assert.match(originText({ bundled: false }), /内容が異なる/);
  assert.match(originText({ bundled: false, from: 'wge' }), /同梱のものと内容が異なる/);
  assert.equal(originText({}), '');
});

test('where only WebGenEngine\'s own scripts run, another\'s says why, with no button that would be refused', () => {
  for (const state of ['off', 'changed']) {
    const d = describePlugin({ state, sameOrigin: true, approved: [] });
    assert.equal(d.action, null);
    assert.match(d.note, /同じアドレス（オリジン）/);
    assert.match(d.note, /同梱のもの/);
  }
  assert.match(describePlugin({ state: 'off', sameOrigin: true, bundled: false }).note, /同じ名前ですが内容が異なります/);
  // Turned on before (§8.3): it stays on, and can be turned off.
  assert.deepEqual(describePlugin({ state: 'on', sameOrigin: true }).action, { kind: 'disable', text: '無効にする', primary: false });
});

test('a copy of WebGenEngine\'s own with other bytes is held: why, and how it comes back', () => {
  const d = describePlugin({ state: 'held', id: 'nav-menu', bundled: false, sameOrigin: true });
  assert.match(d.state, /停止中/);
  assert.deepEqual(d.action, { kind: 'disable', text: '無効にする', primary: false });
  assert.match(d.note, /WGE_DATA\/plugins\/nav-menu\//);
});

test('the line after a change', () => {
  assert.equal(changedText('出展', 'enable'), '「出展」を有効にしました。');
  assert.match(changedText('出展', 'disable'), /削除されていません/);
});
