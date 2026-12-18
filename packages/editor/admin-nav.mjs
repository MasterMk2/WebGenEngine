// The admin screens' navigation on the left (docs/design/admin-ia-redesign.md), drawn into the
// screen's <nav id="admin-nav">, plus the contextual sub-tabs bar (.page-tabs) for grouped screens,
// the unified 「サイトを見る」 link in the toolbar, and the edition being edited beside the site's name
// with the menu to choose another (edition-menu.mjs, docs/design/edition-switcher.md).

import { editionOf, editionPageOf, rememberEdition } from './edition-core.mjs';
import { drawEditionMenu } from './edition-menu.mjs';
import { apiAnswerOf, firstPing } from './first-ping.mjs';
import { markWords } from './security-core.mjs';
import { cacheKey, currentOf, inquiriesLabel, navItems, NAV_WORDS, questionsFor, roleOf, rootScreensOf, subTabsFor } from './nav-core.mjs';
import { navIcon } from './nav-icons.mjs';
import { keyName, opensFind } from './find-core.mjs';
import { words } from './words.mjs';

let nav = document.getElementById('admin-nav');
const bar = document.querySelector('body > .toolbar');
if (!nav && bar) {
  nav = Object.assign(document.createElement('nav'), { className: 'admin-nav', id: 'admin-nav', hidden: true });
  bar.after(nav);
}
if (nav) document.body.classList.add('with-nav');

async function read(url) {
  try {
    const res = await fetch(url, { cache: 'no-store' });
    const data = await res.json().catch(() => null);
    return data?.wge === 1 ? data : null;
  } catch {
    return null;
  }
}

const given = async (url) => {
  const data = await read(url);
  return data === null ? 'unknown' : data.ok === true ? 'yes' : 'no';
};

const at = editionPageOf(location.pathname);
const siteApi = (ping) => `${rootScreensOf(ping, at)?.root ?? '../'}api/`;

async function ask(name, ping) {
  const site = siteApi(ping);
  switch (name) {
    case 'media': return import('./media-library.mjs').then(() => 'yes', () => 'no');
    case 'inquiries': return 'yes';
    case 'users': return 'yes';
    case 'settings': case 'types': return given(`${site}settings`);
    case 'design': return given('../api/design');
    case 'plugins': return given(`${site}plugins`);
    case 'import': return given(`${site}import`);
    case 'cron': return given(`${site}cron`);
    case 'security': return 'yes';
    case 'editions': {
      const { serverRoot } = await import('./editions-core.mjs').catch(() => ({ serverRoot: () => null }));
      const root = serverRoot(location.pathname);
      if (root === null) return 'no';
      const edition = editionOf(ping);
      return given(edition === null ? `${root}api/editions` : `${root}api/editions/${edition.id}/settings`);
    }
    default: return 'no';
  }
}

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
    // Storage refused: asked again on the next screen.
  }
}

let known = null;
const mac = typeof navigator !== 'undefined' && /mac|iphone|ipad/i.test(navigator.userAgentData?.platform ?? navigator.platform ?? '');

let finding = null;
function find() {
  if (known === null) return;
  finding ??= import('./find-open.mjs').catch(() => null);
  finding.then((m) => m?.openFind(() => known));
}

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

function drawSubTabs(ping, answered) {
  const tabs = subTabsFor(location.pathname, ping, answered, at);
  let el = document.getElementById('page-tabs');
  if (tabs.length === 0) {
    el?.remove();
    return;
  }
  if (!el) {
    const main = document.querySelector('body > main:not([hidden])') ?? document.querySelector('body > main');
    if (!main) return;
    el = Object.assign(document.createElement('nav'), { className: 'page-tabs', id: 'page-tabs' });
    el.setAttribute('aria-label', NAV_WORDS.tabs);
    main.prepend(el);
  }
  const list = document.createElement('ul');
  list.className = 'page-tabs-list';
  for (const t of tabs) {
    const a = Object.assign(document.createElement('a'), { href: t.href, textContent: t.label });
    if (t.current) a.setAttribute('aria-current', 'page');
    const li = document.createElement('li');
    li.append(a);
    list.append(li);
  }
  el.replaceChildren(list);
}

// Unified 「サイトを見る」 link in the toolbar when the screen does not already have one.
function ensureViewSite(ping) {
  if (!bar || typeof ping?.siteUrl !== 'string' || !/^https?:\/\//.test(ping.siteUrl)) return;
  if (document.getElementById('view-site')) return;
  let end = bar.querySelector('.group.end');
  if (!end) {
    end = Object.assign(document.createElement('div'), { className: 'group end' });
    const account = bar.querySelector('.account');
    if (account) account.before(end);
    else bar.append(end);
  }
  const link = Object.assign(document.createElement('a'), {
    id: 'view-site',
    className: 'link',
    href: ping.siteUrl,
    target: '_blank',
    rel: 'noopener',
    textContent: NAV_WORDS.viewSite,
  });
  end.append(link);
}

function draw(ping, answered, screens = []) {
  known = { ping, answered, screens, at };
  const items = navItems(ping, answered, screens, at);
  const rawHere = currentOf(location.pathname, location.hash);
  // In a preparing/past edition, design.html and editions.html stand as their own nav items.
  const ids = new Set(items.map((i) => i.id));
  const here = rawHere && ids.has(rawHere)
    ? rawHere
    : rawHere === 'theme' && ids.has('design')
      ? 'design'
      : rawHere === 'settings' && ids.has('editions')
        ? 'editions'
        : rawHere;
  const groups = new Map();
  for (const item of items) {
    if (!groups.has(item.group)) groups.set(item.group, []);
    groups.get(item.group).push(item);
  }
  const parts = [findButton()];
  let n = 0;
  for (const [group, groupItems] of groups) {
    const list = document.createElement('ul');
    list.className = 'admin-nav-list';
    if (group !== '') {
      const head = Object.assign(document.createElement('p'), { className: 'admin-nav-head', id: `admin-nav-group-${n}`, textContent: group });
      list.setAttribute('aria-labelledby', head.id);
      parts.push(head);
    }
    n += 1;
    for (const item of groupItems) {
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
  drawSubTabs(ping, answered);
}

const labelOf = (link) => link.querySelector('.admin-nav-label') ?? link;

function addToggle() {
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
export const securitySummary = new Promise((resolve) => { summaryRead = resolve; });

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
  // The page's first ping, asked once with the screen's own (first-ping.mjs, #386).
  const ping = apiAnswerOf(await firstPing());
  rememberEdition(ping);
  if (ping?.ok !== true) {
    document.body.classList.remove('with-nav');
    summaryRead(null);
    return new Set();
  }
  addToggle();
  ensureViewSite(ping);
  if (bar) drawEditionMenu(ping, { after: bar.querySelector(':scope > .page-name') ?? bar.querySelector(':scope > .brand'), admin: roleOf(ping.account) === 'admin' });
  document.addEventListener('keydown', (e) => {
    if (!opensFind(e, mac) || document.querySelector('dialog[open]:not(.find-dialog)')) return;
    e.preventDefault();
    find();
  });
  const key = cacheKey(ping);
  const questions = questionsFor(ping);
  let answered = kept(key);
  const screens = ping.plugins === true && ping.account ? read(`${siteApi(ping)}plugin-ui`).then((d) => (d?.ok === true && Array.isArray(d.screens) ? d.screens : [])) : Promise.resolve([]);
  if (answered === null) {
    draw(ping, new Set());
    const answers = await Promise.all(questions.map((q) => ask(q, ping)));
    answered = new Set(questions.filter((q, i) => answers[i] === 'yes'));
    if (!answers.includes('unknown')) keep(key, answered);
  }
  draw(ping, answered, await screens);
  counts(ping);
  return answered;
}

export const navReady = start();
