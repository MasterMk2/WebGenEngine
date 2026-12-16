// A blog post's categories and tags in the editor's right panel, while no block is selected (docs/
// design/taxonomy.md §6.1; editor-ux.md §5, "記事の設定"). Each change is saved at once, as the title
// is. Loaded by editor.mjs only for a post, and only when the server answers /api/terms: a front that
// does not pass this file or that way leaves the editor as it was.

import { MAX_ON_POST, splitTagNames, tagNamed, tagNamesProblem, tagSuggestions, termProblem } from './terms-core.mjs';
import { editionHeaders } from './edition-core.mjs';
import { editionGone } from './session.mjs';
import { words, wordsLang } from './words.mjs';

const langHeader = { 'x-wge-lang': wordsLang() };
const headers = { 'content-type': 'application/json', 'x-wge-request': '1', ...langHeader };

// The API's answer, or a refusal in the same form (network, or a page that is not the API's).
async function call(path, body) {
  try {
    const res = await fetch(`../api${path}`, body === undefined ? { cache: 'no-store', headers: langHeader } : { method: 'POST', cache: 'no-store', headers: { ...headers, ...editionHeaders(`../api${path}`) }, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    // The edition is not at this address any more (session.mjs editionGone): said above the page.
    editionGone(data);
    return data?.wge === 1 ? data : { ok: false, reason: 'blocked' };
  } catch {
    return { ok: false, reason: 'network' };
  }
}

const said = (res, fallback, kind) => termProblem(res.reason, kind) ?? (typeof res.message === 'string' && res.message ? res.message : fallback);

const el = (tag, props = {}, ...children) => {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...children);
  return e;
};

/**
 * The panel for the post `pageId`, which has `initial` ({categories, tags}: ids) when opened, or null
 * when the server does not answer the list. `published()` and `canPublish()` are asked each time it is
 * drawn: a writer may not change a published post's (the server refuses it too). `status(text, kind)`
 * is the editor's line at the bottom.
 */
export async function termsPanel({ pageId, initial, status, published, canPublish }) {
  const listed = await call('/terms');
  if (listed.ok !== true || !Array.isArray(listed.categories) || !Array.isArray(listed.tags)) return null;
  let categories = listed.categories;
  let tags = listed.tags;
  // What the server has (saved) and what is shown (chosen); they differ only while a save is under way.
  let saved = { categories: [...(initial?.categories ?? [])], tags: [...(initial?.tags ?? [])] };
  let chosen = { categories: [...saved.categories], tags: [...saved.tags] };
  let queue = Promise.resolve();

  const root = el('section', { className: 'post-settings' });
  root.setAttribute('aria-labelledby', 'post-settings-title');
  const catGroup = el('fieldset', { className: 'term-group' }, el('legend', { textContent: words('terms.page.categories') }));
  const checks = el('div', { className: 'term-checks' });
  const noCats = el('p', { className: 'note' });
  catGroup.append(checks, noCats);
  const tagGroup = el('fieldset', { className: 'term-group' }, el('legend', { textContent: words('terms.page.tags') }));
  const chips = el('ul', { className: 'term-chips' });
  chips.setAttribute('aria-label', words('terms.panel.tags-aria'));
  const input = el('input', { id: 'post-tag-input', autocomplete: 'off', maxLength: 400, placeholder: words('terms.panel.tag-placeholder') });
  const add = el('button', { type: 'button', textContent: words('terms.page.add') });
  const suggest = el('div', { className: 'term-suggest' });
  const hint = el('p', { className: 'note', id: 'post-tag-hint' });
  hint.setAttribute('aria-live', 'polite');
  input.setAttribute('aria-describedby', 'post-tag-hint');
  tagGroup.append(chips, el('div', { className: 'term-add' }, el('label', { htmlFor: 'post-tag-input', className: 'sr-only', textContent: words('terms.panel.tag-add-label') }), input, add), suggest, hint);
  const note = el('p', { className: 'note term-note' });
  const manage = el('a', { className: 'link needs-publish term-manage', href: 'terms.html', textContent: words('terms.panel.manage') });
  root.append(el('h2', { id: 'post-settings-title', textContent: words('terms.panel.title') }), catGroup, tagGroup, note, el('p', { className: 'term-manage-line' }, manage));

  const locked = () => published() && !canPublish();
  // The boxes are made again only when the categories change, so one being pressed keeps the focus.
  let drawnCategories = null;
  // Whether it was published and locked when last drawn (update()).
  let drawnState = '';

  function draw() {
    const off = locked();
    drawnState = `${off}|${published()}`;
    if (drawnCategories !== categories) {
      drawnCategories = categories;
      checks.replaceChildren(...categories.map((c) => {
        const box = el('input', { type: 'checkbox', value: String(c.id) });
        box.addEventListener('change', () => {
          const next = box.checked ? [...chosen.categories, c.id] : chosen.categories.filter((id) => id !== c.id);
          save({ categories: next, tags: chosen.tags });
        });
        const label = el('label', { className: 'term-check' }, box, el('span', { textContent: c.name }));
        label.style.paddingInlineStart = `${Math.min(c.depth ?? 0, 6) * 1.25}em`;
        return label;
      }));
    }
    for (const box of checks.querySelectorAll('input')) {
      box.checked = chosen.categories.includes(Number(box.value));
      box.disabled = off;
    }
    noCats.hidden = categories.length > 0;
    noCats.textContent = words('terms.panel.no-categories');
    const byId = new Map(tags.map((t) => [t.id, t]));
    chips.replaceChildren(...chosen.tags.filter((id) => byId.has(id)).map((id) => {
      const t = byId.get(id);
      const off2 = el('button', { type: 'button', className: 'term-chip-off', textContent: '×', disabled: off });
      off2.setAttribute('aria-label', words('terms.panel.chip-remove', { name: t.name }));
      off2.title = words('terms.panel.chip-remove-title');
      off2.addEventListener('click', () => {
        // Its button goes with it: the focus stays in the group, on 追加 (the field would open a
        // phone's keyboard).
        add.focus();
        save({ categories: chosen.categories, tags: chosen.tags.filter((x) => x !== id) });
      });
      return el('li', { className: 'term-chip' }, el('span', { textContent: t.name }), off2);
    }));
    if (chosen.tags.length === 0) chips.append(el('li', { className: 'term-chip-none', textContent: words('terms.panel.no-tags') }));
    input.disabled = off;
    add.disabled = off;
    drawSuggestions();
    note.textContent = words(off ? 'terms.panel.note.locked' : published() ? 'terms.panel.note.live' : 'terms.panel.note.draft');
  }

  // Existing tags to add with one press (the touch screens' way, with no typing): those with what is typed.
  function drawSuggestions() {
    const list = locked() ? [] : tagSuggestions(tags, input.value, chosen.tags, 6);
    suggest.replaceChildren(...list.map((t) => {
      const b = el('button', { type: 'button', textContent: words('terms.panel.suggest', { name: t.name }) });
      b.setAttribute('aria-label', words('terms.panel.suggest-aria', { name: t.name }));
      b.addEventListener('click', () => {
        add.focus();
        save({ categories: chosen.categories, tags: [...chosen.tags, t.id] });
      });
      return b;
    }));
    suggest.hidden = list.length === 0;
  }

  // One save at a time, in the order made; each sends the whole of what is chosen then.
  function save(next) {
    chosen = { categories: [...new Set(next.categories)], tags: [...new Set(next.tags)] };
    draw();
    queue = queue.then(async () => {
      const res = await call(`/pages/${pageId}/terms`, chosen);
      if (res.ok) {
        saved = { categories: res.terms.categories, tags: res.terms.tags };
        status(words(published() ? 'terms.panel.saved-live' : 'terms.panel.saved'), 'ok');
        return;
      }
      // What the server has is shown again; a category or tag deleted meanwhile leaves the list too.
      chosen = { categories: [...saved.categories], tags: [...saved.tags] };
      if (res.reason === 'invalid-terms') await reload();
      draw();
      status(said(res, words('terms.panel.save-failed')), 'error');
    });
    return queue;
  }

  async function reload() {
    const again = await call('/terms');
    if (again.ok === true && Array.isArray(again.categories) && Array.isArray(again.tags)) {
      categories = again.categories;
      tags = again.tags;
      const known = new Set([...categories, ...tags].map((t) => t.id));
      saved = { categories: saved.categories.filter((id) => known.has(id)), tags: saved.tags.filter((id) => known.has(id)) };
    }
  }

  // Names typed: those there are added; a new one is made first by those who may, else said.
  async function addTyped() {
    const names = splitTagNames(input.value);
    hint.textContent = '';
    if (names.length === 0) {
      // The status line's last words (「…を保存しました」) are not about this: they go.
      status('');
      hint.textContent = tagNamesProblem(input.value);
      return;
    }
    const ids = [...chosen.tags];
    const missing = [];
    add.disabled = true;
    try {
      for (const name of names) {
        let found = tagNamed(tags, name);
        if (!found && canPublish()) {
          const made = await call('/terms', { kind: 'tag', name });
          if (made.ok) {
            found = { ...made.term, posts: 0, published: 0 };
            tags = [...tags, found];
          } else if (made.reason === 'name-taken') {
            await reload();
            found = tagNamed(tags, name);
          } else {
            hint.textContent = said(made, words('terms.panel.tag-create-failed', { name }), 'tag');
            return;
          }
        }
        if (!found) missing.push(name);
        else if (!ids.includes(found.id)) ids.push(found.id);
      }
    } finally {
      add.disabled = locked();
    }
    if (ids.length > MAX_ON_POST.tag) {
      hint.textContent = words('terms.panel.too-many-tags', { max: MAX_ON_POST.tag });
      return;
    }
    input.value = '';
    if (missing.length > 0) {
      const namesText = missing.map((n) => words('terms.panel.tag-quote', { name: n })).join(words('terms.panel.tag-separator'));
      hint.textContent = words(missing.length === 1 ? 'terms.panel.missing-tags-one' : 'terms.panel.missing-tags-many', { names: namesText });
    }
    if (ids.length !== chosen.tags.length) await save({ categories: chosen.categories, tags: ids });
    else drawSuggestions();
  }

  add.addEventListener('click', addTyped);
  input.addEventListener('keydown', (e) => {
    // Enter adds; while a Japanese word is being made (IME), Enter is the IME's.
    if (e.key === 'Enter' && !e.isComposing) {
      e.preventDefault();
      addTyped();
    }
  });
  input.addEventListener('input', drawSuggestions);
  draw();
  return {
    element: root,
    /** Drawn again when whether it is published has changed (publishing, taking it back); else left. */
    update: () => {
      if (`${locked()}|${published()}` !== drawnState) draw();
    },
  };
}
