// Editor prototype: preview, property panel and source side by side (R4, R5).
// The source text is the single state. Every GUI action parses it, applies one edit
// operation, saves with the lossless serializer and parses the result again.
// Spec: docs/design/editor.md.
import { createSourceFormat, SourceError, EditError } from '../source/js/source-format.mjs';
import { createRenderer } from '../source/js/render.mjs';
import { slotIndex, slotGuide, nearEdge, moveArgs, slotGuides, placeAfterDrop, placeWords, alignGuide, dropWords } from './slots.mjs';
import { inlineFromDom } from './inline-dom.mjs';
import { colorOf, markedThroughout, putMark, takeMark, touches } from './inline-marks.mjs';
import { createPageStore } from './store.mjs';
import { openServerPage } from './http-store.mjs';
import { addressOf, addressShown, cleanTitle, deletedWords, embedLabel, embedSrcFrom, embedTitleFrom, FOOTER, HEADER, isPart as isPartOf, LANG_WORDS, nameOfPath, nameWidth, NOT_FOUND, notFoundTemplate, PAGE_ID, partLang, partTemplate, postTemplate, readAddress, shownLater, titleHint, unsavedWords, youtubeEmbedFrom } from './posts-core.mjs';
import { base64Of, IMAGE_MAX, imageForUpload, uploadName } from './media.mjs';
import { currentAccount, enrollNeeded, goToEnroll, goToLogin, loginNeeded, offerSignIn, pingOf, showAccount, signedOut } from './session.mjs';
import { scheduleInEditor } from './operations-ui.mjs';
import { editionLine, editionOf, pinnedHref } from './edition-core.mjs';
import { choiceFor, linkChoices, OTHER } from './link-core.mjs';
import { defaultGroup, groupAfter, groupChoices, typeChoices } from './data-core.mjs';
import { choicesFromText, fieldAttrShown, fieldAttrWords, fieldKey, followedName, FORM_ATTRS, FORM_MENU, FORM_NAMES, FORM_PRESET_NAMES, FORM_TEMPLATES, FORM_VALUES, formClosedWords, freeName, isFormClosed, nameKeys, nameProblemWords, namesTaken, namesToMend, problemPath, readName, textFromChoices, thanksChoices, withOwnNames } from './forms-core.mjs';
import { imageSizeProps, imageSizeWords } from './media-core.mjs';
import { joinNext, joinPrevious, leaveList, listMarker, paragraphToList, removeEmptyItem, splitItem, withoutMarker } from './lists-core.mjs';
import { joinParagraphNext, joinParagraphPrevious } from './paragraphs-core.mjs';
import { blockOrder, canvasAction, chosenBlockWords, cutWords, EDGE_WORDS, movedWords, pasteRefusal, pasteTarget, step } from './keys-core.mjs';
import { backToSaved, lostSaveFound } from './save-core.mjs';
import { oneAtATime, seoState, seoTitleHint, seoTitleProblem, seoTitleValue } from './seo-core.mjs';

const fetchText = (p) => fetch(p).then((r) => {
  if (!r.ok) throw new Error(`${p}: ${r.status}`);
  return r.text();
});
const [schema, theme, baseCss, sample] = await Promise.all([
  fetchText('../source/schema.json').then(JSON.parse),
  // The site's theme when the server has one (rendering.md §4); serve.mjs has only the default.
  fetchText('../source/theme.json').catch(() => fetchText('../source/theme.default.json')).then(JSON.parse),
  fetchText('../source/render/base.css'),
  fetchText('sample/page.txt'),
]);
const sf = createSourceFormat(schema);
const renderer = createRenderer(schema, theme, baseCss);
const components = new Map(schema.components.map((c) => [c.name, c]));

const NAMES = {
  Section: 'セクション', Stack: 'グループ', Grid: 'グリッド', Heading: '見出し', Text: '文章', Button: 'ボタン', Image: '画像', Embed: '埋め込み（地図・動画）',
  Table: '表', Row: '行', HeaderCell: '見出しセル', Cell: 'セル', Nav: 'メニュー', NavLink: 'メニューの項目', Html: 'HTML', document: 'ページ',
  Collection: 'データ一覧', LangSwitch: '言語切り替え', SkipLink: '「本文へ移動」リンク',
  ...FORM_NAMES,
  // A divider, a quotation and a disclosure (rendering.md §7.17).
  Divider: '区切り線', Quote: '引用', Details: '折りたたみ',
  // The site's own parts (source-format.md §13).
  Part: '共通パーツ', Fill: '差し込み口',
  // A layout's own parts (classic-theme-import.md §3.7.2; wording.md §3.8).
  Content: '本文', PostTitle: '記事のタイトル', PostDate: '日付', PostTerms: '記事のカテゴリー・タグ', PostPager: '前後の記事',
  ListTitle: '一覧の見出し', PostList: '記事の一覧', RecentPosts: '最近の記事', TermList: 'カテゴリー・タグの一覧', Aside: 'サイドバー',
};
const ATTRS = {
  padding: '上下の余白', background: '背景色', width: 'コンテンツの幅', direction: '並べる向き', align: '揃え', justify: '並べる位置',
  gap: '間隔', wrap: '折り返し', columns: '列数', level: '見出しのレベル', size: '文字サイズ', href: 'リンク先',
  variant: 'ボタンの種類', src: '画像', alt: '代替テキスト（読み上げ用）', ratio: '縦横比', surface: '枠のスタイル', scope: '見出しの対象',
  'aria-label': 'メニューの名前（読み上げ用）', 'aria-current': '現在地の表示',
  tone: '文字色', tracking: '文字間隔', frame: '枠', target: 'リンクの開き方',
};
// Where one name means something else on a component (a picture's own size, not a layout width).
const ATTRS_OF = {
  Image: { width: '元の幅（px）', height: '元の高さ（px）', href: 'リンク先（空ならリンクなし）', loading: '読み込みのタイミング' },
  Embed: { src: '埋め込むアドレス', title: '説明（読み上げ用）' },
  // A list of things of a data type (data.md §4): their names, as types.json declares them.
  Collection: {
    type: '表示するデータの種類', group: '分類する項目（空なら分類しない）', level: '最上位の見出しレベル', view: '表示形式', switch: '分類の切り替え方',
    titles: '分類の見出し', frame: 'ロゴの枠', caption: '表のタイトル（表形式のときだけ）',
    narrow: 'スマホ表示での表の形', head: '表の見出し行の色', stripes: '表の縞模様', target: 'アドレス項目のリンクの開き方',
  },
  Table: { narrow: 'スマホ表示での形', head: '見出し行の色', stripes: '1 行おきに色を付ける' },
  // A menu that folds on a phone, and the page being shown marked by the server (rendering.md §7.13).
  Nav: { narrow: 'スマホ表示での形', current: '現在のページの表示' },
  // The language switch may leave out the page's own language (i18n.md §4).
  LangSwitch: { current: '現在の言語名' },
  Button: { width: 'ボタンの幅' },
  // A contact form and its fields (forms.md).
  ...FORM_ATTRS,
  Quote: { source: '出典（だれの言葉か・どこからか）', cite: '出典のアドレス（任意）' },
  Details: { summary: '見出し（押すと開く行）', open: '最初の状態' },
};
const VALUES = {
  vertical: '縦並び', horizontal: '横並び', start: '左・上寄せ', center: '中央', end: '右・下寄せ', stretch: '引き伸ばす', between: '両端揃え',
  true: 'する', false: 'しない', none: 'なし', subtle: '薄い色', primary: 'メインカラー', inverse: '濃い色', secondary: '控えめ',
  narrow: '狭い', normal: '標準', wide: '広い', full: '全幅', auto: '元のまま', sm: '小', md: '中', lg: '大',
  card: 'カード', notice: 'お知らせ枠', row: 'この行の見出し', col: 'この列の見出し', page: '現在地として目立たせる',
  // How a list of data is shown, and how its groups are switched (data.md §9.2).
  cards: 'カード', table: '表', logos: 'ロゴを並べる', links: '分類の見出しへのリンク', filter: '絞り込みボタン', tabs: 'タブ（分類ごとに表示）',
  // Looks for a site's own look (rendering.md §7.11, data.md §9.11).
  accent: '上に線のカード', xl: '特大（表示用）', muted: '控えめ', wider: 'もっと広い', outline: '枠線で囲む',
  'full-narrow': 'スマホ表示だけ全幅', stack: '項目名の下に内容を並べる', _blank: '新しいタブで開く', menu: '開閉するメニュー（プラグイン「メニューの開閉」）', list: '縦に並べる（開閉しない）', eager: 'すぐ読み込む（画面の最初に出る画像）', hidden: '表示しない（読み上げには残す）', square: '正方形（大きさはテーマ）',
};
// The theme's spacing steps (schema.tokens.space), in words rather than their token names.
const SPACE_WORDS = { none: 'なし', xs: 'ごく小さい', sm: '小', md: '中', lg: '大', xl: '特大', '2xl': '最大' };
// Words for a value on one attribute only, where the same value means something else elsewhere.
const VALUES_OF = { current: { auto: '公開のときに自動で付ける', hidden: '表示しない（ほかの言語へのリンクだけ）' }, open: { true: '開いた状態' } };
Object.assign(VALUES_OF, FORM_VALUES);
// A heading's or words' font, by the theme's slot (design.md §3), named with the font the slot has now.
ATTRS.font = 'フォント';
VALUES_OF.font = { body: '本文のフォント', heading: '見出しのフォント' };
// The theme's fonts in the preview and in those words (design.md §7): modules of their own, loaded so
// that a front which passes the editor's files one by one, and not these yet, leaves it as it was.
const fontsUi = await Promise.all([import('./design-core.mjs'), import('../source/js/fonts.mjs'), fetchText('../source/fonts.json')])
  .then(([ui, { createFonts }, list]) => {
    Object.assign(VALUES_OF.font, ui.fontValueWords(createFonts(JSON.parse(list)), theme));
    return ui;
  })
  .catch(() => null);
// The insert menu in groups and the patterns (docs/design/patterns.md): modules of their own, loaded so
// that a front which passes the editor's files one by one, and not these yet, leaves the menu as it was.
const insertUi = await Promise.all([import('./insert-menu.mjs'), import('./patterns.mjs')])
  .then(([menu, patterns]) => ({ menu, patterns }))
  .catch(() => null);
// The placeholder words the patterns and the starting pages leave (patterns.md §4.1), said before
// publishing: a module of its own, loaded the same way; without it, nothing is said.
const placeholderUi = await import('./placeholders-core.mjs').catch(() => null);
// The uploaded files to choose again (docs/design/media.md): a module of its own, loaded so that a front
// which passes the editor's files one by one, and not this one yet, leaves the fields as they were.
const mediaUi = await import('./media-library.mjs').catch(() => null);
// The layout check (docs/design/align.md §3): a module of its own, loaded the same way; without it the
// toolbar's button stays hidden.
const alignUi = await import('./align-core.mjs').catch(() => null);
// The site's own parts (docs/design/nocode-plugins.md §3): modules of their own, loaded the same way;
// without them a Part draws nothing in the preview, as before.
// The layouts (classic-theme-import.md §3.7.5): a module of its own, loaded the same way.
const layoutUi = await import('./layout-core.mjs').catch(() => null);
const partsUi = await Promise.all([import('./parts-core.mjs'), import('./parts-ui.mjs'), import('../source/js/parts.mjs')])
  .then(([core, ui, { createParts }]) => ({ core, ui, parts: createParts(schema) }))
  .catch(() => null);
const TEMPLATES = {
  Section: { type: 'Section', props: { padding: 'lg' }, children: [] },
  Stack: { type: 'Stack', props: { gap: 'md' }, children: [] },
  Grid: { type: 'Grid', props: { columns: '2', gap: 'md' }, children: [] },
  Heading: { type: 'Heading', props: { level: '2' }, children: [{ type: 'text', value: '見出し' }] },
  Text: { type: 'Text', props: {}, children: [{ type: 'text', value: '文章を入れてください。' }] },
  Button: { type: 'Button', props: { href: '/' }, children: [{ type: 'text', value: 'ボタン' }] },
  Image: { type: 'Image', props: { src: 'sample/coffee.svg', alt: '' } },
  // Stacks drawn as boxes, offered in the menu under names of their own.
  Card: { type: 'Stack', props: { gap: 'sm', surface: 'card' }, children: [
    { type: 'Heading', props: { level: '3' }, children: [{ type: 'text', value: '見出し' }] },
    { type: 'Text', props: {}, children: [{ type: 'text', value: '文章を入れてください。' }] },
  ] },
  Notice: { type: 'Stack', props: { gap: 'sm', surface: 'notice' }, children: [
    { type: 'Text', props: {}, children: [{ type: 'text', value: 'お知らせの文を入れてください。' }] },
  ] },
};
TEMPLATES.Embed = { type: 'Embed', props: { src: 'https://www.google.com/maps/embed?pb=', title: '地図' } };
// The language switch (i18n.md §4): offered on a site with languages only; the server fills it.
TEMPLATES.LangSwitch = { type: 'LangSwitch', props: {} };
// A link to the page's main part for keyboards (rendering.md §7.13): first in the header.
TEMPLATES.SkipLink = { type: 'SkipLink', props: {}, children: [{ type: 'text', value: '本文へ移動' }] };
// A table starts as two rows of a header cell and a cell (the most common: an outline of facts).
const headed = (head, body) => ({ type: 'Row', props: {}, children: [
  { type: 'HeaderCell', props: { scope: 'row' }, children: [{ type: 'text', value: head }] },
  { type: 'Cell', props: {}, children: [{ type: 'text', value: body }] },
] });
TEMPLATES.Table = { type: 'Table', props: {}, children: [headed('項目', '内容'), headed('項目', '内容')] };
TEMPLATES.Row = headed('項目', '内容'); // replaced by a row shaped like the table's last (rowLike)
TEMPLATES.HeaderCell = { type: 'HeaderCell', props: { scope: 'row' }, children: [{ type: 'text', value: '項目' }] };
TEMPLATES.Cell = { type: 'Cell', props: {}, children: [{ type: 'text', value: '内容' }] };
// A menu of links for a header or footer (rendering.md §7.6): three items to rename and point.
const navItem = (words) => ({ type: 'NavLink', props: { href: '/' }, children: [{ type: 'text', value: words }] });
// On a narrow screen one under the other, never a row that scrolls sideways (rendering.md §7.22).
TEMPLATES.Nav = { type: 'Nav', props: { 'aria-label': 'メインメニュー', narrow: 'list' }, children: [navItem('トップ'), navItem('項目'), navItem('項目')] };
TEMPLATES.NavLink = navItem('項目');
// The opening of a page (a hero): the page's title and what matters most on the main colour,
// with two buttons. Only parts there already are; the theme's colour does the rest.
TEMPLATES.Hero = { type: 'Section', props: { padding: 'lg', background: 'primary' }, children: [
  { type: 'Stack', props: { gap: 'md' }, children: [
    { type: 'Heading', props: { level: '1' }, children: [{ type: 'text', value: 'ページの題名' }] },
    { type: 'Text', props: {}, children: [{ type: 'text', value: 'いちばん伝えたいこと（日時・場所など）を書きます。' }] },
    { type: 'Stack', props: { direction: 'horizontal', gap: 'sm' }, children: [
      { type: 'Button', props: { href: '/' }, children: [{ type: 'text', value: 'くわしく見る' }] },
      { type: 'Button', props: { href: '/', variant: 'secondary' }, children: [{ type: 'text', value: 'ほかの案内' }] },
    ] },
  ] },
] };
const PRESET_NAMES = { Card: 'カード', Notice: 'お知らせ枠', Hero: 'ページの冒頭' };
// A divider, a quotation, a question and its answer, and a video (rendering.md §7.17). A video is
// added from its address (openVideoForm); its template only says where an Embed may stand.
TEMPLATES.Divider = { type: 'Divider', props: {} };
TEMPLATES.Quote = { type: 'Quote', props: {}, children: [{ type: 'Text', props: {}, children: [{ type: 'text', value: '引用する文を入れてください。' }] }] };
TEMPLATES.Details = { type: 'Details', props: { summary: '質問を入れてください' }, children: [{ type: 'Text', props: {}, children: [{ type: 'text', value: '答えを入れてください。' }] }] };
TEMPLATES.Video = { type: 'Embed', props: { title: 'YouTube の動画' } };
Object.assign(PRESET_NAMES, { Embed: '地図・埋め込み', Details: '折りたたみ（よくある質問）', Video: '動画（YouTube）' });
// A contact form and the blocks that go in one (forms.md).
Object.assign(TEMPLATES, FORM_TEMPLATES);
Object.assign(PRESET_NAMES, FORM_PRESET_NAMES);
// Lists (rendering.md §7.16): offered as bullets and as numbers, each starting with one item to write.
Object.assign(NAMES, { List: 'リスト', ListItem: 'リストの項目' });
ATTRS_OF.List = { ordered: '行頭の記号' };
VALUES_OF.ordered = { true: '番号（1. 2. 3.）' };
// What "no value" means where that is not plain (a list without `ordered` has bullets).
const NONE_OF = { ordered: '点（•）' };
const listItem = (words) => ({ type: 'ListItem', props: {}, children: [{ type: 'text', value: words }] });
TEMPLATES.BulletList = { type: 'List', props: {}, children: [listItem('項目')] };
TEMPLATES.NumberedList = { type: 'List', props: { ordered: 'true' }, children: [listItem('項目')] };
TEMPLATES.ListItem = listItem('項目');
Object.assign(PRESET_NAMES, { BulletList: '箇条書き', NumberedList: '番号つきリスト' });
const LEGACY_KEY = 'wge-editor-source'; // the single slot the prototype used before the page store
// The preview's marks (what is empty, a part, a layout, an Html box, the header and footer faded): in a
// layer, each !important, so that no plugin's styles hide them (plugins.md §12.3; the review of #263). A
// plugin cannot write a layer (Plugins::checkStyles takes @media alone), and an !important in a layer
// is stronger than one outside any (the cascade), as it is than all the site's own rules.
const PREVIEW_MARKS = `
@layer wge-marks {
.wge-edit-raw { padding: 12px !important; border: 1px dashed currentColor !important; font: 12px ui-monospace, monospace !important; opacity: 0.7 !important; }
.wge-section:empty, .wge-stack:empty, .wge-grid:empty { outline: 1px dashed #9aa3ad !important; outline-offset: -4px !important; }
.wge-table tr:empty { outline: 1px dashed #9aa3ad !important; outline-offset: -2px !important; }
[data-wge-part] { position: relative !important; }
[data-wge-part] > * { opacity: 0.55 !important; }
[data-wge-part]::after { content: attr(data-wge-part) !important; position: absolute !important; top: 4px !important; right: 6px !important; padding: 1px 6px !important; border-radius: 4px !important; background: #5f6368 !important; color: #fff !important; font: 11px/1.6 system-ui, sans-serif !important; }
[data-wge-part-at] { outline: 1px dashed #7b8794 !important; outline-offset: 3px !important; }
.wge-edit-part { color: #8a1c1c !important; }
.wge-in-layout { position: relative !important; }
.wge-in-layout::after { content: attr(data-wge-layout) !important; position: absolute !important; top: 4px !important; right: 6px !important; z-index: 1 !important; padding: 1px 6px !important; border-radius: 4px !important; background: #5f6368 !important; color: #fff !important; font: 11px/1.6 system-ui, sans-serif !important; }
.wge-in-layout > :not(:has(.wge-layout-content)):not(.wge-layout-content),
.wge-in-layout :has(.wge-layout-content) > :not(:has(.wge-layout-content)):not(.wge-layout-content) { opacity: 0.55 !important; }
.wge-layout-content { outline: 1px dashed #9aa3ad !important; outline-offset: 2px !important; }
.wge-quote:empty { outline: 1px dashed #9aa3ad !important; outline-offset: -4px !important; }
div.wge-details:not(:has(> [data-wge-path]))::after { content: "" !important; display: block !important; height: 36px !important; margin-block-end: 8px !important; outline: 1px dashed #9aa3ad !important; }
.wge-list:empty { outline: 1px dashed #9aa3ad !important; outline-offset: -4px !important; }
}
`;
const PREVIEW_CSS = `
[data-wge-path] { cursor: grab; }
.wge-section:empty, .wge-stack:empty, .wge-grid:empty { min-height: 48px; }
.wge-heading, .wge-text, .wge-button, .wge-skip-link { cursor: text; }
/* A skip link is out of sight on the page until it has the keyboard; here it is shown to be edited. */
.wge-skip-link[data-wge-path] { position: static; display: inline-block; transform: none; }
[contenteditable] { outline: none; cursor: text; }
.wge-text:empty, .wge-heading:empty { min-height: 1.5em; }
/* An empty row or cell keeps room to click on. */
.wge-table tr:empty { height: 2em; }
.wge-table :is(th, td):empty { min-width: 3em; height: 1.7em; }
/* The site's header and footer around a page (site.md §6): shown as they are published, faded,
   and not chosen by a click (they have no data-wge-path); they are edited on pages of their own.
   A Part in the page (nocode-plugins.md §3.1): its part drawn with a dashed line around, its slots
   written in where they are. One that cannot be drawn is a frame with why. A page in its layout
   (classic-theme-import.md §3.7.5): the layout faded around the page, with its name as the header's
   has; what is outside the page is not chosen by a click (it has no path). Their marks: PREVIEW_MARKS. */
[data-wge-part-at] [data-wge-slot], [data-wge-part-at][data-wge-slot] { cursor: text; }
/* Room above the first block for the toolbar of the selected block (placeBlockbar): the toolbar
   is about 35px tall and stands 6px off, 4px from the edge. A section at the very top needs it all. */
body { padding-top: 48px; }
/* A divider is 1px: 8px around it take a click too, the page's room unchanged (rendering.md §7.17). */
.wge-divider[data-wge-path] { position: relative; overflow: visible; }
.wge-divider[data-wge-path]::after { content: ""; position: absolute; inset: -8px; }
/* An empty quotation, and an empty disclosure under its question, keep room to drop into; a
   disclosure is shown open to be written in. */
.wge-quote:empty { min-height: 48px; }
div.wge-details > .wge-details-summary::before { transform: rotate(45deg); }
/* A list's items are written in where they are clicked; an empty list or item keeps room to click on. */
.wge-list > li { cursor: text; }
.wge-list:empty { min-height: 48px; }
.wge-list > li:empty { min-height: 1.5em; }
${PREVIEW_MARKS}`;

const $ = (id) => document.getElementById(id);
const frame = $('preview');
const frameWrap = $('frame-wrap');
const overlay = $('overlay');
const textarea = $('source');
const backdrop = $('backdrop');

const state = {
  source: '',
  doc: null,
  sourceError: null,
  selected: null,
  hover: null,
  insertAt: null, // { parent, index, guide } of the insertion point under the pointer
  editing: null, // { path, el } while a block is edited in place in the preview
  cut: null, // { path, source } of a block cut with Ctrl+X, until it is pasted (editor-ux.md §4.3)
  undo: [],
  redo: [],
};

// ------------------------------------------------------------------ helpers

const pathKey = (p) => p.join('.');
const parsePath = (s) => (s === '' ? [] : s.split('.').map(Number));
const samePath = (a, b) => a && b && a.length === b.length && a.every((v, i) => v === b[i]);
const isPrefix = (prefix, p) => prefix.length <= p.length && prefix.every((v, i) => p[i] === v);

function nodeAt(doc, path) {
  let n = doc;
  for (const i of path) {
    if (!n?.children || i >= n.children.length) return null;
    n = n.children[i];
  }
  return n;
}
const kindOf = (node) => (node.type === 'document' ? 'container' : components.get(node.type)?.kind);
const axisOf = (node) => (node.type === 'Grid' || node.type === 'Row' || (node.type === 'Stack' && node.props.direction === 'horizontal') ? 'flow' : 'vertical');
const range = (from, to) => Array.from({ length: Math.max(0, to - from) }, (_, i) => from + i);
// A block's own children in the preview: a table's rows stand in the <tbody> the renderer writes,
// and a quotation's paragraphs in the <blockquote> of its <figure> when it has a source. A Part drawn
// as several blocks (its part's) has its path on each: it counts once, by its first.
const childBlocks = (el) => {
  const seen = new Set();
  return [...(el.matches('table') && el.tBodies[0] ? el.tBodies[0] : el.matches('figure') ? el.querySelector(':scope > blockquote') ?? el : el).children]
    .filter((c) => c.matches('[data-wge-path]') && !seen.has(c.dataset.wgePath) && seen.add(c.dataset.wgePath));
};

// `actions` ({ label, run } or a list of them) adds buttons after the message, such as "元に戻す".
function status(message, tone = '', actions = []) {
  const el = $('status');
  el.textContent = message;
  el.className = `status ${tone}`;
  $('status-actions').replaceChildren(...[actions].flat().map((a) => button(a.label, () => {
    status('');
    a.run();
  })));
}

// `field` ({ name, words }): a value refused from a field of the settings is said by the field's name on
// the screen, not by the source's attribute ("src には…" → "「埋め込むアドレス」には…").
function describeError(e, field = null) {
  if (e instanceof SourceError) return `${e.line} 行 ${e.column} 列: ${e.message.replace(/^\S+ \(\d+:\d+\) /, '')}`;
  if (e instanceof EditError) {
    const words = e.message.replace(/^E_\w+ /, '');
    return field && words.startsWith(`${field.name} `) ? `「${field.words}」${words.slice(field.name.length + 1)}` : words;
  }
  return String(e?.message ?? e);
}

// Lines removed and added between two sources, as a line diff would count them,
// for the "1 change = a few lines" check (R4). LCS over the part that differs.
function changedLines(before, after) {
  const a = before.split('\n');
  const b = after.split('\n');
  let p = 0;
  while (p < a.length && p < b.length && a[p] === b[p]) p++;
  let s = 0;
  while (s < a.length - p && s < b.length - p && a[a.length - 1 - s] === b[b.length - 1 - s]) s++;
  const x = a.slice(p, a.length - s);
  const y = b.slice(p, b.length - s);
  let common = 0;
  if (x.length * y.length <= 4_000_000) {
    let prev = new Array(y.length + 1).fill(0);
    for (let i = 1; i <= x.length; i++) {
      const row = new Array(y.length + 1).fill(0);
      for (let j = 1; j <= y.length; j++) row[j] = x[i - 1] === y[j - 1] ? prev[j - 1] + 1 : Math.max(prev[j], row[j - 1]);
      prev = row;
    }
    common = prev[y.length];
  }
  return { first: p + 1, removed: x.length - common, added: y.length - common };
}

function showDiff(before, after) {
  const el = $('diff');
  if (before === after) {
    el.textContent = '';
    return;
  }
  const d = changedLines(before, after);
  el.textContent = `前の操作の差分: −${d.removed} 行 +${d.added} 行（${d.first} 行目から）`;
}

// ------------------------------------------------------------------- state

// Replaces the source. `fromGui` also rewrites the textarea; typing in it does not.
function commit(source, { fromGui = false, select } = {}) {
  const before = state.source;
  if (source === before) return;
  state.undo.push(before);
  state.redo = [];
  setSource(source, { fromGui, select });
  showDiff(before, source);
}

function setSource(source, { fromGui = true, select } = {}) {
  if (fromGui) cancelTyping();
  state.source = source;
  state.doc = sf.parse(source);
  state.sourceError = null;
  if (select !== undefined) state.selected = select;
  // The selection must still be a block: undoing a list made from a paragraph leaves its item's path
  // pointing at the paragraph's words.
  if (state.selected && !components.has(nodeAt(state.doc, state.selected)?.type)) state.selected = null;
  if (fromGui) textarea.value = source;
  if (source !== saving.savedSource) scheduleSave();
  // Back to the text saved (undone after a refusal for what it held, such as a layout without its
  // Content): nothing refused is waiting any more.
  else if (saving.failed === 'refused' && saving.closed !== null && saving.closed !== undefined) {
    Object.assign(saving, { failed: null, closed: null });
    showSaveState(restingSaveState());
  }
  render();
}

// Runs one edit operation on a fresh parse of the current source. `field`: see describeError.
function apply(op, select, field = null) {
  // Typing not yet read (within the debounce) goes in first, so the GUI never overwrites it.
  if (textarea.value !== state.source) flushTyping();
  if (state.sourceError) {
    status('ソースにエラーがあります。修正してから操作してください', 'error');
    return false;
  }
  try {
    const doc = sf.parse(state.source);
    op(doc);
    const expected = JSON.stringify(sf.toJSON(doc));
    const out = sf.serialize(doc);
    // The saved text must read back as the edited tree; stop loudly if it does not.
    if (JSON.stringify(sf.toJSON(sf.parse(out))) !== expected) throw new Error('保存したソースを読み直すと内容が変わりました（不具合です）');
    commit(out, { fromGui: true, select });
    status('');
    return true;
  } catch (e) {
    status(describeError(e, field), 'error');
    return false;
  }
}

function undo() {
  if (state.undo.length === 0) return;
  const prev = state.undo.pop();
  state.redo.push(state.source);
  showDiff(state.source, prev);
  setSource(prev);
}

function redo() {
  if (state.redo.length === 0) return;
  const next = state.redo.pop();
  state.undo.push(state.source);
  showDiff(state.source, next);
  setSource(next);
}

// ----------------------------------------------------------------- preview

let previewScroll = 0;

function render() {
  // Rendering replaces the preview document; anything still being typed there is gone.
  state.editing = null;
  overlay.classList.remove('editing');
  frameWrap.classList.toggle('stale', Boolean(state.sourceError));
  previewScroll = frame.contentWindow?.scrollY ?? previewScroll;
  // Inert: an embed or Html in the header or footer is a frame here, never loaded (rendering.md §7.2).
  // A Part in them is drawn as the site has it (lenient, as the server writes them); one that cannot
  // be leaves the header or footer out of the preview rather than the page.
  const around = (doc) => {
    try {
      return renderer.renderFragment(doc, '  ', { inert: true, collectionLabel, langSwitchLabel: langSwitchLabel(), embedLabel, ...(partsRead ? { parts: partDefs, partsLenient: true } : {}) });
    } catch {
      return '';
    }
  };
  // The part's name goes into an attribute: escaped, whatever its words (admin-english.md §3.1).
  const part = (tag, cls, doc, label) => (doc ? `<${tag} class="${cls}" data-wge-part="${escapeHtml(label)}">\n${around(doc)}</${tag}>` : '');
  // A page in another language is previewed in it, with that language's parts, or the main ones
  // until its own are published (i18n.md §5).
  const list = siteMode ? 'ページ' : '記事';
  const shared = (lang) => (siteLangs.length < 2 ? `全ページ共通。${list}一覧から編集します`
    : lang === pageLang ? `${LANG_WORDS[lang]}のページに共通。${list}一覧から編集します`
      : `${LANG_WORDS[lang]}のもの。${LANG_WORDS[pageLang]}のものを公開するまで表示されます。${list}一覧から編集します`);
  frame.srcdoc = [
    `<!doctype html><html lang="${pageLang}"><head><meta charset="utf-8">`,
    // The theme's fonts, as the published pages load them (design.md §7); checked once loaded.
    fontsUi?.fontLinks(theme) ?? '',
    // The layouts' styles too (rendering.md §7.21): a layout, or a page drawn in one, looks as published.
    `<style>${renderer.stylesheet({ forms: true, layout: true, plugins: pluginStyles })}${PREVIEW_CSS}</style></head><body>`,
    part('header', 'wge-site-header', siteParts.header, `ヘッダー（${shared(siteParts.headerLang)}）`),
    ...mainHtml(),
    part('footer', 'wge-site-footer', siteParts.footer, `フッター（${shared(siteParts.footerLang)}）`),
    '</body></html>',
  ].join('\n');
  renderProps();
  renderBackdrop();
  renderLayoutCheck();
  $('undo').disabled = state.undo.length === 0;
  $('redo').disabled = state.redo.length === 0;
}

// The page's own preview in <main>: in its layout when it has one (classic-theme-import.md §3.7.5), the
// layout drawn faded around it with sample values and the page where the layout's Content is. The
// page's blocks keep their own paths (the box they stand in has the page's, ""); nothing of the layout
// is chosen by a click. A layout open itself shows its frames with sample values.
function mainHtml() {
  const options = { annotate: true, collectionLabel, langSwitchLabel: langSwitchLabel(), lang: pageLang, embedLabel, ...(partsRead ? { parts: partDefs, partLabel } : {}) };
  if (layoutOpen) {
    return ['<main class="wge-page" data-wge-path="">', renderer.renderFragment(state.doc, '  ', { ...options, layoutLabel: (type, props) => layoutUi.frameWords(type, props, { kind: layoutOpen.kind, blogTitle }) }), '</main>'];
  }
  const page = renderer.renderFragment(state.doc, '    ', options);
  if (!pageLayout || state.sourceError) return ['<main class="wge-page" data-wge-path="">', page, '</main>'];
  // A post's title is the layout's (PostTitle): its heading 1 of the same words is not drawn in the words.
  const title = postInSite ? layoutUi.postTitleShown(sf.toJSON(state.doc), cleanTitle($('page-title').value) ?? '') : null;
  // Its date as the date field has it; the rest (categories, the posts next to it) as samples.
  const day = postInSite && /^\d{4}-\d{2}-\d{2}$/.test($('page-date').value) ? $('page-date').value.split('-').map(Number) : null;
  const date = day ? `${day[0]}年${day[1]}月${day[2]}日` : null;
  const words = (type, props) => (type === 'PostTitle' && title ? title.words : layoutUi.frameWords(type, props, { kind: pageLayout.kind, blogTitle, date }));
  let around;
  try {
    around = renderer.renderFragment(pageLayout.doc, '  ', { inert: true, collectionLabel, langSwitchLabel: langSwitchLabel(), lang: pageLang, embedLabel, layoutLabel: words, ...(partsRead ? { parts: partDefs, partsLenient: true } : {}), contentHtml: `<div class="wge-layout-content" data-wge-path="">\n${page}  </div>` });
  } catch {
    return ['<main class="wge-page" data-wge-path="">', page, '</main>'];
  }
  const hide = title?.hidden ? `<style>[data-wge-path="${pathKey(title.hidden)}"] { display: none; }</style>` : '';
  return [hide, `<main class="wge-page wge-in-layout" data-wge-layout="${pageLayout.label}">`, around, '</main>'];
}

// The site's published header and footer, drawn around a page in the preview as every page
// carries them (site.md §5). Read once when the editor opens; none for the parts themselves.
let siteParts = { header: null, footer: null, headerLang: null, footerLang: null };

// The site's own parts (nocode-plugins.md §3): their rows by name (parts-core.mjs userPartsFrom), and
// the published ones' definitions, which the preview draws each Part with. Read with the header and
// footer, and again after a part is saved here.
let partRows = new Map();
let partDefs = new Map();
// Whether making parts is offered here (parts-core.mjs partsOffered), and whether the page open is one.
let partsOn = false;
let userPartOpen = false;
const partLabelOf = (name) => partRows.get(name)?.label ?? name;
// The words in the frame of a Part that cannot be drawn.
function partLabel(name, code) {
  const row = partRows.get(name);
  const why = code === 'part-missing' ? (row && !row.published ? 'まだ公開していません。公開すると、ここに表示されます' : 'ありません（削除されたか、名前が違います）。このままでは公開できません')
    : code === 'part-fill' ? '差し込み口に入れられない内容があります。選んで、右の「元の内容に戻す」で戻してください'
      : code === 'part-too-large' ? '大きすぎて表示できません' : '使えません（共通パーツの中身を確認してください）';
  return `共通パーツ「${partLabelOf(name)}」：${why}`;
}
// Until the list is read, the preview is drawn without parts (a Part draws nothing, as before): never
// "no such part" for one that is there.
let partsRead = false;
// Raw HTML of admins (rendering.md §7.23): the contents of this page's Html an admin trusted to go out as
// written; null where the server does not offer it (the operator did not allow it, a part, a header…).
let rawTrusted = null;
// The plugins' styles the preview ends its stylesheet with (readUserParts); null: none.
let pluginStyles = null;
function readUserParts(res) {
  // The styles of the plugins that are on, as the site's style.css ends with them (plugins.md §12.3):
  // the preview draws with them. Each {id, css}, as the server checked them (the renderer checks again).
  if (res?.ok === true) {
    const styles = Array.isArray(res.pluginStyles) ? res.pluginStyles : [];
    pluginStyles = styles.every((s) => s !== null && typeof s === 'object' && Object.keys(s).join(',') === 'id,css' && typeof s.id === 'string' && typeof s.css === 'string') && styles.length > 0 ? styles : null;
  }
  if (!partsUi || res?.ok !== true) return;
  partsRead = true;
  // The site's own and those of the plugins that are on (nocode-plugins.md §4.5): placed alike.
  partRows = partsUi.core.allPartsFrom(res);
  partDefs = new Map();
  for (const [name, row] of partRows) {
    if (!row.published || row.source === null) continue;
    try {
      partDefs.set(name, sf.parse(row.source));
    } catch {
      // Not read here: drawn as a frame, and refused when published, as the server would.
    }
  }
  partsOn = siteMode && serverMode && !userPartOpen && partsUi.core.partsOffered(ping, res);
}

// The layouts (classic-theme-import.md §3.7.5): the one open ({kind, lang}), or the published one the
// page open is drawn in ({id, kind, doc, label}) and the one it would be (for 「レイアウトを使わない」),
// and whether the page is set to use none (its meta's layout).
let layoutOpen = null;
let pageLayout = null;
let layoutOfPage = null;
let layoutNone = false;
function readLayouts(res) {
  if (!layoutUi || !siteMode || res?.ok !== true || layoutOpen || userPartOpen || isPart(pageId) || pageId === NOT_FOUND) return;
  const live = new Map((Array.isArray(res.layouts) ? res.layouts : []).filter((l) => l?.published === true && typeof l.source === 'string').map((l) => [l.id, l.source]));
  const main = siteLangs[0] ?? null;
  const lang = siteLangs.length > 1 && pageLang !== main ? pageLang : null;
  layoutOfPage = layoutUi.layoutFor({ id: pageId, post: postInSite, lang, top: pageId === 'top' || translationOf === 'top' }, new Set(live.keys()));
  pageLayout = null;
  if (layoutOfPage === null || layoutNone) return;
  try {
    const of = layoutUi.layoutOf(layoutOfPage);
    const name = layoutUi.layoutTitle(of.kind, of.lang ? LANG_WORDS[of.lang] ?? of.lang : null);
    pageLayout = { id: layoutOfPage, kind: of.kind, doc: sf.parse(live.get(layoutOfPage)), label: `${name}。ページ一覧の「共通パーツ」から編集します` };
  } catch {
    // Not read here: the page is drawn without it.
  }
}

// 「レイアウトを使わない」 (§8.3 の 3): kept with the page's title, date or address (POST …/meta).
async function saveLayoutChoice(none) {
  const body = { title: cleanTitle($('page-title').value) ?? '', description: descriptionValue(), layout: none ? 'none' : 'auto' };
  if (postInSite) body.date = $('page-date').value;
  else if (sitePaths.path !== null) body.path = sitePaths.path;
  const res = await postJson(`../api/pages/${pageId}/meta`, body);
  if (!res.ok) {
    status(serverMessage(res, 'レイアウトの設定を保存できませんでした'), 'error');
    propsKey = null;
    renderProps();
    return;
  }
  layoutNone = none;
  readLayouts(await siteList());
  propsKey = null;
  render();
  const what = postInSite ? 'この記事' : 'このページ';
  status(none ? `${what}はレイアウトを使わず、今の決まった見た目で表示します${saving.publishedSource !== null ? '。公開中のページにも反映しました' : ''}` : `${what}をレイアウトに入れて表示します${saving.publishedSource !== null ? '。公開中のページにも反映しました' : ''}`, 'ok');
}

// The list of pages, read once when the editor opens (the parts and a translation's original).
const siteList = () => fetch('../api/pages', { cache: 'no-store' }).then((r) => r.json()).catch(() => null);

// The site's pages to choose a link's address from (site.md §6.2): read when the editor opens and
// again when the link box opens. Null until read, and for a blog alone: the address is typed then.
let linkChoicesNow = null;
// The list as read with them: the pages a form may show after sending (forms.md §5.1). Null as above.
let siteListNow = null;
async function loadLinkChoices() {
  if (!siteMode || !serverMode) return;
  const res = await siteList();
  const choices = linkChoices(res, siteLangs);
  if (choices === null) return;
  const changed = JSON.stringify(choices) !== JSON.stringify(linkChoicesNow)
    || JSON.stringify(thanksChoices(res, siteLangs)) !== JSON.stringify(thanksChoices(siteListNow, siteLangs));
  linkChoicesNow = choices;
  siteListNow = res;
  // The panel shows them at once, unless one is working in it (rebuilding it would take the field away).
  if (changed && !$('props').contains(document.activeElement)) {
    propsKey = null;
    renderProps();
  }
}

// The published source of a part in the list, or null.
const partSource = (res, id) => {
  const source = res?.parts?.find?.((p) => p.id === id)?.source;
  return typeof source === 'string' ? source : null;
};

async function loadSiteParts() {
  const res = await siteList();
  readUserParts(res);
  // A part's own page is drawn alone: it goes where pages put it, with their header and footer.
  if (userPartOpen) {
    propsKey = null;
    if (!state.editing) render();
    return;
  }
  const of = (id) => {
    const source = partSource(res, id);
    if (source === null) return null;
    try {
      return sf.parse(source);
    } catch {
      return null;
    }
  };
  // A page in another language has that language's parts once published, else the main ones.
  const main = siteLangs[0] ?? 'ja';
  const pick = (part) => {
    const own = pageLang !== main ? of(`${part}-${pageLang}`) : null;
    return own ? [own, pageLang] : [of(part), main];
  };
  const [header, headerLang] = pick(HEADER);
  const [footer, footerLang] = pick(FOOTER);
  siteParts = { header, footer, headerLang, footerLang };
  // The page's layout, drawn around it (classic-theme-import.md §3.7.5).
  readLayouts(res);
  if (translationOf) showOriginal(res);
  // Never while writing: rendering would drop what is being typed. The next render draws them.
  // The panel offers to save a block as a part once the list says it may (propsKey: drawn again).
  propsKey = null;
  // The plugins' styles too: the page drawn again with them (plugins.md §12.3).
  if ((siteParts.header || siteParts.footer || partRows.size > 0 || pageLayout || pluginStyles !== null) && !state.editing) render();
  else if (!state.editing) renderProps();
}

// The line under the toolbar of a translation (i18n.md §8): its original, opened by its title, and
// whether the original has published a newer version since.
function showOriginal(res) {
  const pages = [...(Array.isArray(res?.pages) ? res.pages : []), ...(Array.isArray(res?.sitePages) ? res.sitePages : [])];
  const original = pages.find((p) => p.id === translationOf);
  const of = $('lang-bar-of');
  of.replaceChildren(`${LANG_WORDS[pageLang] ?? pageLang}版です。`);
  if (original) {
    const a = document.createElement('a');
    a.href = `index.html#p=${original.id}`;
    a.textContent = original.title;
    of.append(`元のページ（${LANG_WORDS[original.lang] ?? original.lang}）：`, a);
  } else {
    of.append(`元のページ（${translationOf}）は削除されています。`);
  }
  $('lang-bar').hidden = false;
}

// Runs once after the next preview load, to continue an action on the new document.
let afterLoad = null;

// The answer of /api/ping, once read at start-up (null: none). Whether the font line may show waits
// for it, so it is known before the line is decided, whichever comes first.
let pingRead;
const pinged = new Promise((done) => {
  pingRead = done;
});

frame.addEventListener('load', () => {
  frame.contentWindow.scrollTo(0, previewScroll);
  watchPreview(previewDoc());
  drawOverlay();
  const next = afterLoad;
  afterLoad = null;
  next?.();
  checkFonts(previewDoc());
});

// When the theme's fonts could not be loaded (no network, a server's CSP), the preview is in the
// device's fonts: a line under the toolbar says so while it is. Not where the roles are not known
// (behind a front, design.md §7.3): nothing is asked or said there.
async function checkFonts(doc) {
  if (!doc || !fontsUi) return;
  if (!fontsUi.fontsLineWanted(await pinged)) return;
  const ok = await fontsUi.fontsLoaded(doc);
  if (doc !== previewDoc()) return; // drawn again meanwhile: that load asks again
  $('font-bar').textContent = ok ? '' : fontsUi.FONTS_FAILED;
  $('font-bar').hidden = ok;
}

const previewDoc = () => frame.contentDocument;
const elementFor = (path) => previewDoc()?.querySelector(`[data-wge-path="${pathKey(path)}"]`) ?? null;

function addBox(cls, rect, text) {
  const el = document.createElement('div');
  el.className = `box ${cls}`;
  Object.assign(el.style, { left: `${rect.left}px`, top: `${rect.top}px`, width: `${rect.width}px`, height: `${rect.height}px` });
  if (text) el.textContent = text;
  overlay.append(el);
  return el;
}

function addGuide(g, cls = '') {
  const line = document.createElement('div');
  const vertical = g.x1 === g.x2;
  line.className = `guide ${cls} ${vertical ? 'v' : 'h'}`;
  Object.assign(line.style, vertical
    ? { left: `${g.x1 - 1.5}px`, top: `${g.y1}px`, width: '3px', height: `${g.y2 - g.y1}px` }
    : { left: `${g.x1}px`, top: `${g.y1 - 1.5}px`, width: `${g.x2 - g.x1}px`, height: '3px' });
  overlay.append(line);
}

function drawOverlay(drag = null) {
  overlay.replaceChildren();
  placeBlockbar(drag ? null : state.selected && elementFor(state.selected));
  placeInsertPoint(drag || state.editing ? null : state.insertAt);
  if (drag) {
    if (drag.target) {
      addBox('target', drag.target.rect);
      // Every slot faintly and the group's alignment dashed, under the slot it snaps to (align.md §2).
      for (const g of drag.hints?.slots ?? []) addGuide(g, 'slot');
      for (const g of drag.hints?.lines ?? []) addGuide(g, 'align');
      addGuide(drag.target.guide);
    }
    const ghost = document.createElement('div');
    ghost.className = 'ghost';
    ghost.textContent = drag.target ? drag.hints?.words ?? `${NAMES[drag.type]} → ${NAMES[drag.target.type]}の ${drag.target.slot + 1} 番目` : `${NAMES[drag.type]}（ここには置けません）`;
    Object.assign(ghost.style, { left: `${drag.point.x}px`, top: `${drag.point.y}px` });
    overlay.append(ghost);
    // The words stay in the preview: near its right edge they go to the pointer's left.
    const over = drag.point.x + 12 + ghost.offsetWidth - (overlay.clientWidth - 4);
    if (over > 0) ghost.style.left = `${Math.max(-8, drag.point.x - over)}px`;
    return;
  }
  if (state.hover && !samePath(state.hover, state.selected)) {
    const el = elementFor(state.hover);
    if (el) addBox('hover', el.getBoundingClientRect());
  }
  // A block cut with Ctrl+X, while the page is as it was cut (editor-ux.md §4.3).
  if (state.cut && state.cut.source === state.source) {
    const el = elementFor(state.cut.path);
    if (el) addBox('cut', el.getBoundingClientRect());
  }
  if (state.selected) {
    const el = elementFor(state.selected);
    if (el) addBox('selected', el.getBoundingClientRect());
  }
  if (state.insertAt && !state.editing) addGuide(state.insertAt.guide, 'insert');
}

// -------------------------------------------------- pointer: select and drag

function hitPath(point) {
  const el = previewDoc()?.elementFromPoint(point.x, point.y)?.closest('[data-wge-path]');
  return el ? parsePath(el.dataset.wgePath) : null;
}

// The deepest container under the pointer that can take `from`, with the slot to insert at.
function dropTarget(from, point) {
  const stack = previewDoc().elementsFromPoint(point.x, point.y);
  let containerEl = stack.find((el) => {
    if (!el.matches('[data-wge-path]')) return false;
    const path = parsePath(el.dataset.wgePath);
    const node = nodeAt(state.doc, path);
    // A Part holds its Fills only: nothing is dropped or added in it (its part's blocks are not the page's).
    if (!node || kindOf(node) !== 'container' || node.type === 'Part' || isPrefix(from, path)) return false;
    // A dragged block goes only where it may stand (a cell in a row, a row in a table).
    if (from !== NO_SOURCE && !placeable(node.type, nodeAt(state.doc, from)?.type)) return false;
    if (path.length === 0) return true;
    return !nearEdge(axisOf(nodeAt(state.doc, path.slice(0, -1))), el.getBoundingClientRect(), point);
  });
  // The page itself (in its layout, the box where the layout's Content is).
  containerEl ??= previewDoc().querySelector('[data-wge-path=""]');
  const parent = parsePath(containerEl.dataset.wgePath);
  const node = nodeAt(state.doc, parent);
  const kids = childBlocks(containerEl);
  const rects = kids.map((el) => el.getBoundingClientRect());
  const axis = axisOf(node);
  const k = slotIndex(axis, rects, point);
  const index = k < kids.length ? parsePath(kids[k].dataset.wgePath).at(-1) : node.children.length;
  const rect = containerEl.getBoundingClientRect();
  // A disclosure's children go under its question's line (rendering.md §7.17): so does the line
  // that shows where, when it has none yet.
  const head = containerEl.querySelector(':scope > .wge-details-summary')?.getBoundingClientRect();
  const area = head ? { left: rect.left, right: rect.right, top: head.bottom, bottom: rect.bottom } : rect;
  return { parent, index, slot: k, type: node.type, rect, guide: slotGuide(axis, area, rects, k), el: containerEl, kids, rects, axis, area };
}

// What a drag shows besides the box and the line (align.md §2): every slot of the box, the line its
// group lines blocks up on, and where the block will be, in words.
function dragHints(from, t) {
  const node = nodeAt(state.doc, t.parent);
  const props = node.props ?? {};
  const cs = t.el.ownerDocument.defaultView.getComputedStyle(t.el);
  const px = (v) => parseFloat(v) || 0;
  const room = {
    left: t.rect.left + px(cs.borderLeftWidth) + px(cs.paddingLeft),
    right: t.rect.right - px(cs.borderRightWidth) - px(cs.paddingRight),
    top: t.rect.top + px(cs.borderTopWidth) + px(cs.paddingTop),
    bottom: t.rect.bottom - px(cs.borderBottomWidth) - px(cs.paddingBottom),
  };
  const align = alignGuide(node.type, props, room);
  const self = t.kids.findIndex((el) => el.dataset.wgePath === pathKey(from));
  // A grid's rows and columns as shown: one column on a phone's width, whatever its own number.
  const shown = node.type === 'Grid' ? { columns: String(cs.gridTemplateColumns.split(' ').filter(Boolean).length || props.columns) } : props;
  const words = dropWords({
    name: blockName(nodeAt(state.doc, from)),
    container: blockName(node),
    align: align.words,
    place: placeWords(node.type, shown, placeAfterDrop(t.slot, self)),
    stays: Boolean(moveArgs(from, t.parent, t.index).noop),
  });
  return { slots: slotGuides(t.axis, t.area, t.rects), lines: align.lines, words };
}

// A block as the drag and the layout check name it: a card or a notice by its look, a row by its direction.
function blockName(node) {
  if (!node) return '';
  if (node.type === 'Stack') {
    if (node.props?.surface === 'card' || node.props?.surface === 'accent') return PRESET_NAMES.Card;
    if (node.props?.surface === 'notice') return PRESET_NAMES.Notice;
    if (node.props?.direction === 'horizontal') return '横並びのグループ';
  }
  return NAMES[node.type] ?? node.type;
}

let pointer = null;

// Pointer position in preview coordinates; the overlay covers the iframe exactly.
function overlayPoint(e) {
  const r = overlay.getBoundingClientRect();
  return { x: e.clientX - r.left, y: e.clientY - r.top };
}

overlay.addEventListener('pointerdown', (e) => {
  if (e.button !== 0 || state.sourceError) return;
  const point = overlayPoint(e);
  const path = hitPath(point);
  const node = path && nodeAt(state.doc, path);
  // A slot of words in a Part is written where it is clicked too (nocode-plugins.md §3.1): what is
  // typed goes in the Part's Fill when the writing ends.
  const slot = node?.type === 'Part' ? textSlotAt(path, previewDoc()?.elementFromPoint(point.x, point.y)) : null;
  if (slot) {
    e.preventDefault();
    selectSlot(path, slot, point, { holdOverlay: true });
    if (state.editing) {
      pointer = { textSelect: true, id: e.pointerId };
      overlay.setPointerCapture(e.pointerId);
    }
    return;
  }
  // Text is written where it is clicked (U1, plan A): the caret goes down at once and a
  // drag selects text. Text blocks move only by the handle of the block toolbar.
  if (node && kindOf(node) === 'text') {
    e.preventDefault(); // keeps the focus that startEditing puts in the preview
    select(path, point, { holdOverlay: true });
    if (state.editing) {
      pointer = { textSelect: true, id: e.pointerId };
      overlay.setPointerCapture(e.pointerId);
    }
    return;
  }
  // Dragging inside the selected block moves that block, so a whole card can be
  // picked up after choosing it in the trail; otherwise the innermost block under the pointer moves.
  const drag = state.selected && path && isPrefix(state.selected, path) ? state.selected : path;
  pointer = { start: point, path, drag, dragging: false, id: e.pointerId };
  overlay.setPointerCapture(e.pointerId);
});

overlay.addEventListener('pointermove', (e) => {
  const point = overlayPoint(e);
  if (!pointer) {
    const path = hitPath(point);
    const at = insertPointAt(point);
    if (!samePath(path, state.hover) || !sameInsert(at, state.insertAt)) {
      state.hover = path && path.length > 0 ? path : null;
      state.insertAt = at;
      drawOverlay();
    }
    return;
  }
  if (pointer.textSelect) {
    extendTextSelection(point);
    return;
  }
  if (!previewDoc()?.querySelector('main')) return; // the preview is loading again
  if (!pointer.dragging) {
    const moved = Math.hypot(point.x - pointer.start.x, point.y - pointer.start.y);
    if (moved < 5 || !pointer.drag || pointer.drag.length === 0) return;
    pointer.dragging = true;
    state.selected = pointer.drag;
    renderProps();
    renderBackdrop();
    overlay.classList.add('dragging');
  }
  const type = nodeAt(state.doc, pointer.drag).type;
  pointer.target = dropTarget(pointer.drag, point);
  drawOverlay({ type, point, target: pointer.target, hints: dragHints(pointer.drag, pointer.target) });
});

overlay.addEventListener('pointerup', (e) => {
  if (!pointer) return;
  const p = pointer;
  pointer = null;
  overlay.classList.remove('dragging');
  if (p.textSelect) {
    if (state.editing) overlay.classList.add('editing');
    return;
  }
  if (!p.dragging) {
    // A press on the handle that did not move leaves the selection as it is.
    if (!p.fromHandle) select(p.path, p.start);
    drawOverlay();
    return;
  }
  const args = p.target ? moveArgs(p.drag, p.target.parent, p.target.index) : { error: 'ここには置けません' };
  if (args.error) status(args.error, 'error');
  else if (!args.noop) moveBlock(p.drag, args);
  drawOverlay();
});

overlay.addEventListener('pointercancel', () => {
  // A cancelled text selection still leaves the text being written, so step aside as on pointerup.
  if (pointer?.textSelect && state.editing) overlay.classList.add('editing');
  pointer = null;
  overlay.classList.remove('dragging');
  drawOverlay();
});

overlay.addEventListener('pointerleave', (e) => {
  if (pointer) return;
  // Moving onto the insertion point keeps it; it sits above the overlay.
  if (e.relatedTarget === insertPoint) return;
  state.hover = null;
  state.insertAt = null;
  drawOverlay();
});

// The overlay sits on top of the iframe, so pass wheel scrolling through to it.
overlay.addEventListener('wheel', (e) => {
  e.preventDefault();
  frame.contentWindow.scrollBy(e.deltaX, e.deltaY);
  drawOverlay();
}, { passive: false });

// ------------------------------------------------- editing text in place
// A click on a heading, text or button selects it and puts the caret where it was
// clicked (docs/design/editor-ux.md §3.1). The element becomes contenteditable inside
// the preview; the overlay steps aside so the pointer can select text. Typing stays in
// the preview DOM until editing ends (Esc, Enter, a click elsewhere); then the DOM is
// read back with inlineFromDom and written as one setInline edit, one undo step.

// Selects a block; a text block also starts editing at `point` (preview coordinates).
function select(path, point = null, opts = {}) {
  state.selected = path && path.length > 0 ? path : null;
  renderProps();
  renderBackdrop(true);
  drawOverlay();
  const node = state.selected && nodeAt(state.doc, state.selected);
  if (node && kindOf(node) === 'text') startEditing(state.selected, point, opts);
}

// ------------------------------------------------- writing in a part's slots (nocode-plugins.md §3.1)
// A Part's slot of words (a heading, words, a button's words) is written in the preview like a text
// block; the Part stays selected. When the writing ends, what was typed goes in the Part's Fill for the
// slot, and only when it differs from what it showed: a slot pressed and left as it was gets no Fill,
// so the part's own words stay its own and a change of the part reaches the page.

// The slots of a Part's part, from its published definition ([] when it has none here).
function partSlots(part) {
  const def = partsUi && part?.type === 'Part' ? partDefs.get(part.props.name) : null;
  return def ? partsUi.core.slotsOf(sf.toJSON(def).children) : [];
}

// The slot of words of the Part at `path` that `target` (an element in the preview) is in, or null.
function textSlotAt(path, target) {
  const at = target?.closest?.('[data-wge-slot]');
  if (!at || at.closest('[data-wge-part-at]')?.dataset.wgePartAt !== pathKey(path)) return null;
  const slot = partSlots(nodeAt(state.doc, path)).find((s) => s.name === at.dataset.wgeSlot);
  return slot && kindOf({ type: slot.type }) === 'text' ? slot : null;
}

// The element of a Part's slot in the preview now.
function slotElement(path, name) {
  const key = pathKey(path);
  return [...(previewDoc()?.querySelectorAll(`[data-wge-part-at="${key}"]`) ?? [])]
    .map((top) => (top.dataset.wgeSlot === name ? top : top.querySelector(`[data-wge-slot="${CSS.escape(name)}"]`)))
    .find(Boolean) ?? null;
}

function selectSlot(path, slot, point, opts = {}) {
  state.selected = path;
  renderProps();
  renderBackdrop(true);
  drawOverlay();
  const el = slotElement(path, slot.name);
  if (el) startEditing(path, point, { ...opts, el, slot });
}

// Ends writing in a slot: what was typed, read as the slot's kind reads it, goes in the Part's Fill.
function finishSlotEditing(ed) {
  const core = partsUi.core;
  const part = nodeAt(state.doc, ed.path);
  const name = part?.type === 'Part' ? part.props.name : null;
  const source = name !== null ? partRows.get(name)?.source : null;
  if (typeof source !== 'string') {
    render();
    return 'changed';
  }
  // The words as the part's own slot would take them: set there, in a copy of its definition.
  const asSlot = (list) => {
    const probe = sf.parse(source);
    sf.edit.setInline(probe, ed.slot.path, list);
    return sf.toJSON(nodeAt(probe, ed.slot.path)).children ?? [];
  };
  const json = sf.toJSON(part);
  const own = sf.toJSON(nodeAt(sf.parse(source), ed.slot.path)).children ?? [];
  const i = core.fillIndex(json, ed.slot.name);
  let list;
  let now;
  try {
    now = i >= 0 && json.children[i].children.length > 0 ? asSlot(json.children[i].children) : own;
    list = asSlot(inlineFromDom(ed.el));
  } catch (e) {
    status(e instanceof EditError ? `共通パーツの「${ed.slot.name}」には、この内容を入れられません（${describeError(e)}）` : describeError(e), 'error');
    render();
    return 'changed';
  }
  const op = core.slotWrite(json, ed.slot.name, list, now, own);
  if (op.op === 'none') {
    showSaveState(restingSaveState());
    drawOverlay();
    return 'same';
  }
  const ok = apply((doc) => {
    if (op.op === 'add') sf.edit.insert(doc, ed.path, op.index, { type: 'Fill', props: { slot: ed.slot.name }, children: op.children });
    else sf.edit.setInline(doc, [...ed.path, op.index], op.children);
  }, ed.path);
  if (!ok) render();
  return 'changed';
}

// A Fill's attribute (a picture's address and words, a button's link): set on the slot's Fill, made
// when the Part has none for it. An empty value takes it off.
function setFill(path, slot, attr, value) {
  const part = nodeAt(state.doc, path);
  const i = partsUi.core.fillIndex(sf.toJSON(part), slot);
  const v = value === '' ? null : value;
  return apply((doc) => {
    if (i >= 0) sf.edit.setProp(doc, [...path, i], attr, v);
    else if (v !== null) sf.edit.insert(doc, path, part.children.length, { type: 'Fill', props: { slot, [attr]: v }, children: [] });
  }, path);
}

// 元の内容に戻す: the slot's Fill made empty again, as the Part was put in (its words and attributes go).
function revertFill(path, slot) {
  const i = partsUi.core.fillIndex(sf.toJSON(nodeAt(state.doc, path)), slot);
  if (i < 0) return;
  if (apply((doc) => {
    sf.edit.remove(doc, [...path, i]);
    sf.edit.insert(doc, path, i, { type: 'Fill', props: { slot }, children: [] });
  }, path)) status('差し込み口を、共通パーツの内容に戻しました', 'ok', { label: '元に戻す', run: undo });
}

// 切り離す: the Part replaced by its part's blocks as they show here, which the page then has as its
// own (a change of the part no longer reaches them). Its comments are left out.
function detachPart(path) {
  const part = nodeAt(state.doc, path);
  let blocks;
  try {
    blocks = partsUi.parts.expand({ type: 'document', children: [part] }, partDefs).doc.children.filter((n) => n.type !== 'comment').map((n) => sf.toJSON(n));
  } catch (e) {
    status(`共通パーツを切り離せませんでした。${e.message ?? ''}`, 'error');
    return;
  }
  const parent = path.slice(0, -1);
  if (apply((doc) => {
    sf.edit.remove(doc, path);
    blocks.forEach((b, k) => sf.edit.insert(doc, parent, path.at(-1) + k, b));
  }, blocks.length > 0 ? path : null)) status(`共通パーツ「${partLabelOf(part.props.name)}」を切り離しました。このページの分は、ふつうの部品として変更できます`, 'ok', { label: '元に戻す', run: undo });
}

// Selects a block without starting to write in it (the trail, Esc, the source caret).
function selectOnly(path) {
  state.selected = path && path.length > 0 ? path : null;
  renderProps();
  renderBackdrop(true);
  drawOverlay();
}

// While the button is held after a press on text, moving selects text from the caret.
function extendTextSelection(point) {
  const ed = state.editing;
  if (!ed) return;
  const range = caretRange(previewDoc(), point);
  if (range && ed.el.contains(range.startContainer)) previewDoc().getSelection().extend(range.startContainer, range.startOffset);
}

function caretRange(d, { x, y }) {
  if (d.caretPositionFromPoint) {
    const pos = d.caretPositionFromPoint(x, y);
    if (!pos) return null;
    const range = d.createRange();
    range.setStart(pos.offsetNode, pos.offset);
    return range;
  }
  return d.caretRangeFromPoint?.(x, y) ?? null;
}

// `point` places the caret where the pointer was; without it the caret goes to the end,
// to the start when `atStart` (the second half of a paragraph split by Enter), or the
// whole text is selected when `selectAll` (a block just added, so typing replaces it).
// `holdOverlay` keeps the overlay catching the pointer until the button is released.
// A Part's slot (`slot`, its element `el`) is written in the same way (finishSlotEditing).
function startEditing(path, point, { atStart = false, selectAll = false, holdOverlay = false, el: slotEl = null, slot = null } = {}) {
  const el = slotEl ?? elementFor(path);
  if (!el || state.sourceError) return;
  state.editing = { path, el, composing: false, slot };
  state.insertAt = null;
  el.contentEditable = 'true';
  if (!holdOverlay) overlay.classList.add('editing');
  el.focus({ preventScroll: true });
  const d = previewDoc();
  const sel = d.getSelection();
  const range = point && caretRange(d, point);
  if (range && el.contains(range.startContainer)) {
    sel.removeAllRanges();
    sel.addRange(range);
  } else {
    sel.selectAllChildren(el);
    if (atStart) sel.collapseToStart();
    else if (!selectAll) sel.collapseToEnd();
  }
  drawOverlay();
}

function stopEditing() {
  const ed = state.editing;
  closeLinkBox(false);
  closeColorMenu(false);
  state.editing = null;
  overlay.classList.remove('editing');
  ed.el.removeAttribute('contenteditable');
  return ed;
}

// Ends editing and saves what was typed. Returns 'same', 'changed' or 'removed';
// on 'changed' and 'removed' the preview is rendered again.
function finishEditing() {
  if (!state.editing) return 'same';
  const ed = stopEditing();
  if (ed.slot) return finishSlotEditing(ed);
  const node = nodeAt(state.doc, ed.path);
  const list = inlineFromDom(ed.el);
  // An item left empty goes too, and its list when nothing else is left in it (rendering.md §7.16).
  if (node.type === 'ListItem' && list.length === 0) {
    apply((doc) => removeEmptyItem(sf, doc, ed.path), null);
    return 'removed';
  }
  if (node.type === 'Text' && list.length === 0) {
    apply((doc) => sf.edit.remove(doc, ed.path), null);
    return 'removed';
  }
  // Compare after the source format's own normalization, so that only real changes
  // rewrite the line (an untouched block keeps its hand-written form).
  try {
    const probe = sf.parse(state.source);
    sf.edit.setInline(probe, ed.path, list);
    if (JSON.stringify(sf.toJSON(nodeAt(probe, ed.path))) === JSON.stringify(sf.toJSON(node))) {
      showSaveState(restingSaveState());
      drawOverlay();
      return 'same';
    }
  } catch (e) {
    status(describeError(e), 'error');
    showSaveState(restingSaveState());
    render();
    return 'changed';
  }
  if (!apply((doc) => sf.edit.setInline(doc, ed.path, list), ed.path)) render();
  return 'changed';
}

// Wraps the selected text in <strong>/<em>, or unwraps it when it is already inside one.
// The browser's own bold command is not used: it writes <b> or <span style> by its own rules.
function toggleWrap(tag) {
  const d = previewDoc();
  const sel = d.getSelection();
  if (!sel.rangeCount) return;
  const range = sel.getRangeAt(0);
  const el = state.editing.el;
  let wrapper = range.commonAncestorContainer;
  if (wrapper.nodeType === 3) wrapper = wrapper.parentNode;
  wrapper = wrapper.closest(tag);
  if (wrapper && el.contains(wrapper) && wrapper !== el) {
    wrapper.replaceWith(...wrapper.childNodes);
    markTyping();
    return;
  }
  if (range.collapsed) return;
  const w = d.createElement(tag);
  w.append(range.extractContents());
  range.insertNode(w);
  sel.selectAllChildren(w);
  markTyping();
}

// ------------------------------------------- colours, markers, underlines
// Words chosen while writing take a colour of the theme, a marker or an underline (rendering.md
// §7.18, editor-ux.md §3.11). The words are read back into source nodes, the mark is put on or taken
// off there (inline-marks.mjs) and checked with the source format's own setInline; only then are they
// written back into the words being written, so a refused mark never touches what was typed. Like
// bold and links, the words stay in the preview until writing ends: one undo step with the typing.
// The caret inside a mark changes or takes off all of it; chosen words change only themselves.

const markMenu = $('mark-menu');
const MARK_NAMES = { Color: '色', Mark: 'マーカー', Underline: '下線' };
const MARK_DONE = { Mark: ['マーカーを引きました', 'マーカーを解除しました'], Underline: ['下線を引きました', '下線を解除しました'] };
const MARK_REFUSED = { Color: '色を付けられません', Mark: 'マーカーを引けません', Underline: '下線を引けません' };
// The renderer's element for each mark, to find the one the caret is in (inline-dom.mjs reads <u> too).
const MARK_SELECTORS = { Color: '.wge-color', Mark: 'mark', Underline: '.wge-underline, u' };
const COLOR_NAMES = { primary: 'メインカラー', muted: '控えめ', alert: '注意' };
const colorChoices = components.get('Color').attributes.find((a) => a.name === 'name').values;
let colorMenuRange = null;

// Only blocks of words that do not exclude the mark (a button keeps its own colours and line).
function markAllowedIn(type, mark) {
  const comp = components.get(type);
  return comp?.kind === 'text' && !(comp.excludes ?? []).includes(mark);
}

// Places in the words being written, as inline-marks.mjs counts them: characters, a line break one.
function placeIn(el, node, offset) {
  const range = el.ownerDocument.createRange();
  range.setStart(el, 0);
  range.setEnd(node, offset);
  return range.toString().length + range.cloneContents().querySelectorAll('br').length;
}

// The DOM point at a place. A range's start goes into what begins there (a mark just put on), its
// end stays in what ends there.
function pointIn(el, place, isEnd) {
  const walker = el.ownerDocument.createTreeWalker(el, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT);
  const end = isEnd && place > 0;
  let at = 0;
  for (let n = walker.nextNode(); n; n = walker.nextNode()) {
    const length = n.nodeType === 3 ? n.data.length : n.nodeName === 'BR' ? 1 : 0;
    if (length === 0) continue;
    if (end ? place > at && place <= at + length : place >= at && place < at + length) {
      return n.nodeType === 3 ? [n, place - at] : [n.parentNode, [...n.parentNode.childNodes].indexOf(n) + (place > at ? 1 : 0)];
    }
    at += length;
  }
  return [el, el.childNodes.length];
}

// A DOM node as child indexes from `el`, to find it again in a copy of `el` put back in its place.
function pathTo(el, node) {
  const path = [];
  for (let n = node; n !== el; n = n.parentNode) path.unshift([...n.parentNode.childNodes].indexOf(n));
  return path;
}
const nodeAtPath = (el, path) => path.reduce((n, i) => n.childNodes[i], el);

// Why a link just put in the words being written cannot stand there (Link and Underline's excludes),
// or null. Read back from the paragraph itself, as writing will end with it.
function linkPlaceProblem(ed, a) {
  try {
    sf.edit.setInline(sf.parse(state.source), ed.path, inlineFromDom(ed.el));
    return null;
  } catch (e) {
    if (!(e instanceof EditError)) throw e;
    if (a.parentElement?.closest('.wge-underline, u')) return '下線の付いた文字はリンクにできません（線が重なって見分けられなくなるため）。先に下線を解除してください';
    if (a.querySelector('.wge-color, mark, .wge-underline, u')) return '色・マーカー・下線の付いた文字をまたいでリンクにはできません。色やマーカーの中の文字だけを選ぶか、先に色・マーカー・下線を解除してください';
    return describeError(e);
  }
}

// The words being written as source nodes and the chosen ones as places, or null when not writing.
function chosenWords() {
  const ed = state.editing;
  const sel = previewDoc()?.getSelection();
  if (!ed || !sel?.rangeCount) return null;
  const range = sel.getRangeAt(0);
  if (!ed.el.contains(range.startContainer) || !ed.el.contains(range.endContainer)) return null;
  return { ed, range, list: inlineFromDom(ed.el), start: placeIn(ed.el, range.startContainer, range.startOffset), end: placeIn(ed.el, range.endContainer, range.endOffset) };
}

// What a mark works on: the chosen words, or with only a caret, all of the mark of `type` it is in.
function markTarget(w, type) {
  if (w.start !== w.end) return { start: w.start, end: w.end, caret: false };
  let n = w.range.startContainer;
  if (n.nodeType === 3) n = n.parentNode;
  const m = n.closest?.(MARK_SELECTORS[type]);
  if (!m || m === w.ed.el || !w.ed.el.contains(m)) return null;
  return { start: placeIn(w.ed.el, m, 0), end: placeIn(w.ed.el, m, m.childNodes.length), caret: true };
}

// Words that cannot take a mark now, with the reason told; else the words and what to mark.
function wordsToMark(type) {
  const w = chosenWords();
  if (!w) {
    status(`${MARK_NAMES[type]}を付ける文字を、プレビューで選んでから押してください`, 'error');
    return null;
  }
  if (w.ed.composing) {
    status('変換を確定してから押してください', 'error');
    return null;
  }
  // Ctrl+U in a button: the toolbar has no such buttons there.
  const block = nodeAt(state.doc, w.ed.path)?.type;
  if (!markAllowedIn(block, type)) {
    status(`${NAMES[block] ?? 'この部品'}の文字には${MARK_REFUSED[type]}`, 'error');
    return null;
  }
  const target = markTarget(w, type);
  if (!target) {
    status(`${MARK_NAMES[type]}を付ける文字を選んでから押してください。${MARK_NAMES[type]}の付いた文字の中で押すと、${type === 'Color' ? '変更・解除' : '解除'}できます`, 'error');
    return null;
  }
  return { w, target };
}

// Writes `next` in place of the words being written if the schema takes it there, then chooses the
// marked words again (or puts the caret back). Returns whether it was written.
function rewriteWords({ w, target }, next, type) {
  try {
    sf.edit.setInline(sf.parse(state.source), w.ed.path, next);
  } catch (e) {
    if (!(e instanceof EditError)) throw e;
    // The schema keeps marks out of links and links out of underlines (rendering.md §7.18).
    const inLink = e.code === 'E_NOT_ALLOWED_HERE' && touches(w.list, target.start, target.end, 'Link');
    status(inLink ? (type === 'Underline' ? 'リンクを含む文字には下線を引けません（リンクと見分けがつかなくなるため）' : `リンクの一部だけには${MARK_REFUSED[type]}。リンク全体を選ぶと、リンクごと付けられます`) : describeError(e), 'error');
    return false;
  }
  const d = previewDoc();
  const holder = d.createElement('template');
  holder.innerHTML = renderer.renderFragment({ type: 'document', children: [{ type: 'Text', props: {}, children: next }] });
  w.ed.el.replaceChildren(...holder.content.firstElementChild.childNodes);
  // A line break at the very end draws only with one more after it, as the browser writes it; without
  // that one, reading back (inlineFromDom drops a last <br>) would lose the line break.
  if (next.at(-1)?.type === 'Br') w.ed.el.append(d.createElement('br'));
  const [start, end] = target.caret ? [w.start, w.start] : [target.start, target.end];
  const range = d.createRange();
  range.setStart(...pointIn(w.ed.el, start, false));
  range.setEnd(...pointIn(w.ed.el, end, start !== end));
  w.ed.el.focus({ preventScroll: true });
  d.getSelection().removeAllRanges();
  d.getSelection().addRange(range);
  markTyping();
  return true;
}

// A marker or an underline: on the chosen words, or off them when they all have it already.
function toggleMark(type) {
  closeColorMenu(false);
  const found = wordsToMark(type);
  if (!found) return;
  const { w, target } = found;
  const off = target.caret || markedThroughout(w.list, target.start, target.end, type);
  const next = off ? takeMark(w.list, target.start, target.end, type) : putMark(w.list, target.start, target.end, { type, props: {} });
  if (rewriteWords(found, next, type)) status(MARK_DONE[type][off ? 1 : 0], 'ok');
}

// The colour the theme gives a word on the page (rendering.md §7.18), for the swatches.
function inkOf(name) {
  const d = previewDoc();
  const probe = d.createElement('span');
  probe.className = `wge-color wge-color-${name}`;
  d.body.append(probe);
  const ink = d.defaultView.getComputedStyle(probe).color;
  probe.remove();
  return ink;
}

// The theme's colours for words as swatches with their names, the one the words have marked, and
// "色を外す" when any of them has one. Opened from the toolbar of the block being written.
function toggleColorMenu(anchor) {
  if (!markMenu.hidden) {
    closeColorMenu(true);
    return;
  }
  const found = wordsToMark('Color');
  if (!found) return;
  const { w, target } = found;
  const current = colorOf(w.list, target.start, target.end);
  const items = colorChoices.map((name) => {
    const b = button('', () => chooseColor(name));
    const swatch = document.createElement('span');
    swatch.className = 'swatch';
    swatch.style.background = inkOf(name);
    b.append(swatch, COLOR_NAMES[name] ?? name);
    b.setAttribute('role', 'menuitemradio');
    b.setAttribute('aria-checked', String(current === name));
    return b;
  });
  if (touches(w.list, target.start, target.end, 'Color')) {
    const off = button('色を解除', () => chooseColor(null));
    off.setAttribute('role', 'menuitem');
    items.push(off);
  }
  markMenu.replaceChildren(...items);
  colorMenuRange = w.range.cloneRange();
  markMenu.hidden = false;
  anchor.setAttribute('aria-expanded', 'true');
  const wrap = frameWrap.getBoundingClientRect();
  const a = anchor.getBoundingClientRect();
  let top = a.bottom - wrap.top + 4;
  if (top + markMenu.offsetHeight > wrap.height && a.top - wrap.top - markMenu.offsetHeight - 4 >= 0) top = a.top - wrap.top - markMenu.offsetHeight - 4;
  const left = Math.max(4, Math.min(a.left - wrap.left, wrap.width - markMenu.offsetWidth - 4));
  Object.assign(markMenu.style, { left: `${left}px`, top: `${top}px` });
  (items.find((b) => b.getAttribute('aria-checked') === 'true') ?? items[0]).focus();
}

// `restore` puts the caret back on the chosen words, as when the menu is left with Esc.
function closeColorMenu(restore) {
  if (markMenu.hidden) return;
  markMenu.hidden = true;
  blockbar.querySelector('[aria-expanded="true"]')?.setAttribute('aria-expanded', 'false');
  const ed = state.editing;
  if (restore && ed && colorMenuRange && ed.el.contains(colorMenuRange.startContainer)) {
    ed.el.focus({ preventScroll: true });
    previewDoc().getSelection().removeAllRanges();
    previewDoc().getSelection().addRange(colorMenuRange);
  }
  colorMenuRange = null;
}

// The chosen colour, or none, on what the menu was opened for (the words are read again).
function chooseColor(name) {
  closeColorMenu(true);
  const found = wordsToMark('Color');
  if (!found) return;
  const { w, target } = found;
  const next = name ? putMark(w.list, target.start, target.end, { type: 'Color', props: { name } }) : takeMark(w.list, target.start, target.end, 'Color');
  if (rewriteWords(found, next, 'Color')) status(name ? `文字の色を「${COLOR_NAMES[name] ?? name}」にしました` : '文字の色を解除しました', 'ok');
}

markMenu.addEventListener('mousedown', (e) => e.preventDefault());
markMenu.addEventListener('keydown', (e) => {
  // Keys typed here are the menu's: the page's shortcuts (Delete removes a block) stay out.
  e.stopPropagation();
  const items = [...markMenu.querySelectorAll('button')];
  const i = items.indexOf(document.activeElement);
  if (e.key === 'Escape') {
    e.preventDefault();
    closeColorMenu(true);
  } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault();
    items[(i + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus();
  }
});
document.addEventListener('pointerdown', (e) => {
  if (!e.target.closest?.('#mark-menu, [aria-haspopup="menu"][data-keeps-editing]')) closeColorMenu(false);
}, true);

// ------------------------------------------------------- links in text
// Words chosen while writing become a link (editor-ux.md §3.1, rendering.md §7.5). The box asks
// for the address: typed, one of the site's pages, or a PDF sent from here. The address is
// checked before the <a> goes in, since a refused edit would end the writing and lose it.

const linkBox = $('link-box');
let linkTarget = null;

// Only blocks of words that do not exclude a link (a button is a link already).
function linkAllowedIn(type) {
  const comp = components.get(type);
  return comp?.kind === 'text' && !(comp.excludes ?? []).includes('Link');
}

// The <a> the range is in, or null.
function linkAround(range, el) {
  let n = range.commonAncestorContainer;
  if (n.nodeType === 3) n = n.parentNode;
  const a = n.closest?.('a');
  return a && el.contains(a) ? a : null;
}

// Why `href` cannot be a link in the block at `path`, or null.
function linkProblem(path, href) {
  if (href === '') return linkChoicesNow ? 'リンク先のページを選ぶか、ほかのアドレスを入力してください' : 'リンク先を入力してください';
  try {
    const probe = sf.parse(state.source);
    sf.edit.setInline(probe, path, [{ type: 'Link', props: { href }, children: [{ type: 'text', value: 'x' }] }]);
    return null;
  } catch (e) {
    if (e.code === 'E_UNSAFE_URL') return 'この形式のリンクは使えません。使えるのは https:// などで始まるアドレス、/ で始まるこのサイトのページ、mailto:、tel: です';
    if (e.code === 'E_INVALID_VALUE') return 'リンク先に空白は使えません';
    return describeError(e);
  }
}

function openLinkBox() {
  const ed = state.editing;
  if (!ed) {
    status('リンクにする文字を、プレビューで選んでから押してください（Ctrl+K でも付けられます）', 'error');
    return;
  }
  if (ed.slot) {
    status('共通パーツの差し込み口の文字には、リンクを付けられません。リンクが要るときは、共通パーツを「切り離す」か、共通パーツを編集します', 'error');
    return;
  }
  const node = nodeAt(state.doc, ed.path);
  if (!linkAllowedIn(node?.type)) {
    const own = { Button: 'ボタン', NavLink: 'メニューの項目' }[node?.type];
    status(own ? `${own}の文字の中にはリンクを置けません。${own}のリンク先は、右の「リンク先」で変更します` : 'この部品の文字にはリンクを付けられません', 'error');
    return;
  }
  const sel = previewDoc().getSelection();
  if (!sel.rangeCount || !ed.el.contains(sel.getRangeAt(0).commonAncestorContainer)) return;
  const range = sel.getRangeAt(0).cloneRange();
  const anchor = linkAround(range, ed.el);
  if (!anchor) {
    if (range.collapsed) {
      status('リンクにする文字を選んでから押してください', 'error');
      return;
    }
    if (range.cloneContents().querySelector('a')) {
      status('選んだ文字に、もうリンクが入っています。そのリンクの中を選ぶと、変更・解除できます', 'error');
      return;
    }
  }
  linkTarget = { range, anchor, path: ed.path };
  const startHref = anchor?.getAttribute('href') ?? '';
  fillLinkBox(startHref);
  linkBox.hidden = false;
  // The list read again (a page made meanwhile). Read for the first time while the box is open and
  // nothing typed yet, the box is drawn again with it.
  loadLinkChoices().then(() => {
    if (linkBox.hidden || !linkTarget || linkPickerNow?.select || !linkChoicesNow || linkPickerNow.input.value.trim() !== startHref) return;
    fillLinkBox(startHref);
    focusLinkBox();
  });
  // Under the chosen words, or above them when there is no room below.
  const wrap = frameWrap.getBoundingClientRect();
  const f = $('preview').getBoundingClientRect();
  const r = (anchor ?? range).getBoundingClientRect();
  const w = linkBox.offsetWidth;
  const h = linkBox.offsetHeight;
  let top = f.top - wrap.top + r.bottom + 6;
  if (top + h > wrap.height && f.top - wrap.top + r.top - h - 6 >= 0) top = f.top - wrap.top + r.top - h - 6;
  const left = Math.max(4, Math.min(f.left - wrap.left + r.left, wrap.width - w - 4));
  Object.assign(linkBox.style, { left: `${left}px`, top: `${Math.max(4, top)}px` });
  focusLinkBox();
}

// The page chosen, or the address typed when it is somewhere else (its words chosen to type over).
function focusLinkBox() {
  const p = linkPickerNow;
  if (!p) return;
  if (p.select && p.select.value !== OTHER) {
    p.select.focus();
    return;
  }
  p.input.focus();
  p.input.select();
}

// `restore` puts the caret back on the chosen words, as when the box is left with Esc.
function closeLinkBox(restore) {
  if (linkBox.hidden) return;
  linkBox.hidden = true;
  const target = linkTarget;
  linkTarget = null;
  const ed = state.editing;
  if (restore && ed && target) {
    ed.el.focus({ preventScroll: true });
    const sel = previewDoc().getSelection();
    sel.removeAllRanges();
    sel.addRange(target.range);
  }
}

// A link's address: one of the site's pages chosen from a list, or typed when it is somewhere else
// (site.md §6.2). Without the list (a blog alone, or not read yet), the field to type alone, as before.
// `optional`: no link is a choice too. `onChange` gets the address as soon as a page is chosen, and when
// the typed one is changed. `read()` is the address chosen or typed now; `set()` shows another.
function linkPicker({ id, value, choices, optional = false, onChange = null }) {
  const wrap = document.createElement('div');
  wrap.className = 'link-picker';
  const input = document.createElement('input');
  Object.assign(input, { type: 'text', value: value ?? '', autocomplete: 'off', spellcheck: false });
  input.setAttribute('inputmode', 'url');
  if (onChange) input.addEventListener('change', () => onChange(input.value.trim()));
  if (!Array.isArray(choices) || choices.length === 0) {
    input.id = id;
    wrap.append(input);
    return { el: wrap, select: null, input, labelled: input, read: () => input.value.trim(), set: (v) => { input.value = v ?? ''; } };
  }
  const select = document.createElement('select');
  select.id = id;
  // Nothing yet (a new link): the list asks to choose, and the field to type stays hidden till asked for.
  if (optional) select.add(new Option('（リンクしない）', ''));
  else select.add(Object.assign(new Option('（ページを選ぶか、アドレスを入力）', ''), { disabled: true }));
  const group = document.createElement('optgroup');
  group.label = 'このサイトのページ';
  for (const c of choices) group.append(new Option(c.label, c.href));
  select.append(group, new Option('ほかのアドレス（ほかのサイト・メール・電話）…', OTHER));
  input.id = `${id}-other`;
  input.placeholder = 'https://…';
  input.setAttribute('aria-label', 'ほかのアドレス');
  const set = (v) => {
    const text = String(v ?? '').trim();
    const chosen = choiceFor(choices, text);
    select.value = chosen ? chosen.href : text === '' ? '' : OTHER;
    input.value = chosen ? '' : text;
    input.hidden = select.value !== OTHER;
  };
  set(value);
  let last = select.value;
  select.addEventListener('change', () => {
    input.hidden = select.value !== OTHER;
    if (select.value === OTHER) {
      // From the page chosen before (a place in it: /access.html#map).
      if (input.value === '' && last !== '' && last !== OTHER) input.value = last;
      input.focus();
    } else {
      onChange?.(select.value);
    }
    last = select.value;
  });
  wrap.append(select, input);
  return { el: wrap, select, input, labelled: select, read: () => (select.value === OTHER ? input.value.trim() : select.value), set };
}

// The box's picker, for the buttons and keys that read it.
let linkPickerNow = null;

function fillLinkBox(href) {
  const existing = Boolean(linkTarget.anchor);
  const picker = linkPicker({ id: 'link-href', value: href, choices: siteMode ? linkChoicesNow : null });
  linkPickerNow = picker;
  const label = document.createElement('label');
  label.htmlFor = 'link-href';
  label.textContent = 'リンク先';
  const hint = document.createElement('p');
  hint.className = 'note';
  hint.textContent = picker.select
    ? 'このサイトのページは一覧から選びます。ほかのサイトは https:// で始まるアドレス、メールは mailto:、電話は tel: で始めます'
    : siteMode ? 'https:// で始まるアドレスか、/ で始まるこのサイトのページ。メールは mailto:、電話は tel: で始めます' : 'https:// で始まるアドレス。メールは mailto:、電話は tel: で始めます';
  const problem = document.createElement('p');
  problem.className = 'problem';
  problem.setAttribute('role', 'alert');
  problem.hidden = true;
  const actions = document.createElement('div');
  actions.className = 'link-actions';
  const ok = button(existing ? 'リンク先を変更' : 'リンクにする', () => applyLink(picker.read(), problem), 'primary');
  actions.append(ok);
  if (serverMode) {
    const file = document.createElement('input');
    Object.assign(file, { type: 'file', accept: 'application/pdf,.pdf', hidden: true });
    file.addEventListener('change', async () => {
      const chosen = file.files?.[0];
      file.value = '';
      if (!chosen) return;
      const res = await sendPdf(chosen);
      if (!res) return;
      picker.set(res.src);
      status('PDF をアップロードしました。「' + ok.textContent + '」で設定します', 'ok');
      picker.input.focus();
    });
    actions.append(button('PDF を選択…', () => file.click()), file);
    // A PDF uploaded before (media.md §4.2): put in the box, set with the box's own button as one sent now.
    if (mediaUi) {
      actions.append(button('メディアから選択…', async (e) => {
        const chosen = await mediaUi.chooseMedia({ kind: 'document', current: picker.read(), opener: e.currentTarget });
        if (!chosen) return;
        picker.set(chosen.src);
        status('PDF を選択しました。「' + ok.textContent + '」で設定します', 'ok');
        picker.input.focus();
      }));
    }
  }
  if (existing) actions.append(button('リンクを解除', removeLink));
  actions.append(button('キャンセル', () => closeLinkBox(true)));
  linkBox.replaceChildren(label, picker.el, hint, problem, actions);
  picker.input.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && !e.isComposing && e.keyCode !== 229) {
      e.preventDefault();
      applyLink(picker.read(), problem);
    }
  });
}

function applyLink(href, problem) {
  const ed = state.editing;
  const target = linkTarget;
  if (!ed || !target || JSON.stringify(ed.path) !== JSON.stringify(target.path)) {
    closeLinkBox(false);
    return;
  }
  const why = linkProblem(ed.path, href);
  if (why) {
    problem.textContent = why;
    problem.hidden = false;
    focusLinkBox();
    return;
  }
  const d = previewDoc();
  let a = target.anchor;
  if (a) {
    a.setAttribute('href', href);
  } else {
    // The link must stand where the words are (rendering.md §7.18): never around a colour, a marker
    // or an underline, never in an underline. It is tried on the paragraph itself; refused, the
    // paragraph goes back as it was with the words still chosen, and the box says why.
    const kept = ed.el.cloneNode(true);
    const from = [pathTo(ed.el, target.range.startContainer), target.range.startOffset];
    const to = [pathTo(ed.el, target.range.endContainer), target.range.endOffset];
    a = d.createElement('a');
    a.setAttribute('href', href);
    a.append(target.range.extractContents());
    target.range.insertNode(a);
    const refused = linkPlaceProblem(ed, a);
    if (refused) {
      ed.el.replaceChildren(...kept.childNodes);
      target.range = d.createRange();
      target.range.setStart(nodeAtPath(ed.el, from[0]), from[1]);
      target.range.setEnd(nodeAtPath(ed.el, to[0]), to[1]);
      problem.textContent = refused;
      problem.hidden = false;
      focusLinkBox();
      return;
    }
  }
  markTyping();
  // The caret goes after the link, so typing goes on outside it.
  const after = d.createRange();
  after.setStartAfter(a);
  after.collapse(true);
  target.range = after;
  closeLinkBox(true);
  status(target.anchor ? 'リンク先を変更しました' : 'リンクを付けました', 'ok');
}

function removeLink() {
  const target = linkTarget;
  if (!state.editing || !target?.anchor) return;
  const d = previewDoc();
  const range = d.createRange();
  range.setStartBefore(target.anchor);
  range.setEndAfter(target.anchor);
  const kids = [...target.anchor.childNodes];
  target.anchor.replaceWith(...kids);
  if (kids.length > 0) {
    range.setStartBefore(kids[0]);
    range.setEndAfter(kids.at(-1));
  }
  target.range = range;
  markTyping();
  closeLinkBox(true);
  status('リンクを解除しました', 'ok');
}

linkBox.addEventListener('keydown', (e) => {
  // Keys typed here are the box's: the page's shortcuts (Delete removes a block) stay out.
  e.stopPropagation();
  if (e.key === 'Escape') {
    e.preventDefault();
    closeLinkBox(true);
  }
});

// The words before and after the caret in the block being written, the chosen words left out (they
// go, as typing over them would). Null without a caret.
function cutAtCaret() {
  const d = previewDoc();
  const { el } = state.editing;
  const sel = d.getSelection();
  if (!sel.rangeCount) return null;
  const range = sel.getRangeAt(0);
  range.deleteContents();
  const tail = d.createRange();
  tail.setStart(range.endContainer, range.endOffset);
  tail.setEnd(el, el.childNodes.length);
  const holder = d.createElement('p');
  holder.append(tail.extractContents());
  return { before: inlineFromDom(el), after: inlineFromDom(holder) };
}

// Enter in a paragraph splits it at the caret, as in a document (editor-ux.md §4.2):
// the text after the caret moves into a new paragraph, written as one edit.
function splitParagraph() {
  const cut = cutAtCaret();
  if (!cut) return;
  const { before, after } = cut;
  if (before.length === 0 && after.length === 0) {
    finishEditing(); // Enter on an empty paragraph just leaves it (and removes it)
    return;
  }
  const { path } = stopEditing();
  const parent = path.slice(0, -1);
  const next = [...parent, path.at(-1) + 1];
  // The new paragraph keeps the size and alignment of the one it was split from.
  const props = { ...nodeAt(state.doc, path).props };
  const ok = apply((doc) => {
    sf.edit.setInline(doc, path, before);
    sf.edit.insert(doc, parent, next.at(-1), { type: 'Text', props, children: after });
  }, next);
  if (ok) afterLoad = () => startEditing(next, null, { atStart: true });
  else render();
}

function onEditKey(e) {
  const ed = state.editing;
  // Focus stays in the preview after editing ends; its keys are the editor's shortcuts then.
  if (!ed) {
    onKey(e);
    return;
  }
  // While the IME is composing, Enter and Esc belong to the IME (R2).
  if (e.isComposing || ed.composing || e.keyCode === 229) return;
  if (nodeAt(state.doc, ed.path).type === 'ListItem' && onItemKey(e)) return;
  if (nodeAt(state.doc, ed.path).type === 'Text' && onParagraphKey(e)) return;
  const mod = e.ctrlKey || e.metaKey;
  if (e.key === 'Escape') {
    e.preventDefault();
    finishEditing();
    frame.blur();
    window.focus();
    // The keys go on from the preview: ↑↓ choose, Enter writes again, Esc chooses the box (§4.3).
    frameWrap.focus({ preventScroll: true });
  } else if (e.key === 'Enter' && !e.shiftKey) {
    e.preventDefault();
    if (nodeAt(state.doc, ed.path).type === 'Text') splitParagraph();
    else finishEditing();
  } else if (mod && (e.key.toLowerCase() === 'z' || e.key.toLowerCase() === 'y')) {
    // The browser's own undo does not know about toggleWrap's changes, so Ctrl+Z and
    // Ctrl+Y end editing and use the editor's history: one editing session is one step.
    // A paragraph or an item still empty (one Enter just made) is not saved first: removing it
    // would be a step of its own, and the Ctrl+Z would seem to do nothing.
    e.preventDefault();
    if (stillEmpty(ed)) stopEditing();
    else finishEditing();
    if (e.key.toLowerCase() === 'y' || e.shiftKey) redo();
    else undo();
  } else if (mod && (e.key.toLowerCase() === 'b' || e.key.toLowerCase() === 'i')) {
    e.preventDefault();
    toggleWrap(e.key.toLowerCase() === 'b' ? 'strong' : 'em');
  } else if (mod && e.key.toLowerCase() === 'k') {
    e.preventDefault();
    openLinkBox();
  } else if (mod && e.key.toLowerCase() === 'u') {
    // The browser's own underline is refused (beforeinput); Chromium's Ctrl+U would show the source.
    e.preventDefault();
    toggleMark('Underline');
  } else if (mod && (e.key.toLowerCase() === 'd' || e.key === '/')) {
    // Duplicate and the source toggle act on the block, so they end editing first.
    e.preventDefault();
    finishEditing();
    onKey(e);
  }
}

function watchPreview(d) {
  d.addEventListener('keydown', onEditKey);
  d.addEventListener('pointerdown', () => closeColorMenu(false), true);
  d.addEventListener('compositionstart', () => { if (state.editing) state.editing.composing = true; });
  d.addEventListener('compositionend', () => { if (state.editing) state.editing.composing = false; });
  d.addEventListener('input', markTyping);
  // A mark typed at the head of a paragraph makes it a list (rendering.md §7.16): on the key that
  // completes it, or when the IME hands it over, never while it is still composing.
  d.addEventListener('input', (e) => { if (!e.isComposing) autoList(e.data); });
  d.addEventListener('compositionend', (e) => autoList(e.data));
  d.addEventListener('beforeinput', (e) => {
    // Formatting, paragraphs and undo are handled above. Dragging text would delete it
    // here and drop foreign markup there, so drags inside the preview are refused.
    if (/^format|^history|^insertParagraph$|^insertFromDrop$|^deleteByDrag$/.test(e.inputType)) e.preventDefault();
  });
  d.addEventListener('paste', (e) => {
    if (!state.editing) return;
    e.preventDefault();
    const text = e.clipboardData.getData('text/plain').replace(/\r?\n/g, ' ');
    d.execCommand('insertText', false, text);
  });
  // The overlay lets the pointer through only while editing, so this sees clicks then.
  d.addEventListener('pointerdown', (e) => {
    // A click in the preview chooses other words or another block: the link box was for the old ones.
    closeLinkBox(false);
    const ed = state.editing;
    if (!ed || ed.el.contains(e.target)) return;
    e.preventDefault();
    const hit = e.target.closest?.('[data-wge-path]');
    const path = hit ? parsePath(hit.dataset.wgePath) : null;
    const point = { x: e.clientX, y: e.clientY };
    // Another slot of a Part (or the same Part's): written in next, as a text block would be.
    const slot = path && nodeAt(state.doc, path)?.type === 'Part' ? textSlotAt(path, e.target) : null;
    const pick = () => (slot ? selectSlot(path, slot, point) : select(path, point));
    const result = finishEditing();
    if (result === 'same') pick();
    else if (result === 'changed') afterLoad = pick;
    else afterLoad = () => select(null);
  }, true);
  d.defaultView.addEventListener('scroll', () => drawOverlay());
}

// Clicks on the editor's own controls end editing first, so they act on saved text.
document.addEventListener('pointerdown', (e) => {
  const keeps = e.target.closest?.('#link-box, [data-keeps-editing]');
  if (!keeps) closeLinkBox(false);
  if (state.editing && e.target !== overlay && !keeps) finishEditing();
}, true);
// Typing not yet saved would be lost on reload or close. The store writes synchronously
// before its first await, so the save completes while the page is still alive.
window.addEventListener('pagehide', () => {
  finishEditing();
  saveNow();
});

// ------------------------------------------------------- block toolbar
// Shown next to the selected block (editor-ux.md §3.1): the handle that drags it, the trail
// of its parents, moving, adding after it, duplicating and removing. Built only when the
// selection changes; drawOverlay only moves it, so a pressed button is never replaced between
// pointerdown and click. Buttons read state.selected when clicked: a click while writing
// saves the text first, which can change the block or remove it.

const blockbar = $('blockbar');
const insertPoint = $('insert-point');
const insertMenu = $('insert-menu');
let blockbarKey = null;

const trailTypes = (path) => path.map((_, i) => nodeAt(state.doc, path.slice(0, i + 1))?.type);

function renderBlockbar() {
  const path = state.selected;
  const key = path ? JSON.stringify([path, trailTypes(path)]) : null;
  if (key === blockbarKey) return;
  blockbarKey = key;
  blockbar.replaceChildren();
  if (!path) return;
  const handle = button('⠿', null, 'handle');
  handle.title = 'ドラッグで移動（Alt+↑↓ で前後へ、Ctrl+X → 移動先を選択 → Ctrl+V でほかの場所へ移動できます）';
  handle.setAttribute('aria-label', '移動');
  handle.addEventListener('pointerdown', startHandleDrag);

  // The trail replaces "select the parent": each step selects that block. Long trails
  // keep the first step and the last two, and the table a cell or a row is in (for its buttons).
  const crumbs = document.createElement('span');
  crumbs.className = 'crumbs';
  const types = trailTypes(path);
  const table = types.lastIndexOf('Table');
  const tail = table > 0 && table < types.length - 2 ? [table, ...range(table + 1, types.length)] : [types.length - 2, types.length - 1];
  const shown = types.length > 4 ? [0, ...(tail[0] > 1 ? [null] : []), ...tail] : types.map((_, i) => i);
  shown.forEach((i, n) => {
    if (n > 0) {
      const sep = document.createElement('span');
      sep.textContent = i === null ? '…' : '›';
      crumbs.append(sep);
    }
    if (i === null) return;
    const depth = i + 1;
    const name = NAMES[types[i]] ?? types[i];
    const b = button(name, () => {
      if (state.selected && depth < state.selected.length) selectOnly(state.selected.slice(0, depth));
    });
    if (depth === path.length) b.setAttribute('aria-current', 'true');
    else b.title = `外側の${name}を選択`;
    crumbs.append(b);
  });

  const sep = () => Object.assign(document.createElement('span'), { className: 'sep' });
  // A link goes on words chosen while writing, so pressing this keeps the writing (and the
  // focus, by refusing mousedown's default) instead of ending it as other buttons do.
  const node = nodeAt(state.doc, path);
  const link = linkAllowedIn(node?.type) ? button('リンク', () => openLinkBox()) : null;
  if (link) {
    link.title = '選んだ文字をリンクにする (Ctrl+K)';
    link.dataset.keepsEditing = '';
    link.addEventListener('mousedown', (e) => e.preventDefault());
  }
  // Colour, marker and underline work on the words being written in the same way (rendering.md §7.18).
  const markTitles = {
    Color: '選んだ文字の色を、テーマの色から選ぶ',
    Mark: '選んだ文字にマーカーを引く・解除する',
    Underline: '選んだ文字に下線を引く・解除する (Ctrl+U)。リンクと見分けるため二重の線になります',
  };
  const marks = ['Color', 'Mark', 'Underline'].filter((m) => markAllowedIn(node?.type, m)).map((m) => {
    const b = button(MARK_NAMES[m], (e) => (m === 'Color' ? toggleColorMenu(e.currentTarget) : toggleMark(m)));
    b.title = markTitles[m];
    b.dataset.keepsEditing = '';
    b.addEventListener('mousedown', (e) => e.preventDefault());
    if (m === 'Color') {
      b.setAttribute('aria-haspopup', 'menu');
      b.setAttribute('aria-expanded', 'false');
    }
    return b;
  });
  const words = link || marks.length > 0 ? [sep(), ...(link ? [link] : []), ...marks] : [];
  const up = button('↑', () => moveBy(-1));
  up.title = '前へ移動 (Alt+↑)';
  up.setAttribute('aria-label', '前へ');
  const down = button('↓', () => moveBy(1));
  down.title = '後ろへ移動 (Alt+↓)';
  down.setAttribute('aria-label', '後ろへ');
  const add = button('＋', (e) => {
    const sel = state.selected;
    if (sel) openInsertMenu({ parent: sel.slice(0, -1), index: sel.at(-1) + 1 }, e.currentTarget);
  });
  add.title = 'この後ろに部品を追加';
  add.setAttribute('aria-label', 'この後ろに部品を追加');
  const dup = button('複製', duplicateSelected);
  dup.title = '複製 (Ctrl+D)';
  const del = button('削除', removeSelected, 'danger');
  del.title = '削除 (Delete)';
  blockbar.append(handle, crumbs, ...words, sep(), up, down, sep(), add, dup, del);
}

// Above the block when there is room, else below it, so the toolbar never covers what is selected
// (a title being typed, at the top of the page). Only a block taller than the view, with no room
// above nor below, gets it just inside its top edge. A row or a cell is short and has neighbours
// right above it, so its toolbar goes by the whole table instead and never covers another cell.
function placeBlockbar(el) {
  if (!el) {
    blockbar.hidden = true;
    return;
  }
  // A list's items are short and close together too: theirs goes by the whole list, unless the list
  // is taller than half the view (the toolbar would then be far from the item being written).
  const list = el.closest('.wge-list');
  const byList = list && list.getBoundingClientRect().height <= overlay.clientHeight / 2;
  const r = (el.closest('table') ?? (byList ? list : el)).getBoundingClientRect();
  const height = overlay.clientHeight;
  if (r.bottom < 0 || r.top > height) {
    blockbar.hidden = true;
    return;
  }
  blockbar.hidden = false;
  const h = blockbar.offsetHeight;
  let top = r.top - h - 6;
  if (top < 4) {
    const below = r.bottom + 6;
    top = below + h <= height - 4 ? below : Math.max(4, r.top + 4);
  }
  top = Math.min(top, height - h - 4);
  const left = Math.max(4, Math.min(r.left, overlay.clientWidth - blockbar.offsetWidth - 4));
  Object.assign(blockbar.style, { left: `${left}px`, top: `${top}px` });
}

function startHandleDrag(e) {
  if (e.button !== 0 || !state.selected || state.sourceError) return;
  e.preventDefault();
  pointer = { start: overlayPoint(e), path: state.selected, drag: state.selected, dragging: false, fromHandle: true, id: e.pointerId };
  overlay.setPointerCapture(e.pointerId);
}

function duplicateSelected() {
  const path = state.selected;
  if (!path) return;
  const parent = path.slice(0, -1);
  const index = path.at(-1) + 1;
  const copy = [...parent, index];
  // A copied form or field takes a name of its own (forms.md §2.1: the publish refuses names twice).
  if (!apply((doc) => {
    sf.edit.insert(doc, parent, index, sf.toJSON(nodeAt(doc, path)));
    for (const m of namesToMend(doc, copy)) sf.edit.setProp(doc, m.path, 'name', m.name);
  }, copy)) return;
  markNamedHere(copy);
}

// A block dragged to another place (moveArgs). A field taken into another form gets a name free there
// (forms.md §2.1), and one named here keeps following its words.
function moveBlock(from, args) {
  const to = [...args.parent, args.index];
  const moved = nodeAt(state.doc, from);
  const fromForm = moved?.type === 'Field' ? nodeAt(state.doc, from.slice(0, -1))?.props?.name ?? null : null;
  const wasNamedHere = fromForm !== null && namedHere.has(fieldKey(fromForm, moved.props.name));
  let renamed = false;
  if (!apply((doc) => {
    sf.edit.move(doc, from, args.parent, args.index);
    if (fromForm === null || nodeAt(doc, args.parent)?.props?.name === fromForm) return;
    const name = freeName(doc, to);
    if (name !== null) {
      sf.edit.setProp(doc, to, 'name', name);
      renamed = true;
    }
  }, to)) return;
  if (renamed || wasNamedHere) markNamedHere(to);
}

function removeSelected() {
  const path = state.selected;
  if (!path) return;
  const name = NAMES[nodeAt(state.doc, path).type];
  if (apply((doc) => sf.edit.remove(doc, path), null)) status(`${name}を削除しました`, '', { label: '元に戻す', run: undo });
}

// -------------------------------------------------- insertion points
// Hovering near the gap between two blocks shows a line and a "＋" there (editor-ux.md
// §4.2), so where a new block goes is visible before pressing. The gap is found the same
// way as a drop target, so adding and dragging agree on the slots.

const NO_SOURCE = [-1]; // dropTarget's `from`, for a block that is not in the tree yet
const sameInsert = (a, b) => (a && b ? samePath(a.parent, b.parent) && a.index === b.index : a === b);

function insertPointAt(point) {
  if (state.editing || state.sourceError || !insertMenu.hidden || !previewDoc()?.querySelector('main')) return null;
  const t = dropTarget(NO_SOURCE, point);
  const g = t.guide;
  const empty = !nodeAt(state.doc, t.parent).children.some((c) => c.type !== 'comment');
  if (!empty && (g.x1 === g.x2 ? Math.abs(point.x - g.x1) : Math.abs(point.y - g.y1)) > 12) return null;
  return { parent: t.parent, index: t.index, guide: g };
}

function placeInsertPoint(at) {
  insertPoint.hidden = !at;
  if (!at) return;
  const g = at.guide;
  Object.assign(insertPoint.style, { left: `${(g.x1 + g.x2) / 2}px`, top: `${(g.y1 + g.y2) / 2}px` });
}

insertPoint.addEventListener('click', () => {
  if (state.insertAt) openInsertMenu(state.insertAt, insertPoint);
});
insertPoint.addEventListener('pointerleave', (e) => {
  if (e.relatedTarget === overlay) return;
  state.insertAt = null;
  drawOverlay();
});

// The menu lists the everyday blocks first; the boxes for layout come after a rule.
// The parts of a table come last: in a table only a row fits, in a row only cells (the schema's rules).
const MENU = [['Heading', 'Text', 'Image', 'Button'], ['Card', 'Notice', 'Embed', 'Table'], ['Hero', 'Nav', 'SkipLink', 'Section', 'Stack', 'Grid'], ['NavLink', 'Row', 'HeaderCell', 'Cell']];
// A contact form is offered where its messages can be sent (formsOn, forms.md); its fields
// and button in a form only (the schema's "parents").
MENU[2].push('ContactForm');
MENU.push(FORM_MENU);
// A video, a quotation, a question and its answer, and a divider (rendering.md §7.17).
MENU[1].push('Video', 'Quote', 'Details', 'Divider');
// Lists next to paragraphs, and an item where a list is (rendering.md §7.16).
MENU[0].splice(MENU[0].indexOf('Text') + 1, 0, 'BulletList', 'NumberedList');
MENU[3].push('ListItem');
let menuTarget = null;
// The site's data types (data.md §4), from /api/ping: each is offered in the menu as a list.
let dataTypes = [];
const collectionLabel = (props) => {
  const type = dataTypes.find((t) => t.id === props.type);
  const view = { table: '・表', logos: '・ロゴ' }[props.view] ?? '';
  if (!type) return `データ一覧：${props.type}（このデータの種類はありません。何も表示されません）`;
  // Grouped by a field that is no choice of the type: the server leaves the list empty.
  if (props.group && groupChoices(type, props.group).some((c) => c.missing)) return `データ一覧：${type.label}${view}（項目「${props.group}」では分類できません。何も表示されません）`;
  return `データ一覧：${type.label}${view}（公開すると、公開中の${type.label}がここに表示されます）`;
};
// The language switch's frame (i18n.md §4): what it will hold, or that this site has one language.
const langSwitchLabel = () => (siteLangs.length > 1 ? '言語切り替え（公開すると、このページのほかの言語の版のうち公開中のものへのリンクが入ります）' : '言語切り替え（このサイトは言語が 1 つなので、何も表示されません）');

// The blocks that may go here, in the menu's order, each with what choosing it does: the menu draws
// them in groups (insert-menu.mjs). The patterns are sections, offered where a section may stand.
function menuItems(parentType) {
  const items = MENU.flat().filter((name) => placeable(parentType, TEMPLATES[name].type) && (name !== 'ContactForm' || formsOn))
    .map((name) => ({ key: name, name, label: PRESET_NAMES[name] ?? NAMES[name], run: () => insertBlock(name) }));
  if (placeable(parentType, 'Section')) {
    for (const p of insertUi.patterns.PATTERNS.filter((p) => p.needs !== 'blog' || (siteMode && ping?.blog === true))) {
      items.push({ key: p.id, name: p.id, label: p.name, keywords: p.keywords, group: 'patterns', run: () => insertBlock(p.id) });
    }
  }
  if (dataTypes.length > 0 && placeable(parentType, 'Collection')) {
    for (const type of dataTypes) items.push({ key: `Collection:${type.id}`, name: 'Collection', label: `データ一覧（${type.label}）`, run: () => insertBlock('Collection', type) });
  }
  if (siteLangs.length > 1 && placeable(parentType, 'LangSwitch')) items.push({ key: 'LangSwitch', name: 'LangSwitch', label: NAMES.LangSwitch, run: () => insertBlock('LangSwitch') });
  // A layout's own parts (classic-theme-import.md §3.7.5), in a layout only, as its kind may hold them
  // (schema.json's "layout"; the server's templateProblem says the rest, such as one Content only).
  if (layoutOpen) {
    for (const item of layoutUi.layoutMenu(schema, layoutOpen.kind, sf.toJSON(state.doc))) {
      if (placeable(parentType, item.name)) items.push({ key: `Layout:${item.name}:${item.props.kind ?? ''}`, name: item.name, label: item.label, keywords: `れいあうと ${item.name}`, group: 'layout-parts', run: () => insertLayoutPart(item) });
    }
  }
  // The site's published parts (nocode-plugins.md §3.1), and those of the plugins that are on (§4.5),
  // in a group of their own; never in a part.
  if (partsUi && !userPartOpen && placeable(parentType, 'Part')) {
    for (const row of partRows.values()) {
      const plugin = row.plugin ? ` ${row.plugin.name} ぷらぐいん` : '';
      if (partDefs.has(row.name)) items.push({ key: `Part:${row.name}`, name: 'Part', label: row.label, keywords: `きょうつうぱーつ 共通 ${row.name}${plugin}`, group: 'parts', run: () => insertBlock('Part', null, row) });
    }
  }
  return items;
}

// Only what may stand in the target is offered (source-format.md §4.1).
function fillInsertMenu(parentType) {
  if (insertUi) {
    insertUi.menu.fillMenu(insertMenu, menuItems(parentType));
    return;
  }
  insertMenu.replaceChildren();
  // The video's form (openVideoForm) made the menu a dialog.
  insertMenu.setAttribute('role', 'menu');
  insertMenu.setAttribute('aria-label', '追加する部品');
  const groups = MENU.map((names) => names.filter((name) => placeable(parentType, TEMPLATES[name].type) && (name !== 'ContactForm' || formsOn))).filter((g) => g.length > 0);
  groups.forEach((names, i) => {
    if (i > 0) insertMenu.append(document.createElement('hr'));
    for (const name of names) {
      const b = button(PRESET_NAMES[name] ?? NAMES[name], () => insertBlock(name));
      b.setAttribute('role', 'menuitem');
      insertMenu.append(b);
    }
  });
  if (dataTypes.length > 0 && placeable(parentType, 'Collection')) {
    insertMenu.append(document.createElement('hr'));
    for (const type of dataTypes) {
      const b = button(`データ一覧（${type.label}）`, () => insertBlock('Collection', type));
      b.setAttribute('role', 'menuitem');
      insertMenu.append(b);
    }
  }
  if (siteLangs.length > 1 && placeable(parentType, 'LangSwitch')) {
    insertMenu.append(document.createElement('hr'));
    const b = button(NAMES.LangSwitch, () => insertBlock('LangSwitch'));
    b.setAttribute('role', 'menuitem');
    insertMenu.append(b);
  }
}

function openInsertMenu(target, anchor) {
  menuTarget = { parent: target.parent, index: target.index };
  state.insertAt = null;
  fillInsertMenu(nodeAt(state.doc, target.parent).type);
  insertMenu.hidden = false;
  const wrap = frameWrap.getBoundingClientRect();
  const a = anchor.getBoundingClientRect();
  // A long menu scrolls in itself, on the side of the anchor with more room, and stays in the preview.
  const below = wrap.height - (a.bottom - wrap.top) - 8;
  const above = a.top - wrap.top - 8;
  if (insertUi) insertMenu.style.maxHeight = `${Math.max(160, below, above)}px`;
  const w = insertMenu.offsetWidth;
  const h = insertMenu.offsetHeight;
  let top = a.bottom - wrap.top + 4;
  if (top + h > wrap.height && a.top - wrap.top - h - 4 >= 0) top = a.top - wrap.top - h - 4;
  if (insertUi) top = Math.max(4, Math.min(top, wrap.height - h - 4));
  const left = Math.max(4, Math.min(a.left - wrap.left, wrap.width - w - 4));
  Object.assign(insertMenu.style, { left: `${left}px`, top: `${top}px` });
  if (insertUi) insertUi.menu.focusStart(insertMenu);
  else insertMenu.querySelector('button').focus();
  drawOverlay();
}

function closeInsertMenu() {
  if (insertMenu.hidden) return;
  insertMenu.hidden = true;
  menuTarget = null;
}

// A layout's part from the menu: a box for what the server fills (an empty sidebar to put parts in).
function insertLayoutPart(item) {
  const target = menuTarget;
  closeInsertMenu();
  if (!target) return;
  const node = { type: item.name, props: { ...item.props }, ...(components.get(item.name).kind === 'container' ? { children: [] } : {}) };
  if (apply((doc) => sf.edit.insert(doc, target.parent, target.index, node), [...target.parent, target.index])) {
    status(`「${item.label}」を追加しました。プレビューでは見本の値を表示します。公開すると、それぞれのページの値が入ります`, 'ok');
  }
}

function insertBlock(name, dataType = null, partRow = null) {
  if (name === 'Video') return openVideoForm();
  let target = menuTarget;
  closeInsertMenu();
  if (!target) return;
  // A part: its Part and an empty Fill for each slot, so that the source shows what may change here.
  if (name === 'Part') {
    const at = [...target.parent, target.index];
    const slots = partSlots({ type: 'Part', props: { name: partRow.name } });
    if (apply((doc) => sf.edit.insert(doc, target.parent, target.index, partsUi.core.partNode(partRow.name, slots)), at)) {
      status(`共通パーツ「${partRow.label}」を追加しました。${slots.length > 0 ? '見出しや文章はクリックして、このページ用に書き換えられます' : 'このページで変えられるところはありません'}`, 'ok');
    }
    return;
  }
  // A pattern is a section of its own (patterns.md §1): asked for in a section, it goes after the page's
  // block it was asked in, not into it (a section in a section would have its room twice).
  const pattern = insertUi?.patterns.isPattern(name) ?? false;
  const lifted = insertUi !== null && (pattern || name === 'Hero') && target.parent.length > 0;
  if (lifted) target = { parent: [], index: target.parent[0] + 1 };
  const path = [...target.parent, target.index];
  // A new row takes the shape of the table's last one. A list is of the type chosen, grouped by
  // its first choice field when it has one.
  const group = dataType ? defaultGroup(dataType) : null;
  const node = name === 'Collection' ? { type: 'Collection', props: { type: dataType.id, ...(group ? { group } : {}) } }
    : pattern ? insertUi.patterns.patternNode(sf, name, { links: { contact: insertUi.patterns.contactHref(linkChoicesNow) } })
      : name === 'Row' ? rowLike(nodeAt(state.doc, target.parent)) : withOwnNames(structuredClone(TEMPLATES[name]), state.doc, nodeAt(state.doc, target.parent));
  if (!apply((doc) => sf.edit.insert(doc, target.parent, target.index, node), path)) return;
  markNamedHere(path);
  const where = lifted ? '。パターンはセクション単位で入るため、選んでいたセクションの後ろに追加しました' : '';
  if (pattern || lifted) afterLoad = () => elementFor(path)?.scrollIntoView({ block: 'nearest' });
  if (name === 'Hero' && countTitles(state.doc) > 1) status(`ページの冒頭を追加しました${where}。ページのタイトル（見出し 1）が 2 つになったため、元からある方を削除するか、見出し 2 にしてください`, 'ok');
  else if (pattern || lifted) status(`「${insertUi.patterns.PATTERNS.find((p) => p.id === name)?.name ?? PRESET_NAMES[name]}」を追加しました${where}。仮の文はクリックしてそのまま書き換えられます`, 'ok');
  // A new heading or paragraph starts with its placeholder selected, so typing replaces it.
  if (components.get(node.type).kind === 'text') afterLoad = () => startEditing(path, null, { selectAll: true });
  else if (node.type === 'Row' && node.children.length > 0) afterLoad = () => startEditing([...path, 0], null, { selectAll: true });
  else if (node.type === 'List' && node.children.length > 0) afterLoad = () => startEditing([...path, 0], null, { selectAll: true });
}

const NOT_A_VIDEO = 'YouTube の動画のアドレスとして認識できませんでした。動画のページのアドレス（watch?v=…）、共有のアドレス（youtu.be/…）、ショート（shorts/…）か、「埋め込む」の HTML を貼ってください。再生リストとチャンネルは埋め込めません。';

// A video is added from its address (rendering.md §7.17): the menu becomes a small form that asks for
// it, and for its title for screen readers. An Embed's place must be one video's, and an id made up
// here as a placeholder could be somebody's real video, so nothing is added until it is given.
function openVideoForm() {
  insertMenu.replaceChildren();
  insertMenu.setAttribute('role', 'dialog');
  insertMenu.setAttribute('aria-label', '動画（YouTube）を追加');
  const form = document.createElement('form');
  form.className = 'video-form';
  const row = (id, words, input) => {
    const label = document.createElement('label');
    label.htmlFor = id;
    label.textContent = words;
    input.id = id;
    input.type = 'text';
    return [label, input];
  };
  const src = document.createElement('input');
  const title = document.createElement('input');
  const hint = document.createElement('p');
  hint.className = 'note';
  hint.textContent = 'YouTube の「共有」でコピーしたアドレスか、「埋め込む」の HTML を貼り付けます。開始時刻（t=）も引き継ぎます。Cookie を使わない形（youtube-nocookie.com）で埋め込みます。';
  const problem = document.createElement('p');
  problem.className = 'problem';
  problem.setAttribute('aria-live', 'polite');
  // The title YouTube's "埋め込む" gives is taken while the title is still empty.
  src.addEventListener('input', () => {
    problem.textContent = '';
    if (title.value.trim() === '') title.value = embedTitleFrom(src.value) ?? '';
  });
  const actions = document.createElement('div');
  actions.className = 'link-actions';
  const add = button('追加', () => {}, 'primary');
  add.type = 'submit';
  // Back to the list, where the menu stands.
  actions.append(add, button('戻る', () => {
    fillInsertMenu(nodeAt(state.doc, menuTarget.parent).type);
    insertMenu.querySelector('button').focus();
  }));
  form.append(...row('video-src', '動画のアドレス', src), hint, ...row('video-title', '動画のタイトル（読み上げ用）', title), problem, actions);
  form.addEventListener('submit', (e) => {
    e.preventDefault();
    const place = embedSrcFrom(src.value);
    // Only YouTube's own addresses of one video become an embed here (a map has its own item).
    if (!place || youtubeEmbedFrom(place) !== place) {
      problem.textContent = NOT_A_VIDEO;
      src.focus();
      return;
    }
    const target = menuTarget;
    closeInsertMenu();
    const named = title.value.trim() !== '';
    const node = { type: 'Embed', props: { src: place, title: named ? title.value.trim() : TEMPLATES.Video.props.title } };
    if (!apply((doc) => sf.edit.insert(doc, target.parent, target.index, node), [...target.parent, target.index])) return;
    status(named ? '動画を追加しました' : '動画を追加しました。右の「説明（読み上げ用）」に動画のタイトルを入力すると、読み上げで何の動画か伝わります', 'ok');
  });
  insertMenu.append(form);
  // The form is wider than the list was: keep it inside the preview.
  const wrap = frameWrap.getBoundingClientRect();
  insertMenu.style.left = `${Math.max(4, Math.min(parseFloat(insertMenu.style.left) || 4, wrap.width - insertMenu.offsetWidth - 4))}px`;
  insertMenu.style.top = `${Math.max(4, Math.min(parseFloat(insertMenu.style.top) || 4, wrap.height - insertMenu.offsetHeight - 4))}px`;
  src.focus();
}

// Level-1 headings in the page: a page has one title.
function countTitles(node) {
  const own = node.type === 'Heading' && node.props?.level === '1' ? 1 : 0;
  return own + (node.children ?? []).reduce((n, c) => n + (c.children ? countTitles(c) : 0), 0);
}

// ------------------------------------------------------------------ tables

// Whether a block of `type` may stand in `parentType`: the schema's "children" and "parents".
function placeable(parentType, type) {
  const parent = components.get(parentType);
  const comp = components.get(type);
  if (!comp) return true;
  if (parent?.children && !parent.children.includes(type)) return false;
  return !comp.parents || comp.parents.includes(parentType);
}

const cellLike = (cell, i) => (cell?.type === 'HeaderCell'
  ? { type: 'HeaderCell', props: { ...cell.props }, children: [{ type: 'text', value: cell.props.scope === 'col' ? '見出し' : '項目' }] }
  : { type: 'Cell', props: {}, children: [{ type: 'text', value: i === 0 ? '項目' : '内容' }] });

// A new row shaped like the table's last row (its header cells stay header cells).
function rowLike(table) {
  const last = [...(table.children ?? [])].reverse().find((c) => c.type === 'Row');
  const cells = last?.children.filter((c) => c.type !== 'comment') ?? [];
  return { type: 'Row', props: {}, children: (cells.length > 0 ? cells : [null, null]).map((c, i) => cellLike(c?.type === 'HeaderCell' && c.props.scope === 'col' ? { ...c, type: 'Cell' } : c, i)) };
}

// Adds a row at the end, adds a cell to the end of every row, or takes the last cell off every row.
function tableEdit(path, what) {
  const table = nodeAt(state.doc, path);
  const rows = table.children.map((c, i) => [c, i]).filter(([c]) => c.type === 'Row');
  apply((doc) => {
    if (what === 'row') sf.edit.insert(doc, path, table.children.length, rowLike(table));
    for (const [row, i] of what === 'row' ? [] : rows) {
      const cells = row.children.filter((c) => c.type !== 'comment');
      if (what === 'column') {
        const allHeads = cells.length > 0 && cells.every((c) => c.type === 'HeaderCell' && c.props.scope === 'col');
        sf.edit.insert(doc, [...path, i], row.children.length, allHeads ? cellLike(cells[0], 1) : cellLike(null, 1));
      } else if (cells.length > 1) {
        sf.edit.remove(doc, [...path, i, row.children.lastIndexOf(cells.at(-1))]);
      }
    }
  }, path);
}

insertMenu.addEventListener('keydown', (e) => {
  const items = [...insertMenu.querySelectorAll('button')];
  const i = items.indexOf(document.activeElement);
  if (e.key === 'Escape') {
    e.preventDefault();
    e.stopPropagation();
    closeInsertMenu();
  } else if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && insertMenu.getAttribute('role') === 'menu') {
    // The video's form (openVideoForm) keeps the arrows for its fields.
    e.preventDefault();
    items[(i + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus();
  }
});
document.addEventListener('pointerdown', (e) => {
  if (!insertMenu.hidden && !insertMenu.contains(e.target)) closeInsertMenu();
}, true);

// ------------------------------------------------------------------- lists
// Writing in a list as in a word processor (rendering.md §7.16, editor-ux.md §3.9): Enter makes the
// next item and leaves the list from an empty one, Backspace at an item's head joins it to the one
// before, Delete at its end takes in the next. What each does to the page is in lists-core.mjs; here
// the words around the caret are read, and the result is written as one edit (one undo step).

// The keys of an item being written. True when the key was taken.
function onItemKey(e) {
  const { el, path: itemPath } = state.editing;
  if (e.ctrlKey || e.metaKey || e.altKey) return false;
  if (e.key === 'Enter' && !e.shiftKey) {
    e.preventDefault();
    const cut = cutAtCaret();
    if (!cut) return true;
    const { path } = stopEditing();
    const { before, after } = cut;
    writeListEdit((doc) => (before.length === 0 && after.length === 0 ? leaveList(sf, doc, path) : splitItem(sf, doc, path, before, after)));
    return true;
  }
  if (e.key === 'Backspace' && !e.shiftKey && caretAtEdge(el, 'start')) {
    e.preventDefault();
    const own = inlineFromDom(el);
    const { path } = stopEditing();
    writeListEdit((doc) => joinPrevious(sf, doc, path, own));
    return true;
  }
  if (e.key === 'Delete' && !e.shiftKey && caretAtEdge(el, 'end')) {
    const own = inlineFromDom(el);
    if (joinNext(sf, sf.parse(state.source), itemPath, own) === null) return false;
    e.preventDefault();
    stopEditing();
    writeListEdit((doc) => joinNext(sf, doc, itemPath, own));
    return true;
  }
  if (e.key === 'Tab') {
    // Lists do not nest yet, so Tab does not indent; it stays in the item rather than leaving it.
    e.preventDefault();
    status('リストの中にリストはまだ作成できません（字下げは 1 段だけです）');
    return true;
  }
  return false;
}

// Backspace at a paragraph's head joins it to the paragraph (or the list's last item) before it, and
// Delete at its end takes in the paragraph after it, as in a word processor (editor-ux.md §3.13; what
// each does to the page is in paragraphs-core.mjs). Tried on a copy of the page first: with nothing
// to join with, or words that may not stand there, the key does what it did before (nothing at the
// edge of the words) and what is being written stays as it is. True when the key was taken.
function onParagraphKey(e) {
  if (e.ctrlKey || e.metaKey || e.altKey || e.shiftKey) return false;
  const back = e.key === 'Backspace';
  if (!back && e.key !== 'Delete') return false;
  const { el, path } = state.editing;
  if (!caretAtEdge(el, back ? 'start' : 'end')) return false;
  const own = inlineFromDom(el);
  const join = back ? joinParagraphPrevious : joinParagraphNext;
  try {
    if (join(sf, sf.parse(state.source), path, own) === null) return false;
  } catch {
    return false;
  }
  e.preventDefault();
  stopEditing();
  // The words written so far and the joining are one edit: one undo step.
  writeListEdit((doc) => join(sf, doc, path, own));
  return true;
}

// Whether the block being written is empty in the source and still is: a paragraph or an item, which
// finishEditing would remove (onEditKey's Ctrl+Z leaves it as it is instead).
function stillEmpty(ed) {
  const node = nodeAt(state.doc, ed.path);
  return (node.type === 'Text' || node.type === 'ListItem') && node.children.length === 0 && inlineFromDom(ed.el).length === 0;
}

// Runs one list edit, then goes on writing where it says. Run first on a copy, so the block it
// leads to is selected with the edit. False when the edit was refused.
function writeListEdit(edit) {
  let at;
  try {
    at = edit(sf.parse(state.source));
  } catch (e) {
    status(describeError(e), 'error');
    render();
    return false;
  }
  if (!apply((doc) => edit(doc), at.path)) {
    render();
    return false;
  }
  afterLoad = () => {
    startEditing(at.path, null, { atStart: true });
    if (at.caret > 0) placeCaret(elementFor(at.path), at.caret);
  };
  return true;
}

// Whether the caret stands at the very start (or end) of the words being written: nothing but empty
// wrappers or the browser's trailing <br> between it and that edge.
function caretAtEdge(el, edge) {
  const d = previewDoc();
  const sel = d.getSelection();
  if (!sel.rangeCount || !sel.isCollapsed || !el.contains(sel.anchorNode)) return false;
  const r = d.createRange();
  if (edge === 'start') {
    r.setStart(el, 0);
    r.setEnd(sel.anchorNode, sel.anchorOffset);
  } else {
    r.setStart(sel.anchorNode, sel.anchorOffset);
    r.setEnd(el, el.childNodes.length);
  }
  return inlineFromDom(r.cloneContents()).length === 0;
}

// Puts the caret after `offset` characters of the words in `el` (where two joined items meet).
function placeCaret(el, offset) {
  if (!el) return;
  const d = previewDoc();
  const walker = d.createTreeWalker(el, 4 /* NodeFilter.SHOW_TEXT */);
  let left = offset;
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    if (left <= node.length) {
      const range = d.createRange();
      range.setStart(node, left);
      range.collapse(true);
      const sel = d.getSelection();
      sel.removeAllRanges();
      sel.addRange(range);
      return;
    }
    left -= node.length;
  }
}

// A paragraph whose words so far are a list's mark ("・", "- ", "1. ") becomes a list. `data` is what
// was just typed (or what the IME handed over): only the key that completes the mark does it. The
// words as typed are saved first and the list made after, as two steps, so one Ctrl+Z gives back the
// paragraph with its mark, and the next key there does not make the list again.
function autoList(data) {
  const ed = state.editing;
  if (!ed || ed.composing || !data) return;
  setTimeout(() => {
    if (state.editing !== ed || ed.composing) return;
    const node = nodeAt(state.doc, ed.path);
    if (node?.type !== 'Text' || !placeable(nodeAt(state.doc, ed.path.slice(0, -1)).type, 'List')) return;
    const d = previewDoc();
    const sel = d.getSelection();
    if (!sel.rangeCount || !sel.isCollapsed || !ed.el.contains(sel.anchorNode)) return;
    const head = d.createRange();
    head.setStart(ed.el, 0);
    head.setEnd(sel.anchorNode, sel.anchorOffset);
    const typed = head.toString();
    const marker = listMarker(typed);
    const plain = (s) => s.replace(/\u00a0/g, ' ');
    if (!marker || !plain(typed).endsWith(plain(data))) return;
    const words = inlineFromDom(ed.el);
    const rest = withoutMarker(words, typed);
    if (!rest) return;
    const { path } = stopEditing();
    if (!apply((doc) => sf.edit.setInline(doc, path, words), path)) {
      render();
      return;
    }
    if (!writeListEdit((doc) => paragraphToList(sf, doc, path, marker.ordered, rest))) return;
    status(`${marker.ordered ? '番号つきリスト' : '箇条書き'}にしました。文章に戻すときは、続けて Ctrl+Z を押します`, 'ok');
  }, 0);
}

// ------------------------------------------------- forms' and fields' names (forms.md §2.1)

// The fields this editor named while the page has been open (inserted, copied, given a name free in
// their form), as keys of their form's name and their own: their names follow what they say until the
// page is published, scheduled or asked to be published. Names read from the source never change by
// themselves; a key no longer matched (a form renamed by hand, the source edited) leaves its field as read.
const namedHere = new Set();

function markNamedHere(path) {
  const node = nodeAt(state.doc, path);
  if (!node) return;
  const markForm = (form) => {
    for (const f of form.children ?? []) if (f.type === 'Field') namedHere.add(fieldKey(form.props.name, f.props.name));
  };
  if (node.type === 'Field') {
    const form = nodeAt(state.doc, path.slice(0, -1));
    if (form?.type === 'Form') namedHere.add(fieldKey(form.props.name, node.props.name));
    return;
  }
  // A form, or a block with forms in it (a copied section).
  const walk = (n) => (n.type === 'Form' ? markForm(n) : (n.children ?? []).forEach(walk));
  walk(node);
}

// The forms' and fields' names of the published version, which are kept as they are.
let liveKeys = { source: undefined, keys: new Set() };
function liveNames() {
  if (liveKeys.source !== saving.publishedSource) {
    let keys = new Set();
    try {
      if (typeof saving.publishedSource === 'string') keys = nameKeys(sf.parse(saving.publishedSource));
    } catch {
      // A version the source format no longer reads: nothing of it to keep.
    }
    liveKeys = { source: saving.publishedSource, keys };
  }
  return liveKeys.keys;
}

// Whether the field at $path still follows its words (named here, and not on the published page).
function nameFollows(node, path) {
  if (node?.type !== 'Field') return false;
  const key = fieldKey(nodeAt(state.doc, path.slice(0, -1))?.props?.name ?? '', node.props.name);
  return namedHere.has(key) && !liveNames().has(key);
}

// A field's name made anew from what it says now (followedName), in the edit that changed it.
function followName(doc, path) {
  const form = nodeAt(doc, path.slice(0, -1));
  const field = nodeAt(doc, path);
  if (form?.type !== 'Form' || field?.type !== 'Field') return;
  const name = followedName(form, field, field.props, { namedHere, live: liveNames() });
  if (name === null) return;
  namedHere.add(fieldKey(form.props.name, name));
  sf.edit.setProp(doc, path, 'name', name);
}

// ---------------------------------------------------------- property panel

// Which of the panel's <details> are open (and whether a name is being typed), kept while the panel
// is rebuilt for the same block.
let panelOpen = { at: null, open: new Set() };
function panelState() {
  const at = JSON.stringify(state.selected);
  if (panelOpen.at !== at) panelOpen = { at, open: new Set() };
  return panelOpen.open;
}

function panelDetails(which, words, open = false) {
  const kept = panelState();
  const d = document.createElement('details');
  d.className = 'panel-details';
  const s = document.createElement('summary');
  s.textContent = words;
  d.append(s);
  d.open = open || kept.has(which);
  d.addEventListener('toggle', () => (d.open ? kept.add(which) : kept.delete(which)));
  return d;
}

// `labelled`: the control the label names, when `control` holds more than one (a link's address).
function field(labelText, attrName, control, labelled = control) {
  const row = document.createElement('div');
  row.className = 'field';
  const label = document.createElement('label');
  const id = `f-${attrName}`;
  label.htmlFor = id;
  label.textContent = `${labelText} `;
  if (sourceShown()) {
    const code = document.createElement('code');
    code.textContent = attrName;
    label.append(code);
  }
  labelled.id = id;
  row.append(label, control);
  return row;
}

function attrControl(attr, value, onChange) {
  // A select field's choices, one to a line (forms.md).
  if (attr.type === 'choices') {
    const ta = document.createElement('textarea');
    ta.rows = 4;
    ta.value = textFromChoices(value);
    ta.addEventListener('change', () => onChange(choicesFromText(ta.value)));
    return ta;
  }
  let options = null;
  if (attr.type === 'enum') options = attr.values;
  else if (attr.type === 'space') options = schema.tokens.space;
  // A short range is a list to pick from; a long one (a picture's size) is typed.
  else if (attr.type === 'int' && attr.max - attr.min < 24) options = Array.from({ length: attr.max - attr.min + 1 }, (_, i) => String(attr.min + i));
  if (attr.type === 'int' && !options) {
    const input = document.createElement('input');
    Object.assign(input, { type: 'number', min: String(attr.min), max: String(attr.max), step: '1', value: value ?? '' });
    input.inputMode = 'numeric';
    input.addEventListener('change', () => onChange(input.value === '' && !attr.required ? null : input.value));
    return input;
  }
  if (options) {
    const select = document.createElement('select');
    if (!attr.required) select.add(new Option(NONE_OF[attr.name] ?? '（指定なし）', ''));
    for (const v of options) {
      const label = VALUES_OF[attr.name]?.[v] ?? (attr.type === 'space' ? SPACE_WORDS[v] ?? v : VALUES[v] ?? v);
      select.add(new Option(sourceShown() && label !== v ? `${label} (${v})` : label, v));
    }
    select.value = value ?? '';
    select.addEventListener('change', () => onChange(select.value === '' ? null : select.value));
    return select;
  }
  const input = document.createElement('input');
  input.type = 'text';
  input.value = value ?? '';
  // An Embed's place may be pasted as the whole <iframe> a map service gives; its src is taken.
  // A YouTube video's address becomes its embed; one of YouTube's that is no video is said so, and
  // what was typed stays in the field.
  const read = () => (attr.type === 'embed' ? embedSrcFrom(input.value) : input.value);
  input.addEventListener('change', () => {
    const value = read();
    if (value === null) status(NOT_A_VIDEO, 'error');
    else onChange(value === '' && !attr.required ? null : value);
  });
  return input;
}

// A list's type, or the field it is grouped by, chosen from the site's types (/api/ping) instead of
// typed: the field, and under it why the list shows nothing when what is chosen is not declared. A
// value that is not among them stays chosen, so opening a page never changes it. Changing the type
// also changes the grouping when the new type has no choice field of that name: both in one edit,
// so one undo takes back both.
function collectionFields(name, props, path) {
  const type = dataTypes.find((t) => t.id === props.type) ?? null;
  const choices = name === 'type' ? typeChoices(dataTypes, props.type) : groupChoices(type, props.group);
  const select = document.createElement('select');
  for (const c of choices) select.add(new Option(sourceShown() && c.value !== '' && !c.missing ? `${c.label} (${c.value})` : c.label, c.value));
  select.value = props[name] ?? '';
  const row = field(name === 'type' ? '表示するデータの種類' : '分類する項目', name, select);
  const nodes = [row];
  // A type not declared says it for both (its grouping cannot be right either).
  if (choices.some((c) => c.missing && c.value === select.value) && (name === 'type' || type !== null)) {
    const note = document.createElement('p');
    note.className = 'note problem';
    note.id = `f-${name}-problem`;
    note.textContent = name === 'type'
      ? 'このデータの種類はサイトにありません。このままでは公開しても何も表示されません。データの種類を選び直してください。'
      : 'この項目では分類できません（選択肢の項目ではありません）。このままでは公開しても何も表示されません。項目を選び直してください。';
    select.setAttribute('aria-describedby', note.id);
    select.setAttribute('aria-invalid', 'true');
    nodes.push(note);
  }
  select.addEventListener('change', () => {
    const value = select.value === '' ? null : select.value;
    if (name === 'group') return apply((doc) => sf.edit.setProp(doc, path, 'group', value), path);
    const group = groupAfter(dataTypes.find((t) => t.id === value), props.group);
    apply((doc) => {
      sf.edit.setProp(doc, path, 'type', value);
      if (group !== (props.group ?? null)) sf.edit.setProp(doc, path, 'group', group);
    }, path);
  });
  return nodes;
}

// A form renamed: the fields named here keep following their words under its new name.
function rekeyForm(before, after) {
  for (const key of [...namedHere]) {
    if (key.startsWith(`${before}\n`)) namedHere.add(fieldKey(after, key.slice(before.length + 1)));
  }
}

// A form's or a field's name (forms.md §2.1), at the end of the panel under 「識別名」: shown, and typed
// only after 「変更」. Said above it when another has the same name (the publish would be refused), with
// a button that gives it one of its own.
function nameControls(node, path) {
  const out = [];
  const isForm = node.type === 'Form';
  const formName = isForm ? node.props.name : nodeAt(state.doc, path.slice(0, -1))?.props?.name ?? '';
  const follows = nameFollows(node, path);
  const words = { name: 'name', words: '識別名' };
  const clash = freeName(state.doc, path) !== null;
  if (clash) {
    const problem = document.createElement('p');
    problem.className = 'note problem';
    problem.textContent = isForm ? 'このページに、同じ識別名のフォームがほかにもあります。このままでは公開できません。'
      : 'このフォームに、同じ識別名の欄がほかにもあります。このままでは公開できません。';
    const actions = document.createElement('div');
    actions.className = 'table-actions';
    actions.append(button('識別名を自動で変更', () => {
      const before = node.props.name;
      let after = null;
      const done = apply((doc) => {
        after = freeName(doc, path);
        if (after !== null) sf.edit.setProp(doc, path, 'name', after);
      }, path, words);
      if (!done || after === null) return;
      if (isForm) rekeyForm(before, after);
      else markNamedHere(path);
      status(`識別名を「${after}」に変更しました`, 'ok');
    }));
    out.push(problem, actions);
  }
  const kept = panelState();
  const typing = kept.has('name-typing');
  const d = panelDetails('name', '識別名', typing || clash);
  const row = document.createElement('div');
  row.className = 'name-row';
  const hint = document.createElement('p');
  hint.className = 'note';
  hint.id = 'f-name-hint';
  const after = isForm ? 'お問い合わせ一覧で、どのフォームから届いたかを示すために表示されます。公開した後に変更すると、変更前に届いたものと表示が分かれ、変更前に開かれたページからは送信できなくなります。'
    : follows ? '見出しから自動で設定しています（日本語の見出しでは、自動入力の種類か番号になります）。見出しを変更すると識別名も自動で変更され、公開した後は変更されません。'
      : '送信された内容は、この識別名で区別されます。公開した後に変更すると、変更前に開かれたページからは送信できなくなります。';
  if (!typing) {
    const code = document.createElement('code');
    code.className = 'type-code';
    code.textContent = node.props.name;
    row.append(code, button('変更', () => {
      kept.add('name-typing');
      kept.add('name');
      propsKey = null;
      renderProps();
      $('f-name')?.focus();
    }));
    hint.textContent = after;
    d.append(row, hint);
  } else {
    // Read when it is left or Enter is pressed, as the panel's other fields; Esc puts the name back.
    const input = document.createElement('input');
    Object.assign(input, { type: 'text', id: 'f-name', value: node.props.name, autocomplete: 'off', spellcheck: false });
    input.setAttribute('autocapitalize', 'off');
    input.setAttribute('aria-label', '識別名');
    input.setAttribute('aria-describedby', 'f-name-hint');
    const problem = document.createElement('p');
    problem.className = 'note problem';
    problem.id = 'f-name-problem';
    problem.setAttribute('aria-live', 'polite');
    input.addEventListener('keydown', (e) => {
      if (e.key !== 'Escape') return;
      input.value = nodeAt(state.doc, path)?.props?.name ?? '';
      problem.textContent = '';
      input.removeAttribute('aria-invalid');
    });
    input.addEventListener('change', () => {
      const read = readName(input.value, namesTaken(state.doc, path) ?? new Set());
      if (read.problem) {
        problem.textContent = nameProblemWords(read.problem, node.type);
        input.setAttribute('aria-invalid', 'true');
        input.setAttribute('aria-describedby', 'f-name-problem f-name-hint');
        return;
      }
      const before = node.props.name;
      if (read.name === before) {
        input.value = before;
        return;
      }
      kept.delete('name-typing');
      if (!apply((doc) => sf.edit.setProp(doc, path, 'name', read.name), path, words)) {
        kept.add('name-typing');
        return;
      }
      // A name typed is kept as it is from now on.
      if (isForm) rekeyForm(before, read.name);
      else namedHere.delete(fieldKey(formName, read.name));
      status(`識別名を「${read.name}」に変更しました`, 'ok');
    });
    row.append(input);
    hint.textContent = `英小文字で始まる、英小文字・数字・ハイフンの名前（32 文字まで）。${after}`;
    d.append(row, problem, hint);
  }
  out.push(d);
  return out;
}

// A picture's place (src): in the server's editor chosen with 「画像を選択…」 or 「メディアから選択…」, and
// typed only under 「アドレスを入力」 (a picture on another site). Without the server, typed as before
// (there is nowhere to upload to). A typed one takes its own size from the picture (putTypedImage).
function imageSourceControls(path, node, attr, words) {
  const input = document.createElement('input');
  Object.assign(input, { type: 'text', value: node.props.src ?? '', autocomplete: 'off', spellcheck: false });
  input.setAttribute('inputmode', 'url');
  input.addEventListener('change', () => putTypedImage(path, input.value.trim(), words));
  if (!serverMode) return [field(words, attr.name, input)];
  const d = panelDetails('src', 'アドレスを入力（ほかのサイトの画像など）');
  d.append(field('画像のアドレス', attr.name, input));
  return [uploadControl(path), d];
}

// A picture's own size, at the end of the panel under 「元のサイズ」: read from the picture with
// 「画像から取得」, or typed (rarely).
function imageSizeControl(path, node, comp) {
  const words = imageSizeWords(node.props);
  const d = panelDetails('size', words ? `元のサイズ（${words}）` : '元のサイズ（未設定）');
  const actions = document.createElement('div');
  actions.className = 'table-actions';
  actions.append(button('画像から取得', () => readImageSize(path)));
  d.append(actions);
  for (const name of ['width', 'height']) {
    const attr = comp.attributes.find((a) => a.name === name);
    const label = ATTRS_OF.Image[name];
    d.append(field(label, name, attrControl(attr, node.props[name], (v) => apply((doc) => sf.edit.setProp(doc, path, name, v), path, { name, words: label }))));
  }
  const note = document.createElement('p');
  note.className = 'note';
  note.textContent = '画像を選ぶと自動で入力されます。読み込み中に表示が崩れないよう、画像の場所を先に確保するための値です。実際の画像と違う値にすると、表示されるサイズも変わります。';
  d.append(note);
  return d;
}

// A picture's own size as the browser loads it ({ width, height }), or null: not loaded within 10 s,
// or not a picture. Read from the address as the preview reads it (relative to the editor's page).
function sizeOfImage(src) {
  return new Promise((resolve) => {
    let url;
    try {
      url = new URL(src, document.baseURI).href;
    } catch {
      resolve(null);
      return;
    }
    const img = new Image();
    const finish = (size) => {
      clearTimeout(timer);
      img.onload = null;
      img.onerror = null;
      resolve(size);
    };
    const timer = setTimeout(() => finish(null), 10_000);
    img.onload = () => finish({ width: img.naturalWidth, height: img.naturalHeight });
    img.onerror = () => finish(null);
    img.src = url;
  });
}

async function readImageSize(path) {
  const src = nodeAt(state.doc, path)?.props?.src;
  if (typeof src !== 'string' || src === '') return;
  status('画像のサイズを読み取っています…');
  const read = await sizeOfImage(src);
  // Another picture chosen meanwhile: this answer is not its.
  if (nodeAt(state.doc, path)?.props?.src !== src) return;
  const size = read && imageSizeProps(read.width, read.height);
  if (!size) {
    status('画像からサイズを読み取れませんでした。画像が表示されるか確認してください', 'error');
    return;
  }
  if (apply((doc) => {
    sf.edit.setProp(doc, path, 'width', size.width);
    sf.edit.setProp(doc, path, 'height', size.height);
  }, path)) status(`元のサイズを ${size.width} × ${size.height} px にしました`, 'ok');
}

// A picture's address typed: put with the size read from it (none when it cannot be read, as for an
// upload), in one edit.
async function putTypedImage(path, src, words) {
  const field = { name: 'src', words };
  if (src === '' || nodeAt(state.doc, path)?.props?.src === src) {
    apply((doc) => sf.edit.setProp(doc, path, 'src', src), path, field);
    return;
  }
  status('画像を読み込んでいます…');
  const size = await sizeOfImage(src);
  if (nodeAt(state.doc, path)?.type !== 'Image') return;
  putImage(path, { src, width: size?.width, height: size?.height }, field);
}

function button(text, onClick, cls = '') {
  const b = document.createElement('button');
  b.type = 'button';
  b.textContent = text;
  if (cls) b.className = cls;
  b.addEventListener('click', onClick);
  return b;
}

function moveBy(delta) {
  const path = state.selected;
  if (!path) return;
  const parent = path.slice(0, -1);
  const i = path.at(-1);
  const siblings = nodeAt(state.doc, parent).children;
  // Skip comments so one click always passes one visible block.
  let j = i + delta;
  while (j >= 0 && j < siblings.length && siblings[j].type === 'comment') j += delta;
  if (j < 0 || j >= siblings.length) return;
  // Counted after detaching: index j lands after sibling j going forward, before it going back.
  apply((doc) => sf.edit.move(doc, path, parent, j), [...parent, j]);
}

let propsKey = null;
// A blog post's categories and tags in the right panel (terms-panel.mjs, taxonomy.md §6.1); null elsewhere.
let termsBox = null;
// A blog post's featured picture (featured-panel.mjs, blog.md §15): in the right panel after them, when loaded.
let featuredBox = null;
// A page's or a post's title for search results and "not shown in search engines" (seoPanel,
// wp-import.md §12.9): in the right panel after them; null where the page has no names of its own.
let seoBox = null;
// Whether they are open from the toolbar instead (set by the popover's toggle: a browser without the
// Popover API never opens it, and nothing here asks it about :popover-open).
let termsInPopover = false;

// Whether a block holds parts that belong in layouts only (schema.json's "layout": Content, PostDate…).
const LAYOUT_ONLY = new Set(schema.components.filter((c) => c.layout).map((c) => c.name));
const holdsLayoutParts = (node) => LAYOUT_ONLY.has(node.type) || (node.children ?? []).some((c) => c.type !== 'text' && holdsLayoutParts(c));

// 「レイアウトを使わない」: a check box with what it does, in the panel while nothing is chosen.
function layoutChoice() {
  const wrap = document.createElement('div');
  wrap.className = 'layout-choice';
  const box = Object.assign(document.createElement('input'), { type: 'checkbox', id: 'layout-none', checked: layoutNone });
  const label = Object.assign(document.createElement('label'), { htmlFor: 'layout-none', textContent: 'レイアウトを使わない' });
  const of = layoutUi.layoutOf(layoutOfPage);
  const name = layoutUi.layoutTitle(of.kind, of.lang ? LANG_WORDS[of.lang] ?? of.lang : null);
  const note = Object.assign(document.createElement('p'), { className: 'note', textContent: layoutNone
    ? `${name}を使わず、今の決まった見た目で表示しています。印を外すと、レイアウトに入れて表示します。`
    : `${name}に入れて表示しています（周りの薄い部分）。全幅で見せたいページなどは、印を付けるとレイアウトを使わずに表示します。` });
  box.addEventListener('change', () => saveLayoutChoice(box.checked));
  const row = document.createElement('div');
  row.className = 'layout-choice-row';
  row.append(box, label);
  wrap.append(row, note);
  return wrap;
}

function renderProps() {
  renderBlockbar();
  const panel = $('props');
  const path = state.selected;
  const node = path && nodeAt(state.doc, path);
  // Ending an edit re-renders on pointerdown, before the click that ended it lands.
  // Rebuilding an unchanged panel would remove the control under that click.
  // A form's or a field's name may clash, or stop following its words, by edits elsewhere.
  const named = node?.type === 'Form' || node?.type === 'Field' ? [freeName(state.doc, path), nameFollows(node, path)] : null;
  // A Part's panel shows its Fills and its part's state, which change without its own attributes.
  const part = node?.type === 'Part' ? [sf.toJSON(node).children, partRows.get(node.props.name) ?? null, partDefs.has(node.props.name)] : null;
  // On a part's own page, a block's slot switch says its name to show and whether it is published, and
  // whether its name marks another block too (they change with the part's names kept, and elsewhere).
  const slotKey = userPartOpen && partsUi && node && partsUi.core.SLOT_TYPES.includes(node.type)
    ? [partMetaNow?.slots ?? null, partRows.get(partsUi.core.partNameOf(pageId)) ?? null, partsUi.core.slotsOf(sf.toJSON(state.doc).children), typeof node.props.slot === 'string' ? partsUi.core.slotCount(sf.toJSON(state.doc).children, node.props.slot) : 0] : null;
  const key = JSON.stringify([path, node?.type, node?.props, sourceShown(), named, part, partsOn, layoutOfPage, layoutNone, slotKey]);
  if (key === propsKey) return;
  propsKey = key;
  panel.replaceChildren();
  if (!node) {
    // A blog post's categories and tags, while nothing is selected (taxonomy.md §6.1), unless they
    // are open from the toolbar (one element, in one place at a time).
    if (termsBox && !termsInPopover) panel.append(termsBox.element);
    if (featuredBox) panel.append(featuredBox.element);
    if (seoBox) panel.append(seoBox.element);
    // Written in its layout or not (classic-theme-import.md §8.3 の 3), where its kind has one published.
    if (layoutOfPage !== null) panel.append(layoutChoice());
    const p = document.createElement('p');
    p.className = 'empty';
    p.textContent = 'プレビューの部品をクリックすると、ここで設定を変更できます。見出しや文章は、クリックした場所からそのまま入力できます。部品を選ぶと表示される ⠿ をドラッグすると移動でき、部品のあいだにマウスを置くと表示される ＋ で部品を追加できます。';
    // The same by the keyboard alone (editor-ux.md §4.3).
    const keys = document.createElement('p');
    keys.className = 'empty';
    keys.textContent = 'キーボードでは、Tab でプレビューに移り、↑↓ で部品を選択、Enter で入力を始め、Esc で終えます。Alt+↑↓ で前後へ、Ctrl+X のあと移動先を選んで Ctrl+V でほかの場所へ移動できます。';
    panel.append(p, keys);
    return;
  }
  const comp = components.get(node.type);
  const h = document.createElement('h2');
  h.textContent = NAMES[node.type] ?? node.type;
  // Names from the source are shown only to those who read the source (editor-ux.md §7).
  if (sourceShown()) {
    const code = document.createElement('code');
    code.textContent = `<${node.type}>`;
    h.append(code);
  }
  panel.append(h);

  // A Part (nocode-plugins.md §3.1): its part, its slots, and the ways to the part and out of it.
  if (node.type === 'Part') {
    if (!partsUi) return;
    panel.append(...partsUi.ui.partPanel({
      sf,
      node: sf.toJSON(node),
      path,
      row: partRows.get(node.props.name) ?? null,
      def: partDefs.get(node.props.name) ?? null,
      field,
      button,
      linkPicker: ({ id, value, onChange }) => {
        if (linkChoicesNow) {
          const picker = linkPicker({ id: `f-${id}`, value, choices: linkChoicesNow, onChange });
          return field('リンク先', id, picker.el, picker.labelled);
        }
        const input = Object.assign(document.createElement('input'), { type: 'text', value, id });
        input.addEventListener('change', () => onChange(input.value.trim()));
        return field('リンク先', id, input);
      },
      chooseImage: async (slot, current, opener) => {
        if (!mediaUi) return;
        const chosen = await mediaUi.chooseMedia({ kind: 'image', current, opener });
        if (chosen) setFill(path, slot, 'src', chosen.src);
      },
      setFill: (slot, attr, value) => setFill(path, slot, attr, value),
      revertFill: (slot) => revertFill(path, slot),
      removeFill: (i) => apply((doc) => sf.edit.remove(doc, [...path, i]), path),
      detach: () => detachPart(path),
      openPart: () => {
        location.href = `index.html#p=${partsUi.core.partIdOf(node.props.name)}`;
      },
    }));
    return;
  }

  for (const attr of comp.attributes) {
    // A part's slot (source-format.md §13) is not a field: on a part's own page it is the switch below
    // (slotSwitchFor, v1's A6), and a page takes one off only (pageSlotNote).
    if (attr.name === 'slot') continue;
    // A field shows what its kind uses (forms.md).
    if (node.type === 'Field' && !fieldAttrShown(node.props.type, attr.name)) continue;
    // A form's and a field's name: made here, shown at the end under 「識別名」 (forms.md §2.1).
    if ((node.type === 'Form' || node.type === 'Field') && attr.name === 'name') continue;
    // A list's plugin display (display-templates.md §3): chosen among the plugins' when the server has
    // them (§8, PR 4); until then not offered as a name to type. A source that has one keeps it.
    if (node.type === 'Collection' && attr.name === 'display') continue;
    const words = (node.type === 'Field' ? fieldAttrWords(node.props.type, attr.name) : null) ?? ATTRS_OF[node.type]?.[attr.name] ?? ATTRS[attr.name] ?? attr.name;
    // A field named here takes a name from its new words or kind in the same edit (one undo for both).
    const follows = node.type === 'Field' && ['type', 'label', 'autocomplete'].includes(attr.name);
    const set = (value) => apply((doc) => {
      sf.edit.setProp(doc, path, attr.name, value);
      // A range is a date's or a number's own (forms.md §2.3): the field made another kind leaves it
      // in the same edit (a day is no number; the other kinds' panels have no range to take off).
      if (node.type === 'Field' && attr.name === 'type' && value !== node.props.type) {
        for (const name of ['min', 'max', 'step']) if (Object.hasOwn(node.props, name)) sf.edit.setProp(doc, path, name, null);
      }
      if (follows) followName(doc, path);
    }, path, { name: attr.name, words });
    // A picture: chosen from those uploaded; its address typed under 「アドレスを入力」 (media.md §4.5).
    if (node.type === 'Image' && attr.name === 'src') {
      panel.append(...imageSourceControls(path, node, attr, words));
      continue;
    }
    // A picture's own size: read from the picture, at the end under 「元のサイズ」.
    if (node.type === 'Image' && (attr.name === 'width' || attr.name === 'height')) continue;
    // A link's address (a button, a menu's item, a picture's): the site's pages to choose from (site.md §6.2).
    if (attr.name === 'href' && attr.type === 'url' && linkChoicesNow) {
      const picker = linkPicker({ id: `f-${attr.name}`, value: node.props[attr.name], choices: linkChoicesNow, optional: !attr.required, onChange: (v) => set(v === '' && !attr.required ? null : v) });
      panel.append(field(words, attr.name, picker.el, picker.labelled));
      continue;
    }
    // The page a form shows after sending (forms.md §5.1): chosen among the site's pages. Without the
    // list (a blog alone) it is not offered; a source that has one keeps it.
    if (node.type === 'Form' && attr.name === 'thanks') {
      const choices = thanksChoices(siteListNow, siteLangs, node.props.thanks ?? null);
      if (!choices) continue;
      const select = document.createElement('select');
      for (const c of choices) select.add(new Option(sourceShown() && c.value !== '' && !c.missing ? `${c.label} (${c.value})` : c.label, c.value));
      select.value = node.props.thanks ?? '';
      select.addEventListener('change', () => set(select.value === '' ? null : select.value));
      panel.append(field(words, attr.name, select));
      const note = document.createElement('p');
      note.className = 'note';
      note.textContent = '送信を受け付けたあとに表示するページです。公開していないページや削除したページを選んだときは、決まったページ（「送信しました」）を表示します。';
      panel.append(note);
      continue;
    }
    // A date's first and last day: picked on a calendar (forms.md §2.3).
    if (node.type === 'Field' && node.props.type === 'date' && (attr.name === 'min' || attr.name === 'max')) {
      const input = Object.assign(document.createElement('input'), { type: 'date', value: node.props[attr.name] ?? '' });
      input.addEventListener('change', () => set(input.value === '' ? null : input.value));
      panel.append(field(words, attr.name, input));
      continue;
    }
    // A list's type and the field it is grouped by: chosen from the site's types (data.md §5).
    if (node.type === 'Collection' && (attr.name === 'type' || attr.name === 'group') && dataTypes.length > 0) {
      panel.append(...collectionFields(attr.name, node.props, path));
      continue;
    }
    const control = attrControl(attr, node.props[attr.name], set);
    panel.append(field(words, attr.name, control));
  }
  // A heading, words, a button or a picture (nocode-plugins.md §3.5, v1's A6): on a part's own page, made
  // a slot or not; on any other page, a slot marked (written by hand, or brought from a part) taken off.
  if (partsUi && partsUi.core.SLOT_TYPES.includes(node.type)) {
    if (userPartOpen) panel.append(...slotSwitchFor(path, node));
    else if (typeof node.props.slot === 'string') panel.append(...partsUi.ui.pageSlotNote({ node: sf.toJSON(node), sourceShown: sourceShown(), button, onRemove: () => takeSlotOff(path) }));
  }
  if (node.type === 'Form' || node.type === 'Field') panel.append(...nameControls(node, path));
  if (node.type === 'Image') panel.append(imageSizeControl(path, node, comp));
  if (node.type === 'Button' && serverMode) panel.append(documentControl(path));
  if (node.type === 'Table' || node.type === 'Row') {
    const tablePath = node.type === 'Table' ? path : path.slice(0, -1);
    const actions = document.createElement('div');
    actions.className = 'table-actions';
    actions.append(
      button('行を追加', () => tableEdit(tablePath, 'row')),
      button('列を追加', () => tableEdit(tablePath, 'column')),
      button('最後の列を削除', () => tableEdit(tablePath, 'drop-column')),
    );
    panel.append(actions);
    const note = document.createElement('p');
    note.className = 'note';
    note.textContent = 'セルの文字は、プレビューのセルをクリックしてそのまま入力できます。行やセルを 1 つ追加するときは、選ぶと表示される ＋ を使います。表を選んで「スマホ表示での形」を「項目名の下に内容を並べる」にすると、スマートフォンでは行ごとに見出しの下に内容を表示します。';
    panel.append(note);
  }
  // What the site must have for each way a list is shown (data.md §9.2): said where it is chosen.
  if (node.type === 'Collection') {
    const note = document.createElement('p');
    note.className = 'note';
    note.textContent = '表示形式の「表」はデータの種類に表の列があるとき、「ロゴを並べる」はロゴの画像があるときに使えます（無いと何も表示されません）。ロゴは、1 つ目の分類が大きく、2 つ目が中くらい、3 つ目からは小さく並びます。分類の切り替え方の「絞り込みボタン」と「タブ」は、プラグイン「一覧の絞り込み」を有効にしたサイトで使えます（無効のときは、分類の見出しへのリンクになります）。表のタイトルは、表示形式が「表」のときに表の上に表示されます。アドレス項目のリンクの開き方を「新しいタブで開く」にすると、アドレスの項目から作るリンク（ロゴ・カードのボタン・表）が新しいタブで開きます（データどうしのリンクと分類へのリンクは同じタブのまま）。';
    panel.append(note);
  }
  if (node.type === 'LangSwitch') {
    const note = document.createElement('p');
    note.className = 'note';
    note.textContent = siteLangs.length > 1
      ? '公開すると、このページのほかの言語の版（公開中のもの）へのリンクと、現在の言語名が表示されます。現在の言語名を「表示しない」にすると、リンクだけになります。ふつうはヘッダーに置きます。ほかの言語の版が無いか公開していないときは、何も表示されません。プレビューでは枠だけを表示します。'
      : 'このサイトには言語の設定が無いため、公開しても何も表示されません。';
    panel.append(note);
  }
  if (node.type === 'Form' || node.type === 'Field') {
    const note = document.createElement('p');
    note.className = 'note';
    // What a kind's own settings do (forms.md §2.3).
    const kindNote = node.type === 'Field' ? {
      checkboxes: '複数選択を必須にすると、1 つも選ばずに送信したときは受け付けず、入力し直すよう表示します。',
      date: '選べる最初の日・最後の日を入力すると、その外の日は送信できません。',
      number: '最小値・最大値・刻みのどれかを入力すると、上下の矢印で増減できる数値の欄になり、範囲の外や刻みに合わない数値は送信できません。',
    }[node.props.type] ?? '' : '';
    note.textContent = node.type === 'Field'
      ? `見出しは入力欄の上（チェックボックスは横）に表示されます。必須にすると「必須」の印が付き、空のままでは送信できません。自動入力の種類を選ぶと、ブラウザが名前やメールアドレスを自動で入力できます。${kindNote}`
      : formsOn
        ? '送信された内容は、一覧画面の「お問い合わせ」に届きます。メールで知らせるには、管理者が「お問い合わせ」画面の「メール通知」で設定します。欄は ＋ で追加し、欄を選ぶと種類や必須を変更できます。プレビューでは送信できません。'
        : 'このサーバーの構成では、フォームの送信先がありません。公開すると「このフォームは、いまは送れません」と表示され、送信ボタンは押せません。送信先は、WebGenEngine 単独で動かし、サーバー管理者が公開サイトのアドレスを設定すると使えるようになります。';
    panel.append(note);
  }
  if (node.type === 'Embed') {
    const note = document.createElement('p');
    note.className = 'note';
    note.textContent = 'Google マップの「共有」→「地図を埋め込む」でコピーした HTML を、そのまま「埋め込むアドレス」に貼り付けられます。YouTube の動画は、動画のアドレスか「埋め込む」の HTML を貼り付けると、Cookie を使わない形で埋め込みます（開始時刻も引き継ぎます）。埋め込めるのは Google マップ、YouTube の動画、このサイトのページ（/ で始まるアドレス）だけです。プレビューでは中身を読み込まず、枠だけを表示します。';
    panel.append(note);
  }
  // A divider, a quotation and a disclosure (rendering.md §7.17).
  const framedNote = {
    Divider: '区切り線は、前後の内容を区切る横線です。横並びのグループの中では縦線になります。色の付いたセクションの中でも見える色で表示します。',
    Quote: '引用の中には文章だけを置けます（Enter で次の段落）。出典を入力すると引用の下に表示され、出典のアドレスも入力すると出典がリンクになります。',
    Details: '公開したページでは、見出しの行を押すと中身が開き、もう一度押すと閉じます（キーボードでも開閉できます）。編集中は中身を書けるよう、常に開いて表示します。最初から開いておくには「最初の状態」を「開いた状態」にします。中には文章・ボタン・画像・埋め込み・表・引用・区切り線を置けます。',
  }[node.type];
  if (framedNote) {
    const note = document.createElement('p');
    note.className = 'note';
    note.textContent = framedNote;
    panel.append(note);
  }
  if (node.type === 'List' || node.type === 'ListItem') {
    const note = document.createElement('p');
    note.className = 'note';
    const writing = node.type === 'List' ? '項目はプレビューの上でそのまま入力できます。Enter で次の項目です。' : '';
    note.textContent = `${writing}空の項目で Enter を押すと、リストを抜けて文章になります。項目の先頭で Backspace を押すと、前の項目とつながります（最初の項目は文章に戻ります）。行頭の記号（点か番号か）は、リストを選んで変更します。リストの中にリストは置けません。文章の先頭に「・」「- 」「1. 」と入力すると、その文章がリストになります（すぐ Ctrl+Z を押すと文章に戻ります）。`;
    panel.append(note);
  }

  if (comp.kind === 'text') {
    const note = document.createElement('p');
    note.className = 'note';
    const linking = linkAllowedIn(node.type) ? '文字を選んで Ctrl+K（または上のツールバーの「リンク」）でリンクにできます。' : '';
    const enter = node.type === 'ListItem' ? 'Enter で次の項目' : 'Enter で次の段落';
    const marking = markAllowedIn(node.type, 'Color') ? '選んだ文字の色・マーカー・下線は、上のツールバーから付けられます（下線は Ctrl+U でも）。' : '';
    note.textContent = `文字はプレビューの上でそのまま入力できます。Ctrl+B で太字、Ctrl+I で斜体、${enter}、Shift+Enter で改行、Esc で入力を終えます。${linking}${marking}`;
    panel.append(note);
  }
  if (comp.kind === 'raw') {
    // Where raw HTML is offered (rendering.md §7.23): whether this content goes out as written, and the
    // admins' buttons to allow it or take that back. A content an admin trusted is changed by admins
    // alone here (the server sanitizes it once changed anyway, by any way).
    const admin = Array.isArray(ping?.account?.can) && ping.account.can.includes('admin');
    const trusted = rawTrusted !== null && rawTrusted.includes(node.raw);
    const ta = document.createElement('textarea');
    ta.value = node.raw;
    ta.readOnly = trusted && !admin;
    ta.addEventListener('change', () => apply((doc) => sf.edit.setRaw(doc, path, ta.value), path));
    panel.append(field('内容', 'raw', ta));
    const note = document.createElement('p');
    note.className = 'note';
    note.textContent = rawTrusted === null || !trusted
      ? `HTML はプレビューでは実行しません。公開するときに、スクリプトなど安全でない部分は取り除かれます。${rawTrusted !== null && admin ? '管理者は、書いたとおりに公開することを許可できます。' : ''}`
      : `HTML はプレビューでは実行しません。管理者の許可により、公開するときに書いたとおりに公開されます（スクリプトも動きます）。内容を変更すると許可が解除され、安全でない部分が取り除かれます。プラグインのスクリプトがあるページでは、HTML の中のスクリプトは動きません。${admin ? '' : '内容を変更できるのは管理者だけです。'}`;
    panel.append(note);
    if (rawTrusted !== null && admin) {
      const content = node.raw;
      panel.append(button(trusted ? '許可を取り消す' : '書いたとおりに公開することを許可…', () => trustRawHtml(content, !trusted)));
    }
  }
  // The block saved as one of the site's parts (nocode-plugins.md §3.1), to be put on other pages too:
  // a block that may stand on its own (no "parents": not a row, a cell, an item…) where a Part may.
  // Never a block with a layout's own parts (a part may stand in any page; they in their layout only).
  if (partsOn && !comp.parents && placeable(nodeAt(state.doc, path.slice(0, -1)).type, 'Part') && !holdsLayoutParts(node)) {
    const wrap = document.createElement('div');
    wrap.className = 'part-save';
    // Read as pressed: the panel is not drawn again for a change inside the block (its words, undo).
    const save = button('共通パーツとして保存…', (e) => {
      const at = state.selected;
      const now = at && nodeAt(state.doc, at);
      if (!now) return;
      partsUi.ui.openSaveDialog({
        sf, parts: partsUi.parts, node: sf.toJSON(now), path: at, rows: partRows, postJson, apply, status, undo, reload: loadSiteParts, opener: e.currentTarget,
        canPublish: () => !Array.isArray(currentAccount()?.can) || currentAccount().can.includes('publish'),
        // The Part put in place of the block, tried on a copy of the page before anything is made.
        canReplace: (part) => {
          try {
            const probe = sf.parse(state.source);
            sf.edit.remove(probe, at);
            sf.edit.insert(probe, at.slice(0, -1), at.at(-1), part);
            return null;
          } catch (err) {
            return describeError(err);
          }
        },
      });
    });
    const note = document.createElement('p');
    note.className = 'note';
    note.textContent = '選んだまとまりを、ほかのページにも置ける共通パーツにします。直すと、置いたすべてのページに反映されます。';
    wrap.append(save, note);
    panel.append(wrap);
  }
}

// ------------------------------------------------------------ source pane

// Text put into HTML, in an element or an attribute's quotes (the preview's parts' names: admin-english.md
// §3.1). A declaration, so that render() above may use it whenever it runs.
function escapeHtml(s) {
  return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

// Marks the selected block in a layer behind the textarea, since a textarea
// cannot show a selection while it has no focus.
function renderBackdrop(scroll = false) {
  const node = state.selected && nodeAt(state.doc, state.selected);
  const src = textarea.value;
  if (!node?.span || state.sourceError) {
    backdrop.innerHTML = `${escapeHtml(src)}\n`;
    return;
  }
  const [a, b] = node.span;
  backdrop.innerHTML = `${escapeHtml(src.slice(0, a))}<mark>${escapeHtml(src.slice(a, b))}</mark>${escapeHtml(src.slice(b))}\n`;
  if (scroll) {
    const mark = backdrop.querySelector('mark');
    const top = mark.offsetTop - 40;
    if (mark.offsetTop < textarea.scrollTop || mark.offsetTop > textarea.scrollTop + textarea.clientHeight - 20) textarea.scrollTop = Math.max(0, top);
  }
}

textarea.addEventListener('scroll', () => {
  backdrop.scrollTop = textarea.scrollTop;
  backdrop.scrollLeft = textarea.scrollLeft;
});

let typingTimer = null;

function cancelTyping() {
  clearTimeout(typingTimer);
  typingTimer = null;
}

// Reads the textarea into the state, or records the error and keeps the last good tree.
function flushTyping() {
  cancelTyping();
  const text = textarea.value;
  if (text === state.source) return;
  try {
    sf.parse(text);
  } catch (e) {
    state.sourceError = e;
    frameWrap.classList.add('stale');
    status(`ソースのエラー（${describeError(e)}）。プレビューは最後に正しく読めた内容のままです`, 'error');
    renderLayoutCheck();
    return;
  }
  commit(text);
  status('ソースの変更をプレビューに反映しました', 'ok');
}

textarea.addEventListener('input', () => {
  renderBackdrop();
  cancelTyping();
  typingTimer = setTimeout(flushTyping, 300);
});

// Caret in the source selects the innermost block that contains it.
function selectFromCaret() {
  if (state.sourceError || textarea.value !== state.source) return;
  const at = textarea.selectionStart;
  let path = null;
  let n = state.doc;
  let current = [];
  for (;;) {
    const i = n.children?.findIndex((c) => c.span && c.type !== 'comment' && c.span[0] <= at && at < c.span[1]) ?? -1;
    if (i < 0) break;
    current = [...current, i];
    path = current;
    n = n.children[i];
    if (kindOf(n) !== 'container') break;
  }
  if (!samePath(path, state.selected)) {
    state.selected = path;
    renderProps();
    renderBackdrop();
    drawOverlay();
    elementFor(path ?? [])?.scrollIntoView({ block: 'nearest' });
  }
}
textarea.addEventListener('click', selectFromCaret);
textarea.addEventListener('keyup', (e) => {
  if (e.key.startsWith('Arrow') || e.key === 'Home' || e.key === 'End' || e.key.startsWith('Page')) selectFromCaret();
});

// ------------------------------------------- saving, publishing, history
// There is no save button (editor-ux.md §3.3): every change is saved as the draft about
// 1.5 s after it, and the header says whether it is saved. Publishing is the one filled
// button; right after it the status offers to take it back. Versions are kept on publish
// and as autosave checkpoints, and any of them can be brought back into the draft.

// localStorage can be missing or blocked (private mode, sandboxes); the editor then keeps
// the page in memory only.
function webStorage() {
  try {
    const s = window.localStorage;
    s.getItem(LEGACY_KEY);
    return s;
  } catch {
    const map = new Map();
    return { getItem: (k) => map.get(k) ?? null, setItem: (k, v) => map.set(k, String(v)) };
  }
}

const storage = webStorage();
// The page being edited: index.html#p=<id> (the list of posts opens them so, blog.md); else "top".
const PAGE = /^#p=([a-z0-9-]+)$/.exec(location.hash)?.[1] ?? 'top';
const pageId = PAGE_ID.test(PAGE) ? PAGE : 'top';
window.addEventListener('hashchange', () => location.reload());
// A site of pages (site.md): its pages have a path instead of a date, and its header and footer
// (part-header, part-footer) are edited here like a page. Set at start-up from /api/ping.
let siteMode = false;
// In a site with a blog (site.md §9), whether the page open is one of the blog's posts (the server's "kind").
let postInSite = false;
// A site's or a blog's header and footer (site.md §5, blog.md §8): edited here like a page, and
// drawn around the other pages in the preview. Set at start-up from /api/ping.
let hasParts = false;
// A site's languages, the main one first (i18n.md §8; empty for one language), the language of the
// page open, and the original it is a translation of (null for a page in the main language).
let siteLangs = [];
let pageLang = 'ja';
let translationOf = null;
// The header or footer, and with languages each other language's own (part-header-en, …).
const isPart = (id) => isPartOf(id, siteLangs.slice(1));
// Where a site's page goes when next published, and where it is written now (null: nowhere).
const sitePaths = { path: null, livePath: null };
// Replaced at start-up by the server's store when the editor is served with the PHP API
// (packages/server/router.php); otherwise the page stays in this browser.
let store = createPageStore(storage, pageId);
let serverMode = false;
// Whether a contact form's messages can be sent here: the server on its own (ping's "account") with the
// site's address (forms.md §3). Ping itself says nothing new, so sites without forms get its answer as before.
let formsOn = false;
const saving = {
  revision: 0, // draft revision the editor's source is based on
  savedSource: null,
  savedAt: null,
  publishedSource: null,
  failed: null, // why the last save failed: 'blocked' (a WAF, most likely), 'network', ...
  closed: null, // the words of a draft refused for its contact form (forms.md §8), until one is saved
  lost: null, // the text of a save no answer came to ('network'): it may be the draft on the server
  conflict: null, // the other tab's draft, until the user chooses
  timer: null,
  chain: Promise.resolve(),
};
// The page's request to publish (review.mjs), once loaded at start-up; null without one.
let review = null;

const clock = new Intl.DateTimeFormat('ja-JP', { hour: '2-digit', minute: '2-digit' });
const dateClock = new Intl.DateTimeFormat('ja-JP', { month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit' });

function showSaveState(kind) {
  const el = $('save-state');
  const text = {
    pending: '未保存の変更があります',
    saving: '保存中…',
    saved: saving.savedAt ? `保存しました ${clock.format(saving.savedAt)}` : '',
    failed: '保存できませんでした。再試行しています',
    blocked: 'サーバーに保存できませんでした',
    conflict: '別の画面で保存された変更があります',
  }[kind];
  el.textContent = text;
  el.className = `save-state ${kind === 'failed' || kind === 'blocked' || kind === 'conflict' ? 'error' : ''}`;
  $('view-site').hidden = !serverMode || saving.publishedSource === null;
  // Published or taken back: who may change the post's categories and tags (and its featured picture), and what it says.
  termsBox?.update();
  featuredBox?.update();
  seoBox?.update();
  // Text being written counts as a change, so "公開" can be pressed without leaving it first;
  // the press saves the text and then publishes it.
  // A site's page with a new path is published again to move it, even with the same content (site.md §3).
  const moving = siteMode && sitePaths.livePath !== null && sitePaths.path !== null && sitePaths.livePath !== sitePaths.path;
  // A translation behind its original is published again to say it follows it, even unchanged (i18n.md §2).
  const behind = translationOf !== null && !$('lang-bar-stale').hidden;
  const live = !moving && !behind && state.source === saving.publishedSource && !state.editing?.dirty;
  const pub = $('publish');
  pub.disabled = live;
  pub.textContent = live ? '公開済み' : '公開';
  pub.title = live ? '公開中のページと同じ内容です' : moving ? `公開して、アドレスを ${addressShown(sitePaths.path)} に変更` : behind ? '公開し直して、「元のページが更新されました」の表示を消す' : '今の内容を公開';
}

// The save state when nothing is running: what the header shows after a no-op.
function restingSaveState() {
  if (saving.conflict) return 'conflict';
  if (saving.failed) return saving.failed === 'blocked' || saving.failed === 'refused' ? 'blocked' : 'failed';
  return state.source !== saving.savedSource || state.editing?.dirty ? 'pending' : 'saved';
}

// The first change typed in the preview marks the text being written as unsaved.
function markTyping() {
  if (!state.editing || state.editing.dirty) return;
  state.editing.dirty = true;
  showSaveState(restingSaveState());
}

function scheduleSave() {
  clearTimeout(saving.timer);
  showSaveState(saving.conflict ? 'conflict' : 'pending');
  saving.timer = setTimeout(saveNow, 1500);
}

// Saves now, after any save already running. Resolves when the source is saved or refused.
function saveNow() {
  clearTimeout(saving.timer);
  saving.timer = null;
  saving.chain = saving.chain.then(saveDraft);
  return saving.chain;
}

async function saveDraft() {
  if (saving.conflict) {
    showConflict();
    return;
  }
  const source = state.source;
  if (source === saving.savedSource) {
    // Back to the text saved (undone after a refusal for what it held, or what was refused taken out:
    // a slot on a page, v1's A6): nothing refused is waiting. A refusal of who saves (signed out, deleted)
    // or of the front (blocked) stays said (save-core.mjs's backToSaved).
    const back = backToSaved(saving.failed, saving.closed);
    if (back === 'clear') {
      Object.assign(saving, { failed: null, closed: null, lost: null });
      showSaveState(restingSaveState());
    }
    if (back !== 'ask') return;
    // No answer came to the save before (the review of #224, low 2): it may have been saved, its answer
    // lost, leaving that text as the draft on the server. Read the draft first (lostSaveFound).
    const now = await store.load(source).catch(() => null);
    if (state.source !== source) return;
    const found = lostSaveFound(now?.draft ?? null, saving.revision, saving.lost);
    if (found === 'retry') {
      clearTimeout(saving.timer);
      saving.timer = setTimeout(saveNow, 5000);
      return;
    }
    if (found === 'clear') {
      Object.assign(saving, { failed: null, closed: null, lost: null });
      showSaveState(restingSaveState());
      return;
    }
    // Saved after all: that one taken as the draft saved, the text now saved over it. Another's: saved
    // from the revision known, which the server answers as a conflict.
    if (found === 'adopt') Object.assign(saving, { revision: now.draft.revision, savedSource: now.draft.source, savedAt: now.draft.savedAt ?? saving.savedAt });
  }
  showSaveState('saving');
  const res = await store.saveDraft(source, saving.revision);
  if (res.ok) {
    Object.assign(saving, { revision: res.revision, savedSource: source, savedAt: res.savedAt, failed: null, closed: null, lost: null });
    showSaveState(restingSaveState());
    renderHistory();
    review?.saved();
  } else if (res.reason === 'conflict') {
    saving.conflict = res.draft;
    showConflict();
  } else if (res.reason === 'blocked') {
    // The same text would be refused again, so there is no retry; the next change tries again.
    saving.failed = 'blocked';
    showSaveState('blocked');
    status(WAF_HELP, 'error');
  } else if (res.reason === 'forbidden' || res.reason === 'unauthenticated') {
    // The front that signs people in refused (server.md §6): a retry would be refused too.
    saving.failed = 'refused';
    showSaveState('blocked');
    status(serverMessage(res, '保存する権限がありません。書いた内容はこの画面に残っています'), 'error');
    // Signed out while writing (standalone.md §5): signed in again in place, the save is sent again.
    if (signedOut(res)) offerSignIn(resumeSaving);
  } else if (isFormClosed(res)) {
    // Behind a front, a contact form is not kept (forms.md §8): the same text would be refused again,
    // so there is no retry; the next change tries again, and taking the form out saves.
    saving.failed = 'refused';
    saving.closed = formClosedWords(res);
    showSaveState('blocked');
    status(saving.closed, 'error');
  } else if (typeof res.reason === 'string' && res.reason.startsWith('template-') && typeof res.message === 'string') {
    // A layout's parts where they may not stand, or a layout without its Content (source-format.md
    // §14): the same text would be refused again, so there is no retry; the next change tries again.
    saving.failed = 'refused';
    saving.closed = Number.isInteger(res.line) ? `ソースの ${res.line} 行目：${res.message}` : res.message;
    showSaveState('blocked');
    status(saving.closed, 'error');
  } else if (res.reason === 'deleted') {
    // Deleted from the list of posts meanwhile: saves are refused until it is restored there.
    saving.failed = 'refused';
    showSaveState('blocked');
    status(`${deletedHelp()}書いた内容はこの画面に残っていますが、保存されていません。`, 'error');
  } else {
    saving.failed = res.reason ?? 'unknown';
    // No answer: the text may be saved all the same; kept to know it again (lostSaveFound).
    saving.lost = res.reason === 'network' ? source : null;
    showSaveState('failed');
    // A front's refusal that may pass (unavailable, server.md §6.3): its words, and the retry below.
    if (typeof res.message === 'string' && res.message !== '') status(res.message, 'error');
    clearTimeout(saving.timer);
    saving.timer = setTimeout(saveNow, 5000);
  }
}

// Nothing was loaded: the page, its name and its source are not shown, so nothing can be written that
// would not be saved, and nothing here may act. The reason stays, with the way back to the list.
function cannotOpen(words) {
  status(words, 'error');
  $('posts-link').hidden = false;
  $('page-name').hidden = true;
  $('workspace').hidden = true;
  for (const b of document.querySelectorAll('button')) b.disabled = true;
}

function resumeSaving() {
  saving.failed = null;
  status('ログインし直しました', 'ok');
  saveNow();
}

// A refusal from the front that signs people in carries its own words (server.md §6).
function serverMessage(res, fallback) {
  return typeof res.message === 'string' && res.message !== '' ? res.message : fallback;
}

// A POST to the save API, answered in its own form, or as 'blocked' / 'network' like the store's.
async function postJson(url, body) {
  try {
    const res = await fetch(url, { method: 'POST', cache: 'no-store', headers: { 'content-type': 'application/json', 'x-wge-request': '1' }, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    return data?.wge === 1 ? data : { ok: false, reason: 'blocked' };
  } catch {
    return { ok: false, reason: 'network' };
  }
}

// Raw HTML of admins (rendering.md §7.23): the contents of this page's Html trusted to go out as written,
// read where the server offers it; the panel is drawn again with them.
async function loadRawTrusted() {
  if (!serverMode || ping?.rawHtml !== true) return;
  const res = await fetch(`../api/pages/${pageId}/raw-html`, { cache: 'no-store' }).then((r) => r.json()).catch(() => null);
  rawTrusted = res?.ok === true && Array.isArray(res.trusted) ? res.trusted.filter((c) => typeof c === 'string') : null;
  propsKey = null;
  if (!state.editing) renderProps();
}

// An admin allows an Html's content to go out as written (asked first, saved first: the server trusts
// only what is in the saved draft), or takes that back (the published page is written again at once).
async function trustRawHtml(content, trust) {
  if (trust && !window.confirm('この HTML を、書いたとおりに公開することを許可します。スクリプトや埋め込みは、サイトを見る人のブラウザで動きます。ページの文章を HTML として読むスクリプトなら、ほかの人が書いた文章も実行されることがあります。内容を変更すると、許可は解除されます。')) return;
  if (trust) {
    await saveNow();
    if (saving.conflict || state.source !== saving.savedSource) {
      status(saving.closed ?? '保存できていないため、許可できません', 'error');
      return;
    }
  }
  const res = await postJson(`../api/pages/${pageId}/raw-html`, { content, trust });
  if (!res.ok) {
    status(typeof res.message === 'string' ? res.message : (trust ? '許可できませんでした。もう一度押してください' : '許可を取り消せませんでした。もう一度押してください'), 'error');
    return;
  }
  rawTrusted = Array.isArray(res.trusted) ? res.trusted.filter((c) => typeof c === 'string') : rawTrusted;
  status(trust
    ? (res.rewritten === true ? '許可しました。公開中のページを書き直しました' : '許可しました。公開すると、この HTML は書いたとおりに公開されます')
    : (res.rewritten === true ? '許可を取り消し、公開中のページを書き直しました' : '許可を取り消しました'), 'ok');
  propsKey = null;
  if (!state.editing) renderProps();
}

// The page's title and date (a blog post's): shown in the toolbar and saved when changed (blog.md).
function showMeta(meta) {
  $('page-name').hidden = true;
  $('page-meta').hidden = false;
  $('page-title').value = meta.title;
  // A site's top page shows the site's name in the tab, not its title (rendering.md §5.2).
  $('page-title').title = titleHint({ site: siteMode, id: pageId, of: meta.of ?? null });
  $('page-date').value = meta.date;
  $('page-description').value = meta.description ?? '';
  if (siteMode && meta.kind !== 'post') {
    $('page-date').hidden = true;
    $('page-address').hidden = false;
    sitePaths.path = meta.path ?? null;
    sitePaths.livePath = meta.livePath ?? null;
    showPathName(sitePaths.path ?? '');
    showPathNote();
  }
  showDescriptionCount();
  document.title = `${meta.title} – エディタ`;
}

// "サイトを見る" opens where a site's page is written now (else where it will be).
function siteAddress() {
  SITE_URL = postInSite ? `${SITE_ROOT}blog/${pageId}/` : `${SITE_ROOT}${addressOf(sitePaths.livePath ?? sitePaths.path ?? 'index.html')}`;
  $('view-site').href = SITE_URL;
}

// A published page whose path was changed stays where it is until it is published again.
function showPathNote() {
  const moving = sitePaths.livePath !== null && sitePaths.livePath !== sitePaths.path;
  $('page-path-note').hidden = !moving;
  $('page-path-note').textContent = moving ? `公開中のアドレスは ${addressShown(sitePaths.livePath)}。次に公開すると変わります` : '';
}

// The address as a name (exhibitors.html → exhibitors, en/index.html → en/), with .html after it
// where it is added (site.md §3.1). The top page's is empty: its address is the site's own.
function showPathName(path) {
  $('page-path').value = nameOfPath(path);
  $('page-path').placeholder = path === 'index.html' ? '（トップ）' : '例: access';
  showPathExt();
}
function showPathExt() {
  const typed = $('page-path').value.trim();
  $('page-path').style.width = `${nameWidth($('page-path').value, $('page-path').placeholder)}ch`;
  $('page-path-ext').hidden = typed === '' || /(?:\/|\.html)$/i.test(typed);
}

// The description is one line on the server: line breaks typed here become spaces.
const descriptionValue = () => $('page-description').value.replace(/\s+/g, ' ').trim();

function showDescriptionCount() {
  const n = [...descriptionValue()].length;
  $('page-description-count').textContent = n === 0 ? '未入力（空の場合、検索結果には本文の一部が表示されます）' : `${n} / 300 文字`;
  $('page-description-open').classList.toggle('filled', n > 0);
}

// What the server says of a title for search results or of noindex it refused (wp-import.md §12.9).
const SEO_REFUSALS = {
  'invalid-seo-title': '検索結果のタイトルは 1 行・120 文字以内にしてください。書字方向を変える文字や表示されない文字は使えません',
  'invalid-noindex': '「検索エンジンに表示しない」を保存できませんでした',
};

async function saveSiteMeta(said = null) {
  const title = cleanTitle($('page-title').value);
  // Left empty, the address is the site's own: the top page's alone.
  const emptied = $('page-path').value.trim() === '' && sitePaths.path !== 'index.html';
  const { path, problem } = emptied ? { path: null, problem: '名前を入力してください（例: access）' } : readAddress('', $('page-path').value, [], pageId);
  if (!title) {
    status('タイトルは 1 行、120 文字以内にしてください', 'error');
    return;
  }
  if (!path) {
    status(`アドレス：${problem}`, 'error');
    $('page-path').setAttribute('aria-invalid', 'true');
    return;
  }
  $('page-path').removeAttribute('aria-invalid');
  const seo = seoBox?.body();
  const res = await postJson(`../api/pages/${pageId}/meta`, { title, path, description: descriptionValue(), ...(seo?.changes ?? {}) });
  if (!res.ok) {
    const why = {
      'path-taken': `アドレス「${addressShown(path)}」は、ほかのページ（ゴミ箱のページを含む）が使っています`,
      'invalid-path': 'このアドレスは使えません。英小文字・数字・ハイフンで入力してください',
      'invalid-description': '説明文は 300 文字以内にしてください',
      ...SEO_REFUSALS,
    }[res.reason];
    status(why ?? serverMessage(res, 'タイトルとアドレスを保存できませんでした'), 'error');
    return;
  }
  if (seo) seoBox?.saved(res.meta, seo);
  showPathName(path);
  sitePaths.path = path;
  showPathNote();
  // A new path makes "公開" pressable even when the content is the one published.
  showSaveState(restingSaveState());
  document.title = `${title} – エディタ`;
  const moving = sitePaths.livePath !== null && sitePaths.livePath !== path;
  const what = said ?? 'タイトル・アドレス・説明文';
  status(moving ? `保存しました。次に公開すると、アドレスが ${addressShown(path)} に変わります` : saving.publishedSource !== null ? `${what}を保存しました。公開中のページにも反映されています` : `${what}を保存しました`, 'ok');
}

// A part's own page (nocode-plugins.md §3.2): its name to show, in the title's field; no address, date
// nor description (it is no page of the site on its own).
let partMetaNow = null;
function showPartMeta(meta) {
  partMetaNow = typeof meta?.label === 'string' ? meta : { label: partsUi.core.partNameOf(pageId), slots: [] };
  $('page-name').hidden = true;
  $('page-meta').hidden = false;
  document.querySelector('label[for="page-title"]').textContent = '共通パーツの名前';
  Object.assign($('page-title'), { value: partMetaNow.label, maxLength: 40, title: '共通パーツの名前（ページ一覧と、追加するときのメニューに表示されます）' });
  $('page-date').hidden = true;
  $('page-address').hidden = true;
  $('page-description-open').hidden = true;
  document.title = `${partMetaNow.label} – 共通パーツ – エディタ`;
}

async function savePartMeta() {
  const label = $('page-title').value.trim();
  // (The name the part has already is taken as it is, as the server does: one made before the rule.)
  if (!partsUi.core.labelOk(label, partMetaNow?.label ?? null)) {
    status('共通パーツの名前は、1 行・40 文字以内で入力してください。書字方向を変える文字や表示されない文字は使えません', 'error');
    return;
  }
  const res = await postJson(`../api/pages/${pageId}/meta`, { label, slots: partMetaNow.slots });
  if (!res.ok) {
    status(serverMessage(res, '共通パーツの名前を保存できませんでした'), 'error');
    return;
  }
  partMetaNow = res.meta ?? { label, slots: partMetaNow.slots };
  document.title = `${label} – 共通パーツ – エディタ`;
  status('共通パーツの名前を保存しました', 'ok');
}

// `said`: what the status line names as saved, when not the toolbar's fields (the right panel's). The
// toolbar's fields call this as their listener, with an event: not words. One save at a time, in the
// order made (a field's change and the box's click come together): each is sent after the one before
// it answered, so the server takes them in that order and each is made from what the last left
// (oneAtATime; the night's e2e, e2e-checks.md §1.4 の 1).
const metaInTurn = oneAtATime();
function saveMeta(said = null) {
  return metaInTurn(() => saveMetaNow(said));
}

async function saveMetaNow(said = null) {
  if (typeof said !== 'string') said = null;
  if (userPartOpen) {
    await savePartMeta();
    return;
  }
  if (siteMode && !postInSite) {
    await saveSiteMeta(said);
    return;
  }
  const title = cleanTitle($('page-title').value);
  const date = $('page-date').value;
  if (!title || !/^\d{4}-\d{2}-\d{2}$/.test(date)) {
    status('タイトルは 1 行・120 文字以内で、日付は必ず入力してください', 'error');
    return;
  }
  const seo = seoBox?.body();
  const res = await postJson(`../api/pages/${pageId}/meta`, { title, date, description: descriptionValue(), ...(seo?.changes ?? {}) });
  if (!res.ok) {
    status(res.reason === 'invalid-description' ? '説明文は 300 文字以内にしてください' : SEO_REFUSALS[res.reason] ?? serverMessage(res, 'タイトルと日付を保存できませんでした'), 'error');
    return;
  }
  if (seo) seoBox?.saved(res.meta, seo);
  document.title = `${title} – エディタ`;
  const what = said ?? 'タイトル・日付・説明文';
  status(saving.publishedSource !== null ? `${what}を保存しました。公開中のページにも反映されています` : `${what}を保存しました`, 'ok');
}

/**
 * A page's or a post's title for search results and "not shown in search engines" (wp-import.md §12.9),
 * in the right panel while no block is selected, after the post's featured picture: saved at once with
 * the toolbar's title and the rest (saveMeta). `meta` is the page's names as the server gave them. A
 * writer may not change a published page's, as its title and the rest (the server refuses it too).
 */
function seoPanel(meta) {
  const el = (tag, props = {}, ...children) => {
    const e = Object.assign(document.createElement(tag), props);
    e.append(...children);
    return e;
  };
  const input = el('input', { type: 'text', id: 'page-seo-title', value: typeof meta.seoTitle === 'string' ? meta.seoTitle : '', maxLength: 480, autocomplete: 'off' });
  const hint = el('p', { className: 'note', id: 'page-seo-title-hint' });
  hint.setAttribute('aria-live', 'polite');
  input.setAttribute('aria-describedby', 'page-seo-title-hint');
  const box = el('input', { type: 'checkbox', id: 'page-noindex', checked: meta.noindex === true });
  const boxNote = el('p', { className: 'note', id: 'page-noindex-note', textContent: '公開しても検索結果に表示されず、サイトマップにも入りません。ページへのリンクはたどられます。' });
  box.setAttribute('aria-describedby', 'page-noindex-note');
  const locked = el('p', { className: 'note', hidden: true, textContent: '公開中のページの検索エンジンでの表示は、公開できる人（編集者・管理者）だけが変更できます。' });
  const element = el('fieldset', { className: 'term-group seo-settings' }, el('legend', { textContent: '検索エンジンでの表示' }),
    el('div', { className: 'field' }, el('label', { htmlFor: 'page-seo-title', textContent: '検索結果のタイトル' }), input), hint,
    el('label', { className: 'term-check' }, box, '検索エンジンに表示しない'), boxNote, locked);
  const showHint = () => {
    const problem = seoTitleProblem(seoTitleValue(input.value));
    // A site's top page (and its translations) shows the site's name alone, as the toolbar's title says.
    hint.textContent = problem ?? seoTitleHint(seoTitleValue(input.value), { top: siteMode && (pageId === 'top' || meta.of === 'top') });
    if (problem) input.setAttribute('aria-invalid', 'true');
    else input.removeAttribute('aria-invalid');
    return problem;
  };
  input.addEventListener('input', showHint);
  input.addEventListener('change', () => {
    const problem = showHint();
    if (problem) {
      status(problem, 'error');
      return;
    }
    input.value = seoTitleValue(input.value);
    saveMeta('検索結果のタイトル');
  });
  box.addEventListener('change', () => saveMeta('「検索エンジンに表示しない」'));
  function update() {
    const off = saving.publishedSource !== null && Array.isArray(currentAccount()?.can) && !currentAccount().can.includes('publish');
    input.disabled = off;
    box.disabled = off;
    locked.hidden = !off;
  }
  showHint();
  update();
  // What the server had when this tab read them, then after each save of the page's names: only what
  // was changed here since is sent (seoChanges; the review of #253, I3), so a save of the title in a
  // tab opened before does not put back what another tab changed meanwhile. Save by save: each answer
  // with what its own save sent (seoState; the night's e2e, e2e-checks.md §1.4 の 1).
  const state = seoState(meta);
  const fields = () => ({ seoTitle: input.value, noindex: box.checked });
  return {
    element,
    update,
    // What goes with one save (`changes`), and that save's mark, to give back with its answer.
    body: () => state.body(fields()),
    // After a save the server answered (its meta) with that save's mark: what it keeps now is what this
    // tab has read; a field shows it only where it still has what was sent, so what was typed or ticked
    // meanwhile stays (#267).
    saved: (answer, mark) => {
      const show = state.saved(answer, mark, fields());
      if (input.value !== show.seoTitle) input.value = show.seoTitle;
      if (box.checked !== show.noindex) box.checked = show.noindex;
      showHint();
    },
  };
}
$('page-title').addEventListener('change', saveMeta);
$('page-date').addEventListener('change', saveMeta);
$('page-path').addEventListener('change', saveMeta);
$('page-path').addEventListener('input', showPathExt);
$('page-address').addEventListener('mousedown', (e) => {
  if (e.target === e.currentTarget || e.target.classList.contains('address-ext')) {
    e.preventDefault();
    $('page-path').focus();
  }
});
$('page-description').addEventListener('input', showDescriptionCount);
$('page-description').addEventListener('change', saveMeta);

// A post's title, date and description as the toolbar has them, saved with its featured picture
// (featured-panel.mjs: the server keeps them as they are); null when they cannot be saved.
function postMetaBody() {
  const title = cleanTitle($('page-title').value);
  const date = $('page-date').value;
  return title && /^\d{4}-\d{2}-\d{2}$/.test(date) ? { title, date, description: descriptionValue() } : null;
}

// A picture for an Image block (with the server only), made smaller first (media.mjs; its longer
// side to 1600 px: an Image block has no maxSide of its own, as a data type's field may).
function uploadControl(path) {
  const wrap = document.createElement('div');
  wrap.className = 'field upload';
  const input = document.createElement('input');
  input.type = 'file';
  input.accept = 'image/jpeg,image/png,image/webp,image/gif';
  input.hidden = true;
  input.addEventListener('change', async () => {
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    status('画像をアップロードしています…');
    let blob;
    try {
      blob = await imageForUpload(file);
    } catch {
      status('この画像は使えません。JPEG・PNG・WebP・GIF の画像を選んでください', 'error');
      return;
    }
    if (blob.size > IMAGE_MAX) {
      status('画像が大きすぎます（2.5MB まで）。小さくしてから選んでください', 'error');
      return;
    }
    const res = await postJson('../api/media', { data: await base64Of(blob), name: uploadName(file) });
    if (!res.ok) {
      const why = { 'not-image': 'この画像は使えません。JPEG・PNG・WebP・GIF の画像を選んでください', 'too-large': '画像が大きすぎます（2.5MB まで）', 'too-many-pixels': '画像の縦横が大きすぎます（4,000 万画素、1 辺 20,000px まで）。小さくしてから選んでください' }[res.reason];
      status(serverMessage(res, why ?? '画像をアップロードできませんでした。もう一度選んでください'), 'error');
      return;
    }
    putImage(path, res);
  });
  wrap.append(button('画像を選択…', () => input.click()), input);
  // One uploaded before (media.md §4.2): chosen as an upload's answer, its size with it.
  if (mediaUi) {
    wrap.append(button('メディアから選択…', async (e) => {
      const chosen = await mediaUi.chooseMedia({ kind: 'image', current: nodeAt(state.doc, path)?.props?.src ?? '', opener: e.currentTarget });
      if (chosen) putImage(path, chosen);
    }));
  }
  return wrap;
}

// An uploaded picture into an Image block. The size the server read keeps room for the picture before
// it loads; a size left from the picture this one replaces would be wrong, so it goes when none comes.
// `field`: the field it was typed in, for the words of a refusal (putTypedImage).
function putImage(path, res, field = null) {
  const size = imageSizeProps(res.width, res.height);
  // What it says goes by what was there: a picture (a sample too) is replaced, and alt text already
  // typed is to be checked against the new one rather than asked for again.
  const before = nodeAt(state.doc, path)?.props ?? {};
  const replaced = typeof before.src === 'string' && before.src !== '';
  const hasAlt = typeof before.alt === 'string' && before.alt.trim() !== '';
  const done = apply((doc) => {
    sf.edit.setProp(doc, path, 'src', res.src);
    sf.edit.setProp(doc, path, 'width', size?.width ?? null);
    sf.edit.setProp(doc, path, 'height', size?.height ?? null);
  }, path, field);
  if (!done) return;
  const what = replaced ? '画像を置き換えました' : '画像を挿入しました';
  status(!hasAlt ? `${what}。代替テキストも入力してください` : replaced ? `${what}。代替テキストが新しい画像に合っているか確認してください` : what, 'ok');
}

// Sends a PDF; its answer ({ src }), or null after saying why it was not taken.
async function sendPdf(file) {
  if (file.size > IMAGE_MAX) {
    status('PDF が大きすぎます（2.5MB まで）。ページを分けるか、小さくしてから選んでください', 'error');
    return null;
  }
  status('PDF をアップロードしています…');
  const res = await postJson('../api/media', { data: await base64Of(file), kind: 'document', name: uploadName(file) });
  if (!res.ok) {
    const why = { 'not-pdf': 'この形式は使えません。PDF を選んでください', 'too-large': 'PDF が大きすぎます（2.5MB まで）' }[res.reason];
    status(serverMessage(res, why ?? 'PDF をアップロードできませんでした。もう一度選んでください'), 'error');
    return null;
  }
  return res;
}

// A PDF for a button to open (rendering.md §7.4): sent as it is, up to the same size as an image.
// A button still saying the template's "ボタン" is named after the file, so it never reads as
// a bare "ボタン" on the page; any other wording is the writer's and stays.
function documentControl(path) {
  const wrap = document.createElement('div');
  wrap.className = 'field upload';
  const input = document.createElement('input');
  input.type = 'file';
  input.accept = 'application/pdf,.pdf';
  input.hidden = true;
  input.addEventListener('change', async () => {
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    const res = await sendPdf(file);
    if (!res) return;
    putPdf(path, res.src, file.name);
  });
  wrap.append(button('PDF を選択…', () => input.click()), input);
  // One uploaded before (media.md §4.2), named after the name it was uploaded with, as one sent now.
  if (mediaUi) {
    wrap.append(button('メディアから選択…', async (e) => {
      const chosen = await mediaUi.chooseMedia({ kind: 'document', current: nodeAt(state.doc, path)?.props?.href ?? '', opener: e.currentTarget });
      if (chosen) putPdf(path, chosen.src, chosen.name ?? '');
    }));
  }
  // Below the row, not beside the button, so it reads as one paragraph.
  const note = document.createElement('p');
  note.className = 'note';
  note.textContent = '申請書などの PDF を、このボタンで開けるようにします（2.5MB まで）。アップロードした PDF は、ページを公開する前でも、アドレスを知っていれば誰でも開けます。公開してよいものだけを選んでください。';
  const all = document.createDocumentFragment();
  all.append(wrap, note);
  return all;
}

// A PDF into a Button: its href, and a button still saying the template's "ボタン" named after the file.
function putPdf(path, src, fileName) {
  // Read now: the panel is not rebuilt when only the words change, so a node kept from
  // when it was built could still say "ボタン" after the writer has retyped them.
  const node = nodeAt(state.doc, path);
  const plain = node?.type === 'Button' && node.children?.length === 1 && node.children[0].type === 'text' && node.children[0].value === 'ボタン';
  const label = fileName.replace(/\.pdf$/i, '').trim();
  apply((doc) => {
    sf.edit.setProp(doc, path, 'href', src);
    if (plain && label) sf.edit.setInline(doc, path, [{ type: 'text', value: `${label}（PDF）` }]);
  }, path);
  status(plain && label ? 'PDF をリンクしました。ボタンの文字はファイル名から付けています。プレビューで編集できます' : 'PDF をリンクしました。ボタンを押すと、この PDF が開きます', 'ok');
}

// Shown when an answer did not come from the API (requirements §3.3: a WAF on rental servers).
const WAF_HELP = 'サーバーの防御機能（WAF）が保存を止めた可能性があります。サーバーの管理画面で、この管理画面のアドレスを WAF の対象から除外してください。書いた内容はこの画面に残っています。';
// The words for this page when it was deleted from the list (posts-core.mjs).
const deletedHelp = () => deletedWords({ site: siteMode, blog: ping?.blog === true, post: postInSite, id: pageId, types: dataTypes.length > 0 });

// `publishing`: "公開" was pressed; it says that nothing was published and to press it again after.
function showConflict(publishing = false) {
  showSaveState('conflict');
  status(publishing ? '別の画面でこのページが先に保存されたため、公開しませんでした。どちらの内容を残すか選んでから、もう一度「公開」を押してください' : 'このページは別の画面でも編集され、そちらが先に保存されました。どちらを残しますか', 'error', [
    { label: 'そちらを読み込む', run: takeTheirs },
    { label: 'こちらで上書きする', run: keepMine },
  ]);
}

// Loading theirs is an ordinary change here, so "元に戻す" brings this tab's text back.
function takeTheirs() {
  const theirs = saving.conflict;
  Object.assign(saving, { conflict: null, revision: theirs.revision, savedSource: theirs.source, savedAt: theirs.savedAt });
  replaceSource(theirs.source);
  showSaveState('saved');
  status('別の画面で保存された内容を読み込みました', 'ok', { label: '元に戻す', run: undo });
}

function keepMine() {
  saving.revision = saving.conflict.revision;
  saving.conflict = null;
  saveNow();
}

// Replaces the whole source as one undoable change (restoring a version, loading theirs, the sample).
function replaceSource(source) {
  // Readable typing goes into the history first, so "元に戻す" can bring it back.
  if (textarea.value !== state.source) flushTyping();
  if (state.sourceError) {
    state.sourceError = null;
    textarea.value = state.source;
  }
  commit(source, { fromGui: true, select: null });
}

// Placeholders a pattern or the menu left (patterns.md §4): a sample picture, a map with no place. Only
// where pages go to a site or a blog; the editor alone and its sample page keep their samples.
function placeholdersLeft() {
  if (!insertUi || !serverMode || !(siteMode || ping?.blog === true)) return [];
  // A part's own page may keep a sample photo: each page that puts it changes it in its slot
  // (nocode-plugins.md §2.4). A page is looked at with its Parts as they show, each found at its Part.
  if (userPartOpen) return [];
  const left = insertUi.patterns.placeholdersIn(state.doc);
  if (!partsUi) return left;
  state.doc.children.forEach(function look(n, i, _, at = [i]) {
    if (n.type === 'Part') {
      try {
        const shown = partsUi.parts.expand({ type: 'document', children: [n] }, partDefs).doc;
        for (const p of insertUi.patterns.placeholdersIn(shown)) left.push({ ...p, path: at });
      } catch {
        // Refused at its publish with its own words.
      }
    } else (n.children ?? []).forEach((c, k) => look(c, k, null, [...at, k]));
  });
  return left;
}

// The blocks of words whose words a pattern or a starting page left to be written over (patterns.md
// §4.1: 「…を書きます」, 「〇〇円」, 「〒000-0000」…), where the photos are looked at, each Part's as it shows.
const TEXT_TYPES = new Set(schema.components.filter((c) => c.kind === 'text').map((c) => c.name));
function placeholderTextsLeft() {
  if (!placeholderUi || !insertUi || !serverMode || !(siteMode || ping?.blog === true) || userPartOpen) return [];
  const doc = sf.toJSON(state.doc);
  const left = placeholderUi.placeholderTextsIn(doc, TEXT_TYPES);
  if (!partsUi) return left;
  doc.children.forEach(function look(n, i, _, at = [i]) {
    if (n.type === 'Part') {
      try {
        const shown = partsUi.parts.expand({ type: 'document', children: [nodeAt(state.doc, at)] }, partDefs).doc;
        for (const p of placeholderUi.placeholderTextsIn(sf.toJSON(shown), TEXT_TYPES)) left.push({ ...p, path: at });
      } catch {
        // Refused at its publish with its own words.
      }
    } else (n.children ?? []).forEach((c, k) => look(c, k, null, [...at, k]));
  });
  return left.sort((a, b) => comparePaths(a.path, b.path));
}

// The order of two paths in the page.
function comparePaths(a, b) {
  for (let i = 0; i < Math.min(a.length, b.length); i++) if (a[i] !== b[i]) return a[i] - b[i];
  return a.length - b.length;
}

// Placeholder words left: asked whether to go on anyway (one may mean to write 「〇〇」; patterns.md §4.1),
// never refused. `what`: 公開, 予約, 公開を依頼. Null to go on; else the words said once the first was chosen.
function askPlaceholderTexts(what) {
  const left = placeholderTextsLeft();
  if (left.length === 0 || window.confirm(placeholderUi.placeholderTextWords(left, what))) return null;
  return choosePlaceholderText(left, 0);
}

// Chooses the `i`th placeholder words and shows them, the keys on the preview (Enter writes in them,
// §4.3), with a way to the next one; the words said.
function choosePlaceholderText(left, i) {
  const at = left[i].path;
  selectOnly(at);
  elementFor(at)?.scrollIntoView({ block: 'nearest' });
  frameWrap.focus({ preventScroll: true });
  const words = placeholderUi.placeholderChosenWords(left, i);
  status(words, '', i + 1 < left.length ? { label: '次の仮の文を選ぶ', run: () => {
    // Read again (one may have been written over meanwhile): the next after this one, else the first.
    const now = placeholderTextsLeft();
    if (now.length === 0) return;
    const next = now.findIndex((p) => comparePaths(p.path, at) > 0);
    choosePlaceholderText(now, next >= 0 ? next : 0);
  } } : []);
  return words;
}

// Says why it does not go on (`what`: 公開, 予約, 公開を依頼) with a way to the first one; true when it stopped.
function stopForPlaceholders(what) {
  const left = placeholdersLeft();
  if (left.length === 0) return false;
  status(insertUi.patterns.placeholderWords(left, what), 'error', { label: left[0].kind === 'image' ? 'その写真を選ぶ' : 'その地図を選ぶ', run: () => {
    selectOnly(left[0].path);
    elementFor(left[0].path)?.scrollIntoView({ block: 'nearest' });
    // Where it is put right in the settings (below the preview on a narrow screen): in sight, and the
    // keyboard on it. A picture's button to choose one; a map's field to paste its HTML in.
    const props = $('props');
    const at = left[0].kind === 'image' ? [...props.querySelectorAll('button')].find((b) => b.textContent === '画像を選択…') : props.querySelector('#f-src');
    at?.scrollIntoView({ block: 'center' });
    at?.focus({ preventScroll: true });
  } });
  return true;
}

async function publish() {
  if (state.sourceError) {
    status('ソースにエラーがあります。修正してから公開してください', 'error');
    return;
  }
  if (stopForPlaceholders('公開')) return;
  if (askPlaceholderTexts('公開') !== null) return;
  await saveNow();
  // Pressed again before choosing: the choice stays offered (not words without its buttons).
  if (saving.conflict) {
    showConflict(true);
    return;
  }
  if (state.source !== saving.savedSource) {
    status(saving.closed ?? '保存できていないため、公開できません', 'error');
    return;
  }
  const source = state.source;
  // A part (nocode-plugins.md §2.6): the pages on the site that change with it, counted as it is
  // pressed, are said first; its slots' names follow its source.
  if (userPartOpen && !(await partReady())) return;
  // A layout (classic-theme-import.md §3.7.4): the pages on the site that change, counted as it is pressed.
  if (layoutOpen) {
    const ask = layoutUi.layoutImpactWords(layoutOpen, await siteList(), siteLangs[0] ?? null);
    if (ask !== null && !window.confirm(ask)) return;
  }
  let res = await store.publish(saving.revision);
  // Saved in another tab since this one last saved (409 stale, with the draft there). The same text is
  // published at its revision. Other text is chosen first, as when saving: the draft here then counts
  // as not saved, so that keeping it sends it, and the next press publishes what is shown.
  if (!res.ok && res.reason === 'stale' && typeof res.draft?.source === 'string' && Number.isInteger(res.draft.revision)) {
    if (res.draft.source === source) {
      Object.assign(saving, { revision: res.draft.revision, savedSource: source, savedAt: res.draft.savedAt ?? saving.savedAt });
      res = await store.publish(saving.revision);
    } else {
      Object.assign(saving, { conflict: res.draft, savedSource: res.draft.source });
      showConflict(true);
      return;
    }
  }
  if (!res.ok) {
    if (res.reason === 'blocked') status(WAF_HELP, 'error');
    else if (res.reason === 'network') status('サーバーに接続できないため、公開できませんでした。接続を確認して、もう一度押してください', 'error');
    // A Part that cannot be expanded (nocode-plugins.md §2.5): the way to it.
    else if (partsUi && partsUi.core.partRefusalWords(res, partLabelOf) && partPath(res.part)) {
      const at = partPath(res.part);
      status(partsUi.core.partRefusalWords(res, partLabelOf), 'error', { label: '該当箇所を選択', run: () => {
        selectOnly(at);
        elementFor(at)?.scrollIntoView({ block: 'nearest' });
      } });
    }
    // A file this editor did not write is never replaced (site.md §4).
    else if (res.reason === 'path-occupied') status(`アドレス（${addressShown(res.path ?? '')}）に、WebGenEngine 以外で置かれたファイルがあるため公開できません。アドレスを変更するか、サーバー管理者にファイルの削除か移動を依頼してください`, 'error');
    // A form refused (forms.md §2): the way to the form or field it names, where it is put right.
    else if (res.reason === 'form-invalid' && problemPath(state.doc, res)) {
      const at = problemPath(state.doc, res);
      status(serverMessage(res, '公開できませんでした'), 'error', { label: '該当箇所を選択', run: () => {
        selectOnly(at);
        elementFor(at)?.scrollIntoView({ block: 'nearest' });
      } });
    } else status(serverMessage(res, '公開できませんでした。もう一度押してください'), 'error');
    if (signedOut(res)) offerSignIn();
    review?.refused(res);
    return;
  }
  saving.publishedSource = source;
  // Messages now come by the forms' and fields' names: they no longer follow what the fields say.
  namedHere.clear();
  renderProps();
  // A site's page is now written at its path (site.md §3).
  if (siteMode && !isPart(pageId) && sitePaths.path !== null) {
    sitePaths.livePath = sitePaths.path;
    showPathNote();
    siteAddress();
  }
  // A translation published again follows its original's version on the site (i18n.md §2).
  if (translationOf) $('lang-bar-stale').hidden = true;
  showSaveState(restingSaveState());
  renderHistory();
  const actions = [{ label: '公開を取り消す', run: () => undoPublish(res.version.id) }];
  if (serverMode) actions.push({ label: 'サイトを見る', run: () => window.open(SITE_URL, '_blank', 'noopener') });
  const what = hasParts && isPart(pageId) ? '公開しました。公開中のすべてのページに反映しました'
    : userPartOpen ? '公開しました。この共通パーツを置いた公開中のページに反映しました'
      : layoutOpen ? '公開しました。このレイアウトを使う公開中のページに反映しました' : siteMode && pageId === NOT_FOUND ? notFoundPublished(res.htaccess) : '公開しました';
  // Published, but a file of the site could not be written (the server's folder full, say): said
  // instead, the file being as it was (site.md §3.3).
  // On a server, the site may show it only some minutes later (a cache in front, requirements §3.3).
  const unsaved = unsavedWords(res.unsaved);
  status(unsaved || shownLater(`${what}（${clock.format(res.version.at)}）`, serverMode), unsaved ? 'error' : 'ok', actions);
  // A schedule of this draft or an older one has nothing left to do (operations.md §2.2).
  scheduling?.afterPublish().then((note) => note && !unsaved && status(shownLater(`${what}（${clock.format(res.version.at)}）。${note}`, serverMode), 'ok', actions));
  review?.published();
}

// The path of the first Part naming `name` in the page, or null.
function partPath(name, node = state.doc, at = []) {
  for (const [i, c] of (node.children ?? []).entries()) {
    if (c.type === 'Part' && c.props.name === name) return [...at, i];
    const deeper = c.type !== 'Part' ? partPath(name, c, [...at, i]) : null;
    if (deeper) return deeper;
  }
  return null;
}

// ------------------------------------------- a part's slots added and taken off (nocode-plugins.md §3.5, v1's A6)

// The slots of the part open (its own page) that pages may fill now: those of its published version
// and of its names kept (they say the published version's, made so when it is published).
function liveSlotNames() {
  const core = partsUi.core;
  const name = core.partNameOf(pageId);
  const def = partDefs.get(name);
  return new Set([...(def ? core.slotsOf(sf.toJSON(def).children).map((s) => s.name) : []), ...(partRows.get(name)?.slots ?? []).map((s) => s.name)]);
}

// The switch of a heading, words, a button or a picture of the part open.
function slotSwitchFor(path, node) {
  const core = partsUi.core;
  const children = sf.toJSON(state.doc).children;
  const slots = core.slotsOf(children);
  const slot = typeof node.props.slot === 'string' ? node.props.slot : null;
  const kept = partRows.get(core.partNameOf(pageId))?.slots ?? partMetaNow?.slots ?? [];
  return partsUi.ui.slotSwitch({
    node: sf.toJSON(node),
    label: slot === null ? null : core.slotMetaFrom(slots, kept).find((s) => s.name === slot)?.label ?? null,
    sourceShown: sourceShown(),
    live: slot !== null && liveSlotNames().has(slot),
    twice: slot !== null && core.slotCount(children, slot) > 1,
    full: slots.length >= core.SLOT_MAX,
    onAdd: () => addSlot(path),
    onRemove: () => takeSlotOff(path),
  });
}

// The switch drawn again as the source has it (a change refused or given up leaves it as it was).
function slotSwitchAgain() {
  propsKey = null;
  renderProps();
}

// Makes the block at `path` a slot, under a name no page may still fill (parts-core's slotNamesTaken): a
// Fill left for a slot taken off would put that page's words in this block. The part's names and its
// published version are read again first (one published in this session too), and what the pages fill
// (the impact, read from the draft last saved: the names of that draft are taken too). Given up when
// the source changed meanwhile.
async function addSlot(path) {
  const core = partsUi.core;
  const before = state.source;
  const [list, impact] = await Promise.all([
    siteList(),
    fetch(`../api/pages/${pageId}/impact`, { cache: 'no-store' }).then((r) => r.json()).catch(() => null),
  ]);
  readUserParts(list);
  const node = nodeAt(state.doc, path);
  if (state.source !== before || !node || !core.SLOT_TYPES.includes(node.type) || typeof node.props.slot === 'string') {
    slotSwitchAgain();
    status('共通パーツの内容が変わったため、差し込み口にしませんでした。もう一度チェックを付けてください', 'error');
    return;
  }
  const children = sf.toJSON(state.doc).children;
  if (core.slotsOf(children).length >= core.SLOT_MAX) {
    slotSwitchAgain();
    return;
  }
  const treeOf = (source) => {
    try {
      return typeof source === 'string' ? sf.toJSON(sf.parse(source)).children : [];
    } catch {
      return [];
    }
  };
  const name = core.partNameOf(pageId);
  const def = partDefs.get(name);
  const taken = core.slotNamesTaken({
    children,
    saved: treeOf(saving.savedSource),
    published: def ? sf.toJSON(def).children : [],
    kept: partRows.get(name)?.slots ?? partMetaNow?.slots ?? [],
    used: partRows.get(name)?.usedSlots ?? [],
    impact: impact?.wge === 1 ? impact : null,
  });
  const slot = core.slotNameFor(node.type, [taken]);
  if (!apply((doc) => sf.edit.setProp(doc, path, 'slot', slot), path)) {
    slotSwitchAgain();
    return;
  }
  const label = core.slotMetaFrom(core.slotsOf(sf.toJSON(state.doc).children), partRows.get(name)?.slots ?? partMetaNow?.slots ?? []).find((s) => s.name === slot)?.label ?? slot;
  status(`「${label}」を差し込み口にしました。公開すると、この共通パーツを置いたページごとに内容を変えられるようになります`, 'ok', { label: '元に戻す', run: undo });
}

// Releases the slot of the block at `path`: on a part's own page, the same on every page once published;
// on a page, the mark it may not have.
function takeSlotOff(path) {
  const node = nodeAt(state.doc, path);
  const slot = node?.props.slot;
  if (typeof slot !== 'string') return;
  const core = partsUi.core;
  const label = userPartOpen ? core.slotMetaFrom(core.slotsOf(sf.toJSON(state.doc).children), partRows.get(core.partNameOf(pageId))?.slots ?? partMetaNow?.slots ?? []).find((s) => s.name === slot)?.label ?? slot : null;
  const live = userPartOpen && liveSlotNames().has(slot);
  if (!apply((doc) => sf.edit.setProp(doc, path, 'slot', null), path)) {
    slotSwitchAgain();
    return;
  }
  status(!userPartOpen ? '差し込み口を解除しました'
    : live ? `差し込み口「${label}」を解除しました。公開すると、どのページでも共通パーツの内容になり、各ページでこの差し込み口に入れた内容は表示されなくなります`
      : `差し込み口「${label}」を解除しました`, 'ok', { label: '元に戻す', run: undo });
}

// Before a part is published: its slots' names as its source has them now (kept with the names
// people read, nocode-plugins.md §2.6), and a question when pages on the site change with it.
async function partReady() {
  const core = partsUi.core;
  const name = core.partNameOf(pageId);
  readUserParts(await siteList());
  const row = partRows.get(name);
  const label = row?.label ?? name;
  // A slot added here (v1's A6) is named as the window that makes a part names it (文章 2).
  const slots = core.slotMetaFrom(core.slotsOf(sf.toJSON(state.doc).children), row?.slots ?? []);
  if (row && JSON.stringify(slots) !== JSON.stringify(row.slots)) {
    const res = await postJson(`../api/pages/${pageId}/meta`, { label, slots });
    // The name's field sends these from now on, not the ones read when the page opened.
    if (res.ok) partMetaNow = res.meta ?? { label, slots };
  }
  // The pages it changes by name, and the Fills of theirs that would not fit the part as it is now
  // (v1's A7): a slot by its name now, else as it was named before. Where the server does not answer
  // that (a front before it), the count as before.
  const impact = core.partImpactWords ? await fetch(`../api/pages/${pageId}/impact`, { cache: 'no-store' }).then((r) => r.json()).catch(() => null) : null;
  const slotLabel = (slot) => slots.find((s) => s.name === slot)?.label ?? row?.slots.find((s) => s.name === slot)?.label ?? slot;
  const ask = impact?.wge === 1 && impact.ok === true ? core.partImpactWords(label, impact, slotLabel) : core.publishImpactWords(label, row?.usesLive);
  return ask === null || window.confirm(ask);
}

// What publishing the page for addresses not found did (site.md §11): whether the site's .htaccess
// now shows it for addresses the site does not have, as the server says (standalone.md §8.2). Behind
// a front WebGenEngine writes no .htaccess: the web server that serves the site is set up for it.
function notFoundPublished(htaccess) {
  const done = '公開しました（/404.html）';
  if (!htaccess || typeof htaccess.state !== 'string') return `${done}。サイトに無いアドレスでこのページを表示するには、ウェブサーバーの設定が必要です。サーバー管理者に伝えてください`;
  if (htaccess.notFound === 'block') return `${done}。サイトに無いアドレスを開くと、このページが表示されます`;
  if (htaccess.notFound === 'operator') return `${done}。サイトの .htaccess にサーバー管理者の ErrorDocument 404 の設定があるため、サイトに無いアドレスではそちらが表示されます`;
  return `${done}。サイトの .htaccess に設定が無いため、サイトに無いアドレスではまだこのページは表示されません。サーバー管理者に伝えてください`;
}

// Before asking for the page to be published (review.mjs): what is written is saved first, as
// before publishing. The draft's revision, or null when it could not be (said why).
async function readyToAsk() {
  // Typing in the source counts as soon as it is asked (it is read 0.3 s after the last key otherwise).
  if (textarea.value !== state.source) flushTyping();
  if (state.sourceError) {
    status('ソースにエラーがあります。修正してから依頼してください', 'error');
    return null;
  }
  if (stopForPlaceholders('公開を依頼')) return null;
  if (askPlaceholderTexts('公開を依頼') !== null) return null;
  await saveNow();
  if (saving.conflict || state.source !== saving.savedSource) {
    status('保存できていないため、依頼できません', 'error');
    return null;
  }
  // The version asked for is published as it is: its forms' and fields' names stay (forms.md §2.1).
  namedHere.clear();
  return saving.revision;
}

// `unpublish` ("非公開に戻す"): nothing stays published, however many publishes came before.
async function undoPublish(versionId, unpublish = false) {
  const res = await store.undoPublish(versionId, unpublish);
  if (!res.ok) {
    // A part pages on the site use (nocode-plugins.md §2.6), or a version before naming a part gone.
    if (res.reason === 'part-in-use' && partsUi) status(partsUi.core.inUseWords(partLabelOf(partsUi.core.partNameOf(pageId)), res.pages, 'unpublish'), 'error');
    else if (!unpublish && partsUi?.core.partRefusalWords(res, partLabelOf)) status(`公開を取り消せません。前の版は、${partsUi.core.partRefusalWords(res, partLabelOf)}`, 'error');
    else if (unpublish) status(res.reason === 'not-live' ? 'ほかの人が公開し直したため、非公開にできませんでした。履歴を開き直して、もう一度押してください' : serverMessage(res, '非公開にできませんでした'), 'error');
    else status(res.reason === 'not-live' ? 'すでに別の版が公開されているため、取り消せません。履歴から復元してください' : serverMessage(res, '公開を取り消せませんでした'), 'error');
    renderHistory();
    return;
  }
  saving.publishedSource = res.published ? await store.getVersion(res.published.id) : null;
  if (siteMode && !isPart(pageId) && !res.published) {
    sitePaths.livePath = null;
    showPathNote();
    siteAddress();
  }
  showSaveState(restingSaveState());
  renderHistory();
  // On a server, the site may show it only some minutes later (a cache in front, requirements §3.3).
  const done = (text) => status(shownLater(text, serverMode), 'ok');
  if (unpublish && layoutOpen) done('非公開にしました。このレイアウトを使っていたページは、今の決まった見た目に戻りました。内容は下書きに残っています');
  else if (!unpublish && layoutOpen) done(res.published ? '公開を取り消しました。このレイアウトを使うページは、前の内容に戻りました' : '公開を取り消しました。このレイアウトを使っていたページは、今の決まった見た目に戻りました');
  else if (unpublish) done(hasParts && isPart(pageId) ? '非公開にしました。どのページにも表示されていません。内容は下書きに残っています' : '非公開にしました。サイトには表示されません。内容は下書きに残っているので、もう一度「公開」を押せば元に戻ります');
  else if (hasParts && isPart(pageId)) done(res.published ? '公開を取り消しました。すべてのページが前の内容に戻りました' : '公開を取り消しました。どのページにも表示されていません');
  else done(res.published ? '公開を取り消しました。公開中のページは前の内容に戻りました' : '公開を取り消しました。このページは公開されていません');
}

// Asked first: the page leaves the public site at once, and one click does not bring it back.
async function unpublishPage(versionId) {
  const what = hasParts && isPart(pageId) ? 'ヘッダー・フッターを非公開にしますか？\nすべてのページに表示されなくなります。'
    : layoutOpen ? 'このレイアウトを非公開にしますか？\nこのレイアウトを使っていたページは、レイアウトの無い今の決まった見た目に戻ります。内容は下書きに残ります。'
    : userPartOpen ? 'この共通パーツを非公開にしますか？\n公開中のページで使われているときは、非公開にできません。新しくページに置くこともできなくなります。内容は下書きに残ります。' : 'このページを非公開にしますか？\nサイトに表示されなくなります。内容は下書きに残り、もう一度公開すれば元に戻ります。';
  if (!window.confirm(what)) return;
  await undoPublish(versionId, true);
}

$('publish').addEventListener('click', publish);

// 「日時を指定して公開」 (operations-ui.mjs, operations.md §2), where the server has it: what is
// written is saved first, as for 「公開」.
let scheduling = null;
async function scheduleReady() {
  if (state.sourceError) return 'ソースにエラーがあります。修正してから予約してください';
  if (placeholdersLeft().length > 0) return insertUi.patterns.placeholderWords(placeholdersLeft(), '予約');
  const chosen = askPlaceholderTexts('予約');
  if (chosen !== null) return chosen;
  await saveNow();
  if (saving.conflict || state.source !== saving.savedSource) return '保存できていないため、予約できません';
  // The version scheduled is published as it is: its forms' and fields' names stay (forms.md §2.1).
  namedHere.clear();
  return null;
}

async function renderHistory() {
  const panel = $('history');
  if (panel.hidden) return;
  const versions = await store.listVersions();
  const h = document.createElement('h2');
  h.textContent = '履歴';
  const note = document.createElement('p');
  note.className = 'note';
  note.textContent = '公開した版と、10 分ごとの自動保存が残ります。版を復元しても、公開するまでサイトは変わりません。';
  const list = document.createElement('ol');
  // "非公開に戻す" is apart from the rows: it takes the page off the site, not back to a version.
  // A site's first page stays up, as in the list of pages.
  const liveVersion = versions.find((v) => v.live);
  let off = null;
  if (liveVersion && !(siteMode && pageId === 'top')) {
    off = document.createElement('p');
    off.className = 'live-note';
    off.append('公開中です。', button('非公開にする', () => unpublishPage(liveVersion.id), 'needs-publish'));
  }
  for (const v of versions) {
    const li = document.createElement('li');
    // "import": the draft a theme's header or footer replaced (theme-import.md §11).
    const label = `${{ publish: '公開', request: '公開の依頼', import: 'インポート前の下書き' }[v.kind] ?? '自動保存'} ${dateClock.format(v.at)}`;
    const text = document.createElement('span');
    text.textContent = label;
    if (v.live) {
      const live = document.createElement('span');
      live.className = 'live';
      live.textContent = '公開中';
      li.append(text, live);
    } else {
      li.append(text);
    }
    li.append(button('この版を復元', () => restoreVersion(v.id, label)));
    list.append(li);
  }
  if (versions.length === 0) {
    const empty = document.createElement('p');
    empty.className = 'empty';
    empty.textContent = 'まだ版はありません。公開すると、ここに残ります。';
    panel.replaceChildren(h, empty);
    return;
  }
  panel.replaceChildren(...[h, note, off, list].filter(Boolean));
}

async function restoreVersion(id, label) {
  const source = await store.getVersion(id);
  if (source === null) return;
  if (source === state.source) {
    status('今の内容と同じです');
    return;
  }
  replaceSource(source);
  status(`「${label}」の版を復元しました`, 'ok', { label: '元に戻す', run: undo });
}

$('history-toggle').addEventListener('click', () => {
  const panel = $('history');
  panel.hidden = !panel.hidden;
  $('history-toggle').setAttribute('aria-pressed', String(!panel.hidden));
  renderHistory();
});

// ------------------------------------------------------------ layout check
// The page's layout drift (docs/design/align.md §3, R5), in a list by the history: each finding with
// a button that selects its block and one that fixes it, and a window that fixes many after showing
// the page before and after. Every fix is one edit, so one undo takes it back. The list is made
// again whenever the source changes; a button finds its finding again in the page as it is then.

// A value in the screen's words; null is none set.
function alignValueWords(type, attr, value) {
  if (value === null) return '指定なし';
  if (attr === 'columns') return `${value} 列`;
  const def = components.get(type)?.attributes.find((a) => a.name === attr);
  return VALUES_OF[attr]?.[value] ?? (def?.type === 'space' ? SPACE_WORDS[value] ?? value : VALUES[value] ?? value);
}
const ALIGN_WORDS = {
  name: (type, node) => blockName(node ?? { type }),
  attr: (type, attr) => ATTRS_OF[type]?.[attr] ?? ATTRS[attr] ?? attr,
  value: alignValueWords,
};

let layoutKey = null;
const layoutFindings = () => (alignUi && !state.sourceError && state.doc ? alignUi.findDrifts(schema, state.doc) : []);

function renderLayoutCheck() {
  const toggle = $('layout-toggle');
  if (!alignUi || !toggle) return;
  const found = layoutFindings();
  toggle.querySelector('.count').textContent = found.length > 0 ? String(found.length) : '';
  toggle.setAttribute('aria-label', found.length > 0 ? `配置のチェック（${found.length} 件）` : '配置のチェック');
  const panel = $('layout-check');
  if (panel.hidden) {
    layoutKey = null;
    return;
  }
  // Rebuilt only when what it shows changes: ending a text edit renders on pointerdown, before the click lands.
  const key = JSON.stringify([Boolean(state.sourceError), found.map((f) => [f.key, f.value, f.to, f.excerpt])]);
  if (key === layoutKey) return;
  layoutKey = key;
  const h = document.createElement('h2');
  h.textContent = '配置のチェック';
  const note = document.createElement('p');
  note.className = 'note';
  note.textContent = '公開ページで揃わない所や、余分な空白になる所を一覧にします。修正は揃え方・間隔の指定か削除で行い、元に戻す（Ctrl+Z）で戻せます。';
  const empty = (words) => Object.assign(document.createElement('p'), { className: 'empty', textContent: words });
  if (state.sourceError) {
    panel.replaceChildren(h, empty('ソースのエラーを修正すると、チェックできます。'));
    return;
  }
  if (found.length === 0) {
    panel.replaceChildren(h, note, empty('配置のずれは見つかりませんでした。'));
    return;
  }
  const list = document.createElement('ol');
  for (const f of found) {
    const li = document.createElement('li');
    const words = alignUi.driftWords(f, ALIGN_WORDS);
    const text = document.createElement('span');
    const fix = document.createElement('span');
    fix.className = 'note';
    fix.textContent = words.fix;
    text.append(words.what, fix);
    // Pointing at a finding outlines its block in the preview.
    const show = (on) => {
      state.hover = on ? f.path : null;
      drawOverlay();
    };
    li.addEventListener('pointerenter', () => show(true));
    li.addEventListener('pointerleave', () => show(false));
    li.addEventListener('focusin', () => show(true));
    li.addEventListener('focusout', () => show(false));
    li.append(text, button('選択', () => selectFinding(f.key)), button('修正', () => fixFinding(f.key)));
    list.append(li);
  }
  const all = button('まとめて修正…', openFixAll);
  all.className = 'fix-all';
  panel.replaceChildren(h, note, list, all);
}

// The finding of `key` in the page as it is now, or null with the list made again. Source typed and
// not read yet (within the debounce) is read first, so the finding is of the source that will be edited.
function currentFinding(key) {
  if (textarea.value !== state.source) flushTyping();
  const f = alignUi.findingOf(layoutFindings(), key);
  if (!f) {
    layoutKey = null;
    renderLayoutCheck();
    status('ページが変わったため、一覧を更新しました');
  }
  return f;
}

function selectFinding(key) {
  const f = currentFinding(key);
  if (!f) return;
  selectOnly(f.path);
  elementFor(f.path)?.scrollIntoView({ block: 'center' });
}

const removesBlock = (f) => f.kind === 'empty-box' || f.kind === 'empty-text';

// Fixes the findings of `keys` in the tree being edited, found again in it: never by a path from
// another version of the page. All or none: one not there any more stops the edit.
function fixInDoc(doc, keys) {
  const now = alignUi.findDrifts(schema, doc);
  const picked = keys.map((k) => alignUi.findingOf(now, k));
  if (picked.some((f) => !f)) throw new Error('ページが変わったため、修正しませんでした。一覧を確認してから、もう一度押してください');
  alignUi.applyFixes(sf, doc, picked);
}

function fixFinding(key) {
  const f = currentFinding(key);
  if (!f) return;
  const name = blockName(f.node);
  // The row goes with the fix: the focus moves on to the next finding's 修正 (or the list's button).
  const panel = $('layout-check');
  const focused = panel.contains(document.activeElement);
  const at = layoutFindings().findIndex((x) => x.key === key);
  if (apply((doc) => fixInDoc(doc, [key]), removesBlock(f) ? null : f.path)) {
    status(`${name}を${removesBlock(f) ? '削除' : '修正'}しました`, 'ok', { label: '元に戻す', run: undo });
    if (focused) {
      const rows = panel.querySelectorAll('li');
      const next = rows[Math.min(at, rows.length - 1)]?.querySelector('button:last-of-type');
      (next ?? $('layout-toggle')).focus();
    }
  }
}

// The page as it is or would be after the fixes, for the window: drawn as the preview draws it, with
// the blocks that change outlined (blue) and those that go (red, dashed). Nothing in it can be pressed.
function fixPreviewHtml(doc, changed, removed) {
  const mark = (paths, rule) => paths.map((p) => `[data-wge-path="${pathKey(p)}"] { ${rule} }`).join('\n');
  return [
    `<!doctype html><html lang="${pageLang}"><head><meta charset="utf-8">`,
    fontsUi?.fontLinks(theme) ?? '',
    `<style>${renderer.stylesheet({ forms: true, plugins: pluginStyles })}${PREVIEW_CSS}`,
    'body { padding-top: 16px; }',
    // Nothing pressed, and the marks of what changes and what goes: as PREVIEW_MARKS, no plugin's styles hide them.
    '@layer wge-marks {',
    '[data-wge-path] { cursor: default !important; } a, button, input, select, textarea, summary { pointer-events: none !important; }',
    mark(changed, 'outline: 3px solid #0b57d0 !important; outline-offset: 2px !important;'),
    mark(removed, 'outline: 3px dashed #b3261e !important; outline-offset: 2px !important;'),
    '}',
    '</style></head><body><main class="wge-page" data-wge-path="">',
    renderer.renderFragment(doc, '  ', { annotate: true, collectionLabel, langSwitchLabel: langSwitchLabel(), lang: pageLang, embedLabel }),
    '</main></body></html>',
  ].join('\n');
}

// "まとめて修正" (align.md §3.3): what will be fixed, chosen in a list, and the page before and after,
// before anything changes. The page is not touched until 適用, which is one edit.
function openFixAll() {
  if (textarea.value !== state.source) flushTyping();
  const found = layoutFindings();
  if (found.length === 0) return;
  const source = state.source;
  const dialog = document.createElement('dialog');
  dialog.className = 'align-dialog';
  dialog.setAttribute('aria-labelledby', 'align-dialog-title');
  const h = Object.assign(document.createElement('h2'), { id: 'align-dialog-title', textContent: 'まとめて修正' });
  const note = Object.assign(document.createElement('p'), { className: 'note', textContent: '修正する項目を選び、修正前と修正後のページを見比べてから適用します。ほかの部品に揃える修正は、多い方に合わせる推定なので、選んだときだけ行います。適用したあとも、元に戻す（Ctrl+Z）1 回で戻せます。' });
  const list = document.createElement('ul');
  list.className = 'align-choices';
  const boxes = found.map((f, i) => {
    const words = alignUi.driftWords(f, ALIGN_WORDS);
    const li = document.createElement('li');
    const label = document.createElement('label');
    const box = Object.assign(document.createElement('input'), { type: 'checkbox', checked: alignUi.chosenAtFirst(f), id: `align-choice-${i}` });
    label.htmlFor = box.id;
    const fix = Object.assign(document.createElement('span'), { className: 'note', textContent: words.fix });
    label.append(words.what, fix);
    li.append(box, label);
    list.append(li);
    return box;
  });
  const views = document.createElement('div');
  views.className = 'group';
  views.setAttribute('role', 'group');
  views.setAttribute('aria-label', 'プレビュー');
  const before = button('修正前', () => show('before'));
  const after = button('修正後', () => show('after'));
  views.append(before, after);
  const frameEl = Object.assign(document.createElement('iframe'), { title: 'まとめて修正のプレビュー' });
  frameEl.setAttribute('sandbox', 'allow-same-origin');
  const diff = Object.assign(document.createElement('p'), { className: 'align-diff' });
  diff.setAttribute('aria-live', 'polite');
  const actions = document.createElement('div');
  actions.className = 'align-actions';
  const go = button('適用', () => applyChosen(), 'primary');
  actions.append(go, button('キャンセル', () => dialog.close()));
  dialog.append(h, note, list, views, frameEl, diff, actions);

  let view = 'after';
  let plan = null;
  const chosen = () => found.filter((_, i) => boxes[i].checked);
  function show(which) {
    view = which;
    before.setAttribute('aria-pressed', String(which === 'before'));
    after.setAttribute('aria-pressed', String(which === 'after'));
    const keep = chosen().filter((f) => !removesBlock(f)).map((f) => f.path);
    frameEl.srcdoc = which === 'after' ? fixPreviewHtml(plan.doc, plan.changed, []) : fixPreviewHtml(sf.parse(source), keep, plan.removed);
  }
  function update() {
    const doc = sf.parse(source);
    const done = alignUi.applyFixes(sf, doc, chosen());
    plan = { doc, ...done, source: sf.serialize(doc) };
    const n = chosen().length;
    go.disabled = n === 0;
    const d = changedLines(source, plan.source);
    diff.textContent = n === 0 ? '修正する項目を選んでください。' : `${n} 件を修正します。ソースの変更: −${d.removed} 行 +${d.added} 行`;
    show(view);
  }
  // The first block that changes, in sight (the empty frame's own load, on being put in, comes first).
  frameEl.addEventListener('load', () => {
    if (!plan) return;
    const paths = view === 'after' ? plan.changed : [...plan.removed, ...chosen().filter((f) => !removesBlock(f)).map((f) => f.path)].sort(alignUi.comparePaths);
    const el = paths.length > 0 ? frameEl.contentDocument?.querySelector(`[data-wge-path="${pathKey(paths[0])}"]`) : null;
    // Scrolled in the frame alone: scrollIntoView would scroll the window and the editor too.
    if (el) {
      const r = el.getBoundingClientRect();
      const win = frameEl.contentWindow;
      win.scrollTo(0, Math.max(0, win.scrollY + r.top - (win.innerHeight - Math.min(r.height, win.innerHeight)) / 2));
    }
  });
  function applyChosen() {
    const picked = chosen();
    dialog.close();
    if (picked.length === 0) return;
    if (textarea.value !== state.source) flushTyping();
    // What was previewed is what is applied: not over a page changed since.
    if (state.source !== source) {
      status('ページが変わったため、適用しませんでした。もう一度「まとめて修正…」を開いてください', 'error');
      return;
    }
    if (apply((doc) => fixInDoc(doc, picked.map((f) => f.key)), null)) {
      status(`${picked.length} 件を修正しました`, 'ok', { label: '元に戻す', run: undo });
      // The button that opened the window was made again with the list: the focus goes to the list.
      ($('layout-check').querySelector('.fix-all') ?? $('layout-toggle')).focus();
    }
  }
  for (const box of boxes) box.addEventListener('change', update);
  dialog.addEventListener('close', () => dialog.remove());
  document.body.append(dialog);
  update();
  dialog.showModal();
  boxes[0].focus();
}

if (alignUi && $('layout-toggle')) {
  $('layout-toggle').hidden = false;
  $('layout-toggle').addEventListener('click', () => {
    const panel = $('layout-check');
    panel.hidden = !panel.hidden;
    $('layout-toggle').setAttribute('aria-pressed', String(!panel.hidden));
    renderLayoutCheck();
  });
}

// ---------------------------------------------------------------- toolbar

// The source is hidden unless asked for (U2), and the choice is remembered.
const SOURCE_KEY = 'wge-editor-show-source';
const workspace = $('workspace');
const sourceShown = () => !workspace.classList.contains('no-source');

function showSource(on) {
  if (!on && state.sourceError) {
    status('ソースのエラーを修正してから閉じてください', 'error');
    return;
  }
  workspace.classList.toggle('no-source', !on);
  $('source-toggle').setAttribute('aria-pressed', String(on));
  try {
    localStorage.setItem(SOURCE_KEY, on ? '1' : '0');
  } catch {
    // Not remembered without storage.
  }
  renderProps();
  renderBackdrop(true);
  requestAnimationFrame(() => drawOverlay());
}
$('source-toggle').addEventListener('click', () => showSource(!sourceShown()));
try {
  if (localStorage.getItem(SOURCE_KEY) === '1') showSource(true);
} catch {
  // Hidden by default.
}

$('undo').addEventListener('click', undo);
$('redo').addEventListener('click', redo);
$('reset').addEventListener('click', () => {
  replaceSource(sample);
  status('サンプルに戻しました', 'ok', { label: '元に戻す', run: undo });
});

function setWidth(mobile) {
  frameWrap.style.width = mobile ? '375px' : '';
  $('width-pc').setAttribute('aria-pressed', String(!mobile));
  $('width-sp').setAttribute('aria-pressed', String(mobile));
  requestAnimationFrame(() => drawOverlay());
}
$('width-pc').addEventListener('click', () => setWidth(false));
$('width-sp').addEventListener('click', () => setWidth(true));
window.addEventListener('resize', () => drawOverlay());

document.addEventListener('keydown', onKey);

function onKey(e) {
  const typing = e.target instanceof HTMLInputElement || e.target instanceof HTMLTextAreaElement || e.target instanceof HTMLSelectElement;
  // While an input method composes, its keys are its own (R2).
  if (typing || e.isComposing || e.keyCode === 229) return;
  // A block cut before the page changed waits no more (its mark is gone): Esc chooses the box again.
  if (e.key === 'Escape' && state.cut && state.cut.source !== state.source) state.cut = null;
  // Choosing, writing and moving blocks from the keyboard (editor-ux.md §4.3, keys-core.mjs): on the
  // preview itself (its frame, or its page while nothing is written there), never on a button or a menu.
  const onCanvas = e.target === frameWrap || (e.target?.ownerDocument != null && e.target.ownerDocument === previewDoc());
  const action = canvasAction(e, { onCanvas, selected: Boolean(state.selected), cut: Boolean(state.cut) });
  if (action !== null) {
    e.preventDefault();
    canvasKey(action);
    return;
  }
  const mod = e.ctrlKey || e.metaKey;
  const key = e.key.toLowerCase();
  if (mod && key === '/') {
    e.preventDefault();
    showSource(!sourceShown());
  } else if (mod && key === 'z' && !e.shiftKey) {
    e.preventDefault();
    undo();
  } else if (mod && (key === 'y' || (key === 'z' && e.shiftKey))) {
    e.preventDefault();
    redo();
  } else if (mod && key === 'd' && state.selected) {
    e.preventDefault();
    duplicateSelected();
  } else if (e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown') && state.selected) {
    e.preventDefault();
    const before = state.source;
    moveBy(e.key === 'ArrowUp' ? -1 : 1);
    if (state.source !== before && state.selected) say(movedWords(placeOf(state.selected)));
  } else if ((e.key === 'Delete' || e.key === 'Backspace') && state.selected) {
    e.preventDefault();
    removeSelected();
  } else if (e.key === 'Escape') {
    // After Esc ends editing, the next Esc climbs to the parent, then clears the selection.
    // selectOnly, since select() would start editing again.
    selectOnly(state.selected && state.selected.length > 1 ? state.selected.slice(0, -1) : null);
    if (onCanvas) say(state.selected ? chosenBlockWords(placeOf(state.selected)) : '部品の選択を解除しました。');
  }
}

// ------------------------------------------------- choosing and moving blocks by the keys (editor-ux.md §4.3)

// Tells a screen reader (the preview's live line): emptied first, so the same words are said again.
function say(words) {
  const el = $('canvas-said');
  if (!el) return;
  el.textContent = '';
  requestAnimationFrame(() => {
    el.textContent = words;
  });
}

// A block as the keys say it: its name, its words (a text block's, a picture's alternative text),
// the box it is in and its place there (comments not counted).
function placeOf(path) {
  const node = nodeAt(state.doc, path);
  const parent = path.slice(0, -1);
  const box = nodeAt(state.doc, parent);
  const text = kindOf(node) === 'text' ? elementFor(path)?.textContent ?? '' : node.type === 'Image' ? node.props.alt ?? '' : '';
  const place = box.children.slice(0, path.at(-1)).filter((c) => c.type !== 'comment').length + 1;
  return { name: blockName(node), text, box: parent.length === 0 ? NAMES.document : blockName(box), place };
}

// The blocks the preview draws, in its order (the page itself and the parts around it have no path).
const drawnBlocks = () => blockOrder([...(previewDoc()?.querySelectorAll('[data-wge-path]') ?? [])].map((el) => el.dataset.wgePath));

// Chooses a block from the keys: in view, framed, said. Writing in another one ends first.
function chooseByKey(path) {
  if (state.editing) finishEditing();
  selectOnly(path);
  elementFor(path)?.scrollIntoView({ block: 'nearest' });
  drawOverlay();
  say(chosenBlockWords(placeOf(path)));
}

function canvasKey(action) {
  if (action === 'cancel-cut') {
    state.cut = null;
    drawOverlay();
    status('');
    say('移動をやめました。');
    return;
  }
  if (state.sourceError) {
    say('ソースにエラーがあります。修正してから操作してください。');
    return;
  }
  if (action === 'enter') return enterSelected();
  if (action === 'cut') return cutSelected();
  if (action === 'paste') return pasteCut();
  const next = step(drawnBlocks(), state.selected, action);
  if (next.path) chooseByKey(next.path);
  else say(EDGE_WORDS[next.edge] ?? '');
}

// Enter: writing in a block of words (a Part's first slot of words), else into a box (its first block).
function enterSelected() {
  const path = state.selected;
  const node = path && nodeAt(state.doc, path);
  if (!node) return;
  if (kindOf(node) === 'text') {
    startEditing(path, null);
    return;
  }
  const slot = node.type === 'Part' ? partSlots(node).find((s) => kindOf({ type: s.type }) === 'text') : null;
  if (slot) {
    selectSlot(path, slot, null);
    return;
  }
  const inside = step(drawnBlocks(), path, 'child');
  if (inside.path) chooseByKey(inside.path);
  else say('この部品には、ここで入力する文字がありません。設定は右の欄で変更できます。');
}

// Ctrl+X: the block waits, marked, for where it goes (nothing is taken out until Ctrl+V). Said by the
// status line (role="status"), once.
function cutSelected() {
  const path = state.selected;
  const name = blockName(nodeAt(state.doc, path));
  state.cut = { path, source: state.source, name };
  drawOverlay();
  status(cutWords(name), '', { label: '移動をやめる', run: () => canvasKey('cancel-cut') });
}

// Ctrl+V: the block cut goes where pasteTarget says, as one move (one step of 元に戻す). What becomes
// of it is said by the status line (role="status").
function pasteCut() {
  const cut = state.cut;
  const refuse = (why, box = '') => status(pasteRefusal(why, cut.name, box), 'error');
  // Any change of the page since moves the paths: the block is cut again.
  if (cut.source !== state.source) {
    state.cut = null;
    drawOverlay();
    refuse('stale');
    return;
  }
  const isBox = (p) => {
    const n = nodeAt(state.doc, p);
    return Boolean(n) && kindOf(n) === 'container' && n.type !== 'Part';
  };
  const moving = nodeAt(state.doc, cut.path).type;
  const t = pasteTarget(cut.path, state.selected, { isBox, count: (p) => nodeAt(state.doc, p).children.length, takes: (p) => placeable(nodeAt(state.doc, p).type, moving) });
  if (t.error) {
    refuse(t.error);
    return;
  }
  const box = nodeAt(state.doc, t.parent);
  if (!placeable(box.type, nodeAt(state.doc, cut.path).type)) {
    refuse('place', t.parent.length === 0 ? NAMES.document : blockName(box));
    return;
  }
  const args = moveArgs(cut.path, t.parent, t.index);
  if (args.error) {
    refuse('self');
    return;
  }
  state.cut = null;
  if (args.noop) {
    drawOverlay();
    say(`${cut.name}は、すでにその位置にあります。`);
    return;
  }
  const before = state.source;
  moveBlock(cut.path, args);
  if (state.source === before) return;
  status(movedWords(placeOf(state.selected)), 'ok', { label: '元に戻す', run: undo });
}

// ------------------------------------------------------------------- start

const readable = (source) => {
  try {
    sf.parse(source);
    return true;
  } catch {
    return false;
  }
};

// Served with the PHP API, the page lives on the server; the first open there starts from
// the sample. Otherwise it lives in this browser, starting from what the earlier prototype
// kept, else the sample. The server's own error in its place (5xx) is not that: said below as a refusal.
const ping = await pingOf();
pingRead(ping);
// A server with accounts of its own asks to sign in first; nothing is written yet, so the page can go.
if (loginNeeded(ping)) await goToLogin();
// Signed in, where the second step is required and not set up yet: that comes first (standalone.md §10).
if (enrollNeeded(ping)) await goToEnroll();
if (ping?.wge === 1 && ping.ok === false) {
  // The front refused (signed out, or the server behind it is down): never fall back to this browser's copy.
  status(serverMessage(ping, 'サーバーが編集を受け付けませんでした'), 'error');
  throw new Error('the save API refused the editor');
}
// Which edition (editions.md §6): opened without /e/<id>, the page goes to itself under it, so that
// it keeps saving to the edition it opened even if another is made live meanwhile.
const edition = editionOf(ping);
const pinned = pinnedHref(location.href, edition);
if (pinned !== null) {
  location.replace(pinned);
  await new Promise(() => {});
}
if (edition !== null) {
  $('edition-bar').textContent = editionLine(edition);
  $('edition-bar').hidden = false;
}
showAccount(ping?.account, { beforeSignOut: () => { finishEditing(); return saveNow(); } });
// With a blog, "top" is the contents page the server makes: the list of posts opens instead.
if (ping?.wge === 1 && ping.blog === true && ping.site !== true && pageId === 'top') {
  location.replace('posts.html');
  await new Promise(() => {});
}
// On its own, just set up (no kind of site, nothing written yet, and the operator left the kind to the
// screen): an admin chooses what kind of site it is first (site-settings.md §5), before the first page
// is opened here, so that it does not start as the sample.
if (ping?.wge === 1 && ping.site !== true && ping.blog !== true && pageId === 'top' && Array.isArray(ping.account?.can) && ping.account.can.includes('admin')) {
  const settings = await fetch('../api/settings', { cache: 'no-store' }).then((r) => r.json()).catch(() => null);
  if (settings?.wge === 1 && settings.ok === true && settings.firstTime === true) {
    location.replace('settings.html');
    await new Promise(() => {});
  }
}
// Behind a front, the published site is served on its own origin and the API says where (server.md §6).
const SITE_ROOT = typeof ping?.siteUrl === 'string' && /^https?:\/\//.test(ping.siteUrl) ? ping.siteUrl.replace(/\/?$/, '/') : '../site/';
// A site's page is seen where it is written; its header and footer from the top page (site.md).
let SITE_URL = pageId === 'top' ? SITE_ROOT : `${SITE_ROOT}${pageId}/`;
siteMode = ping?.wge === 1 && ping.site === true;
hasParts = ping?.wge === 1 && (ping.parts === true || siteMode);
dataTypes = siteMode && Array.isArray(ping.types) ? ping.types : [];
formsOn = ping?.wge === 1 && ping.ok === true && ping.account != null && typeof ping.siteUrl === 'string';
// A thing of a data type is not a page: it opens in its own form (data.md §5).
if (dataTypes.length > 0 && pageId.startsWith('data-')) {
  location.replace(`posts.html#e=${pageId}`);
  await new Promise(() => {});
}
const siteName = siteMode && typeof ping.siteName === 'string' ? ping.siteName : '';
// A site's languages (i18n.md §8): nothing of them shows without.
if (siteMode && Array.isArray(ping.langs) && ping.langs.length > 1 && ping.langs.every((l) => typeof l === 'string')) siteLangs = ping.langs;
pageLang = partLang(pageId) && isPart(pageId) ? partLang(pageId) : siteLangs[0] ?? 'ja';
if (siteMode) $('posts-link').textContent = ping.blog === true ? '一覧' : 'ページ一覧';
if (hasParts && isPart(pageId)) {
  SITE_URL = SITE_ROOT;
  const name = pageId.startsWith(HEADER) ? 'ヘッダー' : 'フッター';
  $('page-name').textContent = siteLangs.length > 1 ? `${name}（${LANG_WORDS[pageLang] ?? pageLang}のすべてのページに共通）` : `${name}（すべてのページに共通）`;
  document.title = `${name} – エディタ`;
}
// One of the site's own parts (nocode-plugins.md §3.2): edited here alone, named by its name; seen on
// the pages that put it.
userPartOpen = siteMode && partsUi !== null && partsUi.core.isUserPartId(pageId);
if (userPartOpen) {
  SITE_URL = SITE_ROOT;
  $('page-name').textContent = `共通パーツ「${partsUi.core.partNameOf(pageId)}」`;
  document.title = '共通パーツ – エディタ';
}
// A layout (classic-theme-import.md §3.7.5): edited here as the header is, its frames shown with
// sample values; made when first opened, from the look the site has without it (§8.3 の 7).
layoutOpen = siteMode && layoutUi !== null && layoutUi.layoutsOffered(ping) ? layoutUi.layoutOf(pageId) : null;
if (layoutOpen) {
  SITE_URL = SITE_ROOT;
  const name = layoutUi.layoutTitle(layoutOpen.kind, layoutOpen.lang ? LANG_WORDS[layoutOpen.lang] ?? layoutOpen.lang : null);
  $('page-name').textContent = `${name}（このレイアウトのページすべてに共通）`;
  document.title = `${name} – エディタ`;
}
$('view-site').href = SITE_URL;
// The header, footer and a site's first page start from a short page of their own, not the sample.
// A blog is a folder of a larger site, so its name links to where the blog is seen. Another
// language's header or footer starts as a copy of the main one on the site (i18n.md §8).
const blogTitle = typeof ping?.blogTitle === 'string' ? ping.blogTitle : '';
const mainPart = hasParts && isPart(pageId) && partLang(pageId) ? partSource(await siteList(), pageId.startsWith(HEADER) ? HEADER : FOOTER) : null;
const firstSource = mainPart !== null && readable(mainPart) ? mainPart
  : userPartOpen ? '<Stack gap="sm">\n  <Heading level="2" slot="heading">見出し</Heading>\n  <Text slot="text">文章を入れてください。</Text>\n</Stack>\n'
  : layoutOpen ? layoutUi.layoutSource(layoutOpen.kind, { blogTitle: blogTitle || 'ブログ' })
  : hasParts && isPart(pageId)
    ? (siteMode ? partTemplate(pageId.startsWith(HEADER) ? HEADER : FOOTER, siteName) : partTemplate(pageId, blogTitle || 'ブログ', SITE_ROOT.startsWith('http') ? SITE_ROOT : null))
    : !siteMode ? sample : pageId === NOT_FOUND ? notFoundTemplate() : postTemplate(siteName || 'トップページ');
let page;
// With the API there, the page opens from the server or not at all (server.md §6.3): this browser's
// copy is only for the editor served without the API (serve.mjs, where ping is no answer of its).
if (ping?.wge === 1) {
  const opened = await openServerPage('../api', pageId, firstSource);
  if (opened.refused) {
    // Deleted from the list of posts, refused by the front (its words as they are) or not answered.
    // The page for addresses not found is not made while another page has its address (site.md §11).
    const notFoundTaken = siteMode && pageId === NOT_FOUND && opened.refused.reason === 'path-taken';
    cannotOpen(opened.refused.reason === 'deleted' ? deletedHelp() : notFoundTaken ? 'アドレス /404.html を、ほかのページ（ゴミ箱のページを含む）が使っているため、見つからないときのページを作成できません。そのページのアドレスを変更してから開き直してください。' : opened.refused.message);
    // A session that ended (standalone.md §5): signed in again, the page opens again.
    if (signedOut(opened.refused)) offerSignIn(() => location.reload());
    await new Promise(() => {});
  }
  ({ page, store } = opened);
  serverMode = true;
}
if (serverMode) {
  $('posts-link').hidden = false;
  // Who else has this page open (editor-ux.md §6.1): a module of its own, so that a front without its
  // way, or a page not answered, says nothing. Told only: saving keeps its 409.
  import('./presence.mjs').then((m) => m.startPresence(pageId, $('presence-bar'))).catch(() => {});
  // "サンプルに戻す" is for trying the editor alone; on the server it would replace a real page.
  $('reset').hidden = true;
  postInSite = siteMode && page.meta?.kind === 'post';
  if (userPartOpen) showPartMeta(page.meta);
  else if (page.meta && !layoutOpen) showMeta(page.meta);
  // Its title for search results and noindex (wp-import.md §12.9): a page or a post, not a part nor
  // the page for addresses not found (no search engine shows it).
  if (page.meta && !userPartOpen && !layoutOpen && !isPart(pageId) && pageId !== NOT_FOUND) {
    seoBox = seoPanel(page.meta);
    propsKey = null;
    renderProps();
  }
  if (siteMode && !isPart(pageId) && !userPartOpen && !layoutOpen) siteAddress();
  // A page set to be written without its layout (classic-theme-import.md §3.7.11).
  layoutNone = page.meta?.layout === 'none';
  // The page for addresses not found (site.md §11): its address is fixed, and no search engine shows
  // it, so its title alone is written here; the line under the toolbar says what it is.
  if (siteMode && pageId === NOT_FOUND) {
    $('page-address').hidden = true;
    $('page-description-open').hidden = true;
    $('not-found-bar').hidden = false;
  }
  // A translation (i18n.md §8): its language, and a line with its original (filled once the list is
  // read) and whether the original is newer.
  if (siteLangs.length > 1 && typeof page.meta?.lang === 'string') pageLang = page.meta.lang;
  if (siteLangs.length > 1 && typeof page.meta?.of === 'string') {
    translationOf = page.meta.of;
    $('lang-bar-of').textContent = `${LANG_WORDS[pageLang] ?? pageLang}版です。`;
    $('lang-bar-stale').hidden = page.meta.stale !== true;
    $('lang-bar').hidden = false;
  }
}
if (!page) {
  const legacy = storage.getItem(LEGACY_KEY);
  page = await store.load(legacy !== null && readable(legacy) ? legacy : sample);
}
Object.assign(saving, { revision: page.draft.revision, savedAt: page.draft.savedAt });
saving.publishedSource = page.published ? await store.getVersion(page.published.id) : null;
if (readable(page.draft.source)) {
  saving.savedSource = page.draft.source;
  setSource(page.draft.source);
} else {
  // The sample is saved over the unreadable draft on the next autosave.
  setSource(sample);
  status('保存されていた下書きを読めなかったため、サンプルを開きました', 'error');
}
showSaveState(saving.savedSource === state.source ? 'saved' : 'pending');
if (serverMode && hasParts && !isPart(pageId)) loadSiteParts();
// Which of its Html go out as written, where raw HTML is offered (rendering.md §7.23).
if (serverMode && !isPart(pageId)) loadRawTrusted();
// The header and footer draw the site's parts they put too (nocode-plugins.md §3.4).
else if (serverMode && siteMode && isPart(pageId)) {
  siteList().then((res) => {
    readUserParts(res);
    propsKey = null;
    // With the plugins' styles too (plugins.md §12.3).
    if ((partRows.size > 0 || pluginStyles !== null) && !state.editing) render();
  });
}
if (serverMode && siteMode) loadLinkChoices();
if (serverMode) scheduling = await scheduleInEditor({ pageId, revision: () => saving.revision, ready: scheduleReady, status });
// Requests to publish (review.md §5): a module of its own, loaded so that a front which does not
// pass its files leaves the editor as it was.
if (serverMode) review = await import('./review.mjs').then((m) => m.editorReview({ pageId, status, ready: readyToAsk, source: () => state.source, search: () => (seoBox ? { seoTitle: seoTitleValue($('page-seo-title').value), noindex: $('page-noindex').checked } : null) })).catch(() => null);
// A blog post's categories and tags (taxonomy.md §6.1), as the requests' module: none where the server
// (or a front) does not answer their list. A writer may change a published post's no more than its title.
if (serverMode && ping.blog === true && !isPart(pageId) && (!siteMode || postInSite)) {
  termsBox = await import('./terms-panel.mjs').then((m) => m.termsPanel({
    pageId,
    initial: page.meta?.terms,
    status,
    published: () => saving.publishedSource !== null,
    canPublish: () => !Array.isArray(currentAccount()?.can) || currentAccount().can.includes('publish'),
  })).catch(() => null);
  if (termsBox) {
    // Also from the toolbar, beside 説明文: on a narrow screen the right panel is below the preview
    // with little room, and while a block is selected it shows the block's settings.
    $('page-terms-open').hidden = false;
    $('page-terms-pop').addEventListener('toggle', (event) => {
      termsInPopover = event.newState === 'open';
      if (termsInPopover) {
        $('page-terms-pop').append(termsBox.element);
      } else {
        propsKey = null;
        renderProps();
      }
    });
    propsKey = null;
    renderProps();
  }
}
// A blog post's featured picture (blog.md §15), loaded as the categories' module: none where the
// media's module cannot be read. A writer may not change a published post's, as its title and the rest.
if (serverMode && ping.blog === true && !isPart(pageId) && (!siteMode || postInSite)) {
  featuredBox = await import('./featured-panel.mjs').then((m) => m.featuredPanel({
    pageId,
    initial: typeof page.meta?.featured === 'string' ? page.meta.featured : '',
    metaBody: postMetaBody,
    status,
    published: () => saving.publishedSource !== null,
    canPublish: () => !Array.isArray(currentAccount()?.can) || currentAccount().can.includes('publish'),
  })).catch(() => null);
  if (featuredBox) {
    propsKey = null;
    renderProps();
  }
}
