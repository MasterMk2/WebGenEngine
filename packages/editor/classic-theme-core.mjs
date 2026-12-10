// A WordPress classic theme's look, inferred from its measured pages (docs/design/classic-theme-
// import.md §2, E2a of §7): the migration plugin's boxes (the box JSON, §2.3) read into the site's
// header and footer, the top page's body (sources of the source format) and the theme's values
// (colours, sizes, widths), with everything that could not be converted listed (§3.4). Apart from
// the page and from the zip: E3a hands over what wp-export-core.mjs's checkExport read, so the tests
// run it without a browser.
//
// How (align.md §4.1): the page's sections first (the plugin's section marks when there are any,
// else landmarks, else the names classic themes use, matched whole, else position), then rows and
// columns, then tokens → spacing → edges → centre (8px, 4px, 25%, the nearest token, a tie to the
// smaller one). Where no rule holds, the candidates are reported instead of guessed (§3.1 of the
// requirements). Nothing is drawn: the boxes are only numbers and words.
//
// Nothing here is trusted: the boxes' words, addresses and names are the measured site's (its own
// scripts can change them). Words are written as text and attributes only through the source
// format's own writer; an address is kept only when the source format takes it (http, https,
// mailto, tel; this site's own pages become paths); every source made is parsed again and must come
// back the same, or it is not given.
//
// Coverage (§3.4): every box of the measured top page (front-1280) that shows words or a picture is
// used or reported (a report covers the boxes below it). Anything the rules below did not handle is
// reported as "unhandled", so nothing is dropped unsaid; the tests hold the samples to none of those.

import { validateTheme } from '../source/js/render.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { contrast, over, parseColor, toHex } from './palette-core.mjs';
import { nearestFont, readColor } from './wp-theme-core.mjs';
import { pageProblem, STYLE_DEFAULTS } from './wp-export-core.mjs';

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const own = (o, k) => Object.prototype.hasOwnProperty.call(o, k);
const plain = (v) => JSON.parse(JSON.stringify(v));

/** The rules' distances in CSS px, and the share of spread a row of gaps may have (align.md §4.1). */
export const RULES = { center: 8, edge: 4, spread: 0.25 };
/** The pages whose header and footer are compared, in the order a tie is settled (§3.1). */
const PART_PAGES = ['page', 'single', 'list', 'front'];
/** The placeholder photo every picture becomes (patterns.md §4; WpContent::PLACEHOLDER). */
export const PLACEHOLDER = 'sample/photo.svg';
/** A picture's address in its comment, in characters at most (as WpContent's). */
const MAX_URL = 500;
/** Menu items made at most (as the block theme's parts, theme-import.md §11.4). */
const MAX_NAV = 20;
const ROOT_PX = 16;
// Text's largest size (base.css: clamp(1.375rem, 6vw, 2.125rem)) on a 1280px screen.
const XL_PX = 34;

export const SPACE_WORDS = { none: 'なし', xs: 'ごく小', sm: '小', md: '中', lg: '大', xl: '特大', '2xl': '最大' };
const TEXT_SIZE_WORDS = { sm: '小', md: '本文と同じ', lg: '大', xl: '特大' };
const WIDTH_WORDS = { narrow: '狭い', normal: '標準', wide: '広い', full: '全幅' };
const AREA_WORDS = { header: 'ヘッダー', footer: 'フッター', top: 'トップページ' };
const PAGE_WORDS = { front: 'トップページ', single: '記事', page: '固定ページ', list: '記事一覧' };

// Styles a box takes from its parent when the measuring left them out, and the page's own values.
const INHERITED = ['color', 'fontSize', 'fontWeight', 'fontFamily', 'lineHeight', 'textAlign'];
const ROOT_STYLE = { color: 'rgb(0, 0, 0)', fontSize: '16px', fontWeight: '400', fontFamily: '', lineHeight: 'normal', textAlign: 'start' };
const INLINE_TAGS = new Set(['a', 'span', 'strong', 'b', 'em', 'i', 'small', 'time', 'code', 'abbr', 'label', 'mark', 'sub', 'sup', 'cite', 'q', 's', 'u', 'br', 'bdi', 'bdo', 'kbd', 'var', 'data', 'dfn', 'ins', 'del', 'wbr']);
// Boxes that show something without words.
const SHOWING = new Set(['img', 'picture', 'svg', 'video', 'audio', 'canvas', 'iframe', 'object', 'embed', 'input', 'select', 'textarea', 'button']);
const SLIDER = /slider|slick|swiper|carousel|^owl-/i;
// The names classic themes give their sections, matched whole (§2.4; §4.4 of the trial).
const NAMES = {
  header: { id: ['masthead'], cls: ['site-header'] },
  content: { id: ['primary'], cls: ['site-main'] },
  sidebar: { id: ['secondary'], cls: ['widget-area', 'sidebar'] },
  footer: { id: ['colophon'], cls: ['site-footer'] },
};
// The widgets whose output is words and pictures the boxes show as they are (§3.7.6).
const PLAIN_WIDGETS = new Set(['text', 'custom_html', 'block', 'media_image', 'nav_menu']);
const WIDGET_NEXT = {
  'recent-posts': 'レイアウトの機能が入ると、「最近の記事」の部品にできます。',
  categories: 'レイアウトの機能が入ると、「カテゴリーの一覧」の部品にできます。',
  tag_cloud: 'レイアウトの機能が入ると、「タグの一覧」の部品にできます。',
  search: '検索は今後の版で対応します。',
};

// ------------------------------------------------------------ small helpers

const px = (v) => {
  const m = /^(-?\d*\.?\d+)px$/.exec(String(v ?? '').trim());
  return m ? Number(m[1]) : null;
};
const fmt = (n) => String(Math.round(n * 10000) / 10000);
const rem = (p) => `${fmt(p / ROOT_PX)}rem`;
/** A theme length ("1rem", "16px", "0") in px, or null (a % or an unknown form). */
export function lengthPx(v) {
  const m = /^(\d*\.?\d+)(rem|em|px)?$/.exec(String(v ?? '').trim());
  if (m === null) return null;
  if (m[2] === undefined) return Number(m[1]) === 0 ? 0 : null;
  return m[2] === 'px' ? Number(m[1]) : Number(m[1]) * ROOT_PX;
}
const median = (list) => {
  const s = [...list].sort((a, b) => a - b);
  const m = Math.floor(s.length / 2);
  return s.length % 2 === 1 ? s[m] : (s[m - 1] + s[m]) / 2;
};
const round1 = (n) => Math.round(n * 10) / 10;
const pxWords = (n) => `${round1(n)}px`;

/** The nearest of a scale ([[name, px]] smallest first): { name, px, d }. A tie goes to the smaller. */
export function nearestToken(value, scale) {
  let best = null;
  for (const [name, v] of scale) {
    const d = Math.abs(v - value);
    if (best === null || d < best.d - 1e-9) best = { name, px: v, d };
  }
  return best;
}

/**
 * Gaps along a row or column grouped (align.md §4.1): one group when the largest and the smallest are
 * within 25% of the largest; else the row is cut at the gaps within 25% of the largest and each piece
 * grouped again. Returns { gap, parts }: gap the median of the gaps it was cut at (or of all),
 * parts the indexes of the items in each piece ([[0], [1, 2]]), nested as { gap, parts } again.
 */
export function groupGaps(gaps) {
  const all = gaps.map((_, i) => i).concat(gaps.length);
  if (gaps.length === 0) return { gap: null, parts: all };
  const max = Math.max(...gaps);
  const min = Math.min(...gaps);
  if (max - min <= RULES.spread * max + 0.5) return { gap: median(gaps), parts: all };
  const cut = gaps.map((g) => g >= max * (1 - RULES.spread));
  const pieces = [];
  let piece = [0];
  gaps.forEach((g, i) => {
    if (cut[i]) {
      pieces.push(piece);
      piece = [i + 1];
    } else piece.push(i + 1);
  });
  pieces.push(piece);
  const parts = pieces.map((p) => {
    if (p.length === 1) return p[0];
    const inner = groupGaps(p.slice(0, -1).map((i) => gaps[i]));
    const at = (x) => (typeof x === 'number' ? p[x] : { gap: x.gap, parts: x.parts.map(at) });
    return { gap: inner.gap, parts: inner.parts.map(at) };
  });
  return { gap: median(gaps.filter((_, i) => cut[i])), parts };
}

const CONTROL = /[\u0000-\u001f\u007f]/g;
const LONE = /[\ud800-\udbff](?![\udc00-\udfff])|(?<![\ud800-\udbff])[\udc00-\udfff]/g;
/** Measured words as the source keeps them: no control characters or lone surrogates, one space for a run. */
export function cleanWords(v) {
  return String(v ?? '').replace(LONE, '\ufffd').replace(CONTROL, ' ').replace(/[ \t\r\n]+/g, ' ').trim();
}
const shown = (s, max = 40) => (s.length > max ? `${s.slice(0, max - 1)}…` : s);
const wide = (cp) => cp !== undefined && ((cp >= 0x1100 && cp <= 0x115f) || (cp >= 0x2e80 && cp <= 0xa4cf) || (cp >= 0xac00 && cp <= 0xd7a3)
  || (cp >= 0xf900 && cp <= 0xfaff) || (cp >= 0xfe30 && cp <= 0xfe4f) || (cp >= 0xff00 && cp <= 0xffef) || (cp >= 0x20000 && cp <= 0x3fffd));

// ------------------------------------------------------------ addresses

/**
 * Where a measured link goes, as the source takes it: { href } — this site's own page as its path
 * (/about/), another site, mail or phone as written — or { refused: why } (an anchor on the same
 * page, an address of another kind such as javascript:, one that cannot be read). home: the old
 * site's address; a link is this site's when its origin is home's and its path is under home's.
 */
export function linkTarget(raw, home, base = home) {
  const s = typeof raw === 'string' ? raw.trim() : '';
  if (s === '' || s.length > 2048) return { refused: 'リンク先がありません' };
  if (s.startsWith('#')) return { refused: 'ページの中の場所へのリンクです' };
  let u;
  let h = null;
  try {
    u = new URL(s, base || undefined);
    h = home ? new URL(home) : null;
  } catch {
    return { refused: 'リンク先を読み取れません' };
  }
  const scheme = u.protocol.slice(0, -1).toLowerCase();
  if (scheme === 'mailto' || scheme === 'tel') return /[\x00-\x20\x7f]/.test(u.href) ? { refused: 'リンク先を読み取れません' } : { href: u.href };
  if (scheme !== 'http' && scheme !== 'https') return { refused: `${shown(scheme, 20)}: のリンクは使えません` };
  if (h !== null && u.origin === h.origin) {
    const root = h.pathname.endsWith('/') ? h.pathname : `${h.pathname}/`;
    if (u.pathname === h.pathname || u.pathname.startsWith(root)) {
      const path = `/${u.pathname.slice(root.length)}`;
      if (path === '/' && u.hash !== '' && u.search === '' && base && new URL(base).pathname === u.pathname) return { refused: 'ページの中の場所へのリンクです' };
      return { href: `${path}${u.search}${u.hash}` };
    }
  }
  return { href: u.href };
}

// ------------------------------------------------------------ the measured page as a tree

function loadPage(name, box) {
  const page = { name, kind: name.split('-')[0], width: Number(name.split('-')[1]), box, viewport: box.viewport, byKey: new Map(), ranges: [], broken: [], hasMarks: false };
  const wrap = (b, parent, index) => {
    const n = {
      b, key: b.key, tag: b.tag, id: typeof b.id === 'string' ? b.id : '', cls: String(b.cls ?? '').split(/\s+/).filter(Boolean),
      attrs: isObject(b.attrs) ? b.attrs : {}, rect: b.rect, text: cleanWords(b.text), parent, index, page, kids: [],
    };
    page.byKey.set(n.key, n);
    n.kids = (Array.isArray(b.kids) ? b.kids : []).map((k, i) => wrap(k, n, i));
    return n;
  };
  page.root = wrap(box.body, null, 0);
  // The section marks: each opening mark matched with the next closing one of its name among the same
  // box's children; one that matches none is said and left out (the sections are then inferred).
  for (const n of page.byKey.values()) {
    if (!Array.isArray(n.b.marks)) continue;
    const open = [];
    for (const m of n.b.marks) {
      page.hasMarks = true;
      const [word, arg = null] = String(m.mark).split(' ');
      if (!word.startsWith('/')) {
        open.push({ name: word, arg, at: m.at });
        continue;
      }
      const i = open.map((o) => o.name).lastIndexOf(word.slice(1));
      if (i < 0) {
        page.broken.push(n);
        continue;
      }
      const [o] = open.splice(i, 1);
      page.ranges.push({ name: o.name, arg: o.arg, parent: n, from: o.at, to: m.at, boxes: n.kids.slice(o.at, m.at) });
    }
    if (open.length > 0) page.broken.push(n);
  }
  return page;
}

function st(n, k) {
  const s = isObject(n.b.s) ? n.b.s : {};
  if (own(s, k)) return String(s[k]);
  if (own(STYLE_DEFAULTS, k)) return STYLE_DEFAULTS[k];
  if (INHERITED.includes(k)) return n.parent ? st(n.parent, k) : ROOT_STYLE[k];
  if (k === 'display') return INLINE_TAGS.has(n.tag) || n.tag === 'img' ? 'inline' : n.tag === 'li' ? 'list-item' : 'block';
  return '';
}
const hexOf = (v) => {
  const c = readColor(v);
  return c.hex ?? null;
};
const solid = (hex) => hex !== null && parseColor(hex).a > 0;
const WHITE = parseColor('#ffffff');
/** The colour a box's words stand on: its own ground or its nearest ancestor's, drawn over white. */
function groundOf(n) {
  const chain = [];
  for (let x = n; x; x = x.parent) chain.push(x);
  let g = WHITE;
  for (const x of chain.reverse()) {
    const h = hexOf(st(x, 'backgroundColor'));
    if (solid(h)) g = over(parseColor(h), g);
  }
  return toHex(g);
}
const ownGround = (n) => {
  const h = hexOf(st(n, 'backgroundColor'));
  return solid(h) ? toHex(over(parseColor(h), parseColor(groundOf(n.parent ?? n)))) : null;
};
const colorWords = (n) => {
  const h = hexOf(st(n, 'color'));
  return h === null ? null : toHex(over(parseColor(h), parseColor(groundOf(n))));
};
const ratio = (a, b) => contrast(parseColor(a), parseColor(b));
const chroma = (hex) => {
  const c = parseColor(hex);
  return Math.max(c.r, c.g, c.b) - Math.min(c.r, c.g, c.b);
};

const hasCls = (n, list) => list.some((c) => n.cls.includes(c));
const named = (n, area) => NAMES[area].id.includes(n.id) || hasCls(n, NAMES[area].cls);
const ancestors = function* (n) {
  for (let x = n.parent; x; x = x.parent) yield x;
};
const within = (n, a) => {
  for (let x = n; x; x = x.parent) if (x === a) return true;
  return false;
};
const sectioning = (n) => [...ancestors(n)].some((a) => ['article', 'aside', 'main', 'nav', 'section'].includes(a.tag));
const LANDMARK = {
  header: (n) => n.attrs.role === 'banner' || (n.tag === 'header' && !sectioning(n)),
  footer: (n) => n.attrs.role === 'contentinfo' || (n.tag === 'footer' && !sectioning(n)),
  content: (n) => n.attrs.role === 'main' || n.tag === 'main',
  sidebar: (n) => n.attrs.role === 'complementary' || (n.tag === 'aside' && ![...ancestors(n)].some((a) => a.tag === 'article')),
};
function* walk(n) {
  yield n;
  for (const k of n.kids) yield* walk(k);
}
const find = (root, test) => {
  for (const n of walk(root)) if (test(n)) return n;
  return null;
};
const offscreen = (n) => {
  const r = n.rect;
  return r.x + r.w <= 0 || r.y + r.h <= 0 || r.x >= n.page.viewport || (r.w <= 1 && r.h <= 1);
};
const shows = (n) => n.text !== '' || SHOWING.has(n.tag);
const textOf = (n) => {
  const parts = [];
  for (const x of walk(n)) if (x.text !== '') parts.push(x.text);
  return parts.join(' ');
};
const rangesOf = (page, name) => page.ranges.filter((r) => r.name === name);
const inRange = (n, r) => r.boxes.some((b) => within(n, b));
const inner = (n) => {
  const l = px(st(n, 'paddingLeft')) ?? 0;
  const r = px(st(n, 'paddingRight')) ?? 0;
  return { x: n.rect.x + l, y: n.rect.y, w: Math.max(0, n.rect.w - l - r), h: n.rect.h };
};
const union = (rects) => {
  const x = Math.min(...rects.map((r) => r.x));
  const y = Math.min(...rects.map((r) => r.y));
  return { x, y, w: Math.max(...rects.map((r) => r.x + r.w)) - x, h: Math.max(...rects.map((r) => r.y + r.h)) - y };
};
// A box's shape, words left out: whether boxes repeat (cards, columns).
const shapeOf = (n) => `${n.tag}(${n.kids.filter((k) => !offscreen(k)).map(shapeOf).join(',')})`;
// A box's look and words, positions left out: whether two pages' headers are the same.
const slider = (n) => {
  if (n.cls.some((c) => SLIDER.test(c))) return true;
  const kids = n.kids.filter((k) => k.rect.w > 0 && k.rect.h > 0);
  const shape = (k) => `${k.tag}(${k.kids.map(shape).join(',')})`;
  return kids.length >= 2 && kids.some((k) => k.rect.x >= n.page.viewport - 1) && kids.every((k) => shape(k) === shape(kids[0]) && Math.abs(k.rect.w - kids[0].rect.w) <= RULES.edge);
};
const signature = (n) => `${n.tag}#${n.id}"${n.text}"(${n.kids.filter((k) => !offscreen(k)).map(signature).join(',')})`;

// ------------------------------------------------------------ the page's sections (§2.4 1)

function bandsOf(page) {
  let n = page.root;
  for (let depth = 0; depth < 64; depth++) {
    const flow = n.kids.filter((k) => !offscreen(k));
    if (flow.length === 1 && flow[0].kids.length > 0 && flow[0].rect.h >= n.rect.h * 0.9 && !named(flow[0], 'header') && !LANDMARK.header(flow[0])) {
      n = flow[0];
      continue;
    }
    return { container: n, bands: [...flow].sort((a, b) => a.rect.y - b.rect.y) };
  }
  return { container: n, bands: [] };
}

/** The page's sections: header and footer bands, the bands between, the body's anchor and how each was found. */
function regionsOf(page) {
  const { bands } = bandsOf(page);
  const content = rangesOf(page, 'content')[0] ?? null;
  let anchor = null;
  let how = null;
  if (content) [anchor, how] = [content.parent, 'mark'];
  if (anchor === null) {
    anchor = find(page.root, LANDMARK.content);
    if (anchor) how = 'landmark';
  }
  if (anchor === null) {
    anchor = find(page.root, (n) => named(n, 'content'));
    if (anchor) how = 'name';
  }
  const bandOf = (n) => bands.findIndex((b) => within(n, b));
  const menuIn = (b, loc) => rangesOf(page, 'menu').some((r) => within(r.parent, b) && (loc === null || r.arg === loc));
  const headerish = (b) => menuIn(b, null) || rangesOf(page, 'logo').some((r) => within(r.parent, b)) || LANDMARK.header(b) || named(b, 'header')
    || find(b, (x) => LANDMARK.header(x) || named(x, 'header')) !== null;
  const footerish = (b) => menuIn(b, null) || LANDMARK.footer(b) || named(b, 'footer') || find(b, (x) => LANDMARK.footer(x) || named(x, 'footer')) !== null;
  let c = anchor === null ? -1 : bandOf(anchor);
  const out = { bands, header: [], before: [], content: null, after: [], footer: [], anchor, how };
  if (c < 0) {
    // No body found: the first band is the header when it is at the top or looks like one, the last the footer.
    out.how = 'position';
    let first = 0;
    let last = bands.length;
    if (bands.length > 0 && (headerish(bands[0]) || bands[0].rect.y <= RULES.edge)) [out.header, first] = [[bands[0]], 1];
    if (bands.length > first && (footerish(bands[bands.length - 1]) || bands.length - first >= 2)) [out.footer, last] = [[bands[bands.length - 1]], bands.length - 1];
    out.before = bands.slice(first, last);
    return out;
  }
  out.content = bands[c];
  const above = bands.slice(0, c);
  let h = above.map(headerish).lastIndexOf(true);
  if (h < 0 && above.length > 0) h = 0;
  out.header = above.slice(0, h + 1);
  out.before = above.slice(h + 1);
  const below = bands.slice(c + 1);
  let f = below.findIndex(footerish);
  if (f < 0 && below.length > 0) f = below.length - 1;
  out.after = f < 0 ? [] : below.slice(0, f);
  out.footer = f < 0 ? [] : below.slice(f);
  return out;
}

function sidebarOf(page, band) {
  if (!band) return null;
  const r = rangesOf(page, 'sidebar').find((x) => within(x.parent, band));
  if (r) {
    const flow = r.parent.kids.filter((k) => !offscreen(k));
    return { node: flow.every((k) => r.boxes.includes(k)) ? r.parent : null, boxes: r.boxes, how: 'mark' };
  }
  const n = find(band, LANDMARK.sidebar) ?? find(band, (x) => named(x, 'sidebar'));
  return n ? { node: n, boxes: [n], how: 'other' } : null;
}

// ------------------------------------------------------------ the source written

function makeWriter(schema) {
  const fmt2 = createSourceFormat(schema);
  const comps = new Map(schema.components.map((c) => [c.name, c]));
  const order = (type, props) => {
    const ordered = {};
    for (const a of comps.get(type).attributes) if (props[a.name] !== undefined && props[a.name] !== null) ordered[a.name] = String(props[a.name]);
    return ordered;
  };
  const E = (type, props = {}, children = []) => {
    const node = { type, props: order(type, props) };
    if (['container', 'text', 'inline'].includes(comps.get(type).kind)) node.children = children;
    return node;
  };
  // One attribute set on a part made before, kept in the schema's order (as the parser writes them).
  E.set = (node, name, value) => {
    node.props = order(node.type, { ...node.props, [name]: value });
    return node;
  };
  const write = (children) => fmt2.serializeCanonical({ type: 'document', children });
  // The source, or the parser's refusal: what is given must read back as itself.
  const check = (src) => {
    try {
      const again = fmt2.serializeCanonical(fmt2.parse(src));
      return again === src ? null : { code: 'E_ROUND_TRIP', message: '読み直すと同じになりません' };
    } catch (e) {
      return { code: e.code ?? 'E_PARSE', message: e.message };
    }
  };
  return { E, write, check, kind: (type) => comps.get(type)?.kind ?? null };
}
const T = (value) => ({ type: 'text', value });
const C = (value) => ({ type: 'comment', value });

// ------------------------------------------------------------ the conversion

/**
 * The look of a classic theme from its export (wp-export-core.mjs's checkExport: { manifest, site,
 * menus, widgets, pages }; any may be null). opts: schema (schema.json), defaults (the default
 * theme), current (the theme screen's draft; defaults when left out), fonts (fonts.json's "fonts" or
 * null), date ("2026-12-11", for the comment at the head of each source).
 *
 * Returns { reference (the page whose header and footer were used), header, footer ({ source, sections }
 * or null), top ({ source, sections: [{ inside: 'inside' | 'outside' | 'mixed' }] } or null),
 * theme ({ theme, changes: [{ key, from, to, basis }], same, fonts, refusal }), images ([{ url, alt,
 * area, key, logo }]), report ([{ code, area, kind, title, why, next, keys, page, rect, count }]),
 * used, reported (box keys of front-1280 and of the reference page's header and footer, by page) }.
 */
export function inferClassicTheme(data, { schema, defaults, current = defaults, fonts = null, date = '' } = {}) {
  const input = isObject(data) ? data : {};
  const site = isObject(input.site) ? input.site : null;
  const menus = isObject(input.menus) ? input.menus : null;
  const widgets = isObject(input.widgets) ? input.widgets : null;
  const home = site?.home ?? input.manifest?.site?.url ?? null;
  const writer = makeWriter(schema);
  const { E } = writer;

  // ---- the report
  const lines = [];
  const used = new Map();
  const reportedKeys = new Map();
  const mark = (store, n) => {
    if (!store.has(n.page.name)) store.set(n.page.name, new Set());
    store.get(n.page.name).add(n.key);
  };
  const use = (n) => mark(used, n);
  const useAll = (n) => {
    for (const x of walk(n)) use(x);
  };
  const tell = (code, area, kind, title, why, next, nodes = [], pageName = null) => {
    const list = nodes.filter(Boolean);
    list.forEach((n) => mark(reportedKeys, n));
    lines.push({ code, area, kind, title, why, next, keys: list.map((n) => n.key), page: pageName ?? list[0]?.page.name ?? null, rect: list[0]?.rect ?? null });
  };

  // ---- the pages
  const pages = {};
  for (const [name, box] of Object.entries(isObject(input.pages) ? input.pages : {})) {
    if (box === null || box === undefined) continue;
    const [kind, width] = name.split('-');
    const problem = pageProblem(box, { page: kind, width: Number(width) });
    if (problem !== null) {
      tell('page-refused', 'page', 'skip', `${PAGE_WORDS[kind] ?? kind}（幅 ${width}px）の測った結果`, `内容が正しくないため使いませんでした（詳細: ${problem}）`, '移行用プラグインでもう一度エクスポートしてください。', [], name);
      continue;
    }
    pages[name] = loadPage(name, box);
  }
  for (const p of Object.values(pages)) {
    if (p.box.truncated === true) tell('truncated', 'page', 'skip', `${PAGE_WORDS[p.kind]}（幅 ${p.width}px）`, '要素が多すぎるため、ページの途中までしか測れていません', '測れなかった所は変換していません。元のページと比べてください。', [], p.name);
    if (p.broken.length > 0) tell('marks-broken', 'page', 'guess', `${PAGE_WORDS[p.kind]}（幅 ${p.width}px）の区画の印`, '始まりと終わりが対応していない印があったため、その印は使わずに推定しました', '', [], p.name);
  }
  const wide1280 = PART_PAGES.map((k) => pages[`${k}-1280`]).filter(Boolean);
  const regions = new Map(wide1280.map((p) => [p, regionsOf(p)]));

  // ---- the page whose header and footer are the parts: the one most pages share (§3.1)
  const sigOf = (p) => {
    const r = regions.get(p);
    return `${r.header.map(signature).join('+')}|${r.footer.map(signature).join('+')}`;
  };
  let ref = null;
  if (wide1280.length > 0) {
    const groups = new Map();
    for (const p of wide1280) groups.set(sigOf(p), [...(groups.get(sigOf(p)) ?? []), p]);
    const best = [...groups.values()].sort((a, b) => b.length - a.length || PART_PAGES.indexOf(a[0].kind) - PART_PAGES.indexOf(b[0].kind))[0];
    ref = best.find((p) => p.kind === 'front') ?? best[0];
    for (const p of wide1280) {
      if (best.includes(p)) continue;
      const r = regions.get(p);
      const rr = regions.get(ref);
      for (const area of ['header', 'footer']) {
        if (r[area].map(signature).join('+') === rr[area].map(signature).join('+')) continue;
        tell('part-differs', area, 'guess', `${PAGE_WORDS[p.kind]}の${AREA_WORDS[area]}`, `ほかのページの${AREA_WORDS[area]}と違います。共通パーツには${PAGE_WORDS[ref.kind]}の${AREA_WORDS[area]}を使いました`, '違いが必要なら、変換したあとにエディタで修正してください。', r[area].length > 0 ? r[area] : [], p.name);
      }
    }
  } else {
    tell('no-pages', 'page', 'skip', '測ったページ', '幅 1280px で測ったページが無いため、ヘッダー・フッター・トップページ・色とスタイルは変換していません', '移行用プラグインでもう一度エクスポートしてください。', [], null);
  }
  const narrowOf = (p) => (p ? pages[`${p.kind}-375`] ?? null : null);
  if (ref !== null && narrowOf(ref) === null) tell('no-narrow', 'page', 'guess', 'スマホ表示', 'スマホ表示（幅 375px）を測っていないため、メニューの開閉などはパソコンの表示から推定しました', '', [], ref.name);
  for (const p of [ref].filter(Boolean)) {
    if (!p.hasMarks) tell('no-marks', 'page', 'guess', '区画の印', '測ったページに区画の印が無かったため、ヘッダー・本文・サイドバー・フッターをページの構造から推定しました', '元のページと比べてください。', [], p.name);
  }

  // ---- the theme (§3.2), before the parts: their tokens are the theme's
  const themeOut = ref === null ? null : inferTheme(ref, pages, regions, { schema, defaults, current, fonts, tell });
  const theme = themeOut?.theme ?? plain(current ?? defaults);
  const spaceScale = Object.entries(theme.space ?? {}).map(([k, v]) => [k, lengthPx(v)]).filter(([, v]) => v !== null).sort((a, b) => a[1] - b[1]);
  const widthPx = (k) => lengthPx(theme.width?.[k]);
  const sizeScale = [['sm', lengthPx(theme.fontSize?.sm)], ['md', lengthPx(theme.fontSize?.md)], ['lg', lengthPx(theme.fontSize?.lg)], ['xl', XL_PX]].filter(([, v]) => v !== null).sort((a, b) => a[1] - b[1]);
  const roles = themeOut?.roles ?? {};

  const images = [];
  const spaceOf = (value, what, nodes, area) => {
    const t = nearestToken(value, spaceScale);
    if (t === null) return null;
    if (t.d > 1) tell('round-space', area, 'round', `${what} ${pxWords(value)} → ${SPACE_WORDS[t.name]}（${pxWords(t.px)}）`, 'WebGenEngine の余白・間隔は、テーマの段階から選びます', '', nodes);
    return t.name;
  };

  // ---- converting one area's boxes
  function converter(page, area, opts = {}) {
    const narrow = narrowOf(page);
    const inPart = area === 'header' || area === 'footer';
    const headings = [];
    const textRef = (n) => {
      // The words' colour of the section the box is in, as the theme gives it.
      for (let x = n; x; x = x.parent) if (x.band) return x.band.words;
      return roles.text;
    };

    function picture(img, link) {
      const raw = typeof img.attrs.src === 'string' ? img.attrs.src.trim() : '';
      let url = '';
      if (raw !== '' && !raw.toLowerCase().startsWith('data:')) {
        try {
          url = new URL(raw, page.box.url).href;
        } catch {
          url = raw;
        }
      }
      url = cleanWords(url);
      if (url.length > MAX_URL) url = `${url.slice(0, MAX_URL - 1)}…`;
      const alt = cleanWords(img.attrs.alt ?? '');
      const logo = rangesOf(page, 'logo').some((r) => inRange(img, r)) || img.cls.includes('custom-logo');
      images.push({ url, alt, area, key: img.key, logo });
      use(img);
      if (logo) tell('logo', area, 'guess', 'ロゴ', 'ロゴの画像は仮の写真にしました（画像のファイルはインポートしません）', 'ロゴの画像をアップロードして差し替えてください。', [img]);
      const said = url === '' ? '（アドレスなし）' : url.replace(/-->/g, '--%3E');
      const props = { src: PLACEHOLDER, alt };
      // A small picture (a logo, an icon) keeps its size; a wide one takes its column's.
      const container = [...ancestors(img)].find((a) => a.rect.w > img.rect.w + 1) ?? null;
      if (container && img.rect.w < inner(container).w * 0.5 && img.rect.w >= 1 && img.rect.h >= 1) {
        props.width = Math.round(img.rect.w);
        props.height = Math.round(img.rect.h);
      }
      if (link) {
        const t = linkTarget(link.attrs.href, home, page.box.url);
        if (t.href) props.href = t.href;
        use(link);
      }
      return [C(` WordPress の画像: ${said} `), E('Image', props)];
    }

    // Inline words of a box: its own words, then its inline children's (the measuring keeps a box's
    // own words apart from its children's, so their order is guessed: words first).
    function inlineOf(n, { links = true } = {}) {
      const out = [];
      const add = (part) => {
        if (part.type === 'text') {
          const last = out[out.length - 1];
          if (last?.type === 'text') {
            const a = last.value.codePointAt(last.value.length - 1);
            const b = part.value.codePointAt(0);
            last.value += wide(a) || wide(b) ? part.value : ` ${part.value}`;
            return;
          }
          if (last !== undefined) {
            const prev = flat(last);
            const a = prev.codePointAt(prev.length - 1);
            const b = part.value.codePointAt(0);
            if (!(wide(a) || wide(b))) part = T(` ${part.value}`);
          }
        } else if (out.length > 0) {
          const prev = flat(out[out.length - 1]);
          const next = flat(part);
          if (!(wide(prev.codePointAt(prev.length - 1)) || wide(next.codePointAt(0)))) {
            const last = out[out.length - 1];
            if (last.type === 'text') last.value += ' ';
            else out.push(T(' '));
          }
        }
        out.push(part);
      };
      use(n);
      if (n.text !== '') add(T(n.text));
      const kids = n.kids.filter((k) => !offscreen(k));
      if (n.text !== '' && kids.some((k) => textOf(k) !== '')) tell('words-order', area, 'guess', '文とリンクなどの並び順', '文と、その中のリンクや強調の並び順は測った結果に無いため、文を先にしました', '元のページと比べてください。', [n]);
      for (const k of kids) {
        if (k.tag === 'br') {
          use(k);
          if (out.length > 0) out.push(E('Br'));
          continue;
        }
        const inner2 = inlineOf(k, { links: links && k.tag !== 'a' });
        if (inner2.length === 0) continue;
        if (k.tag === 'a' && links) {
          const t = linkTarget(k.attrs.href, home, page.box.url);
          if (t.href) {
            add(E('Link', { href: t.href }, inner2));
            continue;
          }
          tell('link', area, 'skip', `リンク「${shown(textOf(k))}」`, `${t.refused}。リンクを解除して文字だけにしました`, '必要なら、エディタでリンクを設定してください。', [k]);
        } else if (['strong', 'b'].includes(k.tag)) {
          add(E('Strong', {}, inner2));
          continue;
        } else if (['em', 'i'].includes(k.tag)) {
          add(E('Em', {}, inner2));
          continue;
        } else if (k.tag === 'small') {
          add(E('Small', {}, inner2));
          continue;
        }
        for (const part of inner2) add(part);
      }
      while (out.length > 0 && out[out.length - 1].type !== 'text' && out[out.length - 1].type === 'Br') out.pop();
      return out;
    }
    const flat = (x) => (x.type === 'text' ? x.value : (x.children ?? []).map(flat).join(''));
    const inlineOnly = (n) => [...walk(n)].every((x) => x === n || (INLINE_TAGS.has(x.tag) && !buttonish(x) && !SHOWING.has(x.tag) && !['block', 'flex', 'grid', 'list-item', 'table'].includes(st(x, 'display'))));
    const buttonish = (n) => {
      if (n.tag !== 'a') return false;
      const g = ownGround(n);
      const padded = (px(st(n, 'paddingTop')) ?? 0) + (px(st(n, 'paddingLeft')) ?? 0) > 0;
      const framed = (px(st(n, 'borderTopWidth')) ?? 0) > 0;
      return padded && (g !== null || framed) && textOf(n) !== '';
    };

    // A text box's attributes: its size against the body's, a quiet grey, its alignment.
    function textProps(n) {
      const props = {};
      const size = px(st(n, 'fontSize'));
      if (size !== null) {
        const t = nearestToken(size, sizeScale);
        if (t && t.name !== 'md') props.size = t.name;
        if (t && t.d > 1) tell('round-size', area, 'round', `文字サイズ ${pxWords(size)} → ${TEXT_SIZE_WORDS[t.name]}（${pxWords(t.px)}）`, 'WebGenEngine の文字サイズは、テーマの段階から選びます', '', [n]);
      }
      const words = colorWords(n);
      const refWords = textRef(n);
      if (words && refWords && words !== refWords && chroma(words) <= 24) {
        const g = groundOf(n);
        if (ratio(words, g) < ratio(refWords, g)) props.tone = 'muted';
      }
      const ta = st(n, 'textAlign');
      if (ta === 'center') props.align = 'center';
      else if (['right', 'end'].includes(ta)) props.align = 'end';
      return props;
    }

    function textNode(n) {
      const kids = inlineOf(n);
      if (kids.length === 0) return null;
      const level = /^h([1-6])$/.exec(n.tag);
      if (level && !inPart) {
        // A heading's size is its level's (the theme's), so only where it stands is kept.
        const ta = st(n, 'textAlign');
        return E('Heading', { level: level[1], align: ta === 'center' ? 'center' : ['right', 'end'].includes(ta) ? 'end' : null }, kids);
      }
      if (level) headings.push(n);
      const props = textProps(n);
      return E('Text', props, level ? [E('Strong', {}, kids)] : kids);
    }

    function navNode(n, range) {
      const loc = range?.arg ?? null;
      // A menu by its location, or by its id ("#12") when it has none (a menu widget's).
      const location = (menus?.locations ?? []).find((l) => l.location === loc) ?? null;
      const menuId = location ? location.menu : /^#[0-9]+$/.test(loc ?? '') ? Number(loc.slice(1)) : null;
      const menu = menuId === null ? null : (menus?.menus ?? []).find((m) => m.id === menuId) ?? null;
      const links = [...walk(n)].filter((x) => x.tag === 'a' && !offscreen(x));
      const label = cleanWords(n.attrs['aria-label'] ?? '') || cleanWords(location?.label ?? '') || cleanWords(menu?.name ?? '') || (area === 'header' ? 'メインメニュー' : 'フッターのメニュー');
      const items = [];
      if (menu) {
        const top = (Array.isArray(menu.items) ? menu.items : []).filter((it) => it.parent === 0).sort((a, b) => a.order - b.order);
        const sub = (Array.isArray(menu.items) ? menu.items : []).filter((it) => it.parent !== 0);
        for (const it of top) {
          const words = cleanWords(it.title);
          const t = linkTarget(it.url, home, page.box.url);
          const seen = links.filter((a) => textOf(a) === words || linkTarget(a.attrs.href, home, page.box.url).href === t.href);
          seen.forEach(useAll);
          if (!t.href || words === '') {
            tell('menu-link', area, 'skip', `メニューの項目「${shown(words || '（名前なし）')}」`, `${t.refused ?? '名前がありません'}。この項目は追加していません`, '必要なら、エディタでメニューに追加してください。', seen);
            continue;
          }
          items.push([t.href, words]);
        }
        if (sub.length > 0) tell('menu-sub', area, 'skip', `メニューの 2 段目: ${sub.map((it) => `「${shown(cleanWords(it.title), 20)}」`).join('・')}`, 'WebGenEngine のメニューは 1 段です。2 段目の項目は追加していません', '1 段目に並べるか、ページの中のリンクにしてください。', [...walk(n)].filter((x) => x.tag === 'a' && sub.some((it) => cleanWords(it.title) === textOf(x))));
        const extra = links.filter((a) => !used.get(page.name)?.has(a.key) && !reportedKeys.get(page.name)?.has(a.key));
        if (extra.length > 0) tell('menu-extra', area, 'skip', `メニューの中のリンク: ${extra.map((a) => `「${shown(textOf(a), 20)}」`).join('・')}`, 'WordPress のメニューの項目ではないため（テーマが追加したもの）、追加していません', '必要なら、エディタでメニューに追加してください。', extra);
      } else {
        for (const a of links) {
          const words = textOf(a);
          const t = linkTarget(a.attrs.href, home, page.box.url);
          if (!t.href || words === '') {
            tell('menu-link', area, 'skip', `メニューの項目「${shown(words || '（名前なし）')}」`, `${t.refused ?? '名前がありません'}。この項目は追加していません`, '必要なら、エディタでメニューに追加してください。', [a]);
            continue;
          }
          useAll(a);
          items.push([t.href, words]);
        }
      }
      for (const x of walk(n)) if (!SHOWING.has(x.tag) && x.text === '') use(x);
      const seenHref = new Set();
      const kept = items.filter(([h]) => !seenHref.has(h) && seenHref.add(h));
      if (kept.length > MAX_NAV) tell('menu-many', area, 'skip', `メニューの項目 ${kept.length - MAX_NAV} 個`, `メニューの項目は ${MAX_NAV} 個までにしました`, '', [n]);
      if (kept.length === 0) return null;
      // Folding on a phone: the same box at 375px holds a button that opens it, or the menu is hidden.
      let fold = area === 'header' ? 'menu' : 'list';
      if (narrow !== null) {
        const there = narrow.byKey.get(n.key) ?? null;
        const ids = new Set([...walk(n)].map((x) => x.id).filter(Boolean));
        const toggle = [...narrow.byKey.values()].some((x) => (x.tag === 'button' || x.attrs.role === 'button') && typeof x.attrs['aria-controls'] === 'string' && (ids.has(x.attrs['aria-controls']) || (there && within(x, there))));
        fold = toggle ? 'menu' : there && [...walk(there)].some((x) => x.tag === 'a') ? 'list' : fold;
      } else if (opts.firstNav !== false) {
        tell('nav-narrow', area, 'guess', `メニュー「${shown(label, 20)}」のスマホ表示`, `スマホ表示を測っていないため、${fold === 'menu' ? 'ボタンで開閉するメニュー' : '縦に並ぶメニュー'}にしました`, '', [n]);
      }
      return E('Nav', { 'aria-label': label, narrow: fold, current: 'auto' }, kept.slice(0, MAX_NAV).map(([h, w]) => E('NavLink', { href: h }, [T(w)])));
    }

    // One box as blocks (comments and parts), or [] when it is left out (and said).
    function convert(n) {
      if (opts.skip?.has(n)) return [];
      if (offscreen(n)) {
        if ([...walk(n)].some(shows)) tell('hidden', area, 'skip', `画面に表示されない「${shown(textOf(n) || n.tag)}」`, '読み上げのためだけの文などは変換しません', '', [n]);
        return [];
      }
      if (slider(n)) {
        tell('slider', area, 'choose', 'スライダー', 'スライダーは移せません', '最初の画像を 1 枚の画像として置くこともできます。', [n]);
        return [];
      }
      const widget = rangesOf(page, 'widget').find((r) => r.boxes.includes(n));
      if (widget) {
        const w = (widgets?.areas ?? []).flatMap((a2) => a2.widgets ?? []).find((x) => x.id === widget.arg) ?? null;
        if (w && !PLAIN_WIDGETS.has(w.type)) {
          if (widget.boxes[0] !== n) return [];
          tell('widget', area, 'skip', `ウィジェット「${shown(cleanWords(w.name || w.type), 30)}」`, 'このウィジェットは移せません', WIDGET_NEXT[w.type] ?? '必要なら、文章やリンクで作成してください。', widget.boxes);
          return [];
        }
      }
      if (n.tag === 'form') {
        tell('form', area, 'skip', `フォーム${textOf(n) ? `「${shown(textOf(n))}」` : ''}`, '検索などのフォームは移せません', 'お問い合わせのフォームは、エディタのフォームの部品で作成してください。', [n]);
        return [];
      }
      if (['iframe', 'object', 'embed', 'video', 'audio', 'canvas'].includes(n.tag)) {
        tell('embed', area, 'skip', `埋め込み（${n.tag}）${n.attrs.src ? `: ${shown(cleanWords(n.attrs.src), 60)}` : ''}`, '埋め込みや動画は移せません', 'YouTube の動画や地図なら、エディタの埋め込みの部品で追加してください。', [n]);
        return [];
      }
      if (['svg', 'button', 'input', 'select', 'textarea'].includes(n.tag)) {
        tell('control', area, 'skip', `${n.tag === 'svg' ? 'アイコン' : 'ボタン・入力欄'}${textOf(n) ? `「${shown(textOf(n))}」` : ''}`, 'スクリプトで動くボタンやアイコンの図は移せません', '', [n]);
        return [];
      }
      if (!n.band && !['none', ''].includes(st(n, 'backgroundImage'))) {
        tell('bg-image', area, 'skip', '背景の画像', '背景の画像は移せません', '必要なら、画像の部品で追加してください。', [n]);
      }
      if (n.tag === 'img') return picture(n, n.parent?.tag === 'a' ? n.parent : null);
      const menu = page.ranges.find((r) => r.name === 'menu' && r.boxes[0] === n);
      if (menu) {
        const nav = navNode(n, menu);
        return nav ? [nav] : [];
      }
      if (page.ranges.some((r) => r.name === 'menu' && r.boxes.includes(n))) return [];
      if (n.tag === 'nav' || n.attrs.role === 'navigation') {
        const inside = page.ranges.find((r) => r.name === 'menu' && within(r.parent, n));
        const nav = navNode(n, inside ?? null);
        return nav ? [nav] : [];
      }
      if (n.tag === 'a' && !buttonish(n) && textOf(n) === '' && n.kids.length === 1 && n.kids[0].tag === 'img') {
        use(n);
        return picture(n.kids[0], n);
      }
      if (buttonish(n)) {
        const t = linkTarget(n.attrs.href, home, page.box.url);
        const words = textOf(n);
        useAll(n);
        if (!t.href) {
          tell('link', area, 'skip', `ボタン「${shown(words)}」`, `${t.refused}。文字だけにしました`, '必要なら、エディタでリンク先を設定してください。', [n]);
          return [E('Text', {}, [T(words)])];
        }
        const g = ownGround(n);
        const props = { href: t.href };
        if (g === null || g !== roles.primary) props.variant = 'secondary';
        return [E('Button', props, [T(words)])];
      }
      if (/^h[1-6]$/.test(n.tag) || (n.kids.length === 0 && n.text !== '') || (n.text !== '' && inlineOnly(n)) || (n.kids.length > 0 && inlineOnly(n) && textOf(n) !== '')) {
        const node = textNode(n);
        return node ? [node] : [];
      }
      if (['ul', 'ol'].includes(n.tag)) {
        const lis = n.kids.filter((k) => !offscreen(k));
        if (lis.length > 0 && lis.every((li) => li.tag === 'li' && inlineOnly(li))) {
          use(n);
          const items = lis.map((li) => inlineOf(li)).filter((k) => k.length > 0).map((k) => E('ListItem', {}, k));
          return items.length > 0 ? [E('List', n.tag === 'ol' ? { ordered: 'true' } : {}, items)] : [];
        }
      }
      use(n);
      const laid = layout(n);
      if (n.text === '') return laid;
      // A box's own words beside its boxes: their order is not measured, so the words go first.
      tell('words-order', area, 'guess', '文とほかの部品の並び順', '文と、同じ所にあるほかの部品の並び順は測った結果に無いため、文を先にしました', '元のページと比べてください。', [n]);
      return [E('Text', textProps(n), [T(n.text)]), ...laid];
    }

    const card = (n) => {
      if (n.band) return false;
      const g = ownGround(n);
      if (g === null || g === groundOf(n.parent ?? n)) return false;
      return (px(st(n, 'borderRadius')) ?? 0) > 0 || st(n, 'boxShadow') !== 'none' || (px(st(n, 'borderTopWidth')) ?? 0) > 0;
    };
    const textual = (node) => node && ['Text', 'Heading'].includes(node.type);
    const main = (out) => out.filter((x) => x.type !== 'comment').at(-1) ?? null;

    // Where an item stands across its parent (align.md §4.1: edges, then the centre).
    function across(r, box) {
      const left = r.x - box.x;
      const right = box.x + box.w - (r.x + r.w);
      const off = r.x + r.w / 2 - (box.x + box.w / 2);
      if (Math.abs(left) <= RULES.edge && Math.abs(right) <= RULES.edge) return { at: 'full', off: 0 };
      if (Math.abs(left) <= RULES.edge) return { at: 'start', off: left };
      if (Math.abs(right) <= RULES.edge) return { at: 'end', off: right };
      if (Math.abs(off) <= RULES.center) return { at: 'center', off };
      return { at: 'unknown', off, left, right };
    }

    function stackOf(children, props) {
      if (children.length === 1 && Object.keys(props).length === 0) return children[0];
      return E('Stack', props, children);
    }

    // A vertical run of items: groups by gaps, each item placed across the box.
    function vertical(items, box, node, extra = {}) {
      const gaps = items.slice(1).map((it, i) => Math.max(0, it.rect.y - (items[i].rect.y + items[i].rect.h)));
      const grouping = groupGaps(gaps);
      if (grouping.parts.some((p) => typeof p !== 'number')) {
        tell('gap-split', area, 'guess', `間隔 ${gaps.map(pxWords).join('・')}`, '間隔が揃っていないため（差が 25% を超えるため）、グループを分けました', '', [node]);
      }
      // Each item's place across the box. Words as wide as the box stand where their alignment puts
      // them; a group made only to place one part stands where it places it; a menu as wide as the
      // box stands where its links are.
      const placed = items.map((it) => {
        const where = across(it.rect, box);
        const m = main(it.out);
        if (where.at === 'full' && textual(m)) return { ...it, where: { at: m.props.align ?? 'full', off: 0, text: true } };
        if (where.at === 'full' && m?.type === 'Stack' && Object.keys(m.props).join() === 'align' && it.out.length === 1) return { ...it, where: { at: m.props.align, off: 0, wrapped: m } };
        if (where.at === 'full' && m?.type === 'Nav') {
          const links = [...walk(it.n)].filter((x) => x.tag === 'a' && !offscreen(x));
          if (links.length > 0) {
            const w = across(union(links.map((a) => a.rect)), inner(it.n));
            if (w.at === 'center' || w.at === 'end') return { ...it, where: { ...w, n: it.n } };
            if (w.at === 'unknown') {
              const flex = links[0].parent?.parent ?? null;
              const hint = flex ? st(flex, 'justifyContent') : '';
              const css = hint === 'center' ? 'center' : ['flex-end', 'end', 'right'].includes(hint) ? 'end' : null;
              tell('choose-align', area, css ? 'guess' : 'choose', `メニュー「${shown(textOf(it.n), 30)}」の位置`, `左から ${pxWords(w.left)}・右から ${pxWords(w.right)} で、位置から決められません。${css ? `元のテーマの指定に合わせて${css === 'center' ? '中央' : '右'}揃えにしました` : '左揃えにしました'}`, '左揃え・中央揃え・右揃えから選択してください。', [it.n]);
              if (css) return { ...it, where: { at: css, off: 0 } };
            }
          }
        }
        return { ...it, where };
      });
      for (const it of placed) {
        if (it.where.at === 'center' && Math.abs(it.where.off) >= 1 && !it.where.text) tell('center', area, 'guess', `中央から ${pxWords(Math.abs(it.where.off))} → 中央揃え`, `中央から ${RULES.center}px 以内のため、中央揃えにしました`, '', [it.n]);
        if (it.where.at === 'unknown') tell('choose-align', area, 'choose', `「${shown(textOf(it.n) || it.n.tag)}」の位置`, `左から ${pxWords(it.where.left)}・右から ${pxWords(it.where.right)} で、左・中央・右のどれとも決められません。左揃えにしました`, '左揃え・中央揃え・右揃えから選択してください。', [it.n]);
      }
      // All centred, and not only words: the group centres them.
      const allCentre = placed.every((it) => it.where.at === 'center') && placed.some((it) => !it.where.text);
      const build = (group, isTop) => {
        const kids = [];
        for (const p of group.parts) {
          if (typeof p !== 'number') {
            kids.push(build(p, false));
            continue;
          }
          const it = placed[p];
          let out = it.out;
          const m = main(out);
          if (allCentre) {
            if (it.where.wrapped) out = it.where.wrapped.children;
          } else if ((it.where.at === 'center' || it.where.at === 'end') && !it.where.wrapped && !it.where.text) {
            if (textual(m)) E.set(m, 'align', it.where.at);
            else out = [E('Stack', { align: it.where.at }, out)];
          }
          kids.push(...out);
        }
        const props = { ...(isTop ? extra : {}) };
        if (allCentre) props.align = 'center';
        const gap = group.gap === null ? null : spaceOf(group.gap, '間隔', [node], area);
        if (gap !== null && gap !== 'md') props.gap = gap;
        if (!isTop || kids.filter((k) => k.type !== 'comment').length > 1 || Object.keys(props).length > 0) return E('Stack', props, kids);
        return kids;
      };
      return [build(grouping, true)].flat();
    }

    function horizontal(items, box, node, extra = {}) {
      const sorted = [...items].sort((a, b) => a.rect.x - b.rect.x);
      const all = union(sorted.map((i) => i.rect));
      const left = Math.abs(all.x - box.x) <= RULES.edge;
      const right = Math.abs(box.x + box.w - (all.x + all.w)) <= RULES.edge;
      const off = all.x + all.w / 2 - (box.x + box.w / 2);
      const props = { direction: 'horizontal', ...extra };
      let between = false;
      if (left && right) {
        props.justify = 'between';
        between = true;
      } else if (left) {
        // the start: nothing to say
      } else if (right) props.justify = 'end';
      else if (Math.abs(off) <= RULES.center) props.justify = 'center';
      else {
        const hint = st(node, 'justifyContent');
        const css = hint === 'center' ? 'center' : ['flex-end', 'end', 'right'].includes(hint) ? 'end' : null;
        if (css) props.justify = css;
        tell('choose-align', area, 'choose', `横並びの「${shown(textOf(node))}」の位置`, `左から ${pxWords(all.x - box.x)}・右から ${pxWords(box.x + box.w - all.x - all.w)} で、位置から決められません。${css ? '元のテーマの指定に合わせました' : '左揃えにしました'}`, '左揃え・中央揃え・右揃えから選択してください。', [node]);
      }
      // Across the row: centres, tops or bottoms in line.
      const tops = sorted.map((i) => i.rect.y);
      const bottoms = sorted.map((i) => i.rect.y + i.rect.h);
      const centres = sorted.map((i) => i.rect.y + i.rect.h / 2);
      const inLine = (list) => Math.max(...list) - Math.min(...list) <= RULES.edge;
      if (!(inLine(tops) && inLine(bottoms))) {
        if (inLine(centres)) props.align = 'center';
        else if (inLine(tops)) props.align = 'start';
        else if (inLine(bottoms)) props.align = 'end';
      }
      if (!between) {
        const gaps = sorted.slice(1).map((it, i) => Math.max(0, it.rect.x - (sorted[i].rect.x + sorted[i].rect.w)));
        const g = groupGaps(gaps);
        if (g.parts.some((p) => typeof p !== 'number')) tell('gap-uneven', area, 'guess', `横の間隔 ${gaps.map(pxWords).join('・')}`, '間隔が揃っていないため、中央値に近い間隔にしました', '', [node]);
        const gap = spaceOf(median(gaps), '横の間隔', [node], area);
        if (gap !== null && gap !== 'md') props.gap = gap;
      }
      return [E('Stack', props, sorted.flatMap((i) => i.out))];
    }

    function gridOf(items, columns, node, extra = {}) {
      const sorted = [...items].sort((a, b) => a.rect.y - b.rect.y || a.rect.x - b.rect.x);
      const rows = rowsOf(sorted);
      const colGaps = rows.flatMap((row) => row.slice(1).map((it, i) => Math.max(0, it.rect.x - (row[i].rect.x + row[i].rect.w))));
      const rowGaps = rows.slice(1).map((row, i) => Math.max(0, Math.min(...row.map((it) => it.rect.y)) - Math.max(...rows[i].map((it) => it.rect.y + it.rect.h))));
      const props = { columns: Math.min(6, columns) };
      if (columns > 6) tell('grid-many', area, 'skip', `${columns} 列の並び`, 'グリッドは 6 列までです。6 列にしました', '', [node]);
      const gaps = colGaps.length > 0 ? colGaps : rowGaps;
      // The theme's own gap when it says one (cells left out leave wider gaps between those kept).
      const css = ['grid', 'inline-grid', 'flex'].includes(st(node, 'display')) ? px(st(node, 'columnGap')) : null;
      if (gaps.length > 0 || css) {
        const g = groupGaps(gaps);
        if (css === null && g.parts.some((p) => typeof p !== 'number')) tell('gap-uneven', area, 'guess', `間隔 ${gaps.map(pxWords).join('・')}`, '間隔が揃っていないため、中央値に近い間隔にしました', '', [node]);
        const gap = spaceOf(css ?? median(gaps), '間隔', [node], area);
        if (gap !== null && gap !== 'md') props.gap = gap;
      }
      // On a phone WGE's grid is one column: said when the theme kept more.
      const there = narrow?.byKey.get(node.key);
      if (there) {
        const kids = there.kids.filter((k) => !offscreen(k));
        if (rowsOf(kids.map((k) => ({ n: k, rect: k.rect }))).some((row) => row.length > 1)) {
          tell('grid-narrow', area, 'guess', `${columns} 列の並びのスマホ表示`, 'スマホ表示でも横に並んでいましたが、WebGenEngine のグリッドはスマホ表示で 1 列になります', '', [node]);
        }
      }
      const cells = sorted.map((it) => (it.out.length === 1 ? it.out[0] : E('Stack', {}, it.out)));
      const grid = E('Grid', props, cells);
      return Object.keys(extra).length > 0 ? [E('Stack', extra, [grid])] : [grid];
    }

    function rowsOf(items) {
      const sorted = [...items].sort((a, b) => a.rect.y - b.rect.y || a.rect.x - b.rect.x);
      const rows = [];
      for (const it of sorted) {
        const row = rows[rows.length - 1];
        if (row) {
          const top = Math.min(...row.map((x) => x.rect.y));
          const bottom = Math.max(...row.map((x) => x.rect.y + x.rect.h));
          if (Math.min(bottom, it.rect.y + it.rect.h) - Math.max(top, it.rect.y) > 1) {
            row.push(it);
            continue;
          }
        }
        rows.push([it]);
      }
      return rows.map((row) => row.sort((a, b) => a.rect.x - b.rect.x));
    }

    const tracksOf = (n) => {
      if (!['grid', 'inline-grid'].includes(st(n, 'display'))) return 0;
      const t = st(n, 'gridTemplateColumns');
      if (t === 'none' || t === '') return 0;
      return t.replace(/\([^)]*\)/g, '').trim().split(/\s+/).length;
    };

    // A box's children laid out: rows, columns, groups (§2.4 2–3). Returns blocks.
    function layout(n, box = inner(n)) {
      const items = n.kids.map((k) => ({ n: k, rect: k.rect, out: convert(k) })).filter((it) => it.out.length > 0);
      const extra = {};
      if (card(n)) {
        extra.surface = 'card';
        tell('card-look', area, 'guess', 'カードの見た目', `背景色（${ownGround(n)}）・角の丸み・影・内側の余白は、WebGenEngine のカードの形になります`, '', [n]);
      } else if (ownGround(n) !== null && ownGround(n) !== groundOf(n.parent ?? n) && !n.band) {
        tell('bg-box', area, 'skip', `背景色（${ownGround(n)}）`, 'セクションの中のグループやカードには、この背景色を付けられません', '', [n]);
      }
      if (items.length === 0) return [];
      const tracks = tracksOf(n);
      if (tracks >= 2 && items.length >= 2) return gridOf(items, tracks, n, extra);
      const rows = rowsOf(items);
      if (rows.length === 1 && items.length === 1) {
        if (Object.keys(extra).length > 0) return [E('Stack', extra, items[0].out)];
        return vertical(items, box, n);
      }
      if (rows.length === 1) {
        const row = rows[0];
        const same = row.length >= 3 && row.every((it) => shapeOf(it.n) === shapeOf(row[0].n) && Math.abs(it.rect.w - row[0].rect.w) <= RULES.edge);
        if (same) return gridOf(row, row.length, n, extra);
        return horizontal(row, box, n, extra);
      }
      const n0 = rows[0].length;
      if (n0 >= 2 && rows.every((row) => row.length === n0) && rows.every((row) => row.every((it, i) => Math.abs(it.rect.x - rows[0][i].rect.x) <= RULES.edge))) {
        return gridOf(rows.flat(), n0, n, extra);
      }
      const runs = rows.map((row) => {
        if (row.length === 1) return row[0];
        const out = horizontal(row, box, { ...n, kids: row.map((it) => it.n), b: { s: {} }, rect: union(row.map((it) => it.rect)) });
        return { n: row[0].n, rect: union(row.map((it) => it.rect)), out };
      });
      return vertical(runs, box, n, extra);
    }

    return { convert, layout, headings, skip: opts.skip ?? null };
  }

  // The link that skips to the body: off the screen, to an anchor, before the body and the footer.
  function skipLinkOf(page, r) {
    return [...walk(page.root)].find((n) => n.tag === 'a' && offscreen(n) && String(n.attrs.href ?? '').startsWith('#') && n.text !== ''
      && !r.footer.some((f) => within(n, f)) && !(r.content && within(n, r.content))) ?? null;
  }

  // The room between each band and the one above it (a margin that is neither one's padding).
  function gapsAbove(bands) {
    bands.forEach((b, i) => {
      const p = i > 0 ? bands[i - 1] : null;
      b.gapAbove = p ? Math.max(0, b.rect.y - (p.rect.y + p.rect.h)) : 0;
    });
  }

  // A box that only holds other boxes: no words of its own, not a run of words, a menu, a list,
  // a link, a form, a slider, a picture or a box the plugin marked as a part.
  function plainBox(k) {
    return k.text === '' && k.kids.some((x) => !INLINE_TAGS.has(x.tag)) && !['nav', 'ul', 'ol', 'a', 'form', 'img', 'p'].includes(k.tag) && !/^h[1-6]$/.test(k.tag)
      && k.attrs.role !== 'navigation' && !slider(k) && !k.page.ranges.some((r) => r.boxes.includes(k) && r.name !== 'content');
  }

  // ---- a band as a section (§2.4 7)
  function sectionOf(band, conv, area, column = null) {
    const page = band.page;
    const props = {};
    const where = area === 'top' ? 'セクション' : AREA_WORDS[area];
    const g = ownGround(band);
    const pageGround = roles.background;
    band.band = { words: colorWords(band) };
    if (g !== null && g !== pageGround) {
      let bg;
      if (roles.primary && g === roles.primary) bg = 'primary';
      else if (ratio(g, pageGround) >= 3) bg = 'inverse';
      else bg = 'subtle';
      props.background = bg;
      const role = { primary: 'primary', inverse: 'inverse', subtle: 'subtle' }[bg];
      if (roles[role] && roles[role] !== g) tell('bg-differs', area, 'guess', `${where}の背景色（${g}）`, `テーマの${bg === 'subtle' ? '薄い色' : bg === 'inverse' ? '濃い色' : 'メインカラー'}（${roles[role]}）と違うため、その色になります`, '', [band]);
    }
    if (st(band, 'backgroundImage') !== 'none' && st(band, 'backgroundImage') !== '') tell('bg-image', area, 'skip', `${where}の背景の画像`, '背景の画像は移せません', '必要なら、画像の部品で追加してください。', [band]);
    // The room above and below: its own padding, else the gap to the band above.
    const top = px(st(band, 'paddingTop')) ?? 0;
    const bottom = px(st(band, 'paddingBottom')) ?? 0;
    let room = top;
    if (room === 0) {
      // No padding of its own: the room up to its first words or picture, and the gap above it.
      const shown2 = [...walk(band)].filter((x) => shows(x) && !offscreen(x) && !conv.skip?.has(x));
      const first = shown2.length > 0 ? Math.min(...shown2.map((x) => x.rect.y)) : band.rect.y;
      room = Math.max(0, first - band.rect.y) + (band.gapAbove ?? 0);
    }
    if (top > 0 && bottom > 0 && Math.abs(top - bottom) > RULES.spread * Math.max(top, bottom)) {
      tell('padding-uneven', area, 'round', `${where}の上下の余白 ${pxWords(top)}・${pxWords(bottom)}`, 'セクションの上下の余白は 1 つの値のため、上の余白に合わせました', '', [band]);
    }
    const pad = nearestToken(room, spaceScale);
    if (pad !== null) {
      if (pad.d > 1) tell('round-space', area, 'round', `${where}の上下の余白 ${pxWords(room)} → ${SPACE_WORDS[pad.name]}（${pxWords(pad.px)}）`, 'WebGenEngine の余白は、テーマの段階から選びます', '', [band]);
      if (pad.name !== 'lg') props.padding = pad.name;
    }
    // The column: the band's own children when they stand evenly in it, else its inside.
    let inside = column;
    let node = band;
    for (let i = 0; i < 8 && inside === null && plainBox(band); i++) {
      const flow = node.kids.filter((k) => !offscreen(k) && !conv.skip?.has(k));
      // Only a box that merely wraps others: not one with words of its own, a run of words, a
      // menu, a slider, a marked part or one standing out.
      const wraps = (k) => ownGround(k) === null && plainBox(k);
      if (flow.length === 1 && wraps(flow[0])) {
        node = flow[0];
        continue;
      }
      if (flow.length === 0) break;
      const u = union(flow.map((k) => k.rect));
      const b = inner(node);
      inside = Math.abs((u.x - b.x) - (b.x + b.w - u.x - u.w)) <= RULES.center ? u : b;
    }
    if (inside === null) inside = inner(band);
    const widthPxNow = inside.w;
    if (widthPxNow >= page.viewport - 2 * RULES.edge) props.width = 'full';
    else {
      const scale = ['narrow', 'normal', 'wide'].map((k) => [k, widthPx(k)]).filter(([, v]) => v !== null).sort((a, b) => a[1] - b[1]);
      const t = nearestToken(widthPxNow, scale);
      if (t) {
        if (t.name !== 'normal') props.width = t.name;
        if (t.d > RULES.edge) tell('round-width', area, 'round', `${where}の幅 ${pxWords(widthPxNow)} → ${WIDTH_WORDS[t.name]}（${pxWords(t.px)}）`, 'WebGenEngine のセクションの幅は、テーマの段階から選びます', '', [band]);
      }
    }
    let blocks;
    if (plainBox(band)) {
      mark(used, band);
      for (let x = band; x !== node; x = x.kids.find((k) => within(node, k))) mark(used, x);
      blocks = conv.layout(node, inside);
    } else blocks = conv.convert(band);
    return blocks.length > 0 ? E('Section', props, blocks) : null;
  }

  // ---- a part (header or footer) or the top: its blocks written and read again
  const head = C(` WordPress のテーマ（従来型）から変換（試験提供）${/^\d{4}-\d{2}-\d{2}$/.test(date) ? `・${date}` : ''} `);
  function finish(area, blocks, sections = null, page = null, before = null) {
    if (blocks.length === 0) return null;
    const src = writer.write([head, ...blocks]);
    const problem = writer.check(src);
    if (problem) {
      const added = page && before ? [...(used.get(page.name) ?? [])].filter((k) => !before.has(k)) : [];
      added.forEach((k) => used.get(page.name).delete(k));
      tell('source', area, 'skip', AREA_WORDS[area], `ソースを作成できませんでした（詳細: ${problem.code}）`, '元のページを見ながら、エディタで作成してください。', added.map((k) => page.byKey.get(k)));
      return null;
    }
    return sections === null ? { source: src } : { source: src, sections };
  }

  let header = null;
  let footer = null;
  let top = null;
  if (ref !== null) {
    const r = regions.get(ref);
    gapsAbove(r.bands);
    // The header: a skip link first (the theme's words, else WGE's), then its bands.
    if (r.header.length > 0) {
      const before = new Set(used.get(ref.name) ?? []);
      const conv = converter(ref, 'header');
      const skipLink = skipLinkOf(ref, r);
      if (skipLink) use(skipLink);
      const blocks = [E('SkipLink', {}, [T(skipLink ? skipLink.text : '本文へ移動')])];
      for (const b of r.header) {
        const s = sectionOf(b, conv, 'header');
        if (s) blocks.push(s);
      }
      if (conv.headings.length > 0) tell('heading-in-part', 'header', 'guess', `見出し: ${conv.headings.map((h) => `「${shown(textOf(h), 20)}」`).join('・')}`, '共通パーツの見出しはページの見出しの順を崩すため、太字の文章にしました', '', conv.headings);
      header = finish('header', blocks, null, ref, before);
    } else if (ref) tell('no-header', 'header', 'skip', 'ヘッダー', 'ヘッダーが見つからなかったため、作成していません', 'エディタでヘッダーを作成してください。', []);
    if (r.footer.length > 0) {
      const before = new Set(used.get(ref.name) ?? []);
      const conv = converter(ref, 'footer');
      const blocks = [];
      for (const b of r.footer) {
        const s = sectionOf(b, conv, 'footer');
        if (s) blocks.push(s);
      }
      if (conv.headings.length > 0) tell('heading-in-part', 'footer', 'guess', `見出し: ${conv.headings.map((h) => `「${shown(textOf(h), 20)}」`).join('・')}`, '共通パーツの見出しはページの見出しの順を崩すため、太字の文章にしました', '', conv.headings);
      footer = finish('footer', blocks, null, ref, before);
    } else tell('no-footer', 'footer', 'skip', 'フッター', 'フッターが見つからなかったため、作成していません', 'エディタでフッターを作成してください。', []);
  }

  // ---- the top page's body (§3.1): measured, both the theme's sections and the page's words
  const front = pages['front-1280'] ?? null;
  if (site?.front?.show === 'posts') {
    tell('front-posts', 'top', 'skip', 'トップページ', 'WordPress のトップページは記事一覧の表示のため、本文は作成していません', '記事一覧のレイアウトは、レイアウトの機能が入ってから変換します。', front ? regionsOf(front).bands.filter((b) => !regions.get(front)?.header.includes(b) && !regions.get(front)?.footer.includes(b)) : []);
  } else if (front === null) {
    if (ref !== null) tell('no-front', 'top', 'skip', 'トップページ', 'トップページを測っていないため、本文は作成していません', '', [], null);
  } else {
    const r = regions.get(front);
    if (front !== ref) {
      // Its header and footer are covered by the reference page's (said above when they differ).
      const skipLink = skipLinkOf(front, r);
      if (skipLink) use(skipLink);
      for (const b of [...r.header, ...r.footer]) if (!reportedKeys.get(front.name)?.has(b.key)) tell('part-same', 'page', 'guess', `${PAGE_WORDS[front.kind]}の${r.header.includes(b) ? 'ヘッダー' : 'フッター'}`, `${PAGE_WORDS[ref.kind]}と同じ内容のため、そちらから変換しました`, '', [b]);
    }
    const middle = [...r.before, r.content, ...r.after].filter(Boolean);
    const sidebar = middle.map((b) => sidebarOf(front, b)).find(Boolean) ?? null;
    const skip = new Set();
    if (sidebar) {
      const nodes = sidebar.node ? [sidebar.node] : sidebar.boxes;
      nodes.forEach((n) => skip.add(n));
      const names = rangesOf(front, 'widget').filter((w) => nodes.some((n) => within(w.parent, n) || w.boxes.some((b) => within(b, n)))).map((w) => (widgets?.areas ?? []).flatMap((a) => a.widgets ?? []).find((x) => x.id === w.arg)).filter(Boolean).map((w) => `「${shown(cleanWords(w.name), 20)}」`);
      tell('sidebar', 'top', 'skip', `サイドバー${names.length > 0 ? `（ウィジェット: ${names.join('・')}）` : ''}`, 'サイドバーは、トップページの本文には入れていません', 'サイドバーは、レイアウトの機能が入ってから変換します。', nodes);
    }
    const topBefore = new Set(used.get(front.name) ?? []);
    const conv = converter(front, 'top', { skip });
    const contentRange = rangesOf(front, 'content')[0] ?? null;
    const blocks = [];
    const sections = [];
    // A body made of sections as wide as the page is that many sections (a hero, an intro, cards).
    const split = middle.flatMap((b) => {
      const flow = b.kids.filter((k) => !offscreen(k) && !skip.has(k));
      const stacked = flow.every((k, i) => i === 0 || k.rect.y >= flow[i - 1].rect.y + flow[i - 1].rect.h - 1);
      return flow.length >= 2 && stacked && flow.every((k) => k.rect.w >= front.viewport - 2 * RULES.edge) ? flow : [b];
    });
    gapsAbove([...r.header, ...split, ...r.footer]);
    for (const b of split) {
      const before = new Set(used.get(front.name) ?? []);
      const s = sectionOf(b, conv, 'top');
      if (!s) continue;
      blocks.push(s);
      const added = [...(used.get(front.name) ?? [])].filter((k) => !before.has(k)).map((k) => front.byKey.get(k)).filter((n) => shows(n));
      const ins = contentRange ? added.filter((n) => inRange(n, contentRange)).length : 0;
      sections.push({ inside: ins === 0 ? 'outside' : ins === added.length ? 'inside' : 'mixed' });
    }
    top = finish('top', blocks, sections, front, topBefore);
    if (blocks.length === 0) tell('no-top', 'top', 'skip', 'トップページの本文', '本文の区画が見つからなかったため、作成していません', '', []);
  }

  // ---- anything left: said, so nothing is dropped unsaid
  const coverPages = [...new Set([front, ref].filter(Boolean))];
  for (const p of coverPages) {
    for (const n of uncoveredIn(p, used, reportedKeys, p === front ? null : regions.get(p))) {
      tell('unhandled', 'page', 'skip', `「${shown(textOf(n) || n.tag)}」`, '変換できませんでした', '元のページと比べて、必要ならエディタで作成してください。', [n]);
    }
  }

  // ---- the report: the same line said once, with where (§3.4)
  const grouped = [];
  const at = new Map();
  for (const l of lines) {
    const k = JSON.stringify([l.code, l.area, l.kind, l.title, l.why, l.next]);
    if (at.has(k)) {
      const g = at.get(k);
      g.keys.push(...l.keys.filter((x) => !g.keys.includes(x)));
      g.count += 1;
      continue;
    }
    const g = { ...l, keys: [...l.keys], count: 1 };
    at.set(k, g);
    grouped.push(g);
  }
  const keysOf = (store) => Object.fromEntries([...store].map(([p, s]) => [p, [...s]]));
  return {
    reference: ref?.name ?? null,
    header,
    footer,
    top,
    theme: themeOut === null ? null : { theme: themeOut.theme, changes: themeOut.changes, same: themeOut.same, fonts: themeOut.fonts, refusal: themeOut.refusal },
    images,
    report: grouped,
    used: keysOf(used),
    reported: keysOf(reportedKeys),
  };
}

// The boxes showing words or pictures that nothing used or reported (a report covers what is below it).
function uncoveredIn(page, used, reported, onlyParts = null) {
  const u = used.get(page.name) ?? new Set();
  const r = reported.get(page.name) ?? new Set();
  const roots = onlyParts ? [...onlyParts.header, ...onlyParts.footer] : [page.root];
  const out = [];
  const visit = (n) => {
    if (r.has(n.key)) return;
    if (shows(n) && !u.has(n.key)) out.push(n);
    n.kids.forEach(visit);
  };
  roots.forEach(visit);
  return out;
}

/**
 * The boxes of the measured top page (front-1280), and of the reference page's header and footer,
 * that show words or a picture and were neither used nor reported (§3.4): [{ page, key }]. Empty
 * when the conversion covered everything.
 */
export function uncovered(data, result) {
  const out = [];
  const pagesIn = isObject(data?.pages) ? data.pages : {};
  const toSets = (o) => new Map(Object.entries(o ?? {}).map(([p, keys]) => [p, new Set(keys)]));
  const used = toSets(result.used);
  const reported = toSets(result.reported);
  for (const name of new Set(['front-1280', result.reference].filter(Boolean))) {
    const [kind, width] = name.split('-');
    if (!pagesIn[name] || pageProblem(pagesIn[name], { page: kind, width: Number(width) }) !== null) continue;
    const page = loadPage(name, pagesIn[name]);
    const only = name === 'front-1280' ? null : regionsOf(page);
    for (const n of uncoveredIn(page, used, reported, only)) out.push({ page: name, key: n.key, words: textOf(n) });
  }
  return out;
}

// ------------------------------------------------------------ the theme (§3.2)

function inferTheme(ref, pages, regions, { schema, defaults, current, fonts, tell }) {
  const sets = [];
  const put = (key, value, basis) => sets.push({ key, value, basis });
  const body = ref.root;
  const r = regions.get(ref);
  const roles = {};
  const wide = Object.values(pages).filter((p) => p.width === 1280);
  const ordered = [ref, ...wide.filter((p) => p !== ref)];

  // The page's ground and words.
  const bg = ownGround(body) ?? '#ffffff';
  roles.background = bg;
  put('color.background', bg, ownGround(body) ? '元のページの背景色' : 'ページの背景色の指定が無いため白');
  const words = colorWords(body);
  if (words) {
    roles.text = words;
    put('color.text', words, '元のページの文字色');
  }
  // The main colour: the first button's ground, else the links' colour in the body.
  let button = null;
  for (const p of ordered) {
    button = [...walk(p.root)].find((n) => {
      if (n.tag !== 'a' || offscreen(n) || ownGround(n) === null) return false;
      return (px(st(n, 'paddingTop')) ?? 0) + (px(st(n, 'paddingLeft')) ?? 0) > 0 && textOf(n) !== '';
    }) ?? null;
    if (button) break;
  }
  if (button) {
    roles.primary = ownGround(button);
    put('color.primary', roles.primary, `ボタン「${shown(textOf(button), 20)}」の背景色`);
    const on = colorWords(button);
    if (on) put('color.on-primary', on, `ボタン「${shown(textOf(button), 20)}」の文字色`);
  } else {
    const counts = new Map();
    for (const p of ordered) {
      const rr = regions.get(p);
      if (!rr?.content) continue;
      for (const n of walk(rr.content)) {
        if (n.tag !== 'a' || offscreen(n)) continue;
        const c = colorWords(n);
        if (c && c !== words) counts.set(c, (counts.get(c) ?? 0) + 1);
      }
    }
    const link = [...counts].sort((a, b) => b[1] - a[1])[0];
    if (link) {
      roles.primary = link[0];
      put('color.primary', link[0], '本文のリンクの色（ボタンが無いため）');
    } else tell('no-primary', 'theme', 'guess', 'メインカラー', 'ボタンも、文字色と違う色のリンクも無かったため、メインカラーは変えていません', '「色・スタイル」の画面で選択してください。', [], ref.name);
  }
  // Dark and light grounds of the sections: the footer first, then the header (§3.2).
  const bands = [...r.footer, ...r.header, ...r.before, ...r.after];
  const darkBand = bands.find((b) => ownGround(b) !== null && ownGround(b) !== roles.primary && ratio(ownGround(b), bg) >= 3);
  if (darkBand) {
    roles.inverse = ownGround(darkBand);
    put('color.inverse', roles.inverse, `${r.footer.includes(darkBand) ? 'フッター' : r.header.includes(darkBand) ? 'ヘッダー' : 'セクション'}の背景色`);
    const on = colorWords(darkBand);
    if (on) put('color.on-inverse', on, `${r.footer.includes(darkBand) ? 'フッター' : r.header.includes(darkBand) ? 'ヘッダー' : 'セクション'}の文字色`);
  }
  const lightBand = [...r.header, ...r.footer, ...r.before, ...r.after].find((b) => ownGround(b) !== null && ownGround(b) !== bg && ownGround(b) !== roles.primary && ratio(ownGround(b), bg) < 3);
  if (lightBand) {
    roles.subtle = ownGround(lightBand);
    put('color.subtle', roles.subtle, `${r.header.includes(lightBand) ? 'ヘッダー' : r.footer.includes(lightBand) ? 'フッター' : 'セクション'}の背景色（ページの背景色と違う、明るい地）`);
  }
  // Lines: the header's bottom line, else the footer's top line.
  const line = [...r.header].reverse().map((b) => [b, 'borderBottomWidth', 'borderBottomColor', 'ヘッダーの下の線の色']).concat(r.footer.map((b) => [b, 'borderTopWidth', 'borderTopColor', 'フッターの上の線の色']))
    .find(([b, w]) => (px(st(b, w)) ?? 0) > 0);
  if (line) {
    const c = hexOf(st(line[0], line[2]));
    if (solid(c)) put('color.border', toHex(over(parseColor(c), parseColor(groundOf(line[0])))), line[3]);
  }
  // Quiet words: the grey most used for words lighter than the page's, on the page's ground.
  const sizes = new Map();
  const greys = new Map();
  const bodySize = px(st(body, 'fontSize')) ?? ROOT_PX;
  for (const p of wide) {
    for (const n of walk(p.root)) {
      if (n.text === '' || offscreen(n)) continue;
      const g = groundOf(n);
      const c = colorWords(n);
      if (c && words && c !== words && ratio(g, bg) < 1.25 && chroma(c) <= 24 && ratio(c, g) < ratio(words, g)) greys.set(c, [...(greys.get(c) ?? []), n]);
      if (/^h[1-6]$/.test(n.tag) || [...ancestors(n)].some((a) => /^h[1-6]$/.test(a.tag))) continue;
      const s = px(st(n, 'fontSize'));
      if (s !== null) sizes.set(s, (sizes.get(s) ?? 0) + 1);
    }
  }
  const grey = [...greys].sort((a, b) => b[1].length - a[1].length)[0];
  if (grey) put('color.muted', grey[0], `灰色の控えめな文字の色（「${shown(textOf(grey[1][0]), 20)}」など）`);
  // Sizes: the body's, and the smaller and larger sizes most used for words that are not headings.
  put('fontSize.md', rem(bodySize), `本文の文字サイズ（${pxWords(bodySize)}）`);
  // The most used; of two used as often, the one nearer the body's.
  const most = (test) => [...sizes].filter(([s]) => test(s)).sort((a, b) => b[1] - a[1] || Math.abs(a[0] - bodySize) - Math.abs(b[0] - bodySize))[0];
  const small = most((s) => s < bodySize - 0.5);
  if (small) put('fontSize.sm', rem(small[0]), `本文より小さい文字でいちばん多い大きさ（${pxWords(small[0])}・${small[1]} か所）`);
  const large = most((s) => s > bodySize + 0.5);
  if (large) put('fontSize.lg', rem(large[0]), `本文より大きい文字でいちばん多い大きさ（${pxWords(large[0])}・${large[1]} か所）`);
  const lh = px(st(body, 'lineHeight'));
  if (lh !== null && bodySize > 0) {
    const v = Math.round((lh / bodySize) * 100) / 100;
    if (v >= 1 && v < 4) put('font.lineHeight', fmt(v), `本文の行間（${pxWords(lh)} ÷ ${pxWords(bodySize)}）`);
  }
  // The content's width: the largest max-width of the body's boxes, else its column.
  const widthBox = [...(r.content ? walk(r.content) : []), ...r.header.flatMap((b) => [...walk(b)])].map((n) => [n, px(st(n, 'maxWidth'))]).filter(([, v]) => v !== null && v > 0).sort((a, b) => b[1] - a[1])[0];
  if (widthBox) put('width.normal', rem(widthBox[1]), `本文の箱の最大幅（${pxWords(widthBox[1])}）`);
  else if (r.content) {
    const flow = r.content.kids.filter((k) => !offscreen(k));
    if (flow.length > 0) {
      const u = union(flow.map((k) => k.rect));
      if (u.w < ref.viewport - 2 * RULES.edge) put('width.normal', rem(Math.round(u.w)), `本文の区画の幅（${pxWords(u.w)}）`);
    }
  }
  if (button) {
    const rad = px(st(button, 'borderRadius'));
    if (rad !== null && rad > 0 && rad <= 24) put('radius', rem(rad), `ボタンの角の丸み（${pxWords(rad)}）`);
    else if (rad !== null && rad > 24) tell('radius', 'theme', 'skip', `ボタンの角の丸み（${pxWords(rad)}）`, '大きいため、カード・表などにも効く WebGenEngine の角の丸みには使いませんでした', '', [], ref.name);
  }
  // The width a phone's layout starts at: the most used max-width of the page's @media.
  const widths = new Map();
  for (const m of Array.isArray(ref.box.media) ? ref.box.media : []) {
    for (const x of String(m).matchAll(/max-width:\s*(\d*\.?\d+)(px|em|rem)/g)) {
      const v = x[2] === 'px' ? Number(x[1]) : Number(x[1]) * ROOT_PX;
      if (v > 0 && v < 1280) widths.set(v, (widths.get(v) ?? 0) + 1);
    }
  }
  const bp = [...widths].sort((a, b) => b[1] - a[1] || b[0] - a[0])[0];
  if (bp) put('breakpoint', rem(bp[0]), `スマホ表示に切り替わる幅（${pxWords(bp[0])}）`);
  if (r.header.some((b) => ['sticky', 'fixed'].includes(st(b, 'position')))) put('decor.header', 'sticky', 'ヘッダーが画面の上に留まるため');

  // Fonts: said, not written (theme-import.md §3.5).
  const fontsOut = [];
  const stack = st(body, 'fontFamily');
  if (stack !== '' && Array.isArray(fonts)) {
    const near = nearestFont(stack, fonts);
    fontsOut.push({ slot: 'body', words: shown(stack, 60), candidate: near.candidate ? { id: near.candidate.id, label: near.candidate.label, kind: near.candidate.kind } : null, basis: near.basis ?? null, problem: near.problem ?? null, same: near.candidate?.stack === current?.font?.body, sameAsBody: false });
    const heading = wide.flatMap((p) => [...walk(p.root)]).find((n) => /^h[1-3]$/.test(n.tag) && !offscreen(n) && st(n, 'fontFamily') !== stack);
    if (heading) {
      const h = nearestFont(st(heading, 'fontFamily'), fonts);
      fontsOut.push({ slot: 'heading', words: shown(st(heading, 'fontFamily'), 60), candidate: h.candidate ? { id: h.candidate.id, label: h.candidate.label, kind: h.candidate.kind } : null, basis: h.basis ?? null, problem: h.problem ?? null, same: h.candidate?.stack === (current?.font?.heading ?? current?.font?.body), sameAsBody: false });
    }
  }

  // The theme: each value checked alone in the default theme, as the theme screen checks a field.
  const theme = plain(isObject(current) ? current : defaults);
  const changes = [];
  const same = [];
  const setIn = (t, k, value) => {
    const [g, n] = k.split('.');
    if (n === undefined) t[g] = value;
    else {
      if (!isObject(t[g])) t[g] = {};
      t[g][n] = value;
    }
    return t;
  };
  const valueOf = (t, k) => {
    const [g, n] = k.split('.');
    const v = n === undefined ? t?.[g] : isObject(t?.[g]) ? t[g][n] : undefined;
    return typeof v === 'string' ? v : '';
  };
  for (const s of sets) {
    try {
      validateTheme(schema, setIn(plain(defaults), s.key, s.value));
    } catch (e) {
      if (typeof e?.key !== 'string') throw e;
      tell('theme-value', 'theme', 'skip', `${s.value}（設定名: ${s.key}）`, 'WebGenEngine のテーマの値の形にできませんでした', '「色・スタイル」の画面で入力してください。', [], ref.name);
      continue;
    }
    const from = valueOf(theme, s.key);
    if (from.toLowerCase() === s.value.toLowerCase()) {
      same.push(s.key);
      continue;
    }
    setIn(theme, s.key, s.value);
    changes.push({ key: s.key, from, to: s.value, basis: s.basis, approx: false, swatch: s.key.startsWith('color.') ? s.value : null });
  }
  let refusal = null;
  try {
    validateTheme(schema, theme);
  } catch (e) {
    if (typeof e?.key !== 'string') throw e;
    refusal = { key: e.key, message: e.message };
  }
  return { theme, changes, same, fonts: fontsOut, refusal, roles };
}
