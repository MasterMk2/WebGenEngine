// What the screen 「WordPress からインポート」 says of a block theme's header and footer (docs/design/
// theme-import.md §11), without the DOM: whether the files chosen may be sent, what each site's part
// is now and what the import would do to it, whether 「下書きとしてインポート」 may be pressed and why
// not, what is sent to write, and what was done. The server converts and decides; these only put its
// report in words (the notes' sentences are the server's own).

/** The server's limits as the screen knows them before asking (GET says them too). */
export const THEME_LIMITS = { files: 40, bytes: 1_000_000, total: 4_000_000 };

/** Each area in the screen's words. */
export const AREA_WORDS = { header: 'ヘッダー', footer: 'フッター' };

/** The site's other languages, in the screen's words. */
const LANG_WORDS = { en: '英語' };

/** A limit in bytes as the server says it (「1 MB」「4 MB」: a million bytes each, as WpThemeParts counts). */
const sizeLabel = (bytes) => `${Math.round(bytes / 100_000) / 10} MB`;

/**
 * Why the files chosen are not sent (too many, too large, none of them a part), or null. `files` are
 * { name, size } (File objects will do); `limits` the server's (GET's limits), else THEME_LIMITS.
 */
export function themeFilesProblem(files, limits = THEME_LIMITS) {
  const list = [...(files ?? [])];
  const max = { ...THEME_LIMITS, ...(limits ?? {}) };
  if (list.length === 0) return 'ファイルを選択してください。';
  if (list.length > max.files) return `一度に選択できるファイルは ${max.files} 個までです。ヘッダー・フッターと、その中で使われているパーツとパターンだけを選択してください。`;
  const big = list.find((f) => !(f.size <= max.bytes));
  if (big) return `「${big.name}」は大きすぎます（1 つのファイルは ${sizeLabel(max.bytes)} まで）。`;
  const total = list.reduce((sum, f) => sum + f.size, 0);
  if (total > max.total) return `ファイルが大きすぎます（合わせて ${sizeLabel(max.total)} まで）。ヘッダー・フッターと、その中で使われているパーツとパターンだけを選択してください。`;
  if (!list.some((f) => /\.html$/i.test(f.name))) return 'parts フォルダのヘッダー・フッター（header.html・footer.html などの .html）を選択してください。パターン（.php）だけでは作成できません。';
  return null;
}

/** What a site's part is now (GET's and the check's "now"), as one line. */
export function nowWords(area, now) {
  const name = AREA_WORDS[area];
  switch (now?.state) {
    case 'none': return `今の${name}：まだありません。`;
    case 'untouched': return `今の${name}：作成したときのまま（何も入力されていません）。`;
    case 'draft': return `今の${name}：下書きがあります（公開していません）。`;
    case 'published': return `今の${name}：公開中です。`;
    case 'changed': return `今の${name}：公開中です（公開していない変更があります）。`;
    default: return '';
  }
}

/** What the import does to a part, as the check says it (one line). */
export function actionWords(part) {
  const name = AREA_WORDS[part.area];
  switch (part.action) {
    case 'none': return `${name}にするファイルを選択していないため、${name}は変更しません。`;
    case 'create': return `${name}の下書きを作成します（公開はしません）。`;
    case 'same': return `今の${name}の下書きと同じ内容のため、変更しません。`;
    case 'replace':
      if (!part.confirm) return `今の${name}（作成したときのまま）を、この内容の下書きに置き換えます。`;
      return `今の${name}の下書きを置き換えます。置き換える前の下書きは、エディタの公開履歴に「インポート前の下書き」として残ります。${part.now?.state === 'published' || part.now?.state === 'changed' ? `公開中の${name}は、公開するまで変わりません。` : ''}`;
    case 'refused': return part.message || `${name}はインポートできません。`;
    default: return '';
  }
}

/** The parts whose draft is replaced only when the admin says so. */
export const confirmNeeded = (report) => (report?.parts ?? []).filter((p) => p.action === 'replace' && p.confirm === true);

/**
 * Whether 「下書きとしてインポート」 may be pressed, and why not: something to write, and each draft
 * someone wrote in confirmed (`confirmed`: a Set of part ids).
 */
export function canImport(report, confirmed = new Set()) {
  if (!report || !(report.counts?.write > 0)) return { ok: false, reason: '作成・変更するヘッダー・フッターがありません。' };
  const waiting = confirmNeeded(report).filter((p) => !confirmed.has(p.id));
  if (waiting.length > 0) return { ok: false, reason: `${waiting.map((p) => AREA_WORDS[p.area]).join('と')}を置き換えるときは、「今の下書きを置き換える」を選択してください。` };
  return { ok: true, reason: '' };
}

/**
 * What is sent to write: the same files and choice of files as the check, each part to write with the
 * state the check saw (its revision, or null when it was not there), and the parts confirmed.
 */
export function importBody(files, report, confirmed = new Set()) {
  const expected = {};
  for (const p of report.parts ?? []) {
    if (p.action === 'create' || p.action === 'replace') expected[p.id] = p.now?.revision ?? null;
  }
  return { files, assign: report.assign, dryRun: false, expected, confirm: confirmNeeded(report).map((p) => p.id).filter((id) => confirmed.has(id)) };
}

/** The check's summary: what was read, and what is not converted (other languages, files not read). */
export function themeSummary(report) {
  const files = report.files ?? [];
  const partsRead = files.filter((f) => f.kind === 'part').length;
  const patterns = files.filter((f) => f.kind === 'pattern').length;
  const ignored = files.filter((f) => f.kind === 'ignored').length;
  const lines = [`パーツ ${partsRead} 個${patterns > 0 ? `・パターン ${patterns} 個` : ''}を読み込みました。${ignored > 0 ? `読み込まなかったファイルが ${ignored} 個あります（下の一覧）。` : ''}`];
  const parts = report.parts ?? [];
  const named = (action) => parts.filter((p) => p.action === action).map((p) => AREA_WORDS[p.area]).join('と');
  const made = [];
  if (named('create') !== '') made.push(`${named('create')}の下書きを作成します。`);
  if (named('replace') !== '') made.push(`${named('replace')}の下書きを置き換えます。`);
  lines.push(made.length > 0 ? `${made.join('')}公開はしません。` : '作成・変更するヘッダー・フッターはありません。');
  // The pictures of what is written (a part the same as its draft has had its pictures already).
  const images = parts.filter((p) => p.action === 'create' || p.action === 'replace').reduce((n, p) => n + (p.imageCount ?? 0), 0);
  if (images > 0) lines.push(`画像 ${images} 枚は仮の写真になります。仮の写真のままでは公開できないので、エディタで差し替えてください。`);
  if ((report.langs ?? []).length > 0) lines.push(`${report.langs.map((l) => LANG_WORDS[l] ?? l).join('・')}のヘッダー・フッターは変換しません（主な言語のものだけを作成します）。`);
  return lines;
}

/** The files not read, each with why (one line each). */
export const ignoredLines = (report) => (report.files ?? []).filter((f) => f.kind === 'ignored').map((f) => `${f.name}：${f.reason}`);

/** The parts' files the admin may choose as the header or the footer. */
export const partFiles = (report) => (report.files ?? []).filter((f) => f.kind === 'part').map((f) => f.name);

/** The sources the preview shows (the converted header and footer; null where none is made). */
export function previewSources(report) {
  const out = { header: null, footer: null };
  for (const p of report.parts ?? []) {
    if (typeof p.source === 'string' && ['create', 'replace', 'same'].includes(p.action)) out[p.area] = p.source;
  }
  return out;
}

/** What the import did, one line for each part, and where to go next. */
export function resultLines(answer) {
  const written = answer?.written ?? [];
  if (written.length === 0) return ['ヘッダー・フッターは変更していません。'];
  return written.map((w) => `${AREA_WORDS[w.area]}の下書きを${w.replaced ? '置き換えました' : '作成しました'}。`);
}

/** A part's link in the editor. */
export const partHref = (id) => `index.html#p=${encodeURIComponent(id)}`;
