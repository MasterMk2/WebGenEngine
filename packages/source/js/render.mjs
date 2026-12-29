// Publishing: page tree -> HTML, theme -> CSS.
// Spec: docs/design/rendering.md. Behaviour must match php/Renderer.php; both are
// checked against ../fixtures/render by their run-fixtures scripts.

import { createSanitizer, rawHtmlProblem } from './sanitize-html.mjs';
import { createParts, PartError } from './parts.mjs';
import { createTemplates } from './templates.mjs';
import { said, textOf } from './messages.mjs';

// `key` is where the value refused is (theme.color, head.url…); `words` is why, as a key and what fills
// it (messages.mjs); the message is that said.
export class RenderError extends Error {
  constructor(code, key, words) {
    super(`${code} ${key}: ${textOf(words)}`);
    this.code = code;
    this.key = key;
    this.words = words;
  }
}

const LENGTH = /^(0|[0-9]+(\.[0-9]+)?(rem|em|px|%))$/;
const BREAKPOINT = /^[0-9]+(\.[0-9]+)?(rem|em|px)$/;
const COLOR = /^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/;
const FONT = /^[A-Za-z0-9 ,"-]{1,200}$/;
// The theme's optional looks (rendering.md §4.1): a unitless line height, a weight, a size.
const LINE_HEIGHT = /^[1-3](\.[0-9]{1,2})?$/;
const WEIGHT = /^[1-9]00$/;
const SIZE = /^[0-9]+(\.[0-9]+)?(rem|em|px)$/;
// A heading's size (fontSize.h1-h3, rendering.md §4.1): as SIZE, and more than 0.
const HEADING_SIZE = /^(?=[0-9.]*[1-9])[0-9]+(\.[0-9]+)?(rem|em|px)$/;
const LANG = /^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/;
const ABSOLUTE_URL = /^https?:\/\/[^\s"<>]+$/;
// A font's stylesheet (theme.font.stylesheet): https only, and no quote, space or angle bracket.
const FONT_STYLESHEET = /^https:\/\/[a-z0-9.-]+(:[0-9]+)?\/[A-Za-z0-9._~:\/?#@!$&()*+,;=%-]*$/;
// One stylesheet, or a list of up to four: the operator's and a design's (design.md §3).
const MAX_FONT_STYLESHEETS = 4;
// A page that loads a stylesheet of Google Fonts connects to its two hosts first (design.md §4):
// the stylesheet's, and the fonts' it names (fetched without credentials, hence crossorigin). An
// operator's stylesheet elsewhere gets none: where its fonts come from is not known.
const GOOGLE_FONTS_CSS = 'https://fonts.googleapis.com/';
const GOOGLE_FONTS_PRECONNECT = ['<link rel="preconnect" href="https://fonts.googleapis.com">', '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'];
const fontLinks = (stylesheet) => {
  const hrefs = [stylesheet ?? []].flat();
  return [
    ...(hrefs.some((href) => href.startsWith(GOOGLE_FONTS_CSS)) ? GOOGLE_FONTS_PRECONNECT : []),
    ...hrefs.map((href) => `<link rel="stylesheet" href="${escapeAttr(href)}">`),
  ];
};
const fontStylesheetsOk = (v) => (typeof v === 'string' && FONT_STYLESHEET.test(v))
  || (Array.isArray(v) && v.length >= 1 && v.length <= MAX_FONT_STYLESHEETS && v.every((s) => typeof s === 'string' && FONT_STYLESHEET.test(s)));
const HEAD_KEYS = ['description', 'url', 'image', 'type', 'siteName', 'alternates', 'icon', 'robots', 'verification', 'analytics', 'tagManager', 'structuredData', 'documentTitle', 'feed'];
// Structured data (rendering.md §5.1): a date of schema.org, a day or a time with its offset.
const ISO_DATE = /^[0-9]{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01])(?:T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9]))?$/;
const MAX_CRUMBS = 8;
// Search Console's token (rendering.md §5): the content of its google-site-verification tag, a
// SHA-256 in base64url, 43 letters, digits, "-" and "_".
const VERIFICATION = /^[A-Za-z0-9_-]{43}$/;
// Google Analytics (GA4): its measurement ID, and the site's file that sets it up (rendering.md §5).
const MEASUREMENT_ID = /^G-[A-Z0-9]{4,20}$/;
// (Six folders up at most: a category's page after its first is five down, blog/category/<name>/page/<n>/; rendering.md §7.9, plugins.md §8.6.)
const ANALYTICS_SRC = /^(?:(?:\.\.\/){0,6}|\/(?:(?!\.{1,2}\/)[A-Za-z0-9._~-]+\/){0,8})_wge\/analytics\.js\?v=[0-9a-f]{16}$/;
// The shapes of a form field's range written (forms.md §2.3): a day, a number, a step (Renderer.php's FORM_*).
const FORM_DATE = /^[0-9]{4}-[0-9]{2}-[0-9]{2}$/;
const FORM_NUMBER = /^-?[0-9]{1,10}(?:\.[0-9]{1,6})?$/;
const FORM_STEP = /^[0-9]{1,10}(?:\.[0-9]{1,6})?$/;
// Google Tag Manager (a web container): its ID, and the site's file that sets its queue up first
// (rendering.md §5, tag-manager.md).
const CONTAINER_ID = /^GTM-[A-Z0-9]{4,20}$/;
const TAG_MANAGER_SRC = /^(?:(?:\.\.\/){0,6}|\/(?:(?!\.{1,2}\/)[A-Za-z0-9._~-]+\/){0,8})_wge\/tag-manager\.js\?v=[0-9a-f]{16}$/;
// Where Google's tag comes from: fixed here, never given (Google's own guide for a CSP).
const GOOGLE_TAG = 'https://www.googletagmanager.com';
// The site's icon (site.md §10): an http(s) address, a path relative to the page, or (the page shown
// at any address, site.md §11) one from the host's root, never from another host's (//).
const ICON = /^(?:https?:\/\/[^\s"<>]+|(?:\/|(?:\.\.\/)*)(?:[A-Za-z0-9._~-]+\/)*[A-Za-z0-9._~-]+(?:\?[A-Za-z0-9._~=&%-]*)?)$/;
// Where the plugins' scripts may come from (rendering.md §7.9): this origin, or the site's folder of them.
const SCRIPT_SOURCE = /^(?:'self'|https?:\/\/[A-Za-z0-9.-]+(?::[0-9]{1,5})?\/(?:[A-Za-z0-9._~-]+\/)*)$/;
// A plugin's script: relative to the page (six folders up at most, as ANALYTICS_SRC), or from the host's
// root through the site's folders (site.md §11).
const SCRIPT_SRC = /^(?:(?:\.\.\/){0,6}|\/(?:(?!\.{1,2}\/)[A-Za-z0-9._~-]+\/){0,8})_wge\/plugins\/[a-z][a-z0-9-]{0,31}\/[a-z0-9][a-z0-9_-]{0,63}\.js\?v=[0-9a-f]{16}$/;
const INTEGRITY = /^sha384-[A-Za-z0-9+/]{64}$/;
const MAX_SCRIPTS = 10;
// Where a link to the blog (BlogLink) goes, as the server gives it for the page (rendering.md §7.21): an
// http(s) address, or a path with no scheme and not from another host (//); no space, control
// character, quote, angle bracket or backslash (a browser reads "\" as "/").
const BLOG_HREF = /^(?:https?:\/\/[^\x00-\x20\x7f"<>\\]+|(?![A-Za-z][A-Za-z0-9+.-]*:)(?!\/\/)[^\x00-\x20\x7f"<>\\]+)$/;

// The addresses of the blog and its feed for the links to them (null: none), checked.
function blogHrefs({ blogHref = null, feedHref = null }) {
  for (const [key, v] of [['blogHref', blogHref], ['feedHref', feedHref]]) {
    if (v !== null && v !== undefined && (typeof v !== 'string' || !BLOG_HREF.test(v))) throw new RenderError('E_BLOG_HREF', key, said('source-errors.page.blog-link'));
  }
  return { blogHref: blogHref ?? null, feedHref: feedHref ?? null };
}

// The plugins' scripts: a policy that lets scripts come only from the source, and each file with
// the hash of what it must be. None writes nothing, so pages without them are as before. A page
// with Google Analytics (head.analytics) lets in two more, fixed, never given: Google's tag, and the
// site's file that sets it up, beside the plugins' folder (…/_wge/analytics.js; 'self' has it). One
// with Google Tag Manager (head.tagManager) the same, its file …/_wge/tag-manager.js.
function scriptLines(scripts, analytics = false, tagManager = false) {
  // As PHP reads them, an empty list and an empty object are both none.
  if (scripts == null || (typeof scripts === 'object' && Object.keys(scripts).length === 0)) return [[], []];
  if (typeof scripts !== 'object' || Array.isArray(scripts)) throw new RenderError('E_SCRIPTS', 'scripts', said('source-errors.scripts.object'));
  for (const k of Object.keys(scripts)) {
    if (k !== 'source' && k !== 'files') throw new RenderError('E_SCRIPTS', `scripts.${k}`, said('source-errors.option.unknown'));
  }
  const { source, files } = scripts;
  if (typeof source !== 'string' || !SCRIPT_SOURCE.test(source)) throw new RenderError('E_SCRIPTS', 'scripts.source', said('source-errors.scripts.source'));
  if (!Array.isArray(files) || files.length === 0 || files.length > MAX_SCRIPTS) throw new RenderError('E_SCRIPTS', 'scripts.files', said('source-errors.scripts.files', { max: MAX_SCRIPTS }));
  const tags = files.map((f, i) => {
    const src = f !== null && typeof f === 'object' && !Array.isArray(f) ? f.src : undefined;
    if (typeof src !== 'string' || !SCRIPT_SRC.test(src)) throw new RenderError('E_SCRIPTS', `scripts.files[${i}].src`, said('source-errors.scripts.src'));
    if (typeof f.integrity !== 'string' || !INTEGRITY.test(f.integrity)) throw new RenderError('E_SCRIPTS', `scripts.files[${i}].integrity`, said('source-errors.scripts.integrity'));
    if (Object.keys(f).length !== 2) throw new RenderError('E_SCRIPTS', `scripts.files[${i}]`, said('source-errors.scripts.only'));
    return `<script src="${escapeAttr(src)}" integrity="${f.integrity}" defer></script>`;
  });
  let sources = source;
  for (const [on, file, words] of [[analytics, 'analytics.js', 'source-errors.scripts.analytics'], [tagManager, 'tag-manager.js', 'source-errors.scripts.tag-manager']]) {
    if (!on) continue;
    if (source !== "'self'" && !source.endsWith('/_wge/plugins/')) throw new RenderError('E_SCRIPTS', 'scripts.source', said(words));
    sources += `${source === "'self'" ? '' : ` ${source.slice(0, -'plugins/'.length)}${file}`} ${GOOGLE_TAG}`;
  }
  return [[`<meta http-equiv="Content-Security-Policy" content="script-src ${escapeAttr(sources)}; object-src 'none'; base-uri 'none'">`], tags];
}

// Google Analytics and Google Tag Manager (rendering.md §5): {id, src, integrity}, nothing more.
function googleTagOk(v, idPattern, srcPattern) {
  if (v === null || typeof v !== 'object' || Array.isArray(v)) return false;
  const keys = Object.keys(v);
  if (keys.length !== 3 || !['id', 'src', 'integrity'].every((k) => keys.includes(k))) return false;
  return typeof v.id === 'string' && idPattern.test(v.id)
    && typeof v.src === 'string' && srcPattern.test(v.src)
    && typeof v.integrity === 'string' && INTEGRITY.test(v.integrity);
}

// Google Tag Manager (tag-manager.md): the site's file that sets the queue up, run before anything
// else may (no async, no defer: the parser waits for it), then the container, as Google's own code
// runs them. Right after the policy, as high in the head as may be (Google's guide).
function tagManagerLines(head) {
  const t = head?.tagManager;
  if (t === null || t === undefined) return [];
  return [
    `<script src="${escapeAttr(t.src)}" integrity="${t.integrity}"></script>`,
    `<script async src="${GOOGLE_TAG}/gtm.js?id=${escapeAttr(t.id)}"></script>`,
  ];
}

// Google's tag, then the site's file that sets it up (no script is written in the page itself).
function analyticsLines(head) {
  const a = head?.analytics;
  if (a === null || a === undefined) return [];
  return [
    `<script async src="${GOOGLE_TAG}/gtag/js?id=${escapeAttr(a.id)}"></script>`,
    `<script src="${escapeAttr(a.src)}" integrity="${a.integrity}" defer></script>`,
  ];
}

// Structured data (rendering.md §5.1): {type: "WebSite"} for the site's top page, or
// {type: "BlogPosting", datePublished, dateModified?, breadcrumb?, publisher?} for a post, the
// breadcrumb the pages above it ({name, url}, the page itself added last), the publisher the site
// ({name, url}: written as the post's author and publisher, §5.1.3.1). The rest comes from the head
// and the page.
function structuredDataOk(v) {
  if (v === null || typeof v !== 'object' || Array.isArray(v)) return false;
  const keys = Object.keys(v);
  if (v.type === 'WebSite') return keys.length === 1;
  if (v.type !== 'BlogPosting' || !keys.every((k) => ['type', 'datePublished', 'dateModified', 'breadcrumb', 'publisher'].includes(k))) return false;
  if (typeof v.datePublished !== 'string' || !ISO_DATE.test(v.datePublished)) return false;
  if (keys.includes('dateModified') && (typeof v.dateModified !== 'string' || !ISO_DATE.test(v.dateModified))) return false;
  if (keys.includes('publisher') && !namedLinkOk(v.publisher)) return false;
  if (!keys.includes('breadcrumb')) return true;
  const crumbs = v.breadcrumb;
  if (!Array.isArray(crumbs) || crumbs.length === 0 || crumbs.length > MAX_CRUMBS) return false;
  return crumbs.every(namedLinkOk);
}

// {name, url} and nothing more: a name not empty, an absolute http(s) address (a crumb, the publisher).
function namedLinkOk(c) {
  return c !== null && typeof c === 'object' && !Array.isArray(c) && Object.keys(c).length === 2
    && typeof c.name === 'string' && c.name !== '' && typeof c.url === 'string' && ABSOLUTE_URL.test(c.url);
}

// A string in JSON, written here so that PHP writes the same bytes. "<", ">" and "&" are escapes
// too, so no value can end the script or open a comment in it; so are U+2028 and U+2029.
function jsonString(s) {
  return `"${s.replace(/[\u0000-\u001f"\\<>&\u2028\u2029]/g, (c) => (c === '"' ? '\\"' : c === '\\' ? '\\\\' : `\\u${c.charCodeAt(0).toString(16).padStart(4, '0')}`))}"`;
}

// An object from [key, value written already] pairs, in their order.
function jsonObject(pairs) {
  return `{${pairs.map(([k, v]) => `${jsonString(k)}:${v}`).join(',')}}`;
}

// The page's structured data (rendering.md §5.1), each item a <script type="application/ld+json"> of
// one line. The values are the head's and the page's own: its title, address, description, picture
// and site name, and the page's language.
function structuredLines(title, lang, head) {
  const d = head.structuredData;
  const s = jsonString;
  const ld = (type, pairs) => `<script type="application/ld+json">${jsonObject([['@context', s('https://schema.org')], ['@type', s(type)], ...pairs])}</script>`;
  if (d.type === 'WebSite') {
    if (typeof head.siteName !== 'string' || head.siteName === '') return [];
    return [ld('WebSite', [['name', s(head.siteName)], ['url', s(head.url)], ['inLanguage', s(lang)]])];
  }
  const post = [['headline', s(title)]];
  if (typeof head.description === 'string' && head.description !== '') post.push(['description', s(head.description)]);
  if (typeof head.image === 'string') post.push(['image', s(head.image)]);
  post.push(['datePublished', s(d.datePublished)]);
  if (d.dateModified !== undefined) post.push(['dateModified', s(d.dateModified)]);
  post.push(['inLanguage', s(lang)], ['url', s(head.url)]);
  if (d.publisher !== undefined) {
    // The site, as the post's author and its publisher (rendering.md §5.1.3.1): never a person.
    const org = jsonObject([['@type', s('Organization')], ['name', s(d.publisher.name)], ['url', s(d.publisher.url)]]);
    post.push(['author', org], ['publisher', org]);
  }
  const lines = [ld('BlogPosting', post)];
  if (d.breadcrumb !== undefined) {
    const items = [...d.breadcrumb, { name: title, url: head.url }]
      .map((c, i) => jsonObject([['@type', s('ListItem')], ['position', String(i + 1)], ['name', s(c.name)], ['item', s(c.url)]]));
    lines.push(ld('BreadcrumbList', [['itemListElement', `[${items.join(',')}]`]]));
  }
  return lines;
}

// The same page in other languages (i18n.md §3): a list of {lang, href}, href absolute, each language
// once; "x-default" names the page for any other language. As PHP reads them, an empty list and an
// empty object are both none.
function alternatesOk(v) {
  if (typeof v !== 'object' || (!Array.isArray(v) && Object.keys(v).length > 0)) return false;
  const langs = new Set();
  for (const a of Array.isArray(v) ? v : []) {
    if (a === null || typeof a !== 'object' || Array.isArray(a) || Object.keys(a).length !== 2) return false;
    if (typeof a.lang !== 'string' || !(a.lang === 'x-default' || LANG.test(a.lang)) || langs.has(a.lang)) return false;
    if (typeof a.href !== 'string' || !ABSOLUTE_URL.test(a.href)) return false;
    langs.add(a.lang);
  }
  return true;
}

// The feed of the blog the page is of (blog.md §17): {title, href}, href as a link to it (BLOG_HREF).
function feedOk(v) {
  return typeof v === 'object' && !Array.isArray(v) && Object.keys(v).length === 2 && typeof v.title === 'string' && v.title !== '' && typeof v.href === 'string' && BLOG_HREF.test(v.href);
}

// The description and the page's address for search and sharing (rendering.md §5).
function headLines(title, head, lang) {
  const has = (k) => Object.prototype.hasOwnProperty.call(head, k) && head[k] !== null && head[k] !== undefined;
  for (const k of [...HEAD_KEYS, ...Object.keys(head)]) {
    if (!HEAD_KEYS.includes(k)) throw new RenderError('E_HEAD', `head.${k}`, said('source-errors.option.unknown'));
    if (!has(k)) continue;
    const v = head[k];
    const ok = k === 'url' || k === 'image' ? typeof v === 'string' && ABSOLUTE_URL.test(v)
      : k === 'type' ? v === 'website' || v === 'article'
        : k === 'alternates' ? alternatesOk(v)
          : k === 'icon' ? typeof v === 'string' && ICON.test(v)
            : k === 'robots' ? v === 'noindex' || v === 'noindex-follow'
              : k === 'verification' ? typeof v === 'string' && VERIFICATION.test(v)
                : k === 'analytics' ? googleTagOk(v, MEASUREMENT_ID, ANALYTICS_SRC)
                  : k === 'tagManager' ? googleTagOk(v, CONTAINER_ID, TAG_MANAGER_SRC)
                    : k === 'structuredData' ? structuredDataOk(v)
                      : k === 'feed' ? feedOk(v)
                        : typeof v === 'string';
    if (!ok) throw new RenderError('E_HEAD', `head.${k}`, said('source-errors.option.value'));
  }
  // Both would queue Google's start twice in one dataLayer (and count each view twice when the
  // container has Google Analytics too): one or the other (tag-manager.md §4).
  if (has('analytics') && has('tagManager')) throw new RenderError('E_HEAD', 'head.tagManager', said('source-errors.page.analytics-both'));
  const meta = (attr, name, content) => `<meta ${attr}="${name}" content="${escapeAttr(content)}">`;
  const description = has('description') ? head.description : '';
  // Next to the canonical address, or after the description when the page has no address.
  const alternates = has('alternates') && Array.isArray(head.alternates)
    ? head.alternates.map((a) => `<link rel="alternate" hreflang="${escapeAttr(a.lang)}" href="${escapeAttr(a.href)}">`) : [];
  // Then the blog's feed, where a feed reader given the page's address looks for it (blog.md §17).
  if (has('feed')) alternates.push(`<link rel="alternate" type="application/rss+xml" title="${escapeAttr(head.feed.title)}" href="${escapeAttr(head.feed.href)}">`);
  // The site's icon comes last, with or without an address; then Search Console's token (the site's
  // top page only, which the server says).
  const last = [
    ...(has('icon') ? [`<link rel="icon" href="${escapeAttr(head.icon)}">`] : []),
    ...(has('verification') ? [meta('name', 'google-site-verification', head.verification)] : []),
  ];
  const lines = [];
  // A page not for search engines (a site being prepared, editions.md §5) says so first; one page kept
  // out of the search results (noindex-follow, wp-import.md §12.9) lets its links be followed.
  if (has('robots')) lines.push(meta('name', 'robots', head.robots === 'noindex-follow' ? 'noindex, follow' : 'noindex, nofollow'));
  if (description !== '') lines.push(meta('name', 'description', description));
  if (!has('url')) return [...lines, ...alternates, ...last];
  lines.push(`<link rel="canonical" href="${escapeAttr(head.url)}">`);
  lines.push(...alternates);
  lines.push(meta('property', 'og:type', has('type') ? head.type : 'website'));
  lines.push(meta('property', 'og:title', title));
  lines.push(meta('property', 'og:url', head.url));
  if (has('siteName') && head.siteName !== '') lines.push(meta('property', 'og:site_name', head.siteName));
  if (description !== '') lines.push(meta('property', 'og:description', description));
  if (has('image')) lines.push(meta('property', 'og:image', head.image));
  lines.push(meta('name', 'twitter:card', has('image') ? 'summary_large_image' : 'summary'));
  // Structured data needs the address too, and is for search engines: none on a page not for them.
  if (has('structuredData') && !has('robots')) lines.push(...structuredLines(title, lang, head));
  lines.push(...last);
  return lines;
}

// $html with $attrs added to its first element's start tag.
function withAttrs(html, attrs) {
  return html.replace(/^<([a-z][a-z0-9]*)/, (_, tag) => `<${tag}${attrs}`);
}

function escapeText(s) {
  return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
}

function escapeAttr(s) {
  return escapeText(s).replace(/"/g, '&quot;');
}

// Whether an address may be written where a browser follows or loads it: the last check, just before it
// is written (Renderer::safeUrl, the same rules; site.md §3.1). Read as a browser reads it (the C0
// controls and spaces at either end and every tab and line break dropped): one with a scheme only http
// or https, and a link's (`href`: a link's address, a quotation's source) mailto or tel too. An embed's
// (`embed`) is a path of this site (not "//" nor "\\") or one of the places it may load (embedSources
// with a scheme).
export function safeUrl(value, kind, embedSources = []) {
  const read = value.replace(/^[\x00-\x20]+|[\x00-\x20]+$/g, '').replace(/[\t\n\r]/g, '');
  const m = /^([A-Za-z][A-Za-z0-9+.-]*):/.exec(read);
  if (m) {
    const scheme = m[1].toLowerCase();
    if (kind === 'embed') return embedSources.some((s) => /^[A-Za-z][A-Za-z0-9+.-]*:/.test(s) && read.startsWith(s));
    return scheme === 'http' || scheme === 'https' || (kind === 'href' && (scheme === 'mailto' || scheme === 'tel'));
  }
  return kind !== 'embed' || !/^[/\\]{2}/.test(read);
}

function slug(value) {
  return value.toLowerCase().replace(/[^a-z0-9]+/g, '-');
}

// An empty array counts as an object, because PHP's json_decode cannot tell [] from {}.
const isObject = (v) => v !== null && typeof v === 'object' && (!Array.isArray(v) || v.length === 0);

// `optional` names keys that may be left out, each with its own pattern (or a test of its own).
function checkGroup(theme, group, keys, re, optional = {}) {
  const values = theme[group];
  if (!isObject(values)) throw new RenderError('E_THEME', group, said('source-errors.option.object'));
  for (const k of keys) {
    if (!Object.prototype.hasOwnProperty.call(values, k)) throw new RenderError('E_THEME', `${group}.${k}`, said('source-errors.option.missing'));
    if (typeof values[k] !== 'string' || !re.test(values[k])) throw new RenderError('E_THEME', `${group}.${k}`, said('source-errors.option.value'));
  }
  for (const [k, okRe] of Object.entries(optional)) {
    if (!Object.prototype.hasOwnProperty.call(values, k)) continue;
    const ok = typeof okRe === 'function' ? okRe(values[k]) : typeof values[k] === 'string' && okRe.test(values[k]);
    if (!ok) throw new RenderError('E_THEME', `${group}.${k}`, said('source-errors.option.value'));
  }
  for (const k of Object.keys(values)) {
    if (!keys.includes(k) && !Object.prototype.hasOwnProperty.call(optional, k)) throw new RenderError('E_THEME', `${group}.${k}`, said('source-errors.option.key'));
  }
}

function checkScalar(theme, key, re) {
  if (typeof theme[key] !== 'string' || !re.test(theme[key])) throw new RenderError('E_THEME', key, said('source-errors.option.value'));
}

// A theme's groups, each [the keys it must have, their check, the keys it may have with theirs]: what
// validateTheme checks and knownTheme keeps, written once (a key added here is known to both).
function themeGroups(schema) {
  return {
    space: [schema.tokens.space, LENGTH, {}],
    fontSize: [schema.theme.fontSize, LENGTH, Object.fromEntries(schema.theme.fontSizeOptional.map((k) => [k, HEADING_SIZE]))],
    width: [schema.theme.width, LENGTH, {}],
    color: [schema.theme.color, COLOR, Object.fromEntries(schema.theme.colorOptional.map((k) => [k, COLOR]))],
    font: [['body'], FONT, { stylesheet: fontStylesheetsOk, lineHeight: LINE_HEIGHT, buttonWeight: WEIGHT, heading: FONT }],
    // Groups a theme may leave out: looks chosen by name, and the sizes of square logos.
    decor: [[], null, Object.fromEntries(Object.entries(schema.theme.decor).map(([k, values]) => [k, new RegExp(`^(?:${values.join('|')})$`)]))],
    logo: [[], null, Object.fromEntries(schema.theme.logo.map((k) => [k, SIZE]))],
  };
}
// A theme's values that are no group, with their check.
const THEME_SCALARS = { radius: LENGTH, breakpoint: BREAKPOINT };

// Throws RenderError on the first problem, in a fixed order shared with PHP.
export function validateTheme(schema, theme) {
  if (!isObject(theme)) throw new RenderError('E_THEME', '', said('source-errors.theme.object'));
  const groups = themeGroups(schema);
  checkGroup(theme, 'space', ...groups.space);
  checkGroup(theme, 'fontSize', ...groups.fontSize);
  checkGroup(theme, 'width', ...groups.width);
  checkScalar(theme, 'radius', THEME_SCALARS.radius);
  checkScalar(theme, 'breakpoint', THEME_SCALARS.breakpoint);
  checkGroup(theme, 'color', ...groups.color);
  checkGroup(theme, 'font', ...groups.font);
  const has = (k) => Object.prototype.hasOwnProperty.call(theme, k);
  if (has('decor')) checkGroup(theme, 'decor', ...groups.decor);
  if (has('logo')) checkGroup(theme, 'logo', ...groups.logo);
  const known = [...Object.keys(groups), ...Object.keys(THEME_SCALARS)];
  for (const k of Object.keys(theme)) {
    if (!known.includes(k)) throw new RenderError('E_THEME', k, said('source-errors.option.key'));
  }
}

// The relative luminance of WCAG 2.2 of a theme's colour (#rgb, #rrggbb, #rrggbbaa; its alpha left out).
function luminance(hex) {
  const h = hex.length === 4 ? [...hex.slice(1)].map((c) => c + c).join('') : hex.slice(1, 7);
  const lin = (i) => {
    const s = parseInt(h.slice(i, i + 2), 16) / 255;
    return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
  };
  return 0.2126 * lin(0) + 0.7152 * lin(2) + 0.0722 * lin(4);
}

/** Whether a theme's page is dark: its words lighter than its ground (the same in PHP). */
function darkPage(color) {
  return luminance(color.background) < luminance(color.text);
}

// A look chosen by a name that a later version may add (decor): a name, not any text.
const DECOR_NAME = /^[a-z][a-z0-9-]{0,31}$/;
// Strings in the order of their code points (as PHP's strcmp orders UTF-8), not of UTF-16's units.
const byCodePoints = (a, b) => {
  const x = [...a];
  const y = [...b];
  for (let i = 0; i < Math.min(x.length, y.length); i++) {
    const d = x[i].codePointAt(0) - y[i].codePointAt(0);
    if (d !== 0) return d;
  }
  return x.length - y.length;
};

/**
 * A theme as this version reads one from a file (theme.json; updates.md §11): what a later version
 * may have written that this one does not know left out, so that the site is served with the rest. Left
 * out: a key no group of this version has (a group, or a key in one), and a look (decor) chosen by a
 * name this version does not have. Returns { theme, unknown }: the theme without them (a new object;
 * the one given is not changed) and their places ("fontSize.h9", "shadow"), in the order of their code
 * points. What it keeps is not checked here: validateTheme checks it as before (a wrong value of a key
 * it knows is refused); a theme that is no object is returned as it is.
 */
export function knownTheme(schema, theme) {
  if (!isObject(theme)) return { theme, unknown: [] };
  const own = (o, k) => Object.prototype.hasOwnProperty.call(o, k);
  // The keys of each group, as validateTheme checks them (themeGroups).
  const groups = Object.fromEntries(Object.entries(themeGroups(schema)).map(([k, [must, , may]]) => [k, [...must, ...Object.keys(may)]]));
  const unknown = [];
  const out = {};
  for (const k of Object.keys(theme)) {
    if (own(THEME_SCALARS, k)) {
      out[k] = theme[k];
      continue;
    }
    if (!own(groups, k)) {
      unknown.push(k);
      continue;
    }
    const values = theme[k];
    // A group written as an array is one whose keys are its places ("0", "1"…), none of them known: so
    // PHP reads a group of keys from "0" up, and the two leave out the same (an empty one stays empty).
    if (values === null || typeof values !== 'object') {
      out[k] = values;
      continue;
    }
    const kept = {};
    for (const key of Object.keys(values)) {
      const v = values[key];
      const laterLook = k === 'decor' && groups.decor.includes(key) && typeof v === 'string' && DECOR_NAME.test(v) && !schema.theme.decor[key].includes(v);
      if (!groups[k].includes(key) || laterLook) unknown.push(`${k}.${key}`);
      else kept[key] = v;
    }
    out[k] = kept;
  }
  return { theme: out, unknown: unknown.sort(byCodePoints) };
}

export function createRenderer(schema, theme, baseCss) {
  validateTheme(schema, theme);
  const components = new Map(schema.components.map((c) => [c.name, c]));
  // By component, its attributes of an address and their kind (safeUrl).
  const urlKinds = new Map(schema.components.map((c) => [c.name, (c.attributes ?? []).filter((a) => a.type === 'url' || a.type === 'embed')
    .map((a) => [a.name, a.type === 'embed' ? 'embed' : a.name === 'src' ? 'src' : 'href'])]));
  // `node` without the addresses safeUrl would not write (the same node when there is none).
  const withSafeUrls = (node) => {
    const drop = (urlKinds.get(node.type) ?? []).filter(([attr, kind]) => typeof node.props[attr] === 'string' && !safeUrl(node.props[attr], kind, schema.embedSources ?? [])).map(([attr]) => attr);
    if (drop.length === 0) return node;
    const props = { ...node.props };
    for (const attr of drop) delete props[attr];
    return { ...node, props };
  };
  const sanitizers = new Map(schema.components.filter((c) => c.kind === 'raw').map((c) => [c.name, createSanitizer(c.sanitize, schema.urlSchemes)]));
  const forms = schema.forms;
  // The words a form writes, in the page's language (rendering.md §7.15): its own, its primary
  // subtag's, or Japanese.
  const ownWords = (k) => (Object.prototype.hasOwnProperty.call(forms.words, k) ? forms.words[k] : undefined);
  const wordsFor = (lang) => ownWords(lang) ?? ownWords(String(lang).split('-')[0].toLowerCase()) ?? forms.words.ja;
  // The site's parts (rendering.md §7.20): a page is expanded before it is written, only when they are
  // given. Without them a Part writes nothing. `lenient` (a page written again after its part changed)
  // keeps a slot's own content where a Fill does not fit it.
  let partsOf = null;
  const expanded = (doc, parts, lenient = false) => (parts == null ? { doc, raws: null } : (partsOf ??= createParts(schema)).expand(doc, parts, { lenient }));
  // A page in its layout (rendering.md §7.21): expanded before the parts, only when one is given; a
  // TemplateError says why it cannot be.
  let templatesOf = null;
  const templated = (doc, template) => (template == null ? doc : (templatesOf ??= createTemplates(schema)).expandTemplate(template, doc));

  function classesOf(comp, props) {
    const r = comp.render;
    const list = r.class ? [r.class] : [];
    for (const entry of r.classes ?? []) {
      const [attr, prefix = attr] = entry.split(':');
      if (Object.prototype.hasOwnProperty.call(props, attr)) list.push(`wge-${prefix}-${slug(props[attr])}`);
    }
    return list;
  }

  // The attributes a part's props give (`attrs`), its fixed ones unless a prop of the same name gives
  // it (`fixed`: an Image's loading), and those that come with a prop (`with`: rel="noopener" with a
  // target, rendering.md §7.13).
  function attrsOf(r, props) {
    const has = (k) => Object.prototype.hasOwnProperty.call(props, k);
    let s = '';
    for (const attr of r.attrs ?? []) {
      if (has(attr)) s += ` ${attr}="${escapeAttr(props[attr])}"`;
    }
    for (const [k, v] of r.fixed ?? []) {
      if (!((r.attrs ?? []).includes(k) && has(k))) s += ` ${k}="${escapeAttr(v)}"`;
    }
    for (const [attr, pairs] of Object.entries(r.with ?? {})) {
      if (has(attr)) for (const [k, v] of pairs) s += ` ${k}="${escapeAttr(v)}"`;
    }
    return s;
  }

  // The attributes the place an Embed loads from asks for (embedRules, rendering.md §7.17): a video
  // player's, after the fixed ones. Other places get none, so their iframes are as before.
  function sourceAttrs(r, props) {
    const value = r.sourceAttrs ? props[r.sourceAttrs] : undefined;
    if (typeof value !== 'string') return '';
    const source = Object.keys(schema.embedRules ?? {}).find((s) => value.startsWith(s));
    return source ? schema.embedRules[source].attrs.map(([k, v]) => ` ${k}="${escapeAttr(v)}"`).join('') : '';
  }

  function openTag(comp, node, path) {
    const r = comp.render;
    let tag = r.tag.replace(/\{([a-z]+)\}/g, (_, k) => node.props[k]);
    // A tag chosen by an attribute that is there (a numbered list is <ol>, rendering.md §7.16).
    for (const [attr, other] of Object.entries(r.tagWith ?? {})) {
      if (Object.prototype.hasOwnProperty.call(node.props, attr)) tag = other;
    }
    let s = `<${tag}`;
    if (path) s += ` data-wge-path="${path.join('.')}"`;
    const classes = classesOf(comp, node.props);
    if (classes.length > 0) s += ` class="${classes.join(' ')}"`;
    s += attrsOf(r, node.props) + sourceAttrs(r, node.props);
    return [tag, s + '>'];
  }

  // `labels` carry where a link to the blog goes (BlogLink) into the words.
  function inline(children, labels = {}) {
    return children.map((c) => (c.type === 'text' ? escapeText(c.value) : renderNode(c, '', null, false, false, labels))).join('');
  }

  // A link to the blog's contents or its feed (BlogLink, rendering.md §7.21): to where the server says
  // for the page, its classes saying which. Where there is none (no blog, no feed) its words only; in
  // the editor's preview a link to nowhere, so that its words edited in place read back as it.
  function blogLink(comp, node, labels) {
    const href = node.props.to === 'feed' ? labels.feedHref : labels.blogHref;
    const words = inline(node.children, labels);
    const [tag, open] = openTag(comp, node, null);
    if (typeof href === 'string') return `${open.replace(/>$/, ` href="${escapeAttr(href)}">`)}${words}</${tag}>`;
    return labels.preview ? `${open}${words}</${tag}>` : words;
  }

  // A field of a form (rendering.md §7.15): its label (with "required" in words when it is), its
  // hint and its control, in a box of its own. The ids come from the form's name and the field's.
  // Radio buttons and a group of check boxes are a fieldset named by its legend, each choice's id the
  // field's and its number after "_" (which no field's name has, so no other field's id is one).
  function renderField(node, indent, at, labels) {
    const p = node.props;
    const has = (k) => Object.prototype.hasOwnProperty.call(p, k);
    const words = wordsFor(labels.lang ?? 'ja');
    const id = `wge-${labels.form?.name ?? ''}_${p.name}`;
    // A group of check boxes required says so in its legend; its boxes are not each required (that
    // would be all of them): the server checks "one at least" (forms.md §2.3).
    const required = p.required === 'true';
    const check = p.type === 'checkbox';
    const group = p.type === 'radio' || p.type === 'checkboxes';
    const hint = has('hint') && p.hint !== '' ? `<p class="wge-field-hint" id="${id}_hint">${escapeText(p.hint)}</p>` : null;
    const mark = required ? ` <span class="wge-field-required">${escapeText(words.required)}</span>` : '';
    const label = group ? `<legend class="wge-field-label">${escapeText(p.label)}${mark}</legend>` : `<label class="wge-field-label" for="${id}">${escapeText(p.label)}${mark}</label>`;
    const named = ` id="${id}" name="${p.name}"`;
    const typed = ['text', 'email', 'tel', 'textarea', 'select'].includes(p.type);
    const tail = (required ? ' required=""' : '') + (has('autocomplete') && typed ? ` autocomplete="${p.autocomplete}"` : '') + (hint ? ` aria-describedby="${id}_hint"` : '');
    const max = forms.maxLength[p.type];
    if (group) {
      const box = p.type === 'radio' ? 'radio' : 'checkbox';
      const choices = (has('options') ? p.options.split('|') : []).map((c, i) => `<div class="wge-field-choice"><input class="wge-field-check" type="${box}" id="${id}_${i + 1}" name="${p.name}" value="${escapeAttr(c)}"${required && p.type === 'radio' ? ' required=""' : ''}><label for="${id}_${i + 1}">${escapeText(c)}</label></div>`);
      const lines = [label, ...(hint ? [hint] : []), ...choices];
      return `<fieldset${at} class="wge-field" id="${id}"${hint ? ` aria-describedby="${id}_hint"` : ''}>${lines.map((l) => `\n${indent}  ${l}`).join('')}\n${indent}</fieldset>`;
    }
    // A range (forms.md §2.3), written only in the shape its kind takes (publishing refuses another).
    const range = (attr, shape) => (has(attr) && shape.test(p[attr]) ? ` ${attr}="${p[attr]}"` : '');
    const bounds = p.type === 'number' ? range('min', FORM_NUMBER) + range('max', FORM_NUMBER) + range('step', FORM_STEP) : '';
    let control;
    if (p.type === 'date') {
      // max: a year of four digits, as the server takes (a browser lets one type six), unless an earlier last day is written.
      const last = range('max', FORM_DATE);
      control = [`<input class="wge-field-input" type="date"${named}${range('min', FORM_DATE)}${last !== '' ? last : ' max="9999-12-31"'}${tail}>`];
    } else if (p.type === 'number' && bounds !== '') {
      // With a least, a most or a step: a number box the browser checks (range, step), as the server does.
      control = [`<input class="wge-field-input" type="number"${named}${bounds}${tail}>`];
    } else if (p.type === 'number') {
      // Digits only, as the server takes: a text box the browser checks (pattern, maxlength) and phones type in digits.
      control = [`<input class="wge-field-input" type="text" inputmode="numeric" pattern="[0-9]*"${named} maxlength="${max}" title="${escapeAttr(words.digits)}"${tail}>`];
    } else if (p.type === 'textarea') {
      control = [`<textarea class="wge-field-input"${named} rows="6" maxlength="${max}"${tail}></textarea>`];
    } else if (p.type === 'select') {
      const choices = has('options') ? p.options.split('|') : [];
      control = [`<select class="wge-field-input"${named}${tail}>`, `  <option value="">${escapeText(words.choose)}</option>`, ...choices.map((c) => `  <option value="${escapeAttr(c)}">${escapeText(c)}</option>`), '</select>'];
    } else if (check) {
      control = [`<input class="wge-field-check" type="checkbox"${named} value="on"${tail}>`];
    } else {
      control = [`<input class="wge-field-input" type="${p.type}"${named} maxlength="${max}"${tail}>`];
    }
    const lines = check ? [...control, label, ...(hint ? [hint] : [])] : [label, ...(hint ? [hint] : []), ...control];
    return `<div${at} class="wge-field${check ? ' wge-field-checkbox' : ''}">${lines.map((l) => `\n${indent}  ${l}`).join('')}\n${indent}</div>`;
  }

  // A contact form (rendering.md §7.15). Only where the server says where it sends (formAction)
  // does it send: with that address, and a field robots fill in and people do not see. Otherwise it
  // says it cannot be sent and its button is disabled, so nothing typed goes anywhere (a form with
  // no address would post to the page itself). In the editor it is a box, never a form.
  function renderForm(comp, node, indent, path, trustRaw, inert, labels, at) {
    const preview = Boolean(path) || inert;
    const action = preview || !labels.formAction ? null : labels.formAction(node.props);
    const live = typeof action === 'string' && action !== '';
    const words = wordsFor(labels.lang ?? 'ja');
    const inner = `${indent}  `;
    const tag = preview ? comp.render.editTag : comp.render.tag;
    const open = preview ? `<${tag}${at} class="${classesOf(comp, node.props).join(' ')}">`
      : openTag(comp, node, null)[1].replace(/>$/, live ? ` action="${escapeAttr(action)}">` : '>');
    const trapId = `wge-${node.props.name}-trap`;
    const first = preview ? []
      : live ? [`<div class="wge-form-trap" aria-hidden="true">\n${inner}  <label for="${trapId}">${escapeText(words.trap)}</label>\n${inner}  <input type="text" id="${trapId}" name="${forms.trap}" tabindex="-1" autocomplete="off">\n${inner}</div>`]
        : [`<p class="wge-form-closed">${escapeText(words.closed)}</p>`];
    const own = { ...labels, form: { name: node.props.name, live } };
    const kids = [...first, ...node.children.map((c, i) => renderNode(c, inner, path && [...path, i], trustRaw, inert, own)).filter((s) => s !== null)];
    if (kids.length === 0) return `${open}</${tag}>`;
    return open + kids.map((k) => `\n${inner}${k}`).join('') + `\n${indent}</${tag}>`;
  }

  // A block with lines of its own around its children (rendering.md §7.17). A disclosure writes its
  // summary first, from an attribute. A quotation with a source goes in a <figure>, the source as its
  // caption: a link when the quotation names its address. In the editor a block that HTML draws as a
  // control (a disclosure) is a plain box (render.editTag), so no click or key there folds it and it
  // stays open to be written in. The path goes on the outermost element.
  function renderFramed(comp, node, indent, path, trustRaw, inert, labels, at) {
    const r = comp.render;
    const p = node.props;
    const plain = path || inert ? r.editTag : undefined;
    const cap = r.caption && typeof p[r.caption.attr] === 'string' && p[r.caption.attr] !== '' ? r.caption : null;
    const own = cap ? `${indent}  ` : indent;
    const inner = `${own}  `;
    const [tag, open] = plain ? [plain, `<${plain}${cap ? '' : at} class="${classesOf(comp, p).join(' ')}">`] : openTag(comp, node, cap ? null : path);
    const lines = [];
    if (r.summary) {
      const summaryTag = plain ? 'div' : 'summary';
      lines.push(`<${summaryTag} class="${r.summary.class}">${escapeText(p[r.summary.attr] ?? '')}</${summaryTag}>`);
    }
    node.children.forEach((c, i) => {
      const s = renderNode(c, inner, path && [...path, i], trustRaw, inert, labels);
      if (s !== null) lines.push(s);
    });
    const body = lines.length === 0 ? `${open}</${tag}>` : open + lines.map((l) => `\n${inner}${l}`).join('') + `\n${own}</${tag}>`;
    if (!cap) return body;
    const words = escapeText(p[cap.attr]);
    const source = Object.prototype.hasOwnProperty.call(p, cap.href) ? `<a href="${escapeAttr(p[cap.href])}">${words}</a>` : words;
    return `<figure${at} class="${cap.class}">\n${own}${body}\n${own}<figcaption class="${cap.captionClass}">${source}</figcaption>\n${indent}</figure>`;
  }

  // Returns null for nodes that are not published (comments).
  // `path` is set only in the editor preview: blocks get data-wge-path, and Html becomes
  // an inert placeholder so its content never runs inside the editor. `inert` is the preview of
  // what is not edited there (the site's header and footer): the same placeholders, no paths.
  // Otherwise Html content is sanitized unless `trustRaw` says its author may publish raw HTML (§7).
  // `labels` name the frames in the editor: `collection(props)` a Collection's (the type's name,
  // data.md §4), `langSwitch` the language switch's (i18n.md §4), `embed(props)` an Embed's. They also carry the page's
  // language (`lang`), where a form sends (`formAction(props)`) and the form being written (`form`),
  // and the Html blocks that came from parts (`partRaws`), written sanitized whatever `trustRaw` says.
  // A Part left as it is (no parts given) writes nothing, nor does a Fill. In the editor's preview with
  // parts (`inPlace`), a Part is drawn where it stands (partInPlace). A part of a part's copy marked as
  // a slot there (`editSlot`) says so on its element (data-wge-slot), to be written in. `layout(type,
  // props)` names a layout's frames in the editor (its Content and the blog's parts, rendering.md
  // §7.21), and `blogHref`, `feedHref` and `preview` tell a link to the blog (BlogLink) where it goes.
  function renderNode(node, indent, path, trustRaw, inert = false, labels = {}) {
    const out = renderNodeOwn(node, indent, path, trustRaw, inert, labels);
    return out !== null && typeof node.editSlot === 'string' ? withAttrs(out, ` data-wge-slot="${escapeAttr(node.editSlot)}"`) : out;
  }

  function renderNodeOwn(node, indent, path, trustRaw, inert = false, labels = {}) {
    if (node.type === 'Part' && path && labels.inPlace) return partInPlace(node, indent, path, labels);
    if (node.type === 'comment' || node.type === 'Part' || node.type === 'Fill') return null;
    const comp = components.get(node.type);
    const at = path ? ` data-wge-path="${path.join('.')}"` : '';
    if (comp.kind === 'raw') {
      if (path || inert) return `<div${at} class="wge-edit-raw">Html</div>`;
      // As written: every Html (trustRaw true), or those of the contents listed (an admin trusted them,
      // rendering.md §7.23); never one from a part, nor one that does not end closed.
      const trusted = trustRaw === true || (Array.isArray(trustRaw) && trustRaw.includes(node.raw));
      return trusted && !labels.partRaws?.has(node) && rawHtmlProblem(node.raw) === null ? node.raw : sanitizers.get(node.type)(node.raw);
    }
    // An address safeUrl would not write is left out, as if it were not there.
    node = withSafeUrls(node);
    // An Embed loads another page: in the editor (on the editor's own origin) it is a frame with its
    // title only, the size it will take, and nothing loaded.
    if ((path || inert) && comp.preview === 'placeholder') {
      // A page drawn in its layout in the editor (rendering.md §7.21): the page's own preview, with
      // its own paths, where the layout's Content is.
      if (comp.render.content && typeof labels.contentHtml === 'string') return labels.contentHtml;
      const words = comp.render.collection ? (labels.collection?.(node.props) ?? node.props.type)
        : comp.render.langSwitch ? (labels.langSwitch ?? comp.name)
          : comp.render.content || comp.render.blog ? (labels.layout?.(node.type, node.props) ?? comp.name)
            : (labels.embed?.(node.props) ?? node.props.title ?? comp.name);
      return `<div${at} class="${['wge-edit-raw', ...classesOf(comp, node.props)].join(' ')}">${escapeText(words)}</div>`;
    }
    // A layout's Content left as it is (no page put in it) writes nothing (rendering.md §7.21).
    if (comp.render.content) return null;
    if (comp.render.blogLink) return blogLink(comp, node, labels);
    // A form, its fields and its button (rendering.md §7.15).
    if (comp.render.field) return renderField(node, indent, at, labels);
    if (comp.render.form) return renderForm(comp, node, indent, path, trustRaw, inert, labels, at);
    // A disclosure and a quotation (rendering.md §7.17).
    if (comp.render.summary || comp.render.caption) return renderFramed(comp, node, indent, path, trustRaw, inert, labels, at);
    if (comp.render.submit) {
      // Written in, in the editor: a button would take the space key and the caret.
      if (path || inert) return `<${comp.render.editTag}${at} class="${classesOf(comp, node.props).join(' ')}">${inline(node.children, labels)}</${comp.render.editTag}>`;
      const [tag, open] = openTag(comp, node, null);
      return `${labels.form?.live ? open : open.replace(/>$/, ' disabled="">')}${inline(node.children, labels)}</${tag}>`;
    }
    const [tag, open] = openTag(comp, node, path);
    // An element that HTML does not leave open (iframe) still gets its end tag. A block that may
    // link (a picture with a link, rendering.md §7.7) is wrapped in <a> when it has one.
    if (comp.kind === 'void' || comp.kind === 'inline-void') {
      const out = comp.render.close ? `${open}</${tag}>` : open;
      const link = comp.render.link;
      if (link && Object.prototype.hasOwnProperty.call(node.props, link.attr)) return `<a class="${link.class}" href="${escapeAttr(node.props[link.attr])}"${attrsOf(link, node.props)}>${out}</a>`;
      return out;
    }
    if (comp.kind === 'container') {
      // `inner` wraps the children in one more element (a table's rows in <tbody>, which browsers
      // add anyway), so the page's elements are the ones written.
      const wrap = comp.render.inner;
      const inner = indent + (wrap ? '    ' : '  ');
      // A stacked table's cells say their column's heading (rendering.md §7.22): the table gives its
      // rows the headings' words, and a row gives each of its cells the one of its place. Never in the
      // editor, where a cell is written in.
      const cl = comp.render.cellLabels;
      const words = cl && !path && !inert && node.props[cl.attr] === cl.value ? columnWords(node) : null;
      let place = 0;
      const kids = node.children.map((c, i) => {
        const own = words ? { ...labels, cellWords: words, cellClass: cl.class }
          : labels.cellWords ? { ...labels, cellWords: null, cellWord: c.type === 'comment' ? null : labels.cellWords[place++] ?? null } : labels;
        return renderNode(c, inner, path && [...path, i], trustRaw, inert, own);
      }).filter((s) => s !== null);
      if (wrap) {
        if (kids.length === 0) return `${open}<${wrap}></${wrap}></${tag}>`;
        return `${open}\n${indent}  <${wrap}>` + kids.map((k) => `\n${inner}${k}`).join('') + `\n${indent}  </${wrap}>\n${indent}</${tag}>`;
      }
      if (kids.length === 0) return `${open}</${tag}>`;
      return open + kids.map((k) => `\n${inner}${k}`).join('') + `\n${indent}</${tag}>`;
    }
    const label = comp.render.label && typeof labels.cellWord === 'string' && /[^ \t\n\r]/.test(labels.cellWord)
      ? `<span class="${labels.cellClass}" aria-hidden="true">${escapeText(labels.cellWord)}</span>` : '';
    return `${open}${label}${inline(node.children, labels)}</${tag}>`;
  }

  // The words of a table's column headings (rendering.md §7.22), by the place of a cell in its row: from
  // the first row with a heading of a column (scope="col"), its text without its marks (a line break a
  // space); '' where a place has no heading of a column. Null without such a row.
  function columnWords(table) {
    const cells = (row) => row.children.filter((c) => c.type !== 'comment');
    const row = table.children.find((r) => r.type !== 'comment' && cells(r).some((c) => c.props?.scope === 'col'));
    return row ? cells(row).map((c) => (c.props?.scope === 'col' ? plainText(c.children) : '')) : null;
  }

  function plainText(nodes) {
    return nodes.map((n) => (n.type === 'text' ? n.value : n.type === 'comment' ? '' : n.type === 'Br' ? ' ' : plainText(n.children ?? []))).join('');
  }

  // `annotate` and `inert` are for the editor preview only; published pages never carry them.
  // `lang` is the page's language (a form's words), and `formAction(props)` where a form sends, or
  // null when it cannot be sent (rendering.md §7.15).
  // `embedLabel(props)` names an Embed's frame in the editor (a video's title and id, rendering.md
  // §7.17); without it, or when it gives nothing, the frame shows the Embed's title.
  // `parts` names the site's parts' definitions (rendering.md §7.20): each Part is expanded first, and
  // a PartError says why one cannot be; `partsLenient` as expand's `lenient`. With `annotate` (the
  // editor's preview), nothing is expanded first: each Part is drawn where it stands (partInPlace), so
  // that every path is the page's own. `template` is the page's layout (rendering.md §7.21): the page is
  // put in it before the parts are expanded (in the preview too, so its paths are then the layout's
  // with the page in it), and a TemplateError says why it cannot be. `blogHref` and `feedHref` are where
  // links to the blog and its feed go from the page (BlogLink); `layoutLabel(type, props)` names a
  // layout's frames in the editor.
  function renderFragment(doc, indent = '', options = {}) {
    const hrefs = blogHrefs(options);
    const inLayout = templated(doc, options.template);
    // The editor's preview (annotate): every path is the page's own, so each Part is drawn where it
    // stands instead of the page being expanded first (rendering.md §7.20).
    if (options.annotate && options.parts != null) return fragment(inLayout, indent, { ...options, ...hrefs }, null, options.parts);
    const { doc: page, raws } = expanded(inLayout, options.parts, options.partsLenient === true);
    return fragment(page, indent, { ...options, ...hrefs }, raws);
  }

  // `partLabel(name, code)` names, in the editor's preview, the frame of a Part that cannot be drawn.
  // `contentHtml` is written in place of a layout's Content in the editor's preview (a page drawn in its
  // layout: the page's own preview, with its own paths).
  function fragment(doc, indent, { annotate = false, trustRaw = false, inert = false, collectionLabel = null, langSwitchLabel = null, lang = 'ja', formAction = null, embedLabel = null, partLabel = null, layoutLabel = null, blogHref = null, feedHref = null, contentHtml = null } = {}, partRaws = null, inPlace = null) {
    const labels = { collection: collectionLabel, langSwitch: langSwitchLabel, lang, formAction, embed: embedLabel, partRaws, inPlace, partLabel, layout: layoutLabel, blogHref, feedHref, preview: annotate || inert, contentHtml };
    return doc.children
      .map((c, i) => renderNode(c, indent, annotate ? [i] : null, trustRaw, inert, labels))
      .filter((s) => s !== null)
      .map((s) => `${indent}${s}\n`)
      .join('');
  }

  // A Part in the editor's preview (rendering.md §7.20): its part's copy with its Fills, drawn inert (an
  // Embed or Html in it is a frame, nothing loaded), with the Part's path on each of its top elements so
  // that choosing it chooses the Part, and none inside (they are no blocks of the page). Its slots say
  // which they are. One that cannot be drawn (no such part, not published, a Fill that does not fit
  // any more…) is a frame with the Part's path and its words, so that it can still be chosen and removed.
  function partInPlace(node, indent, path, labels) {
    const at = ` data-wge-path="${path.join('.')}" data-wge-part-at="${path.join('.')}"`;
    const table = labels.inPlace;
    const def = table instanceof Map ? table.get(node.props.name) : Object.prototype.hasOwnProperty.call(table, node.props.name) ? table[node.props.name] : undefined;
    let pieces;
    try {
      pieces = (partsOf ??= createParts(schema)).expand({ type: 'document', children: [node] }, table).doc.children;
    } catch (e) {
      if (!(e instanceof PartError)) throw e;
      return `<div${at} class="wge-edit-raw wge-edit-part">${escapeText(labels.partLabel?.(node.props.name, e.code) ?? node.props.name)}</div>`;
    }
    // The copy has the definition's shape: its slots are where they are in the definition.
    const mark = (list, defList) => defList.forEach((d, i) => {
      if (!d || d.type === 'text' || d.type === 'comment' || !list[i]) return;
      if (typeof d.props?.slot === 'string') list[i].editSlot = d.props.slot;
      if (d.children && list[i].children) mark(list[i].children, d.children);
    });
    mark(pieces, def?.children ?? []);
    const out = pieces.map((p) => renderNode(p, indent, null, false, true, { ...labels, inPlace: null })).filter((s) => s !== null && s !== '').map((s) => withAttrs(s, at));
    return out.length === 0 ? `<div${at} class="wge-edit-raw wge-edit-part">${escapeText(node.props.name)}</div>` : out.join(`\n${indent}`);
  }

  // `header` and `footer` are the site's own parts (site.md §5), written around <main> when given.
  function hasSkipLink(node) {
    return node.type === 'SkipLink' || (node.children ?? []).some(hasSkipLink);
  }

  // A form in the header or footer never sends (`formAction` is the page's own forms'). `parts`
  // expands the Parts of the page, the header and the footer alike (rendering.md §7.20). `template` is
  // the page's layout, the page put in it first (§7.21; never the header's or footer's), and `blogHref`
  // and `feedHref` where links to the blog and its feed go from the page, in its header and footer too.
  // `headerLang` and `footerLang` are the languages the header and footer are written in, when the
  // server knows them (i18n.md §5): one other than the page's says so on its element (rendering.md §7.22).
  function renderPage(doc, { title, lang = 'ja', stylesheetHref = 'style.css', trustRaw = false, head = {}, header = null, footer = null, scripts = null, formAction = null, parts = null, partsLenient = false, template = null, blogHref = null, feedHref = null, headerLang = null, footerLang = null }) {
    if (!LANG.test(lang)) throw new RenderError('E_LANG', 'lang', said('source-errors.page.lang'));
    for (const [key, value] of [['headerLang', headerLang], ['footerLang', footerLang]]) {
      if (value !== null && (typeof value !== 'string' || !LANG.test(value))) throw new RenderError('E_LANG', key, said('source-errors.page.lang'));
    }
    const partLang = { header: headerLang ?? lang, footer: footerLang ?? lang };
    const given = (k) => head?.[k] !== null && head?.[k] !== undefined;
    const [policy, scriptTags] = scriptLines(scripts, given('analytics'), given('tagManager'));
    const hrefs = blogHrefs({ blogHref, feedHref });
    // The page, the header and the footer are expanded and written one at a time, so that one
    // expansion is held at once (rendering.md §7.20); a skip link is looked for in each as it is expanded.
    let skip = false;
    const written = {};
    // A list of trusted contents is the page's own, never the header's or the footer's (rendering.md §7.23).
    const aroundRaw = Array.isArray(trustRaw) ? false : trustRaw;
    for (const [k, d, options] of [['main', doc, { trustRaw, lang, formAction, ...hrefs }], ['header', header, { trustRaw: aroundRaw, lang: partLang.header, ...hrefs }], ['footer', footer, { trustRaw: aroundRaw, lang: partLang.footer, ...hrefs }]]) {
      if (d == null) continue;
      const x = expanded(k === 'main' ? templated(d, template) : d, parts, partsLenient);
      skip = skip || hasSkipLink(x.doc);
      written[k] = fragment(x.doc, '  ', options, x.raws);
    }
    const part = (tag, cls, html) => (html === undefined ? [] : [`<${tag} class="${cls}"${partLang[tag] === lang ? '' : ` lang="${partLang[tag]}"`}>`, `${html}</${tag}>`]);
    // The head is checked here, as before (after the page), so that what is written above it
    // (Google Tag Manager's lines) is only ever what was checked.
    const headPart = headLines(title, head, lang);
    // The tab's and the search results' title, the site's name with it (head.documentTitle, rendering.md
    // §5.2); og:title and the structured data keep the page's own.
    const shown = typeof head.documentTitle === 'string' && head.documentTitle !== '' ? head.documentTitle : title;
    return [
      '<!doctype html>',
      `<html lang="${lang}">`,
      '<head>',
      '<meta charset="utf-8">',
      '<meta name="viewport" content="width=device-width, initial-scale=1">',
      ...policy,
      // Google Tag Manager (head.tagManager) as high as may be: after the policy, which must come first to hold.
      ...tagManagerLines(head),
      `<title>${escapeText(shown)}</title>`,
      ...headPart,
      // The theme's fonts, before the site's own stylesheet (rendering.md §4), Google's hosts connected first.
      ...fontLinks(theme.font.stylesheet),
      `<link rel="stylesheet" href="${escapeAttr(stylesheetHref)}">`,
      ...scriptTags,
      // Google Analytics (head.analytics, checked with the head above) last.
      ...analyticsLines(head),
      '</head>',
      '<body>',
      ...part('header', 'wge-site-header', written.header),
      // A skip link (rendering.md §7.13) anywhere on the page has the main part to go to.
      skip ? '<main class="wge-page" id="wge-main">' : '<main class="wge-page">',
      `${written.main}</main>`,
      ...part('footer', 'wge-site-footer', written.footer),
      '</body>',
      '</html>',
      '',
    ].join('\n');
  }

  // `forms` keeps the rules of base.css's "@forms" block: a site has them while a published page
  // has a form (rendering.md §7.15), so a site without one gets the stylesheet it had before. `layout`
  // keeps those of its "@layout" block the same way, while the site uses layouts or their parts (§7.21).
  // Whether every bracket ("[", "(", "{") is closed by its own kind, innermost first, outside the strings
  // (the review of #263, low 1): one left open takes all after it. As the PHP's bracketsClosed.
  // A string not closed, or one with a line break in it (the browser ends a string there: the second
  // review of #263), is as a bracket not closed. Only the quotes, brackets and line breaks are looked
  // at, the rest taken out first (the same review, low 2).
  function bracketsClosed(whole) {
    const css = whole.replace(/[^"'[\](){}\n\r\f]+/g, '');
    const open = [];
    const pairs = { ']': '[', ')': '(', '}': '{' };
    for (let i = 0; i < css.length; i++) {
      const c = css[i];
      if (c === '"' || c === "'") {
        const end = css.indexOf(c, i + 1);
        if (end === -1 || /[\n\r\f]/.test(css.slice(i + 1, end))) return false;
        i = end;
      } else if (c === '[' || c === '(' || c === '{') {
        open.push(c);
      } else if (c in pairs && open.pop() !== pairs[c]) {
        return false;
      }
    }
    return open.length === 0;
  }

  // The plugins' styles as lines of the stylesheet (plugins.md §12), after a line naming each plugin:
  // checked again after the server's checker (E_STYLES), as the PHP's pluginStyleLines.
  function pluginStyleLines(styles) {
    if (!Array.isArray(styles)) throw new RenderError('E_STYLES', 'pluginStyles', said('source-errors.styles.list'));
    return styles.flatMap((s, i) => {
      if (s === null || typeof s !== 'object' || Array.isArray(s) || Object.keys(s).join(',') !== 'id,css') throw new RenderError('E_STYLES', `pluginStyles[${i}]`, said('source-errors.styles.only'));
      if (typeof s.id !== 'string' || !/^[a-z][a-z0-9-]{0,31}$/.test(s.id)) throw new RenderError('E_STYLES', `pluginStyles[${i}].id`, said('source-errors.styles.id'));
      if (typeof s.css !== 'string' || !stylesGuarded(s.css)) throw new RenderError('E_STYLES', `pluginStyles[${i}].css`, said('source-errors.styles.checked'));
      return [`/* plugin ${s.id} */`, s.css];
    });
  }

  // The guard after the server's checker (E_STYLES), as the PHP's stylesGuarded: no "<", no backslash, no
  // comment, no @ rule but @media (a layer's !important would be stronger than the preview's marks), and
  // brackets closed. Those that passed are kept as they were (the preview draws again with the same).
  const guarded = new Set();
  function stylesGuarded(css) {
    if (guarded.has(css)) return true;
    if (/[<\\]|\/\*|\*\/|@(?!media )/.test(css) || !bracketsClosed(css)) return false;
    if (guarded.size >= 64) guarded.clear();
    guarded.add(css);
    return true;
  }

  function stylesheet({ forms: withForms = false, layout: withLayout = false, plugins = null } = {}) {
    const vars = [];
    for (const k of schema.tokens.space) vars.push(`  --wge-space-${k}: ${theme.space[k]};`);
    for (const k of schema.theme.fontSize) vars.push(`  --wge-font-size-${k}: ${theme.fontSize[k]};`);
    // The headings' sizes on a wide screen, only when the theme has them: base.css falls back to its own.
    for (const k of schema.theme.fontSizeOptional) if (theme.fontSize[k] !== undefined) vars.push(`  --wge-font-size-${k}: ${theme.fontSize[k]};`);
    for (const k of schema.theme.width) vars.push(`  --wge-width-${k}: ${theme.width[k]};`);
    vars.push(`  --wge-radius: ${theme.radius};`);
    for (const k of schema.theme.color) vars.push(`  --wge-color-${k}: ${theme.color[k]};`);
    // The optional tokens are written only when the theme has them: where base.css uses one, it
    // falls back to the default look (rendering.md §4.1).
    for (const k of schema.theme.colorOptional) if (theme.color[k] !== undefined) vars.push(`  --wge-color-${k}: ${theme.color[k]};`);
    // A dark page (its words lighter than its ground): the browser draws its own parts dark too (a
    // form's fields and lists, the scroll bar; rendering.md §4.1). A light page writes nothing.
    if (darkPage(theme.color)) vars.push('  color-scheme: dark;');
    vars.push(`  --wge-font-body: ${theme.font.body};`);
    // The headings' font (design.md), only when the theme has one: base.css falls back to the body's.
    if (theme.font.heading !== undefined) vars.push(`  --wge-font-heading: ${theme.font.heading};`);
    if (theme.font.lineHeight !== undefined) vars.push(`  --wge-line-height: ${theme.font.lineHeight};`);
    if (theme.font.buttonWeight !== undefined) vars.push(`  --wge-button-weight: ${theme.font.buttonWeight};`);
    for (const k of schema.theme.logo) if (theme.logo?.[k] !== undefined) vars.push(`  --wge-logo-${k}: ${theme.logo[k]};`);
    const tokenRules = [];
    for (const k of schema.tokens.space) tokenRules.push(`.wge-gap-${slug(k)} { gap: var(--wge-space-${k}); }`);
    for (const k of schema.tokens.space) tokenRules.push(`.wge-padding-${slug(k)} { padding-block: var(--wge-space-${k}); }`);
    // A look the theme chooses by name (decor) is a block of base.css, kept only when chosen. The
    // rules for narrow screens (@narrow) are moved into the breakpoint's @media, and so are those of a
    // chosen look's block marked "@decor <name>=<value> @narrow" (rendering.md §7.22), before them.
    const narrow = [];
    const toNarrow = (rules) => narrow.push(...rules.replace(/\n$/, '').split('\n').map((line) => (line === '' ? '' : `  ${line}`)));
    const base = baseCss.replace(/\r\n/g, '\n').replace(/\n*$/, '\n')
      .replace(/\/\* @forms \*\/\n([\s\S]*?)\/\* @end \*\/\n/g, (_, rules) => (withForms ? rules : ''))
      .replace(/\/\* @layout \*\/\n([\s\S]*?)\/\* @end \*\/\n/g, (_, rules) => (withLayout ? rules : ''))
      .replace(/\/\* @decor ([a-z0-9]+)=([a-z0-9-]+)( @narrow)? \*\/\n([\s\S]*?)\/\* @end \*\/\n/g, (_, k, v, inNarrow, rules) => {
        if (theme.decor?.[k] !== v) return '';
        if (!inNarrow) return rules;
        toNarrow(rules);
        return '';
      })
      .replace(/\/\* @narrow \*\/\n([\s\S]*?)\/\* @end \*\/\n/g, (_, rules) => {
        toNarrow(rules);
        return '';
      });
    return [
      '/* WebGenEngine stylesheet. Generated from the theme; edit the theme instead. */',
      ':root {',
      ...vars,
      '}',
      base,
      ...tokenRules,
      '',
      `@media (max-width: ${theme.breakpoint}) {`,
      '  .wge-grid { grid-template-columns: minmax(0, 1fr); }',
      ...narrow,
      '}',
      // The plugins' styles last: after WGE's own rules, those for narrow screens too.
      ...(plugins === null ? [] : pluginStyleLines(plugins)),
      '',
    ].join('\n');
  }

  return { renderFragment, renderPage, stylesheet };
}
