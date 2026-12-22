import { execFileSync } from 'node:child_process';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { PASTE_PROBLEMS, SETTING_KEYS } from './editions-core.mjs';
import {
  ANALYTICS_BLOCKED, ANALYTICS_PRIVACY, analyticsState, CHOICES, FIELDS, KIND_WORDS, KINDS, kindNote, kindOf, MAX_SIDES, mediaSetting, pastedValue, previewOf,
  readSiteSettings, sameValues, SCRIPT_KEYS, sentValues, shownFields, siteProblems, siteRefusal, siteSettingsBody, TAG_MANAGER_PRIVACY, withKind,
  DEFAULT_ZONE, SITE_KEYS, zoneChoices, zoneLabel, zoneOffset,
  readSettingsHistory, settingsChanges, settingsRestoredWords, settingsRestoreQuestion, settingsRestoreRefusal, settingsVersionNames,
} from './settings-core.mjs';

const empty = Object.fromEntries(SITE_KEYS.map((k) => [k, '']));
const answer = (over = {}) => ({ wge: 1, ok: true, settings: { ...empty }, fixed: [], kind: 'none', kinds: ['site', 'blog', 'site-blog'], published: false, firstTime: true, hash: null, ...over });

test('every setting the server keeps has a field, in words, and the server keeps the same keys', () => {
  assert.deepEqual(FIELDS.map(([k]) => k).sort(), [...SITE_KEYS].sort());
  for (const [k, label, hint, group] of FIELDS) {
    assert.match(label, /[぀-ヿ一-鿿]/, `${k} is named in Japanese`);
    assert.ok(hint.length > 0, `${k} has a hint`);
    assert.ok(['names', 'langs', 'share', 'search', 'time'].includes(group), `${k} is in a group of the page`);
  }
  // SiteAdmin::KEYS: what the screen may set, by the same keys (a key added there is added here too):
  // an edition's (SETTING_KEYS) and the time zone, a site on its own's only (site-settings.md §12).
  const php = readFileSync(new URL('../server/SiteAdmin.php', import.meta.url), 'utf8');
  const block = /public const KEYS = \[([\s\S]*?)\];/.exec(php)[1];
  assert.deepEqual([...block.matchAll(/'([A-Za-z]+)' =>/g)].map((m) => m[1]).sort(), [...SITE_KEYS].sort());
  assert.deepEqual(SITE_KEYS.filter((k) => !SETTING_KEYS.includes(k)), ['timeZone'], 'an edition\'s settings have no time zone');
  for (const k of KINDS) assert.ok(KIND_WORDS[k].title && KIND_WORDS[k].hint, `${k} is said`);
  assert.deepEqual(CHOICES.pageType.map(([v]) => v), ['', 'article'], 'the page types Site::parseShare takes');
  assert.ok(MAX_SIDES.icon >= 160 && MAX_SIDES.image <= 4000, 'within what media.mjs makes (MAX_SIDE_MIN to MAX_SIDE_MAX)');
});

test('the answer is read: values, the operator\'s keys, the kind and the kinds it may become', () => {
  const got = readSiteSettings(answer({ settings: { ...empty, name: ' 合成の喫茶 ', unknown: 'x' }, fixed: ['name', 'nope'], kind: 'site', kinds: ['site', 'site-blog', 'none'], published: true, firstTime: false, hash: 'a'.repeat(64) }));
  assert.equal(got.settings.name, '合成の喫茶');
  assert.equal(got.settings.unknown, undefined);
  assert.deepEqual(got.fixed, ['name']);
  assert.equal(got.kind, 'site');
  assert.deepEqual(got.kinds, ['site', 'site-blog']);
  assert.equal(got.published, true);
  assert.equal(got.firstTime, false);
  assert.equal(got.hash, 'a'.repeat(64));
  assert.equal(readSiteSettings({ wge: 1, ok: false, reason: 'forbidden' }), null);
  assert.equal(readSiteSettings({ ok: true, settings: {} }), null, 'not the server\'s answer');
  assert.equal(readSiteSettings(answer({ hash: 'nope', problem: 'site.json is not JSON' })).hash, null);
  assert.equal(readSiteSettings(answer({ problem: 'site.json is not JSON' })).problem, 'site.json is not JSON');
  assert.deepEqual(readSiteSettings(answer({ kind: 'blog', kinds: [] })).kinds, ['blog'], 'the kind it is stays among those it may be');
});

test('choosing a kind lets go of what it has no use for, but never the operator\'s', () => {
  const site = { ...empty, name: '喫茶', langs: 'ja,en', nameEn: 'Cafe', icon: '/media/0123456789abcdef.png', pageType: 'article' };
  assert.deepEqual(withKind(site, 'blog'), { ...empty }, 'a blog alone: no name, no languages, no pictures');
  assert.deepEqual(withKind(site, 'site-blog'), site, 'a site with a blog keeps the site\'s');
  assert.equal(withKind({ ...site, blogTitle: 'お知らせ' }, 'site').blogTitle, '');
  assert.equal(withKind(site, 'blog', ['name']).name, '喫茶', 'a name of the operator\'s stays');
  assert.equal(kindOf(site), 'site');
  assert.equal(kindOf({ ...site, blogTitle: 'お知らせ' }), 'site-blog');
  assert.equal(kindOf({ ...empty, blogTitle: 'お知らせ' }), 'blog');
  assert.equal(kindOf(empty), 'none');
});

test('the fields shown follow the kind and the languages', () => {
  // The time zone: any kind's (site-settings.md §12).
  assert.deepEqual(shownFields('none', ''), ['timeZone']);
  assert.deepEqual(shownFields('blog', ''), ['blogTitle', 'verification', 'analytics', 'tagManager', 'timeZone'], 'Search Console, Google Analytics and Google Tag Manager: any kind of site');
  assert.deepEqual(shownFields('site', ''), ['name', 'langs', 'icon', 'image', 'pageType', 'verification', 'analytics', 'tagManager', 'timeZone']);
  assert.deepEqual(shownFields('site', 'ja,en'), ['name', 'langs', 'nameEn', 'icon', 'image', 'pageType', 'verification', 'analytics', 'tagManager', 'timeZone']);
  assert.deepEqual(shownFields('site-blog', 'en,ja'), ['name', 'blogTitle', 'langs', 'nameJa', 'icon', 'image', 'pageType', 'verification', 'analytics', 'tagManager', 'timeZone']);
});

test('what is wrong: the kind, the names a kind needs, and each value as the server checks it', () => {
  assert.deepEqual(Object.keys(siteProblems(empty, 'none')), ['kind']);
  assert.deepEqual(Object.keys(siteProblems(empty, 'site')), ['name']);
  assert.deepEqual(Object.keys(siteProblems(empty, 'site-blog')), ['name', 'blogTitle']);
  assert.deepEqual(siteProblems({ ...empty, name: '喫茶' }, 'site'), {});
  assert.deepEqual(Object.keys(siteProblems({ ...empty, name: 'a\nb' }, 'site')), ['name'], 'one line');
  assert.deepEqual(Object.keys(siteProblems({ ...empty, name: '喫茶', icon: 'img/icon.png' }, 'site')), ['icon'], 'a path from the site\'s root');
  assert.deepEqual(siteProblems({ ...empty, name: '喫茶', icon: '/media/0123456789abcdef.png', image: 'https://example.com/a.png' }, 'site'), {});
  assert.deepEqual(siteProblems({ ...empty, name: '喫茶', icon: 'bad path' }, 'site', ['icon']), {}, 'the operator\'s values are not said');
  assert.deepEqual(siteProblems({ ...empty, blogTitle: 'お知らせ', icon: 'bad path' }, 'blog'), {}, 'what a blog alone does not use is not said');
  assert.deepEqual(Object.keys(siteProblems({ ...empty, name: '喫茶', langs: 'ja,en', nameEn: 'x'.repeat(121) }, 'site')), ['nameEn']);
});

test('what a field no longer shows is let go before it is sent', () => {
  const site = { ...empty, name: '喫茶', langs: 'ja,en', nameEn: 'Cafe', nameJa: 'old', icon: '/media/0123456789abcdef.png' };
  assert.deepEqual(sentValues({ ...site, langs: '' }, 'site'), { ...empty, name: '喫茶', icon: '/media/0123456789abcdef.png' }, 'one language again: the other language\'s name goes');
  assert.equal(sentValues(site, 'site').nameEn, 'Cafe');
  assert.equal(sentValues(site, 'site').nameJa, '', 'a name for a language the site does not have goes');
  assert.equal(sentValues({ ...site, langs: 'en,ja' }, 'site').nameEn, '', 'the main language changed: its name is the site\'s name');
  assert.deepEqual(sentValues({ ...site, blogTitle: '日記' }, 'blog'), { ...empty, blogTitle: '日記' });
  assert.equal(sentValues({ ...site, langs: '' }, 'site', ['nameEn']).nameEn, 'Cafe', 'the operator\'s stay as they are (and are not sent)');
});

test('what is sent: the screen\'s values trimmed, never the operator\'s, and the hash read', () => {
  const body = siteSettingsBody({ ...empty, name: ' 喫茶 ', blogTitle: 'お知らせ ' }, ['blogTitle'], 'b'.repeat(64));
  assert.equal(body.expectedHash, 'b'.repeat(64));
  assert.equal(body.settings.name, '喫茶');
  assert.equal('blogTitle' in body.settings, false);
  assert.equal(Object.keys(body.settings).length, SITE_KEYS.length - 1);
  assert.equal(siteSettingsBody(empty, [], null).expectedHash, null);
  assert.ok(sameValues({ ...empty, name: '喫茶 ' }, { ...empty, name: '喫茶' }));
  assert.ok(!sameValues({ ...empty, name: '喫茶' }, empty));
});

test('a picture sent is kept as a path from the site\'s root, and shown where the editor has it', () => {
  assert.equal(mediaSetting('../media/0123456789abcdef.png'), '/media/0123456789abcdef.png');
  assert.equal(mediaSetting('../media/0123456789abcdef.webp'), '/media/0123456789abcdef.webp');
  assert.equal(mediaSetting('../media/0123456789abcdef.pdf'), null, 'not a picture');
  assert.equal(mediaSetting('../media/x.png'), null);
  assert.equal(mediaSetting(undefined), null);
  assert.equal(previewOf('/media/0123456789abcdef.png'), '../media/0123456789abcdef.png');
  assert.equal(previewOf('https://example.com/a.png'), 'https://example.com/a.png');
  assert.equal(previewOf('/img/icon.png', 'https://example.com/'), 'https://example.com/img/icon.png', 'the operator\'s, in the site\'s folder');
  assert.equal(previewOf('/img/icon.png'), null, 'without the site\'s address it cannot be seen');
  assert.equal(previewOf(''), null);
});

test('what the page says of the kind', () => {
  const read = (over) => readSiteSettings(answer(over));
  assert.match(kindNote(read({ kind: 'site', kinds: ['site', 'blog', 'site-blog'] })), /まだ何も公開していない/);
  assert.match(kindNote(read({ kind: 'site', kinds: ['site'], published: true })), /変更できません/);
  assert.match(kindNote(read({ kind: 'site', kinds: ['site', 'site-blog'], published: true })), /ブログを追加することだけ/);
  assert.match(kindNote(read({ kind: 'site', kinds: ['site', 'site-blog'], fixed: ['name'] })), /settings\.php/);
  assert.match(kindNote(read({ kind: 'site-blog', kinds: ['site-blog'], fixed: ['name', 'blogTitle'] })), /設定ファイル/);
});

test('refusals are said on their field, in the screen\'s words', () => {
  assert.deepEqual(siteRefusal({ reason: 'site-settings', key: 'name', message: '一度公開したサイトの形は変えられません' }), { field: 'name', text: '一度公開したサイトの形は変えられません' });
  assert.equal(siteRefusal({ reason: 'site-settings', key: 'icon', message: 'settings.icon, settings.image, settings.pageType: the site\'s icon must be …' }).field, 'icon');
  assert.doesNotMatch(siteRefusal({ reason: 'site-settings', key: 'icon', message: 'settings.icon: …' }).text, /settings\./, 'no key of the server\'s');
  assert.equal(siteRefusal({ reason: 'forbidden' }).text, 'サイト設定を変更できるのは管理者だけです。');
  assert.equal(siteRefusal({ reason: 'settings-changed' }).field, null);
});

test('Search Console and Google Analytics: shown for any kind, kept when the kind changes, sent as they are', () => {
  const token = 'fGBeZPfzbeHfcug7kdVRU0MRGBO8AasaTeK-bk_dH_M';
  const site = { ...empty, name: '喫茶', icon: '/media/0123456789abcdef.png', verification: token, analytics: 'G-T1ABC2DE3F' };
  assert.deepEqual(withKind(site, 'blog'), { ...empty, verification: token, analytics: 'G-T1ABC2DE3F' }, 'a blog alone keeps them');
  assert.deepEqual(sentValues({ ...site, blogTitle: '日記' }, 'blog'), { ...empty, blogTitle: '日記', verification: token, analytics: 'G-T1ABC2DE3F' }, 'and sends them (what is not sent is taken away)');
  assert.equal(sentValues(site, 'site', ['analytics']).analytics, 'G-T1ABC2DE3F', 'the operator\'s as they are');
  assert.equal(siteSettingsBody(site, ['analytics'], null).settings.analytics, undefined, 'and not sent');
  assert.deepEqual(Object.keys(siteProblems({ ...empty, blogTitle: '日記', analytics: 'UA-12345-1' }, 'blog')), ['analytics'], 'checked for a blog alone too');
  assert.deepEqual(siteProblems({ ...empty, name: '喫茶', analytics: 'UA-12345-1' }, 'site', ['analytics']), {}, 'the operator\'s are not said');
  assert.equal(pastedValue('verification', `<meta name="google-site-verification" content="${token}" />`).value, token);
  assert.equal(pastedValue('analytics', 'g-t1abc2de3f').value, 'G-T1ABC2DE3F');
  assert.equal(FIELDS.filter(([, , , group]) => group === 'search').length, 3);
});

test('Google Analytics where the site shares the editor\'s origin: not offered, or held', () => {
  const read = (over) => readSiteSettings(answer({ kind: 'site', firstTime: false, ...over }));
  assert.equal(read({ analyticsAllowed: true }).analyticsAllowed, true);
  assert.equal(read({}).analyticsAllowed, false, 'not said: not allowed (the server refuses anyway)');
  assert.equal(analyticsState(read({ analyticsAllowed: true, settings: { ...empty, analytics: 'G-T1ABC2DE3F' } })), 'on');
  assert.equal(analyticsState(read({ analyticsAllowed: false })), 'blocked');
  assert.equal(analyticsState(read({ analyticsAllowed: false, settings: { ...empty, analytics: 'G-T1ABC2DE3F' } })), 'held');
  assert.match(ANALYTICS_BLOCKED, /同じアドレス（オリジン）/);
  assert.match(ANALYTICS_PRIVACY, /Google に送られます/);
  assert.match(ANALYTICS_PRIVACY, /プライバシーポリシー/);
  assert.doesNotMatch(ANALYTICS_PRIVACY, /義務|違法|法律/, 'no legal advice');
});

test('Google Tag Manager: a field of its own in the search group, held as Google Analytics is, never with it', () => {
  const gtm = 'GTM-XXXXXXX';
  const site = { ...empty, name: '喫茶', tagManager: gtm };
  assert.deepEqual(SCRIPT_KEYS, ['analytics', 'tagManager']);
  assert.deepEqual(withKind(site, 'blog'), { ...empty, tagManager: gtm }, 'a blog alone keeps it');
  assert.equal(sentValues({ ...site, blogTitle: '日記' }, 'blog').tagManager, gtm, 'and sends it');
  assert.equal(pastedValue('tagManager', 'gtm-xxxxxxx').value, gtm, 'typed in small letters: sent in capitals');
  assert.equal(pastedValue('tagManager', `<script async src="https://www.googletagmanager.com/gtm.js?id=${gtm}"></script>`).value, gtm);
  assert.deepEqual(Object.keys(siteProblems({ ...empty, blogTitle: '日記', tagManager: 'G-T1ABC2DE3F' }, 'blog')), ['tagManager'], 'a measurement ID in its field: said there');
  assert.deepEqual(siteProblems({ ...site, analytics: 'G-T1ABC2DE3F' }, 'site'), { tagManager: PASTE_PROBLEMS.tagManager.both }, 'both: said on Tag Manager\'s field');
  assert.deepEqual(siteProblems({ ...site, analytics: 'G-T1ABC2DE3F' }, 'site', ['tagManager']), { analytics: PASTE_PROBLEMS.tagManager.both }, 'Tag Manager the operator\'s: said on the field that may change');
  assert.deepEqual(siteProblems({ ...site, analytics: 'G-T1ABC2DE3F' }, 'site', ['analytics']), { tagManager: PASTE_PROBLEMS.tagManager.both }, 'Google Analytics the operator\'s: said on Tag Manager\'s');
  assert.deepEqual(siteProblems({ ...site, analytics: '' }, 'site'), {}, 'Google Analytics taken away in the same save: none');
  const read = (over) => readSiteSettings(answer({ kind: 'site', firstTime: false, ...over }));
  assert.equal(analyticsState(read({ analyticsAllowed: true }), 'tagManager'), 'on', 'where Google\'s scripts may run (the same answer for both)');
  assert.equal(analyticsState(read({ analyticsAllowed: false }), 'tagManager'), 'blocked');
  assert.equal(analyticsState(read({ analyticsAllowed: false, settings: { ...empty, tagManager: gtm } }), 'tagManager'), 'held');
  assert.equal(analyticsState(read({ analyticsAllowed: false, settings: { ...empty, analytics: 'G-T1ABC2DE3F' } }), 'tagManager'), 'blocked', 'Google Analytics held is not Tag Manager held');
  assert.match(TAG_MANAGER_PRIVACY, /Google に接続/);
  assert.match(TAG_MANAGER_PRIVACY, /プライバシーポリシー/);
  assert.doesNotMatch(TAG_MANAGER_PRIVACY, /義務|違法|法律/, 'no legal advice');
  const [, label, hint] = FIELDS.find(([k]) => k === 'tagManager');
  assert.match(label, /タグ マネージャー/);
  assert.match(hint, /どちらか一方/, 'the hint says one or the other');
});

test('the time zone (site-settings.md §12): any kind\'s, Japan\'s as none, chosen from the server\'s list', () => {
  // Shown for every kind, and sent for each (a blog alone's too, never let go unseen).
  for (const kind of ['site', 'blog', 'site-blog', 'none']) assert.ok(shownFields(kind, '').includes('timeZone'), kind);
  assert.equal(sentValues({ ...empty, blogTitle: '日記', timeZone: 'Europe/Paris' }, 'blog').timeZone, 'Europe/Paris');
  assert.equal(withKind({ ...empty, timeZone: 'UTC' }, 'blog').timeZone, 'UTC', 'the kind changed: the zone stays');
  assert.ok(!sameValues({ ...empty, timeZone: 'UTC' }, empty), 'a zone chosen is a change to save');
  assert.equal(siteSettingsBody({ ...empty, timeZone: ' UTC ' }, [], null).settings.timeZone, 'UTC');
  assert.equal('timeZone' in siteSettingsBody(empty, ['timeZone'], null).settings, false, 'the operator\'s is never sent');
  // Read: Japan's is "" (the server keeps none for it); the list as the server gives it.
  const got = readSiteSettings(answer({ settings: { ...empty, timeZone: DEFAULT_ZONE }, timeZones: ['Asia/Tokyo', 'UTC', 'Europe/Paris', 3], fixed: ['timeZone'] }));
  assert.equal(got.settings.timeZone, '');
  assert.deepEqual(got.zones, ['Asia/Tokyo', 'UTC', 'Europe/Paris']);
  assert.deepEqual(got.fixed, ['timeZone']);
  assert.deepEqual(readSiteSettings(answer()).zones, [], 'an older server says none');
  // The list: Japan's and UTC first, then by region (in Japanese), each with how far from UTC.
  const winter = new Date('2026-12-12T00:00:00Z');
  assert.equal(zoneOffset('Asia/Tokyo', winter), 'UTC+09:00');
  assert.equal(zoneOffset('UTC', winter), 'UTC+00:00');
  assert.equal(zoneOffset('America/New_York', winter), 'UTC-05:00');
  assert.equal(zoneOffset('America/New_York', new Date('2026-07-01T00:00:00Z')), 'UTC-04:00', 'summer time, as it is now');
  assert.equal(zoneOffset('Mars/Base', winter), null, 'a zone the browser does not know: no offset');
  assert.equal(zoneLabel('Asia/Kolkata', winter), 'Asia/Kolkata（UTC+05:30）');
  assert.equal(zoneLabel('Mars/Base', winter), 'Mars/Base');
  const { top, groups } = zoneChoices(['Africa/Cairo', 'America/New_York', 'Asia/Seoul', 'Asia/Tokyo', 'Europe/Paris', 'UTC', 'Pacific/Auckland', 'Antarctica/Troll'], '', winter);
  assert.deepEqual(top, [['', '日本時間（Asia/Tokyo、UTC+09:00）'], ['UTC', 'UTC（協定世界時）']]);
  assert.deepEqual(groups.map(([region, list]) => [region, list.map(([z]) => z)]), [
    ['アジア', ['Asia/Seoul']], ['ヨーロッパ', ['Europe/Paris']], ['アメリカ', ['America/New_York']], ['アフリカ', ['Africa/Cairo']], ['太平洋', ['Pacific/Auckland']], ['南極', ['Antarctica/Troll']],
  ]);
  assert.deepEqual(zoneChoices(['Asia/Tokyo'], 'Asia/Calcutta', winter).top.map(([z]) => z), ['', 'UTC', 'Asia/Calcutta'], 'one chosen before that the list has not (renamed): kept, first');
  assert.deepEqual(zoneChoices(undefined, '', winter).groups, [], 'no list: Japan\'s and UTC only');
  // Refused on its own field.
  assert.deepEqual(siteRefusal({ reason: 'site-settings', key: 'timeZone', message: 'タイムゾーンは一覧から選んでください' }), { field: 'timeZone', text: 'タイムゾーンは一覧から選んでください' });
  const [, label, hint, group] = FIELDS.find(([k]) => k === 'timeZone');
  assert.equal(label, 'タイムゾーン');
  assert.equal(group, 'time');
  assert.match(hint, /予約した公開が実行される時刻と、記事の日付は変わりません/);
});

// ------------------------------------------------------------ the versions before (site-settings.md §6.2.6)

test('the settings\' versions are read as the server lists them; a name not of its form is left out', () => {
  const hash = 'a'.repeat(64);
  const got = readSettingsHistory({
    wge: 1, ok: true, hash, kept: 20, versions: [
      { name: 'site-20261213-050837-2.json', at: 1797139717000, hash, settings: { name: ' 合成の喫茶 ', timeZone: 'Asia/Tokyo', analytics: 7, other: 'x' }, current: true },
      { name: 'site-20000103-000000.json', at: 946857600000, hash: 'b'.repeat(64), settings: null, current: false, problem: 'site-20000103-000000.json is not JSON' },
      { name: 'site-20000107-000000.json', at: 946857600000, hash: null, settings: null, current: false, problem: 'larger than 64 KB' },
      { name: '../site.json', at: 1, hash, settings: {}, current: false },
      { name: 'theme-20000101-000000.json', at: 1, hash, settings: {}, current: false },
      { name: 'site-20000101-000000.json', at: 'soon', hash, settings: {}, current: false },
      'site-20000101-000000.json',
    ],
  });
  assert.deepEqual(got.versions.map((v) => v.name), ['site-20261213-050837-2.json', 'site-20000103-000000.json', 'site-20000107-000000.json']);
  assert.deepEqual(got.versions[0].settings, { ...empty, name: '合成の喫茶' }, 'each key a string, trimmed; Japan\'s zone is ""; a key not the site\'s left out');
  assert.equal(got.versions[0].current, true);
  assert.equal(got.versions[1].settings, null);
  assert.equal(got.versions[1].problem, 'site-20000103-000000.json is not JSON');
  assert.equal(got.versions[2].hash, null);
  assert.equal(got.kept, 20);
  assert.equal(got.hash, hash);
  assert.equal(readSettingsHistory({ wge: 1, ok: false, reason: 'not-found' }), null, 'a server without the way: none');
  assert.equal(readSettingsHistory({ wge: 1, ok: true }), null);
});

test('what a version would change: the fields by their names, the kind first, the operator\'s values apart', () => {
  const loaded = readSiteSettings(answer({ settings: { ...empty, name: '合成の喫茶', icon: '/media/0123456789abcdef.png' }, kind: 'site', firstTime: false }));
  assert.deepEqual(settingsChanges({ ...empty, name: '合成の喫茶', icon: '/media/0123456789abcdef.png' }, loaded), { changes: [], held: [], values: [] });
  assert.deepEqual(settingsChanges({ ...empty, name: '合成の喫茶店', blogTitle: 'お知らせ', timeZone: 'UTC' }, loaded),
    { changes: ['サイトの種類', 'サイト名', 'ブログ名', 'アイコン', 'タイムゾーン'], held: [], values: [] });
  const fixed = readSiteSettings(answer({ settings: { ...empty, name: '運営者の名前' }, fixed: ['name'], kind: 'site', firstTime: false }));
  assert.deepEqual(settingsChanges({ ...empty, name: '画面の名前', blogTitle: 'ニュース' }, fixed), { changes: ['サイトの種類', 'ブログ名'], held: ['サイト名'], values: [] },
    'a value the operator gives is not the version\'s (the kind is made with the operator\'s name)');
  assert.deepEqual(settingsChanges({ ...empty }, fixed), { changes: [], held: [], values: [] }, 'none in the version for the operator\'s key: nothing held back to say');
  // Every field's name is one the page shows.
  for (const [, label] of FIELDS) assert.ok(settingsChanges({ ...empty, ...Object.fromEntries(SITE_KEYS.map((k) => [k, 'x'])) }, readSiteSettings(answer())).changes.includes(label));
});

test('the words of putting a version back', () => {
  assert.equal(settingsVersionNames({ ...empty, name: '合成の喫茶', blogTitle: 'お知らせ' }), '「合成の喫茶」・「お知らせ」');
  assert.equal(settingsVersionNames({ ...empty }), '');
  assert.equal(settingsVersionNames(null), '');
  const asked = settingsRestoreQuestion('2026/12/13 14:08:37', { changes: ['サイト名'], held: ['アイコン'] }, true, true);
  assert.equal(asked, '「2026/12/13 14:08:37」のサイト設定を復元しますか？\n変わる項目: サイト名\nサーバーの設定ファイル（settings.php）で決まっている項目（アイコン）は、今の値のままです。\n今のサイト設定は変更履歴に残るので、あとで元に戻せます。公開中のページも更新します。\nこの画面で保存していない変更は失われます。');
  assert.equal(settingsRestoreQuestion('L', { changes: ['ブログ名'], held: [], values: [] }, false, false), '「L」のサイト設定を復元しますか？\n変わる項目: ブログ名\n今のサイト設定は変更履歴に残るので、あとで元に戻せます。');
  assert.equal(settingsRestoredWords('L', 3), '「L」のサイト設定を復元しました。公開中のページ 3 件を更新しました。');
  assert.equal(settingsRestoredWords('L', 0), '「L」のサイト設定を復元しました。');
  assert.equal(settingsRestoreRefusal({ ok: false, reason: 'version-unknown' }), 'この版は見つかりません。履歴を再読み込みしてください。');
  assert.match(settingsRestoreRefusal({ ok: false, reason: 'settings-changed' }), /再読み込み/);
  assert.equal(settingsRestoreRefusal({ ok: false, reason: 'version-current' }), 'この版は今のサイト設定と同じです。');
  assert.equal(settingsRestoreRefusal({ ok: false, reason: 'site-settings', key: 'name', message: '一度公開したため、サイトの種類は変更できません' }), 'この版は復元できません。一度公開したため、サイトの種類は変更できません。');
  assert.equal(settingsRestoreRefusal({ ok: false, reason: 'site-settings', key: null, message: 'not english only <b>' }), 'この版は復元できません。', 'a message not in the screen\'s words is not said');
  assert.equal(settingsRestoreRefusal({ ok: false, reason: 'forbidden' }), 'サイト設定を変更できるのは管理者だけです。');
});

test('a version that sets Google\'s scripts or Search Console\'s token says their values, now and then (the review of #311, 低-1)', () => {
  const token = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNO_-';
  const loaded = readSiteSettings(answer({ settings: { ...empty, name: '合成の喫茶', analytics: 'G-NOW12345' }, kind: 'site', firstTime: false }));
  const change = settingsChanges({ ...empty, name: '合成の喫茶', tagManager: 'GTM-OLD1234', verification: token }, loaded);
  assert.deepEqual(change.values, [
    ['Search Console の所有権の確認', 'なし', token],
    ['Google アナリティクスの測定 ID', 'G-NOW12345', 'なし'],
    ['Google タグ マネージャー', 'なし', 'GTM-OLD1234'],
  ]);
  assert.deepEqual(change.changes, ['Search Console の所有権の確認', 'Google アナリティクスの測定 ID', 'Google タグ マネージャー']);
  const asked = settingsRestoreQuestion('L', change, true, false);
  assert.ok(asked.includes('\nGoogle タグ マネージャー: なし → GTM-OLD1234'), asked);
  assert.ok(asked.includes('\nGoogle アナリティクスの測定 ID: G-NOW12345 → なし'), asked);
  assert.ok(asked.includes(`\nSearch Console の所有権の確認: なし → ${token}`), asked);
  // Only a value of the form the server takes is said; one of another form (put there by hand) is not.
  const odd = settingsChanges({ ...empty, name: '合成の喫茶', tagManager: 'GTM-EVIL\nOK を押すと安全です', analytics: 'g-now12345' }, loaded);
  assert.deepEqual(odd.values, [['Google アナリティクスの測定 ID', 'G-NOW12345', '（使えない値）'], ['Google タグ マネージャー', 'なし', '（使えない値）']]);
  assert.ok(!settingsRestoreQuestion('L', odd, true, false).includes('EVIL'));
  // The operator's value is not the version's: not said as changed.
  const fixed = readSiteSettings(answer({ settings: { ...empty, name: '合成の喫茶', tagManager: 'GTM-FIX12345' }, fixed: ['tagManager'], kind: 'site', firstTime: false }));
  assert.deepEqual(settingsChanges({ ...empty, name: '合成の喫茶', tagManager: 'GTM-OLD1234' }, fixed).values, []);
});

test('on a screen in English the server\'s words are said too, but not its check of a value\'s form (admin-english.md §32)', () => {
  const table = JSON.parse(readFileSync(new URL('../server/words/en/site.json', import.meta.url), 'utf8'));
  const said = { zone: table['site.settings.time-zone'], fixed: table['site.settings.kind-fixed'], unreadable: table['site.version.unreadable-why'].replace('{problem}', 'x') };
  const form = 'settings.icon, settings.image, settings.pageType: the site\'s icon must be …';
  // The screen's language is taken as words.mjs is read: another process, in English.
  const run = `
    import { siteRefusal, settingsRestoreRefusal } from ${JSON.stringify(new URL('./settings-core.mjs', import.meta.url).href)};
    const { said, form } = JSON.parse(process.env.SAID);
    const zone = (message) => siteRefusal({ reason: 'site-settings', key: 'timeZone', message });
    const restore = (message) => settingsRestoreRefusal({ reason: 'site-settings', key: null, message });
    console.log(JSON.stringify({ zone: zone(said.zone), zoneNone: zone(undefined), zoneForm: zone('settings.timeZone must be …'), fixed: restore(said.fixed), unreadable: restore(said.unreadable), form: restore(form), none: restore(''), japanese: zone('タイムゾーンは一覧から選んでください').text }));`;
  const out = JSON.parse(execFileSync(process.execPath, ['--input-type=module', '-e', run], { env: { ...process.env, WGE_LANG: 'en', SAID: JSON.stringify({ said, form }) }, encoding: 'utf8' }));
  assert.deepEqual(out, {
    zone: { field: 'timeZone', text: said.zone },
    zoneNone: { field: 'timeZone', text: 'Please choose a time zone from the list.' },
    zoneForm: { field: 'timeZone', text: 'Please choose a time zone from the list.' },
    fixed: `This version cannot be restored. ${said.fixed}.`,
    unreadable: `This version cannot be restored. ${said.unreadable}.`,
    form: 'This version cannot be restored.',
    none: 'This version cannot be restored.',
    japanese: 'タイムゾーンは一覧から選んでください',
  });
});
