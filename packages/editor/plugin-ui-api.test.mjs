// Tests of the module a plugin's screen imports (plugin-ui/api.mjs; docs/design/plugin-admin-ui.md §2.1,
// §2.2), with a window of the tests' own: it takes the port once, only from the parent, with one port
// and the editor's mark, then stops listening; it says it is there; it sends requests and takes answers.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { connect, WgeError, wge } from './plugin-ui/api.mjs';

function frameWindow() {
  const listeners = new Set();
  const win = {
    parent: { name: 'the editor' },
    addEventListener: (type, f) => type === 'message' && listeners.add(f),
    removeEventListener: (type, f) => type === 'message' && listeners.delete(f),
    send: (event) => [...listeners].forEach((f) => f(event)),
    listeners,
  };
  return win;
}

// The next message on a port, with a time limit (the tests do not hang).
const next = (port) => new Promise((resolve, reject) => {
  const t = setTimeout(() => reject(new Error('no message')), 1000);
  port.onmessage = (e) => {
    clearTimeout(t);
    resolve(e.data);
  };
});
const quiet = (port, ms = 80) => new Promise((resolve) => {
  port.onmessage = (e) => resolve(e.data);
  setTimeout(() => resolve('nothing'), ms);
});

test('outside a frame (here) there is no wge; the API is made on a window', () => {
  assert.equal(wge, null);
  const api = connect(frameWindow());
  assert.deepEqual(Object.keys(api).sort(), ['context', 'entries', 'notify', 'resize']);
  assert.deepEqual(Object.keys(api.entries).sort(), ['create', 'get', 'list', 'saveDraft']);
  assert.ok(Object.isFrozen(api) && Object.isFrozen(api.entries));
});

test('the port is taken once: from the parent only, with one port, marked as the editor\'s', async () => {
  const win = frameWindow();
  connect(win);
  assert.equal(win.listeners.size, 1);
  const mark = { wge: 'plugin-ui', v: 1 };
  const refused = [];
  for (const [what, event] of [
    ['another window', { source: { name: 'another' }, data: mark, ports: [new MessageChannel().port2] }],
    ['the frame itself', { source: win, data: mark, ports: [new MessageChannel().port2] }],
    ['no port', { source: win.parent, data: mark, ports: [] }],
    ['two ports', { source: win.parent, data: mark, ports: [new MessageChannel().port2, new MessageChannel().port2] }],
    ['another mark', { source: win.parent, data: { wge: 'plugin-ui', v: 2 }, ports: [new MessageChannel().port2] }],
    ['more in the mark', { source: win.parent, data: { wge: 'plugin-ui', v: 1, port: 'x' }, ports: [new MessageChannel().port2] }],
    ['not an object', { source: win.parent, data: 'plugin-ui', ports: [new MessageChannel().port2] }],
  ]) {
    win.send(event);
    if (win.listeners.size !== 1) refused.push(what);
  }
  assert.deepEqual(refused, [], 'none of these is taken');
  const channel = new MessageChannel();
  const said = next(channel.port1);
  win.send({ source: win.parent, data: mark, ports: [channel.port2] });
  assert.deepEqual(await said, { wge: 'ready', v: 1 }, 'it says it is there');
  assert.equal(win.listeners.size, 0, 'and stops listening');
  // A second port, even from the parent, is not taken (nothing listens).
  const other = new MessageChannel();
  win.send({ source: win.parent, data: mark, ports: [other.port2] });
  assert.equal(await quiet(other.port1), 'nothing');
  channel.port1.close();
  other.port1.close();
});

test('requests on the port, answers and refusals; what is not given is left out', async () => {
  const win = frameWindow();
  const api = connect(win);
  const channel = new MessageChannel();
  const editor = channel.port1;
  const ready = next(editor);
  win.send({ source: win.parent, data: { wge: 'plugin-ui', v: 1 }, ports: [channel.port2] });
  await ready;
  let asked = next(editor);
  const saving = api.entries.saveDraft('data-stall-a1', { name: '合成の店' }, 3);
  const req = await asked;
  assert.deepEqual(req, { id: req.id, op: 'entries.saveDraft', args: { id: 'data-stall-a1', values: { name: '合成の店' }, revision: 3 } });
  editor.postMessage({ id: req.id, ok: true, value: { revision: 4 } });
  assert.deepEqual(await saving, { revision: 4 });
  asked = next(editor);
  const conflict = api.entries.saveDraft('data-stall-a1', { name: 'x' }, 3, { en: { note: 'hi' } });
  const req2 = await asked;
  assert.deepEqual(req2.args, { id: 'data-stall-a1', values: { name: 'x' }, revision: 3, tr: { en: { note: 'hi' } } });
  // An answer to no request, then the right one.
  editor.postMessage({ id: 999, ok: true, value: 'stray' });
  editor.postMessage({ id: req2.id, ok: false, reason: 'conflict', message: 'ほかの人が先に保存しました。', revision: 9 });
  await assert.rejects(conflict, (e) => e instanceof WgeError && e.reason === 'conflict' && e.message === 'ほかの人が先に保存しました。' && e.revision === 9);
  asked = next(editor);
  const made = api.entries.create('stall');
  assert.deepEqual((await asked).args, { type: 'stall', values: {} });
  asked = next(editor);
  api.entries.create('stall', { name: 'a' }, { key: 'my-shop' });
  assert.deepEqual((await asked).args, { type: 'stall', values: { name: 'a' }, key: 'my-shop' });
  for (const [call, op, args] of [[() => api.context(), 'context', {}], [() => api.entries.list('stall'), 'entries.list', { type: 'stall' }], [() => api.entries.get('data-stall-a1'), 'entries.get', { id: 'data-stall-a1' }], [() => api.notify('保存しました'), 'notify', { text: '保存しました' }], [() => api.resize(800), 'resize', { height: 800 }]]) {
    asked = next(editor);
    call();
    const r = await asked;
    assert.deepEqual([r.op, r.args], [op, args]);
  }
  void made;
  editor.close();
});
