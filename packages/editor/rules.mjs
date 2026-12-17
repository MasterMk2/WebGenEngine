// The forms' rules (rules.html; docs/design/rules.md): listed (#), one made or changed (#new,
// #edit=<id>) and tested before it is saved. Admins only; the server refuses anyone else. The whole
// of rules.json is sent at each save with the hash read, so two people never write over each other.
// What the site's visitors typed never comes here: the test's values are the admin's own.

import { blankRule, checkRefs, checkRules, copyable, copyTargets, doWords, entryLimitsNote, hourNote, ifWords, MAX_ACTIONS, MAX_CONDITIONS, MAX_RULES, notCopyable, notifyWords, opsFor, picksChoice, pluginRuleRefused, pluginRuleSwitch, pluginRuleTurned, PRIVACY_NOTE, reasonWords, rulesFile, ruleId, runOf, takesValue, testWords, timeWords } from './rules-core.mjs';
import { call, firstCall, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';
import { readerLinesOf, readersParts } from './plugin-host-core.mjs';
import { applyWords, words, wordsParts } from './words.mjs';

applyWords();
const $ = (id) => document.getElementById(id);
const TITLE = words('rules.page.title');

function el(tag, props = {}, ...children) {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...children.filter((c) => c !== null && c !== undefined));
  return e;
}

function status(id, textWords, kind = '') {
  $(id).textContent = textWords;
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
    status('status', res.reason === 'forbidden' ? words('rules.load.forbidden')
      : res.reason === 'not-found' ? words('rules.load.not-found')
        : said(res, words('rules.load.err')), 'error');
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
  const broken = state.problem
    ? words('rules.list.broken', { at: state.problem.at || words('rules.list.broken-all'), message: state.problem.message })
    : '';
  $('problem').textContent = broken;
  $('problem').hidden = broken === '';
  const list = $('rule-list');
  list.replaceChildren();
  list.hidden = false;
  const rules = rulesNow();
  const noForms = (state.forms ?? []).length === 0;
  if (rules.length === 0) {
    list.append(el('li', { className: 'empty', textContent: words(noForms ? 'rules.list.empty-none' : 'rules.list.empty') }));
  }
  rules.forEach((rule, i) => list.append(ruleLine(rule, i)));
  // The plugins' rules that run after these (nocode-plugins.md §5.9): shown, each turned off or on here (A9).
  const plugin = state.pluginRules ?? [];
  $('plugin-rules').hidden = plugin.length === 0;
  $('plugin-rule-list').replaceChildren(...plugin.map(pluginRuleLine));
  $('list-actions').hidden = false;
  $('add').disabled = noForms || rules.length >= MAX_RULES;
  $('add').title = noForms ? words('rules.list.add-no-forms') : rules.length >= MAX_RULES ? words('rules.list.add-max', { max: MAX_RULES }) : '';
  if (backWith) {
    status('status', backWith, 'ok');
    backWith = null;
  } else {
    status('status', '');
  }
}

function whereLine(form, formName) {
  if (!form) return words('rules.line.not-live', { form: formName });
  const pages = form.pages.map((p) => words('rules.line.page', { title: p.title })).join(words('common.list.separator'));
  return words('rules.line.where', { form: formName, pages });
}

function ruleBody(rule, form, fields, problems) {
  const body = el('div', { className: 'rule-body' },
    el('p', { className: 'post-meta', textContent: whereLine(form, rule.on.form) }),
    el('p', { textContent: words('rules.line.if', { text: ifWords(rule, fields) }) }),
    el('p', { textContent: words('rules.line.do', { text: doWords(rule, state.types) }) }),
    ...readerLines(rule));
  for (const p of problems) body.append(el('p', { className: 'rule-warn', textContent: words('rules.line.warn', { message: p.message }) }));
  const runs = runOf(state.runs, rule.id);
  for (const f of runs?.failed ?? []) {
    body.append(el('p', { className: 'rule-warn', textContent: words(f.action === 'notify' ? 'rules.line.fail-notify' : 'rules.line.fail-entry', { time: timeWords(f.at), reason: reasonWords(f.reason) }) }));
  }
  if (runs && (runs.failed ?? []).length === 0) body.append(el('p', { className: 'posts-hint', textContent: words('rules.line.last-run', { time: timeWords(runs.at) }) }));
  return body;
}

function ruleLine(rule, i) {
  const fields = fieldsOf(rule.on.form);
  const form = formOf(rule.on.form);
  const li = el('li', { className: rule.enabled === false ? 'rule off' : 'rule' });
  const on = el('input', { type: 'checkbox', checked: rule.enabled !== false });
  on.setAttribute('aria-label', words('rules.line.toggle-label', { label: rule.label }));
  on.addEventListener('change', () => toggle(i, on));
  const head = el('div', { className: 'rule-head' },
    el('label', { className: 'notify-check rule-on' }, on, el('span', { textContent: words('rules.line.on') })),
    el('a', { className: 'rule-name', href: `#edit=${encodeURIComponent(rule.id)}`, textContent: rule.label }));
  const body = ruleBody(rule, form, fields, (state.problems ?? []).filter((x) => x.rule === i));
  const actions = el('div', { className: 'account-actions rule-buttons' });
  const edit = el('a', { className: 'link', href: `#edit=${encodeURIComponent(rule.id)}`, textContent: words('rules.line.edit') });
  const up = el('button', { type: 'button', textContent: words('rules.line.up'), hidden: i === 0 });
  up.setAttribute('aria-label', words('rules.line.up-label', { label: rule.label }));
  up.addEventListener('click', () => move(i));
  const del = el('button', { type: 'button', className: 'danger', textContent: words('rules.line.delete') });
  del.setAttribute('aria-label', words('rules.line.del-label', { label: rule.label }));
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
    on.setAttribute('aria-label', words('rules.plugin.toggle', { plugin: rule.plugin?.name ?? '', label: rule.label }));
    on.addEventListener('change', () => turnPluginRule(rule, on));
    mark = el('label', { className: 'notify-check rule-on' }, on, el('span', { textContent: words('rules.line.on') }));
  } else {
    mark = el('span', { className: 'rule-state rule-state-off', textContent: sw.words });
  }
  // What the plugin wrote (its name, the rule's label) each isolated, the state as WGE says it before them
  // (the review of ⑤b, 低-1).
  li.append(el('div', { className: 'rule-head' },
    mark,
    el('bdi', { className: 'rule-name', textContent: rule.label }),
    el('span', { className: 'post-meta' }, ...wordsParts('rules.plugin.owner', { name: el('bdi', { textContent: rule.plugin?.name ?? '' }) }))));
  li.append(ruleBody(rule, form, fields, rule.problems ?? []));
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
      const again = el('button', { type: 'button', textContent: words('rules.save.reload') });
      again.addEventListener('click', async () => {
        if (await load()) route();
      });
      $(statusId).replaceChildren(...wordsParts('rules.save.changed', { reload: again }));
      $(statusId).className = 'posts-status error';
    } else {
      status(statusId, said(res, words('rules.save.err')), 'error');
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
      const again = el('button', { type: 'button', textContent: words('rules.save.reload') });
      again.addEventListener('click', async () => {
        if (await load()) route();
      });
      $('status').replaceChildren(...wordsParts('rules.plugin.reload-line', { message: pluginRuleRefused(res), reload: again }));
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
  backWith = words(box.checked ? 'rules.toggle.on' : 'rules.toggle.off', { label: rules[i].label });
  showList();
}

async function move(i) {
  const rules = copy(rulesNow());
  [rules[i - 1], rules[i]] = [rules[i], rules[i - 1]];
  if (await save(rules, 'status')) {
    backWith = words('rules.move.done', { label: rules[i - 1].label });
    showList();
  }
}

async function remove(i) {
  const rule = rulesNow()[i];
  if (!window.confirm(words('rules.del.confirm', { label: rule.label }))) return;
  const rules = copy(rulesNow()).filter((_, k) => k !== i);
  if (await save(rules, 'status')) {
    backWith = words('rules.del.done', { label: rule.label });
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
  const heading = words(index === null ? 'rules.edit.add-title' : 'rules.edit.title');
  $('edit-title').textContent = heading;
  document.title = words('rules.page.edit-title', { what: heading, title: TITLE });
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
  const sep = words('common.list.separator');
  for (const f of state.forms ?? []) {
    select.append(el('option', { value: f.name, textContent: words('rules.form.opt', { name: f.name, pages: f.pages.map((p) => p.title).join(sep) }) }));
  }
  if (!formOf(draft.on.form) && draft.on.form !== '') select.append(el('option', { value: draft.on.form, textContent: words('rules.form.opt-missing', { name: draft.on.form }) }));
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

function labelProblem(textWords) {
  $('rule-label-error').textContent = textWords;
  if (textWords === '') $('rule-label').removeAttribute('aria-invalid');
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
    if (!field) pick.append(el('option', { value: c.field, textContent: words('rules.if.field-missing', { field: c.field }) }));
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
        if (!(field.options ?? []).includes(c.value)) value.append(el('option', { value: c.value, textContent: words('rules.if.val-missing', { value: c.value }) }));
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
      value.setAttribute('aria-label', words('rules.if.val-label', { index: j + 1 }));
    }
    pick.setAttribute('aria-label', words('rules.if.field-label', { index: j + 1 }));
    op.setAttribute('aria-label', words('rules.if.op-label', { index: j + 1 }));
    const del = el('button', { type: 'button', className: 'danger', textContent: words('rules.line.delete') });
    del.setAttribute('aria-label', words('rules.if.del-label', { index: j + 1 }));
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
  if (draft.do.length === 0) list.append(el('p', { className: 'posts-hint', textContent: words('rules.do.empty') }));
  const full = draft.do.length >= MAX_ACTIONS;
  $('do-notify').disabled = full || draft.do.some((a) => a.action === 'notify');
  const types = state.types ?? [];
  $('do-entry').hidden = types.length === 0;
  $('do-entry').disabled = full;
  $('do-note').textContent = types.length === 0 ? words('rules.do.no-types') : full ? words('rules.do.max', { max: MAX_ACTIONS }) : '';
}

function actionHead(title, k) {
  const del = el('button', { type: 'button', className: 'danger', textContent: words('rules.line.delete') });
  del.setAttribute('aria-label', words('rules.do.del-label', { title }));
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
  const site = state.notify ? words('rules.notify.site-tag') : '';
  const box = el('div', { className: 'rule-action' }, actionHead(words('rules.do.notify-title'), k),
    el('div', { className: 'rule-field' }, el('label', { htmlFor: subjectId, textContent: words('rules.notify.subject') }), subject,
      el('p', { className: 'posts-hint', textContent: words('rules.notify.sub-hint', { site }) })));
  // A rule that names no fields (written by hand) names them all: said so here, so one taken off leaves the rest.
  if (!Array.isArray(action.fields)) action.fields = fields.map((f) => f.name);
  const chosen = new Set(action.fields);
  const group = el('fieldset', { className: 'rule-checks' }, el('legend', { textContent: words('rules.notify.fields') }));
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
  box.append(group, el('p', { className: 'posts-hint', textContent: words(content ? 'rules.notify.hint-body' : 'rules.notify.hint-sub', { count: to, hour: hourNote(state.notify) }) }));
  return box;
}

function entryBox(action, k, fields) {
  const typeId = nextId('type');
  const type = el('select', { id: typeId });
  for (const t of state.types ?? []) type.append(el('option', { value: t.id, textContent: t.label }));
  if (!typeOf(action.type)) type.append(el('option', { value: action.type, textContent: words('rules.entry.type-missing', { type: action.type }) }));
  type.value = action.type;
  type.addEventListener('change', () => {
    action.type = type.value;
    action.map = defaultMap(typeOf(type.value), fields);
    renderDo();
  });
  const box = el('div', { className: 'rule-action' }, actionHead(words('rules.do.entry-title'), k),
    el('div', { className: 'rule-field' }, el('label', { htmlFor: typeId, textContent: words('rules.entry.type-label') }), type));
  const t = typeOf(action.type);
  const table = el('div', { className: 'rule-map' });
  table.append(el('p', { className: 'rule-map-title', textContent: words('rules.entry.map-title') }));
  for (const item of copyTargets(t)) {
    const id = nextId('map');
    const pick = el('select', { id });
    pick.append(el('option', { value: '', textContent: words('rules.entry.no-copy') }));
    for (const f of fields) {
      const why = notCopyable(f);
      pick.append(el('option', { value: f.name, textContent: why === '' ? f.label : words('rules.entry.not-copyable', { label: f.label, why }), disabled: !copyable(f) }));
    }
    const now = action.map[item.name] ?? '';
    if (now !== '' && !fields.some((f) => f.name === now)) pick.append(el('option', { value: now, textContent: words('rules.if.field-missing', { field: now }) }));
    pick.value = now;
    pick.addEventListener('change', () => {
      if (pick.value === '') delete action.map[item.name];
      else action.map[item.name] = pick.value;
    });
    const labelText = item.required || item.name === t.title ? words('rules.entry.required', { label: item.label }) : item.label;
    table.append(el('div', { className: 'rule-map-row' }, el('label', { htmlFor: id, textContent: labelText }), pick));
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
      input = el('select', { id }, el('option', { value: '', textContent: words('rules.test.unselected') }), ...(f.options ?? []).map((o) => el('option', { value: o, textContent: o })));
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
    result.replaceChildren(el('li', { className: 'warn', textContent: words('rules.test.bad', { reason: describe(problem) }) }));
    return;
  }
  $('test-run').disabled = true;
  result.replaceChildren(el('li', { textContent: words('rules.test.running') }));
  const res = await call('/rules/test', { form: draft.on.form, values, rules: rulesFile(rules) ?? { version: 1, rules: [] } });
  $('test-run').disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    result.replaceChildren(el('li', { className: 'warn', textContent: said(res, words('rules.test.err')) }));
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
  const where = /\.label$/.test(at) ? words('rules.desc.label')
    : /\.subject$/.test(at) ? words('rules.desc.subject')
      : /\.value$/.test(at) ? words('rules.desc.value')
        : /\.map/.test(at) ? words('rules.desc.map')
          : /\.do$/.test(at) ? words('rules.desc.do') : '';
  if (/\.map$/.test(at)) return words('rules.desc.need-map');
  if (/\.do$/.test(at)) return words('rules.desc.need-do');
  return where === '' ? problem.message : words('rules.desc.at', { where, message: problem.message });
}

$('edit-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  if (draft.label.trim() === '') {
    labelProblem(words('rules.save.need-label'));
    $('rule-label').focus();
    return;
  }
  if (editing === null) draft.id = ruleId(draft.label, takenIds());
  const rules = withDraft();
  const problem = checkRules(rulesFile(rules));
  if (problem) {
    if (/\.label$/.test(problem.at)) labelProblem(problem.message);
    status('edit-status', words('rules.save.bad', { reason: describe(problem) }), 'error');
    return;
  }
  const blocking = checkRefs(rules, Object.fromEntries((state.forms ?? []).map((f) => [f.name, f.fields])), state.types).find((p) => p.blocking);
  if (blocking) {
    status('edit-status', words('rules.save.blocking', { label: rules[blocking.rule].label, message: blocking.message }), 'error');
    return;
  }
  $('save').disabled = true;
  status('edit-status', words('rules.save.saving'));
  const ok = await save(rules, 'edit-status');
  $('save').disabled = false;
  if (!ok) return;
  backWith = words('rules.save.done', { label: draft.label.trim() });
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

const ping = await firstCall();
if (loginNeeded(ping)) await goToLogin();
if (ping.ok === false) {
  status('status', said(ping, words('rules.load.ping')), 'error');
} else {
  showAccount(ping.account);
  if (await load()) {
    window.addEventListener('hashchange', route);
    route();
  }
}
