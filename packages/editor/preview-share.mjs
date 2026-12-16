// 「プレビューを共有」's box (docs/design/editor-ux.md §3.15), loaded by editor.mjs the first time its
// button is pressed: a link that shows this page's saved draft to someone not signed in, made for a
// time chosen, its address shown once to copy (the server keeps only a hash of it), and the links
// still open, each made unusable at once. What is decided without the DOM: preview-share-core.mjs.

import { DEFAULT_HOURS, HOURS, hoursWord, linkUrl, makeProblem, rowWord, rowsOf } from './preview-share-core.mjs';
import { editionHeaders } from './edition-core.mjs';
import { editionGone } from './session.mjs';
import { words } from './words.mjs';

let box = null;
let parts = null;
let page = null;
let headers = {};
let format = (d) => d.toLocaleString();
let back = null;

const el = (tag, props = {}) => Object.assign(document.createElement(tag), props);

function make() {
  box = el('dialog', { className: 'share-dialog' });
  box.setAttribute('aria-labelledby', 'share-title');
  const title = el('h2', { id: 'share-title', textContent: words('editor.share.title') });
  const lead = el('p', { className: 'share-lead', textContent: words('editor.share.lead') });
  const hoursLabel = el('label', { htmlFor: 'share-hours', textContent: words('editor.share.hours-label') });
  const hours = el('select', { id: 'share-hours' });
  for (const h of HOURS) hours.append(el('option', { value: String(h), textContent: hoursWord(h), selected: h === DEFAULT_HOURS }));
  const makeButton = el('button', { type: 'button', className: 'primary', textContent: words('editor.share.make') });
  const makeRow = el('div', { className: 'share-make' });
  makeRow.append(hoursLabel, hours, makeButton);
  const made = el('div', { className: 'share-made', hidden: true });
  const urlLabel = el('label', { htmlFor: 'share-url', className: 'sr-only', textContent: words('editor.share.url-label') });
  const url = el('input', { id: 'share-url', type: 'text', readOnly: true, spellcheck: false });
  const copy = el('button', { type: 'button', textContent: words('editor.share.copy') });
  const madeNote = el('p', { className: 'share-note', textContent: words('editor.share.made') });
  const urlRow = el('div', { className: 'share-url' });
  urlRow.append(urlLabel, url, copy);
  made.append(madeNote, urlRow);
  const said = el('p', { className: 'share-said' });
  said.setAttribute('role', 'status');
  const listTitle = el('h3', { textContent: words('editor.share.list') });
  const list = el('ul', { className: 'share-list' });
  const close = el('button', { type: 'button', textContent: words('common.close') });
  const foot = el('div', { className: 'share-foot' });
  foot.append(close);
  box.append(title, lead, makeRow, made, said, listTitle, list, foot);
  parts = { hours, makeButton, made, url, copy, said, list };
  makeButton.addEventListener('click', makeLink);
  copy.addEventListener('click', copyLink);
  url.addEventListener('focus', () => url.select());
  close.addEventListener('click', () => box.close());
  // A click on the shade around the box closes it, as Esc does.
  box.addEventListener('click', (e) => {
    if (e.target === box) box.close();
  });
  box.addEventListener('close', () => {
    // The address is shown once: gone from the box once it is closed.
    parts.url.value = '';
    parts.made.hidden = true;
    if (back && document.contains(back)) back.focus();
    back = null;
  });
  document.body.append(box);
}

const api = (path = '') => `../api/pages/${page}/preview-links${path}`;

async function send(path, body) {
  try {
    const res = await fetch(api(path), { method: 'POST', cache: 'no-store', headers: { 'content-type': 'application/json', 'x-wge-request': '1', ...headers, ...editionHeaders(api(path)) }, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    // The edition is not at this address any more (session.mjs editionGone): said above the page.
    editionGone(data);
    return data ?? { ok: false, reason: 'blocked' };
  } catch {
    return { ok: false, reason: 'network' };
  }
}

async function load() {
  parts.list.replaceChildren(el('li', { className: 'share-empty', textContent: words('editor.share.loading') }));
  const res = await fetch(api(), { cache: 'no-store', headers }).then((r) => r.json()).catch(() => null);
  const rows = rowsOf(res);
  if (rows === null) {
    parts.list.replaceChildren(el('li', { className: 'share-empty', textContent: words('editor.share.load-failed') }));
    return;
  }
  if (rows.length === 0) {
    parts.list.replaceChildren(el('li', { className: 'share-empty', textContent: words('editor.share.none') }));
    return;
  }
  parts.list.replaceChildren(...rows.map((row) => {
    const li = el('li');
    const off = el('button', { type: 'button', className: 'danger', textContent: words('editor.share.revoke') });
    off.addEventListener('click', () => revoke(row.id, off));
    li.append(el('span', { textContent: rowWord(row, format) }), off);
    return li;
  }));
}

async function makeLink() {
  parts.makeButton.disabled = true;
  parts.said.textContent = '';
  const res = await send('', { hours: Number(parts.hours.value) });
  parts.makeButton.disabled = false;
  const href = res?.ok === true ? linkUrl(res.path, location.href) : null;
  if (href === null) {
    parts.said.textContent = makeProblem(res, 10);
    return;
  }
  parts.url.value = href;
  parts.made.hidden = false;
  parts.copy.textContent = words('editor.share.copy');
  parts.url.focus();
  await load();
}

async function copyLink() {
  try {
    await navigator.clipboard.writeText(parts.url.value);
    parts.copy.textContent = words('editor.share.copied');
  } catch {
    parts.url.focus();
    parts.said.textContent = words('editor.share.copy-failed');
  }
}

async function revoke(id, button) {
  button.disabled = true;
  const res = await send(`/${id}/revoke`, {});
  // Already past its time or made unusable elsewhere: as made unusable here.
  if (res?.ok === true || res?.reason === 'no-link') {
    parts.said.textContent = words('editor.share.revoked');
    await load();
    return;
  }
  button.disabled = false;
  parts.said.textContent = words('editor.share.revoke-failed');
}

/**
 * Opens the box for the page $pageId. $opts.headers go with each request (the editor's language),
 * $opts.format writes a time (the editor's clock with the date).
 */
export function openShare(pageId, opts = {}) {
  if (!box) make();
  page = pageId;
  headers = opts.headers ?? {};
  if (typeof opts.format === 'function') format = opts.format;
  back = document.activeElement;
  parts.said.textContent = '';
  parts.made.hidden = true;
  parts.url.value = '';
  box.showModal();
  load();
}
