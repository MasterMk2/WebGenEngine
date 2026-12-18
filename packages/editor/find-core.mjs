// 「探して開く」 (docs/design/editor-ux.md §4.1.3): Ctrl+K (⌘K on a Mac) on the admin screens, a box
// that finds a screen, a page, a post, a thing of a data type or one of a few everyday actions by
// what one types, and opens it. The judgement alone, tested in node (find-core.test.mjs): what there
// is to find, how a typed word matches it and in which order; find-open.mjs draws the box.

import { navItems, placeOf, subScreensFor } from './nav-core.mjs';
import { editorHrefOf, pageForHref } from './walk-core.mjs';
import { words } from './words.mjs';

/** How many rows the box shows at most: the rest is found by typing more. */
export const MAX_ROWS = 50;
/** How many pages the box shows before anything is typed (the last saved first). */
export const RECENT_ROWS = 8;

/** The key that opens the box: Ctrl+K, or ⌘K on a Mac; never while a word is being converted (IME). */
export function opensFind(e, mac = false) {
  if (!e || e.isComposing || e.keyCode === 229) return false;
  if (String(e.key ?? '').toLowerCase() !== 'k' || e.altKey || e.shiftKey) return false;
  return mac ? e.metaKey === true && !e.ctrlKey : e.ctrlKey === true && !e.metaKey;
}

/** The key's name as the screen shows it. */
export const keyName = (mac = false) => (mac ? '⌘K' : 'Ctrl+K');

/**
 * Text as it is compared: the same letters whatever their width or case (NFKC, lower case), and
 * katakana as hiragana, so that 「ぶろぐ」 finds 「ブログ」 (a kanji's reading is not known here).
 */
export function fold(text) {
  return String(text ?? '')
    .normalize('NFKC')
    .toLowerCase()
    .replace(/[ァ-ヶ]/g, (c) => String.fromCharCode(c.charCodeAt(0) - 0x60));
}

/** The typed words: cut at spaces (also the full-width one), each folded; none for nothing typed. */
export const termsOf = (query) => fold(query).split(/\s+/).filter((t) => t !== '');

const NO_TITLE = () => words('common.find.no-title');

/**
 * The everyday actions, for everyone signed in: make a post or a page as the list's form does
 * (posts.html#new, #new-page: home-core.mjs createActions), and open the site.
 */
export function actionsFor(ping) {
  const place = placeOf(ping);
  const out = [];
  if (place === 'site') out.push({ id: 'action-new-page', label: words('common.find.action.new-page'), href: 'pages.html#new' });
  else out.push({ id: 'action-new-post', label: words('common.find.action.new-post'), href: 'posts.html#new' });
  if (place === 'both') out.push({ id: 'action-new-page', label: words('common.find.action.new-page'), href: 'pages.html#new' });
  // Only an address of the site's own (http or https), as the list of pages opens it.
  if (typeof ping?.siteUrl === 'string' && /^https?:\/\//i.test(ping.siteUrl)) {
    out.push({ id: 'action-view-site', label: words('common.find.action.view-site'), href: ping.siteUrl });
  }
  return out.map((a) => ({ ...a, kind: 'action', sub: '' }));
}

// An id the editor opens (index.html#p=, posts.html#e=): letters, digits and - alone.
const ID = /^[A-Za-z0-9-]{1,64}$/;
const text = (v) => (typeof v === 'string' ? v : '');

/**
 * The rows of GET /api/pages as things to find, in the list's order: the posts, then the site's pages,
 * then the things of the data types. Each {id, kind ("post", "page" or "entry"), label, sub, href,
 * savedAt}: `sub` is what tells two of a title apart (a page's address, a post's date, a thing's type).
 */
export function pagesOf(listed) {
  if (listed?.ok !== true) return [];
  const rows = [];
  const add = (p, kind, sub, href) => {
    if (!p || typeof p !== 'object' || !ID.test(text(p.id))) return;
    rows.push({ id: `${kind}-${p.id}`, kind, label: text(p.title).trim() || NO_TITLE(), sub, href, savedAt: Number.isInteger(p.savedAt) ? p.savedAt : 0 });
  };
  for (const p of Array.isArray(listed.pages) ? listed.pages : []) {
    // A site without its blog lists its pages here, each with its address (Api::listPages).
    const post = p?.kind === 'post' || (p?.kind !== 'page' && typeof p?.path !== 'string');
    add(p, post ? 'post' : 'page', post ? text(p?.date) : text(p?.path), `index.html#p=${p?.id}`);
  }
  for (const p of Array.isArray(listed.sitePages) ? listed.sitePages : []) add(p, 'page', text(p?.path), `index.html#p=${p?.id}`);
  for (const p of Array.isArray(listed.entries) ? listed.entries : []) add(p, 'entry', text(p?.type), `data.html#e=${p?.id}`);
  return rows;
}

/**
 * Everything there is to find for this person, in the order shown when nothing is typed: the actions,
 * the screens of the navigation (as it shows them for the page at `at`: nav-core.mjs navItems), then the pages.
 */
export function candidates(ping, answered, screens = [], listed = null, at = null) {
  const nav = navItems(ping, answered, screens, at);
  const shown = nav.map((item) => ({ id: `screen-${item.id}`, kind: 'screen', label: item.label, sub: item.group, href: item.href }));
  const seenHrefs = new Set(shown.map((s) => s.href));
  for (const sub of subScreensFor(ping, answered, at)) {
    if (seenHrefs.has(sub.href)) continue;
    seenHrefs.add(sub.href);
    shown.push({ id: `screen-${sub.id}`, kind: 'screen', label: sub.label, sub: sub.group, href: sub.href });
  }
  // Everyone signed in may make a post or a page (a writer's is a draft): the actions for all.
  return [...actionsFor(ping), ...shown, ...pagesOf(listed)];
}

// Where a word is found in a row: the lower, the better (none: -1).
function placeIn(row, term) {
  const label = fold(row.label);
  if (label.startsWith(term)) return 0;
  const at = label.indexOf(term);
  if (at > 0) return /[\s/・\-_（(「]/.test(label[at - 1]) ? 1 : 2;
  if (fold(row.sub).includes(term) || fold(row.href).includes(term)) return 3;
  return -1;
}

const KIND_ORDER = { action: 0, screen: 1, page: 2, post: 3, entry: 4 };

/**
 * The rows to show for what is typed, at most MAX_ROWS. Nothing typed: the actions, the screens and the
 * RECENT_ROWS pages saved last. Else every row each typed word is in (its title, or what tells it
 * apart, or its address), the better found first: at the start of the title, at the start of a word in
 * it, in it, then elsewhere; and, as good, actions and screens before pages, then the list's order.
 */
export function findRows(all, query) {
  const rows = Array.isArray(all) ? all : [];
  const terms = termsOf(query);
  if (terms.length === 0) {
    const fixed = rows.filter((r) => r.kind === 'action' || r.kind === 'screen');
    const recent = rows
      .map((r, i) => [r, i])
      .filter(([r]) => r.kind !== 'action' && r.kind !== 'screen')
      .sort(([a, i], [b, j]) => (b.savedAt ?? 0) - (a.savedAt ?? 0) || i - j)
      .slice(0, RECENT_ROWS)
      .map(([r]) => r);
    return [...fixed, ...recent].slice(0, MAX_ROWS);
  }
  const found = [];
  rows.forEach((row, i) => {
    let score = 0;
    for (const term of terms) {
      const at = placeIn(row, term);
      if (at === -1) return;
      score += at;
    }
    found.push({ row, score, i });
  });
  found.sort((a, b) => a.score - b.score || (KIND_ORDER[a.row.kind] ?? 9) - (KIND_ORDER[b.row.kind] ?? 9) || a.i - b.i);
  return found.slice(0, MAX_ROWS).map((f) => f.row);
}

/** The word for a row's kind, shown at its end (each key written whole: words.test.mjs). */
export function kindWord(kind) {
  switch (kind) {
    case 'action': return words('common.find.kind.action');
    case 'screen': return words('common.find.kind.screen');
    case 'page': return words('common.find.kind.page');
    case 'post': return words('common.find.kind.post');
    case 'entry': return words('common.find.kind.entry');
    default: return '';
  }
}

/** The next row chosen by ↑↓, Home and End, around the ends; -1 where there is none. */
export function moveChoice(index, count, key) {
  if (count <= 0) return -1;
  if (key === 'Home') return 0;
  if (key === 'End') return count - 1;
  if (key === 'ArrowDown') return index < 0 ? 0 : (index + 1) % count;
  if (key === 'ArrowUp') return index < 0 ? count - 1 : (index - 1 + count) % count;
  return Math.min(Math.max(index, 0), count - 1);
}

/**
 * Whether what is typed is an address rather than words: one of the web (http, https) or a path
 * from the site's root ("/access.html").
 */
export function looksLikeAddress(query) {
  const q = String(query ?? '').trim();
  return /^https?:\/\/\S+$/i.test(q) || /^\/\S*$/.test(q);
}

/**
 * The page of the site's own address pasted (one copied from the public site, editor-ux.md §4.1.3),
 * as a row that opens its editor, or null: another site's address, words, or an address that is no
 * page the list knows (a file, the blog's contents). `ping.siteUrl` is the site's address (an
 * edition's own, in a folder or not); `listed` the answer of GET /api/pages. Nothing on the public
 * site points here: the person brings the address.
 */
export function addressRow(query, ping, listed) {
  if (!looksLikeAddress(query) || listed?.ok !== true) return null;
  const q = String(query).trim();
  let base = null;
  try {
    base = typeof ping?.siteUrl === 'string' && /^https?:\/\//i.test(ping.siteUrl) ? new URL(ping.siteUrl.endsWith('/') ? ping.siteUrl : `${ping.siteUrl}/`) : null;
  } catch {
    base = null;
  }
  let path;
  if (q.startsWith('/')) {
    // A path alone: from the site's root, or from its folder when written with it.
    path = base !== null && base.pathname !== '/' && q.startsWith(base.pathname) ? q.slice(base.pathname.length) : q.slice(1);
  } else {
    let url;
    try {
      url = new URL(q);
    } catch {
      return null;
    }
    if (base === null || url.origin !== base.origin || !url.pathname.startsWith(base.pathname)) return null;
    path = url.pathname.slice(base.pathname.length);
  }
  const page = pageForHref(`/${path.split(/[?#]/)[0]}`, listed);
  if (page === null) return null;
  return { id: `address-${page.id}`, kind: page.kind, label: page.title, sub: words('common.find.by-address'), href: editorHrefOf(page.id), savedAt: 0 };
}
