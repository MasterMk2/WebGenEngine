// The admin home (docs/design/editor-ux.md §4.1.1): what it says and lists, and for whom. The
// judgement and the words alone, tested in node (home-core.test.mjs); home.mjs draws them. Everything
// here comes from what the person may read already: ping, the list of pages (GET /api/pages, which
// writers read too), and for admins the security summary and the settings.

import { editionOf, siteItself } from './edition-core.mjs';
import { placeOf, roleOf } from './nav-core.mjs';
import { summaryWords } from './security-core.mjs';
import { words, wordsLocale } from './words.mjs';

/** How many rows each list shows; the rest are in the list of pages. */
export const SHOWN = 5;

/** The screen's words (moved to words/<lang>/home.json). */
export const HOME_WORDS = {
  title: words('home.title'),
  steps: words('home.steps'),
  done: words('home.done'),
  drafts: words('home.drafts'),
  noDrafts: words('home.no-drafts'),
  allDrafts: (n) => words('home.drafts.all', { count: n }),
  recent: words('home.recent'),
  noRecent: words('home.no-recent'),
  security: words('home.security'),
  securityOpen: words('home.security.open'),
  listFailed: words('home.list-failed'),
  offline: words('home.offline'),
  untitled: words('home.untitled'),
};

const KIND_WORDS = { post: 'home.kind.post', page: 'home.kind.page' };

/**
 * The posts and pages of the list (GET /api/pages), each {id, title, kind, published, savedAt}: a
 * blog's posts, a site's pages, both for a site with its blog. Parts, layouts and data are not here
 * (the list of pages has them). Rows not of that form are left out.
 */
export function itemsOf(listed, ping) {
  const place = placeOf(ping);
  const rows = [...(Array.isArray(listed?.pages) ? listed.pages : []), ...(Array.isArray(listed?.sitePages) ? listed.sitePages : [])];
  return rows
    .filter((p) => p && typeof p.id === 'string' && /^[a-z0-9][a-z0-9-]{0,63}$/.test(p.id))
    .map((p) => ({
      id: p.id,
      title: typeof p.title === 'string' && p.title !== '' ? p.title : HOME_WORDS.untitled,
      kind: p.kind === 'post' || p.kind === 'page' ? p.kind : (place === 'site' ? 'page' : 'post'),
      published: p.published === true,
      savedAt: Number.isInteger(p.savedAt) && p.savedAt > 0 ? p.savedAt : null,
    }));
}

// The last saved first; never saved after them, by title.
const bySaved = (a, b) => (b.savedAt ?? -1) - (a.savedAt ?? -1) || a.title.localeCompare(b.title, wordsLocale());

/** The posts and pages never published, the last saved first: the first SHOWN of them, and how many there are. */
export function draftsOf(items) {
  const drafts = items.filter((p) => !p.published).sort(bySaved);
  return { shown: drafts.slice(0, SHOWN), total: drafts.length };
}

/** The posts and pages last saved, the last first (SHOWN of them), published or not. */
export function recentOf(items) {
  return items.filter((p) => p.savedAt !== null).sort(bySaved).slice(0, SHOWN);
}

/** Where one opens in the editor. */
export const editorHref = (id) => `index.html#p=${encodeURIComponent(id)}`;

/** What one is, in a row: 「記事・下書き」. */
export const rowKind = (p) => words(p.published ? 'home.row.live' : 'home.row.draft', { kind: words(KIND_WORDS[p.kind] ?? KIND_WORDS.post) });

/** When it was saved, as a row says it, in the browser's time: 今日 14:02, 昨日 9:05, 12月11日, 2025年12月11日. */
export function savedWords(ms, now = Date.now()) {
  if (!Number.isInteger(ms)) return '';
  const at = new Date(ms);
  const today = new Date(now);
  const day = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
  const time = `${at.getHours()}:${String(at.getMinutes()).padStart(2, '0')}`;
  const days = Math.round((day(today) - day(at)) / 86_400_000);
  if (days === 0) return words('home.saved.today', { time });
  if (days === 1) return words('home.saved.yesterday', { time });
  const date = words('home.saved.date', { month: at.getMonth() + 1, day: at.getDate() });
  return at.getFullYear() === today.getFullYear() ? words('home.saved.same-year', { date }) : words('home.saved.other-year', { year: at.getFullYear(), date });
}

/**
 * The ways to make a post or a page, as the list's form makes them (posts.html#new opens it at its
 * title; #new-page with the page chosen, for a site with its blog). The first is the screen's one
 * filled button.
 */
export function createActions(ping) {
  const place = placeOf(ping);
  if (place === 'site') return [{ href: 'posts.html#new', label: words('home.action.page'), primary: true }];
  if (place === 'both') return [{ href: 'posts.html#new', label: words('home.action.post'), primary: true }, { href: 'posts.html#new-page', label: words('home.action.page'), primary: false }];
  return [{ href: 'posts.html#new', label: words('home.action.post'), primary: true }];
}

/**
 * 「はじめにすること」 (§5): what is left of setting the site up, from how things are now (nothing new
 * is kept). Null when it is not shown: behind a front and in an edition (installing is not theirs;
 * on a server on its own the live one is the site itself, edition-core.mjs siteItself), and once all
 * is done. Each step {key, text, href, done, also?}; by what one may do:
 * 1. the site's kind and name (admins, while no kind is chosen: `firstTime`, the settings' answer),
 *    with the way to take a WordPress site in after it (`importOn`: that screen is given). Not instead:
 *    the import refuses a site of no kind (WpImport usable), so its words say the kind comes first
 *    (editor-ux.md §4.1.1 の 4, 2026-12-16);
 * 2. the top page edited and published (editors and admins, a site);
 * 3. the first post (everyone, a blog);
 * 4. a post published (editors and admins, a blog).
 */
export function firstSteps({ ping, listed, firstTime = false, importOn = false }) {
  if (!ping?.account || !siteItself(editionOf(ping), ping)) return null;
  const role = roleOf(ping.account);
  const place = placeOf(ping);
  const items = itemsOf(listed, ping);
  const posts = items.filter((p) => p.kind === 'post');
  const steps = [];
  if (role === 'admin' && place === 'plain' && firstTime === true) {
    steps.push({ key: 'kind', text: words('home.step.kind'), href: 'settings.html', done: false, ...(importOn ? { also: { text: words('home.step.import'), href: 'import.html' } } : {}) });
  }
  if (role !== 'edit' && (place === 'site' || place === 'both')) {
    steps.push({ key: 'top', text: words('home.step.top'), href: editorHref('top'), done: items.some((p) => p.id === 'top' && p.published) });
  }
  if (place === 'blog' || place === 'both') {
    steps.push({ key: 'post', text: words('home.step.first-post'), href: 'posts.html#new', done: posts.length > 0 });
    if (role !== 'edit') {
      const draft = posts.filter((p) => !p.published).sort(bySaved)[0];
      steps.push({ key: 'publish', text: words('home.step.publish'), href: draft ? editorHref(draft.id) : 'posts.html', done: posts.some((p) => p.published) });
    }
  }
  return steps.length === 0 || steps.every((s) => s.done) ? null : steps;
}

/**
 * The security summary (GET /api/security/summary, admins) in plain words, {text, kind}: the security
 * screen's own line (security-core.mjs summaryWords); kind "alert" (something to do), "notice"
 * (something to look at, or WebGenEngine's own files being checked: `checking`), "ok", or "error" (it could not be read). Null when it is not this person's
 * (signed out, not an admin, the second step to set up).
 */
export function securityWords(summary) {
  if (summary?.wge === 1 && summary.ok !== true && ['unauthenticated', 'forbidden', 'enroll'].includes(summary.reason)) return null;
  if (summary?.wge !== 1 || summary.ok !== true || !Number.isInteger(summary.alerts) || !Number.isInteger(summary.notices)) return { text: words('home.security.error'), kind: 'error' };
  // The files not checked yet for the list there now (security-status.md §4.5.1): never "no issues".
  if (summary.checking === true && summary.alerts === 0) return { text: words('home.security.checking'), kind: 'notice' };
  const text = summaryWords({ alert: summary.alerts, notice: summary.notices });
  return { text, kind: summary.alerts > 0 ? 'alert' : summary.notices > 0 ? 'notice' : 'ok' };
}
