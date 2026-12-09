// node --test packages/editor/account-mail-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { addressLine, lastLine, notReadyNote, notSentWhy, pendingLine, personLine, plainCode, reviewChoice, validAddress, viaLine } from './account-mail-core.mjs';

test('the addresses notices go to: the same rule as the server\'s (Mail::validAddress)', () => {
  const fixture = JSON.parse(readFileSync(new URL('../server/fixtures/mail-addresses.json', import.meta.url), 'utf8'));
  for (const a of fixture.valid) assert.equal(validAddress(a), true, a);
  for (const a of fixture.invalid) assert.equal(validAddress(a), false, a);
});

test('where notices go, and the address waiting for its code', () => {
  assert.equal(addressLine({ address: 'hanako@example.jp' }), '通知先：hanako@example.jp（確認済み）');
  assert.equal(addressLine({ address: null }), 'メールアドレスは未登録です。');
  const until = new Date(2026, 11, 9, 10, 35).getTime();
  assert.equal(pendingLine({ address: 'hanako@example.jp', until }), 'hanako@example.jp に確認コードを送信しました。メールに書かれた 6 桁のコードを、2026年12月9日 10:35 までに入力してください。');
  assert.equal(pendingLine(null), '');
});

test('a server that cannot send says why; one that can says nothing', () => {
  assert.equal(notReadyNote({ ready: true }), '');
  assert.match(notReadyNote({ ready: false, reason: 'no-from' }), /^このサーバーでは現在メールを送信できません。登録しても通知は届きません。送信者のアドレス/);
  assert.match(notReadyNote({ ready: false, reason: 'smtp-no-tls' }), /openssl/);
  assert.match(notReadyNote({ ready: false, reason: 'something-new' }), /管理者に連絡してください。$/);
});

test('how this server sends, in plain words for SMTP', () => {
  assert.match(viaLine({ ready: true }), /^このサーバーの PHP のメール送信機能/);
  const smtp = viaLine({ via: 'smtp', smtp: { host: 'smtp.example.jp', port: 587, security: 'starttls', auth: true } });
  assert.equal(smtp.startsWith('SMTP（smtp.example.jp、ポート 587、STARTTLS、認証あり）で送信しています。SMTP は、外部のメールサーバーを経由して送信する方法です。'), true, smtp);
  assert.doesNotMatch(smtp, /password|パスワード：/);
});

test('the last notice not sent, and whether one went since', () => {
  const at = new Date(2026, 11, 9, 9, 0).getTime();
  assert.equal(lastLine(null, null), 'まだ通知を送信していません。');
  assert.equal(lastLine(null, at), '送信できなかった通知はありません（最後の送信：2026年12月9日 9:00）。');
  assert.equal(lastLine({ at, kind: 'login', reason: 'smtp-auth' }, null), '最後に送信できなかった通知：2026年12月9日 9:00、ログインの通知（SMTP サーバーの認証に失敗しました（ユーザー名かパスワードが違います））。');
  assert.match(lastLine({ at, kind: 'form', reason: 'mail-failed' }, at + 60_000), /お問い合わせの通知.*その後の通知は送信できています（2026年12月9日 9:01）。$/);
  assert.equal(notSentWhy('limit'), '1 時間あたりの上限に達したため、送信しませんでした');
  assert.equal(notSentWhy('who-knows'), '送信の途中で停止しました');
  assert.match(notSentWhy('not-tried'), /応答しなかったため、送信を見送りました$/);
  assert.match(lastLine({ at, kind: 'login-off', reason: 'mail-failed' }, null), /ログインの通知の停止のお知らせ/);
  assert.match(lastLine({ at, kind: 'passkey-added', reason: 'mail-failed' }, null), /、通知（/);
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
  for (const id of ['mail-notices', 'mail-address-form', 'mail-address', 'mail-code-form', 'mail-code', 'mail-login', 'mail-review', 'mail-status', 'mail-admin', 'mail-people']) assert.match(html, new RegExp(`id="${id}"`), id);
  assert.match(html, /<label for="mail-address" id="mail-address-label">/);
  assert.match(html, /<label for="mail-code">/);
  const js = readFileSync(new URL('./account.mjs', import.meta.url), 'utf8');
  assert.match(js, /if \(!enrolling\) import\('\.\/account-mail\.mjs'\)/);
});
