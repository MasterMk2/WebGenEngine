// The list of blog posts (docs/design/admin-ia-redesign.md): search, filter by state/category,
// create via dialog, unpublish/delete/restore. Compatibility redirects keep legacy posts.html#e=…
// and posts.html#new-page bookmarks working seamlessly.

import { cleanTitle, madeOr, mayBeAdmin, newPostId, postsInLayout, postTemplate, shownLater, siteZone, today } from './posts-core.mjs';
import { editionPageOf } from './edition-core.mjs';
import { siteWaysOf } from './nav-core.mjs';
import { markScheduled, showOperations } from './operations-ui.mjs';
import { applyWords, words } from './words.mjs';
import { bootScreen, closeModal, createCaller, filterItems, langHeader, openModal, pageState, renderTrash, rowButton, said, showStatus } from './list-shared.mjs';

applyWords();

// Compatibility redirects for legacy links and notifications (data entries and new site pages).
if (/^#e=[a-z0-9-]{1,64}$/.test(location.hash)) {
  location.replace(`data.html${location.hash}`);
  await new Promise(() => {});
}
if (location.hash === '#new-page') {
  location.replace('pages.html#new');
  await new Promise(() => {});
}

const $ = (id) => document.getElementById(id);
const FILTER_KEY = 'wge-posts-category';
const STATE_KEY = 'wge-posts-state';

let zone = 'Asia/Tokyo';
let termsNow = null;
let termsCore = null;
let postsNow = [];
let postsLayoutOn = false;
let reviews = null;
let presence = null;

const status = (text, kind = '', action = null) => showStatus($('status'), text, kind, action);
const call = createCaller(() => refresh());

function postRow(page) {
  const li = document.createElement('li');
  const a = document.createElement('a');
  a.href = `index.html#p=${page.id}`;
  a.textContent = page.title;
  const side = document.createElement('span');
  side.className = 'post-side';
  const meta = document.createElement('span');
  meta.className = 'post-meta';
  meta.textContent = pageState(page, false);
  side.append(meta);
  const cats = termsNow && termsCore ? termsCore.categoryNames(page, termsNow.categories) : [];
  if (cats.length > 0) {
    const line = document.createElement('span');
    line.className = 'post-meta post-cats';
    line.textContent = words('posts.categories', { names: cats.join(words('common.list.separator')) });
    side.append(line);
  }
  if (!page.published) side.append(rowButton(words('posts.row.delete'), words('posts.row.delete-label', { title: page.title }), 'danger needs-publish', () => remove(page)));
  else side.append(rowButton(words('posts.row.unpublish'), words('posts.row.unpublish-label', { title: page.title }), 'needs-publish', () => unpublish(page)));
  li.append(a, side);
  if (page.published) li.classList.add('live');
  return li;
}

async function readTerms() {
  try {
    const data = await (await fetch('../api/terms', { cache: 'no-store', headers: langHeader })).json();
    return data?.wge === 1 && data.ok === true && Array.isArray(data.categories) && Array.isArray(data.tags) ? data : null;
  } catch {
    return null;
  }
}

function fillCategoryFilter() {
  const pick = $('filter-pick');
  if (!termsNow || termsNow.categories.length === 0) {
    pick.hidden = true;
    return;
  }
  pick.hidden = false;
  const select = $('category-filter');
  let chosen = sessionStorage.getItem(FILTER_KEY) ?? '';
  if (!termsCore.filterKnown(chosen, termsNow.categories)) chosen = '';
  select.replaceChildren(...termsCore.filterChoices(termsNow.categories).map((c) => new Option(c.label, c.value)));
  select.value = chosen;
}

function renderPosts() {
  const list = $('post-list');
  const query = $('search-input').value;
  const state = $('state-filter').value;
  const cat = termsNow && !$('filter-pick').hidden ? $('category-filter').value : '';
  let shown = cat === '' ? postsNow : termsCore.filterPosts(postsNow, cat, termsNow.categories);
  shown = filterItems(shown, { query, state, fields: (p) => [p.title, p.date] });
  const filtered = query.trim() !== '' || state !== 'all' || cat !== '';
  $('filter-count').textContent = postsNow.length > 0 ? words('posts.filter.count', { count: shown.length }) : '';
  list.replaceChildren();
  if (shown.length > 0) {
    for (const page of shown) list.append(postRow(page));
    return;
  }
  const li = document.createElement('li');
  li.className = 'empty';
  if (postsNow.length === 0) {
    li.textContent = words('posts.empty.blog');
  } else if (filtered) {
    const msg = cat !== '' && query.trim() === '' && state === 'all'
      ? words(cat === 'none' ? 'posts.filter.none-uncategorized' : 'posts.filter.none')
      : words('posts.filter.none-match');
    li.append(msg, ' ', rowButton(words('posts.filter.clear'), words('posts.filter.clear-label'), '', async () => {
      $('search-input').value = '';
      $('state-filter').value = 'all';
      sessionStorage.removeItem(STATE_KEY);
      if (termsNow && !$('filter-pick').hidden) {
        $('category-filter').value = '';
        sessionStorage.removeItem(FILTER_KEY);
      }
      renderPosts();
      $('search-input').focus();
    }));
  }
  list.append(li);
}

$('search-input').addEventListener('input', renderPosts);
$('state-filter').addEventListener('change', () => {
  sessionStorage.setItem(STATE_KEY, $('state-filter').value);
  renderPosts();
});
$('category-filter').addEventListener('change', () => {
  sessionStorage.setItem(FILTER_KEY, $('category-filter').value);
  renderPosts();
});

async function refresh() {
  const [listed, deleted, terms] = await Promise.all([call('/pages'), call('/deleted-pages'), termsCore ? readTerms() : null]);
  if (termsCore) {
    termsNow = terms;
    fillCategoryFilter();
  }
  if (listed.ok) {
    postsNow = (listed.pages ?? []).filter((p) => p.kind === 'post' || (p.kind !== 'page' && typeof p.path !== 'string'));
    postsLayoutOn = postsInLayout(listed);
    renderPosts();
  } else {
    status(said(listed, words('posts.unread.blog')), 'error');
  }
  if (deleted.ok) {
    const gonePosts = (deleted.pages ?? [])
      .filter((p) => p.kind === 'post' || (p.kind !== 'page' && typeof p.path !== 'string'))
      .sort((a, b) => b.deletedAt - a.deletedAt);
    renderTrash(gonePosts, { trashEl: $('trash'), countEl: $('trash-count'), listEl: $('trash-list'), zone, onRestore: restore });
  }
  if (listed.ok) await markScheduled(refresh);
  if (listed.ok) await reviews?.show(listed);
  if (listed.ok) await presence?.();
  return listed.ok;
}

async function remove(page) {
  const res = await call(`/pages/${page.id}/delete`, {});
  await refresh();
  if (res.ok) {
    status(words('posts.delete.done', { title: page.title }), '', { label: words('posts.undo'), run: () => restore(page) });
    return;
  }
  const why = { published: words('posts.published.blog'), deleted: words('posts.deleted.blog') }[res.reason];
  status(why ?? said(res, words('posts.delete.failed')), 'error');
}

async function unpublish(page) {
  if (!window.confirm(words('posts.unpublish.ask', { title: page.title }))) return;
  const versions = await call(`/pages/${page.id}/versions`);
  const live = versions.ok ? versions.versions.find((v) => v.live) : undefined;
  if (!versions.ok || live === undefined) {
    await refresh();
    status(versions.ok ? words('posts.not-live.blog') : said(versions, words('posts.unpublish.failed')), versions.ok ? '' : 'error');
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
  else status(res.reason === 'not-deleted' ? words('posts.not-deleted.blog') : said(res, words('posts.restore.failed')), 'error');
}

function openCreateDialog() {
  showStatus($('new-status'), '');
  $('new-date').value = today(new Date(), zone);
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
  const date = $('new-date').value;
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
    showStatus($('new-status'), words('posts.create.date'), 'error');
    $('new-date').focus();
    return;
  }
  $('create').disabled = true;
  try {
    const id = newPostId(date);
    const res = await call(`/pages/${id}/load`, { initialSource: postTemplate(title, !postsLayoutOn), meta: { title, date } });
    if (!res.ok) {
      showStatus($('new-status'), said(res, words('posts.create.post-failed')), 'error');
      return;
    }
    location.href = `index.html#p=${id}`;
  } finally {
    $('create').disabled = false;
  }
});

const ping = await bootScreen(call, $('status'));
if (ping) {
  // Site without a blog: send straight to the dedicated pages screen.
  if (ping.site === true && ping.blog !== true) {
    location.replace(`pages.html${location.hash}`);
    await new Promise(() => {});
  }
  zone = siteZone(ping);
  const name = ping.site === true ? ping.siteName : ping.blogTitle;
  if (typeof name === 'string' && name !== '') {
    $('site-name').textContent = name;
    document.title = [name, words('posts.list.blog')].join(' – ');
  }
  if (mayBeAdmin(ping.account)) showOperations(ping);
  $('new-date').value = today(new Date(), zone);
  const savedState = sessionStorage.getItem(STATE_KEY);
  if (['all', 'published', 'changed', 'draft'].includes(savedState)) $('state-filter').value = savedState;
  const reviewUi = await import('./review.mjs').catch(() => null);
  reviews = madeOr(() => reviewUi?.reviewList({ call, refresh, status, types: [] }));
  const presenceWays = siteWaysOf(ping, editionPageOf(location.pathname));
  presence = presenceWays === null ? null : await import('./presence.mjs').then((m) => m.listPresence(presenceWays.api)).catch(() => null);
  if (ping.blog === true) termsCore = await import('./terms-core.mjs').catch(() => null);
  $('open-create').disabled = false;
  $('create').disabled = false;
  await refresh();
  if (location.hash === '#new') {
    history.replaceState(null, '', location.pathname + location.search);
    openCreateDialog();
  }
}
