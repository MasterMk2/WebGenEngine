import { test } from 'node:test';
import assert from 'node:assert/strict';
import { cacheKey, currentOf, inquiriesLabel, listLabel, NAV_ICONS, navItems, NAV_ITEMS, placeOf, questionsFor, roleOf } from './nav-core.mjs';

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
  assert.deepEqual(questionsFor(site(admin, { plugins: true })), ['media', 'inquiries', 'design', 'cron', 'settings', 'import', 'security', 'types', 'plugins']);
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
  assert.deepEqual(Object.fromEntries(['', 'コンテンツ', 'デザイン', 'プラグイン', '設定', 'ツール'].map((g) => [g, all.filter((i) => i.group === g).map((i) => i.id)])), {
    '': ['home'],
    コンテンツ: ['list', 'media', 'inquiries'],
    デザイン: ['theme', 'design'],
    プラグイン: ['plugins'],
    設定: ['settings', 'types', 'editions', 'redirects', 'security'],
    ツール: ['operations', 'source', 'import'],
  });
  assert.deepEqual(navItems(site(admin), new Set(['settings'])).map((i) => i.id), ['home', 'list', 'theme', 'settings', 'source'], 'the settings answer the theme and the source too');
  assert.deepEqual(navItems(site(admin), new Set(['import'])).map((i) => i.id), ['home', 'list', 'redirects', 'import']);
  assert.equal(navItems(site(admin), everyAnswer).find((i) => i.id === 'list').label, 'ページ一覧');
  assert.equal(navItems({ wge: 1, blog: true, account: admin }, everyAnswer).find((i) => i.id === 'list').label, '記事一覧');
  for (const item of all) assert.ok(item.label !== '' && /^[a-z]+\.html$/.test(item.href), item.id);
});

test('each item has its own picture, drawn of known parts only', () => {
  const all = navItems(site(admin), everyAnswer, [{ id: 'p', label: 'P' }]);
  for (const item of all) assert.ok(Object.hasOwn(NAV_ICONS, item.icon), item.id);
  const fixed = NAV_ITEMS.map((i) => i.icon);
  assert.equal(new Set(fixed).size, fixed.length, 'no two items share a picture');
  assert.ok(!fixed.includes('screen'), 'the plugins\' screens\' picture is theirs alone');
  // Only shapes, with only geometry: nothing that loads, links or runs.
  for (const [name, parts] of Object.entries(NAV_ICONS)) {
    for (const [tag, attrs] of parts) {
      assert.ok(['path', 'rect', 'circle', 'ellipse'].includes(tag), `${name}: ${tag}`);
      for (const k of Object.keys(attrs)) assert.ok(['d', 'x', 'y', 'width', 'height', 'rx', 'cx', 'cy', 'r', 'ry'].includes(k), `${name}: ${k}`);
    }
  }
});

test('the plugins\' screens: in the group 「プラグイン」, after the plugins\' item, as the server gave them to this person (plugin-admin-ui.md §3.2)', () => {
  const screens = [{ id: 'stall-map', label: '出展の地図', who: 'edit' }, { id: 'tally', label: '集計', who: 'admin' }];
  // An admin: the group 「プラグイン」 between the design's and the settings', its screens after the plugins' item.
  const all = navItems(site(admin), everyAnswer, screens);
  assert.deepEqual([...new Set(all.map((i) => i.group))], ['', 'コンテンツ', 'デザイン', 'プラグイン', '設定', 'ツール']);
  assert.deepEqual(all.filter((i) => i.group === 'プラグイン').map((i) => i.id), ['plugins', 'plugin-ui-stall-map', 'plugin-ui-tally']);
  assert.deepEqual(all.filter((i) => i.group === 'プラグイン' && i.id !== 'plugins'), [
    { id: 'plugin-ui-stall-map', href: 'plugin-ui.html#id=stall-map', label: '出展の地図', group: 'プラグイン', icon: 'screen' },
    { id: 'plugin-ui-tally', href: 'plugin-ui.html#id=tally', label: '集計', group: 'プラグイン', icon: 'screen' },
  ]);
  // A writer: what the server gave (it gives one only the screens it may open); no admin's group then.
  const writerItems = navItems(site(writer), everyAnswer, [screens[0]]);
  assert.deepEqual(writerItems.map((i) => i.id), ['home', 'list', 'media', 'plugin-ui-stall-map']);
  // Without the plugins' item (not answered): the screens still in their group, before the settings'.
  assert.deepEqual(navItems(site(admin), new Set(['settings']), [screens[0]]).map((i) => i.id), ['home', 'list', 'theme', 'plugin-ui-stall-map', 'settings', 'source']);
  // None given, or a row not well formed: nothing (the group has the plugins' item alone; a writer's has none).
  assert.deepEqual(navItems(site(admin), everyAnswer, []), navItems(site(admin), everyAnswer));
  assert.deepEqual(navItems(site(admin), everyAnswer, [{ id: 'Bad Id', label: 'x' }, { id: 'ok', label: '' }, null, { id: 'ok2' }]).filter((i) => i.group === 'プラグイン').map((i) => i.id), ['plugins']);
  assert.deepEqual(navItems(site(writer), everyAnswer, [{ id: 'Bad Id', label: 'x' }]).filter((i) => i.group === 'プラグイン'), [], 'no empty group');
  // The label is the plugin's, as the server gave it (the page writes it as text).
  assert.equal(navItems(site(admin), everyAnswer, [{ id: 'p', label: '<b>x</b>' }]).find((i) => i.id === 'plugin-ui-p').label, '<b>x</b>');
  // In the plugins' ids' order (§3.2), whatever order they came in.
  assert.deepEqual(navItems(site(admin), everyAnswer, [{ id: 'zeta', label: 'Z' }, { id: 'alpha', label: 'A' }, { id: 'mid-1', label: 'M' }]).filter((i) => i.group === 'プラグイン').map((i) => i.id), ['plugins', 'plugin-ui-alpha', 'plugin-ui-mid-1', 'plugin-ui-zeta']);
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
