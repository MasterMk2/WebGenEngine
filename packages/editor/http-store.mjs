// The page store over the PHP save API (packages/server/Api.php): the same methods and
// results as store.mjs, so the editor uses either one. Two failures come from outside the
// API and are told apart here:
// - no answer at all becomes { ok: false, reason: 'network' }
// - an answer without the API's "wge" marker becomes { ok: false, reason: 'blocked' }:
//   a page that a server's WAF or error handler sent in its place (requirements §3.3)
// Spec: docs/design/server.md.

// keepalive lets a save started while the page closes finish, but browsers cap its body.
const KEEPALIVE_LIMIT = 60_000;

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
  network: 'サーバーに接続できませんでした。しばらくしてから開き直してください。',
  // An answer not of the API: a WAF's page, which stops the same request again (server.md §2.3).
  blocked: 'サーバーの応答を読み込めませんでした。サーバーの防御機能（WAF）が止めた可能性があります。サーバーの管理画面で、この管理画面のアドレスを WAF の対象から除外してください。',
  forbidden: 'このページを開く権限がありません。',
  unauthenticated: 'ログインの期限が切れました。ログインし直してから開き直してください。',
  unavailable: 'サーバーが一時的に使えません。しばらくしてから開き直してください。',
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
    const message = (e instanceof StoreError && e.serverMessage) || LOAD_WORDS[reason] || `サーバーの保存先を開けませんでした（エラーコード: ${reason}）。開き直してください。`;
    return { refused: { reason, message } };
  }
}

export function createHttpStore(base, pageId, { fetch = globalThis.fetch } = {}) {
  async function call(path, body) {
    const init = { cache: 'no-store' };
    if (body !== undefined) {
      const json = JSON.stringify(body);
      Object.assign(init, {
        method: 'POST',
        // The custom header and JSON type make a cross-site request need a preflight,
        // which the API never grants (CSRF).
        headers: { 'content-type': 'application/json', 'x-wge-request': '1' },
        body: json,
        keepalive: json.length < KEEPALIVE_LIMIT,
      });
    }
    let res;
    try {
      res = await fetch(`${base}/pages/${pageId}${path}`, init);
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
