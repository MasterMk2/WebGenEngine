// The forms' rules on the screen (rules.html; docs/design/rules.md): what is wrong with them, by the
// same rules as packages/server/FormRules.php (both run packages/server/fixtures/rules.json), and the
// words and small helpers the screen uses. No DOM here. A rule is as rules.json has it:
// { id, label, enabled, on: { form }, if?: { all | any: [{ field, is, value? }] },
//   do: [{ action: "notify", subject, fields? } | { action: "entry", type, map: { item: field } }] }.

import { words } from './words.mjs';

export const MAX_RULES = 20;
export const MAX_CONDITIONS = 10;
export const MAX_ACTIONS = 3;
export const MAX_LABEL = 40;
export const MAX_SUBJECT = 60;
export const MAX_VALUE = 100;
export const MAX_FIELDS = 30;
/** Actions one message runs at most, all its rules together (FormRules::MAX_RUN). */
export const MAX_RUN = 10;
export const OPS = ['equals', 'contains', 'filled', 'empty'];
/** The kinds of form field whose values are never copied into data (nocode-plugins.md §8.1, 9 A). */
export const PRIVATE = ['email', 'tel'];
/** The kinds of data field a form's value may be copied into. */
export const COPIED_TO = ['text', 'longtext', 'choice'];

const IDENT = /^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/;
const MAX_IDENT = 32;
const TYPE_ID = /^[a-z][a-z0-9]{0,15}$/;
const ITEM = /^[a-z][a-z0-9_]{0,31}$/;
// json_decode's depth, as FormRules.php reads rules.json.
const DEPTH = 64;
// eslint-disable-next-line no-control-regex
const CONTROL = /[\u0000-\u001f\u007f]/;
const LONE_SURROGATE = /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/;
const SPACES = /^[ \t\n\r　]+|[ \t\n\r　]+$/g;

const WORD_KEYS = {
  json: 'rules.err.bad-json',
  shape: 'rules.err.shape',
  top: 'rules.err.top',
  unknown: 'rules.err.unknown',
  version: 'rules.err.version',
  rules: 'rules.err.rules',
  id: 'rules.err.id',
  twice: 'rules.err.twice',
  label: 'rules.err.label',
  bool: 'rules.err.bool',
  form: 'rules.err.form',
  if: 'rules.err.if',
  conditions: 'rules.err.conditions',
  field: 'rules.err.field',
  is: 'rules.err.is',
  value: 'rules.err.value',
  'no-value': 'rules.err.no-value',
  do: 'rules.err.do',
  action: 'rules.err.action',
  'notify-twice': 'rules.err.notify-twice',
  subject: 'rules.err.subject',
  fields: 'rules.err.fields',
  type: 'rules.err.type',
  map: 'rules.err.map',
  item: 'rules.err.item',
};
const MAX_FOR = {
  rules: MAX_RULES, id: MAX_IDENT, label: MAX_LABEL, form: MAX_IDENT,
  conditions: MAX_CONDITIONS, value: MAX_VALUE, do: MAX_ACTIONS, subject: MAX_SUBJECT,
  fields: MAX_FIELDS, map: MAX_FIELDS,
};

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const has = (o, k) => Object.prototype.hasOwnProperty.call(o, k);
const length = (s) => [...s].length;
export const strip = (s) => String(s).replace(SPACES, '');

// Code point order, as PHP's sort() of UTF-8 strings (JS's own sort compares UTF-16 units).
function byCodePoint(a, b) {
  const x = [...a];
  const y = [...b];
  for (let i = 0; i < Math.min(x.length, y.length); i++) {
    const d = x[i].codePointAt(0) - y[i].codePointAt(0);
    if (d !== 0) return d;
  }
  return x.length - y.length;
}

function depth(v) {
  if (v === null || typeof v !== 'object') return 0;
  let most = 0;
  for (const c of Object.values(v)) most = Math.max(most, depth(c));
  return most + 1;
}

// What PHP's json_decode refuses after JSON.parse took it (as data-core.mjs).
function unreadableInPhp(v) {
  if (typeof v === 'string') return LONE_SURROGATE.test(v);
  if (v === null || typeof v !== 'object') return false;
  return Object.entries(v).some(([k, c]) => LONE_SURROGATE.test(k) || (!Array.isArray(v) && k.startsWith('\u0000')) || unreadableInPhp(c));
}

const wrong = (at, code, name = '') => ({ at, code, message: words(WORD_KEYS[code], { name, ...(has(MAX_FOR, code) ? { max: MAX_FOR[code] } : {}) }) });
const ident = (v) => typeof v === 'string' && v.length <= MAX_IDENT && IDENT.test(v);
const line = (v, max) => typeof v === 'string' && !CONTROL.test(v) && strip(v) !== '' && length(v) <= max;
const whole = (v) => (typeof v === 'number' && Number.isInteger(v) ? v : null);

function unknown(object, known, at) {
  const extra = Object.keys(object).sort(byCodePoint).find((k) => !known.includes(k));
  return extra === undefined ? null : wrong(at === '' ? extra : `${at}.${extra}`, 'unknown', extra);
}

/**
 * rules.json's text read: { rules, problem } — the rules as parsed (problem null), or what is
 * wrong ({ at, code, message }). The same as FormRules::read (fixtures/rules.json).
 */
export function readRules(source) {
  let doc;
  try {
    doc = JSON.parse(source);
  } catch {
    return { rules: null, problem: wrong('', 'json') };
  }
  if (depth(doc) > DEPTH || unreadableInPhp(doc)) return { rules: null, problem: wrong('', 'json') };
  const problem = checkRules(doc);
  return problem === null ? { rules: doc, problem: null } : { rules: null, problem };
}

/** What is wrong with rules (parsed JSON), or null: the first thing, in FormRules::check's order. */
export function checkRules(doc) {
  if (!isObject(doc)) return wrong('', 'top');
  const bad = unknown(doc, ['version', 'rules'], '');
  if (bad) return bad;
  if (whole(doc.version) !== 1) return wrong('version', 'version');
  const rules = doc.rules;
  if (!Array.isArray(rules) || rules.length > MAX_RULES) return wrong('rules', 'rules');
  const ids = new Set();
  for (let i = 0; i < rules.length; i++) {
    const problem = checkRule(rules[i], `rules[${i}]`, ids);
    if (problem) return problem;
  }
  return null;
}

function checkRule(rule, at, ids) {
  if (!isObject(rule)) return wrong(at, 'shape');
  let bad = unknown(rule, ['id', 'label', 'enabled', 'on', 'if', 'do'], at);
  if (bad) return bad;
  if (!ident(rule.id)) return wrong(`${at}.id`, 'id');
  if (ids.has(rule.id)) return wrong(`${at}.id`, 'twice', rule.id);
  ids.add(rule.id);
  if (!line(rule.label, MAX_LABEL)) return wrong(`${at}.label`, 'label');
  if (has(rule, 'enabled') && typeof rule.enabled !== 'boolean') return wrong(`${at}.enabled`, 'bool');
  if (!isObject(rule.on)) return wrong(`${at}.on`, 'shape');
  bad = unknown(rule.on, ['form'], `${at}.on`);
  if (bad) return bad;
  if (!ident(rule.on.form)) return wrong(`${at}.on.form`, 'form');
  if (has(rule, 'if')) {
    bad = checkIf(rule.if, `${at}.if`);
    if (bad) return bad;
  }
  const actions = rule.do;
  if (!Array.isArray(actions) || actions.length === 0 || actions.length > MAX_ACTIONS) return wrong(`${at}.do`, 'do');
  const seen = { notify: false };
  for (let k = 0; k < actions.length; k++) {
    const here = `${at}.do[${k}]`;
    const action = actions[k];
    if (!isObject(action)) return wrong(here, 'shape');
    const kind = action.action;
    if (kind !== 'notify' && kind !== 'entry') return wrong(`${here}.action`, 'action');
    bad = unknown(action, kind === 'notify' ? ['action', 'subject', 'fields'] : ['action', 'type', 'map'], here);
    if (bad) return bad;
    bad = kind === 'notify' ? checkNotify(action, here, seen) : checkEntry(action, here);
    if (bad) return bad;
  }
  return null;
}

function checkIf(test, at) {
  if (!isObject(test)) return wrong(at, 'if');
  const bad = unknown(test, ['all', 'any'], at);
  if (bad) return bad;
  if (has(test, 'all') === has(test, 'any')) return wrong(at, 'if');
  const how = has(test, 'all') ? 'all' : 'any';
  const rows = test[how];
  if (!Array.isArray(rows) || rows.length === 0 || rows.length > MAX_CONDITIONS) return wrong(`${at}.${how}`, 'conditions');
  for (let j = 0; j < rows.length; j++) {
    const here = `${at}.${how}[${j}]`;
    const c = rows[j];
    if (!isObject(c)) return wrong(here, 'shape');
    const extra = unknown(c, ['field', 'is', 'value'], here);
    if (extra) return extra;
    if (!ident(c.field)) return wrong(`${here}.field`, 'field');
    if (typeof c.is !== 'string' || !OPS.includes(c.is)) return wrong(`${here}.is`, 'is');
    const compares = c.is === 'equals' || c.is === 'contains';
    if (compares && !line(c.value, MAX_VALUE)) return wrong(`${here}.value`, 'value');
    if (!compares && has(c, 'value')) return wrong(`${here}.value`, 'no-value');
  }
  return null;
}

function checkNotify(action, at, seen) {
  if (seen.notify) return wrong(at, 'notify-twice');
  seen.notify = true;
  if (!line(action.subject, MAX_SUBJECT)) return wrong(`${at}.subject`, 'subject');
  if (has(action, 'fields')) {
    const fields = action.fields;
    if (!Array.isArray(fields) || fields.length > MAX_FIELDS) return wrong(`${at}.fields`, 'fields');
    const names = new Set();
    for (let n = 0; n < fields.length; n++) {
      if (!ident(fields[n])) return wrong(`${at}.fields[${n}]`, 'field');
      if (names.has(fields[n])) return wrong(`${at}.fields[${n}]`, 'twice', fields[n]);
      names.add(fields[n]);
    }
  }
  return null;
}

function checkEntry(action, at) {
  if (typeof action.type !== 'string' || !TYPE_ID.test(action.type)) return wrong(`${at}.type`, 'type');
  const map = action.map;
  if (!isObject(map)) return wrong(`${at}.map`, 'map');
  const items = Object.keys(map).sort(byCodePoint);
  if (items.length === 0 || items.length > MAX_FIELDS) return wrong(`${at}.map`, 'map');
  for (const item of items) {
    if (!ITEM.test(item)) return wrong(`${at}.map.${item}`, 'item');
    if (!ident(map[item])) return wrong(`${at}.map.${item}`, 'field');
  }
  return null;
}

// ------------------------------------------------ what the rules name (FormRules::refs)

/**
 * What the rules name that the site does not have, or must not do (FormRules::refs): `forms` are the
 * forms published now, by name, each field as each page has it ({ name, label, type, options? });
 * `types` the data types as the editor has them. Each problem names its rule (`rule`, its index);
 * `blocking` ones refuse saving (a field of an e-mail address or a telephone number copied into
 * data), the others are said beside the rule.
 */
export function checkRefs(rules, forms, types) {
  const out = [];
  const byType = new Map((Array.isArray(types) ? types : []).map((t) => [t.id, t]));
  rules.forEach((rule, i) => {
    const at = `rules[${i}]`;
    const form = rule.on.form;
    const fields = has(forms, form) ? forms[form] : null;
    const say = (where, code, message, blocking = false) => out.push({ rule: i, at: where, code, message, blocking });
    if (fields === null) say(`${at}.on.form`, 'no-form', words('rules.ref.no-form', { form }));
    const of = (name) => (fields === null ? [] : fields.filter((f) => f.name === name));
    const missing = (where, name) => {
      if (fields !== null && of(name).length === 0) {
        say(where, 'no-field', words('rules.ref.no-field', { form, name }));
        return true;
      }
      return false;
    };
    if (rule.if) {
      const how = has(rule.if, 'all') ? 'all' : 'any';
      rule.if[how].forEach((c, j) => {
        const where = `${at}.if.${how}[${j}]`;
        if (missing(`${where}.field`, c.field) || fields === null) return;
        const f = of(c.field)[0];
        if (f.type === 'checkbox' && (c.is === 'equals' || c.is === 'contains')) {
          say(`${where}.is`, 'op-kind', words('rules.ref.op-checkbox', { label: f.label }));
        } else if (f.type === 'checkboxes' && c.is === 'equals') {
          // A group's choices checked are any number of them: one of them is "contains" (forms.md §2.2).
          say(`${where}.is`, 'op-kind', words('rules.ref.op-checks', { label: f.label }));
        } else if (picksChoice(f, c.is) && !(f.options ?? []).includes(strip(c.value))) {
          say(`${where}.value`, 'no-choice', words('rules.ref.no-choice', { value: c.value, label: f.label }));
        }
      });
    }
    rule.do.forEach((action, k) => {
      const where = `${at}.do[${k}]`;
      if (action.action === 'notify') {
        (action.fields ?? []).forEach((name, n) => missing(`${where}.fields[${n}]`, name));
        return;
      }
      const type = byType.get(action.type) ?? null;
      if (type === null) say(`${where}.type`, 'no-type', words('rules.ref.no-type', { type: action.type }));
      const items = new Map((type?.fields ?? []).map((f) => [f.name, f]));
      for (const item of Object.keys(action.map).sort(byCodePoint)) {
        const name = action.map[item];
        const here = `${where}.map.${item}`;
        if (type !== null && !items.has(item)) {
          say(here, 'no-item', words('rules.ref.no-item', { type: type.label, item }));
        } else if (type !== null && !COPIED_TO.includes(items.get(item).type)) {
          say(here, 'item-kind', words('rules.ref.item-kind', { label: items.get(item).label }));
        }
        if (missing(here, name) || fields === null) continue;
        const priv = of(name).filter((f) => PRIVATE.includes(f.type));
        if (priv.length > 0) {
          const what = words(priv[0].type === 'email' ? 'rules.ref.email' : 'rules.ref.tel');
          say(here, 'copy-private', words('rules.ref.copy-priv', { label: priv[0].label, what }), true);
        } else if (of(name).some((f) => f.type === 'checkbox')) {
          say(here, 'map-kind', words('rules.ref.copy-cb', { label: of(name)[0].label }));
        } else if (of(name).some((f) => f.type === 'checkboxes')) {
          say(here, 'map-kind', words('rules.ref.copy-cbs', { label: of(name)[0].label }));
        }
      }
    });
  });
  return out;
}

// ------------------------------------------------ the screen's words and helpers

/** The ways a field may be compared, by its kind: a check box is checked or not; a group of them has no "equals". */
export function opsFor(kind) {
  if (kind === 'checkbox') return [{ value: 'filled', label: words('rules.op.checked') }, { value: 'empty', label: words('rules.op.unchecked') }];
  const ops = [
    { value: 'equals', label: words('rules.op.equals') },
    { value: 'contains', label: words('rules.op.contains') },
    { value: 'filled', label: words('rules.op.filled') },
    { value: 'empty', label: words('rules.op.empty') },
  ];
  return kind === 'checkboxes' ? ops.slice(1) : ops;
}

/** Whether a comparison takes a value. */
export const takesValue = (is) => is === 'equals' || is === 'contains';

/** Whether a condition's value is one of the field's choices, picked from them: a select's or radio buttons' "equals", a group of check boxes' "contains" (FormRules::picksChoice). */
export const picksChoice = (field, is) => ((field?.type === 'select' || field?.type === 'radio') && is === 'equals') || (field?.type === 'checkboxes' && is === 'contains');

/** The form fields whose values may be copied into data: neither an e-mail address, a telephone number nor a check box (or a group of them). */
export function copyable(field) {
  return !PRIVATE.includes(field.type) && field.type !== 'checkbox' && field.type !== 'checkboxes';
}

const NOT_COPYABLE_KEYS = {
  email: 'rules.nocopy.email',
  tel: 'rules.nocopy.tel',
  checkbox: 'rules.nocopy.checkbox',
  checkboxes: 'rules.nocopy.checkboxes',
};

/** Why a field cannot be copied, in the screen's words ('' when it can). */
export function notCopyable(field) {
  return has(NOT_COPYABLE_KEYS, field.type) ? words(NOT_COPYABLE_KEYS[field.type]) : '';
}

/** A data type's fields a form's value may be copied into. */
export const copyTargets = (type) => (type?.fields ?? []).filter((f) => COPIED_TO.includes(f.type));

/**
 * A new rule's id from its label: the English letters and digits of the label, else "rule-<n>"; never
 * one of `taken`.
 */
export function ruleId(label, taken = new Set()) {
  const base = String(label ?? '').normalize('NFKC').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').replace(/^[0-9-]+/, '').slice(0, 24).replace(/-+$/, '');
  if (base !== '' && IDENT.test(base) && !taken.has(base)) return base;
  for (let n = 1; ; n++) {
    const id = base !== '' && IDENT.test(base) ? `${base}-${n}` : `rule-${n}`;
    if (!taken.has(id)) return id;
  }
}

/** A rule as the screen begins one: for the first form, no condition, a notice by e-mail. */
export function blankRule(forms, taken = new Set()) {
  const form = forms[0];
  return {
    id: ruleId('', taken),
    label: '',
    enabled: true,
    on: { form: form?.name ?? '' },
    do: [{ action: 'notify', subject: '', fields: (form?.fields ?? []).map((f) => f.name) }],
  };
}

/** The rules file written from the rules on the screen (null when there are none, as with no file). */
export function rulesFile(rules) {
  return rules.length === 0 ? null : { version: 1, rules };
}

/** A condition in words: 「種類」が「模擬店」と等しい. */
export function conditionWords(c, fields) {
  const f = fields.find((x) => x.name === c.field);
  const label = f?.label ?? c.field;
  if (f?.type === 'checkbox') {
    const state = words(c.is === 'filled' ? 'rules.op.checked' : 'rules.op.unchecked');
    return words('rules.cond.checkbox', { label, state });
  }
  const op = opsFor('text').find((o) => o.value === c.is)?.label ?? '';
  return takesValue(c.is)
    ? words('rules.cond.value', { label, value: c.value, op })
    : words('rules.cond.unary', { label, op });
}

/** A rule's conditions in a line, for the list. */
export function ifWords(rule, fields) {
  if (!rule.if) return words('rules.if.none');
  const how = rule.if.all ? 'all' : 'any';
  const list = rule.if[how].map((c) => conditionWords(c, fields));
  return list.length === 1 ? list[0] : list.join(words(how === 'all' ? 'rules.if.and' : 'rules.if.or'));
}

/** A rule's actions in a line, for the list. */
export function doWords(rule, types) {
  const sep = words('common.list.separator');
  return rule.do.map((a) => (a.action === 'notify'
    ? words('rules.do.notify', { subject: a.subject })
    : words('rules.do.entry', { type: (types ?? []).find((t) => t.id === a.type)?.label ?? a.type }))).join(sep);
}

const REASON_KEYS = {
  'no-type': 'rules.why.no-type',
  'limit-hour': 'rules.why.limit-hour',
  'limit-day': 'rules.why.limit-day',
  'limit-all': 'rules.why.limit-all',
  'no-recipients': 'rules.why.no-recip',
  limit: 'rules.why.limit',
  'mail-failed': 'rules.why.mail-fail',
  'not-ready': 'rules.why.not-ready',
  stopped: 'rules.why.stopped',
  storage: 'rules.why.storage',
  error: 'rules.why.error',
};

/** Why an action did not go, as the record or the test says it (rule_runs' reason), in words. */
export function reasonWords(reason) {
  const r = String(reason ?? '');
  const [code, detail] = [r.split(':')[0], r.split(':').slice(1).join(':')];
  if (code === 'copy-private') return words('rules.why.copy-priv', { detail });
  if (code === 'invalid') return words(detail ? 'rules.why.invalid-at' : 'rules.why.invalid', { detail });
  if (code === 'item-kind') return words('rules.why.item-kind', { detail });
  if (has(REASON_KEYS, code)) return words(REASON_KEYS[code]);
  if (code.startsWith('smtp-')) return words('rules.why.smtp');
  return words('rules.why.other', { code: r });
}

/**
 * What the list shows of a plugin's rule's switch (nocode-plugins.md §5.9, A9): one the plugin turned off
 * has none (an admin only takes back an admin's; it is said so); the others a switch "有効", on unless an
 * admin turned it off here.
 */
export function pluginRuleSwitch(rule) {
  if (rule?.pluginEnabled === false) return { switch: false, words: words('rules.pswitch.off') };
  return { switch: true, on: rule?.off !== true, words: words(rule?.off === true ? 'rules.line.off' : 'rules.line.on') };
}

/** What the list says once a plugin's rule was turned on or off here. */
export function pluginRuleTurned(rule, on) {
  return words(on ? 'rules.pturn.on' : 'rules.pturn.off', { plugin: rule?.plugin?.name ?? '', label: rule?.label ?? '' });
}

/** Why turning a plugin's rule did not go, in words (the answer of POST /api/rules/plugin). */
export function pluginRuleRefused(res) {
  if (res?.reason === 'plugin-rules-changed') return words('rules.prefuse.changed');
  if (res?.reason === 'not-found') return words('rules.prefuse.missing');
  return words('rules.prefuse.other');
}

/**
 * A rule's runs in GET /api/rules' `runs` (by the rules' ids), or null: only its own (a rule named
 * "constructor" never finds what an object has from its prototype).
 */
export function runOf(runs, id) {
  return runs !== null && typeof runs === 'object' && !Array.isArray(runs) && has(runs, id) ? runs[id] : null;
}

/**
 * Who sees what a rule copies into data, and where it stays (nocode-plugins.md §8.1, 9 A; the
 * independent review's note): only the kind of a field is looked at, never its name or what is in it.
 */
export const PRIVACY_NOTE = words('rules.privacy');

/** The drafts' limits, and how many the rules have left that no one has looked at yet. */
export function entryLimitsNote(limits, unseen) {
  if (!limits) return '';
  return words('rules.entry.limits', { hour: limits.entriesPerHour, day: limits.entriesPerDay, all: limits.entries, unseen: unseen ?? 0 });
}

/** What a rule's notice does past the hour's limit, by whether the built-in notices are on. */
export function hourNote(notify) {
  if (!notify) return '';
  return words(notify.on ? 'rules.hour.on' : 'rules.hour.off', { perHour: notify.perHour });
}

/** A time as the screen says it (the browser's time zone): 12月11日 10:05. */
export function timeWords(ms) {
  const d = new Date(ms);
  return words('rules.time', { month: d.getMonth() + 1, day: d.getDate(), hour: d.getHours(), minute: String(d.getMinutes()).padStart(2, '0') });
}

/** The line about the built-in notices at the top of the screen. */
export function notifyWords(notify) {
  if (!notify) return words('rules.notify.none');
  const to = notify.to?.length ?? 0;
  if (!notify.on) {
    return to > 0 ? words('rules.notify.off-to', { count: to }) : words('rules.notify.off-no-to');
  }
  const content = words(notify.content ? 'rules.notify.inc' : 'rules.notify.exc');
  return words('rules.notify.on', { count: to, content });
}

/**
 * The test's answer (POST /api/rules/test) in lines: for each rule of the form, whether it met the
 * conditions and what each action would do; then the one e-mail.
 */
export function testWords(result, fields) {
  const lines = [];
  const sep = words('common.list.separator');
  for (const r of result.rules.filter((x) => x.applies || x.enabled === false)) {
    // A plugin's rule (nocode-plugins.md §5.9) says whose it is; they come after the site's.
    const name = r.plugin
      ? words('rules.test.prule', { plugin: r.plugin.name, label: r.label })
      : words('rules.test.rule', { label: r.label });
    if (!r.applies) {
      lines.push({ kind: 'off', text: words('rules.test.off', { name }) });
      continue;
    }
    if (!r.meets) {
      lines.push({ kind: 'no', text: words('rules.test.no', { name }) });
      continue;
    }
    lines.push({ kind: 'yes', text: words('rules.test.yes', { name }) });
    for (const a of r.actions) {
      if (a.action === 'entry') {
        if (a.state === 'would') {
          const vals = a.values.map((v) => words('rules.test.entry-val', { label: v.label, value: v.value })).join(sep) || words('rules.test.entry-empty');
          lines.push({ kind: 'act', text: words('rules.test.entry-would', { type: a.typeLabel, values: vals }) });
        } else if (a.state === 'refused') {
          lines.push({ kind: 'warn', text: words('rules.test.entry-refused', { type: a.typeLabel ?? a.type, reason: reasonWords(a.reason) }) });
        } else if (a.state === 'skipped') {
          lines.push({ kind: 'warn', text: words('rules.test.entry-skip', { max: MAX_RUN }) });
        }
      } else if (a.state === 'skipped') {
        lines.push({ kind: 'note', text: words(a.reason === 'one-mail' ? 'rules.test.skip-mail' : 'rules.test.skip-max') });
      }
    }
  }
  if (lines.length === 0) lines.push({ kind: 'no', text: words('rules.test.none') });
  const m = result.mail;
  const to = (m.to ?? []).join(sep);
  if (m.by === 'rule') {
    const body = m.content
      ? words('rules.test.mail-body', { fields: m.fields.join(words('rules.test.mail-sep')) || words('rules.test.mail-none') })
      : words('rules.test.mail-subonly');
    const ruleMailKeys = {
      would: () => words('rules.test.mail-would', { subject: m.subject, to, body }),
      'no-recipients': () => words('rules.test.mail-no-to'),
      limit: () => words('rules.test.mail-limit'),
      held: () => words('rules.test.mail-held'),
      together: () => words('rules.test.mail-tog'),
    };
    const stateText = ruleMailKeys[m.state] ? ruleMailKeys[m.state]() : '';
    const pluginPart = m.plugin ? words('rules.test.mail-plugin', { plugin: m.plugin }) : '';
    lines.push({ kind: 'mail', text: words('rules.test.mail-rule', { plugin: pluginPart, rule: m.rule, state: stateText }) });
  } else if (m.by === 'built-in') {
    const suffix = m.state === 'held' ? words('rules.test.bi-held') : m.state === 'together' ? words('rules.test.bi-tog') : '';
    lines.push({ kind: 'mail', text: m.state === 'off' ? words('rules.test.mail-off') : words('rules.test.mail-bi', { to, suffix }) });
  } else {
    lines.push({ kind: 'mail', text: words('rules.test.mail-unavail') });
  }
  lines.push({ kind: 'end', text: words('rules.test.end') });
  return lines;
}
