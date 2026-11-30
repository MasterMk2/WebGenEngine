// node --test packages/editor/session.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { loginNeeded, nextPage, said, signedOut } from './session.mjs';

test('only the standalone server\'s ping asks to sign in', () => {
  assert.equal(loginNeeded({ wge: 1, ok: false, reason: 'unauthenticated', login: true }), true);
  // A front's refusal has no "login": the editor stops as before, and does not go to a sign-in page.
  assert.equal(loginNeeded({ wge: 1, ok: false, reason: 'unauthenticated', message: '前段' }), false);
  assert.equal(loginNeeded({ wge: 1, ok: true }), false);
  assert.equal(loginNeeded(null), false);
  assert.equal(loginNeeded({ ok: false, reason: 'unauthenticated', login: true }), false);
});

test('after signing in, it goes back to one of the editor\'s own pages only', () => {
  assert.equal(nextPage('#next=index.html%23p%3Dabout'), 'index.html#p=about');
  assert.equal(nextPage('#next=posts.html%23e%3Ddata-event-dance'), 'posts.html#e=data-event-dance');
  assert.equal(nextPage('#next=account.html'), 'account.html');
  for (const away of ['#next=https%3A%2F%2Fevil.example%2F', '#next=%2F%2Fevil.example', '#next=..%2Fsite%2F', '#next=javascript%3Aalert(1)', '#next=index.html%3Fx', '#next=%E0%A4%A', '', '#p=top']) {
    assert.equal(nextPage(away), 'index.html', away);
  }
});

test('the words of a refusal', () => {
  assert.equal(said({ message: 'サーバーの言葉' }, '代わり'), 'サーバーの言葉');
  assert.equal(said({ reason: 'other' }, '代わり'), '代わり');
  assert.match(said({ reason: 'network' }, '代わり'), /つながりません/);
  assert.match(said({ reason: 'blocked' }, '代わり'), /WAF/);
});

test('without an account shown, no refusal is taken as signed out', () => {
  // Behind a front, "unauthenticated" is the front's to handle (server.md §6): no offer to sign in here.
  assert.equal(signedOut({ reason: 'unauthenticated' }), false);
});
