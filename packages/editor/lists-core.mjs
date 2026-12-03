// What the editor does with lists (rendering.md §7.16, editor-ux.md §3.9), apart from the DOM so
// that node can test it: Enter, Backspace and Delete in an item, and the marks typed at the head of
// a paragraph that make it a list. Each function runs edit operations on a parsed page and returns
// where to go on writing: { path, caret } (caret: the number of characters before it). editor.mjs
// reads the words around the caret, and runs one of these as one edit, so one undo step.

const isItem = (n) => n?.type === 'ListItem';
const nodeAt = (doc, path) => path.reduce((n, i) => n.children[i], doc);
const paragraph = (children) => ({ type: 'Text', props: {}, children });
const item = (children) => ({ type: 'ListItem', props: {}, children });

/** The index of the nearest item before (step -1) or after (step 1) `index`, past comments; -1 if none. */
export function itemNear(list, index, step) {
  for (let i = index + step; i >= 0 && i < list.children.length; i += step) {
    if (isItem(list.children[i])) return i;
  }
  return -1;
}

/** The characters of words (Br has none), as the caret counts them in the preview. */
export function textLength(inline) {
  return inline.reduce((n, c) => n + (c.type === 'text' ? c.value.length : c.children ? textLength(c.children) : 0), 0);
}

/** Enter in an item with words on either side of the caret: the words after go into a new item next to it. */
export function splitItem(sf, doc, path, before, after) {
  const list = path.slice(0, -1);
  const next = path.at(-1) + 1;
  sf.edit.setInline(doc, path, before);
  sf.edit.insert(doc, list, next, item(after));
  return { path: [...list, next], caret: 0 };
}

/**
 * Enter in an empty item leaves the list for a paragraph, as a word processor does: after the list
 * from its last item, before it from its first, in place of a list of that item alone, and from an
 * item in the middle between the two lists it is split into.
 */
export function leaveList(sf, doc, path) {
  const listPath = path.slice(0, -1);
  const parent = listPath.slice(0, -1);
  const at = listPath.at(-1);
  const i = path.at(-1);
  const list = nodeAt(doc, listPath);
  const before = itemNear(list, i, -1) >= 0;
  const after = itemNear(list, i, 1) >= 0;
  if (before && after) {
    // What follows the item (comments too) goes into a list of the same kind after this one.
    sf.edit.insert(doc, parent, at + 1, { type: 'List', props: { ...list.props }, children: [] });
    const rest = list.children.length - i - 1;
    for (let k = 0; k < rest; k++) sf.edit.move(doc, [...listPath, i + 1], [...parent, at + 1], k);
  }
  sf.edit.remove(doc, path);
  const gone = list.children.length === 0;
  if (gone) sf.edit.remove(doc, listPath);
  const to = before && !gone ? at + 1 : at;
  sf.edit.insert(doc, parent, to, paragraph([]));
  return { path: [...parent, to], caret: 0 };
}

/**
 * Backspace at the head of an item: its words join the item before it, the caret where they meet.
 * The first item has none before it, so it becomes a paragraph before the list (and the list goes
 * when that was its only item). `own` is the item's words as written so far.
 */
export function joinPrevious(sf, doc, path, own) {
  const listPath = path.slice(0, -1);
  const list = nodeAt(doc, listPath);
  const j = itemNear(list, path.at(-1), -1);
  if (j >= 0) {
    const prev = sf.toJSON(list.children[j]).children;
    sf.edit.setInline(doc, [...listPath, j], [...prev, ...own]);
    sf.edit.remove(doc, path);
    return { path: [...listPath, j], caret: textLength(prev) };
  }
  const parent = listPath.slice(0, -1);
  const at = listPath.at(-1);
  sf.edit.remove(doc, path);
  if (list.children.length === 0) sf.edit.remove(doc, listPath);
  sf.edit.insert(doc, parent, at, paragraph(own));
  return { path: [...parent, at], caret: 0 };
}

/** Delete at the end of an item: the next item's words join it. Null when it is the last item. */
export function joinNext(sf, doc, path, own) {
  const listPath = path.slice(0, -1);
  const list = nodeAt(doc, listPath);
  const k = itemNear(list, path.at(-1), 1);
  if (k < 0) return null;
  const next = sf.toJSON(list.children[k]).children;
  sf.edit.setInline(doc, path, [...own, ...next]);
  sf.edit.remove(doc, [...listPath, k]);
  return { path, caret: textLength(own) };
}

/** An item left empty when writing ends goes, and its list with it when nothing else is left in it. */
export function removeEmptyItem(sf, doc, path) {
  const listPath = path.slice(0, -1);
  sf.edit.remove(doc, path);
  if (nodeAt(doc, listPath).children.length === 0) sf.edit.remove(doc, listPath);
}

// The marks that make a paragraph a list when typed at its head (as in a word processor): a middle
// dot alone, a hyphen or an asterisk and a space, or "1." and a space (half or full width, and the
// no-break space a browser types at the end of a line). "１．" alone is a numbered heading in many
// Japanese documents, so a number needs its space.
const BULLET = /^(?:・|[-*－＊•][ \u00a0\u3000])$/;
const NUMBER = /^[1１][.．][ \u00a0\u3000]$/;

/** The kind of list `typed` (all that stands before the caret in a paragraph) asks for, or null. */
export function listMarker(typed) {
  if (BULLET.test(typed)) return { ordered: false };
  if (NUMBER.test(typed)) return { ordered: true };
  return null;
}

/** A paragraph's words without the mark at their head, or null when they do not start with it. */
export function withoutMarker(inline, typed) {
  const mark = typed.replace(/\u00a0/g, ' ');
  const first = inline[0];
  if (first?.type !== 'text' || !first.value.startsWith(mark)) return null;
  const rest = first.value.slice(mark.length);
  return [...(rest === '' ? [] : [{ type: 'text', value: rest }]), ...inline.slice(1)];
}

/** The paragraph at `path` becomes a list of one item with `words`, numbered or not. */
export function paragraphToList(sf, doc, path, ordered, words) {
  const parent = path.slice(0, -1);
  const at = path.at(-1);
  sf.edit.remove(doc, path);
  sf.edit.insert(doc, parent, at, { type: 'List', props: ordered ? { ordered: 'true' } : {}, children: [item(words)] });
  return { path: [...path, 0], caret: 0 };
}
