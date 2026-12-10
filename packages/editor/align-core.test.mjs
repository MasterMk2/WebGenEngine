// Tests for align-core.mjs: layout drift found in a page's tree and fixed as intents (align.md §3).
// Usage: node --test packages/editor/align-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { applyFixes, chosenAtFirst, driftWords, findDrifts, findingOf, LAYOUT_ATTRS } from './align-core.mjs';
import { PATTERNS, patternSource } from './patterns.mjs';
import { footerSource, headerSource, KINDS, linksOf, pageSource, pagesOf } from './starter-core.mjs';
import { FOOTER, HEADER, notFoundTemplate, partTemplate, postTemplate } from './posts-core.mjs';

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const schema = JSON.parse(read('../source/schema.json'));
const sf = createSourceFormat(schema);
const drifts = (source) => findDrifts(schema, sf.parse(source));
const kinds = (source) => drifts(source).map((f) => `${f.kind} ${f.path.join('.')}${f.attr ? ` ${f.attr}→${f.to ?? '(none)'}` : ''}`);

// Fixes the findings chosen (all by default) as the editor does: one edit, saved without touching the rest.
function fixed(source, choose = () => true) {
  const doc = sf.parse(source);
  const found = findDrifts(schema, doc).filter(choose);
  const result = applyFixes(sf, doc, found);
  const out = sf.serialize(doc);
  // The saved text reads back as the edited tree (editor.md §2).
  assert.deepEqual(sf.toJSON(sf.parse(out)), sf.toJSON(doc));
  return { out, ...result };
}

// Lines that differ between two sources, as a set difference (enough for these small pages).
function changedLines(a, b) {
  const x = a.split('\n');
  const y = b.split('\n');
  return { removed: x.filter((l) => !y.includes(l)), added: y.filter((l) => !x.includes(l)) };
}

const W = {
  name: (type) => ({ document: 'ページ', Section: 'セクション', Stack: 'グループ', Grid: 'グリッド', Heading: '見出し', Text: '文章', Image: '画像' })[type] ?? type,
  attr: (type, attr) => ({ gap: '間隔', level: '見出しのレベル', ratio: '縦横比', align: '揃え', padding: '上下の余白' })[attr] ?? attr,
  value: (type, attr, v) => (v === null ? '指定なし' : ({ xs: 'ごく小さい', md: '中', lg: '大', center: '中央' })[v] ?? v),
};

const CARDS = (a = 'xs', b = 'xs', c = 'xs') => `<Section padding="lg">
    <Grid gap="md" columns="3">
        <Stack gap="${a}">
            <Image alt="" src="a.svg" ratio="4:3" />
            <Heading level="3">深煎りブレンド</Heading>
            <Text>ほろ苦い。</Text>
        </Stack>
        <Stack gap="${b}">
            <Image alt="" src="b.svg" ratio="4:3" />
            <Heading level="3">和栗のモンブラン</Heading>
            <Text>秋だけ。</Text>
        </Stack>
        <Stack gap="${c}">
            <Image alt="" src="c.svg" ratio="4:3" />
            <Heading level="3">焼き菓子</Heading>
            <Text>贈り物に。</Text>
        </Stack>
    </Grid>
</Section>
`;

test('the content WGE ships has no drift: the sample, every pattern, every page a site is made from', () => {
  const sources = [read('sample/page.txt'), notFoundTemplate(), postTemplate('トップページ'), partTemplate(HEADER, '合成の店'), partTemplate(FOOTER, '合成の店')];
  for (const p of PATTERNS) sources.push(patternSource(p.id));
  for (const kind of KINDS.map((k) => k.id)) {
    for (const forms of [true, false]) {
      for (const blog of [true, false]) {
        const ctx = { kind, forms, blog, siteName: '合成の店', year: '2026', links: linksOf(kind, new Set(pagesOf(kind).map((p) => p.key))) };
        sources.push(headerSource(ctx), footerSource(ctx), ...pagesOf(kind).map((page) => pageSource(ctx, page)));
      }
    }
  }
  assert.ok(sources.length > 60, `${sources.length} sources`);
  for (const source of sources) assert.deepEqual(drifts(source), [], source.slice(0, 200));
});

test('Parts side by side, each with its own Fills, are no repeat to set back (their Fills are no blocks)', () => {
  assert.deepEqual(drifts('<Grid columns="3">\n  <Part name="staff-card">\n    <Fill slot="photo" src="/a.png" alt="A" />\n    <Fill slot="name">山田</Fill>\n  </Part>\n  <Part name="staff-card">\n    <Fill slot="photo" src="/b.png" />\n    <Fill slot="name" />\n  </Part>\n  <Part name="staff-card">\n    <Fill slot="name">佐藤</Fill>\n    <Fill slot="action" href="/x">申し込む</Fill>\n  </Part>\n</Grid>\n'), []);
});

test('a Part, with or without its Fills, is no empty box nor empty words (source-format.md §13)', () => {
  assert.deepEqual(drifts('<Stack>\n  <Part name="staff-card" />\n  <Part name="staff-card">\n    <Fill slot="name" />\n  </Part>\n</Stack>\n'), []);
});

test('repeat: one card of three with another gap is set back to the others', () => {
  assert.deepEqual(kinds(CARDS()), []);
  assert.deepEqual(kinds(CARDS('xs', 'md', 'xs')), ['repeat 0.0.1 gap→xs']);
  const f = drifts(CARDS('xs', 'md', 'xs'))[0];
  assert.deepEqual(driftWords(f, W), {
    what: 'グリッドの中のグループ 3 つのうち、2 番目「和栗のモンブラン 秋だけ。」だけ間隔が「中」です（ほかは「ごく小さい」）',
    fix: '修正すると「ごく小さい」に揃えます',
  });
  // The fix rewrites that start tag alone, in the source's own way (4 spaces, attribute order kept as canonical).
  const { out, changed, removed } = fixed(CARDS('xs', 'md', 'xs'));
  assert.equal(out, CARDS());
  assert.deepEqual(changed, [[0, 0, 1]]);
  assert.deepEqual(removed, []);
  assert.deepEqual(changedLines(CARDS('xs', 'md', 'xs'), out), { removed: ['        <Stack gap="md">'], added: [] });
});

test('repeat: a block inside the cards (the ratio of a picture, the level of a heading) is compared at its place', () => {
  const src = CARDS().replace('src="b.svg" ratio="4:3"', 'src="b.svg" ratio="1:1"').replace('<Heading level="3">焼き菓子', '<Heading level="4">焼き菓子');
  assert.deepEqual(kinds(src), ['repeat 0.0.1.0 ratio→4:3', 'repeat 0.0.2.1 level→3']);
  const [ratio, level] = drifts(src);
  assert.equal(driftWords(ratio, W).what, 'グリッドの中のグループ 3 つのうち、2 番目「和栗のモンブラン 秋だけ。」の画像だけ縦横比が「1:1」です（ほかは「4:3」）');
  assert.equal(driftWords(level, W).what, 'グリッドの中のグループ 3 つのうち、3 番目「焼き菓子 贈り物に。」の見出しだけ見出しのレベルが「4」です（ほかは「3」）');
  // Each fixed start tag is written again in the canonical form (source-format.md §8): one line each.
  const { out } = fixed(src);
  assert.equal(out, CARDS().replace('<Image alt="" src="b.svg" ratio="4:3" />', '<Image src="b.svg" alt="" ratio="4:3" />'));
  assert.deepEqual(changedLines(src, out), {
    removed: ['            <Image alt="" src="b.svg" ratio="1:1" />', '            <Heading level="4">焼き菓子</Heading>'],
    added: ['            <Image src="b.svg" alt="" ratio="4:3" />', '            <Heading level="3">焼き菓子</Heading>'],
  });
});

test('repeat: an attribute set on one only is taken off; one left unset where the most have it is set', () => {
  const extra = CARDS().replace('<Heading level="3">和栗', '<Heading level="3" align="center">和栗');
  assert.deepEqual(kinds(extra), ['repeat 0.0.1.1 align→(none)']);
  assert.equal(driftWords(drifts(extra)[0], W).fix, '修正すると指定を解除して、ほかと揃えます');
  assert.equal(fixed(extra).out, CARDS());
  const missing = CARDS().replace(/<Heading level="3">/g, '<Heading level="3" align="center">').replace('<Heading level="3" align="center">焼き菓子', '<Heading level="3">焼き菓子');
  assert.deepEqual(kinds(missing), ['repeat 0.0.2.1 align→center']);
  assert.equal(fixed(missing).out, CARDS().replace(/<Heading level="3">/g, '<Heading level="3" align="center">'));
});

test('repeat: no majority, two of a kind, other shapes, looks and words under one another are left alone', () => {
  // Four cards split two and two: which way they lean cannot be told.
  const four = CARDS('xs', 'md', 'xs').replace('    </Grid>', `        <Stack gap="md">\n            <Image alt="" src="d.svg" ratio="4:3" />\n            <Heading level="3">d</Heading>\n            <Text>d</Text>\n        </Stack>\n    </Grid>`);
  assert.deepEqual(kinds(four), []);
  // Two cards only.
  assert.deepEqual(kinds('<Grid columns="2">\n  <Stack gap="xs"><Text>a</Text></Stack>\n  <Stack gap="md"><Text>b</Text></Stack>\n</Grid>\n'), []);
  // Three cards of three shapes.
  assert.deepEqual(kinds('<Grid columns="3">\n  <Stack gap="xs"><Text>a</Text></Stack>\n  <Stack gap="md"><Heading level="3">b</Heading></Stack>\n  <Stack gap="xs"><Image src="c.svg" alt="" /></Stack>\n</Grid>\n'), []);
  // A card "featured" by its surface: looks are not compared.
  assert.deepEqual(kinds(CARDS().replace('<Stack gap="xs">', '<Stack gap="xs" surface="accent">')), []);
  // A centred line over paragraphs: words one under another are no repeat.
  assert.deepEqual(kinds('<Stack gap="md">\n  <Text align="center">ようこそ</Text>\n  <Text>本文 1</Text>\n  <Text>本文 2</Text>\n</Stack>\n'), []);
  // Side by side they are: three pictures in a row, one of another ratio.
  assert.deepEqual(kinds('<Stack direction="horizontal">\n  <Image src="a.svg" alt="" ratio="1:1" />\n  <Image src="b.svg" alt="" ratio="1:1" />\n  <Image src="c.svg" alt="" ratio="16:9" />\n</Stack>\n'), ['repeat 0.2 ratio→1:1']);
  // A comment between the cards is not a block and does not change their shape.
  assert.deepEqual(kinds(CARDS('xs', 'md', 'xs').replace('        <Stack gap="md">', '        <!-- メモ -->\n        <Stack gap="md">')), ['repeat 0.0.2 gap→xs']);
});

test('repeat: blocks of one shape one under another are the page\'s flow, not a repeat', () => {
  // A page's title section over two sections of a heading and words: one shape, the title meant to differ.
  const section = (pad, gap, level, words) => `<Section padding="${pad}">\n  <Stack gap="${gap}">\n    <Heading level="${level}">${words}</Heading>\n    <Text>本文</Text>\n  </Stack>\n</Section>\n`;
  assert.deepEqual(kinds(section('lg', 'sm', 1, '会社案内') + section('xl', 'md', 2, '沿革') + section('xl', 'md', 2, '理念')), []);
  // Cards one under another in a column: not compared either (align.md §7).
  const card = (gap) => `  <Stack gap="${gap}" surface="card">\n    <Heading level="3">t</Heading>\n    <Text>b</Text>\n  </Stack>\n`;
  assert.deepEqual(kinds(`<Stack gap="md">\n${card('sm')}${card('sm')}${card('md')}</Stack>\n`), []);
  // The same cards side by side are.
  assert.deepEqual(kinds(`<Stack direction="horizontal" gap="md">\n${card('sm')}${card('sm')}${card('md')}</Stack>\n`), ['repeat 0.2 gap→sm']);
});

test('repeat: a block both an outer and an inner group compare is listed once', () => {
  const row = (w) => `<Stack direction="horizontal" gap="sm">\n      <Button href="/a">a</Button>\n      <Button href="/b"${w}>b</Button>\n      <Button href="/c">c</Button>\n    </Stack>`;
  const card = (w) => `  <Stack gap="xs">\n    <Heading level="3">t</Heading>\n    ${row(w)}\n  </Stack>`;
  const src = `<Grid columns="3">\n${card('')}\n${card('')}\n${card(' width="full"')}\n</Grid>\n`;
  assert.deepEqual(kinds(src), ['repeat 0.2.1.1 width→(none)']);
});

test('empty boxes and empty paragraphs are taken away; a box holding a comment is kept', () => {
  const src = `<Section padding="lg">
  <Stack gap="md">
    <Heading level="2">お知らせ</Heading>
    <Text></Text>
    <Text>本文</Text>
    <Text><Br /><Br /></Text>
    <Heading level="3"> </Heading>
    <Stack gap="sm" />
    <Grid columns="2">
    </Grid>
    <Stack gap="sm">
      <!-- あとで写真を入れる -->
    </Stack>
  </Stack>
</Section>
<Section />
`;
  assert.deepEqual(kinds(src), ['empty-text 0.0.1', 'empty-text 0.0.3', 'empty-text 0.0.4', 'empty-box 0.0.5', 'empty-box 0.0.6', 'empty-box 1']);
  const words = drifts(src).map((f) => driftWords(f, W).what);
  assert.deepEqual(words.slice(0, 4), ['空の文章があります。公開ページでは空白になります', '改行だけの文章があります。公開ページでは空白になります', '空の見出しがあります。公開ページでは空白になります', '中身の無いグループがあります。公開ページでは空白になります']);
  const { out, removed, changed } = fixed(src);
  assert.equal(out, `<Section padding="lg">
  <Stack gap="md">
    <Heading level="2">お知らせ</Heading>
    <Text>本文</Text>
    <Stack gap="sm">
      <!-- あとで写真を入れる -->
    </Stack>
  </Stack>
</Section>
`);
  assert.deepEqual(removed, [[0, 0, 1], [0, 0, 3], [0, 0, 4], [0, 0, 5], [0, 0, 6], [1]]);
  assert.deepEqual(changed, []);
});

test('line breaks at the edges of words are taken off; the words and their marks stay', () => {
  const src = '<Stack gap="md">\n  <Text size="lg">\n    <Br />営業時間 <Strong>8:00〜18:00</Strong><Br />\n  </Text>\n  <Heading level="2">見出し<Br /></Heading>\n  <Text>途中の<Br />改行は残す</Text>\n</Stack>\n';
  assert.deepEqual(kinds(src), ['edge-break 0.0', 'edge-break 0.1']);
  assert.deepEqual(drifts(src).map((f) => driftWords(f, W).what), [
    // The words are cut after 14 characters.
    '文章「営業時間 8:00〜18:0…」の最初と最後に改行があります。公開ページでは 1 行分の空白になります',
    '見出し「見出し」の最後に改行があります。公開ページでは 1 行分の空白になります',
  ]);
  const { out, changed } = fixed(src);
  assert.equal(out, '<Stack gap="md">\n  <Text size="lg">営業時間 <Strong>8:00〜18:00</Strong></Text>\n  <Heading level="2">見出し</Heading>\n  <Text>途中の<Br />改行は残す</Text>\n</Stack>\n');
  assert.deepEqual(changed, [[0, 0], [0, 1]]);
});

test('runs of line breaks in a paragraph split it, each part keeping its attributes', () => {
  const src = '<Section padding="md">\n    <Text align="center">1 行目<Br /><Br />2 行目<Br />\n      <Br />\n      <Br />3 行目</Text>\n    <Text>次</Text>\n</Section>\n';
  assert.deepEqual(kinds(src), ['break-run 0.0']);
  assert.equal(driftWords(drifts(src)[0], W).fix, '修正すると段落を 3 つに分けます');
  const { out, changed } = fixed(src);
  assert.equal(out, '<Section padding="md">\n    <Text align="center">1 行目</Text>\n    <Text align="center">2 行目</Text>\n    <Text align="center">3 行目</Text>\n    <Text>次</Text>\n</Section>\n');
  assert.deepEqual(changed, [[0, 0], [0, 1], [0, 2]]);
  // A heading is not split (a heading split in two is two headings).
  assert.deepEqual(kinds('<Heading level="2">a<Br /><Br />b</Heading>\n'), []);
});

test('a paragraph with breaks at its edge and a run is fixed in one go', () => {
  const src = '<Stack>\n  <Text><Br />a<Br /><Br />b<Br /></Text>\n</Stack>\n';
  assert.deepEqual(kinds(src), ['edge-break 0.0', 'break-run 0.0']);
  assert.equal(fixed(src).out, '<Stack>\n  <Text>a</Text>\n  <Text>b</Text>\n</Stack>\n');
  // Each alone, as a click on one of them does.
  assert.equal(fixed(src, (f) => f.kind === 'edge-break').out, '<Stack>\n  <Text>a<Br /><Br />b</Text>\n</Stack>\n');
  assert.equal(fixed(src, (f) => f.kind === 'break-run').out, '<Stack>\n  <Text><Br />a</Text>\n  <Text>b<Br /></Text>\n</Stack>\n');
});

test('many fixes in one edit: the blocks behind first, so earlier paths hold; untouched lines stay', () => {
  const src = `<!-- 手書き -->
<Section padding="lg">
    <Text>はじめ<Br /><Br />つづき</Text>
    <Stack gap="sm" />
    <Grid columns="3"   gap="md">
        <Image src="a.svg" alt="" ratio="1:1" />
        <Image src="b.svg" alt="" ratio="4:3" />
        <Image src="c.svg" alt="" ratio="1:1" />
    </Grid>
    <Text></Text>
</Section>
`;
  const before = kinds(src);
  assert.deepEqual(before, ['break-run 1.0', 'empty-box 1.1', 'repeat 1.2.1 ratio→1:1', 'empty-text 1.3']);
  const { out, changed, removed } = fixed(src);
  assert.equal(out, `<!-- 手書き -->
<Section padding="lg">
    <Text>はじめ</Text>
    <Text>つづき</Text>
    <Grid columns="3"   gap="md">
        <Image src="a.svg" alt="" ratio="1:1" />
        <Image src="b.svg" alt="" ratio="1:1" />
        <Image src="c.svg" alt="" ratio="1:1" />
    </Grid>
</Section>
`);
  assert.deepEqual(changed, [[1, 0], [1, 1], [1, 2, 1]]);
  assert.deepEqual(removed, [[1, 1], [1, 3]]);
  assert.deepEqual(drifts(out), []);
  // The batch's first choice leaves out what only follows the most (align.md §3.3).
  assert.deepEqual(drifts(src).filter(chosenAtFirst).map((f) => f.kind), ['break-run', 'empty-box', 'empty-text']);
  assert.equal(fixed(src, chosenAtFirst).out.includes('src="b.svg" alt="" ratio="4:3"'), true);
});

test('a finding is found again by its key in the same page, and not once the page has changed', () => {
  const a = drifts(CARDS('xs', 'md', 'xs'));
  const b = drifts(CARDS('xs', 'md', 'xs'));
  assert.equal(findingOf(b, a[0].key).path.join('.'), '0.0.1');
  assert.equal(findingOf(drifts(CARDS()), a[0].key), null);
  // A fix whose block is no longer of its type, or has the value already, does nothing.
  assert.deepEqual(applyFixes(sf, sf.parse('<Text>a</Text>\n'), [{ ...a[0], path: [0] }]), { changed: [], removed: [] });
  assert.deepEqual(applyFixes(sf, sf.parse('<Stack gap="xs" />\n'), [{ ...a[0], path: [0] }]), { changed: [], removed: [] });
  // A box or a paragraph that is no longer empty is not taken away (a path from before the page changed).
  const [box] = drifts('<Stack gap="sm" />\n');
  const [para] = drifts('<Text></Text>\n');
  const full = sf.parse('<Stack gap="sm">\n  <Text>a</Text>\n</Stack>\n');
  assert.deepEqual(applyFixes(sf, full, [box]), { changed: [], removed: [] });
  assert.deepEqual(applyFixes(sf, sf.parse('<Text>a</Text>\n'), [para]), { changed: [], removed: [] });
  assert.equal(sf.serialize(full), '<Stack gap="sm">\n  <Text>a</Text>\n</Stack>\n');
});

test('only attributes the schema has are compared, each a token or a value of its own (no number to type)', () => {
  const components = new Map(schema.components.map((c) => [c.name, c]));
  for (const [type, attrs] of Object.entries(LAYOUT_ATTRS)) {
    for (const a of attrs) {
      const attr = components.get(type)?.attributes.find((x) => x.name === a);
      assert.ok(attr, `${type}.${a}`);
      assert.ok(['space', 'enum', 'int'].includes(attr.type) && (attr.type !== 'int' || attr.max - attr.min < 24), `${type}.${a}: ${attr.type}`);
    }
  }
});
