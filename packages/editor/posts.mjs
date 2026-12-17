// The list of pages on the server: blog posts (docs/design/blog.md) or a site's pages with its
// header and footer (docs/design/site.md). Open one in the editor, start a new one, delete a draft
// and restore it. Needs the save API (packages/server); the editor opens a page with
// index.html#p=<id>.

import { addressShown, cleanTitle, dateLabel, foldersOf, FOOTER, HEADER, LANG_NAMES, LANG_WORDS, madeOr, mayBeAdmin, nameWidth, newPostId, NOT_FOUND, NOT_FOUND_PATH, pageIdFor, pairPages, partLang, postsInLayout, postTemplate, readAddress, shownLater, siteZone, today, translationPath } from './posts-core.mjs';
import { createEntries } from './entries.mjs';
import { editionGone, enrollNeeded, firstCall, goToEnroll, goToLogin, loginNeeded, offerSignIn, showAccount, signedOut } from './session.mjs';
import { markScheduled, scheduleInEntries, showOperations } from './operations-ui.mjs';
import { editionHeaders, editionLine, editionOf, editionPageOf, pinnedHref, rememberEdition, siteItself, standaloneOf } from './edition-core.mjs';
import { siteWaysOf } from './nav-core.mjs';
import { applyWords, words, wordsLang } from './words.mjs';

// The page's own words in the person's language (docs/design/admin-english.md §8).
applyWords();

const $ = (id) => document.getElementById(id);

// The ways in to the other screens are the navigation's on the left (admin-nav.mjs, editor-ux.md §4.1.1).
// The screen's language goes with every request, for the server's words (admin-english.md §4.3).
const langHeader = { 'x-wge-lang': wordsLang() };
const headers = { 'content-type': 'application/json', 'x-wge-request': '1', ...langHeader };

// The words that differ between a blog and a site of pages: their keys in the tables (words.mjs).
const WORDS = {
  blog: { list: 'posts.list.blog', empty: 'posts.empty.blog', unread: 'posts.unread.blog', published: 'posts.published.blog', deleted: 'posts.deleted.blog', notLive: 'posts.not-live.blog', notDeleted: 'posts.not-deleted.blog' },
  site: { list: 'posts.list.site', empty: 'posts.empty.site', unread: 'posts.unread.site', published: 'posts.published.site', deleted: 'posts.deleted.site', notLive: 'posts.not-live.site', notDeleted: 'posts.not-deleted.site' },
};
// The site's pages as listed ({id, title, path}): a new page's address is checked against them as it
// is typed, and their folders are offered to put it in.
let sitePagesNow = [];
// Where the site (or the edition opened) is seen, from ping; null when the server does not say.
let siteUrl = null;
// The site's time zone, from ping (site-settings.md §12): "today", a new post's date, is its.
let zone = 'Asia/Tokyo';
let kindWords = WORDS.blog;
let siteMode = false;
// A site with a blog (site.md §9): the blog's posts and the site's pages, each in a list of its own.
let withBlog = false;
// Ids in use (pages, deleted pages and the parts), so a new page never takes another's.
let taken = new Set([HEADER, FOOTER]);
// The site's data types (data.md §5): their lists here and the form of one thing (#e=<id>).
let entries = null;
// Requests to publish (review.md §5): what waits for an editor, and a mark on each page's row.
let reviews = null;
// Who has a page open (editor-ux.md §6.1): a mark on its row, read again every minute.
let presence = null;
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
    const res = await fetch(`../api${path}`, body === undefined ? { cache: 'no-store', headers: langHeader } : { method: 'POST', cache: 'no-store', headers: { ...headers, ...editionHeaders(`../api${path}`) }, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    // The edition is not at this address any more (session.mjs editionGone): said above the page.
    editionGone(data);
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
  // Published, with a draft saved since that the site does not show (editor-ux.md §3.20).
  const changed = page.published && page.unpublishedChanges === true;
  if (!siteMode || page.kind === 'post') return [dateLabel(page.date), words(changed ? 'posts.state.changed' : page.published ? 'posts.state.published' : 'posts.state.draft')].filter(Boolean).join(words('posts.state.separator'));
  if (!page.published) return words('posts.state.draft');
  if (page.livePath && page.livePath !== page.path) return words('posts.state.moving', { path: addressShown(page.livePath) });
  return words(changed ? 'posts.state.changed' : 'posts.state.published');
}

function render(pages, list = $('post-list'), empty = words(kindWords.empty)) {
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
    for (const page of orphans) list.append(pageRow(page, words('posts.orphan', { lang: LANG_WORDS[page.lang] ?? page.lang })));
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
  meta.textContent = [pageState(page), note].filter(Boolean).join(words('posts.state.separator'));
  side.append(meta);
  // A post's categories, when it has any (taxonomy.md §6.2).
  const cats = termsNow && termsCore ? termsCore.categoryNames(page, termsNow.categories) : [];
  if (cats.length > 0) {
    const line = document.createElement('span');
    line.className = 'post-meta post-cats';
    line.textContent = words('posts.categories', { names: cats.join(words('common.list.separator')) });
    side.append(line);
  }
  // A translation behind its original, said in words and not by colour alone (i18n.md §2).
  if (page.stale === true) {
    const mark = document.createElement('span');
    mark.className = 'post-stale';
    mark.textContent = words('posts.stale');
    side.append(mark);
  }
  // A published page is made a draft first (非公開に戻す), so deleting never changes the site.
  // A site's first page stays (the editor opens it by default).
  if (!page.published && !(siteMode && page.id === 'top')) side.append(rowButton(words('posts.row.delete'), words('posts.row.delete-label', { title: page.title }), 'danger needs-publish', () => remove(page)));
  // A published page can be taken off the site here; its draft stays. A site's first page stays up.
  if (page.published && !(siteMode && page.id === 'top')) side.append(rowButton(words('posts.row.unpublish'), words('posts.row.unpublish-label', { title: page.title }), 'needs-publish', () => unpublish(page)));
  return side;
}

// Under a page in the main language, a small row for each other language: its translation (opened
// by the language's name), or a button that makes one.
function translationList(page, translations) {
  const ul = document.createElement('ul');
  ul.className = 'post-langs';
  ul.setAttribute('aria-label', words('posts.langs.label', { title: page.title }));
  for (const lang of siteLangs.slice(1)) {
    const name = LANG_NAMES[lang] ?? lang;
    const t = translations[lang];
    const li = document.createElement('li');
    if (t) {
      const a = document.createElement('a');
      a.href = `index.html#p=${t.id}`;
      a.lang = lang;
      a.textContent = name;
      a.setAttribute('aria-label', words('posts.langs.link', { lang: name, title: t.title }));
      li.append(a, rowSide(t));
      if (t.published) li.classList.add('live');
    } else {
      const make = rowButton(words('posts.langs.make', { lang: LANG_WORDS[lang] ?? name }), words('posts.langs.make-label', { title: page.title, lang: LANG_WORDS[lang] ?? name }), '', () => makeTranslation(page, lang));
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
    status(words('posts.translate.too-deep', { title: page.title, path: addressShown(page.path), folder: lang }), 'error');
    return;
  }
  const source = await contentOf(page);
  if (source === null) {
    await refresh();
    status(words('posts.translate.unread', { title: page.title }), 'error');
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
      exists: words('posts.translate.exists', { title: page.title, lang: name }),
      'path-taken': words('posts.translate.path-taken', { path: addressShown(path) }),
      invalid: words('posts.translate.invalid', { title: page.title, lang: name }),
    }[res.reason];
    status(why ?? said(res, words('posts.translate.failed', { lang: name })), 'error');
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
  head.textContent = partsCore.partProblemsHead(problems);
  const list = document.createElement('ul');
  for (const p of problems.slice(0, PROBLEMS_SHOWN)) {
    const li = document.createElement('li');
    const a = document.createElement('a');
    a.href = `index.html#p=${p.id}`;
    a.textContent = p.title || p.id;
    li.append(a, words('posts.problems.after', { problem: partsCore.partProblemWords(p, labelOf, slotLabel) }));
    list.append(li);
  }
  if (problems.length > PROBLEMS_SHOWN) {
    const li = document.createElement('li');
    li.textContent = words('posts.problems.more', { count: problems.length - PROBLEMS_SHOWN });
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
    li.textContent = words('posts.parts.made-empty');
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
      side.append(rowButton(words('posts.part.publish'), words('posts.part.publish-label', { label: part.label }), 'needs-publish', () => publishPart(part)));
      side.append(rowButton(words('posts.row.delete'), words('posts.part.delete-label', { label: part.label }), 'danger needs-publish', () => removePart(part)));
    } else {
      side.append(rowButton(words('posts.row.unpublish'), words('posts.part.unpublish-label', { label: part.label }), 'needs-publish', () => unpublishPart(part)));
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
  exportShown ??= fetch('../api/plugin-files', { cache: 'no-store', headers: langHeader }).then((r) => r.json()).then((d) => d?.wge === 1 && d.ok === true).catch(() => false);
  button.hidden = !(await exportShown);
}
$('export-plugin').addEventListener('click', async (e) => {
  const opener = e.currentTarget;
  const ui = await import('./plugin-export.mjs').catch(() => null);
  if (ui === null) {
    status(words('posts.export.unread'), 'error');
    return;
  }
  ui.openExportDialog({ opener, status });
});

async function publishPart(part) {
  const opened = await call(`/pages/${part.id}/load`, { initialSource: '' });
  const res = opened.ok ? await call(`/pages/${part.id}/publish`, { revision: opened.draft.revision }) : opened;
  await refresh();
  if (res.ok) status(words('posts.part.published', { label: part.label }));
  else status(said(res, words('posts.part.publish-failed')), 'error');
}

// A part pages on the site use is not taken off it (409 part-in-use): the pages are named.
async function unpublishPart(part) {
  if (!window.confirm(words('posts.part.unpublish-ask', { label: part.label }))) return;
  const versions = await call(`/pages/${part.id}/versions`);
  const live = versions.ok ? versions.versions.find((v) => v.live) : undefined;
  const res = live ? await call(`/pages/${part.id}/undo-publish`, { versionId: live.id, unpublish: true }) : versions;
  await refresh();
  if (res.ok && live) status(words('posts.part.unpublished', { label: part.label }));
  else if (res.reason === 'part-in-use') status(partsCore.inUseWords(part.label, res.pages, 'unpublish'), 'error');
  else status(res.ok ? words('posts.part.not-live') : said(res, words('posts.unpublish.failed')), res.ok ? '' : 'error');
}

// Deleting can be undone (the bin), so it asks nothing first; a part in use is not deleted.
async function removePart(part) {
  const res = await call(`/pages/${part.id}/delete`, {});
  await refresh();
  if (res.ok) status(words('posts.part.deleted', { label: part.label }), '', { label: words('posts.undo'), run: () => restore({ id: part.id, title: part.label }) });
  else if (res.reason === 'part-in-use') status(partsCore.inUseWords(part.label, res.pages, 'delete'), 'error');
  else status(res.reason === 'published' ? words('posts.part.delete-published') : said(res, words('posts.delete.failed')), 'error');
}

// The header and footer, each opened in the editor like a page.
function renderParts(parts) {
  const list = $('part-list');
  list.replaceChildren();
  const names = { [HEADER]: words('posts.parts.header'), [FOOTER]: words('posts.parts.footer') };
  // The same in a sentence (lower case in English).
  const nouns = { [HEADER]: words('posts.parts.noun.header'), [FOOTER]: words('posts.parts.noun.footer') };
  for (const part of parts) {
    const li = document.createElement('li');
    const a = document.createElement('a');
    a.href = `index.html#p=${part.id}`;
    // With languages, each part says whose it is; another language's stands in for nothing until it
    // is published, and the main one's is on its pages meanwhile (i18n.md §5).
    const own = siteLangs.length > 1 ? partLang(part.id) : null;
    const base = own ? part.id.slice(0, -own.length - 1) : part.id;
    a.textContent = siteLangs.length > 1 ? words('posts.parts.in-lang', { part: names[base] ?? part.id, lang: LANG_WORDS[own ?? siteLangs[0]] ?? own }) : names[part.id] ?? part.id;
    const meta = document.createElement('span');
    meta.className = 'post-meta';
    const main = words('posts.parts.main', { lang: LANG_WORDS[siteLangs[0]] ?? '', part: nouns[base] ?? '' });
    const pages = words('posts.parts.pages', { lang: LANG_WORDS[own] ?? own });
    meta.textContent = own
      ? !part.loaded ? words('posts.parts.lang-none', { main, pages }) : part.published ? words('posts.state.published') : words('posts.parts.lang-draft', { main, pages })
      : !part.loaded ? words('posts.open-creates') : part.published ? words('posts.state.published') : words('posts.parts.draft');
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
    title.textContent = words('posts.not-found.title');
    meta.textContent = words('posts.not-found.taken', { title: other.title });
    li.append(title, side);
  } else {
    const a = document.createElement('a');
    a.href = `index.html#p=${NOT_FOUND}`;
    a.textContent = page?.title ?? words('posts.not-found.title');
    meta.textContent = !page ? words('posts.open-creates') : page.published ? words('posts.state.published') : words('posts.not-found.draft');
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
    title.textContent = page.title || words('posts.no-title');
    const side = document.createElement('span');
    side.className = 'post-side';
    const meta = document.createElement('span');
    meta.className = 'post-meta';
    meta.textContent = words('posts.trash.deleted-on', { date: dateLabel(today(new Date(page.deletedAt), zone)) });
    side.append(meta, rowButton(words('posts.trash.restore'), words('posts.trash.restore-label', { title: page.title || words('posts.no-title') }), 'needs-publish', () => restore(page)));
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
    const data = await (await fetch('../api/terms', { cache: 'no-store', headers: langHeader })).json();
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
  $('filter-count').textContent = choice === '' ? '' : words('posts.filter.count', { count: shown.length });
  if (shown.length > 0 || postsNow.length === 0) {
    render(shown);
    return;
  }
  const list = $('post-list');
  const li = document.createElement('li');
  li.className = 'empty';
  li.append(words(choice === 'none' ? 'posts.filter.none-uncategorized' : 'posts.filter.none'), ' ', rowButton(words('posts.filter.clear'), words('posts.filter.clear-label'), '', async () => {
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
    if (withBlog) render(listed.sitePages ?? [], $('page-list'), words(WORDS.site.empty));
    if (Array.isArray(listed.parts)) renderParts(listed.parts);
    await partsCoreRead;
    renderUserParts(listed);
    renderPartProblems(listed);
    await layoutCoreRead;
    renderLayouts(listed);
    if (entries && Array.isArray(listed.entries)) entries.renderLists(listed.entries);
  } else {
    status(said(listed, words(kindWords.unread)), 'error');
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
  if (listed.ok) await presence?.();
  if (listed.ok) starter?.update(listed);
  return listed.ok;
}

// Deleting can be undone, so it asks nothing first: the line under the form offers 元に戻す.
async function remove(page) {
  const res = await call(`/pages/${page.id}/delete`, {});
  if (res.ok) {
    await refresh();
    status(words('posts.delete.done', { title: page.title }), '', { label: words('posts.undo'), run: () => restore(page) });
    return;
  }
  const why = {
    published: words(kindWords.published),
    deleted: words(kindWords.deleted),
  }[res.reason];
  await refresh();
  status(why ?? said(res, words('posts.delete.failed')), 'error');
}

// The page leaves the public site at once, so it asks first. The draft stays; publishing it again
// in the editor brings it back.
async function unpublish(page) {
  const kind = page.kind === 'page' || (siteMode && !withBlog) ? WORDS.site : WORDS.blog;
  if (!window.confirm(words('posts.unpublish.ask', { title: page.title }))) return;
  const versions = await call(`/pages/${page.id}/versions`);
  const live = versions.ok ? versions.versions.find((v) => v.live) : undefined;
  if (!versions.ok || live === undefined) {
    await refresh();
    status(versions.ok ? words(kind.notLive) : said(versions, words('posts.unpublish.failed')), versions.ok ? '' : 'error');
    return;
  }
  const res = await call(`/pages/${page.id}/undo-publish`, { versionId: live.id, unpublish: true });
  await refresh();
  // The site may show it only some minutes later (a cache in front, requirements §3.3).
  if (res.ok) status(shownLater(words('posts.unpublish.done', { title: page.title })));
  else status(res.reason === 'not-live' ? words('posts.unpublish.republished') : said(res, words('posts.unpublish.failed')), 'error');
}

async function restore(page) {
  const res = await call(`/pages/${page.id}/restore`, {});
  await refresh();
  if (res.ok) status(words('posts.restore.done', { title: page.title }));
  else status(res.reason === 'not-deleted' ? words(kindWords.notDeleted) : said(res, words('posts.restore.failed')), 'error');
}

// A site of pages: the form takes a path instead of a date, and the header and footer are listed.
function useSiteWords(siteName) {
  siteMode = true;
  kindWords = WORDS.site;
  $('site-name').textContent = siteName;
  document.title = [siteName, words(kindWords.list)].join(' – ');
  $('new-heading').textContent = words('posts.new.page');
  $('create').textContent = words('posts.create');
  $('new-date-field').hidden = true;
  $('new-date').disabled = true;
  showAddress(true);
  $('list-title').textContent = words('posts.list-title.pages');
  $('list-hint').textContent = words('posts.hint.pages');
  $('parts').hidden = false;
  $('trash-label').textContent = words('posts.trash');
}

// A site with a blog: the form makes a post or a page, the blog's posts are listed first (written
// most often), then the site's pages and the parts.
function useSiteWithBlog(siteName) {
  siteMode = true;
  withBlog = true;
  $('site-name').textContent = siteName;
  document.title = [siteName, words('posts.list.both')].join(' – ');
  $('new-kind').hidden = false;
  $('list-title').textContent = words('posts.list-title.blog');
  $('site-pages').hidden = false;
  $('parts').hidden = false;
  $('trash-label').textContent = words('posts.trash');
  for (const radio of document.querySelectorAll('input[name="kind"]')) radio.addEventListener('change', showKind);
  showKind();
}

const kindChosen = () => document.querySelector('input[name="kind"]:checked')?.value ?? 'post';

// The fields of what is made: a post's date, or a page's path.
function showKind() {
  const page = kindChosen() === 'page';
  kindWords = page ? WORDS.site : WORDS.blog;
  $('new-heading').textContent = words(page ? 'posts.new.page' : 'posts.new.post');
  $('create').textContent = words('posts.create');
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
    if (submitting) problem = words('posts.address.enter');
  } else {
    // Its address is the page for addresses not found's, made or not (site.md §11).
    const pages = notFoundOn ? [...sitePagesNow, { id: NOT_FOUND, title: notFoundNow?.title ?? words('posts.not-found.heading'), path: NOT_FOUND_PATH }] : sitePagesNow;
    ({ path, problem } = readAddress(folder, name, pages));
  }
  line.classList.toggle('problem', problem !== null);
  $('new-path').setAttribute('aria-invalid', String(problem !== null));
  if (problem !== null) line.textContent = problem;
  else if (path !== null) line.textContent = words('posts.address.at', { address: addressShown(path, siteUrl) });
  else line.textContent = words('posts.address.hint');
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

const ping = await firstCall();
// What tells the edition this page is for apart, kept from its first ping (edition-core.mjs).
rememberEdition(ping);
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === false) {
  status(said(ping, words('posts.no-server')), 'error');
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
    $('edition-bar').textContent = editionLine(edition, standaloneOf(ping));
    $('edition-bar').hidden = false;
  }
  showAccount(ping.account);
  // Where a new page will be seen is said under its address as it is typed.
  if (typeof ping.siteUrl === 'string' && /^https?:\/\//.test(ping.siteUrl)) siteUrl = ping.siteUrl;
  zone = siteZone(ping);
  // A site's languages (i18n.md §8): nothing of them shows without.
  if (ping.site === true && Array.isArray(ping.langs) && ping.langs.length > 1 && ping.langs.every((l) => typeof l === 'string')) siteLangs = ping.langs;
  if (ping.site === true && ping.blog === true && typeof ping.siteName === 'string') {
    useSiteWithBlog(ping.siteName);
  } else if (ping.site === true && typeof ping.siteName === 'string') {
    useSiteWords(ping.siteName);
  } else if (typeof ping.blogTitle === 'string') {
    $('site-name').textContent = ping.blogTitle;
    document.title = [ping.blogTitle, words('posts.list.blog')].join(' – ');
  }
  // The page for addresses not found (site.md §11): a site with its address, not an edition's, whose
  // folders a switch moves; on a server on its own the live one's is the root's (standalone-editions.md
  // §0.2), its ping naming it under its own address too (edition-core.mjs siteItself).
  notFoundOn = siteMode && siteUrl !== null && siteItself(edition, ping);
  $('not-found').hidden = !notFoundOn;
  // A blog has a header and footer too (blog.md §8): in its contents page and every post.
  if (ping.parts === true && !siteMode) {
    $('parts').hidden = false;
    $('parts-hint').textContent = words('posts.parts.hint-blog');
  }
  // Each language has its header and footer; another language's own is on its pages once published.
  if (siteLangs.length > 1) {
    const [main, other] = [LANG_WORDS[siteLangs[0]], LANG_WORDS[siteLangs[1]]];
    $('parts-hint').textContent = words('posts.parts.hint-langs', { main, other });
  }
  // The ways in to the admins' screens (the plugins, the design, the settings, the import, the editions,
  // the forms' messages) are the navigation's (admin-nav.mjs), asked only by one who may be an admin
  // (posts-core.mjs mayBeAdmin): a writer's or an editor's list asks for none of them (standalone.md §5).
  const admin = mayBeAdmin(ping.account);
  // The backups and cron (operations.md): a line while cron is not running, for admins (the site's:
  // read at the root from the live edition's list, not in a preparing or a past one's).
  if (admin) showOperations(ping);
  // The drafts not yet on the site, published together (editor-ux.md §3.17): a module of its own, loaded once pressed.
  if (siteMode) {
    const together = $('publish-together');
    together.hidden = false;
    together.addEventListener('click', async () => {
      const ui = await import('./publish-batch.mjs').catch(() => null);
      if (ui === null) {
        status(words('posts.batch.unread'), 'error');
        return;
      }
      ui.openBatch({ call, said, refresh, langNames: LANG_WORDS });
    });
  }
  // Last year still written in the pages (editor-ux.md §3.18): a module of its own, loaded once pressed.
  if (siteMode) {
    const years = $('find-years');
    years.hidden = false;
    years.addEventListener('click', async () => {
      const ui = await import('./year-check.mjs').catch(() => null);
      if (ui === null) {
        status(words('posts.years.unread'), 'error');
        return;
      }
      ui.openYears({ call, said, langNames: LANG_WORDS, edition, today: today(new Date(), zone) });
    });
  }
  if (typeof ping.siteUrl === 'string' && /^https?:\/\//.test(ping.siteUrl)) {
    $('view-site').href = ping.siteUrl;
    $('view-site').hidden = false;
  }
  $('new-date').value = today(new Date(), zone);
  // The uploaded files (media.md §4): the window to choose one in the things' forms (the way in is the
  // navigation's). A module of its own, loaded so that a front which does not pass its files leaves this list as it was.
  const mediaUi = await import('./media-library.mjs').catch(() => null);
  // Requests to publish (review.md §5): a module of its own, loaded so that a front which does not
  // pass its files leaves this list (and a thing's form) as it was.
  const reviewUi = await import('./review.mjs').catch(() => null);
  // A site's data types, each with a list of its things (data.md §5).
  if (siteMode && Array.isArray(ping.types) && ping.types.length > 0) {
    // 「日時を指定して公開」 in a thing's form too (operations.md §2.3), where the server has schedules,
    // and a writer's 「公開を依頼」 (review.md §5).
    entries = createEntries(ping.types, { call, said, rowButton, refresh, status, taken: () => taken, langs: siteLangs, media: mediaUi, schedules: scheduleInEntries(), reviews: madeOr(() => reviewUi?.entryReview({ call })) });
    $('trash-label').textContent = words('posts.trash');
    window.addEventListener('hashchange', route);
  }
  // The requests waiting, a thing's named with its type and opened in its form.
  reviews = madeOr(() => reviewUi?.reviewList({ call, refresh, status, types: entries ? ping.types : [] }));
  // Who has a page open (editor-ux.md §6.1): a module of its own, loaded as the requests' are. The
  // site's: the root's from the live edition's list, none in a preparing or a past one's (nav-core.mjs siteWaysOf).
  const presenceWays = siteWaysOf(ping, editionPageOf(location.pathname));
  presence = presenceWays === null ? null : await import('./presence.mjs').then((m) => m.listPresence(presenceWays.api)).catch(() => null);
  // A site made from a starting set (patterns.md §3): a module of its own, loaded as the requests' are.
  if (siteMode) starter = await import('./starter.mjs').then((m) => m.starterPanel({ call, refresh, ping, taken: () => taken })).catch(() => null);
  // A blog's categories (taxonomy.md §6.2): a module of its own, loaded as the requests' are.
  if (ping.blog === true) termsCore = await import('./terms-core.mjs').catch(() => null);
  await refresh();
  // The lists were just read: only the form of one thing (#e=…) is left to open. route() would read
  // them again, and draw them a second time while one may already be typing in them.
  if (entryInAddress()) await route();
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
      'path-taken': words('posts.create.path-taken', { address: addressShown(path, siteUrl) }),
      'invalid-path': words('posts.create.invalid-path'),
    }[res.reason];
    if (why) {
      status('');
      $('new-path-hint').textContent = why;
      $('new-path-hint').classList.add('problem');
      $('new-path').setAttribute('aria-invalid', 'true');
      $('new-path').focus();
      return;
    }
    status(said(res, words('posts.create.page-failed')), 'error');
    return;
  }
  location.href = `index.html#p=${id}`;
}

$('new-post').addEventListener('submit', async (event) => {
  event.preventDefault();
  const title = cleanTitle($('new-title').value);
  if (!title) {
    status(words('posts.create.title'), 'error');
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
      status(words('posts.create.date'), 'error');
      return;
    }
    const id = newPostId(date);
    const res = await call(`/pages/${id}/load`, { initialSource: postTemplate(title, !postsLayoutOn), meta: { title, date } });
    if (!res.ok) {
      status(said(res, words('posts.create.post-failed')), 'error');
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
// From the home's 「記事を作成」「ページを作成」 (home.html, editor-ux.md §4.1.1): the form, at its title
// (#new-page: a page chosen, for a site with its blog). The mark goes, so that reading again does not.
if (ping.ok !== false && (location.hash === '#new' || location.hash === '#new-page')) {
  if (location.hash === '#new-page' && withBlog) {
    document.querySelector('input[name="kind"][value="page"]').checked = true;
    showKind();
  }
  history.replaceState(null, '', location.pathname + location.search);
  $('new-title').focus();
}
