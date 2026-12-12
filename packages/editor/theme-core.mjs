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

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const plain = (v) => JSON.parse(JSON.stringify(v));

// The words of the names schema.json gives (rendering.md §4, §4.1). A name it gives that is not here
// is shown as it is (a schema newer than these words).
const COLOR_WORDS = {
  text: '文字色',
  background: 'ページの背景色',
  subtle: '薄い色（セクションの背景・表）',
  primary: 'メインカラー（ボタン・リンク）',
  'on-primary': 'メインカラーの上の文字色',
  inverse: '濃い色（セクションの背景）',
  'on-inverse': '濃い色の上の文字色',
  border: '線の色（表・カード・ヘッダーなど）',
  muted: '控えめな文字色',
  notice: 'お知らせ枠の背景色',
  'notice-border': 'お知らせ枠の線の色',
  alert: '「注意」の文字色',
  marker: 'マーカーの色',
};
const SIZE_WORDS = { sm: '小さい文字', md: '本文の文字', lg: '大きい文字' };
const SPACE_WORDS = { none: 'なし', xs: 'ごく小', sm: '小', md: '中', lg: '大', xl: '特大', '2xl': '最大' };
const WIDTH_WORDS = { narrow: '狭い本文の幅', normal: '本文の幅', wide: '広い本文の幅' };
const LOGO_WORDS = { lg: '大', md: '中', sm: '小' };
const DECOR_WORDS = {
  heading2: ['見出し 2 のスタイル', { plain: 'なし', rule: 'メインカラーの文字と下の線', band: 'メインカラーを薄く敷いた帯', bar: '左にメインカラーの線' }],
  heading3: ['見出し 3 のスタイル', { plain: 'なし', rule: '下にメインカラーの細い線', bar: '左にメインカラーの線' }],
  shadow: ['カードの影', { soft: '影あり', none: '影なし' }],
  header: ['サイトのヘッダー', { static: 'ページと一緒にスクロール', sticky: '画面の上部に固定' }],
};
/** The button's weights offered: what the renderer takes (100 to 900 by 100), named where it helps. */
export const WEIGHTS = [['100', '100'], ['200', '200'], ['300', '300'], ['400', '400（標準）'], ['500', '500'], ['600', '600'], ['700', '700（太字）'], ['800', '800'], ['900', '900']];

// What to write in a field of each kind, said when the renderer refuses its value.
const KIND_WORDS = {
  color: '#rrggbb の形で入力してください（#rgb・#rrggbbaa も使えます）。例: #0b57d0',
  length: '0 か、数値と単位（rem・em・px・%）で入力してください。例: 1rem',
  breakpoint: '数値と単位（rem・em・px）で入力してください。例: 40rem',
  size: '数値と単位（rem・em・px）で入力してください。例: 6.5rem',
  lineHeight: '1〜3.99 の数値（小数点以下 2 桁まで）で入力してください。例: 1.7',
  weight: '一覧から選んでください。',
  choice: '一覧から選んでください。',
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
      title: '色',
      hint: '#rrggbb の形で入力するか、左の四角を押して選びます。「任意」の色は、空欄にすると使う場所ごとの既定の色になります。',
      fields: [
        ...list(t.color).map((k) => f(['color', k], COLOR_WORDS[k] ?? k, 'color')),
        ...list(t.colorOptional).map((k) => f(['color', k], COLOR_WORDS[k] ?? k, 'color', { optional: true })),
      ],
    },
    {
      title: '文字サイズと行間',
      hint: '文字サイズは、数値と単位（rem・em・px・%）で入力します。例: 1rem',
      fields: [
        ...list(t.fontSize).map((k) => f(['fontSize', k], SIZE_WORDS[k] ?? k, 'length')),
        f(['font', 'lineHeight'], '本文の行間', 'lineHeight', { optional: true, hint: '単位なしの 1〜3.99 の数値です。例: 1.7。空欄なら既定値（1.7）' }),
        f(['font', 'buttonWeight'], 'ボタンの文字の太さ', 'weight', { optional: true, choices: WEIGHTS }),
      ],
    },
    { title: '余白', hint: '0 か、数値と単位（rem・em・px・%）で入力します。例: 1rem', fields: list(schema?.tokens?.space).map((k) => f(['space', k], SPACE_WORDS[k] ?? k, 'length')) },
    {
      title: '幅と角',
      hint: '0 か、数値と単位（rem・em・px・%）で入力します。例: 64rem',
      fields: [
        ...list(t.width).map((k) => f(['width', k], WIDTH_WORDS[k] ?? k, 'length')),
        f(['breakpoint'], 'スマホ表示に切り替える幅', 'breakpoint', { hint: '画面幅がこれより狭いと、スマホ表示になります。0 と % は使えません。' }),
        f(['radius'], '角の丸み', 'length'),
      ],
    },
    {
      title: 'スタイル',
      hint: 'どれも任意です。「既定」はこれまでの見た目のままです。',
      fields: Object.entries(isObject(t.decor) ? t.decor : {}).map(([k, values]) => {
        const [label, words] = DECOR_WORDS[k] ?? [k, {}];
        return f(['decor', k], label, 'choice', { optional: true, choices: list(values).map((v) => [v, words[v] ?? v]) });
      }),
    },
    {
      title: 'ロゴのサイズ',
      hint: '一覧でロゴを正方形の枠に並べるときの、枠の 1 辺の長さです。どれも任意で、数値と単位（rem・em・px）で入力します。例: 6.5rem',
      fields: list(t.logo).map((k) => f(['logo', k], LOGO_WORDS[k] ?? k, 'size', { optional: true })),
    },
  ].filter((g) => g.fields.length > 0);
}

/** Every field of the groups, in their order. */
export const themeFields = (groups) => groups.flatMap((g) => g.fields);

// Values of the theme no field shows, kept as read, that an import may set (rendering.md §8): their words.
const UNSHOWN_WORDS = {
  'fontSize.h1': '見出し 1 の文字サイズ（広い画面）',
  'fontSize.h2': '見出し 2 の文字サイズ（広い画面）',
  'fontSize.h3': '見出し 3 の文字サイズ（広い画面）',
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
    if (refused !== null && refused.key === f.key) out[f.key] = value === '' ? '値を入力してください。' : KIND_WORDS[f.kind];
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
  const where = refused.key === '' ? '' : `（設定名: ${refused.key}）`;
  if (refused.key === 'font' || refused.key.startsWith('font.')) return `フォントの指定に、使えない値があります${where}。「フォント」の画面で選び直すか、サーバー管理者に連絡してください。`;
  return `この画面に無い項目に、使えない値があります${where}。サーバー管理者に連絡してください。`;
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
  'theme-stylesheet': 'フォントの読み込み先は、この画面では変更できません。フォントは「フォント」の画面で選んでください。',
  'theme-changed': 'ほかの人が先にこのサイトの色・スタイルを変更しました。「再読み込み」を押してから、もう一度変更してください。',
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
    return { field: null, text: `色・スタイルに使えない値があります${typeof res.key === 'string' && res.key !== '' ? `（設定名: ${res.key}）` : ''}。` };
  }
  if (Object.hasOwn(REFUSED, res?.reason)) return { field: null, text: REFUSED[res.reason] };
  return { field: null, text: manageRefusal(res, '保存できませんでした。もう一度試してください。') };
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
  return `「${label}」の色・スタイルを復元しますか？\n公開中のページも更新します。今の色・スタイルは履歴に残るので、あとで戻せます。${unsaved ? '\nこの画面で保存していない変更は失われます。' : ''}`;
}

/**
 * Saved or put back ($done, "…しました"), but files of the site not written (the server's folder full;
 * the answer's "unsaved", the review of #196): the site looks as before. $later: the server left the
 * pages to write again by itself (Rewrites) once it can. '' when none was left unwritten.
 */
export function themeUnsavedWords(done, paths, later) {
  if (!Array.isArray(paths) || paths.length === 0) return '';
  const more = paths.length > 1 ? ` ほか ${paths.length - 1} 件` : '';
  return `${done}が、サーバーに書き込めなかったファイルがあります（${paths[0]}${more}）。公開中のページは前の見た目のままです。サーバーの空き容量を確認してください。${later ? '書き込めるようになれば、自動で書き直します。' : '空きができたら、もう一度操作してください。'}`;
}

/** Said once a version is put back, with the published pages written again. */
export function restoredWords(label, rewrote) {
  return `「${label}」の色・スタイルを復元しました。${Number.isInteger(rewrote) && rewrote > 0 ? `公開中のページ ${rewrote} 件を更新しました。` : ''}`;
}

const RESTORE_REFUSED = {
  'theme-changed': REFUSED['theme-changed'],
  'version-unknown': 'この版は見つかりません。履歴を再読み込みしてください。',
  'theme-invalid': 'この版は今の色・スタイルの決まりに合わないため、復元できません。',
  'theme-stylesheet': 'この版はフォントの読み込み先が今と違うため、この画面では復元できません。フォントは「フォント」の画面で選んでください。',
};

/** The server's refusal of putting a version back, in the screen's words. */
export function restoreRefusal(res, manageRefusal) {
  return Object.hasOwn(RESTORE_REFUSED, res?.reason) ? RESTORE_REFUSED[res.reason] : manageRefusal(res, '復元できませんでした。もう一度試してください。');
}

