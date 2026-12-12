// Tests of one screen's talk on its port (hostSession() in plugin-host-core.mjs; docs/design/
// plugin-admin-ui.md §2.1), end to end in node: the frame's module (plugin-ui/api.mjs, on a window of the
// tests' own) and the editor's side joined by a real MessageChannel, the server a fetch of the tests'.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { hostSession, LIMITS, readRequest, screenOf } from './plugin-host-core.mjs';
import { connect, WgeError } from './plugin-ui/api.mjs';

const STALL = { id: 'stall', label: '出展', title: 'name', fields: [{ name: 'name', label: '名前', type: 'text', required: true, max: 60 }] };
const PING = { ok: true, site: true, siteName: '合成の祭', langs: ['ja'], types: [STALL], account: { name: 'kakite', role: 'writer', can: ['edit'] } };

function frameWindow() {
  const listeners = new Set();
  return {
    parent: { name: 'the editor' },
    addEventListener: (type, f) => type === 'message' && listeners.add(f),
    removeEventListener: (type, f) => type === 'message' && listeners.delete(f),
    send: (event) => [...listeners].forEach((f) => f(event)),
  };
}

// A server of the tests': each fetch kept; the answers by path.
function server(answers) {
  const asked = [];
  const fetchIt = async (url, init) => {
    asked.push({ url, method: init.method ?? 'GET', headers: init.headers ?? {}, body: init.body ? JSON.parse(init.body) : null });
    const reply = answers[url];
    if (reply === 'network') throw new TypeError('failed to fetch');
    return { json: async () => (typeof reply === 'function' ? reply() : reply) };
  };
  return { asked, fetchIt };
}

// The editor's side and the frame's, joined. `drafts` as the server's row says.
function joined({ drafts = true, answers = {}, now = () => 0 } = {}) {
  const screen = screenOf({ ok: true, screens: [{ id: 'stall-map', name: '出展の地図', label: '出展の地図', who: 'edit', types: ['stall'], drafts }] }, 'stall-map', PING.types);
  const { asked, fetchIt } = server(answers);
  const channel = new MessageChannel();
  const lines = [];
  const heights = [];
  let readyCalls = 0;
  const session = hostSession({ post: (m) => channel.port1.postMessage(m), fetchIt, now, notify: (t) => lines.push(t), resize: (h) => heights.push(h), onReady: () => readyCalls++, ping: PING, screen, langs: PING.langs });
  channel.port1.onmessage = (e) => session.receive(e.data, e.ports.length);
  const win = frameWindow();
  const api = connect(win);
  win.send({ source: win.parent, data: { wge: 'plugin-ui', v: 1 }, ports: [channel.port2] });
  return { api, session, asked, lines, heights, ready: () => readyCalls, end: () => channel.port1.close() };
}

test('through the port: the context, a list, a thing, a save with the mark, a line and a height', async () => {
  const t = joined({ answers: {
    '../api/pages': { wge: 1, ok: true, pages: [{ id: 'top' }], entries: [{ id: 'data-stall-a1', type: 'stall', key: 'a1', title: '合成の店', published: false, savedAt: 1 }, { id: 'data-event-x', type: 'event', key: 'x', title: 'ほか', published: true }] },
    '../api/pages/data-stall-a1/load': { wge: 1, ok: true, draft: { source: '{"v":1,"fields":{"name":"合成の店"}}', revision: 4 }, published: null, unpublishedChanges: true, meta: null },
    '../api/pages/data-stall-a1/draft': { wge: 1, ok: true, revision: 5, unpublishedChanges: true },
  } });
  const context = await t.api.context();
  assert.equal(t.ready(), 1);
  assert.deepEqual(context, { plugin: { id: 'stall-map', name: '出展の地図', version: '' }, site: { name: '合成の祭', langs: ['ja'], kind: 'site' }, user: { role: 'edit' }, types: [STALL] });
  assert.deepEqual(await t.api.entries.list('stall'), [{ id: 'data-stall-a1', key: 'a1', title: '合成の店', published: false }]);
  const one = await t.api.entries.get('data-stall-a1');
  assert.deepEqual(one, { id: 'data-stall-a1', type: 'stall', key: 'a1', values: { name: '合成の店' }, tr: {}, revision: 4, published: false, changed: true });
  assert.deepEqual(await t.api.entries.saveDraft(one.id, { ...one.values, name: '合成の店（改）' }, one.revision), { revision: 5 });
  assert.equal(await t.api.notify('保存しました'), null);
  assert.equal(await t.api.resize(9000), 4000);
  assert.deepEqual(t.lines, ['プラグイン「出展の地図」：保存しました']);
  assert.deepEqual(t.heights, [4000]);
  // What went to the server: fixed paths, each with the screen's mark (reading ones too).
  assert.deepEqual(t.asked.map((a) => [a.method, a.url, a.headers['x-wge-via'] ?? null]), [['GET', '../api/pages', 'plugin:stall-map'], ['POST', '../api/pages/data-stall-a1/load', 'plugin:stall-map'], ['POST', '../api/pages/data-stall-a1/draft', 'plugin:stall-map']]);
  assert.deepEqual(t.asked[2].body, { source: '{\n  "v": 1,\n  "fields": {\n    "name": "合成の店（改）"\n  }\n}\n', baseRevision: 4 });
  assert.equal(t.session.waiting, 0);
  t.end();
});

test('refusals come back as WgeError, and nothing reaches the server for them', async () => {
  const t = joined({ drafts: false, answers: { '../api/pages/data-stall-a1/load': { wge: 1, ok: false, reason: 'not-loaded', message: '' }, '../api/pages': 'network' } });
  const refused = async (p) => p.then(() => null, (e) => (e instanceof WgeError ? e.reason : `not a WgeError: ${e}`));
  assert.equal(await refused(t.api.entries.saveDraft('data-stall-a1', { name: 'x' }, 1)), 'no-drafts');
  assert.equal(await refused(t.api.entries.create('stall', { name: 'x' })), 'no-drafts');
  assert.equal(await refused(t.api.entries.get('data-event-x')), 'not-own-type');
  assert.equal(await refused(t.api.entries.list('event')), 'not-own-type');
  assert.equal(await refused(t.api.notify('a\nb')), 'invalid');
  assert.deepEqual(t.asked, [], 'none of those asked the server');
  assert.equal(await refused(t.api.entries.get('data-stall-a1')), 'not-loaded');
  assert.equal(await refused(t.api.entries.list('stall')), 'network');
  assert.equal(t.session.waiting, 0, 'the limits\' count given back after a failure too');
  t.end();
});

test('the limits on the port: requests waiting at once beyond 8 are refused busy', async () => {
  let release;
  const held = new Promise((r) => (release = r));
  const t = joined({ answers: { '../api/pages': async () => { await held; return { wge: 1, ok: true, entries: [] }; } } });
  await t.api.context();
  const waiting = Array.from({ length: LIMITS.waiting }, () => t.api.entries.list('stall').then(() => 'ok', (e) => e.reason));
  const ninth = await t.api.entries.get('data-stall-a1').then(() => 'ok', (e) => e.reason);
  assert.equal(ninth, 'busy');
  release();
  assert.deepEqual(await Promise.all(waiting), Array(LIMITS.waiting).fill('ok'));
  t.end();
});

test('nothing before the module says it is there; nothing answered once closed', async () => {
  const screen = screenOf({ ok: true, screens: [{ id: 'p', label: 'P', types: ['stall'] }] }, 'p', PING.types);
  const posted = [];
  let readyCalls = 0;
  const s = hostSession({ post: (m) => posted.push(m), fetchIt: async () => ({ json: async () => ({ wge: 1, ok: true, entries: [] }) }), notify: () => {}, resize: () => {}, onReady: () => readyCalls++, ping: PING, screen });
  await s.receive({ id: 1, op: 'context' }, 0);
  await s.receive({ wge: 'ready', v: 1 }, 1);
  await s.receive({ wge: 'ready', v: 2 }, 0);
  assert.deepEqual([posted, s.ready, readyCalls], [[], false, 0], 'a request, a ready with a port, another mark: nothing');
  await s.receive({ wge: 'ready', v: 1 }, 0);
  assert.deepEqual([s.ready, readyCalls], [true, 1]);
  await s.receive({ wge: 'ready', v: 1 }, 0);
  assert.equal(readyCalls, 1, 'once');
  await s.receive({ op: 'context' }, 0);
  assert.deepEqual(posted, [], 'a request with no id: not answered');
  await s.receive({ id: 2, op: 'fetch', args: { url: '/api/users' } }, 0);
  assert.deepEqual(posted.pop(), { id: 2, ok: false, reason: 'unknown-op', message: '知らない操作です。' });
  await s.receive({ id: 5, op: 'context', url: '/api/users' }, 0);
  assert.deepEqual(posted.pop(), { id: 5, ok: false, reason: 'bad-request', message: '要求の形が違います。' });
  const pending = s.receive({ id: 3, op: 'entries.list', args: { type: 'stall' } }, 0);
  s.close();
  await pending;
  await s.receive({ id: 4, op: 'context' }, 0);
  assert.deepEqual(posted, [], 'closed: neither the answer on its way nor a new one');
});

test('a request that throws while it is read is dropped; the port goes on (the review of #286)', async () => {
  const screen = screenOf({ ok: true, screens: [{ id: 'p', label: 'P', types: ['stall'] }] }, 'p', PING.types);
  const posted = [];
  const s = hostSession({ post: (m) => posted.push(m), fetchIt: async () => ({ json: async () => ({ wge: 1, ok: true }) }), notify: () => {}, resize: () => {}, ping: PING, screen });
  await s.receive({ wge: 'ready', v: 1 }, 0);
  // What a port does not carry (a getter that throws, keys that throw), given to the session itself.
  const throwing = { get id() { throw new Error('read'); }, op: 'context' };
  const keysThrow = new Proxy({ id: 9, op: 'context' }, { ownKeys() { throw new Error('keys'); } });
  // Both throw where the request is read: what the session's try is for.
  assert.throws(() => readRequest(throwing), /read/);
  assert.throws(() => readRequest(keysThrow), /keys/);
  await s.receive(throwing, 0);
  await s.receive(keysThrow, 0);
  assert.deepEqual(posted, [], 'nothing answered: the request could not be read');
  assert.equal(s.waiting, 0, 'nothing counted');
  await s.receive({ id: 7, op: 'context' }, 0);
  assert.equal(posted.length, 1);
  assert.deepEqual([posted[0].id, posted[0].ok], [7, true], 'the next request answered as before');
});
