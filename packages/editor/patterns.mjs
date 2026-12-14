// Ready-made sections (patterns) and the placeholders they leave (docs/design/patterns.md), apart from
// the DOM so that node can test them. A pattern is written in the source format, as a person would
// write it, and is inserted expanded into the blocks there already are (editor-ux.md §3.4, U4): after
// that it is plain blocks, edited as any other. Its words say what to write there. The site's own
// pages (starter-core.mjs) are built from the same patterns.

import { sourceText } from './posts-core.mjs';
import { words } from './words.mjs';

/** The picture a pattern leaves to be chosen: drawn as "ここに写真" in the preview. */
export const PLACEHOLDER_IMAGE = 'sample/photo.svg';
/** The map a pattern leaves to be pasted (the same as the menu's 「地図・埋め込み」). */
export const EMPTY_MAP = 'https://www.google.com/maps/embed?pb=';

const t = sourceText;
const pad = (lines, n = 2) => lines.map((line) => (line === '' ? line : `${' '.repeat(n)}${line}`));
const block = (open, inner, close) => [open, ...pad(inner), close];
const attrs = (a) => Object.entries(a).filter(([, v]) => v != null).map(([k, v]) => ` ${k}="${t(v)}"`).join('');
const heading = (level, words, a = {}) => `<Heading level="${level}"${attrs(a)}>${t(words)}</Heading>`;
const text = (words, a = {}) => `<Text${attrs(a)}>${t(words)}</Text>`;
const button = (href, words, a = {}) => `<Button href="${t(href)}"${attrs(a)}>${t(words)}</Button>`;
const photo = (ratio) => `<Image src="${PLACEHOLDER_IMAGE}" alt="" ratio="${ratio}" />`;
const section = (a, inner) => block(`<Section${attrs(a)}>`, inner, '</Section>');
const stack = (a, inner) => block(`<Stack${attrs(a)}>`, inner, '</Stack>');
const grid = (columns, inner, gap = 'md') => block(`<Grid columns="${columns}" gap="${gap}">`, inner, '</Grid>');
// A row of buttons, as the page's opening has them; none when there are none to link to.
const buttons = (list) => (list.length === 0 ? [] : stack({ direction: 'horizontal', gap: 'sm', wrap: 'true' }, list));
// A table of facts: an item's name on each row's head.
const factRows = (rows) => rows.flatMap(([head, body]) => block('<Row>', [`<HeaderCell scope="row">${t(head)}</HeaderCell>`, `<Cell>${t(body)}</Cell>`], '</Row>'));
const factTable = (rows) => block('<Table narrow="stack">', factRows(rows), '</Table>');

// ------------------------------------------------------------------ the patterns
// Each takes its words (o) and where its buttons go (links: contact, blog). Defaults are the menu's.

/** The opening of a page (the menu's 「ページの冒頭」 is TEMPLATES.Hero in editor.mjs): its title on the main colour. */
export function hero({ title = 'ページの題名', lead = 'いちばん伝えたいことを 1〜2 文で書きます。', actions = [] } = {}) {
  return section({ padding: 'xl', background: 'primary' }, stack({ gap: 'md' }, [
    heading(1, title),
    text(lead, { size: 'lg' }),
    ...buttons(actions.map((a, i) => button(a.href, a.words, i === 0 ? {} : { variant: 'secondary' }))),
  ]));
}

/** A page's own title at its top, with a line on what it is about (the site's pages but the first). */
export function pageHead({ title, lead }) {
  return section({ padding: 'lg', background: 'subtle' }, stack({ gap: 'sm' }, [heading(1, title), text(lead)]));
}

function features(o = {}) {
  const items = o.items ?? ['1 つ目の特長', '2 つ目の特長', '3 つ目の特長'];
  return section({ padding: 'xl' }, stack({ gap: 'lg' }, [
    ...stack({ gap: 'sm' }, [heading(2, o.heading ?? '私たちの特長'), text(o.lead ?? '選ばれている理由を、ひとことで書きます。')]),
    ...grid(3, items.flatMap((name) => stack({ gap: 'sm', surface: 'card' }, [
      heading(3, name),
      text(o.body ?? 'この特長で、お客様にどんな良いことがあるかを 2〜3 行で書きます。'),
    ]))),
  ]));
}

function services(o = {}) {
  return section({ padding: 'xl' }, stack({ gap: 'lg' }, [
    heading(2, o.heading ?? 'サービス'),
    ...(o.lead ? [text(o.lead)] : []),
    ...grid(3, [1, 2, 3].flatMap(() => stack({ gap: 'sm', surface: 'card' }, [
      heading(3, o.item ?? 'サービスの名前'),
      text(o.body ?? 'どんなサービスか、どんな人に向いているかを書きます。'),
      text(o.note ?? '料金の目安：〇〇円から', { size: 'sm', tone: 'muted' }),
    ]))),
  ]));
}

function pricing(o = {}) {
  const cols = o.cols ?? ['メニュー', '内容', '料金（税込）'];
  const row = o.row ?? ['プランの名前', '時間や、含まれるものを書きます', '〇,〇〇〇円'];
  return section({ padding: 'xl' }, stack({ gap: 'md' }, [
    heading(2, o.heading ?? '料金'),
    ...block('<Table head="primary" narrow="stack">', [
      ...block('<Row>', cols.map((c) => `<HeaderCell scope="col">${t(c)}</HeaderCell>`), '</Row>'),
      ...[1, 2, 3].flatMap(() => block('<Row>', [`<HeaderCell scope="row">${t(row[0])}</HeaderCell>`, ...row.slice(1).map((c) => `<Cell>${t(c)}</Cell>`)], '</Row>')),
    ], '</Table>'),
    text(o.note ?? 'ほかに掛かる費用（材料費・交通費など）があれば、ここに書きます。', { size: 'sm', tone: 'muted' }),
  ]));
}

function faq(o = {}) {
  const asked = o.asked ?? ['予約は必要ですか？', '支払いの方法は何がありますか？', '駐車場はありますか？'];
  return section({ padding: 'xl', width: 'narrow' }, stack({ gap: 'md' }, [
    heading(2, o.heading ?? 'よくある質問'),
    ...asked.flatMap((q) => block(`<Details summary="${t(`質問を書きます（例：${q}）`)}">`, [text('答えを書きます。')], '</Details>')),
  ]));
}

function outline(o = {}) {
  const rows = o.rows ?? [
    ['名前', '会社・お店の正式な名前を書きます'], ['所在地', '〒000-0000 住所を書きます'], ['電話番号', '電話番号を書きます'],
    ['営業時間', '〇時〜〇時'], ['定休日', '〇曜日・祝日'], ['事業の内容', '何をしているかを短く書きます'],
  ];
  return section({ padding: 'xl', width: 'narrow' }, stack({ gap: 'md' }, [heading(2, o.heading ?? '概要'), ...factTable(rows)]));
}

function access(o = {}) {
  const rows = o.rows ?? [['住所', '〒000-0000 住所を書きます'], ['最寄り駅', '〇〇駅から歩いて〇分'], ['営業時間', '〇時〜〇時'], ['定休日', '〇曜日・祝日']];
  return section({ padding: 'xl' }, stack({ gap: 'md' }, [
    heading(2, o.heading ?? 'アクセス'),
    ...grid(2, [
      `<Embed src="${EMPTY_MAP}" title="${t(o.map ?? '地図')}" />`,
      ...stack({ gap: 'sm' }, [...factTable(rows), text(o.note ?? '駐車場のあり・なしや、目印になる建物を書きます。', { size: 'sm' })]),
    ], 'lg'),
  ]));
}

function cta(o = {}, links = {}) {
  return section({ padding: 'xl', background: 'primary' }, stack({ gap: 'md' }, [
    heading(2, o.heading ?? 'お気軽にお問い合わせください'),
    text(o.lead ?? '「相談だけでもかまいません」など、問い合わせる前の迷いを減らすひとことを書きます。'),
    ...buttons([button(links.contact ?? '/', o.button ?? 'お問い合わせ')]),
  ]));
}

function voices(o = {}) {
  return section({ padding: 'xl', background: 'subtle' }, stack({ gap: 'lg' }, [
    heading(2, o.heading ?? 'お客様の声'),
    ...grid(2, [1, 2].flatMap(() => block(`<Quote source="${t(o.source ?? 'お名前（載せてよい書き方で）')}">`, [
      text(o.body ?? 'いただいた感想を書きます。載せてよいか、先にご本人に確かめておきます。'),
    ], '</Quote>'))),
  ]));
}

function staff(o = {}) {
  return section({ padding: 'xl' }, stack({ gap: 'lg' }, [
    heading(2, o.heading ?? 'スタッフの紹介'),
    ...grid(3, [1, 2, 3].flatMap(() => stack({ gap: 'sm' }, [
      photo('1:1'),
      heading(3, '名前'),
      text(o.role ?? '役割・担当', { size: 'sm', tone: 'muted' }),
      text(o.body ?? '経歴や得意なこと、ひとことを書きます。'),
    ]))),
  ]));
}

function mediaText(o = {}) {
  return section({ padding: 'xl' }, grid(2, [
    photo('4:3'),
    ...stack({ gap: 'md' }, [heading(2, o.heading ?? '見出しを書きます'), text(o.body ?? '写真に合わせて、伝えたいことを 3〜4 行で書きます。')]),
  ], 'lg'));
}

function news(o = {}, links = {}) {
  return section({ padding: 'lg' }, stack({ gap: 'sm', surface: 'notice' }, [
    heading(2, o.heading ?? 'お知らせ'),
    text(o.lead ?? '営業日の変更や新しい催しなどのお知らせは、ブログに載せています。'),
    ...buttons([button(links.blog ?? '/blog/', o.button ?? 'お知らせの一覧へ', { variant: 'secondary' })]),
  ]));
}

/**
 * The patterns of the insert menu, in its order: id (the menu's name for it), the words shown,
 * more words to find it by (readings in hiragana, what it is also called), what the site needs for it
 * ("blog": a site with its blog, where /blog/ is its list), and its lines from (words, links).
 */
export const PATTERNS = [
  { id: 'PatternFeatures', name: words('patterns.features.name'), keywords: words('patterns.features.keywords'), lines: features },
  { id: 'PatternServices', name: words('patterns.services.name'), keywords: words('patterns.services.keywords'), lines: services },
  { id: 'PatternPricing', name: words('patterns.pricing.name'), keywords: words('patterns.pricing.keywords'), lines: pricing },
  { id: 'PatternFaq', name: words('patterns.faq.name'), keywords: words('patterns.faq.keywords'), lines: faq },
  { id: 'PatternOutline', name: words('patterns.outline.name'), keywords: words('patterns.outline.keywords'), lines: outline },
  { id: 'PatternAccess', name: words('patterns.access.name'), keywords: words('patterns.access.keywords'), lines: access },
  { id: 'PatternCta', name: words('patterns.cta.name'), keywords: words('patterns.cta.keywords'), lines: cta },
  { id: 'PatternVoices', name: words('patterns.voices.name'), keywords: words('patterns.voices.keywords'), lines: voices },
  { id: 'PatternStaff', name: words('patterns.staff.name'), keywords: words('patterns.staff.keywords'), lines: staff },
  { id: 'PatternMediaText', name: words('patterns.media-text.name'), keywords: words('patterns.media-text.keywords'), lines: mediaText },
  { id: 'PatternNews', name: words('patterns.news.name'), keywords: words('patterns.news.keywords'), needs: 'blog', lines: news },
];
const BY_ID = new Map(PATTERNS.map((p) => [p.id, p]));

export const isPattern = (id) => BY_ID.has(id);

/** The pattern's source as a page has it (a section, ending in a line break). */
export function patternSource(id, { words = {}, links = {} } = {}) {
  const p = BY_ID.get(id);
  if (!p) throw new Error(`no pattern ${id}`);
  return `${p.lines(words, links).join('\n')}\n`;
}

/** The pattern as the block to insert (the editor's edit.insert takes it), read with the source format `sf`. */
export function patternNode(sf, id, context = {}) {
  return sf.toJSON(sf.parse(patternSource(id, context))).children[0];
}

/** Where a button of a pattern goes in this site: its contact page when one is listed, else the top page. */
export function contactHref(choices) {
  const list = Array.isArray(choices) ? choices : [];
  return (list.find((c) => c.href === '/contact.html') ?? list.find((c) => /問い合わせ/.test(c.label ?? '')))?.href ?? '/';
}

/** The sections of a page's source joined, one empty line between them. */
export const joinSections = (sections) => `${sections.map((s) => s.join('\n')).join('\n\n')}\n`;

export const sections = { hero, pageHead, features, services, pricing, faq, outline, access, cta, voices, staff, mediaText, news };

// ------------------------------------------------------------------ what is left to fill in

/**
 * Placeholders left in a page (the tree of the source format): pictures from the editor's samples
 * (sample/…, a pattern's or the menu's 「画像」), and a Google map with no place (…/maps/embed?pb=).
 * Neither is fit to publish: a sample is not the site's picture and is missing a page down, and the
 * empty map shows Google's error. Each as { path, kind: 'image' | 'map' }, in the page's order.
 */
export function placeholdersIn(doc) {
  const found = [];
  const walk = (node, path) => (node.children ?? []).forEach((c, i) => {
    const at = [...path, i];
    const src = typeof c.props?.src === 'string' ? c.props.src : '';
    if (c.type === 'Image' && src.startsWith('sample/')) found.push({ path: at, kind: 'image' });
    else if (c.type === 'Embed' && src.startsWith('https://www.google.com/maps/embed?') && /[?&]pb=$/.test(src)) found.push({ path: at, kind: 'map' });
    walk(c, at);
  });
  walk(doc, []);
  return found;
}

/**
 * What the editor says when it will not publish with placeholders left (`what`: what it will not do,
 * in the screen's words: 公開, 予約, 公開を依頼). Nothing when nothing is left (no caller asks then).
 */
export function placeholderWords(found, what = words('patterns.placeholders.publish')) {
  const images = found.filter((f) => f.kind === 'image').length;
  const maps = found.filter((f) => f.kind === 'map').length;
  // Where the settings are on a phone: under the preview (editor.css, 900px and less).
  if (images > 0 && maps > 0) return words('patterns.placeholders.both', { images, maps, what });
  if (images > 0) return words('patterns.placeholders.images', { count: images, what });
  return maps > 0 ? words('patterns.placeholders.maps', { count: maps, what }) : '';
}
