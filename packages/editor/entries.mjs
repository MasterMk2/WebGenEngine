// Things of the site's data types (docs/design/data.md §5): a list for each type in the list of
// pages (posts.html), and the form that edits one thing (posts.html#e=<id>). A thing is saved,
// published and taken back as a page is, through the same API; its content is checked here by the
// rules the server checks it by (data-core.mjs). The front in front of the server passes only
// index.html and posts.html, so the form is a view of posts.html.

import { asFormReads, checkEntry, decode, decodeTr, encode, entryId, firstMissing, keyExample, maxSideOf, mergeFields, randomKey, readKey, readValue, unknownFields } from './data-core.mjs';
import { editionHeaders } from './edition-core.mjs';
import { base64Of, IMAGE_MAX, imageForUpload, uploadName } from './media.mjs';
import { LANG_NAMES, LANG_WORDS } from './posts-core.mjs';
import { words } from './words.mjs';

const $ = (id) => document.getElementById(id);
const SAVE_DELAY = 800;
const INT_MAX = 1_000_000_000;
const length = (s) => [...s].length;
const NO_TITLE = words('entry.no-title');

/**
 * @param {object} deps from posts.mjs
 * @param {(path: string, body?: object) => Promise<object>} deps.call the API
 * @param {(res: object, fallback: string) => string} deps.said the server's words, or the fallback
 * @param {(text: string, label: string, className: string, run: () => Promise<void>) => HTMLButtonElement} deps.rowButton
 * @param {() => Promise<boolean>} deps.refresh reads the lists again
 * @param {(text: string, kind?: string, action?: object) => void} deps.status the line under the form
 * @param {() => Set<string>} deps.taken the ids in use
 * @param {string[]} [deps.langs] the site's languages, the main one first (i18n.md §6); none for a
 *   site in one language, whose things have no translations
 * @param {object|null} [deps.media] media-library.mjs, to choose a picture uploaded before (media.md);
 *   none where it could not be loaded
 * @param {object|null} [deps.schedules] operations-ui.mjs scheduleInEntries(): 「日時を指定して公開」 for
 *   the thing shown (operations.md §2.3): show(thing or null), draw(), afterPublish(); none where the
 *   screen has none
 * @param {object|null} [deps.reviews] review.mjs entryReview(): a writer's 「公開を依頼」 for the thing
 *   shown and the line about its request (review.md §5): show(thing or null), saved(), published(),
 *   refused(res); none where review.mjs could not be loaded
 */
export function createEntries(types, deps) {
  const byId = new Map(types.map((t) => [t.id, t]));
  // The languages a thing's translated fields are written in besides the main one.
  const others = (deps.langs ?? []).slice(1);
  const translated = (type) => (others.length > 0 ? type.fields.filter((f) => f.translate === true) : []);
  const typeOf = (id) => {
    const m = /^data-([a-z][a-z0-9]{0,15})-(.+)$/.exec(id);
    const type = m ? byId.get(m[1]) : undefined;
    return type && entryId(type.id, m[2]) === id ? { type, key: m[2] } : null;
  };

  // ---------------------------------------------------------------- the lists

  // Type switcher tabs + active type panel (docs/design/admin-ia-redesign.md): only one data type's
  // entries are listed at a time, with search, state filter and a create dialog so the list stays
  // compact and immediately scannable.
  const TYPE_KEY = 'wge-data-type';
  const sections = new Map();
  let tabBar = null;
  const tabButtons = new Map();
  let activeTypeId = types[0]?.id ?? null;
  let lastEntries = [];

  function pickInitialType() {
    const m = /^#t=([a-z][a-z0-9]{0,15})$/.exec(typeof location === 'object' ? String(location.hash ?? '') : '');
    if (m && byId.has(m[1])) return m[1];
    try {
      const saved = typeof sessionStorage === 'object' ? sessionStorage.getItem(TYPE_KEY) : null;
      if (saved && byId.has(saved)) return saved;
    } catch {}
    return types[0]?.id ?? null;
  }

  function setActiveType(typeId, pushHash = false) {
    if (!byId.has(typeId)) return;
    activeTypeId = typeId;
    try {
      if (typeof sessionStorage === 'object') sessionStorage.setItem(TYPE_KEY, typeId);
    } catch {}
    for (const [id, btn] of tabButtons) {
      btn.setAttribute('aria-selected', String(id === activeTypeId));
    }
    for (const [id, ui] of sections) {
      ui.section.hidden = id !== activeTypeId;
    }
    if (pushHash && typeof history === 'object' && typeof location === 'object') {
      history.replaceState(null, '', `${location.pathname}${location.search}#t=${typeId}`);
    }
  }

  function ensureTabs(box) {
    if (tabBar || types.length <= 1) return;
    tabBar = document.createElement('div');
    tabBar.className = 'type-tabs';
    tabBar.setAttribute('role', 'tablist');
    tabBar.setAttribute('aria-label', words('entry.tabs.label'));
    for (const type of types) {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'type-tab';
      btn.setAttribute('role', 'tab');
      btn.setAttribute('aria-controls', `type-panel-${type.id}`);
      btn.setAttribute('aria-selected', String(type.id === activeTypeId));
      btn.addEventListener('click', () => setActiveType(type.id, true));
      tabButtons.set(type.id, btn);
      tabBar.append(btn);
    }
    box.append(tabBar);
  }

  function renderLists(entries) {
    lastEntries = entries;
    const box = $('types');
    box.hidden = false;
    if (!activeTypeId || !byId.has(activeTypeId)) activeTypeId = pickInitialType();
    ensureTabs(box);
    for (const type of types) {
      if (!sections.has(type.id)) {
        sections.set(type.id, typeSection(type));
        box.append(sections.get(type.id).section);
      }
      const ofType = entries.filter((e) => e.type === type.id);
      const tabBtn = tabButtons.get(type.id);
      if (tabBtn) tabBtn.textContent = words('entry.list.heading', { type: type.label, count: ofType.length });
      fillSection(sections.get(type.id), type, ofType);
    }
    setActiveType(activeTypeId, false);
  }

  function typeSection(type) {
    const section = document.createElement('section');
    section.className = 'type-section';
    section.id = `type-panel-${type.id}`;
    section.setAttribute('aria-labelledby', `type-${type.id}-title`);
    if (types.length > 1) section.setAttribute('role', 'tabpanel');

    const head = document.createElement('div');
    head.className = 'screen-head';
    const heading = document.createElement('h2');
    heading.id = `type-${type.id}-title`;
    const openAdd = document.createElement('button');
    openAdd.type = 'button';
    openAdd.className = 'primary';
    openAdd.textContent = words('entry.new.open', { type: type.label });
    head.append(heading, openAdd);

    const controls = document.createElement('div');
    controls.className = 'list-controls';
    const searchWrap = document.createElement('div');
    searchWrap.className = 'list-search';
    const searchId = `search-${type.id}`;
    const searchLabel = label(searchId, words('entry.search.label'));
    searchLabel.className = 'sr-only';
    const searchInput = input(searchId, 'search');
    searchInput.placeholder = words('entry.search.placeholder', { type: type.label });
    searchWrap.append(searchLabel, searchInput);

    const stateWrap = document.createElement('div');
    stateWrap.className = 'list-filter-group';
    const stateId = `state-${type.id}`;
    const stateSelect = document.createElement('select');
    stateSelect.id = stateId;
    for (const [val, key] of [['all', 'entry.filter.all'], ['published', 'entry.state.published'], ['draft', 'entry.state.draft']]) {
      const opt = document.createElement('option');
      opt.value = val;
      opt.textContent = words(key);
      stateSelect.append(opt);
    }
    stateWrap.append(label(stateId, words('entry.filter.state')), stateSelect);

    const countEl = document.createElement('span');
    countEl.className = 'post-meta list-count';
    countEl.setAttribute('aria-live', 'polite');
    controls.append(searchWrap, stateWrap, countEl);

    const list = document.createElement('ul');
    list.className = 'post-list';
    const hint = document.createElement('p');
    hint.className = 'posts-hint';
    hint.textContent = words('entry.list.hint', { type: type.label });

    const { dialog, showKey, openDialog } = newDialog(type);
    openAdd.addEventListener('click', openDialog);

    const redraw = () => fillSection(ui, type, lastEntries.filter((e) => e.type === type.id));
    searchInput.addEventListener('input', redraw);
    stateSelect.addEventListener('change', redraw);

    section.append(head, controls, list, hint, dialog);
    const ui = { section, heading, list, showKey, searchInput, stateSelect, countEl };
    return ui;
  }

  function foldQuery(s) {
    return String(s ?? '').normalize('NFKC').toLowerCase().replace(/[ァ-ヶ]/g, (c) => String.fromCharCode(c.charCodeAt(0) - 0x60));
  }

  function fillSection({ heading, list, showKey, searchInput, stateSelect, countEl }, type, entries) {
    showKey();
    heading.textContent = words('entry.list.heading', { type: type.label, count: entries.length });
    const q = foldQuery(searchInput.value).trim();
    const st = stateSelect.value;
    const terms = q ? q.split(/\s+/) : [];
    const shown = entries.filter((e) => {
      if (st === 'published' && !e.published) return false;
      if (st === 'draft' && e.published) return false;
      if (terms.length > 0) {
        const hay = foldQuery(`${e.title ?? ''} ${e.key ?? ''}`);
        for (const t of terms) if (!hay.includes(t)) return false;
      }
      return true;
    });
    const filtered = terms.length > 0 || st !== 'all';
    countEl.textContent = entries.length > 0 ? words('entry.filter.count', { count: shown.length }) : '';
    list.replaceChildren();
    if (shown.length === 0) {
      const li = document.createElement('li');
      li.className = 'empty';
      if (entries.length === 0) {
        li.textContent = words('entry.list.empty', { type: type.label, field: titleField(type).label });
      } else if (filtered) {
        li.append(words('entry.filter.none'), ' ', deps.rowButton(words('entry.filter.clear'), words('entry.filter.clear'), '', async () => {
          searchInput.value = '';
          stateSelect.value = 'all';
          fillSection({ heading, list, showKey, searchInput, stateSelect, countEl }, type, entries);
          searchInput.focus();
        }));
      }
      list.append(li);
      return;
    }
    for (const e of shown) list.append(entryRow(type, e));
  }

  function entryRow(type, e) {
    const li = document.createElement('li');
    const a = document.createElement('a');
    a.href = `#e=${e.id}`;
    a.textContent = e.title || NO_TITLE;
    const side = document.createElement('span');
    side.className = 'post-side';
    const key = document.createElement('code');
    key.className = 'post-path';
    key.textContent = `#${e.key}`;
    const meta = document.createElement('span');
    meta.className = 'post-meta';
    meta.textContent = e.published ? words('entry.state.published') : words('entry.state.draft');
    side.append(key, meta);
    // A translated field written in the main language and not in another (i18n.md §6), in words.
    for (const lang of others) {
      if (!Array.isArray(e.untranslated) || !e.untranslated.includes(lang)) continue;
      const mark = document.createElement('span');
      mark.className = 'post-stale';
      mark.textContent = missingWords(lang);
      side.append(mark);
    }
    const name = e.title || NO_TITLE;
    if (!e.published) side.append(deps.rowButton(words('entry.row.delete'), words('entry.row.delete-label', { name }), 'danger needs-publish', () => remove(type, e)));
    else side.append(deps.rowButton(words('entry.row.unpublish'), words('entry.row.unpublish-label', { name }), 'needs-publish', () => unpublish(type, e)));
    li.append(a, side);
    if (e.published) li.classList.add('live');
    return li;
  }

  const titleField = (type) => type.fields.find((f) => f.name === type.title);

  // Create dialog for a new entry of `type`.
  function newDialog(type) {
    const dialog = document.createElement('dialog');
    dialog.className = 'create-dialog';
    dialog.setAttribute('aria-labelledby', `new-${type.id}-heading`);
    const formEl = document.createElement('form');
    formEl.className = 'create-form';
    formEl.setAttribute('novalidate', '');
    const tf = titleField(type);
    const titleHeading = document.createElement('h2');
    titleHeading.id = `new-${type.id}-heading`;
    titleHeading.textContent = words('entry.new.dialog-title', { type: type.label });
    const titleId = `new-${type.id}-title`;
    const keyId = `new-${type.id}-key`;
    const hintId = `new-${type.id}-hint`;
    const titleInput = input(titleId, 'text');
    const fTitle = document.createElement('div');
    fTitle.className = 'create-field';
    fTitle.append(label(titleId, tf.label), titleInput);

    const keyInput = input(keyId, 'text');
    keyInput.spellcheck = false;
    keyInput.autocapitalize = 'off';
    keyInput.setAttribute('aria-describedby', hintId);
    const hint = document.createElement('p');
    hint.className = 'posts-hint address-check';
    hint.id = hintId;
    hint.setAttribute('aria-live', 'polite');
    const fKey = document.createElement('div');
    fKey.className = 'create-field';
    fKey.append(label(keyId, words('entry.new.key')), keyInput, hint);

    const dialogStatus = document.createElement('p');
    dialogStatus.className = 'posts-status';
    dialogStatus.setAttribute('role', 'status');
    dialogStatus.setAttribute('aria-live', 'polite');

    const add = document.createElement('button');
    add.type = 'submit';
    add.className = 'primary';
    add.textContent = words('entry.new.add');
    const cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.textContent = words('common.cancel');
    cancel.addEventListener('click', () => {
      if (typeof dialog.close === 'function' && dialog.open) dialog.close();
      else dialog.hidden = true;
    });
    const actions = document.createElement('div');
    actions.className = 'create-actions';
    actions.append(add, cancel);

    formEl.append(titleHeading, fTitle, fKey, dialogStatus, actions);
    dialog.append(formEl);

    const showKey = () => {
      const taken = deps.taken();
      const example = keyExample(type.id, taken);
      keyInput.placeholder = words('entry.new.example', { example });
      const { key, problem } = readKey(type.id, keyInput.value, taken);
      hint.classList.toggle('problem', problem !== null);
      keyInput.setAttribute('aria-invalid', String(problem !== null));
      if (problem !== null) hint.textContent = problem;
      else if (key !== null) hint.textContent = words('entry.new.key-is', { key });
      else hint.textContent = words('entry.new.key-hint');
    };
    keyInput.addEventListener('input', showKey);
    showKey();

    const openDialog = () => {
      dialogStatus.textContent = '';
      dialogStatus.className = 'posts-status';
      showKey();
      if (typeof dialog.showModal === 'function') {
        if (!dialog.open) dialog.showModal();
      } else {
        dialog.hidden = false;
      }
      titleInput.focus();
    };

    formEl.addEventListener('submit', async (event) => {
      event.preventDefault();
      add.disabled = true;
      try {
        const ok = await create(type, titleInput.value, keyInput.value, keyInput, dialogStatus);
        if (ok) {
          titleInput.value = '';
          keyInput.value = '';
          if (typeof dialog.close === 'function' && dialog.open) dialog.close();
          else dialog.hidden = true;
        }
      } finally {
        add.disabled = false;
        showKey();
      }
    });
    return { dialog, showKey, openDialog };
  }

  async function create(type, titleText, keyText, keyInput, errEl = null) {
    const say = (msg) => {
      if (errEl) {
        errEl.textContent = msg;
        errEl.className = 'posts-status error';
      } else {
        deps.status(msg, 'error');
      }
    };
    const title = String(titleText ?? '').trim();
    const tf = titleField(type);
    const read = readKey(type.id, keyText, deps.taken());
    const key = read.problem === null && read.key === null ? randomKey() : read.key;
    if (title === '') {
      say(words('entry.new.enter', { field: tf.label }));
      return false;
    }
    if (read.problem !== null) {
      say(words('entry.new.key-problem', { problem: read.problem }));
      keyInput.focus();
      return false;
    }
    const id = entryId(type.id, key);
    const source = encode(type, { [type.title]: title });
    const problem = checkEntry(type, source);
    if (problem) {
      say(words('entry.new.too-long', { field: tf.label, max: tf.max }));
      return false;
    }
    if (deps.taken().has(id)) {
      say(words('entry.new.key-taken', { key }));
      keyInput.focus();
      return false;
    }
    const res = await deps.call(`/pages/${id}/load`, { initialSource: source, create: true });
    if (!res.ok) {
      say(res.reason === 'exists' ? words('entry.new.key-taken', { key }) : deps.said(res, words('entry.new.failed')));
      return false;
    }
    location.hash = `#e=${id}`;
    return true;
  }

  // Deleting can be undone from the list of deleted things, so it asks nothing first.
  async function remove(type, e) {
    const name = e.title || NO_TITLE;
    const res = await deps.call(`/pages/${e.id}/delete`, {});
    await deps.refresh();
    if (res.ok) deps.status(words('entry.delete.done', { name }), '', { label: words('entry.undo'), run: () => restore(e) });
    else deps.status(res.reason === 'published' ? words('entry.delete.published', { type: type.label }) : deps.said(res, words('entry.delete.failed')), 'error');
  }

  async function restore(e) {
    const res = await deps.call(`/pages/${e.id}/restore`, {});
    await deps.refresh();
    deps.status(res.ok ? words('entry.restore.done', { name: e.title || NO_TITLE }) : deps.said(res, words('entry.restore.failed')), res.ok ? '' : 'error');
  }

  // It leaves the pages at once, so it asks first. The draft stays.
  async function unpublish(type, e) {
    const name = e.title || NO_TITLE;
    if (!window.confirm(words('entry.unpublish.ask', { name, type: type.label }))) return false;
    const versions = await deps.call(`/pages/${e.id}/versions`);
    const live = versions.ok ? versions.versions.find((v) => v.live) : undefined;
    if (!live) {
      await deps.refresh();
      deps.status(versions.ok ? words('entry.unpublish.already') : deps.said(versions, words('entry.unpublish.failed')), versions.ok ? '' : 'error');
      return false;
    }
    const res = await deps.call(`/pages/${e.id}/undo-publish`, { versionId: live.id, unpublish: true });
    await deps.refresh();
    if (res.ok) deps.status(words('entry.unpublish.done', { name }));
    else deps.status(res.reason === 'not-live' ? words('entry.unpublish.not-live') : deps.said(res, words('entry.unpublish.failed')), 'error');
    return res.ok;
  }

  // ---------------------------------------------------------------- the form of one thing

  const form = {
    id: null,
    type: null,
    key: null,
    revision: 0,
    live: false,
    changed: false,
    timer: null,
    // The save running now, so the next waits for it (and publishing waits for both).
    chain: Promise.resolve(),
    savedSource: null,
    // The list's own title, given back when the form closes.
    listTitle: null,
    // The things a ref may point to (GET /api/pages' entries), or null when they could not be read.
    targets: [],
    // Whether the form holds the thing `id` as read: only then is anything of it saved or published.
    ready: false,
    // Whether this form has saved the thing: what the save line says when nothing waits.
    savedHere: false,
  };
  // Counts the opening of things: a thing read after another was opened leaves the form alone.
  let opening = 0;

  // The line under the form, with a button when there is something to do next (予約を取り消す).
  function entryStatus(text, kind = '', action = null) {
    const el = $('entry-status');
    el.textContent = text;
    el.className = `posts-status ${kind}`;
    if (action) {
      const button = document.createElement('button');
      button.type = 'button';
      button.textContent = action.label;
      button.addEventListener('click', action.run, { once: true });
      el.append(' ', button);
    }
  }

  function saveState(text, kind = '') {
    const el = $('entry-save');
    el.textContent = text;
    el.className = `save-state ${kind}`;
  }

  function showState() {
    $('entry-state').textContent = !form.live ? words('entry.form.draft') : form.changed ? words('entry.form.changed') : words('entry.state.published');
    $('entry-state').classList.toggle('live', form.live);
    $('entry-unpublish').hidden = !form.live;
    $('entry-publish').textContent = form.live ? words('entry.form.publish-changes') : words('entry.form.publish');
    $('entry-publish').disabled = form.live && !form.changed;
  }

  async function open(id) {
    const ticket = ++opening;
    const of = typeOf(id);
    if (of) setActiveType(of.type.id, false);
    // A change of the last thing not saved yet goes to that thing first: another thing may be opened
    // from the address with no list between (close() does the same on the way to the list).
    await flushAll(ticket);
    if (ticket !== opening) return;
    // Until this thing is read, the form holds nothing of it nor of the last one: no fields to write
    // in, no buttons, no version to save by. (It used to show the last thing's fields, and what was
    // written there was sent to this thing with the last one's content and version.)
    clearTimeout(form.timer);
    Object.assign(form, { id: null, ready: false, timer: null, revision: 0, savedSource: null, live: false, changed: false, savedHere: false });
    deps.schedules?.show(null);
    deps.reviews?.show(null);
    form.listTitle ??= document.title;
    $('posts').hidden = true;
    $('entry').hidden = false;
    $('entry-fields').replaceChildren();
    $('entry-actions').hidden = true;
    $('entry-key').textContent = '';
    entryStatus('');
    saveState('');
    if (!of) {
      $('entry-title').textContent = words('entry.form.not-found-title');
      entryStatus(words('entry.form.not-found'), 'error');
      return;
    }
    $('entry-title').textContent = of.type.label;
    entryStatus(words('entry.form.loading'));
    // Read as it is: without "create" the server makes nothing, so the content given is never kept.
    const res = await deps.call(`/pages/${id}/load`, { initialSource: encode(of.type, {}) });
    if (ticket !== opening) return;
    if (!res.ok) {
      const why = {
        deleted: words('entry.form.deleted'),
        'not-loaded': words('entry.form.not-found'),
      }[res.reason];
      entryStatus(why ?? deps.said(res, words('entry.form.load-failed')), 'error');
      return;
    }
    // What its refs may point to, as they are now (another person may have just added one).
    let targets = [];
    if (of.type.fields.some((f) => f.type === 'ref')) {
      const listed = await deps.call('/pages');
      if (ticket !== opening) return;
      targets = listed.ok && Array.isArray(listed.entries) ? listed.entries : null;
    }
    Object.assign(form, { id, type: of.type, key: of.key, targets, revision: res.draft.revision, savedSource: res.draft.source, live: res.published !== null, changed: res.unpublishedChanges });
    fill(decode(res.draft.source) ?? {}, decodeTr(res.draft.source));
    form.ready = true;
    entryStatus('');
    $('entry-actions').hidden = false;
    showState();
    document.title = words('entry.form.doc-title', { type: of.type.label, title: titleNow() });
    // Publishing at a set time (operations.md §2.3), as the editor's: the draft saved, at its revision.
    deps.schedules?.show({ id, revision: () => form.revision, ready: () => scheduleReady(id), status: entryStatus });
    // A writer's request to publish it (review.md §5): asked for as saved, with the fields 「公開」 needs.
    deps.reviews?.show({ id, source: () => form.savedSource, ready: () => askReady(id), status: entryStatus, missing: (name) => missingField(name, 'request') });
  }

  // Before a request to publish is sent: what is written saved, and checked as 「公開」 checks it, its
  // required fields too (the server checks them again, review.md §4.7). The draft's revision, or null
  // when it may not be asked for, said under the form; a required field empty is only named ({ missing }):
  // the request's window is still open, so a field behind it cannot take the focus, and the window has it
  // said and focused once closed (missing()), as when the server finds it empty.
  async function askReady(id) {
    await flush();
    if (!form.ready || form.id !== id) return null;
    const source = check();
    if (source === null) {
      entryStatus(words('entry.request.invalid'), 'error');
      return null;
    }
    // Compared by what the form shows, as before scheduling: the version asked for is what is seen.
    if (source !== form.savedSource && source !== asFormReads(form.type, form.savedSource, others)) {
      entryStatus(words('entry.request.unsaved'), 'error');
      return null;
    }
    const missing = firstMissing(form.type, form.savedSource);
    if (missing !== null) return { missing };
    return form.revision;
  }

  // Before 「日時を指定して公開」 sends: what is written saved, and checked as 「公開」 checks it. Null
  // when it may be scheduled, else why not (said in the dialog).
  async function scheduleReady(id) {
    await flush();
    if (!form.ready || form.id !== id) return words('entry.schedule.changed');
    const source = check();
    if (source === null) return words('entry.schedule.invalid');
    // Compared by what the form shows: one made through the API may be written otherwise than the form
    // writes it, and is scheduled as it is saved (「公開」 does not compare them at all).
    if (source !== form.savedSource && source !== asFormReads(form.type, form.savedSource, others)) return words('entry.schedule.unsaved');
    const missing = firstMissing(form.type, form.savedSource);
    if (missing !== null) {
      const field = form.type.fields.find((f) => f.name === missing);
      return words('entry.schedule.missing', { field: field?.label ?? missing });
    }
    return null;
  }

  const titleNow = () => {
    const v = valueOf(form.type.fields.find((f) => f.name === form.type.title));
    return typeof v === 'string' && v !== '' ? v : NO_TITLE;
  };

  // `tr` is the thing's translations by language (i18n.md §6), each under its field.
  function fill(values, tr = {}) {
    const box = $('entry-fields');
    box.replaceChildren();
    $('entry-title').textContent = words('entry.form.title', { type: form.type.label, title: values[form.type.title] || NO_TITLE });
    $('entry-key').textContent = `#${form.key}`;
    if (translated(form.type).length > 0) {
      const note = document.createElement('p');
      note.className = 'posts-hint';
      const main = LANG_WORDS[deps.langs[0]] ?? deps.langs[0];
      note.textContent = [...others.map((l) => words('entry.tr.where', { name: LANG_NAMES[l] ?? l, lang: LANG_WORDS[l] ?? l })), words('entry.tr.empty', { main })].join(words('entry.tr.separator'));
      box.append(note);
    }
    // Values of fields the type no longer has (site-settings.md §6.2.2): named, never shown; nothing is sent.
    const unknown = unknownFields(form.type, form.savedSource ?? '');
    if (unknown.length > 0) {
      const note = document.createElement('p');
      note.className = 'posts-hint entry-unknown';
      note.textContent = words('entry.form.unknown', { fields: unknown.join(words('common.list.separator')) });
      box.append(note);
    }
    for (const field of form.type.fields) box.append(fieldRow(field, values[field.name], tr));
    for (const field of form.type.fields) if (field.type === 'ref') showTarget(field);
  }

  const fieldId = (field) => `f-${field.name}`;
  const trId = (field, lang) => `f-${field.name}-tr-${lang}`;

  function fieldRow(field, value, tr = {}) {
    const row = document.createElement('div');
    row.className = 'entry-field';
    const id = fieldId(field);
    const l = field.type === 'image' ? groupLabel(`${id}-label`, field.label) : label(id, field.label);
    if (field.required || field.name === form.type.title) {
      const req = document.createElement('span');
      req.className = 'entry-required';
      req.textContent = words('entry.form.required');
      l.append(' ', req);
    }
    row.append(l);
    const described = [];
    let control;
    if (field.type === 'image') {
      control = imageControl(field, typeof value === 'string' ? value : '');
      control.setAttribute('role', 'group');
      control.setAttribute('aria-labelledby', `${id}-label`);
    } else if (field.type === 'choice') {
      control = document.createElement('select');
      control.id = id;
      const none = document.createElement('option');
      none.value = '';
      none.textContent = words('entry.form.none');
      control.append(none);
      for (const v of field.values) {
        const o = document.createElement('option');
        o.value = v;
        o.textContent = v;
        control.append(o);
      }
      control.value = typeof value === 'string' ? value : '';
      control.addEventListener('change', changed);
    } else if (field.type === 'ref') {
      control = refControl(field, typeof value === 'string' ? value : '');
    } else {
      control = field.type === 'longtext' ? document.createElement('textarea') : input(id, 'text');
      control.id = id;
      if (field.type === 'longtext') control.rows = 4;
      if (field.type === 'url' || field.type === 'int') control.spellcheck = false;
      if (field.type === 'url') control.inputMode = 'url';
      if (field.type === 'int') control.inputMode = 'numeric';
      control.value = value === undefined || value === null ? '' : String(value);
      control.addEventListener('input', changed);
    }
    row.append(control);
    if (field.hint) {
      const hint = document.createElement('p');
      hint.className = 'posts-hint';
      hint.id = `${id}-hint`;
      hint.textContent = field.hint;
      described.push(hint.id);
      row.append(hint);
    }
    // What the thing chosen is: a draft, or not there (filled in by showTarget).
    if (field.type === 'ref') {
      const note = document.createElement('p');
      note.className = 'posts-hint';
      note.id = `${id}-target`;
      note.hidden = true;
      described.push(note.id);
      row.append(note);
    }
    if (field.type === 'text' || field.type === 'longtext') {
      const count = document.createElement('p');
      count.className = 'entry-count';
      count.id = `${id}-count`;
      row.append(count);
    }
    const problem = document.createElement('p');
    problem.className = 'entry-problem';
    problem.id = `${id}-problem`;
    problem.hidden = true;
    described.push(problem.id);
    row.append(problem);
    const target = field.type === 'image' ? row.querySelector('button') : control;
    target?.setAttribute('aria-describedby', described.join(' '));
    showCount(field);
    if (field.translate === true) for (const lang of others) row.append(trRow(field, lang, tr[lang]?.[field.name]));
    return row;
  }

  // A translated field's value in another language, under the field (i18n.md §6): written as the
  // field is, with its own count and problem. Its name says the field's (the label shows only the
  // language), so each is told from the others by a screen reader.
  function trRow(field, lang, value) {
    const box = document.createElement('div');
    box.className = 'entry-tr';
    const id = trId(field, lang);
    const name = LANG_NAMES[lang] ?? lang;
    const control = field.type === 'longtext' ? document.createElement('textarea') : input(id, 'text');
    control.id = id;
    control.lang = lang;
    if (field.type === 'longtext') control.rows = 4;
    control.value = typeof value === 'string' ? value : '';
    control.setAttribute('aria-label', words('entry.field.in-lang', { field: field.label, lang: name }));
    control.setAttribute('aria-describedby', `${id}-count ${id}-problem`);
    control.addEventListener('input', changed);
    const count = document.createElement('p');
    count.className = 'entry-count';
    count.id = `${id}-count`;
    const problem = document.createElement('p');
    problem.className = 'entry-problem';
    problem.id = `${id}-problem`;
    problem.hidden = true;
    const l = label(id, name);
    l.lang = lang;
    box.append(l, control, count, problem);
    return box;
  }

  const typeLabel = (id) => byId.get(id)?.label ?? id;
  // The things a ref may point to: none while the plugin type it points to is not on the site
  // ("absent", data.md §9.15), never those of another type of the same id.
  const targetsOf = (field) => (field.absent === true ? [] : (form.targets ?? []).filter((e) => e.type === field.to));

  // A ref (data.md §9.1): one of the things of the type it points to, by its title (with its name
  // when two have the same title), a draft marked so; or none. A name that is not among them (one
  // deleted, or never made) stays chosen, so that opening and saving the form never drops it.
  function refControl(field, value) {
    const select = document.createElement('select');
    select.id = fieldId(field);
    select.append(new Option(words('entry.form.none'), ''));
    const things = targetsOf(field);
    const titles = things.map((e) => e.title || NO_TITLE);
    const twice = new Set(titles.filter((t, i) => titles.indexOf(t) !== i));
    things.forEach((e, i) => {
      const shown = `${titles[i]}${twice.has(titles[i]) ? ` #${e.key}` : ''}`;
      select.append(new Option(e.published ? shown : words('entry.ref.draft', { title: shown }), e.key));
    });
    if (value !== '' && !things.some((e) => e.key === value)) {
      select.append(new Option(form.targets === null || field.absent === true ? `#${value}` : words('entry.ref.missing', { key: value }), value));
    }
    select.value = value;
    select.addEventListener('change', () => {
      showTarget(field);
      changed();
    });
    return select;
  }

  // Under a ref: why what it points to is not linked on the site yet, or how to have one to choose.
  function showTarget(field) {
    const el = $(`${fieldId(field)}-target`);
    if (!el) return;
    const label = typeLabel(field.to);
    const key = valueOf(field);
    const thing = targetsOf(field).find((e) => e.key === key);
    let said = '';
    if (field.absent === true) said = words('entry.ref.absent', { type: field.to, plugin: field.plugin ?? '' });
    else if (form.targets === null) said = words('entry.ref.unread', { type: label });
    else if (key !== '' && !thing) said = words('entry.ref.gone', { type: label, key });
    else if (thing && !thing.published) said = words('entry.ref.unpublished', { title: thing.title || NO_TITLE });
    else if (!form.targets.some((e) => e.type === field.to)) said = words('entry.ref.none', { type: label });
    el.textContent = said;
    el.hidden = words === '';
  }

  // A picture: shown, chosen (made smaller and sent first, to the field's own longer side) or taken off.
  function imageControl(field, value) {
    const wrap = document.createElement('div');
    wrap.className = 'entry-image';
    wrap.dataset.value = value;
    const img = document.createElement('img');
    img.alt = '';
    img.hidden = value === '';
    if (value) img.src = value;
    const file = document.createElement('input');
    file.type = 'file';
    file.accept = 'image/jpeg,image/png,image/webp,image/gif';
    file.hidden = true;
    const choose = document.createElement('button');
    choose.type = 'button';
    choose.id = fieldId(field);
    choose.textContent = value ? words('entry.image.change') : words('entry.image.choose');
    const clear = document.createElement('button');
    clear.type = 'button';
    clear.textContent = words('entry.image.remove');
    clear.hidden = value === '';
    const set = (v) => {
      wrap.dataset.value = v;
      img.hidden = v === '';
      if (v) img.src = v;
      else img.removeAttribute('src');
      choose.textContent = v ? words('entry.image.change') : words('entry.image.choose');
      clear.hidden = v === '';
      changed();
    };
    choose.addEventListener('click', () => file.click());
    clear.addEventListener('click', () => set(''));
    file.addEventListener('change', async () => {
      const picked = file.files?.[0];
      file.value = '';
      if (!picked) return;
      entryStatus(words('entry.image.uploading'));
      let blob;
      try {
        blob = await imageForUpload(picked, maxSideOf(field));
      } catch {
        entryStatus(words('entry.image.not-image'), 'error');
        return;
      }
      if (blob.size > IMAGE_MAX) {
        entryStatus(words('entry.image.too-large-choose'), 'error');
        return;
      }
      const res = await deps.call('/media', { data: await base64Of(blob), name: uploadName(picked) });
      if (!res.ok) {
        const why = { 'not-image': words('entry.image.not-image'), 'too-large': words('entry.image.too-large'), 'too-many-pixels': words('entry.image.too-many-pixels') }[res.reason];
        entryStatus(deps.said(res, why ?? words('entry.image.failed')), 'error');
        return;
      }
      // Chosen in a form since closed (another thing opened while it was sent): nothing to set.
      if (!wrap.isConnected) return;
      entryStatus('');
      set(res.src);
    });
    const buttons = document.createElement('div');
    buttons.className = 'entry-image-buttons';
    buttons.append(choose);
    // One uploaded before (media.md §4.2), where the list's module could be loaded.
    if (deps.media) {
      const pick = document.createElement('button');
      pick.type = 'button';
      pick.textContent = words('entry.image.from-media');
      pick.addEventListener('click', async () => {
        const chosen = await deps.media.chooseMedia({ kind: 'image', current: wrap.dataset.value ?? '', maxSide: maxSideOf(field), opener: pick });
        if (chosen && wrap.isConnected) set(chosen.src);
      });
      buttons.append(pick);
    }
    buttons.append(clear, file);
    wrap.append(img, buttons);
    return wrap;
  }

  // The value in a field's control: "" for empty, a number for an int written as one, else the
  // text as written (an int that is not one stays a string, which the check refuses).
  // With `lang`, the field's value in that language (a translated field's, i18n.md §6).
  function valueOf(field, lang = null) {
    const el = $(lang === null ? fieldId(field) : trId(field, lang));
    if (!el) return '';
    if (field.type === 'image') return el.closest('.entry-image').dataset.value ?? '';
    // As data-core reads a saved thing back for the comparison before scheduling (asFormReads).
    return readValue(field, el.value);
  }

  function values() {
    return Object.fromEntries(form.type.fields.map((f) => [f.name, valueOf(f)]));
  }

  // The translations in the form, by language: { en: { name: "…" } }.
  function trValues() {
    const fields = translated(form.type);
    return Object.fromEntries(others.map((lang) => [lang, Object.fromEntries(fields.map((f) => [f.name, valueOf(f, lang)]))]));
  }

  // Why a field's value is refused, in words for the person writing it.
  function problemWith(field, value) {
    if (value === '') return '';
    if (field.type === 'int') {
      if (typeof value !== 'number') return words('entry.field.int');
      return Math.abs(value) <= INT_MAX ? '' : words('entry.field.int-range');
    }
    if ((field.type === 'text' || field.type === 'longtext') && length(value) > field.max) return words('entry.field.too-long', { max: field.max, count: length(value) });
    if (field.type === 'text' && /[\n\r\t]/.test(value)) return words('entry.field.one-line');
    if (field.type === 'url') return words('entry.field.url');
    return words('entry.field.bad-chars');
  }

  function showCount(field, lang = null) {
    const el = $(`${lang === null ? fieldId(field) : trId(field, lang)}-count`);
    if (!el) return;
    const v = valueOf(field, lang);
    el.textContent = words('entry.field.count', { count: length(String(v)), max: field.max });
    el.classList.toggle('over', length(String(v)) > field.max);
  }

  // A field's problem under it (problem: as checkEntry gives it; the field's own name, or
  // tr.<lang>.<name> for its value in another language).
  function showProblem(field, lang, problem, value) {
    const id = lang === null ? fieldId(field) : trId(field, lang);
    const el = $(`${id}-problem`);
    el.textContent = problem?.field === (lang === null ? field.name : `tr.${lang}.${field.name}`) ? problemWith(field, value) || words('entry.field.bad-value') : '';
    el.hidden = words === '';
    $(id)?.setAttribute('aria-invalid', words === '' ? 'false' : 'true');
    showCount(field, lang);
  }

  // Shows each field's problem; true when the content may be saved.
  function check() {
    const v = values();
    const t = trValues();
    const source = encode(form.type, v, t);
    const problem = checkEntry(form.type, source, others);
    for (const field of form.type.fields) {
      showProblem(field, null, problem, v[field.name]);
      if (field.translate === true) for (const lang of others) showProblem(field, lang, problem, t[lang][field.name]);
    }
    return problem === null ? source : null;
  }

  function changed() {
    if (!form.ready) return;
    clearTimeout(form.timer);
    $('entry-title').textContent = words('entry.form.title', { type: form.type.label, title: titleNow() });
    const source = check();
    if (source === null) {
      saveState(words('entry.save.invalid'), 'error');
      return;
    }
    // Back to what is saved: nothing waits, and what was said of the change is over.
    if (source === form.savedSource) {
      form.timer = null;
      saveState(...savedLine());
      return;
    }
    saveState(words('entry.save.unsaved'));
    form.timer = setTimeout(() => queueSave(), SAVE_DELAY);
  }

  // The save line when what is written is saved: nothing until this form saves.
  const savedLine = () => (form.savedHere ? [words('entry.save.saved'), 'ok'] : ['', '']);

  function queueSave() {
    clearTimeout(form.timer);
    form.timer = null;
    form.chain = form.chain.then(save);
    return form.chain;
  }

  async function save() {
    if (!form.ready) return true;
    const id = form.id;
    const source = check();
    if (source === null || source === form.savedSource) return true;
    saveState(words('entry.save.saving'));
    const res = await deps.call(`/pages/${id}/draft`, { source, baseRevision: form.revision });
    // The form holds another thing now: this answer is of a thing it no longer shows.
    if (!form.ready || form.id !== id) return res.ok === true;
    if (res.ok) {
      Object.assign(form, { revision: res.revision, savedSource: source, changed: res.unpublishedChanges ?? true });
      form.savedHere = true;
      saveState(...savedLine());
      showState();
      // A schedule of an older revision: its line says the draft has moved on.
      deps.schedules?.draw();
      // So does a request's line, and its button becomes 「依頼し直す」.
      deps.reviews?.saved();
      return true;
    }
    if (res.reason === 'conflict') {
      // Another person saved first. Field by field: what only one of us changed is kept; where we
      // both changed a field differently, theirs is kept and named, so nothing of theirs is lost.
      const { merged, clashes } = mergeFields(form.type, decode(form.savedSource) ?? {}, decode(source) ?? {}, decode(res.draft.source) ?? {});
      // The translations the same way, each language's fields named with the language.
      const mergedTr = {};
      for (const lang of others) {
        const fields = translated(form.type).map((f) => ({ ...f, label: words('entry.field.in-lang', { field: f.label, lang: LANG_NAMES[lang] ?? lang }) }));
        const one = mergeFields({ fields }, decodeTr(form.savedSource)[lang] ?? {}, decodeTr(source)[lang] ?? {}, decodeTr(res.draft.source)[lang] ?? {});
        mergedTr[lang] = one.merged;
        clashes.push(...one.clashes);
      }
      Object.assign(form, { revision: res.draft.revision, savedSource: res.draft.source });
      deps.schedules?.draw();
      deps.reviews?.saved();
      fill(merged, mergedTr);
      saveState('');
      entryStatus(clashes.length > 0
        ? words('entry.save.clash', { fields: clashes.join(words('common.list.separator')) })
        : words('entry.save.merged'), clashes.length > 0 ? 'error' : '');
      // What is left of ours goes on top of theirs.
      if (check() !== res.draft.source) return save();
      return false;
    }
    saveState(res.reason === 'invalid' ? words('entry.save.bad-value') : words('entry.save.failed'), 'error');
    return false;
  }

  async function flush() {
    if (form.timer !== null) await queueSave();
    else await form.chain;
  }

  // Before the form leaves its thing: every change of it saved, also those written while a save was
  // on its way (its fields are there until then), unless another thing is opened meanwhile.
  async function flushAll(ticket = opening) {
    if (!form.ready) return;
    let chain;
    do {
      chain = form.chain;
      await flush();
    } while (ticket === opening && (form.timer !== null || form.chain !== chain));
  }

  async function publish() {
    const id = form.id;
    $('entry-publish').disabled = true;
    try {
      await flush();
      if (!form.ready || form.id !== id) return;
      if (check() === null) {
        entryStatus(words('entry.publish.invalid'), 'error');
        return;
      }
      const missing = firstMissing(form.type, form.savedSource);
      if (missing !== null) {
        missingField(missing);
        return;
      }
      const res = await deps.call(`/pages/${id}/publish`, { revision: form.revision });
      // Another thing opened meanwhile: what is said here is of this one, which the form no longer is.
      if (form.id !== id) return;
      if (res.ok) {
        Object.assign(form, { live: true, changed: false });
        const done = words('entry.publish.done', { type: form.type.label });
        entryStatus(done, 'ok');
        // A schedule of this draft or an older one has nothing left to do (operations.md §2.2).
        const note = await deps.schedules?.afterPublish();
        if (note && form.id === id) entryStatus(`${done}${note}。`, 'ok');
        // A request of this thing is answered by publishing it (review.md §4.3).
        if (form.id === id) deps.reviews?.published();
      } else if (res.reason === 'incomplete') {
        missingField(res.field);
      } else if (res.reason === 'stale') {
        await open(form.id);
        entryStatus(words('entry.publish.conflict'), 'error');
      } else {
        entryStatus(deps.said(res, words('entry.publish.failed')), 'error');
        // Refused the right to publish (behind a front that lets this person edit only): ask instead.
        deps.reviews?.refused(res);
      }
    } finally {
      showState();
    }
  }

  // A required field empty, named and focused; `doing` is what it stops ('publish', or 'request' of a request).
  function missingField(name, doing = 'publish') {
    const field = form.type.fields.find((f) => f.name === name);
    entryStatus(doing === 'request' ? words('entry.missing.request', { field: field?.label ?? name }) : words('entry.missing.publish', { field: field?.label ?? name }), 'error');
    $(fieldId(field ?? { name }))?.focus();
  }

  async function takeBack() {
    const id = form.id;
    await flush();
    if (!form.ready || form.id !== id) return;
    const ok = await unpublish(form.type, { id, title: titleNow() === NO_TITLE ? '' : titleNow() });
    if (ok && form.id === id) {
      form.live = false;
      form.changed = true;
      entryStatus(words('entry.unpublish.form-done'), 'ok');
      showState();
    }
  }

  $('entry-publish').addEventListener('click', publish);
  $('entry-unpublish').addEventListener('click', takeBack);
  // A save started while the page closes: sent with keepalive so it may finish (under /e/<id>/, with
  // what tells the edition this page is for apart: edition-core.mjs editionHeaders).
  window.addEventListener('pagehide', () => {
    if (form.timer === null || !form.ready) return;
    const source = check();
    if (source === null || source === form.savedSource) return;
    const url = `../api/pages/${form.id}/draft`;
    fetch(url, { method: 'POST', keepalive: true, headers: { 'content-type': 'application/json', 'x-wge-request': '1', ...editionHeaders(url) }, body: JSON.stringify({ source, baseRevision: form.revision }) }).catch(() => {});
  });

  return {
    renderLists,
    open,
    // Before leaving the form for the list: the last change saved.
    async close() {
      const ticket = ++opening;
      await flushAll(ticket);
      if (ticket !== opening) return;
      Object.assign(form, { id: null, ready: false });
      deps.schedules?.show(null);
      deps.reviews?.show(null);
      if (form.listTitle !== null) document.title = form.listTitle;
      $('entry').hidden = true;
      $('posts').hidden = false;
    },
    typeOf,
    activeType: () => activeTypeId,
  };
}

// The list's mark for a thing not translated into a language: 英訳なし for English.
const missingWords = (lang) => (lang === 'en' ? words('entry.untranslated.en') : words('entry.untranslated', { lang: LANG_WORDS[lang] ?? lang }));

function label(forId, text) {
  const l = document.createElement('label');
  l.htmlFor = forId;
  l.textContent = text;
  return l;
}

// The name of a group of controls (a picture's buttons), drawn as a field's label.
function groupLabel(id, text) {
  const l = document.createElement('span');
  l.id = id;
  l.className = 'entry-label';
  l.textContent = text;
  return l;
}

function input(id, type) {
  const el = document.createElement('input');
  el.id = id;
  el.type = type;
  el.autocomplete = 'off';
  return el;
}
