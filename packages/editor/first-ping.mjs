// The page's first GET ../api/ping, asked once for everything that reads it while the page loads
// (docs/design/editor-ux.md §4.1.4, #386): the navigation (admin-nav.mjs) and the screen's own script
// (and the home's list of what waits, home-inbox.mjs) each asked it before, two or three times for one
// screen. Only that first look is shared: reading it again later (signing in again in place, after a
// save, on a timer) is always a new request (session.mjs call('/ping'), pingOf()). The answer is kept
// as it came (its status and its JSON, or null where no answer came), and each reader makes of it what
// it made of its own request before. The screen's language goes with it, as call() sends it (the
// server's words, admin-english.md §4.3). Only ../api/ping beside the page: an edition's editor
// (/e/<id>/editor/) asks its own; the root's (edition-page.mjs) is another request there, and this one
// where it is the same address (a screen of the root's editor: isFirstPing()).

import { wordsLang } from './words.mjs';

let first = null;

/**
 * The first ping's answer: {status, data} (data undefined where the body is not JSON), or null where
 * no answer came (no network). The same promise for every reader of this page.
 */
export function firstPing() {
  first ??= Promise.resolve()
    .then(() => globalThis.fetch('../api/ping', { cache: 'no-store', headers: { 'x-wge-lang': wordsLang() } }))
    .then(async (res) => ({ status: res.status, data: await res.json().catch(() => undefined) }), () => null);
  return first;
}

/** Whether `url` (as a page's script would fetch it) is the first ping's address. */
export function isFirstPing(url, base = globalThis.location?.href) {
  try {
    return new URL(url, base).href === new URL('../api/ping', base).href;
  } catch {
    return false;
  }
}

/** The answer as the navigation read it (admin-nav.mjs): the API's (a copy), else null. */
export function apiAnswerOf(raw) {
  return raw?.data?.wge === 1 ? structuredClone(raw.data) : null;
}
