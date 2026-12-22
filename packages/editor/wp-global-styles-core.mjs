// The colours and styles a site editor changed in a block theme (WordPress's wp_global_styles,
// docs/design/theme-import.md §13): which of an export's posts is the theme's, read as untrusted input,
// and laid over the theme's theme.json as WordPress lays them; and how they are handed from
// 「WordPress からインポート」 to 「色・スタイル」, where they are converted as a chosen theme.json is
// (wp-theme-core.mjs), put into the draft and saved. DOM-free; the words are wp-theme.json's.
//
// WordPress's ways, read in its own source (7.2, the local image; not run): the theme's post is the
// newest published one whose wp_theme term is the theme's folder name (WP_Theme_JSON_Resolver::
// get_user_data_from_wp_global_styles); its content is used only with "isGlobalStylesUserThemeJSON"
// true (get_user_data); it is laid over the theme by array_replace_recursive, the user's values winning,
// and each preset (WP_Theme_JSON::PRESETS_METADATA) is a list per origin ("default", "blocks",
// "theme", "custom"): a plain list is the "custom" origin, the user's "theme" list replaces the
// theme's (WP_Theme_JSON::__construct, merge), and on one slug the later origin wins
// (get_settings_values_by_slug). A style variation chosen in the site editor becomes the user's
// (block-editor.js: setUserConfig(variation)), its presets the "theme" origin's.

import { words } from './words.mjs';
import { LIMITS, mergeStyle, readFile, shapeProblem, shortName } from './wp-theme-core.mjs';

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const plain = (v) => JSON.parse(JSON.stringify(v));
const bytes = (s) => new TextEncoder().encode(s).length;

/** One post's content at most (as a theme file: LIMITS.fileBytes), and a theme's name at most. */
export const GS_LIMITS = { bytes: LIMITS.fileBytes, name: 200 };
const ORIGINS = ['default', 'blocks', 'theme', 'custom'];
// WordPress's presets, each a list (WP_Theme_JSON::PRESETS_METADATA's paths, under settings).
const PRESETS = [
  ['dimensions', 'aspectRatios'], ['color', 'palette'], ['color', 'gradients'], ['color', 'duotone'], ['typography', 'fontSizes'], ['typography', 'fontFamilies'],
  ['typography', 'textShadowPresets'], ['spacing', 'spacingSizes'], ['shadow', 'presets'], ['border', 'radiusSizes'], ['dimensions', 'dimensionSizes'],
];
const ORIGIN_WORDS = { default: (key) => words('wp-theme.origin.default', { key }), blocks: (key) => words('wp-theme.origin.blocks', { key }) };
// The words of an origin's value ($key: where it is): the table's own only (an origin "toString" is no
// function's words; the review of #210, information 1); any other origin's, as unknown.
const originWords = (o, key) => (Object.hasOwn(ORIGIN_WORDS, o) ? ORIGIN_WORDS[o](key) : words('wp-theme.origin.unknown', { key }));

const get = (root, path) => path.reduce((v, k) => (isObject(v) ? v[k] : undefined), root);
function set(root, path, value) {
  let at = root;
  for (const k of path.slice(0, -1)) {
    if (!isObject(at[k])) at[k] = {};
    at = at[k];
  }
  at[path[path.length - 1]] = value;
}
function unset(root, path) {
  const at = get(root, path.slice(0, -1));
  if (isObject(at)) delete at[path[path.length - 1]];
}

// ------------------------------------------------------------ which post

/**
 * The site editor's colours and styles for the theme, of an export's posts (`items`: { type, slug,
 * status, theme (its wp_theme's slug), themeName (its name), date, text }): published, of the theme whose
 * folder was chosen ($folder: its wp_theme's name, as WordPress looks it up, or slug), else of the theme
 * the site editor's templates and parts are of ($siteTheme), else the only theme there is; the newest of
 * it (the later in the file on the same time), as WordPress takes it. { item, theme, how ("folder" |
 * "site" | "only" | null), themes (the slugs of all with one), tooLarge, drafts }.
 */
export function globalStylesOf(items, { folder = '', siteTheme = '' } = {}) {
  const all = (items ?? []).filter((it) => it?.type === 'wp_global_styles');
  const published = all.filter((it) => it.status === 'publish' && typeof it.text === 'string');
  const usable = published.filter((it) => bytes(it.text) <= GS_LIMITS.bytes);
  const themeOf = (it) => String(it.theme ?? '').slice(0, GS_LIMITS.name);
  const themes = [...new Set(usable.map(themeOf))];
  let theme = null;
  let how = null;
  const folderName = String(folder ?? '');
  const named = folderName === '' ? undefined : usable.find((it) => String(it.themeName ?? '') === folderName);
  if (named !== undefined) [theme, how] = [themeOf(named), 'folder'];
  else if (folderName !== '' && themes.includes(folderName)) [theme, how] = [folderName, 'folder'];
  else if (folderName !== '' && themes.some((t) => t.toLowerCase() === folderName.toLowerCase())) [theme, how] = [themes.find((t) => t.toLowerCase() === folderName.toLowerCase()), 'folder'];
  else if (siteTheme && themes.includes(String(siteTheme))) [theme, how] = [String(siteTheme), 'site'];
  else if (themes.length === 1) [theme, how] = [themes[0], 'only'];
  let item = null;
  if (theme !== null) {
    for (const it of usable) {
      if (themeOf(it) !== theme) continue;
      if (item === null || String(it.date ?? '') >= String(item.date ?? '')) item = it;
    }
  }
  return { item, theme, how, themes, tooLarge: published.length - usable.length, drafts: all.length - published.length };
}

/** What was found of the site editor's colours and styles, one line for the import screen (found: globalStylesOf's). */
export function globalStylesWords(found, hasTheme) {
  const large = found.tooLarge > 0 ? [words('wp-theme.site.large', { count: found.tooLarge })] : [];
  const line = (sentence) => [sentence, ...large].join(words('common.sentence.separator'));
  if (found.item !== null) {
    const theme = found.theme === '' ? words('wp-theme.site.theme-unnamed') : words('wp-theme.site.theme-named', { name: shortName(found.theme) });
    return line(hasTheme ? words('wp-theme.site.first', { theme }) : words('wp-theme.site.used', { theme }));
  }
  if (found.themes.length > 1) {
    const some = {
      count: found.themes.length,
      themes: found.themes.slice(0, 3).map((t) => (t === '' ? words('wp-theme.site.themes-unnamed') : words('wp-theme.site.theme-named', { name: shortName(t) }))).join(words('wp-theme.list.separator')),
    };
    return line(found.themes.length > 3 ? words('wp-theme.site.many-more', some) : words('wp-theme.site.many', some));
  }
  return line(words('wp-theme.site.none'));
}

// ------------------------------------------------------------ reading and laying

// The styles of a wrong shape (wp-theme-core's shapeProblem), in words.
const SHAPE_WORDS = {
  'too-many': words('wp-theme.site.too-many'),
  'too-deep': words('wp-theme.site.too-deep'),
  'too-long': words('wp-theme.site.too-long'),
  'forbidden-key': words('wp-theme.site.forbidden-key'),
};

/** A post's content read as the site editor's styles: { data } or { why }. Untrusted: the theme files' limits (wp-theme-core's). */
export function readUserStyles(text) {
  let data;
  try {
    data = JSON.parse(String(text ?? ''));
  } catch {
    return { why: words('wp-theme.site.not-json') };
  }
  if (!isObject(data)) return { why: words('wp-theme.site.not-theme') };
  const problem = shapeProblem(data);
  if (problem !== null) return { why: SHAPE_WORDS[problem] };
  // WordPress uses none without it ("the content was not escaped and is not safe").
  if (data.isGlobalStylesUserThemeJSON !== true) return { why: words('wp-theme.site.not-marked') };
  return { data };
}

/** A preset's list with another origin's after it: one of the same slug takes its place (the later origin wins). */
function withLater(list, later) {
  const out = [...list];
  const at = new Map();
  out.forEach((x, i) => {
    if (isObject(x) && typeof x.slug === 'string') at.set(x.slug, i);
  });
  for (const x of later) {
    const slug = isObject(x) && typeof x.slug === 'string' ? x.slug : null;
    if (slug !== null && at.has(slug)) out[at.get(slug)] = x;
    else {
      if (slug !== null) at.set(slug, out.length);
      out.push(x);
    }
  }
  return out;
}

/**
 * The site editor's styles ($user, readUserStyles's) laid over the theme's theme.json ($base, or null)
 * as WordPress lays them: { data (theme.json's shape: convertWpTheme reads it), report (what of $user is
 * not used: the report's shape) }. Objects key by key, the user's winning; other lists whole (as a
 * style is laid, mergeStyle); each preset by origin: the user's "theme" list in place of the theme's,
 * then its "custom" list (or a plain one) after it. WordPress's own and the blocks' presets are not the
 * theme's look: said, not used.
 */
export function layerUserStyles(base, user) {
  const report = [];
  const tell = (title, why, paths) => report.push({ group: 'other', title, why, next: '', paths, swatch: null });
  const baseData = isObject(base) ? base : {};
  if (!isObject(user)) return { data: mergeStyle(baseData, null), report };
  const layer = {};
  for (const [k, v] of Object.entries(user)) if (k !== 'isGlobalStylesUserThemeJSON') layer[k] = v;
  const lists = [];
  if (isObject(layer.settings)) {
    const settings = plain(layer.settings);
    for (const p of PRESETS) {
      const v = get(settings, p);
      if (v === undefined) continue;
      unset(settings, p);
      const at = ['settings', ...p];
      const theirs = Array.isArray(get(baseData, at)) ? get(baseData, at) : [];
      const name = `settings.${p.join('.')}`;
      if (Array.isArray(v)) {
        lists.push([at, withLater(theirs, v)]);
        continue;
      }
      if (!isObject(v)) {
        tell(words('wp-theme.what.unread-setting', { key: name }), words('wp-theme.why.not-list'), [at]);
        continue;
      }
      let list = Array.isArray(v.theme) ? v.theme : theirs;
      if (Array.isArray(v.custom)) list = withLater(list, v.custom);
      lists.push([at, list]);
      for (const [o, x] of Object.entries(v)) {
        if ((o === 'theme' || o === 'custom') && Array.isArray(x)) continue;
        // The theme's or the user's own list, but no list; else one of another origin.
        if (o === 'theme' || o === 'custom') tell(words('wp-theme.what.unread-setting', { key: `${name}.${o}` }), words('wp-theme.why.not-list'), [[...at, o]]);
        else tell(originWords(o, `${name}.${shortName(o)}`), words('wp-theme.why.not-look'), [[...at, o]]);
      }
    }
    // The spacing scale, kept by origin too: the theme's, then the user's "theme", then "custom" (or one not by origin).
    const scale = get(settings, ['spacing', 'spacingScale']);
    if (isObject(scale) && Object.keys(scale).some((k) => ORIGINS.includes(k))) {
      const flat = {};
      for (const o of ['theme', 'custom']) if (isObject(scale[o])) Object.assign(flat, scale[o]);
      for (const o of Object.keys(scale)) {
        if (o === 'theme' || o === 'custom') continue;
        tell(originWords(o, `settings.spacing.spacingScale.${shortName(o)}`), words('wp-theme.why.not-look'), [['settings', 'spacing', 'spacingScale', o]]);
      }
      set(settings, ['spacing', 'spacingScale'], flat);
    }
    layer.settings = settings;
  }
  const data = mergeStyle(baseData, layer);
  for (const [at, list] of lists) {
    if (list.length > LIMITS.array) tell(words('wp-theme.what.long-list', { key: at.slice(1).join('.') }), words('wp-theme.why.long-list', { max: LIMITS.array }), [at]);
    set(data, at, list.slice(0, LIMITS.array));
  }
  return { data, report };
}

// ------------------------------------------------------------ handed to 「色・スタイル」

export const BLOCK_HAND_KEY = 'wge-block-theme';
export const BLOCK_HAND_MINUTES = 60;

/** What is put in sessionStorage: the theme's theme.json ({ name, text }) and the site editor's styles ({ theme, text }), either may be null, with the time ($now, ms). */
export function handOverBlock({ theme = null, user = null }, now) {
  return JSON.stringify({
    at: now,
    theme: theme === null ? null : { name: String(theme.name), text: String(theme.text) },
    user: user === null ? null : { theme: String(user.theme), text: String(user.text) },
  });
}

/**
 * What was handed, if it is one and fresh enough at $now (ms): { at, theme, user }; else null. Only its
 * shape is checked here: what is in sessionStorage can be written by any page of this origin, so its
 * texts are read again as files are (readHandedBlock).
 */
export function handedBlock(raw, now) {
  let v;
  try {
    v = JSON.parse(raw ?? '');
  } catch {
    return null;
  }
  if (!isObject(v) || typeof v.at !== 'number') return null;
  const age = now - v.at;
  if (!(age >= -60_000 && age <= BLOCK_HAND_MINUTES * 60_000)) return null;
  const text = (t) => typeof t === 'string' && t.length <= GS_LIMITS.bytes;
  const name = (t) => typeof t === 'string' && t.length <= GS_LIMITS.name;
  const theme = v.theme === null ? null : isObject(v.theme) && name(v.theme.name) && text(v.theme.text) ? { name: v.theme.name, text: v.theme.text } : undefined;
  const user = v.user === null ? null : isObject(v.user) && name(v.user.theme) && text(v.user.text) ? { theme: v.user.theme, text: v.user.text } : undefined;
  if (theme === undefined || user === undefined || (theme === null && user === null)) return null;
  return { at: v.at, theme, user };
}

/**
 * The handed texts read as the theme screen reads chosen files (wp-theme-core's readFile; readUserStyles)
 * and laid: { data (convertWpTheme's input) or null when none could be read, report (layerUserStyles's),
 * refused (why each was not read), base, user (whether each is in), theme (the site editor's theme name) }.
 */
export function readHandedBlock(handed) {
  const refused = [];
  let base = null;
  if (handed?.theme) {
    const one = readFile(handed.theme.name, handed.theme.text);
    if (one.why) refused.push(one.why);
    else if (one.kind === 'block-style') refused.push(words('wp-theme.file.block-style', { name: one.name }));
    else base = one.data;
  }
  let user = null;
  if (handed?.user) {
    const read = readUserStyles(handed.user.text);
    if (read.why) refused.push(read.why);
    else user = read.data;
  }
  if (base === null && user === null) return { data: null, report: [], refused, base: false, user: false, theme: '' };
  const { data, report } = layerUserStyles(base, user);
  return { data, report, refused, base: base !== null, user: user !== null, theme: user !== null ? shortName(handed.user.theme) : '' };
}
