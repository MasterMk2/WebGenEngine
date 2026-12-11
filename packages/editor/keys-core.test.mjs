// node --test packages/editor/keys-core.test.mjs
// The editor's keys for choosing, writing and moving blocks (keys-core.mjs, editor-ux.md §4.3).
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { blockOrder, canvasAction, chosenBlockWords, cutWords, EDGE_WORDS, movedWords, pasteRefusal, pasteTarget, step } from './keys-core.mjs';
import { moveArgs } from './slots.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';

const key = (k, more = {}) => ({ key: k, ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, isComposing: false, keyCode: 0, ...more });
const at = (o = {}) => ({ onCanvas: true, selected: true, cut: false, ...o });

test('the keys on the preview: arrows choose, Enter writes, Ctrl+X and Ctrl+V move', () => {
  assert.equal(canvasAction(key('ArrowDown'), at()), 'next');
  assert.equal(canvasAction(key('ArrowUp'), at()), 'previous');
  assert.equal(canvasAction(key('ArrowRight'), at()), 'child');
  assert.equal(canvasAction(key('ArrowLeft'), at()), 'parent');
  assert.equal(canvasAction(key('Home'), at()), 'first');
  assert.equal(canvasAction(key('End'), at()), 'last');
  assert.equal(canvasAction(key('Enter'), at()), 'enter');
  assert.equal(canvasAction(key('x', { ctrlKey: true }), at()), 'cut');
  assert.equal(canvasAction(key('X', { metaKey: true }), at()), 'cut', 'Command on a Mac, as the other shortcuts');
  assert.equal(canvasAction(key('v', { ctrlKey: true }), at({ cut: true })), 'paste');
  assert.equal(canvasAction(key('ArrowDown'), at({ selected: false })), 'next', 'nothing chosen yet: the first block');
});

test('keys that are not the preview\'s are left to what has the focus', () => {
  assert.equal(canvasAction(key('ArrowDown'), at({ onCanvas: false })), null, 'a button, a menu, a field keeps its arrows');
  assert.equal(canvasAction(key('x', { ctrlKey: true }), at({ onCanvas: false })), null, 'and its own cut and paste');
  assert.equal(canvasAction(key('ArrowDown', { altKey: true }), at()), null, 'Alt+↑↓ moves in the same box (as before)');
  assert.equal(canvasAction(key('ArrowDown', { shiftKey: true }), at()), null);
  assert.equal(canvasAction(key('Enter'), at({ selected: false })), null, 'Enter with nothing chosen');
  assert.equal(canvasAction(key('x', { ctrlKey: true }), at({ selected: false })), null, 'nothing to cut');
  assert.equal(canvasAction(key('v', { ctrlKey: true }), at()), null, 'nothing cut: the browser\'s own paste');
  assert.equal(canvasAction(key('v', { ctrlKey: true, shiftKey: true }), at({ cut: true })), null);
  assert.equal(canvasAction(key('Escape'), at()), null, 'Esc without a block cut: the editor\'s own (the parent)');
});

test('while an input method composes, no key is the editor\'s', () => {
  assert.equal(canvasAction(key('ArrowDown', { isComposing: true }), at()), null);
  assert.equal(canvasAction(key('Enter', { keyCode: 229 }), at()), null);
  assert.equal(canvasAction(key('Escape', { isComposing: true }), at({ cut: true })), null);
});

test('Esc first lets go of a block cut, wherever the focus is', () => {
  assert.equal(canvasAction(key('Escape'), at({ cut: true })), 'cancel-cut');
  assert.equal(canvasAction(key('Escape'), at({ cut: true, onCanvas: false })), 'cancel-cut');
});

// A page as the preview draws it: a section holding a heading and a group of two texts, then a
// second section, empty. Part drawn as two blocks (its path on each) and the page ("") too.
const drawn = ['', '0', '0.0', '0.1', '0.1.0', '0.1.1', '1', '2', '2'];
const order = blockOrder(drawn);

test('the blocks drawn, in order, each once, without the page itself', () => {
  assert.deepEqual(order, [[0], [0, 0], [0, 1], [0, 1, 0], [0, 1, 1], [1], [2]]);
});

test('down and up go through every block, a box before what it holds; at the ends, said', () => {
  assert.deepEqual(step(order, null, 'next'), { path: [0] });
  assert.deepEqual(step(order, null, 'previous'), { path: [2] });
  assert.deepEqual(step(order, [0], 'next'), { path: [0, 0] });
  assert.deepEqual(step(order, [0, 1, 1], 'next'), { path: [1] });
  assert.deepEqual(step(order, [1], 'previous'), { path: [0, 1, 1] });
  assert.deepEqual(step(order, [2], 'next'), { edge: 'last' });
  assert.deepEqual(step(order, [0], 'previous'), { edge: 'first' });
  assert.deepEqual(step(order, [0, 1, 0], 'first'), { path: [0] });
  assert.deepEqual(step(order, [0], 'last'), { path: [2] });
  assert.deepEqual(step([], null, 'next'), { edge: 'empty' });
});

test('right goes into a box, left out of it', () => {
  assert.deepEqual(step(order, [0], 'child'), { path: [0, 0] });
  assert.deepEqual(step(order, [0, 1], 'child'), { path: [0, 1, 0] });
  assert.deepEqual(step(order, [0, 0], 'child'), { edge: 'inside' });
  assert.deepEqual(step(order, [1], 'child'), { edge: 'inside' }, 'an empty box');
  assert.deepEqual(step(order, [0, 1, 1], 'parent'), { path: [0, 1] });
  assert.deepEqual(step(order, [0, 1], 'parent'), { path: [0] });
  assert.deepEqual(step(order, [0], 'parent'), { edge: 'outside' });
  // A box not drawn (a layout's own) is passed over: the nearest one drawn.
  assert.deepEqual(step(blockOrder(['0', '0.1.2']), [0, 1, 2], 'parent'), { path: [0] });
});

const boxes = new Set(['0', '0.1', '1', '2']);
const counts = { '': 3, 0: 2, '0.1': 2, 1: 0, 2: 1 };
const where = { isBox: (p) => boxes.has(p.join('.')), count: (p) => counts[p.join('.')] ?? 0 };

test('where a block cut goes: into a box chosen (its last), after anything else, at the page\'s end with none', () => {
  assert.deepEqual(pasteTarget([0, 0], [1], where), { parent: [1], index: 0 }, 'an empty box: its first');
  assert.deepEqual(pasteTarget([0, 0], [0, 1], where), { parent: [0, 1], index: 2 });
  assert.deepEqual(pasteTarget([1], [0, 1, 0], where), { parent: [0, 1], index: 1 }, 'after a text, in its box');
  assert.deepEqual(pasteTarget([0, 0], null, where), { parent: [], index: 3 });
  assert.deepEqual(pasteTarget([0, 1], [0, 1, 0], where), { error: 'self' }, 'never into itself');
  assert.deepEqual(pasteTarget([0, 1], [0, 1], where), { error: 'self' });
  // A box that may not hold it (a section in a section): after the box instead.
  assert.deepEqual(pasteTarget([0], [1], { ...where, takes: () => false }), { parent: [], index: 2 });
});

// Through the source format: what the editor does with them (moveArgs, then edit.move), one step.
const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
const sf = createSourceFormat(schema);

test('a heading cut from one section and pasted into another: one move, its words as they were', () => {
  const source = '<Section>\n  <Heading level="2">合成の見出し</Heading>\n  <Text>合成の文章</Text>\n</Section>\n<Section>\n  <Text>次の文章</Text>\n</Section>\n';
  const doc = sf.parse(source);
  const node = (p) => p.reduce((n, i) => n.children[i], doc);
  const t = pasteTarget([0, 0], [1], { isBox: (p) => ['Section', 'Stack', 'Grid'].includes(node(p).type), count: (p) => node(p).children.filter((c) => c.type !== 'comment').length });
  const args = moveArgs([0, 0], t.parent, t.index);
  sf.edit.move(doc, [0, 0], args.parent, args.index);
  const out = sf.serialize(doc);
  assert.equal(out, '<Section>\n  <Text>合成の文章</Text>\n</Section>\n<Section>\n  <Text>次の文章</Text>\n  <Heading level="2">合成の見出し</Heading>\n</Section>\n');
});

test('the words: what is chosen and where, the ends, a block cut, a paste refused', () => {
  assert.equal(chosenBlockWords({ name: '見出し', text: '  合成の\n見出し ', box: 'セクション', place: 1 }), '見出し「合成の 見出し」を選択しました。セクションの 1 番目です。');
  assert.equal(chosenBlockWords({ name: 'グループ', box: 'ページ', place: 2 }), 'グループを選択しました。ページの 2 番目です。');
  assert.equal(chosenBlockWords({ name: '文章', text: 'あ'.repeat(40), box: 'グループ', place: 3 }), `文章「${'あ'.repeat(29)}…」を選択しました。グループの 3 番目です。`);
  assert.equal(movedWords({ name: '見出し', box: 'セクション', place: 2 }), '見出しを移動しました。セクションの 2 番目です。');
  const said = [...Object.values(EDGE_WORDS), cutWords('見出し'), movedWords({ name: '見出し', box: 'ページ', place: 1 }), pasteRefusal('self', '見出し', 'セクション'), pasteRefusal('place', '行', 'グループ'), pasteRefusal('stale', '見出し', ''), pasteRefusal('other', '見出し', '')];
  for (const s of said) {
    assert.ok(s.endsWith('。'), s);
    // 「箱」is the design's word, not the screens' (wording.md: セクション・グループ・グリッド).
    for (const old of ['足す', '外す', '下見', '名札', '確かめ', '取り込', '箱']) assert.ok(!s.includes(old), `${old}: ${s}`);
  }
  assert.ok(cutWords('見出し').includes('Ctrl+V') && cutWords('見出し').includes('Esc'));
});
