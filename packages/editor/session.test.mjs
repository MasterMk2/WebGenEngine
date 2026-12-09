// node --test packages/editor/session.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { deviceName, enrollNeeded, loginNeeded, nextPage, said, signedOut } from './session.mjs';

test('the second step comes first only where ping says so (standalone.md §10.3)', () => {
  assert.equal(enrollNeeded({ wge: 1, ok: false, reason: 'enroll', enroll: true, account: { name: 'a' } }), true);
  assert.equal(enrollNeeded({ wge: 1, ok: false, reason: 'forbidden' }), false);
  assert.equal(enrollNeeded({ wge: 1, ok: true }), false);
  assert.equal(enrollNeeded({ ok: false, reason: 'enroll', enroll: true }), false);
  assert.equal(enrollNeeded(null), false);
});

test('what a session was opened from, in a few words', () => {
  assert.equal(deviceName('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36'), 'Windows の Chrome');
  assert.equal(deviceName('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36 Edg/140.0.0.0'), 'Windows の Edge');
  assert.equal(deviceName('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'), 'iPhone の Safari');
  assert.equal(deviceName('Mozilla/5.0 (Macintosh; Intel Mac OS X 14.0; rv:130.0) Gecko/20100101 Firefox/130.0'), 'Mac の Firefox');
  assert.equal(deviceName('Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36'), 'Android の Chrome');
  assert.equal(deviceName('curl/8.5.0'), '');
  assert.equal(deviceName(''), '');
  assert.equal(deviceName(undefined), '');
});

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
  assert.equal(nextPage('#next=operations.html'), 'operations.html');
  assert.equal(nextPage('#next=import.html'), 'import.html');
  assert.equal(nextPage('#next=design.html'), 'design.html');
  for (const away of ['#next=https%3A%2F%2Fevil.example%2F', '#next=%2F%2Fevil.example', '#next=..%2Fsite%2F', '#next=javascript%3Aalert(1)', '#next=index.html%3Fx', '#next=%E0%A4%A', '', '#p=top']) {
    assert.equal(nextPage(away), 'index.html', away);
  }
});

test('the words of a refusal', () => {
  assert.equal(said({ message: 'サーバーの言葉' }, '代わり'), 'サーバーの言葉');
  assert.equal(said({ reason: 'other' }, '代わり'), '代わり');
  assert.match(said({ reason: 'network' }, '代わり'), /接続できません/);
  assert.match(said({ reason: 'blocked' }, '代わり'), /WAF/);
});

test('without an account shown, no refusal is taken as signed out', () => {
  // Behind a front, "unauthenticated" is the front's to handle (server.md §6): no offer to sign in here.
  assert.equal(signedOut({ reason: 'unauthenticated' }), false);
});
