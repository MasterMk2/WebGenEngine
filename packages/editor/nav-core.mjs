// The admin screens' navigation on the left (docs/design/admin-ia-redesign.md): which items,
// for whom, in which group and under which names, plus the sub-tabs shared across grouped screens.
// The judgement alone, tested in node (nav-core.test.mjs); admin-nav.mjs draws it.

import { editionOf } from './edition-core.mjs';
import { words } from './words.mjs';

const CONTENT = words('nav.group.content');
const DESIGN = words('nav.group.design');
const PLUGINS = words('nav.group.plugins');
const ADMIN = words('nav.group.admin');

/**
 * The canonical top-level items in their order and groups (the first without a heading), each with
 * its icon's name (nav-icons.mjs). `who`: everyone signed in ("edit"), editors and admins
 * ("publish"), admins ("admin").
 */
export const NAV_ITEMS = [
  { id: 'home', href: 'home.html', label: words('nav.item.home'), group: '', icon: 'home', who: 'edit' },
  { id: 'posts', href: 'posts.html', label: words('nav.item.posts'), group: CONTENT, icon: 'document', who: 'edit' },
  { id: 'pages', href: 'pages.html', label: words('nav.item.pages'), group: CONTENT, icon: 'files', who: 'edit' },
  { id: 'data', href: 'data.html', label: words('nav.item.data'), group: CONTENT, icon: 'database', who: 'edit' },
  { id: 'media', href: 'media.html', label: words('nav.item.media'), group: CONTENT, icon: 'image', who: 'edit', ask: 'media' },
  { id: 'inquiries', href: 'inquiries.html', label: words('nav.item.inquiries'), group: CONTENT, icon: 'mail', who: 'publish', ask: 'inquiries' },
  { id: 'parts', href: 'parts.html', label: words('nav.item.parts'), group: DESIGN, icon: 'layers', who: 'edit' },
  { id: 'theme', href: 'theme.html', label: words('nav.item.theme'), group: DESIGN, icon: 'palette', who: 'admin' },
  { id: 'plugins', href: 'plugins.html', label: words('nav.item.plugins'), group: PLUGINS, icon: 'plug', who: 'admin', ask: 'plugins' },
  { id: 'users', href: 'users.html', label: words('nav.item.users'), group: ADMIN, icon: 'users', who: 'admin', ask: 'users' },
  { id: 'security', href: 'security.html', label: words('nav.item.security'), group: ADMIN, icon: 'shield', who: 'admin', ask: 'security' },
  { id: 'settings', href: 'settings.html', label: words('nav.item.settings'), group: ADMIN, icon: 'sliders', who: 'admin' },
  { id: 'operations', href: 'operations.html', label: words('nav.item.system'), group: ADMIN, icon: 'history', who: 'admin' },
];

/**
 * The screens with the navigation and the top-level nav item each belongs to. Grouped child screens
 * (terms, types, rules, design, redirects, editions, source, import) highlight their parent item
 * and show a shared top tab bar (subTabsFor).
 */
const SCREENS = {
  'home.html': 'home',
  'posts.html': 'posts',
  'terms.html': 'posts',
  'pages.html': 'pages',
  'data.html': 'data',
  'types.html': 'data',
  'media.html': 'media',
  'inquiries.html': 'inquiries',
  'rules.html': 'inquiries',
  'parts.html': 'parts',
  'theme.html': 'theme',
  'design.html': 'theme',
  'plugins.html': 'plugins',
  'users.html': 'users',
  'security.html': 'security',
  'settings.html': 'settings',
  'redirects.html': 'settings',
  'editions.html': 'settings',
  'operations.html': 'operations',
  'source.html': 'operations',
  'import.html': 'operations',
};

/** What the site is, from ping: "blog" (a blog alone), "site", "both" (a site with its blog) or "plain" (no kind chosen). */
export function placeOf(ping) {
  if (ping?.site === true) return ping.blog === true ? 'both' : 'site';
  return ping?.blog === true ? 'blog' : 'plain';
}

/**
 * What the person may do: "admin", "publish" or "edit". Behind a front there is no account in ping, and
 * WebGenEngine does not know who is an admin: "admin", so that the screens the front gives are asked
 * for. The server refuses what one may not do anyway.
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
 */
export function questionsFor(ping) {
  const role = roleOf(ping?.account);
  const own = Boolean(ping?.account);
  const asks = ['media'];
  if (own && mayHave(role, 'publish') && typeof ping?.siteUrl === 'string') asks.push('inquiries');
  if (role !== 'admin') return asks;
  asks.push('design', 'cron');
  if (own) asks.push('users', 'settings', 'import', 'security');
  if (own && ping?.site === true) asks.push('types');
  if (ping?.plugins === true) asks.push('plugins');
  if (editionOf(ping) !== null || (own && ping?.site === true)) asks.push('editions');
  return asks;
}

// A plugin's id (Plugins::ID), as its screen's address and item take it.
const PLUGIN_ID = /^[a-z][a-z0-9-]{0,31}$/;

/**
 * The plugins' screens as items (plugin-admin-ui.md §3.2), from GET /api/plugin-ui's rows.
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
const EDITION_OWN_FILES = new Set(['home.html', 'posts.html', 'terms.html', 'pages.html', 'data.html', 'parts.html', 'media.html', 'design.html']);

/**
 * Where the site's own screens are for the page at `at` (edition-core.mjs editionPageOf: null at the
 * root), on a server on its own (ping with an account; behind a front, as before).
 */
export function rootScreensOf(ping, at) {
  if (!ping?.account || !at || typeof at.root !== 'string') return null;
  return { root: at.root, live: (editionOf(ping)?.state ?? 'live') === 'live' };
}

/**
 * Where a screen reads what is the site's, not an edition's (cron's state, the security summary, the
 * messages' count, who has a page open), and the site's screens it links to, for the page at `at`.
 */
export function siteWaysOf(ping, at) {
  const rooted = rootScreensOf(ping, at);
  if (rooted === null) return { api: '../api', page: (name) => name };
  if (!rooted.live) return null;
  return { api: `${rooted.root}api`, page: (name) => `${rooted.root}editor/${name}` };
}

function pageHref(file, rooted) {
  if (rooted === null || EDITION_OWN_FILES.has(file)) return file;
  return `${rooted.root}editor/${file}`;
}

/**
 * The top-level items to show, in their order, for this person and place.
 */
export function navItems(ping, answered, screens = [], at = null) {
  const role = roleOf(ping?.account);
  const place = placeOf(ping);
  const yes = answered instanceof Set ? answered : new Set(answered ?? []);
  const rooted = rootScreensOf(ping, at);
  const nonLiveEdition = rooted !== null && !rooted.live;
  const hasTypes = Array.isArray(ping?.types) && ping.types.length > 0;
  const hasParts = ping?.site === true || ping?.parts === true;

  const items = [];
  items.push({ id: 'home', href: 'home.html', label: words('nav.item.home'), group: '', icon: 'home' });

  // コンテンツ
  if (place !== 'site') {
    items.push({ id: 'posts', href: 'posts.html', label: words('nav.item.posts'), group: CONTENT, icon: 'document' });
  }
  if (place === 'site' || place === 'both') {
    items.push({ id: 'pages', href: 'pages.html', label: words('nav.item.pages'), group: CONTENT, icon: 'files' });
  }
  if (ping?.site === true && (hasTypes || (role === 'admin' && yes.has('types') && !nonLiveEdition))) {
    items.push({ id: 'data', href: 'data.html', label: words('nav.item.data'), group: CONTENT, icon: 'database' });
  }
  if (yes.has('media')) {
    items.push({ id: 'media', href: 'media.html', label: words('nav.item.media'), group: CONTENT, icon: 'image' });
  }
  if (!nonLiveEdition && mayHave(role, 'publish') && yes.has('inquiries')) {
    items.push({ id: 'inquiries', href: pageHref('inquiries.html', rooted), label: words('nav.item.inquiries'), group: CONTENT, icon: 'mail' });
  }

  // デザイン
  if (hasParts) {
    items.push({ id: 'parts', href: 'parts.html', label: words('nav.item.parts'), group: DESIGN, icon: 'layers' });
  }
  if (role === 'admin') {
    if (nonLiveEdition) {
      if (yes.has('design')) {
        items.push({ id: 'design', href: 'design.html', label: words('nav.item.fonts'), group: DESIGN, icon: 'type' });
      }
    } else if (yes.has('settings') || yes.has('design')) {
      const target = yes.has('settings') ? 'theme.html' : 'design.html';
      items.push({ id: 'theme', href: pageHref(target, rooted), label: words('nav.item.theme'), group: DESIGN, icon: 'palette' });
    }
  }

  // プラグイン
  if (!nonLiveEdition) {
    if (role === 'admin' && yes.has('plugins')) {
      items.push({ id: 'plugins', href: pageHref('plugins.html', rooted), label: words('nav.item.plugins'), group: PLUGINS, icon: 'plug' });
    }
    for (const ps of screenItems(screens)) {
      items.push(rooted === null ? ps : { ...ps, href: `${rooted.root}editor/${ps.href}` });
    }
  }

  // 管理・運用
  if (role === 'admin') {
    if (nonLiveEdition) {
      if (yes.has('editions')) {
        items.push({ id: 'editions', href: pageHref('editions.html', rooted), label: words('nav.item.editions'), group: ADMIN, icon: 'calendar' });
      }
    } else {
      if (yes.has('users')) {
        items.push({ id: 'users', href: pageHref('users.html', rooted), label: words('nav.item.users'), group: ADMIN, icon: 'users' });
      }
      if (yes.has('security')) {
        items.push({ id: 'security', href: pageHref('security.html', rooted), label: words('nav.item.security'), group: ADMIN, icon: 'shield' });
      }
      if (yes.has('settings') || yes.has('import') || yes.has('editions')) {
        const target = yes.has('settings') ? 'settings.html' : yes.has('import') ? 'redirects.html' : 'editions.html';
        items.push({ id: 'settings', href: pageHref(target, rooted), label: words('nav.item.settings'), group: ADMIN, icon: 'sliders' });
      }
      if (yes.has('cron') || yes.has('settings') || yes.has('import')) {
        const target = yes.has('cron') ? 'operations.html' : yes.has('settings') ? 'source.html' : 'import.html';
        items.push({ id: 'operations', href: pageHref(target, rooted), label: words('nav.item.system'), group: ADMIN, icon: 'history' });
      }
    }
  }

  return items;
}

/**
 * The contextual sub-tabs for grouped screens (`[{ id, href, label, current }]`), or [] when the
 * screen stands alone or only one tab is available to this person.
 */
export function subTabsFor(pathname, ping, answered, at = null) {
  const file = String(pathname ?? '').split('/').pop() || '';
  const role = roleOf(ping?.account);
  const yes = answered instanceof Set ? answered : new Set(answered ?? []);
  const rooted = rootScreensOf(ping, at);
  const nonLiveEdition = rooted !== null && !rooted.live;
  const tab = (id, target, label) => ({ id, href: pageHref(target, rooted), label, current: file === target });

  let tabs = [];
  if (file === 'posts.html' || file === 'terms.html') {
    if (ping?.blog === true && mayHave(role, 'publish')) {
      tabs = [tab('posts', 'posts.html', words('nav.tab.posts')), tab('terms', 'terms.html', words('nav.tab.terms'))];
    }
  } else if (file === 'data.html' || file === 'types.html') {
    if (!nonLiveEdition && role === 'admin' && yes.has('types')) {
      tabs = [tab('data', 'data.html', words('nav.tab.data-list')), tab('types', 'types.html', words('nav.tab.types'))];
    }
  } else if (file === 'inquiries.html' || file === 'rules.html') {
    if (!nonLiveEdition && role === 'admin') {
      tabs = [tab('inquiries', 'inquiries.html', words('nav.tab.inquiries')), tab('rules', 'rules.html', words('nav.tab.rules'))];
    }
  } else if (file === 'theme.html' || file === 'design.html') {
    if (!nonLiveEdition && role === 'admin') {
      if (yes.has('settings')) tabs.push(tab('theme', 'theme.html', words('nav.item.style')));
      if (yes.has('design')) tabs.push(tab('design', 'design.html', words('nav.item.fonts')));
    }
  } else if (file === 'settings.html' || file === 'redirects.html' || file === 'editions.html') {
    if (!nonLiveEdition && role === 'admin') {
      if (yes.has('settings')) tabs.push(tab('settings', 'settings.html', words('nav.tab.settings-basic')));
      if (yes.has('import')) tabs.push(tab('redirects', 'redirects.html', words('nav.item.redirects')));
      if (yes.has('editions')) tabs.push(tab('editions', 'editions.html', words('nav.item.editions')));
    }
  } else if (file === 'operations.html' || file === 'source.html' || file === 'import.html') {
    if (!nonLiveEdition && role === 'admin') {
      if (yes.has('cron')) tabs.push(tab('operations', 'operations.html', words('nav.item.operations')));
      if (yes.has('settings')) tabs.push(tab('source', 'source.html', words('nav.item.source')));
      if (yes.has('import')) tabs.push(tab('import', 'import.html', words('nav.item.import')));
    }
  }
  return tabs.length >= 2 ? tabs : [];
}

/**
 * Extra sub-screens reachable from the grouped sections (for Ctrl+K search in find-core.mjs),
 * excluding items already at the same href as a top-level nav item.
 */
export function subScreensFor(ping, answered, at = null) {
  const role = roleOf(ping?.account);
  const yes = answered instanceof Set ? answered : new Set(answered ?? []);
  const rooted = rootScreensOf(ping, at);
  const nonLiveEdition = rooted !== null && !rooted.live;
  const out = [];
  const add = (id, file, label, group) => out.push({ id, href: pageHref(file, rooted), label, group });
  if (ping?.blog === true && mayHave(role, 'publish')) add('terms', 'terms.html', words('nav.tab.terms'), CONTENT);
  if (nonLiveEdition) return out;
  if (role === 'admin') {
    if (yes.has('types') && ping?.site === true) add('types', 'types.html', words('nav.tab.types'), CONTENT);
    if (yes.has('inquiries')) add('rules', 'rules.html', words('nav.tab.rules'), CONTENT);
    if (yes.has('settings')) add('style', 'theme.html', words('nav.item.style'), DESIGN);
    if (yes.has('design')) add('fonts', 'design.html', words('nav.item.fonts'), DESIGN);
    if (yes.has('import')) add('redirects', 'redirects.html', words('nav.item.redirects'), ADMIN);
    if (yes.has('editions')) add('editions', 'editions.html', words('nav.item.editions'), ADMIN);
    if (yes.has('cron')) add('ops-detail', 'operations.html', words('nav.item.operations'), ADMIN);
    if (yes.has('settings')) add('source', 'source.html', words('nav.item.source'), ADMIN);
    if (yes.has('import')) add('import', 'import.html', words('nav.item.import'), ADMIN);
  }
  return out;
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
 * whether plugins/types/parts exist and the edition, so that another person or change asks again.
 */
export function cacheKey(ping) {
  const a = ping?.account;
  return [
    'wge-nav-v2',
    typeof a?.name === 'string' ? a.name : '',
    roleOf(a),
    placeOf(ping),
    ping?.plugins === true ? 'p' : '',
    Array.isArray(ping?.types) && ping.types.length > 0 ? 't' : '',
    ping?.parts === true ? 'pt' : '',
    editionOf(ping)?.id ?? '',
  ].join(':');
}

/** The words of the item for the messages from the forms, with how many are unread. */
export function inquiriesLabel(unread) {
  return Number.isInteger(unread) && unread > 0 ? words('nav.item.inquiries-unread', { count: unread }) : words('nav.item.inquiries');
}

/** The words of the navigation's own controls. */
export const NAV_WORDS = { name: words('nav.name'), toggle: words('nav.toggle'), tabs: words('nav.tab.label'), viewSite: words('nav.view-site') };
