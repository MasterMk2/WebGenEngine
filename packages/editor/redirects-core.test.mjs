// node --test packages/editor/redirects-core.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { FILTERS, filterRows, originOf, shownLine, stateOf, summaryLines, targetOf } from './redirects-core.mjs';

// Rows in the server's shape (Api::redirectPlan, redirects.md §5), made up.
const row = (more) => ({ from: '/2024/05/hello/', to: '/blog/20240501-a1b2/', kind: 'page', id: '20240501-a1b2', title: '合成の記事', origin: 'import', run: 1, at: Date.UTC(2026, 11, 11, 3), state: 'active', line: true, page: true, ...more });

test('each state in words: sent on (by both, by a page only and why, by the server only and why), stopped and why', () => {
  assert.deepEqual(stateOf(row()), { label: '転送中', active: true, why: '' });
  assert.deepEqual(stateOf(row({ line: false, lineWhy: 'not-ascii', from: '/2024/05/会社/' })), { label: '転送中（案内ページ）', active: true, why: '日本語などを含むアドレスはサーバーの設定に書けないため、案内ページだけで転送します' });
  assert.match(stateOf(row({ line: false, lineWhy: 'too-many' })).why, /1,000 件まで/);
  assert.match(stateOf(row({ line: false, lineWhy: 'no-site-url' })).why, /サイトのアドレス/);
  // The site seen at an address of its own (standalone-editions.md §0.6): by its page alone, or, where it can have none, stopped and why.
  assert.deepEqual(stateOf(row({ line: false, lineWhy: 'site-away' }), 'away'), { label: '転送中（案内ページ）', active: true, why: 'このサイトはサイトのトップとは別のアドレスで公開しているため、案内ページだけで転送します' });
  const away = stateOf(row({ state: 'none', line: false, lineWhy: 'site-away', page: false, pageWhy: 'not-a-page', from: '/old' }), 'away');
  assert.equal(away.label, '停止中');
  assert.equal(away.active, false);
  assert.match(away.why, /案内ページを置けません.*そのアドレスのサーバーで設定してください/);
  assert.deepEqual(stateOf(row({ page: false, pageWhy: 'not-a-page', from: '/old.php' })), { label: '転送中（サーバーの設定）', active: true, why: 'このアドレスには案内ページを置けないため（.php などのファイル名）、サーバーの設定だけで転送します' });
  // Without the site's block, a line is not in effect: the page is what sends on, and one with a line only is stopped.
  assert.deepEqual(stateOf(row(), 'off'), { label: '転送中（案内ページ）', active: true, why: '' });
  assert.equal(stateOf(row({ page: false, pageWhy: 'not-a-page' }), 'none').active, false);
  assert.deepEqual(stateOf(row({ state: 'not-live', to: null, line: false, page: false })), { label: '停止中', active: false, why: '転送先「合成の記事」が公開されていません（公開すると転送します）' });
  assert.equal(stateOf(row({ state: 'not-live', to: null, title: null })).why, '転送先のページは削除されています');
  for (const [state, words] of [['page', 'WebGenEngine のページがあります'], ['occupied', 'WebGenEngine 以外で置かれたファイル'], ['reserved', 'WebGenEngine が使うアドレス'], ['file', 'WebGenEngine が作成したファイル'], ['editor', '編集画面'], ['same', '同じアドレス'], ['unknown', '転送できません']]) {
    const s = stateOf(row({ state, line: false, page: false }));
    assert.equal(s.label, '停止中');
    assert.ok(s.why.includes(words), `${state}: ${s.why}`);
  }
});

test('every state and every reason the server gives has words (Api.php)', () => {
  const api = readFileSync(new URL('../server/Api.php', import.meta.url), 'utf8');
  const plan = api.slice(api.indexOf('private function redirectPlan'), api.indexOf('private function redirectTargets'));
  const conflict = api.slice(api.indexOf('private function redirectConflict'), api.indexOf('public function syncRedirects'));
  // The states a row may have: those of redirectConflict, and "not-live" and "same" of the plan.
  const states = [...conflict.matchAll(/return '([a-z-]+)'/g)].map((m) => m[1]);
  assert.deepEqual([...new Set(states)], ['editor', 'reserved', 'page', 'file', 'occupied']);
  for (const s of [...new Set(states), 'not-live', 'same', 'edition']) {
    assert.ok(plan.includes(`'${s}'`) || states.includes(s), s);
    const why = stateOf(row({ state: s, line: false, page: false })).why;
    assert.ok(why !== '' && why !== '転送できません', `${s} has words of its own: ${why}`);
  }
  // Why one goes without a 301 line ("lineWhy") or without a page ("pageWhy").
  const line = plan.slice(plan.indexOf("$why['line'] = match"), plan.indexOf("if ($why['line'] === null)"));
  const page = plan.slice(plan.indexOf("$why['page'] = match"), plan.indexOf("if ($why['page'] === null)"));
  const reasons = (part) => [...part.matchAll(/=> '([a-z-]+)'/g)].map((m) => m[1]);
  assert.deepEqual(reasons(line), ['site-away', 'no-site-url', 'not-ascii', 'too-many']);
  assert.deepEqual(reasons(page), ['not-a-page', 'too-many']);
  for (const r of reasons(line)) assert.notEqual(stateOf(row({ line: false, lineWhy: r })).why, '', r);
  for (const r of reasons(page)) assert.notEqual(stateOf(row({ page: false, pageWhy: r })).why, '', r);
});

test('where it came from and where it goes', () => {
  const now = new Date(2026, 11, 20);
  assert.equal(originOf(row({ at: new Date(2026, 11, 11).getTime() }), now), 'WordPress からインポート・12月11日');
  assert.equal(originOf(row({ origin: 'moved', at: new Date(2025, 2, 3).getTime() }), now), 'ページのアドレスの変更・2025年3月3日');
  assert.equal(targetOf(row()), '合成の記事（/blog/20240501-a1b2/）');
  assert.equal(targetOf(row({ to: null })), '合成の記事（公開されていません）');
  assert.equal(targetOf(row({ to: null, title: null })), '（削除されたページ）');
});

test('the summary: how many, and how the server sends them on', () => {
  assert.deepEqual(summaryLines({ total: 0, active: 0, lines: 0, pages: 0 }, 'on'), []);
  assert.deepEqual(summaryLines({ total: 5, active: 3, lines: 2, pages: 3 }, 'on'), ['転送 5 件（転送中 3 件・停止中 2 件）', 'サーバーの設定で転送 2 件・案内ページで転送 3 件']);
  assert.deepEqual(summaryLines({ total: 3, active: 3, lines: 3, pages: 3 }, 'on'), ['転送 3 件（転送中 3 件）', 'サーバーの設定で転送 3 件・案内ページで転送 3 件']);
  assert.match(summaryLines({ total: 1, active: 1, lines: 1, pages: 1 }, 'off')[1], /すべて案内ページで転送します（設定名: siteHtaccess）/);
  assert.match(summaryLines({ total: 1, active: 1, lines: 1, pages: 1 }, 'none')[1], /今は案内ページで転送します.*（詳細: \.htaccess）/);
  // At an address of its own: no line counted, and why (standalone-editions.md §0.6).
  assert.deepEqual(summaryLines({ total: 2, active: 1, lines: 0, pages: 1 }, 'away'), ['転送 2 件（転送中 1 件・停止中 1 件）', 'このサイトはサイトのトップとは別のアドレスで公開しているため、サーバーの設定では転送せず、案内ページで転送します（設定名: editionUrl）。']);
  // Past a limit: said in the summary, not only in each row.
  assert.deepEqual(summaryLines({ total: 1205, active: 1205, lines: 1000, pages: 1205, linesOver: 205, pagesOver: 0 }, 'on').slice(2), ['サーバーの設定に書けるのは 1,000 件までのため、205 件は案内ページだけで転送します。']);
  assert.deepEqual(summaryLines({ total: 5003, active: 5003, lines: 1000, pages: 5000, linesOver: 4003, pagesOver: 3 }, 'on').slice(3), ['案内ページは 5,000 件までのため、3 件はサーバーの設定だけで転送します。']);
});

test('the filter: by state and by words in either address or the title', () => {
  const rows = [row(), row({ from: '/2024/05/会社/', line: false }), row({ from: '/about.html', state: 'page', to: '/about/', title: '会社案内' }), row({ from: '/x/', state: 'not-live', to: null, title: null })];
  assert.deepEqual(FILTERS.map((f) => f.value), ['all', 'active', 'stopped']);
  assert.equal(filterRows(rows).length, 4);
  assert.deepEqual(filterRows(rows, { state: 'active' }).map((r) => r.from), ['/2024/05/hello/', '/2024/05/会社/']);
  assert.deepEqual(filterRows(rows, { state: 'stopped' }).map((r) => r.from), ['/about.html', '/x/']);
  assert.deepEqual(filterRows(rows, { query: '会社' }).map((r) => r.from), ['/2024/05/会社/', '/about.html']);
  assert.deepEqual(filterRows(rows, { query: ' BLOG ' }).map((r) => r.from), ['/2024/05/hello/', '/2024/05/会社/']);
  assert.deepEqual(filterRows(rows, { state: 'stopped', query: 'zzz' }), []);
  assert.equal(shownLine(0, 0, false), '');
  assert.equal(shownLine(0, 4, true), '条件に一致する転送はありません。絞り込みを解除してください。');
  assert.equal(shownLine(2, 4, true), '4 件中 2 件を表示');
  assert.equal(shownLine(4, 4, false), '4 件');
});
