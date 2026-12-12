import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { validateTheme } from '../source/js/render.mjs';
import { manageRefusal } from './editions-core.mjs';
import {
  colorForPicker, colorFromPicker, historyLabel, historySwatches, keyWords, markedOptional, otherProblem, readHistory, readTheme, restoredWords, restoreQuestion, restoreRefusal, sameJson,
  themeBody, themeFields, themeGroups, themeProblems, themeRefusal, themeUnsavedWords, themeValue, WEIGHTS, withDefaults, withThemeValue,
} from './theme-core.mjs';

const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
const defaults = JSON.parse(readFileSync(new URL('../source/theme.default.json', import.meta.url), 'utf8'));
const groups = themeGroups(schema);
const fields = themeFields(groups);
const byKey = Object.fromEntries(fields.map((f) => [f.key, f]));

test('the fields are the names schema.json gives, each in words', () => {
  const names = [
    ...schema.theme.color.map((k) => `color.${k}`), ...schema.theme.colorOptional.map((k) => `color.${k}`),
    ...schema.theme.fontSize.map((k) => `fontSize.${k}`), 'font.lineHeight', 'font.buttonWeight',
    ...schema.tokens.space.map((k) => `space.${k}`), ...schema.theme.width.map((k) => `width.${k}`), 'breakpoint', 'radius',
    ...Object.keys(schema.theme.decor).map((k) => `decor.${k}`), ...schema.theme.logo.map((k) => `logo.${k}`),
  ];
  assert.deepEqual(fields.map((f) => f.key).sort(), names.sort());
  for (const f of fields) {
    assert.notEqual(f.label, f.path[f.path.length - 1], `${f.key} has words`);
    assert.match(f.label, /[぀-ヿ一-鿿]/, `${f.key} is said in Japanese`);
  }
  for (const [k, values] of Object.entries(schema.theme.decor)) {
    assert.deepEqual(byKey[`decor.${k}`].choices.map(([v]) => v), values, 'a look offers the values the schema gives');
    for (const [, w] of byKey[`decor.${k}`].choices) assert.match(w, /[぀-ヿ一-鿿]/);
  }
  assert.ok(!fields.some((f) => f.path[0] === 'font' && (f.path[1] === 'body' || f.path[1] === 'heading' || f.path[1] === 'stylesheet')), 'the fonts are the design screen\'s');
  assert.equal(byKey['color.text'].optional, false);
  assert.equal(byKey['color.border'].optional, true);
  assert.equal(byKey['decor.shadow'].optional, true);
  assert.equal(byKey.radius.optional, false);
});

test('a schema newer than the words: a name it gives is shown as it is', () => {
  const newer = structuredClone(schema);
  newer.theme.color.push('accent2');
  newer.theme.decor.footer = ['plain', 'line'];
  const f = themeFields(themeGroups(newer));
  assert.equal(f.find((x) => x.key === 'color.accent2').label, 'accent2');
  assert.deepEqual(f.find((x) => x.key === 'decor.footer').choices, [['plain', 'plain'], ['line', 'line']]);
});

test('the default theme has no problem', () => {
  assert.deepEqual(themeProblems(schema, defaults, defaults, fields), {});
  assert.equal(otherProblem(schema, defaults, fields), null);
});

test('a value is wrong exactly when the renderer refuses it alone in the default theme', () => {
  const tries = {
    color: ['#0b57d0', '#fff', '#0B57D0AA', '#0b57d', 'red', '', 'rgb(0,0,0)', '#0b57d0 ', '#12345'],
    length: ['1rem', '0', '0.5em', '12px', '50%', 'calc(1px)', '1', '-1rem', '', '1 rem', '1REM'],
    breakpoint: ['40rem', '640px', '0', '40%', ''],
    size: ['6.5rem', '0', '10%', '120px', ''],
    lineHeight: ['1.7', '1', '3.99', '4', '1.234', '1.5em', ''],
    weight: ['400', '700', '450', 'bold', ''],
    choice: ['plain', 'rule', 'soft', 'none', 'static', 'sticky', 'fancy', ''],
  };
  let compared = 0;
  for (const f of fields) {
    for (const v of tries[f.kind]) {
      const theme = withThemeValue(defaults, f, v);
      let refused = null;
      try {
        validateTheme(schema, theme);
      } catch (e) {
        refused = e.key;
      }
      const said = themeProblems(schema, theme, defaults, fields)[f.key] ?? null;
      assert.equal(said !== null, refused === f.key, `${f.key} = ${JSON.stringify(v)}: ${said} / ${refused}`);
      compared++;
    }
  }
  assert.ok(compared > 200);
});

test('what is said for a wrong value, and for an empty one', () => {
  const p = themeProblems(schema, withThemeValue(withThemeValue(defaults, byKey['color.primary'], 'blue'), byKey['space.md'], ''), defaults, fields);
  assert.match(p['color.primary'], /#rrggbb/);
  assert.equal(p['space.md'], '値を入力してください。');
  assert.equal(themeProblems(schema, withThemeValue(defaults, byKey['color.border'], ''), defaults, fields)['color.border'], undefined, 'an optional one may be empty');
  assert.match(themeProblems(schema, withThemeValue(defaults, byKey['font.lineHeight'], '5'), defaults, fields)['font.lineHeight'], /1〜3\.99/);
  assert.match(themeProblems(schema, withThemeValue(defaults, byKey['logo.md'], '0'), defaults, fields)['logo.md'], /rem・em・px/);
});

test('one field set: everything else stays as read; an optional one left empty is taken out', () => {
  const read = { ...structuredClone(defaults), font: { body: 'Noto Sans JP, sans-serif', heading: 'Serif', stylesheet: 'https://fonts.example/css?x=1' }, decor: { shadow: 'none' }, extra: { kept: true } };
  const one = withThemeValue(read, byKey['color.primary'], '#123456');
  assert.equal(one.color.primary, '#123456');
  assert.deepEqual(one.font, read.font, 'the fonts are kept');
  assert.deepEqual(one.extra, { kept: true }, 'a key the form does not know is kept');
  assert.equal(read.color.primary, defaults.color.primary, 'the theme read is not changed');
  const decor = withThemeValue(read, byKey['decor.shadow'], '');
  assert.equal(Object.hasOwn(decor, 'decor'), false, 'a group of optional fields left empty goes');
  const logo = withThemeValue(read, byKey['logo.lg'], '8rem');
  assert.deepEqual(logo.logo, { lg: '8rem' });
  const line = withThemeValue(read, byKey['font.lineHeight'], '1.8');
  assert.deepEqual(line.font, { ...read.font, lineHeight: '1.8' });
  assert.deepEqual(withThemeValue(line, byKey['font.lineHeight'], '').font, read.font);
  assert.equal(withThemeValue(read, byKey.radius, '0').radius, '0');
  const empty = withThemeValue(read, byKey['space.md'], '');
  assert.equal(empty.space.md, '', 'a field the theme needs stays, empty (and is said to be wrong)');
  assert.equal(themeValue(read, ['decor', 'shadow']), 'none');
  assert.equal(themeValue(read, ['decor', 'header']), '');
  assert.equal(themeValue(read, ['radius']), defaults.radius);
});

test('the default values: every field as the default theme has it, the fonts kept', () => {
  const read = { ...structuredClone(defaults), color: { ...defaults.color, primary: '#ff0000', border: '#cccccc' }, font: { body: 'Serif', lineHeight: '2' }, decor: { header: 'sticky' }, logo: { md: '5rem' } };
  const back = withDefaults(read, defaults, fields);
  assert.equal(back.color.primary, defaults.color.primary);
  assert.equal(Object.hasOwn(back.color, 'border'), false);
  assert.deepEqual(back.font, { body: 'Serif' }, 'the font stays, the line height goes');
  assert.equal(Object.hasOwn(back, 'decor'), false);
  assert.equal(Object.hasOwn(back, 'logo'), false);
  assert.ok(sameJson(withDefaults(defaults, defaults, fields), defaults));
});

test('the headings\' sizes (fontSize.h1-h3, rendering.md §4.1) are not shown, and are kept as they were read', () => {
  assert.deepEqual(schema.theme.fontSizeOptional, ['h1', 'h2', 'h3']);
  assert.equal(fields.some((f) => schema.theme.fontSizeOptional.some((k) => f.key === `fontSize.${k}`)), false, 'no field for them');
  const read = { ...structuredClone(defaults), fontSize: { ...defaults.fontSize, h1: '2.5rem', h3: '1.25rem' } };
  const changed = withThemeValue(read, byKey['fontSize.md'], '1.0625rem');
  assert.deepEqual(changed.fontSize, { ...defaults.fontSize, md: '1.0625rem', h1: '2.5rem', h3: '1.25rem' }, 'a size changed on the screen keeps them');
  assert.deepEqual(withDefaults(read, defaults, fields).fontSize, { ...defaults.fontSize, h1: '2.5rem', h3: '1.25rem' }, 'the default values keep them, as the fonts');
  assert.deepEqual(themeBody(changed, null).theme.fontSize, changed.fontSize, 'and they are sent');
  assert.doesNotThrow(() => validateTheme(schema, changed));
  // An import may set them: the list of what changes names them in words, as a field's name.
  for (const k of schema.theme.fontSizeOptional) assert.match(keyWords(fields, `fontSize.${k}`), new RegExp(`^見出し ${k[1]} の文字サイズ`));
  assert.equal(keyWords(fields, 'fontSize.md'), byKey['fontSize.md'].label);
  assert.equal(keyWords(fields, 'shade'), 'shade');
});

test('what the renderer refuses besides the fields', () => {
  assert.match(otherProblem(schema, { ...defaults, shade: 'x' }, fields), /この画面に無い項目.*shade/);
  assert.match(otherProblem(schema, { ...defaults, font: { body: 'x;}' } }, fields), /フォント/);
  assert.equal(otherProblem(schema, withThemeValue(defaults, byKey['color.text'], 'x'), fields), null, 'a field\'s own problem is said under it');
});

test('every weight offered for the buttons is one the renderer takes', () => {
  assert.equal(WEIGHTS.length, 9);
  for (const [w] of WEIGHTS) assert.doesNotThrow(() => validateTheme(schema, withThemeValue(defaults, byKey['font.buttonWeight'], w)), w);
  assert.deepEqual(byKey['font.buttonWeight'].choices, WEIGHTS);
});

test('what to write is said once for a group; "任意" where the others of the group may not be left out', () => {
  for (const g of groups) assert.match(g.hint ?? '', /./, `${g.title} says what to write`);
  const group = (key) => groups.find((g) => g.fields.some((f) => f.key === key));
  assert.equal(markedOptional(group('color.border'), byKey['color.border']), true);
  assert.equal(markedOptional(group('color.text'), byKey['color.text']), false);
  assert.equal(markedOptional(group('font.lineHeight'), byKey['font.lineHeight']), true);
  assert.equal(markedOptional(group('decor.header'), byKey['decor.header']), false, 'a group of optional ones says so once');
  assert.match(byKey['font.lineHeight'].hint, /1〜3\.99/);
  assert.match(byKey.breakpoint.hint, /スマホ表示/);
  assert.equal(byKey['space.md'].hint, '');
});

test('the colour chooser', () => {
  assert.equal(colorForPicker('#0B57D0'), '#0b57d0');
  assert.equal(colorForPicker('#abc'), '#aabbcc');
  assert.equal(colorForPicker('#0b57d0cc'), '#0b57d0');
  assert.equal(colorForPicker('blue'), null);
  assert.equal(colorForPicker(''), null);
  assert.equal(colorFromPicker('#FF0000', '#0b57d0cc'), '#ff0000cc', 'the alpha stays');
  assert.equal(colorFromPicker('#ff0000', '#abc'), '#ff0000');
});

test('the theme read, in the form the server writes it', () => {
  const hash = 'a'.repeat(64);
  assert.deepEqual(readTheme({ wge: 1, ok: true, theme: { radius: '0' }, hash, default: defaults }), { theme: { radius: '0' }, hash, defaults, problem: null });
  assert.deepEqual(readTheme({ wge: 1, ok: true, theme: null, hash: null, default: defaults }), { theme: null, hash: null, defaults, problem: null });
  assert.deepEqual(readTheme({ wge: 1, ok: true, theme: null, hash, default: defaults, problem: 'Syntax error' }).problem, 'Syntax error');
  assert.equal(readTheme({ wge: 1, ok: true, theme: [], hash: 'x', default: defaults }).hash, null, 'not a hash');
  assert.equal(readTheme({ wge: 1, ok: true, theme: [], hash: null, default: defaults }).theme, null);
  assert.equal(readTheme({ ok: false, reason: 'forbidden' }), null);
  assert.equal(readTheme({ ok: true, theme: null }), null, 'no default: not the answer');
  assert.deepEqual(themeBody({ radius: '0' }, null), { theme: { radius: '0' }, expectedHash: null });
});

test('the server\'s refusals, on the field they name or for the form', () => {
  assert.deepEqual(themeRefusal({ ok: false, reason: 'theme-invalid', key: 'color.primary', message: 'E_THEME color.primary: 使えない値です' }, fields, manageRefusal).field, 'color.primary');
  assert.match(themeRefusal({ ok: false, reason: 'theme-invalid', key: 'color.primary' }, fields, manageRefusal).text, /#rrggbb/);
  assert.deepEqual(themeRefusal({ ok: false, reason: 'theme-invalid', key: 'shade' }, fields, manageRefusal), { field: null, text: '色・スタイルに使えない値があります（設定名: shade）。' });
  assert.match(themeRefusal({ ok: false, reason: 'theme-stylesheet' }, fields, manageRefusal).text, /フォント/);
  assert.match(themeRefusal({ ok: false, reason: 'theme-changed' }, fields, manageRefusal).text, /再読み込み/);
  assert.match(themeRefusal({ ok: false, reason: 'busy' }, fields, manageRefusal).text, /少し待って/);
  assert.match(themeRefusal({ ok: false, reason: 'edition-past' }, fields, manageRefusal).text, /過去/);
  assert.equal(themeRefusal({ ok: false, reason: 'storage' }, fields, manageRefusal).field, null);
});

test('the same theme in JSON, whatever the order of its keys', () => {
  assert.ok(sameJson({ a: 1, b: { c: 2, d: 3 } }, { b: { d: 3, c: 2 }, a: 1 }));
  assert.ok(!sameJson({ a: 1 }, { a: '1' }));
  assert.ok(!sameJson({ a: [1, 2] }, { a: [2, 1] }));
  assert.ok(sameJson(null, null));
});

test('the theme\'s versions before (site-settings.md §6): read, named by their time, and what restoring says', () => {
  const hash = (c) => c.repeat(64);
  const read = readHistory({
    ok: true, hash: hash('a'), kept: 20,
    versions: [
      { name: 'theme-20261212-011500.json', at: Date.UTC(2026, 11, 12, 1, 15), hash: hash('a'), theme: { color: { primary: '#123456' } }, current: true },
      { name: 'theme-20261211-230000-2.json', at: Date.UTC(2026, 11, 11, 23, 0), hash: hash('b'), theme: null, current: false, problem: 'theme-x.json is not JSON' },
      // Not of the form a server makes: left out.
      { name: '../theme.json', at: 1, hash: hash('c'), theme: {}, current: false },
      { name: 'theme-20261210-000000.json', at: 'soon', hash: hash('d'), theme: {}, current: false },
    ],
  });
  assert.deepEqual(read.versions.map((v) => v.name), ['theme-20261212-011500.json', 'theme-20261211-230000-2.json']);
  assert.equal(read.kept, 20);
  assert.equal(read.versions[0].current, true);
  assert.equal(read.versions[1].theme, null);
  assert.equal(read.versions[1].problem, 'theme-x.json is not JSON');
  assert.equal(readHistory({ ok: false, reason: 'not-found' }), null);
  assert.equal(readHistory({ ok: true }), null);
  // Its time as the screen shows it, in the time zone given (the browser's on the screen), with the
  // seconds: two saves within a minute are told apart.
  assert.equal(historyLabel(Date.UTC(2026, 11, 12, 1, 15, 5), 'Asia/Tokyo'), '2026/12/12 10:15:05');
  assert.equal(historyLabel(Date.UTC(2026, 11, 11, 23, 0), 'UTC'), '2026/12/11 23:00:00');
  // Three colours to tell them apart (background, text, main colour), the default's where a version has none; never a value that is no colour.
  assert.deepEqual(historySwatches({ color: { primary: '#123456', background: 'url(x)' } }, defaults), ['#ffffff', '#1f2328', '#123456']);
  assert.deepEqual(historySwatches(null, defaults), []);
  // The question, and what is said after.
  assert.equal(restoreQuestion('2026/12/12 10:15', false), '「2026/12/12 10:15」の色・スタイルを復元しますか？\n公開中のページも更新します。今の色・スタイルは履歴に残るので、あとで戻せます。');
  assert.match(restoreQuestion('2026/12/12 10:15', true), /\nこの画面で保存していない変更は失われます。$/);
  assert.equal(restoredWords('2026/12/12 10:15', 3), '「2026/12/12 10:15」の色・スタイルを復元しました。公開中のページ 3 件を更新しました。');
  assert.equal(restoredWords('2026/12/12 10:15', 0), '「2026/12/12 10:15」の色・スタイルを復元しました。');
  // The server's refusals in the screen's words.
  assert.match(restoreRefusal({ ok: false, reason: 'theme-changed' }, manageRefusal), /ほかの人が先に/);
  assert.match(restoreRefusal({ ok: false, reason: 'version-unknown' }, manageRefusal), /この版は見つかりません。履歴を再読み込みしてください。/);
  assert.match(restoreRefusal({ ok: false, reason: 'theme-invalid', message: 'x' }, manageRefusal), /この版は今の色・スタイルの決まりに合わないため、復元できません。/);
  assert.match(restoreRefusal({ ok: false, reason: 'theme-stylesheet' }, manageRefusal), /フォントの読み込み先が今と違うため/);
  assert.equal(restoreRefusal({ ok: false, reason: 'whatever' }, manageRefusal), '復元できませんでした。もう一度試してください。');
});

test('saved or put back, but a file of the site not written (the folder full; the review of #196): said, and what comes next', () => {
  assert.equal(themeUnsavedWords('色・スタイルを保存しました', ['style.css'], true), '色・スタイルを保存しましたが、サーバーに書き込めなかったファイルがあります（style.css）。公開中のページは前の見た目のままです。サーバーの空き容量を確認してください。書き込めるようになれば、自動で書き直します。');
  assert.match(themeUnsavedWords('「2026/12/12 10:15:05」の色・スタイルを復元しました', ['style.css', 'index.html'], false), /^「2026\/12\/12 10:15:05」の色・スタイルを復元しましたが、.*（style\.css ほか 1 件）。.*空きができたら、もう一度操作してください。$/);
  assert.equal(themeUnsavedWords('色・スタイルを保存しました', [], true), '');
  assert.equal(themeUnsavedWords('色・スタイルを保存しました', undefined, true), '');
});
