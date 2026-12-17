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

import { field, fieldNote, h, newId, status, text } from './admin-dom.mjs';
import { STATE_WORDS, keyHeaders } from './edition-core.mjs';
import {
  LANG_CHOICES, WHAT, answerOf, archivePathProblem, checkNew, createBody, createOutcome, editionIn, editionPageHref, fileRows, manageRefusal, otherNameKey, pendingWords,
  planLines, postsToChoose, problemWords, readList, readPlan, readPreview, readSettings, readUndoLook, refusal, removeOutcome, rootPathOf, sameSettings,
  serverRoot, settingsBody, settingsProblems, settingsRefusal, stateLine, switchBody, switchDetails, switchOutcome, undoDetails, undoOutcome,
  leftWords, noPreviewWords, revokeDone, sweepDone, viewLinkOf, visibilityBadge, visibilityBody, visibilityChoices, visibilityDone, visibilityEffects, visibilityOutcome, visibilityRefusal,
  pastedFrom, SEARCH_KEYS, searchValue,
  editable, folderProblem, foldersBody, foldersDone, foldersOutcome, foldersTaken, folderSwitchBody, lastSwitchWords, needsConfirm, readFoldersLook, relayRefusal,
  topLine, topOutcome, topTargets, undoLines,
  firstProblems, firstSummary, rowsOf, shownCurrent, PROVISIONAL_NOTE,
  NEW_ID_NOTE, changeLines, redirectNote, renameBody, renameChanges, renameDone, renameOutcome, renameProblems, renameRefusal, renameSiteNote,
  folderRedirectNote, publicFolderOf, publicFolderProblem, readFolderLook, renameProblemLines,
} from './editions-core.mjs';
import { wordsLang } from './words.mjs';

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

function notify(words, tone = 'ok', details = []) {
  const box = $('notice');
  box.className = `edition-notice ${tone}`;
  box.replaceChildren(text('p', '', words));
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
      h('span', { class: `edition-visibility v-${e.visibility}${e.state === 'live' && e.visibility === 'private' ? ' v-stopped' : ''}`, text: visibilityBadge(e), title: '公開範囲' })));
    li.append(head);
    const about = [
      e.id,
      e.createdAt === null ? '' : `作成日 ${day(e.createdAt)}`,
      e.switchedAt === null ? '' : `切り替え日 ${day(e.switchedAt)}`,
      e.id === here ? '今開いているエディション' : '',
      // Its old ids still sent on to it (edition-rename.md §3.3).
      e.renamedFrom?.length ? `古いアドレス（${e.renamedFrom.join('、')}）から転送` : '',
    ].filter(Boolean).join('・');
    li.append(text('p', 'edition-id', about));
    const actions = document.createElement('p');
    actions.className = 'edition-actions';
    const editor = text('a', '', editable(e) ? '編集画面を開く' : '編集画面で見る');
    editor.href = atRootHere(e) ? `${root}editor/posts.html` : `${root}e/${e.id}/editor/posts.html`;
    actions.append(editor);
    // Its theme and data types (theme.html, types.html; §8.5: beside this page, the edition named after
    // #, since one whose files are wrong cannot serve its own editor) and the fonts, chosen on the design
    // screen (design.md), each on a page of its own; a past one is kept as it was (one in its own
    // folder is edited as the live one, §14.3).
    if (manage && editable(e)) {
      for (const [page, words] of [['theme', '色・スタイル'], ['design', 'フォント'], ['types', 'データの種類']]) {
        const link = text('a', '', words);
        link.href = atRootHere(e) ? `${root}editor/${page}.html` : page === 'design' ? `${root}e/${e.id}/editor/design.html` : editionPageHref(page, e.id);
        actions.append(link);
      }
      // Before the ledger there are no edition's settings to read (its ways answer 404): the site's own screen.
      if (e.provisional) {
        const settings = text('a', '', 'サイト設定');
        settings.href = `${root}editor/settings.html`;
        actions.append(settings);
      }
    }
    const shown = viewLinkOf(view, e);
    if (shown?.href) {
      // The front's way in: it lets the member in with a ticket. A new tab (never framed, server.md §6.5).
      actions.append(h('a', { href: shown.href, target: '_blank', rel: 'noopener', class: 'edition-view', text: '関係者に見せる' }));
    } else if (e.url !== null) {
      const site = text('a', '', e.state === 'preparing' ? '確認用サイトを見る' : 'サイトを見る');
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
    from.replaceChildren(h('option', { value: '', text: '今のサイト' }));
    return;
  }
  from.replaceChildren(...editions.map((e) => {
    const option = text('option', '', `${e.label}（${STATE_WORDS[e.state]}）`);
    option.value = e.id;
    // The key of the one shown, sent with the new one made from it (edition-rename.md §8.2).
    if (e.key) option.dataset.key = e.key;
    return option;
  }));
  from.value = editions.some((e) => e.id === was) ? was : (liveOne()?.id ?? editions[0]?.id ?? '');
}

const KINDS = { settings: '設定', rename: '名前を変更', visibility: '公開範囲', switch: '公開を切り替え', remove: '一覧から外す', folders: 'フォルダに移す' };
const KIND_WORDS = { settings: '設定', rename: '名前の変更', visibility: '公開範囲', switch: '公開の切り替え', folders: 'フォルダへの移動' };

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
      class: kind === 'remove' ? 'danger edition-remove' : null,
      'aria-expanded': String(isOpen),
      'aria-label': kind === 'remove' ? `「${e.label}」を一覧から外す` : `「${e.label}」の${KIND_WORDS[kind]}`,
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
  if (open !== null && open.dirty() && !window.confirm('変更が保存されていません。変更を破棄して閉じますか？')) return;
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
  const words = lastSwitchWords(l, labelOf);
  $('last-switch-title').textContent = words.title;
  $('last-switch-line').textContent = words.line;
  const button = $('undo-open');
  button.textContent = words.button;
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
  if ($('create').textContent === '作成') $('create').disabled = switching;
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
  ['name', 'サイト名', 'ページのタイトルやヘッダーに表示される名前です。'],
  ['langs', '言語', '2 つの言語を使うときは、メインの言語を先にします。'],
  ['nameEn', 'サイト名（英語）', '英語のページに表示する名前です。空欄の場合はサイト名を使います。'],
  ['nameJa', 'サイト名（日本語）', '日本語のページに表示する名前です。空欄の場合はサイト名を使います。'],
  ['blogTitle', 'ブログ名', '空欄の場合は、ブログのないサイトになります。'],
  ['icon', 'アイコン', 'サイト内の場所（例: /img/icon.png）か、https:// で始まるアドレスを入力します。'],
  ['image', '共有用の画像', 'SNS などで共有されたときに表示される画像です。入力方法はアイコンと同じです。'],
  ['pageType', 'ページの種類', 'SNS などに伝えるページの種類です。通常は「サイト」のままにします。'],
  // Search Console, Google Analytics and Google Tag Manager (analytics.md, tag-manager.md): pasted as
  // Google gives them; written only while the edition is shown to everyone.
  ['verification', 'Search Console の所有権の確認', 'Search Console の確認方法「HTML タグ」で表示されるタグを、そのまま貼り付けます（中の文字列だけを取り出します）。公開範囲が「公開」のあいだ、トップページに書き込みます。'],
  ['analytics', 'Google アナリティクスの測定 ID', '「G-」で始まる測定 ID か、「Google タグ」のコードを貼り付けます。公開範囲が「公開」のあいだ、すべてのページに書き込みます。公開したページを開くと、閲覧者の端末が Google に接続し、閲覧の記録が Google に送られます。プライバシーポリシーなどで、サイトを見る人に知らせることをおすすめします。'],
  ['tagManager', 'Google タグ マネージャー', '「GTM-」で始まるコンテナ ID か、設置用のコードを貼り付けます（以前の形のコードでもかまいません）。公開範囲が「公開」のあいだ、すべてのページに書き込みます。Google アナリティクスとはどちらか一方だけです（Google アナリティクスはコンテナの中で設定します）。公開したページを開くと、閲覧者の端末が Google に接続し、コンテナに入れたタグが閲覧の記録を送ります。プライバシーポリシーなどで、サイトを見る人に知らせることをおすすめします。'],
];

function settingsPanel(e) {
  const el = panel(`「${e.label}」の設定`);
  const body = h('div', { class: 'edition-panel-body' }, text('p', 'posts-status', '設定を読み込んでいます…'));
  el.append(body);
  let loaded = null;
  let inputs = null;
  // Search Console's token and Google's IDs as they are sent (taken out of a paste, in capitals).
  const draft = () => Object.fromEntries(Object.entries(inputs ?? {}).map(([k, f]) => [k, SEARCH_KEYS.includes(k) ? searchValue(k, f.input.value) : f.input.value]));
  const dirty = () => loaded !== null && inputs !== null && !sameSettings(loaded.settings, draft());

  async function read() {
    body.replaceChildren(text('p', 'posts-status', '設定を読み込んでいます…'));
    const res = await call(`/editions/${e.id}/settings`);
    loaded = readSettings(res);
    if (loaded === null) {
      inputs = null;
      body.replaceChildren(text('p', 'posts-status error', manageRefusal(res, '設定を読み込めませんでした。')), h('p', { class: 'edition-tools' }, h('button', { type: 'button', text: '再読み込み', onclick: read })));
      return;
    }
    form();
  }

  function form() {
    const readOnly = loaded.atRoot || loaded.fromEnvironment || !editable(e);
    const before = loaded.problem === null ? loaded.settings : null;
    const notes = [];
    if (loaded.atRoot) {
      const there = text('a', '', 'サイト設定');
      there.href = `${root}editor/settings.html`;
      notes.push(h('p', { class: 'edition-note' }, '公開中のエディションの設定は、', there, ' で変更します。'));
    } else if (loaded.fromEnvironment) notes.push(text('p', 'edition-note', 'このエディションの設定はサーバー側で決められているため、画面からは変更できません。変更はサーバー管理者に依頼してください。'));
    else if (!editable(e)) notes.push(text('p', 'edition-note', '過去のエディションは編集できません。'));
    else if (e.state === 'past') notes.push(text('p', 'edition-note', `過去のエディションですが、フォルダ ${e.folder}/ にあるため編集できます。保存すると、このエディションの公開済みのページに反映されます。`));
    if (loaded.problem !== null) notes.push(text('p', 'edition-note problem', `このエディションの設定に誤りがあるため、現在このサイトを開けません（詳細: ${loaded.problem}）。修正して保存すると上書きします。`));
    inputs = {};
    const fields = [];
    for (const [key, label, hint] of SETTING_FIELDS) {
      let input;
      if (key === 'langs' || key === 'pageType') {
        const choices = key === 'langs' ? LANG_CHOICES : [['', 'サイト（会社・お店の紹介など）'], ['article', '記事（読み物が中心）']];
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
    const fieldset = h('fieldset', { class: 'edition-fields', disabled: readOnly }, h('legend', { class: 'sr-only', text: 'サイト設定' }), fields);
    // What a site without a name does not use (a blog alone): not offered.
    const shown = () => {
      const langs = inputs.langs.input.value;
      const named = !(before !== null && before.name === '');
      for (const k of ['langs', 'icon', 'image', 'pageType']) inputs[k].el.hidden = !named;
      inputs.nameEn.el.hidden = !named || otherNameKey(langs) !== 'nameEn';
      inputs.nameJa.el.hidden = !named || otherNameKey(langs) !== 'nameJa';
    };
    const done = line();
    const save = h('button', { type: 'submit', class: 'primary', text: '保存' });
    const back = h('button', { type: 'button', text: '変更を取り消す', hidden: true });
    const close = h('button', { type: 'button', class: 'panel-cancel', text: '閉じる', onclick: () => toggle('settings', e) });
    const live = e.state === 'live' && !readOnly ? text('p', 'edition-note', '公開中のエディションです。保存すると、公開中のすべてのページにすぐ反映されます。') : null;
    let tried = false;
    const check = () => {
      const problems = settingsProblems(draft(), before);
      for (const [k, f] of Object.entries(inputs)) fieldNote(f.input, f.note, tried ? problems[k] ?? null : null);
      // A blog given to a site: the server allows it only while none of its pages would become a post.
      if (before !== null && before.blogTitle === '' && inputs.blogTitle.input.value.trim() !== '' && problems.blogTitle === undefined) {
        inputs.blogTitle.note.textContent = 'ブログを追加できるのは、アドレスの無いページ（ブログを追加すると記事として扱われるもの）が無いときだけです。ある場合は保存できません。';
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
        status(done, '入力内容に誤りがあります。各欄の下を確認してください。', 'error');
        return;
      }
      if (!dirty()) {
        status(done, '変更はありません。');
        return;
      }
      const sent = draft();
      save.disabled = true;
      save.textContent = '保存しています…';
      status(done, live === null ? '保存しています…' : '保存して、公開中のページに反映しています…');
      const res = await call(`/editions/${e.id}/settings`, settingsBody(sent, loaded.hash), { key: e.key });
      save.disabled = false;
      save.textContent = '保存';
      if (res.ok === true) {
        open = null;
        el.remove();
        renderList();
        const rewrote = Number.isInteger(res.rewrote) && res.rewrote > 0 ? `公開済みのページ ${res.rewrote} 件を更新しました。` : '';
        if (typeof res.unserved === 'string') notify(`「${e.label}」の設定を保存しましたが、このエディションのほかのファイルに誤りがあるため、今はエディタでこのエディションを開けません（詳細: ${res.unserved}）。サーバー管理者に連絡してください。`, 'warn');
        else notify(`「${e.label}」の設定を保存しました。${rewrote}`);
        return;
      }
      if (res.reason === 'no-answer') {
        status(done, 'サーバーから応答がありませんでした。保存できたかどうかを確認しています…');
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
          notify(`「${e.label}」の設定を保存しました（応答はありませんでしたが、再読み込みして確認しました）。`);
        } else {
          status(done, outcome === 'not-done' ? 'サーバーから応答がなく、設定は保存されていませんでした。もう一度「保存」を押してください。' : 'サーバーから応答がなく、保存できたかどうかを確認できませんでした。しばらくしてから「設定」を開き直して確認してください。', 'error');
        }
        return;
      }
      const why = settingsRefusal(res);
      if (why.field !== null && inputs[why.field]) {
        inputs[why.field].el.hidden = false;
        fieldNote(inputs[why.field].input, inputs[why.field].note, why.text);
        inputs[why.field].input.focus();
        status(done, '保存できませんでした。各欄の下を確認してください。', 'error');
        return;
      }
      status(done, why.text, 'error');
      // Another changed them first: read again (what was typed here is let go).
      if (res.reason === 'settings-changed') done.append(' ', h('button', { type: 'button', text: '再読み込み', onclick: read }));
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
  const el = panel(`「${e.label}」を一覧から外す`);
  const typed = field(`確認のため、アドレスに使う名前「${e.id}」を入力してください`, h('input', { autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false' }));
  const go = h('button', { type: 'submit', class: 'danger', text: '一覧から外す', disabled: true });
  const done = line();
  const f = h('form', { class: 'edition-form', novalidate: '' },
    text('p', '', 'このエディションを一覧から外します。ページ・画像・設定は削除せずサーバーに保管しますが、画面からは元に戻せません。戻すときはサーバー管理者に依頼してください。'),
    typed.el,
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: 'キャンセル', onclick: () => toggle('remove', e) }), done));
  typed.input.addEventListener('input', () => {
    go.disabled = typed.input.value.trim() !== e.id;
  });
  const gone = (to) => {
    notify(`「${e.label}」を一覧から外しました。データは削除せずサーバーに保管しています${to ? `（保管先: サーバーのデータフォルダの ${to}）` : ''}。戻すときはサーバー管理者に依頼してください。`);
  };
  f.addEventListener('submit', sends(async (event) => {
    event.preventDefault();
    if (typed.input.value.trim() !== e.id) return;
    go.disabled = true;
    go.textContent = '外しています…';
    status(done, '一覧から外しています…');
    const res = await call(`/editions/${e.id}/remove`, { confirm: e.id }, { key: e.key });
    go.textContent = '一覧から外す';
    if (res.ok === true) {
      open = null;
      await refresh();
      gone(typeof res.removedTo === 'string' ? res.removedTo : null);
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, 'サーバーから応答がありませんでした。外せたかどうかを一覧で確認しています…');
      const outcome = await settle(async (list) => removeOutcome(list, e.id));
      if (outcome === 'done') {
        open = null;
        renderList();
        gone(null);
        return;
      }
      go.disabled = false;
      status(done, outcome === 'not-done' ? 'サーバーから応答がなく、一覧から外れていませんでした。もう一度「一覧から外す」を押してください。' : 'サーバーから応答がなく、外せたかどうかを確認できませんでした。しばらくしてから一覧を再読み込みして確認してください。', 'error');
      return;
    }
    go.disabled = false;
    status(done, manageRefusal(res, '一覧から外せませんでした。もう一度試してください。'), 'error');
  }));
  el.append(f);
  return { el, dirty: () => false };
}

// ------------------------------------------------------------ 名前を変更 (edition-rename.md §3.5, §4.4)

function renamePanel(e) {
  const el = panel(`「${e.label}」の名前を変更`);
  const label = field('表示名', h('input', { maxlength: '60', autocomplete: 'off', value: e.label }), '管理画面に表示される名前です。');
  const id = field('アドレスに使う名前', h('input', { maxlength: '32', autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', inputmode: 'url', value: e.id }), '英小文字・数字・ハイフンで入力します。編集画面のアドレスに使われます。');
  const site = text('p', 'posts-hint', renameSiteNote(e));
  // Its public folder (§4.4): only one that has one (a past one at the site's root, one in its own folder).
  const folderNow = publicFolderOf(e);
  const folder = folderNow === null ? null : field('公開フォルダ名', h('input', { maxlength: '129', autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', inputmode: 'url', value: folderNow }),
    `${e.folder ? '英小文字・数字・ハイフンの名前を 1 つ入力します' : '英小文字・数字・ハイフンの名前を 1 つか 2 つ（例: 2026、archive/2026）入力します'}。公開サイトのアドレス（${e.url ?? `サイトの ${folderNow}/`}）に使われます。`);
  // What changes, as its look says it (the server's: before → after).
  const changes = h('div', { class: 'edition-plan', 'aria-live': 'polite' });
  const keepId = newId('r');
  const keep = h('input', { type: 'checkbox', id: keepId, checked: true });
  const keepNote = text('p', 'posts-hint', redirectNote(true));
  const keepBox = h('div', { class: 'form-field form-choices' }, h('label', { for: keepId }, keep, ' 古いアドレスを新しいアドレスへ転送する'), keepNote);
  // The public folder's part: what its look says, whether its old address sends on, the name tag typed.
  const moveId = newId('r');
  const move = h('input', { type: 'checkbox', id: moveId, checked: true });
  const moveNote = text('p', 'posts-hint', folderRedirectNote(true, e.url));
  const moveBox = h('div', { class: 'form-field form-choices' }, h('label', { for: moveId }, move, ' 古いアドレスを新しいアドレスへ転送する'), moveNote);
  const look = h('div', { class: 'switch-look', 'aria-live': 'polite' });
  const confirm = field(`確認のため、エディションの表示名「${e.label}」を入力してください`, h('input', { autocomplete: 'off' }));
  const folderPart = folder === null ? null : h('div', { class: 'switch-go', hidden: true },
    text('h4', '', '公開サイトのアドレスの変更'),
    text('p', '', '公開フォルダ名を変えると、このエディションのページ・画像を新しいフォルダに書き直します。サイトが大きいと数分かかることがあります。まず事前チェックで何が起きるかを確認します（事前チェックでは何も変更されません）。'),
    look, moveBox, confirm.el);
  const go = h('button', { type: 'submit', class: 'primary', text: '名前を変更', disabled: true });
  const why = text('p', 'posts-hint', '');
  const done = line();
  const f = h('form', { class: 'edition-form', novalidate: '' }, label.el, id.el, site, changes, keepBox, ...(folder === null ? [] : [folder.el, folderPart]),
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: 'キャンセル', onclick: () => toggle('rename', e) }), done), why);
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
      redraw(look, [text('p', 'plan-line problem', `事前チェックができませんでした。${renameRefusal(res).text}`)]);
      return;
    }
    const p = readFolderLook(res.folder);
    const problems = renameProblemLines(res.problems);
    const parts = [];
    if (problems.length > 0) {
      parts.push(h('div', { class: 'switch-problems', role: 'alert' }, text('p', '', 'このままでは変更できません。'), h('ul', {}, problems.map((x) => text('li', '', x)))));
    } else if (res.ready === true) {
      parts.push(text('p', 'posts-status ok', `変更できます。下に表示名「${e.label}」を入力してください。`));
    }
    if (p !== null && !p.private && p.redirect && p.stubs.count > 0) {
      parts.push(h('section', { class: 'switch-part' },
        text('h4', '', `案内ページ ${p.stubs.count} 件`),
        text('p', 'posts-hint', `古いフォルダ（${p.from}/）のページの場所に、新しいフォルダ（${p.to}/）の同じページへ案内するページを置きます。外部のリンクや検索結果から来た人が、行き止まりにならないようにするためです。`),
        p.stubs.sample.length > 0 ? h('details', {}, h('summary', { text: '置く場所の例を表示' }), h('ul', { class: 'switch-plain' }, p.stubs.sample.map((s) => text('li', '', `${s.path} → ${s.to}`)))) : null));
    }
    if (p !== null && p.moved > 0) parts.push(text('p', 'posts-hint', `サイトのトップに置いた案内ページ ${p.moved} 件の行き先も、新しいフォルダに変更します。`));
    if (p !== null && p.notes.length > 0) {
      parts.push(h('section', { class: 'switch-part' }, text('h4', '', '変更したあとに必要なこと'), h('ul', { class: 'switch-plain' }, p.notes.map((x) => text('li', '', x.replace(/。?$/, '。'))))));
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
    else if (switching) reason = '公開の切り替えなどの処理中です。終わるまでお待ちください。';
    else if (wrong) reason = '';
    else if (!renameChanges(e, t)) reason = folder === null ? '表示名かアドレスに使う名前を変更すると押せます。' : '表示名・アドレスに使う名前・公開フォルダ名のどれかを変更すると押せます。';
    else if (movesFolder(t)) {
      if (folderLook === null || lookedWith !== lookKey(t)) reason = '事前チェックが終わると押せます。';
      else if (folderLook.ok !== true || folderLook.ready !== true) reason = '事前チェックで見つかった問題を解決すると押せます。';
      else if (t.confirm.trim() !== e.label) reason = `表示名「${e.label}」を入力すると押せます。`;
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
      redraw(look, [text('p', 'posts-hint', '事前チェックしています…')]);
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
        changes.replaceChildren(text('p', 'plan-line problem', problem ? `${problem.message}。` : `変わるアドレスを確認できませんでした。${renameRefusal(res).text}`));
        setGo();
        return;
      }
      const lines = changeLines(res.changes);
      changes.replaceChildren(...(lines.length === 0 ? [] : [text('p', '', '変更すると、次のアドレスが変わります。'), h('ul', {}, lines.map((x) => text('li', '', x)))]));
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
    go.textContent = '変更しています…';
    status(done, moved ? '公開フォルダ名を変更しています。サイトが大きいと数分かかることがあります。この画面を閉じても、処理は最後まで続きます。' : '名前を変更しています…');
    const res = await call(`/editions/${e.id}/rename`, renameBody(e, t), { key: e.key });
    go.textContent = '名前を変更';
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
      const unwritten = typeof res.notRewritten === 'string' && typeof res.message === 'string' ? `${res.message}。` : null;
      notify(unwritten === null ? renameDone(e, t) : `${renameDone(e, t)}${unwritten}`, unwritten === null ? 'ok' : 'warn', details);
    };
    if (res.ok === true) {
      const left = Array.isArray(res.leftInFolder) ? res.leftInFolder.filter((x) => typeof x === 'string') : [];
      await finished([
        left.length > 0 ? `古いフォルダ（${folderNow}/）には、WebGenEngine 以外で置かれたファイルを残しました: ${left.slice(0, 5).join('、')}${left.length > 5 ? ' ほか' : ''}` : '',
        typeof res.rootNotWritten === 'string' ? `サイトのトップの .htaccess とフォームのページを書き直せませんでした（${res.rootNotWritten}）。サーバー管理者に連絡してください。` : '',
      ].filter(Boolean));
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, 'サーバーから応答がありませんでした。変更できたかどうかを一覧で確認しています…');
      const outcome = await settle(async (list) => renameOutcome(list, t), () => status(done, '公開の切り替えなどの処理中です。終わるのを待っています…'));
      if (outcome === 'done') {
        await finished();
        return;
      }
      gate();
      status(done, outcome === 'not-done' ? 'サーバーから応答がなく、名前は変更されていませんでした。もう一度押してください。' : 'サーバーから応答がなく、変更できたかどうかを確認できませんでした。しばらくしてから一覧を再読み込みして確認してください。', 'error');
      return;
    }
    if (res.reason === 'rename-failed') {
      open = null;
      await refresh();
      notify(res.recovered === true
        ? `公開フォルダ名の変更に失敗しました。途中までの変更は元に戻したため、「${e.label}」は ${folderNow}/ にあるままです。サーバー管理者に連絡してください。`
        : '公開フォルダ名の変更に失敗し、元の状態に戻しきれていません。すぐにサーバー管理者に連絡してください。', 'error', [typeof res.message === 'string' ? res.message : '', ...(Array.isArray(res.errors) ? res.errors.filter((x) => typeof x === 'string') : [])].filter(Boolean));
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
        type: 'button', 'data-kind': 'drop', text: '転送を削除', 'aria-label': `「${old}」からの転送を削除`, disabled: sending || switching,
        onclick: sends(async () => {
          if (!window.confirm(asked(old))) return;
          status(out, '転送を削除しています…');
          const res = await call(`/editions/${e.id}/rename`, bodyOf(old), { key: e.key });
          if (res.ok === true) {
            open = null;
            await refresh();
            notify(said(old, res));
            return;
          }
          status(out, res.reason === 'no-answer'
            ? 'サーバーから応答がありませんでした。一覧を再読み込みして、転送が残っているか確認してください。'
            : renameRefusal(res).text, 'error');
        }),
      })));
    return h('section', { class: 'edition-private-tools' }, text('h4', '', title), text('p', 'posts-hint', hint), h('ul', { class: 'edition-renamed-from' }, rows), out);
  };
  if ((e.renamedFrom ?? []).length > 0) {
    el.append(dropList('古いアドレスからの転送', '次の古いアドレスを開くと、このエディションの同じページに移動します。転送を削除すると、古いアドレスはリンク切れになります。', e.renamedFrom,
      (old) => `${root}e/${old}/editor/`, (old) => ({ dropRedirect: old }),
      (old) => `「${old}」からの転送を削除しますか？古いアドレスはリンク切れになり、「${old}」はほかのエディションに使えるようになります。`,
      (old) => `「${old}」からの転送を削除しました。古いアドレスはリンク切れになります。`));
  }
  if ((e.folderRenamedFrom ?? []).length > 0) {
    el.append(dropList('公開サイトの古いアドレスからの転送', `次の古いフォルダのページには、このエディションの同じページへ案内するページを置いています。転送を削除すると、案内するページを削除し、古いアドレスはリンク切れになります。`, e.folderRenamedFrom,
      (old) => `サイトの ${old}/`, (old) => ({ dropFolderRedirect: old }),
      (old) => `サイトの ${old}/ からの転送を削除しますか？案内するページを削除し、古いアドレスはリンク切れになります。${old} はほかのエディションの公開フォルダ名に使えるようになります。`,
      (old, res) => `サイトの ${old}/ からの転送を削除しました。古いアドレスはリンク切れになります。${Array.isArray(res.leftInFolder) && res.leftInFolder.length > 0 ? `${old}/ には、WebGenEngine 以外で置かれたファイルが残っています。` : ''}`));
  }
  return { el, dirty: () => renameChanges(e, typed()), first: label.input };
}

// ------------------------------------------------------------ 見せ方 (editions.md §5.1, §5.2, §8.6)

function visibilityPanel(e) {
  // Its name tag typed before it is made private: the live one stopped, and the one the site's top
  // sends to (§14.14: the top then says the site is stopped).
  const stopping = (to) => needsConfirm(e, to, view);
  const el = panel(`「${e.label}」の公開範囲`);
  el.append(text('p', '', `現在の公開範囲は「${visibilityBadge(e)}」です。`));
  const name = newId('v');
  const choices = h('fieldset', { class: 'form-field form-choices' }, h('legend', { text: '公開範囲を選択' }));
  for (const c of visibilityChoices(e, view)) {
    choices.append(h('label', {},
      h('input', { type: 'radio', name, value: c.value, checked: c.value === e.visibility }),
      ` ${c.label}${c.value === e.visibility || c.own ? `（${[c.value === e.visibility && '現在', c.own && '標準'].filter(Boolean).join('・')}）` : ''} `,
      text('span', 'choice-note', c.note)));
  }
  const chosen = () => choices.querySelector('input:checked')?.value ?? e.visibility;
  const effects = h('div', { class: 'edition-plan', 'aria-live': 'polite' });
  const typed = field(`確認のため、${e.state === 'live' ? '公開中の' : ''}エディションの表示名「${e.label}」を入力してください`, h('input', { autocomplete: 'off', spellcheck: 'false' }));
  typed.el.hidden = true;
  const go = h('button', { type: 'submit', class: 'primary', text: '公開範囲を変更', disabled: true });
  const why = text('p', 'posts-hint', '');
  const done = line();
  const f = h('form', { class: 'edition-form', novalidate: '' }, choices, effects, typed.el,
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: 'キャンセル', onclick: () => toggle('visibility', e) }), done), why);

  // What changing it does, said before it is sent; the button says what it does, and why it waits.
  function gate() {
    const to = chosen();
    const lines = visibilityEffects(e, to, view);
    effects.replaceChildren(...(lines.length === 0 ? [] : [text('p', '', '変更すると、次のようになります。'), h('ul', {}, lines.map((x) => text('li', '', x)))]));
    typed.el.hidden = !stopping(to);
    go.className = stopping(to) ? 'danger' : 'primary';
    go.textContent = stopping(to) ? (e.state === 'live' ? '公開を停止' : '非公開にする') : e.state === 'live' && e.visibility === 'private' && to !== 'private' ? '公開を再開' : '公開範囲を変更';
    const reason = to === e.visibility ? '現在の公開範囲と同じです。別の公開範囲を選んでください。'
      : stopping(to) && typed.input.value.trim() !== e.label ? '表示名を入力すると押せます。' : '';
    // While one is sent the button is held by the send itself (sends() refuses a second one): after a
    // refusal it is ready again at once.
    go.disabled = reason !== '' || switching;
    why.textContent = switching ? '公開の切り替えなどの処理中です。終わるまでお待ちください。' : reason;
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
    go.textContent = '変更しています…';
    status(done, 'ページを更新しています。ページが多いと時間がかかることがあります…');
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
      status(done, 'サーバーから応答がありませんでした。変更できたかどうかを一覧で確認しています…');
      const outcome = await settle(async (list) => visibilityOutcome(list, e.id, to), () => status(done, '公開の切り替えなどの処理中です。終わるのを待っています…'));
      if (outcome === 'done') {
        open = null;
        renderList();
        notify(visibilityDone({ changed: true }, e, to, view).words);
        return;
      }
      gate();
      status(done, outcome === 'not-done' ? 'サーバーから応答がなく、公開範囲は変更されていませんでした。もう一度押してください。' : 'サーバーから応答がなく、変更できたかどうかを確認できませんでした。しばらくしてから一覧を再読み込みして確認してください。', 'error');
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
      status(said, '送信しています…');
      const res = await call(`/editions/${e.id}/visibility`, { visibility: 'private', ...body }, { key: e.key });
      if (res.ok === true) {
        const out = okWords(res);
        open = null;
        await refresh();
        notify(out.words, 'ok', out.details);
        return;
      }
      status(said, res.reason === 'no-answer'
        ? 'サーバーから応答がありませんでした。もう一度押してください（繰り返し押しても結果は変わりません）。'
        : manageRefusal(res, '処理できませんでした。もう一度試してください。'), 'error');
    });
    el.append(h('section', { class: 'edition-private-tools' },
      text('h4', '', '非公開中の操作'),
      h('div', { class: 'tool-row' },
        h('button', { type: 'button', 'data-kind': 'sweep', text: '残ったファイルを削除', disabled: sending || switching, onclick: ask({ sweep: true }, (res) => sweepDone(res, e, view)) }),
        text('p', 'posts-hint', `${e.folder ? `フォルダ ${e.folder}/` : e.state === 'live' ? 'サイトのトップ' : '以前公開していた場所'}に残った、WebGenEngine が作成したファイルを削除します。WebGenEngine 以外で置かれたファイルや、変更されたファイルは削除しません（ある場合はファイル名を表示します）。`)),
      // A server on its own lets in whoever is signed in: signing out or a stopped account ends it.
      standalone ? '' : h('div', { class: 'tool-row' },
        h('button', { type: 'button', 'data-kind': 'revoke', text: '閲覧を取り消す', disabled: sending || switching, onclick: ask({ revoke: true }, (res) => ({ words: revokeDone(res, e), details: [] })) }),
        text('p', 'posts-hint', 'これまでに「関係者に見せる」から開いた人が、見られなくなります。もう一度見るには、ポータルから開き直します。')),
      said));
  }
  return { el, dirty: () => chosen() !== e.visibility || typed.input.value.trim() !== '', first: choices.querySelector('input:checked') };
}

// ------------------------------------------------------------ the files the server did not write (§9, §14.4)

// Where a switch or the move to folders puts what is chosen: the past one's folder, or its own.
const PAST_FOLDER = {
  copy: '過去のフォルダへコピー',
  retire: '過去のフォルダへ移動',
  hint: 'サイトのトップにある、WebGenEngine 以外で置かれたもの（画像・地図・ページなど）と、現在のページからリンクされているものです。リンクされているものは過去のフォルダへコピーしないと、過去のエディションのページからリンク切れになります。「過去のフォルダへ移動」を選ぶと、過去のフォルダへコピーしてからサイトのトップから外します（切り替えを取り消すと元の場所に戻ります）。',
};
const OWN_FOLDER = {
  copy: 'フォルダへコピー',
  retire: 'フォルダへ移動',
  hint: 'サイトのトップにある、WebGenEngine 以外で置かれたもの（画像・地図・ページなど）と、現在のページからリンクされているものです。リンクされているものはフォルダへコピーしないと、フォルダに移したページからリンク切れになります。「フォルダへ移動」を選ぶと、フォルダへコピーしてからサイトのトップから外します（この操作を取り消すと元の場所に戻ります）。',
};

/**
 * The files and folders the server did not write (the look's rootOther and outside), each with its
 * choice: not copied, copied, or copied and taken off the root; and, when there are too many to list,
 * a path typed by hand. $state: { key (the panel's), files (per path), extra (paths typed), ask (the
 * look asked again) }; $words: where they go.
 */
function fileSection(p, state, words) {
  const { key, files, extra, ask } = state;
  const rows = fileRows(p);
  const typedRows = extra.filter((x) => !rows.some((r) => r.path === x));
  const fileRow = (r, typed) => {
    const notes = [];
    if (r.kind === 'dir') notes.push('（フォルダ）');
    if (!r.exists) notes.push('（サイトに無いファイル）');
    if (r.referenced === false) notes.push('どのページからもリンクされていません');
    if (r.pages.length > 0) notes.push(`リンク元のページ: ${r.pages.join('、')}`);
    if (r.inside.length > 0) notes.push(`この中でリンクされているもの: ${r.inside.map((x) => x.path).join('、')}`);
    const li = h('li', { class: 'switch-item', 'data-path': r.path }, h('span', { class: 'switch-path' }, r.path, notes.map((n) => text('span', 'switch-note', n))));
    if (!r.exists) {
      li.append(text('span', 'switch-note', 'サイトに無いため、コピーできません。'));
      return li;
    }
    const choices = typed ? [['copy', words.copy], ['retire', words.retire]] : [['none', 'コピーしない'], ['copy', words.copy], ['retire', words.retire]];
    const group = h('span', { class: 'switch-choices', role: 'radiogroup', 'aria-label': `${r.path} をどうするか` },
      choices.map(([v, w]) => h('label', {}, h('input', { type: 'radio', name: `file-${key}-${r.path}`, value: v, checked: (files[r.path] ?? 'none') === v, onchange: () => { files[r.path] = v; ask(); } }), ` ${w}`)));
    if (typed) {
      group.append(h('button', { type: 'button', text: '一覧から除く', 'data-key': `drop-${r.path}`, onclick: () => {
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
  for (const x of typedRows) fileList.append(fileRow({ path: x, kind: null, exists: true, referenced: null, pages: [], inside: [] }, true));
  const section = h('section', { class: 'switch-part' },
    text('h4', '', 'WebGenEngine 以外で置かれたファイルとフォルダ'),
    text('p', 'posts-hint', words.hint),
    rows.length === 0 && typedRows.length === 0 ? text('p', 'posts-hint', 'ありません。') : fileList);
  if (p.rootOtherTruncated) {
    const typed = field('ほかにコピー・移動するもの（サイト内の場所）', h('input', { autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', 'data-key': 'typed-path' }), 'ファイルとフォルダが多いため、一部だけを表示しています。ほかは場所を入力して追加します（例: check.html、img/map.png）。');
    const add = h('button', { type: 'button', text: '追加', 'data-key': 'typed-add' });
    add.addEventListener('click', () => {
      const path = rootPathOf(typed.input.value);
      if (path === null) {
        fieldNote(typed.input, typed.note, 'サイト内の場所を、英数字と . _ - / で入力してください（例: check.html）。');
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
  const el = panel(`「${e.label}」に公開を切り替え`);
  el.append(text('p', '', between
    ? `現在公開中の「${live.label}」は過去のエディションになり、フォルダ ${live.folder}/ にそのまま残ります（アドレスは変わりません）。「${e.label}」は新しいフォルダに公開し、サイトのトップの転送先も「${e.label}」に変更します。まず事前チェックで何が起きるかを確認します（事前チェックでは何も変更されません）。`
    : `現在公開中の「${live.label}」は過去のエディションになり、サイト内のフォルダに残ります。まず事前チェックで何が起きるかを確認し、必要な項目を選びます（事前チェックでは何も変更されません）。`));
  const taken = between ? foldersTaken(editions, e.id) : editions.filter((x) => x.state === 'past' && x.archivePath).map((x) => x.archivePath.split('/')[0]);
  const pathProblem = (path) => (between ? folderProblem(path, taken) : archivePathProblem(path, taken));
  const archive = field(between ? '公開するフォルダ名' : '現在のサイトを残すフォルダ名', h('input', { value: between ? e.id : live.id, autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false' }));
  // The site's address: the live one's without its folder.
  const siteUrl = between && live.url?.endsWith(`/${live.folder}/`) ? live.url.slice(0, -live.folder.length - 1) : null;
  const archiveHint = () => {
    const path = archive.input.value.trim();
    if (between) return siteUrl ? `切り替え後、「${e.label}」は ${siteUrl}${path}/ で見られます。` : `切り替え後、「${e.label}」はサイト内の ${path}/ で見られます。`;
    return live.url ? `切り替え後、現在のサイトは ${live.url.replace(/\/?$/, '/')}${path}/ で見られます。` : `切り替え後、現在のサイトはサイト内の ${path}/ で見られます。`;
  };
  archive.note.textContent = archiveHint();
  const again = h('button', { type: 'button', text: '再チェック' });
  const lookLine = line();
  const look = h('div', { class: 'switch-look' });
  el.append(archive.el, h('p', { class: 'edition-tools' }, again), lookLine, look);

  // What was chosen: per path of the root, per prepared post; paths typed by hand.
  const files = {};
  const posts = {};
  const extra = [];
  let preview = null;
  let previewedWith = null;
  let asked = 0;
  let timer = null;
  let running = false;
  const body = () => (between ? folderSwitchBody({ folder: archive.input.value, posts }) : switchBody({ archivePath: archive.input.value, files, posts }));
  const fresh = () => preview !== null && previewedWith === JSON.stringify(body());

  // The last part: the new live one's name tag typed, then the switch.
  const confirm = field(`確認のため、公開するエディションの表示名「${e.label}」を入力してください`, h('input', { autocomplete: 'off' }));
  const go = h('button', { type: 'button', class: 'primary', text: '公開を切り替え', disabled: true });
  const why = text('p', 'posts-hint', '');
  const done = line();
  el.append(h('div', { class: 'switch-go' },
    text('h4', '', '公開の切り替え'),
    text('p', '', `切り替えると、公開中のサイトがすぐに「${e.label}」になります。数分かかることがあります。あとから「この切り替えを取り消す」で元に戻せます。`),
    confirm.el,
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: 'キャンセル', onclick: () => toggle('switch', e) })),
    why, done));

  // Whether the switch may be pressed, and why not.
  function gate() {
    let reason = '';
    if (running) reason = '';
    else if (pathProblem(archive.input.value.trim()) !== null) reason = 'フォルダ名を修正すると、事前チェックをします。';
    else if (preview === null) reason = '事前チェックが終わると、切り替えられます。';
    else if (!fresh()) reason = '選択が変わったため、事前チェックをやり直しています…';
    else if (!preview.ready) reason = '事前チェックで見つかった問題を解決すると、切り替えられます。';
    else if (confirm.input.value.trim() !== e.label) reason = `表示名「${e.label}」を入力すると押せます。`;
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
      status(lookLine, '事前チェックしています…');
      const res = await call(`/editions/${e.id}/switch/preview`, sent, { key: e.key });
      if (n !== asked) return;
      look.classList.remove('loading');
      const p = readPreview(res);
      if (p === null) {
        preview = null;
        look.replaceChildren();
        status(lookLine, res.reason === 'no-answer' ? '事前チェックの応答がありませんでした。「再チェック」を押してください。' : manageRefusal(res, '事前チェックができませんでした。'), 'error');
        gate();
        return;
      }
      preview = p;
      previewedWith = JSON.stringify(sent);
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
      parts.push(text('p', '', `「${p.to?.label ?? e.label}」をフォルダ ${folder}/${p.folder?.url ? `（${p.folder.url}）` : ''} に公開し、「${from}」は過去のエディションとしてフォルダ ${live.folder}/ に残します。`));
    } else {
      parts.push(text('p', '', `「${p.to?.label ?? e.label}」を公開中にし、「${from}」を過去のフォルダ ${p.archive?.path ?? archive.input.value.trim()}/${p.archive?.url ? `（${p.archive.url}）` : ''} に残します。`));
    }
    // How the two are shown after it (§9.3), when either is not as its state's own.
    if (p.visibilityNotes.length > 0) parts.push(h('div', { class: 'switch-part visibility-notes' }, text('h4', '', '公開範囲'), h('ul', {}, p.visibilityNotes.map((x) => text('li', '', x)))));
    if (p.problems.length > 0) {
      parts.push(h('div', { class: 'switch-problems', role: 'alert' }, text('p', '', 'このままでは切り替えられません。'), h('ul', {}, p.problems.map((x) => text('li', '', problemWords(x, between ? 'folder-switch' : null))))));
    } else if (p.ready) {
      parts.push(text('p', 'posts-status ok', '切り替えられます。下の「公開の切り替え」で表示名を入力してください。'));
    }
    if (!p.opened) return parts;

    if (between) {
      // Where the site's top sends, before and after (§14.6), and the server's notes.
      const name = (t) => (t === null ? null : `「${labelOf(t.id)}」${t.url ? `（${t.url}）` : ''}`);
      const topNow = name(p.top?.now ?? null);
      const topAfter = name(p.top?.after ?? null);
      const topLines = [
        topNow !== null && `現在の転送先: ${topNow}`,
        topAfter !== null && `切り替え後の転送先: ${topAfter}`,
        ...(p.notes ?? []).map((x) => `${x}。`),
      ].filter(Boolean);
      if (topLines.length > 0) parts.push(h('section', { class: 'switch-part' }, text('h4', '', 'サイトのトップの転送'), h('ul', { class: 'switch-plain' }, topLines.map((x) => text('li', '', x)))));
    } else {
      // The files and folders the server did not write.
      parts.push(fileSection(p, { key: e.id, files, extra, ask }, PAST_FOLDER));
    }

    // The posts: the live one's go with it; the prepared one's are chosen one by one.
    const choose = postsToChoose(p);
    const deleted = p.prepared.filter((x) => x.deleted);
    const left = choose.filter((x) => posts[x.id] !== 'keep' && posts[x.id] !== 'drop').length;
    const postSection = h('section', { class: 'switch-part' },
      text('h4', '', 'ブログの記事'),
      text('p', 'posts-hint', between
        ? `記事は移しません。「${from}」の記事は、フォルダ ${live.folder}/ のブログにそのまま残ります（各エディションのブログは、それぞれのフォルダにあります）。`
        : `現在のサイトの記事 ${p.move.length} 件は、そのまま新しい公開中のサイトへ移ります（記事のアドレスは変わりません）。`));
    if (choose.length > 0) {
      postSection.append(text('p', '', `「${e.label}」で書いた記事です。テスト用の記事がそのまま公開されないよう、1 件ずつ「残す」（${between ? `「${e.label}」のブログで公開` : '公開中のブログに追加'}）か「削除」かを選んでください。${left > 0 ? `あと ${left} 件です。` : ''}`));
      postSection.append(h('ul', { class: 'switch-list' }, choose.map((post) => h('li', { class: 'switch-item' },
        h('span', { class: 'switch-path' }, post.title, text('span', 'switch-note', post.published ? (view.standalone ? '（このエディションで公開済み）' : '（確認用サイトに公開中）') : '（下書き）')),
        h('span', { class: 'switch-choices', role: 'radiogroup', 'aria-label': `記事「${post.title}」をどうするか` },
          [['keep', '残す'], ['drop', '削除（ゴミ箱へ）']].map(([v, w]) => h('label', {},
            h('input', { type: 'radio', name: `post-${e.id}-${post.id}`, value: v, checked: posts[post.id] === v, onchange: () => { posts[post.id] = v; ask(); } }), ` ${w}`)))))));
    }
    if (deleted.length > 0) postSection.append(text('p', 'posts-hint', `「${e.label}」で削除した記事 ${deleted.length} 件は、「削除」として扱います。`));
    parts.push(postSection);

    const waits = [[p.from?.label ?? live.label, pendingWords(p.pending.from)], [p.to?.label ?? e.label, pendingWords(p.pending.to)]].filter(([, w]) => w !== '');
    if (waits.length > 0) {
      parts.push(h('section', { class: 'switch-part' },
        text('h4', '', '未完了の作業（残っていても切り替えられます）'),
        h('ul', { class: 'switch-plain' }, waits.map(([label, words]) => text('li', '', `「${label}」: ${words}`)))));
    }
    if (p.stubs.count > 0) {
      parts.push(h('section', { class: 'switch-part' },
        text('h4', '', `案内ページ ${p.stubs.count} 件`),
        text('p', 'posts-hint', '新しいエディションに無いページの場所には、過去のフォルダの同じページへの案内ページを置きます。外部のリンクや検索結果から来た人が、行き止まりにならないようにするためです。'),
        p.stubs.sample.length > 0 ? h('details', {}, h('summary', { text: '置く場所の例を表示' }), h('ul', { class: 'switch-plain' }, p.stubs.sample.map((s) => text('li', '', s)))) : null));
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
    go.textContent = '切り替えています…';
    status(done, '公開を切り替えています。サイトが大きいと数分かかることがあります。この画面を閉じても、処理は最後まで続きます。');
    const said = (a) => (between
      ? `公開を切り替えました。「${e.label}」がフォルダ ${sent.folder}/ で公開中になり、「${fromLabel}」は過去のエディションとしてフォルダ ${live.folder}/ に残っています。`
      : `公開を切り替えました。「${e.label}」が公開中になり、「${fromLabel}」は過去のエディションとしてフォルダ ${a?.path ?? sent.archivePath}/${a?.url ? `（${a.url}）` : ''} に残りました。`);
    const res = await call(`/editions/${e.id}/switch`, sent, { key: e.key });
    const finish = () => {
      running = false;
      go.textContent = '公開を切り替え';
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
      status(done, '公開を切り替える準備ができていません。事前チェックで見つかった問題を解決してください。', 'error');
      return;
    }
    if (res.reason === 'switch-failed') {
      open = null;
      await refresh();
      notify(res.recovered === true
        ? `公開の切り替えに失敗しました。途中までの変更は元に戻したため、公開中は「${fromLabel}」のままです。サーバー管理者に連絡してください。`
        : '公開の切り替えに失敗し、元の状態に戻しきれていません。すぐにサーバー管理者に連絡してください。', 'error', [typeof res.message === 'string' ? res.message : '', ...(Array.isArray(res.errors) ? res.errors.filter((x) => typeof x === 'string') : [])].filter(Boolean));
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, 'サーバーから応答がありませんでした。切り替えが終わったかどうかを一覧で確認しています…（数分かかることがあります）');
      const outcome = await settle((list) => switchOutcome(before, list, e.id), () => status(done, '公開を切り替えています。終わるまで待っています。この画面を閉じても、処理は最後まで続きます…'));
      if (outcome === 'done') {
        open = null;
        el.remove();
        renderList();
        notify(`${said(kept)}（応答はありませんでしたが、一覧を再読み込みして確認しました）`);
        return;
      }
      finish();
      status(done, outcome === 'not-done' ? 'サーバーから応答がなく、公開は切り替わっていませんでした。「再チェック」を押してから、もう一度試してください。' : 'サーバーから応答がなく、切り替えが終わったかどうかを確認できませんでした。しばらくしてから一覧を再読み込みして確認してください。', 'error');
      return;
    }
    finish();
    status(done, manageRefusal(res, '公開を切り替えられませんでした。もう一度試してください。'), 'error');
  }));

  ask(0);
  // Leaving with choices made asks first (the posts' choices take a while to make again).
  return { el, dirty: () => Object.keys(posts).length > 0 || Object.values(files).some((v) => v !== 'none') };
}

// ------------------------------------------------------------ 取り消し (editions.md §9)

function undoPanel() {
  const l = lastSwitch;
  const from = labelOf(l.from);
  const to = labelOf(l.to);
  // Its words by what it was (§14.14): a switch, a move to folders, a switch between folders.
  const kind = l.kind ?? null;
  const words = lastSwitchWords(l, labelOf);
  const el = panel(words.panelTitle);
  el.append(text('p', '', words.intro));
  const lookLine = line();
  const look = h('div', { class: 'switch-look' });
  const go = h('button', { type: 'button', class: 'danger', text: '取り消す', disabled: true });
  const done = line();
  el.append(lookLine, look, h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: 'キャンセル', onclick: () => toggle('undo') }), done));

  const draw = (u) => {
    look.replaceChildren(h('ul', { class: 'switch-plain' }, undoLines(u, kind, from, to, view.top?.id === l.to).map((x) => text('li', '', x))));
    if (u.problems.length > 0) look.append(h('div', { class: 'switch-problems', role: 'alert' }, text('p', '', 'このままでは取り消せません。'), h('ul', {}, u.problems.map((x) => text('li', '', problemWords(x, kind))))));
    go.disabled = !u.ready;
  };

  (async () => {
    status(lookLine, '取り消しの事前チェックをしています…');
    const res = await call('/editions/undo-switch', { dryRun: true });
    const u = res.ok === true ? readUndoLook(res) : null;
    if (u === null) {
      status(lookLine, res.reason === 'no-answer' ? '事前チェックの応答がありませんでした。閉じて開き直してください。' : manageRefusal(res, '取り消しの事前チェックができませんでした。'), 'error');
      return;
    }
    status(lookLine, '');
    draw(u);
  })();

  const undone = words.done;
  go.addEventListener('click', sends(async () => {
    go.disabled = true;
    go.textContent = '取り消しています…';
    status(done, '取り消しています。数分かかることがあります。この画面を閉じても、処理は最後まで続きます。');
    const res = await call('/editions/undo-switch', {});
    go.textContent = '取り消す';
    if (res.ok === true) {
      open = null;
      await refresh();
      notify(undone, 'ok', undoDetails(res, l.archivePath, kind));
      return;
    }
    if (res.reason === 'not-ready') {
      const u = readUndoLook(res);
      if (u !== null) draw(u);
      status(done, '取り消しの準備ができていません。下の問題を解決してください。', 'error');
      return;
    }
    if (res.reason === 'undo-failed') {
      open = null;
      await refresh();
      notify(words.failed(res.recovered === true), 'error', [typeof res.message === 'string' ? res.message : '', ...(Array.isArray(res.errors) ? res.errors.filter((x) => typeof x === 'string') : [])].filter(Boolean));
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, 'サーバーから応答がありませんでした。取り消せたかどうかを一覧で確認しています…（数分かかることがあります）');
      const outcome = await settle((list) => undoOutcome(l, list), () => status(done, '取り消しています。終わるまで待っています…'));
      if (outcome === 'done') {
        open = null;
        renderLastSwitch();
        notify(`${undone}（応答はありませんでしたが、一覧を再読み込みして確認しました）`);
        return;
      }
      go.disabled = false;
      status(done, outcome === 'not-done' ? 'サーバーから応答がなく、取り消しは行われていませんでした。もう一度試してください。' : 'サーバーから応答がなく、取り消せたかどうかを確認できませんでした。しばらくしてから一覧を再読み込みして確認してください。', 'error');
      return;
    }
    go.disabled = false;
    status(done, manageRefusal(res, '取り消せませんでした。もう一度試してください。'), 'error');
  }));
  return { el, dirty: () => false };
}

// ------------------------------------------------------------ フォルダに移す (editions.md §14.4, §14.12)

function foldersPanel(e) {
  const el = panel(`「${e.label}」をフォルダに移す`);
  el.append(text('p', '', `「${e.label}」のページ・ブログ・画像をサイトのトップからフォルダに移し、サイトのトップ（index.html）には、そのフォルダへ転送するページを置きます。移したあとは、公開を切り替えてもエディションのアドレスは変わらず、サイトのトップの転送先だけが変わります。まず事前チェックで何が起きるかを確認します（事前チェックでは何も変更されません）。`));
  const taken = foldersTaken(editions, e.id);
  const folder = field('移すフォルダ名', h('input', { value: e.id, autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false' }));
  const folderHint = () => {
    const name = folder.input.value.trim();
    return e.url ? `移したあと、「${e.label}」は ${e.url.replace(/\/?$/, '/')}${name}/ で見られます。` : `移したあと、「${e.label}」はサイト内の ${name}/ で見られます。`;
  };
  folder.note.textContent = folderHint();
  const again = h('button', { type: 'button', text: '再チェック' });
  const lookLine = line();
  const look = h('div', { class: 'switch-look' });
  el.append(folder.el, h('p', { class: 'edition-tools' }, again), lookLine, look);

  // What was chosen: per path of the root; paths typed by hand.
  const files = {};
  const extra = [];
  let preview = null;
  let previewedWith = null;
  let asked = 0;
  let timer = null;
  let running = false;
  const body = () => foldersBody({ folder: folder.input.value, files });
  const fresh = () => preview !== null && previewedWith === JSON.stringify(body());

  // The last part: the live one's name tag typed (the site's top changes), then the move.
  const confirm = field(`確認のため、公開中のエディションの表示名「${e.label}」を入力してください`, h('input', { autocomplete: 'off' }));
  const go = h('button', { type: 'button', class: 'primary', text: 'フォルダに移して転送を開始', disabled: true });
  const why = text('p', 'posts-hint', '');
  const done = line();
  el.append(h('div', { class: 'switch-go' },
    text('h4', '', 'フォルダへの移動'),
    text('p', '', 'フォルダに移すと、サイトのトップはすぐにフォルダへの転送に変わります。数分かかることがあります。この操作のあとは、サイトのトップに置く形には戻せません（この操作の直後に「フォルダへの移動を取り消す」で取り消す場合を除きます）。'),
    confirm.el,
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: 'キャンセル', onclick: () => toggle('folders', e) })),
    why, done));

  function gate() {
    let reason = '';
    if (running) reason = '';
    else if (folderProblem(folder.input.value.trim(), taken) !== null) reason = 'フォルダ名を修正すると、事前チェックをします。';
    else if (preview === null) reason = '事前チェックが終わると、フォルダに移せます。';
    else if (!fresh()) reason = '選択が変わったため、事前チェックをやり直しています…';
    else if (!preview.ready) reason = '事前チェックで見つかった問題を解決すると、フォルダに移せます。';
    else if (confirm.input.value.trim() !== e.label) reason = `表示名「${e.label}」を入力すると押せます。`;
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
      status(lookLine, '事前チェックしています…');
      const res = await call('/editions/folders', sent);
      if (n !== asked) return;
      look.classList.remove('loading');
      const p = res.ok === true ? readFoldersLook(res) : null;
      if (p === null) {
        preview = null;
        look.replaceChildren();
        status(lookLine, res.reason === 'no-answer' ? '事前チェックの応答がありませんでした。「再チェック」を押してください。' : relayRefusal(res, '事前チェックができませんでした。'), 'error');
        gate();
        return;
      }
      preview = p;
      previewedWith = JSON.stringify(sent);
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
    parts.push(text('p', '', `「${e.label}」をフォルダ ${name}/${p.folder?.url ? `（${p.folder.url}）` : ''} に移し、サイトのトップ${p.top?.url ? `（${p.top.url}）` : ''}から ${name}/ へ転送します。`));
    if (p.problems.length > 0) {
      parts.push(h('div', { class: 'switch-problems', role: 'alert' }, text('p', '', 'このままではフォルダに移せません。'), h('ul', {}, p.problems.map((x) => text('li', '', problemWords(x, 'folders'))))));
    } else if (p.ready) {
      parts.push(text('p', 'posts-status ok', 'フォルダに移せます。下の「フォルダへの移動」で表示名を入力してください。'));
    }
    if (!p.opened) return parts;
    if (p.notes.length > 0) {
      parts.push(h('section', { class: 'switch-part' }, text('h4', '', '移したあとに必要なこと'), h('ul', { class: 'switch-plain' }, p.notes.map((x) => text('li', '', `${x}。`)))));
    }
    if (p.stubs.count > 0) {
      parts.push(h('section', { class: 'switch-part' },
        text('h4', '', `案内ページ ${p.stubs.count} 件`),
        text('p', 'posts-hint', `サイトのトップにあったページの場所には、${name}/ の同じページへの案内ページを置きます。外部のリンクや検索結果から来た人が、行き止まりにならないようにするためです。これらのアドレスは、以後の切り替えでも ${name}/ のページへ案内します（変わりません）。`),
        p.stubs.sample.length > 0 ? h('details', {}, h('summary', { text: '置く場所の例を表示' }), h('ul', { class: 'switch-plain' }, p.stubs.sample.map((s) => text('li', '', `${s.path} → ${s.to}`)))) : null));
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
    go.textContent = '移しています…';
    status(done, 'フォルダに移しています。サイトが大きいと数分かかることがあります。この画面を閉じても、処理は最後まで続きます。');
    const res = await call('/editions/folders', sent);
    const finish = () => {
      running = false;
      go.textContent = 'フォルダに移して転送を開始';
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
      status(done, 'フォルダに移す準備ができていません。事前チェックで見つかった問題を解決してください。', 'error');
      return;
    }
    if (res.reason === 'folders-failed') {
      open = null;
      await refresh();
      notify(res.recovered === true
        ? `フォルダへの移動に失敗しました。途中までの変更は元に戻したため、「${e.label}」はサイトのトップにあるままです。サーバー管理者に連絡してください。`
        : 'フォルダへの移動に失敗し、元の状態に戻しきれていません。すぐにサーバー管理者に連絡してください。', 'error', [typeof res.message === 'string' ? res.message : '', ...(Array.isArray(res.errors) ? res.errors.filter((x) => typeof x === 'string') : [])].filter(Boolean));
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, 'サーバーから応答がありませんでした。フォルダに移せたかどうかを一覧で確認しています…（数分かかることがあります）');
      const outcome = await settle((list) => foldersOutcome(list, sent.folder), () => status(done, 'フォルダに移しています。終わるまで待っています。この画面を閉じても、処理は最後まで続きます…'));
      if (outcome === 'done') {
        open = null;
        el.remove();
        renderList();
        notify(`${foldersDone({ folder: { name: sent.folder } }, e.label).words}（応答はありませんでしたが、一覧を再読み込みして確認しました）`);
        return;
      }
      finish();
      status(done, outcome === 'not-done' ? 'サーバーから応答がなく、フォルダには移っていませんでした。「再チェック」を押してから、もう一度試してください。' : 'サーバーから応答がなく、フォルダに移せたかどうかを確認できませんでした。しばらくしてから一覧を再読み込みして確認してください。', 'error');
      return;
    }
    finish();
    status(done, res.reason === 'confirm-needed'
      ? `確認のために入力した表示名が違います。公開中のエディションの表示名「${e.label}」をそのまま入力してください（何も変更していません）。`
      : relayRefusal(res, 'フォルダに移せませんでした。もう一度試してください。'), 'error');
  }));

  ask(0);
  return { el, dirty: () => Object.values(files).some((v) => v !== 'none') || confirm.input.value.trim() !== '' };
}

// ------------------------------------------------------------ トップの転送先 (editions.md §14.6, §14.12)

function topPanel() {
  const top = view.top;
  const el = panel('サイトのトップの転送先');
  el.append(text('p', '', 'サイトのトップ（index.html）が転送する先のエディションを選びます。選べるのは、フォルダにあり、公開範囲が非公開でないエディションです（過去のエディションも選べます）。公開を切り替えると、転送先は新しく公開したエディションに変わります。'));
  const name = newId('t');
  const choices = h('fieldset', { class: 'form-field form-choices' }, h('legend', { text: '転送先' }));
  const targets = topTargets(editions);
  // The key of each as the panel shows it (edition-rename.md §8.2).
  const keyOf = (id) => targets.find((t) => t.id === id)?.key ?? null;
  for (const t of targets) {
    choices.append(h('label', {},
      h('input', { type: 'radio', name, value: t.id, checked: t.id === top?.id }),
      ` ${t.label}（${STATE_WORDS[t.state]}・${t.folder}/）${t.id === top?.id ? '（現在）' : ''} `,
      text('span', 'choice-note', t.url ?? `サイト内の ${t.folder}/`)));
  }
  if (targets.length === 0) choices.append(text('p', 'posts-hint', '選べるエディションがありません。'));
  const chosen = () => choices.querySelector('input:checked')?.value ?? null;
  // The same one again puts it back where it is not as it was put (taken away, or stopped).
  const same = (id) => id === top?.id && top.kind === 'redirect' && top.state === 'ok';
  const go = h('button', { type: 'submit', class: 'primary', text: '転送先を変更', disabled: true });
  const why = text('p', 'posts-hint', '');
  const done = line();
  const f = h('form', { class: 'edition-form', novalidate: '' }, choices,
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: 'キャンセル', onclick: () => toggle('top') }), done), why);
  function gate() {
    const id = chosen();
    const reason = id === null ? '転送先を選ぶと押せます。' : same(id) ? '現在の転送先と同じです。別のエディションを選んでください。' : '';
    go.disabled = reason !== '' || switching;
    why.textContent = switching ? '公開の切り替えなどの処理中です。終わるまでお待ちください。' : reason;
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
    go.textContent = '変更しています…';
    status(done, '変更しています…');
    const res = await call('/editions/top', { id }, { key: keyOf(id) });
    go.textContent = '転送先を変更';
    if (res.ok === true) {
      open = null;
      await refresh();
      notify(res.changed === false ? `サイトのトップの転送先は「${label}」のままです（何も変更していません）。` : `サイトのトップの転送先を「${label}」に変更しました。`);
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, 'サーバーから応答がありませんでした。変更できたかどうかを一覧で確認しています…');
      const outcome = await settle(async (list) => topOutcome(list, id), () => status(done, '公開の切り替えなどの処理中です。終わるのを待っています…'));
      if (outcome === 'done') {
        open = null;
        renderTop();
        notify(`サイトのトップの転送先を「${label}」に変更しました（応答はありませんでしたが、一覧を再読み込みして確認しました）。`);
        return;
      }
      gate();
      status(done, outcome === 'not-done' ? 'サーバーから応答がなく、転送先は変更されていませんでした。もう一度押してください。' : 'サーバーから応答がなく、変更できたかどうかを確認できませんでした。しばらくしてから一覧を再読み込みして確認してください。', 'error');
      return;
    }
    gate();
    status(done, res.reason === 'storage'
      ? (res.restored === false ? 'サイトのトップを書き換えられず、元に戻しきれませんでした。すぐにサーバー管理者に連絡してください。' : 'サイトのトップを書き換えられなかったため、元に戻しました（何も変わっていません）。もう一度押すか、サーバー管理者に連絡してください。')
      : relayRefusal(res, '転送先を変更できませんでした。もう一度試してください。'), 'error');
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
      label.append(input, ` ${e.label}（${e.items} 件）`);
      return label;
    }));
  }
  field.hidden = plan.entries.length === 0;
  for (const input of box.querySelectorAll('input')) input.disabled = !look;
  fieldNote(null, $('entry-types-note'), look ? null : '見た目をコピーしない場合、データはコピーできません（データの形はデータの種類で決まるため）。');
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
    box.replaceChildren(text('p', 'plan-line', '今のサイトの表示名とアドレスに使う名前を入力すると、コピーする内容が表示されます。'));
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
      box.replaceChildren(text('p', 'plan-line problem', `コピーする内容を確認できませんでした。${refusal(res).text}`));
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
  button.textContent = '作成しています…';
  status(done, c.way === 'copy' ? '作成しています。ページや画像が多いと、時間がかかることがあります。' : '作成しています…');
  const res = await call('/editions', createBody(c), { key: fromKey(c) });
  const made = () => {
    const openIt = text('a', '', '編集画面を開く');
    openIt.href = `${root}e/${c.id}/editor/posts.html`;
    $('new-label').value = '';
    $('new-id').value = '';
    return openIt;
  };
  if (res.ok === true) {
    button.disabled = false;
    button.textContent = '作成';
    await refresh();
    status(done, `「${c.label.trim()}」を作成しました（準備中）。`, 'ok');
    done.append(' ', made());
    return;
  }
  // The answer may not have reached here while the server went on (editions.md §6): the list again.
  if (res.reason === 'no-answer') {
    status(done, 'サーバーから応答がありませんでした。作成できたかどうかを一覧で確認しています…');
    const outcome = await settle((list) => createOutcome(list, c.id));
    button.disabled = false;
    button.textContent = '作成';
    if (outcome === 'done') {
      status(done, `「${c.label.trim()}」を作成しました（準備中。応答はありませんでしたが、一覧を再読み込みして確認しました）。`, 'ok');
      done.append(' ', made());
    } else {
      status(done, outcome === 'not-done' ? 'サーバーから応答がなく、エディションは作成されていませんでした。もう一度「作成」を押してください。' : 'サーバーから応答がなく、作成できたかどうかを確認できませんでした。しばらくしてから一覧を再読み込みして確認してください。', 'error');
    }
    return;
  }
  button.disabled = false;
  button.textContent = '作成';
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
    const words = res.reason === 'not-found'
      ? 'エディションはまだありません。最初のエディションはサーバー管理者が作成します。'
      : res.reason === 'no-answer' ? 'サーバーに接続できません。しばらくしてから開き直してください。' : 'エディションの一覧を読み込めませんでした。';
    status($('status'), words, res.reason === 'not-found' ? '' : 'error');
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
  if (firstTime() && current === null) status($('status'), 'エディションはまだありません。下で今のサイトと次のエディションに名前を付けて作成します。今のサイトは公開中のエディションになり、URL は変わりません。');
  if (!manage) {
    status($('status'), 'エディションの作成・設定・公開の切り替えは、サイトの管理者だけが行えます。');
    return;
  }
  $('new-section').hidden = false;
  showWay();
}

load();
