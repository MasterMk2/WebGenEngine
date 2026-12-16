// The editions' own screen (docs/design/editions.md §6, §8; docs/design/workflow.md): what it reads
// and sends, apart from the page, so the tests run it without a browser. The editions' ways are the
// server's own (/api/editions), never an edition's: the screen, opened under /e/<id>/editor/, reaches
// them at the server's root. Making one (§8.3), then managing them (§8.4): an edition's settings,
// taking one being prepared off, the switch with its look first, taking the last switch back, and
// what happened when an answer did not come (§6: the list read again). How each is shown (§8.6):
// public, noindex or private (a live one private is stopped), what changing it does, the front's way
// in to show a private one to members, and what is left where one was served.

import { FOLDER, STATE_WORDS, editable } from './edition-core.mjs';

export { editable };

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
    // How it is shown (§5.1); a server before it says nothing: its state's own.
    visibility: VISIBILITIES.includes(e.visibility) ? e.visibility : OWN_VISIBILITY[e.state],
    leftPublic: Number.isInteger(e.leftPublic) && e.leftPublic > 0 ? e.leftPublic : 0,
    foreign: Number.isInteger(e.foreign) && e.foreign > 0 ? e.foreign : 0,
    // Kept in its own folder (editions.md §14.2): said only then, so the list is as before without.
    ...(typeof e.folder === 'string' && FOLDER.test(e.folder) ? { folder: e.folder } : {}),
    // A private one on a server on its own (standalone-editions.md §3): where whoever is signed in sees it.
    ...(typeof e.viewUrl === 'string' && /^https?:\/\//.test(e.viewUrl) ? { viewUrl: e.viewUrl } : {}),
    // What tells it from any other (edition-rename.md §3.4), sent back with the writes of it: a server on its own's.
    ...(typeof e.key === 'string' && /^[0-9]{1,16}-[0-9a-f]{12}$/.test(e.key) ? { key: e.key } : {}),
    // Its old ids still sent on to it (edition-rename.md §3.3): said only where there are any.
    ...(Array.isArray(e.renamedFrom) && e.renamedFrom.some((old) => typeof old === 'string' && ID.test(old)) ? { renamedFrom: e.renamedFrom.filter((old) => typeof old === 'string' && ID.test(old)) } : {}),
    // And the old public folders still sending on to its folder (edition-rename.md §4.3), likewise.
    ...(Array.isArray(e.folderRenamedFrom) && e.folderRenamedFrom.some((old) => typeof old === 'string' && ARCHIVE.test(old)) ? { folderRenamedFrom: e.folderRenamedFrom.filter((old) => typeof old === 'string' && ARCHIVE.test(old)) } : {}),
  }));
}

/** Where an edition kept in its own folder is seen: its address, else the folder in the site. */
const folderPlace = (e) => (e.url ?? `サイトの ${e.folder}/`);

/**
 * A line under an edition's name: its state in words, and where a past one is kept. `list` (readList):
 * on a server on its own one being prepared has no preview site (standalone-editions.md §2.2).
 */
export function stateLine(edition, list = null) {
  const v = edition.visibility ?? OWN_VISIBILITY[edition.state];
  // In its own folder (§14.12): where it is seen, and a past one there may be edited.
  if (edition.folder && edition.state !== 'preparing') {
    if (edition.state === 'past') {
      return v === 'private' ? `${STATE_WORDS.past}（非公開。サイトの ${edition.folder}/ には表示していません。編集できます）` : `${STATE_WORDS.past}（${folderPlace(edition)} に公開しています。編集できます）`;
    }
    if (v === 'private') return `${STATE_WORDS.live}（公開を停止しています。サイトの ${edition.folder}/ には表示していません）`;
    return `${STATE_WORDS.live}（${folderPlace(edition)} に公開しています${v === 'noindex' ? '。検索エンジンには表示されません' : ''}）`;
  }
  if (edition.state === 'past' && edition.archivePath) {
    return v === 'private' ? `${STATE_WORDS.past}（非公開。サイトの ${edition.archivePath}/ には表示していません）` : `${STATE_WORDS.past}（サイトの ${edition.archivePath}/ に残しています）`;
  }
  if (edition.state === 'preparing') {
    if (v === 'private') return `${STATE_WORDS.preparing}（非公開。「関係者に見せる」からだけ見られます）`;
    if (list?.standalone === true) return `${STATE_WORDS.preparing}（公開を切り替えるまで、サイトには表示されません）`;
    if (v === 'public') return `${STATE_WORDS.preparing}（確認用サイトに表示。検索エンジンにも表示されます）`;
    return `${STATE_WORDS.preparing}（確認用サイトに表示。検索エンジンには表示されません）`;
  }
  if (edition.state === 'live' && v === 'private') return `${STATE_WORDS.live}（公開を停止しています）`;
  if (edition.state === 'live' && v === 'noindex') return `${STATE_WORDS.live}（検索エンジンには表示されません）`;
  return STATE_WORDS[edition.state];
}

/** What is wrong with the name tag and the id typed, field by field (null: nothing), as the server checks them. */
export function checkNew(label, id, taken = []) {
  const out = { label: null, id: null };
  const tag = label.trim();
  if (tag === '') out.label = '表示名を入力してください（例: 2027 年度）。';
  else if ([...tag].length > MAX_LABEL || /[\u0000-\u001f\u007f]/.test(tag)) out.label = `表示名は 1 行、${MAX_LABEL} 文字以内にしてください。`;
  if (id === '') out.id = 'アドレスに使う名前を入力してください（例: 2027）。';
  else if (!ID.test(id)) out.id = '英小文字・数字・ハイフンで、32 文字以内にしてください（先頭にハイフンは使えません）。';
  else if (taken.includes(id)) out.id = 'この名前はすでに使われています。';
  return out;
}

/**
 * The body of POST /api/editions for the way chosen: "copy" (写して作る, what to copy as chosen),
 * "look" (見た目だけ写す: the theme, the types and the plugins, as filesFrom always did) or
 * "blank" (白紙から). $dryRun asks what a copy would take, and needs no name tag nor id.
 */
export function createBody({ way, label = '', id = '', from = '', what = {}, entries = [], first = null }, dryRun = false) {
  const body = dryRun ? {} : { id, label: label.trim() };
  // The first time on a server on its own, the site as it is named too (standalone-editions.md §2.3).
  if (first !== null) body.first = { id: first.id, label: first.label.trim() };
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
  if (plan.pages > 0) took.push(plan.translations > 0 ? `ページ ${plan.pages}（翻訳 ${plan.translations} を含む）` : `ページ ${plan.pages}`);
  if (plan.parts > 0) took.push(`ヘッダーとフッター ${plan.parts}`);
  for (const e of plan.entries) if (e.copied && e.items > 0) took.push(`${e.label}のデータ ${e.items}`);
  if (plan.media > 0) took.push(`画像 ${plan.media}`);
  if (Array.isArray(plan.look) && plan.look.length > 0) took.push('見た目');
  if (plan.design === true) took.push('フォント');
  lines.push({ kind: 'took', text: took.length === 0 ? 'コピーする内容はありません。' : `コピーする内容: ${took.join('・')}。ページとデータはすべて下書きになります。` });
  if (plan.posts > 0) lines.push({ kind: 'note', text: `ブログの記事 ${plan.posts} 件はコピーしません（ブログはエディションをまたいで共通です）。` });
  if (Array.isArray(plan.plugins) && plan.plugins.length > 0) {
    lines.push({ kind: 'todo', text: `プラグイン${plan.plugins.map((p) => `「${p.name}」`).join('')}は、作成後に新しいエディションで有効にし直してください。` });
  }
  const skipped = Array.isArray(plan.skipped) ? plan.skipped.length : 0;
  if (skipped > 0) lines.push({ kind: 'note', text: `翻訳ページ ${skipped} 件はコピーしません（元のページが削除されているため）。` });
  if (plan.mediaMissing > 0) lines.push({ kind: 'note', text: `見つからない画像が ${plan.mediaMissing} 個あります（コピーせずに進めます）。` });
  if (plan.links?.count > 0) {
    const sample = plan.links.sample.map((l) => l.to).filter((to) => to.startsWith('/')).slice(0, 3);
    lines.push({ kind: 'note', text: `コピーしないページやデータへのリンクが ${plan.links.count} 個あります${sample.length > 0 ? `（例: ${sample.join('、')}）` : ''}。リンクはそのまま残ります。新しいエディションで同じアドレスのページを作成すると、リンク先が表示されます。` });
  }
  return lines;
}

/** Why the server refused, in the screen's words, and which field it is about (null: the form). */
export function refusal(res) {
  const field = (f, text) => ({ field: f, text });
  switch (res?.reason) {
    case 'edition-exists': return field('id', 'この名前はすでに使われています。');
    case 'edition-id': return field('id', '英小文字・数字・ハイフンで、32 文字以内にしてください。');
    case 'edition-label': return field('label', '表示名は 1 行、60 文字以内にしてください。');
    // The data folder of an edition renamed since keeps its first id's name (edition-rename.md §3.2).
    case 'edition-folder': return field('id', typeof res.by?.label === 'string' ? `この名前のデータのフォルダは、名前を変更したエディション「${res.by.label}」が使っています。別の名前にしてください。` : '以前この名前で作成したファイルがサーバーに残っています。別の名前にするか、サーバー管理者に削除を依頼してください。');
    case 'edition-id-renamed': return field('id', typeof res.message === 'string' && res.message ? `${res.message}。` : 'この名前は、名前を変更したエディションの古いアドレスとして使っています。別の名前にしてください。');
    case 'edition-unknown': return field('from', 'コピー元のエディションが見つかりません。再読み込みしてください。');
    case 'edition-copy': return field(res.key === 'copy.entries' ? 'entries' : null, typeof res.message === 'string' ? res.message : 'コピーする内容の指定が正しくありません。');
    case 'copy-source': return field('from', 'コピー元のエディションを開けません。設定やファイルに誤りがないか、サーバー管理者に確認を依頼してください。');
    // The one chosen to copy from has another id since this screen read the list (edition-rename.md §8.2).
    case 'edition-changed': return field('from', 'コピー元に選んだエディションの名前が、この画面を開いたあとに変更されました（その名前は、今は別のエディションのものです）。何も作成していません。一覧を再読み込みしてから、もう一度選んでください。');
    case 'busy':
    case 'edition-switching': return field(null, '公開の切り替えなどの処理中です。終わってから、もう一度押してください。');
    case 'forbidden': return field(null, 'エディションを作成できるのは、サイトの管理者だけです。');
    case 'no-answer': return field(null, 'サーバーから応答がありませんでした。作成できたかどうかを、一覧を再読み込みして確認します。');
    case 'storage': return field(null, '作成できませんでした（何も変更していません）。もう一度押すか、サーバー管理者に連絡してください。');
    default: return field(null, typeof res?.message === 'string' && res.message ? res.message : '作成できませんでした。');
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
    ? {
      n: l.n, from: l.from, to: l.to, archivePath: typeof l.archivePath === 'string' ? l.archivePath : '', at: Number.isInteger(l.at) ? l.at : null, undone: l.undone === true, undoneAt: Number.isInteger(l.undoneAt) ? l.undoneAt : null,
      // What it was (§14.14): a move to folders or a switch between folders, said only then (none: a switch at the root).
      ...(typeof l.kind === 'string' ? { kind: l.kind, folder: typeof l.folder === 'string' && FOLDER.test(l.folder) ? l.folder : null } : {}),
    }
    : null;
  // The front's way in to view a private one (§8.6), or why there is none.
  const viewLink = typeof data.viewLink === 'string' && /^https?:\/\/[^\s"<>{}]*\{id\}[^\s"<>{}]*$/.test(data.viewLink) ? data.viewLink : null;
  const viewOff = ['origin-missing', 'link-missing', 'same-host'].includes(data.viewOff) ? data.viewOff : null;
  // A server on its own (standalone-editions.md §2.3): its first may be made here, and why there are none, if none may be.
  return { editions, switching: data.switching === true, lastSwitch, viewLink, viewOff, top: readTop(data.top), standalone: data.standalone === true,
    unavailable: typeof data.unavailable === 'string' && data.unavailable !== '' ? data.unavailable : null,
    // The site at the root before the ledger is made (§0.8), said apart from the editions (none yet).
    current: editions.length === 0 ? readCurrent(data.current) : null };
}

// ------------------------------------------------------------ the site at the root, before the ledger (standalone-editions.md §0.8)

/**
 * The site at the root as a server on its own says it while it keeps no ledger: the live first edition
 * it becomes when the next one is made (at the root, its address as it is), under the name it takes by
 * default (the year in the site's time zone). A row of the list, said to be provisional; null when the
 * answer says none (a front, MySQL, a server before it).
 */
export function readCurrent(c) {
  if (c === null || typeof c !== 'object' || typeof c.id !== 'string' || !ID.test(c.id) || typeof c.label !== 'string' || checkNew(c.label, c.id).label !== null) return null;
  return {
    id: c.id, label: c.label, state: 'live', url: typeof c.url === 'string' && /^https?:\/\//.test(c.url) ? c.url : null,
    createdAt: null, switchedAt: null, archivePath: null, visibility: 'public', leftPublic: 0, foreign: 0, provisional: true,
  };
}

/** The rows of the list: the editions, or before there are any, the site at the root (null: none). */
export const rowsOf = (editions, current) => (editions.length === 0 && current !== null ? [current] : editions);

/**
 * The site at the root's row under the name its fields hold ($first), the one it is made with, while
 * that name is right; else under the one the server said (null: none).
 */
export function shownCurrent(current, first) {
  if (current === null || first === null) return current;
  const named = firstProblems(first, '');
  return named.label === null && named.id === null ? { ...current, id: first.id, label: first.label.trim() } : current;
}

/**
 * What is wrong with the name of the site at the root the first time (null: nothing), field by field: as
 * checkNew, and its address name the next one's too. That happens early in a year (the year's default is
 * the one being made): said at the site at the root's field, which may be renamed (or the next one).
 */
export function firstProblems(first, newId) {
  const out = checkNew(first.label, first.id);
  if (out.id === null && newId !== '' && first.id === newId) out.id = 'アドレスに使う名前が、次のエディションと同じです。今のサイトか次のエディションのどちらかを、別の名前にしてください。';
  return out;
}

/**
 * The line above the site at the root's fields: under what name it becomes the live edition, while they
 * are folded ($first: what they hold); null (open, or a name not yet right): that alone.
 */
export function firstSummary(first) {
  const named = first === null ? null : firstProblems(first, '');
  if (named === null || named.label !== null || named.id !== null) return '今のサイトは公開中のエディションになります。URL は変わりません。';
  return `今のサイトは「${first.label.trim()}」（アドレスに使う名前: ${first.id}）として、公開中のエディションになります。URL は変わりません。`;
}

/** What the row of the site at the root says under it, before the ledger. */
export const PROVISIONAL_NOTE = '次のエディションを作成すると、今のサイトはこの名前で公開中のエディションになります（URL は変わりません）。名前は、作成する前は下の「今のサイトの名前を変更」で、作成したあとはこの行の「名前を変更」で変更できます。';

/**
 * The page at the site's top (editions.md §14.6) as the list says it: where it sends (id, and that
 * edition's address), whether it says the site is stopped, and whether it is as it was put ("ok"),
 * changed by hand ("changed") or not there ("missing"). Null where there is none (the root's way).
 */
export function readTop(t) {
  if (t === null || typeof t !== 'object' || typeof t.id !== 'string' || !ID.test(t.id)) return null;
  return {
    id: t.id,
    url: typeof t.url === 'string' && /^https?:\/\//.test(t.url) ? t.url : null,
    kind: t.kind === 'stopped' || t.stopped === true ? 'stopped' : 'redirect',
    state: ['ok', 'changed', 'missing'].includes(t.state) ? t.state : 'ok',
    // The site's top's own address, said only where the editions are at addresses of their own (§14.11.4).
    ...(typeof t.rootUrl === 'string' && /^https?:\/\//.test(t.rootUrl) ? { rootUrl: t.rootUrl } : {}),
  };
}

// ------------------------------------------------------------ editions in folders (§14)

/** Whether the live one is kept in its own folder (the site's top sends on to one). */
export const inFolders = (list) => list.editions.some((e) => e.state === 'live' && e.folder);

/** The folders another edition has, and the past ones' first folders at the root: not for $id (§14.2). */
export function foldersTaken(editions, id) {
  const out = new Set();
  for (const e of editions) {
    if (e.id === id) continue;
    if (e.folder) out.add(e.folder);
    if (e.state === 'past' && e.archivePath) out.add(e.archivePath.split('/')[0]);
  }
  return [...out];
}

/** What is wrong with an edition's folder (null: nothing), as the server checks its form; $taken: foldersTaken. */
export function folderProblem(name, taken = []) {
  if (name === '') return 'フォルダ名を入力してください（例: 2026）。';
  if (!FOLDER.test(name) || name.startsWith('xn--') || name === 'media' || name === 'blog') {
    return '英小文字・数字・ハイフンの名前を 1 つにしてください（例: 2026。先頭と末尾にハイフンは使えません）。media・blog と、xn-- で始まる名前は使えません。';
  }
  if (taken.includes(name)) return `${name}/ はほかのエディションが使っています。別の名前にしてください。`;
  return null;
}

/** The site's top's address, from where it sends: the target's address without its folder (null when it cannot be told). */
export function topRootUrl(top, editions) {
  if (typeof top?.rootUrl === 'string') return top.rootUrl;
  const folder = editions.find((e) => e.id === top?.id)?.folder;
  if (!top?.url || !folder || !top.url.endsWith(`/${folder}/`)) return null;
  return top.url.slice(0, -folder.length - 1);
}

/**
 * The line of the site's top above the list (§14.12): where it sends, or why it may not (changed by
 * hand, not there, the site stopped). {text, tone, canChange}: tone "warn" when the server's
 * administrator should look; canChange whether "転送先を変更" is offered.
 */
export function topLine(top, editions) {
  const target = editions.find((e) => e.id === top.id) ?? null;
  const root = topRootUrl(top, editions);
  const where = `サイトのトップ${root ? `（${root}）` : ''}`;
  // Where the target is: its folder, or its own address where it is at one (§14.11.4).
  const away = target?.folder && top.url && !top.url.endsWith(`/${target.folder}/`);
  const name = target === null ? `「${top.id}」` : `「${target.label}」${target.folder ? `（${away ? top.url : `${target.folder}/`}）` : ''}`;
  if (top.state === 'changed') {
    return { text: `${where}の index.html が、WebGenEngine 以外で書き換えられています。転送先は${name}として記録していますが、WebGenEngine は書き換えられたファイルを上書きしないため、転送先を変更できません。サーバー管理者に確認を依頼してください。`, tone: 'warn', canChange: false };
  }
  if (top.state === 'missing') {
    return { text: `${where}の index.html がありません（削除された可能性があります）。「転送先を変更」で転送のページを置き直せます。削除した理由をサーバー管理者に確認してください。`, tone: 'warn', canChange: true };
  }
  if (top.kind === 'stopped') {
    return { text: `${where}は、転送先の${name}が非公開のため、「公開を停止しています」のページを表示しています。公開範囲を戻すか、転送先を変更すると転送に戻ります。`, tone: 'warn', canChange: true };
  }
  return { text: `${where}は、${name}へ転送しています。`, tone: 'ok', canChange: true };
}

/** The editions the site's top may send to (§14.6): those kept in their own folder, not private. */
export function topTargets(editions) {
  return editions.filter((e) => e.folder && e.visibility !== 'private');
}

/** A change of where the top sends whose answer did not come: done when the list says it sends to $id. */
export function topOutcome(after, id) {
  if (after === null) return null;
  if (after.top !== null && after.top.id === id && after.top.kind === 'redirect' && after.top.state === 'ok') return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** The move to folders whose answer did not come: done when the live one is in folder $folder. */
export function foldersOutcome(after, folder) {
  if (after === null) return null;
  if (after.editions.some((e) => e.state === 'live' && e.folder === folder)) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/**
 * A refusal of the ways added for folders (POST /api/editions/folders and …/top). Asked only by those
 * a front lets manage the site (their settings answered): a 403 there is the front not passing the
 * way yet (workflow.md §5), said apart.
 */
export function relayRefusal(res, fallback) {
  if (res?.reason === 'forbidden') return 'この操作はポータルがまだ中継していません。ポータルの管理者に、エディションの「フォルダに移す」と「転送先を変更」を使えるようにする設定を依頼してください。';
  if (res?.reason === 'confirm-needed') return '確認のために入力した表示名が違います。公開中のエディションの表示名をそのまま入力してください（何も変更していません）。';
  if (res?.reason === 'retire-path') return problemWords({ reason: 'retire-path', path: res.path, message: typeof res.message === 'string' && res.message !== '' ? res.message : undefined }, 'folders');
  return manageRefusal(res, fallback);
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
  'bad-request': '送信した内容が正しくありません。画面を開き直して、もう一度試してください。',
  busy: '公開の切り替え・保存・バックアップのいずれかを処理中です。少し待ってから、もう一度試してください。',
  'edition-switching': '公開の切り替え中です。終わってから、もう一度試してください。',
  'edition-unknown': 'そのエディションが見つかりません。一覧を再読み込みしてください。',
  'edition-first-settings': '最初のエディションの設定はサーバー側で決められているため、画面からは変更できません。変更はサーバー管理者に依頼してください。',
  'edition-past': '過去のエディションは編集できません。',
  'edition-not-preparing': '一覧から外せるのは、準備中のエディションだけです。',
  'edition-first': '最初のエディションは一覧から外せません。',
  'confirm-needed': '確認のために入力した名前が違います。一覧から外すエディションの「アドレスに使う名前」をそのまま入力してください。',
  'settings-changed': 'ほかの人が先にこのサイトの設定を変更しました。再読み込みしてから、もう一度変更してください。',
  'site-settings': 'サイト設定に使えない値があります。',
  'not-a-site': 'サイト名が設定されたサイトではないため、この操作は使えません。',
  'not-ready': '公開を切り替える準備ができていません。事前チェックで見つかった問題を解決してください。',
  'nothing-to-undo': '取り消せる公開の切り替えがありません。',
  'switch-changed': '切り替え後にエディションの状態が変わったため、取り消せません。サーバー管理者に連絡してください。',
  'edition-unserved': 'サーバーの設定に誤りがあるため、エディションを開けません。サーバー管理者に連絡してください。',
  'backup-failed': '切り替え前のバックアップを作成できませんでした（何も変更していません）。サーバー管理者に連絡してください。',
  storage: 'サーバーに保存できませんでした（何も変更していません）。サーバー管理者に連絡してください。',
  forbidden: 'エディションを管理できるのは、サイトの管理者だけです。',
  unauthenticated: 'ログインの期限が切れました。ログインし直してから、もう一度試してください。',
  blocked: 'この操作がサーバーまで届きませんでした。サーバー管理者に連絡してください。',
  'no-answer': 'サーバーから応答がありませんでした。',
  // Editions in folders (§14).
  'already-folders': '公開中のエディションは、すでにフォルダにあります。一覧を再読み込みしてください。',
  'folder-private': '公開中のエディションは公開を停止しています。フォルダに移す前に、公開範囲を「公開」か「検索エンジンに表示しない」に変更してください。',
  'folder-name': 'フォルダ名は、英小文字・数字・ハイフンの名前を 1 つにしてください（例: 2026）。',
  'folder-taken': 'そのフォルダ名は、サイト内ですでに使われています。別の名前にしてください。',
  'folder-host': 'このフォルダ名から作るアドレスは、サイトのトップ・確認用サイト・管理画面のどれかと同じになるため使えません。別の名前にしてください。',
  'folder-needed': '公開するフォルダ名を入力してください。',
  'folder-switch': '公開中のエディションの場所（サイトのトップかフォルダか）が変わりました。画面を再読み込みしてから、もう一度試してください。',
  'top-occupied': 'サイトのトップの index.html は WebGenEngine 以外で置かれたファイルのため、上書きしません。サーバー管理者にファイルの削除か移動を依頼してください。',
  'top-changed': 'サイトのトップの転送のページ（index.html）が、WebGenEngine 以外で書き換えられています。WebGenEngine は上書きしないため、サーバー管理者に確認を依頼してください。',
  'top-target': '転送先にできるのは、フォルダにある、公開範囲が非公開でないエディションだけです。一覧を再読み込みしてください。',
  'not-folders': 'サイトのトップの転送先を選べるのは、公開中のエディションをフォルダに移したあとだけです。一覧を再読み込みしてください。',
  'switch-unknown': 'この操作は、今のサーバーの WebGenEngine では取り消せません。サーバー管理者に連絡してください。',
  'edition-private': '非公開のエディションが含まれるため、取り消せません。公開範囲を「公開」か「検索エンジンに表示しない」に変更してから、もう一度試してください。',
  // The edition this screen showed has another id now, and another edition this one (edition-rename.md §8.2).
  'edition-changed': 'この画面を開いたあとに、エディションの名前が変更されました（このアドレスに使う名前は、今は別のエディションのものです）。何も変更していません。一覧を再読み込みしてから、もう一度試してください。',
};

/** A refusal of a managing way in the screen's words; the server's detail where the words name only the kind of problem. */
export function manageRefusal(res, fallback = '処理できませんでした。もう一度試してください。') {
  const reason = res?.reason;
  const message = typeof res?.message === 'string' && res.message !== '' ? res.message : null;
  if (reason === 'retire-path') return problemWords({ reason, path: res.path, message: message ?? undefined });
  const words = typeof reason === 'string' && Object.hasOwn(REFUSED, reason) ? REFUSED[reason] : null;
  if (words === null) return message ?? fallback;
  if ((reason === 'storage' || reason === 'backup-failed') && message !== null) return `${words}（詳細: ${message}）`;
  return words;
}

// ------------------------------------------------------------ an edition's settings (§4)

/**
 * The settings, as GET …/settings says them (editions.md §4; Search Console's token and Google
 * Analytics' measurement ID, analytics.md; Google Tag Manager's container ID, tag-manager.md).
 */
export const SETTING_KEYS = ['name', 'nameEn', 'nameJa', 'langs', 'icon', 'image', 'pageType', 'blogTitle', 'verification', 'analytics', 'tagManager'];
/** The site's languages as the screen offers them (Site::parseLangs: ja and en, the main one first). */
export const LANG_CHOICES = [['', '日本語だけ'], ['ja,en', '日本語と英語（日本語がメイン）'], ['en,ja', '英語と日本語（英語がメイン）']];
const MAX_NAME = 120;
// Site::SHARED: a path from the site's root, or an http(s) address.
const SHARED = /^(?:https?:\/\/[^\s"<>]+|\/(?!\/)(?:[A-Za-z0-9._~-]+\/)*[A-Za-z0-9._~-]+(?:\?[A-Za-z0-9._~=&%-]*)?)$/;
const CONTROL = /[\u0000-\u001f\u007f]/;
const oneLine = (value, max) => [...value].length <= max && !CONTROL.test(value);

// ------------------------------------------------------------ Search Console, Google Analytics and Google Tag Manager (analytics.md, tag-manager.md)

// Site::VERIFICATION, Site::MEASUREMENT_ID and Site::CONTAINER_ID: the server takes these alone.
const VERIFICATION = /^[A-Za-z0-9_-]{43}$/;
const MEASUREMENT_ID = /^G-[A-Z0-9]{4,20}$/;
const CONTAINER_ID = /^GTM-[A-Z0-9]{4,20}$/;
/** The settings pasted as Google gives them, each value taken out of what was pasted. */
export const SEARCH_KEYS = ['verification', 'analytics', 'tagManager'];
// An ID standing alone in what was pasted (not the end of another word or ID): the second group. The
// character before is matched, not looked behind (browsers before Safari 16.4 cannot look behind).
const ALONE = (prefix, rest) => new RegExp(`(^|[^A-Za-z0-9-])(${prefix}-${rest})(?![A-Za-z0-9])`, 'g');

/** Why what was pasted gives no value, said where it was pasted. */
export const PASTE_PROBLEMS = {
  verification: {
    several: '確認の文字列が 2 つ以上あります。Search Console の「HTML タグ」を 1 つだけ貼り付けてください。',
    dns: 'これは DNS（ドメインの設定）に書く値です。ここでは使えません。Search Console で「URL プレフィックス」のプロパティを追加し、確認方法の「HTML タグ」で表示されるタグを貼り付けてください。',
    form: 'Search Console の確認方法「HTML タグ」で表示されるタグ（<meta name="google-site-verification" …>）を、そのまま貼り付けてください。',
  },
  analytics: {
    several: '測定 ID（G- で始まるもの）が 2 つ以上あります。使う 1 つだけを入力してください。',
    gtm: 'これは Google タグ マネージャーのコンテナ ID（GTM- で始まるもの）です。「Google タグ マネージャー」の欄に貼り付けてください。',
    ua: 'これは以前のユニバーサル アナリティクスの ID（UA- で始まるもの）で、もう使えません。Google アナリティクス 4 の「測定 ID」（G- で始まるもの）を入力してください。',
    aw: 'これは Google 広告の ID（AW- で始まるもの）です。Google アナリティクスの「測定 ID」（G- で始まるもの）を入力してください。',
    form: '「G-」で始まる測定 ID か、Google アナリティクスの「Google タグ」のコードをそのまま貼り付けてください。',
  },
  tagManager: {
    several: 'コンテナ ID（GTM- で始まるもの）が 2 つ以上あります。使う 1 つだけを入力してください。',
    env: 'これはタグ マネージャーの「環境」のコード（gtm_auth・gtm_preview を含むもの）です。ここでは公開中のコンテナだけを読み込みます。管理画面に表示される設置用のコードか、コンテナ ID を貼り付けてください。',
    ga: 'これは Google アナリティクスの測定 ID（G- で始まるもの）です。タグ マネージャーの「コンテナ ID」（GTM- で始まるもの）を入力してください。Google アナリティクスだけを使うときは、「Google アナリティクスの測定 ID」の欄に入力してください。',
    ua: 'これは以前のユニバーサル アナリティクスの ID（UA- で始まるもの）です。タグ マネージャーの「コンテナ ID」（GTM- で始まるもの）を入力してください。',
    aw: 'これは Google 広告の ID（AW- で始まるもの）です。タグ マネージャーの「コンテナ ID」（GTM- で始まるもの）を入力してください。',
    form: '「GTM-」で始まるコンテナ ID か、タグ マネージャーの管理画面に表示される設置用のコードをそのまま貼り付けてください。',
    both: 'Google アナリティクスの測定 ID と一緒には使えません。Google アナリティクスはタグ マネージャーのコンテナの中で設定し、「Google アナリティクスの測定 ID」の欄を空にしてください。',
  },
};

/**
 * Search Console's token from what was pasted (R2: its format is never typed by hand): the content
 * of its google-site-verification tag, as Search Console gives it (the attributes in any order, either
 * quote, "/>" or not), or the token alone. {value, picked, problem}: value is the token when one was
 * found in a tag (picked), else what was pasted, trimmed; problem says why none can be.
 */
export function verificationFrom(text) {
  const t = String(text ?? '').trim();
  if (t === '' || VERIFICATION.test(t)) return { value: t, picked: false, problem: null };
  const found = new Set();
  for (const [tag] of t.matchAll(/<meta\b[^>]*>/gi)) {
    if (!/\bname\s*=\s*(["']?)google-site-verification\1(?=[\s/>])/i.test(tag)) continue;
    const c = /\bcontent\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'/>]+))/i.exec(tag);
    if (c !== null) found.add((c[1] ?? c[2] ?? c[3]).trim());
  }
  if (found.size === 1) return { value: [...found][0], picked: true, problem: null };
  if (found.size > 1) return { value: t, picked: false, problem: 'several' };
  // The DNS record of a domain's property (google-site-verification=…) is not for a page.
  if (/^google-site-verification\s*[=:]/i.test(t)) return { value: t, picked: false, problem: 'dns' };
  return { value: t, picked: false, problem: null };
}

/**
 * Google Analytics' measurement ID from what was pasted: the ID (its value in capitals: a small g
 * typed is not "picked", so the field is not written over while it is typed), or Google's tag
 * (gtag.js) as Google gives it, whose ID is said twice (picked). {value, picked, problem}: problem says
 * why none can be (two IDs, or another of Google's: Tag Manager, Universal Analytics, Ads).
 */
export function analyticsFrom(text) {
  const t = String(text ?? '').trim();
  if (/^g-[a-z0-9]+$/i.test(t)) return { value: t.toUpperCase(), picked: false, problem: null };
  const ids = new Set([...t.matchAll(ALONE('G', '[A-Z0-9]{4,20}'))].map((m) => m[2]));
  if (ids.size === 1) return { value: [...ids][0], picked: true, problem: null };
  if (ids.size > 1) return { value: t, picked: false, problem: 'several' };
  for (const [prefix, rest, problem] of [['GTM', '[A-Z0-9]+', 'gtm'], ['UA', '[0-9]+-[0-9]+', 'ua'], ['AW', '[0-9]+', 'aw']]) {
    if (ALONE(prefix, rest).test(t)) return { value: t, picked: false, problem };
  }
  return { value: t, picked: false, problem: null };
}

/**
 * Google Tag Manager's container ID from what was pasted (tag-manager.md §6): the ID (in capitals,
 * as the measurement ID), or the code Google gives to install it, the new (gtm.js?id=…) or the old
 * one (the ID in quotes, and ns.html?id=… for <noscript>), whose ID is said once or twice (picked).
 * problem says why none can be: two IDs, an environment's code (it loads a version not published),
 * or another of Google's IDs.
 */
export function tagManagerFrom(text) {
  const t = String(text ?? '').trim();
  if (/^gtm-[a-z0-9]+$/i.test(t)) return { value: t.toUpperCase(), picked: false, problem: null };
  if (/[?&](?:amp;)?gtm_(?:auth|preview)=/i.test(t)) return { value: t, picked: false, problem: 'env' };
  const ids = new Set([...t.matchAll(ALONE('GTM', '[A-Z0-9]{4,20}'))].map((m) => m[2]));
  if (ids.size === 1) return { value: [...ids][0], picked: true, problem: null };
  if (ids.size > 1) return { value: t, picked: false, problem: 'several' };
  for (const [prefix, rest, problem] of [['G', '[A-Z0-9]{4,20}', 'ga'], ['UA', '[0-9]+-[0-9]+', 'ua'], ['AW', '[0-9]+', 'aw']]) {
    if (ALONE(prefix, rest).test(t)) return { value: t, picked: false, problem };
  }
  return { value: t, picked: false, problem: null };
}

// Each pasted setting: what takes its value out of a paste, and the form the server takes.
const PASTED = {
  verification: [verificationFrom, VERIFICATION],
  analytics: [analyticsFrom, MEASUREMENT_ID],
  tagManager: [tagManagerFrom, CONTAINER_ID],
};

/** Whether $value is of the form the server takes for a pasted setting ($key of SEARCH_KEYS): '' is not. */
export const searchFormOk = (key, value) => Object.hasOwn(PASTED, key) && typeof value === 'string' && PASTED[key][1].test(value);

/** The value of a pasted setting ($key of SEARCH_KEYS) from what was pasted or typed: {value, picked, problem}. */
export const pastedFrom = (key, text) => PASTED[key][0](text);

/** What is wrong with the token or an ID as the server checks them: the words, or null. */
export function searchProblem(key, value) {
  const v = String(value ?? '').trim();
  if (v === '') return null;
  const got = pastedFrom(key, v);
  if (got.problem !== null) return PASTE_PROBLEMS[key][got.problem];
  return PASTED[key][1].test(got.value) ? null : PASTE_PROBLEMS[key].form;
}

/** The value the server is sent for the token or an ID: taken out of a paste, in capitals; what cannot be, as it was typed. */
export function searchValue(key, value) {
  const got = pastedFrom(key, value);
  return got.problem === null ? got.value : String(value ?? '').trim();
}

/** GET …/settings read: every key a string ("" for none), whether they are the environment's, why the file could not be read, and its hash. */
export function readSettings(data) {
  if (data?.ok !== true || data.settings === null || typeof data.settings !== 'object') return null;
  const settings = Object.fromEntries(SETTING_KEYS.map((k) => [k, typeof data.settings[k] === 'string' ? data.settings[k].trim() : '']));
  return {
    settings,
    fromEnvironment: data.fromEnvironment === true,
    // The one at a server on its own's root: changed on the site's own screens (standalone-editions.md §2.1).
    atRoot: data.atRoot === true,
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
  if (before !== null && before.name === '' && s.name !== '') out.name = 'このサイトはサイト名の無い種類（ブログだけ）なので、サイト名は付けられません（サイトの種類が変わるため）。';
  else if (before !== null && before.name !== '' && s.name === '') out.name = 'サイト名は空にできません（サイトの種類が変わるため）。';
  else if (s.name !== '' && !oneLine(s.name, MAX_NAME)) out.name = `1 行、${MAX_NAME} 文字以内にしてください。`;
  if (before !== null && before.blogTitle !== '' && s.blogTitle === '') out.blogTitle = 'ブログの名前は空にできません（サイトの種類が変わるため）。';
  else if (before !== null && before.blogTitle === '' && s.blogTitle !== '' && (before.name === '' || s.name === '')) out.blogTitle = 'サイトの名前の無いサイトには、ブログを付けられません（サイトの種類が変わるため）。';
  else if (s.blogTitle !== '' && !oneLine(s.blogTitle, MAX_NAME)) out.blogTitle = `1 行、${MAX_NAME} 文字以内にしてください。`;
  // Search Console's token, Google Analytics and Google Tag Manager: any kind of site's (analytics.md).
  for (const k of SEARCH_KEYS) {
    const problem = searchProblem(k, s[k]);
    if (problem !== null) out[k] = problem;
  }
  // Google Analytics or Google Tag Manager, never both (tag-manager.md §4): said on Tag Manager's field.
  if (out.analytics === undefined && out.tagManager === undefined && (s.analytics ?? '').trim() !== '' && (s.tagManager ?? '').trim() !== '') out.tagManager = PASTE_PROBLEMS.tagManager.both;
  // The rest is read only for a site with a name.
  if (s.name === '') return out;
  const langs = s.langs.replace(/\s/g, '');
  if (langs !== '' && langs !== 'ja,en' && langs !== 'en,ja') out.langs = '言語は「日本語だけ」「日本語と英語」「英語と日本語」から選んでください。';
  const other = otherNameKey(langs);
  if (other !== null && s[other] !== '' && !oneLine(s[other], MAX_NAME)) out[other] = `1 行、${MAX_NAME} 文字以内にしてください。`;
  for (const k of ['icon', 'image']) {
    if (s[k] !== '' && (new TextEncoder().encode(s[k]).length > 2000 || !SHARED.test(s[k]))) out[k] = 'サイト内の場所（例: /img/icon.png）か、http:// または https:// で始まるアドレスを入力してください。';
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
    name: `1 行、${MAX_NAME} 文字以内にしてください。`,
    nameEn: `1 行、${MAX_NAME} 文字以内にしてください。`,
    nameJa: `1 行、${MAX_NAME} 文字以内にしてください。`,
    blogTitle: `1 行、${MAX_NAME} 文字以内にしてください。`,
    langs: '言語は「日本語だけ」「日本語と英語」「英語と日本語」から選んでください。',
    icon: 'サイト内の場所（例: /img/icon.png）か、http:// または https:// で始まるアドレスを入力してください。',
    image: 'サイト内の場所（例: /img/ogp.png）か、http:// または https:// で始まるアドレスを入力してください。',
    pageType: '「サイト」か「記事」を選んでください。',
    verification: PASTE_PROBLEMS.verification.form,
    analytics: PASTE_PROBLEMS.analytics.form,
    // Editions::checkSettings names the measurement ID when it refuses the two together.
    tagManager: /analytics/i.test(message) ? PASTE_PROBLEMS.tagManager.both : PASTE_PROBLEMS.tagManager.form,
  };
  return { field: key, text: key === null ? `${REFUSED['site-settings']}${message ? `（詳細: ${message}）` : ''}` : words[key] };
}

// ------------------------------------------------------------ the switch (§9)

// Editions::ARCHIVE and ARCHIVE_RESERVED: the past one's folder in the site.
const ARCHIVE = /^[a-z0-9][a-z0-9-]{0,63}(?:\/[a-z0-9][a-z0-9-]{0,63})?$/;
const ARCHIVE_RESERVED = ['media', 'blog', '_wge'];
// EditionSwitch::COPY_PATH: a path from the site's root, as copy and retire take them.
const COPY_PATH = /^[A-Za-z0-9_][A-Za-z0-9._-]*(?:\/[A-Za-z0-9_][A-Za-z0-9._-]*)*$/;

/** What is wrong with the folder the live site is kept in (null: nothing), as the server checks it; $taken: the past ones' first folders. */
export function archivePathProblem(path, taken = []) {
  if (path === '') return '現在のサイトを残すフォルダ名を入力してください（例: 2026）。';
  if (!ARCHIVE.test(path) || ARCHIVE_RESERVED.includes(path.split('/')[0])) {
    return '英小文字・数字・ハイフンの名前を 1 つか 2 つ（「2026」や「archive/2026」）にしてください。media・blog・_wge では始められません。';
  }
  if (taken.includes(path.split('/')[0])) return `${path.split('/')[0]}/ はほかの過去のエディションが使っています。別の名前にしてください。`;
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
    // What has the folder asked for (folder-taken, §14.2): another edition, the root, a page put there,
    // a page of an edition written again whose place begins with it.
    ...(['edition', 'root', 'stub', 'page'].includes(p.by) ? { by: p.by } : {}),
    // The address a folder's name would make (folder-host, §14.11.1 5).
    ...(p.reason === 'folder-host' && typeof p.host === 'string' ? { host: p.host } : {}),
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
  // A switch between folders (§14.7): no files of the root nor folder for the past one, only the
  // prepared posts to choose, the new one's folder and where the site's top sends.
  const between = o.kind === 'folder-switch';
  const named2 = (v) => (v !== null && typeof v === 'object' && typeof v.id === 'string' ? { id: v.id, url: typeof v.url === 'string' && /^https?:\/\//.test(v.url) ? v.url : null } : null);
  const folderSwitch = between ? {
    kind: 'folder-switch',
    folder: o.folder !== null && typeof o.folder === 'object' && typeof o.folder.name === 'string' ? { name: o.folder.name, url: typeof o.folder.url === 'string' && /^https?:\/\//.test(o.folder.url) ? o.folder.url : null } : null,
    top: { now: named2(o.top?.now), after: named2(o.top?.after) },
    notes: strings(o.notes),
  } : {};
  return {
    ...folderSwitch,
    ready: o.ready === true,
    opened: Array.isArray(o.outside) || (between && o.posts !== null && typeof o.posts === 'object'),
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
    // What the switch makes of how the two are shown (§9.3), said by the server when either is not its state's own.
    visibilityNotes: strings(o.visibility?.notes),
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

const chosenOf = (o, v) => Object.entries(o).filter(([, w]) => w === v).map(([k]) => k).sort();

/**
 * The body of the look and of the switch while the live one is in its folder (§14.7): the new one's
 * folder and the prepared posts kept or dropped, nothing else (the root's way's keys are refused).
 */
export function folderSwitchBody({ folder, posts = {} }) {
  return { folder: folder.trim(), keepPosts: chosenOf(posts, 'keep'), dropPosts: chosenOf(posts, 'drop') };
}

/**
 * The body of the move to folders (POST /api/editions/folders, §14.4): the folder, what to copy and to
 * take off the root, and for the move itself (not its look) the live one's name tag typed.
 */
export function foldersBody({ folder, files = {} }, confirm = null) {
  const body = { folder: folder.trim(), copy: chosenOf(files, 'copy'), retire: chosenOf(files, 'retire') };
  return confirm === null ? { ...body, dryRun: true } : { ...body, confirm };
}

/**
 * The look before the move to folders (its dryRun, or its 409 not-ready) as the screen reads it; null
 * for a refusal. Where the live one may not be moved at all (already in folders, stopped, not opened),
 * the answer has its problems alone ("opened" false).
 */
export function readFoldersLook(data) {
  if (data?.ok === false && data.reason !== 'not-ready') return null;
  if (data === null || typeof data !== 'object' || !('ready' in data)) return null;
  const o = data;
  const url = (v) => (typeof v === 'string' && /^https?:\/\//.test(v) ? v : null);
  const stubs = o.stubs !== null && typeof o.stubs === 'object' ? o.stubs : {};
  return {
    ready: o.ready === true,
    opened: Array.isArray(o.outside),
    edition: named(o.edition),
    problems: readProblems(o.problems),
    folder: o.folder !== null && typeof o.folder === 'object' && typeof o.folder.name === 'string' ? { name: o.folder.name, url: url(o.folder.url) } : null,
    top: o.top !== null && typeof o.top === 'object' ? { url: url(o.top.url), target: typeof o.top.target === 'string' ? o.top.target : null } : null,
    stubs: {
      count: count(stubs.count),
      sample: (Array.isArray(stubs.sample) ? stubs.sample : []).filter((s) => s && typeof s.path === 'string' && typeof s.to === 'string').slice(0, 20).map((s) => ({ path: s.path, to: s.to })),
    },
    outside: Array.isArray(o.outside) ? o.outside.filter((x) => x && typeof x.path === 'string').map((x) => ({ path: x.path, exists: x.exists !== false, pages: strings(x.pages) })) : [],
    rootOther: Array.isArray(o.rootOther) ? o.rootOther.filter((x) => x && typeof x.path === 'string').map((x) => ({ path: x.path, kind: x.kind === 'dir' ? 'dir' : 'file', referenced: x.referenced === true })) : [],
    rootOtherTruncated: o.rootOtherTruncated === true,
    copy: strings(o.copy),
    retire: strings(o.retire),
    // The server's notes (the sitemap and the feed gone from the top, the pages put fixed to the folder).
    notes: strings(o.notes),
  };
}

/** What the move to folders did (its answer), in a line and the lines under it; $label: the live one's name tag. */
export function foldersDone(res, label) {
  const folder = typeof res?.folder?.name === 'string' ? res.folder.name : '';
  const at = typeof res?.folder?.url === 'string' && /^https?:\/\//.test(res.folder.url) ? `（${res.folder.url}）` : '';
  const stubs = count(res?.stubs?.count);
  return {
    words: `「${label}」をフォルダ ${folder}/${at} に移しました。サイトのトップは ${folder}/ へ転送しています。`,
    details: [
      strings(res?.copied).length > 0 && `フォルダへコピーしたもの: ${strings(res.copied).join('、')}`,
      strings(res?.retired).length > 0 && `フォルダへ移動したもの: ${strings(res.retired).join('、')}（この操作を取り消すと元の場所に戻ります）`,
      stubs > 0 && `サイトのトップの、無くなったページの場所に、${folder}/ の同じページへの案内ページを ${stubs} 件置きました。`,
      `Search Console に送ったサイトマップは、${folder}/sitemap.xml に送り直してください。`,
    ].filter(Boolean),
  };
}

/**
 * The last switch in words (§14.14), by what it was: the line under "直前の…", the section's heading,
 * the button that opens taking it back, what the panel says it does, and what it says when done.
 */
export function lastSwitchWords(l, labelOf) {
  const at = l.at === null ? '' : `${timeText(l.at)} に`;
  const from = labelOf(l.from);
  const to = labelOf(l.to);
  if (l.kind === 'folders') {
    const folder = l.folder ?? l.archivePath;
    return {
      title: '直前のフォルダへの移動',
      line: `${at}「${from}」をフォルダ ${folder}/ に移し、サイトのトップを転送に変えました。`,
      button: 'フォルダへの移動を取り消す',
      panelTitle: 'フォルダへの移動の取り消し',
      intro: `取り消すと、「${from}」はサイトのトップに戻ります。サイトのトップの転送のページと案内ページを削除し、${folder}/ からは、この操作で作成したファイルを削除します。`,
      done: `フォルダへの移動を取り消しました。「${from}」はサイトのトップに戻りました。`,
      failed: (recovered) => (recovered
        ? `取り消しに失敗しました。途中までの変更は元に戻したため、「${from}」はフォルダ ${folder}/ のままです。サーバー管理者に連絡してください。`
        : '取り消しに失敗し、元の状態に戻しきれていません。すぐにサーバー管理者に連絡してください。'),
    };
  }
  const base = {
    title: '直前の切り替え',
    button: 'この切り替えを取り消す',
    panelTitle: '切り替えの取り消し',
    done: `公開の切り替えを取り消しました。公開中は「${from}」に戻り、「${to}」は準備中に戻りました。`,
    failed: (recovered) => (recovered
      ? `取り消しに失敗しました。途中までの変更は切り替え後の状態に戻したため、公開中は「${to}」のままです。サーバー管理者に連絡してください。`
      : '取り消しに失敗し、元の状態に戻しきれていません。すぐにサーバー管理者に連絡してください。'),
  };
  if (l.kind === 'folder-switch') {
    const folder = l.folder ?? '';
    return {
      ...base,
      line: `${at}「${from}」から「${to}」へ公開を切り替えました。「${to}」はフォルダ ${folder}/ に、「${from}」は過去のエディションとして ${l.archivePath}/ にあります。`,
      intro: `取り消すと、公開中のサイトが「${from}」に戻り、「${to}」は準備中に戻ります。${folder}/ のページを削除し、準備中に戻します。${l.archivePath}/ には触りません。`,
    };
  }
  return {
    ...base,
    line: `${at}「${from}」から「${to}」へ公開を切り替えました。「${from}」は過去のエディションとして、サイト内の ${l.archivePath}/ にあります。`,
    intro: `取り消すと、公開中のサイトが「${from}」に戻り、「${to}」は準備中に戻ります。過去のフォルダ ${l.archivePath}/ からは、切り替えで作成したファイルを削除します。`,
  };
}

/**
 * What taking it back will do, in lines for its panel (from its look); $kind: lastSwitch.kind.
 * $topToNew: whether the site's top sends to the one made live now (only then does the undo of a
 * switch between folders send it back, §14.14).
 */
export function undoLines(u, kind, from, to, topToNew = true) {
  if (kind === 'folders') {
    return [
      u.stubs > 0 && `サイトのトップに置いた案内ページ ${u.stubs} 件を削除します。`,
      u.retired.length > 0 && `フォルダへ移動したもの ${u.retired.length} 件（${u.retired.slice(0, 3).join('、')}${u.retired.length > 3 ? ' ほか' : ''}）を元の場所に戻します。`,
      'Search Console のサイトマップをフォルダのものに送り直していた場合は、サイトのトップの sitemap.xml に戻してください。',
    ].filter(Boolean);
  }
  if (kind === 'folder-switch') {
    return [
      'ブログの記事は移しません（各エディションのブログはそれぞれのフォルダにあります）。',
      u.stay > 0 && `準備中のエディションから残した記事 ${u.stay} 件は、「${to}」に残ります。`,
      topToNew ? 'サイトのトップの転送先は、切り替える前のエディションに戻します。' : `サイトのトップの転送先は変わりません（今は「${to}」以外へ転送しているため）。`,
    ].filter(Boolean);
  }
  return [
    `ブログの記事 ${u.back} 件を「${from}」へ戻します（切り替え後に書いた記事も含みます）。`,
    u.stay > 0 && `準備中のエディションから残した記事 ${u.stay} 件は、「${to}」に残ります。`,
    u.stubs > 0 && `切り替えで置いた案内ページ ${u.stubs} 件を削除し、それ以前の案内ページを元に戻します。`,
    u.retired.length > 0 && `切り替えで過去のフォルダへ移動したもの ${u.retired.length} 件（${u.retired.slice(0, 3).join('、')}${u.retired.length > 3 ? ' ほか' : ''}）を元の場所に戻します。`,
  ].filter(Boolean);
}

/**
 * A problem of the look (or of taking a switch back), in the screen's words: what is wrong, and what
 * to do. $kind: what is taken back (lastSwitch.kind, §14.14), where its words differ.
 */
export function problemWords(p, kind = null) {
  const path = p.path ? `「${p.path}」` : '';
  const id = p.id ? `「${p.id}」` : '';
  if (kind === 'folder-switch' && p.reason === 'path-occupied') return `準備中に戻す場所に、WebGenEngine 以外で置かれたファイル${path}があります。サーバー管理者にファイルの削除か移動を依頼してください。`;
  if (kind === 'folder-switch' && p.reason === 'path-reserved') return `新しく公開するページ${path}の場所が、ほかのエディションのフォルダと重なります。そのページのアドレスを変更してください。`;
  // The move to folders (§14.4): what is chosen goes to its own folder, not a past one's.
  if (kind === 'folders' && p.reason === 'copy-path') return `${path}はフォルダへコピーできません。${p.message ?? ''}`;
  if (kind === 'folders' && p.reason === 'retire-path') return `${path}はフォルダへ移動できません。${p.message ?? ''}`;
  if (kind === 'folders' && p.reason === 'not-a-site') return 'フォルダに移せるのは、サイト名が設定されたサイトだけです。';
  if (kind === 'folders' && p.reason === 'retired-missing') return `フォルダへ移動したファイル${path}の控えがサーバーに無いため、元に戻せません。サーバー管理者に連絡してください。`;
  switch (p.reason) {
    // Editions in folders (§14.4, §14.7).
    case 'already-folders': return REFUSED['already-folders'];
    case 'folder-private': return REFUSED['folder-private'];
    case 'folder-name': return 'フォルダ名は、英小文字・数字・ハイフンの名前を 1 つにしてください（例: 2026。先頭と末尾にハイフンは使えません）。media・blog と、xn-- で始まる名前は使えません。';
    case 'folder-taken': return {
      edition: 'このフォルダ名は、ほかのエディションが使っています。別の名前にしてください。',
      stub: 'このフォルダ名は、サイトのトップに置いた案内ページの場所に使われています。別の名前にしてください。',
      page: `このフォルダ名は、${id ? `エディション${id}の` : ''}ページの場所${path}の最初のフォルダと同じです。別の名前にするか、そのページの場所を変更してください。`,
    }[p.by] ?? 'このフォルダ名と同じ名前のファイルかフォルダが、サイトのトップにすでにあります。別の名前にしてください。';
    case 'folder-host': return `このフォルダ名から作るアドレス${p.host ? `（${p.host}）` : ''}は、サイトのトップ・確認用サイト・管理画面のどれかと同じになるため使えません。別の名前にしてください。`;
    case 'folder-needed': return '公開するフォルダ名を入力してください（例: 2027）。';
    case 'top-occupied': return REFUSED['top-occupied'];
    case 'top-changed': return REFUSED['top-changed'];
    case 'edition-private': return p.message ? `${p.message}。` : REFUSED['edition-private'];
    case 'not-preparing': return '公開を切り替えられるのは、準備中のエディションだけです。';
    case 'archive-path': return '現在のサイトを残すフォルダ名は、英小文字・数字・ハイフンの名前を 1 つか 2 つにしてください（例: 2026）。media・blog・_wge では始められません。';
    case 'archive-taken': return `現在のサイトを残すフォルダ名が、サイト内ですでに使われています。別の名前にしてください。${p.message ? `（${p.message}）` : ''}`;
    case 'path-reserved': return `新しく公開するページ${path}の場所が、過去のエディションのフォルダと重なります。そのページのアドレスか、現在のサイトを残すフォルダ名を変更してください。`;
    case 'path-occupied': return `サイトのトップに、WebGenEngine 以外で置かれたファイル${path}があり、公開するページと重なります。サーバー管理者にファイルの削除か移動を依頼してください。`;
    case 'copy-path': return `${path}は過去のフォルダへコピーできません。${p.message ?? ''}`;
    case 'retire-path': return `${path}は過去のフォルダへ移動できません。${p.message ?? ''}`;
    case 'blog-needed': return '現在のサイトのブログ記事の移動先に、ブログがありません。新しいエディションの「設定」で「ブログ名」を入力してください。';
    case 'post-unknown': return `準備中のエディションに記事${id}がありません。事前チェックをやり直してください。`;
    case 'post-decision':
      if (p.ids !== undefined) return `準備中のエディションの記事が、あと ${p.ids.length} 件選ばれていません。下の「ブログの記事」で 1 件ずつ「残す」か「削除」を選んでください。`;
      return `記事${id}が「残す」と「削除」の両方になっています。どちらか 1 つにしてください。`;
    case 'post-conflict': return `記事${id}と同じアドレスのページが、もう一方のエディションにあります。どちらかを削除するか、サーバー管理者に相談してください。`;
    case 'retired-missing': return `切り替えで過去のフォルダへ移動したファイル${path}の控えがサーバーに無いため、元に戻せません。サーバー管理者に連絡してください。`;
    case 'edition-unserved': return 'サーバーの設定に誤りがあるため、エディションを開けません。サーバー管理者に連絡してください。';
    case 'not-a-site': return '公開を切り替えられるのは、サイト名が設定されたサイトどうしだけです。';
    default: return p.message ?? `問題があります（エラーコード: ${p.reason}）。`;
  }
}

/** What waits in an edition, in words ("" for nothing): it does not stop a switch. */
export function pendingWords(p) {
  if (p === null) return '';
  return [
    p.schedules > 0 && `公開の予約 ${p.schedules} 件`,
    p.requests > 0 && `未対応の公開依頼 ${p.requests} 件`,
    p.unpublished > 0 && `未公開のページ ${p.unpublished} 件`,
    p.changed > 0 && `公開後に変更した下書き ${p.changed} 件`,
  ].filter(Boolean).join('・');
}

/** What a switch did (its answer), in lines under the line that says it was done. */
export function switchDetails(a) {
  const list = (k) => strings(a?.[k]);
  const stubs = count(a?.stubs?.count);
  return [
    list('moved').length > 0 && `ブログの記事 ${list('moved').length} 件を、新しい公開中のサイトへ移しました（記事のアドレスは変わりません）。`,
    list('kept').length > 0 && `準備中のエディションで書いた記事 ${list('kept').length} 件を残しました。`,
    list('dropped').length > 0 && `準備中のエディションで書いた記事 ${list('dropped').length} 件を削除しました（ゴミ箱から復元できます）。`,
    list('copied').length > 0 && `過去のフォルダへコピーしたもの: ${list('copied').join('、')}`,
    list('retired').length > 0 && `過去のフォルダへ移動したもの: ${list('retired').join('、')}（切り替えを取り消すと元の場所に戻ります）`,
    stubs > 0 && `無くなったページの場所に、過去のフォルダへ案内するページを ${stubs} 件置きました。`,
    list('leftInPreview').length > 0 && `確認用サイトに残ったファイル: ${list('leftInPreview').join('、')}`,
    count(a?.stubsHidden) > 0 && `案内ページ ${count(a.stubsHidden)} 件は、過去のエディションが非公開のため、サイトのトップには置いていません（公開範囲を「公開」か「検索エンジンに表示しない」に戻すと置きます）。`,
    // Between folders (§14.7): where the site's top sends now.
    a?.kind === 'folder-switch' && (readTop(a.top)?.id === a.to
      ? 'サイトのトップの転送先を、新しく公開したエディションに変更しました。'
      : readTop(a.top)?.state === 'missing'
        ? 'サイトのトップの index.html がありません（削除された可能性があります）。転送のページは置いていません。「転送先を変更」で置き直せます。'
        : 'サイトのトップの転送のページが書き換えられているため、転送先は変更していません。サーバー管理者に確認を依頼してください。'),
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

/**
 * What taking a switch back did (its answer), in lines; $archivePath: the folder it was kept in. $kind
 * (§14.14): a move to folders or a switch between folders, whose folder taken away is said
 * (leftInFolder: what the server did not write, left there).
 */
export function undoDetails(a, archivePath, kind = null) {
  const left = strings(a?.leftInArchive);
  const inFolder = strings(a?.leftInFolder);
  const folder = typeof a?.folder === 'string' ? a.folder : archivePath;
  return [
    count(a?.stubsRemoved) > 0 && `${kind === 'folders' ? 'サイトのトップに置いた' : '切り替えで置いた'}案内ページ ${count(a.stubsRemoved)} 件を削除しました。`,
    strings(a?.retiredBack).length > 0 && `${kind === 'folders' ? 'フォルダ' : '過去のフォルダ'}へ移動していたもの ${strings(a.retiredBack).length} 件を元の場所に戻しました。`,
    left.length > 0 && `過去のフォルダ ${archivePath}/ に、切り替えで作成したもの以外のファイルが残っています: ${left.join('、')}`,
    inFolder.length > 0 && `フォルダ ${folder}/ に、WebGenEngine が作成したもの以外のファイルが残っているため、フォルダは削除していません: ${inFolder.join('、')}`,
  ].filter(Boolean);
}

// ------------------------------------------------------------ how each is shown (§5.1, §5.2, §8.6)

/** The ways an edition may be shown (Editions::VISIBILITIES), and each state's own (§5.1). */
export const VISIBILITIES = ['public', 'noindex', 'private'];
export const OWN_VISIBILITY = { live: 'public', preparing: 'noindex', past: 'public' };

/** How an edition is shown, in a word for its row: a live one private is stopped. */
export function visibilityBadge(e) {
  if (e.visibility === 'private') return e.state === 'live' ? '停止中' : '非公開';
  return e.visibility === 'noindex' ? '検索エンジン非表示' : '公開';
}

/**
 * Where an edition is served when it is not private, in words. `list` (readList): on a server on its
 * own one being prepared is served nowhere, but kept until it is made live (no preview site,
 * standalone-editions.md §2.2), in a folder once or not.
 */
export function placeWords(e, list = null) {
  if (list?.standalone === true && e.state === 'preparing') return '準備中の保管場所';
  // In its own folder, whatever its state (§14.3).
  if (e.folder) return `フォルダ（${e.folder}/）`;
  if (e.state === 'live') return 'サイトのトップ';
  if (e.state === 'past') return e.archivePath ? `過去のフォルダ（${e.archivePath}/）` : '過去のフォルダ';
  return '確認用サイト';
}

/** Whether the page at the site's top sends to $e (§14.14: making it private stops the top). */
export const isTopOf = (e, list) => Boolean(e.folder) && list?.top?.id === e.id;

/** Whether making it $to needs its name tag typed (§14.14): the live one stopped, and the one the top sends to. */
export function needsConfirm(e, to, list = null) {
  return to === 'private' && e.visibility !== 'private' && (e.state === 'live' || isTopOf(e, list));
}

/** Who sees a private edition: the portal's members, or on a server on its own whoever is signed in (standalone-editions.md §3). */
const whoSees = (list) => (list?.standalone === true ? 'この WebGenEngine にログインした人だけが（役割を問わず）' : 'ポータルにログインした人だけが');

/**
 * The three ways, as the panel offers them for the edition's state: each with what it means there, its
 * state's own said. On a server on its own one being prepared is seen nowhere until it is made live
 * (no preview site, standalone-editions.md §2.2): public and noindex are alike for it until then.
 */
export function visibilityChoices(e, list = null) {
  const where = placeWords(e, list);
  // In its own folder (§14.14): private is the folder not served; the top stops only if it sends there.
  const folderPrivate = `${where}での公開をやめ、「関係者に見せる」から（${whoSees(list)}）見られるようにします。${isTopOf(e, list) ? 'サイトのトップは「ただいま公開を停止しています」のページに替わります。' : ''}`;
  const unseen = list?.standalone === true && e.state === 'preparing';
  const notes = unseen ? {
    public: '公開を切り替えるまで、サイトには表示されません。準備中の今は「検索エンジンに表示しない」と同じです。',
    noindex: '公開を切り替えるまで、サイトには表示されません。準備中のサイトは、各ページの編集画面のプレビューで確認します。',
    private: `「関係者に見せる」から（${whoSees(list)}）見られるようにします。`,
  } : {
    public: e.state === 'live' ? 'だれでも見られ、検索エンジンにも表示されます。'
      : e.state === 'preparing' ? '確認用サイトをだれでも見られ、検索エンジンにも表示されます。'
        : `${where}で、だれでも見られます。検索エンジンにも表示されます。`,
    noindex: e.state === 'preparing' ? '確認用サイトをだれでも見られますが、検索エンジンには表示されません。'
      : `${where}でだれでも見られますが、検索エンジンには表示されません。`,
    private: e.folder ? folderPrivate
      : e.state === 'live' ? 'サイトには「ただいま公開を停止しています」のページを表示します。実際のページは「関係者に見せる」からだけ見られます。'
      : `${where}での公開をやめ、「関係者に見せる」から（${whoSees(list)}）見られるようにします。`,
  };
  return VISIBILITIES.map((value) => ({
    value,
    label: value === 'public' ? '公開' : value === 'noindex' ? '検索エンジンに表示しない' : e.state === 'live' ? '非公開（公開を停止する）' : '非公開',
    note: notes[value],
    own: OWN_VISIBILITY[e.state] === value,
  }));
}

/**
 * The front's way in to view a private edition (§8.6): its address (WGE_VIEW_LINK with the id), or
 * why there is none, in words. Null for an edition that is not private.
 */
export function viewLinkOf(list, e) {
  if (e.visibility !== 'private') return null;
  // A server on its own shows it to whoever is signed in, at its own address (standalone-editions.md §3).
  if (list?.standalone === true) {
    return e.viewUrl ? { href: e.viewUrl } : { reason: '非公開のエディションを見るアドレスは、編集画面のアドレス（WGE_ORIGIN）が設定されていると表示されます。' };
  }
  if (list?.viewLink) return { href: list.viewLink.replace('{id}', encodeURIComponent(e.id)) };
  const why = {
    'link-missing': '「関係者に見せる」リンクは、サーバー管理者がポータルの入口（WGE_VIEW_LINK）を設定すると表示されます。',
    'origin-missing': '関係者向けの表示先（WGE_VIEW_ORIGIN）が設定されていないため、現在はだれも見られません。サーバー管理者に設定を依頼してください。',
    'same-host': '関係者向けの表示先が、公開中のサイトまたは確認用サイトと同じホストに設定されているため、安全上使えません。サーバー管理者に別のホストの設定を依頼してください。',
  }[list?.viewOff] ?? '「関係者に見せる」リンクは、サーバー管理者が設定すると表示されます。';
  return { reason: why };
}

/**
 * What a preparing edition's row says where it has no address to be seen at (not private, no folder).
 * Behind a front, the operator gives one (WGE_PREVIEW_URL). A server on its own has no such setting
 * (decided by recommendation, standalone-editions.md §2.2, 2026-12-16): its pages are seen in the
 * editor's preview, or by whoever is signed in once it is private.
 */
export function noPreviewWords(list) {
  return list?.standalone === true
    ? '準備中のサイトは、各ページの編集画面のプレビューで確認します（公開範囲を「非公開」にすると、「関係者に見せる」からも開けます）'
    : '確認用サイトのアドレスは、サーバー管理者が設定すると表示されます';
}

/**
 * What changing the way an edition is shown to $to does, in lines, said before it is sent ([] when it
 * is the same). On a server on its own one being prepared is seen nowhere until it is made live
 * (placeWords): said so, never of a preview site (2026-12-17).
 */
export function visibilityEffects(e, to, list = null) {
  const from = e.visibility;
  if (to === from) return [];
  const lines = [];
  const where = placeWords(e, list);
  const unseen = list?.standalone === true && e.state === 'preparing';
  if (from !== 'private' && to !== 'private') {
    const stays = unseen ? '公開を切り替えるまでサイトに表示されないのは、今までと同じです。' : `表示される場所（${where}）は変わりません。`;
    lines.push(to === 'noindex'
      ? `このエディションの公開済みページをすべて更新し、検索エンジンに表示しない設定にします。サイトマップと RSS は削除します。${stays}`
      : `このエディションの公開済みページをすべて更新し、検索エンジンに表示される設定に戻します。サイトマップと RSS を作成します。${stays}`);
    return lines;
  }
  if (to === 'private') {
    if (unseen) {
      lines.push(`${where}のページ・画像を、非公開の保管場所へ移します（WebGenEngine 以外で置かれたファイルは残ります）。`);
      lines.push('これから公開するページも、非公開の保管場所に置かれます。');
    } else if (e.folder) {
      // In its own folder (§14.14): the folder is not served; the top stops only if it sends there.
      lines.push(`${where}から、WebGenEngine が作成したページ・ブログ・画像を非公開の保管場所へ移します。${e.folder}/ の中のアドレスは表示されなくなります（WebGenEngine 以外で置かれたファイルは残ります）。`);
      lines.push(isTopOf(e, list)
        ? 'サイトのトップの転送のページを、「ただいま公開を停止しています」のページに替えます（公開範囲を戻すと転送に戻ります）。'
        : 'サイトのトップの転送先は変わりません。');
      lines.push(`サイトのトップに置いた、${e.folder}/ への案内ページがあれば削除します（公開範囲を戻すと置き直します）。`);
      lines.push('これから公開するページも、非公開の保管場所に置かれます。');
    } else if (e.state === 'live') {
      lines.push('トップページと、このエディションのすべてのページ・記事・ブログ一覧の場所に、「ただいま公開を停止しています」のページを表示します（検索エンジンには表示されません）。');
      lines.push('実際のページ・画像・サイトマップ・RSS などは、非公開の保管場所へ移します。過去のエディションのフォルダ、その案内ページ、WebGenEngine 以外で置かれたファイルはそのままです。');
      lines.push('停止中に公開したページも、非公開の保管場所にだけ置かれます。');
    } else if (e.state === 'preparing') {
      lines.push('確認用サイトのページ・画像を、非公開の保管場所へ移します。確認用サイトのアドレスでは見られなくなります（WebGenEngine 以外で置かれたファイルは残ります）。');
      lines.push('これから公開するページも、非公開の保管場所に置かれます。');
    } else {
      lines.push(`${where}から、WebGenEngine が作成したページ・画像を非公開の保管場所へ移します（切り替え時にコピーした手動配置のファイルなど、WebGenEngine が作成していないものは残ります）。`);
      lines.push('以前の切り替えでサイトのトップに置いた、このエディションへの案内ページを削除します（公開に戻すと置き直します）。');
    }
    const link = viewLinkOf(list, { ...e, visibility: 'private' });
    lines.push(list?.standalone === true ? '見られるのは、この WebGenEngine にログインした人だけです（役割を問いません）。ログアウトした人、アカウントを停止した人は見られません。'
      : link?.href ? '見られるのは、ポータルから「関係者に見せる」で開いた人だけです。' : link.reason);
    return lines;
  }
  // From private, back where it is served.
  const marked = to === 'noindex' ? '（検索エンジンに表示しない設定で）' : '';
  if (unseen) {
    lines.push(`非公開の保管場所から${where}へ戻します${marked}。公開を切り替えるまで、サイトには表示されません。`);
  } else if (e.folder) {
    lines.push(`非公開の保管場所から${where}へ戻し${marked}、削除していた案内ページを置き直します。`);
    if (isTopOf(e, list)) lines.push('サイトのトップは、停止中のページから転送に戻ります。');
  } else if (e.state === 'live') lines.push(`停止中のページを削除し、実際のページ・記事・ブログ・画像などをサイトのトップに戻します${marked}。`);
  else if (e.state === 'preparing') lines.push(`非公開の保管場所から確認用サイトへ戻します${marked}。`);
  else lines.push(`${where}へ戻し${marked}、削除していた案内ページをサイトのトップに置き直します。`);
  lines.push(`${where}の同じ場所に WebGenEngine 以外で置かれたファイルがあると、何も変更せずに中止し、そのファイル名を表示します。`);
  lines.push('「関係者に見せる」から開いた人は、見られなくなります。');
  return lines;
}

/** The body of POST …/visibility: the way, and for a live one stopped, its name tag typed. */
export function visibilityBody(to, confirm = '') {
  return confirm === '' ? { visibility: to } : { visibility: to, confirm };
}

/** A change of the way whose answer did not come: done when the list says the edition is shown so. */
export function visibilityOutcome(after, id, to) {
  if (after === null) return null;
  if (after.editions.find((e) => e.id === id)?.visibility === to) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** The server's refusal of a change of the way, in the screen's words. */
export function visibilityRefusal(res, e, list = null) {
  if (res?.reason === 'confirm-needed' && e.state !== 'live') return `確認のために入力した表示名が違います。エディションの表示名「${e.label}」をそのまま入力してください（何も変更していません）。`;
  switch (res?.reason) {
    case 'path-occupied': {
      const paths = strings(res.paths).length > 0 ? strings(res.paths) : strings([res.path]);
      return `戻す先（${placeWords(e, list)}）に、WebGenEngine 以外で置かれたファイルがあります: ${paths.join('、')}。サーバー管理者にファイルの削除か移動を依頼してから、もう一度押してください（何も変更していません）。`;
    }
    case 'confirm-needed': return `確認のために入力した表示名が違います。公開中のエディションの表示名「${e.label}」をそのまま入力してください（何も変更していません）。`;
    case 'private-place': return '非公開の保管場所が公開されるフォルダの中にあるため、非公開にできません（何も変更していません）。サーバー管理者に連絡してください。';
    case 'not-a-site': return '非公開にできるのは、サイト名が設定されたサイトだけです。';
    case 'storage': return res.restored === false
      ? `途中で止まり、元に戻しきれませんでした。サーバー管理者に連絡してください。${strings(res.errors).length > 0 ? `（${strings(res.errors).join('／')}）` : ''}`
      : '途中で止まったため、元に戻しました（何も変わっていません）。もう一度押すか、サーバー管理者に連絡してください。';
    default: return manageRefusal(res, '公開範囲を変更できませんでした。もう一度試してください。');
  }
}

/** What a change of the way did (its answer), in a line and the lines under it. */
export function visibilityDone(res, e, to, list = null) {
  const label = `「${e.label}」`;
  if (res?.changed === false) return { words: `${label}の公開範囲は「${visibilityBadge({ ...e, visibility: to })}」のままです（何も変更していません）。`, details: [] };
  const top = isTopOf(e, list) ? 'サイトのトップには「公開を停止しています」のページが表示されています。' : '';
  const words = to === 'private' && e.folder
    ? `${e.state === 'live' ? `${label}の公開を停止しました` : `${label}を非公開にしました`}。${e.folder}/ は表示されなくなり、「関係者に見せる」からだけ見られます。${top}`
    : to === 'private'
    ? (e.state === 'live' ? `${label}の公開を停止しました。サイトには「公開を停止しています」のページが表示されています。` : `${label}を非公開にしました。「関係者に見せる」からだけ見られます。`)
    : e.state === 'live' && e.visibility === 'private' ? `${label}の公開を再開しました（公開範囲: ${to === 'noindex' ? '検索エンジンに表示しない' : '公開'}）。`
      : `${label}の公開範囲を「${to === 'noindex' ? '検索エンジンに表示しない' : '公開'}」に変更しました。`;
  const n = (k) => (Number.isInteger(res?.[k]) && res[k] > 0 ? res[k] : 0);
  const details = [
    n('rewrote') > 0 && `ページを ${n('rewrote')} 件更新しました。`,
    n('stopped') > 0 && `「公開を停止しています」のページを ${n('stopped')} か所に置きました。`,
    n('stubsHidden') > 0 && `このエディションへの案内ページ ${n('stubsHidden')} 件を、サイトのトップから削除しました。`,
    n('stubsShown') > 0 && `案内ページ ${n('stubsShown')} 件を、サイトのトップに置き直しました。`,
    n('stubsDropped') > 0 && `案内ページ ${n('stubsDropped')} 件は、その場所に現在のサイトのページがあるため、置き直しませんでした。`,
    strings(res?.leftBehind).length > 0 && `以前の場所（${placeWords(e, list)}）に、WebGenEngine 以外で置かれたファイルが残っています: ${strings(res.leftBehind).join('、')}（WebGenEngine は変更しません）。`,
  ].filter(Boolean);
  return { words, details };
}

/** What is where a private edition was served (the list's leftPublic and foreign), in lines for its row. */
export function leftWords(e, list = null) {
  const where = placeWords(e, list);
  return [
    e.leftPublic > 0 && { kind: 'left', text: `${where}に、WebGenEngine が作成したファイルが ${e.leftPublic} 個残っています。「公開範囲」の「残ったファイルを削除」で削除できます。` },
    e.foreign > 0 && { kind: 'foreign', text: `${where}に、WebGenEngine 以外で置かれたファイル（または変更されたファイル）が ${e.foreign} 個あります。WebGenEngine は変更しないため、不要ならサーバー管理者に削除を依頼してください。` },
  ].filter(Boolean);
}

/** What "片付ける" (sweep) did, in lines. */
export function sweepDone(res, e, list = null) {
  const swept = Number.isInteger(res?.swept) ? res.swept : 0;
  const foreign = res?.foreign !== null && typeof res?.foreign === 'object' ? res.foreign : null;
  const words = swept > 0 ? `${placeWords(e, list)}から、WebGenEngine が作成したファイルを ${swept} 個削除しました。` : `${placeWords(e, list)}に、WebGenEngine が作成したファイルは残っていませんでした。`;
  const details = [];
  if (foreign !== null && count(foreign.count) > 0) {
    const sample = strings(foreign.sample);
    details.push(`WebGenEngine 以外で置かれたファイル（または変更されたファイル）が ${foreign.count} 個あり、削除していません: ${sample.join('、')}${foreign.count > sample.length ? ' ほか' : ''}。`);
  }
  return { words, details };
}

/** What "見られる人を締め出す" (revoke) did. */
export function revokeDone(res, e) {
  return res?.revoked === true
    ? `「${e.label}」の閲覧を取り消しました。これまでに開いた人は、もう見られません。見るには「関係者に見せる」から開き直します。`
    : `「${e.label}」は非公開ではないため、取り消す閲覧はありません。`;
}

// ------------------------------------------------------------ renaming one (edition-rename.md §3.5)

/**
 * The note under the field of the next one's address name on a server on its own, where it may be
 * renamed after (§3.5); behind a front the page's own (it may not).
 */
export const NEW_ID_NOTE = '英小文字・数字・ハイフンで入力します（例: 2027）。編集画面などのアドレスに使われます。あとから「名前を変更」で変えられます。';

/**
 * What is wrong with the name tag and the address name typed to rename $e (null: nothing), as the
 * server checks them: as checkNew, and an id another edition has, or keeps sending on from (its own
 * old ids it may take back).
 */
export function renameProblems({ label, id }, e, editions = []) {
  const out = checkNew(label, id);
  if (out.id !== null || id === e.id) return out;
  const other = editions.find((x) => x.id === id);
  if (other) out.id = `この名前は「${other.label}」が使っています。別の名前にしてください。`;
  else {
    const by = editions.find((x) => x.id !== e.id && (x.renamedFrom ?? []).includes(id));
    if (by) out.id = `この名前は「${by.label}」の古いアドレスから転送するために使っています。使うには、「${by.label}」の古いアドレスからの転送を削除してください。`;
  }
  return out;
}

/** The public folder of $e (edition-rename.md §4.1): its own folder, else a past one's at the site's root; null: none (the live one at the site's top, one being prepared). */
export const publicFolderOf = (e) => e.folder ?? (e.state === 'past' && e.archivePath ? e.archivePath : null);

/** Whether $folder typed (undefined: no field) changes $e's public folder. */
const folderMoves = (e, folder) => typeof folder === 'string' && publicFolderOf(e) !== null && folder !== publicFolderOf(e);

/** Whether what is typed changes $e's name tag, address name or public folder. */
export const renameChanges = (e, { label, id, folder }) => label.trim() !== e.label || id !== e.id || folderMoves(e, folder);

/**
 * What is wrong with the public folder typed for $e (null: nothing), as the server checks its form
 * (§4.1): one in its own folder, one name; a past one at the site's root, one or two.
 */
export function publicFolderProblem(name, e) {
  if (name === '') return '公開フォルダ名を入力してください（例: 2026）。';
  if (e.folder) {
    return !FOLDER.test(name) || name.startsWith('xn--') || name === 'media' || name === 'blog'
      ? '英小文字・数字・ハイフンの名前を 1 つにしてください（例: 2026。先頭と末尾にハイフンは使えません）。media・blog と、xn-- で始まる名前は使えません。'
      : null;
  }
  return !ARCHIVE.test(name) || ARCHIVE_RESERVED.includes(name.split('/')[0])
    ? '英小文字・数字・ハイフンの名前を 1 つか 2 つ（「2026」や「archive/2026」）にしてください。media・blog・_wge では始められません。'
    : null;
}

/**
 * The body of POST /api/editions/<id>/rename: what changes, whether the old address is sent on, and
 * $dryRun; the public folder with whether its old one sends on, and the name tag typed (not in a look).
 */
export function renameBody(e, { label, id, redirect = true, folder, folderRedirect = true, confirm = '' }, dryRun = false) {
  const body = {};
  if (label.trim() !== e.label) body.label = label.trim();
  if (id !== e.id) {
    body.id = id;
    body.redirect = redirect === true;
  }
  if (folderMoves(e, folder)) {
    body.folder = folder;
    body.folderRedirect = folderRedirect === true;
    if (!dryRun) body.confirm = confirm.trim();
  }
  if (dryRun) body.dryRun = true;
  return body;
}

const CHANGE_KINDS = { editor: '編集画面', view: '関係者に見せるページ', site: '公開サイト' };

/** The addresses its look says change (changes: [{kind, from, to}]), as lines: 編集画面: before → after. */
export function changeLines(changes) {
  return (Array.isArray(changes) ? changes : [])
    .filter((c) => c && Object.hasOwn(CHANGE_KINDS, c.kind) && typeof c.from === 'string' && typeof c.to === 'string')
    .map((c) => `${CHANGE_KINDS[c.kind]}: ${c.from} → ${c.to}`);
}

/**
 * The line under the address name: the site's own addresses never change here (§1, §3.5); the live one
 * at the site's top gives the next switch the name of the folder it is kept in by default.
 */
export function renameSiteNote(e) {
  if (e.state === 'live' && !e.folder) return `サイトのアドレス（${e.url ?? 'サイトのトップ'}）は変わりません。次に公開を切り替えるとき、今のサイトを残すフォルダ名の初期値になります。`;
  if (e.folder) return `サイトのアドレス（${folderPlace(e)}）は変わりません。`;
  if (e.state === 'past' && e.archivePath) return `サイトのアドレス（サイトの ${e.archivePath}/）は変わりません。`;
  return '公開中のサイトのアドレスは変わりません。';
}

/** What the choice of sending the old address on means, said under it (§3.3, §3.5). */
export function redirectNote(redirect) {
  return redirect
    ? '古いアドレス（ブックマークや、送った「関係者に見せる」のリンク）を開くと、新しいアドレスに移動します。古いアドレスに使っていた名前は、転送を削除するまでほかのエディションに使えません。'
    : '古いアドレスはリンク切れになります。ブックマークや、送った「関係者に見せる」のリンクは開けなくなります。古い名前は、すぐにほかのエディションに使えます。';
}

/**
 * The look of a public folder's rename (§4.4: the folder of the rename's look), as the screen draws it;
 * null when it is not one.
 */
export function readFolderLook(folder) {
  if (!folder || typeof folder !== 'object' || typeof folder.from !== 'string' || typeof folder.to !== 'string') return null;
  const strings = (x) => (Array.isArray(x) ? x.filter((s) => typeof s === 'string') : []);
  return {
    from: folder.from,
    to: folder.to,
    same: folder.same === true,
    private: folder.private === true,
    redirect: folder.redirect === true,
    ready: folder.ready === true,
    stubs: {
      count: Number.isInteger(folder.stubs?.count) ? folder.stubs.count : 0,
      sample: (Array.isArray(folder.stubs?.sample) ? folder.stubs.sample : []).filter((s) => typeof s?.path === 'string' && typeof s?.to === 'string'),
    },
    moved: Number.isInteger(folder.moved) ? folder.moved : 0,
    top: folder.top === true,
    notes: strings(folder.notes),
    left: strings(folder.left),
  };
}

/** What sending the old public folder on means, said under the choice (§4.3, §4.4); $from: where it is seen now. */
export function folderRedirectNote(redirect, from = null) {
  return redirect
    ? '古いアドレスのページには、新しいアドレスの同じページへ案内するページを置きます。古いフォルダ名は、転送を削除するまでほかのエディションに使えません。'
    : `古いアドレス${from ? `（${from}…）` : ''}はリンク切れになります。検索エンジンや外のサイトからのリンクも開けなくなります。`;
}

/** The lines of a rename's problems, each as the server said it (its words are the screen's). */
export function renameProblemLines(problems) {
  return (Array.isArray(problems) ? problems : []).filter((p) => typeof p?.message === 'string' && p.message !== '').map((p) => p.message.replace(/。?$/, '。'));
}

/** Why the server refused a rename, in the screen's words, and which field it is about (null: the form). */
export function renameRefusal(res) {
  switch (res?.reason) {
    case 'confirm-needed': return { field: 'confirm', text: '確認のために入力した表示名が違います。このエディションの表示名をそのまま入力してください（何も変更していません）。' };
    case 'folder-none': return { field: 'folder', text: typeof res.message === 'string' && res.message ? `${res.message}。` : 'このエディションには公開フォルダがありません。' };
    case 'not-ready': return { field: null, text: '公開フォルダ名を変更する準備ができていません。事前チェックで見つかった問題を解決してください。' };
    case 'edition-time-limit': return { field: null, text: typeof res.message === 'string' && res.message ? `${res.message}。` : 'このサーバーでは、公開フォルダ名の変更は画面からはできません。サーバーのコマンドラインで実行してください。' };
    case 'edition-exists': return { field: 'id', text: typeof res.message === 'string' && res.message ? `${res.message}。` : 'この名前はすでに使われています。' };
    case 'edition-id-renamed': return { field: 'id', text: typeof res.message === 'string' && res.message ? `${res.message}。` : 'この名前は、名前を変更したエディションの古いアドレスとして使っています。' };
    case 'edition-id': return { field: 'id', text: '英小文字・数字・ハイフンで、32 文字以内にしてください。' };
    case 'edition-label': return { field: 'label', text: '表示名は 1 行、60 文字以内にしてください。' };
    case 'redirect-unknown': return { field: null, text: 'この転送はすでにありません。一覧を再読み込みしてください。' };
    default: return { field: null, text: manageRefusal(res, '名前を変更できませんでした。もう一度試してください。') };
  }
}

/** What happened: done when $to is listed with the name tag (and the public folder) sent, not-done while $from still is as it was. */
export function renameOutcome(after, { label, id, folder }) {
  if (after === null) return null;
  if (after.editions.some((x) => x.id === id && x.label === label.trim() && (typeof folder !== 'string' || publicFolderOf(x) === null || publicFolderOf(x) === folder))) return 'done';
  return after.switching ? 'running' : 'not-done';
}

/** The line that says it was renamed. */
export function renameDone(e, { label, id, redirect = true, folder, folderRedirect = true }) {
  const named = label.trim() !== e.label ? `表示名を「${label.trim()}」に` : '';
  const moved = id !== e.id ? `アドレスに使う名前を「${e.id}」から「${id}」に` : '';
  const placed = folderMoves(e, folder) ? `公開フォルダ名を「${publicFolderOf(e)}」から「${folder}」に` : '';
  const what = [named, moved, placed].filter(Boolean).join('、');
  const after = id === e.id ? '' : redirect ? '古いアドレスは新しいアドレスに転送します。' : '古いアドレスは転送しません。';
  const site = placed === '' ? '' : e.visibility === 'private' ? '非公開のため、ファイルは移動していません。' : folderRedirect ? '公開サイトの古いアドレスは、新しいアドレスへ案内します。' : '公開サイトの古いアドレスはリンク切れになります。';
  return `「${e.label}」の${what}変更しました。${after}${site}`;
}
