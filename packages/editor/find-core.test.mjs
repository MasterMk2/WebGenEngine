import { test } from 'node:test';
import assert from 'node:assert/strict';
import { actionsFor, addressRow, candidates, findRows, fold, keyName, looksLikeAddress, MAX_ROWS, moveChoice, opensFind, pagesOf, RECENT_ROWS, termsOf } from './find-core.mjs';

const writer = { name: 'kaku', role: 'writer', can: ['edit'] };
const admin = { name: 'kan', role: 'admin', can: ['edit', 'publish', 'admin'] };
const both = (account, more = {}) => ({ wge: 1, ok: true, site: true, blog: true, siteUrl: 'https://fest.example/', account, ...more });
const everyAnswer = new Set(['media', 'inquiries', 'settings', 'design', 'plugins', 'security', 'types', 'editions', 'import', 'cron']);
const listed = {
  wge: 1,
  ok: true,
  pages: [
    { id: '20261201-a1b2', title: '模擬店の募集', date: '2026-12-01', kind: 'post', savedAt: 100 },
    { id: '20261205-c3d4', title: 'ステージの時間割', date: '2026-12-05', kind: 'post', savedAt: 300 },
  ],
  sitePages: [
    { id: 'top', title: 'トップ', path: '/', kind: 'page', savedAt: 50 },
    { id: 'access', title: 'アクセス', path: '/access/', kind: 'page', savedAt: 200 },
    { id: 'faq', title: '', path: '/faq/', kind: 'page' },
  ],
  entries: [{ id: 'data-shop-k1', type: 'shop', key: 'k1', title: 'ブログ喫茶', savedAt: 10 }],
};

test('the key: Ctrl+K, or ⌘K on a Mac; not while a word is converted, nor with Shift or Alt', () => {
  assert.equal(opensFind({ key: 'k', ctrlKey: true }), true);
  assert.equal(opensFind({ key: 'K', ctrlKey: true }), true);
  assert.equal(opensFind({ key: 'k', metaKey: true }), false);
  assert.equal(opensFind({ key: 'k', metaKey: true }, true), true);
  assert.equal(opensFind({ key: 'k', ctrlKey: true }, true), false);
  assert.equal(opensFind({ key: 'k', ctrlKey: true, isComposing: true }), false);
  assert.equal(opensFind({ key: 'k', ctrlKey: true, keyCode: 229 }), false);
  assert.equal(opensFind({ key: 'k', ctrlKey: true, shiftKey: true }), false);
  assert.equal(opensFind({ key: 'k', ctrlKey: true, altKey: true }), false);
  assert.equal(opensFind({ key: 'j', ctrlKey: true }), false);
  assert.equal(opensFind(null), false);
  assert.deepEqual([keyName(false), keyName(true)], ['Ctrl+K', '⌘K']);
});

test('what is typed is compared without width, case or katakana', () => {
  assert.equal(fold('ＡＢＣ　ブログ'), 'abc ぶろぐ');
  assert.deepEqual(termsOf('  アクセス　 faq '), ['あくせす', 'faq']);
  assert.deepEqual(termsOf(''), []);
});

test('the actions follow the place: a post, a page, both, and the site only at its own address', () => {
  assert.deepEqual(actionsFor(both(writer)).map((a) => [a.label, a.href]), [['記事を作成', 'posts.html#new'], ['ページを作成', 'pages.html#new'], ['サイトを見る', 'https://fest.example/']]);
  assert.deepEqual(actionsFor({ wge: 1, site: true, account: writer }).map((a) => [a.label, a.href]), [['ページを作成', 'pages.html#new']]);
  assert.deepEqual(actionsFor({ wge: 1, blog: true, account: writer }).map((a) => a.label), ['記事を作成']);
  assert.deepEqual(actionsFor({ wge: 1, blog: true, siteUrl: 'javascript:alert(1)' }).map((a) => a.id), ['action-new-post'], 'no address but http(s)');
});

test('the pages of GET /api/pages: posts, pages and things, each opened where the list opens it', () => {
  const rows = pagesOf(listed);
  assert.deepEqual(rows.map((r) => [r.kind, r.label, r.sub, r.href]), [
    ['post', '模擬店の募集', '2026-12-01', 'index.html#p=20261201-a1b2'],
    ['post', 'ステージの時間割', '2026-12-05', 'index.html#p=20261205-c3d4'],
    ['page', 'トップ', '/', 'index.html#p=top'],
    ['page', 'アクセス', '/access/', 'index.html#p=access'],
    ['page', '（無題）', '/faq/', 'index.html#p=faq'],
    ['entry', 'ブログ喫茶', 'shop', 'data.html#e=data-shop-k1'],
  ]);
  // A site without its blog lists its pages in pages, with their addresses.
  assert.deepEqual(pagesOf({ ok: true, pages: [{ id: 'about', title: '概要', path: '/about/' }] }).map((r) => r.kind), ['page']);
  // An id the editor would not open, and an answer that is not one, give nothing.
  assert.deepEqual(pagesOf({ ok: true, pages: [{ id: '../x', title: 'x' }, { id: 'a"b', title: 'y' }, null] }), []);
  assert.deepEqual(pagesOf({ ok: false }), []);
  assert.deepEqual(pagesOf(null), []);
});

test('what there is to find: the actions, the screens the navigation shows, then the pages', () => {
  const adminRows = candidates(both(admin), everyAnswer, [], listed);
  assert.deepEqual(adminRows.slice(0, 4).map((r) => r.kind), ['action', 'action', 'action', 'screen']);
  assert.ok(adminRows.some((r) => r.id === 'screen-security'));
  assert.equal(adminRows.at(-1).kind, 'entry');
  // A writer finds none of an admin's screens: the same as the navigation shows.
  const writerRows = candidates(both(writer), everyAnswer, [], listed);
  assert.ok(!writerRows.some((r) => r.id === 'screen-security' || r.id === 'screen-settings'));
  assert.ok(writerRows.some((r) => r.id === 'screen-posts'));
  assert.ok(writerRows.some((r) => r.id === 'screen-pages'));
  // Before the pages are read: the actions and the screens alone.
  assert.ok(candidates(both(admin), everyAnswer).every((r) => r.kind === 'action' || r.kind === 'screen'));
});

test('nothing typed: the actions, the screens and the pages saved last', () => {
  const all = candidates(both(admin), everyAnswer, [], listed);
  const rows = findRows(all, ' ');
  const pages = rows.filter((r) => !['action', 'screen'].includes(r.kind));
  assert.deepEqual(pages.map((r) => r.label), ['ステージの時間割', 'アクセス', '模擬店の募集', 'トップ', 'ブログ喫茶', '（無題）']);
  assert.ok(pages.length <= RECENT_ROWS);
});

test('typed words: each must be found; the start of a title first, then a word in it, then elsewhere', () => {
  const all = candidates(both(admin), everyAnswer, [], listed);
  assert.deepEqual(findRows(all, 'あくせす').map((r) => r.label), ['アクセス']);
  assert.deepEqual(findRows(all, 'ぶろぐ').map((r) => r.label), ['ブログ喫茶']);
  // By the address too: /faq/ has no title.
  assert.deepEqual(findRows(all, 'faq').map((r) => r.href), ['index.html#p=faq']);
  // Two words: both found.
  assert.deepEqual(findRows(all, 'ステージ 時間').map((r) => r.label), ['ステージの時間割']);
  assert.deepEqual(findRows(all, 'ステージ 模擬'), []);
  // 「作成」: the actions, before anything it is in further along.
  const made = findRows(all, '作成');
  assert.deepEqual(made.slice(0, 2).map((r) => r.kind), ['action', 'action']);
  // A title that starts with what is typed before one that has it inside.
  const order = findRows([{ kind: 'post', label: '冬のセキュリティ', sub: '', href: 'a' }, { kind: 'post', label: 'セキュリティの話', sub: '', href: 'b' }, { kind: 'post', label: '夏 セキュリティ', sub: '', href: 'c' }], 'せきゅりてぃ');
  assert.deepEqual(order.map((r) => r.href), ['b', 'c', 'a']);
  // At most MAX_ROWS.
  const many = Array.from({ length: MAX_ROWS + 10 }, (_, i) => ({ kind: 'post', label: `お知らせ ${i}`, sub: '', href: `${i}` }));
  assert.equal(findRows(many, 'お知らせ').length, MAX_ROWS);
});

test('↑↓ go around the ends; Home and End go to them; none where nothing is shown', () => {
  assert.equal(moveChoice(0, 3, 'ArrowDown'), 1);
  assert.equal(moveChoice(2, 3, 'ArrowDown'), 0);
  assert.equal(moveChoice(0, 3, 'ArrowUp'), 2);
  assert.equal(moveChoice(-1, 3, 'ArrowDown'), 0);
  assert.equal(moveChoice(-1, 3, 'ArrowUp'), 2);
  assert.equal(moveChoice(1, 3, 'Home'), 0);
  assert.equal(moveChoice(1, 3, 'End'), 2);
  assert.equal(moveChoice(0, 0, 'ArrowDown'), -1);
});

test('each kind has its word', async () => {
  const { kindWord } = await import('./find-core.mjs');
  assert.deepEqual(['action', 'screen', 'page', 'post', 'entry', 'x'].map(kindWord), ['操作', '画面', 'ページ', '記事', 'データ', '']);
});

test('an address of the site pasted: its page or post, opened in the editor; nothing for another site', () => {
  const ping = both('a', { siteUrl: 'https://fest.example/' });
  const site = {
    ok: true,
    pages: [{ id: '20261205-c3d4', title: 'ステージの時間割' }],
    sitePages: [
      { id: 'top', title: 'トップ', path: 'index.html' },
      { id: 'access', title: 'アクセス', path: 'access.html' },
      { id: 'guide', title: '案内', path: 'guide/index.html' },
    ],
  };
  const open = (q, p = ping, l = site) => {
    const row = addressRow(q, p, l);
    return row === null ? null : [row.kind, row.label, row.href];
  };
  assert.equal(looksLikeAddress('https://fest.example/access.html'), true);
  assert.equal(looksLikeAddress('/access/'), true);
  assert.equal(looksLikeAddress('アクセス'), false);
  assert.equal(looksLikeAddress('https://fest.example/ access'), false, 'words after it are words');
  assert.deepEqual(open('https://fest.example/access.html'), ['page', 'アクセス', 'index.html#p=access']);
  assert.deepEqual(open('  https://fest.example/access.html?from=x#map '), ['page', 'アクセス', 'index.html#p=access'], 'a query or a place in the page is no matter');
  assert.deepEqual(open('https://fest.example/'), ['page', 'トップ', 'index.html#p=top']);
  assert.deepEqual(open('https://fest.example/guide/'), ['page', '案内', 'index.html#p=guide']);
  assert.deepEqual(open('/access.html'), ['page', 'アクセス', 'index.html#p=access']);
  assert.deepEqual(open('https://fest.example/blog/20261205-c3d4/'), ['post', 'ステージの時間割', 'index.html#p=20261205-c3d4']);
  assert.equal(addressRow('https://fest.example/access.html', ping, site).sub, '貼ったアドレスのページ');
  // Another site, another scheme of the same host, a page the list does not know, words: none.
  assert.equal(open('https://elsewhere.example/access.html'), null);
  assert.equal(open('https://fest.example.evil.example/access.html'), null);
  assert.equal(open('https://fest.example/nothing/'), null);
  assert.equal(open('https://fest.example/blog/'), null);
  assert.equal(open('アクセス'), null);
  // A site in a folder (an edition's own address): its pages are under it, and a path may name it.
  const inFolder = both('a', { siteUrl: 'https://fest.example/2026/' });
  assert.deepEqual(open('https://fest.example/2026/access.html', inFolder), ['page', 'アクセス', 'index.html#p=access']);
  assert.deepEqual(open('/2026/access.html', inFolder), ['page', 'アクセス', 'index.html#p=access']);
  assert.equal(open('https://fest.example/access.html', inFolder), null, 'outside its folder');
  // Without the site's address only a path is read; without the list, nothing.
  assert.equal(open('https://fest.example/access.html', { wge: 1 }), null);
  assert.deepEqual(open('/access.html', { wge: 1 }), ['page', 'アクセス', 'index.html#p=access']);
  assert.equal(open('/access.html', ping, null), null);
  assert.equal(open('/access.html', ping, { ok: false }), null);
});
