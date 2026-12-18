// Shared list helpers for posts.html, pages.html, data.html and parts.html (docs/design/admin-ia-redesign.md).

import { addressShown, dateLabel, today } from './posts-core.mjs';
import { editionHeaders, editionLine, editionOf, lineShown, pinnedHref, rememberEdition, standaloneOf } from './edition-core.mjs';
import { editionGone, enrollNeeded, firstCall, goToEnroll, goToLogin, loginNeeded, offerSignIn, showAccount, signedOut } from './session.mjs';
import { fold } from './find-core.mjs';
import { words, wordsLang } from './words.mjs';

export const langHeader = { 'x-wge-lang': wordsLang() };
export const jsonHeaders = { 'content-type': 'application/json', 'x-wge-request': '1', ...langHeader };

export const said = (res, fallback) => (typeof res?.message === 'string' && res.message ? res.message : fallback);

/** Creates the API caller that tracks edition headers and offers in-place re-sign-in on 401. */
export function createCaller(onRefresh) {
  return async function call(path, body) {
    try {
      const res = await fetch(`../api${path}`, body === undefined
        ? { cache: 'no-store', headers: langHeader }
        : { method: 'POST', cache: 'no-store', headers: { ...jsonHeaders, ...editionHeaders(`../api${path}`) }, body: JSON.stringify(body) });
      const data = await res.json().catch(() => null);
      editionGone(data);
      if (signedOut(data)) offerSignIn(onRefresh);
      return data?.wge === 1 ? data : { ok: false, reason: 'blocked' };
    } catch {
      return { ok: false, reason: 'network' };
    }
  };
}

/** Shows a status line with an optional inline button (such as Undo). */
export function showStatus(el, text, kind = '', action = null) {
  if (!el) return;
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

export function rowButton(text, label, className, run) {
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

/** Filters items by search query (folded) and publish state ('all' | 'published' | 'changed' | 'draft'). */
export function filterItems(items, { query = '', state = 'all', fields = (x) => [x.title] } = {}) {
  const terms = fold(query).split(/\s+/).filter(Boolean);
  return items.filter((item) => {
    if (state === 'published' && !item.published) return false;
    if (state === 'changed' && !(item.published && item.unpublishedChanges === true)) return false;
    if (state === 'draft' && item.published) return false;
    if (terms.length > 0) {
      const hay = fold(fields(item).filter((v) => typeof v === 'string').join(' '));
      for (const term of terms) if (!hay.includes(term)) return false;
    }
    return true;
  });
}

export function pageState(page, isSitePage) {
  const changed = page.published && page.unpublishedChanges === true;
  if (!isSitePage) {
    return [dateLabel(page.date), words(changed ? 'posts.state.changed' : page.published ? 'posts.state.published' : 'posts.state.draft')].filter(Boolean).join(words('posts.state.separator'));
  }
  if (!page.published) return words('posts.state.draft');
  if (page.livePath && page.livePath !== page.path) return words('posts.state.moving', { path: addressShown(page.livePath) });
  return words(changed ? 'posts.state.changed' : 'posts.state.published');
}

export function renderTrash(pages, { trashEl, countEl, listEl, zone, onRestore }) {
  trashEl.hidden = pages.length === 0;
  countEl.textContent = String(pages.length);
  listEl.replaceChildren();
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
    side.append(meta, rowButton(words('posts.trash.restore'), words('posts.trash.restore-label', { title: page.title || words('posts.no-title') }), 'needs-publish', () => onRestore(page)));
    li.append(title, side);
    listEl.append(li);
  }
}

/** Opens a modal <dialog> cleanly (falling back to hidden toggle if showModal is absent). */
export function openModal(dialog, focusEl = null) {
  if (!dialog) return;
  if (typeof dialog.showModal === 'function') {
    if (!dialog.open) dialog.showModal();
  } else {
    dialog.hidden = false;
  }
  focusEl?.focus();
}

export function closeModal(dialog) {
  if (!dialog) return;
  if (typeof dialog.close === 'function' && dialog.open) dialog.close();
  else dialog.hidden = true;
}

/** Shared ping + auth + edition pinning bootstrap for admin list screens. Returns ping or null on redirect/offline. */
export async function bootScreen(call, statusEl) {
  const ping = await firstCall();
  rememberEdition(ping);
  if (loginNeeded(ping)) await goToLogin();
  if (enrollNeeded(ping)) await goToEnroll();
  if (ping.ok === false) {
    showStatus(statusEl, said(ping, words('posts.no-server')), 'error');
    return null;
  }
  const edition = editionOf(ping);
  const pinned = pinnedHref(location.href, edition);
  if (pinned !== null) {
    location.replace(pinned);
    await new Promise(() => {});
  }
  // The edition's name is beside the site's (edition-menu.mjs); the line, where it says more.
  const bar = document.getElementById('edition-bar');
  if (lineShown(edition) && bar) {
    bar.textContent = editionLine(edition, standaloneOf(ping));
    bar.hidden = false;
  }
  showAccount(ping.account);
  const viewSite = document.getElementById('view-site');
  if (viewSite && typeof ping.siteUrl === 'string' && /^https?:\/\//.test(ping.siteUrl)) {
    viewSite.href = ping.siteUrl;
    viewSite.hidden = false;
  }
  return ping;
}
