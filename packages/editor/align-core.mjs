// Layout drift in a page's tree (docs/design/align.md §3, R5): what is found, what each finding says
// and how it is fixed. The tree only, with no DOM and no sizes measured, so node can test it; the
// editor lists the findings, fixes one, or many after a preview. A fix is an intent (an attribute's
// token or value, or a block taken away), never a number. What a finding says is in the tables
// (words/<language>/align.json, docs/design/admin-english.md).

import { words } from './words.mjs';

/** The attributes of placing and spacing that blocks of one shape should share (align.md §3.1). */
export const LAYOUT_ATTRS = {
  Section: ['padding', 'width'],
  Stack: ['direction', 'align', 'justify', 'gap', 'wrap'],
  Grid: ['columns', 'gap'],
  Heading: ['level', 'align'],
  Text: ['size', 'align'],
  Button: ['width'],
  Image: ['ratio'],
  Embed: ['ratio'],
};

/** How many blocks of one shape it takes to say which way they lean. */
export const MIN_REPEAT = 3;

/** The order fixes of one block are made in, after the blocks behind it (applyFixes). */
const KIND_ORDER = ['repeat', 'edge-break', 'break-run', 'empty-text', 'empty-box'];

const isBlock = (c) => c.type !== 'comment' && c.type !== 'text';
// A block's blocks, each with its index among all the children (comments count in a path).
const blocksOf = (node) => (node.children ?? []).map((c, i) => [c, i]).filter(([c]) => isBlock(c));
const isFlow = (node) => node.type === 'Grid' || node.type === 'Row' || (node.type === 'Stack' && node.props?.direction === 'horizontal');

// A block's shape: its type, and a container's blocks' shapes in order. Words and comments do not count.
function shapeOf(node, kinds) {
  if (kinds.get(node.type) !== 'container') return node.type;
  return `${node.type}(${blocksOf(node).map(([c]) => shapeOf(c, kinds)).join(',')})`;
}

// The block and the blocks in it, each with where it is in the block (`rel`, counting blocks only) and in the page.
function positions(node, path, kinds, rel = []) {
  const out = [{ rel: rel.join('.'), path, node }];
  if (kinds.get(node.type) === 'container') {
    blocksOf(node).forEach(([c, i], j) => out.push(...positions(c, [...path, i], kinds, [...rel, j])));
  }
  return out;
}

const WORDS_CUT = 14;
const INLINE = new Set(['Link', 'Strong', 'Em', 'Small', 'Color', 'Mark', 'Underline']);
// The first words of a block, to tell it from the others in the list ('' when it has none).
export function excerptOf(node) {
  const parts = [];
  const walk = (n) => {
    if (n.type === 'text') parts.push(n.value);
    else if (n.type === 'Br') parts.push(' ');
    else if (n.type === 'Details' && n.props?.summary) parts.push(n.props.summary, ' ');
    if (n.type !== 'comment' && Array.isArray(n.children)) n.children.forEach(walk);
    // Blocks' words are apart: a heading's and the paragraph's under it.
    if (n.type !== 'text' && !INLINE.has(n.type)) parts.push(' ');
  };
  walk(node);
  const chars = [...parts.join('').replace(/\s+/g, ' ').trim()];
  return chars.length > WORDS_CUT ? `${chars.slice(0, WORDS_CUT).join('')}…` : chars.join('');
}

// Whether words (inline children) hold anything to read: a Br or spaces alone do not.
function hasWords(children) {
  return (children ?? []).some((c) => (c.type === 'text' ? /\S/.test(c.value) : c.type !== 'Br' && hasWords(c.children)));
}
const blank = (c) => c.type === 'text' && !/\S/.test(c.value);

// The line breaks at the start and at the end of a block's words (with the spaces between them), as
// index ranges of its children: [start, end) of the leading ones and of the trailing ones.
function edgeBreaks(children) {
  let a = 0;
  let lead = 0;
  while (a < children.length && (children[a].type === 'Br' || blank(children[a]))) {
    if (children[a].type === 'Br') lead++;
    a++;
  }
  let b = children.length;
  let trail = 0;
  while (b > a && (children[b - 1].type === 'Br' || blank(children[b - 1]))) {
    if (children[b - 1].type === 'Br') trail++;
    b--;
  }
  return { lead: lead > 0 ? [0, a] : null, trail: trail > 0 ? [b, children.length] : null };
}

// The runs of two or more line breaks inside a paragraph's words (not at its edges), as index ranges.
function breakRuns(children) {
  const { lead, trail } = edgeBreaks(children);
  const from = lead ? lead[1] : 0;
  const to = trail ? trail[0] : children.length;
  const runs = [];
  let i = from;
  while (i < to) {
    if (children[i].type !== 'Br') {
      i++;
      continue;
    }
    let j = i;
    let n = 0;
    while (j < to && (children[j].type === 'Br' || blank(children[j]))) {
      if (children[j].type === 'Br') n++;
      j++;
    }
    // Spaces after the last break of a run belong to the words after it.
    let end = j;
    while (end > i && children[end - 1].type !== 'Br') end--;
    if (n >= 2) runs.push([i, end]);
    i = j;
  }
  return runs;
}

/**
 * The drifts in a page (align.md §3.1), in the order of the page. `schema` is the components'
 * schema; `doc` the tree (as the source format parses it, or its JSON). Each finding has `kind`,
 * `key` (the same finding has the same key in another tree of the same page), `path` (of the block
 * the fix changes) and what its words need.
 */
export function findDrifts(schema, doc) {
  const kinds = new Map(schema.components.map((c) => [c.name, c.kind]));
  const out = [];
  const seen = new Set();
  const add = (f) => {
    if (seen.has(f.key)) return;
    seen.add(f.key);
    out.push(f);
  };

  const visit = (node, path) => {
    if (node.type !== 'document') {
      const kind = kinds.get(node.type);
      // A Part is a reference to one of the site's parts (source-format.md §13): never an empty box, even
      // with no Fill (it shows the part as the part has it), and its Fills are no blocks of the page.
      if (kind === 'container' && node.type !== 'Part' && (node.children ?? []).length === 0) {
        add({ kind: 'empty-box', key: `empty-box:${path.join('.')}`, path, type: node.type, node });
      }
      if (node.type === 'Heading' || node.type === 'Text') {
        const kids = node.children ?? [];
        if (!hasWords(kids)) {
          add({ kind: 'empty-text', key: `empty-text:${path.join('.')}`, path, type: node.type, node, breaks: kids.some((c) => c.type === 'Br') });
        } else {
          const { lead, trail } = edgeBreaks(kids);
          if (lead || trail) add({ kind: 'edge-break', key: `edge-break:${path.join('.')}`, path, type: node.type, node, lead: Boolean(lead), trail: Boolean(trail), excerpt: excerptOf(node) });
          const runs = node.type === 'Text' ? breakRuns(kids) : [];
          if (runs.length > 0) add({ kind: 'break-run', key: `break-run:${path.join('.')}`, path, type: node.type, node, parts: runs.length + 1, excerpt: excerptOf(node) });
        }
      }
    }
    if (node.type === 'document' || (kinds.get(node.type) === 'container' && node.type !== 'Part')) {
      repeats(node, path, kinds, add);
      for (const [c, i] of blocksOf(node)) visit(c, [...path, i]);
    }
  };
  visit(doc, []);
  // Outer groups are looked at first (so they win a block both see); the list is in the page's order.
  return out.sort((a, b) => comparePaths(a.path, b.path) || KIND_ORDER.indexOf(a.kind) - KIND_ORDER.indexOf(b.kind) || (a.attr ?? '').localeCompare(b.attr ?? ''));
}

// Blocks of one shape side by side in `container` whose placing differs from most of them. Only side
// by side, in a row or a grid (align.md §3.1): one under another, blocks are the page's flow, not a
// repeat. Sections of a heading and words under the page's title section are of one shape, and their
// title is meant to differ (a level 1 among level 2s).
function repeats(container, path, kinds, add) {
  if (!isFlow(container)) return;
  const groups = new Map();
  for (const [c, i] of blocksOf(container)) {
    const shape = shapeOf(c, kinds);
    if (!groups.has(shape)) groups.set(shape, []);
    groups.get(shape).push({ node: c, index: i });
  }
  for (const members of groups.values()) {
    if (members.length < MIN_REPEAT) continue;
    const lists = members.map((m) => positions(m.node, [...path, m.index], kinds));
    lists[0].forEach((first, p) => {
      for (const attr of LAYOUT_ATTRS[first.node.type] ?? []) {
        const values = lists.map((l) => l[p].node.props?.[attr] ?? null);
        const counts = new Map();
        for (const v of values) counts.set(v, (counts.get(v) ?? 0) + 1);
        if (counts.size < 2) continue;
        const [major, n] = [...counts].sort((a, b) => b[1] - a[1])[0];
        if (n * 2 <= values.length || n < 2) continue;
        values.forEach((v, m) => {
          if (v === major) return;
          const at = lists[m][p].path;
          add({
            kind: 'repeat', key: `repeat:${at.join('.')}:${attr}`, path: at, attr, value: v, to: major,
            type: first.node.type, node: lists[m][p].node, rel: first.rel,
            container: container.type, containerNode: container, member: members[m].node, nth: m + 1, count: members.length,
            excerpt: excerptOf(members[m].node),
          });
        });
      }
    });
  }
}

/** Paths in the order of the page (a block before the blocks in it). */
export function comparePaths(a, b) {
  for (let i = 0; i < Math.min(a.length, b.length); i++) if (a[i] !== b[i]) return a[i] - b[i];
  return a.length - b.length;
}

/**
 * What a finding says and what fixing it does, in the screen's words (align.md §5). `w` names things:
 * `name(type, node)` a block, `attr(type, attr)` an attribute, `value(type, attr, value)` a value
 * (null: none set).
 */
export function driftWords(f, w) {
  const name = w.name(f.type, f.node);
  const about = f.excerpt ? words('align.excerpt', { excerpt: f.excerpt }) : '';
  switch (f.kind) {
    case 'repeat': {
      const values = {
        container: w.name(f.container, f.containerNode), member: w.name(f.member.type, f.member), count: f.count, nth: f.nth, about, name,
        attr: w.attr(f.type, f.attr), value: w.value(f.type, f.attr, f.value), to: w.value(f.type, f.attr, f.to),
      };
      const what = words(f.rel === '' ? 'align.repeat.what' : 'align.repeat.what-inside', values);
      const fix = f.to === null ? words('align.repeat.fix-unset') : words('align.repeat.fix', { value: values.to });
      return { what, fix };
    }
    case 'empty-box':
      return { what: words('align.empty-box.what', { name }), fix: words('align.fix.delete') };
    case 'empty-text':
      return { what: words(f.breaks ? 'align.empty-text.what-breaks' : 'align.empty-text.what', { name }), fix: words('align.fix.delete') };
    case 'edge-break': {
      const key = f.lead && f.trail ? 'align.edge-break.both' : f.lead ? 'align.edge-break.lead' : 'align.edge-break.trail';
      return { what: words(key, { name, about }), fix: words('align.edge-break.fix') };
    }
    case 'break-run':
      return { what: words('align.break-run.what', { name, about }), fix: words('align.break-run.fix', { parts: f.parts }) };
    default:
      return { what: f.kind, fix: '' };
  }
}

// A node of the tree as the source format's edits take it (source-format.md §10).
function toJson(n) {
  if (n.type === 'text' || n.type === 'comment') return { type: n.type, value: n.value };
  const out = { type: n.type, props: { ...n.props } };
  if (n.children) out.children = n.children.map(toJson);
  if (n.raw !== undefined) out.raw = n.raw;
  return out;
}

const nodeAt = (doc, path) => path.reduce((n, i) => n?.children?.[i], doc);

// One finding fixed in `doc` with the source format's edits, from what the block holds now (another fix
// may have changed it). Returns the blocks it changed or added, and whether it took the block away.
function fixOne(sf, doc, f) {
  const node = nodeAt(doc, f.path);
  if (!node || node.type !== f.type) return { changed: [], removed: false };
  switch (f.kind) {
    case 'repeat':
      if ((node.props?.[f.attr] ?? null) === f.to) return { changed: [], removed: false };
      sf.edit.setProp(doc, f.path, f.attr, f.to);
      return { changed: [node], removed: false };
    case 'empty-box':
    case 'empty-text':
      // Only a block that is still empty is taken away.
      if (f.kind === 'empty-box' ? (node.children ?? []).length > 0 : hasWords(node.children)) return { changed: [], removed: false };
      sf.edit.remove(doc, f.path);
      return { changed: [], removed: true };
    case 'edge-break': {
      const { lead, trail } = edgeBreaks(node.children);
      if (!lead && !trail) return { changed: [], removed: false };
      const from = lead ? lead[1] : 0;
      const to = trail ? trail[0] : node.children.length;
      sf.edit.setInline(doc, f.path, node.children.slice(from, to).map(toJson));
      return { changed: [node], removed: false };
    }
    case 'break-run': {
      const runs = breakRuns(node.children);
      if (runs.length === 0) return { changed: [], removed: false };
      const kids = node.children;
      const parts = [];
      let at = 0;
      for (const [a, b] of runs) {
        parts.push(kids.slice(at, a));
        at = b;
      }
      parts.push(kids.slice(at));
      const [first, ...rest] = parts.filter((p) => hasWords(p)).map((p) => p.map(toJson));
      const props = { ...node.props };
      sf.edit.setInline(doc, f.path, first);
      const parent = f.path.slice(0, -1);
      const index = f.path.at(-1);
      rest.forEach((children, k) => sf.edit.insert(doc, parent, index + 1 + k, { type: node.type, props, children }));
      const holder = nodeAt(doc, parent);
      return { changed: [node, ...rest.map((_, k) => holder.children[index + 1 + k])], removed: false };
    }
    default:
      return { changed: [], removed: false };
  }
}

/**
 * Fixes `findings` in `doc` (a tree the source format parsed: its edits change it), as one edit: the
 * blocks behind first, so that taking a block away or splitting a paragraph leaves the paths of those
 * before it as they were. Returns where the changed blocks are now (`changed`) and where the removed
 * ones were (`removed`), for the preview (align.md §3.3).
 */
export function applyFixes(sf, doc, findings) {
  const order = [...findings].sort((a, b) => comparePaths(b.path, a.path) || KIND_ORDER.indexOf(a.kind) - KIND_ORDER.indexOf(b.kind));
  const touched = new Set();
  const removed = [];
  for (const f of order) {
    if (removed.some((r) => comparePaths(r, f.path) === 0 || isUnder(f.path, r))) continue;
    const done = fixOne(sf, doc, f);
    for (const n of done.changed) touched.add(n);
    if (done.removed) removed.push(f.path);
  }
  return { changed: pathsOf(doc, touched), removed: removed.sort(comparePaths) };
}

const isUnder = (path, prefix) => path.length > prefix.length && prefix.every((v, i) => path[i] === v);

// Where the given nodes stand in `doc`, in the order of the page.
function pathsOf(doc, nodes) {
  const out = [];
  const walk = (n, path) => (n.children ?? []).forEach((c, i) => {
    if (!isBlock(c)) return;
    const at = [...path, i];
    if (nodes.has(c)) out.push(at);
    walk(c, at);
  });
  walk(doc, []);
  return out;
}

/** The finding of `key` in `findings`, or null (the page changed since the list was made). */
export const findingOf = (findings, key) => findings.find((f) => f.key === key) ?? null;

/** Whether a batch fix takes a finding from the start (align.md §3.3): not those that follow the most. */
export const chosenAtFirst = (f) => f.kind !== 'repeat';
