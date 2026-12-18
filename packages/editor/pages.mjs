// Dedicated screen for a site's fixed pages (docs/design/admin-ia-redesign.md): search, state
// filter, create dialog with address check, batch publish, starter templates, 404 page, and trash.

import { addressShown, cleanTitle, foldersOf, FOOTER, HEADER, LANG_NAMES, LANG_WORDS, madeOr, mayBeAdmin, nameWidth, NOT_FOUND, NOT_FOUND_PATH, pageIdFor, pairPages, postTemplate, readAddress, shownLater, siteZone, translationPath } from './posts-core.mjs';
import { editionOf, editionPageOf, siteItself } from './edition-core.mjs';
import { siteWaysOf } from './nav-core.mjs';
import { markScheduled, showOperations } from './operations-ui.mjs';
import { applyWords, words } from './words.mjs';
import { bootScreen, closeModal, createCaller, filterItems, openModal, pageState, renderTrash, rowButton, said, showStatus } from './list-shared.mjs';

applyWords();

const $ = (id) => document.getElementById(id);
const STATE_KEY = 'wge-pages-state';

let sitePagesNow = [];
let siteUrl = null;
let zone = 'Asia/Tokyo';
let siteLangs = [];
let taken = new Set([HEADER, FOOTER]);
let notFoundOn = false;
let notFoundNow = null;
let reviews = null;
let presence = null;
let starter = null;

const langParts = () => siteLangs.slice(1).flatMap((lang) => [`${HEADER}-${lang}`, `${FOOTER}-${lang}`]);
const status = (text, kind = '', action = null) => showStatus($('status'), text, kind, action);
const call = createCaller(() => refresh());

function rowSide(page, note = '') {
  const side = document.createElement('span');
  side.className = 'post-side';
  const path = document.createElement('code');
  path.className = 'post-path';
  path.textContent = typeof page.path === 'string' ? addressShown(page.path) : '';
  side.append(path);
  const meta = document.createElement('span');
  meta.className = 'post-meta';
  meta.textContent = [pageState(page, true), note].filter(Boolean).join(words('posts.state.separator'));
  side.append(meta);
  if (page.stale === true) {
    const mark = document.createElement('span');
    mark.className = 'post-stale';
    mark.textContent = words('posts.stale');
    side.append(mark);
  }
  if (!page.published && page.id !== 'top') side.append(rowButton(words('posts.row.delete'), words('posts.row.delete-label', { title: page.title }), 'danger needs-publish', () => remove(page)));
  if (page.published && page.id !== 'top') side.append(rowButton(words('posts.row.unpublish'), words('posts.row.unpublish-label', { title: page.title }), 'needs-publish', () => unpublish(page)));
  return side;
}

function pageRow(page, note = '') {
  const li = document.createElement('li');
  const a = document.createElement('a');
  a.href = `index.html#p=${page.id}`;
  a.textContent = page.title;
  li.append(a, rowSide(page, note));
  if (page.published) li.classList.add('live');
  return li;
}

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

function renderPages() {
  const list = $('page-list');
  const query = $('search-input').value;
  const state = $('state-filter').value;
  const filtered = query.trim() !== '' || state !== 'all';
  const shown = filterItems(sitePagesNow, { query, state, fields: (p) => [p.title, p.path] });
  $('filter-count').textContent = sitePagesNow.length > 0 ? words('posts.filter.count', { count: shown.length }) : '';
  list.replaceChildren();
  if (shown.length === 0) {
    const li = document.createElement('li');
    li.className = 'empty';
    if (sitePagesNow.length === 0) {
      li.textContent = words('posts.empty.site');
    } else if (filtered) {
      li.append(words('posts.filter.none-match'), ' ', rowButton(words('posts.filter.clear'), words('posts.filter.clear-label'), '', async () => {
        $('search-input').value = '';
        $('state-filter').value = 'all';
        sessionStorage.removeItem(STATE_KEY);
        renderPages();
        $('search-input').focus();
      }));
    }
    list.append(li);
    return;
  }
  if (siteLangs.length > 1 && shown.some((p) => typeof p.lang === 'string') && !filtered) {
    const { rows, orphans } = pairPages(shown);
    for (const { page, translations } of rows) {
      const li = pageRow(page);
      li.append(translationList(page, translations));
      list.append(li);
    }
    for (const page of orphans) list.append(pageRow(page, words('posts.orphan', { lang: LANG_WORDS[page.lang] ?? page.lang })));
    return;
  }
  for (const page of shown) list.append(pageRow(page));
}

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

function fillFolders() {
  const select = $('new-folder');
  const folders = foldersOf(sitePagesNow.map((p) => p.path));
  const chosen = select.value;
  select.replaceChildren(new Option('/', ''), ...folders.map((f) => new Option(`/${f}`, f)));
  select.value = folders.includes(chosen) ? chosen : '';
  select.hidden = folders.length === 0;
  select.disabled = select.hidden;
  $('new-root').hidden = !select.hidden;
  $('new-root').textContent = '/';
}

function checkAddress(submitting = false) {
  const folder = $('new-folder').value;
  const name = $('new-path').value;
  const line = $('new-path-hint');
  $('new-path').required = folder === '';
  const typed = name.trim();
  $('new-path').style.width = `${nameWidth(name, $('new-path').placeholder)}ch`;
  $('new-ext').hidden = (typed === '' && folder !== '') || /(?:\/|\.html)$/i.test(typed);
  let problem = null;
  let path = null;
  if (typed === '' && folder === '') {
    if (submitting) problem = words('posts.address.enter');
  } else {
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
$('new-folder').addEventListener('change', () => checkAddress());
$('search-input').addEventListener('input', renderPages);
$('state-filter').addEventListener('change', () => {
  sessionStorage.setItem(STATE_KEY, $('state-filter').value);
  renderPages();
});

async function refresh() {
  const [listed, deleted] = await Promise.all([call('/pages'), call('/deleted-pages')]);
  const allDeleted = [...(deleted.pages ?? []), ...(deleted.sitePages ?? []), ...(deleted.entries ?? [])];
  taken = new Set([HEADER, FOOTER, NOT_FOUND, ...langParts(), ...(listed.userParts ?? []).map((p) => p.id), ...(listed.pages ?? []).map((p) => p.id), ...(listed.sitePages ?? []).map((p) => p.id), ...(listed.entries ?? []).map((p) => p.id), ...allDeleted.map((p) => p.id)]);
  if (listed.ok) {
    sitePagesNow = [...(listed.pages ?? []), ...(listed.sitePages ?? [])].filter((p) => typeof p?.path === 'string');
    notFoundNow = listed.notFound && typeof listed.notFound === 'object' ? listed.notFound : null;
    renderPages();
    if (notFoundOn) renderNotFound(notFoundNow);
    fillFolders();
    checkAddress();
  } else {
    status(said(listed, words('posts.unread.site')), 'error');
  }
  if (deleted.ok) {
    const gonePages = [...(deleted.pages ?? []), ...(deleted.sitePages ?? [])]
      .filter((p) => typeof p?.path === 'string' || p.kind === 'page')
      .sort((a, b) => b.deletedAt - a.deletedAt);
    renderTrash(gonePages, { trashEl: $('trash'), countEl: $('trash-count'), listEl: $('trash-list'), zone, onRestore: restore });
  }
  if (listed.ok) await markScheduled(refresh);
  if (listed.ok) await reviews?.show(listed);
  if (listed.ok) await presence?.();
  if (listed.ok) starter?.update(listed);
  return listed.ok;
}

async function remove(page) {
  const res = await call(`/pages/${page.id}/delete`, {});
  await refresh();
  if (res.ok) {
    status(words('posts.delete.done', { title: page.title }), '', { label: words('posts.undo'), run: () => restore(page) });
    return;
  }
  const why = { published: words('posts.published.site'), deleted: words('posts.deleted.site') }[res.reason];
  status(why ?? said(res, words('posts.delete.failed')), 'error');
}

async function unpublish(page) {
  if (!window.confirm(words('posts.unpublish.ask', { title: page.title }))) return;
  const versions = await call(`/pages/${page.id}/versions`);
  const live = versions.ok ? versions.versions.find((v) => v.live) : undefined;
  if (!versions.ok || live === undefined) {
    await refresh();
    status(versions.ok ? words('posts.not-live.site') : said(versions, words('posts.unpublish.failed')), versions.ok ? '' : 'error');
    return;
  }
  const res = await call(`/pages/${page.id}/undo-publish`, { versionId: live.id, unpublish: true });
  await refresh();
  if (res.ok) status(shownLater(words('posts.unpublish.done', { title: page.title })));
  else status(res.reason === 'not-live' ? words('posts.unpublish.republished') : said(res, words('posts.unpublish.failed')), 'error');
}

async function restore(page) {
  const res = await call(`/pages/${page.id}/restore`, {});
  await refresh();
  if (res.ok) status(words('posts.restore.done', { title: page.title }));
  else status(res.reason === 'not-deleted' ? words('posts.not-deleted.site') : said(res, words('posts.restore.failed')), 'error');
}

function openCreateDialog() {
  showStatus($('new-status'), '');
  checkAddress();
  openModal($('new-dialog'), $('new-title'));
}

$('open-create').addEventListener('click', openCreateDialog);
$('cancel-create').addEventListener('click', () => closeModal($('new-dialog')));

$('new-post').addEventListener('submit', async (event) => {
  event.preventDefault();
  const title = cleanTitle($('new-title').value);
  if (!title) {
    showStatus($('new-status'), words('posts.create.title'), 'error');
    $('new-title').focus();
    return;
  }
  const path = checkAddress(true);
  if (!path) {
    showStatus($('new-status'), '');
    $('new-path').focus();
    return;
  }
  $('create').disabled = true;
  try {
    let id = pageIdFor(path, taken);
    let res = await call(`/pages/${id}/load`, { initialSource: postTemplate(title), meta: { title, path } });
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
        showStatus($('new-status'), '');
        $('new-path-hint').textContent = why;
        $('new-path-hint').classList.add('problem');
        $('new-path').setAttribute('aria-invalid', 'true');
        $('new-path').focus();
        return;
      }
      showStatus($('new-status'), said(res, words('posts.create.page-failed')), 'error');
      return;
    }
    location.href = `index.html#p=${id}`;
  } finally {
    $('create').disabled = false;
  }
});

const ping = await bootScreen(call, $('status'));
if (ping) {
  if (ping.site !== true) {
    location.replace('posts.html');
    await new Promise(() => {});
  }
  const edition = editionOf(ping);
  if (typeof ping.siteUrl === 'string' && /^https?:\/\//.test(ping.siteUrl)) siteUrl = ping.siteUrl;
  zone = siteZone(ping);
  if (Array.isArray(ping.langs) && ping.langs.length > 1 && ping.langs.every((l) => typeof l === 'string')) siteLangs = ping.langs;
  if (typeof ping.siteName === 'string' && ping.siteName !== '') {
    $('site-name').textContent = ping.siteName;
    document.title = [ping.siteName, words('posts.list.site')].join(' – ');
  }
  notFoundOn = siteUrl !== null && siteItself(edition, ping);
  $('not-found').hidden = !notFoundOn;
  if (mayBeAdmin(ping.account)) showOperations(ping);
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
  const savedState = sessionStorage.getItem(STATE_KEY);
  if (['all', 'published', 'changed', 'draft'].includes(savedState)) $('state-filter').value = savedState;
  const reviewUi = await import('./review.mjs').catch(() => null);
  reviews = madeOr(() => reviewUi?.reviewList({ call, refresh, status, types: [] }));
  const presenceWays = siteWaysOf(ping, editionPageOf(location.pathname));
  presence = presenceWays === null ? null : await import('./presence.mjs').then((m) => m.listPresence(presenceWays.api)).catch(() => null);
  starter = await import('./starter.mjs').then((m) => m.starterPanel({ call, refresh, ping, taken: () => taken })).catch(() => null);
  $('open-create').disabled = false;
  $('create').disabled = false;
  await refresh();
  if (location.hash === '#new') {
    history.replaceState(null, '', location.pathname + location.search);
    openCreateDialog();
  }
}
