// Tests of the zip's work off the page's main thread (docs/design/classic-theme-import.md §3.8, B15):
// the Worker's way (answerOnPort, driven here through a stand-in of the browser's Worker that copies each
// message as postMessage does, and answers on the MessageChannel's port it is handed) and the page's way
// give the same; the progress; cancelling; and each
// failure of the Worker (none to be had, an error, a failed or malformed answer) done again on the page.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { deflateRawSync } from 'node:zlib';
import { classicPlan, crc32, openExport, skeleton } from './classic-import-core.mjs';
import { answerOf, answerOnPort, answerRequest, forScreen, prepare, readerOf, SHARES, startWork, UNREADABLE } from './classic-work-core.mjs';
import { inferClassicTheme } from './classic-theme-core.mjs';
import { checkExport } from './wp-export-core.mjs';

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const schema = JSON.parse(read('../source/schema.json'));
const defaults = JSON.parse(read('../source/theme.default.json'));
const fonts = JSON.parse(read('../source/fonts.json')).fonts;
const OPTS = { schema, defaults, current: defaults, fonts, date: '2026-12-13' };

// The sample export's files, by their names in the zip.
const ROOT = new URL('../source/fixtures/wp-export/', import.meta.url);
function sampleFiles() {
  const out = new Map();
  const walk = (rel) => {
    for (const name of readdirSync(new URL(rel || './', ROOT)).sort()) {
      const r = `${rel}${name}`;
      if (statSync(new URL(r, ROOT)).isDirectory()) walk(`${r}/`);
      else out.set(r, new Uint8Array(readFileSync(new URL(r, ROOT))));
    }
  };
  walk('');
  return out;
}

/** A zip of the files (deflated, sizes in the local headers), as the plugin writes one. */
function zip(files) {
  const chunks = [];
  const central = [];
  let offset = 0;
  const push = (b) => {
    chunks.push(b);
    offset += b.length;
  };
  for (const [name, bytes] of files) {
    const nb = new TextEncoder().encode(name);
    const data = new Uint8Array(deflateRawSync(bytes));
    const c = { nb, crc: crc32(bytes), packed: data.length, size: bytes.length, local: offset };
    const head = Buffer.alloc(30);
    head.writeUInt32LE(0x04034b50, 0);
    head.writeUInt16LE(20, 4);
    head.writeUInt16LE(8, 8);
    head.writeUInt32LE(c.crc, 14);
    head.writeUInt32LE(c.packed, 18);
    head.writeUInt32LE(c.size, 22);
    head.writeUInt16LE(nb.length, 26);
    push(new Uint8Array(head));
    push(nb);
    push(data);
    central.push(c);
  }
  const start = offset;
  for (const c of central) {
    const b = Buffer.alloc(46);
    b.writeUInt32LE(0x02014b50, 0);
    b.writeUInt16LE(20, 4);
    b.writeUInt16LE(20, 6);
    b.writeUInt16LE(8, 10);
    b.writeUInt32LE(c.crc, 16);
    b.writeUInt32LE(c.packed, 20);
    b.writeUInt32LE(c.size, 24);
    b.writeUInt16LE(c.nb.length, 28);
    b.writeUInt32LE(c.local, 42);
    push(new Uint8Array(b));
    push(c.nb);
  }
  const eocd = Buffer.alloc(22);
  eocd.writeUInt32LE(0x06054b50, 0);
  eocd.writeUInt16LE(central.length, 8);
  eocd.writeUInt16LE(central.length, 10);
  eocd.writeUInt32LE(offset - start, 12);
  eocd.writeUInt32LE(start, 16);
  push(new Uint8Array(eocd));
  return new Blob(chunks);
}

const SAMPLE = zip(sampleFiles());

// The page's port1 of each port2 made (startWork hands port2 to the Worker): a test says what the Worker
// answers on it (emit) at once, as the page would hear it.
const pagePorts = new WeakMap();
globalThis.MessageChannel = class extends MessageChannel {
  constructor() {
    super();
    pagePorts.set(this.port2, this.port1);
  }
};

/**
 * A stand-in of the browser's Worker. serve: answer behind it as classic-worker.mjs does (answerOnPort:
 * the request copied, with what it hands over (the port), as postMessage does, and answered on that
 * port, each answer copied by the port); else it answers nothing by itself, and the test says what it
 * answers (emit: on the page's port1 at once). Its "error" goes to its listeners. Counts what it was sent
 * (with what was handed over) and whether it was ended. It has no onmessage: its answers come on the port.
 */
function fakeWorker({ serve = true } = {}) {
  const errors = [];
  const w = {
    sent: [],
    handed: [],
    page: null,
    terminated: false,
    addEventListener(type, f) {
      if (type === 'error') errors.push(f);
    },
    postMessage(data, transfer = []) {
      w.sent.push(data);
      w.handed.push(transfer);
      w.page = pagePorts.get(data?.port) ?? null;
      const copy = structuredClone(data, { transfer });
      setImmediate(() => {
        if (!w.terminated && serve) answerOnPort(copy);
      });
    },
    terminate() {
      w.terminated = true;
    },
    emit(type, data) {
      if (w.terminated) return;
      if (type === 'error') for (const f of errors) f({ data });
      else w.page?.[`on${type}`]?.({ data });
    },
  };
  return w;
}

/** What the screen is given, comparable: the WXR files' bytes as plain arrays. */
const plainOf = (got) => JSON.parse(JSON.stringify({ checked: got.checked, plan: got.plan }, (k, v) => (v instanceof Map ? [...v].map(([n, b]) => [n, [...b]]) : v)));

// ------------------------------------------------------------ the same both ways

test('the Worker\'s way and the page\'s way give the screen the same, and the same as the core called directly', async () => {
  const worker = fakeWorker();
  const a = await startWork({ file: SAMPLE, opts: OPTS, makeWorker: () => worker }).result;
  const b = await startWork({ file: SAMPLE, opts: OPTS, makeWorker: null }).result;
  assert.equal(a.via, 'worker');
  assert.equal(b.via, 'page');
  assert.equal(worker.terminated, true, 'the Worker is ended once it has answered');
  // The answers came on the port handed to it (the review of B15, 低-5), nothing set on the Worker.
  assert.ok(worker.sent[0].port instanceof MessagePort);
  assert.deepEqual(worker.handed[0], [worker.sent[0].port]);
  assert.ok(!('onmessage' in worker) && !('onmessageerror' in worker));
  assert.equal(a.checked.ok, true);
  assert.ok(a.plan !== null && a.plan.drafts.header !== null);
  assert.deepEqual(plainOf(a), plainOf(b));
  // The core called directly: the inference's result as it is, the measured pages as outlines.
  const checked = await openExport(readerOf(SAMPLE), SAMPLE.size);
  const plan = classicPlan(checked, OPTS);
  assert.deepEqual(plainOf(a), plainOf(forScreen(checked, plan)));
  assert.deepEqual(a.plan.result, JSON.parse(JSON.stringify(plan.result)));
  assert.deepEqual(a.plan.drafts, plan.drafts);
  assert.equal('pages' in a.checked, false, 'the measured pages stay where the work was done');
  assert.ok(a.checked.files.get('content/wxr-001.xml') instanceof Uint8Array);
  assert.deepEqual([...a.checked.files.get('content/wxr-001.xml')], [...checked.files.get('content/wxr-001.xml')]);
});

test('forScreen: each measured page as its outline and address, the pages not measured as before', async () => {
  const checked = await openExport(readerOf(SAMPLE), SAMPLE.size);
  const plan = classicPlan(checked, OPTS);
  const { checked: c, plan: p } = forScreen(checked, plan);
  assert.equal('pages' in c, false);
  assert.equal(c.manifest, checked.manifest);
  assert.deepEqual(Object.keys(p), Object.keys(plan));
  for (const [i, page] of p.pages.entries()) {
    for (const [w, one] of Object.entries(page.widths)) {
      const before = plan.pages[i].widths[w];
      assert.deepEqual(Object.keys(one), ['name', 'note', 'url', 'outline']);
      assert.equal(one.name, before.name);
      assert.equal(one.note, before.note);
      if (before.box === null) assert.deepEqual([one.url, one.outline], ['', null]);
      else assert.deepEqual([one.url, one.outline], [before.box.url, skeleton(before.box)]);
    }
  }
  assert.ok(p.pages.some((x) => Object.values(x.widths).some((one) => one.outline === null)), 'the sample has pages not measured');
  // A refusal as it is; no plan, no plan.
  const no = { ok: false, code: 'sha256', why: 'x' };
  assert.deepEqual(forScreen(no, null), { checked: no, plan: null });
  assert.equal(forScreen(checked, null).plan, null);
});

test('a zip refused is said the same both ways (the Worker\'s refusal is not done again on the page)', async () => {
  const files = sampleFiles();
  const bytes = files.get('site/menus.json').slice();
  bytes[10] ^= 1;
  files.set('site/menus.json', bytes);
  const bad = zip(files);
  const worker = fakeWorker();
  const made = [];
  const a = await startWork({ file: bad, opts: OPTS, makeWorker: () => (made.push(worker), worker) }).result;
  const b = await startWork({ file: bad, opts: OPTS }).result;
  assert.equal(a.via, 'worker');
  assert.equal(a.checked.ok, false);
  assert.equal(a.checked.code, 'sha256');
  assert.deepEqual({ checked: a.checked, plan: a.plan }, { checked: b.checked, plan: b.plan });
  assert.equal(made.length, 1);
  // Not a zip at all.
  const junk = new Blob([new Uint8Array(100)]);
  const c = await startWork({ file: junk, opts: OPTS, makeWorker: () => fakeWorker() }).result;
  assert.deepEqual([c.via, c.checked.ok, c.checked.code], ['worker', false, 'not-zip']);
});

// ------------------------------------------------------------ progress

test('progress: from 0 to 1, never back, the zip opened first and then the look, the same both ways', async () => {
  const seen = { worker: [], page: [] };
  await startWork({ file: SAMPLE, opts: OPTS, makeWorker: () => fakeWorker(), onProgress: (f, s) => seen.worker.push([f, s]) }).result;
  await startWork({ file: SAMPLE, opts: OPTS, onProgress: (f, s) => seen.page.push([f, s]) }).result;
  assert.deepEqual(seen.worker, seen.page);
  const list = seen.page;
  assert.deepEqual(list[0], [0, 'open']);
  assert.deepEqual(list.at(-1), [1, 'plan']);
  for (let i = 1; i < list.length; i++) assert.ok(list[i][0] >= list[i - 1][0], `${list[i - 1]} → ${list[i]}`);
  const stages = list.map(([, s]) => s);
  assert.equal(stages.lastIndexOf('open') < stages.indexOf('plan'), true);
  // Each part reached where it ends: the files out, the check, the inference.
  for (const [share, stage] of [[SHARES.open, 'open'], [SHARES.check, 'open'], [SHARES.plan, 'plan']]) {
    assert.ok(list.some(([f, s]) => s === stage && Math.abs(f - share) < 1e-9), `${stage} ${share}`);
  }
  assert.ok(list.filter(([, s]) => s === 'plan').length >= 8, 'the inference says how far it is more than once');
});

test('the inference\'s and the check\'s progress change nothing of their answers', async () => {
  const checked = await openExport(readerOf(SAMPLE), SAMPLE.size);
  const steps = [];
  const a = inferClassicTheme(checked, { ...OPTS, onProgress: (f) => steps.push(f) });
  assert.deepEqual(a, inferClassicTheme(checked, OPTS));
  assert.ok(steps.length > 5);
  assert.ok(steps.every((f, i) => f >= 0 && f <= 1 && (i === 0 || f >= steps[i - 1])), String(steps));
  const files = sampleFiles();
  const told = [];
  const c = checkExport(files, { onProgress: (f) => told.push(f) });
  assert.deepEqual(c, checkExport(files));
  assert.equal(told.at(-1), 1);
  assert.ok(told.length > 10 && told.every((f, i) => f > 0 && f <= 1 && (i === 0 || f >= told[i - 1])), String(told));
});

// ------------------------------------------------------------ cancelling

test('cancel: the Worker is ended, the answer is null, nothing more is said, a late answer is not used', async () => {
  const worker = fakeWorker({ serve: false });
  const said = [];
  const work = startWork({ file: SAMPLE, opts: OPTS, makeWorker: () => worker, onProgress: (f) => said.push(f) });
  assert.equal(worker.sent.length, 1);
  assert.ok(worker.sent[0].file instanceof Blob);
  assert.deepEqual(worker.sent[0].opts, OPTS);
  worker.emit('message', { type: 'progress', value: 0.2, stage: 'open' });
  work.cancel();
  assert.equal(worker.terminated, true);
  assert.equal(await work.result, null);
  // Whatever comes after (a stand-in that goes on) is not used.
  worker.terminated = false;
  worker.emit('message', { type: 'progress', value: 0.5, stage: 'plan' });
  worker.emit('error', null);
  assert.deepEqual(said, [0.2]);
  work.cancel();
  assert.equal(await work.result, null);
});

test('cancel on the page: the work stops at its next step, before the inference', async () => {
  const said = [];
  let work = null;
  work = startWork({
    file: SAMPLE, opts: OPTS, makeWorker: null, onProgress: (f, s) => {
      said.push(s);
      if (f > 0) work.cancel();
    },
  });
  assert.equal(await work.result, null);
  assert.equal(said.includes('plan'), false);
  // prepare itself, stopped: null.
  assert.equal(await prepare(readerOf(SAMPLE), SAMPLE.size, OPTS, { stopped: () => true }), null);
  let n = 0;
  assert.equal(await prepare(readerOf(SAMPLE), SAMPLE.size, OPTS, { onProgress: (f, s) => s === 'plan' && n++, stopped: () => n > 2 }), null);
});

// ------------------------------------------------------------ the Worker fails: done on the page

test('no Worker to be had (none, or it cannot be made): the page does the work', async () => {
  const a = await startWork({ file: SAMPLE, opts: OPTS, makeWorker: () => null }).result;
  const b = await startWork({ file: SAMPLE, opts: OPTS, makeWorker: () => { throw new Error('SecurityError'); } }).result;
  assert.equal(a.via, 'page');
  assert.equal(b.via, 'page');
  assert.equal(a.checked.ok, true);
  assert.deepEqual(plainOf(a), plainOf(b));
});

test('a Worker that fails (an error, a message it cannot read, "failed", a malformed answer, an answer of its own failing): the page does the work', async () => {
  const good = await startWork({ file: SAMPLE, opts: OPTS }).result;
  const cases = {
    error: (w) => w.emit('error', null),
    messageerror: (w) => w.emit('messageerror', null),
    failed: (w) => w.emit('message', { type: 'failed' }),
    nothing: (w) => w.emit('message', null),
    'unknown type': (w) => w.emit('message', { type: 'other' }),
    'no files': (w) => w.emit('message', { type: 'done', checked: { ...good.checked, files: {} }, plan: good.plan }),
    'a WXR file missing': (w) => w.emit('message', { type: 'done', checked: { ...good.checked, files: new Map() }, plan: good.plan }),
    'no pages in the plan': (w) => w.emit('message', { type: 'done', checked: good.checked, plan: { ...good.plan, pages: null } }),
    'a page as its tree': (w) => w.emit('message', { type: 'done', checked: good.checked, plan: { ...good.plan, pages: [{ kind: 'front', widths: { 1280: { box: {} } } }] } }),
    'a refusal without words': (w) => w.emit('message', { type: 'done', checked: { ok: false, code: 'sha256' }, plan: null }),
    'no DecompressionStream in the Worker': (w) => w.emit('message', { type: 'done', checked: { ok: false, code: 'no-stream', why: 'x' }, plan: null }),
    'the zip could not be read in the Worker': (w) => w.emit('message', { type: 'done', checked: UNREADABLE, plan: null }),
  };
  for (const [name, fail] of Object.entries(cases)) {
    const worker = fakeWorker({ serve: false });
    const said = [];
    const work = startWork({ file: SAMPLE, opts: OPTS, makeWorker: () => worker, onProgress: (f) => said.push(f) });
    worker.emit('message', { type: 'progress', value: 0.3, stage: 'open' });
    fail(worker);
    assert.equal(worker.terminated, true, name);
    const got = await work.result;
    assert.equal(got.via, 'page', name);
    assert.deepEqual(plainOf(got), plainOf(good), name);
    // The page's progress starts again from 0.
    assert.deepEqual(said.slice(0, 2), [0.3, 0], name);
    assert.equal(said.at(-1), 1, name);
  }
});

test('a Worker whose postMessage throws: the page does the work', async () => {
  const worker = fakeWorker({ serve: false });
  worker.postMessage = () => {
    throw new Error('DataCloneError');
  };
  const got = await startWork({ file: SAMPLE, opts: OPTS, makeWorker: () => worker }).result;
  assert.equal(got.via, 'page');
  assert.equal(worker.terminated, true);
});

test('progress the Worker says out of shape is not passed on', async () => {
  const worker = fakeWorker({ serve: false });
  const said = [];
  const work = startWork({ file: SAMPLE, opts: OPTS, makeWorker: () => worker, onProgress: (f, s) => said.push([f, s]) });
  worker.emit('message', { type: 'progress', value: 'x', stage: 'open' });
  worker.emit('message', { type: 'progress', value: 0.5, stage: 'other' });
  worker.emit('message', { type: 'progress', value: 7, stage: 'plan' });
  assert.deepEqual(said, [[1, 'plan']]);
  work.cancel();
  assert.equal(await work.result, null);
});

// ------------------------------------------------------------ the Worker's side

test('answerRequest: a request out of shape is answered "failed"; the WXR files\' bytes are handed over, not copied', async () => {
  const answers = [];
  const post = (data, transfer = []) => answers.push({ data, transfer });
  for (const bad of [null, { file: 'x', opts: OPTS }, { file: SAMPLE, opts: null }, { file: { slice: () => null, size: NaN }, opts: OPTS }]) {
    answers.length = 0;
    await answerRequest(bad, post);
    assert.deepEqual(answers.map((a) => a.data), [{ type: 'failed' }]);
  }
  answers.length = 0;
  await answerRequest({ file: SAMPLE, opts: OPTS }, post);
  const done = answers.at(-1);
  assert.equal(done.data.type, 'done');
  assert.ok(answers.slice(0, -1).every((a) => a.data.type === 'progress' && a.transfer.length === 0));
  const wxr = done.data.checked.wxr.map((n) => done.data.checked.files.get(n).buffer);
  assert.equal(wxr.length, 2);
  assert.deepEqual(new Set(done.transfer), new Set(wxr));
  assert.notEqual(answerOf(done.data), null);
  // An answer that cannot be copied (a function in it, say) is "failed", and the page does it.
  answers.length = 0;
  const throwing = (data, transfer) => (data.type === 'done' ? (() => { throw new Error('DataCloneError'); })() : answers.push({ data, transfer }));
  await answerRequest({ file: SAMPLE, opts: OPTS }, throwing);
  assert.deepEqual(answers.at(-1).data, { type: 'failed' });
});

test('answerOnPort: the request answered on the port it hands; without a port it is left', async () => {
  const answers = [];
  const port = { postMessage: (data, transfer = []) => answers.push({ data, transfer }) };
  for (const bad of [null, 'x', { file: SAMPLE, opts: OPTS }, { file: SAMPLE, opts: OPTS, port: null }, { file: SAMPLE, opts: OPTS, port: {} }]) {
    await answerOnPort(bad);
  }
  assert.deepEqual(answers, []);
  await answerOnPort({ file: SAMPLE, opts: OPTS, port });
  assert.equal(answers.at(-1).data.type, 'done');
  assert.equal(answers.at(-1).transfer.length, 2, 'the WXR files\' bytes handed over');
  answers.length = 0;
  await answerOnPort({ file: null, opts: OPTS, port });
  assert.deepEqual(answers.map((a) => a.data), [{ type: 'failed' }]);
});

test('classic-worker.mjs: where it is not a dedicated Worker it throws before it listens; in one it listens once and answers on the port', async () => {
  const heard = [];
  class Scope {
    addEventListener(type, f) {
      heard.push([type, f]);
    }
  }
  const had = { self: Object.getOwnPropertyDescriptor(globalThis, 'self'), scope: Object.getOwnPropertyDescriptor(globalThis, 'DedicatedWorkerGlobalScope') };
  const put = (name, value) => Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
  const restore = (name, d) => (d ? Object.defineProperty(globalThis, name, d) : delete globalThis[name]);
  try {
    // As in a window: no DedicatedWorkerGlobalScope, or self not one.
    put('self', new Scope());
    delete globalThis.DedicatedWorkerGlobalScope;
    await assert.rejects(import('./classic-worker.mjs?as=window'), /only in a dedicated Worker/);
    put('DedicatedWorkerGlobalScope', class {});
    await assert.rejects(import('./classic-worker.mjs?as=other'), /only in a dedicated Worker/);
    assert.deepEqual(heard, []);
    // As in a dedicated Worker: one listening, on self's "message"; the answer on the port handed.
    put('DedicatedWorkerGlobalScope', Scope);
    await import('./classic-worker.mjs?as=worker');
    assert.deepEqual(heard.map(([type]) => type), ['message']);
    const channel = new MessageChannel();
    const answers = [];
    const done = new Promise((resolve) => {
      channel.port1.onmessage = (event) => {
        answers.push(event.data);
        if (event.data?.type !== 'progress') resolve();
      };
    });
    heard[0][1]({ data: structuredClone({ file: SAMPLE, opts: OPTS, port: channel.port2 }, { transfer: [channel.port2] }) });
    await done;
    channel.port1.close();
    assert.equal(answers.at(-1).type, 'done');
    assert.notEqual(answerOf(answers.at(-1)), null);
    assert.ok(answers.slice(0, -1).every((m) => m.type === 'progress'));
  } finally {
    restore('self', had.self);
    restore('DedicatedWorkerGlobalScope', had.scope);
  }
});

test('classic-worker.mjs imports nothing at its head: the modules it needs wait for the words (words.mjs), and a request that came meanwhile would be lost', () => {
  const text = readFileSync(new URL('./classic-worker.mjs', import.meta.url), 'utf8');
  assert.doesNotMatch(text, /^\s*(?:import|export)\b(?!\s*\()/m);
  // Read once a request comes; where that fails, the page is told on the request's port (startWork: the page does the work).
  assert.match(text, /import\('\.\/classic-work-core\.mjs'\)\.then\([^;]+\{ type: 'failed' \}\)\);/);
});

test('answerOf: the shapes taken and refused', () => {
  assert.equal(answerOf(null), null);
  assert.equal(answerOf({ type: 'progress', value: 1 }), null);
  assert.equal(answerOf({ type: 'done' }), null);
  assert.equal(answerOf({ type: 'done', checked: { ok: 'yes' } }), null);
  assert.deepEqual(answerOf({ type: 'done', checked: { ok: false, code: 'x', why: 'y' }, plan: { anything: 1 } }), { checked: { ok: false, code: 'x', why: 'y' }, plan: null });
  const checked = { ok: true, manifest: {}, wxr: ['a'], files: new Map([['a', new Uint8Array(1)]]) };
  assert.deepEqual(answerOf({ type: 'done', checked, plan: null }), { checked, plan: null });
  assert.equal(answerOf({ type: 'done', checked: { ...checked, wxr: ['a', 'b'] }, plan: null }), null);
  assert.equal(answerOf({ type: 'done', checked: { ...checked, files: new Map([['a', [1]]]) }, plan: null }), null);
  const plan = { result: {}, drafts: {}, pages: [{ widths: { 1280: { url: '', outline: null } } }], groups: [], images: [], changes: [], notMade: {} };
  assert.deepEqual(answerOf({ type: 'done', checked, plan }), { checked, plan });
  assert.equal(answerOf({ type: 'done', checked, plan: { ...plan, notMade: null } }), null);
  assert.equal(answerOf({ type: 'done', checked, plan: { ...plan, pages: [{ widths: { 1280: { url: '', outline: { boxes: 'x' } } } }] } }), null);
  assert.equal(answerOf({ type: 'done', checked, plan: { ...plan, pages: [{ widths: { 1280: { url: 1, outline: null } } }] } }), null);
});
