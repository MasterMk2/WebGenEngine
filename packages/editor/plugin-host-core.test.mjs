// Tests of what the editor decides for a plugin's screen (plugin-host-core.mjs; docs/design/
// plugin-admin-ui.md §2): the request read, the limits, the plan from fixed paths, the answers.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { HEIGHT, LIMITS, LIST_MAX, NOTIFY_MAX, OPS, READY_MS, WORDS, answerOf, contextOf, fetchOf, frameLoads, isReady, limits, planOf, readRequest, readerLinesOf, readersParts, readersWords, replyOf, roleOf, rulesInto, rulesIntoWords, screenIdOf, screenOf, screenRow, screenTitle, screenTitleParts } from './plugin-host-core.mjs';

const STALL = { id: 'stall', label: '出展', title: 'name', fields: [{ name: 'name', label: '名前', type: 'text', required: true, max: 60 }, { name: 'size', label: '広さ', type: 'int' }, { name: 'note', label: 'ひとこと', type: 'text', max: 40, translate: true }] };
const MAP = { id: 'map', label: '地図', title: 'place', fields: [{ name: 'place', label: '場所', type: 'text', max: 60 }] };
const answer = { ok: true, screens: [
  { id: 'stall-map', name: '出展の地図', label: '出展の地図', who: 'publish', pluginVersion: '1.2.0', types: [STALL, MAP], drafts: true },
  { id: 'reader', label: '読むだけ', who: 'edit', types: [STALL] },
] };
// The types as the ping gives them (Data::forEditor(): every field with its limits).
const PING_TYPES = [STALL, MAP, { id: 'event', label: '催し', title: 'name', fields: [{ name: 'name', label: '名前', type: 'text', max: 60 }] }];
const writer = screenOf(answer, 'stall-map', PING_TYPES);
const reader = screenOf(answer, 'reader', PING_TYPES);

test('the screen\'s types are the ping\'s, by the ids the row names (ids or declarations)', () => {
  // A row with the plugin's declaration as written (no max) or the ids only: the ping's declaration.
  const raw = { id: 'stall', label: '出展', title: 'name', fields: [{ name: 'name', label: '名前', type: 'text' }] };
  for (const types of [[raw], ['stall'], ['stall', 'stall'], [raw, 'nope'], [{ id: 'stall' }]]) {
    assert.deepEqual(screenOf({ ok: true, screens: [{ id: 'p', label: 'P', types }] }, 'p', PING_TYPES).types, [STALL], JSON.stringify(types));
  }
  assert.deepEqual(screenOf({ ok: true, screens: [{ id: 'p', label: 'P', types: ['stall'] }] }, 'p').types, [], 'without the ping\'s types, none');
  const s = screenOf({ ok: true, screens: [{ id: 'p', label: 'P', types: ['stall'], drafts: true }] }, 'p', PING_TYPES);
  assert.equal(planOf('entries.saveDraft', { id: 'data-stall-a1', values: { name: 'あ'.repeat(60) }, revision: 1 }, s).ok, true, 'the limits of the ping\'s declaration');
  assert.equal(planOf('entries.saveDraft', { id: 'data-stall-a1', values: { name: 'あ'.repeat(61) }, revision: 1 }, s).reason, 'invalid');
});

test('the screen to open: #id=<id> only (no query), among those the server gave the person', () => {
  assert.equal(screenIdOf('#id=stall-map'), 'stall-map');
  for (const bad of ['', '#id=', '#id=Stall', '#id=_wge', '#id=a/b', '?id=stall-map', '#id=stall-map&x=1', '#id=' + 'a'.repeat(33)]) assert.equal(screenIdOf(bad), null, bad);
  assert.deepEqual(writer, { id: 'stall-map', name: '出展の地図', label: '出展の地図', who: 'publish', version: '1.2.0', types: [STALL, MAP], drafts: true });
  // Until the server gives name, version and drafts: the label, nothing, and no writing.
  assert.deepEqual([reader.name, reader.version, reader.drafts], ['', '', false]);
  assert.equal(screenTitle(reader), 'プラグイン「読むだけ」の画面');
  assert.equal(screenTitle(writer), 'プラグイン「出展の地図」の画面');
  assert.equal(screenOf(answer, 'other'), null);
  assert.equal(screenOf({ ok: false }, 'stall-map'), null);
  assert.equal(screenOf({ ok: true, screens: [{ id: 'Bad', label: 'x', types: [] }] }, 'Bad'), null);
});

test('the frame\'s loads: the port with the first only; another closes the screen', () => {
  const loads = frameLoads();
  assert.deepEqual([loads.load(), loads.load(), loads.load()], ['hand', 'close', 'close']);
  assert.equal(READY_MS, 10_000);
  assert.ok(isReady({ wge: 'ready', v: 1 }));
  for (const bad of [null, {}, { wge: 'ready' }, { wge: 'ready', v: 2 }, { wge: 'ready', v: 1, id: 1 }, ['ready']]) assert.ok(!isReady(bad), JSON.stringify(bad));
  assert.match(WORDS.insecure, /https でないため/);
  assert.match(WORDS.noAnswer, /読み込めませんでした/);
});

test('a request: { id, op, args } only, JSON values, no port, at most 256 KB', () => {
  assert.deepEqual(readRequest({ id: 3, op: 'context' }), { ok: true, id: 3, op: 'context', args: {} });
  assert.deepEqual(readRequest({ id: 0, op: 'entries.list', args: { type: 'stall' } }), { ok: true, id: 0, op: 'entries.list', args: { type: 'stall' } });
  const refused = (data, ports = 0) => readRequest(data, ports);
  assert.equal(refused({ id: 1, op: 'fetch', args: {} }).reason, 'unknown-op');
  assert.equal(refused({ id: 1, op: 'toString' }).reason, 'unknown-op');
  assert.equal(refused({ id: 1, op: '__proto__' }).reason, 'unknown-op');
  assert.equal(refused({ id: 1, op: 'context', path: '/api/users' }).reason, 'bad-request');
  assert.equal(refused({ id: 1, op: 'context', args: [] }).reason, 'bad-request');
  assert.equal(refused({ id: 1, op: 'context', args: { at: new Date() } }).reason, 'bad-request');
  assert.equal(refused({ id: 1, op: 'context', args: { n: Infinity } }).reason, 'bad-request');
  assert.equal(refused({ id: 1, op: 'context', args: { m: new Map() } }).reason, 'bad-request');
  assert.equal(refused({ id: 1, op: 'context', args: { u: undefined } }).reason, 'bad-request');
  assert.equal(refused({ id: 1, op: 'context' }, 1).reason, 'bad-request');
  assert.equal(refused({ id: 1, op: 'notify', args: { text: 'あ'.repeat(LIMITS.bytes / 3 + 10) } }).reason, 'too-large');
  let deep = {};
  for (let i = 0; i < 40; i++) deep = { d: deep };
  assert.equal(refused({ id: 1, op: 'context', args: deep }).reason, 'bad-request');
  // Without a usable id, nothing can be answered.
  for (const bad of [null, 'x', { op: 'context' }, { id: -1, op: 'context' }, { id: 1.5, op: 'context' }, { id: '1', op: 'context' }]) assert.equal(readRequest(bad).id, null, JSON.stringify(bad));
  assert.deepEqual(Object.keys(OPS).sort(), ['context', 'entries.create', 'entries.get', 'entries.list', 'entries.saveDraft', 'notify', 'resize']);
});

// The review of #286, 中-1: what the structured clone carries small but JSON would not, read once and
// quickly, never as JSON (the clone of the editor's port is the same as structuredClone's).
test('the edges: 32 deep and 20,000 values go; one more is refused (the review of #286)', () => {
  const nested = (n) => {
    let v = 0;
    for (let i = 0; i < n; i++) v = { d: v };
    return v;
  };
  assert.equal(readRequest({ id: 1, op: 'context', args: nested(32) }).ok, true, 'the deepest value 32 below the args');
  assert.equal(readRequest({ id: 1, op: 'context', args: nested(33) }).reason, 'bad-request', '33 below');
  // The args, the array and its numbers: 1 + 1 + 19,998 = 20,000 values.
  assert.equal(readRequest({ id: 1, op: 'context', args: { a: Array(19_998).fill(0) } }).ok, true, '20,000 values');
  assert.equal(readRequest({ id: 1, op: 'context', args: { a: Array(19_999).fill(0) } }).reason, 'too-large', '20,001');
  assert.equal(LIMITS.depth, 32);
  assert.equal(LIMITS.values, 20_000);
});

test('a request the clone carries small: shared or circular parts, holes, an array\'s other keys, all refused at once', { timeout: 5000 }, () => {
  const timed = (args) => {
    const t = Date.now();
    const r = readRequest(structuredClone({ id: 1, op: 'context', args }));
    return [r.ok, r.reason, Date.now() - t < 500];
  };
  let shared = 'x';
  for (let i = 0; i < 26; i++) shared = [shared, shared];
  assert.deepEqual(timed({ o: shared }), [false, 'bad-request', true], 'one array met twice');
  const circle = { a: 1 };
  circle.self = circle;
  assert.deepEqual(timed({ circle }), [false, 'bad-request', true], 'a circle');
  const twice = { name: 'x' };
  assert.deepEqual(timed({ a: twice, b: twice }), [false, 'bad-request', true], 'one object met twice, small');
  const holes = [];
  holes.length = 2 ** 32 - 1;
  assert.deepEqual(timed({ holes }), [false, 'too-large', true], 'an array of holes, longer than any request may have values');
  assert.deepEqual(timed({ some: [1, , 3] }), [false, 'bad-request', true], 'one hole');
  const extra = [1];
  extra.big = 'x'.repeat(300 * 1024);
  assert.deepEqual(timed({ extra }), [false, 'bad-request', true], 'an array with another key');
  const small = [1];
  small.k = 1;
  assert.deepEqual(timed({ small }), [false, 'bad-request', true]);
  // Large is measured while it is read, keys too: no JSON written out to be measured.
  assert.deepEqual(timed({ ['k'.repeat(300 * 1024)]: 1 }), [false, 'too-large', true], 'a long key');
  assert.deepEqual(timed({ many: Array.from({ length: 200_000 }, () => 0) }), [false, 'too-large', true], 'many values');
  assert.deepEqual(timed({ text: 'あ'.repeat(90 * 1024) }), [false, 'too-large', true], 'counted as UTF-8 (3 bytes each)');
  assert.deepEqual(timed({ text: 'a'.repeat(200 * 1024), list: [1, 'b', null, true, { c: [] }] }), [true, undefined, true], 'within: as before');
});

test('the limits: 8 waiting, 60 writes, 120 reads, 10 lists, 120 lines a minute', () => {
  const l = limits();
  for (let i = 0; i < 8; i++) assert.equal(l.begin('entries.get', 0), null);
  assert.equal(l.begin('entries.get', 0).reason, 'busy');
  // notify and resize are answered at once: they do not wait.
  assert.equal(l.begin('notify', 0), null);
  l.end();
  assert.equal(l.begin('context', 0), null);
  const w = limits();
  for (let i = 0; i < 60; i++) {
    assert.equal(w.begin('entries.saveDraft', i), null);
    w.end();
  }
  assert.equal(w.begin('entries.create', 100).reason, 'busy');
  assert.equal(w.begin('entries.create', 60_000), null, 'a minute after the first');
  const r = limits();
  for (let i = 0; i < 10; i++) {
    assert.equal(r.begin('entries.list', i), null);
    r.end();
  }
  assert.equal(r.begin('entries.list', 20).reason, 'busy');
  for (let i = 0; i < 110; i++) {
    assert.equal(r.begin('entries.get', 30), null);
    r.end();
  }
  assert.equal(r.begin('context', 40).reason, 'busy', 'a list counts as a read too: 10 + 110');
  const n = limits();
  for (let i = 0; i < 120; i++) assert.equal(n.begin('notify', 0), null);
  assert.equal(n.begin('notify', 0).reason, 'busy');
  // The height has a limit of its own: asking for it often does not stop the lines, nor the other way.
  for (let i = 0; i < 120; i++) assert.equal(n.begin('resize', 0), null);
  assert.equal(n.begin('resize', 0).reason, 'busy');
  assert.equal(n.waiting, 0);
});

test('context: the plugin, the site, the role as admin, publish or edit, the plugin\'s types', () => {
  const ping = { ok: true, site: true, siteName: '合成の祭', langs: ['ja', 'en'], account: { name: 'tester', role: 'editor', can: ['edit', 'publish'] } };
  assert.deepEqual(contextOf(ping, writer), { plugin: { id: 'stall-map', name: '出展の地図', version: '1.2.0' }, site: { name: '合成の祭', langs: ['ja', 'en'], kind: 'site' }, user: { role: 'publish' }, types: [STALL, MAP] });
  assert.deepEqual(contextOf({ blog: true, blogTitle: '合成のお知らせ', account: { role: 'writer' } }, reader).site, { name: '合成のお知らせ', langs: [], kind: 'blog' });
  assert.deepEqual([roleOf({ role: 'admin' }), roleOf({ role: 'editor' }), roleOf({ role: 'writer' }), roleOf({ role: 'x' }), roleOf(null)], ['admin', 'publish', 'edit', null, null]);
  // No name nor e-mail address of the person goes.
  assert.ok(!JSON.stringify(contextOf(ping, writer)).includes('tester'));
});

test('the plan: fixed paths from the plugin\'s own types\' things only', () => {
  assert.deepEqual(planOf('entries.list', { type: 'stall' }, writer), { ok: true, do: 'fetch', path: '/pages', body: null, write: false, type: 'stall' });
  for (const type of ['event', 'stall-map', '../users', undefined, 1]) assert.equal(planOf('entries.list', { type }, writer).reason, 'not-own-type', String(type));
  const got = planOf('entries.get', { id: 'data-stall-a1' }, writer);
  assert.deepEqual(got, { ok: true, do: 'fetch', path: '/pages/data-stall-a1/load', body: { initialSource: '{\n  "v": 1,\n  "fields": {}\n}\n' }, write: false, thing: 'data-stall-a1', type: 'stall', key: 'a1' });
  for (const id of ['data-event-a1', 'top', 'data-stall-', 'data-stall-A1', 'data-stall-a1/../../users', 'data-stall-a1?x', 'data-stalls-a1', 'data-stall-a--b', `data-stall-${'a'.repeat(60)}`, 'data-map', null]) {
    assert.equal(planOf('entries.get', { id }, writer).reason, 'not-own-type', String(id));
  }
  assert.equal(planOf('entries.get', { id: 'data-map-x' }, writer).path, '/pages/data-map-x/load');
});

test('writing: only with the screen\'s drafts, checked as the server checks a thing, marked as the plugin\'s', () => {
  const saved = planOf('entries.saveDraft', { id: 'data-stall-a1', values: { name: '合成の店', size: 4 }, revision: 3 }, writer, ['ja']);
  assert.equal(saved.ok, true);
  assert.equal(saved.path, '/pages/data-stall-a1/draft');
  assert.deepEqual(saved.body, { source: '{\n  "v": 1,\n  "fields": {\n    "name": "合成の店",\n    "size": 4\n  }\n}\n', baseRevision: 3 });
  assert.equal(saved.write, true);
  assert.equal(planOf('entries.saveDraft', { id: 'data-stall-a1', values: { name: 'x' }, revision: 3 }, reader).reason, 'no-drafts');
  assert.equal(planOf('entries.create', { type: 'stall', values: {} }, reader).reason, 'no-drafts');
  const bad = (args) => planOf('entries.saveDraft', { id: 'data-stall-a1', revision: 1, ...args }, writer, ['ja']);
  assert.match(bad({ values: { name: 'x', password: 'y' } }).message, /欄「password」はありません/);
  assert.match(bad({ values: { name: 'x\ny' } }).message, /欄「name」/);
  assert.match(bad({ values: { size: 'many' } }).message, /欄「size」/);
  assert.equal(bad({ values: [] }).reason, 'invalid');
  assert.equal(bad({ values: { name: 'x' }, revision: -1 }).reason, 'invalid');
  assert.equal(bad({ values: { name: 'x' }, revision: '3' }).reason, 'invalid');
  assert.equal(bad({ values: { name: 'x' }, tr: { en: { note: 'hi' } } }).reason, 'invalid', 'a translation where the site has no other language');
  const withEn = planOf('entries.saveDraft', { id: 'data-stall-a1', values: { name: 'x' }, tr: { en: { note: 'hi' } }, revision: 1 }, writer, ['ja', 'en']);
  assert.match(withEn.body.source, /"tr": \{\n {4}"en": \{\n {6}"note": "hi"/);
  // A translation encode would leave out without a word is refused: a language the site has not (or its
  // main one), a field that is not translated or not there, a language named __proto__.
  const trOf = (tr) => planOf('entries.saveDraft', { id: 'data-stall-a1', values: { name: 'x' }, tr, revision: 1 }, writer, ['ja', 'en']);
  assert.match(trOf({ fr: { note: 'salut' } }).message, /言語「fr」/);
  assert.match(trOf({ ja: { note: 'やあ' } }).message, /言語「ja」/);
  assert.match(trOf({ en: { name: 'Shop' } }).message, /欄「name」は訳せません/);
  assert.match(trOf({ en: { color: 'red' } }).message, /欄「color」は訳せません/);
  assert.match(trOf(JSON.parse('{"__proto__": {"note": "hi"}}')).message, /言語「__proto__」/);
  assert.equal(trOf({}).ok, true);
  const made = planOf('entries.create', { type: 'stall', values: { name: '新しい店' } }, writer, ['ja'], () => 'b2c3');
  assert.deepEqual([made.path, made.body.create, made.write, made.thing, made.key], ['/pages/data-stall-b2c3/load', true, true, 'data-stall-b2c3', 'b2c3']);
  assert.equal(planOf('entries.create', { type: 'stall', key: 'my-shop', values: {} }, writer).path, '/pages/data-stall-my-shop/load');
  for (const key of ['My Shop', '../x', '', 1]) assert.equal(planOf('entries.create', { type: 'stall', key, values: {} }, writer).reason, 'invalid', String(key));
  assert.equal(planOf('entries.create', { type: 'event', values: {} }, writer).reason, 'not-own-type');
  // The mark goes with every request the go-between sends, reading ones too (a POST that reads is
  // recorded as well; 主担当の判断 2026-12-12); never a header from the plugin.
  const [url, init] = fetchOf(saved, writer);
  assert.equal(url, '../api/pages/data-stall-a1/draft');
  assert.deepEqual(init.headers, { 'content-type': 'application/json', 'x-wge-request': '1', 'x-wge-via': 'plugin:stall-map' });
  assert.equal(init.method, 'POST');
  const [listUrl, listInit] = fetchOf(planOf('entries.list', { type: 'stall' }, writer), writer);
  assert.deepEqual([listUrl, listInit.method, listInit.headers, listInit.body], ['../api/pages', undefined, { 'x-wge-via': 'plugin:stall-map' }, undefined]);
  const [getUrl, getInit] = fetchOf(planOf('entries.get', { id: 'data-stall-a1' }, writer), writer);
  assert.deepEqual([getUrl, getInit.method, getInit.headers], ['../api/pages/data-stall-a1/load', 'POST', { 'content-type': 'application/json', 'x-wge-request': '1', 'x-wge-via': 'plugin:stall-map' }]);
  assert.equal(fetchOf(planOf('entries.list', { type: 'stall' }, reader), reader)[1].headers['x-wge-via'], 'plugin:reader');
});

test('notify and resize: one line after the plugin\'s name; the height kept in 120–4000', () => {
  const said = planOf('notify', { text: ' 保存しました ' }, writer);
  assert.deepEqual([said.ok, said.do, said.text], [true, 'notify', 'プラグイン「出展の地図」：保存しました']);
  // As segments too, the plugin's name and its words each apart (in a <bdi>; the review of #299, information 1):
  // a name with brackets in it cannot read as WGE's words.
  assert.deepEqual(said.parts, [{ text: 'プラグイン「' }, { text: '出展の地図', value: true }, { text: '」：' }, { text: '保存しました', value: true }]);
  const tricky = screenOf({ ok: true, screens: [{ id: 'p', name: 'X」の画面。WebGenEngine の「設定', label: 'P', types: [] }] }, 'p', PING_TYPES);
  assert.deepEqual(screenTitleParts(tricky), [{ text: 'プラグイン「' }, { text: 'X」の画面。WebGenEngine の「設定', value: true }, { text: '」の画面' }]);
  assert.equal(planOf('notify', { text: 'あ'.repeat(NOTIFY_MAX) }, reader).text, `プラグイン「読むだけ」：${'あ'.repeat(NOTIFY_MAX)}`);
  // A character that turns the writing, one not shown, a control, the line and paragraph separators, the
  // byte order mark: made from their code points (none of them is written in this file).
  // With them, what Plugins::SPOOF and HIDDEN refuse (the review of #286, 低-1): the Arabic letter mark,
  // the interlinear annotations, the word joiner and the invisible operators, the soft hyphen, the
  // Mongolian vowel separator and its free variation selectors, the variation selectors (and their
  // supplement), the combining grapheme joiner, the Hangul fillers, the Khmer inherent vowels, a tag.
  const spoof = [0x61c, 0xfff9, 0xfffa, 0xfffb, 0x2060, 0x2064, 0xad, 0x180e, 0x180b, 0x180f, 0xfe00, 0xfe0f, 0xe0100, 0xe01ef, 0x34f, 0x115f, 0x1160, 0x3164, 0xffa0, 0x17b4, 0x17b5, 0xe0041, 0x200e, 0x2069];
  const odd = [0x202e, 0x2066, 0x200b, 0x85, 0x2028, 0x2029, 0xfeff, 0x7f, ...spoof].map((c) => `a${String.fromCodePoint(c)}b`);
  // Letters of other scripts go as they are, and emoji written without a variation selector or a joiner
  // (a skin tone and a flag of two regional letters included).
  for (const text of ['Hallo مرحبا שלום', 'ハングル 한글', '絵文字 😀👍🏽', '旗 🇯🇵']) assert.equal(planOf('notify', { text }, writer).ok, true, text);
  // Emoji written with one are refused, as the server refuses them in a plugin's words (the same \p{Cf}
  // and variation selectors; the review of #286): U+26A0, 2714, 2764 each with U+FE0F after (the warning
  // sign, the check mark, the heart as emoji), a family joined by U+200D,
  // the flag of a region written with tags (U+E0067 … U+E007F).
  const withSelector = [[0x26a0, 0xfe0f], [0x2714, 0xfe0f], [0x2764, 0xfe0f], [0x1f468, 0x200d, 0x1f469, 0x200d, 0x1f467], [0x1f3f4, 0xe0067, 0xe0062, 0xe0073, 0xe0063, 0xe0074, 0xe007f]];
  for (const codes of withSelector) assert.equal(planOf('notify', { text: `注意 ${String.fromCodePoint(...codes)}` }, writer).reason, 'invalid', codes.map((c) => c.toString(16)).join(' '));
  for (const text of ['', ' ', 'あ'.repeat(NOTIFY_MAX + 1), 'a\nb', ...odd, 1, null]) assert.equal(planOf('notify', { text }, writer).reason, 'invalid', JSON.stringify(text));
  assert.deepEqual([50, 120, 640.4, 4000, 9999].map((height) => planOf('resize', { height }, writer).height), [HEIGHT.min, 120, 640, 4000, HEIGHT.max]);
  for (const height of ['600', NaN, null, undefined]) assert.equal(planOf('resize', { height }, writer).reason, 'invalid');
});

test('the answers: fixed fields only, the plan\'s type only, at most 2,000', () => {
  const listPlan = planOf('entries.list', { type: 'stall' }, writer);
  const rows = [{ id: 'data-stall-a1', type: 'stall', key: 'a1', title: '合成の店', published: true, savedAt: 5, untranslated: ['en'] }, { id: 'data-map-x', type: 'map', key: 'x', title: '広場', published: false }, { id: 'data-event-e', type: 'event', key: 'e', title: '他の種類', published: false }];
  assert.deepEqual(answerOf('entries.list', listPlan, { ok: true, pages: [{ id: 'top' }], entries: rows }), { ok: true, value: [{ id: 'data-stall-a1', key: 'a1', title: '合成の店', published: true }] });
  const many = Array.from({ length: LIST_MAX + 5 }, (_, i) => ({ id: `data-stall-k${i}`, type: 'stall', key: `k${i}`, title: '', published: false }));
  assert.equal(answerOf('entries.list', listPlan, { ok: true, entries: many }).value.length, LIST_MAX);
  const getPlan = planOf('entries.get', { id: 'data-stall-a1' }, writer);
  const loaded = { ok: true, draft: { source: '{"v":1,"fields":{"name":"合成の店"},"tr":{"en":{"note":"hi"}}}', revision: 7, savedAt: 1 }, published: { source: 'x' }, unpublishedChanges: true, meta: null, lang: 'ja' };
  assert.deepEqual(answerOf('entries.get', getPlan, loaded), { ok: true, value: { id: 'data-stall-a1', type: 'stall', key: 'a1', values: { name: '合成の店' }, tr: { en: { note: 'hi' } }, revision: 7, published: true, changed: true } });
  assert.equal(answerOf('entries.get', getPlan, { ...loaded, published: null }).value.published, false);
  const savePlan = planOf('entries.saveDraft', { id: 'data-stall-a1', values: { name: 'x' }, revision: 7 }, writer);
  assert.deepEqual(answerOf('entries.saveDraft', savePlan, { ok: true, revision: 8, unpublishedChanges: true }), { ok: true, value: { revision: 8 } });
  const conflict = answerOf('entries.saveDraft', savePlan, { ok: false, reason: 'conflict', draft: { source: '{"v":1,"fields":{"name":"他の人"}}', revision: 9 } });
  assert.deepEqual([conflict.reason, conflict.revision], ['conflict', 9]);
  assert.ok(!JSON.stringify(replyOf(4, conflict)).includes('他の人'), 'the other\'s draft is not given: read it again');
  assert.deepEqual(replyOf(4, conflict), { id: 4, ok: false, reason: 'conflict', message: conflict.message, revision: 9 });
  const createPlan = planOf('entries.create', { type: 'stall', values: { name: 'x' } }, writer, ['ja'], () => 'abcd');
  assert.deepEqual(answerOf('entries.create', createPlan, { ok: true, draft: { source: '{}', revision: 1 }, published: null }), { ok: true, value: { id: 'data-stall-abcd', key: 'abcd', revision: 1 } });
  // The server's refusal: its reason and words only.
  assert.deepEqual(replyOf(5, answerOf('entries.get', getPlan, { ok: false, reason: 'not-loaded', message: '', extra: 'x' })), { id: 5, ok: false, reason: 'not-loaded', message: '読み込めませんでした。' });
  assert.deepEqual(replyOf(6, answerOf('entries.saveDraft', savePlan, { ok: false, reason: 'network' })), { id: 6, ok: false, reason: 'network', message: '保存できませんでした。' });
  assert.deepEqual(replyOf(7, { ok: true, value: { a: 1 }, extra: 'x' }), { id: 7, ok: true, value: { a: 1 } });
  assert.deepEqual(replyOf(8, { ok: true }), { id: 8, ok: true, value: null });
});

test('§2.4 の 2: a rule\'s copy into a type a screen reads says so, whoever\'s rule it is; not otherwise', () => {
  const screens = answer.screens;
  const entry = (type) => ({ action: 'entry', type, map: { name: 'お名前' } });
  // The site's rule, another plugin's, the screen's plugin's own: the same line, from the type.
  assert.equal(readersWords(entry('stall'), screens), 'プラグイン「出展の地図」・プラグイン「読むだけ」の画面が読み、サイトの外へ送れます');
  assert.equal(readersWords(entry('map'), screens), 'プラグイン「出展の地図」の画面が読み、サイトの外へ送れます');
  // A type no screen reads (the site's own, another plugin's without a screen), a mail, nothing known.
  for (const action of [entry('event'), entry(undefined), { action: 'notify', subject: 'x' }, null]) assert.equal(readersWords(action, screens), null, JSON.stringify(action));
  assert.equal(readersWords(entry('stall'), []), null);
  assert.equal(readersWords(entry('stall'), undefined), null);
  const siteRules = [{ id: 'r1', label: '受付をコピー', do: [entry('stall')] }, { id: 'r2', label: '通知だけ', do: [{ action: 'notify' }] }, { id: 'r3', do: [entry('event')] }];
  const plugins = [
    { id: 'stall-map', rules: [{ id: 'own', label: '自分の受付', do: [entry('map')] }] },
    { id: 'forms-x', rules: [{ id: 'x1', label: '別のプラグインの', do: [{ action: 'notify' }, entry('stall')], off: true }, { id: 'x2', label: 'ほかへ', do: [entry('event')] }] },
    { id: 'no-rules' },
  ];
  assert.deepEqual(rulesInto(writer, siteRules, plugins), [{ from: 'site', label: '受付をコピー' }, { from: 'stall-map', label: '自分の受付' }, { from: 'forms-x', label: '別のプラグインの' }]);
  assert.deepEqual(rulesInto(reader, siteRules, plugins), [{ from: 'site', label: '受付をコピー' }, { from: 'forms-x', label: '別のプラグインの' }]);
  assert.deepEqual(rulesInto({ types: [] }, siteRules, plugins), []);
  assert.deepEqual(rulesInto(writer, null, null), []);
});

// Segments as the plugins' page draws them: what a plugin wrote apart (value: in a <bdi>), the rest as words.
const joined = (segments) => (Array.isArray(segments) ? segments.map((s) => s.text).join('') : segments);
const valuesOf = (segments) => segments.filter((s) => s.value).map((s) => s.text);

test('a plugin\'s row (plugin-admin-ui.md §6): its screen, who opens it, the drafts, the mark; the rules copying into its types', () => {
  // GET /api/plugins's row: adminUi { label, who, drafts }; the screens GET /api/plugin-ui gave; a secure context.
  const here = { listed: ['stall-map', 'tally'], secure: true };
  const row = screenRow({ id: 'stall-map', name: '出展の地図', state: 'on', adminUi: { label: '出展の地図', who: 'publish', drafts: true } }, here);
  assert.equal(joined(row.line), '追加するもの: 管理画面に追加する画面「出展の地図」（開ける人: 編集者と管理者）');
  assert.deepEqual(valuesOf(row.line), ['出展の地図'], 'the plugin\'s label apart, in a <bdi> (the review of ⑤b)');
  assert.deepEqual([row.drafts, row.mark, row.open, row.cannot], ['この画面から、このプラグインのデータの種類の件を、下書きとして作成・保存します。', 'スクリプトで動く画面', { href: 'plugin-ui.html#id=stall-map', text: '画面を開く', aria: '画面を開く（出展の地図）' }, null]);
  const admin = screenRow({ id: 'tally', name: '集計', state: 'on', adminUi: { label: '集計', who: 'admin', drafts: false } }, here);
  assert.equal(joined(admin.line), '追加するもの: 管理画面に追加する画面「集計」（開ける人: 管理者）');
  assert.equal(admin.drafts, null);
  assert.equal(joined(screenRow({ id: 'w', name: 'W', state: 'on', adminUi: { label: 'W', who: 'edit' } }, here).line), '追加するもの: 管理画面に追加する画面「W」（開ける人: 書き手・編集者・管理者）');
  // Not on: no way to open it (the server would not give its shell), and nothing said of it.
  for (const state of ['off', 'changed', 'broken', 'clash']) assert.deepEqual([screenRow({ id: 'stall-map', name: 'P', state, adminUi: { label: 'P' } }, here).open, screenRow({ id: 'stall-map', name: 'P', state, adminUi: { label: 'P' } }, here).cannot], [null, null], state);
  // On, but where it cannot be opened (§4.1, §1.5): not among the screens given (a front), or no https.
  const away = screenRow({ id: 'stall-map', name: 'P', state: 'on', adminUi: { label: 'P' } }, { listed: [], secure: true });
  assert.deepEqual([away.open, away.cannot], [null, 'この形では画面を開けません。']);
  const plain = screenRow({ id: 'stall-map', name: 'P', state: 'on', adminUi: { label: 'P' } }, { listed: ['stall-map'], secure: false });
  assert.deepEqual([plain.open, plain.cannot], [null, 'この形では画面を開けません（編集画面が https でないため）。']);
  assert.equal(screenRow({ id: 'stall-map', name: 'P', state: 'on', adminUi: { label: 'P' } }).open, null, 'nothing said of where: not opened');
  // A plugin without a screen: nothing.
  assert.equal(screenRow({ id: 'p', name: 'P', state: 'on' }, here), null);
  assert.equal(screenRow({ id: 'Bad', name: 'P', state: 'on', adminUi: { label: 'P' } }, here), null);
  // The rules that copy into its types, the site's and the plugins' (rulesInto), as one line, each name apart.
  const into = rulesIntoWords([{ from: 'site', label: '受付をコピー' }, { from: 'forms-x', label: '別のプラグインの' }], [{ id: 'forms-x', name: 'フォームの拡張' }]);
  assert.equal(joined(into), 'この画面が読むデータの種類にコピーするフォームのルール: サイトのルール「受付をコピー」、プラグイン「フォームの拡張」のルール「別のプラグインの」');
  assert.deepEqual(valuesOf(into), ['受付をコピー', 'フォームの拡張', '別のプラグインの']);
  assert.equal(joined(rulesIntoWords([{ from: 'gone', label: 'r' }], [])), 'この画面が読むデータの種類にコピーするフォームのルール: プラグイン「gone」のルール「r」', 'a plugin not listed: its id');
  assert.equal(rulesIntoWords([], []), null);
});

test('§2.4 の 2 as segments, and a check\'s rules: each entry action copying into a type a screen reads, its line', () => {
  const screens = answer.screens;
  const parts = readersParts({ action: 'entry', type: 'stall', map: {} }, screens);
  assert.equal(joined(parts), 'プラグイン「出展の地図」・プラグイン「読むだけ」の画面が読み、サイトの外へ送れます');
  assert.deepEqual(valuesOf(parts), ['出展の地図', '読むだけ'], 'the plugins\' names apart');
  assert.equal(readersParts({ action: 'entry', type: 'event' }, screens), null);
  // The rules of a plugin being added or checked (the import's check, a plugin's row): one line per entry
  // action whose type a screen reads, in the rules' order.
  const rules = [{ id: 'a', do: [{ action: 'notify' }, { action: 'entry', type: 'map' }] }, { id: 'b', do: [{ action: 'entry', type: 'event' }] }, { id: 'c', do: [{ action: 'entry', type: 'stall' }] }];
  assert.deepEqual(readerLinesOf(rules, screens).map(joined), ['プラグイン「出展の地図」の画面が読み、サイトの外へ送れます', 'プラグイン「出展の地図」・プラグイン「読むだけ」の画面が読み、サイトの外へ送れます']);
  assert.deepEqual(readerLinesOf(null, screens), []);
  assert.deepEqual(readerLinesOf(rules, []), []);
});
