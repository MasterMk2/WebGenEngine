// What Backspace at the head of a paragraph and Delete at its end do (editor-ux.md §3.13), apart from the
// DOM so that node can test it, as lists-core.mjs does for items: the paragraph joins the block before
// it (a paragraph, or the last item of a list right before it), or takes in the paragraph after it.
// Each function runs edit operations on a parsed page and returns where to go on writing: { path,
// caret } (caret: the number of characters before it), or null when there is nothing to join with
// (the key then does what it did before: nothing at the edge of the words). editor.mjs runs one of these
// as one edit, the words written so far with it, so one undo step.

import { itemNear, textLength } from './lists-core.mjs';

const nodeAt = (doc, path) => path.reduce((n, i) => n.children[i], doc);

// The index of the nearest block before (step -1) or after (step 1) `index` in `box`, past comments; -1 if none.
function blockNear(box, index, step) {
  for (let i = index + step; i >= 0 && i < box.children.length; i += step) {
    if (box.children[i].type !== 'comment') return i;
  }
  return -1;
}

/**
 * Backspace at the head of a paragraph: its words ($own, as written so far) join the end of the block
 * before it, when that is a paragraph (which keeps its own size and alignment, as a word processor's
 * paragraph before does) or a list (its last item); the caret where they meet. Null for any other block
 * before it (a heading, a picture, a box) and for the first block of its box: nothing to join with.
 */
export function joinParagraphPrevious(sf, doc, path, own) {
  const parent = path.slice(0, -1);
  const box = nodeAt(doc, parent);
  const j = blockNear(box, path.at(-1), -1);
  if (j < 0) return null;
  const prev = box.children[j];
  let into = null;
  if (prev.type === 'Text') into = [...parent, j];
  if (prev.type === 'List') {
    const k = itemNear(prev, prev.children.length, -1);
    if (k >= 0) into = [...parent, j, k];
  }
  if (into === null) return null;
  const words = sf.toJSON(nodeAt(doc, into)).children;
  sf.edit.setInline(doc, into, [...words, ...own]);
  sf.edit.remove(doc, path);
  return { path: into, caret: textLength(words) };
}

/**
 * Delete at the end of a paragraph: the paragraph right after it (past comments) joins it, the caret
 * where they meet. Null when the next block is not a paragraph (or there is none).
 */
export function joinParagraphNext(sf, doc, path, own) {
  const parent = path.slice(0, -1);
  const box = nodeAt(doc, parent);
  const k = blockNear(box, path.at(-1), 1);
  if (k < 0 || box.children[k].type !== 'Text') return null;
  const next = sf.toJSON(box.children[k]).children;
  sf.edit.setInline(doc, path, [...own, ...next]);
  sf.edit.remove(doc, [...parent, k]);
  return { path, caret: textLength(own) };
}
