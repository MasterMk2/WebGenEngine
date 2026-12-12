// node --test packages/editor/placeholders-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { isPlaceholderWords, placeholderChosenWords, placeholderSentences, placeholderTextsIn, placeholderTextWords } from './placeholders-core.mjs';
import { patternSource } from './patterns.mjs';
import { footerSource, pagesOf, pageSource } from './starter-core.mjs';

const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
const sf = createSourceFormat(schema);
const TEXT = new Set(schema.components.filter((c) => c.kind === 'text').map((c) => c.name));
const found = (source) => placeholderTextsIn(sf.toJSON(sf.parse(source)), TEXT);

test('the sentences written to be replaced are read from what the patterns, the starting pages and the footer write', () => {
  const all = placeholderSentences();
  for (const s of [
    'いちばん伝えたいことを 1〜2 文で書きます。', // a pattern's
    '答えを書きます。',
    '質問を書きます（例：初めてでも大丈夫ですか？）', // a disclosure's question, an attribute
    '味や材料、おすすめの理由を書きます。', // a shop's starting page
    '住所・電話番号など、どのページにも出しておきたいことを書きます。', // the footer
  ]) assert.ok(all.has(s), s);
  assert.ok(!all.has('毎日ブログを書きます。'));
});

test('placeholder words: a sentence as a whole, a number left to fill in', () => {
  for (const w of ['答えを書きます。', '料金の目安：〇〇円から', '〇,〇〇〇円', '〒000-0000 住所を書きます', '〇〇駅から歩いて〇分', '〇曜日・祝日', '月〇回・1 回〇〇分', 'あり（〇台）', '〇〇〇〇年〇月', '  答えを書きます。 ']) {
    assert.equal(isPlaceholderWords(w), true, w);
  }
});

test('words meant as written are not taken for placeholders (what is said, not refused, but still)', () => {
  for (const w of [
    '〇×クイズで遊びましょう', // 〇 not before a unit
    '〇〇さん、ようこそ',
    '電話：03-0000-0000', // 000-0000 inside a longer number
    '郵便番号は 100-0000 です',
    '毎日ブログを書きます。', // a sentence of one's own ending so
    '質問に答えを書きます。', // a sentence holding one of them, not one of them
    '営業時間は 10 時〜18 時です',
    '',
  ]) {
    assert.equal(isPlaceholderWords(w), false, w);
  }
});

test('the blocks a page holds them in, in its order: paragraphs, cells, a disclosure\'s question; a page of its own words has none', () => {
  const got = found(patternSource('PatternPricing'));
  assert.ok(got.some((f) => f.words === '〇,〇〇〇円') && got.some((f) => f.words === '料金の目安：〇〇円から' || f.words.includes('〇〇円')), JSON.stringify(got));
  const faq = found(patternSource('PatternFaq'));
  assert.ok(faq.some((f) => f.words.startsWith('質問を書きます（例：')) && faq.some((f) => f.words === '答えを書きます。'), JSON.stringify(faq));
  // Each found is a block of words (or a disclosure), at its own path.
  const doc = sf.parse(patternSource('PatternFaq'));
  for (const f of faq) {
    const node = f.path.reduce((n, i) => n.children[i], doc);
    assert.ok(TEXT.has(node.type) || node.type === 'Details', node.type);
  }
  assert.deepEqual(found('<Section>\n  <Heading level="2">料金</Heading>\n  <Text>〇×クイズの会は 1,000 円です。</Text>\n  <Text>毎日ブログを書きます。</Text>\n</Section>\n'), []);
  // The starting pages and the footer, as they are made.
  const shop = pagesOf('shop');
  const ctx = { kind: 'shop', siteName: '合成の店', blog: false, forms: true, year: 2026, links: Object.fromEntries(shop.map((p) => [p.key, '/'])) };
  assert.ok(found(pageSource(ctx, shop.find((p) => p.key === 'access'))).some((f) => f.words.includes('000-0000')));
  assert.equal(found(footerSource(ctx)).length, 1);
});

test('the words of the question and of the choice', () => {
  const two = [{ path: [0], words: '料金の目安：〇〇円から' }, { path: [1], words: 'いちばん伝えたいことを 1〜2 文で書きます。' }];
  assert.equal(placeholderTextWords(two, '公開'), 'ひな形の仮の文が 2 か所に残っています（「料金の目安：〇〇円から」など）。このまま公開しますか？\n「キャンセル」を押すと、最初の仮の文を選択します。');
  assert.equal(placeholderTextWords(two.slice(0, 1), '予約'), 'ひな形の仮の文が 1 か所に残っています（「料金の目安：〇〇円から」）。このまま予約しますか？\n「キャンセル」を押すと、その仮の文を選択します。');
  assert.equal(placeholderChosenWords(two, 0), '仮の文「料金の目安：〇〇円から」を選択しました。書き換えるか、不要な場合は削除してください。ほかに 1 か所あります。');
  assert.equal(placeholderChosenWords(two, 1), '仮の文「いちばん伝えたいことを 1〜2 文で書き…」を選択しました。書き換えるか、不要な場合は削除してください。');
});
