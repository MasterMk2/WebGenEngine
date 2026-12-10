// What the screen 「アドレスの転送」 says of each old address sent on (docs/design/redirects.md §5),
// without the DOM: its state in words, where it came from, the summary, and the rows a filter leaves.
// The server decides each one's state (Api::redirectPlan); these only put it in words.

/** Why one is stopped, by the server's state. */
const STOPPED = {
  same: '転送先と同じアドレスです',
  page: 'このアドレスには WebGenEngine のページがあります（ページが優先です）',
  reserved: 'WebGenEngine が使うアドレスです',
  file: 'このアドレスには WebGenEngine が作成したファイルがあります',
  occupied: 'このアドレスには WebGenEngine 以外で置かれたファイルがあります（そのファイルは削除しません）',
  editor: '編集画面のアドレスです',
  edition: 'エディションを使うサイトでは転送しません',
  none: '転送できません',
};

/** Why one goes without the server's own 301 (lineWhy). */
const NO_LINE = {
  'not-ascii': '日本語などを含むアドレスはサーバーの設定に書けないため、案内ページだけで転送します',
  'too-many': 'サーバーの設定に書けるのは 1,000 件までのため、案内ページだけで転送します',
  'no-site-url': 'サイトのアドレスが設定されていないため、案内ページだけで転送します',
};

/** Why one goes without a page put at the old address (pageWhy). */
const NO_PAGE = {
  'not-a-page': 'このアドレスには案内ページを置けないため（.php などのファイル名）、サーバーの設定だけで転送します',
  'too-many': '案内ページは 5,000 件までのため、サーバーの設定だけで転送します',
};

/**
 * One's state: a short label, a sentence (or ""), and whether it is sent on now. `siteBlock` is
 * whether the site's folder has WebGenEngine's .htaccess block ("on", "off", "none"): without it, a
 * 301 line is not in effect, and the page put there is what sends the reader on.
 */
export function stateOf(row, siteBlock = 'on') {
  if (row.state === 'not-live') {
    return { label: '停止中', active: false, why: row.title === null ? '転送先のページは削除されています' : `転送先「${row.title}」が公開されていません（公開すると転送します）` };
  }
  if (row.state !== 'active') return { label: '停止中', active: false, why: STOPPED[row.state] ?? STOPPED.none };
  const line = row.line && siteBlock === 'on';
  if (line && row.page) return { label: '転送中', active: true, why: '' };
  if (row.page) return { label: '転送中（案内ページ）', active: true, why: row.line ? '' : (NO_LINE[row.lineWhy] ?? '') };
  if (line) return { label: '転送中（サーバーの設定）', active: true, why: NO_PAGE[row.pageWhy] ?? '' };
  // A 301 line only, while the site's folder has no block for it: nothing sends the reader on.
  return { label: '停止中', active: false, why: 'このアドレスには案内ページを置けず、サーバーの設定にもまだ書いていないため、転送できません' };
}

/** Where one came from, and when (「WordPress からインポート・12月11日」). */
export function originOf(row, now = new Date()) {
  const what = row.origin === 'moved' ? 'ページのアドレスの変更' : 'WordPress からインポート';
  const d = new Date(row.at);
  const day = d.getFullYear() === now.getFullYear() ? `${d.getMonth() + 1}月${d.getDate()}日` : `${d.getFullYear()}年${d.getMonth() + 1}月${d.getDate()}日`;
  return `${what}・${day}`;
}

/** Where it leads, for its line: the title and the address, or why there is none. */
export function targetOf(row) {
  if (row.to === null) return row.title === null ? '（削除されたページ）' : `${row.title}（公開されていません）`;
  return row.title === null ? row.to : `${row.title}（${row.to}）`;
}

/**
 * The summary's lines: how many, how many sent on, and how the server sends them on (siteBlock: the
 * site's .htaccess block is there "on", the operator chose not to write it "off", not written yet "none").
 */
export function summaryLines(counts, siteBlock) {
  if (counts.total === 0) return [];
  const stopped = counts.total - counts.active;
  const lines = [`転送 ${counts.total} 件（転送中 ${counts.active} 件${stopped > 0 ? `・停止中 ${stopped} 件` : ''}）`];
  if (siteBlock === 'off') {
    lines.push('このサーバーではサーバーの設定に書かない設定のため、すべて案内ページで転送します（設定名: siteHtaccess）。');
  } else if (siteBlock === 'none') {
    lines.push('まだサイトのフォルダにサーバーの設定を書いていないため、今は案内ページで転送します。ページを公開すると書きます。サイトにほかのプログラムがあるときは書きません（詳細: .htaccess）。');
  } else if (counts.active > 0) {
    lines.push(`サーバーの設定で転送 ${counts.lines} 件・案内ページで転送 ${counts.pages} 件`);
  }
  // Past a limit (redirects.md §8): said here too, not only in each row.
  if ((counts.linesOver ?? 0) > 0) lines.push(`サーバーの設定に書けるのは 1,000 件までのため、${counts.linesOver} 件は案内ページだけで転送します。`);
  if ((counts.pagesOver ?? 0) > 0) lines.push(`案内ページは 5,000 件までのため、${counts.pagesOver} 件はサーバーの設定だけで転送します。`);
  return lines;
}

/** The filter's choices: all, sent on, stopped. */
export const FILTERS = [
  { value: 'all', label: 'すべて' },
  { value: 'active', label: '転送中' },
  { value: 'stopped', label: '停止中' },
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
  if (shown === 0) return '条件に一致する転送はありません。絞り込みを解除してください。';
  return filtered ? `${total} 件中 ${shown} 件を表示` : `${shown} 件`;
}
