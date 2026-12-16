// The admin home (docs/design/editor-ux.md §4.1.1): what it says and lists, and for whom. The
// judgement and the words alone, tested in node (home-core.test.mjs); home.mjs draws them. Everything
// here comes from what the person may read already: ping, the list of pages (GET /api/pages, which
// writers read too), and for admins the security summary and the settings.

import { editionOf } from './edition-core.mjs';
import { placeOf, roleOf } from './nav-core.mjs';
import { summaryWords } from './security-core.mjs';

/** How many rows each list shows; the rest are in the list of pages. */
export const SHOWN = 5;

/** The screen's words (one place, for the translation to come). */
export const HOME_WORDS = {
  title: 'ホーム',
  steps: 'はじめにすること',
  done: '完了',
  drafts: '未公開の下書き',
  noDrafts: '未公開の下書きはありません。',
  allDrafts: (n) => `すべての下書きを表示（${n} 件）`,
  recent: '最近の編集',
  noRecent: 'まだ保存したページはありません。',
  security: 'セキュリティ',
  securityOpen: 'セキュリティの状態を確認',
  listFailed: 'ページの一覧を読み込めませんでした。再読み込みしてください。',
  offline: 'サーバーに接続できません。しばらくしてから開き直してください。',
  untitled: '（タイトルなし）',
};

const KIND_WORDS = { post: '記事', page: 'ページ' };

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
const bySaved = (a, b) => (b.savedAt ?? -1) - (a.savedAt ?? -1) || a.title.localeCompare(b.title, 'ja');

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
export const rowKind = (p) => `${KIND_WORDS[p.kind] ?? KIND_WORDS.post}・${p.published ? '公開中' : '下書き'}`;

/** When it was saved, as a row says it, in the browser's time: 今日 14:02, 昨日 9:05, 12月11日, 2025年12月11日. */
export function savedWords(ms, now = Date.now()) {
  if (!Number.isInteger(ms)) return '';
  const at = new Date(ms);
  const today = new Date(now);
  const day = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
  const time = `${at.getHours()}:${String(at.getMinutes()).padStart(2, '0')}`;
  const days = Math.round((day(today) - day(at)) / 86_400_000);
  if (days === 0) return `今日 ${time} に保存`;
  if (days === 1) return `昨日 ${time} に保存`;
  const date = `${at.getMonth() + 1}月${at.getDate()}日`;
  return at.getFullYear() === today.getFullYear() ? `${date}に保存` : `${at.getFullYear()}年${date}に保存`;
}

/**
 * The ways to make a post or a page, as the list's form makes them (posts.html#new opens it at its
 * title; #new-page with the page chosen, for a site with its blog). The first is the screen's one
 * filled button.
 */
export function createActions(ping) {
  const place = placeOf(ping);
  if (place === 'site') return [{ href: 'posts.html#new', label: 'ページを作成', primary: true }];
  if (place === 'both') return [{ href: 'posts.html#new', label: '記事を作成', primary: true }, { href: 'posts.html#new-page', label: 'ページを作成', primary: false }];
  return [{ href: 'posts.html#new', label: '記事を作成', primary: true }];
}

/**
 * 「はじめにすること」 (§5): what is left of setting the site up, from how things are now (nothing new
 * is kept). Null when it is not shown: behind a front and in an edition (installing is not theirs),
 * and once all is done. Each step {key, text, href, done, also?}; by what one may do:
 * 1. the site's kind and name (admins, while no kind is chosen: `firstTime`, the settings' answer),
 *    with the way to take a WordPress site in after it (`importOn`: that screen is given). Not instead:
 *    the import refuses a site of no kind (WpImport usable), so its words say the kind comes first
 *    (editor-ux.md §4.1.1 の 4, 2026-12-16);
 * 2. the top page edited and published (editors and admins, a site);
 * 3. the first post (everyone, a blog);
 * 4. a post published (editors and admins, a blog).
 */
export function firstSteps({ ping, listed, firstTime = false, importOn = false }) {
  if (!ping?.account || editionOf(ping) !== null) return null;
  const role = roleOf(ping.account);
  const place = placeOf(ping);
  const items = itemsOf(listed, ping);
  const posts = items.filter((p) => p.kind === 'post');
  const steps = [];
  if (role === 'admin' && place === 'plain' && firstTime === true) {
    steps.push({ key: 'kind', text: 'サイトの種類と名前を設定', href: 'settings.html', done: false, ...(importOn ? { also: { text: 'WordPress から移行する場合は、種類を設定してからインポート', href: 'import.html' } } : {}) });
  }
  if (role !== 'edit' && (place === 'site' || place === 'both')) {
    steps.push({ key: 'top', text: 'トップページを編集して公開', href: editorHref('top'), done: items.some((p) => p.id === 'top' && p.published) });
  }
  if (place === 'blog' || place === 'both') {
    steps.push({ key: 'post', text: '最初の記事を作成', href: 'posts.html#new', done: posts.length > 0 });
    if (role !== 'edit') {
      const draft = posts.filter((p) => !p.published).sort(bySaved)[0];
      steps.push({ key: 'publish', text: '記事を公開', href: draft ? editorHref(draft.id) : 'posts.html', done: posts.some((p) => p.published) });
    }
  }
  return steps.length === 0 || steps.every((s) => s.done) ? null : steps;
}

/**
 * The security summary (GET /api/security/summary, admins) in plain words, {text, kind}: the security
 * screen's own line (security-core.mjs summaryWords); kind "alert" (something to do), "notice"
 * (something to look at), "ok", or "error" (it could not be read). Null when it is not this person's
 * (signed out, not an admin, the second step to set up).
 */
export function securityWords(summary) {
  if (summary?.wge === 1 && summary.ok !== true && ['unauthenticated', 'forbidden', 'enroll'].includes(summary.reason)) return null;
  if (summary?.wge !== 1 || summary.ok !== true || !Number.isInteger(summary.alerts) || !Number.isInteger(summary.notices)) return { text: 'セキュリティの状態を確認できませんでした。', kind: 'error' };
  const text = summaryWords({ alert: summary.alerts, notice: summary.notices });
  return { text, kind: summary.alerts > 0 ? 'alert' : summary.notices > 0 ? 'notice' : 'ok' };
}
