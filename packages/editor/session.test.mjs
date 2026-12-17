// node --test packages/editor/session.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { deviceName, enrollNeeded, loginNeeded, nextPage, offerSignIn, said, showAccount, signedOut } from './session.mjs';
import { unseenPasskeys } from './passkey.mjs';
import * as session from './session.mjs';

test('the editor\'s first ping: the server\'s own error (5xx) is never taken for no API (the review of #223)', async () => {
  assert.equal(typeof session.pingOf, 'function');
  const answer = (status, body) => async () => ({ status, ok: status < 300, json: async () => (body === undefined ? Promise.reject(new SyntaxError('not JSON')) : body) });
  // The API's own answer, as it is (an API's error with its own body too).
  assert.deepEqual(await session.pingOf(answer(200, { wge: 1, ok: true })), { wge: 1, ok: true });
  assert.deepEqual(await session.pingOf(answer(500, { wge: 1, ok: false, reason: 'storage' })), { wge: 1, ok: false, reason: 'storage' });
  // A gateway's or the server's page in its place (a request stopped at its time limit: 502, 504, an empty 500):
  // a refusal in the API's form, so that the editor says so and never keeps the pages in this browser.
  for (const status of [500, 502, 503, 504]) {
    const res = await session.pingOf(answer(status));
    assert.equal(res.wge, 1);
    assert.equal(res.ok, false);
    assert.equal(res.reason, 'server');
    assert.match(res.message, new RegExp(`${status}`));
  }
  // A gateway's own error in JSON (not the API's: no wge): the server's error too, never no API.
  const gateway = await session.pingOf(answer(502, { message: 'Bad Gateway' }));
  assert.equal(gateway.wge, 1);
  assert.equal(gateway.reason, 'server');
  // No API here (a page of files only, not found, or no network): null, as before.
  assert.equal(await session.pingOf(answer(404)), null);
  assert.equal(await session.pingOf(answer(200)), null);
  assert.equal(await session.pingOf(async () => { throw new TypeError('network'); }), null);
});

test('the second step comes first only where ping says so (standalone.md §10.3)', () => {
  assert.equal(enrollNeeded({ wge: 1, ok: false, reason: 'enroll', enroll: true, account: { name: 'a' } }), true);
  assert.equal(enrollNeeded({ wge: 1, ok: false, reason: 'forbidden' }), false);
  assert.equal(enrollNeeded({ wge: 1, ok: true }), false);
  assert.equal(enrollNeeded({ ok: false, reason: 'enroll', enroll: true }), false);
  assert.equal(enrollNeeded(null), false);
});

test('what a session was opened from, in a few words', () => {
  assert.equal(deviceName('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36'), 'Windows の Chrome');
  assert.equal(deviceName('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36 Edg/140.0.0.0'), 'Windows の Edge');
  assert.equal(deviceName('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'), 'iPhone の Safari');
  assert.equal(deviceName('Mozilla/5.0 (Macintosh; Intel Mac OS X 14.0; rv:130.0) Gecko/20100101 Firefox/130.0'), 'Mac の Firefox');
  assert.equal(deviceName('Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36'), 'Android の Chrome');
  assert.equal(deviceName('curl/8.5.0'), '');
  assert.equal(deviceName(''), '');
  assert.equal(deviceName(undefined), '');
});

test('only the standalone server\'s ping asks to sign in', () => {
  assert.equal(loginNeeded({ wge: 1, ok: false, reason: 'unauthenticated', login: true }), true);
  // A front's refusal has no "login": the editor stops as before, and does not go to a sign-in page.
  assert.equal(loginNeeded({ wge: 1, ok: false, reason: 'unauthenticated', message: '前段' }), false);
  assert.equal(loginNeeded({ wge: 1, ok: true }), false);
  assert.equal(loginNeeded(null), false);
  assert.equal(loginNeeded({ ok: false, reason: 'unauthenticated', login: true }), false);
});

test('after signing in, it goes back to one of the editor\'s own pages only', () => {
  assert.equal(nextPage('#next=index.html%23p%3Dabout'), 'index.html#p=about');
  assert.equal(nextPage('#next=posts.html%23e%3Ddata-event-dance'), 'posts.html#e=data-event-dance');
  assert.equal(nextPage('#next=account.html'), 'account.html');
  assert.equal(nextPage('#next=operations.html'), 'operations.html');
  assert.equal(nextPage('#next=rules.html%23edit%3Dstall'), 'rules.html#edit=stall');
  assert.equal(nextPage('#next=import.html'), 'import.html');
  assert.equal(nextPage('#next=design.html'), 'design.html');
  assert.equal(nextPage('#next=home.html'), 'home.html');
  // A plugin's screen (plugin-admin-ui.md §3), with the id after #id=.
  assert.equal(nextPage('#next=plugin-ui.html%23id%3Dstall-map'), 'plugin-ui.html#id=stall-map');
  assert.equal(nextPage('#next=plugin-ui.html'), 'plugin-ui.html');
  // The editor without a page (/editor/, where the server's root goes) is the home; with one, that page.
  assert.equal(nextPage('#next=index.html'), 'home.html');
  assert.equal(nextPage('#next=index.html%23p%3Dtop'), 'index.html#p=top');
  // Anywhere else, or nowhere said: the home (editor-ux.md §4.1.1, §5).
  for (const away of ['#next=https%3A%2F%2Fevil.example%2F', '#next=%2F%2Fevil.example', '#next=..%2Fsite%2F', '#next=javascript%3Aalert(1)', '#next=index.html%3Fx', '#next=%E0%A4%A', '', '#p=top']) {
    assert.equal(nextPage(away), 'home.html', away);
  }
});

test('the words of a refusal', () => {
  assert.equal(said({ message: 'サーバーの言葉' }, '代わり'), 'サーバーの言葉');
  assert.equal(said({ reason: 'other' }, '代わり'), '代わり');
  assert.match(said({ reason: 'network' }, '代わり'), /接続できません/);
  assert.match(said({ reason: 'blocked' }, '代わり'), /WAF/);
});

test('without an account shown, no refusal is taken as signed out', () => {
  // Behind a front, "unauthenticated" is the front's to handle (server.md §6): no offer to sign in here.
  assert.equal(signedOut({ reason: 'unauthenticated' }), false);
});

// A page of just enough elements for the window that signs in again: what it holds, its listeners.
function fakePage() {
  class El {
    constructor(tag) {
      Object.assign(this, { tagName: tag.toUpperCase(), children: [], listeners: {}, dataset: {}, hidden: false, textContent: '', open: false });
    }
    append(...nodes) { this.children.push(...nodes); }
    replaceChildren(...nodes) { this.children = [...nodes]; }
    setAttribute(name, value) { this[`@${name}`] = value; }
    addEventListener(type, fn) { (this.listeners[type] ??= []).push(fn); }
    dispatch(type, event = {}) { return (this.listeners[type] ?? []).map((fn) => fn(event)); }
    showModal() { this.open = true; }
    close() { this.open = false; this.dispatch('close'); }
    remove() {}
    focus() {}
    select() {}
    get text() { return [this.textContent, ...this.children.map((c) => (typeof c === 'string' ? c : c.hidden ? '' : c.text))].join(''); }
    find(test) {
      if (test(this)) return this;
      for (const c of this.children) {
        const found = typeof c === 'string' ? null : c.find(test);
        if (found) return found;
      }
      return null;
    }
  }
  const toolbar = new El('div');
  const body = new El('body');
  return { toolbar, body, document: { body, createElement: (tag) => new El(tag), querySelector: (s) => (s === '.toolbar' ? toolbar : null) } };
}

test('an answer not the API\'s keeps its status: a 5xx (a time limit) is told from a WAF\'s refusal (the review of #319)', async () => {
  for (const status of [403, 504]) {
    globalThis.fetch = async () => ({ status, ok: false, json: async () => Promise.reject(new SyntaxError('not JSON')) });
    assert.deepEqual(await session.call('/import/steps/x', {}), { ok: false, reason: 'blocked', status });
  }
  globalThis.fetch = async () => ({ status: 409, ok: false, json: async () => ({ wge: 1, ok: false, reason: 'import-busy' }) });
  assert.deepEqual(await session.call('/import', {}), { wge: 1, ok: false, reason: 'import-busy' });
  delete globalThis.fetch;
});

test('signing in again tells of passkeys added lately that this browser has not seen (passkey.md §2.8, the re-review\'s I1)', async () => {
  const { toolbar, body, document } = fakePage();
  const store = new Map();
  Object.assign(globalThis, { document, localStorage: { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, v) } });
  const added = { id: 3, name: 'Windows の Chrome', createdAt: 1_800_000_000_000 };
  globalThis.fetch = async () => ({ json: async () => ({ wge: 1, ok: true, account: { name: 'writer' }, newPasskeys: [added] }) });
  showAccount({ name: 'writer', role: 'writer', can: ['edit'] });
  const signInAgain = async () => {
    let retried = 0;
    offerSignIn(() => { retried++; });
    toolbar.find((e) => e.textContent === 'ログインし直す').dispatch('click');
    const dialog = body.children.at(-1);
    dialog.find((e) => e.id === 'signin-again-password').value = 'writer-password-1';
    await Promise.all(dialog.find((e) => e.tagName === 'FORM').dispatch('submit', { preventDefault() {} }));
    return { dialog, retried };
  };
  const { dialog, retried } = await signInAgain();
  // Signed in: what waited goes on at once; the window stays, telling of the passkey, until 続ける.
  assert.equal(retried, 1);
  assert.equal(dialog.open, true);
  assert.match(dialog.text, /最近追加されたパスキー/);
  assert.match(dialog.text, /「Windows の Chrome」（.+ に追加）/);
  assert.match(dialog.text, /心当たりがなければ、アカウントの画面でそのパスキーを削除し、パスワードを変更してください。/);
  assert.equal(dialog.find((e) => e.tagName === 'A')?.href, 'account.html#passkeys');
  assert.equal(unseenPasskeys([added]).length, 1);
  dialog.find((e) => e.textContent === '続ける').dispatch('click');
  assert.equal(dialog.open, false);
  assert.deepEqual(unseenPasskeys([added]), []);
  // Seen in this browser: the next time, the window closes as before.
  const later = await signInAgain();
  assert.equal(later.retried, 1);
  assert.equal(later.dialog.open, false);
  delete globalThis.document;
  delete globalThis.localStorage;
  delete globalThis.fetch;
});

test('the second step advised where it is optional and not set up: a link to it beside the name (standalone.md §10.3)', () => {
  const nudgeIn = (account, pathname) => {
    const { toolbar, document } = fakePage();
    Object.assign(globalThis, { document, location: { pathname } });
    showAccount(account);
    delete globalThis.document;
    delete globalThis.location;
    return toolbar.find((e) => e.className === 'link second-factor-nudge');
  };
  const writer = { name: 'writer', role: 'writer', can: ['edit'] };
  const link = nudgeIn({ ...writer, secondFactor: 'suggested' }, '/editor/posts.html');
  assert.equal(link?.href, 'account.html#second-factor');
  assert.equal(link?.textContent, '2 段階認証を設定する');
  // Set up, or where it is required (ping says nothing then): none.
  assert.equal(nudgeIn(writer, '/editor/posts.html'), null);
  // On the account page its section says it: none in the toolbar.
  assert.equal(nudgeIn({ ...writer, secondFactor: 'suggested' }, '/editor/account.html'), null);
});

test('the page\'s first ping is asked once for every reader, the later ones anew (#386, editor-ux.md §4.1.4)', async () => {
  const asked = [];
  const was = globalThis.fetch;
  globalThis.fetch = async (url, init) => {
    asked.push([url, init?.headers?.['x-wge-lang'] ?? null]);
    return { status: 200, ok: true, json: async () => ({ wge: 1, ok: true, n: asked.length, account: { name: 'a' } }) };
  };
  try {
    const { firstPing } = await import('./first-ping.mjs');
    const [a, b, c] = await Promise.all([session.firstCall(), session.firstPingOf(), firstPing()]);
    assert.equal(asked.length, 1, 'one request for the three readers');
    assert.equal(asked[0][0], '../api/ping');
    assert.ok(typeof asked[0][1] === 'string' && asked[0][1] !== '', 'the screen\'s language goes with it, as call() sends it');
    assert.equal(a.n, 1);
    assert.equal(b.n, 1);
    assert.equal(c.data.n, 1);
    // Each reader its own copy: one changing what it was given does not change another's.
    a.account.name = 'changed';
    assert.equal((await session.firstCall()).account.name, 'a');
    assert.equal(asked.length, 1, 'read again from the page\'s first: still one request');
    // Every later reading (signing in again, after a save) is a new request.
    const later = await session.call('/ping');
    assert.equal(later.n, 2);
    assert.equal(asked.length, 2);
  } finally {
    globalThis.fetch = was;
  }
});

test('the first ping refused or not answered: each reader makes of it what it made of its own (#386)', async () => {
  const { apiAnswerOf, isFirstPing } = await import('./first-ping.mjs');
  const login = { wge: 1, ok: false, reason: 'unauthenticated', login: true };
  const enroll = { wge: 1, ok: false, reason: 'enroll', enroll: true, account: { name: 'a' } };
  const cases = [
    // [raw, call('/ping')'s, pingOf()'s, the navigation's]
    [{ status: 401, data: login }, login, login, login],
    [{ status: 403, data: enroll }, enroll, enroll, enroll],
    [{ status: 502, data: undefined }, { ok: false, reason: 'blocked', status: 502 }, 'server', null],
    [{ status: 404, data: undefined }, { ok: false, reason: 'blocked', status: 404 }, null, null],
    [{ status: 200, data: { message: 'a WAF page in JSON' } }, { ok: false, reason: 'blocked', status: 200 }, { message: 'a WAF page in JSON' }, null],
    [null, { ok: false, reason: 'network' }, null, null],
  ];
  for (const [raw, called, pinged, nav] of cases) {
    assert.deepEqual(session.callOfFirst(raw), called, JSON.stringify(raw));
    const p = session.pingOfFirst(raw);
    if (pinged === 'server') assert.equal(p.reason, 'server');
    else assert.deepEqual(p, pinged, JSON.stringify(raw));
    assert.deepEqual(apiAnswerOf(raw), nav, JSON.stringify(raw));
  }
  assert.equal(loginNeeded(session.callOfFirst(cases[0][0])), true);
  assert.equal(enrollNeeded(session.callOfFirst(cases[1][0])), true);
  // The root's ping read by the editions' pages (edition-page.mjs): the first one where it is the same address.
  assert.equal(isFirstPing('/api/ping', 'http://h/editor/theme.html'), true);
  assert.equal(isFirstPing('/api/ping', 'http://h/e/x/editor/theme.html'), false);
  assert.equal(isFirstPing('../api/ping', 'http://h/e/x/editor/theme.html'), true);
});
