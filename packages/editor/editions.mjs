// The editions' own screen (docs/design/editions.md §6, §8; docs/design/workflow.md): the list of the
// whole sites this server keeps, each with its state and where it is seen, and making a new one: as a
// copy of another (写して作る: its pages, parts, look, design and the things of the types chosen, all as
// drafts), its look alone, or from nothing. What a copy would take is asked of the server (a dry run)
// as the choices change, so the counts are said before anything is made. A front shows the way in only
// to those it lets manage the site (posts.mjs); the server's own ways are at its root (editions-core.mjs).
//
// Managing them (§8.4): under each edition's row, its settings, and for one being prepared, the switch
// (its look first, asked again as the choices change; the new live one's name tag typed) and taking it
// off (its id typed); under the list, taking the last switch back (its look first). One panel is open
// at a time, and it stays open while the list is drawn again. The writes may take long: when no answer
// comes, the list is read again until it tells what happened (§6).
//
// How each is shown (§8.6): a badge on each row (公開・検索避け・非公開・停止中); the panel 見せ方
// chooses it, says what changing it does before it is sent (a live one stopped: its name tag typed),
// and for a private one, 片付ける (what WGE left where it was served) and 見られる人を締め出す (the
// cookies given before); a private one's row links 委員に見せる to the front's way in, in a new tab
// (the way of viewing may not be framed), or says why there is none.
//
// Renamed (edition-rename.md §3.5, a server on its own): 名前を変更 under each row, its name tag and the
// address name of its editor, the addresses that change said before (its look), whether the old one is
// sent on, and the old ones still sent on, each of which may stop.
//
// Editions in folders (§14.12): the live one at the site's top may be moved to its own folder
// (フォルダに移す: its look first, the live one's name tag typed); then a line above the list says
// where the site's top sends (転送先を変更 chooses it), the switch asks only the new one's folder and
// the prepared posts, a past one there may be edited, and the last switch is said by what it was.

import { field, fieldNote, h, impactNote, newId, status, text } from './admin-dom.mjs';
import { STATE_WORDS, keyHeaders } from './edition-core.mjs';
import {
  addressOf, listOf, sentences,
  LANG_CHOICES, WHAT, answerOf, archivePathProblem, checkNew, createBody, createOutcome, editionIn, editionPageHref, fileRows, filesChosen, firstChoice, manageRefusal, otherNameKey, pendingWords,
  planLines, postsToChoose, problemWords, readList, readPlan, readPreview, readSettings, readUndoLook, refusal, removeOutcome, rootPathOf, sameSettings,
  serverRoot, settingsBody, settingsProblems, settingsRefusal, stateLine, switchBody, switchDetails, switchOutcome, undoDetails, undoOutcome,
  leftWords, noPreviewWords, revokeDone, sweepDone, viewLinkOf, visibilityBadge, visibilityBody, visibilityChoices, visibilityDone, visibilityEffects, visibilityOutcome, visibilityRefusal,
  pastedFrom, SEARCH_KEYS, searchValue,
  editable, folderProblem, foldersBody, foldersDone, foldersOutcome, foldersTaken, folderSwitchBody, lastSwitchWords, needsConfirm, readFoldersLook, relayRefusal,
  topLine, topOutcome, topTargets, undoLines,
  firstProblems, firstSummary, rowsOf, shownCurrent, PROVISIONAL_NOTE,
  NEW_ID_NOTE, changeLines, redirectNote, renameBody, renameChanges, renameDone, renameOutcome, renameProblems, renameRefusal, renameSiteNote,
  folderRedirectNote, publicFolderOf, publicFolderProblem, readFolderLook, renameProblemLines,
  listRefusal,
} from './editions-core.mjs';
import { enrollNeeded, firstPingOf, goToEnroll, goToLogin, loginNeeded } from './session.mjs';
import { applyWords, endSentence, words, wordsLang, wordsParts } from './words.mjs';

applyWords();

const $ = (id) => document.getElementById(id);
const root = serverRoot(location.pathname) ?? '../';
// The edition this page was opened in (/e/<id>/editor/): another one when it is taken off.
let here = editionIn(location.pathname);
// The person's language: the name the site at the root takes by default is said in it (standalone-editions.md §0.8).
const langHeader = { 'x-wge-lang': wordsLang() };
const headers = { 'content-type': 'application/json', 'x-wge-request': '1', ...langHeader };
// Come back from confirming who one is at another provider (external-login.md §7): what came of it, as
// the pages that show the account say it (this one shows none).
if (location.hash.startsWith('#reauth=')) import('./external.mjs').then((m) => m.showReauthResult()).catch(() => {});

// The server's answer, or a refusal in the same form: "no-answer" when none came (answerOf). A server
// on its own asks who one is again before a switch and its undo (standalone.md §10.6): asked, and the
// change sent once more. A write of one edition carries the key the list gave with it ($key: the row the
// panel was opened for, or the one a new one copies from): another edition with that id now refuses it
// (edition-rename.md §8.2). A write of an edition's way given none takes its row's in the list as it is
// now (every caller gives one: edition-key.test.mjs).
const EDITION_WAY = /^\/editions\/([a-z0-9][a-z0-9-]{0,31})\//;
async function call(path, body, { key = null, again = false } = {}) {
  let code = 0;
  let data = null;
  const sent = key ?? (body === undefined ? null : editions.find((e) => e.id === EDITION_WAY.exec(path)?.[1])?.key ?? null);
  try {
    const res = await fetch(`${root}api${path}`, body === undefined ? { cache: 'no-store', headers: langHeader } : { method: 'POST', cache: 'no-store', headers: { ...headers, ...keyHeaders(sent) }, body: JSON.stringify(body) });
    code = res.status;
    data = await res.json().catch(() => null);
  } catch {
    code = 0;
  }
  const answer = answerOf(code, data);
  if (body !== undefined && !again && answer.reason === 'reauth') {
    const { confirmWho } = await import('./reauth.mjs');
    if (await confirmWho(answer)) return call(path, body, { key, again: true });
  }
  return answer;
}

const day = (ms) => {
  const d = new Date(ms);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

let editions = [];
let switching = false;
let lastSwitch = null;
// A server on its own (standalone-editions.md): the first may be made here, and the one at the root is
// changed on the site's own screens.
let standalone = false;
let unavailable = null;
const firstTime = () => standalone && unavailable === null && editions.length === 0;
// The site at the root before the ledger is made (standalone-editions.md §0.8): a row of its own, never
// one of the editions (what reads those reads the ledger's), named by default until the next one is made.
let current = null;
// (Kept in its own folder, the live one is still the site the screens edit: standalone-editions.md §0.5.)
const atRootHere = (e) => standalone && e.state === 'live';
// The front's way in to view a private one, or why there is none (§8.6), and the page at the site's
// top (§14.6, null at the root's way): { viewLink, viewOff, top }.
let view = { viewLink: null, viewOff: null, top: null, standalone: false };
// The front lets this one manage the site (its GET of an edition's settings answered): only then are
// the managing buttons and the form shown (a front passes the list to those who edit, too).
let manage = false;
// A write of a panel is being sent (or its outcome read again): the other buttons wait, and no panel
// is opened or closed meanwhile (its answer would close the one open then).
let sending = false;
const labelOf = (id) => editions.find((e) => e.id === id)?.label ?? id;
const liveOne = () => editions.find((e) => e.state === 'live') ?? null;
// The panels that are not under a row: taking the last switch back, and where the site's top sends.
const APART = ['undo', 'top'];

// ------------------------------------------------------------ what happened (a line above the list)

function notify(said, tone = 'ok', details = []) {
  const box = $('notice');
  box.className = `edition-notice ${tone}`;
  box.replaceChildren(text('p', '', said));
  if (details.length > 0) box.append(h('ul', {}, details.map((d) => text('li', '', d))));
  box.hidden = false;
  box.focus();
}

function clearNotice() {
  $('notice').hidden = true;
  $('notice').replaceChildren();
}

// ------------------------------------------------------------ the list

// The panel open under a row (or under the last switch): { kind, id, el, dirty() }.
let open = null;

function renderList() {
  const list = $('edition-list');
  list.replaceChildren();
  // Before the ledger, the site at the root: the live one at the site's top, as one is there after,
  // under the name it will be made with (its fields', once filled).
  const named = current !== null && firstFilled ? shownCurrent(current, { label: $('first-label').value, id: $('first-id').value.trim() }) : current;
  for (const e of rowsOf(editions, named)) {
    const li = document.createElement('li');
    li.className = `edition edition-${e.state}`;
    li.dataset.edition = e.id;
    const head = document.createElement('div');
    head.className = 'edition-head';
    head.append(text('h2', 'edition-name', e.label), h('span', { class: 'edition-status' }, text('span', 'edition-state', stateLine(e, view)),
      h('span', { class: `edition-visibility v-${e.visibility}${e.state === 'live' && e.visibility === 'private' ? ' v-stopped' : ''}`, text: visibilityBadge(e), title: words('editions.tool.visibility') })));
    li.append(head);
    const about = [
      e.id,
      e.createdAt === null ? '' : words('editions.about.created', { date: day(e.createdAt) }),
      e.switchedAt === null ? '' : words('editions.about.switched', { date: day(e.switchedAt) }),
      e.id === here ? words('editions.about.here') : '',
      // Its old ids still sent on to it (edition-rename.md §3.3).
      e.renamedFrom?.length ? words('editions.about.renamed-from', { ids: listOf(e.renamedFrom) }) : '',
    ].filter(Boolean).join(words('editions.separator'));
    li.append(text('p', 'edition-id', about));
    const actions = document.createElement('p');
    actions.className = 'edition-actions';
    const editor = text('a', '', editable(e) ? words('editions.row.edit') : words('editions.row.look'));
    editor.href = atRootHere(e) ? `${root}editor/home.html` : `${root}e/${e.id}/editor/home.html`;
    actions.append(editor);
    // Its theme and data types (theme.html, types.html; §8.5: beside this page, the edition named after
    // #, since one whose files are wrong cannot serve its own editor) and the fonts, chosen on the design
    // screen (design.md), each on a page of its own; a past one is kept as it was (one in its own
    // folder is edited as the live one, §14.3).
    if (manage && editable(e)) {
      for (const [page, title] of [['theme', words('theme-ui.title')], ['design', words('nav.item.fonts')], ['types', words('types.heading')]]) {
        const link = text('a', '', title);
        link.href = atRootHere(e) ? `${root}editor/${page}.html` : page === 'design' ? `${root}e/${e.id}/editor/design.html` : editionPageHref(page, e.id);
        actions.append(link);
      }
      // Before the ledger there are no edition's settings to read (its ways answer 404): the site's own screen.
      if (e.provisional) {
        const settings = text('a', '', words('settings.title'));
        settings.href = `${root}editor/settings.html`;
        actions.append(settings);
      }
    }
    const shown = viewLinkOf(view, e);
    if (shown?.href) {
      // The front's way in: it lets the member in with a ticket. A new tab (never framed, server.md §6.5).
      actions.append(h('a', { href: shown.href, target: '_blank', rel: 'noopener', class: 'edition-view', text: words('editions.row.team') }));
    } else if (e.url !== null) {
      const site = text('a', '', e.state === 'preparing' ? words('editions.row.preview-site') : words('editions.row.site'));
      site.href = e.url;
      site.target = '_blank';
      site.rel = 'noopener';
      actions.append(site);
    } else if (e.state === 'preparing' && e.visibility !== 'private') {
      actions.append(text('span', 'edition-no-url', noPreviewWords(view)));
    }
    li.append(actions);
    if (shown?.reason) li.append(text('p', 'edition-note', shown.reason));
    // The site at the root before the ledger: named when the next one is made, and no change of its own
    // here meanwhile (how it is shown, its folder: the ways of an edition, none before the ledger).
    if (e.provisional) {
      li.append(text('p', 'edition-note', PROVISIONAL_NOTE));
      list.append(li);
      continue;
    }
    // What is left where a private one was served (said to those who manage the site).
    if (manage) for (const l of leftWords(e, view)) li.append(text('p', `edition-note ${l.kind}`, l.text));
    if (manage) li.append(tools(e));
    // The panel open under this row stays (what was typed and chosen in it is kept).
    if (open !== null && open.id === e.id && !APART.includes(open.kind)) li.append(open.el);
    list.append(li);
  }
  // A panel whose edition is gone, or may no longer do it, is closed.
  if (open !== null && !APART.includes(open.kind) && !open.el.isConnected) open = null;
  // The editions to copy from, the live one first (and chosen).
  const from = $('from');
  const was = from.value;
  // The first time, only the site as it is (named in the fields above).
  if (firstTime()) {
    from.replaceChildren(h('option', { value: '', text: words('editions.create.current-site') }));
    return;
  }
  from.replaceChildren(...editions.map((e) => {
    const option = text('option', '', words('edition.name-state', { label: e.label, state: STATE_WORDS[e.state] }));
    option.value = e.id;
    // The key of the one shown, sent with the new one made from it (edition-rename.md §8.2).
    if (e.key) option.dataset.key = e.key;
    return option;
  }));
  from.value = editions.some((e) => e.id === was) ? was : (liveOne()?.id ?? editions[0]?.id ?? '');
}

const KINDS = { settings: words('editions.tool.settings'), rename: words('editions.tool.rename'), visibility: words('editions.tool.visibility'), switch: words('editions.tool.switch'), remove: words('editions.tool.remove'), folders: words('editions.tool.folders') };
// What each does, said for one edition.
const KINDS_OF = {
  settings: 'editions.tool.settings-of', rename: 'editions.tool.rename-of', visibility: 'editions.tool.visibility-of', switch: 'editions.tool.switch-of',
  remove: 'editions.tool.remove-of', folders: 'editions.tool.folders-of',
};

// The ones that reach the whole site, or that this screen cannot take back: they look apart from the
// others (editor.css button.major), and their panel begins with what they reach (impactNote).
const MAJOR = ['switch', 'folders', 'remove'];

// The buttons of a row: its settings (every one), and for one being prepared, the switch and taking it
// off (apart, at the end: it takes the edition away). The live one at the site's top, shown, may be
// moved to its own folder (§14.12).
function tools(e) {
  const p = h('p', { class: 'edition-tools' });
  const kinds = e.state === 'preparing' && liveOne() !== null ? ['settings', 'visibility', 'switch', 'remove']
    : e.state === 'live' && !e.folder && e.visibility !== 'private' ? ['settings', 'visibility', 'folders'] : ['settings', 'visibility'];
  // Any of them may be renamed on a server on its own (edition-rename.md §3.5); behind a front, never
  // (the front keeps the editions' ids).
  if (standalone) kinds.splice(1, 0, 'rename');
  for (const kind of kinds) {
    const isOpen = open !== null && open.kind === kind && open.id === e.id;
    p.append(h('button', {
      type: 'button',
      class: MAJOR.includes(kind) ? `major${kind === 'remove' ? ' edition-remove' : ''}` : null,
      title: MAJOR.includes(kind) ? words('common.major.title') : null,
      'aria-expanded': String(isOpen),
      'aria-label': words(KINDS_OF[kind], { label: e.label }),
      'data-kind': kind,
      disabled: sending || (switching && kind !== 'settings'),
      text: KINDS[kind],
      onclick: () => toggle(kind, e),
    }));
  }
  return p;
}

// Opens a panel (closing the one open), or closes it when it is the one open. A panel with changes not
// saved asks first.
function toggle(kind, e) {
  if (sending) return;
  const same = open !== null && open.kind === kind && open.id === (e?.id ?? null);
  if (open !== null && open.dirty() && !window.confirm(words('editions.unsaved.ask'))) return;
  const was = open;
  open = null;
  was?.el.remove();
  if (!same) {
    clearNotice();
    const make = { settings: settingsPanel, rename: renamePanel, visibility: visibilityPanel, switch: switchPanel, remove: removePanel, undo: undoPanel, folders: foldersPanel, top: topPanel }[kind];
    open = { kind, id: e?.id ?? null, ...make(e) };
  }
  renderList();
  renderLastSwitch();
  renderTop();
  // A panel may name what takes the focus (見せ方: the way it is shown now, so the arrows move from it).
  (open?.first ?? open?.el.querySelector('input:not([disabled]), select:not([disabled]), button:not([disabled])'))?.focus();
}

function renderLastSwitch() {
  const section = $('last-switch');
  const l = lastSwitch;
  const shown = manage && l !== null && !l.undone;
  section.hidden = !shown;
  if (!shown) {
    if (open?.kind === 'undo') open = null;
    $('undo-panel').replaceChildren();
    return;
  }
  // Its words by what it was (§14.14): a switch, a move to folders, a switch between folders.
  const last = lastSwitchWords(l, labelOf);
  $('last-switch-title').textContent = last.title;
  $('last-switch-line').textContent = last.line;
  const button = $('undo-open');
  button.textContent = last.button;
  button.setAttribute('aria-expanded', String(open?.kind === 'undo'));
  button.disabled = switching || sending;
  $('undo-panel').replaceChildren(...(open?.kind === 'undo' ? [open.el] : []));
}

// The site's top above the list (§14.12): where it sends, why it may not, and "転送先を変更" (shown only
// while the live one is in its folder, to those who manage the site).
function renderTop() {
  const section = $('site-top');
  const top = view.top;
  section.hidden = top === null;
  if (top === null) {
    if (open?.kind === 'top') open = null;
    $('top-panel').replaceChildren();
    return;
  }
  const said = topLine(top, editions);
  $('site-top-line').textContent = said.text;
  $('site-top-line').className = `site-top-line ${said.tone}`;
  const offered = manage && said.canChange && editions.some((e) => e.state === 'live' && e.folder);
  const button = $('top-open');
  button.hidden = !offered;
  button.setAttribute('aria-expanded', String(open?.kind === 'top'));
  button.disabled = switching || sending;
  if (!offered && open?.kind === 'top') open = null;
  $('top-panel').replaceChildren(...(open?.kind === 'top' ? [open.el] : []));
}

let switchingTimer = null;
// While a switch (or another write holding the server's lock) runs, the changing buttons wait, and the
// list is read again now and then until it ends.
function renderSwitching() {
  $('switching').hidden = !switching;
  // Making one waits too (the server would refuse it: edition-switching).
  if ($('create').textContent === words('editions.create.button')) $('create').disabled = switching;
  clearTimeout(switchingTimer);
  if (switching) switchingTimer = setTimeout(() => refresh(), 5000);
}

/** The list read again and drawn; null when it could not be read. */
async function refresh() {
  const res = await call('/editions');
  const list = readList(res);
  if (list === null) return null;
  apply(list);
  return list;
}

function apply(list) {
  editions = list.editions;
  switching = list.switching;
  lastSwitch = list.lastSwitch;
  standalone = list.standalone;
  unavailable = list.unavailable;
  current = firstTime() ? list.current : null;
  // There the next one's address name may be changed after (edition-rename.md §3.5): its note says so.
  if (standalone && $('new-id-note').dataset.hint !== NEW_ID_NOTE) {
    $('new-id-note').dataset.hint = NEW_ID_NOTE;
    if (!$('new-id-note').classList.contains('problem')) $('new-id-note').textContent = NEW_ID_NOTE;
  }
  $('first-field').hidden = !firstTime();
  if (firstTime()) fillFirst();
  view = { viewLink: list.viewLink ?? null, viewOff: list.viewOff ?? null, top: list.top ?? null, standalone: list.standalone };
  // The edition this page was opened in was taken off: the page is the live one's from now on, so going
  // back (and reloading) leads somewhere that is there.
  if (here !== null && !editions.some((e) => e.id === here) && liveOne() !== null) {
    here = liveOne().id;
    history.replaceState(null, '', `${root}e/${here}/editor/editions.html`);
  }
  keepFocus(() => {
    renderList();
    renderLastSwitch();
    renderTop();
  });
  renderSwitching();
  status($('status'), '');
}

// The list drawn again moves the open panel to the new row: what had the focus in it keeps it, and
// a field being typed in keeps its caret (the list is read again while one types: a switch running).
function keepFocus(draw) {
  const active = open !== null && open.el.contains(document.activeElement) ? document.activeElement : null;
  let range = null;
  try {
    range = active !== null && typeof active.selectionStart === 'number' ? [active.selectionStart, active.selectionEnd] : null;
  } catch {
    range = null;
  }
  draw();
  if (active === null || !active.isConnected || document.activeElement === active) return;
  active.focus({ preventScroll: true });
  if (range !== null) {
    try {
      active.setSelectionRange(...range);
    } catch {
      // Not a field with a caret.
    }
  }
}

// While a panel's write is being sent: the rows' buttons, the last switch's and every panel's
// "やめる" wait (set in place: drawing the list again would move the panel and its focus).
function sendingNow(on) {
  sending = on;
  for (const b of document.querySelectorAll('#edition-list .edition-tools button')) b.disabled = on || (switching && b.dataset.kind !== 'settings');
  $('undo-open').disabled = on || switching;
  $('top-open').disabled = on || switching;
  for (const b of document.querySelectorAll('.panel-cancel')) b.disabled = on;
  for (const b of document.querySelectorAll('.edition-private-tools button')) b.disabled = on || switching;
}

/** A panel's handler that sends a write: one at a time, the other buttons waiting while it runs. */
const sends = (fn) => async (event) => {
  event?.preventDefault?.();
  if (sending) return;
  sendingNow(true);
  try {
    await fn(event);
  } finally {
    sendingNow(false);
  }
};

/**
 * When no answer came to a write, the list is read again until it tells what happened ($check: "done",
 * "not-done", "running", or null when it could not be read); about five minutes, then "unknown".
 */
async function settle(check, onRunning) {
  for (let i = 0; i < 100; i++) {
    const res = await call('/editions');
    // Refused (signed out, not passed): it will not tell.
    if (res.ok !== true && ['forbidden', 'blocked', 'unauthenticated'].includes(res.reason)) return 'unknown';
    const list = readList(res);
    if (list !== null) apply(list);
    const outcome = await check(list);
    if (outcome === 'done' || outcome === 'not-done') return outcome;
    if (outcome === 'running') onRunning?.();
    await sleep(3000);
  }
  return 'unknown';
}

// ------------------------------------------------------------ a panel's parts

function panel(labelText) {
  const id = newId('p');
  const el = h('div', { class: 'edition-panel', role: 'group', 'aria-labelledby': id });
  el.append(h('h3', { id, text: labelText }));
  return el;
}

const line = (className = '') => h('p', { class: `posts-status ${className}`, role: 'status', 'aria-live': 'polite' });

// ------------------------------------------------------------ 設定 (editions.md §4)

const SETTING_FIELDS = [
  ['name', words('settings.field.name.label'), words('editions.settings.name-hint')],
  ['langs', words('settings.field.langs.label'), words('editions.settings.langs-hint')],
  ['nameEn', words('settings.field.name-en.label'), words('editions.settings.name-en-hint')],
  ['nameJa', words('settings.field.name-ja.label'), words('editions.settings.name-ja-hint')],
  ['blogTitle', words('settings.field.blog-title.label'), words('editions.settings.blog-title-hint')],
  ['icon', words('settings.field.icon.label'), words('editions.settings.icon-hint')],
  ['image', words('settings.field.image.label'), words('editions.settings.image-hint')],
  ['pageType', words('editions.settings.page-type'), words('editions.settings.page-type-hint')],
  // Search Console, Google Analytics and Google Tag Manager (analytics.md, tag-manager.md): pasted as
  // Google gives them; written only while the edition is shown to everyone.
  ['verification', words('settings.field.verification.label'), words('editions.settings.verification-hint')],
  ['analytics', words('settings.field.analytics.label'), words('editions.settings.analytics-hint')],
  ['tagManager', words('settings.field.tag-manager.label'), words('editions.settings.tag-manager-hint')],
];

function settingsPanel(e) {
  const el = panel(words('editions.tool.settings-of', { label: e.label }));
  const body = h('div', { class: 'edition-panel-body' }, text('p', 'posts-status', words('editions.settings.loading')));
  el.append(body);
  let loaded = null;
  let inputs = null;
  // Search Console's token and Google's IDs as they are sent (taken out of a paste, in capitals).
  const draft = () => Object.fromEntries(Object.entries(inputs ?? {}).map(([k, f]) => [k, SEARCH_KEYS.includes(k) ? searchValue(k, f.input.value) : f.input.value]));
  const dirty = () => loaded !== null && inputs !== null && !sameSettings(loaded.settings, draft());

  async function read() {
    body.replaceChildren(text('p', 'posts-status', words('editions.settings.loading')));
    const res = await call(`/editions/${e.id}/settings`);
    loaded = readSettings(res);
    if (loaded === null) {
      inputs = null;
      body.replaceChildren(text('p', 'posts-status error', manageRefusal(res, words('editions.settings.load-failed'))), h('p', { class: 'edition-tools' }, h('button', { type: 'button', text: words('settings.reload'), onclick: read })));
      return;
    }
    form();
  }

  function form() {
    const readOnly = loaded.atRoot || loaded.fromEnvironment || !editable(e);
    const before = loaded.problem === null ? loaded.settings : null;
    const notes = [];
    if (loaded.atRoot) {
      const there = text('a', '', words('settings.title'));
      there.href = `${root}editor/settings.html`;
      notes.push(h('p', { class: 'edition-note' }, wordsParts('editions.settings.at-root', { link: there })));
    } else if (loaded.fromEnvironment) notes.push(text('p', 'edition-note', words('editions.settings.by-server')));
    else if (!editable(e)) notes.push(text('p', 'edition-note', words('editions.refused.edition-past')));
    else if (e.state === 'past') notes.push(text('p', 'edition-note', words('editions.settings.past-folder', { folder: e.folder })));
    if (loaded.problem !== null) notes.push(text('p', 'edition-note problem', words('editions.settings.broken', { detail: loaded.problem })));
    inputs = {};
    const fields = [];
    for (const [key, label, hint] of SETTING_FIELDS) {
      let input;
      if (key === 'langs' || key === 'pageType') {
        const choices = key === 'langs' ? LANG_CHOICES : [['', words('settings.page-type.site')], ['article', words('settings.page-type.article')]];
        const value = loaded.settings[key];
        input = h('select', {}, choices.map(([v, w]) => h('option', { value: v, text: w })), choices.some(([v]) => v === value) ? null : h('option', { value, text: value }));
        input.value = value;
      } else {
        input = h('input', { value: loaded.settings[key], autocomplete: 'off', spellcheck: ['icon', 'image', ...SEARCH_KEYS].includes(key) ? 'false' : null, inputmode: key === 'icon' || key === 'image' ? 'url' : null, lang: key === 'nameEn' ? 'en' : null });
      }
      // A tag pasted whole: its value taken out at once (R2), before the form checks it; left, the
      // field shows what is sent (a small g typed, in capitals).
      if (SEARCH_KEYS.includes(key)) {
        const at = input;
        at.addEventListener('input', () => {
          const got = pastedFrom(key, at.value);
          if (got.picked) at.value = got.value;
        });
        at.addEventListener('change', () => {
          at.value = searchValue(key, at.value);
        });
      }
      inputs[key] = field(label, input, hint);
      fields.push(inputs[key].el);
    }
    const fieldset = h('fieldset', { class: 'edition-fields', disabled: readOnly }, h('legend', { class: 'sr-only', text: words('settings.title') }), fields);
    // What a site without a name does not use (a blog alone): not offered.
    const shown = () => {
      const langs = inputs.langs.input.value;
      const named = !(before !== null && before.name === '');
      for (const k of ['langs', 'icon', 'image', 'pageType']) inputs[k].el.hidden = !named;
      inputs.nameEn.el.hidden = !named || otherNameKey(langs) !== 'nameEn';
      inputs.nameJa.el.hidden = !named || otherNameKey(langs) !== 'nameJa';
    };
    const done = line();
    const save = h('button', { type: 'submit', class: 'primary', text: words('settings.save') });
    const back = h('button', { type: 'button', text: words('settings.undo'), hidden: true });
    const close = h('button', { type: 'button', class: 'panel-cancel', text: words('common.close'), onclick: () => toggle('settings', e) });
    const live = e.state === 'live' && !readOnly ? text('p', 'edition-note', words('edition.note.live')) : null;
    let tried = false;
    const check = () => {
      const problems = settingsProblems(draft(), before);
      for (const [k, f] of Object.entries(inputs)) fieldNote(f.input, f.note, tried ? problems[k] ?? null : null);
      // A blog given to a site: the server allows it only while none of its pages would become a post.
      if (before !== null && before.blogTitle === '' && inputs.blogTitle.input.value.trim() !== '' && problems.blogTitle === undefined) {
        inputs.blogTitle.note.textContent = words('editions.settings.blog-note');
      }
      back.hidden = !dirty();
      return problems;
    };
    const f = h('form', { class: 'edition-form', novalidate: '' }, notes, fieldset);
    if (!readOnly) f.append(...[live, h('div', { class: 'form-actions' }, save, back, close, done)].filter(Boolean));
    else f.append(h('div', { class: 'form-actions' }, close));
    f.addEventListener('input', () => {
      shown();
      check();
    });
    back.addEventListener('click', () => {
      for (const [k, fi] of Object.entries(inputs)) fi.input.value = loaded.settings[k];
      tried = false;
      shown();
      check();
      status(done, '');
    });
    f.addEventListener('submit', sends(async (event) => {
      event.preventDefault();
      tried = true;
      const problems = check();
      const first = Object.keys(problems)[0];
      if (first !== undefined) {
        inputs[first].input.focus();
        status(done, words('editions.settings.wrong'), 'error');
        return;
      }
      if (!dirty()) {
        status(done, words('settings.save.unchanged'));
        return;
      }
      const sent = draft();
      save.disabled = true;
      save.textContent = words('settings.save.progress');
      status(done, live === null ? words('settings.save.progress') : words('editions.settings.saving-live'));
      const res = await call(`/editions/${e.id}/settings`, settingsBody(sent, loaded.hash), { key: e.key });
      save.disabled = false;
      save.textContent = words('settings.save');
      if (res.ok === true) {
        open = null;
        el.remove();
        renderList();
        const rewrote = Number.isInteger(res.rewrote) && res.rewrote > 0 ? words('editions.settings.rewrote', { count: res.rewrote }) : '';
        if (typeof res.unserved === 'string') notify(words('editions.settings.saved-unserved', { label: e.label, detail: res.unserved }), 'warn');
        else notify(sentences(words('editions.settings.saved', { label: e.label }), rewrote));
        return;
      }
      if (res.reason === 'no-answer') {
        status(done, words('editions.settings.no-answer'));
        const outcome = await settle(async (list) => {
          if (list === null) return null;
          if (list.switching) return 'running';
          const again = readSettings(await call(`/editions/${e.id}/settings`));
          return again === null ? null : sameSettings(again.settings, sent) ? 'done' : 'not-done';
        });
        if (outcome === 'done') {
          open = null;
          el.remove();
          renderList();
          notify(words('editions.settings.saved-confirmed', { label: e.label }));
        } else {
          status(done, outcome === 'not-done' ? words('editions.settings.not-saved') : words('editions.settings.unknown'), 'error');
        }
        return;
      }
      const why = settingsRefusal(res);
      if (why.field !== null && inputs[why.field]) {
        inputs[why.field].el.hidden = false;
        fieldNote(inputs[why.field].input, inputs[why.field].note, why.text);
        inputs[why.field].input.focus();
        status(done, words('editions.settings.failed'), 'error');
        return;
      }
      status(done, why.text, 'error');
      // Another changed them first: read again (what was typed here is let go).
      if (res.reason === 'settings-changed') done.append(' ', h('button', { type: 'button', text: words('settings.reload'), onclick: read }));
    }));
    body.replaceChildren(f);
    shown();
    check();
  }

  read();
  return { el, dirty };
}

// ------------------------------------------------------------ 外す (editions.md §8.1)

function removePanel(e) {
  const el = panel(words('editions.tool.remove-of', { label: e.label }));
  const typed = field(words('editions.remove.confirm', { id: e.id }), h('input', { autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false' }));
  const go = h('button', { type: 'submit', class: 'danger', text: words('editions.tool.remove'), disabled: true });
  const done = line();
  const f = h('form', { class: 'edition-form', novalidate: '' },
    impactNote({ affects: words('editions.impact.remove', { label: e.label }), undo: words('editions.impact.remove-undo') }),
    text('p', '', words('editions.remove.lead')),
    typed.el,
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: words('common.cancel'), onclick: () => toggle('remove', e) }), done));
  typed.input.addEventListener('input', () => {
    go.disabled = typed.input.value.trim() !== e.id;
  });
  const gone = (to) => {
    notify(to ? words('editions.remove.done-kept', { label: e.label, path: to }) : words('editions.remove.done', { label: e.label }));
  };
  f.addEventListener('submit', sends(async (event) => {
    event.preventDefault();
    if (typed.input.value.trim() !== e.id) return;
    go.disabled = true;
    go.textContent = words('editions.remove.progress-button');
    status(done, words('editions.remove.progress'));
    const res = await call(`/editions/${e.id}/remove`, { confirm: e.id }, { key: e.key });
    go.textContent = words('editions.tool.remove');
    if (res.ok === true) {
      open = null;
      await refresh();
      gone(typeof res.removedTo === 'string' ? res.removedTo : null);
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, words('editions.remove.no-answer'));
      const outcome = await settle(async (list) => removeOutcome(list, e.id));
      if (outcome === 'done') {
        open = null;
        renderList();
        gone(null);
        return;
      }
      go.disabled = false;
      status(done, outcome === 'not-done' ? words('editions.remove.not-done') : words('editions.remove.unknown'), 'error');
      return;
    }
    go.disabled = false;
    status(done, manageRefusal(res, words('editions.remove.failed')), 'error');
  }));
  el.append(f);
  return { el, dirty: () => false };
}

// ------------------------------------------------------------ 名前を変更 (edition-rename.md §3.5, §4.4)

function renamePanel(e) {
  const el = panel(words('editions.rename.heading', { label: e.label }));
  const label = field(words('editions.field.label'), h('input', { maxlength: '60', autocomplete: 'off', value: e.label }), words('editions.rename.label-hint'));
  const id = field(words('editions.field.id'), h('input', { maxlength: '32', autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', inputmode: 'url', value: e.id }), words('editions.rename.id-hint'));
  const site = text('p', 'posts-hint', renameSiteNote(e));
  // Its public folder (§4.4): only one that has one (a past one at the site's root, one in its own folder).
  const folderNow = publicFolderOf(e);
  const folder = folderNow === null ? null : field(words('editions.rename.folder'), h('input', { maxlength: '129', autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', inputmode: 'url', value: folderNow }),
    words(e.folder ? 'editions.rename.folder-hint-one' : 'editions.rename.folder-hint-two', { place: e.url ?? words('editions.state.site-folder', { folder: folderNow }) }));
  // What changes, as its look says it (the server's: before → after).
  const changes = h('div', { class: 'edition-plan', 'aria-live': 'polite' });
  const keepId = newId('r');
  const keep = h('input', { type: 'checkbox', id: keepId, checked: true });
  const keepNote = text('p', 'posts-hint', redirectNote(true));
  const keepBox = h('div', { class: 'form-field form-choices' }, h('label', { for: keepId }, keep, ' ', words('editions.rename.redirect')), keepNote);
  // The public folder's part: what its look says, whether its old address sends on, the name tag typed.
  const moveId = newId('r');
  const move = h('input', { type: 'checkbox', id: moveId, checked: true });
  const moveNote = text('p', 'posts-hint', folderRedirectNote(true, e.url));
  const moveBox = h('div', { class: 'form-field form-choices' }, h('label', { for: moveId }, move, ' ', words('editions.rename.redirect')), moveNote);
  const look = h('div', { class: 'switch-look', 'aria-live': 'polite' });
  const confirm = field(words('editions.confirm.label', { label: e.label }), h('input', { autocomplete: 'off' }));
  const folderPart = folder === null ? null : h('div', { class: 'switch-go', hidden: true },
    text('h4', '', words('editions.rename.folder-heading')),
    text('p', '', words('editions.rename.folder-lead')),
    look, moveBox, confirm.el);
  const go = h('button', { type: 'submit', class: 'primary', text: words('editions.tool.rename'), disabled: true });
  const why = text('p', 'posts-hint', '');
  const done = line();
  const f = h('form', { class: 'edition-form', novalidate: '' }, label.el, id.el, site, changes, keepBox, ...(folder === null ? [] : [folder.el, folderPart]),
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: words('common.cancel'), onclick: () => toggle('rename', e) }), done), why);
  const typed = () => ({ label: label.input.value, id: id.input.value.trim(), redirect: keep.checked, ...(folder === null ? {} : { folder: folder.input.value.trim(), folderRedirect: move.checked, confirm: confirm.input.value }) });

  let asked = 0;
  let timer = null;
  let running = false;
  // The public folder's look as last answered, and what was asked for it (a change asks again).
  let folderLook = null;
  let lookedWith = null;
  const movesFolder = (t) => folder !== null && t.folder !== folderNow && publicFolderProblem(t.folder, e) === null;
  const lookKey = (t) => JSON.stringify(renameBody(e, t, true));

  function drawLook(res) {
    if (res.ok !== true) {
      redraw(look, [text('p', 'plan-line problem', sentences(words('editions.check-failed'), renameRefusal(res).text))]);
      return;
    }
    const p = readFolderLook(res.folder);
    const problems = renameProblemLines(res.problems);
    const parts = [];
    if (problems.length > 0) {
      parts.push(h('div', { class: 'switch-problems', role: 'alert' }, text('p', '', words('editions.rename.blocked')), h('ul', {}, problems.map((x) => text('li', '', x)))));
    } else if (res.ready === true) {
      parts.push(text('p', 'posts-status ok', words('editions.rename.ready', { label: e.label })));
    }
    if (p !== null && !p.private && p.redirect && p.stubs.count > 0) {
      parts.push(h('section', { class: 'switch-part' },
        text('h4', '', words('editions.stubs.heading', { count: p.stubs.count })),
        text('p', 'posts-hint', words('editions.rename.stubs-note', { from: p.from, to: p.to })),
        p.stubs.sample.length > 0 ? h('details', {}, h('summary', { text: words('editions.stubs.sample') }), h('ul', { class: 'switch-plain' }, p.stubs.sample.map((s) => text('li', '', `${s.path} → ${s.to}`)))) : null));
    }
    if (p !== null && p.moved > 0) parts.push(text('p', 'posts-hint', words('editions.rename.stubs-moved', { count: p.moved })));
    if (p !== null && p.notes.length > 0) {
      parts.push(h('section', { class: 'switch-part' }, text('h4', '', words('editions.rename.after')), h('ul', { class: 'switch-plain' }, p.notes.map((x) => text('li', '', endSentence(x))))));
    }
    redraw(look, parts);
  }

  // The button, and why it waits: a change; with the public folder, its look ready and fresh, the name tag typed.
  function setGo() {
    const t = typed();
    const problems = renameProblems(t, e, editions);
    const wrong = problems.label !== null || problems.id !== null || (folder !== null && publicFolderProblem(t.folder, e) !== null);
    let reason = '';
    if (running) reason = '';
    else if (switching) reason = words('editions.wait.switching');
    else if (wrong) reason = '';
    else if (!renameChanges(e, t)) reason = folder === null ? words('editions.rename.wait-change') : words('editions.rename.wait-change-folder');
    else if (movesFolder(t)) {
      if (folderLook === null || lookedWith !== lookKey(t)) reason = words('editions.rename.wait-check');
      else if (folderLook.ok !== true || folderLook.ready !== true) reason = words('editions.rename.wait-problems');
      else if (t.confirm.trim() !== e.label) reason = words('editions.wait.label', { label: e.label });
    }
    go.disabled = running || wrong || reason !== '' || !renameChanges(e, t);
    why.textContent = reason;
  }

  // What is typed checked as the server checks it; the addresses that change asked of the server a
  // moment after (the last one asked wins).
  function gate() {
    const t = typed();
    const problems = renameProblems(t, e, editions);
    fieldNote(label.input, label.note, problems.label);
    fieldNote(id.input, id.note, problems.id);
    const folderWrong = folder === null ? null : publicFolderProblem(t.folder, e);
    if (folder !== null) fieldNote(folder.input, folder.note, folderWrong);
    const moving = problems.id === null && t.id !== e.id;
    const moved = movesFolder(t);
    keepBox.hidden = !moving;
    keepNote.textContent = redirectNote(keep.checked);
    if (folderPart !== null) folderPart.hidden = !moved;
    // The site's address does change with its public folder.
    site.hidden = moved;
    moveNote.textContent = folderRedirectNote(move.checked, e.url);
    clearTimeout(timer);
    asked++;
    if (!moved) {
      folderLook = null;
      lookedWith = null;
    }
    if ((!moving && !moved) || problems.label !== null || problems.id !== null || folderWrong !== null) {
      changes.replaceChildren();
      setGo();
      return;
    }
    const n = asked;
    const key = lookKey(t);
    if (moved && lookedWith !== key) {
      look.classList.add('loading');
      redraw(look, [text('p', 'posts-hint', words('editions.checking'))]);
    }
    setGo();
    timer = setTimeout(async () => {
      const res = await call(`/editions/${e.id}/rename`, renameBody(e, t, true), { key: e.key });
      if (n !== asked) return;
      look.classList.remove('loading');
      const problem = !moved && Array.isArray(res.problems) ? res.problems.find((x) => typeof x?.message === 'string') : null;
      if (moved) {
        folderLook = res;
        lookedWith = key;
        drawLook(res);
      }
      if (res.ok !== true || problem) {
        changes.replaceChildren(text('p', 'plan-line problem', problem ? endSentence(problem.message) : sentences(words('editions.rename.look-failed'), renameRefusal(res).text)));
        setGo();
        return;
      }
      const lines = changeLines(res.changes);
      changes.replaceChildren(...(lines.length === 0 ? [] : [text('p', '', words('editions.rename.changes')), h('ul', {}, lines.map((x) => text('li', '', x)))]));
      setGo();
    }, moved ? 300 : 200);
  }
  for (const input of [label.input, id.input, ...(folder === null ? [] : [folder.input])]) {
    input.addEventListener('input', () => {
      status(done, '');
      gate();
    });
  }
  keep.addEventListener('change', gate);
  move.addEventListener('change', gate);
  confirm.input.addEventListener('input', setGo);
  gate();

  f.addEventListener('submit', sends(async (event) => {
    event.preventDefault();
    const t = typed();
    const problems = renameProblems(t, e, editions);
    if (problems.label !== null || problems.id !== null || !renameChanges(e, t) || go.disabled) return;
    const moved = movesFolder(t);
    running = true;
    setGo();
    go.textContent = words('editions.changing');
    status(done, moved ? words('editions.rename.progress-folder') : words('editions.rename.progress'));
    const res = await call(`/editions/${e.id}/rename`, renameBody(e, t), { key: e.key });
    go.textContent = words('editions.tool.rename');
    running = false;
    const finished = async (details = []) => {
      // The page opened at its old address goes on at the new one (reloaded, it is there).
      if (here === e.id && t.id !== e.id) {
        here = t.id;
        history.replaceState(null, '', `${root}e/${here}/editor/editions.html`);
      }
      open = null;
      await refresh();
      // A private one's pages not written again with its new view (the server said why): said too.
      const unwritten = typeof res.notRewritten === 'string' && typeof res.message === 'string' ? endSentence(res.message) : null;
      notify(sentences(renameDone(e, t), unwritten), unwritten === null ? 'ok' : 'warn', details);
    };
    if (res.ok === true) {
      const left = Array.isArray(res.leftInFolder) ? res.leftInFolder.filter((x) => typeof x === 'string') : [];
      await finished([
        left.length > 0 ? words('editions.rename.left', { folder: folderNow, items: listOf(left.slice(0, 5), left.length > 5) }) : '',
        typeof res.rootNotWritten === 'string' ? words('editions.rename.root-not-written', { detail: res.rootNotWritten }) : '',
      ].filter(Boolean));
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, words('editions.no-answer.changing'));
      const outcome = await settle(async (list) => renameOutcome(list, t), () => status(done, words('editions.wait.running')));
      if (outcome === 'done') {
        await finished();
        return;
      }
      gate();
      status(done, outcome === 'not-done' ? words('editions.rename.not-done') : words('editions.no-answer.changed-unknown'), 'error');
      return;
    }
    if (res.reason === 'rename-failed') {
      open = null;
      await refresh();
      notify(res.recovered === true
        ? words('editions.rename.reverted', { label: e.label, folder: folderNow })
        : words('editions.rename.broken'), 'error', [typeof res.message === 'string' ? res.message : '', ...(Array.isArray(res.errors) ? res.errors.filter((x) => typeof x === 'string') : [])].filter(Boolean));
      return;
    }
    if (res.reason === 'not-ready') {
      // The answer is the look as it is now: shown, and the rename waits for it.
      folderLook = { ok: true, ready: false, problems: res.problems, folder: res };
      lookedWith = lookKey(t);
      drawLook(folderLook);
    }
    gate();
    const refused = renameRefusal(res);
    const at = { label, id, folder, confirm }[refused.field] ?? null;
    if (at !== null) {
      fieldNote(at.input, at.note, refused.text);
      at.input.focus();
      status(done, '');
    } else {
      status(done, refused.text, 'error');
    }
  }));
  el.append(f);

  // The old ids still sent on to it (§3.3), and the old public folders (§4.3): each may stop, its
  // address then leading nowhere and its name free for another edition.
  const dropList = (title, hint, olds, shown, bodyOf, asked, said) => {
    const out = line();
    const rows = olds.map((old) => h('li', {},
      text('span', '', `${shown(old)} `),
      h('button', {
        type: 'button', 'data-kind': 'drop', text: words('editions.redirect.drop'), 'aria-label': words('editions.redirect.drop-of', { name: old }), disabled: sending || switching,
        onclick: sends(async () => {
          if (!window.confirm(asked(old))) return;
          status(out, words('editions.redirect.dropping'));
          const res = await call(`/editions/${e.id}/rename`, bodyOf(old), { key: e.key });
          if (res.ok === true) {
            open = null;
            await refresh();
            notify(said(old, res));
            return;
          }
          status(out, res.reason === 'no-answer'
            ? words('editions.redirect.no-answer')
            : renameRefusal(res).text, 'error');
        }),
      })));
    return h('section', { class: 'edition-private-tools' }, text('h4', '', title), text('p', 'posts-hint', hint), h('ul', { class: 'edition-renamed-from' }, rows), out);
  };
  if ((e.renamedFrom ?? []).length > 0) {
    el.append(dropList(words('editions.redirect.ids-heading'), words('editions.redirect.ids-hint'), e.renamedFrom,
      (old) => `${root}e/${old}/editor/`, (old) => ({ dropRedirect: old }),
      (old) => words('editions.redirect.id-ask', { name: old }),
      (old) => words('editions.redirect.id-done', { name: old })));
  }
  if ((e.folderRenamedFrom ?? []).length > 0) {
    el.append(dropList(words('editions.redirect.folders-heading'), words('editions.redirect.folders-hint'), e.folderRenamedFrom,
      (old) => words('editions.state.site-folder', { folder: old }), (old) => ({ dropFolderRedirect: old }),
      (old) => words('editions.redirect.folder-ask', { folder: old }),
      (old, res) => sentences(words('editions.redirect.folder-done', { folder: old }), Array.isArray(res.leftInFolder) && res.leftInFolder.length > 0 && words('editions.redirect.folder-left', { folder: old }))));
  }
  return { el, dirty: () => renameChanges(e, typed()), first: label.input };
}

// ------------------------------------------------------------ 見せ方 (editions.md §5.1, §5.2, §8.6)

function visibilityPanel(e) {
  // Its name tag typed before it is made private: the live one stopped, and the one the site's top
  // sends to (§14.14: the top then says the site is stopped).
  const stopping = (to) => needsConfirm(e, to, view);
  const el = panel(words('editions.tool.visibility-of', { label: e.label }));
  el.append(text('p', '', words('editions.visibility.now', { visibility: visibilityBadge(e) })));
  const name = newId('v');
  const choices = h('fieldset', { class: 'form-field form-choices' }, h('legend', { text: words('editions.visibility.choose') }));
  for (const c of visibilityChoices(e, view)) {
    const marks = [c.value === e.visibility && words('editions.current'), c.own && words('editions.visibility.own')].filter(Boolean).join(words('editions.separator'));
    choices.append(h('label', {},
      h('input', { type: 'radio', name, value: c.value, checked: c.value === e.visibility }),
      ' ', c.label, marks !== '' && words('editions.visibility.marks', { marks }), ' ',
      text('span', 'choice-note', c.note)));
  }
  const chosen = () => choices.querySelector('input:checked')?.value ?? e.visibility;
  const effects = h('div', { class: 'edition-plan', 'aria-live': 'polite' });
  // Said only while what is chosen stops what people see now.
  const impact = impactNote({ affects: words('editions.impact.stop', { label: e.label }), undo: words('editions.impact.stop-undo') });
  const typed = field(words(e.state === 'live' ? 'editions.confirm.live' : 'editions.confirm.label', { label: e.label }), h('input', { autocomplete: 'off', spellcheck: 'false' }));
  typed.el.hidden = true;
  const go = h('button', { type: 'submit', class: 'primary', text: words('editions.visibility.change'), disabled: true });
  const why = text('p', 'posts-hint', '');
  const done = line();
  const f = h('form', { class: 'edition-form', novalidate: '' }, choices, impact, effects, typed.el,
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: words('common.cancel'), onclick: () => toggle('visibility', e) }), done), why);

  // What changing it does, said before it is sent; the button says what it does, and why it waits.
  function gate() {
    const to = chosen();
    const lines = visibilityEffects(e, to, view);
    effects.replaceChildren(...(lines.length === 0 ? [] : [text('p', '', words('editions.visibility.effects')), h('ul', {}, lines.map((x) => text('li', '', x)))]));
    impact.hidden = !stopping(to);
    typed.el.hidden = !stopping(to);
    go.className = stopping(to) ? 'danger' : 'primary';
    go.textContent = stopping(to) ? (e.state === 'live' ? words('editions.visibility.stop') : words('editions.visibility.make-private')) : e.state === 'live' && e.visibility === 'private' && to !== 'private' ? words('editions.visibility.resume') : words('editions.visibility.change');
    const reason = to === e.visibility ? words('editions.visibility.wait-same')
      : stopping(to) && typed.input.value.trim() !== e.label ? words('editions.wait.label-any') : '';
    // While one is sent the button is held by the send itself (sends() refuses a second one): after a
    // refusal it is ready again at once.
    go.disabled = reason !== '' || switching;
    why.textContent = switching ? words('editions.wait.switching') : reason;
  }
  choices.addEventListener('change', () => {
    status(done, '');
    gate();
  });
  typed.input.addEventListener('input', gate);
  gate();

  f.addEventListener('submit', sends(async (event) => {
    event.preventDefault();
    const to = chosen();
    if (to === e.visibility || (stopping(to) && typed.input.value.trim() !== e.label)) return;
    go.disabled = true;
    const was = go.textContent;
    go.textContent = words('editions.changing');
    status(done, words('editions.visibility.progress'));
    const res = await call(`/editions/${e.id}/visibility`, visibilityBody(to, stopping(to) ? typed.input.value.trim() : ''), { key: e.key });
    go.textContent = was;
    if (res.ok === true) {
      const said = visibilityDone(res, e, to, view);
      open = null;
      await refresh();
      notify(said.words, 'ok', said.details);
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, words('editions.no-answer.changing'));
      const outcome = await settle(async (list) => visibilityOutcome(list, e.id, to), () => status(done, words('editions.wait.running')));
      if (outcome === 'done') {
        open = null;
        renderList();
        notify(visibilityDone({ changed: true }, e, to, view).words);
        return;
      }
      gate();
      status(done, outcome === 'not-done' ? words('editions.visibility.not-done') : words('editions.no-answer.changed-unknown'), 'error');
      return;
    }
    gate();
    status(done, visibilityRefusal(res, e, view), 'error');
  }));
  el.append(f);

  // While it is private: what WGE left where it was served, and the cookies given before (§5.1).
  if (e.visibility === 'private') {
    const said = line();
    const ask = (body, okWords) => sends(async () => {
      status(said, words('editions.private.sending'));
      const res = await call(`/editions/${e.id}/visibility`, { visibility: 'private', ...body }, { key: e.key });
      if (res.ok === true) {
        const out = okWords(res);
        open = null;
        await refresh();
        notify(out.words, 'ok', out.details);
        return;
      }
      status(said, res.reason === 'no-answer'
        ? words('editions.private.no-answer')
        : manageRefusal(res, words('editions.refused.failed')), 'error');
    });
    el.append(h('section', { class: 'edition-private-tools' },
      text('h4', '', words('editions.private.heading')),
      h('div', { class: 'tool-row' },
        h('button', { type: 'button', 'data-kind': 'sweep', text: words('editions.private.sweep'), disabled: sending || switching, onclick: ask({ sweep: true }, (res) => sweepDone(res, e, view)) }),
        text('p', 'posts-hint', e.folder ? words('editions.private.sweep-folder', { folder: e.folder }) : words(e.state === 'live' ? 'editions.private.sweep-top' : 'editions.private.sweep-before'))),
      // A server on its own lets in whoever is signed in: signing out or a stopped account ends it.
      standalone ? '' : h('div', { class: 'tool-row' },
        h('button', { type: 'button', 'data-kind': 'revoke', text: words('editions.private.revoke'), disabled: sending || switching, onclick: ask({ revoke: true }, (res) => ({ words: revokeDone(res, e), details: [] })) }),
        text('p', 'posts-hint', words('editions.private.revoke-note'))),
      said));
  }
  return { el, dirty: () => chosen() !== e.visibility || typed.input.value.trim() !== '', first: choices.querySelector('input:checked') };
}

// ------------------------------------------------------------ the files the server did not write (§9, §14.4)

// Where a switch or the move to folders puts what is chosen: the past one's folder, or its own.
const PAST_FOLDER = {
  copy: words('editions.files.past-copy'),
  retire: words('editions.files.past-retire'),
  hint: words('editions.files.past-hint'),
};
const OWN_FOLDER = {
  copy: words('editions.files.own-copy'),
  retire: words('editions.files.own-retire'),
  hint: words('editions.files.own-hint'),
};

/**
 * The files and folders the server did not write (the look's rootOther and outside), each with its
 * choice: not copied, copied, or copied and taken off the root (copied at first where a page links to
 * it); and, when there are too many to list, a path typed by hand. $state: { key (the panel's), files
 * (per path, what is not the first choice), extra (paths typed), ask (the look asked again) }; $into:
 * the words of where they go.
 */
function fileSection(p, state, into) {
  const { key, files, extra, ask } = state;
  const rows = fileRows(p);
  const typedRows = extra.filter((x) => !rows.some((r) => r.path === x));
  const fileRow = (r, typed) => {
    const notes = [];
    if (r.kind === 'dir') notes.push(words('editions.files.dir'));
    if (!r.exists) notes.push(words('editions.files.absent'));
    if (r.referenced === false && r.pages.length === 0 && r.inside.length === 0) notes.push(words('editions.files.unlinked'));
    if (r.pages.length > 0) notes.push(words('editions.files.linked-from', { items: listOf(r.pages) }));
    if (r.inside.length > 0) notes.push(words('editions.files.linked-inside', { items: listOf(r.inside.map((x) => x.path)) }));
    const li = h('li', { class: 'switch-item', 'data-path': r.path }, h('span', { class: 'switch-path' }, r.path, notes.map((n) => text('span', 'switch-note', n))));
    if (!r.exists) {
      li.append(text('span', 'switch-note', words('editions.files.absent-note')));
      return li;
    }
    const choices = [...(typed ? [] : [['none', words('editions.files.none')]]), ['copy', into.copy], ['retire', into.retire]];
    const group = h('span', { class: 'switch-choices', role: 'radiogroup', 'aria-label': words('editions.files.choose', { path: r.path }) },
      choices.map(([v, w]) => h('label', {}, h('input', { type: 'radio', name: `file-${key}-${r.path}`, value: v, checked: (files[r.path] ?? firstChoice(r)) === v, onchange: () => {
        if (v === firstChoice(r)) delete files[r.path];
        else files[r.path] = v;
        ask();
      } }), ` ${w}`)));
    if (typed) {
      group.append(h('button', { type: 'button', text: words('editions.files.leave-out'), 'data-key': `drop-${r.path}`, onclick: () => {
        extra.splice(extra.indexOf(r.path), 1);
        delete files[r.path];
        ask(0);
      } }));
    }
    li.append(group);
    return li;
  };
  const fileList = h('ul', { class: 'switch-list' });
  for (const r of rows) fileList.append(fileRow(r, false));
  for (const x of typedRows) fileList.append(fileRow({ path: x, kind: null, exists: true, copyable: true, referenced: null, pages: [], inside: [] }, true));
  const section = h('section', { class: 'switch-part' },
    text('h4', '', words('editions.files.heading')),
    text('p', 'posts-hint', into.hint),
    p.unread > 0 ? text('p', 'posts-hint', words('editions.files.unread', { count: p.unread })) : '',
    rows.length === 0 && typedRows.length === 0 ? text('p', 'posts-hint', words('editions.files.empty')) : fileList);
  if (p.rootOtherTruncated) {
    const typed = field(words('editions.files.more'), h('input', { autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', 'data-key': 'typed-path' }), words('editions.files.more-hint'));
    const add = h('button', { type: 'button', text: words('editions.files.add'), 'data-key': 'typed-add' });
    add.addEventListener('click', () => {
      const path = rootPathOf(typed.input.value);
      if (path === null) {
        fieldNote(typed.input, typed.note, words('editions.files.path-form'));
        return;
      }
      if (!extra.includes(path) && !rows.some((r) => r.path === path)) extra.push(path);
      if (!files[path] || files[path] === 'none') files[path] = 'copy';
      ask(0);
    });
    section.append(h('div', { class: 'switch-add' }, typed.el, add));
  }
  return section;
}

/** The links that break as chosen now, with where they are; nothing where none does. It stops nothing. */
function brokenLinks(p, into) {
  if (p.broken.count === 0) return [];
  const more = p.broken.count - p.broken.items.length;
  return [h('div', { class: 'switch-broken', role: 'status' },
    text('p', '', words('editions.files.broken', { count: p.broken.count })),
    h('ul', {}, p.broken.items.map((x) => h('li', {}, h('strong', { text: x.path }),
      text('span', 'switch-note', words('editions.files.linked-from', { items: listOf(x.pages) })),
      x.copyable ? '' : text('span', 'switch-note', words('editions.files.broken-cannot')))),
    more > 0 ? text('li', '', words('editions.files.broken-more', { count: more })) : ''),
    text('p', '', words('editions.files.broken-how', { copy: into.copy, retire: into.retire })))];
}

/** The look drawn again keeps the focus where it was (a choice just made). */
function redraw(look, parts) {
  const active = document.activeElement;
  const key = active?.closest?.('.switch-look') === look ? `${active.name}|${active.value}|${active.dataset.key ?? ''}` : null;
  look.replaceChildren(...parts);
  if (key !== null) {
    for (const input of look.querySelectorAll('input, button')) {
      if (`${input.name}|${input.value}|${input.dataset.key ?? ''}` === key) {
        input.focus();
        break;
      }
    }
  }
}

// ------------------------------------------------------------ 入れ替え (editions.md §9)

function switchPanel(e) {
  const live = liveOne();
  // The live one in its own folder (§14.7, §14.12): the new one goes to a folder of its own, named here
  // (its id at first); the live one stays in its folder as it is, and no post moves.
  const between = Boolean(live.folder);
  const el = panel(words('editions.switch.heading', { label: e.label }));
  el.append(impactNote({ affects: words('editions.impact.switch', { label: e.label, live: live.label }), undo: words('editions.impact.switch-undo') }));
  el.append(text('p', '', between
    ? words('editions.switch.lead-between', { live: live.label, folder: live.folder, label: e.label })
    : words('editions.switch.lead', { live: live.label })));
  const taken = between ? foldersTaken(editions, e.id) : editions.filter((x) => x.state === 'past' && x.archivePath).map((x) => x.archivePath.split('/')[0]);
  const pathProblem = (path) => (between ? folderProblem(path, taken) : archivePathProblem(path, taken));
  const archive = field(between ? words('editions.switch.folder') : words('editions.switch.archive'), h('input', { value: between ? e.id : live.id, autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false' }));
  // The site's address: the live one's without its folder.
  const siteUrl = between && live.url?.endsWith(`/${live.folder}/`) ? live.url.slice(0, -live.folder.length - 1) : null;
  const archiveHint = () => {
    const path = archive.input.value.trim();
    if (between) return siteUrl ? words('editions.switch.seen-at', { label: e.label, url: `${siteUrl}${path}/` }) : words('editions.switch.seen-in', { label: e.label, folder: path });
    return live.url ? words('editions.switch.kept-at', { url: `${live.url.replace(/\/?$/, '/')}${path}/` }) : words('editions.switch.kept-in', { folder: path });
  };
  archive.note.textContent = archiveHint();
  const again = h('button', { type: 'button', text: words('editions.check-again') });
  const lookLine = line();
  const look = h('div', { class: 'switch-look' });
  el.append(archive.el, h('p', { class: 'edition-tools' }, again), lookLine, look);

  // What was chosen: per path of the root (where it is not the first choice), per prepared post; paths typed by hand.
  const files = {};
  const posts = {};
  const extra = [];
  let preview = null;
  let previewedWith = null;
  let asked = 0;
  let timer = null;
  let running = false;
  const body = () => (between ? folderSwitchBody({ folder: archive.input.value, posts }) : switchBody({ archivePath: archive.input.value, files: filesChosen(preview, files), posts }));
  const fresh = () => preview !== null && previewedWith === JSON.stringify(body());

  // The last part: the new live one's name tag typed, then the switch.
  const confirm = field(words('editions.confirm.next', { label: e.label }), h('input', { autocomplete: 'off' }));
  const go = h('button', { type: 'button', class: 'primary', text: words('editions.tool.switch'), disabled: true });
  const why = text('p', 'posts-hint', '');
  const done = line();
  el.append(h('div', { class: 'switch-go' },
    text('h4', '', words('editions.switch.go-heading')),
    text('p', '', words('editions.switch.go-note', { label: e.label })),
    confirm.el,
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: words('common.cancel'), onclick: () => toggle('switch', e) })),
    why, done));

  // Whether the switch may be pressed, and why not.
  function gate() {
    let reason = '';
    if (running) reason = '';
    else if (pathProblem(archive.input.value.trim()) !== null) reason = words('editions.wait.folder');
    else if (preview === null) reason = words('editions.switch.wait-check');
    else if (!fresh()) reason = words('editions.wait.stale');
    else if (!preview.ready) reason = words('editions.switch.wait-problems');
    else if (confirm.input.value.trim() !== e.label) reason = words('editions.wait.label', { label: e.label });
    go.disabled = running || reason !== '';
    why.textContent = reason;
  }
  confirm.input.addEventListener('input', gate);

  // The look, asked again a moment after the choices change (the last one asked wins).
  function ask(wait = 300) {
    clearTimeout(timer);
    gate();
    const problem = pathProblem(archive.input.value.trim());
    fieldNote(archive.input, archive.note, problem);
    if (problem === null) archive.note.textContent = archiveHint();
    if (problem !== null) {
      // A look asked before is let go: it was for another folder.
      asked++;
      preview = null;
      look.classList.remove('loading');
      look.replaceChildren();
      status(lookLine, '');
      gate();
      return;
    }
    timer = setTimeout(async () => {
      const n = ++asked;
      const sent = body();
      look.classList.add('loading');
      status(lookLine, words('editions.checking'));
      const res = await call(`/editions/${e.id}/switch/preview`, sent, { key: e.key });
      if (n !== asked) return;
      const p = readPreview(res);
      if (p === null) {
        preview = null;
        look.classList.remove('loading');
        look.replaceChildren();
        status(lookLine, res.reason === 'no-answer' ? words('editions.check-no-answer') : manageRefusal(res, words('editions.check-failed')), 'error');
        gate();
        return;
      }
      preview = p;
      previewedWith = JSON.stringify(sent);
      // Its rows choose the linked files to copy: looked at again with them, before anything is shown.
      if (!fresh()) {
        ask(0);
        return;
      }
      look.classList.remove('loading');
      status(lookLine, '');
      drawLook();
      gate();
    }, wait);
  }
  archive.input.addEventListener('input', () => ask());
  again.addEventListener('click', () => ask(0));

  const drawLook = () => redraw(look, lookParts());

  function lookParts() {
    const p = preview;
    const parts = [];
    const from = p.from?.label ?? live.label;
    if (between) {
      const folder = p.folder?.name ?? archive.input.value.trim();
      parts.push(text('p', '', words('editions.switch.plan-between', { label: p.to?.label ?? e.label, folder, address: addressOf(p.folder?.url), from, archive: live.folder })));
    } else {
      parts.push(text('p', '', words('editions.switch.plan', { label: p.to?.label ?? e.label, from, archive: p.archive?.path ?? archive.input.value.trim(), address: addressOf(p.archive?.url) })));
    }
    // How the two are shown after it (§9.3), when either is not as its state's own.
    if (p.visibilityNotes.length > 0) parts.push(h('div', { class: 'switch-part visibility-notes' }, text('h4', '', words('editions.tool.visibility')), h('ul', {}, p.visibilityNotes.map((x) => text('li', '', x)))));
    if (p.problems.length > 0) {
      parts.push(h('div', { class: 'switch-problems', role: 'alert' }, text('p', '', words('editions.switch.blocked')), h('ul', {}, p.problems.map((x) => text('li', '', problemWords(x, between ? 'folder-switch' : null))))));
    } else if (p.ready) {
      parts.push(text('p', 'posts-status ok', words('editions.switch.ready')));
    }
    if (!p.opened) return parts;
    if (!between) parts.push(...brokenLinks(p, PAST_FOLDER));

    if (between) {
      // Where the site's top sends, before and after (§14.6), and the server's notes.
      const name = (t) => (t === null ? null : words('editions.quoted', { name: labelOf(t.id) }) + addressOf(t.url));
      const topNow = name(p.top?.now ?? null);
      const topAfter = name(p.top?.after ?? null);
      const topLines = [
        topNow !== null && words('editions.switch.top-now', { target: topNow }),
        topAfter !== null && words('editions.switch.top-after', { target: topAfter }),
        ...(p.notes ?? []).map(endSentence),
      ].filter(Boolean);
      if (topLines.length > 0) parts.push(h('section', { class: 'switch-part' }, text('h4', '', words('editions.switch.top-heading')), h('ul', { class: 'switch-plain' }, topLines.map((x) => text('li', '', x)))));
    } else {
      // The files and folders the server did not write.
      parts.push(fileSection(p, { key: e.id, files, extra, ask }, PAST_FOLDER));
    }

    // The posts: the live one's go with it; the prepared one's are chosen one by one.
    const choose = postsToChoose(p);
    const deleted = p.prepared.filter((x) => x.deleted);
    const left = choose.filter((x) => posts[x.id] !== 'keep' && posts[x.id] !== 'drop').length;
    const postSection = h('section', { class: 'switch-part' },
      text('h4', '', words('editions.switch.posts-heading')),
      text('p', 'posts-hint', between
        ? words('editions.switch.posts-between', { from, folder: live.folder })
        : words('editions.switch.posts', { count: p.move.length })));
    if (choose.length > 0) {
      postSection.append(text('p', '', sentences(words(between ? 'editions.switch.choose-between' : 'editions.switch.choose', { label: e.label }), left > 0 && words('editions.switch.posts-left', { count: left }))));
      postSection.append(h('ul', { class: 'switch-list' }, choose.map((post) => h('li', { class: 'switch-item' },
        h('span', { class: 'switch-path' }, post.title, text('span', 'switch-note', post.published ? (view.standalone ? words('editions.switch.post-published') : words('editions.switch.post-preview')) : words('editions.switch.post-draft'))),
        h('span', { class: 'switch-choices', role: 'radiogroup', 'aria-label': words('editions.switch.post-choose', { title: post.title }) },
          [['keep', words('editions.switch.keep')], ['drop', words('editions.switch.drop')]].map(([v, w]) => h('label', {},
            h('input', { type: 'radio', name: `post-${e.id}-${post.id}`, value: v, checked: posts[post.id] === v, onchange: () => { posts[post.id] = v; ask(); } }), ` ${w}`)))))));
    }
    if (deleted.length > 0) postSection.append(text('p', 'posts-hint', words('editions.switch.posts-deleted', { label: e.label, count: deleted.length })));
    parts.push(postSection);

    const waits = [[p.from?.label ?? live.label, pendingWords(p.pending.from)], [p.to?.label ?? e.label, pendingWords(p.pending.to)]].filter(([, w]) => w !== '');
    if (waits.length > 0) {
      parts.push(h('section', { class: 'switch-part' },
        text('h4', '', words('editions.switch.pending')),
        h('ul', { class: 'switch-plain' }, waits.map(([label, items]) => text('li', '', words('editions.switch.pending-of', { label, items }))))));
    }
    if (p.stubs.count > 0) {
      parts.push(h('section', { class: 'switch-part' },
        text('h4', '', words('editions.stubs.heading', { count: p.stubs.count })),
        text('p', 'posts-hint', words('editions.switch.stubs-note')),
        p.stubs.sample.length > 0 ? h('details', {}, h('summary', { text: words('editions.stubs.sample') }), h('ul', { class: 'switch-plain' }, p.stubs.sample.map((s) => text('li', '', s)))) : null));
    }
    return parts;
  }

  go.addEventListener('click', sends(async () => {
    if (go.disabled || !fresh()) return;
    const sent = JSON.parse(previewedWith);
    const before = lastSwitch;
    const fromLabel = preview.from?.label ?? live.label;
    const kept = preview.archive;
    running = true;
    gate();
    go.textContent = words('editions.switch.progress-button');
    status(done, words('editions.switch.progress'));
    const said = (a) => (between
      ? words('editions.switch.done-between', { label: e.label, folder: sent.folder, from: fromLabel, archive: live.folder })
      : words('editions.switch.done', { label: e.label, from: fromLabel, archive: a?.path ?? sent.archivePath, address: addressOf(a?.url) }));
    const res = await call(`/editions/${e.id}/switch`, sent, { key: e.key });
    const finish = () => {
      running = false;
      go.textContent = words('editions.tool.switch');
      gate();
    };
    if (res.ok === true) {
      open = null;
      await refresh();
      notify(said(readPreview({ ok: true, archive: res.archive })?.archive ?? kept), 'ok', switchDetails(res));
      return;
    }
    if (res.reason === 'not-ready') {
      // The answer is the look as it is now: shown, and the switch waits for it.
      finish();
      preview = readPreview({ ...res, ok: true });
      previewedWith = JSON.stringify(sent);
      drawLook();
      gate();
      status(done, words('editions.refused.not-ready'), 'error');
      return;
    }
    if (res.reason === 'switch-failed') {
      open = null;
      await refresh();
      notify(res.recovered === true
        ? words('editions.switch.reverted', { from: fromLabel })
        : words('editions.switch.broken'), 'error', [typeof res.message === 'string' ? res.message : '', ...(Array.isArray(res.errors) ? res.errors.filter((x) => typeof x === 'string') : [])].filter(Boolean));
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, words('editions.switch.no-answer'));
      const outcome = await settle((list) => switchOutcome(before, list, e.id), () => status(done, words('editions.switch.running')));
      if (outcome === 'done') {
        open = null;
        el.remove();
        renderList();
        notify(words('editions.confirmed', { text: said(kept) }));
        return;
      }
      finish();
      status(done, outcome === 'not-done' ? words('editions.switch.not-done') : words('editions.switch.unknown'), 'error');
      return;
    }
    finish();
    status(done, manageRefusal(res, words('editions.switch.failed')), 'error');
  }));

  ask(0);
  // Leaving with choices made asks first (the posts' choices take a while to make again).
  return { el, dirty: () => Object.keys(posts).length > 0 || Object.keys(files).length > 0 };
}

// ------------------------------------------------------------ 取り消し (editions.md §9)

function undoPanel() {
  const l = lastSwitch;
  const from = labelOf(l.from);
  const to = labelOf(l.to);
  // Its words by what it was (§14.14): a switch, a move to folders, a switch between folders.
  const kind = l.kind ?? null;
  const last = lastSwitchWords(l, labelOf);
  const el = panel(last.panelTitle);
  el.append(impactNote(kind === 'folders'
    ? { affects: words('editions.impact.undo-folders', { from }), undo: words('editions.impact.undo-folders-undo') }
    : { affects: words('editions.impact.undo', { from, to }), undo: words('editions.impact.undo-undo') }));
  el.append(text('p', '', last.intro));
  const lookLine = line();
  const look = h('div', { class: 'switch-look' });
  const go = h('button', { type: 'button', class: 'danger', text: words('editions.undo.button'), disabled: true });
  const done = line();
  el.append(lookLine, look, h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: words('common.cancel'), onclick: () => toggle('undo') }), done));

  const draw = (u) => {
    look.replaceChildren(h('ul', { class: 'switch-plain' }, undoLines(u, kind, from, to, view.top?.id === l.to).map((x) => text('li', '', x))));
    if (u.problems.length > 0) look.append(h('div', { class: 'switch-problems', role: 'alert' }, text('p', '', words('editions.undo.blocked')), h('ul', {}, u.problems.map((x) => text('li', '', problemWords(x, kind))))));
    go.disabled = !u.ready;
  };

  (async () => {
    status(lookLine, words('editions.undo.checking'));
    const res = await call('/editions/undo-switch', { dryRun: true });
    const u = res.ok === true ? readUndoLook(res) : null;
    if (u === null) {
      status(lookLine, res.reason === 'no-answer' ? words('editions.undo.check-no-answer') : manageRefusal(res, words('editions.undo.check-failed')), 'error');
      return;
    }
    status(lookLine, '');
    draw(u);
  })();

  const undone = last.done;
  go.addEventListener('click', sends(async () => {
    go.disabled = true;
    go.textContent = words('editions.undo.progress-button');
    status(done, words('editions.undo.progress'));
    const res = await call('/editions/undo-switch', {});
    go.textContent = words('editions.undo.button');
    if (res.ok === true) {
      open = null;
      await refresh();
      notify(undone, 'ok', undoDetails(res, l.archivePath, kind));
      return;
    }
    if (res.reason === 'not-ready') {
      const u = readUndoLook(res);
      if (u !== null) draw(u);
      status(done, words('editions.undo.not-ready'), 'error');
      return;
    }
    if (res.reason === 'undo-failed') {
      open = null;
      await refresh();
      notify(last.failed(res.recovered === true), 'error', [typeof res.message === 'string' ? res.message : '', ...(Array.isArray(res.errors) ? res.errors.filter((x) => typeof x === 'string') : [])].filter(Boolean));
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, words('editions.undo.no-answer'));
      const outcome = await settle((list) => undoOutcome(l, list), () => status(done, words('editions.undo.running')));
      if (outcome === 'done') {
        open = null;
        renderLastSwitch();
        notify(words('editions.confirmed', { text: undone }));
        return;
      }
      go.disabled = false;
      status(done, outcome === 'not-done' ? words('editions.undo.not-done') : words('editions.undo.unknown'), 'error');
      return;
    }
    go.disabled = false;
    status(done, manageRefusal(res, words('editions.undo.failed')), 'error');
  }));
  return { el, dirty: () => false };
}

// ------------------------------------------------------------ フォルダに移す (editions.md §14.4, §14.12)

function foldersPanel(e) {
  const el = panel(words('editions.folders.heading', { label: e.label }));
  el.append(impactNote({ affects: words('editions.impact.folders', { label: e.label }), undo: words('editions.impact.folders-undo') }));
  el.append(text('p', '', words('editions.folders.lead', { label: e.label })));
  const taken = foldersTaken(editions, e.id);
  const folder = field(words('editions.folders.folder'), h('input', { value: e.id, autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false' }));
  const folderHint = () => {
    const name = folder.input.value.trim();
    return e.url ? words('editions.folders.seen-at', { label: e.label, url: `${e.url.replace(/\/?$/, '/')}${name}/` }) : words('editions.folders.seen-in', { label: e.label, folder: name });
  };
  folder.note.textContent = folderHint();
  const again = h('button', { type: 'button', text: words('editions.check-again') });
  const lookLine = line();
  const look = h('div', { class: 'switch-look' });
  el.append(folder.el, h('p', { class: 'edition-tools' }, again), lookLine, look);

  // What was chosen: per path of the root (where it is not the first choice); paths typed by hand.
  const files = {};
  const extra = [];
  let preview = null;
  let previewedWith = null;
  let asked = 0;
  let timer = null;
  let running = false;
  const body = () => foldersBody({ folder: folder.input.value, files: filesChosen(preview, files) });
  const fresh = () => preview !== null && previewedWith === JSON.stringify(body());

  // The last part: the live one's name tag typed (the site's top changes), then the move.
  const confirm = field(words('editions.confirm.live', { label: e.label }), h('input', { autocomplete: 'off' }));
  const go = h('button', { type: 'button', class: 'primary', text: words('editions.folders.go'), disabled: true });
  const why = text('p', 'posts-hint', '');
  const done = line();
  el.append(h('div', { class: 'switch-go' },
    text('h4', '', words('editions.folders.go-heading')),
    text('p', '', words('editions.folders.go-note')),
    confirm.el,
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: words('common.cancel'), onclick: () => toggle('folders', e) })),
    why, done));

  function gate() {
    let reason = '';
    if (running) reason = '';
    else if (folderProblem(folder.input.value.trim(), taken) !== null) reason = words('editions.wait.folder');
    else if (preview === null) reason = words('editions.folders.wait-check');
    else if (!fresh()) reason = words('editions.wait.stale');
    else if (!preview.ready) reason = words('editions.folders.wait-problems');
    else if (confirm.input.value.trim() !== e.label) reason = words('editions.wait.label', { label: e.label });
    go.disabled = running || reason !== '';
    why.textContent = reason;
  }
  confirm.input.addEventListener('input', gate);

  // The look, asked again a moment after the choices change (the last one asked wins).
  function ask(wait = 300) {
    clearTimeout(timer);
    gate();
    const problem = folderProblem(folder.input.value.trim(), taken);
    fieldNote(folder.input, folder.note, problem);
    if (problem === null) folder.note.textContent = folderHint();
    if (problem !== null) {
      asked++;
      preview = null;
      look.classList.remove('loading');
      look.replaceChildren();
      status(lookLine, '');
      gate();
      return;
    }
    timer = setTimeout(async () => {
      const n = ++asked;
      const sent = body();
      look.classList.add('loading');
      status(lookLine, words('editions.checking'));
      const res = await call('/editions/folders', sent);
      if (n !== asked) return;
      const p = res.ok === true ? readFoldersLook(res) : null;
      if (p === null) {
        preview = null;
        look.classList.remove('loading');
        look.replaceChildren();
        status(lookLine, res.reason === 'no-answer' ? words('editions.check-no-answer') : relayRefusal(res, words('editions.check-failed')), 'error');
        gate();
        return;
      }
      preview = p;
      previewedWith = JSON.stringify(sent);
      // Its rows choose the linked files to copy: looked at again with them, before anything is shown.
      if (!fresh()) {
        ask(0);
        return;
      }
      look.classList.remove('loading');
      status(lookLine, '');
      drawLook();
      gate();
    }, wait);
  }
  folder.input.addEventListener('input', () => ask());
  again.addEventListener('click', () => ask(0));

  const drawLook = () => redraw(look, lookParts());

  function lookParts() {
    const p = preview;
    const parts = [];
    const name = p.folder?.name ?? folder.input.value.trim();
    parts.push(text('p', '', words('editions.folders.plan', { label: e.label, folder: name, address: addressOf(p.folder?.url), top: addressOf(p.top?.url) })));
    if (p.problems.length > 0) {
      parts.push(h('div', { class: 'switch-problems', role: 'alert' }, text('p', '', words('editions.folders.blocked')), h('ul', {}, p.problems.map((x) => text('li', '', problemWords(x, 'folders'))))));
    } else if (p.ready) {
      parts.push(text('p', 'posts-status ok', words('editions.folders.ready')));
    }
    if (!p.opened) return parts;
    parts.push(...brokenLinks(p, OWN_FOLDER));
    if (p.notes.length > 0) {
      parts.push(h('section', { class: 'switch-part' }, text('h4', '', words('editions.folders.after')), h('ul', { class: 'switch-plain' }, p.notes.map((x) => text('li', '', endSentence(x))))));
    }
    if (p.stubs.count > 0) {
      parts.push(h('section', { class: 'switch-part' },
        text('h4', '', words('editions.stubs.heading', { count: p.stubs.count })),
        text('p', 'posts-hint', words('editions.folders.stubs-note', { folder: name })),
        p.stubs.sample.length > 0 ? h('details', {}, h('summary', { text: words('editions.stubs.sample') }), h('ul', { class: 'switch-plain' }, p.stubs.sample.map((s) => text('li', '', `${s.path} → ${s.to}`)))) : null));
    }
    parts.push(fileSection(p, { key: `folders-${e.id}`, files, extra, ask }, OWN_FOLDER));
    return parts;
  }

  go.addEventListener('click', sends(async () => {
    if (go.disabled || !fresh()) return;
    // As it was looked at, without dryRun, with the name tag typed.
    const looked = previewedWith;
    const sent = JSON.parse(looked);
    delete sent.dryRun;
    sent.confirm = confirm.input.value.trim();
    running = true;
    gate();
    go.textContent = words('editions.folders.progress-button');
    status(done, words('editions.folders.progress'));
    const res = await call('/editions/folders', sent);
    const finish = () => {
      running = false;
      go.textContent = words('editions.folders.go');
      gate();
    };
    if (res.ok === true) {
      open = null;
      await refresh();
      const said = foldersDone(res, e.label);
      notify(said.words, 'ok', said.details);
      return;
    }
    if (res.reason === 'not-ready') {
      finish();
      // The answer is the look as it is now: shown, and the move waits for it.
      preview = readFoldersLook(res);
      previewedWith = looked;
      if (preview !== null) drawLook();
      gate();
      status(done, words('editions.folders.not-ready'), 'error');
      return;
    }
    if (res.reason === 'folders-failed') {
      open = null;
      await refresh();
      notify(res.recovered === true
        ? words('editions.folders.reverted', { label: e.label })
        : words('editions.folders.broken'), 'error', [typeof res.message === 'string' ? res.message : '', ...(Array.isArray(res.errors) ? res.errors.filter((x) => typeof x === 'string') : [])].filter(Boolean));
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, words('editions.folders.no-answer'));
      const outcome = await settle((list) => foldersOutcome(list, sent.folder), () => status(done, words('editions.folders.running')));
      if (outcome === 'done') {
        open = null;
        el.remove();
        renderList();
        notify(words('editions.confirmed', { text: foldersDone({ folder: { name: sent.folder } }, e.label).words }));
        return;
      }
      finish();
      status(done, outcome === 'not-done' ? words('editions.folders.not-done') : words('editions.folders.unknown'), 'error');
      return;
    }
    finish();
    status(done, res.reason === 'confirm-needed'
      ? words('editions.vis-refused.confirm-live', { label: e.label })
      : relayRefusal(res, words('editions.folders.failed')), 'error');
  }));

  ask(0);
  return { el, dirty: () => Object.keys(files).length > 0 || confirm.input.value.trim() !== '' };
}

// ------------------------------------------------------------ トップの転送先 (editions.md §14.6, §14.12)

function topPanel() {
  const top = view.top;
  const el = panel(words('editions.top.heading'));
  el.append(impactNote({ affects: words('editions.impact.top'), undo: words('editions.impact.top-undo') }));
  el.append(text('p', '', words('editions.top.lead')));
  const name = newId('t');
  const choices = h('fieldset', { class: 'form-field form-choices' }, h('legend', { text: words('editions.top.choices') }));
  const targets = topTargets(editions);
  // The key of each as the panel shows it (edition-rename.md §8.2).
  const keyOf = (id) => targets.find((t) => t.id === id)?.key ?? null;
  for (const t of targets) {
    choices.append(h('label', {},
      h('input', { type: 'radio', name, value: t.id, checked: t.id === top?.id }),
      ' ', words(t.id === top?.id ? 'editions.top.choice-current' : 'editions.top.choice', { label: t.label, state: STATE_WORDS[t.state], folder: t.folder }), ' ',
      text('span', 'choice-note', t.url ?? words('editions.top.in-site', { folder: t.folder }))));
  }
  if (targets.length === 0) choices.append(text('p', 'posts-hint', words('editions.top.none')));
  const chosen = () => choices.querySelector('input:checked')?.value ?? null;
  // The same one again puts it back where it is not as it was put (taken away, or stopped).
  const same = (id) => id === top?.id && top.kind === 'redirect' && top.state === 'ok';
  const go = h('button', { type: 'submit', class: 'primary', text: words('editions.top.change'), disabled: true });
  const why = text('p', 'posts-hint', '');
  const done = line();
  const f = h('form', { class: 'edition-form', novalidate: '' }, choices,
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: words('common.cancel'), onclick: () => toggle('top') }), done), why);
  function gate() {
    const id = chosen();
    const reason = id === null ? words('editions.top.wait-choose') : same(id) ? words('editions.top.wait-same') : '';
    go.disabled = reason !== '' || switching;
    why.textContent = switching ? words('editions.wait.switching') : reason;
  }
  choices.addEventListener('change', () => {
    status(done, '');
    gate();
  });
  gate();
  f.addEventListener('submit', sends(async (event) => {
    event.preventDefault();
    const id = chosen();
    if (id === null || same(id)) return;
    const label = labelOf(id);
    go.disabled = true;
    go.textContent = words('editions.changing');
    status(done, words('editions.changing'));
    const res = await call('/editions/top', { id }, { key: keyOf(id) });
    go.textContent = words('editions.top.change');
    if (res.ok === true) {
      open = null;
      await refresh();
      notify(res.changed === false ? words('editions.top.done-same', { label }) : words('editions.top.done', { label }));
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, words('editions.no-answer.changing'));
      const outcome = await settle(async (list) => topOutcome(list, id), () => status(done, words('editions.wait.running')));
      if (outcome === 'done') {
        open = null;
        renderTop();
        notify(words('editions.top.done-confirmed', { label }));
        return;
      }
      gate();
      status(done, outcome === 'not-done' ? words('editions.top.not-done') : words('editions.no-answer.changed-unknown'), 'error');
      return;
    }
    gate();
    status(done, res.reason === 'storage'
      ? (res.restored === false ? words('editions.top.broken') : words('editions.top.reverted'))
      : relayRefusal(res, words('editions.top.failed')), 'error');
  }));
  el.append(f);
  return { el, dirty: () => chosen() !== null && chosen() !== top?.id, first: choices.querySelector('input:checked') ?? choices.querySelector('input') };
}

$('undo-open').addEventListener('click', () => toggle('undo'));
$('top-open').addEventListener('click', () => toggle('top'));
$('reload').addEventListener('click', () => refresh());

// ------------------------------------------------------------ the form

const form = $('new-edition');
const way = () => form.querySelector('input[name="way"]:checked')?.value ?? 'copy';
const whatChosen = () => Object.fromEntries(WHAT.map((key) => [key, $(`copy-${key}`).checked]));
// The types whose things are copied: kept while the same edition is the one copied from.
let entriesChosen = new Set();
let typesOf = null;

// The key of the edition a new one copies from (copy.from, filesFrom), as the list it was chosen from said
// it; none for one made from nothing, or the first time (the site at the root has none yet).
const fromKey = (c) => (c.way === 'blank' || c.first !== null ? null : $('from').selectedOptions[0]?.dataset.key ?? null);

function chosen() {
  const first = firstTime() ? { label: $('first-label').value, id: $('first-id').value.trim() } : null;
  return { way: way(), label: $('new-label').value, id: $('new-id').value.trim(), from: first === null ? $('from').value : first.id, what: whatChosen(), entries: [...entriesChosen], first };
}

// The site as it is, named the first time: what is wrong with its fields (null: nothing).
const namedFirst = (c) => (c.first === null ? { label: null, id: null } : firstProblems(c.first, c.id));

// Its fields, filled once with the name the server says it takes by default (standalone-editions.md
// §0.8) and folded under 「今のサイトの名前を変更」: 「作成」 as they are makes it so. The list read again
// (a switch running, 再読み込み) never writes over what was typed. Without that name (a server before
// it), the fields open and empty, as before.
let firstFilled = false;
function fillFirst() {
  if (!firstFilled) {
    firstFilled = true;
    if (current !== null) {
      $('first-label').value = current.label;
      $('first-id').value = current.id;
    }
    $('first-open').hidden = current === null;
    $('first-inputs').hidden = current !== null;
  }
  showFirst();
}

// The line above them: under what name the site at the root becomes the live edition.
function showFirst() {
  const folded = $('first-inputs').hidden;
  $('first-open').setAttribute('aria-expanded', String(!folded));
  $('first-summary').textContent = firstSummary(folded ? { label: $('first-label').value, id: $('first-id').value.trim() } : null);
}

function openFirst(open = true) {
  $('first-inputs').hidden = !open;
  showFirst();
}

// The next one's address name the same as the site at the root's (early in a year, by default): the
// fields opened, and said there. Said no longer once they differ.
let clashSaid = false;
function sayClash() {
  const c = chosen();
  if (c.first === null) return;
  const clash = c.id !== '' && c.first.id === c.id;
  if (clash) {
    openFirst();
    fieldNote($('first-id'), $('first-id-note'), firstProblems(c.first, c.id).id);
    clashSaid = true;
  } else if (clashSaid) {
    fieldNote($('first-id'), $('first-id-note'), null);
    clashSaid = false;
  }
}

function showWay() {
  const w = way();
  $('from-field').hidden = w === 'blank';
  $('what-field').hidden = w !== 'copy';
  $('plan').hidden = w !== 'copy';
  refreshPlan();
}

// The things' types of the edition copied from, each with how many it has; none without the look.
function renderTypes(plan) {
  const field = $('entry-types-field');
  const box = $('entry-types');
  const look = $('copy-look').checked;
  const ids = plan.entries.map((e) => e.type).join(',');
  if (typesOf !== `${plan.from}:${ids}`) {
    if (typesOf === null || !typesOf.startsWith(`${plan.from}:`)) entriesChosen = new Set();
    typesOf = `${plan.from}:${ids}`;
    box.replaceChildren(...plan.entries.map((e) => {
      const label = document.createElement('label');
      const input = document.createElement('input');
      input.type = 'checkbox';
      input.value = e.type;
      input.checked = entriesChosen.has(e.type);
      input.addEventListener('change', () => {
        if (input.checked) entriesChosen.add(e.type);
        else entriesChosen.delete(e.type);
        refreshPlan();
      });
      label.append(input, ' ', words('editions.create.type-count', { label: e.label, count: e.items }));
      return label;
    }));
  }
  field.hidden = plan.entries.length === 0;
  for (const input of box.querySelectorAll('input')) input.disabled = !look;
  fieldNote(null, $('entry-types-note'), look ? null : words('editions.create.entries-need-look'));
  $('entry-types-note').classList.remove('problem');
}

let planTimer = null;
let planAsked = 0;
// What a copy would take, asked again a moment after the choices change (the last one asked wins).
function refreshPlan() {
  clearTimeout(planTimer);
  if (way() !== 'copy') return;
  const box = $('plan');
  const c = chosen();
  // (The same name as the next one's is no matter for what a copy takes.)
  const named = c.first === null ? { label: null, id: null } : firstProblems(c.first, '');
  if (c.first !== null && (named.label !== null || named.id !== null)) {
    box.replaceChildren(text('p', 'plan-line', words('editions.create.plan-first')));
    return;
  }
  if (c.from === '') return;
  planTimer = setTimeout(async () => {
    const asked = ++planAsked;
    box.classList.add('loading');
    const res = await call('/editions', createBody(c, true), { key: fromKey(c) });
    if (asked !== planAsked) return;
    box.classList.remove('loading');
    const plan = res.ok === true ? readPlan(res.plan) : null;
    // One the front does not let manage the site cannot make one either: said here, and not offered.
    $('create').disabled = res.reason === 'forbidden' || switching;
    if (plan === null) {
      box.replaceChildren(text('p', 'plan-line problem', sentences(words('editions.create.plan-failed'), refusal(res).text)));
      return;
    }
    renderTypes(plan);
    box.replaceChildren(...planLines(plan).map((line) => text('p', `plan-line plan-${line.kind}`, line.text)));
  }, 200);
}

form.addEventListener('change', (event) => {
  if (event.target.name === 'way') showWay();
  if (event.target.id === 'from') $('from-note').hidden = true;
  if (event.target.id === 'from' || WHAT.some((key) => event.target.id === `copy-${key}`)) refreshPlan();
});
for (const [input, note] of [['new-label', 'new-label-note'], ['new-id', 'new-id-note'], ['first-label', 'first-label-note'], ['first-id', 'first-id-note']]) {
  $(input).addEventListener('input', () => fieldNote($(input), $(note), null));
}
for (const input of ['first-label', 'first-id']) {
  $(input).addEventListener('input', () => {
    showFirst();
    // The row above says the name it will be made with.
    if (current !== null) renderList();
    refreshPlan();
  });
}
for (const input of ['new-id', 'first-id']) $(input).addEventListener('input', () => sayClash());
$('first-open').addEventListener('click', () => openFirst($('first-inputs').hidden));

form.addEventListener('submit', async (event) => {
  event.preventDefault();
  const done = $('create-status');
  const c = chosen();
  // The same address name as the site at the root's is said at its field (namedFirst), not twice.
  const problems = checkNew(c.label, c.id, editions.map((e) => e.id));
  const named = namedFirst(c);
  fieldNote($('new-label'), $('new-label-note'), problems.label);
  fieldNote($('new-id'), $('new-id-note'), problems.id);
  if (c.first !== null) {
    fieldNote($('first-label'), $('first-label-note'), named.label);
    fieldNote($('first-id'), $('first-id-note'), named.id);
    clashSaid = named.id !== null;
  }
  const wrong = [['first-label', named.label], ['first-id', named.id], ['new-label', problems.label], ['new-id', problems.id]].find(([, p]) => p !== null);
  if (wrong !== undefined) {
    // A field folded away is opened first, so that what is wrong is seen and the focus reaches it.
    if (wrong[0].startsWith('first-')) openFirst();
    $(wrong[0]).focus();
    status(done, '');
    return;
  }
  const button = $('create');
  button.disabled = true;
  button.textContent = words('editions.create.progress');
  status(done, c.way === 'copy' ? words('editions.create.progress-copy') : words('editions.create.progress'));
  const res = await call('/editions', createBody(c), { key: fromKey(c) });
  const made = () => {
    const openIt = text('a', '', words('editions.row.edit'));
    openIt.href = `${root}e/${c.id}/editor/home.html`;
    $('new-label').value = '';
    $('new-id').value = '';
    return openIt;
  };
  if (res.ok === true) {
    button.disabled = false;
    button.textContent = words('editions.create.button');
    await refresh();
    status(done, words('editions.create.done', { label: c.label.trim() }), 'ok');
    done.append(' ', made());
    return;
  }
  // The answer may not have reached here while the server went on (editions.md §6): the list again.
  if (res.reason === 'no-answer') {
    status(done, words('editions.create.no-answer'));
    const outcome = await settle((list) => createOutcome(list, c.id));
    button.disabled = false;
    button.textContent = words('editions.create.button');
    if (outcome === 'done') {
      status(done, words('editions.create.done-confirmed', { label: c.label.trim() }), 'ok');
      done.append(' ', made());
    } else {
      status(done, outcome === 'not-done' ? words('editions.create.not-done') : words('editions.create.unknown'), 'error');
    }
    return;
  }
  button.disabled = false;
  button.textContent = words('editions.create.button');
  const why = refusal(res);
  // The next one named as the site at the root (the server's check of the same): said at its field.
  if (res.reason === 'edition-exists' && c.first !== null && c.first.id === c.id) {
    openFirst();
    fieldNote($('first-id'), $('first-id-note'), firstProblems(c.first, c.id).id);
    clashSaid = true;
    $('first-id').focus();
    status(done, '');
  } else if (why.field === 'label' || why.field === 'id') {
    fieldNote($(`new-${why.field}`), $(`new-${why.field}-note`), why.text);
    $(`new-${why.field}`).focus();
    status(done, '');
  } else if (why.field === 'from') {
    fieldNote(null, $('from-note'), why.text);
    $('from-note').hidden = false;
    status(done, why.text, 'error');
  } else {
    status(done, why.text, 'error');
  }
});

// ------------------------------------------------------------ start

// Whether the front lets this one manage the site: it answers an edition's settings only to them.
async function canManage() {
  const id = here !== null && editions.some((e) => e.id === here) ? here : (liveOne()?.id ?? editions[0]?.id);
  if (id === undefined) return false;
  return (await call(`/editions/${id}/settings`)).ok === true;
}

async function load() {
  const res = await call('/editions');
  const list = readList(res);
  if (list === null) {
    // Opened by its address signed out (or the session over): to sign in and back here, as the other
    // screens. Behind a front its ping never asks for it (session.mjs loginNeeded).
    if (res.reason === 'unauthenticated' || res.reason === 'enroll') {
      const ping = await firstPingOf();
      if (loginNeeded(ping)) await goToLogin();
      if (enrollNeeded(ping)) await goToEnroll();
    }
    const said = listRefusal(res);
    status($('status'), said.text, said.tone);
    return;
  }
  editions = list.editions;
  // A server on its own gives its list to admins only, who manage them all (the first made here).
  manage = list.standalone ? true : await canManage();
  apply(list);
  if (list.unavailable !== null) {
    status($('status'), list.unavailable);
    return;
  }
  // Before the ledger the site at the root is the list's one row (named by default); a server before
  // that said none, and the fields of its name are open and empty (fillFirst).
  if (firstTime() && current === null) status($('status'), words('editions.none-first'));
  if (!manage) {
    status($('status'), words('editions.admin-only'));
    return;
  }
  $('new-section').hidden = false;
  showWay();
}

load();
