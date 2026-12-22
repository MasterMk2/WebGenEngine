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
//
// Layouts (E2b, §2.9; §3.7 of the design): the frames of a post, the list of posts, a page and the top
// page, from the measured pages of each kind, in the layouts' parts (PostTitle, Content, PostList…),
// and the sidebar as a part of its own (<Part name="sidebar" />) the layouts put in an Aside. What
// differs from one post to the next (its title, date, text, the posts of a list, the latest posts of
// a widget) is never written: the part the server fills stands in its place, and the boxes it covers
// are "filled". A box is then used, filled or reported.

import { createParts } from '../source/js/parts.mjs';
import { validateTheme } from '../source/js/render.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { createTemplates } from '../source/js/templates.mjs';
import { contrast, over, parseColor, toHex } from './palette-core.mjs';
import { FOOTER_MENU_LABEL, HEADER_MENU_LABEL, madeFrom, NO_ADDRESS, pictureFrom, SIDEBAR_LABEL, SKIP_LABEL } from './import-site-words.mjs';
import { nearestFont, readColor } from './wp-theme-core.mjs';
import { words, wordsLang } from './words.mjs';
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

export const SPACE_WORDS = { none: words('classic.space.none'), xs: words('classic.space.xs'), sm: words('classic.space.sm'), md: words('classic.space.medium'), lg: words('classic.space.lg'), xl: words('classic.space.xl'), '2xl': words('classic.space.2xl') };
const TEXT_SIZE_WORDS = { sm: words('classic.size.sm'), md: words('classic.size.medium'), lg: words('classic.size.lg'), xl: words('classic.size.xl') };
const WIDTH_WORDS = { narrow: words('classic.width.narrow'), normal: words('classic.width.normal'), wide: words('classic.width.wide'), full: words('classic.width.full') };
const AREA_WORDS = {
  header: words('classic.area.header'), footer: words('classic.area.footer'), top: words('classic.area.top'), sidebar: words('classic.area.sidebar'),
  'layout-post': words('classic.area.layout-post'), 'layout-posts': words('classic.area.layout-posts'), 'layout-page': words('classic.area.layout-page'), 'layout-front': words('classic.area.layout-front'),
};
// The theme's colours a section's ground can be.
const ROLE_WORDS = { subtle: words('classic.color.subtle'), inverse: words('classic.color.inverse'), primary: words('classic.color.primary') };
const PAGE_WORDS = { front: words('classic.page.front'), single: words('classic.page.single'), page: words('classic.page.page'), list: words('classic.page.list') };
// A band of the page, inside a sentence.
const WHERE_WORDS = { header: words('classic.where.header'), footer: words('classic.where.footer'), section: words('classic.where.section') };
const LAYOUT_WORDS = { post: words('classic.layout.post'), posts: words('classic.layout.posts'), page: words('classic.layout.page'), front: words('classic.layout.front') };
const UNMEASURED_WORDS = { post: words('classic.unmeasured.post'), posts: words('classic.unmeasured.posts'), page: words('classic.unmeasured.page') };
// What a layout leaves out changes from one of these to the next (a post's comments, a list's pages).
const CHANGES_WORDS = { post: words('classic.changes.post'), posts: words('classic.changes.posts'), page: words('classic.changes.page') };
const changesWhy = (kind) => words('classic.changes.why', { one: CHANGES_WORDS[kind] });
const changesNext = (kind) => words('classic.changes.next', { one: CHANGES_WORDS[kind] });
// The boxes of one post or page that no layout holds: by their names, what they are (§3.7.7).
const DYNAMIC = [
  { test: /comment|コメント/, code: 'comments', title: words('classic.dynamic.comments'), why: words('classic.dynamic.comments-why') },
  { test: /related|関連/, title: words('classic.dynamic.related') },
  { test: /author|byline|著者/, title: words('classic.dynamic.author') },
  { test: /share|sns|social|シェア/, title: words('classic.dynamic.share') },
  { test: /breadcrumb|パンくず/, title: words('classic.dynamic.breadcrumb') },
  { test: /(^|[-_])toc([-_]|$)|目次/, title: words('classic.dynamic.toc') },
];
// The names WordPress gives a post by what it is (post_class: category-news, tag-summer…), not what a box shows.
const POST_CLASS = /^(category|tag|post|type|status|format|postid)-|^hentry$/;
const ENTRY = ['entry-content', 'post-content', 'page-content'];
const LIST_TITLE = ['page-title', 'archive-title'];
const LIST_TEXT = ['archive-description', 'taxonomy-description', 'term-description', 'page-description'];
const POST_NAV = ['post-navigation', 'navigation', 'nav-links', 'post-nav'];
const PAGINATION = ['pagination', 'nav-links', 'posts-navigation', 'page-numbers'];
// A menu's item of no words.
const NO_NAME = words('classic.names.none');
const THUMB_WORDS = { top: words('classic.thumb.top'), start: words('classic.thumb.start'), end: words('classic.thumb.end'), none: words('classic.thumb.none') };
// The two columns' ratios (Grid sizes, §3.7.2), by the share of the left one; null: one width each.
const SIZES = [['1-3', 1 / 4], ['1-2', 1 / 3], [null, 1 / 2], ['2-1', 2 / 3], ['3-1', 3 / 4]];
// The headings' looks as the theme screen names them (palette-core.mjs).
const LOOK_WORDS = {
  2: { plain: words('classic.look.none'), rule: words('classic.look.rule-2'), band: words('classic.look.band'), bar: words('classic.look.bar') },
  3: { plain: words('classic.look.none'), rule: words('classic.look.rule-3'), bar: words('classic.look.bar') },
};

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
// The widgets that list the blog (§3.7.6): the part the server fills, in place of the list they showed.
const WIDGET_PARTS = new Set(['recent-posts', 'categories', 'tag_cloud']);
const WIDGET_NEXT = {
  search: words('classic.widget.search-next'),
};
const MAX_RECENT = 20;
// The top page's lists of the latest posts made RecentPosts (the review of #225, information 1); the others as measured, said.
const MAX_FRONT_RECENT = 4;
// A post's own words in a list of them, beside its link: a box named for its date, category or tags
// (not WordPress's post_class() names, which every box of a post has: POST_CLASS), or words of a date.
const POST_INFO = /(?:^|[-_])(?:date|time|posted|cat|cats|category|categories|tag|tags)(?:$|[-_])/;
const POST_DATE = /^\d{4}\s*[./年-]\s*\d{1,2}\s*[./月-]\s*\d{1,2}\s*日?\s*(?:[（(][^）)]{1,4}[）)])?$/;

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

/**
 * Two columns side by side as a Grid's sizes (§3.7.2): the ratio nearest the left column's share of
 * their widths ('1-3', '1-2', '2-1', '3-1', or null for one width each). A tie goes to the more even.
 * Returns { sizes, words, off }: off the px the left column would move by.
 */
export function columnSizes(left, right) {
  const total = left + right;
  const share = total > 0 ? left / total : 1 / 2;
  let best = null;
  for (const [sizes, v] of SIZES) {
    const d = Math.abs(share - v);
    const tie = best !== null && Math.abs(d - best.d) <= 1e-9;
    if (best === null || (d < best.d && !tie) || (tie && Math.abs(v - 1 / 2) < Math.abs(best.v - 1 / 2))) best = { sizes, v, d };
  }
  return { sizes: best.sizes, words: best.sizes === null ? words('classic.columns.same') : best.sizes.replace('-', ':'), off: best.d * total };
}

/**
 * A heading's look (§3.7.9) from what was measured: ground (a ground of its own), start (the width of
 * a line on its start side, px) and under (of one under it). A ground comes before a line (only a
 * second-level heading takes one: band), a line on the start side of 2px or more before one under it.
 * Returns { look: 'plain' | 'rule' | 'band' | 'bar', dropped: what the look leaves out, in words }.
 */
export function headingLook(level, { ground, start, under }) {
  const dropped = [];
  let look = 'plain';
  if (level === 2 && ground) {
    look = 'band';
    if (start >= 2) dropped.push(words('classic.heading.start'));
    if (under >= 1) dropped.push(words('classic.heading.under'));
  } else if (start >= 2) {
    look = 'bar';
    if (ground) dropped.push(words('classic.heading.ground'));
    if (under >= 1) dropped.push(words('classic.heading.under'));
  } else if (under >= 1) {
    look = 'rule';
    if (ground) dropped.push(words('classic.heading.ground'));
  } else if (ground) dropped.push(words('classic.heading.ground'));
  return { look, dropped };
}

const CONTROL = /[\u0000-\u001f\u007f]/g;
const LONE = /[\ud800-\udbff](?![\udc00-\udfff])|(?<![\ud800-\udbff])[\udc00-\udfff]/g;
/** Measured words as the source keeps them: no control characters or lone surrogates, one space for a run. */
// What turns or hides the words around it (as the server's Plugins::SPOOF and HIDDEN: bidi controls, C1,
// line separators; format characters, variation selectors, fillers), never in a name to show.
const SPOOF = /[\u{0080}-\u{009F}\u{061C}\u{200E}\u{200F}\u{202A}-\u{202E}\u{2066}-\u{2069}\u{2028}\u{2029}\u{FFF9}-\u{FFFB}]/gu;
const HIDDEN = /[\p{Cf}\u{FE00}-\u{FE0F}\u{E0100}-\u{E01EF}\u{180B}-\u{180D}\u{180F}\u{034F}\u{115F}\u{1160}\u{3164}\u{FFA0}\u{17B4}\u{17B5}]/gu;

/**
 * A name read from the export (a sidebar's aria-label or its area's name) made fit to show and to read
 * aloud (the review of E3b, L-1): what turns or hides the words around it taken out, the brackets the
 * screens put a part's name in (「」) made 『』, one line. '' when nothing to see is left.
 */
export function plainLabel(v) {
  const line = plainWords(String(v ?? '').replace(/[「」]/gu, (c) => (c === '「' ? '『' : '』')));
  return /[\p{L}\p{N}\p{P}\p{S}]/u.test(line.replace(/\u{2800}/gu, '')) ? line : '';
}

/**
 * A name read as the screen's sentences quote it: plainLabel, and where the screen is in English the marks
 * it quotes names in (“”) made ‘’ too, so that no name closes the screen's own. What is kept in the site
 * (a part's name, a rule's) is plainLabel's, whatever the language of the screen.
 */
export const shownLabel = (v) => quotable(plainLabel(v));

/** A name made fit for the screen's own quotes already (plainLabel), in those of an English screen: “” made ‘’. */
export const quotable = (name) => (wordsLang() === 'en' ? name.replace(/[“”]/gu, (c) => (c === '“' ? '‘' : '’')) : name);

/**
 * Words made of names read (a sentence that quotes them in 「」 of its own, as the core of ACF's
 * report says them: D3c): what turns or hides the words around it taken out, one line; the brackets kept.
 */
export const plainWords = (v) => cleanWords(String(v ?? '').replace(SPOOF, ' ').replace(HIDDEN, ''));

export function cleanWords(v) {
  return spacedWords(v).trim();
}
// The same, its spaces at the start and end kept (a run of a box's words among its children: runsOf).
function spacedWords(v) {
  return String(v ?? '').replace(LONE, '\ufffd').replace(CONTROL, ' ').replace(/[ \t\r\n]+/g, ' ');
}
const shown = (s, max = 40) => quotable(s.length > max ? `${s.slice(0, max - 1)}…` : s);
// The report's words put together: sentences one after another, each with its full stop; clauses the same
// where Japanese leaves the stop to the screen (a line's "why"); names in the screen's quotes, or in a row.
export const sentences = (...list) => list.filter((x) => x !== '').join(words('common.sentence.separator'));
const clauses = (...list) => list.filter((x) => x !== '').join(words('classic.clause.separator'));
const quoted = (text) => words('classic.names.quoted', { text });
export const listed = (list) => list.join(words('classic.names.separator'));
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
  if (s === '' || s.length > 2048) return { refused: words('classic.link.none') };
  if (s.startsWith('#')) return { refused: words('classic.link.anchor') };
  let u;
  let h = null;
  try {
    u = new URL(s, base || undefined);
    h = home ? new URL(home) : null;
  } catch {
    return { refused: words('classic.link.unreadable') };
  }
  const scheme = u.protocol.slice(0, -1).toLowerCase();
  if (scheme === 'mailto' || scheme === 'tel') return /[\x00-\x20\x7f]/.test(u.href) ? { refused: words('classic.link.unreadable') } : { href: u.href };
  if (scheme !== 'http' && scheme !== 'https') return { refused: words('classic.link.scheme', { scheme: shown(scheme, 20) }) };
  if (h !== null && u.origin === h.origin) {
    const root = h.pathname.endsWith('/') ? h.pathname : `${h.pathname}/`;
    if (u.pathname === h.pathname || u.pathname.startsWith(root)) {
      // The slashes after the root as one ("https://site//host/x", and "\" read as "/"): else the
      // path "//host/x" is another host's address (the review of E3a, L3).
      const path = `/${u.pathname.slice(root.length).replace(/^\/+/, '')}`;
      if (path === '/' && u.hash !== '' && u.search === '' && base && new URL(base).pathname === u.pathname) return { refused: words('classic.link.anchor') };
      return { href: `${path}${u.search}${u.hash}` };
    }
  }
  return { href: u.href };
}

// ------------------------------------------------------------ the measured page as a tree

/**
 * A box's own words in their places among its children (the measuring's texts: [{ at, text }], at the
 * child written before which they stand; classic-theme-import.md §1.4.7, §2.8.5), each run's spaces as
 * measured (one for a run, none cut but at the box's start and end). Null, and the words are placed as
 * before (first), when there are none or they cannot be trusted: not a list, a run not { at, text },
 * an `at` out of the children, two runs in one place or going back (the measuring writes one run a
 * place, in order), a run of no words, more than 500 characters, or runs that do not spell the box's
 * text, spaces aside (the measuring writes both; it leaves out a run of spaces alone, and it cuts the
 * two at 500 characters each its own way, so a box cut there is placed as before).
 */
export function runsOf(b, kids, text) {
  const texts = b?.texts;
  if (!Array.isArray(texts) || texts.length === 0 || texts.length > kids + 1) return null;
  const runs = [];
  let last = -1;
  let total = 0;
  for (const t of texts) {
    if (!isObject(t) || !Number.isInteger(t.at) || t.at <= last || t.at > kids || typeof t.text !== 'string') return null;
    total += t.text.length;
    const words = spacedWords(t.text);
    if (total > 500 || words.trim() === '') return null;
    last = t.at;
    runs.push({ at: t.at, text: words });
  }
  const bare = (s) => s.replace(/ /g, '');
  return bare(runs.map((r) => r.text).join('')) === bare(text) ? runs : null;
}

function loadPage(name, box) {
  const page = { name, kind: name.split('-')[0], width: Number(name.split('-')[1]), box, viewport: box.viewport, byKey: new Map(), ranges: [], broken: [], hasMarks: false };
  const wrap = (b, parent, index) => {
    const n = {
      b, key: b.key, tag: b.tag, id: typeof b.id === 'string' ? b.id : '', cls: String(b.cls ?? '').split(/\s+/).filter(Boolean),
      attrs: isObject(b.attrs) ? b.attrs : {}, rect: b.rect, text: cleanWords(b.text), parent, index, page, kids: [],
    };
    page.byKey.set(n.key, n);
    n.kids = (Array.isArray(b.kids) ? b.kids : []).map((k, i) => wrap(k, n, i));
    // Its own words in their places among the children (the measuring's texts), when they hold.
    n.runs = n.kids.length > 0 ? runsOf(b, n.kids.length, n.text) : null;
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
  // The ranges by name and by the box whose children they hold, each list in the page's order: looked
  // up for each box, they are never looked through whole (the review of E3a, L1).
  page.rangesBy = new Map();
  page.rangesAt = new Map();
  for (const r of page.ranges) {
    if (!page.rangesBy.has(r.name)) page.rangesBy.set(r.name, []);
    page.rangesBy.get(r.name).push(r);
    if (!page.rangesAt.has(r.parent)) page.rangesAt.set(r.parent, []);
    page.rangesAt.get(r.parent).push(r);
  }
  return page;
}

// What a box takes from its ancestors (the inherited styles, its ground) is found once a box, from its
// parent's, and kept for the box (the boxes do not change once read): a box deep in a long chain does
// not look through its ancestors again at each call (the review of #185: 60 deep over 19,000 children).
const INHERITS = new WeakMap();
const GROUNDS = new WeakMap();

function st(n, k) {
  const s = isObject(n.b.s) ? n.b.s : {};
  if (own(s, k)) return String(s[k]);
  if (own(STYLE_DEFAULTS, k)) return STYLE_DEFAULTS[k];
  if (INHERITED.includes(k)) {
    if (!n.parent) return ROOT_STYLE[k];
    let kept = INHERITS.get(n);
    if (kept === undefined) INHERITS.set(n, (kept = new Map()));
    if (!kept.has(k)) kept.set(k, st(n.parent, k));
    return kept.get(k);
  }
  if (k === 'display') return INLINE_TAGS.has(n.tag) || n.tag === 'img' ? 'inline' : n.tag === 'li' ? 'list-item' : 'block';
  return '';
}
const hexOf = (v) => {
  const c = readColor(v);
  return c.hex ?? null;
};
const solid = (hex) => hex !== null && parseColor(hex).a > 0;
const WHITE = parseColor('#ffffff');
// The ground as a colour (not yet rounded): its parent's, with its own drawn over it when it has one.
function groundColor(n) {
  let g = GROUNDS.get(n);
  if (g === undefined) {
    g = n.parent ? groundColor(n.parent) : WHITE;
    const h = hexOf(st(n, 'backgroundColor'));
    if (solid(h)) g = over(parseColor(h), g);
    GROUNDS.set(n, g);
  }
  return g;
}
/** The colour a box's words stand on: its own ground or its nearest ancestor's, drawn over white. */
const groundOf = (n) => toHex(groundColor(n));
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
// The box and all in it, each before its children, the children in order. With a stack (not yield* a
// level): a box deep in a chain is handed on once, not once a level (the review of #185).
function* walk(n) {
  const stack = [n];
  while (stack.length > 0) {
    const x = stack.pop();
    yield x;
    for (let i = x.kids.length - 1; i >= 0; i--) stack.push(x.kids[i]);
  }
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
// A box's words and its children's: its own first, a space between each; or, where its own are
// measured in their places (runsOf), in those places, a run's spaces its own.
const textOf = (n) => {
  if (n.runs) {
    let s = '';
    let glued = true;
    const runsAt = (i) => {
      for (const r of n.runs) {
        if (r.at !== i) continue;
        s += r.text;
        glued = true;
      }
    };
    n.kids.forEach((k, i) => {
      runsAt(i);
      const t = textOf(k);
      if (t === '') return;
      s += glued || s === '' ? t : ` ${t}`;
      glued = false;
    });
    runsAt(n.kids.length);
    return cleanWords(s);
  }
  const parts = [];
  if (n.text !== '') parts.push(n.text);
  for (const k of n.kids) {
    const t = textOf(k);
    if (t !== '') parts.push(t);
  }
  return parts.join(' ');
};
const NO_RANGES = Object.freeze([]);
/** The page's ranges of one name, in the page's order (not to be changed). */
const rangesOf = (page, name) => page.rangesBy.get(name) ?? NO_RANGES;
/** The ranges that hold the box itself (among its parent's children), in the page's order. */
const rangesWith = (n) => (n.parent === null ? NO_RANGES : (n.page.rangesAt.get(n.parent) ?? NO_RANGES).filter((r) => r.from <= n.index && n.index < r.to));
/** Whether the box is in the range: it, or one of its ancestors, is one of the range's boxes. */
const inRange = (n, r) => {
  for (let x = n; x; x = x.parent) if (x.parent === r.parent && r.from <= x.index && x.index < r.to) return true;
  return false;
};
const toggles = new WeakMap();
/** The buttons of a page that open something (aria-controls), found once a page (not for each menu: the review of E3a, L1). */
const togglesOf = (page) => {
  if (!toggles.has(page)) toggles.set(page, [...page.byKey.values()].filter((x) => (x.tag === 'button' || x.attrs.role === 'button') && typeof x.attrs['aria-controls'] === 'string'));
  return toggles.get(page);
};
/** Whether the box is in a range of the name (it, or an ancestor, held by one). */
const inMarked = (n, name) => {
  for (let x = n; x; x = x.parent) if (rangesWith(x).some((r) => r.name === name)) return true;
  return false;
};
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
// A box's shape: its tag and its children's shapes, as a number (the same for the same shape in a
// page), each box's worked out once: spelled out again at every level, a deep page took long (the
// review of #225, information 1).
const SHAPE_IDS = new WeakMap();
const SHAPE_OF = new WeakMap();
const NO_PAGE = {};
function shapeOf(n) {
  let id = SHAPE_OF.get(n);
  if (id !== undefined) return id;
  const page = n.page ?? NO_PAGE;
  let ids = SHAPE_IDS.get(page);
  if (ids === undefined) {
    ids = new Map();
    SHAPE_IDS.set(page, ids);
  }
  const key = `${n.tag}(${n.kids.filter((k) => !offscreen(k)).map(shapeOf).join(',')})`;
  id = ids.get(key);
  if (id === undefined) {
    id = ids.size;
    ids.set(key, id);
  }
  SHAPE_OF.set(n, id);
  return id;
}
// A box's look and words, positions left out: whether two pages' headers are the same.
const slider = (n) => {
  if (n.cls.some((c) => SLIDER.test(c))) return true;
  const kids = n.kids.filter((k) => k.rect.w > 0 && k.rect.h > 0);
  const shape = (k) => `${k.tag}(${k.kids.map(shape).join(',')})`;
  return kids.length >= 2 && kids.some((k) => k.rect.x >= n.page.viewport - 1) && kids.every((k) => shape(k) === shape(kids[0]) && Math.abs(k.rect.w - kids[0].rect.w) <= RULES.edge);
};
const signature = (n) => `${n.tag}#${n.id}"${n.text}"(${n.kids.filter((k) => !offscreen(k)).map(signature).join(',')})`;

// ------------------------------------------------------------ the page's sections (§2.4 1)

/** Placed over the page (absolute or fixed): out of the flow of the boxes beside it. */
const overPage = (n) => ['absolute', 'fixed'].includes(st(n, 'position'));

function bandsOf(page) {
  let n = page.root;
  const marked = (names, k) => names.some((m) => rangesOf(page, m).some((r) => within(r.parent, k)));
  // A row of the theme's own: a header, a footer, the content or a sidebar (a landmark, a name or a mark in it).
  const themeRow = (k) => LANDMARK.header(k) || LANDMARK.footer(k) || LANDMARK.content(k) || LANDMARK.sidebar(k)
    || ['header', 'footer', 'content', 'sidebar'].some((a) => named(k, a))
    || find(k, (x) => LANDMARK.header(x) || LANDMARK.footer(x) || named(x, 'header') || named(x, 'footer')) !== null
    || marked(['menu', 'logo', 'content'], k);
  // The theme's wrapper holds its header (a landmark, a name, a menu or the logo's mark).
  const holdsHeader = (k) => find(k, (x) => LANDMARK.header(x) || named(x, 'header')) !== null || marked(['menu', 'logo'], k);
  // Boxes beside the theme's wrapper (a plugin's banner placed over the page, a line after it): the
  // wrapper that holds the header is gone into all the same, and they are bands of their own among its
  // (§3.12, 1). Never past a row of the theme's own: the content row of a long page, 9 in 10 of its
  // height, is not gone into beside the theme's header and footer.
  const beside = [];
  for (let depth = 0; depth < 64; depth++) {
    const flow = n.kids.filter((k) => !offscreen(k));
    const wrapper = (k) => k.kids.length > 0 && k.rect.h >= n.rect.h * 0.9 && !named(k, 'header') && !LANDMARK.header(k);
    const into = flow.filter(wrapper);
    const alone = flow.length === 1 && into.length === 1;
    const besideIt = !alone && into.length === 1 && holdsHeader(into[0])
      && flow.every((k) => k === into[0] || ((overPage(k) || k.rect.h <= n.rect.h * 0.1) && !themeRow(k)));
    if (alone || besideIt) {
      beside.push(...flow.filter((k) => k !== into[0]));
      n = into[0];
      continue;
    }
    return { container: n, bands: [...flow, ...beside].sort((a, b) => a.rect.y - b.rect.y), beside };
  }
  return { container: n, bands: [], beside: [] };
}

/** The page's sections: header and footer bands, the bands between, the body's anchor and how each was found. */
function regionsOf(page) {
  const { bands: all, beside } = bandsOf(page);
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
  // A box beside the wrapper placed over the page (a banner, a chat's button) is no band: it is said
  // (overlays). One there that is a header or a footer (a theme's fixed header) is one.
  const overlays = beside.filter((b) => overPage(b) && !headerish(b) && !footerish(b));
  const bands = all.filter((b) => !overlays.includes(b));
  let c = anchor === null ? -1 : bandOf(anchor);
  const out = { bands, header: [], before: [], content: null, after: [], footer: [], anchor, how, overlays };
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
    return { node: flow.every((k) => r.boxes.includes(k)) ? r.parent : null, boxes: r.boxes, how: 'mark', area: r.arg };
  }
  const n = find(band, LANDMARK.sidebar) ?? find(band, (x) => named(x, 'sidebar'));
  return n ? { node: n, boxes: [n], how: 'other', area: null } : null;
}

/** The bands between a page's header and footer. */
const middleOf = (r) => [...r.before, r.content, ...r.after].filter(Boolean);

/**
 * The boxes of a page's own text: the content mark's (the box it is in when it holds all of that
 * box), else the names classic themes give it, matched whole. [] when there are none.
 */
function contentOf(page) {
  const r = rangesOf(page, 'content').find((x) => x.boxes.length > 0);
  if (r) {
    const flow = r.parent.kids.filter((k) => !offscreen(k));
    return flow.length > 0 && flow.every((k) => r.boxes.includes(k)) ? [r.parent] : r.boxes;
  }
  const n = find(page.root, (x) => hasCls(x, ENTRY));
  return n ? [n] : [];
}

// A body cut where it is sections as wide as the page, one after another (a hero, an intro, cards).
function splitBands(page, middle, skip = new Set()) {
  return middle.flatMap((b) => {
    const flow = b.kids.filter((k) => !offscreen(k) && !skip.has(k));
    const stacked = flow.every((k, i) => i === 0 || k.rect.y >= flow[i - 1].rect.y + flow[i - 1].rect.h - 1);
    return flow.length >= 2 && stacked && flow.every((k) => k.rect.w >= page.viewport - 2 * RULES.edge) ? flow : [b];
  });
}

/** The boxes a page lists its posts in (§3.7.7): two articles or more, two with an excerpt or three of one shape that link. */
function postListOf(page, middle, outside) {
  const excerpts = rangesOf(page, 'excerpt');
  for (const b of middle) {
    for (const n of walk(b)) {
      if (outside(n)) continue;
      const flow = n.kids.filter((k) => !offscreen(k));
      const articles = flow.filter((k) => k.tag === 'article');
      if (articles.length >= 2) return { node: n, items: articles };
      const marked = flow.filter((k) => excerpts.some((r) => within(r.parent, k)));
      if (marked.length >= 2) return { node: n, items: marked };
      if (flow.length >= 3 && flow.every((k) => shapeOf(k) === shapeOf(flow[0]) && [...walk(k)].some((x) => x.tag === 'a'))) return { node: n, items: flow };
    }
  }
  return null;
}

// The parts the server fills, as the editor names them.
const PART_WORDS = { list: words('classic.part.list'), recent: words('classic.part.recent'), tags: words('classic.part.tags'), categories: words('classic.part.categories') };

// How a list of posts looks, in words: rows, or cards so many across, and where their pictures are.
const lookWords = (props) => (props.view === 'rows' ? words('classic.view.rows', { thumb: THUMB_WORDS[props.thumb] }) : words('classic.view.cards', { columns: props.columns, thumb: THUMB_WORDS[props.thumb] }));

// What a widget of WIDGET_PARTS becomes: the part, its attributes and what it does not keep, in words.
const truthy = (v) => v === true || v === 1 || v === '1' || v === 'on';
function widgetPart(w) {
  const s = isObject(w.settings) ? w.settings : {};
  if (w.type === 'recent-posts') {
    // As WordPress reads it: a whole number, its default (5) when there is none or it is 0.
    const asked = Math.abs(Number.parseInt(String(s.number ?? ''), 10));
    const wanted = Number.isFinite(asked) && asked > 0 ? asked : 5;
    const count = Math.min(wanted, MAX_RECENT);
    const notes = sentences(wanted > MAX_RECENT ? words('classic.widget.capped', { wanted, max: MAX_RECENT }) : '', truthy(s.show_date) ? words('classic.widget.no-date') : '');
    return { part: 'RecentPosts', props: { view: 'titles', count }, words: PART_WORDS.recent, count, notes };
  }
  if (w.type === 'tag_cloud') {
    const kind = s.taxonomy === 'category' ? 'categories' : 'tags';
    return { part: 'TermList', props: { kind }, words: PART_WORDS[kind], count: null, notes: words('classic.widget.no-sizes') };
  }
  const notes = sentences(truthy(s.count) ? words('classic.widget.no-count') : '', truthy(s.dropdown) ? words('classic.widget.no-dropdown') : '', truthy(s.hierarchical) ? words('classic.widget.no-levels') : '');
  return { part: 'TermList', props: { kind: 'categories' }, words: PART_WORDS.categories, count: null, notes };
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
      return again === src ? null : { code: 'E_ROUND_TRIP', message: words('classic.source.round-trip') };
    } catch (e) {
      return { code: e.code ?? 'E_PARSE', message: e.message };
    }
  };
  return { E, write, check, parse: (src) => fmt2.parse(src), kind: (type) => comps.get(type)?.kind ?? null };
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
 * layouts ({ post, posts, page, front }: each { source, page (the measured page), sidebar: 'start' |
 * 'end' | 'below' | null } or null), sidebars ([{ name, title, area, source, page }]: parts the
 * layouts refer to; title the name the screens show), theme ({ theme, changes: [{ key, from, to, basis }], same, fonts, refusal }), images ([{ url,
 * alt, area, key, logo, page }]: key is the box's in the measured page `page`), report ([{ code, area, kind, title, why, next, keys, page, rect, count }]),
 * roles ([{ page, key, part }]: the boxes a part the server fills stands for), used, filled, reported
 * (box keys by page: of front-1280, of the reference page's header and footer and of the bodies of the
 * pages the layouts come from) }.
 *
 * onProgress (optional): called with how far the work is, from 0 to 1, between its steps (the pages
 * read, the theme, the header and footer, each layout, the top page's body), for the screen's
 * progress (classic-theme-import.md §3.8, B15). It changes nothing of the result.
 */
export function inferClassicTheme(data, { schema, defaults, current = defaults, fonts = null, date = '', onProgress = null } = {}) {
  const step = typeof onProgress === 'function' ? onProgress : () => {};
  const input = isObject(data) ? data : {};
  const site = isObject(input.site) ? input.site : null;
  const menus = isObject(input.menus) ? input.menus : null;
  const widgets = isObject(input.widgets) ? input.widgets : null;
  const home = site?.home ?? input.manifest?.site?.url ?? null;
  // WordPress's front page when it is a page: its title (the top page's text holds it as its first heading 1).
  const frontTitle = site?.front?.show === 'page' && typeof site.front.page?.title === 'string' ? cleanWords(site.front.page.title) : '';
  const writer = makeWriter(schema);
  const { E } = writer;
  const templates = createTemplates(schema);
  const partsOf = createParts(schema);
  const widgetById = (id) => (widgets?.areas ?? []).flatMap((a) => a.widgets ?? []).find((x) => x.id === id) ?? null;
  // The export's published posts (content/links.json, checkExport's "links"), their paths newest first,
  // or null without the table: what tells the top page's list of the latest posts (§3.7.7, B14).
  const posts = (() => {
    const items = isObject(input.links) && Array.isArray(input.links.items) ? input.links.items : null;
    if (items === null) return null;
    const out = [];
    for (const it of items) {
      if (!isObject(it) || it.type !== 'post' || it.status !== 'publish') continue;
      const t = linkTarget(it.link, home);
      if (typeof t.href === 'string' && t.href.startsWith('/')) out.push({ path: t.href, date: typeof it.date === 'string' ? it.date : '' });
    }
    return out.sort((a, b) => (a.date < b.date ? 1 : a.date > b.date ? -1 : 0));
  })();
  const postPaths = posts === null ? null : new Set(posts.map((x) => x.path));

  // ---- the report
  const lines = [];
  const used = new Map();
  const filled = new Map();
  const reportedKeys = new Map();
  const placed = [];
  const placedKeys = new Set();
  const mark = (store, n) => {
    if (!store.has(n.page.name)) store.set(n.page.name, new Set());
    store.get(n.page.name).add(n.key);
  };
  const use = (n) => mark(used, n);
  const useAll = (n) => {
    for (const x of walk(n)) use(x);
  };
  // A box a part the server fills stands for (a post's title, its text, the posts of a list).
  const fillAll = (n, part) => {
    for (const x of walk(n)) mark(filled, x);
    const at = `${n.page.name} ${n.key}`;
    if (!placedKeys.has(at)) {
      placedKeys.add(at);
      placed.push({ page: n.page.name, key: n.key, part });
    }
  };
  // What one conversion added, to take back (a source not made) or to keep quiet (a sidebar read again).
  const snapshot = (page) => ({ used: new Set(used.get(page.name) ?? []), filled: new Set(filled.get(page.name) ?? []), lines: lines.length, images: images.length, placed: placed.length });
  const addedSince = (page, s) => [
    ...[...(used.get(page.name) ?? [])].filter((k) => !s.used.has(k)),
    ...[...(filled.get(page.name) ?? [])].filter((k) => !s.filled.has(k) && !s.used.has(k)),
  ];
  const rollback = (page, s) => {
    const keys = addedSince(page, s);
    for (const k of keys) {
      if (!s.used.has(k)) used.get(page.name)?.delete(k);
      if (!s.filled.has(k)) filled.get(page.name)?.delete(k);
    }
    for (const p of placed.splice(s.placed)) placedKeys.delete(`${p.page} ${p.key}`);
    return [...new Set(keys)].map((k) => page.byKey.get(k));
  };
  // nodes: the boxes the line is about, which it covers (and all below them); place: a box it is about
  // without covering it (a rounding said of a box whose words are used or filled elsewhere).
  const tell = (code, area, kind, title, why, next, nodes = [], pageName = null, place = null) => {
    const list = nodes.filter(Boolean);
    list.forEach((n) => mark(reportedKeys, n));
    const at = place ? [place, ...list] : list;
    lines.push({ code, area, kind, title, why, next, keys: at.map((n) => n.key), page: pageName ?? at[0]?.page.name ?? null, rect: at[0]?.rect ?? null });
  };

  // ---- the pages
  const pages = {};
  const pageEntries = Object.entries(isObject(input.pages) ? input.pages : {});
  // Where each step ends, as a share of the whole work (measured on pages of 20,000 boxes, §3.8, B15).
  for (const [i, [name, box]] of pageEntries.entries()) {
    step((0.25 * i) / pageEntries.length);
    if (box === null || box === undefined) continue;
    const [kind, width] = name.split('-');
    const problem = pageProblem(box, { page: kind, width: Number(width) });
    if (problem !== null) {
      tell('page-refused', 'page', 'skip', words('classic.page-refused.what', { page: PAGE_WORDS[kind] ?? kind, width }), words('classic.page-refused.why', { detail: problem }), words('classic.next.export-again'), [], name);
      continue;
    }
    pages[name] = loadPage(name, box);
  }
  step(0.25);
  for (const p of Object.values(pages)) {
    if (p.box.truncated === true) tell('truncated', 'page', 'skip', words('classic.truncated.what', { page: PAGE_WORDS[p.kind], width: p.width }), words('classic.truncated.why'), words('classic.truncated.next'), [], p.name);
    if (p.broken.length > 0) tell('marks-broken', 'page', 'guess', words('classic.marks-broken.what', { page: PAGE_WORDS[p.kind], width: p.width }), words('classic.marks-broken.why'), '', [], p.name);
  }
  const wide1280 = PART_PAGES.map((k) => pages[`${k}-1280`]).filter(Boolean);
  const regions = new Map(wide1280.map((p) => [p, regionsOf(p)]));
  // What a plugin placed over the page beside the theme's wrapper: said once by its words, on each page
  // that has it (§3.12, 1).
  const overlaysSaid = new Set();
  for (const p of wide1280) {
    for (const n of regions.get(p).overlays) {
      const said = shown(textOf(n) || n.tag);
      if (overlaysSaid.has(said)) {
        mark(reportedKeys, n);
        continue;
      }
      overlaysSaid.add(said);
      tell('overlay', 'page', 'skip', quoted(said), words('classic.overlay.why'), words('classic.overlay.next'), [n], p.name);
    }
  }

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
        tell('part-differs', area, 'guess', words('classic.part-differs.what', { page: PAGE_WORDS[p.kind], where: WHERE_WORDS[area] }), words('classic.part-differs.why', { where: WHERE_WORDS[area], page: PAGE_WORDS[ref.kind] }), words('classic.next.edit-after'), r[area].length > 0 ? r[area] : [], p.name);
      }
    }
  } else {
    tell('no-pages', 'page', 'skip', words('classic.no-pages.what'), words('classic.no-pages.why'), words('classic.next.export-again'), [], null);
  }
  const narrowOf = (p) => (p ? pages[`${p.kind}-375`] ?? null : null);
  if (ref !== null && narrowOf(ref) === null) tell('no-narrow', 'page', 'guess', words('classic.no-narrow.what'), words('classic.no-narrow.why'), '', [], ref.name);
  for (const p of [ref].filter(Boolean)) {
    if (!p.hasMarks) tell('no-marks', 'page', 'guess', words('classic.no-marks.what'), words('classic.no-marks.why'), words('classic.next.compare'), [], p.name);
  }

  // ---- the theme (§3.2), before the parts: their tokens are the theme's
  // The page whose layout is the list of posts (the layouts' posts, below): its posts' titles are no headings.
  const postsPage = pages['list-1280'] ?? (site?.front?.show === 'posts' ? pages['front-1280'] ?? null : null);
  const themeOut = ref === null ? null : inferTheme(ref, pages, regions, { schema, defaults, current, fonts, tell, postsPage });
  const theme = themeOut?.theme ?? plain(current ?? defaults);
  const spaceScale = Object.entries(theme.space ?? {}).map(([k, v]) => [k, lengthPx(v)]).filter(([, v]) => v !== null).sort((a, b) => a[1] - b[1]);
  const widthPx = (k) => lengthPx(theme.width?.[k]);
  const sizeScale = [['sm', lengthPx(theme.fontSize?.sm)], ['md', lengthPx(theme.fontSize?.md)], ['lg', lengthPx(theme.fontSize?.lg)], ['xl', XL_PX]].filter(([, v]) => v !== null).sort((a, b) => a[1] - b[1]);
  const roles = themeOut?.roles ?? {};
  step(0.5);

  const images = [];
  const spaceOf = (value, what, nodes, area, place = null) => {
    const t = nearestToken(value, spaceScale);
    if (t === null) return null;
    if (t.d > 1) tell('round-space', area, 'round', words('classic.round-space.what', { what, from: pxWords(value), name: SPACE_WORDS[t.name], to: pxWords(t.px) }), words('classic.round-space.why'), '', nodes, null, place);
    return t.name;
  };

  // The widgets that list the blog, on a page: the box of their list (or the widget, showing none) as
  // the part that lists it. The widget's title stays as it is measured.
  const widgetRoles = new Map();
  function widgetRolesOf(page) {
    if (widgetRoles.has(page)) return widgetRoles.get(page);
    const out = new Map();
    for (const r of rangesOf(page, 'widget')) {
      const w = widgetById(r.arg);
      if (w === null || !WIDGET_PARTS.has(w.type)) continue;
      const items = (r.boxes.length === 1 ? r.boxes[0].kids : r.boxes).filter((k) => !offscreen(k));
      const title = items.find((k) => /^h[1-6]$/.test(k.tag) || hasCls(k, ['widget-title', 'widgettitle']));
      const rest = items.filter((k) => k !== title);
      (rest.length > 0 ? rest : r.boxes).forEach((k, i) => out.set(k, { type: 'widget', widget: w, first: i === 0 }));
    }
    widgetRoles.set(page, out);
    return out;
  }
  // The boxes holding a box with a role: laid out as boxes, never read as a run of words or a list.
  const holdersOf = (roleMap) => {
    const out = new Set();
    for (const n of roleMap.keys()) for (const a of ancestors(n)) out.add(a);
    return out;
  };

  // ---- converting one area's boxes
  // opts: skip (boxes left out), roles (box → its role in a layout: a part the server fills, the
  // sidebar, the row of the sidebar and the body, or a report), extra (a box of a layout's body with no
  // role is one post's or page's own: said, not written), kind (of layout).
  function converter(page, area, opts = {}) {
    const narrow = narrowOf(page);
    const inPart = area === 'header' || area === 'footer' || area === 'sidebar';
    const headings = [];
    const wRoles = widgetRolesOf(page);
    const roleOf = (n) => opts.roles?.get(n) ?? wRoles.get(n) ?? null;
    const holds = new Set([...holdersOf(wRoles), ...(opts.roles ? holdersOf(opts.roles) : [])]);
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
      const logo = inMarked(img, 'logo') || img.cls.includes('custom-logo');
      images.push({ url, alt, area, key: img.key, logo, page: page.name });
      use(img);
      if (logo) tell('logo', area, 'guess', words('classic.logo.what'), words('classic.logo.why'), words('classic.logo.next'), [img]);
      const said = url === '' ? NO_ADDRESS : url.replace(/-->/g, '--%3E');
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
      return [C(pictureFrom(said)), E('Image', props)];
    }

    // Inline words of a box: its own words in their places among its inline children's, as measured
    // (its texts: runsOf). Where the places are not known (a box measured before texts, or texts that do
    // not hold), its own words first, then its children's, said.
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
      const runs = n.runs ?? null;
      if (runs === null) {
        if (n.text !== '') add(T(n.text));
        if (n.text !== '' && n.kids.some((k) => !offscreen(k) && textOf(k) !== '')) tell('words-order', area, 'guess', words('classic.words-order.inline'), words('classic.words-order.inline-why'), words('classic.next.compare'), [n]);
      }
      // In the measured order: a run's spaces are its own (it joins as it is, and what comes after it
      // too; one space where two meet, none at a line break); between two children with no run, the
      // space is guessed as before.
      let glued = true;
      const push = (part) => {
        const last = out[out.length - 1];
        if (part.type === 'text' && last?.type === 'Br') part = T(part.value.replace(/^ +/, ''));
        if (part.type === 'text' && last?.type === 'text') last.value = `${last.value}${part.value}`.replace(/ {2,}/g, ' ');
        else out.push(part);
      };
      const place = (parts) => {
        if (runs === null) {
          for (const part of parts) add(part);
          return;
        }
        parts.forEach((part, i) => (i === 0 && !glued && out.length > 0 ? add(part) : push(part)));
        glued = false;
      };
      const runsAt = (i) => {
        for (const r of runs ?? []) {
          if (r.at !== i) continue;
          push(T(r.text));
          glued = true;
        }
      };
      for (let i = 0; i < n.kids.length; i++) {
        runsAt(i);
        const k = n.kids[i];
        if (offscreen(k)) continue;
        if (k.tag === 'br') {
          use(k);
          if (out.length > 0) {
            const last = out[out.length - 1];
            if (runs !== null && last.type === 'text') last.value = last.value.replace(/ +$/, '');
            out.push(E('Br'));
            glued = true;
          }
          continue;
        }
        const inner2 = inlineOf(k, { links: links && k.tag !== 'a' });
        if (inner2.length === 0) continue;
        if (k.tag === 'a' && links) {
          const t = linkTarget(k.attrs.href, home, page.box.url);
          if (t.href) {
            place([E('Link', { href: t.href }, inner2)]);
            continue;
          }
          tell('link', area, 'skip', words('classic.link.what', { text: shown(textOf(k)) }), clauses(t.refused, words('classic.link.unlinked')), words('classic.link.next'), [k]);
        } else if (['strong', 'b'].includes(k.tag)) {
          place([E('Strong', {}, inner2)]);
          continue;
        } else if (['em', 'i'].includes(k.tag)) {
          place([E('Em', {}, inner2)]);
          continue;
        } else if (k.tag === 'small') {
          place([E('Small', {}, inner2)]);
          continue;
        }
        place(inner2);
      }
      runsAt(n.kids.length);
      while (out.length > 0 && out[out.length - 1].type !== 'text' && out[out.length - 1].type === 'Br') out.pop();
      if (runs !== null) {
        // The words' spaces at the box's start and end, cut (as the measuring cuts them).
        if (out[0]?.type === 'text') out[0].value = out[0].value.replace(/^ +/, '');
        if (out[out.length - 1]?.type === 'text') out[out.length - 1].value = out[out.length - 1].value.replace(/ +$/, '');
        return out.filter((x) => x.type !== 'text' || x.value !== '');
      }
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
        if (t && t.d > 1) tell('round-size', area, 'round', words('classic.round-size.what', { from: pxWords(size), name: TEXT_SIZE_WORDS[t.name], to: pxWords(t.px) }), words('classic.round-size.why'), '', [n]);
      }
      const ink = colorWords(n);
      const refWords = textRef(n);
      if (ink && refWords && ink !== refWords && chroma(ink) <= 24) {
        const g = groundOf(n);
        if (ratio(ink, g) < ratio(refWords, g)) props.tone = 'muted';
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
        let at = level[1];
        if (opts.kind && at === '1') {
          // A layout holds no heading 1 (the page's title is the page's own, or the post's PostTitle).
          tell('heading1', area, 'guess', words('classic.heading1.what', { text: shown(textOf(n), 20) }), words('classic.heading1.why'), '', [n]);
          at = '2';
        }
        return E('Heading', { level: at, align: ta === 'center' ? 'center' : ['right', 'end'].includes(ta) ? 'end' : null }, kids);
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
      // (Read aloud: plainLabel, as a sidebar's; the server takes no name that turns or hides words.)
      const label = plainLabel(n.attrs['aria-label'] ?? '') || plainLabel(location?.label ?? '') || plainLabel(menu?.name ?? '') || (area === 'header' ? HEADER_MENU_LABEL : FOOTER_MENU_LABEL);
      const items = [];
      if (menu) {
        const top = (Array.isArray(menu.items) ? menu.items : []).filter((it) => it.parent === 0).sort((a, b) => a.order - b.order);
        const sub = (Array.isArray(menu.items) ? menu.items : []).filter((it) => it.parent !== 0);
        for (const it of top) {
          const named = cleanWords(it.title);
          const t = linkTarget(it.url, home, page.box.url);
          const seen = links.filter((a) => textOf(a) === named || linkTarget(a.attrs.href, home, page.box.url).href === t.href);
          seen.forEach(useAll);
          if (!t.href || named === '') {
            tell('menu-link', area, 'skip', words('classic.menu-link.what', { item: named === '' ? NO_NAME : shown(named) }), clauses(t.refused ?? words('classic.menu-link.no-name'), words('classic.menu-link.left-out')), words('classic.menu-link.next'), seen);
            continue;
          }
          items.push([t.href, named]);
        }
        if (sub.length > 0) tell('menu-sub', area, 'skip', words('classic.menu-sub.what', { items: listed(sub.map((it) => quoted(shown(cleanWords(it.title), 20)))) }), words('classic.menu-sub.why'), words('classic.menu-sub.next'), [...walk(n)].filter((x) => x.tag === 'a' && sub.some((it) => cleanWords(it.title) === textOf(x))));
        const extra = links.filter((a) => !used.get(page.name)?.has(a.key) && !reportedKeys.get(page.name)?.has(a.key));
        if (extra.length > 0) tell('menu-extra', area, 'skip', words('classic.menu-extra.what', { items: listed(extra.map((a) => quoted(shown(textOf(a), 20)))) }), words('classic.menu-extra.why'), words('classic.menu-link.next'), extra);
      } else {
        for (const a of links) {
          const named = textOf(a);
          const t = linkTarget(a.attrs.href, home, page.box.url);
          if (!t.href || named === '') {
            tell('menu-link', area, 'skip', words('classic.menu-link.what', { item: named === '' ? NO_NAME : shown(named) }), clauses(t.refused ?? words('classic.menu-link.no-name'), words('classic.menu-link.left-out')), words('classic.menu-link.next'), [a]);
            continue;
          }
          useAll(a);
          items.push([t.href, named]);
        }
      }
      for (const x of walk(n)) if (!SHOWING.has(x.tag) && x.text === '') use(x);
      const seenHref = new Set();
      const kept = items.filter(([h]) => !seenHref.has(h) && seenHref.add(h));
      if (kept.length > MAX_NAV) tell('menu-many', area, 'skip', words('classic.menu-many.what', { count: kept.length - MAX_NAV }), words('classic.menu-many.why', { max: MAX_NAV }), '', [n]);
      if (kept.length === 0) return null;
      // Folding on a phone: the same box at 375px holds a button that opens it, or the menu is hidden.
      let fold = area === 'header' ? 'menu' : 'list';
      if (narrow !== null) {
        const there = narrow.byKey.get(n.key) ?? null;
        const ids = new Set([...walk(n)].map((x) => x.id).filter(Boolean));
        const toggle = togglesOf(narrow).some((x) => ids.has(x.attrs['aria-controls']) || (there && within(x, there)));
        fold = toggle ? 'menu' : there && [...walk(there)].some((x) => x.tag === 'a') ? 'list' : fold;
      } else if (opts.firstNav !== false) {
        tell('nav-narrow', area, 'guess', words('classic.nav-narrow.what', { menu: shown(label, 20) }), fold === 'menu' ? words('classic.nav-narrow.button') : words('classic.nav-narrow.list'), '', [n]);
      }
      return E('Nav', { 'aria-label': label, narrow: fold, current: 'auto' }, kept.slice(0, MAX_NAV).map(([h, w]) => E('NavLink', { href: h }, [T(w)])));
    }

    // A box with a role (§3.7.7): the part standing for it, the sidebar, the row, or what is said of it.
    function placeRole(n, role) {
      switch (role.type) {
        case 'part': {
          fillAll(n, role.part);
          if (role.dup) return [];
          if (role.part === 'PostList') {
            const v = role.view;
            tell('post-list', area, 'guess', words('classic.post-list.what', { look: lookWords(v.props) }), sentences(words('classic.part.made', { part: PART_WORDS.list }), v.notes, words('classic.part.look')), '', [], null, n);
            if (v.many) tell('list-columns', area, 'round', words('classic.list-columns.what', { columns: v.many }), words('classic.list-columns.why'), '', [n]);
          }
          if (role.part === 'RecentPosts' && role.recent) {
            // The posts measured are not kept: the part shows the site's latest (B14).
            const r = role.recent;
            const how = r.props.view === 'titles' ? words('classic.view.titles') : lookWords(r.props);
            tell('front-recent', area, 'guess', words('classic.front-recent.what', { count: r.measured, look: how }), sentences(words('classic.part.made-count', { part: PART_WORDS.recent, count: r.count }), words('classic.front-recent.latest'), r.notes, words('classic.part.look')), '', [], null, n);
          }
          return [E(role.part, role.props ?? {})];
        }
        case 'widget': {
          const w = widgetPart(role.widget);
          fillAll(n, w.part);
          if (!role.first) return [];
          tell('widget-part', area, 'guess', words('classic.widget-part.what', { widget: shown(cleanWords(role.widget.name || role.widget.type), 30), part: w.words }), sentences(w.count === null ? words('classic.part.made', { part: w.words }) : words('classic.part.made-count', { part: w.words, count: w.count }), w.notes, words('classic.part.look')), '', [], null, n);
          return [E(w.part, w.props)];
        }
        case 'report':
          tell(role.code, area, 'skip', role.title, role.why, role.next, [n]);
          return [];
        case 'sidebar':
          if (role.name === null) {
            tell('sidebar-missing', area, 'skip', words('classic.area.sidebar'), words('classic.sidebar-missing.why'), words('classic.sidebar-missing.next'), [n]);
            return [];
          }
          return [E('Aside', { 'aria-label': role.label }, [E('Part', { name: role.name })])];
        case 'none':
          return [];
        case 'row':
          return rowOf(n, role);
        default:
          return [];
      }
    }

    // The sidebar beside the page's own text: a grid of two columns at the nearest ratio, the sidebar
    // where it stood (§3.7.7). Other boxes in the row are said.
    function rowOf(n, role) {
      use(n);
      const mainOut = convert(role.main);
      const cell = mainOut.length === 1 && mainOut[0].type === 'Stack' ? mainOut[0] : E('Stack', {}, mainOut);
      for (let x = role.side; x !== role.sidebar; x = x.kids.find((k) => within(role.sidebar, k))) use(x);
      const aside = placeRole(role.sidebar, roleOf(role.sidebar));
      const sideFirst = role.side.rect.x < role.main.rect.x;
      const [left, right] = sideFirst ? [role.side, role.main] : [role.main, role.side];
      const cols = columnSizes(left.rect.w, right.rect.w);
      if (cols.off > RULES.edge) tell('round-columns', area, 'round', words('classic.round-columns.what', { left: pxWords(left.rect.w), right: pxWords(right.rect.w), to: cols.words }), words('classic.round-columns.why'), '', [], null, n);
      const props = { columns: 2, sizes: cols.sizes };
      const gap = spaceOf(Math.max(0, right.rect.x - (left.rect.x + left.rect.w)), words('classic.gap.columns'), [], area, n);
      if (gap !== null && gap !== 'md') props.gap = gap;
      for (const k of n.kids) {
        if (k === role.main || k === role.side || offscreen(k) || ![...walk(k)].some(shows)) continue;
        tell('layout-extra', area, 'skip', quoted(shown(textOf(k) || k.tag)), words('classic.layout-extra.beside'), words('classic.layout-extra.next'), [k]);
      }
      if (sideFirst) {
        // WGE's grid is one column on a phone, its first cell on top: the sidebar above the text.
        const there = narrowOf(page)?.byKey.get(role.sidebar.key) ?? null;
        const mainThere = narrowOf(page)?.byKey.get(role.main.key) ?? null;
        const below = there && mainThere && there.rect.y >= mainThere.rect.y + mainThere.rect.h - RULES.edge;
        tell('sidebar-left', area, 'guess', words('classic.sidebar-left.what'), below ? words('classic.sidebar-left.above-was-below') : words('classic.sidebar-left.above'), words('classic.sidebar-left.next'), [], null, role.side);
      }
      return [E('Grid', props, sideFirst ? [...aside, cell] : [cell, ...aside])];
    }

    // One box as blocks (comments and parts), or [] when it is left out (and said).
    function convert(n) {
      if (opts.skip?.has(n)) return [];
      if (offscreen(n)) {
        if ([...walk(n)].some(shows)) tell('hidden', area, 'skip', words('classic.hidden.what', { text: shown(textOf(n) || n.tag) }), words('classic.hidden.why'), '', [n]);
        return [];
      }
      const role = roleOf(n);
      if (role !== null) return placeRole(n, role);
      if (holds.has(n)) return boxes(n);
      if (opts.extra?.(n)) {
        if ([...walk(n)].some(shows)) {
          tell('layout-extra', area, 'skip', quoted(shown(textOf(n) || n.tag)), changesWhy(opts.kind), changesNext(opts.kind), [n]);
          return [];
        }
        use(n);
        return [];
      }
      if (slider(n)) {
        tell('slider', area, 'choose', words('classic.slider.what'), words('classic.slider.why'), words('classic.slider.next'), [n]);
        return [];
      }
      const widget = rangesWith(n).find((r) => r.name === 'widget');
      if (widget) {
        const w = (widgets?.areas ?? []).flatMap((a2) => a2.widgets ?? []).find((x) => x.id === widget.arg) ?? null;
        if (w && !PLAIN_WIDGETS.has(w.type) && !WIDGET_PARTS.has(w.type)) {
          if (widget.boxes[0] !== n) return [];
          tell('widget', area, 'skip', words('classic.widget.what', { widget: shown(cleanWords(w.name || w.type), 30) }), words('classic.widget.why'), WIDGET_NEXT[w.type] ?? words('classic.widget.next'), widget.boxes);
          return [];
        }
      }
      if (n.tag === 'form') {
        tell('form', area, 'skip', textOf(n) ? words('classic.form.named', { text: shown(textOf(n)) }) : words('classic.form.what'), words('classic.form.why'), words('classic.form.next'), [n]);
        return [];
      }
      if (['iframe', 'object', 'embed', 'video', 'audio', 'canvas'].includes(n.tag)) {
        tell('embed', area, 'skip', n.attrs.src ? words('classic.embed.at', { tag: n.tag, address: shown(cleanWords(n.attrs.src), 60) }) : words('classic.embed.what', { tag: n.tag }), words('classic.embed.why'), words('classic.embed.next'), [n]);
        return [];
      }
      if (['svg', 'button', 'input', 'select', 'textarea'].includes(n.tag)) {
        const said = shown(textOf(n));
        const what = n.tag === 'svg' ? (said === '' ? words('classic.control.icon') : words('classic.control.icon-named', { text: said })) : said === '' ? words('classic.control.field') : words('classic.control.field-named', { text: said });
        tell('control', area, 'skip', what, words('classic.control.why'), '', [n]);
        return [];
      }
      if (!n.band && !['none', ''].includes(st(n, 'backgroundImage'))) {
        tell('bg-image', area, 'skip', words('classic.bg-image.what'), words('classic.bg-image.why'), words('classic.bg-image.next'), [n]);
      }
      if (n.tag === 'img') return picture(n, n.parent?.tag === 'a' ? n.parent : null);
      const menu = rangesWith(n).find((r) => r.name === 'menu' && r.boxes[0] === n);
      if (menu) {
        const nav = navNode(n, menu);
        return nav ? [nav] : [];
      }
      if (rangesWith(n).some((r) => r.name === 'menu')) return [];
      if (n.tag === 'nav' || n.attrs.role === 'navigation') {
        const inside = rangesOf(page, 'menu').find((r) => within(r.parent, n));
        const nav = navNode(n, inside ?? null);
        return nav ? [nav] : [];
      }
      if (n.tag === 'a' && !buttonish(n) && textOf(n) === '' && n.kids.length === 1 && n.kids[0].tag === 'img') {
        use(n);
        return picture(n.kids[0], n);
      }
      if (buttonish(n)) {
        const t = linkTarget(n.attrs.href, home, page.box.url);
        const caption = textOf(n);
        useAll(n);
        if (!t.href) {
          tell('link', area, 'skip', words('classic.button.what', { text: shown(caption) }), clauses(t.refused, words('classic.button.unlinked')), words('classic.button.next'), [n]);
          return [E('Text', {}, [T(caption)])];
        }
        const g = ownGround(n);
        const props = { href: t.href };
        if (g === null || g !== roles.primary) props.variant = 'secondary';
        return [E('Button', props, [T(caption)])];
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
      return boxes(n);
    }

    // A box laid out as the boxes in it, after its own words (or before them: as measured).
    function boxes(n) {
      use(n);
      const laid = layout(n);
      if (n.text === '') return laid;
      // Its words all before its boxes, or after them, or both, as measured (texts): there, nothing said.
      // Words between its boxes (which the layout may set in rows and columns): first, said, as before.
      const runs = n.runs ?? null;
      if (runs !== null && runs.every((r) => r.at === 0 || r.at === n.kids.length)) {
        const props = textProps(n);
        const said = (at) => cleanWords(runs.filter((r) => r.at === at).map((r) => r.text).join(''));
        const before = said(0);
        const after = said(n.kids.length);
        return [...(before ? [E('Text', props, [T(before)])] : []), ...laid, ...(after ? [E('Text', { ...props }, [T(after)])] : [])];
      }
      // A box's own words beside its boxes: their order is not measured, so the words go first.
      tell('words-order', area, 'guess', words('classic.words-order.boxes'), words('classic.words-order.boxes-why'), words('classic.next.compare'), [n]);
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
        tell('gap-split', area, 'guess', words('classic.gap.what', { gaps: listed(gaps.map(pxWords)) }), words('classic.gap.split'), '', [node]);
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
              tell('choose-align', area, css ? 'guess' : 'choose', words('classic.align.menu', { text: shown(textOf(it.n), 30) }), sentences(words('classic.align.undecided', { left: pxWords(w.left), right: pxWords(w.right) }), css === 'center' ? words('classic.align.by-theme-center') : css ? words('classic.align.by-theme-end') : words('classic.align.left')), words('classic.align.next'), [it.n]);
              if (css) return { ...it, where: { at: css, off: 0 } };
            }
          }
        }
        return { ...it, where };
      });
      for (const it of placed) {
        if (it.where.at === 'center' && Math.abs(it.where.off) >= 1 && !it.where.text) tell('center', area, 'guess', words('classic.align.off-center', { off: pxWords(Math.abs(it.where.off)) }), words('classic.align.off-center-why', { max: RULES.center }), '', [it.n]);
        if (it.where.at === 'unknown') tell('choose-align', area, 'choose', words('classic.align.what', { text: shown(textOf(it.n) || it.n.tag) }), sentences(words('classic.align.none', { left: pxWords(it.where.left), right: pxWords(it.where.right) }), words('classic.align.left')), words('classic.align.next'), [it.n]);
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
        const gap = group.gap === null ? null : spaceOf(group.gap, words('classic.gap.one'), [node], area);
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
        tell('choose-align', area, 'choose', words('classic.align.row', { text: shown(textOf(node)) }), sentences(words('classic.align.undecided', { left: pxWords(all.x - box.x), right: pxWords(box.x + box.w - all.x - all.w) }), css ? words('classic.align.by-theme') : words('classic.align.left')), words('classic.align.next'), [node]);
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
        if (g.parts.some((p) => typeof p !== 'number')) tell('gap-uneven', area, 'guess', words('classic.gap.across-what', { gaps: listed(gaps.map(pxWords)) }), words('classic.gap.uneven'), '', [node]);
        const gap = spaceOf(median(gaps), words('classic.gap.across'), [node], area);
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
      if (columns > 6) tell('grid-many', area, 'skip', words('classic.grid.many', { columns }), words('classic.grid.many-why'), '', [node]);
      const gaps = colGaps.length > 0 ? colGaps : rowGaps;
      // The theme's own gap when it says one (cells left out leave wider gaps between those kept).
      const css = ['grid', 'inline-grid', 'flex'].includes(st(node, 'display')) ? px(st(node, 'columnGap')) : null;
      if (gaps.length > 0 || css) {
        const g = groupGaps(gaps);
        if (css === null && g.parts.some((p) => typeof p !== 'number')) tell('gap-uneven', area, 'guess', words('classic.gap.what', { gaps: listed(gaps.map(pxWords)) }), words('classic.gap.uneven'), '', [node]);
        const gap = spaceOf(css ?? median(gaps), words('classic.gap.one'), [node], area);
        if (gap !== null && gap !== 'md') props.gap = gap;
      }
      // On a phone WGE's grid is one column: said when the theme kept more.
      const there = narrow?.byKey.get(node.key);
      if (there) {
        const kids = there.kids.filter((k) => !offscreen(k));
        if (rowsOf(kids.map((k) => ({ n: k, rect: k.rect }))).some((row) => row.length > 1)) {
          tell('grid-narrow', area, 'guess', words('classic.grid.narrow', { columns }), words('classic.grid.narrow-why'), '', [node]);
        }
      }
      const cells = sorted.map((it) => (it.out.length === 1 ? it.out[0] : E('Stack', {}, it.out)));
      const grid = E('Grid', props, cells);
      return Object.keys(extra).length > 0 ? [E('Stack', extra, [grid])] : [grid];
    }

    function rowsOf(items) {
      const sorted = [...items].sort((a, b) => a.rect.y - b.rect.y || a.rect.x - b.rect.x);
      const rows = [];
      // The last row's top and bottom, kept as it grows (not measured again for each box: a row of
      // thousands of boxes stopped the screen; the review of E3a, L1).
      let top = 0;
      let bottom = 0;
      for (const it of sorted) {
        const row = rows[rows.length - 1];
        if (row && Math.min(bottom, it.rect.y + it.rect.h) - Math.max(top, it.rect.y) > 1) {
          row.push(it);
          top = Math.min(top, it.rect.y);
          bottom = Math.max(bottom, it.rect.y + it.rect.h);
          continue;
        }
        rows.push([it]);
        top = it.rect.y;
        bottom = it.rect.y + it.rect.h;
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
        tell('card-look', area, 'guess', words('classic.card.what'), words('classic.card.why', { color: ownGround(n) }), '', [n]);
      } else if (ownGround(n) !== null && ownGround(n) !== groundOf(n.parent ?? n) && !n.band) {
        tell('bg-box', area, 'skip', words('classic.bg-box.what', { color: ownGround(n) }), words('classic.bg-box.why'), '', [n]);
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

    return { convert, layout, headings, skip: opts.skip ?? null, role: roleOf };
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
      && k.attrs.role !== 'navigation' && !slider(k) && !rangesWith(k).some((r) => r.name !== 'content');
  }

  // ---- a band as a section (§2.4 7)
  function sectionOf(band, conv, area, column = null) {
    const page = band.page;
    const props = {};
    const where = WHERE_WORDS[area] ?? WHERE_WORDS.section;
    // A box with a role in a layout is not a box that only holds others.
    const plainHere = (k) => plainBox(k) && conv.role(k) === null;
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
      if (roles[role] && roles[role] !== g) tell('bg-differs', area, 'guess', words('classic.bg-differs.what', { where, color: g }), words('classic.bg-differs.why', { role: ROLE_WORDS[bg], color: roles[role] }), '', [band]);
    }
    if (st(band, 'backgroundImage') !== 'none' && st(band, 'backgroundImage') !== '') tell('bg-image', area, 'skip', words('classic.bg-image.of', { where }), words('classic.bg-image.why'), words('classic.bg-image.next'), [band]);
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
      tell('padding-uneven', area, 'round', words('classic.padding.uneven', { where, top: pxWords(top), bottom: pxWords(bottom) }), words('classic.padding.uneven-why'), '', [band]);
    }
    const pad = nearestToken(room, spaceScale);
    if (pad !== null) {
      if (pad.d > 1) tell('round-space', area, 'round', words('classic.padding.rounded', { where, from: pxWords(room), name: SPACE_WORDS[pad.name], to: pxWords(pad.px) }), words('classic.padding.rounded-why'), '', [band]);
      if (pad.name !== 'lg') props.padding = pad.name;
    }
    // The column: the band's own children when they stand evenly in it, else its inside.
    let inside = column;
    let node = band;
    for (let i = 0; i < 8 && inside === null && plainHere(band); i++) {
      const flow = node.kids.filter((k) => !offscreen(k) && !conv.skip?.has(k));
      // Only a box that merely wraps others: not one with words of its own, a run of words, a
      // menu, a slider, a marked part or one standing out.
      const wraps = (k) => ownGround(k) === null && plainHere(k);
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
        if (t.d > RULES.edge) tell('round-width', area, 'round', words('classic.round-width.what', { where, from: pxWords(widthPxNow), name: WIDTH_WORDS[t.name], to: pxWords(t.px) }), words('classic.round-width.why'), '', [band]);
      }
    }
    let blocks;
    if (plainHere(band)) {
      mark(used, band);
      for (let x = band; x !== node; x = x.kids.find((k) => within(node, k))) mark(used, x);
      blocks = conv.layout(node, inside);
    } else blocks = conv.convert(band);
    return blocks.length > 0 ? E('Section', props, blocks) : null;
  }

  // ---- a part (header or footer) or the top: its blocks written and read again
  const head = C(madeFrom(/^\d{4}-\d{2}-\d{2}$/.test(date) ? date : ''));
  // check: the rule the server holds the source to when it is saved (a layout's kind, a part's), or null.
  function finish(area, blocks, sections = null, page = null, before = null, check = null) {
    if (blocks.length === 0) return null;
    const src = writer.write([head, ...blocks]);
    let problem = writer.check(src);
    if (problem === null && check !== null) problem = check(writer.parse(src));
    if (problem) {
      const added = page && before ? rollback(page, before) : [];
      tell('source', area, 'skip', AREA_WORDS[area], words('classic.source.why', { detail: problem.code }), words('classic.source.next'), added);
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
      const before = snapshot(ref);
      const conv = converter(ref, 'header');
      const skipLink = skipLinkOf(ref, r);
      if (skipLink) use(skipLink);
      const blocks = [E('SkipLink', {}, [T(skipLink ? skipLink.text : SKIP_LABEL)])];
      for (const b of r.header) {
        const s = sectionOf(b, conv, 'header');
        if (s) blocks.push(s);
      }
      if (conv.headings.length > 0) tell('heading-in-part', 'header', 'guess', words('classic.heading-in-part.what', { headings: listed(conv.headings.map((h) => quoted(shown(textOf(h), 20)))) }), words('classic.heading-in-part.why'), '', conv.headings);
      header = finish('header', blocks, null, ref, before);
    } else if (ref) tell('no-header', 'header', 'skip', words('classic.area.header'), words('classic.no-header.why'), words('classic.no-header.next'), []);
    if (r.footer.length > 0) {
      const before = snapshot(ref);
      const conv = converter(ref, 'footer');
      const blocks = [];
      for (const b of r.footer) {
        const s = sectionOf(b, conv, 'footer');
        if (s) blocks.push(s);
      }
      if (conv.headings.length > 0) tell('heading-in-part', 'footer', 'guess', words('classic.heading-in-part.what', { headings: listed(conv.headings.map((h) => quoted(shown(textOf(h), 20)))) }), words('classic.heading-in-part.why'), '', conv.headings);
      footer = finish('footer', blocks, null, ref, before);
    } else tell('no-footer', 'footer', 'skip', words('classic.area.footer'), words('classic.no-footer.why'), words('classic.no-footer.next'), []);
  }

  step(0.52);

  // ---- the layouts (E2b, §3.7.7): the sidebars as parts first, then the frame of each kind of page
  const frontShowsPosts = site?.front?.show === 'posts';
  const layoutPages = {
    post: pages['single-1280'] ?? null,
    posts: postsPage,
    page: pages['page-1280'] ?? null,
    front: frontShowsPosts ? null : pages['front-1280'] ?? null,
  };
  const KINDS = Object.keys(layoutPages);
  // Each page's sidebar: the widget area's (by its mark), else the landmark's or the name's.
  const sidebarAt = new Map();
  for (const kind of KINDS) {
    const p = layoutPages[kind];
    if (!p || sidebarAt.has(p)) continue;
    const sb = middleOf(regions.get(p)).map((b) => sidebarOf(p, b)).find(Boolean) ?? null;
    sidebarAt.set(p, sb === null ? null : { ...sb, nodes: sb.node ? [sb.node] : sb.boxes, key: sb.area ?? '' });
  }
  // The sidebars as parts (§3.7.6): one for each widget area, from the first page that shows it (a
  // post's, else a list's, a page's, the top page's). The same sidebar on another page is read again
  // quietly, and said where it differs.
  const sidebarParts = new Map();
  const sidebars = [];
  for (const [p, sb] of sidebarAt) {
    if (sb === null) continue;
    // Its name: the part's name to show and its Aside's aria-label (plainLabel: nothing that turns or hides words).
    const label = plainLabel(sb.node?.attrs['aria-label'] ?? '') || plainLabel((widgets?.areas ?? []).find((a) => a.id === sb.area)?.name ?? '') || SIDEBAR_LABEL;
    const known = sidebarParts.get(sb.key);
    const before = snapshot(p);
    const conv = converter(p, 'sidebar');
    const node = sb.node ?? { ...sb.nodes[0].parent, kids: sb.nodes, rect: union(sb.nodes.map((x) => x.rect)), b: { s: {} } };
    if (sb.node) use(sb.node);
    const blocks = conv.layout(node);
    if (known === undefined) {
      const name = sidebarParts.size === 0 ? 'sidebar' : `sidebar-${sidebarParts.size + 1}`;
      if (conv.headings.length > 0) tell('heading-in-part', 'sidebar', 'guess', words('classic.heading-in-part.what', { headings: listed(conv.headings.map((h) => quoted(shown(textOf(h), 20)))) }), words('classic.heading-in-part.why'), '', conv.headings);
      const made = finish('sidebar', blocks, null, p, before, (doc) => templates.templateProblem(doc, null) ?? partsOf.definitionProblem(doc));
      sidebarParts.set(sb.key, { name: made ? name : null, label, source: made?.source ?? null, page: p });
      if (made) sidebars.push({ name, title: label, area: sb.area, source: made.source, page: p.name });
      continue;
    }
    const again = blocks.length > 0 ? writer.write([head, ...blocks]) : null;
    lines.length = before.lines;
    images.length = before.images;
    if (known.source === null || again !== known.source) {
      rollback(p, before);
      tell('sidebar-differs', 'sidebar', 'guess', words('classic.sidebar-differs.what', { page: PAGE_WORDS[p.kind] }), words('classic.sidebar-differs.why', { page: PAGE_WORDS[known.page.kind] }), words('classic.next.edit-after'), sb.nodes);
    }
  }

  // The frame of one kind of page from its measured page (§3.7.7), or null (said).
  function layoutOf(kind, p) {
    const area = `layout-${kind}`;
    const title = AREA_WORDS[area];
    const r = regions.get(p);
    const middle = middleOf(r);
    const sb = sidebarAt.get(p) ?? null;
    const sideNodes = sb?.nodes ?? [];
    const inSidebar = (n) => sideNodes.some((x) => within(n, x));
    const roleMap = new Map();
    // The page's own text, and the posts of a list.
    const content = kind === 'posts' ? [] : contentOf(p).filter((n) => middle.some((b) => within(n, b)) && !inSidebar(n));
    content.forEach((n, i) => roleMap.set(n, { type: 'part', part: 'Content', dup: i > 0 }));
    let list = null;
    if (kind === 'posts') {
      list = postListOf(p, middle, inSidebar);
      if (list !== null) roleMap.set(list.node, { type: 'part', part: 'PostList', ...postListProps(list) });
    }
    const anchor = kind === 'posts' ? list?.node : content[0];
    if (!anchor) {
      tell(kind === 'posts' ? 'no-list' : 'no-content', area, 'skip', title, kind === 'posts' ? words('classic.no-layout.no-list') : words('classic.no-layout.no-content'), words('classic.no-layout.next'), p.kind === 'front' ? [] : middle, p.name);
      return null;
    }
    if (sb !== null) {
      const part = sidebarParts.get(sb.key);
      sideNodes.forEach((n, i) => roleMap.set(n, i === 0 ? { type: 'sidebar', name: part?.name ?? null, label: part?.label ?? SIDEBAR_LABEL } : { type: 'none' }));
    }
    // The top page's lists of the latest posts (§3.7.7, B14): the posts are WordPress's when it was
    // measured, so RecentPosts (the site's latest) stands for each; outside the page's own text and the sidebar.
    let moreRecent = false;
    if (kind === 'front') {
      const recent = recentListsOf(p, middle, (n) => inSidebar(n) || content.some((c) => within(n, c) || within(c, n)));
      for (const news of recent.lists) roleMap.set(news.node, { type: 'part', part: 'RecentPosts', props: news.props, recent: news });
      moreRecent = recent.more;
    }
    // What else a kind of page shows (§3.7.7); one post's or page's own boxes are said (DYNAMIC).
    const siteHref = (a) => {
      const t = linkTarget(a.attrs.href, home, p.box.url);
      return t.href?.startsWith('/') ? t.href : null;
    };
    const termOf = (a) => {
      const h = siteHref(a);
      return h === null ? null : /(^|\/)category\//.test(h) ? 'categories' : /(^|\/)tag\//.test(h) ? 'tags' : null;
    };
    const navish = (n, names) => (n.tag === 'nav' || n.attrs.role === 'navigation' || hasCls(n, names)) && !rangesOf(p, 'menu').some((m) => within(m.parent, n) || within(n, m.parent));
    const once = new Set();
    const first = (what) => !once.has(what) && once.add(what);
    const visit = (n) => {
      if (roleMap.has(n) || offscreen(n)) return;
      if (kind !== 'front') {
        const names = [n.id, ...n.cls].filter((c) => c && !POST_CLASS.test(c)).concat(cleanWords(n.attrs['aria-label'] ?? '') || []);
        const d = DYNAMIC.find((x) => names.some((c) => x.test.test(c)));
        if (d) {
          roleMap.set(n, { type: 'report', code: d.code ?? 'layout-extra', title: d.title, why: d.why ?? changesWhy(kind), next: d.code ? '' : changesNext(kind) });
          return;
        }
      }
      if (kind === 'post') {
        if (n.tag === 'h1') return roleMap.set(n, { type: 'part', part: 'PostTitle', dup: !first('title') });
        if (n.tag === 'time') return roleMap.set(n, { type: 'part', part: 'PostDate', dup: !first('date') });
        const term = n.tag === 'a' ? termOf(n) : null;
        if (term !== null) return roleMap.set(n, { type: 'part', part: 'PostTerms', props: { kind: term }, dup: !first(term) });
        if (!once.has('pager') && navish(n, POST_NAV) && (hasCls(n, POST_NAV) || n.rect.y >= anchor.rect.y + anchor.rect.h - RULES.edge)) return roleMap.set(n, { type: 'part', part: 'PostPager', dup: !first('pager') });
        if (navish(n, [])) return roleMap.set(n, { type: 'report', code: 'layout-extra', title: quoted(shown(textOf(n) || n.tag)), why: changesWhy('post'), next: changesNext('post') });
      } else if (kind === 'posts') {
        if (n.tag === 'h1' || hasCls(n, LIST_TITLE)) return roleMap.set(n, { type: 'part', part: 'ListTitle', dup: !first('title') });
        if (hasCls(n, LIST_TEXT)) return roleMap.set(n, { type: 'part', part: 'ListTitle', dup: true });
        if (navish(n, PAGINATION)) return roleMap.set(n, { type: 'report', code: 'pagination', title: words('classic.pagination.what'), why: words('classic.pagination.why'), next: '' });
      } else if (kind === 'page' && n.tag === 'h1' && first('title')) {
        // A page's title is the first heading of its own text in WGE (wp-import.md §2.4).
        return roleMap.set(n, { type: 'part', part: 'Content', dup: true });
      } else if (kind === 'front' && n.tag === 'h1' && frontTitle !== '' && cleanWords(textOf(n)) === frontTitle && first('title')) {
        // So is the top page's, when WordPress's front page is a page: the top page's text is that page's
        // (the import of the posts and pages), its title its first heading 1 (§3.12, 2). Not written again.
        return roleMap.set(n, { type: 'part', part: 'Content', dup: true });
      }
      n.kids.forEach(visit);
      return null;
    };
    middle.forEach(visit);
    // The sidebar beside the page's own text: the row they stand in.
    let position = sb === null ? null : 'below';
    if (sideNodes.length > 0) {
      const mine = new Set([anchor, ...ancestors(anchor)]);
      let row = sideNodes[0].parent;
      while (row && !mine.has(row)) row = row.parent;
      const toward = (n) => {
        let x = n;
        while (x.parent !== row) x = x.parent;
        return x;
      };
      const main = row ? toward(anchor) : null;
      const side = row ? toward(sideNodes[0]) : null;
      if (row && main !== side && !roleMap.has(row) && Math.min(main.rect.y + main.rect.h, side.rect.y + side.rect.h) > Math.max(main.rect.y, side.rect.y)
        && (side.rect.x >= main.rect.x + main.rect.w - RULES.edge || side.rect.x + side.rect.w <= main.rect.x + RULES.edge)) {
        roleMap.set(row, { type: 'row', main, side, sidebar: sideNodes[0] });
        position = side.rect.x < main.rect.x ? 'start' : 'end';
      }
    }
    // The bands between a page's header and footer that are the same on another page are the theme's
    // own (a band before the footer): kept. Others with no part of the kind are one page's: said.
    const others = new Set(wide1280.filter((q) => q !== p).flatMap((q) => middleOf(regions.get(q)).map(signature)));
    const fixed = kind === 'front' ? [] : middle.filter((b) => others.has(signature(b)));
    const before = snapshot(p);
    // More lists of the latest posts than the top page makes RecentPosts: the rest as measured (said once).
    if (moreRecent) tell('front-recent-many', area, 'guess', words('classic.front-recent.more', { from: MAX_FRONT_RECENT + 1 }), words('classic.front-recent.more-why', { max: MAX_FRONT_RECENT, from: MAX_FRONT_RECENT + 1 }), words('classic.front-recent.more-next'), [], p.name);
    const conv = converter(p, area, { roles: roleMap, kind, extra: kind === 'front' ? null : (n) => !fixed.some((b) => within(n, b)) });
    const split = splitBands(p, middle);
    gapsAbove([...r.header, ...split, ...r.footer]);
    const blocks = [];
    const rowNode = [...roleMap].find(([, v]) => v.type === 'row')?.[0] ?? null;
    for (const b of split) {
      const held = [...roleMap.keys()].some((n) => within(n, b));
      if (kind !== 'front' && !held && !fixed.some((x) => within(b, x))) {
        if ([...walk(b)].some(shows)) tell('layout-extra', area, 'skip', quoted(shown(textOf(b) || b.tag)), changesWhy(kind), changesNext(kind), [b]);
        continue;
      }
      // A band that only holds the row: the grid at the top of the page (as §3.7.1), not in a section.
      if (rowNode !== null && within(rowNode, b) && wrapsTo(b, rowNode)) {
        for (let x = b; x !== rowNode; x = x.kids.find((k) => within(rowNode, k))) use(x);
        blocks.push(...conv.convert(rowNode));
        continue;
      }
      const sec = sectionOf(b, conv, area);
      if (sec) blocks.push(...liftContent(sec));
    }
    // A post's layout holds its title once (PostTitle): when none was found, before its text, said.
    if (kind === 'post' && !once.has('title')) {
      insertBefore(blocks, 'Content', E('PostTitle'));
      tell('no-title', area, 'guess', words('classic.no-title.what'), words('classic.no-title.why'), '', [], p.name);
    }
    const quiet = (code, why) => {
      lines.length = before.lines;
      images.length = before.images;
      tell(code, area, 'skip', title, why, '', [], p.name);
      return null;
    };
    const real = blocks.filter((x) => x.type !== 'comment');
    if (real.length === 1 && real[0].type === 'Content' && !(kind === 'front' && layouts.page !== null)) {
      return quiet('layout-plain', words('classic.layout-plain.why', { page: PAGE_WORDS[p.kind] }));
    }
    const made = finish(area, blocks, null, p, before, (doc) => templates.templateProblem(doc, kind));
    if (made === null) return null;
    if (kind === 'front' && layouts.page !== null && made.source === layouts.page.source) {
      return quiet('layout-same', words('classic.layout-same.why'));
    }
    return { source: made.source, page: p.name, sidebar: position };
  }
  // A band holding the row and nothing else: no words, no ground of its own, one box in each.
  function wrapsTo(b, row) {
    const g = ownGround(b);
    if (g !== null && g !== roles.background) return false;
    for (let x = b; x !== row;) {
      const flow = x.kids.filter((k) => !offscreen(k));
      if (x.text !== '' || flow.length !== 1 || !within(row, flow[0])) return false;
      x = flow[0];
    }
    return true;
  }
  // A list's look (§3.7.7): rows or cards and their columns, where the picture stands, what WGE shows
  // that the theme did not (or the other way round).
  function postListProps(list) {
    const rows = [];
    for (const it of [...list.items].sort((a, b) => a.rect.y - b.rect.y || a.rect.x - b.rect.x)) {
      const row = rows.find((rw) => Math.min(rw[0].rect.y + rw[0].rect.h, it.rect.y + it.rect.h) - Math.max(rw[0].rect.y, it.rect.y) > 1);
      if (row) row.push(it);
      else rows.push([it]);
    }
    const across = Math.max(...rows.map((rw) => rw.length));
    const props = { view: across === 1 ? 'rows' : 'cards' };
    if (across > 1) props.columns = Math.min(3, across);
    const item = list.items[0];
    const img = [...walk(item)].find((x) => x.tag === 'img' && !offscreen(x)) ?? null;
    const head = [...walk(item)].find((x) => /^h[1-6]$/.test(x.tag) && !offscreen(x)) ?? [...walk(item)].find((x) => x.tag === 'a' && textOf(x) !== '' && !offscreen(x)) ?? null;
    if (img === null) props.thumb = 'none';
    else if (head === null || img.rect.y + img.rect.h <= head.rect.y + RULES.edge) props.thumb = 'top';
    else if (img.rect.x + img.rect.w <= head.rect.x + RULES.edge) props.thumb = 'start';
    else if (img.rect.x >= head.rect.x + head.rect.w - RULES.edge) props.thumb = 'end';
    else props.thumb = 'top';
    const dated = list.items.some((it) => [...walk(it)].some((x) => x.tag === 'time'));
    const termed = list.items.some((it) => [...walk(it)].some((x) => x.tag === 'a' && /\/(category|tag)\//.test(String(x.attrs.href ?? ''))));
    const notes = sentences(dated ? '' : words('classic.notes.dated'), termed ? words('classic.notes.no-terms') : '');
    return { props, view: { props, notes, many: across > 3 ? across : 0 } };
  }
  // The top page's lists of the latest posts (§3.7.7, B14; the review of #225): boxes of one shape side
  // by side, each one post's, each another post: its links to published posts of the export's table
  // (links.json) all to the same one, or, without the table, one box of WordPress's class for a post
  // (post_class(): type-post) in it. Words of a box's own are a post's only (postWords); the list's box
  // has none. Three posts or more, or two that each say a post's date or class. Not in a menu (nav,
  // the plugin's menu mark) nor in a widget area (the widget's own part, its number of posts). A box
  // of more than one post (columns of news and of the blog) is no item: the lists in it are looked at
  // instead. Cards that link to pages, features each with a link, a sentence with links, buttons, are
  // converted as measured, as before. MAX_FRONT_RECENT lists at most; with more, "more" says so.
  function recentListsOf(p, middle, outside) {
    const found = [];
    const menus = rangesOf(p, 'menu');
    const areas = [...rangesOf(p, 'widget'), ...rangesOf(p, 'sidebar')];
    const widgetBoxes = widgetRolesOf(p);
    const fenced = (n) => {
      for (let x = n; x; x = x.parent) if (x.tag === 'nav' || x.attrs.role === 'navigation' || widgetBoxes.has(x)) return true;
      return menus.some((r) => inRange(n, r)) || areas.some((r) => inRange(n, r));
    };
    const excerpts = rangesOf(p, 'excerpt');
    const postClass = (x) => hasCls(x, ['type-post']);
    // A box's own words that say the post (its link's, a date, its category or tags, its excerpt, its
    // title around its link), or none of its own.
    const postWords = (x, item) => {
      if (x.text === '' && !x.runs) return true;
      for (let y = x; y && y !== item.parent; y = y.parent) {
        if (y.tag === 'a' || y.tag === 'time' || [y.id, ...y.cls].some((c) => c && !POST_CLASS.test(c) && POST_INFO.test(c))) return true;
      }
      if (excerpts.some((r) => inRange(x, r)) || POST_DATE.test(cleanWords(x.text))) return true;
      const link = [...walk(x)].find((y) => y !== x && y.tag === 'a');
      return link !== undefined && cleanWords(x.text) === cleanWords(textOf(link));
    };
    const dated = (item) => [...walk(item)].some((x) => x.tag === 'time' || postClass(x) || POST_DATE.test(cleanWords(x.text)) || [x.id, ...x.cls].some((c) => c && /(?:^|[-_])(?:date|posted)(?:$|[-_])/.test(c)));
    // The post an item is (its address, or without the table its first link's), or null.
    const postOf = (item) => {
      for (const x of walk(item)) if (!offscreen(x) && !postWords(x, item)) return null;
      if (postPaths === null && [...walk(item)].filter(postClass).length !== 1) return null;
      const linked = new Set();
      for (const a of walk(item)) {
        if (a.tag !== 'a' || offscreen(a)) continue;
        const t = linkTarget(a.attrs.href, home, p.box.url);
        const path = typeof t.href === 'string' ? t.href.split('#')[0] : null;
        if (path === null) continue;
        if (postPaths === null) return path;
        if (postPaths.has(path)) linked.add(path);
        if (linked.size > 1) return null;
      }
      return linked.size === 1 ? [...linked][0] : null;
    };
    for (const b of middle) {
      for (const n of walk(b)) {
        if (outside(n) || fenced(n) || n.text !== '' || n.runs || found.some((f) => within(n, f.node) || within(f.node, n))) continue;
        const flow = n.kids.filter((k) => !offscreen(k));
        if (flow.length < 2 || !flow.every((k) => shapeOf(k) === shapeOf(flow[0]))) continue;
        if (flow.length < 3 && !flow.every(dated)) continue;
        const paths = flow.map(postOf);
        if (paths.some((x) => x === null) || new Set(paths).size !== paths.length) continue;
        if (found.length === MAX_FRONT_RECENT) return { lists: found, more: true };
        found.push({ node: n, ...recentProps(flow, postPaths === null ? null : paths) });
      }
    }
    return { lists: found, more: false };
  }
  // A list of the latest posts as RecentPosts (B14, 推奨で決定): with pictures, its look as a list's
  // (postListProps); without, its dates as rows, else its titles; its count, the posts measured (20 at
  // most). What WGE shows otherwise, in words: a list that was not the latest posts in their order
  // (a category's, fixed ones) shows the latest.
  function recentProps(items, paths) {
    const pictured = items.some((it) => [...walk(it)].some((x) => x.tag === 'img' && !offscreen(x)));
    const dated = items.some((it) => [...walk(it)].some((x) => x.tag === 'time'));
    const notes = [];
    let props;
    if (pictured) {
      const look = postListProps({ items });
      props = { ...look.props };
      notes.push(look.view.notes);
      if (look.view.many) notes.push(words('classic.notes.columns', { columns: look.view.many }));
    } else props = dated ? { view: 'rows', thumb: 'none' } : { view: 'titles' };
    const count = Math.min(items.length, MAX_RECENT);
    props.count = count;
    if (props.view !== 'titles') notes.push(words('classic.notes.excerpts'));
    if (items.length > MAX_RECENT) notes.push(words('classic.notes.capped', { count: items.length, max: MAX_RECENT }));
    if (posts !== null && !paths.every((path, i) => posts[i]?.path === path)) notes.push(words('classic.notes.order'));
    return { props, notes: sentences(...notes), count, measured: items.length };
  }
  // The page's own text out of the section around it, to the top of the page, when only groups of
  // one column stand between them: a post's text is sections of its own (blog.md §7).
  function liftContent(section) {
    const column = (x) => x.type === 'Stack' && x.props.direction !== 'horizontal' && x.props.surface === undefined && x.props.wrap === undefined;
    const has = (x) => x.type === 'Content' || (x.children ?? []).some(has);
    const real = (kids) => kids.some((k) => k.type !== 'comment');
    const cut = (list) => {
      const i = list.findIndex(has);
      if (i < 0) return null;
      const x = list[i];
      if (x.type === 'Content') return [list.slice(0, i), list.slice(i + 1)];
      if (!column(x)) return null;
      const inner2 = cut(x.children);
      if (inner2 === null) return null;
      const wrap = (kids) => (!real(kids) || (kids.length === 1 && Object.keys(x.props).every((k) => k === 'gap')) ? kids : [E('Stack', x.props, kids)]);
      return [[...list.slice(0, i), ...wrap(inner2[0])], [...wrap(inner2[1]), ...list.slice(i + 1)]];
    };
    const two = cut(section.children);
    if (two === null) return [section];
    const [above, below] = two;
    return [...(real(above) ? [E('Section', section.props, above)] : above), E('Content'), ...(real(below) ? [E('Section', section.props, below)] : below)];
  }
  const insertBefore = (list, type, node) => {
    for (let i = 0; i < list.length; i++) {
      if (list[i].type === type) {
        list.splice(i, 0, node);
        return true;
      }
      if (list[i].children && insertBefore(list[i].children, type, node)) return true;
    }
    return false;
  };
  const layouts = { post: null, posts: null, page: null, front: null };
  for (const [i, kind] of KINDS.entries()) {
    step(0.6 + (0.25 * i) / KINDS.length);
    if (layoutPages[kind]) layouts[kind] = layoutOf(kind, layoutPages[kind]);
  }
  step(0.85);
  const unmeasured = ['post', 'posts', 'page'].filter((k) => !layoutPages[k]);
  if (ref !== null && unmeasured.length > 0) {
    tell('no-layout', 'page', 'skip', words('classic.no-layout.what', { kinds: listed(unmeasured.map((k) => LAYOUT_WORDS[k])) }), words('classic.no-layout.unmeasured', { pages: listed(unmeasured.map((k) => UNMEASURED_WORDS[k])) }), '', [], null);
    // Which, for the screen to say it of each (classic-import-core.mjs notMadeWords).
    lines[lines.length - 1].kinds = unmeasured;
  }

  // ---- the width of a fixed page's own text (§3.7.7, B14, 推奨で決定): the width the import of the
  // posts and pages gives the pages' sections, narrow or normal (as wp-import.md §2.4 has them; never
  // wide nor full), the nearer to the measured column. Normal, and nothing said, where a sidebar stands
  // beside the text (the grid's column is its width: a section fills it) or the page is not measured.
  const pageWidth = (() => {
    const p = layoutPages.page;
    const column = p ? contentOf(p) : [];
    if (column.length === 0 || sidebarAt.get(p) != null) return null;
    const w = column.length === 1 ? inner(column[0]).w : union(column.map((n) => n.rect)).w;
    const scale = ['narrow', 'normal'].map((k) => [k, widthPx(k)]).filter(([, v]) => v !== null).sort((a, b) => a[1] - b[1]);
    const t = w >= p.viewport - 2 * RULES.edge ? null : nearestToken(w, scale);
    if (t === null || t.name === 'normal') return null;
    tell('page-width', 'layout-page', t.d > RULES.edge ? 'round' : 'guess', words('classic.page-width.what', { from: pxWords(w), name: WIDTH_WORDS[t.name], to: pxWords(t.px) }), words('classic.page-width.why'), '', [], p.name);
    return t.name;
  })();

  // ---- the top page's body (§3.1): measured, both the theme's sections and the page's words
  const front = pages['front-1280'] ?? null;
  if (site?.front?.show === 'posts') {
    tell('front-posts', 'top', 'skip', words('classic.area.top'), words('classic.front-posts.why'), layouts.posts ? words('classic.front-posts.next') : '', front ? regionsOf(front).bands.filter((b) => !regions.get(front)?.header.includes(b) && !regions.get(front)?.footer.includes(b)) : []);
  } else if (front === null) {
    if (ref !== null) tell('no-front', 'top', 'skip', words('classic.area.top'), words('classic.no-front.why'), '', [], null);
  } else {
    const r = regions.get(front);
    if (front !== ref) {
      // Its header and footer are covered by the reference page's (said above when they differ).
      const skipLink = skipLinkOf(front, r);
      if (skipLink) use(skipLink);
      for (const b of [...r.header, ...r.footer]) if (!reportedKeys.get(front.name)?.has(b.key)) tell('part-same', 'page', 'guess', words('classic.part-differs.what', { page: PAGE_WORDS[front.kind], where: WHERE_WORDS[r.header.includes(b) ? 'header' : 'footer'] }), words('classic.part-same.why', { page: PAGE_WORDS[ref.kind] }), '', [b]);
    }
    const middle = [...r.before, r.content, ...r.after].filter(Boolean);
    const sidebar = middle.map((b) => sidebarOf(front, b)).find(Boolean) ?? null;
    const skip = new Set();
    if (sidebar) {
      const nodes = sidebar.node ? [sidebar.node] : sidebar.boxes;
      nodes.forEach((n) => skip.add(n));
      const names = rangesOf(front, 'widget').filter((w) => nodes.some((n) => within(w.parent, n) || w.boxes.some((b) => within(b, n)))).map((w) => (widgets?.areas ?? []).flatMap((a) => a.widgets ?? []).find((x) => x.id === w.arg)).filter(Boolean).map((w) => quoted(shown(cleanWords(w.name), 20)));
      const part = sidebarParts.get(sidebar.area ?? '');
      tell('sidebar', 'top', 'skip', names.length > 0 ? words('classic.sidebar.with-widgets', { widgets: listed(names) }) : words('classic.area.sidebar'), words('classic.sidebar.why'), part?.name ? words('classic.sidebar.next', { part: quotable(part.label) }) : '', nodes);
    }
    const topBefore = snapshot(front);
    const conv = converter(front, 'top', { skip });
    const contentRange = rangesOf(front, 'content')[0] ?? null;
    const blocks = [];
    const sections = [];
    const split = splitBands(front, middle, skip);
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
    if (blocks.length === 0) tell('no-top', 'top', 'skip', words('classic.no-top.what'), words('classic.no-top.why'), '', []);
  }

  step(0.97);

  // ---- anything left: said, so nothing is dropped unsaid
  const coverPages = [...new Set([front, ref, pages['single-1280'], pages['list-1280'], pages['page-1280']].filter(Boolean))];
  for (const p of coverPages) {
    for (const n of uncoveredIn(p, [used, filled], reportedKeys, coverRoots(p, regions.get(p), p === ref))) {
      tell('unhandled', 'page', 'skip', quoted(shown(textOf(n) || n.tag)), words('classic.unhandled.why'), words('classic.unhandled.next'), [n]);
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
  step(1);
  return {
    reference: ref?.name ?? null,
    header,
    footer,
    top,
    layouts,
    sidebars,
    // The pages' sections' width for the import of the posts and pages (B14): "narrow", or null (normal).
    pageWidth,
    theme: themeOut === null ? null : { theme: themeOut.theme, changes: themeOut.changes, same: themeOut.same, fonts: themeOut.fonts, refusal: themeOut.refusal },
    images,
    report: grouped,
    roles: placed,
    used: keysOf(used),
    filled: keysOf(filled),
    reported: keysOf(reportedKeys),
  };
}

// Where the boxes must all be covered (§3.4): the whole top page; the reference page's header and
// footer; the bodies of the pages the layouts come from (their header and footer are the reference
// page's, or said where they differ).
function coverRoots(page, r, isRef) {
  if (page.name === 'front-1280') return [page.root];
  const roots = isRef ? [...r.header, ...r.footer] : [];
  if (['single', 'list', 'page'].includes(page.kind)) roots.push(...middleOf(r));
  return roots;
}

// The boxes showing words or pictures that nothing used, filled or reported (a report covers what is below it).
function uncoveredIn(page, covering, reported, roots) {
  const c = covering.map((m) => m.get(page.name) ?? new Set());
  const r = reported.get(page.name) ?? new Set();
  const out = [];
  const visit = (n) => {
    if (r.has(n.key)) return;
    if (shows(n) && !c.some((s) => s.has(n.key))) out.push(n);
    n.kids.forEach(visit);
  };
  roots.forEach(visit);
  return out;
}

/**
 * The boxes of the measured top page (front-1280), of the reference page's header and footer and of
 * the bodies of the measured post, list and fixed page, that show words or a picture and were not
 * used, filled or reported (§3.4): [{ page, key }]. Empty when the conversion covered everything.
 */
export function uncovered(data, result) {
  const out = [];
  const pagesIn = isObject(data?.pages) ? data.pages : {};
  const toSets = (o) => new Map(Object.entries(o ?? {}).map(([p, keys]) => [p, new Set(keys)]));
  const used = toSets(result.used);
  const filled = toSets(result.filled);
  const reported = toSets(result.reported);
  for (const name of new Set(['front-1280', result.reference, 'single-1280', 'list-1280', 'page-1280'].filter(Boolean))) {
    const [kind, width] = name.split('-');
    if (!pagesIn[name] || pageProblem(pagesIn[name], { page: kind, width: Number(width) }) !== null) continue;
    const page = loadPage(name, pagesIn[name]);
    for (const n of uncoveredIn(page, [used, filled], reported, coverRoots(page, regionsOf(page), name === result.reference))) out.push({ page: name, key: n.key, words: textOf(n) });
  }
  return out;
}

// ------------------------------------------------------------ the theme (§3.2)

function inferTheme(ref, pages, regions, { schema, defaults, current, fonts, tell, postsPage }) {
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
  put('color.background', bg, ownGround(body) ? words('classic.basis.background') : words('classic.basis.background-white'));
  const ink = colorWords(body);
  if (ink) {
    roles.text = ink;
    put('color.text', ink, words('classic.basis.text'));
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
    put('color.primary', roles.primary, words('classic.basis.button-ground', { button: shown(textOf(button), 20) }));
    const on = colorWords(button);
    if (on) put('color.on-primary', on, words('classic.basis.button-text', { button: shown(textOf(button), 20) }));
  } else {
    const counts = new Map();
    for (const p of ordered) {
      const rr = regions.get(p);
      if (!rr?.content) continue;
      for (const n of walk(rr.content)) {
        if (n.tag !== 'a' || offscreen(n)) continue;
        const c = colorWords(n);
        if (c && c !== ink) counts.set(c, (counts.get(c) ?? 0) + 1);
      }
    }
    const link = [...counts].sort((a, b) => b[1] - a[1])[0];
    if (link) {
      roles.primary = link[0];
      put('color.primary', link[0], words('classic.basis.link'));
    } else tell('no-primary', 'theme', 'guess', words('classic.no-primary.what'), words('classic.no-primary.why'), words('classic.no-primary.next'), [], ref.name);
  }
  // Dark and light grounds of the sections: the footer first, then the header (§3.2).
  const bands = [...r.footer, ...r.header, ...r.before, ...r.after];
  const darkBand = bands.find((b) => ownGround(b) !== null && ownGround(b) !== roles.primary && ratio(ownGround(b), bg) >= 3);
  if (darkBand) {
    roles.inverse = ownGround(darkBand);
    const where = WHERE_WORDS[r.footer.includes(darkBand) ? 'footer' : r.header.includes(darkBand) ? 'header' : 'section'];
    put('color.inverse', roles.inverse, words('classic.basis.ground', { where }));
    const on = colorWords(darkBand);
    if (on) put('color.on-inverse', on, words('classic.basis.ground-text', { where }));
  }
  const lightBand = [...r.header, ...r.footer, ...r.before, ...r.after].find((b) => ownGround(b) !== null && ownGround(b) !== bg && ownGround(b) !== roles.primary && ratio(ownGround(b), bg) < 3);
  if (lightBand) {
    roles.subtle = ownGround(lightBand);
    const where = WHERE_WORDS[r.header.includes(lightBand) ? 'header' : r.footer.includes(lightBand) ? 'footer' : 'section'];
    put('color.subtle', roles.subtle, words('classic.basis.ground-light', { where }));
  }
  // Lines: the header's bottom line, else the footer's top line.
  const line = [...r.header].reverse().map((b) => [b, 'borderBottomWidth', 'borderBottomColor', words('classic.basis.header-line')]).concat(r.footer.map((b) => [b, 'borderTopWidth', 'borderTopColor', words('classic.basis.footer-line')]))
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
      if (c && ink && c !== ink && ratio(g, bg) < 1.25 && chroma(c) <= 24 && ratio(c, g) < ratio(ink, g)) greys.set(c, [...(greys.get(c) ?? []), n]);
      if (/^h[1-6]$/.test(n.tag) || [...ancestors(n)].some((a) => /^h[1-6]$/.test(a.tag))) continue;
      const s = px(st(n, 'fontSize'));
      if (s !== null) sizes.set(s, (sizes.get(s) ?? 0) + 1);
    }
  }
  const grey = [...greys].sort((a, b) => b[1].length - a[1].length)[0];
  if (grey) put('color.muted', grey[0], words('classic.basis.muted', { text: shown(textOf(grey[1][0]), 20) }));
  // Sizes: the body's, and the smaller and larger sizes most used for words that are not headings.
  put('fontSize.md', rem(bodySize), words('classic.basis.body-size', { size: pxWords(bodySize) }));
  // The most used; of two used as often, the one nearer the body's.
  const most = (test) => [...sizes].filter(([s]) => test(s)).sort((a, b) => b[1] - a[1] || Math.abs(a[0] - bodySize) - Math.abs(b[0] - bodySize))[0];
  const small = most((s) => s < bodySize - 0.5);
  if (small) put('fontSize.sm', rem(small[0]), words('classic.basis.small', { size: pxWords(small[0]), count: small[1] }));
  const large = most((s) => s > bodySize + 0.5);
  if (large) put('fontSize.lg', rem(large[0]), words('classic.basis.large', { size: pxWords(large[0]), count: large[1] }));
  // The first three headings' sizes on a wide screen (fontSize.h1-h3, rendering.md §8): for each level, the
  // size most used in the pages 1280px wide; of two used as often, the larger. The pages' own headings, as
  // they are converted: in the bands between the site's header and footer as found (regionsOf, not by their
  // tags: a post's title is in a <header> of its own, the site's name may be in a <div>), out of the sidebar
  // (its widgets' titles are no headings in a part), the posts of the list (their titles are the list's)
  // and what a layout leaves out of a post or a page (DYNAMIC: its comments, related posts…).
  const counts = new Map([1, 2, 3].map((level) => [level, new Map()]));
  for (const p of wide) {
    const middle = middleOf(regions.get(p));
    const side = middle.map((b) => sidebarOf(p, b)).find(Boolean) ?? null;
    const sideNodes = side === null ? [] : side.node ? [side.node] : side.boxes;
    const inSidebar = (n) => sideNodes.some((x) => within(n, x));
    const list = p === postsPage ? postListOf(p, middle, inSidebar) : null;
    const dynamic = p.kind !== 'front' || p === postsPage;
    const leftOut = (n, band) => {
      for (let x = n; x && x !== band.parent; x = x.parent) {
        const names = [x.id, ...x.cls].filter((c) => c && !POST_CLASS.test(c)).concat(cleanWords(x.attrs['aria-label'] ?? '') || []);
        if (DYNAMIC.some((d) => names.some((c) => d.test.test(c)))) return true;
      }
      return false;
    };
    for (const band of middle) {
      for (const n of walk(band)) {
        const level = /^h([1-3])$/.exec(n.tag);
        if (!level || offscreen(n) || inSidebar(n) || (list !== null && within(n, list.node)) || (dynamic && leftOut(n, band))) continue;
        const s = px(st(n, 'fontSize'));
        const of = counts.get(Number(level[1]));
        if (s !== null && s > 0) of.set(s, (of.get(s) ?? 0) + 1);
      }
    }
  }
  for (const [level, of] of counts) {
    const top = [...of].sort((a, b) => b[1] - a[1] || b[0] - a[0])[0];
    if (top) put(`fontSize.h${level}`, rem(top[0]), words('classic.basis.heading-size', { level, size: pxWords(top[0]), count: top[1] }));
  }
  const lh = px(st(body, 'lineHeight'));
  if (lh !== null && bodySize > 0) {
    const v = Math.round((lh / bodySize) * 100) / 100;
    if (v >= 1 && v < 4) put('font.lineHeight', fmt(v), words('classic.basis.line-height', { line: pxWords(lh), size: pxWords(bodySize) }));
  }
  // The content's width: the largest max-width of the body's boxes, else its column.
  const widthBox = [...(r.content ? walk(r.content) : []), ...r.header.flatMap((b) => [...walk(b)])].map((n) => [n, px(st(n, 'maxWidth'))]).filter(([, v]) => v !== null && v > 0).sort((a, b) => b[1] - a[1])[0];
  let normalPx = null;
  if (widthBox) {
    normalPx = widthBox[1];
    put('width.normal', rem(widthBox[1]), words('classic.basis.box-width', { width: pxWords(widthBox[1]) }));
  } else if (r.content) {
    const flow = r.content.kids.filter((k) => !offscreen(k));
    if (flow.length > 0) {
      const u = union(flow.map((k) => k.rect));
      if (u.w < ref.viewport - 2 * RULES.edge) {
        normalPx = Math.round(u.w);
        put('width.normal', rem(Math.round(u.w)), words('classic.basis.section-width', { width: pxWords(u.w) }));
      }
    }
  }
  // The column of a post's text (§3.7.9): the theme's narrow width, when narrower than its normal one.
  const single = pages['single-1280'];
  const column = single ? contentOf(single) : [];
  if (column.length > 0) {
    const w = column.length === 1 ? inner(column[0]).w : union(column.map((n) => n.rect)).w;
    const normal = normalPx ?? lengthPx(current?.width?.normal) ?? lengthPx(defaults?.width?.normal);
    if (w >= 320 && normal !== null && w < normal - RULES.edge) put('width.narrow', rem(Math.round(w)), words('classic.basis.text-width', { width: pxWords(w) }));
  }
  // The looks of the headings of the posts' text (§3.7.9): of a post, else a fixed page, else the top
  // page; the look most of them have.
  for (const level of [2, 3]) {
    for (const kind of ['single', 'page', 'front']) {
      const p = pages[`${kind}-1280`];
      const hs = p ? contentOf(p).flatMap((c) => [...walk(c)]).filter((n) => n.tag === `h${level}` && !offscreen(n)) : [];
      if (hs.length === 0) continue;
      const looks = new Map();
      for (const h of hs) {
        const g = ownGround(h);
        const f = { ground: g !== null && g !== groundOf(h.parent ?? h), start: px(st(h, 'borderLeftWidth')) ?? 0, under: px(st(h, 'borderBottomWidth')) ?? 0 };
        const look = headingLook(level, f);
        const k = `${look.look}|${look.dropped.join()}`;
        if (!looks.has(k)) looks.set(k, { ...look, f, nodes: [] });
        looks.get(k).nodes.push(h);
      }
      const best = [...looks.values()].sort((a, b) => b.nodes.length - a.nodes.length)[0];
      const what = listed([best.f.ground && words('classic.heading.ground'), best.f.start >= 2 && words('classic.heading.start-width', { width: pxWords(best.f.start) }), best.f.under >= 1 && words('classic.heading.under-width', { width: pxWords(best.f.under) })].filter(Boolean)) || words('classic.heading.plain');
      put(`decor.heading${level}`, best.look, words('classic.basis.heading', { page: PAGE_WORDS[kind], level, look: what }));
      if (best.look !== 'plain' || best.dropped.length > 0) {
        const why = clauses(words('classic.heading-look.from', { page: PAGE_WORDS[kind], level, look: what }), best.look === 'plain' ? '' : words('classic.heading-look.color'), best.dropped.length > 0 ? words('classic.heading-look.dropped', { what: listed(best.dropped) }) : '');
        tell('heading-look', 'theme', 'guess', words('classic.heading-look.what', { level, look: LOOK_WORDS[level][best.look] }), why, '', best.nodes);
      }
      break;
    }
  }
  if (button) {
    const rad = px(st(button, 'borderRadius'));
    if (rad !== null && rad > 0 && rad <= 24) put('radius', rem(rad), words('classic.basis.radius', { radius: pxWords(rad) }));
    else if (rad !== null && rad > 24) tell('radius', 'theme', 'skip', words('classic.basis.radius', { radius: pxWords(rad) }), words('classic.radius.why'), '', [], ref.name);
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
  if (bp) put('breakpoint', rem(bp[0]), words('classic.basis.breakpoint', { width: pxWords(bp[0]) }));
  if (r.header.some((b) => ['sticky', 'fixed'].includes(st(b, 'position')))) put('decor.header', 'sticky', words('classic.basis.sticky'));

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
      tell('theme-value', 'theme', 'skip', words('classic.theme-value.what', { value: s.value, key: s.key }), words('classic.theme-value.why'), words('classic.theme-value.next'), [], ref.name);
      continue;
    }
    const from = valueOf(theme, s.key);
    // A heading's look left unset is plain (rendering.md §4.1).
    const unset = s.key.startsWith('decor.heading') && from === '' && s.value === 'plain';
    if (unset || from.toLowerCase() === s.value.toLowerCase()) {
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
