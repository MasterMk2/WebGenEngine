// Which edition the screen is editing, beside the site's name in the toolbar, and the menu to choose
// another (docs/design/edition-switcher.md): every screen with the navigation (admin-nav.mjs) and the
// page editor (editor.mjs). Without editions ping names none, and nothing is drawn. The list is read
// as the menu opens, never kept: a rename or a new edition shows the next time.

import { editionOf, editionsOf, markOf, serverRoot, shownEditionId, standaloneOf, switchHref } from './edition-core.mjs';
import { words } from './words.mjs';

const STATES = { live: words('nav.edition.live'), preparing: words('nav.edition.preparing'), past: words('nav.edition.past') };
const MARKS = { stopped: words('nav.edition.stopped'), private: words('nav.edition.private'), readOnly: words('nav.edition.read-only') };

const el = (tag, className, text) => Object.assign(document.createElement(tag), { className }, text === undefined ? {} : { textContent: text });

/** The state beside the name, with what else marks it ("公開中・停止中", "準備中・非公開", "過去・閲覧のみ"). */
function stateWords(edition) {
  const mark = markOf(edition);
  const extra = [mark.tone === 'stopped' && MARKS.stopped, mark.private && MARKS.private, mark.readOnly && MARKS.readOnly].filter(Boolean);
  return [STATES[edition.state], ...extra].join(words('nav.edition.separator'));
}

/** An edition's name and its state, as spans (the toolbar's and the menu's rows). */
const nameAndState = (edition, prefix) => [el('span', `${prefix}-name`, edition.label), el('span', `${prefix}-state`, stateWords(edition))];

async function readList(url) {
  try {
    const res = await fetch(url, { cache: 'no-store' });
    return editionsOf(await res.json().catch(() => null));
  } catch {
    return null;
  }
}

/**
 * Draws the edition after $after (an element of the toolbar) for the page's ping. `admin`: the person
 * manages the editions (the menu links to their screen; on a server on its own, the list is theirs
 * alone). `list()`: the page editor's list it came from (its back link's file), where choosing another
 * edition goes from there.
 */
export function drawEditionMenu(ping, { after, admin = false, list = () => null } = {}) {
  const pinged = editionOf(ping);
  const root = serverRoot(location.pathname);
  if (pinged === null || root === null || !after?.parentNode || document.getElementById('edition-switch')) return;
  const standalone = standaloneOf(ping);
  // The list: an admin's on a server on its own (standalone-editions.md §3); behind a front, every
  // editor's (editions.md §6). Others choose none here; the root's editor goes to the live one.
  const listed = !standalone || admin;
  const shownId = shownEditionId(location.pathname, location.hash) ?? pinged.id;
  // The edition shown: ping's, else (theme.html#e=<id> naming another) the list's once read.
  let shown = shownId === pinged.id ? pinged : null;
  const onLive = shown !== null && shown.state === 'live';
  const chooses = listed || !onLive;

  const box = el('span', 'edition-switcher');
  const chip = el(chooses ? 'button' : 'span', 'edition-switch');
  chip.id = 'edition-switch';
  if (chooses) {
    chip.type = 'button';
    chip.setAttribute('popovertarget', 'edition-menu');
  }
  const draw = () => {
    const label = el('span', 'sr-only', words('nav.edition.label'));
    if (shown === null) {
      // Not known yet: its address's name alone.
      chip.dataset.tone = 'unknown';
      chip.replaceChildren(label, el('span', 'edition-switch-name', shownId));
      chip.title = chooses ? words('nav.edition.choose') : '';
      return;
    }
    chip.dataset.tone = markOf(shown).tone;
    chip.replaceChildren(label, ...nameAndState(shown, 'edition-switch'));
    // No {…} in the navigation's words but a count (test.php: a plugin's screen may not take a menu
    // item's name with a bracket after it): the name and the state are joined as the marks are.
    const says = [shown.label, stateWords(shown)].join(words('nav.edition.separator'));
    chip.title = chooses ? `${says}\n${words('nav.edition.choose')}` : says;
  };
  draw();
  box.append(chip);
  after.after(box);
  if (!chooses) return;

  const menu = el('div', 'edition-menu');
  menu.id = 'edition-menu';
  menu.setAttribute('popover', '');
  // A group of links named by its heading (not a menu of menuitems: each row is a plain link).
  menu.setAttribute('role', 'group');
  const head = el('p', 'edition-menu-head', words('nav.edition.menu'));
  head.id = 'edition-menu-head';
  menu.setAttribute('aria-labelledby', head.id);
  const rows = el('ul', 'edition-menu-list');
  const said = el('p', 'edition-menu-said');
  said.setAttribute('role', 'status');
  menu.append(head, said, rows);
  if (admin) {
    const foot = el('p', 'edition-menu-foot');
    foot.append(Object.assign(el('a', 'menu-item', words('nav.edition.manage')), { href: `${root}editor/editions.html` }));
    menu.append(foot);
  }
  box.append(menu);

  const row = (e) => {
    const a = el('a', 'menu-item edition-menu-item');
    a.href = switchHref(location.pathname, e, { standalone, list: list() }) ?? `${root}editor/home.html`;
    a.dataset.tone = markOf(e).tone;
    a.append(...nameAndState(e, 'edition-menu'));
    if (e.id === shownId) {
      a.setAttribute('aria-current', 'true');
      a.append(el('span', 'sr-only', words('nav.edition.current')));
    }
    const li = document.createElement('li');
    li.append(a);
    return li;
  };
  // Without the list: the edition shown, and the live one's editor (the root's goes to it).
  const unlisted = () => {
    rows.replaceChildren(...(shown === null ? [] : [row(shown)]));
    if (!onLive) {
      const li = document.createElement('li');
      li.append(Object.assign(el('a', 'menu-item edition-menu-live', words('nav.edition.open-live')), { href: `${root}editor/home.html` }));
      rows.append(li);
    }
  };

  let reading = null;
  const read = () => {
    reading ??= readList(`${root}api/editions`).then((editions) => {
      reading = null;
      const found = editions?.find((e) => e.id === shownId) ?? null;
      if (found !== null) {
        shown = found;
        draw();
      }
      return editions;
    });
    return reading;
  };
  // Below the chip, inside the window (as the editor's 「その他」).
  const place = () => {
    const r = chip.getBoundingClientRect();
    menu.style.margin = '0';
    menu.style.top = `${Math.round(r.bottom + 4)}px`;
    const width = menu.offsetWidth || 240;
    menu.style.left = `${Math.round(Math.max(8, Math.min(window.innerWidth - width - 8, r.left)))}px`;
  };
  menu.addEventListener('toggle', async (event) => {
    if (event.newState !== 'open') return;
    if (!listed) {
      said.textContent = '';
      unlisted();
      place();
      return;
    }
    said.textContent = words('nav.edition.loading');
    rows.replaceChildren();
    place();
    const editions = await read();
    if (editions === null || editions.length === 0) {
      said.textContent = words('nav.edition.failed');
      unlisted();
    } else {
      said.textContent = '';
      rows.replaceChildren(...editions.map(row));
    }
    place();
  });
  if (shown === null && listed) read();
}
