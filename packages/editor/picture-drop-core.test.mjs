// Tests for picture-drop-core.mjs: pictures dropped or pasted into the editor (editor-ux.md §3.14).
// Usage: node --test packages/editor/picture-drop-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { carriesFiles, dropPlan, MAX_PICTURES, pastePlan, picturesIn, placeFor, stillFits } from './picture-drop-core.mjs';

// A page: [0] a section holding [0,0] a heading, [0,1] a picture, [0,2] a row of buttons holding
// [0,2,0] a button; [1] a section holding nothing. Only sections and the row's own kind take a
// picture here: the page, the row of buttons and the heading do not.
const TREE = {
  '': { type: 'Page', kids: 2 },
  '0': { type: 'Section', kids: 3 },
  '0,0': { type: 'Heading', kids: 0 },
  '0,1': { type: 'Image', kids: 0 },
  '0,2': { type: 'ButtonRow', kids: 1 },
  '0,2,0': { type: 'Button', kids: 0 },
  '1': { type: 'Section', kids: 0 },
};
const typeAt = (p) => TREE[p.join(',')]?.type ?? null;
const count = (p) => TREE[p.join(',')]?.kids ?? 0;
const canHold = (t) => t === 'Section';
const place = { typeAt, canHold };
const all = { typeAt, canHold, count, top: 2 };
const file = (type, name = 'a') => ({ type, name });

test('a drag carries files only when its types say so', () => {
  assert.equal(carriesFiles(['Files']), true);
  assert.equal(carriesFiles(['text/plain', 'Files']), true);
  assert.equal(carriesFiles(['text/plain']), false);
  assert.equal(carriesFiles(undefined), false);
});

test('only pictures an Image block takes are kept, in their order, up to the limit', () => {
  const r = picturesIn([file('image/png', '1'), file('application/pdf'), file('image/jpeg', '2'), file('image/svg+xml'), file('image/webp', '3'), file('image/gif', '4')]);
  assert.deepEqual(r.pictures.map((f) => f.name), ['1', '2', '3', '4']);
  assert.equal(r.notPictures, 2);
  assert.equal(r.over, 0);
  const many = picturesIn(Array.from({ length: MAX_PICTURES + 3 }, (_, i) => file('image/png', String(i))));
  assert.equal(many.pictures.length, MAX_PICTURES);
  assert.equal(many.over, 3);
  assert.deepEqual(picturesIn(null), { pictures: [], notPictures: 0, over: 0 });
});

test('a place in a box that takes a picture is kept; otherwise it climbs to after the box', () => {
  assert.deepEqual(placeFor([0], 1, place), { parent: [0], index: 1 });
  assert.deepEqual(placeFor([0, 2], 0, place), { parent: [0], index: 3 });
  // The page itself takes none here, and nothing is around it.
  assert.equal(placeFor([], 1, place), null);
});

test('one file dropped on a picture replaces it; two go in beside it', () => {
  const hit = { path: [0, 1], type: 'Image' };
  assert.deepEqual(dropPlan({ hit, target: { parent: [0], index: 2 }, count: 1 }, place), { kind: 'replace', path: [0, 1] });
  assert.deepEqual(dropPlan({ hit, target: { parent: [0], index: 2 }, count: 2 }, place), { kind: 'insert', parent: [0], index: 2 });
});

test('a drop elsewhere goes where its line is, or as near as a picture may stand', () => {
  assert.deepEqual(dropPlan({ hit: { path: [0, 0], type: 'Heading' }, target: { parent: [0], index: 1 }, count: 1 }, place), { kind: 'insert', parent: [0], index: 1 });
  assert.deepEqual(dropPlan({ hit: { path: [0, 2, 0], type: 'Button' }, target: { parent: [0, 2], index: 1 }, count: 1 }, place), { kind: 'insert', parent: [0], index: 3 });
  assert.equal(dropPlan({ hit: null, target: { parent: [], index: 2 }, count: 1 }, place), null);
  assert.equal(dropPlan({ hit: null, target: null, count: 1 }, place), null);
});

test('a paste: on the chosen picture, at the end of the chosen box, or after the chosen block', () => {
  assert.deepEqual(pastePlan({ selected: [0, 1], count: 1 }, all), { kind: 'replace', path: [0, 1] });
  assert.deepEqual(pastePlan({ selected: [0, 1], count: 2 }, all), { kind: 'insert', parent: [0], index: 2 });
  assert.deepEqual(pastePlan({ selected: [0], count: 1 }, all), { kind: 'insert', parent: [0], index: 3 });
  assert.deepEqual(pastePlan({ selected: [0, 0], count: 1 }, all), { kind: 'insert', parent: [0], index: 1 });
  assert.deepEqual(pastePlan({ selected: [0, 2, 0], count: 1 }, all), { kind: 'insert', parent: [0], index: 3 });
});

test('a paste with nothing chosen goes at the end of the last box that takes a picture', () => {
  assert.deepEqual(pastePlan({ selected: null, count: 1 }, all), { kind: 'insert', parent: [1], index: 0 });
  assert.deepEqual(pastePlan({ selected: [], count: 1 }, all), { kind: 'insert', parent: [1], index: 0 });
  // A page that takes pictures itself: at its end.
  assert.deepEqual(pastePlan({ selected: null, count: 1 }, { ...all, canHold: (t) => t === 'Page' }), { kind: 'insert', parent: [], index: 2 });
  assert.equal(pastePlan({ selected: null, count: 1 }, { ...all, canHold: () => false }), null);
});

test('an insertion still fits only while its box is there, takes a picture and has room', () => {
  assert.equal(stillFits({ parent: [0], index: 3 }, all), true);
  assert.equal(stillFits({ parent: [0], index: 4 }, all), false);
  assert.equal(stillFits({ parent: [5], index: 0 }, all), false);
  assert.equal(stillFits({ parent: [0, 2], index: 0 }, all), false);
});
