// Display templates (表示の形 in the screens; docs/design/display-templates.md): how a plugin writes each
// thing of a data type in a list. A display's definition is source like a part's (nocode-plugins.md
// §2.4), whose slots a thing's fields fill: a heading or a paragraph takes a field's words, a picture an
// image, a button an address. Filling copies the definition, puts each field in its slot with the edit
// operations (so what may stand where and the attributes' types are checked as for an edit), takes out
// the slots whose field is empty, moves the headings to the list's level and takes the slot attributes
// off; the renderer then writes it as any source (its escaping and its check of addresses).
// Behaviour must match php/Displays.php; both are checked against ../fixtures/displays.json.

import { createSourceFormat, EditError } from './source-format.mjs';
import { said, textOf, told } from './messages.mjs';

// `words` is why, as a key and what fills it (messages.mjs); the message is that said.
export class DisplayError extends Error {
  constructor(code, line, column, words) {
    super(`${code}${line === null ? '' : ` (${line}:${column})`} ${textOf(words)}`);
    this.code = code;
    this.line = line;
    this.column = column;
    this.words = words;
  }
}

const SLOT = 'slot';
// The parts a display may hold (display-templates.md §6.1), named one by one: a part the schema gains
// later may not stand in one until it is named here.
export const DISPLAY_ALLOWED = ['Stack', 'Grid', 'Heading', 'Text', 'Button', 'Image', 'Divider', 'Quote', 'List', 'ListItem', 'Link', 'Strong', 'Em', 'Small', 'Color', 'Mark', 'Underline', 'Br'];
const ALLOWED = new Set(DISPLAY_ALLOWED);
// The frames a slot taken out may leave empty: taken out too (an empty card is no card).
const FRAMES = new Set(['Stack', 'Grid', 'Quote', 'List']);
// The fields each kind of slot takes (§2.2).
const TAKES = {
  Heading: ['text', 'choice', 'int', 'longtext'],
  Text: ['text', 'choice', 'int', 'longtext'],
  Image: ['image'],
  Button: ['url'],
};
// At most this many parts in a definition: it is written once for each thing (§6.4).
export const DISPLAY_PARTS = 50;
// A picture the editor sent, as a page one folder down names it (data.md §2): a plugin's own and a thing's.
const MEDIA = /^\.\.\/media\/[0-9a-f]{16}\.(?:jpg|png|gif|webp)$/;
// A stand-in picture (patterns.md §4), only where a thing's picture replaces it.
const SAMPLE = /^sample\/[A-Za-z0-9_-][A-Za-z0-9._-]*(?:\/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$/;
// An address a thing's url field may give a button, as the data takes one (server/Data.php validValue):
// http(s), or a path of the site from its root (made relative to the page after filling, as a card's),
// with no ASCII space, control character, quote, angle bracket nor backslash (named byte by byte, so
// that JS and PHP read it alike: \s is not the same in both).
// eslint-disable-next-line no-control-regex
const ADDRESS = /^(?:https?:\/\/[^\x00-\x20\x7f"<>\\]+|\/(?!\/)[^\x00-\x20\x7f"<>\\]*)$/;
// The longest value the data keeps of each kind, in characters (data.md; server/Data.php): a longer one
// is as empty. So a thing's words never make the page larger than the format allows: at most 50 slots
// of 5,000 characters, each at most 5 bytes written (&amp;), is well under its 2,000,000 bytes.
const LONGEST = { text: 500, choice: 500, longtext: 5000, url: 2000 };
const LONGEST_TITLE = 500;
// The lines a slot shows at most (inlineOf).
export const MAX_LINES = 200;
// What a thing's words may not keep: the control characters but tab, line feed and carriage return.
// eslint-disable-next-line no-control-regex
const CONTROLS = /[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/g;
// A lone surrogate: words that are not text (PHP cannot have them; it gives no words for bytes not UTF-8).
const LONE = /[\ud800-\udbff](?![\udc00-\udfff])|(?<![\ud800-\udbff])[\udc00-\udfff]/;
const hasOwn = (o, k) => Object.prototype.hasOwnProperty.call(o, k);
// The parts refused, by the names the editor gives them (editor.mjs NAMES; wording.md).
const PART_NAMES = {
  Section: 'source-errors.part-name.section', Embed: 'source-errors.part-name.embed', Html: 'source-errors.part-name.raw-html', Collection: 'source-errors.part-name.collection',
  Part: 'source-errors.part-name.part', Fill: 'source-errors.part-name.fill', Form: 'source-errors.part-name.form', Field: 'source-errors.part-name.field', Submit: 'source-errors.part-name.submit',
  Details: 'source-errors.part-name.details', Table: 'source-errors.part-name.table', Row: 'source-errors.part-name.row', HeaderCell: 'source-errors.part-name.header-cell', Cell: 'source-errors.part-name.cell',
  Nav: 'source-errors.part-name.nav', NavLink: 'source-errors.part-name.nav-link', LangSwitch: 'source-errors.part-name.lang-switch', BlogLink: 'source-errors.part-name.blog-link',
  SkipLink: 'source-errors.part-name.skip-link', Aside: 'source-errors.part-name.aside', RecentPosts: 'source-errors.part-name.recent-posts', TermList: 'source-errors.part-name.term-list',
  Content: 'source-errors.part-name.content', PostTitle: 'source-errors.part-name.post-title', PostDate: 'source-errors.part-name.post-date', PostTerms: 'source-errors.part-name.post-terms',
  PostPager: 'source-errors.part-name.post-pager', ListTitle: 'source-errors.part-name.list-title', PostList: 'source-errors.part-name.post-list',
};

// Where a node starts in the source its document was read from, counted as the parser counts
// (source-format.md §2, §11): [line, column], or [null, null] for a document edited since or not read.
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

function copyOf(node) {
  if (node.type === 'text' || node.type === 'comment') return { type: node.type, value: node.value };
  const out = { type: node.type, props: { ...node.props } };
  if (node.children) out.children = node.children.map(copyOf);
  if (node.raw !== undefined) out.raw = node.raw;
  return out;
}

// Spaces at the ends, ASCII's only (as PHP's trim with these: String.prototype.trim would take more).
const trimmed = (s) => s.replace(/^[ \t\n\r\f\v]+|[ \t\n\r\f\v]+$/g, '');
// Characters, as PHP's mb_strlen counts them (code points).
function characters(s) {
  let n = 0;
  for (let i = 0; i < s.length; i++) {
    const c = s.charCodeAt(i);
    if (c >= 0xd800 && c <= 0xdbff && i + 1 < s.length && (s.charCodeAt(i + 1) & 0xfc00) === 0xdc00) i++;
    n++;
  }
  return n;
}

// A value of a thing as words: a string without its control characters (one that is not text: none),
// a whole number within ±(2^53 − 1) in figures (1.0, 1e3 and -0 are whole: "1", "1000", "0"; PHP reads
// them as floats); anything else is none.
function wordsOf(value) {
  if (typeof value === 'string') return LONE.test(value) ? '' : value.replace(CONTROLS, '');
  if (Number.isSafeInteger(value)) return String(value);
  return '';
}

// Words as a paragraph's inline parts: each line break (CRLF, CR or LF) a Br, for MAX_LINES lines at
// most; the lines after are put in the last one, each after a space, those empty left out (the review
// of #272, I-4: a thing's long text of many lines made each thing slow to fill, and could reach the
// page's limit on parts: 50 slots of 199 Br are far from its 20,000).
function inlineOf(words) {
  const out = [];
  let lines = words.split(/\r\n|\r|\n/);
  if (lines.length > MAX_LINES) {
    lines = [...lines.slice(0, MAX_LINES - 1), lines.slice(MAX_LINES - 1).filter((line) => line !== '').join(' ')];
  }
  lines.forEach((line, i) => {
    if (i > 0) out.push({ type: 'Br', props: {} });
    if (line !== '') out.push({ type: 'text', value: line });
  });
  return out;
}

export function createDisplays(schema) {
  const fmt = createSourceFormat(schema);

  function problem(doc, node, code, words) {
    const [line, column] = node === null ? (typeof doc.source === 'string' && !doc.childrenDirty ? [1, 1] : [null, null]) : placeOf(doc, node);
    return { code, line, column, words };
  }

  /**
   * The rules of a display's definition (display-templates.md §2, §6): the first problem in the order
   * of the source, or null. `fields` names each slot's field (slot → field). `declaration`, the data
   * type's fields by name ({ type, … } as types.json has them), is checked when given: when the plugin
   * declares the type itself (read), and when a list uses it (§2.3); null leaves it.
   */
  const displayProblem = (def, fields, declaration = null) => told(displayFault(def, fields, declaration));

  // displayProblem() with its words not said yet (problem()).
  function displayFault(def, fields, declaration) {
    if (!def.children.some((c) => c.type !== 'comment')) return problem(def, null, 'display-empty', said('source-errors.display.empty'));
    const slots = [];
    let parts = 0;
    let found = null;
    const walk = (list) => {
      for (const n of list) {
        if (found !== null) return;
        if (n.type === 'text' || n.type === 'comment') continue;
        parts++;
        if (!ALLOWED.has(n.type)) {
          found = problem(def, n, 'display-part', said('source-errors.display.part', { part: hasOwn(PART_NAMES, n.type) ? said(PART_NAMES[n.type]) : n.type, name: n.type }));
          return;
        }
        if (n.type === 'Heading' && n.props.level === '1') {
          found = problem(def, n, 'display-heading1', said('source-errors.display.heading1'));
          return;
        }
        const slot = hasOwn(n.props, SLOT) ? n.props[SLOT] : null;
        if (n.type === 'Image') {
          const src = n.props.src ?? '';
          if (!MEDIA.test(src) && !(slot !== null && SAMPLE.test(src))) {
            found = problem(def, n, 'display-image', slot === null
              ? said('source-errors.display.image')
              : said('source-errors.display.image-slot'));
            return;
          }
        }
        if (slot !== null) {
          if (slots.some((s) => s.name === slot)) {
            found = problem(def, n, 'display-slot-twice', said('source-errors.display.slot-twice', { slot }));
            return;
          }
          slots.push({ name: slot, node: n });
        }
        if (n.children) walk(n.children);
      }
    };
    walk(def.children);
    if (found !== null) return found;
    if (parts > DISPLAY_PARTS) return problem(def, null, 'display-too-large', said('source-errors.display.too-large', { max: DISPLAY_PARTS }));
    // (An empty list is no pair, as an empty object: PHP reads [] and {} alike.)
    const given = Array.isArray(fields) ? (fields.length === 0 ? [] : null) : fields !== null && typeof fields === 'object' ? Object.keys(fields) : null;
    if (given === null || given.some((k) => typeof fields[k] !== 'string' || fields[k] === '')) return problem(def, null, 'display-fields', said('source-errors.display.fields'));
    for (const s of slots) {
      if (!given.includes(s.name)) return problem(def, s.node, 'display-fields', said('source-errors.display.no-field', { slot: s.name }));
    }
    for (const k of given) {
      if (!slots.some((s) => s.name === k)) return problem(def, null, 'display-fields', said('source-errors.display.no-slot', { slot: k }));
    }
    if (declaration === null) return null;
    for (const s of slots) {
      const field = fields[s.name];
      const decl = hasOwn(declaration, field) ? declaration[field] : null;
      if (decl === null || typeof decl !== 'object') return problem(def, s.node, 'display-field-missing', said('source-errors.display.field-missing', { slot: s.name, field }));
      if (!(TAKES[s.node.type] ?? []).includes(decl.type)) {
        return problem(def, s.node, 'display-field-kind', said('source-errors.display.field-kind', { slot: s.name, name: s.node.type, field, kind: typeof decl.type === 'string' ? decl.type : '?' }));
      }
    }
    return null;
  }

  /**
   * One thing written with a display (§2.2, §5): a new document, the definition with each slot filled
   * from `item` (field name → value) or taken out when the field is empty (and a frame left empty with
   * it), the headings left moved so that the highest is at `titleLevel` (the level of the things'
   * titles in the list: 2–6) and the others as far, at most 6, and no slot attribute left. A button's
   * words are the thing's `title` and its own, as a card's are (data.md §4.1). A picture takes only an
   * uploaded one and a button only an address the data takes (../media/… and /… as the thing keeps
   * them: made relative to the page after); a value the data would not keep (longer than it allows, a
   * picture or an address of another form) and one the edit refuses are as an empty field: a thing's
   * value never throws. Throws DisplayError when the definition breaks the rules (displayProblem with
   * the declaration).
   */
  function fillDisplay(def, fields, item, declaration, { titleLevel = 2, title = '' } = {}) {
    const bad = displayFault(def, fields, declaration);
    if (bad !== null) throw new DisplayError(bad.code, bad.line, bad.column, bad.words);
    if (!Number.isInteger(titleLevel) || titleLevel < 2 || titleLevel > 6) throw new TypeError('titleLevel: 2 to 6');
    const scratch = { type: 'document', children: def.children.map(copyOf) };
    const slots = [];
    const find = (list, path) => list.forEach((n, i) => {
      if (n.type === 'text' || n.type === 'comment') return;
      if (hasOwn(n.props, SLOT)) slots.push({ name: n.props[SLOT], type: n.type, path: [...path, i] });
      if (n.children) find(n.children, [...path, i]);
    });
    find(scratch.children, []);
    const at = (path) => path.reduce((n, i) => n.children[i], scratch);
    // (Its line breaks are spaces, each: the title is one line of a button.)
    const titleWords = trimmed(wordsOf(title)).replace(/\r\n|\r|\n/g, ' ');
    const name = characters(titleWords) > LONGEST_TITLE ? '' : titleWords;
    const gone = [];
    for (const s of slots) {
      const field = fields[s.name];
      const value = item !== null && typeof item === 'object' && hasOwn(item, field) ? item[field] : null;
      const all = wordsOf(value);
      const words = characters(all) > (LONGEST[declaration[field].type] ?? Infinity) ? '' : all;
      // A value the edit refuses (as it would from the editor) is as an empty field: one thing's value
      // never stops the list being written (§5).
      try {
        if (s.type === 'Image') {
          if (!MEDIA.test(words)) gone.push(s.path);
          else {
            fmt.edit.setProp(scratch, s.path, 'src', words);
            fmt.edit.setProp(scratch, s.path, 'alt', '');
            // The stand-in's own size is not the thing's picture's: none, as an upload without one.
            for (const k of ['width', 'height']) if (hasOwn(at(s.path).props, k)) fmt.edit.setProp(scratch, s.path, k, null);
          }
        } else if (s.type === 'Button') {
          if (!ADDRESS.test(words)) gone.push(s.path);
          else {
            fmt.edit.setProp(scratch, s.path, 'href', words);
            const own = at(s.path).children.map(fmt.toJSON);
            if (name !== '') fmt.edit.setInline(scratch, s.path, [{ type: 'text', value: `${name} ` }, ...own]);
          }
        } else if (trimmed(words) === '') gone.push(s.path);
        // (Line breaks at the ends are taken off with the spaces: none begins or ends a paragraph.)
        else fmt.edit.setInline(scratch, s.path, inlineOf(trimmed(words)));
      } catch (e) {
        if (!(e instanceof EditError)) throw e;
        gone.push(s.path);
      }
    }
    // Taken out last first, so that the paths before stay where they were; a frame (a card's Stack, a
    // Quote, a List) left with nothing in it goes too, and so on up.
    gone.sort((a, b) => {
      for (let i = 0; i < Math.min(a.length, b.length); i++) if (a[i] !== b[i]) return b[i] - a[i];
      return b.length - a.length;
    });
    for (const p of gone) {
      fmt.edit.remove(scratch, p);
      for (let up = p.slice(0, -1); up.length > 0; up = up.slice(0, -1)) {
        const frame = at(up);
        if (!FRAMES.has(frame.type) || frame.children.some((c) => c.type !== 'comment' && c.type !== 'text')) break;
        fmt.edit.remove(scratch, up);
      }
    }
    // The headings left moved together, the highest to the things' titles' level, the others as far
    // (at most 6): a thing whose title heading was empty has its next heading as its title, and no
    // level is skipped under the list's (§2.2).
    const headings = [];
    const findHeadings = (list, path) => list.forEach((n, i) => {
      if (n.type === 'text' || n.type === 'comment') return;
      if (n.type === 'Heading') headings.push([...path, i]);
      if (n.children) findHeadings(n.children, [...path, i]);
    });
    findHeadings(scratch.children, []);
    const levels = headings.map((p) => Number(at(p).props.level));
    if (levels.length > 0) {
      const by = titleLevel - Math.min(...levels);
      headings.forEach((p, i) => fmt.edit.setProp(scratch, p, 'level', String(Math.min(6, Math.max(2, levels[i] + by)))));
    }
    const strip = (n) => {
      if (n.type === 'text' || n.type === 'comment') return;
      if (hasOwn(n.props, SLOT)) delete n.props[SLOT];
      for (const c of n.children ?? []) strip(c);
    };
    scratch.children.forEach(strip);
    return fmt.parse(fmt.serializeCanonical({ type: 'document', children: scratch.children, newline: '\n' }));
  }

  return { displayProblem, fillDisplay };
}
