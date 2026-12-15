// An edition's data types as a form (docs/design/editions.md §8.5; data.md §2, §9; i18n.md §6, §13):
// what the page reads and sends, and what each change of the form does to the declaration, apart
// from the page so the tests run it without a browser.
//
// Whether a declaration is right is the server's to say (Data::fromDeclaration): the page asks it with
// dryRun as the form changes and shows its refusal, by its key, on the part of the form it names
// (placeOf). Only two rules are written here, both held to Data.php by the shared cases in
// packages/server/fixtures/declarations.json (test.php and types-core.test.mjs run them): where each
// kind of field may be put, with how many (PLACES, LIMITS), so that the form offers only what fits
// and takes a field out of a place it no longer fits; and the form of an id (TYPE_ID, FIELD_NAME), so
// that the ids made from the names are ones the server takes.
//
// The form: { decl, marks, base, plugins }. decl is the declaration as it will be sent (nothing of
// the form's own is put in it: the server refuses a key it does not know). marks are by place, one a
// type: { isNew, auto, fields: [{ isNew, auto }] }: an id read from the server is fixed (its things are
// kept under it); one made here follows its names ("auto") until a person types it. base is the
// declaration read, plugins the ids of the plugins' types: neither is used again by an id made here.

import { MAX_SIDE_MAX, MAX_SIDE_MIN } from './media-core.mjs';
import { addressOf, cleanPath, isPart, LANG_WORDS } from './posts-core.mjs';
import { words } from './words.mjs';

/** The kinds of field, in the order offered, with their words. */
export const KINDS = ['text', 'longtext', 'choice', 'image', 'url', 'int', 'ref'];
export const KIND_WORDS = {
  text: words('types.kind.text'),
  longtext: words('types.kind.longtext'),
  choice: words('types.kind.choice'),
  image: words('types.kind.image'),
  url: words('types.kind.url'),
  int: words('types.kind.int'),
  ref: words('types.kind.ref'),
};

/**
 * Where a field may be put, with the kinds each place takes and how many it holds (Data.php: title,
 * sort, CARD, TABLE, LINKED, logo). Held to Data.php by declarations.json.
 */
export const PLACES = {
  title: { kinds: ['text'], max: 1 },
  sort: { kinds: ['choice', 'int', 'text'], max: 5 },
  'card.image': { kinds: ['image'], max: 1 },
  'card.badge': { kinds: ['choice', 'text'], max: 1 },
  'card.sub': { kinds: ['text', 'choice'], max: 1 },
  'card.meta': { kinds: ['text', 'longtext', 'choice', 'int', 'url', 'ref'], max: 10 },
  'card.text': { kinds: ['longtext', 'text'], max: 1 },
  'card.button': { kinds: ['url'], max: 1 },
  table: { kinds: ['text', 'longtext', 'choice', 'int', 'url', 'ref'], max: 8 },
  'links.shown': { kinds: ['text', 'choice'], max: 1 },
  'links.via': { kinds: ['ref'], max: 1 },
  'logo.image': { kinds: ['image'], max: 1 },
  'logo.url': { kinds: ['url'], max: 1 },
};
/**
 * How many and how long (Data.php's MAX_*, the limits of max, the kinds that may be translated). Held
 * by declarations.json. A picture's side is the editor's own (media-core.mjs, held by data.json's maxSides).
 */
export const LIMITS = {
  types: 20,
  fields: 30,
  values: 50,
  label: 40,
  hint: 200,
  note: 200,
  max: { text: 500, longtext: 5000 },
  maxDefault: { text: 200, longtext: 2000 },
  maxSide: { min: MAX_SIDE_MIN, max: MAX_SIDE_MAX },
  translate: ['text', 'longtext'],
};
/** The form of an id (Data.php's TYPE_ID and FIELD_NAME). Held by declarations.json. */
export const TYPE_ID = /^[a-z][a-z0-9]{0,15}$/;
export const FIELD_NAME = /^[a-z][a-z0-9_]{0,31}$/;

/** The card's places in the order the form shows them, with their words (data.md §4.1, §9.13). */
export const CARD_PLACES = [
  ['image', words('types.card.image')],
  ['badge', words('types.card.badge')],
  ['sub', words('types.card.sub')],
  ['meta', words('types.card.meta')],
  ['text', words('types.card.text')],
  ['button', words('types.card.button')],
];

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const plain = (v) => JSON.parse(JSON.stringify(v));
const fits = (t, name, place) => typeof name === 'string' && PLACES[place].kinds.includes(t.fields.find((f) => f.name === name)?.type);

/** The fields of a type that may be put in a place. */
export const fieldsFor = (t, place) => (Array.isArray(t?.fields) ? t.fields.filter((f) => PLACES[place].kinds.includes(f.type)) : []);

// ------------------------------------------------------------ reading and sending

/** GET …/types read: the declaration (null: none), its hash, the plugins' types, why it could not be read. */
export function readTypes(data) {
  if (data?.ok !== true) return null;
  const types = isObject(data.types) ? data.types : null;
  return {
    types,
    hash: typeof data.hash === 'string' && /^[0-9a-f]{64}$/.test(data.hash) ? data.hash : null,
    plugins: Array.isArray(data.pluginTypes) ? data.pluginTypes.filter((p) => p && typeof p.id === 'string').map((p) => ({ id: p.id, label: typeof p.label === 'string' ? p.label : p.id, plugin: typeof p.plugin === 'string' ? p.plugin : '' })) : [],
    problem: typeof data.problem === 'string' && data.problem !== '' ? data.problem : null,
  };
}

/** The form for a declaration read (null, or one not of the form: an empty one, its types replaced on saving). */
export function formOf(types, plugins = []) {
  const decl = isObject(types) && Array.isArray(types.types) ? plain(types) : { version: 1, types: [] };
  decl.types = decl.types.filter(isObject).map((t) => ({ ...t, fields: Array.isArray(t.fields) ? t.fields.filter(isObject) : [] }));
  return {
    decl,
    marks: decl.types.map((t) => ({ isNew: false, auto: false, fields: t.fields.map(() => ({ isNew: false, auto: false })) })),
    base: plain(decl),
    plugins: plugins.map((p) => (typeof p === 'string' ? p : p.id)),
    // The plugins' types that are on, as readTypes gives them: what a ref may point to besides (§9.15).
    pluginTypes: plugins.filter(isObject).map((p) => ({ id: p.id, label: p.label ?? p.id, plugin: p.plugin ?? '' })),
  };
}

/** What is sent: the declaration, or null when it has no type (the file is taken away; it must have 1〜20). */
export const declToSend = (form) => (form.decl.types.length === 0 ? null : plain(form.decl));

/** The body of POST …/types: the declaration, the hash read, and whether only to look (dryRun). */
export const typesBody = (form, hash, dryRun = false) => ({ types: declToSend(form), expectedHash: hash, ...(dryRun ? { dryRun: true } : {}) });

/** Whether the form says something other than what was read. */
export const changed = (form) => JSON.stringify(declToSend(form)) !== JSON.stringify(form.base.types.length === 0 ? null : form.base);

/** The things a change would take off the pages or leave not fitting (dryRun's affected), as the server writes them. */
export function readAffected(v) {
  return Array.isArray(v) ? v.filter((a) => a && typeof a.type === 'string' && Number.isInteger(a.items) && a.items > 0).map((a) => ({
    type: a.type,
    label: typeof a.label === 'string' && a.label !== '' ? a.label : a.type,
    reason: a.reason === 'removed' || a.reason === 'incomplete' ? a.reason : 'invalid',
    items: a.items,
    ids: Array.isArray(a.ids) ? a.ids.filter((x) => typeof x === 'string') : [],
    // How many are set to be published at a time and fail then: of a type gone, or lacking a value
    // publishing needs in what is set to be published (the review of #312).
    ...(Number.isInteger(a.scheduled) && a.scheduled > 0 ? { scheduled: Math.min(a.scheduled, a.items) } : {}),
  })) : [];
}

/**
 * What a change would do to the things, apart from what is so already: dryRun counts every thing that
 * does not fit the declaration sent, also one that did not fit the one read. $already is dryRun's answer
 * for the declaration read. { fresh, old }: by type and reason, the things the change would take off or
 * leave not fitting, and those that do not fit already (unchanged by it).
 */
export function splitAffected(affected, already = []) {
  const before = new Map(already.map((a) => [`${a.type}|${a.reason}`, new Set(a.ids)]));
  const fresh = [];
  const old = [];
  for (const a of affected) {
    const was = before.get(`${a.type}|${a.reason}`) ?? new Set();
    const now = a.ids.filter((id) => !was.has(id));
    const kept = a.ids.filter((id) => was.has(id));
    // Without the ids (an answer that does not list them), every one counts as the change's.
    if (a.ids.length === 0) fresh.push(a);
    if (now.length > 0) fresh.push({ ...a, items: now.length, ids: now });
    if (kept.length > 0) old.push({ ...a, items: kept.length, ids: kept });
  }
  return { fresh, old };
}

/** What a change does to the things, in words (editions.md §4: removed, invalid; site-settings.md §6.2.2: incomplete). */
export function affectedWords(a) {
  const sep = words('common.sentence.separator');
  if (a.reason === 'removed') {
    const base = words('types.aff.removed', { label: a.label, count: a.items });
    if (!(Number.isInteger(a.scheduled) && a.scheduled > 0)) return base;
    const sched = words('types.aff.rem-sched', { count: a.scheduled });
    return `${base}${sep}${sched}`;
  }
  const base = words(a.reason === 'incomplete' ? 'types.aff.incomplete' : 'types.aff.invalid', { label: a.label, count: a.items });
  if (!(Number.isInteger(a.scheduled) && a.scheduled > 0)) return base;
  const sched = words('types.aff.fail-sched', { count: a.scheduled });
  return `${base}${sep}${sched}`;
}

/**
 * The rest of the look of putting a version back (site-settings.md §6.2.3): the lists of the published
 * pages it would write as empty frames, or without their display ("collections"), and the forms' rules it
 * would leave naming what it does not have ("rules"), as the server writes them. Only what is new.
 */
export function readRestoreLook(res) {
  const list = (v) => (Array.isArray(v) ? v.filter(isObject) : []);
  const str = (v) => (typeof v === 'string' ? v : '');
  const collections = list(res?.collections).filter((c) => typeof c.id === 'string' && typeof c.type === 'string' && typeof c.reason === 'string')
    .map((c) => ({ id: c.id, title: str(c.title), type: c.type, reason: c.reason, ...(typeof c.display === 'string' ? { display: c.display } : {}) }));
  return {
    collections,
    // The server says the first of the lists and how many there are (the review of #312).
    collectionsTotal: Number.isInteger(res?.collectionsTotal) && res.collectionsTotal > collections.length ? res.collectionsTotal : collections.length,
    rules: list(res?.rules).map((r) => ({ id: str(r.id), label: str(r.label), problems: list(r.problems).map((p) => ({ code: str(p.code), message: str(p.message) })) }))
      .filter((r) => r.problems.length > 0),
    unchecked: readUnchecked(res?.unchecked),
  };
}

// What a look could not look at whole (the review of #312), in the order said.
const UNCHECKED = { collections: 'types.unchk.collections', rules: 'types.unchk.rules', schedules: 'types.unchk.schedules' };

/** A look's "unchecked", those known only. */
export function readUnchecked(v) {
  return Array.isArray(v) ? Object.keys(UNCHECKED).filter((k) => v.includes(k)) : [];
}

/** What a look could not look at whole, in words; "" for none. */
export function uncheckedWords(v) {
  const names = readUnchecked(v).map((k) => words(UNCHECKED[k]));
  return names.length === 0 ? '' : words('types.unchk.line', { names: names.join(words('types.unchk.sep')) });
}

/** The labels of the types of declarations ({ types: [...] } or null), by id; an id not found is itself. */
export function labelsOf(...decls) {
  const labels = new Map();
  for (const d of decls) for (const t of Array.isArray(d?.types) ? d.types.filter(isObject) : []) {
    if (typeof t.id === 'string' && typeof t.label === 'string' && t.label !== '' && !labels.has(t.id)) labels.set(t.id, t.label);
  }
  return (id) => labels.get(id) ?? id;
}

// Why a list would be an empty frame (Data::emptyListWhy), in the words of the page editor's attributes.
const LIST_WHY = {
  type: 'types.list-why.type',
  group: 'types.list-why.group',
  table: 'types.list-why.table',
  logos: 'types.list-why.logos',
};

const SHOWN = 5;

/** The look's collections in words: { lead, items } (5 at most, then "ほか N 件"), or null for none. */
export function listsLostWords(collections, labelOf = (id) => id, total = collections?.length ?? 0) {
  if (!Array.isArray(collections) || collections.length === 0) return null;
  const items = collections.slice(0, SHOWN).map((c) => {
    const page = c.title.trim() !== '' ? c.title.trim() : c.id;
    const why = c.reason === 'display'
      ? words('types.list-why.display', { name: c.display ? words('types.list-why.display-name', { name: c.display }) : '' })
      : words(Object.hasOwn(LIST_WHY, c.reason) ? LIST_WHY[c.reason] : 'types.list-why.fallback');
    return words('types.lost.list-item', { page, type: labelOf(c.type), why });
  });
  const all = Math.max(total, collections.length);
  if (all > SHOWN) items.push(words('types.lost.more', { count: all - SHOWN }));
  return { lead: words('types.lost.list-lead', { count: all }), items };
}

/** The look's rules in words: { lead, items } (5 at most, then "ほか N 件"; 3 problems a rule), or null for none. */
export function rulesLostWords(rules) {
  if (!Array.isArray(rules) || rules.length === 0) return null;
  const probSep = words('types.lost.prob-sep');
  const endDot = words('types.lost.prob-sep').trim();
  const items = rules.slice(0, SHOWN).map((r) => {
    const name = r.label.trim() !== '' ? r.label.trim() : r.id;
    const said = r.problems.map((p) => p.message.trim().replace(/[。.]$/, '')).filter((m) => m !== '');
    const more = said.length > 3 ? words('types.lost.rule-more', { count: said.length - 3 }) : '';
    const detail = said.length > 0 ? `${said.slice(0, 3).join(probSep)}${endDot}${more}` : words('types.lost.rule-default');
    return words('types.lost.rule-item', { name, detail });
  });
  if (rules.length > SHOWN) items.push(words('types.lost.more', { count: rules.length - SHOWN }));
  return { lead: words('types.lost.rule-lead', { count: rules.length }), items };
}

/** The pages a type's things may be listed on, from GET /api/pages ({ path, label }), the translations and the header and footer left out; null when there is no list. */
export function pageChoices(res, langs = []) {
  if (res?.ok !== true) return null;
  const list = Array.isArray(res.sitePages) ? res.sitePages : Array.isArray(res.pages) ? res.pages : null;
  if (list === null) return null;
  const out = [];
  for (const p of list) {
    if (typeof p?.id !== 'string' || isPart(p.id, langs.slice(1)) || typeof p.of === 'string' || typeof p.path !== 'string' || cleanPath(p.path) !== p.path || out.some((c) => c.path === p.path)) continue;
    const title = typeof p.title === 'string' && p.title.trim() !== '' ? p.title.trim() : `/${addressOf(p.path)}`;
    out.push({ path: p.path, label: words('types.page.choice', { title, path: `/${addressOf(p.path)}` }) });
  }
  return out;
}

/** A page's address as written in a type (its path), or one typed (/exhibitors, exhibitors.html), as a path; null when it cannot be one. */
export const pagePathOf = (typed) => (String(typed ?? '').trim() === '' ? null : cleanPath(String(typed).normalize('NFKC')));

/** A page's path as a person reads it: exhibitors.html → /exhibitors.html, en/index.html → /en/. */
export const pageAddress = (path) => `/${addressOf(path)}`;

/** The site's languages but its main one, from GET …/api/ping (langs, the main one first), with their words. */
export function otherLangs(ping) {
  const langs = Array.isArray(ping?.langs) ? ping.langs.filter((l) => typeof l === 'string') : [];
  return langs.slice(1).filter((l) => Object.hasOwn(LANG_WORDS, l)).map((l) => ({ lang: l, words: LANG_WORDS[l] }));
}

// ------------------------------------------------------------ ids from names

/**
 * An id made from a name a person typed (its Latin letters and digits, as TYPE_ID or FIELD_NAME takes
 * them), or null when it has none: "Exhibitors" → exhibitors, "Official Website" → official_website
 * (a type's id has no "_": officialwebsite). A name in Japanese gives none (no reading of kanji here).
 */
export function idFromName(name, kind) {
  if (typeof name !== 'string') return null;
  const s = name.normalize('NFKC').toLowerCase();
  const id = kind === 'type'
    ? s.replace(/[^a-z0-9]+/g, '').replace(/^[^a-z]+/, '').slice(0, 16)
    : s.replace(/[^a-z0-9]+/g, '_').replace(/^[^a-z]+/, '').slice(0, 32).replace(/_+$/, '');
  return (kind === 'type' ? TYPE_ID : FIELD_NAME).test(id) ? id : null;
}

/** $base, or with a number after it (name2, name3, …) when it is taken, within $max characters. */
export function uniqueId(base, taken, max) {
  if (!taken.includes(base)) return base;
  for (let n = 2; ; n++) {
    const id = `${base.slice(0, max - String(n).length).replace(/_+$/, '')}${n}`;
    if (!taken.includes(id)) return id;
  }
}

/** The ids a type made here may not have: the others', those read, the plugins' types', and those a ref names in a plugin (on or not: data.md §9.15). */
const typeIdsTaken = (form, i) => [...form.decl.types.filter((_, k) => k !== i).map((t) => t.id), ...form.base.types.map((t) => t.id), ...form.plugins,
  ...form.decl.types.flatMap((t) => t.fields.filter((f) => f.type === 'ref' && typeof f.plugin === 'string').map((f) => f.to))];

/** The names a field made here may not have: the type's others', and those its type had when read. */
function fieldNamesTaken(form, i, j) {
  const t = form.decl.types[i];
  const read = form.marks[i].isNew ? [] : (form.base.types.find((b) => b.id === t.id)?.fields ?? []).map((f) => f.name);
  return [...t.fields.filter((_, k) => k !== j).map((f) => f.name), ...read];
}

const wordsOf = (t) => Object.values(isObject(t.i18n) ? t.i18n : {}).filter(isObject);

/**
 * The form with the ids that follow their names brought up to date: from a name in another language
 * first (written to be read in Latin letters), else the name, else the id it has. Never another's.
 */
export function withAutoIds(form) {
  let next = form;
  for (let i = 0; i < next.decl.types.length; i++) {
    const t = next.decl.types[i];
    if (!next.marks[i]?.auto) continue;
    const names = [...wordsOf(t).map((w) => w.label), t.label];
    const base = names.map((n) => idFromName(n, 'type')).find((x) => x !== null) ?? (TYPE_ID.test(t.id) ? t.id.replace(/\d+$/, '') || 'type' : 'type');
    const id = uniqueId(base, typeIdsTaken(next, i), 16);
    if (id !== t.id) next = renameType(next, i, id);
  }
  for (let i = 0; i < next.decl.types.length; i++) {
    for (let j = 0; j < next.decl.types[i].fields.length; j++) {
      const t = next.decl.types[i];
      const f = t.fields[j];
      if (!next.marks[i].fields[j]?.auto) continue;
      const names = [...wordsOf(t).map((w) => (isObject(w.fields) && isObject(w.fields[f.name]) ? w.fields[f.name].label : undefined)), f.label];
      const base = names.map((n) => idFromName(n, 'field')).find((x) => x !== null) ?? (FIELD_NAME.test(f.name) ? f.name.replace(/\d+$/, '') || 'field' : 'field');
      const name = uniqueId(base, fieldNamesTaken(next, i, j), 32);
      if (name !== f.name) next = renameField(next, i, j, name);
    }
  }
  return next;
}

// ------------------------------------------------------------ what points to a field, mended

/**
 * The type with what names its fields mended: a field that is gone, or of a kind that no longer fits a
 * place, is taken out of that place (the title, the order, the card, the table, the links, the logo),
 * and the words in other languages of what is gone (a field, a choice's value, a choice's notes when it
 * is no longer one) and a choice's notes of values it no longer has are taken out. A place left empty
 * goes. Every language is mended, the site's or not.
 */
export function mendType(type) {
  const t = plain(type);
  const has = (name) => t.fields.some((f) => f.name === name);
  if (Object.hasOwn(t, 'title') && !fits(t, t.title, 'title')) delete t.title;
  if (Array.isArray(t.sort)) {
    t.sort = t.sort.filter((n) => fits(t, n, 'sort'));
    if (t.sort.length === 0) delete t.sort;
  }
  if (isObject(t.card)) {
    for (const [place] of CARD_PLACES) {
      if (!Object.hasOwn(t.card, place)) continue;
      if (place === 'meta') {
        t.card.meta = Array.isArray(t.card.meta) ? t.card.meta.filter((n) => fits(t, n, 'card.meta')) : [];
        if (t.card.meta.length === 0) delete t.card.meta;
      } else if (!fits(t, t.card[place], `card.${place}`)) delete t.card[place];
    }
    if (Object.keys(t.card).length === 0) delete t.card;
  }
  if (Array.isArray(t.table)) {
    t.table = t.table.filter((n, k) => fits(t, n, 'table') && t.table.indexOf(n) === k);
    if (t.table.length === 0) delete t.table;
  }
  if (isObject(t.links)) {
    for (const [shown, via] of Object.entries(t.links)) if (!fits(t, shown, 'links.shown') || !fits(t, via, 'links.via')) delete t.links[shown];
    if (Object.keys(t.links).length === 0) delete t.links;
  }
  if (isObject(t.logo)) {
    if (!fits(t, t.logo.image, 'logo.image')) delete t.logo;
    else if (Object.hasOwn(t.logo, 'url') && !fits(t, t.logo.url, 'logo.url')) delete t.logo.url;
  }
  for (const f of t.fields) {
    if (isObject(f.notes)) {
      for (const v of Object.keys(f.notes)) if (!(f.values ?? []).includes(v)) delete f.notes[v];
      if (Object.keys(f.notes).length === 0) delete f.notes;
    }
  }
  if (isObject(t.i18n)) {
    for (const langEntry of Object.values(t.i18n)) {
      if (!isObject(langEntry) || !isObject(langEntry.fields)) continue;
      for (const [name, w] of Object.entries(langEntry.fields)) {
        const f = t.fields.find((x) => x.name === name);
        if (!has(name)) {
          delete langEntry.fields[name];
          continue;
        }
        if (!isObject(w)) continue;
        for (const k of ['values', 'notes']) {
          if (!Object.hasOwn(w, k)) continue;
          if (f.type !== 'choice' || !isObject(w[k])) delete w[k];
          else for (const v of Object.keys(w[k])) if (!(f.values ?? []).includes(v)) delete w[k][v];
          if (isObject(w[k]) && Object.keys(w[k]).length === 0) delete w[k];
        }
        if (Object.keys(w).length === 0) delete langEntry.fields[name];
      }
      if (Object.keys(langEntry.fields).length === 0) delete langEntry.fields;
    }
    for (const [lang, langEntry] of Object.entries(t.i18n)) if (isObject(langEntry) && Object.keys(langEntry).length === 0) delete t.i18n[lang];
    if (Object.keys(t.i18n).length === 0) delete t.i18n;
  }
  return t;
}

// ------------------------------------------------------------ changes of the form (each returns a new form)

const copy = (form) => ({ ...form, decl: plain(form.decl), marks: plain(form.marks) });
/** The form with type $i replaced by $fn of its copy, mended; the ids that follow names brought up to date. */
function withType(form, i, fn) {
  const next = copy(form);
  const t = next.decl.types[i];
  if (t === undefined) return form;
  next.decl.types[i] = mendType(fn(t, next) ?? t);
  return withAutoIds(next);
}
/** $root with the text at $path set, or taken out (with the objects it leaves empty) when it is blank. */
function setText(root, path, text) {
  const chain = [root];
  let at = root;
  for (const k of path.slice(0, -1)) {
    if (!isObject(at[k])) {
      if (String(text ?? '').trim() === '') return;
      at[k] = {};
    }
    at = at[k];
    chain.push(at);
  }
  const last = path[path.length - 1];
  if (String(text ?? '').trim() !== '') {
    at[last] = text;
    return;
  }
  delete at[last];
  for (let k = chain.length - 1; k > 0 && Object.keys(chain[k]).length === 0; k--) delete chain[k - 1][path[k - 1]];
}

/** A new type at the end: its name to be typed, one field (its title); both ids follow their names. */
export function addType(form) {
  const next = copy(form);
  const id = uniqueId('type', typeIdsTaken(next, -1), 16);
  next.decl.types.push({ id, label: '', title: 'name', fields: [{ name: 'name', label: words('types.default-name'), type: 'text', required: true }] });
  next.marks.push({ isNew: true, auto: true, fields: [{ isNew: true, auto: true }] });
  return next;
}

/** Whether a field is a ref to a type of this declaration (not one naming a plugin's: data.md §9.15). */
const ownRef = (f) => f.type === 'ref' && f.plugin === undefined;

/** The fields of other types that point to type $i (a ref's to), as [type, field]. */
export const pointing = (form, i) => form.decl.types.flatMap((t, k) => (k === i ? [] : t.fields.flatMap((f, j) => (ownRef(f) && f.to === form.decl.types[i]?.id ? [[k, j]] : []))));

/** The form without type $i, and without the fields of other types that pointed to it (the declaration may not name a type it has not). */
export function removeType(form, i) {
  const next = copy(form);
  const id = next.decl.types[i]?.id;
  if (id === undefined) return form;
  next.decl.types.splice(i, 1);
  next.marks.splice(i, 1);
  next.decl.types.forEach((t, k) => {
    const keep = t.fields.map((f) => !(ownRef(f) && f.to === id));
    if (keep.every(Boolean)) return;
    t.fields = t.fields.filter((_, j) => keep[j]);
    next.marks[k].fields = next.marks[k].fields.filter((_, j) => keep[j]);
    next.decl.types[k] = mendType(t);
  });
  return withAutoIds(next);
}

/** The form with type $i moved to $to. */
export function moveType(form, i, to) {
  if (to < 0 || to >= form.decl.types.length || i === to) return form;
  const next = copy(form);
  const [t] = next.decl.types.splice(i, 1);
  const [m] = next.marks.splice(i, 1);
  next.decl.types.splice(to, 0, t);
  next.marks.splice(to, 0, m);
  return next;
}

/** Type $i given its id (one made here; typed by a person: it no longer follows its names), with the refs to it. */
export function renameType(form, i, id) {
  const next = copy(form);
  const t = next.decl.types[i];
  if (t === undefined || t.id === id) return form;
  const from = t.id;
  t.id = id;
  // Typed by hand, an id may pass through another's: what points to that one stays its.
  if (!next.decl.types.some((x, k) => k !== i && (x.id === from || x.id === id))) {
    for (const x of next.decl.types) for (const f of x.fields) if (ownRef(f) && f.to === from) f.to = id;
  }
  return next;
}

/** Type $i's id typed by a person. */
export const typeIdTyped = (form, i, id) => {
  const next = renameType(form, i, id);
  const out = next === form ? copy(form) : next;
  out.marks[i].auto = false;
  return out;
};

/** Field $j of type $i given its name (one made here), with every place of its type that names it. */
export function renameField(form, i, j, name) {
  const next = copy(form);
  const t = next.decl.types[i];
  const f = t?.fields[j];
  if (f === undefined || f.name === name) return form;
  const from = f.name;
  f.name = name;
  if (t.fields.some((x, k) => k !== j && (x.name === from || x.name === name))) return next;
  const one = (n) => (n === from ? name : n);
  if (t.title === from) t.title = name;
  if (Array.isArray(t.sort)) t.sort = t.sort.map(one);
  if (isObject(t.card)) for (const [k, v] of Object.entries(t.card)) t.card[k] = Array.isArray(v) ? v.map(one) : one(v);
  if (Array.isArray(t.table)) t.table = t.table.map(one);
  if (isObject(t.links)) t.links = Object.fromEntries(Object.entries(t.links).map(([s, v]) => [one(s), one(v)]));
  if (isObject(t.logo)) for (const k of ['image', 'url']) if (t.logo[k] === from) t.logo[k] = name;
  for (const w of wordsOf(t)) {
    if (isObject(w.fields) && Object.hasOwn(w.fields, from)) {
      w.fields[name] = w.fields[from];
      delete w.fields[from];
    }
  }
  return next;
}

/** Field $j of type $i: its name typed by a person. */
export const fieldNameTyped = (form, i, j, name) => {
  const next = renameField(form, i, j, name);
  const out = next === form ? copy(form) : next;
  out.marks[i].fields[j].auto = false;
  return out;
};

/** A type's or a field's id no longer follows its names (a person will type it). */
export function stopAuto(form, i, j = null) {
  const next = copy(form);
  if (j === null) next.marks[i].auto = false;
  else next.marks[i].fields[j].auto = false;
  return next;
}

/** Type $i with its own key (label, title, sort, card, page, table, logo, links) set, or taken out when $value is undefined (or null). */
export const setTypeKey = (form, i, key, value) => withType(form, i, (t) => {
  if (value === undefined || value === null) delete t[key];
  else t[key] = plain(value);
});

/** Type $i's place on the card set ("" or [] takes it out). */
export const setCard = (form, i, place, value) => withType(form, i, (t) => {
  const card = isObject(t.card) ? t.card : {};
  if (value === '' || (Array.isArray(value) && value.length === 0)) delete card[place];
  else card[place] = plain(value);
  t.card = card;
});

/** Type $i shown as a logo: its picture ("" takes the logo away) and where it goes ("" for none). */
export const setLogo = (form, i, image, url) => setTypeKey(form, i, 'logo', image === '' ? undefined : { image, ...(url !== '' ? { url } : {}) });

/** Type $i's field $shown shown as a link to the thing its ref field $via points to, or not (null). */
export const setLink = (form, i, shown, via) => withType(form, i, (t) => {
  const links = isObject(t.links) ? t.links : {};
  if (via === null || via === undefined) delete links[shown];
  else links[shown] = via;
  t.links = links;
});

/** A text of type $i in another language (['i18n', lang, 'label'], ['i18n', lang, 'fields', name, 'label' | 'values' | 'notes', value?]); blank takes it out. */
export const setWords = (form, i, path, text) => withType(form, i, (t) => {
  setText(t, path, text);
});

/** A new field at the end of type $i: one line of text, its name following its label. */
export function addField(form, i) {
  const next = copy(form);
  const t = next.decl.types[i];
  if (t === undefined) return form;
  const name = uniqueId('field', fieldNamesTaken(next, i, -1), 32);
  t.fields.push({ name, label: '', type: 'text' });
  next.marks[i].fields.push({ isNew: true, auto: true });
  return next;
}

/** Type $i without field $j, and what named it. */
export function removeField(form, i, j) {
  const next = copy(form);
  const t = next.decl.types[i];
  if (t?.fields[j] === undefined) return form;
  t.fields.splice(j, 1);
  next.marks[i].fields.splice(j, 1);
  next.decl.types[i] = mendType(t);
  return withAutoIds(next);
}

/** Type $i with field $j moved to $to. */
export function moveField(form, i, j, to) {
  const t = form.decl.types[i];
  if (t === undefined || to < 0 || to >= t.fields.length || j === to) return form;
  const next = copy(form);
  const [f] = next.decl.types[i].fields.splice(j, 1);
  const [m] = next.marks[i].fields.splice(j, 1);
  next.decl.types[i].fields.splice(to, 0, f);
  next.marks[i].fields.splice(to, 0, m);
  return next;
}

/** Field $j of type $i with $patch over it (label, required, hint, max, maxSide, translate, to); undefined or null (false for required and translate, blank for hint) takes a key out. */
export const setField = (form, i, j, patch) => withType(form, i, (t) => {
  const f = t.fields[j];
  if (f === undefined) return;
  for (const [k, v] of Object.entries(patch)) {
    if (v === undefined || v === null || (k === 'required' && v === false) || (k === 'translate' && v === false) || (k === 'hint' && String(v).trim() === '')) delete f[k];
    else f[k] = v;
  }
});

/**
 * Field $j of type $i of another kind: what only the old kind takes goes (the length, the longest
 * side of a picture, the choices and their notes, what a ref points to, the translation), what the
 * new one needs starts (no choice yet; the first other type to point to), and the type is mended.
 */
export const setKind = (form, i, j, kind) => withType(form, i, (t, next) => {
  const f = t.fields[j];
  if (f === undefined || f.type === kind) return;
  f.type = kind;
  if (!LIMITS.translate.includes(kind)) {
    delete f.max;
    delete f.translate;
  } else if (Number.isInteger(f.max) && f.max > LIMITS.max[kind]) delete f.max;
  if (kind !== 'image') delete f.maxSide;
  if (kind === 'choice') f.values = Array.isArray(f.values) ? f.values : [];
  else {
    delete f.values;
    delete f.notes;
  }
  if (kind === 'ref') f.to = next.decl.types.find((x, k) => k !== i)?.id ?? '';
  else delete f.to;
  delete f.plugin;
});

/**
 * Ref field $j of type $i pointed to another type of this declaration ($to: its id), or to a plugin's
 * type ({ plugin, id }: data.md §9.15; the plugin named, so another's of the same id is never it).
 */
export const setRefTo = (form, i, j, to) => setField(form, i, j, typeof to === 'string' ? { to, plugin: undefined } : { to: to.id, plugin: to.plugin });

/**
 * What a ref field may point to besides the types of this declaration: the plugins' types that are on
 * now, and the one it points to already when its plugin is not (kept, said so: off). [{ id, plugin,
 * label, off }].
 */
export function pluginTargets(form, f) {
  const on = (form.pluginTypes ?? []).filter((p) => p.plugin !== '').map((p) => ({ id: p.id, plugin: p.plugin, label: p.label, off: false }));
  if (f?.type === 'ref' && typeof f.plugin === 'string' && !on.some((p) => p.id === f.to && p.plugin === f.plugin)) on.push({ id: String(f.to ?? ''), plugin: f.plugin, label: String(f.to ?? ''), off: true });
  return on;
}

/**
 * Choice field $j of type $i with its value $k typed over: its note and its words in other languages
 * go with it (when the new value is not another of its values).
 */
export const setValue = (form, i, j, k, value) => withType(form, i, (t) => {
  const f = t.fields[j];
  if (!Array.isArray(f?.values) || k >= f.values.length) return;
  const from = f.values[k];
  f.values[k] = value;
  if (from === value || f.values.some((v, n) => n !== k && (v === from || v === value))) return;
  const carry = (o) => {
    if (isObject(o) && Object.hasOwn(o, from)) {
      o[value] = o[from];
      delete o[from];
    }
  };
  carry(f.notes);
  for (const w of wordsOf(t)) {
    const fw = isObject(w.fields) ? w.fields[f.name] : null;
    if (isObject(fw)) {
      carry(fw.values);
      carry(fw.notes);
    }
  }
});

/** Choice field $j of type $i with a new value at the end (to be typed). */
export const addValue = (form, i, j) => withType(form, i, (t) => {
  if (Array.isArray(t.fields[j]?.values)) t.fields[j].values.push('');
});

/** Choice field $j of type $i without its value $k (its note and words go with it). */
export const removeValue = (form, i, j, k) => withType(form, i, (t) => {
  if (Array.isArray(t.fields[j]?.values)) t.fields[j].values.splice(k, 1);
});

/** Choice field $j of type $i with its value $k moved to $to (the order its things are sorted in). */
export const moveValue = (form, i, j, k, to) => withType(form, i, (t) => {
  const v = t.fields[j]?.values;
  if (!Array.isArray(v) || to < 0 || to >= v.length) return;
  v.splice(to, 0, ...v.splice(k, 1));
});

/** Choice field $j of type $i: the note of its value $value (under its group's heading); blank takes it out. */
export const setNote = (form, i, j, value, text) => withType(form, i, (t) => {
  if (t.fields[j] !== undefined) setText(t.fields[j], ['notes', value], text);
});

/** The changes by name, as the shared cases (declarations.json) say them. */
export const OPERATIONS = {
  addType, removeType, moveType, typeIdTyped, setTypeKey, setCard, setLogo, setLink, setWords,
  addField, removeField, moveField, fieldNameTyped, setField, setKind, setRefTo, setValue, addValue, removeValue, moveValue, setNote, stopAuto,
};

// ------------------------------------------------------------ the server's refusal, on the part of the form

/**
 * The part of the form a key of Data::fromDeclaration names (422 types-invalid): { type, field, part,
 * lang?, value? } with type and field as places (null when the key is about the whole), and part one
 * of the form's parts. Read from the front, since a choice's value (in notes, i18n) may hold a ".".
 */
export function placeOf(key) {
  const out = { type: null, field: null, part: 'all' };
  if (typeof key !== 'string') return out;
  const m = /^types\[(\d+)\](.*)$/s.exec(key);
  if (m === null) return out;
  out.type = Number(m[1]);
  let rest = m[2];
  const field = /^\.fields\[(\d+)\](.*)$/s.exec(rest);
  if (field !== null) {
    out.field = Number(field[1]);
    rest = field[2];
    const f = /^\.(name|label|type|required|hint|max|maxSide|to|translate)$/.exec(rest);
    if (f !== null) return { ...out, part: f[1] };
    // The plugin a ref names (data.md §9.15): said where what it points to is chosen.
    if (rest === '.plugin') return { ...out, part: 'to' };
    const v = /^\.values(?:\[(\d+)\])?$/.exec(rest);
    if (v !== null) return { ...out, part: 'values', ...(v[1] !== undefined ? { index: Number(v[1]) } : {}) };
    const n = /^\.notes(?:\.(.*))?$/s.exec(rest);
    if (n !== null) return { ...out, part: 'notes', ...(n[1] !== undefined ? { value: n[1] } : {}) };
    return { ...out, part: rest === '' ? 'field' : 'unknown' };
  }
  if (rest === '' || rest === '.fields') return { ...out, part: rest === '' ? 'type' : 'fields' };
  const simple = /^\.(id|label|title|page)$/.exec(rest);
  if (simple !== null) return { ...out, part: simple[1] };
  if (/^\.sort(?:\[\d+\])?$/.test(rest)) return { ...out, part: 'sort' };
  if (/^\.table(?:\[\d+\])?$/.test(rest)) return { ...out, part: 'table' };
  const card = /^\.card(?:\.(image|badge|sub|meta|text|button))?$/.exec(rest);
  if (card !== null) return { ...out, part: 'card', ...(card[1] ? { place: card[1] } : {}) };
  if (/^\.links(?:\..*)?$/s.test(rest)) return { ...out, part: 'links' };
  if (/^\.logo(?:\.(?:image|url))?$/.test(rest)) return { ...out, part: 'logo' };
  const i18nMatch = /^\.i18n(?:\.([^.]*)(.*))?$/s.exec(rest);
  if (i18nMatch !== null) {
    const lang = i18nMatch[1];
    const after = i18nMatch[2] ?? '';
    const fw = /^\.fields\.([^.]+)(?:\.(label|values|notes)(?:\.(.*))?)?$/s.exec(after);
    if (fw !== null) return { ...out, part: 'words', lang, fieldName: fw[1], ...(fw[2] ? { what: fw[2] } : {}), ...(fw[3] !== undefined ? { value: fw[3] } : {}) };
    return { ...out, part: 'words', ...(lang !== undefined ? { lang } : {}), ...(after === '.label' ? { what: 'label' } : {}) };
  }
  return { ...out, part: 'unknown' };
}

/** The server's message without the key it starts with ("types[0].label: …" → "…"). */
const messageOf = (res) => (typeof res?.message === 'string' ? res.message.replace(/^[^:]*:\s*/, '') : '');

/** What to say for a refusal on its part of the form, in the form's words (the server's own where the form has none). */
export function refusalWords(place, res, form) {
  const t = place.type !== null ? form.decl.types[place.type] : null;
  const f = t !== null && place.field !== null ? t?.fields[place.field] : null;
  const limit = f && LIMITS.max[f.type];
  const partWords = {
    type: words('types.err.type'),
    id: words('types.err.id'),
    label: words(place.field === null ? 'types.err.type-label' : 'types.err.field-label', { max: LIMITS.label }),
    fields: words('types.err.fields', { max: LIMITS.fields }),
    field: words('types.err.field'),
    name: words('types.err.name'),
    hint: words('types.err.hint', { max: LIMITS.hint }),
    max: limit ? words('types.err.max', { limit }) : words('types.err.no-max'),
    maxSide: words('types.err.max-side', { min: LIMITS.maxSide.min, max: LIMITS.maxSide.max }),
    values: place.index !== undefined ? words('types.err.val-item', { max: LIMITS.label }) : words('types.err.values', { max: LIMITS.values }),
    notes: words('types.err.notes', { max: LIMITS.note }),
    to: words('types.err.to'),
    translate: words('types.err.translate'),
    title: words('types.err.title'),
    sort: words('types.err.sort', { max: PLACES.sort.max }),
    page: words('types.err.page'),
    card: words('types.err.card'),
    table: words('types.err.table', { max: PLACES.table.max }),
    links: words('types.err.links'),
    logo: words('types.err.logo'),
    words: words('types.err.words'),
  }[place.part];
  if (partWords !== undefined) return partWords;
  if (place.part === 'unknown') return words('types.err.unknown', { key: res?.key });
  const said = messageOf(res);
  return said !== '' ? said : words('types.err.type');
}

/** The words of a field in the lists of the form: its name, or its kind while it has none. */
// A space before a kind's words that start with a digit ("1 行テキスト"), as the screens write digits.
export const fieldWords = (f) => {
  if (typeof f?.label === 'string' && f.label.trim() !== '') return f.label.trim();
  const raw = KIND_WORDS[f?.type] ?? '';
  const kind = /^[0-9]/.test(raw) ? ` ${raw}` : raw;
  return words('types.field.unnamed', { kind });
};

/** The words of a type: its name, or "名前の無いデータの種類" while it has none. */
export const typeWords = (t) => (typeof t?.label === 'string' && t.label.trim() !== '' ? t.label.trim() : words('types.type.unnamed'));

/** Whether two declarations say the same (what the server read back after a lost answer). */
export const sameDecl = (a, b) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null);

// ------------------------------------------------------------ the versions before (site-settings.md §6.2)

/** A version's name as the server makes it (SiteFiles::TYPES_VERSION). */
const VERSION_NAME = /^types-\d{8}-\d{6}(?:-\d{1,4})?\.json$/;

/**
 * GET …/types/history read: the versions kept before, the newest first ({ name, at, hash, summary (each
 * type's { id, label, fields }, or null when unreadable), current, problem }), the hash now and how many
 * are kept; null when not answered as such (a front without the way). A version not named as the server
 * names them is left out. The summary is of a file not checked: its words are shown as text alone.
 */
export function readTypesHistory(data) {
  if (data?.ok !== true || !Array.isArray(data.versions)) return null;
  const versions = data.versions.filter((v) => isObject(v) && typeof v.name === 'string' && VERSION_NAME.test(v.name) && Number.isFinite(v.at)).map((v) => ({
    name: v.name,
    at: v.at,
    hash: typeof v.hash === 'string' && /^[0-9a-f]{64}$/.test(v.hash) ? v.hash : null,
    summary: Array.isArray(v.summary) ? v.summary.filter(isObject).map((t) => ({
      id: typeof t.id === 'string' ? t.id : '',
      label: typeof t.label === 'string' ? t.label : '',
      fields: Number.isInteger(t.fields) && t.fields >= 0 ? t.fields : 0,
    })) : null,
    current: v.current === true,
    problem: typeof v.problem === 'string' && v.problem !== '' ? v.problem : null,
  }));
  return { versions, hash: typeof data.hash === 'string' && /^[0-9a-f]{64}$/.test(data.hash) ? data.hash : null, kept: Number.isInteger(data.kept) ? data.kept : null };
}

/** A version's types in a line: up to three names (the id where one has none), then how many more; '' for none read. */
export function summaryWords(summary) {
  if (!Array.isArray(summary)) return '';
  if (summary.length === 0) return words('types.sum.empty');
  const name = (t) => (t.label.trim() !== '' ? t.label.trim() : t.id.trim() !== '' ? t.id : words('types.type.unnamed'));
  const head = summary.slice(0, 3).map(name).join(words('types.unchk.sep'));
  const more = summary.length > 3 ? words('types.sum.more', { count: summary.length - 3 }) : '';
  return `${head}${more}`;
}

// How a type's list and card look (site-settings.md §6.2.3): said as one line for each type.
const SHOWN_KEYS = ['card', 'sort', 'table', 'logo', 'page', 'links', 'i18n'];
// What the lines name of a field; the rest of it (its name's words, hint, size, …) is "anything else".
const FIELD_SAID = ['name', 'type', 'required', 'values', 'notes'];
const TYPE_SAID = [...SHOWN_KEYS, 'id', 'label', 'title', 'fields'];
const typesIn = (d) => (isObject(d) && Array.isArray(d.types) ? d.types.filter(isObject) : []);
const fieldsIn = (t) => (Array.isArray(t.fields) ? t.fields.filter(isObject) : []);
const same = (a, b) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null);
const without = (o, keys) => Object.fromEntries(Object.entries(o).filter(([k]) => !keys.includes(k)));
const valuesOf = (f) => (Array.isArray(f.values) ? f.values.filter((v) => typeof v === 'string') : []);
const kindWords = (k) => (Object.hasOwn(KIND_WORDS, k) ? KIND_WORDS[k] : String(k ?? ''));
const byKey = (list, key) => new Map(list.filter((o) => typeof o[key] === 'string').map((o) => [o[key], o]));

/**
 * What putting a version back changes, as lines to show (site-settings.md §6.2.3): $now, the declaration
 * read (null: none), against $then, the version's (from the dry run). Types by id: added, removed,
 * renamed, moved; their fields by name: added, removed, the kind, required, choices no longer offered
 * or added, the title field; how the list is shown (one line for each type), and anything else (one
 * more). Read as data, never trusted to be of the form; the words are put on the page as text alone.
 */
export function versionChanges(now, then) {
  const before = byKey(typesIn(now), 'id');
  const after = byKey(typesIn(then), 'id');
  const lines = [];
  const valSep = words('types.ver.val.separator');
  for (const [id, t] of after) if (!before.has(id)) lines.push(words('types.ver.add-type', { name: typeWords(t) }));
  for (const [id, t] of before) if (!after.has(id)) lines.push(words('types.ver.del-type', { name: typeWords(t) }));
  const kept = [...after.keys()].filter((id) => before.has(id));
  if (!same([...before.keys()].filter((id) => after.has(id)), kept)) lines.push(words('types.ver.reorder'));
  for (const id of kept) {
    const a = before.get(id);
    const b = after.get(id);
    const name = typeWords(a);
    if (name !== typeWords(b)) lines.push(words('types.ver.rename-type', { from: name, to: typeWords(b) }));
    const fa = byKey(fieldsIn(a), 'name');
    const fb = byKey(fieldsIn(b), 'name');
    for (const [n, f] of fa) if (!fb.has(n)) lines.push(words('types.ver.del-field', { type: name, field: fieldWords(f) }));
    for (const [n, f] of fb) if (!fa.has(n)) lines.push(words('types.ver.add-field', { type: name, field: fieldWords(f) }));
    const both = [...fb.keys()].filter((n) => fa.has(n));
    let other = !same([...fa.keys()].filter((n) => fb.has(n)), both) || !same(without(a, TYPE_SAID), without(b, TYPE_SAID));
    let shown = SHOWN_KEYS.some((k) => !same(a[k], b[k]));
    for (const n of both) {
      const x = fa.get(n);
      const y = fb.get(n);
      const field = words('types.ver.field-prefix', { type: name, field: fieldWords(x) });
      if (x.type !== y.type) lines.push(words('types.ver.field-kind', { field, from: kindWords(x.type), to: kindWords(y.type) }));
      if ((x.required === true) !== (y.required === true)) lines.push(words(y.required === true ? 'types.ver.field-req' : 'types.ver.field-opt', { field }));
      const gone = valuesOf(x).filter((v) => !valuesOf(y).includes(v));
      const added = valuesOf(y).filter((v) => !valuesOf(x).includes(v));
      if (gone.length > 0) lines.push(words('types.ver.val-del', { field, values: gone.map((v) => words('types.ver.val-quote', { value: v })).join(valSep) }));
      if (added.length > 0) lines.push(words('types.ver.val-add', { field, values: added.map((v) => words('types.ver.val-quote', { value: v })).join(valSep) }));
      // The choices in another order (the order things are sorted in): anything else.
      if (gone.length === 0 && added.length === 0 && !same(valuesOf(x), valuesOf(y))) other = true;
      if (!same(x.notes, y.notes)) shown = true;
      if (!same(without(x, FIELD_SAID), without(y, FIELD_SAID))) other = true;
    }
    if (a.title !== b.title) {
      const title = (f, n) => (f === undefined ? String(n ?? '') : fieldWords(f));
      lines.push(words('types.ver.title', { type: name, from: title(fa.get(a.title), a.title), to: title(fb.get(b.title), b.title) }));
    }
    if (shown) lines.push(words('types.ver.shown', { type: name }));
    if (other) lines.push(words('types.ver.other', { type: name }));
  }
  return lines;
}

/** The heading of the box asking before a version is put back. */
export const restoreQuestion = (label) => words('types.res.question', { label });

/** The last words of that box; $unsaved: the form holds changes not saved. */
export const restoreClosing = (unsaved) => {
  const base = words('types.res.close');
  if (!unsaved) return base;
  const dirtyNote = words('types.res.close-dirty');
  return base + words('common.sentence.separator') + dirtyNote;
};

/** Said once a version is put back, with the published pages written again. */
export const restoredWords = (label, rewrote) => {
  const base = words('types.res.done', { label });
  if (!(Number.isInteger(rewrote) && rewrote > 0)) return base;
  const pagesNote = words('types.res.done-pages', { count: rewrote });
  return base + words('common.sentence.separator') + pagesNote;
};

/** The pages a first declaration would close (the dry run's dataPages), in words; '' for none. */
export function dataPagesWords(dp) {
  if (!isObject(dp) || !Number.isInteger(dp.count) || dp.count <= 0) return '';
  const pages = (Array.isArray(dp.pages) ? dp.pages : []).filter(isObject).slice(0, 5).map((p) => (typeof p.title === 'string' && p.title.trim() !== '' ? p.title.trim() : String(p.id ?? '')));
  const more = dp.count > pages.length ? words('types.res.dp-more', { count: dp.count - pages.length }) : '';
  const pagesPart = pages.length > 0 ? words('types.res.dp-wrap', { list: pages.join(words('common.list.separator')), more }) : '';
  return words('types.res.data-pages', { count: dp.count, pages: pagesPart });
}

/**
 * The server's refusal of putting a version back, in the screen's words. types-invalid's message is of
 * a version not checked (its detail may hold any words): shown as text alone.
 */
export function restoreRefusal(res, manageRefusal) {
  switch (res?.reason) {
    case 'types-changed': return words('types.res.changed');
    case 'version-unknown': return words('types.res.unknown');
    case 'bad-request': return words('types.res.bad-req');
    case 'types-invalid': {
      const message = typeof res.message === 'string' ? res.message.trim() : '';
      const rules = /^(?:この版は今の決まりに合わないため、復元できません|This version does not match the current rules and cannot be restored):\s*/;
      if (message === '') return words('types.res.invalid');
      if (rules.test(message)) return words('types.res.invalid-det', { detail: message.replace(rules, '') });
      if (message.startsWith(words('types.res.prefix'))) return `${message.replace(/。$/, '')}${words('types.lost.prob-sep').trim()}`;
      return words('types.res.invalid-det', { detail: message });
    }
    default: return manageRefusal(res, words('types.res.err'));
  }
}
