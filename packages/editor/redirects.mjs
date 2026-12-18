// The admins' page 「アドレスの転送」 (docs/design/redirects.md §5): each old address the site sends on,
// with where it goes now, whether it is sent on (and why not), and where it came from; one is deleted
// from its row. The server decides each one's state and who may (admins); addresses read from an
// export are only ever shown as text.

import { h, status, text } from './admin-dom.mjs';
import { call, enrollNeeded, firstCall, goToEnroll, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';
import { FILTERS, filterRows, originOf, shownLine, stateOf, summaryLines, targetOf } from './redirects-core.mjs';
import { applyWords, words } from './words.mjs';

applyWords();

const $ = (id) => document.getElementById(id);
/** Rows drawn at once; the rest after 「さらに表示」 (an import may have made thousands). */
const PAGE = 200;

let rows = [];
let siteBlock = 'on';
let siteUrl = null;
let limit = PAGE;

$('filter-state').replaceChildren(...FILTERS.map((f) => new Option(f.label, f.value)));
$('filter-state').addEventListener('change', () => {
  limit = PAGE;
  draw();
});
$('filter-text').addEventListener('input', () => {
  limit = PAGE;
  draw();
});
$('more').addEventListener('click', () => {
  const first = $('list').children.length;
  limit += PAGE;
  draw();
  // The first of those just shown takes the focus, so the keyboard goes on from there.
  $('list').children[first]?.querySelector('button, a')?.focus();
});

const ping = await firstCall();
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === true) {
  showAccount(ping.account);
  if (typeof ping.siteUrl === 'string' && /^https?:\/\//.test(ping.siteUrl)) siteUrl = ping.siteUrl.replace(/\/?$/, '/');
}
await load();

/** The list, read again after each change (another admin, or a publish, may have changed it). */
async function load() {
  const res = await call('/redirects');
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(load);
    status($('status'), res.reason === 'forbidden' ? words('redirects.error.forbidden') : res.reason === 'not-found' ? words('redirects.error.not-found') : said(res, words('redirects.error.load-failed')), 'error');
    return false;
  }
  rows = res.redirects;
  siteBlock = res.siteBlock ?? 'on';
  status($('status'), '');
  $('summary').replaceChildren(...summaryLines(res.counts, siteBlock).map((line) => text('li', '', line)));
  $('filter').hidden = rows.length === 0;
  $('list-section').hidden = false;
  draw();
  return true;
}

function draw() {
  const filtered = $('filter-state').value !== 'all' || $('filter-text').value.trim() !== '';
  const shown = filterRows(rows, { state: $('filter-state').value, query: $('filter-text').value });
  $('shown').textContent = shownLine(shown.length, rows.length, filtered);
  if (rows.length === 0) {
    $('list').replaceChildren(text('li', 'empty', words('redirects.empty')));
  } else {
    $('list').replaceChildren(...shown.slice(0, limit).map(row));
  }
  $('more').hidden = shown.length <= limit;
  $('more').textContent = words('redirects.more-remaining', { count: shown.length - limit });
}

/** One row: the old address, where it goes, its state and why, where it came from, and 「削除」. */
function row(r) {
  const s = stateOf(r, siteBlock);
  const li = h('li', { class: `redirect-row${s.active ? ' redirect-active' : ''}` });
  const target = r.to !== null && siteUrl && s.active
    ? h('a', { href: new URL(encodeURI(r.to.slice(1)), siteUrl).href, target: '_blank', rel: 'noopener', title: words('redirects.row.target-title'), text: targetOf(r) })
    : text('span', 'redirect-to-none', targetOf(r));
  const remove = h('button', { type: 'button', class: 'danger', text: words('redirects.row.delete'), 'aria-label': words('redirects.row.delete-aria', { from: r.from }), onclick: () => removeOne(r, remove) });
  // The addresses and the state on the left; where it came from and 「削除」 on the right, in the same
  // place in every row whatever the state says.
  li.append(
    h('div', { class: 'redirect-main' },
      h('div', { class: 'redirect-from' }, text('span', 'redirect-label', words('redirects.row.from-label')), text('code', 'post-path', r.from)),
      h('div', { class: 'redirect-target' }, text('span', 'redirect-label', words('redirects.row.target-label')), target),
      h('p', { class: 'redirect-status' }, text('strong', `redirect-state ${s.active ? 'ok' : 'stopped'}`, s.label), s.why ? text('span', 'redirect-why', s.why) : null)),
    h('div', { class: 'redirect-side' }, text('span', 'post-meta', originOf(r)), remove),
  );
  return li;
}

// Asks in a window of the page's own, as the other screens do: what changes, then 「削除」 or
// 「キャンセル」, the latter first under the keyboard. True when 削除 was pressed.
function askDelete(title, lines) {
  return new Promise((resolve) => {
    const d = h('dialog', { class: 'signin-dialog', 'aria-labelledby': 'redirect-delete-title' });
    const yes = h('button', { type: 'button', class: 'danger', text: words('redirects.row.delete') });
    const no = h('button', { type: 'button', text: words('common.cancel') });
    d.append(text('h2', '', title), ...lines.map((l) => text('p', '', l)), h('div', { class: 'signin-buttons' }, yes, no));
    d.firstChild.id = 'redirect-delete-title';
    let answer = false;
    yes.addEventListener('click', () => {
      answer = true;
      d.close();
    });
    no.addEventListener('click', () => d.close());
    d.addEventListener('close', () => {
      d.remove();
      resolve(answer);
    });
    document.body.append(d);
    d.showModal();
    no.focus();
  });
}

// Deleting cannot be undone (an import of the same file adds one again; a page's old address does not
// come back): it says what changes, and asks first.
async function removeOne(r, button) {
  const sure = await askDelete(words('redirects.delete.ask', { from: r.from }), [
    words(r.state === 'active' ? 'redirects.delete.active-note' : 'redirects.delete.stopped-note'),
    words('redirects.delete.irreversible'),
  ]);
  if (!sure) {
    button.focus();
    return;
  }
  button.disabled = true;
  const res = await call('/redirects/delete', { from: [r.from] });
  if (!res.ok) {
    button.disabled = false;
    if (signedOut(res)) offerSignIn(() => removeOne(r, button));
    status($('status'), said(res, words('redirects.delete.failed')), 'error');
    return;
  }
  // The row after the one deleted takes the focus (or the one before, or the filter).
  const next = button.closest('li')?.nextElementSibling ?? button.closest('li')?.previousElementSibling;
  const nextFrom = next?.querySelector('code')?.textContent ?? null;
  await load();
  status($('status'), words('redirects.delete.done', { from: r.from }), 'ok');
  const again = [...$('list').querySelectorAll('li')].find((li) => li.querySelector('code')?.textContent === nextFrom);
  (again?.querySelector('button') ?? $('filter-text')).focus();
}
