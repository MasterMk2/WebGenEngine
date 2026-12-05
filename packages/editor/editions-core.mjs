// The editions' own screen (docs/design/editions.md §6, §8; docs/design/workflow.md): what it reads
// and sends, apart from the page, so the tests run it without a browser. The editions' ways are the
// server's own (/api/editions), never an edition's: the screen, opened under /e/<id>/editor/, reaches
// them at the server's root.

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

/** The editions of GET /api/editions, those in the form the server writes; null when it is not that answer. */
export function readEditions(data) {
  if (data?.wge !== 1 || data.ok !== true || !Array.isArray(data.editions)) return null;
  return data.editions.filter((e) => e && typeof e.id === 'string' && ID.test(e.id) && typeof e.label === 'string' && Object.hasOwn(STATE_WORDS, e.state)).map((e) => ({
    id: e.id,
    label: e.label,
    state: e.state,
    url: typeof e.url === 'string' && /^https?:\/\//.test(e.url) ? e.url : null,
    createdAt: Number.isInteger(e.createdAt) ? e.createdAt : null,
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
    case 'network': return field(null, 'サーバーにつながりませんでした。何も作っていないか、一覧を読み直して確かめてください。');
    case 'storage': return field(null, '作れませんでした。何も変えていません。もう一度押すか、運営者に知らせてください。');
    default: return field(null, typeof res?.message === 'string' && res.message ? res.message : '作れませんでした。');
  }
}
