// What the screen 「WordPress からインポート」 says of an export's check and of an import (docs/design/
// wp-import.md §7), without the DOM: the summary's lines, each page's places to fix grouped by kind,
// the pictures, the old and new addresses, what was not taken in. The server's report is the source;
// these only put it in words (words/ja|en/import.json; the notes' sentences are the server's own).

import { words } from './words.mjs';

/** What each kind of note is called in a page's list (short; the server's sentence follows it). */
export const KIND_LABELS = {
  shortcode: words('import.kind.shortcode'),
  html: words('import.kind.custom-html'),
  code: words('import.kind.code'),
  'list-complex': words('import.kind.list-complex'),
  'table-complex': words('import.kind.table-complex'),
  dl: words('import.kind.dl'),
  dynamic: words('import.kind.dynamic'),
  'plugin-block': words('import.kind.plugin-block'),
  reusable: words('import.kind.reusable'),
  'reusable-missing': words('import.kind.reusable-missing'),
  nextpage: words('import.kind.nextpage'),
  embed: words('import.kind.embed'),
  iframe: words('import.kind.iframe'),
  media: words('import.kind.media'),
  file: words('import.kind.file'),
  'old-link': words('import.kind.old-link'),
  'old-file': words('import.kind.old-file'),
  'unsafe-link': words('import.kind.unsafe-link'),
  script: words('import.kind.script'),
  form: words('import.kind.form'),
  deep: words('import.kind.deep'),
  heading1: words('import.kind.heading1'),
  cover: words('import.kind.cover'),
  invalid: words('import.kind.invalid'),
  more: words('import.kind.more'),
  'title-empty': words('import.kind.title-empty'),
  'title-long': words('import.kind.title-long'),
  'description-long': words('import.kind.description-long'),
  'yoast-variables': words('import.kind.yoast-variables'),
  'yoast-title': words('import.kind.yoast-title'),
  'yoast-title-variables': words('import.kind.yoast-title-variables'),
  'ssp-variables': words('import.kind.ssp-variables'),
  'ssp-title': words('import.kind.ssp-title'),
  'ssp-title-variables': words('import.kind.ssp-title-variables'),
  'aioseo-title': words('import.kind.aioseo-title'),
  'seo-other': words('import.kind.seo-other'),
  'seo-title-other': words('import.kind.seo-title-other'),
  'seo-title-long': words('import.kind.seo-title-long'),
  'seo-noindex': words('import.kind.seo-noindex'),
  'date-missing': words('import.kind.date-missing'),
  'was-private': words('import.kind.was-private'),
  'was-protected': words('import.kind.was-protected'),
  'was-future': words('import.kind.was-future'),
  'page-builder': words('import.kind.page-builder'),
  'path-changed': words('import.kind.path-changed'),
  'path-taken': words('import.kind.path-taken'),
  'front-page': words('import.kind.front-page'),
  'became-top': words('import.kind.became-top'),
  'terms-kept': words('import.kind.terms-kept'),
  'terms-cut': words('import.kind.terms-cut'),
  'unread-block': words('import.kind.unread-block'),
  // A theme's header and footer (theme-import.md §11).
  'theme-logo': words('import.kind.theme-logo'),
  'theme-tagline': words('import.kind.theme-tagline'),
  'theme-no-name': words('import.kind.theme-no-name'),
  'theme-nav': words('import.kind.theme-nav'),
  'theme-nav-many': words('import.kind.theme-nav-many'),
  'theme-nav-link': words('import.kind.theme-nav-link'),
  'theme-nav-empty': words('import.kind.theme-nav-empty'),
  'theme-nav-none': words('import.kind.theme-nav-none'),
  'theme-submenu': words('import.kind.theme-submenu'),
  'theme-nav-post': words('import.kind.theme-nav-post'),
  'theme-nav-ref': words('import.kind.theme-nav-ref'),
  'theme-nav-unmatched': words('import.kind.theme-nav-unmatched'),
  'theme-link': words('import.kind.theme-link'),
  'theme-social': words('import.kind.theme-social'),
  'theme-color': words('import.kind.theme-color'),
  'theme-part-missing': words('import.kind.theme-part-missing'),
  'theme-pattern-missing': words('import.kind.theme-pattern-missing'),
  'theme-php': words('import.kind.theme-php'),
  // A theme's templates made layouts (theme-import.md §12).
  'theme-template-twice': words('import.kind.theme-template-twice'),
  'theme-template-kind': words('import.kind.theme-template-kind'),
  'theme-page-title': words('import.kind.theme-page-title'),
  'theme-post-template': words('import.kind.theme-post-template'),
  'theme-title-added': words('import.kind.theme-title-added'),
  'theme-sidebar': words('import.kind.theme-sidebar'),
  'theme-header-footer': words('import.kind.theme-header-footer'),
  'theme-media': words('import.kind.theme-media'),
  // Contact Form 7's forms put in the pages (WpContent::FORM_MESSAGES; wp-plugin-data.md §2.10, D2c).
  'cf7-inline': words('import.kind.cf7-inline'),
  'cf7-missing': words('import.kind.cf7-missing'),
  'cf7-limit': words('import.kind.cf7-limit'),
  'cf7-twice': words('import.kind.cf7-twice'),
  'cf7-old': words('import.kind.cf7-old'),
  'cf7-in-part': words('import.kind.cf7-in-part'),
  'cf7-moved': words('import.kind.cf7-moved'),
  'cf7-total': words('import.kind.cf7-total'),
  // ACF's values in a table at the end of a post's or a page's draft (ImportData::MESSAGES; wp-plugin-data.md §9.11, D3c).
  'acf-table': words('import.kind.acf-table'),
  'acf-value': words('import.kind.acf-value'),
  'acf-table-left': words('import.kind.acf-table-left'),
  'acf-lines': words('import.kind.acf-lines'),
};

// What each becomes here: WordPress's 固定ページ is a page of the site (ページ), as the list says it.
const TYPE_WORDS = { post: words('import.type.post'), page: words('import.type.page') };
const STATUS_WORDS = {
  publish: words('import.status.publish'), draft: words('import.status.draft'), pending: words('import.status.pending'), private: words('import.status.private'), future: words('import.status.future'),
};

/** 「記事」「ページ」. */
export const typeWord = (type) => TYPE_WORDS[type] ?? type;

/** WordPress's status in its own words (「公開」…), or as it was. */
export const statusWord = (status) => STATUS_WORDS[status] ?? status;

/** Bytes as people read them (「8 MB」「320 KB」). */
export function sizeLabel(bytes) {
  if (bytes >= 1024 * 1024) return `${Math.round((bytes / (1024 * 1024)) * 10) / 10} MB`;
  if (bytes >= 1024) return `${Math.round(bytes / 1024)} KB`;
  return words('import.size.bytes', { count: bytes });
}

/** Why a chosen file is not sent (too big, empty), or null. `limit` is the server's limits.bytes. */
export function fileProblem(file, limit) {
  if (!file) return words('import.file.none');
  if (file.size === 0) return words('import.file.empty');
  if (Number.isFinite(limit) && file.size > limit) {
    // As the server says it (WpImport's tooLarge); the kinds are named as WordPress's export screen names them.
    return words('import.file.too-large', { size: sizeLabel(file.size), limit: sizeLabel(limit) });
  }
  return null;
}

/**
 * The summary of a check or an import, one line each: what is (or was) made, what was taken in
 * before, what is not, the pictures, the places to fix. `done`: the import has happened.
 */
export function summaryLines(report, done) {
  const c = report.counts;
  const lines = [];
  // As counted: a report too large lists some pages, or none (WpImport's fitReport). One kept before
  // 2026-12-11 has no counts by kind: its list, as it was.
  const madeOf = (kind, n) => n ?? report.items.filter((i) => i.action === 'create' && i.kind === kind).length;
  const posts = madeOf('post', c.createPosts);
  const pages = madeOf('page', c.createPages);
  const some = { posts: words('import.summary.posts', { count: posts }), pages: words('import.summary.pages', { count: pages }) };
  const what = posts > 0 && pages > 0 ? words('import.summary.both', some) : posts > 0 ? some.posts : some.pages;
  if (posts > 0 || pages > 0) lines.push(words(done ? 'import.summary.made.done' : 'import.summary.made.check', { what }));
  else lines.push(words(done ? 'import.summary.none.done' : 'import.summary.none.check'));
  if (c.exists > 0) lines.push(words(done ? 'import.summary.exists.done' : 'import.summary.exists.check', { count: c.exists }));
  if (c.skip > 0) lines.push(words('import.summary.skip', { count: c.skip }));
  if (c.images > 0) lines.push(words(done ? 'import.summary.images.done' : 'import.summary.images.check', { count: c.images }));
  if (c.notes > 0) lines.push(words('import.summary.notes', { count: c.notes }));
  // The pages made with a page builder, by their count (wp-import.md §4.4): not to be lost among each page's notes.
  const built = builtPages(report);
  if (built > 0) lines.push(words(done ? 'import.summary.built.done' : 'import.summary.built.check', { count: built }));
  if (report.listsDropped) {
    // Still too large without its pages: the lists of names went too (their numbers stay, termLines).
    lines.push(words('import.summary.lists-dropped'));
  } else {
    if (report.trimmed) lines.push(words('import.summary.trimmed'));
    if (report.itemsTrimmed) lines.push(words(report.items.length > 0 ? 'import.summary.items-trimmed' : 'import.summary.items-dropped'));
  }
  return lines;
}

/** Whether the check found anything to make (「下書きとしてインポート」 can be pressed). */
export const hasWork = (report) => report.counts.create > 0;

/** The label of the check's list: how many are made and not, as counted (the list may show some). */
export function checkListLabel(report) {
  const c = report.counts;
  const not = c.exists + c.skip;
  return not > 0 ? words('import.check.list-not', { count: c.create, not }) : words('import.check.list', { count: c.create });
}

/** What the list of the pages made says when it lists none: none made, or a report too large to list them. */
export const noPagesWords = (report) => words(report.counts.create > 0 ? 'import.summary.items-dropped' : 'import.summary.no-pages');

/**
 * A page's notes grouped by kind, in the order they first come: its label, how many, the server's
 * sentence, and up to `max` details with where they are (「見出し「…」の下」).
 */
export function groupNotes(notes, max = 3) {
  const groups = new Map();
  for (const n of notes) {
    const g = groups.get(n.kind) ?? { kind: n.kind, label: KIND_LABELS[n.kind] ?? n.kind, message: n.message, count: 0, details: [] };
    g.count += 1;
    if (g.details.length < max && (n.detail || n.near)) g.details.push(detailLine(n));
    groups.set(n.kind, g);
  }
  return [...groups.values()];
}

/** One note's detail and place, as a line. */
export function detailLine(note) {
  if (!note.near) return note.detail || '';
  return note.detail ? words('import.note.detail-where', { detail: note.detail, heading: note.near }) : words('import.note.where', { heading: note.near });
}

/** The pages made (or to be made), with what to fix on each first and those with nothing after. */
export function madeItems(report) {
  const made = report.items.filter((i) => i.action === 'create');
  const work = (i) => i.notes.length + imagesOf(i);
  return [...made.filter((i) => work(i) > 0), ...made.filter((i) => work(i) === 0)];
}

/** How many pictures a page has (the report lists the first 50 of them). */
export const imagesOf = (item) => item.imageCount ?? item.images?.length ?? 0;

/** The items not made, with why (taken in before, or not taken in). */
export const otherItems = (report) => report.items.filter((i) => i.action !== 'create');

/** A page's link in the editor. */
export const editorHref = (item) => `index.html#p=${encodeURIComponent(item.id)}`;

/** A page's line under its title: kind, WordPress's status, who wrote it, the new address. */
export function itemMeta(item) {
  const parts = [typeWord(item.type)];
  if (item.status) parts.push(words('import.item.status', { status: statusWord(item.status) }));
  if (item.author) parts.push(words('import.item.author', { author: item.author }));
  if (item.address) parts.push(item.address);
  return parts.join(words('import.item.separator'));
}

/** The old and new addresses of what was (or will be) at a new address, the changed ones first. */
export function addressRows(report) {
  const rows = report.items
    .filter((i) => i.action !== 'skip' && i.address)
    .map((i) => ({ title: i.title, type: typeWord(i.type), old: readable(i.oldPath ?? i.oldUrl), oldUrl: i.oldUrl, address: i.address, same: i.same === true }));
  return [...rows.filter((r) => !r.same), ...rows.filter((r) => r.same)];
}

/** An address as people read it: %e4%bc%9a… as the words it is (as it was, when it is not that). */
export function readable(address) {
  try {
    return decodeURI(address);
  } catch {
    return address;
  }
}

/** Every picture of the report, with the page it is on. */
export function imageRows(report) {
  const rows = [];
  for (const i of report.items) {
    for (const img of i.images ?? []) {
      // (A picture of ACF's: the field's name, wp-plugin-data.md §9.11 の 9.)
      const where = img.where === 'featured' ? words('import.image.featured') : img.where === 'acf' ? words('import.image.field', { field: img.near ?? '' })
        : img.near ? words('import.note.where', { heading: img.near }) : words('import.image.content');
      rows.push({ page: i.title, id: i.id, url: img.url, alt: img.alt, where });
    }
    const more = imagesOf(i) - (i.images?.length ?? 0);
    if (more > 0) rows.push({ page: i.title, id: i.id, url: words('import.image.more', { count: more }), alt: '', where: '' });
  }
  return rows;
}

/** Names in a row, as the screen's language puts them (「、」). */
const listed = (names) => names.join(words('common.list.separator'));
/** A name and how many of it (「price（2 件）」). */
const counted = (what, count) => words('import.others.counted', { what, count });

/** What the export has that was not taken in, one line each. */
export function othersLines(others) {
  const lines = [];
  if (others.comments > 0) lines.push(words('import.others.comments', { count: others.comments }));
  if (others.forms?.length > 0) lines.push(words('import.others.forms', { count: others.forms.length, names: listed(others.forms) }));
  if (others.menus > 0) lines.push(words('import.others.menus', { count: others.menus }));
  if (others.customFields?.length > 0) lines.push(words('import.others.fields', { list: listed(others.customFields.map((f) => counted(f.key, f.count))) }));
  if (others.types?.length > 0) lines.push(words('import.others.types', { list: listed(others.types.map((t) => counted(t.type, t.count))) }));
  if (others.theme > 0) lines.push(words('import.others.theme', { count: others.theme }));
  const statuses = Object.entries(others.statuses ?? {}).filter(([, n]) => n > 0);
  if (statuses.length > 0) lines.push(words('import.others.statuses', { count: statuses.reduce((s, [, n]) => s + n, 0) }));
  return lines;
}

/** Why a category or tag was not made (Taxonomy's reasons). */
const TERM_REASONS = { 'too-many': words('import.term-reason.too-many'), 'too-many-at-once': words('import.term-reason.too-many-at-once'), 'invalid-name': words('import.term-reason.invalid') };

/** Names, 30 at most, then how many more (of total, when the report lists only some). */
const someNames = (names, total = names.length) => total > Math.min(30, names.length) ? andMore(listed(names.slice(0, 30)), total - Math.min(30, names.length)) : listed(names);
const andMore = (names, count) => words('import.term.names-more', { names, count });

/**
 * The file's categories and tags and what the import does with them (wp-import.md §8): made or
 * there already, given to how many posts, what is left out or cut. done: said of an import made
 * (else of the check). How many: the result's numbers, as a report too large lists some names or
 * none (WpImport's fitReport). A report of before 2026-12-10 has no "result": the names alone.
 */
export function termLines(terms, done = true) {
  const r = terms?.result;
  const isDefault = (t) => r?.default && t.slug === 'uncategorized';
  const cats = (terms?.category ?? []).filter((t) => !isDefault(t)).map((t) => t.name);
  const tags = (terms?.post_tag ?? []).map((t) => t.name);
  const catCount = r?.category?.count ?? cats.length;
  const tagCount = r?.tag?.count ?? tags.length;
  if (catCount === 0 && tagCount === 0 && !r?.default) return [];
  if (r && !r.usable) return [words('import.term.unusable')];
  const given = r && r.posts > 0;
  const line = (all, names, total, n) => {
    if (total === 0) return [];
    const what = given ? words(done ? 'import.term.split.done' : 'import.term.split.check', { what: all, made: n.made, found: n.found }) : all;
    return [names.length > 0 ? words('import.term.named', { what, names: someNames(names, total) }) : what];
  };
  const lines = [
    ...line(words('import.term.categories', { count: catCount }), cats, catCount, r?.category),
    ...line(words('import.term.tags', { count: tagCount }), tags, tagCount, r?.tag),
  ];
  if ((catCount > 0 && cats.length === 0) || (tagCount > 0 && tags.length === 0)) lines.push(words('import.term.names-dropped'));
  if (!r) return lines;
  if (given) lines.push(words(done ? 'import.term.given.done' : 'import.term.given.check', { count: r.posts }));
  else if (catCount > 0 || tagCount > 0) lines.push(words(done ? 'import.term.no-posts.done' : 'import.term.no-posts.check'));
  if (given && r.unused > 0) lines.push(words(done ? 'import.term.unused.done' : 'import.term.unused.check', { count: r.unused }));
  if (given && r.deepCut > 0) lines.push(words(done ? 'import.term.deep.done' : 'import.term.deep.check', { count: r.deepCut }));
  if (r.default) lines.push(words(done ? 'import.term.default.done' : 'import.term.default.check'));
  if (given && r.shortened > 0) lines.push(words(done ? 'import.term.shortened.done' : 'import.term.shortened.check', { count: r.shortened }));
  if (given && r.cut > 0) lines.push(words(done ? 'import.term.cut.done' : 'import.term.cut.check', { count: r.cut }));
  if (r.skippedCount > 0) {
    const named = r.skipped.map((s) => words('import.term.skipped.item', { term: s.name, reason: TERM_REASONS[s.reason] ?? s.reason }));
    const names = r.skippedCount > named.length ? andMore(someNames(named), r.skippedCount - named.length) : someNames(named);
    lines.push(words(done ? 'import.term.skipped.done' : 'import.term.skipped.check', { count: r.skippedCount, names }));
  }
  if (r.rebuilt === true) lines.push(words('import.term.rebuilt', { count: r.published }));
  if (r.rebuilt === false) lines.push(words('import.term.rebuild-failed'));
  return lines;
}

/**
 * What the import does with the old addresses (redirects.md §2), one line each: the redirects made
 * (or to make), those made before, those sent on by a page only, those that cannot be, those past the
 * limit. Null redirects (a report of before 2026-12-11, or a site that keeps none): nothing.
 */
export function redirectLines(r, done) {
  if (!r) return [];
  const lines = [];
  if (r.made > 0) lines.push(words(done ? 'import.redirect.made.done' : 'import.redirect.made.check', { count: r.made }));
  if (r.kept > 0) lines.push(words('import.redirect.kept', { count: r.kept }));
  if (r.pageOnly > 0) lines.push(words('import.redirect.page-only', { count: r.pageOnly }));
  if (r.none > 0) lines.push(words('import.redirect.none', { count: r.none }));
  if (r.full > 0) lines.push(words(done ? 'import.redirect.full.done' : 'import.redirect.full.check', { count: r.full }));
  return lines;
}

/** The note above the old and new addresses: whether the import sends the old ones on. */
export function addressHint(report) {
  if (!report.redirects) return words('import.address.hint-server');
  return words('import.address.hint-made');
}

/** What to do next after an import, from its report. */
export function nextSteps(report) {
  // A report too large to list the pages made (noPagesWords) sends to the list of posts and pages.
  const unlisted = report.counts.create > 0 && madeItems(report).length === 0;
  const steps = [words(unlisted ? 'import.next.unlisted' : 'import.next.listed')];
  if (report.counts.images > 0) steps.push(words('import.next.images'));
  if (report.redirects) {
    if (report.redirects.made + report.redirects.kept > 0) steps.push(words('import.next.redirects'));
  } else if (addressRows(report).some((r) => !r.same)) steps.push(words('import.next.addresses'));
  if (report.others?.menus > 0) steps.push(words('import.next.menus'));
  if (builtPages(report) > 0) steps.push(words('import.next.builder'));
  return steps;
}

/** The pages made with a page builder, as counted (the report's notes by kind: its list may show some). */
const builtPages = (report) => Number(report?.noteKinds?.['page-builder'] ?? 0);

/** A past import's line: when, who, which file, how many made. */
export function runLabel(run, now = new Date()) {
  const d = new Date(run.at);
  const pad = (n) => String(n).padStart(2, '0');
  const date = { year: d.getFullYear(), month: d.getMonth() + 1, day: d.getDate() };
  const values = {
    day: d.getFullYear() === now.getFullYear() ? words('import.run.day', date) : words('import.run.day-year', date),
    time: `${pad(d.getHours())}:${pad(d.getMinutes())}`,
    file: run.file,
    who: run.by === '#command-line' ? words('import.run.command-line') : run.by,
    created: run.created,
  };
  return run.already > 0 ? words('import.run.label-already', { ...values, already: run.already }) : words('import.run.label', values);
}

/** The words for the server's refusal of a check or an import. */
export function refusalWords(res) {
  if (typeof res?.message === 'string' && res.message !== '') return res.message;
  if (res?.reason === 'forbidden') return words('import.refused.forbidden');
  if (res?.reason === 'network') return words('import.refused.network');
  if (res?.reason === 'blocked') return words('import.refused.blocked');
  return words('import.refused.failed');
}

// An import's mark, as the server makes it (WpImport.php, ImportSteps::ID): 16 random bytes as hex.
const STEP_MARK = /^[0-9a-f]{32}$/;

/**
 * A check or an import sent (POST /api/import, `body`), then, where the server's time limit is short
 * and it reads and converts in steps (wp-import.md §13), each next request by the mark it answered
 * (POST /api/import/steps/{mark}) until the last, which brings the report; `onStep` is told how far it
 * is ({ done, total }) between them. The last answer is given as it came: the report, or a refusal
 * (one halfway: the server kept nothing). An answer not as the server makes it (a mark not of its
 * form, no further than the one before) stops it there, said as an import that failed.
 *
 * A next request stopped by the server (an answer not the API's, 5xx: its time limit, a gateway that
 * gave up) is sent again once by its mark: stopped before the COMMIT, it writes again; after, the
 * server answers what was written. Stopped again, or refused by another answer not the API's (a WAF),
 * the import is cancelled (another admin's need not wait 15 minutes) and, where stopped, said so: as
 * one that may have been written, never as a WAF's refusal (the review of #319). The first request
 * stopped is never sent again (it has no mark, and may have written).
 */
export async function inSteps(call, body, onStep = () => {}) {
  let res = await call('/import', body);
  if (stoppedHere(res)) return stopped(body);
  let before = -1;
  while (res?.ok === true && res.more === true) {
    const { step, done, total } = res;
    if (typeof step !== 'string' || !STEP_MARK.test(step)) return { ok: false, reason: 'steps' };
    if (!Number.isInteger(done) || !Number.isInteger(total) || done <= before || done > total) {
      await call(`/import/steps/${step}/cancel`, {});
      return { ok: false, reason: 'steps' };
    }
    before = done;
    onStep({ done, total });
    res = await call(`/import/steps/${step}`, {});
    if (stoppedHere(res)) res = await call(`/import/steps/${step}`, {});
    if (res?.reason === 'blocked') {
      await call(`/import/steps/${step}/cancel`, {});
      if (stoppedHere(res)) return stopped(body);
    }
  }
  return res;
}

// An answer not the API's of a status 5xx: the request stopped by the server (its time limit).
const stoppedHere = (res) => res?.reason === 'blocked' && Number.isInteger(res.status) && res.status >= 500;

function stopped(body) {
  return { ok: false, reason: 'stopped', message: words(body?.dryRun === true ? 'import.stopped.check' : 'import.stopped.import') };
}

/** How far an import in steps is: the pages converted of those to make (「4 / 12 件」), or '' when not said. */
export function stepWords(step) {
  const { done, total } = step ?? {};
  if (!Number.isInteger(done) || !Number.isInteger(total) || total <= 0) return '';
  return words('import.steps', { done: Math.min(Math.max(done, 0), total), total });
}
