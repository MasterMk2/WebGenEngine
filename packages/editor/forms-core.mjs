// What the editor knows of contact forms (docs/design/forms.md, rendering.md §7.15), apart from the
// DOM so that node can test it: the blocks offered in the menu, names that stay their own in a page
// and in a form, and the choices of a select field written one to a line.

import { isPart, LANG_WORDS, pageHref } from './posts-core.mjs';
import { words } from './words.mjs';

/** The words for a field's kinds and the like, by attribute (editor.mjs's VALUES_OF). */
export const FORM_VALUES = {
  type: {
    text: words('forms.type.text'), email: words('forms.type.email'), tel: words('forms.type.tel'), textarea: words('forms.type.textarea'), select: words('forms.type.select'), checkbox: words('forms.type.checkbox'),
    radio: words('forms.type.radio'), checkboxes: words('forms.type.checkboxes'), date: words('forms.type.date'), number: words('forms.type.number'),
  },
  required: { true: words('forms.required.true') },
  autocomplete: {
    name: words('forms.auto.name'), 'family-name': words('forms.auto.family-name'), 'given-name': words('forms.auto.given-name'), organization: words('forms.auto.organization'), email: words('forms.auto.email'), tel: words('forms.auto.tel'),
    'postal-code': words('forms.auto.postal-code'), 'address-level1': words('forms.auto.address-level1'), 'address-level2': words('forms.auto.address-level2'), 'address-line1': words('forms.auto.address-line1'), 'address-line2': words('forms.auto.address-line2'),
  },
};

/** The names of the form's blocks and their attributes (editor.mjs's NAMES and ATTRS_OF). */
export const FORM_NAMES = { Form: words('forms.block.form'), Field: words('forms.block.field'), Submit: words('forms.block.submit') };
export const FORM_ATTRS = {
  Form: { name: words('forms.attr.form-name'), 'aria-label': words('forms.attr.form-aria'), thanks: words('forms.attr.form-thanks') },
  Field: {
    type: words('forms.attr.field-type'), name: words('forms.attr.field-name'), label: words('forms.attr.field-label'), required: words('forms.attr.field-req'), autocomplete: words('forms.attr.field-auto'),
    options: words('forms.attr.field-opts'), hint: words('forms.attr.field-hint'),
    min: words('forms.attr.field-min'), max: words('forms.attr.field-max'), step: words('forms.attr.field-step'),
  },
};

/** A date's range in its own words (forms.md §2.3); null: the attribute's words (FORM_ATTRS). */
export function fieldAttrWords(type, attr) {
  if (type === 'date' && attr === 'min') return words('forms.attr.date-min');
  if (type === 'date' && attr === 'max') return words('forms.attr.date-max');
  return null;
}

/**
 * The pages a form may show after sending (its `thanks`, forms.md §5.1), from GET /api/pages: first
 * the fixed page (no `thanks`), then the site's pages by id, those published first, as the list has
 * them; the header and footer are no pages to show. A page chosen before that is not in the list
 * (deleted, its id written by hand) stays a choice, said so and marked `missing`: the server shows
 * the fixed page then. Null when there is no list.
 */
export function thanksChoices(res, langs = [], current = null) {
  if (res?.ok !== true) return null;
  const list = Array.isArray(res.sitePages) ? res.sitePages : Array.isArray(res.pages) ? res.pages : null;
  if (list === null) return null;
  const others = langs.slice(1);
  const pages = list.filter((p) => typeof p?.id === 'string' && typeof p.path === 'string' && !isPart(p.id, others) && !p.id.startsWith('part-'));
  const label = (p) => {
    const title = typeof p.title === 'string' && p.title.trim() !== '' ? p.title.trim() : pageHref(p.path);
    const lang = typeof p.lang === 'string' && typeof p.of === 'string' ? words('forms.thanks.lang', { lang: LANG_WORDS[p.lang] ?? p.lang }) : '';
    const unpub = p.published === false ? words('forms.thanks.unpub') : '';
    return `${title}${lang}${unpub}`;
  };
  const choices = [{ value: '', label: words('forms.thanks.default') }];
  for (const p of [...pages.filter((p) => p.published !== false), ...pages.filter((p) => p.published === false)]) choices.push({ value: p.id, label: label(p) });
  if (typeof current === 'string' && current !== '' && !choices.some((c) => c.value === current)) choices.push({ value: current, label: words('forms.thanks.missing', { id: current }), missing: true });
  return choices;
}

const field = (type, name, label, more = {}) => ({ type: 'Field', props: { type, name, label, ...more } });

/**
 * A save or a publish refused for a contact form, where nothing takes what a form sends (behind a
 * front, forms.md §8: 422 "form-closed"), and the words to show: the server's, else these.
 */
export const isFormClosed = (res) => res?.reason === 'form-closed';
export const FORM_CLOSED_WORDS = words('forms.closed');
export function formClosedWords(res) {
  return typeof res?.message === 'string' && res.message !== '' ? res.message : FORM_CLOSED_WORDS;
}

/** The blocks offered in the insert menu, by the menu's own names. */
export const FORM_TEMPLATES = {
  // The template the task asks for: name, e-mail, the message, and the button.
  ContactForm: { type: 'Form', props: { name: 'contact' }, children: [
    field('text', 'name', words('forms.tpl.name'), { required: 'true', autocomplete: 'name' }),
    field('email', 'email', words('forms.tpl.email'), { required: 'true', autocomplete: 'email' }),
    field('textarea', 'message', words('forms.tpl.message-inq'), { required: 'true' }),
    { type: 'Submit', props: {}, children: [{ type: 'text', value: words('forms.tpl.submit') }] },
  ] },
  FieldText: field('text', 'item', words('forms.tpl.item')),
  FieldEmail: field('email', 'email', words('forms.tpl.email'), { autocomplete: 'email' }),
  FieldTel: field('tel', 'tel', words('forms.tpl.tel'), { autocomplete: 'tel' }),
  FieldTextarea: field('textarea', 'message', words('forms.tpl.content')),
  FieldSelect: field('select', 'choice', words('forms.tpl.choice'), { options: words('forms.tpl.options') }),
  FieldCheckbox: field('checkbox', 'agree', words('forms.tpl.agree'), { required: 'true' }),
  FieldRadio: field('radio', 'choice', words('forms.tpl.choice'), { options: words('forms.tpl.options') }),
  FieldCheckboxes: field('checkboxes', 'choices', words('forms.tpl.checkboxes'), { options: words('forms.tpl.options') }),
  FieldDate: field('date', 'date', words('forms.tpl.date')),
  FieldNumber: field('number', 'number', words('forms.tpl.number')),
  Submit: { type: 'Submit', props: {}, children: [{ type: 'text', value: words('forms.tpl.submit') }] },
};
export const FORM_PRESET_NAMES = {
  ContactForm: words('forms.preset.contact'), FieldText: words('forms.preset.text'), FieldEmail: words('forms.preset.email'), FieldTel: words('forms.preset.tel'),
  FieldTextarea: words('forms.preset.textarea'), FieldSelect: words('forms.preset.select'), FieldCheckbox: words('forms.preset.checkbox'),
  FieldRadio: words('forms.preset.radio'), FieldCheckboxes: words('forms.preset.checkboxes'), FieldDate: words('forms.preset.date'), FieldNumber: words('forms.preset.number'), Submit: words('forms.preset.submit'),
};
/** The menu's group of a form's own blocks (shown in a form only: the schema's "parents"). */
export const FORM_MENU = ['FieldText', 'FieldEmail', 'FieldTel', 'FieldTextarea', 'FieldSelect', 'FieldRadio', 'FieldCheckbox', 'FieldCheckboxes', 'FieldDate', 'FieldNumber', 'Submit'];

// ------------------------------------------------------------ names (forms.md §2.1)
// A form's and a field's name (the source's "ident") is made here, so nobody types one: from what a
// field says, else numbered. The source refuses any other shape; the server refuses a page whose forms,
// or whose fields in one form, have the same name (forms.md §2).

/** The longest name the source takes (source-format.mjs MAX_IDENT). */
export const NAME_MAX = 32;
const NAME = /^[a-z][a-z0-9]*(-[a-z0-9]+)*$/;
const isName = (s) => typeof s === 'string' && s.length <= NAME_MAX && NAME.test(s);
const NUMBERED = /^field-[1-9][0-9]*$/;

/** A name from the Latin letters and digits of words ("E-mail" → e-mail, "Company name" → company-name,
 * full-width ones too), or null when they have none (a heading in Japanese: no reading of kanji here).
 * Numbers before the first word are left out ("1. Name" → name; "10/1" alone gives none).
 */
export function nameFromWords(labelWords) {
  if (typeof labelWords !== 'string') return null;
  const runs = labelWords.normalize('NFKC').toLowerCase().match(/[a-z0-9]+/g) ?? [];
  while (runs.length > 0 && !/^[a-z]/.test(runs[0])) runs.shift();
  const name = runs.join('-').slice(0, NAME_MAX).replace(/-+$/, '');
  return name === '' ? null : name;
}

// What a field's kind says it holds, when nothing else does.
const KIND_NAMES = { email: 'email', tel: 'tel', textarea: 'message' };

/**
 * What a field's name is made from: the Latin letters of its heading, else its kind of autocomplete
 * (name, email…), else its kind for an e-mail address, a phone number and many lines; null when none
 * says anything, for a numbered name (field-1, field-2…).
 */
export function fieldNameBase(props = {}) {
  return nameFromWords(props.label) ?? (isName(props.autocomplete) ? props.autocomplete : null) ?? KIND_NAMES[props.type] ?? null;
}

// The n-th name of a base: base, base-2, base-3…; with no base, field-1, field-2…. Cut to fit NAME_MAX.
function numbered(base, n) {
  if (base !== null && n === 1) return base;
  const tail = `-${n}`;
  return `${(base ?? 'field').slice(0, NAME_MAX - tail.length).replace(/-+$/, '')}${tail}`;
}

/**
 * A name of $base's not in $taken: the first free of base, base-2, base-3… (field-1, field-2… with no
 * base). `current` is kept when it is already one of those and free, so a name is not changed for nothing.
 */
export function nameAmong(base, taken, current = null) {
  if (typeof current === 'string' && !taken.has(current)) {
    const m = /^(.*)-([1-9][0-9]*)$/.exec(current);
    if (base !== null ? current === base || (m !== null && Number(m[2]) >= 2 && numbered(base, Number(m[2])) === current) : NUMBERED.test(current)) return current;
  }
  for (let n = 1; ; n++) {
    const name = numbered(base, n);
    if (!taken.has(name)) return name;
  }
}

/** The names a name must not be: those taken, as "base", "base-2", "base-3"... */
export const uniqueName = (base, taken) => nameAmong(base, taken);

/** A copy's name (a block duplicated or moved): its own, else the next of its base (email-2 → email-3). */
export function copyName(name, taken) {
  if (!taken.has(name)) return name;
  if (NUMBERED.test(name)) return nameAmong(null, taken);
  const base = name.replace(/-[1-9][0-9]*$/, '');
  return nameAmong(isName(base) ? base : name, taken);
}

function all(node, type) {
  return [...(node.type === type ? [node] : []), ...(node.children ?? []).flatMap((c) => all(c, type))];
}

// A field's own name among its form's other fields: the next free one of what it says.
function namedFields(fields) {
  const taken = new Set();
  return fields.map((c) => {
    if (c.type !== 'Field') return c;
    const name = nameAmong(fieldNameBase(c.props), taken);
    taken.add(name);
    return { ...c, props: { ...c.props, name } };
  });
}

/**
 * The block to insert, its names made its own: a new form's among the page's forms (its fields named
 * from what they say), a new field's from what it says, among the fields of the form it goes in.
 */
export function withOwnNames(node, doc, parent) {
  if (node.type === 'Form') {
    const name = nameAmong(node.props.name, new Set(all(doc, 'Form').map((f) => f.props.name)));
    return { ...node, props: { ...node.props, name }, children: namedFields(node.children ?? []) };
  }
  if (node.type === 'Field' && parent?.type === 'Form') return { ...node, props: { ...node.props, name: nameAmong(fieldNameBase(node.props), new Set(all(parent, 'Field').map((f) => f.props.name))) } };
  return node;
}

function nodeAt(doc, path) {
  let n = doc;
  for (const i of path) n = n?.children?.[i];
  return n ?? null;
}

/** The names the block at $path may not have: the page's other forms', or its form's other fields' (null for neither). */
export function namesTaken(doc, path) {
  const node = nodeAt(doc, path);
  if (node?.type === 'Form') return new Set(all(doc, 'Form').filter((f) => f !== node).map((f) => f.props.name));
  const form = nodeAt(doc, path.slice(0, -1));
  if (node?.type === 'Field' && form?.type === 'Form') return new Set(form.children.filter((c) => c.type === 'Field' && c !== node).map((c) => c.props.name));
  return null;
}

/** A name of its own for the form or field at $path when another has its name (null when none does). */
export function freeName(doc, path) {
  const taken = namesTaken(doc, path);
  const name = nodeAt(doc, path)?.props?.name;
  return taken !== null && taken.has(name) ? copyName(name, taken) : null;
}

/**
 * The names to change after a block is put at $path by a copy or a move, so that no other has them:
 * [{ path, name }], for the block and the forms in it, in the order they are to be set.
 */
export function namesToMend(doc, path) {
  const node = nodeAt(doc, path);
  if (!node) return [];
  if (node.type === 'Field') {
    const name = freeName(doc, path);
    return name === null ? [] : [{ path, name }];
  }
  const out = [];
  const taken = new Set(all(doc, 'Form').map((f) => f.props.name));
  const walk = (n, p) => {
    if (n.type === 'Form') {
      // The first of a name keeps it: the one there before the copy comes first in the page or not.
      const others = all(doc, 'Form').filter((f) => f !== n && f.props.name === n.props.name);
      if (others.length > 0) {
        const name = copyName(n.props.name, taken);
        taken.add(name);
        out.push({ path: p, name });
      }
      return;
    }
    (n.children ?? []).forEach((c, i) => walk(c, [...p, i]));
  };
  walk(node, path);
  return out;
}

/** The forms' and fields' names in a page as keys (a form's name, a field's "form\nfield"). */
export function nameKeys(doc) {
  const keys = new Set();
  for (const form of all(doc, 'Form')) {
    keys.add(form.props.name);
    for (const f of form.children ?? []) if (f.type === 'Field') keys.add(fieldKey(form.props.name, f.props.name));
  }
  return keys;
}

/** A field's key: its form's name and its own. */
export const fieldKey = (form, field) => `${form}\n${field}`;

/**
 * A field's name after what it says changed ($props: its kind, heading and autocomplete now): made anew
 * from them when this editor named it (`namedHere`) and the published page does not have it (`live`);
 * null to keep the one it has. Its form ($form) is read for the other fields' names.
 */
export function followedName(form, field, props, { namedHere, live }) {
  const key = fieldKey(form.props.name, field.props.name);
  if (!namedHere.has(key) || live.has(key)) return null;
  const taken = new Set(form.children.filter((c) => c.type === 'Field' && c !== field).map((c) => c.props.name));
  const name = nameAmong(fieldNameBase(props), taken, field.props.name);
  return name === field.props.name ? null : name;
}

/**
 * A name typed to change one ("変更"): read as the page addresses are (full-width letters, capitals and
 * spaces made right), then { name } or { problem } with what is wrong: 'empty', 'shape' or 'taken'.
 */
export function readName(typed, taken) {
  const name = String(typed ?? '').normalize('NFKC').trim().toLowerCase().replace(/[\s_]+/g, '-');
  if (name === '') return { problem: 'empty' };
  if (!isName(name)) return { problem: 'shape' };
  if (taken.has(name)) return { problem: 'taken' };
  return { name };
}

/** The words for a name typed that is not taken (readName's problems), by the block it names. */
export function nameProblemWords(problem, type) {
  const where = words(type === 'Form' ? 'forms.name.where-form' : 'forms.name.where-field');
  return {
    empty: words('forms.name.empty'),
    shape: words('forms.name.shape', { max: NAME_MAX }),
    taken: words('forms.name.taken', { where }),
  }[problem];
}

/**
 * Where a publish refused for a form points (forms.md §2: 422 form-invalid, with its form's and field's
 * names): the field's path, else the form's; null when the page has neither now.
 */
export function problemPath(doc, res) {
  if (typeof res?.form !== 'string') return null;
  const walk = (n, p) => {
    if (n.type === 'Form' && n.props.name === res.form) {
      if (typeof res.field !== 'string') return p;
      const i = (n.children ?? []).findIndex((c) => c.type === 'Field' && c.props.name === res.field);
      return i >= 0 ? [...p, i] : p;
    }
    for (const [i, c] of (n.children ?? []).entries()) {
      const found = walk(c, [...p, i]);
      if (found) return found;
    }
    return null;
  };
  return walk(doc, []);
}

/**
 * Which attributes of a field the panel shows for its kind: choices for a select, radio buttons and a
 * group of check boxes; the kind of autocomplete for words typed or chosen from a list only; a range
 * for a date (its first and last day) and a number (its least, most and step; forms.md §2.3).
 */
export function fieldAttrShown(type, attr) {
  if (attr === 'options') return type === 'select' || type === 'radio' || type === 'checkboxes';
  if (attr === 'autocomplete') return ['text', 'email', 'tel', 'textarea', 'select'].includes(type);
  if (attr === 'min' || attr === 'max') return type === 'date' || type === 'number';
  if (attr === 'step') return type === 'number';
  return true;
}

/** A select field's choices, one to a line, as the source writes them ("a|b"); null for none. */
export function choicesFromText(text) {
  const seen = new Set();
  for (const line of text.split(/\r?\n/)) {
    // "|" separates choices in the source, so one typed is kept as the wide one.
    const item = line.replace(/\|/g, '\uff5c').replace(/^[ \t\u3000]+|[ \t\u3000]+$/g, '');
    if (item !== '') seen.add(item);
  }
  return seen.size === 0 ? null : [...seen].join('|');
}

/** The other way: one choice to a line. */
export function textFromChoices(value) {
  return value ? value.split('|').join('\n') : '';
}
