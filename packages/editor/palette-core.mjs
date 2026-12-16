// The theme's colours for those who are not designers (docs/design/palettes.md): a few colour schemes to
// choose from, one main colour to pick, and how readable the words are on their grounds. Apart from the
// page, so the tests run it without a browser.
//
// Readable means WCAG 2.2 AA: words at least 4.5 : 1 against their ground (1.4.3), a line that tells a
// field apart at least 3 : 1 (1.4.11). Which colour is words on which ground is read from the published
// pages' stylesheet (packages/source/render/base.css): PAIRS below names each pair and where it is,
// including the colours base.css mixes itself (color-mix in srgb) and those it falls back to when the
// theme leaves an optional colour out. The server knows nothing of this: a theme is still only checked
// by the renderer's validateTheme, and a scheme is only a set of the theme's own colours.

import { words } from './words.mjs';

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const plain = (v) => JSON.parse(JSON.stringify(v));

/** The theme's colours this file knows (schema.json's theme.color and theme.colorOptional; the tests keep them the same). */
export const REQUIRED = ['text', 'background', 'subtle', 'primary', 'on-primary', 'inverse', 'on-inverse'];
export const COLOR_KEYS = [...REQUIRED, 'border', 'muted', 'notice', 'notice-border', 'alert', 'marker'];

// ------------------------------------------------------------ colours

/** A theme colour (#rgb, #rrggbb, #rrggbbaa) as { r, g, b, a } (0–255, alpha 0–1), or null. */
export function parseColor(value) {
  const m = typeof value === 'string' ? /^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/.exec(value) : null;
  if (m === null) return null;
  const h = m[1].length === 3 ? [...m[1]].map((c) => c + c).join('') : m[1];
  const n = (i) => parseInt(h.slice(i, i + 2), 16);
  return { r: n(0), g: n(2), b: n(4), a: h.length === 8 ? n(6) / 255 : 1 };
}

/** A colour as #rrggbb (its alpha left out). */
export function toHex(c) {
  const two = (v) => Math.round(Math.min(255, Math.max(0, v))).toString(16).padStart(2, '0');
  return `#${two(c.r)}${two(c.g)}${two(c.b)}`;
}

/**
 * CSS color-mix(in srgb, $a $share, $b) of two opaque colours: each channel mixed as it is written
 * (not in linear light), rounded to a whole value as a screen draws it.
 */
export function mix(a, b, share) {
  const ch = (k) => Math.round(a[k] * share + b[k] * (1 - share));
  return { r: ch('r'), g: ch('g'), b: ch('b'), a: 1 };
}

/** A colour with alpha drawn over an opaque ground. */
export const over = (c, ground) => (c.a >= 1 ? { ...c, a: 1 } : mix({ ...c, a: 1 }, ground, c.a));

/** The relative luminance of WCAG 2.2 (sRGB). */
export function luminance(c) {
  const lin = (v) => {
    const s = v / 255;
    return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
  };
  return 0.2126 * lin(c.r) + 0.7152 * lin(c.g) + 0.0722 * lin(c.b);
}

/** The contrast ratio of two opaque colours (1 to 21). */
export function contrast(a, b) {
  const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (hi + 0.05) / (lo + 0.05);
}

/** A ratio as the screen says it: one decimal, never rounded up past a limit it does not reach (4.47 is "4.4"). */
export const ratioWords = (ratio) => (Math.floor(ratio * 10) / 10).toFixed(1);

const WHITE = { r: 255, g: 255, b: 255, a: 1 };
/** The dark one of the two colours words on a main colour can take. */
export const DARK = '#14171c';

/**
 * The colour of words on $ground: white, or the dark one when that reads better (the one of the two
 * with the higher contrast). As #rrggbb.
 */
export function onColor(ground) {
  const g = typeof ground === 'string' ? parseColor(ground) : ground;
  if (g === null) return '#ffffff';
  const solid = over(g, WHITE);
  return contrast(WHITE, solid) >= contrast(parseColor(DARK), solid) ? '#ffffff' : DARK;
}

// HSL, for a colour made lighter or darker in the same hue (the main colour's suggestion).
function toHsl({ r, g, b }) {
  const [R, G, B] = [r / 255, g / 255, b / 255];
  const max = Math.max(R, G, B);
  const min = Math.min(R, G, B);
  const l = (max + min) / 2;
  if (max === min) return { h: 0, s: 0, l };
  const d = max - min;
  const s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
  const h = max === R ? (G - B) / d + (G < B ? 6 : 0) : max === G ? (B - R) / d + 2 : (R - G) / d + 4;
  return { h: h / 6, s, l };
}

function fromHsl({ h, s, l }) {
  if (s === 0) return { r: l * 255, g: l * 255, b: l * 255, a: 1 };
  const q = l < 0.5 ? l * (1 + s) : l + s - l * s;
  const p = 2 * l - q;
  const ch = (t) => {
    const u = t < 0 ? t + 1 : t > 1 ? t - 1 : t;
    if (u < 1 / 6) return p + (q - p) * 6 * u;
    if (u < 1 / 2) return q;
    if (u < 2 / 3) return p + (q - p) * (2 / 3 - u) * 6;
    return p;
  };
  return { r: ch(h + 1 / 3) * 255, g: ch(h) * 255, b: ch(h - 1 / 3) * 255, a: 1 };
}

/** $hex with its HSL lightness set to $l (0–1), as #rrggbb. */
export function withLightness(hex, l) {
  const c = parseColor(hex);
  return toHex(fromHsl({ ...toHsl(c), l }));
}

// ------------------------------------------------------------ where colours meet (base.css)

/** The colours the published pages draw, from the theme's colours ($colors: theme.color), as opaque colours; a colour that cannot be read is null. */
export function resolveColors(colors) {
  const c = isObject(colors) ? colors : {};
  const read = (k) => parseColor(c[k]);
  const background = read('background') && over(read('background'), WHITE);
  // Colours are drawn over the page's ground (an approximation for a colour with alpha set on another ground).
  const solid = (k) => (read(k) === null || background === null ? null : over(read(k), background));
  const out = {
    background,
    text: solid('text'),
    subtle: solid('subtle'),
    primary: solid('primary'),
    onPrimary: solid('on-primary'),
    inverse: solid('inverse'),
    onInverse: solid('on-inverse'),
  };
  // The optional colours, or what base.css uses where the theme leaves them out (rendering.md §4.1, §7.18.4).
  const optional = (k, fallback) => (Object.hasOwn(c, k) ? solid(k) : fallback());
  const both = (x, y, f) => (x === null || y === null ? null : f(x, y));
  out.muted = optional('muted', () => both(out.text, background, (t, b) => mix(t, b, 0.72)));
  out.notice = optional('notice', () => out.subtle);
  out.alert = optional('alert', () => both(parseColor('#d1242f'), out.text, (r, t) => mix(r, t, 0.75)));
  out.marker = optional('marker', () => both(parseColor('#ffd43b'), background, (y, b) => mix(y, b, 0.4)));
  return out;
}

// A colour of the theme with a fifth of it in the words of a coloured section (.wge-color on
// .wge-bg-primary / .wge-bg-inverse: --wge-ink-share 20%, rendering.md §7.18.3).
const ink = (k, on) => (c) => (c[k] && c[on] ? mix(c[k], c[on], 0.2) : null);
const role = (k) => (c) => c[k];
const tint = (k, share) => (c) => (c[k] && c.background ? mix(c[k], c.background, share) : null);
const toward = (k, to, share) => (c) => (c[k] && c[to] ? mix(c[k], c[to], share) : null);
// currentColor 6% over a ground (a stripe of a table, a disclosure's question under the pointer).
const stripe = (fg, ground) => toward(fg, ground, 0.06);

/**
 * Each pair of words and their ground on the published pages: its id, the words that name it on the
 * screen, the colours (functions of resolveColors' colours) and the least contrast (4.5 for words, 3
 * for a field's edge). The theme's colours it depends on are $uses (the suggestion for the main colour
 * fixes the pairs that use it).
 *
 * Words set large (a second-level heading, 19px bold and more) would need 3 : 1 only, but the same
 * pairs of colours are also small words (a link, a date, a card's badge), so every pair of words is
 * held to 4.5. Not here (docs/design/palettes.md §3.3): a link inside a column heading of the main
 * colour (Table head="primary"; the link takes the main colour on the main colour, whatever the
 * colours: rendering.md §7.18.5), words in a colour of the theme on a stripe of a section of the
 * main colour, lines only for looks (a card's edge, a heading's line, a notice's bar) and hover tints
 * lighter than those here.
 */
export const PAIRS = [
  // The page's own ground (and a card, a logo's frame, a form's field: the page's ground again).
  { id: 'text/background', words: words('palette.pair.text-background'), text: role('text'), ground: role('background'), uses: ['text', 'background'] },
  { id: 'primary/background', words: words('palette.pair.primary-background'), text: role('primary'), ground: role('background'), uses: ['primary', 'background'] },
  { id: 'muted/background', words: words('palette.pair.muted-background'), text: role('muted'), ground: role('background'), uses: ['muted', 'text', 'background'] },
  { id: 'alert/background', words: words('palette.pair.alert-background'), text: role('alert'), ground: role('background'), uses: ['alert', 'text', 'background'] },
  // A section of the light ground, a table's heading cells, a card's badge.
  { id: 'text/subtle', words: words('palette.pair.text-subtle'), text: role('text'), ground: role('subtle'), uses: ['text', 'subtle'] },
  { id: 'primary/subtle', words: words('palette.pair.primary-subtle'), text: role('primary'), ground: role('subtle'), uses: ['primary', 'subtle'] },
  { id: 'muted/subtle', words: words('palette.pair.muted-subtle'), text: role('muted'), ground: role('subtle'), uses: ['muted', 'text', 'background', 'subtle'] },
  { id: 'alert/subtle', words: words('palette.pair.alert-subtle'), text: role('alert'), ground: role('subtle'), uses: ['alert', 'text', 'subtle'] },
  // A notice (surface="notice").
  { id: 'text/notice', words: words('palette.pair.text-notice'), text: role('text'), ground: role('notice'), uses: ['text', 'notice', 'subtle'] },
  { id: 'primary/notice', words: words('palette.pair.primary-notice'), text: role('primary'), ground: role('notice'), uses: ['primary', 'notice', 'subtle'] },
  { id: 'muted/notice', words: words('palette.pair.muted-notice'), text: role('muted'), ground: role('notice'), uses: ['muted', 'text', 'background', 'notice', 'subtle'] },
  { id: 'alert/notice', words: words('palette.pair.alert-notice'), text: role('alert'), ground: role('notice'), uses: ['alert', 'text', 'notice', 'subtle'] },
  // A marker (Mark): the page's text, or the colour of the words it is in, or a link.
  { id: 'text/marker', words: words('palette.pair.text-marker'), text: role('text'), ground: role('marker'), uses: ['text', 'marker', 'background'] },
  { id: 'primary/marker', words: words('palette.pair.primary-marker'), text: role('primary'), ground: role('marker'), uses: ['primary', 'marker', 'background'] },
  { id: 'muted/marker', words: words('palette.pair.muted-marker'), text: role('muted'), ground: role('marker'), uses: ['muted', 'text', 'marker', 'background'] },
  { id: 'alert/marker', words: words('palette.pair.alert-marker'), text: role('alert'), ground: role('marker'), uses: ['alert', 'text', 'marker', 'background'] },
  // The main colour as a ground: a button, a section, the page one is on in a menu, a chosen filter, a
  // table's column headings. On a section of it, the button's colours swap (the same pair).
  { id: 'on-primary/primary', words: words('palette.pair.on-primary-primary'), text: role('onPrimary'), ground: role('primary'), uses: ['on-primary', 'primary'] },
  { id: 'muted-on-primary/primary', words: words('palette.pair.muted-on-primary-primary'), text: toward('onPrimary', 'primary', 0.85), ground: role('primary'), uses: ['on-primary', 'primary'] },
  { id: 'primary-ink/primary', words: words('palette.pair.primary-ink-primary'), text: ink('primary', 'onPrimary'), ground: role('primary'), uses: ['primary', 'on-primary'] },
  { id: 'muted-ink/primary', words: words('palette.pair.muted-ink-primary'), text: ink('muted', 'onPrimary'), ground: role('primary'), uses: ['muted', 'text', 'background', 'on-primary', 'primary'] },
  { id: 'alert-ink/primary', words: words('palette.pair.alert-ink-primary'), text: ink('alert', 'onPrimary'), ground: role('primary'), uses: ['alert', 'text', 'on-primary', 'primary'] },
  // The dark ground (inverse): a section, the page one is on in its menu.
  { id: 'on-inverse/inverse', words: words('palette.pair.on-inverse-inverse'), text: role('onInverse'), ground: role('inverse'), uses: ['on-inverse', 'inverse'] },
  { id: 'muted-on-inverse/inverse', words: words('palette.pair.muted-on-inverse-inverse'), text: toward('onInverse', 'inverse', 0.85), ground: role('inverse'), uses: ['on-inverse', 'inverse'] },
  { id: 'primary-ink/inverse', words: words('palette.pair.primary-ink-inverse'), text: ink('primary', 'onInverse'), ground: role('inverse'), uses: ['primary', 'on-inverse', 'inverse'] },
  { id: 'muted-ink/inverse', words: words('palette.pair.muted-ink-inverse'), text: ink('muted', 'onInverse'), ground: role('inverse'), uses: ['muted', 'text', 'background', 'on-inverse', 'inverse'] },
  { id: 'alert-ink/inverse', words: words('palette.pair.alert-ink-inverse'), text: ink('alert', 'onInverse'), ground: role('inverse'), uses: ['alert', 'text', 'on-inverse', 'inverse'] },
  // Tints of the main colour on the page: a table's title (and the list's links to its groups when
  // pointed at), and the row a link opened (with its links).
  { id: 'primary/tint8', words: words('palette.pair.primary-tint8'), text: role('primary'), ground: tint('primary', 0.08), uses: ['primary', 'background'] },
  { id: 'text/tint14', words: words('palette.pair.text-tint14'), text: role('text'), ground: tint('primary', 0.14), uses: ['text', 'primary', 'background'] },
  { id: 'primary/tint14', words: words('palette.pair.primary-tint14'), text: role('primary'), ground: tint('primary', 0.14), uses: ['primary', 'background'] },
  // A striped table's every other row (Table stripes="true") and a disclosure's question under the
  // pointer: the ground's own words, 6% of them over it. A cell holds words only (no Text), so a
  // section's quieter words (tone="muted") never stand on a stripe; words in a colour of the theme do
  // (Color), but on a section of the main colour they are left out (they do not reach 4.5 even with the
  // default theme: docs/design/palettes.md §3.3).
  { id: 'text/stripe', words: words('palette.pair.text-stripe'), text: role('text'), ground: stripe('text', 'background'), uses: ['text', 'background'] },
  { id: 'primary/stripe', words: words('palette.pair.primary-stripe'), text: role('primary'), ground: stripe('text', 'background'), uses: ['primary', 'text', 'background'] },
  { id: 'muted/stripe', words: words('palette.pair.muted-stripe'), text: role('muted'), ground: stripe('text', 'background'), uses: ['muted', 'text', 'background'] },
  { id: 'alert/stripe', words: words('palette.pair.alert-stripe'), text: role('alert'), ground: stripe('text', 'background'), uses: ['alert', 'text', 'background'] },
  { id: 'primary/subtle-stripe', words: words('palette.pair.primary-subtle-stripe'), text: role('primary'), ground: stripe('text', 'subtle'), uses: ['primary', 'text', 'subtle'] },
  { id: 'muted/subtle-stripe', words: words('palette.pair.muted-subtle-stripe'), text: role('muted'), ground: stripe('text', 'subtle'), uses: ['muted', 'text', 'background', 'subtle'] },
  { id: 'on-primary/primary-stripe', words: words('palette.pair.on-primary-primary-stripe'), text: role('onPrimary'), ground: stripe('onPrimary', 'primary'), uses: ['on-primary', 'primary'] },
  { id: 'on-inverse/inverse-stripe', words: words('palette.pair.on-inverse-inverse-stripe'), text: role('onInverse'), ground: stripe('onInverse', 'inverse'), uses: ['on-inverse', 'inverse'] },
  { id: 'primary-ink/inverse-stripe', words: words('palette.pair.primary-ink-inverse-stripe'), text: ink('primary', 'onInverse'), ground: stripe('onInverse', 'inverse'), uses: ['primary', 'on-inverse', 'inverse'] },
  { id: 'muted-ink/inverse-stripe', words: words('palette.pair.muted-ink-inverse-stripe'), text: ink('muted', 'onInverse'), ground: stripe('onInverse', 'inverse'), uses: ['muted', 'text', 'background', 'on-inverse', 'inverse'] },
  { id: 'alert-ink/inverse-stripe', words: words('palette.pair.alert-ink-inverse-stripe'), text: ink('alert', 'onInverse'), ground: stripe('onInverse', 'inverse'), uses: ['alert', 'text', 'on-inverse', 'inverse'] },
  // A form's field: its edge tells it apart from the page (1.4.11).
  { id: 'field-edge/background', words: words('palette.pair.field-edge-background'), line: true, text: toward('text', 'background', 0.6), ground: role('background'), uses: ['text', 'background'], min: 3 },
].map((p) => ({ min: 4.5, line: false, ...p }));

/**
 * How readable the theme's colours are: every pair with its ratio (null when a colour it needs cannot
 * be read), the pairs below their least (plus $margin), and the colours of the theme that could not be
 * read (their keys: a required one missing or not a colour, an optional one written but not a colour).
 */
export function readability(colors, margin = 0) {
  const c = resolveColors(colors);
  const given = isObject(colors) ? colors : {};
  const unread = COLOR_KEYS.filter((k) => (REQUIRED.includes(k) || Object.hasOwn(given, k)) && parseColor(given[k]) === null);
  const pairs = PAIRS.map((p) => {
    const t = p.text(c);
    const g = p.ground(c);
    const ratio = t === null || g === null ? null : contrast(t, g);
    return { ...p, ratio, ok: ratio === null ? null : ratio >= p.min + margin };
  });
  return { pairs, failing: pairs.filter((p) => p.ok === false), unread };
}

/** A pair below its least, in words: "メインカラーの背景の上の文字（…）が読みにくい（2.8 : 1。4.5 以上が目安）". */
export function failureWords(p) {
  return words(p.line ? 'palette.failure.line' : 'palette.failure.text', {
    words: p.words, ratio: ratioWords(p.ratio), min: p.min,
  });
}

// ------------------------------------------------------------ schemes

// The colours a scheme makes from its main colour, so that they follow it when the main colour is
// changed. Each kind of scheme (KINDS) makes them its own way, each a function of the main colour and
// the page's ground (p, bg). On a white page: the words, a light ground and the lines in a little of
// its hue, and a dark ground of it; the page's ground is the theme's own.
const NEAR_BLACK = parseColor('#15171b');
const DEEP = parseColor('#0d0f12');
const BLACK = parseColor('#000000');
// A dark page: a ground of near black and words of near white, each with a little of the main colour.
const NIGHT = parseColor('#16191e');
const DAY = parseColor('#eef0f3');
// The two colours base.css makes for a light page (rendering.md §7.18.4) read poorly on a dark one: a
// dark scheme writes them, a light red and a marker of a little yellow on the dark ground.
const LIGHT_RED = parseColor('#ff8a80');
const YELLOW = parseColor('#ffd43b');

export const DERIVED = {
  text: (p) => mix(p, NEAR_BLACK, 0.08),
  subtle: (p, bg) => mix(p, bg, 0.07),
  border: (p, bg) => mix(p, bg, 0.18),
  inverse: (p) => mix(p, DEEP, 0.3),
};

const darkText = (p) => mix(p, DAY, 0.06);

/**
 * The kinds of schemes (docs/design/palettes.md §2): a white page, a page of a pale colour, and a dark
 * page. $derive gives the colours a scheme of the kind makes from its main colour; a kind whose page is
 * made from it too has `background` (the ground is then the first colour made, and the others are made
 * on it). A scheme's kind is not saved: it is read again from the colours (kindOf).
 */
export const KINDS = [
  { id: 'white', name: words('palette.kind.white'), derive: DERIVED },
  {
    id: 'pale',
    name: words('palette.kind.pale'),
    derive: {
      background: (p) => mix(p, WHITE, 0.06),
      text: DERIVED.text,
      subtle: (p, bg) => mix(p, bg, 0.08),
      border: (p, bg) => mix(p, bg, 0.2),
      inverse: DERIVED.inverse,
    },
  },
  {
    id: 'dark',
    name: words('palette.kind.dark'),
    derive: {
      background: (p) => mix(p, NIGHT, 0.05),
      text: darkText,
      // On a dark page the "light" ground is a little lighter than the page, and the "dark" one darker.
      subtle: (p, bg) => mix(p, bg, 0.1),
      border: (p, bg) => mix(p, bg, 0.3),
      inverse: (p) => mix(p, BLACK, 0.06),
      alert: (p) => mix(LIGHT_RED, darkText(p), 0.85),
      marker: (p, bg) => mix(YELLOW, bg, 0.18),
    },
  },
];
const kindById = (id) => KINDS.find((k) => k.id === id) ?? KINDS[0];

/**
 * The schemes offered (docs/design/palettes.md §2): the default theme's colours, and schemes made from
 * one main colour each, of the three kinds. The optional colours a scheme does not name are taken out
 * of the theme when it is chosen (base.css then uses its own, which follow the scheme's).
 */
export const PALETTES = [
  { id: 'standard', kind: 'white', name: words('palette.scheme.standard.name'), note: words('palette.scheme.standard.note'), colors: { text: '#1f2328', background: '#ffffff', subtle: '#f3f4f6', primary: '#0b57d0', 'on-primary': '#ffffff', inverse: '#1f2328', 'on-inverse': '#ffffff' } },
  { id: 'blue', kind: 'white', name: words('palette.scheme.blue'), primary: '#1559b7' },
  { id: 'navy', kind: 'white', name: words('palette.scheme.navy'), primary: '#233f7a' },
  { id: 'green', kind: 'white', name: words('palette.scheme.green'), primary: '#17693b' },
  { id: 'brown', kind: 'white', name: words('palette.scheme.brown'), primary: '#7c4f22' },
  { id: 'red', kind: 'white', name: words('palette.scheme.red'), primary: '#b3202f' },
  { id: 'orange', kind: 'white', name: words('palette.scheme.orange'), primary: '#9a4000' },
  { id: 'purple', kind: 'white', name: words('palette.scheme.purple'), primary: '#653a9b' },
  { id: 'ink', kind: 'white', name: words('palette.scheme.ink.name'), note: words('palette.scheme.ink.note'), primary: '#33373d' },
  { id: 'pale-blue', kind: 'pale', name: words('palette.scheme.pale-blue'), primary: '#1559b7' },
  { id: 'pale-green', kind: 'pale', name: words('palette.scheme.pale-green'), primary: '#17693b' },
  { id: 'pale-pink', kind: 'pale', name: words('palette.scheme.pale-pink'), primary: '#a3245a' },
  { id: 'pale-purple', kind: 'pale', name: words('palette.scheme.pale-purple'), primary: '#653a9b' },
  { id: 'dark-blue', kind: 'dark', name: words('palette.scheme.dark-blue'), primary: '#8ab4f8' },
  { id: 'dark-green', kind: 'dark', name: words('palette.scheme.dark-green'), primary: '#7fd1a0' },
  { id: 'dark-orange', kind: 'dark', name: words('palette.scheme.dark-orange'), primary: '#ffb26b' },
  { id: 'dark-gray', kind: 'dark', name: words('palette.scheme.dark-gray'), primary: '#c4c8ce' },
];

/** The colours a scheme sets (theme.color, #rrggbb): its own, or those made from its main colour. */
export function paletteColors(palette) {
  if (isObject(palette.colors)) return { ...palette.colors };
  return colorsFromMain(kindById(palette.kind), palette.primary);
}

function colorsFromMain(kind, primary) {
  const p = parseColor(primary);
  const d = kind.derive;
  const bg = d.background ? d.background(p) : WHITE;
  const out = {
    text: toHex(d.text(p, bg)),
    background: toHex(bg),
    subtle: toHex(d.subtle(p, bg)),
    primary: toHex(p),
    'on-primary': onColor(p),
    inverse: toHex(d.inverse(p, bg)),
    'on-inverse': onColor(d.inverse(p, bg)),
    border: toHex(d.border(p, bg)),
  };
  for (const k of ['alert', 'marker']) if (d[k]) out[k] = toHex(d[k](p, bg));
  return out;
}

/**
 * The kind of scheme the theme's colours were made as, from their main colour: the kind whose page's
 * ground is the one that main colour makes; else a white page (whose ground is the theme's own).
 */
function kindOf(colors, p) {
  const bg = colors.background;
  // A white page is a white page's scheme first: a main colour of channels 247 and more makes a pale
  // ground that rounds to white too, and the page would turn pale at the next main colour.
  if (same(bg, '#ffffff')) return KINDS[0];
  return KINDS.find((k) => k.derive.background && same(bg, toHex(k.derive.background(p)))) ?? KINDS[0];
}


/** The theme with a scheme's colours: those it names set, the optional ones it does not taken out; everything else as it was. */
export function withPalette(theme, palette) {
  const next = plain(theme ?? {});
  const colors = paletteColors(palette);
  const old = isObject(next.color) ? next.color : {};
  // A colour name this screen does not know (a newer schema's) is kept.
  const kept = Object.fromEntries(Object.entries(old).filter(([k]) => !COLOR_KEYS.includes(k)));
  next.color = { ...kept, ...colors };
  return next;
}

const same = (a, b) => typeof a === 'string' && typeof b === 'string' && parseColor(a) !== null && parseColor(b) !== null && toHex(parseColor(a)) === toHex(parseColor(b)) && parseColor(a).a === parseColor(b).a;

/**
 * The theme with a new main colour ($hex, #rrggbb): the words on it white or dark, whichever reads
 * better, and the colours made from the old main colour (a scheme's words, light ground, lines and dark
 * ground; the page's ground of a pale or dark scheme, and a dark one's warning and marker) made again
 * from the new one, the way its kind makes them. A colour chosen by hand stays.
 */
export function withMainColor(theme, hex) {
  const next = plain(theme ?? {});
  const colors = isObject(next.color) ? next.color : {};
  const oldP = parseColor(colors.primary);
  const oldBg = parseColor(colors.background);
  const p = parseColor(hex);
  if (p === null) return next;
  if (oldP !== null && oldBg !== null && oldBg.a >= 1 && oldP.a >= 1) {
    const d = kindOf(colors, oldP).derive;
    // A page whose ground was made from the main colour: made again first, the others on it.
    const bg = d.background ? d.background(p) : oldBg;
    if (d.background) colors.background = toHex(bg);
    const followed = new Set();
    for (const [k, make] of Object.entries(d)) {
      if (k === 'background' || !same(colors[k], toHex(make(oldP, oldBg)))) continue;
      colors[k] = toHex(make(p, bg));
      followed.add(k);
    }
    // The words on a dark ground that followed: white or dark again, if they were what it gave.
    if (followed.has('inverse') && same(colors['on-inverse'], onColor(d.inverse(oldP, oldBg)))) colors['on-inverse'] = onColor(d.inverse(p, bg));
  }
  colors.primary = toHex(p);
  colors['on-primary'] = onColor(p);
  next.color = colors;
  return next;
}

/**
 * Which scheme the theme's colours are: { palette, mainChanged: false } for a scheme as it is, or
 * { palette: null, mainChanged: true, from } when they are a scheme with another main colour chosen on
 * this screen ($from: every scheme they could have been made from, as the schemes made from a main
 * colour are all the same but for it); null when they are neither (chosen by hand).
 */
export function paletteOf(theme) {
  const colors = isObject(theme?.color) ? theme.color : null;
  if (colors === null) return null;
  const equal = (a) => {
    const keys = new Set([...Object.keys(a.color), ...Object.keys(colors)].filter((k) => COLOR_KEYS.includes(k)));
    return [...keys].every((k) => (a.color[k] === undefined && colors[k] === undefined) || same(a.color[k], colors[k]));
  };
  const exact = PALETTES.find((palette) => equal(withPalette({}, palette)));
  if (exact !== undefined) return { palette: exact, mainChanged: false };
  const p = parseColor(colors.primary);
  const from = p === null ? [] : PALETTES.filter((palette) => equal(withMainColor(withPalette({}, palette), toHex(p))));
  return from.length > 0 ? { palette: null, mainChanged: true, from } : null;
}

/**
 * How much above its least a pair is held when another main colour is suggested: a browser mixes the
 * colours base.css mixes without rounding each step, and measured them up to 0.01 lower than here
 * (palettes.md §5).
 */
export const SUGGESTION_MARGIN = 0.05;

/**
 * What makes every pair the main colour is in readable, the nearest to what the theme has: the main
 * colour as it is with the words on it chosen again (sameColor), else one of the same hue, lighter or
 * darker (what the main colour then does to the other colours is as withMainColor). { color, sameColor,
 * darker, failing: the pairs it fixes, theme: the theme with it }; null when those pairs read already,
 * the main colour cannot be read, or no lightness makes them read.
 */
export function mainColorSuggestion(theme) {
  const colors = isObject(theme?.color) ? theme.color : {};
  const p = parseColor(colors.primary);
  if (p === null) return null;
  const mine = PAIRS.filter((x) => x.uses.includes('primary') || x.uses.includes('on-primary'));
  const failingWith = (t, margin = 0) => {
    const ids = new Set(readability(t.color, margin).failing.map((x) => x.id));
    return mine.filter((x) => ids.has(x.id));
  };
  const now = failingWith(theme);
  if (now.length === 0) return null;
  const hex = toHex(p);
  const start = toHsl(p).l;
  const tryWith = (color, margin) => {
    const t = withMainColor(theme, color);
    return failingWith(t, margin).length === 0 ? t : null;
  };
  // The main colour as it is needs no margin: it is the one chosen, and the browser draws it as it is.
  const same = tryWith(hex, 0);
  if (same !== null) return { color: hex, sameColor: true, darker: false, failing: now, theme: same };
  const step = 0.005;
  for (let i = 1; i * step <= 1; i++) {
    for (const l of [start - i * step, start + i * step]) {
      if (l < 0 || l > 1) continue;
      const color = withLightness(hex, l);
      const t = tryWith(color, SUGGESTION_MARGIN);
      if (t !== null) return { color, sameColor: false, darker: l < start, failing: now, theme: t };
    }
  }
  return null;
}

// ------------------------------------------------------------ looks chosen by name

/**
 * The headings' looks (theme.decor, rendering.md §4.1, classic-theme-import.md §3.7.9), each chosen from
 * its values: a value the theme leaves out is the look's default (plain); choosing the default takes the
 * value out. Their words are the detailed fields' (theme-core.mjs), shorter.
 */
export const DECOR_CHOICES = [
  { key: 'heading2', fallback: 'plain', words: words('palette.decor.heading2.label'), hint: words('palette.decor.heading2.hint'),
    choices: [['plain', words('theme-ui.decor.heading2.plain')], ['rule', words('theme-ui.decor.heading2.rule')], ['band', words('theme-ui.decor.heading2.band')], ['bar', words('theme-ui.decor.heading2.bar')]] },
  { key: 'heading3', fallback: 'plain', words: words('palette.decor.heading3.label'), hint: words('palette.decor.heading3.hint'),
    choices: [['plain', words('theme-ui.decor.heading3.plain')], ['rule', words('theme-ui.decor.heading3.rule')], ['bar', words('theme-ui.decor.heading3.bar')]] },
];

/** The value of a look chosen from its values in the theme (its default when left out or not one of them). */
export function decorChoice(theme, choice) {
  const v = isObject(theme?.decor) ? theme.decor[choice.key] : undefined;
  return choice.choices.some(([x]) => x === v) ? v : choice.fallback;
}

/** The theme with a look chosen (the default taken out, and decor with it when it is left empty). */
export function withDecorChoice(theme, choice, value) {
  return withDecor(theme, choice.key, value, choice.fallback);
}

/**
 * The two looks with two values (theme.decor, rendering.md §4.1) as one tick each: the value it means
 * when ticked and when not. A value the theme leaves out is the look's default (shadow soft, header
 * static); a tick that means the default takes the value out.
 */
export const DECOR_TICKS = [
  { key: 'shadow', on: 'soft', off: 'none', fallback: 'soft', words: words('palette.decor.shadow.label'), hint: words('palette.decor.shadow.hint') },
  { key: 'header', on: 'sticky', off: 'static', fallback: 'static', words: words('palette.decor.header.label'), hint: words('palette.decor.header.hint') },
];

/** Whether a look is ticked in the theme. */
export function decorTicked(theme, tick) {
  const v = isObject(theme?.decor) && typeof theme.decor[tick.key] === 'string' ? theme.decor[tick.key] : tick.fallback;
  return v === tick.on;
}

/** The theme with a look ticked or not (the default value taken out, and decor with it when it is left empty). */
export function withDecorTick(theme, tick, on) {
  return withDecor(theme, tick.key, on ? tick.on : tick.off, tick.fallback);
}

function withDecor(theme, key, value, fallback) {
  const next = plain(theme ?? {});
  const decor = isObject(next.decor) ? next.decor : {};
  if (value === fallback) delete decor[key];
  else decor[key] = value;
  if (Object.keys(decor).length === 0) delete next.decor;
  else next.decor = decor;
  return next;
}
