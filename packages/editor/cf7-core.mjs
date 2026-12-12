// Contact Form 7's forms read into WebGenEngine's contact forms (docs/design/wp-plugin-data.md §2,
// D2a of §6; what was decided in writing it: §2.9). The migration plugin's plugins/cf7.json, as
// wp-export-core.mjs's checkExport read it, becomes for each form:
//   - the source of one Form (Field, Submit and Text only), written by the source format's own writer
//     and parsed again: it must come back as itself, or the form is not given;
//   - the report of what was changed or not carried over (§2.4);
//   - the draft of a form rule for its e-mail (rules.md: the subject's fixed words, the fields its body
//     named), ticked only when fixed words are left in the subject (the owner's choice, §7.1);
//   - the fixed addresses it was sent to, as candidates none of which is ticked (§2.6).
// What goes to the server (the import's `forms`) is kept apart from what stays in the browser (the
// addresses and the rest of the mail's settings): toImport() gives only the former.
//
// Nothing here is trusted: the export is anyone's file, and the old site's forms may have been written
// by anyone. Every string is read with a limit; the readers go forward once (no pattern goes back over
// the input); names are kept in Maps (a field may be called "constructor"); the form's HTML is only
// read for its words and links, never drawn. An address becomes a candidate only when it is written out
// whole: nothing made from what a visitor sends ([your-email], a choice's "label|address") is ever one,
// so no visitor can make WebGenEngine send to an address of their choosing.
//
// How Contact Form 7 reads a form follows its source (trunk, 6.2.6; wp-plugin-data.md §8.3 C1, C2,
// C6): form-tags-manager.php's tag_regex() and parse_atts(), form-tag.php's options, pipe.php, the
// mail-tags of mail.php and mail-tag.php, contact-form.php's additional_setting() and is_true().

import { createSourceFormat } from '../source/js/source-format.mjs';
import { plainLabel } from './classic-theme-core.mjs';
import { fieldAttrShown, fieldNameBase, nameAmong, NAME_MAX } from './forms-core.mjs';
import { validAddress } from './inquiries-core.mjs';
import { checkRules, MAX_LABEL, MAX_SUBJECT } from './rules-core.mjs';

/** How much is read (wp-plugin-data.md §5). Lengths in code points unless said. */
export const LIMITS = {
  forms: 200, // forms converted; the rest are only named and counted
  formChars: 65536, // one form's template (properties.form)
  tags: 200, // Contact Form 7's tags in one form, the closing ones counted
  label: 200, // a field's heading, a check box's words
  text: 2000, // one paragraph of words
  hint: 200,
  title: 200, // the form's name for screen readers (aria-label)
  sourceBytes: 64 * 1024, // one form's source, in UTF-8
  // One form's components, the Form included (text not counted, as the format counts its nodes): the
  // server takes no more (ImportForms::MAX_PARTS, the same number; wp-plugin-data.md §2.11).
  parts: 1000,
  mailChars: 65536, // one string of the mail's settings
  addresses: 100, // To, Cc and Bcc of one form, together
  shown: 2000, // words of the auto-reply and the messages kept for the screen
  submit: 100,
  // What publishing takes (Forms::MAX_FIELDS, Forms::MAX_TOTAL; forms.md §2).
  fields: 30,
  total: 10000,
};

/** The report's codes (§2.4; cf7-cut, cf7-option and cf7-literal were added in writing it, §2.9). */
export const CODES = [
  'cf7-kind', 'cf7-option', 'cf7-dropped', 'cf7-literal', 'cf7-file', 'cf7-spam', 'cf7-condition', 'cf7-label', 'cf7-cut',
  'cf7-publish', 'cf7-mail', 'cf7-mail2', 'cf7-messages', 'cf7-members', 'cf7-unread',
];

/** Words the import screen shows beside the candidates (§2.6), as they are. */
export const RECIPIENT_NOTE = 'このアドレスは、サイトのすべてのお問い合わせフォームの通知の宛先になります。「内容を含める」がオンのときは、問い合わせの内容も届きます。';
export const ADMIN_NOTE = 'WordPress の管理者のメールアドレス宛てでした。アドレスはエクスポートファイルに含まれていないため、入力して追加してください。';
const SUBMIT_WORDS = '送信';

// ------------------------------------------------------------ words of the report

const W = {
  url: 'URL の欄を 1 行の欄にしました。アドレスの形は確認されなくなります。',
  range: 'スライダー（range）の欄を数値の欄にしました。',
  numberLost: (what) => `${what}は、数値の欄で使える形（整数 10 桁・小数 6 桁まで。刻みは 0 より大きい数）ではないため移せません。`,
  dateLost: (what) => `${what}は、日付（2026-12-31 の形）で書かれていないため移せません。「today」のような、日によって変わる指定は使えません。`,
  dateStep: '日付の刻み（step）は移せません。',
  reversed: (what) => `${what}の順が逆のため、範囲は移しません。`,
  multiple: '複数選択の欄を、1 つだけ選べる選択の欄にしました。',
  exclusive: '1 つだけ選べるチェックボックスを、選択の欄にしました。',
  split: '選択肢が 30 個を超えるか、100 文字を超える選択肢があるため、選択肢ごとのチェックボックスに分けました。',
  splitRequired: '「少なくとも 1 つ選ぶ」決まりは移せません。どれも選ばなくても送信できます。',
  crowded: '欄が 30 個を超えるため、1 行の欄にしました。',
  manyChoices: '選択肢が 30 個を超えるため、1 行の欄にしました。',
  longChoice: '100 文字を超える選択肢があるため、1 行の欄にしました。',
  noChoices: '選択肢が無いため、1 行の欄にしました。',
  dataChoices: '選択肢を外部の一覧（data:）から作成していたため、1 行の欄にしました。',
  maxlength: (kind, max) => `${kind}の欄は ${max.toLocaleString('en-US')} 文字までになります。`,
  invert: '意味が逆の同意の欄（チェックすると同意しない）でした。WebGenEngine では、チェックすると同意する欄になります。',
  freeText: '「その他」の自由入力は移せません。',
  emptyCheckbox: '選択肢の無いチェックボックスは移せません。',
  hidden: (value) => (value === '' ? '隠し欄は移せません。' : `隠し欄（値：${value}）は移せません。`),
  stripe: '支払いの欄は移せません。',
  unknown: (type) => `Contact Form 7 のタグ「${type}」は移せません。`,
  submitTwice: '2 つ目からの送信ボタンは移しません。',
  literal: (raw) => `「${raw}」は Contact Form 7 でも欄になっていなかったため、文字のまま移します。`,
  file: 'ファイルの添付は受け付けられないため、この欄は移せません。',
  fileRequired: '必須のファイルの欄でした。ファイルの添付は受け付けられないため、この欄は移せません。',
  spam: '迷惑投稿の対策は WebGenEngine のもの（隠し欄・件数の上限）に替わります。',
  condition: '条件つきの表示は移せません。すべての欄がいつも表示されます。',
  noLabel: (name) => `見出しが見つからないため、名前（${name}）を見出しにしました。`,
  cutLabel: `見出しが長いため、${LIMITS.label} 文字で切りました。`,
  cutText: `文が長いため、${LIMITS.text.toLocaleString('en-US')} 文字で切りました。`,
  tooManyFields: (names) => `欄が 30 個を超えるため、31 個目からの欄（${names}）は移しません。`,
  tooLong: '入力できる文字の合計が 10,000 文字を超えます。複数行の欄を減らすまで公開できません。',
  noSubmit: '送信ボタンが無いため、「送信」ボタンを最後に追加しました。',
  noFields: '欄が無いため、このままでは公開できません。',
  input: (tag) => `送信者の入力で宛先が決まる設定でした（${tag}）。WebGenEngine には移しません。`,
  pipe: (tag) => `選択した内容で宛先を振り分ける設定でした（${tag}）。WebGenEngine には移しません。`,
  special: (tag) => `宛先の ${tag} は移せません。`,
  invalid: (addr) => `宛先「${addr}」は、WebGenEngine で送信できるメールアドレスの形ではないため、候補にしません。`,
  manyAddresses: `宛先が多すぎるため、${LIMITS.addresses} 件目より後は読みませんでした。`,
  sender: '送信者のアドレスは、WebGenEngine の設定のアドレスになります。',
  subjectFields: '件名に送信内容を入れる設定でした。WebGenEngine の通知の件名には送信内容が入りません。',
  replyTo: (v) => `返信先（Reply-To）に「${v}」を指定していました。WebGenEngine では、最初のメールアドレスの欄から返信先を作ります（内容を含める設定のときだけ）。`,
  header: (h) => `メールの追加のヘッダー（${h}）は移せません。`,
  attachments: 'メールにファイルを添付する設定は移せません。',
  html: 'HTML 形式のメールは移せません。文字だけのメールになります。',
  mailLong: 'メールの設定が長すぎるため、読みませんでした。',
  noMail: 'WordPress ではメールを送信しない設定でした（demo_mode・skip_mail）。通知のルールと宛先の候補は作成しません。',
  rulesRefused: '通知のルールの案を作成できませんでした。',
  mail2: '送信者への自動返信メールは移せません。',
  messages: '送信完了などのメッセージは、WebGenEngine の決まった文になります。',
  members: 'WordPress ではログインした人だけが送信できました。WebGenEngine では誰でも送信できます。',
  big: `フォームが大きすぎるため、変換しませんでした（${LIMITS.formChars.toLocaleString('en-US')} 文字・タグ ${LIMITS.tags} 個まで）。`,
  bigSource: '変換したフォームが大きすぎるため、作成しませんでした。',
  unreadable: 'フォームの情報を読めないため、変換しませんでした。',
  sameId: '同じ番号のフォームがほかにもあるため、変換しませんでした。',
  roundTrip: (code) => `変換したフォームを読み直せないため、作成しませんでした（詳細: ${code}）。`,
};
const KIND_WORDS = { text: '1 行', email: 'メールアドレス', tel: '電話番号', textarea: '複数行' };

// ------------------------------------------------------------ small readers

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const own = (o, k) => (isObject(o) && Object.prototype.hasOwnProperty.call(o, k) ? o[k] : undefined);
const asString = (v) => (typeof v === 'string' ? v : '');
const length = (s) => [...s].length;
function cut(s, max) {
  const cps = [...s];
  return cps.length <= max ? s : cps.slice(0, max).join('');
}

// Contact Form 7's white space (wpcf7_get_unicode_whitespaces()).
const WS = '\\t\\n\\x0b\\f\\r \\x85\\xa0\\u1680\\u2000-\\u200a\\u2028\\u2029\\u202f\\u205f\\u3000';
const WS_EDGES = new RegExp(`^[${WS}]+|[${WS}]+$`, 'g');
const WS_RUN = new RegExp(`[${WS}]+`);
const WS_ONE = new RegExp(`[${WS}]`);
const trimWs = (s) => s.replace(WS_EDGES, '');

// Words as the page may hold them: lone surrogates made U+FFFD, control characters (C0 but tab and
// line breaks, DEL, C1) left out, U+2028/2029 made line breaks.
// eslint-disable-next-line no-control-regex
const CONTROLS = /[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f-\u009f]/g;
const LONE = /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/g;
// (Characters written as escapes, by their code points: none of them is in this file as itself.)
const chars = (...codes) => String.fromCharCode(...codes);
const REPLACEMENT = chars(0xfffd);
const NBSP = chars(0xa0);
const WIDE_SPACE = chars(0x3000);
const SEPARATORS = new RegExp(`[${chars(0x2028, 0x2029)}]`, 'g');
const clean = (s) => s.replace(LONE, REPLACEMENT).replace(CONTROLS, '').replace(SEPARATORS, '\n');

// The few named entities forms are written with, and every numeric one. Others are left as written.
const ENTITIES = {
  amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', copy: '©', reg: '®', yen: '¥', times: '×',
  hellip: '…', mdash: '—', ndash: '–', laquo: '«', raquo: '»', middot: '·', ensp: ' ', emsp: ' ', thinsp: ' ',
};
const ENTITY = /&(#[0-9]{1,7}|#[xX][0-9A-Fa-f]{1,6}|[A-Za-z][A-Za-z0-9]{1,31});/g;
function decode(s) {
  return s.replace(ENTITY, (m, e) => {
    if (e[0] !== '#') return Object.prototype.hasOwnProperty.call(ENTITIES, e) ? ENTITIES[e] : m;
    const cp = e[1] === 'x' || e[1] === 'X' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10);
    return cp > 0x10ffff || (cp >= 0xd800 && cp <= 0xdfff) || cp === 0 ? REPLACEMENT : String.fromCodePoint(cp);
  });
}
// Text of the form (entities read first, then what the page may not hold left out: "&#13;" is a CR).
const words = (s) => clean(decode(s)).replaceAll(NBSP, ' ');

// One line: runs of white space made one space, none at either end (nor a wide space).
const SPACE_RUN = new RegExp(`[\\t\\n\\v\\f\\r ${NBSP}${chars(0x2028, 0x2029)}]+`, 'g');
const SPACE_EDGES = new RegExp(`^[ ${WIDE_SPACE}]+|[ ${WIDE_SPACE}]+$`, 'g');
const SPACE_END = new RegExp(`[ ${WIDE_SPACE}]+$`);
const trimLine = (s) => s.replace(SPACE_EDGES, '');
const oneLine = (s) => trimLine(s.replace(SPACE_RUN, ' '));

// The source format's own rule for the words in a part (source-format.mjs normalizeWhitespace):
// runs of white space are one space, and a line break beside a wide character disappears.
function isWide(cp) {
  return (cp >= 0x1100 && cp <= 0x115f) || (cp >= 0x2e80 && cp <= 0xa4cf) ||
    (cp >= 0xac00 && cp <= 0xd7a3) || (cp >= 0xf900 && cp <= 0xfaff) ||
    (cp >= 0xfe30 && cp <= 0xfe4f) || (cp >= 0xff00 && cp <= 0xffef) ||
    (cp >= 0x20000 && cp <= 0x3fffd);
}
function inPart(raw) {
  return raw.replace(/[ \t\r\n]+/g, (run, offset) => {
    if (!run.includes('\n')) return ' ';
    const lowBefore = offset > 1 && raw.charCodeAt(offset - 1) >= 0xdc00 && raw.charCodeAt(offset - 1) <= 0xdfff;
    const before = offset > 0 ? raw.codePointAt(offset - 1 - (lowBefore ? 1 : 0)) : undefined;
    const after = raw.codePointAt(offset + run.length);
    return (before !== undefined && isWide(before)) || (after !== undefined && isWide(after)) ? '' : ' ';
  });
}

const asciiLower = (s) => s.replace(/[A-Z]/g, (c) => c.toLowerCase());

/**
 * A name of the source (ident: a lowercase letter first, then lowercase letters and digits joined by
 * single hyphens, NAME_MAX at most) from Contact Form 7's: capitals made small, "_" "." ":" and spaces
 * made "-", other characters left out. One not starting with a letter gets `${prefix}-` before it.
 * Null when nothing is left.
 */
export function identFrom(raw, prefix = 'f') {
  if (typeof raw !== 'string') return null;
  let s = asciiLower(raw.replace(/[^A-Za-z0-9_.: -]/g, '')).replace(/[_.: ]/g, '-').replace(/-+/g, '-').replace(/^-+|-+$/g, '');
  if (s === '') return null;
  if (!/^[a-z]/.test(s)) s = `${prefix}-${s}`;
  return s.slice(0, NAME_MAX).replace(/-+$/, '');
}

// ------------------------------------------------------------ Contact Form 7's tags

// The registered tag types (Contact Form 7 6.2.6's modules, and Really Simple CAPTCHA's). Only these
// are tags to Contact Form 7; "radio" has no "*" (checkbox.php).
const STARRED = ['text', 'email', 'url', 'tel', 'textarea', 'number', 'range', 'date', 'select', 'checkbox', 'file'];
const PLAIN = ['radio', 'acceptance', 'quiz', 'submit', 'hidden', 'count', 'response', 'reflection', 'output', 'stripe', 'captchac', 'captchar', 'recaptcha', 'turnstile'];
const REGISTERED = new Set([...STARRED, ...STARRED.map((t) => `${t}*`), ...PLAIN]);
// Those whose first option is the field's name ("name-attr"): with no name, or a name Contact Form 7
// refuses, the tag stays as its words (scan_callback returns the match).
const NAMED = new Set(['text', 'email', 'url', 'tel', 'textarea', 'number', 'range', 'date', 'select', 'checkbox', 'radio', 'acceptance', 'quiz', 'file', 'hidden', 'captchac', 'captchar']);
const SPAM = new Set(['quiz', 'captchac', 'captchar', 'recaptcha', 'turnstile']);
const SILENT = new Set(['count', 'response', 'reflection', 'output']);
// Wrappers of other plugins that show or hide what they hold (Conditional Fields for Contact Form 7).
const CONDITIONS = new Set(['group']);
const CF7_NAME = /^[A-Za-z][-A-Za-z0-9_:.]*$/;
const OPTION_CHAR = new RegExp(`[-+*=0-9a-zA-Z:.!?#$&@_/|%${WS}]`);
// parse_atts() reads these as a space first.
const NBSP_ZWSP = new RegExp(`[${NBSP}${chars(0x200b)}]+`, 'g');

// A tag: "[" the type (registered or not; a lowercase letter first, so "[Note]" and "[必須]" stay
// words), then white space and the rest up to the first "]" (no "[" in it: what Contact Form 7 reads
// to the first "]" anyway), an optional "/" before the "]". Enclosing: the words up to the next "[" when
// that is "[/type]" (tag_regex's "([^[]*?)\[\/\2\]").
const TAG = new RegExp(`\\[([a-z][a-z0-9_-]*\\*?)(?:[${WS}]+([^\\[\\]]*?))?(?:[${WS}]+\\/)?\\]`, 'y');
const CLOSE = /\[\/([a-z][a-z0-9_-]*\*?)\]/y;

/**
 * A tag's options and values as parse_atts() reads them: the options (Contact Form 7's few characters,
 * split at white space) then quoted values only; null when the text is not of that shape.
 */
export function parseAtts(text) {
  const t = trimWs(text.replace(NBSP_ZWSP, ' '));
  let i = 0;
  while (i < t.length && OPTION_CHAR.test(t[i])) i++;
  const head = trimWs(t.slice(0, i));
  const values = [];
  while (i < t.length) {
    while (i < t.length && WS_ONE.test(t[i])) i++;
    if (i >= t.length) break;
    const q = t[i];
    if (q !== '"' && q !== "'") return null;
    const close = t.indexOf(q, i + 1);
    if (close < 0) return null;
    values.push(t.slice(i + 1, close));
    i = close + 1;
  }
  return { options: head === '' ? [] : head.split(WS_RUN), values };
}

function makeTag(type, body, content, raw) {
  const star = type.endsWith('*');
  const base = star ? type.slice(0, -1) : type;
  const registered = REGISTERED.has(type);
  const tag = { k: 'tag', type, base, star, registered, raw, content, rawName: null, name: null, options: [], values: [], afters: [], pipes: false, literal: false };
  const atts = parseAtts(body);
  if (registered && NAMED.has(base)) {
    const name = atts?.options.shift() ?? '';
    if (!CF7_NAME.test(name)) return { ...tag, literal: true };
    tag.rawName = name;
    tag.name = name.replace(/\./g, '_');
  } else if (!registered && atts && atts.options.length > 0) {
    tag.rawName = atts.options[0];
  }
  if (atts) {
    tag.options = atts.options;
    for (const v of atts.values) {
      // pipe.php: the words before the first "|" are shown, those after go into the mail.
      const at = v.indexOf('|');
      tag.values.push(trimWs(at < 0 ? v : v.slice(0, at)));
      tag.afters.push(trimWs(at < 0 ? v : v.slice(at + 1)));
      if (at >= 0) tag.pipes = true;
    }
  }
  return tag;
}

// HTML elements that end a paragraph, and those whose content is not words of the page.
const BLOCKS = new Set(['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'fieldset', 'legend', 'section', 'article', 'aside', 'header', 'footer', 'nav', 'main', 'form', 'blockquote', 'pre', 'hr', 'figure', 'figcaption', 'address', 'details', 'summary']);
const DROPPED = new Set(['script', 'style', 'template', 'iframe', 'object', 'noscript', 'textarea', 'title', 'svg', 'math', 'select', 'xmp', 'noembed', 'noframes', 'plaintext']);
const HTML_TAG = /<(\/?)([A-Za-z][A-Za-z0-9-]*)([^<>]*)>/y;
const HREF = /(?:^|[\s"'/])href\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'<>`=]+))/i;

/**
 * A form's template read forward once into tokens: { k: 'text', s } (as written, entities not read),
 * 'br', 'break' (a paragraph's end), { k: 'a', href } and 'a-end', 'label' and 'label-end', the tags
 * ({ k: 'tag', … }) and their closings ({ k: 'end', type }). `tags` counts the tags read (closings too);
 * reading stops past `maxTags` with `over`. `literal` lists tags kept as words.
 */
export function scanForm(src, maxTags = LIMITS.tags) {
  const tokens = [];
  const literal = [];
  let text = '';
  let tags = 0;
  const pushText = () => {
    if (text !== '') tokens.push({ k: 'text', s: text });
    text = '';
  };
  const push = (t) => {
    pushText();
    tokens.push(t);
  };
  const lower = asciiLower(src);
  const n = src.length;
  let i = 0;
  while (i < n) {
    let j = i;
    while (j < n && src[j] !== '[' && src[j] !== '<') j++;
    text += src.slice(i, j);
    if (j >= n) break;
    i = j;
    if (src[i] === '[') {
      if (src[i + 1] === '[') {
        // [[x]] is the words [x] (scan_callback).
        TAG.lastIndex = i + 1;
        if (TAG.exec(src) && src[TAG.lastIndex] === ']') {
          text += src.slice(i + 1, TAG.lastIndex);
          i = TAG.lastIndex + 1;
          continue;
        }
        text += '[';
        i++;
        continue;
      }
      CLOSE.lastIndex = i;
      let m = CLOSE.exec(src);
      if (m) {
        if (++tags > maxTags) return { tokens, tags, over: true, literal };
        push({ k: 'end', type: m[1] });
        i = CLOSE.lastIndex;
        continue;
      }
      TAG.lastIndex = i;
      m = TAG.exec(src);
      if (!m) {
        text += '[';
        i++;
        continue;
      }
      if (++tags > maxTags) return { tokens, tags, over: true, literal };
      let end = TAG.lastIndex;
      let content = null;
      const next = src.indexOf('[', end);
      const closing = `[/${m[1]}]`;
      if (next >= 0 && src.startsWith(closing, next)) {
        content = src.slice(end, next);
        end = next + closing.length;
      }
      const tag = makeTag(m[1], m[2] ?? '', content, src.slice(i, end));
      if (tag.literal) {
        text += tag.raw;
        literal.push(tag.raw);
      } else {
        push(tag);
      }
      i = end;
      continue;
    }
    // "<": a comment, a declaration, an element, or the character itself.
    if (src.startsWith('<!--', i)) {
      const e = src.indexOf('-->', i + 4);
      i = e < 0 ? n : e + 3;
      continue;
    }
    if (src[i + 1] === '!' || src[i + 1] === '?') {
      const e = src.indexOf('>', i);
      i = e < 0 ? n : e + 1;
      continue;
    }
    HTML_TAG.lastIndex = i;
    const h = HTML_TAG.exec(src);
    if (!h) {
      text += '<';
      i++;
      continue;
    }
    i = HTML_TAG.lastIndex;
    const name = asciiLower(h[2]);
    const closing = h[1] === '/';
    if (!closing && DROPPED.has(name)) {
      const e = lower.indexOf(`</${name}`, i);
      if (e < 0) {
        i = n;
      } else {
        const gt = src.indexOf('>', e);
        i = gt < 0 ? n : gt + 1;
      }
      continue;
    }
    if (name === 'br') push({ k: 'br' });
    else if (BLOCKS.has(name)) push({ k: 'break' });
    else if (name === 'label') push({ k: closing ? 'label-end' : 'label' });
    else if (name === 'a') {
      if (closing) {
        push({ k: 'a-end' });
      } else {
        const r = HREF.exec(h[3]);
        push({ k: 'a', href: r ? (r[1] ?? r[2] ?? r[3]) : null });
      }
    }
  }
  pushText();
  return { tokens, tags, over: false, literal };
}

// A blank line ends a paragraph (wpautop, which Contact Form 7 runs over the form).
const BLANK = /\r?\n[ \t]*\r?\n/;

/**
 * The tokens as paragraphs: lists of { k: 'run', s, href } (words, entities read), 'br', the tags and
 * closings, and { k: 'label', nodes } for what a <label> element holds.
 */
function paragraphsOf(tokens) {
  const paras = [];
  let cur = [];
  let group = null;
  let href = null;
  const into = () => (group ? group.nodes : cur);
  const endGroup = () => {
    if (group) cur.push(group);
    group = null;
  };
  const endPara = () => {
    endGroup();
    if (cur.length > 0) paras.push(cur);
    cur = [];
    href = null;
  };
  for (const t of tokens) {
    if (t.k === 'text') {
      t.s.split(BLANK).forEach((piece, i) => {
        if (i > 0) endPara();
        const s = words(piece);
        if (s !== '') into().push({ k: 'run', s, href });
      });
    } else if (t.k === 'br') {
      into().push({ k: 'br' });
    } else if (t.k === 'break') {
      endPara();
    } else if (t.k === 'a') {
      href = t.href === null ? null : words(t.href);
    } else if (t.k === 'a-end') {
      href = null;
    } else if (t.k === 'label') {
      endGroup();
      group = { k: 'label', nodes: [] };
    } else if (t.k === 'label-end') {
      endGroup();
    } else {
      into().push(t);
    }
  }
  endPara();
  return paras;
}

// Words of runs as one line (a heading's), links' words included.
const plainOf = (runs) => oneLine(runs.map((r) => (r.k === 'br' ? ' ' : r.s)).join(''));
// Runs of some HTML with no tags in it (an acceptance's words), the paragraphs joined by line breaks.
function runsOf(html) {
  const out = [];
  paragraphsOf(scanForm(html, 0).tokens).forEach((p, i) => {
    if (i > 0) out.push({ k: 'br' });
    for (const n of p) {
      if (n.k === 'run' || n.k === 'br') out.push(n);
      else if (n.k === 'label') out.push(...n.nodes.filter((x) => x.k === 'run' || x.k === 'br'));
    }
  });
  return out;
}

const option = (tag, name) => tag.options.includes(name);
function optionValue(tag, name) {
  const o = tag.options.find((x) => x.startsWith(`${name}:`));
  return o === undefined ? null : o.slice(name.length + 1);
}
// form-tag.php's get_maxlength_option(): "maxlength:N", else "/N" after a size ("40/100", "40x10/100").
function maxlengthOf(tag) {
  const v = optionValue(tag, 'maxlength');
  if (v !== null && /^[0-9]+$/.test(v)) return Number(v);
  for (const o of tag.options) {
    const m = /^(?:[0-9]*x?[0-9]*)?\/([0-9]+)$/.exec(o);
    if (m) return Number(m[1]);
  }
  return null;
}

// ------------------------------------------------------------ the source written

function makeWriter(schema) {
  const fmt = createSourceFormat(schema);
  const comps = new Map(schema.components.map((c) => [c.name, c]));
  const field = comps.get('Field');
  const autocompletes = new Set(field.attributes.find((a) => a.name === 'autocomplete').values);
  const choices = field.attributes.find((a) => a.name === 'options');
  const urlSchemes = new Set(schema.urlSchemes);
  const E = (type, props = {}, children = []) => {
    const ordered = {};
    for (const a of comps.get(type).attributes) if (props[a.name] !== undefined && props[a.name] !== null) ordered[a.name] = String(props[a.name]);
    const node = { type, props: ordered };
    if (['container', 'text', 'inline'].includes(comps.get(type).kind)) node.children = children;
    return node;
  };
  const write = (form) => fmt.serializeCanonical({ type: 'document', children: [form] });
  // The source, read again: null when it comes back as itself and is one Form, else what is wrong.
  const check = (src) => {
    try {
      const doc = fmt.parse(src);
      if (doc.children.length !== 1 || doc.children[0].type !== 'Form') return 'E_NOT_ONE_FORM';
      return fmt.serializeCanonical(doc) === src ? null : 'E_ROUND_TRIP';
    } catch (e) {
      return e.code ?? 'E_PARSE';
    }
  };
  // An address the source takes for a link (its "url" attribute type).
  const urlOk = (v) => {
    if (v === '' || /[\x00-\x20\x7f]/.test(v)) return false;
    const m = /^([A-Za-z][A-Za-z0-9+.-]*):/.exec(v);
    return !m || urlSchemes.has(m[1].toLowerCase());
  };
  return { E, write, check, urlOk, autocompletes, maxChoices: choices.max, maxChoice: choices.maxLength, maxLength: schema.forms.maxLength };
}

const T = (value) => ({ type: 'text', value });

/**
 * A Text of runs (words and links), its words as the parser reads them back; null when there are none.
 * `cut` when the words were more than LIMITS.text.
 */
function textOf(runs, w) {
  // Runs of one address, the line breaks inside them.
  const segs = [];
  for (const r of runs) {
    const href = r.k === 'br' ? (segs.at(-1)?.href ?? null) : (r.href !== null && w.urlOk(r.href.trim()) ? r.href.trim() : null);
    const s = r.k === 'br' ? '\n' : r.s;
    if (segs.length > 0 && segs.at(-1).href === href) segs.at(-1).s += s;
    else segs.push({ href, s });
  }
  // A link's words are one line with nothing at either end; a link with none is left out.
  for (const g of segs) if (g.href !== null) g.s = inPart(g.s).replace(/^ +| +$/g, '');
  const merged = [];
  for (const g of segs) {
    if (g.href !== null && g.s === '') continue;
    if (g.href === null && merged.length > 0 && merged.at(-1).href === null) merged.at(-1).s += g.s;
    else merged.push({ ...g });
  }
  for (const g of merged) if (g.href === null) g.s = inPart(g.s);
  if (merged.length > 0 && merged[0].href === null) merged[0].s = merged[0].s.replace(/^ +/, '');
  if (merged.length > 0 && merged.at(-1).href === null) merged.at(-1).s = merged.at(-1).s.replace(/ +$/, '');
  let parts = merged.filter((g) => g.s !== '');
  // At most LIMITS.text characters, the last part cut.
  let left = LIMITS.text;
  let wasCut = false;
  const kept = [];
  for (const g of parts) {
    if (left <= 0) {
      wasCut = true;
      break;
    }
    const n = length(g.s);
    if (n > left) {
      kept.push({ ...g, s: cut(g.s, left).replace(/ +$/, '') });
      wasCut = true;
      left = 0;
    } else {
      kept.push(g);
      left -= n;
    }
  }
  parts = kept.filter((g) => g.s !== '');
  if (parts.length > 0 && parts.at(-1).href === null) parts.at(-1).s = parts.at(-1).s.replace(/ +$/, '');
  parts = parts.filter((g) => g.s !== '');
  if (parts.length === 0) return null;
  return { node: w.E('Text', {}, parts.map((g) => (g.href === null ? T(g.s) : w.E('Link', { href: g.href }, [T(g.s)])))), cut: wasCut };
}

// The marks of a required field at the end of its heading (WebGenEngine shows "必須" itself).
const SP = `[ ${WIDE_SPACE}]`;
const REQUIRED_MARK = new RegExp(`${SP}*(?:[(（]${SP}*(?:必須|required)${SP}*[)）]|[*＊※]|【必須】|\\[必須\\]|［必須］|※必須|(?<=${SP})必須)$`, 'i');
function headingOf(s, required) {
  let t = oneLine(s);
  if (required) {
    for (let k = 0; k < 8; k++) {
      const next = t.replace(REQUIRED_MARK, '');
      if (next === t) break;
      t = next;
    }
  }
  return trimLine(t);
}

// ------------------------------------------------------------ one form

const TEXT_KINDS = { text: 'text', email: 'email', tel: 'tel', textarea: 'textarea', url: 'text', number: 'number', range: 'number', date: 'date' };
const CONSUMES = new Set(['file', 'quiz', 'captchar', 'stripe']);

// A choice list's words: shown words only (before "|"), one line, empty ones and repeats left out.
function choicesOf(values) {
  const seen = new Set();
  for (const v of values) {
    const c = oneLine(words(v));
    if (c !== '') seen.add(c);
  }
  return [...seen];
}

// form-tag.php's get_option($name, $pattern, true): the value of the first option "name:value" whose
// value is of the pattern, the name in any case; null when none is. Options of another form are not
// read there either.
function optionOf(tag, name, pattern) {
  const re = new RegExp(`^${name}:(${pattern})$`, 'i');
  for (const o of tag.options) {
    const m = re.exec(o);
    if (m) return m[1];
  }
  return null;
}
// Its patterns "signed_num" and "num", and "int".
const SIGNED_NUM = '-?(?:[0-9]+|[0-9]*\\.[0-9]+)';
const NUM = '(?:[0-9]+|[0-9]*\\.[0-9]+)';
// A number as a field's min, max and step are written (Forms::RANGE_NUMBER, forms.md §2.3).
const RANGE_NUMBER = /^-?[0-9]{1,10}(?:\.[0-9]{1,6})?$/;
// What a number box (a range written) lets one type counts as this towards the total (Forms::RANGE_LENGTH).
const RANGE_LENGTH = 22;
// A number written as RANGE_NUMBER, times 10^6, exactly (Forms::scaled): doubles would make
// 9999999999.999999 and 9999999999.999998 one number.
function scaled(n) {
  const [whole, part = ''] = n.replace(/^-/, '').split('.');
  const v = BigInt(whole + part.padEnd(6, '0'));
  return n.startsWith('-') ? -v : v;
}
const LEAST_MOST = ['最小値と最大値', '最小値（min）', '最大値（max）', '刻み（step）'];

// A number's least, most and step (number.php: min and max "signed_num", step "num"), as the field
// writes them (".5" is "0.5"); what cannot be written so is said, and a least above the most leaves
// both. The browser's step is 1 from the least without one, in both.
function numberRange(tag, notes) {
  const read = (name, pattern) => {
    const v = optionOf(tag, name, pattern);
    return v === null ? null : v.replace(/^(-?)\./, '$10.');
  };
  const range = { min: read('min', SIGNED_NUM), max: read('max', SIGNED_NUM), step: read('step', NUM) };
  const lost = [];
  for (const [name, i] of [['min', 1], ['max', 2], ['step', 3]]) {
    if (range[name] !== null && (!RANGE_NUMBER.test(range[name]) || (name === 'step' && !/[1-9]/.test(range[name])))) {
      lost.push(LEAST_MOST[i]);
      range[name] = null;
    }
  }
  if (lost.length > 0) notes.push(['cf7-option', W.numberLost(lost.join('・'))]);
  if (range.min !== null && range.max !== null && scaled(range.min) > scaled(range.max)) {
    notes.push(['cf7-option', W.reversed(LEAST_MOST[0])]);
    range.min = null;
    range.max = null;
  }
  return range;
}

// A day there is, written YYYY-MM-DD from the year 0001 (Forms::isDate).
function isDay(s) {
  const m = /^([0-9]{4})-([0-9]{2})-([0-9]{2})$/.exec(s);
  if (!m) return false;
  const [y, mo, d] = [Number(m[1]), Number(m[2]), Number(m[3])];
  const leap = (y % 4 === 0 && y % 100 !== 0) || y % 400 === 0;
  return y >= 1 && mo >= 1 && mo <= 12 && d >= 1 && d <= [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][mo - 1];
}

// A date's first and last day (date.php's get_date_option(): any words a date is made of, "today"
// among them), carried when written as a day; a step of days ("int") is not. The first after the
// last leaves both.
function dateRange(tag, notes) {
  const range = { min: optionOf(tag, 'min', '.+'), max: optionOf(tag, 'max', '.+') };
  const lost = [];
  for (const [name, words] of [['min', '選べる最初の日（min）'], ['max', '選べる最後の日（max）']]) {
    if (range[name] !== null && !isDay(range[name])) {
      lost.push(words);
      range[name] = null;
    }
  }
  if (lost.length > 0) notes.push(['cf7-option', W.dateLost(lost.join('・'))]);
  const step = optionOf(tag, 'step', '[0-9]+');
  if (step !== null && Number(step) !== 1) notes.push(['cf7-option', W.dateStep]);
  if (range.min !== null && range.max !== null && range.min > range.max) {
    notes.push(['cf7-option', W.reversed('選べる最初の日と最後の日')]);
    range.min = null;
    range.max = null;
  }
  return range;
}

// What becomes of a tag (before any heading is chosen): its kind, and the field's kind and choices.
function planOf(tag, w) {
  if (!tag.registered) return { kind: CONDITIONS.has(tag.base) ? 'condition' : 'unknown' };
  const b = tag.base;
  if (b === 'submit') return { kind: 'submit' };
  if (SILENT.has(b)) return { kind: 'silent' };
  if (SPAM.has(b)) return { kind: 'drop', code: 'cf7-spam', text: W.spam, consume: CONSUMES.has(b) };
  if (b === 'file') return { kind: 'drop', code: 'cf7-file', text: tag.star ? W.fileRequired : W.file, strong: tag.star, consume: true };
  if (b === 'hidden') return { kind: 'drop', code: 'cf7-dropped', text: W.hidden(cut(oneLine(words(tag.values[0] ?? '')), 100)), consume: false };
  if (b === 'stripe') return { kind: 'drop', code: 'cf7-dropped', text: W.stripe, consume: true };
  const plan = { kind: 'field', notes: [], required: tag.star };
  if (Object.prototype.hasOwnProperty.call(TEXT_KINDS, b)) {
    plan.policy = 'text';
    plan.type = TEXT_KINDS[b];
    if (b === 'url') plan.notes.push(['cf7-kind', W.url]);
    if (b === 'range') plan.notes.push(['cf7-kind', W.range]);
    if (b === 'number' || b === 'range') plan.range = numberRange(tag, plan.notes);
    if (b === 'date') plan.range = dateRange(tag, plan.notes);
    // text.php: with "placeholder" (or the old "watermark") the first value is the placeholder.
    if (option(tag, 'placeholder') || option(tag, 'watermark')) plan.placeholder = oneLine(words(tag.values[0] ?? ''));
    // A date's and a number's length is their own (number.php and date.php read no maxlength).
    const max = Object.hasOwn(KIND_WORDS, plan.type) ? maxlengthOf(tag) : null;
    if (max !== null && max > w.maxLength[plan.type]) plan.notes.push(['cf7-option', W.maxlength(KIND_WORDS[plan.type], w.maxLength[plan.type])]);
    return plan;
  }
  if (b === 'select' || b === 'radio') {
    plan.policy = 'text';
    // checkbox.php: a radio button is always required (it has no "*").
    if (b === 'radio') plan.required = true;
    if (b === 'select' && option(tag, 'multiple')) plan.notes.push(['cf7-kind', W.multiple]);
    let values = tag.values;
    if (b === 'select' && option(tag, 'first_as_label')) {
      plan.first = oneLine(words(values[0] ?? ''));
      values = values.slice(1);
    }
    if (option(tag, 'free_text')) plan.notes.push(['cf7-option', W.freeText]);
    return withChoices(plan, tag, values, w, b);
  }
  if (b === 'checkbox') {
    const choices = choicesOf(tag.values);
    if (option(tag, 'free_text')) plan.notes.push(['cf7-option', W.freeText]);
    if (choices.length === 0) return { kind: 'drop', code: 'cf7-dropped', text: W.emptyCheckbox, consume: false };
    if (option(tag, 'exclusive') && choices.length > 1) {
      plan.policy = 'text';
      plan.notes.push(['cf7-kind', W.exclusive]);
      return withChoices(plan, tag, tag.values, w);
    }
    // Many choices: one group of check boxes, required as it was (forms.md §2.3), when they fit its
    // choices; else a check box each, as before there were groups (§2.2).
    if (choices.length > 1 && choices.length <= w.maxChoices && choices.every((c) => length(c) <= w.maxChoice)) {
      plan.policy = 'text';
      plan.type = 'checkboxes';
      plan.choices = choices;
      plan.count = 1;
      return plan;
    }
    plan.policy = 'option';
    plan.choices = choices;
    plan.count = choices.length;
    if (choices.length > 1) {
      plan.notes.push(['cf7-kind', W.split]);
      if (tag.star) plan.notes.push(['cf7-option', W.splitRequired]);
      plan.required = false;
    }
    return plan;
  }
  if (b === 'acceptance') {
    plan.policy = 'content';
    plan.required = !option(tag, 'optional');
    if (option(tag, 'invert')) plan.notes.push(['cf7-option', W.invert]);
    // acceptance.php: its words are what it encloses, else its first value.
    const content = tag.content !== null && trimWs(tag.content) !== '' ? tag.content : (tag.values[0] ?? '');
    plan.runs = runsOf(content);
    return plan;
  }
  return { kind: 'unknown' };
}

// A select field's (or radio buttons') choices, or one line when they cannot be one (too many, too
// long, none).
function withChoices(plan, tag, values, w, kind = 'select') {
  plan.count = 1;
  const choices = choicesOf(values);
  let why = null;
  if (optionValue(tag, 'data') !== null) why = W.dataChoices;
  else if (choices.length === 0) why = W.noChoices;
  else if (choices.length > w.maxChoices) why = W.manyChoices;
  else if (choices.some((c) => length(c) > w.maxChoice)) why = W.longChoice;
  if (why !== null) {
    plan.type = 'text';
    plan.notes.push(['cf7-kind', why]);
  } else {
    plan.type = kind;
    plan.choices = choices;
  }
  return plan;
}

// The fields a form's plans make, at most LIMITS-many: check boxes made a check box each become one
// line, from the last, until the fields fit (§2.2). They were split for choices no group or select
// takes (too many, too long): one line is what is left (D26; a select before there were groups).
function fitPlans(tags, max) {
  const count = () => tags.reduce((n, t) => n + (t.plan.kind === 'field' ? t.plan.count ?? 1 : 0), 0);
  for (let i = tags.length - 1; i >= 0 && count() > max; i--) {
    const p = tags[i].plan;
    if (p.kind !== 'field' || p.policy !== 'option' || p.count < 2) continue;
    const plan = { kind: 'field', policy: 'text', type: 'text', count: 1, required: tags[i].star, notes: p.notes.filter(([, t]) => t !== W.split && t !== W.splitRequired) };
    plan.notes.push(['cf7-kind', W.crowded]);
    tags[i].plan = plan;
  }
}

function convertOne(f, ctx) {
  const { w } = ctx;
  const props = isObject(own(f, 'properties')) ? own(f, 'properties') : {};
  const id = Number.isSafeInteger(own(f, 'id')) && own(f, 'id') >= 1 ? own(f, 'id') : null;
  const title = clean(asString(own(f, 'title')));
  const hash = typeof own(f, 'hash') === 'string' && /^[0-9a-f]{7,40}$/.test(own(f, 'hash')) ? own(f, 'hash') : null;
  let slug = asString(own(f, 'slug'));
  try {
    slug = decodeURIComponent(slug);
  } catch {
    // Kept as written.
  }
  const name = nameAmong(identFrom(slug, 'contact') ?? 'contact', ctx.formNames);
  ctx.formNames.add(name);
  const out = { id, hash, title, name, source: null, fields: [], report: [], rule: null, recipients: [], mail2: null, sentOk: null, members: false };
  const report = (code, text, more = {}) => out.report.push({ code, text, tag: null, name: null, field: null, ...more });

  // Read with or without the form (§2.7): who could send, the auto-reply, the messages.
  const settings = additionalSettings(own(props, 'additional_settings'));
  const isTrue = (k) => ['on', 'true', '1'].includes(settings.get(k));
  out.members = isTrue('subscribers_only');
  if (out.members) report('cf7-members', W.members, { strong: true });

  if (id === null || !isObject(f)) {
    report('cf7-unread', W.unreadable);
    return out;
  }
  if (ctx.ids.has(id)) {
    report('cf7-unread', W.sameId);
    return out;
  }
  ctx.ids.add(id);
  const template = asString(own(props, 'form'));
  if (template.length > LIMITS.formChars) {
    report('cf7-unread', W.big);
    return out;
  }
  const scanned = scanForm(template);
  if (scanned.over) {
    report('cf7-unread', W.big);
    return out;
  }
  for (const raw of scanned.literal) report('cf7-literal', W.literal(cut(oneLine(words(raw)), 100)));

  const paras = paragraphsOf(scanned.tokens);
  const tags = [];
  const collect = (nodes) => nodes.forEach((n) => (n.k === 'tag' ? tags.push(n) : n.k === 'label' ? collect(n.nodes) : null));
  paras.forEach(collect);
  for (const t of tags) t.plan = planOf(t, w);
  fitPlans(tags, ctx.maxFields);

  const children = [];
  const fields = []; // { node, tag }
  const taken = new Set();
  const byCf7 = new Map(); // Contact Form 7's name → { tag, names: [WebGenEngine's] }
  const over = [];
  let submits = 0;
  const reported = new Set();
  const once = (key, fn) => {
    if (!reported.has(key)) fn();
    reported.add(key);
  };
  const about = (tag, field = null) => ({ tag: tag.type, name: tag.rawName, field });
  const pushText = (runs) => {
    const t = textOf(runs, w);
    if (t === null) return;
    children.push(t.node);
    if (t.cut) report('cf7-cut', W.cutText);
  };
  const remember = (tag) => {
    if (tag.name === null) return null;
    let entry = byCf7.get(tag.name);
    if (!entry) {
      entry = { tag, names: [] };
      byCf7.set(tag.name, entry);
    }
    return entry;
  };
  const addField = (tag, fieldProps, base) => {
    if (fields.length >= ctx.maxFields) {
      over.push(tag.rawName ?? tag.type);
      return null;
    }
    const fieldName = nameAmong(base, taken);
    taken.add(fieldName);
    const node = w.E('Field', { ...fieldProps, name: fieldName });
    children.push(node);
    fields.push({ node, tag });
    remember(tag)?.names.push(fieldName);
    return fieldName;
  };
  // A heading of `max` characters at most; the report when it was cut.
  const heading = (s, required, tag) => {
    const h = headingOf(s, required);
    if (length(h) <= LIMITS.label) return h;
    report('cf7-cut', W.cutLabel, about(tag));
    return headingOf(cut(h, LIMITS.label), false);
  };

  for (const para of paras) {
    let pending = [];
    const flush = () => {
      pushText(pending);
      pending = [];
    };
    // A field's heading from the candidates in order (§2.3): [what, runs or words]; the pending words
    // are used up when they are the heading, else written before the field.
    const chooseHeading = (tag, plan, candidates) => {
      for (const [what, value] of candidates) {
        if (what === 'before') {
          const h = heading(plainOf(pending), plan.required, tag);
          pending = [];
          if (h !== '') return { h, what, runs: value };
          continue;
        }
        const h = heading(Array.isArray(value) ? plainOf(value) : value, plan.required, tag);
        if (h !== '') {
          if (what !== 'placeholder' && what !== 'first') flush();
          return { h, what, runs: Array.isArray(value) ? value : null };
        }
      }
      return null;
    };
    const place = (tag, groupRuns, nodes, idx) => {
      const plan = tag.plan;
      if (plan.kind === 'silent') return;
      if (plan.kind === 'unknown' || plan.kind === 'condition') {
        if (plan.kind === 'unknown') once(`unknown ${tag.base}`, () => report('cf7-dropped', W.unknown(tag.type), about(tag)));
        else once('condition', () => report('cf7-condition', W.condition, about(tag)));
        // What a tag of another plugin encloses is kept (§2.2).
        if (tag.content !== null) pending.push(...runsOf(tag.content));
        return;
      }
      if (plan.kind === 'drop') {
        let label = null;
        if (plan.consume) {
          label = plainOf(groupRuns && plainOf(groupRuns) !== '' ? groupRuns : pending);
          if (!(groupRuns && plainOf(groupRuns) !== '')) pending = [];
        }
        report(plan.code, plan.text, { ...about(tag), ...(plan.strong ? { strong: true } : {}), ...(label ? { label: cut(label, LIMITS.label) } : {}) });
        return;
      }
      if (plan.kind === 'submit') {
        flush();
        if (++submits > 1) {
          report('cf7-dropped', W.submitTwice, about(tag));
          return;
        }
        const s = cut(inPart(oneLine(words(tag.values[0] ?? ''))), LIMITS.submit).replace(/^ +| +$/g, '');
        children.push(w.E('Submit', {}, [T(s === '' ? SUBMIT_WORDS : s)]));
        return;
      }
      // A field.
      // A field past the 30th is not made, and is reported once for all (below).
      const notes = (fieldName) => fieldName !== null && plan.notes.forEach(([code, text]) => report(code, text, about(tag, fieldName)));
      if (plan.policy === 'option') {
        flush();
        const base = identFrom(tag.rawName);
        const many = plan.choices.length > 1;
        let first = null;
        plan.choices.forEach((choice, i) => {
          const label = heading(choice, false, tag);
          const tail = `-${i + 1}`;
          const b = many ? (base === null ? null : `${base.slice(0, NAME_MAX - tail.length).replace(/-+$/, '')}${tail}`) : base ?? fieldNameBase({ type: 'checkbox', label });
          const fieldName = addField(tag, { type: 'checkbox', label, required: plan.required ? 'true' : null }, b);
          first ??= fieldName;
        });
        notes(first);
        return;
      }
      const autocomplete = (optionValue(tag, 'autocomplete') ?? '').toLowerCase().split('|').filter((x) => x !== '').at(-1);
      if (plan.policy === 'content') {
        // acceptance: its words, else the <label>'s, the words before it, the words after it.
        const after = [];
        for (let k = idx + 1; k < nodes.length && (nodes[k].k === 'run' || nodes[k].k === 'br'); k++) after.push(nodes[k]);
        const chosen = chooseHeading(tag, plan, [['content', plan.runs], ['label', groupRuns ?? []], ['before', pending], ['after', after]]);
        if (chosen?.what === 'after') after.forEach((n) => (n.used = true));
        // Words with a link are written before the check box, links and all (§2.2).
        if (chosen?.runs?.some((r) => r.k === 'run' && r.href !== null)) pushText(chosen.runs);
        const label = chosen?.h ?? noLabel(tag);
        notes(addField(tag, { type: 'checkbox', label, required: plan.required ? 'true' : null }, identFrom(tag.rawName) ?? fieldNameBase({ type: 'checkbox', label })));
        return;
      }
      const chosen = chooseHeading(tag, plan, [['label', groupRuns ?? []], ['before', pending], ['first', plan.first ?? ''], ['placeholder', plan.placeholder ?? '']]);
      const label = chosen?.h ?? noLabel(tag);
      const hint = chosen?.what !== 'placeholder' && plan.placeholder ? cut(plan.placeholder, LIMITS.hint) : null;
      const fieldProps = {
        type: plan.type, label, required: plan.required ? 'true' : null,
        autocomplete: fieldAttrShown(plan.type, 'autocomplete') && w.autocompletes.has(autocomplete) ? autocomplete : null,
        options: fieldAttrShown(plan.type, 'options') ? plan.choices.join('|') : null, hint,
        min: plan.range?.min ?? null, max: plan.range?.max ?? null, step: plan.range?.step ?? null,
      };
      notes(addField(tag, fieldProps, identFrom(tag.rawName) ?? fieldNameBase(fieldProps)));
    };
    const noLabel = (tag) => {
      const h = cut(tag.rawName ?? tag.type, LIMITS.label);
      report('cf7-label', W.noLabel(h), about(tag));
      return h;
    };
    const takesLabel = (n) => n.k === 'tag' && ((n.plan.kind === 'field' && n.plan.policy !== 'option') || (n.plan.kind === 'drop' && n.plan.consume));
    const walk = (nodes, groupRuns) => {
      let left = groupRuns;
      nodes.forEach((n, idx) => {
        if (n.k === 'run' || n.k === 'br') {
          if (!n.used && groupRuns === null) pending.push(n);
        } else if (n.k === 'label') {
          walk(n.nodes, n.nodes.some(takesLabel) ? n.nodes.filter((x) => x.k === 'run' || x.k === 'br') : null);
        } else if (n.k === 'tag') {
          let mine = null;
          if (left !== null && takesLabel(n)) {
            mine = left;
            left = [];
          }
          place(n, mine, nodes, idx);
        }
      });
    };
    walk(para, null);
    flush();
  }

  // What publishing would refuse (§2.8, Forms::publishProblem): said now, the form made all the same.
  if (over.length > 0) report('cf7-publish', W.tooManyFields(cut(over.join('、'), 200)));
  if (submits === 0) {
    children.push(w.E('Submit', {}, [T(SUBMIT_WORDS)]));
    report('cf7-publish', W.noSubmit);
  }
  if (fields.length === 0) report('cf7-publish', W.noFields);
  const most = fields.reduce((sum, { node }) => {
    const p = node.props;
    const lengths = fieldAttrShown(p.type, 'options') ? p.options.split('|').map(length) : [];
    if (p.type === 'select' || p.type === 'radio') return sum + Math.max(...lengths);
    // Every choice of a group, one to a line.
    if (p.type === 'checkboxes') return sum + lengths.reduce((a, b) => a + b, 0) + lengths.length - 1;
    if (p.type === 'number' && (p.min != null || p.max != null || p.step != null)) return sum + RANGE_LENGTH;
    return sum + (p.type === 'checkbox' ? 2 : w.maxLength[p.type]);
  }, 0);
  if (most > ctx.maxTotal) report('cf7-publish', W.tooLong);

  const shownTitle = cut(oneLine(title), LIMITS.title).replace(SPACE_END, '');
  const form = w.E('Form', { name, 'aria-label': shownTitle === '' ? null : shownTitle }, children);
  const parts = (n) => (n.type === 'text' ? 0 : 1 + (n.children ?? []).reduce((sum, c) => sum + parts(c), 0));
  if (parts(form) > LIMITS.parts) {
    report('cf7-unread', W.bigSource);
    return out;
  }
  const source = w.write(form);
  if (new TextEncoder().encode(source).length > LIMITS.sourceBytes) {
    report('cf7-unread', W.bigSource);
    return out;
  }
  const problem = w.check(source);
  if (problem !== null) {
    report('cf7-unread', W.roundTrip(problem));
    return out;
  }
  out.source = source;
  out.fields = fields.map(({ node, tag }) => ({
    name: node.props.name, type: node.props.type, label: node.props.label, required: node.props.required === 'true', tag: tag.type, from: tag.rawName,
  }));
  readMail(props, out, { byCf7, fields: out.fields, report, title: shownTitle, ruleIds: ctx.ruleIds, isTrue });
  return out;
}

// ------------------------------------------------------------ the mail (§2.6, §2.7)

// contact-form.php's additional_setting(): "name: value" lines, the first of each name.
function additionalSettings(text) {
  const out = new Map();
  if (typeof text !== 'string' || text.length > LIMITS.mailChars) return out;
  for (const line of text.split('\n')) {
    const m = /^([a-zA-Z0-9_]+)[\t ]*:(.*)$/.exec(line);
    if (m && !out.has(m[1])) out.set(m[1], m[2].trim());
  }
  return out;
}

// mail.php's mail-tags: [name] and [name "value"…], spaces and tabs allowed inside the brackets.
const MAIL_TAG = /\[[\t ]*([a-zA-Z_][0-9a-zA-Z:._-]*)((?:[\t ]+"[^"]*"|[\t ]+'[^']*')*)[\t ]*\]/g;
// The form field a mail-tag names (mail-tag.php: _raw_ and _format_ before it, "." read as "_").
const fieldOf = (tagname) => tagname.replace(/^_(?:raw|format)_/, '').trim().replace(/\./g, '_');
const tagsIn = (s) => [...s.matchAll(MAIL_TAG)].map((m) => m[1]);
const ADMIN = /^\[[\t ]*_site_admin_email[\t ]*\]$/;

/**
 * One recipient of To, Cc or Bcc: { kind: 'address', address } (written out whole, and an address the
 * server sends to), 'admin' ([_site_admin_email]: no address in the export), 'input' or 'pipe' (made
 * from what is sent: never a candidate), 'special' (another of Contact Form 7's own tags) or 'invalid'.
 */
export function classifyRecipient(item, byCf7) {
  const t = item.trim();
  const m = /<([^<>]*)>[ \t]*$/.exec(t);
  const inner = m ? m[1].trim() : t;
  if (ADMIN.test(inner)) return { kind: 'admin' };
  const names = t.includes('[') ? tagsIn(t) : [];
  if (names.length > 0) {
    const fields = names.map((n) => byCf7.get(fieldOf(n))).filter(Boolean);
    if (fields.some((e) => e.tag.pipes)) return { kind: 'pipe', tag: cut(t, 100) };
    // Any tag not of Contact Form 7's own ("_…") is a field's, even one the form does not have now.
    if (fields.length > 0 || names.some((n) => !n.startsWith('_'))) return { kind: 'input', tag: cut(t, 100) };
    return { kind: 'special', tag: cut(t, 100) };
  }
  // Only what is written out whole, and only an address the server sends to.
  if (t.includes('[') || t.includes(']')) return { kind: 'invalid', address: cut(inner, 100) };
  return validAddress(inner) ? { kind: 'address', address: inner } : { kind: 'invalid', address: cut(inner, 100) };
}

// Quotes and brackets with nothing but white space between them (what a tag taken out leaves).
const PAIRS = new RegExp(['""', "''", '「」', '『』', '()', '（）', '[]', '［］', '【】', '<>', '〈〉', '《》', '“”', '‘’']
  .map((p) => [...p].map((c) => c.replace(/[()[\]]/, '\\$&')).join(`${SP}*`)).join('|'), 'g');
const EDGE_MARKS = new RegExp(`^[ ${WIDE_SPACE}\\-–—:：|｜/／・,，、.。]+|[ ${WIDE_SPACE}\\-–—:：|｜/／・,，、]+$`, 'g');

/**
 * A rule's subject from Contact Form 7's (§2.6): its tags taken out ([_site_title] too: WebGenEngine
 * puts 【site】 first), quotes and brackets left empty taken out, the rest one line. { subject, fixed }:
 * `fixed` when words are left; else the subject is "フォーム「title」の送信". The export's words keep
 * nothing that turns or hides the words around them, and 「」 become 『』 (plainLabel, as a classic
 * theme's sidebar's name; the review of D2c, low-2): the subject is the site's notices'.
 */
export function ruleSubject(subject, title) {
  let s = oneLine(plainLabel(clean(subject)).replace(MAIL_TAG, ' '));
  for (let k = 0; k < 16; k++) {
    const next = s.replace(PAIRS, '');
    if (next === s) break;
    s = next;
  }
  s = oneLine(s).replace(EDGE_MARKS, '');
  if (/[\p{L}\p{N}]/u.test(s)) return { subject: cut(s, MAX_SUBJECT).replace(SPACE_END, ''), fixed: true };
  // (「フォーム「」の送信」 is 9 characters.)
  return { subject: `フォーム「${cut(plainLabel(title), MAX_SUBJECT - 9).replace(SPACE_END, '')}」の送信`, fixed: false };
}

function readMail(props, out, { byCf7, fields, report, title, ruleIds, isTrue }) {
  const mail = own(props, 'mail');
  const str = (o, k) => {
    const v = own(o, k);
    if (typeof v !== 'string') return '';
    return v.length > LIMITS.mailChars ? null : v;
  };
  if (isObject(mail) && own(mail, 'active') !== false) {
    if (isTrue('demo_mode') || isTrue('skip_mail')) {
      report('cf7-mail', W.noMail);
    } else {
      const strings = ['recipient', 'subject', 'body', 'additional_headers'].map((k) => str(mail, k));
      if (strings.includes(null)) {
        report('cf7-mail', W.mailLong);
      } else {
        const [recipient, subject, body, headers] = strings;
        report('cf7-mail', W.sender);
        readRecipients(recipient, headers, out, { byCf7, fields, report });
        if (typeof own(mail, 'attachments') === 'string' && own(mail, 'attachments').trim() !== '') report('cf7-mail', W.attachments);
        if (own(mail, 'use_html') === true) report('cf7-mail', W.html);
        out.rule = ruleOf(subject, body, out, { byCf7, fields, report, title, ruleIds });
      }
    }
  }
  const mail2 = own(props, 'mail_2');
  if (isObject(mail2) && own(mail2, 'active') === true) {
    report('cf7-mail2', W.mail2);
    out.mail2 = { subject: cut(clean(asString(own(mail2, 'subject'))), LIMITS.shown), body: cut(clean(asString(own(mail2, 'body'))), LIMITS.shown) };
  }
  const messages = own(props, 'messages');
  if (isObject(messages) && Object.keys(messages).some((k) => typeof messages[k] === 'string')) {
    report('cf7-messages', W.messages);
    const ok = own(messages, 'mail_sent_ok');
    out.sentOk = typeof ok === 'string' ? cut(clean(ok), LIMITS.shown) : null;
  }
}

function readRecipients(recipient, headers, out, { byCf7, fields, report }) {
  const items = recipient.split(',').map((x) => ['to', x]);
  for (const line of headers.split('\n')) {
    const m = /^[ \t]*([A-Za-z][A-Za-z0-9-]*)[ \t]*:(.*)$/.exec(line);
    if (!m) continue;
    const header = m[1].toLowerCase();
    const value = m[2].trim();
    if (header === 'cc' || header === 'bcc') {
      items.push(...value.split(',').map((x) => [header, x]));
    } else if (header === 'reply-to') {
      // WebGenEngine makes it from the first e-mail field (mail.md §4.4): said when another was named.
      const first = fields.find((f) => f.type === 'email');
      const named = /^\[[\t ]*([a-zA-Z_][0-9a-zA-Z:._-]*)[\t ]*\]$/.exec(value);
      const same = named && first && first.from !== null && fieldOf(named[1]) === first.from.replace(/\./g, '_');
      if (value !== '' && !same) report('cf7-mail', W.replyTo(cut(oneLine(clean(value)), 100)));
    } else {
      report('cf7-mail', W.header(cut(m[1], 50)));
    }
  }
  const seen = new Set();
  const said = new Set();
  const once = (text) => {
    if (!said.has(text)) report('cf7-mail', text);
    said.add(text);
  };
  let count = 0;
  for (const [via, item] of items) {
    if (item.trim() === '') continue;
    if (++count > LIMITS.addresses) {
      report('cf7-mail', W.manyAddresses);
      break;
    }
    const r = classifyRecipient(clean(item), byCf7);
    if (r.kind === 'address' || r.kind === 'admin') {
      const key = r.kind === 'admin' ? '\n' : r.address.toLowerCase();
      if (seen.has(key)) continue;
      seen.add(key);
      out.recipients.push({ kind: r.kind, address: r.address ?? null, via });
    } else if (r.kind === 'invalid') {
      once(W.invalid(r.address));
    } else {
      once(W[r.kind](r.tag));
    }
  }
}

function ruleOf(subject, body, out, { byCf7, fields, report, title, ruleIds }) {
  if (fields.length === 0) return null;
  // The title as the label and the subject say it (plainLabel); the form's name when nothing is left.
  const shown = plainLabel(title) || out.name;
  const sub = ruleSubject(subject, shown);
  if (tagsIn(subject).some((n) => byCf7.has(fieldOf(n)) || !n.startsWith('_'))) report('cf7-mail', W.subjectFields);
  const named = new Set();
  for (const n of tagsIn(body)) for (const x of byCf7.get(fieldOf(n))?.names ?? []) named.add(x);
  const inBody = fields.map((f) => f.name).filter((x) => named.has(x));
  const notify = { action: 'notify', subject: sub.subject };
  if (inBody.length !== fields.length) notify.fields = inBody;
  const base = `wp-${out.name}`.slice(0, NAME_MAX).replace(/-+$/, '');
  const id = nameAmong(base, ruleIds);
  const label = `${cut(shown, MAX_LABEL - 3).replace(SPACE_END, '')}の通知`;
  const rule = { id, label, enabled: true, on: { form: out.name }, do: [notify] };
  if (checkRules({ version: 1, rules: [rule] }) !== null) {
    report('cf7-mail', W.rulesRefused);
    return null;
  }
  ruleIds.add(id);
  return { rule, checked: sub.fixed };
}

// ------------------------------------------------------------ all the forms

/**
 * plugins/cf7.json (as checkExport read it) converted. opts: schema (schema.json).
 *
 * Returns { ok: true, forms, skipped, recipients } or { ok: false, code, why }:
 *   - forms: per form, in order (LIMITS.forms at most): { id, hash (null unless 7–40 hex digits),
 *     title, name (the form's name, before the server makes it its own), source (null when not made),
 *     fields: [{ name, type, label, required, tag, from }], report: [{ code, text, tag, name, field,
 *     strong?, label? }], rule ({ rule, checked } or null), recipients: [{ kind: 'address' | 'admin',
 *     address, via }], mail2 ({ subject, body } or null), sentOk, members };
 *   - skipped: the forms past LIMITS.forms, [{ id, title }];
 *   - recipients: the candidates of all forms, each once ({ kind, address, forms: [id], checked: false }).
 * Only toImport(result) goes to the server.
 */
export function convertCf7(cf7, { schema } = {}) {
  if (!schema) throw new Error('convertCf7 needs the schema');
  const list = own(cf7, 'forms');
  if (!Array.isArray(list)) return { ok: false, code: 'shape', why: 'Contact Form 7 のフォームを読めません。' };
  const w = makeWriter(schema);
  const ctx = { w, formNames: new Set(), ruleIds: new Set(), ids: new Set(), maxFields: LIMITS.fields, maxTotal: LIMITS.total };
  const forms = [];
  const skipped = [];
  list.forEach((f, i) => {
    if (i < LIMITS.forms) forms.push(convertOne(f, ctx));
    else skipped.push({ id: Number.isSafeInteger(own(f, 'id')) ? own(f, 'id') : null, title: clean(asString(own(f, 'title'))) });
  });
  const merged = new Map();
  for (const f of forms) {
    for (const r of f.recipients) {
      const key = r.kind === 'admin' ? '\n' : r.address.toLowerCase();
      if (!merged.has(key)) merged.set(key, { kind: r.kind, address: r.address, forms: [], checked: false });
      if (!merged.get(key).forms.includes(f.id)) merged.get(key).forms.push(f.id);
    }
  }
  return { ok: true, forms, skipped, recipients: [...merged.values()] };
}

/** What the import sends to the server (§2.1, §5): the forms made, { id, hash, title, name, source }. */
export function toImport(result) {
  if (!result?.ok) return [];
  return result.forms.filter((f) => f.source !== null && f.id !== null).map((f) => ({ id: f.id, hash: f.hash, title: f.title, name: f.name, source: f.source }));
}
