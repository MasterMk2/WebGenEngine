// A blog's categories and tags on the screens (docs/design/taxonomy.md §6): what the editor's panel,
// the list of posts and terms.html decide without the DOM, tested by terms-core.test.mjs. The server
// checks the same (Taxonomy.php); these say it before a request is sent.

import { words } from './words.mjs';

export const MAX_NAME = 80;
export const MAX_DESCRIPTION = 300;
export const MAX_ON_POST = { category: 20, tag: 50 };

const CONTROL = /[\u0000-\u001f\u007f]/;
const EDGES = /^[\s　]+|[\s　]+$/g;

/** A name as the server takes it (Taxonomy::cleanName): one line, 1–80 characters, its spaces at either end taken off; null otherwise. */
export function cleanName(text) {
  if (typeof text !== 'string' || CONTROL.test(text)) return null;
  const name = text.replace(EDGES, '');
  return name === '' || [...name].length > MAX_NAME ? null : name;
}

/** A description as the server takes it: one line of 300 characters at most ("" is none); line ends typed become spaces. */
export function cleanDescription(text) {
  const one = String(text ?? '').replace(/[\r\n]+/g, ' ').replace(EDGES, '');
  return CONTROL.test(one) || [...one].length > MAX_DESCRIPTION ? null : one;
}

const same = (a, b) => a.toLowerCase() === b.toLowerCase();

/**
 * The tag names typed in one field: split at commas (, 、 ，) and line ends, a "#" in front taken off,
 * those that are no name and repeated ones (in any case) left out.
 */
export function splitTagNames(text) {
  const out = [];
  for (const part of String(text ?? '').split(/[,、，\n]/)) {
    const name = cleanName(part.replace(/^[\s　]*[#＃]+/, ''));
    if (name !== null && !out.some((n) => same(n, name))) out.push(name);
  }
  return out;
}

/** The tag named `name` (in any case, as the server compares), or undefined. */
export const tagNamed = (tags, name) => tags.find((t) => same(t.name, name));

/** The category `id` and every category under it. */
export function withDescendants(categories, id) {
  const out = [id];
  for (let grew = true; grew;) {
    grew = false;
    for (const c of categories) {
      if (c.parent != null && out.includes(c.parent) && !out.includes(c.id)) {
        out.push(c.id);
        grew = true;
      }
    }
  }
  return out;
}

/** How deep a category is drawn: the server's depth, as the list gives it in tree order. */
const indent = (c) => '\u3000'.repeat(Math.min(c.depth ?? 0, 6));

/** The choices of the list's filter: all, each category (indented under its parent), and none. */
export function filterChoices(categories) {
  return [
    { value: '', label: words('terms.filter.all') },
    ...categories.map((c) => ({ value: String(c.id), label: `${indent(c)}${c.name}` })),
    { value: 'none', label: words('terms.filter.none') },
  ];
}

/**
 * The posts the list shows for a filter: "" all; "none" those with no category; a category's id
 * those with it or one under it, as its page on the site lists them. A category no longer there
 * shows all (the filter is then put back to all by the screen).
 */
export function filterPosts(posts, choice, categories) {
  if (choice === '' || choice == null) return posts;
  if (choice === 'none') return posts.filter((p) => (p.terms?.categories ?? []).length === 0);
  const id = Number(choice);
  if (!categories.some((c) => c.id === id)) return posts;
  const ids = withDescendants(categories, id);
  return posts.filter((p) => (p.terms?.categories ?? []).some((c) => ids.includes(c)));
}

/** Whether a filter still names something there ("" and "none" always do). */
export const filterKnown = (choice, categories) => choice === '' || choice === 'none' || categories.some((c) => String(c.id) === choice);

/** The names of a post's categories, in the order the list has them. */
export function categoryNames(post, categories) {
  const mine = post.terms?.categories ?? [];
  return categories.filter((c) => mine.includes(c.id)).map((c) => c.name);
}

/** The parents a category may be given: none, or any other but those under it (and itself). */
export function parentChoices(categories, id = null) {
  const out = id === null ? [] : withDescendants(categories, id);
  return [{ value: '', label: words('terms.parent.none') }, ...categories.filter((c) => !out.includes(c.id)).map((c) => ({ value: String(c.id), label: `${indent(c)}${c.name}` }))];
}

/**
 * The tags offered under the tag field, never one the post has: those whose name has what is typed
 * (any case), the start first; with nothing typed, the most used. At most `max`.
 */
export function tagSuggestions(tags, typed, chosen, max = 8) {
  const free = tags.filter((t) => !chosen.includes(t.id));
  const q = String(typed ?? '').replace(/^[\s　]*[#＃]+/, '').replace(EDGES, '').toLowerCase();
  if (q === '') return [...free].sort((a, b) => (b.posts ?? 0) - (a.posts ?? 0)).slice(0, max);
  const hits = free.filter((t) => t.name.toLowerCase().includes(q));
  return [...hits.filter((t) => t.name.toLowerCase().startsWith(q)), ...hits.filter((t) => !t.name.toLowerCase().startsWith(q))].slice(0, max);
}

/**
 * Why the tag field gave no name to add (splitTagNames gave none): one longer than a name may be, or
 * nothing typed. Said by its reason, not "入力してください" for a name that is there but too long.
 */
export function tagNamesProblem(text) {
  const parts = String(text ?? '').split(/[,、，\n]/).map((p) => p.replace(/^[\s　]*[#＃]+/, '').replace(EDGES, '')).filter((p) => p !== '');
  const long = parts.find((p) => [...p].length > MAX_NAME);
  if (long !== undefined) return words('terms.tag.too-long', { max: MAX_NAME, length: [...long].length });
  return words('terms.tag.empty');
}

/** How many posts have it, as the list says it. */
export const countLabel = (t) => ((t.posts ?? 0) === 0 ? words('terms.count.none') : words('terms.count', { count: t.posts, published: t.published ?? 0 }));

/** Where its page is on the site, from its root: /category/news/, or /blog/category/news/ in a site's blog. */
export const addressShown = (term, inSite) => `/${inSite ? 'blog/' : ''}${term.address}`;

/** A name taken, in the words of its kind (taxonomy.md §2.3): a category's among its parent's, a tag's among all the tags. */
const NAME_TAKEN = {
  category: words('terms.error.name-taken.category'),
  tag: words('terms.error.name-taken.tag'),
};

/**
 * The words for a refusal of the server, by its reason; undefined for one not of these. `kind`
 * ("category" or "tag") is what was being made or changed; without it a name taken says neither.
 */
export function termProblem(reason, kind) {
  return {
    'invalid-name': words('terms.error.invalid-name'),
    'name-taken': NAME_TAKEN[kind] ?? words('terms.error.name-taken'),
    'invalid-parent': words('terms.error.invalid-parent'),
    'invalid-description': words('terms.error.invalid-description'),
    'too-many': words('terms.error.too-many'),
    'not-found': words('terms.error.not-found'),
    'invalid-terms': words('terms.error.invalid-terms'),
    'not-post': words('terms.error.not-post'),
  }[reason];
}
