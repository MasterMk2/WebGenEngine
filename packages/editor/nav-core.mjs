// The admin screens' navigation on the left (docs/design/editor-ux.md §4.1.1): which items, for whom,
// in which group and under which names. The judgement alone, tested in node (nav-core.test.mjs);
// admin-nav.mjs draws it and asks the server which screens it gives.

import { editionOf } from './edition-core.mjs';
import { words } from './words.mjs';

const CONTENT = words('nav.group.content');
const DESIGN = words('nav.group.design');
const PLUGINS = words('nav.group.plugins');
const SETTINGS = words('nav.group.settings');
const TOOLS = words('nav.group.tools');

/** The groups in their order (the first without a heading); the items are drawn group by group. */
const GROUPS = ['', CONTENT, DESIGN, PLUGINS, SETTINGS, TOOLS];

/**
 * The items in their order. `who` is what one must be able to do to have the item: everyone signed in
 * ("edit"), editors and admins ("publish"), admins ("admin"). `ask` names the question whose yes shows
 * it (questionsFor); without one, it shows for whoever `who` lets. `icon` names its picture (NAV_ICONS).
 */
export const NAV_ITEMS = [
  { id: 'home', href: 'home.html', label: words('nav.item.home'), group: '', icon: 'home', who: 'edit' },
  { id: 'list', href: 'posts.html', label: '', group: CONTENT, icon: 'list', who: 'edit' },
  { id: 'media', href: 'media.html', label: words('nav.item.media'), group: CONTENT, icon: 'media', who: 'edit', ask: 'media' },
  { id: 'inquiries', href: 'inquiries.html', label: words('nav.item.inquiries'), group: CONTENT, icon: 'inquiries', who: 'publish', ask: 'inquiries' },
  { id: 'theme', href: 'theme.html', label: words('nav.item.theme'), group: DESIGN, icon: 'theme', who: 'admin', ask: 'settings' },
  { id: 'design', href: 'design.html', label: words('nav.item.fonts'), group: DESIGN, icon: 'fonts', who: 'admin', ask: 'design' },
  { id: 'plugins', href: 'plugins.html', label: words('nav.item.plugins'), group: PLUGINS, icon: 'plugins', who: 'admin', ask: 'plugins' },
  { id: 'settings', href: 'settings.html', label: words('nav.item.settings'), group: SETTINGS, icon: 'settings', who: 'admin', ask: 'settings' },
  { id: 'types', href: 'types.html', label: words('nav.item.types'), group: SETTINGS, icon: 'types', who: 'admin', ask: 'types' },
  { id: 'editions', href: 'editions.html', label: words('nav.item.editions'), group: SETTINGS, icon: 'editions', who: 'admin', ask: 'editions' },
  { id: 'redirects', href: 'redirects.html', label: words('nav.item.redirects'), group: SETTINGS, icon: 'redirects', who: 'admin', ask: 'import' },
  { id: 'security', href: 'security.html', label: words('nav.item.security'), group: SETTINGS, icon: 'security', who: 'admin', ask: 'security' },
  { id: 'operations', href: 'operations.html', label: words('nav.item.operations'), group: TOOLS, icon: 'operations', who: 'admin', ask: 'cron' },
  { id: 'source', href: 'source.html', label: words('nav.item.source'), group: TOOLS, icon: 'source', who: 'admin', ask: 'settings' },
  { id: 'import', href: 'import.html', label: words('nav.item.import'), group: TOOLS, icon: 'import', who: 'admin', ask: 'import' },
];

/**
 * Each item's picture: line drawings on a 24×24 grid, in the text's colour (admin-nav.mjs draws them as
 * SVG elements, hidden from screen readers; the label says what the item is). Each part is
 * [element, attributes]. Drawn for WebGenEngine, from no icon set. `screen` is every plugin's screen's:
 * a plugin gives no picture of its own.
 */
export const NAV_ICONS = {
  home: [['path', { d: 'M3 10.5 12 3l9 7.5' }], ['path', { d: 'M5 9v12h14V9' }], ['path', { d: 'M10 21v-6h4v6' }]],
  list: [['path', { d: 'M14 3H6v18h12V7z' }], ['path', { d: 'M14 3v4h4' }], ['path', { d: 'M9 12h6M9 16h6' }]],
  media: [['rect', { x: '3', y: '4', width: '18', height: '16', rx: '2' }], ['circle', { cx: '9', cy: '10', r: '1.5' }], ['path', { d: 'm21 16-5-5-9 9' }]],
  inquiries: [['rect', { x: '3', y: '5', width: '18', height: '14', rx: '2' }], ['path', { d: 'm3 7 9 6 9-6' }]],
  theme: [['path', { d: 'M12 3a9 9 0 1 0 0 18c1.1 0 1.5-.8 1.5-1.5 0-.9-.7-1.3-.7-2.2 0-.8.7-1.3 1.5-1.3H17a4 4 0 0 0 4-4C21 6.8 17 3 12 3z' }],
    ['circle', { cx: '7.5', cy: '11', r: '1' }], ['circle', { cx: '10.5', cy: '7', r: '1' }], ['circle', { cx: '15', cy: '7.5', r: '1' }]],
  fonts: [['path', { d: 'm3 19 5-14h1l5 14M5 14h7' }], ['circle', { cx: '18', cy: '16.5', r: '2.5' }], ['path', { d: 'M20.5 13v6' }]],
  plugins: [['path', { d: 'M9 3v5M15 3v5' }], ['path', { d: 'M6 8h12v3a6 6 0 0 1-12 0z' }], ['path', { d: 'M12 17v4' }]],
  screen: [['rect', { x: '3', y: '4', width: '18', height: '16', rx: '2' }], ['path', { d: 'M3 9h18' }], ['path', { d: 'M7 13h4M7 16h7' }]],
  settings: [['path', { d: 'M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12' }], ['circle', { cx: '16', cy: '6', r: '2' }], ['circle', { cx: '10', cy: '12', r: '2' }], ['circle', { cx: '18', cy: '18', r: '2' }]],
  types: [['ellipse', { cx: '12', cy: '6', rx: '7', ry: '3' }], ['path', { d: 'M5 6v12c0 1.7 3.1 3 7 3s7-1.3 7-3V6' }], ['path', { d: 'M5 12c0 1.7 3.1 3 7 3s7-1.3 7-3' }]],
  editions: [['rect', { x: '3', y: '5', width: '18', height: '16', rx: '2' }], ['path', { d: 'M3 10h18M8 3v4M16 3v4' }]],
  redirects: [['path', { d: 'M4 20v-7a4 4 0 0 1 4-4h12' }], ['path', { d: 'm15 4 5 5-5 5' }]],
  security: [['path', { d: 'M12 3 4 6v6c0 4.5 3.4 8 8 9 4.6-1 8-4.5 8-9V6z' }], ['path', { d: 'm9 12 2 2 4-4' }]],
  operations: [['path', { d: 'M3 12a9 9 0 1 0 3-6.7' }], ['path', { d: 'M3 4v4h4' }], ['path', { d: 'M12 7v5l3 2' }]],
  source: [['path', { d: 'M7 4v14M3 14l4 4 4-4' }], ['path', { d: 'M17 20V6M13 10l4-4 4 4' }]],
  import: [['path', { d: 'M12 3v12M7 10l5 5 5-5' }], ['path', { d: 'M4 17v4h16v-4' }]],
};

/**
 * The screens with the navigation and the item each is (terms.html is the list's: categories are posts'
 * business; rules.html, the forms' rules, is the messages' screen's, where it is opened from).
 */
const SCREENS = {
  'home.html': 'home', 'posts.html': 'list', 'terms.html': 'list', 'media.html': 'media', 'inquiries.html': 'inquiries', 'rules.html': 'inquiries',
  'theme.html': 'theme', 'design.html': 'design', 'plugins.html': 'plugins', 'security.html': 'security', 'settings.html': 'settings',
  'types.html': 'types', 'editions.html': 'editions', 'redirects.html': 'redirects', 'operations.html': 'operations',
  'source.html': 'source', 'import.html': 'import',
};

/** What the site is, from ping: "blog" (a blog alone), "site", "both" (a site with its blog) or "plain" (no kind chosen). */
export function placeOf(ping) {
  if (ping?.site === true) return ping.blog === true ? 'both' : 'site';
  return ping?.blog === true ? 'blog' : 'plain';
}

/** The list's name, as posts.html calls itself there. */
export function listLabel(ping) {
  return { blog: words('nav.list.posts'), plain: words('nav.list.posts'), site: words('nav.list.pages'), both: words('nav.list.both') }[placeOf(ping)];
}

/**
 * What the person may do: "admin", "publish" or "edit". Behind a front there is no account in ping, and
 * WebGenEngine does not know who is an admin: "admin", so that the screens the front gives are asked
 * for, as the list of pages did (posts-core.mjs mayBeAdmin). The server refuses what one may not do anyway.
 */
export function roleOf(account) {
  if (!Array.isArray(account?.can)) return 'admin';
  if (account.can.includes('admin')) return 'admin';
  return account.can.includes('publish') ? 'publish' : 'edit';
}

const RANK = { edit: 0, publish: 1, admin: 2 };
const mayHave = (role, who) => RANK[role] >= RANK[who];

/**
 * The questions to ask the server for this person and place, each a screen it may give: none of an
 * admin's for one who is not one (a writer's and an editor's screens ask nothing of them).
 * - media: its module loads (a front may not pass its files)
 * - inquiries: a site with its address on its own (where its forms send)
 * - settings, import: on its own (behind a front there is no account, and these are not asked)
 * - design, cron: asked of an admin, or behind a front
 * - plugins: where the operator made a place for them (ping.plugins)
 * - types: the settings' yes, for a site
 * - editions: an edition's settings at the server's root, for an edition
 * - security: an admin's account (its count is the security mark's, security-ui.mjs)
 */
export function questionsFor(ping) {
  const role = roleOf(ping?.account);
  const own = Boolean(ping?.account);
  const asks = ['media'];
  if (own && mayHave(role, 'publish') && typeof ping?.siteUrl === 'string') asks.push('inquiries');
  if (role !== 'admin') return asks;
  asks.push('design', 'cron');
  if (own) asks.push('settings', 'import', 'security');
  if (own && ping?.site === true) asks.push('types');
  if (ping?.plugins === true) asks.push('plugins');
  if (editionOf(ping) !== null) asks.push('editions');
  return asks;
}

// A plugin's id (Plugins::ID), as its screen's address and item take it.
const PLUGIN_ID = /^[a-z][a-z0-9-]{0,31}$/;

/**
 * The plugins' screens as items (plugin-admin-ui.md §3.2), from GET /api/plugin-ui's rows: those the
 * server gives this person (it gives one only the screens one may open), in the plugins' ids' order,
 * each under its plugin's label as given (the page writes it as text), in the group 「プラグイン」,
 * after the item of the plugins' own screen (an admin's).
 */
function screenItems(screens) {
  return (Array.isArray(screens) ? screens : [])
    .filter((s) => s && typeof s.id === 'string' && PLUGIN_ID.test(s.id) && typeof s.label === 'string' && s.label !== '')
    .sort((a, b) => (a.id < b.id ? -1 : a.id > b.id ? 1 : 0))
    .map((s) => ({ id: `plugin-ui-${s.id}`, href: `plugin-ui.html#id=${s.id}`, label: s.label, group: PLUGINS, icon: 'screen' }));
}

/**
 * The items to show, in their order, for this person and place: those `who` lets whose question (if
 * any) answered yes ($answered, a set of the questions' names), and the plugins' screens (`screens`,
 * GET /api/plugin-ui's rows) in the group 「プラグイン」 (§3.2), group by group in GROUPS' order.
 * Each {id, href, label, group, icon}.
 */
export function navItems(ping, answered, screens = []) {
  const role = roleOf(ping?.account);
  const yes = answered instanceof Set ? answered : new Set(answered ?? []);
  const items = NAV_ITEMS
    .filter((item) => mayHave(role, item.who) && (item.ask === undefined || yes.has(item.ask)))
    .map(({ id, href, label, group, icon }) => ({ id, href, label: id === 'list' ? listLabel(ping) : label, group, icon }));
  // A stable sort: within a group, the items keep their order, the plugins' screens after the plugins' item.
  return [...items, ...screenItems(screens)].sort((a, b) => GROUPS.indexOf(a.group) - GROUPS.indexOf(b.group));
}

/**
 * The item of the screen at `pathname` (its last name), for aria-current; null for a screen without the
 * navigation. A plugin's screen (plugin-ui.html#id=<id>) is its own item, by `hash`.
 */
export function currentOf(pathname, hash = '') {
  const name = String(pathname ?? '').split('/').pop() || '';
  if (name === 'plugin-ui.html') {
    const m = /^#id=([a-z][a-z0-9-]{0,31})$/.exec(String(hash ?? ''));
    return m ? `plugin-ui-${m[1]}` : null;
  }
  return SCREENS[name] ?? null;
}

/**
 * Where the answers are kept for the tab (sessionStorage): by the person, what they may do, the place,
 * whether plugins have a place and the edition, so that another person or another edition in the same
 * tab asks again. The counts (unread, security) are never kept.
 */
export function cacheKey(ping) {
  const a = ping?.account;
  return ['wge-nav', typeof a?.name === 'string' ? a.name : '', roleOf(a), placeOf(ping), ping?.plugins === true ? 'p' : '', editionOf(ping)?.id ?? ''].join(':');
}

/** The words of the item for the messages from the forms, with how many are unread. */
export function inquiriesLabel(unread) {
  return Number.isInteger(unread) && unread > 0 ? words('nav.item.inquiries-unread', { count: unread }) : words('nav.item.inquiries');
}

/** The words of the navigation's own controls. */
export const NAV_WORDS = { name: words('nav.name'), toggle: words('nav.toggle') };
