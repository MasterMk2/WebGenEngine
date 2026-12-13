// Requests to publish (docs/design/review.md), the parts that need no page: a note as the server
// keeps it, the lines that changed between two versions, and the words for a request's state.
// review.mjs draws them; the tests run here in node. The words are in the tables
// (words/<language>/review.json, docs/design/admin-english.md).

import { decode, decodeTr } from './data-core.mjs';
import { words } from './words.mjs';

// Sentences one after another: nothing between them in Japanese, a space in English.
const sentences = (list) => list.filter(Boolean).join(words('common.sentence.separator'));

/**
 * Whether the server answered GET /api/reviews: it has requests to publish, and a front in front of
 * it relays their ways. Otherwise (a front that does not, review.md §6) nothing of them is offered.
 */
export function reviewsAnswered(res) {
  return res?.ok === true && Array.isArray(res.reviews);
}

/** Whether a publish refused offers to ask instead: refused for the right to publish, where requests are answered. */
export function offersAsk(res, answered) {
  return answered === true && res?.reason === 'forbidden';
}

/** A note's and a reason's characters at most (Reviews::MAX_TEXT). */
export const MAX_TEXT = 200;

/**
 * A note or a reason as the server keeps it (Reviews::text): one line, runs of spaces and line ends
 * made one space, at most 200 characters. Null when it cannot be one, or is empty and `required`.
 */
export function cleanText(value, required = false) {
  if (typeof value !== 'string') return null;
  const text = value.replace(/\s+/gu, ' ').trim();
  // eslint-disable-next-line no-control-regex
  if (/[\u0000-\u001f\u007f]/.test(text) || [...text].length > MAX_TEXT || (required && text === '')) return null;
  return text;
}

// A source's lines; the line end at its end makes no line of its own.
const linesOf = (source) => (source === '' ? [] : source.replace(/\n$/, '').split('\n'));

/**
 * The lines of `after` against `before`: [{ kind: 'same' | 'del' | 'add', text }], lines taken out
 * before lines put in where both happen. The lines both start and end with are set aside first; the
 * rest is compared line by line (the longest common lines). When that would take more than
 * `maxCells` steps (a page of thousands of lines rewritten), the rest is shown taken out and put in whole.
 */
export function lineDiff(before, after, maxCells = 4_000_000) {
  const a = linesOf(before);
  const b = linesOf(after);
  let start = 0;
  while (start < a.length && start < b.length && a[start] === b[start]) start++;
  let endA = a.length;
  let endB = b.length;
  while (endA > start && endB > start && a[endA - 1] === b[endB - 1]) {
    endA--;
    endB--;
  }
  const out = a.slice(0, start).map((text) => ({ kind: 'same', text }));
  const n = endA - start;
  const m = endB - start;
  if (n * m > maxCells) {
    for (let i = start; i < endA; i++) out.push({ kind: 'del', text: a[i] });
    for (let j = start; j < endB; j++) out.push({ kind: 'add', text: b[j] });
  } else {
    // t[i][j]: the most lines a[i..] and b[j..] (of the rest) have in common, kept in one array.
    const w = m + 1;
    const t = new Uint32Array((n + 1) * w);
    for (let i = n - 1; i >= 0; i--) {
      for (let j = m - 1; j >= 0; j--) {
        t[i * w + j] = a[start + i] === b[start + j] ? t[(i + 1) * w + j + 1] + 1 : Math.max(t[(i + 1) * w + j], t[i * w + j + 1]);
      }
    }
    let i = 0;
    let j = 0;
    while (i < n && j < m) {
      if (a[start + i] === b[start + j]) {
        out.push({ kind: 'same', text: a[start + i] });
        i++;
        j++;
      } else if (t[(i + 1) * w + j] >= t[i * w + j + 1]) {
        out.push({ kind: 'del', text: a[start + i] });
        i++;
      } else {
        out.push({ kind: 'add', text: b[start + j] });
        j++;
      }
    }
    for (; i < n; i++) out.push({ kind: 'del', text: a[start + i] });
    for (; j < m; j++) out.push({ kind: 'add', text: b[start + j] });
  }
  for (let i = endA; i < a.length; i++) out.push({ kind: 'same', text: a[i] });
  return out;
}

/**
 * The diff with the unchanged lines far from any change folded: each run of them keeps `context`
 * lines next to a change and becomes { kind: 'fold', lines } for the rest (shown when opened).
 * A run is folded only when that hides more than one line.
 */
export function foldDiff(lines, context = 3) {
  const out = [];
  let i = 0;
  while (i < lines.length) {
    if (lines[i].kind !== 'same') {
      out.push(lines[i++]);
      continue;
    }
    let end = i;
    while (end < lines.length && lines[end].kind === 'same') end++;
    const keepBefore = i === 0 ? 0 : context;
    const keepAfter = end === lines.length ? 0 : context;
    const hidden = end - i - keepBefore - keepAfter;
    if (hidden > 1) {
      out.push(...lines.slice(i, i + keepBefore));
      out.push({ kind: 'fold', lines: lines.slice(i + keepBefore, end - keepAfter) });
      out.push(...lines.slice(end - keepAfter, end));
    } else {
      out.push(...lines.slice(i, end));
    }
    i = end;
  }
  return out;
}

/** How many lines were taken out and put in. */
export function countChanges(lines) {
  return { del: lines.filter((l) => l.kind === 'del').length, add: lines.filter((l) => l.kind === 'add').length };
}

/** The open requests, oldest first: what waits for an editor. */
export function waiting(reviews) {
  return reviews.filter((r) => r.state === 'open').sort((x, y) => x.at - y.at);
}

/** The requests whose writer should look at them: their own, waiting or sent back. */
export function ownToSee(reviews) {
  return reviews.filter((r) => r.mine && (r.state === 'open' || r.state === 'rejected')).sort((x, y) => y.at - x.at);
}

/** What a request says in its page's row of the list: { text, tone }, or null (taken back). */
export function markOf(review) {
  if (!review) return null;
  if (review.state === 'open') return { text: words(review.changed ? 'review.mark.open-changed' : 'review.mark.open'), tone: 'waiting' };
  if (review.state === 'rejected') return { text: words('review.mark.rejected'), tone: 'rejected' };
  if (review.state === 'published') return { text: words('review.mark.published'), tone: 'done' };
  return null;
}

/** "名前、日時" for who did something when; a name not known is left out. */
export function whoWhen(name, at, when) {
  return [name, when(at)].filter(Boolean).join(words('common.list.separator'));
}

/**
 * The line about a page's request in the editor: { text, tone }, or null. It is told to the one who
 * asked (`review.mine`), else to one who may publish (`canPublish`: an editor, or not known behind a
 * front), else to another writer. `when` formats a time.
 */
export function barWords(review, { canPublish, when }) {
  if (!review) return null;
  const note = review.note ? words('review.bar.note', { note: review.note }) : '';
  if (review.state === 'open' && !review.mine) {
    const next = words(canPublish ? 'review.bar.next-publisher' : 'review.bar.next-writer');
    return {
      text: sentences([words('review.bar.asked', { who: whoWhen(review.by, review.at, when) }), note, review.changed ? words('review.bar.changed') : '', next]),
      tone: 'waiting',
    };
  }
  if (review.state === 'open') {
    return { text: words(review.changed ? 'review.bar.mine-changed' : 'review.bar.mine', { at: when(review.at) }), tone: 'waiting' };
  }
  if (review.state === 'rejected') {
    const who = whoWhen(review.decidedBy, review.decidedAt, when);
    return { text: words(review.mine ? 'review.bar.rejected-mine' : 'review.bar.rejected', { who, reason: review.reason }), tone: 'rejected' };
  }
  if (review.state === 'published') {
    const who = whoWhen(review.decidedBy, review.decidedAt, when);
    return { text: words(review.asRequested ? 'review.bar.published' : 'review.bar.published-other', { who }), tone: 'done' };
  }
  return null;
}

/** What the request's window says of its Html that goes out as written (rendering.md §7.23.5): n of them. */
export function rawHtmlWords(n) {
  return words('review.raw-html', { count: n });
}

/**
 * The page's settings as the window that publishes a request shows them (review.md §5): its title, its
 * address (a site's page), its description, its title for search results and whether search engines
 * show it, each { label, value, note?, tone? }. `page` is its row of GET /api/pages (undefined: not
 * there, nothing said); `first` whether it has never been published (or is not now); `address` makes a
 * path an address. A published page's title, description and the two for search engines are those on
 * the site (saving them writes the site at once, and only those who publish may then), so only the
 * address may differ: it moves when published, said against the one on the site. "Not shown" is
 * marked `warn`, for it takes the page out of search results.
 *
 * @param {{title?: string, description?: string, path?: string, livePath?: string|null, seoTitle?: string, noindex?: boolean}|undefined} page
 * @param {{first: boolean, address: (path: string) => string}} how
 * @returns {{label: string, value: string, note?: string, tone?: string}[]}
 */
export function settingsLines(page, { first, address }) {
  if (!page) return [];
  const lines = [{ label: words('review.setting.title'), value: page.title || words('review.no-title') }];
  if (typeof page.path === 'string') {
    const moving = !first && typeof page.livePath === 'string' && page.livePath !== page.path;
    lines.push(moving
      ? { label: words('review.setting.address'), value: address(page.path), note: words('review.setting.address-moving', { address: address(page.livePath) }), tone: 'changed' }
      : { label: words('review.setting.address'), value: address(page.path) });
  }
  lines.push({ label: words('review.setting.description'), value: page.description || words('review.none') });
  lines.push({ label: words('review.setting.seo-title'), value: page.seoTitle || words('review.setting.seo-title-none') });
  // Named as the editor's panel heads them (「検索エンジンでの表示」), so that neither says "not ... no".
  lines.push(page.noindex === true
    ? { label: words('review.setting.search'), value: words('review.setting.noindex'), note: words('review.setting.noindex-note'), tone: 'warn' }
    : { label: words('review.setting.search'), value: words('review.setting.shown') });
  return lines;
}

const emptyValue = (v) => v === '' || v === null || v === undefined;

// A field's value in words: "なし" when empty, a picture as "画像あり" (drawn beside it), a reference as
// the title of the thing it points to where known.
function valueWords(field, v, refTitle) {
  if (emptyValue(v)) return words('review.none');
  if (field.type === 'image') return words('review.value.image');
  if (field.type === 'ref') return refTitle(field.to, String(v)) ?? `#${v}`;
  return String(v);
}

/**
 * A thing of a data type as the window that publishes a request shows it (review.md §5): its fields in
 * the declared order, then its translated fields in each language either version has one in (i18n.md §6,
 * named "名前（English）"), each { label, value, image?, note?, tone? }. `live` is the content on the site
 * (null: not published), `asked` the content asked for. A field whose value would change is marked
 * `changed`, the value on the site said in words. `langName` names a language; `refTitle(type, key)`
 * the title of the thing a reference points to, or null where not known.
 *
 * @param {{fields: {name: string, label: string, type: string, to?: string, translate?: boolean}[]}} type
 * @param {string|null} live
 * @param {string} asked
 * @param {{langName?: (lang: string) => string, refTitle?: (type: string, key: string) => string|null}} [how]
 * @returns {{label: string, value: string, image?: string, note?: string, tone?: string}[]}
 */
export function entryLines(type, live, asked, { langName = (lang) => lang, refTitle = () => null } = {}) {
  const now = decode(asked) ?? {};
  const before = live === null ? null : decode(live) ?? {};
  const trNow = decodeTr(asked);
  const trBefore = live === null ? {} : decodeTr(live);
  const line = (field, label, value, old) => {
    const out = { label, value: valueWords(field, value, refTitle), ...(field.type === 'image' && !emptyValue(value) ? { image: String(value) } : {}) };
    if (before === null || (emptyValue(value) && emptyValue(old)) || value === old) return out;
    const note = emptyValue(old) ? words('review.entry.was-empty')
      : field.type === 'image' && !emptyValue(value) ? words('review.entry.was-other-image')
        : words('review.entry.was', { value: valueWords(field, old, refTitle) });
    return { ...out, note, tone: 'changed' };
  };
  const lines = type.fields.map((f) => line(f, f.label, now[f.name], before?.[f.name]));
  const langs = [...new Set([...Object.keys(trBefore), ...Object.keys(trNow)])].sort();
  for (const lang of langs) {
    for (const f of type.fields) {
      if (f.translate === true) lines.push(line(f, words('review.entry.translated', { label: f.label, lang: langName(lang) }), trNow[lang]?.[f.name], trBefore[lang]?.[f.name]));
    }
  }
  return lines;
}

/** What the window says above a thing's fields: how many would change, or null for a first publish. */
export function entrySummary(lines, first) {
  if (first) return null;
  const n = lines.filter((l) => l.tone === 'changed').length;
  return n === 0 ? words('review.no-change') : words('review.entry.changed', { count: n });
}

/**
 * What the window that publishes a thing's request says when the server refuses it for a required field
 * left empty (409 incomplete: the field was made required after the request, review.md §4.7). `label` is
 * the field's name. (The writer asking is told in the thing's form, as 「公開」 tells it.)
 */
export function incompleteWords(label) {
  return words('review.incomplete', { label });
}

/**
 * What the window that asks to publish says of the two for search engines, where set (review.md §5): the
 * writer sees what the editor will. `settings` is { noindex, seoTitle? } as the editor's panel sends
 * them (null: a page without them, a part); null when neither is set.
 */
export function askSearchNote(settings) {
  const title = typeof settings?.seoTitle === 'string' && settings.seoTitle !== '' ? words('review.ask.seo-title', { title: settings.seoTitle }) : '';
  const hidden = settings?.noindex === true ? words('review.ask.noindex') : '';
  return sentences([title, hidden]) || null;
}

/** What the writer's button says: ask, ask again, or asked already (not pressable). */
export function askButton(review) {
  if (review?.state === 'open' && review.mine && !review.changed) return { text: words('review.ask.done'), disabled: true };
  if (review?.state === 'open' && review.mine) return { text: words('review.ask.again'), disabled: false };
  return { text: words('review.ask.button'), disabled: false };
}

/** The words for a refusal of a request, a taking back, a sending back or a publish of one. */
export const REFUSED = {
  stale: words('review.refused.stale'),
  same: words('review.refused.same'),
  changed: words('review.refused.changed'),
  closed: words('review.refused.closed'),
  'not-yours': words('review.refused.not-yours'),
  deleted: words('review.refused.deleted'),
  'path-occupied': words('review.refused.path-occupied'),
};
