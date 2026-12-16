// 「去年の表記を探す」 (docs/design/editor-ux.md §3.18): the pages that still say last year, for a new
// year's site. What is decided without the DOM: which year is looked for first, the rows of the
// server's answer (GET /api/year-check/<year>), and their words. year-check.mjs draws the box.
// Nothing is changed: each row opens its page in the editor.

import { words } from './words.mjs';

const KINDS = ['part', 'page', 'post'];
const ID = /^[a-z0-9][a-z0-9-]{0,63}$/;
const WHATS = ['year', 'era', 'count'];

/**
 * The year looked for first: the one before an edition's own year where the edition says one in its
 * id or name ("2027" → 2026), else this year (a site being readied for next year still says this one).
 */
export function firstYear(edition, todayText) {
  const own = /(?<!\d)(20\d\d)(?!\d)/.exec(`${edition?.id ?? ''} ${edition?.label ?? ''}`)?.[1];
  if (own) return Number(own) - 1;
  const year = Number(String(todayText ?? '').slice(0, 4));
  return Number.isInteger(year) && year >= 2000 ? year : new Date().getFullYear();
}

/** A year typed, as a number from 2000 to 2099; null for anything else. */
export function readYear(text) {
  const t = String(text ?? '').trim().replace(/[０-９]/g, (c) => String.fromCharCode(c.charCodeAt(0) - 0xfee0));
  return /^20\d\d$/.test(t) ? Number(t) : null;
}

/** The rows from the server's answer, null when it is not one: the header and footer, then pages, then posts. */
export function rowsOf(res) {
  if (res?.ok !== true || !Array.isArray(res.pages)) return null;
  const rows = res.pages
    .filter((p) => typeof p?.id === 'string' && ID.test(p.id) && KINDS.includes(p.kind) && Number.isInteger(p.count) && p.count > 0 && Array.isArray(p.hits))
    .map((p) => ({
      id: p.id,
      kind: p.kind,
      title: typeof p.title === 'string' ? p.title : '',
      count: p.count,
      hits: p.hits.filter((h) => WHATS.includes(h?.what) && typeof h.text === 'string').map((h) => ({ what: h.what, text: h.text })),
    }));
  return KINDS.flatMap((k) => rows.filter((r) => r.kind === k));
}

/** What a place is, in a word: the year, its 令和, or a 第N回. */
export function whatWord(what) {
  return words(what === 'era' ? 'posts.years.era' : what === 'count' ? 'posts.years.count' : 'posts.years.year');
}

/** The line once found: how many pages, or none. */
export function summaryOf(rows, year) {
  if (rows.length === 0) return words('posts.years.none', { year });
  return words('posts.years.found', { year, pages: rows.length, count: rows.reduce((n, r) => n + r.count, 0) });
}

/** Where a row is opened: the editor at that page. */
export const editorHrefOf = (id) => `index.html#p=${id}`;
