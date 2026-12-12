import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fragmentValue, loginWords, reauthWords } from './external-core.mjs';

test('the provider\'s refusals have words, ending with 。', () => {
  for (const reason of ['no-role', 'role-ambiguous', 'mfa', 'stale', 'disabled', 'flow', 'denied', 'provider', 'token', 'name-taken', 'last-admin', 'throttled', 'something-new']) {
    assert.match(loginWords(reason), /。$/, reason);
  }
  assert.equal(loginWords(''), null);
  assert.equal(loginWords(undefined), null);
});

test('confirming who one is: done, or why not', () => {
  assert.deepEqual(reauthWords('done')[1], true);
  for (const reason of ['session', 'other-person', 'flow', 'mfa', 'token']) {
    const [words, ok] = reauthWords(reason);
    assert.equal(ok, false, reason);
    assert.match(words, /。$/, reason);
  }
  assert.equal(reauthWords(null), null);
});

test('only a plain reason is read from the fragment', () => {
  assert.equal(fragmentValue('#external=flow', 'external'), 'flow');
  assert.equal(fragmentValue('#reauth=done', 'reauth'), 'done');
  assert.equal(fragmentValue('#reauth=done', 'external'), null);
  assert.equal(fragmentValue('#external=<b>', 'external'), null);
  assert.equal(fragmentValue('#next=home.html', 'external'), null);
  assert.equal(fragmentValue('', 'external'), null);
});

test('the server\'s pages to come back to are session.mjs\'s (ExternalLogin::PAGES)', () => {
  const js = /const PAGES = (\/.+\/);/.exec(readFileSync(new URL('./session.mjs', import.meta.url), 'utf8'))[1];
  const php = /public const PAGES = '(\/.+\/)D';/.exec(readFileSync(new URL('../server/ExternalLogin.php', import.meta.url), 'utf8'))[1];
  assert.equal(php, js);
});
