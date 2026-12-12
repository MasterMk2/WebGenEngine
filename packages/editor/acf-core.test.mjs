// Tests for acf-core.mjs (docs/design/wp-plugin-data.md §3, §9; D3a of §6): where ACF's field groups
// go, the candidates and their marks, the declaration made (held here to Data::fromDeclaration's
// rules, written out below from Data.php with types-core.mjs's figures, and to data-core.mjs's
// checkEntry for the values), the shared cases of the values (packages/source/fixtures/acf/values.json,
// which the server's port runs too), the report's words, and input made to break it. The samples:
// P0's acf.json (packages/source/fixtures/wp-export/plugins/) and the synthetic one of
// packages/source/fixtures/acf/ (ACF's 36 kinds, groups in groups, location rules of every sort).
//
// WGE_ACF_CORE names another copy of the core to test (a broken one must fail these tests).

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { checkEntry, encode } from './data-core.mjs';
import { FIELD_NAME, KINDS, LIMITS as TYPE_LIMITS, mendType, PLACES, TYPE_ID } from './types-core.mjs';
import { readFile } from './wp-export-core.mjs';

const {
  ACF_KINDS, ACF_TYPES, choiceKey, convertValue, declarationOf, destinationsOf, htmlToText, importData, LIMITS, markWords, mergeSummaries, NOTE_WORDS,
  personalMarks, planOf, readGroups, WORDPRESS_TYPES,
} = await import(new URL(process.env.WGE_ACF_CORE ?? './acf-core.mjs', import.meta.url));

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const p0 = JSON.parse(read('../source/fixtures/wp-export/plugins/acf.json'));
const groupsText = read('../source/fixtures/acf/groups.json');
const acf = JSON.parse(groupsText);
const summary = mergeSummaries(JSON.parse(read('../source/fixtures/acf/summary.json')));
const values = JSON.parse(read('../source/fixtures/acf/values.json'));
const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const clone = (v) => JSON.parse(JSON.stringify(v));

// ------------------------------------------------------------ Data::fromDeclaration, as written in Data.php

const LONE = /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/;
// eslint-disable-next-line no-control-regex
const label = (v, max) => typeof v === 'string' && v.trim() !== '' && [...v].length <= max && !/[\u0000-\u001f\u007f]/.test(v) && !LONE.test(v);
const onlyKeys = (o, known) => Object.keys(o).find((k) => !known.includes(k));

/**
 * The key Data::fromDeclaration would refuse a declaration by (as its DataError's), or null when it
 * would read it; "clash" for an id of a plugin's type (Api's check before saving, plugins.md §3). The
 * page and i18n keys are not checked here (the declarations made have none).
 */
function refusal(decl, plugins = []) {
  if (!isObject(decl)) return 'types.json';
  const extra = onlyKeys(decl, ['version', 'types']);
  if (extra !== undefined) return extra;
  if (decl.version !== 1) return 'version';
  if (!Array.isArray(decl.types) || decl.types.length === 0 || decl.types.length > TYPE_LIMITS.types) return 'types';
  const ids = new Set();
  const refs = [];
  for (const [i, t] of decl.types.entries()) {
    const at = `types[${i}]`;
    if (!isObject(t)) return at;
    const k = onlyKeys(t, ['id', 'label', 'title', 'fields', 'sort', 'card', 'page', 'links', 'table', 'logo', 'i18n']);
    if (k !== undefined) return `${at}.${k}`;
    if (typeof t.id !== 'string' || !TYPE_ID.test(t.id) || ids.has(t.id)) return `${at}.id`;
    ids.add(t.id);
    if (!label(t.label, TYPE_LIMITS.label)) return `${at}.label`;
    if (!Array.isArray(t.fields) || t.fields.length === 0 || t.fields.length > TYPE_LIMITS.fields) return `${at}.fields`;
    const fields = new Map();
    for (const [j, f] of t.fields.entries()) {
      const here = `${at}.fields[${j}]`;
      if (!isObject(f)) return here;
      const fk = onlyKeys(f, ['name', 'label', 'type', 'required', 'hint', 'max', 'maxSide', 'values', 'to', 'notes', 'translate']);
      if (fk !== undefined) return `${here}.${fk}`;
      if (typeof f.name !== 'string' || !FIELD_NAME.test(f.name) || fields.has(f.name)) return `${here}.name`;
      if (!label(f.label, TYPE_LIMITS.label)) return `${here}.label`;
      if (!KINDS.includes(f.type)) return `${here}.type`;
      if (Object.hasOwn(f, 'required') && typeof f.required !== 'boolean') return `${here}.required`;
      if (Object.hasOwn(f, 'hint') && !label(f.hint, TYPE_LIMITS.hint)) return `${here}.hint`;
      const limit = TYPE_LIMITS.max[f.type];
      if (Object.hasOwn(f, 'max') && (limit === undefined || !Number.isInteger(f.max) || f.max < 1 || f.max > limit)) return `${here}.max`;
      if (Object.hasOwn(f, 'maxSide') && (f.type !== 'image' || !Number.isInteger(f.maxSide) || f.maxSide < TYPE_LIMITS.maxSide.min || f.maxSide > TYPE_LIMITS.maxSide.max)) return `${here}.maxSide`;
      if (Object.hasOwn(f, 'values') !== (f.type === 'choice')) return `${here}.values`;
      if (f.type === 'choice') {
        if (!Array.isArray(f.values) || f.values.length === 0 || f.values.length > TYPE_LIMITS.values) return `${here}.values`;
        const bad = f.values.findIndex((v) => !label(v, TYPE_LIMITS.label));
        if (bad !== -1) return `${here}.values[${bad}]`;
        if (new Set(f.values).size !== f.values.length) return `${here}.values`;
      }
      if (Object.hasOwn(f, 'notes')) {
        if (f.type !== 'choice' || !isObject(f.notes)) return `${here}.notes`;
        for (const [v, note] of Object.entries(f.notes)) if (!f.values.includes(v) || !label(note, TYPE_LIMITS.note)) return `${here}.notes`;
      }
      if (Object.hasOwn(f, 'to') !== (f.type === 'ref')) return `${here}.to`;
      if (f.type === 'ref') {
        if (typeof f.to !== 'string' || !TYPE_ID.test(f.to)) return `${here}.to`;
        refs.push([`${here}.to`, f.to, t.id]);
      }
      if (Object.hasOwn(f, 'translate') && (typeof f.translate !== 'boolean' || !TYPE_LIMITS.translate.includes(f.type))) return `${here}.translate`;
      fields.set(f.name, f);
    }
    const kindOf = (n) => (typeof n === 'string' ? fields.get(n)?.type : undefined);
    if (kindOf(t.title) !== 'text') return `${at}.title`;
    const sort = t.sort ?? [];
    if (!Array.isArray(sort) || sort.length > PLACES.sort.max) return `${at}.sort`;
    for (const [j, n] of sort.entries()) if (!PLACES.sort.kinds.includes(kindOf(n))) return `${at}.sort[${j}]`;
    const card = t.card ?? {};
    if (!isObject(card)) return `${at}.card`;
    for (const [place, names] of Object.entries(card)) {
      const p = PLACES[`card.${place}`];
      if (p === undefined) return `${at}.card.${place}`;
      const list = place === 'meta' ? names : [names];
      if (!Array.isArray(list) || list.length > p.max) return `${at}.card.${place}`;
      if (list.some((n) => !p.kinds.includes(kindOf(n)))) return `${at}.card.${place}`;
    }
    if (Object.hasOwn(t, 'table')) {
      if (!Array.isArray(t.table) || t.table.length === 0 || t.table.length > PLACES.table.max) return `${at}.table`;
      for (const [j, n] of t.table.entries()) if (!PLACES.table.kinds.includes(kindOf(n)) || t.table.indexOf(n) !== j) return `${at}.table[${j}]`;
    }
    const links = t.links ?? {};
    if (!isObject(links)) return `${at}.links`;
    for (const [shown, via] of Object.entries(links)) if (!PLACES['links.shown'].kinds.includes(kindOf(shown)) || kindOf(via) !== 'ref') return `${at}.links.${shown}`;
    if (Object.hasOwn(t, 'logo')) {
      if (!isObject(t.logo) || onlyKeys(t.logo, ['image', 'url']) !== undefined || kindOf(t.logo.image) !== 'image') return `${at}.logo`;
      if (Object.hasOwn(t.logo, 'url') && kindOf(t.logo.url) !== 'url') return `${at}.logo.url`;
    }
  }
  for (const [where, to, from] of refs) if (!ids.has(to) || to === from) return where;
  for (const id of ids) if (plugins.includes(id)) return 'clash';
  return null;
}

/** The plan's declaration as the server would read it, and each new type as types-core.mjs's form keeps it. */
function assertDeclaration(plan, existing = null, plugins = []) {
  const decl = declarationOf(plan, existing);
  assert.equal(refusal(decl, plugins), null, JSON.stringify(decl));
  for (const t of plan.types.filter((x) => x.use && !x.kept)) assert.deepEqual(mendType(t.declaration), t.declaration, `${t.id}: every place names a field of a kind it takes`);
  return decl;
}

test('the mirror of Data::fromDeclaration refuses what Data.php refuses', () => {
  const ok = { version: 1, types: [{ id: 'a', label: 'A', title: 'n', fields: [{ name: 'n', label: 'N', type: 'text', max: 500 }] }] };
  assert.equal(refusal(ok), null);
  const broken = (change) => {
    const d = clone(ok);
    change(d);
    return refusal(d);
  };
  assert.equal(broken((d) => { d.types[0].fields[0].max = 501; }), 'types[0].fields[0].max');
  assert.equal(broken((d) => { d.types[0].fields[0].label = 'x'.repeat(41); }), 'types[0].fields[0].label');
  assert.equal(broken((d) => { d.types[0].fields[0].type = 'bool'; }), 'types[0].fields[0].type');
  assert.equal(broken((d) => { d.types[0].fields.push({ name: 'c', label: 'C', type: 'choice', values: ['x', 'x'] }); }), 'types[0].fields[1].values');
  assert.equal(broken((d) => { d.types[0].fields.push({ name: 'r', label: 'R', type: 'ref', to: 'a' }); }), 'types[0].fields[1].to');
  assert.equal(broken((d) => { d.types[0].title = 'm'; }), 'types[0].title');
  assert.equal(broken((d) => { d.types[0].card = { image: 'n' }; }), 'types[0].card.image');
  assert.equal(broken((d) => { d.types[0].fields[0].hint = '1\n2'; }), 'types[0].fields[0].hint');
  assert.equal(refusal(ok, ['a']), 'clash');
});

// ------------------------------------------------------------ the kinds and the samples

test('ACF\'s 36 kinds are each taken or reported; the synthetic sample has every one', () => {
  assert.equal(Object.keys(ACF_KINDS).length, 36);
  const used = new Set();
  const walk = (fields) => fields.forEach((f) => {
    used.add(f.type);
    walk(f.sub_fields ?? []);
    for (const l of Object.values(f.layouts ?? {})) walk(l.sub_fields ?? []);
  });
  acf.groups.forEach((g) => walk(g.fields));
  assert.deepEqual([...used].filter((k) => !Object.hasOwn(ACF_KINDS, k)), [], 'no kind of the sample unknown');
  assert.deepEqual(Object.keys(ACF_KINDS).filter((k) => !used.has(k)), [], 'every kind in the sample');
});

test('the synthetic sample is one the migration plugin could write (P0 reads it)', () => {
  const r = readFile('plugins/acf.json', new TextEncoder().encode(groupsText));
  assert.equal(r.ok, true, JSON.stringify(r));
});

test('P0\'s sample: a group on the posts becomes their table; no data type', () => {
  const plan = planOf(p0, [{ type: 'post', count: 2 }, { type: 'page', count: 1 }]);
  assert.deepEqual(plan.candidates, []);
  assert.deepEqual(plan.types, []);
  assert.deepEqual(plan.posts.post.fields.map((f) => [f.meta, f.how, f.kind, f.use]), [
    ['price', 'number', 'text', true], ['stock', 'bool', 'text', true], ['specs_size', 'text', 'text', true], ['specs_origin', 'select', 'text', true],
  ]);
  assert.deepEqual(plan.posts.post.fields[3].map, [['jp', '国内'], ['other', '海外']], 'choices read from an object');
  assert.equal(plan.posts.post.fields[0].hint, '税込みの円');
  assert.deepEqual(plan.posts.page, { groups: [], fields: [] });
  assert.ok(plan.report.some((r) => r.code === 'acf-table'));
  assert.equal(convertValue(plan.posts.post.fields[1], '1').value, 'はい');
  assert.equal(convertValue(plan.posts.post.fields[3], 'jp').value, '国内');
});

// ------------------------------------------------------------ where groups go

test('where each group goes, by its location rules', () => {
  const { groups } = readGroups(acf);
  const where = Object.fromEntries(groups.map((g) => [g.key, destinationsOf(g)]));
  assert.deepEqual(where.group_prod.to, ['product']);
  assert.deepEqual(where.group_post.to, ['post', 'page'], 'OR: each place it names');
  assert.deepEqual(where.group_common.to, ['product', 'event']);
  assert.deepEqual(where.group_event.to, ['event'], 'who edits does not change where the values are');
  assert.deepEqual(where.group_user.to, []);
  assert.equal(where.group_user.report[0].code, 'acf-elsewhere');
  assert.deepEqual(where.group_notpost.to, [], 'only != says nowhere');
  assert.equal(where.group_notpost.report[0].code, 'acf-location');
  assert.deepEqual(where.group_options.to, []);
  assert.deepEqual(where.group_unknown_rule.to, ['event']);
  assert.match(where.group_unknown_rule.report[0].text, /plugin_rule/);
  assert.deepEqual(groups.map((g) => g.key).slice(-2), ['group_common', 'group_unknown_rule'], 'in ACF\'s order (menu_order)');
  const one = (rules, posts) => destinationsOf({ title: 't', location: [rules] }, posts).to;
  const r = (param, value, operator = '==') => ({ param, operator, value });
  assert.deepEqual(one([r('post_category', 'category:news')]), ['post']);
  assert.deepEqual(one([r('page_template', 'x.php')]), ['page']);
  assert.deepEqual(one([r('post_type', 'product'), r('post_taxonomy', 'product_cat:shoes')]), ['product'], 'the post type named wins');
  assert.deepEqual(one([r('post_type', 'a'), r('post_type', 'b')]), [], 'two post types at once: none');
  assert.deepEqual(one([r('post_type', 'a'), r('post_type', 'a', '!=')]), []);
  assert.deepEqual(one([r('post_type', 'attachment')]), []);
  assert.deepEqual(one([r('post_type', 'wp_block')]), [], 'a post type taken elsewhere');
  assert.deepEqual(one([r('post', '42')]), [], 'one post: its type not known');
  assert.deepEqual(one([r('post', '42')], { 42: 'product' }), ['product'], 'one post: its type known');
  assert.deepEqual(one([r('post_type', 'product', '===')]), [], 'an operator not known');
  assert.deepEqual(destinationsOf({ title: 't', location: [] }).to, []);
});

// ------------------------------------------------------------ the candidates and their marks

test('every post type of the WXR files is a candidate but those taken elsewhere; marked ones not chosen at first', () => {
  const plan = planOf(acf, summary);
  assert.deepEqual(plan.candidates.map((c) => [c.type, c.selected, c.marks.map((m) => m.code)]), [
    ['product', true, []],
    ['shop_order', false, ['personal-name', 'personal-field']],
    ['shop', false, ['personal-field']],
    ['event', true, []],
    ['staff', true, []],
    ['flamingo_inbound', false, ['personal-name']],
  ]);
  const shop = plan.candidates.find((c) => c.type === 'shop');
  assert.deepEqual(shop.marks[0], { code: 'personal-field', kinds: ['email', 'tel', 'address'], fields: ['map', 'mail', 'tel'] });
  assert.deepEqual(plan.candidates.find((c) => c.type === 'shop_order').marks[1].fields, ['_billing_email', '_billing_phone', '_billing_address_1']);
  assert.equal(plan.candidates.find((c) => c.type === 'event').label, 'イベント', 'the label of a post type ACF made');
  assert.equal(plan.candidates.find((c) => c.type === 'staff').label, 'スタッフ', 'the label the summary gives');
  assert.equal(plan.candidates.find((c) => c.type === 'staff').acf, false);
  assert.deepEqual(plan.candidates.find((c) => c.type === 'product').groups, ['商品の項目', '商品とイベントの共通']);
  // None is left out unsaid.
  const told = plan.report.filter((r) => r.code === 'acf-not-candidate').map((r) => r.type);
  assert.deepEqual(told, ['post', 'page', 'attachment', 'nav_menu_item', 'wp_block', 'wpcf7_contact_form', 'wp_navigation', 'acf-field-group']);
  for (const t of [...WORDPRESS_TYPES, ...ACF_TYPES]) assert.equal(planOf(acf, [{ type: t, count: 1 }]).candidates.length, 0, t);
  assert.ok(plan.report.some((r) => r.code === 'acf-personal-field' && r.type === 'shop' && /既定では選んでいません/.test(r.text)));
  // Chosen by the screen, a marked one is made.
  const chosen = planOf(acf, summary, { choices: { types: { shop: true, staff: false } } });
  assert.deepEqual(chosen.types.map((t) => t.cpt), ['product', 'shop', 'event']);
});

test('the marks: by the words of a name, never by a part of a word', () => {
  const f = (name, label = '', type = 'text') => ({ field: { name, label, type } });
  const kinds = (fields, metaKeys = []) => personalMarks('thing', 'thing', fields, metaKeys).flatMap((m) => m.kinds ?? []);
  assert.deepEqual(kinds([f('border_color'), f('ordered_list'), f('telescope'), f('mailbox_size')]), [], 'border is not order, telescope not tel');
  assert.deepEqual(kinds([f('zip_code')]), ['address']);
  assert.deepEqual(kinds([f('x', '電話')]), ['tel']);
  assert.deepEqual(kinds([f('x', 'ご住所')]), ['address']);
  assert.deepEqual(kinds([f('x', 'Ｅメール')]), ['email'], 'full-width letters read as half-width');
  assert.deepEqual(kinds([f('contact', '', 'email')]), ['email'], 'ACF\'s email kind');
  assert.deepEqual(kinds([f('where', '', 'google_map')]), ['address']);
  assert.deepEqual(kinds([], ['_billing_email', '_shipping_postcode']), ['email', 'address']);
  const name = (slug, label = '') => personalMarks(slug, label, [], []).map((m) => m.word);
  assert.deepEqual(name('shop_order'), ['order']);
  assert.deepEqual(name('orders'), ['order']);
  assert.deepEqual(name('inquiries'), ['inquiry']);
  assert.deepEqual(name('border'), []);
  assert.deepEqual(name('news', '会員のお知らせ'), ['会員']);
  assert.deepEqual(name('product', '商品'), []);
  assert.match(markWords({ code: 'personal-name', word: 'order' }, '注文'), /^「注文」は、名前から/);
});

// ------------------------------------------------------------ the declaration

test('the types made, their fields, and the declaration Data.php would read', () => {
  const plan = planOf(acf, summary, { choices: { types: { shop: true } } });
  const product = plan.types.find((t) => t.cpt === 'product');
  assert.equal(product.id, 'product');
  assert.deepEqual(product.archive, { path: '/product/', known: false });
  assert.deepEqual(plan.types.find((t) => t.cpt === 'event').archive, { path: '/events/', known: true }, 'ACF\'s own post type: its list\'s address');
  const kind = Object.fromEntries(product.fields.map((f) => [f.name, [f.kind, f.use]]));
  assert.deepEqual(kind, {
    title: ['text', true], body: ['longtext', true], image: ['image', true], catch: ['text', true], notes: ['longtext', true], price: ['int', true], rating: ['text', true],
    maker_site: ['url', true], photo: ['image', true], manual: ['url', true], detail: ['longtext', true], video: ['url', true], size: ['choice', true], colors: ['text', true],
    options: ['text', true], condition: ['text', true], align: ['choice', true], in_stock: ['choice', true], buy_link: ['url', true], shop: ['ref', true], guide_page: ['text', true],
    related: ['text', true], tags_extra: ['text', true], release: ['text', true], sale_start: ['text', true], open_time: ['text', true], theme_color: ['text', true],
    specs_size: ['text', true], specs_origin: ['choice', true], specs_inner_material: ['text', true], memo: ['text', false], product_cat: ['choice', false],
  });
  assert.equal(product.fields.filter((f) => f.use).length, TYPE_LIMITS.fields, '30 used, the rest to be chosen');
  assert.ok(plan.report.some((r) => r.code === 'acf-too-many' && r.type === 'product'));
  assert.equal(product.fields.find((f) => f.name === 'catch').max, 200, 'its longest value (120) within 200〜500');
  assert.equal(product.fields.find((f) => f.name === 'catch').hint, '一覧に表示する 短い文', 'instructions as one line');
  assert.equal(product.fields.find((f) => f.name === 'price').required, true);
  assert.equal(product.fields.find((f) => f.name === 'specs_inner_material').label, '仕様：素材：主な素材', 'a group in a group: flattened');
  assert.deepEqual(product.declaration.card, { image: 'image' });
  assert.deepEqual(product.declaration.fields.find((f) => f.name === 'shop'), { name: 'shop', label: '取扱店', type: 'ref', to: 'shop' });
  assert.deepEqual(plan.types.find((t) => t.cpt === 'shop').fields.find((f) => f.name === 'featured').to, 'product', 'refs both ways');
  const event = plan.types.find((t) => t.cpt === 'event');
  assert.deepEqual(event.fields.map((f) => f.name), ['title', 'body', 'day', 'place', 'area', 'memo', 'extra', 'event_area'], 'no picture when no item has one');
  assert.equal(event.fields.find((f) => f.name === 'day').required, true);
  // No field of a kind not taken, nor one inside a repeater or a flexible content.
  const kindOfKey = new Map();
  const walk = (fields, inside) => fields.forEach((f) => {
    kindOfKey.set(f.key, inside ?? f.type);
    walk(f.sub_fields ?? [], inside ?? (f.type === 'group' ? null : f.type));
    for (const l of Object.values(f.layouts ?? {})) walk(l.sub_fields ?? [], f.type);
  });
  acf.groups.forEach((g) => walk(g.fields, null));
  const taken = plan.types.flatMap((t) => t.fields.filter((f) => f.from === 'acf').map((f) => kindOfKey.get(f.key)));
  assert.equal(taken.length, 38, 'product 28 (the common memo too), shop 5, event 5');
  for (const k of ['password', 'user', 'gallery', 'repeater', 'flexible_content', 'clone', 'icon_picker', 'message', 'accordion', 'tab', 'group']) assert.ok(!taken.includes(k), k);
  const decl = assertDeclaration(plan);
  assert.deepEqual(decl.types.map((t) => t.id), ['product', 'shop', 'event', 'staff']);
  // Without the shop, a ref to it is the title's words.
  const alone = planOf(acf, summary);
  assert.equal(alone.types.find((t) => t.cpt === 'product').fields.find((f) => f.name === 'shop').kind, 'text');
  assertDeclaration(alone);
});

test('every candidate chosen, the screen\'s choices of fields and kinds: still a declaration Data.php reads', () => {
  const all = Object.fromEntries(planOf(acf, summary).candidates.map((c) => [c.type, true]));
  const plan = planOf(acf, summary, {
    choices: {
      types: all,
      fields: { product: { field_prod_catch: false, field_prod_notes: false, 'tax:product_cat': true, field_common_memo: true, image: false } },
      kinds: { product: { field_prod_price: 'text', field_prod_size: 'text', field_prod_shop: 'text', field_prod_catch: 'longtext', 'tax:product_cat': 'text', field_prod_align: 'ref' } },
    },
  });
  const product = plan.types.find((t) => t.cpt === 'product');
  const by = Object.fromEntries(product.fields.map((f) => [choiceKey(f), f]));
  assert.equal(by.field_prod_catch.use, false);
  assert.equal(by['tax:product_cat'].use, true);
  assert.equal(by.field_common_memo.use, true);
  assert.equal(by.image.use, false);
  assert.equal(by.field_prod_price.kind, 'text');
  assert.equal(by.field_prod_size.kind, 'text');
  assert.equal(by.field_prod_shop.kind, 'text');
  assert.equal(by.field_prod_align.kind, 'choice', 'a kind not of its alternatives is not taken');
  assert.equal(by['tax:product_cat'].kind, 'text');
  assert.deepEqual(product.declaration.card, { image: 'photo' }, 'without the featured image, the first picture used');
  assert.equal(convertValue(by.field_prod_size, 'm').value, '中');
  assert.equal(convertValue(by.field_prod_price, '12.5').value, '12.5');
  assert.equal(convertValue(by.field_prod_shop, '21', values.ctx).value, '駅前店');
  assert.deepEqual(plan.types.map((t) => t.cpt), ['product', 'shop_order', 'shop', 'event', 'staff', 'flamingo_inbound']);
  assertDeclaration(plan);
});

test('ids: from the post type\'s name; a type already declared kept when it takes the fields; never a plugin\'s', () => {
  const plan0 = planOf(acf, summary);
  const saved = declarationOf(plan0);
  // The same import again: the types are there and take the same fields.
  const again = planOf(acf, summary, { existing: saved });
  assert.deepEqual(again.types.map((t) => [t.id, t.kept]), [['product', true], ['event', true], ['staff', true]]);
  assert.deepEqual(declarationOf(again, saved), saved, 'nothing added');
  assert.ok(again.report.some((r) => r.code === 'acf-kept'));
  // A type of the same id that does not take them: another id.
  const other = { version: 1, types: [{ id: 'product', label: '別の商品', title: 'name', fields: [{ name: 'name', label: '名前', type: 'text' }] }] };
  const beside = planOf(acf, summary, { existing: other, plugins: ['staff'] });
  assert.deepEqual(beside.types.map((t) => t.id), ['product2', 'event', 'staff2']);
  assert.ok(beside.report.some((r) => r.code === 'acf-same-id' && r.level === 'warn' && /product2/.test(r.text)));
  const besideSaved = assertDeclaration(beside, other, ['staff']);
  // Imported again: the types made under other ids are kept too.
  const twice = planOf(acf, summary, { existing: besideSaved, plugins: ['staff'] });
  assert.deepEqual(twice.types.map((t) => [t.id, t.kept]), [['product2', true], ['event', true], ['staff2', true]]);
  assert.deepEqual(declarationOf(twice, besideSaved), besideSaved);
  // What is not kept (§9.9): a value longer than the type takes, a choice the type has not. Each gets a type of its own.
  const longer = mergeSummaries([JSON.parse(read('../source/fixtures/acf/summary.json')).flat(), [{ type: 'product', count: 1, fields: { field_prod_catch: { longest: 300, notInt: 1 } } }]]);
  assert.deepEqual(planOf(acf, longer, { existing: saved }).types.map((t) => [t.id, t.kept]), [['product2', false], ['event', true], ['staff', true]]);
  const more = clone(acf);
  more.groups[0].fields.find((f) => f.key === 'field_prod_size').choices.xs = '極小';
  assert.deepEqual(planOf(more, summary, { existing: saved }).types.map((t) => [t.id, t.kept]), [['product2', false], ['event', true], ['staff', true]]);
  // Ids from names in other letters, and names no id can be made of.
  const odd = planOf({ version: 1, groups: [] }, [{ type: '商品', count: 1 }, { type: '__proto__', count: 1 }, { type: 'constructor', count: 1 }, { type: 'a-very-long-post-type-name', count: 1 }]);
  assert.deepEqual(odd.types.map((t) => t.id), ['type', 'proto', 'constructor', 'averylongposttyp']);
  assertDeclaration(odd);
});

test('at most 20 types with those declared; a ref to one not made is words', () => {
  const nineteen = { version: 1, types: Array.from({ length: 19 }, (_, i) => ({ id: `t${i}`, label: `T${i}`, title: 'n', fields: [{ name: 'n', label: 'N', type: 'text' }] })) };
  const plan = planOf(acf, summary, { existing: nineteen, choices: { types: { shop: true } } });
  assert.deepEqual(plan.types.map((t) => [t.cpt, t.use]), [['product', true], ['shop', false], ['event', false], ['staff', false]]);
  assert.equal(plan.report.filter((r) => r.code === 'acf-types-limit').length, 3);
  assert.equal(plan.types[0].fields.find((f) => f.name === 'shop').kind, 'text', 'the shop is not made');
  assert.equal(assertDeclaration(plan, nineteen).types.length, 20);
});

test('a post object pointing to its own post type is words (a ref may not point to its own type)', () => {
  const self = {
    version: 1,
    groups: [{ key: 'g', title: 'g', fields: [{ key: 'f', name: 'parent', label: '親', type: 'post_object', post_type: ['thing'] }], location: [[{ param: 'post_type', operator: '==', value: 'thing' }]] }],
  };
  const plan = planOf(self, [{ type: 'thing', count: 2 }]);
  assert.equal(plan.types[0].fields.find((f) => f.name === 'parent').kind, 'text');
  assertDeclaration(plan);
});

// ------------------------------------------------------------ the values

/** PHP's serialize() of a value as values.json writes it (a list's keys 0..n-1, an object's as written). */
function phpSerialize(v) {
  const str = (s) => `s:${Buffer.byteLength(s, 'utf8')}:"${s}";`;
  if (v === null) return 'N;';
  if (typeof v === 'boolean') return `b:${v ? 1 : 0};`;
  if (typeof v === 'number') return Number.isInteger(v) ? `i:${v};` : `d:${v};`;
  if (typeof v === 'string') return str(v);
  const entries = Array.isArray(v) ? v.map((x, i) => [i, x]) : Object.entries(v);
  return `a:${entries.length}:{${entries.map(([k, x]) => (typeof k === 'number' || /^(?:0|-?[1-9][0-9]*)$/.test(k) ? `i:${k};` : str(k)) + phpSerialize(x)).join('')}}`;
}

const sent = importData(planOf(acf, summary, { choices: { types: { shop: true } } }));
const specOf = (name) => {
  const [where, key] = name.split('.');
  if (where === 'posts') return sent.posts.find((f) => f.key === key);
  return sent.types.find((t) => t.cpt === where)?.fields.find((f) => f.name === key);
};

test('values.json: its specs are those the plan sends', () => {
  for (const [name, spec] of Object.entries(values.specs)) assert.deepEqual(specOf(name), spec, name);
});

test('import.json: what the server is sent (acf) and the declaration saved, as the core makes them (test-wp-import.php sends them)', () => {
  const shared = JSON.parse(read('../source/fixtures/acf/import.json'));
  const plan = planOf(acf, summary, { choices: { types: { shop: true } } });
  assert.deepEqual(shared.acf, importData(plan));
  assert.deepEqual(shared.declaration, declarationOf(plan));
  assert.deepEqual(shared.acf.types.map((t) => [t.id, t.label]), [['product', 'product'], ['shop', 'shop'], ['event', 'イベント'], ['staff', 'スタッフ']], 'each type with its name, for the list\'s page');
});

test('the choices\' words (a select\'s, a true/false\'s, a taxonomy\'s terms) keep nothing that turns or hides words, 「」 as 『』 (the review of D3c, low-2)', () => {
  const TURNS = /[\u{0080}-\u{009F}\u{061C}\u{200B}-\u{200F}\u{202A}-\u{202E}\u{2066}-\u{2069}\u{2028}\u{2029}\u{FEFF}]/u;
  const hostile = structuredClone(acf);
  const group = { key: 'group_ev2', title: 'イベントの情報', active: true, menu_order: 0, location: [[{ param: 'post_type', operator: '==', value: 'event' }]], fields: [
    { key: 'field_ev_kind2', label: '種類', name: 'kind2', type: 'select', choices: { a: '<img src=x onerror=1>', b: '\u{202E}見本」の「', c: '\u{200B}' }, multiple: 0 },
    { key: 'field_ev_open2', label: '受付', name: 'open2', type: 'true_false', ui: 1, ui_on_text: '\u{2066}受付中\u{2069}', ui_off_text: '「終了」' },
  ] };
  hostile.groups.push(group);
  const sum = structuredClone(summary);
  sum.find((s) => s.type === 'event').taxonomies = [{ taxonomy: 'event_area', label: '地域', terms: ['\u{202E}見本「x」の\u{200B}地区\u{2066}', '北地区'], most: 1 }];
  const plan = planOf(hostile, sum);
  const event = plan.types.find((t) => t.cpt === 'event');
  const kind = event.fields.find((f) => f.key === 'field_ev_kind2');
  const open = event.fields.find((f) => f.key === 'field_ev_open2');
  const area = event.fields.find((f) => f.from === 'tax');
  assert.deepEqual(kind.map, [['a', '<img src=x onerror=1>'], ['b', '見本』の『'], ['c', 'c']], 'markup is words (the renderer writes it as text); nothing left: the key');
  assert.deepEqual(kind.values, ['<img src=x onerror=1>', '見本』の『', 'c']);
  assert.deepEqual([open.on, open.off, open.values], ['受付中', '『終了』', ['受付中', '『終了』']]);
  assert.deepEqual(area.values, ['見本『x』の地区', '北地区']);
  for (const w of [...declarationOf(plan).types.flatMap((t) => t.fields.flatMap((f) => f.values ?? [])), ...importData(plan).types.flatMap((t) => t.fields.flatMap((f) => [...(f.values ?? []), ...(f.map ?? []).map((p) => p[1]), f.on ?? '', f.off ?? '']))]) {
    assert.ok(!TURNS.test(w), JSON.stringify(w));
  }
  // The item's value is the words as the core made them (the server's AcfValue the same: values.json).
  assert.equal(convertValue(kind, 'b').value, '見本』の『');
  assert.equal(convertValue(area, ['\u{202E}見本「x」の\u{200B}地区\u{2066}']).value, '見本『x』の地区');
  assert.equal(convertValue(open, '1').value, '受付中');
});

// A case "escaped": its raw's and value's \uXXXX read as those characters (values.json's about).
const unescaped = (v) => (typeof v === 'string' ? v.replace(/\\u([0-9a-fA-F]{4})/g, (_, x) => String.fromCodePoint(parseInt(x, 16))) : Array.isArray(v) ? v.map(unescaped) : v);

for (const c of values.cases) {
  test(`values.json: ${c.name}`, () => {
    const spec = typeof c.spec === 'string' ? values.specs[c.spec] : c.spec;
    assert.ok(spec, c.spec);
    const [raw, value] = c.escaped === true ? [unescaped(c.raw), unescaped(c.value)] : [c.raw, c.value];
    assert.deepEqual(convertValue(spec, raw, values.ctx), { value, notes: c.notes });
    if (c.stored !== undefined) assert.equal(phpSerialize(c.raw), c.stored, 'stored is the serialized form of raw');
  });
}

test('the values converted are values the data\'s check takes (data-core.mjs, as Data::checkEntry)', () => {
  const decl = declarationOf(planOf(acf, summary, { choices: { types: { shop: true } } }));
  let checked = 0;
  for (const t of sent.types) {
    const type = decl.types.find((x) => x.id === t.id);
    const item = {};
    for (const c of values.cases) {
      if (typeof c.spec !== 'string' || !c.spec.startsWith(`${t.cpt}.`)) continue;
      const { value } = convertValue(values.specs[c.spec], c.raw, values.ctx);
      const name = values.specs[c.spec].name;
      assert.equal(checkEntry(type, encode(type, { [name]: value })), null, `${c.name}: ${JSON.stringify(value)}`);
      if (value !== '' && item[name] === undefined) item[name] = value;
      checked++;
    }
    assert.equal(checkEntry(type, encode(type, item)), null, `${t.cpt}: ${JSON.stringify(item)}`);
  }
  assert.ok(checked > 40);
});

test('the notes have their words', () => {
  const codes = new Set(values.cases.flatMap((c) => c.notes.map((n) => n.code)));
  for (const code of codes) assert.ok(Object.hasOwn(NOTE_WORDS, code), code);
});

test('what the server is sent: the types filled, the posts\' and the pages\' tables (and their pictures)', () => {
  assert.equal(sent.v, 1);
  assert.deepEqual(sent.types.map((t) => [t.cpt, t.id, t.isNew, t.fields.length]), [['product', 'product', true, 30], ['shop', 'shop', true, 6], ['event', 'event', true, 8], ['staff', 'staff', true, 3]]);
  assert.deepEqual(sent.posts.map((f) => f.key), ['field_post_sub', 'field_post_pick', 'field_post_hero', 'field_post_mood', 'field_post_aside'], 'not the e-mail; the picture for its address');
  assert.deepEqual(sent.pages.map((f) => f.key), sent.posts.map((f) => f.key));
  const text = JSON.stringify(sent);
  for (const k of ['field_prod_secret', 'field_prod_owner', 'alternatives', '"use"']) assert.ok(!text.includes(k), k);
  const chosen = importData(planOf(acf, summary, { choices: { table: { post: { field_post_mail: true, field_post_sub: false } } } }));
  assert.deepEqual(chosen.posts.map((f) => f.key), ['field_post_pick', 'field_post_mail', 'field_post_hero', 'field_post_mood', 'field_post_aside']);
});

test('the choices sent at most: 20,000 pairs in all (as ImportData::MAX_MAPS); those past them not chosen, and said', () => {
  const choices = Object.fromEntries(Array.from({ length: 1000 }, (_, j) => [`k${j}`, `L${j}`]));
  const fields = Array.from({ length: 25 }, (_, i) => ({ key: `field_s${i}`, label: `選択${i}`, name: `s${i}`, type: 'select', instructions: '', required: 0, choices, multiple: 1 }));
  const many = { version: 1, plugin: '6.3.0', groups: [{ key: 'group_many', title: '多い', location: [[{ param: 'post_type', operator: '==', value: 'post' }], [{ param: 'post_type', operator: '==', value: 'shop' }]], fields }], postTypes: [], taxonomies: [] };
  const sums = [{ type: 'shop', count: 2 }, { type: 'post', count: 1 }];
  const pairs = (s) => [...s.types.flatMap((t) => t.fields), ...s.posts, ...s.pages].reduce((n, f) => n + (f.map?.length ?? 0), 0);
  assert.equal(LIMITS.maps, 20000);
  const plan = planOf(many, sums);
  const sentMany = importData(plan);
  assert.equal(pairs(sentMany), 20000, 'the types\' first, up to the limit');
  assert.equal(plan.types[0].fields.filter((f) => f.use && f.map !== undefined).length, 20);
  assert.equal(sentMany.posts.length, 0, 'the posts\' table: none past the limit');
  assert.equal(plan.report.filter((r) => r.code === 'acf-choices-limit').length, 1);
  // Chosen on the screen past the limit: still not sent, and said.
  const chosen = planOf(many, sums, { choices: { types: { shop: false }, table: { post: { field_s24: true } } } });
  const sentChosen = importData(chosen);
  assert.equal(pairs(sentChosen), 20000);
  assert.deepEqual(sentChosen.posts.map((f) => f.key), fields.slice(0, 20).map((f) => f.key));
  const said = chosen.report.filter((r) => r.code === 'acf-choices-limit');
  assert.equal(said.length, 1);
  assert.ok(said[0].level === 'warn' && said[0].text.endsWith('。') && said[0].text.includes('「選択20」'), said[0].text);
});

test('values not of the shape a kind is kept in, and values too long', () => {
  const text = { kind: 'text', how: 'text', max: 500 };
  assert.deepEqual(convertValue(text, 'a\uD800b'), { value: 'ab', notes: [] }, 'a lone surrogate taken out');
  assert.deepEqual(convertValue(text, 'x'.repeat(LIMITS.raw + 1)), { value: '', notes: [{ code: 'unread' }] });
  assert.deepEqual(convertValue(text, { a: 1 }), { value: '', notes: [{ code: 'unread' }] });
  assert.deepEqual(convertValue(text, true), { value: '', notes: [{ code: 'unread' }] });
  assert.deepEqual(convertValue({ kind: 'text', how: 'password' }, 'secret'), { value: '', notes: [{ code: 'unread' }] }, 'a kind not taken is never read');
  assert.deepEqual(convertValue(null, 'x'), { value: '', notes: [] });
  const many = convertValue(values.specs['product.colors'], Array.from({ length: 250 }, () => '0'));
  assert.deepEqual(many.notes, [{ code: 'cut' }], 'the first 200 items');
  assert.equal([...many.value].length, 399);
  const longer = convertValue(values.specs['product.options'], Array.from({ length: 200 }, () => 'ギフト対応の包装'));
  assert.deepEqual(longer.notes, [{ code: 'cut' }], 'cut to 500 characters');
  assert.equal([...longer.value].length, 500);
  assert.equal(convertValue(values.specs['product.price'], '99999999999').value, '', 'eleven digits');
  assert.equal(convertValue(values.specs['product.maker_site'], `https://example.com/${'a'.repeat(2000)}`).value, '', 'an address longer than 2,000');
});

// ------------------------------------------------------------ input made to break it

test('names read never become an object\'s own: __proto__, constructor', () => {
  const hostile = JSON.parse(`{"version":1,"plugin":"6.8.13","groups":[{"key":"g","title":"x","fields":[
    {"key":"f1","name":"__proto__","label":"A","type":"select","choices":{"__proto__":"ぷろと","constructor":"作り","toString":"文字"}},
    {"key":"f2","name":"constructor","label":"B","type":"checkbox","choices":{"__proto__":"ぷろと","valueOf":"値"}}
  ],"location":[[{"param":"post_type","operator":"==","value":"__proto__"}]]}]}`);
  const choices = JSON.parse('{"types":{"__proto__":true},"fields":{"__proto__":{"f1":true}},"kinds":{"__proto__":{"f1":"text"}}}');
  const plan = planOf(hostile, JSON.parse('[{"type":"__proto__","count":1,"fields":{"__proto__":{"longest":3,"notInt":0}}}]'), { choices });
  assert.equal(({}).polluted, undefined);
  assert.equal(Object.getPrototypeOf(plan.types[0]), Object.prototype);
  const f1 = plan.types[0].fields.find((f) => f.key === 'f1');
  assert.equal(f1.kind, 'text', 'the kind the screen chose for it');
  assert.deepEqual(f1.map, [['__proto__', 'ぷろと'], ['constructor', '作り'], ['toString', '文字']]);
  assert.equal(convertValue(f1, '__proto__').value, 'ぷろと');
  assert.equal(convertValue(f1, 'constructor').value, '作り');
  assert.equal(convertValue(f1, 'hasOwnProperty').value, 'hasOwnProperty', 'not a choice: as written');
  const f2 = plan.types[0].fields.find((f) => f.key === 'f2');
  assert.equal(convertValue(f2, JSON.parse('{"__proto__":"valueOf","x":"__proto__"}')).value, '値、ぷろと');
  assert.equal(convertValue({ kind: 'url', how: 'file' }, '1', JSON.parse('{"attachments":{"__proto__":"https://a.example.com/"}}')).value, '');
  assert.equal(convertValue({ kind: 'text', how: 'post', max: 500 }, 'constructor', { posts: {} }).value, 'constructor', 'not an id: as written');
  assert.deepEqual(convertValue({ kind: 'text', how: 'posts', max: 500 }, ['1'], JSON.parse('{"posts":{"__proto__":{"title":"x"}}}')), { value: '', notes: [{ code: 'missing' }] });
  assertDeclaration(plan);
});

test('choices and layouts as a list or as an object; fields not of the shape', () => {
  const group = (fields) => ({ version: 1, groups: [{ key: 'g', title: 'g', fields, location: [[{ param: 'post_type', operator: '==', value: 'thing' }]] }] });
  const plan = planOf(group([
    { key: 'a', name: 'a', label: 'A', type: 'radio', choices: ['x', 'y'] },
    { key: 'b', name: 'b', label: 'B', type: 'radio', choices: { 0: 'x', 1: 'y' } },
    { key: 'c', name: 'c', label: 'C', type: 'select', choices: 'x : X' },
    { key: 'd', name: 'd', label: 'D', type: 'flexible_content', layouts: [{ key: 'l', sub_fields: [{ key: 'd1', name: 'd1', label: 'D1', type: 'text' }] }] },
    'not a field',
    { name: 'nokey', label: 'N', type: 'text' },
    { key: 'e', name: 'e', label: 'E', type: 'a_plugins_kind' },
  ]), [{ type: 'thing', count: 1 }]);
  const by = Object.fromEntries(plan.types[0].fields.map((f) => [f.key ?? f.from, f]));
  assert.deepEqual(by.a.map, by.b.map, 'a list\'s index is its value');
  assert.equal(by.a.kind, 'choice');
  assert.equal(by.c.kind, 'text', 'no choices: words');
  assert.equal(by.d, undefined);
  assert.equal(by.e, undefined);
  assert.ok(plan.report.some((r) => r.code === 'acf-unread' && /2 個/.test(r.text)), 'two not of the shape');
  assert.ok(plan.report.some((r) => r.code === 'acf-dropped' && /a_plugins_kind/.test(r.text)));
  assertDeclaration(plan);
  // Choices too many or too long for a choice: words.
  const many = planOf(group([{ key: 'm', name: 'm', label: 'M', type: 'select', choices: Array.from({ length: 51 }, (_, i) => `c${i}`) }]), [{ type: 'thing', count: 1 }]);
  assert.equal(many.types[0].fields.find((f) => f.key === 'm').kind, 'text');
  const long = planOf(group([{ key: 'm', name: 'm', label: 'M', type: 'radio', choices: { a: 'x'.repeat(41) } }]), [{ type: 'thing', count: 1 }]);
  assert.equal(long.types[0].fields.find((f) => f.key === 'm').kind, 'text');
});

test('the limits: groups, fields with those nested, nesting, location rules', () => {
  const g = (i, fields, location = [[{ param: 'post_type', operator: '==', value: 'thing' }]]) => ({ key: `g${i}`, title: `G${i}`, fields, location });
  const text = (k) => ({ key: k, name: k, label: k, type: 'text' });
  const many = planOf({ version: 1, groups: Array.from({ length: LIMITS.groups + 5 }, (_, i) => g(i, [text(`f${i}`)])) }, [{ type: 'thing', count: 1 }]);
  assert.ok(many.report.some((r) => r.code === 'acf-unread' && /残りの 5 個/.test(r.text)));
  // A group of 501 fields, counted with those in layouts (an object) and a repeater: not read.
  const layouts = Object.fromEntries(Array.from({ length: 5 }, (_, i) => [`l${i}`, { sub_fields: Array.from({ length: 100 }, (__, j) => text(`l${i}_${j}`)) }]));
  const big = readGroups({ groups: [g(0, [{ key: 'fc', name: 'fc', label: 'FC', type: 'flexible_content', layouts }]), g(1, [{ key: 'r', name: 'r', label: 'R', type: 'repeater', sub_fields: Array.from({ length: 500 }, (_, j) => text(`r${j}`)) }])] });
  assert.deepEqual(big.groups.map((x) => x.key), [], 'both too large');
  assert.equal(big.report.filter((r) => /500 個を超える/.test(r.text)).length, 2);
  // Groups in groups, 20 deep: not read.
  let deep = text('leaf');
  for (let i = 0; i < 20; i++) deep = { key: `n${i}`, name: `n${i}`, label: `N${i}`, type: 'group', sub_fields: [deep] };
  const nested = readGroups({ groups: [g(0, [deep])] });
  assert.deepEqual(nested.groups, []);
  assert.match(nested.report[0].text, /入れ子が深すぎる/);
  // Location: not a list; too many rules (read up to the limit).
  assert.ok(planOf({ groups: [g(0, [text('a')], 'post_type==thing')] }, []).report.some((r) => r.code === 'acf-location'));
  const rules = Array.from({ length: LIMITS.or + 1 }, () => [{ param: 'post_type', operator: '==', value: 'thing' }]);
  assert.ok(readGroups({ groups: [g(0, [text('a')], rules)] }).report.some((r) => r.code === 'acf-location'));
  // Not acf.json at all.
  for (const junk of [null, 'x', [], { groups: 'x' }, { groups: [null, 1, 'x'] }]) assert.doesNotThrow(() => planOf(junk, junk), JSON.stringify(junk));
  assert.doesNotThrow(() => planOf(acf, [[null, { type: 1 }, { type: 'x'.repeat(201) }, { type: 'ok', count: -1, metaKeys: 'x', taxonomies: [null, { taxonomy: '' }], fields: [] }]]));
});

test('the summaries of several WXR files as one', () => {
  const product = summary.find((s) => s.type === 'product');
  assert.equal(product.count, 15);
  assert.equal(product.bodies, 10);
  assert.deepEqual(product.fields.field_prod_catch, { longest: 120, notInt: 15 });
  assert.deepEqual(product.metaKeys.slice(0, 4), ['catch', '_catch', 'price', '_price']);
  assert.equal(new Set(product.metaKeys).size, product.metaKeys.length);
  const two = mergeSummaries([[{ type: 't', count: 1, taxonomies: [{ taxonomy: 'c', terms: ['a'], most: 1 }] }], [{ type: 't', count: 2, taxonomies: [{ taxonomy: 'c', terms: ['b', 'a'], most: 2 }] }]]);
  assert.deepEqual(two[0].taxonomies[0], { taxonomy: 'c', label: '', terms: ['a', 'b'], most: 2, more: false });
  assert.deepEqual(two[0].count, 3);
  assert.equal(two[0].bodies, null, 'not known in either');
});

test('HTML as words in time that grows with its length', () => {
  // What it makes of HTML is held by values.json (its "html:" cases), which the server's port runs too.
  assert.equal(htmlToText('<div>a</div><div>b</div>'), 'a\n\nb');
  assert.equal(htmlToText(null), '');
  for (const evil of ['<'.repeat(200000), '<a'.repeat(100000), '<!--'.repeat(50000), '<script>'.repeat(30000), '&#'.repeat(100000)]) {
    const start = performance.now();
    htmlToText(evil);
    assert.ok(performance.now() - start < 1000, `${evil.slice(0, 10)}… took too long`);
  }
});

// ------------------------------------------------------------ the report's words

test('the report: every line in the screens\' words (wording.md), ending with 。', () => {
  const saved = declarationOf(planOf(acf, summary));
  const nineteen = { version: 1, types: Array.from({ length: 19 }, (_, i) => ({ id: `t${i}`, label: `T${i}`, title: 'n', fields: [{ name: 'n', label: 'N', type: 'text' }] })) };
  const other = { version: 1, types: [{ id: 'product', label: '別の商品', title: 'name', fields: [{ name: 'name', label: '名前', type: 'text' }] }] };
  const plans = [
    planOf(acf, summary), planOf(acf, summary, { choices: { types: { shop: true } } }), planOf(p0, [{ type: 'post', count: 1 }]),
    planOf({ version: 1, groups: Array.from({ length: 205 }, (_, i) => ({ key: `g${i}`, title: `G${i}`, fields: [], location: [] })) }, []),
    planOf(acf, summary, { existing: saved }), planOf(acf, summary, { existing: nineteen, choices: { types: { shop: true } } }), planOf(acf, summary, { existing: other }),
    planOf(acf, [{ type: 'post', count: 1 }]),
  ];
  const lines = [...plans.flatMap((p) => p.report), ...Object.values(NOTE_WORDS).map((text) => ({ code: 'acf-note', level: 'info', text }))];
  const codes = new Set();
  for (const r of lines) {
    codes.add(r.code);
    assert.match(r.code, /^acf-[a-z-]+$/);
    assert.ok(['warn', 'info'].includes(r.level), r.code);
    assert.ok(r.text.endsWith('。'), r.text);
    for (const old of ['足す', '足し', '外す', '外し', '下見', '取り込', '書き出', '名札', '確かめ', '断ら', '題名', '中身', '見せ方', '打っ']) assert.ok(!r.text.includes(old), `${old}: ${r.text}`);
    assert.ok(!/[ぁ-んァ-ヶ一-龠][A-Za-z]/.test(r.text.replace(/「[^」]*」|（[^）]*）/g, '')), `a space between Japanese and Latin letters: ${r.text}`);
  }
  for (const code of [
    'acf-elsewhere', 'acf-location', 'acf-inactive', 'acf-not-candidate', 'acf-personal-name', 'acf-personal-field', 'acf-kind', 'acf-dropped', 'acf-email', 'acf-condition',
    'acf-image', 'acf-cut', 'acf-too-many', 'acf-table', 'acf-unread', 'acf-kept', 'acf-same-id', 'acf-types-limit', 'acf-no-items',
  ]) {
    assert.ok(codes.has(code), code);
  }
});

// ------------------------------------------------------------ across the export's files (classic-theme-import.md §3.12, 3 and 4)

test('a reference to a post of another of the export\'s files: said as such, not as missing', () => {
  const spec = { label: '関連の記事', kind: 'text', how: 'post', from: 'acf', key: 'field_x', meta: 'rel', max: 500 };
  const ctx = { posts: {}, elsewhere: { 11: 'post', 99: 'product' } };
  assert.deepEqual(convertValue(spec, '11', ctx), { value: '', notes: [{ code: 'elsewhere' }] });
  // Not in the export at all: missing, as before.
  assert.deepEqual(convertValue(spec, '12', ctx), { value: '', notes: [{ code: 'missing' }] });
  // A reference to a data type's thing of another file, and a list of posts: one here, one elsewhere, one nowhere.
  assert.deepEqual(convertValue({ ...spec, kind: 'ref', to: 'product', target: 'product' }, '99', ctx), { value: '', notes: [{ code: 'elsewhere' }] });
  const many = convertValue({ ...spec, how: 'posts' }, ['11', '13', '12'], { posts: { 13: { title: 'ここの記事', type: 'post' } }, elsewhere: { 11: 'post' } });
  assert.equal(many.value, 'ここの記事');
  assert.deepEqual(many.notes.map((n) => n.code).sort(), ['elsewhere', 'missing']);
  assert.ok(NOTE_WORDS.elsewhere.includes('別の WordPress のエクスポートファイル'), NOTE_WORDS.elsewhere);
});

test('a page link to the old site: where the import put it, else said', () => {
  const spec = { label: '一覧へのリンク', kind: 'text', how: 'post', from: 'acf', key: 'field_y', meta: 'pl', max: 500 };
  // The import's own: a new address, false for an address of the old site where nothing is, null for another site.
  const linkTo = (u) => (u === 'https://old.example.com/product/' ? '/product/' : u.startsWith('https://old.example.com/') ? false : null);
  assert.deepEqual(convertValue(spec, 'https://old.example.com/product/', { linkTo }), { value: '/product/', notes: [] });
  assert.deepEqual(convertValue(spec, 'https://old.example.com/gone/', { linkTo }), { value: 'https://old.example.com/gone/', notes: [{ code: 'old-address' }] });
  assert.deepEqual(convertValue(spec, 'https://other.example.org/x', { linkTo }), { value: 'https://other.example.org/x', notes: [] });
  // Without the import's own (the screen's check), as before.
  assert.deepEqual(convertValue(spec, 'https://old.example.com/product/'), { value: 'https://old.example.com/product/', notes: [] });
  assert.ok(NOTE_WORDS['old-address'].includes('旧サイトのアドレス'), NOTE_WORDS['old-address']);
});
