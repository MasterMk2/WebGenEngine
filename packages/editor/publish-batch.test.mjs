// node --test packages/editor/publish-batch.test.mjs
// 「まとめて公開」's box on a page of just enough elements. Its dataset is read-only, as a browser's
// is: a page whose dataset is a property like any other took an element made with one put in its
// place (Object.assign) as fine, and the box stayed on "読み込んでいます…" in a browser (2026-12-15).
import test from 'node:test';
import assert from 'node:assert/strict';
import { openBatch } from './publish-batch.mjs';

function fakeDocument() {
  class El {
    #data = {};
    constructor(tag) {
      Object.assign(this, { tagName: tag.toUpperCase(), children: [], listeners: {}, parent: null, className: '', id: '', textContent: '', hidden: false, disabled: false, checked: false });
    }
    // As in a browser: the element's own map, never one put in its place.
    get dataset() { return this.#data; }
    setAttribute(name, value) { this[`@${name}`] = String(value); }
    append(...nodes) {
      for (const n of nodes) {
        if (typeof n === 'object') n.parent = this;
        this.children.push(n);
      }
    }
    replaceChildren(...nodes) {
      this.children = [];
      this.append(...nodes);
    }
    addEventListener(type, fn) { (this.listeners[type] ??= []).push(fn); }
    dispatch(type) { return Promise.all((this.listeners[type] ?? []).map((fn) => fn({ preventDefault() {} }))); }
    showModal() { this.open = true; }
    close() {
      this.open = false;
      this.dispatch('close');
    }
    focus() {}
    *all() {
      for (const c of this.children) {
        if (typeof c !== 'object') continue;
        yield c;
        yield* c.all();
      }
    }
    // Only the selectors the box uses: a tag, an id, a class, [type=…], [data-…], :checked, :not(:disabled).
    matches(sel) {
      const m = /^([a-z]*)(?:#([\w-]+))?(?:\.([\w-]+))?(?:\[type=(\w+)\])?(?:\[data-(\w+)\])?(:checked|:not\(:disabled\))?$/.exec(sel);
      if (!m) throw new Error(`a selector this page does not know: ${sel}`);
      const [, tag, id, cls, type, data, state] = m;
      return (!tag || this.tagName === tag.toUpperCase()) && (!id || this.id === id) && (!cls || this.className.split(' ').includes(cls))
        && (!type || this.type === type) && (!data || Object.hasOwn(this.#data, data))
        && (state !== ':checked' || this.checked) && (state !== ':not(:disabled)' || !this.disabled);
    }
    querySelectorAll(sel) { return [...this.all()].filter((e) => e.matches(sel)); }
    querySelector(sel) { return this.querySelectorAll(sel)[0] ?? null; }
    closest(sel) {
      for (let e = this; e; e = e.parent) if (e.matches(sel)) return e;
      return null;
    }
  }
  const body = new El('body');
  return { body, activeElement: null, cookie: '', createElement: (tag) => new El(tag), contains: () => true };
}

const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

test('the box lists the drafts, each row by its page\'s id, and a run takes off the rows that went (the report of 2026-12-15)', async () => {
  const document = fakeDocument();
  globalThis.document = document;
  const thrown = [];
  const keep = (e) => thrown.push(e);
  process.on('unhandledRejection', keep);
  try {
    const sent = [];
    const call = async (path, body) => {
      sent.push(path);
      if (path === '/unpublished') {
        return { ok: true, pages: [{ id: 'about', kind: 'page', title: '概要', published: false, revision: 2 }, { id: 'part-header', kind: 'part', published: true, revision: 1 }] };
      }
      if (path === '/schedules') return { ok: false, reason: 'not-found' };
      return path === '/pages/about/publish' && body?.revision === 2 ? { ok: true } : { ok: false, reason: 'x' };
    };
    openBatch({ call, said: (_res, fallback) => fallback });
    await settle();
    assert.deepEqual(thrown, []);
    const list = document.body.querySelector('ul.batch-list');
    const rows = list.querySelectorAll('li');
    assert.deepEqual(rows.map((li) => li.dataset.id), ['part-header', 'about']);
    assert.deepEqual(list.querySelectorAll('li[data-id]').length, 2);

    // Only the page chosen is sent; its row is ticked off once it went, the header's left as it was.
    list.querySelector('input#batch-about').checked = true;
    await document.body.querySelector('button.primary').dispatch('click');
    assert.deepEqual(sent.filter((p) => p.startsWith('/pages/')), ['/pages/about/publish']);
    const [header, about] = list.querySelectorAll('li[data-id]').map((li) => li.querySelector('input'));
    assert.deepEqual([about.disabled, about.checked, header.disabled], [true, false, false]);
    assert.deepEqual(thrown, []);
  } finally {
    process.off('unhandledRejection', keep);
    delete globalThis.document;
  }
});
