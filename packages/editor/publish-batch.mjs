// 「まとめて公開」's box (docs/design/editor-ux.md §3.17), loaded by posts.mjs the first time its button
// is pressed: the drafts not yet on the site with a box to tick each, published now or at one time.
// Each page goes out by its own publish or schedule, in turn (the header and footer first), and the
// box says which went and which did not. What is decided without the DOM: publish-batch-core.mjs.

import { nameOf, noteOf, rowProblem, rowsOf, sendOrder, summaryOf } from './publish-batch-core.mjs';
import { fieldValue, nextHour, scheduleRefusal, zoneWords } from './operations-core.mjs';
import { words } from './words.mjs';

let box = null;
let parts = null;
let deps = null;
let rows = [];
let clock = null;
let busy = false;
let back = null;

const el = (tag, props = {}, ...children) => {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...children);
  return e;
};

function make() {
  box = el('dialog', { className: 'batch-dialog' });
  box.setAttribute('aria-labelledby', 'batch-title');
  const lead = el('p', { className: 'batch-lead', textContent: words('posts.batch.lead') });
  const all = el('input', { type: 'checkbox', id: 'batch-all' });
  const allRow = el('p', { className: 'batch-all' }, all, el('label', { htmlFor: 'batch-all', textContent: words('posts.batch.all') }));
  const list = el('ul', { className: 'batch-list' });
  const now = el('input', { type: 'radio', name: 'batch-when', id: 'batch-now', value: 'now', checked: true });
  const later = el('input', { type: 'radio', name: 'batch-when', id: 'batch-later', value: 'later' });
  const at = el('input', { type: 'datetime-local', id: 'batch-at', step: 60, disabled: true });
  at.setAttribute('aria-label', words('posts.batch.at-label'));
  const zone = el('span', { className: 'batch-zone' });
  const when = el('fieldset', { className: 'batch-when' },
    el('legend', { textContent: words('posts.batch.when') }),
    el('label', {}, now, ' ', words('posts.batch.now')),
    el('label', { className: 'batch-later' }, later, ' ', words('posts.batch.later'), ' ', at, ' ', zone));
  const said = el('p', { className: 'batch-said' });
  said.setAttribute('role', 'status');
  const go = el('button', { type: 'button', className: 'primary', textContent: words('posts.batch.go') });
  const close = el('button', { type: 'button', textContent: words('common.close') });
  box.append(el('h2', { id: 'batch-title', textContent: words('posts.batch.title') }), lead, allRow, list, when, said, el('div', { className: 'batch-foot' }, go, close));
  parts = { all, list, now, later, at, zone, when, said, go };
  all.addEventListener('change', () => {
    for (const c of list.querySelectorAll('input[type=checkbox]')) c.checked = all.checked;
    drawGo();
  });
  list.addEventListener('change', () => drawGo());
  for (const r of [now, later]) {
    r.addEventListener('change', () => {
      at.disabled = !later.checked;
      if (later.checked) at.focus();
      drawGo();
    });
  }
  go.addEventListener('click', run);
  close.addEventListener('click', () => box.close());
  box.addEventListener('cancel', (e) => {
    // Not closed halfway through a run: the rows say what has gone once it is over.
    if (busy) e.preventDefault();
  });
  box.addEventListener('close', () => {
    if (back && document.contains(back)) back.focus();
    back = null;
    deps?.refresh?.();
  });
  document.body.append(box);
}

const chosen = () => new Set([...parts.list.querySelectorAll('input[type=checkbox]:checked')].map((c) => c.value));

function drawGo() {
  const count = chosen().size;
  parts.go.disabled = busy || count === 0;
  parts.go.textContent = words(parts.later.checked ? 'posts.batch.go-later' : 'posts.batch.go', { count });
  const boxes = parts.list.querySelectorAll('input[type=checkbox]:not(:disabled)');
  parts.all.checked = boxes.length > 0 && count === boxes.length;
  parts.all.indeterminate = count > 0 && count < boxes.length;
}

function draw() {
  parts.list.replaceChildren(...rows.map((row) => {
    const id = `batch-${row.id}`;
    const check = el('input', { type: 'checkbox', id, value: row.id });
    const result = el('span', { className: 'batch-result', id: `${id}-result` });
    const li = el('li', {}, check, el('label', { htmlFor: id }, el('span', { className: 'batch-name', textContent: nameOf(row, deps.langNames) }), ' ', el('span', { className: 'batch-note', textContent: noteOf(row) })), result);
    // Into the element's own map: a browser's dataset is read-only, so el() cannot be given one (2026-12-15).
    li.dataset.id = row.id;
    return li;
  }));
  const none = rows.length === 0;
  parts.all.closest('.batch-all').hidden = none;
  parts.when.hidden = none;
  parts.go.hidden = none;
  if (none) parts.list.append(el('li', { className: 'batch-empty', textContent: words('posts.batch.none') }));
  drawGo();
}

async function load() {
  parts.said.textContent = '';
  parts.list.replaceChildren(el('li', { className: 'batch-empty', textContent: words('posts.batch.loading') }));
  parts.when.hidden = true;
  parts.go.hidden = true;
  const [res, sched] = await Promise.all([deps.call('/unpublished'), deps.call('/schedules')]);
  const read = rowsOf(res);
  if (read === null) {
    parts.list.replaceChildren(el('li', { className: 'batch-empty', textContent: deps.said(res, words('posts.batch.unread')) }));
    return;
  }
  rows = read;
  // Publishing at a time is offered only where the server has schedules.
  clock = sched?.ok === true && typeof sched.now === 'string' ? sched : null;
  parts.later.closest('label').hidden = clock === null;
  if (clock) {
    parts.at.min = clock.now;
    parts.at.value = nextHour(clock.now);
    parts.zone.textContent = words('posts.batch.zone', { zone: zoneWords(clock.timeZone) });
  }
  draw();
}

function mark(row, text, tone) {
  const out = parts.list.querySelector(`#batch-${row.id}-result`);
  if (!out) return;
  out.textContent = text;
  out.className = `batch-result ${tone}`;
}

async function run() {
  const later = parts.later.checked;
  const at = later ? fieldValue(parts.at.value) : null;
  if (later && !at) {
    parts.said.textContent = words('posts.batch.at-missing');
    parts.at.focus();
    return;
  }
  const order = sendOrder(rows, chosen());
  if (order.length === 0) return;
  busy = true;
  drawGo();
  for (const c of box.querySelectorAll('input')) c.disabled = true;
  parts.said.textContent = words('posts.batch.sending');
  const results = [];
  for (const row of order) {
    mark(row, words('posts.batch.row-sending'), '');
    const res = later
      ? await deps.call(`/pages/${row.id}/schedule`, { revision: row.revision, at })
      : await deps.call(`/pages/${row.id}/publish`, { revision: row.revision });
    const problem = rowProblem(res, scheduleRefusal);
    results.push({ row, problem });
    mark(row, problem ?? words(later ? 'posts.batch.row-scheduled' : 'posts.batch.row-published'), problem === null ? 'ok' : 'error');
    // Signed out partway: the rest is not sent; the line says so.
    if (res?.reason === 'unauthenticated') break;
  }
  busy = false;
  for (const c of box.querySelectorAll('input')) c.disabled = false;
  parts.at.disabled = !parts.later.checked;
  // What went is no longer offered: the boxes left are the ones that did not.
  const gone = new Set(results.filter((r) => r.problem === null).map((r) => r.row.id));
  for (const li of parts.list.querySelectorAll('li[data-id]')) {
    if (!gone.has(li.dataset.id)) continue;
    const c = li.querySelector('input');
    c.checked = false;
    c.disabled = true;
  }
  const stopped = results.length < order.length ? words('posts.batch.stopped') : '';
  parts.said.textContent = [summaryOf(results, later), stopped].filter(Boolean).join(' ');
  drawGo();
}

/**
 * Opens the box. $opts.call and $opts.said are session.mjs's; $opts.refresh reads the lists again once
 * it is closed; $opts.langNames names the site's languages.
 */
export function openBatch(opts) {
  deps = { langNames: {}, ...opts };
  if (!box) make();
  back = document.activeElement;
  parts.later.checked = false;
  parts.now.checked = true;
  parts.at.disabled = true;
  box.showModal();
  load();
}
