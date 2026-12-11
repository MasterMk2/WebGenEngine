// Measures a page as it is shown (docs/design/classic-theme-import.md §1.4.3, §2.3): each element's
// place and size, the computed styles WGE reads, its tag, its own text, and the section marks the
// migration plugin wrote as HTML comments (<!-- wge:menu primary -->), into the boxes' JSON that
// wp-export-core.mjs checks and the inference reads. It only measures; nothing is inferred here.
//
// The migration plugin for WordPress carries a copy of this file, byte for byte
// (packages/wp-exporter/assets/classic-measure.js; classic-measure.test.mjs compares them), and runs it
// in WordPress's admin screen on a page of the site opened in a same-origin iframe. So this file stands
// alone: it imports nothing, and is written for the browsers WordPress's admin runs in.
//
// The page measured runs the site's own scripts, which can change the DOM and the objects of its own
// window. So nothing is read through the page's names: not document.body (a <form name="body"> takes
// that name), not the page's prototypes. The getters and functions are taken once from the window that
// measures (the admin screen's, or the test's) and called on the page's nodes. What comes out is still
// not trusted by WGE: it checks every box (wp-export-core.mjs pageProblem).

/** The version of the boxes' JSON written here. */
export const VERSION = 1;
/** The computed styles written (wp-export-core.mjs STYLE_KEYS), and the values left out. */
export const STYLE_KEYS = [
  'display', 'position', 'float',
  'flexDirection', 'flexWrap', 'justifyContent', 'alignItems', 'rowGap', 'columnGap', 'gridTemplateColumns', 'textAlign',
  'marginTop', 'marginRight', 'marginBottom', 'marginLeft', 'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft', 'maxWidth',
  'fontSize', 'fontWeight', 'fontFamily', 'lineHeight', 'color',
  'backgroundColor', 'backgroundImage', 'borderRadius', 'boxShadow',
  'borderTopWidth', 'borderTopColor', 'borderBottomWidth', 'borderBottomColor', 'borderLeftWidth', 'borderLeftColor',
];
export const STYLE_DEFAULTS = {
  position: 'static', float: 'none',
  flexDirection: 'row', flexWrap: 'nowrap', justifyContent: 'normal', alignItems: 'normal', rowGap: 'normal', columnGap: 'normal', gridTemplateColumns: 'none',
  marginTop: '0px', marginRight: '0px', marginBottom: '0px', marginLeft: '0px',
  paddingTop: '0px', paddingRight: '0px', paddingBottom: '0px', paddingLeft: '0px', maxWidth: 'none',
  backgroundColor: 'rgba(0, 0, 0, 0)', backgroundImage: 'none', borderRadius: '0px', boxShadow: 'none',
  borderTopWidth: '0px', borderBottomWidth: '0px', borderLeftWidth: '0px',
};
/** The attributes written (wp-export-core.mjs ATTR_KEYS). */
export const ATTR_KEYS = ['role', 'href', 'src', 'alt', 'aria-controls', 'aria-expanded', 'aria-label', 'aria-current', 'type'];
/** How much is written (wp-export-core.mjs LIMITS.page): past these, the page is cut and says so. */
export const LIMITS = { elements: 20000, depth: 64, text: 500, id: 200, cls: 1000, value: 2048, marks: 200, media: 500, mediaText: 500 };

// Elements that are never shown, and those whose insides are not the page's layout.
const SKIP = new Set(['head', 'script', 'style', 'noscript', 'template', 'link', 'meta', 'title', 'base']);
const LEAF = new Set(['svg', 'math', 'iframe', 'frame', 'object', 'embed', 'video', 'audio', 'canvas', 'img', 'select', 'textarea', 'input']);
const MARK_NAMES = { content: false, excerpt: false, logo: false, menu: true, sidebar: true, widget: true };
const MARK = /^(\/?)wge:([a-z]+)(?: ([A-Za-z0-9_.:#-]{1,100}))?$/;
const kebab = (k) => k.replace(/[A-Z]/g, (c) => `-${c.toLowerCase()}`);

/**
 * A comment's text read as a section mark: "wge:menu primary" → "menu primary", "/wge:menu" → "/menu";
 * null when it is not one (any other comment of the page).
 */
export function readMark(text) {
  const m = MARK.exec(String(text ?? '').trim());
  if (m === null || !Object.prototype.hasOwnProperty.call(MARK_NAMES, m[2])) return null;
  const closing = m[1] === '/';
  const arg = m[3] !== undefined;
  if (closing ? arg : arg !== MARK_NAMES[m[2]]) return null;
  return `${closing ? '/' : ''}${m[2]}${arg ? ` ${m[3]}` : ''}`;
}

/**
 * The DOM as measure() reads it, from the functions of a window (realm: the window that measures, not
 * the page's). A test gives measure() an object of the same shape over a tree of its own.
 */
export function domOf(realm) {
  const get = (proto, name) => {
    const d = Object.getOwnPropertyDescriptor(proto, name);
    if (d === undefined || typeof d.get !== 'function') throw new Error(`no getter ${name}`);
    return d.get;
  };
  const N = realm.Node.prototype;
  const E = realm.Element.prototype;
  const D = realm.Document.prototype;
  const firstChild = get(N, 'firstChild');
  const nextSibling = get(N, 'nextSibling');
  const nodeType = get(N, 'nodeType');
  const data = get(realm.CharacterData.prototype, 'data');
  const localName = get(E, 'localName');
  const getAttribute = E.getAttribute;
  const getBoundingClientRect = E.getBoundingClientRect;
  const scrollWidth = get(E, 'scrollWidth');
  const scrollHeight = get(E, 'scrollHeight');
  const R = realm.DOMRectReadOnly.prototype;
  const left = get(R, 'left');
  const top = get(R, 'top');
  const width = get(R, 'width');
  const height = get(R, 'height');
  const body = get(D, 'body');
  const documentElement = get(D, 'documentElement');
  const styleSheets = get(D, 'styleSheets');
  const getComputedStyle = realm.getComputedStyle;
  const getPropertyValue = realm.CSSStyleDeclaration.prototype.getPropertyValue;
  const currentSrc = get(realm.HTMLImageElement.prototype, 'currentSrc');
  const list = (proto) => ({ length: get(proto, 'length'), item: proto.item });
  const sheetList = list(realm.StyleSheetList.prototype);
  const ruleList = list(realm.CSSRuleList.prototype);
  const sheetRules = get(realm.CSSStyleSheet.prototype, 'cssRules');
  const sheetMedia = get(realm.StyleSheet.prototype, 'media');
  const ruleMedia = get(realm.CSSMediaRule.prototype, 'media');
  const groupRules = get(realm.CSSGroupingRule.prototype, 'cssRules');
  const importSheet = get(realm.CSSImportRule.prototype, 'styleSheet');
  const mediaText = get(realm.MediaList.prototype, 'mediaText');
  const URLOf = realm.URL;
  const items = (l, o) => {
    const out = [];
    const n = l.length.call(o);
    for (let i = 0; i < n; i++) out.push(l.item.call(o, i));
    return out;
  };
  const attempt = (f) => {
    try {
      return f();
    } catch {
      return null;
    }
  };
  return {
    root: (doc) => documentElement.call(doc),
    body: (doc) => body.call(doc),
    first: (n) => firstChild.call(n),
    next: (n) => nextSibling.call(n),
    type: (n) => nodeType.call(n),
    tag: (el) => localName.call(el),
    attr: (el, name) => getAttribute.call(el, name),
    data: (n) => data.call(n),
    rect: (el) => {
      const r = getBoundingClientRect.call(el);
      return { x: left.call(r), y: top.call(r), w: width.call(r), h: height.call(r) };
    },
    size: (el) => ({ w: scrollWidth.call(el), h: scrollHeight.call(el) }),
    style: (el) => {
      const cs = getComputedStyle.call(realm, el);
      return (key) => String(getPropertyValue.call(cs, kebab(key)));
    },
    imageSrc: (el) => attempt(() => currentSrc.call(el)) || '',
    resolve: (href, base) => attempt(() => new URLOf(href, base).href),
    // The conditions of the page's @media rules and stylesheets that are about the width. Sheets of
    // another origin cannot be read and are passed over.
    media: (doc) => {
      const out = [];
      const add = (t) => {
        if (typeof t === 'string' && /width/.test(t) && !out.includes(t)) out.push(t);
      };
      const rules = (list, depth) => {
        if (depth > 10 || list === null) return;
        for (const rule of items(ruleList, list)) {
          const media = attempt(() => ruleMedia.call(rule));
          if (media !== null) add(mediaText.call(media));
          const inner = attempt(() => groupRules.call(rule));
          if (inner !== null) rules(inner, depth + 1);
          const imported = attempt(() => importSheet.call(rule));
          if (imported) sheet(imported, depth + 1);
        }
      };
      const sheet = (s, depth) => {
        const media = attempt(() => sheetMedia.call(s));
        if (media) add(mediaText.call(media));
        rules(attempt(() => sheetRules.call(s)), depth);
      };
      for (const s of items(sheetList, styleSheets.call(doc))) sheet(s, 0);
      return out;
    },
  };
}

const round = (v) => Math.round(v * 10) / 10;
const squeeze = (s) => s.replace(/\s+/g, ' ').trim();

/**
 * The boxes' JSON of a page (§2.3). doc: the page's document (in a same-origin iframe). options:
 *   page: "front" | "single" | "page" | "list"; url: the page's address (the one the iframe was given);
 *   viewport, height: the iframe's size in CSS px; dom: the DOM's functions (default: this window's,
 *   domOf(globalThis)).
 * Coordinates are from the page's top left (the root element's box), whatever it is scrolled to.
 */
export function measure(doc, options) {
  const dom = options.dom ?? domOf(globalThis);
  const base = options.url;
  const origin = dom.rect(dom.root(doc));
  let count = 0;
  let truncated = false;

  const attrs = (el, tag) => {
    const out = {};
    for (const name of ATTR_KEYS) {
      let v = dom.attr(el, name);
      if (v === null) continue;
      if (name === 'href') v = v.startsWith('#') ? v : dom.resolve(v, base);
      else if (name === 'src') v = tag === 'img' ? dom.imageSrc(el) || dom.resolve(v, base) : dom.resolve(v, base);
      if (typeof v !== 'string' || v.length > LIMITS.value) continue;
      if ((name === 'src') && !/^https?:/.test(v)) continue;
      // A link of a scheme that runs (javascript:, data:…) is not written: WGE's check refuses it.
      if (name === 'href' && !v.startsWith('#') && !/^(?:https?|mailto|tel):/i.test(v)) continue;
      out[name] = v;
    }
    return out;
  };

  const styles = (style) => {
    const out = {};
    for (const key of STYLE_KEYS) {
      const v = style(key);
      if (STYLE_DEFAULTS[key] === v || v.length > LIMITS.value) continue;
      if (key.startsWith('border') && key.endsWith('Color') && style(key.replace('Color', 'Width')) === '0px') continue;
      out[key] = v;
    }
    return out;
  };

  // A box, or { hoist }: the marks of an element not written (to stand in its place), or null.
  const visit = (el, key, depth) => {
    const tag = String(dom.tag(el) ?? '').toLowerCase();
    if (tag === '' || SKIP.has(tag)) return null;
    if (count >= LIMITS.elements) {
      truncated = true;
      return null;
    }
    const style = dom.style(el);
    if (style('display') === 'none') return null;
    count++;
    const hidden = style('visibility') !== 'visible';
    const kids = [];
    const marks = [];
    // The element's own text, and the same in runs by where they stand among the children written.
    let text = '';
    const runs = [];
    if (!LEAF.has(tag)) {
      let place = -1;
      for (let c = dom.first(el); c !== null; c = dom.next(c)) {
        const t = dom.type(c);
        if (t === 1) {
          place++;
          if (depth >= LIMITS.depth) {
            truncated = true;
            continue;
          }
          const v = visit(c, `${key}/${place}`, depth + 1);
          if (v === null) continue;
          if (v.hoist !== undefined) for (const m of v.hoist) marks.push({ at: kids.length, mark: m });
          else kids.push(v);
        } else if (t === 3) {
          const data = dom.data(c);
          text += data;
          if (runs.length > 0 && runs[runs.length - 1].at === kids.length) runs[runs.length - 1].raw += data;
          else runs.push({ at: kids.length, raw: data });
        } else if (t === 8) {
          const m = readMark(dom.data(c));
          if (m !== null) marks.push({ at: kids.length, mark: m });
        }
      }
    }
    text = hidden ? '' : squeeze(text).slice(0, LIMITS.text);
    const r = dom.rect(el);
    if (kids.length === 0 && (hidden || ((r.w === 0 || r.h === 0) && text === ''))) {
      count--;
      return marks.length > 0 ? { hoist: marks.map((m) => m.mark) } : null;
    }
    const box = { key, tag };
    const id = dom.attr(el, 'id');
    if (id !== null && id !== '' && id.length <= LIMITS.id) box.id = id;
    const cls = squeeze(String(dom.attr(el, 'class') ?? ''));
    if (cls !== '') box.cls = cls.length <= LIMITS.cls ? cls : cls.slice(0, LIMITS.cls).replace(/ \S*$/, '');
    const a = attrs(el, tag);
    if (Object.keys(a).length > 0) box.attrs = a;
    box.rect = { x: round(r.x - origin.x), y: round(r.y - origin.y), w: round(r.w), h: round(r.h) };
    box.s = styles(style);
    if (text !== '') box.text = text;
    // With children, the text also in its places (texts[].at: before which child written, as marks):
    // "© 2026 <a>…</a>. Powered by <a>…</a>" keeps its order. White space is one space; it is cut at
    // the element's start and end, and a run of white space alone (between blocks, mostly) is left out.
    if (!hidden && kids.length > 0) {
      const texts = [];
      let left = LIMITS.text;
      for (const run of runs) {
        let t = run.raw.replace(/\s+/g, ' ');
        if (run.at === 0) t = t.replace(/^ /, '');
        if (run.at === kids.length) t = t.replace(/ $/, '');
        if (t === '' || t === ' ' || left <= 0) continue;
        t = t.slice(0, left);
        left -= t.length;
        texts.push({ at: run.at, text: t });
      }
      if (texts.length > 0) box.texts = texts;
    }
    if (marks.length > LIMITS.marks) truncated = true;
    if (marks.length > 0) box.marks = marks.slice(0, LIMITS.marks);
    if (kids.length > 0) box.kids = kids;
    return box;
  };

  const body = dom.body(doc);
  const measured = body === null ? null : visit(body, '0', 1);
  const root = measured === null || measured.hoist !== undefined ? { key: '0', tag: 'body', rect: { x: 0, y: 0, w: 0, h: 0 }, s: {} } : measured;
  const size = dom.size(dom.root(doc));
  const media = dom.media(doc).filter((m) => m.length <= LIMITS.mediaText).slice(0, LIMITS.media);
  const out = { version: VERSION, viewport: options.viewport, height: options.height, page: options.page, url: base, media, size: { w: round(size.w), h: round(size.h) } };
  if (truncated) out.truncated = true;
  out.body = root;
  return out;
}
