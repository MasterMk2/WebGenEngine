// A blog post's featured picture in the editor (docs/design/blog.md §15; editor-ux.md §5, "記事の設定"):
// what is decided without the DOM. The server keeps the picture's name only (an upload's, in media/);
// the editor shows and chooses it by its address as an Image block has one (../media/<name>).

import { words } from './words.mjs';

/** The name the server keeps, of an address chosen or uploaded (../media/<name>), or null when it is no upload's picture. */
export function featuredName(src) {
  const m = /^\.\.\/media\/([0-9a-f]{16}\.(?:jpg|png|gif|webp))$/.exec(String(src ?? ''));
  return m === null ? null : m[1];
}

/** The address the editor shows a kept name at (its page is one folder down, as a post's). */
export const featuredSrc = (name) => (typeof name === 'string' && featuredName(`../media/${name}`) !== null ? `../media/${name}` : '');

/** The line under the field: what the picture is used for, and what is used without one. */
export function featuredHint(name) {
  return words(name ? 'editor-aux.featured.hint.set' : 'editor-aux.featured.hint.empty');
}

/** The words after a save: the site changes at once where the post is published, as its title does. */
export function featuredSaved(name, published) {
  if (name) return words(published ? 'editor-aux.featured.saved-live' : 'editor-aux.featured.saved');
  return words(published ? 'editor-aux.featured.removed-live' : 'editor-aux.featured.removed');
}

/** Why a save was refused, in the screen's words (the server's own words first, as the editor says them). */
export function featuredRefusal(res) {
  if (res?.reason === 'invalid-featured') return words('editor-aux.featured.invalid');
  if (res?.reason === 'forbidden') return words('editor-aux.featured.forbidden');
  if (res?.reason === 'invalid-title' || res?.reason === 'invalid-date') return words('editor-aux.featured.invalid-meta');
  if (res?.reason === 'network') return words('editor-aux.featured.network');
  if (typeof res?.message === 'string' && res.message !== '') return res.message;
  return words('editor-aux.featured.save-failed');
}
