import { test } from 'node:test';
import assert from 'node:assert/strict';
import { liveStateKey, liveStateOf } from './live-state-core.mjs';

test('what is saved, against what the site shows', () => {
  assert.equal(liveStateOf({ serverMode: true, source: 'b', publishedSource: 'a' }), 'changed');
  assert.equal(liveStateOf({ serverMode: true, source: 'a', publishedSource: 'a' }), 'same');
  assert.equal(liveStateOf({ serverMode: true, source: 'a', publishedSource: null }), 'never');
  assert.equal(liveStateOf({ serverMode: true, source: 'a', publishedSource: undefined }), 'never');
  // A new address or a translation behind its original: the site does not show it yet.
  assert.equal(liveStateOf({ serverMode: true, source: 'a', publishedSource: 'a', moving: true }), 'changed');
  assert.equal(liveStateOf({ serverMode: true, source: 'a', publishedSource: 'a', behind: true }), 'changed');
  // Working on a file: no site to compare with.
  assert.equal(liveStateOf({ serverMode: false, source: 'b', publishedSource: 'a' }), null);
});

test('each state has its words', () => {
  assert.equal(liveStateKey('changed'), 'editor.save-state.live.changed');
  assert.equal(liveStateKey('same'), 'editor.save-state.live.same');
  assert.equal(liveStateKey('never'), 'editor.save-state.live.never');
  assert.equal(liveStateKey(null), null);
});
