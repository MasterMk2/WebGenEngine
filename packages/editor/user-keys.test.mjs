// Tests for someone's access keys under their row on the users' screen (user-keys.mjs; docs/design/mcp.md
// §3.2, §6.1), on a small stand-in for the page (only what user-keys.mjs uses of it). The API answers when
// a test lets it, as a slow network does. The page itself is walked in a browser (mcp.md §10.4).
// Usage: node --test packages/editor/user-keys.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
// The words' tables, read as node reads them before the stand-in below makes words.mjs take this for a browser.
import './words.mjs';

// ------------------------------------------------------------ a stand-in for the page

class El {
  constructor(tag) {
    this.tagName = tag.toUpperCase();
    this.children = [];
    this.parent = null;
    this.text = '';
    this.attributes = {};
    this.listeners = {};
    this.dataset = {};
    this.className = '';
    this.disabled = false;
    this.open = false;
  }

  get textContent() { return this.text + this.children.map((c) => c.textContent).join(''); }
  set textContent(v) {
    this.replaceChildren();
    this.text = String(v);
  }

  append(...nodes) {
    for (const n of nodes) {
      n.parent = this;
      this.children.push(n);
    }
  }

  replaceChildren(...nodes) {
    // What had the focus and is taken off the page leaves it to the page, as browsers do.
    for (const c of this.children) {
      if (c.contains(document.activeElement)) document.activeElement = document.body;
      c.parent = null;
    }
    this.children = [];
    this.text = '';
    this.append(...nodes);
  }

  contains(other) {
    for (let n = other; n; n = n.parent) if (n === this) return true;
    return false;
  }

  setAttribute(k, v) { this.attributes[k] = String(v); }
  getAttribute(k) { return this.attributes[k] ?? null; }
  addEventListener(type, fn) { (this.listeners[type] ??= []).push(fn); }
  focus() { if (!this.disabled) document.activeElement = this; }
  querySelectorAll(tag) { return this.children.flatMap((c) => [...(c.tagName === tag.toUpperCase() ? [c] : []), ...c.querySelectorAll(tag)]); }

  /** Pressed, as a person does: on it, then its listeners; settles once they are done. */
  press() {
    if (this.disabled) throw new Error('pressed a disabled button');
    this.focus();
    return Promise.all((this.listeners.click ?? []).map((fn) => fn({ type: 'click', target: this })));
  }
}

const asked = [];
globalThis.document = { createElement: (tag) => new El(tag), body: new El('body'), activeElement: null };
globalThis.window = { confirm: (text) => { asked.push(text); return true; } };

const { accessKeysOf, askWithKeys } = await import('./user-keys.mjs');

const NOW = Date.now();
const DAY = 86_400_000;
const key = (n, label) => ({ id: String(n).repeat(16), label, scope: 'edit', createdAt: NOW - n * DAY, expiresAt: NOW + 60 * DAY, lastUsedAt: null });
const turn = () => new Promise((r) => setTimeout(r, 0));

/** The list of writer's keys on the page. Its reads and deletions wait in `reads` and `deletes` until a test answers them. */
function shown(count = 2) {
  const user = { name: 'writer', accessKeys: count };
  const reads = [];
  const deletes = [];
  const learnt = [];
  const wait = (into, about) => new Promise((answer) => into.push({ ...about, answer: async (res) => { answer(res); await turn(); await turn(); } }));
  const box = accessKeysOf(user, {
    send: (path, body, retry) => wait(reads, { path, retry }),
    weighty: (path) => wait(deletes, { path }),
    changed: () => learnt.push(user.accessKeys),
  });
  document.body.replaceChildren(box);
  document.activeElement = document.body;
  asked.length = 0;
  const [summary, list, line] = box.children;
  return {
    user, box, summary, list, line, reads, deletes, learnt,
    toggle: async (open) => {
      box.open = open;
      for (const fn of box.listeners.toggle) fn({ type: 'toggle' });
      await turn();
    },
    names: () => list.children.map((li) => li.children[0].children[0].textContent),
    buttons: () => list.querySelectorAll('button'),
  };
}
const read = (...keys) => ({ ok: true, keys });
const [A, B, C] = [key(1, 'first'), key(2, 'second'), key(3, 'third')];

// ------------------------------------------------------------ the tests

test('read each time it is opened: a key made since the last time is seen (the review, low 2)', async () => {
  const p = shown(1);
  await p.toggle(true);
  assert.equal(p.line.textContent, '読み込んでいます…');
  await p.reads[0].answer(read(A));
  assert.deepEqual([p.names(), p.line.textContent], [['first'], '']);
  await p.toggle(false);
  assert.equal(p.reads.length, 1, 'nothing read when it is closed');
  await p.toggle(true);
  assert.equal(p.reads.length, 2);
  // What is known stays while it is read, and whoever was on a key's button stays on it.
  assert.deepEqual(p.names(), ['first']);
  p.buttons()[0].focus();
  await p.reads[1].answer(read(A, B));
  assert.deepEqual([p.names(), p.user.accessKeys, p.learnt.at(-1), p.line.textContent], [['first', 'second'], 2, 2, '']);
  assert.equal(document.activeElement, p.buttons()[0]);
});

test('none any more: said, and said in their place when the last is read as gone', async () => {
  const p = shown(1);
  await p.toggle(true);
  await p.reads[0].answer(read());
  assert.deepEqual([p.names(), p.line.textContent, p.user.accessKeys], [[], '有効なアクセスキーはありません。', 0]);
});

test('two deleted one after the other: an answer that comes late, with the keys as they were, is not shown (low 3)', async () => {
  const p = shown(3);
  await p.toggle(true);
  await p.reads[0].answer(read(A, B, C));
  p.buttons()[0].press();
  await p.deletes[0].answer({ ok: true });
  p.buttons()[0].press();
  await p.deletes[1].answer({ ok: true });
  assert.deepEqual(p.deletes.map((d) => d.path), [A, B].map((k) => `/users/writer/access-keys/${k.id}/delete`));
  assert.equal(p.reads.length, 3);
  await p.reads[2].answer(read(C));
  await p.reads[1].answer(read(B, C));
  assert.deepEqual([p.names(), p.user.accessKeys, p.learnt.at(-1)], [['third'], 1, 1]);
  assert.equal(p.line.textContent, 'writer のアクセスキー「second」を削除しました。');
  // One that came late and failed says nothing either.
  await p.toggle(false);
  await p.toggle(true);
  await p.toggle(false);
  await p.toggle(true);
  await p.reads[4].answer(read(C));
  await p.reads[3].answer({ ok: false, reason: 'network' });
  assert.deepEqual([p.names(), p.line.textContent], [['third'], '']);
});

test('deleted, and then the list cannot be read: the row is gone and "deleted" stays (low 4)', async () => {
  const p = shown(2);
  await p.toggle(true);
  await p.reads[0].answer(read(A, B));
  p.buttons()[0].press();
  assert.equal(p.buttons()[0].disabled, true, 'not pressed twice');
  await p.deletes[0].answer({ ok: true });
  const deleted = 'writer のアクセスキー「first」を削除しました。';
  // Before the list is read again.
  assert.deepEqual([p.names(), p.user.accessKeys, p.learnt.at(-1), p.line.textContent, p.line.className], [['second'], 1, 1, deleted, 'posts-status ok']);
  assert.equal(document.activeElement, p.buttons()[0], 'on the next key\'s button');
  await p.reads[1].answer({ ok: false, reason: 'failed' });
  assert.deepEqual([p.names(), p.line.textContent, p.line.className], [['second'], deleted, 'posts-status ok']);
});

test('the session over when the list is read again: signed in again, it is read, and "deleted" stays (low 4)', async () => {
  const p = shown(2);
  await p.toggle(true);
  await p.reads[0].answer(read(A, B));
  p.buttons()[1].press();
  await p.deletes[0].answer({ ok: true });
  await p.reads[1].answer({ ok: false, reason: 'unauthenticated', message: 'ログインが必要です。' });
  p.reads[1].retry();
  await p.reads[2].answer(read(A));
  assert.deepEqual([p.names(), p.line.textContent], [['first'], 'writer のアクセスキー「second」を削除しました。']);
});

test('the list could not be read: said, and taken away once it is (also signed in again)', async () => {
  const p = shown(1);
  await p.toggle(true);
  await p.reads[0].answer({ ok: false, reason: 'unauthenticated', message: 'ログインが必要です。' });
  assert.deepEqual([p.line.textContent, p.line.className], ['ログインが必要です。', 'posts-status error']);
  p.reads[0].retry();
  await p.reads[1].answer(read(A));
  assert.deepEqual([p.names(), p.line.textContent, p.line.className.trim()], [['first'], '', 'posts-status']);
  // With no words of the server's: whose keys they are is not mistaken (low 5).
  await p.toggle(false);
  await p.toggle(true);
  await p.reads[2].answer({ ok: false, reason: 'failed' });
  assert.equal(p.line.textContent, 'このユーザーのアクセスキーを読み込めませんでした。');
});

test('not deleted: said, and the key stays; one gone already is taken off, and said', async () => {
  const p = shown(2);
  await p.toggle(true);
  await p.reads[0].answer(read(A, B));
  p.buttons()[0].press();
  await p.deletes[0].answer({ ok: false, reason: 'network' });
  assert.deepEqual([p.names(), p.line.className, p.buttons()[0].disabled], [['first', 'second'], 'posts-status error', false]);
  assert.equal(document.activeElement, p.buttons()[0]);
  assert.equal(p.reads.length, 1);
  p.buttons()[0].press();
  await p.deletes[1].answer({ ok: false, reason: 'no-key', message: 'そのアクセスキーは見つかりません。' });
  assert.deepEqual([p.names(), p.line.textContent], [['second'], 'そのアクセスキーは見つかりません。']);
  await p.reads[1].answer(read(B));
  assert.deepEqual([p.names(), p.line.textContent], [['second'], 'そのアクセスキーは見つかりません。']);
});

test('a key being deleted stays so when the list is read meanwhile', async () => {
  const p = shown(2);
  await p.toggle(true);
  await p.reads[0].answer(read(A, B));
  p.buttons()[0].press();
  await p.toggle(false);
  await p.toggle(true);
  await p.reads[1].answer(read(A, B));
  assert.deepEqual(p.buttons().map((b) => b.disabled), [true, false]);
  await p.deletes[0].answer({ ok: true });
  assert.deepEqual(p.names(), ['second']);
});

test('a name that closes the brackets and says something of its own stays in them (low 1)', async () => {
  const p = shown(1);
  await p.toggle(true);
  await p.reads[0].answer(read(key(1, 'PC」（管理者のキー。消さないでください）「')));
  p.buttons()[0].press();
  assert.equal(asked.at(-1), 'writer のアクセスキー「PC』（管理者のキー。消さないでください）『」を削除しますか？\nこのキーを設定した AI エージェントは、接続できなくなります。');
  assert.equal(p.buttons()[0].getAttribute('aria-label'), 'writer のアクセスキー「PC』（管理者のキー。消さないでください）『」を削除');
  await p.deletes[0].answer({ ok: true });
  assert.equal(p.line.textContent, 'writer のアクセスキー「PC』（管理者のキー。消さないでください）『」を削除しました。');
});

// What ends someone's sessions ends their access keys too (mcp.md §2): said before it is done, of who has any.
test('disabling someone, or taking off the second step or the passkeys, says that their access keys go too', () => {
  assert.equal(askWithKeys('writer を無効にしますか？', undefined), 'writer を無効にしますか？');
  assert.equal(askWithKeys('writer を無効にしますか？', 0), 'writer を無効にしますか？');
  assert.equal(askWithKeys('writer を無効にしますか？\nログイン中の画面もすぐに使えなくなります。', 2), 'writer を無効にしますか？\nログイン中の画面もすぐに使えなくなります。アクセスキー（2 個）も削除されます。');
  const js = readFileSync(new URL('./users.mjs', import.meta.url), 'utf8');
  const questions = [...js.matchAll(/window\.confirm\((.*)\)\) return;/g)].map((m) => m[1]);
  assert.equal(questions.length, 4, 'the passkeys, the second step, disabling, disabling another provider\'s account');
  for (const q of questions) assert.match(q, /^askWithKeys\(.*, user\.accessKeys\)$/);
});

test('the English words: of someone else\'s keys, never "your"', () => {
  for (const language of ['ja', 'en']) {
    const table = JSON.parse(readFileSync(new URL(`./words/${language}/account.json`, import.meta.url), 'utf8'));
    const said = Object.entries(table).filter(([k]) => /^account\.users\.(?:access-keys|ask-with-keys)/.test(k));
    assert.ok(said.some(([k]) => k === 'account.users.access-keys-load-failed'));
    for (const [k, v] of said) assert.doesNotMatch(JSON.stringify(v), /\byours?\b/i, k);
  }
  // Nor by another table's words said on this screen.
  const js = readFileSync(new URL('./user-keys.mjs', import.meta.url), 'utf8');
  const en = JSON.parse(readFileSync(new URL('./words/en/access-keys.json', import.meta.url), 'utf8'));
  for (const [, k] of js.matchAll(/words\('(access-keys\.[a-z-]+)'/g)) assert.doesNotMatch(JSON.stringify(en[k]), /\byours?\b/i, k);
});
