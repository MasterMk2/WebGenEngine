// Which edition the editor is working on (docs/design/editions.md §6): the line under the toolbar,
// and the editor's own address kept to that edition. Without editions, ping says nothing of them
// and none of this shows.

import { words } from './words.mjs';

export const STATE_WORDS = { live: words('nav.edition.live'), preparing: words('nav.edition.preparing'), past: words('nav.edition.past') };
const ID = /^[a-z0-9][a-z0-9-]{0,31}$/;
// Editions::FOLDER: an edition's own folder at the site's root (editions.md §14.2).
export const FOLDER = /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;

/** The edition ping names, or null (none, or not in the form the server writes). */
export function editionOf(ping) {
  const e = ping?.wge === 1 ? ping.edition : null;
  if (e === null || typeof e !== 'object' || Array.isArray(e)) return null;
  if (typeof e.id !== 'string' || !ID.test(e.id) || typeof e.label !== 'string' || !Object.hasOwn(STATE_WORDS, e.state)) return null;
  // How it is shown, said only when it is not its state's own (editions.md §8.6).
  const visibility = ['public', 'noindex', 'private'].includes(e.visibility) ? e.visibility : null;
  const out = visibility === null ? { id: e.id, label: e.label, state: e.state } : { id: e.id, label: e.label, state: e.state, visibility };
  // Its folder, where it is kept in one (§14.14), and where it is seen: said only then.
  if (typeof e.folder === 'string' && FOLDER.test(e.folder)) {
    out.folder = e.folder;
    out.url = typeof ping.siteUrl === 'string' && /^https?:\/\//.test(ping.siteUrl) ? ping.siteUrl : null;
  }
  return out;
}

/** Whether the edition may be changed: one being prepared, the live one, and a past one kept in its own folder (editions.md §14.3). */
export const editable = (edition) => edition.state !== 'past' || typeof edition.folder === 'string';

/**
 * Whether ping is a server on its own's (Standalone.php: it says who is signed in; behind a front it
 * says no one). There an edition being prepared has no address to be seen at (standalone-editions.md
 * §2.2): its pages are seen in the editor's preview, or by whoever is signed in once it is private.
 */
export const standaloneOf = (ping) => ping?.wge === 1 && ping.account !== null && typeof ping.account === 'object' && !Array.isArray(ping.account);

/**
 * Whether the screens are the site's own, as without editions: no edition named, or on a server on its
 * own the live one, which is the site at the root (its ping names it under its own address too since
 * 2026-12-17, standalone-editions.md §2.4). Not the live one stopped (private), whose ping named it
 * before too, nor behind a front: as before, an edition named is not.
 */
export const siteItself = (edition, ping) => edition === null || (edition.state === 'live' && edition.visibility !== 'private' && standaloneOf(ping));

/**
 * The line under the toolbar: which edition, and what publishing in it does. `standalone`: a server on
 * its own (standaloneOf), where one being prepared is seen nowhere until it is made live.
 */
export function editionLine(edition, standalone = false) {
  const { label, folder } = edition;
  const name = words('edition.name-state', { label, state: STATE_WORDS[edition.state] });
  // Shown other than its state's own (editions.md §8.6): where publishing puts a page then.
  const v = edition.visibility ?? null;
  // The live one in its own folder, stopped (§14.14): its folder is not served; the top may still send on.
  if (edition.state === 'live' && v === 'private' && typeof folder === 'string') return words('edition.line.live-stopped-folder', { label, folder });
  if (edition.state !== 'past' && v === 'private') {
    return edition.state === 'live' ? words('edition.line.live-stopped', { label }) : words('edition.line.private', { edition: name });
  }
  if (edition.state === 'live' && v === 'noindex') return words('edition.line.live-noindex', { edition: name });
  // On its own there is no preview site (standalone-editions.md §2.2, 2026-12-17): published, a page waits for the switch.
  if (edition.state === 'preparing' && standalone) return words('edition.line.preparing-alone', { edition: name });
  if (edition.state === 'preparing' && v === 'public') return words('edition.line.preparing-public', { edition: name });
  if (edition.state === 'preparing') return words('edition.line.preparing', { edition: name });
  // A past one in its own folder is edited as the live one (§14.3): publishing puts a page there.
  if (edition.state === 'past' && typeof folder === 'string') {
    if (v === 'private') return words('edition.line.past-private', { edition: name });
    if (edition.url) return words(v === 'noindex' ? 'edition.line.past-url-noindex' : 'edition.line.past-url', { edition: name, url: edition.url });
    return words(v === 'noindex' ? 'edition.line.past-folder-noindex' : 'edition.line.past-folder', { edition: name, folder });
  }
  if (edition.state === 'past') return words('edition.line.past', { edition: name });
  return words('edition.line.live', { edition: name });
}

/**
 * Where this page is when it is one of an edition's editor's pages (/e/<id>/editor/…): the server's
 * root as the address says it (the folder above e/, "/" or "/cms/") and the edition's id. Null at the
 * root and for a page not the editor's. The site's own screens and ways (the account, the settings,
 * the security, …) are the root's alone (standalone-editions.md §2.3): from here they are at the root.
 */
export function editionPageOf(pathname) {
  const m = /^(.*?\/)e\/([a-z0-9][a-z0-9-]{0,31})\/editor\/[^/]*$/.exec(String(pathname ?? ''));
  return m === null ? null : { root: m[1], id: m[2] };
}

/** One of the root's editor pages ($name, with its #… if any) as a link from the page at $pathname. */
export function rootPageHref(name, pathname) {
  const at = editionPageOf(pathname);
  return at === null ? name : `${at.root}editor/${name}`;
}

/**
 * The root's API from the page at $pathname: the site's own ways (the account, confirming who one is
 * again) are there alone, also from an edition's page (/e/<id>/editor/), whose "../api" is its edition's.
 */
export function rootApiOf(pathname) {
  const at = editionPageOf(pathname);
  return at === null ? '../api' : `${at.root}api`;
}

// What tells an edition from any other (Editions::keyOf): the time its row was made, and a mark of its
// data folder. A rename changes neither (edition-rename.md §3.4).
const KEY = /^[0-9]{1,16}-[0-9a-f]{12}$/;

/**
 * What tells the edition of a page at /e/<id>/editor/ from any other, as its ping says it (edition-rename.md
 * §3.4): only where the ping names that edition ($id, the page's) in the form the server writes; else null.
 */
export function editionKeyOf(ping, id) {
  const e = ping?.wge === 1 && ping.ok === true ? ping.edition : null;
  return e !== null && typeof e === 'object' && e.id === id && typeof e.key === 'string' && KEY.test(e.key) ? e.key : null;
}

/**
 * Whether a request to $url, from the page at $href, goes to that page's own edition's API (the page at
 * <root>e/<id>/editor/, the request under <root>e/<id>/api/ on the same origin): only those carry the
 * edition's key (edition-rename.md §3.4). The site's own ways at the root and another edition's: never.
 */
export function ownEditionApi(url, href) {
  let page;
  let target;
  try {
    page = new URL(href);
    target = new URL(url, page);
  } catch {
    return false;
  }
  const at = editionPageOf(page.pathname);
  return at !== null && target.origin === page.origin && target.pathname.startsWith(`${at.root}e/${at.id}/api/`);
}

// The edition this page was opened for (edition-rename.md §3.4): its key, kept from the first ping of
// its own edition this page reads, and never after (a ping read later may be of another edition that
// took the id meanwhile). Here rather than in a module of its own: every editor's page reads this one
// already, so a front that passes the editor's files one by one passes it too.
let openedKey = null;

/** Keeps the key of the edition this page (at /e/<id>/editor/) was opened for, from its first ping that says it. */
export function rememberEdition(ping, pathname = globalThis.location?.pathname) {
  if (openedKey !== null) return;
  const at = editionPageOf(pathname);
  if (at !== null) openedKey = editionKeyOf(ping, at.id);
}

/**
 * The header of a write that names an edition by its id at the server's root (/api/editions/<id>/…:
 * the editions' list, the theme's, types' and settings' pages; edition-rename.md §8.2): $key, the one the
 * list gave with the edition the screen shows. None where it is not one (a server before it, a front).
 */
export const keyHeaders = (key) => (typeof key === 'string' && KEY.test(key) ? { 'x-wge-edition-key': key } : {});

/**
 * The header a write to $url carries (edition-rename.md §3.4): the key of the edition this page was
 * opened for, where it goes to that edition's own API; else none. The server refuses a write whose
 * edition is not the one at that address now (409 edition-changed), and writes nothing.
 */
export function editionHeaders(url, href = globalThis.location?.href) {
  return openedKey !== null && ownEditionApi(url, href) ? { 'x-wge-edition-key': openedKey } : {};
}

/** The page at $href (an edition's editor's) at the edition's id now, $id: its hash kept; null where it is not one. */
export function renamedHref(href, id) {
  let url;
  try {
    url = new URL(href);
  } catch {
    return null;
  }
  const at = editionPageOf(url.pathname);
  if (at === null || !ID.test(String(id))) return null;
  url.pathname = `${at.root}e/${id}/editor/${url.pathname.slice(url.pathname.lastIndexOf('/') + 1)}`;
  return url.href;
}

// ------------------------------------------------------------ choosing the edition to edit (edition-switcher.md)

/**
 * The editor's screens an edition has of its own (Standalone::IN_EDITION): their ways are under
 * /e/<id>/. Every other screen is the site's, whose ways are at the root (nav-core.mjs).
 */
export const EDITION_OWN_FILES = new Set(['home.html', 'posts.html', 'terms.html', 'pages.html', 'data.html', 'parts.html', 'media.html', 'design.html']);

// The pages of one edition's files (editions.md §8.5): the edition is named after # (#e=<id>).
const FILES_PAGES = new Set(['theme.html', 'types.html']);

/**
 * Where the server's own ways are, from the editor's page: the folder above editor/, and above
 * e/<id>/ when the page is an edition's. Null when the page is not one of the editor's.
 */
export function serverRoot(pathname) {
  const m = /^(.*?\/)(?:e\/[a-z0-9][a-z0-9-]{0,31}\/)?editor\/[^/]*$/.exec(String(pathname ?? ''));
  return m === null ? null : m[1];
}

/**
 * The edition the page at $pathname shows, where the address says it: a page of one edition's files
 * the one named after # (#e=<id>, editions-core.mjs editionAbout), else the one of /e/<id>/editor/;
 * null where the address names none (the page is then the edition its ping names).
 */
export function shownEditionId(pathname, hash = '') {
  const file = String(pathname ?? '').split('/').pop();
  const named = FILES_PAGES.has(file) ? /^#(?:.*&)?e=([a-z0-9][a-z0-9-]{0,31})(?:&|$)/.exec(String(hash ?? ''))?.[1] : undefined;
  return named ?? editionPageOf(pathname)?.id ?? null;
}

/**
 * Where choosing the edition $target from the page at $pathname goes (edition-switcher.md §3): the same
 * screen in it where it has that screen, else its home. The page editor (index.html) goes to the list
 * it came from ($list: its back link's file, as editor.mjs sets it), else home. The pages of one
 * edition's files (theme.html, types.html) name it after #, as the editions' screen's links do: on a
 * server on its own the live one is the root's own (editions.mjs atRootHere). Null where the page is
 * not one of the editor's.
 */
export function switchHref(pathname, target, { standalone = false, list = null } = {}) {
  const root = serverRoot(pathname);
  if (root === null || !ID.test(String(target?.id))) return null;
  const file = String(pathname).split('/').pop();
  if (FILES_PAGES.has(file)) return standalone && target.state === 'live' ? `${root}editor/${file}` : `${root}editor/${file}#e=${target.id}`;
  const own = (name) => (EDITION_OWN_FILES.has(name) ? name : 'home.html');
  return `${root}e/${target.id}/editor/${file === 'index.html' ? own(list) : own(file)}`;
}

/**
 * How an edition is marked beside its name: `tone`, its state ("stopped" for the live one made
 * private: the site shows that it is stopped, editions.md §5.2); `private`, one other than the live
 * one made private; `readOnly`, a past one that cannot be changed (editable()).
 */
export function markOf(edition) {
  const isPrivate = edition.visibility === 'private';
  return {
    tone: edition.state === 'live' && isPrivate ? 'stopped' : edition.state,
    private: isPrivate && edition.state !== 'live',
    readOnly: !editable(edition),
  };
}

/**
 * Whether the line under the toolbar (editionLine) is shown: where it says more than the edition's
 * name and state beside it do. Not for the live one shown as by default (public), whose line says only that.
 */
export const lineShown = (edition) => edition !== null && !(edition.state === 'live' && (edition.visibility ?? 'public') === 'public');

/**
 * The editions of GET /api/editions as the menu shows them ({ id, label, state, visibility?, folder? },
 * editionOf's form), the rows in the form the server writes; null when it is not that answer.
 */
export function editionsOf(data) {
  if (data?.wge !== 1 || data.ok !== true || !Array.isArray(data.editions)) return null;
  return data.editions.map((e) => editionOf({ wge: 1, edition: e })).filter((e) => e !== null);
}

/**
 * The editor's page at /e/<id>/editor/… when it was opened without /e/<id> (editions.md §6): kept to
 * the edition it opened, it never saves into another one made live meanwhile. Null when it is
 * there already, or the address is not an editor's page.
 */
export function pinnedHref(href, edition) {
  if (edition === null) return null;
  const url = new URL(href);
  const m = /^(.*\/)editor\/([^/]*)$/.exec(url.pathname);
  if (m === null || /\/e\/[a-z0-9][a-z0-9-]{0,31}\/$/.test(m[1])) return null;
  url.pathname = `${m[1]}e/${edition.id}/editor/${m[2]}`;
  return url.href;
}
