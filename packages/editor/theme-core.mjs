// An edition's theme as a form (docs/design/editions.md §8.5; rendering.md §4): its colours, sizes,
// spaces, widths, the looks chosen by name and the sizes of square logos. Apart from the page, so the
// tests run it without a browser.
//
// No rule of the theme is written here. Which names there are comes from schema.json (as the renderer
// reads them), and whether a value is one the theme takes is asked of the renderer's own validateTheme
// (packages/source/js/render.mjs, the same as php/Renderer.php's by the shared fixtures): a field's
// value alone, put into the default theme, is one it refuses or not. This file holds only the words.
// The fonts (font.body, font.heading, font.stylesheet) are the design screen's and are never shown:
// everything the form does not show is kept as it was read.

import { validateTheme } from '../source/js/render.mjs';
import { words } from './words.mjs';

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const plain = (v) => JSON.parse(JSON.stringify(v));

// The words of the names schema.json gives (rendering.md §4, §4.1). A name it gives that is not here
// is shown as it is (a schema newer than these words).
const COLOR_WORDS = {
  text: words('theme-ui.color.text'),
  background: words('theme-ui.color.background'),
  subtle: words('theme-ui.color.subtle'),
  primary: words('theme-ui.color.primary'),
  'on-primary': words('theme-ui.color.on-primary'),
  inverse: words('theme-ui.color.inverse'),
  'on-inverse': words('theme-ui.color.on-inverse'),
  border: words('theme-ui.color.border'),
  muted: words('theme-ui.color.muted'),
  notice: words('theme-ui.color.notice'),
  'notice-border': words('theme-ui.color.notice-border'),
  alert: words('theme-ui.color.alert'),
  marker: words('theme-ui.color.marker'),
};
const SIZE_WORDS = { sm: words('theme-ui.size.sm'), md: words('theme-ui.size.medium'), lg: words('theme-ui.size.lg') };
const SPACE_WORDS = {
  none: words('theme-ui.space.none'), xs: words('theme-ui.space.xs'), sm: words('theme-ui.space.sm'), md: words('theme-ui.space.medium'),
  lg: words('theme-ui.space.lg'), xl: words('theme-ui.space.xl'), '2xl': words('theme-ui.space.2xl'),
};
const WIDTH_WORDS = { narrow: words('theme-ui.width.narrow'), normal: words('theme-ui.width.normal'), wide: words('theme-ui.width.wide') };
const LOGO_WORDS = { lg: words('theme-ui.logo.lg'), md: words('theme-ui.logo.medium'), sm: words('theme-ui.logo.sm') };
const DECOR_WORDS = {
  heading2: [words('theme-ui.decor.heading2.label'), {
    plain: words('theme-ui.decor.heading2.plain'), rule: words('theme-ui.decor.heading2.rule'),
    band: words('theme-ui.decor.heading2.band'), bar: words('theme-ui.decor.heading2.bar'),
  }],
  heading3: [words('theme-ui.decor.heading3.label'), {
    plain: words('theme-ui.decor.heading3.plain'), rule: words('theme-ui.decor.heading3.rule'), bar: words('theme-ui.decor.heading3.bar'),
  }],
  shadow: [words('theme-ui.decor.shadow.label'), { soft: words('theme-ui.decor.shadow.soft'), none: words('theme-ui.decor.shadow.none') }],
  header: [words('theme-ui.decor.header.label'), { static: words('theme-ui.decor.header.static'), sticky: words('theme-ui.decor.header.sticky') }],
};
/** The button's weights offered: what the renderer takes (100 to 900 by 100), named where it helps. */
export const WEIGHTS = [['100', '100'], ['200', '200'], ['300', '300'], ['400', words('theme-ui.weight.400')], ['500', '500'], ['600', '600'], ['700', words('theme-ui.weight.700')], ['800', '800'], ['900', '900']];

// What to write in a field of each kind, said when the renderer refuses its value.
const KIND_WORDS = {
  color: words('theme-ui.kind.color'),
  length: words('theme-ui.kind.length'),
  breakpoint: words('theme-ui.kind.breakpoint'),
  size: words('theme-ui.kind.size'),
  lineHeight: words('theme-ui.kind.line-height'),
  weight: words('theme-ui.kind.weight'),
  choice: words('theme-ui.kind.choice'),
};
/**
 * The form's groups of fields, from schema.json: each field's place in the theme (path: [group, name]
 * or [name]), its words, its kind, whether it may be left out (then "" takes it out of the theme), a
 * hint of its own where the group's does not say it, and for a look chosen by name, its values with
 * their words. What to write is said once for a group.
 */
export function themeGroups(schema) {
  const t = schema?.theme ?? {};
  const list = (v) => (Array.isArray(v) ? v.filter((x) => typeof x === 'string') : []);
  const f = (path, label, kind, { optional = false, choices, hint = '' } = {}) => ({ path, key: path.join('.'), label, kind, optional, hint, ...(choices ? { choices } : {}) });
  return [
    {
      title: words('theme-ui.group.color.title'),
      hint: words('theme-ui.group.color.hint'),
      fields: [
        ...list(t.color).map((k) => f(['color', k], COLOR_WORDS[k] ?? k, 'color')),
        ...list(t.colorOptional).map((k) => f(['color', k], COLOR_WORDS[k] ?? k, 'color', { optional: true })),
      ],
    },
    {
      title: words('theme-ui.group.font.title'),
      hint: words('theme-ui.group.font.hint'),
      fields: [
        ...list(t.fontSize).map((k) => f(['fontSize', k], SIZE_WORDS[k] ?? k, 'length')),
        f(['font', 'lineHeight'], words('theme-ui.field.line-height.label'), 'lineHeight', { optional: true, hint: words('theme-ui.field.line-height.hint') }),
        f(['font', 'buttonWeight'], words('theme-ui.field.button-weight.label'), 'weight', { optional: true, choices: WEIGHTS }),
      ],
    },
    { title: words('theme-ui.group.space.title'), hint: words('theme-ui.group.space.hint'), fields: list(schema?.tokens?.space).map((k) => f(['space', k], SPACE_WORDS[k] ?? k, 'length')) },
    {
      title: words('theme-ui.group.width.title'),
      hint: words('theme-ui.group.width.hint'),
      fields: [
        ...list(t.width).map((k) => f(['width', k], WIDTH_WORDS[k] ?? k, 'length')),
        f(['breakpoint'], words('theme-ui.field.breakpoint.label'), 'breakpoint', { hint: words('theme-ui.field.breakpoint.hint') }),
        f(['radius'], words('theme-ui.field.radius.label'), 'length'),
      ],
    },
    {
      title: words('theme-ui.group.decor.title'),
      hint: words('theme-ui.group.decor.hint'),
      fields: Object.entries(isObject(t.decor) ? t.decor : {}).map(([k, values]) => {
        const [label, valueLabels] = DECOR_WORDS[k] ?? [k, {}];
        return f(['decor', k], label, 'choice', { optional: true, choices: list(values).map((v) => [v, valueLabels[v] ?? v]) });
      }),
    },
    {
      title: words('theme-ui.group.logo.title'),
      hint: words('theme-ui.group.logo.hint'),
      fields: list(t.logo).map((k) => f(['logo', k], LOGO_WORDS[k] ?? k, 'size', { optional: true })),
    },
  ].filter((g) => g.fields.length > 0);
}

/** Every field of the groups, in their order. */
export const themeFields = (groups) => groups.flatMap((g) => g.fields);

// Values of the theme no field shows, kept as read, that an import may set (rendering.md §8): their words.
const UNSHOWN_WORDS = {
  'fontSize.h1': words('theme-ui.unshown.h1'),
  'fontSize.h2': words('theme-ui.unshown.h2'),
  'fontSize.h3': words('theme-ui.unshown.h3'),
};

/** A theme's key in words: its field's name, else the words of one no field shows, else the key itself. */
export const keyWords = (fields, key) => fields.find((f) => f.key === key)?.label ?? UNSHOWN_WORDS[key] ?? key;

/** Whether the field is marked "任意" by its name: one that may be left out in a group whose others may not. */
export const markedOptional = (group, field) => field.optional && !group.fields.every((f) => f.optional);

/** The field's value in a theme ("" when it has none, or one that is not a string). */
export function themeValue(theme, path) {
  const v = path.length === 1 ? theme?.[path[0]] : isObject(theme?.[path[0]]) ? theme[path[0]][path[1]] : undefined;
  return typeof v === 'string' ? v : '';
}

/**
 * The theme with one field set, everything else as it was (the fonts, a key this form does not know:
 * the server replaces the whole file). A field that may be left out, set to "", is taken out, and a
 * group of such fields left empty with it (decor, logo; a group the theme needs stays, even empty).
 */
export function withThemeValue(theme, field, value) {
  const next = plain(theme ?? {});
  if (field.path.length === 1) {
    next[field.path[0]] = value;
    return next;
  }
  const [group, key] = field.path;
  const values = isObject(next[group]) ? next[group] : {};
  if (value === '' && field.optional) delete values[key];
  else values[key] = value;
  if (Object.keys(values).length === 0 && (group === 'decor' || group === 'logo')) delete next[group];
  else next[group] = values;
  return next;
}

/** The theme with every field of the form as the default theme has it (nothing else changed). */
export function withDefaults(theme, defaults, fields) {
  return fields.reduce((t, f) => withThemeValue(t, f, themeValue(defaults, f.path)), theme);
}

/** Why the renderer refuses a theme: { key, message } of its first problem, or null when it takes it. */
export function refusalOf(schema, theme) {
  try {
    validateTheme(schema, theme);
    return null;
  } catch (e) {
    if (typeof e?.key !== 'string') throw e;
    return { key: e.key, message: e.message };
  }
}

/**
 * The fields whose value the renderer would refuse, by key ("color.primary"), in the screen's words.
 * Each value is put alone into the default theme (which the renderer takes) and asked of the renderer.
 */
export function themeProblems(schema, theme, defaults, fields) {
  const out = {};
  for (const f of fields) {
    const value = themeValue(theme, f.path);
    if (value === '' && f.optional) continue;
    const refused = refusalOf(schema, withThemeValue(defaults, f, value));
    if (refused !== null && refused.key === f.key) out[f.key] = value === '' ? words('theme-ui.problem.required') : KIND_WORDS[f.kind];
  }
  return out;
}

/**
 * What the renderer refuses in the theme besides the fields' values (a key the form does not show, a
 * font written by hand), in words; null when nothing. Fields with their own problem are not said again.
 */
export function otherProblem(schema, theme, fields) {
  const refused = refusalOf(schema, theme);
  if (refused === null || fields.some((f) => f.key === refused.key)) return null;
  const where = refused.key === '' ? '' : words('theme-ui.other.where', { key: refused.key });
  if (refused.key === 'font' || refused.key.startsWith('font.')) return words('theme-ui.other.font', { where });
  return words('theme-ui.other.field', { where });
}

/** A colour the colour chooser can show (#rrggbb), or null; a #rrggbbaa shows its colour, its alpha kept in the text. */
export function colorForPicker(value) {
  const m = /^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/.exec(value);
  if (m === null) return null;
  const hex = m[1].length === 3 ? [...m[1]].map((c) => c + c).join('') : m[1].slice(0, 6);
  return `#${hex.toLowerCase()}`;
}

/** A colour chosen in the chooser, written over $previous: the alpha of a #rrggbbaa stays. */
export function colorFromPicker(picked, previous) {
  const alpha = /^#[0-9a-fA-F]{8}$/.test(previous) ? previous.slice(7) : '';
  return `${picked.toLowerCase()}${alpha}`;
}

/** GET …/theme read: the theme (null: none, the default is used), its hash, the default theme, and why the file could not be read. */
export function readTheme(data) {
  if (data?.ok !== true || !isObject(data.default)) return null;
  return {
    theme: isObject(data.theme) ? data.theme : null,
    hash: typeof data.hash === 'string' && /^[0-9a-f]{64}$/.test(data.hash) ? data.hash : null,
    defaults: data.default,
    problem: typeof data.problem === 'string' && data.problem !== '' ? data.problem : null,
  };
}

/** Whether two values say the same in JSON (the keys of objects in any order). */
export function sameJson(a, b) {
  const norm = (v) => (Array.isArray(v) ? v.map(norm) : isObject(v) ? Object.fromEntries(Object.keys(v).sort().map((k) => [k, norm(v[k])])) : v);
  return JSON.stringify(norm(a)) === JSON.stringify(norm(b));
}

/** The body of POST …/theme: the whole theme, and the hash read (null: there was no file). */
export function themeBody(theme, hash) {
  return { theme: plain(theme), expectedHash: hash };
}

const REFUSED = {
  'theme-stylesheet': words('theme-ui.refused.stylesheet'),
  'theme-changed': words('theme-ui.refused.changed'),
};

/**
 * The server's refusal of the theme, on the field it names (422 theme-invalid with the key; editions.md
 * §4) in the screen's words, or for the whole form. $manageRefusal says the refusals every managing
 * way shares (editions-core.mjs).
 */
export function themeRefusal(res, fields, manageRefusal) {
  if (res?.reason === 'theme-invalid') {
    const field = fields.find((f) => f.key === res.key) ?? null;
    if (field !== null) return { field: field.key, text: KIND_WORDS[field.kind] };
    return {
      field: null,
      text: typeof res.key === 'string' && res.key !== ''
        ? words('theme-ui.refused.invalid-key', { key: res.key })
        : words('theme-ui.refused.invalid'),
    };
  }
  if (Object.hasOwn(REFUSED, res?.reason)) return { field: null, text: REFUSED[res.reason] };
  return { field: null, text: manageRefusal(res, words('theme-ui.refused.save-failed')) };
}

// ------------------------------------------------------------ the versions before (site-settings.md §6)

/** A version's name as the server makes it (SiteFiles::THEME_VERSION). */
const VERSION_NAME = /^theme-\d{8}-\d{6}(?:-\d{1,4})?\.json$/;

/**
 * GET …/theme/history read: the versions kept before, the newest first ({ name, at, hash, theme (null
 * when unreadable), current, problem }), the hash now and how many are kept; null when not answered as
 * such (a front without the way). A version not named as the server names them is left out.
 */
export function readHistory(data) {
  if (data?.ok !== true || !Array.isArray(data.versions)) return null;
  const versions = data.versions.filter((v) => isObject(v) && typeof v.name === 'string' && VERSION_NAME.test(v.name) && Number.isFinite(v.at)).map((v) => ({
    name: v.name,
    at: v.at,
    hash: typeof v.hash === 'string' && /^[0-9a-f]{64}$/.test(v.hash) ? v.hash : null,
    theme: isObject(v.theme) ? v.theme : null,
    current: v.current === true,
    problem: typeof v.problem === 'string' && v.problem !== '' ? v.problem : null,
  }));
  return { versions, hash: typeof data.hash === 'string' ? data.hash : null, kept: Number.isInteger(data.kept) ? data.kept : null };
}

/**
 * When a version was replaced, as the screen shows it ("2026/12/12 10:15:05": with the seconds, as
 * saves a moment apart are kept apart), in $timeZone (the browser's when undefined).
 */
export function historyLabel(at, timeZone = undefined) {
  const parts = Object.fromEntries(new Intl.DateTimeFormat('en', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' }).formatToParts(new Date(at)).map((p) => [p.type, p.value]));
  return `${parts.year}/${parts.month}/${parts.day} ${parts.hour}:${parts.minute}:${parts.second}`;
}

/** A version's background, text and main colours, to tell them apart (the default's where it has none, or not a colour); only colours. */
export function historySwatches(theme, defaults) {
  if (!isObject(theme)) return [];
  const own = (k) => (isObject(theme.color) && typeof theme.color[k] === 'string' ? colorForPicker(theme.color[k]) : null);
  return ['background', 'text', 'primary'].map((k) => own(k) ?? colorForPicker(typeof defaults?.color?.[k] === 'string' ? defaults.color[k] : '')).filter((c) => c !== null);
}

/** Asked before a version is put back; $unsaved: the form holds changes not saved. */
export function restoreQuestion(label, unsaved) {
  return words(unsaved ? 'theme-ui.restore.ask-unsaved' : 'theme-ui.restore.ask', { label });
}

/**
 * Saved or put back ($done, "…しました"), but files of the site not written (the server's folder full;
 * the answer's "unsaved", the review of #196): the site looks as before. $later: the server left the
 * pages to write again by itself (Rewrites) once it can. '' when none was left unwritten.
 */
export function themeUnsavedWords(done, paths, later) {
  if (!Array.isArray(paths) || paths.length === 0) return '';
  const files = paths.length > 1 ? paths[0] + words('theme-ui.unsaved.more', { count: paths.length - 1 }) : paths[0];
  return words(later ? 'theme-ui.unsaved.later' : 'theme-ui.unsaved.retry', { done, files });
}

/** Said once a version is put back, with the published pages written again. */
export function restoredWords(label, rewrote) {
  return Number.isInteger(rewrote) && rewrote > 0
    ? words('theme-ui.restore.done-rewrote', { label, count: rewrote })
    : words('theme-ui.restore.done', { label });
}

const RESTORE_REFUSED = {
  'theme-changed': REFUSED['theme-changed'],
  'version-unknown': words('theme-ui.restore-refused.version-unknown'),
  'theme-invalid': words('theme-ui.restore-refused.theme-invalid'),
  'theme-stylesheet': words('theme-ui.restore-refused.theme-stylesheet'),
};

/** The server's refusal of putting a version back, in the screen's words. */
export function restoreRefusal(res, manageRefusal) {
  return Object.hasOwn(RESTORE_REFUSED, res?.reason) ? RESTORE_REFUSED[res.reason] : manageRefusal(res, words('theme-ui.restore-refused.failed'));
}

