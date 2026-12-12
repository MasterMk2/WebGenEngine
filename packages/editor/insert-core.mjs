// The insert menu in groups, with a field to narrow it down by words (docs/design/patterns.md §2),
// apart from the DOM so that node can test it. The editor gives the blocks that may stand where the
// new one goes (the schema's rules); here they are put in their groups and matched with what is typed.

/** The groups, in the menu's order: what is used most first, then what is used to build a page. */
export const GROUPS = [
  // A layout's own parts (classic-theme-import.md §3.7.5): the editor gives them this group in a layout only.
  { id: 'layout-parts', label: 'レイアウトの部品' },
  { id: 'basic', label: '基本' },
  { id: 'media', label: '画像・動画・地図' },
  { id: 'lists', label: '表・リスト' },
  { id: 'patterns', label: 'パターン（組み合わせで追加）' },
  // The site's own published parts (nocode-plugins.md §3.1): the editor gives them this group.
  { id: 'parts', label: '共通パーツ' },
  { id: 'layout', label: '並べ方・枠' },
  { id: 'site', label: 'ヘッダー・フッター' },
  { id: 'form', label: 'フォーム' },
  { id: 'data', label: 'データ' },
  { id: 'other', label: 'その他' },
];

/** Each block's group by the menu's name for it; a name not here goes in 「そのほか」, so nothing added elsewhere is lost. */
export const GROUP_OF = {
  Heading: 'basic', Text: 'basic', Button: 'basic', Quote: 'basic', Details: 'basic', Divider: 'basic',
  Image: 'media', Video: 'media', Embed: 'media',
  BulletList: 'lists', NumberedList: 'lists', ListItem: 'lists', Table: 'lists', Row: 'lists', HeaderCell: 'lists', Cell: 'lists',
  Hero: 'patterns',
  Section: 'layout', Stack: 'layout', Grid: 'layout', Card: 'layout', Notice: 'layout',
  Nav: 'site', NavLink: 'site', SkipLink: 'site', LangSwitch: 'site',
  ContactForm: 'form', FieldText: 'form', FieldEmail: 'form', FieldTel: 'form', FieldTextarea: 'form', FieldSelect: 'form', FieldCheckbox: 'form', Submit: 'form',
  FieldRadio: 'form', FieldCheckboxes: 'form', FieldDate: 'form', FieldNumber: 'form',
  Collection: 'data',
};

/** More words to find a block by: readings in hiragana (typed before converting), other names, and the source's name. */
export const KEYWORDS = {
  Heading: 'みだし たいとる 題名 Heading', Text: 'ぶんしょう だんらく 段落 テキスト Text', Button: 'ぼたん リンク りんく Button',
  Quote: 'いんよう 声 Quote', Details: 'おりたたみ しつもん 質問 FAQ Details', Divider: 'くぎりせん 線 せん Divider',
  Image: 'がぞう しゃしん 写真 Image', Video: 'どうが ゆーちゅーぶ YouTube ビデオ', Embed: 'ちず マップ うめこみ Google Embed',
  BulletList: 'かじょうがき りすと リスト List', NumberedList: 'ばんごう りすと リスト List', ListItem: 'りすと こうもく 項目', Table: 'ひょう テーブル Table',
  Row: 'ぎょう 行 Row', HeaderCell: 'みだし せる セル', Cell: 'せる セル Cell',
  Hero: 'ぼうとう ひーろー ヒーロー 題名 メインビジュアル',
  Section: 'くかく セクション Section', Stack: 'ならび たて よこ Stack', Grid: 'こうし れつ 列 Grid', Card: 'かーど 囲み', Notice: 'おしらせ 囲み 枠',
  Nav: 'めにゅー ナビ Nav', NavLink: 'めにゅー こうもく', SkipLink: 'ほんぶん スキップ', LangSwitch: 'げんご 英語 English',
  ContactForm: 'おといあわせ ふぉーむ Form', FieldText: 'らん 欄', FieldEmail: 'めーる 欄', FieldTel: 'でんわ 欄', FieldTextarea: 'らん 欄', FieldSelect: 'せんたく 欄', FieldCheckbox: 'ちぇっく 同意 欄', Submit: 'そうしん ボタン',
  FieldRadio: 'らじお せんたく 欄 Radio', FieldCheckboxes: 'ちぇっく ふくすう 複数 欄', FieldDate: 'ひづけ にちじ 日 欄 Date', FieldNumber: 'すう かず 数字 にんずう 欄 Number',
  Collection: 'でーた いちらん 一覧',
};

/** Up to this many blocks, the menu is a plain list (in a table, a list, a form, a quotation): groups would only add lines. */
export const FLAT_UP_TO = 8;

const KATAKANA = /[ァ-ヶ]/g;
/** Text as it is compared: compatibility forms (full-width letters), small letters, katakana as hiragana, no spaces. */
export function normalize(text) {
  return String(text ?? '').normalize('NFKC').toLowerCase().replace(KATAKANA, (c) => String.fromCharCode(c.charCodeAt(0) - 0x60)).replace(/\s+/g, '');
}

// Words that find a whole group (「パターン」 lists the patterns). Not the groups' names: 「地図」 would find every picture.
const GROUP_WORDS = { patterns: 'パターン まとまり ひな形', form: 'フォーム', data: 'データ' };

/** Whether an item ({ label, keywords, group }) has every word of what is typed (words apart by spaces). */
export function matches(item, query) {
  const words = String(query ?? '').normalize('NFKC').trim().split(/\s+/).map(normalize).filter(Boolean);
  if (words.length === 0) return true;
  const hay = normalize(`${item.label} ${item.keywords ?? ''} ${GROUP_WORDS[item.group] ?? ''}`);
  return words.every((w) => hay.includes(w));
}

/**
 * The menu to draw from the items that may go here ({ key, name, label, keywords? } in the editor's
 * order) and what is typed: { flat, sections: [{ id, label, items }], shown, total }. A flat menu has one
 * section with no label and is never narrowed down. Each item gains its group and its keywords.
 */
export function menuSections(items, query = '') {
  const all = items.map((item) => ({ ...item, group: item.group ?? GROUP_OF[item.name] ?? 'other', keywords: [item.keywords, KEYWORDS[item.name]].filter(Boolean).join(' ') }));
  if (all.length <= FLAT_UP_TO) return { flat: true, sections: [{ id: null, label: null, items: all }], shown: all.length, total: all.length };
  const sections = GROUPS.map((g) => ({ id: g.id, label: g.label, items: all.filter((i) => i.group === g.id && matches(i, query)) })).filter((s) => s.items.length > 0);
  return { flat: false, sections, shown: sections.reduce((n, s) => n + s.items.length, 0), total: all.length };
}
