// Tests for data-core.mjs: the shared cases in packages/server/fixtures/data.json (Data.php runs
// them too), and the helpers only the editor has. Usage: node --test packages/editor/data-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { checkEntry, cleanKey, decode, decodeTr, encode, entryId, firstMissing, maxSideOf, mergeFields, randomKey, titleOf } from './data-core.mjs';

const fixture = JSON.parse(readFileSync(new URL('../server/fixtures/data.json', import.meta.url), 'utf8'));
const type = fixture.editor;

for (const c of fixture.cases) {
  test(`data.json: ${c.name}`, () => {
    assert.deepEqual(checkEntry(type, c.source), c.error);
    if (c.error === null) {
      assert.equal(firstMissing(type, c.source), c.missing);
      assert.equal(titleOf(type, c.source), c.title);
    }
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
