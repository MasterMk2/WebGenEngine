// The forms' rules (rules.html; docs/design/rules.md): listed (#), one made or changed (#new,
// #edit=<id>) and tested before it is saved. Admins only; the server refuses anyone else. The whole
// of rules.json is sent at each save with the hash read, so two people never write over each other.
// What the site's visitors typed never comes here: the test's values are the admin's own.

import { blankRule, checkRefs, checkRules, copyable, copyTargets, doWords, entryLimitsNote, hourNote, ifWords, MAX_ACTIONS, MAX_CONDITIONS, MAX_RULES, notCopyable, notifyWords, opsFor, picksChoice, pluginRuleRefused, pluginRuleSwitch, pluginRuleTurned, PRIVACY_NOTE, reasonWords, rulesFile, ruleId, runOf, takesValue, testWords, timeWords } from './rules-core.mjs';
import { call, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';
import { readerLinesOf, readersParts } from './plugin-host-core.mjs';

const $ = (id) => document.getElementById(id);
const TITLE = 'フォームのルール – WebGenEngine';

function el(tag, props = {}, ...children) {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...children.filter((c) => c !== null && c !== undefined));
  return e;
}

function status(id, words, kind = '') {
  $(id).textContent = words;
  $(id).className = `posts-status ${kind}`;
}

// What the server said last (GET /api/rules, or a save's answer).
let state = null;
// The rule on the screen, and which of the list it is (null: a new one).
let draft = null;
let editing = null;
// What the list says once back (a save, a deletion).
let backWith = null;
let uid = 0;
const nextId = (what) => `${what}-${++uid}`;

const rulesNow = () => state?.rules?.rules ?? [];
// The ids a new rule may not take: the rules' and those of rules deleted whose runs are recorded.
const takenIds = () => new Set([...rulesNow().map((r) => r.id), ...Object.keys(state?.runs ?? {})]);
const formOf = (name) => (state?.forms ?? []).find((f) => f.name === name) ?? null;
const fieldsOf = (name) => formOf(name)?.fields ?? [];
const typeOf = (id) => (state?.types ?? []).find((t) => t.id === id) ?? null;
const copy = (v) => JSON.parse(JSON.stringify(v));

// The plugins' screens on and approved (GET /api/plugin-ui, as an admin reads it: every one), for the
// line §2.4 の 2 adds to a rule copying into a type a screen reads (plugin-admin-ui.md). None where the
// site has no plugins or the way does not answer.
let screens = [];

// The lines that say which plugins' screens read what a rule's "entry" actions copy (§2.4 の 2).
// Each as a line, the plugins' names apart in a <bdi> (as this screen writes a plugin's name).
const readerLine = (className, segments) => el('p', { className }, ...segments.map((s) => (s.value ? el('bdi', { textContent: s.text }) : s.text)));
const readerLines = (rule) => readerLinesOf([rule], screens).map((segments) => readerLine('rule-readers', segments));

async function load() {
  // Asked only where plugins have a place (ping.plugins; elsewhere that way answers 404).
  const ui = ping?.plugins === true ? await call('/plugin-ui') : { ok: false };
  screens = ui.ok === true && Array.isArray(ui.screens) ? ui.screens : [];
  const res = await call('/rules');
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(route);
    $('rule-list').hidden = true;
    $('list-actions').hidden = true;
    status('status', res.reason === 'forbidden' ? 'フォームのルールは、管理者だけが表示・変更できます。'
      : res.reason === 'not-found' ? 'このサーバーの構成では、公開サイトのフォームを受け付けていないため、ルールを使えません（WebGenEngine 単独で動かし、公開サイトのアドレスを設定した場合に使えます）。'
        : said(res, 'ルールを読み込めませんでした。しばらくしてから開き直してください。'), 'error');
    return false;
  }
  state = res;
  return true;
}

// ------------------------------------------------------------ the list

function showList() {
  $('list-view').hidden = false;
  $('edit-view').hidden = true;
  document.title = TITLE;
  $('notify').hidden = false;
  $('notify-state').textContent = notifyWords(state.notify);
  const broken = state.problem ? `rules.json を読み込めません（${state.problem.at || '全体'}：${state.problem.message}）。ルールは動いていません。ルールを追加して保存すると、この内容で置き換えます。` : '';
  $('problem').textContent = broken;
  $('problem').hidden = broken === '';
  const list = $('rule-list');
  list.replaceChildren();
  list.hidden = false;
  const rules = rulesNow();
  const noForms = (state.forms ?? []).length === 0;
  if (rules.length === 0) {
    list.append(el('li', { className: 'empty', textContent: noForms
      ? 'ルールはまだありません。フォームのあるページを公開すると、そのフォームのルールを追加できます。'
      : 'ルールはまだありません。「＋ ルールを追加」から、フォームが送信されたときの動作を設定できます。' }));
  }
  rules.forEach((rule, i) => list.append(ruleLine(rule, i)));
  // The plugins' rules that run after these (nocode-plugins.md §5.9): shown, each turned off or on here (A9).
  const plugin = state.pluginRules ?? [];
  $('plugin-rules').hidden = plugin.length === 0;
  $('plugin-rule-list').replaceChildren(...plugin.map(pluginRuleLine));
  $('list-actions').hidden = false;
  $('add').disabled = noForms || rules.length >= MAX_RULES;
  $('add').title = noForms ? 'フォームのあるページを公開すると追加できます' : rules.length >= MAX_RULES ? `ルールは ${MAX_RULES} 個までです` : '';
  if (backWith) {
    status('status', backWith, 'ok');
    backWith = null;
  } else {
    status('status', '');
  }
}

function ruleLine(rule, i) {
  const fields = fieldsOf(rule.on.form);
  const form = formOf(rule.on.form);
  const li = el('li', { className: rule.enabled === false ? 'rule off' : 'rule' });
  const on = el('input', { type: 'checkbox', checked: rule.enabled !== false });
  on.setAttribute('aria-label', `ルール「${rule.label}」を有効にする`);
  on.addEventListener('change', () => toggle(i, on));
  const head = el('div', { className: 'rule-head' },
    el('label', { className: 'notify-check rule-on' }, on, el('span', { textContent: '有効' })),
    el('a', { className: 'rule-name', href: `#edit=${encodeURIComponent(rule.id)}`, textContent: rule.label }));
  const where = form ? `フォーム「${rule.on.form}」（${form.pages.map((p) => `ページ「${p.title}」`).join('、')}）` : `フォーム「${rule.on.form}」（公開中のページにありません）`;
  const body = el('div', { className: 'rule-body' },
    el('p', { className: 'post-meta', textContent: where }),
    el('p', { textContent: `条件：${ifWords(rule, fields)}` }),
    el('p', { textContent: `動作：${doWords(rule, state.types)}` }),
    ...readerLines(rule));
  for (const p of (state.problems ?? []).filter((x) => x.rule === i)) body.append(el('p', { className: 'rule-warn', textContent: `注意：${p.message}` }));
  const runs = runOf(state.runs, rule.id);
  for (const f of runs?.failed ?? []) {
    body.append(el('p', { className: 'rule-warn', textContent: `最後の${f.action === 'notify' ? 'メール通知' : 'データの作成'}が失敗しました（${timeWords(f.at)}。${reasonWords(f.reason)}）` }));
  }
  if (runs && (runs.failed ?? []).length === 0) body.append(el('p', { className: 'posts-hint', textContent: `最後に実行した日時：${timeWords(runs.at)}` }));
  const actions = el('div', { className: 'account-actions rule-buttons' });
  const edit = el('a', { className: 'link', href: `#edit=${encodeURIComponent(rule.id)}`, textContent: '編集' });
  const up = el('button', { type: 'button', textContent: '上へ移動', hidden: i === 0 });
  up.setAttribute('aria-label', `ルール「${rule.label}」を上へ移動`);
  up.addEventListener('click', () => move(i));
  const del = el('button', { type: 'button', className: 'danger', textContent: '削除' });
  del.setAttribute('aria-label', `ルール「${rule.label}」を削除`);
  del.addEventListener('click', () => remove(i));
  actions.append(edit, up, del);
  li.append(head, body, actions);
  return li;
}

// A plugin's rule as the list shows the site's, without what changes what it is: whose it is, its form, its
// conditions and actions, what it names that the site has not, and its last run; and its switch "有効" (A9),
// but for one the plugin turned off.
function pluginRuleLine(rule) {
  const fields = fieldsOf(rule.on.form);
  const form = formOf(rule.on.form);
  const li = el('li', { className: rule.enabled === false ? 'rule off' : 'rule' });
  const sw = pluginRuleSwitch(rule);
  // Not "state": that is the screen's (its types and runs, read below).
  let mark;
  if (sw.switch) {
    const on = el('input', { type: 'checkbox', checked: sw.on });
    on.setAttribute('aria-label', `プラグイン「${rule.plugin?.name ?? ''}」のルール「${rule.label}」を有効にする`);
    on.addEventListener('change', () => turnPluginRule(rule, on));
    mark = el('label', { className: 'notify-check rule-on' }, on, el('span', { textContent: '有効' }));
  } else {
    mark = el('span', { className: 'rule-state rule-state-off', textContent: sw.words });
  }
  // What the plugin wrote (its name, the rule's label) each isolated, the state as WGE says it before them
  // (the review of ⑤b, 低-1).
  li.append(el('div', { className: 'rule-head' },
    mark,
    el('bdi', { className: 'rule-name', textContent: rule.label }),
    el('span', { className: 'post-meta' }, 'プラグイン「', el('bdi', { textContent: rule.plugin?.name ?? '' }), '」')));
  const where = form ? `フォーム「${rule.on.form}」（${form.pages.map((p) => `ページ「${p.title}」`).join('、')}）` : `フォーム「${rule.on.form}」（公開中のページにありません）`;
  const body = el('div', { className: 'rule-body' },
    el('p', { className: 'post-meta', textContent: where }),
    el('p', { textContent: `条件：${ifWords(rule, fields)}` }),
    el('p', { textContent: `動作：${doWords(rule, state.types)}` }),
    ...readerLines(rule));
  for (const p of rule.problems ?? []) body.append(el('p', { className: 'rule-warn', textContent: `注意：${p.message}` }));
  const runs = runOf(state.runs, rule.id);
  for (const f of runs?.failed ?? []) {
    body.append(el('p', { className: 'rule-warn', textContent: `最後の${f.action === 'notify' ? 'メール通知' : 'データの作成'}が失敗しました（${timeWords(f.at)}。${reasonWords(f.reason)}）` }));
  }
  if (runs && (runs.failed ?? []).length === 0) body.append(el('p', { className: 'posts-hint', textContent: `最後に実行した日時：${timeWords(runs.at)}` }));
  li.append(body);
  return li;
}

/**
 * Sends the rules as they would be after a change: the whole file with the hash read. On a refusal,
 * says why and leaves the screen as it is. Returns whether it was saved.
 */
async function save(rules, statusId) {
  const res = await call('/rules', { rules: rulesFile(rules), expectedHash: state.hash });
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    if (res.reason === 'rules-changed') {
      const again = el('button', { type: 'button', textContent: '再読み込み' });
      again.addEventListener('click', async () => {
        if (await load()) route();
      });
      $(statusId).replaceChildren('ほかの人がルールを変更しました。再読み込みしてから、もう一度変更してください（この画面の変更は失われます）。', again);
      $(statusId).className = 'posts-status error';
    } else {
      status(statusId, said(res, '保存できませんでした。もう一度押してください。'), 'error');
    }
    return false;
  }
  state = res;
  return true;
}

/**
 * Turns a plugin's rule off or back on (POST /api/rules/plugin, against the plugins' rules as read): the
 * list is shown again from the answer. Refused (another's change, a new version of the plugin): said, the
 * switch put back.
 */
async function turnPluginRule(rule, box) {
  box.disabled = true;
  const res = await call('/rules/plugin', { plugin: rule.plugin?.id, rule: rule.ruleId, enabled: box.checked, expectedHash: state.pluginHash });
  box.disabled = false;
  if (!res.ok) {
    if (signedOut(res)) {
      offerSignIn(route);
    } else if (res.reason === 'plugin-rules-changed' || res.reason === 'not-found') {
      // As a save refused for another's change: the way back on the line that says so.
      const again = el('button', { type: 'button', textContent: '再読み込み' });
      again.addEventListener('click', async () => {
        if (await load()) route();
      });
      $('status').replaceChildren(pluginRuleRefused(res), again);
      $('status').className = 'posts-status error';
    } else {
      status('status', pluginRuleRefused(res), 'error');
    }
    box.checked = !box.checked;
    return;
  }
  state = res;
  backWith = pluginRuleTurned(rule, box.checked);
  showList();
}

async function toggle(i, box) {
  const rules = copy(rulesNow());
  rules[i].enabled = box.checked;
  box.disabled = true;
  const ok = await save(rules, 'status');
  box.disabled = false;
  if (!ok) {
    box.checked = !box.checked;
    return;
  }
  backWith = `ルール「${rules[i].label}」を${box.checked ? '有効' : '無効'}にしました。`;
  showList();
}

async function move(i) {
  const rules = copy(rulesNow());
  [rules[i - 1], rules[i]] = [rules[i], rules[i - 1]];
  if (await save(rules, 'status')) {
    backWith = `ルール「${rules[i - 1].label}」を上へ移動しました。`;
    showList();
  }
}

async function remove(i) {
  const rule = rulesNow()[i];
  if (!window.confirm(`ルール「${rule.label}」を削除しますか？\n作成済みのデータの下書きや、送信済みのメールはそのまま残ります。`)) return;
  const rules = copy(rulesNow()).filter((_, k) => k !== i);
  if (await save(rules, 'status')) {
    backWith = `ルール「${rule.label}」を削除しました。`;
    showList();
  }
}

$('add').addEventListener('click', () => {
  location.hash = '#new';
});

// ------------------------------------------------------------ one rule

function showEdit(index) {
  $('list-view').hidden = true;
  $('edit-view').hidden = false;
  editing = index;
  draft = index === null ? blankRule(state.forms ?? [], takenIds()) : copy(rulesNow()[index]);
  draft.enabled = draft.enabled !== false;
  $('edit-title').textContent = index === null ? 'ルールを追加' : 'ルールを編集';
  document.title = `${$('edit-title').textContent} – ${TITLE}`;
  $('rule-label').value = draft.label;
  $('rule-enabled').checked = draft.enabled;
  labelProblem('');
  fillForms();
  renderAll();
  status('edit-status', '');
  $('test-result').replaceChildren();
  $('edit-title').focus();
}

function renderAll() {
  renderIf();
  renderDo();
  renderTest();
}

function fillForms() {
  const select = $('rule-form');
  select.replaceChildren();
  for (const f of state.forms ?? []) {
    select.append(el('option', { value: f.name, textContent: `${f.name}（${f.pages.map((p) => p.title).join('、')}）` }));
  }
  if (!formOf(draft.on.form) && draft.on.form !== '') select.append(el('option', { value: draft.on.form, textContent: `${draft.on.form}（公開中のページにありません）` }));
  select.value = draft.on.form;
}

$('rule-form').addEventListener('change', () => {
  draft.on.form = $('rule-form').value;
  // Another form's fields: conditions and copies of fields it has not are let go; a notice names all of its fields.
  const names = new Set(fieldsOf(draft.on.form).map((f) => f.name));
  if (draft.if) {
    const how = draft.if.all ? 'all' : 'any';
    const rows = draft.if[how].filter((c) => names.has(c.field));
    draft.if = rows.length > 0 ? { [how]: rows } : undefined;
    if (!draft.if) delete draft.if;
  }
  for (const a of draft.do) {
    if (a.action === 'notify') a.fields = fieldsOf(draft.on.form).map((f) => f.name);
    else a.map = Object.fromEntries(Object.entries(a.map).filter(([, field]) => names.has(field)));
  }
  renderAll();
});

$('rule-label').addEventListener('input', () => {
  draft.label = $('rule-label').value;
  labelProblem('');
});
$('rule-enabled').addEventListener('change', () => {
  draft.enabled = $('rule-enabled').checked;
});

function labelProblem(words) {
  $('rule-label-error').textContent = words;
  if (words === '') $('rule-label').removeAttribute('aria-invalid');
  else $('rule-label').setAttribute('aria-invalid', 'true');
}

// ---------------------------------------- conditions

const rowsOf = () => (draft.if ? draft.if[draft.if.all ? 'all' : 'any'] : []);
const howOf = () => (draft.if?.any ? 'any' : 'all');

function setRows(rows, how = howOf()) {
  if (rows.length === 0) delete draft.if;
  else draft.if = { [how]: rows };
}

function renderIf() {
  const rows = rowsOf();
  const fields = fieldsOf(draft.on.form);
  $('if-how').hidden = rows.length < 2;
  for (const r of document.querySelectorAll('input[name="if-how"]')) r.checked = r.value === howOf();
  $('if-none').hidden = rows.length > 0;
  $('if-add').disabled = fields.length === 0 || rows.length >= MAX_CONDITIONS;
  const list = $('if-rows');
  list.replaceChildren();
  rows.forEach((c, j) => {
    const field = fields.find((f) => f.name === c.field);
    const fieldId = nextId('if-field');
    const pick = el('select', { id: fieldId });
    for (const f of fields) pick.append(el('option', { value: f.name, textContent: f.label }));
    if (!field) pick.append(el('option', { value: c.field, textContent: `${c.field}（フォームにありません）` }));
    pick.value = c.field;
    pick.addEventListener('change', () => {
      const f = fields.find((x) => x.name === pick.value);
      const ops = opsFor(f?.type).map((o) => o.value);
      rows[j] = { field: pick.value, is: ops.includes(c.is) ? c.is : ops[0] };
      if (takesValue(rows[j].is)) rows[j].value = picksChoice(f, rows[j].is) ? (f.options?.[0] ?? '') : '';
      setRows(rows);
      renderIf();
    });
    const opId = nextId('if-op');
    const op = el('select', { id: opId });
    for (const o of opsFor(field?.type)) op.append(el('option', { value: o.value, textContent: o.label }));
    op.value = c.is;
    op.addEventListener('change', () => {
      rows[j] = { field: c.field, is: op.value };
      // Picked from the choices with none yet (a comparison of another kind before): the first, not an empty one 「（選択肢にありません）」.
      if (takesValue(op.value)) rows[j].value = picksChoice(field, op.value) && (c.value ?? '') === '' ? (field.options?.[0] ?? '') : (c.value ?? '');
      setRows(rows);
      renderIf();
    });
    let value = null;
    if (takesValue(c.is)) {
      const valueId = nextId('if-value');
      if (picksChoice(field, c.is)) {
        value = el('select', { id: valueId });
        for (const o of field.options ?? []) value.append(el('option', { value: o, textContent: o }));
        if (!(field.options ?? []).includes(c.value)) value.append(el('option', { value: c.value, textContent: `${c.value}（選択肢にありません）` }));
        value.value = c.value;
        value.addEventListener('change', () => {
          rows[j].value = value.value;
        });
      } else {
        value = el('input', { type: 'text', id: valueId, value: c.value ?? '', maxLength: 100, autocomplete: 'off' });
        value.addEventListener('input', () => {
          rows[j].value = value.value;
        });
      }
      value.setAttribute('aria-label', `条件 ${j + 1} の値`);
    }
    pick.setAttribute('aria-label', `条件 ${j + 1} の欄`);
    op.setAttribute('aria-label', `条件 ${j + 1} の比較方法`);
    const del = el('button', { type: 'button', className: 'danger', textContent: '削除' });
    del.setAttribute('aria-label', `条件 ${j + 1} を削除`);
    del.addEventListener('click', () => {
      rows.splice(j, 1);
      setRows(rows);
      renderIf();
      $('if-add').focus();
    });
    list.append(el('li', { className: 'rule-row' }, pick, op, value, del));
  });
}

for (const r of document.querySelectorAll('input[name="if-how"]')) {
  r.addEventListener('change', () => setRows(rowsOf(), r.value));
}

$('if-add').addEventListener('click', () => {
  const f = fieldsOf(draft.on.form)[0];
  if (!f) return;
  const rows = rowsOf();
  const row = { field: f.name, is: opsFor(f.type)[0].value };
  if (takesValue(row.is)) row.value = f.type === 'select' ? (f.options?.[0] ?? '') : '';
  rows.push(row);
  setRows(rows);
  renderIf();
  $('if-rows').lastElementChild?.querySelector('select')?.focus();
});

// ---------------------------------------- actions

function renderDo() {
  const list = $('do-list');
  list.replaceChildren();
  const fields = fieldsOf(draft.on.form);
  draft.do.forEach((action, k) => list.append(action.action === 'notify' ? notifyBox(action, k, fields) : entryBox(action, k, fields)));
  if (draft.do.length === 0) list.append(el('p', { className: 'posts-hint', textContent: '動作がありません。「＋ メールで通知」か「＋ データの下書きを作成」から追加してください。' }));
  const full = draft.do.length >= MAX_ACTIONS;
  $('do-notify').disabled = full || draft.do.some((a) => a.action === 'notify');
  const types = state.types ?? [];
  $('do-entry').hidden = types.length === 0;
  $('do-entry').disabled = full;
  $('do-note').textContent = types.length === 0 ? 'データの下書きを作成するには、先にサイト設定の「データの種類」でデータの種類を作成してください。' : full ? `動作は 1 つのルールに ${MAX_ACTIONS} 個までです。` : '';
}

function actionHead(title, k) {
  const del = el('button', { type: 'button', className: 'danger', textContent: '削除' });
  del.setAttribute('aria-label', `動作「${title}」を削除`);
  del.addEventListener('click', () => {
    draft.do.splice(k, 1);
    renderDo();
    $('do-notify').focus();
  });
  return el('div', { className: 'rule-action-head' }, el('h3', { textContent: title }), del);
}

function notifyBox(action, k, fields) {
  const subjectId = nextId('subject');
  const subject = el('input', { type: 'text', id: subjectId, value: action.subject, maxLength: 60, autocomplete: 'off' });
  subject.addEventListener('input', () => {
    action.subject = subject.value;
  });
  const site = state.notify ? '【サイト名】' : '';
  const box = el('div', { className: 'rule-action' }, actionHead('メールで通知', k),
    el('div', { className: 'rule-field' }, el('label', { htmlFor: subjectId, textContent: '件名' }), subject,
      el('p', { className: 'posts-hint', textContent: `件名の先頭には${site}が付きます。送信された内容は件名に入りません。` })));
  // A rule that names no fields (written by hand) names them all: said so here, so one taken off leaves the rest.
  if (!Array.isArray(action.fields)) action.fields = fields.map((f) => f.name);
  const chosen = new Set(action.fields);
  const group = el('fieldset', { className: 'rule-checks' }, el('legend', { textContent: '本文に含める欄' }));
  for (const f of fields) {
    const box2 = el('input', { type: 'checkbox', checked: chosen.has(f.name), value: f.name });
    box2.addEventListener('change', () => {
      const now = new Set(action.fields ?? []);
      if (box2.checked) now.add(f.name);
      else now.delete(f.name);
      action.fields = fields.map((x) => x.name).filter((n) => now.has(n));
    });
    group.append(el('label', { className: 'notify-check' }, box2, ` ${f.label}`));
  }
  const content = state.notify?.content === true;
  const to = state.notify?.to?.length ?? 0;
  box.append(group, el('p', { className: 'posts-hint', textContent: `宛先は、お問い合わせの「通知の設定」の宛先です（現在 ${to} 件）。${content ? '通知の設定で「内容を含める」がオンのため、選んだ欄を本文に含めます。' : '通知の設定で「内容を含める」がオフのため、本文に欄の内容は含めず、件名だけがこのルールの件名になります。'}${hourNote(state.notify)}` }));
  return box;
}

function entryBox(action, k, fields) {
  const typeId = nextId('type');
  const type = el('select', { id: typeId });
  for (const t of state.types ?? []) type.append(el('option', { value: t.id, textContent: t.label }));
  if (!typeOf(action.type)) type.append(el('option', { value: action.type, textContent: `${action.type}（このデータの種類はありません）` }));
  type.value = action.type;
  type.addEventListener('change', () => {
    action.type = type.value;
    action.map = defaultMap(typeOf(type.value), fields);
    renderDo();
  });
  const box = el('div', { className: 'rule-action' }, actionHead('データの下書きを作成', k),
    el('div', { className: 'rule-field' }, el('label', { htmlFor: typeId, textContent: 'データの種類' }), type));
  const t = typeOf(action.type);
  const table = el('div', { className: 'rule-map' });
  table.append(el('p', { className: 'rule-map-title', textContent: 'データの項目に、フォームのどの欄をコピーするか' }));
  for (const item of copyTargets(t)) {
    const id = nextId('map');
    const pick = el('select', { id });
    pick.append(el('option', { value: '', textContent: '（コピーしない）' }));
    for (const f of fields) {
      const why = notCopyable(f);
      pick.append(el('option', { value: f.name, textContent: why === '' ? f.label : `${f.label}（${why}）`, disabled: !copyable(f) }));
    }
    const now = action.map[item.name] ?? '';
    if (now !== '' && !fields.some((f) => f.name === now)) pick.append(el('option', { value: now, textContent: `${now}（フォームにありません）` }));
    pick.value = now;
    pick.addEventListener('change', () => {
      if (pick.value === '') delete action.map[item.name];
      else action.map[item.name] = pick.value;
    });
    table.append(el('div', { className: 'rule-map-row' }, el('label', { htmlFor: id, textContent: `${item.label}${item.required || item.name === t.title ? '（公開に必須）' : ''}` }), pick));
  }
  // Where the type chosen is one a plugin's screen reads, that it does, while the rule is being made (§2.4 の 2).
  const readers = readersParts(action, screens);
  box.append(table,
    el('p', { className: 'rule-privacy', textContent: PRIVACY_NOTE }),
    ...(readers === null ? [] : [readerLine('rule-privacy rule-readers', readers)]),
    el('p', { className: 'posts-hint', textContent: entryLimitsNote(state.limits, state.unseen) }));
  return box;
}

// The items of a type a form's field of the same name or label goes into, to begin with.
function defaultMap(type, fields) {
  const map = {};
  for (const item of copyTargets(type)) {
    const f = fields.find((x) => copyable(x) && (x.name === item.name || x.label === item.label));
    if (f) map[item.name] = f.name;
  }
  return map;
}

$('do-notify').addEventListener('click', () => {
  draft.do.push({ action: 'notify', subject: '', fields: fieldsOf(draft.on.form).map((f) => f.name) });
  renderDo();
  $('do-list').lastElementChild?.querySelector('input')?.focus();
});

$('do-entry').addEventListener('click', () => {
  const t = (state.types ?? [])[0];
  if (!t) return;
  draft.do.push({ action: 'entry', type: t.id, map: defaultMap(t, fieldsOf(draft.on.form)) });
  renderDo();
  $('do-list').lastElementChild?.querySelector('select')?.focus();
});

// ---------------------------------------- the test

function renderTest() {
  const box = $('test-fields');
  box.replaceChildren();
  for (const f of fieldsOf(draft.on.form)) {
    const id = nextId('test');
    let input;
    if (f.type === 'checkbox') {
      input = el('input', { type: 'checkbox', id, value: 'on' });
      input.dataset.field = f.name;
      box.append(el('label', { className: 'notify-check' }, input, ` ${f.label}`));
      continue;
    }
    if (f.type === 'select') {
      input = el('select', { id }, el('option', { value: '', textContent: '（未選択）' }), ...(f.options ?? []).map((o) => el('option', { value: o, textContent: o })));
    } else if (f.type === 'textarea') {
      input = el('textarea', { id, rows: 2 });
    } else {
      input = el('input', { type: f.type === 'email' ? 'email' : f.type === 'tel' ? 'tel' : 'text', id, autocomplete: 'off' });
    }
    input.dataset.field = f.name;
    box.append(el('div', { className: 'rule-field' }, el('label', { htmlFor: id, textContent: f.label }), input));
  }
  $('test-run').disabled = fieldsOf(draft.on.form).length === 0;
}

$('test-run').addEventListener('click', async () => {
  const values = {};
  for (const input of $('test-fields').querySelectorAll('[data-field]')) {
    values[input.dataset.field] = input.type === 'checkbox' ? (input.checked ? 'on' : '') : input.value;
  }
  const rules = withDraft();
  const problem = checkRules(rulesFile(rules) ?? { version: 1, rules: [] });
  const result = $('test-result');
  if (problem) {
    result.replaceChildren(el('li', { className: 'warn', textContent: `テストできません：${describe(problem)}` }));
    return;
  }
  $('test-run').disabled = true;
  result.replaceChildren(el('li', { textContent: 'テストしています…' }));
  const res = await call('/rules/test', { form: draft.on.form, values, rules: rulesFile(rules) ?? { version: 1, rules: [] } });
  $('test-run').disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    result.replaceChildren(el('li', { className: 'warn', textContent: said(res, 'テストできませんでした。もう一度押してください。') }));
    return;
  }
  result.replaceChildren(...testWords(res, fieldsOf(draft.on.form)).map((l) => el('li', { className: l.kind, textContent: l.text })));
});

// ---------------------------------------- saving

// The rules with the one on the screen in its place (or last, when new).
function withDraft() {
  const rule = copy(draft);
  rule.label = rule.label.trim();
  for (const a of rule.do) if (a.action === 'notify') a.subject = a.subject.trim();
  const rules = copy(rulesNow());
  if (editing === null) rules.push(rule);
  else rules[editing] = rule;
  return rules;
}

// A problem of checkRules in the screen's words: what it is about, then why.
function describe(problem) {
  const at = problem.at;
  const where = /\.label$/.test(at) ? 'ルール名'
    : /\.subject$/.test(at) ? 'メールの件名'
      : /\.value$/.test(at) ? '条件の値'
        : /\.map/.test(at) ? 'データにコピーする欄'
          : /\.do$/.test(at) ? '動作' : '';
  if (/\.map$/.test(at)) return 'データにコピーする欄を 1 つ以上選んでください';
  if (/\.do$/.test(at)) return '動作を 1 つ以上追加してください';
  return where === '' ? problem.message : `${where}：${problem.message}`;
}

$('edit-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  if (draft.label.trim() === '') {
    labelProblem('ルール名を入力してください');
    $('rule-label').focus();
    return;
  }
  if (editing === null) draft.id = ruleId(draft.label, takenIds());
  const rules = withDraft();
  const problem = checkRules(rulesFile(rules));
  if (problem) {
    if (/\.label$/.test(problem.at)) labelProblem(problem.message);
    status('edit-status', `保存できません。${describe(problem)}`, 'error');
    return;
  }
  const blocking = checkRefs(rules, Object.fromEntries((state.forms ?? []).map((f) => [f.name, f.fields])), state.types).find((p) => p.blocking);
  if (blocking) {
    status('edit-status', `保存できません。ルール「${rules[blocking.rule].label}」：${blocking.message}`, 'error');
    return;
  }
  $('save').disabled = true;
  status('edit-status', '保存しています…');
  const ok = await save(rules, 'edit-status');
  $('save').disabled = false;
  if (!ok) return;
  backWith = `ルール「${draft.label.trim()}」を保存しました。`;
  if (location.hash === '') showList();
  else location.hash = '';
});

function leave() {
  if (location.hash === '') showList();
  else location.hash = '';
}

$('cancel').addEventListener('click', leave);
$('edit-back').addEventListener('click', (event) => {
  event.preventDefault();
  leave();
});

// ------------------------------------------------------------ the address

function route() {
  if (state === null) return;
  const hash = location.hash;
  if (hash === '#new' && (state.forms ?? []).length > 0 && rulesNow().length < MAX_RULES) {
    showEdit(null);
    return;
  }
  const m = /^#edit=(.+)$/.exec(hash);
  const index = m ? rulesNow().findIndex((r) => r.id === decodeURIComponent(m[1])) : -1;
  if (index >= 0) showEdit(index);
  else showList();
}

const ping = await call('/ping');
if (loginNeeded(ping)) await goToLogin();
if (ping.ok === false) {
  status('status', said(ping, 'サーバーに接続できません。しばらくしてから開き直してください。'), 'error');
} else {
  showAccount(ping.account);
  if (await load()) {
    window.addEventListener('hashchange', route);
    route();
  }
}
