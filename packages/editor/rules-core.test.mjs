// Tests for rules-core.mjs: the shared cases in packages/server/fixtures/rules.json (FormRules.php
// runs them too), and the helpers only the screen has. Usage: node --test packages/editor/rules-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { blankRule, checkRefs, checkRules, conditionWords, copyable, ifWords, notCopyable, opsFor, readRules, reasonWords, ruleId, rulesFile, testWords } from './rules-core.mjs';

const fixture = JSON.parse(readFileSync(new URL('../server/fixtures/rules.json', import.meta.url), 'utf8'));

for (const c of fixture.cases) {
  test(`rules.json: ${c.name}`, () => {
    const read = readRules(c.source);
    assert.deepEqual(read.problem, c.error);
    assert.equal(read.rules === null, c.error !== null);
  });
}

for (const c of fixture.refs.cases) {
  test(`rules.json refs: ${c.name}`, () => {
    assert.equal(checkRules({ version: 1, rules: c.rules }), null, 'the rules themselves are right');
    assert.deepEqual(checkRefs(c.rules, fixture.refs.forms, fixture.refs.types), c.problems);
  });
}

test('the fixture has cases of every problem', () => {
  const codes = new Set(fixture.cases.filter((c) => c.error).map((c) => c.error.code));
  for (const code of ['json', 'top', 'unknown', 'version', 'rules', 'shape', 'id', 'twice', 'label', 'bool', 'form', 'if', 'conditions', 'field', 'is', 'value', 'no-value', 'do', 'action', 'notify-twice', 'subject', 'fields', 'type', 'map', 'item']) {
    assert.ok(codes.has(code), code);
  }
  const refs = new Set(fixture.refs.cases.flatMap((c) => c.problems.map((p) => p.code)));
  for (const code of ['no-form', 'no-field', 'op-kind', 'no-choice', 'copy-private', 'map-kind', 'no-type', 'no-item', 'item-kind']) assert.ok(refs.has(code), code);
});

test('a check box is compared as checked or not; other fields four ways', () => {
  assert.deepEqual(opsFor('checkbox').map((o) => o.value), ['filled', 'empty']);
  assert.deepEqual(opsFor('select').map((o) => o.value), ['equals', 'contains', 'filled', 'empty']);
});

test('an e-mail address, a telephone number and a check box are never offered to be copied', () => {
  assert.equal(copyable({ type: 'email' }), false);
  assert.equal(copyable({ type: 'tel' }), false);
  assert.equal(copyable({ type: 'checkbox' }), false);
  assert.equal(copyable({ type: 'textarea' }), true);
  assert.equal(notCopyable({ type: 'email' }), 'メールアドレスの欄はコピーできません');
  assert.equal(notCopyable({ type: 'text' }), '');
});

test('a new rule: an id not taken, the first form, a notice with every field', () => {
  assert.equal(ruleId('Stall entry'), 'stall-entry');
  assert.equal(ruleId('出展の申し込み'), 'rule-1');
  assert.equal(ruleId('出展の申し込み', new Set(['rule-1', 'rule-2'])), 'rule-3');
  assert.equal(ruleId('Stall', new Set(['stall'])), 'stall-1');
  const blank = blankRule([{ name: 'apply', fields: [{ name: 'name' }, { name: 'kind' }] }]);
  assert.deepEqual(blank.on, { form: 'apply' });
  assert.deepEqual(blank.do, [{ action: 'notify', subject: '', fields: ['name', 'kind'] }]);
  assert.equal(rulesFile([]), null);
  assert.deepEqual(rulesFile([blank]), { version: 1, rules: [blank] });
});

test('conditions in words', () => {
  const fields = [{ name: 'kind', label: '種類', type: 'select' }, { name: 'agree', label: '同意する', type: 'checkbox' }];
  assert.equal(conditionWords({ field: 'kind', is: 'equals', value: '模擬店' }, fields), '「種類」が「模擬店」と等しい');
  assert.equal(conditionWords({ field: 'agree', is: 'filled' }, fields), '「同意する」がチェックあり');
  assert.equal(conditionWords({ field: 'kind', is: 'empty' }, fields), '「種類」が空');
  assert.equal(ifWords({ if: { any: [{ field: 'kind', is: 'filled' }, { field: 'agree', is: 'empty' }] } }, fields), '「種類」が空でない、または 「同意する」がチェックなし');
  assert.equal(ifWords({}, fields), '条件なし（このフォームのすべての送信）');
});

test('why an action did not go, in words', () => {
  assert.equal(reasonWords('invalid:category'), 'データの検査に通りませんでした（項目「category」）');
  assert.equal(reasonWords('copy-private:email'), 'メールアドレスか電話番号の欄（email）はコピーできないため、作成しませんでした');
  assert.equal(reasonWords('smtp-timeout'), '外部のメールサーバー（SMTP）に送信できませんでした');
  assert.equal(reasonWords('odd'), '送信または作成できませんでした（エラーコード: odd）');
});

test('the test\'s answer in words: nothing is sent or made', () => {
  const lines = testWords({
    rules: [
      { label: 'A', enabled: true, applies: true, meets: true, actions: [{ action: 'entry', state: 'would', typeLabel: '出展', values: [{ label: '名前', value: '合成' }] }, { action: 'notify', state: 'would' }] },
      { label: 'B', enabled: true, applies: true, meets: true, actions: [{ action: 'notify', state: 'skipped', reason: 'one-mail' }] },
      { label: 'C', enabled: true, applies: true, meets: false, actions: [] },
      { label: 'D', enabled: false, applies: false, meets: false, actions: [] },
    ],
    mail: { by: 'rule', rule: 'A', subject: '【合成の祭】出展', to: ['admin@example.jp'], content: false, fields: [], state: 'would' },
  });
  const text = lines.map((l) => l.text);
  assert.ok(text.includes('データ「出展」の下書きを作成します：名前「合成」'));
  assert.ok(text.some((t) => t.includes('1 回の送信でメールは 1 通まで')));
  assert.ok(text.includes('ルール「C」：条件に合いません。'));
  assert.ok(text.includes('ルール「D」：無効のため実行されません。'));
  assert.ok(text.includes('メール：ルール「A」の通知。件名「【合成の祭】出展」で admin@example.jp 宛てに送信します。通知の設定で内容を含めないため、件名だけが変わります。'));
  assert.equal(text.at(-1), 'テストでは、メールの送信もデータの作成もしていません。');
});
