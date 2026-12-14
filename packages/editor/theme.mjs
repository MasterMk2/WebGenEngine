// An edition's theme (docs/design/editions.md §8.5; rendering.md §4): its colours, sizes, spaces,
// widths, the looks chosen by name and the sizes of square logos, as a form. Opened from a row of the
// editions' screen; only those a front lets manage the site get its theme (GET …/theme answers them
// alone). The whole file is replaced on saving, so the form changes only the fields it shows: the
// fonts, where they are loaded from and anything it does not know stay as they were read.

import { field, fieldNote, h, status, text } from './admin-dom.mjs';
import { call, editionNote, holdWhile, settle, thisEdition } from './edition-page.mjs';
import { editable, manageRefusal } from './editions-core.mjs';
import { mountPalette } from './theme-palette.mjs';
import {
  colorForPicker, colorFromPicker, historyLabel, historySwatches, keyWords, markedOptional, otherProblem, readHistory, readTheme, restoredWords, restoreQuestion, restoreRefusal, sameJson,
  themeBody, themeFields, themeGroups, themeProblems, themeRefusal, themeUnsavedWords, themeValue, withDefaults, withThemeValue,
} from './theme-core.mjs';
import { applyWords, words } from './words.mjs';

applyWords();

const $ = (id) => document.getElementById(id);
const plain = (v) => JSON.parse(JSON.stringify(v));

let edition = null;
let schema = null;
let fields = [];
// GET …/theme as read, what it was when read (the theme, or the default one while there is none),
// and what the form holds now.
let loaded = null;
let base = null;
let draft = null;
// Each field's parts by its key: { f, input, swatch, note, check, refused }.
let inputs = {};
let tried = false;
let sending = false;
// The part for choosing a scheme, a main colour and the looks (theme-palette.mjs; palettes.md §4).
let palette = null;
// The part that imports a WordPress theme's theme.json into the draft (theme-import.mjs; theme-import.md §5).
let importer = null;
// GET …/theme/history as read (site-settings.md §6), or null (not read, or a front without the way).
let history = null;

const dirty = () => draft !== null && !sameJson(base, draft);
holdWhile(dirty);

// ------------------------------------------------------------ the form

function fieldOf(g, f, readOnly) {
  const value = themeValue(draft, f.path);
  let input;
  if (f.kind === 'choice' || f.kind === 'weight') {
    const choices = f.optional ? [['', words('theme-ui.default-choice')], ...f.choices] : f.choices;
    input = h('select', {}, choices.map(([v, w]) => h('option', { value: v, text: w })), choices.some(([v]) => v === value) ? null : h('option', { value, text: value }));
    input.value = value;
  } else {
    input = h('input', { value, autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', placeholder: f.optional ? words('theme-ui.default-choice') : null });
  }
  const one = field(f.label, input, f.hint);
  if (markedOptional(g, f)) one.el.querySelector('label').append(text('span', 'field-tag', words('theme-ui.optional-tag')));
  one.el.dataset.key = f.key;
  one.el.classList.add('look-field');
  let swatch = null;
  if (f.kind === 'color') {
    swatch = h('input', { type: 'color', 'aria-label': words('theme-ui.color-picker-aria', { label: f.label }), disabled: readOnly });
    const row = h('span', { class: 'color-row' });
    input.replaceWith(row);
    row.append(swatch, input);
  }
  const x = { f, input, swatch, note: one.note, check: true, refused: null };
  input.addEventListener('input', () => {
    x.refused = null;
    // While a value is typed, it is checked only if it was said to be wrong (so that saying so stops
    // as soon as it is right); once it is left, always.
    x.check = x.check && x.note.classList.contains('problem');
    set(x, input.value.trim());
  });
  input.addEventListener('change', () => {
    x.check = true;
    sync();
  });
  swatch?.addEventListener('input', () => {
    x.refused = null;
    input.value = colorFromPicker(swatch.value, input.value.trim());
    set(x, input.value);
  });
  inputs[f.key] = x;
  return one.el;
}

function set(x, value) {
  draft = withThemeValue(draft, x.f, value);
  sync();
}

/** The values of the form drawn from the draft (after it was put back, or filled with the defaults). */
function fill() {
  for (const x of Object.values(inputs)) {
    x.input.value = themeValue(draft, x.f.path);
    if (x.input.value !== themeValue(draft, x.f.path)) {
      // A value no choice has (written in the file by hand): offered as it is.
      x.input.append(h('option', { value: themeValue(draft, x.f.path), text: themeValue(draft, x.f.path) }));
      x.input.value = themeValue(draft, x.f.path);
    }
    x.refused = null;
  }
  sync();
}

/** What is wrong, said under each field and for the rest of the theme; the buttons as they may be pressed. */
function sync() {
  const problems = themeProblems(schema, draft, loaded.defaults, fields);
  for (const x of Object.values(inputs)) {
    const value = themeValue(draft, x.f.path);
    if (x.swatch !== null) {
      const color = colorForPicker(value);
      x.swatch.value = color ?? '#ffffff';
      x.swatch.classList.toggle('unset', color === null);
    }
    fieldNote(x.input, x.note, x.refused ?? (tried || x.check ? problems[x.f.key] ?? null : null));
  }
  const other = otherProblem(schema, draft, fields);
  $('other').textContent = other ?? '';
  $('other').hidden = other === null;
  $('undo').hidden = !dirty();
  $('save').disabled = sending;
  $('undo').disabled = sending;
  $('defaults').disabled = sending;
  // While a save is sent, the form waits (what is typed then would not be what was sent).
  $('groups').inert = sending;
  // A field said to be wrong is in sight (the detailed settings open), so that saving can go to it.
  if (Object.values(inputs).some((x) => x.note.classList.contains('problem'))) $('more').open = true;
  palette?.update(draft, { sending });
  importer?.update(draft, { sending });
  return { problems, other };
}

function render() {
  const readOnly = !editable(edition);
  base = plain(loaded.theme ?? loaded.defaults);
  draft = plain(base);
  inputs = {};
  tried = false;
  const notes = [editionNote(edition, words('theme-ui.title'))];
  if (loaded.problem !== null) notes.push(text('p', 'edition-note problem', words('theme-ui.note.problem', { detail: loaded.problem })));
  else if (loaded.theme === null) notes.push(text('p', 'edition-note', words('theme-ui.note.default')));
  $('notes').replaceChildren(...notes);
  const groups = themeGroups(schema);
  fields = themeFields(groups);
  $('groups').replaceChildren(...groups.map((g) => h('fieldset', { class: 'look-group', disabled: readOnly },
    h('legend', { text: g.title }),
    g.hint ? text('p', 'posts-hint', g.hint) : null,
    h('div', { class: 'look-grid' }, g.fields.map((f) => fieldOf(g, f, readOnly))))));
  palette = mountPalette({
    host: $('palette'),
    note: $('readable-note'),
    schema,
    readOnly,
    setDraft: (next) => {
      draft = next;
      fill();
    },
    colorWord: (k) => fields.find((f) => f.key === `color.${k}`)?.label ?? k,
  });
  mountImporter(readOnly);
  $('actions').hidden = readOnly;
  status($('save-status'), '');
  $('form').hidden = false;
  sync();
}

/**
 * The part that imports a WordPress theme, read with import(): a front that passes the editor's files
 * on one by one without it leaves the part out and the rest of the screen as before (theme-import.md §6).
 */
function mountImporter(readOnly) {
  importer = null;
  $('import').hidden = true;
  // The values a classic theme's import handed over (classic-handoff-core.mjs), read apart: without
  // that file (a front that passes the files on one by one) the part is there as before, without them.
  const handoff = import('./classic-handoff-core.mjs').catch(() => null);
  // A block theme's theme.json and site editor's styles handed over (theme-import.md §13), read apart the same way.
  const blockHand = import('./wp-global-styles-core.mjs').catch(() => null);
  Promise.all([import('./theme-import.mjs'), handoff, blockHand]).then(([{ mountImport }, hand, block]) => {
    // A classic theme's values handed from 「WordPress からインポート」 (classic-theme-import.md §2.7), within the hour.
    let handed = null;
    try {
      handed = readOnly || hand === null ? null : hand.handedTheme(sessionStorage.getItem(hand.HAND_KEY), Date.now());
    } catch {
      handed = null;
    }
    let handedBlock = null;
    try {
      handedBlock = readOnly || block === null ? null : block.handedBlock(sessionStorage.getItem(block.BLOCK_HAND_KEY), Date.now());
    } catch {
      handedBlock = null;
    }
    // Both: the newer is shown (the other is of an import before it); both are let go once it is in the draft.
    if (handed !== null && handedBlock !== null) {
      if (handedBlock.at >= handed.at) handed = null;
      else handedBlock = null;
    }
    // Read as chosen files are; never in the way of the part itself.
    let readBlock = null;
    try {
      readBlock = handedBlock === null ? null : block.readHandedBlock(handedBlock);
    } catch {
      readBlock = null;
    }
    importer = mountImport({
      handed,
      applyHanded: hand?.applyHanded ?? null,
      handedBlock: readBlock,
      letGo: () => {
        for (const key of [hand?.HAND_KEY, block?.BLOCK_HAND_KEY]) {
          try {
            if (key) sessionStorage.removeItem(key);
          } catch {
            // Nothing kept to let go.
          }
        }
      },
      host: $('import-body'),
      schema,
      defaults: loaded.defaults,
      readOnly,
      getDraft: () => draft,
      setDraft: (next) => {
        draft = next;
        fill();
      },
      fieldWords: (k) => keyWords(fields, k),
    });
    $('import').hidden = false;
    if (handed !== null || readBlock !== null) $('import').open = true;
    importer.update(draft, { sending });
  }, () => {});
}

async function read() {
  status($('status'), words('theme-ui.status.loading'));
  status($('history-status'), '');
  const res = await call(`/editions/${edition.id}/theme`);
  const got = readTheme(res);
  if (got === null) {
    status($('status'), manageRefusal(res, words('theme-ui.status.load-failed')), 'error');
    $('status').append(' ', h('button', { type: 'button', text: words('theme-ui.reload'), onclick: read }));
    return;
  }
  loaded = got;
  status($('status'), '');
  render();
  await readVersions();
}

// ------------------------------------------------------------ the versions before (site-settings.md §6)

/** The theme's versions kept before, read again and shown; the part stays hidden where the way is not there. */
async function readVersions() {
  history = readHistory(await call(`/editions/${edition.id}/theme/history`));
  drawVersions();
}

function drawVersions() {
  if (history === null) {
    $('history').hidden = true;
    return;
  }
  $('history').hidden = false;
  const readOnly = !editable(edition);
  $('history-hint').textContent = history.versions.length === 0
    ? words('theme-ui.history.empty-hint')
    : history.kept === null ? words('theme-ui.history.hint') : words('theme-ui.history.hint-kept', { count: history.kept });
  $('history-list').replaceChildren(...history.versions.map((v) => {
    const label = historyLabel(v.at);
    const swatches = h('span', { class: 'look-swatches', 'aria-hidden': 'true' }, historySwatches(v.theme, loaded.defaults).map((c) => {
      const s = h('span', { class: 'look-swatch' });
      s.style.backgroundColor = c;
      return s;
    }));
    const tag = v.current ? text('span', 'look-history-tag', words('theme-ui.history.tag-same')) : v.theme === null ? text('span', 'look-history-tag', words('theme-ui.history.tag-unreadable')) : null;
    const restore = readOnly ? null : h('button', { type: 'button', text: words('theme-ui.history.restore'), disabled: sending || v.current || v.theme === null, 'aria-label': words('theme-ui.history.restore-aria', { label }), onclick: () => restoreVersion(v, label) });
    return h('li', {}, text('span', 'look-history-when', label), swatches, tag, restore);
  }));
}

async function restoreVersion(v, label) {
  if (sending || !window.confirm(restoreQuestion(label, dirty()))) return;
  sending = true;
  sync();
  drawVersions();
  status($('history-status'), words(edition.state === 'live' ? 'theme-ui.restore.progress-live' : 'theme-ui.restore.progress'));
  const res = await call(`/editions/${edition.id}/theme/restore`, { name: v.name, expectedHash: loaded.hash });
  sending = false;
  if (res.ok === true && res.theme !== null && typeof res.theme === 'object') {
    saved(res.theme, res.hash ?? null, '');
    fill();
    // A file of the site not written (the server's folder full): said in red, the site looking as before.
    const done = restoredWords(label, 0);
    const unsaved = themeUnsavedWords(done.replace(/[。.]$/, ''), res.unsaved, res.later === true);
    if (typeof res.unserved === 'string') status($('history-status'), words('theme-ui.restore.unserved', { done, detail: res.unserved }), 'warn');
    else if (unsaved !== '') status($('history-status'), unsaved, 'error');
    else status($('history-status'), restoredWords(label, res.rewrote), 'ok');
    await readVersions();
    return;
  }
  sync();
  drawVersions();
  status($('history-status'), res.reason === 'no-answer' ? words('theme-ui.restore.no-answer') : restoreRefusal(res, manageRefusal), 'error');
  // Another changed it first, or the list is old: read again (what was typed here is let go).
  if (['theme-changed', 'version-unknown', 'no-answer'].includes(res.reason)) $('history-status').append(' ', h('button', { type: 'button', text: words('theme-ui.reload'), onclick: read }));
}

// ------------------------------------------------------------ saving

function saved(theme, hash, message, tone = 'ok') {
  loaded = { ...loaded, theme, hash, problem: null };
  base = plain(theme ?? loaded.defaults);
  draft = plain(base);
  tried = false;
  for (const x of Object.values(inputs)) x.check = true;
  if (theme !== null) $('notes').replaceChildren(editionNote(edition, words('theme-ui.title')));
  sync();
  status($('save-status'), message, tone);
}

async function save(event) {
  event.preventDefault();
  if (sending) return;
  tried = true;
  const { problems, other } = sync();
  const first = fields.find((f) => problems[f.key] !== undefined);
  if (first !== undefined) {
    inputs[first.key].input.focus();
    status($('save-status'), words('theme-ui.save.invalid'), 'error');
    return;
  }
  if (other !== null) {
    status($('save-status'), words('theme-ui.save.other-invalid'), 'error');
    return;
  }
  if (!dirty()) {
    status($('save-status'), words('theme-ui.save.unchanged'));
    return;
  }
  const sent = plain(draft);
  sending = true;
  sync();
  $('save').textContent = words('theme-ui.save.saving');
  status($('save-status'), words(edition.state === 'live' ? 'theme-ui.save.progress-live' : 'theme-ui.save.saving'));
  const res = await call(`/editions/${edition.id}/theme`, themeBody(sent, loaded.hash));
  sending = false;
  $('save').textContent = words('theme-ui.save');
  if (res.ok === true) {
    const theme = res.theme !== null && typeof res.theme === 'object' ? res.theme : sent;
    // A file of the site not written (the server's folder full): said in red, the site looking as before.
    const unsaved = themeUnsavedWords(words('theme-ui.save.done-bare'), res.unsaved, res.later === true);
    if (typeof res.unserved === 'string') saved(theme, res.hash ?? null, words('theme-ui.save.unserved', { detail: res.unserved }), 'warn');
    else if (unsaved !== '') saved(theme, res.hash ?? null, unsaved, 'error');
    else saved(theme, res.hash ?? null, Number.isInteger(res.rewrote) && res.rewrote > 0 ? words('theme-ui.save.done-rewrote', { count: res.rewrote }) : words('theme-ui.save.done'));
    // The theme before is now one of the versions kept (site-settings.md §6).
    status($('history-status'), '');
    readVersions();
    return;
  }
  if (res.reason === 'no-answer') {
    sending = true;
    sync();
    status($('save-status'), words('theme-ui.save.no-answer-checking'));
    let again = null;
    const outcome = await settle(async (list) => {
      if (list === null) return null;
      if (list.switching) return 'running';
      again = readTheme(await call(`/editions/${edition.id}/theme`));
      return again === null ? null : sameJson(again.theme, sent) ? 'done' : 'not-done';
    }, () => status($('save-status'), words('theme-ui.save.switching')));
    sending = false;
    if (outcome === 'done') {
      saved(again.theme, again.hash, words('theme-ui.save.no-answer-saved'));
      return;
    }
    sync();
    status($('save-status'), words(outcome === 'not-done' ? 'theme-ui.save.no-answer-not-saved' : 'theme-ui.save.no-answer-unknown'), 'error');
    return;
  }
  sync();
  const why = themeRefusal(res, fields, manageRefusal);
  if (why.field !== null) {
    const x = inputs[why.field];
    x.refused = why.text;
    sync();
    x.input.focus();
    status($('save-status'), words('theme-ui.save.refused-field'), 'error');
    return;
  }
  status($('save-status'), why.text, 'error');
  // Another changed it first: read again (what was typed here is let go).
  if (res.reason === 'theme-changed') $('save-status').append(' ', h('button', { type: 'button', text: words('theme-ui.reload'), onclick: read }));
}

$('form').addEventListener('submit', save);
$('undo').addEventListener('click', () => {
  draft = plain(base);
  tried = false;
  fill();
  status($('save-status'), '');
});
$('defaults').addEventListener('click', () => {
  draft = withDefaults(draft, loaded.defaults, fields);
  fill();
  status($('save-status'), words(dirty() ? 'theme-ui.defaults.applied' : 'theme-ui.defaults.already'));
});

// ------------------------------------------------------------ start

async function start() {
  edition = await thisEdition($('status'), words('theme-ui.title'));
  if (edition === null) return;
  $('title').textContent = words('theme-ui.edition-title', { label: edition.label });
  try {
    const res = await fetch('../source/schema.json', { cache: 'no-store' });
    if (!res.ok) throw new Error(String(res.status));
    schema = await res.json();
  } catch {
    status($('status'), words('theme-ui.error.schema'), 'error');
    return;
  }
  await read();
}

start();
