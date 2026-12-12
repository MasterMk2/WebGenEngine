// Tests of reading a WordPress theme.json into a theme (docs/design/theme-import.md): the files'
// limits, how a style is laid over, the values read, the cases of the hand-made samples
// (packages/source/fixtures/wp-theme/cases.json), and that every value of a file is used or reported.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { validateTheme } from '../source/js/render.mjs';
import { mainColorSuggestion, readability } from './palette-core.mjs';
import {
  checkFiles, convertWpTheme, LIMITS, mergeStyle, nearestFont, presetFontSize, presetRef, readColor, readFile, readLength, REPORT_GROUPS, sortFiles, spacingFromScale, stackNames, uncoveredLeaves,
} from './wp-theme-core.mjs';

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const schema = JSON.parse(read('../source/schema.json'));
const defaults = JSON.parse(read('../source/theme.default.json'));
const fonts = JSON.parse(read('../source/fonts.json')).fonts;
const sample = (name) => readFile(name, read(`../source/fixtures/wp-theme/${name}`));
const { cases } = JSON.parse(read('../source/fixtures/wp-theme/cases.json'));
const plain = (v) => JSON.parse(JSON.stringify(v));

const convert = (themeName, styleName = null, current = defaults, fontList = fonts) => {
  const base = themeName === null ? null : sample(themeName);
  const style = styleName === null ? null : sample(styleName);
  const input = mergeStyle(base?.data ?? null, style?.data ?? null);
  return { input, result: convertWpTheme(input, { schema, defaults, current, fonts: fontList }) };
};

// ------------------------------------------------------------ the files

test('files: how many, how large', () => {
  const many = Array.from({ length: LIMITS.files + 1 }, (_, i) => ({ name: `${i}.json`, size: 10 }));
  assert.deepEqual(checkFiles(many).take, []);
  assert.match(checkFiles(many).refused[0].why, /40 個まで/);
  const some = checkFiles([{ name: 'theme.json', size: 1000 }, { name: 'big.json', size: LIMITS.fileBytes + 1 }, { name: 'odd.json', size: NaN }]);
  assert.deepEqual(some.take, [0]);
  assert.deepEqual(some.refused.map((r) => r.name), ['big.json', 'odd.json']);
  const total = checkFiles(Array.from({ length: 5 }, (_, i) => ({ name: `${i}.json`, size: LIMITS.fileBytes })));
  assert.deepEqual(total.take, [0, 1, 2, 3]);
  assert.match(total.refused[0].why, /合計が大きすぎます/);
});

test('files: what is not a theme file, or not one to trust', () => {
  const why = (text) => readFile('x.json', text).why;
  assert.match(why('{ not json'), /JSON の形式ではありません/);
  assert.match(why('[1, 2]'), /テーマのファイルではありません/);
  assert.match(why('{"version": 3}'), /テーマのファイルではありません/);
  let deep = '{"settings": {}, "styles": ';
  for (let i = 0; i < LIMITS.depth; i++) deep += '{"a": ';
  deep += '1' + '}'.repeat(LIMITS.depth) + '}';
  assert.match(why(deep), /入れ子が深すぎます/);
  const wide = JSON.stringify({ settings: { custom: Object.fromEntries(Array.from({ length: LIMITS.values }, (_, i) => [`k${i}`, i])) } });
  assert.match(why(wide), /項目が多すぎます/);
  assert.match(why(JSON.stringify({ settings: { custom: { list: Array.from({ length: LIMITS.array + 1 }, () => 1) } } })), /項目が多すぎます/);
  assert.match(why(JSON.stringify({ styles: { css: 'a'.repeat(LIMITS.string + 1) } })), /長すぎる値/);
  assert.match(why('{"settings": {"__proto__": {"x": 1}}}'), /使えない項目名/);
  assert.match(why('{"styles": {"elements": {"constructor": {}}}}'), /使えない項目名/);
  // A refused file leaves Object's prototype as it was.
  assert.equal({}.x, undefined);
});

test('files: the theme itself, its styles, the blocks\' styles', () => {
  assert.equal(sample('block-theme-v3.json').kind, 'theme');
  const dusk = sample('block-theme-v3-dusk.json');
  assert.equal(dusk.kind, 'style');
  assert.equal(dusk.title, 'Dusk');
  assert.equal(sample('section-style.json').kind, 'block-style');
  const long = readFile('s.json', JSON.stringify({ title: 'あ'.repeat(100), styles: {} }));
  assert.equal(long.title.length, LIMITS.shown);
  const two = sortFiles([sample('block-theme-v3.json'), sample('block-theme-v2.json')]);
  assert.match(two.problem, /2 つ以上/);
  assert.equal(two.base, null);
  const blocks = sortFiles([sample('section-style.json')]);
  assert.match(blocks.problem, /一部のブロックだけのスタイル/);
  const one = sortFiles([sample('block-theme-v3-dusk.json'), sample('block-theme-v3.json'), sample('section-style.json')]);
  assert.equal(one.problem, null);
  assert.equal(one.base.name, 'block-theme-v3.json');
  assert.deepEqual(one.styles.map((s) => s.title), ['Dusk']);
  assert.equal(one.blockStyles.length, 1);
});

test('a style laid over: objects key by key, arrays whole, its own title left out, the theme not changed', () => {
  const base = { version: 3, settings: { color: { palette: [{ slug: 'a' }, { slug: 'b' }], custom: true } }, styles: { color: { text: 'x' } } };
  const before = plain(base);
  const out = mergeStyle(base, { version: 3, title: 'T', slug: 't', settings: { color: { palette: [{ slug: 'c' }] } }, styles: { color: { background: 'y' } } });
  assert.deepEqual(out, { version: 3, settings: { color: { palette: [{ slug: 'c' }], custom: true } }, styles: { color: { text: 'x', background: 'y' } } });
  assert.deepEqual(base, before);
  assert.deepEqual(mergeStyle(null, { title: 'T', styles: { css: 'a' } }), { styles: { css: 'a' } });
  assert.deepEqual(mergeStyle(base, null), before);
});

// ------------------------------------------------------------ values

test('preset references, both ways of writing them', () => {
  assert.deepEqual(presetRef('var:preset|color|accent-1'), { kind: 'color', slug: 'accent-1' });
  assert.deepEqual(presetRef(' var(--wp--preset--font-size--x-large) '), { kind: 'font-size', slug: 'x-large' });
  assert.deepEqual(presetRef('var(--wp--preset--spacing--50)'), { kind: 'spacing', slug: '50' });
  assert.equal(presetRef('var(--wp--custom--x)'), null);
  assert.equal(presetRef('#fff'), null);
  assert.equal(presetRef(12), null);
});

test('colours as WordPress writes them, as the theme writes colours', () => {
  const hex = (v) => readColor(v).hex;
  assert.equal(hex('#FFF'), '#ffffff');
  assert.equal(hex('#ABCDEF'), '#abcdef');
  assert.equal(hex('#0008'), '#00000088');
  assert.equal(hex('#112233ff'), '#112233');
  assert.equal(hex('#1122334d'), '#1122334d');
  assert.equal(hex('rgb(28, 30, 33)'), '#1c1e21');
  assert.equal(hex('rgba(80 82 85 / 100%)'), '#505255');
  assert.equal(hex('rgba(0, 0, 0, 0.5)'), '#00000080');
  assert.equal(hex('rgb(100%, 0%, 50%)'), '#ff0080');
  assert.equal(hex('hsl(152, 55%, 28%)'), '#206f4a');
  assert.equal(hex('hsl(0.5turn 100% 50%)'), '#00ffff');
  assert.equal(hex('hsla(240, 100%, 50%, 0.5)'), '#0000ff80');
  assert.equal(hex('White'), '#ffffff');
  assert.match(readColor('slategray').problem, /色の名前（slategray）/);
  assert.match(readColor('color-mix(in srgb, red 50%, blue)').problem, /color-mix/);
  assert.match(readColor('var(--wp--preset--color--base)').problem, /参照/);
  assert.match(readColor('linear-gradient(red, blue)').problem, /グラデーション/);
  assert.equal(readColor('currentColor').keyword, true);
  assert.match(readColor('rgb(1, 2)').problem, /読み取れません/);
  assert.match(readColor('').problem, /ありません/);
});

test('lengths: kept as written, or their value 1280px wide', () => {
  assert.deepEqual(readLength('645px'), { value: '645px', px: 645, approx: false });
  assert.deepEqual(readLength('.5REM'), { value: '0.5rem', px: 8, approx: false });
  assert.deepEqual(readLength('0'), { value: '0', px: 0, approx: false });
  assert.deepEqual(readLength(0), { value: '0', px: 0, approx: false });
  assert.equal(readLength('100%').value, '100%');
  assert.equal(readLength('100%').px, null);
  assert.deepEqual(readLength('clamp(30px, 5vw, 50px)'), { value: '3.125rem', px: 50, approx: true });
  assert.deepEqual(readLength('clamp(30px, 2vw, 50px)'), { value: '1.875rem', px: 30, approx: true });
  assert.deepEqual(readLength('clamp(1rem, 1rem + 1vw, 3rem)'), { value: '1.8rem', px: 28.8, approx: true });
  assert.deepEqual(readLength('calc(680px + 20vw)'), { value: '58.5rem', px: 936, approx: true });
  assert.deepEqual(readLength('calc(1rem + 2px)'), { value: '1.125rem', px: 18, approx: false });
  assert.deepEqual(readLength('min(2rem, 40px)'), { value: '2rem', px: 32, approx: false });
  assert.deepEqual(readLength('max(10px, 2 * 8px)'), { value: '1rem', px: 16, approx: false });
  assert.match(readLength('min(100% - 2rem, 680px)').problem, /画面の幅など/);
  assert.match(readLength('10vh').problem, /画面の幅など/);
  assert.match(readLength('var(--wp--preset--spacing--50)').problem, /参照/);
  assert.match(readLength('calc(0px - 1rem)').problem, /負の値/);
  assert.match(readLength('12').problem, /単位/);
  assert.match(readLength('auto').problem, /画面の幅など/);
  assert.match(readLength('calc(1px * 2px)').problem, /画面の幅など/);
});

test('font sizes made fluid as WordPress makes them', () => {
  const on = { fluid: true };
  // Its own min and max, the widest screen from the layout's wide size: 1280px is 96% of the way from 320px to 1320px.
  assert.equal(presetFontSize({ size: '1.375rem', fluid: { min: '1.125rem', max: '1.375rem' } }, on, { wideSize: '1320px' }).value, '1.365rem');
  // No layout: up to 1600px (75%).
  assert.equal(presetFontSize({ size: '2rem', fluid: { min: '1rem', max: '2rem' } }, on, {}).value, '1.75rem');
  // A minimum made from the size (here under 14px, so 14px), the maximum the size; 1440px the widest.
  assert.equal(presetFontSize({ size: '1.05rem' }, { fluid: { maxViewportWidth: '1440px' } }, {}).value, '1.025rem');
  // A large size: its minimum from WordPress's formula, 1 - 0.075 × log2(48) = 0.581.
  const big = presetFontSize({ size: '48px' }, on, {});
  assert.ok(Math.abs(big.px - (48 * (1 - 0.075 * Math.log2(48)) + 0.75 * (48 - 48 * (1 - 0.075 * Math.log2(48))))) < 1e-9);
  // 14px and under are not made fluid; nor one that says so, nor any when the theme does not.
  assert.deepEqual(presetFontSize({ size: '12px' }, on, {}), { value: '12px', px: 12, approx: false });
  assert.deepEqual(presetFontSize({ size: '2rem', fluid: false }, on, {}), { value: '2rem', px: 32, approx: false });
  assert.deepEqual(presetFontSize({ size: '2rem', fluid: { min: '1rem' } }, {}, {}), { value: '2rem', px: 32, approx: false });
  // A size written with clamp() is read as a length.
  assert.equal(presetFontSize({ size: 'clamp(1.39rem, 1.39rem + ((1vw - 0.2rem) * 0.767), 1.85rem)', fluid: false }, on, {}).value, '1.85rem');
  // A wide size WordPress cannot read leaves 1600px.
  assert.equal(presetFontSize({ size: '2rem', fluid: { min: '1rem', max: '2rem' } }, on, { wideSize: 'calc(1px + 1vw)' }).value, '1.75rem');
});

test('spacing made from a scale, as WordPress makes it', () => {
  assert.deepEqual(spacingFromScale({ operator: '*', increment: 1.5, steps: 7, mediumStep: 1.5, unit: 'rem' }).map((s) => `${s.slug}:${s.size}`),
    ['20:0.44rem', '30:0.67rem', '40:1rem', '50:1.5rem', '60:2.25rem', '70:3.38rem', '80:5.06rem']);
  // Adding: a step at 0 or under is not made, and one more is made above instead.
  assert.deepEqual(spacingFromScale({ operator: '+', increment: 0.5, steps: 5, mediumStep: 1, unit: 'rem' }).map((s) => `${s.slug}:${s.size}`),
    ['40:0.5rem', '50:1rem', '60:1.5rem', '70:2rem', '80:2.5rem']);
  assert.deepEqual(spacingFromScale({ operator: '*', increment: 1.5, steps: 0, mediumStep: 1.5, unit: 'rem' }), []);
  assert.deepEqual(spacingFromScale({ operator: '^', increment: 1.5, steps: 7, mediumStep: 1.5, unit: 'rem' }), []);
});

test('fonts: the nearest candidate and why, or none', () => {
  const near = (stack) => nearestFont(stack, fonts);
  assert.deepEqual(stackNames('"Sample Grotesk", \'Other\' , sans-serif'), ['Sample Grotesk', 'Other', 'sans-serif']);
  assert.equal(near('"Noto Serif JP", serif').candidate.id, 'noto-serif-jp');
  assert.equal(near('"zen maru gothic"').candidate.id, 'zen-maru-gothic');
  assert.equal(near('"Hiragino Mincho ProN", serif').candidate.id, 'system-mincho');
  assert.match(near('"Hiragino Mincho ProN", serif').basis, /Hiragino Mincho ProN/);
  assert.equal(near('"Hiragino Maru Gothic ProN"').candidate.id, 'system-rounded');
  assert.equal(near('Manrope, sans-serif').candidate.id, 'system-gothic');
  assert.equal(near('-apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif').candidate.id, 'system-gothic');
  assert.match(near('-apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif').basis, /sans-serif/);
  assert.equal(near('"Sample Serif", Georgia, serif').candidate.id, 'system-mincho');
  assert.equal(near('"Sample Serif", Georgia').candidate.id, 'system-mincho');
  assert.equal(near('ui-rounded').candidate.id, 'system-rounded');
  assert.equal(near('"Fira Like", monospace').candidate, null);
  assert.match(near('"Fira Like", monospace').problem, /等幅/);
  assert.match(near('"Unknown Face"').problem, /種類が分からず/);
  assert.match(near('').problem, /読み取れません/);
});

// ------------------------------------------------------------ the samples

for (const c of cases) {
  test(`sample: ${c.name}`, () => {
    const { input, result } = convert(c.theme, c.style);
    const changed = Object.fromEntries(result.changes.map((x) => [x.key, x.to]));
    for (const [k, v] of Object.entries(c.changes)) {
      assert.equal(changed[k] ?? (result.same.includes(k) ? 'same' : 'absent'), v, k);
    }
    for (const k of c.same ?? []) assert.ok(result.same.includes(k), `same: ${k}`);
    const fontIds = Object.fromEntries(result.fonts.map((f) => [f.slot, f.candidate?.id ?? null]));
    assert.deepEqual(fontIds, c.fonts);
    const titles = result.report.map((r) => r.title);
    for (const words of c.report) assert.ok(titles.some((t) => t.includes(words)), `report: ${words}\n${titles.join('\n')}`);
    if (c.roles) assert.deepEqual(result.roles, c.roles);
    if (c.sizes) assert.deepEqual(result.sizes, c.sizes);
    if (c.spaces) assert.deepEqual(result.spaces, c.spaces);
    // Every value of the files used or reported, the theme one the renderer takes, every change with its reason.
    assert.deepEqual(uncoveredLeaves(input, result), []);
    assert.equal(result.refusal, null);
    validateTheme(schema, result.theme);
    for (const x of result.changes) assert.ok(x.basis.length > 0, x.key);
    for (const r of result.report) {
      assert.ok(REPORT_GROUPS.some((g) => g.id === r.group), r.group);
      assert.ok(r.why.length > 0, r.title);
    }
    // Only what changed changed; the fonts are never written.
    const touched = new Set(result.changes.map((x) => x.key));
    for (const g of ['space', 'fontSize', 'width', 'color', 'font', 'decor', 'logo']) {
      const keys = new Set([...Object.keys(defaults[g] ?? {}), ...Object.keys(result.theme[g] ?? {})]);
      for (const k of keys) if (!touched.has(`${g}.${k}`)) assert.equal(result.theme[g]?.[k], defaults[g]?.[k], `${g}.${k}`);
    }
    for (const k of ['radius', 'breakpoint']) if (!touched.has(k)) assert.equal(result.theme[k], defaults[k]);
    assert.equal(result.theme.font.body, defaults.font.body);
  });
}

test('a palette\'s slugs named as an object\'s own words (__proto__, constructor, toString): read as any other, nothing thrown, nothing else changed', () => {
  // Found by the fuzz of the site editor's styles (theme-import.md §13): a slug is a value, not a key, so the files' check of keys lets it in.
  for (const slug of ['__proto__', 'constructor', 'toString', 'hasOwnProperty']) {
    const input = {
      settings: { color: { palette: [{ slug, color: '#fffaf0', name: 'Base' }, { slug: 'contrast', color: '#111111', name: 'Contrast' }] }, typography: { fontSizes: [{ slug, size: '1rem' }] }, spacing: { spacingSizes: [{ slug, size: '20px' }] } },
      styles: { color: { background: `var:preset|color|${slug}`, text: 'var:preset|color|contrast' }, elements: { button: { color: { background: `var:preset|color|${slug}` } } } },
    };
    const result = convertWpTheme(input, { schema, defaults, current: defaults, fonts });
    assert.equal(Object.fromEntries(result.changes.map((c) => [c.key, c.to]))['color.background'], '#fffaf0', slug);
    assert.equal(result.refusal, null);
    validateTheme(schema, result.theme);
    assert.equal(Object.getPrototypeOf(result.roles), Object.prototype, slug);
  }
  assert.equal({}.toString.name, 'toString');
  assert.equal(Object.prototype.md, undefined);
});

test('keys named as an object\'s own words (toString, valueOf): said by their names, never as a function\'s words', () => {
  const result = convertWpTheme({ styles: { elements: { toString: { color: { text: '#fff' } } }, valueOf: { x: 1 }, typography: { toString: '1' } } }, { schema, defaults, current: defaults, fonts });
  const titles = result.report.map((r) => r.title);
  assert.ok(titles.every((t) => !t.includes('native code') && !t.includes('function')), titles.join('\n'));
  assert.ok(titles.includes('toString: 文字色（#fff）'), titles.join('\n'));
});

test('the invariant is not empty: a report left out is found', () => {
  const { input, result } = convert('block-theme-v3.json');
  const missing = uncoveredLeaves(input, { ...result, reported: [] });
  assert.ok(missing.some((p) => p[0] === 'styles' && p[1] === 'css'));
  assert.ok(missing.some((p) => p[0] === 'templateParts'));
});

test('a style alone, without the theme: its own values only', () => {
  const { input, result } = convert(null, 'block-theme-v3-typography-jp.json');
  assert.deepEqual(result.changes.map((x) => x.key), ['font.lineHeight']);
  assert.deepEqual(result.fonts.map((f) => f.candidate.id), ['noto-sans-jp', 'noto-serif-jp']);
  assert.deepEqual(uncoveredLeaves(input, result), []);
});

test('the draft is kept where WordPress says nothing; the colours it has nothing for are taken out', () => {
  const current = plain(defaults);
  current.decor = { header: 'sticky' };
  current.logo = { md: '5rem' };
  current.breakpoint = '50rem';
  current.font.stylesheet = 'https://fonts.example.com/css2?family=X';
  current.color.notice = '#fff8e0';
  current.color.marker = '#ffe08a';
  current.color.future = '#123456';
  const { result } = convert('block-theme-v3.json', null, current);
  assert.deepEqual(result.theme.decor, { header: 'sticky' });
  assert.deepEqual(result.theme.logo, { md: '5rem' });
  assert.equal(result.theme.breakpoint, '50rem');
  assert.equal(result.theme.font.stylesheet, current.font.stylesheet);
  assert.equal(result.theme.color.future, '#123456');
  assert.equal(result.theme.color.notice, undefined);
  assert.equal(result.theme.color.marker, undefined);
  const notice = result.changes.find((x) => x.key === 'color.notice');
  assert.equal(notice.from, '#fff8e0');
  assert.equal(notice.to, '');
  assert.match(notice.basis, /WordPress に対応する色が無い/);
  // The draft itself is not changed.
  assert.equal(current.color.notice, '#fff8e0');
});

test('the narrow width never wider than the new width; fonts said the same as the draft\'s', () => {
  const theme = { version: 3, settings: { layout: { contentSize: '600px' }, typography: { fontFamilies: [{ slug: 'g', name: 'G', fontFamily: 'system-ui, sans-serif' }] } }, styles: { typography: { fontFamily: 'var:preset|font-family|g' } } };
  const result = convertWpTheme(theme, { schema, defaults, current: defaults, fonts });
  assert.equal(result.changes.find((x) => x.key === 'width.narrow').to, '600px');
  assert.equal(result.fonts[0].candidate.id, 'system-gothic');
  assert.equal(result.fonts[0].same, true);
  // Without the candidates (fonts.json not served), the font is still named, with no candidate.
  const none = convertWpTheme(theme, { schema, defaults, current: defaults, fonts: null });
  assert.equal(none.fonts[0].candidate, null);
  assert.equal(none.fonts[0].words, 'G');
});

test('the first three headings\' sizes (rendering.md §8): each level\'s own, else the headings\', a preset read as one; not reported', () => {
  const data = {
    settings: { typography: { fontSizes: [{ slug: 'large', name: 'Large', size: '1.75rem', fluid: false }] } },
    styles: { elements: { h1: { typography: { fontSize: '2.5rem' } }, h2: { typography: { fontSize: 'var:preset|font-size|large' } }, heading: { typography: { fontSize: '20px' } } } },
  };
  const result = convertWpTheme(data, { schema, defaults, current: defaults, fonts });
  const changed = Object.fromEntries(result.changes.map((x) => [x.key, x.to]));
  assert.deepEqual([changed['fontSize.h1'], changed['fontSize.h2'], changed['fontSize.h3']], ['2.5rem', '1.75rem', '20px']);
  assert.equal(result.changes.find((x) => x.key === 'fontSize.h3').basis, 'WordPress の見出し 3（見出し全体の指定）の文字サイズ（20px）');
  assert.equal(result.changes.find((x) => x.key === 'fontSize.h1').basis, 'WordPress の見出し 1 の文字サイズ（2.5rem）');
  assert.equal(result.report.some((r) => /見出し/.test(r.title)), false, 'none of them reported');
  assert.deepEqual(uncoveredLeaves(data, result), []);
  assert.equal(result.refusal, null);
  // A fluid size is its value at 1280px, as the body's; one the theme cannot take is reported, not written.
  const fluid = convertWpTheme({ styles: { elements: { h1: { typography: { fontSize: 'clamp(2rem, 4vw, 3rem)' } }, h2: { typography: { fontSize: '0' } } } } }, { schema, defaults, current: defaults, fonts });
  const got = Object.fromEntries(fluid.changes.map((x) => [x.key, x.to]));
  assert.equal(got['fontSize.h1'], '3rem');
  assert.equal(got['fontSize.h2'], undefined);
  assert.ok(fluid.report.some((r) => r.title.includes('fontSize.h2')), fluid.report.map((r) => r.title).join('\n'));
  validateTheme(schema, fluid.theme);
});

test('a heading\'s size in % and a size nothing takes: said as the theme is now, headings\' sizes being one of its own', () => {
  const data = {
    settings: { typography: { fontSizes: [{ slug: 'huge', name: 'Huge', size: '3rem', fluid: false }] } },
    styles: { elements: { h1: { typography: { fontSize: '100%' } }, heading: { typography: { fontSize: '120%' } } } },
  };
  const result = convertWpTheme(data, { schema, defaults, current: defaults, fonts });
  const lines = result.report.map((r) => `${r.group}: ${r.title} / ${r.why} / ${r.next}`);
  assert.equal(lines.some((l) => /まだテーマで変えられ/.test(l)), false, lines.join('\n'));
  assert.equal(result.changes.some((x) => /^fontSize\.h/.test(x.key)), false);
  // Each said once, as a size not written: the level's own, and the headings' (for h2 and h3).
  const of = (path) => result.report.filter((r) => r.paths.some((p) => p.join('.') === path));
  const own = of('styles.elements.h1.typography.fontSize');
  const all = of('styles.elements.heading.typography.fontSize');
  assert.deepEqual([own.length, all.length], [1, 1]);
  assert.deepEqual([own[0].group, own[0].title, own[0].why], ['size', '見出し 1 の文字サイズ（100%）', '割合（%）の大きさは写せないため、WebGenEngine の既定の大きさのままにします']);
  assert.equal(all[0].title, '見出し 2・3（見出し全体の指定）の文字サイズ（120%）');
  const unused = result.report.find((r) => r.title.startsWith('使わなかった文字サイズ'));
  assert.deepEqual([unused.why, unused.next], ['WebGenEngine の文字サイズ（小さい文字・本文の文字・大きい文字と、見出し 1〜3）のどれにも当たらない大きさです', '']);
  assert.deepEqual(uncoveredLeaves(data, result), []);
});

test('values the theme cannot take are reported, not written', () => {
  const theme = {
    settings: { color: { palette: [{ slug: 'base', color: '#fff' }, { slug: 'contrast', color: '#000' }] } },
    styles: {
      typography: { lineHeight: '4.5' },
      spacing: { blockGap: 'var:preset|spacing|99' },
      elements: { button: { border: { radius: { topLeft: '4px', topRight: '8px' } }, typography: { fontWeight: '550' } } },
    },
  };
  const result = convertWpTheme(theme, { schema, defaults, current: defaults, fonts });
  const keys = result.changes.map((x) => x.key);
  for (const k of ['font.lineHeight', 'space.md', 'radius', 'font.buttonWeight']) assert.ok(!keys.includes(k), k);
  const titles = result.report.map((r) => `${r.title} ${r.why}`).join('\n');
  assert.match(titles, /本文の行間（4.5）/);
  assert.match(titles, /ブロックの間隔 余白の段階に無い値（99）/);
  assert.match(titles, /4 隅の丸みが違う/);
  assert.match(titles, /ボタンの文字の太さ（550）/);
  assert.deepEqual(uncoveredLeaves(theme, result), []);
  // A % radius and a pill are not the theme's one radius; a small one is.
  const radius = (r) => convertWpTheme({ styles: { elements: { button: { border: { radius: r } } } } }, { schema, defaults, current: defaults, fonts }).changes.find((x) => x.key === 'radius')?.to ?? null;
  assert.equal(radius('50%'), null);
  assert.equal(radius('100px'), null);
  assert.equal(radius('24px'), '24px');
  assert.equal(radius({ topLeft: '3px', topRight: '3px', bottomLeft: '3px', bottomRight: '3px' }), '3px');
});

test('no palette and no styles: the colours stay; nothing read is nothing changed', () => {
  const result = convertWpTheme({ settings: { appearanceTools: true } }, { schema, defaults, current: defaults, fonts });
  assert.deepEqual(result.changes, []);
  assert.equal(result.report.length, 1);
  assert.equal(result.report[0].group, 'editor');
  const empty = convertWpTheme({}, { schema, defaults, current: defaults, fonts });
  assert.deepEqual(empty.changes, []);
  assert.deepEqual(empty.report, []);
});

test('readability: the result goes through the screen\'s check, and its main colour can be suggested', () => {
  // The palette alone makes a main colour that reads poorly as a link: the screen's suggestion fixes it.
  const { result } = convert('palette-only.json');
  const before = readability(result.theme.color);
  assert.ok(before.failing.some((p) => p.uses.includes('primary')));
  const fixed = mainColorSuggestion(result.theme);
  assert.notEqual(fixed, null);
  assert.equal(readability(fixed.theme.color).failing.filter((p) => p.uses.includes('primary') || p.uses.includes('on-primary')).length, 0);
  // A dark page reads; the marker and "注意" base.css makes for a light page are said (rendering.md §7.18.4).
  const dark = convert('block-theme-v3.json', 'block-theme-v3-dusk.json').result;
  const failing = readability(dark.theme.color).failing.map((p) => p.id);
  assert.ok(!failing.includes('text/background'));
  assert.ok(failing.some((id) => id.includes('marker') || id.includes('alert')));
  // The v3 theme's words and links read on its page.
  const v3 = convert('block-theme-v3.json').result;
  assert.ok(!readability(v3.theme.color).failing.some((p) => ['text/background', 'primary/background', 'on-primary/primary'].includes(p.id)));
});
