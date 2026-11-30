import { test } from 'node:test';
import assert from 'node:assert/strict';
import { changedText, describePlugin } from './plugins-core.mjs';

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
    assert.match(d.note, /運営者/);
  }
});

test('the line after a change', () => {
  assert.equal(changedText('出展', 'enable'), '「出展」を有効にしました。');
  assert.match(changedText('出展', 'disable'), /消えていません/);
});
