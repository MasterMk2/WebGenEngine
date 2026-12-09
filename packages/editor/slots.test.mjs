// node --test packages/editor/slots.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { slotIndex, nearEdge, moveArgs, slotGuide, slotGuides, placeAfterDrop, placeWords, alignGuide, dropWords } from './slots.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';

const box = (left, top, w, h) => ({ left, top, right: left + w, bottom: top + h });

test('vertical: compares with each child midpoint', () => {
  const rects = [box(0, 0, 100, 40), box(0, 50, 100, 40), box(0, 100, 100, 40)];
  assert.equal(slotIndex('vertical', rects, { x: 50, y: 5 }), 0);
  assert.equal(slotIndex('vertical', rects, { x: 50, y: 30 }), 1);
  assert.equal(slotIndex('vertical', rects, { x: 50, y: 75 }), 2);
  assert.equal(slotIndex('vertical', rects, { x: 50, y: 500 }), 3);
  assert.equal(slotIndex('vertical', [], { x: 0, y: 0 }), 0);
});

test('flow: picks the row, then compares x within it', () => {
  // A 2-column grid with three items: row 0 = [0, 1], row 1 = [2].
  const rects = [box(0, 0, 100, 50), box(110, 0, 100, 50), box(0, 60, 100, 30)];
  assert.equal(slotIndex('flow', rects, { x: 10, y: 20 }), 0);
  assert.equal(slotIndex('flow', rects, { x: 80, y: 20 }), 1);
  assert.equal(slotIndex('flow', rects, { x: 200, y: 20 }), 2);
  assert.equal(slotIndex('flow', rects, { x: 80, y: 70 }), 3);
  assert.equal(slotIndex('flow', rects, { x: 10, y: 300 }), 2);
});

test('flow: items of different heights stay on one row', () => {
  const rects = [box(0, 0, 50, 100), box(60, 40, 50, 20)];
  assert.equal(slotIndex('flow', rects, { x: 70, y: 10 }), 1);
});

test('nearEdge: bands follow the parent axis and shrink for small boxes', () => {
  const card = box(100, 0, 200, 300);
  assert.equal(nearEdge('flow', card, { x: 110, y: 150 }), true);
  assert.equal(nearEdge('flow', card, { x: 200, y: 5 }), false);
  assert.equal(nearEdge('flow', card, { x: 290, y: 150 }), true);
  assert.equal(nearEdge('vertical', card, { x: 101, y: 150 }), false);
  assert.equal(nearEdge('vertical', card, { x: 200, y: 290 }), true);
  const thin = box(0, 0, 100, 20);
  assert.equal(nearEdge('vertical', thin, { x: 50, y: 10 }), false);
  assert.equal(nearEdge('vertical', thin, { x: 50, y: 2 }), true);
});

test('moveArgs: same parent, forward and backward', () => {
  assert.deepEqual(moveArgs([0], [], 3), { parent: [], index: 2 });
  assert.deepEqual(moveArgs([2], [], 0), { parent: [], index: 0 });
  assert.deepEqual(moveArgs([1], [], 1), { noop: true });
  assert.deepEqual(moveArgs([1], [], 2), { noop: true });
});

test('moveArgs: target parent shifts when an earlier sibling is detached', () => {
  assert.deepEqual(moveArgs([0, 1], [0, 3], 0), { parent: [0, 2], index: 0 });
  assert.deepEqual(moveArgs([0, 3], [0, 1], 0), { parent: [0, 1], index: 0 });
  assert.deepEqual(moveArgs([1], [2, 0], 1), { parent: [1, 0], index: 1 });
});

test('moveArgs: cannot drop into itself', () => {
  assert.ok(moveArgs([1], [1, 0], 0).error);
  assert.ok(moveArgs([1], [1], 0).error);
});

// ---- the guides while dragging (docs/design/align.md §2)

test('slotGuides: a line for every slot, the one slotGuide draws among them', () => {
  const area = box(0, 0, 300, 200);
  const rects = [box(10, 10, 280, 40), box(10, 60, 280, 40)];
  const lines = slotGuides('vertical', area, rects);
  assert.equal(lines.length, 3);
  lines.forEach((g, k) => assert.deepEqual(g, slotGuide('vertical', area, rects, k)));
  assert.deepEqual(slotGuides('flow', area, []), [slotGuide('flow', area, [], 0)]);
});

test('placeAfterDrop and placeWords: where the block is once dropped, in a column, a row or a grid', () => {
  // From elsewhere the slot is the place; from the same container, a slot after itself is one less.
  assert.equal(placeAfterDrop(2), 2);
  assert.equal(placeAfterDrop(2, 0), 1);
  assert.equal(placeAfterDrop(0, 2), 0);
  assert.equal(placeAfterDrop(3, 2), 2);
  assert.equal(placeWords('Stack', {}, 1), '2 番目');
  assert.equal(placeWords('Grid', { columns: '3' }, 0), '1 行目・1 列目');
  assert.equal(placeWords('Grid', { columns: '3' }, 4), '2 行目・2 列目');
  assert.equal(placeWords('Grid', { columns: '2' }, 5), '3 行目・2 列目');
});

test('alignGuide: the line a group lines its blocks up on, with its words', () => {
  const room = box(100, 50, 200, 100); // left 100, right 300, top 50, bottom 150
  const v = (x) => ({ x1: x, y1: 50, x2: x, y2: 150 });
  assert.deepEqual(alignGuide('Stack', { align: 'center' }, room), { lines: [v(200)], words: ['中央揃え'] });
  assert.deepEqual(alignGuide('Stack', { align: 'end' }, room), { lines: [v(300)], words: ['右揃え'] });
  assert.deepEqual(alignGuide('Stack', { align: 'start' }, room), { lines: [v(100)], words: ['左揃え'] });
  // Stretched or not set: the blocks fill the width, no line.
  assert.deepEqual(alignGuide('Stack', { align: 'stretch' }, room), { lines: [], words: [] });
  assert.deepEqual(alignGuide('Stack', {}, room), { lines: [], words: [] });
  // A row: across by justify (its align does not move blocks across), up and down by align.
  assert.deepEqual(alignGuide('Stack', { direction: 'horizontal', justify: 'center', align: 'center' }, room), {
    lines: [v(200), { x1: 100, y1: 100, x2: 300, y2: 100 }], words: ['中央揃え', '上下中央'],
  });
  assert.deepEqual(alignGuide('Stack', { direction: 'horizontal', justify: 'between' }, room), { lines: [], words: ['両端揃え'] });
  assert.deepEqual(alignGuide('Stack', { direction: 'horizontal', align: 'end' }, room), { lines: [{ x1: 100, y1: 150, x2: 300, y2: 150 }], words: ['下揃え'] });
  // Other boxes line up by the theme (a section's column, a grid's cells): no line of their own.
  assert.deepEqual(alignGuide('Grid', { columns: '3' }, room), { lines: [], words: [] });
  assert.deepEqual(alignGuide('Section', {}, room), { lines: [], words: [] });
});

test('dropWords: what the drag says', () => {
  assert.equal(dropWords({ name: 'ボタン', container: 'グループ', align: ['中央揃え'], place: '2 番目' }), 'ボタン → グループ（中央揃え）の 2 番目');
  assert.equal(dropWords({ name: 'カード', container: 'グリッド', place: '2 行目・1 列目' }), 'カード → グリッドの 2 行目・1 列目');
  assert.equal(dropWords({ name: '画像', container: '横並びのグループ', align: ['中央揃え', '上下中央'], place: '1 番目', stays: true }), '画像 → 横並びのグループ（中央揃え・上下中央）の 1 番目（今の位置のまま）');
});

// Every slot the editor can offer, applied with edit.move, must equal the naive
// "remove then insert at the visual slot" result.
test('moveArgs agrees with edit.move on every slot of a small tree', () => {
  const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
  const sf = createSourceFormat(schema);
  const src = '<Stack>\n  <Text>a</Text>\n  <Stack><Text>b</Text><Text>c</Text></Stack>\n  <Text>d</Text>\n</Stack>\n<Text>e</Text>\n';
  const containers = [[], [0], [0, 1]];
  const blocks = [[0], [0, 0], [0, 1], [0, 1, 0], [0, 1, 1], [0, 2], [1]];
  const label = (n) => (n.type === 'Text' ? n.children[0].value : `${n.type}(${n.children.map(label).join(',')})`);
  const at = (json, path) => path.reduce((n, i) => n.children[i], json);
  for (const from of blocks) {
    for (const parent of containers) {
      const before = sf.toJSON(sf.parse(src));
      const size = at(before, parent).children.length;
      for (let index = 0; index <= size; index++) {
        const args = moveArgs(from, parent, index);
        if (args.error) continue;
        // Expected: take the node out of a copy, then insert it before the same visual neighbour.
        const expected = structuredClone(before);
        const target = at(expected, parent);
        const anchor = target.children[index] ?? null;
        const fromParent = at(expected, from.slice(0, -1));
        const [moving] = fromParent.children.splice(from[from.length - 1], 1);
        if (anchor === moving) fromParent.children.splice(from[from.length - 1], 0, moving);
        else target.children.splice(anchor ? target.children.indexOf(anchor) : target.children.length, 0, moving);
        const doc = sf.parse(src);
        if (!args.noop) sf.edit.move(doc, from, args.parent, args.index);
        const got = sf.toJSON(sf.parse(sf.serialize(doc)));
        assert.equal(expected.children.map(label).join('|'), got.children.map(label).join('|'), `${from} -> ${parent}@${index}`);
      }
    }
  }
});
