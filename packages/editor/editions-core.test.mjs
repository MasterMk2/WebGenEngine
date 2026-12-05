import { test } from 'node:test';
import assert from 'node:assert/strict';
import { checkNew, createBody, editionIn, planLines, readEditions, readPlan, refusal, serverRoot, stateLine } from './editions-core.mjs';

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
  assert.match(refusal({ reason: 'network' }).text, /読み直して/);
  assert.equal(refusal({ reason: 'other', message: 'なにか' }).text, 'なにか');
});
