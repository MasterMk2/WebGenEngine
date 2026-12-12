// Tests of the site editor's colours and styles (WordPress's wp_global_styles, docs/design/theme-import.md
// §13): which post is the theme's, reading it as untrusted input, laying it over theme.json as WordPress
// does, what is handed to 「色・スタイル」, and that nothing read becomes anything but a checked value.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRenderer, validateTheme } from '../source/js/render.mjs';
import {
  BLOCK_HAND_MINUTES, globalStylesOf, globalStylesWords, handedBlock, handOverBlock, layerUserStyles, readHandedBlock, readUserStyles,
} from './wp-global-styles-core.mjs';
import { convertWpTheme, LIMITS, readFile, REPORT_GROUPS, uncoveredLeaves } from './wp-theme-core.mjs';

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const schema = JSON.parse(read('../source/schema.json'));
const defaults = JSON.parse(read('../source/theme.default.json'));
const fonts = JSON.parse(read('../source/fonts.json')).fonts;
const themeText = read('../server/fixtures/wp-block-theme/theme.json');
const userText = read('../source/fixtures/wp-theme/global-styles.json').trim();
const exportText = read('../server/fixtures/wp-block-theme/site-editor.xml');
const plain = (v) => JSON.parse(JSON.stringify(v));
const user = (o) => ({ version: 3, isGlobalStylesUserThemeJSON: true, ...o });
const convert = (data) => convertWpTheme(data, { schema, defaults, current: defaults, fonts });
const changed = (r) => Object.fromEntries(r.changes.map((c) => [c.key, c.to]));

// ------------------------------------------------------------ which post

const post = (theme, o = {}) => ({ type: 'wp_global_styles', slug: `wp-global-styles-${theme}`, status: 'publish', theme, date: '2026-12-01 00:00:00', text: '{}', ...o });

test('the theme\'s post: of the folder\'s name, else of the site editor\'s theme, else the only one', () => {
  const items = [post('alpha', { text: 'a' }), post('beta', { text: 'b' })];
  assert.equal(globalStylesOf(items, { folder: 'beta' }).item.text, 'b');
  assert.equal(globalStylesOf(items, { folder: 'beta' }).how, 'folder');
  // The folder's name as the computer keeps it (a case-insensitive disk).
  assert.equal(globalStylesOf(items, { folder: 'Beta' }).item.text, 'b');
  assert.equal(globalStylesOf(items, { folder: 'other', siteTheme: 'alpha' }).item.text, 'a');
  assert.equal(globalStylesOf(items, { folder: 'other', siteTheme: 'alpha' }).how, 'site');
  assert.equal(globalStylesOf([post('alpha', { text: 'a' })], { folder: 'other' }).how, 'only');
  const none = globalStylesOf(items, { folder: 'other' });
  assert.equal(none.item, null);
  assert.deepEqual(none.themes, ['alpha', 'beta']);
  assert.match(globalStylesWords(none, true), /2 個のテーマ（「alpha」・「beta」）にあり、どれがこのテーマのものか分からないため、使いません/);
  // WordPress looks the post up by its wp_theme's name (the folder's), which may differ from the slug.
  const byName = globalStylesOf([post('my_theme-2', { themeName: 'My_Theme.2', text: 'n' }), post('beta', { text: 'b' })], { folder: 'My_Theme.2' });
  assert.deepEqual([byName.item.text, byName.how, byName.theme], ['n', 'folder', 'my_theme-2']);
  assert.equal(globalStylesOf([], {}).item, null);
  assert.match(globalStylesWords(globalStylesOf([], {}), true), /ありませんでした/);
});

test('the newest published one, as WordPress takes it; drafts, other kinds and ones too large are not', () => {
  const items = [
    post('alpha', { text: 'old', date: '2026-11-01 00:00:00' }),
    post('alpha', { text: 'new', date: '2026-12-01 00:00:00' }),
    post('alpha', { text: 'draft', date: '2026-12-09 00:00:00', status: 'draft' }),
    post('alpha', { text: 'x'.repeat(LIMITS.fileBytes + 1), date: '2026-12-10 00:00:00' }),
    { type: 'wp_template', status: 'publish', theme: 'alpha', date: '2026-12-11 00:00:00', text: 'template' },
  ];
  const found = globalStylesOf(items, { folder: 'alpha' });
  assert.equal(found.item.text, 'new');
  assert.equal(found.drafts, 1);
  assert.equal(found.tooLarge, 1);
  assert.match(globalStylesWords(found, true), /テーマ「alpha」）を、テーマの theme\.json より先に使います。大きすぎる 1 個（1 MB まで）は使いません。/);
  // On the same time, the later in the file.
  assert.equal(globalStylesOf([post('alpha', { text: '1' }), post('alpha', { text: '2' })], {}).item.text, '2');
});

test('the export sample: the sample theme\'s newest, found by the site editor\'s theme (its folder is named otherwise)', () => {
  // The sample export holds the same text as the sample styles (read by the screen with DOMParser; here as text).
  assert.ok(exportText.includes(`<![CDATA[${userText}]]>`));
  const items = [...exportText.matchAll(/<item>([\s\S]*?)<\/item>/g)].map(([, x]) => ({
    type: /<wp:post_type><!\[CDATA\[([^\]]*)\]\]>/.exec(x)?.[1], status: /<wp:status><!\[CDATA\[([^\]]*)\]\]>/.exec(x)?.[1],
    theme: /domain="wp_theme" nicename="([^"]*)"/.exec(x)?.[1], date: /<wp:post_date><!\[CDATA\[([^\]]*)\]\]>/.exec(x)?.[1] ?? '',
    text: /<content:encoded><!\[CDATA\[([\s\S]*?)\]\]><\/content:encoded>/.exec(x)?.[1],
  }));
  const found = globalStylesOf(items, { folder: 'wp-block-theme', siteTheme: 'wge-sample' });
  assert.equal(found.how, 'site');
  assert.equal(found.item.text, userText);
  assert.equal(found.drafts, 1);
  assert.deepEqual(found.themes.sort(), ['another-theme', 'wge-sample']);
});

// ------------------------------------------------------------ reading

test('the content read as untrusted: JSON, an object, the theme files\' limits, WordPress\'s own mark', () => {
  assert.match(readUserStyles('{').why, /JSON の形式ではない/);
  assert.match(readUserStyles('[1]').why, /テーマの形式ではない/);
  assert.match(readUserStyles('"x"').why, /テーマの形式ではない/);
  assert.match(readUserStyles('{"styles":{}}').why, /isGlobalStylesUserThemeJSON が無い/);
  assert.match(readUserStyles('{"isGlobalStylesUserThemeJSON":"true","styles":{}}').why, /isGlobalStylesUserThemeJSON/);
  assert.match(readUserStyles('{"isGlobalStylesUserThemeJSON":true,"styles":{"__proto__":{"x":1}}}').why, /使えない項目名/);
  assert.match(readUserStyles(`{"isGlobalStylesUserThemeJSON":true,"styles":${'{"a":'.repeat(45)}1${'}'.repeat(45)}}`).why, /入れ子が深すぎます/);
  assert.match(readUserStyles(`{"isGlobalStylesUserThemeJSON":true,"styles":{"css":"${'x'.repeat(LIMITS.string + 1)}"}}`).why, /長すぎる値/);
  assert.match(readUserStyles(JSON.stringify(user({ settings: { color: { palette: { custom: Array.from({ length: 1001 }, () => ({})) } } } }))).why, /項目が多すぎます/);
  assert.deepEqual(readUserStyles(userText).data.styles.elements.button.border.radius, '6px');
});

// ------------------------------------------------------------ laying

const base = {
  settings: { color: { palette: [{ slug: 'base', color: '#ffffff', name: 'Base' }, { slug: 'contrast', color: '#111111', name: 'Contrast' }] }, spacing: { spacingScale: { steps: 5, increment: 1.5 } } },
  styles: { color: { background: 'var:preset|color|base', text: 'var:preset|color|contrast' }, typography: { lineHeight: '1.6' } },
};

test('laid as WordPress lays them: the user\'s values key by key; a preset\'s "theme" list in place of the theme\'s, its "custom" one after', () => {
  const before = plain(base);
  const { data, report } = layerUserStyles(base, user({
    settings: { color: { palette: { theme: [{ slug: 'base', color: '#fffaf0', name: 'Base' }, { slug: 'contrast', color: '#222222', name: 'Contrast' }], custom: [{ slug: 'base', color: '#eeeeee', name: 'Mine' }, { slug: 'brand', color: '#123456', name: 'Brand' }] } } },
    styles: { typography: { fontSize: '18px' } },
  }));
  assert.deepEqual(base, before, 'the theme is not changed');
  assert.deepEqual(data.settings.color.palette.map((p) => [p.slug, p.color]), [['base', '#eeeeee'], ['contrast', '#222222'], ['brand', '#123456']]);
  assert.deepEqual(data.styles.typography, { lineHeight: '1.6', fontSize: '18px' });
  assert.deepEqual(data.styles.color, base.styles.color);
  assert.equal(data.isGlobalStylesUserThemeJSON, undefined);
  assert.equal(data.version, undefined);
  assert.deepEqual(report, []);
});

test('a plain list is WordPress\'s "custom": after the theme\'s; WordPress\'s and the blocks\' own, and what is not a list, said', () => {
  const plainList = layerUserStyles(base, user({ settings: { color: { palette: [{ slug: 'brand', color: '#123456' }] } } })).data;
  assert.deepEqual(plainList.settings.color.palette.map((p) => p.slug), ['base', 'contrast', 'brand']);
  const { data, report } = layerUserStyles(base, user({ settings: { color: { palette: { default: [{ slug: 'black', color: '#000000' }], blocks: [], odd: [], theme: 'x' } }, typography: { fontSizes: 7 } } }));
  assert.deepEqual(data.settings.color.palette.map((p) => p.slug), ['base', 'contrast'], 'the theme\'s, not WordPress\'s own nor a value not a list');
  const titles = report.map((r) => r.title);
  for (const words of ['WordPress の既定の値（設定名: settings.color.palette.default）', 'ブロックの既定の値（設定名: settings.color.palette.blocks）', '知らない由来の値（設定名: settings.color.palette.odd）', '読めない設定（設定名: settings.color.palette.theme）', '読めない設定（設定名: settings.typography.fontSizes）']) {
    assert.ok(titles.includes(words), `${words}\n${titles.join('\n')}`);
  }
  for (const r of report) assert.ok(REPORT_GROUPS.some((g) => g.id === r.group) && r.why.length > 0);
});

test('an origin named as an object\'s own word (toString, valueOf): an origin not known, said by its name (the review of #210, information 1)', () => {
  const { data, report } = layerUserStyles(base, user({ settings: { color: { palette: { toString: [{ slug: 'x', color: '#123456' }], theme: base.settings.color.palette } }, spacing: { spacingScale: { valueOf: { steps: 1 }, theme: { steps: 4 } } } } }));
  const titles = report.map((r) => r.title);
  assert.ok(titles.includes('知らない由来の値（設定名: settings.color.palette.toString）'), titles.join('\n'));
  assert.ok(titles.includes('知らない由来の値（設定名: settings.spacing.spacingScale.valueOf）'), titles.join('\n'));
  assert.ok(titles.every((t) => !t.includes('native code') && !t.includes('function')), titles.join('\n'));
  assert.deepEqual(data.settings.color.palette.map((p) => p.slug), ['base', 'contrast']);
  assert.equal(data.settings.spacing.spacingScale.steps, 4);
});

test('the spacing scale by origin: the theme\'s, then the user\'s "theme", then "custom"; one not by origin laid key by key', () => {
  const byOrigin = layerUserStyles(base, user({ settings: { spacing: { spacingScale: { theme: { steps: 7 }, custom: { increment: 2 }, default: { steps: 1 } } } } }));
  assert.deepEqual(byOrigin.data.settings.spacing.spacingScale, { steps: 7, increment: 2 });
  assert.ok(byOrigin.report.some((r) => r.title.includes('settings.spacing.spacingScale.default')));
  assert.deepEqual(layerUserStyles(base, user({ settings: { spacing: { spacingScale: { steps: 3 } } } })).data.settings.spacing.spacingScale, { steps: 3, increment: 1.5 });
});

test('a list past the limit when the origins are put together: the rest not used, said', () => {
  const many = (n, p) => Array.from({ length: n }, (_, i) => ({ slug: `${p}${i}`, color: '#123456' }));
  const { data, report } = layerUserStyles({ settings: { color: { palette: many(800, 'a') } } }, user({ settings: { color: { palette: { custom: many(800, 'b') } } } }));
  assert.equal(data.settings.color.palette.length, LIMITS.array);
  assert.ok(report.some((r) => r.title.includes('多すぎる一覧')));
});

test('the sample: the site editor\'s colours, width and button win over the theme\'s; its own colour and CSS said; every value used or said', () => {
  const theme = readFile('theme.json', themeText).data;
  const { data, report } = layerUserStyles(theme, readUserStyles(userText).data);
  const result = convert(data);
  const to = changed(result);
  assert.equal(to['color.background'], '#fffaf0');
  assert.equal(to['color.primary'], '#8a3b12');
  assert.equal(to['color.text'], '#1f1f1f');
  assert.equal(to['width.normal'], '760px');
  assert.equal(to['width.wide'], '1200px');
  assert.equal(to.radius, '6px');
  assert.equal(to['font.lineHeight'], '1.7');
  const titles = [...report, ...result.report].map((r) => r.title);
  assert.ok(titles.some((t) => t.includes('Brand')), titles.join('\n'));
  assert.ok(titles.includes('追加 CSS'), titles.join('\n'));
  assert.deepEqual(uncoveredLeaves(data, result), []);
  assert.equal(result.refusal, null);
  validateTheme(schema, result.theme);
  // The theme alone: its own colours (the site editor's not there).
  const alone = changed(convert(theme));
  assert.equal(alone['color.background'], undefined);
  assert.equal(alone['color.primary'], '#2f6f4f');
  assert.equal(alone.radius, '2px');
});

// ------------------------------------------------------------ nothing but checked values

const HOSTILE = ['red;}body{display:none}', '#fff;background:url(https://evil.example/x)', 'expression(alert(1))', 'url(javascript:alert(1))', '1rem;}', '4px}</style><script>alert(1)</script>',
  'var(--x, url(https://evil.example/))', 'calc(1px);color:red', '#fff\\3b x', '/* */#fff', '#ff\nff', '#fff\u0000', `#${'f'.repeat(300)}`, 'rgb(0 0 0 / 1);x:y', '700;}', '1.5;x', 'inherit'];

test('every value the theme reads, hostile: nothing but values of the renderer\'s own shapes, in its own CSS', () => {
  const css = read('../source/render/base.css');
  for (const bad of HOSTILE) {
    const hostile = user({
      settings: { color: { palette: { theme: [{ slug: 'base', color: bad }, { slug: 'contrast', color: bad }, { slug: 'accent-1', color: bad }], custom: [{ slug: 'x', color: bad }] } }, layout: { contentSize: bad, wideSize: bad }, typography: { fontSizes: { theme: [{ slug: 'medium', size: bad }, { slug: 'small', size: bad }, { slug: 'large', size: bad }] } }, spacing: { spacingSizes: { theme: [{ slug: '40', size: bad }, { slug: '20', size: bad }] } } },
      styles: { color: { background: bad, text: bad }, typography: { lineHeight: bad, fontSize: bad, fontFamily: bad }, spacing: { blockGap: bad }, elements: { button: { color: { background: bad, text: bad }, border: { radius: bad }, typography: { fontWeight: bad } }, link: { color: { text: bad } }, heading: { typography: { fontFamily: bad } } } },
    });
    const read1 = readUserStyles(JSON.stringify(hostile));
    assert.equal(read1.why, undefined, bad);
    const { data } = layerUserStyles(readFile('theme.json', themeText).data, read1.data);
    const result = convert(data);
    assert.equal(result.refusal, null, bad);
    validateTheme(schema, result.theme);
    for (const c of result.changes) {
      assert.match(c.to, /^(?:#[0-9a-f]{6}(?:[0-9a-f]{2})?|0|[0-9]+(?:\.[0-9]+)?(?:rem|em|px|%)|[0-9](?:\.[0-9]+)?|[1-9]00|)$/, `${bad} → ${c.key}: ${c.to}`);
    }
    const leaves = [];
    const walk = (v) => (v !== null && typeof v === 'object' ? Object.values(v).forEach(walk) : leaves.push(String(v)));
    walk(result.theme);
    for (const v of leaves) for (const word of ['url(', 'expression', 'script', 'evil', ';', '}', '{', '\u0000', '\n', '\\']) assert.ok(!v.includes(word), `${bad}: ${word} in ${v}`);
    // The theme written as the site writes it (the renderer's CSS of its values: one declaration a line).
    const sheet = String(createRenderer(schema, result.theme, css).stylesheet({ forms: true, layout: true }));
    for (const word of ['evil', 'expression(', 'javascript:', '<script', '</style']) assert.ok(!sheet.includes(word), `${bad}: ${word} in the stylesheet`);
    for (const line of sheet.split('\n').filter((l) => l.startsWith('  --wge-'))) assert.match(line, /^ {2}--wge-[a-z0-9-]+: [^;{}<>\\]*;$/, `${bad}: ${line}`);
  }
});

// ------------------------------------------------------------ handed over

const now = Date.UTC(2026, 11, 12, 3, 0, 0);

test('handed over: the two texts and the time; taken back within the hour, in their shape only', () => {
  const raw = handOverBlock({ theme: { name: 'theme.json', text: themeText }, user: { theme: 'wge-sample', text: userText } }, now);
  const got = handedBlock(raw, now + 59 * 60_000);
  assert.equal(got.theme.text, themeText);
  assert.equal(got.user.theme, 'wge-sample');
  assert.equal(handedBlock(raw, now + (BLOCK_HAND_MINUTES * 60_000) + 1), null, 'past the hour');
  assert.equal(handedBlock(raw, now - 61_000), null, 'from the future');
  assert.ok(handedBlock(handOverBlock({ theme: null, user: { theme: 'x', text: '{}' } }, now), now) !== null);
  for (const bad of ['', '{', 'null', '[]', '{"at":"1","theme":null,"user":null}', JSON.stringify({ at: now, theme: null, user: null }), JSON.stringify({ at: now, theme: { name: 'a', text: 1 }, user: null }),
    JSON.stringify({ at: now, theme: { name: 'a'.repeat(201), text: '{}' }, user: null }), JSON.stringify({ at: now, theme: null, user: { theme: 'x', text: 'x'.repeat(LIMITS.fileBytes + 1) } }),
    JSON.stringify({ at: now, theme: [], user: null }), JSON.stringify({ at: now, user: null }), '{"at":1,"__proto__":{"theme":null}}']) {
    assert.equal(handedBlock(bad, now), null, bad);
  }
});

test('what was handed read again as files are: the refused said, the rest laid', () => {
  const both = readHandedBlock({ theme: { name: 'theme.json', text: themeText }, user: { theme: 'wge-sample', text: userText } });
  assert.deepEqual([both.base, both.user, both.theme, both.refused], [true, true, 'wge-sample', []]);
  assert.equal(both.data.settings.layout.contentSize, '760px');
  const userOnly = readHandedBlock({ theme: null, user: { theme: 'x', text: userText } });
  assert.deepEqual([userOnly.base, userOnly.user], [false, true]);
  const badBoth = readHandedBlock({ theme: { name: 'theme.json', text: '{"settings":{"__proto__":1}}' }, user: { theme: 'x', text: '{"styles":{}}' } });
  assert.equal(badBoth.data, null);
  assert.equal(badBoth.refused.length, 2);
  const blockStyle = readHandedBlock({ theme: { name: 'theme.json', text: '{"blockTypes":["core/group"],"styles":{}}' }, user: null });
  assert.match(blockStyle.refused[0], /一部のブロックだけのスタイル/);
});
