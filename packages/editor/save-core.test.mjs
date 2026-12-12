// node --test packages/editor/save-core.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { backToSaved, lostSaveFound } from './save-core.mjs';

test('back to the text saved after a failure: what is said no more, and what is asked first', () => {
  assert.equal(backToSaved(null), 'none');
  // A refusal for what the text held (a slot on a page, 422): it is gone with the text.
  assert.equal(backToSaved('part-slot'), 'clear');
  assert.equal(backToSaved('refused', 'このフォームは…'), 'clear');
  // Who saves, and the front: still said.
  assert.equal(backToSaved('refused', null), 'keep');
  assert.equal(backToSaved('blocked'), 'keep');
  // The review of #224 (low 2): no answer came; the request may have been saved, so the server is asked.
  assert.equal(backToSaved('network'), 'ask');
});

test('the review of #224 (low 2): the draft the server has decides whether the text back is saved', () => {
  assert.equal(lostSaveFound(null, 3, 'b'), 'retry', 'not read: asked again');
  assert.equal(lostSaveFound({ revision: 3, source: 'a' }, 3, 'b'), 'clear', 'nothing saved since: saved as it is');
  assert.equal(lostSaveFound({ revision: 4, source: 'b' }, 3, 'b'), 'adopt', 'the text sent was saved: taken, then saved over');
  assert.equal(lostSaveFound({ revision: 4, source: 'c' }, 3, 'b'), 'conflict', 'another\'s: a conflict');
  assert.equal(lostSaveFound({ revision: 4, source: 'b' }, 3, null), 'conflict', 'no text known as lost: a conflict');
});
