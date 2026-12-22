// No module of the editor listens to the window's "message" (docs/design/plugin-admin-ui.md §2.1 の 3):
// a plugin's screen talks to the editor only on the port the editor made, so a message posted to the
// editor's window by a frame or another window does nothing. Read from every module and page of the
// editor, but plugin-ui/ (what runs in the plugin's frame: api.mjs takes its port from its own window
// once, as plugin-ui-api.test.mjs holds it). A port's onmessage is allowed; nothing else.
// A Worker's entry file (a name that ends in -worker.mjs, classic-worker.mjs only, held below) is read
// too, and is let one thing more: its first statement (after its imports) throws where it is not run as
// a dedicated Worker (in a window), and after it, one self.addEventListener('message', …). However it is
// loaded, in a window it stops before it listens (the review of B15, 低-4). Besides, it is held that no
// module nor page imports it (from, import(), a page's <script src>) and that it is named only as
// new Worker(new URL('./…-worker.mjs', import.meta.url), { type: 'module' }), its name none or wordsLang().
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
// ends in "port", such as report or transport). Not `worker` (the review of B15, 低-5: `const worker =
// window; worker.onmessage = f` passed): a module that makes a dedicated Worker hears its answers on a
// MessageChannel's port1 and hands port2 to the Worker (classic-work-core.mjs's startWork).
const PORTS = /^(?:port|port1|port2)$/;

// What would hear the window's messages ("message", and "messageerror" the same): addEventListener with
// either name on anything (a port uses onmessage here), called with ?. or with a comment before the
// name too; an onmessage or onmessageerror set (=, ??=, ||=, &&=) on what is not a port, after a name,
// a bracket or a call (`(window).onmessage`, `getWin().onmessage`, `frames[0].onmessage`) or alone; the
// name in a string (window['onmessage'], Reflect.set, Object.defineProperty); a shorthand or a key of an
// object literal (Object.assign(window, { onmessage })); the window's onmessage in a page's markup. Read
// in the text as it is and with its comments taken away (a comment may stand between; the strings told
// apart from comments, and the text as it is read too). Not caught: a name kept in a variable or made of
// pieces (window[name] = f), and what reaches the window another way (the Playwright run posts to the
// window and sees nothing happen).
const EVENT = 'message(?:error)?';

// Where a "/" starts a regular expression, not a division: after nothing, an operator or punctuation, or
// a keyword (what is before it, without the spaces).
const REGEX_AFTER = /(?:^|[(,=:[!&|?{};+\-*%<>~^]|\b(?:return|typeof|case|do|else|in|of|new|delete|void|throw|yield|await|instanceof))\s*$/;

/** Where the string that starts at i (with its quote q) ends: past its closing quote, or at its line's end. */
function stringEnd(text, i, q) {
  let j = i + 1;
  while (j < text.length && text[j] !== q && text[j] !== '\n') j += text[j] === '\\' ? 2 : 1;
  return Math.min(text[j] === q ? j + 1 : j, text.length);
}

/** Where a template's text from i ends: past its closing backquote, or past a "${" (open: true). */
function templateEnd(text, i) {
  let j = i;
  while (j < text.length) {
    if (text[j] === '\\') j += 2;
    else if (text[j] === '`') return { end: j + 1, open: false };
    else if (text[j] === '$' && text[j + 1] === '{') return { end: j + 2, open: true };
    else j += 1;
  }
  return { end: text.length, open: false };
}

/** Where the regular expression that starts at i ends (past its closing "/"), or -1: none (a line ends first). */
function regexEnd(text, i) {
  let inClass = false;
  for (let j = i + 1; j < text.length; j += 1) {
    const c = text[j];
    if (c === '\n') return -1;
    if (c === '\\') j += 1;
    else if (c === '[') inClass = true;
    else if (c === ']') inClass = false;
    else if (c === '/' && !inClass) return j + 1;
  }
  return -1;
}

/**
 * The text with its comments taken away, its strings, templates and regular expressions told apart (the
 * review of B15, 低-4: a "/*" or "*\/" in a string is no comment, nor the "//" of an address). Where it
 * errs (a page's markup read as a script), it keeps more, not less; and for listening the text as it is
 * is read too.
 */
function withoutComments(text) {
  let out = '';
  let i = 0;
  // For each "{" open in the script: true when it is a template's "${".
  const braces = [];
  // A template's text from i, kept as it is; a "${" in it opens script again.
  const template = (from) => {
    const t = templateEnd(text, from);
    out += text.slice(from, t.end);
    if (t.open) braces.push(true);
    return t.end;
  };
  while (i < text.length) {
    const c = text[i];
    const d = text[i + 1];
    if (c === '/' && d === '/') {
      const end = text.indexOf('\n', i);
      i = end < 0 ? text.length : end;
      out += ' ';
    } else if (c === '/' && d === '*') {
      const end = text.indexOf('*/', i + 2);
      i = end < 0 ? text.length : end + 2;
      out += ' ';
    } else if (c === "'" || c === '"') {
      const end = stringEnd(text, i, c);
      out += text.slice(i, end);
      i = end;
    } else if (c === '`') {
      out += c;
      i = template(i + 1);
    } else if (c === '/' && REGEX_AFTER.test(out.slice(-40)) && regexEnd(text, i) > 0) {
      const end = regexEnd(text, i);
      out += text.slice(i, end);
      i = end;
    } else if (c === '}' && braces.at(-1) === true) {
      braces.pop();
      out += c;
      i = template(i + 1);
    } else {
      if (c === '{') braces.push(false);
      else if (c === '}') braces.pop();
      out += c;
      i += 1;
    }
  }
  return out;
}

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
    // B15: no name with "worker" in it.
    "worker.addEventListener('message', f)", "worker.addEventListener('messageerror', f)", 'workers.onmessage = f', 'myWorker.onmessage = f', 'sharedWorker.onmessage = f', 'serviceworker.onmessage = f', 'Worker.onmessage = f',
    // The review of B15, 低-5: `worker` is no port (it may be the window).
    'worker.onmessage = (event) => receive(event.data)', 'worker.onmessageerror = f', 'const worker = window; worker.onmessage = (e) => e', 'this.worker.onmessage = f', 'o.worker.onmessage = f',
    // The review of B15, 低-4: a "/*" and "*/" in strings take nothing away.
    "const a = '/*'; window.onmessage = f; const b = '*/';", "const a = `/*`; window.onmessage = f; const b = `*/`;", "const a = '/*'; addEventListener('message', f); const b = '*/';"]) {
    assert.ok(hearings(bad).length > 0, bad);
  }
  for (const fine of ['port.onmessage = (e) => receive(e.data)', 'channel.port1.onmessage = f', 'channel.port2.onmessage = f', 'p.port.onmessage = f', 'port.onmessageerror = f', "addEventListener('messages', f)", '// the window\'s message is not heard', 'if (port.onmessage === f) x()', 'if (window.onmessage == null) x()', "const words = 'message';",
    // B15: a dedicated Worker's "error" is no message; its answers come on a MessageChannel's port.
    "worker.addEventListener('error', f)", 'const channel = new MessageChannel(); channel.port1.onmessage = f; worker.postMessage({ port: channel.port2 }, [channel.port2]);']) {
    assert.deepEqual(hearings(fine), [], fine);
  }
});

// A Worker's entry file: read for listening as below (workerFaults), and held besides to be reached only as
// a module Worker's script.
const WORKER_FILE = /-worker\.mjs$/;

// Its first statement, after its imports (each `import { … } from './x.mjs';`, of a module of this folder,
// which is read as any other): where it is not run as a dedicated Worker (in a window), it throws, before
// anything listens. The words thrown are a plain string (nothing called in them).
const WORKER_IMPORT = String.raw`import\s*\{[\w$\s,]*\}\s*from\s*(?:'\./[\w-][\w.-]*\.mjs'|"\./[\w-][\w.-]*\.mjs")\s*;`;
const WORKER_GUARD = String.raw`if\s*\(\s*typeof\s+DedicatedWorkerGlobalScope\s*!==\s*(?:'function'|"function")\s*\|\|\s*!\s*\(\s*self\s+instanceof\s+DedicatedWorkerGlobalScope\s*\)\s*\)\s*throw\s+new\s+Error\s*\(\s*(?:'[^'\\\n]*'|"[^"\\\n]*")\s*\)\s*;`;
const GUARD_FIRST = new RegExp(String.raw`^\s*(?:${WORKER_IMPORT}\s*)*${WORKER_GUARD}`);
// The one listening it is let, after the guard: on its own global scope, self.
const WORKER_LISTENS = /\bself\s*\.\s*addEventListener\s*\(\s*(['"])message\1\s*,/g;

/**
 * What is wrong in a Worker's entry file, for listening: its first statement (after its imports) not the
 * guard; not exactly one self.addEventListener('message', …) (in the text as it is, and without its
 * comments); anything else that would listen (hearings, with that one taken away).
 */
function workerFaults(text) {
  const faults = [];
  const bare = withoutComments(text);
  if (!GUARD_FIRST.test(bare)) faults.push('its first statement is not the guard');
  for (const [t, how] of [[text, 'as it is'], [bare, 'without comments']]) {
    const n = (t.match(WORKER_LISTENS) ?? []).length;
    if (n !== 1) faults.push(`self.addEventListener('message', …) ${n} times (${how})`);
  }
  faults.push(...hearings(text.replace(WORKER_LISTENS, ' ')));
  return faults;
}

test('the check finds what is wrong in a Worker\'s entry file', () => {
  const guard = "if (typeof DedicatedWorkerGlobalScope !== 'function' || !(self instanceof DedicatedWorkerGlobalScope)) throw new Error('only in a dedicated Worker');";
  const imports = "import { answerOnPort } from './classic-work-core.mjs';\n";
  const listen = "self.addEventListener('message', (event) => answerOnPort(event.data));";
  for (const fine of [`${imports}\n${guard}\n\n${listen}\n`, `// the entry\n${imports}/* the guard */\n${guard}\n${listen}`, `${guard}\n${listen}`,
    `if(typeof DedicatedWorkerGlobalScope!=="function"||!(self instanceof DedicatedWorkerGlobalScope))throw new Error("x");${listen}`]) {
    assert.deepEqual(workerFaults(fine), [], fine);
  }
  for (const bad of [
    // The review of B15, 低-4: no guard, the guard not first, a second listening after the guard.
    `${imports}${listen}`, `${imports}${listen}\n${guard}`, `${imports}const x = 1;\n${guard}\n${listen}`, `${imports}${guard}\n${listen}\n${listen}`,
    `${imports}${guard}\n${listen}\nself.onmessage = f;`, `${imports}${guard}\n${listen}\naddEventListener('message', f);`, `${imports}${guard}\n${listen}\nwindow.addEventListener('message', f);`, `${imports}${guard}\n${listen}\nonmessage = f;`,
    `${imports}${guard}\n${listen}\nself.addEventListener('messageerror', f);`,
    // A guard that does not stop in a window, or calls something in its words, or is not first.
    `${imports}if (typeof DedicatedWorkerGlobalScope !== 'function') throw new Error('x');\n${listen}`,
    `${imports}if (typeof DedicatedWorkerGlobalScope !== 'function' || !(self instanceof DedicatedWorkerGlobalScope)) throw new Error(String(self.addEventListener('message', f)));\n${listen}`,
    `${imports}if (false) if (typeof DedicatedWorkerGlobalScope !== 'function' || !(self instanceof DedicatedWorkerGlobalScope)) throw new Error('x');\n${listen}`,
    // An import from outside this folder, or more than an import, before the guard.
    `import { x } from '../elsewhere.mjs';\n${guard}\n${listen}`, `import { x } from './a.mjs'; self.onmessage = f;\n${guard}\n${listen}`,
    // The guard or the listening in a comment or a string only.
    `${imports}/* ${guard} */\n${listen}`, `${imports}${guard}\n// ${listen}`, `${imports}const s = '/*';\n${guard}\nconst t = '*/'; ${listen}`]) {
    assert.ok(workerFaults(bad).length > 0, bad);
  }
});

const WORKER_NAME = '[\\w.-]*-worker\\.mjs';
// The one way a Worker's entry may be named: new Worker(new URL('./…-worker.mjs', import.meta.url),
// { type: 'module' }), or with the screen's language for its name, { type: 'module', name: wordsLang() }
// (words.mjs reads it there; no other name, admin-english.md §28) (spaces aside).
const AS_WORKER = new RegExp(`new\\s+Worker\\s*\\(\\s*new\\s+URL\\s*\\(\\s*(['"\`])\\./(${WORKER_NAME})\\1\\s*,\\s*import\\.meta\\.url\\s*\\)\\s*,\\s*\\{\\s*type\\s*:\\s*(['"\`])module\\3\\s*(?:,\\s*name\\s*:\\s*wordsLang\\(\\)\\s*)?,?\\s*\\}\\s*\\)`, 'g');

/**
 * How a text reaches Workers' entry files. imports: imported (from '…', import '…', import('…')) or
 * loaded as a page's script (<script … src="…">), read in the text as it is (a comment too); made: the
 * names in new Worker(new URL('./…', import.meta.url), { type: 'module' }) (AS_WORKER: named by the
 * screen's language or not at all); others: any other naming of one (a classic Worker, a SharedWorker,
 * importScripts, a link, a string kept for later), read with the comments taken away.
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
  const named = (name) => `new Worker(new URL('./classic-worker.mjs', import.meta.url), { type: 'module', name: ${name} })`;
  for (const bad of ["import { answerRequest } from './classic-worker.mjs';", "import './classic-worker.mjs';", "export * from './classic-worker.mjs';", "const m = await import('./classic-worker.mjs');", "import ( `./sub/a-worker.mjs` )",
    '<script type="module" src="classic-worker.mjs"></script>', "<script src='./classic-worker.mjs' type=module>", '<SCRIPT TYPE="module" SRC=classic-worker.mjs>']) {
    assert.ok(workerUses(bad).imports.length > 0, bad);
  }
  for (const other of ["new Worker('./classic-worker.mjs', { type: 'module' })", "new Worker(new URL('./classic-worker.mjs', import.meta.url))", "new SharedWorker(new URL('./classic-worker.mjs', import.meta.url), { type: 'module' })", "importScripts('classic-worker.mjs')", '<link rel="modulepreload" href="classic-worker.mjs">', "const url = './classic-worker.mjs';", `${made}; new Worker('a-worker.mjs')`,
    // Its name: the screen's language, and nothing else.
    named("'ja'"), named('lang'), named('wordsLang'), named("wordsLang() + 'x'"), named("wordsLang('en')"), named("wordsLang(), credentials: 'include'")]) {
    assert.ok(workerUses(other).others.length > 0, other);
  }
  // The review of B15, 低-4: a "/*", "*/" or "//" in a string is no comment.
  for (const other of ["const a = '/*'; const u = './classic-worker.mjs'; const b = '*/';", "const sep = '//', u = './classic-worker.mjs';", "input.accept = 'image/*';\nconst loader = './classic-worker.mjs';\nconst headers = { Accept: '*/*' };", 'const a = "/*", u = `./classic-worker.mjs`, b = "*/";', "const t = `${'/*'}`; const u = './classic-worker.mjs'; const b = '*/';"]) {
    assert.ok(workerUses(other).others.length > 0, other);
  }
  for (const fine of [made, `new Worker( new URL( "./classic-worker.mjs" , import.meta.url ) , { type : "module", } )`, named('wordsLang()'), named(' wordsLang() ,'), `const w = () => ${made};`, `// classic-worker.mjs, made a module Worker of here\n${made}`]) {
    const got = workerUses(fine);
    assert.deepEqual([got.imports, got.others, got.made], [[], [], ['classic-worker.mjs']], fine);
  }
  for (const comment of ['/* the classic-worker.mjs runs in a Worker */ const x = 1;', "const r = /['\"`]\\/\\*/; // classic-worker.mjs", "const t = `a${b}c`; // classic-worker.mjs", "const q = 'it\\'s'; /* classic-worker.mjs */", 'x = a / b; // classic-worker.mjs / here']) {
    assert.deepEqual(workerUses(comment).others, [], `a comment that names it: ${comment}`);
  }
});

test('the Workers\' entries (classic-worker.mjs only) are reached only as a module Worker\'s script', () => {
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
  const list = files(HERE);
  assert.ok(list.includes('plugin-host.mjs') && list.includes('index.html') && list.includes('classic-worker.mjs') && list.length > 50, `the editor's files are read (${list.length})`);
  assert.ok(!list.some((f) => f.startsWith('plugin-ui/')), 'what runs in the plugin\'s frame is apart');
  const heard = list.flatMap((f) => {
    const text = readFileSync(join(HERE, f), 'utf8');
    // A Worker's entry: its guard first, then its one listening (workerFaults).
    return (WORKER_FILE.test(f) ? workerFaults(text) : hearings(text)).map((h) => `${f}: ${h}`);
  });
  assert.deepEqual(heard, []);
});
