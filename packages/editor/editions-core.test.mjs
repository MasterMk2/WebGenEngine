import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  answerOf, archivePathProblem, checkNew, createBody, createOutcome, editionAbout, editionIn, editionPageHref, fileRows, manageRefusal, pendingWords, planLines, postsToChoose, problemWords,
  readEditions, readList, readPlan, readPreview, readSettings, readUndoLook, refusal, removeOutcome, rootPathOf, sameSettings, serverRoot, settingsBody,
  settingsProblems, settingsRefusal, stateLine, switchBody, switchDetails, switchOutcome, timeText, undoDetails, undoOutcome,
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
  assert.equal(stateLine(list[1]), '準備中（検索には出ない下見の場所に出ます）');
  assert.equal(stateLine(list[0]), '公開中');
});

test('the name tag and the id are checked as the server checks them', () => {
  assert.deepEqual(checkNew('2027 年のサイト', '2027', ['2026']), { label: null, id: null });
  assert.match(checkNew('  ', '2027').label, /名札を入れて/);
  assert.match(checkNew('あ'.repeat(61), '2027').label, /60 文字/);
  assert.equal(checkNew('あ'.repeat(60), '2027').label, null);
  assert.match(checkNew('x', '').id, /入れてください/);
  assert.match(checkNew('x', '2027!').id, /英小文字/);
  assert.match(checkNew('x', '-2027').id, /英小文字/);
  assert.match(checkNew('x', 'A2027').id, /英小文字/);
  assert.match(checkNew('x', '2026', ['2026']).id, /もう使われて/);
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
  assert.equal(lines[0].text, '写すもの: ページ 16（対訳 8 を含む）・ヘッダーとフッター 4・企画の件 30・画像 23・見た目・書体。ページと件はどれも下書きになります。');
  assert.equal(lines[1].text, 'ブログの記事 3 件は写しません（ブログは年をまたいで 1 本です）。');
  assert.equal(lines[2].text, 'プラグイン「折りたたみメニュー」は、作ったあと新しい年のサイトで有効にし直してください。');
  assert.match(lines[5].text, /^写さないページや件を指すリンクが 2 個あります（例: \/access\.html）。/);
  const nothing = planLines({ ...plan, pages: 0, translations: 0, parts: 0, entries: [], posts: 0, media: 0, mediaMissing: 0, look: [], design: false, plugins: [], skipped: [], links: { count: 0, sample: [] } });
  assert.deepEqual(nothing, [{ kind: 'took', text: '写すものはありません。' }]);
});

test('a refusal in the screen\'s words, by the field it is about', () => {
  assert.deepEqual(refusal({ reason: 'edition-exists' }), { field: 'id', text: 'この名前はもう使われています。' });
  assert.equal(refusal({ reason: 'edition-label' }).field, 'label');
  assert.deepEqual(refusal({ reason: 'edition-copy', key: 'copy.entries', message: '件を写すときは…' }), { field: 'entries', text: '件を写すときは…' });
  assert.equal(refusal({ reason: 'edition-copy', key: 'site', message: 'm' }).field, null);
  assert.equal(refusal({ reason: 'copy-source' }).field, 'from');
  assert.match(refusal({ reason: 'busy' }).text, /入れ替え/);
  assert.match(refusal({ reason: 'no-answer' }).text, /読み直して/);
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
  assert.match(manageRefusal({ reason: 'settings-changed' }), /読み直す/);
  assert.match(manageRefusal({ reason: 'storage', message: 'cannot write site.json' }), /運営者.*（cannot write site\.json）$/);
  assert.match(manageRefusal({ reason: 'retire-path', path: 'blog', message: 'blog/ は写せません' }), /^「blog」は根から外せません。blog\/ は写せません$/);
  assert.equal(manageRefusal({ reason: 'mystery', message: 'サーバーの言葉' }), 'サーバーの言葉');
  assert.equal(manageRefusal({ reason: 'mystery' }, '代わり'), '代わり');
  assert.match(manageRefusal({ reason: 'switch-changed' }), /運営者/);
  assert.match(manageRefusal({ reason: 'backup-failed' }), /何も変えていません/);
});

const SETTINGS = { name: '合成の祭 2027', nameEn: 'Synthetic fest', nameJa: '', langs: 'ja,en', icon: '', image: '/img/ogp.png', pageType: '', blogTitle: '合成のブログ' };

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
  assert.match(settingsProblems({ ...SETTINGS, icon: 'javascript:alert(1)' }, SETTINGS).icon, /サイトの根からの道/);
  assert.match(settingsProblems({ ...SETTINGS, icon: '//evil.example/x.png' }, SETTINGS).icon, /サイトの根からの道/);
  assert.equal(settingsProblems({ ...SETTINGS, icon: 'https://fest.example/icon.png', image: '/img/a.png?v=2' }, SETTINGS).icon, undefined);
  assert.match(settingsProblems({ ...SETTINGS, image: `/${'a'.repeat(2000)}` }, SETTINGS).image, /サイトの根からの道/);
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
  assert.deepEqual(settingsRefusal({ reason: 'site-settings', key: 'icon', message: "settings.icon, settings.image: the site's icon must be…" }), { field: 'icon', text: 'サイトの根からの道（/img/icon.png の形）か、http:// か https:// で始まるアドレスにしてください。' });
  assert.deepEqual(settingsRefusal({ reason: 'site-settings', key: 'blogTitle', message: 'ブログの名前を付けられるのは、道の無いページが無いときだけです' }), { field: 'blogTitle', text: 'ブログの名前を付けられるのは、道の無いページが無いときだけです' }, 'its own words where it says them in Japanese');
  assert.equal(settingsRefusal({ reason: 'site-settings', key: 'colour', message: 'settings.colour は知らない項目です' }).field, null);
  assert.equal(settingsRefusal({ reason: 'settings-changed' }).field, null);
  assert.match(settingsRefusal({ reason: 'settings-changed' }).text, /読み直す/);
});

test('the folder the live site is kept in, and a path typed', () => {
  assert.equal(archivePathProblem('2026'), null);
  assert.equal(archivePathProblem('archive/2026'), null);
  assert.match(archivePathProblem(''), /入れて/);
  for (const bad of ['2026/', 'a/b/c', 'A2026', '-x', 'media', 'blog/2026', '_wge', '2026 ']) assert.match(archivePathProblem(bad), /英小文字/, bad);
  assert.match(archivePathProblem('2025/x', ['2025']), /ほかの過去のサイト/);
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
  assert.match(problemWords({ reason: 'post-decision', id: 'a' }), /「a」が「残す」と「消す」の両方/);
  assert.match(problemWords({ reason: 'path-occupied', path: 'access.html' }), /「access\.html」/);
  assert.match(problemWords({ reason: 'blog-needed' }), /ブログの名前/);
  assert.match(problemWords({ reason: 'archive-taken', message: '2026/ はサイトの中にもうあります' }), /（2026\/ はサイトの中にもうあります）$/);
  assert.match(problemWords({ reason: 'copy-path', path: 'x', message: 'サイトの根にありません' }), /^「x」は過去のフォルダへ写せません。サイトの根にありません$/);
  assert.equal(problemWords({ reason: 'new-one', message: 'サーバーの言葉' }), 'サーバーの言葉');
  for (const reason of ['not-preparing', 'archive-path', 'path-reserved', 'post-unknown', 'post-conflict', 'retired-missing', 'edition-unserved', 'not-a-site']) {
    assert.doesNotMatch(problemWords({ reason }), /problem|undefined|問題があります/, reason);
  }
});

test('what waits, and what a switch did', () => {
  assert.equal(pendingWords({ schedules: 1, requests: 0, unpublished: 0, changed: 2 }), '公開の予約 1 件・公開のあと書き換えた下書き 2 件');
  assert.equal(pendingWords({ schedules: 0, requests: 0, unpublished: 0, changed: 0 }), '');
  assert.equal(pendingWords(null), '');
  const lines = switchDetails({ moved: ['hello'], kept: ['p2'], dropped: [], copied: ['img/map.png'], retired: ['check.html'], stubs: { count: 3, sample: [] }, leftInPreview: [] });
  assert.equal(lines.length, 5);
  assert.match(lines[0], /記事 1 件/);
  assert.match(lines[3], /根から外したもの: check\.html/);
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
