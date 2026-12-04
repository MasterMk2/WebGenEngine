import { test } from 'node:test';
import assert from 'node:assert/strict';
import { editionLine, editionOf, pinnedHref } from './edition-core.mjs';

const prepared = { id: '2027', label: '2027 年のサイト', state: 'preparing' };

test('ping without editions names none', () => {
  assert.equal(editionOf({ wge: 1, ok: true, site: true }), null);
  assert.equal(editionOf(null), null);
  assert.equal(editionOf({ ok: true, edition: prepared }), null, 'not an answer of the API');
});

test('ping names the edition, in the form the server writes it', () => {
  assert.deepEqual(editionOf({ wge: 1, ok: true, edition: { ...prepared, more: 1 } }), prepared);
  assert.equal(editionOf({ wge: 1, edition: { ...prepared, id: 'Bad!' } }), null);
  assert.equal(editionOf({ wge: 1, edition: { ...prepared, state: 'gone' } }), null);
  assert.equal(editionOf({ wge: 1, edition: { ...prepared, label: 3 } }), null);
  assert.equal(editionOf({ wge: 1, edition: [prepared] }), null);
});

test('the line says which edition and what publishing does', () => {
  assert.equal(editionLine(prepared), '2027 年のサイト（準備中）を直しています。公開すると、検索には出ない試しの場所に出ます。');
  assert.equal(editionLine({ ...prepared, label: '2026 年のサイト', state: 'live' }), '2026 年のサイト（公開中）を直しています。');
  assert.equal(editionLine({ ...prepared, state: 'past' }), '2027 年のサイト（過去）です。読むだけで、直せません。');
});

test('an editor opened without /e/<id> goes to the same page under it, hash kept', () => {
  assert.equal(pinnedHref('https://app.example/site-editor/editor/index.html#p=top', prepared), 'https://app.example/site-editor/e/2027/editor/index.html#p=top');
  assert.equal(pinnedHref('https://app.example/editor/posts.html', prepared), 'https://app.example/e/2027/editor/posts.html');
  assert.equal(pinnedHref('https://app.example/site-editor/editor/', prepared), 'https://app.example/site-editor/e/2027/editor/');
});

test('one opened under /e/<id>, or without an edition, stays', () => {
  assert.equal(pinnedHref('https://app.example/site-editor/e/2027/editor/index.html', prepared), null);
  assert.equal(pinnedHref('https://app.example/site-editor/editor/index.html', null), null);
  assert.equal(pinnedHref('https://app.example/other/page.html', prepared), null);
});
