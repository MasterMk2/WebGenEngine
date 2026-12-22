// The section 「カスタムフィールド（ACF）」 of the screen of the migration plugin's zip (docs/design/
// wp-plugin-data.md §4, D3c), with the DOM: the post types offered as data types (those marked as
// holding people's details not chosen at first), each data type's fields (used or not, and their kind
// among their alternatives), the fields of the posts' and the pages' tables, what is not taken; before
// the WXR files are imported, the declaration saved (POST /api/types: a dry run, then with the hash
// read again); after, what was made. Every word read from the export is set as text (and through
// shownLabel or plainWords: acf-import-core.mjs). The work without the DOM is acf-import-core.mjs's.

import { h, text } from './admin-dom.mjs';
import {
  acfReports, acfSummary, archiveWords, chooseField, chooseKind, chooseTable, chooseType, counted, entryNotes, entryWords, factWords, fieldRows, kindWords, limitLines,
  markLines, movesWords, nameWords, otherLines, savedWhy, saveTypes, sectionName, sentence, sentences, tableRows, typeLines, typesThere,
} from './acf-import-core.mjs';
import { call } from './session.mjs';
import { words } from './words.mjs';

// What the section says of when and how its things are made (the words checked by the tests: wording.md).
export const SECTION_HINT = words('acf.check.about');
// The same for a site without ACF (wp-plugin-data.md §10.5): its post types registered for the public.
export const SECTION_HINT_NO_ACF = words('acf.check.about-no-acf');

/** The site's data types (GET /api/types), read before the section is drawn (and again before they are saved: saveTypes). */
export const readTypes = async () => typesThere(await call('/types'));

/**
 * The section's nodes at the check. `state`: { acf, noAcf (acfSource's: a site without ACF, §10.5),
 * summaries, site, choices, plan, facts (what the second check said: acfReports, or null), factsWhy,
 * tooLarge }. `change(choices)`: the screen plans again and draws the section again (the focus kept on
 * the control changed).
 */
export function checkNodes(state, change) {
  const { plan, site, facts } = state;
  const out = [text('h4', 'wpi-sub', sectionName(state.noAcf))];
  out.push(text('p', 'posts-hint', acfSummary(plan, site, state.acf, state.noAcf)));
  out.push(text('p', 'posts-hint', state.noAcf === true ? SECTION_HINT_NO_ACF : SECTION_HINT));
  if (!site.ok) out.push(text('p', 'posts-status warn', facts?.refused?.message ? sentence(facts.refused.message) : site.why));
  else if (facts?.refused?.message) out.push(text('p', 'posts-status warn', sentence(facts.refused.message)));
  if (state.factsWhy) out.push(text('p', 'posts-status warn', words('acf.check.not-counted', { why: state.factsWhy })));
  for (const l of limitLines(plan)) out.push(text('p', 'posts-status warn', sentence(l)));
  const tooLarge = state.tooLarge.join(words('acf.names.separator'));
  if (state.tooLarge.length > 0) out.push(text('p', 'posts-status error', state.noAcf === true ? words('acf.check.too-large-types', { files: tooLarge }) : words('acf.check.too-large', { files: tooLarge })));
  const making = site.ok && site.existing === null && plan.types.some((t) => t.use && !t.kept);
  if (making && facts?.dataPages) out.push(dataPagesNodes(facts.dataPages, 'check', state));
  // The second check failed: whether a first declaration would close pages is known when it is saved.
  else if (making && facts === null) out.push(text('p', 'posts-status warn', words('acf.pages.unknown')));
  out.push(typesNodes(state, change));
  for (const dest of ['post', 'page']) {
    if (plan.posts[dest].fields.length > 0) out.push(tableNodes(state, dest, change));
  }
  const others = otherLines(plan);
  if (others.length > 0) {
    out.push(h('details', { class: 'wpi-more', id: 'acf-others' }, text('summary', '', words('acf.check.others', { count: others.length })),
      h('ul', { class: 'wpi-notes' }, others.map((r) => text('li', r.level === 'warn' ? 'problem' : '', sentence(r.text))))));
  }
  return out;
}

const pageLine = (page, id) => words('acf.pages.line', { page, id });

/**
 * The pages a first declaration closes (data.md §7): their number, and up to 20 of them. `when`:
 * 'check' (with the check box the declaration is saved by: the review of D3c, low-1), 'done' (saved),
 * 'kept' (not saved for them).
 */
function dataPagesNodes(dp, when, state = null) {
  const lead = {
    check: words('acf.pages.check', { count: dp.count }),
    done: words('acf.pages.done', { count: dp.count }),
    kept: words('acf.pages.kept', { count: dp.count }),
  }[when];
  const box = when === 'check'
    ? h('label', { class: 'wpi-confirm acf-close-ok', for: 'acf-close-ok' },
      h('input', { type: 'checkbox', id: 'acf-close-ok', checked: state?.closeOk === true, onchange: (e) => { state.closeOk = e.target.checked; } }),
      text('span', '', words('acf.pages.confirm')))
    : null;
  return h('div', { class: 'acf-data-pages' }, text('p', when === 'done' ? 'posts-status warn' : 'posts-status error', lead),
    h('ul', { class: 'wpi-notes' }, dp.pages.map((p) => text('li', '', pageLine(nameWords(p.title, words('acf.names.no-title')), sentence(p.id))))),
    dp.count > dp.pages.length ? text('p', 'wpi-detail', words('acf.pages.more', { count: dp.count - dp.pages.length })) : null, box);
}

/** The post types offered as data types: a check box each; under one chosen, its fields. */
function typesNodes(state, change) {
  const { plan, site, facts, choices } = state;
  const box = h('fieldset', { class: 'wpi-part acf-types' }, h('legend', { text: words('acf.types.legend') }));
  if (plan.candidates.length === 0) {
    box.append(text('p', 'posts-hint', words('acf.types.none')));
    return box;
  }
  box.append(text('p', 'posts-hint', words('acf.types.about')));
  plan.candidates.forEach((cand, i) => {
    const id = `acf-type-${i}`;
    const type = plan.types.find((t) => t.cpt === cand.type) ?? null;
    const input = h('input', {
      type: 'checkbox', id, checked: cand.selected && site.ok, disabled: !site.ok, 'data-acf-type': String(i), 'aria-describedby': `${id}-why`,
      onchange: (e) => change(chooseType(choices, cand.type, e.target.checked), id),
    });
    const lines = [];
    for (const m of markLines(cand)) lines.push(text('p', 'posts-status warn', sentence(m)));
    const fact = facts?.types.get(cand.type);
    const about = [];
    const moves = movesWords(state.summaries.find((s) => s.type === cand.type));
    const groups = cand.groups.map((g) => words('acf.names.quoted', { text: nameWords(g) })).join(words('acf.names.separator'));
    about.push(state.noAcf === true ? words('acf.types.moves', { what: moves }) : cand.groups.length > 0 ? words('acf.types.groups', { groups }) : cand.acf ? words('acf.types.by-acf') : words('acf.types.no-groups', { what: moves }));
    if (fact) about.push(factWords(fact));
    if (type?.use && type.kept) about.push(words('acf.types.adds-to', { label: nameWords(type.label), id: type.id }));
    else if (type?.use) about.push(words('acf.types.new-id', { id: type.id }));
    if (type?.use && fact?.archive) about.push(archiveWords(fact.archive));
    else if (type?.use && type.archive) about.push(words('acf.types.list-page', { address: sentence(type.archive.path) }));
    lines.push(h('p', { class: 'wpi-detail', id: `${id}-why` }, sentences(about)));
    // What a limit undid (past 30 fields, past 20 types) or changed (its id taken), said by its check box.
    for (const l of typeLines(plan, cand.type)) lines.push(text('p', 'posts-status warn', sentence(l)));
    const row = h('div', { class: 'cti-take acf-type' },
      h('label', { class: 'wpi-confirm', for: id }, input, text('span', '', words('acf.types.option', { label: nameWords(cand.label), type: sentence(cand.type), count: counted(cand.count) }))), ...lines);
    if (type?.use) row.append(fieldsNodes(state, type, i, change));
    box.append(row);
  });
  return box;
}

/** A data type's fields: used or not (the title always), and the kind among its alternatives. */
function fieldsNodes(state, type, i, change) {
  const rows = fieldRows(type, state.plan.report);
  const used = rows.filter((r) => r.use).length;
  const body = h('tbody', {});
  rows.forEach((r, j) => {
    const fid = `acf-field-${i}-${j}`;
    const use = h('input', {
      type: 'checkbox', id: fid, checked: r.use, disabled: r.locked, 'aria-label': words('acf.fields.use-label', { field: nameWords(r.label) }),
      onchange: (e) => change(chooseField(state.choices, type.cpt, r.key, e.target.checked), fid),
    });
    let kind = text('span', '', kindWords(r.kind));
    if (r.kinds.length > 1) {
      const kid = `acf-kind-${i}-${j}`;
      kind = h('select', { id: kid, 'aria-label': words('acf.fields.kind-label', { field: nameWords(r.label) }), onchange: (e) => change(chooseKind(state.choices, type.cpt, r.key, e.target.value), kid) },
        r.kinds.map((k) => h('option', { value: k, selected: k === r.kind, text: kindWords(k) })));
    }
    body.append(h('tr', {},
      h('td', { 'data-label': words('acf.fields.use') }, h('label', { class: 'acf-use' }, use)),
      h('td', { 'data-label': words('acf.fields.from'), text: nameWords(r.label) }),
      h('td', { 'data-label': words('acf.fields.kind') }, kind),
      h('td', { 'data-label': words('acf.fields.notes'), text: r.locked ? words('acf.fields.locked') : sentences(r.notes.map(sentence)) })));
  });
  const did = `acf-fields-${i}`;
  return h('details', { class: 'wpi-more acf-fields', id: did, open: state.open.has(did), ontoggle: (e) => (e.target.open ? state.open.add(did) : state.open.delete(did)) },
    text('summary', '', words('acf.fields.summary', { count: rows.length, used })),
    h('div', { class: 'wpi-scroll' }, h('table', { class: 'wpi-table acf-field-table' },
      h('thead', {}, h('tr', {}, ...[words('acf.fields.use'), words('acf.fields.from'), words('acf.fields.kind'), words('acf.fields.notes')].map((t) => h('th', { scope: 'col', text: t })))), body)));
}

/** The fields of the posts' (post) or the pages' (page) table: a check box each (the pictures listed, never in it). */
function tableNodes(state, dest, change) {
  const ofPosts = dest === 'post';
  const box = h('fieldset', { class: 'wpi-part acf-table' }, h('legend', { text: ofPosts ? words('acf.table.posts-legend') : words('acf.table.pages-legend') }));
  box.append(text('p', 'posts-hint', ofPosts
    ? words('acf.table.posts-about')
    : words('acf.table.pages-about')));
  tableRows(state.plan.posts[dest], state.plan.report).forEach((r, j) => {
    const id = `acf-table-${dest}-${j}`;
    const input = h('input', {
      type: 'checkbox', id, checked: r.use, disabled: r.picture, 'data-acf-table': dest, 'aria-describedby': `${id}-why`,
      onchange: (e) => change(chooseTable(state.choices, dest, r.key, e.target.checked), id),
    });
    const note = sentences([r.group ? words('acf.table.group', { group: nameWords(r.group) }) : '', r.picture ? words('acf.table.picture') : '', ...r.notes.map(sentence)]);
    box.append(h('div', { class: 'cti-take' }, h('label', { class: 'wpi-confirm', for: id }, input, text('span', '', words('acf.names.quoted', { text: nameWords(r.label) }))), h('p', { class: 'wpi-detail', id: `${id}-why`, text: note })));
  });
  return box;
}

/** A picture of an item, not taken in: its address and the field it was in. */
const imageLine = (address, field) => words('acf.done.image', { address, field });

/** Before the WXR files: the new data types saved (acf-import-core.mjs saveTypes). */
export const beforeImport = (state) => saveTypes(state, call);

/** What was done, for the result: the types saved, the data made of each, the tables, the items' notes. `noAcf`: the section's (its name). */
export function resultNodes(done, reports, noAcf = false) {
  const out = [text('h3', 'wpi-sub', sectionName(noAcf))];
  const all = acfReports(reports);
  const lines = [];
  const added = done.added.map((l) => words('acf.names.quoted', { text: nameWords(l) })).join(words('acf.names.run-separator'));
  if (done.added.length > 0) lines.push(text('li', '', words('acf.done.saved', { types: added })));
  // (Not saved for the pages of data- ids it would close: said with them, under the list.)
  if (done.why && !done.dataPages) lines.push(h('li', { class: 'problem', text: savedWhy(done.why) }));
  if (all.refused?.message) lines.push(h('li', { class: 'problem', text: sentence(all.refused.message) }));
  for (const [, t] of all.types) {
    if (t.state === 'refused') {
      lines.push(h('li', { class: 'problem', text: words('acf.entry.why', { entry: nameWords(t.label), why: sentence(t.message) }) }));
      continue;
    }
    const more = [];
    if (t.exists > 0) more.push(words('acf.done.exists', { count: counted(t.exists) }));
    if (t.skip > 0) more.push(words('acf.done.skip', { count: counted(t.skip) }));
    const label = nameWords(t.label);
    lines.push(text('li', '', sentences([words('acf.done.made', { type: label, count: counted(t.create), more: more.join('') }), archiveWords(t.archive, true)])));
  }
  if (all.counts.tables > 0) lines.push(text('li', '', words('acf.done.tables', { count: counted(all.counts.tables) })));
  if (lines.length === 0) lines.push(text('li', '', words('acf.done.nothing')));
  out.push(h('ul', { class: 'wpi-summary' }, lines));
  if (done.dataPages) out.push(dataPagesNodes(done.dataPages, done.why ? 'kept' : 'done'));
  const noted = all.entries.filter((e) => e.action !== 'create' || (Array.isArray(e.notes) && e.notes.length > 0) || (Array.isArray(e.images) && e.images.length > 0));
  if (noted.length > 0) {
    out.push(h('details', { class: 'wpi-more' }, text('summary', '', all.entriesTrimmed ? words('acf.done.noted-some', { count: noted.length }) : words('acf.done.noted', { count: noted.length })),
      h('ul', { class: 'wpi-notes' }, noted.map((e) => h('li', {}, text('span', '', entryWords(e)),
        h('ul', {}, [...entryNotes(e).map((l) => text('li', '', l)), ...(Array.isArray(e.images) ? e.images : []).map((img) => text('li', '', imageLine(sentence(img?.url) || words('acf.done.no-address'), nameWords(img?.near, words('acf.entry.field')))))]))))));
  }
  const links = [];
  if (done.added.length > 0 || [...all.types.values()].some((t) => t.create > 0)) links.push(h('a', { class: 'link', href: 'types.html', text: words('acf.done.open-types') }));
  for (const [, t] of all.types) {
    if (t.archive?.state === 'create' && t.archive.id) links.push(h('a', { class: 'link', href: `index.html#p=${encodeURIComponent(t.archive.id)}`, text: words('acf.done.open-list', { type: nameWords(t.label) }) }));
  }
  if (links.length > 0) out.push(h('div', { class: 'wpi-actions wpi-open' }, links));
  return out;
}
