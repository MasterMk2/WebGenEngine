// 「まとめて公開」 (docs/design/editor-ux.md §3.17): the drafts not yet on the site, chosen together and
// published now or at one time. What is decided without the DOM: the rows of the server's answer
// (GET /api/unpublished), their order and words, and what one run came to. publish-batch.mjs draws
// the box and sends each page's own publish or schedule in turn.

import { words } from './words.mjs';

const KINDS = ['part', 'page', 'post'];
const ID = /^[a-z0-9][a-z0-9-]{0,63}$/;

/**
 * The rows from the server's answer, null when it is not one. Each is { id, kind, title, published,
 * revision, lang? }: the header and footer first, then the pages, then the posts, as the server
 * listed them within each.
 */
export function rowsOf(res) {
  if (res?.ok !== true || !Array.isArray(res.pages)) return null;
  const rows = res.pages
    .filter((p) => typeof p?.id === 'string' && ID.test(p.id) && KINDS.includes(p.kind) && Number.isInteger(p.revision) && p.revision > 0)
    .map((p) => ({
      id: p.id,
      kind: p.kind,
      title: typeof p.title === 'string' ? p.title : '',
      published: p.published === true,
      revision: p.revision,
      ...(typeof p.lang === 'string' ? { lang: p.lang } : {}),
    }));
  return KINDS.flatMap((k) => rows.filter((r) => r.kind === k));
}

/** The header's or footer's name, with its language where it is not the main one ("part-header-en"). */
function partName(row, langNames) {
  const part = words(row.id.startsWith('part-footer') ? 'posts.parts.footer' : 'posts.parts.header');
  const lang = /^part-(?:header|footer)-([a-z]{2})$/.exec(row.id)?.[1];
  return lang ? words('posts.parts.in-lang', { part, lang: langNames[lang] ?? lang }) : part;
}

/** What a row is called in the box: its title, or the header's or footer's name. */
export function nameOf(row, langNames = {}) {
  if (row.kind === 'part') return partName(row, langNames);
  return row.title.trim() === '' ? words('posts.no-title') : row.title;
}

/** The note beside a row's name: never published, or a change to what is on the site. */
export function noteOf(row) {
  if (row.kind === 'part') return words(row.published ? 'posts.batch.part-changed' : 'posts.batch.part-new');
  return words(row.published ? 'posts.batch.changed' : 'posts.batch.new');
}

/**
 * The order the chosen rows are sent in: the header and footer first, so the pages published after
 * them carry the new ones (a page carries the header published when it is).
 */
export function sendOrder(rows, chosen) {
  return rows.filter((r) => chosen.has(r.id)).sort((a, b) => KINDS.indexOf(a.kind) - KINDS.indexOf(b.kind));
}

/** Why one row was not published (or scheduled), in words; null when it was. */
export function rowProblem(res, refusal = () => null) {
  if (res?.ok === true) return null;
  if (res?.reason === 'stale') return words('posts.batch.stale');
  if (res?.reason === 'network') return words('session.network');
  return refusal(res) ?? (typeof res?.message === 'string' && res.message !== '' ? res.message : words('posts.batch.failed'));
}

/** The line once a run is done: how many went, and how many did not. */
export function summaryOf(results, scheduled = false) {
  const done = results.filter((r) => r.problem === null).length;
  const failed = results.length - done;
  if (failed === 0) return words(scheduled ? 'posts.batch.scheduled-all' : 'posts.batch.published-all', { count: done });
  return words(scheduled ? 'posts.batch.scheduled-some' : 'posts.batch.published-some', { count: done, failed });
}
