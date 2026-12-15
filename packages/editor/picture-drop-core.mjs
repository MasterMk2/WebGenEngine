// Pictures dropped on the preview or pasted into the editor (editor-ux.md §3.14): which files are
// pictures, and where they go. The decisions only, with no DOM, so node can test them; editor.mjs
// reads the files, sends them as 「画像を選択…」 does, and puts them in the page.

/** The kinds of picture an Image block takes (the file input's own accept, the server's). */
export const PICTURE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

/** At most this many pictures go in at one drop (each is one upload, one after another). */
export const MAX_PICTURES = 10;

/** Whether a drag carries files from the computer (not words or a block of the preview). */
export const carriesFiles = (types) => Array.from(types ?? []).includes('Files');

/**
 * The files of a drop or a paste that are pictures, in their order, at most MAX_PICTURES; with how
 * many files were left (not pictures) and how many pictures were left over the limit.
 */
export function picturesIn(files) {
  const all = Array.from(files ?? []);
  const pictures = all.filter((f) => PICTURE_TYPES.includes(f?.type));
  return {
    pictures: pictures.slice(0, MAX_PICTURES),
    notPictures: all.length - pictures.length,
    over: Math.max(0, pictures.length - MAX_PICTURES),
  };
}

/**
 * Where a picture can stand for an insertion asked at `parent`/`index`: there when that box takes a
 * picture; else after the nearest box around it, climbing until a box takes one (a picture dropped
 * on a button's row goes after the row). null when no box up to the page takes one.
 * `typeAt(path)` is the type of the block at a path ([] is the page); `canHold(type)` whether a
 * box of that type may hold an Image.
 */
export function placeFor(parent, index, { typeAt, canHold }) {
  if (canHold(typeAt(parent))) return { parent, index };
  let p = parent;
  while (p.length > 0) {
    const up = p.slice(0, -1);
    if (canHold(typeAt(up))) return { parent: up, index: p.at(-1) + 1 };
    p = up;
  }
  return null;
}

/**
 * Where a drop goes: on a picture of the page, one file replaces it; otherwise the pictures go where
 * the drop's line is (`target`: dropTarget's parent and index), or as near as a picture may stand.
 * `hit`: the block under the pointer ({ path, type }) or null.
 */
export function dropPlan({ hit, target, count }, place) {
  if (hit?.type === 'Image' && count === 1) return { kind: 'replace', path: hit.path };
  const at = target ? placeFor(target.parent, target.index, place) : null;
  return at ? { kind: 'insert', ...at } : null;
}

/**
 * Where a paste goes: with a picture chosen, one file replaces it; with a box chosen that takes a
 * picture, at its end; with another block chosen, after it; with nothing chosen, at the end of the
 * page's last box that takes one. `selected`: the chosen block's path or null; `count(path)`: how
 * many blocks a box holds; `top`: how many blocks the page holds.
 */
export function pastePlan({ selected, count: files }, { typeAt, canHold, count, top }) {
  const place = { typeAt, canHold };
  if (selected && selected.length > 0) {
    const type = typeAt(selected);
    if (type === 'Image' && files === 1) return { kind: 'replace', path: selected };
    if (canHold(type)) return { kind: 'insert', parent: selected, index: count(selected) };
    const at = placeFor(selected.slice(0, -1), selected.at(-1) + 1, place);
    return at ? { kind: 'insert', ...at } : null;
  }
  if (canHold(typeAt([]))) return { kind: 'insert', parent: [], index: top };
  for (let i = top - 1; i >= 0; i--) {
    if (canHold(typeAt([i]))) return { kind: 'insert', parent: [i], index: count([i]) };
  }
  return null;
}

/**
 * Whether an insertion still fits the page as it is now (the pictures are sent before they are put
 * in, and the page may change meanwhile): its box is still there, still takes a picture, and the
 * place is within it.
 */
export function stillFits(at, { typeAt, canHold, count }) {
  const type = typeAt(at.parent);
  return type != null && canHold(type) && at.index <= count(at.parent);
}
