// Parts (共通パーツ in the screens): a page refers to a part by <Part name="…"> and gives what it
// changes in the part's slots by <Fill slot="…">; a part's definition marks its slots with slot="…".
// Expanding puts a copy of the definition in place of each Part, applies the Fills with the edit
// operations, and takes the slot attributes off (source-format.md §13, nocode-plugins.md §2.3–§2.5).
// Behaviour must match php/Parts.php; both are checked against ../fixtures/parts.json.

import { createSourceFormat, EditError } from './source-format.mjs';
import { said, textOf, told } from './messages.mjs';

// `words` is why, as a key and what fills it (messages.mjs); the message is that said.
export class PartError extends Error {
  constructor(code, part, slot, line, column, words) {
    super(`${code}${line === null ? '' : ` (${line}:${column})`} ${textOf(words)}`);
    this.code = code;
    this.part = part;
    this.slot = slot;
    this.line = line;
    this.column = column;
    this.words = words;
  }
}

const PART = 'Part';
const FILL = 'Fill';
const SLOT = 'slot';
// A definition holds no form (its address and ids are a page's own; nocode-plugins.md §2.4).
const FORM_PARTS = new Set(['Form', 'Field', 'Submit']);
const hasOwn = (o, k) => Object.prototype.hasOwnProperty.call(o, k);
const thousands = (n) => String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ',');

// UTF-8 bytes of a string; a lone surrogate counts as the 3 bytes of U+FFFD (as the parser's size).
function utf8Length(s) {
  let n = 0;
  for (let i = 0; i < s.length; i++) {
    const c = s.charCodeAt(i);
    if (c < 0x80) n += 1;
    else if (c < 0x800) n += 2;
    else if (c >= 0xd800 && c <= 0xdbff && i + 1 < s.length && (s.charCodeAt(i + 1) & 0xfc00) === 0xdc00) {
      n += 4;
      i++;
    } else n += 3;
  }
  return n;
}

// Where a node starts in the source its document was read from, counted as the parser counts
// (source-format.md §2, §11): [line, column], or [null, null] for a document that was edited since,
// or not read from a source, and for a node that was not read.
function placeOf(doc, node) {
  if (typeof doc.source !== 'string' || doc.childrenDirty || !node?.span) return [null, null];
  const src = doc.source;
  const offset = node.span[0];
  const bom = src.charCodeAt(0) === 0xfeff ? 1 : 0;
  let line = 1;
  let lineStart = bom;
  for (let i = bom; i < offset; i++) {
    if (src.charCodeAt(i) === 10) {
      line++;
      lineStart = i + 1;
    }
  }
  let column = 1;
  for (let i = lineStart; i < offset; i++) {
    const c = src.charCodeAt(i);
    if (c < 0xdc00 || c > 0xdfff) column++;
  }
  return [line, column];
}

// A copy of a node and what is below it: its type, attributes, words and Html, nothing of where it was read.
function copyOf(node) {
  if (node.type === 'text' || node.type === 'comment') return { type: node.type, value: node.value };
  const out = { type: node.type, props: { ...node.props } };
  if (node.children) out.children = node.children.map(copyOf);
  if (node.raw !== undefined) out.raw = node.raw;
  return out;
}

// What a node and those below it weigh against the page's limits (source-format.md §12): elements and
// comments, the bytes of their words, attribute values, Html and comments, and the levels it makes.
function measure(node) {
  if (node.type === 'text') return { nodes: 0, bytes: utf8Length(node.value), height: 0 };
  if (node.type === 'comment') return { nodes: 1, bytes: utf8Length(node.value), height: 0 };
  let nodes = 1;
  let bytes = node.raw === undefined ? 0 : utf8Length(node.raw);
  let height = 0;
  for (const v of Object.values(node.props)) bytes += utf8Length(v);
  for (const c of node.children ?? []) {
    const m = measure(c);
    nodes += m.nodes;
    bytes += m.bytes;
    height = Math.max(height, m.height);
  }
  return { nodes, bytes, height: height + 1 };
}

function hasPart(list) {
  return list.some((c) => c.type === PART || (c.children !== undefined && c.type !== 'text' && hasPart(c.children)));
}

export function createParts(schema) {
  const fmt = createSourceFormat(schema);
  const limits = schema.limits;
  // The attributes a Fill puts on its slot, in the schema's order (src, alt, href).
  const fillAttrs = schema.components.find((c) => c.name === FILL).attributes.map((a) => a.name).filter((n) => n !== SLOT);
  const tooMany = (name) => said('source-errors.part.too-many', { part: name, nodes: thousands(limits.nodes) });
  const tooDeep = (name) => said('source-errors.part.too-deep', { part: name, depth: limits.depth });
  const tooLarge = (name) => said('source-errors.part.too-large', { part: name, bytes: thousands(limits.bytes) });
  // Why a Fill does not fit, in words rather than the edit's code.
  const misfit = (name, slot, code) => (code === 'E_UNKNOWN_ATTRIBUTE'
    ? said('source-errors.part.fill-attribute', { part: name, slot })
    : said('source-errors.part.fill-content', { part: name, slot }));

  function problem(doc, node, code, words) {
    const [line, column] = node === null ? (typeof doc.source === 'string' && !doc.childrenDirty ? [1, 1] : [null, null]) : placeOf(doc, node);
    return { code, line, column, words };
  }

  // The rules of a part's definition (nocode-plugins.md §2.4): the first problem in the order of the
  // source, or null. The server checks them when a part is saved; expanding checks them again.
  const definitionProblem = (def) => told(definitionFault(def));

  function definitionFault(def) {
    if (!def.children.some((c) => c.type !== 'comment')) return problem(def, null, 'part-empty', said('source-errors.part.empty'));
    const seen = new Set();
    let found = null;
    const walk = (list) => {
      for (const n of list) {
        if (found !== null) return;
        if (n.type === 'text' || n.type === 'comment') continue;
        if (n.type === PART) found = problem(def, n, 'part-nested', said('source-errors.part.nested'));
        else if (FORM_PARTS.has(n.type)) found = problem(def, n, 'part-form', said('source-errors.part.form'));
        else if (n.type === 'Heading' && n.props.level === '1') found = problem(def, n, 'part-heading1', said('source-errors.part.heading1'));
        else if (hasOwn(n.props, SLOT)) {
          if (seen.has(n.props[SLOT])) found = problem(def, n, 'part-slot-twice', said('source-errors.part.slot-twice', { slot: n.props[SLOT] }));
          seen.add(n.props[SLOT]);
        }
        if (found === null && n.children) walk(n.children);
      }
    };
    walk(def.children);
    return found;
  }

  // A page (or a post, a header, a footer) whose source marks a slot (slot="…" on a heading, a
  // paragraph, a button or a picture; a Fill's own slot names the one it fills): the first such part,
  // or null. A slot is a definition's; the server refuses it on a page when saving (nocode-plugins.md §2.4).
  function pageProblem(doc) {
    let found = null;
    const walk = (list) => {
      for (const n of list) {
        if (found !== null) return;
        if (n.type === 'text' || n.type === 'comment' || n.type === FILL) continue;
        if (hasOwn(n.props, SLOT)) found = problem(doc, n, 'part-slot', said('source-errors.part.slot'));
        else if (n.children) walk(n.children);
      }
    };
    walk(doc.children);
    return told(found);
  }

  // The names of the parts a page uses, each once, in the order of the source.
  function partNames(doc) {
    const names = [];
    const walk = (list) => {
      for (const n of list) {
        if (n.type === PART && !names.includes(n.props.name)) names.push(n.props.name);
        else if (n.type !== 'text' && n.type !== 'comment' && n.children && n.type !== PART) walk(n.children);
      }
    };
    walk(doc.children);
    return names;
  }

  // The page with each Part expanded, and the Html blocks that came from parts (the renderer writes
  // them sanitized whoever wrote the page). `parts` names each part's definition (a document as read),
  // in an object or a Map. `lenient` (a page written again after its part changed) keeps a slot's own
  // content where a Fill does not fit it instead of refusing; `notices`, an array, receives the Fills
  // not used and, when lenient, those that did not fit. A page without a Part is given back as it is.
  function expand(doc, parts, { lenient = false, notices = null } = {}) {
    if (!hasPart(doc.children)) return { doc, raws: new Set() };
    if (parts === null || typeof parts !== 'object') throw new TypeError('parts: an object or a Map of documents');
    const lookup = (name) => (parts instanceof Map ? parts.get(name) : hasOwn(parts, name) ? parts[name] : undefined);
    const note = (code, part, slot, node, words) => {
      if (!Array.isArray(notices)) return;
      const [line, column] = placeOf(doc, node);
      notices.push(told({ code, part, slot, line, column, words }));
    };
    const fail = (code, part, slot, node, words) => {
      const [line, column] = placeOf(doc, node);
      throw new PartError(code, part, slot, line, column, words);
    };

    // The page's own elements, comments and bytes, without its Parts: each Part adds its expansion.
    const total = { nodes: 0, bytes: 0 };
    const own = (list) => {
      for (const n of list) {
        if (n.type === PART) continue;
        if (n.type === 'text' || n.type === 'comment' || !n.children) {
          const m = measure(n);
          total.nodes += m.nodes;
          total.bytes += m.bytes;
          continue;
        }
        total.nodes += 1;
        for (const v of Object.values(n.props)) total.bytes += utf8Length(v);
        own(n.children);
      }
    };
    own(doc.children);

    const checked = new Map();
    const raws = new Set();

    function expandOne(part, level) {
      const name = part.props.name;
      const def = lookup(name);
      if (def === undefined) fail('part-missing', name, null, part, said('source-errors.part.missing', { part: name }));
      if (def === null || typeof def !== 'object' || def.type !== 'document') throw new TypeError(`parts.${name}: a document`);
      if (!checked.has(name)) checked.set(name, definitionFault(def));
      const bad = checked.get(name);
      if (bad !== null) fail(bad.code, name, null, part, said('source-errors.part.refused', { part: name, why: bad.words }));

      // A copy of the definition, in a document of its own, where the edit operations apply the Fills:
      // what may stand where, the excludes and the attributes' types are checked as for an edit.
      const scratch = { type: 'document', children: def.children.map(copyOf) };
      const slots = new Map();
      const findSlots = (list, path) => list.forEach((n, i) => {
        if (n.type === 'text' || n.type === 'comment') return;
        if (hasOwn(n.props, SLOT) && !slots.has(n.props[SLOT])) slots.set(n.props[SLOT], [...path, i]);
        if (n.children) findSlots(n.children, [...path, i]);
      });
      findSlots(scratch.children, []);
      for (const fill of part.children) {
        if (fill.type !== FILL) continue;
        const slot = fill.props[SLOT];
        const path = slots.get(slot);
        if (path === undefined) {
          note('part-unused', name, slot, fill, said('source-errors.part.unused', { part: name, slot }));
          continue;
        }
        let target = scratch;
        for (const i of path) target = target.children[i];
        const before = { props: target.props, children: target.children };
        try {
          for (const a of fillAttrs) if (hasOwn(fill.props, a)) fmt.edit.setProp(scratch, path, a, fill.props[a]);
          if (fill.children.length > 0) fmt.edit.setInline(scratch, path, fill.children.map(fmt.toJSON));
        } catch (e) {
          if (!(e instanceof EditError)) throw e;
          if (e.code === 'E_TOO_MANY' || e.code === 'E_TOO_DEEP') fail('part-too-large', name, slot, part, e.code === 'E_TOO_MANY' ? tooMany(name) : tooDeep(name));
          const words = misfit(name, slot, e.code);
          if (!lenient) fail('part-fill', name, slot, fill, words);
          target.props = before.props;
          if (before.children !== undefined) target.children = before.children;
          delete scratch.nodeCount;
          note('part-fill', name, slot, fill, words);
        }
      }

      // The slots are the definition's: none goes on the page.
      let nodes = 0;
      let bytes = 0;
      let height = 0;
      const strip = (n) => {
        if (n.type === 'text' || n.type === 'comment') return;
        if (hasOwn(n.props, SLOT)) delete n.props[SLOT];
        if (n.raw !== undefined) raws.add(n);
        for (const c of n.children ?? []) strip(c);
      };
      for (const n of scratch.children) {
        strip(n);
        const m = measure(n);
        nodes += m.nodes;
        bytes += m.bytes;
        height = Math.max(height, m.height);
      }
      // The expansion stands where the Part stood, at its level (source-format.md §13.4).
      total.nodes += nodes;
      total.bytes += bytes;
      if (total.nodes > limits.nodes) fail('part-too-large', name, null, part, tooMany(name));
      if (level - 1 + height > limits.depth) fail('part-too-large', name, null, part, tooDeep(name));
      if (total.bytes > limits.bytes) fail('part-too-large', name, null, part, tooLarge(name));
      return scratch.children;
    }

    function build(list, level) {
      const out = [];
      for (const n of list) {
        if (n.type === PART) out.push(...expandOne(n, level));
        else if (n.type === 'text' || n.type === 'comment' || !n.children) out.push(copyOf(n));
        else out.push({ type: n.type, props: { ...n.props }, children: build(n.children, level + 1) });
      }
      return out;
    }

    const children = build(doc.children, 1);
    return { doc: { type: 'document', children, newline: doc.newline ?? '\n', nodeCount: total.nodes }, raws };
  }

  // The page with each Part expanded (expand without the Html it came with).
  function expandParts(doc, parts, options = {}) {
    return expand(doc, parts, options).doc;
  }

  return { expandParts, expand, partNames, definitionProblem, pageProblem };
}
