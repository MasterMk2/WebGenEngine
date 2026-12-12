// node --test packages/editor/forms-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import {
  choicesFromText, copyName, fieldAttrShown, fieldAttrWords, fieldKey, fieldNameBase, followedName, FORM_CLOSED_WORDS, FORM_MENU, FORM_PRESET_NAMES, FORM_TEMPLATES, FORM_VALUES, formClosedWords,
  FORM_ATTRS, freeName, isFormClosed, nameAmong, nameFromWords, nameKeys, nameProblemWords, namesTaken, namesToMend, NAME_MAX, problemPath, readName, textFromChoices, thanksChoices, uniqueName, withOwnNames,
} from './forms-core.mjs';

const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
const sf = createSourceFormat(schema);
const field = schema.components.find((c) => c.name === 'Field');

// Whether the source takes a name for a field and for a form (its own check, not a copy of it).
function sourceTakes(name) {
  const doc = sf.parse('<Form name="a"><Field type="text" name="b" label="c" /></Form>\n');
  sf.edit.setProp(doc, [0], 'name', name);
  sf.edit.setProp(doc, [0, 0], 'name', name);
  return sf.parse(sf.serialize(doc)).children[0].props.name === name;
}

test('every block offered goes where the menu offers it, and reads back', () => {
  const doc = sf.parse('');
  sf.edit.insert(doc, [], 0, structuredClone(FORM_TEMPLATES.ContactForm));
  for (const name of FORM_MENU) sf.edit.insert(doc, [0], doc.children[0].children.length, withOwnNames(structuredClone(FORM_TEMPLATES[name]), doc, doc.children[0]));
  const again = sf.parse(sf.serialize(doc));
  assert.deepEqual(sf.toJSON(again), sf.toJSON(doc));
  assert.equal(again.children[0].children.length, 4 + FORM_MENU.length);
  for (const name of ['ContactForm', ...FORM_MENU]) assert.ok(FORM_PRESET_NAMES[name], name);
});

test('the contact form is name, e-mail, the message and the button', () => {
  const f = FORM_TEMPLATES.ContactForm;
  assert.deepEqual(f.children.map((c) => c.props.type ?? c.type), ['text', 'email', 'textarea', 'Submit']);
  assert.deepEqual(f.children.slice(0, 2).map((c) => c.props.autocomplete), ['name', 'email']);
  assert.ok(f.children.slice(0, 3).every((c) => c.props.required === 'true'));
});

test('a new form and a new field get names of their own', () => {
  assert.equal(uniqueName('contact', new Set()), 'contact');
  assert.equal(uniqueName('contact', new Set(['contact', 'contact-2'])), 'contact-3');
  const doc = sf.parse('<Form name="contact">\n  <Field type="email" name="email" label="a" />\n  <Field type="email" name="email-2" label="b" />\n</Form>\n<Form name="contact-2" />\n');
  assert.equal(withOwnNames(FORM_TEMPLATES.ContactForm, doc, doc).props.name, 'contact-3');
  assert.equal(withOwnNames(FORM_TEMPLATES.FieldEmail, doc, doc.children[0]).props.name, 'email-3');
  // In another form, the same name is its own.
  assert.equal(withOwnNames(FORM_TEMPLATES.FieldEmail, doc, doc.children[1]).props.name, 'email');
  assert.equal(FORM_TEMPLATES.FieldEmail.props.name, 'email', 'the template itself is not changed');
});

test('a name from a heading: its Latin letters and digits, or none (forms.md §2.1)', () => {
  assert.equal(nameFromWords('E-mail'), 'e-mail');
  assert.equal(nameFromWords('Company name'), 'company-name');
  assert.equal(nameFromWords('Ｃｏｍｐａｎｙ　Ｎａｍｅ'), 'company-name', 'full-width letters and space');
  assert.equal(nameFromWords('お名前（Name）'), 'name');
  assert.equal(nameFromWords('1. Your name'), 'your-name', 'a number before the first word is left out');
  assert.equal(nameFromWords('Q1 ご来場の目的'), 'q1');
  for (const none of ['お名前', 'ご希望の日時（例: 10/1 14時）', '', '　', null, undefined]) assert.equal(nameFromWords(none), null, String(none));
  const long = nameFromWords('Please write the name of your company or organization here');
  assert.ok(long.length <= NAME_MAX && !long.endsWith('-'), long);
  for (const name of ['e-mail', 'company-name', 'name', 'your-name', 'q1', long]) assert.ok(sourceTakes(name), name);
});

test('what a field\'s name is made from: heading, then autocomplete, then kind, else a number', () => {
  assert.equal(fieldNameBase({ type: 'text', label: 'Company', autocomplete: 'organization' }), 'company');
  assert.equal(fieldNameBase({ type: 'text', label: '会社名', autocomplete: 'organization' }), 'organization');
  assert.equal(fieldNameBase({ type: 'text', label: '郵便番号', autocomplete: 'postal-code' }), 'postal-code');
  assert.equal(fieldNameBase({ type: 'email', label: 'メールアドレス' }), 'email');
  assert.equal(fieldNameBase({ type: 'tel', label: '電話' }), 'tel');
  assert.equal(fieldNameBase({ type: 'textarea', label: 'ご質問' }), 'message');
  for (const type of ['text', 'select', 'checkbox']) assert.equal(fieldNameBase({ type, label: '項目' }), null, type);
  // Every autocomplete the schema has is a name the source takes.
  for (const v of field.attributes.find((a) => a.name === 'autocomplete').values) assert.ok(sourceTakes(fieldNameBase({ type: 'text', label: '項目', autocomplete: v })), v);
});

test('names of their own: numbered, kept when already one, cut to fit', () => {
  assert.equal(nameAmong(null, new Set()), 'field-1');
  assert.equal(nameAmong(null, new Set(['field-1', 'field-3'])), 'field-2');
  assert.equal(nameAmong('email', new Set(['email'])), 'email-2');
  // The name it has is kept when it is one of the base's and free (no change for nothing).
  assert.equal(nameAmong(null, new Set(['field-1']), 'field-4'), 'field-4');
  assert.equal(nameAmong('email', new Set(['email']), 'email-5'), 'email-5');
  assert.equal(nameAmong('email', new Set(), 'item'), 'email');
  assert.equal(nameAmong(null, new Set(), 'item'), 'field-1');
  const base = 'a'.repeat(NAME_MAX);
  const names = new Set([base]);
  for (let i = 0; i < 11; i++) names.add(nameAmong(base, names));
  assert.equal(names.size, 12);
  for (const name of names) assert.ok(name.length <= NAME_MAX && sourceTakes(name), name);
  assert.equal(uniqueName('contact', new Set(['contact'])), 'contact-2');
});

test('inserted, a form\'s fields and a field are named from what they say', () => {
  const doc = sf.parse('');
  const form = withOwnNames(structuredClone(FORM_TEMPLATES.ContactForm), doc, doc);
  assert.deepEqual(form.children.filter((c) => c.type === 'Field').map((c) => c.props.name), ['name', 'email', 'message']);
  sf.edit.insert(doc, [], 0, form);
  const names = FORM_MENU.filter((n) => n !== 'Submit').map((n) => {
    const node = withOwnNames(structuredClone(FORM_TEMPLATES[n]), doc, doc.children[0]);
    sf.edit.insert(doc, [0], doc.children[0].children.length, node);
    return node.props.name;
  });
  // Radio buttons, a group of check boxes, a date and a number (D26) are numbered as a select is.
  assert.deepEqual(names, ['field-1', 'email-2', 'tel', 'message-2', 'field-2', 'field-3', 'field-4', 'field-5', 'field-6', 'field-7']);
  assert.ok(sf.parse(sf.serialize(doc)));
});

test('a copy and a field moved into another form get names of their own; others are left', () => {
  assert.equal(copyName('email', new Set(['email'])), 'email-2');
  assert.equal(copyName('email-2', new Set(['email', 'email-2'])), 'email-3');
  assert.equal(copyName('field-1', new Set(['field-1', 'field-2'])), 'field-3');
  assert.equal(copyName('company', new Set(['email'])), 'company');
  assert.equal(copyName('address-level1', new Set(['address-level1'])), 'address-level1-2');
  const src = '<Section>\n  <Form name="contact">\n    <Field type="email" name="email" label="a" />\n    <Submit>送る</Submit>\n  </Form>\n</Section>\n';
  // A field copied in its form.
  let doc = sf.parse(src);
  sf.edit.insert(doc, [0, 0], 1, sf.toJSON(doc.children[0].children[0].children[0]));
  assert.deepEqual(namesToMend(doc, [0, 0, 1]), [{ path: [0, 0, 1], name: 'email-2' }]);
  // A section with a form, copied: the copy's form only; its fields stay as they were.
  doc = sf.parse(src);
  sf.edit.insert(doc, [], 1, sf.toJSON(doc.children[0]));
  const mend = namesToMend(doc, [1]);
  assert.deepEqual(mend, [{ path: [1, 0], name: 'contact-2' }]);
  for (const m of mend) sf.edit.setProp(doc, m.path, 'name', m.name);
  assert.equal(sf.serialize(doc), `${src}${src.replace('contact', 'contact-2')}`);
  assert.deepEqual(namesToMend(doc, [0]), [], 'nothing left to mend');
  // A block with no form in it, and one not there.
  assert.deepEqual(namesToMend(sf.parse('<Text>a</Text>\n'), [0]), []);
  assert.deepEqual(namesToMend(doc, [5]), []);
});

test('a name another has: a free one for it, and the names it may not have', () => {
  const doc = sf.parse('<Form name="a">\n  <Field type="text" name="x" label="1" />\n  <Field type="text" name="x" label="2" />\n  <Field type="text" name="y" label="3" />\n</Form>\n<Form name="a" />\n<Form name="b" />\n');
  assert.equal(freeName(doc, [0, 1]), 'x-2');
  assert.equal(freeName(doc, [0, 2]), null);
  assert.equal(freeName(doc, [1]), 'a-2');
  assert.equal(freeName(doc, [2]), null);
  assert.equal(freeName(doc, [9]), null);
  assert.deepEqual([...namesTaken(doc, [0, 2])].sort(), ['x']);
  assert.deepEqual([...namesTaken(doc, [2])], ['a']);
  assert.equal(namesTaken(sf.parse('<Text>a</Text>\n'), [0]), null);
});

test('a field named here follows its words until the page has it published', () => {
  const doc = sf.parse('<Form name="contact">\n  <Field type="text" name="field-1" label="項目" />\n  <Field type="text" name="company" label="会社" />\n</Form>\n');
  const form = doc.children[0];
  const [f1, f2] = form.children;
  const namedHere = new Set([fieldKey('contact', 'field-1'), fieldKey('contact', 'company')]);
  const live = new Set();
  assert.equal(followedName(form, f1, { ...f1.props, label: 'Company' }, { namedHere, live }), 'company-2', 'not the other field\'s');
  assert.equal(followedName(form, f1, { ...f1.props, label: '部署', autocomplete: 'organization' }, { namedHere, live }), 'organization');
  assert.equal(followedName(form, f1, { ...f1.props, label: '部署' }, { namedHere, live }), null, 'field-1 is already a number');
  assert.equal(followedName(form, f2, { ...f2.props, label: '部署' }, { namedHere, live }), 'field-2');
  // Read from the source (not named here), or on the published page: kept.
  assert.equal(followedName(form, f1, { ...f1.props, label: 'Company' }, { namedHere: new Set(), live }), null);
  assert.equal(followedName(form, f1, { ...f1.props, label: 'Company' }, { namedHere, live: nameKeys(doc) }), null);
  assert.deepEqual([...nameKeys(doc)], ['contact', fieldKey('contact', 'field-1'), fieldKey('contact', 'company')]);
});

test('a name typed after 「変更」: read as addresses are, or what is wrong', () => {
  assert.deepEqual(readName('  Company Name ', new Set()), { name: 'company-name' });
  assert.deepEqual(readName('ｉｎｑｕｉｒｙ_2', new Set()), { name: 'inquiry-2' });
  assert.deepEqual(readName('', new Set()), { problem: 'empty' });
  assert.deepEqual(readName('会社', new Set()), { problem: 'shape' });
  assert.deepEqual(readName('2nd', new Set()), { problem: 'shape' });
  assert.deepEqual(readName('a'.repeat(NAME_MAX + 1), new Set()), { problem: 'shape' });
  assert.deepEqual(readName('Email', new Set(['email'])), { problem: 'taken' });
  for (const p of ['empty', 'shape', 'taken']) for (const type of ['Form', 'Field']) assert.ok(nameProblemWords(p, type), `${p} ${type}`);
  assert.ok(sourceTakes(readName('  Company Name ', new Set()).name));
});

test('a publish refused for a form points to the form or its field', () => {
  const doc = sf.parse('<Section>\n  <Form name="contact">\n    <Field type="text" name="a" label="" />\n  </Form>\n</Section>\n');
  assert.deepEqual(problemPath(doc, { reason: 'form-invalid', problem: 'no-label', form: 'contact', field: 'a' }), [0, 0, 0]);
  assert.deepEqual(problemPath(doc, { reason: 'form-invalid', problem: 'no-submit', form: 'contact' }), [0, 0]);
  assert.deepEqual(problemPath(doc, { reason: 'form-invalid', problem: 'no-label', form: 'contact', field: 'gone' }), [0, 0]);
  assert.equal(problemPath(doc, { reason: 'form-invalid', problem: 'no-submit', form: 'other' }), null);
  assert.equal(problemPath(doc, { reason: 'form-invalid', problem: 'too-many-forms' }), null);
});

test('a select field\'s choices, one to a line', () => {
  assert.equal(choicesFromText('見学\n\n 出展 \r\nその他\n見学\n'), '見学|出展|その他');
  assert.equal(choicesFromText('a|b'), 'a｜b', 'a "|" typed is kept as the wide one');
  assert.equal(choicesFromText(' \n　\n'), null);
  assert.equal(textFromChoices('見学|出展'), '見学\n出展');
  assert.equal(textFromChoices(undefined), '');
  // What it gives is what the source takes.
  const doc = sf.parse('<Form name="a"><Field type="select" name="b" label="c" /></Form>\n');
  sf.edit.setProp(doc, [0, 0], 'options', choicesFromText('　東京　\n大阪|京都\nえ'));
  assert.equal(sf.serialize(doc), '<Form name="a"><Field type="select" name="b" label="c" options="東京|大阪｜京都|え" /></Form>\n');
});

test('the panel shows what a field\'s kind uses', () => {
  assert.ok(fieldAttrShown('select', 'options') && !fieldAttrShown('text', 'options'));
  assert.ok(!fieldAttrShown('checkbox', 'autocomplete') && fieldAttrShown('email', 'autocomplete') && fieldAttrShown('checkbox', 'label'));
  // D26: choices for radio buttons and a group of check boxes; no autocomplete for them, a date nor a
  // number (forms.md §2.2).
  for (const t of ['radio', 'checkboxes']) assert.ok(fieldAttrShown(t, 'options') && !fieldAttrShown(t, 'autocomplete'), t);
  for (const t of ['date', 'number']) assert.ok(!fieldAttrShown(t, 'options') && !fieldAttrShown(t, 'autocomplete') && fieldAttrShown(t, 'required'), t);
  // A group of check boxes may be required since 2026-12-13: the server checks "one at least" (forms.md §2.3).
  assert.ok(fieldAttrShown('checkboxes', 'required') && fieldAttrShown('radio', 'required'));
  // Ranges: a date's first and last day, a number's least, most and step; no other kind has them.
  for (const a of ['min', 'max']) assert.ok(fieldAttrShown('date', a) && fieldAttrShown('number', a) && !fieldAttrShown('text', a) && !fieldAttrShown('checkboxes', a), a);
  assert.ok(fieldAttrShown('number', 'step') && !fieldAttrShown('date', 'step') && !fieldAttrShown('text', 'step'));
});

test('a range\'s words for a date and for a number', () => {
  assert.equal(fieldAttrWords('date', 'min'), '選べる最初の日');
  assert.equal(fieldAttrWords('date', 'max'), '選べる最後の日');
  assert.equal(fieldAttrWords('number', 'min'), null);
  assert.equal(FORM_ATTRS.Field.min, '最小値');
  assert.equal(fieldAttrWords('text', 'label'), null);
  assert.ok(FORM_ATTRS.Field.step.includes('刻み') && FORM_ATTRS.Form.thanks === '送信後に表示するページ');
});

test('the pages a form may show after sending: the site\'s pages by id, not the header and footer', () => {
  const res = {
    ok: true,
    sitePages: [
      { id: 'top', title: 'トップ', path: 'index.html', published: true },
      { id: 'thanks', title: 'ありがとうございました', path: 'thanks.html', published: true },
      { id: 'draft', title: '', path: 'draft.html', published: false },
      { id: 'thanks-en', title: 'Thank you', path: 'en/thanks.html', published: true, lang: 'en', of: 'thanks' },
      { id: 'part-header', title: 'ヘッダー', path: 'x.html', published: true },
      { id: 'part-footer-en', title: 'Footer', path: 'y.html', published: true },
      { id: 42, title: 'x', path: 'z.html' },
    ],
  };
  assert.deepEqual(thanksChoices(res, ['ja', 'en']), [
    { value: '', label: '（「送信しました」と表示する決まったページ）' },
    { value: 'top', label: 'トップ' },
    { value: 'thanks', label: 'ありがとうございました' },
    { value: 'thanks-en', label: 'Thank you（英語）' },
    { value: 'draft', label: '/draft.html（未公開）' },
  ]);
  // A page chosen before that is not in the list now stays chosen, said so (the server shows the fixed page).
  assert.deepEqual(thanksChoices(res, ['ja'], 'gone').at(-1), { value: 'gone', label: '（見つからないページ：gone）', missing: true });
  assert.equal(thanksChoices(res, ['ja'], 'thanks').length, 5);
  assert.equal(thanksChoices({ ok: false }), null);
  assert.equal(thanksChoices(null), null);
});

test('every kind of field and every kind of autocomplete has its words', () => {
  for (const attr of ['type', 'autocomplete']) {
    const values = field.attributes.find((a) => a.name === attr).values;
    assert.deepEqual(Object.keys(FORM_VALUES[attr]).sort(), [...values].sort(), attr);
  }
});

test('a save refused for its contact form behind a front: the server\'s words, else the editor\'s', () => {
  const refused = { ok: false, reason: 'form-closed', message: 'このサイトでは、お問い合わせフォームを使えません。' };
  assert.equal(isFormClosed(refused), true);
  assert.equal(isFormClosed({ ok: false, reason: 'invalid' }), false);
  assert.equal(isFormClosed(null), false);
  assert.equal(formClosedWords(refused), refused.message);
  assert.equal(formClosedWords({ ok: false, reason: 'form-closed' }), FORM_CLOSED_WORDS);
  assert.equal(formClosedWords({ ok: false, reason: 'form-closed', message: '' }), FORM_CLOSED_WORDS);
});
