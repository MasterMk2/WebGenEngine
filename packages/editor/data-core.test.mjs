// Tests for data-core.mjs: the shared cases in packages/server/fixtures/data.json (Data.php runs
// them too), and the helpers only the editor has. Usage: node --test packages/editor/data-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { checkEntry, cleanKey, decode, decodeTr, defaultGroup, encode, entryId, firstMissing, groupAfter, groupChoices, keyExample, keyMax, maxSideOf, mergeFields, randomKey, readKey, titleOf, typeChoices, unknownFields } from './data-core.mjs';

const fixture = JSON.parse(readFileSync(new URL('../server/fixtures/data.json', import.meta.url), 'utf8'));
const type = fixture.editor;

for (const c of fixture.cases) {
  test(`data.json: ${c.name}`, () => {
    assert.deepEqual(checkEntry(type, c.source), c.error);
    if (c.error === null) {
      assert.equal(firstMissing(type, c.source), c.missing);
      assert.equal(titleOf(type, c.source), c.title);
    }
    // The names of values the type does not have (site-settings.md §6.2.2), as Data.php's unknownFields.
    if ('unknown' in c) assert.deepEqual(unknownFields(type, c.source), c.unknown);
  });
}

// A type that points to another (data.md §9.1): the values its refs take.
const refType = fixture.refs.editor.find((t) => t.id === fixture.refs.type);
for (const c of fixture.refs.cases) {
  test(`data.json refs: ${c.name}`, () => {
    assert.deepEqual(checkEntry(refType, c.source), c.error);
    if (c.error === null) {
      assert.equal(firstMissing(refType, c.source), c.missing);
      assert.equal(titleOf(refType, c.source), c.title);
    }
  });
}

// A ref of types.json to a plugin's type (data.md §9.15): its values as any ref's, the plugin on or off.
for (const [when, editor] of [['off', fixture.outward.editorOff], ['on', fixture.outward.editorOn]]) {
  const outType = editor.find((t) => t.id === fixture.outward.type);
  for (const c of fixture.outward.cases) {
    test(`data.json outward (${when}): ${c.name}`, () => {
      assert.deepEqual(checkEntry(outType, c.source), c.error);
      if (c.error === null) {
        assert.equal(firstMissing(outType, c.source), c.missing);
        assert.equal(titleOf(outType, c.source), c.title);
      }
    });
  }
}

// A type with translated fields (i18n.md §6): the translations of its things, in the site's languages.
const trType = fixture.translations.editor;
for (const c of fixture.translations.cases) {
  test(`data.json translations: ${c.name}`, () => {
    assert.deepEqual(checkEntry(trType, c.source, c.langs), c.error);
    if (c.error === null) {
      assert.equal(firstMissing(trType, c.source), c.missing);
      assert.equal(titleOf(trType, c.source), c.title);
    }
  });
}

// An image field's longer side (data.md §9.14): what Data.php gives the editor, else 1600.
for (const c of fixture.maxSides.cases) {
  test(`data.json maxSides: ${c.name}`, () => {
    assert.equal(maxSideOf(c.field), c.maxSide);
    if (c.error === null) assert.equal(maxSideOf(c.editor), c.maxSide);
  });
}

test('encode adds the translations of translated fields only, and none when all are empty', () => {
  const values = { name: '合成の出展', kind: 'ステージ' };
  const none = encode(trType, values);
  // As before languages, byte for byte: no "tr" without a translation.
  assert.equal(encode(trType, values, { en: { name: '', about: '' } }), none);
  assert.equal(encode(trType, values, {}), none);
  assert.equal(none, '{\n  "v": 1,\n  "fields": {\n    "name": "合成の出展",\n    "kind": "ステージ"\n  }\n}\n');
  // In the declared order; a field not translated (kind, note) is left out even if given.
  const source = encode(trType, values, { en: { about: 'Line\nnext', name: 'Synthetic', kind: 'Stage', note: 'x' } });
  assert.equal(source, '{\n  "v": 1,\n  "fields": {\n    "name": "合成の出展",\n    "kind": "ステージ"\n  },\n  "tr": {\n    "en": {\n      "name": "Synthetic",\n      "about": "Line\\nnext"\n    }\n  }\n}\n');
  assert.equal(checkEntry(trType, source, ['en']), null);
  assert.deepEqual(decode(source), values);
  assert.deepEqual(decodeTr(source), { en: { name: 'Synthetic', about: 'Line\nnext' } });
  assert.deepEqual(decodeTr(none), {});
  assert.deepEqual(decodeTr('not json'), {});
});

test('a ref’s value is a name that the type it points to may have, as a thing’s id is made', () => {
  const to = refType.fields.find((f) => f.type === 'ref').to;
  assert.equal(entryId(to, 'a'.repeat(49)), `data-${to}-${'a'.repeat(49)}`);
  assert.equal(entryId(to, 'a'.repeat(50)), null);
});

test('encode keeps the declared order, leaves out empty fields, and reads back as it was', () => {
  const source = encode(type, { order: 2, name: '合成', kind: '', when: '1日目\n2日目', extra: 'x' });
  assert.equal(source, '{\n  "v": 1,\n  "fields": {\n    "name": "合成",\n    "when": "1日目\\n2日目",\n    "order": 2\n  }\n}\n');
  assert.equal(checkEntry(type, source), null);
  assert.deepEqual(decode(source), { name: '合成', when: '1日目\n2日目', order: 2 });
});

test('a thing’s id and the names typed for it', () => {
  assert.equal(entryId('event', 'event-chorus'), 'data-event-event-chorus');
  assert.equal(entryId('event', 'a--b'), null);
  assert.equal(entryId('event', 'x'.repeat(54)), null);
  assert.equal(entryId('event', 'x'.repeat(53)), `data-event-${'x'.repeat(53)}`);
  assert.equal(cleanKey(' Event  Chorus '), 'event-chorus');
  assert.equal(cleanKey('a_b--c-'), 'a-b-c');
  assert.equal(cleanKey('コーラス'), null);
  assert.equal(cleanKey(''), null);
  assert.equal(randomKey(new Uint8Array([0, 171])), '00ab');
});

test('a name typed for a new thing is read as it is typed: full-width, capitals, spaces', () => {
  assert.equal(cleanKey('ＳＴＡＧＥ　１'), 'stage-1');
  assert.equal(cleanKey('Day1_Stage'), 'day1-stage');
  assert.equal(cleanKey('-a-'), 'a');
});

test('the example of a name is made from the type, and is one not in use', () => {
  assert.equal(keyExample('sponsor'), 'sponsor-1');
  assert.equal(keyExample('sponsor', new Set(['data-sponsor-sponsor-1', 'data-sponsor-sponsor-3'])), 'sponsor-2');
  // Another type's thing of the same name does not take it.
  assert.equal(keyExample('sponsor', new Set(['data-event-sponsor-1'])), 'sponsor-1');
  // The longest type's example still fits (a type's id is 16 characters at most).
  const longest = 'a'.repeat(16);
  assert.notEqual(entryId(longest, keyExample(longest)), null);
});

test('a name typed for a new thing: nothing typed, a name, and what is wrong with one', () => {
  const taken = new Set(['data-event-stage-1']);
  assert.deepEqual(readKey('event', '', taken), { key: null, problem: null });
  assert.deepEqual(readKey('event', '   ', taken), { key: null, problem: null });
  assert.deepEqual(readKey('event', ' Stage 2 ', taken), { key: 'stage-2', problem: null });
  assert.deepEqual(readKey('event', 'ｓｔａｇｅ　２', taken), { key: 'stage-2', problem: null });
  assert.match(readKey('event', 'コーラス', taken).problem, /^日本語などは使えません。.*（例: event-1）。$/);
  assert.match(readKey('event', '---', taken).problem, /^英小文字・数字をハイフンでつないで入力してください（例: event-1）。$/);
  assert.match(readKey('event', 'a.b', taken).problem, /^英小文字・数字をハイフンでつないで入力してください/);
  assert.equal(readKey('event', 'Stage 1', taken).problem, '「stage-1」はすでに使われています（ゴミ箱のデータを含む）。別の名前にしてください。');
  // The longest name the server takes, and one more: said with its length.
  assert.equal(keyMax('event'), 53);
  assert.deepEqual(readKey('event', 'x'.repeat(53)), { key: 'x'.repeat(53), problem: null });
  assert.equal(readKey('event', 'x'.repeat(54)).problem, '53 文字以内にしてください（現在 54 文字）。');
  // What is read is what the server takes.
  for (const typed of [' Stage 2 ', 'ｓｔａｇｅ２', 'a_b c', 'x'.repeat(53)]) {
    assert.notEqual(entryId('event', readKey('event', typed).key), null);
  }
});

const types = [
  { id: 'event', label: '企画', title: 'name', fields: [
    { name: 'name', label: '名前', type: 'text' },
    { name: 'kind', label: '区分', type: 'choice', values: ['a', 'b'] },
    { name: 'day', label: '日', type: 'choice', values: ['1', '2'] },
  ] },
  { id: 'logo', label: '協力', title: 'name', fields: [{ name: 'name', label: '名前', type: 'text' }, { name: 'kind', label: '区分', type: 'choice', values: ['x'] }] },
  { id: 'note', label: 'お知らせ', title: 'name', fields: [{ name: 'name', label: '名前', type: 'text' }] },
];

test('a list’s type is chosen from the types declared, and a value not among them is kept', () => {
  assert.deepEqual(typeChoices(types, 'event'), [{ value: 'event', label: '企画' }, { value: 'logo', label: '協力' }, { value: 'note', label: 'お知らせ' }]);
  assert.deepEqual(typeChoices(types, 'gone').at(-1), { value: 'gone', label: 'gone（このデータの種類はありません）', missing: true });
  assert.equal(typeChoices(types, 'gone').length, 4);
  assert.deepEqual(typeChoices([], 'gone'), [{ value: 'gone', label: 'gone（このデータの種類はありません）', missing: true }]);
  // Two types of the same name are told apart by their ids.
  const same = [{ id: 'a', label: '一覧', fields: [] }, { id: 'b', label: '一覧', fields: [] }];
  assert.deepEqual(typeChoices(same, 'a').map((c) => c.label), ['一覧（a）', '一覧（b）']);
});

test('a list’s grouping is chosen from its type’s choice fields, and a value not among them is kept', () => {
  assert.deepEqual(groupChoices(types[0], 'kind'), [{ value: '', label: '（分類しない）' }, { value: 'kind', label: '区分' }, { value: 'day', label: '日' }]);
  assert.deepEqual(groupChoices(types[0], undefined).length, 3);
  // A field that is no choice, or not in the type: kept and marked.
  assert.deepEqual(groupChoices(types[0], 'name').at(-1), { value: 'name', label: 'name（分類できない項目）', missing: true });
  // A type without choice fields says so where "not grouped" is chosen.
  assert.deepEqual(groupChoices(types[2], undefined), [{ value: '', label: '（分類しない。このデータの種類は分類できません）' }]);
  // A list of a type not declared: only what it has.
  assert.deepEqual(groupChoices(null, 'kind'), [{ value: '', label: '（分類しない）' }, { value: 'kind', label: 'kind（分類できない項目）', missing: true }]);
});

test('a new list is grouped by its first choice field, and changing the type keeps what it can', () => {
  assert.equal(defaultGroup(types[0]), 'kind');
  assert.equal(defaultGroup(types[2]), null);
  // Not grouped stays not grouped.
  assert.equal(groupAfter(types[1], undefined), null);
  assert.equal(groupAfter(types[1], ''), null);
  // The same name in the new type is kept; else the new type's first choice field, or none.
  assert.equal(groupAfter(types[1], 'kind'), 'kind');
  assert.equal(groupAfter(types[1], 'day'), 'kind');
  assert.equal(groupAfter(types[2], 'kind'), null);
  assert.equal(groupAfter(undefined, 'kind'), null);
});

test('a conflict is merged field by field: one side’s change is kept, both sides’ differing changes keep theirs', () => {
  const base = { name: '合成', when: '1日目', order: 1 };
  const mine = { name: '合成', when: '1日目 10:00', order: 2, site: '/a.html' };
  const theirs = { name: '合成の企画', when: '1日目', order: 3 };
  assert.deepEqual(mergeFields(type, base, mine, theirs), {
    merged: { name: '合成の企画', kind: '', photo: '', when: '1日目 10:00', site: '/a.html', order: 3 },
    clashes: ['並び順'],
  });
  // The same change on both sides is no clash.
  assert.deepEqual(mergeFields(type, base, { ...base, order: 5 }, { ...base, order: 5 }).clashes, []);
});

test('encode reads a value only where it is given: not one an object has from its kind (the review of #286)', () => {
  // A field named as what every object has: nothing given is nothing written (no empty translation).
  const type = { id: 't', label: 'T', title: 'constructor', fields: [{ name: 'constructor', label: 'c', type: 'text', max: 10, translate: true }, { name: 'toString', label: 's', type: 'text', max: 10 }] };
  assert.equal(encode(type, {}, { en: {} }), encode(type, {}));
  assert.equal(encode(type, {}), '{\n  "v": 1,\n  "fields": {}\n}\n');
  assert.equal(encode(type, { constructor: 'a', toString: 'b' }, { en: { constructor: 'x' } }), '{\n  "v": 1,\n  "fields": {\n    "constructor": "a",\n    "toString": "b"\n  },\n  "tr": {\n    "en": {\n      "constructor": "x"\n    }\n  }\n}\n');
});
