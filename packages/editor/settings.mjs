// The site's settings on its own (docs/design/site-settings.md §5): what kind of site it is and its
// names, its languages, its icon and the picture shown when a page is shared. Admins only (the server
// refuses others). Right after the first admin is made, the editor sends them here to choose the kind
// first: then only the kind and the names are asked, and the list of pages opens after. Values the
// operator's settings.php gives are shown read only; pictures are sent as the editor sends them
// (POST /api/media), never typed as paths.

import { field, fieldNote, h, status, text } from './admin-dom.mjs';
import { SEARCH_KEYS, searchValue } from './editions-core.mjs';
import { base64Of, IMAGE_MAX, imageForUpload, uploadName } from './media.mjs';
import { call, enrollNeeded, firstCall, goToEnroll, goToLogin, loginNeeded, said, showAccount } from './session.mjs';
import {
  ANALYTICS_BLOCKED, ANALYTICS_PRIVACY, ANALYTICS_WHY, analyticsState, CHOICES, FIELDS, KIND_WORDS, KINDS, kindNote, MAX_SIDES, mediaSetting, pastedValue, previewOf,
  readSettingsHistory, readSiteSettings, sameValues, SCRIPT_KEYS, sentValues, settingsChanges, settingsRestoredWords, settingsRestoreQuestion, settingsRestoreRefusal,
  settingsVersionNames, shownFields, siteProblems, siteRefusal, siteSettingsBody, TAG_MANAGER_PRIVACY, withKind, zoneChoices,
} from './settings-core.mjs';
import { historyLabel } from './theme-core.mjs';
import { applyWords, words } from './words.mjs';

applyWords();

const $ = (id) => document.getElementById(id);
// The uploaded files to choose the icon and share picture from (media.md §4.2): a module of its own,
// loaded so that where it cannot be, the pictures are chosen by uploading only, as before.
const mediaUi = await import('./media-library.mjs').catch(() => null);

let loaded = null;
// What the form holds now, and the kind chosen.
let draft = null;
let kind = 'none';
let siteUrl = null;
// Each field's parts by its key: { el, input, note, set }.
let inputs = {};
let tried = false;
let sending = false;
let firstTime = false;
// GET /api/settings/history as read (site-settings.md §6.2.6), or null (not read, or a server without the way).
let history = null;

const dirty = () => loaded !== null && draft !== null && (kind !== loaded.kind || !sameValues(loaded.settings, draft));
window.addEventListener('beforeunload', (event) => {
  if (!dirty() || sending) return;
  event.preventDefault();
  event.returnValue = '';
});

// ------------------------------------------------------------ the form

function kindChoices() {
  const radios = [];
  const box = $('kinds');
  box.replaceChildren();
  for (const k of KINDS) {
    const allowed = loaded.kinds.includes(k);
    const input = h('input', { type: 'radio', name: 'kind', value: k, disabled: !allowed || sending });
    input.checked = k === kind;
    input.addEventListener('change', () => {
      if (!input.checked) return;
      kind = k;
      draft = withKind(draft, k, loaded.fixed);
      // A name the new kind has starts as it was read (choosing a kind and back loses nothing typed then).
      for (const key of ['name', 'blogTitle']) if (draft[key] === '' && withKind(loaded.settings, k, loaded.fixed)[key] !== '') draft[key] = loaded.settings[key];
      fill();
    });
    radios.push(input);
    box.append(h('label', { class: `kind-choice${allowed ? '' : ' off'}` }, input,
      h('span', { class: 'kind-text' }, text('span', 'kind-title', KIND_WORDS[k].title), text('span', 'posts-hint', KIND_WORDS[k].hint))));
  }
  return radios;
}

/** A picture's field: what it shows now, and the buttons to send one and to take it away. */
function pictureField(key, label, hint, readOnly) {
  const img = h('img', { alt: '', hidden: true });
  const shown = h('span', { class: 'site-image-path' });
  const choose = h('button', { type: 'button', text: words('settings.picture.choose'), disabled: readOnly });
  // One uploaded before (media.md §4.2), where the list's module could be loaded.
  const pick = mediaUi ? h('button', { type: 'button', text: words('settings.picture.pick'), disabled: readOnly }) : null;
  const clear = h('button', { type: 'button', text: words('settings.picture.delete'), hidden: true, disabled: readOnly });
  const file = h('input', { type: 'file', accept: 'image/png,image/jpeg,image/gif,image/webp', hidden: true, tabindex: '-1' });
  const note = h('p', { class: 'posts-hint', id: `${key}-note`, text: hint });
  const el = h('div', { class: 'form-field site-image' }, text('span', 'form-label', label), h('div', { class: `site-image-box ${key}` }, img, shown), h('div', { class: 'entry-image-buttons' }, choose, pick, clear, file), note);
  choose.setAttribute('aria-describedby', note.id);
  let now = '';
  // A picture that does not come (not in the site's folder yet, or another server's that is down): its path instead.
  img.addEventListener('error', () => {
    img.hidden = true;
    shown.textContent = now;
  });
  const set = (value) => {
    now = value;
    const src = previewOf(value, siteUrl);
    if (src !== null) img.src = src;
    img.hidden = src === null;
    // A picture the page cannot show (in the site's folder, and the site's address unknown): its path.
    shown.textContent = value !== '' && src === null ? value : '';
    choose.textContent = words(value === '' ? 'settings.picture.choose' : 'settings.picture.change');
    clear.hidden = value === '' || readOnly;
  };
  choose.addEventListener('click', () => file.click());
  pick?.addEventListener('click', async () => {
    // The site's icon and share picture are shared, so never a WebP (media.md §10.2 の 3).
    const chosen = await mediaUi.chooseMedia({ kind: 'image', target: 'setting', current: draft[key] ?? '', maxSide: MAX_SIDES[key], opener: pick, share: true });
    if (!chosen) return;
    fieldNote(null, note, null);
    note.textContent = words('settings.picture.pending');
    draft[key] = chosen.value;
    set(chosen.value);
    sync();
  });
  clear.addEventListener('click', () => {
    draft[key] = '';
    set('');
    sync();
    choose.focus();
  });
  file.addEventListener('change', async () => {
    const picked = file.files?.[0];
    file.value = '';
    if (!picked) return;
    fieldNote(null, note, null);
    note.textContent = words('settings.picture.uploading');
    let blob;
    try {
      blob = await imageForUpload(picked, MAX_SIDES[key], { webp: false });
    } catch {
      fieldNote(null, note, words('settings.picture.not-image'));
      return;
    }
    if (blob.size > IMAGE_MAX) {
      fieldNote(null, note, words('settings.picture.too-large'));
      return;
    }
    const res = await call('/media', { data: await base64Of(blob), name: uploadName(picked) });
    const value = res.ok === true ? mediaSetting(res.src) : null;
    if (value === null) {
      const why = { 'not-image': words('settings.picture.not-image'), 'too-large': words('settings.picture.too-large-short'), 'too-many-pixels': words('settings.picture.too-many-pixels') }[res.reason];
      fieldNote(null, note, said(res, why ?? words('settings.picture.upload-failed')));
      return;
    }
    fieldNote(null, note, null);
    note.textContent = words('settings.picture.pending');
    draft[key] = value;
    set(value);
    sync();
  });
  return { el, input: choose, note, set };
}

const FIXED_HINT = words('settings.fixed-hint');
const HELD = words('settings.held');

/**
 * Search Console's token, Google Analytics' ID or Google Tag Manager's (docs/design/analytics.md,
 * tag-manager.md): pasted as Google gives it, the value taken out at once and said under the field.
 * Google's scripts where the site shares the editor's origin (the operator did not allow its
 * scripts): not offered, said why; one set before is shown as held, and may be taken away.
 */
function searchField(key, label, hint, fixed) {
  const state = SCRIPT_KEYS.includes(key) ? analyticsState(loaded, key) : 'on';
  const input = h('input', { autocomplete: 'off', spellcheck: 'false', readOnly: fixed || state === 'held', disabled: !fixed && state === 'blocked' });
  const sep = words('settings.sentence.separator');
  const noteText = fixed
    ? (state === 'on' ? FIXED_HINT : [FIXED_HINT, HELD, ANALYTICS_WHY].join(sep))
    : state === 'blocked' ? ANALYTICS_BLOCKED : state === 'held' ? [HELD, ANALYTICS_WHY].join(sep) : hint;
  const one = field(label, input, noteText);
  if (fixed || state !== 'on') one.el.classList.add('fixed');
  // Held: taken away by the button beside it (nothing else can be typed here).
  let clear = null;
  if (!fixed && state === 'held') {
    clear = h('button', { type: 'button', text: words('settings.picture.delete') });
    one.el.append(h('div', { class: 'entry-image-buttons' }, clear));
  }
  // What was taken out of a paste, said apart from the hint (which says what is wrong, if anything).
  const said = h('p', { class: 'posts-hint', role: 'status', 'aria-live': 'polite' });
  one.el.append(said);
  if (key === 'analytics') one.el.append(text('p', 'posts-hint', ANALYTICS_PRIVACY));
  if (key === 'tagManager') one.el.append(text('p', 'posts-hint', TAG_MANAGER_PRIVACY));
  clear?.addEventListener('click', () => {
    draft[key] = '';
    input.value = '';
    clear.hidden = true;
    said.textContent = words(key === 'tagManager' ? 'settings.search.delete-tm' : 'settings.search.delete-ga');
    sync();
  });
  input.addEventListener('input', () => {
    const got = pastedValue(key, input.value);
    // Only a value taken out of a longer paste writes the field over (typing is left as it is typed).
    if (got.picked) input.value = got.value;
    said.textContent = got.picked ? words('settings.search.pasted', { value: got.value }) : '';
    // What is sent: in capitals (a small g typed), or as typed when it cannot be used (said on saving).
    draft[key] = searchValue(key, input.value);
    sync();
  });
  // Left: the field shows what is sent (a small g typed is shown in capitals then).
  input.addEventListener('change', () => {
    if (input.value.trim() !== draft[key]) input.value = draft[key];
  });
  const set = (v) => {
    input.value = v;
    said.textContent = '';
    if (clear !== null) clear.hidden = v === '';
  };
  return { el: one.el, input, note: one.note, set };
}

/** Said under the time zone when the operator's file gives it: how it may be changed here. */
const FIXED_ZONE_HINT = words('settings.fixed-zone-hint', { fixed: FIXED_HINT });

/**
 * The time zone (site-settings.md §12): chosen from the server's list, Japan's and UTC first, then by
 * region; Japan's is "" (the default, never kept).
 */
function zoneField(key, label, hint, readOnly) {
  const input = h('select', { disabled: readOnly });
  const option = ([value, labelText]) => h('option', { value, text: labelText });
  const choices = (current) => {
    const { top, groups } = zoneChoices(loaded.zones, current);
    input.replaceChildren(...top.map(option), ...groups.map(([region, list]) => h('optgroup', { label: region }, list.map(option))));
    input.value = current;
  };
  choices(draft[key] ?? '');
  const one = field(label, input, readOnly ? FIXED_ZONE_HINT : hint);
  if (readOnly) one.el.classList.add('fixed');
  input.addEventListener('change', () => {
    draft[key] = input.value;
    sync();
  });
  // A value the list has not (kept from before) is put in it first.
  const set = (v) => {
    if (![...input.options].some((o) => o.value === v)) choices(v);
    input.value = v;
  };
  return { el: one.el, input, note: one.note, set };
}

function fieldOf(key, label, hint, readOnly) {
  if (key === 'timeZone') return zoneField(key, label, hint, readOnly);
  if (SEARCH_KEYS.includes(key)) return searchField(key, label, hint, readOnly);
  if (key === 'icon' || key === 'image') {
    const one = pictureField(key, label, readOnly ? FIXED_HINT : hint, readOnly);
    if (readOnly) one.el.classList.add('fixed');
    return one;
  }
  let input;
  if (CHOICES[key]) {
    const value = draft[key];
    input = h('select', { disabled: readOnly }, CHOICES[key].map(([v, w]) => h('option', { value: v, text: w })), CHOICES[key].some(([v]) => v === value) ? null : h('option', { value, text: value }));
  } else {
    input = h('input', { autocomplete: 'off', maxlength: '120', readOnly, lang: key === 'nameEn' ? 'en' : null });
  }
  const one = field(label, input, readOnly ? FIXED_HINT : hint);
  if (readOnly) one.el.classList.add('fixed');
  input.addEventListener(CHOICES[key] ? 'change' : 'input', () => {
    draft[key] = input.value;
    // The languages show the other language's name, or not.
    if (key === 'langs') fill();
    else sync();
  });
  return { el: one.el, input, note: one.note, set: (v) => { input.value = v; } };
}

/** Draws the form from what was read: the kinds, then each group's fields. */
function render() {
  firstTime = loaded.kind === 'none' && loaded.kinds.length > 0;
  kind = loaded.kind;
  draft = { ...loaded.settings };
  tried = false;
  inputs = {};
  $('title').textContent = words(firstTime ? 'settings.title-first' : 'settings.title');
  $('lead').textContent = words(firstTime ? 'settings.lead-first' : 'settings.lead');
  document.title = words(firstTime ? 'settings.page-title-first' : 'settings.page-title');
  const notes = [];
  if (loaded.problem !== null) notes.push(text('p', 'edition-note problem', words('settings.note.problem', { detail: loaded.problem })));
  if (!firstTime && loaded.published) notes.push(text('p', 'edition-note', words('settings.note.published')));
  $('notes').replaceChildren(...notes);
  $('notes').hidden = notes.length === 0;
  kindChoices();
  for (const id of ['names', 'langs', 'share', 'search', 'time']) $(id).replaceChildren();
  for (const [key, label, hint, group] of FIELDS) {
    inputs[key] = fieldOf(key, label, hint, loaded.fixed.includes(key));
    $(group).append(inputs[key].el);
  }
  $('save').textContent = words(firstTime ? 'settings.save-first' : 'settings.save');
  $('form').hidden = false;
  fill();
}

/** The values of the draft into the form, which fields are shown for the kind, and what is wrong. */
function fill() {
  for (const [key, x] of Object.entries(inputs)) x.set(draft[key] ?? '');
  for (const r of $('kinds').querySelectorAll('input')) r.checked = r.value === kind;
  sync();
}

function sync() {
  const shown = shownFields(kind, draft.langs);
  for (const [key, x] of Object.entries(inputs)) x.el.hidden = !shown.includes(key);
  // On the first time, the kind and the names only: the rest is chosen later on this page.
  $('langs-group').hidden = firstTime || !shown.includes('langs');
  $('share-group').hidden = firstTime || !shown.includes('icon');
  $('search-group').hidden = firstTime || !shown.includes('verification');
  $('time-group').hidden = firstTime || !shown.includes('timeZone');
  $('names-group').hidden = kind === 'none';
  const problems = siteProblems(draft, kind, loaded.fixed);
  for (const [key, x] of Object.entries(inputs)) {
    if (key === 'icon' || key === 'image') continue;
    fieldNote(x.input, x.note, tried ? problems[key] ?? null : null);
  }
  const note = $('kind-note');
  note.classList.toggle('problem', tried && problems.kind !== undefined);
  note.textContent = tried && problems.kind !== undefined ? problems.kind : firstTime ? words('settings.kind-note-first') : kindNote(loaded);
  $('undo').hidden = firstTime || !dirty();
  $('save').disabled = sending;
  $('undo').disabled = sending;
  // While a save is sent, the form waits (what is typed then would not be what was sent).
  for (const id of ['kind-group', 'names-group', 'langs-group', 'share-group', 'search-group', 'time-group']) $(id).inert = sending;
  return problems;
}

// ------------------------------------------------------------ reading and saving

async function read() {
  status($('status'), words('settings.status.loading'));
  status($('history-status'), '');
  $('form').hidden = true;
  $('history').hidden = true;
  const res = await call('/settings');
  const got = readSiteSettings(res);
  if (got === null) {
    status($('status'), res.reason === 'forbidden' ? words('settings.status.forbidden') : said(res, words('settings.status.load-failed')), 'error');
    if (res.reason !== 'forbidden') $('status').append(' ', h('button', { type: 'button', text: words('settings.reload'), onclick: read }));
    return;
  }
  loaded = got;
  status($('status'), '');
  render();
  await readVersions();
}

/** Saved ($label null), or a version put back ($label: when it was replaced): the form drawn again, and said. */
function saved(res, label = null) {
  const got = readSiteSettings(res);
  if (firstTime) {
    // Chosen: the lists of the site's pages (and posts) open, where writing begins.
    sending = true;
    location.replace('posts.html');
    return;
  }
  const kindWas = loaded.kind;
  const before = loaded.settings;
  loaded = got ?? loaded;
  render();
  // Search Console's token, Google Analytics and Google Tag Manager go in with the pages: none published yet, none written yet.
  const searchSet = SEARCH_KEYS.some((k) => loaded.settings[k] !== '' && loaded.settings[k] !== before[k]);
  const later = searchSet && !loaded.published ? words('settings.save.search-later') : '';
  const done = label === null
    ? (Number.isInteger(res.rewrote) && res.rewrote > 0 ? words('settings.save.done-rewrote', { count: res.rewrote }) : words('settings.save.done'))
    : settingsRestoredWords(label, res.rewrote);
  const kindChanged = loaded.kind !== kindWas ? words('settings.save.kind-changed') : '';
  const timeNote = typeof res.timeLimit?.note === 'string' ? res.timeLimit.note : '';
  const msg = typeof res.unserved === 'string'
    ? (label === null
      ? words('settings.save.unserved-save', { detail: res.unserved })
      : words('settings.save.unserved-restore', { label, detail: res.unserved }))
    : [done, later, kindChanged, timeNote].filter(Boolean).join(words('settings.sentence.separator'));
  const where = label === null ? 'save-status' : 'history-status';
  status($(label === null ? 'history-status' : 'save-status'), '');
  status($(where), msg, typeof res.unserved === 'string' ? 'warn' : 'ok');
  if (loaded.kind !== kindWas) $(where).append(' ', h('a', { href: 'posts.html', text: words('settings.save.to-list') }));
  // The settings before are now one of the versions kept (site-settings.md §6.2.6).
  readVersions();
}

// ------------------------------------------------------------ the versions before (site-settings.md §6.2.6)

/** The settings' versions kept before, read again and shown; the part stays hidden where the way is not there. */
async function readVersions() {
  history = readSettingsHistory(await call('/settings/history'));
  drawVersions();
}

function drawVersions() {
  // On the first time, the kind and the names only (as the rest of the page).
  if (history === null || loaded === null || firstTime) {
    $('history').hidden = true;
    return;
  }
  $('history').hidden = false;
  $('history-hint').textContent = history.versions.length === 0
    ? words('settings.history.empty-hint')
    : history.kept === null ? words('settings.history.hint') : words('settings.history.hint-kept', { count: history.kept });
  // What the server says of a version is not checked by it: as text only.
  $('history-list').replaceChildren(...history.versions.map((v) => {
    const label = historyLabel(v.at);
    const change = v.settings === null ? null : settingsChanges(v.settings, loaded);
    const same = v.current || (change !== null && change.changes.length === 0);
    const names = text('span', 'look-history-names', settingsVersionNames(v.settings));
    const tag = same ? text('span', 'look-history-tag', words('settings.history.tag-same'))
      : v.settings === null ? text('span', 'look-history-tag', words('settings.history.tag-unreadable'))
        : text('span', 'look-history-tag', words('settings.history.tag-diff', { changes: change.changes.join(words('common.list.separator')) }));
    const restore = h('button', { type: 'button', text: words('settings.history.restore'), disabled: sending || same || v.settings === null, 'aria-label': words('settings.history.restore-aria', { label }), onclick: () => restoreVersion(v, label, change) });
    return h('li', {}, text('span', 'look-history-when', label), names, tag, restore);
  }));
}

async function restoreVersion(v, label, change) {
  if (sending || !window.confirm(settingsRestoreQuestion(label, change, loaded.published, dirty()))) return;
  sending = true;
  sync();
  drawVersions();
  status($('history-status'), words(loaded.published ? 'settings.restore.progress-published' : 'settings.restore.progress'));
  const res = await call('/settings/restore', { name: v.name, expectedHash: loaded.hash });
  sending = false;
  if (res.ok === true && readSiteSettings(res) !== null) {
    saved(res, label);
    return;
  }
  sync();
  drawVersions();
  const noAnswer = res.reason === 'network' || res.reason === 'blocked';
  if (noAnswer) status($('history-status'), words('settings.restore.no-answer'), 'error');
  else if (loginNeeded(res) || res.reason === 'unauthenticated') status($('history-status'), words('settings.restore.expired'), 'error');
  else status($('history-status'), settingsRestoreRefusal(res), 'error');
  // Another changed them first, or the list is old: read again (what was typed here is let go).
  if (noAnswer || ['settings-changed', 'version-unknown'].includes(res.reason)) $('history-status').append(' ', h('button', { type: 'button', text: words('settings.reload'), onclick: read }));
}

async function save(event) {
  event.preventDefault();
  if (sending) return;
  tried = true;
  const problems = sync();
  const first = Object.keys(problems)[0];
  if (first !== undefined) {
    (first === 'kind' ? $('kinds').querySelector('input:not(:disabled)') : inputs[first]?.input)?.focus();
    status($('save-status'), words('settings.save.invalid'), 'error');
    return;
  }
  if (!dirty()) {
    status($('save-status'), words('settings.save.unchanged'));
    return;
  }
  const sent = sentValues(draft, kind, loaded.fixed);
  sending = true;
  sync();
  status($('save-status'), words(loaded.published ? 'settings.save.progress-published' : 'settings.save.progress'));
  const res = await call('/settings', siteSettingsBody(sent, loaded.fixed, loaded.hash));
  sending = false;
  if (res.ok === true) {
    saved(res);
    return;
  }
  if (res.reason === 'network' || res.reason === 'blocked') {
    // No answer: read again whether it was saved (the server finishes it either way).
    sending = true;
    sync();
    status($('save-status'), words('settings.save.no-answer-checking'));
    for (let i = 0; i < 20; i++) {
      await new Promise((resolve) => setTimeout(resolve, 3000));
      const again = await call('/settings');
      const got = readSiteSettings(again);
      if (got === null) continue;
      sending = false;
      if (sameValues(got.settings, sent)) {
        saved({ ...again, rewrote: null });
        status($('save-status'), words('settings.save.no-answer-saved'), 'ok');
        return;
      }
      sync();
      status($('save-status'), words('settings.save.no-answer-not-saved'), 'error');
      return;
    }
    sending = false;
    sync();
    status($('save-status'), words('settings.save.no-answer-unknown'), 'error');
    return;
  }
  sync();
  if (loginNeeded(res) || res.reason === 'unauthenticated') {
    status($('save-status'), words('settings.save.expired'), 'error');
    return;
  }
  const why = siteRefusal(res);
  const x = why.field !== null ? inputs[why.field] : null;
  if (x && !x.el.hidden) {
    fieldNote(x.input === null || x.input.tagName === 'BUTTON' ? null : x.input, x.note, why.text);
    x.input?.focus();
    status($('save-status'), words('settings.save.refused-field'), 'error');
    return;
  }
  status($('save-status'), why.text, 'error');
  // Another changed them first: read again (what was typed here is let go).
  if (res.reason === 'settings-changed') $('save-status').append(' ', h('button', { type: 'button', text: words('settings.reload'), onclick: read }));
}

$('form').addEventListener('submit', save);
$('undo').addEventListener('click', () => {
  kind = loaded.kind;
  draft = { ...loaded.settings };
  tried = false;
  fill();
  status($('save-status'), '');
});

// ------------------------------------------------------------ start

const ping = await firstCall();
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok !== true) {
  status($('status'), said(ping, words('settings.error.ping')), 'error');
} else {
  showAccount(ping.account);
  if (typeof ping.siteUrl === 'string' && /^https?:\/\//.test(ping.siteUrl)) siteUrl = ping.siteUrl;
  await read();
}
