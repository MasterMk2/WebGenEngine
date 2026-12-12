// The forms' rules on the screen (rules.html; docs/design/rules.md): what is wrong with them, by the
// same rules as packages/server/FormRules.php (both run packages/server/fixtures/rules.json), and the
// words and small helpers the screen uses. No DOM here. A rule is as rules.json has it:
// { id, label, enabled, on: { form }, if?: { all | any: [{ field, is, value? }] },
//   do: [{ action: "notify", subject, fields? } | { action: "entry", type, map: { item: field } }] }.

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

const WORDS = {
  json: 'JSON として読めません',
  shape: '{ } で囲んだ形にしてください',
  top: '全体を { } で囲んだ形にしてください',
  unknown: '「%s」は使えない項目です',
  version: '1 にしてください',
  rules: `ルールを ${MAX_RULES} 個まで、[ ] で囲んで並べてください`,
  id: `英小文字で始まり、英小文字・数字・ハイフンでつないだ ${MAX_IDENT} 文字までの名前にしてください`,
  twice: '「%s」が 2 つあります',
  label: `空白だけでない 1〜${MAX_LABEL} 文字の 1 行にしてください`,
  bool: 'true か false にしてください',
  form: `フォームの識別名（英小文字で始まり、英小文字・数字・ハイフンでつないだ ${MAX_IDENT} 文字まで）にしてください`,
  if: '{ } で囲み、all か any のどちらか 1 つを書いてください',
  conditions: `条件を 1〜${MAX_CONDITIONS} 個、[ ] で囲んで並べてください`,
  field: 'フォームの欄の識別名にしてください',
  is: 'equals・contains・filled・empty のどれかにしてください',
  value: `空白だけでない 1〜${MAX_VALUE} 文字の 1 行にしてください`,
  'no-value': 'filled・empty には value を書きません',
  do: `動作を 1〜${MAX_ACTIONS} 個、[ ] で囲んで並べてください`,
  action: 'notify か entry にしてください',
  'notify-twice': 'メールで通知する動作は、1 つのルールに 1 つまでです',
  subject: `空白だけでない 1〜${MAX_SUBJECT} 文字の 1 行にしてください`,
  fields: `フォームの欄の識別名を ${MAX_FIELDS} 個まで、[ ] で囲んで並べてください`,
  type: 'データの種類の id（英小文字で始まる英小文字・数字 16 文字まで）にしてください',
  map: `データの項目とフォームの欄の対応を 1〜${MAX_FIELDS} 個、{ } で囲んで書いてください`,
  item: 'データの項目の名前（英小文字で始まる英小文字・数字・_ 32 文字まで）にしてください',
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

const wrong = (at, code, name = '') => ({ at, code, message: WORDS[code].replace('%s', name) });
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
    if (fields === null) say(`${at}.on.form`, 'no-form', `フォーム「${form}」は公開中のページにありません。ページを公開するまで、このルールは実行されません`);
    const of = (name) => (fields === null ? [] : fields.filter((f) => f.name === name));
    const missing = (where, name) => {
      if (fields !== null && of(name).length === 0) {
        say(where, 'no-field', `フォーム「${form}」に欄「${name}」がありません`);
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
          say(`${where}.is`, 'op-kind', `チェックの欄「${f.label}」は、「チェックあり」か「チェックなし」の条件にしてください`);
        } else if (f.type === 'checkboxes' && c.is === 'equals') {
          // A group's choices checked are any number of them: one of them is "contains" (forms.md §2.2).
          say(`${where}.is`, 'op-kind', `チェックボックス（複数選択）の欄「${f.label}」は、「を含む」「が空でない」「が空」の条件にしてください`);
        } else if (picksChoice(f, c.is) && !(f.options ?? []).includes(strip(c.value))) {
          say(`${where}.value`, 'no-choice', `「${c.value}」は欄「${f.label}」の選択肢にありません`);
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
      if (type === null) say(`${where}.type`, 'no-type', `データの種類「${action.type}」がありません`);
      const items = new Map((type?.fields ?? []).map((f) => [f.name, f]));
      for (const item of Object.keys(action.map).sort(byCodePoint)) {
        const name = action.map[item];
        const here = `${where}.map.${item}`;
        if (type !== null && !items.has(item)) {
          say(here, 'no-item', `データの種類「${type.label}」に項目「${item}」がありません`);
        } else if (type !== null && !COPIED_TO.includes(items.get(item).type)) {
          say(here, 'item-kind', `項目「${items.get(item).label}」には、フォームの内容をコピーできません（コピーできるのは、1 行・複数行の文字と選択肢の項目です）。このままでは下書きを作成しません`);
        }
        if (missing(here, name) || fields === null) continue;
        const priv = of(name).filter((f) => PRIVATE.includes(f.type));
        if (priv.length > 0) {
          const what = priv[0].type === 'email' ? 'メールアドレス' : '電話番号';
          say(here, 'copy-private', `欄「${priv[0].label}」は${what}の欄のため、データにコピーできません。メールアドレスと電話番号は、お問い合わせ一覧にだけ残ります`, true);
        } else if (of(name).some((f) => f.type === 'checkbox')) {
          say(here, 'map-kind', `チェックの欄「${of(name)[0].label}」は、データにコピーできません`);
        } else if (of(name).some((f) => f.type === 'checkboxes')) {
          say(here, 'map-kind', `チェックボックス（複数選択）の欄「${of(name)[0].label}」は、データにコピーできません`);
        }
      }
    });
  });
  return out;
}

// ------------------------------------------------ the screen's words and helpers

/** The ways a field may be compared, by its kind: a check box is checked or not; a group of them has no "equals". */
export function opsFor(kind) {
  if (kind === 'checkbox') return [{ value: 'filled', label: 'チェックあり' }, { value: 'empty', label: 'チェックなし' }];
  const ops = [
    { value: 'equals', label: 'と等しい' },
    { value: 'contains', label: 'を含む' },
    { value: 'filled', label: 'が空でない' },
    { value: 'empty', label: 'が空' },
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

/** Why a field cannot be copied, in the screen's words ('' when it can). */
export function notCopyable(field) {
  if (field.type === 'email') return 'メールアドレスの欄はコピーできません';
  if (field.type === 'tel') return '電話番号の欄はコピーできません';
  if (field.type === 'checkbox') return 'チェックの欄はコピーできません';
  if (field.type === 'checkboxes') return 'チェックボックス（複数選択）の欄はコピーできません';
  return '';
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
  const name = `「${f?.label ?? c.field}」`;
  if (f?.type === 'checkbox') return `${name}が${c.is === 'filled' ? 'チェックあり' : 'チェックなし'}`;
  const op = opsFor('text').find((o) => o.value === c.is)?.label ?? '';
  return takesValue(c.is) ? `${name}が「${c.value}」${op}` : `${name}${op}`;
}

/** A rule's conditions in a line, for the list. */
export function ifWords(rule, fields) {
  if (!rule.if) return '条件なし（このフォームのすべての送信）';
  const how = rule.if.all ? 'all' : 'any';
  const words = rule.if[how].map((c) => conditionWords(c, fields));
  return words.length === 1 ? words[0] : `${words.join(how === 'all' ? '、かつ ' : '、または ')}`;
}

/** A rule's actions in a line, for the list. */
export function doWords(rule, types) {
  return rule.do.map((a) => (a.action === 'notify'
    ? `メールで通知（件名「${a.subject}」）`
    : `データ「${(types ?? []).find((t) => t.id === a.type)?.label ?? a.type}」の下書きを作成`)).join('、');
}

/** Why an action did not go, as the record or the test says it (rule_runs' reason), in words. */
export function reasonWords(reason) {
  const r = String(reason ?? '');
  const [code, detail] = [r.split(':')[0], r.split(':').slice(1).join(':')];
  const words = {
    'no-type': 'データの種類がありません',
    'copy-private': `メールアドレスか電話番号の欄（${detail}）はコピーできないため、作成しませんでした`,
    invalid: `データの検査に通りませんでした${detail ? `（項目「${detail}」）` : ''}`,
    'item-kind': `項目「${detail}」には、フォームの内容をコピーできないため、作成しませんでした`,
    'limit-hour': '1 時間に作成できる数の上限に達しました',
    'limit-day': '1 日に作成できる数の上限に達しました',
    'limit-all': 'ルールが作成した未確認の下書き（未公開で、ゴミ箱に無いもの）が上限に達しました。下書きを公開するか削除すると、また作成します',
    'no-recipients': 'お問い合わせの「通知の設定」に宛先がありません',
    limit: '1 時間の通知の上限に達しました',
    'mail-failed': 'サーバーのメール送信機能が、メールを受け付けませんでした',
    'not-ready': 'このサーバーでは、現在メールを送信できません',
    stopped: '途中で停止しました',
    storage: 'データを保存できませんでした',
    error: '処理の途中でエラーが発生しました',
  };
  if (has(words, code)) return words[code];
  if (code.startsWith('smtp-')) return '外部のメールサーバー（SMTP）に送信できませんでした';
  return `送信または作成できませんでした（エラーコード: ${r}）`;
}

/**
 * What the list shows of a plugin's rule's switch (nocode-plugins.md §5.9, A9): one the plugin turned off
 * has none (an admin only takes back an admin's; it is said so); the others a switch "有効", on unless an
 * admin turned it off here.
 */
export function pluginRuleSwitch(rule) {
  if (rule?.pluginEnabled === false) return { switch: false, words: '無効（プラグインで設定）' };
  return { switch: true, on: rule?.off !== true, words: rule?.off === true ? '無効' : '有効' };
}

/** What the list says once a plugin's rule was turned on or off here. */
export function pluginRuleTurned(rule, on) {
  return `プラグイン「${rule?.plugin?.name ?? ''}」のルール「${rule?.label ?? ''}」を${on ? '有効' : '無効'}にしました。`;
}

/** Why turning a plugin's rule did not go, in words (the answer of POST /api/rules/plugin). */
export function pluginRuleRefused(res) {
  if (res?.reason === 'plugin-rules-changed') return 'プラグインのルールが変わりました（ほかの人の操作か、プラグインの更新・有効化）。再読み込みしてから操作してください。';
  if (res?.reason === 'not-found') return 'このルールは、有効なプラグインのルールにありません。再読み込みしてください。';
  return 'プラグインのルールを変更できませんでした。しばらくしてから操作してください。';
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
export const PRIVACY_NOTE = 'コピーした内容は、データを編集できるすべての人（書き手を含む）に表示され、変更履歴に残り、バックアップとサイトのエクスポートにも含まれます。下書きをゴミ箱に移しても、お問い合わせを削除しても、データベースと変更履歴・バックアップには残ります。メールアドレスと電話番号の入力形式の欄はコピーできませんが、ほかの欄（1 行の文字・複数行の文字など）に書かれたメールアドレスや電話番号、氏名はそのままコピーされます。公開してよい内容の欄だけをコピーしてください。データは下書きとして作成され、公開はされません。';

/** The drafts' limits, and how many the rules have left that no one has looked at yet. */
export function entryLimitsNote(limits, unseen) {
  if (!limits) return '';
  return `ルールが作成する下書きは 1 時間 ${limits.entriesPerHour} 件・1 日 ${limits.entriesPerDay} 件まで、未確認のもの（未公開で、ゴミ箱に無いもの）は全体で ${limits.entries} 件までです（現在 ${unseen ?? 0} 件）。下書きを公開するか削除すると、また作成します。`;
}

/** What a rule's notice does past the hour's limit, by whether the built-in notices are on. */
export function hourNote(notify) {
  if (!notify) return '';
  return notify.on
    ? `1 時間に ${notify.perHour} 通を超えた分は、上限が空いてから、ほかのお問い合わせとまとめて 1 通で通知します（内容は含めません）。`
    : `組み込みの通知がオフのため、1 時間に ${notify.perHour} 通を超えた分は送信されず、あとからまとめて送ることもありません（お問い合わせ一覧で確認してください）。`;
}

/** A time as the screen says it (the browser's time zone): 12月11日 10:05. */
export function timeWords(ms) {
  const d = new Date(ms);
  return `${d.getMonth() + 1}月${d.getDate()}日 ${d.getHours()}:${String(d.getMinutes()).padStart(2, '0')}`;
}

/** The line about the built-in notices at the top of the screen. */
export function notifyWords(notify) {
  if (!notify) return 'このサーバーの構成では、メール通知を使えません。';
  const to = notify.to?.length ?? 0;
  if (!notify.on) return `お問い合わせのメール通知（組み込み）：オフ。${to > 0 ? `ルールの「メールで通知」は、通知の設定の宛先（${to} 件）に送信します。` : 'ルールの「メールで通知」を使うには、通知の設定で宛先を入力してください。'}`;
  return `お問い合わせのメール通知（組み込み）：オン（宛先 ${to} 件、${notify.content ? '内容を含める' : '内容を含めない'}）。`;
}

/**
 * The test's answer (POST /api/rules/test) in lines: for each rule of the form, whether it met the
 * conditions and what each action would do; then the one e-mail.
 */
export function testWords(result, fields) {
  const lines = [];
  for (const r of result.rules.filter((x) => x.applies || x.enabled === false)) {
    // A plugin's rule (nocode-plugins.md §5.9) says whose it is; they come after the site's.
    const name = r.plugin ? `プラグイン「${r.plugin.name}」のルール「${r.label}」` : `ルール「${r.label}」`;
    if (!r.applies) {
      lines.push({ kind: 'off', text: `${name}：無効のため実行されません。` });
      continue;
    }
    if (!r.meets) {
      lines.push({ kind: 'no', text: `${name}：条件に合いません。` });
      continue;
    }
    lines.push({ kind: 'yes', text: `${name}：条件に合います。` });
    for (const a of r.actions) {
      if (a.action === 'entry') {
        if (a.state === 'would') lines.push({ kind: 'act', text: `データ「${a.typeLabel}」の下書きを作成します：${a.values.map((v) => `${v.label}「${v.value}」`).join('、') || '（コピーする内容なし）'}` });
        else if (a.state === 'refused') lines.push({ kind: 'warn', text: `データ「${a.typeLabel ?? a.type}」の下書きは作成しません：${reasonWords(a.reason)}` });
        else if (a.state === 'skipped') lines.push({ kind: 'warn', text: `データの下書きは作成しません：1 回の送信で実行する動作は ${MAX_RUN} 個までです` });
      } else if (a.state === 'skipped') {
        lines.push({ kind: 'note', text: a.reason === 'one-mail' ? 'メールで通知：先のルールの通知が送信されるため、このルールからは送信しません（1 回の送信でメールは 1 通まで）。' : 'メールで通知：1 回の送信で実行する動作の上限のため、送信しません。' });
      }
    }
  }
  if (lines.length === 0) lines.push({ kind: 'no', text: 'このフォームのルールはありません。' });
  const m = result.mail;
  const to = (m.to ?? []).join('、');
  if (m.by === 'rule') {
    const state = {
      would: `件名「${m.subject}」で ${to} 宛てに送信します。${m.content ? `内容（${m.fields.join('・') || 'なし'}）を含めます。` : '通知の設定で内容を含めないため、件名だけが変わります。'}`,
      'no-recipients': '通知の設定に宛先がないため、送信しません。',
      limit: '1 時間の通知の上限に達しているため、送信しません。',
      held: '1 時間の通知の上限に達しているため、上限が空いてから、ほかのお問い合わせとまとめて通知します（内容は含めません）。',
      together: '通知を待っているお問い合わせがあるため、それらとまとめて 1 通で通知します（内容は含めません）。',
    }[m.state] ?? '';
    lines.push({ kind: 'mail', text: `メール：${m.plugin ? `プラグイン「${m.plugin}」の` : ''}ルール「${m.rule}」の通知。${state}` });
  } else if (m.by === 'built-in') {
    lines.push({ kind: 'mail', text: m.state === 'off' ? 'メール：送信しません（組み込みの通知はオフで、ルールの通知も当たりません）。' : `メール：組み込みの通知を ${to} 宛てに送信します${m.state === 'held' ? '（1 時間の上限のため、あとでまとめて）' : m.state === 'together' ? '（待っているお問い合わせとまとめて）' : ''}。` });
  } else {
    lines.push({ kind: 'mail', text: 'メール：このサーバーの構成では送信しません。' });
  }
  lines.push({ kind: 'end', text: 'テストでは、メールの送信もデータの作成もしていません。' });
  return lines;
}
