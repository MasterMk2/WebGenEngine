import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createFonts } from '../source/js/fonts.mjs';
import { choiceWords, compareSlots, draftDiffers, fontLinks, fontsLineWanted, fontValueWords, goneIds, publishedWords, SAMPLE, sampleStylesheet, themeFontWords, withChoice } from './design-core.mjs';

const fonts = createFonts(JSON.parse(readFileSync(new URL('../source/fonts.json', import.meta.url), 'utf8')));
const theme = JSON.parse(readFileSync(new URL('../source/theme.default.json', import.meta.url), 'utf8'));

test('the theme\'s own fonts in words: the candidate whose stack it is, the body\'s for the headings without one', () => {
  assert.equal(themeFontWords(fonts, theme, 'body'), 'ゴシック・端末');
  assert.equal(themeFontWords(fonts, theme, 'heading'), '本文と同じ（ゴシック・端末）');
  const own = { ...theme, font: { body: '"Own Sans", sans-serif', heading: fonts.fontOf('shippori-mincho').stack } };
  assert.equal(themeFontWords(fonts, own, 'body'), 'テーマのフォント');
  assert.equal(themeFontWords(fonts, own, 'heading'), 'Shippori Mincho・Google');
});

test('a choice in words, a font that left the list said so', () => {
  assert.equal(choiceWords(fonts, theme, { fonts: {} }, 'heading'), 'テーマのまま：本文と同じ（ゴシック・端末）');
  assert.equal(choiceWords(fonts, theme, { fonts: { heading: 'zen-maru-gothic' } }, 'heading'), 'Zen Maru Gothic・Google');
  assert.equal(choiceWords(fonts, theme, { fonts: { body: 'system-mincho' } }, 'body'), '明朝・端末');
  assert.match(choiceWords(fonts, theme, { fonts: { body: 'gone-font' } }, 'body'), /候補にないフォント（gone-font）/);
  assert.deepEqual(goneIds(fonts, { fonts: { body: 'gone-font', heading: 'zen-maru-gothic' } }), ['gone-font']);
});

test('whether the draft changes anything: an empty design is the theme alone', () => {
  assert.equal(draftDiffers({ fonts: {} }, null), false);
  assert.equal(draftDiffers({ fonts: {} }, { fonts: {} }), false);
  assert.equal(draftDiffers({ fonts: { body: 'noto-sans-jp' } }, null), true);
  assert.equal(draftDiffers({ fonts: { body: 'noto-sans-jp' } }, { fonts: { body: 'noto-sans-jp' } }), false);
  assert.equal(draftDiffers({ fonts: { body: 'noto-sans-jp' } }, { fonts: { body: 'noto-sans-jp', heading: 'zen-maru-gothic' } }), true);
});

test('each slot live and drafted, and whether it changes', () => {
  const rows = compareSlots(fonts, theme, { fonts: { heading: 'zen-maru-gothic' } }, { fonts: { body: 'biz-udpgothic', heading: 'zen-maru-gothic' } });
  assert.deepEqual(rows.map((r) => [r.label, r.changed]), [['本文', true], ['見出し', false]]);
  assert.equal(rows[0].live, 'テーマのまま：ゴシック・端末');
  assert.equal(rows[0].draft, 'BIZ UDPGothic・Google');
  assert.equal(compareSlots(fonts, theme, null, { fonts: {} }).some((r) => r.changed), false);
});

test('a choice sets a slot, or gives it back to the theme', () => {
  const d = withChoice({ fonts: { body: 'noto-sans-jp' } }, 'heading', 'zen-maru-gothic');
  assert.deepEqual(d, { fonts: { body: 'noto-sans-jp', heading: 'zen-maru-gothic' } });
  assert.deepEqual(withChoice(d, 'body', null), { fonts: { heading: 'zen-maru-gothic' } });
  assert.deepEqual(withChoice(null, 'body', 'system-gothic'), { fonts: { body: 'system-gothic' } });
});

test('the samples\' stylesheet: every Google candidate, only the samples\' letters', () => {
  const url = new URL(sampleStylesheet(fonts));
  assert.equal(url.origin + url.pathname, 'https://fonts.googleapis.com/css2');
  assert.equal(url.searchParams.getAll('family').length, fonts.fonts.filter((f) => f.kind === 'google').length);
  const letters = url.searchParams.get('text');
  for (const c of Object.values(SAMPLE).join('')) if (c.trim() !== '') assert.ok(letters.includes(c), c);
  assert.equal(new Set(letters).size, [...letters].length, 'each letter once');
  assert.equal(url.searchParams.get('display'), 'swap');
});

test('the preview\'s links: none, one, or the operator\'s and Google\'s, & as a reference', () => {
  assert.equal(fontLinks(theme), '');
  const designed = fonts.apply({ ...theme, font: { ...theme.font, stylesheet: 'https://fonts.example/a.css?x=1&y=2' } }, { fonts: { heading: 'zen-maru-gothic' } });
  assert.equal(fontLinks(designed), '<link rel="stylesheet" href="https://fonts.example/a.css?x=1&amp;y=2" data-wge-font=""><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Zen+Maru+Gothic:wght@400;700&amp;display=swap" data-wge-font="">');
});

test('the words after publishing and taking back, and the editor\'s field', () => {
  assert.equal(publishedWords('publish', 3), 'フォントを公開しました。公開中のページ 3 件を更新しました。');
  assert.equal(publishedWords('undo'), '公開を取り消し、前のフォントに戻しました。');
  const designed = fonts.apply(theme, { fonts: { heading: 'zen-maru-gothic' } });
  assert.deepEqual(fontValueWords(fonts, designed), { body: '本文のフォント（ゴシック・端末）', heading: '見出しのフォント（Zen Maru Gothic・Google）' });
});

test('the line that the fonts could not be loaded: not where the roles are not known (behind a front)', () => {
  // Behind a front (trusted-front.php) and with router.php, ping answers without an account.
  assert.equal(fontsLineWanted({ wge: 1, ok: true, siteUrl: 'https://example.invalid/', site: true }), false);
  assert.equal(fontsLineWanted({ wge: 1, ok: true }), false);
  // Signed in on a server with accounts of its own: as before.
  assert.equal(fontsLineWanted({ wge: 1, ok: true, account: { name: 'writer', role: 'writer', can: ['edit'] } }), true);
  // The editor alone (no answer of the API), an answer not of the API, and a refusal: as before.
  assert.equal(fontsLineWanted(null), true);
  assert.equal(fontsLineWanted({ ok: true }), true);
  assert.equal(fontsLineWanted({ wge: 1, ok: false, reason: 'unauthenticated', login: true }), true);
});
