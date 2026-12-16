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

/**
 * The items in their order, in their groups (the first without a heading) and each with its icon's
 * name (nav-icons.mjs). `who` is what one must be able to do to have the item: everyone signed in
 * ("edit"), editors and admins ("publish"), admins ("admin"). `ask` names the question whose yes shows
 * it (questionsFor); without one, it shows for whoever `who` lets.
 */
export const NAV_ITEMS = [
  { id: 'home', href: 'home.html', label: words('nav.item.home'), group: '', icon: 'home', who: 'edit' },
  { id: 'list', href: 'posts.html', label: '', group: CONTENT, icon: 'document', who: 'edit' },
  { id: 'media', href: 'media.html', label: words('nav.item.media'), group: CONTENT, icon: 'image', who: 'edit', ask: 'media' },
  { id: 'inquiries', href: 'inquiries.html', label: words('nav.item.inquiries'), group: CONTENT, icon: 'mail', who: 'publish', ask: 'inquiries' },
  { id: 'theme', href: 'theme.html', label: words('nav.item.theme'), group: DESIGN, icon: 'palette', who: 'admin', ask: 'settings' },
  { id: 'design', href: 'design.html', label: words('nav.item.fonts'), group: DESIGN, icon: 'type', who: 'admin', ask: 'design' },
  { id: 'plugins', href: 'plugins.html', label: words('nav.item.plugins'), group: PLUGINS, icon: 'plug', who: 'admin', ask: 'plugins' },
  { id: 'settings', href: 'settings.html', label: words('nav.item.settings'), group: SETTINGS, icon: 'sliders', who: 'admin', ask: 'settings' },
  { id: 'types', href: 'types.html', label: words('nav.item.types'), group: SETTINGS, icon: 'database', who: 'admin', ask: 'types' },
  { id: 'editions', href: 'editions.html', label: words('nav.item.editions'), group: SETTINGS, icon: 'calendar', who: 'admin', ask: 'editions' },
  { id: 'redirects', href: 'redirects.html', label: words('nav.item.redirects'), group: SETTINGS, icon: 'redirect', who: 'admin', ask: 'import' },
  { id: 'security', href: 'security.html', label: words('nav.item.security'), group: SETTINGS, icon: 'shield', who: 'admin', ask: 'security' },
  { id: 'operations', href: 'operations.html', label: words('nav.item.operations'), group: TOOLS, icon: 'history', who: 'admin', ask: 'cron' },
  { id: 'source', href: 'source.html', label: words('nav.item.source'), group: TOOLS, icon: 'arrows-up-down', who: 'admin', ask: 'settings' },
  { id: 'import', href: 'import.html', label: words('nav.item.import'), group: TOOLS, icon: 'download', who: 'admin', ask: 'import' },
];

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
 * - editions: an edition's settings at the server's root, for an edition; for an admin's own account
 *   on a server on its own, its list of editions (it may make the first, standalone-editions.md §2.3)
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
  if (editionOf(ping) !== null || (own && ping?.site === true)) asks.push('editions');
  return asks;
}

// A plugin's id (Plugins::ID), as its screen's address and item take it.
const PLUGIN_ID = /^[a-z][a-z0-9-]{0,31}$/;

/**
 * The plugins' screens as items (plugin-admin-ui.md §3.2), from GET /api/plugin-ui's rows: those the
 * server gives this person (it gives one only the screens one may open), in the plugins' ids' order,
 * each under its plugin's label as given (the page writes it as text), in the group 「プラグイン」.
 */
function screenItems(screens) {
  const group = PLUGINS;
  return (Array.isArray(screens) ? screens : [])
    .filter((s) => s && typeof s.id === 'string' && PLUGIN_ID.test(s.id) && typeof s.label === 'string' && s.label !== '')
    .sort((a, b) => (a.id < b.id ? -1 : a.id > b.id ? 1 : 0))
    .map((s) => ({ id: `plugin-ui-${s.id}`, href: `plugin-ui.html#id=${s.id}`, label: s.label, group, icon: 'screen' }));
}

/**
 * The screens an edition's editor (/e/<id>/editor/) has of its own: their ways are under /e/<id>/
 * (Standalone::IN_EDITION). Every other item is a screen of the site's, whose ways are at the root.
 */
const EDITION_OWN = ['home', 'list', 'media', 'design'];

/**
 * Where the site's own screens are for the page at `at` (edition-core.mjs editionPageOf: null at the
 * root), on a server on its own (ping with an account; behind a front, as before): null where nothing
 * changes; else {root, live}: asked of the root (`root`, the server's root's address), shown as links
 * to it when the edition is the live one (the root is the live site), and not shown in a preparing or
 * a past one, which they are not about (standalone-editions.md §2.3, 2026-12-16). The editions' list
 * is the root's in either. Under the live one's address (where the root's list and editor go, edition-
 * core.mjs pinnedHref) ping names the live one as the root's does (2026-12-17); a server before that
 * named none there, which is the live one too.
 */
export function rootScreensOf(ping, at) {
  if (!ping?.account || !at || typeof at.root !== 'string') return null;
  return { root: at.root, live: (editionOf(ping)?.state ?? 'live') === 'live' };
}

/**
 * Where a screen reads what is the site's, not an edition's (cron's state, the security summary, the
 * messages' count, who has a page open), and the site's screens it links to, for the page at `at`
 * (as rootScreensOf): {api, page(name)}, `api` without its last "/" (session.mjs call's base). Beside
 * the page as before at the root and behind a front; the root's under the live one's address (its
 * pages are the root's, so who has which page open is the root's too); null in a preparing or a past
 * one's editor, where none of it is shown (standalone-editions.md §2.4, 2026-12-17).
 */
export function siteWaysOf(ping, at) {
  const rooted = rootScreensOf(ping, at);
  if (rooted === null) return { api: '../api', page: (name) => name };
  if (!rooted.live) return null;
  return { api: `${rooted.root}api`, page: (name) => `${rooted.root}editor/${name}` };
}

/**
 * The items to show, in their order, for this person and place: those `who` lets whose question (if
 * any) answered yes ($answered, a set of the questions' names), and the plugins' screens (`screens`,
 * GET /api/plugin-ui's rows) in the group 「プラグイン」 after the plugins' own item, or where that
 * group would be when the item is not there (§3.2). Each {id, href, label, group, icon}. On a page of an
 * edition's editor (`at`, see rootScreensOf), the site's screens are the root's, or not shown.
 */
export function navItems(ping, answered, screens = [], at = null) {
  const role = roleOf(ping?.account);
  const yes = answered instanceof Set ? answered : new Set(answered ?? []);
  const items = NAV_ITEMS
    .filter((item) => mayHave(role, item.who) && (item.ask === undefined || yes.has(item.ask)))
    .map(({ id, href, label, group, icon }) => ({ id, href, label: id === 'list' ? listLabel(ping) : label, group, icon }));
  const plugins = screenItems(screens);
  const own = items.findLastIndex((item) => item.group === PLUGINS);
  const after = items.findIndex((item) => item.group === SETTINGS || item.group === TOOLS);
  const place = own !== -1 ? own + 1 : after !== -1 ? after : items.length;
  const all = [...items.slice(0, place), ...plugins, ...items.slice(place)];
  const rooted = rootScreensOf(ping, at);
  if (rooted === null) return all;
  return all
    .filter((item) => EDITION_OWN.includes(item.id) || item.id === 'editions' || rooted.live)
    .map((item) => (EDITION_OWN.includes(item.id) ? item : { ...item, href: `${rooted.root}editor/${item.href}` }));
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
