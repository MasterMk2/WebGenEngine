// Tests for types-core.mjs: the shared cases in packages/server/fixtures/declarations.json (test.php
// runs them against Data::fromDeclaration), then what the page reads and says.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
  addField, addType, affectedWords, changed, dataPagesWords, declToSend, FIELD_NAME, fieldsFor, fieldWords, formOf, idFromName, KIND_WORDS, KINDS, LIMITS, OPERATIONS, otherLangs, pageAddress,
  labelsOf, listsLostWords, pageChoices, pagePathOf, placeOf, readRestoreLook, rulesLostWords, uncheckedWords, PLACES, pluginTargets, pointing, readAffected, readTypes, readTypesHistory, refusalWords, removeType, renameType, restoreClosing, restoredWords, restoreQuestion, restoreRefusal, sameDecl, setTypeKey, setWords, splitAffected, TYPE_ID,
  summaryWords, typeIdTyped, typesBody, typeWords, uniqueId, versionChanges, withAutoIds,
} from './types-core.mjs';

const fixture = JSON.parse(readFileSync(new URL('../server/fixtures/declarations.json', import.meta.url), 'utf8'));

test('a ref to a plugin\'s type (data.md §9.15): the plugins\' types offered, the one pointed to kept (said off) when its plugin is not on', () => {
  const read = { version: 1, types: [{ id: 'slot', label: 'タイムテーブル', title: 'time', fields: [{ name: 'time', label: '時刻', type: 'text' }, { name: 'event', label: '企画', type: 'ref', to: 'stall', plugin: 'stalls' }] }] };
  const on = formOf(read, [{ id: 'stall', label: '屋台', plugin: 'stalls' }, { id: 'ad', label: '広告', plugin: 'ads' }]);
  assert.deepEqual(pluginTargets(on, on.decl.types[0].fields[1]), [{ id: 'stall', plugin: 'stalls', label: '屋台', off: false }, { id: 'ad', plugin: 'ads', label: '広告', off: false }]);
  const off = formOf(read, []);
  assert.deepEqual(pluginTargets(off, off.decl.types[0].fields[1]), [{ id: 'stall', plugin: 'stalls', label: 'stall', off: true }]);
  // Another plugin's type of the same id is not the one pointed to: that one listed as off too.
  const other = formOf(read, [{ id: 'stall', label: '偽の屋台', plugin: 'fake' }]);
  assert.deepEqual(pluginTargets(other, other.decl.types[0].fields[1]).map((p) => [p.plugin, p.off]), [['fake', false], ['stalls', true]]);
  assert.deepEqual(pluginTargets(on, { type: 'text' }).length, 2, 'a field that is no ref: the plugins\' types alone');
  // Read and sent as it is, the plugin named; a ref of the file is no pointing to a plugin's type.
  assert.deepEqual(declToSend(off), read);
  assert.deepEqual(pointing(formOf({ version: 1, types: [read.types[0], { id: 'stall', label: '屋台', title: 'name', fields: [{ name: 'name', label: '名前', type: 'text' }] }] }), 1), []);
  // A new type never takes the id a ref names in a plugin, nor a plugin's.
  let made = addType(off);
  made = setTypeKey(made, 1, 'label', 'Stall');
  assert.equal(withAutoIds(made).decl.types[1].id, 'stall2');
  // The server's refusal at the plugin is said where what it points to is chosen.
  assert.deepEqual(placeOf('types[0].fields[1].plugin'), { type: 0, field: 1, part: 'to' });
});

test('declarations.json: the kinds, where each may be put, how many and how long, as Data.php has them', () => {
  assert.deepEqual(KINDS, fixture.kinds);
  assert.deepEqual(PLACES, fixture.places);
  assert.deepEqual(LIMITS, fixture.limits);
  assert.deepEqual(Object.keys(KIND_WORDS), KINDS, 'every kind in words');
});

test('declarations.json: the form of an id, as Data.php has it', () => {
  for (const [what, re] of [['type', TYPE_ID], ['field', FIELD_NAME]]) {
    for (const id of fixture.ids[what].ok) assert.ok(re.test(id), `${what} ${id}`);
    for (const id of fixture.ids[what].refused) assert.ok(!re.test(id), `${what} ${JSON.stringify(id)}`);
  }
});

for (const c of fixture.refused) {
  test(`declarations.json refused: ${c.name}: the key names its part of the form`, () => {
    assert.deepEqual(placeOf(c.key), c.place);
  });
}

for (const c of fixture.operations) {
  test(`declarations.json operations: ${c.name}`, () => {
    let form = formOf(c.before, c.plugins ?? []);
    for (const [op, ...args] of c.steps) form = OPERATIONS[op](form, ...args);
    assert.deepEqual(declToSend(form), c.after);
  });
}

test('the fields a place may take', () => {
  const t = fixture.operations[0].before.types[0];
  assert.deepEqual(fieldsFor(t, 'title').map((f) => f.name), ['name']);
  assert.deepEqual(fieldsFor(t, 'sort').map((f) => f.name), ['name', 'category', 'rank']);
  assert.deepEqual(fieldsFor(t, 'logo.url').map((f) => f.name), ['site']);
  assert.deepEqual(fieldsFor({}, 'title'), []);
});

test('ids from names: Latin letters and digits only, of the form the server takes', () => {
  assert.equal(idFromName('Sponsors', 'type'), 'sponsors');
  assert.equal(idFromName('Official Website', 'type'), 'officialwebsite');
  assert.equal(idFromName('Official Website', 'field'), 'official_website');
  assert.equal(idFromName('ＳＮＳ（X）', 'field'), 'sns_x');
  assert.equal(idFromName('2nd stage', 'type'), 'ndstage');
  assert.equal(idFromName('出展', 'type'), null);
  assert.equal(idFromName('', 'field'), null);
  assert.equal(idFromName('A very long name of a type indeed', 'type'), 'averylongnameofa');
  assert.ok(FIELD_NAME.test(idFromName('x'.repeat(40), 'field')));
  assert.equal(uniqueId('exhibitor', ['exhibitor'], 16), 'exhibitor2');
  assert.equal(uniqueId('abcdefghijklmnop', ['abcdefghijklmnop'], 16), 'abcdefghijklmno2');
  assert.equal(uniqueId('field', ['field', 'field2'], 32), 'field3');
  assert.equal(uniqueId('name', [], 32), 'name');
});

test('a new type follows its names until its id is typed; the refs to it follow it', () => {
  const read = fixture.operations[0].before;
  let form = addType(formOf(read));
  assert.equal(form.decl.types[2].id, 'type');
  assert.deepEqual(form.marks[2], { isNew: true, auto: true, fields: [{ isNew: true, auto: true }] });
  form = setTypeKey(form, 2, 'label', 'Rooms');
  assert.equal(form.decl.types[2].id, 'rooms');
  form = setWords(form, 2, ['i18n', 'en', 'label'], 'Halls');
  assert.equal(form.decl.types[2].id, 'halls', 'the name in another language first');
  form = typeIdTyped(form, 2, 'venue');
  form = setTypeKey(form, 2, 'label', 'Places');
  assert.equal(form.decl.types[2].id, 'venue', 'typed, it no longer follows');
  assert.equal(form.marks[2].auto, false);
  // Typed through another's id: what points to that one stays its.
  const through = renameType(form, 2, 'exhibitor');
  assert.equal(through.decl.types[1].fields[1].to, 'exhibitor');
  assert.equal(renameType(through, 2, 'venue2').decl.types[1].fields[1].to, 'exhibitor');
  // The form's marks are never sent.
  assert.equal(JSON.stringify(declToSend(form)).includes('auto'), false);
  assert.equal(withAutoIds(formOf(read)).decl.types[0].id, 'exhibitor', 'ids read never change');
});

test('a value typed over through another\'s: one step at a time it loses its note, from the form as entered it keeps it', () => {
  const read = formOf(fixture.operations[0].before);
  const notes = (f) => f.decl.types[0].fields[1].notes ?? {};
  // "ステージ" typed over to "屋内2" passes through "屋内", another value.
  const stepwise = OPERATIONS.setValue(OPERATIONS.setValue(read, 0, 1, 0, '屋内'), 0, 1, 0, '屋内2');
  assert.equal(notes(stepwise)['屋内2'], undefined, 'step by step the note is left behind (the page types from the form as entered)');
  const passing = OPERATIONS.setValue(read, 0, 1, 0, '屋内');
  assert.equal(notes(passing)['屋内'], undefined, 'while it is another\'s, the note is not given to that one');
  const typed = OPERATIONS.setValue(read, 0, 1, 0, '屋内2');
  assert.equal(notes(typed)['屋内2'], '体育館で行います');
  assert.equal(typed.decl.types[0].i18n.en.fields.category.values['屋内2'], 'Stage');
});

test('a type taken out, and the fields of others that point to it', () => {
  const form = formOf(fixture.operations[0].before);
  assert.deepEqual(pointing(form, 0), [[1, 1]]);
  assert.deepEqual(pointing(form, 1), []);
  const gone = removeType(form, 0);
  assert.deepEqual(gone.marks, [{ isNew: false, auto: false, fields: [{ isNew: false, auto: false }, { isNew: false, auto: false }] }]);
  assert.deepEqual(removeType(form, 5), form, 'none there: nothing');
});

test('a new field gets a name no field of its type had when read', () => {
  const read = { version: 1, types: [{ id: 't', label: 't', title: 'name', fields: [{ name: 'name', label: 'n', type: 'text' }, { name: 'field', label: 'f', type: 'text' }] }] };
  let form = formOf(read);
  form = OPERATIONS.removeField(form, 0, 1);
  form = addField(form, 0);
  assert.equal(form.decl.types[0].fields[1].name, 'field2', 'a name read and taken out is not used again (its things keep it)');
  form = OPERATIONS.setField(form, 0, 1, { label: 'Name' });
  assert.equal(form.decl.types[0].fields[1].name, 'name2');
});

test('what is sent, and whether it changed', () => {
  const read = fixture.operations[0].before;
  const form = formOf(read, [{ id: 'stall', label: '出店', plugin: 'stalls' }]);
  assert.deepEqual(form.plugins, ['stall']);
  assert.equal(changed(form), false);
  assert.deepEqual(typesBody(form, 'a'.repeat(64), true), { types: read, expectedHash: 'a'.repeat(64), dryRun: true });
  assert.deepEqual(typesBody(form, null), { types: read, expectedHash: null });
  const none = removeType(removeType(form, 0), 0);
  assert.equal(declToSend(none), null, 'no type: the declaration is taken away');
  assert.equal(changed(none), true);
  assert.equal(changed(formOf(null)), false);
  assert.deepEqual(formOf({ version: 1, types: [null, { id: 'x', label: 'x' }] }).decl.types, [{ id: 'x', label: 'x', fields: [] }], 'what is not a type is let go');
  assert.ok(sameDecl({ a: 1 }, { a: 1 }));
  assert.ok(!sameDecl(null, { a: 1 }));
});

test('the declaration read, in the form the server writes it', () => {
  const hash = 'b'.repeat(64);
  assert.deepEqual(readTypes({ wge: 1, ok: true, types: { version: 1, types: [] }, hash, pluginTypes: [{ id: 'stall', label: '出店', plugin: 'stalls' }, { label: 'x' }] }), {
    types: { version: 1, types: [] }, hash, plugins: [{ id: 'stall', label: '出店', plugin: 'stalls' }], problem: null,
  });
  assert.deepEqual(readTypes({ wge: 1, ok: true, types: null, hash: null, pluginTypes: [], problem: 'types.json: x' }).problem, 'types.json: x');
  assert.equal(readTypes({ wge: 1, ok: true, types: [], hash: 'x' }).hash, null);
  assert.equal(readTypes({ ok: false, reason: 'not-a-site' }), null);
});

test('what a change does to the things, in words', () => {
  const a = readAffected([{ type: 'exhibitor', label: '出展', reason: 'removed', items: 3, ids: ['data-exhibitor-a'] }, { type: 'slot', label: '', reason: 'invalid', items: 1, ids: [] }, { type: 'x', reason: 'removed', items: 0 }, null]);
  assert.equal(a.length, 2);
  assert.equal(a[1].label, 'slot');
  assert.match(affectedWords(a[0]), /データの種類「出展」を削除するため、そのデータ 3 件がページにも一覧にも表示されなくなります/);
  assert.match(affectedWords(a[1]), /「slot」のデータ 1 件が、変更後の項目に合わなくなります/);
  assert.deepEqual(readAffected('x'), []);
});

test('what a change does to the things, apart from those that do not fit already', () => {
  const now = readAffected([{ type: 'exhibitor', label: '出展', reason: 'invalid', items: 3, ids: ['a', 'b', 'c'] }, { type: 'slot', label: '時間', reason: 'removed', items: 1, ids: ['s'] }]);
  const read = readAffected([{ type: 'exhibitor', label: '出展', reason: 'invalid', items: 2, ids: ['a', 'c'] }]);
  const { fresh, old } = splitAffected(now, read);
  assert.deepEqual(fresh.map((a) => [a.type, a.reason, a.items, a.ids]), [['exhibitor', 'invalid', 1, ['b']], ['slot', 'removed', 1, ['s']]]);
  assert.deepEqual(old.map((a) => [a.type, a.items, a.ids]), [['exhibitor', 2, ['a', 'c']]]);
  assert.deepEqual(splitAffected(now, []).fresh, now, 'nothing known before: all are the change\'s');
  assert.deepEqual(splitAffected(readAffected([{ type: 'x', reason: 'invalid', items: 2, ids: [] }]), read).fresh.map((a) => a.items), [2], 'without ids, every one counts');
  assert.deepEqual(splitAffected([], read), { fresh: [], old: [] });
});

test('the pages to list a type\'s things on: the site\'s own, no translation, no header', () => {
  const res = {
    ok: true,
    sitePages: [
      { id: 'top', title: 'トップ', path: 'index.html' },
      { id: 'exhibitors', title: '出展', path: 'exhibitors.html' },
      { id: 'exhibitors-en', title: 'Exhibitors', path: 'en/exhibitors.html', lang: 'en', of: 'exhibitors' },
      { id: 'part-header', path: 'part-header.html' },
      { id: 'part-header-en', path: 'part-header-en.html' },
      { id: 'guide', title: '', path: 'guide/index.html' },
      { id: 'bad', title: 'x', path: 'blog/x.html' },
    ],
  };
  assert.deepEqual(pageChoices(res, ['ja', 'en']), [
    { path: 'index.html', label: 'トップ（/）' },
    { path: 'exhibitors.html', label: '出展（/exhibitors.html）' },
    { path: 'guide/index.html', label: '/guide/（/guide/）' },
  ]);
  assert.deepEqual(pageChoices({ ok: true, pages: [{ id: 'top', title: 'トップ', path: 'index.html' }] }), [{ path: 'index.html', label: 'トップ（/）' }], 'a site without a blog lists them in pages');
  assert.equal(pageChoices({ ok: false }), null);
  assert.equal(pageChoices({ ok: true }), null);
  assert.equal(pagePathOf('/Exhibitors'), 'exhibitors.html');
  assert.equal(pagePathOf('en/'), 'en/index.html');
  assert.equal(pagePathOf('／ｅｘｈｉｂｉｔｏｒｓ'), 'exhibitors.html');
  assert.equal(pagePathOf('blog/x'), null);
  assert.equal(pagePathOf('出展'), null);
  assert.equal(pagePathOf('  '), null);
  assert.equal(pageAddress('en/index.html'), '/en/');
  assert.equal(pageAddress('exhibitors.html'), '/exhibitors.html');
});

test('the site\'s other languages, with their words', () => {
  assert.deepEqual(otherLangs({ langs: ['ja', 'en'] }), [{ lang: 'en', words: '英語' }]);
  assert.deepEqual(otherLangs({ langs: ['en', 'ja'] }), [{ lang: 'ja', words: '日本語' }]);
  assert.deepEqual(otherLangs({ langs: null }), []);
  assert.deepEqual(otherLangs({}), []);
});

test('a refusal said on its part in the form\'s words; the server\'s own where the form has none', () => {
  const form = formOf(fixture.operations[0].before);
  const said = (key, message = 'x') => refusalWords(placeOf(key), { reason: 'types-invalid', key, message: `${key}: ${message}` }, form);
  assert.match(said('types[0].label'), /データの種類の名前/);
  assert.match(said('types[0].fields[1].label'), /項目名/);
  assert.match(said('types[0].fields[3].max'), /1〜5000/, 'the limit of its kind');
  assert.match(said('types[0].fields[5].max'), /設定できません/);
  assert.match(said('types[0].fields[1].values[2]'), /どれも 1 行/);
  assert.match(said('types[0].fields[1].values'), /重複しないように/);
  assert.match(said('types[1].fields[1].to'), /参照するデータの種類/);
  assert.match(said('types[0].page'), /ページ/);
  for (const c of fixture.refused.filter((r) => r.place.part !== 'unknown' && r.place.part !== 'all')) {
    const words = said(c.key);
    assert.doesNotMatch(words, /\b(?:text|longtext|choice|image|url|int|ref|values|i18n|types?)\b/, `${c.key}: ${words}`);
  }
  assert.equal(refusalWords(placeOf('types'), { reason: 'types-invalid', key: 'types', message: 'types: 型「stall」は、出店 の型と同じ名前です' }, form), '型「stall」は、出店 の型と同じ名前です');
  assert.match(said('types[0].color'), /扱えない設定があります（設定名: types\[0\]\.color）/);
  assert.equal(refusalWords(placeOf(undefined), { reason: 'types-invalid', message: 'types はオブジェクトです' }, form), 'types はオブジェクトです');
});

test('the words of a type and a field without a name yet', () => {
  assert.equal(typeWords({ label: ' 出展 ' }), '出展');
  assert.equal(typeWords({ label: '' }), '（名前の無いデータの種類）');
  assert.equal(fieldWords({ label: '', type: 'image' }), '（名前の無い画像の項目）');
  assert.equal(fieldWords({ label: '', type: 'text' }), '（名前の無い 1 行テキストの項目）');
});

// ------------------------------------------------------------ the versions before (site-settings.md §6.2, PR 2)

test('GET …/types/history read: the versions as named, each one\'s summary or why it has none', () => {
  const hash = 'a'.repeat(64);
  const got = readTypesHistory({
    ok: true, hash, kept: 20,
    versions: [
      { name: 'types-20261213-101500.json', at: 1797149700000, hash, summary: [{ id: 'exhibitor', label: '出展', fields: 3 }, { id: 'x', label: '', fields: 'many' }, null], current: true },
      { name: 'types-20261213-101400-2.json', at: 1797149640000, hash: null, summary: null, current: false, problem: 'larger than 1024 KB' },
      { name: '../types.json', at: 1, hash, summary: [] },
      { name: 'theme-20261213-101400.json', at: 1, hash, summary: [] },
      { name: 'types-20261213-101300.json', at: 'x', hash, summary: [] },
      null,
    ],
  });
  assert.deepEqual(got, {
    hash, kept: 20,
    versions: [
      { name: 'types-20261213-101500.json', at: 1797149700000, hash, summary: [{ id: 'exhibitor', label: '出展', fields: 3 }, { id: 'x', label: '', fields: 0 }], current: true, problem: null },
      { name: 'types-20261213-101400-2.json', at: 1797149640000, hash: null, summary: null, current: false, problem: 'larger than 1024 KB' },
    ],
  });
  assert.equal(readTypesHistory({ ok: false, reason: 'not-found' }), null, 'a front without the way: no history');
  assert.equal(readTypesHistory({ ok: true }), null);
  assert.equal(readTypesHistory({ ok: true, versions: [], hash: 5, kept: 'x' }).hash, null);
  assert.equal(readTypesHistory({ ok: true, versions: [], hash: null, kept: 'x' }).kept, null);
});

test('a version\'s types in a line: three names, then how many more', () => {
  const s = (...labels) => labels.map((label, i) => ({ id: `t${i}`, label, fields: 1 }));
  assert.equal(summaryWords(s('出展', '協賛', 'タイムテーブル')), '出展・協賛・タイムテーブル');
  assert.equal(summaryWords(s('出展', '協賛', 'タイムテーブル', 'スタッフ', '会場')), '出展・協賛・タイムテーブル ほか 2 種類');
  assert.equal(summaryWords(s('', '協賛')), 't0・協賛', 'no name: its id');
  assert.equal(summaryWords([{ id: '', label: '  ', fields: 0 }]), '（名前の無いデータの種類）');
  assert.equal(summaryWords([]), '（データの種類なし）');
  assert.equal(summaryWords(null), '');
});

const declOf = (...types) => ({ version: 1, types });
const exhibitor = (more = {}) => ({
  id: 'exhibitor', label: '出展', title: 'name',
  fields: [
    { name: 'name', label: '名前', type: 'text', required: true },
    { name: 'area', label: 'エリア', type: 'choice', values: ['A', 'B', 'C'] },
    { name: 'booth', label: 'ブース番号', type: 'text' },
  ],
  card: { badge: 'area' },
  ...more,
});
const sponsor = { id: 'sponsor', label: '協賛', title: 'name', fields: [{ name: 'name', label: '名前', type: 'text' }] };
const OTHER_CHANGE = '「出展」のそのほかの設定（項目の名前・説明・並び順など）が変わります。';
const SHOWN_CHANGE = '「出展」の表示の設定（カード・並び順・表・ロゴ・ページ・リンク・英語の名前・選択肢の補足）が変わります。';

test('versionChanges: the same declaration, nothing', () => {
  assert.deepEqual(versionChanges(declOf(exhibitor()), declOf(exhibitor())), []);
});

test('versionChanges: types added, removed, renamed and moved', () => {
  assert.deepEqual(versionChanges(declOf(exhibitor()), declOf(exhibitor(), sponsor)), ['データの種類「協賛」が追加されます。']);
  assert.deepEqual(versionChanges(declOf(exhibitor(), sponsor), declOf(sponsor)), ['データの種類「出展」が削除されます。']);
  assert.deepEqual(versionChanges(declOf(exhibitor()), declOf(exhibitor({ label: '出展者' }))), ['データの種類「出展」の名前が「出展者」に変わります。']);
  assert.deepEqual(versionChanges(null, declOf(exhibitor())), ['データの種類「出展」が追加されます。'], 'no types.json now: every type is added');
  assert.deepEqual(versionChanges(declOf(exhibitor(), sponsor), declOf(sponsor, exhibitor())), ['データの種類の並び順が変わります。']);
});

test('versionChanges: fields added and removed, a kind changed, required, choices, the title field', () => {
  const now = declOf(exhibitor());
  const then = (fn) => {
    const t = exhibitor();
    fn(t);
    return declOf(t);
  };
  assert.deepEqual(versionChanges(now, then((t) => t.fields.push({ name: 'url', label: 'サイト', type: 'url' }))), ['「出展」に項目「サイト」が追加されます。']);
  assert.deepEqual(versionChanges(now, then((t) => t.fields.splice(2, 1))), ['「出展」の項目「ブース番号」が削除されます。']);
  assert.deepEqual(versionChanges(now, then((t) => { t.fields[2].type = 'int'; })), ['「出展」の項目「ブース番号」の入力形式が「1 行テキスト」から「整数」に変わります。']);
  assert.deepEqual(versionChanges(now, then((t) => { t.fields[2].required = true; })), ['「出展」の項目「ブース番号」が必須になります。']);
  assert.deepEqual(versionChanges(now, then((t) => { t.fields[0].required = false; })), ['「出展」の項目「名前」が必須でなくなります。']);
  assert.deepEqual(versionChanges(now, then((t) => { t.fields[1].values = ['A', 'D']; })), ['「出展」の項目「エリア」で、選択肢「B」「C」が選べなくなります。', '「出展」の項目「エリア」に、選択肢「D」が追加されます。']);
  assert.deepEqual(versionChanges(now, then((t) => { t.title = 'booth'; })), ['「出展」のタイトルにする項目が「名前」から「ブース番号」に変わります。']);
  // A field renamed (its name, the id) is one removed and one added: the things' values are kept by name.
  assert.deepEqual(versionChanges(now, then((t) => { t.fields[2].name = 'stand'; })), ['「出展」の項目「ブース番号」が削除されます。', '「出展」に項目「ブース番号」が追加されます。']);
  assert.deepEqual(versionChanges(now, then((t) => { t.fields.reverse(); })), [OTHER_CHANGE], 'the fields in another order');
});

test('versionChanges: how the type is shown, one line for each type; anything else, one more', () => {
  const now = declOf(exhibitor());
  for (const more of [{ card: { badge: 'area', sub: 'booth' } }, { sort: ['area'] }, { table: { columns: ['name'] } }, { logo: { image: 'x' } }, { page: 'exhibitors' }, { links: [] }, { i18n: { en: { label: 'Exhibitors' } } }]) {
    assert.deepEqual(versionChanges(now, declOf(exhibitor(more))), [SHOWN_CHANGE], JSON.stringify(more));
  }
  const noted = exhibitor();
  noted.fields[1].notes = { A: '東側' };
  assert.deepEqual(versionChanges(now, declOf(noted)), [SHOWN_CHANGE], 'a choice\'s note');
  assert.deepEqual(versionChanges(now, declOf({ ...exhibitor(), card: { sub: 'booth' }, sort: ['area'] })), [SHOWN_CHANGE], 'said once');
  const hinted = exhibitor();
  hinted.fields[2].hint = '例: A-12';
  assert.deepEqual(versionChanges(now, declOf(hinted)), [OTHER_CHANGE]);
  const relabelled = exhibitor();
  relabelled.fields[2].label = 'ブース';
  assert.deepEqual(versionChanges(now, declOf(relabelled)), [OTHER_CHANGE]);
});

test('versionChanges: what the version says is read as data, never trusted to be of the form', () => {
  assert.deepEqual(versionChanges(declOf(exhibitor()), { types: 'x' }), ['データの種類「出展」が削除されます。']);
  assert.deepEqual(versionChanges(declOf(exhibitor()), declOf(null, { id: 'exhibitor', label: '出展', title: 'name', fields: 'x' })).slice(0, 1), ['「出展」の項目「名前」が削除されます。']);
  assert.deepEqual(versionChanges({ types: [{ id: '__proto__', label: '<b>x</b>', fields: [] }] }, declOf()), ['データの種類「<b>x</b>」が削除されます。'], 'the words as they are: the page puts them as text');
  assert.deepEqual(versionChanges(declOf(), { types: [{ id: 'constructor', label: 'c', fields: [{ name: 'toString', label: 't', type: 'text' }] }] }), ['データの種類「c」が追加されます。']);
});

test('putting a version back: the question, the closing words, the result and the refusals', () => {
  assert.equal(restoreQuestion('2026/12/13 10:15:00'), '「2026/12/13 10:15:00」のデータの種類を復元しますか？');
  assert.equal(restoreClosing(false), 'データ（件）は書き換えません。今のデータの種類は変更履歴に残るので、あとで元に戻せます。公開中のページも更新します。');
  assert.match(restoreClosing(true), /あとで元に戻せます。公開中のページも更新します。この画面で保存していない変更は失われます。$/);
  assert.equal(restoredWords('2026/12/13 10:15:00', 3), '「2026/12/13 10:15:00」のデータの種類を復元しました。公開中のページ 3 件を更新しました。');
  assert.equal(restoredWords('2026/12/13 10:15:00', 0), '「2026/12/13 10:15:00」のデータの種類を復元しました。');
  const manage = (res, fallback) => `manage:${res?.reason}:${fallback}`;
  assert.match(restoreRefusal({ reason: 'types-changed' }, manage), /ほかの人が先にこのサイトのデータの種類を変更しました/);
  assert.match(restoreRefusal({ reason: 'version-unknown' }, manage), /この版は見つかりません/);
  assert.equal(restoreRefusal({ reason: 'types-invalid', message: 'この版は今の決まりに合わないため、復元できません: types[0].title: タイトルにする text の項目の名前にしてください' }, manage),
    'この版は今のデータの種類の決まりに合わないため、復元できません（詳細: types[0].title: タイトルにする text の項目の名前にしてください）。');
  // The server's own words in either language (packages/server/words): what is said twice is said once.
  for (const lang of ['ja', 'en']) {
    const table = JSON.parse(readFileSync(new URL(`../server/words/${lang}/site.json`, import.meta.url), 'utf8'));
    assert.equal(restoreRefusal({ reason: 'types-invalid', message: table['site.version.no-match'].replace('{problem}', 'types[0].title: x') }, manage),
      'この版は今のデータの種類の決まりに合わないため、復元できません（詳細: types[0].title: x）。', lang);
  }
  assert.equal(restoreRefusal({ reason: 'types-invalid', message: 'この版は大きすぎるため、復元できません' }, manage), 'この版は大きすぎるため、復元できません。');
  assert.equal(restoreRefusal({ reason: 'types-invalid' }, manage), 'この版は今のデータの種類の決まりに合わないため、復元できません。');
  assert.match(restoreRefusal({ reason: 'bad-request', message: 'name…' }, manage), /復元する版を正しく送れませんでした。「再読み込み」を押してから/);
  assert.equal(restoreRefusal({ reason: 'edition-past' }, manage), 'manage:edition-past:復元できませんでした。もう一度試してください。');
  assert.equal(dataPagesWords({ count: 7, pages: [{ id: 'data-a', title: 'A' }, { id: 'data-b', title: '' }, { id: 'data-c', title: 'C' }, { id: 'data-d', title: 'D' }, { id: 'data-e', title: 'E' }, { id: 'data-f', title: 'F' }] }),
    '識別名が「data-」で始まるページ 7 件が、エディタで開けなくなります（A、data-b、C、D、E ほか 2 件）。');
  assert.equal(dataPagesWords(null), '');
  assert.equal(dataPagesWords({ count: 0, pages: [] }), '');
});

test('the look of a change: things emptied of a required value, things of a type gone set to be published (site-settings.md §6.2.2)', () => {
  const a = readAffected([
    { type: 'exhibitor', label: '出展', reason: 'incomplete', items: 2, ids: ['data-exhibitor-a', 'data-exhibitor-b'] },
    { type: 'slot', label: '枠', reason: 'removed', items: 3, ids: [], scheduled: 1 },
    { type: 'slot', label: '枠', reason: 'invalid', items: 1, ids: [], scheduled: 4 },
    { type: 'x', label: 'X', reason: 'later', items: 1, ids: [] },
  ]);
  assert.deepEqual(a.map((x) => [x.reason, x.scheduled]), [['incomplete', undefined], ['removed', 1], ['invalid', 1], ['invalid', undefined]]);
  assert.equal(affectedWords(a[0]), '「出展」のデータ 2 件で、必須の項目が空になります。公開中のものはページに表示されたままですが、入力するまで再公開できません。');
  assert.match(affectedWords(a[1]), /再び表示されます）。このうち 1 件には予約公開があり、その時刻までにデータの種類を元に戻さないと、公開できずに失敗になります。$/);
  assert.doesNotMatch(affectedWords({ ...a[1], scheduled: undefined }), /予約/);
  // The save's look: an emptied one fresh, one empty already old.
  const { fresh, old } = splitAffected(a.slice(0, 1), [{ type: 'exhibitor', reason: 'incomplete', ids: ['data-exhibitor-a'] }]);
  assert.deepEqual([fresh[0].ids, old[0].ids], [['data-exhibitor-b'], ['data-exhibitor-a']]);
});

test('the look of putting a version back: the lists and the rules it would change, read and said (site-settings.md §6.2.3)', () => {
  const look = readRestoreLook({
    collections: [
      { id: 'lists', title: '一覧', type: 'stalls', reason: 'type' },
      { id: 'top', title: ' ', type: 'sponsors', reason: 'table' },
      { id: 'logos', title: 'ロゴ', type: 'sponsors', reason: 'display', display: 'cards-big' },
      { id: 'bad', type: 7, reason: 'type' }, null,
    ],
    rules: [
      { rule: 0, id: 'stall-apply', label: '出展の申し込み', problems: [{ code: 'no-type', message: 'データの種類「stalls」がありません' }] },
      { rule: 1, id: 'empty', label: 'x', problems: [] },
      { rule: 2, id: 'many', label: '', problems: [1, 2, 3, 4].map((n) => ({ code: 'no-item', message: `項目${n}がありません。` })) },
    ],
  });
  assert.equal(look.collections.length, 3);
  assert.deepEqual(look.rules.map((r) => r.id), ['stall-apply', 'many']);
  const lists = listsLostWords(look.collections, labelsOf({ types: [{ id: 'sponsors', label: '協賛' }] }, null, { types: [{ id: 'stalls', label: '出展' }] }));
  assert.equal(lists.lead, '公開中のページのデータの一覧 3 件が、次のように変わります。');
  assert.deepEqual(lists.items, [
    'ページ「一覧」の「出展」の一覧：データの種類がなくなるため、空の枠になります。',
    'ページ「top」の「協賛」の一覧：データの種類に表の列がなくなるため、空の枠になります（表示形式「表」）。',
    'ページ「ロゴ」の「協賛」の一覧：表示の形「cards-big」が使えなくなるため、表示の形なしで表示されます。',
  ]);
  const seven = listsLostWords(Array.from({ length: 7 }, (_, i) => ({ id: `p${i}`, title: '', type: 'gone', reason: 'group' })));
  assert.equal(seven.items.length, 6);
  assert.equal(seven.items[0], 'ページ「p0」の「gone」の一覧：分類する項目が選択肢の項目でなくなるため、空の枠になります。');
  assert.equal(seven.items[5], 'ほか 2 件');
  const rules = rulesLostWords(look.rules);
  assert.equal(rules.lead, 'フォームのルール 2 件に、ルールの画面で知らせが付きます（ルールは変更しません）。');
  assert.deepEqual(rules.items, ['ルール「出展の申し込み」：データの種類「stalls」がありません。', 'ルール「many」：項目1がありません。項目2がありません。項目3がありません。（ほか 1 件）']);
  assert.equal(listsLostWords([]), null);
  assert.equal(rulesLostWords(readRestoreLook({}).rules), null);
  assert.deepEqual(readRestoreLook(null), { collections: [], collectionsTotal: 0, rules: [], unchecked: [] });
});

test('the review of #312: the first lists of many, what could not be looked at, what set to be published would fail at its time', () => {
  // The server says the first 20 lists and how many there are: the words count them all.
  const look = readRestoreLook({ collections: Array.from({ length: 20 }, (_, i) => ({ id: `p${i}`, title: '', type: 'gone', reason: 'type' })), collectionsTotal: 21, rules: [], unchecked: ['collections', 'x', 'schedules', 7] });
  assert.equal(look.collectionsTotal, 21);
  assert.deepEqual(look.unchecked, ['collections', 'schedules']);
  const lists = listsLostWords(look.collections, (id) => id, look.collectionsTotal);
  assert.equal(lists.lead, '公開中のページのデータの一覧 21 件が、次のように変わります。');
  assert.equal(lists.items[5], 'ほか 16 件');
  // A total less than the lists given is not believed.
  assert.equal(readRestoreLook({ collections: [{ id: 'a', type: 't', reason: 'type' }], collectionsTotal: 0 }).collectionsTotal, 1);
  assert.equal(uncheckedWords(look.unchecked), '公開中のページのデータの一覧・予約公開への影響は、全部は確かめられませんでした。');
  assert.equal(uncheckedWords(['rules']), 'フォームのルールへの影響は、全部は確かめられませんでした。');
  assert.equal(uncheckedWords(undefined), '');
  // Incomplete or not fitting, set to be published lacking a value publishing needs: it fails at its time.
  const a = readAffected([
    { type: 's', label: '協賛', reason: 'incomplete', items: 2, ids: [], scheduled: 1 },
    { type: 's', label: '協賛', reason: 'invalid', items: 1, ids: [], scheduled: 1 },
  ]);
  assert.deepEqual(a.map((x) => x.scheduled), [1, 1]);
  assert.match(affectedWords(a[0]), /再公開できません。このうち 1 件には予約公開があり、予約した内容に必須の項目が空のため、その時刻に公開できずに失敗になります。$/);
  assert.match(affectedWords(a[1]), /再公開もできません。このうち 1 件には予約公開があり、予約した内容に必須の項目が空のため、その時刻に公開できずに失敗になります。$/);
});
