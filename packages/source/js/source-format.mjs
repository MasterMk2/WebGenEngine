// Page source format: parser, serializers and edit operations.
// Spec: docs/design/source-format.md. Behaviour must match php/SourceFormat.php;
// both are checked against ../fixtures by their run-fixtures scripts.

import { listed, said, textOf } from './messages.mjs';

// `words` is why, as a key and what fills it (messages.mjs); the message is that said.
export class SourceError extends Error {
  constructor(code, line, column, words) {
    super(`${code} (${line}:${column}) ${textOf(words)}`);
    this.code = code;
    this.line = line;
    this.column = column;
    this.words = words;
  }
}

export class EditError extends Error {
  constructor(code, words) {
    super(`${code} ${textOf(words)}`);
    this.code = code;
    this.words = words;
  }
}

const BLOCK_KINDS = new Set(['container', 'text', 'void', 'raw']);
const INLINE_KINDS = new Set(['inline', 'inline-void']);
const NAME_START = /[A-Za-z]/;
const NAME_CHAR = /[A-Za-z0-9]/;
const ATTR_CHAR = /[A-Za-z0-9-]/;
const NAMED_ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'" };
const LONE_CR = /\r(?!\n)/;
// A name that goes into an address and an id (a form's, a field's; forms.md §2).
const IDENT = /^[a-z][a-z0-9]*(-[a-z0-9]+)*$/;
const MAX_IDENT = 32;

function isWs(ch) {
  return ch === ' ' || ch === '\t' || ch === '\n' || ch === '\r';
}

// Wide characters around which a line break disappears (spec §6).
function isWide(cp) {
  return (cp >= 0x1100 && cp <= 0x115f) || (cp >= 0x2e80 && cp <= 0xa4cf) ||
    (cp >= 0xac00 && cp <= 0xd7a3) || (cp >= 0xf900 && cp <= 0xfaff) ||
    (cp >= 0xfe30 && cp <= 0xfe4f) || (cp >= 0xff00 && cp <= 0xffef) ||
    (cp >= 0x20000 && cp <= 0x3fffd);
}

function normalizeWhitespace(raw) {
  return raw.replace(/[ \t\r\n]+/g, (run, offset) => {
    if (!run.includes('\n')) return ' ';
    const before = offset > 0 ? raw.codePointAt(offset - 1 - (isLowSurrogate(raw, offset - 1) ? 1 : 0)) : undefined;
    const after = raw.codePointAt(offset + run.length);
    return (before !== undefined && isWide(before)) || (after !== undefined && isWide(after)) ? '' : ' ';
  });
}

function isLowSurrogate(str, i) {
  const c = str.charCodeAt(i);
  return c >= 0xdc00 && c <= 0xdfff && i > 0;
}

function trimEdges(children) {
  const first = children[0];
  if (first && first.type === 'text') first.value = first.value.replace(/^ +/, '');
  const last = children[children.length - 1];
  if (last && last.type === 'text') last.value = last.value.replace(/ +$/, '');
  return children.filter((c) => c.type !== 'text' || c.value !== '');
}

function escapeText(s) {
  return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

function escapeAttr(s) {
  return escapeText(s).replace(/"/g, '&quot;');
}

// Where a source stops fitting in `max` bytes of UTF-8: the index of the first code point that
// does not fit whole, or -1 (spec §12). A lone surrogate counts as the 3 bytes of U+FFFD.
function overflowAt(src, max) {
  if (src.length * 3 <= max) return -1;
  let bytes = 0;
  for (let i = 0; i < src.length; i++) {
    const c = src.charCodeAt(i);
    const pair = c >= 0xd800 && c <= 0xdbff && i + 1 < src.length && (src.charCodeAt(i + 1) & 0xfc00) === 0xdc00;
    bytes += c < 0x80 ? 1 : c < 0x800 ? 2 : pair ? 4 : 3;
    if (bytes > max) return i;
    if (pair) i++;
  }
  return -1;
}

const thousands = (n) => String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ',');

// Elements and comments in a list of nodes and below them (text is not counted; spec §12).
function countNodes(list) {
  let n = 0;
  for (const c of list) {
    if (c.type === 'text') continue;
    n++;
    if (c.children) n += countNodes(c.children);
  }
  return n;
}

// How many levels of elements a node makes: 1 for an element without any below it, 0 for text and comments.
function heightOf(node) {
  if (node.type === 'text' || node.type === 'comment') return 0;
  let h = 0;
  for (const c of node.children ?? []) h = Math.max(h, heightOf(c));
  return h + 1;
}

export function createSourceFormat(schema) {
  const components = new Map(schema.components.map((c) => [c.name, c]));
  const spaceTokens = new Set(schema.tokens.space);
  const urlSchemes = new Set(schema.urlSchemes);
  const embedSources = schema.embedSources ?? [];
  // What one page may hold (spec §12): its bytes, its elements and comments, its levels of elements.
  const limits = schema.limits;
  if (!limits) throw new Error('schema.limits is missing');
  const TOO_LARGE = said('source-errors.too-large', { bytes: thousands(limits.bytes) });
  const TOO_MANY = said('source-errors.too-many', { nodes: thousands(limits.nodes) });
  const TOO_DEEP = said('source-errors.too-deep', { depth: limits.depth });

  // Where a block may stand (source-format.md §4.1): a container may list the children it takes
  // ("children"), and a component the parents it goes in ("parents"). The page is "document".
  function placementOk(parentType, comp) {
    const parent = components.get(parentType);
    if (parent?.children && !parent.children.includes(comp.name)) return false;
    return !comp.parents || comp.parents.includes(parentType);
  }

  // An Embed's address starts with one of the listed prefixes; "/" means a page of this site,
  // never "//" (another host). A backslash is refused before this: browsers read it as "/".
  // A prefix with a rule (embedRules) takes only the rest its pattern names, whole: a video's id
  // and its start, nothing else (rendering.md §7.17).
  const embedRests = new Map(Object.entries(schema.embedRules ?? {}).map(([s, rule]) => [s, new RegExp(`^(?:${rule.rest})$`)]));
  const embedAllowed = (value) => embedSources.some((s) => (s === '/' ? sitePageOk(value)
    : value.startsWith(s) && (!embedRests.has(s) || embedRests.get(s).test(value.slice(s.length)))));
  // A page of this site (rendering.md §7.2): its path, up to "?" or "#", has no "." or ".." segment,
  // written or escaped ("%2e"), which the browser would resolve to leave the site's folder (the site
  // makes the address relative to the page, site.md §3.1); nor does it start with a folder kept for
  // WebGenEngine (embedReserved, such as _wge), in any case of its ASCII letters.
  const embedReserved = schema.embedReserved ?? [];
  const asciiLower = (s) => s.replace(/[A-Z]/g, (c) => c.toLowerCase());
  function sitePageOk(value) {
    if (!value.startsWith('/') || value.startsWith('//')) return false;
    const segments = value.slice(1).split(/[?#]/, 1)[0].split('/');
    return !segments.some((s) => /^(?:\.|%2e){1,2}$/i.test(s)) && !embedReserved.includes(asciiLower(segments[0]));
  }
  const sitePageForm = (value) => embedSources.includes('/') && value.startsWith('/') && !value.startsWith('//');

  // Returns null when valid, otherwise [code, words].
  function checkValue(attr, value) {
    if (LONE_CR.test(value)) return ['E_LONE_CR', said('source-errors.value.line-break')];
    switch (attr.type) {
      case 'space':
        return spaceTokens.has(value) ? null : ['E_INVALID_VALUE', said('source-errors.value.choice', { name: attr.name, values: schema.tokens.space.join(' / ') })];
      case 'enum':
        return attr.values.includes(value) ? null : ['E_INVALID_VALUE', said('source-errors.value.choice', { name: attr.name, values: attr.values.join(' / ') })];
      case 'int': {
        const ok = /^(0|[1-9][0-9]*)$/.test(value) && Number(value) >= attr.min && Number(value) <= attr.max;
        return ok ? null : ['E_INVALID_VALUE', said('source-errors.value.int', { name: attr.name, min: attr.min, max: attr.max })];
      }
      case 'url': {
        if (value === '' || /[\x00-\x20\x7f]/.test(value)) return ['E_INVALID_VALUE', said('source-errors.value.url', { name: attr.name })];
        const m = /^([A-Za-z][A-Za-z0-9+.-]*):/.exec(value);
        if (m && !urlSchemes.has(m[1].toLowerCase())) return ['E_UNSAFE_URL', said('source-errors.value.scheme', { name: attr.name, scheme: m[1] })];
        return null;
      }
      case 'embed':
        if (value === '' || /[\x00-\x20\x7f\\]/.test(value)) return ['E_INVALID_VALUE', said('source-errors.value.embed', { name: attr.name })];
        if (embedAllowed(value)) return null;
        return ['E_UNSAFE_URL', sitePageForm(value) ? said('source-errors.value.embed-page', { name: attr.name, folders: listed(embedReserved) })
          : said('source-errors.value.embed-source', { name: attr.name })];
      // The length first, so the pattern never reads a long value.
      case 'ident':
        return value.length <= MAX_IDENT && IDENT.test(value) ? null : ['E_INVALID_VALUE', said('source-errors.value.ident', { name: attr.name, max: MAX_IDENT })];
      // Choices separated by "|" (a select field's): each one once, none empty, no space at either end.
      // Split into at most one more than allowed: a value of many "|" makes no long list.
      case 'choices': {
        const items = value.split('|', attr.max + 1);
        const ok = items.length <= attr.max && new Set(items).size === items.length
          && items.every((x) => x !== '' && !/^ | $/.test(x) && !/[\x00-\x1f\x7f]/.test(x) && [...x].length <= attr.maxLength);
        return ok ? null : ['E_INVALID_VALUE', said('source-errors.value.choices', { name: attr.name, max: attr.max, length: attr.maxLength })];
      }
      default:
        return null;
    }
  }

  function orderProps(comp, props) {
    const ordered = {};
    for (const attr of comp.attributes) {
      if (Object.prototype.hasOwnProperty.call(props, attr.name)) ordered[attr.name] = props[attr.name];
    }
    return ordered;
  }

  function hasChildren(kind) {
    return kind === 'container' || kind === 'text' || kind === 'inline';
  }

  // ---------------------------------------------------------------- parser

  function parse(src) {
    let pos = src.charCodeAt(0) === 0xfeff ? 1 : 0;
    const bom = pos;

    function lineCol(offset) {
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

    function fail(code, offset, words) {
      const [line, column] = lineCol(offset);
      throw new SourceError(code, line, column, words);
    }

    // The size before anything else, so nothing reads more than the limit (spec §12).
    const over = overflowAt(src, limits.bytes);
    if (over >= 0) fail('E_TOO_LARGE', over, TOO_LARGE);

    const lone = LONE_CR.exec(src);
    if (lone) fail('E_LONE_CR', lone.index, said('source-errors.line-break'));

    // Elements and comments read so far; checked at each "<" before anything else about it.
    let nodes = 0;
    const counted = (start) => {
      if (++nodes > limits.nodes) fail('E_TOO_MANY', start, TOO_MANY);
    };

    const nlMatch = /\r?\n/.exec(src);
    const doc = {
      type: 'document',
      children: [],
      newline: nlMatch ? nlMatch[0] : '\n',
      source: src,
    };

    const startsWith = (s) => src.startsWith(s, pos);

    function readName(re) {
      const start = pos;
      while (pos < src.length && re.test(src[pos])) pos++;
      return src.slice(start, pos);
    }

    function decodeEntity() {
      const start = pos;
      const m = /^&(?:([a-z]+)|#([0-9]{1,7})|#x([0-9a-fA-F]{1,6}));/.exec(src.slice(pos, pos + 12));
      if (!m) fail('E_BAD_ENTITY', start, said('source-errors.entity.ampersand'));
      let ch;
      if (m[1] !== undefined) {
        ch = NAMED_ENTITIES[m[1]];
        if (ch === undefined) fail('E_BAD_ENTITY', start, said('source-errors.entity.unknown', { name: m[1] }));
      } else {
        const cp = m[2] !== undefined ? parseInt(m[2], 10) : parseInt(m[3], 16);
        if (cp === 0 || cp > 0x10ffff || (cp >= 0xd800 && cp <= 0xdfff)) fail('E_BAD_ENTITY', start, said('source-errors.entity.number'));
        ch = String.fromCodePoint(cp);
      }
      pos += m[0].length;
      return ch;
    }

    function parseComment() {
      const start = pos;
      counted(start);
      const end = src.indexOf('-->', pos + 4);
      if (end < 0) fail('E_UNCLOSED_COMMENT', start, said('source-errors.comment.unclosed'));
      pos = end + 3;
      return { type: 'comment', value: src.slice(start + 4, end).replace(/\r\n/g, '\n'), span: [start, pos] };
    }

    function parseClose(name) {
      const start = pos;
      pos += 2;
      const closeName = readName(NAME_CHAR);
      while (pos < src.length && isWs(src[pos])) pos++;
      if (src[pos] !== '>') fail('E_UNEXPECTED_CHAR', pos, said('source-errors.closing.form'));
      if (closeName !== name) {
        fail(name === null ? 'E_UNEXPECTED_CLOSE' : 'E_MISMATCHED_CLOSE', start,
          name === null ? said('source-errors.closing.unexpected', { name: closeName }) : said('source-errors.closing.mismatched', { expected: name, found: closeName }));
      }
      pos++;
      return start;
    }

    // Parses block children into `parent` until `</closeName>` (or EOF for the document).
    // `depth` is the parent's level: 0 for the page, 1 for a part on it.
    function parseBlockChildren(parent, closeName, parentStart, depth) {
      let index = 0;
      for (;;) {
        const wsStart = pos;
        while (pos < src.length && isWs(src[pos])) pos++;
        const leading = src.slice(wsStart, pos);
        if (pos >= src.length) {
          if (closeName !== null) fail('E_UNCLOSED_TAG', parentStart, said('source-errors.tag.unclosed', { name: closeName }));
          parent.innerTrailing = leading;
          parent.origCount = index;
          return null;
        }
        if (startsWith('</')) {
          if (closeName === null) parseClose(null);
          parent.innerTrailing = leading;
          parent.origCount = index;
          return parseClose(closeName);
        }
        let node;
        if (startsWith('<!--')) node = parseComment();
        else if (src[pos] === '<') node = parseElement('block', new Set(), parent.type, depth + 1);
        else fail('E_TEXT_IN_BLOCK', pos, said('source-errors.place.text'));
        node.leading = leading;
        node.origIndex = index++;
        parent.children.push(node);
      }
    }

    // `depth` is the level of `el`, the part the words are in.
    function parseInline(el, closeName, excluded, depth) {
      const parts = [];
      for (;;) {
        if (pos >= src.length) fail('E_UNCLOSED_TAG', el.span[0], said('source-errors.tag.unclosed', { name: closeName }));
        if (startsWith('</')) {
          const closeStart = parseClose(closeName);
          return { parts, closeStart };
        }
        if (startsWith('<!--')) fail('E_COMMENT_IN_INLINE', pos, said('source-errors.comment.in-text'));
        if (src[pos] === '<') {
          parts.push(parseElement('inline', excluded, undefined, depth + 1));
          continue;
        }
        let value = '';
        while (pos < src.length && src[pos] !== '<') {
          if (src[pos] === '&') value += decodeEntity();
          else value += src[pos++];
        }
        parts.push({ type: 'text', value: normalizeWhitespace(value) });
      }
    }

    // `parentType` is the type of the block this one stands in (blocks only); `depth` is this one's
    // level. Both limits are checked at the "<", so the parser never goes deeper than the limit.
    function parseElement(context, excluded, parentType, depth) {
      const start = pos;
      counted(start);
      if (depth > limits.depth) fail('E_TOO_DEEP', start, TOO_DEEP);
      pos++;
      if (!NAME_START.test(src[pos] ?? '')) fail('E_UNEXPECTED_CHAR', pos, said('source-errors.tag.name'));
      const name = readName(NAME_CHAR);
      const comp = components.get(name);
      if (!comp) {
        // A small letter first: a tag of HTML, most often.
        fail('E_UNKNOWN_COMPONENT', start, /^[a-z]/.test(name) ? said('source-errors.tag.unknown-html', { name }) : said('source-errors.tag.unknown', { name }));
      }
      const allowed = context === 'block' ? BLOCK_KINDS : INLINE_KINDS;
      if (!allowed.has(comp.kind) || excluded.has(name)) fail('E_NOT_ALLOWED_HERE', start, said('source-errors.place.here', { name }));
      if (context === 'block' && !placementOk(parentType, comp)) {
        fail('E_NOT_ALLOWED_HERE', start, parentType === 'document' ? said('source-errors.place.page', { name }) : said('source-errors.place.parent', { name, parent: parentType }));
      }

      const attrs = new Map(comp.attributes.map((a) => [a.name, a]));
      const props = {};
      let selfClosing = false;
      for (;;) {
        const beforeWs = pos;
        while (pos < src.length && isWs(src[pos])) pos++;
        if (pos >= src.length) fail('E_EOF_IN_TAG', start, said('source-errors.tag.open', { name }));
        if (startsWith('/>')) {
          pos += 2;
          selfClosing = true;
          break;
        }
        if (src[pos] === '>') {
          pos++;
          break;
        }
        if (beforeWs === pos || !NAME_START.test(src[pos])) fail('E_UNEXPECTED_CHAR', pos, said('source-errors.tag.form'));
        const nameStart = pos;
        const attrName = readName(ATTR_CHAR);
        const attr = attrs.get(attrName);
        if (!attr) fail('E_UNKNOWN_ATTRIBUTE', nameStart, said('source-errors.attribute.unknown', { name, attribute: attrName }));
        if (Object.prototype.hasOwnProperty.call(props, attrName)) fail('E_DUPLICATE_ATTRIBUTE', nameStart, said('source-errors.attribute.twice', { attribute: attrName }));
        if (src[pos] !== '=') fail('E_UNQUOTED_ATTRIBUTE', pos, said('source-errors.attribute.form', { attribute: attrName }));
        pos++;
        if (src[pos] !== '"') fail('E_UNQUOTED_ATTRIBUTE', pos, said('source-errors.attribute.quotes'));
        const valueStart = pos;
        pos++;
        let value = '';
        for (;;) {
          if (pos >= src.length) fail('E_EOF_IN_TAG', start, said('source-errors.tag.open', { name }));
          if (src[pos] === '"') break;
          if (src[pos] === '&') value += decodeEntity();
          else value += src[pos++];
        }
        pos++;
        const problem = checkValue(attr, value);
        if (problem) fail(problem[0], valueStart, problem[1]);
        props[attrName] = value;
      }
      for (const attr of comp.attributes) {
        if (attr.required && !Object.prototype.hasOwnProperty.call(props, attr.name)) {
          fail('E_MISSING_ATTRIBUTE', start, said('source-errors.attribute.missing', { name, attribute: attr.name }));
        }
      }
      const kind = comp.kind;
      if ((kind === 'void' || kind === 'inline-void') && !selfClosing) fail('E_VOID_NOT_SELF_CLOSED', start, said('source-errors.tag.void', { name }));

      const el = { type: name, props: orderProps(comp, props), span: [start, 0], openEnd: pos, selfClosing };
      if (hasChildren(kind)) el.children = [];
      if (kind === 'raw') el.raw = '';

      if (!selfClosing) {
        if (kind === 'container') {
          el.closeStart = parseBlockChildren(el, name, start, depth);
        } else if (kind === 'raw') {
          const close = src.indexOf('</Html>', pos);
          if (close < 0) fail('E_UNCLOSED_RAW', start, said('source-errors.tag.raw'));
          el.raw = src.slice(pos, close).replace(/\r\n/g, '\n');
          el.closeStart = close;
          pos = close + '</Html>'.length;
        } else {
          const inner = new Set(excluded);
          for (const x of comp.excludes ?? []) inner.add(x);
          const { parts, closeStart } = parseInline(el, name, inner, depth);
          el.children = kind === 'text' ? trimEdges(parts) : parts.filter((p) => p.type !== 'text' || p.value !== '');
          el.closeStart = closeStart;
        }
      } else if (kind === 'container') {
        el.origCount = 0;
      }
      el.span[1] = pos;
      return el;
    }

    parseBlockChildren(doc, null, 0, 0);
    // Kept up to date by the edits, which hold the page to the same limit (spec §12).
    doc.nodeCount = nodes;
    return doc;
  }

  // ------------------------------------------------------------- serialize

  function openTag(node, selfClose) {
    let s = `<${node.type}`;
    for (const [k, v] of Object.entries(node.props)) s += ` ${k}="${escapeAttr(v)}"`;
    return s + (selfClose ? ' />' : '>');
  }

  function inlineContent(children) {
    return children.map((c) => (c.type === 'text' ? escapeText(c.value) : canonicalNode(c, '', '\n'))).join('');
  }

  // `step` is what each level adds to the indentation: two spaces in the canonical form (§7), the
  // file's own step for a new part in a file that was read (§8, stepOf).
  function canonicalNode(node, indent, nl, step = '  ') {
    if (node.type === 'comment') return `<!--${node.value.replace(/\n/g, nl)}-->`;
    const kind = components.get(node.type).kind;
    if (kind === 'void' || kind === 'inline-void') return openTag(node, true);
    if (kind === 'raw') return `${openTag(node, false)}${node.raw.replace(/\n/g, nl)}</Html>`;
    if (node.children.length === 0) return openTag(node, true);
    if (kind === 'container') {
      const inner = indent + step;
      return openTag(node, false) + node.children.map((c) => nl + inner + canonicalNode(c, inner, nl, step)).join('') + `${nl}${indent}</${node.type}>`;
    }
    return `${openTag(node, false)}${inlineContent(node.children)}</${node.type}>`;
  }

  function serializeCanonical(doc) {
    return doc.children.map((c) => canonicalNode(c, '', '\n') + '\n').join('');
  }

  const breaks = (c) => c !== undefined && typeof c.leading === 'string' && c.leading.includes('\n');

  // Leading whitespace for a child that has none of its own (inserted or moved): a neighbour's,
  // else the first sibling's that has a line break, else a line one `step` in from its parent (the
  // first part in an empty container). `firstBreak` finds that sibling once for all the children of
  // a parent, so a parent with many new children is written in linear time.
  function leadingFor(parent, i, parentIndent, nl, firstBreak, step) {
    const isDoc = parent.type === 'document';
    if (isDoc && i === 0) return '';
    const kids = parent.children;
    if (breaks(kids[i - 1])) return kids[i - 1].leading;
    if (breaks(kids[i + 1])) return kids[i + 1].leading;
    const first = firstBreak();
    if (first) return first.leading;
    return nl + (isDoc ? '' : parentIndent + step);
  }

  function indentOf(lead, fallback) {
    const i = lead.lastIndexOf('\n');
    return i < 0 ? fallback : lead.slice(i + 1);
  }

  /**
   * The step the file indents each level by (§8): what a container's children add to its own
   * indentation, in each pair of a container and a child the source has on a line of its own; the
   * step most pairs have, the one seen first in the file on a tie. The page is no container: how far
   * its top-level parts stand in is their own base, not a step. Two spaces where nothing nested tells
   * (§7). Only whitespace read from the source counts: a part added or moved has none of its own.
   */
  function stepOf(doc) {
    // Each step, in the order first seen, with how many pairs have it.
    const counts = new Map();
    // A part's own indentation: after the line break before it; a part first on the page's first
    // line, the whitespace before it; else (on its parent's line, or added) not known.
    const own = (c, top) => {
      if (typeof c.leading !== 'string') return null;
      const at = c.leading.lastIndexOf('\n');
      if (at >= 0) return c.leading.slice(at + 1);
      return top && c.origIndex === 0 ? c.leading : null;
    };
    const walk = (parent, indent, top) => {
      for (const c of parent.children) {
        if (c.type === 'text') continue;
        const at = own(c, top);
        if (!top && indent !== null && at !== null && at.length > indent.length && at.startsWith(indent)) {
          const step = at.slice(indent.length);
          counts.set(step, (counts.get(step) ?? 0) + 1);
        }
        if (c.type !== 'comment' && components.get(c.type)?.kind === 'container') walk(c, at, false);
      }
    };
    walk(doc, '', true);
    let best = '  ';
    let most = 0;
    for (const [step, n] of counts) {
      if (n > most) {
        most = n;
        best = step;
      }
    }
    return best;
  }

  function serialize(doc) {
    const src = doc.source;
    if (typeof src !== 'string') return serializeCanonical(doc);
    const nl = doc.newline;
    let step;
    // Read once, when a part needs it: a new part, or the first part put in an empty container.
    const stepNow = () => (step === undefined ? (step = stepOf(doc)) : step);

    function children(parent, indent) {
      const isDoc = parent.type === 'document';
      let first;
      const firstBreak = () => (first === undefined ? (first = parent.children.find(breaks) ?? null) : first);
      let out = '';
      parent.children.forEach((c, i) => {
        let lead = c.leading;
        if (isDoc && i === 0 && c.origIndex !== 0) {
          lead = '';
        } else if (typeof lead !== 'string' || (isDoc && i > 0 && lead === '' && c.origIndex === 0)) {
          lead = leadingFor(parent, i, indent, nl, firstBreak, isDoc ? '' : stepNow());
        }
        out += lead + node(c, indentOf(lead, null) ?? (isDoc ? '' : indent + stepNow()));
      });
      return out;
    }

    function trailing(parent, indent) {
      if (parent.children.length > 0 && (parent.origCount === 0 || typeof parent.innerTrailing !== 'string')) return nl + indent;
      return parent.innerTrailing ?? '';
    }

    function node(n, indent) {
      if (!n.span) return canonicalNode(n, indent, nl, stepNow());
      if (!n.dirty && !n.childrenDirty && !n.contentDirty) return src.slice(n.span[0], n.span[1]);
      const kind = components.get(n.type).kind;
      if (kind === 'void' || kind === 'inline-void') return openTag(n, true);
      const empty = kind === 'raw' ? false : n.children.length === 0;
      if (n.selfClosing && empty) return openTag(n, true);
      const open = n.dirty || n.selfClosing ? openTag(n, false) : src.slice(n.span[0], n.openEnd);
      const close = n.selfClosing ? `</${n.type}>` : src.slice(n.closeStart, n.span[1]);
      let inner;
      if (kind === 'container') {
        inner = empty ? '' : children(n, indent) + trailing(n, indent);
      } else if (kind === 'raw') {
        inner = n.contentDirty ? n.raw.replace(/\n/g, nl) : src.slice(n.openEnd, n.closeStart);
      } else {
        // childrenDirty: an inline descendant (Link, Strong…) was edited.
        inner = n.contentDirty || n.childrenDirty || n.selfClosing ? inlineContent(n.children) : src.slice(n.openEnd, n.closeStart);
      }
      return open + inner + close;
    }

    if (!doc.childrenDirty) return src;
    const body = children(doc, '');
    if (doc.children.length > 0 && doc.origCount === 0) return body + nl;
    return body + (doc.innerTrailing ?? '');
  }

  // ------------------------------------------------------------- JSON tree

  function toJSON(n) {
    if (n.type === 'document') return { type: 'document', children: n.children.map(toJSON) };
    if (n.type === 'text' || n.type === 'comment') return { type: n.type, value: n.value };
    const out = { type: n.type, props: { ...n.props } };
    if (n.children) out.children = n.children.map(toJSON);
    if (n.raw !== undefined) out.raw = n.raw;
    return out;
  }

  // The elements and comments a page holds, counted once for a page the parser did not make.
  function total(doc) {
    if (typeof doc.nodeCount !== 'number') doc.nodeCount = countNodes(doc.children);
    return doc.nodeCount;
  }

  // Takes one element or comment from what an edit may still add (`budget.left`).
  function spend(budget) {
    if (--budget.left < 0) throw new EditError('E_TOO_MANY', TOO_MANY);
  }

  // `parentType` is the type of the block a new block goes in (blocks only). `depth` is the level
  // the new node stands at; `budget` holds how many elements and comments may still be made. Both
  // are checked before going down into the children, so a deep or long node is refused early.
  function fromJSON(json, context, excluded, parentType, depth, budget) {
    if (json === null || typeof json !== 'object') throw new EditError('E_INVALID_NODE', said('source-errors.edit.node'));
    if (json.type === 'comment') {
      if (context !== 'block') throw new EditError('E_COMMENT_IN_INLINE', said('source-errors.edit.comment-in-text'));
      // A trailing "-" would read back as part of the closing "-->".
      if (typeof json.value !== 'string' || json.value.includes('-->') || json.value.endsWith('-')) {
        throw new EditError('E_INVALID_VALUE', said('source-errors.edit.comment'));
      }
      if (LONE_CR.test(json.value)) throw new EditError('E_LONE_CR', said('source-errors.value.line-break'));
      spend(budget);
      return { type: 'comment', value: json.value.replace(/\r\n/g, '\n') };
    }
    if (json.type === 'text') {
      if (context !== 'inline') throw new EditError('E_TEXT_IN_BLOCK', said('source-errors.edit.text'));
      if (typeof json.value !== 'string') throw new EditError('E_INVALID_VALUE', said('source-errors.edit.string', { name: 'value' }));
      return { type: 'text', value: normalizeWhitespace(json.value) };
    }
    const comp = components.get(json.type);
    if (!comp) throw new EditError('E_UNKNOWN_COMPONENT', said('source-errors.edit.unknown', { name: String(json.type) }));
    const allowed = context === 'block' ? BLOCK_KINDS : INLINE_KINDS;
    if (!allowed.has(comp.kind) || excluded.has(comp.name)) throw new EditError('E_NOT_ALLOWED_HERE', said('source-errors.edit.here', { name: comp.name }));
    if (context === 'block' && !placementOk(parentType, comp)) throw new EditError('E_NOT_ALLOWED_HERE', said('source-errors.edit.parent', { name: comp.name, parent: parentType }));
    const props = json.props ?? {};
    for (const [k, v] of Object.entries(props)) {
      const attr = comp.attributes.find((a) => a.name === k);
      if (!attr) throw new EditError('E_UNKNOWN_ATTRIBUTE', said('source-errors.edit.unknown-attribute', { name: comp.name, attribute: k }));
      if (typeof v !== 'string') throw new EditError('E_INVALID_VALUE', said('source-errors.edit.string', { name: k }));
      const problem = checkValue(attr, v);
      if (problem) throw new EditError(problem[0], problem[1]);
    }
    for (const attr of comp.attributes) {
      if (attr.required && !Object.prototype.hasOwnProperty.call(props, attr.name)) throw new EditError('E_MISSING_ATTRIBUTE', said('source-errors.edit.missing-attribute', { name: comp.name, attribute: attr.name }));
    }
    spend(budget);
    if (depth > limits.depth) throw new EditError('E_TOO_DEEP', TOO_DEEP);
    const node = { type: comp.name, props: orderProps(comp, props) };
    if (comp.kind === 'raw') node.raw = checkRaw(json.raw ?? '');
    if (comp.kind === 'container') node.children = (json.children ?? []).map((c) => fromJSON(c, 'block', new Set(), comp.name, depth + 1, budget));
    if (comp.kind === 'text' || comp.kind === 'inline') node.children = inlineFromJSON(comp, json.children ?? [], excluded, depth + 1, budget);
    return node;
  }

  // `depth` is the level the words' parts stand at (one below `comp`).
  function inlineFromJSON(comp, list, excluded, depth, budget) {
    if (!Array.isArray(list)) throw new EditError('E_INVALID_NODE', said('source-errors.edit.children'));
    const inner = new Set(excluded);
    for (const x of comp.excludes ?? []) inner.add(x);
    // Adjacent text would merge on reparse, so merge it here to keep the tree stable.
    const kids = [];
    for (const c of list.map((x) => fromJSON(x, 'inline', inner, undefined, depth, budget))) {
      const prev = kids[kids.length - 1];
      if (c.type === 'text' && prev && prev.type === 'text') prev.value = normalizeWhitespace(prev.value + c.value);
      else kids.push(c);
    }
    const nonEmpty = kids.filter((c) => c.type !== 'text' || c.value !== '');
    return comp.kind === 'text' ? trimEdges(nonEmpty) : nonEmpty;
  }

  function checkRaw(raw) {
    if (typeof raw !== 'string' || raw.includes('</Html>')) throw new EditError('E_INVALID_VALUE', said('source-errors.edit.raw'));
    if (LONE_CR.test(raw)) throw new EditError('E_LONE_CR', said('source-errors.value.line-break'));
    return raw.replace(/\r\n/g, '\n');
  }

  // ----------------------------------------------------------------- edits

  function walk(doc, path) {
    const chain = [doc];
    let n = doc;
    for (const i of path) {
      if (!n.children || !Number.isInteger(i) || i < 0 || i >= n.children.length) throw new EditError('E_BAD_PATH', said('source-errors.edit.no-part', { path: JSON.stringify(path) }));
      n = n.children[i];
      chain.push(n);
    }
    return chain;
  }

  function markAncestors(chain) {
    for (const n of chain) n.childrenDirty = true;
  }

  function blockParent(doc, path) {
    const chain = walk(doc, path);
    const parent = chain[chain.length - 1];
    if (parent.type !== 'document' && components.get(parent.type)?.kind !== 'container') {
      throw new EditError('E_NOT_ALLOWED_HERE', said('source-errors.edit.no-children', { name: parent.type }));
    }
    return chain;
  }

  function elementAt(doc, path) {
    const chain = walk(doc, path);
    const n = chain[chain.length - 1];
    const comp = components.get(n.type);
    if (!comp) throw new EditError('E_BAD_PATH', said('source-errors.edit.not-part', { path: JSON.stringify(path) }));
    return { chain, n, comp };
  }

  // Excludes inherited from inline ancestors, so setInline cannot nest Link in Link.
  function inheritedExcludes(chain) {
    const set = new Set();
    for (const n of chain) {
      for (const x of components.get(n.type)?.excludes ?? []) set.add(x);
    }
    return set;
  }

  const edit = {
    setProp(doc, path, name, value) {
      const { chain, n, comp } = elementAt(doc, path);
      const attr = comp.attributes.find((a) => a.name === name);
      if (!attr) throw new EditError('E_UNKNOWN_ATTRIBUTE', said('source-errors.edit.unknown-attribute', { name: comp.name, attribute: name }));
      if (value === null) {
        if (attr.required) throw new EditError('E_MISSING_ATTRIBUTE', said('source-errors.edit.keep-attribute', { name }));
        delete n.props[name];
      } else {
        if (typeof value !== 'string') throw new EditError('E_INVALID_VALUE', said('source-errors.edit.string', { name }));
        const problem = checkValue(attr, value);
        if (problem) throw new EditError(problem[0], problem[1]);
        n.props = orderProps(comp, { ...n.props, [name]: value });
      }
      n.dirty = true;
      markAncestors(chain.slice(0, -1));
    },
    insert(doc, parentPath, index, json) {
      const chain = blockParent(doc, parentPath);
      const parent = chain[chain.length - 1];
      if (!Number.isInteger(index) || index < 0 || index > parent.children.length) throw new EditError('E_BAD_PATH', said('source-errors.edit.index', { index: String(index) }));
      const budget = { left: limits.nodes - total(doc) };
      const node = fromJSON(json, 'block', new Set(), parent.type, chain.length, budget);
      // At the end, a push: many inserts one after another take linear time.
      if (index === parent.children.length) parent.children.push(node);
      else parent.children.splice(index, 0, node);
      doc.nodeCount = limits.nodes - budget.left;
      markAncestors(chain);
    },
    remove(doc, path) {
      if (path.length === 0) throw new EditError('E_BAD_PATH', said('source-errors.edit.remove-page'));
      const chain = blockParent(doc, path.slice(0, -1));
      const gone = walk(doc, path)[path.length];
      const count = total(doc);
      chain[chain.length - 1].children.splice(path[path.length - 1], 1);
      doc.nodeCount = count - countNodes([gone]);
      markAncestors(chain);
    },
    move(doc, fromPath, parentPath, index) {
      if (fromPath.length === 0) throw new EditError('E_BAD_PATH', said('source-errors.edit.move-page'));
      const fromChain = blockParent(doc, fromPath.slice(0, -1));
      const moving = walk(doc, fromPath)[fromPath.length];
      const fromParent = fromChain[fromChain.length - 1];
      fromParent.children.splice(fromPath[fromPath.length - 1], 1);
      let toChain;
      try {
        toChain = blockParent(doc, parentPath);
        if (toChain.includes(moving)) throw new EditError('E_BAD_PATH', said('source-errors.edit.move-inside'));
        const to = toChain[toChain.length - 1];
        if (!Number.isInteger(index) || index < 0 || index > to.children.length) throw new EditError('E_BAD_PATH', said('source-errors.edit.index', { index: String(index) }));
        const movingComp = components.get(moving.type);
        if (movingComp && !placementOk(to.type, movingComp)) throw new EditError('E_NOT_ALLOWED_HERE', said('source-errors.edit.parent', { name: moving.type, parent: to.type }));
        // `to` stands at level toChain.length - 1; the moved part's deepest one goes that far below it.
        if (toChain.length - 1 + heightOf(moving) > limits.depth) throw new EditError('E_TOO_DEEP', TOO_DEEP);
        delete moving.leading;
        to.children.splice(index, 0, moving);
      } catch (e) {
        fromParent.children.splice(fromPath[fromPath.length - 1], 0, moving);
        throw e;
      }
      markAncestors(fromChain);
      markAncestors(toChain);
    },
    setInline(doc, path, list) {
      const { chain, n, comp } = elementAt(doc, path);
      if (comp.kind !== 'text' && comp.kind !== 'inline') throw new EditError('E_NOT_ALLOWED_HERE', said('source-errors.edit.no-text', { name: comp.name }));
      // The words replaced give back what their parts took.
      const budget = { left: limits.nodes - (total(doc) - countNodes(n.children)) };
      n.children = inlineFromJSON(comp, list, inheritedExcludes(chain.slice(0, -1)), chain.length, budget);
      doc.nodeCount = limits.nodes - budget.left;
      n.contentDirty = true;
      markAncestors(chain.slice(0, -1));
    },
    setRaw(doc, path, raw) {
      const { chain, n, comp } = elementAt(doc, path);
      if (comp.kind !== 'raw') throw new EditError('E_NOT_ALLOWED_HERE', said('source-errors.edit.not-html', { name: comp.name }));
      n.raw = checkRaw(raw);
      n.contentDirty = true;
      markAncestors(chain.slice(0, -1));
    },
  };

  return { parse, serialize, serializeCanonical, toJSON, edit };
}
