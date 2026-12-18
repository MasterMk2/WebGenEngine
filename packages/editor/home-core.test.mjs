import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createActions, draftsOf, editorHref, firstSteps, itemsOf, recentOf, rowKind, savedWords, securityWords, SHOWN } from './home-core.mjs';

const writer = { name: 'kaku', role: 'writer', can: ['edit'] };
const editor = { name: 'hen', role: 'editor', can: ['edit', 'publish'] };
const admin = { name: 'kan', role: 'admin', can: ['edit', 'publish', 'admin'] };
const blog = (account) => ({ wge: 1, ok: true, blog: true, account });
const site = (account) => ({ wge: 1, ok: true, site: true, account });
const both = (account) => ({ wge: 1, ok: true, site: true, blog: true, account });
const post = (id, published, savedAt, title = id) => ({ id, title, date: '2026-12-01', published, savedAt, kind: 'post' });
const page = (id, published, savedAt, title = id) => ({ id, title, path: `${id}.html`, published, savedAt });

test('the items: posts and pages, with their kind; rows not of that form are left out', () => {
  const items = itemsOf({ pages: [post('a', true, 10), { id: '../x', title: 'x' }, null], sitePages: [{ ...page('b', false, 20), kind: 'page' }] }, both(admin));
  assert.deepEqual(items.map((p) => [p.id, p.kind]), [['a', 'post'], ['b', 'page']]);
  assert.equal(itemsOf({ pages: [page('top', true, 1)] }, site(admin))[0].kind, 'page', 'a site\'s list: pages');
  assert.equal(itemsOf({ pages: [{ id: 'x', published: false }] }, blog(admin))[0].title, '（タイトルなし）');
  assert.deepEqual(itemsOf(null, blog(admin)), []);
});

test('the drafts: never published, the last saved first, five of them and how many', () => {
  const items = itemsOf({ pages: [post('p1', true, 90), post('d1', false, 10), post('d2', false, 50), post('d3', false, null, 'あ'), ...[1, 2, 3, 4].map((i) => post(`e${i}`, false, i))] }, blog(admin));
  const { shown, total } = draftsOf(items);
  assert.equal(total, 7);
  assert.equal(shown.length, SHOWN);
  assert.deepEqual(shown.map((p) => p.id), ['d2', 'd1', 'e4', 'e3', 'e2']);
  assert.ok(!shown.some((p) => p.published));
  assert.deepEqual(draftsOf([]), { shown: [], total: 0 });
});

test('the recent: saved, published or not, the last first', () => {
  const items = itemsOf({ pages: [post('a', true, 30), post('b', false, 10), post('c', false, null), post('d', true, 50)] }, blog(admin));
  assert.deepEqual(recentOf(items).map((p) => p.id), ['d', 'a', 'b']);
  assert.deepEqual(recentOf(items).map(rowKind), ['記事・公開中', '記事・公開中', '記事・下書き']);
});

test('when it was saved, in the browser\'s time', () => {
  const now = new Date(2026, 11, 12, 15, 0).getTime();
  assert.equal(savedWords(new Date(2026, 11, 12, 14, 2).getTime(), now), '今日 14:02 に保存');
  assert.equal(savedWords(new Date(2026, 11, 11, 9, 5).getTime(), now), '昨日 9:05 に保存');
  assert.equal(savedWords(new Date(2026, 10, 3, 9, 5).getTime(), now), '11月3日に保存');
  assert.equal(savedWords(new Date(2025, 11, 31, 23, 59).getTime(), now), '2025年12月31日に保存');
  assert.equal(savedWords(null, now), '');
});

test('the ways to make one: one filled button, the list\'s form', () => {
  assert.deepEqual(createActions(blog(writer)), [{ href: 'posts.html#new', label: '記事を作成', primary: true }]);
  assert.deepEqual(createActions(site(writer)), [{ href: 'posts.html#new', label: 'ページを作成', primary: true }]);
  assert.deepEqual(createActions(both(editor)).map((a) => [a.label, a.primary, a.href]), [['記事を作成', true, 'posts.html#new'], ['ページを作成', false, 'posts.html#new-page']]);
  assert.equal(editorHref('top'), 'index.html#p=top');
});

test('はじめにすること: by what one may do, from how things are now', () => {
  // A blog with nothing yet: a writer writes the first post; an editor publishes it too.
  assert.deepEqual(firstSteps({ ping: blog(writer), listed: { pages: [] } }).map((s) => [s.key, s.done]), [['post', false]]);
  assert.deepEqual(firstSteps({ ping: blog(editor), listed: { pages: [] } }).map((s) => [s.key, s.done, s.href]), [['post', false, 'posts.html#new'], ['publish', false, 'posts.html']]);
  // A draft written: the first step is done, publishing opens that draft.
  const drafted = firstSteps({ ping: blog(editor), listed: { pages: [post('d1', false, 5), post('d2', false, 9)] } });
  assert.deepEqual(drafted.map((s) => [s.key, s.done]), [['post', true], ['publish', false]]);
  assert.equal(drafted[1].href, 'index.html#p=d2', 'the last saved draft');
  // All done: not shown.
  assert.equal(firstSteps({ ping: blog(editor), listed: { pages: [post('p', true, 1)] } }), null);
  // A site: the top page, for editors and admins; a writer of a site has no step, so none is shown.
  assert.deepEqual(firstSteps({ ping: site(admin), listed: { pages: [page('top', false, 1)] } }).map((s) => [s.key, s.done, s.href]), [['top', false, 'index.html#p=top']]);
  assert.equal(firstSteps({ ping: site(admin), listed: { pages: [page('top', true, 1)] } }), null);
  assert.equal(firstSteps({ ping: site(writer), listed: { pages: [] } }), null);
  // A site with its blog: the top page, then the posts.
  assert.deepEqual(firstSteps({ ping: both(admin), listed: { pages: [], sitePages: [{ ...page('top', true, 1), kind: 'page' }] } }).map((s) => [s.key, s.done]), [['top', true], ['post', false], ['publish', false]]);
  assert.deepEqual(firstSteps({ ping: both(writer), listed: { pages: [] } }).map((s) => s.key), ['post'], 'a writer: not the site\'s setting up');
});

test('はじめにすること: the kind of site first, for an admin, while none is chosen', () => {
  const plain = { wge: 1, ok: true, account: admin };
  assert.deepEqual(firstSteps({ ping: plain, listed: { pages: [] }, firstTime: true }).map((s) => [s.key, s.href, s.also]), [['kind', 'settings.html', undefined]]);
  assert.deepEqual(firstSteps({ ping: plain, listed: { pages: [] }, firstTime: true, importOn: true })[0].also, { text: 'WordPress から移行する場合は、種類を設定してからインポート', href: 'import.html' }, 'the import after the kind: it refuses a site of none');
  assert.equal(firstSteps({ ping: plain, listed: { pages: [] }, firstTime: false }), null, 'the operator chose it: nothing to set');
  assert.equal(firstSteps({ ping: { ...plain, account: editor }, listed: { pages: [] }, firstTime: true }), null, 'not an editor\'s');
});

test('はじめにすること: not behind a front, nor in an edition', () => {
  assert.equal(firstSteps({ ping: { wge: 1, ok: true, blog: true }, listed: { pages: [] } }), null);
  assert.equal(firstSteps({ ping: { ...blog(admin), edition: { id: '2027', label: '2027', state: 'preparing' } }, listed: { pages: [] } }), null);
  assert.equal(firstSteps({ ping: { wge: 1, ok: true, blog: true, edition: { id: '2026', label: '2026', state: 'live' } }, listed: { pages: [] } }), null, 'behind a front, the live one: as before');
});

test('はじめにすること on a server on its own: the live one is the site itself, its ping naming it under its own address too (standalone-editions.md §2.4)', () => {
  const live = { id: '2026', label: '2026', state: 'live' };
  assert.deepEqual(firstSteps({ ping: { ...site(admin), edition: live }, listed: { pages: [page('top', false, 1)] } }), firstSteps({ ping: site(admin), listed: { pages: [page('top', false, 1)] } }));
  assert.notEqual(firstSteps({ ping: { ...site(admin), edition: live }, listed: { pages: [page('top', false, 1)] } }), null);
  assert.equal(firstSteps({ ping: { ...site(admin), edition: { ...live, state: 'past' } }, listed: { pages: [page('top', false, 1)] } }), null, 'a past one: not');
  assert.equal(firstSteps({ ping: { ...site(admin), edition: { ...live, visibility: 'private' } }, listed: { pages: [page('top', false, 1)] } }), null, 'the live one stopped (its ping named it before too): as before');
});

test('the security summary in plain words', () => {
  // The security screen's own line (security-core.mjs summaryWords).
  assert.deepEqual(securityWords({ wge: 1, ok: true, alerts: 2, notices: 1 }), { text: '対応が必要な項目が 2 件あります。確認をおすすめする項目も 1 件あります。', kind: 'alert' });
  assert.deepEqual(securityWords({ wge: 1, ok: true, alerts: 0, notices: 3 }), { text: '対応が必要な項目はありません。確認をおすすめする項目が 3 件あります。', kind: 'notice' });
  assert.deepEqual(securityWords({ wge: 1, ok: true, alerts: 0, notices: 0 }), { text: '問題は見つかりませんでした。', kind: 'ok' });
  // The files not checked yet for the list there now (security-status.md §4.5.1, #385): never "no issues".
  assert.deepEqual(securityWords({ wge: 1, ok: true, alerts: 0, notices: 0, checking: true }), { text: '本体ファイルを確認しています。しばらくしてから開き直すと結果が表示されます。', kind: 'notice' });
  assert.equal(securityWords({ wge: 1, ok: true, alerts: 1, notices: 0, checking: true }).kind, 'alert', 'something to do elsewhere: said first');
  assert.equal(securityWords(null).kind, 'error');
  assert.equal(securityWords({ wge: 1, ok: false, reason: 'server' }).kind, 'error');
  assert.equal(securityWords({ wge: 1, ok: false, reason: 'forbidden' }), null, 'not this person\'s');
});
