// The list of pages on the server: blog posts (docs/design/blog.md) or a site's pages with its
// header and footer (docs/design/site.md). Open one in the editor, start a new one, delete a draft
// and restore it. Needs the save API (packages/server); the editor opens a page with
// index.html#p=<id>.

import { addressShown, cleanTitle, dateLabel, foldersOf, FOOTER, HEADER, LANG_NAMES, LANG_WORDS, mayBeAdmin, nameWidth, newPostId, NOT_FOUND, NOT_FOUND_PATH, pageIdFor, pairPages, partLang, postsInLayout, postTemplate, readAddress, shownLater, today, translationPath } from './posts-core.mjs';
import { createEntries } from './entries.mjs';
import { enrollNeeded, goToEnroll, goToLogin, loginNeeded, offerSignIn, showAccount, signedOut } from './session.mjs';
import { markScheduled, scheduleInEntries, showOperations } from './operations-ui.mjs';
import { editionLine, editionOf, pinnedHref } from './edition-core.mjs';

const $ = (id) => document.getElementById(id);

// On a phone the toolbar's many ways in fold under 「メニュー」 (editor.css, 640px and less): opened,
// they are a list of full rows to press; elsewhere the button is not shown and they stay in a line.
$('tools-toggle').addEventListener('click', () => {
  const open = $('tools-toggle').getAttribute('aria-expanded') !== 'true';
  $('tools-toggle').setAttribute('aria-expanded', String(open));
  $('tools-links').classList.toggle('open', open);
});
const headers = { 'content-type': 'application/json', 'x-wge-request': '1' };

// The words that differ between a blog and a site of pages.
const WORDS = {
  blog: { page: '記事', list: '記事一覧', empty: 'まだ記事はありません。上でタイトルを入力して作成してください。' },
  site: { page: 'ページ', list: 'ページ一覧', empty: 'まだページはありません。上でタイトルとアドレスを入力して作成してください。' },
};
// The site's pages as listed ({id, title, path}): a new page's address is checked against them as it
// is typed, and their folders are offered to put it in.
let sitePagesNow = [];
// Where the site (or the edition opened) is seen, from ping; null when the server does not say.
let siteUrl = null;
let words = WORDS.blog;
let siteMode = false;
// A site with a blog (site.md §9): the blog's posts and the site's pages, each in a list of its own.
let withBlog = false;
// Ids in use (pages, deleted pages and the parts), so a new page never takes another's.
let taken = new Set([HEADER, FOOTER]);
// The site's data types (data.md §5): their lists here and the form of one thing (#e=<id>).
let entries = null;
// Requests to publish (review.md §5): what waits for an editor, and a mark on each page's row.
let reviews = null;
// 「ひな形からサイトを作る」 (patterns.md §3), in a site of pages.
let starter = null;
// The site's languages, the main one first (i18n.md §8); empty for a site in one language.
let siteLangs = [];
// Each other language's own header and footer (part-header-en, …), also ids no page may take.
const langParts = () => siteLangs.slice(1).flatMap((lang) => [`${HEADER}-${lang}`, `${FOOTER}-${lang}`]);
// The page for addresses not found (site.md §11): for a site with its address, not an edition's.
let notFoundOn = false;
// Its row as the list gives it, once it is made; null before.
let notFoundNow = null;
// A blog's categories (taxonomy.md §6.2): the list of them and its module (terms-core.mjs), once the
// server answers; null where it does not (no blog, or a front that does not pass the way or the file).
let termsNow = null;
let termsCore = null;
// The blog's posts as last listed, shown through the filter.
let postsNow = [];
// Whether the posts' layout is published, as last listed: a new post is then made without a heading of
// its title, its PostTitle writing it (postsInLayout; classic-theme-import.md §8.3 の 2).
let postsLayoutOn = false;
const FILTER_KEY = 'wge-posts-category';

// The line under the form; `action` is a button after the text, such as 元に戻す.
function status(text, kind = '', action = null) {
  const el = $('status');
  el.replaceChildren(text);
  el.className = `posts-status ${kind}`;
  if (action) {
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = action.label;
    button.addEventListener('click', action.run, { once: true });
    el.append(' ', button);
  }
}

// The API's answer, or a refusal in the same form (network, or a page that is not the API's).
async function call(path, body) {
  try {
    const res = await fetch(`../api${path}`, body === undefined ? { cache: 'no-store' } : { method: 'POST', cache: 'no-store', headers, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    // Signed out meanwhile (standalone.md §5): the page stays, and offers to sign in again.
    if (signedOut(data)) offerSignIn(refresh);
    return data?.wge === 1 ? data : { ok: false, reason: 'blocked' };
  } catch {
    return { ok: false, reason: 'network' };
  }
}

const said = (res, fallback) => (typeof res.message === 'string' && res.message ? res.message : fallback);

// A site's page: where it is written now, and where it goes when next published.
function pageState(page) {
  if (!siteMode || page.kind === 'post') return [dateLabel(page.date), page.published ? '公開中' : '下書き'].filter(Boolean).join('・');
  if (!page.published) return '下書き';
  if (page.livePath && page.livePath !== page.path) return `公開中（${addressShown(page.livePath)}）・次の公開でアドレスが変わります`;
  return '公開中';
}

function render(pages, list = $('post-list'), empty = words.empty) {
  list.replaceChildren();
  if (pages.length === 0) {
    const li = document.createElement('li');
    li.className = 'empty';
    li.textContent = empty;
    list.append(li);
    return;
  }
  // A site in two languages (i18n.md §8): each translation under its original, and the
  // translations whose original was deleted after the rest.
  if (siteLangs.length > 1 && pages.some((p) => typeof p.lang === 'string')) {
    const { rows, orphans } = pairPages(pages);
    for (const { page, translations } of rows) {
      const li = pageRow(page);
      li.append(translationList(page, translations));
      list.append(li);
    }
    for (const page of orphans) list.append(pageRow(page, `${LANG_WORDS[page.lang] ?? page.lang}版・元のページがありません（削除されています）`));
    return;
  }
  for (const page of pages) list.append(pageRow(page));
}

// One page of the list: its title (opening it in the editor), path, state and the row's buttons.
// `note` is said after its state, such as the original being gone.
function pageRow(page, note = '') {
  const li = document.createElement('li');
  const a = document.createElement('a');
  a.href = `index.html#p=${page.id}`;
  a.textContent = page.title;
  li.append(a, rowSide(page, note));
  if (page.published) li.classList.add('live');
  return li;
}

function rowSide(page, note = '') {
  const side = document.createElement('span');
  side.className = 'post-side';
  if (siteMode && page.kind !== 'post') {
    const path = document.createElement('code');
    path.className = 'post-path';
    path.textContent = typeof page.path === 'string' ? addressShown(page.path) : '';
    side.append(path);
  }
  const meta = document.createElement('span');
  meta.className = 'post-meta';
  meta.textContent = [pageState(page), note].filter(Boolean).join('・');
  side.append(meta);
  // A post's categories, when it has any (taxonomy.md §6.2).
  const cats = termsNow && termsCore ? termsCore.categoryNames(page, termsNow.categories) : [];
  if (cats.length > 0) {
    const line = document.createElement('span');
    line.className = 'post-meta post-cats';
    line.textContent = `カテゴリー：${cats.join('、')}`;
    side.append(line);
  }
  // A translation behind its original, said in words and not by colour alone (i18n.md §2).
  if (page.stale === true) {
    const mark = document.createElement('span');
    mark.className = 'post-stale';
    mark.textContent = '元のページが更新されました';
    side.append(mark);
  }
  // A published page is made a draft first (非公開に戻す), so deleting never changes the site.
  // A site's first page stays (the editor opens it by default).
  if (!page.published && !(siteMode && page.id === 'top')) side.append(rowButton('削除', `「${page.title}」を削除`, 'danger needs-publish', () => remove(page)));
  // A published page can be taken off the site here; its draft stays. A site's first page stays up.
  if (page.published && !(siteMode && page.id === 'top')) side.append(rowButton('非公開にする', `「${page.title}」を非公開にする`, 'needs-publish', () => unpublish(page)));
  return side;
}

// Under a page in the main language, a small row for each other language: its translation (opened
// by the language's name), or a button that makes one.
function translationList(page, translations) {
  const ul = document.createElement('ul');
  ul.className = 'post-langs';
  ul.setAttribute('aria-label', `「${page.title}」のほかの言語`);
  for (const lang of siteLangs.slice(1)) {
    const name = LANG_NAMES[lang] ?? lang;
    const t = translations[lang];
    const li = document.createElement('li');
    if (t) {
      const a = document.createElement('a');
      a.href = `index.html#p=${t.id}`;
      a.lang = lang;
      a.textContent = name;
      a.setAttribute('aria-label', `${name}：${t.title}`);
      li.append(a, rowSide(t));
      if (t.published) li.classList.add('live');
    } else {
      const make = rowButton(`${LANG_WORDS[lang] ?? name}版を作成`, `「${page.title}」の${LANG_WORDS[lang] ?? name}版を作成`, '', () => makeTranslation(page, lang));
      const where = document.createElement('code');
      where.className = 'post-path';
      const at = translationPath(page.path, lang);
      where.textContent = at ? addressShown(at) : `/${lang}/…`;
      li.append(make, where);
      li.classList.add('post-lang-missing');
    }
    ul.append(li);
  }
  return ul;
}

// The original's content to start a translation from: its published version, else its draft.
async function contentOf(page) {
  const versions = await call(`/pages/${page.id}/versions`);
  const live = versions.ok ? versions.versions.find((v) => v.live) : undefined;
  if (live) {
    const version = await call(`/pages/${page.id}/versions/${live.id}`);
    return version.ok ? version.source : null;
  }
  const opened = await call(`/pages/${page.id}/load`, { initialSource: '' });
  return opened.ok ? opened.draft.source : null;
}

// 英語版を作る: the original's title and content, at its path under the language's folder, then the
// editor opens the new page to translate it (i18n.md §8).
async function makeTranslation(page, lang) {
  const name = LANG_WORDS[lang] ?? lang;
  const path = translationPath(page.path, lang);
  if (!path) {
    status(`「${page.title}」は 3 階層のフォルダの中（${addressShown(page.path)}）にあるため、${lang}/ を付けると 4 階層になり作成できません。元のページのアドレスの階層を浅くしてから押してください。`, 'error');
    return;
  }
  const source = await contentOf(page);
  if (source === null) {
    await refresh();
    status(`「${page.title}」の内容を読み込めませんでした。もう一度押してください。`, 'error');
    return;
  }
  const meta = { title: page.title, path, lang, of: page.id };
  let id = pageIdFor(path, taken);
  let res = await call(`/pages/${id}/load`, { initialSource: source, meta });
  // Someone made a page with this id a moment ago: take the next one. When the id is free and it is
  // still "exists", the translation is there already (perhaps deleted).
  if (!res.ok && res.reason === 'exists') {
    await refresh();
    const again = pageIdFor(path, taken);
    if (again !== id) {
      id = again;
      res = await call(`/pages/${id}/load`, { initialSource: source, meta });
    }
  }
  if (!res.ok) {
    await refresh();
    const why = {
      exists: `「${page.title}」の${name}版はすでにあります。一覧に無い場合はゴミ箱にあるので、そこから復元してください。`,
      'path-taken': `アドレス「${addressShown(path)}」は、ほかのページ（ゴミ箱のページを含む）が使っています。そのページのアドレスを変更してから、もう一度押してください。`,
      invalid: `「${page.title}」の${name}版は作成できません（元のページが削除されたか、ほかの人が変更しました）。一覧を再読み込みしました。`,
    }[res.reason];
    status(why ?? said(res, `${name}版を作成できませんでした。もう一度押してください。`), 'error');
    return;
  }
  location.href = `index.html#p=${id}`;
}

// The site's own parts (nocode-plugins.md §3.3): their module, loaded so that a front which passes the
// editor's files one by one, and not this one yet, leaves the list as it was; null until then or without.
let partsCore = null;
const partsCoreRead = import('./parts-core.mjs').then((m) => { partsCore = m; }).catch(() => {});

// The layouts (classic-theme-import.md §3.7.5), loaded the same way.
let layoutCore = null;
const layoutCoreRead = import('./layout-core.mjs').then((m) => { layoutCore = m; }).catch(() => {});

// The group 「レイアウト」 under the parts: each kind the site has, opened in the editor (made there when
// first opened, from the look the site has without it), with its state. Taking one off the site is in
// the editor, as the header's (with what it changes).
function renderLayouts(listed) {
  const rows = layoutCore !== null && siteMode ? layoutCore.layoutRows(ping, listed, LANG_WORDS) : [];
  $('layouts').hidden = rows.length === 0;
  const list = $('layout-list');
  list.replaceChildren();
  for (const row of rows) {
    const li = document.createElement('li');
    const a = document.createElement('a');
    a.href = `index.html#p=${row.id}`;
    a.textContent = row.title;
    const side = document.createElement('span');
    side.className = 'post-side';
    const meta = document.createElement('span');
    meta.className = 'post-meta';
    meta.textContent = layoutCore.layoutStateWords(row);
    side.append(meta);
    li.append(a, side);
    if (row.published) li.classList.add('live');
    list.append(li);
  }
}

// The parts people made, under the header and footer: each opened in the editor, with how many pages
// use it, and publishing, taking off the site and deleting here. Only where they are offered.
/** The published pages shown at most in the notice of parts that do not go in as written (the rest counted). */
const PROBLEMS_SHOWN = 10;

/**
 * The published pages their parts do not go into as written (nocode-plugins.md §2.5, v1's A8): left as
 * they were (the part gone, too large), or a Fill shown as the part's own content. Above the lists, each
 * page linked to its editor; nothing when there is none (or the server does not say: a front before it).
 */
function renderPartProblems(listed) {
  const box = $('part-problems');
  const problems = partsCore?.partProblemsFrom ? partsCore.partProblemsFrom(listed) : [];
  box.hidden = problems.length === 0;
  if (problems.length === 0) {
    box.replaceChildren();
    return;
  }
  const parts = partsCore.allPartsFrom(listed);
  const labelOf = (name) => parts.get(name)?.label ?? name;
  const slotLabel = (part, slot) => parts.get(part)?.slots.find((s) => s.name === slot)?.label ?? slot;
  const head = document.createElement('p');
  head.className = 'part-problems-head';
  head.textContent = '共通パーツの都合で、意図どおりに公開できていないページがあります。ページを開いて、共通パーツか、そのページに入れた内容を直してください。';
  const list = document.createElement('ul');
  for (const p of problems.slice(0, PROBLEMS_SHOWN)) {
    const li = document.createElement('li');
    const a = document.createElement('a');
    a.href = `index.html#p=${p.id}`;
    a.textContent = p.title || p.id;
    li.append(a, `：${partsCore.partProblemWords(p, labelOf, slotLabel)}`);
    list.append(li);
  }
  if (problems.length > PROBLEMS_SHOWN) {
    const li = document.createElement('li');
    li.textContent = `ほか ${problems.length - PROBLEMS_SHOWN} 件`;
    list.append(li);
  }
  box.replaceChildren(head, list);
}

function renderUserParts(listed) {
  const list = $('user-part-list');
  list.replaceChildren();
  const offered = partsCore !== null && siteMode && partsCore.partsOffered(ping, listed);
  $('user-parts').hidden = !offered;
  $('site-parts-title').hidden = !offered;
  if (!offered) return;
  const rows = [...partsCore.userPartsFrom(listed).values()];
  // Taking them out as a plugin (nocode-plugins.md §4.3): admins on the site on its own.
  showExportPlugin(rows.some((p) => p.published));
  // The parts of the plugins that are on (§4.5): listed after them, never opened, published or deleted here.
  const plugins = partsCore.pluginPartsFrom ? [...partsCore.pluginPartsFrom(listed).values()] : [];
  if (rows.length === 0) {
    const li = document.createElement('li');
    li.className = 'empty';
    li.textContent = 'まだありません。エディタでページの部品を選び、右の欄の「共通パーツとして保存…」を押すと、ここに並びます。';
    list.append(li);
  }
  for (const part of rows) {
    const li = document.createElement('li');
    const a = document.createElement('a');
    a.href = `index.html#p=${part.id}`;
    a.textContent = part.label;
    const side = document.createElement('span');
    side.className = 'post-side';
    const meta = document.createElement('span');
    meta.className = 'post-meta';
    meta.textContent = partsCore.partStateWords(part);
    side.append(meta);
    if (!part.published) {
      side.append(rowButton('公開', `共通パーツ「${part.label}」を公開`, 'needs-publish', () => publishPart(part)));
      side.append(rowButton('削除', `共通パーツ「${part.label}」を削除`, 'danger needs-publish', () => removePart(part)));
    } else {
      side.append(rowButton('非公開にする', `共通パーツ「${part.label}」を非公開にする`, 'needs-publish', () => unpublishPart(part)));
    }
    li.append(a, side);
    if (part.published) li.classList.add('live');
    list.append(li);
  }
  for (const part of plugins) {
    const li = document.createElement('li');
    li.className = 'live';
    const side = document.createElement('span');
    side.className = 'post-side';
    side.append(Object.assign(document.createElement('span'), { className: 'post-meta', textContent: partsCore.partStateWords(part) }));
    li.append(Object.assign(document.createElement('span'), { textContent: part.label }), side);
    list.append(li);
  }
}

// "プラグインとしてエクスポート" (nocode-plugins.md §4.3): for admins where the server takes a plugin's
// zip (GET /api/plugin-files answers them alone), once a part is published. The window is a module of
// its own, loaded when it is first opened.
let exportShown = null;
async function showExportPlugin(any) {
  const button = $('export-plugin');
  button.hidden = true;
  if (!any || !ping.account || !mayBeAdmin(ping.account)) return;
  exportShown ??= fetch('../api/plugin-files', { cache: 'no-store' }).then((r) => r.json()).then((d) => d?.wge === 1 && d.ok === true).catch(() => false);
  button.hidden = !(await exportShown);
}
$('export-plugin').addEventListener('click', async (e) => {
  const opener = e.currentTarget;
  const ui = await import('./plugin-export.mjs').catch(() => null);
  if (ui === null) {
    status('プラグインとしてエクスポートする画面を読み込めませんでした。開き直してください。', 'error');
    return;
  }
  ui.openExportDialog({ opener, status });
});

async function publishPart(part) {
  const opened = await call(`/pages/${part.id}/load`, { initialSource: '' });
  const res = opened.ok ? await call(`/pages/${part.id}/publish`, { revision: opened.draft.revision }) : opened;
  await refresh();
  if (res.ok) status(`共通パーツ「${part.label}」を公開しました。エディタの ＋ の「共通パーツ」から、ページに置けます。`);
  else status(said(res, '公開できませんでした。もう一度押してください。'), 'error');
}

// A part pages on the site use is not taken off it (409 part-in-use): the pages are named.
async function unpublishPart(part) {
  if (!window.confirm(`共通パーツ「${part.label}」を非公開にしますか？\n新しくページに置けなくなります。内容は下書きに残り、もう一度公開すれば元に戻ります。`)) return;
  const versions = await call(`/pages/${part.id}/versions`);
  const live = versions.ok ? versions.versions.find((v) => v.live) : undefined;
  const res = live ? await call(`/pages/${part.id}/undo-publish`, { versionId: live.id, unpublish: true }) : versions;
  await refresh();
  if (res.ok && live) status(`共通パーツ「${part.label}」を非公開にしました。`);
  else if (res.reason === 'part-in-use') status(partsCore.inUseWords(part.label, res.pages, 'unpublish'), 'error');
  else status(res.ok ? 'この共通パーツはすでに公開されていません。' : said(res, '非公開にできませんでした。もう一度押してください。'), res.ok ? '' : 'error');
}

// Deleting can be undone (the bin), so it asks nothing first; a part in use is not deleted.
async function removePart(part) {
  const res = await call(`/pages/${part.id}/delete`, {});
  await refresh();
  if (res.ok) status(`共通パーツ「${part.label}」を削除しました。`, '', { label: '元に戻す', run: () => restore({ id: part.id, title: part.label }) });
  else if (res.reason === 'part-in-use') status(partsCore.inUseWords(part.label, res.pages, 'delete'), 'error');
  else status(res.reason === 'published' ? '公開中の共通パーツは削除できません。「非公開にする」を押してから削除してください。' : said(res, '削除できませんでした。もう一度押してください。'), 'error');
}

// The header and footer, each opened in the editor like a page.
function renderParts(parts) {
  const list = $('part-list');
  list.replaceChildren();
  const names = { [HEADER]: 'ヘッダー', [FOOTER]: 'フッター' };
  for (const part of parts) {
    const li = document.createElement('li');
    const a = document.createElement('a');
    a.href = `index.html#p=${part.id}`;
    // With languages, each part says whose it is; another language's stands in for nothing until it
    // is published, and the main one's is on its pages meanwhile (i18n.md §5).
    const own = siteLangs.length > 1 ? partLang(part.id) : null;
    const base = own ? part.id.slice(0, -own.length - 1) : part.id;
    a.textContent = siteLangs.length > 1 ? `${names[base] ?? part.id}（${LANG_WORDS[own ?? siteLangs[0]] ?? own}）` : names[part.id] ?? part.id;
    const meta = document.createElement('span');
    meta.className = 'post-meta';
    const main = `${LANG_WORDS[siteLangs[0]] ?? ''}の${names[base] ?? ''}`;
    const pages = `${LANG_WORDS[own] ?? own}のページ`;
    meta.textContent = own
      ? !part.loaded ? `まだありません（開くと${main}のものをコピーして作成します。それまで${pages}には${main}のものが表示されます）` : part.published ? '公開中' : `下書き（${pages}には${main}のものが表示されています）`
      : !part.loaded ? 'まだありません（開くと作成します）' : part.published ? '公開中' : '下書き（どのページにも表示されていません）';
    li.append(a, meta);
    if (part.published) li.classList.add('live');
    list.append(li);
  }
}

// The page for addresses not found: opened in the editor as a page, made when first opened. While
// another page has its address, it cannot be made (the server says so too): that page is named.
function renderNotFound(page) {
  const list = $('not-found-list');
  list.replaceChildren();
  const li = document.createElement('li');
  const other = page ? null : sitePagesNow.find((p) => p.path === NOT_FOUND_PATH);
  const path = document.createElement('code');
  path.className = 'post-path';
  path.textContent = addressShown(NOT_FOUND_PATH);
  const meta = document.createElement('span');
  meta.className = 'post-meta';
  // Its address and state on the right, as a page's row has them.
  const side = document.createElement('span');
  side.className = 'post-side';
  side.append(path, meta);
  if (other) {
    const title = document.createElement('span');
    title.className = 'post-title';
    title.textContent = 'ページが見つかりません';
    meta.textContent = `作成できません。「${other.title}」がこのアドレスを使っています。そのページのアドレスを変更すると作成できます`;
    li.append(title, side);
  } else {
    const a = document.createElement('a');
    a.href = `index.html#p=${NOT_FOUND}`;
    a.textContent = page?.title ?? 'ページが見つかりません';
    meta.textContent = !page ? 'まだありません（開くと作成します）' : page.published ? '公開中' : '下書き（まだ表示されていません）';
    li.append(a, side);
  }
  if (page?.published) li.classList.add('live');
  list.append(li);
}

function renderDeleted(pages) {
  $('trash').hidden = pages.length === 0;
  $('trash-count').textContent = String(pages.length);
  const list = $('trash-list');
  list.replaceChildren();
  for (const page of pages) {
    const li = document.createElement('li');
    const title = document.createElement('span');
    title.className = 'post-title';
    title.textContent = page.title || '（タイトルなし）';
    const side = document.createElement('span');
    side.className = 'post-side';
    const meta = document.createElement('span');
    meta.className = 'post-meta';
    meta.textContent = `${dateLabel(today(new Date(page.deletedAt)))}に削除`;
    side.append(meta, rowButton('復元', `「${page.title || '（タイトルなし）'}」を復元`, 'needs-publish', () => restore(page)));
    li.append(title, side);
    list.append(li);
  }
}

function rowButton(text, label, className, run) {
  const button = document.createElement('button');
  button.type = 'button';
  button.textContent = text;
  button.className = className;
  button.setAttribute('aria-label', label);
  button.addEventListener('click', async () => {
    button.disabled = true;
    await run();
    button.disabled = false;
  });
  return button;
}

// ------------------------------------------------ a blog's categories (taxonomy.md §6.2)

// Their list, asked without call(), so that a refusal (no blog, a front that does not pass it) or no
// answer leaves the list of posts as it was and says nothing.
async function readTerms() {
  try {
    const data = await (await fetch('../api/terms', { cache: 'no-store' })).json();
    return data?.wge === 1 && data.ok === true && Array.isArray(data.categories) && Array.isArray(data.tags) ? data : null;
  } catch {
    return null;
  }
}

// The filter over the posts: shown with the categories there are; what was chosen is kept in the tab.
function fillFilter() {
  $('post-filter').hidden = termsNow === null;
  if (termsNow === null) return;
  const pick = $('filter-pick');
  pick.hidden = termsNow.categories.length === 0;
  const select = $('category-filter');
  let chosen = sessionStorage.getItem(FILTER_KEY) ?? '';
  if (!termsCore.filterKnown(chosen, termsNow.categories)) chosen = '';
  select.replaceChildren(...termsCore.filterChoices(termsNow.categories).map((c) => new Option(c.label, c.value)));
  select.value = pick.hidden ? '' : chosen;
}

// The blog's posts, through the filter. None for the category chosen: said, with the way out.
function renderPosts() {
  const choice = termsNow && !$('filter-pick').hidden ? $('category-filter').value : '';
  const shown = choice === '' ? postsNow : termsCore.filterPosts(postsNow, choice, termsNow.categories);
  $('filter-count').textContent = choice === '' ? '' : `${shown.length} 件`;
  if (shown.length > 0 || postsNow.length === 0) {
    render(shown);
    return;
  }
  const list = $('post-list');
  const li = document.createElement('li');
  li.className = 'empty';
  li.append(choice === 'none' ? 'カテゴリーの無い記事はありません。' : 'このカテゴリーの記事はありません。', ' ', rowButton('絞り込みを解除', '絞り込みを解除して、すべての記事を表示', '', async () => {
    $('category-filter').value = '';
    sessionStorage.removeItem(FILTER_KEY);
    renderPosts();
    $('category-filter').focus();
  }));
  list.replaceChildren(li);
}

$('category-filter').addEventListener('change', () => {
  sessionStorage.setItem(FILTER_KEY, $('category-filter').value);
  renderPosts();
});

// Both lists, read again after a change (another person may have changed them too).
async function refresh() {
  const [listed, deleted, terms] = await Promise.all([call('/pages'), call('/deleted-pages'), termsCore ? readTerms() : null]);
  const gone = [...(deleted.pages ?? []), ...(deleted.sitePages ?? []), ...(deleted.entries ?? [])].sort((a, b) => b.deletedAt - a.deletedAt);
  // Before the lists are drawn: a type's list says, under its new thing's name, which are in use.
  taken = new Set([HEADER, FOOTER, NOT_FOUND, ...langParts(), ...(listed.userParts ?? []).map((p) => p.id), ...(listed.pages ?? []).map((p) => p.id), ...(listed.sitePages ?? []).map((p) => p.id), ...(listed.entries ?? []).map((p) => p.id), ...gone.map((p) => p.id)]);
  if (termsCore) {
    termsNow = terms;
    fillFilter();
  }
  if (listed.ok) {
    postsNow = listed.pages;
    postsLayoutOn = postsInLayout(listed);
    renderPosts();
    if (withBlog) render(listed.sitePages ?? [], $('page-list'), WORDS.site.empty);
    if (Array.isArray(listed.parts)) renderParts(listed.parts);
    await partsCoreRead;
    renderUserParts(listed);
    renderPartProblems(listed);
    await layoutCoreRead;
    renderLayouts(listed);
    if (entries && Array.isArray(listed.entries)) entries.renderLists(listed.entries);
  } else {
    status(said(listed, `${words.list}を読み込めませんでした。`), 'error');
  }
  if (deleted.ok) renderDeleted(gone);
  if (listed.ok && siteMode) {
    sitePagesNow = [...(listed.pages ?? []), ...(listed.sitePages ?? [])].filter((p) => typeof p?.path === 'string');
    notFoundNow = listed.notFound && typeof listed.notFound === 'object' ? listed.notFound : null;
    if (notFoundOn) renderNotFound(notFoundNow);
    fillFolders();
    checkAddress();
  }
  // Pages waiting for their time: a mark with it (operations.md §2), where the server has schedules.
  if (listed.ok) await markScheduled(refresh);
  if (listed.ok) await reviews?.show(listed);
  if (listed.ok) starter?.update(listed);
  return listed.ok;
}

// Deleting can be undone, so it asks nothing first: the line under the form offers 元に戻す.
async function remove(page) {
  const res = await call(`/pages/${page.id}/delete`, {});
  if (res.ok) {
    await refresh();
    status(`「${page.title}」を削除しました。`, '', { label: '元に戻す', run: () => restore(page) });
    return;
  }
  const why = {
    published: `この${words.page}は公開中のため削除できません。「非公開にする」を押してから削除してください。`,
    deleted: `この${words.page}はすでに削除されています。`,
  }[res.reason];
  await refresh();
  status(why ?? said(res, '削除できませんでした。もう一度押してください。'), 'error');
}

// The page leaves the public site at once, so it asks first. The draft stays; publishing it again
// in the editor brings it back.
async function unpublish(page) {
  const kind = page.kind === 'page' || (siteMode && !withBlog) ? WORDS.site.page : WORDS.blog.page;
  if (!window.confirm(`「${page.title}」を非公開にしますか？\nサイトに表示されなくなります。内容は下書きに残り、エディタでもう一度公開すれば元に戻ります。`)) return;
  const versions = await call(`/pages/${page.id}/versions`);
  const live = versions.ok ? versions.versions.find((v) => v.live) : undefined;
  if (!versions.ok || live === undefined) {
    await refresh();
    status(versions.ok ? `この${kind}はすでに公開されていません。` : said(versions, '非公開にできませんでした。もう一度押してください。'), versions.ok ? '' : 'error');
    return;
  }
  const res = await call(`/pages/${page.id}/undo-publish`, { versionId: live.id, unpublish: true });
  await refresh();
  // The site may show it only some minutes later (a cache in front, requirements §3.3).
  if (res.ok) status(shownLater(`「${page.title}」を非公開にしました。下書きとして一覧にあります。`));
  else status(res.reason === 'not-live' ? 'ほかの人が公開し直したため、非公開にできませんでした。もう一度押してください。' : said(res, '非公開にできませんでした。もう一度押してください。'), 'error');
}

async function restore(page) {
  const res = await call(`/pages/${page.id}/restore`, {});
  await refresh();
  if (res.ok) status(`「${page.title}」を復元しました。下書きとして一覧にあります。`);
  else status(res.reason === 'not-deleted' ? `この${words.page}はすでに一覧に戻っています。` : said(res, '復元できませんでした。もう一度押してください。'), 'error');
}

// A site of pages: the form takes a path instead of a date, and the header and footer are listed.
function useSiteWords(siteName) {
  siteMode = true;
  words = WORDS.site;
  $('site-name').textContent = siteName;
  document.title = `${siteName} – ${words.list}`;
  $('new-heading').textContent = '新しいページ';
  $('create').textContent = '作成';
  $('new-date-field').hidden = true;
  $('new-date').disabled = true;
  showAddress(true);
  $('list-title').textContent = 'ページ';
  $('list-hint').textContent = '下書きのページは「削除」でゴミ箱に移せます。公開中のページは、「非公開にする」で下書きにしてから削除します。アドレスを変更したページは、次に公開したときに新しいアドレスへ移ります。';
  $('parts').hidden = false;
  $('trash-label').textContent = 'ゴミ箱';
}

// A site with a blog: the form makes a post or a page, the blog's posts are listed first (written
// most often), then the site's pages and the parts.
function useSiteWithBlog(siteName) {
  siteMode = true;
  withBlog = true;
  $('site-name').textContent = siteName;
  document.title = `${siteName} – 一覧`;
  $('new-kind').hidden = false;
  $('list-title').textContent = 'ブログの記事';
  $('site-pages').hidden = false;
  $('parts').hidden = false;
  $('trash-label').textContent = 'ゴミ箱';
  for (const radio of document.querySelectorAll('input[name="kind"]')) radio.addEventListener('change', showKind);
  showKind();
}

const kindChosen = () => document.querySelector('input[name="kind"]:checked')?.value ?? 'post';

// The fields of what is made: a post's date, or a page's path.
function showKind() {
  const page = kindChosen() === 'page';
  words = page ? WORDS.site : WORDS.blog;
  $('new-heading').textContent = page ? '新しいページ' : '新しい記事';
  $('create').textContent = '作成';
  $('new-date-field').hidden = page;
  $('new-date').disabled = page;
  showAddress(page);
}

// ------------------------------------------------ a new page's address (site.md §6.1)

// The address's field, for a page; a post has a date instead.
function showAddress(on) {
  $('new-path-field').hidden = !on;
  $('new-path').disabled = !on;
  $('new-folder').disabled = !on || $('new-folder').hidden;
  $('new-path-hint').hidden = !on;
  checkAddress();
}

// The folders the site's pages are in, to choose before the name ("/", "/en/"); with none, a "/" alone.
// The site's own address (long for an edition being prepared) is said in the line under the field,
// so that the folder, which tells the choices apart, is never cut off here.
function fillFolders() {
  const select = $('new-folder');
  const folders = foldersOf(sitePagesNow.map((p) => p.path));
  const chosen = select.value;
  select.replaceChildren(new Option('/', ''), ...folders.map((f) => new Option(`/${f}`, f)));
  select.value = folders.includes(chosen) ? chosen : '';
  select.hidden = folders.length === 0;
  select.disabled = select.hidden || $('new-path').disabled;
  $('new-root').hidden = !select.hidden;
  $('new-root').textContent = '/';
}

// The line under the form says where the page will be seen, or what is wrong, as the name is typed.
// `submitting`: an empty name is a problem then, not before. Returns the path, or null.
function checkAddress(submitting = false) {
  const folder = $('new-folder').value;
  const name = $('new-path').value;
  const line = $('new-path-hint');
  // A folder's first page is the folder itself: the name may be left empty there.
  $('new-path').required = folder === '';
  const typed = name.trim();
  $('new-path').style.width = `${nameWidth(name, $('new-path').placeholder)}ch`;
  $('new-ext').hidden = (typed === '' && folder !== '') || /(?:\/|\.html)$/i.test(typed);
  let problem = null;
  let path = null;
  if (typed === '' && folder === '') {
    if (submitting) problem = 'アドレスを入力してください（例: access）。';
  } else {
    // Its address is the page for addresses not found's, made or not (site.md §11).
    const pages = notFoundOn ? [...sitePagesNow, { id: NOT_FOUND, title: notFoundNow?.title ?? '見つからないときのページ', path: NOT_FOUND_PATH }] : sitePagesNow;
    ({ path, problem } = readAddress(folder, name, pages));
  }
  line.classList.toggle('problem', problem !== null);
  $('new-path').setAttribute('aria-invalid', String(problem !== null));
  if (problem !== null) line.textContent = problem;
  else if (path !== null) line.textContent = `公開すると ${addressShown(path, siteUrl)} に表示されます。あとから変更できます。`;
  else line.textContent = '英小文字・数字・ハイフンで入力します（例: access、sponsors）。.html は不要です。あとから変更できます。';
  return problem === null ? path : null;
}

$('new-path').addEventListener('input', () => checkAddress());
// The field is as wide as the name, so that .html stands after it: the rest of the box focuses it too.
$('new-path-field').querySelector('.address-box').addEventListener('mousedown', (e) => {
  if (e.target === e.currentTarget || e.target.classList.contains('address-ext')) {
    e.preventDefault();
    $('new-path').focus();
  }
});
$('new-folder').addEventListener('change', () => checkAddress());

const ping = await call('/ping');
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === false) {
  status(said(ping, 'サーバーに接続できません。しばらくしてから開き直してください。'), 'error');
} else {
  // Which edition (editions.md §6): opened without /e/<id>, the page goes to itself under it, so that
  // it keeps saving to the edition it opened even if another is made live meanwhile.
  const edition = editionOf(ping);
  const pinned = pinnedHref(location.href, edition);
  if (pinned !== null) {
    location.replace(pinned);
    await new Promise(() => {});
  }
  if (edition !== null) {
    $('edition-bar').textContent = editionLine(edition);
    $('edition-bar').hidden = false;
  }
  showAccount(ping.account);
  // Where a new page will be seen is said under its address as it is typed.
  if (typeof ping.siteUrl === 'string' && /^https?:\/\//.test(ping.siteUrl)) siteUrl = ping.siteUrl;
  // A site's languages (i18n.md §8): nothing of them shows without.
  if (ping.site === true && Array.isArray(ping.langs) && ping.langs.length > 1 && ping.langs.every((l) => typeof l === 'string')) siteLangs = ping.langs;
  if (ping.site === true && ping.blog === true && typeof ping.siteName === 'string') {
    useSiteWithBlog(ping.siteName);
  } else if (ping.site === true && typeof ping.siteName === 'string') {
    useSiteWords(ping.siteName);
  } else if (typeof ping.blogTitle === 'string') {
    $('site-name').textContent = ping.blogTitle;
    document.title = `${ping.blogTitle} – 記事一覧`;
  }
  // The page for addresses not found (site.md §11): a site with its address, not an edition's, whose
  // folders a switch moves.
  notFoundOn = siteMode && siteUrl !== null && edition === null;
  $('not-found').hidden = !notFoundOn;
  // A blog has a header and footer too (blog.md §8): in its contents page and every post.
  if (ping.parts === true && !siteMode) {
    $('parts').hidden = false;
    $('parts-hint').textContent = 'ヘッダーとフッターは、記事一覧とすべての記事に表示されます。公開すると、公開中の記事と記事一覧に反映されます。';
  }
  // Each language has its header and footer; another language's own is on its pages once published.
  if (siteLangs.length > 1) {
    const [main, other] = [LANG_WORDS[siteLangs[0]], LANG_WORDS[siteLangs[1]]];
    $('parts-hint').textContent = `ヘッダーとフッターは、その言語のすべてのページに表示されます。${other}のものを公開するまでは、${other}のページにも${main}のものが表示されます。公開すると、公開中のページに反映されます。`;
  }
  // The ways in that are an admin's alone are asked for only by one who may be one (posts-core.mjs
  // mayBeAdmin): a writer's or an editor's list asks for none of them (standalone.md §5).
  const admin = mayBeAdmin(ping.account);
  // The site's plugins (plugins.md §4, §5), when the operator made a place for them: the way in
  // only for one who is given their list, asked beside the lists (not waited for).
  if (admin && ping.plugins === true) showPluginsLink();
  // The site's design (design.md §7): the way in, for one who is given it (admins), as the plugins'.
  if (admin) showDesignLink();
  // The site's settings, theme and data types, on its own (site-settings.md §5): for admins, as the design's.
  if (admin && ping.account) showSiteLinks(ping.site === true);
  // Taking a WordPress export in (wp-import.md §7): for admins on its own, as the design's.
  if (admin && ping.account) showImportLink();
  // The editions' own screen (editions.md §8): the way in, for one who manages the site, as the design's.
  if (admin && edition !== null) showEditionsLink(edition.id);
  // The messages from the site's forms (forms.md §7): where forms send (on its own, with the site's address).
  if (ping.account && typeof ping.siteUrl === 'string') showInquiriesLink(ping.account);
  // The backups and cron (operations.md): the way in, and a line while cron is not running, for admins.
  if (admin) showOperations();
  if (typeof ping.siteUrl === 'string' && /^https?:\/\//.test(ping.siteUrl)) {
    $('view-site').href = ping.siteUrl;
    $('view-site').hidden = false;
  }
  $('new-date').value = today();
  // The uploaded files (media.md §4): the way in, and the window to choose one in the things' forms. A
  // module of its own, loaded so that a front which does not pass its files leaves this list as it was.
  const mediaUi = await import('./media-library.mjs').catch(() => null);
  $('media-link').hidden = mediaUi === null;
  // A site's data types, each with a list of its things (data.md §5).
  if (siteMode && Array.isArray(ping.types) && ping.types.length > 0) {
    // 「日時を指定して公開」 in a thing's form too (operations.md §2.3), where the server has schedules.
    entries = createEntries(ping.types, { call, said, rowButton, refresh, status, taken: () => taken, langs: siteLangs, media: mediaUi, schedules: scheduleInEntries() });
    $('trash-label').textContent = 'ゴミ箱';
    window.addEventListener('hashchange', route);
  }
  // Requests to publish (review.md §5): a module of its own, loaded so that a front which does not
  // pass its files leaves this list as it was.
  reviews = await import('./review.mjs').then((m) => m.reviewList({ call, refresh, status })).catch(() => null);
  // A site made from a starting set (patterns.md §3): a module of its own, loaded as the requests' are.
  if (siteMode) starter = await import('./starter.mjs').then((m) => m.starterPanel({ call, refresh, ping, taken: () => taken })).catch(() => null);
  // A blog's categories (taxonomy.md §6.2): a module of its own, loaded as the requests' are.
  if (ping.blog === true) termsCore = await import('./terms-core.mjs').catch(() => null);
  await refresh();
  // The lists were just read: only the form of one thing (#e=…) is left to open. route() would read
  // them again, and draw them a second time while one may already be typing in them.
  if (entryInAddress()) await route();
}

// The way in to the plugins: shown when their list is given, as it is to an admin alone (a front
// lets admins alone have it and WebGenEngine does not know who is one; on its own, .needs-admin
// hides it too). Asked without call(), so that a refusal or no answer leaves it hidden and says
// nothing: no line under the form and no offer to sign in.
async function showPluginsLink() {
  try {
    const res = await fetch('../api/plugins', { cache: 'no-store' });
    const data = await res.json().catch(() => null);
    if (data?.wge === 1 && data.ok === true) $('plugins-link').hidden = false;
  } catch {
    // No answer: it stays hidden.
  }
}

// The way in to the site's design: shown when it is given, as the plugins' (refused or no answer:
// hidden, and nothing said). Before signing in or behind a front that does not relay it, it stays hidden.
async function showDesignLink() {
  try {
    const res = await fetch('../api/design', { cache: 'no-store' });
    const data = await res.json().catch(() => null);
    if (data?.wge === 1 && data.ok === true) $('design-link').hidden = false;
  } catch {
    // No answer: it stays hidden.
  }
}

// The way in to taking a WordPress export in: shown when it is given (admins on their own; refused or
// no answer: hidden, and nothing said, as the design's). The old addresses sent on (redirects.md §5)
// are given to the same admins on their own, beside it (their list may be long: not asked for here).
async function showImportLink() {
  try {
    const res = await fetch('../api/import', { cache: 'no-store' });
    const data = await res.json().catch(() => null);
    if (data?.wge === 1 && data.ok === true) {
      $('import-link').hidden = false;
      $('redirects-link').hidden = false;
    }
  } catch {
    // No answer: it stays hidden.
  }
}

// The ways in to the site's settings, its theme and (a site of pages') data types, on its own: shown
// when its settings are given, as they are to admins alone (refused or no answer: hidden, and nothing
// said). Behind a front there is no account in ping, and these are not asked for.
async function showSiteLinks(site) {
  try {
    const res = await fetch('../api/settings', { cache: 'no-store' });
    const data = await res.json().catch(() => null);
    if (data?.wge !== 1 || data.ok !== true) return;
    $('settings-link').hidden = false;
    $('theme-link').hidden = false;
    $('types-link').hidden = !site;
    // The site's source as a zip (site-export.md §7): the site on its own, for admins, as its settings.
    $('source-link').hidden = false;
  } catch {
    // No answer: they stay hidden.
  }
}

// The way in to the editions' own screen: shown when a way of the server's own that a front gives only
// to those who manage the site answers (an edition's settings), as the design's (refused or no answer:
// hidden, and nothing said). Those ways are at the server's root, not under /e/<id>/ (editions-core.mjs),
// loaded here only when asked, so that a front which does not pass that file leaves this list as it was.
async function showEditionsLink(id) {
  try {
    const { serverRoot } = await import('./editions-core.mjs');
    const root = serverRoot(location.pathname);
    if (root === null) return;
    const res = await fetch(`${root}api/editions/${id}/settings`, { cache: 'no-store' });
    const data = await res.json().catch(() => null);
    if (data?.wge === 1 && data.ok === true) $('editions-link').hidden = false;
  } catch {
    // No answer: it stays hidden.
  }
}

// The way in to the messages from the site's forms, with how many are unread, for those who may
// read them (editors and admins; .needs-publish hides it from writers too). The count is asked
// without call(), so that no answer leaves the link as it is and says nothing.
async function showInquiriesLink(account) {
  const link = $('inquiries-link');
  link.hidden = false;
  if (!Array.isArray(account.can) || !account.can.includes('publish')) return;
  try {
    const data = await (await fetch('../api/inquiries/count', { cache: 'no-store' })).json();
    if (data?.wge === 1 && data.ok === true && data.unread > 0) link.textContent = `お問い合わせ（未読 ${data.unread}）`;
  } catch {
    // No answer: the link without the count.
  }
}

// The thing whose form the address asks for (#e=<id>), or null.
function entryInAddress() {
  return /^#e=([a-z0-9-]{1,64})$/.exec(location.hash)?.[1] ?? null;
}

// #e=<id> is the form of one thing; anything else is the lists.
async function route() {
  if (!entries) return;
  const id = entryInAddress();
  if (id) {
    await entries.open(id);
    return;
  }
  await entries.close();
  await refresh();
}

$('entry-back').addEventListener('click', (event) => {
  event.preventDefault();
  // The list is the page without a hash; replaced, so "back" in the browser returns to the form.
  history.pushState(null, '', location.pathname + location.search);
  route();
});

// A new site page: its id comes from its path; another page with the same id is never opened.
async function createPage(title) {
  // What is wrong is said under the address, where it is typed (checkAddress).
  const path = checkAddress(true);
  if (!path) {
    status('');
    $('new-path').focus();
    return;
  }
  let id = pageIdFor(path, taken);
  let res = await call(`/pages/${id}/load`, { initialSource: postTemplate(title), meta: { title, path } });
  // Someone else made a page with this id a moment ago: take the next one.
  if (!res.ok && res.reason === 'exists') {
    await refresh();
    id = pageIdFor(path, taken);
    res = await call(`/pages/${id}/load`, { initialSource: postTemplate(title), meta: { title, path } });
  }
  if (!res.ok) {
    const why = {
      'path-taken': `アドレス「${addressShown(path, siteUrl)}」は、ほかのページ（ゴミ箱のページを含む）が使っています。別の名前にしてください。`,
      'invalid-path': 'このアドレスは使えません。英小文字・数字・ハイフンで入力してください。',
    }[res.reason];
    if (why) {
      status('');
      $('new-path-hint').textContent = why;
      $('new-path-hint').classList.add('problem');
      $('new-path').setAttribute('aria-invalid', 'true');
      $('new-path').focus();
      return;
    }
    status(said(res, 'ページを作成できませんでした。もう一度押してください。'), 'error');
    return;
  }
  location.href = `index.html#p=${id}`;
}

$('new-post').addEventListener('submit', async (event) => {
  event.preventDefault();
  const title = cleanTitle($('new-title').value);
  if (!title) {
    status('タイトルは 1 行、120 文字以内にしてください。', 'error');
    return;
  }
  $('create').disabled = true;
  try {
    if (siteMode && (!withBlog || kindChosen() === 'page')) {
      await createPage(title);
      return;
    }
    const date = $('new-date').value;
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
      status('日付を入力してください。', 'error');
      return;
    }
    const id = newPostId(date);
    const res = await call(`/pages/${id}/load`, { initialSource: postTemplate(title, !postsLayoutOn), meta: { title, date } });
    if (!res.ok) {
      status(said(res, '記事を作成できませんでした。もう一度押してください。'), 'error');
      return;
    }
    location.href = `index.html#p=${id}`;
  } finally {
    $('create').disabled = false;
  }
});

// Until here the form is not ready (what it makes and the ids in use are not known yet), and its
// button stays as posts.html has it: not usable, by Enter either. Without the server it stays so.
if (ping.ok !== false) $('create').disabled = false;
