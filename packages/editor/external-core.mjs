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
  'link-limit': 'external.login.link-limit',
};

/** A link begins by itself at most once in this long in one browser (external-login.md §8.1). */
export const LINK_GAP_MS = 120_000;

/** Whether a link may begin by itself now: the last time one did ($last, as kept in localStorage) LINK_GAP_MS ago or more. */
export function linkMayStart(last, now) {
  const at = Number(last);
  return last === null || !Number.isFinite(at) || at > now || now - at >= LINK_GAP_MS;
}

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

/**
 * A link that begins signing in with the provider at once (external-login.md §8.1): "#external=start",
 * or "#external=start&next=<the page, encodeURIComponent'd>". Null for any other fragment (a refusal
 * coming back, "#external=flow", never begins again). The page is as written, not yet checked: the
 * sign-in page checks it as every #next= (session.mjs PAGES), and the server again.
 */
export function startLink(hash) {
  const m = /^#external=start(?:&next=([A-Za-z0-9._%-]{1,200}))?$/.exec(typeof hash === 'string' ? hash : '');
  if (!m) return null;
  let next = '';
  try {
    next = m[1] === undefined ? '' : decodeURIComponent(m[1]);
  } catch {
    // A broken escape: the home.
  }
  return { next };
}

/** Resolves once `doc` (the page's document) is in front: at once when it is, else at its visibilitychange to visible. */
export function whenShown(doc) {
  if (doc.visibilityState === 'visible') return Promise.resolve();
  return new Promise((shown) => {
    const seen = () => {
      if (doc.visibilityState !== 'visible') return;
      doc.removeEventListener('visibilitychange', seen);
      shown();
    };
    doc.addEventListener('visibilitychange', seen);
  });
}

/** The value of `key` in a fragment such as "#external=flow" or "#reauth=done"; null when it has none. */
export function fragmentValue(hash, key) {
  const m = new RegExp(`^#${key}=([a-z-]{1,32})$`).exec(typeof hash === 'string' ? hash : '');
  return m ? m[1] : null;
}
