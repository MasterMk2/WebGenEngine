// The admin screens' navigation on the left (docs/design/editor-ux.md §4.1.1), drawn into the
// screen's <nav id="admin-nav">: the items nav-core.mjs says for the person and the place, the
// screen's own marked (aria-current). An admin's screens show only when the server gives them, asked
// once a tab (sessionStorage; refused or no answer: not shown, and nothing said), so that a writer's
// and an editor's screens ask for none of them. The counts (unread messages, security) are asked each
// time. On a phone (640px and less) it folds under 「メニュー」 in the toolbar. It reads ping itself:
// a screen needs only this module, loaded before its own script (security-ui.mjs and operations-ui.mjs
// look for the element to leave the ways in to it).

import { editionOf } from './edition-core.mjs';
import { markWords } from './security-core.mjs';
import { cacheKey, currentOf, inquiriesLabel, NAV_ICONS, navItems, NAV_WORDS, questionsFor, roleOf } from './nav-core.mjs';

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

// Each question: whether the server gives that screen to this person ("yes", "no" or "unknown").
async function ask(name, ping) {
  switch (name) {
    // Its module loads (a front may not pass its files).
    case 'media': return import('./media-library.mjs').then(() => 'yes', () => 'no');
    case 'inquiries': return 'yes';
    case 'settings': case 'types': return given('../api/settings');
    case 'design': return given('../api/design');
    case 'plugins': return given('../api/plugins');
    case 'import': return given('../api/import');
    case 'cron': return given('../api/cron');
    case 'security': return 'yes';
    // Those ways are at the server's root, not under /e/<id>/ (editions-core.mjs).
    case 'editions': {
      const { serverRoot } = await import('./editions-core.mjs').catch(() => ({ serverRoot: () => null }));
      const root = serverRoot(location.pathname);
      return root === null ? 'no' : given(`${root}api/editions/${editionOf(ping).id}/settings`);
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

// An item's picture as an SVG element (made, not parsed: the policy's img-src takes no data: address),
// hidden from screen readers: the label beside it says what the item is.
const SVG = 'http://www.w3.org/2000/svg';
function icon(name) {
  const svg = document.createElementNS(SVG, 'svg');
  for (const [k, v] of Object.entries({ class: 'admin-nav-icon', viewBox: '0 0 24 24', 'aria-hidden': 'true', focusable: 'false' })) svg.setAttribute(k, v);
  for (const [tag, attrs] of NAV_ICONS[name] ?? NAV_ICONS.screen) {
    const part = document.createElementNS(SVG, tag);
    for (const [k, v] of Object.entries(attrs)) part.setAttribute(k, v);
    svg.append(part);
  }
  return svg;
}

// The label of an item (its words, without the picture), for the counts to write into.
const labelOf = (link) => link.querySelector('.admin-nav-label');

function draw(ping, answered, screens = []) {
  const here = currentOf(location.pathname, location.hash);
  const groups = new Map();
  for (const item of navItems(ping, answered, screens)) {
    if (!groups.has(item.group)) groups.set(item.group, []);
    groups.get(item.group).push(item);
  }
  const parts = [];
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
      const link = Object.assign(document.createElement('a'), { id: `nav-${item.id}`, href: item.href });
      link.append(icon(item.icon), Object.assign(document.createElement('span'), { className: 'admin-nav-label', textContent: item.label }));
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
    const data = await read('../api/inquiries/count');
    if (data?.ok === true) labelOf(inquiries).textContent = inquiriesLabel(data.unread);
  }
  const security = document.getElementById('nav-security');
  if (!security || roleOf(ping.account) !== 'admin') {
    summaryRead(null);
    return;
  }
  const summary = await read('../api/security/summary');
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
  const ping = await read('../api/ping');
  // Not signed in, not set up, no server: the screen's own script says so; nothing here, and no
  // empty column beside it.
  if (ping?.ok !== true) {
    document.body.classList.remove('with-nav');
    summaryRead(null);
    return new Set();
  }
  addToggle();
  const key = cacheKey(ping);
  const questions = questionsFor(ping);
  let answered = kept(key);
  // The plugins' screens this person may open (plugin-admin-ui.md §3.2), asked each time: a plugin
  // turned on or off shows at once. Only where plugins have a place, and for one signed in here.
  const screens = ping.plugins === true && ping.account ? read('../api/plugin-ui').then((d) => (d?.ok === true && Array.isArray(d.screens) ? d.screens : [])) : Promise.resolve([]);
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
