// The editions' own screen (docs/design/editions.md §6, §8; docs/design/workflow.md): what it reads
// and sends, apart from the page, so the tests run it without a browser. The editions' ways are the
// server's own (/api/editions), never an edition's: the screen, opened under /e/<id>/editor/, reaches
// them at the server's root. Making one (§8.3), then managing them (§8.4): an edition's settings,
// taking one being prepared off, the switch with its look first, taking the last switch back, and
// what happened when an answer did not come (§6: the list read again). How each is shown (§8.6):
// public, noindex or private (a live one private is stopped), what changing it does, the front's way
// in to show a private one to members, and what is left where one was served.

import { FOLDER, STATE_WORDS, editable, serverRoot } from './edition-core.mjs';
import { endSentence, words } from './words.mjs';

// serverRoot: where the server's own ways are, from the editor's page (edition-core.mjs, which the
// edition's menu in the toolbar reads too).
export { editable, serverRoot };

const ID = /^[a-z0-9][a-z0-9-]{0,31}$/;
const MAX_LABEL = 60;
/** What a copy may take besides the things (EditionCopy::WHAT), as the screen names them. */
export const WHAT = ['pages', 'parts', 'look', 'design'];

/** Sentences one after another as the language puts them, those not said left out (admin-english.md §25). */
export const sentences = (...list) => list.filter(Boolean).join(words('common.sentence.separator'));
/** Names as a list; $more: with others not named. */
export const listOf = (list, more = false) => (more ? words('editions.list.more', { items: list.join(words('common.list.separator')) }) : list.join(words('common.list.separator')));
/** A name in the language's quotes, inside a sentence ("" for none). */
const quoted = (name) => (name ? words('editions.quoted.inline', { name }) : '');
/** An address, after what it is of ("" for none). */
export const addressOf = (url) => (url ? words('editions.address', { url }) : '');

/** The edition the page was opened in (/e/<id>/editor/…), or null. */
export function editionIn(pathname) {
  return /\/e\/([a-z0-9][a-z0-9-]{0,31})\/editor\/[^/]*$/.exec(pathname)?.[1] ?? null;
}

/**
 * The edition a page of one edition's files is about (theme.html, types.html; §8.5): the one its
 * address's #e=<id> names, else the one it was opened in (/e/<id>/editor/), or null.
 */
export function editionAbout(hash, pathname) {
  return /^#(?:.*&)?e=([a-z0-9][a-z0-9-]{0,31})(?:&|$)/.exec(hash ?? '')?.[1] ?? editionIn(pathname);
}

/** The address of a page of an edition's files from the editions' screen: beside it, the edition named after # (its own editor may not be served). */
export const editionPageHref = (page, id) => `${page}.html#e=${id}`;

/** The editions of GET /api/editions, those in the form the server writes; null when it is not that answer. */
export function readEditions(data) {
  if (data?.wge !== 1 || data.ok !== true || !Array.isArray(data.editions)) return null;
  return data.editions.filter((e) => e && typeof e.id === 'string' && ID.test(e.id) && typeof e.label === 'string' && Object.hasOwn(STATE_WORDS, e.state)).map((e) => ({
    id: e.id,
    label: e.label,
    state: e.state,
    url: typeof e.url === 'string' && /^https?:\/\//.test(e.url) ? e.url : null,
    createdAt: Number.isInteger(e.createdAt) ? e.createdAt : null,
    switchedAt: Number.isInteger(e.switchedAt) ? e.switchedAt : null,
    archivePath: typeof e.archivePath === 'string' ? e.archivePath : null,
    // How it is shown (§5.1); a server before it says nothing: its state's own.
    visibility: VISIBILITIES.includes(e.visibility) ? e.visibility : OWN_VISIBILITY[e.state],
    leftPublic: Number.isInteger(e.leftPublic) && e.leftPublic > 0 ? e.leftPublic : 0,
    foreign: Number.isInteger(e.foreign) && e.foreign > 0 ? e.foreign : 0,
    // Kept in its own folder (editions.md §14.2): said only then, so the list is as before without.
    ...(typeof e.folder === 'string' && FOLDER.test(e.folder) ? { folder: e.folder } : {}),
    // A private one on a server on its own (standalone-editions.md §3): where whoever is signed in sees it.
    ...(typeof e.viewUrl === 'string' && /^https?:\/\//.test(e.viewUrl) ? { viewUrl: e.viewUrl } : {}),
    // What tells it from any other (edition-rename.md §3.4), sent back with the writes of it: a server on its own's.
    ...(typeof e.key === 'string' && /^[0-9]{1,16}-[0-9a-f]{12}$/.test(e.key) ? { key: e.key } : {}),
    // Its old ids still sent on to it (edition-rename.md §3.3): said only where there are any.
    ...(Array.isArray(e.renamedFrom) && e.renamedFrom.some((old) => typeof old === 'string' && ID.test(old)) ? { renamedFrom: e.renamedFrom.filter((old) => typeof old === 'string' && ID.test(old)) } : {}),
    // And the old public folders still sending on to its folder (edition-rename.md §4.3), likewise.
    ...(Array.isArray(e.folderRenamedFrom) && e.folderRenamedFrom.some((old) => typeof old === 'string' && ARCHIVE.test(old)) ? { folderRenamedFrom: e.folderRenamedFrom.filter((old) => typeof old === 'string' && ARCHIVE.test(old)) } : {}),
  }));
}

/** Where an edition kept in its own folder is seen: its address, else the folder in the site. */
const folderPlace = (e) => (e.url ?? words('editions.state.site-folder', { folder: e.folder }));

/**
 * A line under an edition's name: its state in words, and where a past one is kept. `list` (readList):
 * on a server on its own one being prepared has no preview site (standalone-editions.md §2.2).
 */
export function stateLine(edition, list = null) {
  const v = edition.visibility ?? OWN_VISIBILITY[edition.state];
  // In its own folder (§14.12): where it is seen, and a past one there may be edited.
  if (edition.folder && edition.state !== 'preparing') {
    if (edition.state === 'past') {
      return v === 'private' ? words('editions.state.past-folder-private', { folder: edition.folder }) : words('editions.state.past-folder', { place: folderPlace(edition) });
    }
    if (v === 'private') return words('editions.state.live-folder-stopped', { folder: edition.folder });
    return words(v === 'noindex' ? 'editions.state.live-folder-noindex' : 'editions.state.live-folder', { place: folderPlace(edition) });
  }
  if (edition.state === 'past' && edition.archivePath) {
    return words(v === 'private' ? 'editions.state.past-private' : 'editions.state.past-kept', { folder: edition.archivePath });
  }
  if (edition.state === 'preparing') {
    if (v === 'private') return words('editions.state.preparing-private');
    if (list?.standalone === true) return words('editions.state.preparing-alone');
    if (v === 'public') return words('editions.state.preparing-public');
    return words('editions.state.preparing-noindex');
  }
  if (edition.state === 'live' && v === 'private') return words('editions.state.live-stopped');
  if (edition.state === 'live' && v === 'noindex') return words('editions.state.live-noindex');
  return STATE_WORDS[edition.state];
}

/** What is wrong with the name tag and the id typed, field by field (null: nothing), as the server checks them. */
export function checkNew(label, id, taken = []) {
  const out = { label: null, id: null };
  const tag = label.trim();
  if (tag === '') out.label = words('editions.check.label-empty');
  else if ([...tag].length > MAX_LABEL || /[\u0000-\u001f\u007f]/.test(tag)) out.label = words('editions.check.label-long', { max: MAX_LABEL });
  if (id === '') out.id = words('editions.check.id-empty');
  else if (!ID.test(id)) out.id = words('editions.check.id-form');
  else if (taken.includes(id)) out.id = words('editions.check.id-taken');
  return out;
}

/**
 * The body of POST /api/editions for the way chosen: "copy" (写して作る, what to copy as chosen),
 * "look" (見た目だけ写す: the theme, the types and the plugins, as filesFrom always did) or
 * "blank" (白紙から). $dryRun asks what a copy would take, and needs no name tag nor id.
 */
export function createBody({ way, label = '', id = '', from = '', what = {}, entries = [], first = null }, dryRun = false) {
  const body = dryRun ? {} : { id, label: label.trim() };
  // The first time on a server on its own, the site as it is named too (standalone-editions.md §2.3).
  if (first !== null) body.first = { id: first.id, label: first.label.trim() };
  if (way === 'copy') {
    body.copy = { from };
    for (const key of WHAT) body.copy[key] = what[key] !== false;
    body.copy.entries = body.copy.look ? [...entries] : [];
  } else if (way === 'look' && from !== '') {
    body.filesFrom = from;
  }
  if (dryRun) body.dryRun = true;
  return body;
}

/** The plan of a copy (the answer's plan or copied), in the form the server writes; null when not. */
export function readPlan(plan) {
  if (plan === null || typeof plan !== 'object' || !Number.isInteger(plan.pages) || !Array.isArray(plan.entries)) return null;
  return plan;
}

/**
 * What a copy will take, in lines for the screen: what is copied, then what it leaves and what to
 * do after. All copies are drafts; the blog's posts stay one blog across the years.
 */
export function planLines(plan) {
  const lines = [];
  const took = [];
  if (plan.pages > 0) took.push(plan.translations > 0 ? words('editions.plan.pages-translated', { count: plan.pages, translations: plan.translations }) : words('editions.plan.pages', { count: plan.pages }));
  if (plan.parts > 0) took.push(words('editions.plan.parts', { count: plan.parts }));
  for (const e of plan.entries) if (e.copied && e.items > 0) took.push(words('editions.plan.entries', { label: e.label, count: e.items }));
  if (plan.media > 0) took.push(words('editions.plan.images', { count: plan.media }));
  if (Array.isArray(plan.look) && plan.look.length > 0) took.push(words('editions.plan.look'));
  if (plan.design === true) took.push(words('editions.plan.fonts'));
  lines.push({ kind: 'took', text: took.length === 0 ? words('editions.plan.took-none') : words('editions.plan.took', { items: took.join(words('editions.separator')) }) });
  if (plan.posts > 0) lines.push({ kind: 'note', text: words('editions.plan.posts', { count: plan.posts }) });
  if (Array.isArray(plan.plugins) && plan.plugins.length > 0) {
    const plugins = plan.plugins.map((p) => words('editions.quoted', { name: p.name })).join(words('editions.quoted.separator'));
    lines.push({ kind: 'todo', text: words('editions.plan.plugins', { plugins }) });
  }
  const skipped = Array.isArray(plan.skipped) ? plan.skipped.length : 0;
  if (skipped > 0) lines.push({ kind: 'note', text: words('editions.plan.skipped', { count: skipped }) });
  if (plan.mediaMissing > 0) lines.push({ kind: 'note', text: words('editions.plan.media-missing', { count: plan.mediaMissing }) });
  if (plan.links?.count > 0) {
    const sample = plan.links.sample.map((l) => l.to).filter((to) => to.startsWith('/')).slice(0, 3);
    lines.push({ kind: 'note', text: sample.length > 0 ? words('editions.plan.links-sample', { count: plan.links.count, sample: listOf(sample) }) : words('editions.plan.links', { count: plan.links.count }) });
  }
  return lines;
}

/** Why the server refused, in the screen's words, and which field it is about (null: the form). */
export function refusal(res) {
  const field = (f, text) => ({ field: f, text });
  switch (res?.reason) {
    case 'edition-exists': return field('id', words('editions.check.id-taken'));
    case 'edition-id': return field('id', words('editions.check.id-form-short'));
    case 'edition-label': return field('label', words('editions.check.label-long', { max: MAX_LABEL }));
    // The data folder of an edition renamed since keeps its first id's name (edition-rename.md §3.2).
    case 'edition-folder': return field('id', typeof res.by?.label === 'string' ? words('editions.create-refused.folder-by', { label: res.by.label }) : words('editions.create-refused.folder'));
    case 'edition-id-renamed': return field('id', typeof res.message === 'string' && res.message ? endSentence(res.message) : words('editions.create-refused.id-renamed'));
    case 'edition-unknown': return field('from', words('editions.create-refused.from-unknown'));
    case 'edition-copy': return field(res.key === 'copy.entries' ? 'entries' : null, typeof res.message === 'string' ? res.message : words('editions.create-refused.copy'));
    case 'copy-source': return field('from', words('editions.create-refused.copy-source'));
    // The one chosen to copy from has another id since this screen read the list (edition-rename.md §8.2).
    case 'edition-changed': return field('from', words('editions.create-refused.changed'));
    case 'busy':
    case 'edition-switching': return field(null, words('editions.create-refused.busy'));
    case 'forbidden': return field(null, words('editions.create-refused.forbidden'));
    case 'no-answer': return field(null, words('editions.create-refused.no-answer'));
    case 'storage': return field(null, words('editions.create-refused.storage'));
    default: return field(null, typeof res?.message === 'string' && res.message ? res.message : words('editions.create-refused.failed'));
  }
}

// ------------------------------------------------------------ answers, and those that did not come

/**
 * An answer as the screen reads it: the server's own (wge: 1), or a refusal in the same form. No
 * answer ("no-answer": the change may still have been made, since the server runs its writes to the
 * end, editions.md §6): the connection failed (status 0), a front stopped waiting or could not reach
 * the server (502, 503, 504, whatever its body), a server's error without its own answer, or a body
 * that could not be read (a connection cut on its way). A front's
 * refusal not in the server's form: 403 "forbidden", else "blocked" (the front does not pass the way).
 */
export function answerOf(status, data) {
  if (status === 0 || status === 502 || status === 503 || status === 504) return { ok: false, reason: 'no-answer' };
  if (data !== null && typeof data === 'object' && data.wge === 1) return data;
  // A server's error without its own answer, or a body cut on its way (2xx): what was asked may be done.
  if (status >= 500 || (status >= 200 && status < 300)) return { ok: false, reason: 'no-answer' };
  return { ok: false, reason: status === 403 ? 'forbidden' : 'blocked' };
}

/**
 * GET /api/editions as read again when an answer did not come (editions.md §6): the editions, whether
 * a switch (or another write holding the server's lock) runs, and the last switch. Null when it is
 * not that answer.
 */
export function readList(data) {
  const editions = readEditions(data);
  if (editions === null) return null;
  const l = data.lastSwitch;
  const lastSwitch = l !== null && typeof l === 'object' && Number.isInteger(l.n) && typeof l.from === 'string' && typeof l.to === 'string'
    ? {
      n: l.n, from: l.from, to: l.to, archivePath: typeof l.archivePath === 'string' ? l.archivePath : '', at: Number.isInteger(l.at) ? l.at : null, undone: l.undone === true, undoneAt: Number.isInteger(l.undoneAt) ? l.undoneAt : null,
      // What it was (§14.14): a move to folders or a switch between folders, said only then (none: a switch at the root).
      ...(typeof l.kind === 'string' ? { kind: l.kind, folder: typeof l.folder === 'string' && FOLDER.test(l.folder) ? l.folder : null } : {}),
    }
    : null;
  // The front's way in to view a private one (§8.6), or why there is none.
  const viewLink = typeof data.viewLink === 'string' && /^https?:\/\/[^\s"<>{}]*\{id\}[^\s"<>{}]*$/.test(data.viewLink) ? data.viewLink : null;
  const viewOff = ['origin-missing', 'link-missing', 'same-host'].includes(data.viewOff) ? data.viewOff : null;
  // A server on its own (standalone-editions.md §2.3): its first may be made here, and why there are none, if none may be.
  return { editions, switching: data.switching === true, lastSwitch, viewLink, viewOff, top: readTop(data.top), standalone: data.standalone === true,
    unavailable: typeof data.unavailable === 'string' && data.unavailable !== '' ? data.unavailable : null,
    // The site at the root before the ledger is made (§0.8), said apart from the editions (none yet).
    current: editions.length === 0 ? readCurrent(data.current) : null };
}

// ------------------------------------------------------------ the site at the root, before the ledger (standalone-editions.md §0.8)

/**
 * The site at the root as a server on its own says it while it keeps no ledger: the live first edition
 * it becomes when the next one is made (at the root, its address as it is), under the name it takes by
 * default (the year in the site's time zone). A row of the list, said to be provisional; null when the
 * answer says none (a front, MySQL, a server before it).
 */
export function readCurrent(c) {
  if (c === null || typeof c !== 'object' || typeof c.id !== 'string' || !ID.test(c.id) || typeof c.label !== 'string' || checkNew(c.label, c.id).label !== null) return null;
  return {
    id: c.id, label: c.label, state: 'live', url: typeof c.url === 'string' && /^https?:\/\//.test(c.url) ? c.url : null,
    createdAt: null, switchedAt: null, archivePath: null, visibility: 'public', leftPublic: 0, foreign: 0, provisional: true,
  };
}

/** The rows of the list: the editions, or before there are any, the site at the root (null: none). */
export const rowsOf = (editions, current) => (editions.length === 0 && current !== null ? [current] : editions);

/**
 * The site at the root's row under the name its fields hold ($first), the one it is made with, while
 * that name is right; else under the one the server said (null: none).
 */
export function shownCurrent(current, first) {
  if (current === null || first === null) return current;
  const named = firstProblems(first, '');
  return named.label === null && named.id === null ? { ...current, id: first.id, label: first.label.trim() } : current;
}

/**
 * What is wrong with the name of the site at the root the first time (null: nothing), field by field: as
 * checkNew, and its address name the next one's too. That happens early in a year (the year's default is
 * the one being made): said at the site at the root's field, which may be renamed (or the next one).
 */
export function firstProblems(first, newId) {
  const out = checkNew(first.label, first.id);
  if (out.id === null && newId !== '' && first.id === newId) out.id = words('editions.first.same-id');
  return out;
}

/**
 * The line above the site at the root's fields: under what name it becomes the live edition, while they
 * are folded ($first: what they hold); null (open, or a name not yet right): that alone.
 */
export function firstSummary(first) {
  const named = first === null ? null : firstProblems(first, '');
  if (named === null || named.label !== null || named.id !== null) return words('editions.first.summary');
  return words('editions.first.summary-named', { label: first.label.trim(), id: first.id });
}

/** What the row of the site at the root says under it, before the ledger. */
export const PROVISIONAL_NOTE = words('editions.first.provisional');

/**
 * The page at the site's top (editions.md §14.6) as the list says it: where it sends (id, and that
 * edition's address), whether it says the site is stopped, and whether it is as it was put ("ok"),
 * changed by hand ("changed") or not there ("missing"). Null where there is none (the root's way).
 */
export function readTop(t) {
  if (t === null || typeof t !== 'object' || typeof t.id !== 'string' || !ID.test(t.id)) return null;
  return {
    id: t.id,
    url: typeof t.url === 'string' && /^https?:\/\//.test(t.url) ? t.url : null,
    kind: t.kind === 'stopped' || t.stopped === true ? 'stopped' : 'redirect',
    state: ['ok', 'changed', 'missing'].includes(t.state) ? t.state : 'ok',
    // The site's top's own address, said only where the editions are at addresses of their own (§14.11.4).
    ...(typeof t.rootUrl === 'string' && /^https?:\/\//.test(t.rootUrl) ? { rootUrl: t.rootUrl } : {}),
  };
}

// ------------------------------------------------------------ editions in folders (§14)

/** Whether the live one is kept in its own folder (the site's top sends on to one). */
export const inFolders = (list) => list.editions.some((e) => e.state === 'live' && e.folder);

/** The folders another edition has, and the past ones' first folders at the root: not for $id (§14.2). */
export function foldersTaken(editions, id) {
  const out = new Set();
  for (const e of editions) {
    if (e.id === id) continue;
    if (e.folder) out.add(e.folder);
    if (e.state === 'past' && e.archivePath) out.add(e.archivePath.split('/')[0]);
  }
  return [...out];
}

/** What is wrong with an edition's folder (null: nothing), as the server checks its form; $taken: foldersTaken. */
export function folderProblem(name, taken = []) {
  if (name === '') return words('editions.folder.empty');
  if (!FOLDER.test(name) || name.startsWith('xn--') || name === 'media' || name === 'blog') {
    return words('editions.folder.form');
  }
  if (taken.includes(name)) return words('editions.folder.taken', { folder: name });
  return null;
}

/** The site's top's address, from where it sends: the target's address without its folder (null when it cannot be told). */
export function topRootUrl(top, editions) {
  if (typeof top?.rootUrl === 'string') return top.rootUrl;
  const folder = editions.find((e) => e.id === top?.id)?.folder;
  if (!top?.url || !folder || !top.url.endsWith(`/${folder}/`)) return null;
  return top.url.slice(0, -folder.length - 1);
}

/**
 * The line of the site's top above the list (§14.12): where it sends, or why it may not (changed by
 * hand, not there, the site stopped). {text, tone, canChange}: tone "warn" when the server's
 * administrator should look; canChange whether "転送先を変更" is offered.
 */
export function topLine(top, editions) {
  const target = editions.find((e) => e.id === top.id) ?? null;
  const root = topRootUrl(top, editions);
  const address = addressOf(root);
  // Where the target is: its folder, or its own address where it is at one (§14.11.4).
  const away = target?.folder && top.url && !top.url.endsWith(`/${target.folder}/`);
  const name = target?.folder ? words('editions.top.target', { label: target.label, place: away ? top.url : `${target.folder}/` }) : words('editions.quoted', { name: target?.label ?? top.id });
  if (top.state === 'changed') {
    return { text: words('editions.top.changed', { address, target: name }), tone: 'warn', canChange: false };
  }
  if (top.state === 'missing') {
    return { text: words('editions.top.missing', { address }), tone: 'warn', canChange: true };
  }
  if (top.kind === 'stopped') {
    return { text: words('editions.top.stopped', { address, target: name }), tone: 'warn', canChange: true };
  }
  return { text: words('editions.top.ok', { address, target: name }), tone: 'ok', canChange: true };
}

/** The editions the site's top may send to (§14.6): those kept in their own folder, not private. */
export function topTargets(editions) {
  return editions.filter((e) => e.folder && e.visibility !== 'private');
}

/** A change of where the top sends whose answer did not come: done when the list says it sends to $id. */
export function topOutcome(after, id) {
  if (after === null) return null;
  if (after.top !== null && after.top.id === id && after.top.kind === 'redirect' && after.top.state === 'ok') return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** The move to folders whose answer did not come: done when the live one is in folder $folder. */
export function foldersOutcome(after, folder) {
  if (after === null) return null;
  if (after.editions.some((e) => e.state === 'live' && e.folder === folder)) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/**
 * A refusal of the ways added for folders (POST /api/editions/folders and …/top). Asked only by those
 * a front lets manage the site (their settings answered): a 403 there is the front not passing the
 * way yet (workflow.md §5), said apart.
 */
export function relayRefusal(res, fallback) {
  if (res?.reason === 'forbidden') return words('editions.relay.forbidden');
  if (res?.reason === 'confirm-needed') return words('editions.relay.confirm');
  if (res?.reason === 'retire-path') return problemWords({ reason: 'retire-path', path: res.path, message: typeof res.message === 'string' && res.message !== '' ? res.message : undefined }, 'folders');
  return manageRefusal(res, fallback);
}

// What the list read again says of a change whose answer did not come: "done", "running" (the
// server's lock is held: asked again later) or "not-done". Null when the list could not be read.

/** A switch to $to: done when a switch to it newer than $before (the last one before it was asked) is recorded. */
export function switchOutcome(before, after, to) {
  if (after === null) return null;
  const last = after.lastSwitch;
  if (last !== null && (before === null || last.n > before.n) && last.to === to && !last.undone) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** Taking switch $before back: done when that switch is marked as taken back. */
export function undoOutcome(before, after) {
  if (after === null) return null;
  const last = after.lastSwitch;
  if (last !== null && last.n === before.n && last.undone) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** Making $id: done when it is listed. */
export function createOutcome(after, id) {
  if (after === null) return null;
  if (after.editions.some((e) => e.id === id)) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** Taking $id off: done when it is no longer listed. */
export function removeOutcome(after, id) {
  if (after === null) return null;
  if (after.editions.length > 0 && !after.editions.some((e) => e.id === id)) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** A time of the server (milliseconds) as the screen says it, in the viewer's own time: 2026-12-06 09:05. */
export function timeText(ms) {
  const d = new Date(ms);
  const two = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${two(d.getMonth() + 1)}-${two(d.getDate())} ${two(d.getHours())}:${two(d.getMinutes())}`;
}

// ------------------------------------------------------------ refusals of the managing ways

const REFUSED = {
  'bad-request': words('editions.refused.bad-request'),
  busy: words('editions.refused.busy'),
  'edition-switching': words('editions.refused.edition-switching'),
  'edition-unknown': words('editions.refused.edition-unknown'),
  'edition-first-settings': words('editions.refused.edition-first-settings'),
  'edition-past': words('editions.refused.edition-past'),
  'edition-not-preparing': words('editions.refused.edition-not-preparing'),
  'edition-first': words('editions.refused.edition-first'),
  'confirm-needed': words('editions.refused.confirm-needed'),
  'settings-changed': words('editions.refused.settings-changed'),
  'site-settings': words('editions.refused.site-settings'),
  'not-a-site': words('editions.refused.not-a-site'),
  'not-ready': words('editions.refused.not-ready'),
  'nothing-to-undo': words('editions.refused.nothing-to-undo'),
  'switch-changed': words('editions.refused.switch-changed'),
  'edition-unserved': words('editions.refused.edition-unserved'),
  'backup-failed': words('editions.refused.backup-failed'),
  storage: words('editions.refused.storage'),
  forbidden: words('editions.refused.forbidden'),
  unauthenticated: words('editions.refused.unauthenticated'),
  blocked: words('editions.refused.blocked'),
  'no-answer': words('editions.refused.no-answer'),
  // Editions in folders (§14).
  'already-folders': words('editions.refused.already-folders'),
  'folder-private': words('editions.refused.folder-private'),
  'folder-name': words('editions.refused.folder-name'),
  'folder-taken': words('editions.refused.folder-taken'),
  'folder-host': words('editions.refused.folder-host'),
  'folder-needed': words('editions.refused.folder-needed'),
  'folder-switch': words('editions.refused.folder-switch'),
  'top-occupied': words('editions.refused.top-occupied'),
  'top-changed': words('editions.refused.top-changed'),
  'top-target': words('editions.refused.top-target'),
  'not-folders': words('editions.refused.not-folders'),
  'switch-unknown': words('editions.refused.switch-unknown'),
  'edition-private': words('editions.refused.edition-private'),
  // The edition this screen showed has another id now, and another edition this one (edition-rename.md §8.2).
  'edition-changed': words('editions.refused.edition-changed'),
};

/** A refusal of a managing way in the screen's words; the server's detail where the words name only the kind of problem. */
export function manageRefusal(res, fallback = words('editions.refused.failed')) {
  const reason = res?.reason;
  const message = typeof res?.message === 'string' && res.message !== '' ? res.message : null;
  if (reason === 'retire-path') return problemWords({ reason, path: res.path, message: message ?? undefined });
  const said = typeof reason === 'string' && Object.hasOwn(REFUSED, reason) ? REFUSED[reason] : null;
  if (said === null) return message ?? fallback;
  if ((reason === 'storage' || reason === 'backup-failed') && message !== null) return words('editions.detail', { text: said, detail: message });
  return said;
}

/**
 * The list could not be read: what is said of it, { text, tone }. (Signed out, or the second step not
 * set up, the screen goes there first where people sign in here: editions.mjs load.)
 */
export function listRefusal(res) {
  if (res?.reason === 'not-found') return { text: words('editions.none-by-server'), tone: '' };
  if (res?.reason === 'no-answer') return { text: words('editions.unreachable'), tone: 'error' };
  // The server's own refusal: an editor who opened the address (a front's page, or a firewall's, has no wge).
  if (res?.wge === 1 && res.reason === 'forbidden') return { text: words('editions.admin-only'), tone: 'error' };
  return { text: words('nav.edition.failed'), tone: 'error' };
}

// ------------------------------------------------------------ an edition's settings (§4)

/**
 * The settings, as GET …/settings says them (editions.md §4; Search Console's token and Google
 * Analytics' measurement ID, analytics.md; Google Tag Manager's container ID, tag-manager.md).
 */
export const SETTING_KEYS = ['name', 'nameEn', 'nameJa', 'langs', 'icon', 'image', 'pageType', 'blogTitle', 'verification', 'analytics', 'tagManager'];
/** The site's languages as the screen offers them (Site::parseLangs: ja and en, the main one first). */
export const LANG_CHOICES = [['', words('editions.langs.ja')], ['ja,en', words('editions.langs.ja-en')], ['en,ja', words('editions.langs.en-ja')]];
const MAX_NAME = 120;
// Site::SHARED: a path from the site's root, or an http(s) address.
const SHARED = /^(?:https?:\/\/[^\s"<>]+|\/(?!\/)(?:[A-Za-z0-9._~-]+\/)*[A-Za-z0-9._~-]+(?:\?[A-Za-z0-9._~=&%-]*)?)$/;
const CONTROL = /[\u0000-\u001f\u007f]/;
const oneLine = (value, max) => [...value].length <= max && !CONTROL.test(value);

// ------------------------------------------------------------ Search Console, Google Analytics and Google Tag Manager (analytics.md, tag-manager.md)

// Site::VERIFICATION, Site::MEASUREMENT_ID and Site::CONTAINER_ID: the server takes these alone.
const VERIFICATION = /^[A-Za-z0-9_-]{43}$/;
const MEASUREMENT_ID = /^G-[A-Z0-9]{4,20}$/;
const CONTAINER_ID = /^GTM-[A-Z0-9]{4,20}$/;
/** The settings pasted as Google gives them, each value taken out of what was pasted. */
export const SEARCH_KEYS = ['verification', 'analytics', 'tagManager'];
// An ID standing alone in what was pasted (not the end of another word or ID): the second group. The
// character before is matched, not looked behind (browsers before Safari 16.4 cannot look behind).
const ALONE = (prefix, rest) => new RegExp(`(^|[^A-Za-z0-9-])(${prefix}-${rest})(?![A-Za-z0-9])`, 'g');

/** Why what was pasted gives no value, said where it was pasted. */
export const PASTE_PROBLEMS = {
  verification: {
    several: words('editions.paste.verification-several'),
    dns: words('editions.paste.verification-dns'),
    form: words('editions.paste.verification-form'),
  },
  analytics: {
    several: words('editions.paste.analytics-several'),
    gtm: words('editions.paste.analytics-gtm'),
    ua: words('editions.paste.analytics-ua'),
    aw: words('editions.paste.analytics-aw'),
    form: words('editions.paste.analytics-form'),
  },
  tagManager: {
    several: words('editions.paste.tag-manager-several'),
    env: words('editions.paste.tag-manager-env'),
    ga: words('editions.paste.tag-manager-ga'),
    ua: words('editions.paste.tag-manager-ua'),
    aw: words('editions.paste.tag-manager-aw'),
    form: words('editions.paste.tag-manager-form'),
    both: words('editions.paste.tag-manager-both'),
  },
};

/**
 * Search Console's token from what was pasted (R2: its format is never typed by hand): the content
 * of its google-site-verification tag, as Search Console gives it (the attributes in any order, either
 * quote, "/>" or not), or the token alone. {value, picked, problem}: value is the token when one was
 * found in a tag (picked), else what was pasted, trimmed; problem says why none can be.
 */
export function verificationFrom(text) {
  const t = String(text ?? '').trim();
  if (t === '' || VERIFICATION.test(t)) return { value: t, picked: false, problem: null };
  const found = new Set();
  for (const [tag] of t.matchAll(/<meta\b[^>]*>/gi)) {
    if (!/\bname\s*=\s*(["']?)google-site-verification\1(?=[\s/>])/i.test(tag)) continue;
    const c = /\bcontent\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'/>]+))/i.exec(tag);
    if (c !== null) found.add((c[1] ?? c[2] ?? c[3]).trim());
  }
  if (found.size === 1) return { value: [...found][0], picked: true, problem: null };
  if (found.size > 1) return { value: t, picked: false, problem: 'several' };
  // The DNS record of a domain's property (google-site-verification=…) is not for a page.
  if (/^google-site-verification\s*[=:]/i.test(t)) return { value: t, picked: false, problem: 'dns' };
  return { value: t, picked: false, problem: null };
}

/**
 * Google Analytics' measurement ID from what was pasted: the ID (its value in capitals: a small g
 * typed is not "picked", so the field is not written over while it is typed), or Google's tag
 * (gtag.js) as Google gives it, whose ID is said twice (picked). {value, picked, problem}: problem says
 * why none can be (two IDs, or another of Google's: Tag Manager, Universal Analytics, Ads).
 */
export function analyticsFrom(text) {
  const t = String(text ?? '').trim();
  if (/^g-[a-z0-9]+$/i.test(t)) return { value: t.toUpperCase(), picked: false, problem: null };
  const ids = new Set([...t.matchAll(ALONE('G', '[A-Z0-9]{4,20}'))].map((m) => m[2]));
  if (ids.size === 1) return { value: [...ids][0], picked: true, problem: null };
  if (ids.size > 1) return { value: t, picked: false, problem: 'several' };
  for (const [prefix, rest, problem] of [['GTM', '[A-Z0-9]+', 'gtm'], ['UA', '[0-9]+-[0-9]+', 'ua'], ['AW', '[0-9]+', 'aw']]) {
    if (ALONE(prefix, rest).test(t)) return { value: t, picked: false, problem };
  }
  return { value: t, picked: false, problem: null };
}

/**
 * Google Tag Manager's container ID from what was pasted (tag-manager.md §6): the ID (in capitals,
 * as the measurement ID), or the code Google gives to install it, the new (gtm.js?id=…) or the old
 * one (the ID in quotes, and ns.html?id=… for <noscript>), whose ID is said once or twice (picked).
 * problem says why none can be: two IDs, an environment's code (it loads a version not published),
 * or another of Google's IDs.
 */
export function tagManagerFrom(text) {
  const t = String(text ?? '').trim();
  if (/^gtm-[a-z0-9]+$/i.test(t)) return { value: t.toUpperCase(), picked: false, problem: null };
  if (/[?&](?:amp;)?gtm_(?:auth|preview)=/i.test(t)) return { value: t, picked: false, problem: 'env' };
  const ids = new Set([...t.matchAll(ALONE('GTM', '[A-Z0-9]{4,20}'))].map((m) => m[2]));
  if (ids.size === 1) return { value: [...ids][0], picked: true, problem: null };
  if (ids.size > 1) return { value: t, picked: false, problem: 'several' };
  for (const [prefix, rest, problem] of [['G', '[A-Z0-9]{4,20}', 'ga'], ['UA', '[0-9]+-[0-9]+', 'ua'], ['AW', '[0-9]+', 'aw']]) {
    if (ALONE(prefix, rest).test(t)) return { value: t, picked: false, problem };
  }
  return { value: t, picked: false, problem: null };
}

// Each pasted setting: what takes its value out of a paste, and the form the server takes.
const PASTED = {
  verification: [verificationFrom, VERIFICATION],
  analytics: [analyticsFrom, MEASUREMENT_ID],
  tagManager: [tagManagerFrom, CONTAINER_ID],
};

/** Whether $value is of the form the server takes for a pasted setting ($key of SEARCH_KEYS): '' is not. */
export const searchFormOk = (key, value) => Object.hasOwn(PASTED, key) && typeof value === 'string' && PASTED[key][1].test(value);

/** The value of a pasted setting ($key of SEARCH_KEYS) from what was pasted or typed: {value, picked, problem}. */
export const pastedFrom = (key, text) => PASTED[key][0](text);

/** What is wrong with the token or an ID as the server checks them: the words, or null. */
export function searchProblem(key, value) {
  const v = String(value ?? '').trim();
  if (v === '') return null;
  const got = pastedFrom(key, v);
  if (got.problem !== null) return PASTE_PROBLEMS[key][got.problem];
  return PASTED[key][1].test(got.value) ? null : PASTE_PROBLEMS[key].form;
}

/** The value the server is sent for the token or an ID: taken out of a paste, in capitals; what cannot be, as it was typed. */
export function searchValue(key, value) {
  const got = pastedFrom(key, value);
  return got.problem === null ? got.value : String(value ?? '').trim();
}

/** GET …/settings read: every key a string ("" for none), whether they are the environment's, why the file could not be read, and its hash. */
export function readSettings(data) {
  if (data?.ok !== true || data.settings === null || typeof data.settings !== 'object') return null;
  const settings = Object.fromEntries(SETTING_KEYS.map((k) => [k, typeof data.settings[k] === 'string' ? data.settings[k].trim() : '']));
  return {
    settings,
    fromEnvironment: data.fromEnvironment === true,
    // The one at a server on its own's root: changed on the site's own screens (standalone-editions.md §2.1).
    atRoot: data.atRoot === true,
    problem: typeof data.problem === 'string' && data.problem !== '' ? data.problem : null,
    hash: typeof data.hash === 'string' && /^[0-9a-f]{64}$/.test(data.hash) ? data.hash : null,
  };
}

/** The main language's name is the site's name; the other one's is said apart (Site::parseNames). */
export function otherNameKey(langs) {
  const l = langs.replace(/\s/g, '');
  return l === 'ja,en' ? 'nameEn' : l === 'en,ja' ? 'nameJa' : null;
}

/**
 * What is wrong with the settings, field by field, as the server checks them (Editions::checkSettings):
 * and against those read ($before, unless the file could not be read), what the server refuses because
 * the kind of site would change (editions.md §4): a name given or taken away, a blog's name taken away,
 * a blog given to what has no site's name. A blog given to a site is let through (the server allows it
 * while none of its pages would become a post, which it alone can tell).
 */
export function settingsProblems(s, before = null) {
  const out = {};
  if (before !== null && before.name === '' && s.name !== '') out.name = words('editions.setting.no-name-kind');
  else if (before !== null && before.name !== '' && s.name === '') out.name = words('editions.setting.name-kept');
  else if (s.name !== '' && !oneLine(s.name, MAX_NAME)) out.name = words('editions.setting.one-line', { max: MAX_NAME });
  if (before !== null && before.blogTitle !== '' && s.blogTitle === '') out.blogTitle = words('editions.setting.blog-kept');
  else if (before !== null && before.blogTitle === '' && s.blogTitle !== '' && (before.name === '' || s.name === '')) out.blogTitle = words('editions.setting.no-blog');
  else if (s.blogTitle !== '' && !oneLine(s.blogTitle, MAX_NAME)) out.blogTitle = words('editions.setting.one-line', { max: MAX_NAME });
  // Search Console's token, Google Analytics and Google Tag Manager: any kind of site's (analytics.md).
  for (const k of SEARCH_KEYS) {
    const problem = searchProblem(k, s[k]);
    if (problem !== null) out[k] = problem;
  }
  // Google Analytics or Google Tag Manager, never both (tag-manager.md §4): said on Tag Manager's field.
  if (out.analytics === undefined && out.tagManager === undefined && (s.analytics ?? '').trim() !== '' && (s.tagManager ?? '').trim() !== '') out.tagManager = PASTE_PROBLEMS.tagManager.both;
  // The rest is read only for a site with a name.
  if (s.name === '') return out;
  const langs = s.langs.replace(/\s/g, '');
  if (langs !== '' && langs !== 'ja,en' && langs !== 'en,ja') out.langs = words('editions.setting.langs-choose');
  const other = otherNameKey(langs);
  if (other !== null && s[other] !== '' && !oneLine(s[other], MAX_NAME)) out[other] = words('editions.setting.one-line', { max: MAX_NAME });
  for (const k of ['icon', 'image']) {
    if (s[k] !== '' && (new TextEncoder().encode(s[k]).length > 2000 || !SHARED.test(s[k]))) out[k] = words('editions.setting.place', { example: '/img/icon.png' });
  }
  if (s.pageType !== '' && s.pageType !== 'website' && s.pageType !== 'article') out.pageType = words('editions.setting.page-type-choose');
  return out;
}

/** Whether two sets of settings say the same (each value trimmed, as the server keeps it). */
export function sameSettings(a, b) {
  return SETTING_KEYS.every((k) => (a[k] ?? '').trim() === (b[k] ?? '').trim());
}

/** The body of POST …/settings: the values (trimmed; "" leaves one out) and the hash read (null: there was no file). */
export function settingsBody(s, hash) {
  return { settings: Object.fromEntries(SETTING_KEYS.map((k) => [k, (s[k] ?? '').trim()])), expectedHash: hash };
}

/**
 * The server's refusal of the settings (422 site-settings with the key; editions.md §4), on the field
 * it names. Its own words where they are for people (the kind of site), in either language; the
 * screen's for its check of a value's form, in the code's words (Editions::checkSettings:
 * "settings.icon, settings.image, …: …").
 */
export function settingsRefusal(res) {
  if (res?.reason !== 'site-settings') return { field: null, text: manageRefusal(res, words('editions.setting.failed')) };
  const key = SETTING_KEYS.includes(res.key) ? res.key : null;
  const message = typeof res.message === 'string' ? res.message : '';
  if (/[぀-ヿ一-鿿]/.test(message) || (message !== '' && !message.startsWith('settings.'))) return { field: key, text: message };
  const said = {
    name: words('editions.setting.one-line', { max: MAX_NAME }),
    nameEn: words('editions.setting.one-line', { max: MAX_NAME }),
    nameJa: words('editions.setting.one-line', { max: MAX_NAME }),
    blogTitle: words('editions.setting.one-line', { max: MAX_NAME }),
    langs: words('editions.setting.langs-choose'),
    icon: words('editions.setting.place', { example: '/img/icon.png' }),
    image: words('editions.setting.place', { example: '/img/ogp.png' }),
    pageType: words('editions.setting.page-type-choose'),
    verification: PASTE_PROBLEMS.verification.form,
    analytics: PASTE_PROBLEMS.analytics.form,
    // Editions::checkSettings names the measurement ID when it refuses the two together.
    tagManager: /analytics/i.test(message) ? PASTE_PROBLEMS.tagManager.both : PASTE_PROBLEMS.tagManager.form,
  };
  return { field: key, text: key !== null ? said[key] : message ? words('editions.detail', { text: REFUSED['site-settings'], detail: message }) : REFUSED['site-settings'] };
}

// ------------------------------------------------------------ the switch (§9)

// Editions::ARCHIVE and ARCHIVE_RESERVED: the past one's folder in the site.
const ARCHIVE = /^[a-z0-9][a-z0-9-]{0,63}(?:\/[a-z0-9][a-z0-9-]{0,63})?$/;
const ARCHIVE_RESERVED = ['media', 'blog', '_wge'];
// EditionSwitch::COPY_PATH: a path from the site's root, as copy and retire take them.
const COPY_PATH = /^[A-Za-z0-9_][A-Za-z0-9._-]*(?:\/[A-Za-z0-9_][A-Za-z0-9._-]*)*$/;

/** What is wrong with the folder the live site is kept in (null: nothing), as the server checks it; $taken: the past ones' first folders. */
export function archivePathProblem(path, taken = []) {
  if (path === '') return words('editions.archive.empty');
  if (!ARCHIVE.test(path) || ARCHIVE_RESERVED.includes(path.split('/')[0])) {
    return words('editions.archive.form');
  }
  if (taken.includes(path.split('/')[0])) return words('editions.archive.taken', { folder: path.split('/')[0] });
  return null;
}

/** A path from the site's root typed by hand (a file to copy or take off), or null when it cannot be one. */
export function rootPathOf(typed) {
  const p = typed.trim().replace(/^\/+/, '').replace(/\/+$/, '');
  return p.length <= 300 && COPY_PATH.test(p) ? p : null;
}

const strings = (v) => (Array.isArray(v) ? v.filter((x) => typeof x === 'string') : []);
const count = (v) => (Number.isInteger(v) && v > 0 ? v : 0);
const named = (v) => {
  if (typeof v === 'string' && v !== '') return { id: v, label: v };
  if (v !== null && typeof v === 'object' && typeof v.id === 'string') return { id: v.id, label: typeof v.label === 'string' && v.label.trim() !== '' ? v.label.trim() : v.id };
  return null;
};
const postsOf = (v) => (Array.isArray(v) ? v.filter((p) => p && typeof p.id === 'string').map((p) => ({
  id: p.id,
  title: typeof p.title === 'string' && p.title.trim() !== '' ? p.title.trim() : p.id,
  published: p.published === true,
  deleted: p.deleted === true,
})) : []);
const pendingOf = (v) => (v !== null && typeof v === 'object' ? { schedules: count(v.schedules), requests: count(v.requests), unpublished: count(v.unpublished), changed: count(v.changed) } : null);

/** The problems of a look (or of taking a switch back), as the server writes them. */
export function readProblems(v) {
  return Array.isArray(v) ? v.filter((p) => p && typeof p.reason === 'string').map((p) => ({
    reason: p.reason,
    message: typeof p.message === 'string' ? p.message : undefined,
    path: typeof p.path === 'string' ? p.path : undefined,
    id: typeof p.id === 'string' ? p.id : undefined,
    ids: Array.isArray(p.ids) ? strings(p.ids) : undefined,
    // What has the folder asked for (folder-taken, §14.2): another edition, the root, a page put there,
    // a page of an edition written again whose place begins with it.
    ...(['edition', 'root', 'stub', 'page'].includes(p.by) ? { by: p.by } : {}),
    // The address a folder's name would make (folder-host, §14.11.1 5).
    ...(p.reason === 'folder-host' && typeof p.host === 'string' ? { host: p.host } : {}),
  })) : [];
}

/**
 * The look before a switch (POST …/switch/preview, editions.md §9), as the screen reads it; null for a
 * refusal (400, 404, 422 retire-path: said by manageRefusal). When an edition could not be opened, the
 * look has its ids alone and no lists ("opened" false).
 */
export function readPreview(data) {
  if (data?.ok !== true) return null;
  const o = data;
  const posts = o.posts !== null && typeof o.posts === 'object' ? o.posts : {};
  const pending = o.pending !== null && typeof o.pending === 'object' ? o.pending : {};
  const stubs = o.stubs !== null && typeof o.stubs === 'object' ? o.stubs : {};
  const archive = o.archive !== null && typeof o.archive === 'object' && typeof o.archive.path === 'string'
    ? { path: o.archive.path, url: typeof o.archive.url === 'string' && /^https?:\/\//.test(o.archive.url) ? o.archive.url : null }
    : null;
  // A switch between folders (§14.7): no files of the root nor folder for the past one, only the
  // prepared posts to choose, the new one's folder and where the site's top sends.
  const between = o.kind === 'folder-switch';
  const named2 = (v) => (v !== null && typeof v === 'object' && typeof v.id === 'string' ? { id: v.id, url: typeof v.url === 'string' && /^https?:\/\//.test(v.url) ? v.url : null } : null);
  const folderSwitch = between ? {
    kind: 'folder-switch',
    folder: o.folder !== null && typeof o.folder === 'object' && typeof o.folder.name === 'string' ? { name: o.folder.name, url: typeof o.folder.url === 'string' && /^https?:\/\//.test(o.folder.url) ? o.folder.url : null } : null,
    top: { now: named2(o.top?.now), after: named2(o.top?.after) },
    notes: strings(o.notes),
  } : {};
  return {
    ...folderSwitch,
    ready: o.ready === true,
    opened: Array.isArray(o.outside) || (between && o.posts !== null && typeof o.posts === 'object'),
    from: named(o.from),
    to: named(o.to),
    archive,
    problems: readProblems(o.problems),
    ...linksOf(o),
    rootOther: Array.isArray(o.rootOther) ? o.rootOther.filter((x) => x && typeof x.path === 'string').map((x) => ({ path: x.path, kind: x.kind === 'dir' ? 'dir' : 'file', referenced: x.referenced === true })) : [],
    rootOtherTruncated: o.rootOtherTruncated === true,
    copy: strings(o.copy),
    retire: strings(o.retire),
    move: postsOf(posts.move),
    prepared: postsOf(posts.prepared),
    pending: { from: pendingOf(pending.from), to: pendingOf(pending.to) },
    stubs: { count: count(stubs.count), sample: strings(stubs.sample).slice(0, 20) },
    // What the switch makes of how the two are shown (§9.3), said by the server when either is not its state's own.
    visibilityNotes: strings(o.visibility?.notes),
  };
}

/**
 * What the live pages point to that the server did not write, as its look says (§9): each path with the
 * files that point to it, whether the live pages lead to it ("linked": false for what only a thing
 * chosen needs), whether it may be named to copy; what breaks as chosen now ("broken"); and how many
 * files put by hand were not read. A server before these said none of them: all linked, all to copy.
 */
function linksOf(o) {
  const broken = o.broken !== null && typeof o.broken === 'object' ? o.broken : {};
  return {
    outside: (Array.isArray(o.outside) ? o.outside : []).filter((x) => x && typeof x.path === 'string')
      .map((x) => ({ path: x.path, exists: x.exists !== false, pages: strings(x.pages), linked: x.linked !== false, copyable: x.copyable !== false })),
    broken: {
      count: count(broken.count),
      items: (Array.isArray(broken.items) ? broken.items : []).filter((x) => x && typeof x.path === 'string').map((x) => ({ path: x.path, pages: strings(x.pages), copyable: x.copyable !== false })),
    },
    unread: count(o.unread),
  };
}

/**
 * The rows of the files and folders the server did not write, one row a path, in the order of their
 * paths: every one at the root that may be copied or taken off (rootOther), and every path the live
 * pages point to (outside). A path in a folder listed is said under that folder's row (copying or
 * taking off the folder takes it too); one only a page names may not be at the root ("exists"), or
 * may not be named to copy ("copyable").
 */
export function fileRows(preview) {
  const rows = new Map();
  for (const r of preview.rootOther) rows.set(r.path, { path: r.path, kind: r.kind, exists: true, copyable: true, referenced: r.referenced, pages: [], inside: [] });
  const dirs = [...rows.values()].filter((r) => r.kind === 'dir');
  for (const o of preview.outside) {
    const same = rows.get(o.path);
    if (same !== undefined) {
      same.pages = o.pages;
      continue;
    }
    const dir = dirs.find((d) => o.path.startsWith(`${d.path}/`));
    if (dir !== undefined) {
      dir.inside.push({ path: o.path, pages: o.pages });
      continue;
    }
    rows.set(o.path, { path: o.path, kind: null, exists: o.exists, copyable: o.copyable, referenced: o.linked, pages: o.pages, inside: [] });
  }
  return [...rows.values()].sort((a, b) => (a.path < b.path ? -1 : a.path > b.path ? 1 : 0));
}

/**
 * What is chosen for a row before the reader chooses: copied where the live pages lead to it (their
 * links break without it), left at the root where they do not.
 */
export const firstChoice = (row) => (row.exists && row.copyable && row.referenced ? 'copy' : 'none');

/** What is chosen for each path: the reader's own choices ($files), else the first ones of the look's rows. */
export function filesChosen(preview, files) {
  const first = preview === null ? [] : fileRows(preview).filter((r) => firstChoice(r) !== 'none').map((r) => [r.path, firstChoice(r)]);
  return { ...Object.fromEntries(first), ...files };
}

/** The prepared edition's posts to choose for: those not deleted there (a deleted one goes as dropped, never asked). */
export function postsToChoose(preview) {
  return preview.prepared.filter((p) => !p.deleted);
}

/**
 * The body of the look and of the switch (they are sent the same): the folder, what to copy and to
 * take off the root (per path: "copy" or "retire"; "none" sends nothing), and the prepared posts kept
 * or dropped (per id). Sorted, so the same choices make the same body.
 */
export function switchBody({ archivePath, files = {}, posts = {} }) {
  const sorted = (o, v) => Object.entries(o).filter(([, w]) => w === v).map(([k]) => k).sort();
  return { archivePath: archivePath.trim(), copy: sorted(files, 'copy'), retire: sorted(files, 'retire'), keepPosts: sorted(posts, 'keep'), dropPosts: sorted(posts, 'drop') };
}

const chosenOf = (o, v) => Object.entries(o).filter(([, w]) => w === v).map(([k]) => k).sort();

/**
 * The body of the look and of the switch while the live one is in its folder (§14.7): the new one's
 * folder and the prepared posts kept or dropped, nothing else (the root's way's keys are refused).
 */
export function folderSwitchBody({ folder, posts = {} }) {
  return { folder: folder.trim(), keepPosts: chosenOf(posts, 'keep'), dropPosts: chosenOf(posts, 'drop') };
}

/**
 * The body of the move to folders (POST /api/editions/folders, §14.4): the folder, what to copy and to
 * take off the root, and for the move itself (not its look) the live one's name tag typed.
 */
export function foldersBody({ folder, files = {} }, confirm = null) {
  const body = { folder: folder.trim(), copy: chosenOf(files, 'copy'), retire: chosenOf(files, 'retire') };
  return confirm === null ? { ...body, dryRun: true } : { ...body, confirm };
}

/**
 * The look before the move to folders (its dryRun, or its 409 not-ready) as the screen reads it; null
 * for a refusal. Where the live one may not be moved at all (already in folders, stopped, not opened),
 * the answer has its problems alone ("opened" false).
 */
export function readFoldersLook(data) {
  if (data?.ok === false && data.reason !== 'not-ready') return null;
  if (data === null || typeof data !== 'object' || !('ready' in data)) return null;
  const o = data;
  const url = (v) => (typeof v === 'string' && /^https?:\/\//.test(v) ? v : null);
  const stubs = o.stubs !== null && typeof o.stubs === 'object' ? o.stubs : {};
  return {
    ready: o.ready === true,
    opened: Array.isArray(o.outside),
    edition: named(o.edition),
    problems: readProblems(o.problems),
    folder: o.folder !== null && typeof o.folder === 'object' && typeof o.folder.name === 'string' ? { name: o.folder.name, url: url(o.folder.url) } : null,
    top: o.top !== null && typeof o.top === 'object' ? { url: url(o.top.url), target: typeof o.top.target === 'string' ? o.top.target : null } : null,
    stubs: {
      count: count(stubs.count),
      sample: (Array.isArray(stubs.sample) ? stubs.sample : []).filter((s) => s && typeof s.path === 'string' && typeof s.to === 'string').slice(0, 20).map((s) => ({ path: s.path, to: s.to })),
    },
    ...linksOf(o),
    rootOther: Array.isArray(o.rootOther) ? o.rootOther.filter((x) => x && typeof x.path === 'string').map((x) => ({ path: x.path, kind: x.kind === 'dir' ? 'dir' : 'file', referenced: x.referenced === true })) : [],
    rootOtherTruncated: o.rootOtherTruncated === true,
    copy: strings(o.copy),
    retire: strings(o.retire),
    // The server's notes (the sitemap and the feed gone from the top, the pages put fixed to the folder).
    notes: strings(o.notes),
  };
}

/** What the move to folders did (its answer), in a line and the lines under it; $label: the live one's name tag. */
export function foldersDone(res, label) {
  const folder = typeof res?.folder?.name === 'string' ? res.folder.name : '';
  const address = addressOf(typeof res?.folder?.url === 'string' && /^https?:\/\//.test(res.folder.url) ? res.folder.url : null);
  const stubs = count(res?.stubs?.count);
  return {
    words: words('editions.folders-done.moved', { label, folder, address }),
    details: [
      strings(res?.copied).length > 0 && words('editions.folders-done.copied', { items: listOf(strings(res.copied)) }),
      strings(res?.retired).length > 0 && words('editions.folders-done.retired', { items: listOf(strings(res.retired)) }),
      stubs > 0 && words('editions.folders-done.stubs', { folder, count: stubs }),
      words('editions.folders-done.sitemap', { folder }),
    ].filter(Boolean),
  };
}

/**
 * The last switch in words (§14.14), by what it was: the line under "直前の…", the section's heading,
 * the button that opens taking it back, what the panel says it does, and what it says when done.
 */
export function lastSwitchWords(l, labelOf) {
  const at = l.at === null ? '' : words('editions.last.at', { time: timeText(l.at) });
  const from = labelOf(l.from);
  const to = labelOf(l.to);
  if (l.kind === 'folders') {
    const folder = l.folder ?? l.archivePath;
    return {
      title: words('editions.last.folders.heading'),
      line: words('editions.last.folders.line', { at, from, folder }),
      button: words('editions.last.folders.button'),
      panelTitle: words('editions.last.folders.panel'),
      intro: words('editions.last.folders.intro', { from, folder }),
      done: words('editions.last.folders.done', { from }),
      failed: (recovered) => (recovered
        ? words('editions.last.folders.failed', { from, folder })
        : words('editions.last.failed-broken')),
    };
  }
  const base = {
    title: words('editions.last.heading'),
    button: words('editions.last.button'),
    panelTitle: words('editions.last.panel'),
    done: words('editions.last.done', { from, to }),
    failed: (recovered) => (recovered
      ? words('editions.last.failed', { to })
      : words('editions.last.failed-broken')),
  };
  if (l.kind === 'folder-switch') {
    const folder = l.folder ?? '';
    return {
      ...base,
      line: words('editions.last.between.line', { at, from, to, folder, archive: l.archivePath }),
      intro: words('editions.last.between.intro', { from, to, folder, archive: l.archivePath }),
    };
  }
  return {
    ...base,
    line: words('editions.last.line', { at, from, to, archive: l.archivePath }),
    intro: words('editions.last.intro', { from, to, archive: l.archivePath }),
  };
}

/**
 * What taking it back will do, in lines for its panel (from its look); $kind: lastSwitch.kind.
 * $topToNew: whether the site's top sends to the one made live now (only then does the undo of a
 * switch between folders send it back, §14.14).
 */
export function undoLines(u, kind, from, to, topToNew = true) {
  if (kind === 'folders') {
    return [
      u.stubs > 0 && words('editions.undo.folders-stubs', { count: u.stubs }),
      u.retired.length > 0 && words('editions.undo.folders-retired', { count: u.retired.length, items: listOf(u.retired.slice(0, 3), u.retired.length > 3) }),
      words('editions.undo.folders-sitemap'),
    ].filter(Boolean);
  }
  if (kind === 'folder-switch') {
    return [
      words('editions.undo.between-posts'),
      u.stay > 0 && words('editions.undo.stay', { count: u.stay, to }),
      topToNew ? words('editions.undo.top-back') : words('editions.undo.top-same', { to }),
    ].filter(Boolean);
  }
  return [
    words('editions.undo.back', { count: u.back, from }),
    u.stay > 0 && words('editions.undo.stay', { count: u.stay, to }),
    u.stubs > 0 && words('editions.undo.stubs', { count: u.stubs }),
    u.retired.length > 0 && words('editions.undo.retired', { count: u.retired.length, items: listOf(u.retired.slice(0, 3), u.retired.length > 3) }),
  ].filter(Boolean);
}

/**
 * A problem of the look (or of taking a switch back), in the screen's words: what is wrong, and what
 * to do. $kind: what is taken back (lastSwitch.kind, §14.14), where its words differ.
 */
export function problemWords(p, kind = null) {
  const path = quoted(p.path);
  const post = quoted(p.id);
  if (kind === 'folder-switch' && p.reason === 'path-occupied') return words('editions.problem.between-occupied', { path });
  if (kind === 'folder-switch' && p.reason === 'path-reserved') return words('editions.problem.between-reserved', { path });
  // The move to folders (§14.4): what is chosen goes to its own folder, not a past one's.
  if (kind === 'folders' && p.reason === 'copy-path') return sentences(words('editions.problem.folders-copy', { path }), p.message);
  if (kind === 'folders' && p.reason === 'retire-path') return sentences(words('editions.problem.folders-retire', { path }), p.message);
  if (kind === 'folders' && p.reason === 'not-a-site') return words('editions.problem.folders-not-a-site');
  if (kind === 'folders' && p.reason === 'retired-missing') return words('editions.problem.folders-retired-missing', { path });
  switch (p.reason) {
    // Editions in folders (§14.4, §14.7).
    case 'already-folders': return REFUSED['already-folders'];
    case 'folder-private': return REFUSED['folder-private'];
    case 'folder-name': return words('editions.problem.folder-name');
    case 'folder-taken': return {
      edition: words('editions.problem.folder-taken-edition'),
      stub: words('editions.problem.folder-taken-stub'),
      page: p.id ? words('editions.problem.folder-taken-page-of', { edition: p.id, path }) : words('editions.problem.folder-taken-page', { path }),
    }[p.by] ?? words('editions.problem.folder-taken');
    case 'folder-host': return p.host ? words('editions.problem.folder-host', { host: p.host }) : REFUSED['folder-host'];
    case 'folder-needed': return words('editions.problem.folder-needed');
    case 'top-occupied': return REFUSED['top-occupied'];
    case 'top-changed': return REFUSED['top-changed'];
    case 'edition-private': return p.message ? endSentence(p.message) : REFUSED['edition-private'];
    case 'not-preparing': return words('editions.problem.not-preparing');
    case 'archive-path': return words('editions.problem.archive-path');
    case 'archive-taken': return p.message ? words('editions.problem.archive-taken-detail', { detail: p.message }) : words('editions.problem.archive-taken');
    case 'path-reserved': return words('editions.problem.path-reserved', { path });
    case 'path-occupied': return words('editions.problem.path-occupied', { path });
    case 'copy-path': return sentences(words('editions.problem.copy-path', { path }), p.message);
    case 'retire-path': return sentences(words('editions.problem.retire-path', { path }), p.message);
    case 'blog-needed': return words('editions.problem.blog-needed');
    case 'post-unknown': return words('editions.problem.post-unknown', { post });
    case 'post-decision':
      if (p.ids !== undefined) return words('editions.problem.posts-left', { count: p.ids.length });
      return words('editions.problem.post-both', { post });
    case 'post-conflict': return words('editions.problem.post-conflict', { post });
    case 'retired-missing': return words('editions.problem.retired-missing', { path });
    case 'edition-unserved': return REFUSED['edition-unserved'];
    case 'not-a-site': return words('editions.problem.not-a-site');
    default: return p.message ?? words('editions.problem.other', { reason: p.reason });
  }
}

/** What waits in an edition, in words ("" for nothing): it does not stop a switch. */
export function pendingWords(p) {
  if (p === null) return '';
  return [
    p.schedules > 0 && words('editions.pending.schedules', { count: p.schedules }),
    p.requests > 0 && words('editions.pending.requests', { count: p.requests }),
    p.unpublished > 0 && words('editions.pending.unpublished', { count: p.unpublished }),
    p.changed > 0 && words('editions.pending.changed', { count: p.changed }),
  ].filter(Boolean).join(words('editions.separator'));
}

/** What a switch did (its answer), in lines under the line that says it was done. */
export function switchDetails(a) {
  const list = (k) => strings(a?.[k]);
  const stubs = count(a?.stubs?.count);
  return [
    list('moved').length > 0 && words('editions.switched.moved', { count: list('moved').length }),
    list('kept').length > 0 && words('editions.switched.kept', { count: list('kept').length }),
    list('dropped').length > 0 && words('editions.switched.dropped', { count: list('dropped').length }),
    list('copied').length > 0 && words('editions.switched.copied', { items: listOf(list('copied')) }),
    list('retired').length > 0 && words('editions.switched.retired', { items: listOf(list('retired')) }),
    stubs > 0 && words('editions.switched.stubs', { count: stubs }),
    list('leftInPreview').length > 0 && words('editions.switched.left-preview', { items: listOf(list('leftInPreview')) }),
    count(a?.stubsHidden) > 0 && words('editions.switched.stubs-hidden', { count: count(a.stubsHidden) }),
    // Between folders (§14.7): where the site's top sends now.
    a?.kind === 'folder-switch' && (readTop(a.top)?.id === a.to
      ? words('editions.switched.top-changed')
      : readTop(a.top)?.state === 'missing'
        ? words('editions.switched.top-missing')
        : words('editions.switched.top-kept')),
  ].filter(Boolean);
}

/** The look before taking the last switch back (POST /api/editions/undo-switch with dryRun, or its 409 not-ready). */
export function readUndoLook(data) {
  if (data === null || typeof data !== 'object' || !('ready' in data)) return null;
  return {
    ready: data.ready === true && data.ok !== false,
    problems: readProblems(data.problems),
    back: strings(data.postsBack).length,
    stay: strings(data.postsStay).length,
    stubs: count(data.stubs?.count),
    retired: strings(data.retired),
  };
}

/**
 * What taking a switch back did (its answer), in lines; $archivePath: the folder it was kept in. $kind
 * (§14.14): a move to folders or a switch between folders, whose folder taken away is said
 * (leftInFolder: what the server did not write, left there).
 */
export function undoDetails(a, archivePath, kind = null) {
  const left = strings(a?.leftInArchive);
  const inFolder = strings(a?.leftInFolder);
  const folder = typeof a?.folder === 'string' ? a.folder : archivePath;
  return [
    count(a?.stubsRemoved) > 0 && words(kind === 'folders' ? 'editions.undone.folders-stubs' : 'editions.undone.stubs', { count: count(a.stubsRemoved) }),
    strings(a?.retiredBack).length > 0 && words(kind === 'folders' ? 'editions.undone.folders-retired' : 'editions.undone.retired', { count: strings(a.retiredBack).length }),
    left.length > 0 && words('editions.undone.left-archive', { folder: archivePath, items: listOf(left) }),
    inFolder.length > 0 && words('editions.undone.left-folder', { folder, items: listOf(inFolder) }),
  ].filter(Boolean);
}

// ------------------------------------------------------------ how each is shown (§5.1, §5.2, §8.6)

/** The ways an edition may be shown (Editions::VISIBILITIES), and each state's own (§5.1). */
export const VISIBILITIES = ['public', 'noindex', 'private'];
export const OWN_VISIBILITY = { live: 'public', preparing: 'noindex', past: 'public' };

/** How an edition is shown, in a word for its row: a live one private is stopped. */
export function visibilityBadge(e) {
  if (e.visibility === 'private') return words(e.state === 'live' ? 'nav.edition.stopped' : 'nav.edition.private');
  return e.visibility === 'noindex' ? words('editions.vis.noindex-badge') : words('editions.vis.public');
}

/**
 * Where an edition is served when it is not private, in words. `list` (readList): on a server on its
 * own one being prepared is served nowhere, but kept until it is made live (no preview site,
 * standalone-editions.md §2.2), in a folder once or not.
 */
export function placeWords(e, list = null) {
  if (list?.standalone === true && e.state === 'preparing') return words('editions.place.preparing');
  // In its own folder, whatever its state (§14.3).
  if (e.folder) return words('editions.place.folder', { folder: e.folder });
  if (e.state === 'live') return words('editions.place.top');
  if (e.state === 'past') return e.archivePath ? words('editions.place.past-folder', { folder: e.archivePath }) : words('editions.place.past');
  return words('editions.place.preview');
}

/** Whether the page at the site's top sends to $e (§14.14: making it private stops the top). */
export const isTopOf = (e, list) => Boolean(e.folder) && list?.top?.id === e.id;

/** Whether making it $to needs its name tag typed (§14.14): the live one stopped, and the one the top sends to. */
export function needsConfirm(e, to, list = null) {
  return to === 'private' && e.visibility !== 'private' && (e.state === 'live' || isTopOf(e, list));
}

/** Who sees a private edition: the portal's members, or on a server on its own whoever is signed in (standalone-editions.md §3). */
const whoSees = (list) => (list?.standalone === true ? words('editions.who.standalone') : words('editions.who.portal'));

/**
 * The three ways, as the panel offers them for the edition's state: each with what it means there, its
 * state's own said. On a server on its own one being prepared is seen nowhere until it is made live
 * (no preview site, standalone-editions.md §2.2): public and noindex are alike for it until then.
 */
export function visibilityChoices(e, list = null) {
  const where = placeWords(e, list);
  // In its own folder (§14.14): private is the folder not served; the top stops only if it sends there.
  const folderPrivate = sentences(words('editions.vis.note.private', { where, who: whoSees(list) }), isTopOf(e, list) && words('editions.vis.note.top-stops'));
  const unseen = list?.standalone === true && e.state === 'preparing';
  const notes = unseen ? {
    public: words('editions.vis.note.unseen-public'),
    noindex: words('editions.vis.note.unseen-noindex'),
    private: words('editions.vis.note.unseen-private', { who: whoSees(list) }),
  } : {
    public: e.state === 'live' ? words('editions.vis.note.live-public')
      : e.state === 'preparing' ? words('editions.vis.note.preparing-public')
        : words('editions.vis.note.public', { where }),
    noindex: e.state === 'preparing' ? words('editions.vis.note.preparing-noindex')
      : words('editions.vis.note.noindex', { where }),
    private: e.folder ? folderPrivate
      : e.state === 'live' ? words('editions.vis.note.live-private')
      : words('editions.vis.note.private', { where, who: whoSees(list) }),
  };
  return VISIBILITIES.map((value) => ({
    value,
    label: value === 'public' ? words('editions.vis.public') : value === 'noindex' ? words('editions.vis.noindex') : e.state === 'live' ? words('editions.vis.private-stop') : words('nav.edition.private'),
    note: notes[value],
    own: OWN_VISIBILITY[e.state] === value,
  }));
}

/**
 * The front's way in to view a private edition (§8.6): its address (WGE_VIEW_LINK with the id), or
 * why there is none, in words. Null for an edition that is not private.
 */
export function viewLinkOf(list, e) {
  if (e.visibility !== 'private') return null;
  // A server on its own shows it to whoever is signed in, at its own address (standalone-editions.md §3).
  if (list?.standalone === true) {
    return e.viewUrl ? { href: e.viewUrl } : { reason: words('editions.view.no-origin') };
  }
  if (list?.viewLink) return { href: list.viewLink.replace('{id}', encodeURIComponent(e.id)) };
  const why = {
    'link-missing': words('editions.view.link-missing'),
    'origin-missing': words('editions.view.origin-missing'),
    'same-host': words('editions.view.same-host'),
  }[list?.viewOff] ?? words('editions.view.not-set');
  return { reason: why };
}

/**
 * What a preparing edition's row says where it has no address to be seen at (not private, no folder).
 * Behind a front, the operator gives one (WGE_PREVIEW_URL). A server on its own has no such setting
 * (decided by recommendation, standalone-editions.md §2.2, 2026-12-16): its pages are seen in the
 * editor's preview, or by whoever is signed in once it is private.
 */
export function noPreviewWords(list) {
  return list?.standalone === true
    ? words('editions.no-preview.standalone')
    : words('editions.no-preview.front');
}

/**
 * What changing the way an edition is shown to $to does, in lines, said before it is sent ([] when it
 * is the same). On a server on its own one being prepared is seen nowhere until it is made live
 * (placeWords): said so, never of a preview site (2026-12-17).
 */
export function visibilityEffects(e, to, list = null) {
  const from = e.visibility;
  if (to === from) return [];
  const lines = [];
  const where = placeWords(e, list);
  const unseen = list?.standalone === true && e.state === 'preparing';
  if (from !== 'private' && to !== 'private') {
    const stays = unseen ? words('editions.effect.stays-unseen') : words('editions.effect.stays', { where });
    lines.push(sentences(words(to === 'noindex' ? 'editions.effect.to-noindex' : 'editions.effect.to-public'), stays));
    return lines;
  }
  if (to === 'private') {
    if (unseen) {
      lines.push(words('editions.effect.hide-unseen', { where }));
      lines.push(words('editions.effect.later-private'));
    } else if (e.folder) {
      // In its own folder (§14.14): the folder is not served; the top stops only if it sends there.
      lines.push(words('editions.effect.hide-folder', { where, folder: e.folder }));
      lines.push(isTopOf(e, list)
        ? words('editions.effect.top-stops')
        : words('editions.effect.top-same'));
      lines.push(words('editions.effect.stubs-off', { folder: e.folder }));
      lines.push(words('editions.effect.later-private'));
    } else if (e.state === 'live') {
      lines.push(words('editions.effect.stop-pages'));
      lines.push(words('editions.effect.stop-files'));
      lines.push(words('editions.effect.stop-later'));
    } else if (e.state === 'preparing') {
      lines.push(words('editions.effect.hide-preview'));
      lines.push(words('editions.effect.later-private'));
    } else {
      lines.push(words('editions.effect.hide-past', { where }));
      lines.push(words('editions.effect.past-stubs-off'));
    }
    const link = viewLinkOf(list, { ...e, visibility: 'private' });
    lines.push(list?.standalone === true ? words('editions.effect.seen-standalone')
      : link?.href ? words('editions.effect.seen-portal') : link.reason);
    return lines;
  }
  // From private, back where it is served.
  const marked = to === 'noindex' ? words('editions.effect.marked') : '';
  if (unseen) {
    lines.push(words('editions.effect.back-unseen', { where, marked }));
  } else if (e.folder) {
    lines.push(words('editions.effect.back-folder', { where, marked }));
    if (isTopOf(e, list)) lines.push(words('editions.effect.top-resumes'));
  } else if (e.state === 'live') lines.push(words('editions.effect.back-live', { marked }));
  else if (e.state === 'preparing') lines.push(words('editions.effect.back-preview', { marked }));
  else lines.push(words('editions.effect.back-past', { where, marked }));
  lines.push(words('editions.effect.occupied', { where }));
  lines.push(words('editions.effect.team-ends'));
  return lines;
}

/** The body of POST …/visibility: the way, and for a live one stopped, its name tag typed. */
export function visibilityBody(to, confirm = '') {
  return confirm === '' ? { visibility: to } : { visibility: to, confirm };
}

/** A change of the way whose answer did not come: done when the list says the edition is shown so. */
export function visibilityOutcome(after, id, to) {
  if (after === null) return null;
  if (after.editions.find((e) => e.id === id)?.visibility === to) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** The server's refusal of a change of the way, in the screen's words. */
export function visibilityRefusal(res, e, list = null) {
  if (res?.reason === 'confirm-needed' && e.state !== 'live') return words('editions.vis-refused.confirm', { label: e.label });
  switch (res?.reason) {
    case 'path-occupied': {
      const paths = strings(res.paths).length > 0 ? strings(res.paths) : strings([res.path]);
      return words('editions.vis-refused.occupied', { where: placeWords(e, list), paths: listOf(paths) });
    }
    case 'confirm-needed': return words('editions.vis-refused.confirm-live', { label: e.label });
    case 'private-place': return words('editions.vis-refused.private-place');
    case 'not-a-site': return words('editions.vis-refused.not-a-site');
    case 'storage':
      if (res.restored !== false) return words('editions.vis-refused.reverted');
      return strings(res.errors).length > 0 ? words('editions.vis-refused.broken-errors', { errors: strings(res.errors).join(words('editions.errors.separator')) }) : words('editions.vis-refused.broken');
    default: return manageRefusal(res, words('editions.vis-refused.failed'));
  }
}

/** What a change of the way did (its answer), in a line and the lines under it. */
export function visibilityDone(res, e, to, list = null) {
  const { label, folder } = e;
  if (res?.changed === false) return { words: words('editions.vis-done.same', { label, visibility: visibilityBadge({ ...e, visibility: to }) }), details: [] };
  const visibility = words(to === 'noindex' ? 'editions.vis.noindex' : 'editions.vis.public');
  const said = to === 'private' && folder
    ? sentences(words(e.state === 'live' ? 'editions.vis-done.stopped-folder' : 'editions.vis-done.private-folder', { label, folder }), isTopOf(e, list) && words('editions.vis-done.top-stopped'))
    : to === 'private' ? words(e.state === 'live' ? 'editions.vis-done.stopped' : 'editions.vis-done.private', { label })
      : words(e.state === 'live' && e.visibility === 'private' ? 'editions.vis-done.resumed' : 'editions.vis-done.changed', { label, visibility });
  const n = (k) => (Number.isInteger(res?.[k]) && res[k] > 0 ? res[k] : 0);
  const details = [
    n('rewrote') > 0 && words('editions.vis-done.rewrote', { count: n('rewrote') }),
    n('stopped') > 0 && words('editions.vis-done.stopped-pages', { count: n('stopped') }),
    n('stubsHidden') > 0 && words('editions.vis-done.stubs-hidden', { count: n('stubsHidden') }),
    n('stubsShown') > 0 && words('editions.vis-done.stubs-shown', { count: n('stubsShown') }),
    n('stubsDropped') > 0 && words('editions.vis-done.stubs-dropped', { count: n('stubsDropped') }),
    strings(res?.leftBehind).length > 0 && words('editions.vis-done.left', { where: placeWords(e, list), items: listOf(strings(res.leftBehind)) }),
  ].filter(Boolean);
  return { words: said, details };
}

/** What is where a private edition was served (the list's leftPublic and foreign), in lines for its row. */
export function leftWords(e, list = null) {
  const where = placeWords(e, list);
  return [
    e.leftPublic > 0 && { kind: 'left', text: words('editions.left.ours', { where, count: e.leftPublic }) },
    e.foreign > 0 && { kind: 'foreign', text: words('editions.left.foreign', { where, count: e.foreign }) },
  ].filter(Boolean);
}

/** What "片付ける" (sweep) did, in lines. */
export function sweepDone(res, e, list = null) {
  const swept = Number.isInteger(res?.swept) ? res.swept : 0;
  const foreign = res?.foreign !== null && typeof res?.foreign === 'object' ? res.foreign : null;
  const where = placeWords(e, list);
  const said = swept > 0 ? words('editions.sweep.done', { where, count: swept }) : words('editions.sweep.none', { where });
  const details = [];
  if (foreign !== null && count(foreign.count) > 0) {
    const sample = strings(foreign.sample);
    details.push(words('editions.sweep.foreign', { count: foreign.count, items: listOf(sample, foreign.count > sample.length) }));
  }
  return { words: said, details };
}

/** What "見られる人を締め出す" (revoke) did. */
export function revokeDone(res, e) {
  return res?.revoked === true
    ? words('editions.revoke.done', { label: e.label })
    : words('editions.revoke.none', { label: e.label });
}

// ------------------------------------------------------------ renaming one (edition-rename.md §3.5)

/**
 * The note under the field of the next one's address name on a server on its own, where it may be
 * renamed after (§3.5); behind a front the page's own (it may not).
 */
export const NEW_ID_NOTE = words('editions.rename.new-id-note');

/**
 * What is wrong with the name tag and the address name typed to rename $e (null: nothing), as the
 * server checks them: as checkNew, and an id another edition has, or keeps sending on from (its own
 * old ids it may take back).
 */
export function renameProblems({ label, id }, e, editions = []) {
  const out = checkNew(label, id);
  if (out.id !== null || id === e.id) return out;
  const other = editions.find((x) => x.id === id);
  if (other) out.id = words('editions.rename.id-used', { label: other.label });
  else {
    const by = editions.find((x) => x.id !== e.id && (x.renamedFrom ?? []).includes(id));
    if (by) out.id = words('editions.rename.id-redirects', { label: by.label });
  }
  return out;
}

/** The public folder of $e (edition-rename.md §4.1): its own folder, else a past one's at the site's root; null: none (the live one at the site's top, one being prepared). */
export const publicFolderOf = (e) => e.folder ?? (e.state === 'past' && e.archivePath ? e.archivePath : null);

/** Whether $folder typed (undefined: no field) changes $e's public folder. */
const folderMoves = (e, folder) => typeof folder === 'string' && publicFolderOf(e) !== null && folder !== publicFolderOf(e);

/** Whether what is typed changes $e's name tag, address name or public folder. */
export const renameChanges = (e, { label, id, folder }) => label.trim() !== e.label || id !== e.id || folderMoves(e, folder);

/**
 * What is wrong with the public folder typed for $e (null: nothing), as the server checks its form
 * (§4.1): one in its own folder, one name; a past one at the site's root, one or two.
 */
export function publicFolderProblem(name, e) {
  if (name === '') return words('editions.public-folder.empty');
  if (e.folder) {
    return !FOLDER.test(name) || name.startsWith('xn--') || name === 'media' || name === 'blog'
      ? words('editions.folder.form')
      : null;
  }
  return !ARCHIVE.test(name) || ARCHIVE_RESERVED.includes(name.split('/')[0])
    ? words('editions.archive.form')
    : null;
}

/**
 * The body of POST /api/editions/<id>/rename: what changes, whether the old address is sent on, and
 * $dryRun; the public folder with whether its old one sends on, and the name tag typed (not in a look).
 */
export function renameBody(e, { label, id, redirect = true, folder, folderRedirect = true, confirm = '' }, dryRun = false) {
  const body = {};
  if (label.trim() !== e.label) body.label = label.trim();
  if (id !== e.id) {
    body.id = id;
    body.redirect = redirect === true;
  }
  if (folderMoves(e, folder)) {
    body.folder = folder;
    body.folderRedirect = folderRedirect === true;
    if (!dryRun) body.confirm = confirm.trim();
  }
  if (dryRun) body.dryRun = true;
  return body;
}

const CHANGE_KINDS = { editor: words('editions.rename.change.editor'), view: words('editions.rename.change.view'), site: words('editions.rename.change.site') };

/** The addresses its look says change (changes: [{kind, from, to}]), as lines: 編集画面: before → after. */
export function changeLines(changes) {
  return (Array.isArray(changes) ? changes : [])
    .filter((c) => c && Object.hasOwn(CHANGE_KINDS, c.kind) && typeof c.from === 'string' && typeof c.to === 'string')
    .map((c) => `${CHANGE_KINDS[c.kind]}: ${c.from} → ${c.to}`);
}

/**
 * The line under the address name: the site's own addresses never change here (§1, §3.5); the live one
 * at the site's top gives the next switch the name of the folder it is kept in by default.
 */
export function renameSiteNote(e) {
  if (e.state === 'live' && !e.folder) return words('editions.rename.site-live', { place: e.url ?? words('editions.place.top') });
  if (e.folder) return words('editions.rename.site-same', { place: folderPlace(e) });
  if (e.state === 'past' && e.archivePath) return words('editions.rename.site-same', { place: words('editions.state.site-folder', { folder: e.archivePath }) });
  return words('editions.rename.site-other');
}

/** What the choice of sending the old address on means, said under it (§3.3, §3.5). */
export function redirectNote(redirect) {
  return redirect
    ? words('editions.rename.redirect-on')
    : words('editions.rename.redirect-off');
}

/**
 * The look of a public folder's rename (§4.4: the folder of the rename's look), as the screen draws it;
 * null when it is not one.
 */
export function readFolderLook(folder) {
  if (!folder || typeof folder !== 'object' || typeof folder.from !== 'string' || typeof folder.to !== 'string') return null;
  const strings = (x) => (Array.isArray(x) ? x.filter((s) => typeof s === 'string') : []);
  return {
    from: folder.from,
    to: folder.to,
    same: folder.same === true,
    private: folder.private === true,
    redirect: folder.redirect === true,
    ready: folder.ready === true,
    stubs: {
      count: Number.isInteger(folder.stubs?.count) ? folder.stubs.count : 0,
      sample: (Array.isArray(folder.stubs?.sample) ? folder.stubs.sample : []).filter((s) => typeof s?.path === 'string' && typeof s?.to === 'string'),
    },
    moved: Number.isInteger(folder.moved) ? folder.moved : 0,
    top: folder.top === true,
    notes: strings(folder.notes),
    left: strings(folder.left),
  };
}

/** What sending the old public folder on means, said under the choice (§4.3, §4.4); $from: where it is seen now. */
export function folderRedirectNote(redirect, from = null) {
  return redirect
    ? words('editions.rename.folder-redirect-on')
    : from ? words('editions.rename.folder-redirect-off-from', { from }) : words('editions.rename.folder-redirect-off');
}

/** The lines of a rename's problems, each as the server said it (its words are the screen's). */
export function renameProblemLines(problems) {
  return (Array.isArray(problems) ? problems : []).filter((p) => typeof p?.message === 'string' && p.message !== '').map((p) => endSentence(p.message));
}

/** Why the server refused a rename, in the screen's words, and which field it is about (null: the form). */
export function renameRefusal(res) {
  switch (res?.reason) {
    case 'confirm-needed': return { field: 'confirm', text: words('editions.rename-refused.confirm') };
    case 'folder-none': return { field: 'folder', text: typeof res.message === 'string' && res.message ? endSentence(res.message) : words('editions.rename-refused.folder-none') };
    case 'not-ready': return { field: null, text: words('editions.rename-refused.not-ready') };
    case 'edition-time-limit': return { field: null, text: typeof res.message === 'string' && res.message ? endSentence(res.message) : words('editions.rename-refused.time-limit') };
    case 'edition-exists': return { field: 'id', text: typeof res.message === 'string' && res.message ? endSentence(res.message) : words('editions.check.id-taken') };
    case 'edition-id-renamed': return { field: 'id', text: typeof res.message === 'string' && res.message ? endSentence(res.message) : words('editions.rename-refused.id-renamed') };
    case 'edition-id': return { field: 'id', text: words('editions.check.id-form-short') };
    case 'edition-label': return { field: 'label', text: words('editions.check.label-long', { max: MAX_LABEL }) };
    case 'redirect-unknown': return { field: null, text: words('editions.rename-refused.redirect-unknown') };
    default: return { field: null, text: manageRefusal(res, words('editions.rename-refused.failed')) };
  }
}

/** What happened: done when $to is listed with the name tag (and the public folder) sent, not-done while $from still is as it was. */
export function renameOutcome(after, { label, id, folder }) {
  if (after === null) return null;
  if (after.editions.some((x) => x.id === id && x.label === label.trim() && (typeof folder !== 'string' || publicFolderOf(x) === null || publicFolderOf(x) === folder))) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** The line that says it was renamed. */
export function renameDone(e, { label, id, redirect = true, folder, folderRedirect = true }) {
  const named = label.trim() !== e.label ? words('editions.rename-done.what-label', { to: label.trim() }) : '';
  const moved = id !== e.id ? words('editions.rename-done.what-id', { from: e.id, to: id }) : '';
  const placed = folderMoves(e, folder) ? words('editions.rename-done.what-folder', { from: publicFolderOf(e), to: folder }) : '';
  const what = listOf([named, moved, placed].filter(Boolean));
  const after = id === e.id ? '' : redirect ? words('editions.rename-done.redirects') : words('editions.rename-done.no-redirect');
  const site = placed === '' ? '' : e.visibility === 'private' ? words('editions.rename-done.private') : folderRedirect ? words('editions.rename-done.site-redirects') : words('editions.rename-done.site-broken');
  return sentences(words('editions.rename-done.changed', { label: e.label, what }), after, site);
}
