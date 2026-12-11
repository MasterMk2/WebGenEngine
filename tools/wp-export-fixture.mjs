// Writes the synthetic export of the migration plugin (packages/source/fixtures/wp-export/, read by
// packages/editor/wp-export-core.test.mjs; docs/design/classic-theme-import.md §1.4.2): its measured
// pages, built here from the boxes below, and its manifest's list of files (each file's size and
// SHA-256 from what is in the folder). The other files (the WXR files, links.json, site/*.json,
// plugins/*.json) are written by hand; run this after changing one of them.
//
//   node tools/wp-export-fixture.mjs
//
// Everything here is made up: a shop at shop.example.com, its pages measured at 1280px and 375px.
// No real site's or theme's page was measured.

import { createHash } from 'node:crypto';
import { readFileSync, readdirSync, statSync, writeFileSync } from 'node:fs';
import { join, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { STYLE_DEFAULTS } from '../packages/editor/wp-export-core.mjs';

const dir = fileURLToPath(new URL('../packages/source/fixtures/wp-export/', import.meta.url));
const SITE = 'https://shop.example.com';
const INHERITED = ['textAlign', 'fontSize', 'fontWeight', 'fontFamily', 'lineHeight', 'color'];
const BLOCK = new Set(['body', 'div', 'header', 'footer', 'main', 'aside', 'nav', 'section', 'article', 'p', 'h1', 'h2', 'h3', 'ul', 'li', 'form']);

// A box: el(tag, { id, cls, attrs, rect: [x, y, w, h], s, text, texts: [[at, text]], marks: [[at, mark]], gap }, kids).
// gap: how many elements before it in its parent were not measured (hidden), so its key skips them.
const el = (tag, o = {}, kids = []) => ({ tag, o, kids });

function build(e, key, parentStyle) {
  const s = { display: e.o.s?.display ?? (BLOCK.has(e.tag) ? 'block' : 'inline') };
  for (const k of INHERITED) s[k] = parentStyle[k];
  Object.assign(s, e.o.s ?? {});
  const out = { key, tag: e.tag };
  if (e.o.id) out.id = e.o.id;
  if (e.o.cls) out.cls = e.o.cls;
  if (e.o.attrs) out.attrs = e.o.attrs;
  const [x, y, w, h] = e.o.rect;
  out.rect = { x, y, w, h };
  // As the measuring writes it: what most boxes share is left out, and a border's colour with it.
  const own = {};
  for (const [k, v] of Object.entries(s)) {
    if (STYLE_DEFAULTS[k] === v) continue;
    const width = k.endsWith('Color') && k.startsWith('border') ? s[k.replace('Color', 'Width')] ?? '0px' : null;
    if (width === '0px') continue;
    own[k] = v;
  }
  out.s = own;
  if (e.o.text) out.text = e.o.text;
  if (e.o.texts) out.texts = e.o.texts.map(([at, text]) => ({ at, text }));
  if (e.o.marks) out.marks = e.o.marks.map(([at, mark]) => ({ at, mark }));
  if (e.kids.length > 0) {
    let place = -1;
    out.kids = e.kids.map((k) => {
      place += 1 + (k.o.gap ?? 0);
      return build(k, `${key}/${place}`, s);
    });
  }
  return out;
}

const page = (kind, width, height, path, body) => ({
  version: 1, viewport: width, height, page: kind, url: `${SITE}${path}`,
  media: ['(max-width: 768px)', 'screen and (min-width: 769px)'],
  size: { w: width, h: body.o.rect[3] },
  body: build(body, '0', { textAlign: 'start', fontSize: '16px', fontWeight: '400', fontFamily: '"Noto Sans JP", sans-serif', lineHeight: '28.8px', color: 'rgb(51, 51, 51)' }),
});

// ------------------------------------------------------------ the parts every page shares

const wide = (w) => w === 1280;
const inner = (w) => (wide(w) ? [90, 1100] : [16, 343]);

function header(w) {
  const [x, iw] = inner(w);
  const h = wide(w) ? 96 : 72;
  const nav = wide(w)
    ? el('nav', { id: 'site-navigation', cls: 'main-navigation', rect: [x + 600, 26, 500, 44], s: { display: 'block' }, marks: [[0, 'menu primary'], [1, '/menu']] }, [
      // The toggle (index 0) is hidden at 1280px; the menu's container is index 1.
      el('div', { gap: 1, cls: 'menu-main-container', rect: [x + 600, 26, 500, 44] }, [
        el('ul', { id: 'primary-menu', cls: 'menu', rect: [x + 600, 26, 500, 44], s: { display: 'flex', justifyContent: 'flex-end', columnGap: '24px', paddingLeft: '0px' } }, [
          el('li', { cls: 'menu-item current-menu-item', rect: [x + 760, 34, 64, 28] }, [el('a', { attrs: { href: `${SITE}/`, 'aria-current': 'page' }, rect: [x + 760, 34, 64, 28], text: 'ホーム' })]),
          el('li', { cls: 'menu-item', rect: [x + 848, 34, 96, 28] }, [el('a', { attrs: { href: `${SITE}/company/` }, rect: [x + 848, 34, 96, 28], text: '会社概要' })]),
          el('li', { cls: 'menu-item', rect: [x + 968, 34, 64, 28] }, [el('a', { attrs: { href: `${SITE}/blog/` }, rect: [x + 968, 34, 64, 28], text: 'ブログ' })]),
          el('li', { cls: 'menu-item', rect: [x + 1036, 34, 64, 28] }, [el('a', { attrs: { href: `${SITE}/contact/` }, rect: [x + 1036, 34, 64, 28], text: '連絡先' })]),
        ]),
      ]),
    ])
    // At 375px the menu is folded: the toggle shows, the menu's container is hidden. The marks are
    // around the container (the plugin writes them around wp_nav_menu's output), so they stay, with
    // nothing between them.
    : el('nav', { id: 'site-navigation', cls: 'main-navigation', rect: [x + iw - 44, 14, 44, 44], marks: [[1, 'menu primary'], [1, '/menu']] }, [
      el('button', { cls: 'menu-toggle', attrs: { 'aria-controls': 'primary-menu', 'aria-expanded': 'false', type: 'button' }, rect: [x + iw - 44, 14, 44, 44], s: { display: 'inline-block', backgroundColor: 'rgb(192, 57, 43)', color: 'rgb(255, 255, 255)', borderRadius: '4px' }, text: 'メニュー' }),
    ]);
  return el('header', { id: 'masthead', cls: 'site-header', rect: [0, 0, w, h], s: { backgroundColor: 'rgb(255, 255, 255)', paddingTop: '13px', paddingBottom: '13px', borderBottomWidth: '1px', borderBottomColor: 'rgb(229, 229, 229)' } }, [
    el('div', { cls: 'site-branding', rect: [x, 13, wide(w) ? 360 : 260, h - 26], s: { display: 'flex', alignItems: 'center', columnGap: '12px' }, marks: [[0, 'logo'], [1, '/logo']] }, [
      el('a', { cls: 'custom-logo-link', attrs: { href: `${SITE}/` }, rect: [x, 13, 48, 48] }, [
        el('img', { cls: 'custom-logo', attrs: { src: `${SITE}/wp-content/uploads/2026/12/logo.png`, alt: '合成の商店' }, rect: [x, 13, 48, 48], s: { display: 'block' } }),
      ]),
      el('div', { rect: [x + 60, 13, 200, h - 26] }, [
        el('p', { cls: 'site-title', rect: [x + 60, 13, 200, 32], s: { fontSize: '24px', fontWeight: '700', lineHeight: '32px', marginTop: '0px', marginBottom: '0px' } }, [
          el('a', { attrs: { href: `${SITE}/`, }, rect: [x + 60, 13, 120, 32], text: '合成の商店' }),
        ]),
        el('p', { cls: 'site-description', rect: [x + 60, 45, 200, 22], s: { fontSize: '14px', lineHeight: '22px', color: 'rgb(119, 119, 119)', marginTop: '0px', marginBottom: '0px' }, text: '町の小さなお店です' }),
      ]),
    ]),
    nav,
  ]);
}

function footer(w, y) {
  const [x, iw] = inner(w);
  return el('footer', { id: 'colophon', cls: 'site-footer', rect: [0, y, w, 120], s: { backgroundColor: 'rgb(44, 62, 80)', color: 'rgb(236, 240, 241)', paddingTop: '48px', paddingBottom: '16px' } }, [
    el('nav', { cls: 'footer-navigation', attrs: { 'aria-label': 'フッターメニュー' }, rect: [x, y + 48, iw, 28], marks: [[0, 'menu footer'], [1, '/menu']] }, [
      el('ul', { id: 'footer-menu', cls: 'menu', rect: [x, y + 48, iw, 28], s: { display: 'flex', justifyContent: 'center', columnGap: '16px', paddingLeft: '0px' } }, [
        el('li', { cls: 'menu-item', rect: [x + iw / 2 - 90, y + 48, 120, 28] }, [el('a', { attrs: { href: `${SITE}/privacy-policy/` }, rect: [x + iw / 2 - 90, y + 48, 120, 28], text: 'プライバシーポリシー' })]),
      ]),
    ]),
    // "© 2026 <a>合成の商店</a>. All rights reserved.": the words around the link in their places (texts).
    el('div', { cls: 'site-info', rect: [x, y + 88, iw, 20], s: { fontSize: '12px', lineHeight: '20px', textAlign: 'center' }, text: '© 2026 . All rights reserved.', texts: [[0, '© 2026 '], [1, '. All rights reserved.']] }, [
      el('a', { attrs: { href: `${SITE}/` }, rect: [x + iw / 2 - 90, y + 88, 60, 20], text: '合成の商店' }),
    ]),
  ]);
}

function sidebar(w, x, y) {
  return el('aside', { id: 'secondary', cls: 'widget-area', attrs: { 'aria-label': 'サイドバー' }, rect: [x, y, wide(w) ? 300 : 343, 320], marks: [[0, 'sidebar sidebar-1'], [0, 'widget text-2'], [1, '/widget'], [1, 'widget recent-posts-2'], [2, '/widget'], [2, '/sidebar']] }, [
    el('section', { id: 'text-2', cls: 'widget widget_text', rect: [x, y, wide(w) ? 300 : 343, 120], s: { backgroundColor: 'rgb(255, 255, 255)', paddingTop: '16px', paddingRight: '16px', paddingBottom: '16px', paddingLeft: '16px', borderRadius: '4px', marginBottom: '24px' } }, [
      el('h2', { cls: 'widget-title', rect: [x + 16, y + 16, 268, 28], s: { fontSize: '18px', fontWeight: '700', lineHeight: '28px', borderLeftWidth: '4px', borderLeftColor: 'rgb(192, 57, 43)', paddingLeft: '8px' }, text: 'お知らせ' }),
      el('div', { cls: 'textwidget', rect: [x + 16, y + 52, 268, 52] }, [el('p', { rect: [x + 16, y + 52, 268, 52], text: '年末年始は 12 月 29 日から休みます。' })]),
    ]),
    el('section', { id: 'recent-posts-2', cls: 'widget widget_recent_entries', rect: [x, y + 144, wide(w) ? 300 : 343, 176], s: { backgroundColor: 'rgb(255, 255, 255)', paddingTop: '16px', paddingRight: '16px', paddingBottom: '16px', paddingLeft: '16px', borderRadius: '4px' } }, [
      el('h2', { cls: 'widget-title', rect: [x + 16, y + 160, 268, 28], s: { fontSize: '18px', fontWeight: '700', lineHeight: '28px', borderLeftWidth: '4px', borderLeftColor: 'rgb(192, 57, 43)', paddingLeft: '8px' }, text: '最近の投稿' }),
      el('ul', { rect: [x + 16, y + 196, 268, 84], s: { paddingLeft: '0px' } }, [
        el('li', { rect: [x + 16, y + 196, 268, 28] }, [el('a', { attrs: { href: `${SITE}/2026/12/second/` }, rect: [x + 16, y + 196, 160, 28], text: '2 つ目の記事' })]),
        el('li', { rect: [x + 16, y + 224, 268, 28] }, [el('a', { attrs: { href: `${SITE}/2026/12/hello/` }, rect: [x + 16, y + 224, 160, 28], text: 'はじめての記事' })]),
      ]),
    ]),
  ]);
}

const skip = (w) => el('a', { cls: 'skip-link screen-reader-text', attrs: { href: '#primary' }, rect: [0, 0, 1, 1], s: { position: 'absolute' }, text: 'コンテンツへスキップ' });

// The page's body: the skip link, then div#page with the header, the columns and the footer.
function body(w, main, withSidebar, mainHeight) {
  const [x, iw] = inner(w);
  const top = wide(w) ? 96 : 72;
  const columns = wide(w) && withSidebar;
  const mainWidth = columns ? 760 : iw;
  const contentHeight = columns ? Math.max(mainHeight, 320) : mainHeight + (withSidebar ? 344 : 0);
  const kids = [main(x, top + 40, mainWidth)];
  if (withSidebar) kids.push(sidebar(w, columns ? x + 800 : x, columns ? top + 40 : top + 40 + mainHeight + 24));
  const y = top + 40 + contentHeight + 40;
  const total = y + 120;
  return el('body', { cls: 'home page-template-default', rect: [0, 0, w, total], s: { backgroundColor: 'rgb(250, 250, 250)' } }, [
    skip(w),
    el('div', { id: 'page', cls: 'site', rect: [0, 0, w, total] }, [
      header(w),
      el('div', { id: 'content', cls: 'site-content', rect: [x, top + 40, iw, contentHeight], s: columns ? { display: 'flex', columnGap: '40px', maxWidth: '1100px', marginLeft: '90px', marginRight: '90px' } : { paddingLeft: '16px', paddingRight: '16px' } }, kids),
      footer(w, y),
    ]),
  ]);
}

// ------------------------------------------------------------ the four pages

const front = (x, y, w) => el('main', { id: 'primary', cls: 'site-main', rect: [x, y, w, 420] }, [
  el('article', { id: 'post-5', cls: 'page type-page', rect: [x, y, w, 420] }, [
    el('div', { cls: 'entry-content', rect: [x, y, w, 420], marks: [[0, 'content'], [3, '/content']] }, [
      el('h2', { rect: [x, y, w, 40], s: { fontSize: '28px', fontWeight: '700', lineHeight: '40px', textAlign: 'center' }, text: 'ようこそ' }),
      el('p', { rect: [x, y + 56, w, 58], s: { textAlign: 'center' }, text: '合成の商店は、町の小さなお店です。季節の品をそろえています。' }),
      el('p', { rect: [x, y + 130, w, 48], s: { textAlign: 'center' } }, [
        el('a', { cls: 'button', attrs: { href: `${SITE}/contact/` }, rect: [x + w / 2 - 77, y + 130, 160, 48], s: { display: 'inline-block', backgroundColor: 'rgb(192, 57, 43)', color: 'rgb(255, 255, 255)', paddingTop: '10px', paddingRight: '24px', paddingBottom: '10px', paddingLeft: '24px', borderRadius: '4px' }, text: 'お問い合わせ' }),
      ]),
    ]),
  ]),
]);

const single = (x, y, w) => el('main', { id: 'primary', cls: 'site-main', rect: [x, y, w, 520] }, [
  el('article', { id: 'post-10', cls: 'post type-post', rect: [x, y, w, 520] }, [
    el('header', { cls: 'entry-header', rect: [x, y, w, 80] }, [
      el('h1', { cls: 'entry-title', rect: [x, y, w, 44], s: { fontSize: '30px', fontWeight: '700', lineHeight: '44px' }, text: 'はじめての記事' }),
      el('div', { cls: 'entry-meta', rect: [x, y + 52, w, 24], s: { fontSize: '14px', lineHeight: '24px', color: 'rgb(119, 119, 119)' } }, [
        el('time', { cls: 'entry-date published', rect: [x, y + 52, 100, 24], text: '2026年12月1日' }),
        el('a', { attrs: { href: `${SITE}/category/news/` }, rect: [x + 112, y + 52, 64, 24], text: 'お知らせ' }),
      ]),
    ]),
    el('div', { cls: 'entry-content', rect: [x, y + 104, w, 300], marks: [[0, 'content'], [3, '/content']] }, [
      el('p', { rect: [x, y + 104, w, 58], text: '店を開いて 10 年になりました。これからもよろしくお願いします。' }),
      el('h2', { rect: [x, y + 186, w, 48], s: { fontSize: '22px', fontWeight: '700', lineHeight: '32px', backgroundColor: 'rgb(250, 235, 233)', paddingTop: '8px', paddingBottom: '8px', paddingLeft: '12px', borderLeftWidth: '4px', borderLeftColor: 'rgb(192, 57, 43)' }, text: '季節の品' }),
      el('p', { rect: [x, y + 250, w, 58], text: '冬は温かい飲み物をそろえています。' }),
    ]),
    el('nav', { cls: 'navigation post-navigation', attrs: { 'aria-label': '投稿' }, rect: [x, y + 440, w, 40] }, [
      el('a', { attrs: { href: `${SITE}/2026/12/second/` }, rect: [x + w - 160, y + 440, 160, 40], text: '2 つ目の記事 →' }),
    ]),
  ]),
]);

const pageMain = (x, y, w) => el('main', { id: 'primary', cls: 'site-main', rect: [x, y, w, 300] }, [
  el('article', { id: 'post-2', cls: 'page type-page', rect: [x, y, w, 300] }, [
    el('h1', { cls: 'entry-title', rect: [x, y, w, 44], s: { fontSize: '30px', fontWeight: '700', lineHeight: '44px' }, text: '会社概要' }),
    el('div', { cls: 'entry-content', rect: [x, y + 68, w, 200], marks: [[0, 'content'], [1, '/content']] }, [
      el('p', { rect: [x, y + 68, w, 58], text: '合成の商店は 2016 年に開いた、町の小さなお店です。' }),
    ]),
  ]),
]);

const list = (x, y, w) => {
  const card = (i, id, title, path) => el('article', { id: `post-${id}`, cls: 'post type-post', rect: [x + i * 252, y + 60, 236, 300], s: { backgroundColor: 'rgb(255, 255, 255)', borderRadius: '4px', boxShadow: 'rgba(0, 0, 0, 0.08) 0px 1px 3px 0px' } }, [
    el('a', { cls: 'post-thumbnail', attrs: { href: `${SITE}${path}` }, rect: [x + i * 252, y + 60, 236, 140] }, [
      el('img', { attrs: { src: `${SITE}/wp-content/uploads/2026/12/photo-${id}.jpg`, alt: '' }, rect: [x + i * 252, y + 60, 236, 140], s: { display: 'block' } }),
    ]),
    el('h2', { cls: 'entry-title', rect: [x + i * 252 + 16, y + 216, 204, 28], s: { fontSize: '18px', fontWeight: '700', lineHeight: '28px' } }, [
      el('a', { attrs: { href: `${SITE}${path}` }, rect: [x + i * 252 + 16, y + 216, 160, 28], text: title }),
    ]),
    el('div', { cls: 'entry-summary', rect: [x + i * 252 + 16, y + 252, 204, 48], marks: [[0, 'excerpt'], [1, '/excerpt']] }, [
      el('p', { rect: [x + i * 252 + 16, y + 252, 204, 48], s: { fontSize: '14px', lineHeight: '24px' }, text: `${title}の抜粋です。` }),
    ]),
  ]);
  return el('main', { id: 'primary', cls: 'site-main', rect: [x, y, w, 360] }, [
    el('header', { cls: 'page-header', rect: [x, y, w, 44] }, [el('h1', { cls: 'page-title', rect: [x, y, w, 44], s: { fontSize: '30px', fontWeight: '700', lineHeight: '44px' }, text: 'カテゴリー: お知らせ' })]),
    el('div', { cls: 'posts', rect: [x, y + 60, w, 300], s: { display: 'grid', gridTemplateColumns: '236px 236px 236px', columnGap: '16px', rowGap: '16px' } }, [
      card(0, 21, '3 つ目の記事', '/2026/12/third/'),
      card(1, 20, '2 つ目の記事', '/2026/12/second/'),
      card(2, 10, 'はじめての記事', '/2026/12/hello/'),
    ]),
  ]);
};

const pages = {
  'front-1280': page('front', 1280, 800, '/', body(1280, front, true, 420)),
  'front-375': page('front', 375, 812, '/', body(375, front, true, 420)),
  'single-1280': page('single', 1280, 800, '/2026/12/hello/', body(1280, single, true, 520)),
  'single-375': page('single', 375, 812, '/2026/12/hello/', body(375, single, true, 520)),
  'page-1280': page('page', 1280, 800, '/company/', body(1280, pageMain, false, 300)),
  'list-1280': page('list', 1280, 800, '/category/news/', body(1280, list, true, 360)),
};
for (const [name, value] of Object.entries(pages)) writeFileSync(join(dir, 'pages', `${name}.json`), `${JSON.stringify(value)}\n`);

// ------------------------------------------------------------ the manifest's files

const ORDER = ['content', 'site', 'pages', 'plugins'];
const walk = (d) => readdirSync(d).flatMap((n) => (statSync(join(d, n)).isDirectory() ? walk(join(d, n)) : [join(d, n)]));
const paths = walk(dir)
  .map((p) => relative(dir, p).split(sep).join('/'))
  .filter((p) => p !== 'manifest.json' && p !== 'README.md')
  .sort((a, b) => ORDER.indexOf(a.split('/')[0]) - ORDER.indexOf(b.split('/')[0]) || (a < b ? -1 : a > b ? 1 : 0));
const manifestPath = join(dir, 'manifest.json');
const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));
manifest.files = paths.map((path) => {
  const bytes = readFileSync(join(dir, path));
  return { path, size: bytes.length, sha256: createHash('sha256').update(bytes).digest('hex') };
});
writeFileSync(manifestPath, `${JSON.stringify(manifest, null, 2)}\n`);
console.log(`wrote ${Object.keys(pages).length} pages and ${manifest.files.length} files in the manifest`);
