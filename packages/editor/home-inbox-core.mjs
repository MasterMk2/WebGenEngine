// "あなたの番" on the admin home (docs/design/editor-ux.md §3.21): what waits for this person, by role,
// from what they may read already. Apart from the DOM so that node can test it; home-inbox.mjs draws it.

import { words } from './words.mjs';

/** The most rows shown; the rest are counted. */
export const INBOX_ROWS = 10;
/** The most pages with changes not published shown one by one. */
export const CHANGED_ROWS = 5;

const RANK = { edit: 0, publish: 1, admin: 2 };
const ID = /^[a-z0-9][a-z0-9-]{0,63}$/;

/** Where a page, a post or a thing (data-…) is opened: the editor, or the data screen for a thing. */
export const hrefOf = (id) => (id.startsWith('data-') ? `data.html#e=${id}` : `index.html#p=${id}`);

/** The title of each id GET /api/pages lists (pages, posts, things), untitled ones left out. */
export function titlesOf(listed) {
  const titles = new Map();
  for (const p of [...(Array.isArray(listed?.pages) ? listed.pages : []), ...(Array.isArray(listed?.sitePages) ? listed.sitePages : []), ...(Array.isArray(listed?.entries) ? listed.entries : [])]) {
    if (typeof p?.id === 'string' && typeof p.title === 'string' && p.title.trim() !== '') titles.set(p.id, p.title.trim());
  }
  return titles;
}

/**
 * The rows, most pressing first: requests sent back to the one who asked; for those who publish, the
 * requests waiting for them, the scheduled publishes that failed, the inquiries not read and the
 * published pages whose draft is not on the site. Each { kind, title, sub, href }. What a role may not
 * read is not asked for, and an answer that is not one gives nothing (home-inbox.mjs).
 */
export function inboxOf({ role, listed = null, reviews = null, schedules = null, inquiries = null }) {
  const publishes = (RANK[role] ?? 0) >= RANK.publish;
  const titles = titlesOf(listed);
  const titleOf = (id) => titles.get(id) ?? words('pages.inbox.untitled');
  const rows = [];
  const asked = Array.isArray(reviews?.reviews) ? reviews.reviews.filter((r) => typeof r?.page === 'string' && ID.test(r.page)) : [];
  for (const r of asked.filter((r) => r.state === 'rejected' && r.mine === true).sort((x, y) => (y.decidedAt ?? y.at) - (x.decidedAt ?? x.at))) {
    rows.push({ kind: 'rejected', title: titleOf(r.page), sub: r.reason ? words('pages.inbox.rejected-why', { reason: r.reason }) : words('pages.inbox.rejected'), href: hrefOf(r.page) });
  }
  if (publishes) {
    for (const r of asked.filter((r) => r.state === 'open' && r.mine !== true).sort((x, y) => x.at - y.at)) {
      rows.push({ kind: 'review', title: titleOf(r.page), sub: words(r.changed ? 'pages.inbox.review-changed' : 'pages.inbox.review'), href: hrefOf(r.page) });
    }
    const failed = Array.isArray(schedules?.schedules) ? schedules.schedules.filter((s) => typeof s?.id === 'string' && ID.test(s.id) && typeof s.failed === 'string' && s.failed !== '') : [];
    for (const s of failed) rows.push({ kind: 'schedule', title: titleOf(s.id), sub: words('pages.inbox.schedule-failed'), href: hrefOf(s.id) });
    const unread = Number.isInteger(inquiries?.unread) ? inquiries.unread : 0;
    if (inquiries?.ok === true && unread > 0) rows.push({ kind: 'inquiry', title: words('pages.inbox.inquiries', { count: unread }), sub: '', href: 'inquiries.html' });
    const changed = [...(Array.isArray(listed?.pages) ? listed.pages : []), ...(Array.isArray(listed?.sitePages) ? listed.sitePages : [])]
      .filter((p) => typeof p?.id === 'string' && ID.test(p.id) && p.published === true && p.unpublishedChanges === true)
      .sort((x, y) => (y.savedAt ?? 0) - (x.savedAt ?? 0));
    for (const p of changed.slice(0, CHANGED_ROWS)) rows.push({ kind: 'changed', title: titleOf(p.id), sub: words('pages.inbox.changed'), href: hrefOf(p.id) });
    if (changed.length > CHANGED_ROWS) rows.push({ kind: 'changed-more', title: words('pages.inbox.changed-more', { count: changed.length - CHANGED_ROWS }), sub: '', href: 'posts.html' });
  }
  return { shown: rows.slice(0, INBOX_ROWS), more: Math.max(0, rows.length - INBOX_ROWS) };
}

/** What each kind of row is, said before its title (not by colour alone). */
export function inboxKindWord(kind) {
  return {
    rejected: words('pages.inbox.kind.rejected'),
    review: words('pages.inbox.kind.review'),
    schedule: words('pages.inbox.kind.schedule'),
    inquiry: words('pages.inbox.kind.inquiry'),
    changed: words('pages.inbox.kind.changed'),
    'changed-more': words('pages.inbox.kind.changed'),
  }[kind] ?? '';
}
