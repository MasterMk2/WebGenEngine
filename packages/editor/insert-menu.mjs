// The insert menu drawn in groups with a field to narrow it down (docs/design/patterns.md §2). Which
// group and what matches is insert-core.mjs; the editor gives the items that may go where the new block
// goes, each with what choosing it does (`run`). Where few may go (a table, a list, a form) the menu is
// the plain list it was, and editor.mjs's own keys move in it (role "menu").

import { menuSections } from './insert-core.mjs';
import { words } from './words.mjs';

function el(tag, props = {}, children = []) {
  const node = Object.assign(document.createElement(tag), props);
  node.append(...children);
  return node;
}

function itemButton(item, role) {
  const b = el('button', { type: 'button', className: 'insert-item', textContent: item.label });
  if (role) b.setAttribute('role', role);
  b.addEventListener('click', () => item.run());
  return b;
}

// Whether a key is one letter typed (not a shortcut, nor a word being converted).
const typed = (e) => e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey && !e.isComposing && e.keyCode !== 229;

/** Draws the menu for `items` ({ key, name, label, keywords?, run }) in `menu`. */
export function fillMenu(menu, items) {
  menu.replaceChildren();
  const start = menuSections(items);
  if (start.flat) {
    menu.setAttribute('role', 'menu');
    menu.setAttribute('aria-label', words('insert.menu.flat-label'));
    menu.append(...start.sections[0].items.map((item) => itemButton(item, 'menuitem')));
    return;
  }
  menu.setAttribute('role', 'dialog');
  menu.setAttribute('aria-label', words('insert.menu.label'));
  const filter = el('input', { type: 'search', className: 'insert-filter', placeholder: words('insert.filter.placeholder'), autocomplete: 'off', spellcheck: false });
  filter.setAttribute('aria-label', words('insert.filter.label'));
  const head = el('div', { className: 'insert-head' }, [filter]);
  const list = el('div', { className: 'insert-list' });
  const empty = el('p', { className: 'insert-empty', hidden: true });
  const count = el('p', { className: 'sr-only' });
  count.setAttribute('aria-live', 'polite');
  const buttons = () => [...list.querySelectorAll('button')];

  function draw() {
    const { sections, shown } = menuSections(items, filter.value);
    list.replaceChildren(...sections.map((s) => {
      const id = `insert-group-${s.id}`;
      const group = el('div', { className: 'insert-section' }, [el('div', { className: 'insert-group', id, textContent: s.label }), ...s.items.map((item) => itemButton(item))]);
      group.setAttribute('role', 'group');
      group.setAttribute('aria-labelledby', id);
      return group;
    }));
    empty.hidden = shown > 0;
    empty.textContent = shown > 0 ? '' : words('insert.empty', { query: filter.value.trim() });
    count.textContent = filter.value.trim() === '' ? '' : words('insert.count', { count: shown });
  }

  filter.addEventListener('input', draw);
  filter.addEventListener('keydown', (e) => {
    if (e.isComposing || e.keyCode === 229) {
      // Esc and Enter while converting belong to the input method, not to the menu.
      e.stopPropagation();
      return;
    }
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      buttons()[0]?.focus();
    } else if (e.key === 'Enter') {
      // The first item shown, as a palette of commands does.
      e.preventDefault();
      buttons()[0]?.click();
    } else if (e.key === 'Escape' && filter.value !== '') {
      // The first Esc empties the field; the next one closes the menu.
      e.preventDefault();
      e.stopPropagation();
      filter.value = '';
      draw();
    }
  });
  list.addEventListener('keydown', (e) => {
    const all = buttons();
    const i = all.indexOf(document.activeElement);
    if (i < 0) return;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      if (e.key === 'ArrowUp' && i === 0) filter.focus();
      else all[Math.min(all.length - 1, i + (e.key === 'ArrowDown' ? 1 : -1))].focus();
    } else if (e.key === 'Home' || e.key === 'End') {
      e.preventDefault();
      all[e.key === 'Home' ? 0 : all.length - 1].focus();
    } else if (typed(e) && e.key !== ' ') {
      // Typing on an item narrows the menu down, as typing in the field does.
      e.preventDefault();
      filter.focus();
      filter.value += e.key;
      draw();
    }
  });
  menu.append(head, list, empty, count);
  draw();
}

/** Where the keyboard starts when the menu opens: in the field, unless the screen's keyboard would cover the menu (a touch screen). */
export function focusStart(menu) {
  const filter = menu.querySelector('.insert-filter');
  const coarse = globalThis.matchMedia?.('(pointer: coarse)').matches ?? false;
  (filter && !coarse ? filter : menu.querySelector('button'))?.focus();
}
