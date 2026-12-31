// node --test packages/editor/access-keys-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { bearerValue, canIssue, claudeCodeCommand, DAYS, DEFAULT_DAYS, dayLabel, daysLeft, defaultScope, expiresLabel, hintText, keyMeta, keysAbsent, LABEL_MAX, labelProblem, limitNote, mayName, quotedName, scopeChoices, scopeName, SCOPES, shownAbout, sortKeys, stateLine } from './access-keys-core.mjs';

const at = (y, m, d, h = 0, min = 0) => new Date(y, m - 1, d, h, min).getTime();
const DAY = 86_400_000;

test('the scopes: named, offered only as the server lets this person choose, "up to editing drafts" first', () => {
  assert.deepEqual(SCOPES, ['read', 'edit', 'publish']);
  assert.equal(scopeName('read'), '読み取りのみ');
  assert.equal(scopeName('edit'), '下書きの編集まで');
  assert.equal(scopeName('publish'), '公開まで');
  assert.equal(scopeName('admin'), 'admin', 'one this page does not know, as given');
  assert.deepEqual(scopeChoices(['publish', 'read', 'edit']), ['read', 'edit', 'publish'], 'from the least');
  assert.deepEqual(scopeChoices(['read', 'edit']), ['read', 'edit'], 'a writer: no publish');
  assert.deepEqual(scopeChoices(['read', 'admin']), ['read'], 'nothing this page does not know');
  assert.deepEqual(scopeChoices(undefined), []);
  assert.equal(defaultScope(['read', 'edit', 'publish']), 'edit');
  assert.equal(defaultScope(['publish', 'read']), 'read', 'without edit: the least offered');
  assert.equal(defaultScope([]), null);
  assert.deepEqual(DAYS, [30, 90, 365]);
  assert.equal(DEFAULT_DAYS, 90);
});

test('a server without access keys (their ways answer 404) hides the section; any other refusal is said', () => {
  assert.equal(keysAbsent({ wge: 1, ok: false, reason: 'not-found' }), true);
  assert.equal(keysAbsent({ ok: false, reason: 'blocked', status: 404 }), true, 'a front that does not pass the way');
  assert.equal(keysAbsent({ ok: false, reason: 'blocked', status: 403 }), false, 'a WAF: said');
  assert.equal(keysAbsent({ ok: false, reason: 'network' }), false);
  assert.equal(keysAbsent({ ok: true, keys: [] }), false);
  assert.equal(keysAbsent(null), false);
});

test('a key in the list: what it may do, made, ends (the days left when few), last used or not yet', () => {
  const now = at(2026, 12, 18, 9, 0);
  const key = { id: '0123456789abcdef', label: 'Claude Code', scope: 'edit', hint: 'AbC9', createdAt: at(2026, 12, 18, 8, 30), expiresAt: at(2027, 3, 18, 8, 30), lastUsedAt: null };
  assert.equal(keyMeta(key, now), '下書きの編集まで・作成 2026年12月18日・有効期限 2027年3月18日・未使用');
  assert.equal(keyMeta({ ...key, lastUsedAt: at(2026, 12, 18, 10, 5) }, now), '下書きの編集まで・作成 2026年12月18日・有効期限 2027年3月18日・最終使用 2026年12月18日 10:05');
  // One that reads the admins' screens too says so; one from a server before it (no "manage"), or of another value, does not.
  assert.equal(keyMeta({ ...key, scope: 'read', manage: true }, now), '読み取りのみ＋管理者の画面の読み取り・作成 2026年12月18日・有効期限 2027年3月18日・未使用');
  assert.equal(mayName({ scope: 'publish', manage: false }), '公開まで');
  assert.equal(mayName({ scope: 'edit', manage: 'yes' }), '下書きの編集まで');
  assert.equal(shownAbout({ ...key, manage: true }, now), '「Claude Code」・下書きの編集まで＋管理者の画面の読み取り・有効期限 2027年3月18日');
  assert.equal(hintText('AbC9'), 'wge_AbC9…');
  assert.equal(hintText(undefined), 'wge_…');
  assert.equal(dayLabel(at(2027, 1, 5)), '2027年1月5日');
  // Few days left: said; a part of a day counts as one; past: said so (the server drops those from its list).
  assert.equal(expiresLabel(now + 30 * DAY, now), '2027年1月17日');
  assert.equal(expiresLabel(now + 7 * DAY, now), '2026年12月25日（あと 7 日）');
  assert.equal(expiresLabel(now + 2 * 3_600_000, now), '2026年12月18日（あと 1 日）');
  assert.equal(expiresLabel(now - 1, now), '2026年12月18日（期限切れ）');
  assert.equal(daysLeft(now + DAY + 1, now), 2);
  assert.equal(daysLeft(now - DAY, now), 0);
});

test('the list: newest first, then by name; how many of how many; the limit stops the button and says why', () => {
  const keys = [
    { label: 'b', createdAt: 1 },
    { label: 'new', createdAt: 3 },
    { label: 'a', createdAt: 1 },
  ];
  assert.deepEqual(sortKeys(keys).map((k) => k.label), ['new', 'a', 'b']);
  assert.deepEqual(keys.map((k) => k.label), ['b', 'new', 'a'], 'the list given is left as it was');
  assert.deepEqual(sortKeys(null), []);
  assert.equal(stateLine(0, 20), 'まだ発行していません。下で発行すると、AI エージェントを接続できます。');
  assert.equal(stateLine(3, 20), '3 個発行しています（20 個まで）。');
  assert.equal(canIssue(19, 20), true);
  assert.equal(canIssue(20, 20), false);
  assert.equal(limitNote(19, 20), '');
  assert.equal(limitNote(20, 20), '上限の 20 個に達しています。発行するには、使っていないキーを削除してください。');
});

test('a name is checked before it is sent: not empty, 40 characters at most, no control character', () => {
  assert.equal(LABEL_MAX, 40);
  assert.equal(labelProblem('Claude Code'), '');
  assert.equal(labelProblem('  '), '名前を入力してください。');
  assert.equal(labelProblem(undefined), '名前を入力してください。');
  assert.equal(labelProblem('あ'.repeat(40)), '');
  assert.equal(labelProblem('😀'.repeat(40)), '', 'characters, not UTF-16 units');
  assert.equal(labelProblem('a'.repeat(41)), '名前は 40 文字以内で入力してください。');
  assert.match(labelProblem('a\tb'), /^名前に使えない文字/);
  assert.match(labelProblem('a\u007fb'), /^名前に使えない文字/);
  // As the server refuses them (AccessKeys::labelOk): a C1 control, a direction mark, a line separator.
  for (const code of [0x85, 0x200e, 0x202e, 0x2067, 0x2028, 0x2029]) assert.match(labelProblem(`a${String.fromCodePoint(code)}b`), /^名前に使えない文字/, code.toString(16));
  assert.equal(labelProblem('Claude（会社）・テスト'), '');
  // A name that shows as nothing (the review's low 5): spaces of any kind around are trimmed, so one of
  // them alone is empty; invisible characters (format, Cf: zero-width, joiners, the soft hyphen) refused.
  assert.equal(labelProblem('\u3000'), '名前を入力してください。');
  assert.equal(labelProblem('\u00a0\u3000'), '名前を入力してください。');
  for (const code of [0x200b, 0x200d, 0xfeff, 0x00ad, 0x2060]) assert.match(labelProblem(`a${String.fromCodePoint(code)}b`), /^名前に使えない文字/, code.toString(16));
  assert.match(labelProblem('\u200b'), /^名前に使えない文字/, 'a zero-width space alone');
  assert.equal(labelProblem('\u3000合成の鍵\u00a0'), '');
  assert.equal(labelProblem('合成\u3000の鍵'), '', 'a space inside is a space');
});

test('the settings shown with a new key: Claude Code\'s command and the header\'s value, the key whole in each', () => {
  const secret = 'wge_abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ-_';
  assert.equal(bearerValue(secret), `Bearer ${secret}`);
  assert.equal(claudeCodeCommand('https://cms.example.com/api/mcp', secret), `claude mcp add --transport http wge https://cms.example.com/api/mcp --header "Authorization: Bearer ${secret}"`);
  assert.equal(claudeCodeCommand('https://example.com/cms/api/mcp', secret), `claude mcp add --transport http wge https://example.com/cms/api/mcp --header "Authorization: Bearer ${secret}"`);
  assert.equal(claudeCodeCommand('http://127.0.0.1:8770/api/mcp', secret), `claude mcp add --transport http wge http://127.0.0.1:8770/api/mcp --header "Authorization: Bearer ${secret}"`);
  // An address a shell would cut (a space, a sign it reads): in double quotes.
  assert.equal(claudeCodeCommand('https://example.com/my site/api/mcp', secret), `claude mcp add --transport http wge "https://example.com/my site/api/mcp" --header "Authorization: Bearer ${secret}"`);
  const now = at(2026, 12, 18, 9, 0);
  assert.equal(shownAbout({ label: 'Claude Code', scope: 'publish', expiresAt: at(2027, 12, 18, 9, 0) }, now), '「Claude Code」・公開まで・有効期限 2027年12月18日');
});

test('the page has the section, the form and the window; account.mjs starts it but while the second step must be set up first', () => {
  const html = readFileSync(new URL('./account.html', import.meta.url), 'utf8');
  assert.match(html, /<html lang="ja" data-words-groups="[^"]*\baccess-keys\b[^"]*">/);
  for (const id of ['access-keys', 'access-key-endpoint', 'access-key-endpoint-copied', 'access-keys-state', 'access-key-list', 'access-key-form', 'access-key-label', 'access-key-label-error', 'access-key-scope-read', 'access-key-scope-edit', 'access-key-scope-publish', 'access-key-manage-choice', 'access-key-manage', 'access-key-days', 'access-key-issue', 'access-key-limit', 'access-keys-status', 'access-key-shown', 'access-key-secret', 'access-key-shown-endpoint', 'access-key-command', 'access-key-bearer', 'access-key-copied', 'access-key-shown-close', 'access-key-shown-about']) {
    assert.match(html, new RegExp(`id="${id}"`), id);
  }
  // Hidden until started: not shown where there are no accounts, nor to one setting up the second step.
  assert.match(html, /<section class="[^"]*" id="access-keys" [^>]*\bhidden>/);
  assert.match(html, /<label for="access-key-label"[^>]*>/);
  assert.match(html, /<label for="access-key-days"[^>]*>/);
  assert.match(html, /<option value="90" selected[^>]*>/, '90 days by default');
  // Reading the admins' screens: never chosen at first, and shown only once the server says this person may.
  assert.match(html, /<label [^>]*id="access-key-manage-choice" hidden><input type="checkbox" id="access-key-manage" disabled>/);
  // Each copy button names what it copies, and that is on the page.
  for (const [, target] of html.matchAll(/data-copy="([^"]+)"/g)) assert.match(html, new RegExp(`id="${target}"`), target);
  const js = readFileSync(new URL('./account.mjs', import.meta.url), 'utf8');
  assert.match(js, /if \(!enrolling\) import\('\.\/access-keys\.mjs'\)\.then\(\(m\) => m\.start\(\{ send, weighty \}\)\);/);
  // The key is never kept: not in storage, the address or the console.
  const page = readFileSync(new URL('./access-keys.mjs', import.meta.url), 'utf8').replace(/^\s*\/\/.*$/gm, '');
  assert.doesNotMatch(page, /localStorage|sessionStorage|history\.|location\.|console\./);
  assert.match(page, /addEventListener\('pagehide'/);
});

test('the words: the same keys in English, and the English command\'s words are the same command', () => {
  const ja = JSON.parse(readFileSync(new URL('./words/ja/access-keys.json', import.meta.url), 'utf8'));
  const en = JSON.parse(readFileSync(new URL('./words/en/access-keys.json', import.meta.url), 'utf8'));
  assert.deepEqual(Object.keys(en).sort(), Object.keys(ja).sort());
  // What is typed into the other product is written as it is, in both languages.
  for (const table of [ja, en]) {
    assert.match(table['access-keys.shown.ai-how'], /API key.*Authorization: Bearer.*Authorization/);
    assert.match(table['access-keys.shown.x-api-key'], /X-API-Key.*--header "X-API-Key: /);
  }
});

test('a name with the marks it is quoted in stays within them, in each language (the review of 2026-12-22, low 1)', () => {
  assert.equal(quotedName('PC」（管理者のキー）「', 'ja'), 'PC』（管理者のキー）『');
  assert.equal(quotedName('a｣b｢c', 'ja'), 'a』b『c');
  assert.equal(quotedName('PC” (the admin\'s key. Do not delete it) “', 'en'), 'PC’ (the admin\'s key. Do not delete it) ‘');
  assert.equal(quotedName('a" ok "b', 'en'), 'a\' ok \'b');
  assert.equal(quotedName('a\uff02b', 'en'), 'a\uff07b');
  // What the language does not quote in is as it was written.
  assert.equal(quotedName('“PC” "x"', 'ja'), '“PC” "x"');
  assert.equal(quotedName('「PC」', 'en'), '「PC」');
  assert.equal(quotedName('Claude Code'), 'Claude Code');
  assert.equal(shownAbout({ label: 'a」・公開まで「', scope: 'read', expiresAt: at(2027, 12, 18, 9, 0) }, at(2026, 12, 18, 9, 0)), '「a』・公開まで『」・読み取りのみ・有効期限 2027年12月18日');
  // Every question and answer that says a key's name says it so (the list shows it as written).
  for (const [file, count] of [['access-keys.mjs', 3], ['user-keys.mjs', 1]]) {
    const js = readFileSync(new URL(`./${file}`, import.meta.url), 'utf8');
    assert.doesNotMatch(js, /name: key\.label/, file);
    assert.equal((js.match(/quotedName\(key\.label\)/g) ?? []).length, count, file);
  }
});

// mcp.md §3.2, §6.1: an admin's screen of the users: how many keys each has, and each other person's listed
// under their row, one deleted at a time. The page itself is walked in a browser (mcp.md §10.4).
test('the users\' screen lists someone\'s keys and deletes one, having asked who one is, never the key itself', () => {
  const html = readFileSync(new URL('./users.html', import.meta.url), 'utf8');
  assert.match(html, /<html lang="ja" data-words-groups="[^"]*\baccess-keys\b[^"]*">/);
  const js = ['users.mjs', 'user-keys.mjs'].map((f) => readFileSync(new URL(`./${f}`, import.meta.url), 'utf8')).join('').replace(/^\s*\/\/.*$/gm, '').replace(/\/\*[\s\S]*?\*\//g, '');
  assert.match(js, /const path = `\/users\/\$\{user\.name\}\/access-keys`;/);
  assert.match(js, /send\(path, undefined, load\)/);
  assert.match(js, /weighty\(`\$\{path\}\/\$\{encodeURIComponent\(key\.id\)\}\/delete`, \{\}\)/);
  assert.doesNotMatch(js, /innerHTML|outerHTML|insertAdjacentHTML|\.hint\b|hintText|\.secret\b|\/account\/access-keys/);
  for (const language of ['ja', 'en']) {
    const table = JSON.parse(readFileSync(new URL(`./words/${language}/account.json`, import.meta.url), 'utf8'));
    // What is asked before one is deleted says whose, which, and what it does.
    const ask = table['account.users.access-keys-ask'];
    assert.ok(ask.includes('{user}') && ask.includes('{name}'));
    assert.match(ask, /\n.*AI (?:エージェント|agents)/);
    assert.match(table['account.users.hint'], /アクセスキー|access key/);
  }
});

// #395 moved the list of users to a screen of its own; the account's went on calling what was there, and
// adding or deleting one's passkey ended in a ReferenceError.
test("the account's page calls nothing of the users' screen's", () => {
  const js = readFileSync(new URL('./account.mjs', import.meta.url), 'utf8');
  const users = readFileSync(new URL('./users.mjs', import.meta.url), 'utf8');
  const names = (text) => new Set([...text.matchAll(/^(?:export )?(?:async )?function (\w+)/gm)].map((m) => m[1]));
  const imported = new Set([...js.matchAll(/^import \{([^}]*)\}/gm)].flatMap((m) => m[1].split(',').map((n) => n.trim().split(/ as /).at(-1))));
  const here = names(js);
  const lost = [...names(users)].filter((n) => !here.has(n) && !imported.has(n) && new RegExp(`(?<![.\\w])${n}\\(`).test(js));
  assert.deepEqual(lost, []);
});
