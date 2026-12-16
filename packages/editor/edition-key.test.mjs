// The edition an editor's page was opened for (edition-core.mjs rememberEdition and editionHeaders,
// session.mjs editionGone; docs/design/edition-rename.md §3.4): its key kept from the first ping only,
// sent with the writes to its own edition's API only; the two refusals told apart from the others. And
// every module that writes (the header x-wge-request, which the server asks of every write) sends the
// key, or is one whose writes never go under /e/<id>/.

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { editionHeaders, rememberEdition } from './edition-core.mjs';
import { editionGone } from './session.mjs';

const key = '1797444973731-0123456789ab';
const pingOf = (id, k) => ({ wge: 1, ok: true, edition: { id, label: id, state: 'preparing', key: k } });
const page = 'https://cms.example/e/2027/editor/index.html#p=top';

test('the key is kept from the first ping of the page\'s edition, and sent only to its own API', () => {
  // At the root (or without a page): nothing kept, nothing sent.
  rememberEdition(pingOf('2027', key), '/editor/index.html');
  rememberEdition(pingOf('2027', key), undefined);
  assert.deepEqual(editionHeaders('../api/pages/top/draft', page), {});
  // An edition's page: a ping of another edition, or a refusal, is not its own.
  rememberEdition(pingOf('2026', '1-aaaaaaaaaaaa'), '/e/2027/editor/index.html');
  rememberEdition({ wge: 1, ok: false, reason: 'unauthenticated' }, '/e/2027/editor/index.html');
  assert.deepEqual(editionHeaders('../api/pages/top/draft', page), {});
  rememberEdition(pingOf('2027', key), '/e/2027/editor/index.html');
  assert.deepEqual(editionHeaders('../api/pages/top/draft', page), { 'x-wge-edition-key': key });
  assert.deepEqual(editionHeaders('../../../api/pages/top/presence', page), {}, 'the root\'s ways: never');
  assert.deepEqual(editionHeaders('https://elsewhere.example/e/2027/api/pages/top/draft', page), {});
  assert.deepEqual(editionHeaders('../api/pages/top/draft', 'https://cms.example/editor/index.html'), {}, 'from a page at the root: never');
  assert.deepEqual(editionHeaders('../api/pages/top/draft'), {}, 'without a page (node): never');
  // A later ping (another edition took the id meanwhile) never changes what the page was opened for.
  rememberEdition(pingOf('2027', '9-bbbbbbbbbbbb'), '/e/2027/editor/index.html');
  assert.deepEqual(editionHeaders('../api/media', page), { 'x-wge-edition-key': key });
});

test('the two refusals of an edition no longer at its address are told apart from the others', () => {
  assert.equal(editionGone({ wge: 1, ok: false, reason: 'edition-renamed', id: '2025' }), true);
  assert.equal(editionGone({ wge: 1, ok: false, reason: 'edition-changed' }), true);
  for (const res of [null, { ok: false, reason: 'conflict' }, { ok: false, reason: 'not-in-edition' }, { ok: true }]) assert.equal(editionGone(res), false);
});

// The modules whose writes never name an edition: the site's own screens, whose ways an edition never
// has (Standalone::IN_EDITION: inquiries, plugins, a plugin's export, the site's source), and the
// go-between of the plugins' screens, whose fetch is plugin-host.mjs's (which sends the key). The editions'
// own screens (editions.mjs, edition-page.mjs) write at the server's root, /api/editions/<id>/…: they send
// the key the list gave with the edition (keyHeaders; edition-rename.md §8.2, the review of #367).
const APART = ['inquiries.mjs', 'plugins.mjs', 'plugin-export.mjs', 'source.mjs', 'plugin-host-core.mjs'];

test('every write sends the edition\'s key, or never names an edition: each of them, where it is sent', () => {
  const dir = new URL('./', import.meta.url);
  const read = (f) => readFileSync(new URL(f, dir), 'utf8');
  const modules = readdirSync(dir).filter((f) => f.endsWith('.mjs') && !f.endsWith('.test.mjs'));
  const writers = modules.filter((f) => read(f).includes("'x-wge-request': '1'"));
  assert.ok(writers.length >= 15, `the modules that write: ${writers.join(', ')}`);
  for (const f of APART) assert.ok(writers.includes(f), `${f} is still one that writes (else take it off the list)`);
  // Each POST, from where its method is said to its body (or the next 600 characters): its headers there
  // spread one of the two.
  const missing = [];
  let sites = 0;
  for (const f of modules.filter((m) => !APART.includes(m))) {
    const text = read(f);
    for (const m of text.matchAll(/method(?::| ===) 'POST'/g)) {
      sites++;
      const rest = text.slice(m.index, m.index + 600);
      const end = rest.search(/\bbody:/);
      if (!/\.\.\.(?:editionHeaders|keyHeaders)\(/.test(end === -1 ? rest : rest.slice(0, end))) missing.push(`${f}:${text.slice(0, m.index).split('\n').length}`);
    }
  }
  assert.ok(sites >= 15, `the writes read: ${sites}`);
  assert.deepEqual(missing, [], 'writing without the edition\'s key');
  assert.deepEqual(writers.filter((f) => !APART.includes(f) && !/\.\.\.(?:editionHeaders|keyHeaders)\(/.test(read(f))), [], 'a module that writes without either');
  assert.match(read('plugin-host.mjs'), /fetchIt = \(url, init = \{\}\) => fetch\(url, init\.method === 'POST' \? \{ \.\.\.init, headers: \{ \.\.\.init\.headers, \.\.\.editionHeaders\(url\) \} \}/, 'the plugins\' screens\' writes through the page carry it');
  // No module of its own: a front that passes the editor's files one by one passes edition-core.mjs already.
  assert.equal(readdirSync(dir).includes('edition-guard.mjs'), false);
});

test('the key the list gave with an edition, as the header of its writes at the root', async () => {
  const { keyHeaders } = await import('./edition-core.mjs');
  assert.deepEqual(keyHeaders(key), { 'x-wge-edition-key': key });
  for (const k of [null, undefined, '', 'x', `${key}\n`, 3]) assert.deepEqual(keyHeaders(k), {});
});

// The editions' screen names the edition it writes by its id, in the way or in the body (the edition a
// new one copies from): each such write passes the key of the row it showed (the second review of #367).
// The writes that name none: taking the last switch back, the move to folders.
test('every write of the editions\' screen that names an edition passes that row\'s key', () => {
  const text = readFileSync(new URL('editions.mjs', import.meta.url), 'utf8');
  const writes = [...text.matchAll(/\bcall\((`\/editions[^`]*`|'\/editions[^']*'),\s*([^\n]*)/g)].map((m) => ({ path: m[1], rest: m[2], line: text.slice(0, m.index).split('\n').length }));
  assert.ok(writes.length >= 14, `the writes read: ${writes.length}`);
  const unnamed = ["'/editions/undo-switch'", "'/editions/folders'"];
  const missing = writes.filter((w) => !unnamed.includes(w.path) && !/\{ key: /.test(w.rest)).map((w) => `${w.line}: ${w.path}`);
  assert.deepEqual(missing, [], 'a write naming an edition without its key');
});
