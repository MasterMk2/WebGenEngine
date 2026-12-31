// Tests for words.mjs and the tables of words (docs/design/admin-english.md §10): both languages have
// the same keys, each in the file of its first segment, with the same {name}s; every key the code
// names is in them, written whole (never composed), and every key in them is named; the files moved
// to the tables have no Japanese left in their strings (the others are only counted); a page's
// Japanese is where a key names it, as the Japanese table has it. Then the functions: a word filled
// once, its form for a number, the Japanese one where English lacks it, the parts for elements to go
// between, and the language, never a path. The server's side of the same tables: test-words.php. The table
// of packages/source (what a source breaks) is one for its JS and its PHP, which name the same keys (§36).
// Usage: node --test packages/editor/words.test.mjs

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { cookieLang, fromBrowser, langOf, LANGS, words, wordsLang, wordsParts } from './words.mjs';

const editorDir = fileURLToPath(new URL('./', import.meta.url));
const serverDir = fileURLToPath(new URL('../server/', import.meta.url));
const sourceDir = fileURLToPath(new URL('../source/', import.meta.url));
const JA = /[぀-ヿ㐀-鿿！-｠]/;
const KEY = /^[a-z0-9-]+(?:\.[a-z0-9-]+){1,3}$/;
const PLACE = /\{([A-Za-z][A-Za-z0-9]*)\}/g;
// A string that ends as a file's name does is a file, not a key ('account.html').
const FILE = /\.(?:html|mjs|js|json|css|php|txt|svg|png|jpg|xml|zip|md|sqlite)$/;

const listed = (dir, keep) => readdirSync(dir).filter(keep).sort();

// Each side: its tables, a group they have, and the code that names their keys.
const SIDES = {
  editor: { tables: join(editorDir, 'words'), has: 'common.json', dir: editorDir, code: listed(editorDir, (f) => (f.endsWith('.mjs') && !f.endsWith('.test.mjs')) || f.endsWith('.html') || f === 'words-boot.js') },
  server: { tables: join(serverDir, 'words'), has: 'auth.json', dir: serverDir, code: listed(serverDir, (f) => f.endsWith('.php') && !f.startsWith('test-')) },
  source: { tables: join(sourceDir, 'words'), has: 'source-errors.json', dir: sourceDir, code: ['js', 'php'].flatMap((of) => listed(join(sourceDir, of), (f) => /\.(?:mjs|php)$/.test(f) && !f.startsWith('run-fixtures.')).map((f) => `${of}/${f}`)) },
};

/**
 * The files moved to the tables (§10 6): no Japanese in their strings, nor in their pages' text but
 * where a key names it. A part of a page not moved yet is named by its element's id (the account
 * page's e-mail notices: stage 3, §9).
 */
const MOVED = {
  editor: [
    'access-keys-core.mjs', 'access-keys.mjs', 'account-mail-core.mjs', 'account-mail.mjs', 'account.html', 'account.mjs', 'admin-nav.mjs',
    'acf-core.mjs', 'acf-import-core.mjs', 'acf-import.mjs', 'cf7-core.mjs', 'cf7-import-core.mjs', 'cf7-import.mjs',
    'classic-handoff-core.mjs', 'classic-import-core.mjs', 'classic-import.mjs', 'classic-theme-core.mjs', 'classic-work-core.mjs', 'classic-worker.mjs',
    'align-core.mjs', 'data-core.mjs', 'data.html', 'data.mjs', 'design-core.mjs', 'design.html', 'design.mjs', 'edition-menu.mjs', 'editor.mjs',
    'edition-core.mjs', 'edition-page.mjs', 'editions-core.mjs', 'editions.html', 'editions.mjs',
    'entries.mjs', 'external-core.mjs', 'external.mjs', 'featured-core.mjs', 'featured-panel.mjs',
    'forms-core.mjs', 'home-core.mjs', 'home.html', 'home.mjs', 'http-store.mjs', 'import-core.mjs', 'import.html', 'import.mjs', 'index.html',
    'inquiries-core.mjs', 'inquiries.html', 'inquiries.mjs', 'insert-core.mjs', 'insert-menu.mjs',
    'keys-core.mjs', 'layout-core.mjs', 'link-core.mjs', 'list-shared.mjs', 'lists-core.mjs', 'login.html', 'login.mjs',
    'media-library-core.mjs', 'media-library.mjs', 'media-page.mjs', 'media.html', 'nav-core.mjs',
    'operations-core.mjs', 'operations-ui.mjs', 'operations.html', 'operations.mjs',
    'pages.html', 'pages.mjs', 'palette-core.mjs', 'parts-core.mjs', 'parts-ui.mjs', 'parts.html', 'parts.mjs', 'passkey.mjs', 'placeholders-core.mjs',
    'plugin-host-core.mjs', 'plugin-host.mjs', 'plugin-ui-page.mjs', 'plugin-ui.html', 'posts.html',
    'posts.mjs', 'presence-core.mjs', 'presence.mjs', 'reauth.mjs', 'redirects-core.mjs',
    'redirects.html', 'redirects.mjs', 'review-core.mjs', 'review.mjs', 'rules-core.mjs',
    'rules.html', 'rules.mjs', 'security-core.mjs', 'security-ui.mjs', 'security.html',
    'security.mjs', 'seo-core.mjs', 'session.mjs', 'settings-core.mjs', 'settings.html',
    'settings.mjs', 'setup.html', 'setup.mjs', 'slots.mjs', 'source-core.mjs', 'source.html',
    'source.mjs', 'terms-core.mjs', 'terms-panel.mjs', 'terms.html', 'terms.mjs', 'theme-core.mjs',
    'theme-palette.mjs', 'theme.html', 'theme.mjs', 'types-core.mjs', 'types.html', 'types.mjs',
    'updates-core.mjs', 'updates-ui.mjs',
    'user-keys.mjs', 'users.html', 'users.mjs', 'words-boot.js', 'words.mjs',
    'find-core.mjs', 'find-open.mjs', 'plugin-export-core.mjs', 'plugin-export.mjs', 'plugins-core.mjs', 'plugins.html', 'plugins.mjs',
    'publish-batch-core.mjs', 'publish-batch.mjs', 'starter.mjs', 'first-ping.mjs', 'home-inbox-core.mjs', 'home-inbox.mjs', 'proposals-core.mjs', 'proposals.mjs',
    'preview-share-core.mjs', 'preview-share.mjs', 'year-check-core.mjs', 'year-check.mjs',
    'theme-import.mjs', 'theme-parts-core.mjs', 'theme-parts.mjs', 'wp-export-core.mjs', 'wp-global-styles-core.mjs', 'wp-theme-core.mjs',
  ],
  // One a line, by stage 5's parts (admin-english.md §30).
  server: [
    'Accounts.php',
    'PluginAdopt.php',
    'PluginFiles.php',
    'PluginUi.php',
    'Backups.php',
    'Cron.php',
    'Design.php',
    'FormRules.php',
    'Schedules.php',
    'Security.php',
    'SiteAdmin.php',
    'SiteFiles.php',
    'Updates.php',
    'EditionAdmin.php',
    'EditionCopy.php',
    'EditionRename.php',
    'EditionSwitch.php',
    'EditionVisibility.php',
    'Editions.php',
    'FormNotices.php',
    'MailWords.php',
    'Notices.php',
    'Passkeys.php',
    'Words.php',
    'standalone-entry.php',
    'trusted-front.php',
    'Wxr.php',
  ],
  // All of its code, but the runners of the fixtures (their own cases are Japanese), admin-english.md §36.
  source: [
    'js/displays.mjs', 'js/fonts.mjs', 'js/messages.mjs', 'js/parts.mjs', 'js/render.mjs', 'js/sanitize-html.mjs', 'js/source-format.mjs', 'js/templates.mjs',
    'php/Displays.php', 'php/Fonts.php', 'php/HtmlSanitizer.php', 'php/Messages.php', 'php/Parts.php', 'php/Renderer.php', 'php/SourceFormat.php', 'php/Templates.php',
  ],
};
const NOT_YET = {};

function tablesOf(root) {
  const out = {};
  for (const lang of listed(root, () => true)) {
    out[lang] = {};
    for (const file of listed(join(root, lang), (f) => f.endsWith('.json'))) out[lang][file] = JSON.parse(readFileSync(join(root, lang, file), 'utf8'));
  }
  return out;
}
const flat = (files) => Object.assign({}, ...Object.values(files));
const placesOf = (text) => [...new Set([...String(text).matchAll(PLACE)].map((m) => m[1]))].sort();

// ------------------------------------------------------------ reading code

/** The strings of a JS or PHP file, its comments left out (regular expressions passed over as such). */
function stringsOf(source, php = false) {
  const out = [];
  let i = 0;
  let last = '';
  while (i < source.length) {
    const c = source[i];
    const two = source.slice(i, i + 2);
    if (two === '//' || (php && c === '#' && source[i + 1] !== '[')) {
      i = source.indexOf('\n', i);
      if (i < 0) break;
      continue;
    }
    if (two === '/*') {
      i = source.indexOf('*/', i + 2) + 2;
      if (i < 2) break;
      continue;
    }
    if (c === "'" || c === '"' || (c === '`' && !php)) {
      let j = i + 1;
      while (j < source.length && source[j] !== c) j += source[j] === '\\' ? 2 : 1;
      out.push(source.slice(i + 1, j));
      i = j + 1;
      last = c;
      continue;
    }
    if (!php && c === '/' && (last === '' || '(,=:[!&|?{};+-*%<>~^'.includes(last))) {
      // A regular expression: to its end, its classes and escapes passed over.
      let j = i + 1;
      let inClass = false;
      while (j < source.length && (inClass || source[j] !== '/') && source[j] !== '\n') {
        if (source[j] === '\\') j++;
        else if (source[j] === '[') inClass = true;
        else if (source[j] === ']') inClass = false;
        j++;
      }
      i = j + 1;
      last = '/';
      continue;
    }
    if (!/\s/.test(c)) last = c;
    i++;
  }
  return out;
}

/** The keys a file names: its strings that are keys of the side's groups, and its pages' data-words. */
function keysNamed(file, source, groups) {
  const named = new Set();
  const strings = file.endsWith('.html') ? [] : stringsOf(source, file.endsWith('.php'));
  for (const s of strings) {
    if (KEY.test(s) && groups.has(s.split('.')[0]) && !FILE.test(s)) named.add(s);
  }
  if (!file.endsWith('.html')) return named;
  for (const m of source.replace(/<!--[\s\S]*?-->/g, '').matchAll(/\sdata-words(?:-[a-z-]+)?="([^"]*)"/g)) {
    if (!/^\sdata-words-(?:slot|groups)=/.test(m[0])) named.add(m[1]);
  }
  return named;
}

/**
 * Keys put together from pieces (§2.2): a template, or a string joined to something, given as the key.
 * A key taken from a table of keys written whole (words(KEYS[x])) is not: those keys are strings above.
 */
function composed(file, source) {
  const found = [];
  for (const m of source.matchAll(/\b(?:words|wordsParts|said)\(\s*(`[^`]*`|'[^']*'\s*\+|[A-Za-z_$][\w$.[\]]*\s*\+)/g)) found.push(m[0]);
  if (file.endsWith('.php')) {
    for (const m of source.matchAll(/(?:->(?:t|html)|::(?:say|keep|said))\(\s*('[^']*'\s*\.|"[^"]*\$[^"]*"|\$[\w>-]+\s*\.)/g)) found.push(m[0]);
  }
  return found;
}

// ------------------------------------------------------------ the tables

for (const [side, { tables: root, has }] of Object.entries(SIDES)) {
  test(`${side}: the tables are there in both languages, the same files and keys, each key in the file of its first segment`, () => {
    const t = tablesOf(root);
    assert.deepEqual(Object.keys(t), ['en', 'ja'], 'one folder for each language WGE has');
    assert.deepEqual(Object.keys(t.en), Object.keys(t.ja), 'the same files');
    assert.ok(Object.keys(t.ja).includes(has));
    for (const file of Object.keys(t.ja)) {
      assert.deepEqual(Object.keys(t.en[file]).sort(), Object.keys(t.ja[file]).sort(), `${file}: the same keys in both`);
      for (const key of Object.keys(t.ja[file])) {
        assert.match(key, KEY, `${file}: ${key} is a key's form`);
        assert.equal(`${key.split('.')[0]}.json`, file, `${key} is in the file of its first segment`);
        assert.equal(typeof t.ja[file][key], 'string', `${key}: Japanese has one form`);
        // A separator may be nothing (「a」「b」).
        assert.ok(t.ja[file][key] !== '' || key.endsWith('separator'), `${key}: not empty`);
      }
    }
  });

  test(`${side}: the same {name}s in both languages; English's forms for a number have one and other`, () => {
    const t = tablesOf(root);
    const ja = flat(t.ja);
    const en = flat(t.en);
    const marks = [];
    for (const [key, value] of Object.entries(en)) {
      if (typeof value === 'string') {
        assert.ok(value !== '' || key.endsWith('separator'), `${key}: not empty`);
        assert.deepEqual(placesOf(value), placesOf(ja[key]), `${key}: the same {name}s`);
      } else {
        assert.ok(value !== null && !Array.isArray(value), `${key}: a string, or { one, other }`);
        assert.deepEqual(Object.keys(value).sort(), ['one', 'other'], `${key}: a form for one, one for the others`);
        assert.ok(typeof value.one === 'string' && typeof value.other === 'string', `${key}: each form is text`);
        assert.ok(placesOf(ja[key]).includes('count'), `${key}: its number is {count}`);
        assert.deepEqual(placesOf(value.other), placesOf(ja[key]), `${key}: other has the same {name}s`);
        assert.ok(placesOf(value.one).every((p) => placesOf(ja[key]).includes(p)), `${key}: one has no {name} of its own`);
      }
      for (const text of typeof value === 'string' ? [value, ja[key]] : [value.one, value.other, ja[key]]) {
        if (/[<>]/.test(text)) marks.push(key);
        assert.ok(!JA.test(text) || text === ja[key] || /^(?:日本語)$/.test(text), `${key}: no Japanese in English: ${text}`);
        // One apostrophe in English (wording-en.md §1): "the site’s", never the typewriter's.
        if (text !== ja[key]) assert.ok(!/[A-Za-z]'[a-z]|s' /.test(text), `${key}: the apostrophe is ’: ${text}`);
      }
    }
    // Words are text, never HTML: a < or > is said (not refused: a part's name such as <Section>, §3.3).
    if (marks.length > 0) console.log(`${side}: words with < or >: ${[...new Set(marks)].join(', ')}`);
  });
}

test('server: a refusal\'s words end a sentence in each language (the screens put theirs after them)', () => {
  const t = tablesOf(SIDES.server.tables);
  // A button's words (…-label) are not a sentence. (The sign-in's group, whose words are all refusals.)
  const sentences = (table) => Object.entries(table['auth.json']).filter(([key]) => !key.endsWith('-label'));
  for (const [key, value] of sentences(t.ja)) assert.ok(value.endsWith('。'), `${key} ends with 「。」`);
  for (const [key, value] of sentences(t.en)) assert.ok(/[.]$/.test(value), `${key} ends with "."`);
  // The other groups have words a screen ends itself ("{problem}. {fix}"): ended in both languages, or in neither.
  for (const { ja, en } of [t, tablesOf(SIDES.source.tables)].map((of) => ({ ja: flat(of.ja), en: flat(of.en) }))) {
    for (const [key, value] of Object.entries(ja)) {
      for (const form of typeof en[key] === 'string' ? [en[key]] : Object.values(en[key])) {
        assert.equal(form.endsWith('.'), value.endsWith('。'), `${key}: ended in both languages, or in neither: ${form.slice(-40)}`);
      }
    }
  }
});

test('source: its JS and its PHP name the same keys, but for what only PHP can meet; no group of its own is another side\'s', () => {
  const groups = new Set(['source-errors']);
  const named = (of) => new Set(SIDES.source.code.filter((f) => f.startsWith(of)).flatMap((f) => [...keysNamed(f, readFileSync(join(sourceDir, f), 'utf8'), groups)]));
  const [js, php] = [named('js/'), named('php/')];
  assert.ok(js.size > 100, `${js.size} keys`);
  assert.deepEqual([...js].filter((k) => !php.has(k)), [], 'in JS alone');
  // Bytes that are no UTF-8 (a JS string has none), and a list for a component's attributes (PHP's array).
  assert.deepEqual([...php].filter((k) => !js.has(k)).sort(), ['source-errors.edit.props', 'source-errors.encoding'], 'in PHP alone');
  // An attribute refused is said from its name on, for the editor to put the field's name there (describeError).
  const en = flat(tablesOf(SIDES.source.tables).en);
  for (const [key, value] of Object.entries(en).filter(([k]) => k.startsWith('source-errors.value.') && placesOf(en[k]).includes('name'))) assert.match(value, /^\{name\} /, `${key}: ${value}`);
  for (const other of [SIDES.editor, SIDES.server]) assert.ok(!Object.keys(tablesOf(other.tables).ja).includes('source-errors.json'), other.dir);
});

// ------------------------------------------------------------ the code's keys

for (const [side, { tables: root, dir, code }] of Object.entries(SIDES)) {
  test(`${side}: every key the code names is in both tables, written whole; every key of the tables is named`, () => {
    const t = tablesOf(root);
    const ja = flat(t.ja);
    const en = flat(t.en);
    const groups = new Set(Object.keys(t.ja).map((f) => f.replace(/\.json$/, '')));
    const named = new Set();
    const pieces = [];
    for (const file of code) {
      const source = readFileSync(join(dir, file), 'utf8');
      for (const key of keysNamed(file, source, groups)) {
        named.add(key);
        assert.ok(Object.hasOwn(ja, key), `${file}: ${key} is in the Japanese table`);
        assert.ok(Object.hasOwn(en, key), `${file}: ${key} is in the English table`);
      }
      pieces.push(...composed(file, source).map((p) => `${file}: ${p}`));
    }
    assert.deepEqual(pieces, [], 'no key is put together from pieces (§2.2)');
    assert.deepEqual(Object.keys(ja).filter((k) => !named.has(k)), [], 'every key of the tables is named by the code');
  });
}

test('the files moved to the tables have no Japanese in their strings; the others are counted', () => {
  const left = [];
  const counts = [];
  for (const [side, { dir, code }] of Object.entries(SIDES)) {
    for (const file of code.filter((f) => !f.endsWith('.html'))) {
      const strings = stringsOf(readFileSync(join(dir, file), 'utf8'), file.endsWith('.php')).filter((s) => JA.test(s));
      if (MOVED[side].includes(file)) left.push(...strings.map((s) => `${file}: ${s.slice(0, 60)}`));
      else if (strings.length > 0) counts.push([file, strings.length]);
    }
  }
  assert.deepEqual(left, [], 'moved files keep their words in the tables only');
  // Not moved yet: only counted, to see the work go down (§10 6).
  console.log(`not moved yet: ${counts.reduce((n, [, c]) => n + c, 0)} strings in ${counts.length} files`);
});

// ------------------------------------------------------------ the pages

const VOID = new Set(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr']);
const ATTRS = ['title', 'placeholder', 'aria-label', 'alt', 'content'];
const decode = (text) => text.replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&nbsp;/g, ' ');
const squeeze = (text) => text.replace(/\s+/g, ' ').trim();

/** A page as elements: tag, attributes, children (elements and strings), its comments and scripts left out. */
function parse(html) {
  const root = { tag: '#root', attrs: {}, children: [] };
  const stack = [root];
  const clean = html.replace(/<!--[\s\S]*?-->/g, '').replace(/<script\b[^>]*>[\s\S]*?<\/script>/g, '').replace(/<!doctype[^>]*>/i, '');
  for (const m of clean.matchAll(/<(\/?)([a-zA-Z][a-zA-Z0-9-]*)((?:\s+[^\s=>]+(?:="[^"]*")?)*)\s*(\/?)>|([^<]+)/g)) {
    const top = stack[stack.length - 1];
    if (m[5] !== undefined) {
      top.children.push(decode(m[5]));
      continue;
    }
    const tag = m[2].toLowerCase();
    if (m[1] === '/') {
      const at = stack.map((e) => e.tag).lastIndexOf(tag);
      if (at > 0) stack.length = at;
      continue;
    }
    const attrs = Object.fromEntries([...m[3].matchAll(/([^\s=>]+)(?:="([^"]*)")?/g)].map((a) => [a[1], decode(a[2] ?? '')]));
    const el = { tag, attrs, children: [] };
    top.children.push(el);
    if (!VOID.has(tag) && m[4] !== '/') stack.push(el);
  }
  return root;
}

/** Where a page's Japanese is not named by a key, or not as the Japanese table has it. */
function pageProblems(file, html, ja) {
  const problems = [];
  const skip = new Set(NOT_YET[file] ?? []);
  const textOf = (el) => el.children.map((c) => (typeof c === 'string' ? c : `{${c.attrs['data-words-slot'] ?? '?'}}`)).join('');
  const walk = (el) => {
    if (skip.has(el.attrs.id)) return;
    for (const name of ATTRS) {
      const value = el.attrs[name];
      if (value === undefined || !JA.test(value)) continue;
      const key = el.attrs[`data-words-${name}`];
      if (key === undefined) problems.push(`${file}: <${el.tag}> ${name}="${value}" has no data-words-${name}`);
      else if (ja[key] !== value) problems.push(`${file}: ${name}="${value}" is not ${key} as the table has it (${ja[key]})`);
    }
    const key = el.attrs['data-words'];
    const parts = el.attrs['data-words-parts'];
    if (key !== undefined) {
      const elements = el.children.filter((c) => typeof c !== 'string');
      if (elements.length > 0) problems.push(`${file}: <${el.tag} data-words="${key}"> holds elements (its text is replaced whole)`);
      if (squeeze(textOf(el)) !== squeeze(ja[key] ?? '')) problems.push(`${file}: "${squeeze(textOf(el))}" is not ${key} as the table has it (${ja[key]})`);
    } else if (parts !== undefined) {
      const slots = el.children.filter((c) => typeof c !== 'string');
      if (slots.some((c) => c.attrs['data-words-slot'] === undefined)) problems.push(`${file}: <${el.tag} data-words-parts="${parts}"> holds an element without data-words-slot`);
      if (squeeze(textOf(el)) !== squeeze(ja[parts] ?? '')) problems.push(`${file}: "${squeeze(textOf(el))}" is not ${parts} as the table has it (${ja[parts]})`);
    } else {
      for (const c of el.children) if (typeof c === 'string' && JA.test(c)) problems.push(`${file}: <${el.tag}${el.attrs.id ? ` id="${el.attrs.id}"` : ''}> "${squeeze(c).slice(0, 50)}" has no key`);
    }
    for (const c of el.children) if (typeof c !== 'string') walk(c);
  };
  walk(parse(html));
  return problems;
}

test('the moved pages: their Japanese is where a key names it, as the Japanese table has it', () => {
  const ja = flat(tablesOf(SIDES.editor.tables).ja);
  const problems = [];
  for (const file of MOVED.editor.filter((f) => f.endsWith('.html'))) {
    const html = readFileSync(join(editorDir, file), 'utf8');
    problems.push(...pageProblems(file, html, ja));
    assert.match(html, /<script src="words-boot\.js"><\/script>/, `${file} loads words-boot.js in its head`);
    assert.match(html, /<html lang="ja" data-words-groups="[a-z0-9 -]+">/, `${file} names its groups`);
  }
  assert.deepEqual(problems, []);
});

test('the page check finds what it is for', () => {
  const ja = { 'x.a': 'あ', 'x.b': '{link}を開く' };
  assert.deepEqual(pageProblems('t.html', '<p data-words="x.a">あ</p><p data-words-parts="x.b"><a data-words-slot="link" data-words="x.a">あ</a>を開く</p><b title="あ" data-words-title="x.a"></b>', ja), []);
  assert.equal(pageProblems('t.html', '<p>あ</p>', ja).length, 1, 'Japanese with no key');
  assert.equal(pageProblems('t.html', '<p data-words="x.a">い</p>', ja).length, 1, 'not as the table has it');
  assert.equal(pageProblems('t.html', '<p data-words="x.a">あ<b>い</b></p>', ja).length, 3, 'an element inside a word replaced whole (its text, and the element\'s own)');
  assert.equal(pageProblems('t.html', '<b title="あ"></b>', ja).length, 1, 'an attribute with no key');
  assert.equal(pageProblems('t.html', '<p data-words-parts="x.b"><a>あ</a>を開く</p>', ja).length, 3, 'a part without its slot (its text, and the element\'s own)');
});

test('the key checks find what they are for', () => {
  const groups = new Set(['nav', 'auth']);
  assert.deepEqual([...keysNamed('a.mjs', "words('nav.item.home'); x('nav.typo'); y('account.html'); z('nav.css'); // 'nav.in-comment'", groups)], ['nav.item.home', 'nav.typo']);
  assert.deepEqual([...keysNamed('a.php', "\$w->t('auth.x'); # 'auth.in-comment'\n'auth.y'", groups)], ['auth.x', 'auth.y']);
  assert.deepEqual([...keysNamed('a.html', '<p data-words="nav.a" data-words-slot="link" data-words-title="nav.b"></p><!-- data-words="nav.c" -->', groups)], ['nav.a', 'nav.b']);
  assert.equal(composed('a.mjs', 'words(`nav.${x}`)').length, 1);
  assert.equal(composed('a.mjs', "words('nav.' + x)").length, 1);
  assert.equal(composed('a.mjs', 'words(prefix + x)').length, 1);
  assert.equal(composed('a.mjs', "words(KEYS[x]); words('nav.a', { x: 1 + 2 })").length, 0);
  assert.equal(composed('a.php', "\$w->t('auth.' . \$r)").length, 1);
  assert.equal(composed('a.php', '$w->t("auth.{$r}")').length, 1);
  assert.equal(composed('a.php', '$w->t(self::MESSAGES[$r])').length, 0);
  assert.equal(composed('a.php', "Words::say('auth.' . \$r)").length + composed('a.php', 'Words::keep("auth.{$r}")').length, 2);
  assert.equal(composed('a.php', 'Words::say(self::RIGHTS[$r])').length, 0);
  assert.equal(composed('a.php', "Messages::said('source-errors.' . \$r)").length + composed('a.mjs', 'said(`source-errors.${x}`)').length, 2);
});

test('editor.mjs puts the shared parts\' names into the preview\'s HTML escaped (§3.1)', () => {
  const source = readFileSync(join(editorDir, 'editor.mjs'), 'utf8');
  assert.doesNotMatch(source, /data-wge-part="\$\{(?!escapeHtml\()/, 'data-wge-part="${…}" goes through escapeHtml');
  // Its escape keeps an attribute's quotes shut (an English part's name may have " or &).
  const body = /\nfunction escapeHtml\(s\) \{\n([\s\S]*?)\n\}/.exec(source)?.[1];
  assert.ok(body, 'escapeHtml is a declaration (render() uses it before its line is reached)');
  const escapeHtml = new Function('s', body);
  assert.equal(escapeHtml('Header ("all" & <every> page)'), 'Header (&quot;all&quot; &amp; &lt;every&gt; page)');
});

// ------------------------------------------------------------ the functions

/** words.mjs in $lang over tables of the test's own ({ ja: { 'g.json': {…} }, en: … }). */
async function wordsWith(lang, tables) {
  const dir = mkdtempSync(join(tmpdir(), 'wge-words-'));
  for (const [l, files] of Object.entries(tables)) {
    mkdirSync(join(dir, l));
    for (const [f, data] of Object.entries(files)) writeFileSync(join(dir, l, f), JSON.stringify(data));
  }
  process.env.WGE_LANG = lang;
  process.env.WGE_WORDS_DIR = dir;
  try {
    return await import(`./words.mjs?${lang}-${Math.random()}`);
  } finally {
    delete process.env.WGE_LANG;
    delete process.env.WGE_WORDS_DIR;
    rmSync(dir, { recursive: true, force: true });
  }
}

const DEMO = {
  ja: { 'demo.json': { 'demo.hello': 'こんにちは、{name} さん。', 'demo.only-ja': '日本語だけ。', 'demo.count': 'パスキーが {count} 個。', 'demo.link': '{link}を開きます。' } },
  en: { 'demo.json': { 'demo.hello': 'Hello, {name}.', 'demo.count': { one: '{count} passkey.', other: '{count} passkeys.' }, 'demo.link': 'Open {link} now.' } },
};

test('a word: filled once, its form for a number, Japanese where English lacks it, the key where Japanese does', async () => {
  const en = await wordsWith('en', DEMO);
  const ja = await wordsWith('ja', DEMO);
  assert.equal(en.wordsLang(), 'en');
  assert.equal(ja.wordsLang(), 'ja');
  assert.equal(en.words('demo.hello', { name: 'Aki' }), 'Hello, Aki.');
  assert.equal(ja.words('demo.hello', { name: 'Aki' }), 'こんにちは、Aki さん。');
  assert.equal(en.words('demo.hello', { name: '{name}{count}' }), 'Hello, {name}{count}.', 'a value\'s braces are not read again');
  assert.equal(en.words('demo.hello'), 'Hello, {name}.', 'a value not given leaves its {name}');
  assert.equal(en.words('demo.hello', { name: '<b>x</b>' }), 'Hello, <b>x</b>.', 'a string, never HTML: it goes in as text');
  assert.equal(en.words('demo.count', { count: 1 }), '1 passkey.');
  assert.equal(en.words('demo.count', { count: 2 }), '2 passkeys.');
  assert.equal(en.words('demo.count', { count: 0 }), '0 passkeys.');
  assert.equal(ja.words('demo.count', { count: 1 }), 'パスキーが 1 個。');
  assert.equal(en.words('demo.only-ja'), '日本語だけ。', 'English lacks it: the Japanese');
  assert.equal(en.words('demo.none'), 'demo.none', 'Japanese lacks it too: the key');
  assert.equal(en.wordsLocale(), 'en-US');
  assert.equal(ja.wordsLocale(), 'ja-JP');
  assert.equal(en.endSentence('Done'), 'Done.');
  assert.equal(en.endSentence('Done.'), 'Done.');
  assert.equal(en.endSentence('お試しください。'), 'お試しください。', 'the server\'s Japanese with its own full stop: no second one');
  assert.equal(ja.endSentence('終わり'), '終わり。');
  assert.equal(ja.endSentence('終わり。'), '終わり。');
});

test('the fonts of fonts.json: each has its English, shown on a screen in English; the Japanese as the list has it', async () => {
  const list = JSON.parse(readFileSync(new URL('../source/fonts.json', import.meta.url), 'utf8'));
  const kept = JSON.stringify(list);
  const [en, ja] = [await wordsWith('en', DEMO), await wordsWith('ja', DEMO)];
  assert.equal(ja.fontNames(list), list, 'in Japanese the list itself');
  const said = en.fontNames(list);
  assert.equal(JSON.stringify(list), kept, 'the list is not written over');
  assert.deepEqual(Object.keys(said.groups), Object.keys(list.groups));
  assert.deepEqual(Object.keys(list.en.fonts), list.fonts.map((f) => f.id), 'the English of every font, and of no other');
  for (const [i, f] of said.fonts.entries()) {
    const { label, note, ...rest } = f;
    const { label: ownLabel, note: ownNote, ...own } = list.fonts[i];
    assert.deepEqual(rest, own, `${f.id}: only its name and its note`);
    assert.ok(note !== ownNote, `${f.id}: a note in English`);
  }
  for (const text of [...Object.values(said.groups), ...said.fonts.flatMap((f) => [f.label, f.note])]) assert.ok(typeof text === 'string' && text !== '' && !JA.test(text), text);
  // One of a list of another version, with no English: its own.
  const newer = { ...list, fonts: [...list.fonts, { id: 'newer', label: '新しい書体', note: '説明' }] };
  assert.equal(en.fontNames(newer).fonts.at(-1).label, '新しい書体');
  assert.deepEqual([en.fontNames({ fonts: [] }), en.fontNames(null)], [{ fonts: [] }, null], 'a list with none, no list');
});

test('a table cannot reach past its own words: no __proto__, nor a form for a number that is not text', async () => {
  const odd = {
    ja: { 'demo.json': { 'demo.hello': 'こんにちは。' }, 'trap.json': JSON.parse('{"__proto__": {"demo.ghost": "ghost", "demo.hello": "replaced"}}') },
    en: { 'demo.json': { 'demo.count': { one: 1, other: 2 }, 'demo.list': ['a', 'b'], 'demo.half': { one: 'one passkey', other: 3 } } },
  };
  const en = await wordsWith('en', odd);
  assert.equal(en.words('demo.ghost'), 'demo.ghost', 'a table\'s __proto__ gives no word');
  assert.equal(en.words('demo.hello'), 'こんにちは。', 'nor replaces one');
  assert.equal(en.words('toString'), 'toString', 'nor does what every object has');
  assert.equal(en.words('demo.count', { count: 2 }), '', 'a form that is not text is nothing, as in PHP');
  assert.equal(en.words('demo.count', { count: 1 }), '');
  assert.equal(en.words('demo.list'), '', 'a list is no form either');
  assert.equal(en.words('demo.half', { count: 1 }), 'one passkey');
  assert.equal(en.words('demo.half', { count: 5 }), '');
  assert.deepEqual(en.wordsParts('demo.count', { count: 2 }), []);
});

test('applyWords puts words into text, the parts and the attributes people read, and into nothing else', async () => {
  const en = await wordsWith('en', DEMO);
  const asked = [];
  const root = { querySelectorAll: (selector) => (asked.push(selector), []) };
  const saved = globalThis.document;
  globalThis.document = { documentElement: { lang: '', classList: { remove() {} } } };
  try {
    en.applyWords(root);
  } finally {
    globalThis.document = saved;
  }
  assert.deepEqual(asked, ['[data-words]', '[data-words-parts]', '[data-words-title]', '[data-words-placeholder]', '[data-words-aria-label]', '[data-words-alt]']);
});

test('the plugins that come with WGE: the screens name them as the server does, and what they do names the settings as the editor does (admin-english.md §38)', () => {
  const [server, editor] = [SIDES.server, SIDES.editor].map(({ tables }) => Object.fromEntries(Object.entries(tablesOf(tables)).map(([lang, files]) => [lang, flat(files)])));
  // A value's name up to what it adds in ( ): "Tabs (one group at a time)".
  const label = (lang, key) => editor[lang][`editor-parts.${key}`].replace(/ ?[（(].*$/, '');
  for (const [lang, q] of [['ja', (s) => `「${s}」`], ['en', (s) => `“${s}”`]]) {
    const say = (key) => server[lang][`plugins.bundled.${key}`];
    for (const key of ['editor-parts.value.menu', 'starter.next.menu']) assert.ok(editor[lang][key].includes(q(say('menu-name'))), `${lang}: ${key} names it ${say('menu-name')}`);
    assert.ok(editor[lang]['editor.collection.note'].includes(q(say('filter-name'))), `${lang}: editor.collection.note names it ${say('filter-name')}`);
    for (const key of ['attr.collection.switch', 'value.filter', 'value.tabs']) assert.ok(say('filter-about').includes(q(label(lang, key))), `${lang}: filter-about says ${label(lang, key)}`);
    for (const key of ['attr.nav.narrow', 'value.menu']) assert.ok(say('menu-about').includes(q(label(lang, key))), `${lang}: menu-about says ${label(lang, key)}`);
    assert.ok(say('filter-about').toLowerCase().includes(label(lang, 'name.collection').toLowerCase()), `${lang}: filter-about says ${label(lang, 'name.collection')}`);
  }
});

test('a word in parts: its text as strings, each {name} as the element given; the table never makes one', async () => {
  const en = await wordsWith('en', DEMO);
  const link = { element: 'a' };
  assert.deepEqual(en.wordsParts('demo.link', { link }), ['Open ', link, ' now.']);
  assert.deepEqual(en.wordsParts('demo.link', { link: '<a>' }), ['Open ', '<a>', ' now.'], 'a string stays a string');
  assert.deepEqual(en.wordsParts('demo.link'), ['Open ', '{link}', ' now.']);
  assert.deepEqual(en.wordsParts('demo.hello', { name: 'Aki' }), ['Hello, ', 'Aki', '.']);
  assert.ok(en.wordsParts('demo.link', { link }).filter((p) => typeof p !== 'string').every((p) => p === link), 'the only element is the one given');
});

test('the language: only one WGE has; the browser\'s first that is; never a path', () => {
  assert.deepEqual(LANGS, ['ja', 'en']);
  for (const bad of ['EN', 'en-US', '', '../en', '../../words/en', 'en\0', 'fr', 'x'.repeat(5000), null, undefined, 1, ['en']]) assert.equal(langOf(bad), null, JSON.stringify(bad));
  assert.equal(langOf('ja'), 'ja');
  assert.equal(fromBrowser(['en-US', 'ja']), 'en');
  assert.equal(fromBrowser(['fr-FR', 'ja-JP', 'en']), 'ja');
  assert.equal(fromBrowser(['fr', 'de']), 'en', 'none WGE has: English (§4.1)');
  assert.equal(fromBrowser([]), 'en');
  assert.equal(cookieLang('a=1; wge_lang=en; b=2'), 'en');
  assert.equal(cookieLang('wge_lang=../en'), null);
  assert.equal(cookieLang('xwge_lang=en'), null);
  assert.equal(cookieLang(''), null);
});

test('node reads Japanese unless told otherwise, so the screens\' tests read as before', () => {
  assert.equal(wordsLang(), 'ja');
  assert.equal(words('common.lang.ja'), '日本語');
  assert.ok(Array.isArray(wordsParts('common.lang.en')));
});
