// Tests of a blog post's featured picture in the editor (docs/design/blog.md §15), without the DOM.

import test from 'node:test';
import assert from 'node:assert/strict';
import { featuredHint, featuredName, featuredRefusal, featuredSaved, featuredSrc } from './featured-core.mjs';

test('the name kept is an upload\'s picture only, of the address an Image block has', () => {
  assert.equal(featuredName('../media/0123456789abcdef.png'), '0123456789abcdef.png');
  assert.equal(featuredName('../media/0123456789abcdef.webp'), '0123456789abcdef.webp');
  for (const bad of ['../media/0123456789abcdef.pdf', '../media/0123456789ABCDEF.png', 'media/0123456789abcdef.png', '../../media/0123456789abcdef.png', 'https://x.example/0123456789abcdef.png',
    'sample/photo.svg', '../media/0123456789abcdef.png?x', '../media/0123456789abcdef.png\n', '', null, undefined, 3]) {
    assert.equal(featuredName(bad), null, String(bad));
  }
  assert.equal(featuredSrc('0123456789abcdef.jpg'), '../media/0123456789abcdef.jpg');
  for (const bad of ['', '../x.png', 'javascript:alert(1)', '0123456789abcdef.svg', null]) assert.equal(featuredSrc(bad), '', String(bad));
});

test('the words: what it is for, what is used without one, the save and its refusals', () => {
  assert.match(featuredHint(''), /^選択していないときは、本文の最初の画像を使います/);
  // Shared, a WebP is passed over for the site's picture (media.md §10.2 の 3): said.
  assert.match(featuredHint(''), /共有するときは、WebP でない画像を先に使い、無ければサイト設定の共有の画像を使います。$/);
  assert.match(featuredHint('0123456789abcdef.png'), /^記事の一覧・ブログの目次/);
  assert.equal(featuredSaved('0123456789abcdef.png', true), 'アイキャッチ画像を保存しました。公開中のページにも反映されています');
  assert.equal(featuredSaved('', false), 'アイキャッチ画像を削除しました');
  assert.match(featuredRefusal({ reason: 'forbidden', message: 'x' }), /公開できる人/);
  assert.match(featuredRefusal({ reason: 'invalid-featured' }), /この画像は使えません/);
  assert.equal(featuredRefusal({ reason: 'other', message: 'サーバーの言葉' }), 'サーバーの言葉');
  assert.match(featuredRefusal(null), /保存できませんでした/);
  // The screen's words (wording.md): no words it avoids.
  for (const words of [featuredHint(''), featuredHint('a'), featuredSaved('a', true), featuredSaved('', true), ...['invalid-featured', 'forbidden', 'invalid-title', 'network', 'x'].map((reason) => featuredRefusal({ reason }))]) {
    assert.doesNotMatch(words, /外す|足す|題名|書き直す|出ます|取り込/, words);
  }
});
