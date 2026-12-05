import { test } from 'node:test';
import assert from 'node:assert/strict';
import { BLOG_HREF, choiceFor, linkChoices, OTHER } from './link-core.mjs';

const site = {
  ok: true,
  pages: [
    { id: 'top', title: 'トップページ', path: 'index.html' },
    { id: 'part-header', title: '', path: undefined },
    { id: 'access', title: 'アクセス', path: 'access.html' },
    { id: 'en-index', title: 'Home', path: 'en/index.html', lang: 'en', of: 'top' },
    { id: 'en-access', title: 'Access', path: 'en/access.html', lang: 'en', of: 'access' },
    { id: 'part-footer-en', title: 'x', path: 'x.html' },
  ],
};

test("a site's pages are the choices of a link, each with its translations after it", () => {
  const choices = linkChoices(site, ['ja', 'en']);
  assert.deepEqual(choices.map((c) => [c.href, c.label]), [
    ['/', 'トップページ'],
    ['/en/', 'Home（英語）'],
    ['/access.html', 'アクセス'],
    ['/en/access.html', 'Access（英語）'],
  ]);
});

test('a site with a blog has its pages in sitePages, and the blog\'s contents after them', () => {
  const choices = linkChoices({ ok: true, pages: [{ id: '20261205-ab12', title: '記事', date: '2026-12-05' }], sitePages: [{ id: 'top', title: 'トップ', path: 'index.html' }] });
  assert.deepEqual(choices.map((c) => c.href), ['/', BLOG_HREF]);
  assert.equal(choices.at(-1).label, 'ブログ（記事の一覧）');
});

test('no list to choose from: no answer, a refusal, or a blog alone', () => {
  assert.equal(linkChoices(null), null);
  assert.equal(linkChoices({ ok: false, reason: 'network' }), null);
  assert.equal(linkChoices({ ok: true, pages: [{ id: '20261205-ab12', title: '記事', date: '2026-12-05' }] }), null);
});

test('pages of the same title are told apart by their address; a page without a title by its address', () => {
  const choices = linkChoices({ ok: true, pages: [{ id: 'a', title: '案内', path: 'a.html' }, { id: 'b', title: '案内', path: 'b.html' }, { id: 'c', title: ' ', path: 'c.html' }] });
  assert.deepEqual(choices.map((c) => c.label), ['案内（/a.html）', '案内（/b.html）', '/c.html']);
});

test('an address written is one of the choices, by its address or its file\'s name; else none', () => {
  const choices = linkChoices(site, ['ja', 'en']);
  assert.equal(choiceFor(choices, '/access.html').label, 'アクセス');
  assert.equal(choiceFor(choices, ' /en/ ').label, 'Home（英語）');
  assert.equal(choiceFor(choices, '/en/index.html').href, '/en/');
  assert.equal(choiceFor(choices, '/index.html').href, '/');
  for (const other of ['https://example.com/', '/access.html#map', 'mailto:a@example.com', '', null, '/nothing.html']) assert.equal(choiceFor(choices, other), null, String(other));
  assert.equal(choiceFor(null, '/'), null);
  assert.ok(!choices.some((c) => c.href === OTHER));
});
