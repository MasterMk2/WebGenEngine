import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { addressOf, addressShown, cleanPath, cleanTitle, dateLabel, embedLabel, embedSrcFrom, embedTitleFrom, fitWithin, foldersOf, FOOTER, HEADER, isPart, mayBeAdmin, nameOfPath, nameWidth, newPostId, NOT_FOUND, NOT_FOUND_PATH, notFoundTemplate, PAGE_ID, pageHref, pageIdFor, partTemplate, pathFromName, postsInLayout, postTemplate, readAddress, siteZone, titleHint, today, youtubeEmbedFrom } from './posts-core.mjs';

test('the title\'s hint says where it is shown: on a site\'s top page, not in the tab (rendering.md §5.2)', () => {
  const html = readFileSync(new URL('./index.html', import.meta.url), 'utf8');
  const asWritten = /<input id="page-title"[^>]* title="([^"]*)">/.exec(html)?.[1];
  // Any other page: as the page says it (its tab shows its title, the site's name after it).
  assert.equal(titleHint({ site: true, id: 'exh' }), asWritten);
  assert.equal(titleHint({ site: true, id: 'en-exh', of: 'exh' }), asWritten);
  // Without a site's name (no site, a blog's post), the top page's tab shows its title, as before.
  assert.equal(titleHint({ site: false, id: 'top' }), asWritten);
  // A site's top page and its translations: the tab shows the site's name; the title is the list's and sharing's.
  const top = 'タイトル（一覧と、SNS などで共有したときに表示されます。トップページのブラウザのタブには、サイト名が表示されます）';
  assert.equal(titleHint({ site: true, id: 'top' }), top);
  assert.equal(titleHint({ site: true, id: 'en-top', of: 'top' }), top);
});

test('the admins\' ways in are asked for only where the one signed in may be an admin', () => {
  // On its own, ping says who is signed in and what they may do: a writer's or an editor's list asks for none.
  assert.equal(mayBeAdmin({ name: 'w', role: 'writer', can: ['edit'] }), false);
  assert.equal(mayBeAdmin({ name: 'e', role: 'editor', can: ['edit', 'publish'] }), false);
  assert.equal(mayBeAdmin({ name: 'a', role: 'admin', can: ['edit', 'publish', 'admin'] }), true);
  // Behind a front, ping has no account (WebGenEngine does not know who is an admin): asked as before.
  assert.equal(mayBeAdmin(undefined), true);
  assert.equal(mayBeAdmin(null), true);
  assert.equal(mayBeAdmin({ name: 'x' }), true);
});

test('the inert preview (the site\'s header and footer) draws an embed and Html as frames, with no paths', async () => {
  const { createRenderer } = await import('../source/js/render.mjs');
  const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
  const sf = createSourceFormat(schema);
  const theme = JSON.parse(readFileSync(new URL('../source/theme.default.json', import.meta.url), 'utf8'));
  const r = createRenderer(schema, theme, '');
  const doc = sf.parse('<Stack>\n  <Embed src="/map/viewer.html" title="合成の地図" />\n  <Html><p>x</p></Html>\n  <Text>合成</Text>\n</Stack>\n');
  const inert = r.renderFragment(doc, '', { inert: true });
  assert.ok(!inert.includes('<iframe') && !inert.includes('data-wge-path'), inert);
  assert.match(inert, /<div class="wge-edit-raw wge-embed">合成の地図<\/div>/);
  assert.match(inert, /<div class="wge-edit-raw">Html<\/div>/);
  assert.ok(r.renderFragment(doc, '').includes('<iframe class="wge-embed" src="/map/viewer.html"'), 'published pages are unchanged');
});

test("a link to a page of the site is written from the site's root, without a last index.html", () => {
  assert.equal(pageHref('index.html'), '/');
  assert.equal(pageHref('en/index.html'), '/en/');
  assert.equal(pageHref('about.html'), '/about.html');
  assert.equal(pageHref('info/guide.html'), '/info/guide.html');
});

test("an embed's place is taken out of a pasted <iframe>, or kept as typed", () => {
  const pasted = '<iframe src="https://www.google.com/maps/embed?pb=!1m18&amp;z=2" width="600" height="450" style="border:0;" allowfullscreen="" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>';
  assert.equal(embedSrcFrom(pasted), 'https://www.google.com/maps/embed?pb=!1m18&z=2');
  assert.equal(embedSrcFrom("  <IFRAME title='x' SRC='/map/viewer.html?v=1'></IFRAME> "), '/map/viewer.html?v=1');
  assert.equal(embedSrcFrom(' /map/viewer.html '), '/map/viewer.html');
  assert.equal(embedSrcFrom('<iframe data-src="x"></iframe>'), '<iframe data-src="x"></iframe>');
});

test("a YouTube video's addresses become its embed without cookies, keeping only its id and start (rendering.md §7.17)", () => {
  const id = 'AbCdEfGhIj_';
  const embed = `https://www.youtube-nocookie.com/embed/${id}`;
  for (const [given, want] of [
    [`https://www.youtube.com/watch?v=${id}`, embed],
    [`https://www.youtube.com/watch?app=desktop&v=${id}&list=PLx&index=2`, embed],
    [`https://m.youtube.com/watch?v=${id}&t=90`, `${embed}?start=90`],
    [`https://music.youtube.com/watch?v=${id}`, embed],
    [`www.youtube.com/watch?v=${id}&t=1m30s`, `${embed}?start=90`],
    [`https://youtu.be/${id}?si=abc&t=1h2m3s`, `${embed}?start=3723`],
    [`youtu.be/${id}`, embed],
    [`https://www.youtube.com/shorts/${id}`, embed],
    [`https://youtube.com/shorts/${id}/?feature=share`, embed],
    [`https://www.youtube.com/live/${id}?t=5s`, `${embed}?start=5`],
    [`https://www.youtube.com/embed/${id}?si=abc&start=30`, `${embed}?start=30`],
    [`${embed}?start=30`, `${embed}?start=30`],
    [`HTTPS://WWW.YOUTUBE.COM/watch?v=${id}`, embed],
    [`https://www.youtube.com/watch?v=${id}#t=45`, `${embed}?start=45`],
    // A start it cannot read, of 0 or longer than the rule takes: the video starts at its beginning.
    [`https://youtu.be/${id}?t=abc`, embed],
    [`https://youtu.be/${id}?t=0`, embed],
    [`https://youtu.be/${id}?t=1000000`, embed],
  ]) assert.equal(youtubeEmbedFrom(given), want, given);
  // What is not one video on YouTube.
  for (const given of [
    'https://www.youtube.com/playlist?list=PLx', 'https://www.youtube.com/@channel', `https://www.youtube.com/watch?v=${id}x`,
    'https://www.youtube.com/watch?v=short', `https://www.youtube.com/watch/${id}`, `https://youtu.be/${id}/x`, `https://www.youtube.com/embed/${id}/x`,
    `https://www.youtube.com.evil.example/watch?v=${id}`, `https://evil.example/www.youtube.com/watch?v=${id}`, `https://www.youtube.com@evil.example/watch?v=${id}`,
    `https://user@www.youtube.com/watch?v=${id}`, `https://www.youtube.com:8443/watch?v=${id}`, `javascript:alert(1)//www.youtube.com/watch?v=${id}`,
    `ftp://www.youtube.com/watch?v=${id}`, `https://www.youtube.com/watch?v=${id.slice(0, 10)}%2F`, '', 'youtube', `/watch?v=${id}`,
  ]) assert.equal(youtubeEmbedFrom(given), null, given);
});

test("a pasted video becomes its embed in an Embed's place; an address of YouTube's that is not a video is null", () => {
  const pasted = '<iframe width="560" height="315" src="https://www.youtube.com/embed/AbCdEfGhIj_?si=x&amp;start=12" title="合成の動画 &quot;紹介&quot;" frameborder="0" allow="autoplay" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe>';
  assert.equal(embedSrcFrom(pasted), 'https://www.youtube-nocookie.com/embed/AbCdEfGhIj_?start=12');
  assert.equal(embedTitleFrom(pasted), '合成の動画 "紹介"');
  assert.equal(embedTitleFrom('https://youtu.be/AbCdEfGhIj_'), null);
  assert.equal(embedTitleFrom('<iframe title=" " src="/x"></iframe>'), null);
  assert.equal(embedSrcFrom(' https://youtu.be/AbCdEfGhIj_ '), 'https://www.youtube-nocookie.com/embed/AbCdEfGhIj_');
  assert.equal(embedSrcFrom('https://www.youtube.com/playlist?list=PLx'), null);
  assert.equal(embedSrcFrom('https://www.youtube.com.evil.example/watch?v=AbCdEfGhIj_'), 'https://www.youtube.com.evil.example/watch?v=AbCdEfGhIj_', 'not YouTube: left for the source format to refuse');
});

test("a video's frame in the editor names it, its id and where it starts; other embeds keep their title", () => {
  assert.equal(embedLabel({ src: 'https://www.youtube-nocookie.com/embed/AbCdEfGhIj_', title: '合成の動画' }), '動画（YouTube）：合成の動画（ID AbCdEfGhIj_）');
  assert.equal(embedLabel({ src: 'https://www.youtube-nocookie.com/embed/AbCdEfGhIj_?start=90', title: 't' }), '動画（YouTube）：t（ID AbCdEfGhIj_・1:30 から）');
  assert.equal(embedLabel({ src: 'https://www.youtube-nocookie.com/embed/AbCdEfGhIj_?start=3725', title: 't' }), '動画（YouTube）：t（ID AbCdEfGhIj_・1:02:05 から）');
  assert.equal(embedLabel({ src: 'https://www.google.com/maps/embed?pb=1', title: '地図' }), null);
  assert.equal(embedLabel({ src: '/map/viewer.html', title: '地図' }), null);
});

test('a new post ID is its date and four hex digits, and a valid page ID', () => {
  const id = newPostId('2026-11-23', new Uint8Array([0xa3, 0x0f]));
  assert.equal(id, '20261123-a30f');
  assert.match(id, PAGE_ID);
  assert.match(newPostId('2026-01-02'), /^20260102-[0-9a-f]{4}$/);
  assert.throws(() => newPostId('23/11/2026'));
});

test("today is the date in the site's time zone", () => {
  // 2026-11-23 16:00 UTC is already the 24th in Tokyo.
  assert.equal(today(new Date('2026-11-23T16:00:00Z')), '2026-11-24');
  assert.equal(today(new Date('2026-11-23T14:59:59Z')), '2026-11-23');
  // The site's zone as ping says it (site-settings.md §12): the same moment is still the 23rd in UTC.
  assert.equal(today(new Date('2026-11-23T16:00:00Z'), siteZone({ ok: true, timeZone: 'UTC' })), '2026-11-23');
  assert.equal(siteZone({ ok: true }), 'Asia/Tokyo', 'a server that does not say (a front\'s edition): Japan\'s');
  assert.equal(siteZone(null), 'Asia/Tokyo');
  assert.equal(today(new Date('2026-11-23T16:00:00Z'), 'Mars/Base'), '2026-11-24', 'a zone the browser does not know: Japan\'s, not an error');
  // The list's callers pass the site's zone (list-shared.mjs: a deleted page's date; posts.mjs: a new
  // post's date; operations.mjs: 「去年の表記を探す」; starter.mjs: the year).
  const listShared = readFileSync(new URL('./list-shared.mjs', import.meta.url), 'utf8');
  const posts = readFileSync(new URL('./posts.mjs', import.meta.url), 'utf8');
  const ops = readFileSync(new URL('./operations.mjs', import.meta.url), 'utf8');
  const starter = readFileSync(new URL('./starter.mjs', import.meta.url), 'utf8');
  assert.deepEqual([...listShared.matchAll(/\btoday\(([^)]*\))?[^)]*\)/g)].map((m) => m[0]), ['today(new Date(page.deletedAt), zone)']);
  assert.deepEqual([...posts.matchAll(/\btoday\(([^)]*\))?[^)]*\)/g)].map((m) => m[0]), ['today(new Date(), zone)', 'today(new Date(), zone)']);
  assert.match(ops, /today\(new Date\(\), siteZone\(ping\)\)/);
  assert.match(starter, /today\(new Date\(\), siteZone\(ping\)\)/);
});

test('a new post reads back as a page, its title as the heading', () => {
  const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
  const sf = createSourceFormat(schema);
  const source = postTemplate('合成の記事 <b> & "引用"');
  const doc = sf.parse(source);
  assert.ok(doc);
  assert.ok(source.includes('<Heading level="1">合成の記事 &lt;b&gt; &amp; &quot;引用&quot;</Heading>'));
  // As before, to the byte, when the heading is asked for (the default: pages, the top page).
  assert.equal(postTemplate('題', true), postTemplate('題'));
  assert.equal(postTemplate('題'), '<Section padding="lg" width="narrow">\n  <Stack gap="md">\n    <Heading level="1">題</Heading>\n    <Text>ここに本文を書きます。</Text>\n  </Stack>\n</Section>\n');
  // While the posts' layout is published: no heading of the title (its PostTitle writes it), canonical as written.
  const without = postTemplate('合成の記事', false);
  assert.equal(without, '<Section padding="lg" width="narrow">\n  <Stack gap="md">\n    <Text>ここに本文を書きます。</Text>\n  </Stack>\n</Section>\n');
  assert.equal(sf.serializeCanonical(sf.parse(without)), without);
  assert.ok(!without.includes('Heading'));
});

test('a new post is made without a heading of its title only while the posts\' layout is published', () => {
  assert.equal(postsInLayout({ layouts: [{ id: 'part-post', kind: 'post', published: true }] }), true);
  assert.equal(postsInLayout({ layouts: [{ id: 'part-post', kind: 'post', published: false }] }), false, 'a draft of it: not yet');
  assert.equal(postsInLayout({ layouts: [{ id: 'part-page', kind: 'page', published: true }, { id: 'part-posts', kind: 'posts', published: true }] }), false, 'the other kinds: not the posts\'');
  assert.equal(postsInLayout({ ok: true, pages: [] }), false, 'no layout listed (a site that never made one, a blog alone)');
  assert.equal(postsInLayout(null), false);
  assert.equal(postsInLayout({ layouts: [null, 'x', { kind: 'post', published: 'yes' }] }), false);
});

test('titles are one line of 1 to 120 characters', () => {
  assert.equal(cleanTitle('  合成の記事  '), '合成の記事');
  assert.equal(cleanTitle(''), null);
  assert.equal(cleanTitle('   '), null);
  assert.equal(cleanTitle('二\n行'), null);
  assert.equal(cleanTitle('長'.repeat(120)), '長'.repeat(120));
  assert.equal(cleanTitle('長'.repeat(121)), null);
});

test('a photo is drawn with its longer side at most the limit, never enlarged', () => {
  assert.deepEqual(fitWithin(4000, 3000, 1600), { width: 1600, height: 1200 });
  assert.deepEqual(fitWithin(3000, 4000, 1600), { width: 1200, height: 1600 });
  assert.deepEqual(fitWithin(800, 600, 1600), { width: 800, height: 600 });
});

test('dates are shown in Japanese', () => {
  assert.equal(dateLabel('2026-11-03'), '2026年11月3日');
  assert.equal(dateLabel(null), '');
});

test("a site's path is made the way the server keeps it, or refused", () => {
  assert.equal(cleanPath(' /Exhibitors '), 'exhibitors.html');
  assert.equal(cleanPath('en/'), 'en/index.html');
  assert.equal(cleanPath(''), 'index.html');
  assert.equal(cleanPath('en/timetable.html'), 'en/timetable.html');
  assert.equal(cleanPath('a/b/c/d.html'), 'a/b/c/d.html');
  for (const bad of ['a/b/c/d/e.html', 'media/x.html', 'blog/', '../x.html', 'a b.html', 'a_b.html', '出展.html', 'a//b.html']) assert.equal(cleanPath(bad), null, bad);
});

test("a page's address leaves off a last index.html", () => {
  assert.equal(addressOf('index.html'), '');
  assert.equal(addressOf('en/index.html'), 'en/');
  assert.equal(addressOf('exhibitors.html'), 'exhibitors.html');
  assert.equal(addressOf('myindex.html'), 'myindex.html');
});

test("a page's address is typed as a name: no .html, a folder chosen apart, written as the server keeps it", () => {
  assert.equal(nameOfPath('exhibitors.html'), 'exhibitors');
  assert.equal(nameOfPath('en/about.html'), 'en/about');
  assert.equal(nameOfPath('en/index.html'), 'en/');
  assert.equal(nameOfPath('index.html'), '');
  for (const path of ['exhibitors.html', 'en/about.html', 'en/index.html', 'index.html', 'a/b/c/d.html']) assert.equal(pathFromName('', nameOfPath(path)), path, path);
  assert.equal(pathFromName('', 'Access'), 'access.html');
  assert.equal(pathFromName('', 'ａｃｃｅｓｓ　ｍａｐ'), 'access-map.html');
  assert.equal(pathFromName('', 'access_map.html'), 'access-map.html');
  assert.equal(pathFromName('en/', 'about'), 'en/about.html');
  assert.equal(pathFromName('en/', ''), 'en/index.html');
  assert.equal(pathFromName('', '/guide/map'), 'guide/map.html');
  assert.equal(pathFromName('', 'アクセス'), null);
  assert.deepEqual(foldersOf(['index.html', 'en/index.html', 'en/about.html', 'guide/2026/map.html']), ['en/', 'guide/', 'guide/2026/']);
  assert.deepEqual(foldersOf(['index.html']), []);
});

test('what is wrong with an address being typed is said in words, before the server is asked', () => {
  const pages = [{ id: 'top', title: 'トップ', path: 'index.html' }, { id: 'access', title: 'アクセス', path: 'access.html' }];
  assert.deepEqual(readAddress('', 'sponsors', pages), { path: 'sponsors.html', problem: null });
  assert.match(readAddress('', 'Access', pages).problem, /「アクセス」が使っています/);
  assert.equal(readAddress('', 'access', pages, 'access').problem, null);
  assert.match(readAddress('', 'アクセス', pages).problem, /日本語/);
  assert.match(readAddress('', 'media/x', pages).problem, /「media」/);
  assert.match(readAddress('', 'a/b/c/d/e', pages).problem, /3 階層/);
  assert.match(readAddress('', 'x'.repeat(65), pages).problem, /64 文字/);
  assert.match(readAddress('', '-x', pages).problem, /英小文字/);
  assert.equal(readAddress('', '-x', pages).path, null);
});

test("a name's field is as wide as what is in it, wide letters as two", () => {
  assert.equal(nameWidth('access', '例: access'), 7);
  assert.equal(nameWidth('', '例: access'), 11);
  assert.equal(nameWidth('sponsors-and-partners'), 22);
  assert.equal(nameWidth('アクセス'), 9);
});

test("a page's address is shown under the site's address when it is known", () => {
  assert.equal(addressShown('access.html', 'https://fest.example'), 'https://fest.example/access.html');
  assert.equal(addressShown('en/index.html', 'https://preview.fest.example/2027/'), 'https://preview.fest.example/2027/en/');
  assert.equal(addressShown('access.html', null), '/access.html');
  assert.equal(addressShown('access.html', '../site/'), '/access.html');
});

test("a new page's id comes from its path and is never another's", () => {
  assert.equal(pageIdFor('index.html'), 'top');
  assert.equal(pageIdFor('en/index.html'), 'en-index');
  assert.equal(pageIdFor('exhibitors.html', new Set(['exhibitors', 'exhibitors-2'])), 'exhibitors-3');
  assert.equal(pageIdFor('part-header.html'), 'page-part-header');
  const long = pageIdFor(`${'a'.repeat(64)}/${'b'.repeat(64)}.html`);
  assert.match(long, PAGE_ID);
  assert.ok(!isPart(long) && isPart(HEADER) && isPart(FOOTER));
});

test("the header's and footer's first sources read back as pages", () => {
  const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
  const sf = createSourceFormat(schema);
  for (const id of [HEADER, FOOTER]) {
    const source = partTemplate(id, '合成の祭 <&>');
    assert.ok(sf.parse(source));
    assert.ok(source.includes('合成の祭 &lt;&amp;&gt;'));
  }
  assert.ok(partTemplate(HEADER, 'x').includes('<Link href="/">x</Link>'));
  // A blog's header links to where the blog is seen, or to nothing (blog.md §8).
  assert.ok(partTemplate(HEADER, 'x', 'https://fest.example/blog/').includes('<Link href="https://fest.example/blog/">x</Link>'));
  assert.ok(partTemplate(HEADER, 'x', null).includes('<Text size="lg">x</Text>'));
  // The header starts with a skip link, as the starter's does (rendering.md §7.22); the footer has none.
  assert.ok(partTemplate(HEADER, 'x').startsWith('<SkipLink>本文へ移動</SkipLink>\n<Section padding="sm">'));
  assert.ok(partTemplate(HEADER, 'x', null).startsWith('<SkipLink>本文へ移動</SkipLink>\n'));
  assert.ok(!partTemplate(FOOTER, 'x').includes('SkipLink'));
  // The one before it, for a header made then and never written in (starter-core.mjs untouchedSources).
  assert.equal(partTemplate(HEADER, 'x', '/', { skip: false }), partTemplate(HEADER, 'x').replace('<SkipLink>本文へ移動</SkipLink>\n', ''));
});

test('the page for addresses not found (site.md §11): its id is no page\'s, its first source reads back, with the way to the top', () => {
  const schema = JSON.parse(readFileSync(new URL('../source/schema.json', import.meta.url), 'utf8'));
  const sf = createSourceFormat(schema);
  const source = notFoundTemplate();
  assert.ok(sf.parse(source));
  assert.match(source, /お探しのページは見つかりませんでした/);
  assert.match(source, /<Button href="\/" variant="primary">トップページへ<\/Button>/);
  assert.ok(PAGE_ID.test(NOT_FOUND) && !isPart(NOT_FOUND));
  // No page made from a path takes its id, 404.html and part-404.html included.
  assert.equal(pageIdFor('404.html'), '404');
  assert.equal(pageIdFor('part-404.html'), 'page-part-404');
  assert.notEqual(pageIdFor(NOT_FOUND_PATH), NOT_FOUND);
  // A new page's address that is its own is said to be taken (posts.mjs gives it to readAddress).
  assert.match(readAddress('', '404', [{ id: NOT_FOUND, title: '見つからないときのページ', path: NOT_FOUND_PATH }]).problem, /見つからないときのページ/);
});

test('pages in two languages: parts, default paths and the list grouped by original (i18n.md §8)', async () => {
  const { isPart, LANG_NAMES, LANG_WORDS, pairPages, partLang, translationPath } = await import('./posts-core.mjs');
  // A language's own header and footer are parts only when the site has that language.
  assert.ok(!isPart('part-header-en') && isPart('part-header-en', ['en']) && isPart('part-footer-en', ['en']) && !isPart('part-header-fr', ['en']) && isPart('part-header', ['en']));
  assert.equal(partLang('part-header-en'), 'en');
  assert.equal(partLang('part-footer-ja'), 'ja');
  assert.equal(partLang('part-header'), null);
  assert.equal(partLang('part-menu-en'), null);
  assert.equal(translationPath('exhibitors.html', 'en'), 'en/exhibitors.html');
  assert.equal(translationPath('index.html', 'en'), 'en/index.html');
  assert.equal(translationPath('a/b/x.html', 'en'), 'en/a/b/x.html');
  // Three folders down plus the language's folder is four: not a path the server takes.
  assert.equal(translationPath('a/b/c/x.html', 'en'), null);
  assert.deepEqual([LANG_NAMES.en, LANG_WORDS.en, LANG_NAMES.ja, LANG_WORDS.ja], ['English', '英語', '日本語', '日本語']);
  const pages = [
    { id: 'top', lang: 'ja' },
    { id: 'en-exh', lang: 'en', of: 'exh' },
    { id: 'en-gone', lang: 'en', of: 'gone' },
    { id: 'exh', lang: 'ja' },
  ];
  const { rows, orphans } = pairPages(pages);
  assert.deepEqual(rows.map((r) => [r.page.id, Object.keys(r.translations)]), [['top', []], ['exh', ['en']]]);
  assert.equal(rows[1].translations.en.id, 'en-exh');
  assert.deepEqual(orphans.map((p) => p.id), ['en-gone']);
});

test('a deleted page is named as the list names it: a post or a page, and where it can be brought back', async () => {
  const { deletedWords } = await import('./posts-core.mjs');
  // A blog alone: as before.
  assert.equal(deletedWords({ site: false, blog: true }), 'この記事は削除されています。記事一覧の「ゴミ箱」から復元すると、また開いて保存できます。');
  assert.equal(deletedWords({ site: true, blog: false, id: 'about' }), 'このページは削除されています。ページ一覧の「ゴミ箱」から復元すると、また開いて保存できます。');
  assert.equal(deletedWords({ site: true, blog: false, id: 'about', types: true }), 'このページは削除されています。ページ一覧の「ゴミ箱」から復元すると、また開いて保存できます。');
  assert.equal(deletedWords({ site: true, blog: true, id: 'about' }), 'このページは削除されています。一覧の「ゴミ箱」から復元すると、また開いて保存できます。');
  assert.equal(deletedWords({ site: true, blog: true, id: '20261130-a1b2' }), 'この記事は削除されています。一覧の「ゴミ箱」から復元すると、また開いて保存できます。');
  assert.equal(deletedWords({ site: true, blog: true, id: 'news', post: true }), 'この記事は削除されています。一覧の「ゴミ箱」から復元すると、また開いて保存できます。');
  // A site without its blog has no posts, whatever the id.
  assert.match(deletedWords({ site: true, blog: false, id: '20261130-a1b2' }), /^このページは/);
});

test('published, but a file of the site not written (the folder full): said, with what to do', async () => {
  const { unsavedWords } = await import('./posts-core.mjs');
  assert.equal(unsavedWords(['about.html']), '公開しましたが、サーバーに書き込めなかったファイルがあります（about.html）。サイトでは前のファイルのままです。サーバーの空き容量を確認してから、もう一度公開してください。');
  assert.match(unsavedWords(['style.css', 'about.html', 'sitemap.xml']), /（style\.css ほか 2 件）/);
  assert.equal(unsavedWords([]), '');
  assert.equal(unsavedWords(undefined), '');
});

test('published or taken off on a server: the site may show the change only some minutes later (a cache in front), said after', async () => {
  const { shownLater } = await import('./posts-core.mjs');
  // The editor's words end without a full stop; the list's with one.
  assert.equal(shownLater('公開しました（10:00）'), '公開しました（10:00）。サイトの表示が変わるまで、数分かかることがあります');
  assert.equal(shownLater('「お知らせ」を非公開にしました。下書きとして一覧にあります。'), '「お知らせ」を非公開にしました。下書きとして一覧にあります。サイトの表示が変わるまで、数分かかることがあります。');
  // Not on the editor alone (nothing goes to a site), nor twice.
  assert.equal(shownLater('公開しました（10:00）', false), '公開しました（10:00）');
  assert.equal(shownLater(shownLater('公開しました')), shownLater('公開しました'));
  assert.equal(shownLater(''), '');
});

// ------------------------------------------------------------ parts made by modules of their own

// Read as a whole, so that without madeOr these tests fail and the others still run.
const postsCore = await import('./posts-core.mjs');

test('a part that throws as it is made is left out, and the list goes on being made (review.mjs, review.md §5)', () => {
  const made = [];
  const throwing = {
    entryReview: () => { throw new Error('no #entry-actions'); },
    reviewList: () => { throw new Error('no #posts'); },
  };
  // As posts.mjs makes them: the thing's form first, then the list's part, then the rest of the list.
  for (const ui of [throwing, null, { entryReview: () => ({ show() {} }), reviewList: () => ({ show() {} }) }]) {
    const inForm = postsCore.madeOr?.(() => ui?.entryReview({ call: null }));
    const inList = postsCore.madeOr?.(() => ui?.reviewList({ call: null }));
    made.push([inForm === null ? null : typeof inForm?.show, inList === null ? null : typeof inList?.show]);
  }
  assert.deepEqual(made, [[null, null], [null, null], ['function', 'function']]);
});

test('list screens make every part of the requests through madeOr, so one that throws never stops the list', () => {
  for (const [file, expected] of [
    ['./posts.mjs', ['reviewUi?.reviewList(']],
    ['./pages.mjs', ['reviewUi?.reviewList(']],
    ['./data.mjs', ['reviewUi?.entryReview(', 'reviewUi?.reviewList(']],
  ]) {
    const js = readFileSync(new URL(file, import.meta.url), 'utf8');
    const uses = js.match(/reviewUi\?\.\w+\(/g) ?? [];
    const guarded = js.match(/madeOr\(\(\) => reviewUi\?\.\w+\(/g) ?? [];
    assert.deepEqual(uses, expected, file);
    assert.equal(guarded.length, uses.length, file);
  }
});
