// A WordPress block theme's theme.json (and its style variations, styles/*.json) read into a WGE theme
// (docs/design/theme-import.md): the palette's colours to the theme's colours, its sizes and spaces to
// the theme's lengths, its fonts to the nearest of fonts.json's candidates (said, never written), and
// every value of the files either used or reported. Apart from the page, so the tests run it without
// a browser.
//
// Nothing here is sent anywhere: the result is a theme for the theme screen's draft, which is saved by
// that screen's own button and checked as any theme is (the renderer's validateTheme, JS and PHP). The
// files are the user's and not trusted: their sizes, depth and number of values are bounded before
// and after they are read, and keys that could reach an object's prototype refuse the file.

import { validateTheme } from '../source/js/render.mjs';
import { contrast, luminance, mix, onColor, over, parseColor, toHex } from './palette-core.mjs';

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const plain = (v) => JSON.parse(JSON.stringify(v));

/** How much is read: per selection, per file, and within each file (theme-import.md §2.1). */
export const LIMITS = { files: 40, fileBytes: 1024 * 1024, totalBytes: 4 * 1024 * 1024, depth: 40, values: 20000, array: 1000, string: 100000, value: 200, shown: 60 };
/** The screen width (CSS px) a length that follows the screen is fixed at, and the px of 1rem. */
export const SCREEN = 1280;
const ROOT = 16;
const FORBIDDEN = new Set(['__proto__', 'constructor', 'prototype']);
// Keys that say what a file is rather than how the site looks: never reported.
const META = ['$schema', 'version', 'title', 'slug', 'description'];

/** A name as the screen shows it: at most LIMITS.shown characters. */
export function shortName(s) {
  const t = String(s ?? '');
  return t.length > LIMITS.shown ? `${t.slice(0, LIMITS.shown - 1)}…` : t;
}

// ------------------------------------------------------------ the files

/**
 * Before reading: which of the chosen files ($files: [{ name, size }]) are read, and why the others are
 * not. { take: [index], refused: [{ name, why }] }.
 */
export function checkFiles(files) {
  if (files.length > LIMITS.files) return { take: [], refused: [{ name: '', why: `一度に選べるファイルは ${LIMITS.files} 個までです。` }] };
  let total = 0;
  const take = [];
  const refused = [];
  files.forEach((f, i) => {
    const name = shortName(f.name);
    if (!(Number.isFinite(f.size) && f.size <= LIMITS.fileBytes)) {
      refused.push({ name, why: `${name} は大きすぎます（1 MB まで）。` });
      return;
    }
    if (total + f.size > LIMITS.totalBytes) {
      refused.push({ name, why: `選んだファイルの合計が大きすぎます（4 MB まで）。${name} は読み込みません。` });
      return;
    }
    total += f.size;
    take.push(i);
  });
  return { take, refused };
}

/** What is wrong with the shape of a parsed file, walked without recursion; null when nothing (also the site editor's styles', wp-global-styles-core.mjs). */
export function shapeProblem(root) {
  const stack = [[root, 1]];
  let count = 0;
  while (stack.length > 0) {
    const [v, depth] = stack.pop();
    if (++count > LIMITS.values) return 'は項目が多すぎます。';
    if (depth > LIMITS.depth) return 'は入れ子が深すぎます。';
    if (typeof v === 'string' && v.length > LIMITS.string) return 'に長すぎる値があります。';
    if (Array.isArray(v)) {
      if (v.length > LIMITS.array) return 'は項目が多すぎます。';
      for (const x of v) stack.push([x, depth + 1]);
    } else if (isObject(v)) {
      for (const k of Object.keys(v)) {
        if (FORBIDDEN.has(k)) return 'に使えない項目名があります。';
        stack.push([v[k], depth + 1]);
      }
    }
  }
  return null;
}

// What to do instead, after a file that is not one to read.
const PICK_AGAIN = 'テーマのフォルダにある theme.json か、styles フォルダの .json を選んでください。';

/**
 * One file's text read: { name, kind, title, data } where kind is "theme" (theme.json), "style" (a
 * style variation: it has a title) or "block-style" (a style for some blocks only: blockTypes), or
 * { name, why } when it is not one to read.
 */
export function readFile(name, text) {
  const shown = shortName(name);
  let data;
  try {
    data = JSON.parse(text);
  } catch {
    return { name: shown, why: `${shown} は JSON の形式ではありません。${PICK_AGAIN}` };
  }
  if (!isObject(data)) return { name: shown, why: `${shown} は WordPress のテーマのファイルではありません。${PICK_AGAIN}` };
  const problem = shapeProblem(data);
  if (problem !== null) return { name: shown, why: `${shown} ${problem}` };
  if (!isObject(data.settings) && !isObject(data.styles)) return { name: shown, why: `${shown} は WordPress のテーマのファイルではありません。${PICK_AGAIN}` };
  const title = typeof data.title === 'string' && data.title.trim() !== '' ? shortName(data.title.trim()) : null;
  const kind = data.blockTypes !== undefined ? 'block-style' : title !== null ? 'style' : 'theme';
  return { name: shown, kind, title, data };
}

/** The files read, sorted: the theme itself (one at most), the styles to choose from, the blocks' styles, and what is wrong. */
export function sortFiles(read) {
  const themes = read.filter((f) => f.kind === 'theme');
  const styles = read.filter((f) => f.kind === 'style');
  const blockStyles = read.filter((f) => f.kind === 'block-style');
  let problem = null;
  if (themes.length > 1) problem = 'テーマ本体（theme.json）が 2 つ以上選ばれています。1 つにしてください。';
  else if (themes.length === 0 && styles.length === 0 && blockStyles.length > 0) problem = '選んだファイルは、一部のブロックだけのスタイルです。テーマ本体（theme.json）を選んでください。';
  return { base: themes.length === 1 ? themes[0] : null, styles, blockStyles, problem };
}

/**
 * A style laid over the theme (theme-import.md §2.3): objects key by key, arrays (the palette, the
 * sizes) and values replaced whole. A style's own title and the like are not laid over.
 */
export function mergeStyle(base, style) {
  const out = isObject(base) ? plain(base) : {};
  if (!isObject(style)) return out;
  const lay = (a, b) => {
    if (!isObject(a) || !isObject(b)) return plain(b);
    const next = { ...a };
    for (const [k, v] of Object.entries(b)) next[k] = lay(a[k], v);
    return next;
  };
  for (const [k, v] of Object.entries(style)) {
    if (!META.includes(k)) out[k] = lay(out[k], v);
  }
  return out;
}

// ------------------------------------------------------------ values

const get = (root, path) => path.reduce((v, k) => (v !== null && typeof v === 'object' ? v[k] : undefined), root);
const str = (v) => (typeof v === 'string' ? v : '');

// References to the theme's presets, in both ways WordPress writes them.
const KINDS = 'color|font-size|spacing|font-family|gradient|shadow|duotone|aspect-ratio';
const REF = new RegExp(`^var:preset\\|(${KINDS})\\|([A-Za-z0-9_-]+)$`);
const REF_CSS = new RegExp(`^var\\(\\s*--wp--preset--(${KINDS})--([A-Za-z0-9_-]+)\\s*\\)$`);

/** A preset named by $v ("var:preset|color|base", "var(--wp--preset--color--base)"): { kind, slug }, or null. */
export function presetRef(v) {
  if (typeof v !== 'string' || v.length > LIMITS.value) return null;
  const s = v.trim();
  const m = REF.exec(s) ?? REF_CSS.exec(s);
  return m === null ? null : { kind: m[1], slug: m[2] };
}

// The colour names read (CSS's basic ones); any other name is said not to be read.
const NAMED = {
  black: '#000000', white: '#ffffff', gray: '#808080', grey: '#808080', silver: '#c0c0c0', red: '#ff0000', maroon: '#800000', yellow: '#ffff00', olive: '#808000',
  lime: '#00ff00', green: '#008000', aqua: '#00ffff', cyan: '#00ffff', teal: '#008080', blue: '#0000ff', navy: '#000080', fuchsia: '#ff00ff', magenta: '#ff00ff', purple: '#800080', orange: '#ffa500',
};

const two = (n) => Math.round(Math.min(255, Math.max(0, n))).toString(16).padStart(2, '0');
const hexOf = (r, g, b, a) => `#${two(r)}${two(g)}${two(b)}${a < 1 ? two(a * 255) : ''}`;

function channel(s, scale) {
  const m = /^(-?\d*\.?\d+)(%?)$/.exec(s);
  if (m === null) return null;
  return m[2] === '%' ? (Number(m[1]) / 100) * scale : Number(m[1]);
}

function alphaOf(s) {
  if (s === undefined) return 1;
  const a = channel(s, 1);
  return a === null ? null : Math.min(1, Math.max(0, a));
}

function hueOf(s) {
  const m = /^(-?\d*\.?\d+)(deg|turn|rad|grad)?$/.exec(s);
  if (m === null) return null;
  const n = Number(m[1]);
  const deg = m[2] === 'turn' ? n * 360 : m[2] === 'rad' ? (n * 180) / Math.PI : m[2] === 'grad' ? n * 0.9 : n;
  return ((deg % 360) + 360) % 360;
}

// The parts of rgb(…) or hsl(…): "1, 2, 3", "1 2 3", "1 2 3 / 50%", "1, 2, 3, 0.5".
function partsOf(inner) {
  const [main, slash] = inner.split('/');
  const parts = main.includes(',') ? main.split(',').map((x) => x.trim()) : main.trim().split(/\s+/);
  if (slash !== undefined) {
    if (parts.length !== 3) return null;
    parts.push(slash.trim());
  }
  return parts.length === 3 || parts.length === 4 ? parts : null;
}

/**
 * A colour as WordPress may write it, as the theme writes colours (#rrggbb, or #rrggbbaa when it is
 * not opaque): { hex } or { problem } in words. (theme-import.md §3.2.)
 */
export function readColor(v) {
  if (typeof v !== 'string' || v.trim() === '') return { problem: '色の値がありません' };
  if (v.length > LIMITS.value) return { problem: '色の値が長すぎます' };
  const s = v.trim().toLowerCase();
  let m = /^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/.exec(s);
  if (m !== null) {
    const h = m[1].length <= 4 ? [...m[1]].map((c) => c + c).join('') : m[1];
    return { hex: h.length === 8 && h.endsWith('ff') ? `#${h.slice(0, 6)}` : `#${h}` };
  }
  if (Object.hasOwn(NAMED, s)) return { hex: NAMED[s] };
  m = /^(rgba?|hsla?)\((.*)\)$/.exec(s);
  if (m !== null) {
    const parts = partsOf(m[2]);
    if (parts !== null) {
      const a = alphaOf(parts[3]);
      if (m[1].startsWith('rgb')) {
        const [r, g, b] = parts.slice(0, 3).map((p) => channel(p, 255));
        if (r !== null && g !== null && b !== null && a !== null) return { hex: hexOf(r, g, b, a) };
      } else {
        const hh = hueOf(parts[0]);
        const sat = /%$/.test(parts[1]) ? channel(parts[1], 1) : null;
        const l = /%$/.test(parts[2]) ? channel(parts[2], 1) : null;
        if (hh !== null && sat !== null && l !== null && a !== null) {
          const [S, L] = [Math.min(1, Math.max(0, sat)), Math.min(1, Math.max(0, l))];
          const k = (n) => (n + hh / 30) % 12;
          const f = (n) => L - S * Math.min(L, 1 - L) * Math.max(-1, Math.min(k(n) - 3, 9 - k(n), 1));
          return { hex: hexOf(f(0) * 255, f(8) * 255, f(4) * 255, a) };
        }
      }
    }
    return { problem: `色の値（${shortName(v)}）を読み取れません` };
  }
  if (s.startsWith('color-mix(')) return { problem: '色の混ぜ合わせ（color-mix）はインポートできません' };
  if (/gradient\(/.test(s)) return { problem: 'グラデーションはインポートできません' };
  if (s.startsWith('var(')) return { problem: 'ほかの値を参照しているためインポートできません' };
  if (['currentcolor', 'transparent', 'inherit', 'initial', 'unset'].includes(s)) return { problem: `「${v.trim()}」は決まった色ではありません`, keyword: true };
  return { problem: `色の名前（${shortName(v)}）はインポートできません。詳細設定に #rrggbb の形で入力してください` };
}

// ---- lengths

const fmt = (n) => String(Math.round(n * 10000) / 10000);
const LENGTH_PLAIN = /^(\d*\.?\d+)(rem|em|px|%)?$/i;

// A small reader of CSS math (calc, clamp, min, max) in px at SCREEN wide, 1rem = 1em = 16px; null
// when it uses what cannot be known here (%, vh, var(), other functions).
function evalCss(source) {
  const tokens = source.match(/\d*\.?\d+(?:e[+-]?\d+)?[a-z%]*|[a-z-]+\(|[(),+\-*/]|\S/gi) ?? [];
  let i = 0;
  const peek = () => tokens[i];
  const UNITS = { px: 1, rem: ROOT, em: ROOT, vw: SCREEN / 100 };
  const operand = () => {
    const t = tokens[i++];
    if (t === undefined) throw new Error('end');
    if (t === '-') {
      const v = operand();
      return { ...v, n: -v.n };
    }
    if (t === '(') {
      const v = sum();
      if (tokens[i++] !== ')') throw new Error(')');
      return v;
    }
    const fn = /^(calc|clamp|min|max)\($/i.exec(t);
    if (fn !== null) {
      const args = [sum()];
      while (peek() === ',') {
        i++;
        args.push(sum());
      }
      if (tokens[i++] !== ')') throw new Error(')');
      const name = fn[1].toLowerCase();
      if (name === 'calc') {
        if (args.length !== 1) throw new Error('calc');
        return args[0];
      }
      if (args.some((a) => !a.len)) throw new Error('unit');
      if (name === 'clamp') {
        if (args.length !== 3) throw new Error('clamp');
        return { n: Math.max(args[0].n, Math.min(args[1].n, args[2].n)), len: true };
      }
      return { n: (name === 'min' ? Math.min : Math.max)(...args.map((a) => a.n)), len: true };
    }
    const m = /^(\d*\.?\d+(?:e[+-]?\d+)?)([a-z%]*)$/i.exec(t);
    if (m === null) throw new Error('token');
    const unit = m[2].toLowerCase();
    if (unit === '') return { n: Number(m[1]), len: false };
    if (!Object.hasOwn(UNITS, unit)) throw new Error('unit');
    return { n: Number(m[1]) * UNITS[unit], len: true };
  };
  const product = () => {
    let v = operand();
    while (peek() === '*' || peek() === '/') {
      const op = tokens[i++];
      const w = operand();
      if (op === '*') {
        if (v.len && w.len) throw new Error('unit');
        v = { n: v.n * w.n, len: v.len || w.len };
      } else {
        if (w.len || w.n === 0) throw new Error('unit');
        v = { n: v.n / w.n, len: v.len };
      }
    }
    return v;
  };
  const sum = () => {
    let v = product();
    while (peek() === '+' || peek() === '-') {
      const op = tokens[i++];
      const w = product();
      if (v.len !== w.len) throw new Error('unit');
      v = { n: op === '+' ? v.n + w.n : v.n - w.n, len: v.len };
    }
    return v;
  };
  try {
    const v = sum();
    if (i !== tokens.length || !v.len || !Number.isFinite(v.n)) return null;
    return v.n;
  } catch {
    return null;
  }
}

/**
 * A length as the theme writes lengths (theme-import.md §3.3): { value, px, approx } or { problem }.
 * One the theme takes is kept as written; one with CSS math is its value at SCREEN wide, in rem, and
 * approx when it follows the screen's width.
 */
export function readLength(v) {
  if (typeof v === 'number') return v === 0 ? { value: '0', px: 0, approx: false } : { problem: '単位の無い数はインポートできません' };
  if (typeof v !== 'string' || v.trim() === '') return { problem: '値がありません' };
  if (v.length > LIMITS.value) return { problem: '値が長すぎます' };
  const s = v.trim();
  const m = LENGTH_PLAIN.exec(s);
  if (m !== null) {
    const n = Number(m[1]);
    const unit = (m[2] ?? '').toLowerCase();
    if (unit === '') return n === 0 ? { value: '0', px: 0, approx: false } : { problem: '単位の無い数はインポートできません' };
    const px = unit === 'px' ? n : unit === '%' ? null : n * ROOT;
    return { value: `${fmt(n)}${unit}`, px, approx: false };
  }
  if (/var\(/i.test(s)) return { problem: 'ほかの値を参照しているためインポートできません' };
  const px = evalCss(s);
  if (px === null) return { problem: `「${shortName(s)}」は、画面の幅などで変わる値のためインポートできません` };
  if (px < 0) return { problem: '負の値は使えません' };
  return { value: px === 0 ? '0' : `${fmt(px / ROOT)}rem`, px, approx: /vw/i.test(s) };
}

// A plain length in px, as WordPress reads one for its sizes ("1.5rem", "24px"); null otherwise.
function plainPx(v) {
  const m = typeof v === 'string' ? /^(\d*\.?\d+)(rem|em|px)$/i.exec(v.trim()) : null;
  if (m === null) return null;
  return m[2].toLowerCase() === 'px' ? Number(m[1]) : Number(m[1]) * ROOT;
}

/**
 * A font size preset's size at SCREEN wide, as WordPress makes fluid sizes (theme-import.md §3.3):
 * { value, px, approx } or { problem }. $typography is settings.typography, $layout settings.layout.
 */
export function presetFontSize(preset, typography, layout) {
  const size = preset?.size;
  const fluidOn = typography?.fluid === true || isObject(typography?.fluid);
  const own = preset?.fluid;
  const asWritten = () => readLength(size);
  if (!fluidOn || own === false) return asWritten();
  const fluid = isObject(own) ? own : {};
  const sizePx = plainPx(size);
  if (sizePx === null) return asWritten();
  const settings = isObject(typography.fluid) ? typography.fluid : {};
  const limitPx = plainPx(settings.minFontSize) ?? 14;
  let minPx = plainPx(fluid.min);
  let maxPx = plainPx(fluid.max);
  if (fluid.min === undefined && fluid.max === undefined && sizePx <= limitPx) return asWritten();
  if (maxPx === null) maxPx = sizePx;
  if (minPx === null) {
    const factor = Math.min(Math.max(1 - 0.075 * Math.log2(sizePx), 0.25), 0.75);
    const calculated = sizePx * factor;
    minPx = calculated <= limitPx ? limitPx : calculated;
  }
  const lowVw = plainPx(settings.minViewportWidth) ?? 320;
  const highVw = plainPx(settings.maxViewportWidth) ?? plainPx(layout?.wideSize) ?? 1600;
  if (highVw <= lowVw) return asWritten();
  const at = minPx + ((SCREEN - lowVw) * (maxPx - minPx)) / (highVw - lowVw);
  const px = Math.max(minPx, Math.min(at, maxPx));
  return { value: `${fmt(px / ROOT)}rem`, px, approx: true };
}

/**
 * The spacing presets WordPress makes from settings.spacing.spacingScale (its generate_spacing_sizes):
 * [{ slug, name, size }], slug "50" the medium step.
 */
export function spacingFromScale(scale) {
  const steps = Number(scale?.steps);
  const medium = Number(scale?.mediumStep);
  const inc = Number(scale?.increment);
  const unit = typeof scale?.unit === 'string' && /^(rem|em|px|%)$/.test(scale.unit) ? scale.unit : null;
  const op = scale?.operator === '+' ? '+' : scale?.operator === '*' ? '*' : null;
  if (!(steps > 0 && steps <= 10) || !(medium > 0) || !(inc > 0) || unit === null || op === null) return [];
  const r2 = (n) => Math.round(n * 100) / 100;
  const mid = Math.round(steps / 2);
  const below = [];
  let current = medium;
  let slug = 40;
  let remainder = 0;
  for (let count = mid - 1; steps > 1 && slug > 0 && count > 0; count--) {
    current = op === '+' ? current - inc : inc > 1 ? current / inc : current * inc;
    if (current <= 0) {
      remainder = count;
      break;
    }
    below.push({ slug: String(slug), name: String(slug), size: `${r2(current)}${unit}` });
    slug -= 10;
  }
  const out = [...below.reverse(), { slug: '50', name: 'Medium', size: `${medium}${unit}` }];
  current = medium;
  slug = 60;
  for (let count = 0; count < steps - mid + remainder; count++) {
    current = op === '+' ? current + inc : inc >= 1 ? current * inc : current / inc;
    out.push({ slug: String(slug), name: String(slug), size: `${r2(current)}${unit}` });
    slug += 10;
  }
  return out;
}

// ---- fonts

// Japanese fonts of the devices, by name, to the candidate of their kind.
const DEVICE_FONTS = {
  'system-gothic': ['hiragino sans', 'hiragino kaku gothic pron', 'hiragino kaku gothic pro', 'yu gothic', 'yugothic', 'yu gothic ui', 'meiryo', 'noto sans cjk jp', 'source han sans', 'ms pgothic', 'ms gothic', '游ゴシック', 'メイリオ'],
  'system-mincho': ['hiragino mincho pron', 'hiragino mincho pro', 'yu mincho', 'yumincho', 'noto serif cjk jp', 'source han serif', 'ms pmincho', 'ms mincho', '游明朝'],
  'system-rounded': ['hiragino maru gothic pron', 'hiragino maru gothic pro', 'hgmarugothicmpro'],
};
const GENERIC = {
  serif: 'system-mincho', 'ui-serif': 'system-mincho',
  'sans-serif': 'system-gothic', 'system-ui': 'system-gothic', 'ui-sans-serif': 'system-gothic', '-apple-system': 'system-gothic', blinkmacsystemfont: 'system-gothic',
  'ui-rounded': 'system-rounded',
  monospace: null, 'ui-monospace': null, cursive: null, fantasy: null, emoji: null, math: null, fangsong: null,
};
const GENERIC_WORDS = { monospace: '等幅のフォント', 'ui-monospace': '等幅のフォント', cursive: '筆記体のフォント', fantasy: '装飾的なフォント', emoji: '絵文字のフォント', math: '数式のフォント', fangsong: '中国語の仿宋体' };
// Western fonts many stacks name before their kind.
const WESTERN = { georgia: 'system-mincho', 'times new roman': 'system-mincho', times: 'system-mincho', arial: 'system-gothic', helvetica: 'system-gothic', 'helvetica neue': 'system-gothic', 'segoe ui': 'system-gothic', roboto: 'system-gothic', inter: 'system-gothic' };

/** The names of a font stack ('"A B", C, serif'), unquoted. */
export function stackNames(stack) {
  if (typeof stack !== 'string' || stack.length > LIMITS.value) return [];
  return (stack.match(/"[^"]*"|'[^']*'|[^,]+/g) ?? []).map((x) => x.trim().replace(/^["']|["']$/g, '').trim()).filter((x) => x !== '').slice(0, 20);
}

/**
 * The candidate of fonts.json ($fonts: its "fonts") nearest a font stack: { candidate, basis } or
 * { candidate: null, problem } (theme-import.md §3.5).
 */
export function nearestFont(stack, fonts) {
  const names = stackNames(stack);
  if (names.length === 0) return { candidate: null, problem: 'フォントの指定を読み取れません' };
  const list = Array.isArray(fonts) ? fonts : [];
  const byId = (id) => list.find((f) => f.id === id) ?? null;
  const low = names.map((n) => n.toLowerCase());
  for (const [k, n] of low.entries()) {
    const same = list.find((f) => [f.family, f.label].some((x) => typeof x === 'string' && x.toLowerCase() === n));
    if (same !== undefined) return { candidate: same, basis: `同じ名前の候補（${names[k]}）` };
  }
  for (const [k, n] of low.entries()) {
    const id = Object.keys(DEVICE_FONTS).find((x) => DEVICE_FONTS[x].includes(n));
    if (id !== undefined && byId(id) !== null) return { candidate: byId(id), basis: `端末の日本語のフォントの名前（${names[k]}）があるため` };
  }
  const generic = low.findLast((n) => Object.hasOwn(GENERIC, n));
  if (generic !== undefined) {
    const id = GENERIC[generic];
    if (id === null) return { candidate: null, problem: `${GENERIC_WORDS[generic]}（${generic}）で、近い候補がありません` };
    if (byId(id) !== null) return { candidate: byId(id), basis: `フォントの種類が「${generic}」のため（候補は日本語のフォントなので、同じ種類の端末のフォントが近い）` };
  }
  for (const [k, n] of low.entries()) {
    if (Object.hasOwn(WESTERN, n) && byId(WESTERN[n]) !== null) return { candidate: byId(WESTERN[n]), basis: `「${names[k]}」と同じ種類のフォントのため` };
  }
  return { candidate: null, problem: `「${shortName(names[0])}」の種類が分からず、近い候補を決められません（迷ったら「ゴシック」）` };
}

// ------------------------------------------------------------ the report's words

const GROUP_WORDS = {
  color: '色', font: 'フォント', size: '文字サイズ', space: '余白・幅・角', element: '本文と要素（見出し・リンク・ボタンなど）', block: 'ブロックごとのスタイル', template: 'テンプレート・パターン', other: 'そのほか', editor: 'WordPress の編集画面の設定',
};
/** The groups of the report, in the order the screen shows them, with their words. */
export const REPORT_GROUPS = Object.entries(GROUP_WORDS).map(([id, words]) => ({ id, words }));

const ELEMENT_WORDS = { heading: '見出し（全体）', h1: '見出し 1', h2: '見出し 2', h3: '見出し 3', h4: '見出し 4', h5: '見出し 5', h6: '見出し 6', link: 'リンク', button: 'ボタン', caption: 'キャプション', cite: '引用元' };
const PROP_WORDS = {
  'typography.fontSize': '文字サイズ', 'typography.lineHeight': '行間', 'typography.fontWeight': '文字の太さ', 'typography.letterSpacing': '文字間隔', 'typography.textTransform': '大文字・小文字',
  'typography.textDecoration': '下線など', 'typography.fontFamily': 'フォント', 'typography.fontStyle': '斜体', 'typography.writingMode': '縦書き', 'typography.textAlign': '文字の揃え',
  'color.text': '文字色', 'color.background': '背景色', 'color.gradient': 'グラデーション', 'border.radius': '角の丸み', 'spacing.padding': '内側の余白', 'spacing.margin': '外側の余白', 'spacing.blockGap': '間隔',
  shadow: '影', dimensions: '大きさ', filter: 'フィルター', outline: '枠線', background: '背景画像', border: '線', css: '追加 CSS',
};
const STATE_WORDS = { ':hover': 'マウスを乗せたとき', ':focus': 'フォーカスしたとき', ':focus-visible': 'フォーカスしたとき', ':active': '押したとき', ':visited': '訪問済みのとき', ':link': '' };

// A property's words from its path within an element or a style ([":hover", "color", "text"]).
function propWords(rest) {
  const state = rest.length > 0 && Object.hasOwn(STATE_WORDS, rest[0]) ? STATE_WORDS[rest[0]] : null;
  const p = state === null ? rest : rest.slice(1);
  const two = p.slice(0, 2).join('.');
  // The file's keys: words of the table's own only (a key "toString" is no function's words).
  const own = (k) => (Object.hasOwn(PROP_WORDS, k) ? PROP_WORDS[k] : undefined);
  const words = own(two) ?? own(p[0]) ?? p.slice(0, 2).join('.');
  return state ? `${state}の${words}` : words;
}

// A value as the report shows it: a preset by its slug, any other value as it is (cut short).
function valueWords(v) {
  if (v === undefined || v === null || typeof v === 'object') return '';
  const ref = presetRef(v);
  // WordPress's own name of the preset, labelled as the screens label such names (wording.md, after §3.5).
  if (ref !== null) return `設定名: ${ref.slug}`;
  const s = String(v);
  return s.length > 20 ? '' : s;
}

// ------------------------------------------------------------ the conversion

const SPACE_SLUGS = { xs: '20', sm: '30', md: '40', lg: '50', xl: '60', '2xl': '70' };
const SPACE_KEYS = ['xs', 'sm', 'md', 'lg', 'xl', '2xl'];
const SUBTLE_SLUGS = ['base-2', 'tertiary', 'subtle', 'light', 'surface'];
const MUTED_SLUGS = ['contrast-2', 'muted', 'secondary-text'];
const BORDER_SLUGS = ['border', 'contrast-3', 'outline'];
const PRIMARY_SLUGS = ['primary', 'accent', 'accent-1', 'secondary'];
// The optional colours WordPress has nothing for: taken out, base.css then makes them from the new ones.
const MADE_BY_BASE = ['notice', 'notice-border', 'alert', 'marker'];
// A button rounder than this is not the theme's one radius (cards, tables and embeds share it).
const MAX_RADIUS_PX = 24;
// A colour this close to grey (the spread of its channels, of 255) may be quiet words or lines.
const GREY = 24;

/**
 * The theme a WordPress theme makes, laid over $current (the screen's draft). $input is theme.json with
 * the chosen style over it (mergeStyle); $schema is schema.json, $defaults the default theme (a value
 * is checked in it alone, as the screen checks a field), $fonts fonts.json's "fonts" or null.
 *
 * Returns { theme, changes: [{ key, from, to, basis, approx, swatch }], same: [key], fonts: [{ slot,
 * words, candidate, basis, problem, same }], report: [{ group, title, why, next, paths, swatch }],
 * roles, sizes, spaces (slug → WGE name, for the templates later), used (paths, as JSON), refusal
 * (validateTheme's of the theme, or null) }.
 */
export function convertWpTheme(input, { schema, defaults, current, fonts = null }) {
  const data = isObject(input) ? input : {};
  const used = new Set();
  const reported = new Set();
  const key = (path) => JSON.stringify(path);
  const use = (...paths) => paths.forEach((p) => used.add(key(p)));
  const report = [];
  const tell = (group, title, why, next, paths, swatch = null) => {
    report.push({ group, title, why, next, paths, swatch });
    paths.forEach((p) => reported.add(key(p)));
  };
  // What the theme gets: [key, value ("" takes it out), basis, approx, paths].
  const sets = [];
  const put = (k, value, basis, paths = [], approx = false) => sets.push({ key: k, value, basis, approx, paths });

  const settings = isObject(data.settings) ? data.settings : {};
  const styles = isObject(data.styles) ? data.styles : {};

  // ---- the palette
  const PALETTE = ['settings', 'color', 'palette'];
  const rawPalette = Array.isArray(get(data, PALETTE)) ? get(data, PALETTE) : [];
  const palette = rawPalette.map((p, i) => {
    const slug = str(p?.slug);
    const name = shortName(str(p?.name) || slug || `${i + 1} 番目の色`);
    return { i, path: [...PALETTE, i], slug, name, raw: p?.color, ...readColor(p?.color) };
  });
  // A palette colour that is another one ("var(--wp--preset--color--x)"): that one's value, once.
  for (const p of palette) {
    const ref = presetRef(p.raw);
    if (ref?.kind !== 'color') continue;
    const to = palette.find((x) => x.slug === ref.slug && x !== p && x.hex);
    if (to !== undefined) {
      p.hex = to.hex;
      p.problem = undefined;
    }
  }
  const bySlug = (slug) => palette.find((p) => p.slug === slug) ?? null;
  const quoted = (p) => `「${p.name}」`;

  // A colour the styles name at $path: { hex, entry, path } / { problem, path } / null when none.
  const colorAt = (path) => {
    const raw = get(data, path);
    if (raw === undefined) return null;
    const ref = presetRef(raw);
    if (ref?.kind === 'color') {
      const p = bySlug(ref.slug);
      if (p === null) return { problem: `パレットに無い色（${ref.slug}）を指しています`, path };
      return p.hex ? { hex: p.hex, entry: p, path } : { problem: `${quoted(p)}は、${p.problem}`, path, entry: p };
    }
    if (ref !== null) return { problem: '色でない値を指しています', path };
    const c = readColor(raw);
    return c.hex ? { hex: c.hex, entry: null, path } : { problem: c.problem, path, keyword: c.keyword === true };
  };
  const roles = {};
  const assign = (k, found, basis) => {
    const paths = [found.path, ...(found.entry ? [found.entry.path] : [])].filter(Boolean);
    use(...paths);
    // A slug is the file's value: one named as an object's own word (toString, constructor) is its own key, __proto__ none.
    const slug = found.entry?.slug;
    if (found.entry && !FORBIDDEN.has(slug)) (Object.hasOwn(roles, slug) ? roles[slug] : (roles[slug] = [])).push(k);
    put(`color.${k}`, found.hex, basis, paths);
    return found.hex;
  };
  const named = (found) => (found.entry ? quoted(found.entry) : `（${found.hex}）`);
  const entryFound = (p) => ({ hex: p.hex, entry: p, path: null });

  const opaque = (hex, ground) => over(parseColor(hex), ground);
  const WHITE = parseColor('#ffffff');
  const readable = palette.filter((p) => p.hex);
  const taken = new Set();

  // The page's ground and words.
  let bg = null;
  const bgStyle = colorAt(['styles', 'color', 'background']);
  if (bgStyle?.hex) bg = assign('background', bgStyle, `WordPress のページの背景色${named(bgStyle)}`);
  else {
    const p = ['base', 'background', 'white'].map(bySlug).find((x) => x?.hex);
    const light = p ?? [...readable].sort((a, b) => luminance(opaque(b.hex, WHITE)) - luminance(opaque(a.hex, WHITE)))[0];
    if (light !== undefined) bg = assign('background', entryFound(light), p ? `パレットの名前（${quoted(light)}・${light.slug}）` : `パレットでいちばん明るい色（${quoted(light)}）`);
  }
  if (bgStyle?.problem) tell('color', 'ページの背景色', bgStyle.problem, '詳細設定の「ページの背景色」で選んでください。', [bgStyle.path]);
  const ground = bg === null ? null : opaque(bg, WHITE);
  const ratio = (hex) => (ground === null ? 0 : contrast(opaque(hex, ground), ground));
  const chroma = (hex) => {
    const c = parseColor(hex);
    return Math.max(c.r, c.g, c.b) - Math.min(c.r, c.g, c.b);
  };
  if (bg !== null) taken.add(bg);

  let text = null;
  const textStyle = colorAt(['styles', 'color', 'text']);
  if (textStyle?.hex) text = assign('text', textStyle, `WordPress の文字色${named(textStyle)}`);
  else if (ground !== null) {
    const p = ['contrast', 'foreground', 'black'].map(bySlug).find((x) => x?.hex);
    const dark = p ?? [...readable].filter((x) => x.hex !== bg).sort((a, b) => ratio(b.hex) - ratio(a.hex))[0];
    if (dark !== undefined) text = assign('text', entryFound(dark), p ? `パレットの名前（${quoted(dark)}・${dark.slug}）` : `背景色との差がいちばん大きい色（${quoted(dark)}・${(Math.floor(ratio(dark.hex) * 10) / 10).toFixed(1)} : 1）`);
  }
  if (textStyle?.problem) tell('color', '文字色', textStyle.problem, '詳細設定の「文字色」で選んでください。', [textStyle.path]);
  if (text !== null) taken.add(text);

  // The main colour: the button's ground, else the links' colour, else a name, else the most vivid.
  let primary = null;
  const BUTTON = ['styles', 'elements', 'button'];
  const BLOCK_BUTTON = ['styles', 'blocks', 'core/button'];
  const button = colorAt([...BUTTON, 'color', 'background']) ?? colorAt([...BLOCK_BUTTON, 'color', 'background']);
  const link = colorAt(['styles', 'elements', 'link', 'color', 'text']);
  if (button?.hex) primary = assign('primary', button, `WordPress のボタンの背景色${named(button)}`);
  else if (link?.hex) primary = assign('primary', link, `WordPress のリンクの色${named(link)}`);
  else if (ground !== null) {
    const p = PRIMARY_SLUGS.map(bySlug).find((x) => x?.hex && !taken.has(x.hex));
    const vivid = p ?? readable.filter((x) => !taken.has(x.hex) && ratio(x.hex) >= 3).sort((a, b) => chroma(b.hex) - chroma(a.hex) || ratio(b.hex) - ratio(a.hex))[0];
    if (vivid !== undefined) {
      primary = assign('primary', entryFound(vivid), p ? `パレットの名前（${quoted(vivid)}・${vivid.slug}）` : `鮮やかで、背景色の上で見える色（${quoted(vivid)}・${(Math.floor(ratio(vivid.hex) * 10) / 10).toFixed(1)} : 1）`);
    }
  }
  if (button?.problem) tell('color', 'ボタンの背景色', button.problem, '詳細設定の「メインカラー」で選んでください。', [button.path]);
  if (primary !== null) {
    const onButton = colorAt([...BUTTON, 'color', 'text']) ?? colorAt([...BLOCK_BUTTON, 'color', 'text']);
    if (button?.hex && onButton?.hex) assign('on-primary', onButton, `WordPress のボタンの文字色${named(onButton)}`);
    else {
      put('color.on-primary', onColor(primary), '白か黒に近い色のうち、メインカラーの上で読みやすいほう');
      if (onButton?.problem) tell('color', 'ボタンの文字色', onButton.problem, '', [onButton.path]);
    }
    taken.add(primary);
  }

  // A light ground near the page's, the dark ground (the page's words and ground swapped), lines and quiet words.
  if (ground !== null && text !== null) {
    const free = readable.filter((x) => !taken.has(x.hex) && parseColor(x.hex).a >= 1);
    const bySlugs = (slugs) => slugs.map(bySlug).find((x) => x?.hex && !taken.has(x.hex)) ?? null;
    let p = bySlugs(SUBTLE_SLUGS);
    let basis = p && `パレットの名前（${quoted(p)}・${p.slug}）`;
    if (p === null) {
      p = free.filter((x) => ratio(x.hex) >= 1.02 && ratio(x.hex) <= 1.25).sort((a, b) => ratio(a.hex) - ratio(b.hex))[0] ?? null;
      basis = p && `ページの背景色にいちばん近い色（${quoted(p)}・${ratio(p.hex).toFixed(2)} : 1）`;
    }
    if (p !== null) {
      assign('subtle', entryFound(p), basis);
      taken.add(p.hex);
    } else put('color.subtle', toHex(mix(opaque(text, ground), ground, 0.05)), '文字色を背景色に 5% 混ぜた色（パレットに近い色が無いため）');
    put('color.inverse', text, '文字色と同じ（濃い色のセクションは、文字色と背景色を入れ替えた組にします）');
    put('color.on-inverse', bg, '背景色と同じ（同上）');
    const words = ratio(text);
    p = bySlugs(MUTED_SLUGS);
    basis = p && `パレットの名前（${quoted(p)}・${p.slug}）`;
    if (p === null) {
      p = free.filter((x) => !taken.has(x.hex) && chroma(x.hex) <= GREY && ratio(x.hex) >= 4.5 && ratio(x.hex) < words).sort((a, b) => ratio(a.hex) - ratio(b.hex))[0] ?? null;
      basis = p && `灰色で、背景色の上で読める色（${quoted(p)}・${(Math.floor(ratio(p.hex) * 10) / 10).toFixed(1)} : 1）`;
    }
    if (p !== null) {
      assign('muted', entryFound(p), basis);
      taken.add(p.hex);
    } else put('color.muted', '', 'パレットに対応する色が無いため、文字色から自動で作る色にします');
    p = bySlugs(BORDER_SLUGS);
    basis = p && `パレットの名前（${quoted(p)}・${p.slug}）`;
    if (p === null) {
      p = free.filter((x) => !taken.has(x.hex) && chroma(x.hex) <= GREY && ratio(x.hex) >= 1.1 && ratio(x.hex) < 3).sort((a, b) => ratio(a.hex) - ratio(b.hex))[0] ?? null;
      basis = p && `灰色で、背景色との差が小さい色（${quoted(p)}・${ratio(p.hex).toFixed(2)} : 1）`;
    }
    if (p !== null) {
      assign('border', entryFound(p), basis);
      taken.add(p.hex);
    } else put('color.border', '', 'パレットに対応する色が無いため、使う場所ごとの既定の色にします');
    for (const k of MADE_BY_BASE) put(`color.${k}`, '', 'WordPress に対応する色が無いため、新しい色から自動で作る色にします');
  } else if (palette.length > 0 || bgStyle !== null || textStyle !== null) {
    tell('color', '色の役割', 'ページの背景色と文字色を決められなかったため、色は変えていません', '詳細設定で選んでください。', []);
  }
  // The palette's colours no role took, or that could not be read.
  for (const p of palette) {
    if (used.has(key(p.path))) continue;
    if (p.hex) tell('color', `${p.name}（${p.hex}）`, 'WebGenEngine の色の役割に割り当てていません', 'ページの中で使われていれば、ページのインポート（今後の版）で扱います。', [p.path], p.hex);
    else tell('color', p.name, p.problem, '', [p.path]);
  }

  // ---- font sizes
  const TYPO = ['settings', 'typography'];
  const sizeList = Array.isArray(get(data, [...TYPO, 'fontSizes'])) ? get(data, [...TYPO, 'fontSizes']) : [];
  const typography = isObject(settings.typography) ? settings.typography : {};
  const layout = isObject(settings.layout) ? settings.layout : {};
  const sizePresets = sizeList.map((p, i) => ({ i, path: [...TYPO, 'fontSizes', i], slug: str(p?.slug), name: shortName(str(p?.name) || str(p?.slug)), ...presetFontSize(p, typography, layout) }));
  const sizes = {};
  const fluidUsed = () => {
    if (typography.fluid !== undefined) use([...TYPO, 'fluid']);
  };
  const sizeAt = (path) => {
    const raw = get(data, path);
    if (raw === undefined) return null;
    const ref = presetRef(raw);
    if (ref?.kind === 'font-size') {
      const p = sizePresets.find((x) => x.slug === ref.slug);
      if (p === undefined) return { problem: `文字サイズの一覧に無い大きさ（${ref.slug}）を指しています`, path };
      return p.problem ? { problem: `文字サイズ「${p.name}」は、${p.problem}`, path } : { ...p, paths: [path, p.path], words: `「${p.name}」` };
    }
    const l = readLength(raw);
    return l.problem ? { problem: l.problem, path } : { ...l, paths: [path], words: `（${shortName(String(raw))}）`, literal: true };
  };
  const approxWords = (x) => (x.approx ? `（画面の幅 ${SCREEN}px のときの値）` : '');
  let body = sizeAt(['styles', 'typography', 'fontSize']);
  if (body?.problem) {
    tell('size', '本文の文字サイズ', body.problem, '詳細設定の「本文の文字」で入力してください。', [body.path]);
    body = null;
  }
  let bodyWords = '';
  if (body === null) {
    const medium = sizePresets.find((x) => x.slug === 'medium' && !x.problem);
    if (medium !== undefined) {
      body = { ...medium, paths: [medium.path], words: `「${medium.name}」` };
      bodyWords = '本文の文字サイズの指定が無いため';
    }
  }
  if (body !== null && body.px !== null) {
    use(...body.paths);
    if (body.approx) fluidUsed();
    const said = bodyWords === '' ? `WordPress の本文の文字サイズ${body.literal ? body.words : `（${body.words}）`}` : `WordPress の文字サイズ${body.words}（${bodyWords}）`;
    put('fontSize.md', body.value, `${said}${approxWords(body)}`, body.paths, body.approx);
    const bodySlug = sizePresets.find((x) => body.paths.some((p) => key(p) === key(x.path)))?.slug;
    if (bodySlug) sizes[bodySlug] = 'md';
    const ok = sizePresets.filter((x) => !x.problem && x.px !== null && x.slug !== bodySlug);
    const smaller = ok.filter((x) => x.px < body.px);
    const larger = ok.filter((x) => x.px > body.px);
    const sm = smaller.find((x) => x.slug === 'small') ?? smaller.sort((a, b) => b.px - a.px)[0];
    const lg = larger.find((x) => x.slug === 'large') ?? larger.sort((a, b) => a.px - b.px)[0];
    for (const [k, x, why] of [['sm', sm, '本文より小さい文字サイズ'], ['lg', lg, '本文より大きい文字サイズ']]) {
      if (x === undefined) continue;
      use(x.path);
      if (x.approx) fluidUsed();
      sizes[x.slug] = k;
      put(`fontSize.${k}`, x.value, `WordPress の${why}「${x.name}」${approxWords(x)}`, [x.path], x.approx);
    }
  }
  // The first three headings' sizes on a wide screen (fontSize.h1-h3, rendering.md §4.1, §8): each level's
  // own, else the headings' (styles.elements.heading), read as the other sizes are (at 1280px). One not
  // written (it cannot be read, or is a share of another size: %) is said once, with the levels it was for.
  const unwritten = new Map();
  for (const n of [1, 2, 3]) {
    const own = ['styles', 'elements', `h${n}`, 'typography', 'fontSize'];
    const all = ['styles', 'elements', 'heading', 'typography', 'fontSize'];
    const at = get(data, own) !== undefined ? own : get(data, all) !== undefined ? all : null;
    if (at === null) continue;
    const x = sizeAt(at);
    if (x === null) continue;
    if (x.problem || x.px === null) {
      if (!unwritten.has(key(at))) unwritten.set(key(at), { x, all: at === all, levels: [] });
      unwritten.get(key(at)).levels.push(n);
      continue;
    }
    use(...x.paths);
    if (x.approx) fluidUsed();
    const who = at === all ? `見出し ${n}（見出し全体の指定）` : `見出し ${n} `;
    put(`fontSize.h${n}`, x.value, `WordPress の${who}の文字サイズ${x.literal ? x.words : `（${x.words}）`}${approxWords(x)}`, x.paths, x.approx);
  }
  for (const { x, all, levels } of unwritten.values()) {
    const who = `見出し ${levels.join('・')}${all ? '（見出し全体の指定）' : ' '}の文字サイズ`;
    if (x.problem) tell('size', who, x.problem, '', [x.path]);
    else tell('size', `${who}${x.literal ? x.words : `（${x.words}）`}`, '割合（%）の大きさは写せないため、WebGenEngine の既定の大きさのままにします', '', x.paths);
  }
  const unusedSizes = sizePresets.filter((x) => !used.has(key(x.path)));
  if (unusedSizes.length > 0) {
    tell('size', `使わなかった文字サイズ: ${unusedSizes.map((x) => `「${x.name}」`).join('・')}`, 'WebGenEngine の文字サイズ（小さい文字・本文の文字・大きい文字と、見出し 1〜3）のどれにも当たらない大きさです', '', unusedSizes.map((x) => x.path));
  }

  // ---- spaces
  const SPACING = ['settings', 'spacing'];
  const sizesRaw = get(data, [...SPACING, 'spacingSizes']);
  const scale = get(data, [...SPACING, 'spacingScale']);
  let steps = [];
  if (Array.isArray(sizesRaw)) steps = sizesRaw.map((p, i) => ({ path: [...SPACING, 'spacingSizes', i], slug: str(p?.slug), name: shortName(str(p?.name) || str(p?.slug)), ...readLength(p?.size) }));
  else if (isObject(scale)) {
    steps = spacingFromScale(scale).map((p) => ({ path: [...SPACING, 'spacingScale'], generated: true, slug: p.slug, name: p.slug, ...readLength(p.size) }));
    if (steps.length > 0) use([...SPACING, 'spacingScale']);
  }
  const spaces = {};
  const gapRaw = get(data, ['styles', 'spacing', 'blockGap']);
  let gap = null;
  if (gapRaw !== undefined) {
    const ref = presetRef(gapRaw);
    const step = ref?.kind === 'spacing' ? steps.find((x) => x.slug === ref.slug) : null;
    gap = ref?.kind === 'spacing' ? (step && !step.problem ? { ...step, paths: [['styles', 'spacing', 'blockGap'], step.path] } : { problem: `余白の段階に無い値（${ref.slug}）を指しています` }) : { ...readLength(gapRaw), paths: [['styles', 'spacing', 'blockGap']] };
    if (gap.problem) {
      tell('space', 'ブロックの間隔', gap.problem, '詳細設定の余白「中」で入力してください。', [['styles', 'spacing', 'blockGap']]);
      gap = null;
    }
  }
  if (gap !== null) {
    use(...gap.paths);
    put('space.md', gap.value, `WordPress のブロックの間隔${approxWords(gap)}`, gap.paths, gap.approx);
  }
  const numeric = steps.length > 0 && steps.every((x) => /^\d+$/.test(x.slug));
  const wanted = SPACE_KEYS.filter((k) => k !== 'md' || gap === null);
  const pick = {};
  if (numeric) for (const k of wanted) pick[k] = steps.find((x) => x.slug === SPACE_SLUGS[k]);
  else {
    const ordered = steps.filter((x) => !x.problem && x.px !== null).sort((a, b) => a.px - b.px);
    wanted.forEach((k, n) => {
      pick[k] = ordered[n];
    });
  }
  for (const k of wanted) {
    const x = pick[k];
    if (x === undefined) continue;
    if (x.problem) {
      tell('space', `余白の段階「${x.name}」`, x.problem, '', [x.path]);
      continue;
    }
    use(x.path);
    spaces[x.slug] = k;
    put(`space.${k}`, x.value, `WordPress の余白の段階「${x.name}」${x.generated ? '（余白の比率から作った値）' : ''}${approxWords(x)}`, [x.path], x.approx);
  }
  const unusedSteps = steps.filter((x) => !x.generated && !used.has(key(x.path)) && !reported.has(key(x.path)));
  if (unusedSteps.length > 0) tell('space', `使わなかった余白の段階: ${unusedSteps.map((x) => `「${x.name}」`).join('・')}`, 'WebGenEngine の余白は 6 段階（ごく小〜最大）です', '', unusedSteps.map((x) => x.path));
  const pad = get(data, ['styles', 'spacing', 'padding']);
  if (pad !== undefined) tell('space', 'サイトの左右の余白', 'WebGenEngine では、セクションの左右の余白が余白「中」と共通です', '必要なら詳細設定で余白「中」を調整してください。', [['styles', 'spacing', 'padding']]);

  // ---- widths
  let normal = null;
  for (const [k, path, words] of [['normal', ['settings', 'layout', 'contentSize'], '本文の幅'], ['wide', ['settings', 'layout', 'wideSize'], '幅広の幅']]) {
    const raw = get(data, path);
    if (raw === undefined) continue;
    const l = readLength(raw);
    if (l.problem) {
      tell('space', `WordPress の${words}`, l.problem, '詳細設定の「幅と角」で入力してください。', [path]);
      continue;
    }
    use(path);
    put(`width.${k}`, l.value, `WordPress の${words}${approxWords(l)}`, [path], l.approx);
    if (k === 'normal') normal = l;
  }
  const narrowNow = readLength(current?.width?.narrow);
  if (normal !== null && normal.px !== null && narrowNow.px !== null && narrowNow.px !== undefined && narrowNow.px > normal.px) {
    put('width.narrow', normal.value, '本文の幅より広くならないように、本文の幅と同じにします');
  }

  // ---- the buttons' corners, the words' line height, the buttons' weight
  const radiusPath = get(data, [...BUTTON, 'border', 'radius']) !== undefined ? [...BUTTON, 'border', 'radius'] : get(data, [...BLOCK_BUTTON, 'border', 'radius']) !== undefined ? [...BLOCK_BUTTON, 'border', 'radius'] : null;
  if (radiusPath !== null) {
    let raw = get(data, radiusPath);
    if (isObject(raw)) {
      const corners = Object.values(raw);
      raw = corners.length > 0 && corners.every((c) => c === corners[0]) ? corners[0] : null;
    }
    const l = raw === null ? { problem: '4 隅の丸みが違うためインポートできません' } : readLength(raw);
    if (l.problem) tell('space', 'ボタンの角の丸み', l.problem, '詳細設定の「角の丸み」で入力してください。', [radiusPath]);
    else if (l.px === null) tell('space', `ボタンの角の丸み（${l.value}）`, '% の丸みは、カードなどにも効く WebGenEngine の角の丸みには使いませんでした', '', [radiusPath]);
    else if (l.px > MAX_RADIUS_PX) tell('space', `ボタンの角の丸み（${shortName(String(raw))}）`, '大きいため、カード・表などにも効く WebGenEngine の角の丸みには使いませんでした', '', [radiusPath]);
    else {
      use(radiusPath);
      put('radius', l.value, `WordPress のボタンの角の丸み${approxWords(l)}`, [radiusPath], l.approx);
    }
  }
  const lhPath = ['styles', 'typography', 'lineHeight'];
  const lh = get(data, lhPath);
  if (lh !== undefined) {
    const n = typeof lh === 'number' ? lh : typeof lh === 'string' && /^\d*\.?\d+$/.test(lh.trim()) ? Number(lh) : NaN;
    const r = Math.round(n * 100) / 100;
    if (Number.isFinite(r) && r >= 1 && r < 4) {
      use(lhPath);
      put('font.lineHeight', fmt(r), 'WordPress の本文の行間', [lhPath]);
    } else tell('element', `本文の行間（${valueWords(lh)}）`, 'WebGenEngine の行間は、単位の無い 1〜3.99 の数です', '詳細設定の「本文の行間」で入力してください。', [lhPath]);
  }
  const weightPath = get(data, [...BUTTON, 'typography', 'fontWeight']) !== undefined ? [...BUTTON, 'typography', 'fontWeight'] : get(data, [...BLOCK_BUTTON, 'typography', 'fontWeight']) !== undefined ? [...BLOCK_BUTTON, 'typography', 'fontWeight'] : null;
  if (weightPath !== null) {
    const w = String(get(data, weightPath)).trim().toLowerCase();
    const value = w === 'normal' ? '400' : w === 'bold' ? '700' : /^[1-9]00$/.test(w) ? w : null;
    if (value !== null) {
      use(weightPath);
      put('font.buttonWeight', value, 'WordPress のボタンの文字の太さ', [weightPath]);
    } else tell('element', `ボタンの文字の太さ（${valueWords(get(data, weightPath))}）`, 'WebGenEngine の太さは 100〜900 の 100 刻みです', '詳細設定の「ボタンの文字の太さ」で選んでください。', [weightPath]);
  }

  // ---- fonts: said, not written (theme-import.md §3.5)
  const FAMILIES = [...TYPO, 'fontFamilies'];
  const familyList = Array.isArray(get(data, FAMILIES)) ? get(data, FAMILIES) : [];
  const families = familyList.map((f, i) => ({ i, path: [...FAMILIES, i], slug: str(f?.slug), name: shortName(str(f?.name) || str(f?.slug)), stack: str(f?.fontFamily) }));
  const fontAt = (path) => {
    const raw = get(data, path);
    if (raw === undefined) return null;
    const ref = presetRef(raw);
    if (ref?.kind === 'font-family') {
      const f = families.find((x) => x.slug === ref.slug);
      if (f === undefined) return { problem: `フォントの一覧に無いフォント（${ref.slug}）を指しています`, path };
      return { stack: f.stack, words: f.name, paths: [path, [...f.path, 'fontFamily'], [...f.path, 'name'], [...f.path, 'slug']] };
    }
    return typeof raw === 'string' ? { stack: raw, words: stackNames(raw)[0] ?? raw, paths: [path] } : { problem: 'フォントの指定を読み取れません', path };
  };
  const fontsOut = [];
  const fontList = Array.isArray(fonts) ? fonts : null;
  const slots = [['body', '本文', [['styles', 'typography', 'fontFamily']]], ['heading', '見出し', [['styles', 'elements', 'heading', 'typography', 'fontFamily'], ['styles', 'elements', 'h1', 'typography', 'fontFamily']]]];
  let bodyFont = null;
  for (const [slot, words, paths] of slots) {
    const path = paths.find((p) => get(data, p) !== undefined);
    const found = path === undefined ? null : fontAt(path);
    if (found === null) {
      if (slot === 'heading' && bodyFont !== null) fontsOut.push({ ...bodyFont, slot, sameAsBody: true });
      continue;
    }
    if (found.problem) {
      tell('font', `${words}のフォント`, found.problem, '「フォント」の画面で選んでください。', [found.path]);
      continue;
    }
    use(...found.paths);
    const near = fontList === null ? { candidate: null, problem: null } : nearestFont(found.stack, fontList);
    const candidate = near.candidate === null ? null : { id: near.candidate.id, label: near.candidate.label, kind: near.candidate.kind };
    const same = candidate !== null && near.candidate.stack === (slot === 'body' ? current?.font?.body : current?.font?.heading ?? current?.font?.body);
    const one = { slot, words: shortName(found.words), candidate, basis: near.basis ?? null, problem: near.problem ?? null, same, sameAsBody: false };
    fontsOut.push(one);
    if (slot === 'body') bodyFont = one;
    if (near.problem) tell('font', `${words}のフォント「${shortName(found.words)}」`, near.problem, '「フォント」の画面で近いものを選んでください。', []);
  }
  for (const f of families) {
    const face = get(data, [...f.path, 'fontFace']);
    if (face !== undefined) tell('font', `「${f.name}」のフォントファイル`, 'テーマに同梱のフォントファイルはインポートしません', '近いフォントを「フォント」の画面で選んでください。', [[...f.path, 'fontFace']]);
  }

  // ---- the theme: each value checked alone in the default theme, as the screen checks a field
  const theme = plain(isObject(current) ? current : {});
  const changes = [];
  const same = [];
  const valueOf = (t, k) => {
    const [g, n] = k.split('.');
    const v = n === undefined ? t?.[g] : isObject(t?.[g]) ? t[g][n] : undefined;
    return typeof v === 'string' ? v : '';
  };
  const setIn = (t, k, value) => {
    const [g, n] = k.split('.');
    if (n === undefined) {
      t[g] = value;
      return t;
    }
    if (!isObject(t[g])) t[g] = {};
    if (value === '') delete t[g][n];
    else t[g][n] = value;
    return t;
  };
  const refused = (k, value) => {
    try {
      validateTheme(schema, setIn(plain(defaults), k, value));
      return false;
    } catch (e) {
      if (typeof e?.key !== 'string') throw e;
      return e.key === k;
    }
  };
  const sameValue = (k, a, b) => (k.startsWith('color.') ? a.toLowerCase() === b.toLowerCase() : a === b);
  for (const s of sets) {
    if (s.value !== '' && refused(s.key, s.value)) {
      s.paths.forEach((p) => used.delete(key(p)));
      tell('other', `${s.value}（設定名: ${s.key}）`, 'WebGenEngine のテーマの値の形にできませんでした', '詳細設定で入力してください。', s.paths);
      continue;
    }
    // A colour WordPress has nothing for, that the draft does not have either: nothing changes.
    const from = valueOf(theme, s.key);
    if (sameValue(s.key, from, s.value)) {
      same.push(s.key);
      continue;
    }
    setIn(theme, s.key, s.value);
    changes.push({ key: s.key, from, to: s.value, basis: s.basis, approx: s.approx, swatch: s.key.startsWith('color.') && s.value !== '' ? s.value : null });
  }

  // ---- everything else, reported (theme-import.md §4)
  reportRest(data, used, reported, tell);

  let refusal = null;
  try {
    validateTheme(schema, theme);
  } catch (e) {
    if (typeof e?.key !== 'string') throw e;
    refusal = { key: e.key, message: e.message };
  }
  return { theme, changes, same, fonts: fontsOut, report, roles, sizes, spaces, used: [...used], reported: [...reported], refusal };
}

// Every value of the input no part used, put in the report by where it is.
function reportRest(data, used, reported, tell) {
  const key = (path) => JSON.stringify(path);
  const covered = (path) => {
    if (path.length === 1 && META.includes(path[0])) return true;
    for (let n = 1; n <= path.length; n++) {
      const k = key(path.slice(0, n));
      if (used.has(k) || reported.has(k)) return true;
    }
    return false;
  };
  const leaves = [];
  const walk = (v, path) => {
    if (covered(path)) return;
    if (Array.isArray(v) && v.length > 0) v.forEach((x, i) => walk(x, [...path, i]));
    else if (isObject(v) && Object.keys(v).length > 0) Object.keys(v).forEach((k) => walk(v[k], [...path, k]));
    else leaves.push({ path, value: v });
  };
  Object.keys(data).forEach((k) => walk(data[k], [k]));

  // Each leaf to a bucket: [bucket, group, title builder input].
  const buckets = new Map();
  const add = (id, make, leaf) => {
    if (!buckets.has(id)) buckets.set(id, { make, leaves: [] });
    buckets.get(id).leaves.push(leaf);
  };
  for (const leaf of leaves) {
    const p = leaf.path;
    const at = (...xs) => xs.every((x, n) => x === undefined || p[n] === x);
    if (at('settings', 'color', 'gradients')) add('gradients', 'gradients', leaf);
    else if (at('settings', 'color', 'duotone')) add('duotone', 'duotone', leaf);
    else if (at('settings', 'typography', 'fontFamilies') && p.length > 3) add(`family:${p[3]}`, 'family', leaf);
    else if (at('settings', 'shadow')) add('shadow', 'shadow', leaf);
    else if (at('settings', 'custom')) add('custom', 'custom', leaf);
    else if (at('settings', 'blocks')) add('settingsBlocks', 'settingsBlocks', leaf);
    else if (at('settings')) add('editor', 'editor', leaf);
    else if (at('styles', 'blocks') && p.length > 2) add('blocks', 'blocks', leaf);
    else if (at('styles', 'elements') && p.length > 2) add(`element:${p[2]}`, 'element', leaf);
    else if (at('styles', 'variations')) add('variations', 'variations', leaf);
    else if (at('styles', 'css')) add('css', 'css', leaf);
    else if (at('styles') && p.length > 1) add(`styles:${p[1]}`, 'styles', leaf);
    else if (['customTemplates', 'templateParts', 'patterns'].includes(p[0])) add(`template:${p[0]}`, 'template', leaf);
    else add(`unknown:${p[0]}`, 'unknown', leaf);
  }
  const prefixes = (leaves, n) => {
    const seen = new Map();
    for (const l of leaves) seen.set(key(l.path.slice(0, n)), l.path.slice(0, n));
    return [...seen.values()];
  };
  const count = (leaves, n) => prefixes(leaves, n).length;
  for (const [id, { make, leaves: ls }] of buckets) {
    const paths = ls.map((l) => l.path);
    const props = (from) => {
      const byWords = new Map();
      for (const l of ls) {
        const words = propWords(l.path.slice(from));
        if (!byWords.has(words)) byWords.set(words, new Set());
        const v = valueWords(l.value);
        if (v !== '') byWords.get(words).add(v);
      }
      return [...byWords].slice(0, 8).map(([w, vs]) => (vs.size === 0 || vs.size > 3 ? w : `${w}（${[...vs].join('・')}）`)).join('・');
    };
    switch (make) {
      case 'gradients':
        tell('color', `グラデーション ${count(ls, 4)} 個`, 'WebGenEngine のテーマにはグラデーションがありません', '', paths);
        break;
      case 'duotone':
        tell('color', `デュオトーン ${count(ls, 4)} 個`, '画像の色の加工はインポートしません', '', paths);
        break;
      case 'family': {
        const f = get(data, ls[0].path.slice(0, 4));
        tell('font', `使わなかったフォント「${shortName(str(f?.name) || str(f?.slug))}」`, '本文と見出しのどちらにも使われていません', 'ブロックごとに使われていれば、そのブロックのスタイルとして下に表示されます。', paths);
        break;
      }
      case 'shadow':
        tell('other', '影の設定', 'WebGenEngine の影は、カードの影の有無だけです', '詳細設定の「カードの影」で選べます。', paths);
        break;
      case 'custom':
        tell('other', `テーマ独自の値 ${count(ls, 3)} 件（設定名: custom）`, 'テーマ独自の値はインポートしません', '', paths);
        break;
      case 'settingsBlocks':
        tell('editor', `ブロックごとの設定 ${count(ls, 3)} 件`, 'WordPress の編集画面でブロックに出す設定です。見た目には効きません', '', paths);
        break;
      case 'editor':
        tell('editor', `編集画面の設定（設定名: ${[...new Set(ls.map((l) => l.path.slice(1, 3).join('.')))].slice(0, 12).join('・')}）`, 'WordPress の編集画面の動きを決める設定です。見た目には効きません', '', paths);
        break;
      case 'blocks': {
        const names = prefixes(ls, 3).map((x) => x[2]);
        tell('block', `ブロック ${names.length} 種類（設定名: ${names.slice(0, 12).join('・')}${names.length > 12 ? ' など' : ''}）`, 'ブロックごとの見た目は、WebGenEngine では部品ごとに決まっています', 'ページのインポート（今後の版）で、部品の設定に対応するものは変換します。', paths);
        break;
      }
      case 'element': {
        const el = ls[0].path[2];
        tell('element', `${Object.hasOwn(ELEMENT_WORDS, el) ? ELEMENT_WORDS[el] : el}: ${props(3)}`, 'WebGenEngine ではまだテーマで変えられない項目です', '', paths);
        break;
      }
      case 'variations':
        tell('block', `ブロックのスタイル ${count(ls, 3)} 件`, 'ブロックのスタイル（セクションのスタイルなど）はインポートしません', '', paths);
        break;
      case 'css':
        tell('other', '追加 CSS', '公開ページに任意の CSS を入れないため、インポートしません', '', paths);
        break;
      case 'styles':
        tell('element', `ページ全体: ${props(1)}`, 'WebGenEngine ではまだテーマで変えられない項目です', '', paths);
        break;
      case 'template':
        tell('template', `テンプレート・パターン ${count(ls, 2)} 件（設定名: ${ls[0].path[0]}）`, 'テンプレート・パターンは、次の段階でヘッダー・フッターなどの変換に使います', '', paths);
        break;
      default:
        tell('other', `知らない項目（設定名: ${shortName(String(ls[0].path[0]))}）`, 'インポートしません', '', paths);
    }
  }
}

/**
 * Every leaf of $data not covered by $result's used and reported paths or the files' own information:
 * none when the report is whole (the tests' invariant, theme-import.md §4).
 */
export function uncoveredLeaves(data, result) {
  const done = new Set([...result.used, ...result.reported]);
  const out = [];
  const walk = (v, path) => {
    if (path.length === 1 && META.includes(path[0])) return;
    for (let n = 1; n <= path.length; n++) if (done.has(JSON.stringify(path.slice(0, n)))) return;
    if (Array.isArray(v) && v.length > 0) v.forEach((x, i) => walk(x, [...path, i]));
    else if (isObject(v) && Object.keys(v).length > 0) Object.keys(v).forEach((k) => walk(v[k], [...path, k]));
    else out.push(path);
  };
  Object.keys(isObject(data) ? data : {}).forEach((k) => walk(data[k], [k]));
  return out;
}

