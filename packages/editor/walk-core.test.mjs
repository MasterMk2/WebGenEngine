import { test } from 'node:test';
import assert from 'node:assert/strict';
import { editorHrefOf, pageForHref, sitePathOf } from './walk-core.mjs';

const site = {
  ok: true,
  pages: [{ id: 'news-1', title: 'お知らせ' }, { id: 'old', title: '' }],
  sitePages: [
    { id: 'top', title: 'トップ', path: 'index.html' },
    { id: 'access', title: 'アクセス', path: 'access.html' },
    { id: 'en-index', title: 'Top', path: 'en/index.html', lang: 'en', of: 'top' },
    { id: 'guide', title: ' ', path: 'guide/index.html' },
  ],
};

test('the path of an address in the site, or null somewhere else', () => {
  assert.equal(sitePathOf('/access.html'), 'access.html');
  assert.equal(sitePathOf('/access.html#map'), 'access.html');
  assert.equal(sitePathOf('/access.html?x=1'), 'access.html');
  assert.equal(sitePathOf('/'), '');
  assert.equal(sitePathOf('access.html', 'en/index.html'), 'en/access.html');
  assert.equal(sitePathOf('../access.html', 'en/index.html'), 'access.html');
  for (const href of ['', '#top', 'https://example.com/', 'mailto:a@example.com', 'tel:0', '//example.com/x', 'javascript:void(0)', null]) {
    assert.equal(sitePathOf(href), null, String(href));
  }
});

test('a link to one of the site pages is that page', () => {
  assert.deepEqual(pageForHref('/access.html', site), { id: 'access', title: 'アクセス', kind: 'page' });
  assert.deepEqual(pageForHref('/', site), { id: 'top', title: 'トップ', kind: 'page' });
  assert.deepEqual(pageForHref('/index.html', site), { id: 'top', title: 'トップ', kind: 'page' });
  assert.deepEqual(pageForHref('/en/', site), { id: 'en-index', title: 'Top', kind: 'page' });
  assert.deepEqual(pageForHref('/access.html#map', site), { id: 'access', title: 'アクセス', kind: 'page' });
  // No title: its address.
  assert.deepEqual(pageForHref('/guide/', site), { id: 'guide', title: '/guide/', kind: 'page' });
  // Relative to the page open.
  assert.deepEqual(pageForHref('index.html', site, { from: 'en/index.html' }), { id: 'en-index', title: 'Top', kind: 'page' });
});

test('a link to a post is that post', () => {
  assert.deepEqual(pageForHref('/blog/news-1/', site), { id: 'news-1', title: 'お知らせ', kind: 'post' });
  assert.deepEqual(pageForHref('/blog/news-1/index.html', site), { id: 'news-1', title: 'お知らせ', kind: 'post' });
  assert.deepEqual(pageForHref('/blog/old/', site), { id: 'old', title: '/blog/old/', kind: 'post' });
  assert.equal(pageForHref('/blog/', site), null);
  assert.equal(pageForHref('/blog/none/', site), null);
});

test('nothing to open: the page open, unknown addresses, files, no list', () => {
  assert.equal(pageForHref('/access.html', site, { current: 'access' }), null);
  assert.equal(pageForHref('/nothing.html', site), null);
  assert.equal(pageForHref('/media/a.pdf', site), null);
  assert.equal(pageForHref('https://example.com/access.html', site), null);
  assert.equal(pageForHref('/access.html', null), null);
  assert.equal(pageForHref('/access.html', { ok: false }), null);
});

test('a site alone has its pages in pages, and no posts', () => {
  const alone = { ok: true, pages: [{ id: 'top', title: 'Home', path: 'index.html' }, { id: 'about', title: 'About', path: 'about.html' }] };
  assert.deepEqual(pageForHref('/about.html', alone), { id: 'about', title: 'About', kind: 'page' });
  assert.equal(pageForHref('/blog/about/', alone), null);
});

test('the editor address of a page', () => {
  assert.equal(editorHrefOf('access'), 'index.html#p=access');
});
