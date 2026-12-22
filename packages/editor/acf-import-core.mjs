// ACF (Advanced Custom Fields) on the screen 「WordPress からインポート」 (docs/design/wp-plugin-data.md
// §4, D3c), without the DOM: the WXR files checked with an empty "acf" (their summaries, §9.11 の 2),
// the plan made of them (acf-core.mjs planOf) with what the screen chose, the plan checked again with
// every candidate (what the server would make: the counts, a site that cannot have data types, the
// pages of data- ids), the declaration saved before the WXR files (POST /api/types: a dry run, then
// with the hash read), each file's "acf" (importData), and the reports taken together for the result.
// Every word read from the export (a post type's, a group's, a field's name, a title) is the old site's:
// the screen shows it as text only, and through shownLabel (names) or plainWords (sentences).

import { choiceKey, declarationOf, importData, markWords, mergeSummaries, NOTE_WORDS, planOf } from './acf-core.mjs';
import { plainWords, shownLabel } from './classic-theme-core.mjs';
import { refusalWords } from './import-core.mjs';
import { KIND_WORDS } from './types-core.mjs';
import { endSentence, words, wordsLang } from './words.mjs';

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const count = (n) => (Number.isSafeInteger(n) && n >= 0 ? n : 0);
const str = (v) => (typeof v === 'string' ? v : '');

/** POST /api/import's "acf" that asks only for the summary of a WXR file (§9.11 の 2). */
export const acfEmpty = () => ({ v: 1, types: [], posts: [], pages: [] });

/** acf.json of a checked export (P0 read its outer shape), or null. */
export const acfOf = (checked) => (isObject(checked?.plugins?.acf) ? checked.plugins.acf : null);

/**
 * What the section plans with (wp-plugin-data.md §10.5): { acf, noAcf }. acf: the export's acf.json
 * (noAcf false); or, when it has none and its site.json lists post types registered for the public
 * (postTypes, as wp-export-core.mjs checked them), an acf.json of no field groups (noAcf true): the
 * section then offers those post types alone as data types (their title, text, featured image and
 * terms). noAcf is the section's state, a plain value (§10.6, the review of #215 information 1: not a
 * mark on the object, which a copy loses). Null when there is neither, and when the export's acf.json
 * was refused by the check (the review of #215, low 1): a site with ACF is never planned as one without
 * (its types would be made of no field, and its values lost when the right export comes); the plugins'
 * lines say why it was refused.
 */
export function acfSource(checked) {
  const acf = acfOf(checked);
  if (acf !== null) return { acf, noAcf: false };
  if ((Array.isArray(checked?.refused) ? checked.refused : []).some((r) => r?.name === 'plugins/acf.json')) return null;
  const types = checked?.site?.postTypes;
  if (!Array.isArray(types) || !types.some((t) => isObject(t) && typeof t.name === 'string' && t.name !== '')) return null;
  return { acf: { version: 1, plugin: '', groups: [], postTypes: [], taxonomies: [] }, noAcf: true };
}

/** The section's name: ACF's, or the post types' when the site has no ACF ($noAcf: acfSource's). */
export const sectionName = (noAcf) => (noAcf === true ? words('acf.section.post-types') : words('acf.section.custom-fields'));

/**
 * What a data type made of a post type takes of its posts without ACF's fields, in words ($summary: its
 * summary, summariesOf's; as the core makes the fields: the title always; the text, the featured image
 * and the terms where its posts have them). The review of #215, information 7.
 */
export function movesWords(summary) {
  const s = isObject(summary) ? summary : {};
  const parts = [words('acf.moves.post-title')];
  if (s.bodies !== 0) parts.push(words('acf.moves.body'));
  if (s.images !== 0) parts.push(words('acf.moves.image'));
  if (Array.isArray(s.taxonomies) && s.taxonomies.length > 0) parts.push(words('acf.moves.terms'));
  return parts.join(words('acf.names.separator'));
}

/**
 * GET /api/types read: { ok: true, existing (types.json, or null), hash, plugins (the plugins' types'
 * ids) } or { ok: false, why, notASite? }. A types.json that cannot be read is never written over from
 * here (the data types' screen says so; the admin mends it there first).
 */
export function typesThere(res) {
  if (res?.ok) {
    if (res.problem) return { ok: false, why: words('acf.types.broken') };
    const plugins = Array.isArray(res.pluginTypes) ? res.pluginTypes.map((p) => p?.id).filter((id) => typeof id === 'string') : [];
    return { ok: true, existing: isObject(res.types) && Array.isArray(res.types.types) ? res.types : null, hash: typeof res.hash === 'string' ? res.hash : null, plugins };
  }
  if (res?.reason === 'not-a-site') return { ok: false, notASite: true, why: words('acf.types.not-a-site') };
  return { ok: false, why: words('acf.types.unread') };
}

/**
 * The summaries of the WXR files checked (each report's acf.summary) as one (mergeSummaries), with what
 * the export's site.json says of each post type registered (postTypes, wp-plugin-data.md §10.1): its
 * label where the summary has none, and its list's path, or false when it has no list (the core then
 * makes no list's page); a list whose address is not a path (null) leaves the summary's as it was.
 * postTypes is read as wp-export-core.mjs checked it; the core reads label and archive again.
 * registeredOnly (a site without ACF, §10.5): only the post types postTypes lists; the others (a
 * plugin's types not for the public: orders, an inbox) are no candidates and stay "other post types".
 */
export function summariesOf(reports, postTypes = null, registeredOnly = false) {
  const merged = mergeSummaries(reports.map((r) => (Array.isArray(r?.acf?.summary) ? r.acf.summary : [])));
  if (!Array.isArray(postTypes)) return registeredOnly ? [] : merged;
  const byName = new Map(postTypes.filter((t) => isObject(t) && typeof t.name === 'string').map((t) => [t.name, t]));
  return merged.filter((s) => !registeredOnly || byName.has(s.type)).map((s) => {
    const t = byName.get(s.type);
    if (t === undefined) return s;
    const label = s.label || str(t.label);
    const archive = t.hasArchive !== true ? false : typeof t.archive === 'string' ? t.archive : s.archive;
    return { ...s, label, archive };
  });
}

// ------------------------------------------------------------ what the screen chose

/** A copy of $o with $key set (a null-prototype object: a post type or a key named __proto__ is a key like any other). */
function put(o, key, value) {
  const out = Object.assign(Object.create(null), o);
  Object.defineProperty(out, key, { value, enumerable: true, writable: true, configurable: true });
  return out;
}
const at = (o, key) => (isObject(o) && Object.prototype.hasOwnProperty.call(o, key) ? o[key] : undefined);

/** Nothing chosen yet (planOf's choices: each as at first). */
export const newChoices = () => ({ types: Object.create(null), fields: Object.create(null), kinds: Object.create(null), table: { post: Object.create(null), page: Object.create(null) } });

/** The choices with a post type chosen or not. */
export const chooseType = (c, cpt, on) => ({ ...c, types: put(c.types, cpt, on === true) });
/** The choices with a field of a post type's data type used or not ($key: choiceKey's). */
export const chooseField = (c, cpt, key, on) => ({ ...c, fields: put(c.fields, cpt, put(at(c.fields, cpt) ?? Object.create(null), key, on === true)) });
/** The choices with a field's kind (one of its alternatives; planOf takes no other). */
export const chooseKind = (c, cpt, key, kind) => ({ ...c, kinds: put(c.kinds, cpt, put(at(c.kinds, cpt) ?? Object.create(null), key, String(kind))) });
/** The choices with a field of the posts' (post) or the pages' (page) table chosen or not. */
export const chooseTable = (c, dest, key, on) => ({ ...c, table: { ...c.table, [dest === 'page' ? 'page' : 'post']: put(c.table[dest === 'page' ? 'page' : 'post'], key, on === true) } });

/**
 * The plan for what the screen chose (planOf, §9.1). Where the site cannot have data types (it is not
 * a site of pages, or types.json cannot be read), none is chosen: the posts' and pages' tables only.
 */
export function acfPlan(acf, summaries, site, choices) {
  let c = choices ?? newChoices();
  const plan0 = planOf(acf, summaries, { existing: site?.ok ? site.existing : null, plugins: site?.ok ? site.plugins : [], choices: c });
  if (site?.ok) return plan0;
  for (const cand of plan0.candidates) c = chooseType(c, cand.type, false);
  return planOf(acf, summaries, { existing: null, plugins: [], choices: c });
}

/** What goes with the WXR files (importData), or null when it asks for nothing (no type used, no table's field). */
export function acfData(plan) {
  const data = importData(plan);
  return data.types.length + data.posts.length + data.pages.length > 0 ? data : null;
}

/**
 * The "acf" the WXR files are checked with a second time (§4 の 2): every candidate chosen, so that what
 * the server says of each (how many it makes, has made, cannot make; a site that cannot have data types;
 * the pages a first declaration closes) is known whichever the admin chooses after. Nothing is written
 * by a check. Null when it asks for nothing.
 */
export function probeData(acf, summaries, site, choices) {
  let c = choices ?? newChoices();
  for (const cand of planOf(acf, summaries, { choices: c }).candidates) c = chooseType(c, cand.type, true);
  return acfData(acfPlan(acf, summaries, site?.ok ? site : { ok: true, existing: null, hash: null, plugins: [] }, c));
}

/** Whether a WXR file (its summary, from the first check) has anything $data asks for: an item of its types, or a post or a page for the tables. */
export function fileWants(summary, data) {
  if (data === null || !Array.isArray(summary)) return false;
  const has = (type) => summary.some((s) => isObject(s) && s.type === type && count(s.count) > 0);
  return data.types.some((t) => has(t.cpt)) || (data.posts.length > 0 && has('post')) || (data.pages.length > 0 && has('page'));
}

/** JSON's bytes of $data (it goes with every WXR file: counted with each against the server's limit). */
export const acfBytes = (data) => (data === null ? 0 : new TextEncoder().encode(JSON.stringify(data)).length);

// ------------------------------------------------------------ what the server says (the check, the import)

/**
 * The "acf" of the reports of the WXR files taken together: { types: Map post type → { id, label,
 * state ('ok' | 'refused'), message, create, exists, skip, archive }, entries, entriesTrimmed, counts,
 * refused (why none: a blog alone), dataPages }. The entries in the order of the files, 200 at most.
 */
export function acfReports(reports) {
  const out = { types: new Map(), entries: [], entriesTrimmed: false, counts: { create: 0, exists: 0, skip: 0, notes: 0, images: 0, tables: 0 }, refused: null, dataPages: null };
  for (const r of reports) {
    const a = isObject(r?.acf) ? r.acf : null;
    if (a === null) continue;
    for (const t of Array.isArray(a.types) ? a.types : []) {
      if (!isObject(t) || typeof t.cpt !== 'string') continue;
      const was = out.types.get(t.cpt) ?? { id: str(t.id), label: str(t.label), state: 'ok', message: '', create: 0, exists: 0, skip: 0, archive: null };
      if (t.state === 'refused' && was.state !== 'refused') Object.assign(was, { state: 'refused', message: str(t.message) });
      was.create += count(t.create);
      was.exists += count(t.exists);
      was.skip += count(t.skip);
      if (was.archive === null && isObject(t.archive) && typeof t.archive.state === 'string') was.archive = { path: str(t.archive.path), state: t.archive.state, id: str(t.archive.id) };
      out.types.set(t.cpt, was);
    }
    for (const e of (Array.isArray(a.entries) ? a.entries : []).filter(isObject)) {
      if (out.entries.length < 200) out.entries.push(e);
      else out.entriesTrimmed = true;
    }
    if (a.entriesTrimmed === true) out.entriesTrimmed = true;
    const c = isObject(a.counts) ? a.counts : {};
    for (const k of Object.keys(out.counts)) out.counts[k] += count(c[k]);
    if (out.refused === null && isObject(a.refused)) out.refused = { code: str(a.refused.code), message: str(a.refused.message) };
    if (out.dataPages === null && isObject(a.dataPages)) out.dataPages = { count: count(a.dataPages.count), pages: (Array.isArray(a.dataPages.pages) ? a.dataPages.pages : []).filter(isObject).slice(0, 20).map((p) => ({ id: str(p.id), title: str(p.title) })) };
  }
  return out;
}

// ------------------------------------------------------------ in words

const n = (x) => x.toLocaleString('en-US');
/** A number as words() takes it for {count}: written as n() does, 1 itself (English's form for one). */
export const counted = (x) => (x === 1 ? 1 : n(x));
/** Sentences put one after another (the empty ones left out). */
export const sentences = (list) => list.filter((s) => s !== '').join(words('common.sentence.separator'));

/** A name read, as the screen shows it in its own 「」 (shownLabel); $or when nothing is left. */
export const nameWords = (v, or = words('acf.names.none')) => shownLabel(v) || or;

/** A sentence the core or the server made of names read (they quote them in 「」 of their own): plainWords. */
export const sentence = (v) => plainWords(v);

/** The section's first line: the data types made (and how many items), those added to, the tables' fields. $noAcf: acfSource's. */
export function acfSummary(plan, site, acf, noAcf = false) {
  const used = plan.types.filter((t) => t.use);
  const made = used.filter((t) => !t.kept);
  const kept = used.filter((t) => t.kept);
  const parts = [];
  const each = (list) => list.map((t) => words('acf.summary.each', { label: nameWords(t.label), count: counted(t.count) })).join(words('acf.names.separator'));
  if (made.length > 0) parts.push(words('acf.summary.create', { count: made.length, types: each(made) }));
  if (kept.length > 0) parts.push(words('acf.summary.add', { count: kept.length, types: each(kept) }));
  const post = plan.posts.post.fields.filter((f) => f.use).length;
  const page = plan.posts.page.fields.filter((f) => f.use).length;
  if (post > 0) parts.push(words('acf.summary.post-table', { count: post }));
  if (page > 0) parts.push(words('acf.summary.page-table', { count: page }));
  const groups = Array.isArray(acf?.groups) ? acf.groups.length : 0;
  if (noAcf === true) {
    const rest = parts.length > 0 ? sentences(parts) : site?.ok === false ? words('acf.summary.types-off') : words('acf.summary.no-types');
    return words('acf.summary.of-post-types', { summary: rest });
  }
  if (parts.length === 0 && site?.ok !== false) parts.push(words('acf.summary.nothing'));
  return sentences([words('acf.summary.groups', { count: counted(groups) }), ...parts]);
}

/** A candidate's marks in words (markWords: why it is not chosen at first). */
export const markLines = (cand) => cand.marks.map((m) => markWords(m, cand.label));

/**
 * The rows of a data type's fields: { key (choiceKey's), label, use, locked (the title: always used),
 * kind, kinds (its alternatives: the kinds it may be), notes (the report's words on it) }.
 */
export function fieldRows(type, report) {
  return type.fields.map((f) => {
    const key = choiceKey(f);
    const kinds = Array.isArray(f.alternatives) && f.alternatives.length > 1 ? [...f.alternatives] : [f.kind];
    return { key, label: f.label, use: f.use, locked: f.from === 'title', kind: f.kind, kinds, notes: fieldNotes(report, f.key) };
  });
}

/** The rows of the posts' or the pages' table: { key, label, group, use, picture (never in the table: listed), notes }. */
export function tableRows(table, report) {
  return table.fields.map((f) => ({ key: choiceKey(f), label: f.label, group: f.group ?? '', use: f.use, picture: f.how === 'image', notes: fieldNotes(report, f.key) }));
}

const fieldNotes = (report, key) => (key === undefined ? [] : report.filter((r) => r.key === key).map((r) => r.text));

/** A kind in the data types' words (KIND_WORDS). */
export const kindWords = (kind) => KIND_WORDS[kind] ?? kind;

// Said by the section elsewhere: the marks (the candidate's lines), the data type kept (its line).
const ELSEWHERE = /^acf-(personal-|kept$)/;

/**
 * The report's lines on a candidate (its post type's), but its marks and its type kept (said on its
 * own): the fields past 30 not chosen, its id taken, past 20 types. Under its check box, since a choice
 * undone by a limit is said there.
 */
export const typeLines = (plan, cpt) => plan.report.filter((r) => r.type === cpt && r.key === undefined && !ELSEWHERE.test(r.code) && !['acf-not-candidate', 'acf-no-items', 'acf-choices-limit'].includes(r.code)).map((r) => r.text);

/** The report's lines on the whole: past the choices' limit (a choice undone, said at the top). */
export const limitLines = (plan) => plan.report.filter((r) => r.code === 'acf-choices-limit').map((r) => r.text);

/** The report's lines not said by a candidate, a field or the top: what is not taken (or only said), warn first. */
export function otherLines(plan) {
  const keys = new Set([...plan.types.flatMap((t) => t.fields), ...plan.posts.post.fields, ...plan.posts.page.fields].map((f) => f.key).filter((k) => k !== undefined));
  const cpts = new Set(plan.candidates.map((c) => c.type));
  const rest = plan.report.filter((r) => !ELSEWHERE.test(r.code) && r.code !== 'acf-choices-limit' && !(r.key !== undefined && keys.has(r.key))
    && !(r.key === undefined && cpts.has(r.type) && r.code !== 'acf-not-candidate' && r.code !== 'acf-no-items'));
  return [...rest.filter((r) => r.level === 'warn'), ...rest.filter((r) => r.level !== 'warn')];
}

/**
 * The data the import makes (the posts and pages chosen with it): for each data type used, its items
 * the check said it makes (the second check), else its post type's count. { count, labels }.
 */
export function dataMade(plan, facts) {
  const used = plan.types.filter((t) => t.use);
  let total = 0;
  for (const t of used) {
    const f = facts?.types.get(t.cpt);
    total += f ? (f.state === 'refused' ? 0 : f.create) : t.count;
  }
  return { count: total, labels: used.map((t) => t.label) };
}

/**
 * A WXR file's report as the posts and pages are shown: the post types made data types (`cpts`) are not
 * among the other post types not taken in (others.types).
 */
export function withoutDataTypes(report, cpts) {
  const types = report?.others?.types;
  if (!Array.isArray(types) || cpts.size === 0) return report;
  return { ...report, others: { ...report.others, types: types.filter((t) => !cpts.has(t?.type)) } };
}

const ARCHIVE_WORDS = {
  create: (p) => words('acf.archive.create', { address: p }),
  exists: (p) => words('acf.archive.exists', { address: p }),
  taken: (p) => words('acf.archive.taken', { address: p }),
  invalid: (p) => words('acf.archive.invalid', { address: p }),
  'too-big-file': (p) => words('acf.archive.too-big', { address: p }),
};
const ARCHIVE_DONE = {
  create: (p) => words('acf.archive.created', { address: p }),
  exists: ARCHIVE_WORDS.exists,
  taken: (p) => words('acf.archive.was-taken', { address: p }),
  invalid: (p) => words('acf.archive.was-invalid', { address: p }),
  'too-big-file': (p) => words('acf.archive.was-too-big', { address: p }),
};

/** What the server said of a data type's list page (§9.11 の 10), at the check or after the import; '' for nothing. */
export function archiveWords(archive, done = false) {
  if (!isObject(archive) || !Object.hasOwn(ARCHIVE_WORDS, archive.state)) return '';
  return (done ? ARCHIVE_DONE : ARCHIVE_WORDS)[archive.state](sentence(archive.path) || '/');
}

/**
 * What the check said of a candidate's items (the second check, every candidate chosen): '' before it,
 * else how many it makes, has made before, cannot make (and why the data type cannot be made).
 */
export function factWords(fact) {
  if (!fact) return '';
  if (fact.state === 'refused') return sentence(fact.message);
  const parts = [];
  if (fact.create > 0) parts.push(words('acf.fact.create', { count: counted(fact.create) }));
  if (fact.exists > 0) parts.push(words('acf.fact.exists', { count: counted(fact.exists) }));
  if (fact.skip > 0) parts.push(words('acf.fact.skip', { count: counted(fact.skip) }));
  const facts = parts.join(words('acf.names.separator'));
  return parts.length > 0 ? words('acf.fact.line', { facts }) : words('acf.fact.none');
}

// ------------------------------------------------------------ the declaration saved first

/**
 * What POST /api/types is sent before the WXR files (§4 の 3 の 1): { body: { types, expectedHash },
 * added (the new types' names) }, body null when no type is new (all are kept, or none is used) or
 * the site cannot have them.
 */
export function typesToSave(plan, site) {
  const added = plan.types.filter((t) => t.use && !t.kept);
  if (!site?.ok || added.length === 0) return { body: null, added: [] };
  return { body: { types: declarationOf(plan, site.existing), expectedHash: site.hash }, added: added.map((t) => t.label) };
}

const said = (res) => (typeof res?.message === 'string' && res.message !== '' ? res.message : refusalWords(res));

/** The pages a first declaration would close, from POST /types' dry run (its dataPages), or null. */
export function closedOf(dry) {
  const dp = dry?.dataPages;
  if (!isObject(dp) || count(dp.count) === 0) return null;
  return { count: count(dp.count), pages: (Array.isArray(dp.pages) ? dp.pages : []).filter(isObject).slice(0, 20).map((p) => ({ id: str(p.id), title: str(p.title) })) };
}

/**
 * Before the WXR files (§4 の 3 の 1), with `call` (session.mjs's, or a test's): the site's data types
 * read again (GET /types), the plan made again with them (another admin's change since the check taken
 * in), and the new types saved: a dry run, then with the hash just read (POST /types). Returns { plan,
 * data (the "acf" sent with each file: without the new types when they could not be saved), added (the
 * new types' names), why, dataPages (the pages a first declaration would close, when that is why) }.
 * A first declaration that closes pages of data- ids is saved only when the check said them (as many)
 * and the admin chose to go on (state.closeOk): the review of D3c, low-1 (a second check that failed
 * said nothing, and the declaration was saved all the same). Nothing is sent where the site could not
 * have data types at the check.
 */
export async function saveTypes(state, call) {
  const site = state.site.ok ? typesThere(await call('/types')) : state.site;
  const plan = acfPlan(state.acf, state.summaries, site, state.choices);
  const data = acfData(plan);
  if (state.site.ok && !site.ok) return { plan, data: withoutNew(data), added: [], why: site.why };
  const save = typesToSave(plan, site);
  if (save.body === null) return { plan, data, added: [], why: '' };
  const dry = await call('/types', { ...save.body, dryRun: true });
  if (!dry?.ok) return { plan, data: withoutNew(data), added: [], why: said(dry) };
  const closes = closedOf(dry);
  if (closes !== null && !(state.closeOk === true && state.facts?.dataPages?.count === closes.count)) {
    return { plan, data: withoutNew(data), added: [], why: words('acf.pages.not-saved', { count: closes.count }), dataPages: closes };
  }
  const res = await call('/types', save.body);
  if (!res?.ok) return { plan, data: withoutNew(data), added: [], why: said(res) };
  // (The pages closed, the admin having chosen to go on: said in the result too.)
  return { plan, data, added: save.added, why: '', ...(closes !== null ? { dataPages: closes } : {}) };
}

/**
 * The result's line when the new types could not be saved: why (the server's words), and what to do
 * next: the data types' screen, then the zip again (the posts and pages made are not made again).
 */
export function savedWhy(why) {
  const said = sentence(why);
  const ended = wordsLang() === 'en' ? endSentence(said.replace(/\u3002$/u, '')) : said.replace(/[\u3002.]?$/u, '\u3002');
  return words('acf.types.not-saved', { why: ended });
}

/**
 * The "acf" sent when the declaration could not be saved: without the new types (the server would not
 * make their items: import-types), the types kept and the tables as they were. Null when nothing is left.
 */
export function withoutNew(data) {
  if (data === null) return null;
  const types = data.types.filter((t) => t.isNew === false);
  return types.length + data.posts.length + data.pages.length > 0 ? { ...data, types } : null;
}

/** An item's line in the result: its title, and why it was not made (the server's words). */
export function entryWords(e) {
  const title = nameWords(e.title, words('acf.names.no-title'));
  if (e.action === 'create') return words('acf.names.quoted', { text: title });
  const why = sentence(e.message) || (e.action === 'exists' ? words('acf.entry.exists') : words('acf.entry.failed'));
  return words('acf.entry.why', { entry: title, why });
}

/** An item's notes, one line each (「項目「価格」：整数ではないため、空にしました。」). */
export const entryNotes = (e) => (Array.isArray(e.notes) ? e.notes : []).filter(isObject).map((x) => {
  const field = nameWords(x.label, str(x.field) || words('acf.entry.field'));
  const why = sentence(x.message) || (Object.hasOwn(NOTE_WORDS, str(x.code)) ? NOTE_WORDS[x.code] : words('acf.entry.value-lost'));
  return words('acf.entry.note', { field, why });
});
