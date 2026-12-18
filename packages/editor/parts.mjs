// Dedicated Design screen for shared parts (header, footer, user-created parts, plugin parts)
// and page layouts (docs/design/admin-ia-redesign.md).

import { FOOTER, HEADER, LANG_WORDS, mayBeAdmin, partLang, siteZone } from './posts-core.mjs';
import { showOperations } from './operations-ui.mjs';
import { applyWords, words } from './words.mjs';
import { bootScreen, createCaller, langHeader, renderTrash, rowButton, said, showStatus } from './list-shared.mjs';

applyWords();

const $ = (id) => document.getElementById(id);
const PROBLEMS_SHOWN = 10;

let ping = null;
let siteMode = false;
let zone = 'Asia/Tokyo';
let siteLangs = [];
let partsCore = null;
let layoutCore = null;
let exportShown = null;

const partsCoreRead = import('./parts-core.mjs').then((m) => { partsCore = m; }).catch(() => {});
const layoutCoreRead = import('./layout-core.mjs').then((m) => { layoutCore = m; }).catch(() => {});

const status = (text, kind = '', action = null) => showStatus($('status'), text, kind, action);
const call = createCaller(() => refresh());

function renderParts(parts) {
  const list = $('part-list');
  list.replaceChildren();
  const names = { [HEADER]: words('posts.parts.header'), [FOOTER]: words('posts.parts.footer') };
  const nouns = { [HEADER]: words('posts.parts.noun.header'), [FOOTER]: words('posts.parts.noun.footer') };
  for (const part of parts) {
    const li = document.createElement('li');
    const a = document.createElement('a');
    a.href = `index.html#p=${part.id}`;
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

async function showExportPlugin(any) {
  const button = $('export-plugin');
  button.hidden = true;
  if (!any || !ping?.account || !mayBeAdmin(ping.account)) return;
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

function renderUserParts(listed) {
  const list = $('user-part-list');
  list.replaceChildren();
  const offered = partsCore !== null && siteMode && partsCore.partsOffered(ping, listed);
  $('user-parts').hidden = !offered;
  $('site-parts-title').hidden = !offered;
  if (!offered) return;
  const rows = [...partsCore.userPartsFrom(listed).values()];
  showExportPlugin(rows.some((p) => p.published));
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

async function publishPart(part) {
  const opened = await call(`/pages/${part.id}/load`, { initialSource: '' });
  const res = opened.ok ? await call(`/pages/${part.id}/publish`, { revision: opened.draft.revision }) : opened;
  await refresh();
  if (res.ok) status(words('posts.part.published', { label: part.label }));
  else status(said(res, words('posts.part.publish-failed')), 'error');
}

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

async function removePart(part) {
  const res = await call(`/pages/${part.id}/delete`, {});
  await refresh();
  if (res.ok) status(words('posts.part.deleted', { label: part.label }), '', { label: words('posts.undo'), run: () => restore({ id: part.id, title: part.label }) });
  else if (res.reason === 'part-in-use') status(partsCore.inUseWords(part.label, res.pages, 'delete'), 'error');
  else status(res.reason === 'published' ? words('posts.part.delete-published') : said(res, words('posts.delete.failed')), 'error');
}

async function restore(page) {
  const res = await call(`/pages/${page.id}/restore`, {});
  await refresh();
  if (res.ok) status(words('posts.restore.done', { title: page.title }));
  else status(said(res, words('posts.restore.failed')), 'error');
}

async function refresh() {
  const [listed, deleted] = await Promise.all([call('/pages'), call('/deleted-pages')]);
  if (listed.ok) {
    if (Array.isArray(listed.parts)) renderParts(listed.parts);
    await partsCoreRead;
    renderUserParts(listed);
    renderPartProblems(listed);
    await layoutCoreRead;
    renderLayouts(listed);
  } else {
    status(said(listed, words('posts.unread.site')), 'error');
  }
  if (deleted.ok && partsCore) {
    const goneParts = [...(deleted.pages ?? []), ...(deleted.sitePages ?? [])]
      .filter((p) => partsCore.isUserPartId(p.id))
      .sort((a, b) => b.deletedAt - a.deletedAt);
    renderTrash(goneParts, { trashEl: $('trash'), countEl: $('trash-count'), listEl: $('trash-list'), zone, onRestore: restore });
  }
  return listed.ok;
}

ping = await bootScreen(call, $('status'));
if (ping) {
  siteMode = ping.site === true;
  zone = siteZone(ping);
  if (siteMode && Array.isArray(ping.langs) && ping.langs.length > 1 && ping.langs.every((l) => typeof l === 'string')) siteLangs = ping.langs;
  const name = siteMode ? ping.siteName : ping.blogTitle;
  if (typeof name === 'string' && name !== '') {
    $('site-name').textContent = name;
    document.title = [name, words('posts.parts.page-heading')].join(' – ');
  }
  if (!siteMode) $('parts-hint').textContent = words('posts.parts.hint-blog');
  if (siteLangs.length > 1) {
    const [main, other] = [LANG_WORDS[siteLangs[0]], LANG_WORDS[siteLangs[1]]];
    $('parts-hint').textContent = words('posts.parts.hint-langs', { main, other });
  }
  if (mayBeAdmin(ping.account)) showOperations(ping);
  await refresh();
}
