// node --test packages/editor/forms-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { choicesFromText, fieldAttrShown, FORM_CLOSED_WORDS, FORM_MENU, FORM_PRESET_NAMES, FORM_TEMPLATES, FORM_VALUES, formClosedWords, isFormClosed, textFromChoices, uniqueName, withOwnNames } from './forms-core.mjs';

const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
const sf = createSourceFormat(schema);
const field = schema.components.find((c) => c.name === 'Field');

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
