import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  answerOf, archivePathProblem, checkNew, createBody, createOutcome, editionAbout, editionIn, editionPageHref, fileRows, manageRefusal, pendingWords, planLines, postsToChoose, problemWords,
  readEditions, readList, readPlan, readPreview, readSettings, readUndoLook, refusal, removeOutcome, rootPathOf, sameSettings, serverRoot, settingsBody,
  settingsProblems, settingsRefusal, stateLine, switchBody, switchDetails, switchOutcome, timeText, undoDetails, undoOutcome,
  OWN_VISIBILITY, leftWords, placeWords, revokeDone, sweepDone, viewLinkOf, visibilityBadge, visibilityBody, visibilityChoices, visibilityDone, visibilityEffects,
  visibilityOutcome, visibilityRefusal,
  analyticsFrom, PASTE_PROBLEMS, pastedFrom, SEARCH_KEYS, searchProblem, searchValue, tagManagerFrom, verificationFrom,
} from './editions-core.mjs';

test('the server\'s own ways are at its root, also from an edition\'s editor', () => {
  assert.equal(serverRoot('/site-editor/e/2027/editor/editions.html'), '/site-editor/');
  assert.equal(serverRoot('/site-editor/editor/editions.html'), '/site-editor/');
  assert.equal(serverRoot('/e/2027/editor/editions.html'), '/');
  assert.equal(serverRoot('/editor/editions.html'), '/');
  assert.equal(serverRoot('/editor/'), '/');
  assert.equal(serverRoot('/site-editor/e/2027/api/ping'), null, 'not an editor\'s page');
  assert.equal(serverRoot('/editions.html'), null);
  assert.equal(editionIn('/site-editor/e/2027/editor/editions.html'), '2027');
  assert.equal(editionIn('/site-editor/editor/editions.html'), null);
});

test('a page of the files of an edition: the edition named after #, else the one of its address', () => {
  assert.equal(editionPageHref('types', '2027'), 'types.html#e=2027');
  assert.equal(editionAbout('#e=2027', '/site-editor/e/2026/editor/types.html'), '2027', 'opened beside the list of another');
  assert.equal(editionAbout('#x=1&e=2026-thanks', '/e/2026/editor/types.html'), '2026-thanks');
  assert.equal(editionAbout('', '/site-editor/e/2026/editor/types.html'), '2026');
  assert.equal(editionAbout('#e=Bad!', '/site-editor/e/2026/editor/types.html'), '2026', 'not an id: that of the address');
  assert.equal(editionAbout('#e=2027x&', '/editor/types.html'), '2027x');
  assert.equal(editionAbout('', '/site-editor/editor/types.html'), null);
});

test('the list of editions, in the form the server writes it', () => {
  const list = readEditions({ wge: 1, ok: true, editions: [
    { id: '2026', label: '2026 年のサイト', state: 'live', url: 'https://fest.example/', createdAt: 1, switchedAt: null },
    { id: '2027', label: '2027 年のサイト', state: 'preparing', url: null, createdAt: 2 },
    { id: '2025', label: '2025 年のサイト', state: 'past', url: 'https://fest.example/2025/', createdAt: 0, archivePath: '2025' },
    { id: 'Bad!', label: 'x', state: 'live' },
    { id: 'x', label: 'x', state: 'gone' },
    { id: 'y', label: 'y', state: 'live', url: 'javascript:alert(1)' },
  ] });
  assert.deepEqual(list.map((e) => [e.id, e.state, e.url, e.archivePath]), [
    ['2026', 'live', 'https://fest.example/', null],
    ['2027', 'preparing', null, null],
    ['2025', 'past', 'https://fest.example/2025/', '2025'],
    ['y', 'live', null, null],
  ]);
  assert.equal(readEditions({ wge: 1, ok: false, reason: 'not-found' }), null);
  assert.equal(readEditions({ editions: [] }), null, 'not an answer of the API');
  assert.equal(stateLine(list[2]), '過去（サイトの 2025/ に残しています）');
  assert.equal(stateLine(list[1]), '準備中（確認用サイトに表示。検索エンジンには表示されません）');
  assert.equal(stateLine(list[0]), '公開中');
});

test('the name tag and the id are checked as the server checks them', () => {
  assert.deepEqual(checkNew('2027 年のサイト', '2027', ['2026']), { label: null, id: null });
  assert.match(checkNew('  ', '2027').label, /表示名を入力して/);
  assert.match(checkNew('あ'.repeat(61), '2027').label, /60 文字/);
  assert.equal(checkNew('あ'.repeat(60), '2027').label, null);
  assert.match(checkNew('x', '').id, /入力してください/);
  assert.match(checkNew('x', '2027!').id, /英小文字/);
  assert.match(checkNew('x', '-2027').id, /英小文字/);
  assert.match(checkNew('x', 'A2027').id, /英小文字/);
  assert.match(checkNew('x', '2026', ['2026']).id, /すでに使われて/);
});

test('the body sent for each way', () => {
  const chosen = { way: 'copy', label: ' 2027 年のサイト ', id: '2027', from: '2026', what: { pages: true, parts: true, look: true, design: false }, entries: ['event'] };
  assert.deepEqual(createBody(chosen), { id: '2027', label: '2027 年のサイト', copy: { from: '2026', pages: true, parts: true, look: true, design: false, entries: ['event'] } });
  assert.deepEqual(createBody(chosen, true), { copy: { from: '2026', pages: true, parts: true, look: true, design: false, entries: ['event'] }, dryRun: true }, 'a look needs no name tag nor id');
  assert.deepEqual(createBody({ ...chosen, what: { look: false } }).copy, { from: '2026', pages: true, parts: true, look: false, design: true, entries: [] }, 'no things without the look; what is not said is copied');
  assert.deepEqual(createBody({ ...chosen, way: 'look' }), { id: '2027', label: '2027 年のサイト', filesFrom: '2026' });
  assert.deepEqual(createBody({ ...chosen, way: 'blank' }), { id: '2027', label: '2027 年のサイト' });
});

const plan = {
  from: '2026', pages: 16, translations: 8, parts: 4,
  entries: [{ type: 'event', label: '企画', items: 30, copied: true }, { type: 'shop', label: '出店', items: 12, copied: false }],
  posts: 3, media: 23, mediaMissing: 1, look: ['theme.json', 'types.json'], design: true,
  plugins: [{ id: 'menu', name: '折りたたみメニュー' }], skipped: [{ id: 'old-en', reason: 'original' }],
  links: { count: 2, sample: [{ from: 'part-header', to: '/access.html' }, { from: 'data-event-x', to: 'data-room-r1' }] },
};

test('a plan is read only in the form the server writes it', () => {
  assert.equal(readPlan(plan), plan);
  assert.equal(readPlan(null), null);
  assert.equal(readPlan({ pages: '16', entries: [] }), null);
});

test('a plan in words: what is copied, what is left, what to do after', () => {
  const lines = planLines(plan);
  assert.deepEqual(lines.map((l) => l.kind), ['took', 'note', 'todo', 'note', 'note', 'note']);
  assert.equal(lines[0].text, 'コピーする内容: ページ 16（翻訳 8 を含む）・ヘッダーとフッター 4・企画のデータ 30・画像 23・見た目・フォント。ページとデータはすべて下書きになります。');
  assert.equal(lines[1].text, 'ブログの記事 3 件はコピーしません（ブログはエディションをまたいで共通です）。');
  assert.equal(lines[2].text, 'プラグイン「折りたたみメニュー」は、作成後に新しいエディションで有効にし直してください。');
  assert.match(lines[5].text, /^コピーしないページやデータへのリンクが 2 個あります（例: \/access\.html）。/);
  const nothing = planLines({ ...plan, pages: 0, translations: 0, parts: 0, entries: [], posts: 0, media: 0, mediaMissing: 0, look: [], design: false, plugins: [], skipped: [], links: { count: 0, sample: [] } });
  assert.deepEqual(nothing, [{ kind: 'took', text: 'コピーする内容はありません。' }]);
});

test('a refusal in the screen\'s words, by the field it is about', () => {
  assert.deepEqual(refusal({ reason: 'edition-exists' }), { field: 'id', text: 'この名前はすでに使われています。' });
  assert.equal(refusal({ reason: 'edition-label' }).field, 'label');
  assert.deepEqual(refusal({ reason: 'edition-copy', key: 'copy.entries', message: '件を写すときは…' }), { field: 'entries', text: '件を写すときは…' });
  assert.equal(refusal({ reason: 'edition-copy', key: 'site', message: 'm' }).field, null);
  assert.equal(refusal({ reason: 'copy-source' }).field, 'from');
  assert.match(refusal({ reason: 'busy' }).text, /公開の切り替え/);
  assert.match(refusal({ reason: 'no-answer' }).text, /再読み込みして/);
  assert.equal(refusal({ reason: 'other', message: 'なにか' }).text, 'なにか');
});

// ------------------------------------------------------------ managing (editions.md §8.4)

test('an answer that did not come is told from a refusal', () => {
  assert.deepEqual(answerOf(0, null), { ok: false, reason: 'no-answer' }, 'the connection failed');
  assert.deepEqual(answerOf(502, { wge: 1, ok: false, reason: 'unavailable' }), { ok: false, reason: 'no-answer' }, 'a front that stopped waiting, whatever its body');
  assert.deepEqual(answerOf(504, null), { ok: false, reason: 'no-answer' });
  assert.deepEqual(answerOf(500, null), { ok: false, reason: 'no-answer' }, 'a server\'s error without its own answer');
  assert.deepEqual(answerOf(200, null), { ok: false, reason: 'no-answer' }, 'a body cut on its way');
  const failed = { wge: 1, ok: false, reason: 'switch-failed', recovered: true };
  assert.equal(answerOf(500, failed), failed, 'the server\'s own 500 is read');
  assert.equal(answerOf(409, { wge: 1, ok: false, reason: 'busy' }).reason, 'busy');
  assert.deepEqual(answerOf(403, { error: 'x' }), { ok: false, reason: 'forbidden' }, 'a front\'s refusal not in the server\'s form');
  assert.deepEqual(answerOf(404, null), { ok: false, reason: 'blocked' }, 'a way the front does not pass');
});

const listed = (over = {}) => ({ wge: 1, ok: true, editions: [
  { id: '2026', label: '2026 年のサイト', state: 'live', url: 'https://fest.example/', createdAt: 1, switchedAt: 5 },
  { id: '2027', label: '2027 年のサイト', state: 'preparing', url: null, createdAt: 2, switchedAt: null },
], switching: false, lastSwitch: null, ...over });

test('the list with its switch, as read again', () => {
  const l = readList(listed({ lastSwitch: { n: 3, from: '2025', to: '2026', archivePath: '2025', at: 9, undone: false, undoneAt: null } }));
  assert.equal(l.switching, false);
  assert.deepEqual(l.lastSwitch, { n: 3, from: '2025', to: '2026', archivePath: '2025', at: 9, undone: false, undoneAt: null });
  assert.equal(l.editions[0].switchedAt, 5);
  assert.equal(readList(listed({ lastSwitch: { n: 'x' } })).lastSwitch, null, 'a last switch not in its form');
  assert.equal(readList(listed({ switching: true })).switching, true);
  assert.equal(readList({ wge: 1, ok: false, reason: 'not-found' }), null);
});

test('what happened to a change whose answer did not come', () => {
  const before = { n: 3, from: '2025', to: '2026', archivePath: '2025', at: 9, undone: false, undoneAt: null };
  const after = (over) => readList(listed(over));
  assert.equal(switchOutcome(before, after({ lastSwitch: { ...before, n: 4, from: '2026', to: '2027' } }), '2027'), 'done');
  assert.equal(switchOutcome(null, after({ lastSwitch: { ...before, n: 1, to: '2027' } }), '2027'), 'done', 'the first switch');
  assert.equal(switchOutcome(before, after({ lastSwitch: before }), '2027'), 'not-done', 'the last one is still the one before');
  const earlier = { ...before, to: '2027' };
  assert.equal(switchOutcome(earlier, after({ lastSwitch: earlier }), '2027'), 'not-done', 'a switch to the same one recorded before it was asked is not this one');
  assert.equal(switchOutcome(before, after({ lastSwitch: before, switching: true }), '2027'), 'running');
  assert.equal(switchOutcome(before, after({ lastSwitch: { ...before, n: 4, to: '2027', undone: true } }), '2027'), 'not-done', 'made and already taken back: not this one\'s doing to say done');
  assert.equal(switchOutcome(before, null, '2027'), null, 'the list could not be read');
  assert.equal(undoOutcome(before, after({ lastSwitch: { ...before, undone: true } })), 'done');
  assert.equal(undoOutcome(before, after({ lastSwitch: before })), 'not-done');
  assert.equal(undoOutcome(before, after({ lastSwitch: before, switching: true })), 'running');
  assert.equal(createOutcome(after({}), '2027'), 'done');
  assert.equal(createOutcome(after({}), '2028'), 'not-done');
  assert.equal(createOutcome(after({ switching: true }), '2028'), 'running');
  assert.equal(removeOutcome(after({}), '2028'), 'done');
  assert.equal(removeOutcome(after({}), '2027'), 'not-done');
  assert.equal(removeOutcome(after({ switching: true }), '2027'), 'running');
});

test('a time in the viewer\'s own time', () => {
  const ms = new Date(2026, 11, 6, 9, 5).getTime();
  assert.equal(timeText(ms), '2026-12-06 09:05');
});

test('the managing ways\' refusals in the screen\'s words', () => {
  assert.match(manageRefusal({ reason: 'busy' }), /少し待って/);
  assert.match(manageRefusal({ reason: 'confirm-needed' }), /アドレスに使う名前/);
  assert.match(manageRefusal({ reason: 'settings-changed' }), /再読み込み/);
  assert.match(manageRefusal({ reason: 'storage', message: 'cannot write site.json' }), /サーバー管理者.*（詳細: cannot write site\.json）$/);
  assert.match(manageRefusal({ reason: 'retire-path', path: 'blog', message: 'blog/ は写せません' }), /^「blog」は過去のフォルダへ移動できません。blog\/ は写せません$/);
  assert.equal(manageRefusal({ reason: 'mystery', message: 'サーバーの言葉' }), 'サーバーの言葉');
  assert.equal(manageRefusal({ reason: 'mystery' }, '代わり'), '代わり');
  assert.match(manageRefusal({ reason: 'switch-changed' }), /サーバー管理者/);
  assert.match(manageRefusal({ reason: 'backup-failed' }), /何も変更していません/);
});

const SETTINGS = { name: '合成の祭 2027', nameEn: 'Synthetic fest', nameJa: '', langs: 'ja,en', icon: '', image: '/img/ogp.png', pageType: '', blogTitle: '合成のブログ', verification: '', analytics: '', tagManager: '' };

test('the settings, as read', () => {
  const read = readSettings({ wge: 1, ok: true, settings: { ...SETTINGS, name: ' 合成の祭 2027 ', extra: 'x' }, fromEnvironment: false, hash: 'a'.repeat(64) });
  assert.deepEqual(read.settings, SETTINGS, 'every key, trimmed; nothing else');
  assert.equal(read.hash, 'a'.repeat(64));
  assert.equal(read.fromEnvironment, false);
  assert.equal(read.problem, null);
  const env = readSettings({ wge: 1, ok: true, settings: { name: '合成の祭' }, fromEnvironment: true, hash: null });
  assert.equal(env.fromEnvironment, true);
  assert.equal(env.settings.blogTitle, '', 'a key not said is ""');
  assert.equal(readSettings({ wge: 1, ok: true, settings: {}, fromEnvironment: false, hash: 'nope', problem: 'site.json is not JSON' }).problem, 'site.json is not JSON');
  assert.equal(readSettings({ wge: 1, ok: false, reason: 'forbidden' }), null);
});

test('the settings are checked as the server checks them, the kind of site kept', () => {
  assert.deepEqual(settingsProblems(SETTINGS, SETTINGS), {});
  assert.match(settingsProblems({ ...SETTINGS, name: '' }, SETTINGS).name, /空にできません/);
  assert.match(settingsProblems({ ...SETTINGS, name: 'x' }, { ...SETTINGS, name: '' }).name, /付けられません/);
  assert.match(settingsProblems({ ...SETTINGS, blogTitle: '' }, SETTINGS).blogTitle, /空にできません/);
  assert.equal(settingsProblems(SETTINGS, { ...SETTINGS, blogTitle: '' }).blogTitle, undefined, 'a blog given to a site: the server alone can tell');
  assert.match(settingsProblems({ ...SETTINGS, name: '', blogTitle: 'b' }, { ...SETTINGS, name: '', blogTitle: '' }).blogTitle, /ブログを付けられません/);
  assert.deepEqual(settingsProblems({ ...SETTINGS, name: '' }, null), {}, 'a file that could not be read says no kind');
  assert.match(settingsProblems({ ...SETTINGS, name: 'あ'.repeat(121) }, SETTINGS).name, /120 文字/);
  assert.match(settingsProblems({ ...SETTINGS, nameEn: 'two\nlines' }, SETTINGS).nameEn, /1 行/);
  assert.equal(settingsProblems({ ...SETTINGS, langs: 'en,ja', nameEn: 'two\nlines' }, SETTINGS).nameEn, undefined, 'the main language\'s name is not read apart');
  assert.match(settingsProblems({ ...SETTINGS, langs: 'ja,fr' }, SETTINGS).langs, /選んで/);
  assert.match(settingsProblems({ ...SETTINGS, icon: 'javascript:alert(1)' }, SETTINGS).icon, /サイト内の場所/);
  assert.match(settingsProblems({ ...SETTINGS, icon: '//evil.example/x.png' }, SETTINGS).icon, /サイト内の場所/);
  assert.equal(settingsProblems({ ...SETTINGS, icon: 'https://fest.example/icon.png', image: '/img/a.png?v=2' }, SETTINGS).icon, undefined);
  assert.match(settingsProblems({ ...SETTINGS, image: `/${'a'.repeat(2000)}` }, SETTINGS).image, /サイト内の場所/);
  assert.match(settingsProblems({ ...SETTINGS, pageType: 'blog' }, SETTINGS).pageType, /記事/);
  assert.deepEqual(settingsProblems({ ...SETTINGS, name: '', blogTitle: 'b', icon: 'bad', langs: 'xx' }, { ...SETTINGS, name: '' }), {}, 'without a site\'s name, the rest is not read');
});

test('the settings sent, with the hash read', () => {
  assert.deepEqual(settingsBody({ ...SETTINGS, name: ' 合成の祭 ' }, null), { settings: { ...SETTINGS, name: '合成の祭' }, expectedHash: null });
  assert.equal(settingsBody(SETTINGS, 'b'.repeat(64)).expectedHash, 'b'.repeat(64));
  assert.equal(sameSettings(SETTINGS, { ...SETTINGS, name: ' 合成の祭 2027' }), true);
  assert.equal(sameSettings(SETTINGS, { ...SETTINGS, icon: '/i.png' }), false);
});

test('the server\'s refusal of the settings goes on the field it names', () => {
  assert.deepEqual(settingsRefusal({ reason: 'site-settings', key: 'icon', message: "settings.icon, settings.image: the site's icon must be…" }), { field: 'icon', text: 'サイト内の場所（例: /img/icon.png）か、http:// または https:// で始まるアドレスを入力してください。' });
  assert.deepEqual(settingsRefusal({ reason: 'site-settings', key: 'blogTitle', message: 'ブログの名前を付けられるのは、道の無いページが無いときだけです' }), { field: 'blogTitle', text: 'ブログの名前を付けられるのは、道の無いページが無いときだけです' }, 'its own words where it says them in Japanese');
  assert.equal(settingsRefusal({ reason: 'site-settings', key: 'colour', message: 'settings.colour は知らない項目です' }).field, null);
  assert.equal(settingsRefusal({ reason: 'settings-changed' }).field, null);
  assert.match(settingsRefusal({ reason: 'settings-changed' }).text, /再読み込み/);
});

test('the folder the live site is kept in, and a path typed', () => {
  assert.equal(archivePathProblem('2026'), null);
  assert.equal(archivePathProblem('archive/2026'), null);
  assert.match(archivePathProblem(''), /入力して/);
  for (const bad of ['2026/', 'a/b/c', 'A2026', '-x', 'media', 'blog/2026', '_wge', '2026 ']) assert.match(archivePathProblem(bad), /英小文字/, bad);
  assert.match(archivePathProblem('2025/x', ['2025']), /ほかの過去のエディション/);
  assert.equal(rootPathOf(' /img/map.png '), 'img/map.png');
  assert.equal(rootPathOf('docs/'), 'docs');
  for (const bad of ['', '.htaccess', 'a/../b', 'a b', 'ファイル.pdf', 'a//b', 'a'.repeat(301)]) assert.equal(rootPathOf(bad), null, bad);
});

const look = {
  wge: 1, ok: true, ready: false,
  from: { id: '2026', label: '2026 年のサイト', state: 'live' }, to: { id: '2027', label: '2027 年のサイト', state: 'preparing' },
  archive: { path: '2026', url: 'https://fest.example/2026/' },
  problems: [{ reason: 'post-decision', ids: ['p2'], message: '…' }, { reason: 'path-occupied', path: 'access.html', message: '…' }],
  outside: [{ path: 'img/map.png', exists: true, pages: ['access.html'] }, { path: 'gone.pdf', exists: false, pages: ['index.html'] }, { path: 'docs/a.pdf', exists: true, pages: ['index.html'] }],
  rootOther: [{ path: 'docs', kind: 'dir', referenced: true }, { path: 'img/map.png', kind: 'file', referenced: true }, { path: 'check.html', kind: 'file', referenced: false }],
  rootOtherTruncated: false, copy: [], retire: [],
  stubs: { count: 3, sample: ['info/a.html', 'en/info/a.html', 'access.html'] },
  posts: { move: [{ id: 'hello', title: 'はじめまして', published: true, deleted: false }], prepared: [{ id: 'p1', title: '', published: false, deleted: true }, { id: 'p2', title: '見本', published: true, deleted: false }] },
  pending: { from: { schedules: 1, requests: 0, unpublished: 0, changed: 2 }, to: { schedules: 0, requests: 0, unpublished: 3, changed: 0 } },
  files: { live: 30, prepared: 20 },
};

test('the look before a switch, as read', () => {
  const p = readPreview(look);
  assert.equal(p.ready, false);
  assert.equal(p.opened, true);
  assert.deepEqual(p.from, { id: '2026', label: '2026 年のサイト' });
  assert.deepEqual(p.archive, { path: '2026', url: 'https://fest.example/2026/' });
  assert.deepEqual(p.problems.map((x) => x.reason), ['post-decision', 'path-occupied']);
  assert.deepEqual(p.problems[0].ids, ['p2']);
  assert.equal(p.prepared[0].title, 'p1', 'a post without a title is named by its id');
  assert.equal(p.stubs.count, 3);
  assert.equal(readPreview({ ...look, archive: { path: '2026', url: 'javascript:x' } }).archive.url, null);
  // An edition that could not be opened: its ids alone, no lists.
  const unserved = readPreview({ wge: 1, ok: true, ready: false, from: '2026', to: '2027', problems: [{ reason: 'edition-unserved', message: 'edition 2027: …' }] });
  assert.equal(unserved.opened, false);
  assert.deepEqual(unserved.to, { id: '2027', label: '2027' });
  assert.deepEqual(unserved.prepared, []);
  assert.equal(readPreview({ wge: 1, ok: false, reason: 'retire-path', path: 'blog' }), null, 'a refusal is said by manageRefusal');
  assert.equal(readPreview({ ...look, ok: false, reason: 'not-ready' }), null, 'a 409 not-ready is read as a look by the caller (ok: true)');
});

test('the files the server did not write: one row a path, a path in a folder under the folder', () => {
  const rows = fileRows(readPreview(look));
  assert.deepEqual(rows.map((r) => [r.path, r.kind, r.exists, r.referenced]), [
    ['check.html', 'file', true, false],
    ['docs', 'dir', true, true],
    ['gone.pdf', null, false, true],
    ['img/map.png', 'file', true, true],
  ]);
  assert.deepEqual(rows[1].inside, [{ path: 'docs/a.pdf', pages: ['index.html'] }]);
  assert.deepEqual(rows[3].pages, ['access.html'], 'the pages that point to a thing of the root');
});

test('the posts to choose, and the body of the look and of the switch', () => {
  assert.deepEqual(postsToChoose(readPreview(look)).map((p) => p.id), ['p2'], 'one deleted there goes as dropped, never asked');
  assert.deepEqual(switchBody({ archivePath: ' 2026 ', files: { 'img/map.png': 'copy', docs: 'retire', 'check.html': 'none', 'b.png': 'copy' }, posts: { p2: 'keep', p3: 'drop' } }), {
    archivePath: '2026', copy: ['b.png', 'img/map.png'], retire: ['docs'], keepPosts: ['p2'], dropPosts: ['p3'],
  });
  assert.deepEqual(switchBody({ archivePath: '2026' }), { archivePath: '2026', copy: [], retire: [], keepPosts: [], dropPosts: [] });
});

test('the problems of a look, by reason, in words that say what to do', () => {
  assert.match(problemWords({ reason: 'post-decision', ids: ['a', 'b'] }), /あと 2 件/);
  assert.match(problemWords({ reason: 'post-decision', id: 'a' }), /「a」が「残す」と「削除」の両方/);
  assert.match(problemWords({ reason: 'path-occupied', path: 'access.html' }), /「access\.html」/);
  assert.match(problemWords({ reason: 'blog-needed' }), /ブログ名/);
  assert.match(problemWords({ reason: 'archive-taken', message: '2026/ はサイトの中にもうあります' }), /（2026\/ はサイトの中にもうあります）$/);
  assert.match(problemWords({ reason: 'copy-path', path: 'x', message: 'サイトの根にありません' }), /^「x」は過去のフォルダへコピーできません。サイトの根にありません$/);
  assert.equal(problemWords({ reason: 'new-one', message: 'サーバーの言葉' }), 'サーバーの言葉');
  for (const reason of ['not-preparing', 'archive-path', 'path-reserved', 'post-unknown', 'post-conflict', 'retired-missing', 'edition-unserved', 'not-a-site']) {
    assert.doesNotMatch(problemWords({ reason }), /problem|undefined|問題があります/, reason);
  }
});

test('what waits, and what a switch did', () => {
  assert.equal(pendingWords({ schedules: 1, requests: 0, unpublished: 0, changed: 2 }), '公開の予約 1 件・公開後に変更した下書き 2 件');
  assert.equal(pendingWords({ schedules: 0, requests: 0, unpublished: 0, changed: 0 }), '');
  assert.equal(pendingWords(null), '');
  const lines = switchDetails({ moved: ['hello'], kept: ['p2'], dropped: [], copied: ['img/map.png'], retired: ['check.html'], stubs: { count: 3, sample: [] }, leftInPreview: [] });
  assert.equal(lines.length, 5);
  assert.match(lines[0], /記事 1 件/);
  assert.match(lines[3], /過去のフォルダへ移動したもの: check\.html/);
  assert.match(lines[4], /3 件/);
  assert.deepEqual(switchDetails({}), []);
});

test('taking a switch back: its look, and what it did', () => {
  const l = readUndoLook({ wge: 1, ok: true, ready: true, switch: { n: 1 }, problems: [], postsBack: ['hello', 'new'], postsStay: ['p2'], stubs: { count: 3, sample: [] }, retired: ['check.html'] });
  assert.deepEqual(l, { ready: true, problems: [], back: 2, stay: 1, stubs: 3, retired: ['check.html'] });
  const notReady = readUndoLook({ wge: 1, ok: false, reason: 'not-ready', ready: false, problems: [{ reason: 'retired-missing', path: 'check.html' }], postsBack: [], postsStay: [], stubs: { count: 0 }, retired: [] });
  assert.equal(notReady.ready, false);
  assert.equal(notReady.problems[0].reason, 'retired-missing');
  assert.equal(readUndoLook({ wge: 1, ok: false, reason: 'nothing-to-undo' }), null);
  assert.equal(undoDetails({ stubsRemoved: 3, retiredBack: ['check.html'], leftInArchive: ['2026/memo.txt'] }, '2026').length, 3);
  assert.match(undoDetails({ leftInArchive: ['2026/memo.txt'] }, '2026')[0], /2026\/ に/);
  assert.deepEqual(undoDetails({}, '2026'), []);
});

// ------------------------------------------------------------ how each is shown (editions.md §8.6)

const listedOf = (editions, more = {}) => ({ wge: 1, ok: true, editions, switching: false, lastSwitch: null, ...more });
const live = { id: '2027', label: '2027 年のサイト', state: 'live', url: null, createdAt: 2 };
const prep = { id: '2028', label: '2028 年のサイト', state: 'preparing', url: 'https://preview.fest.example/2028/', createdAt: 3 };
const past = { id: '2026', label: '2026 年のサイト', state: 'past', url: 'https://fest.example/2026/', createdAt: 1, archivePath: '2026' };

test('how each is shown, as the list says it, and its state\'s own when it says nothing', () => {
  const list = readList(listedOf([{ ...live, visibility: 'private', leftPublic: 2, foreign: 1 }, { ...prep }, { ...past, visibility: 'noindex', leftPublic: -1, foreign: 'x' }, { ...prep, id: '2029', visibility: 'hidden' }], { viewLink: 'https://front.example/site-editor/view/{id}' }));
  assert.deepEqual(list.editions.map((e) => [e.id, e.visibility, e.leftPublic, e.foreign]), [['2027', 'private', 2, 1], ['2028', 'noindex', 0, 0], ['2026', 'noindex', 0, 0], ['2029', 'noindex', 0, 0]]);
  assert.equal(list.viewLink, 'https://front.example/site-editor/view/{id}');
  assert.equal(list.viewOff, null);
  assert.equal(readList(listedOf([], { viewLink: 'javascript:{id}' })).viewLink, null, 'only an http(s) address');
  assert.equal(readList(listedOf([], { viewLink: 'https://front.example/view/' })).viewLink, null, 'with {id}');
  assert.equal(readList(listedOf([], { viewLink: 'https://front.example/{id}/{id}' })).viewLink, null, 'once');
  assert.equal(readList(listedOf([], { viewOff: 'same-host' })).viewOff, 'same-host');
  assert.equal(readList(listedOf([], { viewOff: 'other' })).viewOff, null);
  assert.deepEqual(OWN_VISIBILITY, { live: 'public', preparing: 'noindex', past: 'public' });
});

test('the word on each row, and the line of its state', () => {
  const at = (e, visibility) => ({ ...e, visibility });
  assert.deepEqual([at(live, 'public'), at(live, 'noindex'), at(live, 'private'), at(prep, 'noindex'), at(prep, 'private'), at(past, 'private')].map(visibilityBadge), ['公開', '検索エンジン非表示', '停止中', '検索エンジン非表示', '非公開', '非公開']);
  assert.equal(stateLine(at(live, 'private')), '公開中（公開を停止しています）');
  assert.equal(stateLine(at(live, 'noindex')), '公開中（検索エンジンには表示されません）');
  assert.equal(stateLine(at(prep, 'private')), '準備中（非公開。「関係者に見せる」からだけ見られます）');
  assert.equal(stateLine(at(prep, 'public')), '準備中（確認用サイトに表示。検索エンジンにも表示されます）');
  assert.equal(stateLine(at(past, 'private')), '過去（非公開。サイトの 2026/ には表示していません）');
  assert.equal(stateLine(at(prep, 'noindex')), '準備中（確認用サイトに表示。検索エンジンには表示されません）', 'its own: as before');
  assert.equal(placeWords(past), '過去のフォルダ（2026/）');
});

test('the three ways offered for each state, its own said', () => {
  const c = visibilityChoices({ ...live, visibility: 'public' });
  assert.deepEqual(c.map((x) => [x.value, x.label, x.own]), [['public', '公開', true], ['noindex', '検索エンジンに表示しない', false], ['private', '非公開（公開を停止する）', false]]);
  assert.match(c[2].note, /公開を停止しています/);
  assert.deepEqual(visibilityChoices({ ...prep, visibility: 'noindex' }).map((x) => x.own), [false, true, false]);
  assert.match(visibilityChoices({ ...past, visibility: 'public' })[2].note, /過去のフォルダ（2026\/）での公開をやめ/);
});

test('what changing it does, said before it is sent', () => {
  const on = { viewLink: 'https://front.example/view/{id}', viewOff: null };
  assert.deepEqual(visibilityEffects({ ...prep, visibility: 'noindex' }, 'noindex', on), [], 'the same: nothing');
  assert.match(visibilityEffects({ ...live, visibility: 'public' }, 'noindex', on)[0], /検索エンジンに表示しない設定にします。サイトマップと RSS は削除します/);
  assert.match(visibilityEffects({ ...live, visibility: 'noindex' }, 'public', on)[0], /サイトマップと RSS を作成します/);
  const stop = visibilityEffects({ ...live, visibility: 'public' }, 'private', on);
  assert.match(stop[0], /ただいま公開を停止しています/);
  assert.match(stop[1], /過去のエディションのフォルダ、その案内ページ、WebGenEngine 以外で置かれたファイルはそのまま/);
  assert.match(stop.at(-1), /関係者に見せる/);
  assert.match(visibilityEffects({ ...past, visibility: 'public' }, 'private', on)[1], /案内ページを削除します/);
  assert.match(visibilityEffects({ ...prep, visibility: 'noindex' }, 'private', { viewLink: null, viewOff: 'origin-missing' }).at(-1), /だれも見られません/, 'no way of viewing: said before');
  const back = visibilityEffects({ ...live, visibility: 'private' }, 'noindex', on);
  assert.match(back[0], /停止中のページを削除し.*検索エンジンに表示しない設定で/);
  assert.match(back[1], /WebGenEngine 以外で置かれたファイル.*何も変更せずに中止/);
  assert.deepEqual(visibilityBody('private', '2027 年のサイト'), { visibility: 'private', confirm: '2027 年のサイト' });
  assert.deepEqual(visibilityBody('public'), { visibility: 'public' });
});

test('the front\'s way in to show a private one, or why there is none', () => {
  const e = { ...prep, visibility: 'private' };
  assert.deepEqual(viewLinkOf({ viewLink: 'https://front.example/site-editor/view/{id}' }, e), { href: 'https://front.example/site-editor/view/2028' });
  assert.equal(viewLinkOf({ viewLink: 'https://front.example/view/{id}' }, { ...e, visibility: 'noindex' }), null, 'only a private one');
  assert.match(viewLinkOf({ viewOff: 'link-missing' }, e).reason, /WGE_VIEW_LINK/);
  assert.match(viewLinkOf({ viewOff: 'origin-missing' }, e).reason, /WGE_VIEW_ORIGIN/);
  assert.match(viewLinkOf({ viewOff: 'same-host' }, e).reason, /同じホスト/);
  assert.match(viewLinkOf({}, e).reason, /サーバー管理者が設定すると表示されます/, 'a server that says nothing');
});

test('a change whose answer did not come, and the refusals in words', () => {
  const after = (v, switching = false) => readList(listedOf([{ ...prep, visibility: v }], { switching }));
  assert.equal(visibilityOutcome(after('private'), '2028', 'private'), 'done');
  assert.equal(visibilityOutcome(after('noindex', true), '2028', 'private'), 'running');
  assert.equal(visibilityOutcome(after('noindex'), '2028', 'private'), 'not-done');
  assert.equal(visibilityOutcome(null, '2028', 'private'), null);
  const e = { ...live, visibility: 'private' };
  assert.match(visibilityRefusal({ ok: false, reason: 'path-occupied', path: 'news.html', paths: ['news.html', 'img/a.png'] }, e), /サイトのトップ）に、WebGenEngine 以外で置かれたファイル.*news\.html、img\/a\.png.*何も変更していません/);
  assert.match(visibilityRefusal({ ok: false, reason: 'confirm-needed' }, e), /表示名「2027 年のサイト」/);
  assert.match(visibilityRefusal({ ok: false, reason: 'storage', restored: true }, e), /元に戻しました/);
  assert.match(visibilityRefusal({ ok: false, reason: 'storage', restored: false, errors: ['x'] }, e), /戻しきれませんでした.*x/);
  assert.match(visibilityRefusal({ ok: false, reason: 'busy' }, e), /処理中です/);
  assert.match(visibilityRefusal({ ok: false, reason: 'not-a-site' }, e), /サイト名が設定されたサイト/);
});

test('what a change did, and what is left where it was served', () => {
  const stop = visibilityDone({ ok: true, changed: true, rewrote: 5, stopped: 6 }, { ...live, visibility: 'public' }, 'private');
  assert.match(stop.words, /公開を停止しました/);
  assert.deepEqual(stop.details, ['ページを 5 件更新しました。', '「公開を停止しています」のページを 6 か所に置きました。']);
  assert.match(visibilityDone({ ok: true, changed: true }, { ...live, visibility: 'private' }, 'noindex').words, /公開を再開しました（公開範囲: 検索エンジンに表示しない）/);
  assert.match(visibilityDone({ ok: true, changed: true, stubsHidden: 2, leftBehind: ['img/icon.png'] }, { ...past, visibility: 'public' }, 'private').details.join(), /案内ページ 2 件.*img\/icon\.png/);
  assert.match(visibilityDone({ ok: true, changed: false }, { ...prep, visibility: 'noindex' }, 'noindex').words, /のままです/);
  assert.deepEqual(leftWords({ ...prep, visibility: 'private', leftPublic: 0, foreign: 0 }), []);
  const lw = leftWords({ ...prep, visibility: 'private', leftPublic: 2, foreign: 1 });
  assert.deepEqual(lw.map((l) => l.kind), ['left', 'foreign']);
  assert.match(lw[0].text, /確認用サイトに、WebGenEngine が作成したファイルが 2 個.*残ったファイルを削除/);
  assert.match(lw[1].text, /WebGenEngine 以外で置かれたファイル.*1 個.*WebGenEngine は変更しない/);
  const swept = sweepDone({ ok: true, swept: 1, foreign: { count: 3, sample: ['index.html', 'a.html'] } }, { ...live, visibility: 'private' });
  assert.match(swept.words, /サイトのトップから.*1 個削除しました/);
  assert.match(swept.details[0], /3 個あり、削除していません: index\.html、a\.html ほか/);
  assert.match(sweepDone({ ok: true, swept: 0 }, { ...prep, visibility: 'private' }).words, /残っていませんでした/);
  assert.match(revokeDone({ ok: true, revoked: true }, prep), /もう見られません/);
  assert.match(revokeDone({ ok: true, revoked: false }, prep), /取り消す閲覧はありません/);
});

test('the switch\'s look says how the two are shown after it', () => {
  assert.deepEqual(readPreview({ ok: true, ready: true, problems: [], visibility: { notes: ['a', 3, 'b'] } }).visibilityNotes, ['a', 'b']);
  assert.deepEqual(readPreview({ ok: true, ready: true, problems: [] }).visibilityNotes, []);
  assert.match(switchDetails({ stubsHidden: 2 }).join(), /案内ページ 2 件は、過去のエディションが非公開のため/);
});

// ------------------------------------------------------------ Search Console and Google Analytics (analytics.md)

// Made-up values of the forms Google gives.
const TOKEN = 'fGBeZPfzbeHfcug7kdVRU0MRGBO8AasaTeK-bk_dH_M';
const GA = 'G-T1ABC2DE3F';
// Google's tag as Google Analytics gives it to paste (with the ID twice).
const GTAG = `<!-- Google tag (gtag.js) -->
<script async src="https://www.googletagmanager.com/gtag/js?id=${GA}"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());

  gtag('config', '${GA}');
</script>`;

test('Search Console\'s token is taken out of its tag, however it was pasted', () => {
  assert.deepEqual(verificationFrom(TOKEN), { value: TOKEN, picked: false, problem: null }, 'the token alone');
  assert.deepEqual(verificationFrom(` ${TOKEN}\n`), { value: TOKEN, picked: false, problem: null }, 'trimmed');
  for (const tag of [
    `<meta name="google-site-verification" content="${TOKEN}" />`,
    `<meta name="google-site-verification" content="${TOKEN}">`,
    `<meta content="${TOKEN}" name="google-site-verification"/>`,
    `<meta name='google-site-verification' content='${TOKEN}'/>`,
    `<META NAME="google-site-verification" CONTENT="${TOKEN}">`,
    `<meta name=google-site-verification content=${TOKEN}>`,
    `<head>\n<meta charset="utf-8">\n<meta name="google-site-verification" content="${TOKEN}" />\n</head>`,
    `<meta name="google-site-verification" content="${TOKEN}" /><meta name="google-site-verification" content="${TOKEN}" />`,
  ]) {
    assert.deepEqual(verificationFrom(tag), { value: TOKEN, picked: true, problem: null }, tag);
  }
  assert.equal(verificationFrom(`<meta name="google-site-verification" content="${TOKEN}"><meta name="google-site-verification" content="${TOKEN.replace('f', 'g')}">`).problem, 'several', 'two tokens: none is chosen');
  assert.equal(verificationFrom(`google-site-verification=${TOKEN}`).problem, 'dns', 'the record of a domain\'s property is not for a page');
  assert.equal(verificationFrom(`<meta name="google-site-verification-x" content="${TOKEN}">`).picked, false, 'only that name');
  assert.equal(verificationFrom(`<meta name="msvalidate.01" content="ABC">`).picked, false, 'another engine\'s');
  assert.deepEqual(verificationFrom(''), { value: '', picked: false, problem: null });
});

test('Google Analytics\' measurement ID is taken out of Google\'s tag, however it was pasted', () => {
  assert.deepEqual(analyticsFrom(GA), { value: GA, picked: false, problem: null }, 'the ID alone');
  assert.deepEqual(analyticsFrom('g-t1abc2de3f'), { value: GA, picked: false, problem: null }, 'a small g is made capital (not picked: typed, the field is not written over)');
  assert.equal(analyticsFrom('g-t').picked, false, 'nor while it is typed');
  assert.equal(searchValue('analytics', 'g-t1abc2de3f'), GA, 'what is sent is in capitals');
  assert.equal(searchValue('analytics', GTAG), GA);
  assert.equal(searchValue('analytics', 'GTM-ABC1234'), 'GTM-ABC1234', 'what cannot be is sent as typed (and said on saving)');
  assert.equal(searchValue('verification', `<meta name="google-site-verification" content="${TOKEN}">`), TOKEN);
  assert.deepEqual(analyticsFrom(GTAG), { value: GA, picked: true, problem: null }, 'Google\'s tag, its ID said twice');
  assert.deepEqual(analyticsFrom(GTAG.replace(/\n/g, '')), { value: GA, picked: true, problem: null }, 'pasted in one line (a field of one line drops its line ends)');
  assert.deepEqual(analyticsFrom(`${GTAG}\n<script>gtag('config', 'AW-123456789');</script>`), { value: GA, picked: true, problem: null }, 'with Google Ads in the same tag: the measurement ID');
  assert.equal(analyticsFrom(`${GTAG}${GTAG.replaceAll(GA, 'G-ZZZZ9999')}`).problem, 'several', 'two IDs: none is chosen');
  assert.equal(analyticsFrom("<script>(function(w,d,s,l,i){})(window,document,'script','dataLayer','GTM-ABC1234');</script>").problem, 'gtm', 'Tag Manager\'s');
  assert.equal(analyticsFrom('UA-12345-1').problem, 'ua', 'Universal Analytics\' (gone)');
  assert.equal(analyticsFrom('AW-123456789').problem, 'aw', 'Google Ads\'');
  assert.equal(analyticsFrom('IMG-1234 and SVG-ABCD').picked, false, 'not the end of another word');
  assert.deepEqual(analyticsFrom(''), { value: '', picked: false, problem: null });
});

test('the token and the ID are checked as the server checks them, said where they were pasted', () => {
  assert.equal(searchProblem('verification', TOKEN), null);
  assert.equal(searchProblem('verification', ''), null);
  assert.equal(searchProblem('verification', TOKEN.slice(0, 42)), PASTE_PROBLEMS.verification.form, 'one short');
  assert.equal(searchProblem('verification', '+nxGUDJ4QpAZ5l9Bsjdi102tLVC21AIh5d1Nl23908vVuFHs34='), PASTE_PROBLEMS.verification.form, 'the old form');
  assert.equal(searchProblem('verification', `google-site-verification=${TOKEN}`), PASTE_PROBLEMS.verification.dns);
  assert.equal(searchProblem('analytics', GA), null);
  assert.equal(searchProblem('analytics', 'G-AB'), PASTE_PROBLEMS.analytics.form, 'too short');
  assert.equal(searchProblem('analytics', 'GTM-ABC1234'), PASTE_PROBLEMS.analytics.gtm);
  assert.equal(searchProblem('analytics', 'UA-12345-1'), PASTE_PROBLEMS.analytics.ua);
  for (const words of [...Object.values(PASTE_PROBLEMS.verification), ...Object.values(PASTE_PROBLEMS.analytics)]) assert.match(words, /[ぁ-ん]/, 'in Japanese');
  // In the edition's settings: any kind of site's, a blog alone's too.
  assert.deepEqual(settingsProblems({ ...SETTINGS, verification: TOKEN, analytics: GA }, SETTINGS), {});
  assert.deepEqual(Object.keys(settingsProblems({ ...SETTINGS, verification: 'x', analytics: 'UA-1-1' }, SETTINGS)), ['verification', 'analytics']);
  assert.deepEqual(Object.keys(settingsProblems({ ...SETTINGS, name: '', analytics: 'x' }, { ...SETTINGS, name: '' })), ['analytics'], 'a blog alone');
  assert.equal(settingsBody({ ...SETTINGS, analytics: ` ${GA} ` }, null).settings.analytics, GA);
  assert.equal(sameSettings(SETTINGS, { ...SETTINGS, analytics: GA }), false);
});

test('the server\'s refusal of the token or the ID goes on its field', () => {
  const refused = 'アクセス解析は、ここでは有効にできません。編集画面と公開サイトが同じアドレス（オリジン）にあるため…';
  assert.deepEqual(settingsRefusal({ reason: 'site-settings', key: 'analytics', message: refused }), { field: 'analytics', text: refused }, 'its own words, where the site shares the editor\'s origin');
  assert.deepEqual(settingsRefusal({ reason: 'site-settings', key: 'analytics', message: 'settings.analytics must be a Google Analytics measurement ID' }), { field: 'analytics', text: PASTE_PROBLEMS.analytics.form });
  assert.deepEqual(settingsRefusal({ reason: 'site-settings', key: 'verification', message: 'settings.verification must be …' }), { field: 'verification', text: PASTE_PROBLEMS.verification.form });
});

// ------------------------------------------------------------ Google Tag Manager (tag-manager.md)

// Made up: the placeholder of Google's own guides, and another.
const GTM = 'GTM-XXXXXXX';
// The code Google gives to install a web container, the new form (no <noscript> part) …
const GTM_NEW = `<!-- Google Tag Manager -->
<script async src="https://www.googletagmanager.com/gtm.js?id=${GTM}"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
</script>
<!-- End Google Tag Manager -->`;
// … and the old one: a script for the head, with the ID in quotes, and a <noscript> frame for the body.
const GTM_OLD_HEAD = `<!-- Google Tag Manager -->
<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
})(window,document,'script','dataLayer','${GTM}');</script>
<!-- End Google Tag Manager -->`;
const GTM_OLD_BODY = `<!-- Google Tag Manager (noscript) -->
<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=${GTM}"
height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
<!-- End Google Tag Manager (noscript) -->`;

test('Google Tag Manager\'s container ID is taken out of the code Google gives, the new or the old', () => {
  assert.deepEqual(SEARCH_KEYS, ['verification', 'analytics', 'tagManager']);
  assert.deepEqual(tagManagerFrom(GTM), { value: GTM, picked: false, problem: null }, 'the ID alone');
  assert.deepEqual(tagManagerFrom('gtm-xxxxxxx'), { value: GTM, picked: false, problem: null }, 'typed in small letters: made capital, not picked (the field is not written over)');
  assert.equal(tagManagerFrom('gtm-x').picked, false, 'nor while it is typed');
  for (const [code, words] of [[GTM_NEW, 'the new form'], [GTM_NEW.replace(/\n/g, ''), 'pasted in one line'], [GTM_OLD_HEAD, 'the old form\'s script'], [GTM_OLD_BODY, 'the old form\'s <noscript>'], [`${GTM_OLD_HEAD}\n${GTM_OLD_BODY}`, 'both of the old form, the ID twice'], [`${GTM_NEW}\n${GTM_OLD_BODY}`, 'the new with the old <noscript>']]) {
    assert.deepEqual(tagManagerFrom(code), { value: GTM, picked: true, problem: null }, words);
  }
  assert.equal(searchValue('tagManager', GTM_OLD_HEAD), GTM, 'what is sent');
  assert.equal(searchValue('tagManager', 'gtm-xxxxxxx'), GTM, 'in capitals');
  assert.deepEqual(pastedFrom('tagManager', GTM_NEW), tagManagerFrom(GTM_NEW));
  assert.equal(tagManagerFrom(`${GTM_NEW}${GTM_NEW.replace(GTM, 'GTM-YYYYYYY')}`).problem, 'several', 'two containers: none is chosen');
  // An environment's code loads a version that is not published (its own query): not here.
  assert.equal(tagManagerFrom(GTM_OLD_HEAD.replace("'+i+dl", "'+i+dl+ '&gtm_auth=AbCdEf&gtm_preview=env-2&gtm_cookies_win=x'")).problem, 'env');
  assert.equal(tagManagerFrom(`<iframe src="https://www.googletagmanager.com/ns.html?id=${GTM}&amp;gtm_auth=AbCdEf&amp;gtm_preview=env-2"></iframe>`).problem, 'env', 'written with &amp;');
  assert.equal(tagManagerFrom(GTAG).problem, 'ga', 'Google Analytics\' tag: the other field');
  assert.equal(tagManagerFrom('G-T1ABC2DE3F').problem, 'ga');
  assert.equal(tagManagerFrom('UA-12345-1').problem, 'ua');
  assert.equal(tagManagerFrom('AW-123456789').problem, 'aw');
  assert.equal(tagManagerFrom('XGTM-ABCD1234').picked, false, 'not the end of another word');
  assert.equal(tagManagerFrom(`GTM-${'A'.repeat(21)}`).picked, false, 'too long to be one');
  assert.deepEqual(tagManagerFrom(''), { value: '', picked: false, problem: null });
  // And the measurement ID's field sends it here.
  assert.equal(analyticsFrom(GTM_NEW).problem, 'gtm');
  assert.match(PASTE_PROBLEMS.analytics.gtm, /「Google タグ マネージャー」の欄/);
});

test('the container ID is checked as the server checks it; never with a measurement ID', () => {
  assert.equal(searchProblem('tagManager', GTM), null);
  assert.equal(searchProblem('tagManager', GTM_OLD_HEAD), null);
  assert.equal(searchProblem('tagManager', 'GTM-ABC'), PASTE_PROBLEMS.tagManager.form, 'too short');
  assert.equal(searchProblem('tagManager', `GTM-${'A'.repeat(21)}`), PASTE_PROBLEMS.tagManager.form, 'too long');
  assert.equal(searchProblem('tagManager', 'G-T1ABC2DE3F'), PASTE_PROBLEMS.tagManager.ga);
  for (const words of Object.values(PASTE_PROBLEMS.tagManager)) assert.match(words, /[ぁ-ん]/, 'in Japanese');
  assert.deepEqual(settingsProblems({ ...SETTINGS, tagManager: GTM }, SETTINGS), {});
  assert.deepEqual(Object.keys(settingsProblems({ ...SETTINGS, name: '', tagManager: 'x' }, { ...SETTINGS, name: '' })), ['tagManager'], 'a blog alone');
  assert.deepEqual(settingsProblems({ ...SETTINGS, analytics: GA, tagManager: GTM }, SETTINGS), { tagManager: PASTE_PROBLEMS.tagManager.both }, 'both: one or the other');
  assert.deepEqual(settingsProblems({ ...SETTINGS, analytics: 'UA-1-1', tagManager: GTM }, SETTINGS), { analytics: PASTE_PROBLEMS.analytics.ua }, 'a wrong ID is said first, as it is');
  assert.equal(settingsBody({ ...SETTINGS, tagManager: ` ${GTM} ` }, null).settings.tagManager, GTM);
  assert.equal(sameSettings(SETTINGS, { ...SETTINGS, tagManager: GTM }), false);
  const refused = 'Google タグ マネージャーは、ここでは有効にできません。…';
  assert.deepEqual(settingsRefusal({ reason: 'site-settings', key: 'tagManager', message: refused }), { field: 'tagManager', text: refused }, 'its own words, where the site shares the editor\'s origin');
  assert.deepEqual(settingsRefusal({ reason: 'site-settings', key: 'tagManager', message: 'settings.tagManager must be a Google Tag Manager container ID: GTM- and 4 to 20 capital letters and digits' }), { field: 'tagManager', text: PASTE_PROBLEMS.tagManager.form });
  assert.deepEqual(settingsRefusal({ reason: 'site-settings', key: 'tagManager', message: 'settings.tagManager and settings.analytics cannot both be set: leave the measurement ID empty, and set Google Analytics up in the container' }), { field: 'tagManager', text: PASTE_PROBLEMS.tagManager.both }, 'Editions::checkSettings\' words for both');
});
