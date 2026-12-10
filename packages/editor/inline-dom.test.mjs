// node --test packages/editor/inline-dom.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { inlineFromDom } from './inline-dom.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';

// The few DOM members inlineFromDom reads.
const t = (value) => ({ nodeType: 3, nodeValue: value });
const el = (name, children = [], attrs = {}) => ({
  nodeType: 1,
  nodeName: name,
  childNodes: children,
  getAttribute: (k) => (k in attrs ? attrs[k] : null),
});
const comment = { nodeType: 8, nodeValue: 'x' };

test('keeps the tags the renderer writes', () => {
  const p = el('P', [t('ほろ苦く、'), el('STRONG', [t('チョコ')]), t('の'), el('EM', [t('余韻')]), el('BR'), el('A', [t('地図')], { href: '/access' })]);
  assert.deepEqual(inlineFromDom(p), [
    { type: 'text', value: 'ほろ苦く、' },
    { type: 'Strong', props: {}, children: [{ type: 'text', value: 'チョコ' }] },
    { type: 'text', value: 'の' },
    { type: 'Em', props: {}, children: [{ type: 'text', value: '余韻' }] },
    { type: 'Br', props: {} },
    { type: 'Link', props: { href: '/access' }, children: [{ type: 'text', value: '地図' }] },
  ]);
});

test('maps the browser\'s own bold and italic, unwraps everything else', () => {
  const p = el('P', [el('B', [t('太')]), el('SPAN', [t('普'), el('I', [t('斜')])]), el('FONT', [t('通')]), comment, el('A', [t('名前だけ')])]);
  assert.deepEqual(inlineFromDom(p), [
    { type: 'Strong', props: {}, children: [{ type: 'text', value: '太' }] },
    { type: 'text', value: '普' },
    { type: 'Em', props: {}, children: [{ type: 'text', value: '斜' }] },
    { type: 'text', value: '通' },
    { type: 'text', value: '名前だけ' },
  ]);
});

test('drops the trailing <br>, empty wrappers and no-break spaces', () => {
  const p = el('P', [t('a  b'), el('STRONG', [t('')]), el('EM', []), el('BR')]);
  assert.deepEqual(inlineFromDom(p), [{ type: 'text', value: 'a  b' }]);
  assert.deepEqual(inlineFromDom(el('P', [el('BR')])), []);
  // A <br> in the middle is a line break the user typed (Shift+Enter).
  assert.deepEqual(inlineFromDom(el('P', [t('a'), el('BR'), t('b')])).map((n) => n.type), ['text', 'Br', 'text']);
});

test('keeps a small note, and every inline component of the schema has a tag kept here', () => {
  const p = el('P', [t('会場'), el('SMALL', [t('（'), el('A', [t('地図')], { href: '/map' }), t('）')])]);
  assert.deepEqual(inlineFromDom(p), [
    { type: 'text', value: '会場' },
    { type: 'Small', props: {}, children: [{ type: 'text', value: '（' }, { type: 'Link', props: { href: '/map' }, children: [{ type: 'text', value: '地図' }] }, { type: 'text', value: '）' }] },
  ]);
  // Editing a text in place reads it back from the DOM: an inline component missing here would be lost.
  const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
  for (const c of schema.components.filter((c) => c.kind === 'inline' || c.kind === 'inline-void')) {
    const tag = c.render.tag.toUpperCase();
    // The classes the renderer writes, an attribute's from its first value (a <span> is known by them).
    const classes = [c.render.class, ...(c.render.classes ?? []).map((entry) => {
      const [attr, prefix = attr] = entry.split(':');
      return `wge-${prefix}-${c.attributes.find((a) => a.name === attr).values[0]}`;
    })].filter(Boolean).join(' ');
    const node = el(tag, c.kind === 'inline' ? [t('x')] : [], { href: '/x', class: classes });
    const read = inlineFromDom(el('P', [t('a'), node, t('b')]));
    assert.equal(read[1]?.type, c.name, `${c.name} (<${c.render.tag}>) is read back`);
  }
});

test('a link to the blog or its feed (BlogLink) is read back as one, with or without its address', () => {
  const p = el('P', [
    el('A', [t('‹ 記事一覧に戻る')], { class: 'wge-blog-link', href: '../' }),
    el('A', [t('RSS')], { class: 'wge-blog-link wge-blog-link-feed' }),
    el('A', [t('一覧')], { class: 'wge-blog-link wge-blog-link-index', href: '../../' }),
  ]);
  assert.deepEqual(inlineFromDom(p), [
    { type: 'BlogLink', props: {}, children: [{ type: 'text', value: '‹ 記事一覧に戻る' }] },
    { type: 'BlogLink', props: { to: 'feed' }, children: [{ type: 'text', value: 'RSS' }] },
    { type: 'BlogLink', props: { to: 'index' }, children: [{ type: 'text', value: '一覧' }] },
  ]);
});

test('a link that opens a new tab keeps it; another target is dropped', () => {
  const p = el('P', [el('A', [t('外')], { href: 'https://example.com/', target: '_blank', rel: 'noopener' }), el('A', [t('枠')], { href: '/x', target: 'frame' })]);
  assert.deepEqual(inlineFromDom(p), [
    { type: 'Link', props: { href: 'https://example.com/', target: '_blank' }, children: [{ type: 'text', value: '外' }] },
    { type: 'Link', props: { href: '/x' }, children: [{ type: 'text', value: '枠' }] },
  ]);
});

test('colours, markers and underlines are read back by their tags and classes (rendering.md §7.18)', () => {
  const p = el('P', [
    el('SPAN', [t('赤'), el('MARK', [t('黄')], { class: 'wge-mark' })], { class: 'wge-color wge-color-alert' }),
    el('SPAN', [t('線')], { class: 'wge-underline' }),
    el('U', [t('u')]),
    el('MARK', [t('素')]),
  ]);
  assert.deepEqual(inlineFromDom(p), [
    { type: 'Color', props: { name: 'alert' }, children: [{ type: 'text', value: '赤' }, { type: 'Mark', props: {}, children: [{ type: 'text', value: '黄' }] }] },
    { type: 'Underline', props: {}, children: [{ type: 'text', value: '線' }] },
    { type: 'Underline', props: {}, children: [{ type: 'text', value: 'u' }] },
    { type: 'Mark', props: {}, children: [{ type: 'text', value: '素' }] },
  ]);
  // A colour the schema does not name, a span of the browser's own: only their words stay.
  const other = el('P', [el('SPAN', [t('a')], { class: 'wge-color wge-color-red' }), el('SPAN', [t('b')], { style: 'color: red' }), el('SPAN', [t('c')], { class: 'wge-color-alert' })]);
  assert.deepEqual(inlineFromDom(other), [{ type: 'text', value: 'a' }, { type: 'text', value: 'b' }, { type: 'text', value: 'c' }]);
  // The colours kept here are the schema's.
  const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
  for (const name of schema.components.find((c) => c.name === 'Color').attributes.find((a) => a.name === 'name').values) {
    assert.equal(inlineFromDom(el('P', [el('SPAN', [t('x')], { class: `wge-color wge-color-${name}` })]))[0].props?.name, name);
  }
});

test('the result goes through setInline and changes only that line', () => {
  const sf = createSourceFormat(JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8')));
  const source = '<Section>\n    <Text>前の文</Text>\n    <Text>そのまま</Text>\n</Section>\n';
  const doc = sf.parse(source);
  const p = el('P', [t('新しい'), el('B', [t('太字')]), t('の文'), el('BR')]);
  sf.edit.setInline(doc, [0, 0], inlineFromDom(p));
  const out = sf.serialize(doc);
  assert.equal(out, '<Section>\n    <Text>新しい<Strong>太字</Strong>の文</Text>\n    <Text>そのまま</Text>\n</Section>\n');
  assert.deepEqual(sf.toJSON(sf.parse(out)), sf.toJSON(doc));
});
