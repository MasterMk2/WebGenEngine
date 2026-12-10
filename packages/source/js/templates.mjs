// Layouts (レイアウト in the screens; templates in classic-theme-import.md §3.7): the frame of each kind of
// page of a site (a post, the list of posts, a page, the top page) written in the source format, with
// <Content /> where the page itself goes and the blog's parts (its date, its categories, the list of
// posts) where the server writes them. Expanding puts a copy of the page's top-level parts in place of
// the Content; the site's parts are expanded after it (parts.mjs), and then the page is written.
// Which parts belong in which layout is checked when a source is saved (templateProblem), not by the
// parser, which knows nothing of what is being read (source-format.md §14, rendering.md §7.21).
// Behaviour must match php/Templates.php; both are checked against ../fixtures/templates.json.

export class TemplateError extends Error {
  constructor(code, line, column, message) {
    super(`${code}${line === null ? '' : ` (${line}:${column})`} ${message}`);
    this.code = code;
    this.line = line;
    this.column = column;
  }
}

// The words of the kinds of layout (schema.json's "layouts") and of the parts that belong in them, for
// the messages. A name missing here is said as it is (a schema newer than these words).
const KIND_WORDS = { post: '記事', posts: '記事一覧', page: 'ページ', front: 'トップページ' };
const PART_WORDS = {
  Content: '本文', PostTitle: '記事のタイトル', PostDate: '日付', PostTerms: 'カテゴリー・タグ', PostPager: '前後の記事', ListTitle: '一覧の見出し', PostList: '記事一覧',
};
// A layout holds no form (its address and ids are a page's own; forms.md §2), as a part does not.
const FORM_PARTS = new Set(['Form', 'Field', 'Submit']);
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
// (source-format.md §2, §11): [line, column], or [null, null] for a document edited since or not read
// from a source, and for a node that was not read. As parts.mjs counts it.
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

export function createTemplates(schema) {
  const limits = schema.limits;
  const kinds = schema.layouts;
  // The parts that belong in layouts only (a component's "layout": the kinds it may stand in, and
  // "once" when a layout of those kinds holds exactly one), in the schema's order.
  const placed = schema.components.filter((c) => c.layout).map((c) => ({ name: c.name, kinds: c.layout.kinds, once: c.layout.once === true }));
  const byName = new Map(placed.map((p) => [p.name, p]));
  // The part the page goes in place of (render.content).
  const CONTENT = schema.components.find((c) => c.render?.content)?.name;
  const word = (name) => PART_WORDS[name] ?? name;
  const kindWords = (list) => list.map((k) => KIND_WORDS[k] ?? k).join('・');
  // The messages end with a full stop, as the server's do (wording.md §3.6).
  const tooMany = () => `レイアウトにページを入れると、部品が多すぎます。コメントを含めて ${thousands(limits.nodes)} 個までにしてください。`;
  const tooDeep = () => `レイアウトにページを入れると、部品の入れ子が深すぎます。${limits.depth} 段までにしてください。`;
  const tooLarge = () => `レイアウトにページを入れると、ページの文字が多すぎます。${thousands(limits.bytes)} バイトまでにしてください。`;

  function problem(doc, node, code, message) {
    const [line, column] = node === null ? (typeof doc.source === 'string' && !doc.childrenDirty ? [1, 1] : [null, null]) : placeOf(doc, node);
    return { code, line, column, message };
  }

  // The first part, in the order of the source, that breaks a rule of where the layouts' parts stand
  // (classic-theme-import.md §3.7.2), or null. `kind` is the kind of layout the source is (one of
  // schema.json's "layouts"), or null for any other source: a page, a post, a header or footer, a
  // part's definition. `expanding` keeps to the rules that hold whatever the kind (expandTemplate).
  function check(doc, kind, expanding = false) {
    const layout = kind !== null || expanding;
    if (layout && !doc.children.some((c) => c.type !== 'comment')) return problem(doc, null, 'template-empty', 'レイアウトに部品がありません。部品を 1 つ以上置いてください。');
    const seen = new Set();
    let found = null;
    const walk = (list) => {
      for (const n of list) {
        if (found !== null) return;
        if (n.type === 'text' || n.type === 'comment') continue;
        const p = byName.get(n.type);
        if (p !== undefined) {
          if (!layout) found = problem(doc, n, 'template-only', `「${word(n.type)}」は${kindWords(p.kinds)}のレイアウトの中だけで使えます。`);
          else if (kind !== null && !p.kinds.includes(kind)) found = problem(doc, n, 'template-kind', `${KIND_WORDS[kind] ?? kind}のレイアウトに「${word(n.type)}」は置けません。「${word(n.type)}」は${kindWords(p.kinds)}のレイアウトで使えます。`);
          else if (p.once && seen.has(n.type)) found = problem(doc, n, 'template-twice', `「${word(n.type)}」は 1 つのレイアウトに 1 つだけ置けます。`);
          seen.add(n.type);
        } else if (layout && n.type === 'Heading' && n.props.level === '1') {
          found = problem(doc, n, 'template-heading1', 'レイアウトに見出し 1 は置けません。見出し 2〜6 を使ってください。');
        } else if (layout && FORM_PARTS.has(n.type)) {
          found = problem(doc, n, 'template-form', 'レイアウトにフォームは置けません。');
        }
        if (found === null && n.children) walk(n.children);
      }
    };
    walk(doc.children);
    if (found !== null || kind === null) return found;
    const missing = placed.find((p) => p.once && p.kinds.includes(kind) && !seen.has(p.name));
    return missing === undefined ? null : problem(doc, null, 'template-missing', `${KIND_WORDS[kind] ?? kind}のレイアウトには「${word(missing.name)}」を 1 つ置いてください。`);
  }

  /**
   * Where a source breaks the rules of the layouts' parts, the server asks when it is saved: the first
   * problem {code, line, column, message}, or null. `kind` names the kind of layout the source is, or
   * is null for any other source (a page, a post, a header or footer, a part's definition).
   */
  function templateProblem(doc, kind) {
    if (kind !== null && !kinds.includes(kind)) throw new TypeError(`kind: one of ${kinds.join(', ')}, or null`);
    return check(doc, kind);
  }

  /**
   * The page in its layout: a new document, the layout's parts copied and a copy of the page's
   * top-level parts and comments in place of its Content (none for a list's layout, whose page is
   * null). What the page holds is not expanded again (a Content written in a page stays as it is, and
   * writes nothing). A layout that breaks a rule that holds whatever its kind (empty, a part twice
   * that belongs once, a heading 1, a form), or a page that would take it over the limits
   * (source-format.md §12), is refused with a TemplateError placed in the layout. Neither the layout
   * nor the page is changed.
   */
  function expandTemplate(template, page) {
    const bad = check(template, null, true);
    if (bad !== null) throw new TemplateError(bad.code, bad.line, bad.column, bad.message);
    const fill = page === null || page === undefined ? [] : page.children;
    // The layout's own elements, comments and bytes, without its Content: the page adds its own.
    const total = { nodes: 0, bytes: 0 };
    const own = (list) => {
      for (const n of list) {
        if (n.type === CONTENT) continue;
        const m = measure(n.type === 'text' || n.type === 'comment' || !n.children ? n : { ...n, children: [] });
        total.nodes += m.nodes;
        total.bytes += m.bytes;
        if (n.children && n.type !== 'text') own(n.children);
      }
    };
    own(template.children);
    const fail = (node, message) => {
      const [line, column] = placeOf(template, node);
      throw new TemplateError('template-too-large', line, column, message);
    };
    const build = (list, level) => {
      const out = [];
      for (const n of list) {
        if (n.type === CONTENT) {
          // The page stands where the Content stood, at its level (as a part, source-format.md §13.4).
          let height = 0;
          for (const c of fill) {
            const m = measure(c);
            total.nodes += m.nodes;
            total.bytes += m.bytes;
            height = Math.max(height, m.height);
          }
          if (total.nodes > limits.nodes) fail(n, tooMany());
          if (level - 1 + height > limits.depth) fail(n, tooDeep());
          if (total.bytes > limits.bytes) fail(n, tooLarge());
          out.push(...fill.map(copyOf));
        } else if (n.type === 'text' || n.type === 'comment' || !n.children) {
          out.push(copyOf(n));
        } else {
          out.push({ type: n.type, props: { ...n.props }, children: build(n.children, level + 1) });
        }
      }
      return out;
    };
    const children = build(template.children, 1);
    return { type: 'document', children, newline: template.newline ?? '\n', nodeCount: total.nodes };
  }

  return { expandTemplate, templateProblem };
}
