// node --test packages/editor/account-mail-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { addressLine, lastLine, notReadyNote, notSentWhy, pendingLine, personLine, plainCode, removeQuestion, reviewChoice, securityNote, validAddress, viaLine } from './account-mail-core.mjs';

test('the addresses notices go to: the same rule as the server\'s (Mail::validAddress)', () => {
  const fixture = JSON.parse(readFileSync(new URL('../server/fixtures/mail-addresses.json', import.meta.url), 'utf8'));
  for (const a of fixture.valid) assert.equal(validAddress(a), true, a);
  for (const a of fixture.invalid) assert.equal(validAddress(a), false, a);
});

test('where notices go, and the address waiting for its code', () => {
  assert.equal(addressLine({ address: 'hanako@example.jp' }), '通知先：hanako@example.jp（確認済み）');
  assert.equal(addressLine({ address: null }), 'メールアドレスは未登録です。');
  const until = new Date(2026, 11, 9, 10, 35).getTime();
  assert.equal(pendingLine({ address: 'hanako@example.jp', until }), 'hanako@example.jp にメールアドレスの確認コードを送信しました。メールに届いた確認コード（6 桁）を、2026年12月9日 10:35 までに入力してください。');
  assert.equal(pendingLine(null), '');
});

test('a server that cannot send says why, the setting\'s name after the words (wording.md §3.5); one that can says nothing', () => {
  assert.equal(notReadyNote({ ready: true }), '');
  assert.equal(notReadyNote({ ready: false, reason: 'no-from' }), 'このサーバーでは、現在メールを送信できません。送信者のアドレスが設定されていません（公開サイトのアドレスがドメイン名でないため）。サーバー管理者に、送信者のアドレスの設定を依頼してください（設定名: settings.php の mailFrom）。登録しても通知は届きません。');
  assert.match(notReadyNote({ ready: false, reason: 'smtp-no-tls' }), /（詳細: PHP の openssl 拡張が無い）。登録しても通知は届きません。$/);
  assert.match(notReadyNote({ ready: false, reason: 'something-new' }), /管理者に連絡してください。登録しても通知は届きません。$/);
});

test('how this server sends, in plain words; the setting\'s name after them', () => {
  assert.equal(viaLine({ ready: true }), 'このサーバーのメール送信機能で送信しています。外部のメールサーバー（SMTP）を経由して送信する設定は、サーバー管理者が行います（設定名: settings.php の smtp）。');
  const smtp = viaLine({ via: 'smtp', smtp: { host: 'smtp.example.jp', port: 587, security: 'starttls', auth: true } });
  assert.equal(smtp, '外部のメールサーバー（SMTP）を経由して送信しています（サーバー: smtp.example.jp、ポート 587、暗号化 STARTTLS、認証あり）。設定はサーバー管理者が行います（設定名: settings.php の smtp）。');
  assert.doesNotMatch(smtp, /password|パスワード：/);
});

test('the last notice not sent, and whether one went since', () => {
  const at = new Date(2026, 11, 9, 9, 0).getTime();
  assert.equal(lastLine(null, null), 'まだ通知を送信していません。');
  assert.equal(lastLine(null, at), '送信できなかった通知はありません（最後の送信：2026年12月9日 9:00）。');
  assert.equal(lastLine({ at, kind: 'login', reason: 'smtp-auth' }, null), '最後に送信できなかった通知：2026年12月9日 9:00、ログインの通知（外部のメールサーバー（SMTP）の認証に失敗しました（ユーザー名かパスワードが違います））。');
  assert.match(lastLine({ at, kind: 'form', reason: 'mail-failed' }, at + 60_000), /お問い合わせの通知.*その後の通知は送信できています（2026年12月9日 9:01）。$/);
  // The security status's notice to the admins (security-status.md §13): named, not "通知".
  assert.match(lastLine({ at, kind: 'security', reason: 'limit' }, null), /、セキュリティのお知らせ（1 時間あたりの上限/);
  // Said to admins beside the choices, and asked before deleting the address; not to the others.
  assert.match(securityNote(['admin', 'publish']), /^管理者には、セキュリティのお知らせ.*止められません。$/);
  assert.equal(securityNote(['publish']), '');
  assert.equal(securityNote(undefined), '');
  assert.match(removeQuestion('a@example.com', ['admin']), /（a@example\.com）を削除しますか？\nログインや公開の依頼の通知と、セキュリティのお知らせが届かなくなります。/);
  assert.match(removeQuestion('a@example.com', ['write']), /\nログインや公開の依頼の通知が届かなくなります。/);
  assert.equal(notSentWhy('limit'), '1 時間あたりの上限に達したため、送信しませんでした');
  assert.equal(notSentWhy('who-knows'), '送信の途中で停止しました');
  assert.equal(notSentWhy('mail-failed'), 'サーバーのメール送信機能が受け付けませんでした');
  assert.match(notSentWhy('not-tried'), /応答しなかったため、送信を見送りました$/);
  assert.match(lastLine({ at, kind: 'login-off', reason: 'mail-failed' }, null), /ログインの通知の停止のお知らせ/);
  assert.match(lastLine({ at, kind: 'passkey-added', reason: 'mail-failed' }, null), /、通知（/);
});

// Every reason the server records (Notices::send's own, Mail::send's and Smtp's) has its words here: one named
// otherwise was said to have stopped midway (the review of 2026-12-22).
test('each reason the server gives for a notice not sent has its words', () => {
  const php = (name) => readFileSync(new URL(`../server/${name}.php`, import.meta.url), 'utf8');
  const smtp = [...php('Smtp').matchAll(/'(smtp-[a-z-]+)'/g)].map((m) => m[1]).filter((r) => !['smtp-no-tls', 'smtp-no-socket'].includes(r));
  // Without a send: Mail::send answers "not-ready" for those two (the state's reasons, NOT_READY).
  const mail = [...php('Mail').matchAll(/(?:return|:) '(not-ready|mail-[a-z-]+)';/g)].map((m) => m[1]);
  const notices = [...php('Notices').matchAll(/\$limited \? '([a-z-]+)' : \(.*\? '([a-z-]+)' : null\)/g)].flatMap((m) => [m[1], m[2]]);
  assert.deepEqual([...new Set(mail)].sort(), ['mail-failed', 'not-ready']);
  assert.deepEqual(notices, ['limit', 'not-tried']);
  assert.ok(new Set(smtp).size >= 8);
  const stopped = notSentWhy('stopped');
  for (const reason of new Set([...smtp, ...mail, ...notices])) assert.notEqual(notSentWhy(reason), stopped, reason);
});

test('each person, as admins see them', () => {
  assert.equal(personLine({ address: 'a@example.jp', login: true, review: false, disabled: false }), 'a@example.jp・ログイン');
  assert.equal(personLine({ address: 'a@example.jp', login: true, review: true, disabled: true }), 'a@example.jp・ログインと公開の依頼・無効のユーザー');
  assert.equal(personLine({ address: 'a@example.jp', login: false, review: false }), 'a@example.jp・通知なし');
  assert.equal(personLine({ address: null, pending: true }), '未登録（確認待ち）');
  assert.equal(personLine({ address: null, pending: false }), '未登録');
});

test('the review notice is named for what one is told of', () => {
  assert.equal(reviewChoice(['edit']), '公開の依頼が差し戻されたとき・公開されたとき');
  assert.equal(reviewChoice(['edit', 'publish']), '公開の依頼が届いたとき（書き手からの依頼）');
});

test('a code as typed', () => {
  assert.equal(plainCode(' １２３ ４５６ '), '123456');
  assert.equal(plainCode('123-456'), '123456');
  assert.equal(plainCode(null), '');
});

test('the page has the section, and account.mjs starts it but while the second step must be set up first', () => {
  const html = readFileSync(new URL('./account.html', import.meta.url), 'utf8');
  for (const id of ['mail-notices', 'mail-address-form', 'mail-address', 'mail-code-form', 'mail-code', 'mail-login', 'mail-review', 'mail-status']) assert.match(html, new RegExp(`id="${id}"`), id);
  const usersHtml = readFileSync(new URL('./users.html', import.meta.url), 'utf8');
  for (const id of ['mail-admin', 'mail-people']) assert.match(usersHtml, new RegExp(`id="${id}"`), id);
  assert.match(html, /<label for="mail-address" id="mail-address-label"[^>]*>/);
  assert.match(html, /<label for="mail-code"[^>]*>/);
  const js = readFileSync(new URL('./account.mjs', import.meta.url), 'utf8');
  assert.match(js, /if \(!enrolling\) import\('\.\/account-mail\.mjs'\)/);
});

test('the code sent to an address is never called "確認コード" alone: that name is the second step\'s (wording.md)', () => {
  const html = readFileSync(new URL('./account.html', import.meta.url), 'utf8');
  const section = html.slice(html.indexOf('id="mail-notices"'), html.indexOf('</main>'));
  const texts = {
    'account.html (the mail section)': section,
    'account-mail.mjs': readFileSync(new URL('./account-mail.mjs', import.meta.url), 'utf8'),
    'account-mail-core.mjs': readFileSync(new URL('./account-mail-core.mjs', import.meta.url), 'utf8'),
    'words/ja/account-mail.json': readFileSync(new URL('./words/ja/account-mail.json', import.meta.url), 'utf8'),
  };
  assert.ok(section.length > 500);
  for (const [where, text] of Object.entries(texts)) {
    const bare = [...text.matchAll(/確認コード/g)].filter((m) => !/(メールアドレスの|メールに届いた)$/.test(text.slice(Math.max(0, m.index - 10), m.index)));
    assert.deepEqual(bare.map((m) => text.slice(Math.max(0, m.index - 12), m.index + 5)), [], where);
  }
  assert.match(section, />メールアドレスの確認コードを送信</);
  assert.match(section, /<label for="mail-code"[^>]*>メールに届いた確認コード（6 桁）<\/label>/);
});
