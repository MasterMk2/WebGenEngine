// node --test packages/editor/invite-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { inviteMeta, inviteState, inviteSummary, passwordNote, roleName, sentLine, tokenFrom } from './invite-core.mjs';

const token = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJ0123-_6';

test('the token is read from the address after #t=, in its form only', () => {
  assert.equal(token.length, 43);
  assert.equal(tokenFrom(`#t=${token}`), token);
  for (const hash of ['', '#', '#t=', `#t=${token}x`, `#t=${token.slice(1)}`, `#x=${token}`, `#t=${token.slice(0, 42)}!`, `#t=${token}&a=1`, undefined, null]) {
    assert.equal(tokenFrom(hash), null, String(hash));
  }
});

test('passwords are sent only when long enough and typed twice the same', () => {
  assert.equal(passwordNote('short', 'short'), 'パスワードは 12 文字以上にしてください。');
  assert.equal(passwordNote('a'.repeat(12), 'a'.repeat(11)), '確認のパスワードが一致しません。同じパスワードをもう一度入力してください。');
  assert.equal(passwordNote('a'.repeat(12), 'a'.repeat(12)), '');
  // Counted in characters as the server counts them (mb_strlen): twelve kana are enough.
  assert.equal(passwordNote('あ'.repeat(12), 'あ'.repeat(12)), '');
  assert.equal(passwordNote('🎐'.repeat(11), '🎐'.repeat(11)), 'パスワードは 12 文字以上にしてください。');
});

test('the words of an invitation, for the invited person and in the admins\' list', () => {
  const until = new Date(2026, 11, 19, 10, 5).getTime();
  assert.equal(roleName('writer'), '書き手');
  assert.equal(inviteSummary({ name: 'hanako', role: 'editor', until }), 'ユーザー名 hanako（編集者）として、編集画面に招待されています。リンクの有効期限は 2026年12月19日 10:05 です。');
  const base = { name: 'hanako', role: 'writer', address: 'hanako@example.jp', invitedBy: 'chief', sends: 1, until, mail: 'sent', acceptedAt: null };
  assert.equal(inviteState({ ...base, state: 'pending' }), '招待中（2026年12月19日 10:05 まで）');
  assert.equal(inviteState({ ...base, state: 'expired' }), '期限切れ（2026年12月19日 10:05 まで）');
  assert.equal(inviteState({ ...base, state: 'pending', mail: 'smtp-connect' }), '送信できませんでした（外部のメールサーバー（SMTP）に接続できませんでした）');
  assert.equal(inviteState({ ...base, state: 'accepted', acceptedAt: until }), '受け入れ済み（2026年12月19日 10:05）');
  assert.equal(inviteMeta(base), '書き手・hanako@example.jp・chief が送信');
  assert.equal(inviteMeta({ ...base, sends: 3 }), '書き手・hanako@example.jp・chief が送信（3 回目）');
});

test('what the admin is told after sending: sent, or why not and that the link is shown once', () => {
  const until = new Date(2026, 11, 19, 10, 5).getTime();
  const invite = { name: 'hanako', address: 'hanako@example.jp', until };
  assert.equal(sentLine({ sent: true, invite }), 'hanako に招待メールを送信しました（hanako@example.jp）。リンクの有効期限は 2026年12月19日 10:05 です。');
  assert.equal(sentLine({ sent: false, reason: 'not-ready', invite }), 'hanako の招待メールを送信できませんでした（このサーバーは現在メールを送信できない状態です）。下のリンクを本人に直接渡すこともできます。この画面を離れると、二度と表示されません。');
});
