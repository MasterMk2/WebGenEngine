// Tests of reading Contact Form 7's forms into WebGenEngine's (docs/design/wp-plugin-data.md §2.9,
// D2a): the migration plugin's sample export (fixtures/wp-export/plugins/cf7.json) and the hand-made
// forms (fixtures/cf7/forms.json: every core tag, pipes, enclosing tags, unknown tags, [[x]], the old
// form, forms without headings) give the sources, reports, rules and candidates written here; every
// source reads back as itself and is one Form that publishing takes; no address made from what a
// visitor sends is ever a candidate; the limits hold on hostile input.
//
// WGE_CF7_CORE (a path beside this file) tests another copy of the core instead: how the broken copies
// of §2.9 were run.
//
// node --test packages/editor/cf7-core.test.mjs

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { readFile } from './wp-export-core.mjs';
import { checkRefs, checkRules } from './rules-core.mjs';
import { validAddress } from './inquiries-core.mjs';
import { nameAmong } from './forms-core.mjs';

const { classifyRecipient, CODES, convertCf7, identFrom, LIMITS, parseAtts, ruleSubject, scanForm, toImport } = await import(new URL(process.env.WGE_CF7_CORE ?? './cf7-core.mjs', import.meta.url));

const read = (p) => readFileSync(new URL(p, import.meta.url));
const schema = JSON.parse(read('../source/schema.json').toString('utf8'));
const fmt = createSourceFormat(schema);
// A cf7.json read as the export's checker reads it (it must take it).
function load(p) {
  const r = readFile('plugins/cf7.json', new Uint8Array(read(p)));
  assert.ok(r.ok, `${p}: ${r.why}`);
  return r.value;
}
const sample = load('../source/fixtures/wp-export/plugins/cf7.json');
const synthetic = load('../source/fixtures/cf7/forms.json');
const convert = (cf7) => convertCf7(cf7, { schema });
const one = (form, more = {}) => convert({ version: 1, plugin: '6.2.6', forms: [{ id: 1, title: 'テスト', slug: 'test', hash: 'abcdef0', shortcode: '', properties: { form, ...more } }] }).forms[0];
const codes = (f) => f.report.map((r) => r.code);
const has = (f, code, text) => f.report.some((r) => r.code === code && (text === undefined || r.text.includes(text)));

// (Characters written by their code points: none of them is in this file as itself.)
const WIDE_SPACE = String.fromCharCode(0x3000);
const REPLACEMENT = String.fromCharCode(0xfffd);
// Forms::strip: white space and wide spaces at either end.
const STRIP = new RegExp(`^[ \\t\\n\\r${WIDE_SPACE}]+|[ \\t\\n\\r${WIDE_SPACE}]+$`, 'g');

// What publishing refuses (Forms::publishProblem), counted again from the parsed source.
function publishProblems(source) {
  const doc = fmt.parse(source);
  assert.equal(doc.children.length, 1, 'one part');
  const form = doc.children[0];
  assert.equal(form.type, 'Form');
  const out = [];
  const fields = form.children.filter((c) => c.type === 'Field');
  for (const c of form.children) assert.ok(['Field', 'Submit', 'Text'].includes(c.type), c.type);
  if (fields.length === 0) out.push('no-fields');
  if (fields.length > 30) out.push('too-many-fields');
  if (!form.children.some((c) => c.type === 'Submit')) out.push('no-submit');
  const names = new Set();
  let most = 0;
  for (const f of fields) {
    if (names.has(f.props.name)) out.push('field-name-twice');
    names.add(f.props.name);
    if (f.props.label.replace(STRIP, '') === '') out.push('no-label');
    if (f.props.type === 'select' && (f.props.options ?? '') === '') out.push('no-choices');
    most += f.props.type === 'select' ? Math.max(...f.props.options.split('|').map((c) => [...c].length)) : f.props.type === 'checkbox' ? 2 : schema.forms.maxLength[f.props.type];
  }
  if (most > 10000) out.push('too-long');
  return out;
}
// Every form made: reads back as itself, is one Form, and what it reports agrees with its source.
function sound(result) {
  assert.equal(result.ok, true);
  for (const f of result.forms) {
    for (const r of f.report) assert.ok(CODES.includes(r.code), r.code);
    if (f.source === null) continue;
    assert.equal(fmt.serializeCanonical(fmt.parse(f.source)), f.source, `form ${f.id} reads back as itself`);
    assert.ok(new TextEncoder().encode(f.source).length <= LIMITS.sourceBytes);
    const problems = publishProblems(f.source);
    for (const p of problems.filter((x) => x !== 'too-long' && x !== 'no-fields')) assert.fail(`form ${f.id}: ${p}`);
    if (problems.includes('too-long')) assert.ok(has(f, 'cf7-publish', '10,000'), `form ${f.id} says too-long`);
    if (problems.includes('no-fields')) assert.ok(has(f, 'cf7-publish', '欄が無い'), `form ${f.id} says no-fields`);
  }
}

// ------------------------------------------------------------ the samples

test('the plugin\'s sample: the source of wp-plugin-data.md §2.3, the rule, the candidate', () => {
  const r = convert(sample);
  sound(r);
  const [f] = r.forms;
  assert.equal(f.source, [
    '<Form name="contact" aria-label="お問い合わせ">',
    '  <Field type="text" name="your-name" label="お名前" required="true" autocomplete="name" />',
    '  <Field type="email" name="your-email" label="メールアドレス" required="true" autocomplete="email" />',
    '  <Field type="text" name="your-subject" label="題名" required="true" />',
    '  <Field type="textarea" name="your-message" label="メッセージ本文 (任意)" />',
    '  <Submit>送信</Submit>',
    '</Form>',
    '',
  ].join('\n'));
  // Nothing fixed is left of "[_site_title] "[your-subject]"": the subject is the form's, not ticked.
  assert.deepEqual(f.rule, {
    rule: { id: 'wp-contact', label: 'お問い合わせの通知', enabled: true, on: { form: 'contact' }, do: [{ action: 'notify', subject: 'フォーム「お問い合わせ」の送信' }] },
    checked: false,
  });
  assert.deepEqual(f.recipients, [{ kind: 'admin', address: null, via: 'to' }]);
  assert.deepEqual(r.recipients, [{ kind: 'admin', address: null, forms: [50], checked: false }]);
  assert.deepEqual(codes(f).sort(), ['cf7-mail', 'cf7-mail', 'cf7-messages']);
  assert.ok(has(f, 'cf7-mail', '件名に送信内容'));
  assert.equal(f.mail2, null, 'the auto-reply was off');
  assert.equal(f.sentOk, 'ありがとうございます。メッセージは送信されました。');
  assert.deepEqual(toImport(r), [{ id: 50, hash: 'a1b2c3d', title: 'お問い合わせ', name: 'contact', source: f.source }]);
});

test('every core tag: kinds, choices, headings and what is reported', () => {
  const r = convert(synthetic);
  sound(r);
  const f = r.forms[0];
  assert.equal(f.name, 'all-tags');
  const shape = f.fields.map((x) => `${x.name}:${x.type}:${x.label}${x.required ? '*' : ''}`);
  assert.deepEqual(shape, [
    'your-name:text:お名前*', 'your-email:email:メールアドレス*', 'your-tel:tel:電話番号', 'your-site:text:ウェブサイト',
    'your-count:text:人数', 'your-score:text:満足度', 'your-date:text:希望日', 'your-topic:select:ご用件*',
    'your-department:select:担当部署', 'your-products:select:関心のある製品', 'your-gender:select:性別（任意）*',
    'your-areas-1:checkbox:デザイン', 'your-areas-2:checkbox:開発', 'your-areas-3:checkbox:運用', 'your-news:checkbox:お知らせを受け取る',
    'your-contact:select:連絡方法', 'your-subject:text:件名*', 'your-message:textarea:メッセージ本文*', 'your-consent:checkbox:利用規約に同意します*',
  ]);
  const doc = fmt.parse(f.source);
  const field = (name) => doc.children[0].children.find((c) => c.type === 'Field' && c.props.name === name);
  // The placeholder is the hint when there is a heading; a date gets its example.
  assert.equal(field('your-name').props.hint, '山田 太郎');
  assert.equal(field('your-name').props.autocomplete, 'name');
  assert.equal(field('your-date').props.hint, '例：2026-12-11');
  // Only the words before "|" are shown: the addresses after them are nowhere in the source.
  assert.equal(field('your-department').props.options, '営業|採用');
  assert.ok(!f.source.includes('sales@') && !f.source.includes('jobs@'));
  // first_as_label leaves the first value out; include_blank is the select's own "選んでください".
  assert.equal(field('your-products').props.options, '製品 A|製品 B');
  assert.equal(field('your-topic').props.options, '見積もり|取材|その他');
  // The words before the check boxes, and the link before the consent, are kept as Text.
  const texts = doc.children[0].children.filter((c) => c.type === 'Text');
  assert.equal(texts.length, 3);
  assert.deepEqual(texts[0].children.map((c) => c.type), ['text', 'Link', 'text']);
  assert.equal(texts[0].children[1].props.href, 'https://example.com/privacy/');
  assert.equal(texts[1].children[0].value, 'ご興味のある分野');
  assert.equal(texts[2].children[0].props.href, 'https://example.com/terms/');
  assert.equal(doc.children[0].children.at(-1).children[0].value, '送信する');
  const said = (code, name) => f.report.some((x) => x.code === code && x.name === name);
  for (const name of ['your-site', 'your-count', 'your-score', 'your-date', 'your-products', 'your-gender', 'your-areas', 'your-contact']) assert.ok(said('cf7-kind', name), name);
  assert.ok(said('cf7-option', 'your-areas'), 'checkbox* lost "at least one"');
  assert.ok(said('cf7-option', 'your-subject'), 'maxlength:300');
  assert.ok(f.report.some((x) => x.code === 'cf7-file' && x.strong && x.label === '添付ファイル'));
  assert.ok(f.report.some((x) => x.code === 'cf7-spam' && x.name === 'your-quiz' && x.label === 'クイズ'));
  assert.ok(f.report.some((x) => x.code === 'cf7-dropped' && x.text.includes('値：web')));
  assert.ok(has(f, 'cf7-dropped', '2 つ目'));
  assert.ok(f.report.some((x) => x.code === 'cf7-members' && x.strong));
  assert.ok(f.members);
  assert.ok(has(f, 'cf7-mail2'));
  assert.deepEqual(f.mail2, { subject: '[_site_title] お問い合わせを受け付けました', body: '[your-name] 様\nお問い合わせありがとうございました。' });
  assert.equal(f.sentOk, '送信しました。担当者からご連絡します。');
  for (const words of ['X-Mailer', 'ファイルを添付', 'HTML 形式', '件名に送信内容']) assert.ok(has(f, 'cf7-mail', words), words);
  assert.ok(!has(f, 'cf7-mail', 'Reply-To'), 'Reply-To was the first e-mail field');
});

test('the old form (p and br, "(必須)", watermark, 40/100, captcha, the acceptance before its words)', () => {
  const f = convert(synthetic).forms[1];
  assert.equal(f.name, 'contact-2', 'a slug of Japanese words: its number kept');
  assert.equal(f.source, [
    '<Form name="contact-2" aria-label="旧形式のフォーム">',
    '  <Field type="text" name="your-name" label="お名前" required="true" />',
    '  <Field type="email" name="your-email" label="メールアドレス" required="true" hint="you@example.com" />',
    '  <Field type="text" name="your-subject" label="題名" />',
    '  <Field type="textarea" name="your-message" label="メッセージ本文" />',
    '  <Field type="checkbox" name="accept-this-1" label="個人情報の取り扱いに同意します" required="true" />',
    '  <Submit>送信</Submit>',
    '</Form>',
    '',
  ].join('\n'));
  assert.ok(f.report.some((x) => x.code === 'cf7-spam' && x.tag === 'captchar' && x.label === '画像の文字を入力してください'));
  assert.ok(has(f, 'cf7-mail', 'Reply-To'), 'Reply-To named the subject');
  assert.deepEqual(f.rule.rule.do, [{ action: 'notify', subject: 'フォーム「旧形式のフォーム」の送信', fields: ['your-message'] }]);
  assert.equal(f.rule.checked, false);
  assert.deepEqual(f.recipients, [{ kind: 'address', address: 'web@example.com', via: 'to' }]);
  assert.equal(f.sentOk, null);
});

test('a form without headings: the placeholder, else the name (reported)', () => {
  const f = convert(synthetic).forms[2];
  assert.deepEqual(f.fields.map((x) => x.label), ['お名前', 'メールアドレス', 'your-tel', 'お問い合わせ内容（必須）']);
  assert.ok(f.report.some((x) => x.code === 'cf7-label' && x.name === 'your-tel'));
  assert.equal(f.report.filter((x) => x.code === 'cf7-label').length, 1);
  assert.match(f.source, /<Submit>送信<\/Submit>/);
  // The mail went to the sender's own address only: no candidate. Fixed words: ticked.
  assert.deepEqual(f.recipients, []);
  assert.ok(has(f, 'cf7-mail', '送信者の入力で宛先が決まる'));
  assert.deepEqual(f.rule, { rule: { id: 'wp-no-labels', label: '見出しの無いフォームの通知', enabled: true, on: { form: 'no-labels' }, do: [{ action: 'notify', subject: 'お問い合わせがありました' }] }, checked: true });
});

test('enclosing tags, unknown tags, [[x]], a refused name, script and javascript: links', () => {
  const f = convert(synthetic).forms[3];
  assert.equal(f.hash, null, 'a hash not of 7–40 hex digits is not sent');
  assert.deepEqual(toImport(convert(synthetic)).find((x) => x.id === 104).hash, null);
  const doc = fmt.parse(f.source);
  const words = doc.children[0].children.filter((c) => c.type === 'Text').map((t) => t.children.map((c) => c.value ?? c.children[0].value).join(''));
  assert.deepEqual(words, ['[text not-a-tag] は文字として表示されます。[Note] と [必須] も文字です。', '[text 1bad-name]', '囲んだ文', '危ないリンク']);
  assert.ok(!f.source.includes('Link'), 'javascript: is no link');
  assert.ok(!f.source.includes('alert'), 'a script\'s words are not the page\'s');
  // What [group] held is kept; the condition is reported once.
  assert.deepEqual(f.fields.map((x) => `${x.name}:${x.label}`), ['company:会社名', 'your-message:your-message', 'your-consent:案内を受け取らない']);
  assert.equal(f.report.filter((x) => x.code === 'cf7-condition').length, 1);
  assert.ok(f.report.some((x) => x.code === 'cf7-dropped' && x.tag === 'dynamictext'));
  assert.ok(f.report.some((x) => x.code === 'cf7-dropped' && x.tag === 'mytag'));
  assert.ok(has(f, 'cf7-literal', '[text 1bad-name]'));
  assert.ok(f.report.some((x) => x.code === 'cf7-option' && x.name === 'your-consent'), 'invert');
  assert.equal(f.fields[2].required, false, 'optional');
  assert.ok(has(f, 'cf7-publish', '送信ボタンが無い'));
  // skip_mail: no rule and no candidate.
  assert.equal(f.rule, null);
  assert.deepEqual(f.recipients, []);
  assert.ok(has(f, 'cf7-mail', 'skip_mail'));
});

test('all the forms: names, rule ids, candidates once, what goes to the server', () => {
  const r = convert(synthetic);
  assert.deepEqual(r.forms.map((f) => f.name), ['all-tags', 'contact-2', 'no-labels', 'wrapped']);
  const rules = r.forms.map((f) => f.rule?.rule).filter(Boolean);
  assert.equal(checkRules({ version: 1, rules }), null);
  // The rules name fields the forms have (FormRules::refs finds nothing to say but "not published").
  const forms = Object.fromEntries(r.forms.map((f) => [f.name, f.fields]));
  assert.deepEqual(checkRefs(rules, forms, []), []);
  assert.deepEqual(r.recipients.map((x) => `${x.kind}:${x.address}:${x.forms.join(',')}:${x.checked}`), [
    'address:info@example.com:101:false', 'admin:null:101:false', 'address:team@example.com:101:false', 'address:cc@example.com:101:false', 'address:web@example.com:102:false',
  ]);
  const sent = JSON.stringify(toImport(r));
  for (const k of toImport(r)) assert.deepEqual(Object.keys(k), ['id', 'hash', 'title', 'name', 'source']);
  // (you@example.com is a placeholder's words, shown as the field's hint: not an address of the mail.)
  for (const a of ['info@', 'sales@', 'jobs@', 'team@', 'cc@', 'web@', 'wordpress@', '[your-email]', '_site_admin_email']) assert.ok(!sent.includes(a), a);
});

// ------------------------------------------------------------ the parts

test('Contact Form 7\'s options and values (parse_atts)', () => {
  assert.deepEqual(parseAtts('your-name autocomplete:name placeholder "お名前"'), { options: ['your-name', 'autocomplete:name', 'placeholder'], values: ['お名前'] });
  assert.deepEqual(parseAtts(' menu "a|x@example.com"  \'b\' '), { options: ['menu'], values: ['a|x@example.com', 'b'] });
  assert.deepEqual(parseAtts(`${WIDE_SPACE}x${WIDE_SPACE}"y"`), { options: ['x'], values: ['y'] }, 'wide spaces are white space');
  assert.equal(parseAtts('x "a" b'), null, 'an option after a value');
  assert.equal(parseAtts('x ü'), null, 'a character options do not take');
  assert.equal(parseAtts('x "open'), null);
  assert.deepEqual(parseAtts(''), { options: [], values: [] });
});

test('what is a tag: registered or tag-shaped, [[x]], closings, the tag count', () => {
  const kinds = (s) => scanForm(s).tokens.map((t) => (t.k === 'tag' ? `tag:${t.type}` : t.k === 'text' ? `text:${t.s}` : t.k));
  assert.deepEqual(kinds('[text a][[email b]][Note][必須][1]'), ['tag:text', 'text:[email b][Note][必須][1]']);
  assert.deepEqual(kinds('[group g]x[text a][/group]'), ['tag:group', 'text:x', 'tag:text', 'end']);
  assert.equal(scanForm('[group g]x[/group]').tokens.length, 1, 'enclosing: what has no "[" in it');
  assert.deepEqual(kinds('[textarea m]default[/textarea]x'), ['tag:textarea', 'text:x']);
  assert.equal(scanForm('[textarea m]default[/textarea]').tokens[0].content, 'default');
  assert.deepEqual(kinds('[text]'), ['text:[text]'], 'no name: words, as Contact Form 7 leaves it');
  assert.deepEqual(scanForm('[text 9x]').literal, ['[text 9x]']);
  assert.deepEqual(kinds('<p>a<br/>b</p><label>c</label><a href="/x">d</a>'), ['break', 'text:a', 'br', 'text:b', 'break', 'label', 'text:c', 'label-end', 'a', 'text:d', 'a-end']);
  assert.equal(scanForm('[text a]'.repeat(LIMITS.tags)).over, false);
  assert.equal(scanForm('[text a]'.repeat(LIMITS.tags + 1)).over, true);
});

test('names of the source from Contact Form 7\'s', () => {
  assert.equal(identFrom('your-name'), 'your-name');
  assert.equal(identFrom('Your_Name.first:x'), 'your-name-first-x');
  assert.equal(identFrom('a__b'), 'a-b');
  assert.equal(identFrom('x'.repeat(31) + '-y'), 'x'.repeat(31), 'no hyphen left at the end');
  assert.equal(identFrom('お名前'), null);
  assert.equal(identFrom('旧形式-2', 'contact'), 'contact-2');
  assert.equal(identFrom('9a'), 'f-9a');
  for (const s of ['your-name', 'Your_Name.first:x', 'a__b', 'x'.repeat(40), '9a', '-_.:-a-']) {
    const name = identFrom(s);
    assert.doesNotThrow(() => fmt.parse(`<Form name="${name}" />`), name);
  }
});

test('recipients: only what is written out whole becomes a candidate', () => {
  const byCf7 = new Map([
    ['your-email', { tag: { pipes: false } }],
    ['dept', { tag: { pipes: true } }],
  ]);
  const kind = (s) => classifyRecipient(s, byCf7);
  assert.deepEqual(kind('info@example.com'), { kind: 'address', address: 'info@example.com' });
  assert.deepEqual(kind(' 営業 <sales@example.com> '), { kind: 'address', address: 'sales@example.com' });
  assert.deepEqual(kind('[_site_admin_email]'), { kind: 'admin' });
  assert.deepEqual(kind('管理者 <[ _site_admin_email ]>'), { kind: 'admin' });
  assert.equal(kind('[your-email]').kind, 'input');
  assert.equal(kind('[_raw_your-email]').kind, 'input');
  assert.equal(kind('[dept]').kind, 'pipe');
  assert.equal(kind('[_raw_dept]').kind, 'pipe');
  assert.equal(kind('[not-in-the-form]').kind, 'input', 'a field the form does not have now');
  assert.equal(kind('[your-name]@example.com').kind, 'input', 'an address made from a field');
  assert.equal(kind('sales+[dept]@example.com').kind, 'pipe');
  assert.equal(kind('[_post_author_email]').kind, 'special');
  assert.equal(kind('[_site_admin_email]x').kind, 'special');
  assert.equal(kind('x@[example].com').kind, 'input');
  assert.equal(kind('x]@example.com').kind, 'invalid');
  assert.equal(kind('not-an-address').kind, 'invalid');
  assert.equal(kind('ｉｎｆｏ＠example.com').kind, 'invalid', 'wide letters are not read as narrow');
  assert.equal(kind('a@b').kind, 'invalid');
  // Every candidate is an address the server sends to.
  const f = convert(synthetic).forms[0];
  for (const c of f.recipients) if (c.kind === 'address') assert.ok(validAddress(c.address));
});

test('a recipient in the form\'s own mail: To, Cc, Bcc; pipes; repeats once', () => {
  const f = one('<label>部署 [select dept "営業|sales@example.com" "採用|jobs@example.com"]</label> [email your-email] [submit]', {
    mail: { recipient: '[dept], Sales@Example.com, sales@example.com', additional_headers: 'cc: [your-email]\nBCC: boss@example.com\nReply-To: [your-email]', subject: 'x', body: '' },
  });
  assert.deepEqual(f.recipients, [{ kind: 'address', address: 'Sales@Example.com', via: 'to' }, { kind: 'address', address: 'boss@example.com', via: 'bcc' }]);
  assert.ok(has(f, 'cf7-mail', '振り分け'));
  assert.ok(has(f, 'cf7-mail', '送信者の入力'));
  assert.ok(!has(f, 'cf7-mail', 'Reply-To'));
  assert.ok(!JSON.stringify(toImport(convert({ forms: [{ id: 1, title: 't', properties: { form: '[select dept "営業|sales@example.com"]', mail: { recipient: '[dept]' } } }] }))).includes('sales@'));
  // The auto-reply's recipient is never a candidate.
  const g = one('[email e] [submit]', { mail: { recipient: '', subject: 'x', body: '' }, mail_2: { active: true, recipient: 'reply@example.com', subject: 's', body: 'b' } });
  assert.deepEqual(g.recipients, []);
});

test('the rule\'s subject: tags out, empty quotes out, the form\'s words when nothing is left', () => {
  assert.deepEqual(ruleSubject('[_site_title] "[your-subject]"', 'お問い合わせ'), { subject: 'フォーム「お問い合わせ」の送信', fixed: false });
  assert.deepEqual(ruleSubject('[_site_title] お問い合わせ：[your-subject]', 'x'), { subject: 'お問い合わせ', fixed: true });
  assert.deepEqual(ruleSubject('【[_site_title]】資料請求 - [your-name] 様', 'x'), { subject: '資料請求 - 様', fixed: true });
  assert.deepEqual(ruleSubject('「 [your-subject] 」（[your-name]）', 'x'), { subject: 'フォーム「x」の送信', fixed: false });
  assert.deepEqual(ruleSubject('— : —', 'x'), { subject: 'フォーム「x」の送信', fixed: false });
  assert.equal(ruleSubject('あ'.repeat(100), 'x').subject, 'あ'.repeat(60));
  // 60 characters at most, as the rules take (51 of the title and 「フォーム「」の送信」; the review of D2c).
  assert.equal(ruleSubject('', 'い'.repeat(100)).subject, `フォーム「${'い'.repeat(51)}」の送信`);
  assert.equal(checkRules({ version: 1, rules: [{ id: 'x', label: 'x', enabled: true, on: { form: 'x' }, do: [{ action: 'notify', subject: ruleSubject('', 'い'.repeat(100)).subject }] }] }), null);
  assert.equal(ruleSubject('a\u0000b\r\nc', 'x').subject, 'ab c');
});

test('the rule: the fields its body named, all of them left out; ids of their own', () => {
  const mail = (body) => ({ mail: { recipient: '', subject: 'S', body } });
  assert.deepEqual(one('[text a] [checkbox b "x" "y"] [text c] [submit]', mail('[a] [_raw_b]')).rule.rule.do[0].fields, ['a', 'b-1', 'b-2']);
  assert.equal(one('[text a] [text c] [submit]', mail('[a]\n[c]')).rule.rule.do[0].fields, undefined, 'all: left out');
  assert.deepEqual(one('[text a] [submit]', mail('nothing')).rule.rule.do[0].fields, []);
  assert.equal(one('[text a] [submit]', { mail: { active: false, subject: 'S' } }).rule, null, 'mail off');
  assert.equal(one('[submit]', mail('')).rule, null, 'no field');
  // Two forms of one name: their own names and rule ids.
  const r = convert({ forms: [1, 2, 3].map((id) => ({ id, title: 'x'.repeat(80), slug: 'contact', properties: { form: '[text a]', mail: { subject: 'S' } } })) });
  assert.deepEqual(r.forms.map((f) => f.name), ['contact', 'contact-2', 'contact-3']);
  assert.deepEqual(r.forms.map((f) => f.rule.rule.id), ['wp-contact', 'wp-contact-2', 'wp-contact-3']);
  assert.equal(r.forms[0].rule.rule.label, `${'x'.repeat(37)}の通知`);
  assert.equal(checkRules({ version: 1, rules: r.forms.map((f) => f.rule.rule) }), null);
  const long = convert({ forms: [{ id: 1, slug: 'a'.repeat(40), properties: { form: '[text a]', mail: {} } }] }).forms[0];
  assert.equal(long.rule.rule.id, `wp-${'a'.repeat(29)}`);
  assert.equal(long.rule.rule.label, `${long.name}の通知`, 'no title: the name');
});

test('headings: <label>, the words before, the first value, the placeholder, the name', () => {
  const labels = (form) => one(form).fields.map((f) => f.label);
  assert.deepEqual(labels('<label>お名前 *<br>[text* a]</label>'), ['お名前']);
  assert.deepEqual(labels('<p>お名前 <span class="req">必須</span><br>[text* a]</p>'), ['お名前']);
  assert.deepEqual(labels('<p>Name (Required)<br>[text* a]</p>'), ['Name']);
  assert.deepEqual(labels('<p>任意の欄（任意）<br>[text a]</p>'), ['任意の欄（任意）']);
  assert.deepEqual(labels('<p>(必須)<br>[text* a placeholder "お名前"]</p>'), ['お名前'], 'only a mark: the next');
  assert.deepEqual(labels('[select s first_as_label "選んでください" "a" "b"]'), ['選んでください']);
  assert.deepEqual(labels('お名前 [text a] メール [email b]'), ['お名前', 'メール']);
  assert.deepEqual(labels('<label>[text a]</label>'), ['a']);
  // An acceptance's words: what it encloses, else its first value, else the words after it.
  assert.deepEqual(labels('[acceptance a "同意します"] [acceptance b]はい[/acceptance] <p>[acceptance c] 後ろの文</p>'), ['同意します', 'はい', '後ろの文']);
  // Names: Contact Form 7's, made the source's, each its own in the form.
  assert.deepEqual(one('[text a] [text a] [text a_b] [text a-b] [text A.B] [submit]').fields.map((f) => f.name), ['a', 'a-2', 'a-b', 'a-b-2', 'a-b-3']);
  const long = one(`<label>${'あ'.repeat(250)} [text a]</label>`);
  assert.equal(long.fields[0].label, 'あ'.repeat(200));
  assert.ok(has(long, 'cf7-cut'));
});

test('words: a paragraph each, links kept only where the source takes them, 2,000 at most', () => {
  const f = one('<p>a <a href=" https://example.com/x ">b</a> <a href="mailto:x@example.com">c</a> <a href="vbscript:x">d</a> <a>e</a></p>\n\n二つ目の\n段落\n\n[text a]');
  const doc = fmt.parse(f.source);
  const texts = doc.children[0].children.filter((c) => c.type === 'Text');
  assert.equal(texts.length, 2);
  assert.deepEqual(texts[0].children.map((c) => (c.type === 'Link' ? `<${c.props.href}>` : c.value)), ['a ', '<https://example.com/x>', ' ', '<mailto:x@example.com>', ' d e']);
  assert.equal(texts[1].children[0].value, '二つ目の段落', 'a line break between wide characters goes');
  const long = one(`<p>${'い'.repeat(2500)}</p>[text a]`);
  assert.equal(fmt.parse(long.source).children[0].children[0].children[0].value.length, 2000);
  assert.ok(has(long, 'cf7-cut'));
});

// ------------------------------------------------------------ the limits

test('publishing\'s limits: 30 fields, check boxes made a select, choices, the total, no submit', () => {
  const thirty = Array.from({ length: 32 }, (_, i) => `[text f${i}]`).join('\n');
  const f = one(`${thirty} [submit]`);
  assert.equal(f.fields.length, 30);
  assert.ok(has(f, 'cf7-publish', 'f30、f31'));
  // 28 fields and a check box of 5 choices: it becomes a select (from the last such).
  const g = one(`${Array.from({ length: 28 }, (_, i) => `[text f${i}]`).join(' ')} [checkbox x "a" "b" "c" "d" "e"] [checkbox y "p" "q"] [submit]`);
  // 28 + 5 + 2 = 35: y becomes a select (34), then x (30).
  assert.deepEqual(g.fields.slice(28).map((x) => `${x.name}:${x.type}`), ['x:select', 'y:select']);
  assert.equal(g.fields.length, 30);
  const k = one(`${Array.from({ length: 26 }, (_, i) => `[text f${i}]`).join(' ')} [checkbox x "a" "b" "c"] [checkbox y "p" "q"] [submit]`);
  // 26 + 3 + 2 = 31: only y becomes a select.
  assert.deepEqual(k.fields.slice(26).map((x) => `${x.name}:${x.type}`), ['x-1:checkbox', 'x-2:checkbox', 'x-3:checkbox', 'y:select']);
  assert.ok(g.report.some((x) => x.code === 'cf7-kind' && x.text.includes('30 個を超える')));
  const many = Array.from({ length: 31 }, (_, i) => `"c${i}"`).join(' ');
  assert.equal(one(`[select s ${many}]`).fields[0].type, 'text');
  assert.ok(has(one(`[select s ${many}]`), 'cf7-kind', '30 個を超える'));
  assert.equal(one(`[radio r "${'x'.repeat(101)}"]`).fields[0].type, 'text');
  assert.equal(one('[select s data:prefectures]').fields[0].type, 'text');
  assert.equal(one('[select s "a" "a" " b "]').source.includes('options="a|b"'), true, 'repeats once, no spaces');
  assert.ok(has(one('[textarea a] [textarea b] [textarea c] [submit]'), 'cf7-publish', '10,000'));
  assert.ok(has(one('<p>words only</p>'), 'cf7-publish', '欄が無い'));
  assert.ok(has(one('[checkbox c]'), 'cf7-dropped', '選択肢の無い'));
});

test('the size limits: forms, a form\'s characters and tags', () => {
  const forms = Array.from({ length: LIMITS.forms + 3 }, (_, i) => ({ id: i + 1, title: `f${i}`, properties: { form: '[text a]' } }));
  const r = convert({ forms });
  assert.equal(r.forms.length, LIMITS.forms);
  assert.deepEqual(r.skipped.map((s) => s.id), [LIMITS.forms + 1, LIMITS.forms + 2, LIMITS.forms + 3]);
  const big = one('x'.repeat(LIMITS.formChars + 1));
  assert.equal(big.source, null);
  assert.ok(has(big, 'cf7-unread'));
  assert.equal(one('x'.repeat(LIMITS.formChars - 10) + '[text a]').source !== null, true);
  const tags = one('[text a]'.repeat(LIMITS.tags + 1));
  assert.equal(tags.source, null);
  assert.ok(has(tags, 'cf7-unread'));
  assert.deepEqual(toImport(convert({ forms: [{ id: 1, properties: { form: '[text a]'.repeat(LIMITS.tags + 1) } }] })), []);
});

test('hostile input: not trusted, no prototype reached, forward reading', () => {
  // The export's checker refuses "__proto__"; the core does not rely on it.
  const cf7 = JSON.parse('{"forms":[{"id":1,"title":"t","__proto__":{"x":1},"properties":{"__proto__":{"polluted":1},"form":"[text constructor] [text toString] [text __proto__] [submit]","mail":{"recipient":"[constructor], [toString]","subject":"[constructor]","body":"[constructor] [toString] [hasOwnProperty]","__proto__":{"recipient":"evil@example.com"}}}}]}');
  const r = convert(cf7);
  sound(r);
  const f = r.forms[0];
  assert.deepEqual(f.fields.map((x) => x.name), ['constructor', 'tostring']);
  assert.ok(has(f, 'cf7-literal', '__proto__'), 'not a name Contact Form 7 takes');
  assert.deepEqual(f.recipients, []);
  assert.deepEqual(f.rule.rule.do[0].fields, undefined, 'both named: all');
  assert.equal({}.polluted, undefined);
  assert.equal({}.x, undefined);
  // Not of the shape at all.
  for (const bad of [null, 1, 'x', [], {}, { forms: {} }]) assert.equal(convert(bad).ok, false);
  const odd = convert({ forms: [null, 1, 'x', { id: 0 }, { id: 2.5 }, { id: 7, properties: { form: 5, mail: 'x', messages: [] } }, { id: 7, properties: {} }] });
  assert.equal(odd.forms.filter((x) => x.source !== null).length, 1);
  assert.ok(odd.forms.slice(0, 5).every((x) => has(x, 'cf7-unread')));
  assert.ok(has(odd.forms[6], 'cf7-unread', '同じ番号'));
  // Characters the page may not hold: control characters, a CR written as an entity, lone surrogates.
  const g = one('<label>a\u0001&#13;b&#0;\ud800c &#x1F600;</label>[text x "v"] <p>\u0007&#xD800;z</p>');
  sound({ ok: true, forms: [g] });
  assert.equal(g.fields[0].label, `a b${REPLACEMENT}${REPLACEMENT}c \u{1F600}`, '&#0; and the lone surrogate');
  // Entities are read before control characters are left out.
  assert.deepEqual(one('<label>x&#1;y&#x7F;z&#x85;w</label>[text q] <p>a&#8;b</p>').fields[0].label, 'xyzw');
  assert.match(one('<p>a&#8;b</p>[text q]').source, /<Text>ab<\/Text>/);
  const sent = JSON.stringify(toImport({ ok: true, forms: [g] }));
  assert.ok(sent.includes('\u{1F600}') && !/[\ud800-\udbff](?![\udc00-\udfff])|(?<![\ud800-\udbff])[\udc00-\udfff]|\\ud[89a-f]/i.test(sent), 'no lone surrogate goes to the server');
  // Quotes, ampersands and angle brackets are written by the source's writer.
  const h = one('<label>a "b" &amp; <c> &lt;d&gt;</label>[text x] [submit "<送>&"]');
  sound({ ok: true, forms: [h] });
  assert.equal(h.fields[0].label, 'a "b" & <d>');
});

test('hostile input: the readers go forward once', () => {
  const n = 64800;
  const cases = [
    '[a'.repeat(n / 2), '[a '.repeat(n / 3), '[text a "'.repeat(n / 9), '[['.repeat(n / 2), '<a'.repeat(n / 2), '<a '.repeat(n / 3), '<p x'.repeat(n / 4),
    '<!--' + 'x'.repeat(n), '<script>' + '<'.repeat(n), '&#'.repeat(n / 2), `[text a ${'"x" '.repeat(n / 4)}]`, `<a href="${'"'.repeat(n)}">`, '\n\n'.repeat(n / 2), '<label>'.repeat(n / 7),
  ];
  for (const form of cases) {
    assert.ok(form.length <= LIMITS.formChars);
    const t = performance.now();
    const f = one(form);
    const ms = performance.now() - t;
    // Each takes some milliseconds here (Node 22, 20 at most); a reader that went back over the input
    // took 300 ms to seconds ("[a " and "<a" in §2.9's broken copies).
    assert.ok(ms < 300, `${form.slice(0, 12)}…: ${ms.toFixed(0)} ms`);
    if (f.source !== null) sound({ ok: true, forms: [f] });
  }
});

test('the report\'s words: sentences of the screen\'s words (wording.md)', () => {
  const r = convert(synthetic);
  const all = [...convert(sample).forms, ...r.forms, one('[select s data:x] [radio r "a"] [number n] [checkbox c "a" "b"] [file f] [stripe] [textarea t maxlength:5000] [email e maxlength:300] [tel t2 maxlength:40]')].flatMap((f) => f.report);
  for (const x of all) {
    assert.match(x.text, /。$/, x.text);
    for (const banned of ['足す', '外す', '外し', '消す', '確かめ', '打つ', '書き出', '取り込', '写す', '写し', '下見', '名札', '中身']) assert.ok(!x.text.includes(banned), `${banned}: ${x.text}`);
  }
});

// What the server is sent (D2b, wp-plugin-data.md §2.10): fixtures/cf7/import.json is what toImport
// gives for the two cf7.json above, so that test-wp-import.php takes in the core's own output; and the
// server names a form's second copy on a page as nameAmong does (fixtures/cf7/names.json, read there too).
test('the forms the server is sent, and the names it gives, are the core\'s and the editor\'s', () => {
  const sent = JSON.parse(read('../source/fixtures/cf7/import.json').toString('utf8'));
  assert.deepEqual(sent, [...toImport(convert(sample)), ...toImport(convert(synthetic))]);
  for (const c of JSON.parse(read('../source/fixtures/cf7/names.json').toString('utf8'))) {
    assert.equal(nameAmong(c.base, new Set(c.taken)), c.name, JSON.stringify(c));
  }
});

// The security review of D2b (wp-plugin-data.md §2.11): a form of very many small pieces (each
// paragraph a Text) was made, and the server kept its tree whole (some 670 bytes a component): 32 of
// "<p>a</p>" x 3,000 ran 128M out. One form is LIMITS.parts components at most, the Form and the
// Submit added counted (the server refuses more: ImportForms::MAX_PARTS).
test('one form is LIMITS.parts components at most', () => {
  assert.equal(LIMITS.parts, 1000);
  const parts = (src) => (src.match(/<[A-Z]/g) ?? []).length;
  const most = one('<p>a</p>'.repeat(LIMITS.parts - 2));
  assert.notEqual(most.source, null);
  assert.equal(parts(most.source), LIMITS.parts);
  for (const n of [LIMITS.parts - 1, 3000]) {
    const f = one('<p>a</p>'.repeat(n));
    assert.equal(f.source, null, `${n} paragraphs`);
    assert.ok(has(f, 'cf7-unread'), `${n} paragraphs: ${codes(f)}`);
  }
});
