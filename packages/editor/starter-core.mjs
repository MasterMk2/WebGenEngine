// A site made from a starting set (docs/design/patterns.md §3): by the kind of business, its usual
// pages, header and footer as drafts, built from the patterns (patterns.mjs). Apart from the DOM so
// that node can test it; starter.mjs shows it in the list of pages and makes them with the API the
// list uses (load, and draft for what nobody has written in yet). Nothing is published.
// What it says on the screen (the kinds, why a page is left) is the table's (words/<language>/starter.json,
// admin-english.md §26), looked up when asked: the editor reads this module too, without that table. The
// pages' titles, menus and words are the site's, not the screen's: Japanese, as the sites started here are
// (startable), whatever language the screen is in.

import { FOOTER, HEADER, pageHref, partTemplate, postTemplate, sourceText } from './posts-core.mjs';
import { FORM_TEMPLATES } from './forms-core.mjs';
import { joinSections, sections as s } from './patterns.mjs';
import { words } from './words.mjs';

const t = sourceText;

// The pages of each kind, in the order the menu lists them. `key` names the page here; the top page is
// the site's first page (id "top", index.html), the others are made at their path.
const PAGES = {
  company: [
    { key: 'top', path: 'index.html', title: 'トップページ', nav: 'トップ' },
    { key: 'about', path: 'about.html', title: '私たちについて', nav: '私たちについて' },
    { key: 'service', path: 'service.html', title: 'サービス', nav: 'サービス' },
    { key: 'access', path: 'access.html', title: 'アクセス', nav: 'アクセス' },
    { key: 'contact', path: 'contact.html', title: 'お問い合わせ', nav: 'お問い合わせ' },
  ],
  shop: [
    { key: 'top', path: 'index.html', title: 'トップページ', nav: 'トップ' },
    { key: 'about', path: 'about.html', title: 'お店について', nav: 'お店について' },
    { key: 'service', path: 'menu.html', title: 'メニュー', nav: 'メニュー' },
    { key: 'access', path: 'access.html', title: 'アクセス', nav: 'アクセス' },
    { key: 'contact', path: 'contact.html', title: 'ご予約・お問い合わせ', nav: 'ご予約・お問い合わせ' },
  ],
  school: [
    { key: 'top', path: 'index.html', title: 'トップページ', nav: 'トップ' },
    { key: 'about', path: 'about.html', title: '教室について', nav: '教室について' },
    { key: 'service', path: 'course.html', title: 'コース・料金', nav: 'コース・料金' },
    { key: 'access', path: 'access.html', title: 'アクセス', nav: 'アクセス' },
    { key: 'contact', path: 'contact.html', title: 'お問い合わせ・体験のお申し込み', nav: 'お問い合わせ' },
  ],
};

/** The kinds offered, in the order shown. */
export const KINDS = [{ id: 'company' }, { id: 'shop' }, { id: 'school' }];

/** A kind's name on the screen, with a line on what it is for: { label, hint }. */
export const kindWords = (kind) => ({
  company: { label: words('starter.kind.company'), hint: words('starter.kind.company-hint') },
  shop: { label: words('starter.kind.shop'), hint: words('starter.kind.shop-hint') },
  school: { label: words('starter.kind.school'), hint: words('starter.kind.school-hint') },
}[kind]);

/** The blog's item in the menus, in a site with its blog (site.md §9). */
export const BLOG_NAV = { key: 'blog', path: null, href: '/blog/', nav: 'お知らせ（ブログ）' };

/** The pages a kind makes ({ key, path, title, nav }). */
export const pagesOf = (kind) => (PAGES[kind] ?? []).map((p) => ({ ...p }));

/** The order they are made in: the contact page first (the others link to it), the top page last (it links to them). */
export const MAKE_ORDER = ['contact', 'about', 'service', 'access', 'top'];

/** Whether a site may be started here: a site whose main language is Japanese (i18n.md §1), the words being Japanese. */
export const startable = (ping) => ping?.site === true && (!Array.isArray(ping.langs) || ping.langs.length === 0 || ping.langs[0] === 'ja');

/** Whether the site's contact form can send (forms.md §3.1): the editor's own test (editor.mjs formsOn). */
export const formsCanSend = (ping) => ping?.wge === 1 && ping.ok === true && ping.account != null && typeof ping.siteUrl === 'string';

// ------------------------------------------------------------------ the pages' sources
// `ctx`: { kind, siteName, forms (a contact form can send), blog (a site with its blog), year, links }.
// `links` are the pages there will be, by key ({ contact: '/contact.html', … }): a button to a page
// that is not made (its address is a deleted page's) is left out.

const ACTIONS = {
  company: (l) => [l.service && { href: l.service, words: 'サービスを見る' }, l.contact && { href: l.contact, words: 'お問い合わせ' }],
  shop: (l) => [l.service && { href: l.service, words: 'メニューを見る' }, l.access && { href: l.access, words: 'アクセス' }],
  school: (l) => [l.service && { href: l.service, words: 'コースと料金' }, l.contact && { href: l.contact, words: '体験のお申し込み' }],
};

const LEADS = {
  company: 'どんな会社か、だれのどんな困りごとに役立つかを 1〜2 文で書きます。',
  shop: 'お店のいちばんの売り（料理・品ぞろえ・雰囲気など）を 1〜2 文で書きます。',
  school: 'どんな教室（サロン）か、どんな人に来てほしいかを 1〜2 文で書きます。',
};

const SERVICES = {
  company: { heading: 'サービス' },
  shop: { heading: 'おすすめ', item: '料理・商品の名前', body: '味や材料、おすすめの理由を書きます。', note: '〇〇〇円（税込）' },
  school: { heading: 'コース', item: 'コースの名前', body: '何が身に付くか、どんな人に向いているかを書きます。', note: '月〇回・1 回〇〇分' },
};

const OUTLINES = {
  company: { heading: '会社概要', rows: [['会社名', '正式な名前を書きます'], ['所在地', '〒000-0000 住所を書きます'], ['電話番号', '電話番号を書きます'], ['設立', '〇〇〇〇年〇月'], ['代表者', '代表者の名前を書きます'], ['事業の内容', '何をしているかを短く書きます']] },
  shop: { heading: 'お店の概要', rows: [['店名', 'お店の名前を書きます'], ['住所', '〒000-0000 住所を書きます'], ['電話番号', '電話番号を書きます'], ['営業時間', '〇時〜〇時（ラストオーダー〇時）'], ['定休日', '〇曜日'], ['席数', '〇席'], ['お支払い', '使える支払いの方法を書きます']] },
  school: { heading: '教室の概要', rows: [['教室名', '教室（サロン）の名前を書きます'], ['所在地', '〒000-0000 住所を書きます'], ['電話番号', '電話番号を書きます'], ['開いている日', '〇曜日〜〇曜日 〇時〜〇時'], ['休み', '〇曜日・祝日'], ['対象', 'どんな方が通っているかを書きます']] },
};

const ACCESS_ROWS = {
  company: [['住所', '〒000-0000 住所を書きます'], ['最寄り駅', '〇〇駅から歩いて〇分'], ['受付時間', '平日 〇時〜〇時'], ['休業日', '土曜日・日曜日・祝日']],
  shop: [['住所', '〒000-0000 住所を書きます'], ['最寄り駅', '〇〇駅から歩いて〇分'], ['営業時間', '〇時〜〇時'], ['定休日', '〇曜日'], ['駐車場', 'あり（〇台）・なし']],
  school: [['住所', '〒000-0000 住所を書きます'], ['最寄り駅', '〇〇駅から歩いて〇分'], ['開いている時間', '〇時〜〇時'], ['休み', '〇曜日・祝日']],
};

const CTAS = {
  company: { heading: 'お気軽にご相談ください', button: 'お問い合わせ' },
  shop: { heading: 'ご予約・お問い合わせ', lead: 'ご予約の受け方（電話・フォーム）や、貸し切りの相談などを書きます。', button: 'ご予約・お問い合わせ' },
  school: { heading: 'まずは体験から', lead: '体験の料金や、持ち物・服装などを書きます。', button: '体験のお申し込み' },
};

function topSections(ctx) {
  const { kind, links } = ctx;
  const list = [s.hero({ title: ctx.siteName, lead: LEADS[kind], actions: ACTIONS[kind](links).filter(Boolean) })];
  if (kind === 'company') list.push(s.features(), s.services({ ...SERVICES.company, lead: 'サービスの全体を 1〜2 文で書きます。' }));
  if (kind === 'shop') list.push(s.mediaText({ heading: 'お店のこだわり', body: '料理や品ぞろえ、お店の雰囲気など、写真に合わせて伝えたいことを書きます。' }), s.services(SERVICES.shop), s.voices());
  if (kind === 'school') list.push(s.features({ heading: '教室の特長' }), s.voices({ heading: '通っている方の声' }));
  if (ctx.blog) list.push(s.news({}, links));
  if (links.contact) list.push(s.cta(CTAS[kind], links));
  return list;
}

function aboutSections(ctx, page) {
  const { kind } = ctx;
  const list = [s.pageHead({ title: page.title, lead: 'このページで伝えることを 1〜2 文で書きます。' })];
  if (kind === 'company') list.push(s.mediaText({ heading: 'ごあいさつ', body: '代表からのあいさつや、仕事で大事にしていることを書きます。' }));
  if (kind === 'shop') list.push(s.mediaText({ heading: 'お店のこと', body: 'お店を始めたきっかけや、大事にしていることを書きます。' }));
  if (kind === 'school') list.push(s.mediaText({ heading: '教室の考え方', body: '教え方や、大事にしていることを書きます。' }), s.staff({ heading: '講師の紹介', role: '担当のコース' }));
  list.push(s.outline(OUTLINES[kind]));
  return list;
}

function serviceSections(ctx, page) {
  const { kind, links } = ctx;
  const list = [s.pageHead({ title: page.title, lead: 'このページで伝えることを 1〜2 文で書きます。' })];
  if (kind === 'company') list.push(s.services(SERVICES.company), s.pricing({ heading: '料金の目安' }), s.faq());
  if (kind === 'shop') list.push(s.services(SERVICES.shop), s.pricing({ heading: 'お品書き', cols: ['料理', '内容', '値段（税込）'], row: ['料理の名前', '材料や量を書きます', '〇〇〇円'], note: '季節によって変わる料理や、アレルギーの相談などを書きます。' }));
  if (kind === 'school') list.push(s.services(SERVICES.school), s.pricing({ heading: '料金', cols: ['コース', '回数・時間', '月謝（税込）'], row: ['コースの名前', '月〇回・1 回〇〇分', '〇,〇〇〇円'], note: '入会金や教材費など、ほかに掛かるものを書きます。' }), s.faq({ asked: ['初めてでも大丈夫ですか？', '体験はできますか？', '休んだ回はどうなりますか？'] }));
  if (links.contact) list.push(s.cta(CTAS[kind], links));
  return list;
}

function accessSections(ctx, page) {
  return [
    s.pageHead({ title: page.title, lead: '来ていただくときの道順や、目印を書きます。' }),
    s.access({ heading: '地図と行き方', map: `${ctx.siteName}への地図`, rows: ACCESS_ROWS[ctx.kind] }),
  ];
}

// The form the menu's 「お問い合わせフォーム」 makes (forms-core.mjs), as source lines. Its words there are
// in the screen's language (admin-english.md §21.2 の 3); the page's are the site's, so they are said here.
const FORM_LABELS = { name: 'お名前', email: 'メールアドレス', message: 'お問い合わせの内容' };
function formLines() {
  const form = FORM_TEMPLATES.ContactForm;
  const field = (f) => `<Field${Object.entries({ ...f.props, label: FORM_LABELS[f.props.name] }).map(([k, v]) => ` ${k}="${t(v)}"`).join('')} />`;
  return [
    `<Form name="${form.props.name}" aria-label="お問い合わせ">`,
    ...form.children.map((c) => `  ${c.type === 'Field' ? field(c) : '<Submit>送信する</Submit>'}`),
    '</Form>',
  ];
}

function contactSections(ctx, page) {
  const head = s.pageHead({ title: page.title, lead: 'お問い合わせの受け方と、お返事までの日数（例：3 日以内）を書きます。' });
  const body = ctx.forms
    ? ['<Section padding="xl" width="narrow">', '  <Stack gap="md">', '    <Text>下のフォームに書いて「送信する」を押してください。</Text>', ...formLines().map((l) => `    ${l}`), '    <Text size="sm" tone="muted">お電話でのお問い合わせ：電話番号と受け付けの時間を書きます。</Text>', '  </Stack>', '</Section>']
    : ['<Section padding="xl" width="narrow">', '  <Stack gap="md">', '    <Text>お電話かメールでお受けしています。</Text>', '    <Table narrow="stack">',
      ...[['電話', '電話番号を書きます'], ['メール', 'メールアドレスを書きます'], ['受け付けの時間', '〇時〜〇時（〇曜日を除く）']].flatMap(([h, c]) => ['      <Row>', `        <HeaderCell scope="row">${h}</HeaderCell>`, `        <Cell>${c}</Cell>`, '      </Row>']),
      '    </Table>', '  </Stack>', '</Section>'];
  return [head, body];
}

const BUILDERS = { top: topSections, about: aboutSections, service: serviceSections, access: accessSections, contact: contactSections };

/** The source of one of the kind's pages (`page` as pagesOf gives it). */
export function pageSource(ctx, page) {
  return joinSections(BUILDERS[page.key](ctx, page));
}

/** The menu's items, in order: the kind's pages there will be (`links` by key) and the blog's. */
export function navItems(ctx) {
  const items = pagesOf(ctx.kind).filter((p) => ctx.links[p.key]).map((p) => ({ href: ctx.links[p.key], words: p.nav }));
  if (ctx.blog) items.splice(Math.max(1, items.length - 2), 0, { href: BLOG_NAV.href, words: BLOG_NAV.nav });
  return items;
}

const navLines = (label, narrow, items) => [`<Nav aria-label="${label}" narrow="${narrow}" current="auto">`, ...items.map((i) => `  <NavLink href="${t(i.href)}">${t(i.words)}</NavLink>`), '</Nav>'];

/** The header: a skip link, the site's name linking to the top page, and the menu (folding on a phone). */
export function headerSource(ctx) {
  return [
    '<SkipLink>本文へ移動</SkipLink>',
    '<Section padding="sm">',
    '  <Stack direction="horizontal" justify="between" align="center" wrap="true" gap="sm">',
    `    <Text size="lg"><Link href="/">${t(ctx.siteName)}</Link></Text>`,
    ...navLines('メインメニュー', 'menu', navItems(ctx)).map((l) => `    ${l}`),
    '  </Stack>',
    '</Section>',
    '',
  ].join('\n');
}

/** The footer: the menu again (a list on a phone), a line for the address, and the copyright. */
export function footerSource(ctx) {
  return [
    '<Section padding="md" background="subtle">',
    '  <Stack gap="sm">',
    ...navLines('フッターのメニュー', 'list', navItems(ctx)).map((l) => `    ${l}`),
    '    <Text size="sm">住所・電話番号など、どのページにも出しておきたいことを書きます。</Text>',
    `    <Text size="sm" tone="muted">© ${t(String(ctx.year))} ${t(ctx.siteName)}</Text>`,
    '  </Stack>',
    '</Section>',
    '',
  ].join('\n');
}

// ------------------------------------------------------------------ what is made and what is left

/** The first sources the editor gives the top page and the header and footer (editor.mjs), which nobody has written in. */
export function untouchedSources(siteName) {
  return {
    top: [postTemplate(siteName || 'トップページ'), postTemplate('トップページ')],
    // A header made before the first one began with a skip link (rendering.md §7.22) is as untouched.
    [HEADER]: [partTemplate(HEADER, siteName), partTemplate(HEADER, siteName, '/', { skip: false })],
    [FOOTER]: [partTemplate(FOOTER, siteName)],
  };
}

/** The top page (`top`), the header or the footer, as a noun within a sentence of the screen. */
export const partNoun = (id) => ({ top: words('starter.noun.top'), [HEADER]: words('starter.noun.header'), [FOOTER]: words('starter.noun.footer') })[id];

/**
 * What making the kind's site would do now, from GET /api/pages (`listed`): a step for each page and
 * the header and footer ({ key, kind: 'page' | 'part', id?, path?, title, action, reason }).
 * action: 'create' (nothing there), 'replace' (the top page, header or footer that nobody has written
 * in: the editor made it on opening; checked again when made), 'skip' (there, with why).
 */
export function planStarter(kind, listed) {
  const kept = (there, part) => words(there.published ? 'starter.reason.published' : 'starter.reason.draft', { part });
  const pages = (Array.isArray(listed?.sitePages) ? listed.sitePages : listed?.pages ?? []).filter((p) => typeof p?.path === 'string');
  const parts = Array.isArray(listed?.parts) ? listed.parts : [];
  const steps = [];
  for (const page of pagesOf(kind)) {
    const there = page.key === 'top' ? pages.find((p) => p.id === 'top') : pages.find((p) => p.path === page.path || p.livePath === page.path);
    if (!there) steps.push({ ...page, kind: 'page', action: 'create', reason: '' });
    else if (page.key === 'top' && !there.published && there.savedAt == null) steps.push({ ...page, kind: 'page', action: 'replace', reason: words('starter.reason.replace') });
    else if (page.key === 'top') steps.push({ ...page, kind: 'page', action: 'skip', reason: kept(there, partNoun('top')) });
    else steps.push({ ...page, kind: 'page', action: 'skip', reason: words('starter.reason.address-taken', { title: there.title }) });
  }
  for (const [id, title] of [[HEADER, words('starter.part.header')], [FOOTER, words('starter.part.footer')]]) {
    const part = parts.find((p) => p.id === id);
    if (!part || !part.loaded) steps.push({ key: id, kind: 'part', id, title, action: 'create', reason: '' });
    else if (!part.published && part.savedAt == null) steps.push({ key: id, kind: 'part', id, title, action: 'replace', reason: words('starter.reason.replace') });
    else steps.push({ key: id, kind: 'part', id, title, action: 'skip', reason: kept(part, partNoun(id)) });
  }
  return steps;
}

/** Whether the site is all but empty: no page but the top page, and that one not written in (the panel is open then). */
export function almostEmpty(listed) {
  const pages = (Array.isArray(listed?.sitePages) ? listed.sitePages : listed?.pages ?? []).filter((p) => typeof p?.path === 'string');
  return pages.every((p) => p.id === 'top' && !p.published && p.savedAt == null);
}

/** The links the pages will have, by key, from the steps' results: those made or there already. */
export function linksOf(kind, available) {
  return Object.fromEntries(pagesOf(kind).filter((p) => available.has(p.key)).map((p) => [p.key, pageHref(p.path)]));
}
