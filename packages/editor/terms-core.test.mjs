import { test } from 'node:test';
import assert from 'node:assert/strict';
import { addressShown, categoryNames, cleanDescription, cleanName, countLabel, filterChoices, filterKnown, filterPosts, parentChoices, splitTagNames, tagNamed, tagSuggestions, termProblem, withDescendants } from './terms-core.mjs';

// As GET /api/terms gives them: in tree order, with depth.
const categories = [
  { id: 1, name: 'お知らせ', parent: null, depth: 0, address: 'category/897af799/' },
  { id: 2, name: 'イベント', parent: 1, depth: 1, address: 'category/a1b2c3d4/' },
  { id: 4, name: '屋台', parent: 2, depth: 2, address: 'category/e5f6a7b8/' },
  { id: 3, name: 'News', parent: null, depth: 0, address: 'category/news/' },
];
const tags = [
  { id: 10, name: '夏祭り', posts: 1 },
  { id: 11, name: 'Summer Fest', posts: 5 },
  { id: 12, name: '夏休み', posts: 3 },
  { id: 13, name: '冬', posts: 0 },
];

test('a name is one line of 1 to 80 characters, its spaces at either end taken off', () => {
  assert.equal(cleanName('  お知らせ　'), 'お知らせ');
  assert.equal(cleanName('あ'.repeat(80)), 'あ'.repeat(80));
  for (const bad of ['', '   ', 'あ'.repeat(81), 'a\nb', 'a\tb', null, 3]) assert.equal(cleanName(bad), null, JSON.stringify(bad));
});

test('a description is one line of 300 characters at most; line ends become spaces', () => {
  assert.equal(cleanDescription(''), '');
  assert.equal(cleanDescription(' 祭の\nお知らせ '), '祭の お知らせ');
  assert.equal(cleanDescription('説'.repeat(300)), '説'.repeat(300));
  assert.equal(cleanDescription('説'.repeat(301)), null);
});

test('tag names typed together are split at commas, a # taken off, repeats left out', () => {
  assert.deepEqual(splitTagNames('夏祭り, #屋台、＃花火，夏祭り, ,SUMMER,summer'), ['夏祭り', '屋台', '花火', 'SUMMER']);
  assert.deepEqual(splitTagNames('   '), []);
  assert.deepEqual(splitTagNames(`${'あ'.repeat(81)},ok`), ['ok']);
});

test('a tag is found by its name in any case', () => {
  assert.equal(tagNamed(tags, 'summer fest')?.id, 11);
  assert.equal(tagNamed(tags, '秋'), undefined);
});

test('a category with those under it, however deep', () => {
  assert.deepEqual(withDescendants(categories, 1).sort(), [1, 2, 4]);
  assert.deepEqual(withDescendants(categories, 4), [4]);
});

test('the filter: all, each category indented under its parent, none', () => {
  const choices = filterChoices(categories);
  assert.deepEqual(choices.map((c) => c.value), ['', '1', '2', '4', '3', 'none']);
  assert.equal(choices[2].label, '　イベント');
  assert.equal(choices[3].label, '　　屋台');
});

test('filtering posts: a parent shows those under it too, as its page on the site does', () => {
  const posts = [
    { id: 'a', terms: { categories: [4], tags: [] } },
    { id: 'b', terms: { categories: [1], tags: [10] } },
    { id: 'c', terms: { categories: [3], tags: [] } },
    { id: 'd' },
  ];
  const ids = (list) => list.map((p) => p.id);
  assert.deepEqual(ids(filterPosts(posts, '', categories)), ['a', 'b', 'c', 'd']);
  assert.deepEqual(ids(filterPosts(posts, '1', categories)), ['a', 'b']);
  assert.deepEqual(ids(filterPosts(posts, '2', categories)), ['a']);
  assert.deepEqual(ids(filterPosts(posts, 'none', categories)), ['d']);
  assert.deepEqual(ids(filterPosts(posts, '99', categories)), ['a', 'b', 'c', 'd'], 'a category gone shows all');
  assert.equal(filterKnown('99', categories), false);
  assert.equal(filterKnown('3', categories) && filterKnown('none', categories) && filterKnown('', categories), true);
});

test('a post\'s categories by name, in the list\'s order', () => {
  assert.deepEqual(categoryNames({ terms: { categories: [3, 2], tags: [] } }, categories), ['イベント', 'News']);
  assert.deepEqual(categoryNames({}, categories), []);
});

test('a category\'s parent: none, or another that is not under it', () => {
  assert.deepEqual(parentChoices(categories, 2).map((c) => c.value), ['', '1', '3']);
  assert.deepEqual(parentChoices(categories).map((c) => c.value), ['', '1', '2', '4', '3']);
});

test('tags offered: those with what is typed (the start first), else the most used; never one the post has', () => {
  assert.deepEqual(tagSuggestions(tags, '夏', []).map((t) => t.id), [10, 12]);
  assert.deepEqual(tagSuggestions(tags, '#夏', [10]).map((t) => t.id), [12]);
  assert.deepEqual(tagSuggestions(tags, 'fest', []).map((t) => t.id), [11]);
  assert.deepEqual(tagSuggestions(tags, '', [11]).map((t) => t.id), [12, 10, 13]);
  assert.deepEqual(tagSuggestions(tags, '', [], 2).map((t) => t.id), [11, 12]);
});

test('counts, addresses and the words of a refusal', () => {
  assert.equal(countLabel({ posts: 3, published: 2 }), '記事 3 件（公開中 2 件）');
  assert.equal(countLabel({ posts: 0, published: 0 }), '記事なし');
  assert.equal(addressShown(categories[3], false), '/category/news/');
  assert.equal(addressShown(categories[3], true), '/blog/category/news/');
  for (const reason of ['invalid-name', 'name-taken', 'invalid-parent', 'invalid-description', 'too-many', 'not-found', 'invalid-terms', 'not-post']) assert.ok(termProblem(reason), reason);
  assert.equal(termProblem('other'), undefined);
});

test('a name taken is said in the words of its kind: a tag has no parent', () => {
  const tag = termProblem('name-taken', 'tag');
  assert.match(tag, /^その名前のタグはすでにあります/);
  assert.doesNotMatch(tag, /カテゴリー/);
  assert.match(tag, /大文字と小文字/);
  assert.match(termProblem('name-taken', 'category'), /同じ親カテゴリーの中で/);
  // A refusal whose kind the caller does not know says neither.
  assert.doesNotMatch(termProblem('name-taken'), /カテゴリー|タグ/);
  for (const kind of ['tag', 'category', undefined]) assert.match(termProblem('name-taken', kind), /。$/);
});
