// The page store over the PHP save API (packages/server/Api.php): the same methods and
// results as store.mjs, so the editor uses either one. Two failures come from outside the
// API and are told apart here:
// - no answer at all becomes { ok: false, reason: 'network' }
// - an answer without the API's "wge" marker becomes { ok: false, reason: 'blocked' }:
//   a page that a server's WAF or error handler sent in its place (requirements §3.3)
// Spec: docs/design/server.md.

import { editionHeaders } from './edition-core.mjs';
import { editionGone } from './session.mjs';
import { words, wordsLang } from './words.mjs';

// keepalive lets a save started while the page closes finish, but browsers cap its body.
const KEEPALIVE_LIMIT = 60_000;
const langHeader = { 'x-wge-lang': wordsLang() };

export class StoreError extends Error {
  constructor(reason, serverMessage = '') {
    super(`page store: ${reason}`);
    this.reason = reason;
    // The words of the API's refusal (a front's, server.md §6.3), or "" when it gave none.
    this.serverMessage = serverMessage;
  }
}

// What the editor says when a page cannot be opened from the server and the API gave no words.
const LOAD_WORDS = {
  network: words('editor-aux.store.network'),
  // An answer not of the API: a WAF's page, which stops the same request again (server.md §2.3).
  blocked: words('editor-aux.store.blocked'),
  forbidden: words('editor-aux.store.forbidden'),
  unauthenticated: words('editor-aux.store.unauthenticated'),
  unavailable: words('editor-aux.store.unavailable'),
};

/**
 * Opens a page from the server for the editor: { store, page }, or { refused: { reason, message } }
 * with the words to show. Refused or not answered, the editor stops there and never keeps the page
 * in this browser instead: what was written there would never reach the server, though it would look
 * saved (server.md §6.3). The API's own words are shown as they are.
 */
export async function openServerPage(base, pageId, initialSource, { fetch = globalThis.fetch } = {}) {
  const store = createHttpStore(base, pageId, { fetch });
  try {
    return { store, page: await store.load(initialSource) };
  } catch (e) {
    const reason = e instanceof StoreError ? e.reason : 'network';
    const message = (e instanceof StoreError && e.serverMessage) || LOAD_WORDS[reason] || words('editor-aux.store.open-failed', { reason });
    return { refused: { reason, message } };
  }
}

export function createHttpStore(base, pageId, { fetch = globalThis.fetch } = {}) {
  async function call(path, body) {
    const url = `${base}/pages/${pageId}${path}`;
    const init = { cache: 'no-store', headers: langHeader };
    if (body !== undefined) {
      const json = JSON.stringify(body);
      Object.assign(init, {
        method: 'POST',
        // The custom header and JSON type make a cross-site request need a preflight,
        // which the API never grants (CSRF). Under /e/<id>/, what tells the edition this page is for
        // apart (edition-core.mjs editionHeaders): never saved into another edition that took its id.
        headers: { 'content-type': 'application/json', 'x-wge-request': '1', ...langHeader, ...editionHeaders(url) },
        body: json,
        keepalive: json.length < KEEPALIVE_LIMIT,
      });
    }
    let res;
    try {
      res = await fetch(url, init);
    } catch {
      return { ok: false, reason: 'network' };
    }
    let data = null;
    try {
      data = await res.json();
    } catch {
      // Not JSON: handled as "blocked" below.
    }
    if (data?.wge !== 1) return { ok: false, reason: 'blocked', status: res.status };
    // The edition is not at this address any more (renamed, or another has its id): said above the page.
    editionGone(data);
    delete data.wge;
    return data;
  }

  return {
    // Unlike the other methods, load throws: the editor cannot start without the page.
    async load(initialSource) {
      const res = await call('/load', { initialSource });
      if (!res.ok) throw new StoreError(res.reason, typeof res.message === 'string' ? res.message : '');
      delete res.ok;
      return res;
    },
    saveDraft: (source, baseRevision) => call('/draft', { source, baseRevision }),
    publish: (revision) => call('/publish', { revision }),
    undoPublish: (versionId, unpublish = false) => call('/undo-publish', unpublish ? { versionId, unpublish: true } : { versionId }),
    async listVersions() {
      const res = await call('/versions');
      return res.ok ? res.versions : [];
    },
    async getVersion(id) {
      const res = await call(`/versions/${id}`);
      return res.ok ? res.source : null;
    },
  };
}
