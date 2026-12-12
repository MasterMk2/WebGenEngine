// No module of the editor listens to the window's "message" (docs/design/plugin-admin-ui.md §2.1 の 3):
// a plugin's screen talks to the editor only on the port the editor made, so a message posted to the
// editor's window by a frame or another window does nothing. Read from every module and page of the
// editor, but plugin-ui/ (what runs in the plugin's frame: api.mjs takes its port from its own window
// once, as plugin-ui-api.test.mjs holds it). A port's onmessage is allowed, and the onmessage of a
// dedicated Worker the module made itself (its answers come from that Worker alone); nothing else.
// A Worker's entry file (a name that ends in -worker.mjs, classic-worker.mjs only, held below) is not
// read for that either: it runs only in the Worker, whose global scope (self) has no window, so it may
// listen there. In its stead it is held that no module nor page imports it (from, import(), a page's
// <script src>) and that it is named only as new Worker(new URL('./…-worker.mjs', import.meta.url),
// { type: 'module' }).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));

function files(dir, rel = '') {
  const out = [];
  for (const entry of readdirSync(join(dir, rel), { withFileTypes: true })) {
    const path = rel ? `${rel}/${entry.name}` : entry.name;
    if (entry.isDirectory()) {
      if (path !== 'plugin-ui') out.push(...files(dir, path));
    } else if (/\.(?:mjs|js|html)$/.test(entry.name) && !entry.name.endsWith('.test.mjs')) {
      out.push(path);
    }
  }
  return out;
}

// The ports a module may set onmessage on: these names only (the review of #286, 低-2: not any name that
// ends in "port", such as report or transport). And `worker`: the variable a module keeps the dedicated
// Worker it made in (classic-work-core.mjs's startWork, B15). A dedicated Worker's answers come from that
// Worker alone, not from a frame nor another window; one name only, not any that ends in "worker".
const PORTS = /^(?:port|port1|port2|worker)$/;

// What would hear the window's messages ("message", and "messageerror" the same): addEventListener with
// either name on anything (a port uses onmessage here), called with ?. or with a comment before the
// name too; an onmessage or onmessageerror set (=, ??=, ||=, &&=) on what is not a port, after a name,
// a bracket or a call (`(window).onmessage`, `getWin().onmessage`, `frames[0].onmessage`) or alone; the
// name in a string (window['onmessage'], Reflect.set, Object.defineProperty); a shorthand or a key of an
// object literal (Object.assign(window, { onmessage })); the window's onmessage in a page's markup. Read
// in the text as it is and with its comments taken away (a comment may stand between; "//" in an address
// is no comment, so the text as it is is read too). Not caught: a name kept in a variable or made of
// pieces (window[name] = f), and what reaches the window another way (the Playwright run posts to the
// window and sees nothing happen).
const EVENT = 'message(?:error)?';
const withoutComments = (text) => text.replace(/\/\*[\s\S]*?\*\//g, ' ').replace(/(^|[^:\\])\/\/[^\n]*/g, '$1');
function hearings(text) {
  const found = new Set();
  const bare = withoutComments(text);
  const set = '\\s*(?:\\?\\?|\\|\\||&&)?=(?!=)';
  for (const t of [text, bare]) {
    for (const m of t.matchAll(new RegExp(`addEventListener\\s*(?:\\?\\.)?\\s*\\(\\s*(['"\`])${EVENT}\\1`, 'g'))) found.add(m[0]);
    for (const m of t.matchAll(new RegExp(`([\\w$]+)\\s*\\??\\.\\s*on${EVENT}${set}`, 'g'))) {
      if (!PORTS.test(m[1])) found.add(m[0]);
    }
    for (const m of t.matchAll(new RegExp(`[)\\]]\\s*\\??\\.\\s*on${EVENT}${set}`, 'g'))) found.add(m[0]);
    for (const m of t.matchAll(new RegExp(`(?<![\\w$.])on${EVENT}${set}`, 'g'))) found.add(m[0]);
    for (const m of t.matchAll(new RegExp(`(['"\`])on${EVENT}\\1`, 'g'))) found.add(m[0]);
    for (const m of t.matchAll(new RegExp(`[{,]\\s*on${EVENT}\\s*[,}:]`, 'g'))) found.add(m[0]);
    for (const m of t.matchAll(new RegExp(`<[^>]*\\son${EVENT}\\s*=`, 'gi'))) found.add(m[0]);
  }
  return [...found];
}

test('the check finds what would listen', () => {
  for (const bad of ["window.addEventListener('message', f)", 'addEventListener("message", f)', 'self.addEventListener(`message`, f)', 'port.addEventListener("message", f)', 'window.onmessage = f', 'globalThis.onmessage = f', 'onmessage = f', 'frame.contentWindow.onmessage = f', '<body onmessage="x()">',
    // The review of #286, 低-2: assigning in other ways, calling with ?. or a comment, a name that ends in "port".
    'window.onmessage ??= f', 'window.onmessage ||= f', 'window.onmessage &&= f', 'onmessage ??= f', "window.addEventListener?.('message', f)", "addEventListener(/* x */ 'message', f)", "addEventListener( // x\n 'message', f)", 'report.onmessage = f', 'transport.onmessage = f', 'support.onmessage = f', "fetch('http://example.com/'); window.onmessage = f",
    // The second review of #286: after a bracket or a call, by name in a string, as a shorthand property,
    // and "messageerror" as "message".
    '(window).onmessage = f', 'getWin().onmessage = f', 'frames[0].onmessage = f', "Reflect.set(window, 'onmessage', f)", "window['onmessage'] = f", 'window["onmessageerror"] = f', 'Object.assign(window, { onmessage })', 'Object.assign(window, { onmessage: f })', "Object.defineProperty(window, 'onmessage', { value: f })",
    "window.addEventListener('messageerror', f)", 'window.onmessageerror = f', 'onmessageerror = f',
    // B15: `worker` is let set onmessage, nothing else of it, and no other name with "worker" in it.
    "worker.addEventListener('message', f)", "worker.addEventListener('messageerror', f)", 'workers.onmessage = f', 'myWorker.onmessage = f', 'sharedWorker.onmessage = f', 'serviceworker.onmessage = f', 'Worker.onmessage = f']) {
    assert.ok(hearings(bad).length > 0, bad);
  }
  for (const fine of ['port.onmessage = (e) => receive(e.data)', 'channel.port1.onmessage = f', 'channel.port2.onmessage = f', 'p.port.onmessage = f', 'port.onmessageerror = f', "addEventListener('messages', f)", '// the window\'s message is not heard', 'if (port.onmessage === f) x()', 'if (window.onmessage == null) x()', "const words = 'message';",
    // B15: the dedicated Worker a module made, kept in `worker`.
    'worker.onmessage = (event) => receive(event.data)', 'worker.onmessageerror = f', "worker.addEventListener('error', f)"]) {
    assert.deepEqual(hearings(fine), [], fine);
  }
});

// A Worker's entry file: left out of what is read for listening (it runs only in a Worker), and held in
// its stead to be reached only as a module Worker's script.
const WORKER_FILE = /-worker\.mjs$/;
const WORKER_NAME = '[\\w.-]*-worker\\.mjs';
// The one way a Worker's entry may be named: new Worker(new URL('./…-worker.mjs', import.meta.url),
// { type: 'module' }) (spaces aside).
const AS_WORKER = new RegExp(`new\\s+Worker\\s*\\(\\s*new\\s+URL\\s*\\(\\s*(['"\`])\\./(${WORKER_NAME})\\1\\s*,\\s*import\\.meta\\.url\\s*\\)\\s*,\\s*\\{\\s*type\\s*:\\s*(['"\`])module\\3\\s*,?\\s*\\}\\s*\\)`, 'g');

/**
 * How a text reaches Workers' entry files. imports: imported (from '…', import '…', import('…')) or
 * loaded as a page's script (<script … src="…">), read in the text as it is (a comment too); made: the
 * names in new Worker(new URL('./…', import.meta.url), { type: 'module' }); others: any other naming of
 * one (a classic Worker, a SharedWorker, importScripts, a link, a string kept for later), read with the
 * comments taken away.
 */
function workerUses(text) {
  const imports = [];
  for (const re of [
    new RegExp(`\\bfrom\\s*(['"\`])[^'"\`]*${WORKER_NAME}\\1`, 'g'),
    new RegExp(`\\bimport\\s*(['"\`])[^'"\`]*${WORKER_NAME}\\1`, 'g'),
    new RegExp(`\\bimport\\s*\\(\\s*(['"\`])[^'"\`]*${WORKER_NAME}\\1`, 'g'),
    new RegExp(`<script\\b[^>]*\\bsrc\\s*=\\s*(['"]?)[^'"\\s>]*${WORKER_NAME}`, 'gi'),
  ]) {
    for (const m of text.matchAll(re)) imports.push(m[0]);
  }
  const bare = withoutComments(text);
  const made = [...bare.matchAll(AS_WORKER)].map((m) => m[2]);
  const others = bare.replace(AS_WORKER, ' ').match(new RegExp(WORKER_NAME, 'g')) ?? [];
  return { imports, made, others };
}

test('the check finds how a Worker\'s entry file is reached', () => {
  const made = "new Worker(new URL('./classic-worker.mjs', import.meta.url), { type: 'module' })";
  for (const bad of ["import { answerRequest } from './classic-worker.mjs';", "import './classic-worker.mjs';", "export * from './classic-worker.mjs';", "const m = await import('./classic-worker.mjs');", "import ( `./sub/a-worker.mjs` )",
    '<script type="module" src="classic-worker.mjs"></script>', "<script src='./classic-worker.mjs' type=module>", '<SCRIPT TYPE="module" SRC=classic-worker.mjs>']) {
    assert.ok(workerUses(bad).imports.length > 0, bad);
  }
  for (const other of ["new Worker('./classic-worker.mjs', { type: 'module' })", "new Worker(new URL('./classic-worker.mjs', import.meta.url))", "new SharedWorker(new URL('./classic-worker.mjs', import.meta.url), { type: 'module' })", "importScripts('classic-worker.mjs')", '<link rel="modulepreload" href="classic-worker.mjs">', "const url = './classic-worker.mjs';", `${made}; new Worker('a-worker.mjs')`]) {
    assert.ok(workerUses(other).others.length > 0, other);
  }
  for (const fine of [made, `new Worker( new URL( "./classic-worker.mjs" , import.meta.url ) , { type : "module", } )`, `const w = () => ${made};`, `// classic-worker.mjs, made a module Worker of here\n${made}`]) {
    const got = workerUses(fine);
    assert.deepEqual([got.imports, got.others, got.made], [[], [], ['classic-worker.mjs']], fine);
  }
  assert.deepEqual(workerUses('/* the classic-worker.mjs runs in a Worker */ const x = 1;').others, [], 'a comment that names it');
});

test('the files left out are Workers\' entries (classic-worker.mjs only), reached only as a module Worker\'s script', () => {
  const all = files(HERE);
  const workers = all.filter((f) => WORKER_FILE.test(f));
  // A new one is to be seen here, and looked at, before it is let listen.
  assert.deepEqual(workers, ['classic-worker.mjs']);
  const imports = [];
  const others = [];
  const made = new Set();
  for (const f of all) {
    const got = workerUses(readFileSync(join(HERE, f), 'utf8'));
    imports.push(...got.imports.map((u) => `${f}: ${u}`));
    others.push(...got.others.map((u) => `${f}: ${u}`));
    for (const name of got.made) made.add(name);
  }
  assert.deepEqual(imports, [], 'no module nor page imports a Worker\'s entry');
  assert.deepEqual(others, [], 'a Worker\'s entry is named only as a module Worker\'s script');
  assert.deepEqual([...made].sort(), workers.map((f) => f.split('/').at(-1)).sort(), 'each is made a module Worker of, and nothing else is');
});

test('no module nor page of the editor listens to the window\'s message', () => {
  const list = files(HERE).filter((f) => !WORKER_FILE.test(f));
  assert.ok(list.includes('plugin-host.mjs') && list.includes('index.html') && list.length > 50, `the editor's files are read (${list.length})`);
  assert.ok(!list.some((f) => f.startsWith('plugin-ui/')), 'what runs in the plugin\'s frame is apart');
  const heard = list.flatMap((f) => hearings(readFileSync(join(HERE, f), 'utf8')).map((h) => `${f}: ${h}`));
  assert.deepEqual(heard, []);
});
