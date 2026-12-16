import { test } from 'node:test';
import assert from 'node:assert/strict';
import { editorHrefOf, firstYear, readYear, rowsOf, summaryOf, whatWord } from './year-check-core.mjs';

test('the year looked for first', () => {
  assert.equal(firstYear({ id: '2027', label: '2027 年版' }, '2026-12-15'), 2026);
  assert.equal(firstYear({ id: 'next', label: '第13回（2028）' }, '2026-12-15'), 2027);
  assert.equal(firstYear(null, '2026-12-15'), 2026);
  assert.equal(firstYear({ id: 'next', label: '来年' }, '2027-01-02'), 2027);
});

test('a year typed', () => {
  assert.equal(readYear(' 2026 '), 2026);
  assert.equal(readYear('２０２６'), 2026);
  assert.equal(readYear('26'), null);
  assert.equal(readYear('1999'), null);
  assert.equal(readYear('2026年'), null);
});

test('the rows: the header and footer, pages, posts; anything else left out', () => {
  const rows = rowsOf({ ok: true, pages: [
    { id: 'news-1', kind: 'post', title: 'お知らせ', count: 2, hits: [{ what: 'year', text: '2026年' }, { what: 'bad', text: 'x' }] },
    { id: 'top', kind: 'page', title: 'トップ', count: 1, hits: [{ what: 'count', text: '第12回' }] },
    { id: 'part-footer', kind: 'part', title: '', count: 1, hits: [] },
    { id: 'none', kind: 'page', title: 'x', count: 0, hits: [] },
    { id: 'X', kind: 'page', title: 'x', count: 1, hits: [] },
  ] });
  assert.deepEqual(rows.map((r) => r.id), ['part-footer', 'top', 'news-1']);
  assert.deepEqual(rows[2].hits, [{ what: 'year', text: '2026年' }]);
  assert.equal(rowsOf({ ok: false }), null);
});

test('words', () => {
  assert.notEqual(whatWord('era'), whatWord('year'));
  assert.notEqual(whatWord('count'), whatWord('year'));
  assert.match(summaryOf([], 2026), /2026/);
  assert.match(summaryOf([{ count: 2 }, { count: 3 }], 2026), /2.*5|5.*2/);
  assert.equal(editorHrefOf('about'), 'index.html#p=about');
});
