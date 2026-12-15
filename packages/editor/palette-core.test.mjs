import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRenderer, validateTheme } from '../source/js/render.mjs';
import {
  COLOR_KEYS, contrast, DARK, DECOR_CHOICES, DECOR_TICKS, decorChoice, decorTicked, DERIVED, failureWords, KINDS, luminance, mainColorSuggestion, mix, onColor, PAIRS, paletteColors, paletteOf, PALETTES,
  parseColor, ratioWords, readability, REQUIRED, resolveColors, SUGGESTION_MARGIN, toHex, withDecorChoice, withDecorTick, withLightness, withMainColor, withPalette,
} from './palette-core.mjs';
import { themeGroups } from './theme-core.mjs';

const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
const defaults = JSON.parse(readFileSync(new URL('../source/theme.default.json', import.meta.url), 'utf8'));
const baseCss = readFileSync(new URL('../source/render/base.css', import.meta.url), 'utf8');
const c = (hex) => parseColor(hex);

test('luminance and contrast give the values WCAG gives', () => {
  assert.equal(contrast(c('#000000'), c('#ffffff')), 21);
  assert.equal(contrast(c('#ffffff'), c('#ffffff')), 1);
  assert.equal(luminance(c('#ffffff')), 1);
  assert.equal(luminance(c('#000000')), 0);
  // The grey that is just enough on white, and the one just under (a well-known pair).
  assert.equal(contrast(c('#767676'), c('#ffffff')).toFixed(2), '4.54');
  assert.equal(contrast(c('#777777'), c('#ffffff')).toFixed(2), '4.48');
  // The order of the two does not matter.
  assert.equal(contrast(c('#ffffff'), c('#0b57d0')), contrast(c('#0b57d0'), c('#ffffff')));
  // Below 0.04045 a channel is linear.
  assert.equal(luminance(c('#0a0a0a')), (10 / 255) / 12.92);
});

test('a ratio is said with one decimal, never rounded up to a limit', () => {
  assert.equal(ratioWords(4.47), '4.4');
  assert.equal(ratioWords(4.5), '4.5');
  assert.equal(ratioWords(2.849), '2.8');
  assert.equal(ratioWords(21), '21.0');
});

test('colours: the forms a theme takes, mixing as color-mix in srgb does', () => {
  assert.deepEqual(c('#abc'), { r: 0xaa, g: 0xbb, b: 0xcc, a: 1 });
  assert.deepEqual(c('#AABBCC'), { r: 0xaa, g: 0xbb, b: 0xcc, a: 1 });
  assert.equal(c('#aabbcc80').a, 0x80 / 255);
  for (const bad of ['red', '#abcd', '#12345', '', null, 'rgb(0,0,0)', '#0b57d0 ']) assert.equal(parseColor(bad), null, String(bad));
  assert.equal(toHex(mix(c('#000000'), c('#ffffff'), 0.5)), '#808080');
  assert.equal(toHex(mix(c('#0b57d0'), c('#ffffff'), 1)), '#0b57d0');
  // The fallbacks base.css uses, as rendering.md §7.18.4 measured them for the default theme.
  const r = resolveColors(defaults.color);
  assert.equal(toHex(r.alert), '#a5242d');
  assert.equal(toHex(r.marker), '#ffeeb1');
  assert.equal(toHex(r.muted), toHex(mix(c('#1f2328'), c('#ffffff'), 0.72)));
  assert.equal(toHex(r.notice), '#f3f4f6', 'a notice without its own ground has the light ground');
  // A colour with alpha is drawn over the page's ground.
  assert.equal(toHex(resolveColors({ ...defaults.color, subtle: '#00000080' }).subtle), '#7f7f7f');
});

test('the colours this file knows are the ones schema.json gives', () => {
  assert.deepEqual(REQUIRED, schema.theme.color);
  assert.deepEqual(COLOR_KEYS, [...schema.theme.color, ...schema.theme.colorOptional]);
  for (const p of PAIRS) for (const k of p.uses) assert.ok(COLOR_KEYS.includes(k), `${p.id} uses ${k}`);
  assert.equal(new Set(PAIRS.map((p) => p.id)).size, PAIRS.length, 'ids are unique');
  for (const p of PAIRS) {
    assert.match(p.words, /[぀-ヿ一-鿿]/, `${p.id} is said in Japanese`);
    assert.ok(p.min === 4.5 || (p.line && p.min === 3), `${p.id}: words 4.5, a field's edge 3`);
  }
});

// Every colour base.css gives words and grounds, and what checks it. When base.css uses a new one, this
// fails: add the pairs it makes to PAIRS (or say here why it is left out), then change this list.
test('base.css: every colour of words and of grounds is one PAIRS knows', () => {
  const css = baseCss.replace(/\/\*[\s\S]*?\*\//g, '');
  const found = { color: new Set(), background: new Set() };
  for (const m of css.matchAll(/(?:^|[;{\s])(color|background|background-color)\s*:\s*([^;}]+)/g)) {
    const value = m[2].trim();
    if (/wge-color|currentColor|wge-ink/.test(value)) found[m[1] === 'color' ? 'color' : 'background'].add(value);
  }
  const known = {
    color: {
      'var(--wge-color-text)': 'text/*',
      'var(--wge-color-primary)': 'primary/*',
      'var(--wge-color-muted, color-mix(in srgb, var(--wge-color-text) 72%, var(--wge-color-background)))': 'muted/*',
      'var(--wge-color-on-primary)': 'on-primary/primary',
      'var(--wge-color-on-inverse)': 'on-inverse/inverse',
      'var(--wge-color-inverse)': 'the dark ground on its words (a menu, a filter on the dark section): on-inverse/inverse',
      'color-mix(in srgb, var(--wge-color-on-primary) 85%, var(--wge-color-primary))': 'muted-on-primary/primary',
      'color-mix(in srgb, var(--wge-color-on-inverse) 85%, var(--wge-color-inverse))': 'muted-on-inverse/inverse',
      'color-mix(in srgb, var(--wge-ink) var(--wge-ink-share, 100%), var(--wge-ink-ground, transparent))': '*-ink/primary, *-ink/inverse, and the colour itself on the page',
      'var(--wge-ink)': 'the colour itself in a marker: */marker',
    },
    background: {
      'var(--wge-color-background)': '*/background',
      'var(--wge-color-subtle)': '*/subtle',
      'var(--wge-color-primary)': '*/primary',
      'var(--wge-color-inverse)': '*/inverse',
      'var(--wge-color-on-primary)': 'the main colour on its words (a button on a section of it): on-primary/primary',
      'var(--wge-color-on-inverse)': 'the dark ground on its words: on-inverse/inverse',
      'var(--wge-color-notice, var(--wge-color-subtle))': '*/notice',
      'var(--wge-color-marker, color-mix(in srgb, #ffd43b 40%, var(--wge-color-background)))': '*/marker',
      'color-mix(in srgb, var(--wge-color-primary) 8%, var(--wge-color-background))': 'primary/tint8; a heading on its band (decor heading2=band) in the text colour, lighter than 14%: text/tint14 holds for it',
      'color-mix(in srgb, var(--wge-color-primary) 14%, transparent)': 'text/tint14, primary/tint14',
      'color-mix(in srgb, var(--wge-color-primary) 10%, var(--wge-color-background))': 'lighter than 14%: primary/tint14 holds for it',
      'color-mix(in srgb, var(--wge-color-primary) 6%, var(--wge-color-background))': 'lighter than 14%: text/tint14, primary/tint14 hold for it',
      'color-mix(in srgb, currentColor 6%, transparent)': '*/stripe, */subtle-stripe, */primary-stripe, */inverse-stripe',
    },
  };
  assert.deepEqual([...found.color].sort(), Object.keys(known.color).sort());
  assert.deepEqual([...found.background].sort(), Object.keys(known.background).sort());
  // Each pair named there is one of PAIRS (a * stands for any name).
  const ids = PAIRS.map((p) => p.id);
  const said = [...Object.values(known.color), ...Object.values(known.background)];
  for (const words of said) {
    for (const [named] of words.matchAll(/[a-z*][a-z0-9*-]*\/[a-z*][a-z0-9*-]*/g)) {
      const re = new RegExp(`^${named.replace(/\*/g, '[a-z0-9-]+')}$`);
      assert.ok(ids.some((id) => re.test(id)), `${named} is a pair`);
    }
  }
  // And the other way: every ground of PAIRS is one base.css draws.
  for (const id of ids) {
    const ground = id.split('/')[1];
    assert.ok(said.some((s) => s.includes(`/${ground}`)), `${id}: its ground is in base.css`);
  }
  // The names base.css gives the theme's colours are the ones schema.json gives.
  const names = new Set([...css.matchAll(/--wge-color-([a-z-]+)/g)].map((m) => m[1]));
  assert.deepEqual([...names].sort(), [...COLOR_KEYS].sort());
});

test('the standard scheme is the default theme\'s colours', () => {
  const standard = PALETTES.find((p) => p.id === 'standard');
  assert.deepEqual(paletteColors(standard), defaults.color);
  assert.equal(PALETTES[0], standard, 'first');
});

test('every scheme × every pair is WCAG 2.2 AA, and the renderer takes every scheme', () => {
  assert.deepEqual(KINDS.map((k) => k.id), ['white', 'pale', 'dark']);
  for (const kind of KINDS) {
    const n = PALETTES.filter((p) => p.kind === kind.id).length;
    assert.ok(n >= 4 && n <= 9, `${kind.id}: a few schemes (${n})`);
    assert.match(kind.name, /[぀-ヿ一-鿿]/);
  }
  assert.ok(PALETTES.every((p) => KINDS.some((k) => k.id === p.kind)), 'every scheme is of a kind');
  let checked = 0;
  for (const p of PALETTES) {
    assert.match(p.name, /[぀-ヿ一-鿿]/);
    const theme = withPalette(defaults, p);
    validateTheme(schema, theme);
    const r = readability(theme.color);
    assert.deepEqual(r.unread, [], p.id);
    for (const pair of r.pairs) {
      assert.notEqual(pair.ratio, null, `${p.id} ${pair.id}`);
      assert.ok(pair.ratio >= pair.min, `${p.id} ${pair.id}: ${pair.ratio.toFixed(2)} < ${pair.min}`);
      checked++;
    }
    // A scheme made from a main colour: the words on it are white or dark, whichever reads better.
    const colors = paletteColors(p);
    for (const k of REQUIRED) assert.match(colors[k], /^#[0-9a-f]{6}$/, `${p.id} ${k}`);
  }
  assert.equal(checked, PALETTES.length * PAIRS.length);
  assert.equal(new Set(PALETTES.map((p) => p.id)).size, PALETTES.length);
  assert.equal(new Set(PALETTES.map((p) => JSON.stringify(paletteColors(p)))).size, PALETTES.length, 'each has its own colours');
  // Within a kind each has its own main colour (a pale scheme may share one with a white scheme).
  for (const kind of KINDS) {
    const of = PALETTES.filter((p) => p.kind === kind.id);
    assert.equal(new Set(of.map((p) => paletteColors(p).primary)).size, of.length, kind.id);
  }
});

test('the kinds: a white page, a page of a little of the main colour, a dark page that writes its warning and marker', () => {
  const lum = (hex) => luminance(c(hex));
  const renderer = (colors) => createRenderer(schema, { ...defaults, color: colors }, baseCss);
  for (const p of PALETTES) {
    const colors = paletteColors(p);
    const dark = p.kind === 'dark';
    // The page's words are lighter than its ground only on a dark page, and the published stylesheet
    // then asks the browser for its dark parts (rendering.md §4.1).
    assert.equal(lum(colors.background) < lum(colors.text), dark, p.id);
    assert.equal(renderer(colors).stylesheet({}).includes('\n  color-scheme: dark;\n'), dark, `${p.id}: color-scheme`);
    if (p.kind === 'white') assert.equal(colors.background, '#ffffff', p.id);
    if (p.kind === 'pale') {
      // A pale ground: lighter than its light ground, not white, still a light page.
      assert.notEqual(colors.background, '#ffffff', p.id);
      assert.ok(lum(colors.background) > lum(colors.subtle) && lum(colors.background) > 0.85, p.id);
    }
    if (dark) {
      // The light ground of a dark page is a little lighter than the page, its dark ground darker.
      assert.ok(lum(colors.subtle) > lum(colors.background) && lum(colors.inverse) < lum(colors.background), p.id);
      // base.css's warning and marker are for a light page (rendering.md §7.18.4): a dark scheme writes its own.
      assert.match(colors.alert, /^#[0-9a-f]{6}$/, p.id);
      assert.match(colors.marker, /^#[0-9a-f]{6}$/, p.id);
      // The marker still stands out from the page.
      assert.ok(contrast(c(colors.marker), c(colors.background)) >= 1.4, `${p.id}: marker`);
    } else {
      assert.ok(!Object.hasOwn(colors, 'alert') && !Object.hasOwn(colors, 'marker'), p.id);
    }
  }
  // The default theme's stylesheet is as it was (no color-scheme).
  assert.ok(!renderer(defaults.color).stylesheet({}).includes('color-scheme'));
});

test('the words on a main colour: white, or the dark one where that reads better', () => {
  assert.equal(onColor('#0b57d0'), '#ffffff');
  assert.equal(onColor('#000000'), '#ffffff');
  assert.equal(onColor('#ffd400'), DARK);
  assert.equal(onColor('#ffffff'), DARK);
  for (const hex of ['#1e88e5', '#ff6600', '#00a040', '#888888', '#40c4ff', '#e91e63']) {
    const other = onColor(hex) === '#ffffff' ? DARK : '#ffffff';
    assert.ok(contrast(c(onColor(hex)), c(hex)) >= contrast(c(other), c(hex)), hex);
  }
});

test('choosing a scheme sets its colours, takes out the optional ones it does not name, and keeps the rest', () => {
  const theme = {
    ...structuredClone(defaults),
    color: { ...defaults.color, muted: '#555555', notice: '#fff7d6', 'notice-border': '#e0a800', alert: '#c00000', marker: '#ffe066', border: '#cccccc' },
    font: { ...defaults.font, heading: 'serif', stylesheet: 'https://fonts.example/css' },
    decor: { heading2: 'rule' },
    extra: 1,
  };
  theme.color.future = '#123456';
  const green = PALETTES.find((p) => p.id === 'green');
  const next = withPalette(theme, green);
  assert.deepEqual({ ...next.color, future: undefined }, { ...paletteColors(green), future: undefined });
  assert.equal(next.color.future, '#123456', 'a colour this screen does not know stays');
  for (const k of ['muted', 'notice', 'notice-border', 'alert', 'marker']) assert.ok(!Object.hasOwn(next.color, k), k);
  assert.deepEqual(next.font, theme.font);
  assert.deepEqual(next.decor, theme.decor);
  assert.equal(next.extra, 1);
  assert.equal(theme.color.muted, '#555555', 'the theme given is not changed');
  assert.deepEqual(paletteOf(next), { palette: green, mainChanged: false });
  // The standard scheme takes out the border the theme had.
  assert.ok(!Object.hasOwn(withPalette(theme, PALETTES[0]).color, 'border'));
});

test('a new main colour: the words on it, and the colours made from the old one, follow; those chosen by hand stay', () => {
  const blue = PALETTES.find((p) => p.id === 'blue');
  const theme = withPalette(defaults, blue);
  const next = withMainColor(theme, '#ffd400');
  const p = c('#ffd400');
  const bg = c('#ffffff');
  assert.equal(next.color.primary, '#ffd400');
  assert.equal(next.color['on-primary'], DARK);
  for (const k of Object.keys(DERIVED)) assert.equal(next.color[k], toHex(DERIVED[k](p, bg)), k);
  assert.equal(next.color['on-inverse'], onColor(DERIVED.inverse(p, bg)));
  // Every scheme of the kind made from a main colour could have been the one it was made from.
  const derived = PALETTES.filter((x) => typeof x.primary === 'string' && x.kind === 'white');
  assert.deepEqual(paletteOf(next), { palette: null, mainChanged: true, from: derived });
  // Chosen by hand: the light ground stays, and the scheme is no longer one of the list.
  const hand = withMainColor({ ...theme, color: { ...theme.color, subtle: '#fafafa' } }, '#ffd400');
  assert.equal(hand.color.subtle, '#fafafa');
  assert.equal(hand.color.text, toHex(DERIVED.text(p, bg)));
  assert.equal(paletteOf(hand), null);
  // The standard scheme's own colours are not made from its main colour: only the main colour changes.
  const std = withMainColor(withPalette(defaults, PALETTES[0]), '#b3202f');
  assert.deepEqual({ ...std.color, primary: undefined }, { ...defaults.color, primary: undefined });
  assert.deepEqual(paletteOf(std), { palette: null, mainChanged: true, from: [PALETTES[0]] });
  // Fonts, looks and other keys stay; the renderer takes it.
  assert.deepEqual(next.font, theme.font);
  validateTheme(schema, next);
  assert.equal(paletteOf({ ...defaults, color: { ...defaults.color, text: '#000000' } }), null);
});

test('a white page stays white whatever main colour it is given, a very light one too (it is not taken for a pale scheme)', () => {
  // A main colour of channels 247 and more makes a pale ground that rounds to white.
  const light = ['#ffffff', '#f8f8f8', '#fafafa', '#f7fbff', '#fff8f0'];
  for (const palette of PALETTES.filter((x) => x.kind === 'white')) {
    for (const hex of light) {
      const t = withMainColor(withPalette(defaults, palette), hex);
      assert.equal(t.color.background, '#ffffff', `${palette.id} ${hex}`);
      const next = withMainColor(t, '#3366cc');
      assert.equal(next.color.background, '#ffffff', `${palette.id} ${hex} → #3366cc`);
      // The main colour's suggestion goes the same way.
      const s = mainColorSuggestion(t);
      assert.notEqual(s, null, `${palette.id} ${hex}`);
      assert.equal(s.theme.color.background, '#ffffff', `${palette.id} ${hex}: suggestion ${s.color}`);
    }
  }
  // A theme on a white page whose colours are not a scheme's (chosen by hand) keeps its page too.
  const hand = { ...defaults, color: { ...defaults.color, primary: '#f9f9f9', subtle: '#fafafa' } };
  assert.equal(withMainColor(hand, '#3366cc').color.background, '#ffffff');
});

test('a new main colour on a pale or a dark page: the page and the colours its kind made follow, as that kind makes them', () => {
  for (const kind of ['pale', 'dark']) {
    const schemes = PALETTES.filter((x) => x.kind === kind);
    const [first, second] = schemes;
    const theme = withPalette(defaults, first);
    // Its main colour changed to another scheme's of the kind: that scheme, every colour of it.
    const to = withMainColor(theme, paletteColors(second).primary);
    assert.deepEqual(to.color, paletteColors(second), `${first.id} → ${second.id}`);
    assert.deepEqual(paletteOf(to), { palette: second, mainChanged: false });
    // Another colour: the scheme of the kind with it, and paletteOf says it is one of the kind's changed.
    const next = withMainColor(theme, '#3366cc');
    assert.deepEqual(next.color, paletteColors({ kind, primary: '#3366cc' }), kind);
    assert.deepEqual(paletteOf(next), { palette: null, mainChanged: true, from: schemes });
    // Chosen by hand: the light ground stays; the page's ground follows (it is the kind's).
    const hand = withMainColor({ ...theme, color: { ...theme.color, subtle: '#abcdef' } }, '#3366cc');
    assert.equal(hand.color.subtle, '#abcdef');
    assert.equal(hand.color.background, paletteColors({ kind, primary: '#3366cc' }).background);
    assert.equal(paletteOf(hand), null);
    // A page's ground chosen by hand: it is a white page's scheme to this screen, the ground stays.
    const own = withMainColor({ ...theme, color: { ...theme.color, background: '#fafafa' } }, '#3366cc');
    assert.equal(own.color.background, '#fafafa');
  }
  // A dark scheme's warning and marker follow it; those chosen by hand stay.
  const dark = withPalette(defaults, PALETTES.find((x) => x.kind === 'dark'));
  const red = withMainColor(dark, '#ff9aa2');
  assert.equal(red.color.marker, paletteColors({ kind: 'dark', primary: '#ff9aa2' }).marker);
  assert.equal(red.color.alert, paletteColors({ kind: 'dark', primary: '#ff9aa2' }).alert);
  const kept = withMainColor({ ...dark, color: { ...dark.color, marker: '#554400' } }, '#ff9aa2');
  assert.equal(kept.color.marker, '#554400');
  validateTheme(schema, red);
});

test('the main colour\'s suggestion: the same hue, the nearest lightness, every pair it is in readable', () => {
  // Colours that read poorly as the main colour of each kind: too light on a light page, too dark on a dark one.
  const light = ['#1e88e5', '#ffd400', '#00a040', '#ff6600', '#e91e63', '#888888', '#ffffff', '#40c4ff', '#7fffd4', '#ff0000'];
  const tryWith = { white: light, pale: light, dark: ['#1e88e5', '#0b57d0', '#00a040', '#ff0000', '#e91e63', '#888888', '#000000', '#653a9b', '#7c4f22', '#17693b'] };
  for (const palette of PALETTES) {
    for (const hex of tryWith[palette.kind]) {
      const theme = withMainColor(withPalette(defaults, palette), hex);
      const s = mainColorSuggestion(theme);
      assert.notEqual(s, null, `${palette.id} ${hex}`);
      assert.ok(s.failing.length > 0);
      const after = readability(s.theme.color, SUGGESTION_MARGIN);
      const left = after.failing.filter((x) => x.uses.includes('primary') || x.uses.includes('on-primary'));
      assert.deepEqual(left.map((x) => x.id), [], `${palette.id} ${hex} → ${s.color}`);
      assert.deepEqual(s.theme, withMainColor(theme, s.color));
      // The same hue and saturation: brought to the same lightness, the two are the same colour (but
      // for the rounding of a dark one to whole values).
      const [a, b] = [c(withLightness(s.color, 0.5)), c(withLightness(hex, 0.5))];
      for (const k of ['r', 'g', 'b']) assert.ok(Math.abs(a[k] - b[k]) <= 12, `${palette.id} ${hex} → ${s.color}: ${k}`);
      validateTheme(schema, s.theme);
    }
  }
  // A main colour that reads has none; one that cannot be read has none.
  assert.equal(mainColorSuggestion(withPalette(defaults, PALETTES[1])), null);
  assert.equal(mainColorSuggestion({ ...defaults, color: { ...defaults.color, primary: 'blue' } }), null);
});

test('the suggestion keeps the main colour when only the words on it are wrong', () => {
  const theme = { ...defaults, color: { ...defaults.color, 'on-primary': '#88aaff' } };
  assert.ok(readability(theme.color).failing.some((p) => p.id === 'on-primary/primary'));
  const s = mainColorSuggestion(theme);
  assert.equal(s.sameColor, true);
  assert.equal(s.color, '#0b57d0');
  assert.equal(s.theme.color['on-primary'], '#ffffff');
});

test('the suggestion is the nearest lightness that reads (and keeps the hue)', () => {
  const hsl = (hex) => {
    const { r, g, b } = c(hex);
    const max = Math.max(r, g, b);
    const min = Math.min(r, g, b);
    return { l: (max + min) / 510, hueOrder: [r, g, b].map((v, i) => [v, i]).sort((x, y) => y[0] - x[0]).map(([, i]) => i).join('') };
  };
  for (const hex of ['#1e88e5', '#00a040', '#ff6600', '#e91e63']) {
    const theme = withMainColor(withPalette(defaults, PALETTES[0]), hex);
    const s = mainColorSuggestion(theme);
    assert.equal(s.darker, true, hex);
    assert.equal(hsl(s.color).hueOrder, hsl(hex).hueOrder, `${hex} → ${s.color}: the same order of red, green and blue`);
    // One step (0.5%) lighter than the suggestion does not read (with the margin a suggestion keeps).
    const lighter = withLightness(s.color, hsl(s.color).l + 0.006);
    const left = readability(withMainColor(theme, lighter).color, SUGGESTION_MARGIN).failing.filter((x) => x.uses.includes('primary') || x.uses.includes('on-primary'));
    assert.ok(left.length > 0, `${hex}: ${lighter} would read too, so ${s.color} is not the nearest`);
  }
  // On a dark page the suggestion is lighter, and one step darker does not read.
  const dark = PALETTES.find((x) => x.kind === 'dark');
  for (const hex of ['#1e88e5', '#00a040', '#e91e63', '#653a9b']) {
    const theme = withMainColor(withPalette(defaults, dark), hex);
    const s = mainColorSuggestion(theme);
    assert.equal(s.darker, false, hex);
    assert.equal(hsl(s.color).hueOrder, hsl(hex).hueOrder, `${hex} → ${s.color}`);
    const darker = withLightness(s.color, hsl(s.color).l - 0.006);
    const left = readability(withMainColor(theme, darker).color, SUGGESTION_MARGIN).failing.filter((x) => x.uses.includes('primary') || x.uses.includes('on-primary'));
    assert.ok(left.length > 0, `${hex}: ${darker} would read too, so ${s.color} is not the nearest`);
  }
});

test('many main colours on every scheme: a suggestion that reads, or none needed', () => {
  let seed = 7;
  const rand = () => {
    seed = (seed * 1103515245 + 12345) % 2147483648;
    return seed / 2147483648;
  };
  let suggested = 0;
  for (let i = 0; i < 400; i++) {
    const hex = toHex({ r: rand() * 255, g: rand() * 255, b: rand() * 255 });
    const palette = PALETTES[i % PALETTES.length];
    const theme = withMainColor(withPalette(defaults, palette), hex);
    const s = mainColorSuggestion(theme);
    const mine = (t) => readability(t.color).failing.filter((x) => x.uses.includes('primary') || x.uses.includes('on-primary'));
    if (s === null) {
      assert.deepEqual(mine(theme).map((x) => x.id), [], `${palette.id} ${hex}`);
      continue;
    }
    suggested++;
    assert.deepEqual(mine(s.theme).map((x) => x.id), [], `${palette.id} ${hex} → ${s.color}`);
    assert.deepEqual(readability(s.theme.color, SUGGESTION_MARGIN).failing.filter((x) => x.uses.includes('primary') || x.uses.includes('on-primary')).map((x) => x.id), [], 'with the margin');
    // On a white page every other pair of a scheme reads as well.
    assert.deepEqual(readability(s.theme.color).failing.map((x) => x.id), [], `${palette.id} ${hex} → ${s.color}`);
  }
  assert.ok(suggested > 100);
});

test('readability: in words, and the colours that cannot be read are the ones the theme has', () => {
  const theme = { ...defaults.color, primary: '#6fa8ff' };
  const r = readability(theme);
  const link = r.failing.find((p) => p.id === 'primary/background');
  assert.match(failureWords(link), /^ページ上のリンク・メインカラーの文字が読みにくい（2\.[0-9] : 1。4\.5 以上が目安）$/);
  const edge = PAIRS.find((p) => p.id === 'field-edge/background');
  assert.equal(failureWords({ ...edge, ratio: 2.04 }), 'お問い合わせフォームの入力欄の枠が見分けにくい（2.0 : 1。3 以上が目安）');
  // A colour that is not one: only it, not the colours base.css would make from it.
  const bad = readability({ ...defaults.color, text: 'black' });
  assert.deepEqual(bad.unread, ['text']);
  assert.ok(bad.pairs.some((p) => p.ratio === null));
  assert.ok(bad.pairs.every((p) => p.ratio !== null || p.ok === null));
  assert.deepEqual(readability({ ...defaults.color, marker: '#ffe' }).unread, []);
  assert.deepEqual(readability({ ...defaults.color, marker: 'yellow' }).unread, ['marker']);
  const missing = { ...defaults.color };
  delete missing.inverse;
  assert.deepEqual(readability(missing).unread, ['inverse']);
  // Each pair can fail: a theme where only its colours are poor makes it fail.
  const grey = readability({ ...defaults.color, text: '#9a9a9a' });
  assert.ok(grey.failing.some((p) => p.id === 'text/background'));
  assert.ok(grey.failing.some((p) => p.id === 'field-edge/background'));
  const dark = readability({ ...defaults.color, marker: '#806000' });
  assert.ok(dark.failing.some((p) => p.id === 'text/marker'));
});

test('the looks: every one the schema names, the headings\' chosen from their values, the others as ticks', () => {
  assert.deepEqual([...DECOR_CHOICES, ...DECOR_TICKS].map((t) => t.key).sort(), Object.keys(schema.theme.decor).sort());
  for (const t of DECOR_TICKS) {
    assert.ok(schema.theme.decor[t.key].includes(t.on) && schema.theme.decor[t.key].includes(t.off), t.key);
    assert.equal(schema.theme.decor[t.key].length, 2, `${t.key}: a tick holds two values`);
    assert.match(t.words, /[぀-ヿ一-鿿]/);
  }
  // A heading's look offers every value the schema gives, in its order, named as the detailed fields name it.
  const fields = themeGroups(schema).flatMap((g) => g.fields);
  for (const ch of DECOR_CHOICES) {
    assert.deepEqual(ch.choices.map(([v]) => v), schema.theme.decor[ch.key], ch.key);
    assert.deepEqual(ch.choices, fields.find((f) => f.key === `decor.${ch.key}`).choices, `${ch.key}: the same words as the detailed field`);
    assert.ok(schema.theme.decor[ch.key].includes(ch.fallback));
    assert.match(ch.words, /[぀-ヿ一-鿿]/);
  }
});

test('the looks as ticks: the value each means, the default taken out', () => {
  const [shadow, header] = DECOR_TICKS;
  assert.equal(decorTicked(defaults, shadow), true, 'a card has its shadow by default');
  assert.equal(decorTicked(defaults, header), false);
  let theme = withDecorTick(defaults, shadow, false);
  assert.deepEqual(theme.decor, { shadow: 'none' });
  theme = withDecorTick(theme, header, true);
  validateTheme(schema, theme);
  assert.equal(decorTicked(theme, header), true);
  theme = withDecorTick(withDecorTick(theme, shadow, true), header, false);
  assert.ok(!Object.hasOwn(theme, 'decor'), 'nothing left: the group goes');
  // A value written as the default by name reads as it is.
  assert.equal(decorTicked({ decor: { heading2: 'plain', shadow: 'soft' } }, shadow), true);
  assert.deepEqual(withDecorTick({ decor: { shadow: 'soft' } }, shadow, true).decor, undefined);
});

test('the headings\' looks chosen from their values, the default taken out', () => {
  const [h2, h3] = DECOR_CHOICES;
  assert.equal(decorChoice(defaults, h2), 'plain');
  assert.equal(decorChoice(defaults, h3), 'plain');
  let theme = withDecorChoice(defaults, h2, 'band');
  assert.deepEqual(theme.decor, { heading2: 'band' });
  theme = withDecorChoice(theme, h3, 'bar');
  theme = withDecorTick(theme, DECOR_TICKS[0], false);
  assert.deepEqual(theme.decor, { heading2: 'band', heading3: 'bar', shadow: 'none' });
  validateTheme(schema, theme);
  assert.equal(decorChoice(theme, h2), 'band');
  assert.equal(decorChoice(theme, h3), 'bar');
  theme = withDecorChoice(withDecorChoice(withDecorTick(theme, DECOR_TICKS[0], true), h2, 'plain'), h3, 'plain');
  assert.ok(!Object.hasOwn(theme, 'decor'), 'nothing left: the group goes');
  // A value the list does not have reads as the default; the default by name reads as it is.
  assert.equal(decorChoice({ decor: { heading3: 'band' } }, h3), 'plain');
  assert.equal(decorChoice({ decor: { heading2: 'plain' } }, h2), 'plain');
  assert.equal(decorChoice({ decor: 'rule' }, h2), 'plain');
  // Choosing keeps the other looks.
  assert.deepEqual(withDecorChoice({ decor: { header: 'sticky' } }, h2, 'rule').decor, { header: 'sticky', heading2: 'rule' });
});

// Measured in Chromium on a page the server published with the default theme (2026-12-09,
// docs/design/palettes.md §5): the colours read from the screen, not computed by this file.
test('the default theme\'s pairs are what the browser drew', () => {
  const measured = {
    'alert-ink/primary': 4.525, 'primary-ink/primary': 4.652, 'muted-on-primary/primary': 5.065, 'on-primary/primary': 6.386,
    'alert-ink/inverse': 11.193, 'primary/marker': 5.509, 'primary/notice': 5.803, 'primary/subtle': 5.803, 'primary/background': 6.386, 'muted/stripe': 5.567,
  };
  const r = readability(defaults.color);
  for (const [id, ratio] of Object.entries(measured)) {
    const pair = r.pairs.find((p) => p.id === id);
    assert.ok(Math.abs(pair.ratio - ratio) < 0.01, `${id}: ${pair.ratio.toFixed(3)} here, ${ratio} drawn`);
  }
});

test('on a dark page the suggestion is a lighter main colour', () => {
  const dark = {
    ...defaults,
    color: { text: '#eeeeee', background: '#121417', subtle: '#1d2025', primary: '#1a3d80', 'on-primary': '#ffffff', inverse: '#000000', 'on-inverse': '#ffffff', alert: '#ff8a80', marker: '#5c4a00' },
  };
  assert.ok(readability(dark.color).failing.some((p) => p.id === 'primary/background'));
  const s = mainColorSuggestion(dark);
  assert.equal(s.darker, false);
  assert.equal(s.theme.color['on-primary'], DARK, 'dark words on a light main colour');
  const left = readability(s.theme.color).failing.filter((x) => x.uses.includes('primary') || x.uses.includes('on-primary'));
  assert.deepEqual(left.map((x) => x.id), []);
  // The colours the theme chose by hand stay.
  for (const k of ['text', 'background', 'subtle', 'inverse', 'alert', 'marker']) assert.equal(s.theme.color[k], dark.color[k], k);
});
