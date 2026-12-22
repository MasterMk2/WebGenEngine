// What the screen 「WordPress からインポート」 says of a block theme's header and footer (docs/design/
// theme-import.md §11), without the DOM: whether the files chosen may be sent, what each site's part
// is now and what the import would do to it, whether 「下書きとしてインポート」 may be pressed and why
// not, what is sent to write, and what was done. The server converts and decides; these only put its
// report in words (words/ja|en/theme-parts.json; the notes' sentences are the server's own).

import { words } from './words.mjs';

/** Sentences one after another, as the screen's language puts them (nothing between, or a space); the empty ones left out. */
export const sentences = (list) => list.filter(Boolean).join(words('common.sentence.separator'));

/** The server's limits as the screen knows them before asking (GET says them too; theme-import.md §12.2). */
export const THEME_LIMITS = { files: 300, bytes: 1_000_000, total: 4_000_000 };

/** Each area in the screen's words (the layouts as wording.md §3.8 names them). */
export const AREA_WORDS = {
  header: words('theme-parts.area.header'), footer: words('theme-parts.area.footer'),
  post: words('theme-parts.area.post'), posts: words('theme-parts.area.posts'), page: words('theme-parts.area.page'), front: words('theme-parts.area.front'),
};

/** The layouts, in the order the check lists them. */
export const LAYOUT_AREAS = ['post', 'posts', 'page', 'front'];

/** A part of the check in the screen's words: an area, or a part people make (a sidebar) with its name. */
export const partWords = (part) => (part.area === 'part' ? words('theme-parts.area.shared', { label: part.label ?? '' }) : AREA_WORDS[part.area] ?? '');

/** Whether the check speaks of layouts (a theme's templates were chosen). */
export const hasLayouts = (report) => (report?.parts ?? []).some((p) => LAYOUT_AREAS.includes(p.area));

/** A theme's folders the screen sends, and the files kept of each (theme-import.md §12.2). */
const THEME_FOLDERS = { parts: '.html', 'block-template-parts': '.html', templates: '.html', 'block-templates': '.html', patterns: '.php' };

/**
 * The files of a theme's folder chosen whole that are sent (its parts, templates and patterns), each
 * named with its folder as the server sorts them ("templates/single.html"), and how many are not.
 * `list` are { name, path, size } (path: the File's webkitRelativePath). Also the theme's own theme.json
 * (the one right in the folder: `theme`, the list's entry, or null) and the folder's name (`folder`):
 * read here for its colours and styles (theme-import.md §13), never sent.
 */
export function folderFiles(list) {
  const picked = [];
  let skipped = 0;
  let theme = null;
  let folderName = '';
  for (const f of list ?? []) {
    const segments = String(f.path || f.name || '').split('/');
    const base = segments[segments.length - 1];
    const folder = segments.length >= 2 ? segments[segments.length - 2].toLowerCase() : '';
    if (segments.length >= 2 && folderName === '') folderName = segments[0];
    const ext = Object.hasOwn(THEME_FOLDERS, folder) ? THEME_FOLDERS[folder] : null;
    if (ext !== null && base.toLowerCase().endsWith(ext)) picked.push({ file: f, name: `${folder}/${base}` });
    else {
      if (segments.length === 2 && base.toLowerCase() === 'theme.json') theme = f;
      skipped++;
    }
  }
  return { picked, skipped, theme, folder: folderName };
}

/** The site editor's templates and parts taken at most (theme-import.md §12.6). */
export const SITE_EDITOR_MAX = 100;

/**
 * The site editor's templates and parts read from an export (`items`: { type, slug, status, theme, text }
 * of its posts), as files sent with the theme's: published ones of the theme most of them are of, each
 * slug once, SITE_EDITOR_MAX at most, each of a file's size at most. { files, theme, otherThemes }.
 */
export function siteEditorFiles(items, limits = THEME_LIMITS) {
  const bytes = { ...THEME_LIMITS, ...(limits ?? {}) }.bytes;
  const usable = (items ?? []).filter((it) => ['wp_template', 'wp_template_part'].includes(it?.type) && it.status === 'publish'
    && /^[a-z0-9][a-z0-9_-]{0,99}$/.test(String(it.slug ?? '')) && typeof it.text === 'string' && new TextEncoder().encode(it.text).length <= bytes);
  const counts = new Map();
  for (const it of usable) counts.set(String(it.theme ?? ''), (counts.get(String(it.theme ?? '')) ?? 0) + 1);
  const theme = [...counts].sort((a, b) => b[1] - a[1] || (a[0] < b[0] ? -1 : a[0] > b[0] ? 1 : 0))[0]?.[0] ?? null;
  const files = [];
  const seen = new Set();
  for (const it of usable) {
    if (String(it.theme ?? '') !== theme) continue;
    const name = `${it.type === 'wp_template' ? 'templates' : 'parts'}/${it.slug}.html`;
    if (seen.has(name) || files.length >= SITE_EDITOR_MAX) continue;
    seen.add(name);
    files.push({ name, text: it.text, edited: true });
  }
  return { files, theme, otherThemes: usable.filter((it) => String(it.theme ?? '') !== theme).length };
}

/** What was taken of an export, one line. */
export function siteEditorWords(taken) {
  if (taken.files.length === 0) return words('theme-parts.edited.none');
  const count = taken.files.length;
  return sentences([
    taken.theme ? words('theme-parts.edited.used-theme', { count, theme: taken.theme }) : words('theme-parts.edited.used', { count }),
    taken.otherThemes > 0 && words('theme-parts.edited.others', { count: taken.otherThemes }),
  ]);
}

/** The navigations sent at most (WpThemeParts::MAX_NAVIGATIONS; theme-import.md §14.3). */
export const NAVIGATIONS_MAX = 100;

/**
 * The menus of an export (wp_navigation, theme-import.md §14.3): `items` as siteEditorItems reads them
 * (type, status, id, title, date, text). The published ones whose number is a whole number of 1 and up,
 * each number once, each text of a file's size at most, newest first (by date, then number, as WordPress
 * orders them), and how many were not taken. `site`: the export's addresses ({ blog, link, site }).
 */
export function navigationPosts(items, site, limits = THEME_LIMITS) {
  const bytes = { ...THEME_LIMITS, ...(limits ?? {}) }.bytes;
  const seen = new Set();
  const posts = [];
  let skipped = 0;
  for (const it of items ?? []) {
    if (it?.type !== 'wp_navigation' || it.status !== 'publish') continue;
    const id = /^[1-9][0-9]{0,14}$/.test(String(it.id ?? '')) ? Number(it.id) : null;
    const text = typeof it.text === 'string' ? it.text : null;
    const date = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(String(it.date ?? '')) ? String(it.date) : '';
    if (id === null || seen.has(id) || text === null || new TextEncoder().encode(text).length > bytes) {
      skipped++;
      continue;
    }
    seen.add(id);
    // (A title of 200 characters at most, by characters: the server takes 1,000 bytes.)
    posts.push({ id, title: Array.from(String(it.title ?? '')).slice(0, 200).join(''), date, text });
  }
  posts.sort((a, b) => (a.date === b.date ? b.id - a.id : a.date < b.date ? 1 : -1));
  const address = (v) => (typeof v === 'string' && /^https?:\/\/[^\s"<>\\]+$/i.test(v) && v.length <= 2000 ? v : '');
  return { posts, skipped, site: { blog: address(site?.blog), link: address(site?.link), site: address(site?.site) } };
}

/**
 * The navigations sent with the files (`files`: { name, text }): those a file names by number ("ref", or
 * the old "navigationMenuId"), and the newest (used where a menu names none and has no links of its
 * own), NAVIGATIONS_MAX at most. Undefined where the export has none.
 */
export function navigationsSent(nav, files) {
  if (!nav || nav.posts.length === 0) return undefined;
  const named = new Set();
  for (const f of files ?? []) {
    for (const m of String(f?.text ?? '').matchAll(/"(?:ref|navigationMenuId)"\s*:\s*"?([1-9][0-9]{0,14})"?/g)) named.add(Number(m[1]));
  }
  const posts = nav.posts.filter((p, i) => i === 0 || named.has(p.id)).slice(0, NAVIGATIONS_MAX);
  return { site: nav.site, posts };
}

/** The bytes of the navigations sent (weighed with the files: themeFilesProblem's extra). */
export const navigationBytes = (sent) => (sent?.posts ?? []).reduce((sum, p) => sum + new TextEncoder().encode(p.text).length, 0);

/** What was taken of an export's menus, one line (empty where it has none). */
export function navigationWords(nav) {
  const n = nav?.posts.length ?? 0;
  if (n === 0) return '';
  return words('theme-parts.navigation.used', { count: n });
}

/** The site's other languages, in the screen's words. */
const LANG_WORDS = { en: words('theme-parts.lang.en') };

/** A limit in bytes as the server says it (「1 MB」「4 MB」: a million bytes each, as WpThemeParts counts). */
const sizeLabel = (bytes) => `${Math.round(bytes / 100_000) / 10} MB`;

/**
 * Why the files chosen are not sent (too many, too large, none of them a part), or null. `files` are
 * { name, size } (File objects will do); `limits` the server's (GET's limits), else THEME_LIMITS.
 */
export function themeFilesProblem(files, limits = THEME_LIMITS, extra = 0) {
  const list = [...(files ?? [])];
  const max = { ...THEME_LIMITS, ...(limits ?? {}) };
  if (list.length === 0) return words('import.file.none');
  if (list.length > max.files) return words('theme-parts.problem.too-many', { max: max.files });
  const big = list.find((f) => !(f.size <= max.bytes));
  if (big) return words('theme-parts.problem.too-large', { file: big.name, limit: sizeLabel(max.bytes) });
  // (`extra`: the bytes of what is sent with them, the export's navigations.)
  const total = list.reduce((sum, f) => sum + f.size, extra);
  if (total > max.total) return words('theme-parts.problem.total', { limit: sizeLabel(max.total) });
  // (A theme's folder: its parts and templates, named with their folders.)
  if (list.some((f) => /^(parts|templates|block-template-parts|block-templates)\/[^/]+\.html$/i.test(f.name))) return null;
  if (!list.some((f) => /\.html$/i.test(f.name))) return words('theme-parts.problem.no-part');
  return null;
}

/** What a site's part is now (GET's and the check's "now"), as one line (`name`: a part's own words, partWords). */
export function nowWords(area, now, name = AREA_WORDS[area]) {
  switch (now?.state) {
    case 'none': return words('theme-parts.now.none', { part: name });
    case 'untouched': return words('theme-parts.now.untouched', { part: name });
    case 'draft': return words('theme-parts.now.draft', { part: name });
    case 'published': return words('theme-parts.now.published', { part: name });
    case 'changed': return words('theme-parts.now.changed', { part: name });
    default: return '';
  }
}

/** What the import does to a part, as the check says it (one line). */
export function actionWords(part) {
  const name = partWords(part);
  switch (part.action) {
    case 'none': return words(LAYOUT_AREAS.includes(part.area) ? 'theme-parts.action.none-template' : 'theme-parts.action.none-file', { part: name });
    case 'create': return words('theme-parts.action.create', { part: name });
    case 'same': return words('theme-parts.action.same', { part: name });
    case 'replace':
      if (!part.confirm) return words('theme-parts.action.replace-untouched', { part: name });
      return words(part.now?.state === 'published' || part.now?.state === 'changed' ? 'theme-parts.action.replace-live' : 'theme-parts.action.replace', { part: name });
    case 'refused': return part.message || words('theme-parts.action.refused', { part: name });
    default: return '';
  }
}

/** The parts whose draft is replaced only when the admin says so. */
export const confirmNeeded = (report) => (report?.parts ?? []).filter((p) => p.action === 'replace' && p.confirm === true);

/**
 * Whether 「下書きとしてインポート」 may be pressed, and why not: something to write, and each draft
 * someone wrote in confirmed (`confirmed`: a Set of part ids).
 */
export function canImport(report, confirmed = new Set()) {
  if (!report || !(report.counts?.write > 0)) return { ok: false, reason: words(hasLayouts(report) ? 'theme-parts.nothing.to-write-layouts' : 'theme-parts.nothing.to-write') };
  const waiting = confirmNeeded(report).filter((p) => !confirmed.has(p.id));
  if (waiting.length > 0) return { ok: false, reason: words('theme-parts.confirm', { parts: joined(waiting.map(partWords)) }) };
  return { ok: true, reason: '' };
}

// Names joined as the screen says them: two with 「と」, more with 「・」.
const joined = (names) => names.join(words(names.length > 2 ? 'theme-parts.names.separator' : 'theme-parts.names.pair-separator'));

/**
 * What is sent to write: the same files and choice of files as the check, each part to write with the
 * state the check saw (its revision, or null when it was not there), and the parts confirmed.
 */
export function importBody(files, report, confirmed = new Set(), navigations = undefined) {
  const expected = {};
  for (const p of report.parts ?? []) {
    if (p.action === 'create' || p.action === 'replace') expected[p.id] = p.now?.revision ?? null;
  }
  // (The navigations the check was sent with, sent again: the menus written are the ones it showed.)
  return { files, assign: report.assign, dryRun: false, expected, confirm: confirmNeeded(report).map((p) => p.id).filter((id) => confirmed.has(id)), ...(navigations === undefined ? {} : { navigations }) };
}

/** The check's summary: what was read, and what is not converted (other languages, files not read). */
export function themeSummary(report) {
  const files = report.files ?? [];
  const partsRead = files.filter((f) => f.kind === 'part').length;
  const templates = files.filter((f) => f.kind === 'template').length;
  const patterns = files.filter((f) => f.kind === 'pattern').length;
  const ignored = files.filter((f) => f.kind === 'ignored').length;
  const edited = files.filter((f) => f.edited === true).length;
  const what = [
    words('theme-parts.read.parts', { count: partsRead }),
    templates > 0 && words('theme-parts.read.templates', { count: templates }),
    patterns > 0 && words('theme-parts.read.patterns', { count: patterns }),
  ].filter(Boolean).join(words('theme-parts.read.separator'));
  const lines = [sentences([
    words('theme-parts.read.done', { what }),
    edited > 0 && words('theme-parts.read.edited', { count: edited }),
    ignored > 0 && words('theme-parts.read.ignored', { count: ignored }),
  ])];
  const parts = report.parts ?? [];
  const named = (action) => joined(parts.filter((p) => p.action === action).map(partWords));
  const made = [];
  if (named('create') !== '') made.push(words('theme-parts.summary.create', { parts: named('create') }));
  if (named('replace') !== '') made.push(words('theme-parts.summary.replace', { parts: named('replace') }));
  lines.push(made.length > 0 ? sentences([...made, words('theme-parts.summary.not-published')]) : words(hasLayouts(report) ? 'theme-parts.summary.nothing-layouts' : 'theme-parts.summary.nothing'));
  // The pictures of what is written (a part the same as its draft has had its pictures already).
  const images = parts.filter((p) => p.action === 'create' || p.action === 'replace').reduce((n, p) => n + (p.imageCount ?? 0), 0);
  if (images > 0) lines.push(words('theme-parts.summary.images', { count: images }));
  if ((report.langs ?? []).length > 0) lines.push(words('theme-parts.summary.langs', { langs: report.langs.map((l) => LANG_WORDS[l] ?? l).join(words('theme-parts.names.separator')) }));
  return lines;
}

/** The files not read, each with why (one line each). */
export const ignoredLines = (report) => (report.files ?? []).filter((f) => f.kind === 'ignored').map((f) => words('theme-parts.ignored.line', { file: f.name, reason: f.reason }));

/** The parts' files the admin may choose as the header or the footer. */
export const partFiles = (report) => (report.files ?? []).filter((f) => f.kind === 'part').map((f) => f.name);

/** The templates' files the admin may choose for a layout. */
export const templateFiles = (report) => (report.files ?? []).filter((f) => f.kind === 'template').map((f) => f.name);

/** The sources the preview shows (the converted header and footer; null where none is made). */
export function previewSources(report) {
  const out = { header: null, footer: null };
  for (const p of report.parts ?? []) {
    if (Object.hasOwn(out, p.area) && typeof p.source === 'string' && ['create', 'replace', 'same'].includes(p.action)) out[p.area] = p.source;
  }
  return out;
}

/**
 * The check as the classic theme's preview takes a plan (classic-import-core.mjs previewParts): the
 * drafts made (header, footer, each layout, the sidebars) and why a layout was not made.
 */
export function previewPlan(report) {
  const drafts = { ...previewSources(report), post: null, posts: null, page: null, front: null, sidebars: [] };
  const notMade = {};
  for (const p of report.parts ?? []) {
    const made = typeof p.source === 'string' && ['create', 'replace', 'same'].includes(p.action);
    if (LAYOUT_AREAS.includes(p.area)) {
      if (made) drafts[p.area] = p.source;
      else notMade[p.area] = p.action === 'none' ? words('theme-parts.not-made.no-template') : p.message ?? words('theme-parts.not-made.other');
    } else if (p.area === 'part' && made) drafts.sidebars.push({ name: p.name, source: p.source });
  }
  return { drafts, notMade };
}

/** What the import did, one line for each part, and where to go next. */
export function resultLines(answer) {
  const written = answer?.written ?? [];
  if (written.length === 0) return [words(hasLayouts(answer) ? 'theme-parts.done.nothing-layouts' : 'theme-parts.done.nothing')];
  const byId = new Map((answer.parts ?? []).map((p) => [p.id, p]));
  return written.map((w) => words(w.replaced ? 'theme-parts.done.replaced' : 'theme-parts.done.created', { part: partWords(byId.get(w.id) ?? w) }));
}

/** A part's link in the editor. */
export const partHref = (id) => `index.html#p=${encodeURIComponent(id)}`;
