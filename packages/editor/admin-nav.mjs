// The admin screens' navigation on the left (docs/design/editor-ux.md §4.1.1), drawn into the
// screen's <nav id="admin-nav">: the items nav-core.mjs says for the person and the place, the
// screen's own marked (aria-current). An admin's screens show only when the server gives them, asked
// once a tab (sessionStorage; refused or no answer: not shown, and nothing said), so that a writer's
// and an editor's screens ask for none of them. The counts (unread messages, security) are asked each
// time. On a phone (640px and less) it folds under 「メニュー」 in the toolbar. It reads ping itself
// (the page's first, shared with the screen's own script: first-ping.mjs):
// a screen needs only this module, loaded before its own script (security-ui.mjs and operations-ui.mjs
// look for the element to leave the ways in to it).

import { editionOf, editionPageOf, rememberEdition } from './edition-core.mjs';
import { firstPing } from './first-ping.mjs';
import { markWords } from './security-core.mjs';
import { cacheKey, currentOf, inquiriesLabel, navItems, NAV_WORDS, questionsFor, roleOf, rootScreensOf } from './nav-core.mjs';
import { navIcon } from './nav-icons.mjs';
import { keyName, opensFind } from './find-core.mjs';
import { words } from './words.mjs';

// A screen may leave the element out: it is made after the screen's toolbar, and the body takes the
// class that gives it its column (editor.css), before anything else runs.
let nav = document.getElementById('admin-nav');
const bar = document.querySelector('body > .toolbar');
if (!nav && bar) {
  nav = Object.assign(document.createElement('nav'), { className: 'admin-nav', id: 'admin-nav', hidden: true });
  bar.after(nav);
}
if (nav) document.body.classList.add('with-nav');

// An answer of the API's, or null (refused by something else, no answer).
async function read(url) {
  try {
    const res = await fetch(url, { cache: 'no-store' });
    const data = await res.json().catch(() => null);
    return data?.wge === 1 ? data : null;
  } catch {
    return null;
  }
}
// "yes" or "no" as the API answered; "unknown" without its answer (no answer, a front's page).
const given = async (url) => {
  const data = await read(url);
  return data === null ? 'unknown' : data.ok === true ? 'yes' : 'no';
};

// Where this page is: one of an edition's editor's (/e/<id>/editor/), or null.
const at = editionPageOf(location.pathname);
// The site's own ways, from this page (nav-core.mjs rootScreensOf): the root's from an edition's editor
// on a server on its own, else beside it as before.
const siteApi = (ping) => `${rootScreensOf(ping, at)?.root ?? '../'}api/`;

// Each question: whether the server gives that screen to this person ("yes", "no" or "unknown").
async function ask(name, ping) {
  const site = siteApi(ping);
  switch (name) {
    // Its module loads (a front may not pass its files).
    case 'media': return import('./media-library.mjs').then(() => 'yes', () => 'no');
    case 'inquiries': return 'yes';
    case 'settings': case 'types': return given(`${site}settings`);
    // The fonts: an edition's own (under /e/<id>/ too).
    case 'design': return given('../api/design');
    case 'plugins': return given(`${site}plugins`);
    case 'import': return given(`${site}import`);
    case 'cron': return given(`${site}cron`);
    case 'security': return 'yes';
    // Those ways are at the server's root, not under /e/<id>/ (editions-core.mjs).
    case 'editions': {
      const { serverRoot } = await import('./editions-core.mjs').catch(() => ({ serverRoot: () => null }));
      const root = serverRoot(location.pathname);
      if (root === null) return 'no';
      // A server on its own without editions yet: its list, given to admins only (standalone-editions.md §2.3).
      const edition = editionOf(ping);
      return given(edition === null ? `${root}api/editions` : `${root}api/editions/${edition.id}/settings`);
    }
    default: return 'no';
  }
}

// The answers kept for the tab, or null.
function kept(key) {
  try {
    const list = JSON.parse(sessionStorage.getItem(key) ?? 'null');
    return Array.isArray(list) && list.every((n) => typeof n === 'string') ? new Set(list) : null;
  } catch {
    return null;
  }
}

function keep(key, answered) {
  try {
    sessionStorage.setItem(key, JSON.stringify([...answered]));
  } catch {
    // Not kept (storage refused): asked again on the next screen.
  }
}

// What the navigation knows, for 「探して開く」 (find-open.mjs): the same screens as it shows.
let known = null;
const mac = typeof navigator !== 'undefined' && /mac|iphone|ipad/i.test(navigator.userAgentData?.platform ?? navigator.platform ?? '');

// 「探して開く」's box, its module loaded the first time it is asked for (a front may not pass it: then
// nothing happens, and the navigation is as before).
let finding = null;
function find() {
  if (known === null) return;
  finding ??= import('./find-open.mjs').catch(() => null);
  finding.then((m) => m?.openFind(() => known));
}

// The button at the top of the navigation: 「探して開く」 and its key, for those who do not know it.
function findButton() {
  const button = Object.assign(document.createElement('button'), { type: 'button', className: 'admin-nav-find', id: 'nav-find' });
  button.setAttribute('aria-keyshortcuts', mac ? 'Meta+K' : 'Control+K');
  const icon = navIcon('search');
  if (icon) button.append(icon);
  button.append(
    Object.assign(document.createElement('span'), { className: 'admin-nav-label', textContent: words('common.find.open') }),
    Object.assign(document.createElement('kbd'), { className: 'admin-nav-key', textContent: keyName(mac) }),
  );
  button.addEventListener('click', find);
  return button;
}

function draw(ping, answered, screens = []) {
  known = { ping, answered, screens, at };
  const here = currentOf(location.pathname, location.hash);
  const groups = new Map();
  for (const item of navItems(ping, answered, screens, at)) {
    if (!groups.has(item.group)) groups.set(item.group, []);
    groups.get(item.group).push(item);
  }
  const parts = [findButton()];
  let n = 0;
  for (const [group, items] of groups) {
    const list = document.createElement('ul');
    list.className = 'admin-nav-list';
    if (group !== '') {
      const head = Object.assign(document.createElement('p'), { className: 'admin-nav-head', id: `admin-nav-group-${n}`, textContent: group });
      list.setAttribute('aria-labelledby', head.id);
      parts.push(head);
    }
    n += 1;
    for (const item of items) {
      // The icon, then the words in their own element: the counts rewrite the words alone (labelOf).
      const link = Object.assign(document.createElement('a'), { id: `nav-${item.id}`, href: item.href });
      const icon = navIcon(item.icon);
      if (icon) link.append(icon);
      link.append(Object.assign(document.createElement('span'), { className: 'admin-nav-label', textContent: item.label }));
      if (item.id === here) link.setAttribute('aria-current', 'page');
      const li = document.createElement('li');
      li.append(link);
      list.append(li);
    }
    parts.push(list);
  }
  nav.replaceChildren(...parts);
  nav.hidden = false;
}

// An item's words, without its icon (the element the counts rewrite).
const labelOf = (link) => link.querySelector('.admin-nav-label') ?? link;

// On a phone: 「メニュー」 at the end of the toolbar opens it as a list of full rows (editor.css).
function addToggle() {
  const bar = document.querySelector('.toolbar');
  if (!bar || bar.querySelector('.nav-toggle')) return;
  const button = Object.assign(document.createElement('button'), { type: 'button', className: 'nav-toggle', textContent: NAV_WORDS.toggle });
  button.setAttribute('aria-expanded', 'false');
  button.setAttribute('aria-controls', 'admin-nav');
  button.addEventListener('click', () => {
    const open = button.getAttribute('aria-expanded') !== 'true';
    button.setAttribute('aria-expanded', String(open));
    nav.classList.toggle('open', open);
  });
  const end = bar.querySelector('.group.end');
  if (end) end.before(button);
  else bar.append(button);
}

let summaryRead = () => {};
/**
 * The security summary as the navigation read it (an admin's; the home says it too, without asking
 * again: a summary may start the files' check), or null where it was not asked.
 */
export const securitySummary = new Promise((resolve) => { summaryRead = resolve; });

// The counts, asked each time: the unread messages (editors and admins), the security mark (admins).
async function counts(ping) {
  const inquiries = document.getElementById('nav-inquiries');
  if (inquiries) {
    const data = await read(`${siteApi(ping)}inquiries/count`);
    if (data?.ok === true) labelOf(inquiries).textContent = inquiriesLabel(data.unread);
  }
  const security = document.getElementById('nav-security');
  if (!security || roleOf(ping.account) !== 'admin') {
    summaryRead(null);
    return;
  }
  const summary = await read(`${siteApi(ping)}security/summary`);
  summaryRead(summary);
  // Not this person's (signed out, the second step to set up): the item without a count.
  if (summary?.ok !== true && ['unauthenticated', 'forbidden', 'enroll'].includes(summary?.reason)) return;
  const failed = summary?.ok !== true;
  labelOf(security).textContent = markWords(failed ? null : summary, true);
  security.classList.toggle('alert', failed || summary.alerts > 0);
}

async function start() {
  if (!nav) {
    summaryRead(null);
    return new Set();
  }
  nav.setAttribute('aria-label', NAV_WORDS.name);
  // The page's first ping, asked once with the screen's own (first-ping.mjs, #386): as read() made it.
  const first = await firstPing();
  const ping = first?.data?.wge === 1 ? structuredClone(first.data) : null;
  // What tells the edition this page is for apart, kept from its first ping (edition-core.mjs).
  rememberEdition(ping);
  // Not signed in, not set up, no server: the screen's own script says so; nothing here, and no
  // empty column beside it.
  if (ping?.ok !== true) {
    document.body.classList.remove('with-nav');
    summaryRead(null);
    return new Set();
  }
  addToggle();
  // Ctrl+K (⌘K on a Mac) on any screen with the navigation, also from a field: the screens have no
  // other use of it (the editor's, Ctrl+K for a link, has no navigation).
  document.addEventListener('keydown', (e) => {
    if (!opensFind(e, mac) || document.querySelector('dialog[open]:not(.find-dialog)')) return;
    e.preventDefault();
    find();
  });
  const key = cacheKey(ping);
  const questions = questionsFor(ping);
  let answered = kept(key);
  // The plugins' screens this person may open (plugin-admin-ui.md §3.2), asked each time: a plugin
  // turned on or off shows at once. Only where plugins have a place, and for one signed in here.
  const screens = ping.plugins === true && ping.account ? read(`${siteApi(ping)}plugin-ui`).then((d) => (d?.ok === true && Array.isArray(d.screens) ? d.screens : [])) : Promise.resolve([]);
  if (answered === null) {
    draw(ping, new Set());
    const answers = await Promise.all(questions.map((q) => ask(q, ping)));
    answered = new Set(questions.filter((q, i) => answers[i] === 'yes'));
    // Kept only when the server answered each: one without an answer is asked again on the next screen.
    if (!answers.includes('unknown')) keep(key, answered);
  }
  draw(ping, answered, await screens);
  counts(ping);
  return answered;
}

/** The questions the server said yes to (home.mjs offers the import beside the first step). */
export const navReady = start();
