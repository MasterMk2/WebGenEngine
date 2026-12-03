// node --test packages/editor/lists-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { itemNear, joinNext, joinPrevious, leaveList, listMarker, paragraphToList, removeEmptyItem, splitItem, textLength, withoutMarker } from './lists-core.mjs';

const sf = createSourceFormat(JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8')));
const t = (value) => ({ type: 'text', value });

// Runs one list edit as the editor does, and checks that the result reads back as the edited tree.
function run(source, edit) {
  const doc = sf.parse(source);
  const at = edit(doc);
  const out = sf.serialize(doc);
  assert.deepEqual(sf.toJSON(sf.parse(out)), sf.toJSON(doc), 'the output reads back as the edited tree');
  return { out, at };
}

// Hand-written, with its own indentation, so that untouched lines can be seen to stay as they were.
const LIST = '<Stack>\n    <Text>前</Text>\n    <List>\n        <ListItem>あ</ListItem>\n        <!-- メモ -->\n        <ListItem>い</ListItem>\n        <ListItem>う</ListItem>\n    </List>\n</Stack>\n';

test('items are found past comments', () => {
  const list = sf.parse(LIST).children[0].children[1];
  assert.equal(itemNear(list, 2, -1), 0);
  assert.equal(itemNear(list, 0, 1), 2);
  assert.equal(itemNear(list, 0, -1), -1);
  assert.equal(itemNear(list, 3, 1), -1);
  assert.equal(textLength([t('ab'), { type: 'Strong', props: {}, children: [t('cd')] }, { type: 'Br', props: {} }, t('e')]), 5);
});

test('Enter in an item: the words after the caret go into a new item next to it', () => {
  const { out, at } = run(LIST, (doc) => splitItem(sf, doc, [0, 1, 2], [t('い前')], [t('い後')]));
  assert.equal(out, '<Stack>\n    <Text>前</Text>\n    <List>\n        <ListItem>あ</ListItem>\n        <!-- メモ -->\n        <ListItem>い前</ListItem>\n        <ListItem>い後</ListItem>\n        <ListItem>う</ListItem>\n    </List>\n</Stack>\n');
  assert.deepEqual(at, { path: [0, 1, 3], caret: 0 });
  // At the end of an item the new one is empty.
  assert.match(run(LIST, (doc) => splitItem(sf, doc, [0, 1, 3], [t('う')], [])).out, /<ListItem>う<\/ListItem>\n {8}<ListItem \/>\n/);
});

test('Enter in an empty last item leaves the list for a paragraph after it', () => {
  const { out, at } = run(LIST, (doc) => leaveList(sf, doc, [0, 1, 3]));
  assert.equal(out, '<Stack>\n    <Text>前</Text>\n    <List>\n        <ListItem>あ</ListItem>\n        <!-- メモ -->\n        <ListItem>い</ListItem>\n    </List>\n    <Text />\n</Stack>\n');
  assert.deepEqual(at, { path: [0, 2], caret: 0 });
});

test('Enter in an empty first item: the paragraph goes before the list', () => {
  const { out, at } = run(LIST, (doc) => leaveList(sf, doc, [0, 1, 0]));
  assert.equal(out, '<Stack>\n    <Text>前</Text>\n    <Text />\n    <List>\n        <!-- メモ -->\n        <ListItem>い</ListItem>\n        <ListItem>う</ListItem>\n    </List>\n</Stack>\n');
  assert.deepEqual(at, { path: [0, 1], caret: 0 });
});

test('Enter in an empty item in the middle splits the list of its kind in two, the paragraph between', () => {
  const source = '<List ordered="true">\n  <ListItem>a</ListItem>\n  <ListItem />\n  <!-- c -->\n  <ListItem>b</ListItem>\n</List>\n';
  const { out, at } = run(source, (doc) => leaveList(sf, doc, [0, 1]));
  assert.equal(out, '<List ordered="true">\n  <ListItem>a</ListItem>\n</List>\n<Text />\n<List ordered="true">\n  <!-- c -->\n  <ListItem>b</ListItem>\n</List>\n');
  assert.deepEqual(at, { path: [1], caret: 0 });
});

test('Enter in the only item, empty: the list becomes a paragraph', () => {
  const { out, at } = run('<Section>\n  <List>\n    <ListItem />\n  </List>\n</Section>\n', (doc) => leaveList(sf, doc, [0, 0, 0]));
  assert.equal(out, '<Section>\n  <Text />\n</Section>\n');
  assert.deepEqual(at, { path: [0, 0], caret: 0 });
});

test('Backspace at the head of an item joins it to the item before, past a comment, the caret where they meet', () => {
  const own = [{ type: 'Strong', props: {}, children: [t('い')] }, t('足した')];
  const { out, at } = run(LIST, (doc) => joinPrevious(sf, doc, [0, 1, 2], own));
  assert.equal(out, '<Stack>\n    <Text>前</Text>\n    <List>\n        <ListItem>あ<Strong>い</Strong>足した</ListItem>\n        <!-- メモ -->\n        <ListItem>う</ListItem>\n    </List>\n</Stack>\n');
  assert.deepEqual(at, { path: [0, 1, 0], caret: 1 });
});

test('Backspace at the head of the first item makes it a paragraph before the list', () => {
  const { out, at } = run(LIST, (doc) => joinPrevious(sf, doc, [0, 1, 0], [t('あ')]));
  assert.equal(out, '<Stack>\n    <Text>前</Text>\n    <Text>あ</Text>\n    <List>\n        <!-- メモ -->\n        <ListItem>い</ListItem>\n        <ListItem>う</ListItem>\n    </List>\n</Stack>\n');
  assert.deepEqual(at, { path: [0, 1], caret: 0 });
  // The only item: the list goes.
  assert.equal(run('<List>\n  <ListItem>x</ListItem>\n</List>\n', (doc) => joinPrevious(sf, doc, [0, 0], [t('x')])).out, '<Text>x</Text>\n');
});

test('Delete at the end of an item takes in the next one; at the last item it does nothing', () => {
  const { out, at } = run(LIST, (doc) => joinNext(sf, doc, [0, 1, 0], [t('あ')]));
  assert.equal(out, '<Stack>\n    <Text>前</Text>\n    <List>\n        <ListItem>あい</ListItem>\n        <!-- メモ -->\n        <ListItem>う</ListItem>\n    </List>\n</Stack>\n');
  assert.deepEqual(at, { path: [0, 1, 0], caret: 1 });
  const doc = sf.parse(LIST);
  assert.equal(joinNext(sf, doc, [0, 1, 3], [t('う')]), null);
  assert.equal(sf.serialize(doc), LIST);
});

test('an item left empty goes, and the list with it when it was the last thing in it', () => {
  assert.equal(run(LIST, (doc) => removeEmptyItem(sf, doc, [0, 1, 2])).out, '<Stack>\n    <Text>前</Text>\n    <List>\n        <ListItem>あ</ListItem>\n        <!-- メモ -->\n        <ListItem>う</ListItem>\n    </List>\n</Stack>\n');
  assert.equal(run('<Text>a</Text>\n<List>\n  <ListItem />\n</List>\n', (doc) => removeEmptyItem(sf, doc, [1, 0])).out, '<Text>a</Text>\n');
  // A comment written by hand is not thrown away with an empty item.
  assert.equal(run('<List>\n  <!-- x -->\n  <ListItem />\n</List>\n', (doc) => removeEmptyItem(sf, doc, [0, 1])).out, '<List>\n  <!-- x -->\n</List>\n');
});

test('the marks typed at the head of a paragraph that make a list', () => {
  for (const typed of ['・', '- ', '-\u00a0', '* ', '－\u3000', '＊ ', '• ']) assert.deepEqual(listMarker(typed), { ordered: false }, typed);
  for (const typed of ['1. ', '1.\u00a0', '１．\u3000', '１. ', '1．\u00a0']) assert.deepEqual(listMarker(typed), { ordered: true }, typed);
  // Not a mark: without its space, other numbers, words before or after it.
  for (const typed of ['-', '*', '1.', '１．', '2. ', '10. ', 'a・', '・・', ' - ', '- a', '・ ', '']) assert.equal(listMarker(typed), null, typed);
});

test('the words of a paragraph without its mark', () => {
  assert.deepEqual(withoutMarker([t('- 朝の会'), { type: 'Br', props: {} }], '-\u00a0'), [t('朝の会'), { type: 'Br', props: {} }]);
  assert.deepEqual(withoutMarker([t('・')], '・'), []);
  assert.equal(withoutMarker([{ type: 'Strong', props: {}, children: [t('- ')] }], '- '), null);
  assert.equal(withoutMarker([t('* x')], '- '), null);
});

test('a paragraph becomes a list of one item, numbered or not, in its place', () => {
  const source = '<Stack>\n  <Text size="lg">- 朝の会</Text>\n  <Text>後</Text>\n</Stack>\n';
  const { out, at } = run(source, (doc) => paragraphToList(sf, doc, [0, 0], true, [t('朝の会')]));
  assert.equal(out, '<Stack>\n  <List ordered="true">\n    <ListItem>朝の会</ListItem>\n  </List>\n  <Text>後</Text>\n</Stack>\n');
  assert.deepEqual(at, { path: [0, 0, 0], caret: 0 });
  assert.match(run(source, (doc) => paragraphToList(sf, doc, [0, 0], false, [])).out, /<List>\n {4}<ListItem \/>\n {2}<\/List>/);
});
