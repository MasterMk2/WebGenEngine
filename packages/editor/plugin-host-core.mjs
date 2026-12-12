// A plugin's screen in the admin screens (docs/design/plugin-admin-ui.md §2): what the editor decides
// for it without the DOM, so that the tests run here in node. plugin-host.mjs puts it on the page: the
// frame, the port, the fetches. Everything a plugin may ask goes through readRequest(), the limits
// (limits()), and planOf(), which makes the request the editor sends from fixed paths and checked ids;
// answerOf() gives back only fixed fields. The plugin never gives a path, a header nor a method.

import { checkEntry, decode, decodeTr, encode, entryId, PREFIX, randomKey } from './data-core.mjs';
import { words, wordsParts } from './words.mjs';

/** The operations (§2.3) and their kind: what a minute's limit they count in. */
export const OPS = Object.freeze({
  context: 'read',
  'entries.list': 'list',
  'entries.get': 'read',
  'entries.saveDraft': 'write',
  'entries.create': 'write',
  notify: 'notify',
  resize: 'resize',
});

// The kinds answered at once, in the page: they never wait for the server.
const AT_ONCE = new Set(['notify', 'resize']);

/**
 * The limits (§2.1): requests waiting for their answers at once; requests a minute by kind (a list
 * counts as a read too); the size of one request. notify and resize, answered at once, each count in
 * a minute's limit of their own (推奨で決定 2026-12-12: a plugin's bug writing the line over and over
 * stops there, and one asking for its height often does not stop its lines).
 */
export const LIMITS = Object.freeze({ waiting: 8, minute: 60_000, write: 60, read: 120, list: 10, notify: 120, resize: 120, bytes: 256 * 1024, depth: 32, values: 20_000 });

/** The frame's height a plugin may ask for (§2.3), in CSS px. */
export const HEIGHT = Object.freeze({ min: 120, max: 4000 });

/** The longest line a plugin may show (notify, §2.3), in characters. */
export const NOTIFY_MAX = 200;

/** How long the editor waits for the plugin's module to say it is there (§1.5): 10 seconds. */
export const READY_MS = 10_000;

/** The most things of a type a list gives (§2.3). */
export const LIST_MAX = 2000;

/**
 * The frame's attributes (§1.2): exactly these, set before its address, by WGE (the plugin cannot change
 * them). No allow-same-origin, no allow-top-navigation, no popups, forms nor modals.
 */
export const FRAME_ATTRS = Object.freeze([Object.freeze(['sandbox', 'allow-scripts']), Object.freeze(['allow', '']), Object.freeze(['referrerpolicy', 'no-referrer'])]);

// What a plugin's id is (Plugins::ID).
const PLUGIN_ID = /^[a-z][a-z0-9-]{0,31}$/;
// What a plugin's line may not hold, as the server refuses words a plugin shows (Plugins::SPOOF and
// HIDDEN; the review of #286, 低-1): the controls (C0, DEL, C1); what turns the writing or hides the
// words around it (U+061C, 200E, 200F, 202A–202E, 2066–2069, 2028, 2029, FFF9–FFFB); every format
// character (\p{Cf}: the zero-width ones, the word joiner, the soft hyphen, U+180E, FEFF, the tags and
// more); the variation selectors and the other characters that show nothing (FE00–FE0F, E0100–E01EF,
// 180B–180D, 180F, 034F, 115F, 1160, 3164, FFA0, 17B4, 17B5). Made from their code points, so that
// none of them is written in this file.
const span = (from, to) => `${String.fromCodePoint(from)}-${String.fromCodePoint(to)}`;
const one = (...codes) => String.fromCodePoint(...codes);
const REFUSED_TEXT = new RegExp(
  `[${span(0x00, 0x1f)}${span(0x7f, 0x9f)}${one(0x61c, 0x200e, 0x200f)}${span(0x202a, 0x202e)}${span(0x2066, 0x2069)}${span(0x2028, 0x2029)}${span(0xfff9, 0xfffb)}` +
    `\\p{Cf}${span(0xfe00, 0xfe0f)}${span(0xe0100, 0xe01ef)}${span(0x180b, 0x180d)}${one(0x180f, 0x34f, 0x115f, 0x1160, 0x3164, 0xffa0, 0x17b4, 0x17b5)}]`,
  'u',
);

/** The words the screen says (wording.md; plugin-admin-ui.md §1.5, §2.1, §3.3, §4.2). */
export const WORDS = Object.freeze({
  insecure: words('plugin-ui.insecure'),
  noAnswer: words('plugin-ui.no-answer'),
  moved: words('plugin-ui.moved'),
  reopen: words('plugin-ui.reopen'),
  forbidden: words('plugin-ui.forbidden'),
  notFound: words('plugin-ui.not-found'),
  bandLine1: words('plugin-ui.band.inside'),
  bandLine2: words('plugin-ui.band.no-password'),
});

/** The screen's heading and the frame's title: プラグイン「名前」の画面 (words/<language>/plugin-ui.json). */
export function screenTitle(screen) {
  return words('plugin-ui.heading', { name: nameOf(screen) });
}

/**
 * The same, as segments for the band's heading: the plugin's name apart (in a <bdi>), so that a name
 * with brackets in it cannot read as WGE's words (the review of #299, information 1).
 */
export function screenTitleParts(screen) {
  return segmentsOf(wordsParts('plugin-ui.heading', { name: apart(nameOf(screen)) }));
}

// The plugin's name as the screens say it: its name, else its label (until GET /api/plugin-ui gives
// the name; plugin-admin-ui.md §2.6), else its id.
const nameOf = (screen) => (typeof screen?.name === 'string' && screen.name !== '' ? screen.name : typeof screen?.label === 'string' && screen.label !== '' ? screen.label : String(screen?.id ?? ''));

/** The id of the screen to open, from plugin-ui.html's address (#id=<id>; no query: §0.1), or null. */
export function screenIdOf(hash) {
  const m = /^#id=([a-z][a-z0-9-]{0,31})$/.exec(String(hash ?? ''));
  return m ? m[1] : null;
}

/**
 * The screen of that id among those GET /api/plugin-ui gave (only those the person may open), made
 * plain: { id, name, label, who, version, types, drafts }. Null when it is not there or not well formed.
 * `drafts` is true only when the server says so (until it does, the writing operations are refused).
 * The types are taken from `pingTypes` (GET /api/ping's, as Data::forEditor() gives them: every field
 * with its limits, as checkEntry needs them) by the ids the row names, whether the row gives the types'
 * ids or their declarations; one the ping does not have is left out.
 */
export function screenOf(answer, id, pingTypes = []) {
  const rows = answer?.ok === true && Array.isArray(answer.screens) ? answer.screens : [];
  const row = rows.find((s) => s && s.id === id);
  if (!row || !PLUGIN_ID.test(row.id) || typeof row.label !== 'string' || !Array.isArray(row.types)) return null;
  const known = new Map((Array.isArray(pingTypes) ? pingTypes : []).filter((t) => t && typeof t.id === 'string' && Array.isArray(t.fields)).map((t) => [t.id, t]));
  const ids = row.types.map((t) => (typeof t === 'string' ? t : t?.id));
  const types = [...new Set(ids)].filter((t) => known.has(t)).map((t) => known.get(t));
  return {
    id: row.id,
    name: typeof row.name === 'string' ? row.name : '',
    label: row.label,
    who: ['admin', 'publish', 'edit'].includes(row.who) ? row.who : 'admin',
    version: typeof row.pluginVersion === 'string' ? row.pluginVersion : '',
    types,
    drafts: row.drafts === true,
  };
}

/** Whether a message on the port is the plugin's module saying it is there ({wge: 'ready', v: 1}). */
export function isReady(data) {
  return isPlain(data) && data.wge === 'ready' && data.v === 1 && Object.keys(data).length === 2;
}

/**
 * The frame's loads (§2.1 の 4): the port goes with the first; another means the frame went to
 * another document (or tried, and got the browser's error page), and the screen is closed. This is
 * for what the screen shows, not a guard (§1.5): what the frame can reach under the path is a 404.
 */
export function frameLoads() {
  let loads = 0;
  return { load: () => (++loads === 1 ? 'hand' : 'close') };
}

const isPlain = (v) => v !== null && typeof v === 'object' && !Array.isArray(v) && (Object.getPrototypeOf(v) === Object.prototype || Object.getPrototypeOf(v) === null);

// The UTF-8 length of a string, counted (nothing encoded): what JSON would hold of it, escapes aside.
function utf8Length(s) {
  let n = 0;
  for (let i = 0; i < s.length; i++) {
    const c = s.charCodeAt(i);
    if (c < 0x80) n += 1;
    else if (c < 0x800) n += 2;
    else if (c >= 0xd800 && c <= 0xdbff && i + 1 < s.length && (s.charCodeAt(i + 1) & 0xfc00) === 0xdc00) {
      n += 4;
      i++;
    } else n += 3;
  }
  return n;
}

/**
 * Whether a value is what JSON writes, read once (the review of #286, 中-1): null when it is, else
 * 'bad-request' or 'too-large'. Strings, finite numbers, booleans, null, arrays and plain objects; an
 * array without holes and without keys besides its indices; each object or array met once only (the
 * structured clone carries one met many times, or a circle, small: read as a tree, it would be read
 * without end); at most LIMITS.values values, LIMITS.depth deep, and LIMITS.bytes of strings and keys
 * (as UTF-8, counted while reading: nothing is written out as JSON to be measured). A Blob, a Date, a
 * Map, a port or anything else is not JSON.
 */
export function measure(root) {
  const seen = new Set();
  const stack = [[root, 0]];
  let values = 0;
  let bytes = 0;
  while (stack.length > 0) {
    const [v, depth] = stack.pop();
    if (++values > LIMITS.values) return 'too-large';
    if (depth > LIMITS.depth) return 'bad-request';
    if (v === null || typeof v === 'boolean') {
      bytes += 5;
    } else if (typeof v === 'number') {
      if (!Number.isFinite(v)) return 'bad-request';
      bytes += 8;
    } else if (typeof v === 'string') {
      // Never fewer bytes than code units: a string longer than what is left is too large as it is.
      if (v.length > LIMITS.bytes - bytes) return 'too-large';
      bytes += utf8Length(v) + 2;
    } else if (typeof v === 'object') {
      if (seen.has(v)) return 'bad-request';
      seen.add(v);
      if (Array.isArray(v)) {
        if (Object.getPrototypeOf(v) !== Array.prototype) return 'bad-request';
        if (v.length > LIMITS.values) return 'too-large';
        // Its own keys are its indices, all of them: no hole, nothing besides.
        if (Object.keys(v).length !== v.length) return 'bad-request';
        bytes += 2;
        for (let i = v.length - 1; i >= 0; i--) stack.push([v[i], depth + 1]);
      } else if (isPlain(v)) {
        const keys = Object.keys(v);
        if (keys.length > LIMITS.values) return 'too-large';
        bytes += 2;
        for (const k of keys) {
          if (k.length > LIMITS.bytes - bytes) return 'too-large';
          bytes += utf8Length(k) + 3;
          stack.push([v[k], depth + 1]);
        }
      } else {
        return 'bad-request';
      }
    } else {
      return 'bad-request';
    }
    if (bytes > LIMITS.bytes) return 'too-large';
  }
  return null;
}

const refusal = (reason, message, id = null) => ({ ok: false, id, reason, message });

/**
 * A request from the plugin's port, read (§2.1): { ok: true, id, op, args } or a refusal { ok: false,
 * id (when it could be read), reason, message }. One request is { id, op, args } and nothing else; id
 * a whole number; op one of OPS; args a plain object (left out: {}); only what JSON writes; at most
 * LIMITS.bytes as JSON. `ports` is how many ports came with it (none may).
 */
export function readRequest(data, ports = 0) {
  const id = isPlain(data) && Number.isSafeInteger(data.id) && data.id >= 0 ? data.id : null;
  if (!isPlain(data) || id === null || Object.keys(data).some((k) => !['id', 'op', 'args'].includes(k))) return refusal('bad-request', words('plugin-ui.refused.bad-request'), id);
  if (ports !== 0) return refusal('bad-request', words('plugin-ui.refused.port'), id);
  if (typeof data.op !== 'string' || !Object.prototype.hasOwnProperty.call(OPS, data.op)) return refusal('unknown-op', words('plugin-ui.refused.unknown-op'), id);
  const args = data.args === undefined ? {} : data.args;
  if (!isPlain(args)) return refusal('bad-request', words('plugin-ui.refused.not-json'), id);
  const problem = measure(args);
  if (problem === 'too-large') return refusal('too-large', words('plugin-ui.refused.too-large', { kb: LIMITS.bytes / 1024 }), id);
  if (problem !== null) return refusal('bad-request', words('plugin-ui.refused.json-shape'), id);
  return { ok: true, id, op: data.op, args };
}

/**
 * The limits as requests come (§2.1): begin(op, now) is null when the request may go (it is counted),
 * else a refusal 'busy'; end() when its answer is given (or it fails). A list counts as a read too.
 */
export function limits() {
  let waiting = 0;
  const seen = { write: [], read: [], list: [], notify: [], resize: [] };
  const within = (kind, now) => {
    seen[kind] = seen[kind].filter((t) => now - t < LIMITS.minute);
    return seen[kind].length < LIMITS[kind];
  };
  return {
    begin(op, now) {
      const kind = OPS[op];
      const kinds = kind === 'list' ? ['list', 'read'] : [kind];
      const waits = !AT_ONCE.has(kind);
      if ((waits && waiting >= LIMITS.waiting) || !kinds.every((k) => within(k, now))) return refusal('busy', words('plugin-ui.refused.busy'));
      for (const k of kinds) seen[k].push(now);
      if (waits) waiting++;
      return null;
    },
    end() {
      waiting = Math.max(0, waiting - 1);
    },
    get waiting() {
      return waiting;
    },
  };
}

/** The role the plugin is told (§2.3): the person's, as admin, publish or edit (no name, no address). */
export function roleOf(account) {
  return { admin: 'admin', editor: 'publish', writer: 'edit' }[account?.role] ?? null;
}

/**
 * What `context` gives (§2.3), from the editor's ping and the screen: the plugin (id, name, version),
 * the site (name, languages, site or blog), the person's role, and the plugin's own types.
 */
export function contextOf(ping, screen) {
  const kind = ping?.site === true ? 'site' : 'blog';
  const siteName = kind === 'site' ? ping?.siteName : ping?.blogTitle;
  return {
    plugin: { id: screen.id, name: nameOf(screen), version: screen.version },
    site: { name: typeof siteName === 'string' ? siteName : '', langs: Array.isArray(ping?.langs) ? ping.langs.filter((l) => typeof l === 'string') : [], kind },
    user: { role: roleOf(ping?.account) },
    types: screen.types,
  };
}

// The plugin's own type of a thing's id (data-<type>-<key>), with its key; null when it is not one of
// its types' things (another plugin's, the site's, a page) or not a thing's id at all. Split at the
// first "-" after the prefix, as Data::entryOf splits it (a type's id has no "-").
function ownThing(screen, id) {
  if (typeof id !== 'string' || !id.startsWith(PREFIX)) return null;
  const rest = id.slice(PREFIX.length);
  const dash = rest.indexOf('-');
  if (dash < 1) return null;
  const type = ownType(screen, rest.slice(0, dash));
  const key = rest.slice(dash + 1);
  return type && entryId(type.id, key) === id ? { type, key } : null;
}

const ownType = (screen, typeId) => (typeof typeId === 'string' ? screen.types.find((t) => t.id === typeId) ?? null : null);

// The values a plugin gives, checked against the type before they are written: only its fields (encode
// would leave another out without a word), the translations as objects by language.
function contentOf(type, values, tr, langs) {
  if (!isPlain(values)) return refusal('invalid', words('plugin-ui.refused.values'));
  const names = new Set(type.fields.map((f) => f.name));
  const unknown = Object.keys(values).find((k) => !names.has(k));
  if (unknown !== undefined) return refusal('invalid', words('plugin-ui.refused.unknown-field', { type: type.label, field: unknown }));
  if (tr !== undefined && (!isPlain(tr) || Object.values(tr).some((x) => !isPlain(x)))) return refusal('invalid', words('plugin-ui.refused.tr'));
  // The translations too, not left out without a word by encode: a language the site has after its
  // main one, a field of the type that is translated.
  const others = langs.slice(1);
  const translated = new Set(type.fields.filter((f) => f.translate === true).map((f) => f.name));
  for (const [lang, of] of Object.entries(tr ?? {})) {
    if (!others.includes(lang)) return refusal('invalid', words('plugin-ui.refused.tr-lang', { lang }));
    const wrong = Object.keys(of).find((k) => !translated.has(k));
    if (wrong !== undefined) return refusal('invalid', words('plugin-ui.refused.tr-field', { type: type.label, field: wrong }));
  }
  const source = encode(type, values, tr ?? {});
  const problem = checkEntry(type, source, langs.slice(1));
  if (problem !== null && problem !== undefined) return refusal('invalid', problem.field ? words('plugin-ui.refused.field-value', { field: problem.field, code: problem.code }) : words('plugin-ui.refused.content', { code: problem.code }));
  return { ok: true, source };
}

/**
 * What the editor does for one request (§2.3), from fixed paths and checked ids, never from the
 * plugin's: { do: 'fetch', path, body, write } (body null: GET), { do: 'context' }, { do: 'notify',
 * text }, { do: 'resize', height }, or a refusal. `screen` as screenOf() gives it; `langs` the site's
 * languages (the main one first). Writing needs the screen's drafts (admin-ui-drafts, §2.4).
 */
export function planOf(op, args, screen, langs = [], random = randomKey) {
  switch (op) {
    case 'context':
      return { ok: true, do: 'context' };
    case 'entries.list': {
      const type = ownType(screen, args.type);
      if (!type) return refusal('not-own-type', words('plugin-ui.refused.not-own-type'));
      return { ok: true, do: 'fetch', path: '/pages', body: null, write: false, type: type.id };
    }
    case 'entries.get': {
      const thing = ownThing(screen, args.id);
      if (!thing) return refusal('not-own-type', words('plugin-ui.refused.not-own-thing'));
      // Read as it is: without "create" the server makes nothing (entries.mjs reads the same way).
      return { ok: true, do: 'fetch', path: `/pages/${args.id}/load`, body: { initialSource: encode(thing.type, {}) }, write: false, thing: args.id, type: thing.type.id, key: thing.key };
    }
    case 'entries.saveDraft': {
      if (!screen.drafts) return refusal('no-drafts', words('plugin-ui.refused.no-drafts-save'));
      const thing = ownThing(screen, args.id);
      if (!thing) return refusal('not-own-type', words('plugin-ui.refused.not-own-thing'));
      if (!Number.isSafeInteger(args.revision) || args.revision < 0) return refusal('invalid', words('plugin-ui.refused.revision'));
      const content = contentOf(thing.type, args.values, args.tr, langs);
      if (!content.ok) return content;
      return { ok: true, do: 'fetch', path: `/pages/${args.id}/draft`, body: { source: content.source, baseRevision: args.revision }, write: true, thing: args.id };
    }
    case 'entries.create': {
      if (!screen.drafts) return refusal('no-drafts', words('plugin-ui.refused.no-drafts-create'));
      const type = ownType(screen, args.type);
      if (!type) return refusal('not-own-type', words('plugin-ui.refused.not-own-type'));
      const key = args.key === undefined ? random() : args.key;
      const id = typeof key === 'string' ? entryId(type.id, key) : null;
      if (id === null) return refusal('invalid', words('plugin-ui.refused.key'));
      const content = contentOf(type, args.values ?? {}, args.tr, langs);
      if (!content.ok) return content;
      return { ok: true, do: 'fetch', path: `/pages/${id}/load`, body: { initialSource: content.source, create: true }, write: true, thing: id, key };
    }
    case 'notify': {
      const text = typeof args.text === 'string' ? args.text.trim() : null;
      if (!text || [...text].length > NOTIFY_MAX || REFUSED_TEXT.test(text)) return refusal('invalid', words('plugin-ui.refused.notify', { max: NOTIFY_MAX }));
      // As text, and as segments with the plugin's name and its words each apart (the page draws those).
      return { ok: true, do: 'notify', text: words('plugin-ui.notify', { name: nameOf(screen), text }), parts: segmentsOf(wordsParts('plugin-ui.notify', { name: apart(nameOf(screen)), text: apart(text) })) };
    }
    case 'resize': {
      if (typeof args.height !== 'number' || !Number.isFinite(args.height)) return refusal('invalid', words('plugin-ui.refused.height'));
      return { ok: true, do: 'resize', height: Math.round(Math.min(HEIGHT.max, Math.max(HEIGHT.min, args.height))) };
    }
    default:
      return refusal('unknown-op', words('plugin-ui.refused.unknown-op'));
  }
}

/**
 * The fetch for a plan (fetch's url and init), as session.mjs's call() makes it, with the mark of the
 * screen on every request the go-between sends, reading ones too (X-WGE-Via: plugin:<id>; §2.3: a POST
 * that only reads, as entries.get's …/load, is recorded as well; the server records the mark, which is
 * not a guard). `api` is where the API is from the page ("../api" from /editor/plugin-ui.html).
 */
export function fetchOf(plan, screen, api = '../api') {
  const via = { 'x-wge-via': `plugin:${screen.id}` };
  return [`${api}${plan.path}`, plan.body === null ? { cache: 'no-store', credentials: 'same-origin', headers: via } : { method: 'POST', cache: 'no-store', credentials: 'same-origin', headers: { 'content-type': 'application/json', 'x-wge-request': '1', ...via }, body: JSON.stringify(plan.body) }];
}

/**
 * The message the port sends back for request `id` (§2.1): { id, ok: true, value } or { id, ok: false,
 * reason, message } (and the draft's revision with a conflict). Nothing else of `result` goes.
 */
export function replyOf(id, result) {
  if (result?.ok === true) return { id, ok: true, value: result.value === undefined ? null : result.value };
  const out = { id, ok: false, reason: typeof result?.reason === 'string' ? result.reason : 'failed', message: typeof result?.message === 'string' ? result.message : '' };
  if (out.reason === 'conflict' && Number.isSafeInteger(result.revision)) out.revision = result.revision;
  return out;
}

/**
 * One screen's talk on its port (§2.1), without the DOM, so that the order things are done in is tested
 * here: nothing before the plugin's module says it is there (`onReady()` then); each request read,
 * limited, planned and answered; a request that cannot be read and has no id is not answered; the
 * limits' count given back whatever happens; nothing answered once closed. `post(message)` sends on
 * the port, `fetchIt(url, init)` fetches, `notify(text)` shows the line, `resize(height)` sets the
 * frame's height; `ping` and `screen` (screenOf()) are the editor's; `langs` the site's languages.
 */
export function hostSession({ post, fetchIt, now = () => Date.now(), notify, resize, onReady = () => {}, ping, screen, langs = [] }) {
  const limit = limits();
  let ready = false;
  let over = false;

  async function run(req) {
    const plan = planOf(req.op, req.args, screen, langs);
    if (!plan.ok) return plan;
    if (plan.do === 'context') return { ok: true, value: contextOf(ping, screen) };
    if (plan.do === 'notify') {
      notify(plan.text, plan.parts);
      return { ok: true, value: null };
    }
    if (plan.do === 'resize') {
      resize(plan.height);
      return { ok: true, value: plan.height };
    }
    const [url, init] = fetchOf(plan, screen);
    let res;
    try {
      const answer = await fetchIt(url, init);
      res = await answer.json().catch(() => null);
      if (res?.wge !== 1) res = { ok: false, reason: 'blocked' };
    } catch {
      res = { ok: false, reason: 'network' };
    }
    return answerOf(req.op, plan, res);
  }

  async function receive(data, ports) {
    if (over) return;
    if (!ready) {
      if (isReady(data) && ports === 0) {
        ready = true;
        onReady();
      }
      return;
    }
    let req;
    try {
      req = readRequest(data, ports);
    } catch {
      // Nothing it holds is known: not even an id to answer.
      return;
    }
    if (!req.ok) {
      if (req.id !== null) post(replyOf(req.id, req));
      return;
    }
    const busy = limit.begin(req.op, now());
    if (busy) {
      post(replyOf(req.id, busy));
      return;
    }
    let result;
    try {
      result = await run(req);
    } catch {
      result = refusal('failed', words('plugin-ui.refused.failed'));
    } finally {
      if (!AT_ONCE.has(OPS[req.op])) limit.end();
    }
    if (!over) post(replyOf(req.id, result));
  }

  return {
    receive,
    close() {
      over = true;
    },
    get ready() {
      return ready;
    },
    get waiting() {
      return limit.waiting;
    },
  };
}

// The screens a type is read by (§2.4 の 2): those of GET /api/plugin-ui's rows (as an admin reads them,
// every screen on and approved) whose plugin declares that type (the row naming it by id or declaration).
const screensOfType = (typeId, screens) => (typeof typeId === 'string' && Array.isArray(screens) ? screens.filter((s) => s && Array.isArray(s.types) && s.types.some((t) => (typeof t === 'string' ? t : t?.id) === typeId)) : []);

// A plugin's own words among WGE's, as the plugins' page draws them (plugins.mjs's segmented): each value
// given as { value: text } apart ({ text, value: true }: in a <bdi>, the review of ⑤b), the rest words.
const VALUE = Symbol('value');
const apart = (text) => ({ [VALUE]: String(text ?? '') });
function segmentsOf(parts) {
  return parts.flatMap((p) => (Array.isArray(p) ? p : [p])).map((p) => (p !== null && typeof p === 'object' && VALUE in p ? { text: p[VALUE], value: true } : p !== null && typeof p === 'object' && 'text' in p ? p : { text: String(p) }));
}
const textOf = (segments) => segments.map((s) => s.text).join('');

/**
 * The line §2.4 の 2 adds to a rule's "entry" action (the rules screen, a plugin's row and its check
 * before it is turned on), where what it copies goes to a type a plugin's screen reads: プラグイン「名前」
 * の画面が読み、サイトの外へ送れます, as segments (each plugin's name apart). Null for another action, or a
 * type no screen reads. Made each time from the screens and the rules as they are now (never kept), so
 * the order they came in does not matter.
 */
export function readersParts(action, screens) {
  if (action?.action !== 'entry') return null;
  const names = screensOfType(action.type, screens).map(nameOf);
  if (names.length === 0) return null;
  const list = names.flatMap((name, i) => [...(i > 0 ? [{ text: words('plugin-ui.readers.separator') }] : []), ...segmentsOf(wordsParts('plugin-ui.readers.name', { name: apart(name) }))]);
  return segmentsOf(wordsParts('plugin-ui.readers.line', { names: list }));
}

/** readersParts() as one string. */
export function readersWords(action, screens) {
  const parts = readersParts(action, screens);
  return parts === null ? null : textOf(parts);
}

/**
 * The §2.4 の 2 lines of a list of rules (a plugin's, being added or turned on: its row, the import's
 * check): one per "entry" action whose type a screen reads, in the rules' order, as segments.
 */
export function readerLinesOf(rules, screens) {
  return (Array.isArray(rules) ? rules : []).flatMap((rule) => (Array.isArray(rule?.do) ? rule.do : []).map((a) => readersParts(a, screens)).filter((p) => p !== null));
}

/**
 * For a screen's plugin row (§2.4 の 2): the rules that copy into its types, the site's (`siteRules`, as
 * GET /api/rules gives them) and the plugins' (`plugins`, GET /api/plugins's rows, its own included), as
 * [{ from: 'site' | <plugin id>, label }]. A rule turned off is still named (it may be turned on).
 */
export function rulesInto(screen, siteRules, plugins) {
  const own = new Set((Array.isArray(screen?.types) ? screen.types : []).map((t) => (typeof t === 'string' ? t : t?.id)));
  const into = (rule) => (Array.isArray(rule?.do) ? rule.do : []).some((a) => a?.action === 'entry' && own.has(a.type));
  const label = (rule) => (typeof rule?.label === 'string' && rule.label !== '' ? rule.label : String(rule?.id ?? ''));
  return [
    ...(Array.isArray(siteRules) ? siteRules : []).filter(into).map((r) => ({ from: 'site', label: label(r) })),
    ...(Array.isArray(plugins) ? plugins : []).flatMap((p) => (Array.isArray(p?.rules) ? p.rules : []).filter(into).map((r) => ({ from: String(p.id), label: label(r) }))),
  ];
}

/**
 * What a plugin's row says of its screen (plugin-admin-ui.md §6), from GET /api/plugins's row (its
 * adminUi: label, who, drafts): the line of what it adds and who opens it (segments, its label apart),
 * the drafts it writes (or null), the mark 「スクリプトで動く画面」, and, where the plugin is on, either
 * the way to open it or why it cannot be opened here (`cannot`; §4.1: not among the screens the server
 * gives, as behind a front; §1.5: not a secure context). `where`: { listed: the ids GET /api/plugin-ui
 * gave, secure: the page's isSecureContext }; without it, never opened. Null for a plugin without a screen.
 */
export function screenRow(plugin, where = {}) {
  const ui = plugin?.adminUi;
  if (!ui || typeof plugin.id !== 'string' || !PLUGIN_ID.test(plugin.id)) return null;
  const who = { admin: words('plugin-ui.row.who.admin'), publish: words('plugin-ui.row.who.publish'), edit: words('plugin-ui.row.who.edit') }[ui.who] ?? words('plugin-ui.row.who.admin');
  const name = typeof plugin.name === 'string' && plugin.name !== '' ? plugin.name : plugin.id;
  const on = plugin.state === 'on';
  const listed = Array.isArray(where.listed) && where.listed.includes(plugin.id);
  const opens = on && listed && where.secure === true;
  return {
    line: segmentsOf(wordsParts('plugin-ui.row.screen', { label: apart(ui.label), who })),
    drafts: ui.drafts === true ? words('plugin-ui.row.drafts') : null,
    mark: words('plugin-ui.row.mark'),
    open: opens ? { href: `plugin-ui.html#id=${plugin.id}`, text: words('plugin-ui.row.open'), aria: words('plugin-ui.row.open-aria', { name }) } : null,
    cannot: !on || opens || where.listed === undefined ? null : where.secure !== true ? words('plugin-ui.row.cannot-https') : words('plugin-ui.row.cannot'),
  };
}

/**
 * The line of a screen's plugin row naming the form rules that copy into its types (§2.4 の 2), from
 * rulesInto()'s list, as segments (each rule's and plugin's name apart); `plugins` (GET /api/plugins's
 * rows) give the other plugins' names. Null for none.
 */
export function rulesIntoWords(list, plugins) {
  if (!Array.isArray(list) || list.length === 0) return null;
  const nameOfPlugin = (id) => (Array.isArray(plugins) ? plugins : []).find((p) => p?.id === id)?.name || id;
  const named = list.flatMap((r, i) => [
    ...(i > 0 ? [{ text: words('plugin-ui.row.rule-separator') }] : []),
    ...segmentsOf(r.from === 'site' ? wordsParts('plugin-ui.row.rule-site', { label: apart(r.label) }) : wordsParts('plugin-ui.row.rule-plugin', { plugin: apart(nameOfPlugin(r.from)), label: apart(r.label) })),
  ]);
  return segmentsOf(wordsParts('plugin-ui.row.rules-into', { rules: named }));
}

// A refusal from the server, as the plugin is told it: its reason and words, nothing else of the answer.
const told = (res, fallback) => refusal(typeof res?.reason === 'string' ? res.reason : 'failed', typeof res?.message === 'string' && res.message !== '' ? res.message : fallback);

/**
 * What the plugin is given back for a fetch's answer (`res`, the API's JSON, or a refusal in that form):
 * { ok: true, value } with fixed fields only, or a refusal. Of a list, the plan's type's things (at most
 * LIST_MAX): id, key, title, published. Of a thing: id, type, key, values, tr, revision, published,
 * changed. Of a save: revision. Of a thing made: id, key, revision.
 */
export function answerOf(op, plan, res) {
  if (!res || res.ok !== true) {
    if (op === 'entries.saveDraft' && res?.reason === 'conflict') {
      return { ...refusal('conflict', words('plugin-ui.refused.conflict')), revision: Number.isSafeInteger(res?.draft?.revision) ? res.draft.revision : null };
    }
    return told(res, op.startsWith('entries.') && OPS[op] === 'write' ? words('plugin-ui.refused.save-failed') : words('plugin-ui.refused.read-failed'));
  }
  switch (op) {
    case 'entries.list': {
      const rows = Array.isArray(res.entries) ? res.entries : [];
      return { ok: true, value: rows.filter((e) => e && e.type === plan.type).slice(0, LIST_MAX).map((e) => ({ id: String(e.id), key: String(e.key), title: String(e.title ?? ''), published: e.published === true })) };
    }
    case 'entries.get': {
      const source = res.draft?.source;
      return { ok: true, value: { id: plan.thing, type: plan.type, key: plan.key, values: decode(source) ?? {}, tr: decodeTr(source), revision: Number.isSafeInteger(res.draft?.revision) ? res.draft.revision : null, published: res.published !== null && res.published !== undefined && res.published !== false, changed: res.unpublishedChanges === true } };
    }
    case 'entries.saveDraft':
      return { ok: true, value: { revision: Number.isSafeInteger(res.revision) ? res.revision : null } };
    case 'entries.create':
      return { ok: true, value: { id: plan.thing, key: plan.key, revision: Number.isSafeInteger(res.draft?.revision) ? res.draft.revision : null } };
    default:
      return refusal('unknown-op', words('plugin-ui.refused.unknown-op'));
  }
}
