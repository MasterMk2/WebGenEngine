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

// The modules whose writes never go under /e/<id>/: the editions' own ways at the server's root
// (editions.mjs, edition-page.mjs: `${root}api`), the site's own screens whose ways an edition never has
// (Standalone::IN_EDITION: inquiries, plugins, a plugin's export, the site's source), and the go-between
// of the plugins' screens, whose fetch is plugin-host.mjs's (which sends the key).
const APART = ['editions.mjs', 'edition-page.mjs', 'inquiries.mjs', 'plugins.mjs', 'plugin-export.mjs', 'source.mjs', 'plugin-host-core.mjs'];

test('every module that writes sends the edition\'s key, or never writes under /e/<id>/', () => {
  const dir = new URL('./', import.meta.url);
  const read = (f) => readFileSync(new URL(f, dir), 'utf8');
  const writers = readdirSync(dir).filter((f) => f.endsWith('.mjs') && !f.endsWith('.test.mjs')).filter((f) => read(f).includes("'x-wge-request': '1'"));
  assert.ok(writers.length >= 15, `the modules that write: ${writers.join(', ')}`);
  const missing = writers.filter((f) => !APART.includes(f) && !/editionHeaders\(/.test(read(f)));
  assert.deepEqual(missing, [], 'writing without the edition\'s key');
  for (const f of APART) assert.ok(writers.includes(f), `${f} is still one that writes (else take it off the list)`);
  assert.match(read('plugin-host.mjs'), /fetchIt = \(url, init = \{\}\) => fetch\(url, init\.method === 'POST' \? \{ \.\.\.init, headers: \{ \.\.\.init\.headers, \.\.\.editionHeaders\(url\) \} \}/, 'the plugins\' screens\' writes through the page carry it');
  // No module of its own: a front that passes the editor's files one by one passes edition-core.mjs already.
  assert.equal(readdirSync(dir).includes('edition-guard.mjs'), false);
});
