// Tests of Contact Form 7 on the screen of the migration plugin's zip (cf7-import-core.mjs, wp-plugin-data.md
// D2c): what goes with which WXR file, the server's report taken together, the rules proposed (their
// on.form the server's name, their ids past those there) and the recipients chosen.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { toImport } from './cf7-core.mjs';
import {
  ADMIN_NOTE, cf7Of, fieldRows, formsAcross, formsBytes, formsSummary, isFormsRefusal, mentionsCf7, notifyAfter, notifyOff, placeOf, RECIPIENT_NOTE, recipientChoices, rulePlans, rulesThere, rulesToSave,
} from './cf7-import-core.mjs';
import { wxrBody, wxrSends } from './classic-import-core.mjs';
import { checkRules } from './rules-core.mjs';

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const schema = JSON.parse(read('../source/schema.json'));
const P0 = JSON.parse(read('../source/fixtures/wp-export/plugins/cf7.json'));
const SYNTH = JSON.parse(read('../source/fixtures/cf7/forms.json'));
const enc = (s) => new TextEncoder().encode(s);

// The server's report of one WXR file's forms (§2.10), as the import answers it.
const report = (items) => ({ forms: { sent: items.length, placed: 0, notPlaced: 0, missing: 0, items } });
const item = (id, name, pages = [], more = {}) => ({ id, title: `題${id}`, name, known: false, placed: pages.length, pages: pages.map((p) => ({ id: p, title: `ページ ${p}`, name })), notPlaced: 0, notPlacedPages: [], ...more });

test('plugins/cf7.json converted once; only toImport goes to the server; none, or one that cannot be read, said', () => {
  const c = cf7Of({ plugins: { cf7: P0 } }, schema);
  assert.equal(c.ok, true);
  assert.deepEqual(c.send, toImport(c));
  assert.deepEqual(Object.keys(c.send[0]).sort(), ['hash', 'id', 'name', 'source', 'title']);
  assert.equal(cf7Of({ plugins: {} }, schema), null);
  assert.equal(cf7Of({ plugins: { cf7: { forms: 'x' } } }, schema).ok, false);
});

test('the forms go only with the WXR files that name Contact Form 7, and count against the limit with them', () => {
  assert.equal(mentionsCf7(enc('<p>[contact-form-7 id="50" title="x"]</p>')), true);
  assert.equal(mentionsCf7(enc('<!-- wp:contact-form-7/contact-form-selector {"id":50} /-->')), true);
  assert.equal(mentionsCf7(enc('contact-form-6 contact form 7 contact-form-')), false);
  assert.equal(mentionsCf7(new Uint8Array(0)), false);
  const c = cf7Of({ plugins: { cf7: SYNTH } }, schema);
  const files = new Map([['content/wxr-001.xml', enc('<p>[contact-form-7 id="101"]</p>')], ['content/wxr-002.xml', enc('<p>本文だけ</p>')]]);
  const checked = { wxr: ['content/wxr-001.xml', 'content/wxr-002.xml'], files, links: null, plugins: { yoast: null } };
  const sends = wxrSends(checked, 1e9, c.send);
  assert.deepEqual(sends.items.map((i) => i.forms === null ? null : i.forms.length), [4, null]);
  const body = wxrBody('x.zip', sends.items[0], 'QUJD', sends.extras, true);
  assert.deepEqual(body.forms, c.send);
  assert.ok(!('forms' in wxrBody('x.zip', sends.items[1], 'QUJD', sends.extras, true)), 'no forms key without them (the server takes the body as before)');
  // The limit: the file with the forms is too large, the other is not.
  const limit = files.get('content/wxr-001.xml').length + formsBytes(c.send) - 1;
  assert.deepEqual(wxrSends(checked, limit, c.send).tooLarge, ['content/wxr-001.xml']);
  assert.deepEqual(wxrSends(checked, 1e9, []).items.map((i) => i.forms), [null, null]);
});

test('the server\'s report taken together across the files: the last name, the pages each once, before', () => {
  const across = formsAcross([
    report([item(101, 'all-tags', ['p1']), item(102, 'contact-2')]),
    // (A name remembered that another page has now: a new name, the one before said; not known.)
    report([item(101, 'all-tags', ['p1', 'p2']), item(102, 'contact-3', [], { before: 'contact-2' })]),
  ]);
  assert.deepEqual(across.get(101).pages.map((p) => p.id), ['p1', 'p2']);
  assert.deepEqual([across.get(102).name, across.get(102).before, across.get(102).known, across.get(102).pages], ['contact-3', 'contact-2', false, []]);
  const c = cf7Of({ plugins: { cf7: SYNTH } }, schema);
  assert.equal(formsSummary(c, across), 'お問い合わせフォーム（Contact Form 7）：4 件。1 件はページに置かれます（2 ページ）。3 件はどのページにも置かれません。');
  assert.equal(formsSummary(null, across), '');
  const rows = fieldRows(c.forms[0]);
  assert.ok(rows.length > 0 && rows.every((r) => typeof r.from === 'string' && /（.+）$/.test(r.to)), JSON.stringify(rows.slice(0, 3)));
});

test('the rules: for the forms put only, on.form the server\'s name, ids past those there, the same not made twice', () => {
  const c = cf7Of({ plugins: { cf7: SYNTH } }, schema);
  // 101 put as all-tags; 102 put but renamed by the server; 103 not put; 104 has no rule.
  const across = formsAcross([report([item(101, 'all-tags', ['p1']), item(102, 'contact-5', ['p2']), item(103, 'no-labels')])]);
  const current = [{ id: 'wp-all-tags', label: '前からのルール', enabled: true, on: { form: 'other' }, do: [{ action: 'notify', subject: '別' }] }];
  const plans = rulePlans(c, across, current);
  assert.deepEqual(plans.map((p) => [p.formId, p.state]), [[101, 'new'], [102, 'new'], [103, 'unplaced']]);
  assert.deepEqual(plans.map((p) => p.rule?.id ?? null), ['wp-all-tags-2', 'wp-contact-5', null]);
  assert.deepEqual(plans.map((p) => p.rule?.on.form ?? null), ['all-tags', 'contact-5', null]);
  // Checked at first only where a fixed subject is left (the core's choice, §2.6).
  assert.deepEqual(plans.map((p) => p.checked), [true, false, false]);
  for (const p of plans.filter((x) => x.rule)) assert.equal(checkRules({ version: 1, rules: [...current, p.rule] }), null);
  // Saved: those chosen, after those there; none chosen, nothing.
  const saved = rulesToSave(current, plans, new Set([102]));
  assert.equal(saved.ok, true);
  assert.deepEqual(saved.doc.rules.map((r) => r.id), ['wp-all-tags', 'wp-contact-5']);
  assert.equal(rulesToSave(current, plans, new Set()).doc, null);
  // The same import again: a rule for that form with that subject is there, not proposed again.
  const again = rulePlans(c, across, saved.doc.rules);
  assert.deepEqual(again.map((p) => p.state), ['new', 'same', 'unplaced']);
  // Twenty rules there: no more.
  const full = Array.from({ length: 20 }, (_, i) => ({ id: `r${i}`, label: 'x', enabled: true, on: { form: 'x' }, do: [{ action: 'notify', subject: 'x' }] }));
  assert.ok(rulePlans(c, across, full).filter((p) => p.state !== 'unplaced').every((p) => p.state === 'full'));
});

test('the recipients: fixed addresses only, none chosen at first, those there already said; added to the site\'s one list', () => {
  const c = cf7Of({ plugins: { cf7: SYNTH } }, schema);
  const choices = recipientChoices(c, { on: true, to: ['INFO@example.com'], content: false });
  assert.deepEqual(choices.map((r) => [r.kind, r.address, r.state]), [['address', 'info@example.com', 'already'], ['admin', null, 'new'], ['address', 'team@example.com', 'new'], ['address', 'cc@example.com', 'new'], ['address', 'web@example.com', 'new']]);
  assert.ok(choices.every((r) => !('checked' in r) || r.checked === false));
  assert.equal(choices[1].note, ADMIN_NOTE);
  assert.equal(choices[2].note, RECIPIENT_NOTE);
  assert.deepEqual(choices[2].forms, ['全部の欄']);
  // Only those to add are sent (the server adds them, on and content as they are); one there (letter case aside) not sent.
  const after = notifyAfter({ on: false, to: ['a@example.com'], content: true }, ['team@example.com', 'A@example.com', ' admin@example.com ']);
  assert.deepEqual(after, { ok: true, body: { to: ['team@example.com', 'admin@example.com'] }, added: ['team@example.com', 'admin@example.com'] });
  assert.equal(notifyAfter({ on: true, to: ['a@example.com'], content: false }, []).body, null);
  assert.match(notifyAfter({ to: [] }, ['not an address']).why, /メールアドレスの形ではありません/);
  assert.match(notifyAfter({ to: ['1@example.com', '2@example.com', '3@example.com', '4@example.com'] }, ['5@example.com', '6@example.com']).why, /5 件まで/);
  assert.equal(recipientChoices(null, null).length, 0);
});

test('the same zip again: a form put by the import before (no page this time, known) is said so, and its rule can still be made', () => {
  const c = cf7Of({ plugins: { cf7: SYNTH } }, schema);
  // The server's answer to a second import: the pages are in already (not converted), the names known.
  const across = formsAcross([report([item(101, 'all-tags', [], { known: true }), item(102, 'contact-2'), item(103, 'no-labels', ['p9'])])]);
  assert.deepEqual([101, 102, 103].map((id) => placeOf(across.get(id))), ['before', 'none', 'put']);
  assert.equal(formsSummary(c, across), 'お問い合わせフォーム（Contact Form 7）：4 件。1 件はページに置かれます（1 ページ）。1 件は前のインポートでページに置いています。2 件はどのページにも置かれません。');
  const plans = rulePlans(c, across, []);
  assert.deepEqual(plans.map((p) => [p.formId, p.state]), [[101, 'new'], [102, 'unplaced'], [103, 'new']]);
  assert.equal(plans[0].rule.on.form, 'all-tags');
  // Made once already: not again.
  assert.equal(rulePlans(c, across, [plans[0].rule])[0].state, 'same');
});

test('rules.json that cannot be read is never written over from the import', () => {
  assert.deepEqual(rulesThere({ ok: true, rules: { version: 1, rules: [{ id: 'a' }] }, hash: 'h' }), { ok: true, rules: [{ id: 'a' }], hash: 'h' });
  assert.deepEqual(rulesThere({ ok: true, rules: null, hash: null }), { ok: true, rules: [], hash: null });
  const broken = rulesThere({ ok: true, rules: null, hash: 'h', problem: { at: '', message: 'x' } });
  assert.equal(broken.ok, false);
  assert.match(broken.why, /rules\.json）を読み込めないため、ルールは作成しません/);
  assert.equal(rulesThere({ ok: false, reason: 'not-found' }).ok, false);
});

test('a refusal of the forms sent (422 code forms) is the screen\'s own mistake', () => {
  assert.equal(isFormsRefusal({ ok: false, reason: 'import-invalid', code: 'forms' }), true);
  assert.equal(isFormsRefusal({ ok: false, reason: 'import-invalid', code: 'links-site' }), false);
});

// ------------------------------------------------------------ the review of D2c (2026-12-12)

// The sample's form with the export's title and mail as a third party may write them (the review's cf7-poc.mjs).
const withMail = (mail, title = P0.forms[0].title) => ({ ...P0, forms: [{ ...P0.forms[0], title, properties: { ...P0.forms[0].properties, mail: { ...P0.forms[0].properties.mail, ...mail } } }] });
const placed = (c) => new Map([[c.forms[0].id, { id: c.forms[0].id, title: c.forms[0].title, name: 'contact', known: false, before: null, pages: [{ id: 'p1', title: 't', name: 'contact' }], notPlaced: 0, notPlacedPages: [] }]]);
const TURNS = /[\u{0080}-\u{009F}\u{061C}\u{200B}-\u{200F}\u{202A}-\u{202E}\u{2066}-\u{2069}\u{2028}\u{2029}\u{FEFF}\u{FE0F}]/u;

test('low-1: the recipients chosen are only added (POST …/notify/add), never written over the settings read before', () => {
  // What is sent is the addresses to add, nothing of on, content or the recipients there (read before).
  const after = notifyAfter({ on: true, to: ['keep@example.com'], content: true }, ['owner@example.com', 'a@b.example\r\nBcc: e@e.example']);
  assert.equal(after.ok, false);
  const ok = notifyAfter({ on: true, to: ['keep@example.com'], content: true }, ['owner@example.com', 'KEEP@example.com']);
  assert.deepEqual(ok.body, { to: ['owner@example.com'] });
  assert.deepEqual(notifyAfter(null, ['owner@example.com', 'Owner@example.com']).body, { to: ['owner@example.com'] });
  // The screen sends it to the way that only adds, and never the whole settings.
  const src = read('./cf7-import.mjs');
  assert.match(src, /call\('\/inquiries\/notify\/add', /);
  assert.doesNotMatch(src, /call\('\/inquiries\/notify', /, 'the whole settings are never sent from the import');
});

test('low-2: the export\'s title and subject keep nothing that turns or hides words, nor the screens\' brackets', () => {
  for (const w of ['\u{202E}お問い合わせ', '」を承認しました「', 'a\u{200B}b', '\u{0085}x', '\u{2066}x\u{2069}', 'メール\u{FE0F}']) {
    const c = cf7Of({ plugins: { cf7: withMail({ subject: `${w} 固定の文` }, w) } }, schema);
    const p = rulePlans(c, placed(c), [])[0];
    assert.equal(p.state, 'new', JSON.stringify(w));
    for (const s of [p.title, p.rule.label, p.rule.do[0].subject]) assert.ok(!TURNS.test(s) && !/[「」]/u.test(s.replace(/^フォーム「|」の送信$/gu, '')), `${JSON.stringify(w)} → ${JSON.stringify(s)}`);
    assert.equal(checkRules({ version: 1, rules: [p.rule] }), null);
    assert.ok(recipientChoices(c, null).every((r) => r.forms.every((t) => !TURNS.test(t))));
  }
  // Nothing to see left: the form's name for the label, the core's words for the subject.
  const c = cf7Of({ plugins: { cf7: withMail({ subject: '\u{202E}\u{2066}' }, '\u{200B}') } }, schema);
  const p = rulePlans(c, placed(c), [])[0];
  assert.equal(p.rule.label, `${c.forms[0].name}の通知`);
  assert.equal(p.rule.do[0].subject, `フォーム「${c.forms[0].name}」の送信`);
  assert.equal(p.title, c.forms[0].name);
  // A plain title as it was; a long one, no fixed words in the subject: still a rule (60 characters at most).
  const plain = cf7Of({ plugins: { cf7: withMail({ subject: '[your-subject]' }, 'お問い合わせ') } }, schema);
  assert.deepEqual([rulePlans(plain, placed(plain), [])[0].rule.label, rulePlans(plain, placed(plain), [])[0].rule.do[0].subject], ['お問い合わせの通知', 'フォーム「お問い合わせ」の送信']);
  const long = cf7Of({ plugins: { cf7: withMail({ subject: '[your-subject]' }, 'あ'.repeat(70)) } }, schema);
  const lp = rulePlans(long, placed(long), [])[0];
  assert.equal(lp?.state, 'new');
  assert.equal([...lp.rule.do[0].subject].length, 60);
});

test('low-3: a subject with an address (a URL, an e-mail address) is not chosen at first, said why', () => {
  for (const s of ['【重要】パスワードの再設定 https://evil.example/reset', 'こちら www.evil.example へ', '返信は help@evil.example まで', 'mailto:x@y.example']) {
    const c = cf7Of({ plugins: { cf7: withMail({ subject: s }) } }, schema);
    const p = rulePlans(c, placed(c), [])[0];
    assert.deepEqual([p.state, p.checked], ['new', false], s);
    assert.match(p.note, /アドレス（URL・メールアドレス）があるため/);
  }
  const plain = cf7Of({ plugins: { cf7: withMail({ subject: 'お問い合わせがありました' }) } }, schema);
  assert.deepEqual([rulePlans(plain, placed(plain), [])[0].checked, rulePlans(plain, placed(plain), [])[0].note], [true, '']);
});

test('information: a candidate from Cc or Bcc says so', () => {
  const c = cf7Of({ plugins: { cf7: withMail({ recipient: 'owner@shop.example.com', additional_headers: 'Bcc: hidden@shop.example.com\nCc: copy@shop.example.com' }) } }, schema);
  const choices = recipientChoices(c, null);
  assert.deepEqual(choices.map((r) => [r.address, r.via]), [['owner@shop.example.com', ''], ['hidden@shop.example.com', 'Bcc'], ['copy@shop.example.com', 'Cc']]);
  // One a recipient (To) too, in another form: said as a recipient.
  const two = { ...P0, forms: [withMail({ recipient: 'owner@shop.example.com', additional_headers: 'Bcc: both@shop.example.com' }).forms[0], { ...withMail({ recipient: 'both@shop.example.com' }).forms[0], id: P0.forms[0].id + 1, hash: 'b2c3d4e' }] };
  assert.deepEqual(recipientChoices(cf7Of({ plugins: { cf7: two } }, schema), null).map((r) => [r.address, r.via]), [['owner@shop.example.com', ''], ['both@shop.example.com', '']]);
});

test('the rules not there for want of the site\'s address: said so, and what to ask (classic-theme-import.md §3.12, 5)', () => {
  const r = rulesThere({ ok: false, reason: 'no-site-url', message: 'x' });
  assert.equal(r.ok, false);
  assert.equal(r.why, '公開サイトのアドレスが設定されていないため、フォームのルールは作成しません。サーバー管理者に、公開サイトのアドレスの設定を依頼してください（設定名: settings.php の siteUrl）。');
  // Another refusal: as before.
  assert.equal(rulesThere({ ok: false, reason: 'not-found' }).why, 'フォームのルールを読めませんでした。');
  // The recipients: none can be added, said so; '' where they can or the reason is not known.
  assert.equal(notifyOff({ ok: false, reason: 'no-site-url' }), '公開サイトのアドレスが設定されていないため、通知の宛先は追加しません。サーバー管理者に、公開サイトのアドレスの設定を依頼してください（設定名: settings.php の siteUrl）。');
  assert.equal(notifyOff({ ok: false, reason: 'not-found' }), '');
  assert.equal(notifyOff({ ok: true, on: true, content: false, to: [] }), '');
});
