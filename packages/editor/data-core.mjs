// Things of the site's data types (docs/design/data.md §3): the rules a thing's content is
// checked by, the same as packages/server/Data.php's (both run fixtures/data.json), and the small
// helpers the list and the form use. A type here is as GET /api/ping gives it: { id, label, title,
// fields: [{ name, label, type, required, max?, maxSide?, values?, to?, hint? }] }.

import { MAX_SIDE, MAX_SIDE_MAX, MAX_SIDE_MIN } from './media-core.mjs';
import { words } from './words.mjs';

export const PREFIX = 'data-';
const KEY = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
const MAX_ID = 64;
const MEDIA = /^\.\.\/media\/[0-9a-f]{16}\.(?:jpg|png|gif|webp)$/;
// Spaces and controls as single characters (no \s, which matches more in JS than in PCRE).
// eslint-disable-next-line no-control-regex
const URL = /^(?:https?:\/\/[^ "<>\\\u0000-\u001f\u007f]+|\/(?!\/)[^ "<>\\\u0000-\u001f\u007f]*)$/;
// eslint-disable-next-line no-control-regex
const CONTROL = /[\u0000-\u001f\u007f]/;
// eslint-disable-next-line no-control-regex
const CONTROL_BUT_LINES = /[\u0000-\u0008\u000b-\u001f\u007f]/;
const LONE_SURROGATE = /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/;
const MAX_URL = 2000;
const INT_MAX = 1_000_000_000;
// PHP's json_decode refuses deeper nesting (Data.php reads with a depth of 512).
const MAX_DEPTH = 512;

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const length = (s) => [...s].length;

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

// What PHP's json_decode refuses after JSON.parse took it: half of a surrogate pair in any string
// (a name or a value), which is not UTF-8, and an object's name starting with NUL, which cannot be
// a property's name.
function unreadableInPhp(v) {
  if (typeof v === 'string') return LONE_SURROGATE.test(v);
  if (v === null || typeof v !== 'object') return false;
  return Object.entries(v).some(([k, c]) => LONE_SURROGATE.test(k) || (!Array.isArray(v) && k.startsWith('\u0000')) || unreadableInPhp(c));
}

/**
 * A thing's content read: its fields, and its translations ("tr", i18n.md §6: by language, an
 * object of fields) or null when it has none; null for content not of that shape.
 */
function parse(source) {
  if (typeof source !== 'string') return null;
  let doc;
  try {
    doc = JSON.parse(source);
  } catch {
    return null;
  }
  if (!isObject(doc) || depth(doc) > MAX_DEPTH || unreadableInPhp(doc)) return null;
  if (Object.keys(doc).some((k) => k !== 'v' && k !== 'fields' && k !== 'tr')) return null;
  if (doc.v !== 1 || !isObject(doc.fields)) return null;
  if (!Object.prototype.hasOwnProperty.call(doc, 'tr')) return { fields: doc.fields, tr: null };
  if (!isObject(doc.tr) || Object.values(doc.tr).some((f) => !isObject(f))) return null;
  return { fields: doc.fields, tr: doc.tr };
}

/** The fields of a thing's content, or null when it is not {"v": 1, "fields": {…}[, "tr": {…}]}. */
export function decode(source) {
  return parse(source)?.fields ?? null;
}

/** The translations of a thing's content by language (i18n.md §6); {} when it has none. */
export function decodeTr(source) {
  return parse(source)?.tr ?? {};
}

const wholeNumber = (v) => (typeof v === 'number' && Number.isInteger(v) ? v : null);

function validValue(field, value) {
  if (value === '') return true;
  if (field.type === 'int') {
    const n = wholeNumber(value);
    return n !== null && Math.abs(n) <= INT_MAX;
  }
  if (typeof value !== 'string') return false;
  switch (field.type) {
    case 'text': return !CONTROL.test(value) && length(value) <= field.max;
    case 'longtext': return !CONTROL_BUT_LINES.test(value) && length(value) <= field.max;
    case 'choice': return field.values.includes(value);
    case 'image': return MEDIA.test(value);
    case 'url': return length(value) <= MAX_URL && URL.test(value);
    // The name of a thing the type it points to could have (data.md §9.1); whether it is there is not asked.
    case 'ref': return isKeyOf(field.to, value);
    default: return false;
  }
}

const has = (o, k) => Object.prototype.hasOwnProperty.call(o, k);

/**
 * Null when the content may be saved, else the problem as { code, field? } (data.md §3). `langs`
 * are the languages a translation may be in (the site's but its main one, i18n.md §6); without
 * them a thing has no "tr", as before languages.
 */
export function checkEntry(type, source, langs = []) {
  const doc = parse(source);
  if (doc === null || (doc.tr !== null && langs.length === 0)) return { code: 'E_DATA_JSON' };
  const values = doc.fields;
  const byName = new Map(type.fields.map((f) => [f.name, f]));
  const unknown = Object.keys(values).filter((k) => !byName.has(k)).sort(byCodePoint);
  if (unknown.length > 0) return { code: 'E_DATA_FIELD', field: unknown[0] };
  for (const field of type.fields) {
    if (has(values, field.name) && !validValue(field, values[field.name])) return { code: 'E_DATA_VALUE', field: field.name };
  }
  // The translations, named tr.<lang>.<field>: a language the site has but its main one, then
  // fields that are translated, then their values; each in code point order (as Data.php).
  const tr = doc.tr ?? {};
  const codes = Object.keys(tr).sort(byCodePoint);
  const bad = codes.find((lang) => !langs.includes(lang));
  if (bad !== undefined) return { code: 'E_DATA_VALUE', field: `tr.${bad}` };
  for (const lang of codes) {
    const name = Object.keys(tr[lang]).sort(byCodePoint).find((n) => byName.get(n)?.translate !== true);
    if (name !== undefined) return { code: 'E_DATA_VALUE', field: `tr.${lang}.${name}` };
    for (const field of type.fields) {
      if (has(tr[lang], field.name) && !validValue(field, tr[lang][field.name])) return { code: 'E_DATA_VALUE', field: `tr.${lang}.${field.name}` };
    }
  }
  return null;
}

/**
 * The names of the values a thing's content has that its type does not declare (a type changed since
 * it was saved, site-settings.md §6.2.2): of its fields and its translations, each once, in code point
 * order; [] for content that cannot be read. Saving the thing leaves them out of its draft (encode).
 * The same as Data.php's unknownFields (fixtures/data.json).
 */
export function unknownFields(type, source) {
  const doc = parse(source);
  if (doc === null) return [];
  const byName = new Set(type.fields.map((f) => f.name));
  const names = new Set(Object.keys(doc.fields));
  for (const of of Object.values(doc.tr ?? {})) for (const name of Object.keys(of)) names.add(name);
  return [...names].filter((n) => !byName.has(n)).sort(byCodePoint);
}

const isEmpty = (v) => v === '' || v === null || v === undefined;

/** The first required field that is empty (the title's always is), in the declared order. */
export function firstMissing(type, source) {
  const values = decode(source) ?? {};
  return type.fields.find((f) => (f.required || f.name === type.title) && isEmpty(values[f.name]))?.name ?? null;
}

/**
 * The longer side an image field's picture is made at most before it is sent (data.md §9.14): its
 * `maxSide` where Data.php takes one (an image field's, an integer from 160 to 4000), else 1600.
 */
export function maxSideOf(field) {
  const side = field?.maxSide;
  return field?.type === 'image' && Number.isInteger(side) && side >= MAX_SIDE_MIN && side <= MAX_SIDE_MAX ? side : MAX_SIDE;
}

/** The thing's title (its title field), or "" when that is empty. */
export function titleOf(type, source) {
  const title = (decode(source) ?? {})[type.title];
  return typeof title === 'string' ? title : '';
}

/**
 * A thing's content for saving: only the fields that are not empty, in the declared order; and its
 * translations (`tr`, by language, i18n.md §6), only those of translated fields that are not empty.
 * Without any, "tr" is left out, so the content is as before languages.
 */
export function encode(type, values, tr = {}) {
  // A value only where it is given: never one an object has from its kind (a field named "constructor"
  // would otherwise be read from Object; the review of #286).
  const given = (o, name) => (o !== null && typeof o === 'object' && Object.hasOwn(o, name) ? o[name] : undefined);
  const fields = {};
  for (const f of type.fields) {
    const v = given(values, f.name);
    if (!isEmpty(v)) fields[f.name] = v;
  }
  const translations = {};
  for (const [lang, of] of Object.entries(tr)) {
    const t = {};
    for (const f of type.fields) if (f.translate === true && !isEmpty(given(of, f.name))) t[f.name] = of[f.name];
    if (Object.keys(t).length > 0) translations[lang] = t;
  }
  const doc = Object.keys(translations).length > 0 ? { v: 1, fields, tr: translations } : { v: 1, fields };
  return `${JSON.stringify(doc, null, 2)}\n`;
}

/**
 * A field's value as the form of one thing reads it from its box (entries.mjs): a line and an address
 * trimmed, a longer text without its trailing white space, a whole number as a number (what is not one
 * kept as written, for the check to name), a picture, a choice and a reference as they are. `text` is
 * what the box holds.
 */
export function readValue(field, text) {
  if (field.type === 'image' || field.type === 'choice' || field.type === 'ref') return text;
  if (field.type === 'int') {
    const t = text.trim();
    return t === '' ? '' : /^-?(0|[1-9][0-9]{0,9})$/.test(t) ? Number(t) : t;
  }
  return field.type === 'text' || field.type === 'url' ? text.trim() : text.replace(/\s+$/, '');
}

/**
 * A thing's content as the form reads it back once filled with it (fill(), then values() and
 * trValues()), written as encode() writes it: to compare what is written in the form with what is saved
 * by what the form shows, not by how the saved one is written (operations.md §2; the review of #259). A
 * thing made through the API may be written otherwise: its keys in another order, on one line, a value
 * with white space around it, a translation of a language the site does not have. `langs` are the
 * site's languages after its main one. Null when it cannot be read as a thing's content.
 */
export function asFormReads(type, source, langs) {
  const values = decode(source);
  if (values === null) return null;
  const tr = decodeTr(source);
  // What a box is filled with (entries.mjs fieldRow, trRow): a picture's, a choice's and a reference's
  // value and a translation only as a string; another value as its text (a number as its digits).
  const boxed = (field, v) => (field.type === 'image' || field.type === 'choice' || field.type === 'ref' ? (typeof v === 'string' ? v : '') : v === undefined || v === null ? '' : String(v));
  const fields = Object.fromEntries(type.fields.map((f) => [f.name, readValue(f, boxed(f, values[f.name]))]));
  const translated = type.fields.filter((f) => f.translate === true);
  const trs = Object.fromEntries(langs.map((lang) => [lang, Object.fromEntries(translated.map((f) => [f.name, readValue(f, typeof tr[lang]?.[f.name] === 'string' ? tr[lang][f.name] : '')]))]));
  return encode(type, fields, trs);
}

// Whether key may name a thing of type: data-<type>-<key> in MAX_ID, the key in KEY's form. The
// length first, as Data.php does (there in bytes: a key that is not ASCII fails the form in both).
const isKeyOf = (type, key) => key.length <= MAX_ID - PREFIX.length - type.length - 1 && KEY.test(key);

/** The id of a thing: data-<type>-<key>, or null when the key is not one (data.md §3). */
export function entryId(type, key) {
  return isKeyOf(type, key) ? `${PREFIX}${type}-${key}` : null;
}

/** A name typed for a new thing, made as the server keeps it, or null: " Event Chorus " → "event-chorus".
 *  Full-width letters and digits are read as half-width ("ＳＴＡＧＥ１" → "stage1"), as a page's address is. */
export function cleanKey(value) {
  const key = typedKey(value).replace(/-+/g, '-').replace(/^-|-$/g, '');
  return KEY.test(key) ? key : null;
}

const typedKey = (value) => String(value ?? '').normalize('NFKC').trim().toLowerCase().replace(/[\s_]+/g, '-');

/** The longest name a thing of type may have (data-<type>-<name> in 64 characters). */
export const keyMax = (type) => MAX_ID - PREFIX.length - type.length - 1;

/**
 * An example of a name for a new thing of `type` (its id) that is not one of the ids `taken`:
 * "<type>-1", "<type>-2", …. Made from the type, so that no site's own words are in the editor.
 */
export function keyExample(type, taken = new Set()) {
  for (let n = 1; ; n++) {
    const key = `${type}-${n}`;
    if (!taken.has(`${PREFIX}${type}-${key}`)) return key;
  }
}

/**
 * The name typed for a new thing of `type` (its id), read as it is typed (data.md §5, as a page's
 * address is in site.md §6.1): { key, problem }. Nothing typed is { key: null, problem: null }, and
 * a name is made then (randomKey). `taken` are the ids in use, deleted ones too.
 */
export function readKey(type, value, taken = new Set()) {
  const typed = typedKey(value);
  if (typed === '') return { key: null, problem: null };
  const example = keyExample(type, taken);
  if (/[^\x00-\x7f]/.test(typed)) return { key: null, problem: words('data.key.non-ascii', { example }) };
  const key = cleanKey(value);
  if (key === null) return { key: null, problem: words('data.key.invalid', { example }) };
  if (key.length > keyMax(type)) return { key: null, problem: words('data.key.too-long', { max: keyMax(type), length: key.length }) };
  if (taken.has(`${PREFIX}${type}-${key}`)) return { key, problem: words('data.key.taken', { key }) };
  return { key, problem: null };
}

// ------------------------------------------------ a list's type and grouping, chosen (data.md §4)

// Choices of the same name are told apart by their value.
function apart(choices) {
  const labels = choices.map((c) => c.label);
  const twice = new Set(labels.filter((l, i) => labels.indexOf(l) !== i));
  return choices.map((c) => (twice.has(c.label) ? { ...c, label: words('data.choice.apart', { label: c.label, value: c.value }) } : c));
}

/**
 * The choices for the type of a list (Collection's "type"): the declared types by their names
 * ({ value, label }), in the order declared. A value that is no declared type stays, last and
 * marked `missing`, so that opening a page written before never changes it.
 */
export function typeChoices(types, value) {
  const choices = apart((Array.isArray(types) ? types : []).map((t) => ({ value: t.id, label: t.label })));
  if (typeof value === 'string' && value !== '' && !choices.some((c) => c.value === value)) {
    choices.push({ value, label: words('data.choice.missing-type', { value }), missing: true });
  }
  return choices;
}

const choiceFields = (type) => (Array.isArray(type?.fields) ? type.fields.filter((f) => f.type === 'choice') : []);

/**
 * The choices for the field a list is grouped by (Collection's "group"): not grouped ('') first,
 * then the type's choice fields by their names. A value that is none of them (a field of another
 * type, or no choice field) stays, last and marked `missing`; the server leaves such a list empty.
 * `type` is the declared type, or null when the list's type is not declared.
 */
export function groupChoices(type, value) {
  const fields = choiceFields(type);
  const none = words(type && fields.length === 0 ? 'data.choice.ungrouped-unusable' : 'data.choice.ungrouped');
  const choices = [{ value: '', label: none }, ...apart(fields.map((f) => ({ value: f.name, label: f.label })))];
  if (typeof value === 'string' && value !== '' && !fields.some((f) => f.name === value)) {
    choices.push({ value, label: words('data.choice.missing-field', { value }), missing: true });
  }
  return choices;
}

/** The field a new list of `type` is grouped by: its first choice field, or null (data.md §5). */
export const defaultGroup = (type) => choiceFields(type)[0]?.name ?? null;

/**
 * The field a list is grouped by after its type is changed to `type`: none stays none, a choice
 * field of the same name in the new type is kept, else the new type's first choice field (as a new
 * list has) or none.
 */
export function groupAfter(type, group) {
  if (typeof group !== 'string' || group === '') return null;
  return choiceFields(type).some((f) => f.name === group) ? group : defaultGroup(type);
}

/** A new thing's name when none is typed: four random hex digits, as a new post's id has. */
export function randomKey(random = crypto.getRandomValues(new Uint8Array(2))) {
  return [...random].map((b) => b.toString(16).padStart(2, '0')).join('');
}

/**
 * A three-way merge of a thing's fields (after a save was refused as a conflict): `base` is what
 * this form last saved, `mine` what it holds now, `theirs` what the other person saved. A field
 * only one side changed takes that side's value; one both changed differently takes theirs and is
 * named in `clashes` (by its label).
 */
export function mergeFields(type, base, mine, theirs) {
  const merged = {};
  const clashes = [];
  const of = (values, name) => values[name] ?? '';
  for (const f of type.fields) {
    const b = of(base, f.name);
    const m = of(mine, f.name);
    const t = of(theirs, f.name);
    if (m === b) merged[f.name] = t;
    else if (t === b || t === m) merged[f.name] = m;
    else {
      merged[f.name] = t;
      clashes.push(f.label);
    }
  }
  return { merged, clashes };
}
