import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  answerOf, archivePathProblem, checkNew, createBody, createOutcome, editionAbout, editionIn, editionPageHref, fileRows, filesChosen, firstChoice, manageRefusal, pendingWords, planLines, postsToChoose, problemWords,
  readEditions, readList, readPlan, readPreview, readSettings, readUndoLook, refusal, removeOutcome, rootPathOf, sameSettings, serverRoot, settingsBody,
  settingsProblems, settingsRefusal, stateLine, switchBody, switchDetails, switchOutcome, timeText, undoDetails, undoOutcome,
  OWN_VISIBILITY, leftWords, noPreviewWords, placeWords, revokeDone, sweepDone, viewLinkOf, visibilityBadge, visibilityBody, visibilityChoices, visibilityDone, visibilityEffects,
  visibilityOutcome, visibilityRefusal,
  analyticsFrom, PASTE_PROBLEMS, pastedFrom, SEARCH_KEYS, searchProblem, searchValue, tagManagerFrom, verificationFrom,
  editable, folderProblem, foldersBody, foldersDone, foldersOutcome, foldersTaken, folderSwitchBody, inFolders, isTopOf, lastSwitchWords, needsConfirm, readFoldersLook,
  readProblems, readTop, relayRefusal, topLine, topOutcome, topRootUrl, topTargets, undoLines,
  listRefusal,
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
  // The first time on a server on its own, the site as it is is named too.
  const first = { id: '2026', label: ' 2026 年のサイト ' };
  assert.deepEqual(createBody({ ...chosen, way: 'blank', first }), { id: '2027', label: '2027 年のサイト', first: { id: '2026', label: '2026 年のサイト' } });
  assert.deepEqual(createBody({ ...chosen, first }, true).first, { id: '2026', label: '2026 年のサイト' }, 'and in its look');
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
  assert.equal(readList(listed()).standalone, false);
  assert.equal(readList(listed({ standalone: true })).standalone, true, 'a server on its own');
  assert.equal(readList(listed()).unavailable, null);
  assert.equal(readList(listed({ standalone: true, unavailable: 'SQLite だけ' })).unavailable, 'SQLite だけ', 'none may be made on this server');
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
  assert.equal(env.atRoot, false);
  assert.equal(readSettings({ wge: 1, ok: true, settings: {}, fromEnvironment: true, hash: null, atRoot: true }).atRoot, true, 'the one at a server on its own\'s root');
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
  // In English too (admin-english.md §33): the server's words for people, not the screen's for a value's form.
  const kept = 'You cannot make the site name blank, or set it when it is blank (that would change the site kind)';
  assert.deepEqual(settingsRefusal({ reason: 'site-settings', key: 'name', message: kept }), { field: 'name', text: kept }, 'its own words in English');
  assert.deepEqual(settingsRefusal({ reason: 'site-settings', key: null, message: 'The site settings are too large (up to 256 KB)' }), { field: null, text: 'The site settings are too large (up to 256 KB)' });
  assert.equal(settingsRefusal({ reason: 'site-settings', key: 'name', message: 'settings.name must be one line of 120 characters or fewer' }).text, settingsRefusal({ reason: 'site-settings', key: 'name' }).text, 'a check of the form: the screen\'s words');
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

test('the files linked are chosen to copy at first, until the reader chooses', () => {
  const p = readPreview({
    ...look,
    outside: [
      ...look.outside,
      { path: 'docs/style.css', exists: true, pages: ['docs/a.html'], linked: true, copyable: true },
      { path: 'zoo.css', exists: true, pages: ['check.html'], linked: false, copyable: true },
      { path: '会場.png', exists: true, pages: ['img/map.html'], linked: true, copyable: false },
    ],
    rootOther: [...look.rootOther, { path: 'zoo.css', kind: 'file', referenced: false }],
  });
  const rows = Object.fromEntries(fileRows(p).map((r) => [r.path, r]));
  assert.deepEqual(Object.fromEntries(Object.entries(rows).map(([path, r]) => [path, firstChoice(r)])), {
    'check.html': 'none', docs: 'copy', 'gone.pdf': 'none', 'img/map.png': 'copy', 'zoo.css': 'none', '会場.png': 'none',
  }, 'not one gone, one no page leads to, nor one that may not be named');
  assert.deepEqual(rows['zoo.css'].pages, ['check.html'], 'what needs it is said all the same');
  assert.deepEqual(filesChosen(p, {}), { docs: 'copy', 'img/map.png': 'copy' });
  assert.deepEqual(filesChosen(p, { docs: 'none', 'check.html': 'retire' }), { docs: 'none', 'img/map.png': 'copy', 'check.html': 'retire' }, 'the reader\'s own choices come first');
  assert.deepEqual(filesChosen(null, { docs: 'copy' }), { docs: 'copy' }, 'before a look: only those');
  assert.deepEqual(switchBody({ archivePath: '2026', files: filesChosen(p, { docs: 'none' }) }).copy, ['img/map.png']);
});

test('the links that break as chosen, as the look says them', () => {
  const said = { count: 21, items: [{ path: 'map/viewer.html', pages: ['index.html', 3], copyable: true }, { path: '会場.png', pages: ['css/a.css'], copyable: false }, 'odd', null] };
  for (const p of [readPreview({ ...look, broken: said, unread: 2 }), readFoldersLook({ ok: true, ready: true, outside: [], broken: said, unread: 2 })]) {
    assert.deepEqual(p.broken, { count: 21, items: [{ path: 'map/viewer.html', pages: ['index.html'], copyable: true }, { path: '会場.png', pages: ['css/a.css'], copyable: false }] });
    assert.equal(p.unread, 2);
  }
  // A server before these says neither: nothing breaks as far as it says, and what it lists is linked.
  const before = readPreview(look);
  assert.deepEqual([before.broken, before.unread], [{ count: 0, items: [] }, 0]);
  assert.deepEqual(before.outside[0], { path: 'img/map.png', exists: true, pages: ['access.html'], linked: true, copyable: true });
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

test('a preparing one with no address to be seen at: behind a front the operator sets one, on its own there is none to set', () => {
  assert.equal(noPreviewWords({ viewLink: null, standalone: false }), '確認用サイトのアドレスは、サーバー管理者が設定すると表示されます');
  assert.equal(noPreviewWords(null), '確認用サイトのアドレスは、サーバー管理者が設定すると表示されます');
  const own = noPreviewWords({ standalone: true });
  assert.match(own, /編集画面のプレビュー/);
  assert.match(own, /関係者に見せる/);
  assert.doesNotMatch(own, /サーバー管理者/, 'nothing an operator could set on a server on its own (standalone-editions.md §2.2)');
});

test('a server on its own shows a private one to whoever is signed in', () => {
  const e = { ...prep, visibility: 'private', viewUrl: 'https://cms.example/view/2028/' };
  assert.deepEqual(viewLinkOf({ standalone: true }, e), { href: 'https://cms.example/view/2028/' });
  assert.match(viewLinkOf({ standalone: true }, { ...e, viewUrl: undefined }).reason, /WGE_ORIGIN/);
  assert.equal(readEditions({ wge: 1, ok: true, editions: [{ id: '2028', label: 'x', state: 'preparing', visibility: 'private', url: null, viewUrl: 'https://cms.example/view/2028/' }] })[0].viewUrl, 'https://cms.example/view/2028/');
  assert.equal('viewUrl' in readEditions({ wge: 1, ok: true, editions: [{ id: '2028', label: 'x', state: 'preparing', viewUrl: 'javascript:alert(1)' }] })[0], false, 'only an address');
  const said = visibilityEffects({ ...prep, visibility: 'public' }, 'private', { standalone: true, top: null }).join('');
  assert.match(said, /ログインした人だけ/);
  assert.doesNotMatch(said, /ポータル/);
  assert.match(visibilityChoices({ ...prep }, { standalone: true }).find((c) => c.value === 'private').note, /WebGenEngine にログインした人だけ/);
});

test('a server on its own has no preview site: one being prepared is said to be seen nowhere until it is made live (standalone-editions.md §2.2)', () => {
  const on = { standalone: true, top: null };
  const at = (visibility) => ({ ...prep, visibility });
  assert.equal(stateLine(at('noindex'), on), '準備中（公開を切り替えるまで、サイトには表示されません）');
  assert.equal(stateLine(at('public'), on), '準備中（公開を切り替えるまで、サイトには表示されません）');
  assert.equal(stateLine(at('private'), on), '準備中（非公開。「関係者に見せる」からだけ見られます）');
  const choices = visibilityChoices(at('noindex'), on);
  assert.deepEqual(choices.map((c) => [c.value, c.own]), [['public', false], ['noindex', true], ['private', false]]);
  for (const c of choices) assert.doesNotMatch(c.note, /確認用サイト/, c.value);
  assert.match(choices[0].note, /公開を切り替えるまで、サイトには表示されません/);
  assert.match(choices[1].note, /編集画面のプレビュー/);
  assert.match(choices[2].note, /^「関係者に見せる」から（この WebGenEngine にログインした人だけが/);
  // The other states, and behind a front (the front's preview site): as before.
  for (const e of [{ ...live, visibility: 'public' }, { ...live, visibility: 'private' }, { ...past, visibility: 'public' }]) {
    assert.equal(stateLine(e, on), stateLine(e), JSON.stringify(e));
    assert.deepEqual(visibilityChoices(e, on).map((c) => c.note), visibilityChoices(e, { ...on, standalone: false }).map((c) => c.note.replace('ポータルにログインした人だけが', 'この WebGenEngine にログインした人だけが（役割を問わず）')), JSON.stringify(e));
  }
  assert.equal(stateLine(at('noindex')), '準備中（確認用サイトに表示。検索エンジンには表示されません）');
  assert.equal(stateLine(at('noindex'), { standalone: false }), '準備中（確認用サイトに表示。検索エンジンには表示されません）');
  assert.match(visibilityChoices(at('noindex'), { standalone: false })[1].note, /確認用サイトをだれでも見られますが/);
});

test('a server on its own: where one being prepared is kept, and what changing its way does, never said of a preview site (2026-12-17)', () => {
  const on = { standalone: true, top: null };
  const front = { standalone: false, viewLink: 'https://front.example/view/{id}', viewOff: null, top: null };
  const at = (visibility, more = {}) => ({ ...prep, visibility, ...more });
  assert.equal(placeWords(at('noindex'), on), '準備中の保管場所');
  assert.equal(placeWords(at('noindex', { folder: '2028' }), on), '準備中の保管場所', 'kept in a folder once: still seen nowhere until made live');
  assert.equal(placeWords(at('noindex')), '確認用サイト', 'behind a front: as before');
  assert.equal(placeWords(at('noindex'), front), '確認用サイト');
  // The row's notes, a refusal, a change's leftovers and a sweep say it as the panel does (the list given).
  const left = at('noindex', { leftPublic: 2, foreign: 1 });
  for (const l of leftWords(left, on)) assert.match(l.text, /^準備中の保管場所に/, l.text);
  for (const l of leftWords(left, front)) assert.match(l.text, /^確認用サイトに/, l.text);
  assert.match(visibilityRefusal({ reason: 'path-occupied', paths: ['a.html'] }, at('private'), on), /^戻す先（準備中の保管場所）に/);
  assert.match(visibilityDone({ changed: true, leftBehind: ['a.html'] }, at('noindex'), 'private', on).details.at(-1), /以前の場所（準備中の保管場所）に/);
  assert.match(sweepDone({ swept: 1 }, at('private'), on).words, /^準備中の保管場所から/);
  assert.match(sweepDone({ swept: 1 }, at('private')).words, /^確認用サイトから/, 'unsaid: as before');
  for (const e of [{ ...live, visibility: 'public' }, { ...past, visibility: 'public' }, { ...live, folder: '2027', visibility: 'public' }]) {
    assert.equal(placeWords(e, on), placeWords(e), 'the other states: as before');
  }
  for (const [from, to] of [['noindex', 'public'], ['public', 'noindex'], ['noindex', 'private'], ['private', 'noindex'], ['private', 'public']]) {
    for (const e of [at(from), at(from, { folder: '2028' })]) {
      const lines = visibilityEffects(e, to, on);
      assert.ok(lines.length > 0, `${from} → ${to}`);
      for (const line of lines) assert.doesNotMatch(line, /確認用サイト|2028\//, `${from} → ${to}: ${line}`);
    }
  }
  assert.match(visibilityEffects(at('noindex'), 'public', on)[0], /検索エンジンに表示される設定に戻します。.*公開を切り替えるまでサイトに表示されないのは、今までと同じです。$/);
  assert.match(visibilityEffects(at('public'), 'noindex', on)[0], /検索エンジンに表示しない設定にします。.*公開を切り替えるまでサイトに表示されないのは、今までと同じです。$/);
  assert.equal(visibilityEffects(at('noindex'), 'private', on)[0], '準備中の保管場所のページ・画像を、非公開の保管場所へ移します（WebGenEngine 以外で置かれたファイルは残ります）。');
  assert.match(visibilityEffects(at('noindex'), 'private', on).at(-1), /この WebGenEngine にログインした人だけ/);
  assert.equal(visibilityEffects(at('private'), 'noindex', on)[0], '非公開の保管場所から準備中の保管場所へ戻します（検索エンジンに表示しない設定で）。公開を切り替えるまで、サイトには表示されません。');
  // Behind a front (its preview site), and the other states on its own: as before.
  assert.match(visibilityEffects(at('noindex'), 'private', front)[0], /^確認用サイトのページ・画像を、非公開の保管場所へ移します。確認用サイトのアドレスでは見られなくなります/);
  assert.match(visibilityEffects(at('private'), 'noindex', front)[0], /^非公開の保管場所から確認用サイトへ戻します/);
  for (const [e, to] of [[{ ...live, visibility: 'public' }, 'noindex'], [{ ...live, visibility: 'private' }, 'public'], [{ ...past, visibility: 'public' }, 'noindex']]) {
    assert.deepEqual(visibilityEffects(e, to, on), visibilityEffects(e, to, { ...front, viewLink: null }), JSON.stringify([e.state, e.visibility, to]));
  }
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

// ------------------------------------------------------------ editions in folders (editions.md §14)

const folderList = (more = {}) => readList({
  wge: 1,
  ok: true,
  editions: [
    { id: '2025', label: '2025 年のサイト', state: 'past', url: 'https://fest.example/2025/', archivePath: '2025', visibility: 'public', folder: '2025' },
    { id: '2024', label: '2024 年のサイト', state: 'past', url: 'https://fest.example/2024/', archivePath: '2024', visibility: 'public' },
    { id: '2026', label: '2026 年のサイト', state: 'live', url: 'https://fest.example/2026/', visibility: 'public', folder: '2026' },
    { id: '2027', label: '2027 年のサイト', state: 'preparing', url: 'https://preview.fest.example/2027/', visibility: 'noindex' },
  ],
  switching: false,
  lastSwitch: null,
  top: { id: '2026', url: 'https://fest.example/2026/', kind: 'redirect', state: 'ok' },
  ...more,
});

test('the list says which are kept in their own folder and where the site\'s top sends; without them, as before', () => {
  const list = folderList();
  assert.equal(list.editions.find((e) => e.id === '2026').folder, '2026');
  assert.equal(Object.hasOwn(list.editions.find((e) => e.id === '2024'), 'folder'), false, 'at the root\'s way: no folder said');
  assert.deepEqual(list.top, { id: '2026', url: 'https://fest.example/2026/', kind: 'redirect', state: 'ok' });
  assert.equal(inFolders(list), true);
  assert.equal(readList({ wge: 1, ok: true, editions: [] }).top, null);
  assert.equal(readTop({ id: '2026', kind: 'stopped', stopped: true, state: 'odd', url: 'javascript:x' }).kind, 'stopped');
  assert.equal(readTop({ id: '2026', state: 'odd', url: 'javascript:x' }).url, null);
  assert.equal(readTop({ id: 'Bad!' }), null);
  assert.equal(readEditions({ wge: 1, ok: true, editions: [{ id: 'a', label: 'a', state: 'live', folder: 'Bad/' }] })[0].folder, undefined, 'not a folder\'s name: none');
  const last = readList({ wge: 1, ok: true, editions: [], lastSwitch: { n: 4, from: '2026', to: '2026', archivePath: '2026', at: 9, undone: false, undoneAt: null, kind: 'folders', folder: '2026' } }).lastSwitch;
  assert.equal(last.kind, 'folders');
  assert.equal(last.folder, '2026');
});

test('a past one in its own folder may be edited, and each row says where it is seen', () => {
  const list = folderList();
  const [past, rootPast, live] = list.editions;
  assert.equal(editable(past), true);
  assert.equal(editable(rootPast), false);
  assert.equal(stateLine(past), '過去（https://fest.example/2025/ に公開しています。編集できます）');
  assert.equal(stateLine({ ...past, url: null, visibility: 'private' }), '過去（非公開。サイトの 2025/ には表示していません。編集できます）');
  assert.equal(stateLine(rootPast), '過去（サイトの 2024/ に残しています）', 'the root\'s way: as before');
  assert.equal(stateLine(live), '公開中（https://fest.example/2026/ に公開しています）');
  assert.equal(stateLine({ ...live, visibility: 'noindex' }), '公開中（https://fest.example/2026/ に公開しています。検索エンジンには表示されません）');
  assert.equal(stateLine({ ...live, url: null, visibility: 'private' }), '公開中（公開を停止しています。サイトの 2026/ には表示していません）');
  assert.equal(placeWords(live), 'フォルダ（2026/）');
  assert.equal(placeWords(past), 'フォルダ（2025/）');
});

test('an edition\'s folder is checked as the server checks its form, and never another\'s', () => {
  const list = folderList();
  assert.deepEqual(foldersTaken(list.editions, '2027').sort(), ['2024', '2025', '2026']);
  assert.deepEqual(foldersTaken(list.editions, '2026').sort(), ['2024', '2025'], 'its own is not taken');
  assert.equal(folderProblem('', []), 'フォルダ名を入力してください（例: 2026）。');
  for (const bad of ['-2027', '2027-', 'a/b', 'A27', 'media', 'blog', 'xn--abc', 'a'.repeat(64)]) assert.notEqual(folderProblem(bad), null, bad);
  for (const good of ['2027', 'fest-2027', 'a', 'a'.repeat(63)]) assert.equal(folderProblem(good), null, good);
  assert.equal(folderProblem('2025', foldersTaken(list.editions, '2027')), '2025/ はほかのエディションが使っています。別の名前にしてください。');
});

test('the line of the site\'s top: where it sends, changed by hand, taken away, stopped', () => {
  const list = folderList();
  assert.equal(topRootUrl(list.top, list.editions), 'https://fest.example/');
  assert.deepEqual(topLine(list.top, list.editions), { text: 'サイトのトップ（https://fest.example/）は、「2026 年のサイト」（2026/）へ転送しています。', tone: 'ok', canChange: true });
  const changed = topLine({ ...list.top, state: 'changed' }, list.editions);
  assert.equal(changed.canChange, false, 'a file changed by hand is never written over');
  assert.equal(changed.tone, 'warn');
  assert.match(changed.text, /サーバー管理者に確認/);
  const missing = topLine({ ...list.top, state: 'missing' }, list.editions);
  assert.equal(missing.canChange, true, 'one taken away is put again by the change');
  assert.match(missing.text, /index\.html がありません/);
  const stopped = topLine({ id: '2026', url: null, kind: 'stopped', state: 'ok' }, list.editions);
  assert.equal(stopped.text, 'サイトのトップは、転送先の「2026 年のサイト」（2026/）が非公開のため、「公開を停止しています」のページを表示しています。公開範囲を戻すか、転送先を変更すると転送に戻ります。');
  assert.deepEqual(topTargets(list.editions).map((e) => e.id), ['2025', '2026'], 'kept in a folder, not private: a past one too');
  assert.deepEqual(topTargets(list.editions.map((e) => (e.id === '2025' ? { ...e, visibility: 'private' } : e))).map((e) => e.id), ['2026']);
});

test('the line of the site\'s top where each edition is at an address of its own (§14.11.4)', () => {
  const list = folderList();
  const away = readTop({ id: '2026', url: 'https://2026.fest.example/', kind: 'redirect', state: 'ok', rootUrl: 'https://fest.example/' });
  assert.equal(away.rootUrl, 'https://fest.example/', 'the top\'s address is read');
  assert.equal(topRootUrl(away, list.editions), 'https://fest.example/', 'said by the server: not made from where it sends');
  assert.deepEqual(topLine(away, list.editions), { text: 'サイトのトップ（https://fest.example/）は、「2026 年のサイト」（https://2026.fest.example/）へ転送しています。', tone: 'ok', canChange: true });
  assert.equal(topRootUrl({ ...away, rootUrl: undefined }, list.editions), null, 'without it, none made from another host');
  assert.equal(readTop({ id: '2026', url: null, kind: 'redirect', state: 'ok', rootUrl: 'javascript:x' }).rootUrl, undefined, 'only an http(s) address');
  assert.equal('rootUrl' in readTop(list.top), false, 'without it, the top read as before');
  const [problem] = readProblems([{ reason: 'folder-host', host: 'www.fest.example', message: 'x' }]);
  assert.equal(problem.host, 'www.fest.example');
  assert.equal(problemWords(problem), 'このフォルダ名から作るアドレス（www.fest.example）は、サイトのトップ・確認用サイト・管理画面のどれかと同じになるため使えません。別の名前にしてください。');
  assert.equal(readProblems([{ reason: 'folder-taken', host: 'x' }])[0].host, undefined, 'a host only with folder-host');
  assert.match(manageRefusal({ reason: 'folder-host' }), /管理画面のどれかと同じ/);
});

test('what the list read again says of a move to folders and of a change of the top whose answer did not come', () => {
  const before = folderList({ editions: folderList().editions.map((e) => ({ ...e, folder: e.id === '2026' ? undefined : e.folder })), top: null });
  assert.equal(foldersOutcome(before, '2026'), 'not-done');
  assert.equal(foldersOutcome({ ...before, switching: true }, '2026'), 'running');
  assert.equal(foldersOutcome(folderList(), '2026'), 'done');
  assert.equal(foldersOutcome(null, '2026'), null);
  assert.equal(topOutcome(folderList(), '2026'), 'done');
  assert.equal(topOutcome(folderList(), '2025'), 'not-done');
  assert.equal(topOutcome(folderList({ top: { id: '2025', kind: 'stopped', state: 'ok' } }), '2025'), 'not-done', 'stopped is not sent there');
  assert.equal(topOutcome(folderList({ switching: true }), '2025'), 'running');
});

test('the new reasons are in words, both as refusals and as problems of a look; a 403 there is the front not passing the way yet', () => {
  for (const reason of ['already-folders', 'folder-private', 'folder-name', 'folder-taken', 'folder-needed', 'folder-switch', 'top-occupied', 'top-changed', 'top-target', 'not-folders', 'switch-unknown', 'edition-private']) {
    assert.notEqual(manageRefusal({ reason }, 'FALLBACK'), 'FALLBACK', reason);
  }
  for (const reason of ['already-folders', 'folder-private', 'folder-name', 'folder-taken', 'folder-needed', 'top-occupied', 'top-changed', 'edition-private']) {
    assert.doesNotMatch(problemWords({ reason }), /エラーコード/, reason);
  }
  assert.equal(problemWords({ reason: 'folder-taken', by: 'edition' }), 'このフォルダ名は、ほかのエディションが使っています。別の名前にしてください。');
  assert.match(problemWords({ reason: 'folder-taken', by: 'stub' }), /案内ページ/);
  assert.match(problemWords({ reason: 'folder-taken', by: 'root' }), /ファイルかフォルダ/);
  assert.deepEqual(readProblems([{ reason: 'folder-taken', by: 'stub', message: 'm' }]), [{ reason: 'folder-taken', message: 'm', path: undefined, id: undefined, ids: undefined, by: 'stub' }]);
  // A page of an edition written again whose place begins with that name (§14.2): its place said.
  assert.match(problemWords({ reason: 'folder-taken', by: 'page', id: '2025', path: 'next/a.html' }), /next\/a\.html/);
  assert.doesNotMatch(problemWords({ reason: 'folder-taken', by: 'page', id: '2025', path: 'next/a.html' }), /サイトのトップにすでにあります/);
  assert.deepEqual(readProblems([{ reason: 'folder-taken', by: 'page', id: '2025', path: 'next/a.html', message: 'm' }]), [{ reason: 'folder-taken', message: 'm', path: 'next/a.html', id: '2025', ids: undefined, by: 'page' }]);
  assert.match(problemWords({ reason: 'path-occupied', path: 'index.html' }, 'folder-switch'), /準備中に戻す場所/);
  assert.match(problemWords({ reason: 'path-reserved', path: '2025/x.html' }, 'folder-switch'), /ほかのエディションのフォルダ/);
  assert.match(problemWords({ reason: 'path-reserved', path: '2025/x.html' }), /現在のサイトを残すフォルダ名/, 'the root\'s way: as before');
  assert.equal(problemWords({ reason: 'copy-path', path: 'x', message: 'm' }, 'folders'), '「x」はフォルダへコピーできません。m');
  assert.equal(relayRefusal({ ok: false, reason: 'retire-path', path: 'x', message: 'm' }, 'f'), '「x」はフォルダへ移動できません。m', 'the move\'s 422 is said as the move\'s');
  assert.equal(problemWords({ reason: 'not-a-site' }, 'folders'), 'フォルダに移せるのは、サイト名が設定されたサイトだけです。');
  assert.match(problemWords({ reason: 'retire-path', path: 'x' }), /過去のフォルダへ移動できません/, 'a switch: as before');
  assert.match(relayRefusal({ ok: false, reason: 'forbidden' }, 'x'), /ポータルがまだ中継していません/);
  assert.equal(relayRefusal(answerOf(403, null), 'x'), relayRefusal({ reason: 'forbidden' }, 'x'), 'a front\'s 403 without the server\'s answer');
  assert.equal(relayRefusal({ reason: 'busy' }, 'x'), manageRefusal({ reason: 'busy' }, 'x'));
  assert.equal(manageRefusal({ reason: 'forbidden' }), 'エディションを管理できるのは、サイトの管理者だけです。', 'the other ways: as before');
});

test('the move to folders: its body, its look, and what it did', () => {
  assert.deepEqual(foldersBody({ folder: ' 2026 ', files: { 'b.png': 'copy', 'a.html': 'retire', 'c.txt': 'none' } }), { folder: '2026', copy: ['b.png'], retire: ['a.html'], dryRun: true });
  assert.deepEqual(foldersBody({ folder: '2026' }, '2026 年のサイト'), { folder: '2026', copy: [], retire: [], confirm: '2026 年のサイト' });
  const look = readFoldersLook({
    wge: 1, ok: true, ready: false, edition: { id: '2026', label: '2026 年のサイト', state: 'live' },
    problems: [{ reason: 'folder-taken', by: 'root', message: 'x' }],
    folder: { name: '2026', url: 'https://fest.example/2026/' }, top: { url: 'https://fest.example/', target: '2026' },
    stubs: { count: 2, sample: [{ path: 'access.html', to: '2026/access.html' }, 'odd', { path: 'blog/a/index.html', to: '2026/blog/a/' }] },
    outside: [{ path: 'map.png', pages: ['access.html'] }], rootOther: [{ path: 'map.png', kind: 'file', referenced: true }], rootOtherTruncated: false,
    copy: [], retire: [], notes: ['sitemap.xml はサイトのトップから無くなります'],
  });
  assert.equal(look.opened, true);
  assert.equal(look.ready, false);
  assert.equal(look.problems[0].by, 'root');
  assert.deepEqual(look.stubs, { count: 2, sample: [{ path: 'access.html', to: '2026/access.html' }, { path: 'blog/a/index.html', to: '2026/blog/a/' }] });
  assert.deepEqual(look.top, { url: 'https://fest.example/', target: '2026' });
  assert.deepEqual(look.notes, ['sitemap.xml はサイトのトップから無くなります']);
  assert.deepEqual(fileRows(look).map((r) => r.path), ['map.png'], 'the files are listed as a switch lists them');
  const stopped = readFoldersLook({ wge: 1, ok: true, ready: false, edition: { id: '2026', label: 'x', state: 'live' }, problems: [{ reason: 'folder-private', message: 'm' }] });
  assert.equal(stopped.opened, false, 'not opened: its problems alone');
  assert.equal(readFoldersLook({ ok: false, ready: false, reason: 'not-ready', problems: [] }).ready, false, 'a 409 not-ready is its look');
  assert.equal(readFoldersLook({ ok: false, ready: false, reason: 'retire-path', path: 'x' }), null, 'a refusal is said by manageRefusal');
  const done = foldersDone({ ok: true, folder: { name: '2026', url: 'https://fest.example/2026/' }, copied: ['map.png'], retired: [], stubs: { count: 3, sample: [] } }, '2026 年のサイト');
  assert.equal(done.words, '「2026 年のサイト」をフォルダ 2026/（https://fest.example/2026/） に移しました。サイトのトップは 2026/ へ転送しています。');
  assert.deepEqual(done.details, ['フォルダへコピーしたもの: map.png', 'サイトのトップの、無くなったページの場所に、2026/ の同じページへの案内ページを 3 件置きました。', 'Search Console に送ったサイトマップは、2026/sitemap.xml に送り直してください。']);
});

test('the switch while the live one is in its folder: its body, its look (posts to choose, the top before and after), what it did', () => {
  assert.deepEqual(folderSwitchBody({ folder: ' 2027 ', posts: { b: 'drop', a: 'keep' } }), { folder: '2027', keepPosts: ['a'], dropPosts: ['b'] });
  const p = readPreview({
    ok: true, ready: false, kind: 'folder-switch', from: { id: '2026', label: '2026 年のサイト', state: 'live' }, to: { id: '2027', label: '2027 年のサイト', state: 'preparing' },
    folder: { name: '2027', url: 'https://fest.example/2027/' }, top: { now: { id: '2025', url: 'https://fest.example/2025/' }, after: { id: '2027', url: 'https://fest.example/2027/' } },
    problems: [{ reason: 'post-decision', ids: ['p1'] }], posts: { move: [], prepared: [{ id: 'p1', title: 'テスト', published: true }] },
    pending: { from: {}, to: {} }, notes: ['サイトのトップは今「2025 年のサイト」へ転送しています'],
  });
  assert.equal(p.kind, 'folder-switch');
  assert.equal(p.opened, true, 'its posts are chosen though it lists no files');
  assert.deepEqual(postsToChoose(p).map((x) => x.id), ['p1']);
  assert.deepEqual(p.folder, { name: '2027', url: 'https://fest.example/2027/' });
  assert.deepEqual(p.top, { now: { id: '2025', url: 'https://fest.example/2025/' }, after: { id: '2027', url: 'https://fest.example/2027/' } });
  assert.deepEqual(p.notes, ['サイトのトップは今「2025 年のサイト」へ転送しています']);
  assert.equal(Object.hasOwn(readPreview({ ok: true, ready: true, outside: [] }), 'kind'), false, 'the root\'s way: as before');
  const top = { id: '2027', url: 'https://fest.example/2027/', kind: 'redirect', state: 'ok' };
  assert.deepEqual(switchDetails({ kind: 'folder-switch', to: '2027', moved: [], kept: ['p1'], dropped: [], top }), ['準備中のエディションで書いた記事 1 件を残しました。', 'サイトのトップの転送先を、新しく公開したエディションに変更しました。']);
  assert.match(switchDetails({ kind: 'folder-switch', to: '2027', top: { ...top, id: '2026' } }).at(-1), /転送先は変更していません/);
  // The top's index.html taken away by hand: said as missing, with the way to put it again, never as changed.
  const missing = switchDetails({ kind: 'folder-switch', to: '2027', top: { ...top, id: '2026', state: 'missing' } }).at(-1);
  assert.match(missing, /index\.html がありません/);
  assert.match(missing, /「転送先を変更」/);
  assert.doesNotMatch(missing, /書き換えられて/);
});

test('the last switch in words by what it was, and taking it back', () => {
  const labels = { 2026: '2026 年のサイト', 2027: '2027 年のサイト' };
  const labelOf = (id) => labels[id] ?? id;
  const moved = lastSwitchWords({ n: 4, from: '2026', to: '2026', archivePath: '2026', at: null, kind: 'folders', folder: '2026' }, labelOf);
  assert.equal(moved.title, '直前のフォルダへの移動');
  assert.equal(moved.line, '「2026 年のサイト」をフォルダ 2026/ に移し、サイトのトップを転送に変えました。');
  assert.equal(moved.button, 'フォルダへの移動を取り消す');
  assert.match(moved.intro, /サイトのトップに戻ります/);
  assert.equal(moved.done, 'フォルダへの移動を取り消しました。「2026 年のサイト」はサイトのトップに戻りました。');
  const between = lastSwitchWords({ n: 5, from: '2026', to: '2027', archivePath: '2026', at: null, kind: 'folder-switch', folder: '2027' }, labelOf);
  assert.equal(between.title, '直前の切り替え');
  assert.equal(between.intro, '取り消すと、公開中のサイトが「2026 年のサイト」に戻り、「2027 年のサイト」は準備中に戻ります。2027/ のページを削除し、準備中に戻します。2026/ には触りません。');
  const root = lastSwitchWords({ n: 3, from: '2025', to: '2026', archivePath: '2025', at: null }, labelOf);
  assert.equal(root.line, '「2025」から「2026 年のサイト」へ公開を切り替えました。「2025」は過去のエディションとして、サイト内の 2025/ にあります。', 'the root\'s way: as before');
  const u = { back: 0, stay: 1, stubs: 2, retired: ['map.png'], problems: [], ready: true };
  assert.deepEqual(undoLines(u, 'folders', 'a', 'a'), ['サイトのトップに置いた案内ページ 2 件を削除します。', 'フォルダへ移動したもの 1 件（map.png）を元の場所に戻します。', 'Search Console のサイトマップをフォルダのものに送り直していた場合は、サイトのトップの sitemap.xml に戻してください。']);
  assert.doesNotMatch(undoLines(u, 'folder-switch', 'a', 'b').join(''), /戻します（切り替え後に書いた記事/, 'no post moves back');
  assert.equal(undoLines(u, 'folder-switch', 'a', 'b').at(-1), 'サイトのトップの転送先は、切り替える前のエディションに戻します。');
  assert.equal(undoLines(u, 'folder-switch', 'a', 'b', false).at(-1), 'サイトのトップの転送先は変わりません（今は「b」以外へ転送しているため）。', 'the top sent elsewhere since is left');
  assert.match(undoLines(u, null, 'a', 'b')[0], /ブログの記事 0 件を「a」へ戻します/);
  assert.deepEqual(undoDetails({ folder: '2027', leftInFolder: ['note.txt'] }, '2026', 'folder-switch'), ['フォルダ 2027/ に、WebGenEngine が作成したもの以外のファイルが残っているため、フォルダは削除していません: note.txt']);
  assert.deepEqual(undoDetails({ stubsRemoved: 2, retiredBack: ['map.png'] }, '2026', 'folders'), ['サイトのトップに置いた案内ページ 2 件を削除しました。', 'フォルダへ移動していたもの 1 件を元の場所に戻しました。']);
});

test('how one in its own folder is shown: private is its folder not served, and only the one the top sends to stops the top', () => {
  const list = folderList();
  const [past, , live] = list.editions;
  assert.equal(isTopOf(live, list), true);
  assert.equal(isTopOf(past, list), false);
  assert.equal(needsConfirm(live, 'private', list), true);
  assert.equal(needsConfirm(past, 'private', list), false);
  assert.equal(needsConfirm(past, 'private', { top: { id: '2025' } }), true, 'the past one the top sends to: its name tag typed');
  assert.equal(needsConfirm(past, 'noindex', { top: { id: '2025' } }), false);
  const stop = visibilityEffects(live, 'private', list);
  assert.match(stop[0], /2026\/ の中のアドレスは表示されなくなります/);
  assert.equal(stop[1], 'サイトのトップの転送のページを、「ただいま公開を停止しています」のページに替えます（公開範囲を戻すと転送に戻ります）。');
  assert.equal(visibilityEffects(past, 'private', list)[1], 'サイトのトップの転送先は変わりません。');
  assert.match(visibilityEffects({ ...live, visibility: 'private' }, 'public', list).join(''), /停止中のページから転送に戻ります/);
  assert.match(visibilityChoices(live, list).find((c) => c.value === 'private').note, /サイトのトップは「ただいま公開を停止しています」のページに替わります/);
  assert.doesNotMatch(visibilityChoices(past, list).find((c) => c.value === 'private').note, /サイトのトップ/);
  assert.equal(visibilityDone({ changed: true }, live, 'private', list).words, '「2026 年のサイト」の公開を停止しました。2026/ は表示されなくなり、「関係者に見せる」からだけ見られます。サイトのトップには「公開を停止しています」のページが表示されています。');
  assert.equal(visibilityRefusal({ reason: 'confirm-needed' }, past), '確認のために入力した表示名が違います。エディションの表示名「2025 年のサイト」をそのまま入力してください（何も変更していません）。');
  assert.match(visibilityRefusal({ reason: 'confirm-needed' }, live), /公開中のエディションの表示名/, 'the live one: as before');
});

// ------------------------------------------------------------ the site at the root, before the ledger (standalone-editions.md §0.8)

test('before the ledger, a server on its own says the site at the root apart: one row, live at the top, provisional', async () => {
  const { readCurrent, rowsOf } = await import('./editions-core.mjs');
  const said = { id: '2026', label: '2026 年度', state: 'live', atRoot: true, url: 'https://fest.example/', provisional: true };
  const list = readList({ wge: 1, ok: true, editions: [], standalone: true, current: said });
  assert.deepEqual(list.editions, [], 'the editions none, as before');
  assert.deepEqual(list.current, { id: '2026', label: '2026 年度', state: 'live', url: 'https://fest.example/', createdAt: null, switchedAt: null, archivePath: null, visibility: 'public', leftPublic: 0, foreign: 0, provisional: true });
  assert.deepEqual(rowsOf(list.editions, list.current), [list.current], 'its row is the list\'s one');
  assert.equal(stateLine(list.current), '公開中');
  assert.equal(editable(list.current), true, 'edited at the root');
  assert.equal(readList({ wge: 1, ok: true, editions: [], standalone: true, current: { ...said, url: null } }).current.url, null, 'no address of the site: none');
  assert.equal(readList({ wge: 1, ok: true, editions: [], standalone: true, current: { ...said, url: 'javascript:x' } }).current.url, null, 'only an http(s) address');
  // Not in its form: none (the screen asks the name in empty fields, as before).
  for (const bad of [null, 'x', { ...said, id: '2026!' }, { ...said, id: 7 }, { ...said, label: '' }, { ...said, label: 'あ'.repeat(61) }, { ...said, label: 'a\nb' }]) {
    assert.equal(readCurrent(bad), null, JSON.stringify(bad));
  }
  assert.equal(readList({ wge: 1, ok: true, editions: [], standalone: true }).current, null, 'a server that says none');
  // Once the ledger is there, the editions alone (it is one of them).
  const kept = readList({ ...listed({ standalone: true }), current: said });
  assert.equal(kept.current, null);
  assert.deepEqual(rowsOf(kept.editions, kept.current).map((e) => e.id), ['2026', '2027']);
  assert.deepEqual(rowsOf([], null), []);
});

test('the name of the site at the root the first time: as a new one\'s, and not the next one\'s address name', async () => {
  const { firstProblems, firstSummary, PROVISIONAL_NOTE } = await import('./editions-core.mjs');
  assert.deepEqual(firstProblems({ label: '2026 年度', id: '2026' }, '2027'), { label: null, id: null });
  assert.deepEqual(firstProblems({ label: '2026 年度', id: '2026' }, ''), { label: null, id: null }, 'nothing typed for the next one yet');
  // Early in a year the default is the next one's year: said at the site at the root's field.
  const clash = firstProblems({ label: '2027 年度', id: '2027' }, '2027');
  assert.equal(clash.label, null);
  assert.match(clash.id, /次のエディションと同じです/);
  assert.match(firstProblems({ label: ' ', id: '2026' }, '2027').label, /表示名を入力して/);
  assert.match(firstProblems({ label: 'x', id: 'A' }, '2027').id, /英小文字/);
  assert.equal(firstSummary({ label: ' 2026 年度 ', id: '2026' }), '今のサイトは「2026 年度」（アドレスに使う名前: 2026）として、公開中のエディションになります。URL は変わりません。');
  assert.equal(firstSummary({ label: '', id: '2026' }), '今のサイトは公開中のエディションになります。URL は変わりません。', 'a name not yet right: not said');
  assert.equal(firstSummary(null), '今のサイトは公開中のエディションになります。URL は変わりません。', 'its fields open');
  assert.match(PROVISIONAL_NOTE, /今のサイトの名前を変更/);
  assert.doesNotMatch(PROVISIONAL_NOTE, /まだありません/);
  // What is sent: the name as the fields hold it (the server's default only for a client that names none).
  assert.deepEqual(createBody({ way: 'copy', label: '2027 年度', id: '2027', from: '2026', what: {}, entries: [], first: { label: '2026 年度', id: '2026' } }).first, { id: '2026', label: '2026 年度' });
});

test('the row of the site at the root says the name it will be made with: its fields\', while right', async () => {
  const { readCurrent, shownCurrent } = await import('./editions-core.mjs');
  const current = readCurrent({ id: '2027', label: '2027 年度', state: 'live', atRoot: true, url: null, provisional: true });
  assert.deepEqual(shownCurrent(current, { label: ' 2026 年度 ', id: '2026' }), { ...current, id: '2026', label: '2026 年度' }, 'renamed in its fields');
  assert.equal(shownCurrent(current, { label: '2027 年度', id: '2027' }).id, '2027', 'as said');
  assert.equal(shownCurrent(current, { label: '', id: '2026' }), current, 'a name not yet right: the one said');
  assert.equal(shownCurrent(current, { label: 'x', id: '20 26' }), current);
  assert.equal(shownCurrent(current, null), current);
  assert.equal(shownCurrent(null, { label: 'x', id: 'x' }), null, 'none: none');
});

// ------------------------------------------------------------ renaming one (edition-rename.md §3.5)

test('the list says the old ids still sent on to an edition, only where there are any', () => {
  const [one, two] = readEditions({ wge: 1, ok: true, editions: [
    { id: '2025', label: '2025', state: 'live', renamedFrom: ['2026', 'Bad!', 3] },
    { id: '2027', label: '2027', state: 'preparing', renamedFrom: [] },
  ] });
  assert.deepEqual(one.renamedFrom, ['2026'], 'those in the form of an id');
  assert.equal('renamedFrom' in two, false, 'none: not said, as before');
});

test('what is typed to rename one is checked as the server checks it', async () => {
  const { renameProblems, renameChanges } = await import('./editions-core.mjs');
  const e = { id: '2026', label: '2026 年度', state: 'live' };
  const editions = [e, { id: '2027', label: '2027 年度', state: 'preparing', renamedFrom: ['2024'] }, { id: '2023', label: '2023', state: 'past', renamedFrom: [] }];
  assert.deepEqual(renameProblems({ label: '2026 年度', id: '2026' }, e, editions), { label: null, id: null });
  assert.deepEqual(renameProblems({ label: 'x', id: '2025' }, { ...e, renamedFrom: ['2025'] }, editions), { label: null, id: null }, 'its own old id: taken back');
  assert.match(renameProblems({ label: 'x', id: '2027' }, e, editions).id, /「2027 年度」が使っています/);
  assert.match(renameProblems({ label: 'x', id: '2024' }, e, editions).id, /「2027 年度」の古いアドレスから転送/);
  assert.match(renameProblems({ label: 'x', id: 'Bad Id' }, e, editions).id, /英小文字/);
  assert.match(renameProblems({ label: ' ', id: '2026' }, e, editions).label, /表示名を入力/);
  assert.equal(renameChanges(e, { label: ' 2026 年度 ', id: '2026' }), false, 'its spaces at either end are no change');
  assert.equal(renameChanges(e, { label: '2026 年度', id: '2025' }), true);
  assert.equal(renameChanges(e, { label: '2026', id: '2026' }), true);
});

test('what is sent: only what changes, the choice of sending the old address on with a new id', async () => {
  const { renameBody } = await import('./editions-core.mjs');
  const e = { id: '2026', label: '2026 年度', state: 'live' };
  assert.deepEqual(renameBody(e, { label: ' 2026 年 ', id: '2026', redirect: false }), { label: '2026 年' });
  assert.deepEqual(renameBody(e, { label: '2026 年度', id: '2025', redirect: true }), { id: '2025', redirect: true });
  assert.deepEqual(renameBody(e, { label: '2025 年度', id: '2025', redirect: false }, true), { label: '2025 年度', id: '2025', redirect: false, dryRun: true });
});

test('its look\'s addresses as before → after, and the lines under the fields', async () => {
  const { changeLines, redirectNote, renameSiteNote } = await import('./editions-core.mjs');
  assert.deepEqual(changeLines([
    { kind: 'editor', from: 'https://cms.example/e/2026/editor/', to: 'https://cms.example/e/2025/editor/' },
    { kind: 'view', from: 'https://cms.example/view/2026/', to: 'https://cms.example/view/2025/' },
    { kind: 'other', from: 'a', to: 'b' }, null,
  ]), ['編集画面: https://cms.example/e/2026/editor/ → https://cms.example/e/2025/editor/', '関係者に見せるページ: https://cms.example/view/2026/ → https://cms.example/view/2025/']);
  assert.deepEqual(changeLines(undefined), []);
  assert.equal(renameSiteNote({ id: '2026', state: 'live', url: 'https://fest.example/' }), 'サイトのアドレス（https://fest.example/）は変わりません。次に公開を切り替えるとき、今のサイトを残すフォルダ名の初期値になります。');
  assert.equal(renameSiteNote({ id: '2026', state: 'live', url: null, folder: '2026' }), 'サイトのアドレス（サイトの 2026/）は変わりません。');
  assert.equal(renameSiteNote({ id: '2025', state: 'past', url: null, archivePath: 'archive/2025' }), 'サイトのアドレス（サイトの archive/2025/）は変わりません。');
  assert.equal(renameSiteNote({ id: '2027', state: 'preparing', url: null }), '公開中のサイトのアドレスは変わりません。');
  assert.match(redirectNote(true), /新しいアドレスに移動します/);
  assert.match(redirectNote(false), /リンク切れになります/);
  assert.match(redirectNote(false), /関係者に見せる/);
});

test('a rename refused, what happened when no answer came, and what it says once done', async () => {
  const { renameDone, renameOutcome, renameRefusal } = await import('./editions-core.mjs');
  assert.deepEqual(renameRefusal({ ok: false, reason: 'edition-id-renamed', message: '「2024」は、エディション「2027」の古いアドレスとして…' }), { field: 'id', text: '「2024」は、エディション「2027」の古いアドレスとして…。' });
  assert.equal(renameRefusal({ ok: false, reason: 'edition-exists' }).field, 'id');
  assert.equal(renameRefusal({ ok: false, reason: 'edition-label' }).field, 'label');
  assert.match(renameRefusal({ ok: false, reason: 'busy' }).text, /処理中/);
  assert.match(renameRefusal({ ok: false, reason: 'redirect-unknown' }).text, /すでにありません/);
  const e = { id: '2026', label: '2026 年度', state: 'live' };
  const list = (editions, switching = false) => ({ editions, switching });
  assert.equal(renameOutcome(list([{ ...e, id: '2025' }]), { label: '2026 年度', id: '2025' }), 'done');
  assert.equal(renameOutcome(list([e]), { label: '2026 年度', id: '2025' }), 'not-done');
  assert.equal(renameOutcome(list([e], true), { label: '2026 年度', id: '2025' }), 'running');
  assert.equal(renameOutcome(null, { label: 'x', id: '2025' }), null);
  assert.equal(renameDone(e, { label: '2026 年度', id: '2025', redirect: true }), '「2026 年度」のアドレスに使う名前を「2026」から「2025」に変更しました。古いアドレスは新しいアドレスに転送します。');
  assert.equal(renameDone(e, { label: '2025 年度', id: '2026' }), '「2026 年度」の表示名を「2025 年度」に変更しました。');
  assert.equal(renameDone(e, { label: '2025 年度', id: '2025', redirect: false }), '「2026 年度」の表示名を「2025 年度」に、アドレスに使う名前を「2026」から「2025」に変更しました。古いアドレスは転送しません。');
});

// ------------------------------------------------------------ renaming a public folder (edition-rename.md §4.4)

test('the public folder: which ones have one, its form as the server checks it, and the old folders listed', async () => {
  const { publicFolderOf, publicFolderProblem, readEditions } = await import('./editions-core.mjs');
  assert.equal(publicFolderOf({ id: '2026', state: 'live' }), null, 'the live one at the site\'s top: none');
  assert.equal(publicFolderOf({ id: '2027', state: 'preparing' }), null, 'one being prepared: none');
  assert.equal(publicFolderOf({ id: '2025', state: 'past', archivePath: 'archive/2025' }), 'archive/2025');
  assert.equal(publicFolderOf({ id: '2027', state: 'live', folder: 'f27' }), 'f27');
  assert.equal(publicFolderOf({ id: '2027', state: 'past', archivePath: 'f27', folder: 'f27' }), 'f27');
  const past = { id: '2025', state: 'past', archivePath: '2025' };
  const own = { id: '2027', state: 'live', folder: 'f27' };
  assert.equal(publicFolderProblem('archive/2025', past), null, 'a past one at the root\'s way: two names');
  assert.equal(publicFolderProblem('archive/2025', own), publicFolderProblem('a/b', own), 'one in its own folder: one name only');
  assert.match(publicFolderProblem('archive/2025', own), /1 つ/);
  for (const bad of ['', 'Bad', 'media', 'blog/x', '_wge', 'a/b/c']) assert.notEqual(publicFolderProblem(bad, past), null, bad);
  for (const bad of ['', '-x', 'x-', 'xn--a', 'media', 'blog']) assert.notEqual(publicFolderProblem(bad, own), null, bad);
  const data = { wge: 1, ok: true, editions: [{ id: '2025', label: '2025', state: 'past', archivePath: 'y2025', folderRenamedFrom: ['2025', 'archive/2024', 'Bad/', 4] }, { id: '2026', label: '2026', state: 'live', folderRenamedFrom: [] }] };
  const [one, two] = readEditions(data);
  assert.deepEqual(one.folderRenamedFrom, ['2025', 'archive/2024'], 'those in the form of a folder');
  assert.equal('folderRenamedFrom' in two, false, 'none: not said, as before');
});

test('the rename with its public folder: what is sent, its look read, and what it says once done', async () => {
  const { changeLines, folderRedirectNote, readFolderLook, renameBody, renameChanges, renameDone, renameOutcome, renameProblemLines, renameRefusal } = await import('./editions-core.mjs');
  const e = { id: '2025', label: '2025 年度', state: 'past', archivePath: '2025', visibility: 'public' };
  const t = { label: '2025 年度', id: '2025', redirect: true, folder: 'y2025', folderRedirect: false, confirm: ' 2025 年度 ' };
  assert.equal(renameChanges(e, { ...t, folder: '2025' }), false, 'the folder it is in: no change');
  assert.equal(renameChanges(e, t), true);
  assert.equal(renameChanges({ id: '2026', label: '2026', state: 'live' }, { label: '2026', id: '2026', folder: 'x' }), false, 'one without a public folder: its field never changes anything');
  assert.deepEqual(renameBody(e, t, true), { folder: 'y2025', folderRedirect: false, dryRun: true }, 'its look: no name tag typed');
  assert.deepEqual(renameBody(e, t), { folder: 'y2025', folderRedirect: false, confirm: '2025 年度' }, 'the rename: the name tag typed');
  assert.deepEqual(renameBody(e, { label: 'x', id: '2024', redirect: false }), { label: 'x', id: '2024', redirect: false }, 'without the field: as stage A sent it');
  assert.deepEqual(changeLines([{ kind: 'site', from: 'https://fest.example/2025/', to: 'https://fest.example/y2025/' }]), ['公開サイト: https://fest.example/2025/ → https://fest.example/y2025/']);
  const look = readFolderLook({ from: '2025', to: 'y2025', same: false, private: false, redirect: true, ready: true, stubs: { count: 2, sample: [{ path: '2025/index.html', to: 'y2025/' }, { path: 3 }] }, moved: 1, top: false, notes: ['Search Console に送ったサイトマップは…', 4], left: ['hand.txt'] });
  assert.deepEqual(look.stubs, { count: 2, sample: [{ path: '2025/index.html', to: 'y2025/' }] });
  assert.deepEqual(look.notes, ['Search Console に送ったサイトマップは…']);
  assert.equal(look.moved, 1);
  assert.equal(readFolderLook(undefined), null);
  assert.deepEqual(renameProblemLines([{ reason: 'folder-taken', message: 'news/ はほかのエディションが使っています' }, { reason: 'x' }]), ['news/ はほかのエディションが使っています。']);
  assert.match(folderRedirectNote(true), /案内するページを置きます/);
  assert.match(folderRedirectNote(false, 'https://fest.example/2025/'), /古いアドレス（https:\/\/fest\.example\/2025\/…）はリンク切れになります。検索エンジンや外のサイトからのリンクも開けなくなります/);
  assert.equal(renameRefusal({ ok: false, reason: 'confirm-needed' }).field, 'confirm');
  assert.equal(renameRefusal({ ok: false, reason: 'folder-none', message: '「2026」はサイトのトップにあるため、公開フォルダがありません' }).field, 'folder');
  assert.match(renameRefusal({ ok: false, reason: 'edition-time-limit', message: '… --edition-rename 2025 --folder <フォルダ名> を実行してください' }).text, /--edition-rename 2025 --folder/);
  assert.match(renameRefusal({ ok: false, reason: 'not-ready' }).text, /事前チェック/);
  const list = (editions, switching = false) => ({ editions, switching });
  assert.equal(renameOutcome(list([{ ...e, archivePath: 'y2025' }]), t), 'done');
  assert.equal(renameOutcome(list([e]), t), 'not-done', 'its folder as it was: not done');
  assert.equal(renameDone(e, t), '「2025 年度」の公開フォルダ名を「2025」から「y2025」に変更しました。公開サイトの古いアドレスはリンク切れになります。');
  assert.equal(renameDone(e, { ...t, folderRedirect: true }), '「2025 年度」の公開フォルダ名を「2025」から「y2025」に変更しました。公開サイトの古いアドレスは、新しいアドレスへ案内します。');
  assert.equal(renameDone({ ...e, visibility: 'private' }, t), '「2025 年度」の公開フォルダ名を「2025」から「y2025」に変更しました。非公開のため、ファイルは移動していません。');
});

test('the next one\'s address name may be changed after on a server on its own: its note, and the refusals of making one', async () => {
  const { NEW_ID_NOTE, PROVISIONAL_NOTE } = await import('./editions-core.mjs');
  assert.match(NEW_ID_NOTE, /あとから「名前を変更」で変えられます/);
  assert.doesNotMatch(NEW_ID_NOTE, /変更できません/);
  assert.match(PROVISIONAL_NOTE, /作成したあとはこの行の「名前を変更」/);
  assert.match(refusal({ ok: false, reason: 'edition-folder', by: { id: '2026', label: '2027 年度' } }).text, /名前を変更したエディション「2027 年度」/);
  assert.match(refusal({ ok: false, reason: 'edition-folder' }).text, /以前この名前で作成したファイル/);
  assert.deepEqual(refusal({ ok: false, reason: 'edition-id-renamed', message: '「2025」は使っています' }), { field: 'id', text: '「2025」は使っています。' });
  assert.equal(refusal({ ok: false, reason: 'edition-changed', message: 'x' }).field, 'from', 'the one chosen to copy from, renamed meanwhile: said at its field');
  assert.match(refusal({ ok: false, reason: 'edition-changed' }).text, /何も作成していません/);
});

test('the list that could not be read: why, in words that say what to do', () => {
  assert.deepEqual(listRefusal({ ok: false, reason: 'not-found' }), { text: 'エディションはまだありません。最初のエディションはサーバー管理者が作成します。', tone: '' });
  assert.match(listRefusal({ ok: false, reason: 'no-answer' }).text, /接続できません/);
  // The server's own: one who may not manage the site opened the address.
  assert.match(listRefusal({ wge: 1, ok: false, reason: 'forbidden' }).text, /管理者だけ/);
  // A front's page or a firewall's (answerOf's own "forbidden"): not said to be who one is.
  assert.equal(listRefusal(answerOf(403, null)).text, 'エディションの一覧を読み込めませんでした。');
  assert.equal(listRefusal(undefined).tone, 'error');
});

test('opened signed out, the screen goes to sign in before it says anything (as the others do)', async () => {
  const { readFileSync } = await import('node:fs');
  const screen = readFileSync(new URL('editions.mjs', import.meta.url), 'utf8');
  const load = screen.slice(screen.indexOf('async function load()'));
  const login = load.indexOf('if (loginNeeded(ping)) await goToLogin();');
  assert.ok(login > 0 && login < load.indexOf('listRefusal(res)'), 'first the sign-in page, then the words');
  assert.ok(load.indexOf('if (enrollNeeded(ping)) await goToEnroll();') > login);
  // And signing in comes back here.
  const { nextPage } = await import('./session.mjs');
  assert.equal(nextPage(`#next=${encodeURIComponent('editions.html')}`), 'editions.html');
});

test('a weighty action looks the same on every screen, and its panel begins with what it reaches (wording.md §3.15)', async () => {
  const { readdirSync, readFileSync } = await import('node:fs');
  const read = (f) => readFileSync(new URL(f, import.meta.url), 'utf8');
  // In the pages' HTML: the look and the words that say what pressing it does go together.
  const buttons = readdirSync(new URL('.', import.meta.url)).filter((f) => f.endsWith('.html')).flatMap((f) => [...read(f).matchAll(/<button[^>]*class="major"[^>]*>/g)].map((m) => m[0]));
  assert.deepEqual(buttons.map((b) => /id="([^"]+)"/.exec(b)?.[1]).sort(), ['delete-all', 'top-open', 'undo-open', 'update-rollback']);
  // (The Japanese is in the page itself: applyWords fills the attributes in another language only.)
  for (const b of buttons) assert.match(b, / title="影響の大きい操作です。[^"]+" data-words-title="common\.major\.title"/, b);
  // The editions' panels: each of the weighty ones has the note.
  const screen = read('editions.mjs');
  for (const name of ['switchPanel', 'foldersPanel', 'removePanel', 'undoPanel', 'topPanel', 'visibilityPanel']) {
    const from = screen.indexOf(`function ${name}(`);
    assert.ok(from > 0, name);
    const next = screen.indexOf('\nfunction ', from + 1);
    assert.match(screen.slice(from, next === -1 ? undefined : next), /impactNote\(/, name);
  }
});
