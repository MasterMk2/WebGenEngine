// "AI からの確認待ち" on the home screen (docs/design/mcp.md §5.2, proposals.mjs), on a page of just
// enough elements: what is drawn, that nothing is sent before the press, and what the press sends.
// Usage: node --test packages/editor/proposals.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import './words.mjs';
import './session.mjs';

const source = (name) => JSON.parse(readFileSync(new URL(`../source/${name}`, import.meta.url), 'utf8'));
const defaults = source('theme.default.json');

class El {
  constructor(tag) {
    Object.assign(this, { tagName: tag.toUpperCase(), children: [], listeners: {}, parent: null, className: '', id: '', disabled: false, style: {}, attrs: {} });
  }
  get textContent() { return this.children.map((c) => (typeof c === 'string' ? c : c.textContent)).join(''); }
  set textContent(text) { this.children = text === '' ? [] : [text]; }
  setAttribute(name, value) { this.attrs[name] = String(value); }
  append(...nodes) {
    for (const n of nodes) {
      assert.ok(typeof n === 'string' || n instanceof El, `appended: ${n}`);
      if (n instanceof El) n.parent = this;
      this.children.push(n);
    }
  }
  replaceChildren(...nodes) {
    this.children = [];
    this.append(...nodes);
  }
  after(node) {
    node.parent = this.parent;
    this.parent.children.splice(this.parent.children.indexOf(this) + 1, 0, node);
  }
  addEventListener(type, fn) { (this.listeners[type] ??= []).push(fn); }
  click() { return this.disabled ? Promise.resolve() : Promise.all((this.listeners.click ?? []).map((fn) => fn())); }
  focus() { globalThis.document.activeElement = this; }
  *all() {
    for (const c of this.children) {
      if (!(c instanceof El)) continue;
      yield c;
      yield* c.all();
    }
  }
  matches(sel) { return sel.startsWith('.') ? this.className.split(' ').includes(sel.slice(1)) : this.tagName === sel.toUpperCase(); }
  querySelectorAll(sel) { return [...this.all()].filter((e) => e.matches(sel)); }
  querySelector(sel) { return this.querySelectorAll(sel)[0] ?? null; }
  closest(sel) {
    for (let e = this; e; e = e.parent) if (e.matches(sel)) return e;
    return null;
  }
}

const hash = 'a'.repeat(64);
const admin = { name: 'admin', role: 'admin', can: ['edit', 'publish', 'admin'] };
const values = { name: '合成の祭', nameEn: '', nameJa: '', langs: '', icon: '', image: '', pageType: '', blogTitle: '', verification: '', analytics: '', tagManager: '', timeZone: 'Asia/Tokyo' };
let copy = 0;

/** The home page opened by $account with $proposals waiting; $posted answers a write by its path (else ok). */
async function open(proposals, { account = admin, posted = {} } = {}) {
  const body = new El('body');
  const status = Object.assign(new El('p'), { id: 'status' });
  body.append(status);
  const asked = [];
  const sent = [];
  let waiting = proposals;
  globalThis.document = {
    body, activeElement: null, cookie: '', documentElement: { lang: 'ja' }, createElement: (tag) => new El(tag),
    getElementById: (id) => [...body.all()].find((e) => e.id === id) ?? null, querySelector: () => null,
  };
  globalThis.location = { pathname: '/editor/home.html', href: 'https://cms.example/editor/home.html' };
  const answer = (path, body_) => {
    if (path === '../source/schema.json') return source('schema.json');
    const way = path.replace('../api', '');
    if (body_ === undefined) {
      asked.push(way);
      return { wge: 1, ok: true, ...{ '/ping': { account, site: true }, '/agent-proposals': { proposals: waiting }, '/settings': { settings: values, fixed: [], kind: 'site', kinds: ['site'], published: true, hash }, '/theme': { theme: null, hash: null, default: defaults } }[way] };
    }
    sent.push([way, body_]);
    const m = /^\/agent-proposals\/(\d+)\/(?:done|dismiss)$/.exec(way);
    if (m) waiting = waiting.filter((p) => p.id !== Number(m[1]));
    return { wge: 1, ok: true, rewrote: 2, ...posted[way] };
  };
  globalThis.fetch = async (url, options = {}) => {
    const said = answer(url, options.body === undefined ? undefined : JSON.parse(options.body));
    return { ok: true, status: 200, json: async () => said };
  };
  copy += 1;
  // first-ping.mjs keeps the page's first answer: a new page, a new copy of the script and of it.
  const { firstPing } = await import('./first-ping.mjs');
  await firstPing();
  await import(`./proposals.mjs?copy=${copy}`);
  await settle();
  return { box: () => globalThis.document.getElementById('home-proposals'), asked, sent };
}
const settle = async () => { for (let i = 0; i < 30; i++) await new Promise((resolve) => setTimeout(resolve, 2)); };
const one = (id, kind, wanted, note = '') => ({ id, kind, wanted, note, key: 'Claude Code', at: 1_798_740_000_000, until: 1_799_940_000_000 });
const buttons = (li) => li.querySelectorAll('button');

test('none waiting: nothing drawn, nothing more read', async () => {
  const page = await open([]);
  assert.equal(page.box(), null);
  assert.deepEqual(page.asked.filter((p) => p !== '/ping'), ['/agent-proposals']);
});

test('each with its values now and after; nothing sent before a press', async () => {
  const page = await open([one(1, 'settings', { name: '合成の祭 2027' }, '<b>年</b>を入れる'), one(2, 'theme', { 'color.primary': '#123456' }), one(3, 'backup', {}), one(4, 'redirects-delete', { from: ['/2025/'] })]);
  const items = page.box().querySelectorAll('.proposal');
  assert.equal(items.length, 4);
  assert.deepEqual(items[0].querySelectorAll('td').map((td) => td.textContent), ['合成の祭', '合成の祭 2027']);
  assert.match(items[0].textContent, /エージェントの説明：<b>年<\/b>を入れる/, 'as text');
  assert.match(items[0].textContent, /アクセスキー「Claude Code」から/);
  assert.equal(items[1].querySelectorAll('.proposal-swatch').length, 2);
  assert.match(items[3].textContent, /\/2025\/.*元に戻せません/s);
  assert.deepEqual(items.map((li) => buttons(li).map((b) => b.textContent)), [['この内容で変更', '取り下げる'], ['この内容で変更', '取り下げる'], ['今すぐバックアップ', '取り下げる'], ['1 件の転送を削除', '取り下げる']]);
  assert.deepEqual(page.sent, []);
});

test('pressed: the settings\' own way, then done; the row goes, and it is said', async () => {
  const page = await open([one(1, 'settings', { name: '合成の祭 2027' }), one(3, 'backup', {})]);
  await buttons(page.box().querySelectorAll('.proposal')[0])[0].click();
  await settle();
  assert.deepEqual(page.sent.map(([way]) => way), ['/settings', '/agent-proposals/1/done']);
  assert.equal(page.sent[0][1].settings.name, '合成の祭 2027');
  assert.equal(page.sent[0][1].expectedHash, hash);
  assert.equal(page.box().querySelectorAll('.proposal').length, 1);
  assert.match(page.box().textContent, /変更し、公開中のページ 2 件に反映しました。/);
  assert.equal(globalThis.document.activeElement.id, 'proposals-title', 'the focus is not lost with the button');
});

test('refused (another changed it first): not done, asked again of the values now', async () => {
  const page = await open([one(1, 'settings', { name: 'x' })], { posted: { '/settings': { ok: false, reason: 'settings-changed' } } });
  await buttons(page.box().querySelector('.proposal'))[0].click();
  await settle();
  assert.deepEqual(page.sent.map(([way]) => way), ['/settings']);
  assert.match(page.box().querySelector('.proposal').textContent, /ほかの人が先に変更した/);
  assert.equal(buttons(page.box().querySelector('.proposal'))[0].disabled, false);
});

test('set aside: only that is sent', async () => {
  const page = await open([one(7, 'theme', { radius: '1rem' })]);
  await buttons(page.box().querySelector('.proposal'))[1].click();
  await settle();
  assert.deepEqual(page.sent, [['/agent-proposals/7/dismiss', {}]]);
  assert.match(page.box().textContent, /取り下げました。確認待ちの変更はありません。/);
});
