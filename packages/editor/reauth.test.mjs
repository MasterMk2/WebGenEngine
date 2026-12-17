// Confirming who one is again (reauth.mjs, standalone.md §10.6) asks the root's API, also from an
// edition's page (/e/<id>/editor/editions.html), whose own API answers the account's ways 404
// not-in-edition (edition-rename.md §9.4).

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { rootApiOf } from './edition-core.mjs';
import { confirmWho } from './reauth.mjs';

test('the root\'s API from a page: its own at the root, the root\'s from an edition\'s', () => {
  assert.equal(rootApiOf('/editor/editions.html'), '../api', 'at the root: as before');
  assert.equal(rootApiOf('/cms/editor/editions.html'), '../api');
  assert.equal(rootApiOf('/e/2027/editor/editions.html'), '/api');
  assert.equal(rootApiOf('/cms/e/fest-2027/editor/editions.html'), '/cms/api');
  assert.equal(rootApiOf(undefined), '../api', 'without a page (node): as before');
});

// Just enough of a page for the window: elements that keep their listeners.
class El {
  constructor() { this.listeners = {}; }
  setAttribute() {}
  append() {}
  addEventListener(type, fn) { (this.listeners[type] ??= []).push(fn); }
  async fire(type, e = {}) { for (const fn of this.listeners[type] ?? []) await fn({ preventDefault() {}, ...e }); }
  showModal() {}
  close() { this.fire('close'); }
  remove() {}
  focus() {}
  select() {}
}

test('the window asks the root\'s API from an edition\'s page, and from the root\'s as before', async () => {
  const made = [];
  globalThis.document = { createElement: () => { const el = new El(); made.push(el); return el; }, body: { append() {} } };
  const asked = [];
  globalThis.fetch = async (url) => {
    asked.push(String(url));
    return { status: 200, json: async () => ({ wge: 1, ok: true, name: 'kan', secondFactor: { on: false } }) };
  };
  try {
    for (const [pathname, api] of [['/e/2027/editor/editions.html', '/api'], ['/cms/e/2027/editor/editions.html', '/cms/api'], ['/editor/editions.html', '../api']]) {
      globalThis.location = { pathname, href: `https://cms.example${pathname}`, hash: '' };
      asked.length = 0;
      made.length = 0;
      const done = confirmWho({ ok: false, reason: 'reauth' });
      await new Promise((resolve) => setTimeout(resolve, 0));
      const form = made.find((el) => el.listeners.submit);
      assert.ok(form, 'the window is shown');
      await form.fire('submit');
      assert.equal(await done, true);
      assert.deepEqual(asked, [`${api}/account`, `${api}/account/reauth`], pathname);
    }
  } finally {
    delete globalThis.document;
    delete globalThis.fetch;
    delete globalThis.location;
  }
});

test('an account of another provider confirms at the root\'s API too', () => {
  const text = readFileSync(new URL('reauth.mjs', import.meta.url), 'utf8');
  assert.match(text, /reauthAtProvider\(atRoot, said\)/);
  assert.doesNotMatch(text, /\bcall\('\/account/, 'no way of the account asked at the page\'s own API');
});
