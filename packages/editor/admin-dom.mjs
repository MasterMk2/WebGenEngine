// Small DOM helpers of the screens that manage the editions (editions.html, theme.html, types.html;
// docs/design/editions.md §8): an element with its properties and children, a status line, and a
// field with its label above and a note under it that says its hint or what is wrong. And the note at
// the top of a weighty action's panel or question (wording.md §3.15), on every screen that has one.

import { words } from './words.mjs';

/** A status line's words, and its kind ("ok", "error", "warn" or ""). */
export function status(el, words, kind = '') {
  el.replaceChildren(words);
  el.className = `posts-status ${kind}`;
}

/** An element with its class and its words. */
export const text = (tag, className, content) => {
  const el = document.createElement(tag);
  if (className) el.className = className;
  el.textContent = content;
  return el;
};

/** An element with its properties (booleans and value as properties, on… as listeners) and children. */
export function h(tag, props = {}, ...children) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(props)) {
    if (v === null || v === undefined) continue;
    if (k === 'class') el.className = v;
    else if (k === 'text') el.textContent = v;
    else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
    else if (typeof v === 'boolean' || k === 'value') el[k] = v;
    else el.setAttribute(k, v);
  }
  el.append(...children.flat().filter((c) => c !== null && c !== undefined && c !== false));
  return el;
}

/**
 * What a weighty action reaches, and how it is taken back: at the top of its panel, or of the question
 * asked before it (docs/design/wording.md §3.15). $id: for the question's aria-describedby.
 */
export function impactNote({ affects, undo }, id = null) {
  return h('dl', { class: 'impact', id },
    h('div', {}, h('dt', { text: words('common.major.affects') }), h('dd', { text: affects })),
    h('div', {}, h('dt', { text: words('common.major.undo') }), h('dd', { text: undo })));
}

let made = 0;
/** A new id for an element of the page. */
export const newId = (prefix = 'f') => `${prefix}${++made}`;

/** A field: its label above, the input, a note under it that says its hint or what is wrong. */
export function field(label, input, hint = '') {
  const id = newId();
  input.id = id;
  const note = h('p', { class: 'posts-hint', id: `${id}-note`, text: hint });
  input.setAttribute('aria-describedby', note.id);
  return { el: h('div', { class: 'form-field' }, h('label', { for: id, text: label }), input, note), input, note };
}

/** A field's note says what is wrong with it, or its hint again. */
export function fieldNote(input, note, problem) {
  note.dataset.hint ??= note.textContent;
  note.textContent = problem ?? note.dataset.hint;
  note.classList.toggle('problem', problem !== null);
  if (input) input.setAttribute('aria-invalid', String(problem !== null));
}
