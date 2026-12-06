// The editions' own screen (docs/design/editions.md §6, §8; docs/design/workflow.md): what it reads
// and sends, apart from the page, so the tests run it without a browser. The editions' ways are the
// server's own (/api/editions), never an edition's: the screen, opened under /e/<id>/editor/, reaches
// them at the server's root. Making one (§8.3), then managing them (§8.4): an edition's settings,
// taking one being prepared off, the switch with its look first, taking the last switch back, and
// what happened when an answer did not come (§6: the list read again).

import { STATE_WORDS } from './edition-core.mjs';

const ID = /^[a-z0-9][a-z0-9-]{0,31}$/;
const MAX_LABEL = 60;
/** What a copy may take besides the things (EditionCopy::WHAT), as the screen names them. */
export const WHAT = ['pages', 'parts', 'look', 'design'];

/**
 * Where the server's own ways are, from the editor's page: the folder above editor/, and above
 * e/<id>/ when the page is an edition's. Null when the page is not one of the editor's.
 */
export function serverRoot(pathname) {
  const m = /^(.*?\/)(?:e\/[a-z0-9][a-z0-9-]{0,31}\/)?editor\/[^/]*$/.exec(pathname);
  return m === null ? null : m[1];
}

/** The edition the page was opened in (/e/<id>/editor/…), or null. */
export function editionIn(pathname) {
  return /\/e\/([a-z0-9][a-z0-9-]{0,31})\/editor\/[^/]*$/.exec(pathname)?.[1] ?? null;
}

/**
 * The edition a page of one edition's files is about (theme.html, types.html; §8.5): the one its
 * address's #e=<id> names, else the one it was opened in (/e/<id>/editor/), or null.
 */
export function editionAbout(hash, pathname) {
  return /^#(?:.*&)?e=([a-z0-9][a-z0-9-]{0,31})(?:&|$)/.exec(hash ?? '')?.[1] ?? editionIn(pathname);
}

/** The address of a page of an edition's files from the editions' screen: beside it, the edition named after # (its own editor may not be served). */
export const editionPageHref = (page, id) => `${page}.html#e=${id}`;

/** The editions of GET /api/editions, those in the form the server writes; null when it is not that answer. */
export function readEditions(data) {
  if (data?.wge !== 1 || data.ok !== true || !Array.isArray(data.editions)) return null;
  return data.editions.filter((e) => e && typeof e.id === 'string' && ID.test(e.id) && typeof e.label === 'string' && Object.hasOwn(STATE_WORDS, e.state)).map((e) => ({
    id: e.id,
    label: e.label,
    state: e.state,
    url: typeof e.url === 'string' && /^https?:\/\//.test(e.url) ? e.url : null,
    createdAt: Number.isInteger(e.createdAt) ? e.createdAt : null,
    switchedAt: Number.isInteger(e.switchedAt) ? e.switchedAt : null,
    archivePath: typeof e.archivePath === 'string' ? e.archivePath : null,
  }));
}

/** A line under an edition's name: its state in words, and where a past one is kept. */
export function stateLine(edition) {
  if (edition.state === 'past' && edition.archivePath) return `${STATE_WORDS.past}（サイトの ${edition.archivePath}/ に残しています）`;
  if (edition.state === 'preparing') return `${STATE_WORDS.preparing}（検索には出ない下見の場所に出ます）`;
  return STATE_WORDS[edition.state];
}

/** What is wrong with the name tag and the id typed, field by field (null: nothing), as the server checks them. */
export function checkNew(label, id, taken = []) {
  const out = { label: null, id: null };
  const tag = label.trim();
  if (tag === '') out.label = '名札を入れてください（例: 2027 年のサイト）。';
  else if ([...tag].length > MAX_LABEL || /[\u0000-\u001f\u007f]/.test(tag)) out.label = `名札は 1 行で、${MAX_LABEL} 文字までです。`;
  if (id === '') out.id = 'アドレスに使う名前を入れてください（例: 2027）。';
  else if (!ID.test(id)) out.id = '英小文字・数字・ハイフンで、32 文字までです（先頭はハイフン以外）。';
  else if (taken.includes(id)) out.id = 'この名前はもう使われています。';
  return out;
}

/**
 * The body of POST /api/editions for the way chosen: "copy" (写して作る, what to copy as chosen),
 * "look" (見た目だけ写す: the theme, the types and the plugins, as filesFrom always did) or
 * "blank" (白紙から). $dryRun asks what a copy would take, and needs no name tag nor id.
 */
export function createBody({ way, label = '', id = '', from = '', what = {}, entries = [] }, dryRun = false) {
  const body = dryRun ? {} : { id, label: label.trim() };
  if (way === 'copy') {
    body.copy = { from };
    for (const key of WHAT) body.copy[key] = what[key] !== false;
    body.copy.entries = body.copy.look ? [...entries] : [];
  } else if (way === 'look' && from !== '') {
    body.filesFrom = from;
  }
  if (dryRun) body.dryRun = true;
  return body;
}

/** The plan of a copy (the answer's plan or copied), in the form the server writes; null when not. */
export function readPlan(plan) {
  if (plan === null || typeof plan !== 'object' || !Number.isInteger(plan.pages) || !Array.isArray(plan.entries)) return null;
  return plan;
}

/**
 * What a copy will take, in lines for the screen: what is copied, then what it leaves and what to
 * do after. All copies are drafts; the blog's posts stay one blog across the years.
 */
export function planLines(plan) {
  const lines = [];
  const took = [];
  if (plan.pages > 0) took.push(plan.translations > 0 ? `ページ ${plan.pages}（対訳 ${plan.translations} を含む）` : `ページ ${plan.pages}`);
  if (plan.parts > 0) took.push(`ヘッダーとフッター ${plan.parts}`);
  for (const e of plan.entries) if (e.copied && e.items > 0) took.push(`${e.label}の件 ${e.items}`);
  if (plan.media > 0) took.push(`画像 ${plan.media}`);
  if (Array.isArray(plan.look) && plan.look.length > 0) took.push('見た目');
  if (plan.design === true) took.push('書体');
  lines.push({ kind: 'took', text: took.length === 0 ? '写すものはありません。' : `写すもの: ${took.join('・')}。ページと件はどれも下書きになります。` });
  if (plan.posts > 0) lines.push({ kind: 'note', text: `ブログの記事 ${plan.posts} 件は写しません（ブログは年をまたいで 1 本です）。` });
  if (Array.isArray(plan.plugins) && plan.plugins.length > 0) {
    lines.push({ kind: 'todo', text: `プラグイン${plan.plugins.map((p) => `「${p.name}」`).join('')}は、作ったあと新しい年のサイトで有効にし直してください。` });
  }
  const skipped = Array.isArray(plan.skipped) ? plan.skipped.length : 0;
  if (skipped > 0) lines.push({ kind: 'note', text: `対訳 ${skipped} ページは写しません（元のページを削除しているため）。` });
  if (plan.mediaMissing > 0) lines.push({ kind: 'note', text: `見つからない画像が ${plan.mediaMissing} 個あります（写さずに進みます）。` });
  if (plan.links?.count > 0) {
    const sample = plan.links.sample.map((l) => l.to).filter((to) => to.startsWith('/')).slice(0, 3);
    lines.push({ kind: 'note', text: `写さないページや件を指すリンクが ${plan.links.count} 個あります${sample.length > 0 ? `（例: ${sample.join('、')}）` : ''}。そのまま残します。新しい年のサイトで同じアドレスのページを作ると、つながります。` });
  }
  return lines;
}

/** Why the server refused, in the screen's words, and which field it is about (null: the form). */
export function refusal(res) {
  const field = (f, text) => ({ field: f, text });
  switch (res?.reason) {
    case 'edition-exists': return field('id', 'この名前はもう使われています。');
    case 'edition-id': return field('id', '英小文字・数字・ハイフンで、32 文字までです。');
    case 'edition-label': return field('label', '名札は 1 行で、60 文字までです。');
    case 'edition-folder': return field('id', 'この名前の前のファイルがサーバーに残っています。運営者に片付けを頼むか、別の名前にしてください。');
    case 'edition-unknown': return field('from', '写し元の年のサイトが見つかりません。読み直してください。');
    case 'edition-copy': return field(res.key === 'copy.entries' ? 'entries' : null, typeof res.message === 'string' ? res.message : '写すものの指定が違います。');
    case 'copy-source': return field('from', '写し元の年のサイトを開けません。設定やファイルに誤りがないか、運営者に確かめてもらってください。');
    case 'busy':
    case 'edition-switching': return field(null, 'サイトの入れ替えなどが動いています。終わってからもう一度押してください。');
    case 'forbidden': return field(null, '年のサイトを作れるのは、サイトを管理する人だけです。');
    case 'no-answer': return field(null, '答えが届きませんでした。作れたかどうかを、一覧を読み直して確かめます。');
    case 'storage': return field(null, '作れませんでした。何も変えていません。もう一度押すか、運営者に知らせてください。');
    default: return field(null, typeof res?.message === 'string' && res.message ? res.message : '作れませんでした。');
  }
}

// ------------------------------------------------------------ answers, and those that did not come

/**
 * An answer as the screen reads it: the server's own (wge: 1), or a refusal in the same form. No
 * answer ("no-answer": the change may still have been made, since the server runs its writes to the
 * end, editions.md §6): the connection failed (status 0), a front stopped waiting or could not reach
 * the server (502, 503, 504, whatever its body), a server's error without its own answer, or a body
 * that could not be read (a connection cut on its way). A front's
 * refusal not in the server's form: 403 "forbidden", else "blocked" (the front does not pass the way).
 */
export function answerOf(status, data) {
  if (status === 0 || status === 502 || status === 503 || status === 504) return { ok: false, reason: 'no-answer' };
  if (data !== null && typeof data === 'object' && data.wge === 1) return data;
  // A server's error without its own answer, or a body cut on its way (2xx): what was asked may be done.
  if (status >= 500 || (status >= 200 && status < 300)) return { ok: false, reason: 'no-answer' };
  return { ok: false, reason: status === 403 ? 'forbidden' : 'blocked' };
}

/**
 * GET /api/editions as read again when an answer did not come (editions.md §6): the editions, whether
 * a switch (or another write holding the server's lock) runs, and the last switch. Null when it is
 * not that answer.
 */
export function readList(data) {
  const editions = readEditions(data);
  if (editions === null) return null;
  const l = data.lastSwitch;
  const lastSwitch = l !== null && typeof l === 'object' && Number.isInteger(l.n) && typeof l.from === 'string' && typeof l.to === 'string'
    ? { n: l.n, from: l.from, to: l.to, archivePath: typeof l.archivePath === 'string' ? l.archivePath : '', at: Number.isInteger(l.at) ? l.at : null, undone: l.undone === true, undoneAt: Number.isInteger(l.undoneAt) ? l.undoneAt : null }
    : null;
  return { editions, switching: data.switching === true, lastSwitch };
}

// What the list read again says of a change whose answer did not come: "done", "running" (the
// server's lock is held: asked again later) or "not-done". Null when the list could not be read.

/** A switch to $to: done when a switch to it newer than $before (the last one before it was asked) is recorded. */
export function switchOutcome(before, after, to) {
  if (after === null) return null;
  const last = after.lastSwitch;
  if (last !== null && (before === null || last.n > before.n) && last.to === to && !last.undone) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** Taking switch $before back: done when that switch is marked as taken back. */
export function undoOutcome(before, after) {
  if (after === null) return null;
  const last = after.lastSwitch;
  if (last !== null && last.n === before.n && last.undone) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** Making $id: done when it is listed. */
export function createOutcome(after, id) {
  if (after === null) return null;
  if (after.editions.some((e) => e.id === id)) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** Taking $id off: done when it is no longer listed. */
export function removeOutcome(after, id) {
  if (after === null) return null;
  if (after.editions.length > 0 && !after.editions.some((e) => e.id === id)) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** A time of the server (milliseconds) as the screen says it, in the viewer's own time: 2026-12-06 09:05. */
export function timeText(ms) {
  const d = new Date(ms);
  const two = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${two(d.getMonth() + 1)}-${two(d.getDate())} ${two(d.getHours())}:${two(d.getMinutes())}`;
}

// ------------------------------------------------------------ refusals of the managing ways

const REFUSED = {
  'bad-request': '送った内容の形が正しくありません。画面を開き直して、もう一度試してください。',
  busy: 'ほかの入れ替えや保存、バックアップが動いています。少し待ってから、もう一度試してください。',
  'edition-switching': 'サイトの入れ替えの最中です。終わってから、もう一度試してください。',
  'edition-unknown': 'その年のサイトが見つかりません。一覧を読み直してください。',
  'edition-first-settings': '最初の年のサイトの設定は、サーバーの設定で決まっています。画面からは変えられません（運営者が変えます）。',
  'edition-past': '過去のサイトは直せません。',
  'edition-not-preparing': '外せるのは、準備中の年のサイトだけです。',
  'edition-first': '最初の年のサイトは外せません。',
  'confirm-needed': '確かめのために打った名前が違います。外す年のサイトの「アドレスに使う名前」をそのまま打ってください。',
  'settings-changed': 'ほかの人が先にこのサイトの設定を変えました。「読み直す」を押してから、もう一度直してください。',
  'site-settings': 'サイトの設定に使えない値があります。',
  'not-a-site': 'ページのサイト（サイトの名前があるもの）ではないため、この操作は使えません。',
  'not-ready': '入れ替えの準備が整っていません。下見の問題を直してください。',
  'nothing-to-undo': '取り消せる入れ替えがありません。',
  'switch-changed': '入れ替えのあとに年のサイトの状態が変わったため、取り消せません。運営者に知らせてください。',
  'edition-unserved': 'サーバーの設定に誤りがあり、年のサイトを開けません。運営者に知らせてください。',
  'backup-failed': '入れ替えの前のバックアップを取れませんでした。何も変えていません。運営者に知らせてください。',
  storage: 'サーバーに保存できませんでした。何も変えていません。運営者に知らせてください。',
  forbidden: '年のサイトを管理できるのは、サイトを管理する人だけです。',
  unauthenticated: 'ログインが切れました。ログインし直してから、もう一度試してください。',
  blocked: 'この操作の道が、サーバーまで通っていません。運営者に知らせてください。',
  'no-answer': '答えが届きませんでした。',
};

/** A refusal of a managing way in the screen's words; the server's detail where the words name only the kind of problem. */
export function manageRefusal(res, fallback = 'うまくいきませんでした。もう一度試してください。') {
  const reason = res?.reason;
  const message = typeof res?.message === 'string' && res.message !== '' ? res.message : null;
  if (reason === 'retire-path') return problemWords({ reason, path: res.path, message: message ?? undefined });
  const words = typeof reason === 'string' && Object.hasOwn(REFUSED, reason) ? REFUSED[reason] : null;
  if (words === null) return message ?? fallback;
  if ((reason === 'storage' || reason === 'backup-failed') && message !== null) return `${words}（${message}）`;
  return words;
}

// ------------------------------------------------------------ an edition's settings (§4)

/** The settings, as GET …/settings says them (editions.md §4). */
export const SETTING_KEYS = ['name', 'nameEn', 'nameJa', 'langs', 'icon', 'image', 'pageType', 'blogTitle'];
/** The site's languages as the screen offers them (Site::parseLangs: ja and en, the main one first). */
export const LANG_CHOICES = [['', '日本語だけ'], ['ja,en', '日本語と英語（日本語が主）'], ['en,ja', '英語と日本語（英語が主）']];
const MAX_NAME = 120;
// Site::SHARED: a path from the site's root, or an http(s) address.
const SHARED = /^(?:https?:\/\/[^\s"<>]+|\/(?!\/)(?:[A-Za-z0-9._~-]+\/)*[A-Za-z0-9._~-]+(?:\?[A-Za-z0-9._~=&%-]*)?)$/;
const CONTROL = /[\u0000-\u001f\u007f]/;
const oneLine = (value, max) => [...value].length <= max && !CONTROL.test(value);

/** GET …/settings read: every key a string ("" for none), whether they are the environment's, why the file could not be read, and its hash. */
export function readSettings(data) {
  if (data?.ok !== true || data.settings === null || typeof data.settings !== 'object') return null;
  const settings = Object.fromEntries(SETTING_KEYS.map((k) => [k, typeof data.settings[k] === 'string' ? data.settings[k].trim() : '']));
  return {
    settings,
    fromEnvironment: data.fromEnvironment === true,
    problem: typeof data.problem === 'string' && data.problem !== '' ? data.problem : null,
    hash: typeof data.hash === 'string' && /^[0-9a-f]{64}$/.test(data.hash) ? data.hash : null,
  };
}

/** The main language's name is the site's name; the other one's is said apart (Site::parseNames). */
export function otherNameKey(langs) {
  const l = langs.replace(/\s/g, '');
  return l === 'ja,en' ? 'nameEn' : l === 'en,ja' ? 'nameJa' : null;
}

/**
 * What is wrong with the settings, field by field, as the server checks them (Editions::checkSettings):
 * and against those read ($before, unless the file could not be read), what the server refuses because
 * the kind of site would change (editions.md §4): a name given or taken away, a blog's name taken away,
 * a blog given to what has no site's name. A blog given to a site is let through (the server allows it
 * while none of its pages would become a post, which it alone can tell).
 */
export function settingsProblems(s, before = null) {
  const out = {};
  if (before !== null && before.name === '' && s.name !== '') out.name = 'このサイトはサイトの名前の無い形（ブログだけなど）なので、名前は付けられません（サイトの種類が変わるため）。';
  else if (before !== null && before.name !== '' && s.name === '') out.name = 'サイトの名前は空にできません（サイトの種類が変わるため）。';
  else if (s.name !== '' && !oneLine(s.name, MAX_NAME)) out.name = `1 行で ${MAX_NAME} 文字までにしてください。`;
  if (before !== null && before.blogTitle !== '' && s.blogTitle === '') out.blogTitle = 'ブログの名前は空にできません（サイトの種類が変わるため）。';
  else if (before !== null && before.blogTitle === '' && s.blogTitle !== '' && (before.name === '' || s.name === '')) out.blogTitle = 'サイトの名前の無いサイトには、ブログを付けられません（サイトの種類が変わるため）。';
  else if (s.blogTitle !== '' && !oneLine(s.blogTitle, MAX_NAME)) out.blogTitle = `1 行で ${MAX_NAME} 文字までにしてください。`;
  // The rest is read only for a site with a name.
  if (s.name === '') return out;
  const langs = s.langs.replace(/\s/g, '');
  if (langs !== '' && langs !== 'ja,en' && langs !== 'en,ja') out.langs = '言語は「日本語だけ」「日本語と英語」「英語と日本語」から選んでください。';
  const other = otherNameKey(langs);
  if (other !== null && s[other] !== '' && !oneLine(s[other], MAX_NAME)) out[other] = `1 行で ${MAX_NAME} 文字までにしてください。`;
  for (const k of ['icon', 'image']) {
    if (s[k] !== '' && (new TextEncoder().encode(s[k]).length > 2000 || !SHARED.test(s[k]))) out[k] = 'サイトの根からの道（/img/icon.png の形）か、http:// か https:// で始まるアドレスにしてください。';
  }
  if (s.pageType !== '' && s.pageType !== 'website' && s.pageType !== 'article') out.pageType = '「サイト」か「記事」を選んでください。';
  return out;
}

/** Whether two sets of settings say the same (each value trimmed, as the server keeps it). */
export function sameSettings(a, b) {
  return SETTING_KEYS.every((k) => (a[k] ?? '').trim() === (b[k] ?? '').trim());
}

/** The body of POST …/settings: the values (trimmed; "" leaves one out) and the hash read (null: there was no file). */
export function settingsBody(s, hash) {
  return { settings: Object.fromEntries(SETTING_KEYS.map((k) => [k, (s[k] ?? '').trim()])), expectedHash: hash };
}

/**
 * The server's refusal of the settings (422 site-settings with the key; editions.md §4), on the field
 * it names. Its own words where it says them in Japanese (the kind of site), else the screen's.
 */
export function settingsRefusal(res) {
  if (res?.reason !== 'site-settings') return { field: null, text: manageRefusal(res, '保存できませんでした。もう一度試してください。') };
  const key = SETTING_KEYS.includes(res.key) ? res.key : null;
  const message = typeof res.message === 'string' ? res.message : '';
  if (/[぀-ヿ一-鿿]/.test(message)) return { field: key, text: message };
  const words = {
    name: `1 行で ${MAX_NAME} 文字までにしてください。`,
    nameEn: `1 行で ${MAX_NAME} 文字までにしてください。`,
    nameJa: `1 行で ${MAX_NAME} 文字までにしてください。`,
    blogTitle: `1 行で ${MAX_NAME} 文字までにしてください。`,
    langs: '言語は「日本語だけ」「日本語と英語」「英語と日本語」から選んでください。',
    icon: 'サイトの根からの道（/img/icon.png の形）か、http:// か https:// で始まるアドレスにしてください。',
    image: 'サイトの根からの道（/img/ogp.png の形）か、http:// か https:// で始まるアドレスにしてください。',
    pageType: '「サイト」か「記事」を選んでください。',
  };
  return { field: key, text: key === null ? `${REFUSED['site-settings']}${message ? `（${message}）` : ''}` : words[key] };
}

// ------------------------------------------------------------ the switch (§9)

// Editions::ARCHIVE and ARCHIVE_RESERVED: the past one's folder in the site.
const ARCHIVE = /^[a-z0-9][a-z0-9-]{0,63}(?:\/[a-z0-9][a-z0-9-]{0,63})?$/;
const ARCHIVE_RESERVED = ['media', 'blog', '_wge'];
// EditionSwitch::COPY_PATH: a path from the site's root, as copy and retire take them.
const COPY_PATH = /^[A-Za-z0-9_][A-Za-z0-9._-]*(?:\/[A-Za-z0-9_][A-Za-z0-9._-]*)*$/;

/** What is wrong with the folder the live site is kept in (null: nothing), as the server checks it; $taken: the past ones' first folders. */
export function archivePathProblem(path, taken = []) {
  if (path === '') return '今のサイトを残すフォルダの名前を入れてください（例: 2026）。';
  if (!ARCHIVE.test(path) || ARCHIVE_RESERVED.includes(path.split('/')[0])) {
    return '英小文字・数字・ハイフンの名前を 1 つか 2 つ（「2026」や「archive/2026」）にしてください。media・blog・_wge では始められません。';
  }
  if (taken.includes(path.split('/')[0])) return `${path.split('/')[0]}/ はほかの過去のサイトが使っています。別の名前にしてください。`;
  return null;
}

/** A path from the site's root typed by hand (a file to copy or take off), or null when it cannot be one. */
export function rootPathOf(typed) {
  const p = typed.trim().replace(/^\/+/, '').replace(/\/+$/, '');
  return p.length <= 300 && COPY_PATH.test(p) ? p : null;
}

const strings = (v) => (Array.isArray(v) ? v.filter((x) => typeof x === 'string') : []);
const count = (v) => (Number.isInteger(v) && v > 0 ? v : 0);
const named = (v) => {
  if (typeof v === 'string' && v !== '') return { id: v, label: v };
  if (v !== null && typeof v === 'object' && typeof v.id === 'string') return { id: v.id, label: typeof v.label === 'string' && v.label.trim() !== '' ? v.label.trim() : v.id };
  return null;
};
const postsOf = (v) => (Array.isArray(v) ? v.filter((p) => p && typeof p.id === 'string').map((p) => ({
  id: p.id,
  title: typeof p.title === 'string' && p.title.trim() !== '' ? p.title.trim() : p.id,
  published: p.published === true,
  deleted: p.deleted === true,
})) : []);
const pendingOf = (v) => (v !== null && typeof v === 'object' ? { schedules: count(v.schedules), requests: count(v.requests), unpublished: count(v.unpublished), changed: count(v.changed) } : null);

/** The problems of a look (or of taking a switch back), as the server writes them. */
export function readProblems(v) {
  return Array.isArray(v) ? v.filter((p) => p && typeof p.reason === 'string').map((p) => ({
    reason: p.reason,
    message: typeof p.message === 'string' ? p.message : undefined,
    path: typeof p.path === 'string' ? p.path : undefined,
    id: typeof p.id === 'string' ? p.id : undefined,
    ids: Array.isArray(p.ids) ? strings(p.ids) : undefined,
  })) : [];
}

/**
 * The look before a switch (POST …/switch/preview, editions.md §9), as the screen reads it; null for a
 * refusal (400, 404, 422 retire-path: said by manageRefusal). When an edition could not be opened, the
 * look has its ids alone and no lists ("opened" false).
 */
export function readPreview(data) {
  if (data?.ok !== true) return null;
  const o = data;
  const posts = o.posts !== null && typeof o.posts === 'object' ? o.posts : {};
  const pending = o.pending !== null && typeof o.pending === 'object' ? o.pending : {};
  const stubs = o.stubs !== null && typeof o.stubs === 'object' ? o.stubs : {};
  const archive = o.archive !== null && typeof o.archive === 'object' && typeof o.archive.path === 'string'
    ? { path: o.archive.path, url: typeof o.archive.url === 'string' && /^https?:\/\//.test(o.archive.url) ? o.archive.url : null }
    : null;
  return {
    ready: o.ready === true,
    opened: Array.isArray(o.outside),
    from: named(o.from),
    to: named(o.to),
    archive,
    problems: readProblems(o.problems),
    outside: Array.isArray(o.outside) ? o.outside.filter((x) => x && typeof x.path === 'string').map((x) => ({ path: x.path, exists: x.exists !== false, pages: strings(x.pages) })) : [],
    rootOther: Array.isArray(o.rootOther) ? o.rootOther.filter((x) => x && typeof x.path === 'string').map((x) => ({ path: x.path, kind: x.kind === 'dir' ? 'dir' : 'file', referenced: x.referenced === true })) : [],
    rootOtherTruncated: o.rootOtherTruncated === true,
    copy: strings(o.copy),
    retire: strings(o.retire),
    move: postsOf(posts.move),
    prepared: postsOf(posts.prepared),
    pending: { from: pendingOf(pending.from), to: pendingOf(pending.to) },
    stubs: { count: count(stubs.count), sample: strings(stubs.sample).slice(0, 20) },
  };
}

/**
 * The rows of the files and folders the server did not write, one row a path, in the order of their
 * paths: every one at the root that may be copied or taken off (rootOther), and every path the live
 * pages point to (outside). A path in a folder listed is said under that folder's row (copying or
 * taking off the folder takes it too); one only a page names may not be at the root ("exists").
 */
export function fileRows(preview) {
  const rows = new Map();
  for (const r of preview.rootOther) rows.set(r.path, { path: r.path, kind: r.kind, exists: true, referenced: r.referenced, pages: [], inside: [] });
  const dirs = [...rows.values()].filter((r) => r.kind === 'dir');
  for (const o of preview.outside) {
    const same = rows.get(o.path);
    if (same !== undefined) {
      same.pages = o.pages;
      continue;
    }
    const dir = dirs.find((d) => o.path.startsWith(`${d.path}/`));
    if (dir !== undefined) {
      dir.inside.push({ path: o.path, pages: o.pages });
      continue;
    }
    rows.set(o.path, { path: o.path, kind: null, exists: o.exists, referenced: true, pages: o.pages, inside: [] });
  }
  return [...rows.values()].sort((a, b) => (a.path < b.path ? -1 : a.path > b.path ? 1 : 0));
}

/** The prepared edition's posts to choose for: those not deleted there (a deleted one goes as dropped, never asked). */
export function postsToChoose(preview) {
  return preview.prepared.filter((p) => !p.deleted);
}

/**
 * The body of the look and of the switch (they are sent the same): the folder, what to copy and to
 * take off the root (per path: "copy" or "retire"; "none" sends nothing), and the prepared posts kept
 * or dropped (per id). Sorted, so the same choices make the same body.
 */
export function switchBody({ archivePath, files = {}, posts = {} }) {
  const sorted = (o, v) => Object.entries(o).filter(([, w]) => w === v).map(([k]) => k).sort();
  return { archivePath: archivePath.trim(), copy: sorted(files, 'copy'), retire: sorted(files, 'retire'), keepPosts: sorted(posts, 'keep'), dropPosts: sorted(posts, 'drop') };
}

/** A problem of the look (or of taking a switch back), in the screen's words: what is wrong, and what to do. */
export function problemWords(p) {
  const path = p.path ? `「${p.path}」` : '';
  const id = p.id ? `「${p.id}」` : '';
  switch (p.reason) {
    case 'not-preparing': return '入れ替えられるのは、準備中の年のサイトだけです。';
    case 'archive-path': return '今のサイトを残すフォルダの名前は、英小文字・数字・ハイフンの名前を 1 つか 2 つにしてください（例: 2026）。media・blog・_wge では始められません。';
    case 'archive-taken': return `今のサイトを残すフォルダの名前が、サイトの中でもう使われています。別の名前にしてください。${p.message ? `（${p.message}）` : ''}`;
    case 'path-reserved': return `新しく公開するページ${path}の場所が、過去のサイトのフォルダと重なります。そのページのアドレスか、今のサイトを残すフォルダの名前を変えてください。`;
    case 'path-occupied': return `サイトの根に、この編集サーバーが書いていないファイル${path}があり、公開するページとぶつかります。そのファイルを片付けるよう、運営者に頼んでください。`;
    case 'copy-path': return `${path}は過去のフォルダへ写せません。${p.message ?? ''}`;
    case 'retire-path': return `${path}は根から外せません。${p.message ?? ''}`;
    case 'blog-needed': return '今のサイトのブログの記事を移す先に、ブログがありません。新しいサイトの「設定」で「ブログの名前」を入れてください。';
    case 'post-unknown': return `準備中のサイトに記事${id}がありません。下見をやり直してください。`;
    case 'post-decision':
      if (p.ids !== undefined) return `準備中のサイトの記事が、あと ${p.ids.length} 件選ばれていません。下の「ブログの記事」で 1 件ずつ「残す」か「消す」を選んでください。`;
      return `記事${id}が「残す」と「消す」の両方になっています。どちらか 1 つにしてください。`;
    case 'post-conflict': return `記事${id}と同じアドレスのページが、もう一方のサイトにあります。どちらかのページを消すか、運営者に相談してください。`;
    case 'retired-missing': return `入れ替えで根から外したファイル${path}の控えがサーバーに無いため、根に戻せません。運営者に知らせてください。`;
    case 'edition-unserved': return 'サーバーの設定に誤りがあり、年のサイトを開けません。運営者に知らせてください。';
    case 'not-a-site': return '入れ替えられるのは、ページのサイト（サイトの名前があるもの）どうしだけです。';
    default: return p.message ?? `問題があります（${p.reason}）。`;
  }
}

/** What waits in an edition, in words ("" for nothing): it does not stop a switch. */
export function pendingWords(p) {
  if (p === null) return '';
  return [
    p.schedules > 0 && `公開の予約 ${p.schedules} 件`,
    p.requests > 0 && `開いている公開の依頼 ${p.requests} 件`,
    p.unpublished > 0 && `公開したことのないページ ${p.unpublished} 件`,
    p.changed > 0 && `公開のあと書き換えた下書き ${p.changed} 件`,
  ].filter(Boolean).join('・');
}

/** What a switch did (its answer), in lines under the line that says it was done. */
export function switchDetails(a) {
  const list = (k) => strings(a?.[k]);
  const stubs = count(a?.stubs?.count);
  return [
    list('moved').length > 0 && `ブログの記事 ${list('moved').length} 件を、新しい公開中のサイトへ移しました（記事のアドレスは変わりません）。`,
    list('kept').length > 0 && `準備中のサイトで書いた記事 ${list('kept').length} 件を残しました。`,
    list('dropped').length > 0 && `準備中のサイトで書いた記事 ${list('dropped').length} 件を消しました（削除したものの一覧から戻せます）。`,
    list('copied').length > 0 && `過去のフォルダへ写したもの: ${list('copied').join('、')}`,
    list('retired').length > 0 && `根から外したもの: ${list('retired').join('、')}（過去のフォルダに写してあります。取り消すと根に戻ります）`,
    stubs > 0 && `無くなったページの場所に、過去のフォルダへ案内するページを ${stubs} 件置きました。`,
    list('leftInPreview').length > 0 && `下見の場所に残ったファイル: ${list('leftInPreview').join('、')}`,
  ].filter(Boolean);
}

/** The look before taking the last switch back (POST /api/editions/undo-switch with dryRun, or its 409 not-ready). */
export function readUndoLook(data) {
  if (data === null || typeof data !== 'object' || !('ready' in data)) return null;
  return {
    ready: data.ready === true && data.ok !== false,
    problems: readProblems(data.problems),
    back: strings(data.postsBack).length,
    stay: strings(data.postsStay).length,
    stubs: count(data.stubs?.count),
    retired: strings(data.retired),
  };
}

/** What taking a switch back did (its answer), in lines; $archivePath: the folder it was kept in. */
export function undoDetails(a, archivePath) {
  const left = strings(a?.leftInArchive);
  return [
    count(a?.stubsRemoved) > 0 && `入れ替えで置いた案内ページ ${count(a.stubsRemoved)} 件を消しました。`,
    strings(a?.retiredBack).length > 0 && `根から外していたもの ${strings(a.retiredBack).length} 件を根に戻しました。`,
    left.length > 0 && `過去のフォルダ ${archivePath}/ に、入れ替えで書いたもの以外のファイルが残っています: ${left.join('、')}`,
  ].filter(Boolean);
}
