// node --test packages/editor/setup-core.test.mjs
// What comes after the second step is set up where it is required (operations.md §1.3, C13).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { afterEnroll } from './setup-core.mjs';
// Read as a whole, so that without cronOrHome these tests fail and the others still run.
import * as setupCore from './setup-core.mjs';

const admin = { name: 'admin', role: 'admin', can: ['write', 'edit', 'admin'] };
const editor = { name: 'ed', role: 'editor', can: ['write', 'edit'] };
const never = { wge: 1, ok: true, state: 'never', lastRun: null, firstRun: null };
const ran = { wge: 1, ok: true, state: 'ok', lastRun: { at: '2026-12-13T00:00:00Z' }, now: '2026-12-13T00:03:00Z' };

test('an admin, while cron has never run: setting up goes on with cron\'s first run (requirements R7)', () => {
  assert.equal(afterEnroll(admin, never), 'cron');
  assert.equal(afterEnroll(admin, { ...never, state: undefined }), 'cron', 'no run recorded is never');
});

test('cron has run, or stopped after a run: the home, as before', () => {
  assert.equal(afterEnroll(admin, ran), 'home');
  assert.equal(afterEnroll(admin, { ...ran, state: 'stale' }), 'home');
});

test('not an admin, or cron\'s state not read: the home', () => {
  assert.equal(afterEnroll(editor, never), 'home');
  assert.equal(afterEnroll(admin, null), 'home');
  assert.equal(afterEnroll(admin, { wge: 1, ok: false, reason: 'forbidden' }), 'home');
  assert.equal(afterEnroll(admin, { ok: false, reason: 'network' }), 'home');
  assert.equal(afterEnroll(null, never), 'home');
});

// The panel's module is read only when it is needed (account.mjs); seen in Chromium (2026-12-13): not
// loaded, the page was left with the panel's heading and 「下のコマンドを…」 over nothing.
test('the cron panel not drawn (its module not loaded, the network gone): the home, as when cron\'s state was not read', async () => {
  const went = [];
  const failed = async () => { throw new TypeError('Failed to fetch dynamically imported module'); };
  assert.equal(await setupCore.cronOrHome?.(failed, () => went.push('home')), 'home');
  assert.deepEqual(went, ['home']);
});

test('the cron panel drawn: the page stays, for the run to be awaited', async () => {
  const went = [];
  let drawn = 0;
  assert.equal(await setupCore.cronOrHome?.(async () => { drawn += 1; }, () => went.push('home')), 'cron');
  assert.equal(drawn, 1);
  assert.deepEqual(went, []);
});
