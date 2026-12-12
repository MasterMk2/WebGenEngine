// What the screen 「WordPress からインポート」 says of a block theme's header and footer (docs/design/
// theme-import.md §11), without the DOM: whether the files chosen may be sent, what each site's part
// is now and what the import would do to it, whether 「下書きとしてインポート」 may be pressed and why
// not, what is sent to write, and what was done. The server converts and decides; these only put its
// report in words (the notes' sentences are the server's own).

/** The server's limits as the screen knows them before asking (GET says them too; theme-import.md §12.2). */
export const THEME_LIMITS = { files: 300, bytes: 1_000_000, total: 4_000_000 };

/** Each area in the screen's words (the layouts as wording.md §3.8 names them). */
export const AREA_WORDS = { header: 'ヘッダー', footer: 'フッター', post: 'レイアウト（記事）', posts: 'レイアウト（記事一覧）', page: 'レイアウト（ページ）', front: 'レイアウト（トップ）' };

/** The layouts, in the order the check lists them. */
export const LAYOUT_AREAS = ['post', 'posts', 'page', 'front'];

/** A part of the check in the screen's words: an area, or a part people make (a sidebar) with its name. */
export const partWords = (part) => (part.area === 'part' ? `共通パーツ「${part.label ?? ''}」` : AREA_WORDS[part.area] ?? '');

/** Whether the check speaks of layouts (a theme's templates were chosen). */
export const hasLayouts = (report) => (report?.parts ?? []).some((p) => LAYOUT_AREAS.includes(p.area));

/** A theme's folders the screen sends, and the files kept of each (theme-import.md §12.2). */
const THEME_FOLDERS = { parts: '.html', 'block-template-parts': '.html', templates: '.html', 'block-templates': '.html', patterns: '.php' };

/**
 * The files of a theme's folder chosen whole that are sent (its parts, templates and patterns), each
 * named with its folder as the server sorts them ("templates/single.html"), and how many are not.
 * `list` are { name, path, size } (path: the File's webkitRelativePath). Also the theme's own theme.json
 * (the one right in the folder: `theme`, the list's entry, or null) and the folder's name (`folder`):
 * read here for its colours and styles (theme-import.md §13), never sent.
 */
export function folderFiles(list) {
  const picked = [];
  let skipped = 0;
  let theme = null;
  let folderName = '';
  for (const f of list ?? []) {
    const segments = String(f.path || f.name || '').split('/');
    const base = segments[segments.length - 1];
    const folder = segments.length >= 2 ? segments[segments.length - 2].toLowerCase() : '';
    if (segments.length >= 2 && folderName === '') folderName = segments[0];
    const ext = Object.hasOwn(THEME_FOLDERS, folder) ? THEME_FOLDERS[folder] : null;
    if (ext !== null && base.toLowerCase().endsWith(ext)) picked.push({ file: f, name: `${folder}/${base}` });
    else {
      if (segments.length === 2 && base.toLowerCase() === 'theme.json') theme = f;
      skipped++;
    }
  }
  return { picked, skipped, theme, folder: folderName };
}

/** The site editor's templates and parts taken at most (theme-import.md §12.6). */
export const SITE_EDITOR_MAX = 100;

/**
 * The site editor's templates and parts read from an export (`items`: { type, slug, status, theme, text }
 * of its posts), as files sent with the theme's: published ones of the theme most of them are of, each
 * slug once, SITE_EDITOR_MAX at most, each of a file's size at most. { files, theme, otherThemes }.
 */
export function siteEditorFiles(items, limits = THEME_LIMITS) {
  const bytes = { ...THEME_LIMITS, ...(limits ?? {}) }.bytes;
  const usable = (items ?? []).filter((it) => ['wp_template', 'wp_template_part'].includes(it?.type) && it.status === 'publish'
    && /^[a-z0-9][a-z0-9_-]{0,99}$/.test(String(it.slug ?? '')) && typeof it.text === 'string' && new TextEncoder().encode(it.text).length <= bytes);
  const counts = new Map();
  for (const it of usable) counts.set(String(it.theme ?? ''), (counts.get(String(it.theme ?? '')) ?? 0) + 1);
  const theme = [...counts].sort((a, b) => b[1] - a[1] || (a[0] < b[0] ? -1 : a[0] > b[0] ? 1 : 0))[0]?.[0] ?? null;
  const files = [];
  const seen = new Set();
  for (const it of usable) {
    if (String(it.theme ?? '') !== theme) continue;
    const name = `${it.type === 'wp_template' ? 'templates' : 'parts'}/${it.slug}.html`;
    if (seen.has(name) || files.length >= SITE_EDITOR_MAX) continue;
    seen.add(name);
    files.push({ name, text: it.text, edited: true });
  }
  return { files, theme, otherThemes: usable.filter((it) => String(it.theme ?? '') !== theme).length };
}

/** What was taken of an export, one line. */
export function siteEditorWords(taken) {
  if (taken.files.length === 0) return 'エクスポートファイルに、サイトエディターで変更したテンプレート・パーツはありませんでした。';
  const theme = taken.theme ? `（テーマ「${taken.theme}」）` : '';
  return `サイトエディターで変更したテンプレート・パーツ ${taken.files.length} 個${theme}を、テーマのファイルより先に使います。${taken.otherThemes > 0 ? `ほかのテーマの ${taken.otherThemes} 個は使いません。` : ''}`;
}

/** The navigations sent at most (WpThemeParts::MAX_NAVIGATIONS; theme-import.md §14.3). */
export const NAVIGATIONS_MAX = 100;

/**
 * The menus of an export (wp_navigation, theme-import.md §14.3): `items` as siteEditorItems reads them
 * (type, status, id, title, date, text). The published ones whose number is a whole number of 1 and up,
 * each number once, each text of a file's size at most, newest first (by date, then number, as WordPress
 * orders them), and how many were not taken. `site`: the export's addresses ({ blog, link, site }).
 */
export function navigationPosts(items, site, limits = THEME_LIMITS) {
  const bytes = { ...THEME_LIMITS, ...(limits ?? {}) }.bytes;
  const seen = new Set();
  const posts = [];
  let skipped = 0;
  for (const it of items ?? []) {
    if (it?.type !== 'wp_navigation' || it.status !== 'publish') continue;
    const id = /^[1-9][0-9]{0,14}$/.test(String(it.id ?? '')) ? Number(it.id) : null;
    const text = typeof it.text === 'string' ? it.text : null;
    const date = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(String(it.date ?? '')) ? String(it.date) : '';
    if (id === null || seen.has(id) || text === null || new TextEncoder().encode(text).length > bytes) {
      skipped++;
      continue;
    }
    seen.add(id);
    // (A title of 200 characters at most, by characters: the server takes 1,000 bytes.)
    posts.push({ id, title: Array.from(String(it.title ?? '')).slice(0, 200).join(''), date, text });
  }
  posts.sort((a, b) => (a.date === b.date ? b.id - a.id : a.date < b.date ? 1 : -1));
  const address = (v) => (typeof v === 'string' && /^https?:\/\/[^\s"<>\\]+$/i.test(v) && v.length <= 2000 ? v : '');
  return { posts, skipped, site: { blog: address(site?.blog), link: address(site?.link), site: address(site?.site) } };
}

/**
 * The navigations sent with the files (`files`: { name, text }): those a file names by number ("ref", or
 * the old "navigationMenuId"), and the newest (used where a menu names none and has no links of its
 * own), NAVIGATIONS_MAX at most. Undefined where the export has none.
 */
export function navigationsSent(nav, files) {
  if (!nav || nav.posts.length === 0) return undefined;
  const named = new Set();
  for (const f of files ?? []) {
    for (const m of String(f?.text ?? '').matchAll(/"(?:ref|navigationMenuId)"\s*:\s*"?([1-9][0-9]{0,14})"?/g)) named.add(Number(m[1]));
  }
  const posts = nav.posts.filter((p, i) => i === 0 || named.has(p.id)).slice(0, NAVIGATIONS_MAX);
  return { site: nav.site, posts };
}

/** The bytes of the navigations sent (weighed with the files: themeFilesProblem's extra). */
export const navigationBytes = (sent) => (sent?.posts ?? []).reduce((sum, p) => sum + new TextEncoder().encode(p.text).length, 0);

/** What was taken of an export's menus, one line (empty where it has none). */
export function navigationWords(nav) {
  const n = nav?.posts.length ?? 0;
  if (n === 0) return '';
  return `ナビゲーション（メニュー）${n} 個を、WordPress と同じ順で、ヘッダー・フッターなどのメニューに使います。`;
}

/** The site's other languages, in the screen's words. */
const LANG_WORDS = { en: '英語' };

/** A limit in bytes as the server says it (「1 MB」「4 MB」: a million bytes each, as WpThemeParts counts). */
const sizeLabel = (bytes) => `${Math.round(bytes / 100_000) / 10} MB`;

/**
 * Why the files chosen are not sent (too many, too large, none of them a part), or null. `files` are
 * { name, size } (File objects will do); `limits` the server's (GET's limits), else THEME_LIMITS.
 */
export function themeFilesProblem(files, limits = THEME_LIMITS, extra = 0) {
  const list = [...(files ?? [])];
  const max = { ...THEME_LIMITS, ...(limits ?? {}) };
  if (list.length === 0) return 'ファイルを選択してください。';
  if (list.length > max.files) return `一度に選択できるファイルは ${max.files} 個までです。ヘッダー・フッターと、その中で使われているパーツとパターンだけを選択してください。`;
  const big = list.find((f) => !(f.size <= max.bytes));
  if (big) return `「${big.name}」は大きすぎます（1 つのファイルは ${sizeLabel(max.bytes)} まで）。`;
  // (`extra`: the bytes of what is sent with them, the export's navigations.)
  const total = list.reduce((sum, f) => sum + f.size, extra);
  if (total > max.total) return `ファイルが大きすぎます（合わせて ${sizeLabel(max.total)} まで）。ヘッダー・フッターと、その中で使われているパーツとパターンだけを選択してください。`;
  // (A theme's folder: its parts and templates, named with their folders.)
  if (list.some((f) => /^(parts|templates|block-template-parts|block-templates)\/[^/]+\.html$/i.test(f.name))) return null;
  if (!list.some((f) => /\.html$/i.test(f.name))) return 'parts フォルダのヘッダー・フッター（header.html・footer.html などの .html）を選択してください。パターン（.php）だけでは作成できません。';
  return null;
}

/** What a site's part is now (GET's and the check's "now"), as one line (`name`: a part's own words, partWords). */
export function nowWords(area, now, name = AREA_WORDS[area]) {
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
  const name = partWords(part);
  switch (part.action) {
    case 'none': return `${name}にする${LAYOUT_AREAS.includes(part.area) ? 'テンプレート' : 'ファイル'}を選択していないため、${name}は変更しません。`;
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
  if (!report || !(report.counts?.write > 0)) return { ok: false, reason: `作成・変更するヘッダー・フッター${hasLayouts(report) ? '・レイアウト' : ''}がありません。` };
  const waiting = confirmNeeded(report).filter((p) => !confirmed.has(p.id));
  if (waiting.length > 0) return { ok: false, reason: `${joined(waiting.map(partWords))}を置き換えるときは、「今の下書きを置き換える」を選択してください。` };
  return { ok: true, reason: '' };
}

// Names joined as the screen says them: two with 「と」, more with 「・」.
const joined = (names) => names.join(names.length > 2 ? '・' : 'と');

/**
 * What is sent to write: the same files and choice of files as the check, each part to write with the
 * state the check saw (its revision, or null when it was not there), and the parts confirmed.
 */
export function importBody(files, report, confirmed = new Set(), navigations = undefined) {
  const expected = {};
  for (const p of report.parts ?? []) {
    if (p.action === 'create' || p.action === 'replace') expected[p.id] = p.now?.revision ?? null;
  }
  // (The navigations the check was sent with, sent again: the menus written are the ones it showed.)
  return { files, assign: report.assign, dryRun: false, expected, confirm: confirmNeeded(report).map((p) => p.id).filter((id) => confirmed.has(id)), ...(navigations === undefined ? {} : { navigations }) };
}

/** The check's summary: what was read, and what is not converted (other languages, files not read). */
export function themeSummary(report) {
  const files = report.files ?? [];
  const partsRead = files.filter((f) => f.kind === 'part').length;
  const templates = files.filter((f) => f.kind === 'template').length;
  const patterns = files.filter((f) => f.kind === 'pattern').length;
  const ignored = files.filter((f) => f.kind === 'ignored').length;
  const edited = files.filter((f) => f.edited === true).length;
  const lines = [`パーツ ${partsRead} 個${templates > 0 ? `・テンプレート ${templates} 個` : ''}${patterns > 0 ? `・パターン ${patterns} 個` : ''}を読み込みました。${edited > 0 ? `そのうち ${edited} 個はサイトエディターで変更したものです。` : ''}${ignored > 0 ? `読み込まなかったファイルが ${ignored} 個あります（下の一覧）。` : ''}`];
  const parts = report.parts ?? [];
  const named = (action) => joined(parts.filter((p) => p.action === action).map(partWords));
  const made = [];
  if (named('create') !== '') made.push(`${named('create')}の下書きを作成します。`);
  if (named('replace') !== '') made.push(`${named('replace')}の下書きを置き換えます。`);
  lines.push(made.length > 0 ? `${made.join('')}公開はしません。` : `作成・変更するヘッダー・フッター${hasLayouts(report) ? '・レイアウト' : ''}はありません。`);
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

/** The templates' files the admin may choose for a layout. */
export const templateFiles = (report) => (report.files ?? []).filter((f) => f.kind === 'template').map((f) => f.name);

/** The sources the preview shows (the converted header and footer; null where none is made). */
export function previewSources(report) {
  const out = { header: null, footer: null };
  for (const p of report.parts ?? []) {
    if (Object.hasOwn(out, p.area) && typeof p.source === 'string' && ['create', 'replace', 'same'].includes(p.action)) out[p.area] = p.source;
  }
  return out;
}

/**
 * The check as the classic theme's preview takes a plan (classic-import-core.mjs previewParts): the
 * drafts made (header, footer, each layout, the sidebars) and why a layout was not made.
 */
export function previewPlan(report) {
  const drafts = { ...previewSources(report), post: null, posts: null, page: null, front: null, sidebars: [] };
  const notMade = {};
  for (const p of report.parts ?? []) {
    const made = typeof p.source === 'string' && ['create', 'replace', 'same'].includes(p.action);
    if (LAYOUT_AREAS.includes(p.area)) {
      if (made) drafts[p.area] = p.source;
      else notMade[p.area] = p.action === 'none' ? 'テンプレートを選択していません。' : p.message ?? '作成していません。';
    } else if (p.area === 'part' && made) drafts.sidebars.push({ name: p.name, source: p.source });
  }
  return { drafts, notMade };
}

/** What the import did, one line for each part, and where to go next. */
export function resultLines(answer) {
  const written = answer?.written ?? [];
  if (written.length === 0) return [`ヘッダー・フッター${hasLayouts(answer) ? '・レイアウト' : ''}は変更していません。`];
  const byId = new Map((answer.parts ?? []).map((p) => [p.id, p]));
  return written.map((w) => `${partWords(byId.get(w.id) ?? w)}の下書きを${w.replaced ? '置き換えました' : '作成しました'}。`);
}

/** A part's link in the editor. */
export const partHref = (id) => `index.html#p=${encodeURIComponent(id)}`;
