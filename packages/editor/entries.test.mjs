// Tests for the form of one thing (entries.mjs) when another thing is opened: nothing of the last
// thing may be saved to the next one. The form runs here on a small stand-in for the page (only what
// entries.mjs uses of it), and the API answers when a test lets it, as a slow network does.
// Usage: node --test packages/editor/entries.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';

// ------------------------------------------------------------ a stand-in for the page

class Element {
  constructor(tag) {
    this.tagName = tag.toUpperCase();
    this.children = [];
    this.parent = null;
    this.text = '';
    this.attributes = {};
    this.listeners = {};
    this.classes = new Set();
    this.hidden = false;
    this.value = '';
    this.disabled = false;
  }

  get className() { return [...this.classes].join(' '); }
  set className(v) { this.classes = new Set(String(v).split(/\s+/).filter(Boolean)); }
  get classList() {
    const c = this.classes;
    return { add: (...n) => n.forEach((x) => c.add(x)), remove: (...n) => n.forEach((x) => c.delete(x)), contains: (n) => c.has(n), toggle: (n, on = !c.has(n)) => (on ? c.add(n) : c.delete(n), on) };
  }

  get textContent() { return this.text + this.children.map((c) => (typeof c === 'string' ? c : c.textContent)).join(''); }
  set textContent(v) {
    this.replaceChildren();
    this.text = String(v);
  }

  append(...nodes) {
    for (const n of nodes) {
      if (n instanceof Element) {
        n.parent?.children.splice(n.parent.children.indexOf(n), 1);
        n.parent = this;
      }
      this.children.push(n);
    }
  }

  replaceChildren(...nodes) {
    for (const c of this.children) if (c instanceof Element) c.parent = null;
    this.children = [];
    this.text = '';
    this.append(...nodes);
  }

  setAttribute(k, v) { this.attributes[k] = String(v); }
  getAttribute(k) { return this.attributes[k] ?? null; }
  removeAttribute(k) { delete this.attributes[k]; }
  addEventListener(type, fn) { (this.listeners[type] ??= []).push(fn); }
  dispatch(type) { for (const fn of this.listeners[type] ?? []) fn({ type, target: this, preventDefault() {} }); }

  get isConnected() {
    let n = this;
    while (n.parent) n = n.parent;
    return n === body;
  }

  * walk() {
    for (const c of this.children) {
      if (c instanceof Element) {
        yield c;
        yield* c.walk();
      }
    }
  }
}

const body = new Element('body');
const listeners = {};
globalThis.window = { addEventListener: (type, fn) => (listeners[type] ??= []).push(fn), confirm: () => true };
globalThis.document = {
  title: '一覧',
  createElement: (tag) => new Element(tag),
  getElementById: (id) => {
    for (const el of body.walk()) if (el.id === id) return el;
    return null;
  },
};
// What the page leaves the form to fill (posts.html).
for (const id of ['posts', 'types', 'entry', 'entry-title', 'entry-key', 'entry-state', 'entry-save', 'entry-status', 'entry-fields', 'entry-actions', 'entry-publish', 'entry-unpublish']) {
  const el = new Element(id === 'entry-publish' || id === 'entry-unpublish' ? 'button' : 'div');
  el.id = id;
  body.append(el);
}
const keptAlive = [];
globalThis.fetch = async (url, init) => {
  keptAlive.push({ url, body: JSON.parse(init.body) });
  return { ok: true };
};

const { createEntries } = await import('./entries.mjs');

// ------------------------------------------------------------ the API, answered when a test says

const type = { id: 'event', label: '企画', title: 'name', fields: [{ name: 'name', label: '名前', type: 'text', required: false, max: 200 }] };
const sourceOf = (name) => `{\n  "v": 1,\n  "fields": {\n    "name": "${name}"\n  }\n}\n`;
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// Each thing's draft on the "server", and the saves sent; a load or a save waits while held. Every thing is
// at the same version, as two things just made are: a save sent to the wrong one is taken as it is.
function server(things) {
  const drafts = new Map(Object.entries(things).map(([id, name]) => [id, { source: sourceOf(name), revision: 1 }]));
  const saves = [];
  const held = new Map();
  const call = async (path, body) => {
    const m = /^\/pages\/([a-z0-9-]+)\/(load|draft)$/.exec(path);
    if (!m) return { ok: false, reason: 'not-found' };
    const [, id, what] = m;
    if (held.has(`${what}:${id}`)) await held.get(`${what}:${id}`).promise;
    if (what === 'load') {
      const d = drafts.get(id);
      return { ok: true, draft: { ...d, savedAt: 1 }, published: null, unpublishedChanges: true };
    }
    saves.push({ id, source: body.source, baseRevision: body.baseRevision });
    const d = drafts.get(id);
    if (!d) return { ok: false, reason: 'not-loaded' };
    if (body.baseRevision !== d.revision) return { ok: false, reason: 'conflict', draft: { ...d } };
    d.revision += 1;
    d.source = body.source;
    return { ok: true, revision: d.revision, unpublishedChanges: true };
  };
  const hold = (id, what = 'load') => {
    let release;
    const promise = new Promise((r) => { release = r; });
    held.set(`${what}:${id}`, { promise, release });
    return () => {
      held.delete(`${what}:${id}`);
      release();
    };
  };
  return { call, saves, drafts, hold };
}

function makeForm(api) {
  return createEntries([type], {
    call: api.call,
    said: (res, fallback) => res.message ?? fallback,
    rowButton: () => new Element('button'),
    refresh: async () => true,
    status: () => {},
    taken: () => new Set(),
  });
}

const typeInto = (id, value) => {
  const el = document.getElementById(id);
  if (!el) return false;
  el.value = value;
  el.dispatch('input');
  return true;
};
const nameOf = (source) => JSON.parse(source).fields.name;

// ------------------------------------------------------------ the tests

test('written while the next thing is being read, nothing of the last thing is saved to it', async () => {
  const api = server({ 'data-event-a': '合成の合唱', 'data-event-b': '合成の展示' });
  const entries = makeForm(api);
  await entries.open('data-event-a');
  assert.equal(document.getElementById('f-name').value, '合成の合唱');
  const release = api.hold('data-event-b');
  const opening = entries.open('data-event-b');
  // What is on the screen while it is read: whatever field there is, one writes into it.
  typeInto('f-name', '合成の合唱（直した）');
  await sleep(900);
  release();
  await opening;
  await sleep(900);
  assert.deepEqual(api.saves.filter((s) => s.id === 'data-event-b').map((s) => nameOf(s.source)), [], 'no save of the last thing\'s content to the next one');
  assert.equal(nameOf(api.drafts.get('data-event-b').source), '合成の展示');
  assert.equal(document.getElementById('f-name').value, '合成の展示');
});

test('a change not saved yet goes to its own thing when another is opened from the address', async () => {
  const api = server({ 'data-event-a': '合成の合唱', 'data-event-b': '合成の展示' });
  const entries = makeForm(api);
  await entries.open('data-event-a');
  typeInto('f-name', '合成の合唱（直した）');
  // Before the wait for saving is over, #e=data-event-b in the address.
  await entries.open('data-event-b');
  await sleep(900);
  assert.deepEqual(api.saves.map((s) => [s.id, nameOf(s.source)]), [['data-event-a', '合成の合唱（直した）']]);
  assert.equal(nameOf(api.drafts.get('data-event-b').source), '合成の展示');
  assert.equal(document.getElementById('f-name').value, '合成の展示');
});

test('a thing read after another was opened leaves the form to the one opened last', async () => {
  const api = server({ 'data-event-a': '合成の合唱', 'data-event-b': '合成の展示', 'data-event-c': '合成の模擬店' });
  const entries = makeForm(api);
  const release = api.hold('data-event-b');
  const slow = entries.open('data-event-b');
  await entries.open('data-event-c');
  release();
  await slow;
  assert.equal(document.getElementById('f-name').value, '合成の模擬店');
  assert.equal(document.getElementById('entry-key').textContent, '#c');
  typeInto('f-name', '合成の模擬店（直した）');
  await sleep(900);
  assert.deepEqual(api.saves.map((s) => [s.id, nameOf(s.source), s.baseRevision]), [['data-event-c', '合成の模擬店（直した）', 1]]);
});

test('while a thing is read, the form has no fields or buttons, and leaving the page sends nothing', async () => {
  const api = server({ 'data-event-a': '合成の合唱', 'data-event-b': '合成の展示' });
  const entries = makeForm(api);
  await entries.open('data-event-a');
  const release = api.hold('data-event-b');
  const opening = entries.open('data-event-b');
  await sleep(10);
  assert.equal(document.getElementById('f-name'), null);
  assert.equal(document.getElementById('entry-actions').hidden, true);
  keptAlive.length = 0;
  for (const fn of listeners.pagehide ?? []) fn();
  assert.deepEqual(keptAlive, []);
  release();
  await opening;
  assert.equal(document.getElementById('entry-actions').hidden, false);
});

test('written while the last thing’s save is on its way, that goes to the last thing too; the next starts from its own version', async () => {
  const api = server({ 'data-event-a': '合成の合唱', 'data-event-b': '合成の展示' });
  const entries = makeForm(api);
  await entries.open('data-event-a');
  const releaseSave = api.hold('data-event-a', 'draft');
  typeInto('f-name', '合成の合唱 1');
  await sleep(900);
  // A's save is on its way (slow) when B is opened; A's fields are still there, and written into.
  const opening = entries.open('data-event-b');
  typeInto('f-name', '合成の合唱 2');
  await sleep(900);
  // The first save answered; the second (sent after it) is slower than reading B would be.
  releaseSave();
  const releaseSecond = api.hold('data-event-a', 'draft');
  await sleep(50);
  releaseSecond();
  await opening;
  assert.equal(document.getElementById('f-name').value, '合成の展示');
  typeInto('f-name', '合成の展示 1');
  await sleep(900);
  assert.deepEqual(api.saves.map((s) => [s.id, nameOf(s.source), s.baseRevision]), [
    ['data-event-a', '合成の合唱 1', 1],
    ['data-event-a', '合成の合唱 2', 2],
    ['data-event-b', '合成の展示 1', 1],
  ]);
  assert.equal(nameOf(api.drafts.get('data-event-a').source), '合成の合唱 2');
  assert.equal(nameOf(api.drafts.get('data-event-b').source), '合成の展示 1');
});

// The line beside the buttons says what is being done with what was written (saveState).
const saveLine = () => document.getElementById('entry-save').textContent;

test('back to what is saved, the line no longer says a change waits or cannot be saved', async () => {
  const api = server({ 'data-event-a': '合成の合唱' });
  const entries = makeForm(api);
  await entries.open('data-event-a');
  // Not saved yet in this form: a value that cannot be saved, then the saved one again.
  typeInto('f-name', 'x'.repeat(201));
  assert.equal(saveLine(), '修正するまで保存されません');
  typeInto('f-name', '合成の合唱');
  assert.equal(saveLine(), '');
  // Written and taken back before the wait is over: nothing waits, nothing is sent.
  typeInto('f-name', '合成の合唱 1');
  assert.equal(saveLine(), '未保存の変更があります');
  typeInto('f-name', '合成の合唱');
  assert.equal(saveLine(), '');
  await sleep(900);
  assert.deepEqual(api.saves, []);
  // Saved once: back to the saved value after a wrong one, it says so again.
  typeInto('f-name', '合成の合唱 2');
  await sleep(900);
  assert.equal(saveLine(), '保存しました');
  typeInto('f-name', 'x'.repeat(201));
  assert.equal(saveLine(), '修正するまで保存されません');
  typeInto('f-name', '合成の合唱 2');
  assert.equal(saveLine(), '保存しました');
  assert.deepEqual(api.saves.map((s) => nameOf(s.source)), ['合成の合唱 2']);
});
