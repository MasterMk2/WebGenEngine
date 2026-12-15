// Links that show a page's draft to someone not signed in (docs/design/editor-ux.md §3.15): what the
// editor decides about them, without the DOM (preview-share.mjs draws the box). The server makes,
// lists and takes them back (packages/server/PreviewLinks.php); here only which pages offer them,
// the address one is opened at, and the rows of the list.

import { words } from './words.mjs';

/** How long a link may last, in hours, as the server takes them; the one chosen at first. */
export const HOURS = [24, 72, 168];
export const DEFAULT_HOURS = 72;

const PATH = /^preview\/[A-Za-z0-9_-]{43}\/(?:[A-Za-z0-9_-][A-Za-z0-9._-]*\/)*(?:[A-Za-z0-9_-][A-Za-z0-9._-]*)?$/;

/**
 * Whether the page open offers them: the server says it gives them (ping's previewLinks, the server
 * on its own at its root), and the page is a site's page or post (never the header, footer, a part,
 * a layout, the page for addresses not found, nor a thing of a data type: all "part-…" or "data-…").
 */
export function previewable(pageId, ping) {
  return ping?.previewLinks === true && ping?.site === true && typeof pageId === 'string'
    && /^[a-z0-9][a-z0-9-]{0,63}$/.test(pageId) && !pageId.startsWith('part-') && !pageId.startsWith('data-');
}

/** The address a link is opened at, from the server's answer ("preview/<token>/about/") and the editor's own; null for anything else. */
export function linkUrl(path, editorHref) {
  if (typeof path !== 'string' || !PATH.test(path) || path.includes('..')) return null;
  return new URL(`../${path}`, editorHref).href;
}

/** How long, in words: 1日, 3日, 7日. */
export function hoursWord(hours) {
  switch (hours) {
    case 24: return words('editor.share.hours-24');
    case 168: return words('editor.share.hours-168');
    default: return words('editor.share.hours-72');
  }
}

/** The list's rows from the server's answer: who made each and until when, the newest first, anything else left out. */
export function rowsOf(res) {
  if (res?.ok !== true || !Array.isArray(res.links)) return null;
  return res.links.filter((l) => Number.isInteger(l?.id) && Number.isInteger(l?.until) && typeof l?.madeBy === 'string')
    .map((l) => ({ id: l.id, until: l.until, madeBy: l.madeBy, madeAt: Number.isInteger(l.madeAt) ? l.madeAt : null }));
}

/** A row's words: who made it and until when ("admin が作成・12/18 14:00 まで"); one made by no one named says only until when. */
export function rowWord(row, format) {
  const until = format(new Date(row.until));
  return row.madeBy === '' ? words('editor.share.row-until', { until }) : words('editor.share.row', { who: row.madeBy, until });
}

/** What a refusal to make one says: the most there may be, or that it did not work. */
export function makeProblem(res, max) {
  if (res?.reason === 'too-many') return words('editor.share.too-many', { max: Number.isInteger(res.max) ? res.max : max });
  return words('editor.share.make-failed');
}
