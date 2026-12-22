// Tests for the script of the installer's page (tools/installer.php) where its language is switched
// (docs/design/admin-english.md §37): the name to rename the file to stays (it comes from the first
// answer alone, installer.md §5), what was chosen stays, a server that does not answer leaves the whole
// page as it was, no step starts while the state is asked for, an answer in the language before is
// thrown away, the cookie is the editor's folder's alone. The page's own script is run, on a stand-in
// for the page made of its own HTML (only what the script reads of it) and a server of the test's own.
// The words themselves are test-installer-words.php's; here each is its key with its language before it.
// Usage: node --test packages/editor/installer-page.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../../tools/installer.php', import.meta.url), 'utf8').replaceAll('\r\n', '\n');
const html = source.slice(source.indexOf('\n<!doctype html>\n') + 1, source.indexOf('\nHTML;\n'));
const body = html.slice(html.indexOf('<body>') + 6, html.indexOf('<script type="application/json"'));
const script = html.slice(html.indexOf('>', html.indexOf('<script nonce=')) + 1, html.lastIndexOf('</script>'));

// ------------------------------------------------------------ a stand-in for the page

class El {
  constructor(page, tag) {
    Object.assign(this, { page, tagName: tag.toUpperCase(), attributes: {}, childNodes: [], parentElement: null, listeners: {}, hidden: false, disabled: false, on: false, value: '' });
    this.dataset = new Proxy({}, { get: (_, k) => this.attributes[dashed(k)], set: (_, k, v) => { this.attributes[dashed(k)] = String(v); return true; } });
    const names = () => (this.attributes.class ?? '').split(/\s+/).filter(Boolean);
    this.classList = { contains: (c) => names().includes(c), toggle: (c, on) => { this.attributes.class = [...names().filter((n) => n !== c), ...(on ? [c] : [])].join(' '); } };
  }
  get id() { return this.attributes.id ?? ''; }
  get checked() { return this.on; }
  // As a browser: one of a name's radio buttons at a time.
  set checked(value) {
    let top = this;
    while (top.parentElement) top = top.parentElement;
    if (value && this.type === 'radio') for (const el of top.all()) if (el.type === 'radio' && el.name === this.name) el.on = false;
    this.on = value;
  }
  get className() { return this.attributes.class ?? ''; }
  set className(value) { this.attributes.class = value; }
  get name() { return this.attributes.name; }
  set name(value) { this.attributes.name = value; }
  get type() { return this.attributes.type; }
  set type(value) { this.attributes.type = value; }
  get children() { return this.childNodes.filter((n) => n instanceof El); }
  get textContent() { return this.childNodes.map((n) => (n instanceof El ? n.textContent : n.data)).join(''); }
  set textContent(value) { this.replaceChildren(String(value)); }
  append(...nodes) {
    for (const one of nodes) {
      const node = typeof one === 'string' ? { data: one } : one;
      if (node instanceof El) { node.remove(); node.parentElement = this; }
      this.childNodes.push(node);
      // As a browser: a radio button put in chosen takes the choice from the others of its name.
      if (node instanceof El) for (const el of [node, ...node.all()]) if (el.on) el.checked = true;
    }
  }
  prepend(node) { node.remove(); node.parentElement = this; this.childNodes.unshift(node); }
  remove() { if (this.parentElement) this.parentElement.childNodes = this.parentElement.childNodes.filter((n) => n !== this); this.parentElement = null; }
  replaceChildren(...nodes) {
    for (const child of this.children) child.parentElement = null;
    this.childNodes = [];
    this.append(...nodes);
  }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  getAttribute(name) { return this.attributes[name] ?? null; }
  removeAttribute(name) { delete this.attributes[name]; }
  addEventListener(type, does) { (this.listeners[type] ??= []).push(does); }
  focus() { if (!this.disabled) this.page.activeElement = this; }
  // As a browser: a button that is disabled is not pressed.
  async fire(type) { if (!this.disabled) for (const does of this.listeners[type] ?? []) await does({ preventDefault() {}, button: 0 }); }
  * all() { for (const child of this.children) { yield child; yield* child.all(); } }
}
const dashed = (key) => `data-${key.replace(/[A-Z]/g, (c) => `-${c.toLowerCase()}`)}`;

function matches(el, one) {
  return [...one.matchAll(/^[a-z]+|\.[\w-]+|\[([\w-]+)(?:="([^"]*)")?\]|:checked/g)].every((m) => {
    if (m[0] === ':checked') return el.checked;
    if (m[0].startsWith('.')) return el.classList.contains(m[0].slice(1));
    if (m[1] !== undefined) return el.getAttribute(m[1]) !== null && (m[2] === undefined || el.getAttribute(m[1]) === m[2]);
    return el.tagName === m[0].toUpperCase();
  });
}

/** The page's HTML as elements: tags, their attributes and text (its own HTML closes every tag). */
function read(page, text) {
  const root = new El(page, 'body');
  let at = root;
  for (const m of text.matchAll(/<!--[\s\S]*?-->|<\/([a-z0-9]+)>|<([a-z0-9]+)((?:\s+[\w-]+(?:="[^"]*")?)*)\s*>|([^<]+)/g)) {
    if (m[1]) {
      assert.equal(at.tagName, m[1].toUpperCase(), 'the page closes its tags in order');
      at = at.parentElement;
    } else if (m[2]) {
      const el = new El(page, m[2]);
      for (const [, name, value] of m[3].matchAll(/([\w-]+)(?:="([^"]*)")?/g)) el.attributes[name] = value ?? '';
      el.hidden = 'hidden' in el.attributes;
      el.checked = 'checked' in el.attributes;
      el.value = el.attributes.value ?? '';
      at.append(el);
      if (!['input', 'br', 'img'].includes(m[2])) at = el;
    } else if (m[4]) at.childNodes.push({ data: m[4] });
  }
  assert.equal(at, root, 'the page closes every tag');
  return root;
}

const until = async (what, ready) => {
  for (let i = 0; i < 400; i++) {
    if (ready()) return;
    await new Promise((resolve) => setTimeout(resolve, 2));
  }
  assert.fail(`never: ${what}`);
};

/** The page opened: $server(body, lang) answers each request ({ … }, or null for no answer). */
async function open(server, { cookie = '', languages = ['ja'], proven = false, old = false } = {}) {
  const page = { cookie, cookies: [], asked: [] };
  const root = read(page, body);
  const html2 = new El(page, 'html');
  html2.append(root);
  const every = () => [...root.all()];
  const find = (selector) => {
    const parts = selector.split(/\s+/);
    return every().filter((el) => {
      if (!matches(el, parts.at(-1))) return false;
      let up = el.parentElement;
      for (const part of parts.slice(0, -1).reverse()) {
        while (up && !matches(up, part)) up = up.parentElement;
        if (!up) return false;
        up = up.parentElement;
      }
      return true;
    });
  };
  // Each word is its language and its key; what goes into it (its slots, a notice's two) after it.
  const keys = [...new Set([...html.matchAll(/\sdata-words(?:-parts|-aria-label)?="([^"]+)"/g), ...script.matchAll(/\bwords(?:Parts)?\('([^']+)'/g)].map((m) => m[1]))];
  const slots = (key) => (key === 'page.notice' ? ['title', 'fix'] : find(`[data-words-parts="${key}"]`).flatMap((el) => el.children.map((c) => c.dataset.wordsSlot))).map((s) => ` {${s}}`).join('');
  const table = new El(page, 'script');
  table.attributes.id = 'words';
  table.append(JSON.stringify(Object.fromEntries(keys.map((key) => [key, [`ja:${key}${slots(key)}`, `en:${key}${slots(key)}`]]))));
  root.append(table);
  const $ = (id) => every().find((el) => el.id === id) ?? null;
  const document = {
    documentElement: html2, title: '',
    getElementById: $, querySelector: (s) => find(s)[0] ?? null, querySelectorAll: find,
    createElement: (tag) => new El(page, tag), createTextNode: (data) => ({ data }),
    get activeElement() { return page.activeElement; },
    get cookie() { return page.cookie; },
    set cookie(value) { page.cookies.push(value); page.cookie = value.split(';')[0]; },
  };
  const location = { pathname: '/cms/wge-install.php', hostname: 'cms.example.com', protocol: 'https:', origin: 'https://cms.example.com', href: '' };
  const fetch = async (url, options = {}) => {
    if (options.method !== 'POST') return { ok: true, status: 200, text: async () => '' };
    const said = JSON.parse(options.body);
    page.asked.push({ ...said, lang: options.headers['X-WGE-Lang'] });
    const answer = await server(said, options.headers['X-WGE-Lang'], page.asked.length);
    if (answer === null) throw new TypeError('Failed to fetch');
    return { ok: true, status: 200, json: async () => answer };
  };
  class Image { set src(_) { setTimeout(() => this.onload?.(), 0); } }
  const context = vm.createContext({ document, location, fetch, Image, navigator: { languages, language: languages[0] }, setTimeout, clearTimeout, sessionStorage: { setItem() {}, removeItem() {} }, confirm: () => true, addEventListener() {}, console });
  if (old) vm.runInContext('delete Object.hasOwn;', context);
  vm.runInContext(script, context);
  await until('the page opened', () => !$(proven ? 's-site' : 's-ftp').hidden || $('status').classList.contains('error'));
  await until('the state was read', () => !$('site-go').disabled);
  const to = (lang) => find(`[data-lang="${lang}"]`)[0];
  return { ...page, page, $, find, to, document, every };
}

/** What a server says of a state, in $lang: its words have the language before them. */
const state = (lang, more = {}) => ({
  ok: true, cookie: true, proven: false, base: '/home/x', siteInFolder: false, siteDefault: 'a', sqlite: true, mysql: { ready: true, driver: true }, progress: { stage: 'site' },
  checks: [{ id: 'space', state: 'warn', title: `${lang}:space`, fix: `${lang}:fix` }], sites: [{ id: 'a', label: `${lang}:site a` }, { id: 'b', label: `${lang}:site b` }], ...more,
});

/** A server past the renaming, which keeps the place it is given as the installer does: from then on it is at its check. */
function server(more = {}) {
  let progress = { stage: 'site' };
  return (said, lang) => {
    if (more[said.do]) return more[said.do](lang);
    if (said.do === 'diagnose') return { ok: true, notices: [{ id: 'diag-time', state: 'warn', title: `${lang}:time`, fix: `${lang}:longer` }] };
    if (said.do === 'site') return { ok: true, progress: progress = { stage: 'check', probes: {}, site: 'x', siteUrl: said.siteUrl } };
    if (said.do === 'checked') return { ok: false, reason: 'site-image', message: `${lang}:not that folder's` };
    return state(lang, { proven: true, progress });
  };
}
const chosen = (p) => p.find('input[name="site"]').filter((i) => i.checked).map((i) => i.value);
const answered = (p, lang) => until('the check\'s answer', () => p.$('site-diagnosis').textContent.includes(`${lang}:`));

/**
 * The languages of all the page says ("ja:…", "en:…"), shown or not, but for the switch's own two names
 * and the two the install step writes each time before it shows them.
 */
const again = ['install-where', 'install-message'];
const spoken = (p) => [...new Set(p.every().filter((el) => el.id !== 'words' && !(p.$('s-install').hidden && again.includes(el.id))).flatMap((el) => [...el.childNodes.filter((n) => !(n instanceof El)).map((n) => n.data), el.getAttribute('aria-label') ?? '']).flatMap((t) => [...t.matchAll(/\b(ja|en):/g)].map((m) => m[1])))].sort();

// ------------------------------------------------------------ the tests

test('the language the page opens in: the cookie\'s, else the browser\'s first of the two, else English', async () => {
  for (const [options, lang] of [
    [{ cookie: 'wge_lang=en', languages: ['ja'] }, 'en'], [{ cookie: 'a=1; wge_lang=ja', languages: ['en-US'] }, 'ja'], [{ cookie: 'wge_lang=fr', languages: ['ja-JP'] }, 'ja'],
    [{ languages: ['fr', 'en-GB', 'ja'] }, 'en'], [{ languages: ['fr-FR'] }, 'en'], [{ languages: ['ja'], old: true }, 'ja'],
  ]) {
    const p = await open((said, asked) => state(asked, { name: 'wge-install-1.php' }), options);
    assert.equal(p.document.documentElement.lang, lang, JSON.stringify(options));
    assert.deepEqual(spoken(p), [lang], JSON.stringify(options));
    assert.ok(p.asked.every((one) => one.lang === lang), 'every request says it');
    assert.deepEqual([p.$('main').hidden, p.document.title, p.to(lang).getAttribute('aria-pressed'), p.to(lang === 'ja' ? 'en' : 'ja').getAttribute('aria-pressed')], [false, `${lang}:page.title`, 'true', 'false']);
    assert.deepEqual(p.page.cookies, [], 'nothing is kept until it is switched');
  }
});

test('switched before the renaming: the name to rename to stays, however many the server would give', async () => {
  let names = 0;
  const p = await open((said, lang) => state(lang, { name: `wge-install-${++names}.php` }));
  assert.equal(p.$('new-name').textContent, 'wge-install-1.php');
  await p.to('en').fire('click');
  assert.equal(p.$('new-name').textContent, 'wge-install-1.php', 'the first answer\'s name');
  assert.equal(p.asked.filter((one) => one.fresh).length, 1, 'a name is asked for once');
  assert.deepEqual([p.document.documentElement.lang, spoken(p), p.$('s-ftp').hidden], ['en', ['en'], false]);
  assert.deepEqual(p.page.cookies, ['wge_lang=en; path=/cms/; max-age=31536000; samesite=lax; secure'], 'kept as the editor keeps it, for its own folder');
  assert.ok(p.document.activeElement === p.to('en'), 'the focus is where it was');
  assert.deepEqual([p.document.title, p.to('en').getAttribute('aria-pressed'), p.to('ja').getAttribute('aria-pressed')], ['en:page.title', 'true', 'false']);
  await p.to('ja').fire('click');
  assert.deepEqual([p.$('new-name').textContent, spoken(p)], ['wge-install-1.php', ['ja']]);
});

test('switched at the site\'s place: what was chosen stays, and the server\'s words are asked for again', async () => {
  const p = await open(server(), { proven: true });
  await answered(p, 'ja');
  p.find('input[name="site"]').forEach((input) => { input.checked = input.value === 'other'; });
  p.$('site-path').value = 'typed/here';
  p.$('site-url').value = '';
  await p.$('site-form').fire('submit');
  assert.equal(p.$('site-error').textContent, 'ja:page.site.url-missing');
  p.$('site-url').value = 'https://example.com/';
  await p.to('en').fire('click');
  await answered(p, 'en');
  assert.deepEqual(spoken(p), ['en'], 'the page, the checks, the folders and the check\'s notices; what was missing before is not said any more');
  assert.deepEqual([p.$('s-site').hidden, chosen(p), p.$('site-path').value, p.$('site-path').hidden, p.$('site-url').value], [false, ['other'], 'typed/here', false, 'https://example.com/']);
});

test('no answer to the switch: the whole page stays in its language, with what it knew, and says so', async () => {
  let down = false;
  const up = server();
  const p = await open((said, lang) => (down ? null : up(said, lang)), { proven: true });
  await answered(p, 'ja');
  down = true;
  await p.to('en').fire('click');
  assert.deepEqual([p.document.documentElement.lang, spoken(p), p.page.cookies], ['ja', ['ja'], []], 'nothing in the other language, nothing kept');
  assert.equal(p.$('status').textContent, 'ja:page.offline');
  assert.deepEqual([p.to('en').disabled, p.$('site-go').disabled, p.$('restart').disabled], [false, false, false]);
  down = false;
  // The page goes on from the state it had: to a notice, and back to choose the place again.
  p.$('site-url').value = 'https://example.com/';
  await p.$('site-form').fire('submit');
  await until('the notice', () => !p.$('install-problem').hidden);
  assert.equal(p.$('lang').hidden, true, 'no switch once the steps go');
  await p.$('install-resite').fire('click');
  assert.deepEqual([p.$('s-site').hidden, p.$('lang').hidden, p.find('input[name="site"]').length], [false, false, 3]);
});

test('switched where the place is chosen again: still there, though the server is past it, and no step goes', async () => {
  const p = await open(server(), { proven: true });
  await answered(p, 'ja');
  p.$('site-url').value = 'https://example.com/';
  await p.$('site-form').fire('submit');
  await until('the notice', () => !p.$('install-problem').hidden);
  await p.$('install-resite').fire('click');
  const before = p.asked.length;
  await p.to('en').fire('click');
  await answered(p, 'en');
  assert.deepEqual([p.$('s-site').hidden, p.$('s-install').hidden, spoken(p)], [false, true, ['en']]);
  assert.deepEqual(p.asked.slice(before).map((one) => one.do), ['state', 'diagnose']);
});

test('a switch the server refuses, or whose cookie is gone: never two languages in sight', async () => {
  let answer = null;
  const p = await open(server({ state: (lang) => (answer ?? state)(lang, { proven: true }) }), { proven: true });
  await answered(p, 'ja');
  answer = (lang) => ({ ok: false, reason: 'request', message: `${lang}:refused` });
  await p.to('en').fire('click');
  assert.deepEqual([p.$('status').textContent, spoken(p), p.$('s-site').hidden], ['ja:page.check.failed', ['ja'], false]);
  answer = (lang) => state(lang, { cookie: false });
  await p.to('en').fire('click');
  assert.deepEqual([p.$('status').textContent, p.find('section').every((s) => s.hidden), p.$('restart-wrap').hidden], ['en:page.cookies', true, true], 'only the way on is in sight');
});

test('a page whose first answers failed is switched all the same: what failed is said in the language asked for', async () => {
  for (const [said, answer] of [['page.offline', null], ['refused', 'refused']]) {
    const p = await open((_, lang) => (answer === null ? null : { ok: false, reason: 'request', message: `${lang}:${answer}` }));
    assert.deepEqual([p.$('status').textContent, spoken(p)], [`ja:${said}`, ['ja']]);
    await p.to('en').fire('click');
    assert.deepEqual([p.$('status').textContent, spoken(p), p.document.documentElement.lang, p.page.cookies.length], [`en:${said}`, ['en'], 'en', 1]);
  }
});

test('while the switch waits for its answer, no step starts and nothing is started over', async () => {
  let answer;
  let hold = false;
  const p = await open((said, lang) => (said.do === 'diagnose' ? { ok: true, notices: [] } : hold ? new Promise((resolve) => { answer = () => resolve(state(lang, { proven: true })); }) : state(lang, { proven: true })), { proven: true });
  await until('the check\'s answer', () => p.$('site-diagnosing').hidden);
  p.$('site-url').value = 'https://example.com/';
  hold = true;
  const before = p.asked.length;
  const switched = p.to('en').fire('click');
  await until('the state asked for', () => p.asked.length > before);
  assert.deepEqual([p.$('site-go').disabled, p.$('restart').disabled, p.to('ja').disabled], [true, true, true]);
  // The form sent all the same (a key, a script): nothing goes.
  await p.$('site-form').fire('submit');
  await p.$('restart').listeners.click[0]();
  assert.deepEqual(p.asked.slice(before).map((one) => one.do), ['state']);
  answer();
  await switched;
  assert.deepEqual([p.$('s-site').hidden, p.$('s-install').hidden, p.$('site-go').disabled, spoken(p)], [false, true, false, ['en']]);
});

test('an answer of the server\'s check in the language before is thrown away', async () => {
  const waiting = {};
  const p = await open((said, lang) => (said.do === 'diagnose' ? new Promise((resolve) => { waiting[lang] = () => resolve({ ok: true, notices: [{ id: 'diag-time', state: 'warn', title: `${lang}:time`, fix: `${lang}:longer` }] }); }) : state(lang, { proven: true })), { proven: true });
  await until('the check asked for', () => waiting.ja);
  await p.to('en').fire('click');
  await until('the check asked for again', () => waiting.en);
  waiting.ja();
  await new Promise((resolve) => setTimeout(resolve, 20));
  assert.deepEqual([p.$('site-diagnosis').hidden, p.$('site-diagnosing').hidden], [true, false], 'still waiting for the answer in English');
  waiting.en();
  await until('the check\'s answer', () => !p.$('site-diagnosis').hidden);
  assert.deepEqual(spoken(p), ['en']);
});
