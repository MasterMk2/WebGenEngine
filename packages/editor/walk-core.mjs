// Walking the site while editing it (docs/design/editor-ux.md §3.16): a link in the preview that goes
// to another of the site's pages, or to a post, opens that page's editor. Which page an address is,
// apart from the DOM so that node can test it. Only what the list of pages (GET /api/pages) knows is
// a page: an address somewhere else, a file, the blog's contents or the page open is none.

import { pageHref } from './posts-core.mjs';

// A base that is no real place: an address written relative to the page open is read against it.
const BASE = 'https://site.invalid/';

/** The path of `href` in the site ("access.html", "", "blog/news/"), with no place in the page or
 *  query, or null when it goes somewhere else (another host, mailto:, a script) or is not an address. */
export function sitePathOf(href, from = '') {
  const text = String(href ?? '').trim();
  if (text === '' || text.startsWith('#')) return null;
  let url;
  try {
    url = new URL(text, new URL(String(from ?? ''), BASE));
  } catch {
    return null;
  }
  if (url.origin !== new URL(BASE).origin) return null;
  let path;
  try {
    path = decodeURIComponent(url.pathname);
  } catch {
    return null;
  }
  return path.replace(/^\/+/, '');
}

/**
 * The page `href` opens, as {id, title, kind: 'page'|'post'}, or null. `res` is the answer of
 * GET /api/pages (its sitePages are the site's pages, its pages the posts when there are both; a
 * site alone has its pages in pages). `from` is the path of the page open (relative addresses),
 * `current` its id (a link to itself opens nothing).
 */
export function pageForHref(href, res, { from = '', current = null } = {}) {
  if (res?.ok !== true) return null;
  const path = sitePathOf(href, from);
  if (path === null) return null;
  const sitePages = Array.isArray(res.sitePages) ? res.sitePages : Array.isArray(res.pages) ? res.pages : [];
  const posts = Array.isArray(res.sitePages) && Array.isArray(res.pages) ? res.pages : [];
  const title = (p) => (typeof p.title === 'string' && p.title.trim() !== '' ? p.title.trim() : null);
  const wanted = `/${path}`;
  for (const p of sitePages) {
    if (typeof p?.id !== 'string' || typeof p.path !== 'string') continue;
    if (wanted === pageHref(p.path) || wanted === `/${p.path}`) {
      return p.id === current ? null : { id: p.id, title: title(p) ?? pageHref(p.path), kind: 'page' };
    }
  }
  // A post is published at blog/<id>/ (blog.md §3).
  const post = /^blog\/([a-z0-9-]+)\/(?:index\.html)?$/.exec(path)?.[1];
  if (post) {
    const p = posts.find((q) => q?.id === post);
    if (p && p.id !== current) return { id: p.id, title: title(p) ?? `/blog/${p.id}/`, kind: 'post' };
  }
  return null;
}

/** The editor's address of a page: index.html#p=<id> (as the list of pages opens it). */
export const editorHrefOf = (id) => `index.html#p=${id}`;
