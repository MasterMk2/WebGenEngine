// The words a page still has from the editor's patterns and the site's starting pages, to be written
// over (patterns.md §4.1, v1's D18): said before it is published, never refused (one may mean to write
// "〇〇"). Apart from the DOM so that node tests it.
//
// Two kinds are found (decided by recommendation, patterns.md §4.1):
// - a block whose words are, as a whole, one of the sentences the editor writes there to be replaced
//   (「…を書きます」), as the patterns, the starting pages, the header and footer write them now: read
//   from what they write, so a sentence changed there is found as it is;
// - a number left to fill in: 〇 before a unit (「〇〇円」「〇時」「〇曜日」「〇〇駅」…) and the postal
//   code 「000-0000」 standing alone (not inside a longer number).

import { joinSections, PATTERNS, patternSource, sections } from './patterns.mjs';
import { footerSource, headerSource, KINDS, pagesOf, pageSource } from './starter-core.mjs';
import { FOOTER, HEADER, partTemplate, postTemplate } from './posts-core.mjs';
import { words } from './words.mjs';

// 〇 (one or more, with the separators a price is written with) before a unit; 000-0000 as a whole.
const NUMBER = /〇[〇,，.．]*\s?(?:円|時|分|秒|曜|回|席|台|年|月|日|駅|名|人|件|歳|才|階|号|番|割|%|％)/u;
const POSTAL = /(?<![0-9０-９])000-0000(?![0-9０-９])/u;

const decode = (s) => s.replace(/&quot;/g, '"').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
const oneLine = (s) => String(s ?? '').replace(/\s+/g, ' ').trim();

let sentences = null;

/**
 * The sentences the editor writes to be replaced (「…を書きます」), as its patterns, the site's starting
 * pages of each kind, the header and footer and a new page's first contents write them now, each on
 * one line. Read once.
 */
export function placeholderSentences() {
  if (sentences !== null) return sentences;
  const sources = [];
  const tryPush = (make) => {
    try {
      sources.push(make());
    } catch {
      // A builder that cannot be run here: its sentences are not known (the numbers still are).
    }
  };
  for (const p of PATTERNS) tryPush(() => patternSource(p.id));
  // Each section with its own words (the patterns and the starting pages give some of them theirs).
  for (const make of Object.values(sections)) tryPush(() => joinSections([make({})]));
  for (const k of KINDS) {
    const pages = pagesOf(k.id);
    for (const forms of [true, false]) {
      const ctx = { kind: k.id, siteName: '', blog: true, forms, year: 2026, links: Object.fromEntries(pages.map((p) => [p.key, '/'])) };
      for (const page of pages) tryPush(() => pageSource(ctx, page));
      tryPush(() => headerSource(ctx));
      tryPush(() => footerSource(ctx));
    }
  }
  tryPush(() => postTemplate(''));
  tryPush(() => partTemplate(HEADER, ''));
  tryPush(() => partTemplate(FOOTER, ''));
  const out = new Set();
  for (const s of sources) {
    for (const m of s.matchAll(/[^<>"]*書きます[^<>"]*/gu)) {
      const words = oneLine(decode(m[0]));
      if (words !== '') out.add(words);
    }
  }
  sentences = out;
  return out;
}

/** Whether `words` (a block's, on one line) are placeholder words: one of the sentences as a whole, or a number left to fill in. */
export function isPlaceholderWords(words) {
  const one = oneLine(words);
  return one !== '' && (placeholderSentences().has(one) || NUMBER.test(one) || POSTAL.test(one));
}

const wordsOf = (node) => (node.type === 'text' ? node.value : (node.children ?? []).map(wordsOf).join(''));

/**
 * The blocks of a page (the tree of the source format, as JSON or as read) whose words are placeholder
 * words, and the questions of the disclosures (a FAQ's 「質問を書きます（例：…）」): each as { path, words }
 * (its words on one line), in the page's order. Only blocks of words are read (a paragraph, a heading,
 * a cell, an item, a button…): the words of a block are read whole.
 */
export function placeholderTextsIn(doc, textTypes) {
  const found = [];
  const walk = (node, path) => (node.children ?? []).forEach((c, i) => {
    if (!c || c.type === 'text' || c.type === 'comment') return;
    const at = [...path, i];
    if (typeof c.props?.summary === 'string' && isPlaceholderWords(c.props.summary)) found.push({ path: at, words: oneLine(c.props.summary) });
    if (textTypes.has(c.type)) {
      const words = wordsOf(c);
      if (isPlaceholderWords(words)) found.push({ path: at, words: oneLine(words) });
      return;
    }
    walk(c, at);
  });
  walk(doc, []);
  return found;
}

const head = (words, max = 20) => {
  const chars = [...words];
  return chars.length > max ? `${chars.slice(0, max).join('')}…` : words;
};

/**
 * What the editor asks before it publishes with placeholder words left (`what`: 公開, 予約, 公開を依頼):
 * how many, the first, whether to go on, and what 「キャンセル」 does.
 */
export function placeholderTextWords(found, what = words('editor-aux.placeholder.publish')) {
  const n = found.length;
  const first = head(found[0].words);
  return n === 1
    ? words('editor-aux.placeholder.text-ask.one', { first, what })
    : words('editor-aux.placeholder.text-ask.many', { count: n, first, what });
}

/** What the editor says once it chose the `i`th of them (from 0). */
export function placeholderChosenWords(found, i) {
  const rest = found.length - i - 1;
  const first = head(found[i].words);
  return rest > 0
    ? words('editor-aux.placeholder.chosen.more', { first, count: rest })
    : words('editor-aux.placeholder.chosen.only', { first });
}
