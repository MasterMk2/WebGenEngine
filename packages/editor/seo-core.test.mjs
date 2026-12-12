// Tests of a page's title for search results in the editor's right panel (seo-core.mjs,
// docs/design/wp-import.md §12.9): kept as the server keeps it, refused as it refuses it.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { SEO_TITLE_MAX, seoChanges, seoTitleHint, seoTitleProblem, seoTitleValue } from './seo-core.mjs';

test('one line, trimmed, as the server keeps it', () => {
  assert.equal(seoTitleValue('  合成の祭について \n| 合成の祭\t'), '合成の祭について | 合成の祭');
  assert.equal(seoTitleValue(''), '');
  assert.equal(seoTitleValue(undefined), '');
});

test('refused as Api::seoTitleOk refuses it: over 120 characters, a character that turns the writing', () => {
  assert.equal(SEO_TITLE_MAX, 120);
  assert.equal(seoTitleProblem(''), null);
  assert.equal(seoTitleProblem('あ'.repeat(120)), null);
  // Counted as characters (code points), as the server counts them: 120 emoji are 240 UTF-16 units.
  assert.equal(seoTitleProblem('😀'.repeat(120)), null);
  assert.match(seoTitleProblem('あ'.repeat(121)), /120 文字以内/);
  for (const c of ['‪', '‮', '⁦', '⁩', '\u0001', '\u007f']) {
    assert.match(seoTitleProblem(`合成${c}題名`), /書字方向を変える文字や表示されない文字/, JSON.stringify(c));
  }
  // The marks right-to-left writing needs stay.
  assert.equal(seoTitleProblem('合成‏題名‎'), null);
});

test('the note under the field: what an empty one writes, and how many characters', () => {
  assert.equal(seoTitleHint(''), '空のときは「ページのタイトル – サイトの名前」になります');
  assert.equal(seoTitleHint('合成の祭について'), '8 / 120 文字（サイトの名前は付けません）');
  // A site's top page, and its translations' (rendering.md §5.2): the site's name alone, as titleHint says.
  assert.equal(seoTitleHint('', { top: true }), '空のときは「サイトの名前」になります');
  assert.equal(seoTitleHint('合成', { top: true }), '2 / 120 文字（サイトの名前は付けません）');
});

// Two tabs of one page (the review of #253, I3): what one did is not put back by the other's save of
// its title, because only what was changed in a tab since it read them is sent (wp-import.md §12.9).
test('seoChanges: only what changed since the page was read is sent with a save of its names', () => {
  const read = { seoTitle: '', noindex: false };
  // Tab A saves its title: neither is sent, so tab B's noindex (on the server now) stays.
  assert.deepEqual(seoChanges({ seoTitle: '', noindex: false }, read), {});
  // Tab A changes them: each sent.
  assert.deepEqual(seoChanges({ seoTitle: '合成 | 合成の祭', noindex: false }, read), { seoTitle: '合成 | 合成の祭' });
  assert.deepEqual(seoChanges({ seoTitle: '', noindex: true }, read), { noindex: true });
  assert.deepEqual(seoChanges({ seoTitle: '  合成  ', noindex: true }, { seoTitle: 'x', noindex: false }), { seoTitle: '合成', noindex: true });
  // Taken off: sent as empty and false.
  assert.deepEqual(seoChanges({ seoTitle: '', noindex: false }, { seoTitle: '合成', noindex: true }), { seoTitle: '', noindex: false });
  // A title the server would refuse is not sent (it keeps its own).
  assert.deepEqual(seoChanges({ seoTitle: 'あ'.repeat(121), noindex: false }, read), {});
  // The same words typed with other spaces are no change.
  assert.deepEqual(seoChanges({ seoTitle: ' 合成  の祭 ', noindex: false }, { seoTitle: '合成 の祭', noindex: false }), {});
});
