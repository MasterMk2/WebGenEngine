// node --test packages/editor/paragraphs-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { joinParagraphNext, joinParagraphPrevious } from './paragraphs-core.mjs';

const sf = createSourceFormat(JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8')));
const t = (value) => ({ type: 'text', value });

// Runs one edit as the editor does (on a page parsed anew), and checks that the result reads back as the edited tree.
function run(source, edit) {
  const doc = sf.parse(source);
  const at = edit(doc);
  const out = sf.serialize(doc);
  assert.deepEqual(sf.toJSON(sf.parse(out)), sf.toJSON(doc), 'the output reads back as the edited tree');
  return { out, at };
}

// Hand-written, with its own indentation and a comment, so that untouched lines can be seen to stay as they were.
const PAGE = '<Stack>\n    <Text align="center">前の<Strong>段落</Strong></Text>\n    <!-- メモ -->\n    <Text>次の段落</Text>\n    <Heading level="2">見出し</Heading>\n    <Text>見出しの後</Text>\n</Stack>\n';

test('Backspace at the head of a paragraph joins it to the paragraph before, past a comment; the one before keeps its own attributes', () => {
  const { out, at } = run(PAGE, (doc) => joinParagraphPrevious(sf, doc, [0, 2], [t('次の段落')]));
  assert.deepEqual(at, { path: [0, 0], caret: 4 }, 'the caret where they meet: after the 4 characters before');
  assert.equal(out, '<Stack>\n    <Text align="center">前の<Strong>段落</Strong>次の段落</Text>\n    <!-- メモ -->\n    <Heading level="2">見出し</Heading>\n    <Text>見出しの後</Text>\n</Stack>\n');
});

test('the words written so far go with it (one edit, one undo step), marks and line breaks too', () => {
  const own = [t('書いた'), { type: 'Em', props: {}, children: [t('文')] }, { type: 'Br', props: {} }, t('続き')];
  const { out, at } = run('<Text>あ</Text>\n<Text>前の文</Text>\n', (doc) => joinParagraphPrevious(sf, doc, [1], own));
  assert.equal(out, '<Text>あ書いた<Em>文</Em><Br />続き</Text>\n');
  assert.deepEqual(at, { path: [0], caret: 1 });
});

test('an empty paragraph goes, the caret at the end of the one before', () => {
  const { out, at } = run('<Text>あいう</Text>\n<Text></Text>\n<Text>え</Text>\n', (doc) => joinParagraphPrevious(sf, doc, [1], []));
  assert.equal(out, '<Text>あいう</Text>\n<Text>え</Text>\n');
  assert.deepEqual(at, { path: [0], caret: 3 });
});

test('after a list, the paragraph joins its last item (past comments in it)', () => {
  const src = '<List>\n  <ListItem>一</ListItem>\n  <ListItem>二</ListItem>\n  <!-- 終わり -->\n</List>\n<Text>三</Text>\n';
  const { out, at } = run(src, (doc) => joinParagraphPrevious(sf, doc, [1], [t('三')]));
  assert.equal(out, '<List>\n  <ListItem>一</ListItem>\n  <ListItem>二三</ListItem>\n  <!-- 終わり -->\n</List>\n');
  assert.deepEqual(at, { path: [0, 1], caret: 1 });
});

test('nothing to join with: a heading, a picture or a box before, the first block of its box, an empty list', () => {
  const none = (source, path) => {
    const doc = sf.parse(source);
    const before = sf.serialize(doc);
    assert.equal(joinParagraphPrevious(sf, doc, path, [t('x')]), null, source);
    assert.equal(sf.serialize(doc), before, 'nothing is changed');
  };
  none(PAGE, [0, 4]);
  none('<Image src="a.png" alt="" />\n<Text>x</Text>\n', [1]);
  none('<Stack>\n  <Text>a</Text>\n</Stack>\n<Text>x</Text>\n', [1]);
  none('<Stack>\n  <Text>x</Text>\n</Stack>\n', [0, 0]);
  none('<List></List>\n<Text>x</Text>\n', [1]);
});

test('Delete at the end of a paragraph takes in the paragraph after it (past a comment); nothing when the next is no paragraph', () => {
  const { out, at } = run(PAGE, (doc) => joinParagraphNext(sf, doc, [0, 0], [t('前の'), { type: 'Strong', props: {}, children: [t('段落')] }]));
  assert.equal(out, '<Stack>\n    <Text align="center">前の<Strong>段落</Strong>次の段落</Text>\n    <!-- メモ -->\n    <Heading level="2">見出し</Heading>\n    <Text>見出しの後</Text>\n</Stack>\n');
  assert.deepEqual(at, { path: [0, 0], caret: 4 });
  for (const [source, path] of [[PAGE, [0, 2]], [PAGE, [0, 4]], ['<Text>x</Text>\n<List>\n  <ListItem>y</ListItem>\n</List>\n', [0]]]) {
    const doc = sf.parse(source);
    assert.equal(joinParagraphNext(sf, doc, path, [t('x')]), null);
  }
});
