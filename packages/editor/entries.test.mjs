// Tests for the form of one thing (entries.mjs) when another thing is opened: nothing of the last
// thing may be saved to the next one. The form runs here on a small stand-in for the page (only what
// entries.mjs uses of it), and the API answers when a test lets it, as a slow network does.
// Usage: node --test packages/editor/entries.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
// The words' tables, read as node reads them (WGE_LANG, else Japanese) before the stand-in for the
// page below makes words.mjs take this for a browser.
import './words.mjs';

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
  focus() { this.focused = true; }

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

function makeForm(api, more = {}) {
  return createEntries([type], {
    call: api.call,
    said: (res, fallback) => res.message ?? fallback,
    rowButton: () => new Element('button'),
    refresh: async () => true,
    status: () => {},
    taken: () => new Set(),
    ...more,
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

// ------------------------------------------------------------ publishing at a set time (operations.md §2.3)

// What the form gives 「日時を指定して公開」 (operations-ui.mjs scheduleInEntries), as a stand-in: the
// thing shown, how often its line was to be drawn again, and the publishes by hand it was told of.
function schedulesStub(note = null) {
  const seen = { shown: [], draws: 0, published: 0 };
  return {
    seen,
    show: (thing) => { seen.shown.push(thing); },
    draw: () => { seen.draws += 1; },
    afterPublish: async () => {
      seen.published += 1;
      return note;
    },
  };
}
// The forms made by the tests above listen to the same buttons: the next one alone does.
const alone = () => {
  for (const id of ['entry-publish', 'entry-unpublish']) document.getElementById(id).listeners = {};
};

test('the thing shown is given to the schedule with its revision as it is saved, and taken back when the form leaves it', async () => {
  alone();
  const api = server({ 'data-event-a': '合成の合唱', 'data-event-b': '合成の展示' });
  const schedules = schedulesStub();
  const entries = makeForm(api, { schedules });
  await entries.open('data-event-a');
  const a = schedules.seen.shown.at(-1);
  assert.equal(a.id, 'data-event-a');
  assert.equal(a.revision(), 1);
  typeInto('f-name', '合成の合唱（直した）');
  await sleep(900);
  assert.equal(a.revision(), 2, 'the revision saved, for the line to say the draft has moved on');
  assert.ok(schedules.seen.draws >= 1);
  await entries.open('data-event-b');
  assert.deepEqual(schedules.seen.shown.slice(-2).map((t) => t?.id ?? null), [null, 'data-event-b'], 'none while the next is read, then the next');
  await entries.close();
  assert.equal(schedules.seen.shown.at(-1), null);
});

test('before it is scheduled, what is written is saved; a field needed to publish, empty, is said by its name', async () => {
  alone();
  const api = server({ 'data-event-a': '合成の合唱' });
  const schedules = schedulesStub();
  const entries = makeForm(api, { schedules });
  await entries.open('data-event-a');
  const thing = schedules.seen.shown.at(-1);
  // Not waited for: it is saved before the schedule is sent.
  typeInto('f-name', '合成の合唱 2');
  assert.equal(await thing.ready(), null);
  assert.deepEqual(api.saves.map((s) => nameOf(s.source)), ['合成の合唱 2']);
  assert.equal(thing.revision(), 2);
  typeInto('f-name', '');
  assert.equal(await thing.ready(), '「名前」を入力してから予約してください。下書きは保存されています。');
  typeInto('f-name', 'x'.repeat(201));
  assert.equal(await thing.ready(), '修正するまで予約できません。赤字の欄を修正してください。');
  // What is said after scheduling, with the way to cancel it, is the form's line.
  let cancelled = 0;
  thing.status('12月3日（木）10:00 に公開を予約しました。', 'ok', { label: '予約を取り消す', run: () => { cancelled += 1; } });
  const line = document.getElementById('entry-status');
  const button = line.children.find((c) => c instanceof Element);
  assert.equal(line.textContent, '12月3日（木）10:00 に公開を予約しました。 予約を取り消す');
  button.dispatch('click');
  assert.equal(cancelled, 1);
});

test('published by hand, the schedule is told, and what it says of itself follows the line under the form', async () => {
  alone();
  const api = server({ 'data-event-a': '合成の合唱' });
  const schedules = schedulesStub('12月3日（木）10:00 の予約を、今公開したため取り消しました');
  const call = async (path, body) => (/\/publish$/.test(path) ? { ok: true } : api.call(path, body));
  const entries = makeForm({ ...api, call }, { schedules });
  await entries.open('data-event-a');
  document.getElementById('entry-publish').dispatch('click');
  await sleep(50);
  assert.equal(schedules.seen.published, 1);
  assert.equal(document.getElementById('entry-status').textContent, '公開しました。企画の一覧を置いたページに表示されます。12月3日（木）10:00 の予約を、今公開したため取り消しました。');
});

test('a thing written otherwise than the form writes it (made through the API) is scheduled as it is saved, nothing sent first', async () => {
  alone();
  const api = server({ 'data-event-a': '合成の合唱' });
  // The same content, written in one line with its keys in another order.
  api.drafts.get('data-event-a').source = '{"fields":{"name":"合成の合唱"},"v":1}';
  const schedules = schedulesStub();
  const entries = makeForm(api, { schedules });
  await entries.open('data-event-a');
  const thing = schedules.seen.shown.at(-1);
  assert.equal(await thing.ready(), null);
  assert.deepEqual(api.saves, [], 'nothing saved: the draft scheduled is the one saved');
  assert.equal(thing.revision(), 1);
  // A change is saved first, as before.
  typeInto('f-name', '合成の合唱 2');
  assert.equal(await thing.ready(), null);
  assert.deepEqual(api.saves.map((s) => nameOf(s.source)), ['合成の合唱 2']);
  assert.equal(thing.revision(), 2);
});

test('compared by what the form shows: white space around a line, a translation of a language the site does not have', async () => {
  alone();
  const api = server({ 'data-event-a': '合成の合唱' });
  api.drafts.get('data-event-a').source = '{"v":1,"fields":{"name":"  合成の合唱 "},"tr":{"fr":{"name":"Chorale"}}}';
  const schedules = schedulesStub();
  const entries = makeForm(api, { schedules });
  await entries.open('data-event-a');
  const thing = schedules.seen.shown.at(-1);
  assert.equal(await thing.ready(), null);
  assert.deepEqual(api.saves, []);
  // Something the form shows otherwise than saved is still not scheduled until saved (a save that failed).
  const failing = { ...api, call: async (path, body) => (/\/draft$/.test(path) ? { ok: false, reason: 'network' } : api.call(path, body)) };
  const other = makeForm(failing, { schedules });
  await other.open('data-event-a');
  typeInto('f-name', '合成の合唱（直した）');
  assert.equal(await schedules.seen.shown.at(-1).ready(), '保存できていないため、予約できません。しばらくしてから、もう一度押してください。');
});

// ------------------------------------------------------------ a writer's request to publish (review.md §5)

// What the form gives 「公開を依頼」 (review.mjs entryReview), as a stand-in: the things shown, and the
// saves, publishes by hand and refusals it was told of.
function reviewsStub() {
  const seen = { shown: [], saved: 0, published: 0, refused: [] };
  return {
    seen,
    show: (thing) => { seen.shown.push(thing); },
    saved: () => { seen.saved += 1; },
    published: () => { seen.published += 1; },
    refused: (res) => { seen.refused.push(res); },
  };
}

test('the thing shown is given to the request as it is saved, and taken back when the form leaves it', async () => {
  alone();
  const api = server({ 'data-event-a': '合成の合唱', 'data-event-b': '合成の展示' });
  const reviews = reviewsStub();
  const entries = makeForm(api, { reviews });
  await entries.open('data-event-a');
  const a = reviews.seen.shown.at(-1);
  assert.equal(a.id, 'data-event-a');
  assert.equal(nameOf(a.source()), '合成の合唱');
  typeInto('f-name', '合成の合唱（直した）');
  await sleep(900);
  assert.equal(nameOf(a.source()), '合成の合唱（直した）', 'the source saved, for the line to say it is not the one asked for');
  assert.ok(reviews.seen.saved >= 1);
  await entries.open('data-event-b');
  assert.deepEqual(reviews.seen.shown.slice(-2).map((t) => t?.id ?? null), [null, 'data-event-b'], 'none while the next is read, then the next');
  await entries.close();
  assert.equal(reviews.seen.shown.at(-1), null);
});

test('before it is asked for, what is written is saved; a field needed to publish, empty, is said under the form by its name', async () => {
  alone();
  const api = server({ 'data-event-a': '合成の合唱' });
  const reviews = reviewsStub();
  const entries = makeForm(api, { reviews });
  await entries.open('data-event-a');
  const thing = reviews.seen.shown.at(-1);
  const line = () => document.getElementById('entry-status').textContent;
  // Not waited for: it is saved before it is asked for, and the revision saved is the one asked for.
  typeInto('f-name', '合成の合唱 2');
  assert.equal(await thing.ready(), 2);
  assert.deepEqual(api.saves.map((s) => nameOf(s.source)), ['合成の合唱 2']);
  typeInto('f-name', '');
  // Only named here: the request's window is still open, a field behind it cannot take the focus, and
  // closing the window gives the focus back to 「公開を依頼」 (seen in Chromium, 2026-12-13). The window
  // closes first and then has it said and focused, as when the server finds it empty.
  assert.deepEqual(await thing.ready(), { missing: 'name' });
  assert.notEqual(document.getElementById('f-name').focused, true);
  thing.missing('name');
  assert.equal(line(), '「名前」を入力してから依頼してください。下書きは保存されています。');
  assert.equal(document.getElementById('f-name').focused, true);
  typeInto('f-name', 'x'.repeat(201));
  assert.equal(await thing.ready(), null);
  assert.equal(line(), '修正するまで依頼できません。赤字の欄を修正してください。');
  // The server finding a field empty (another person emptied it meanwhile) is said the same way.
  thing.missing('name');
  assert.equal(line(), '「名前」を入力してから依頼してください。下書きは保存されています。');
});

test('published by hand, the request is told; refused the right to publish, it is told to offer asking instead', async () => {
  alone();
  const api = server({ 'data-event-a': '合成の合唱' });
  const reviews = reviewsStub();
  let answer = { ok: true };
  const call = async (path, body) => (/\/publish$/.test(path) ? answer : api.call(path, body));
  const entries = makeForm({ ...api, call }, { reviews });
  await entries.open('data-event-a');
  document.getElementById('entry-publish').dispatch('click');
  await sleep(50);
  assert.equal(reviews.seen.published, 1);
  assert.deepEqual(reviews.seen.refused, []);
  answer = { ok: false, reason: 'forbidden', message: '公開する権限がありません。' };
  document.getElementById('entry-publish').dispatch('click');
  await sleep(50);
  assert.equal(reviews.seen.published, 1);
  assert.deepEqual(reviews.seen.refused, [answer]);
  assert.equal(document.getElementById('entry-status').textContent, '公開する権限がありません。');
  // A field found empty is not a refusal of the right: nothing is offered.
  answer = { ok: false, reason: 'incomplete', field: 'name' };
  document.getElementById('entry-publish').dispatch('click');
  await sleep(50);
  assert.equal(reviews.seen.refused.length, 1);
  assert.equal(document.getElementById('entry-status').textContent, '「名前」を入力してから公開してください。下書きは保存されています。');
});
