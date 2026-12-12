// Signing in with another provider's account (docs/design/external-login.md §8): the words for why the
// provider's answer did not sign one in (the server sends the sign-in page to #external=<why>), and for
// what came of confirming who one is there again (the page it came back to has #reauth=<what>). No DOM.
// The words are in the tables (words/<language>/external.json; admin-english.md).

import { words } from './words.mjs';

// Each reason's word, its key written whole (admin-english.md §2.2).
const LOGIN = {
  'no-role': 'external.login.no-role',
  'role-ambiguous': 'external.login.role-ambiguous',
  mfa: 'external.login.mfa',
  stale: 'external.login.stale',
  disabled: 'external.login.disabled',
  flow: 'external.login.flow',
  denied: 'external.login.denied',
  provider: 'external.login.provider',
  token: 'external.login.token',
  'name-taken': 'external.login.name-taken',
  'last-admin': 'external.login.last-admin',
  throttled: 'external.login.throttled',
};

const REAUTH = {
  session: 'external.reauth.session',
  'other-person': 'external.reauth.other-person',
};

/** Why the provider's answer did not sign one in, in words; null for nothing to say. */
export function loginWords(reason) {
  if (typeof reason !== 'string' || reason === '') return null;
  return words(Object.hasOwn(LOGIN, reason) ? LOGIN[reason] : 'session.sign-in-failed');
}

/** What came of confirming who one is at the provider: [words, ok]; null for nothing to say. */
export function reauthWords(reason) {
  if (typeof reason !== 'string' || reason === '') return null;
  if (reason === 'done') return [words('external.reauth.done'), true];
  const key = Object.hasOwn(REAUTH, reason) ? REAUTH[reason] : Object.hasOwn(LOGIN, reason) ? LOGIN[reason] : 'external.reauth.failed';
  return [words(key), false];
}

/** The value of `key` in a fragment such as "#external=flow" or "#reauth=done"; null when it has none. */
export function fragmentValue(hash, key) {
  const m = new RegExp(`^#${key}=([a-z-]{1,32})$`).exec(typeof hash === 'string' ? hash : '');
  return m ? m[1] : null;
}
