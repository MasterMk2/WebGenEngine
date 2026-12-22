// ACF (Advanced Custom Fields) as WebGenEngine's data types (docs/design/wp-plugin-data.md §3 and
// §9; D3a of §6). Apart from the page, the zip and the server, so the tests run it without a browser:
//
// - where each field group goes, by its location rules (§3.2): a post type of its own (a data type),
//   the posts or the pages (a table at the end of each draft, §3.6), or nowhere (reported);
// - the candidates (the owner's choice 7 of §7.1: every post type in the WXR files), each with a mark
//   when it looks like holding people's details (by its name: an order, a member; by its fields: an
//   e-mail address, a phone number, an address), and such a one not chosen at first;
// - for the post types chosen, the declaration's new types (each field with the spec of what it is
//   made from), held to Data::fromDeclaration's rules by the tests;
// - how a value read from WordPress becomes a field's value (convertValue). The server (D3b) reads the
//   values from the WXR's postmeta, PHP's serialized ones by its own small reader (the owner's choice
//   6), and converts them as here: the shared cases are packages/source/fixtures/acf/values.json;
// - what is not taken, or taken otherwise, reported (§3.5 of the requirements).
//
// Nothing here is trusted. acf.json is the old site's (anyone could have written it) and P0
// (wp-export-core.mjs) looked only at its outer shape; the server's summary of the WXR files is read
// as carefully. Everything is read within LIMITS; names read are looked up by own keys only (a
// "__proto__" or a "constructor" is a name like any other) and never made keys of a plain object;
// choices and layouts are read whether they came as a list or as an object.

import { plainLabel, quotable } from './classic-theme-core.mjs';
import { entryId } from './data-core.mjs';
import { FIELD_LABELS, NO_FIELD_LABEL, NO_TYPE_LABEL, PERSONAL_FIELDS_JA, PERSONAL_NAMES_JA, YES_NO } from './import-site-words.mjs';
import { idFromName, LIMITS as TYPE_LIMITS, uniqueId } from './types-core.mjs';
import { words } from './words.mjs';

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const own = (o, k) => isObject(o) && Object.prototype.hasOwnProperty.call(o, k);

/** How much is read (wp-plugin-data.md §5, §9). Characters are code units before cleaning. */
export const LIMITS = {
  groups: 200,
  // Fields of one group, nested ones counted (sub_fields, layouts); nesting at most (P0's acfNesting).
  fields: 500,
  depth: 16,
  choices: 1000,
  // A group's location: OR groups, each of AND rules.
  or: 50,
  and: 20,
  postTypes: 200,
  // The server's summary of the WXR files: post types, and for each its meta keys, taxonomies and terms.
  summaries: 200,
  metaKeys: 500,
  taxonomies: 20,
  terms: 500,
  stats: 5000,
  // Items of one value used (a checkbox's, a relationship's), and one value's characters read.
  list: 200,
  raw: 100000,
  // A name or a label read before it is cleaned, and a field's instructions.
  read: 1000,
  hint: 10000,
  // The choices' pairs sent to the server in all (the types' fields, then the posts' and the pages'
  // tables; ImportData::MAX_MAPS): read there, a pair is some 20 times its JSON.
  maps: 20000,
};

// ------------------------------------------------------------ words

// eslint-disable-next-line no-control-regex
const CONTROLS = /[\u0000-\u001f\u007f]/g;
// eslint-disable-next-line no-control-regex
const CONTROLS_BUT_LINES = /[\u0000-\u0008\u000b-\u001f\u007f]/g;
const LONE = /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/g;
// As data-core.mjs's (Data.php's) address: http(s) absolute, or from the site's root.
// eslint-disable-next-line no-control-regex
const URL_FORM = /^(?:https?:\/\/[^ "<>\\\u0000-\u001f\u007f]+|\/(?!\/)[^ "<>\\\u0000-\u001f\u007f]*)$/;
const MAX_URL = 2000;
const INT_MAX = 1_000_000_000;

/** A string or a finite number as a string; null for anything else. */
const scalar = (v) => (typeof v === 'string' ? v : typeof v === 'number' && Number.isFinite(v) ? String(v) : null);

/** $s cut to $max characters (code points): { text, cut }. */
function clip(s, max) {
  const a = [...s];
  return a.length > max ? { text: a.slice(0, max).join(''), cut: true } : { text: s, cut: false };
}

/** A name or a label as one line of at most $max characters: controls as spaces, runs of spaces as one, trimmed. */
function labelOf(v, max) {
  const s = scalar(v);
  if (s === null) return '';
  const t = s.slice(0, LIMITS.read).replace(LONE, '').replace(CONTROLS, ' ').replace(/ {2,}/g, ' ').trim();
  return clip(t, max).text.trim();
}

/**
 * A name read (a group's title, a post type's, a taxonomy's or a field's label, a hint), as the
 * screens and the declaration say it: labelOf's, with nothing that turns or hides the words around it
 * and 「」 as 『』 (plainLabel, as a classic theme's sidebar's name and Contact Form 7's rules: D3c).
 * Not the choices' words (values compared with the server's reading of the values).
 */
const nameOf = (v, max) => plainLabel(labelOf(v, max));

/**
 * A value for a text field (one line): controls (tabs and line ends too) as spaces, trimmed, at most
 * $max characters. A longtext's keeps its lines (\r\n and \r as \n) and tabs.
 */
function textValue(s, kind, max, notes) {
  const t = kind === 'longtext'
    ? s.replace(LONE, '').replace(/\r\n?/g, '\n').replace(CONTROLS_BUT_LINES, '').trim()
    : s.replace(LONE, '').replace(CONTROLS, ' ').trim();
  const c = clip(t, max);
  if (c.cut) notes.push({ code: 'cut' });
  return c.text;
}

const number = (n) => n.toLocaleString('en-US');
/** A number as words() takes it for {count}: written as number() does, 1 itself (English's form for one). */
const counted = (n) => (n === 1 ? 1 : number(n));

// ------------------------------------------------------------ HTML as text

const BLOCKS = new Set(['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'ul', 'ol', 'table', 'section', 'article', 'header', 'footer', 'figure', 'hr', 'dl', 'address']);
const LINES = new Set(['br', 'li', 'tr', 'dt', 'dd', 'figcaption', 'caption']);
const NAMED = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', '#39': "'" };

function entities(s) {
  return s.replace(/&(#x[0-9a-fA-F]{1,6}|#[0-9]{1,7}|[a-zA-Z0-9]{2,8});/g, (m, e) => {
    if (e[0] === '#' && e !== '#39') {
      const code = e[1] === 'x' || e[1] === 'X' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10);
      return code > 0 && code <= 0x10ffff && (code < 0xd800 || code > 0xdfff) ? String.fromCodePoint(code) : '';
    }
    return own(NAMED, e) ? NAMED[e] : m;
  });
}

/**
 * The words of HTML (a wysiwyg field's, a post's content), never drawn: tags taken out, a paragraph
 * or a block as an empty line, a <br> or an item as a line end, script and style with what they hold
 * taken out, the common entities read. One pass from the front: every search moves forward or ends
 * the reading (a "<" with no ">" after it is the end of the tags), so long input is read in time
 * that grows with its length.
 */
export function htmlToText(html) {
  const s = typeof html === 'string' ? html : '';
  // The end of a script or a style, its letters in either case (ASCII only: the string is searched as it is).
  const closing = { script: /<\/script/gi, style: /<\/style/gi };
  let out = '';
  let i = 0;
  while (i < s.length) {
    const lt = s.indexOf('<', i);
    if (lt === -1) {
      out += entities(s.slice(i));
      break;
    }
    out += entities(s.slice(i, lt));
    if (s.startsWith('<!--', lt)) {
      const end = s.indexOf('-->', lt + 4);
      if (end === -1) break;
      i = end + 3;
      continue;
    }
    const gt = s.indexOf('>', lt + 1);
    if (gt === -1) {
      out += entities(s.slice(lt));
      break;
    }
    const m = /^<\/?([a-zA-Z][a-zA-Z0-9]*)/.exec(s.slice(lt, Math.min(gt + 1, lt + 40)));
    const name = m === null ? '' : m[1].toLowerCase();
    i = gt + 1;
    if ((name === 'script' || name === 'style') && s[lt + 1] !== '/') {
      const re = closing[name];
      re.lastIndex = i;
      const end = re.exec(s);
      if (end === null) break;
      const close = s.indexOf('>', end.index);
      if (close === -1) break;
      i = close + 1;
      continue;
    }
    if (BLOCKS.has(name)) out += '\n\n';
    else if (LINES.has(name)) out += s[lt + 1] === '/' ? '' : '\n';
    else if (m === null) out += entities(s.slice(lt, gt + 1));
  }
  return out
    .replace(/\r\n?/g, '\n')
    .replace(/[ \t ]+/g, ' ')
    .replace(/ *\n */g, '\n')
    .replace(/\n{3,}/g, '\n\n')
    .trim();
}

// ------------------------------------------------------------ ACF's kinds of field

/**
 * How each of ACF's 36 kinds of field is taken (§3.4; the owner's choices 9 and 10 of §7.1): the
 * "how" a value is read by (convertValue), or drop (not taken, reported), none (holds no value),
 * group (its fields taken as the group's own, named group_field).
 */
export const ACF_KINDS = {
  text: 'text', textarea: 'longtext', number: 'number', range: 'number', email: 'email', url: 'url', password: 'drop',
  image: 'image', file: 'file', wysiwyg: 'html', oembed: 'url', gallery: 'drop',
  select: 'select', checkbox: 'choices', radio: 'select', button_group: 'select', true_false: 'bool',
  link: 'link', post_object: 'post', page_link: 'post', relationship: 'posts', taxonomy: 'terms', user: 'drop',
  google_map: 'map', date_picker: 'date', date_time_picker: 'datetime', time_picker: 'time', color_picker: 'color', icon_picker: 'drop',
  message: 'none', accordion: 'none', tab: 'none', group: 'group', repeater: 'drop', flexible_content: 'drop', clone: 'drop',
};

/** Why a kind is not taken (the report's words of the field of that label). */
const DROPPED = {
  password: (label) => words('acf.dropped.password', { field: label }),
  user: (label) => words('acf.dropped.user', { field: label }),
  gallery: (label) => words('acf.dropped.gallery', { field: label }),
  repeater: (label) => words('acf.dropped.repeater', { field: label }),
  flexible_content: (label) => words('acf.dropped.flexible-content', { field: label }),
  clone: (label) => words('acf.dropped.clone', { field: label }),
  icon_picker: (label) => words('acf.dropped.icon-picker', { field: label }),
};

/** What a kind taken otherwise becomes (the report's words of the field of that label); none when it is as it was. */
const OTHERWISE = {
  html: (label) => words('acf.becomes.rich-text', { field: label }),
  choices: (label) => words('acf.becomes.choices', { field: label }),
  link: (label) => words('acf.becomes.link', { field: label }),
  posts: (label) => words('acf.becomes.posts', { field: label }),
  map: (label) => words('acf.becomes.map', { field: label }),
  date: (label) => words('acf.becomes.date', { field: label }),
  datetime: (label) => words('acf.becomes.datetime', { field: label }),
  time: (label) => words('acf.becomes.time', { field: label }),
  file: (label) => words('acf.becomes.file', { field: label }),
};

/** The value read by each "how" when it is not one value: a list of items. */
const LISTS = new Set(['choices', 'posts', 'terms']);

// ------------------------------------------------------------ reading acf.json

const yes = (v) => v === true || v === 1 || v === '1';

/**
 * A field group's choices (a select's, a checkbox's): [[value, label]], from a list (its index the
 * value) or an object. The labels are the words the data keeps and the screens show: made plain
 * (nameOf; the review of D3c, low-2). The values (WordPress's keys) are what the items hold: as they are.
 */
function readChoices(v) {
  const pairs = [];
  if (Array.isArray(v)) v.slice(0, LIMITS.choices).forEach((label, i) => pairs.push([String(i), nameOf(label, LIMITS.read) || String(i)]));
  else if (isObject(v)) {
    for (const k of Object.keys(v).slice(0, LIMITS.choices)) pairs.push([k, nameOf(v[k], LIMITS.read) || nameOf(k, LIMITS.read)]);
  }
  return pairs;
}

/** The list of a setting that may be a list or one string (a post_object's post_type). */
const names = (v) => (Array.isArray(v) ? v : typeof v === 'string' && v !== '' ? [v] : []).map(scalar).filter((s) => s !== null && s !== '').slice(0, 100);

/**
 * The fields of a list read (sub_fields), within the limits: { key, name, label, type, hint, required,
 * conditional, ...what the kind needs, children (a group's) }. $state counts the fields of the group.
 */
function readFields(list, depth, state) {
  const out = [];
  if (!Array.isArray(list)) return out;
  if (depth > LIMITS.depth) {
    state.deep = true;
    return out;
  }
  for (const f of list) {
    if (state.count >= LIMITS.fields) {
      state.many = true;
      return out;
    }
    state.count++;
    if (!isObject(f)) {
      state.bad++;
      continue;
    }
    const key = scalar(f.key)?.slice(0, 100) ?? '';
    const type = scalar(f.type)?.slice(0, 64) ?? '';
    if (key === '') {
      state.bad++;
      continue;
    }
    const field = {
      key,
      name: scalar(f.name)?.slice(0, 200) ?? '',
      label: nameOf(f.label, LIMITS.read),
      type,
      required: yes(f.required),
      hint: nameOf(htmlToText(scalar(f.instructions)?.slice(0, LIMITS.hint) ?? ''), TYPE_LIMITS.hint),
      conditional: Array.isArray(f.conditional_logic) ? f.conditional_logic.length > 0 : isObject(f.conditional_logic) || yes(f.conditional_logic),
    };
    if (['select', 'checkbox', 'radio', 'button_group'].includes(type)) field.choices = readChoices(f.choices);
    if (type === 'select' || type === 'post_object' || type === 'page_link' || type === 'user') field.multiple = yes(f.multiple);
    if (type === 'radio') field.other = yes(f.other_choice);
    if (type === 'number' || type === 'range') field.step = scalar(f.step) ?? '';
    if (type === 'true_false') {
      field.on = nameOf(f.ui_on_text, TYPE_LIMITS.label);
      field.off = nameOf(f.ui_off_text, TYPE_LIMITS.label);
    }
    if (type === 'post_object' || type === 'page_link' || type === 'relationship') field.postTypes = names(f.post_type);
    // A group's fields are its own (flattened); a repeater's, a flexible content's and a clone's are
    // read only to count them (none is taken).
    if (Object.hasOwn(f, 'sub_fields')) {
      const subs = readFields(f.sub_fields, depth + 1, state);
      if (type === 'group') field.children = subs;
    }
    if (Object.hasOwn(f, 'layouts')) {
      const layouts = Array.isArray(f.layouts) ? f.layouts : isObject(f.layouts) ? Object.values(f.layouts) : [];
      for (const l of layouts.slice(0, LIMITS.fields)) if (isObject(l)) readFields(l.sub_fields, depth + 1, state);
    }
    out.push(field);
  }
  return out;
}

/** A group's location: OR groups of AND rules { param, operator, value }, within the limits; { or, cut }. */
function readLocation(v) {
  const or = [];
  let cut = false;
  if (!Array.isArray(v)) return { or, cut };
  if (v.length > LIMITS.or) cut = true;
  for (const and of v.slice(0, LIMITS.or)) {
    if (!Array.isArray(and)) continue;
    if (and.length > LIMITS.and) cut = true;
    const rules = and.slice(0, LIMITS.and).map((r) => (isObject(r)
      ? { param: scalar(r.param)?.slice(0, 100) ?? '', operator: scalar(r.operator)?.slice(0, 10) ?? '', value: scalar(r.value)?.slice(0, 200) ?? '' }
      : { param: '', operator: '', value: '' }));
    if (rules.length > 0) or.push(rules);
  }
  return { or, cut };
}

/** Names as the screen quotes them, one after another with nothing between in Japanese (「a」「b」). */
const quotedRun = (names) => names.map((name) => words('acf.names.quoted', { text: quotable(name) })).join(words('acf.names.run-separator'));

/** A report's line: { code, level ('warn': the person should look; 'info'), text, ...where }. */
const tell = (code, level, text, where = {}) => ({ code, level, text, ...where });

/**
 * The field groups of acf.json, read: { groups: [{ key, title, order, index, active, fields,
 * location }] in ACF's order (menu_order, then as written), report }. Groups past the limits are
 * reported by their titles and number; a group too large or too deep is reported and not read.
 */
export function readGroups(acf) {
  const report = [];
  const list = isObject(acf) && Array.isArray(acf.groups) ? acf.groups : [];
  const groups = [];
  list.slice(0, LIMITS.groups).forEach((g, index) => {
    if (!isObject(g)) {
      report.push(tell('acf-unread', 'warn', words('acf.group.bad-form', { number: index + 1 })));
      return;
    }
    // (A group's title is only said, never kept in the site: quotable.)
    const title = quotable(nameOf(g.title, 200) || nameOf(g.key, 100)) || words('acf.group.numbered', { number: index + 1 });
    const state = { count: 0, bad: 0, many: false, deep: false };
    const fields = readFields(g.fields, 1, state);
    if (state.many || state.deep) {
      report.push(tell('acf-unread', 'warn', state.many ? words('acf.group.too-many-fields', { group: title, max: number(LIMITS.fields) }) : words('acf.group.too-deep', { group: title }), { group: title }));
      return;
    }
    if (state.bad > 0) report.push(tell('acf-unread', 'warn', words('acf.group.bad-fields', { group: title, count: state.bad }), { group: title }));
    const location = readLocation(g.location);
    if (location.cut) report.push(tell('acf-location', 'warn', words('acf.group.many-rules', { group: title, max: LIMITS.or, each: LIMITS.and }), { group: title }));
    const order = Number.isInteger(g.menu_order) ? g.menu_order : Number.isInteger(Number(scalar(g.menu_order))) ? Number(g.menu_order) : 0;
    groups.push({ key: scalar(g.key)?.slice(0, 100) ?? '', title, order, index, active: g.active !== false && g.active !== 0 && g.active !== '0', fields, location: location.or });
  });
  if (list.length > LIMITS.groups) {
    const rest = list.slice(LIMITS.groups);
    const titles = rest.slice(0, 10).map((g) => nameOf(g?.title, 40)).filter((t) => t !== '');
    report.push(tell('acf-unread', 'warn', rest.length > titles.length
      ? words('acf.group.too-many-more', { max: LIMITS.groups, count: counted(rest.length), names: quotedRun(titles) })
      : words('acf.group.too-many', { max: LIMITS.groups, count: counted(rest.length), names: quotedRun(titles) })));
  }
  groups.sort((a, b) => a.order - b.order || a.index - b.index);
  return { groups, report };
}

// ------------------------------------------------------------ where a group goes (§3.2)

/** The things a group may be put on other than posts, pages and post types: not taken (the words of where). */
const ELSEWHERE = {
  taxonomy: words('acf.where.taxonomy'), user_form: words('acf.where.user'), user_role: words('acf.where.user'), attachment: words('acf.where.media'), comment: words('acf.where.comment'),
  widget: words('acf.where.widget'), nav_menu: words('acf.where.menu'), nav_menu_item: words('acf.where.menu-item'), block: words('acf.where.block'), options_page: words('acf.where.options-page'),
};
/** Rules that put a group on posts or on pages without naming the post type. */
const ON_POSTS = ['post_category', 'post_format', 'post_taxonomy', 'post_template'];
const ON_PAGES = ['page_template', 'page_type', 'page_parent', 'page'];
/** Rules that narrow where a group is shown but not where its values are. */
const NARROWING = ['post_status', 'current_user', 'current_user_role'];

/**
 * The post types taken elsewhere or not taken (not candidates, §9.3): by WpImport (the posts, the pages,
 * the media, the menus, the reusable blocks, the forms of Contact Form 7), WordPress's own data (as
 * WpImport::THEME) and ACF's own settings.
 */
const HANDLED = {
  post: (type, n) => words('acf.type.as-posts', { type, count: n }),
  page: (type, n) => words('acf.type.as-pages', { type, count: n }),
  attachment: (type, n) => words('acf.type.as-media', { type, count: n }),
  nav_menu_item: (type, n) => words('acf.type.as-menus', { type, count: n }),
  wp_block: (type, n) => words('acf.type.as-blocks', { type, count: n }),
  wpcf7_contact_form: (type, n) => words('acf.type.as-forms', { type, count: n }),
};
const OF_WORDPRESS = (type, n) => words('acf.type.of-wordpress', { type, count: n });
const OF_ACF = (type, n) => words('acf.type.of-acf', { type, count: n });
export const WORDPRESS_TYPES = ['wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'revision'];
export const ACF_TYPES = ['acf-field-group', 'acf-field', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page'];

/** Why a post type is not a candidate (the report's words of the type and its number of items), or null when it is one. */
function notCandidate(type) {
  if (own(HANDLED, type)) return HANDLED[type];
  if (WORDPRESS_TYPES.includes(type)) return OF_WORDPRESS;
  if (ACF_TYPES.includes(type)) return OF_ACF;
  return null;
}

/**
 * Where one AND group of rules puts a group: { to } (a post type, "post" or "page"), { elsewhere }
 * (the words of where), or { none } with the rules not understood ({ unknown } of a "to" too).
 */
function whereOf(rules, posts) {
  let type = null;
  const not = new Set();
  let onPosts = false;
  let onPages = false;
  let elsewhere = null;
  const unknown = [];
  for (const r of rules) {
    if (r.operator !== '==' && r.operator !== '!=') {
      unknown.push(r.param || '?');
      continue;
    }
    if (r.param === 'post_type') {
      if (r.operator === '!=') not.add(r.value);
      else if (type !== null && type !== r.value) return { none: true };
      else type = r.value;
      continue;
    }
    // A "not" on anything but the post type does not say where the values are.
    if (r.operator === '!=') continue;
    if (own(ELSEWHERE, r.param)) elsewhere ??= ELSEWHERE[r.param];
    else if (ON_POSTS.includes(r.param)) onPosts = true;
    else if (ON_PAGES.includes(r.param)) onPages = true;
    else if (r.param === 'post') {
      const t = own(posts, r.value) && typeof posts[r.value] === 'string' ? posts[r.value] : null;
      if (t === null) unknown.push('post');
      else if (type !== null && type !== t) return { none: true };
      else type = t;
    } else if (!NARROWING.includes(r.param)) unknown.push(r.param || '?');
  }
  if (elsewhere !== null) return { elsewhere };
  if (type !== null) {
    if (not.has(type) || type === 'all' || type === '') return { none: true, unknown };
    if (type === 'attachment') return { elsewhere: ELSEWHERE.attachment };
    const why = type === 'post' || type === 'page' ? null : notCandidate(type);
    if (why !== null) return { elsewhere: words('acf.where.post-type', { type }) };
    return { to: type, unknown };
  }
  if (onPosts !== onPages) return { to: onPosts ? 'post' : 'page', unknown };
  return { none: true, unknown };
}

/**
 * Where a group goes: { to: [post types, "post", "page"], report }. Each OR group is read alone (the
 * same fields go to each place it names); one not understood is reported, and so are rules read but
 * not kept (a rule of a kind not known, a rule naming one post).
 */
export function destinationsOf(group, posts = {}) {
  const to = [];
  const report = [];
  const at = { group: group.title };
  const elsewhere = new Set();
  let none = false;
  const unknown = new Set();
  for (const rules of group.location) {
    const w = whereOf(rules, posts);
    if (w.elsewhere !== undefined) elsewhere.add(w.elsewhere);
    else if (w.none) none = true;
    else if (!to.includes(w.to)) to.push(w.to);
    for (const u of w.unknown ?? []) unknown.add(u);
  }
  if (group.location.length === 0) none = true;
  for (const e of elsewhere) report.push(tell('acf-elsewhere', 'info', words('acf.group.elsewhere', { group: group.title, where: e }), at));
  if (none) {
    report.push(tell('acf-location', 'warn', to.length > 0 || elsewhere.size > 0
      ? words('acf.group.some-rules', { group: group.title })
      : words('acf.group.no-rules', { group: group.title }), at));
  }
  if (unknown.size > 0) report.push(tell('acf-location', 'info', words('acf.group.unknown-rules', { group: group.title, rules: quotedRun([...unknown].slice(0, 5)) }), at));
  return { to, report };
}

// ------------------------------------------------------------ the server's summary of the WXR files

/**
 * Whether the server could make a list's page at a list's path, read as ImportData::listPath reads it
 * (wp-plugin-data.md §10.1, the review of #207): 1 to 4 segments, each decoded (UTF-8, ASCII), in lower
 * case, "_" as "-", "-" trimmed, of [a-z0-9-] starting with a letter or a digit. The server reads it
 * again, with the places kept for others (Site::validPath) and the pages there.
 */
export function listPathOk(path) {
  if (typeof path !== 'string' || !path.startsWith('/') || path.length > 300) return false;
  const segments = path.split('/').filter((s) => s !== '');
  if (segments.length === 0 || segments.length > 4) return false;
  return segments.every((s) => {
    let d;
    try {
      d = decodeURIComponent(s);
    } catch {
      return false;
    }
    return /^[\x21-\x7e]*$/.test(d) && /^[a-z0-9][a-z0-9-]{0,63}$/.test(d.toLowerCase().replaceAll('_', '-').replace(/^-+|-+$/g, ''));
  });
}

/**
 * The summary of a post type in the WXR files, read (§9.5): { type, count, label, bodies, images,
 * metaKeys, taxonomies: [{ taxonomy, terms, most }], stats: Map(field key → { longest, notInt }),
 * archive }. Counts not given are null (not known). archive: its list's path ("/product/"), false when
 * it is known to have none (the export's registered post types, wp-plugin-data.md §10.1), else null. A
 * path of these characters is kept as it is, so that planOf can say it: planOf reads it decoded
 * (listPathOk) before anything is sent.
 */
function readSummary(s) {
  if (!isObject(s)) return null;
  const type = scalar(s.type);
  if (type === null || type === '' || type.length > 200) return null;
  const count = (v) => (Number.isInteger(v) && v >= 0 ? v : null);
  const stats = new Map();
  if (isObject(s.fields)) {
    for (const k of Object.keys(s.fields).slice(0, LIMITS.stats)) {
      const f = s.fields[k];
      if (isObject(f)) stats.set(k, { longest: count(f.longest) ?? 0, notInt: count(f.notInt) ?? 0 });
    }
  }
  const taxonomies = (Array.isArray(s.taxonomies) ? s.taxonomies : []).slice(0, LIMITS.taxonomies).flatMap((t) => {
    const taxonomy = isObject(t) ? scalar(t.taxonomy) : null;
    if (taxonomy === null || taxonomy === '' || taxonomy.length > 200) return [];
    const terms = (Array.isArray(t.terms) ? t.terms : []).slice(0, LIMITS.terms).map(scalar).filter((x) => x !== null);
    return [{ taxonomy, label: nameOf(t.label, TYPE_LIMITS.label), terms, most: count(t.most) ?? 0, more: Array.isArray(t.terms) && t.terms.length > LIMITS.terms }];
  });
  return {
    type,
    count: count(s.count) ?? 0,
    label: nameOf(s.label, TYPE_LIMITS.label),
    bodies: count(s.bodies),
    images: count(s.images),
    metaKeys: (Array.isArray(s.metaKeys) ? s.metaKeys : []).slice(0, LIMITS.metaKeys).map(scalar).filter((x) => x !== null).map((x) => x.slice(0, 200)),
    // Its meta keys not all known (the server's caps said, or more than read here: wp-plugin-data.md §10.6).
    metaKeysCut: s.metaKeysCut === true || (Array.isArray(s.metaKeys) && s.metaKeys.length > LIMITS.metaKeys),
    taxonomies,
    stats,
    archive: s.archive === false ? false : typeof s.archive === 'string' && /^\/[a-z0-9/_%.-]{0,200}$/i.test(s.archive) ? s.archive : null,
  };
}

/**
 * The summaries of several WXR files (each file's from the server) as one: by post type, in the order
 * first seen; counts added, meta keys and terms joined, the longest value the longest of all. In the
 * form the server gives them (a field's figures by its key in "fields"; "metaKeysCut" only when true).
 */
export const mergeSummaries = (lists) => mergeRead(lists).map(({ stats, metaKeysCut, ...s }) => ({ ...s, ...(metaKeysCut ? { metaKeysCut: true } : {}), fields: Object.fromEntries(stats) }));

/** mergeSummaries' list as read here (the figures of the fields in a Map, "stats"). */
function mergeRead(lists) {
  const by = new Map();
  for (const list of Array.isArray(lists) ? lists : []) {
    for (const raw of (Array.isArray(list) ? list : []).slice(0, LIMITS.summaries)) {
      const s = readSummary(raw);
      if (s === null) continue;
      const was = by.get(s.type);
      if (was === undefined) {
        if (by.size < LIMITS.summaries) by.set(s.type, s);
        continue;
      }
      const add = (a, b) => (a === null && b === null ? null : (a ?? 0) + (b ?? 0));
      was.count += s.count;
      was.bodies = add(was.bodies, s.bodies);
      was.images = add(was.images, s.images);
      was.label ||= s.label;
      was.archive ??= s.archive;
      was.metaKeysCut ||= s.metaKeysCut;
      for (const k of s.metaKeys) {
        if (was.metaKeys.includes(k)) continue;
        if (was.metaKeys.length < LIMITS.metaKeys) was.metaKeys.push(k);
        else was.metaKeysCut = true;
      }
      for (const t of s.taxonomies) {
        const w = was.taxonomies.find((x) => x.taxonomy === t.taxonomy);
        if (w === undefined) {
          if (was.taxonomies.length < LIMITS.taxonomies) was.taxonomies.push(t);
          continue;
        }
        for (const term of t.terms) if (!w.terms.includes(term) && w.terms.length < LIMITS.terms) w.terms.push(term);
        w.most = Math.max(w.most, t.most);
        w.more ||= t.more;
      }
      for (const [k, v] of s.stats) {
        const w = was.stats.get(k);
        if (w === undefined) was.stats.set(k, v);
        else was.stats.set(k, { longest: Math.max(w.longest, v.longest), notInt: w.notInt + v.notInt });
      }
    }
  }
  return [...by.values()];
}

/** ACF's own post types and taxonomies (acf.json's postTypes, taxonomies; ACF 6.1): their labels and the list's address. */
function readMade(acf) {
  const types = new Map();
  const taxes = new Map();
  for (const p of (isObject(acf) && Array.isArray(acf.postTypes) ? acf.postTypes : []).slice(0, LIMITS.postTypes)) {
    const slug = isObject(p) ? scalar(p.post_type) : null;
    if (slug === null || slug === '' || types.has(slug)) continue;
    const labels = isObject(p.labels) ? p.labels : {};
    const label = nameOf(labels.name, TYPE_LIMITS.label) || nameOf(p.title, TYPE_LIMITS.label) || nameOf(labels.singular_name, TYPE_LIMITS.label);
    let archive = null;
    if (yes(p.has_archive)) {
      const named = scalar(p.has_archive_slug) ?? '';
      const path = /^[a-z0-9][a-z0-9_-]{0,63}$/.test(named) ? named : slug;
      archive = /^[a-z0-9][a-z0-9_-]{0,63}$/.test(path) ? `/${path}/` : null;
    }
    types.set(slug, { label, archive, archiveKnown: true });
  }
  for (const t of (isObject(acf) && Array.isArray(acf.taxonomies) ? acf.taxonomies : []).slice(0, LIMITS.postTypes)) {
    const slug = isObject(t) ? scalar(t.taxonomy) : null;
    if (slug === null || slug === '' || taxes.has(slug)) continue;
    const labels = isObject(t.labels) ? t.labels : {};
    taxes.set(slug, nameOf(labels.name, TYPE_LIMITS.label) || nameOf(t.title, TYPE_LIMITS.label));
  }
  return { types, taxes };
}

// ------------------------------------------------------------ people's details (the owner's choice 7)

/** Words of a post type's name that say it holds people's details (an order, a member, an inquiry). */
const PERSONAL_NAMES = [
  'order', 'member', 'membership', 'customer', 'client', 'subscriber', 'subscription', 'payment', 'invoice', 'booking',
  'reservation', 'applicant', 'application', 'inquiry', 'enquiry', 'contact', 'lead', 'feedback', 'donation', 'donor',
  'user', 'account', 'patient', 'flamingo', 'inbound', 'outbound',
];
/** Words of a field's name or label (or a meta key) that say it holds an e-mail address, a phone number or an address. */
const PERSONAL_FIELDS = {
  email: ['email', 'mail', 'e_mail', 'emails'],
  tel: ['tel', 'phone', 'telephone', 'fax', 'mobile', 'cellphone'],
  address: ['address', 'addr', 'zip', 'zipcode', 'postcode', 'postal', 'street'],
};
const PERSONAL_WORDS = { email: words('acf.personal.email'), tel: words('acf.personal.tel'), address: words('acf.personal.address') };

/** The words of a name (Latin letters and digits, by _ - and spaces), lower case. */
const tokens = (s) => s.normalize('NFKC').toLowerCase().split(/[^a-z0-9]+/).filter((t) => t !== '');
/** The word of $list a word is, or is with -s, -es, -ies; null when none. */
const wordIn = (t, list) => [t, t.replace(/ies$/, 'y'), t.replace(/es$/, ''), t.replace(/s$/, '')].find((w) => list.includes(w)) ?? null;
const isWord = (t, list) => wordIn(t, list) !== null;

/** The word of PERSONAL_NAMES a post type's slug or label has, or null. */
function personalName(slug, label) {
  for (const t of [...tokens(slug), ...tokens(label)]) {
    const w = wordIn(t, PERSONAL_NAMES);
    if (w !== null) return w;
  }
  const ja = label.normalize('NFKC');
  return PERSONAL_NAMES_JA.find((w) => ja.includes(w)) ?? null;
}

/** What of PERSONAL_FIELDS a name or label says (email, tel, address), or null. */
function personalField(name, label = '', acfType = '') {
  if (acfType === 'email') return 'email';
  if (acfType === 'google_map') return 'address';
  for (const t of [...tokens(name), ...tokens(label)]) {
    for (const [what, list] of Object.entries(PERSONAL_FIELDS)) if (isWord(t, list)) return what;
  }
  const ja = `${name} ${label}`.normalize('NFKC').toUpperCase();
  for (const [what, list] of Object.entries(PERSONAL_FIELDS_JA)) if (list.some((w) => ja.includes(w.toUpperCase()))) return what;
  return null;
}

/** A group's fields and their fields (a group's, a repeater's are not kept), in order: [{ field, path, labels }]. */
function flatten(fields, path = [], labels = []) {
  const out = [];
  for (const f of fields) {
    out.push({ field: f, path: [...path, f.name], labels: [...labels, f.label || f.name] });
    if (f.children !== undefined) out.push(...flatten(f.children, [...path, f.name], [...labels, f.label || f.name]));
  }
  return out;
}

/**
 * The marks of a candidate that looks like holding people's details: [{ code: 'personal-name', word }
 * | { code: 'personal-field', kinds: ['email' | 'tel' | 'address'], fields: [names, at most 5] }]; or,
 * with none of those and its meta keys not all known ($keysCut: the summary's metaKeysCut), [{ code:
 * 'personal-unchecked' }]: what was not read may hold them (wp-plugin-data.md §10.6).
 */
export function personalMarks(slug, label, fields, metaKeys, keysCut = false) {
  const marks = [];
  const word = personalName(slug, label);
  if (word !== null) marks.push({ code: 'personal-name', word });
  const kinds = new Set();
  const named = [];
  for (const { field } of fields) {
    const what = personalField(field.name, field.label, field.type);
    if (what !== null) {
      kinds.add(what);
      if (named.length < 5 && !named.includes(field.name || field.label)) named.push(field.name || field.label);
    }
  }
  for (const k of metaKeys) {
    const bare = k.replace(/^_+/, '');
    const what = personalField(bare);
    if (what !== null) {
      kinds.add(what);
      // A field's value and its "_name" (ACF's field key) are one: said once, by the field's name.
      if (named.length < 5 && !named.includes(k) && !named.includes(bare)) named.push(k);
    }
  }
  if (kinds.size > 0) marks.push({ code: 'personal-field', kinds: ['email', 'tel', 'address'].filter((k) => kinds.has(k)), fields: named });
  if (marks.length === 0 && keysCut === true) marks.push({ code: 'personal-unchecked' });
  return marks;
}

/** A mark in words (the candidate's list and the report). */
export function markWords(mark, name) {
  const label = quotable(name);
  if (mark.code === 'personal-name') return words('acf.personal.by-label', { label });
  if (mark.code === 'personal-unchecked') return words('acf.personal.unchecked', { label });
  const kinds = mark.kinds.map((k) => PERSONAL_WORDS[k]).join(words('acf.names.separator'));
  return words('acf.personal.by-field', { label, kinds, fields: mark.fields.join(words('common.list.separator')) });
}

// ------------------------------------------------------------ fields as specs (§3.4)

/**
 * A field read as a spec, the field of the declaration it makes and how its values are read:
 * { key, meta, label, hint?, required?, kind, how, max?, values?, map?, on?, off?, to?, target?,
 * alternatives?, from: 'acf' } or null (not taken: dropped or holding no value), with the report's
 * lines. $at: { mode: 'type' | 'table', own (the post type), ids (post type → the data type's id of
 * those made or kept), stats (field key → { longest, notInt }) }.
 */
function specOf(item, at, said, report) {
  const { field: f, path, labels } = item;
  const how0 = own(ACF_KINDS, f.type) ? ACF_KINDS[f.type] : 'unknown';
  const label = nameOf(labels.join('\uff1a'), TYPE_LIMITS.label) || nameOf(f.name, TYPE_LIMITS.label) || NO_FIELD_LABEL;
  const quoted = quotable(label);
  const where = { group: at.group, field: label, key: f.key };
  const once = (code, level, text) => {
    if (said.has(`${code}|${f.key}`)) return;
    said.add(`${code}|${f.key}`);
    report.push(tell(code, level, text, where));
  };
  if (how0 === 'none' || how0 === 'group') return null;
  if (how0 === 'drop') {
    once('acf-dropped', f.type === 'password' || f.type === 'user' ? 'info' : 'warn', DROPPED[f.type](quoted));
    return null;
  }
  if (how0 === 'unknown') {
    const kind = nameOf(f.type, 64) || words('acf.kind.unknown');
    once('acf-dropped', 'warn', words('acf.dropped.unknown', { field: quoted, kind }));
    return null;
  }
  if (f.conditional) once('acf-condition', 'info', words('acf.note.condition', { field: quoted }));
  let how = how0;
  if (how === 'select' && (f.multiple || f.type === 'checkbox')) how = 'choices';
  if (how === 'select' && f.other) how = 'other';
  if (how === 'post' && f.multiple) how = 'posts';
  const spec = { from: 'acf', key: f.key, meta: path.join('_'), label, how, kind: 'text', max: 500 };
  if (f.hint !== '') spec.hint = f.hint;
  if (f.required) spec.required = true;
  const stats = at.stats?.get(f.key);
  const table = at.mode === 'table';
  // In a table every value is words: only what is lost of a wysiwyg's is said there.
  if (OTHERWISE[how] !== undefined && (!table || how === 'html')) once('acf-kind', 'info', OTHERWISE[how](quoted));
  switch (how) {
    case 'text':
    case 'color':
    case 'email':
    case 'other':
      if (how === 'email') once('acf-email', 'warn', words('acf.note.email', { field: quoted }));
      if (stats !== undefined && stats.longest > 500 && !table) {
        Object.assign(spec, { kind: 'longtext', max: TYPE_LIMITS.max.longtext });
        once('acf-kind', 'info', words('acf.note.long-text', { field: quoted }));
      } else if (stats !== undefined && !table) spec.max = Math.min(500, Math.max(200, stats.longest));
      if (!table) spec.alternatives = ['text', 'longtext'];
      if (how === 'other') spec.map = f.choices;
      break;
    case 'longtext':
    case 'html':
      Object.assign(spec, { kind: 'longtext', max: TYPE_LIMITS.max.longtext });
      if (stats !== undefined && stats.longest > TYPE_LIMITS.max.longtext) once('acf-cut', 'warn', words('acf.note.cut', { field: quoted, max: number(TYPE_LIMITS.max.longtext) }));
      break;
    case 'number': {
      // Whole numbers when ACF's step is one (or not set) and every value read is one (§3.4).
      const step = f.step.trim();
      const whole = step === '' || /^[1-9][0-9]{0,8}$/.test(step);
      if (table) break;
      if (whole) spec.alternatives = ['int', 'text'];
      if (whole && stats !== undefined && stats.notInt === 0) {
        spec.kind = 'int';
        delete spec.max;
      } else {
        spec.max = 200;
        if (!whole || (stats !== undefined && stats.notInt > 0)) once('acf-kind', 'info', words('acf.note.decimals', { field: quoted }));
      }
      break;
    }
    case 'url':
    case 'link':
    case 'file':
      if (!table) {
        spec.kind = 'url';
        delete spec.max;
      }
      break;
    case 'image':
      spec.kind = 'image';
      delete spec.max;
      once('acf-image', 'info', words('acf.note.image', { field: quoted }));
      break;
    case 'select': {
      spec.map = f.choices;
      // A choice when ACF's labels can be WGE's values (1〜50, each a line of at most 40 characters).
      const values = [...new Set(f.choices.map(([, l]) => l))];
      const fits = values.length > 0 && values.length <= TYPE_LIMITS.values && values.every((v) => v !== '' && [...v].length <= TYPE_LIMITS.label);
      if (table) break;
      if (fits) {
        Object.assign(spec, { kind: 'choice', values, alternatives: ['choice', 'text'] });
        delete spec.max;
      } else once('acf-kind', 'info', words('acf.note.many-choices', { field: quoted, max: TYPE_LIMITS.values, length: TYPE_LIMITS.label }));
      break;
    }
    case 'choices':
      spec.map = f.choices;
      break;
    case 'bool': {
      const pair = f.on !== '' && f.off !== '' && f.on !== f.off ? [f.on, f.off] : [...YES_NO];
      Object.assign(spec, { on: pair[0], off: pair[1] });
      if (!table) {
        Object.assign(spec, { kind: 'choice', values: pair });
        delete spec.max;
      }
      break;
    }
    case 'post': {
      // A ref when it may point to one post type only, one of those made (not its own: data.md §9.1).
      const target = f.postTypes.length === 1 ? f.postTypes[0] : null;
      if (!table && target !== null && target !== at.own && at.ids.has(target)) {
        Object.assign(spec, { kind: 'ref', to: at.ids.get(target), target, alternatives: ['ref', 'text'] });
        delete spec.max;
      } else if (!table) once('acf-kind', 'info', words('acf.note.reference', { field: quoted }));
      break;
    }
    default:
      break;
  }
  if (table && !['longtext', 'html', 'image'].includes(how)) Object.assign(spec, { kind: 'text', max: 500 });
  return spec;
}

/** Field $spec as another of its alternatives (the screen's choice): what only the old kind had goes. */
function withKind(spec, kind) {
  if (!Array.isArray(spec.alternatives) || !spec.alternatives.includes(kind) || spec.kind === kind) return spec;
  const s = { ...spec, kind };
  if (kind === 'text') s.max = spec.how === 'number' ? 200 : 500;
  else if (kind === 'longtext') s.max = TYPE_LIMITS.max.longtext;
  else delete s.max;
  return s;
}

/** A spec's field in the declaration (data.md §2). */
function declField(s) {
  const f = { name: s.name, label: s.label, type: s.kind };
  if (s.required === true) f.required = true;
  if (typeof s.hint === 'string' && s.hint !== '') f.hint = s.hint;
  if (s.kind === 'text' || s.kind === 'longtext') f.max = s.max;
  if (s.kind === 'choice') f.values = [...s.values];
  if (s.kind === 'ref') f.to = s.to;
  return f;
}

/** The key the screen names a field by (its choices): an ACF field's key, "body", "image", "tax:<taxonomy>". */
export const choiceKey = (spec) => (spec.from === 'acf' ? spec.key : spec.from === 'tax' ? `tax:${spec.taxonomy}` : spec.from);

/** Whether a data type kept (already declared) takes what $fields would make: the same names, kinds, values within its own. */
function takes(type, fields) {
  if (!isObject(type) || !Array.isArray(type.fields)) return false;
  return fields.every((s) => {
    const f = type.fields.find((x) => isObject(x) && x.name === s.name);
    if (f === undefined || f.type !== s.kind) return false;
    if (s.kind === 'choice') return Array.isArray(f.values) && s.values.every((v) => f.values.includes(v));
    if (s.kind === 'text' || s.kind === 'longtext') return (Number.isInteger(f.max) ? f.max : TYPE_LIMITS.maxDefault[s.kind]) >= s.max;
    if (s.kind === 'ref') return f.to === s.to;
    return true;
  });
}

// ------------------------------------------------------------ the plan

const ownChoice = (o, k) => (own(o, k) ? o[k] : undefined);

/**
 * What to make of ACF's groups and the post types of the WXR files: { candidates, types, posts, report }.
 *
 * - candidates: every post type of the summaries (the owner's choice 7) but those not taken (§9.3):
 *   [{ type, label, count, acf (a group goes to it, or ACF made it), groups (their titles), marks,
 *   selected }]. One with a mark is not selected at first.
 * - types: for those selected, [{ cpt, id, label, count, use, kept (an id already declared, whose
 *   type takes these fields), archive: { path, known }, fields: [spec + { name, use }], declaration }].
 *   At most 20 types with those declared (TYPE_LIMITS.types), 30 fields each (the first 30 used).
 * - posts: { post, page }: { groups, fields: [spec + { use }] } (§3.6: a table at the end of each draft).
 * - report: [{ code, level, text, ...where }].
 *
 * $summaries: the server's summary of the WXR files (mergeSummaries' form, §9.5). $opts: { existing
 * (types.json read, or null), plugins (the plugins' types' ids), posts ({ id: post type }: for a
 * location naming one post), choices: { types: { [post type]: bool }, fields: { [post type]: { [key]:
 * bool } }, kinds: { [post type]: { [key]: kind } }, table: { post|page: { [key]: bool } } } }: what the
 * screen chose; anything else is as at first. The keys of fields and kinds are choiceKey's.
 */
export function planOf(acf, summaries = [], opts = {}) {
  const read = readGroups(acf);
  const report = [...read.report];
  const choices = isObject(opts.choices) ? opts.choices : {};
  const existing = isObject(opts.existing) && Array.isArray(opts.existing.types) ? opts.existing.types.filter(isObject) : [];
  const plugins = Array.isArray(opts.plugins) ? opts.plugins.filter((p) => typeof p === 'string') : [];
  const made = readMade(acf);

  // Where each group goes.
  const byDest = new Map();
  for (const g of read.groups) {
    if (!g.active) {
      report.push(tell('acf-inactive', 'info', words('acf.group.inactive', { group: g.title }), { group: g.title }));
      continue;
    }
    const w = destinationsOf(g, isObject(opts.posts) ? opts.posts : {});
    report.push(...w.report);
    for (const d of w.to) {
      if (!byDest.has(d)) byDest.set(d, []);
      byDest.get(d).push(g);
    }
  }

  // The candidates (§9.3).
  const sums = mergeRead([summaries]);
  const candidates = [];
  for (const s of sums) {
    const why = notCandidate(s.type);
    if (why !== null) {
      report.push(tell('acf-not-candidate', 'info', why(s.type, counted(s.count)), { type: s.type }));
      continue;
    }
    const groups = byDest.get(s.type) ?? [];
    const label = s.label || made.types.get(s.type)?.label || nameOf(s.type, TYPE_LIMITS.label) || NO_TYPE_LABEL;
    const fields = groups.flatMap((g) => flatten(g.fields));
    const marks = personalMarks(s.type, label, fields, s.metaKeys, s.metaKeysCut);
    const chosen = ownChoice(choices.types, s.type);
    candidates.push({
      type: s.type, label, count: s.count, acf: groups.length > 0 || made.types.has(s.type), groups: groups.map((g) => g.title), marks,
      selected: typeof chosen === 'boolean' ? chosen : marks.length === 0, summary: s,
    });
    for (const m of marks) report.push(tell(`acf-${m.code}`, 'warn', markWords(m, label), { type: s.type }));
  }
  for (const [dest, gs] of byDest) {
    if (dest === 'post' || dest === 'page' || sums.some((s) => s.type === dest)) continue;
    for (const g of gs) report.push(tell('acf-no-items', 'info', words('acf.group.no-items', { group: g.title, type: dest }), { group: g.title, type: dest }));
  }

  // The types: ids first (a ref names the id of the type it points to), then the fields.
  const chosenOnes = candidates.filter((c) => c.selected);
  const existingIds = existing.map((t) => t.id);
  // Every field the screen chose, here (the choices' limit not applied): a type kept takes them all.
  const fieldsOf = (c, ids) => typeFields(c, byDest.get(c.type) ?? [], made, ids, choices, new Set(), [], null);
  const tentative = new Map();
  for (const c of chosenOnes) tentative.set(c.type, idFromName(c.type, 'type') ?? idFromName(c.label, 'type') ?? 'type');
  // A type already declared under the id (or one uniqueId would have made of it: product2, …) is
  // kept when it takes the fields, so importing again adds no type; else the type gets a new id.
  const ids = new Map();
  const kept = new Set();
  const taken = [...existingIds, ...plugins];
  const sameIds = (base) => [base, ...Array.from({ length: 98 }, (_, k) => `${base.slice(0, 16 - String(k + 2).length)}${k + 2}`)];
  for (const c of chosenOnes) {
    const base = tentative.get(c.type);
    const fields = fieldsOf(c, tentative).filter((f) => f.use);
    const same = sameIds(base).find((id) => !plugins.includes(id) && !kept.has(id) && takes(existing.find((t) => t.id === id), fields));
    if (same !== undefined) {
      ids.set(c.type, same);
      kept.add(same);
      continue;
    }
    const id = uniqueId(base, [...taken, ...ids.values()], 16);
    ids.set(c.type, id);
  }
  let room = TYPE_LIMITS.types - existing.length;
  const types = [];
  for (const c of chosenOnes) {
    const id = ids.get(c.type);
    const isKept = kept.has(id);
    const use = isKept || room > 0;
    if (!isKept && use) room--;
    if (!use) {
      ids.delete(c.type);
      report.push(tell('acf-types-limit', 'warn', words('acf.type.limit', { max: TYPE_LIMITS.types, label: quotable(c.label) }), { type: c.type }));
    }
    types.push({ c, id, use, kept: isKept });
  }
  const said = new Set();
  // The choices' pairs sent, in the order the server counts them (LIMITS.maps).
  const budget = { maps: 0, full: false };
  const out = types.map(({ c, id, use, kept: isKept }) => {
    const fields = use ? typeFields(c, byDest.get(c.type) ?? [], made, ids, choices, said, report, budget) : [];
    const base = tentative.get(c.type);
    if (use && isKept) report.push(tell('acf-kept', 'info', words('acf.type.kept', { label: quotable(c.label), id }), { type: c.type }));
    else if (use && id !== base) report.push(tell('acf-same-id', 'warn', words('acf.type.same-id', { id: base, label: quotable(c.label), newId: id }), { type: c.type }));
    const used = fields.filter((f) => f.use);
    const image = used.find((f) => f.kind === 'image');
    const declaration = { id, label: c.label, title: 'title', fields: used.map(declField), ...(image !== undefined ? { card: { image: image.name } } : {}) };
    const m = made.types.get(c.type);
    // The list's address: as the export's registered post type says it (none when it has none), else as
    // ACF's own post type says it, else guessed (wp-plugin-data.md §10.1). One the server could not make
    // a page of is not sent: said here, with the address (the review of #207; the server checks again).
    let archive = c.summary.archive === false ? null : c.summary.archive !== null ? { path: c.summary.archive, known: true } : m?.archiveKnown ? (m.archive !== null ? { path: m.archive, known: true } : null) : { path: `/${c.type}/`, known: false };
    if (archive !== null && !listPathOk(archive.path)) {
      report.push(tell('acf-list-address', 'info', words('acf.type.list-address', { label: quotable(c.label), address: nameOf(archive.path, 300) }), { type: c.type }));
      archive = null;
    }
    return { cpt: c.type, id, label: c.label, count: c.count, use, kept: isKept, archive, fields, declaration };
  });

  // The posts' and the pages' tables (§3.6).
  const posts = {};
  for (const dest of ['post', 'page']) {
    const groups = byDest.get(dest) ?? [];
    const fields = [];
    for (const g of groups) {
      for (const item of flatten(g.fields)) {
        const spec = specOf(item, { mode: 'table', group: g.title, own: dest, ids: new Map(), stats: sums.find((s) => s.type === dest)?.stats }, said, report);
        if (spec === null || fields.some((f) => f.key === spec.key)) continue;
        // At first, not the e-mail addresses, the addresses and the files (§3.6); never the pictures (they are listed).
        const chosen = ownChoice(ownChoice(choices.table, dest), spec.key);
        const first = !['email', 'url', 'link', 'file', 'image'].includes(spec.how);
        const use = spec.how !== 'image' && (typeof chosen === 'boolean' ? chosen : first);
        fields.push({ ...spec, use: use && takeMaps(budget, spec, report, { group: g.title }) });
      }
      report.push(tell('acf-table', 'info', dest === 'post'
        ? words('acf.group.post-table', { group: g.title })
        : words('acf.group.page-table', { group: g.title }), { group: g.title }));
    }
    posts[dest] = { groups: groups.map((g) => g.title), fields };
  }
  return { candidates: candidates.map(({ summary: _, ...c }) => c), types: out, posts, report };
}

/**
 * The fields of a data type made from post type $c: the title, the body and the featured image (when
 * any item has them), the groups' fields (§3.4), the post type's taxonomies (§3.5); named from ACF's
 * names (types-core.mjs's idFromName, as the data types' screen makes ids), and used in that order up
 * to 30 unless the screen chose otherwise.
 */
function typeFields(c, groups, made, ids, choices, said, report, budget) {
  const s = c.summary;
  const specs = [{ from: 'title', label: FIELD_LABELS.title, how: 'title', kind: 'text', max: 500, required: true }];
  if (s.bodies !== 0) specs.push({ from: 'body', label: FIELD_LABELS.body, how: 'body', kind: 'longtext', max: TYPE_LIMITS.max.longtext });
  if (s.images !== 0) specs.push({ from: 'image', label: FIELD_LABELS.image, how: 'thumbnail', kind: 'image' });
  for (const g of groups) {
    for (const item of flatten(g.fields)) {
      const spec = specOf(item, { mode: 'type', group: g.title, own: c.type, ids, stats: s.stats }, said, report);
      if (spec !== null && !specs.some((x) => x.key === spec.key)) specs.push(spec);
    }
  }
  for (const t of s.taxonomies) {
    const label = t.label || made.taxes.get(t.taxonomy) || nameOf(t.taxonomy, TYPE_LIMITS.label) || FIELD_LABELS.terms;
    // (The terms' names made plain as a value is: fit's choice, and the server's AcfValue::fit.)
    const values = [...new Set(t.terms.map((x) => nameOf(x, TYPE_LIMITS.label + 1)))];
    const fits = !t.more && t.most <= 1 && values.length > 0 && values.length <= TYPE_LIMITS.values && values.every((v) => v !== '' && [...v].length <= TYPE_LIMITS.label);
    specs.push(fits
      ? { from: 'tax', taxonomy: t.taxonomy, label, how: 'tax', kind: 'choice', values, alternatives: ['choice', 'text'] }
      : { from: 'tax', taxonomy: t.taxonomy, label, how: 'tax', kind: 'text', max: 500 });
  }
  // Names: ACF's (or the label's) Latin letters, else "field"; the title's, the body's and the picture's kept.
  const taken = ['title', 'body', 'image'];
  for (const spec of specs) {
    if (spec.from === 'title' || spec.from === 'body' || spec.from === 'image') {
      spec.name = spec.from;
      continue;
    }
    const base = idFromName(spec.from === 'tax' ? spec.taxonomy : spec.meta, 'field') ?? idFromName(spec.label, 'field') ?? 'field';
    spec.name = uniqueId(base, taken, 32);
    taken.push(spec.name);
  }
  const kinds = ownChoice(choices.kinds, c.type);
  const uses = ownChoice(choices.fields, c.type);
  let n = 0;
  let told = false;
  return specs.map((spec0) => {
    const k = choiceKey(spec0);
    const kind = ownChoice(kinds, k);
    const spec = typeof kind === 'string' ? withKind(spec0, kind) : spec0;
    const chosen = ownChoice(uses, k);
    let use = spec.from === 'title' || (typeof chosen === 'boolean' ? chosen : true);
    if (use && n >= TYPE_LIMITS.fields) {
      use = false;
      if (!told) {
        told = true;
        report.push(tell('acf-too-many', 'warn', words('acf.type.too-many-fields', { label: quotable(c.label), max: TYPE_LIMITS.fields, next: TYPE_LIMITS.fields + 1 }), { type: c.type }));
      }
    }
    if (use && !takeMaps(budget, spec, report, { type: c.type })) use = false;
    if (use) n++;
    return { ...spec, use };
  });
}

/**
 * Whether the choices of $spec (its map) are sent: while all those sent are within LIMITS.maps (the
 * server's ImportData::MAX_MAPS), in the order planOf makes the fields; from the first past it, no
 * field of choices is (whatever the screen chose), said once. $budget: { maps, full }, or null (no limit).
 */
function takeMaps(budget, spec, report, where) {
  if (budget === null || !Array.isArray(spec.map)) return true;
  if (!budget.full && budget.maps + spec.map.length <= LIMITS.maps) {
    budget.maps += spec.map.length;
    return true;
  }
  if (!budget.full) report.push(tell('acf-choices-limit', 'warn', words('acf.type.too-many-options', { max: number(LIMITS.maps), field: quotable(spec.label) }), where));
  budget.full = true;
  return false;
}

/** The declaration to save: the one read with the types made added after its own (§3.7). */
export function declarationOf(plan, existing = null) {
  const kept = isObject(existing) && Array.isArray(existing.types) ? existing.types : [];
  return { version: 1, types: [...kept, ...plan.types.filter((t) => t.use && !t.kept).map((t) => t.declaration)] };
}

/** A spec as the server takes it (§9.6): only what reading a value needs. */
function specToSend(s) {
  const o = { name: s.name, label: s.label, kind: s.kind, how: s.how, from: s.from };
  for (const k of ['key', 'meta', 'taxonomy', 'max', 'map', 'on', 'off']) if (s[k] !== undefined) o[k] = s[k];
  if (s.kind === 'choice') o.values = s.values;
  if (s.kind === 'ref') Object.assign(o, { to: s.to, target: s.target });
  if (o.name === undefined) delete o.name;
  return o;
}

/**
 * What the screen sends the server with the WXR files (POST /api/import's "acf", §9.6, §9.11): the
 * types to fill (the post type, the data type's id and name, whether it is new, the list's address,
 * the specs used) and the posts' and pages' specs (those chosen for the table, and the pictures, whose
 * addresses are listed).
 */
export function importData(plan) {
  return {
    v: 1,
    types: plan.types.filter((t) => t.use).map((t) => ({ cpt: t.cpt, id: t.id, label: t.label, isNew: !t.kept, archive: t.archive, fields: t.fields.filter((f) => f.use).map(specToSend) })),
    posts: plan.posts.post.fields.filter((f) => f.use || f.how === 'image').map(specToSend),
    pages: plan.posts.page.fields.filter((f) => f.use || f.how === 'image').map(specToSend),
  };
}

// ------------------------------------------------------------ a value (§9.6)

/** An id of a post, an attachment or a term (a whole number, or its digits), or null. */
function idOf(v) {
  if (typeof v === 'number' && Number.isInteger(v) && v >= 0) return String(v);
  if (typeof v === 'string' && /^\s*[0-9]{1,20}\s*$/.test(v)) return v.trim();
  return null;
}

/** A value read as a list of items (strings and numbers): a list's, an object's values, or one. */
function listOf(raw, notes) {
  const all = Array.isArray(raw) ? raw : isObject(raw) ? Object.values(raw) : [raw];
  const items = all.filter((x) => scalar(x) !== null);
  if (items.length > LIMITS.list) notes.push({ code: 'cut' });
  return items.slice(0, LIMITS.list).map(scalar);
}

/** A choice's value's label: its key looked up in the pairs ([[key, label]]), or the key itself. */
const labelIn = (map, key) => (Array.isArray(map) ? map.find((p) => Array.isArray(p) && p[0] === key)?.[1] : undefined) ?? key;

/**
 * A value read from WordPress (after PHP's serialized form is read: a string, a number, a boolean,
 * null, a list or an object) as the value of spec's field: { value, notes: [{ code, url? }] }. The
 * value is "" when there is none or it does not fit (the notes say why). $ctx: what the server knows of
 * the WXR files, by id: { posts: { [id]: { title, type, key? } }, attachments: { [id]: url }, terms:
 * { [id]: name } } (key: the name of the data the post becomes, when it becomes one).
 *
 * Notes: cut (cut to the field's length, or a list to its first 200), not-int, not-url, not-choice,
 * missing (a post, an attachment or a term not in the WXR files), unread (not of a form the field's
 * kind is kept in), as-is (a date, a time not in ACF's form: kept as written), image (a picture: not
 * taken, its address listed).
 */
export function convertValue(spec, raw, ctx = {}) {
  const notes = [];
  const done = (value) => ({ value, notes });
  if (!isObject(spec)) return done('');
  if (raw === undefined || raw === null || raw === '' || raw === false && spec.how !== 'bool') return done('');
  if (typeof raw === 'string' && raw.length > LIMITS.raw) {
    notes.push({ code: 'unread' });
    return done('');
  }
  const posts = isObject(ctx.posts) ? ctx.posts : {};
  const files = isObject(ctx.attachments) ? ctx.attachments : {};
  const terms = isObject(ctx.terms) ? ctx.terms : {};
  // The ids of the export's other WXR files (content/links.json: id → type): a value pointing there is
  // said as such, not as missing (classic-theme-import.md §3.12, 3). Not moved: its title is not here.
  const elsewhere = isObject(ctx.elsewhere) ? ctx.elsewhere : {};
  const lost = (id) => ({ code: id !== null && own(elsewhere, id) && !own(posts, id) ? 'elsewhere' : 'missing' });
  const one = scalar(raw);
  const many = LISTS.has(spec.how) || spec.how === 'select' || spec.how === 'tax';
  if (one === null && !many && spec.how !== 'link' && spec.how !== 'map' && spec.how !== 'bool') {
    notes.push({ code: 'unread' });
    return done('');
  }
  let s;
  switch (spec.how) {
    case 'title':
    case 'text':
    case 'email':
    case 'color':
    case 'longtext':
      s = one;
      break;
    case 'other':
      s = labelIn(spec.map, one);
      break;
    case 'html':
    case 'body':
      s = htmlToText(one);
      break;
    case 'number': {
      const t = one.trim();
      if (spec.kind === 'int') {
        const n = /^[-+]?[0-9]{1,10}$/.test(t) ? Number(t) : NaN;
        if (!Number.isInteger(n) || Math.abs(n) > INT_MAX) {
          notes.push({ code: 'not-int' });
          return done('');
        }
        return done(n);
      }
      s = t;
      break;
    }
    case 'url':
    case 'file':
    case 'link': {
      if (spec.how === 'link') s = isObject(raw) ? scalar(raw.url) : one;
      else if (spec.how === 'file' && idOf(raw) !== null) {
        const id = idOf(raw);
        s = own(files, id) ? scalar(files[id]) : null;
        if (s === null) {
          notes.push(lost(id));
          return done('');
        }
      } else s = one;
      if (s === null) {
        notes.push({ code: 'unread' });
        return done('');
      }
      s = s.trim();
      break;
    }
    case 'image':
    case 'thumbnail': {
      const id = idOf(raw);
      const url = id !== null && own(files, id) ? scalar(files[id]) : null;
      notes.push(url !== null ? { code: 'image', url } : { code: 'image' });
      return done('');
    }
    case 'select':
    case 'choices': {
      const items = listOf(raw, notes);
      s = items.map((k) => labelIn(spec.map, k)).join('、');
      break;
    }
    case 'bool':
      if (raw === true || raw === 1 || one === '1') s = spec.on;
      else if (raw === false || raw === 0 || one === '0') s = spec.off;
      else {
        notes.push({ code: 'unread' });
        return done('');
      }
      break;
    case 'date': {
      const t = one.trim();
      const m = /^([0-9]{4})([0-9]{2})([0-9]{2})$/.exec(t);
      if (m !== null) s = `${m[1]}-${m[2]}-${m[3]}`;
      else if (/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/.test(t)) s = t;
      else {
        notes.push({ code: 'as-is' });
        s = t;
      }
      break;
    }
    case 'datetime': {
      const t = one.trim();
      const m = /^([0-9]{4}-[0-9]{2}-[0-9]{2})[ T]([0-9]{2}):([0-9]{2})(?::[0-9]{2})?$/.exec(t);
      if (m !== null) s = `${m[1]} ${m[2]}:${m[3]}`;
      else {
        notes.push({ code: 'as-is' });
        s = t;
      }
      break;
    }
    case 'time': {
      const t = one.trim();
      const m = /^([0-9]{2}):([0-9]{2})(?::[0-9]{2})?$/.exec(t);
      if (m !== null) s = `${m[1]}:${m[2]}`;
      else {
        notes.push({ code: 'as-is' });
        s = t;
      }
      break;
    }
    case 'post': {
      const items = Array.isArray(raw) || isObject(raw) ? listOf(raw, notes) : [one];
      const id = items.length === 1 ? idOf(items[0]) : null;
      const post = id !== null && own(posts, id) && isObject(posts[id]) ? posts[id] : null;
      if (spec.kind === 'ref') {
        const key = post !== null && post.type === spec.target && typeof post.key === 'string' && entryId(spec.to, post.key) !== null ? post.key : null;
        if (key === null) {
          notes.push(lost(id));
          return done('');
        }
        return done(key);
      }
      if (post !== null && scalar(post.title) !== null) s = scalar(post.title);
      else if (id === null && items.length === 1) {
        // An address (a page link to a list, say): where the import put it (ctx.linkTo: a new address,
        // false for the old site's where nothing was taken in, null for another site's), else said
        // (classic-theme-import.md §3.12, 4).
        s = items[0];
        const to = typeof ctx.linkTo === 'function' && /^https?:\/\//i.test(s.trim()) ? ctx.linkTo(s.trim()) : null;
        if (typeof to === 'string') s = to;
        else if (to === false) notes.push({ code: 'old-address' });
      } else {
        notes.push(lost(id));
        return done('');
      }
      break;
    }
    case 'posts':
    case 'terms': {
      const found = [];
      const away = new Set();
      for (const item of listOf(raw, notes)) {
        const id = idOf(item);
        const name = spec.how === 'posts'
          ? (id !== null && own(posts, id) && isObject(posts[id]) ? scalar(posts[id].title) : null)
          : (id !== null && own(terms, id) ? scalar(terms[id]) : null);
        if (name === null) away.add(spec.how === 'posts' ? lost(id).code : 'missing');
        else found.push(name);
      }
      for (const code of ['elsewhere', 'missing']) if (away.has(code)) notes.push({ code });
      s = found.join('、');
      break;
    }
    case 'tax':
      s = listOf(raw, notes).join('、');
      break;
    case 'map':
      s = isObject(raw) ? scalar(raw.address) : one;
      if (s === null) {
        notes.push({ code: 'unread' });
        return done('');
      }
      break;
    default:
      notes.push({ code: 'unread' });
      return done('');
  }
  return done(fit(spec, s, notes));
}

/** A value made by convertValue's "how" fitted to the field's kind. */
function fit(spec, s, notes) {
  if (s === '') return '';
  switch (spec.kind) {
    case 'choice': {
      // The words as the choices' are made (plainLabel: a taxonomy's term named with marks that turn
      // or hide words, or 「」, is the choice made of it; the review of D3c, low-2).
      const v = plainLabel(textValue(s, 'text', TYPE_LIMITS.label + 1, []));
      if (Array.isArray(spec.values) && spec.values.includes(v)) return v;
      notes.push({ code: 'not-choice' });
      return '';
    }
    case 'url':
      if ([...s].length <= MAX_URL && URL_FORM.test(s)) return s;
      notes.push({ code: 'not-url' });
      return '';
    case 'longtext':
      return textValue(s, 'longtext', Number.isInteger(spec.max) ? spec.max : TYPE_LIMITS.max.longtext, notes);
    case 'text':
      return textValue(s, 'text', Number.isInteger(spec.max) ? spec.max : 500, notes);
    default:
      notes.push({ code: 'unread' });
      return '';
  }
}

/** A value's note in words, after the item and the field (the server's report on each item uses the same). */
export const NOTE_WORDS = {
  cut: words('acf.value.cut'),
  'not-int': words('acf.value.not-int'),
  'not-url': words('acf.value.not-url'),
  'not-choice': words('acf.value.not-choice'),
  missing: words('acf.value.missing'),
  elsewhere: words('acf.value.elsewhere'),
  'old-address': words('acf.value.old-address'),
  unread: words('acf.value.unread'),
  'as-is': words('acf.value.as-is'),
  image: words('acf.value.image'),
};
