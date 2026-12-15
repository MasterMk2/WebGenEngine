// 「去年の表記を探す」's box (docs/design/editor-ux.md §3.18), loaded by posts.mjs the first time its
// button is pressed: a year to look for, and the pages that still say it (the year, its 令和, a 第N回),
// each with the places and a way to open it in the editor. Nothing is changed here. What is decided
// without the DOM: year-check-core.mjs.

import { editorHrefOf, firstYear, readYear, rowsOf, summaryOf, whatWord } from './year-check-core.mjs';
import { nameOf } from './publish-batch-core.mjs';
import { words } from './words.mjs';

let box = null;
let parts = null;
let deps = null;
let back = null;

const el = (tag, props = {}, ...children) => {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...children);
  return e;
};

function make() {
  box = el('dialog', { className: 'years-dialog' });
  box.setAttribute('aria-labelledby', 'years-title');
  const year = el('input', { id: 'years-year', type: 'text', inputMode: 'numeric', maxLength: 4, size: 6, autocomplete: 'off' });
  const look = el('button', { type: 'submit', className: 'primary', textContent: words('posts.years.look') });
  const form = el('form', { className: 'years-form', noValidate: true }, el('label', { htmlFor: 'years-year', textContent: words('posts.years.year-label') }), year, look);
  const said = el('p', { className: 'years-said' });
  said.setAttribute('role', 'status');
  const list = el('ul', { className: 'years-list' });
  const close = el('button', { type: 'button', textContent: words('common.close') });
  box.append(
    el('h2', { id: 'years-title', textContent: words('posts.years.title') }),
    el('p', { className: 'years-lead', textContent: words('posts.years.lead') }),
    form,
    said,
    list,
    el('div', { className: 'years-foot' }, close),
  );
  parts = { year, look, said, list };
  form.addEventListener('submit', (e) => {
    e.preventDefault();
    find();
  });
  close.addEventListener('click', () => box.close());
  box.addEventListener('close', () => {
    if (back && document.contains(back)) back.focus();
    back = null;
  });
  document.body.append(box);
}

function rowOf(row) {
  const name = nameOf(row, deps.langNames);
  const open = el('a', { className: 'link', href: editorHrefOf(row.id), textContent: words('posts.years.open') });
  open.setAttribute('aria-label', words('posts.years.open-label', { name }));
  const hits = el('ul', { className: 'years-hits' }, ...row.hits.map((h) => el('li', {}, el('span', { className: 'years-what', textContent: whatWord(h.what) }), ' ', h.text)));
  const more = row.count > row.hits.length ? [el('p', { className: 'years-more', textContent: words('posts.years.more', { count: row.count - row.hits.length }) })] : [];
  return el('li', {}, el('div', { className: 'years-head' }, el('strong', { textContent: name }), ' ', el('span', { className: 'years-count', textContent: words('posts.years.count-in', { count: row.count }) }), ' ', open), hits, ...more);
}

async function find() {
  const year = readYear(parts.year.value);
  if (year === null) {
    parts.said.textContent = words('posts.years.bad-year');
    parts.year.focus();
    return;
  }
  parts.look.disabled = true;
  parts.said.textContent = words('posts.years.looking');
  parts.list.replaceChildren();
  const res = await deps.call(`/year-check/${year}`);
  parts.look.disabled = false;
  const rows = rowsOf(res);
  if (rows === null) {
    parts.said.textContent = deps.said(res, words('posts.years.unread'));
    return;
  }
  parts.said.textContent = summaryOf(rows, year);
  parts.list.replaceChildren(...rows.map(rowOf));
}

/**
 * Opens the box, looking at once for the year before $opts.edition's own (editions.md), else
 * $opts.today's ("2026-12-15", the site's day). $opts.call and $opts.said are posts.mjs's;
 * $opts.langNames names the site's languages (a header's or footer's other language).
 */
export function openYears(opts) {
  deps = { langNames: {}, ...opts };
  if (!box) make();
  back = document.activeElement;
  parts.year.value = String(firstYear(opts.edition ?? null, opts.today));
  box.showModal();
  find();
}
