import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { LINK_GAP_MS, fragmentValue, linkMayStart, loginWords, reauthWords, startLink, whenShown } from './external-core.mjs';
import { nextPage } from './session.mjs';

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

test('a link that begins signing in at once: #external=start, with a page to come back to', () => {
  assert.deepEqual(startLink('#external=start'), { next: '' });
  assert.deepEqual(startLink('#external=start&next=posts.html'), { next: 'posts.html' });
  assert.deepEqual(startLink('#external=start&next=account.html%23passkeys'), { next: 'account.html#passkeys' });
  // Coming back refused, or anything else: never begins.
  for (const hash of ['#external=flow', '#external=no-role', '#external=starting', '#external=start&next=', '#external=start&other=1', '#next=posts.html', '', '#external=start&next=a&next=b', '#external=start&next=https://evil.example/', '#External=start']) {
    assert.equal(startLink(hash), null, hash);
  }
  // A broken escape: the home.
  assert.deepEqual(startLink('#external=start&next=%E0%A4'), { next: '' });
  // Characters an encoded page never has: not a link at all.
  assert.equal(startLink('#external=start&next=javascript:alert(1)'), null);
});

test('the page of a link is checked as every #next= (no open redirect)', () => {
  const page = (hash) => nextPage(`#next=${encodeURIComponent(startLink(hash).next)}`);
  assert.equal(page('#external=start&next=posts.html'), 'posts.html');
  assert.equal(page('#external=start&next=account.html%23passkeys'), 'account.html#passkeys');
  assert.equal(page('#external=start'), 'home.html');
  for (const next of ['https%3A%2F%2Fevil.example%2F', '%2F%2Fevil.example', 'login.html', 'javascript%3Aalert%281%29', '..%2Fserver%2FApi.php', 'home.html%23x%22%3E']) {
    assert.equal(page(`#external=start&next=${next}`), 'home.html', next);
  }
});

test('a link opened in a tab behind begins only once the tab is in front', async () => {
  const doc = new EventTarget();
  doc.visibilityState = 'hidden';
  let shown = false;
  const waiting = whenShown(doc).then(() => {
    shown = true;
  });
  await new Promise((r) => setTimeout(r, 10));
  assert.equal(shown, false, 'not while behind');
  doc.dispatchEvent(new Event('visibilitychange'));
  await new Promise((r) => setTimeout(r, 10));
  assert.equal(shown, false, 'not at a change that leaves it behind');
  doc.visibilityState = 'visible';
  doc.dispatchEvent(new Event('visibilitychange'));
  await waiting;
  assert.equal(shown, true, 'once in front');
  const front = new EventTarget();
  front.visibilityState = 'visible';
  await whenShown(front);
});

test('a link begins by itself at most once in ten seconds in one browser (the link\'s review, medium 1; 2026-12-17 from two minutes)', () => {
  const now = 1_800_000_000_000;
  assert.equal(LINK_GAP_MS, 10_000);
  assert.equal(linkMayStart(null, now), true, 'never before');
  assert.equal(linkMayStart(String(now - LINK_GAP_MS - 1), now), true, 'ten seconds ago');
  assert.equal(linkMayStart(String(now - 1_000), now), false, 'a second ago');
  assert.equal(linkMayStart(String(now + 60_000), now), true, 'a time ahead of now (the clock set back) does not stop it for good');
  assert.equal(linkMayStart('not a time', now), true);
});

test('words for a link that did not begin by itself: a plain direction, not an alarm (the re-review\'s low 1)', () => {
  assert.match(loginWords('link-limit'), /ボタンを押して/);
  assert.doesNotMatch(loginWords('link-limit'), /続けて始められた|受け付けません/);
});
