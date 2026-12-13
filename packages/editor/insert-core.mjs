// The insert menu in groups, with a field to narrow it down by words (docs/design/patterns.md §2),
// apart from the DOM so that node can test it. The editor gives the blocks that may stand where the
// new one goes (the schema's rules); here they are put in their groups and matched with what is typed.
// The groups' names and the words to find a block by are in the tables (words/<language>/insert.json).

import { words } from './words.mjs';

/** The groups, in the menu's order: what is used most first, then what is used to build a page. */
export const GROUPS = [
  // A layout's own parts (classic-theme-import.md §3.7.5): the editor gives them this group in a layout only.
  { id: 'layout-parts', label: words('insert.group.layout-parts') },
  { id: 'basic', label: words('insert.group.basic') },
  { id: 'media', label: words('insert.group.media') },
  { id: 'lists', label: words('insert.group.lists') },
  { id: 'patterns', label: words('insert.group.patterns') },
  // The site's own published parts (nocode-plugins.md §3.1): the editor gives them this group.
  { id: 'parts', label: words('insert.group.parts') },
  { id: 'layout', label: words('insert.group.layout') },
  { id: 'site', label: words('insert.group.site') },
  { id: 'form', label: words('insert.group.form') },
  { id: 'data', label: words('insert.group.data') },
  { id: 'other', label: words('insert.group.other') },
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
  Heading: words('insert.find.heading'),
  Text: words('insert.find.text'),
  Button: words('insert.find.button'),
  Quote: words('insert.find.quote'),
  Details: words('insert.find.details'),
  Divider: words('insert.find.divider'),
  Image: words('insert.find.image'),
  Video: words('insert.find.video'),
  Embed: words('insert.find.embed'),
  BulletList: words('insert.find.bullet-list'),
  NumberedList: words('insert.find.numbered-list'),
  ListItem: words('insert.find.list-item'),
  Table: words('insert.find.table'),
  Row: words('insert.find.row'),
  HeaderCell: words('insert.find.header-cell'),
  Cell: words('insert.find.cell'),
  Hero: words('insert.find.hero'),
  Section: words('insert.find.section'),
  Stack: words('insert.find.stack'),
  Grid: words('insert.find.grid'),
  Card: words('insert.find.card'),
  Notice: words('insert.find.notice'),
  Nav: words('insert.find.nav'),
  NavLink: words('insert.find.nav-link'),
  SkipLink: words('insert.find.skip-link'),
  LangSwitch: words('insert.find.lang-switch'),
  ContactForm: words('insert.find.contact-form'),
  FieldText: words('insert.find.field-text'),
  FieldEmail: words('insert.find.field-email'),
  FieldTel: words('insert.find.field-tel'),
  FieldTextarea: words('insert.find.field-textarea'),
  FieldSelect: words('insert.find.field-select'),
  FieldCheckbox: words('insert.find.field-checkbox'),
  Submit: words('insert.find.submit'),
  FieldRadio: words('insert.find.field-radio'),
  FieldCheckboxes: words('insert.find.field-checkboxes'),
  FieldDate: words('insert.find.field-date'),
  FieldNumber: words('insert.find.field-number'),
  Collection: words('insert.find.collection'),
};

/** Up to this many blocks, the menu is a plain list (in a table, a list, a form, a quotation): groups would only add lines. */
export const FLAT_UP_TO = 8;

const KATAKANA = /[ァ-ヶ]/g;
/** Text as it is compared: compatibility forms (full-width letters), small letters, katakana as hiragana, no spaces. */
export function normalize(text) {
  return String(text ?? '').normalize('NFKC').toLowerCase().replace(KATAKANA, (c) => String.fromCharCode(c.charCodeAt(0) - 0x60)).replace(/\s+/g, '');
}

// Words that find a whole group (「パターン」 lists the patterns). Not the groups' names: 「地図」 would find every picture.
const GROUP_WORDS = { patterns: words('insert.find.group-patterns'), form: words('insert.find.group-form'), data: words('insert.find.group-data') };

/** Whether an item ({ label, keywords, group }) has every word of what is typed (words apart by spaces). */
export function matches(item, query) {
  const typed = String(query ?? '').normalize('NFKC').trim().split(/\s+/).map(normalize).filter(Boolean);
  if (typed.length === 0) return true;
  const hay = normalize(`${item.label} ${item.keywords ?? ''} ${GROUP_WORDS[item.group] ?? ''}`);
  return typed.every((w) => hay.includes(w));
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
