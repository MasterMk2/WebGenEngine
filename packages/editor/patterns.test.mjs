import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { createRenderer } from '../source/js/render.mjs';
import { contactHref, EMPTY_MAP, isPattern, PATTERNS, patternNode, patternSource, PLACEHOLDER_IMAGE, placeholdersIn, placeholderWords, sections } from './patterns.mjs';

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const schema = JSON.parse(read('../source/schema.json'));
const sf = createSourceFormat(schema);
const renderer = createRenderer(schema, JSON.parse(read('../source/theme.default.json')), read('../source/render/base.css'));
const components = new Map(schema.components.map((c) => [c.name, c]));

/** Every block of a tree with its parent's type ("document" at the top). */
function blocks(node, parentType = 'document', out = []) {
  for (const c of node.children ?? []) {
    if (!components.has(c.type) || ['inline', 'inline-void'].includes(components.get(c.type).kind)) continue;
    out.push({ node: c, parentType });
    blocks(c, c.type, out);
  }
  return out;
}

/** Whether every block stands where the schema lets it (its parent's "children", its own "parents"). */
function placedRight(doc) {
  return blocks(doc).every(({ node, parentType }) => {
    const parent = components.get(parentType);
    const own = components.get(node.type);
    return (!parent?.children || parent.children.includes(node.type)) && (!own.parents || own.parents.includes(parentType));
  });
}

const contexts = [{}, { links: { contact: '/contact.html', blog: '/blog/' } }, { links: { contact: '/en/contact.html' }, words: {} }];

test('every pattern reads in the source format as one section, stands where the schema lets it, and is written by the renderer', () => {
  assert.ok(PATTERNS.length >= 11);
  assert.equal(new Set(PATTERNS.map((p) => p.id)).size, PATTERNS.length, 'ids are their own');
  for (const p of PATTERNS) {
    for (const context of contexts) {
      const source = patternSource(p.id, context);
      const doc = sf.parse(source);
      assert.equal(doc.children.filter((c) => c.type !== 'comment').length, 1, p.id);
      assert.equal(doc.children[0].type, 'Section', p.id);
      assert.ok(placedRight(doc), `${p.id} stands where the schema lets it`);
      assert.equal(sf.serialize(doc), source, `${p.id} is written as the source format writes it`);
      const html = renderer.renderFragment(doc, '');
      assert.ok(html.startsWith('<section class="wge-section'), p.id);
      assert.ok(!/ style=/.test(html), `${p.id} has no style attribute`);
      // The page's title is the page's own: a pattern adds sections under it.
      assert.ok(!blocks(doc).some(({ node }) => node.type === 'Heading' && node.props.level === '1'), `${p.id} has no level-1 heading`);
      assert.ok(isPattern(p.id));
      assert.ok(p.name && p.keywords, p.id);
    }
  }
});

test('a pattern goes in a page as the block the editor inserts, and the page reads back the same', () => {
  for (const p of PATTERNS) {
    const node = patternNode(sf, p.id, { links: { contact: '/contact.html' } });
    for (const page of ['', '<Section>\n  <Stack gap="md">\n    <Heading level="1">合成の題名</Heading>\n  </Stack>\n</Section>\n']) {
      const doc = sf.parse(page);
      sf.edit.insert(doc, [], doc.children.length, node);
      const out = sf.serialize(doc);
      assert.deepEqual(sf.toJSON(sf.parse(out)), sf.toJSON(doc), p.id);
      assert.ok(out.includes(patternSource(p.id, { links: { contact: '/contact.html' } }).split('\n')[0]), p.id);
    }
  }
});

test("a pattern's buttons go where it is told, and its words are written as the source format's text", () => {
  assert.match(patternSource('PatternCta', { links: { contact: '/contact.html' } }), /<Button href="\/contact\.html">お問い合わせ<\/Button>/);
  assert.match(patternSource('PatternCta'), /<Button href="\/">/);
  assert.match(patternSource('PatternNews'), /<Button href="\/blog\/" variant="secondary">/);
  assert.equal(PATTERNS.find((p) => p.id === 'PatternNews').needs, 'blog', 'offered with a blog only');
  const odd = sections.hero({ title: 'A&B <"合成">', lead: '1 < 2', actions: [{ href: '/a.html', words: '"x"' }] }).join('\n');
  const doc = sf.parse(`${odd}\n`);
  assert.equal(doc.children[0].children[0].children[0].children[0].value, 'A&B <"合成">');
  assert.match(renderer.renderFragment(doc, ''), /A&amp;B &lt;"合成"&gt;/);
  assert.equal(sections.hero({ title: 'x', actions: [] }).join('\n').includes('<Button'), false, 'no buttons without places to go');
});

test('the pictures and maps a pattern leaves are found as placeholders, and nothing else is', () => {
  let images = 0;
  let maps = 0;
  for (const p of PATTERNS) {
    const doc = sf.parse(patternSource(p.id));
    const found = placeholdersIn(doc);
    const all = blocks(doc).filter(({ node }) => node.type === 'Image' || node.type === 'Embed');
    assert.equal(found.length, all.length, `${p.id}: every picture and map is a placeholder`);
    for (const f of found) {
      let n = doc;
      for (const i of f.path) n = n.children[i];
      assert.equal(n.type, f.kind === 'image' ? 'Image' : 'Embed');
      if (f.kind === 'image') assert.equal(n.props.src, PLACEHOLDER_IMAGE);
      else assert.equal(n.props.src, EMPTY_MAP);
    }
    images += found.filter((f) => f.kind === 'image').length;
    maps += found.filter((f) => f.kind === 'map').length;
  }
  assert.ok(images >= 4 && maps === 1, `${images} pictures, ${maps} map`);
  const filled = sf.parse([
    '<Section>',
    '  <Image src="../media/0123456789abcdef.png" alt="合成" />',
    '  <Image src="https://img.example/a.png" alt="合成" />',
    '  <Image src="/img/a.png" alt="合成" />',
    '  <Image src="samples/a.png" alt="合成" />',
    '  <Embed src="https://www.google.com/maps/embed?pb=!1m18!1m12" title="合成の地図" />',
    '  <Embed src="https://www.youtube-nocookie.com/embed/AbCdEfGhIj_" title="合成の動画" />',
    '  <Embed src="/map/viewer.html?pb=" title="合成" />',
    '</Section>',
    '',
  ].join('\n'));
  assert.deepEqual(placeholdersIn(filled), []);
  const left = sf.parse('<Section>\n  <Image src="sample/coffee.svg" alt="" />\n  <Stack>\n    <Embed src="https://www.google.com/maps/embed?pb=" title="地図" />\n  </Stack>\n</Section>\n');
  assert.deepEqual(placeholdersIn(left), [{ path: [0, 0], kind: 'image' }, { path: [0, 1, 0], kind: 'map' }], "the menu's own 「画像」 and 「地図・埋め込み」 too");
});

test('the words when placeholders are left say how many, and how to fill or remove them', () => {
  assert.equal(placeholderWords([{ kind: 'image' }, { kind: 'image' }], '公開'), '仮の写真が 2 枚残っているため、公開できません。写真は、選択して設定欄（スマートフォンではプレビューの下）の「画像を選択…」か「メディアから選択…」で置き換えます。不要な場合は削除してください。');
  const both = placeholderWords([{ kind: 'image' }, { kind: 'map' }], '予約');
  assert.match(both, /^仮の写真が 1 枚と、場所が設定されていない地図が 1 つ残っているため、予約できません。/);
  assert.match(both, /地図を埋め込む/);
  assert.match(placeholderWords([{ kind: 'map' }], '公開を依頼'), /^場所が設定されていない地図が 1 つ残っているため、公開を依頼できません。/);
});

test("a pattern's contact button goes to the site's contact page when there is one", () => {
  assert.equal(contactHref([{ href: '/', label: 'トップページ' }, { href: '/contact.html', label: '連絡' }]), '/contact.html');
  assert.equal(contactHref([{ href: '/', label: 'トップページ' }, { href: '/inquiry.html', label: 'お問い合わせ' }]), '/inquiry.html');
  assert.equal(contactHref([{ href: '/', label: 'トップページ' }]), '/');
  assert.equal(contactHref(null), '/');
});

test('the placeholder picture is an SVG in the sample folder, which the editor serves and the rental set keeps', () => {
  const svg = read(`./${PLACEHOLDER_IMAGE}`);
  assert.match(svg, /^<svg xmlns="http:\/\/www\.w3\.org\/2000\/svg" viewBox="0 0 400 300">/);
  assert.ok(!/<script|on[a-z]+=|href=/i.test(svg), 'nothing but drawing');
});
