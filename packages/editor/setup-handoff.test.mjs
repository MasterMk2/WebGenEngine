import { test } from 'node:test';
import assert from 'node:assert/strict';
import { handedPassphrase, HAND_OVER_MINUTES } from './setup-handoff.mjs';

const now = Date.UTC(2026, 11, 10, 1, 0, 0);
const put = (passphrase, at) => JSON.stringify({ passphrase, at });

test('the passphrase the installer put a moment ago is taken', () => {
  assert.equal(handedPassphrase(put('0123456789abcdef0123456789abcdef', now - 5_000), now), '0123456789abcdef0123456789abcdef');
});

test('one older than the minutes allowed is not', () => {
  assert.equal(handedPassphrase(put('old', now - (HAND_OVER_MINUTES * 60_000 + 1)), now), null);
  assert.equal(handedPassphrase(put('edge', now - HAND_OVER_MINUTES * 60_000), now), 'edge');
});

test('one from the future (another clock) is not, beyond a minute', () => {
  assert.equal(handedPassphrase(put('later', now + 61_000), now), null);
});

test('a bare string (as the first version put it) or anything else is not', () => {
  for (const raw of [null, '', '0123456789abcdef0123456789abcdef', '"text"', '{}', 'null', put('', now), JSON.stringify({ passphrase: 1, at: now }), JSON.stringify({ passphrase: 'x', at: String(now) })]) {
    assert.equal(handedPassphrase(raw, now), null, String(raw));
  }
});
