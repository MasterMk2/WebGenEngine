// What the editor knows of contact forms (docs/design/forms.md, rendering.md §7.15), apart from the
// DOM so that node can test it: the blocks offered in the menu, names that stay their own in a page
// and in a form, and the choices of a select field written one to a line.

/** The words for a field's kinds and the like, by attribute (editor.mjs's VALUES_OF). */
export const FORM_VALUES = {
  type: { text: '1 行', email: 'メールアドレス', tel: '電話番号', textarea: '複数行', select: '選択', checkbox: 'チェックボックス' },
  required: { true: '必須にする' },
  autocomplete: {
    name: '氏名', 'family-name': '姓', 'given-name': '名', organization: '会社・団体の名前', email: 'メールアドレス', tel: '電話番号',
    'postal-code': '郵便番号', 'address-level1': '都道府県', 'address-level2': '市区町村', 'address-line1': '住所（番地まで）', 'address-line2': '住所（建物名など）',
  },
};

/** The names of the form's blocks and their attributes (editor.mjs's NAMES and ATTRS_OF). */
export const FORM_NAMES = { Form: 'お問い合わせフォーム', Field: '欄', Submit: '送信ボタン' };
export const FORM_ATTRS = {
  Form: { name: '識別名（英小文字・数字・ハイフン。お問い合わせ一覧に表示）', 'aria-label': 'フォームの名前（読み上げ用）' },
  Field: {
    type: '欄の種類', name: '識別名（英小文字・数字・ハイフン）', label: '見出し', required: '必須', autocomplete: '自動入力の種類',
    options: '選択肢（1 行に 1 つ）', hint: '補足説明（見出しの下に表示）',
  },
};

const field = (type, name, label, more = {}) => ({ type: 'Field', props: { type, name, label, ...more } });

/**
 * A save or a publish refused for a contact form, where nothing takes what a form sends (behind a
 * front, forms.md §8: 422 "form-closed"), and the words to show: the server's, else these.
 */
export const isFormClosed = (res) => res?.reason === 'form-closed';
export const FORM_CLOSED_WORDS = 'このサイトでは、お問い合わせフォームを使えません。フォーム（欄と送信ボタンも）を削除すると保存できます。書いた内容はこの画面に残っています。';
export function formClosedWords(res) {
  return typeof res?.message === 'string' && res.message !== '' ? res.message : FORM_CLOSED_WORDS;
}

/** The blocks offered in the insert menu, by the menu's own names. */
export const FORM_TEMPLATES = {
  // The template the task asks for: name, e-mail, the message, and the button.
  ContactForm: { type: 'Form', props: { name: 'contact' }, children: [
    field('text', 'name', 'お名前', { required: 'true', autocomplete: 'name' }),
    field('email', 'email', 'メールアドレス', { required: 'true', autocomplete: 'email' }),
    field('textarea', 'message', 'お問い合わせの内容', { required: 'true' }),
    { type: 'Submit', props: {}, children: [{ type: 'text', value: '送信する' }] },
  ] },
  FieldText: field('text', 'item', '項目'),
  FieldEmail: field('email', 'email', 'メールアドレス', { autocomplete: 'email' }),
  FieldTel: field('tel', 'tel', '電話番号', { autocomplete: 'tel' }),
  FieldTextarea: field('textarea', 'message', '内容'),
  FieldSelect: field('select', 'choice', '種類', { options: '選択肢 1|選択肢 2' }),
  FieldCheckbox: field('checkbox', 'agree', '個人情報の扱いに同意する', { required: 'true' }),
  Submit: { type: 'Submit', props: {}, children: [{ type: 'text', value: '送信する' }] },
};
export const FORM_PRESET_NAMES = {
  ContactForm: 'お問い合わせフォーム', FieldText: '欄（1 行）', FieldEmail: '欄（メールアドレス）', FieldTel: '欄（電話番号）',
  FieldTextarea: '欄（複数行）', FieldSelect: '欄（選択）', FieldCheckbox: '欄（チェック）', Submit: '送信ボタン',
};
/** The menu's group of a form's own blocks (shown in a form only: the schema's "parents"). */
export const FORM_MENU = ['FieldText', 'FieldEmail', 'FieldTel', 'FieldTextarea', 'FieldSelect', 'FieldCheckbox', 'Submit'];

// The names a name must not be: those taken, as "base", "base-2", "base-3"...
export function uniqueName(base, taken) {
  if (!taken.has(base)) return base;
  for (let i = 2; ; i++) {
    const name = `${base}-${i}`;
    if (!taken.has(name)) return name;
  }
}

function all(node, type) {
  return [...(node.type === type ? [node] : []), ...(node.children ?? []).flatMap((c) => all(c, type))];
}

/**
 * The block to insert, its names made its own: a new form's among the page's forms, a new field's
 * among the fields of the form it goes in (forms.md §2: the server refuses a page where they repeat).
 */
export function withOwnNames(node, doc, parent) {
  if (node.type === 'Form') return { ...node, props: { ...node.props, name: uniqueName(node.props.name, new Set(all(doc, 'Form').map((f) => f.props.name))) } };
  if (node.type === 'Field' && parent?.type === 'Form') return { ...node, props: { ...node.props, name: uniqueName(node.props.name, new Set(all(parent, 'Field').map((f) => f.props.name))) } };
  return node;
}

/** Which attributes of a field the panel shows for its kind: choices for a select only, and no autocomplete for a check box. */
export function fieldAttrShown(type, attr) {
  if (attr === 'options') return type === 'select';
  if (attr === 'autocomplete') return type !== 'checkbox';
  return true;
}

/** A select field's choices, one to a line, as the source writes them ("a|b"); null for none. */
export function choicesFromText(text) {
  const seen = new Set();
  for (const line of text.split(/\r?\n/)) {
    // "|" separates choices in the source, so one typed is kept as the wide one.
    const item = line.replace(/\|/g, '｜').replace(/^[ \t　]+|[ \t　]+$/g, '');
    if (item !== '') seen.add(item);
  }
  return seen.size === 0 ? null : [...seen].join('|');
}

/** The other way: one choice to a line. */
export function textFromChoices(value) {
  return value ? value.split('|').join('\n') : '';
}
