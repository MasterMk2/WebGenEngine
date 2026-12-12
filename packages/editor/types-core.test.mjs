// Tests for types-core.mjs: the shared cases in packages/server/fixtures/declarations.json (test.php
// runs them against Data::fromDeclaration), then what the page reads and says.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
  addField, addType, affectedWords, changed, declToSend, FIELD_NAME, fieldsFor, fieldWords, formOf, idFromName, KIND_WORDS, KINDS, LIMITS, OPERATIONS, otherLangs, pageAddress,
  pageChoices, pagePathOf, placeOf, PLACES, pluginTargets, pointing, readAffected, readTypes, refusalWords, removeType, renameType, sameDecl, setTypeKey, setWords, splitAffected, TYPE_ID,
  typeIdTyped, typesBody, typeWords, uniqueId, withAutoIds,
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
