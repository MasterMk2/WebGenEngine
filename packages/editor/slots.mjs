// Turning a drag into an intent: the drop becomes a slot (parent, index) in the tree,
// never a coordinate. Pure functions of rectangles and paths, so they run in node.
// Spec: docs/design/editor.md §3.

import { words } from './words.mjs';

// Groups rects that share a line (wrapping horizontal Stack, Grid rows).
function rows(rects) {
  const out = [];
  rects.forEach((r, i) => {
    const row = out[out.length - 1];
    if (row && r.top < row.bottom) {
      row.items.push(i);
      row.bottom = Math.max(row.bottom, r.bottom);
    } else {
      out.push({ top: r.top, bottom: r.bottom, items: [i] });
    }
  });
  return out;
}

// Returns k in 0..rects.length: insert before the k-th child.
// axis: 'vertical' (Section, vertical Stack, the page) or 'flow' (horizontal Stack, Grid).
export function slotIndex(axis, rects, point) {
  if (rects.length === 0) return 0;
  if (axis === 'vertical') {
    const k = rects.findIndex((r) => point.y < (r.top + r.bottom) / 2);
    return k < 0 ? rects.length : k;
  }
  const lines = rows(rects);
  const line = lines.find((l) => point.y < l.bottom) ?? lines[lines.length - 1];
  for (const i of line.items) {
    if (point.x < (rects[i].left + rects[i].right) / 2) return i;
  }
  return line.items[line.items.length - 1] + 1;
}

// Near the leading or trailing edge of a container (along its parent's axis) the drop
// means "beside it", so the editor looks at the parent instead of nesting inside.
export function nearEdge(parentAxis, rect, point, maxBand = 24) {
  if (parentAxis === 'vertical') {
    const band = Math.min(maxBand, (rect.bottom - rect.top) * 0.25);
    return point.y < rect.top + band || point.y > rect.bottom - band;
  }
  const band = Math.min(maxBand, (rect.right - rect.left) * 0.25);
  return point.x < rect.left + band || point.x > rect.right - band;
}

// Where to draw the insertion line for slot k, in the same coordinates as the rects.
export function slotGuide(axis, container, rects, k) {
  if (rects.length === 0) {
    return { x1: container.left, y1: container.top + 4, x2: container.right, y2: container.top + 4 };
  }
  if (axis === 'vertical') {
    const y = k === 0 ? rects[0].top - 2 : k === rects.length ? rects[k - 1].bottom + 2 : (rects[k - 1].bottom + rects[k].top) / 2;
    return { x1: container.left, y1: y, x2: container.right, y2: y };
  }
  const r = k < rects.length ? rects[k] : rects[k - 1];
  const x = k < rects.length ? r.left - 2 : r.right + 2;
  return { x1: x, y1: r.top, x2: x, y2: r.bottom };
}

// The lines of every slot of a container while dragging (docs/design/align.md §2): where the block may
// go, the one it snaps to drawn over them. An empty container has its one slot.
export function slotGuides(axis, container, rects) {
  return Array.from({ length: rects.length + 1 }, (_, k) => slotGuide(axis, container, rects, k));
}

// Slot k as the block's place once it is there: `self` is where the dragged block is among the
// container's blocks (-1 when it comes from elsewhere), as it is taken out of the count first.
export function placeAfterDrop(k, self = -1) {
  return self >= 0 && self < k ? k - 1 : k;
}

// The place (0-based, as placeAfterDrop gives it) in people's words: a grid's row and column, else the order.
export function placeWords(type, props, place) {
  if (type === 'Grid') {
    const columns = Math.max(1, Number(props?.columns) || 1);
    return words('editor-aux.slots.grid-place', { row: Math.floor(place / columns) + 1, col: (place % columns) + 1 });
  }
  return words('editor-aux.slots.place', { place: place + 1 });
}

const ACROSS = {
  start: words('editor-aux.slots.align.start'),
  center: words('editor-aux.slots.align.center'),
  end: words('editor-aux.slots.align.end'),
  between: words('editor-aux.slots.align.between'),
};
const UPDOWN = {
  start: words('editor-aux.slots.valign.start'),
  center: words('editor-aux.slots.valign.center'),
  end: words('editor-aux.slots.valign.end'),
};

// The lines a group lines its blocks up on (R5's centre line and edges, align.md §2), in `box` (the
// group's room inside its padding), with their words. A vertical group places across by `align`; a
// horizontal one by `justify`, and up and down by `align`. None set, or stretched: no line.
export function alignGuide(type, props = {}, box) {
  const lines = [];
  const lineWords = [];
  if (type !== 'Stack') return { lines, words: lineWords };
  const horizontal = props.direction === 'horizontal';
  const across = horizontal ? props.justify : props.align;
  const x = { start: box.left, center: (box.left + box.right) / 2, end: box.right }[across];
  if (x !== undefined) lines.push({ x1: x, y1: box.top, x2: x, y2: box.bottom });
  if (ACROSS[across] && (x !== undefined || across === 'between')) lineWords.push(ACROSS[across]);
  if (horizontal) {
    const y = { start: box.top, center: (box.top + box.bottom) / 2, end: box.bottom }[props.align];
    if (y !== undefined) {
      lines.push({ x1: box.left, y1: y, x2: box.right, y2: y });
      lineWords.push(UPDOWN[props.align]);
    }
  }
  return { lines, words: lineWords };
}

// What the drag says (align.md §2): "ボタン → グループ（中央揃え）の 2 番目", or that it stays.
export function dropWords({ name, container, align = [], place, stays = false }) {
  if (align.length > 0) {
    const how = align.join(words('editor-aux.slots.align-separator'));
    return words(stays ? 'editor-aux.slots.drop-align-stays' : 'editor-aux.slots.drop-align', { name, container, how, place });
  }
  return words(stays ? 'editor-aux.slots.drop-stays' : 'editor-aux.slots.drop', { name, container, place });
}

const startsWith = (path, prefix) => prefix.length <= path.length && prefix.every((v, i) => path[i] === v);

// Converts "drop `from` into `parent` before tree index `index`" (counted in the current tree)
// into the arguments of edit.move, whose parent and index are counted after `from` is detached.
// Returns { noop: true } when nothing would change, or { error } when the drop is impossible.
export function moveArgs(from, parent, index) {
  if (startsWith(parent, from)) return { error: words('editor-aux.slots.move-into-self') };
  const depth = from.length - 1;
  const fromIndex = from[depth];
  const fromParent = from.slice(0, depth);
  const to = [...parent];
  if (startsWith(to, fromParent) && to.length > depth && to[depth] > fromIndex) to[depth]--;
  let at = index;
  const sameParent = to.length === fromParent.length && startsWith(to, fromParent);
  if (sameParent) {
    if (index > fromIndex) at--;
    if (at === fromIndex) return { noop: true };
  }
  return { parent: to, index: at };
}
