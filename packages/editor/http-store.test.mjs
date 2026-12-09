// node --test packages/editor/http-store.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { createHttpStore, openServerPage, StoreError } from './http-store.mjs';

// Records each request and answers with `reply(url, init)`: { status, body } or a throw.
function fakeFetch(reply) {
  const calls = [];
  const fetch = async (url, init = {}) => {
    calls.push({ url, init });
    const r = reply(url, init);
    return {
      status: r.status,
      ok: r.status < 300,
      json: async () => (typeof r.body === 'string' ? JSON.parse(r.body) : r.body),
    };
  };
  return { fetch, calls };
}

test('posts JSON with the custom header and drops the marker from the answer', async () => {
  const { fetch, calls } = fakeFetch(() => ({ status: 200, body: { wge: 1, ok: true, revision: 3, savedAt: 5 } }));
  const store = createHttpStore('../api', 'top', { fetch });
  assert.deepEqual(await store.saveDraft('A', 2), { ok: true, revision: 3, savedAt: 5 });
  const { url, init } = calls[0];
  assert.equal(url, '../api/pages/top/draft');
  assert.equal(init.method, 'POST');
  assert.equal(init.headers['x-wge-request'], '1');
  assert.equal(init.headers['content-type'], 'application/json');
  assert.deepEqual(JSON.parse(init.body), { source: 'A', baseRevision: 2 });
  assert.equal(init.keepalive, true);
});

test('a conflict from the API comes back as the API sent it', async () => {
  const draft = { source: 'B', revision: 4, savedAt: 9 };
  const { fetch } = fakeFetch(() => ({ status: 409, body: { wge: 1, ok: false, reason: 'conflict', draft } }));
  const store = createHttpStore('../api', 'top', { fetch });
  assert.deepEqual(await store.saveDraft('A', 2), { ok: false, reason: 'conflict', draft });
});

test('an answer without the marker is a block, such as a WAF page', async () => {
  const waf = fakeFetch(() => ({ status: 403, body: '<html>Forbidden</html>' }));
  assert.deepEqual(await createHttpStore('../api', 'top', waf).saveDraft('A', 0), { ok: false, reason: 'blocked', status: 403 });
  const otherJson = fakeFetch(() => ({ status: 200, body: { ok: true } }));
  assert.equal((await createHttpStore('../api', 'top', otherJson).publish(1)).reason, 'blocked');
});

test('no answer is a network failure', async () => {
  const { fetch } = fakeFetch(() => {
    throw new TypeError('Failed to fetch');
  });
  assert.deepEqual(await createHttpStore('../api', 'top', { fetch }).publish(1), { ok: false, reason: 'network' });
});

test('large drafts are sent without keepalive, which browsers cap', async () => {
  const { fetch, calls } = fakeFetch(() => ({ status: 200, body: { wge: 1, ok: true } }));
  await createHttpStore('../api', 'top', { fetch }).saveDraft('x'.repeat(70_000), 0);
  assert.equal(calls[0].init.keepalive, false);
});

test('reads versions with GET, and load throws when the page cannot be opened', async () => {
  const { fetch, calls } = fakeFetch((url) => {
    if (url.endsWith('/versions')) return { status: 200, body: { wge: 1, ok: true, versions: [{ id: 1 }] } };
    if (url.endsWith('/versions/1')) return { status: 200, body: { wge: 1, ok: true, source: 'A' } };
    if (url.endsWith('/versions/2')) return { status: 404, body: { wge: 1, ok: false, reason: 'not-found' } };
    return { status: 500, body: { wge: 1, ok: false, reason: 'storage' } };
  });
  const store = createHttpStore('../api', 'top', { fetch });
  assert.deepEqual(await store.listVersions(), [{ id: 1 }]);
  assert.equal(calls[0].init.method, undefined);
  assert.equal(await store.getVersion(1), 'A');
  assert.equal(await store.getVersion(2), null);
  await assert.rejects(store.load('A'), (e) => e instanceof StoreError && e.reason === 'storage');
});

// A page the server refuses to open (server.md §6.3): the editor stops with these words and never
// keeps the page in this browser instead, so there is no store to write to.
test('a page refused or not answered is not opened, with the front’s words or the editor’s', async () => {
  const answers = {
    forbidden: { status: 403, body: { wge: 1, ok: false, reason: 'forbidden', message: 'この範囲は編集できません。' } },
    unauthenticated: { status: 401, body: { wge: 1, ok: false, reason: 'unauthenticated' } },
    unavailable: { status: 503, body: { wge: 1, ok: false, reason: 'unavailable', message: '保守のため止めています。' } },
    unavailableBare: { status: 503, body: { wge: 1, ok: false, reason: 'unavailable' } },
    deleted: { status: 409, body: { wge: 1, ok: false, reason: 'deleted' } },
    storage: { status: 500, body: { wge: 1, ok: false, reason: 'storage' } },
    waf: { status: 403, body: '"<html>blocked</html>"' },
  };
  const opened = {};
  for (const [name, answer] of Object.entries(answers)) {
    const { fetch } = fakeFetch(() => answer);
    opened[name] = await openServerPage('../api', 'top', 'A', { fetch });
  }
  const { fetch: down } = fakeFetch(() => {
    throw new TypeError('Failed to fetch');
  });
  opened.network = await openServerPage('../api', 'top', 'A', { fetch: down });
  assert.deepEqual(opened.forbidden, { refused: { reason: 'forbidden', message: 'この範囲は編集できません。' } });
  assert.deepEqual(opened.unauthenticated, { refused: { reason: 'unauthenticated', message: 'ログインの期限が切れました。ログインし直してから開き直してください。' } });
  assert.deepEqual(opened.unavailable, { refused: { reason: 'unavailable', message: '保守のため止めています。' } });
  assert.deepEqual(opened.unavailableBare, { refused: { reason: 'unavailable', message: 'サーバーが一時的に使えません。しばらくしてから開き直してください。' } });
  assert.equal(opened.deleted.refused.reason, 'deleted');
  assert.deepEqual(opened.storage, { refused: { reason: 'storage', message: 'サーバーの保存先を開けませんでした（エラーコード: storage）。開き直してください。' } });
  assert.deepEqual(opened.waf, { refused: { reason: 'blocked', message: 'サーバーの応答を読み込めませんでした。サーバーの防御機能（WAF）が止めた可能性があります。サーバーの管理画面で、この管理画面のアドレスを WAF の対象から除外してください。' } });
  assert.deepEqual(opened.network, { refused: { reason: 'network', message: 'サーバーに接続できませんでした。しばらくしてから開き直してください。' } });
  for (const o of Object.values(opened)) assert.equal(o.store, undefined);
});

test('a page opened from the server comes with the store it is saved by', async () => {
  const { fetch, calls } = fakeFetch((url) => (url.endsWith('/load')
    ? { status: 200, body: { wge: 1, ok: true, draft: { source: 'A', revision: 2, savedAt: 5 }, published: null, unpublishedChanges: true } }
    : { status: 200, body: { wge: 1, ok: true, revision: 3, savedAt: 6 } }));
  const { store, page, refused } = await openServerPage('../api', 'top', 'A', { fetch });
  assert.equal(refused, undefined);
  assert.deepEqual(page, { draft: { source: 'A', revision: 2, savedAt: 5 }, published: null, unpublishedChanges: true });
  assert.deepEqual(await store.saveDraft('B', 2), { ok: true, revision: 3, savedAt: 6 });
  assert.equal(calls[1].url, '../api/pages/top/draft');
});

test('a refused load keeps the front’s words', async () => {
  const { fetch } = fakeFetch(() => ({ status: 403, body: { wge: 1, ok: false, reason: 'forbidden', message: '権限がありません。' } }));
  await assert.rejects(createHttpStore('../api', 'top', { fetch }).load('A'), (e) => e instanceof StoreError && e.reason === 'forbidden' && e.serverMessage === '権限がありません。');
});
