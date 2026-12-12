// node --test packages/editor/parts-core.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { allPartsFrom, blockProblem, blockWord, definitionFrom, fillIndex, fillUsed, inUseWords, isUserPartId, nameFor, nameOk, labelOk, pagesWords, partImpactWords, partNode, partProblemsFrom, partProblemsHead, partProblemWords, partRefusalWords, partsOffered, partStateWords, pluginPartsFrom, publishImpactWords, slotCandidates, slotCount, SLOT_IDS, slotLabels, SLOT_MAX, slotMetaFrom, slotNamesTaken, slotNameFor, slotsOf, slotWrite, userPartsFrom } from './parts-core.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { createParts } from '../source/js/parts.mjs';

const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
const sf = createSourceFormat(schema);
const parts = createParts(schema);
const words = (value) => [{ type: 'text', value }];

const card = {
  type: 'Stack', props: { gap: 'sm', surface: 'card' }, children: [
    { type: 'Image', props: { src: '../media/0123456789abcdef.png', alt: '' } },
    { type: 'Heading', props: { level: '3' }, children: words('山田 花子') },
    { type: 'Text', props: { tone: 'muted' }, children: [{ type: 'text', value: '店長' }, { type: 'Strong', props: {}, children: words('です') }] },
    { type: 'Text', props: {}, children: words('ひとことを書きます。とても長い文で、二十四文字を超えるところで切ります。') },
    { type: 'Button', props: { href: '/contact' }, children: words('お問い合わせ') },
  ],
};

test('a part\'s id: part-<name>, never the header\'s, the footer\'s or a layout\'s', () => {
  assert.equal(isUserPartId('part-staff-card'), true);
  assert.equal(isUserPartId('part-page-top'), true);
  for (const id of ['part-header', 'part-footer', 'part-header-en', 'part-footer-x', 'part-post', 'part-posts', 'part-page', 'part-front', 'part-page-en', 'part-front-en', 'part-page-ja', 'part-404', 'part-Staff', 'staff', 'part-a_b', `part-${'a'.repeat(33)}`]) {
    assert.equal(isUserPartId(id), false, id);
  }
});

test('making parts is offered on a site served on its own, or where there are parts already', () => {
  assert.equal(partsOffered({ wge: 1, ok: true, site: true, account: { name: 'a' } }), true);
  // Behind a front (no account of its own) and on a blog alone: not, as a contact form's way.
  assert.equal(partsOffered({ wge: 1, ok: true, site: true }), false);
  assert.equal(partsOffered({ wge: 1, ok: true, blog: true, account: {} }), false);
  assert.equal(partsOffered({ wge: 1, ok: true, site: true }, { userParts: [{ id: 'part-x' }] }), true);
  assert.equal(partsOffered(null), false);
});

test('the parts listed, by name', () => {
  const got = userPartsFrom({ userParts: [
    { id: 'part-staff-card', name: 'staff-card', label: 'スタッフ', slots: [{ name: 'name', label: '名前' }, { name: 1 }], published: true, source: '<Text>x</Text>\n', uses: 3, usesLive: 2 },
    { id: 'part-header' },
    { id: 'part-plain' },
  ] });
  assert.deepEqual([...got.keys()], ['staff-card', 'plain']);
  // (usedSlots: the slots' names it published once, none listed here; the review of #224, low 1.)
  assert.deepEqual(got.get('staff-card'), { id: 'part-staff-card', name: 'staff-card', label: 'スタッフ', slots: [{ name: 'name', label: '名前' }], published: true, source: '<Text>x</Text>\n', uses: 3, usesLive: 2, usedSlots: [] });
  assert.deepEqual(got.get('plain'), { id: 'part-plain', name: 'plain', label: 'plain', slots: [], published: false, source: null, uses: 0, usesLive: 0, usedSlots: [] });
  assert.equal(userPartsFrom(null).size, 0);
});

test('the parts of the plugins that are on (nocode-plugins.md §4.5): placed as the site\'s, never opened, the site\'s winning a name', () => {
  const listed = {
    userParts: [{ id: 'part-card', label: 'サイトのカード', published: true, source: '<Text>site</Text>\n' }],
    pluginParts: [
      { name: 'staff', label: 'スタッフ', slots: [{ name: 'name', label: '名前' }], source: '<Text>x</Text>\n', plugin: { id: 'cards', name: '合成のカード' }, uses: 2, usesLive: 1 },
      { name: 'card', label: 'プラグインのカード', source: '<Text>plugin</Text>\n', plugin: { id: 'other', name: '別' } },
      { name: 'header', label: 'x', source: '' },
      { name: 'nosource', label: 'x' },
    ],
  };
  const plugins = pluginPartsFrom(listed);
  assert.deepEqual([...plugins.keys()], ['staff', 'card']);
  assert.deepEqual(plugins.get('staff'), { id: null, name: 'staff', label: 'スタッフ', slots: [{ name: 'name', label: '名前' }], published: true, source: '<Text>x</Text>\n', uses: 2, usesLive: 1, plugin: { id: 'cards', name: '合成のカード' } });
  const all = allPartsFrom(listed);
  assert.equal(all.get('card').source, '<Text>site</Text>\n');
  assert.equal(all.get('staff').plugin.id, 'cards');
  assert.equal(partsOffered({ wge: 1, ok: true, site: true }, { pluginParts: listed.pluginParts }), true);
  assert.equal(partStateWords(plugins.get('staff')), 'プラグイン「合成のカード」・2 ページで使用（公開中は 1 ページ）');
});

test('the candidates for slots, in the order of the source, with what each says now', () => {
  const got = slotCandidates(card);
  assert.deepEqual(got.map((c) => [c.path, c.type, c.now]), [
    [[0], 'Image', '0123456789abcdef.png'],
    [[1], 'Heading', '山田 花子'],
    [[2], 'Text', '店長です'],
    [[3], 'Text', 'ひとことを書きます。とても長い文で、二十四文字を…'],
    [[4], 'Button', 'お問い合わせ'],
  ]);
  assert.deepEqual(slotLabels(got), ['画像', '見出し', '文章', '文章 2', 'ボタン']);
  // The block itself may be the one slot.
  assert.deepEqual(slotCandidates({ type: 'Heading', props: { level: '2' }, children: words('題') }).map((c) => c.path), [[]]);
});

test('names a source writes, from what people read', () => {
  const taken = new Set(['staff-card']);
  const part = { part: true };
  assert.equal(nameFor('Staff card', new Set(), 'card', part), 'staff-card');
  assert.equal(nameFor('Staff card', taken, 'card', part), 'staff-card-2');
  // Japanese alone: the English word for what the block is (blockWord), numbered when taken.
  assert.equal(nameFor('スタッフ紹介のカード', new Set(), blockWord(card), part), 'card');
  assert.equal(nameFor('スタッフ紹介のカード', new Set(['card']), blockWord(card), part), 'card-2');
  assert.equal(blockWord({ type: 'Stack', props: {} }), 'group');
  assert.equal(blockWord({ type: 'Section', props: {} }), 'section');
  // A reserved name is never made: "Page" gives page-2; "Header" (whose numbers are a language's) the block's word.
  assert.equal(nameFor('Page', new Set(), 'card', part), 'page-2');
  assert.equal(nameFor('Header', new Set(), 'card', part), 'card');
  assert.equal(nameFor('Footer en', new Set(), 'section', part), 'section');
  assert.equal(nameFor('heading', new Set(['heading']), 'item'), 'heading-2');
  assert.equal(nameFor('A very long English name that goes on and on and on', new Set(), 'card', part).length <= 32, true);
  assert.equal(nameOk('staff-card'), true);
  assert.equal(nameOk('Staff'), false);
  assert.equal(labelOk('スタッフ'), true);
  assert.equal(labelOk(''), false);
  assert.equal(labelOk('a'.repeat(41)), false);
  assert.equal(labelOk('a\nb'), false);
  // As the server holds it (Api::partLabelOk, Plugins::wordsProblem; the review of E3b, L-1): nothing
  // that turns or hides the words around it, something to see; the name the part has already, as it is.
  for (const bad of ['\u{202E}カード', 'カ\u{200B}ード', '\u{0085}カード', 'カ\u{2028}ード', '\u{2066}カード\u{2069}', '\u{FEFF}', '\u{2800}', '\u{3000}']) assert.equal(labelOk(bad), false, JSON.stringify(bad));
  assert.equal(labelOk('\u{202E}前からの名前', '\u{202E}前からの名前'), true);
  assert.equal(labelOk('「お知らせ」の枠'), true);
});

test('a block with a part, a form or a first heading cannot be a part, as the server says', () => {
  assert.equal(blockProblem(card), null);
  assert.equal(blockProblem({ type: 'Stack', props: {}, children: [{ type: 'Part', props: { name: 'x' }, children: [] }] }).code, 'part-nested');
  assert.equal(blockProblem({ type: 'Form', props: { name: 'f' }, children: [] }).code, 'part-form');
  assert.equal(blockProblem({ type: 'Section', props: {}, children: [{ type: 'Heading', props: { level: '1' }, children: words('題') }] }).code, 'part-heading1');
  // Each one the server refuses too.
  for (const node of [{ type: 'Stack', props: {}, children: [{ type: 'Part', props: { name: 'x' }, children: [] }] }, { type: 'Heading', props: { level: '1' }, children: words('題') }]) {
    const doc = sf.parse(sf.serializeCanonical({ type: 'document', children: [node] }));
    assert.equal(parts.definitionProblem(doc).code, blockProblem(node).code);
  }
});

test('the definition made from a block: the slots on the parts chosen, none elsewhere, and the server takes it', () => {
  const marked = structuredClone(card);
  marked.children[3].props.slot = 'old';
  const def = definitionFrom(marked, [{ path: [0], name: 'photo' }, { path: [1], name: 'name' }]);
  assert.equal(def.children[0].props.slot, 'photo');
  assert.equal(def.children[1].props.slot, 'name');
  assert.equal('slot' in def.children[3].props, false);
  assert.equal('slot' in marked.children[0].props, false, 'the block chosen is not changed');
  const source = sf.serializeCanonical({ type: 'document', children: [def] });
  const doc = sf.parse(source);
  assert.equal(parts.definitionProblem(doc), null);
  assert.deepEqual(slotsOf(sf.toJSON(doc).children), [{ name: 'photo', type: 'Image', path: [0, 0] }, { name: 'name', type: 'Heading', path: [0, 1] }]);
  // Put in a page as a Part with its empty Fills, it expands to the block as it was (nothing of the part shows).
  const page = sf.parse(sf.serializeCanonical({ type: 'document', children: [partNode('staff-card', slotsOf(sf.toJSON(doc).children))] }));
  const expanded = parts.expandParts(page, { 'staff-card': doc });
  assert.equal(sf.serializeCanonical(expanded), sf.serializeCanonical({ type: 'document', children: [card] }));
});

test('a Part with an empty Fill for each slot, and finding a slot\'s Fill', () => {
  const part = partNode('staff-card', [{ name: 'photo' }, { name: 'name' }]);
  assert.deepEqual(part, { type: 'Part', props: { name: 'staff-card' }, children: [
    { type: 'Fill', props: { slot: 'photo' }, children: [] },
    { type: 'Fill', props: { slot: 'name' }, children: [] },
  ] });
  assert.equal(fillIndex(part, 'name'), 1);
  assert.equal(fillIndex(part, 'role'), -1);
  assert.equal(fillUsed(part.children[0]), false);
  assert.equal(fillUsed({ type: 'Fill', props: { slot: 'photo', src: '/a.png' }, children: [] }), true);
  assert.equal(fillUsed({ type: 'Fill', props: { slot: 'name' }, children: words('a') }), true);
});

test('writing in a slot: no Fill for words not changed, one added, changed, cleared', () => {
  const own = words('お名前');
  const bare = partNode('staff-card');
  // Pressed and left as it was: nothing (the part's words stay the part's, so changing the part reaches it).
  assert.deepEqual(slotWrite(bare, 'name', own, own, own), { op: 'none' });
  assert.deepEqual(slotWrite(bare, 'name', words('山田'), own, own), { op: 'add', index: 0, children: words('山田') });
  const filled = { type: 'Part', props: { name: 'x' }, children: [{ type: 'comment', value: ' a ' }, { type: 'Fill', props: { slot: 'name' }, children: words('山田') }] };
  assert.deepEqual(slotWrite(filled, 'name', words('佐藤'), words('山田'), own), { op: 'set', index: 1, children: words('佐藤') });
  // Written back to the part's words, or emptied: the Fill stays, empty (the slot still shown in the source).
  assert.deepEqual(slotWrite(filled, 'name', own, words('山田'), own), { op: 'set', index: 1, children: [] });
  assert.deepEqual(slotWrite(filled, 'name', [], words('山田'), own), { op: 'set', index: 1, children: [] });
  const button = { type: 'Part', props: { name: 'x' }, children: [{ type: 'Fill', props: { slot: 'action', href: '/a' }, children: words('申し込む') }] };
  assert.deepEqual(slotWrite(button, 'action', [], words('申し込む'), words('相談する')), { op: 'set', index: 0, children: [] });
  // Emptied with no Fill: the part's words stay.
  assert.deepEqual(slotWrite(bare, 'name', [], own, own), { op: 'none' });
});

test('the list\'s words, the refusals and the publish\'s question', () => {
  assert.equal(partStateWords({ published: true, uses: 3, usesLive: 3 }), '公開中・3 ページで使用');
  assert.equal(partStateWords({ published: true, uses: 4, usesLive: 3 }), '公開中・4 ページで使用（公開中は 3 ページ）');
  assert.equal(partStateWords({ published: false, uses: 0, usesLive: 0 }), '下書き（どのページにも表示されていません）・まだどのページにも置いていません');
  assert.equal(pagesWords([{ id: 'a', title: 'A' }, { id: 'b', title: '' }]), '「A」「b」');
  assert.equal(pagesWords([1, 2, 3, 4, 5].map((n) => ({ id: `p${n}`, title: `P${n}` }))), '「P1」「P2」「P3」ほか 2 ページ');
  assert.match(inUseWords('カード', [{ id: 'a', title: 'A' }], 'delete'), /^共通パーツ「カード」は「A」で使われているため削除できません。/);
  assert.match(inUseWords('カード', [{ id: 'a', title: 'A' }], 'unpublish'), /非公開にできません/);
  assert.equal(publishImpactWords('カード', 0), null);
  assert.match(publishImpactWords('カード', 2), /公開中のページ 2 件で使われています/);
  assert.match(partRefusalWords({ reason: 'part-unpublished', part: 'staff-card' }, () => 'スタッフ'), /共通パーツ「スタッフ」をまだ公開していません/);
  assert.match(partRefusalWords({ reason: 'part-fill', part: 'x', slot: 'photo' }), /「photo」/);
  assert.equal(partRefusalWords({ reason: 'stale' }), null);
});

test('before a part is published: the pages it changes by name, and the Fills that would not fit (nocode-plugins.md §2.6, v1\'s A7)', () => {
  const slot = (name) => ({ photo: '写真', name: '名前' })[name] ?? name;
  const pages = [1, 2, 3, 4].map((n) => ({ id: `p${n}`, title: `P${n}` }));
  assert.equal(partImpactWords('カード', { pages: [], unfit: [] }, slot), null);
  assert.equal(partImpactWords('カード', { pages, unfit: [] }, slot), '共通パーツ「カード」は公開中のページ 4 件（「P1」「P2」「P3」ほか 1 ページ）で使われています。公開すると、それらのページもすぐに更新されます。公開しますか？');
  const ask = partImpactWords('カード', {
    pages,
    unfit: [
      { id: 'p1', title: 'P1', code: 'part-unused', slot: 'photo' },
      { id: 'p2', title: 'P2', code: 'part-fill', slot: 'name' },
      { id: 'p3', title: 'P3', code: 'kept', reason: 'part-too-large', slot: null },
    ],
  }, slot);
  assert.match(ask, /^共通パーツ「カード」は公開中のページ 4 件/);
  assert.match(ask, /\n次のページでは、差し込み口が合わなくなります。\n/);
  assert.match(ask, /・「P1」の「写真」：差し込み口がなくなるため、入れた内容は表示されません。\n/);
  assert.match(ask, /・「P2」の「名前」：入れた内容が合わないため、共通パーツの元の内容で表示されます。\n/);
  assert.match(ask, /・「P3」：ページが大きくなりすぎるため、前の内容のまま更新されません。\n/);
  assert.match(ask, /公開しますか？$/);
  // Many: the first few, and how many more.
  const many = partImpactWords('カード', { pages, unfit: Array.from({ length: 7 }, (_, i) => ({ id: `q${i}`, title: `Q${i}`, code: 'part-unused', slot: 'photo' })) }, slot);
  assert.match(many, /・「Q4」の「写真」/);
  assert.doesNotMatch(many, /「Q5」/);
  assert.match(many, /ほか 2 件\n/);
});

test('the published pages their parts do not go into as written, in the list (nocode-plugins.md §2.5, v1\'s A8)', () => {
  const listed = {
    partProblems: [
      { id: 'team', title: 'チーム', code: 'kept', reason: 'part-missing', part: 'staff-card', slot: null },
      { id: 'about', title: '', code: 'part-fill', part: 'staff-card', slot: 'photo' },
      { id: '../x', title: 'x', code: 'kept', reason: 'part-missing', part: 'y', slot: null },
      { id: 'b', title: 'B', code: 'something', part: 'y', slot: null },
    ],
  };
  const problems = partProblemsFrom(listed);
  assert.deepEqual(problems.map((p) => p.id), ['team', 'about']);
  const label = (name) => (name === 'staff-card' ? 'スタッフ紹介' : name);
  const slot = (part, name) => (name === 'photo' ? '写真' : name);
  assert.equal(partProblemWords(problems[0], label, slot), '共通パーツ「スタッフ紹介」がないため、更新できず、前の内容のまま公開されています。');
  assert.equal(partProblemWords(problems[1], label, slot), '共通パーツ「スタッフ紹介」の「写真」に入れた内容が合わないため、共通パーツの元の内容で表示されています。');
  assert.match(partProblemWords({ id: 'c', title: 'C', code: 'kept', reason: 'part-too-large', part: 'staff-card', slot: null }, label, slot), /大きくなりすぎるため、更新できず、前の内容のまま/);
  assert.deepEqual(partProblemsFrom({}), []);
  assert.equal(partProblemsHead(problems), '共通パーツの都合で、意図どおりに公開できていないページがあります。ページを開いて、共通パーツか、そのページに入れた内容を直してください。');
});
test('the published pages whose list names a display that cannot be used, in the list (display-templates.md §3)', () => {
  const problems = partProblemsFrom({
    partProblems: [
      { id: 'stalls', title: '出展', code: 'display-missing', display: 'stall-card' },
      { id: 'team', title: 'チーム', code: 'kept', reason: 'part-missing', part: 'staff-card', slot: null },
      { id: 'b', title: 'B', code: 'display-missing', display: 'Stall Card' },
      { id: 'c', title: 'C', code: 'display-missing' },
      { id: 'd', title: 'D', code: 'display-missing', part: 'staff-card' },
    ],
  });
  assert.deepEqual(problems.map((p) => p.id), ['stalls', 'team']);
  assert.deepEqual(problems[0], { id: 'stalls', title: '出展', code: 'display-missing', reason: null, part: null, slot: null, display: 'stall-card' });
  assert.equal(partProblemWords(problems[0]), 'データ一覧の表示の形「stall-card」が使えないため、表示の形なしで表示されています。プラグインが有効か、データの種類が合っているか確認してください。');
  assert.equal(partProblemsHead(problems), '共通パーツやデータ一覧の表示の形の都合で、意図どおりに公開できていないページがあります。ページを開いて確認してください。');
});
test('the editor\'s preview draws each Part where it stands: the page\'s paths, its slots marked, a frame for one that cannot be drawn', async () => {
  const { createRenderer } = await import('../source/js/render.mjs');
  const theme = JSON.parse(readFileSync(new URL('../source/theme.default.json', import.meta.url), 'utf8'));
  const renderer = createRenderer(schema, theme, '');
  const defs = new Map([['staff-card', sf.parse('<Stack surface="card">\n  <Heading level="3" slot="name">お名前</Heading>\n  <Text>固定の文</Text>\n</Stack>\n')]]);
  const page = sf.parse('<Text>前</Text>\n<Part name="staff-card">\n  <Fill slot="name">山田</Fill>\n</Part>\n<Part name="gone" />\n');
  const html = renderer.renderFragment(page, '', { annotate: true, parts: defs, partLabel: (name, code) => `${name}:${code}` });
  assert.match(html, /<div data-wge-path="1" data-wge-part-at="1" class="wge-stack[^"]*"/);
  assert.match(html, /<h3 data-wge-slot="name"[^>]*>山田<\/h3>/);
  assert.equal((html.match(/data-wge-path="1"/g) ?? []).length, 1, 'nothing inside the part has a path of its own');
  assert.match(html, /<div data-wge-path="2" data-wge-part-at="2" class="wge-edit-raw wge-edit-part">gone:part-missing<\/div>/);
  // A Fill that does not fit is drawn as the frame, as its publish would be refused.
  const misfit = sf.parse('<Part name="staff-card">\n  <Fill slot="name" src="/a.png" />\n</Part>\n');
  assert.match(renderer.renderFragment(misfit, '', { annotate: true, parts: defs, partLabel: (name, code) => code }), />part-fill<\/div>/);
  // Without annotate, the page is expanded first, as published: no editor's attributes.
  const plain = renderer.renderFragment(sf.parse('<Part name="staff-card" />\n'), '', { parts: defs });
  assert.doesNotMatch(plain, /data-wge/);
});

test('v1\'s A6: a slot added on the part\'s page takes a name no page may still fill, a valid one, under the limit', () => {
  // By its kind, numbered past the names taken: the part's slots now, its published version's, its names
  // kept, and those the pages' Fills name that it has no more (the impact's part-unused).
  assert.equal(slotNameFor('Text', [[], [], []]), 'text');
  assert.equal(slotNameFor('Text', [['text'], ['text-2'], ['text-3']]), 'text-4', 'a name a page still fills is not given to another block');
  assert.equal(slotNameFor('Heading', [new Set(['heading'])]), 'heading-2');
  assert.equal(slotNameFor('Image', []), 'image');
  assert.equal(slotNameFor('Button', [['button', null, 7]]), 'button-2', 'what is not a name is passed over');
  assert.equal(SLOT_IDS.Text, 'text');
  // Always a name a source writes, put in a definition the server takes (no name twice).
  const taken = Array.from({ length: 60 }, (_, i) => (i === 0 ? 'text' : `text-${i + 1}`));
  const name = slotNameFor('Text', [taken]);
  assert.ok(nameOk(name) && !taken.includes(name), name);
  const def = sf.parse(`<Stack>\n  <Text slot="text">a</Text>\n  <Text slot="${slotNameFor('Text', [['text']])}">b</Text>\n</Stack>\n`);
  assert.equal(parts.definitionProblem(def), null);
  assert.equal(SLOT_MAX, 50);
});

test('v1\'s A6: the names a slot added may not take: on the screen, in the draft saved, published, kept, and filled by pages', () => {
  const tree = (source) => sf.toJSON(sf.parse(source)).children;
  const taken = slotNamesTaken({
    // On the screen: one released already (not saved), a name written twice.
    children: tree('<Stack>\n  <Text slot="text-2">a</Text>\n  <Text slot="text-2">b</Text>\n  <Text>c</Text>\n</Stack>\n'),
    // The draft saved still has the one released on the screen (the impact reads that one).
    saved: tree('<Stack>\n  <Text slot="text">a</Text>\n</Stack>\n'),
    // Published: one taken off in a draft before.
    published: tree('<Stack>\n  <Heading level="2" slot="heading">a</Heading>\n</Stack>\n'),
    kept: [{ name: 'image', label: '画像' }, { label: 'no name' }],
    // Fills the published pages hold that the draft has not, or that do not fit.
    impact: { ok: true, pages: [], unfit: [{ id: 'a', code: 'part-unused', slot: 'text-3' }, { id: 'b', code: 'part-fill', slot: 'button' }, { id: 'c', code: 'kept', reason: 'part-too-large', slot: null }] },
  });
  assert.deepEqual([...taken].sort(), ['button', 'heading', 'image', 'text', 'text-2', 'text-3']);
  assert.equal(slotNameFor('Text', [taken]), 'text-4');
  // Where the impact does not answer (a writer: 403; a front before it), the others still count.
  const without = slotNamesTaken({ children: tree('<Text slot="text">a</Text>\n'), impact: { ok: false, reason: 'forbidden' } });
  assert.deepEqual([...without], ['text']);
  assert.deepEqual([...slotNamesTaken({ impact: null })], []);
  assert.deepEqual([...slotNamesTaken()], []);
});

test('the review of #224 (low 1, PoC): a name the part published once is never given again, though no published page fills it', () => {
  const tree = (source) => sf.toJSON(sf.parse(source)).children;
  // v2 on the screen: A released (text-2 is in no source now), B to be marked; a draft page fills text-2,
  // which the impact does not read (a writer has none at all).
  const now = tree('<Section>\n  <Text slot="text">a</Text>\n  <Text>A</Text>\n  <Text>B</Text>\n</Section>\n');
  const rows = userPartsFrom({ userParts: [{ id: 'part-card', label: 'カード', slots: [{ name: 'text', label: '文章' }], usedSlots: ['text', 'text-2', 7], published: true }] });
  assert.deepEqual(rows.get('card').usedSlots, ['text', 'text-2'], 'the list\'s usedSlots read (what is not a name left out)');
  const taken = slotNamesTaken({ children: now, saved: now, published: now, kept: rows.get('card').slots, used: rows.get('card').usedSlots, impact: null });
  assert.equal(slotNameFor('Text', [taken]), 'text-3');
  assert.deepEqual(userPartsFrom({ userParts: [{ id: 'part-card' }] }).get('card').usedSlots, [], 'none listed: none');
});

test('v1\'s A6: the slots\' names to show: those kept, else the kind\'s word numbered past those shown (as the window names them)', () => {
  const slots = [{ name: 'heading', type: 'Heading' }, { name: 'text', type: 'Text' }, { name: 'text-2', type: 'Text' }, { name: 'image', type: 'Image' }];
  assert.deepEqual(slotMetaFrom(slots, [{ name: 'heading', label: '名前' }, { name: 'text', label: '文章' }]), [
    { name: 'heading', label: '名前' }, { name: 'text', label: '文章' }, { name: 'text-2', label: '文章 2' }, { name: 'image', label: '画像' },
  ]);
  // A label kept elsewhere is not taken twice by a new one.
  assert.deepEqual(slotMetaFrom([{ name: 'text-3', type: 'Text' }, { name: 'text', type: 'Text' }], [{ name: 'text', label: '文章 2' }]), [{ name: 'text-3', label: '文章' }, { name: 'text', label: '文章 2' }]);
  assert.deepEqual(slotMetaFrom(slots.slice(0, 1), null), [{ name: 'heading', label: '見出し' }]);
  assert.deepEqual(slotMetaFrom([], [{ name: 'gone', label: 'x' }]), [], 'a name kept for a slot no more is not said');
});

test('v1\'s A6: how many blocks mark a slot (2: refused when saved, part-slot-twice)', () => {
  const children = sf.toJSON(sf.parse('<Stack>\n  <Heading level="2" slot="a">x</Heading>\n  <Text slot="a">y</Text>\n  <Text slot="b">z</Text>\n</Stack>\n')).children;
  assert.equal(slotCount(children, 'a'), 2);
  assert.equal(slotCount(children, 'b'), 1);
  assert.equal(slotCount(children, 'c'), 0);
  assert.equal(slotsOf(children).length, 2, 'slotsOf says each name once');
});
