// Colours, markers and underlines put on or taken off words chosen while writing (rendering.md
// §7.18, editor-ux.md §3.11). Works on the inline nodes of the source format, as inlineFromDom reads
// them. Places count the text in UTF-16 code units and each line break (Br) as one, as a DOM range
// over the same words does. No DOM here, so node tests it; editor.mjs maps the selection to places.
//
// Putting a mark on a range takes the marks of its kind off that range first (a colour never stands
// in a colour), then wraps the words: inside the marks that reach out of the range, around those
// wholly in it, so the marks already there are split as little as possible. Whether the result may
// stand there (a colour in a link, a link in an underline) is the schema's to say: the editor checks
// it with the source format's own setInline before anything is written.

const lengthOf = (piece) => (piece.text !== undefined ? piece.text.length : 1);
const within = (piece, start, end) => piece.start >= start && piece.start + lengthOf(piece) <= end;

// The words and line breaks in order, each with the inline nodes it stands in (`stack`, outermost
// first), and where each of those nodes begins and ends.
function piecesOf(list) {
  const pieces = [];
  const extent = new Map();
  let at = 0;
  const walk = (nodes, stack) => {
    for (const n of nodes) {
      if (n.type === 'text') {
        if (n.value !== '') pieces.push({ text: n.value, stack, start: at });
        at += n.value.length;
      } else if (!n.children) {
        pieces.push({ node: n, stack, start: at });
        at += 1;
      } else {
        const start = at;
        walk(n.children, [...stack, n]);
        extent.set(n, [start, at]);
      }
    }
  };
  walk(list, []);
  return { pieces, extent };
}

// Splits the words that `at` falls inside, so that a range starts and ends between pieces.
function cut(pieces, at) {
  const i = pieces.findIndex((p) => p.text !== undefined && p.start < at && at < p.start + p.text.length);
  if (i < 0) return pieces;
  const p = pieces[i];
  const k = at - p.start;
  return [...pieces.slice(0, i), { ...p, text: p.text.slice(0, k) }, { ...p, text: p.text.slice(k), start: at }, ...pieces.slice(i + 1)];
}

const rangeOf = (list, start, end) => {
  const { pieces, extent } = piecesOf(list);
  return { pieces: cut(cut(pieces, start), end), extent };
};

// Inline nodes again: neighbouring pieces in the same node (the same object) go back into one.
function build(pieces, depth = 0) {
  const out = [];
  for (let i = 0; i < pieces.length;) {
    const p = pieces[i];
    const wrapper = p.stack[depth];
    if (!wrapper) {
      const prev = out.at(-1);
      if (p.text === undefined) out.push({ type: p.node.type, props: { ...p.node.props } });
      else if (prev?.type === 'text') prev.value += p.text;
      else out.push({ type: 'text', value: p.text });
      i++;
      continue;
    }
    let j = i + 1;
    while (j < pieces.length && pieces[j].stack[depth] === wrapper) j++;
    out.push({ type: wrapper.type, props: { ...wrapper.props }, children: build(pieces.slice(i, j), depth + 1) });
    i = j;
  }
  return out;
}

const sameProps = (a, b) => JSON.stringify(a.props) === JSON.stringify(b.props);

// Joins marks of `type` that end up side by side with the same props (a colour put next to the same
// colour), and the words that then meet.
function joinSame(nodes, type) {
  const out = [];
  for (const n of nodes) {
    const prev = out.at(-1);
    if (n.type === 'text' && prev?.type === 'text') prev.value += n.value;
    else if (n.type === type && prev?.type === type && sameProps(prev, n)) prev.children = [...prev.children, ...n.children];
    else out.push({ ...n });
  }
  return out.map((n) => (n.children ? { ...n, children: joinSame(n.children, type) } : n));
}

// `mark` ({ type, props }) on the words from `start` to `end`.
export function putMark(list, start, end, mark) {
  const { pieces, extent } = rangeOf(list, start, end);
  const added = { type: mark.type, props: { ...mark.props } };
  const reachesOut = (n) => extent.get(n)[0] < start || extent.get(n)[1] > end;
  const next = pieces.map((p) => {
    if (!within(p, start, end)) return p;
    const stack = p.stack.filter((n) => n.type !== mark.type);
    let depth = 0;
    while (depth < stack.length && reachesOut(stack[depth])) depth++;
    return { ...p, stack: [...stack.slice(0, depth), added, ...stack.slice(depth)] };
  });
  return joinSame(build(next), mark.type);
}

// The marks of `type` taken off the words from `start` to `end` (the rest of each mark stays).
export function takeMark(list, start, end, type) {
  const { pieces } = rangeOf(list, start, end);
  return build(pieces.map((p) => (within(p, start, end) ? { ...p, stack: p.stack.filter((n) => n.type !== type) } : p)));
}

const chosen = (list, start, end) => rangeOf(list, start, end).pieces.filter((p) => within(p, start, end));

// Whether every word from `start` to `end` is in a mark of `type` (there is at least one word).
export function markedThroughout(list, start, end, type) {
  const pieces = chosen(list, start, end);
  return pieces.length > 0 && pieces.every((p) => p.stack.some((n) => n.type === type));
}

// Whether any word from `start` to `end` is in a node of `type` (a Link, for the editor's words).
export function touches(list, start, end, type) {
  return chosen(list, start, end).some((p) => p.stack.some((n) => n.type === type));
}

// The colour every word from `start` to `end` has (a Color's name), or null.
export function colorOf(list, start, end) {
  const names = new Set(chosen(list, start, end).map((p) => p.stack.find((n) => n.type === 'Color')?.props.name ?? null));
  return names.size === 1 ? [...names][0] : null;
}
