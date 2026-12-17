// 「探して開く」's box (docs/design/editor-ux.md §4.1.3), loaded by admin-nav.mjs the first time it is
// asked for (Ctrl+K, ⌘K or the navigation's button). A dialog with one field and the rows found
// under it (the combobox and listbox of WAI-ARIA): typing finds, ↑↓ choose, Enter or a click
// opens, Esc closes and gives the focus back. What there is to find and its order: find-core.mjs.

import { addressRow, candidates, findRows, kindWord, looksLikeAddress, moveChoice } from './find-core.mjs';
import { words } from './words.mjs';

let box = null;
let field = null;
let list = null;
let said = null;
let all = [];
let shown = [];
let chosen = -1;
let back = null;
let pagesNote = '';
// What an address pasted is looked up in: ping (the site's address) and the list of pages.
let pingNow = null;
let listedNow = null;

function make() {
  box = Object.assign(document.createElement('dialog'), { className: 'find-dialog' });
  box.setAttribute('aria-labelledby', 'find-title');
  const title = Object.assign(document.createElement('h2'), { id: 'find-title', className: 'sr-only', textContent: words('common.find.title') });
  field = Object.assign(document.createElement('input'), { type: 'text', id: 'find-field', className: 'find-field', autocomplete: 'off', spellcheck: false, placeholder: words('common.find.label') });
  field.setAttribute('role', 'combobox');
  field.setAttribute('aria-label', words('common.find.label'));
  field.setAttribute('aria-expanded', 'true');
  field.setAttribute('aria-controls', 'find-list');
  field.setAttribute('aria-autocomplete', 'list');
  field.setAttribute('aria-describedby', 'find-help');
  list = Object.assign(document.createElement('ul'), { id: 'find-list', className: 'find-list' });
  list.setAttribute('role', 'listbox');
  list.setAttribute('aria-label', words('common.find.title'));
  said = Object.assign(document.createElement('p'), { className: 'find-said' });
  said.setAttribute('role', 'status');
  const help = Object.assign(document.createElement('p'), { id: 'find-help', className: 'find-help', textContent: words('common.find.help') });
  box.append(title, field, said, list, help);
  field.addEventListener('input', () => draw(0));
  field.addEventListener('keydown', onKey);
  // A click on the shade around the box closes it, as Esc does.
  box.addEventListener('click', (e) => {
    if (e.target === box) box.close();
  });
  box.addEventListener('close', () => {
    if (back && document.contains(back)) back.focus();
    back = null;
  });
  document.body.append(box);
}

function onKey(e) {
  if (e.isComposing || e.keyCode === 229) return;
  // Home and End stay the field's (the caret); ↑↓ choose.
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault();
    choose(moveChoice(chosen, shown.length, e.key));
  } else if (e.key === 'Enter') {
    e.preventDefault();
    if (chosen >= 0) open(shown[chosen]);
  }
}

function choose(i) {
  chosen = i;
  const rows = list.children;
  for (let n = 0; n < rows.length; n += 1) rows[n].setAttribute('aria-selected', String(n === i));
  if (i >= 0 && rows[i]) {
    field.setAttribute('aria-activedescendant', rows[i].id);
    rows[i].scrollIntoView({ block: 'nearest' });
  } else {
    field.removeAttribute('aria-activedescendant');
  }
}

function open(row) {
  if (!row) return;
  box.close();
  const to = new URL(row.href, location.href);
  const same = to.origin === location.origin && to.pathname === location.pathname && to.search === location.search;
  location.href = to.href;
  // The same screen with another mark (posts.html#new from the list): only the mark would change, and
  // the screen reads it as it starts, so it starts again.
  if (same && to.hash !== '') location.reload();
}

function draw(first = 0) {
  // An address of the site pasted opens its page; words find as before.
  const address = looksLikeAddress(field.value);
  const byAddress = address ? addressRow(field.value, pingNow, listedNow) : null;
  shown = byAddress !== null ? [byAddress] : findRows(all, field.value);
  const rows = shown.map((row, i) => {
    const li = Object.assign(document.createElement('li'), { id: `find-row-${i}`, className: 'find-row' });
    li.setAttribute('role', 'option');
    li.append(
      Object.assign(document.createElement('span'), { className: 'find-label', textContent: row.label }),
      Object.assign(document.createElement('span'), { className: 'find-sub', textContent: row.sub ?? '' }),
      Object.assign(document.createElement('span'), { className: 'find-kind', textContent: kindWord(row.kind) }),
    );
    // Not the field's focus: a press opens the row, the field keeps the keys.
    li.addEventListener('mousedown', (e) => e.preventDefault());
    li.addEventListener('click', () => open(row));
    return li;
  });
  list.replaceChildren(...rows);
  const missed = address && byAddress === null && listedNow !== null && shown.length === 0;
  const counted = field.value.trim() === '' ? '' : missed ? words('common.find.address-none') : shown.length === 0 ? words('common.find.none') : words('common.find.count', { count: shown.length });
  said.textContent = [counted, pagesNote].filter(Boolean).join(' ');
  choose(shown.length > 0 ? first : -1);
}

/**
 * Opens the box. `nav` gives what the navigation knows ({ping, answered, screens}); the pages are read
 * each time it opens (another person may have made one), the screens shown before they come.
 */
export async function openFind(nav) {
  if (!box) make();
  if (box.open) {
    field.select();
    return;
  }
  back = document.activeElement instanceof HTMLElement ? document.activeElement : null;
  const { ping, answered, screens, at = null } = nav();
  pingNow = ping;
  listedNow = null;
  all = candidates(ping, answered, screens, null, at);
  pagesNote = words('common.find.loading');
  field.value = '';
  draw();
  box.showModal();
  field.focus();
  let listed = null;
  try {
    const res = await fetch('../api/pages', { cache: 'no-store' });
    listed = await res.json().catch(() => null);
  } catch {
    listed = null;
  }
  const ok = listed?.wge === 1 && listed.ok === true;
  all = candidates(ping, answered, screens, ok ? listed : null, at);
  listedNow = ok ? listed : null;
  pagesNote = ok ? '' : words('common.find.unread');
  // What is typed meanwhile stays, and so does the first row's choice.
  if (box.open) draw();
}
