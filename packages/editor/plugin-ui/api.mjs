// The module a plugin's screen imports (docs/design/plugin-admin-ui.md §2.2), served by WebGenEngine as
// /editor/plugin-ui/_wge/api.mjs. It runs in the plugin's frame (an opaque origin), never in the editor:
//
//   import { wge } from '/editor/plugin-ui/_wge/api.mjs';
//   const { site, user, types } = await wge.context();
//   const list = await wge.entries.list('stall');
//   const one = await wge.entries.get(list[0].id);
//   await wge.entries.saveDraft(one.id, { ...one.values, name: '合成の店' }, one.revision);
//   wge.notify('保存しました');
//
// The editor hands this frame one port (§2.1). This module takes it from the frame's window once: only
// from the parent window, only with exactly one port and the editor's mark, and then stops listening.
// Everything after goes on the port. A refused request rejects with a WgeError (its reason and words).
// A request is what JSON writes, read once by the editor: do not put one object or array in two places
// of one request (pass a copy; { en: t, fr: t } is refused), nor an array with holes or other keys.

/** A request the editor refused: `reason` as the editor or the server gave it, the words in `message`. */
export class WgeError extends Error {
  constructor(reason, message, more = {}) {
    super(message || reason);
    this.name = 'WgeError';
    this.reason = reason;
    Object.assign(this, more);
  }
}

const isMark = (d) => d !== null && typeof d === 'object' && !Array.isArray(d) && d.wge === 'plugin-ui' && d.v === 1 && Object.keys(d).length === 2;

/**
 * The API on the window `win` (the frame's own): what the plugin calls. Exported for the tests, which
 * give a window of their own; a plugin uses `wge`.
 */
export function connect(win) {
  const pending = new Map();
  let next = 1;
  const port = new Promise((resolve) => {
    const take = (event) => {
      // Only the editor that made this frame (the parent), with one port, marked as its own.
      if (event.source !== win.parent || event.source === win || !event.ports || event.ports.length !== 1 || !isMark(event.data)) return;
      win.removeEventListener('message', take);
      const p = event.ports[0];
      p.onmessage = (e) => answered(e.data);
      // Says it is here: the editor waits for this (§1.5), and acts on nothing before it.
      p.postMessage({ wge: 'ready', v: 1 });
      resolve(p);
    };
    win.addEventListener('message', take);
  });

  function answered(d) {
    const job = d !== null && typeof d === 'object' ? pending.get(d.id) : undefined;
    if (!job) return;
    pending.delete(d.id);
    if (d.ok === true) job.resolve(d.value);
    else job.reject(new WgeError(String(d.reason ?? 'failed'), String(d.message ?? ''), Number.isSafeInteger(d.revision) ? { revision: d.revision } : {}));
  }

  // One request: what is not given is left out (a value JSON does not write is refused by the editor).
  async function ask(op, args) {
    const p = await port;
    const id = next++;
    const clean = Object.fromEntries(Object.entries(args).filter(([, v]) => v !== undefined));
    return new Promise((resolve, reject) => {
      pending.set(id, { resolve, reject });
      p.postMessage({ id, op, args: clean });
    });
  }

  return Object.freeze({
    /** The plugin, the site (name, languages, site or blog), the person's role, the plugin's types. */
    context: () => ask('context', {}),
    entries: Object.freeze({
      /** The plugin's type's things: [{ id, key, title, published }] (no revision: read one to save it). */
      list: (type) => ask('entries.list', { type }),
      /** One thing: { id, type, key, values, tr, revision, published, changed }. */
      get: (id) => ask('entries.get', { id }),
      /** Saves a thing's draft from its values, over the revision read (entries.get): { revision }. */
      saveDraft: (id, values, revision, tr) => ask('entries.saveDraft', { id, values, revision, tr }),
      /** Makes a thing of the type as a draft (its key made when none is given): { id, key, revision }. */
      create: (type, values = {}, { key, tr } = {}) => ask('entries.create', { type, values, key, tr }),
    }),
    /** A line outside the frame, after the plugin's name (200 characters, one line). */
    notify: (text) => ask('notify', { text }),
    /** The frame's height in CSS px (kept between 120 and 4000): the height given. */
    resize: (height) => ask('resize', { height }),
  });
}

/** The API in a plugin's frame. */
export const wge = typeof globalThis.addEventListener === 'function' && typeof globalThis.window === 'object' ? connect(globalThis) : null;
