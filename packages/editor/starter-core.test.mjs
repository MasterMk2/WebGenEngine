import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { createRenderer } from '../source/js/render.mjs';
import { almostEmpty, footerSource, formsCanSend, headerSource, KINDS, kindWords, linksOf, MAKE_ORDER, navItems, pageSource, pagesOf, planStarter, startable, untouchedSources } from './starter-core.mjs';
import { FORM_TEMPLATES } from './forms-core.mjs';
import { PLACEHOLDER_IMAGE, placeholdersIn } from './patterns.mjs';
import { FOOTER, HEADER, pageHref, partTemplate, postTemplate } from './posts-core.mjs';

const read = (p) => readFileSync(new URL(p, import.meta.url), 'utf8');
const schema = JSON.parse(read('../source/schema.json'));
const sf = createSourceFormat(schema);
const renderer = createRenderer(schema, JSON.parse(read('../source/theme.default.json')), read('../source/render/base.css'));
const components = new Map(schema.components.map((c) => [c.name, c]));

function blocks(node, parentType = 'document', out = []) {
  for (const c of node.children ?? []) {
    if (!components.has(c.type)) continue;
    out.push({ node: c, parentType });
    blocks(c, c.type, out);
  }
  return out;
}
const of = (doc, type) => blocks(doc).filter(({ node }) => node.type === type).map(({ node }) => node);
const placedRight = (doc) => blocks(doc).filter(({ node }) => !['inline', 'inline-void'].includes(components.get(node.type).kind)).every(({ node, parentType }) => {
  const parent = components.get(parentType);
  const own = components.get(node.type);
  return (!parent?.children || parent.children.includes(node.type)) && (!own.parents || own.parents.includes(parentType));
});
// The addresses of a page's links and buttons, as written in the source.
const hrefs = (doc) => blocks(doc).filter(({ node }) => ['Button', 'NavLink', 'Link', 'Image'].includes(node.type) && typeof node.props.href === 'string').map(({ node }) => node.props.href);

const NAMES = ['合成の店', 'A&B <"合成">'];
const all = () => KINDS.flatMap((k) => [true, false].flatMap((forms) => [true, false].flatMap((blog) => NAMES.map((siteName) => ({ kind: k.id, forms, blog, siteName, year: '2026' })))));
const everyPage = (kind) => new Set(pagesOf(kind).map((p) => p.key));

test('every page, header and footer of every kind reads, stands where the schema lets it, and is written as a whole page', () => {
  let n = 0;
  for (const base of all()) {
    const ctx = { ...base, links: linksOf(base.kind, everyPage(base.kind)) };
    const header = sf.parse(headerSource(ctx));
    const footer = sf.parse(footerSource(ctx));
    assert.ok(placedRight(header) && placedRight(footer));
    for (const page of pagesOf(base.kind)) {
      const source = pageSource(ctx, page);
      const doc = sf.parse(source);
      assert.equal(sf.serialize(doc), source);
      assert.ok(placedRight(doc), `${base.kind} ${page.key}`);
      const html = renderer.renderPage(doc, { title: page.title, header, footer, formAction: () => null });
      assert.match(html, /<main class="wge-page" id="wge-main">/, 'the header has the skip link');
      assert.ok(!/ style=/.test(html));
      // One title on each page: the site's name on the top page, the page's own on the others.
      const titles = of(doc, 'Heading').filter((h) => h.props.level === '1');
      assert.equal(titles.length, 1, `${base.kind} ${page.key}`);
      assert.equal(titles[0].children[0].value, page.key === 'top' ? base.siteName : page.title);
      n++;
    }
  }
  assert.equal(n, KINDS.length * 2 * 2 * NAMES.length * 5);
});

test('every address a made page links to is a page made with it, or the blog', () => {
  for (const base of all()) {
    const ctx = { ...base, links: linksOf(base.kind, everyPage(base.kind)) };
    const made = new Set(pagesOf(base.kind).map((p) => pageHref(p.path)));
    if (base.blog) made.add('/blog/');
    const docs = [...pagesOf(base.kind).map((p) => sf.parse(pageSource(ctx, p))), sf.parse(headerSource(ctx)), sf.parse(footerSource(ctx))];
    for (const doc of docs) for (const href of hrefs(doc)) assert.ok(made.has(href), `${base.kind}: ${href}`);
    // The blog is in the menus only in a site with its blog.
    const nav = of(docs.at(-2), 'NavLink').map((l) => l.props.href);
    assert.equal(nav.includes('/blog/'), base.blog);
    assert.equal(nav[0], '/', 'the top page first');
    assert.equal(nav.length, 5 + (base.blog ? 1 : 0));
  }
});

test('a page that cannot be made is left out of the menus and of the buttons that would go to it', () => {
  for (const kind of KINDS.map((k) => k.id)) {
    const available = new Set(['top', 'about', 'access']);
    const ctx = { kind, forms: false, blog: false, siteName: '合成', year: '2026', links: linksOf(kind, available) };
    const pages = pagesOf(kind);
    const allowed = new Set(pages.filter((p) => available.has(p.key)).map((p) => pageHref(p.path)));
    for (const doc of [...pages.map((p) => sf.parse(pageSource(ctx, p))), sf.parse(headerSource(ctx)), sf.parse(footerSource(ctx))]) {
      for (const href of hrefs(doc)) assert.ok(allowed.has(href), `${kind}: ${href}`);
    }
    assert.deepEqual(navItems(ctx).map((i) => i.href), pages.filter((p) => available.has(p.key)).map((p) => pageHref(p.path)));
  }
});

test('the contact page has the contact form where forms can send, and the phone and e-mail where they cannot', () => {
  for (const base of all()) {
    const ctx = { ...base, links: linksOf(base.kind, everyPage(base.kind)) };
    for (const page of pagesOf(base.kind)) {
      const doc = sf.parse(pageSource(ctx, page));
      const forms = of(doc, 'Form');
      if (page.key !== 'contact' || !base.forms) {
        assert.equal(forms.length, 0, `${base.kind} ${page.key}`);
        continue;
      }
      assert.equal(forms.length, 1);
      assert.equal(forms[0].props.name, 'contact');
      const fields = of(doc, 'Field');
      assert.equal(new Set(fields.map((f) => f.props.name)).size, fields.length, 'fields are named apart');
      assert.ok(fields.every((f) => f.props.label.trim() !== ''));
      assert.equal(of(doc, 'Submit').length, 1);
    }
    const contact = sf.parse(pageSource(ctx, pagesOf(base.kind).find((p) => p.key === 'contact')));
    if (!base.forms) assert.ok(of(contact, 'HeaderCell').some((h) => h.children[0].value === 'メール'));
    // A form is never in the header or footer (forms.md §2).
    assert.equal(of(sf.parse(headerSource(ctx)), 'Form').length + of(sf.parse(footerSource(ctx)), 'Form').length, 0);
  }
});

test('the header has a skip link and a menu that folds; the footer a menu as a list, named apart, and the copyright', () => {
  const ctx = { kind: 'shop', forms: false, blog: true, siteName: 'A&B <"合成">', year: '2026', links: linksOf('shop', everyPage('shop')) };
  const header = sf.parse(headerSource(ctx));
  const footer = sf.parse(footerSource(ctx));
  assert.equal(header.children[0].type, 'SkipLink');
  const [hn] = of(header, 'Nav');
  const [fn] = of(footer, 'Nav');
  assert.deepEqual([hn.props.narrow, hn.props.current], ['menu', 'auto']);
  assert.deepEqual([fn.props.narrow, fn.props.current], ['list', 'auto']);
  assert.notEqual(hn.props['aria-label'], fn.props['aria-label']);
  assert.deepEqual(of(header, 'Link').map((l) => [l.props.href, l.children[0].value]), [['/', 'A&B <"合成">']]);
  assert.ok(of(footer, 'Text').some((t) => t.children[0].value === '© 2026 A&B <"合成">'));
  assert.ok(of(header, 'NavLink').some((l) => l.props.href === '/blog/' && l.children[0].value === 'お知らせ（ブログ）'));
  assert.match(renderer.renderFragment(header, ''), /A&amp;B &lt;"合成"&gt;/);
});

test('every picture and map a made page has is a placeholder the editor stops publishing with', () => {
  let pages = 0;
  for (const base of all()) {
    const ctx = { ...base, links: linksOf(base.kind, everyPage(base.kind)) };
    for (const page of pagesOf(base.kind)) {
      const source = pageSource(ctx, page);
      const doc = sf.parse(source);
      const media = of(doc, 'Image').length + of(doc, 'Embed').length;
      assert.equal(placeholdersIn(doc).length, media, `${base.kind} ${page.key}`);
      assert.equal((source.match(/sample\//g) ?? []).length, of(doc, 'Image').length);
      assert.ok(of(doc, 'Image').every((i) => i.props.src === PLACEHOLDER_IMAGE && i.props.alt === ''));
      if (media > 0) pages++;
    }
  }
  assert.ok(pages > 0);
});

test('what is made, what is put in place of a first source nobody wrote in, and what is left', () => {
  const none = planStarter('company', { ok: true, pages: [], parts: [] });
  assert.deepEqual(none.map((s) => [s.key, s.action]), [['top', 'create'], ['about', 'create'], ['service', 'create'], ['access', 'create'], ['contact', 'create'], [HEADER, 'create'], [FOOTER, 'create']]);
  const opened = planStarter('company', {
    ok: true,
    pages: [{ id: 'top', path: 'index.html', livePath: null, published: false, savedAt: null }],
    parts: [{ id: HEADER, loaded: true, published: false, savedAt: null }, { id: FOOTER, loaded: false, published: false, savedAt: null }],
  });
  assert.deepEqual(opened.map((s) => s.action), ['replace', 'create', 'create', 'create', 'create', 'replace', 'create']);
  const written = planStarter('shop', {
    ok: true,
    sitePages: [
      { id: 'top', path: 'index.html', livePath: 'index.html', published: true, savedAt: 1 },
      { id: 'about', path: 'about.html', livePath: null, published: false, savedAt: 5, title: '合成の紹介' },
      { id: 'old-menu', path: 'carte.html', livePath: 'menu.html', published: true, savedAt: 5, title: '合成の品書き' },
    ],
    pages: [{ id: '20261209-abcd', kind: 'post', title: '記事' }],
    parts: [{ id: HEADER, loaded: true, published: true, savedAt: 1 }, { id: FOOTER, loaded: true, published: false, savedAt: 9 }],
  });
  assert.deepEqual(written.map((s) => [s.key, s.action]), [['top', 'skip'], ['about', 'skip'], ['service', 'skip'], ['access', 'create'], ['contact', 'create'], [HEADER, 'skip'], [FOOTER, 'skip']]);
  assert.match(written[1].reason, /「合成の紹介」/);
  assert.match(written[2].reason, /「合成の品書き」/, 'a page still published at the address holds it');
  assert.match(written[0].reason, /公開中/);
  assert.match(written[6].reason, /編集中/);
  // Every step of the plan is made in an order that knows the pages it links to.
  assert.deepEqual([...MAKE_ORDER].sort(), pagesOf('school').map((p) => p.key).sort());
  assert.equal(MAKE_ORDER[0], 'contact');
  assert.equal(MAKE_ORDER.at(-1), 'top');
});

// The site's words are not the screen's (admin-english.md §12, §26): the pages, the header and the footer
// made from an English screen are the Japanese ones, the form's labels too (the menu's are in the screen's).
test('what is made is the same whatever the language of the screen; only what the screen says of it changes', () => {
  const print = `
    import { footerSource, headerSource, KINDS, kindWords, linksOf, pageSource, pagesOf, planStarter } from ${JSON.stringify(new URL('./starter-core.mjs', import.meta.url).href)};
    const made = KINDS.flatMap(({ id: kind }) => [true, false].flatMap((forms) => {
      const ctx = { kind, forms, blog: true, siteName: '合成の店', year: '2026', links: linksOf(kind, new Set(pagesOf(kind).map((p) => p.key))) };
      return [...pagesOf(kind).map((p) => pageSource(ctx, p)), headerSource(ctx), footerSource(ctx)];
    }));
    const plan = planStarter('company', { ok: true, pages: [{ id: 'top', path: 'index.html', title: 'x', published: true, savedAt: 1 }], parts: [] });
    console.log(JSON.stringify({ made, said: [...KINDS.map((k) => kindWords(k.id)), plan.map((s) => s.reason ?? '')] }));`;
  const [ja, en] = ['ja', 'en'].map((lang) => JSON.parse(execFileSync(process.execPath, ['--input-type=module', '-e', print], { env: { ...process.env, WGE_LANG: lang }, encoding: 'utf8' })));
  assert.equal(ja.made.length, KINDS.length * 2 * 7);
  assert.deepEqual(en.made, ja.made);
  assert.ok(ja.made.some((source) => source.includes('label="メールアドレス"') && source.includes('<Submit>送信する</Submit>')));
  assert.deepEqual(ja.said.slice(0, KINDS.length), KINDS.map((k) => kindWords(k.id)));
  assert.match(JSON.stringify(ja.said), /公開中のトップページがあるため/);
  assert.match(JSON.stringify(en.said), /There is a published top page/);
  assert.doesNotMatch(JSON.stringify(en.said), /[ぁ-んァ-ヶ一-龠]/);
});

test('the contact page’s form is the one the menu makes in Japanese: its labels are kept beside it', () => {
  const ctx = { kind: 'company', forms: true, blog: false, siteName: '合成の店', year: '2026', links: linksOf('company', everyPage('company')) };
  const form = of(sf.parse(pageSource(ctx, pagesOf('company').find((p) => p.key === 'contact'))), 'Form')[0];
  const fields = FORM_TEMPLATES.ContactForm.children;
  assert.deepEqual(form.children.filter((c) => c.type === 'Field').map((c) => c.props), fields.filter((c) => c.type === 'Field').map((c) => c.props));
  assert.equal(form.children.find((c) => c.type === 'Submit').children[0].value, fields.find((c) => c.type === 'Submit').children[0].value);
});

test('the panel is open first while the site has no page but a first page nobody wrote in', () => {
  assert.equal(almostEmpty({ ok: true, pages: [] }), true);
  assert.equal(almostEmpty({ ok: true, pages: [{ id: 'top', path: 'index.html', published: false, savedAt: null }] }), true);
  assert.equal(almostEmpty({ ok: true, sitePages: [{ id: 'top', path: 'index.html', published: false, savedAt: null }], pages: [{ id: '20261209-abcd', kind: 'post' }] }), true, 'posts are not pages of the site');
  assert.equal(almostEmpty({ ok: true, pages: [{ id: 'top', path: 'index.html', published: false, savedAt: 3 }] }), false);
  assert.equal(almostEmpty({ ok: true, pages: [{ id: 'top', path: 'index.html', published: true, savedAt: null }] }), false);
  assert.equal(almostEmpty({ ok: true, pages: [{ id: 'about', path: 'about.html', published: false, savedAt: null }] }), false);
});

test('the first sources the editor gives are the ones taken as nobody having written in them', () => {
  const u = untouchedSources('合成の店');
  assert.ok(u.top.includes(postTemplate('合成の店')) && u.top.includes(postTemplate('トップページ')));
  // A header made before it began with a skip link (rendering.md §7.22) and never written in is untouched too.
  assert.deepEqual(u[HEADER], [partTemplate(HEADER, '合成の店'), partTemplate(HEADER, '合成の店', '/', { skip: false })]);
  assert.ok(u[HEADER][0].startsWith('<SkipLink>') && !u[HEADER][1].includes('SkipLink'));
  assert.deepEqual(u[FOOTER], [partTemplate(FOOTER, '合成の店')]);
  assert.deepEqual(untouchedSources('').top, [postTemplate('トップページ'), postTemplate('トップページ')]);
});

test('a site is started here where its main language is Japanese; a contact form where it can send', () => {
  assert.equal(startable({ site: true }), true);
  assert.equal(startable({ site: true, langs: ['ja', 'en'] }), true);
  assert.equal(startable({ site: true, langs: ['en', 'ja'] }), false);
  assert.equal(startable({ blog: true }), false);
  assert.equal(formsCanSend({ wge: 1, ok: true, account: { name: 'x' }, siteUrl: 'https://site.example/' }), true);
  assert.equal(formsCanSend({ wge: 1, ok: true, siteUrl: 'https://site.example/' }), false, 'behind a front (no account)');
  assert.equal(formsCanSend({ wge: 1, ok: true, account: { name: 'x' } }), false, 'no address for the answers');
});
