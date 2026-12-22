// What the pages that change one edition's files share (theme.html, types.html; docs/design/editions.md
// §8.5): opened from a row of the editions' screen, beside it (#e=<id> names the edition: one whose
// files are wrong cannot serve its own editor, and these pages are where they are put right), they call
// the server's own ways at its root (/api/editions/<id>/…, editions-core.mjs's serverRoot) and read the
// edition's own under /e/<id>/api/. A write may take long and its answer may not come (§6): then the
// list is read again until it tells whether the server is still at it, and the page reads what it wrote.
//
// The site on its own (Standalone.php; docs/design/site-settings.md §4) has no editions: there the same
// pages are about the one site, opened from the list of pages, and its ways are /api/theme and
// /api/types (its ping and pages as they are). Ping tells which: only there does it say who is signed in.
// #e=<id> always names an edition.

import { status, text } from './admin-dom.mjs';
import { editable, keyHeaders } from './edition-core.mjs';
import { answerOf, editionAbout, manageRefusal, readList, serverRoot } from './editions-core.mjs';
import { firstPing, isFirstPing } from './first-ping.mjs';
import { enrollNeeded, goToEnroll, goToLogin, loginNeeded, showAccount } from './session.mjs';
import { words, wordsLang } from './words.mjs';

export const root = serverRoot(location.pathname) ?? '../';
// The screen's language, for the server's own words (admin-english.md §4.3).
const langHeader = { 'x-wge-lang': wordsLang() };
const headers = { 'content-type': 'application/json', 'x-wge-request': '1', ...langHeader };
// Whether this is the site on its own: an edition's ways are then the site's own.
let single = false;
// Whether the editions are a server on its own's (the list's "standalone"): one being prepared has no
// preview site there (standalone-editions.md §2.2).
let standalone = false;
const EDITION_WAY = /^\/editions\/[a-z0-9][a-z0-9-]{0,31}(?=\/)/;
// The edition this page is about, as the list gave it when the page was opened (thisEdition): its writes
// carry its key, so that another edition given its id meanwhile refuses them (edition-rename.md §8.2).
let opened = null;

async function ask(url, body, key = null) {
  let code = 0;
  let data = null;
  try {
    const res = await fetch(url, body === undefined ? { cache: 'no-store', headers: langHeader } : { method: 'POST', cache: 'no-store', headers: { ...headers, ...keyHeaders(key) }, body: JSON.stringify(body) });
    code = res.status;
    data = await res.json().catch(() => null);
  } catch {
    code = 0;
  }
  return answerOf(code, data);
}

/**
 * The server's own way (<root>/api…): its answer, or a refusal in the same form ("no-answer" when none
 * came). On its own, an edition's way (/editions/<id>/theme) is the site's (/theme).
 */
export const call = (path, body) => ask(`${root}api${single ? path.replace(EDITION_WAY, '') : path}`, body,
  !single && opened !== null && EDITION_WAY.exec(path)?.[0] === `/editions/${opened.id}` ? opened.key ?? null : null);

/** An edition's own way (<root>/e/<id>/api…), read only; the site's own, on its own. */
export const callEdition = (id, path) => (single ? call(path) : ask(`${root}e/${id}/api${path}`));

// The page's first ping (first-ping.mjs) as ask() makes an answer (a copy each time).
const firstAnswer = () => firstPing().then((raw) => answerOf(raw?.status ?? 0, raw?.data === undefined || raw?.data === null ? null : structuredClone(raw.data)));

/**
 * callEdition(id, '/ping') as the page loads: the page's first ping where it is the same address (a
 * site on its own, the root's editor; first-ping.mjs, editor-ux.md §4.1.4), else asked.
 */
export const pingEdition = (id) => (isFirstPing(single ? `${root}api/ping` : `${root}e/${id}/api/ping`) ? firstAnswer() : callEdition(id, '/ping'));

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * When no answer came to a write, the list is read again until $check tells what happened ("done",
 * "not-done", "running", or null when it could not tell); about five minutes, then "unknown". On its
 * own there is no list: $check reads the file again as if no switch ran.
 */
export async function settle(check, onRunning) {
  for (let i = 0; i < 100; i++) {
    let list = { editions: [], switching: false, lastSwitch: null, viewLink: null, viewOff: null };
    if (!single) {
      const res = await call('/editions');
      if (res.ok !== true && ['forbidden', 'blocked', 'unauthenticated'].includes(res.reason)) return 'unknown';
      list = readList(res);
    }
    const outcome = await check(list);
    if (outcome === 'done' || outcome === 'not-done') return outcome;
    if (outcome === 'running') onRunning?.();
    await sleep(3000);
  }
  return 'unknown';
}

/**
 * The site on its own, when ping says it is (someone is signed in here): { id, label, state } for the
 * pages to read as an edition's, live; null when the page cannot go on (said on $line); undefined
 * behind a front (the editions, as before). Signed out, or the second step not set up: there first.
 */
async function thisSite(line, what) {
  // The page's first ping where it is the same address (the root's editor), asked once with the
  // navigation's (first-ping.mjs, editor-ux.md §4.1.4); an edition's editor asks the root's apart.
  const url = `${root}api/ping`;
  const ping = isFirstPing(url) ? await firstAnswer() : await ask(url);
  if (loginNeeded(ping)) await goToLogin();
  if (enrollNeeded(ping)) await goToEnroll();
  const account = ping?.account;
  if (account === null || typeof account !== 'object' || !Array.isArray(account.can)) return undefined;
  single = true;
  showAccount(account);
  // Back to the list of pages, where these are opened from (not the editions' screen).
  const back = document.querySelector('.toolbar a.link[href="editions.html"]');
  if (back !== null) {
    back.href = 'posts.html';
    back.textContent = words('edition.back-to-list');
  }
  if (!account.can.includes('admin')) {
    status(line, words('edition.admin-only', { what }), 'error');
    return null;
  }
  const label = ping.site === true && typeof ping.siteName === 'string' && ping.siteName !== '' ? ping.siteName
    : typeof ping.blogTitle === 'string' && ping.blogTitle !== '' ? ping.blogTitle : words('edition.this-site');
  document.title = words('edition.page-title', { label, what });
  return { id: 'site', label, state: 'live' };
}

/**
 * The edition this page is about, from the list: { id, label, state }; null when it cannot be had (said
 * on $line). The one named by #e=<id>, else the one of the page's address, else the live one. On its
 * own, the one site.
 */
export async function thisEdition(line, what) {
  if (editionAbout(location.hash, location.pathname) === null) {
    const site = await thisSite(line, what);
    if (site !== undefined) return site;
  }
  const res = await call('/editions');
  const list = readList(res);
  if (list === null) {
    status(line, res.reason === 'not-found' ? words('edition.none') : manageRefusal(res, words('nav.edition.failed')), 'error');
    return null;
  }
  standalone = list.standalone === true;
  const id = editionAbout(location.hash, location.pathname) ?? list.editions.find((x) => x.state === 'live')?.id;
  const e = list.editions.find((x) => x.id === id) ?? null;
  if (e === null) {
    status(line, words('edition.not-found'), 'error');
    return null;
  }
  document.title = words('edition.page-title', { label: e.label, what });
  // The first only: read again later, the list may give another edition that took the id.
  opened ??= e;
  return e;
}

/** The line under the heading: which edition, and what saving does to it. */
export function editionNote(e, what) {
  if (single) return text('p', 'edition-note', words('edition.note.site'));
  if (!editable(e)) return text('p', 'edition-note', words('edition.note.past', { what }));
  // A past one in its own folder is edited as the live one (editions.md §14.3).
  if (e.state === 'past') return text('p', 'edition-note', words('edition.note.past-folder', { folder: e.folder }));
  if (e.state === 'live') return text('p', 'edition-note', words('edition.note.live'));
  // On its own there is no preview site: its pages wait for the switch (standalone-editions.md §2.2).
  if (standalone) return text('p', 'edition-note', words('edition.note.preparing-alone'));
  return text('p', 'edition-note', words('edition.note.preparing'));
}

// Another edition named after # (the address changed in place): the page is opened anew for it.
window.addEventListener('hashchange', () => location.reload());

/** Leaving the page (or reloading it) with changes not saved asks first. */
export function holdWhile(dirty) {
  window.addEventListener('beforeunload', (event) => {
    if (!dirty()) return;
    event.preventDefault();
    event.returnValue = '';
  });
}
