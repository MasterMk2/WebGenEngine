// Tests for rules-core.mjs: the shared cases in packages/server/fixtures/rules.json (FormRules.php
// runs them too), and the helpers only the screen has. Usage: node --test packages/editor/rules-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { blankRule, checkRefs, checkRules, conditionWords, copyable, entryLimitsNote, hourNote, ifWords, notCopyable, opsFor, picksChoice, pluginRuleRefused, pluginRuleSwitch, pluginRuleTurned, PRIVACY_NOTE, readRules, reasonWords, ruleId, rulesFile, runOf, testWords } from './rules-core.mjs';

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

test('the kinds of D26 (forms.md §2.2): a group of check boxes has no "equals" and is never copied; its "contains", a radio\'s "equals", picked from the choices', () => {
  assert.deepEqual(opsFor('checkboxes').map((o) => o.value), ['contains', 'filled', 'empty']);
  for (const t of ['radio', 'date', 'number']) assert.deepEqual(opsFor(t).map((o) => o.value), ['equals', 'contains', 'filled', 'empty'], t);
  assert.equal(copyable({ type: 'checkboxes' }), false);
  assert.equal(notCopyable({ type: 'checkboxes' }), 'チェックボックス（複数選択）の欄はコピーできません');
  for (const t of ['radio', 'date', 'number']) assert.equal(copyable({ type: t }), true, t);
  const picks = (type, is) => picksChoice({ type }, is);
  assert.deepEqual([picks('select', 'equals'), picks('radio', 'equals'), picks('checkboxes', 'contains')], [true, true, true]);
  assert.deepEqual([picks('select', 'contains'), picks('radio', 'contains'), picks('checkboxes', 'equals'), picks('text', 'equals'), picks('date', 'equals')], [false, false, false, false, false]);
  assert.equal(picksChoice(undefined, 'equals'), false);
  assert.equal(conditionWords({ field: 'days', is: 'contains', value: '1 日目' }, [{ name: 'days', label: '参加する日', type: 'checkboxes' }]), '「参加する日」が「1 日目」を含む');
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

test('a rule\'s runs: its own only (a rule named "constructor" or "map" finds nothing; the review\'s 7)', () => {
  assert.equal(runOf([], 'constructor'), null);
  assert.equal(runOf({}, 'constructor'), null);
  assert.equal(runOf({}, 'map'), null);
  assert.equal(runOf(null, 'stall'), null);
  assert.deepEqual(runOf({ stall: { at: 1, failed: [] } }, 'stall'), { at: 1, failed: [] });
  assert.deepEqual(runOf({ constructor: { at: 2, failed: [] } }, 'constructor'), { at: 2, failed: [] });
});

test('what the screen says of copying and of the limits (the review\'s 1, 4 and its note)', () => {
  assert.ok(PRIVACY_NOTE.includes('ゴミ箱に移しても') && PRIVACY_NOTE.includes('ほかの欄（1 行の文字・複数行の文字など）に書かれたメールアドレスや電話番号、氏名はそのままコピーされます'));
  assert.equal(entryLimitsNote({ entriesPerHour: 60, entriesPerDay: 300, entries: 2000 }, 12), 'ルールが作成する下書きは 1 時間 60 件・1 日 300 件まで、未確認のもの（未公開で、ゴミ箱に無いもの）は全体で 2000 件までです（現在 12 件）。下書きを公開するか削除すると、また作成します。');
  assert.ok(hourNote({ on: false, perHour: 10 }).includes('送信されず、あとからまとめて送ることもありません'));
  assert.ok(hourNote({ on: true, perHour: 10 }).includes('まとめて 1 通で通知します'));
  assert.equal(reasonWords('item-kind:link'), '項目「link」には、フォームの内容をコピーできないため、作成しませんでした');
  assert.equal(reasonWords('limit-day'), '1 日に作成できる数の上限に達しました');
  assert.ok(reasonWords('limit-all').includes('公開するか削除すると、また作成します'));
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

test('the test says whose a plugin\'s rule is (nocode-plugins.md §5.9)', () => {
  const text = testWords({
    rules: [{ label: '通知', enabled: true, applies: true, meets: true, actions: [], plugin: { id: 'notes', name: '申し込みのルール' } }],
    mail: { by: 'rule', rule: '通知', plugin: '申し込みのルール', subject: '【合成の祭】x', to: ['admin@example.jp'], content: false, fields: [], state: 'would' },
  }).map((l) => l.text);
  assert.ok(text.includes('プラグイン「申し込みのルール」のルール「通知」：条件に合います。'));
  assert.ok(text.some((t) => t.startsWith('メール：プラグイン「申し込みのルール」のルール「通知」の通知。')));
});

test('a plugin\'s rule turned off or on one by one (A9): the switch, what is said after, why it did not go', () => {
  const rule = { label: '通知', plugin: { id: 'notes', name: '申し込みのルール' }, ruleId: 'tell' };
  assert.deepEqual(pluginRuleSwitch({ ...rule, enabled: true, pluginEnabled: true, off: false }), { switch: true, on: true, words: '有効' });
  assert.deepEqual(pluginRuleSwitch({ ...rule, enabled: false, pluginEnabled: true, off: true }), { switch: true, on: false, words: '無効' });
  // One the plugin turned off has no switch: turning it on here would not make it run.
  assert.deepEqual(pluginRuleSwitch({ ...rule, enabled: false, pluginEnabled: false, off: false }), { switch: false, words: '無効（プラグインで設定）' });
  assert.deepEqual(pluginRuleSwitch({ ...rule, enabled: false, pluginEnabled: false, off: true }), { switch: false, words: '無効（プラグインで設定）' });
  assert.equal(pluginRuleTurned(rule, false), 'プラグイン「申し込みのルール」のルール「通知」を無効にしました。');
  assert.equal(pluginRuleTurned(rule, true), 'プラグイン「申し込みのルール」のルール「通知」を有効にしました。');
  assert.match(pluginRuleRefused({ reason: 'plugin-rules-changed' }), /再読み込みしてから操作してください。$/);
  assert.match(pluginRuleRefused({ reason: 'not-found' }), /有効なプラグインのルールにありません/);
  assert.match(pluginRuleRefused({ reason: 'storage' }), /変更できませんでした/);
});
