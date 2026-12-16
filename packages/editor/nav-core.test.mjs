import { test } from 'node:test';
import assert from 'node:assert/strict';
import { cacheKey, currentOf, inquiriesLabel, listLabel, navItems, NAV_ITEMS, placeOf, questionsFor, roleOf, rootScreensOf, siteWaysOf } from './nav-core.mjs';
import { NAV_ICONS } from './nav-icons.mjs';

const writer = { name: 'kaku', role: 'writer', can: ['edit'] };
const editor = { name: 'hen', role: 'editor', can: ['edit', 'publish'] };
const admin = { name: 'kan', role: 'admin', can: ['edit', 'publish', 'admin'] };
const site = (account, more = {}) => ({ wge: 1, ok: true, site: true, siteName: '合成の祭', siteUrl: 'https://fest.example/', account, ...more });
const ADMIN_ITEMS = NAV_ITEMS.filter((i) => i.who === 'admin').map((i) => i.id);
const everyAnswer = new Set(['media', 'inquiries', 'settings', 'design', 'plugins', 'security', 'types', 'editions', 'import', 'cron']);

test('the place and the list\'s name follow ping', () => {
  assert.equal(placeOf({ wge: 1, blog: true }), 'blog');
  assert.equal(placeOf({ wge: 1, site: true }), 'site');
  assert.equal(placeOf({ wge: 1, site: true, blog: true }), 'both');
  assert.equal(placeOf({ wge: 1 }), 'plain');
  assert.equal(placeOf(null), 'plain');
  assert.deepEqual([{ blog: true }, { site: true }, { site: true, blog: true }, {}].map(listLabel), ['記事一覧', 'ページ一覧', '記事・ページ一覧', '記事一覧']);
});

test('what one may do comes from the account; behind a front, as an admin (the front decides)', () => {
  assert.equal(roleOf(writer), 'edit');
  assert.equal(roleOf(editor), 'publish');
  assert.equal(roleOf(admin), 'admin');
  assert.equal(roleOf(undefined), 'admin');
  assert.equal(roleOf({ name: 'x', can: 'admin' }), 'admin', 'no list: as behind a front');
});

test('a writer\'s and an editor\'s screens ask for none of an admin\'s screens', () => {
  assert.deepEqual(questionsFor(site(writer)), ['media']);
  assert.deepEqual(questionsFor(site(editor)), ['media', 'inquiries']);
  assert.deepEqual(questionsFor(site(editor, { siteUrl: undefined })), ['media'], 'no site address: no forms to read');
  assert.deepEqual(questionsFor(site(admin, { plugins: true })), ['media', 'inquiries', 'design', 'cron', 'settings', 'import', 'security', 'types', 'plugins', 'editions'], 'an admin\'s own account on a site: the editions too (on its own, the first is made there)');
  assert.deepEqual(questionsFor({ wge: 1, ok: true, blog: true, account: admin }), ['media', 'design', 'cron', 'settings', 'import', 'security'], 'a blog: no data types, no forms without an address');
  // Behind a front: no account, so neither the settings nor the import (theirs on its own), nor the forms' messages.
  assert.deepEqual(questionsFor({ wge: 1, ok: true, site: true, siteUrl: 'https://fest.example/' }), ['media', 'design', 'cron']);
  const edition = { wge: 1, ok: true, site: true, account: admin, edition: { id: '2027', label: '2027', state: 'preparing' } };
  assert.ok(questionsFor(edition).includes('editions'), 'an edition: its own screen is asked for');
  assert.ok(!questionsFor({ ...edition, account: editor }).includes('editions'));
});

test('the items: a writer and an editor never have an admin\'s, whatever is answered', () => {
  for (const account of [writer, editor]) {
    const ids = navItems(site(account), everyAnswer).map((i) => i.id);
    assert.deepEqual(ids.filter((id) => ADMIN_ITEMS.includes(id)), [], account.role);
  }
  assert.deepEqual(navItems(site(writer), everyAnswer).map((i) => i.id), ['home', 'list', 'media'], 'a writer: not the forms\' messages either');
  assert.deepEqual(navItems(site(editor), everyAnswer).map((i) => i.id), ['home', 'list', 'media', 'inquiries']);
});

test('the items: an admin\'s are those the server gave, in their order and groups', () => {
  assert.deepEqual(navItems(site(admin), new Set()).map((i) => i.id), ['home', 'list'], 'nothing answered: the home and the list only');
  const all = navItems(site(admin), everyAnswer);
  assert.deepEqual(all.map((i) => i.id), NAV_ITEMS.map((i) => i.id));
  assert.deepEqual([...new Set(all.map((i) => i.group))], ['', 'コンテンツ', 'デザイン', 'プラグイン', '設定', 'ツール']);
  assert.deepEqual(all.map((i) => i.id), ['home', 'list', 'media', 'inquiries', 'theme', 'design', 'plugins', 'settings', 'types', 'editions', 'redirects', 'security', 'operations', 'source', 'import']);
  assert.deepEqual(navItems(site(admin), new Set(['settings'])).map((i) => i.id), ['home', 'list', 'theme', 'settings', 'source'], 'the settings answer the theme and the source too');
  assert.deepEqual(navItems(site(admin), new Set(['import'])).map((i) => i.id), ['home', 'list', 'redirects', 'import']);
  assert.equal(navItems(site(admin), everyAnswer).find((i) => i.id === 'list').label, 'ページ一覧');
  assert.equal(navItems({ wge: 1, blog: true, account: admin }, everyAnswer).find((i) => i.id === 'list').label, '記事一覧');
  for (const item of all) assert.ok(item.label !== '' && /^[a-z]+\.html$/.test(item.href), item.id);
  for (const item of all) assert.ok(Object.hasOwn(NAV_ICONS, item.icon), `${item.id}: an icon`);
});

test('the plugins\' screens: in the group 「プラグイン」 after its own item (plugin-admin-ui.md §3.2)', () => {
  const screens = [{ id: 'stall-map', label: '出展の地図', who: 'edit' }, { id: 'tally', label: '集計', who: 'admin' }];
  // An admin: after the plugins' own item, before the settings.
  const all = navItems(site(admin), everyAnswer, screens);
  assert.deepEqual([...new Set(all.map((i) => i.group))], ['', 'コンテンツ', 'デザイン', 'プラグイン', '設定', 'ツール']);
  assert.deepEqual(all.filter((i) => i.group === 'プラグイン').map((i) => i.id), ['plugins', 'plugin-ui-stall-map', 'plugin-ui-tally']);
  assert.deepEqual(all.filter((i) => i.id.startsWith('plugin-ui-')), [
    { id: 'plugin-ui-stall-map', href: 'plugin-ui.html#id=stall-map', label: '出展の地図', group: 'プラグイン', icon: 'screen' },
    { id: 'plugin-ui-tally', href: 'plugin-ui.html#id=tally', label: '集計', group: 'プラグイン', icon: 'screen' },
  ]);
  // An admin without the plugins' own item: where the group would be, before the settings.
  const without = navItems(site(admin), new Set([...everyAnswer].filter((q) => q !== 'plugins')), screens);
  assert.deepEqual(without.map((i) => i.id).slice(5, 9), ['design', 'plugin-ui-stall-map', 'plugin-ui-tally', 'settings']);
  // A writer: what the server gave (it gives one only the screens it may open), at the end.
  const writerItems = navItems(site(writer), everyAnswer, [screens[0]]);
  assert.deepEqual(writerItems.map((i) => i.id), ['home', 'list', 'media', 'plugin-ui-stall-map']);
  // None given, or a row not well formed: nothing, and no empty group.
  assert.deepEqual(navItems(site(admin), everyAnswer, []), navItems(site(admin), everyAnswer));
  assert.deepEqual(navItems(site(admin), everyAnswer, [{ id: 'Bad Id', label: 'x' }, { id: 'ok', label: '' }, null, { id: 'ok2' }]).filter((i) => i.id.startsWith('plugin-ui-')), []);
  // The label is the plugin's, as the server gave it (the page writes it as text).
  assert.equal(navItems(site(admin), everyAnswer, [{ id: 'p', label: '<b>x</b>' }]).find((i) => i.id === 'plugin-ui-p').label, '<b>x</b>');
  // In the plugins' ids' order (§3.2), whatever order they came in.
  assert.deepEqual(navItems(site(admin), everyAnswer, [{ id: 'zeta', label: 'Z' }, { id: 'alpha', label: 'A' }, { id: 'mid-1', label: 'M' }]).filter((i) => i.id.startsWith('plugin-ui-')).map((i) => i.id), ['plugin-ui-alpha', 'plugin-ui-mid-1', 'plugin-ui-zeta']);
});

test('an edition\'s editor (/e/<id>/editor/) on a server on its own: the site\'s screens are the root\'s (standalone-editions.md §2.3)', () => {
  const at = { root: '/', id: '2026' };
  const live = site(admin, { edition: { id: '2026', label: '2026', state: 'live' } });
  const preparing = site(admin, { edition: { id: '2027', label: '2027', state: 'preparing' } });
  const past = site(admin, { edition: { id: '2025', label: '2025', state: 'past' } });
  assert.equal(rootScreensOf(live, null), null, 'at the root: nothing changes');
  assert.deepEqual(rootScreensOf(live, at), { root: '/', live: true });
  assert.deepEqual(rootScreensOf(site(admin), at), { root: '/', live: true }, 'under the live one\'s address ping names no edition: the live one');
  assert.deepEqual(rootScreensOf(preparing, { root: '/cms/', id: '2027' }), { root: '/cms/', live: false });
  assert.equal(rootScreensOf({ wge: 1, ok: true, site: true, edition: { id: '2027', label: '2027', state: 'preparing' } }, at), null, 'behind a front (no account): as before');
  // The live one (the root is the live site): every item, the site's as links to the root.
  const liveItems = navItems(live, everyAnswer, [{ id: 'tally', label: '集計' }], at);
  assert.deepEqual(liveItems.map((i) => i.id), [...navItems(live, everyAnswer, [{ id: 'tally', label: '集計' }]).map((i) => i.id)]);
  const href = Object.fromEntries(liveItems.map((i) => [i.id, i.href]));
  for (const id of ['home', 'list', 'media', 'design']) assert.equal(href[id], navItems(live, everyAnswer).find((i) => i.id === id).href, `${id}: the edition's own, beside the page`);
  for (const id of ['inquiries', 'theme', 'plugins', 'settings', 'types', 'editions', 'redirects', 'security', 'operations', 'source', 'import']) assert.equal(href[id], `/editor/${NAV_ITEMS.find((i) => i.id === id).href}`, `${id}: the root's`);
  assert.equal(href['plugin-ui-tally'], '/editor/plugin-ui.html#id=tally', 'a plugin\'s screen: the root\'s');
  // One being prepared, or a past one: none of the site's screens but the editions' list (the root's).
  for (const ping of [preparing, past]) {
    const items = navItems(ping, everyAnswer, [{ id: 'tally', label: '集計' }], { root: '/cms/', id: ping.edition.id });
    assert.deepEqual(items.map((i) => i.id), ['home', 'list', 'media', 'design', 'editions'], ping.edition.state);
    assert.equal(items.find((i) => i.id === 'editions').href, '/cms/editor/editions.html');
    assert.equal(items.find((i) => i.id === 'list').href, 'posts.html');
  }
  // A writer in an edition: the same as before (no screen of the site's is theirs).
  assert.deepEqual(navItems(site(writer, { edition: preparing.edition }), everyAnswer, [], at).map((i) => i.id), ['home', 'list', 'media']);
});

test('what the screens read of the site\'s own (cron, security, messages, who has a page open): beside the page, the root\'s from the live one, none from a preparing or a past one (standalone-editions.md §2.4)', () => {
  const at = { root: '/cms/', id: '2026' };
  const live = site(admin, { edition: { id: '2026', label: '2026', state: 'live' } });
  const preparing = site(admin, { edition: { id: '2027', label: '2027', state: 'preparing' } });
  const past = site(admin, { edition: { id: '2025', label: '2025', state: 'past' } });
  // At the root, and behind a front (no account): beside the page, as before.
  for (const [ping, where] of [[live, null], [site(admin), null], [{ wge: 1, ok: true, site: true, edition: preparing.edition }, at], [null, at], [null, null]]) {
    const ways = siteWaysOf(ping, where);
    assert.equal(ways.api, '../api', JSON.stringify([ping?.edition ?? null, where]));
    assert.equal(ways.page('operations.html'), 'operations.html');
  }
  // Under the live one's address: the root's ways and screens (its ping names it; a server before named none).
  for (const ping of [live, site(admin), site(writer, { edition: live.edition })]) {
    const ways = siteWaysOf(ping, at);
    assert.equal(ways.api, '/cms/api');
    assert.equal(ways.page('security.html'), '/cms/editor/security.html');
    assert.equal(ways.page('inquiries.html'), '/cms/editor/inquiries.html');
  }
  // A preparing or a past one's editor: none (its pages are not the root's, nor is the rest about it).
  assert.equal(siteWaysOf(preparing, at), null);
  assert.equal(siteWaysOf(past, at), null);
  assert.equal(siteWaysOf(site(admin, { edition: { ...past.edition, folder: '2025' } }), at), null, 'a past one in its own folder, which may be edited: none either');
});

test('the icons: each a list of path data, drawn with the item\'s color', () => {
  for (const [name, paths] of Object.entries(NAV_ICONS)) {
    assert.ok(Array.isArray(paths) && paths.length > 0, name);
    for (const d of paths) assert.match(d, /^M[0-9 .,\-a-zA-Z]+$/, name);
  }
});

test('the screen\'s own item, for aria-current', () => {
  assert.equal(currentOf('/editor/plugin-ui.html', '#id=stall-map'), 'plugin-ui-stall-map', 'a plugin\'s screen: its own item');
  assert.equal(currentOf('/editor/plugin-ui.html', '#id=Bad'), null);
  assert.equal(currentOf('/editor/plugin-ui.html'), null);
  assert.equal(currentOf('/editor/home.html'), 'home');
  assert.equal(currentOf('/e/2027/editor/posts.html'), 'list');
  assert.equal(currentOf('/editor/terms.html'), 'list', 'categories and tags are the list\'s');
  assert.equal(currentOf('/editor/rules.html'), 'inquiries', 'the forms\' rules are the messages\' screen\'s');
  assert.equal(currentOf('/editor/operations.html'), 'operations');
  assert.equal(currentOf('/editor/index.html'), null, 'the editor has no navigation');
  assert.equal(currentOf('/editor/'), null);
});

test('the answers are kept apart by person, role, place, plugins and edition', () => {
  const keys = new Set([site(admin), site(editor), site({ ...admin, name: 'other' }), site(admin, { blog: true }), site(admin, { plugins: true }), site(admin, { edition: { id: '2027', label: '2027', state: 'preparing' } })].map(cacheKey));
  assert.equal(keys.size, 6);
  assert.equal(cacheKey(site(admin)), cacheKey(site(admin)));
});

test('the forms\' messages say how many are unread', () => {
  assert.equal(inquiriesLabel(3), 'お問い合わせ（未読 3）');
  assert.equal(inquiriesLabel(0), 'お問い合わせ');
  assert.equal(inquiriesLabel('3'), 'お問い合わせ');
});
