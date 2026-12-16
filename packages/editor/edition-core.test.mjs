import { test } from 'node:test';
import assert from 'node:assert/strict';
import { editable, editionLine, editionOf, editionPageOf, pinnedHref, rootPageHref, siteItself, standaloneOf } from './edition-core.mjs';

const prepared = { id: '2027', label: '2027 年のサイト', state: 'preparing' };

test('ping without editions names none', () => {
  assert.equal(editionOf({ wge: 1, ok: true, site: true }), null);
  assert.equal(editionOf(null), null);
  assert.equal(editionOf({ ok: true, edition: prepared }), null, 'not an answer of the API');
});

test('ping names the edition, in the form the server writes it', () => {
  assert.deepEqual(editionOf({ wge: 1, ok: true, edition: { ...prepared, more: 1 } }), prepared);
  assert.equal(editionOf({ wge: 1, edition: { ...prepared, id: 'Bad!' } }), null);
  assert.equal(editionOf({ wge: 1, edition: { ...prepared, state: 'gone' } }), null);
  assert.equal(editionOf({ wge: 1, edition: { ...prepared, label: 3 } }), null);
  assert.equal(editionOf({ wge: 1, edition: [prepared] }), null);
});

test('the line says which edition and what publishing does', () => {
  assert.equal(editionLine(prepared), '2027 年のサイト（準備中）を編集しています。公開すると確認用サイトに表示されます（検索エンジンには表示されません）。');
  assert.equal(editionLine({ ...prepared, label: '2026 年のサイト', state: 'live' }), '2026 年のサイト（公開中）を編集しています。');
  assert.equal(editionLine({ ...prepared, state: 'past' }), '2027 年のサイト（過去）です。閲覧のみで、編集はできません。');
});

test('an editor opened without /e/<id> goes to the same page under it, hash kept', () => {
  assert.equal(pinnedHref('https://app.example/site-editor/editor/index.html#p=top', prepared), 'https://app.example/site-editor/e/2027/editor/index.html#p=top');
  assert.equal(pinnedHref('https://app.example/editor/posts.html', prepared), 'https://app.example/e/2027/editor/posts.html');
  assert.equal(pinnedHref('https://app.example/site-editor/editor/', prepared), 'https://app.example/site-editor/e/2027/editor/');
});

test('one opened under /e/<id>, or without an edition, stays', () => {
  assert.equal(pinnedHref('https://app.example/site-editor/e/2027/editor/index.html', prepared), null);
  assert.equal(pinnedHref('https://app.example/site-editor/editor/index.html', null), null);
  assert.equal(pinnedHref('https://app.example/other/page.html', prepared), null);
});

test('ping says how it is shown when it is not its state\'s own, and the line says where publishing puts a page', () => {
  assert.deepEqual(editionOf({ wge: 1, edition: { ...prepared, visibility: 'private' } }), { ...prepared, visibility: 'private' });
  assert.deepEqual(editionOf({ wge: 1, edition: { ...prepared, visibility: 'other' } }), prepared, 'not a way: none said');
  const live = { id: '2026', label: '2026 年のサイト', state: 'live' };
  assert.equal(editionLine({ ...live, visibility: 'private' }), '2026 年のサイト（公開中・停止中）を編集しています。公開すると非公開の保管場所に置かれ、サイトには「公開を停止しています」のページが表示されたままです。');
  assert.equal(editionLine({ ...prepared, visibility: 'private' }), '2027 年のサイト（準備中）を編集しています。公開すると非公開の保管場所に置かれ、「関係者に見せる」からだけ見られます。');
  assert.equal(editionLine({ ...live, visibility: 'noindex' }), '2026 年のサイト（公開中）を編集しています。公開するとサイトに表示されます（検索エンジンには表示されません）。');
  assert.equal(editionLine({ ...prepared, visibility: 'public' }), '2027 年のサイト（準備中）を編集しています。公開すると確認用サイトに表示されます（検索エンジンにも表示されます）。');
  assert.equal(editionLine(live), '2026 年のサイト（公開中）を編集しています。', 'its own: as before');
  assert.equal(editionLine({ id: '2025', label: '2025 年のサイト', state: 'past', visibility: 'private' }), '2025 年のサイト（過去）です。閲覧のみで、編集はできません。');
});

test('a past one kept in its own folder may be edited: ping names its folder, and the line says where publishing puts a page', () => {
  const past = { id: '2025', label: '2025 年のサイト', state: 'past' };
  const ping = { wge: 1, siteUrl: 'https://fest.example/2025/', edition: { ...past, folder: '2025' } };
  assert.deepEqual(editionOf(ping), { ...past, folder: '2025', url: 'https://fest.example/2025/' });
  assert.deepEqual(editionOf({ wge: 1, edition: { ...past, folder: '../x' } }), past, 'not a folder: none said');
  assert.equal(editable(editionOf(ping)), true);
  assert.equal(editable(past), false, 'a past one at the root\'s way is only seen');
  assert.equal(editable({ ...past, state: 'live' }), true);
  assert.equal(editionLine(editionOf(ping)), '2025 年のサイト（過去）を編集しています。過去のエディションですが編集できます。公開すると https://fest.example/2025/ に表示されます。');
  assert.equal(editionLine({ ...past, folder: '2025', url: null, visibility: 'noindex' }), '2025 年のサイト（過去）を編集しています。過去のエディションですが編集できます。公開するとサイトの 2025/ に表示されます（検索エンジンには表示されません）。');
  assert.equal(editionLine({ ...past, folder: '2025', url: null, visibility: 'private' }), '2025 年のサイト（過去）を編集しています。過去のエディションですが編集できます。公開すると非公開の保管場所に置かれ、「関係者に見せる」からだけ見られます。');
  assert.equal(editionLine(past), '2025 年のサイト（過去）です。閲覧のみで、編集はできません。', 'at the root\'s way: as before');
  assert.equal(editionLine({ id: '2026', label: '2026 年のサイト', state: 'live', visibility: 'private', folder: '2026', url: null }), '2026 年のサイト（公開中・停止中）を編集しています。公開すると非公開の保管場所に置かれ、サイトの 2026/ には表示されません。', 'the live one stopped in its folder: the root is not said to be stopped');
});

test('an edition\'s editor\'s page: where the server\'s root is, and the root\'s pages from it (standalone-editions.md §2.3)', () => {
  assert.deepEqual(editionPageOf('/e/2027/editor/posts.html'), { root: '/', id: '2027' });
  assert.deepEqual(editionPageOf('/cms/e/fest-2027/editor/'), { root: '/cms/', id: 'fest-2027' });
  assert.equal(editionPageOf('/editor/posts.html'), null, 'the root\'s');
  assert.equal(editionPageOf('/e/2027/site/index.html'), null, 'not the editor\'s');
  assert.equal(editionPageOf('/e/Bad/editor/posts.html'), null);
  assert.equal(editionPageOf(undefined), null);
  assert.equal(rootPageHref('account.html#second-factor', '/e/2027/editor/home.html'), '/editor/account.html#second-factor');
  assert.equal(rootPageHref('login.html', '/cms/e/2027/editor/posts.html'), '/cms/editor/login.html');
  assert.equal(rootPageHref('account.html', '/editor/home.html'), 'account.html', 'at the root: beside the page, as before');
});

const own = { wge: 1, ok: true, site: true, account: { name: 'kan', role: 'admin', can: ['edit', 'publish', 'admin'] } };
const front = { wge: 1, ok: true, site: true };

test('a server on its own says who is signed in; behind a front no one is said', () => {
  assert.equal(standaloneOf(own), true);
  assert.equal(standaloneOf(front), false);
  assert.equal(standaloneOf({ ...front, account: null }), false);
  assert.equal(standaloneOf({ ...own, wge: undefined }), false, 'not an answer of the API');
  assert.equal(standaloneOf(null), false);
});

test('on a server on its own one being prepared is seen nowhere until it is made live: the line says so, not a preview site (standalone-editions.md §2.2)', () => {
  const line = '2027 年のサイト（準備中）を編集しています。公開したページは、公開を切り替えるとサイトに表示されます（それまでは各ページの編集画面のプレビューで確認します）。';
  assert.equal(editionLine(prepared, true), line);
  assert.equal(editionLine({ ...prepared, visibility: 'public' }, true), line, 'shown to all or not: alike until then');
  assert.equal(editionLine({ ...prepared, visibility: 'private' }, true), editionLine({ ...prepared, visibility: 'private' }), 'private: seen at 「関係者に見せる」, as behind a front');
  assert.doesNotMatch(editionLine({ ...prepared, visibility: 'private' }, true), /確認用サイト/);
  // Behind a front (the front's preview site), and every other state: as before.
  assert.match(editionLine(prepared), /確認用サイトに表示されます/);
  assert.match(editionLine(prepared, false), /確認用サイトに表示されます/);
  const live = { id: '2026', label: '2026 年のサイト', state: 'live' };
  for (const e of [live, { ...live, visibility: 'noindex' }, { ...live, visibility: 'private' }, { ...prepared, state: 'past' }, { ...prepared, state: 'past', folder: '2027', url: null }]) {
    assert.equal(editionLine(e, true), editionLine(e), JSON.stringify(e));
  }
});

test('the screens are the site itself without an edition named, or on a server on its own in the live one (its ping names it under its own address too)', () => {
  const live = { id: '2026', label: '2026 年のサイト', state: 'live' };
  assert.equal(siteItself(null, own), true);
  assert.equal(siteItself(null, front), true);
  assert.equal(siteItself(live, own), true);
  assert.equal(siteItself({ ...live, folder: '2026', url: null }, own), true, 'kept in its own folder: the site\'s screens are its own still');
  assert.equal(siteItself({ ...live, visibility: 'noindex' }, own), true);
  assert.equal(siteItself({ ...live, visibility: 'private' }, own), false, 'stopped: its ping named it before too, as before');
  assert.equal(siteItself(live, front), false, 'behind a front: an edition named, as before');
  assert.equal(siteItself(prepared, own), false);
  assert.equal(siteItself({ ...prepared, state: 'past' }, own), false);
});
