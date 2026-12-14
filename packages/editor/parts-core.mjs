// The site's own parts (共通パーツ) in the editor and the list of pages (nocode-plugins.md §3): what
// the screens decide, apart from the DOM so that node can test it. A part is kept as the page
// part-<name> (§2.6); a page names one with <Part name> and changes its slots with <Fill slot>
// (source-format.md §13).

import { nameFromWords } from './forms-core.mjs';
import { words } from './words.mjs';

export const PART_PREFIX = 'part-';
/** Names a part people make may not take (Site::RESERVED_PARTS): the header's and footer's, the layouts'. */
export const RESERVED_PARTS = ['header', 'footer', 'post', 'posts', 'page', 'front'];
/** Nor the layouts' of the site's other languages (Site::isUserPart: page-en, front-en for each of Site::LANG_NAMES). */
const RESERVED_LANG_LAYOUTS = ['ja', 'en'].flatMap((lang) => [`page-${lang}`, `front-${lang}`]);
/** The longest name the source takes (source-format.mjs MAX_IDENT), and its shape. */
export const NAME_MAX = 32;
const IDENT = /^[a-z][a-z0-9]*(-[a-z0-9]+)*$/;
/** A part's name to show: one line of 40 characters at most (Api::MAX_PART_LABEL). */
export const LABEL_MAX = 40;

/** The parts that may be a slot (§8 の 4 A), and what the screens call each. */
export const SLOT_TYPES = ['Heading', 'Text', 'Button', 'Image'];
export const SLOT_WORDS = { Heading: words('parts.slot.heading'), Text: words('parts.slot.text'), Button: words('parts.slot.button'), Image: words('parts.slot.image') };

/** Whether $id is a part people make: part-<name>, not one of the reserved names nor header-…/footer-…. */
export function isUserPartId(id) {
  if (typeof id !== 'string' || !id.startsWith(PART_PREFIX)) return false;
  const name = id.slice(PART_PREFIX.length);
  return name.length <= NAME_MAX && IDENT.test(name) && !RESERVED_PARTS.includes(name) && !RESERVED_LANG_LAYOUTS.includes(name) && !name.startsWith('header-') && !name.startsWith('footer-');
}

export const partIdOf = (name) => `${PART_PREFIX}${name}`;
export const partNameOf = (id) => id.slice(PART_PREFIX.length);

/**
 * Whether the screens offer making parts: a site served on its own (ping's "account", as a contact
 * form's way is told, forms.md §3), where the server keeps them; or a site that has parts already
 * (the list's "userParts"). Behind a front, a source with a Part is refused (nocode-plugins.md §8 の 14).
 */
export function partsOffered(ping, listed = null) {
  if (Array.isArray(listed?.userParts) && listed.userParts.length > 0) return true;
  if (Array.isArray(listed?.pluginParts) && listed.pluginParts.length > 0) return true;
  return ping?.wge === 1 && ping.ok === true && ping.site === true && ping.account != null;
}

/**
 * The parts of the plugins that are on, from GET …/api/pages "pluginParts" (nocode-plugins.md §4.5):
 * by name, as userPartsFrom gives the site's (published, with their definitions), each with the
 * plugin it is of; never opened to be edited (no id).
 */
export function pluginPartsFrom(listed) {
  const out = new Map();
  for (const p of Array.isArray(listed?.pluginParts) ? listed.pluginParts : []) {
    if (!p || typeof p.name !== 'string' || !isUserPartId(partIdOf(p.name)) || typeof p.source !== 'string') continue;
    out.set(p.name, {
      id: null,
      name: p.name,
      label: typeof p.label === 'string' && p.label !== '' ? p.label : p.name,
      slots: Array.isArray(p.slots) ? p.slots.filter((s) => s && typeof s.name === 'string' && typeof s.label === 'string') : [],
      published: true,
      source: p.source,
      uses: Number.isInteger(p.uses) ? p.uses : 0,
      usesLive: Number.isInteger(p.usesLive) ? p.usesLive : 0,
      plugin: { id: String(p.plugin?.id ?? ''), name: String(p.plugin?.name ?? p.plugin?.id ?? '') },
    });
  }
  return out;
}

/** The site's parts and the plugins' together, by name: the site's own where both have one. */
export function allPartsFrom(listed) {
  return new Map([...pluginPartsFrom(listed), ...userPartsFrom(listed)]);
}

/**
 * The parts people made, from GET …/api/pages: by name, each with its id, name to show, slots'
 * names, whether published, its published source, and how many pages use it (on the site too).
 *
 * @returns {Map<string, {id: string, name: string, label: string, slots: {name: string, label: string}[], published: boolean, source: string|null, uses: number, usesLive: number}>}
 */
export function userPartsFrom(listed) {
  const out = new Map();
  for (const p of Array.isArray(listed?.userParts) ? listed.userParts : []) {
    if (!p || !isUserPartId(p.id)) continue;
    const name = partNameOf(p.id);
    out.set(name, {
      id: p.id,
      name,
      label: typeof p.label === 'string' && p.label !== '' ? p.label : name,
      slots: Array.isArray(p.slots) ? p.slots.filter((s) => s && typeof s.name === 'string' && typeof s.label === 'string') : [],
      published: p.published === true,
      source: typeof p.source === 'string' ? p.source : null,
      uses: Number.isInteger(p.uses) ? p.uses : 0,
      usesLive: Number.isInteger(p.usesLive) ? p.usesLive : 0,
      // The slots' names it published once (nocode-plugins.md §3.5): never given to a new slot.
      usedSlots: Array.isArray(p.usedSlots) ? p.usedSlots.filter((s) => typeof s === 'string') : [],
    });
  }
  return out;
}

// ------------------------------------------------------------ slots

/**
 * The slots a definition marks, in the order of its source: [{name, type, path}], the path from the
 * definition's top (its children). $children is the definition's tree (JSON or as read).
 */
export function slotsOf(children) {
  const out = [];
  const walk = (list, prefix) => list.forEach((n, i) => {
    if (!n || n.type === 'text' || n.type === 'comment') return;
    const path = [...prefix, i];
    if (typeof n.props?.slot === 'string' && !out.some((s) => s.name === n.props.slot)) out.push({ name: n.props.slot, type: n.type, path });
    if (Array.isArray(n.children)) walk(n.children, path);
  });
  walk(Array.isArray(children) ? children : [], []);
  return out;
}

/** The words of a part of words (its text, marks left out), for a line that names it. */
export function wordsOf(node) {
  if (!node) return '';
  if (node.type === 'text') return node.value;
  return (node.children ?? []).map(wordsOf).join('');
}

/** The first $max characters of $words on one line, with "…" when cut. */
export function headOf(words, max = 24) {
  const one = String(words ?? '').replace(/\s+/g, ' ').trim();
  const chars = [...one];
  return chars.length > max ? `${chars.slice(0, max).join('')}…` : one;
}

/**
 * What in a block chosen to become a part may change on each page (§3.1): its headings, paragraphs,
 * buttons and pictures, in the order of the source (the block itself too), each with its path from
 * the block ([] for the block), its type and what it says now (a picture: its file's name).
 */
export function slotCandidates(node) {
  const out = [];
  const walk = (n, path) => {
    if (!n || n.type === 'text' || n.type === 'comment') return;
    if (SLOT_TYPES.includes(n.type)) {
      const now = n.type === 'Image' ? String(n.props?.src ?? '').split('/').pop() : wordsOf(n);
      out.push({ path, type: n.type, now: headOf(now) });
    }
    (n.children ?? []).forEach((c, i) => walk(c, [...path, i]));
  };
  walk(node, []);
  return out;
}

/** The names to show first for the candidates: 見出し, 文章…, numbered when one kind comes twice (見出し 2). */
export function slotLabels(candidates) {
  const seen = {};
  return candidates.map((c) => {
    seen[c.type] = (seen[c.type] ?? 0) + 1;
    return seen[c.type] === 1 ? SLOT_WORDS[c.type] : `${SLOT_WORDS[c.type]} ${seen[c.type]}`;
  });
}

// ------------------------------------------------------------ slots added and taken off on the part's page (v1's A6)

/** The English name a slot is written with in the source, by its kind (heading, text-2…). */
export const SLOT_IDS = { Heading: 'heading', Text: 'text', Button: 'button', Image: 'image' };

/** The slots a part may have: its names to show are kept with the part (the server's MAX_PART_SLOTS). */
export const SLOT_MAX = 50;

/**
 * The name a slot added to a $type block takes (heading, text-2…): none of $taken (lists of names). The
 * names a page may still fill are among them, not only the part's slots now: those of its published
 * version, of its names kept, and those the pages' Fills name that it has no more (the impact's
 * part-unused). A name a page fills, taken again by another block, would put that page's words there.
 */
export function slotNameFor(type, taken = []) {
  const busy = new Set();
  for (const list of taken) for (const name of list ?? []) if (typeof name === 'string') busy.add(name);
  return nameFor(SLOT_IDS[type] ?? 'item', busy, 'item');
}

/**
 * The names a slot added on the part's own page may not take: every slot marked in the source on the
 * screen ($children), in its draft last saved ($saved: the server's impact reads that one) and in its
 * published version ($published), its names kept ($kept: [{name}]), every name it published once
 * ($used: the list's usedSlots; a draft page may fill one, which the impact does not read: the review of
 * #224, low 1), and every slot the published pages' Fills name that the impact says ($impact: GET
 * …/impact's answer; null where there is none: a writer, a front before it). Trees as JSON (or as
 * read); a name marked twice counts too.
 */
export function slotNamesTaken({ children = [], saved = [], published = [], kept = [], used = [], impact = null } = {}) {
  const out = new Set();
  const walk = (list) => (Array.isArray(list) ? list : []).forEach((n) => {
    if (!n || n.type === 'text' || n.type === 'comment') return;
    if (typeof n.props?.slot === 'string') out.add(n.props.slot);
    walk(n.children);
  });
  walk(children);
  walk(saved);
  walk(published);
  for (const s of Array.isArray(kept) ? kept : []) if (typeof s?.name === 'string') out.add(s.name);
  for (const s of Array.isArray(used) ? used : []) if (typeof s === 'string') out.add(s);
  if (impact?.ok === true && Array.isArray(impact.unfit)) for (const u of impact.unfit) if (typeof u?.slot === 'string') out.add(u.slot);
  return out;
}

/**
 * The slots' names to show, for the slots of a definition ($slots, slotsOf): each the one kept for its
 * name ($kept: [{name, label}], the part's names), else its kind's word, numbered past those shown
 * already (文章, 文章 2), as the window that makes a part names them.
 */
export function slotMetaFrom(slots, kept = []) {
  const labelOf = new Map((Array.isArray(kept) ? kept : []).filter((s) => typeof s?.name === 'string' && typeof s?.label === 'string').map((s) => [s.name, s.label]));
  const used = new Set(slots.filter((s) => labelOf.has(s.name)).map((s) => labelOf.get(s.name)));
  return slots.map((s) => {
    if (labelOf.has(s.name)) return { name: s.name, label: labelOf.get(s.name) };
    const base = SLOT_WORDS[s.type] ?? s.name;
    let label = base;
    for (let n = 2; used.has(label); n++) label = `${base} ${n}`;
    used.add(label);
    return { name: s.name, label };
  });
}

/** How many blocks of a definition ($children) mark the slot $name (more than 1: the server refuses it, part-slot-twice). */
export function slotCount(children, name) {
  let n = 0;
  const walk = (list) => (Array.isArray(list) ? list : []).forEach((c) => {
    if (!c || c.type === 'text' || c.type === 'comment') return;
    if (c.props?.slot === name) n++;
    walk(c.children);
  });
  walk(children);
  return n;
}

// The n-th name of a base: base, base-2, base-3…, cut to fit NAME_MAX.
function numbered(base, n) {
  if (n === 1) return base;
  const tail = `-${n}`;
  return `${base.slice(0, NAME_MAX - tail.length).replace(/-+$/, '')}${tail}`;
}

/**
 * A name a source writes, made from words people read (their Latin letters and digits, as a form's
 * field's name, forms.md §2.1), not in $taken: "Staff card" → staff-card, then staff-card-2. Words with
 * none (Japanese: no reading of kanji here) give $fallback, $fallback-2… (an English word for what it
 * is: card, heading). A part's name (`part`) never takes a reserved one, nor header… or footer….
 */
export function nameFor(words, taken, fallback, { part = false } = {}) {
  const from = nameFromWords(words);
  let base = from !== null && IDENT.test(from) ? from : fallback;
  // header…, footer… (each language's) are the site's own: none of their numbers is a name either.
  if (part && /^(?:header|footer)(?:-|$)/.test(base)) base = fallback;
  const busy = (name) => taken.has(name) || (part && !isUserPartId(partIdOf(name)));
  for (let n = 1; ; n++) {
    const name = numbered(base, n);
    if (!busy(name)) return name;
  }
}

/** The English word a part made from a block is named with when its name has no Latin letters. */
export function blockWord(node) {
  if (node?.type === 'Stack') {
    const surface = node.props?.surface;
    return surface === 'card' || surface === 'accent' ? 'card' : surface === 'notice' ? 'notice' : 'group';
  }
  return { Section: 'section', Grid: 'grid', Heading: 'heading', Text: 'text', Button: 'button', Image: 'image', Table: 'table', Nav: 'menu', List: 'list', Quote: 'quote', Details: 'details', Embed: 'embed' }[node?.type] ?? 'block';
}

/** Whether $name is one a source writes (an ident of 32 characters at most). */
export const nameOk = (name) => typeof name === 'string' && name.length <= NAME_MAX && IDENT.test(name);

// What turns or hides the words around it (the server's Plugins::SPOOF and HIDDEN).
const TURNS = /[\u{0080}-\u{009F}\u{061C}\u{200E}\u{200F}\u{202A}-\u{202E}\u{2066}-\u{2069}\u{2028}\u{2029}\u{FFF9}-\u{FFFB}]/u;
const HIDES = /[\p{Cf}\u{FE00}-\u{FE0F}\u{E0100}-\u{E01EF}\u{180B}-\u{180D}\u{180F}\u{034F}\u{115F}\u{1160}\u{3164}\u{FFA0}\u{17B4}\u{17B5}]/u;

/**
 * A name to show, as the server holds it (Api::partLabelOk): one line, 1 to 40 characters, no control
 * characters, nothing that turns or hides the words around it, something to see (Plugins::wordsProblem;
 * the review of E3b, L-1). `kept`: the name the part has already, taken as it is (one made before).
 */
export const labelOk = (label, kept = null) => typeof label === 'string' && label.trim() !== '' && [...label].length <= LABEL_MAX && !/[\x00-\x1f\x7f]/.test(label)
  && (label === kept || (!TURNS.test(label) && !HIDES.test(label) && /[\p{L}\p{N}\p{P}\p{S}]/u.test(label.replace(/\u{2800}/gu, ''))));

/**
 * What a block may not be as a part, as the server says (nocode-plugins.md §2.4, Parts::definitionProblem),
 * read before anything is sent: a part in it, a form, a first heading; null when none. The words say
 * what to change.
 */
export function blockProblem(node) {
  let found = null;
  const walk = (n) => {
    if (found || !n || n.type === 'text' || n.type === 'comment') return;
    if (n.type === 'Part') found = { code: 'part-nested', words: words('parts.block.nested') };
    else if (['Form', 'Field', 'Submit'].includes(n.type)) found = { code: 'part-form', words: words('parts.block.form') };
    else if (n.type === 'Heading' && n.props?.level === '1') found = { code: 'part-heading1', words: words('parts.block.heading1') };
    (n.children ?? []).forEach(walk);
  };
  walk(node);
  return found;
}

/**
 * The definition made from a chosen block: a copy, the slot attribute put on each chosen part ($chosen:
 * [{path, name}], paths from the block) and taken off any other (a block copied from a part's own page).
 */
export function definitionFrom(node, chosen) {
  const copy = structuredClone(node);
  const strip = (n) => {
    if (!n || n.type === 'text' || n.type === 'comment') return;
    if (n.props && 'slot' in n.props) delete n.props.slot;
    (n.children ?? []).forEach(strip);
  };
  strip(copy);
  for (const { path, name } of chosen) {
    const target = path.reduce((n, i) => n.children[i], copy);
    target.props = { ...target.props, slot: name };
  }
  return copy;
}

/** The Part a page names a part with, and an empty Fill for each of its slots (§3.1: the source shows them). */
export function partNode(name, slots = []) {
  return { type: 'Part', props: { name }, children: slots.map((s) => ({ type: 'Fill', props: { slot: s.name }, children: [] })) };
}

/** Where the Fill of $slot is among a Part's children, or -1. */
export function fillIndex(part, slot) {
  return (part?.children ?? []).findIndex((c) => c.type === 'Fill' && c.props?.slot === slot);
}

/** Whether a Fill changes anything: words, or one of its attributes. An empty Fill leaves the slot as the part has it. */
export const fillUsed = (fill) => Boolean(fill) && ((fill.children ?? []).length > 0 || ['src', 'alt', 'href'].some((a) => typeof fill.props?.[a] === 'string'));

/**
 * What writing words in a slot of a Part does (§2.5: the words go in its Fill): nothing when they are
 * the words it shows now; "set" the Fill's words (with its index); "add" a Fill; "clear" the words of
 * its Fill, which then changes nothing else ("remove" it then). $now is what the slot shows (the Fill's
 * words, else the part's), $own the part's own words; the lists are compared as the source's JSON.
 */
export function slotWrite(part, slot, list, now, own) {
  const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
  if (same(list, now)) return { op: 'none' };
  const index = fillIndex(part, slot);
  const fill = index >= 0 ? part.children[index] : null;
  // Written back to the part's own words, or emptied: the Fill's words go and the Fill stays, empty
  // (as the Part was put in: the source keeps showing the slot), with any attribute it has.
  if (same(list, own) || list.length === 0) return fill ? { op: 'set', index, children: [] } : { op: 'none' };
  return fill ? { op: 'set', index, children: list } : { op: 'add', index: (part.children ?? []).length, children: list };
}

// ------------------------------------------------------------ the list and the refusals

/** A part's row in the list of pages (posts.html): its state (a plugin's: whose) and how many pages use it. */
export function partStateWords(part) {
  const state = part.plugin ? words('parts.state.plugin', { name: part.plugin.name }) : part.published ? words('parts.state.published') : words('parts.state.draft');
  if (part.uses === 0) return words('parts.state.unused', { state });
  return part.usesLive === part.uses ? words('parts.state.used', { state, count: part.uses }) : words('parts.state.used-live', { state, count: part.uses, live: part.usesLive });
}

/** The pages a refusal (409 part-in-use) names, as one line: 「A」「B」ほか 2 ページ. */
export function pagesWords(pages, max = 3) {
  const titles = (Array.isArray(pages) ? pages : []).map((p) => words('parts.pages.quoted', { title: p.title || p.id }));
  const separator = words('parts.pages.separator');
  return titles.length > max ? words('parts.pages.more', { list: titles.slice(0, max).join(separator), count: titles.length - max }) : titles.join(separator);
}

/** Why a part was not deleted or taken off the site (409 part-in-use), and what to do. */
export function inUseWords(label, pages, doing) {
  const where = pagesWords(pages);
  return doing === 'delete'
    ? words('parts.in-use.delete', { label, pages: where })
    : words('parts.in-use.unpublish', { label, pages: where });
}

/** What publishing a part does to the site, said before it is published (§2.6); null when no page on the site uses it. */
export function publishImpactWords(label, usesLive) {
  if (!Number.isInteger(usesLive) || usesLive <= 0) return null;
  return words('parts.publish.impact', { label, count: usesLive });
}

/**
 * The published pages their parts do not go into as written, from GET …/api/pages "partProblems"
 * (nocode-plugins.md §2.5, v1's A8): [{id, title, code ("kept" or "part-fill"), reason, part, slot}],
 * only those of a page's id and a part's name, in the order given. And those whose list names a
 * plugin's display that cannot be used (display-templates.md §3): {id, title, code "display-missing",
 * display (its name)}, the list written without it.
 */
export function partProblemsFrom(listed) {
  const page = (p) => p && /^[a-z0-9][a-z0-9-]{0,63}$/.test(p.id);
  return (Array.isArray(listed?.partProblems) ? listed.partProblems : []).filter((p) => page(p) && ((['kept', 'part-fill'].includes(p.code) && typeof p.part === 'string')
    || (p.code === 'display-missing' && typeof p.display === 'string' && /^[a-z][a-z0-9-]{0,31}$/.test(p.display)))).map((p) => ({
    id: p.id,
    title: typeof p.title === 'string' ? p.title : '',
    code: p.code,
    reason: typeof p.reason === 'string' ? p.reason : null,
    part: typeof p.part === 'string' ? p.part : null,
    slot: typeof p.slot === 'string' ? p.slot : null,
    ...(p.code === 'display-missing' ? { display: p.display } : {}),
  }));
}

/** The words above the list of those pages: its parts', or its parts' and its lists' displays' when one is of a display. */
export function partProblemsHead(problems) {
  return problems.some((p) => p.code === 'display-missing')
    ? words('parts.problems.head-display')
    : words('parts.problems.head');
}

/** What became of a page its part did not go into as written, in the list's words ($labelOf names a part, $slotLabel a part's slot). */
export function partProblemWords(problem, labelOf = (name) => name, slotLabel = (part, slot) => slot) {
  // A list whose display cannot be used (the plugin off, the type or its fields not as it takes them).
  if (problem.code === 'display-missing') return words('parts.problem.display-missing', { display: problem.display });
  const part = labelOf(problem.part);
  if (problem.code === 'part-fill') return words('parts.problem.fill', { part, slot: slotLabel(problem.part, problem.slot) });
  if (problem.reason === 'part-too-large') return words('parts.problem.too-large', { part });
  return problem.reason === 'part-missing' ? words('parts.problem.missing', { part }) : words('parts.problem.kept', { part });
}

/** The Fills listed before a part is published, at most (the rest counted). */
const UNFIT_SHOWN = 5;

/**
 * What publishing a part does to the site, said before it is published (§2.6, v1's A7), from GET
 * …/<part>/impact: the pages on the site that use it, by name (the first few, and how many more),
 * and those whose Fills would not fit it as it is now (a slot gone: not shown; content its slot no
 * longer takes: the part's own shown; the page not written at all: it stays as it was). $slotLabel
 * names a slot by its name (the part's slots before and after). Null when no page on the site uses it.
 */
export function partImpactWords(label, impact, slotLabel = (name) => name) {
  const pages = Array.isArray(impact?.pages) ? impact.pages : [];
  if (pages.length === 0) return null;
  const head = words('parts.impact.head', { label, count: pages.length, pages: pagesWords(pages) });
  const unfit = (Array.isArray(impact?.unfit) ? impact.unfit : []).filter((u) => u && ['part-unused', 'part-fill', 'kept'].includes(u.code));
  if (unfit.length === 0) return words('parts.impact.ask', { head });
  const line = (u) => {
    const page = u.title || u.id;
    if (u.code === 'part-unused') return words('parts.impact.unused', { page, slot: slotLabel(u.slot) });
    if (u.code === 'part-fill') return words('parts.impact.fill', { page, slot: slotLabel(u.slot) });
    return u.reason === 'part-too-large' ? words('parts.impact.too-large', { page }) : words('parts.impact.kept', { page });
  };
  const more = unfit.length > UNFIT_SHOWN ? [words('parts.impact.more', { count: unfit.length - UNFIT_SHOWN }), ''].join('\n') : '';
  return words('parts.impact.unfit', { head, lines: unfit.slice(0, UNFIT_SHOWN).map(line).join('\n'), more });
}

/** The words of a refusal of a page's publish because of its parts (§2.5), with the part's name to show. */
export function partRefusalWords(res, labelOf = (name) => name) {
  const label = typeof res?.part === 'string' ? labelOf(res.part) : '';
  switch (res?.reason) {
    case 'part-missing': return words('parts.refusal.missing', { label });
    case 'part-unpublished': return words('parts.refusal.unpublished', { label });
    case 'part-fill': return words('parts.refusal.fill', { label, slot: res.slot ?? '' });
    case 'part-too-large': return words('parts.refusal.too-large', { label });
    case 'part-slot': return words('parts.refusal.slot');
    default: return null;
  }
}
