// Requests to publish (docs/design/review.md), the parts that need no page: a note as the server
// keeps it, the lines that changed between two versions, and the words for a request's state.
// review.mjs draws them; the tests run here in node.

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
  if (review.state === 'open') return { text: review.changed ? '公開依頼中（依頼後に変更あり）' : '公開依頼中', tone: 'waiting' };
  if (review.state === 'rejected') return { text: '差し戻し', tone: 'rejected' };
  if (review.state === 'published') return { text: '依頼は公開済み', tone: 'done' };
  return null;
}

/** "名前、日時" for who did something when; a name not known is left out. */
export function whoWhen(name, at, when) {
  return [name, when(at)].filter(Boolean).join('、');
}

/**
 * The line about a page's request in the editor: { text, tone }, or null. It is told to the one who
 * asked (`review.mine`), else to one who may publish (`canPublish`: an editor, or not known behind a
 * front), else to another writer. `when` formats a time.
 */
export function barWords(review, { canPublish, when }) {
  if (!review) return null;
  const note = review.note ? `ひとこと：「${review.note}」` : '';
  if (review.state === 'open' && !review.mine) {
    const next = canPublish ? '公開すると、この依頼は完了します。差し戻すときは一覧の「確認待ち」から操作します。' : '編集者か管理者が確認します。';
    return {
      text: [`公開の依頼があります（${whoWhen(review.by, review.at, when)}）。`, note, review.changed ? '依頼後に変更されています。' : '', next].filter(Boolean).join(''),
      tone: 'waiting',
    };
  }
  if (review.state === 'open') {
    return {
      text: review.changed
        ? `公開を依頼しています（${when(review.at)}）。依頼後に変更しました。確認されるのは依頼したときの内容です。変更も確認してほしいときは、依頼し直してください。`
        : `公開を依頼しています（${when(review.at)}）。編集者か管理者が確認します。`,
      tone: 'waiting',
    };
  }
  if (review.state === 'rejected') {
    return {
      text: `差し戻されました（${whoWhen(review.decidedBy, review.decidedAt, when)}）。理由：「${review.reason}」${review.mine ? '修正してから、もう一度依頼してください。' : ''}`,
      tone: 'rejected',
    };
  }
  if (review.state === 'published') {
    return {
      text: review.asRequested
        ? `依頼した内容が公開されました（${whoWhen(review.decidedBy, review.decidedAt, when)}）。`
        : `依頼後に、ほかの内容が公開されました（${whoWhen(review.decidedBy, review.decidedAt, when)}）。依頼は完了しました。`,
      tone: 'done',
    };
  }
  return null;
}

/** What the request's window says of its Html that goes out as written (rendering.md §7.23.5): n of them. */
export function rawHtmlWords(n) {
  return `管理者が許可した HTML（${n} 個）は、公開すると書いたとおりに公開されます（スクリプトも動きます）。許可できるのは管理者だけで、内容が変わると許可は解除されます。`;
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
  const lines = [{ label: 'タイトル', value: page.title || '（タイトルなし）' }];
  if (typeof page.path === 'string') {
    const moving = !first && typeof page.livePath === 'string' && page.livePath !== page.path;
    lines.push(moving
      ? { label: 'アドレス', value: address(page.path), note: `公開中は ${address(page.livePath)} です。公開すると変わります。`, tone: 'changed' }
      : { label: 'アドレス', value: address(page.path) });
  }
  lines.push({ label: '説明文', value: page.description || 'なし' });
  lines.push({ label: '検索結果のタイトル', value: page.seoTitle || 'なし（タイトルを使います）' });
  // Named as the editor's panel heads them (「検索エンジンでの表示」), so that neither says "not ... no".
  lines.push(page.noindex === true
    ? { label: '検索エンジンでの表示', value: '検索エンジンに表示しない', note: '公開しても検索結果に表示されず、サイトマップにも入りません。', tone: 'warn' }
    : { label: '検索エンジンでの表示', value: '表示する' });
  return lines;
}

/**
 * What the window that asks to publish says of the two for search engines, where set (review.md §5): the
 * writer sees what the editor will. `settings` is { noindex, seoTitle? } as the editor's panel sends
 * them (null: a page without them, a part); null when neither is set.
 */
export function askSearchNote(settings) {
  const title = typeof settings?.seoTitle === 'string' && settings.seoTitle !== '' ? `検索結果のタイトルは「${settings.seoTitle}」です。` : '';
  const hidden = settings?.noindex === true ? '「検索エンジンに表示しない」にしているため、公開されても検索結果に表示されません。' : '';
  return title + hidden || null;
}

/** What the writer's button says: ask, ask again, or asked already (not pressable). */
export function askButton(review) {
  if (review?.state === 'open' && review.mine && !review.changed) return { text: '依頼済み', disabled: true };
  if (review?.state === 'open' && review.mine) return { text: '依頼し直す', disabled: false };
  return { text: '公開を依頼', disabled: false };
}

/** The words for a refusal of a request, a taking back, a sending back or a publish of one. */
export const REFUSED = {
  stale: '別の画面で保存された変更があります。再読み込みしてから、もう一度押してください。',
  same: '公開中の内容と同じです。変更してから依頼してください。',
  changed: '依頼後に変更されているため、依頼された内容としては公開できません。書き手にもう一度依頼してもらうか、エディタで開いて今の内容を確認してから公開してください。',
  closed: 'この依頼は、もう確認待ちではありません（取り下げられたか、ほかの人が対応しました）。',
  'not-yours': 'ほかの人の依頼は取り下げられません。',
  entry: 'この種類のものは、まだ公開を依頼できません。',
  deleted: 'このページは削除されています。',
  'path-occupied': 'アドレスに、WebGenEngine 以外で置かれたファイルがあるため公開できません。アドレスを変更するか、サーバー管理者にファイルの削除か移動を依頼してください。',
};
