// Passkeys in the browser (docs/design/passkey.md): the server's options turned into what
// navigator.credentials takes, the browser's answer into what the server reads (base64url text),
// and the words for what went wrong in the browser. No DOM here; login.mjs and account.mjs use it.

import { words, wordsLocale } from './words.mjs';

/** base64url (no padding) to bytes. */
export function fromB64(text) {
  const plain = text.replace(/-/g, '+').replace(/_/g, '/');
  return Uint8Array.from(atob(plain + '='.repeat((4 - (plain.length % 4)) % 4)), (c) => c.charCodeAt(0));
}

/** Bytes (an ArrayBuffer or a view of one) to base64url without padding. */
export function toB64(bytes) {
  const view = bytes instanceof ArrayBuffer ? new Uint8Array(bytes) : new Uint8Array(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  let binary = '';
  for (const b of view) binary += String.fromCharCode(b);
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

/** Whether a host is an IP address, which cannot be a passkey's site (WebAuthn). */
export function isIpHost(host) {
  return /^\d{1,3}(?:\.\d{1,3}){3}$/.test(host) || host.startsWith('[') || host.includes(':');
}

/** Whether passkeys can be used on this page: the browser has them, and the address is a name. */
export function passkeysHere(win = globalThis) {
  return typeof win.PublicKeyCredential === 'function' && !isIpHost(win.location?.hostname ?? '');
}

/** The server's options for signing in, as navigator.credentials.get takes them. */
export function requestOptions(o) {
  return { ...o, challenge: fromB64(o.challenge), allowCredentials: (o.allowCredentials ?? []).map((c) => ({ ...c, id: fromB64(c.id) })) };
}

/** The server's options for registering, as navigator.credentials.create takes them. */
export function creationOptions(o) {
  return {
    ...o,
    challenge: fromB64(o.challenge),
    user: { ...o.user, id: fromB64(o.user.id) },
    excludeCredentials: (o.excludeCredentials ?? []).map((c) => ({ ...c, id: fromB64(c.id) })),
  };
}

/** What the server reads to sign in, from navigator.credentials.get's answer. */
export function assertionBody(credential) {
  const r = credential.response;
  return {
    id: toB64(credential.rawId),
    clientDataJSON: toB64(r.clientDataJSON),
    authenticatorData: toB64(r.authenticatorData),
    signature: toB64(r.signature),
    userHandle: r.userHandle ? toB64(r.userHandle) : null,
  };
}

/** What the server reads to register, from navigator.credentials.create's answer, with the passkey's name. */
export function attestationBody(credential, name) {
  const r = credential.response;
  return {
    name,
    id: toB64(credential.rawId),
    clientDataJSON: toB64(r.clientDataJSON),
    attestationObject: toB64(r.attestationObject),
    transports: typeof r.getTransports === 'function' ? r.getTransports() : [],
  };
}

/**
 * The words for an error the browser raised while asking the device (`kind`: 'sign-in' or 'add').
 * NotAllowedError is both "cancelled" and "timed out", and also "no passkey for this site here".
 */
export function browserProblem(error, kind) {
  const name = error?.name ?? '';
  if (name === 'NotAllowedError' || name === 'AbortError') return kind === 'add' ? words('passkey.browser.cancelled-add') : words('passkey.browser.cancelled-sign-in');
  if (name === 'InvalidStateError') return words('passkey.browser.exists');
  if (name === 'SecurityError') return words('passkey.browser.address');
  if (name === 'NotSupportedError') return words('passkey.browser.not-supported');
  // One not listed: its name for whoever helps, labelled as the other screens do (wording.md).
  if (/^[A-Za-z]{1,40}$/.test(name)) return kind === 'add' ? words('passkey.browser.add-failed-code', { code: name }) : words('passkey.browser.sign-in-failed-code', { code: name });
  return kind === 'add' ? words('passkey.browser.add-failed') : words('passkey.browser.sign-in-failed');
}

// Passkeys this browser has seen told of after signing in (or added itself). Kept in the browser:
// someone else signed in elsewhere cannot mark them seen here (passkey.md §2.8). Each is named by its
// number and when it was added, never the number alone: another passkey given the same number (one
// deleted, then another added; another person's on a shared browser) is told of (the re-review's N1).
const SEEN = 'wge-passkeys-seen';

const seenKey = (p) => (Number.isInteger(p?.id) && Number.isInteger(p?.createdAt) ? `${p.id}:${p.createdAt}` : null);

function seenIn(storage) {
  try {
    const list = JSON.parse(storage?.getItem(SEEN) ?? '[]');
    return Array.isArray(list) ? list.filter((k) => typeof k === 'string' && /^\d+:\d+$/.test(k)) : [];
  } catch {
    return [];
  }
}

/** Of the passkeys the server says were added lately (newPasskeys), those this browser has not seen. */
export function unseenPasskeys(list, storage = globalThis.localStorage) {
  if (!Array.isArray(list)) return [];
  const seen = new Set(seenIn(storage));
  return list.filter((p) => seenKey(p) !== null && typeof p.name === 'string' && !seen.has(seenKey(p)));
}

/** One passkey told of after signing in, in words: its name and when it was added. */
export function addedWords(p) {
  const when = new Date(p.createdAt).toLocaleString(wordsLocale(), { dateStyle: 'medium', timeStyle: 'short' });
  return words('passkey.added', { name: p.name, when });
}

/** Marks passkeys ({id, createdAt}, as the server gives them) seen in this browser (the last 50 kept). */
export function markSeen(passkeys, storage = globalThis.localStorage) {
  try {
    const all = [...new Set([...seenIn(storage), ...(Array.isArray(passkeys) ? passkeys : []).map(seenKey).filter((k) => k !== null)])].slice(-50);
    storage?.setItem(SEEN, JSON.stringify(all));
  } catch {
    // A browser that keeps nothing: told again next time.
  }
}

/**
 * Signs in with a passkey: the server's challenge, the device, then the server's check. `call` is
 * session.mjs's. Answers the server's answer, or { ok: false, reason: 'browser', message }.
 */
export async function signInWithPasskey(call, credentials = globalThis.navigator?.credentials) {
  const begun = await call('/login/passkey/begin', {});
  if (begun.ok !== true) return begun;
  let credential;
  try {
    credential = await credentials.get({ publicKey: requestOptions(begun.publicKey) });
  } catch (error) {
    return { ok: false, reason: 'browser', message: browserProblem(error, 'sign-in') };
  }
  return call('/login/passkey', assertionBody(credential));
}
