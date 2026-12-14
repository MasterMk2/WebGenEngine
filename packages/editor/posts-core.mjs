// Small pure helpers for the list of pages (posts.mjs) and the editor: page IDs, a new post's
// first source, titles, and making a photo smaller before it is sent. Spec: docs/design/blog.md.
// Their words are the table's (words/<language>/pages.json, admin-english.md §17); a new page's first
// contents (postTemplate, notFoundTemplate, partTemplate's skip link) are the site's, not the screen's,
// and stay as they are.

import { words, wordsLang } from './words.mjs';

export const PAGE_ID = /^[a-z0-9][a-z0-9-]{0,63}$/;
export const MAX_TITLE = 120;

/** A new post's ID: its date and four random hex digits, such as 20261123-a3f9. */
export function newPostId(date, random = crypto.getRandomValues(new Uint8Array(2))) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) throw new Error('date must be YYYY-MM-DD');
  return `${date.replaceAll('-', '')}-${[...random].map((b) => b.toString(16).padStart(2, '0')).join('')}`;
}

/**
 * The words for a page deleted from the list (blog.md §2), as the list names it and its deleted
 * things: a post in a blog, else a site's page; in a site with its blog, a post when it was read as
 * one (`post`) or when its id is a new post's (it was not read).
 */
export function deletedWords({ site, blog, post = false, id = '', types = false }) {
  const isPost = !site || (blog && (post || /^\d{8}-[0-9a-f]{4}$/.test(id)));
  if (!site) return words('pages.deleted.blog-post');
  if (blog) return isPost ? words('pages.deleted.post') : words('pages.deleted.page');
  return words('pages.deleted.site-page');
}

/**
 * A publish whose files of the site could not all be written (the server's folder full, say): the
 * version is published, each file left as it was (site.md §3.3). `paths`: the answer's "unsaved"
 * ('' when there are none).
 */
export function unsavedWords(paths) {
  if (!Array.isArray(paths) || paths.length === 0) return '';
  return paths.length > 1 ? words('pages.unsaved.more', { path: paths[0], count: paths.length - 1 }) : words('pages.unsaved.one', { path: paths[0] });
}

// A part made by a module loaded on its own (review.mjs): null when the module is not there, or when
// making it throws, so the list is made all the same, as when the module is not loaded.
export function madeOr(make) {
  try {
    return make() ?? null;
  } catch {
    return null;
  }
}

/** Said after a page is published, its publishing taken back or taken off the site (requirements §3.3, editor-ux.md §6). */
export const SHOWN_LATER = words('pages.shown-later');

/**
 * `text` (a publish's or an unpublish's result) with SHOWN_LATER after it, on a server (`server`):
 * a rental server's cache in front of the site keeps the page as it was for some minutes (Xserver
 * 2, Shin 5). Said on every server, as the editor cannot tell whether one has a cache there; not on
 * the editor alone, which publishes to no site. A text ending with "。" gets one after it too.
 */
export function shownLater(text, server = true) {
  if (!server || text === '' || text.includes(SHOWN_LATER)) return text;
  return text.endsWith(wordsLang() === 'en' ? '.' : '。') ? words('pages.shown-later.after-sentence', { text, later: SHOWN_LATER }) : words('pages.shown-later.after', { text, later: SHOWN_LATER });
}

/**
 * Today's date in the given time zone (the site's: siteZone), as YYYY-MM-DD; in Japan's where the
 * browser does not know the zone.
 */
export function today(now = new Date(), timeZone = 'Asia/Tokyo') {
  let format;
  try {
    format = new Intl.DateTimeFormat('en', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' });
  } catch {
    format = new Intl.DateTimeFormat('en', { timeZone: 'Asia/Tokyo', year: 'numeric', month: '2-digit', day: '2-digit' });
  }
  const parts = Object.fromEntries(format.formatToParts(now).map((p) => [p.type, p.value]));
  return `${parts.year}-${parts.month}-${parts.day}`;
}

/** The site's time zone as ping says it (site-settings.md §12), else Japan's (the default; an edition's server). */
export const siteZone = (ping) => (typeof ping?.timeZone === 'string' && ping.timeZone !== '' ? ping.timeZone : 'Asia/Tokyo');

/** Text and attribute values of the source format: & < > and " as character references. */
export function sourceText(s) {
  return String(s).replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;');
}

/**
 * A new post's (or page's) first source: its title as the heading, and a paragraph to write over.
 * `heading` false: no heading of the title (a post while the posts' layout is published: its
 * PostTitle writes the title; classic-theme-import.md §8.3 の 2, §3.7.8).
 */
export function postTemplate(title, heading = true) {
  return [
    '<Section padding="lg" width="narrow">',
    '  <Stack gap="md">',
    ...(heading ? [`    <Heading level="1">${sourceText(title)}</Heading>`] : []),
    '    <Text>ここに本文を書きます。</Text>',
    '  </Stack>',
    '</Section>',
    '',
  ].join('\n');
}

/**
 * Whether the posts' layout is published (GET /api/pages' layouts: kind "post", published): a new post
 * is then made without a heading of its title (postTemplate), as the server's import of WordPress's
 * posts makes them (Api::postsInLayout).
 */
export const postsInLayout = (listed) => (Array.isArray(listed?.layouts) ? listed.layouts : []).some((l) => l !== null && typeof l === 'object' && l.kind === 'post' && l.published === true);

/** A title the server takes (one line, 1–120 characters), trimmed; null otherwise. */
export function cleanTitle(value) {
  const title = String(value ?? '').trim();
  // eslint-disable-next-line no-control-regex
  return title !== '' && [...title].length <= MAX_TITLE && !/[\u0000-\u001f\u007f]/.test(title) ? title : null;
}

/**
 * The title field's hint for page `id` (`of`: the page a translation is of). A site's top page and its
 * translations show the site's name alone in the browser's tab (rendering.md §5.2): their title is
 * shown in the list and when shared. Any other page: as index.html writes it.
 */
export function titleHint({ site, id, of = null }) {
  return site && (id === 'top' || of === 'top')
    ? words('pages.title-hint.top')
    : words('pages.title-hint');
}

/** The size to draw a photo at so its longer side is at most `max` (never larger than it is). */
export function fitWithin(width, height, max) {
  const scale = Math.min(1, max / Math.max(width, height));
  return { width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale)) };
}

// ------------------------------------------------ a site of pages (docs/design/site.md)

/** A site's page path as the server takes it: lower-case names joined by "/", ending in .html. */
export const SITE_PATH = /^(?:[a-z0-9][a-z0-9-]{0,63}\/){0,3}[a-z0-9][a-z0-9-]{0,63}\.html$/;
const RESERVED_FOLDERS = ['media', 'blog'];
export const HEADER = 'part-header';
export const FOOTER = 'part-footer';
/** The site's page for addresses it does not have (site.md §11): its id and its fixed address. */
export const NOT_FOUND = 'part-404';
export const NOT_FOUND_PATH = '404.html';

/** The first source of the page for addresses not found: what happened, and the way to the top page. */
export function notFoundTemplate() {
  return [
    '<Section padding="lg" width="narrow">',
    '  <Stack gap="md">',
    '    <Heading level="1">お探しのページは見つかりませんでした</Heading>',
    '    <Text>アドレスが変わったか、ページが無くなったのかもしれません。トップページから探してください。</Text>',
    '    <Button href="/" variant="primary">トップページへ</Button>',
    '  </Stack>',
    '</Section>',
    '',
  ].join('\n');
}
/** The header or footer; with `others` (the site's languages but the main one), each one's own too. */
export const isPart = (id, others = []) => id === HEADER || id === FOOTER || others.some((lang) => id === `${HEADER}-${lang}` || id === `${FOOTER}-${lang}`);

// ------------------------------------------------ pages in two languages (docs/design/i18n.md)

/** The languages WGE has words for, by the names a language switch shows. */
export const LANG_NAMES = { ja: words('common.lang.ja'), en: words('common.lang.en') };
/** The languages in the editor's own words (英語版を作る, ヘッダー（英語）). */
export const LANG_WORDS = { ja: words('pages.lang.ja'), en: words('pages.lang.en') };

/** The language of a language's own header or footer (part-header-en → en), else null. */
export function partLang(id) {
  return /^part-(?:header|footer)-([a-z]{2})$/.exec(String(id))?.[1] ?? null;
}

/** Where a translation goes by default: the original's path under the language's folder, or null
 *  when that is too deep (a page three folders down). */
export function translationPath(path, lang) {
  const at = `${lang}/${path}`;
  return SITE_PATH.test(at) ? at : null;
}

/**
 * A site's pages as the list shows them: each page in the main language with its translations by
 * language, then the translations whose original is not listed (deleted), in the order given.
 */
export function pairPages(pages) {
  const originals = pages.filter((p) => typeof p.of !== 'string');
  const listed = new Set(originals.map((p) => p.id));
  return {
    rows: originals.map((page) => ({ page, translations: Object.fromEntries(pages.filter((t) => t.of === page.id).map((t) => [t.lang, t])) })),
    orphans: pages.filter((t) => typeof t.of === 'string' && !listed.has(t.of)),
  };
}

/**
 * A path typed by a person, made the way the server keeps it, or null: "/Exhibitors" →
 * "exhibitors.html", "en/" → "en/index.html".
 */
export function cleanPath(value) {
  let path = String(value ?? '').trim().toLowerCase().replace(/^\/+/, '');
  if (path === '' || path.endsWith('/')) path += 'index.html';
  if (!path.endsWith('.html')) path += '.html';
  return SITE_PATH.test(path) && !RESERVED_FOLDERS.includes(path.split('/')[0]) ? path : null;
}

/** The page's address under the site: a last index.html is left off (en/index.html → en/). */
export function addressOf(path) {
  return String(path).replace(/(^|\/)index\.html$/, '$1');
}

// ------------------------------------------------ a page's address as a person writes it (site.md §3.1)

/** A name as typed, made the way a path is written: full-width letters and digits as half-width,
 *  capitals as small, spaces and underscores as hyphens. */
const typedName = (value) => String(value ?? '').normalize('NFKC').trim().toLowerCase().replace(/[\s_]+/g, '-').replace(/^\/+/, '');

/** What a person sees and types for a page's path: no .html, and a folder's first page as the
 *  folder (exhibitors.html → exhibitors, en/about.html → en/about, en/index.html → en/, index.html → ''). */
export function nameOfPath(path) {
  return addressOf(path).replace(/\.html$/, '');
}

/** The path of a page from the folder chosen ('' or 'en/') and the name typed ("Access",
 *  "ａｃｃｅｓｓ", "guide/map", "" for the folder's first page), or null when it cannot be one. */
export function pathFromName(folder, name) {
  return cleanPath(`${folder ?? ''}${typedName(name)}`);
}

/** The folders the paths are in, each ending in "/" (en/, guide/, guide/2026/), sorted. */
export function foldersOf(paths) {
  const folders = new Set();
  for (const path of paths) {
    const names = String(path).split('/');
    for (let i = 1; i < names.length; i++) folders.add(`${names.slice(0, i).join('/')}/`);
  }
  return [...folders].sort();
}

/**
 * The address a person is typing, read: its path (null when it cannot be one) and what is wrong
 * with it in their words (null when nothing is). `pages` are the pages listed ({id, title, path}),
 * `self` the id of the page whose address it is (its own path is not "taken"). The server checks
 * again: a deleted page's path is not listed here (path-taken), nor a file it did not write.
 */
export function readAddress(folder, name, pages = [], self = null) {
  const typed = typedName(name);
  const path = pathFromName(folder, name);
  if (path === null) {
    const names = `${folder ?? ''}${typed}`.split('/').filter(Boolean);
    let problem = words('pages.address.letters');
    if (/[^\x00-\x7f]/.test(typed)) problem = words('pages.address.not-ascii');
    else if (RESERVED_FOLDERS.includes(names[0])) problem = words('pages.address.reserved', { name: names[0] });
    else if (names.length > 4) problem = words('pages.address.too-deep');
    else if (names.some((n) => n.replace(/\.html$/, '').length > 64)) problem = words('pages.address.too-long');
    return { path: null, problem };
  }
  const other = pages.find((p) => p?.path === path && p.id !== self);
  return { path, problem: other ? words('pages.address.taken', { title: other.title || other.path }) : null };
}

/** The width of a name's field in ch, so that ".html" after it stands right after the name: what is
 *  typed (the placeholder while nothing is), wide letters (日本語) as two, and one for the caret. */
export function nameWidth(value, placeholder = '') {
  const width = (s) => [...String(s ?? '')].reduce((n, c) => n + (/[^\x00-\xff]/.test(c) ? 2 : 1), 0);
  return width(String(value ?? '') === '' ? placeholder : value) + 1;
}

/** Where a page is seen: under the site's address when it is known ("https://fest.example/"), else
 *  from the site's root ("/access.html"). */
export function addressShown(path, siteUrl = null) {
  const root = typeof siteUrl === 'string' && /^https?:\/\//.test(siteUrl) ? siteUrl.replace(/\/?$/, '/') : '/';
  return `${root}${addressOf(path)}`;
}

/** A link's address for a page of the site, from the site's root (site.md §3.1): publishing makes
 *  it relative to the page that links. index.html → /, en/index.html → /en/, about.html → /about.html. */
export function pageHref(path) {
  return `/${addressOf(path)}`;
}

/** A new page's id from its path, not one of `taken`: index.html → top, en/index.html → en-index. */
export function pageIdFor(path, taken = new Set()) {
  let base = path.replace(/\.html$/, '').replaceAll('/', '-').slice(0, 56).replace(/-+$/, '');
  if (base === 'index') base = 'top';
  // part-… are the site's header and footer, data-… the things of its data types (data.md §3).
  if (base.startsWith('part-') || base.startsWith('data-')) base = `page-${base}`.slice(0, 56);
  let id = base;
  for (let n = 2; taken.has(id); n++) id = `${base}-${n}`;
  return id;
}

/**
 * The first source of the header or footer: the name, linking to the top page ($home; null: no link).
 * The header starts with a skip link, as the starter's does (rendering.md §7.22); `skip: false` gives
 * the one before it had it (2026-12-12), for a header made then and never written in.
 */
export function partTemplate(id, siteName, home = '/', { skip = true } = {}) {
  const name = sourceText(siteName);
  if (id === HEADER) {
    const label = home === null ? name : `<Link href="${sourceText(home)}">${name}</Link>`;
    return [...(skip ? ['<SkipLink>本文へ移動</SkipLink>'] : []), '<Section padding="sm">', '  <Stack direction="horizontal" justify="between" align="center">', `    <Text size="lg">${label}</Text>`, '  </Stack>', '</Section>', ''].join('\n');
  }
  return ['<Section padding="sm">', `  <Text size="sm">${name}</Text>`, '</Section>', ''].join('\n');
}

const decodeAttr = (v) => v.replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');

/**
 * An Embed's place from what was typed or pasted: a map service gives a whole <iframe …>, so its
 * src is taken out (with its &amp; read back as &). A video on YouTube becomes its embed without
 * cookies (youtubeEmbedFrom), and null when the address is YouTube's but not one video's (a list, a
 * channel), so that the editor can say so. Anything else is the place as it was typed.
 */
export function embedSrcFrom(value) {
  const text = String(value ?? '').trim();
  const m = /<iframe\b[^>]*?\ssrc\s*=\s*(?:"([^"]*)"|'([^']*)')/i.exec(text);
  const src = m ? decodeAttr(m[1] ?? m[2]).trim() : text;
  return youtubeUrl(src) ? youtubeEmbedFrom(src) : src;
}

/** The title of a pasted <iframe …> (YouTube's "埋め込む" gives the video's), or null. */
export function embedTitleFrom(value) {
  const m = /<iframe\b[^>]*?\stitle\s*=\s*(?:"([^"]*)"|'([^']*)')/i.exec(String(value ?? ''));
  const title = m ? decodeAttr(m[1] ?? m[2]).trim() : '';
  return title === '' ? null : title;
}

// YouTube's own hosts (rendering.md §7.17), compared whole: a lookalike host is not one of them.
const YOUTUBE_HOSTS = new Set(['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com', 'youtu.be']);
const VIDEO_ID = /^[A-Za-z0-9_-]{11}$/;
// The longest start the schema's rule takes (6 digits).
const MAX_START = 999999;
const NOCOOKIE = 'https://www.youtube-nocookie.com/embed/';

// The address read as a URL when it is on YouTube (with or without "https://"), else null. An
// address with a user, a password or a port is not taken as YouTube's.
function youtubeUrl(text) {
  const withScheme = /^(?:(?:www|m|music)\.)?youtube(?:-nocookie)?\.com\/|^youtu\.be\//i.test(text) ? `https://${text}` : text;
  let url;
  try {
    url = new URL(withScheme);
  } catch {
    return null;
  }
  return /^https?:$/.test(url.protocol) && YOUTUBE_HOSTS.has(url.hostname) && !url.username && !url.password && !url.port ? url : null;
}

// Seconds from a start as YouTube writes it ("90", "90s", "1m30s", "1h2m3s"); 0 for none, nothing
// it can read, or more than the rule takes (the video then starts at its beginning).
function startSeconds(value) {
  const m = /^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s?)?$/.exec(value ?? '');
  if (!m || !value) return 0;
  const seconds = Number(m[1] ?? 0) * 3600 + Number(m[2] ?? 0) * 60 + Number(m[3] ?? 0);
  return seconds <= MAX_START ? seconds : 0;
}

/**
 * The address that embeds one YouTube video without cookies (https://www.youtube-nocookie.com/embed/
 * <id>, with ?start=<seconds> when the address starts it later), from the address of its page
 * (watch?v=), a short link (youtu.be/), a Short (shorts/), a live stream (live/) or an embed. Only the
 * id and the start are kept, and the address is written anew from them. null for anything else.
 */
export function youtubeEmbedFrom(value) {
  const url = youtubeUrl(String(value ?? '').trim());
  if (!url) return null;
  const path = url.pathname;
  const id = url.hostname === 'youtu.be' ? /^\/([^/]+)\/?$/.exec(path)?.[1]
    : /^\/watch\/?$/.test(path) ? url.searchParams.get('v')
      : /^\/(?:embed|shorts|live)\/([^/]+)\/?$/.exec(path)?.[1];
  if (!id || !VIDEO_ID.test(id)) return null;
  const start = startSeconds(url.searchParams.get('t') ?? url.searchParams.get('start') ?? new URLSearchParams(url.hash.slice(1)).get('t'));
  return `${NOCOOKIE}${id}${start > 0 ? `?start=${start}` : ''}`;
}

/** What the editor's frame of an Embed says: a video's title, id and start; null for other places. */
export function embedLabel(props) {
  const m = /^([A-Za-z0-9_-]{11})(?:\?start=([0-9]+))?$/.exec(String(props?.src ?? '').startsWith(NOCOOKIE) ? props.src.slice(NOCOOKIE.length) : '');
  if (!m) return null;
  const s = Number(m[2] ?? 0);
  const two = (n) => String(n).padStart(2, '0');
  if (s === 0) return words('pages.embed.video', { title: props.title ?? '', id: m[1] });
  const time = `${s >= 3600 ? `${Math.floor(s / 3600)}:${two(Math.floor(s / 60) % 60)}` : Math.floor(s / 60)}:${two(s % 60)}`;
  return words('pages.embed.video-at', { title: props.title ?? '', id: m[1], time });
}

/** "2026-11-23" → "2026年11月23日" (11/23/2026 in English) */
export function dateLabel(date) {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(date ?? '');
  return m ? words('pages.date', { year: Number(m[1]), month: Number(m[2]), day: Number(m[3]) }) : '';
}

/**
 * Whether the list asks the server for the ways in that are an admin's alone (plugins, fonts, the
 * site's settings, the WordPress import, backups and cron): not when ping says who is signed in and
 * that they are no admin, whose list would only gather refusals (403) in the console. Behind a front
 * ping names no one (WebGenEngine does not know who is an admin): asked as before, a refusal hiding
 * the link.
 */
export const mayBeAdmin = (account) => !Array.isArray(account?.can) || account.can.includes('admin');
