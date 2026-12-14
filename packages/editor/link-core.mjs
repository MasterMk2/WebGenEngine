// A link to one of the site's own pages, chosen from a list instead of typed (docs/design/site.md
// §6.2): the choices made from the list of pages, and which of them an address already written is.
// Apart from the DOM so that node can test it. The address written is the one that was typed by
// hand before (pageHref: /access.html, /, /en/, /blog/), so the server and the writer are unchanged.

import { isPart, LANG_WORDS, pageHref, pairPages } from './posts-core.mjs';
import { words } from './words.mjs';

/** The choice that shows the field to type an address of somewhere else. No page's address
 *  (they all start with "/"). */
export const OTHER = 'other';
/** The blog's contents page, in a site with a blog (site.md §9). */
export const BLOG_HREF = '/blog/';

/**
 * The site's pages as choices for a link ({href, label, alt}), from GET /api/pages, or null when
 * there is no list to choose from (no answer, a blog without pages). The top page first and each
 * page with its translations after it ("Access（英語）"), as the list of pages has them, then the
 * blog's contents. The header and footer are no pages to open. `langs` are the site's languages,
 * the main one first. `alt` is the same page written with its file's name (/en/index.html).
 */
export function linkChoices(res, langs = []) {
  if (res?.ok !== true) return null;
  const list = Array.isArray(res.sitePages) ? res.sitePages : Array.isArray(res.pages) ? res.pages : null;
  if (list === null) return null;
  const others = langs.slice(1);
  const pages = list.filter((p) => typeof p?.id === 'string' && typeof p.path === 'string' && !isPart(p.id, others));
  if (pages.length === 0 && !Array.isArray(res.sitePages)) return null;
  const { rows, orphans } = pairPages(pages);
  const ordered = [];
  for (const { page, translations } of rows) ordered.push(page, ...Object.values(translations));
  ordered.push(...orphans);
  const label = (p) => {
    const title = typeof p.title === 'string' && p.title.trim() !== '' ? p.title.trim() : pageHref(p.path);
    return typeof p.lang === 'string' && typeof p.of === 'string' ? words('editor-aux.link.lang-suffix', { title, lang: LANG_WORDS[p.lang] ?? p.lang }) : title;
  };
  const choices = [];
  for (const p of ordered) {
    const href = pageHref(p.path);
    if (choices.some((c) => c.href === href)) continue;
    choices.push({ href, label: label(p), alt: `/${p.path}` });
  }
  if (Array.isArray(res.sitePages) && !choices.some((c) => c.href === BLOG_HREF)) choices.push({ href: BLOG_HREF, label: words('editor-aux.link.blog'), alt: `${BLOG_HREF}index.html` });
  // Two pages of the same title are told apart by their address.
  const seen = new Map();
  for (const c of choices) seen.set(c.label, (seen.get(c.label) ?? 0) + 1);
  return choices.map((c) => (seen.get(c.label) > 1 ? { ...c, label: words('editor-aux.link.duplicate-href', { label: c.label, href: c.href }) } : c));
}

/** The choice an address written is, or null (somewhere else, a place in a page, or not one of them). */
export function choiceFor(choices, href) {
  if (!Array.isArray(choices)) return null;
  const value = String(href ?? '').trim();
  if (value === '') return null;
  return choices.find((c) => c.href === value || c.alt === value) ?? null;
}
