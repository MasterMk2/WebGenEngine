// node --test packages/editor/inline-marks.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { colorOf, markedThroughout, putMark, takeMark, touches } from './inline-marks.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';

const t = (value) => ({ type: 'text', value });
const n = (type, children, props = {}) => ({ type, props, children });
const color = (name, children) => n('Color', children, { name });
const sf = createSourceFormat(JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8')));

// What the source format makes of the words in a paragraph (or the error code it refuses them with).
function inText(list) {
  const doc = sf.parse('<Text>x</Text>\n');
  try {
    sf.edit.setInline(doc, [0], list);
  } catch (e) {
    return e.code;
  }
  return sf.serialize(doc).trim();
}

test('a colour on words in plain text', () => {
  const list = putMark([t('受付は12月10日まで')], 3, 9, { type: 'Color', props: { name: 'alert' } });
  assert.deepEqual(list, [t('受付は'), color('alert', [t('12月10日')]), t('まで')]);
  assert.equal(inText(list), '<Text>受付は<Color name="alert">12月10日</Color>まで</Text>');
});

test('a mark goes around what lies wholly in the range, inside what reaches out of it', () => {
  assert.deepEqual(putMark([t('a'), n('Strong', [t('bc')]), t('d')], 0, 4, { type: 'Mark', props: {} }),
    [n('Mark', [t('a'), n('Strong', [t('bc')]), t('d')])]);
  // The bold words reach out of the range: they stay one, and the colour goes in them.
  assert.deepEqual(putMark([t('ab'), n('Strong', [t('cd')]), t('ef')], 1, 3, { type: 'Color', props: { name: 'primary' } }),
    [t('a'), color('primary', [t('b')]), n('Strong', [color('primary', [t('c')]), t('d')]), t('ef')]);
});

test('a colour replaces the colour of the chosen words only, and joins the same colour beside it', () => {
  assert.deepEqual(putMark([color('primary', [t('abcd')])], 1, 3, { type: 'Color', props: { name: 'alert' } }),
    [color('primary', [t('a')]), color('alert', [t('bc')]), color('primary', [t('d')])]);
  assert.deepEqual(putMark([color('alert', [t('ab')]), t('cd')], 2, 4, { type: 'Color', props: { name: 'alert' } }),
    [color('alert', [t('abcd')])]);
  // A colour put over a colour inside other marks: no colour stands in a colour.
  const list = putMark([n('Mark', [color('muted', [t('ab')])]), t('c')], 0, 3, { type: 'Color', props: { name: 'alert' } });
  assert.deepEqual(list, [color('alert', [n('Mark', [t('ab')]), t('c')])]);
  assert.equal(inText(list), '<Text><Color name="alert"><Mark>ab</Mark>c</Color></Text>');
});

test('taking a mark off part of it leaves the rest of it', () => {
  assert.deepEqual(takeMark([n('Underline', [t('abc')])], 1, 2, 'Underline'), [n('Underline', [t('a')]), t('b'), n('Underline', [t('c')])]);
  assert.deepEqual(takeMark([n('Strong', [n('Underline', [t('abc')])])], 0, 3, 'Underline'), [n('Strong', [t('abc')])]);
  // Other marks in the range stay.
  assert.deepEqual(takeMark([n('Mark', [t('a'), color('alert', [t('b')])])], 0, 2, 'Mark'), [t('a'), color('alert', [t('b')])]);
});

test('a line break counts as one place, and a surrogate pair as two', () => {
  const list = [t('a'), { type: 'Br', props: {} }, t('bc')];
  assert.deepEqual(putMark(list, 0, 3, { type: 'Mark', props: {} }), [n('Mark', [t('a'), { type: 'Br', props: {} }, t('b')]), t('c')]);
  assert.deepEqual(putMark([t('𠮷野家')], 0, 2, { type: 'Underline', props: {} }), [n('Underline', [t('𠮷')]), t('野家')]);
});

test('what the editor asks before it puts or takes a mark', () => {
  const list = [t('a'), n('Underline', [t('bc'), n('Link', [t('d')], { href: '/a' })]), color('alert', [t('e')])];
  assert.equal(markedThroughout(list, 1, 3, 'Underline'), true);
  assert.equal(markedThroughout(list, 0, 3, 'Underline'), false);
  assert.equal(markedThroughout(list, 2, 2, 'Underline'), false);
  assert.equal(touches(list, 0, 3, 'Link'), false);
  assert.equal(touches(list, 2, 4, 'Link'), true);
  assert.equal(colorOf(list, 4, 5), 'alert');
  assert.equal(colorOf(list, 3, 5), null);
  assert.equal(colorOf(list, 0, 1), null);
});

test('the schema decides what may stand: a colour inside part of a link is refused, around all of it taken', () => {
  const link = [n('Link', [t('ab')], { href: '/a' }), t('c')];
  assert.equal(inText(putMark(link, 1, 3, { type: 'Color', props: { name: 'alert' } })), 'E_NOT_ALLOWED_HERE');
  assert.equal(inText(putMark(link, 0, 3, { type: 'Color', props: { name: 'alert' } })), '<Text><Color name="alert"><Link href="/a">ab</Link>c</Color></Text>');
  assert.equal(inText(putMark(link, 0, 3, { type: 'Underline', props: {} })), 'E_NOT_ALLOWED_HERE');
});
