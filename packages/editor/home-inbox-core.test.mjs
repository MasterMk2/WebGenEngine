import { test } from 'node:test';
import assert from 'node:assert/strict';
import { CHANGED_ROWS, hrefOf, inboxKindWord, inboxOf, INBOX_ROWS, titlesOf } from './home-inbox-core.mjs';

const listed = {
  ok: true,
  pages: [
    { id: 'news-1', title: 'お知らせ', kind: 'post', published: true, unpublishedChanges: true, savedAt: 30 },
    { id: 'news-2', title: '募集', kind: 'post', published: false, savedAt: 40 },
  ],
  sitePages: [
    { id: 'top', title: 'トップ', path: 'index.html', published: true, savedAt: 10 },
    { id: 'access', title: 'アクセス', path: 'access.html', published: true, unpublishedChanges: true, savedAt: 50 },
  ],
  entries: [{ id: 'data-shop-k1', title: 'ブログ喫茶' }],
};
const reviews = {
  ok: true,
  reviews: [
    { page: 'news-2', state: 'rejected', mine: true, reason: '日付を直して', at: 1, decidedAt: 5 },
    { page: 'top', state: 'rejected', mine: false, reason: 'x', at: 2, decidedAt: 6 },
    { page: 'data-shop-k1', state: 'open', mine: false, changed: false, at: 3 },
    { page: 'access', state: 'open', mine: true, at: 4 },
    { page: 'news-1', state: 'open', mine: false, changed: true, at: 2 },
    { page: '../x', state: 'open', mine: false, at: 1 },
  ],
};
const schedules = { ok: true, schedules: [{ id: 'top', at: 1, failed: 'source' }, { id: 'news-2', at: 2 }] };
const inquiries = { ok: true, unread: 3 };
const kinds = (r) => r.shown.map((x) => [x.kind, x.title, x.href]);

test('a writer: only their requests sent back, with the reason', () => {
  const r = inboxOf({ role: 'edit', listed, reviews, schedules, inquiries });
  assert.deepEqual(kinds(r), [['rejected', '募集', 'index.html#p=news-2']]);
  assert.equal(r.shown[0].sub, '差し戻されました：日付を直して');
  assert.equal(r.more, 0);
});

test('one who publishes: sent back, waiting (oldest first, not their own), failed schedules, inquiries, changes', () => {
  const r = inboxOf({ role: 'publish', listed, reviews, schedules, inquiries });
  assert.deepEqual(kinds(r), [
    ['rejected', '募集', 'index.html#p=news-2'],
    ['review', 'お知らせ', 'index.html#p=news-1'],
    ['review', 'ブログ喫茶', 'posts.html#e=data-shop-k1'],
    ['schedule', 'トップ', 'index.html#p=top'],
    ['inquiry', '未読の問い合わせ 3 件', 'inquiries.html'],
    ['changed', 'アクセス', 'index.html#p=access'],
    ['changed', 'お知らせ', 'index.html#p=news-1'],
  ]);
  assert.equal(r.shown[1].sub, '公開の依頼が届いています（依頼後に変更あり）');
  assert.deepEqual(kinds(inboxOf({ role: 'admin', listed, reviews, schedules, inquiries })), kinds(r), 'an admin the same');
});

test('nothing waiting, nothing read, and answers that are not ones', () => {
  assert.deepEqual(inboxOf({ role: 'admin' }), { shown: [], more: 0 });
  assert.deepEqual(inboxOf({ role: 'admin', listed: { ok: true, pages: [{ id: 'a', title: 'A', published: true }] }, reviews: { ok: true, reviews: [] }, schedules: { ok: true, schedules: [] }, inquiries: { ok: true, unread: 0 } }), { shown: [], more: 0 });
  assert.deepEqual(inboxOf({ role: 'admin', reviews: { reviews: 'x' }, schedules: { schedules: null }, inquiries: { ok: false, unread: 3 } }), { shown: [], more: 0 });
  // A request for a page the list does not have (deleted since, or not read): its title is unknown.
  assert.equal(inboxOf({ role: 'admin', reviews }).shown[0].title, '（無題）');
});

test('many changed pages are counted; the box shows up to its rows and counts the rest', () => {
  const many = { ok: true, pages: Array.from({ length: CHANGED_ROWS + 3 }, (_, i) => ({ id: `p${i}`, title: `P${i}`, published: true, unpublishedChanges: true, savedAt: i })) };
  const r = inboxOf({ role: 'publish', listed: many });
  assert.equal(r.shown.filter((x) => x.kind === 'changed').length, CHANGED_ROWS);
  assert.equal(r.shown[0].title, `P${CHANGED_ROWS + 2}`, 'saved last first');
  assert.deepEqual(r.shown.at(-1), { kind: 'changed-more', title: 'ほかにも未公開の変更があるページ 3 件', sub: '', href: 'posts.html' });
  const flood = { ok: true, reviews: Array.from({ length: INBOX_ROWS + 4 }, (_, i) => ({ page: `q${i}`, state: 'open', mine: false, at: i })) };
  const f = inboxOf({ role: 'publish', reviews: flood });
  assert.equal(f.shown.length, INBOX_ROWS);
  assert.equal(f.more, 4);
});

test('where each opens, the titles, and the word of each kind', () => {
  assert.equal(hrefOf('top'), 'index.html#p=top');
  assert.equal(hrefOf('data-shop-k1'), 'posts.html#e=data-shop-k1');
  assert.deepEqual([...titlesOf(listed).keys()], ['news-1', 'news-2', 'top', 'access', 'data-shop-k1']);
  assert.deepEqual(['rejected', 'review', 'schedule', 'inquiry', 'changed', 'changed-more', 'x'].map(inboxKindWord), ['差し戻し', '確認待ち', '予約', '問い合わせ', '未公開の変更', '未公開の変更', '']);
});
