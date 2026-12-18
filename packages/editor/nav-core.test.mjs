import { test } from 'node:test';
import assert from 'node:assert/strict';
import { cacheKey, currentOf, inquiriesLabel, navItems, NAV_ITEMS, placeOf, questionsFor, roleOf, rootScreensOf, siteWaysOf, subScreensFor, subTabsFor } from './nav-core.mjs';
import { NAV_ICONS } from './nav-icons.mjs';

const writer = { name: 'kaku', role: 'writer', can: ['edit'] };
const editor = { name: 'hen', role: 'editor', can: ['edit', 'publish'] };
const admin = { name: 'kan', role: 'admin', can: ['edit', 'publish', 'admin'] };
const site = (account, more = {}) => ({ wge: 1, ok: true, site: true, siteName: '合成の祭', siteUrl: 'https://fest.example/', account, ...more });
const both = (account, more = {}) => ({ ...site(account, more), blog: true });
const ADMIN_ITEMS = NAV_ITEMS.filter((i) => i.who === 'admin').map((i) => i.id);
const everyAnswer = new Set(['media', 'inquiries', 'users', 'settings', 'design', 'plugins', 'security', 'types', 'editions', 'import', 'cron']);

test('the place follows ping', () => {
  assert.equal(placeOf({ wge: 1, blog: true }), 'blog');
  assert.equal(placeOf({ wge: 1, site: true }), 'site');
  assert.equal(placeOf({ wge: 1, site: true, blog: true }), 'both');
  assert.equal(placeOf({ wge: 1 }), 'plain');
  assert.equal(placeOf(null), 'plain');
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
  assert.deepEqual(questionsFor(site(admin, { plugins: true })), ['media', 'inquiries', 'design', 'cron', 'users', 'settings', 'import', 'security', 'types', 'plugins', 'editions']);
  assert.deepEqual(questionsFor({ wge: 1, ok: true, blog: true, account: admin }), ['media', 'design', 'cron', 'users', 'settings', 'import', 'security']);
  assert.deepEqual(questionsFor({ wge: 1, ok: true, site: true, siteUrl: 'https://fest.example/' }), ['media', 'design', 'cron']);
  const edition = { wge: 1, ok: true, site: true, account: admin, edition: { id: '2027', label: '2027', state: 'preparing' } };
  assert.ok(questionsFor(edition).includes('editions'));
  assert.ok(!questionsFor({ ...edition, account: editor }).includes('editions'));
});

test('the items: a writer and an editor never have an admin\'s, whatever is answered', () => {
  for (const account of [writer, editor]) {
    const ids = navItems(both(account, { types: [{ id: 'shop' }] }), everyAnswer).map((i) => i.id);
    assert.deepEqual(ids.filter((id) => ADMIN_ITEMS.includes(id)), [], account.role);
  }
  assert.deepEqual(navItems(site(writer), everyAnswer).map((i) => i.id), ['home', 'pages', 'media', 'parts'], 'a site writer without data types');
  assert.deepEqual(navItems(site(writer, { types: [{ id: 'shop' }] }), everyAnswer).map((i) => i.id), ['home', 'pages', 'data', 'media', 'parts']);
  assert.deepEqual(navItems(site(editor), everyAnswer).map((i) => i.id), ['home', 'pages', 'media', 'inquiries', 'parts']);
});

test('the items: an admin\'s are organized into Content, Design, Plugins, and Admin groups', () => {
  assert.deepEqual(navItems(site(admin), new Set()).map((i) => i.id), ['home', 'pages', 'parts']);
  const allBoth = navItems(both(admin, { types: [{ id: 'shop' }] }), everyAnswer);
  assert.deepEqual([...new Set(allBoth.map((i) => i.group))], ['', 'コンテンツ', 'デザイン', 'プラグイン', '管理・運用']);
  assert.deepEqual(allBoth.map((i) => i.id), ['home', 'posts', 'pages', 'data', 'media', 'inquiries', 'parts', 'theme', 'plugins', 'users', 'security', 'settings', 'operations']);
  // Blog-only: posts, no pages/data.
  const blogOnly = navItems({ wge: 1, blog: true, parts: true, account: admin }, everyAnswer);
  assert.ok(blogOnly.some((i) => i.id === 'posts'));
  assert.ok(!blogOnly.some((i) => i.id === 'pages' || i.id === 'data'));
  assert.ok(blogOnly.some((i) => i.id === 'parts'));
  // Site-only: pages, data (for admin with types), no posts.
  const siteOnly = navItems(site(admin), everyAnswer);
  assert.ok(!siteOnly.some((i) => i.id === 'posts'));
  assert.ok(siteOnly.some((i) => i.id === 'pages' && i.href === 'pages.html'));
  assert.ok(siteOnly.some((i) => i.id === 'data' && i.href === 'data.html'));
  for (const item of allBoth) assert.ok(item.label !== '' && /^[a-z]+\.html$/.test(item.href), item.id);
  for (const item of allBoth) assert.ok(Object.hasOwn(NAV_ICONS, item.icon), `${item.id}: an icon`);
});

test('the plugins\' screens: in the group 「プラグイン」 after its own item (plugin-admin-ui.md §3.2)', () => {
  const screens = [{ id: 'stall-map', label: '出展の地図', who: 'edit' }, { id: 'tally', label: '集計', who: 'admin' }];
  const all = navItems(site(admin), everyAnswer, screens);
  assert.deepEqual([...new Set(all.map((i) => i.group))], ['', 'コンテンツ', 'デザイン', 'プラグイン', '管理・運用']);
  assert.deepEqual(all.filter((i) => i.group === 'プラグイン').map((i) => i.id), ['plugins', 'plugin-ui-stall-map', 'plugin-ui-tally']);
  assert.deepEqual(all.filter((i) => i.id.startsWith('plugin-ui-')), [
    { id: 'plugin-ui-stall-map', href: 'plugin-ui.html#id=stall-map', label: '出展の地図', group: 'プラグイン', icon: 'screen' },
    { id: 'plugin-ui-tally', href: 'plugin-ui.html#id=tally', label: '集計', group: 'プラグイン', icon: 'screen' },
  ]);
  const writerItems = navItems(site(writer), everyAnswer, [screens[0]]);
  assert.deepEqual(writerItems.map((i) => i.id), ['home', 'pages', 'media', 'parts', 'plugin-ui-stall-map']);
  assert.deepEqual(navItems(site(admin), everyAnswer, []), navItems(site(admin), everyAnswer));
  assert.deepEqual(navItems(site(admin), everyAnswer, [{ id: 'Bad Id', label: 'x' }, { id: 'ok', label: '' }, null, { id: 'ok2' }]).filter((i) => i.id.startsWith('plugin-ui-')), []);
  assert.equal(navItems(site(admin), everyAnswer, [{ id: 'p', label: '<b>x</b>' }]).find((i) => i.id === 'plugin-ui-p').label, '<b>x</b>');
  assert.deepEqual(navItems(site(admin), everyAnswer, [{ id: 'zeta', label: 'Z' }, { id: 'alpha', label: 'A' }, { id: 'mid-1', label: 'M' }]).filter((i) => i.id.startsWith('plugin-ui-')).map((i) => i.id), ['plugin-ui-alpha', 'plugin-ui-mid-1', 'plugin-ui-zeta']);
});

test('an edition\'s editor (/e/<id>/editor/) on a server on its own: the site\'s screens are the root\'s', () => {
  const at = { root: '/', id: '2026' };
  const live = site(admin, { edition: { id: '2026', label: '2026', state: 'live' }, types: [{ id: 'shop' }] });
  const preparing = site(admin, { edition: { id: '2027', label: '2027', state: 'preparing' }, types: [{ id: 'shop' }] });
  const past = site(admin, { edition: { id: '2025', label: '2025', state: 'past' } });
  assert.equal(rootScreensOf(live, null), null);
  assert.deepEqual(rootScreensOf(live, at), { root: '/', live: true });
  assert.deepEqual(rootScreensOf(site(admin), at), { root: '/', live: true });
  assert.deepEqual(rootScreensOf(preparing, { root: '/cms/', id: '2027' }), { root: '/cms/', live: false });
  assert.equal(rootScreensOf({ wge: 1, ok: true, site: true, edition: { id: '2027', label: '2027', state: 'preparing' } }, at), null);
  const liveItems = navItems(live, everyAnswer, [{ id: 'tally', label: '集計' }], at);
  const href = Object.fromEntries(liveItems.map((i) => [i.id, i.href]));
  for (const id of ['home', 'pages', 'data', 'media', 'parts']) assert.equal(href[id], `${id}.html`, `${id}: edition-own`);
  for (const id of ['inquiries', 'theme', 'plugins', 'users', 'security', 'settings', 'operations']) assert.ok(href[id].startsWith('/editor/'), `${id}: root's`);
  assert.equal(href['plugin-ui-tally'], '/editor/plugin-ui.html#id=tally');
  // Preparing / past: only edition-own + editions link at root.
  const prepItems = navItems(preparing, everyAnswer, [{ id: 'tally', label: '集計' }], { root: '/cms/', id: '2027' });
  assert.deepEqual(prepItems.map((i) => i.id), ['home', 'pages', 'data', 'media', 'parts', 'design', 'editions']);
  assert.equal(prepItems.find((i) => i.id === 'editions').href, '/cms/editor/editions.html');
  assert.equal(prepItems.find((i) => i.id === 'pages').href, 'pages.html');
  const pastItems = navItems(past, everyAnswer, [], { root: '/cms/', id: '2025' });
  assert.deepEqual(pastItems.map((i) => i.id), ['home', 'pages', 'media', 'parts', 'design', 'editions']);
  assert.deepEqual(navItems(site(writer, { edition: preparing.edition }), everyAnswer, [], at).map((i) => i.id), ['home', 'pages', 'media', 'parts']);
});

test('sub-tabs connect grouped screens consistently and respect role & edition', () => {
  assert.deepEqual(subTabsFor('/editor/posts.html', both(editor), everyAnswer).map((t) => [t.id, t.current]), [['posts', true], ['terms', false]]);
  assert.deepEqual(subTabsFor('/editor/posts.html', both(writer), everyAnswer), [], 'writers do not manage terms');
  assert.deepEqual(subTabsFor('/editor/data.html', site(admin), everyAnswer).map((t) => [t.id, t.current]), [['data', true], ['types', false]]);
  assert.deepEqual(subTabsFor('/editor/data.html', site(editor), everyAnswer), [], 'editors do not configure types');
  assert.deepEqual(subTabsFor('/editor/theme.html', site(admin), everyAnswer).map((t) => [t.id, t.current]), [['theme', true], ['design', false]]);
  assert.deepEqual(subTabsFor('/editor/settings.html', site(admin), everyAnswer).map((t) => [t.id, t.current]), [['settings', true], ['redirects', false], ['editions', false]]);
  assert.deepEqual(subTabsFor('/editor/operations.html', site(admin), everyAnswer).map((t) => [t.id, t.current]), [['operations', true], ['source', false], ['import', false]]);
  assert.deepEqual(subTabsFor('/editor/inquiries.html', site(admin), everyAnswer).map((t) => [t.id, t.current]), [['inquiries', true], ['rules', false]]);
  assert.deepEqual(subTabsFor('/editor/pages.html', site(admin), everyAnswer), []);
  // Sub-screens for Ctrl+K search.
  const subs = subScreensFor(both(admin), everyAnswer);
  for (const id of ['terms', 'types', 'rules', 'fonts', 'redirects', 'editions', 'source', 'import']) {
    assert.ok(subs.some((s) => s.id === id), `sub-screen ${id} searchable`);
  }
});

test('what the screens read of the site\'s own: beside the page, the root\'s from the live one, none from a preparing or a past one', () => {
  const at = { root: '/cms/', id: '2026' };
  const live = site(admin, { edition: { id: '2026', label: '2026', state: 'live' } });
  const preparing = site(admin, { edition: { id: '2027', label: '2027', state: 'preparing' } });
  const past = site(admin, { edition: { id: '2025', label: '2025', state: 'past' } });
  for (const [ping, where] of [[live, null], [site(admin), null], [{ wge: 1, ok: true, site: true, edition: preparing.edition }, at], [null, at], [null, null]]) {
    const ways = siteWaysOf(ping, where);
    assert.equal(ways.api, '../api');
    assert.equal(ways.page('operations.html'), 'operations.html');
  }
  for (const ping of [live, site(admin), site(writer, { edition: live.edition })]) {
    const ways = siteWaysOf(ping, at);
    assert.equal(ways.api, '/cms/api');
    assert.equal(ways.page('security.html'), '/cms/editor/security.html');
  }
  assert.equal(siteWaysOf(preparing, at), null);
  assert.equal(siteWaysOf(past, at), null);
});

test('the icons: each a list of path data, drawn with the item\'s color', () => {
  for (const [name, paths] of Object.entries(NAV_ICONS)) {
    assert.ok(Array.isArray(paths) && paths.length > 0, name);
    for (const d of paths) assert.match(d, /^M[0-9 .,\-a-zA-Z]+$/, name);
  }
});

test('the screen\'s own item, for aria-current', () => {
  assert.equal(currentOf('/editor/plugin-ui.html', '#id=stall-map'), 'plugin-ui-stall-map');
  assert.equal(currentOf('/editor/plugin-ui.html', '#id=Bad'), null);
  assert.equal(currentOf('/editor/home.html'), 'home');
  assert.equal(currentOf('/e/2027/editor/posts.html'), 'posts');
  assert.equal(currentOf('/editor/terms.html'), 'posts');
  assert.equal(currentOf('/editor/pages.html'), 'pages');
  assert.equal(currentOf('/editor/data.html'), 'data');
  assert.equal(currentOf('/editor/types.html'), 'data');
  assert.equal(currentOf('/editor/parts.html'), 'parts');
  assert.equal(currentOf('/editor/theme.html'), 'theme');
  assert.equal(currentOf('/editor/design.html'), 'theme');
  assert.equal(currentOf('/editor/users.html'), 'users');
  assert.equal(currentOf('/editor/inquiries.html'), 'inquiries');
  assert.equal(currentOf('/editor/rules.html'), 'inquiries');
  assert.equal(currentOf('/editor/settings.html'), 'settings');
  assert.equal(currentOf('/editor/redirects.html'), 'settings');
  assert.equal(currentOf('/editor/editions.html'), 'settings');
  assert.equal(currentOf('/editor/operations.html'), 'operations');
  assert.equal(currentOf('/editor/source.html'), 'operations');
  assert.equal(currentOf('/editor/import.html'), 'operations');
  assert.equal(currentOf('/editor/index.html'), null);
});

test('cache key and unread label', () => {
  assert.notEqual(cacheKey(site(admin)), cacheKey(site(writer)));
  assert.notEqual(cacheKey(site(admin)), cacheKey(site(admin, { types: [{ id: 'shop' }] })));
  assert.equal(inquiriesLabel(0), 'お問い合わせ');
  assert.equal(inquiriesLabel(3), 'お問い合わせ（未読 3）');
});
