// The admin screens' words in the person's language (docs/design/admin-english.md): the tables of
// words/<language>/<group>.json, read once as this module is (its top-level await), so that every
// module importing it runs with them (§2.6). A word is text only: words() returns a string, put into
// the screen as text (textContent, append); wordsParts() cuts one at its {name}s for elements to go
// between; neither ever makes HTML (§3.1). A word the person's language lacks is the Japanese one;
// one Japanese lacks too is its key (§2.4), said in the browser's console where the editor is tried
// (this machine's address).
//
// In the browser, a language's tables put together by the server, in one request (words/<language>.json,
// §2.7; kept by the browser and asked again with its ETag). Where that cannot be read (a front that
// passes only the paths it knows), the groups one by one, as before: those every screen may show
// (ALWAYS: the toolbar's account, signing in again, confirming who one is, the passkeys' words, the
// navigation) and those the page names in <html data-words-groups="…">. Japanese and the screen's
// language are read side by side. In node (tests), every group of WGE_LANG (else Japanese), from
// WGE_WORDS_DIR where a test gives tables of its own.
//
// The words of what a source breaks are in a table beside the parser (packages/source/words, which the
// server reads too, §36): read with the others, and said by words() (readWith(), at the end).
//
// In a Worker of the editor (classic-worker.mjs), the tables as one only, in the language its page named
// it by: new Worker(…, { type: 'module', name: wordsLang() }). A Worker has no cookie to read, and the
// browser's languages may not be the one chosen; so one of any other name is not read at all, and its
// page does the work itself (§27).

import { readWith } from '../source/js/messages.mjs';

/** The languages WGE has words in (§3.3): anything else is "auto". */
export const LANGS = ['ja', 'en'];
/** The cookie that keeps the choice made before signing in, or the person's (§4.2). */
export const LANG_COOKIE = 'wge_lang';
/**
 * The groups any screen may show (session.mjs, reauth.mjs, passkey.mjs, external.mjs, admin-nav.mjs),
 * and those of the modules many screens import (posts-core.mjs: pages; parts-core.mjs and parts-ui.mjs:
 * parts; patterns.mjs: patterns; data-core.mjs: data; editor-aux; terms; design; layout; seo;
 * theme-ui; forms; inquiry; rules; types; security; operations; updates; edition-core.mjs: edition), whose words some of them make as they are read (admin-english.md §17, §18, §19, §20, §21, §22, §23, §24, §25).
 */
const ALWAYS = ['common', 'session', 'reauth', 'passkey', 'external', 'nav', 'pages', 'parts', 'patterns', 'data', 'editor-aux', 'terms', 'design', 'layout', 'seo', 'theme-ui', 'forms', 'inquiry', 'rules', 'types', 'security', 'operations', 'updates', 'edition'];
/** The groups of packages/source (words/<language>/<group>.json there), whichever screen. */
const SOURCE = ['source-errors'];
/** A group's name, a file's: no path in it. */
const GROUP = /^[a-z0-9-]+$/;
const PLACE = /\{([A-Za-z][A-Za-z0-9]*)\}/g;

/** $value when it is a language WGE has, else null (§3.3). */
export const langOf = (value) => (LANGS.includes(value) ? value : null);

/** The first of the browser's languages WGE has, else English (§4.1). */
export function fromBrowser(list) {
  for (const one of list ?? []) {
    const base = langOf(String(one).toLowerCase().split('-')[0]);
    if (base !== null) return base;
  }
  return 'en';
}

/** The cookie's language, or null. */
export function cookieLang(cookie) {
  const found = String(cookie ?? '').split(/;\s*/).find((c) => c.startsWith(`${LANG_COOKIE}=`));
  return langOf(found?.slice(LANG_COOKIE.length + 1));
}

const inBrowser = typeof document !== 'undefined';
const inWorker = !inBrowser && typeof WorkerGlobalScope !== 'undefined';
const env = globalThis.process?.env ?? {};
const browserLangs = () => (navigator.languages?.length ? navigator.languages : [navigator.language]);
const lang = inBrowser ? cookieLang(document.cookie) ?? fromBrowser(browserLangs()) : inWorker ? langOf(self.name) : langOf(env.WGE_LANG) ?? 'ja';
if (lang === null) throw new Error('words: a Worker is to be named by the language of its page (wordsLang())');
// Where the editor is tried (serve.mjs, php -S): a word missing is said in the console.
const trying = (inBrowser || inWorker) && /^(?:localhost|127\.0\.0\.1|\[::1\])$/.test(location.hostname);

/**
 * The tables as one, in an object of no prototype: a table's "__proto__" or "toString" is a key like
 * any other, never a way to the words of another object (the review of #284, information 1).
 */
function merged(read) {
  const out = Object.create(null);
  for (const table of read) {
    if (table === null || typeof table !== 'object' || Array.isArray(table)) continue;
    for (const [key, value] of Object.entries(table)) out[key] = value;
  }
  return out;
}

const sourceTable = (language, group) => new URL(`../source/words/${language}/${group}.json`, import.meta.url);

async function readTables(language) {
  if (!inBrowser && !inWorker) {
    const { readdirSync, readFileSync } = await import('node:fs');
    const { pathToFileURL } = await import('node:url');
    const dir = env.WGE_WORDS_DIR ? pathToFileURL(`${env.WGE_WORDS_DIR}/${language}/`) : new URL(`./words/${language}/`, import.meta.url);
    const files = readdirSync(dir).filter((f) => f.endsWith('.json')).map((f) => new URL(f, dir));
    return merged([...SOURCE.map((g) => sourceTable(language, g)), ...files].map((f) => JSON.parse(readFileSync(f, 'utf8'))));
  }
  const all = await readAll(language);
  if (all !== null) return merged([all]);
  if (inWorker) throw new Error(`words: words/${language}.json cannot be read in a Worker`);
  const named = (document.documentElement.dataset.wordsGroups ?? '').split(/\s+/).filter((g) => GROUP.test(g));
  const files = [...SOURCE.map((g) => sourceTable(language, g)), ...[...new Set([...ALWAYS, ...named])].map((g) => new URL(`./words/${language}/${g}.json`, import.meta.url))];
  const read = await Promise.all(files.map(async (file) => {
    try {
      const res = await fetch(file);
      return res.ok ? await res.json() : {};
    } catch {
      return {};
    }
  }));
  return merged(read);
}

/** The language's tables as one (§2.7), or null where they cannot be read so: then the groups. */
async function readAll(language) {
  try {
    const res = await fetch(new URL(`./words/${language}.json`, import.meta.url));
    if (!res.ok) return null;
    const all = await res.json();
    return all !== null && typeof all === 'object' && !Array.isArray(all) ? all : null;
  } catch {
    return null;
  }
}

const [ja, other] = await Promise.all([readTables('ja'), lang === 'ja' ? null : readTables(lang)]);
const tables = { ja, ...(other === null ? {} : { [lang]: other }) };

/** The language the screen is in. */
export const wordsLang = () => lang;

/** The locale dates and numbers are written in, for toLocaleString (§2.3). */
export const wordsLocale = () => (lang === 'en' ? 'en-US' : 'ja-JP');

/**
 * fonts.json with its fonts' names and notes in the screens' language: its own are Japanese, and the
 * others it carries itself (its "en"), as they are the list's, not the screens' words. One it has none
 * of keeps its own. Null stays null (a front that does not pass the file on).
 */
export function fontNames(list) {
  const said = lang === 'ja' ? null : list?.[lang];
  if (!said) return list;
  return { ...list, groups: { ...list.groups, ...said.groups }, fonts: list.fonts.map((f) => ({ ...f, ...said.fonts?.[f.id] })) };
}

/** $text as a whole sentence: with the full stop of the screen's language when it has none (the server's Japanese keeps its own, admin-english.md §5). */
export const endSentence = (text) => (lang === 'en' ? (/[.!?。！？]$/.test(text) ? text : `${text}.`) : String(text).replace(/。?$/, '。'));

function lookup(key, count) {
  for (const language of lang === 'ja' ? ['ja'] : [lang, 'ja']) {
    const table = tables[language];
    if (!table || !Object.hasOwn(table, key)) continue;
    const value = table[key];
    if (language !== lang && trying) console.warn(`words: ${key} is not in the ${lang} table; the Japanese is shown`);
    if (typeof value === 'string') return value;
    // A word whose form goes with a number (English): { one, other } (§2.3), each text; any other
    // shape is nothing, as Words.php has it (the review of #284, information 2).
    if (value !== null && typeof value === 'object') {
      const form = count === 1 && typeof value.one === 'string' ? value.one : value.other;
      return typeof form === 'string' ? form : '';
    }
  }
  if (trying) console.error(`words: ${key} is in no table`);
  return key;
}

/** One word, its {name}s filled with $values as text, once (a value's own braces are not read). */
export function words(key, values = {}) {
  return lookup(key, values.count).replace(PLACE, (whole, name) => (Object.hasOwn(values, name) ? String(values[name]) : whole));
}

/**
 * One word cut at its {name}s, for append(): its text as strings, each {name} as the value given (an
 * element, or a string, put in as text). An element never comes from the table: only from $values.
 */
export function wordsParts(key, values = {}) {
  const text = lookup(key, values.count);
  const out = [];
  let at = 0;
  for (const m of text.matchAll(PLACE)) {
    if (m.index > at) out.push(text.slice(at, m.index));
    const v = Object.hasOwn(values, m[1]) ? values[m[1]] : m[0];
    out.push(v !== null && typeof v === 'object' ? v : String(v));
    at = m.index + m[0].length;
  }
  if (at < text.length) out.push(text.slice(at));
  return out;
}

/** The attributes a page names a word for (data-words-<attribute>="key"): the ones people read, nothing that does something. */
const ATTRIBUTES = ['title', 'placeholder', 'aria-label', 'alt'];

/**
 * A page's own words put in its language (§8): each element marked data-words="key" takes the word as
 * its text; each data-words-parts="key" takes the word's text around its own elements marked
 * data-words-slot="name" (each where the word has {name}); each data-words-<attribute>="key" the word
 * as that attribute. Then the page shows (one in another language than Japanese is hidden until
 * then: words-boot.js). The Japanese page is as written: nothing is replaced.
 */
export function applyWords(root = document) {
  if (lang !== 'ja') {
    for (const el of root.querySelectorAll('[data-words]')) el.textContent = words(el.dataset.words);
    for (const el of root.querySelectorAll('[data-words-parts]')) {
      const slots = Object.fromEntries([...el.children].filter((c) => c.dataset.wordsSlot).map((c) => [c.dataset.wordsSlot, c]));
      el.replaceChildren(...wordsParts(el.dataset.wordsParts, slots));
    }
    for (const name of ATTRIBUTES) {
      for (const el of root.querySelectorAll(`[data-words-${name}]`)) el.setAttribute(name, words(el.getAttribute(`data-words-${name}`)));
    }
  }
  document.documentElement.lang = lang;
  document.documentElement.classList.remove('wge-words-pending');
}

/**
 * Keeps $language (one WGE has; anything else, "auto", takes the choice away: the browser's) for the
 * screens to come: the cookie, for the editor's place (the folder above editor/, where the server's
 * ways are too), a year. Not HttpOnly: words-boot.js and this module read it (§4.2).
 */
export function keepLang(language) {
  const page = location.pathname;
  const base = /\/editor\/[^/]*$/.test(page) ? page.replace(/\/editor\/[^/]*$/, '/') : page.replace(/[^/]*$/, '');
  const secure = location.protocol === 'https:' ? '; secure' : '';
  const value = langOf(language);
  document.cookie = value === null
    ? `${LANG_COOKIE}=; path=${base}; max-age=0; samesite=lax${secure}`
    : `${LANG_COOKIE}=${value}; path=${base}; max-age=31536000; samesite=lax${secure}`;
}

/**
 * The page's buttons that choose its language before signing in (data-lang="ja"; the sign-in and the
 * setup pages, §4.2): the one in use pressed; another kept in the cookie, and the page read again in it.
 */
export function langButtons(root = document) {
  for (const button of root.querySelectorAll('button[data-lang]')) {
    button.setAttribute('aria-pressed', String(button.dataset.lang === lang));
    button.addEventListener('click', () => {
      if (button.dataset.lang === lang) return;
      keepLang(button.dataset.lang);
      location.reload();
    });
  }
}

/** The language the screens are in for $choice ("auto", "ja" or "en"): auto is the browser's. */
export const langFor = (choice) => langOf(choice) ?? fromBrowser(inBrowser ? browserLangs() : []);

// What a source breaks (packages/source: the parser, the layouts, the displays, the design) is said in the screen's language too.
readWith(words);
