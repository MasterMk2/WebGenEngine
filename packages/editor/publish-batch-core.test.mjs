import { test } from 'node:test';
import assert from 'node:assert/strict';
import { nameOf, noteOf, rowProblem, rowsOf, sendOrder, summaryOf } from './publish-batch-core.mjs';

const answer = {
  ok: true,
  pages: [
    { id: 'news-1', kind: 'post', title: 'お知らせ', published: false, revision: 1 },
    { id: 'about', kind: 'page', title: '概要', published: true, revision: 3, path: 'about.html' },
    { id: 'part-header', kind: 'part', published: true, revision: 2 },
    { id: 'BAD', kind: 'page', title: 'x', published: false, revision: 1 },
    { id: 'plan', kind: 'layout', title: 'x', published: false, revision: 1 },
    { id: 'zero', kind: 'page', title: 'x', published: false, revision: 0 },
    { id: 'part-footer-en', kind: 'part', published: false, revision: 1, lang: 'en' },
  ],
};

test('rows: the header and footer, then pages, then posts; anything else left out', () => {
  const rows = rowsOf(answer);
  assert.deepEqual(rows.map((r) => r.id), ['part-header', 'part-footer-en', 'about', 'news-1']);
  assert.deepEqual(rows[2], { id: 'about', kind: 'page', title: '概要', published: true, revision: 3 });
  assert.equal(rows[1].lang, 'en');
  assert.equal(rowsOf({ ok: false }), null);
  assert.equal(rowsOf({ ok: true }), null);
  assert.deepEqual(rowsOf({ ok: true, pages: [] }), []);
});

test('names and notes', () => {
  const [header, footer, about] = rowsOf(answer);
  assert.equal(nameOf(header), 'ヘッダー');
  assert.equal(nameOf(footer, { en: '英語' }), 'フッター（英語）');
  assert.equal(nameOf(about), '概要');
  assert.equal(nameOf({ ...about, title: ' ' }), '（タイトルなし）');
  assert.notEqual(noteOf(about), noteOf({ ...about, published: false }));
  assert.notEqual(noteOf(header), noteOf(about));
});

test('the chosen rows are sent with the header and footer first', () => {
  const rows = [...rowsOf(answer)].reverse();
  assert.deepEqual(sendOrder(rows, new Set(['news-1', 'part-header', 'about'])).map((r) => r.id), ['part-header', 'about', 'news-1']);
  assert.deepEqual(sendOrder(rows, new Set()), []);
});

test('why a row did not go', () => {
  assert.equal(rowProblem({ ok: true }), null);
  assert.match(rowProblem({ ok: false, reason: 'stale' }), /保存/);
  assert.equal(rowProblem({ ok: false, reason: 'past' }, (r) => (r.reason === 'past' ? '過ぎています' : null)), '過ぎています');
  assert.equal(rowProblem({ ok: false, reason: 'x', message: 'だめ' }), 'だめ');
  assert.equal(typeof rowProblem({ ok: false, reason: 'x' }), 'string');
});

test('the line once done', () => {
  const ok = { problem: null };
  const no = { problem: 'x' };
  assert.match(summaryOf([ok, ok]), /2/);
  assert.match(summaryOf([ok, no]), /1.*1/);
  assert.notEqual(summaryOf([ok], true), summaryOf([ok]));
});
