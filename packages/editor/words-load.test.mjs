// Tests for how words.mjs reads its tables in the browser (docs/design/admin-english.md §2.7): a
// language's tables as one (words/<language>.json) in one request; where that cannot be read (a front
// that passes only the paths it knows, an answer that is no object), the groups one by one, as before,
// and packages/source's (what a source breaks, §36), said by its own code in the screen's language;
// Japanese and the screen's language side by side. And in a Worker (classic-worker.mjs), which has no
// document: its tables asked for as a page's, never read as node reads them (node:fs is not there: the
// Worker did not start), in the language its page named it by. On a stand-in for the page or the Worker
// (only what words.mjs reads of it), each case its own copy of the module.
// Usage: node --test packages/editor/words-load.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';

let copy = 0;

/**
 * words.mjs read as a page in $lang would read it, its requests answered by $answer(path) ({ status,
 * body }): the module and the paths asked, in the order asked, with how many were asked at once.
 */
async function load(lang, answer, groups = '') {
  const asked = [];
  let open = 0;
  let most = 0;
  globalThis.document = { cookie: `wge_lang=${lang}`, documentElement: { dataset: { wordsGroups: groups }, classList: { remove() {} } } };
  globalThis.location = { hostname: 'cms.example' };
  globalThis.fetch = async (url) => {
    const path = new URL(url).pathname.replace(/^.*\/editor\//, '');
    asked.push(path);
    open += 1;
    most = Math.max(most, open);
    await new Promise((resolve) => setTimeout(resolve, 5));
    open -= 1;
    const { status = 200, body } = answer(path);
    return { ok: status >= 200 && status < 300, status, json: async () => (typeof body === 'string' ? JSON.parse(body) : body) };
  };
  try {
    copy += 1;
    const module = await import(`./words.mjs?copy=${copy}`);
    return { module, asked, most };
  } finally {
    delete globalThis.document;
    delete globalThis.location;
    delete globalThis.fetch;
  }
}

test('the tables as one, in one request a language', async () => {
  const { module, asked } = await load('ja', (path) => (path === 'words/ja.json' ? { body: { 'common.save': '保存' } } : { status: 500 }));
  assert.deepEqual(asked, ['words/ja.json']);
  assert.equal(module.words('common.save'), '保存');
});

test('English: Japanese and English side by side, each as one', async () => {
  const { module, asked, most } = await load('en', (path) => ({
    'words/ja.json': { body: { 'a.only-ja': 'ja だけ', 'a.both': '両方' } },
    'words/en.json': { body: { 'a.both': 'both', 'a.count': { one: '{count} item', other: '{count} items' } } },
  })[path] ?? { status: 404 });
  assert.deepEqual([...asked].sort(), ['words/en.json', 'words/ja.json']);
  assert.equal(most, 2, 'both asked before either is answered');
  assert.equal(module.words('a.both'), 'both');
  assert.equal(module.words('a.only-ja'), 'ja だけ');
  assert.equal(module.words('a.count', { count: 1 }), '1 item');
  assert.equal(module.words('a.count', { count: 2 }), '2 items');
});

test('not read as one (404, a front that passes only the paths it knows): the groups, as before', async () => {
  const { module, asked } = await load('ja', (path) => {
    if (path === 'words/ja.json') return { status: 404 };
    if (path === 'words/ja/common.json') return { body: { 'common.save': '保存' } };
    if (path === 'words/ja/home.json') return { body: { 'home.title': 'ホーム' } };
    return { body: {} };
  }, 'home');
  assert.equal(asked[0], 'words/ja.json');
  assert.ok(asked.includes('words/ja/common.json') && asked.includes('words/ja/nav.json') && asked.includes('words/ja/home.json'), asked.join(' '));
  assert.equal(module.words('common.save'), '保存');
  assert.equal(module.words('home.title'), 'ホーム');
});

test('what a source breaks: with the groups one by one, its table beside the parser; the parser says it in the screen\'s language', async () => {
  const { said, textOf } = await import('../source/js/messages.mjs');
  const { asked } = await load('en', (path) => {
    if (path === 'words/ja.json' || path === 'words/en.json') return { status: 404 };
    if (path.endsWith('/source/words/ja/source-errors.json')) return { body: { 'source-errors.x': '{name} は日本語', 'source-errors.only-ja': '日本語だけ' } };
    if (path.endsWith('/source/words/en/source-errors.json')) return { body: { 'source-errors.x': '{name} in English' } };
    return { body: {} };
  });
  assert.equal(asked.filter((path) => path.endsWith('/source-errors.json')).length, 2, asked.join(' '));
  assert.equal(textOf(said('source-errors.x', { name: said('source-errors.x', { name: '{name}' }) })), '{name} in English in English');
  assert.equal(textOf(said('source-errors.only-ja')), '日本語だけ');
  // The tables as one hold it too: asked for nowhere else.
  const one = await load('ja', () => ({ body: { 'source-errors.x': '1 つの表の {name}' } }));
  assert.deepEqual(one.asked, ['words/ja.json']);
  assert.equal(textOf(said('source-errors.x', { name: 'a' })), '1 つの表の a');
});

for (const [what, body] of [['a list', ['x']], ['null', null], ['a string', 'text'], ['not JSON', '{broken']]) {
  test(`an answer that is ${what}: the groups`, async () => {
    const { module, asked } = await load('ja', (path) => {
      if (path === 'words/ja.json') return { body: what === 'a string' ? JSON.stringify(body) : body };
      return path === 'words/ja/common.json' ? { body: { 'common.save': '保存' } } : { body: {} };
    });
    assert.ok(asked.length > 1 && asked.includes('words/ja/common.json'));
    assert.equal(module.words('common.save'), '保存');
  });
}

test('a key such as __proto__ is a word like any other', async () => {
  const { module } = await load('ja', () => ({ body: '{"__proto__":"x","toString":"y"}' }));
  assert.equal(module.words('__proto__'), 'x');
  assert.equal(module.words('toString'), 'y');
});

/** words.mjs read as a Worker named $name would read it: no document; the paths asked, or why it was not read. */
async function loadInWorker(name, answer) {
  const asked = [];
  globalThis.WorkerGlobalScope = class {};
  globalThis.self = { name };
  globalThis.location = { hostname: 'cms.example' };
  globalThis.fetch = async (url) => {
    const path = new URL(url).pathname.replace(/^.*\/editor\//, '');
    asked.push(path);
    const { status = 200, body } = answer(path);
    return { ok: status >= 200 && status < 300, status, json: async () => body };
  };
  try {
    copy += 1;
    return { module: await import(`./words.mjs?copy=${copy}`), asked, failed: null };
  } catch (e) {
    return { module: null, asked, failed: e };
  } finally {
    for (const name of ['WorkerGlobalScope', 'self', 'location', 'fetch']) delete globalThis[name];
  }
}

// Words that are in no table of the disk: read as node reads them, they would not be there.
const IN_WORKER = { 'words/ja.json': { body: { 'common.save': 'Worker の表' } }, 'words/en.json': { body: { 'common.save': 'the Worker’s table' } } };
const workerTables = (path) => IN_WORKER[path] ?? { status: 404 };

test('a Worker named by its page\'s language: the tables as one, asked for as a page asks, node:fs never read', async () => {
  const ja = await loadInWorker('ja', workerTables);
  assert.equal(ja.failed, null);
  assert.deepEqual(ja.asked, ['words/ja.json']);
  assert.equal(ja.module.words('common.save'), 'Worker の表');
  assert.equal(ja.module.wordsLang(), 'ja');
  const en = await loadInWorker('en', workerTables);
  assert.equal(en.failed, null);
  assert.deepEqual([...en.asked].sort(), ['words/en.json', 'words/ja.json']);
  assert.equal(en.module.words('common.save'), 'the Worker’s table');
  assert.equal(en.module.wordsLang(), 'en');
});

test('a Worker of any other name is not read (its page then does the work itself): no language guessed, nothing asked', async () => {
  for (const name of ['', 'JA', 'en-US', ' ja', 'ja ', 'ja,en', 'fr', 'auto', '__proto__', undefined, ['ja']]) {
    const { module, asked, failed } = await loadInWorker(name, workerTables);
    assert.equal(module, null, JSON.stringify(name));
    assert.match(failed.message, /^words: /, JSON.stringify(name));
    assert.deepEqual(asked, [], JSON.stringify(name));
  }
});

test('a Worker whose tables cannot be read as one is not read either: it has no page to name the groups', async () => {
  for (const answer of [() => ({ status: 404 }), () => ({ body: ['x'] }), (path) => (path === 'words/ja.json' ? { status: 500 } : workerTables(path))]) {
    const { module, asked, failed } = await loadInWorker('en', answer);
    assert.equal(module, null);
    assert.match(failed.message, /^words: /);
    assert.deepEqual([...asked].sort(), ['words/en.json', 'words/ja.json']);
  }
});
