// The editor's keys for choosing, writing and moving blocks without a pointer (docs/design/editor-ux.md
// §4.3), without the DOM, so that node can test them (keys-core.test.mjs). The editor (editor.mjs)
// gives the blocks the preview draws, in its order, as paths (lists of indexes in the source's tree);
// what is chosen next, where a block cut goes, and the words a screen reader is told come from here.

import { words } from './words.mjs';

const same = (a, b) => Array.isArray(a) && Array.isArray(b) && a.length === b.length && a.every((v, i) => v === b[i]);
const under = (prefix, path) => prefix.length < path.length && prefix.every((v, i) => path[i] === v);

/**
 * What a key does on the preview (outside of writing in a block): an action, or null for none here.
 * `onCanvas`: the key came to the preview itself (its frame, or its page while nothing is written),
 * not to a button, a menu or a field. `selected`: a block is chosen. `cut`: one waits to be moved.
 * Nothing while an input method composes (R2: its Enter and Esc are its own).
 */
export function canvasAction(e, { onCanvas, selected, cut }) {
  if (e.isComposing || e.keyCode === 229) return null;
  const mod = e.ctrlKey || e.metaKey;
  const key = String(e.key ?? '');
  if (key === 'Escape' && cut) return 'cancel-cut';
  if (!onCanvas || e.altKey) return null;
  if (!mod && !e.shiftKey) {
    const moves = { ArrowDown: 'next', ArrowUp: 'previous', ArrowRight: 'child', ArrowLeft: 'parent', Home: 'first', End: 'last' };
    if (moves[key]) return moves[key];
    if (key === 'Enter' && selected) return 'enter';
  }
  if (mod && !e.shiftKey && key.toLowerCase() === 'x' && selected) return 'cut';
  if (mod && !e.shiftKey && key.toLowerCase() === 'v' && cut) return 'paste';
  return null;
}

/** The blocks drawn, as paths in the order the preview draws them, each once (a Part drawn as several blocks has its path on each). */
export function blockOrder(keys) {
  const seen = new Set();
  const out = [];
  for (const k of keys) {
    if (typeof k !== 'string' || seen.has(k)) continue;
    seen.add(k);
    // The page itself ("") is never chosen: it has no box of its own.
    if (k !== '') out.push(k.split('.').map(Number));
  }
  return out;
}

/**
 * The block chosen after `action` from `selected` (null: none chosen), among `order` (blockOrder's):
 * { path } when it changes, or { edge } when there is none that way (first, last, inside, outside).
 * Down and up go through every block in the order drawn, a box before what it holds (as a tree's
 * rows); right goes into a box (its first block drawn), left out of it (the nearest box drawn that
 * holds it).
 */
export function step(order, selected, action) {
  if (order.length === 0) return { edge: 'empty' };
  const at = selected ? order.findIndex((p) => same(p, selected)) : -1;
  switch (action) {
    case 'first':
      return { path: order[0] };
    case 'last':
      return { path: order.at(-1) };
    case 'next':
      if (at < 0) return { path: order[0] };
      return at + 1 < order.length ? { path: order[at + 1] } : { edge: 'last' };
    case 'previous':
      if (at < 0) return { path: order.at(-1) };
      return at > 0 ? { path: order[at - 1] } : { edge: 'first' };
    case 'child': {
      if (!selected) return { path: order[0] };
      const inside = order.find((p) => under(selected, p));
      return inside ? { path: inside } : { edge: 'inside' };
    }
    case 'parent': {
      if (!selected) return { edge: 'outside' };
      const boxes = order.filter((p) => under(p, selected));
      return boxes.length > 0 ? { path: boxes.reduce((a, b) => (b.length > a.length ? b : a)) } : { edge: 'outside' };
    }
    default:
      return { edge: 'none' };
  }
}

/**
 * Where a block cut (`from`) goes when it is pasted with `at` chosen, counted in the tree as it is
 * now (slots.mjs moveArgs makes edit.move's of it): into a box chosen that takes it, as its last
 * block; after any other block chosen (a box that does not take it too: a section after a section),
 * in the same box; at the end of the page when none is chosen. `isBox(path)`: whether the block there
 * holds blocks; `takes(path)`: whether that box may hold the block cut (true when not given);
 * `count(path)`: the children it has in the tree now, comments too (the page's for []), so the index
 * is its end. { error } when it would go into itself.
 */
export function pasteTarget(from, at, { isBox, count, takes = () => true }) {
  if (at && (same(at, from) || under(from, at))) return { error: 'self' };
  if (!at) return { parent: [], index: count([]) };
  if (isBox(at) && takes(at)) return { parent: at, index: count(at) };
  return { parent: at.slice(0, -1), index: at.at(-1) + 1 };
}

const clip = (s, max) => {
  const words = String(s ?? '').replace(/\s+/g, ' ').trim();
  const chars = [...words];
  return chars.length > max ? `${chars.slice(0, max - 1).join('')}…` : words;
};

/**
 * What a screen reader is told when a block is chosen: its name, its words (cut to 30 characters),
 * and where it is (the box it is in, and its place there).
 */
export function chosenBlockWords({ name, text = '', box, place }) {
  const clipped = clip(text, 30);
  return clipped
    ? words('editor-aux.keys.chosen-text', { name, text: clipped, box, place })
    : words('editor-aux.keys.chosen', { name, box, place });
}

/** What is said when a block was moved by the keys (Alt+↑↓, Ctrl+V): where it is now. */
export const movedWords = ({ name, box, place }) => words('editor-aux.keys.moved', { name, box, place });

/** What is said when the keys find no block that way (step's edge). */
export const EDGE_WORDS = {
  first: words('editor-aux.keys.edge.first'),
  last: words('editor-aux.keys.edge.last'),
  inside: words('editor-aux.keys.edge.inside'),
  outside: words('editor-aux.keys.edge.outside'),
  empty: words('editor-aux.keys.edge.empty'),
};

/** What is said of a block cut, waiting for where it goes (Ctrl+X). */
export const cutWords = (name) => words('editor-aux.keys.cut', { name });

/** What is said when a block cut cannot go where it is pasted. */
export const pasteRefusal = (why, name, box) => ({
  self: words('editor-aux.keys.refuse.self', { name }),
  place: words('editor-aux.keys.refuse.place', { name, box }),
  stale: words('editor-aux.keys.refuse.stale'),
}[why] ?? words('editor-aux.keys.refuse.generic', { name }));
