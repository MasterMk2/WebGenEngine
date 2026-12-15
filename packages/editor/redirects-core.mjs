// What the screen 「アドレスの転送」 says of each old address sent on (docs/design/redirects.md §5),
// without the DOM: its state in words, where it came from, the summary, and the rows a filter leaves.
// The server decides each one's state (Api::redirectPlan); these only put it in words.

import { words } from './words.mjs';

/** Why one is stopped, by the server's state. */
const STOPPED = {
  same: words('redirects.stopped.same'),
  page: words('redirects.stopped.page'),
  reserved: words('redirects.stopped.reserved'),
  file: words('redirects.stopped.file'),
  occupied: words('redirects.stopped.occupied'),
  editor: words('redirects.stopped.editor'),
  edition: words('redirects.stopped.edition'),
  none: words('redirects.stopped.none'),
};

/** Why one goes without the server's own 301 (lineWhy). */
const NO_LINE = {
  'not-ascii': words('redirects.no-line.not-ascii'),
  'too-many': words('redirects.no-line.too-many'),
  'no-site-url': words('redirects.no-line.no-site-url'),
  'site-away': words('redirects.no-line.site-away'),
};

/** Why one goes without a page put at the old address (pageWhy). */
const NO_PAGE = {
  'not-a-page': words('redirects.no-page.not-a-page'),
  'too-many': words('redirects.no-page.too-many'),
};

/**
 * One's state: a short label, a sentence (or ""), and whether it is sent on now. `siteBlock` is
 * whether the site's folder has WebGenEngine's .htaccess block ("on", "off", "none", "away" as in
 * summaryLines): without it, a 301 line is not in effect, and the page put there is what sends the reader on.
 */
export function stateOf(row, siteBlock = 'on') {
  if (row.state === 'not-live') {
    return {
      label: words('redirects.state.stopped'),
      active: false,
      why: row.title === null ? words('redirects.state.not-live-deleted') : words('redirects.state.not-live-draft', { title: row.title }),
    };
  }
  // Neither, the site seen at an address of its own: no line can be written for it (lineWhy site-away).
  if (row.state === 'none' && row.lineWhy === 'site-away') return { label: words('redirects.state.stopped'), active: false, why: words('redirects.stopped.site-away') };
  if (row.state !== 'active') return { label: words('redirects.state.stopped'), active: false, why: STOPPED[row.state] ?? STOPPED.none };
  const line = row.line && siteBlock === 'on';
  if (line && row.page) return { label: words('redirects.state.active'), active: true, why: '' };
  if (row.page) return { label: words('redirects.state.active-page'), active: true, why: row.line ? '' : (NO_LINE[row.lineWhy] ?? '') };
  if (line) return { label: words('redirects.state.active-server'), active: true, why: NO_PAGE[row.pageWhy] ?? '' };
  // A 301 line only, while the site's folder has no block for it: nothing sends the reader on.
  return { label: words('redirects.state.stopped'), active: false, why: words('redirects.state.neither') };
}

/** Where one came from, and when (「WordPress からインポート・12月11日」). */
export function originOf(row, now = new Date()) {
  const what = words(row.origin === 'moved' ? 'redirects.origin.moved' : 'redirects.origin.import');
  const d = new Date(row.at);
  const day = d.getFullYear() === now.getFullYear()
    ? words('redirects.origin.day', { month: d.getMonth() + 1, day: d.getDate() })
    : words('redirects.origin.day-year', { year: d.getFullYear(), month: d.getMonth() + 1, day: d.getDate() });
  return words('redirects.origin.format', { what, day });
}

/** Where it leads, for its line: the title and the address, or why there is none. */
export function targetOf(row) {
  if (row.to === null) return row.title === null ? words('redirects.target.deleted') : words('redirects.target.unpublished', { title: row.title });
  return row.title === null ? row.to : words('redirects.target.with-title', { title: row.title, to: row.to });
}

/**
 * The summary's lines: how many, how many sent on, and how the server sends them on (siteBlock: the
 * site's .htaccess block is there "on", the operator chose not to write it "off", not written yet "none",
 * the site seen at an address of its own, whose old addresses that block never has, "away").
 */
export function summaryLines(counts, siteBlock) {
  if (counts.total === 0) return [];
  const stopped = counts.total - counts.active;
  const lines = [
    stopped > 0
      ? words('redirects.summary.totals-stopped', { count: counts.total, active: counts.active, stopped })
      : words('redirects.summary.totals', { count: counts.total, active: counts.active }),
  ];
  if (siteBlock === 'away') {
    lines.push(words('redirects.summary.site-away'));
  } else if (siteBlock === 'off') {
    lines.push(words('redirects.summary.site-off'));
  } else if (siteBlock === 'none') {
    lines.push(words('redirects.summary.site-none'));
  } else if (counts.active > 0) {
    lines.push(words('redirects.summary.breakdown', { lines: counts.lines, pages: counts.pages }));
  }
  // Past a limit (redirects.md §8): said here too, not only in each row.
  if ((counts.linesOver ?? 0) > 0) lines.push(words('redirects.summary.lines-over', { count: counts.linesOver }));
  if ((counts.pagesOver ?? 0) > 0) lines.push(words('redirects.summary.pages-over', { count: counts.pagesOver }));
  return lines;
}

/** The filter's choices: all, sent on, stopped. */
export const FILTERS = [
  { value: 'all', label: words('redirects.filter.all') },
  { value: 'active', label: words('redirects.filter.active') },
  { value: 'stopped', label: words('redirects.filter.stopped') },
];

/** The rows a filter leaves: by state, and by words in the old address, the new one or the title. */
export function filterRows(rows, { state = 'all', query = '' } = {}) {
  const q = query.trim().toLowerCase();
  return rows.filter((r) => {
    if (state === 'active' && r.state !== 'active') return false;
    if (state === 'stopped' && r.state === 'active') return false;
    if (q === '') return true;
    return [r.from, r.to ?? '', r.title ?? ''].some((s) => s.toLowerCase().includes(q));
  });
}

/** The line that says how many the filter shows (「12 件を表示」「該当する転送はありません」). */
export function shownLine(shown, total, filtered) {
  if (total === 0) return '';
  if (shown === 0) return words('redirects.shown.empty');
  return filtered ? words('redirects.shown.filtered', { count: total, shown }) : words('redirects.shown.all', { count: shown });
}
