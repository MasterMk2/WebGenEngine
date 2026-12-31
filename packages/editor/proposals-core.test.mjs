// Tests for what an AI agent's waiting change shows and sends (docs/design/mcp.md §5.2, proposals-core.mjs).
// Usage: node --test packages/editor/proposals-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { doneWords, lookOf, readProposals, readsOf, refusalWords } from './proposals-core.mjs';

const read = (name) => JSON.parse(readFileSync(new URL(`../source/${name}`, import.meta.url), 'utf8'));
const schema = read('schema.json');
const defaults = read('theme.default.json');
const hash = 'a'.repeat(64);
const settings = {
  wge: 1, ok: true, hash, kind: 'site-blog', kinds: ['site-blog'], published: true, fixed: ['nameEn'],
  settings: { name: '合成の祭', nameEn: 'Fest', nameJa: '', langs: 'ja,en', icon: '', image: '/media/a.png', pageType: '', blogTitle: '日記', verification: 'abc', analytics: '', tagManager: 'GTM-ABC', timeZone: 'Asia/Tokyo' },
};
const theme = { wge: 1, ok: true, hash, theme: { ...defaults, decor: { shadow: 'none' } }, default: defaults };
const one = (kind, wanted, more = {}) => ({ id: 7, kind, wanted, note: '', key: 'Claude', at: 1, ...more });
const look = (p, answers = { '/settings': settings, '/theme': theme }) => lookOf(readProposals({ ok: true, proposals: [p] })[0], answers, schema);

test('read: only the kinds and forms known here; nothing from an older server or a refusal', () => {
  const kept = readProposals({ ok: true, proposals: [
    one('settings', { name: 'x' }), one('users', { name: 'x' }), one('settings', {}), one('settings', { name: 1 }), one('settings', ['x']),
    one('theme', { radius: '1rem' }), one('backup', {}), one('redirects-delete', { from: [] }), one('redirects-delete', { from: ['/a/'] }), one('toString', {}), null,
  ] });
  assert.deepEqual(kept.map((p) => p.kind), ['settings', 'theme', 'backup', 'redirects-delete']);
  assert.deepEqual(readsOf(kept), ['/settings', '/theme']);
  assert.deepEqual(readsOf(kept.slice(2)), []);
  for (const other of [null, { ok: false, reason: 'not-found' }, { ok: true }, { ok: true, proposals: 'x' }]) assert.deepEqual(readProposals(other), []);
});

test('settings: the values now and after; the whole sent as the screen sends it, the operator\'s left out', () => {
  const l = look(one('settings', { name: '合成の祭 2027', image: '', nameEn: 'Other' }));
  assert.deepEqual(l.rows.map((r) => [r.now, r.after]), [['合成の祭', '合成の祭 2027'], ['/media/a.png', '（なし）']]);
  assert.ok(l.rows.every((r) => !['name', 'image'].includes(r.label)), 'by the names the settings\' screen gives them');
  assert.equal(l.send.path, '/settings');
  assert.equal(l.send.body.expectedHash, hash);
  // What was not asked for goes back as it was (Google's IDs too), and what settings.php gives is not sent.
  assert.deepEqual(l.send.body.settings, { name: '合成の祭 2027', nameJa: '', langs: 'ja,en', icon: '', image: '', pageType: '', blogTitle: '日記', verification: 'abc', analytics: '', tagManager: 'GTM-ABC', timeZone: '' });
});

test('settings: a choice is said as the settings\' screen says it', () => {
  const l = look(one('settings', { langs: '', timeZone: 'UTC' }));
  assert.equal(l.rows.length, 2);
  assert.ok(!l.rows[0].now.includes('ja,en') && l.rows[0].after !== '（なし）', JSON.stringify(l.rows[0]));
});

test('theme: each value by its name, its group said where names meet; "" takes one out', () => {
  const l = look(one('theme', { 'color.primary': '#123456', 'space.sm': '0.6rem', radius: '1rem', 'decor.shadow': '', 'fontSize.h1': '3rem' }));
  assert.deepEqual(l.rows.map((r) => [r.now, r.after, r.color]), [
    [defaults.color.primary, '#123456', true], [defaults.space.sm, '0.6rem', false], [defaults.radius, '1rem', false], ['影なし', '（既定）', false], ['（既定）', '3rem', false],
  ]);
  assert.match(l.rows[1].label, /^余白：/);
  assert.equal(l.send.path, '/theme');
  assert.equal(l.send.body.expectedHash, hash);
  assert.equal(l.send.body.theme.color.primary, '#123456');
  assert.equal(l.send.body.theme.fontSize.h1, '3rem');
  assert.equal('decor' in l.send.body.theme, false);
  assert.equal(l.send.body.theme.font.body, defaults.font.body, 'the fonts as they were');
  assert.equal(theme.theme.color.primary, defaults.color.primary, 'what was read is not changed');
  // No theme.json yet: from the default one, as the theme's screen begins.
  const first = look(one('theme', { radius: '1rem' }), { '/theme': { ...theme, theme: null, hash: null } });
  assert.deepEqual([first.send.body.expectedHash, first.send.body.theme.radius, first.send.body.theme.color], [null, '1rem', defaults.color]);
});

test('nothing to press: the values are so already, or could not be read', () => {
  for (const p of [one('settings', { name: '合成の祭' }), one('settings', { nameEn: 'x' }), one('theme', { radius: defaults.radius })]) {
    const l = look(p);
    assert.deepEqual([l.send, l.rows.length, l.problem], [null, 0, '現在の値と同じです。変更するものはありません。'], JSON.stringify(p.wanted));
  }
  const unread = '現在の値を読み込めませんでした。再読み込みしてください。';
  for (const answers of [{}, { '/settings': { ok: false, reason: 'network' } }, { '/settings': { ...settings, problem: 'site.json is not JSON' } }]) {
    const l = look(one('settings', { name: 'x' }), answers);
    assert.deepEqual([l.send, l.problem], [null, unread]);
  }
  assert.equal(lookOf(one('theme', { radius: '1rem' }), { '/theme': theme }, null).problem, unread, 'no schema');
});

test('a backup, and old addresses taken away: what is sent, and that it cannot be undone', () => {
  assert.deepEqual(look(one('backup', {})).send, { path: '/backups', body: {} });
  const l = look(one('redirects-delete', { from: ['/2025/', '/old.html'] }));
  assert.deepEqual([l.lines, l.button, l.send], [['/2025/', '/old.html'], '2 件の転送を削除', { path: '/redirects/delete', body: { from: ['/2025/', '/old.html'] } }]);
  assert.match(l.warn, /元に戻せません/);
});

test('what is said after: done, and each refusal in people\'s words', () => {
  assert.equal(doneWords(one('settings', {}), { ok: true, rewrote: 3 }), '変更し、公開中のページ 3 件に反映しました。');
  assert.equal(doneWords(one('theme', {}), { ok: true, rewrote: 0 }), '変更しました。');
  assert.equal(doneWords(one('backup', {}), { ok: true }), 'バックアップを作成しました。');
  assert.match(refusalWords(one('settings', {}), { ok: false, reason: 'settings-changed' }), /ほかの人が先に変更した/);
  assert.match(refusalWords(one('theme', {}), { ok: false, reason: 'theme-changed' }, schema), /ほかの人が先に変更した/);
  assert.match(refusalWords(one('backup', {}), { ok: false, reason: 'network' }), /応答がありません/);
  for (const [kind, reason] of [['settings', 'site-settings'], ['theme', 'theme-invalid'], ['backup', 'busy'], ['redirects-delete', 'x']]) {
    const text = refusalWords(one(kind, {}), { ok: false, reason }, schema);
    assert.ok(typeof text === 'string' && text !== '', `${kind} ${reason}`);
  }
});
