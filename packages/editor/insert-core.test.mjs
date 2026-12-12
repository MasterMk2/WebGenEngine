import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { FLAT_UP_TO, GROUP_OF, GROUPS, KEYWORDS, matches, menuSections, normalize } from './insert-core.mjs';
import { FORM_MENU, FORM_PRESET_NAMES } from './forms-core.mjs';
import { PATTERNS } from './patterns.mjs';

// The editor's menu as editor.mjs lists it today (its MENU), each with the words it shows.
const MENU = [
  ['Heading', '見出し'], ['Text', '文章'], ['BulletList', '箇条書き'], ['NumberedList', '番号つきリスト'], ['Image', '画像'], ['Button', 'ボタン'],
  ['Card', 'カード'], ['Notice', 'お知らせ枠'], ['Embed', '地図・埋め込み'], ['Table', '表'], ['Video', '動画（YouTube）'], ['Quote', '引用'], ['Details', '折りたたみ（よくある質問）'], ['Divider', '区切り線'],
  ['Hero', 'ページの冒頭'], ['Nav', 'メニュー'], ['SkipLink', '本文へ移動のリンク'], ['Section', '区画'], ['Stack', '並び'], ['Grid', '格子'], ['ContactForm', 'お問い合わせフォーム'],
];
const item = ([name, label]) => ({ key: name, name, label });
const page = () => [...MENU.map(item), ...PATTERNS.map((p) => ({ key: p.id, name: p.id, label: p.name, keywords: p.keywords, group: 'patterns' })), { key: 'Collection:events', name: 'Collection', label: 'データの一覧（催し）' }];

test("every block of the editor's menu has a group and words to be found by", () => {
  const names = [...MENU.map(([n]) => n), 'NavLink', 'Row', 'HeaderCell', 'Cell', 'ListItem', 'LangSwitch', 'Collection', ...FORM_MENU];
  for (const name of names) {
    assert.ok(GROUPS.some((g) => g.id === GROUP_OF[name]), name);
    assert.ok(KEYWORDS[name], name);
  }
  assert.ok(Object.keys(FORM_PRESET_NAMES).every((n) => GROUP_OF[n] === 'form'));
});

test('a page\'s menu is drawn in its groups, in their order, the blocks in the order given', () => {
  const { flat, sections, shown, total } = menuSections(page());
  assert.equal(flat, false);
  assert.equal(shown, total);
  assert.deepEqual(sections.map((s) => s.id), ['basic', 'media', 'lists', 'patterns', 'layout', 'site', 'form', 'data']);
  assert.deepEqual(sections[0].items.map((i) => i.name), ['Heading', 'Text', 'Button', 'Quote', 'Details', 'Divider'], 'a heading is still the first');
  assert.deepEqual(sections[3].items.map((i) => i.name), ['Hero', ...PATTERNS.map((p) => p.id)]);
  assert.deepEqual(sections[1].items.map((i) => i.label), ['画像', '地図・埋め込み', '動画（YouTube）']);
});

test('a block the groups do not know goes in 「その他」 at the end, so none is lost', () => {
  const { sections } = menuSections([...page(), { key: 'Sponsor', name: 'Sponsor', label: '合成の新しい部品' }]);
  assert.deepEqual(sections.at(-1), { id: 'other', label: 'その他', items: [{ key: 'Sponsor', name: 'Sponsor', label: '合成の新しい部品', group: 'other', keywords: '' }] });
});

test('where few blocks may go (a table, a list, a form) the menu is the plain list it was, never narrowed down', () => {
  const row = [item(['Row', '行'])];
  assert.deepEqual(menuSections(row, 'ちず'), { flat: true, sections: [{ id: null, label: null, items: [{ key: 'Row', name: 'Row', label: '行', group: 'lists', keywords: KEYWORDS.Row }] }], shown: 1, total: 1 });
  // Up to FLAT_UP_TO blocks, a plain list; one more, its groups.
  const form = [item(['Text', '文章']), ...FORM_MENU.map((n) => item([n, FORM_PRESET_NAMES[n]]))];
  const few = form.slice(0, FLAT_UP_TO);
  assert.equal(menuSections(few).flat, true);
  assert.equal(menuSections([...few, item(['Heading', '見出し'])]).flat, false);
  // A form's own blocks are more than that since the kinds of D26 (forms.md §2.2): in their groups (words, the form's), with the search.
  assert.ok(form.length > FLAT_UP_TO);
  assert.deepEqual(menuSections(form).sections.map((s) => s.id), ['basic', 'form']);
});

test('typing narrows the menu down by its words, its readings, its other names and the words of its group', () => {
  const find = (q) => menuSections(page(), q).sections.flatMap((s) => s.items.map((i) => i.key));
  assert.deepEqual(find('地図'), ['Embed', 'PatternAccess']);
  assert.deepEqual(find('ちず'), ['Embed', 'PatternAccess'], 'a reading typed before converting');
  assert.deepEqual(find('チズ'), ['Embed', 'PatternAccess'], 'katakana as hiragana');
  assert.ok(find('りょうきん').includes('PatternPricing'));
  assert.ok(find('ＦＡＱ').includes('Details') && find('faq').includes('PatternFaq'), 'full-width and capitals');
  assert.deepEqual(find('パターン 写真'), ['PatternStaff', 'PatternMediaText'], 'every word, the group\'s name too');
  assert.equal(menuSections(page(), ' 　').shown, page().length, 'spaces alone narrow nothing');
  assert.deepEqual(find('ぱたーん').length, PATTERNS.length + 1, 'the patterns and the page\'s opening');
  const none = menuSections(page(), '合成のない言葉');
  assert.deepEqual([none.sections, none.shown], [[], 0]);
});

test('text is compared in one form: full-width letters, capitals, katakana and spaces', () => {
  assert.equal(normalize('ＡＢＣ ｄｅ'), 'abcde');
  assert.equal(normalize('カード　ヴ'), 'かーどゔ');
  assert.equal(matches({ label: '見出し', keywords: 'みだし' }, 'ミダシ'), true);
  assert.equal(matches({ label: '見出し', keywords: 'みだし' }, 'みだし ひょう'), false);
});

test("editor.mjs's menu still lists the names this test takes as its menu", () => {
  // If the editor's menu changes, this list follows it (the groups above are checked against it).
  const source = readFileSync(new URL('./editor.mjs', import.meta.url), 'utf8');
  for (const [name] of MENU) assert.match(source, new RegExp(`'${name}'`), name);
});
