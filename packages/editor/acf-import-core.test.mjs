// Tests of ACF on the screen of the migration plugin's zip (acf-import-core.mjs, wp-plugin-data.md D3c):
// the summaries taken together, what the screen chose in the plan, the second check's "acf", the
// declaration saved before the WXR files (in that order, with the hash read again), the "acf" each
// file goes with, and the reports taken together for the result.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { declarationOf, importData } from './acf-core.mjs';
import {
  acfBytes, acfData, acfEmpty, acfOf, acfPlan, acfReports, acfSource, acfSummary, archiveWords, chooseField, chooseKind, chooseTable, chooseType, dataMade, entryNotes, entryWords,
  factWords, fieldRows, fileWants, limitLines, markLines, movesWords, nameWords, newChoices, otherLines, probeData, savedWhy, saveTypes, sectionName, summariesOf, tableRows, typeLines, typesThere,
  typesToSave, withoutDataTypes, withoutNew,
} from './acf-import-core.mjs';
import { tooLargeOf, wxrBody, wxrSends } from './classic-import-core.mjs';
import { imageRows, KIND_LABELS } from './import-core.mjs';

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const GROUPS = JSON.parse(read('../source/fixtures/acf/groups.json'));
const SUMMARY = JSON.parse(read('../source/fixtures/acf/summary.json'));
const SHARED = JSON.parse(read('../source/fixtures/acf/import.json'));
// Each WXR file's check as the server answers it with an empty "acf": its summary (§9.11 の 2).
const REPORTS = SUMMARY.map((list) => ({ counts: { create: 1 }, acf: { summary: list, types: [], entries: [], counts: {} } }));
const SITE = { ok: true, existing: null, hash: null, plugins: [] };
const TURNS = /[\u{0080}-\u{009F}\u{061C}\u{200B}-\u{200F}\u{202A}-\u{202E}\u{2066}-\u{2069}\u{2028}\u{2029}\u{FEFF}]/u;

test('the summaries of the files taken together; the plan as at first: those marked not chosen', () => {
  const summaries = summariesOf(REPORTS);
  assert.equal(summaries.find((s) => s.type === 'product').count, 15, 'product: 12 in the first file, 3 in the second');
  assert.deepEqual(summariesOf([{}, { acf: { summary: 'x' } }, null]), []);
  const plan = acfPlan(GROUPS, summaries, SITE, newChoices());
  assert.deepEqual(plan.candidates.map((c) => [c.type, c.selected]), [['product', true], ['shop_order', false], ['shop', false], ['event', true], ['staff', true], ['flamingo_inbound', false]]);
  assert.deepEqual(plan.types.map((t) => [t.cpt, t.use]), [['product', true], ['event', true], ['staff', true]]);
  assert.equal(acfSummary(plan, SITE, GROUPS), 'カスタムフィールド（ACF）：フィールドグループ 11 個。データの種類を 3 個作成（product 15 件・イベント 5 件・スタッフ 4 件）。記事の表に 4 項目。固定ページの表に 4 項目。');
  assert.equal(acfOf({ plugins: { acf: GROUPS } }), GROUPS);
  assert.equal(acfOf({ plugins: {} }), null);
});

test('the post types the export says are registered (site.json postTypes, wp-plugin-data.md §10.1): their names and lists', () => {
  const postTypes = [
    { name: 'product', label: '商品', hasArchive: true, archive: '/products/' },
    // Its summary has a label of its own: kept.
    { name: 'staff', label: 'スタッフ（登録）', hasArchive: false, archive: null },
    // Plain permalinks (?post_type=event): the list's address is not a path; ACF's own post type says it.
    { name: 'event', label: '催し', hasArchive: true, archive: null },
    // A Japanese slug, as the plugin writes it (percent-encoded).
    { name: 'shop', label: '店舗', hasArchive: true, archive: '/%E5%BA%97%E8%88%97/' },
    { name: 'not-in-wxr', label: '無い', hasArchive: true, archive: '/none/' },
    'product', null,
  ];
  const summaries = summariesOf(REPORTS, postTypes);
  const of = (type) => summaries.find((s) => s.type === type);
  assert.deepEqual([of('product').label, of('product').archive], ['商品', '/products/']);
  assert.deepEqual([of('staff').label, of('staff').archive], ['スタッフ', false]);
  assert.deepEqual([of('event').label, of('event').archive], ['催し', null]);
  assert.deepEqual([of('shop').label, of('shop').archive], ['店舗', '/%E5%BA%97%E8%88%97/']);
  assert.equal(of('not-in-wxr'), undefined, 'a type the WXR files do not have is not made a summary');
  assert.equal(of('product').count, 15, 'the rest of the summary as it was');
  const plan = acfPlan(GROUPS, summaries, SITE, newChoices());
  const typeOf = (cpt) => plan.types.find((t) => t.cpt === cpt);
  assert.deepEqual(typeOf('product').archive, { path: '/products/', known: true }, 'the registered list, known');
  assert.equal(typeOf('staff').archive, null, 'no list: none made');
  assert.deepEqual(typeOf('event').archive, { path: '/events/', known: true }, 'ACF\'s own post type\'s list');
  assert.equal(typeOf('product').label, '商品');
  assert.equal(plan.candidates.find((c) => c.type === 'shop').label, '店舗');
  // Without them (an export of an older plugin, or the post types not read): as before.
  const before = acfPlan(GROUPS, summariesOf(REPORTS), SITE, newChoices());
  assert.deepEqual(before.types.find((t) => t.cpt === 'product').archive, { path: '/product/', known: false });
  assert.deepEqual(before.types.find((t) => t.cpt === 'staff').archive, { path: '/staff/', known: false });
  assert.deepEqual(summariesOf(REPORTS, 'x'), summariesOf(REPORTS));
  // The core reads the summary again: a path it would not take is not a path; false stays false.
  const odd = summariesOf(REPORTS, [{ name: 'product', label: '', hasArchive: true, archive: '/<b>/' }]);
  assert.equal(acfPlan(GROUPS, odd, SITE, newChoices()).types.find((t) => t.cpt === 'product').archive.known, false);
});

test('a list\'s address the server could not make a page of is not sent: none made, said with the address (the review of #207)', () => {
  const planOfPath = (archive) => {
    const plan = acfPlan(GROUPS, summariesOf(REPORTS, [{ name: 'product', label: '商品', hasArchive: true, archive }]), SITE, newChoices());
    return { archive: plan.types.find((t) => t.cpt === 'product').archive, lines: typeLines(plan, 'product') };
  };
  // Decoded as the server decodes it (ImportData::listPath): each segment, lower case, "_" as "-", of
  // [a-z0-9-] (starting with a letter or digit), 1 to 4 segments.
  for (const archive of ['/%2e%2e/x/', '/x/%2E%2E/', '/%2F/', '/..%2F/', '/x%00/', '/.htaccess/', '/x/.../', '/%E5%95%86%E5%93%81/', '/products/%E5%95%86%E5%93%81/', '/a/b/c/d/e/', '/v1.2/', '/%E3%81/', '/-/']) {
    const { archive: made, lines } = planOfPath(archive);
    assert.equal(made, null, `${archive}: no list's page`);
    assert.ok(lines.some((l) => l.includes(`（${archive}）`) && /一覧のページは作成しません。$/.test(l)), `${archive}: said with the address: ${JSON.stringify(lines)}`);
  }
  for (const archive of ['/product/', '/shop/items/', '/Product_List/', '/a/b/c/d/']) {
    const { archive: made, lines } = planOfPath(archive);
    assert.deepEqual(made, { path: archive, known: true }, archive);
    assert.ok(!lines.some((l) => l.includes('一覧のページは作成しません')), archive);
  }
  // The guessed one ("/<post type>/") is read the same way, and kept when it is of a page's form.
  assert.deepEqual(acfPlan(GROUPS, summariesOf(REPORTS), SITE, newChoices()).types.find((t) => t.cpt === 'product').archive, { path: '/product/', known: false });
});

test('what the screen chooses goes into the plan (planOf\'s choices); a post type named __proto__ is a key like any other', () => {
  const summaries = summariesOf(REPORTS);
  let c = newChoices();
  c = chooseType(c, 'shop', true);
  c = chooseType(c, 'staff', false);
  c = chooseField(c, 'product', 'field_prod_catch', false);
  c = chooseKind(c, 'product', 'field_prod_catch', 'longtext');
  c = chooseKind(c, 'product', 'field_prod_price', 'url');
  c = chooseTable(c, 'post', 'field_post_mail', true);
  c = chooseTable(c, 'page', 'field_post_sub', false);
  const plan = acfPlan(GROUPS, summaries, SITE, c);
  assert.deepEqual(plan.types.map((t) => t.cpt), ['product', 'shop', 'event']);
  const product = plan.types[0];
  assert.equal(product.fields.find((f) => f.key === 'field_prod_catch').use, false);
  assert.equal(product.fields.find((f) => f.key === 'field_prod_catch').kind, 'longtext');
  assert.equal(product.fields.find((f) => f.key === 'field_prod_price').kind, 'int', 'a kind not among its alternatives is not taken');
  assert.equal(plan.posts.post.fields.find((f) => f.key === 'field_post_mail').use, true);
  assert.equal(plan.posts.page.fields.find((f) => f.key === 'field_post_sub').use, false);
  // Each choice a new object: the one before kept.
  const before = newChoices();
  const after = chooseType(before, 'product', false);
  assert.equal(Object.keys(before.types).length, 0);
  assert.equal(after.types.product, false);
  const proto = chooseField(chooseType(newChoices(), '__proto__', true), '__proto__', '__proto__', false);
  assert.equal(Object.hasOwn(proto.types, '__proto__'), true);
  assert.equal(Object.hasOwn(proto.fields.__proto__, '__proto__'), true);
  assert.equal({}.polluted, undefined);
  // The shared example (import.json): shop chosen, as acf-core.test.mjs makes it.
  const shop = acfPlan(GROUPS, summaries, SITE, chooseType(newChoices(), 'shop', true));
  assert.deepEqual(acfData(shop), SHARED.acf);
  assert.deepEqual(declarationOf(shop, null), SHARED.declaration);
});

test('a site that cannot have data types: none chosen, the tables only; typesThere', () => {
  const summaries = summariesOf(REPORTS);
  const site = typesThere({ ok: false, reason: 'not-a-site', message: 'データの種類は、サイト名を設定したサイトでだけ使えます' });
  assert.deepEqual([site.ok, site.notASite], [false, true]);
  const plan = acfPlan(GROUPS, summaries, site, chooseType(newChoices(), 'product', true));
  assert.equal(plan.types.length, 0);
  assert.ok(plan.posts.post.fields.some((f) => f.use));
  assert.equal(acfData(plan).types.length, 0);
  assert.equal(typesToSave(plan, site).body, null);
  assert.match(typesThere({ ok: true, types: null, hash: null, problem: 'types.json: x' }).why, /types\.json/);
  assert.deepEqual(typesThere({ ok: true, types: { version: 1, types: [] }, hash: 'a'.repeat(64), pluginTypes: [{ id: 'ev' }, { id: 1 }] }), { ok: true, existing: { version: 1, types: [] }, hash: 'a'.repeat(64), plugins: ['ev'] });
  assert.equal(typesThere({ ok: false, reason: 'forbidden' }).ok, false);
});

test('the second check asks of every candidate (marked too); only the files that have anything for it', () => {
  const summaries = summariesOf(REPORTS);
  const probe = probeData(GROUPS, summaries, SITE, newChoices());
  assert.deepEqual(probe.types.map((t) => t.cpt), ['product', 'shop_order', 'shop', 'event', 'staff', 'flamingo_inbound']);
  // Where the site cannot have types, still asked (the server says why, in its words: a blog alone).
  assert.equal(probeData(GROUPS, summaries, { ok: false, notASite: true, why: 'x' }, newChoices()).types.length, 6);
  assert.equal(fileWants(SUMMARY[0], probe), true);
  assert.equal(fileWants([{ type: 'attachment', count: 3 }], probe), false);
  assert.equal(fileWants([{ type: 'post', count: 1 }], { types: [], posts: [{}], pages: [] }), true);
  assert.equal(fileWants([{ type: 'post', count: 0 }], { types: [], posts: [{}], pages: [] }), false);
  assert.equal(fileWants(SUMMARY[0], null), false);
  // Nothing to ask: no candidate, no group on the posts or pages.
  assert.equal(probeData({ groups: [] }, [{ type: 'post', count: 1 }], SITE, newChoices()), null);
});

test('the declaration saved before the WXR files: read again, a dry run, then with the hash just read', async () => {
  const summaries = summariesOf(REPORTS);
  const state = { acf: GROUPS, summaries, site: SITE, choices: newChoices() };
  const calls = [];
  const fake = (answers) => async (path, body) => {
    calls.push([path, body === undefined ? 'GET' : body.dryRun === true ? 'dry' : 'save', body?.expectedHash]);
    return answers.shift();
  };
  const fresh = { ok: true, types: { version: 1, types: [] }, hash: 'b'.repeat(64), pluginTypes: [] };
  let done = await saveTypes(state, fake([fresh, { ok: true, affected: [] }, { ok: true, hash: 'c'.repeat(64) }]));
  assert.deepEqual(calls, [['/types', 'GET', undefined], ['/types', 'dry', 'b'.repeat(64)], ['/types', 'save', 'b'.repeat(64)]]);
  assert.deepEqual(done.added, ['product', 'イベント', 'スタッフ']);
  assert.equal(done.why, '');
  assert.deepEqual(done.data.types.map((t) => t.cpt), ['product', 'event', 'staff']);
  // Another admin's save meanwhile: 409, the new types not sent (their items would not be made), the tables are.
  calls.length = 0;
  done = await saveTypes(state, fake([fresh, { ok: true }, { ok: false, reason: 'types-changed', message: 'データの種類がほかの人によって変更されました。' }]));
  assert.equal(done.why, 'データの種類がほかの人によって変更されました。');
  assert.deepEqual(done.data.types, []);
  assert.ok(done.data.posts.length > 0);
  done = await saveTypes(state, fake([fresh, { ok: false, reason: 'types-invalid', message: '項目が多すぎます' }]));
  assert.deepEqual([done.why, done.data.types.length], ['項目が多すぎます', 0]);
  // The types could not be read again: nothing saved.
  calls.length = 0;
  done = await saveTypes(state, fake([{ ok: false, reason: 'not-a-site' }]));
  assert.equal(calls.length, 1);
  assert.match(done.why, /データの種類を作成できません/);
  // The types made before (kept): nothing new, nothing posted; their items made all the same.
  const made = declarationOf(acfPlan(GROUPS, summaries, SITE, newChoices()), null);
  calls.length = 0;
  done = await saveTypes(state, fake([{ ok: true, types: made, hash: 'd'.repeat(64), pluginTypes: [] }]));
  assert.deepEqual(calls.map((x) => x[1]), ['GET']);
  assert.deepEqual([done.added, done.why], [[], '']);
  assert.ok(done.data.types.every((t) => t.isNew === false) && done.data.types.length === 3);
  // A site that could not have types at the check: not asked again.
  calls.length = 0;
  done = await saveTypes({ ...state, site: { ok: false, why: 'x' } }, fake([]));
  assert.deepEqual([calls.length, done.data.types.length], [0, 0]);
});

test('low-1: a first declaration that closes pages of data- ids is saved only when the check said them and the admin chose to go on', async () => {
  const summaries = summariesOf(REPORTS);
  const state = { acf: GROUPS, summaries, site: SITE, choices: newChoices() };
  const fresh = { ok: true, types: null, hash: null, pluginTypes: [] };
  const dp = { count: 1, pages: [{ id: 'data-old', title: '前からあるページ' }] };
  const calls = [];
  const fake = (answers) => async (path, body) => {
    calls.push(body === undefined ? 'GET' : body.dryRun === true ? 'dry' : 'save');
    return answers.shift();
  };
  // The second check failed (nothing said at the check): the dry run names the pages; not saved, said why.
  let done = await saveTypes({ ...state, facts: null }, fake([fresh, { ok: true, affected: [], dataPages: dp }]));
  assert.deepEqual(calls, ['GET', 'dry']);
  assert.deepEqual([done.added, done.data.types], [[], []]);
  assert.match(done.why, /data-/);
  assert.deepEqual(done.dataPages, dp);
  assert.ok(done.data.posts.length > 0, 'the tables made all the same');
  // Said at the check, the admin not choosing to go on: not saved.
  calls.length = 0;
  done = await saveTypes({ ...state, facts: { types: new Map(), dataPages: dp }, closeOk: false }, fake([fresh, { ok: true, dataPages: dp }]));
  assert.deepEqual([calls, done.added], [['GET', 'dry'], []]);
  // Chosen to go on: saved.
  calls.length = 0;
  done = await saveTypes({ ...state, facts: { types: new Map(), dataPages: dp }, closeOk: true }, fake([fresh, { ok: true, dataPages: dp }, { ok: true }]));
  assert.deepEqual([calls, done.why], [['GET', 'dry', 'save'], '']);
  // More pages than were said (one made since): not saved.
  calls.length = 0;
  done = await saveTypes({ ...state, facts: { types: new Map(), dataPages: dp }, closeOk: true }, fake([fresh, { ok: true, dataPages: { count: 2, pages: [...dp.pages, { id: 'data-new', title: '' }] } }]));
  assert.deepEqual([calls, done.added], [['GET', 'dry'], []]);
  assert.equal(done.dataPages.count, 2);
  // None closed (a declaration there, or no such page): as before.
  calls.length = 0;
  done = await saveTypes({ ...state, facts: null }, fake([fresh, { ok: true, affected: [] }, { ok: true }]));
  assert.deepEqual(calls, ['GET', 'dry', 'save']);
});

test('without the new types: those kept and the tables stay; nothing left is null', () => {
  const data = { v: 1, types: [{ cpt: 'a', isNew: true }, { cpt: 'b', isNew: false }], posts: [], pages: [] };
  assert.deepEqual(withoutNew(data).types, [{ cpt: 'b', isNew: false }]);
  assert.equal(withoutNew({ v: 1, types: [{ isNew: true }], posts: [], pages: [] }), null);
  assert.equal(withoutNew(null), null);
  assert.equal(acfData({ types: [], posts: { post: { fields: [] }, page: { fields: [] } } }), null);
});

test('an export whose acf.json the check refused: no section, as before; the plugins\' lines say why (the review of #215, low 1)', () => {
  const postTypes = [{ name: 'product', label: '商品', hasArchive: false, archive: null }];
  const why = 'plugins/acf.json の内容が正しくありません（詳細: groups[0].key）。';
  // Were it planned without ACF, its types would be made of no field, and its ACF values lost when the right export comes.
  assert.equal(acfSource({ plugins: { acf: null }, refused: [{ name: 'plugins/acf.json', code: 'content', why }], site: { postTypes } }), null);
  // Another file refused: the post types offered still.
  assert.notEqual(acfSource({ plugins: { acf: null }, refused: [{ name: 'plugins/cf7.json', code: 'content', why: 'x' }], site: { postTypes } }), null);
});

test('a type whose meta keys were cut in the summary is not chosen at first, and said why (the review of #215, low 2)', () => {
  const postTypes = [{ name: 'voice', label: 'お客様の声', hasArchive: false, archive: null }, { name: 'news', label: 'お知らせ', hasArchive: false, archive: null }];
  const sum = (extra) => [
    { type: 'voice', count: 3, label: '', bodies: 3, images: 0, metaKeys: [], taxonomies: [], fields: {}, ...extra },
    { type: 'news', count: 2, label: '', bodies: 2, images: 0, metaKeys: ['_edit_last'], taxonomies: [], fields: {} },
  ];
  const { acf } = acfSource({ plugins: {}, site: { postTypes } });
  const cut = summariesOf([{ acf: { summary: sum({ metaKeysCut: true }) } }], postTypes, true);
  const plan = acfPlan(acf, cut, SITE, newChoices());
  const voice = plan.candidates.find((c) => c.type === 'voice');
  assert.equal(voice.selected, false, 'its keys of people\'s details may be among those cut');
  assert.deepEqual(voice.marks.map((m) => m.code), ['personal-unchecked']);
  assert.equal(markLines(voice)[0], '「お客様の声」は、項目が多いため、個人情報を含むかを確認できませんでした。既定では選んでいません。個人情報を含まないことを確認してから選んでください。');
  assert.ok(plan.report.some((r) => r.code === 'acf-personal-unchecked' && r.type === 'voice' && r.level === 'warn'));
  assert.equal(plan.candidates.find((c) => c.type === 'news').selected, true, 'a type kept whole: as before');
  assert.equal(acfPlan(acf, summariesOf([{ acf: { summary: sum({}) } }], postTypes, true), SITE, newChoices()).candidates.find((c) => c.type === 'voice').selected, true, 'not cut: chosen');
  assert.equal(acfPlan(acf, cut, SITE, chooseType(newChoices(), 'voice', true)).types.some((t) => t.cpt === 'voice' && t.use), true, 'chosen when the admin chooses it');
  // Cut in one file: cut for the files together. The files together past the core's 500 keys a type: cut too.
  assert.equal(summariesOf([{ acf: { summary: sum({}) } }, { acf: { summary: sum({ metaKeysCut: true }) } }], postTypes, true).find((s) => s.type === 'voice').metaKeysCut, true);
  const half = (h) => ({ acf: { summary: [{ type: 'voice', count: 1, label: '', bodies: 1, images: 0, metaKeys: Array.from({ length: 300 }, (_, i) => `k${h * 300 + i}`), taxonomies: [], fields: {} }] } });
  assert.equal(summariesOf([half(0), half(1)], postTypes, true)[0].metaKeysCut, true);
  assert.equal(summariesOf([half(0), half(0)], postTypes, true)[0].metaKeysCut, undefined, 'the same keys twice: not cut');
  // With ACF too: its fields are known, but not all its keys.
  const withAcf = acfPlan(GROUPS, [{ type: 'voice', count: 1, label: 'お客様の声', bodies: 1, images: 0, metaKeys: [], taxonomies: [], fields: {}, metaKeysCut: true }], SITE, newChoices());
  assert.equal(withAcf.candidates.find((c) => c.type === 'voice').selected, false);
  // A type already not chosen for its keys: one reason, not two.
  const both = acfPlan(acf, summariesOf([{ acf: { summary: sum({ metaKeys: ['email'], metaKeysCut: true }) } }], postTypes, true), SITE, newChoices());
  assert.deepEqual(both.candidates.find((c) => c.type === 'voice').marks.map((m) => m.code), ['personal-field']);
});

test('a site without ACF: its post types registered for the public offered as data types, chosen at first but those marked (wp-plugin-data.md §10.5)', () => {
  const postTypes = [
    { name: 'product', label: '商品', hasArchive: true, archive: '/products/' },
    { name: 'event', label: 'イベント', hasArchive: false, archive: null },
    { name: 'staff', label: 'スタッフ', hasArchive: true, archive: null },
    // Its posts carry mail and tel (personal-field): offered, not chosen.
    { name: 'shop', label: '店舗', hasArchive: true, archive: '/%E5%BA%97%E8%88%97/' },
    // Registered, but none in the WXR files: no candidate.
    { name: 'news', label: 'お知らせ', hasArchive: true, archive: '/news/' },
  ];
  // What the section plans with: acf.json when there is one; else, with post types registered, none of its own.
  const withAcf = acfSource({ plugins: { acf: GROUPS }, site: { postTypes } });
  assert.ok(withAcf.acf === GROUPS && withAcf.noAcf === false);
  const source = acfSource({ plugins: {}, site: { postTypes } });
  assert.deepEqual(source, { acf: { version: 1, plugin: '', groups: [], postTypes: [], taxonomies: [] }, noAcf: true });
  // A plain value of the section's state (the review of #215, information 1): a copy keeps it.
  for (const copy of [structuredClone(source), JSON.parse(JSON.stringify(source)), { ...source }]) assert.equal(copy.noAcf, true);
  const { acf } = source;
  for (const site of [undefined, {}, { postTypes: [] }, { postTypes: [{ name: '' }, 'product', null] }]) assert.equal(acfSource({ plugins: {}, site }), null, JSON.stringify(site));
  assert.equal(sectionName(true), '投稿タイプ');
  assert.equal(sectionName(false), 'カスタムフィールド（ACF）');

  // Only the registered ones are candidates: the orders, the inbox and the rest stay "other post types".
  const summaries = summariesOf(REPORTS, postTypes, true);
  assert.deepEqual(summaries.map((s) => s.type), ['product', 'shop', 'event', 'staff']);
  assert.deepEqual(summariesOf(REPORTS, null, true), [], 'no list of registered types: none');
  const plan = acfPlan(acf, summaries, SITE, newChoices());
  assert.deepEqual(plan.candidates.map((c) => [c.type, c.label, c.selected, c.acf]), [['product', '商品', true, false], ['shop', '店舗', false, false], ['event', 'イベント', true, false], ['staff', 'スタッフ', true, false]]);
  assert.ok(plan.report.some((r) => r.code === 'acf-personal-field' && r.type === 'shop'), 'why the shop is not chosen is said');
  assert.equal(plan.report.filter((r) => r.code === 'acf-not-candidate').length, 0);
  // Each made of its title, text, featured image and terms (no ACF field): the declaration of the core's form.
  const product = plan.types.find((t) => t.cpt === 'product');
  assert.deepEqual(product.fields.filter((f) => f.use).map((f) => [f.from, f.label]), [['title', 'タイトル'], ['body', '本文'], ['image', 'アイキャッチ画像'], ['tax', '商品カテゴリー']]);
  assert.deepEqual(product.archive, { path: '/products/', known: true });
  assert.equal(plan.types.find((t) => t.cpt === 'event').archive, null, 'no list');
  assert.deepEqual(plan.types.find((t) => t.cpt === 'staff').archive, { path: '/staff/', known: false }, 'a list of no path (plain permalinks): guessed');
  assert.deepEqual([plan.posts.post.fields, plan.posts.page.fields], [[], []], 'no table on the posts and pages');
  assert.equal(acfSummary(plan, SITE, acf, true), '投稿タイプ：データの種類を 3 個作成（商品 15 件・イベント 5 件・スタッフ 4 件）。');
  assert.equal(acfSummary(acfPlan(acf, [], SITE, newChoices()), SITE, acf, true), '投稿タイプ：作成するデータの種類はありません。');
  assert.equal(acfSummary(acfPlan(acf, [], SITE, newChoices()), { ok: false }, acf, true), '投稿タイプ：データの種類は作成しません。');
  // What each takes, as its posts have them (the review of #215, information 7).
  const moves = Object.fromEntries(plan.candidates.map((c) => [c.type, movesWords(summaries.find((s) => s.type === c.type))]));
  assert.deepEqual(moves, { product: 'タイトル・本文・アイキャッチ画像・分類', shop: 'タイトル', event: 'タイトル・本文・分類', staff: 'タイトル・本文・アイキャッチ画像' }, 'the shops\' posts of no text nor picture');
  for (const c of plan.candidates) {
    const made = plan.types.find((t) => t.cpt === c.type);
    if (made) assert.deepEqual(made.fields.filter((f) => f.use).map((f) => ({ title: 'タイトル', body: '本文', image: 'アイキャッチ画像', tax: '分類' })[f.from]).filter((w, i, all) => all.indexOf(w) === i).join('・'), moves[c.type], c.type);
  }
  assert.equal(movesWords({ bodies: 0, images: 0, taxonomies: [] }), 'タイトル');
  assert.equal(movesWords(undefined), 'タイトル・本文・アイキャッチ画像', 'not known: as the core makes them');
  // What is sent: the same "acf" as with ACF, its types only.
  const data = acfData(plan);
  assert.deepEqual(data.types.map((t) => t.cpt), ['product', 'event', 'staff']);
  assert.deepEqual([data.posts, data.pages], [[], []]);
  assert.notEqual(probeData(acf, summaries, SITE, newChoices()), null);
  // Chosen or not, as with ACF.
  assert.equal(acfPlan(acf, summaries, SITE, chooseType(newChoices(), 'shop', true)).types.some((t) => t.cpt === 'shop' && t.use), true);

  // More registered types than data types may be (20 with those declared): the rest said, by their check box.
  const many = Array.from({ length: 23 }, (_, i) => ({ type: `type${i}`, count: 1, label: '', bodies: 1, images: 0, metaKeys: [], taxonomies: [], fields: {} }));
  const manyPlan = acfPlan(acf, summariesOf([{ acf: { summary: many } }], many.map((s) => ({ name: s.type, label: `種類${s.type.slice(4)}`, hasArchive: false, archive: null })), true), SITE, newChoices());
  assert.equal(manyPlan.types.filter((t) => t.use).length, 20);
  assert.deepEqual(manyPlan.types.filter((t) => !t.use).map((t) => t.cpt), ['type20', 'type21', 'type22']);
  assert.ok(typeLines(manyPlan, 'type20').some((l) => l.includes('20 個まで')));
  // The names, labels and paths read as the export's (§10.1, §10.4): a path the server could not make a page of, said.
  const odd = acfPlan(acf, summariesOf(REPORTS, [{ name: 'product', label: '<b>商品</b>\u{202E}', hasArchive: true, archive: '/%2e%2e/x/' }], true), SITE, newChoices());
  assert.equal(odd.types[0].archive, null);
  assert.ok(typeLines(odd, 'product').some((l) => l.includes('（/%2e%2e/x/）')));
  assert.doesNotMatch(nameWords(odd.candidates[0].label), /\u{202E}/u);
});

test('the "acf" goes with every file, counted against the server\'s limit with it; the first check\'s is empty', () => {
  const files = new Map([['content/wxr-001.xml', new Uint8Array(100)], ['content/wxr-002.xml', new Uint8Array(10)]]);
  const checked = { wxr: [...files.keys()], files, links: null, plugins: {} };
  const data = importData(acfPlan(GROUPS, summariesOf(REPORTS), SITE, newChoices()));
  const bytes = acfBytes(data);
  assert.equal(bytes, new TextEncoder().encode(JSON.stringify(data)).length);
  assert.deepEqual(wxrSends(checked, 100 + bytes - 1, null, bytes).tooLarge, ['content/wxr-001.xml']);
  assert.deepEqual(wxrSends(checked, 100 + bytes, null, bytes).tooLarge, []);
  assert.deepEqual(tooLargeOf(wxrSends(checked, 1e9).items, 0, 60, 51), ['content/wxr-001.xml', 'content/wxr-002.xml']);
  const item = { name: 'content/wxr-001.xml', forms: null };
  assert.deepEqual(wxrBody('a.zip', item, 'QQ==', { links: null, yoast: null }, true, acfEmpty()).acf, { v: 1, types: [], posts: [], pages: [] });
  assert.equal('acf' in wxrBody('a.zip', item, 'QQ==', { links: null, yoast: null }, true), false, 'without ACF, the body as before');
  assert.deepEqual(wxrBody('a.zip', item, 'QQ==', { links: null, yoast: null }, false, data).acf, data);
});

test('the reports taken together: the counts by post type, why none (a blog alone), the pages of data- ids, 200 items', () => {
  const r1 = { acf: { types: [{ cpt: 'product', id: 'product', label: '商品', state: 'ok', create: 2, exists: 1, skip: 0, archive: { path: '/product/', state: 'create', id: 'product-index' } }], entries: Array.from({ length: 150 }, (_, i) => ({ wp: i, title: `t${i}`, action: 'create', notes: [] })), counts: { create: 2, exists: 1, tables: 1 }, dataPages: { count: 25, pages: Array.from({ length: 30 }, (_, i) => ({ id: `data-x-${i}`, title: `x${i}` })) } } };
  const r2 = { acf: { types: [{ cpt: 'product', id: 'product', label: '商品', state: 'refused', message: 'まだ保存されていません。', create: 0, exists: 0, skip: 3 }], entries: Array.from({ length: 60 }, (_, i) => ({ wp: 200 + i, action: 'skip' })), counts: { skip: 3, tables: 2 }, refused: { code: 'no-pages', message: 'ブログだけです。' } } };
  const all = acfReports([r1, null, { acf: 'x' }, r2]);
  const p = all.types.get('product');
  assert.deepEqual([p.create, p.exists, p.skip, p.state, p.message, p.archive.state], [2, 1, 3, 'refused', 'まだ保存されていません。', 'create']);
  assert.deepEqual([all.entries.length, all.entriesTrimmed], [200, true]);
  assert.deepEqual([all.counts.create, all.counts.exists, all.counts.skip, all.counts.tables], [2, 1, 3, 3]);
  assert.deepEqual(all.refused, { code: 'no-pages', message: 'ブログだけです。' });
  assert.deepEqual([all.dataPages.count, all.dataPages.pages.length], [25, 20]);
  assert.equal(acfReports([{ acf: { types: [{ cpt: '__proto__', create: 1 }] } }]).types.get('__proto__').create, 1);
  assert.equal(factWords(all.types.get('product')), 'まだ保存されていません。');
  assert.equal(factWords({ state: 'ok', create: 12, exists: 3, skip: 1 }), '12 件を下書きで作成・3 件はインポート済み・1 件は作成できません。');
  assert.equal(factWords({ state: 'ok', create: 0, exists: 0, skip: 0 }), '作成するデータはありません。');
  assert.equal(archiveWords({ path: '/product/', state: 'taken' }), '元の一覧のアドレス（/product/）にはページがあるため、一覧のページは作成しません。');
  assert.equal(archiveWords({ path: '/product/', state: 'create' }, true), '元の一覧のアドレス（/product/）に、データの一覧のページを下書きで作成しました。');
  assert.equal(archiveWords({ state: 'constructor' }), '');
});

test('the data the posts and pages\' import makes; the post types made data are not "other post types"', () => {
  const plan = acfPlan(GROUPS, summariesOf(REPORTS), SITE, newChoices());
  assert.deepEqual(dataMade(plan, null), { count: 24, labels: ['product', 'イベント', 'スタッフ'] });
  const facts = { types: new Map([['product', { state: 'ok', create: 2 }], ['event', { state: 'refused', create: 0 }]]) };
  assert.equal(dataMade(plan, facts).count, 2 + 0 + 4);
  const report = { counts: {}, others: { types: [{ type: 'product', count: 12 }, { type: 'shop', count: 3 }] } };
  assert.deepEqual(withoutDataTypes(report, new Set(['product'])).others.types, [{ type: 'shop', count: 3 }]);
  assert.equal(withoutDataTypes(report, new Set()), report);
});

test('every line of the report is said once: by a candidate, a field, the top or the rest', () => {
  let c = newChoices();
  for (const t of ['product', 'shop', 'event']) c = chooseType(c, t, true);
  const plan = acfPlan(GROUPS, summariesOf(REPORTS), SITE, c);
  const said = [
    ...plan.candidates.flatMap((x) => typeLines(plan, x.type)),
    ...plan.types.flatMap((t) => fieldRows(t, plan.report).flatMap((r) => r.notes)),
    ...['post', 'page'].flatMap((d) => tableRows(plan.posts[d], plan.report).flatMap((r) => r.notes)),
    ...limitLines(plan),
    ...otherLines(plan).map((r) => r.text),
  ];
  const all = plan.report.filter((r) => !/^acf-(personal-|kept$)/.test(r.code)).map((r) => r.text);
  for (const t of all) assert.ok(said.includes(t), t);
  assert.ok(typeLines(plan, 'product').some((l) => /30 個を超える/.test(l)), 'past 30 fields: said by the product\'s check box');
  const rows = fieldRows(plan.types[0], plan.report);
  assert.deepEqual([rows[0].key, rows[0].locked], ['title', true]);
  assert.deepEqual(rows.find((r) => r.key === 'field_prod_catch').kinds, ['text', 'longtext']);
  assert.deepEqual(rows.find((r) => r.key === 'field_prod_notes').kinds, ['longtext'], 'one kind only: no choice');
  const warn = otherLines(plan);
  assert.ok(warn.findIndex((r) => r.level !== 'warn') === -1 || warn.slice(warn.findIndex((r) => r.level !== 'warn')).every((r) => r.level !== 'warn'), 'warn first');
  assert.ok(tableRows(plan.posts.post, plan.report).find((r) => r.key === 'field_post_hero').picture);
});

test('names read keep nothing that turns or hides the words, nor the screens\' brackets (plainLabel)', () => {
  const hostile = structuredClone(GROUPS);
  hostile.groups[0].title = '\u{202E}商品の項目」を承認「';
  hostile.groups[0].fields[0].label = 'キャッチ\u{200B}コピー\u{2066}';
  hostile.groups[0].fields[0].instructions = '\u{202E}説明';
  hostile.postTypes[0].labels.name = '\u{2067}イベント\u{FEFF}';
  const plan = acfPlan(hostile, summariesOf(REPORTS), SITE, newChoices());
  const product = plan.types.find((t) => t.cpt === 'product');
  const words = [
    ...plan.candidates.flatMap((x) => [x.label, ...x.groups]), ...plan.types.flatMap((t) => [t.label, ...t.fields.flatMap((f) => [f.label, f.hint ?? ''])]),
    ...plan.report.map((r) => r.text), ...declarationOf(plan, null).types.flatMap((t) => [t.label, ...t.fields.flatMap((f) => [f.label, f.hint ?? ''])]),
  ];
  for (const w of words) assert.ok(!TURNS.test(w), JSON.stringify(w));
  assert.equal(plan.candidates.find((x) => x.type === 'product').groups.includes('商品の項目』を承認『'), true);
  assert.equal(product.fields.find((f) => f.key === 'field_prod_catch').label, 'キャッチコピー');
  assert.equal(plan.types.find((t) => t.cpt === 'event').label, 'イベント');
  // The server's words (an item's title, a field's name in its notes, a page's), as the screen says them.
  assert.equal(entryWords({ title: '\u{202E}靴「', action: 'skip', message: '\u{2066}作成できません。' }), '「靴『」：作成できません。');
  assert.deepEqual(entryNotes({ notes: [{ label: '価格\u{200F}', message: '整数ではないため、空にしました。' }, 'x'] }), ['項目「価格」：整数ではないため、空にしました。']);
  assert.equal(nameWords('\u{200B}'), '（名前なし）');
});

test('the section\'s words are the screens\' (wording.md): the core\'s sentences and the screen\'s strings', () => {
  const plan = acfPlan(GROUPS, summariesOf(REPORTS), SITE, newChoices());
  const sentences = [
    ...['create', 'exists', 'taken', 'invalid', 'too-big-file'].flatMap((state) => [archiveWords({ path: '/p/', state }), archiveWords({ path: '/p/', state }, true)]),
    factWords({ state: 'ok', create: 1, exists: 1, skip: 1 }), factWords({ state: 'ok', create: 0, exists: 0, skip: 0 }),
    typesThere({ ok: true, problem: 'x' }).why, typesThere({ ok: false, reason: 'not-a-site' }).why, typesThere({ ok: false }).why,
    savedWhy('データの種類がほかの人によって変更されました'), acfSummary(plan, SITE, GROUPS), acfSummary(acfPlan({ groups: [] }, [], SITE, newChoices()), SITE, { groups: [] }),
    entryWords({ title: 't', action: 'exists' }), entryWords({ title: 't', action: 'skip' }), ...entryNotes({ notes: [{ label: 'l', code: 'cut' }, { label: 'l', code: 'x' }] }),
    // A site without ACF (§10.5).
    ...(({ acf }) => [acfSummary(acfPlan(acf, summariesOf(REPORTS, [{ name: 'product', label: '商品', hasArchive: false, archive: null }], true), SITE, newChoices()), SITE, acf, true), acfSummary(acfPlan(acf, [], SITE, newChoices()), SITE, acf, true), acfSummary(acfPlan(acf, [], SITE, newChoices()), { ok: false }, acf, true)])(acfSource({ site: { postTypes: [{ name: 'product' }] } })),
    // The marks' words, the one of keys cut too (§10.6).
    markLines({ label: '声', marks: [{ code: 'personal-unchecked' }, { code: 'personal-name', word: 'order' }] }).join(''),
  ];
  // The screen's own strings (acf-import.mjs reads the session, so its words are read in the Japanese table: words/ja/acf.json, admin-english.md §28).
  const screen = Object.values(JSON.parse(read('./words/ja/acf.json'))).filter((s) => /[ぁ-んァ-ヶ一-龠]/u.test(s));
  assert.ok(screen.length > 20);
  for (const s of [...sentences, ...screen]) {
    for (const old of ['足す', '足し', '外す', '外し', '外せ', '下見', '取り込', '書き出', '書き直', '名札', '確かめ', '断ら', '題名', '中身', '打っ', '出ません', '出ます']) assert.ok(!s.includes(old), `${old}: ${s}`);
  }
  for (const s of sentences) assert.ok(s.endsWith('。'), s);
});

test('the posts\' tables: the notes the server says have labels; a picture of ACF\'s is listed by its field', () => {
  for (const k of ['acf-table', 'acf-value', 'acf-table-left', 'acf-lines']) assert.ok(Object.hasOwn(KIND_LABELS, k), k);
  const rows = imageRows({ items: [{ title: '記事', id: 'p', images: [{ url: 'https://old.example.com/a.jpg', alt: '', where: 'acf', near: 'ヒーロー画像' }, { url: 'b', alt: '', where: 'featured' }] }] });
  assert.deepEqual(rows.map((r) => r.where), ['カスタムフィールド「ヒーロー画像」', 'アイキャッチ']);
});
