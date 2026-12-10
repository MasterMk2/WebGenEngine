// node --test packages/editor/layout-core.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { frameWords, layoutFor, layoutId, layoutImpactWords, layoutMenu, layoutOf, layoutRows, layoutSource, layoutStateWords, postTitleShown, titleAt } from './layout-core.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { createTemplates } from '../source/js/templates.mjs';
import { createRenderer } from '../source/js/render.mjs';

const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
const theme = JSON.parse(readFileSync(new URL('../source/theme.default.json', import.meta.url), 'utf8'));
const sf = createSourceFormat(schema);
const templates = createTemplates(schema);
const ping = (more = {}) => ({ wge: 1, ok: true, site: true, account: { name: 'a' }, ...more });

test('a layout\'s id, and its kind and language', () => {
  assert.equal(layoutId('post'), 'part-post');
  assert.equal(layoutId('page', 'en'), 'part-page-en');
  assert.deepEqual(layoutOf('part-front-en'), { kind: 'front', lang: 'en' });
  assert.deepEqual(layoutOf('part-posts'), { kind: 'posts', lang: null });
  for (const id of ['part-header', 'part-post-en', 'part-card', 'page', 'part-page-EN']) assert.equal(layoutOf(id), null, id);
});

test('the rows of the list: the blog\'s with a blog, each other language\'s page and top; none behind a front', () => {
  const listed = { layouts: [{ id: 'part-post', kind: 'post', published: true, source: '<Content />\n' }, { id: 'part-page', kind: 'page', published: false, source: null }] };
  const rows = layoutRows(ping({ blog: true, langs: ['ja', 'en'] }), listed, { en: '英語' });
  assert.deepEqual(rows.map((r) => [r.id, r.title, r.made, r.published]), [
    ['part-post', 'レイアウト（記事）', true, true],
    ['part-posts', 'レイアウト（記事一覧）', false, false],
    ['part-page', 'レイアウト（ページ）', true, false],
    ['part-front', 'レイアウト（トップ）', false, false],
    ['part-page-en', 'レイアウト（ページ・英語）', false, false],
    ['part-front-en', 'レイアウト（トップ・英語）', false, false],
  ]);
  assert.deepEqual(layoutRows(ping(), {}).map((r) => r.id), ['part-page', 'part-front']);
  assert.deepEqual(layoutRows({ wge: 1, ok: true, site: true }, {}), [], 'behind a front');
  assert.deepEqual(layoutRows({ wge: 1, ok: true, blog: true, account: {} }, {}), [], 'a blog alone');
  assert.match(layoutStateWords(rows[1]), /今の決まった見た目/);
  assert.match(layoutStateWords(rows[3]), /トップにもページのレイアウト/);
  assert.equal(layoutStateWords(rows[0]), '公開中');
});

test('which layout a page is drawn in (classic-theme-import.md §3.7.4)', () => {
  const live = new Set(['part-post', 'part-page', 'part-page-en']);
  assert.equal(layoutFor({ id: 'news-1', post: true }, live), 'part-post');
  assert.equal(layoutFor({ id: 'news-1', post: true, none: true }, live), null);
  assert.equal(layoutFor({ id: 'top', top: true }, live), 'part-page', 'the top in the page\'s layout without its own');
  assert.equal(layoutFor({ id: 'top', top: true }, new Set([...live, 'part-front'])), 'part-front');
  assert.equal(layoutFor({ id: 'about-en', lang: 'en' }, live), 'part-page-en');
  assert.equal(layoutFor({ id: 'about-fr', lang: 'fr' }, live), null, 'another language without its own: none');
  for (const id of ['part-404', 'part-header', 'part-card', 'data-x']) assert.equal(layoutFor({ id }, live), null, id);
});

test('a post\'s title in its words, as the server finds it (Api::titleAt)', () => {
  const doc = (s) => sf.toJSON(sf.parse(s));
  const wxr = doc('<!-- imported -->\n<Section width="narrow">\n  <Heading level="1">  お知らせ　の  題 </Heading>\n  <Text>本文</Text>\n</Section>\n');
  assert.deepEqual(titleAt(wxr), [1, 0]);
  assert.deepEqual(titleAt(wxr, 'お知らせ　の 題'), [1, 0], 'spaces as the server compares them');
  assert.equal(titleAt(wxr, '別の題'), null);
  assert.equal(titleAt(doc('<Text>a</Text>\n<Heading level="1">題</Heading>\n')), null, 'not first');
  assert.equal(titleAt(doc('<Grid columns="2">\n  <Heading level="1">題</Heading>\n</Grid>\n')), null, 'not in a grid');
  assert.deepEqual(postTitleShown(wxr, 'お知らせ の 題'), { words: 'お知らせ の 題', hidden: [1, 0] });
  assert.deepEqual(postTitleShown(wxr, '別の題'), { words: '', hidden: null }, 'another heading 1 stays, the title box is empty');
  assert.deepEqual(postTitleShown(doc('<Text>本文</Text>\n'), '題'), { words: '題', hidden: null });
});

test('the first source of each kind is a layout the server takes, and the menu offers what the kind may hold', () => {
  for (const kind of ['post', 'posts', 'page', 'front']) {
    const doc = sf.parse(layoutSource(kind, { blogTitle: 'お知らせ<&>' }));
    assert.equal(templates.templateProblem(doc, kind), null, kind);
    for (const item of layoutMenu(schema, kind)) {
      const probe = sf.parse(layoutSource(kind));
      sf.edit.insert(probe, [], 0, { type: item.name, props: item.props, children: schema.components.find((c) => c.name === item.name).kind === 'container' ? [] : undefined });
      const bad = templates.templateProblem(probe, kind);
      // A part that belongs once is offered (to put back one taken out), and refused as a second.
      assert.ok(bad === null || bad.code === 'template-twice' || bad.code === 'template-empty' || /twice|once|empty/.test(bad.code), `${kind} ${item.name}: ${JSON.stringify(bad)}`);
    }
  }
  assert.deepEqual(layoutMenu(schema, 'post').map((i) => i.label), ['本文', '記事のタイトル', '日付', '記事のカテゴリー・タグ（カテゴリー）', '記事のカテゴリー・タグ（タグ）', '前後の記事', '最近の記事', 'カテゴリー・タグの一覧（カテゴリー）', 'カテゴリー・タグの一覧（タグ）', 'サイドバー']);
  assert.deepEqual(layoutMenu(schema, 'posts').map((i) => i.name), ['ListTitle', 'PostList', 'RecentPosts', 'TermList', 'TermList', 'Aside']);
  // What the layout holds once is offered while it has none (taken out, put back), never a second.
  const post = sf.toJSON(sf.parse(layoutSource('post')));
  assert.deepEqual(layoutMenu(schema, 'post', post).map((i) => i.name), ['PostDate', 'PostTerms', 'PostTerms', 'PostPager', 'RecentPosts', 'TermList', 'TermList', 'Aside']);
  post.children.splice(1, 1);
  assert.equal(layoutMenu(schema, 'post', post)[0].name, 'Content');
  assert.match(frameWords('Content', {}, { kind: 'post' }), /記事の本文/);
  assert.equal(frameWords('PostTitle', {}, { title: '題' }), '題');
});

test('the post\'s layout looks as the fixed frame: the same marks in the same order (Blog::framePost)', () => {
  const r = createRenderer(schema, theme, '');
  const page = sf.parse('<Section width="narrow">\n  <Text>本文</Text>\n</Section>\n');
  const html = r.renderFragment(page, '', { template: sf.parse(layoutSource('post', { blogTitle: 'お知らせ' })), blogHref: '../' });
  // A post without a layout: ‹ the blog, its date, its categories, then its words (its title, the heading
  // 1 first in them), its tags, the posts next to it and ‹ the list (Blog::framePost without $title).
  const marks = ['wge-blog-link', 'wge-blog-post-date', 'wge-blog-post-terms', 'wge-blog-post-title', '本文', 'wge-blog-post-pager', '記事の一覧へ'];
  const at = marks.map((m) => html.indexOf(m));
  assert.ok(at.every((x) => x >= 0), html);
  assert.deepEqual([...at].sort((a, b) => a - b), at, `in the frame's order: ${JSON.stringify(at)}`);
  assert.ok(html.lastIndexOf('wge-blog-post-terms') > html.indexOf('本文'), 'the tags after the words');
});

test('the question before a layout is published, with the pages it changes', () => {
  const listed = {
    pages: [{ id: 'a', kind: 'post', published: true }, { id: 'b', kind: 'post', published: false }],
    sitePages: [{ id: 'top', path: 'index.html', published: true }, { id: 'x', path: 'x.html', published: true }, { id: 'nf', path: '404.html', published: true }, { id: 'e', path: 'en/x.html', lang: 'en', published: true }],
    layouts: [],
  };
  assert.match(layoutImpactWords({ kind: 'post', lang: null }, listed, 'ja'), /公開中の記事 1 件/);
  assert.match(layoutImpactWords({ kind: 'page', lang: null }, listed, 'ja'), /公開中のページ 2 件/);
  assert.match(layoutImpactWords({ kind: 'page', lang: null }, { ...listed, layouts: [{ id: 'part-front', published: true }] }, 'ja'), /公開中のページ 1 件/, 'the top in its own');
  assert.match(layoutImpactWords({ kind: 'page', lang: 'en' }, listed, 'ja'), /公開中のページ 1 件/);
  assert.match(layoutImpactWords({ kind: 'front', lang: null }, listed, 'ja'), /トップの見た目/);
  assert.match(layoutImpactWords({ kind: 'posts', lang: null }, listed, 'ja'), /記事一覧/);
  assert.equal(layoutImpactWords({ kind: 'post', lang: null }, { pages: [] }, 'ja'), null);
});

test('a page drawn in its layout in the editor: the page\'s own preview where the Content is, frames with sample words', () => {
  const r = createRenderer(schema, theme, '');
  const layout = sf.parse(layoutSource('post', { blogTitle: 'お知らせ' }));
  const html = r.renderFragment(layout, '', { inert: true, layoutLabel: (type, props) => frameWords(type, props, { kind: 'post', title: '題' }), contentHtml: '<div class="wge-layout-content" data-wge-path="">PAGE</div>' });
  assert.match(html, /<div class="wge-layout-content" data-wge-path="">PAGE<\/div>/);
  assert.match(html, />題<\/div>/, 'the post\'s title in its box');
  assert.match(html, /見本の日付/);
  assert.equal((html.match(/data-wge-path=/g) ?? []).length, 1, 'nothing of the layout has a path');
  // Without contentHtml (a layout open itself), its Content is a frame with its words.
  assert.match(r.renderFragment(layout, '', { annotate: true, layoutLabel: (type, props) => frameWords(type, props, { kind: 'post' }) }), /記事の本文が入ります/);
});
