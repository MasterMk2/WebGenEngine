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

import { field, fieldNote, h, newId, status, text } from './admin-dom.mjs';
import { STATE_WORDS } from './edition-core.mjs';
import {
  LANG_CHOICES, WHAT, answerOf, archivePathProblem, checkNew, createBody, createOutcome, editionIn, editionPageHref, fileRows, manageRefusal, otherNameKey, pendingWords,
  planLines, postsToChoose, problemWords, readList, readPlan, readPreview, readSettings, readUndoLook, refusal, removeOutcome, rootPathOf, sameSettings,
  serverRoot, settingsBody, settingsProblems, settingsRefusal, stateLine, switchBody, switchDetails, switchOutcome, timeText, undoDetails, undoOutcome,
  leftWords, revokeDone, sweepDone, viewLinkOf, visibilityBadge, visibilityBody, visibilityChoices, visibilityDone, visibilityEffects, visibilityOutcome, visibilityRefusal,
  analyticsFrom, searchValue, verificationFrom,
} from './editions-core.mjs';

const $ = (id) => document.getElementById(id);
const root = serverRoot(location.pathname) ?? '../';
// The edition this page was opened in (/e/<id>/editor/): another one when it is taken off.
let here = editionIn(location.pathname);
const headers = { 'content-type': 'application/json', 'x-wge-request': '1' };

// The server's answer, or a refusal in the same form: "no-answer" when none came (answerOf).
async function call(path, body) {
  let code = 0;
  let data = null;
  try {
    const res = await fetch(`${root}api${path}`, body === undefined ? { cache: 'no-store' } : { method: 'POST', cache: 'no-store', headers, body: JSON.stringify(body) });
    code = res.status;
    data = await res.json().catch(() => null);
  } catch {
    code = 0;
  }
  return answerOf(code, data);
}

const day = (ms) => {
  const d = new Date(ms);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

let editions = [];
let switching = false;
let lastSwitch = null;
// The front's way in to view a private one, or why there is none (§8.6): { viewLink, viewOff }.
let view = { viewLink: null, viewOff: null };
// The front lets this one manage the site (its GET of an edition's settings answered): only then are
// the managing buttons and the form shown (a front passes the list to those who edit, too).
let manage = false;
// A write of a panel is being sent (or its outcome read again): the other buttons wait, and no panel
// is opened or closed meanwhile (its answer would close the one open then).
let sending = false;
const labelOf = (id) => editions.find((e) => e.id === id)?.label ?? id;
const liveOne = () => editions.find((e) => e.state === 'live') ?? null;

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
  for (const e of editions) {
    const li = document.createElement('li');
    li.className = `edition edition-${e.state}`;
    li.dataset.edition = e.id;
    const head = document.createElement('div');
    head.className = 'edition-head';
    head.append(text('h2', 'edition-name', e.label), h('span', { class: 'edition-status' }, text('span', 'edition-state', stateLine(e)),
      h('span', { class: `edition-visibility v-${e.visibility}${e.state === 'live' && e.visibility === 'private' ? ' v-stopped' : ''}`, text: visibilityBadge(e), title: '見せ方' })));
    li.append(head);
    const about = [
      e.id,
      e.createdAt === null ? '' : `作った日 ${day(e.createdAt)}`,
      e.switchedAt === null ? '' : `入れ替えた日 ${day(e.switchedAt)}`,
      e.id === here ? '今開いているもの' : '',
    ].filter(Boolean).join('・');
    li.append(text('p', 'edition-id', about));
    const actions = document.createElement('p');
    actions.className = 'edition-actions';
    const editor = text('a', '', e.state === 'past' ? '編集の画面で見る' : '編集の画面を開く');
    editor.href = `${root}e/${e.id}/editor/posts.html`;
    actions.append(editor);
    // Its theme and data types (theme.html, types.html; §8.5: beside this page, the edition named after
    // #, since one whose files are wrong cannot serve its own editor) and the fonts, chosen on the design
    // screen (design.md), each on a page of its own; a past one is kept as it was.
    if (manage && e.state !== 'past') {
      for (const [page, words] of [['theme', 'テーマ'], ['design', '書体'], ['types', 'データの型']]) {
        const link = text('a', '', words);
        link.href = page === 'design' ? `${root}e/${e.id}/editor/design.html` : editionPageHref(page, e.id);
        actions.append(link);
      }
    }
    const shown = viewLinkOf(view, e);
    if (shown?.href) {
      // The front's way in: it lets the member in with a ticket. A new tab (never framed, server.md §6.5).
      actions.append(h('a', { href: shown.href, target: '_blank', rel: 'noopener', class: 'edition-view', text: '委員に見せる' }));
    } else if (e.url !== null) {
      const site = text('a', '', e.state === 'preparing' ? '下見の場所を見る' : 'サイトを見る');
      site.href = e.url;
      site.target = '_blank';
      site.rel = 'noopener';
      actions.append(site);
    } else if (e.state === 'preparing' && e.visibility !== 'private') {
      actions.append(text('span', 'edition-no-url', '下見の場所のアドレスは、運営者が設定すると出ます'));
    }
    li.append(actions);
    if (shown?.reason) li.append(text('p', 'edition-note', shown.reason));
    // What is left where a private one was served (said to those who manage the site).
    if (manage) for (const l of leftWords(e)) li.append(text('p', `edition-note ${l.kind}`, l.text));
    if (manage) li.append(tools(e));
    // The panel open under this row stays (what was typed and chosen in it is kept).
    if (open !== null && open.id === e.id && open.kind !== 'undo') li.append(open.el);
    list.append(li);
  }
  // A panel whose edition is gone, or may no longer do it, is closed.
  if (open !== null && open.kind !== 'undo' && !open.el.isConnected) open = null;
  // The editions to copy from, the live one first (and chosen).
  const from = $('from');
  const was = from.value;
  from.replaceChildren(...editions.map((e) => {
    const option = text('option', '', `${e.label}（${STATE_WORDS[e.state]}）`);
    option.value = e.id;
    return option;
  }));
  from.value = editions.some((e) => e.id === was) ? was : (liveOne()?.id ?? editions[0]?.id ?? '');
}

const KINDS = { settings: '設定', visibility: '見せ方', switch: '入れ替える', remove: '外す' };
const KIND_WORDS = { settings: '設定', visibility: '見せ方', switch: '入れ替え（公開中にする）', remove: '外す' };

// The buttons of a row: its settings (every one), and for one being prepared, the switch and taking it
// off (apart, at the end: it takes the edition away).
function tools(e) {
  const p = h('p', { class: 'edition-tools' });
  const kinds = e.state === 'preparing' && liveOne() !== null ? ['settings', 'visibility', 'switch', 'remove'] : ['settings', 'visibility'];
  for (const kind of kinds) {
    const isOpen = open !== null && open.kind === kind && open.id === e.id;
    p.append(h('button', {
      type: 'button',
      class: kind === 'remove' ? 'danger edition-remove' : null,
      'aria-expanded': String(isOpen),
      'aria-label': `「${e.label}」の${KIND_WORDS[kind]}`,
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
  if (open !== null && open.dirty() && !window.confirm('直した内容がまだ保存されていません。捨てて閉じますか？')) return;
  const was = open;
  open = null;
  was?.el.remove();
  if (!same) {
    clearNotice();
    const make = { settings: settingsPanel, visibility: visibilityPanel, switch: switchPanel, remove: removePanel, undo: undoPanel }[kind];
    open = { kind, id: e?.id ?? null, ...make(e) };
  }
  renderList();
  renderLastSwitch();
  // A panel may name what takes the focus (見せ方: the way it is shown now, so the arrows move from it).
  (open?.first ?? open?.el.querySelector('input:not([disabled]), select:not([disabled]), button:not([disabled])'))?.focus();
}

function closePanel() {
  open?.el.remove();
  open = null;
  renderList();
  renderLastSwitch();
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
  const at = l.at === null ? '' : `${timeText(l.at)} に`;
  $('last-switch-line').textContent = `${at}「${labelOf(l.from)}」から「${labelOf(l.to)}」へ入れ替えました。「${labelOf(l.from)}」は過去のサイトとして、サイトの中の ${l.archivePath}/ にあります。`;
  const button = $('undo-open');
  button.setAttribute('aria-expanded', String(open?.kind === 'undo'));
  button.disabled = switching || sending;
  $('undo-panel').replaceChildren(...(open?.kind === 'undo' ? [open.el] : []));
}

let switchingTimer = null;
// While a switch (or another write holding the server's lock) runs, the changing buttons wait, and the
// list is read again now and then until it ends.
function renderSwitching() {
  $('switching').hidden = !switching;
  // Making one waits too (the server would refuse it: edition-switching).
  if ($('create').textContent === '作る') $('create').disabled = switching;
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
  view = { viewLink: list.viewLink ?? null, viewOff: list.viewOff ?? null };
  // The edition this page was opened in was taken off: the page is the live one's from now on, so going
  // back (and reloading) leads somewhere that is there.
  if (here !== null && !editions.some((e) => e.id === here) && liveOne() !== null) {
    here = liveOne().id;
    history.replaceState(null, '', `${root}e/${here}/editor/editions.html`);
  }
  keepFocus(() => {
    renderList();
    renderLastSwitch();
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
  ['name', 'サイトの名前', 'ページの題名やヘッダーに出る名前です。'],
  ['langs', '言語', '2 つの言語のときは、主な言語を先にします。'],
  ['nameEn', '英語の名前', '英語のページに出す名前です。空なら上の名前を使います。'],
  ['nameJa', '日本語の名前', '日本語のページに出す名前です。空なら上の名前を使います。'],
  ['blogTitle', 'ブログの名前', '空なら、ブログはありません。'],
  ['icon', 'アイコン', 'サイトの根からの道（例: /img/icon.png）か、https:// で始まるアドレスです。'],
  ['image', '共有の画像', 'SNS などで共有されたときに出る画像です。書き方はアイコンと同じです。'],
  ['pageType', 'ページの種類', 'SNS などに伝える種類です。ふつうは「サイト」のままにします。'],
  // Search Console and Google Analytics (analytics.md): pasted as Google gives them; written only while the edition is shown to everyone.
  ['verification', 'Search Console の所有権の確認', 'Search Console の確認方法「HTML タグ」で出るタグを、そのまま貼り付けます（中の文字列だけを取り出します）。見せ方が「公開」のあいだ、トップページに書きます。'],
  ['analytics', 'Google アナリティクスの測定 ID', '「G-」で始まる測定 ID か、「Google タグ」のコードを貼り付けます。見せ方が「公開」のあいだ、すべてのページに書きます。公開したページを開くと、閲覧者の端末が Google につながり、閲覧の記録が Google に送られます。プライバシーポリシーなどで、サイトを見る人に知らせることを勧めます。'],
];

function settingsPanel(e) {
  const el = panel(`「${e.label}」の設定`);
  const body = h('div', { class: 'edition-panel-body' }, text('p', 'posts-status', '設定を読み込んでいます…'));
  el.append(body);
  let loaded = null;
  let inputs = null;
  // Search Console's token and Google Analytics' ID as they are sent (taken out of a paste, in capitals).
  const draft = () => Object.fromEntries(Object.entries(inputs ?? {}).map(([k, f]) => [k, k === 'verification' || k === 'analytics' ? searchValue(k, f.input.value) : f.input.value]));
  const dirty = () => loaded !== null && inputs !== null && !sameSettings(loaded.settings, draft());

  async function read() {
    body.replaceChildren(text('p', 'posts-status', '設定を読み込んでいます…'));
    const res = await call(`/editions/${e.id}/settings`);
    loaded = readSettings(res);
    if (loaded === null) {
      inputs = null;
      body.replaceChildren(text('p', 'posts-status error', manageRefusal(res, '設定を読み込めませんでした。')), h('p', { class: 'edition-tools' }, h('button', { type: 'button', text: 'もう一度読み込む', onclick: read })));
      return;
    }
    form();
  }

  function form() {
    const readOnly = loaded.fromEnvironment || e.state === 'past';
    const before = loaded.problem === null ? loaded.settings : null;
    const notes = [];
    if (loaded.fromEnvironment) notes.push(text('p', 'edition-note', 'この年のサイトの設定は、サーバーの設定で決まっています。画面からは変えられません（変えるときは運営者に頼みます）。'));
    else if (e.state === 'past') notes.push(text('p', 'edition-note', '過去のサイトは直せません。'));
    if (loaded.problem !== null) notes.push(text('p', 'edition-note problem', `このサイトの設定のファイルに誤りがあり、今はこのサイトを開けません（${loaded.problem}）。直して保存すると置き換えます。`));
    inputs = {};
    const fields = [];
    for (const [key, label, hint] of SETTING_FIELDS) {
      let input;
      if (key === 'langs' || key === 'pageType') {
        const choices = key === 'langs' ? LANG_CHOICES : [['', 'サイト（website）'], ['article', '記事（article）']];
        const value = loaded.settings[key];
        input = h('select', {}, choices.map(([v, w]) => h('option', { value: v, text: w })), choices.some(([v]) => v === value) ? null : h('option', { value, text: value }));
        input.value = value;
      } else {
        input = h('input', { value: loaded.settings[key], autocomplete: 'off', spellcheck: ['icon', 'image', 'verification', 'analytics'].includes(key) ? 'false' : null, inputmode: key === 'icon' || key === 'image' ? 'url' : null, lang: key === 'nameEn' ? 'en' : null });
      }
      // A tag pasted whole: its value taken out at once (R2), before the form checks it; left, the
      // field shows what is sent (a small g typed, in capitals).
      if (key === 'verification' || key === 'analytics') {
        const at = input;
        at.addEventListener('input', () => {
          const got = key === 'verification' ? verificationFrom(at.value) : analyticsFrom(at.value);
          if (got.picked) at.value = got.value;
        });
        at.addEventListener('change', () => {
          at.value = searchValue(key, at.value);
        });
      }
      inputs[key] = field(label, input, hint);
      fields.push(inputs[key].el);
    }
    const fieldset = h('fieldset', { class: 'edition-fields', disabled: readOnly }, h('legend', { class: 'sr-only', text: 'サイトの設定' }), fields);
    // What a site without a name does not use (a blog alone): not offered.
    const shown = () => {
      const langs = inputs.langs.input.value;
      const named = !(before !== null && before.name === '');
      for (const k of ['langs', 'icon', 'image', 'pageType']) inputs[k].el.hidden = !named;
      inputs.nameEn.el.hidden = !named || otherNameKey(langs) !== 'nameEn';
      inputs.nameJa.el.hidden = !named || otherNameKey(langs) !== 'nameJa';
    };
    const done = line();
    const save = h('button', { type: 'submit', class: 'primary', text: '保存する' });
    const back = h('button', { type: 'button', text: '直す前に戻す', hidden: true });
    const close = h('button', { type: 'button', class: 'panel-cancel', text: '閉じる', onclick: () => toggle('settings', e) });
    const live = e.state === 'live' && !readOnly ? text('p', 'edition-note', '公開中のサイトです。保存すると、公開中のすべてのページをすぐに書き直します。') : null;
    let tried = false;
    const check = () => {
      const problems = settingsProblems(draft(), before);
      for (const [k, f] of Object.entries(inputs)) fieldNote(f.input, f.note, tried ? problems[k] ?? null : null);
      // A blog given to a site: the server allows it only while none of its pages would become a post.
      if (before !== null && before.blogTitle === '' && inputs.blogTitle.input.value.trim() !== '' && problems.blogTitle === undefined) {
        inputs.blogTitle.note.textContent = 'ブログを付けられるのは、アドレスの無いページ（付けると記事になるもの）が無いときだけです。あれば、保存のときに断られます。';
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
        status(done, '直すところがあります。各欄の下を見てください。', 'error');
        return;
      }
      if (!dirty()) {
        status(done, '変えたところはありません。');
        return;
      }
      const sent = draft();
      save.disabled = true;
      save.textContent = '保存しています…';
      status(done, live === null ? '保存しています…' : '保存して、公開中のページを書き直しています…');
      const res = await call(`/editions/${e.id}/settings`, settingsBody(sent, loaded.hash));
      save.disabled = false;
      save.textContent = '保存する';
      if (res.ok === true) {
        open = null;
        el.remove();
        renderList();
        const rewrote = Number.isInteger(res.rewrote) && res.rewrote > 0 ? `公開したページ ${res.rewrote} 件を書き直しました。` : '';
        if (typeof res.unserved === 'string') notify(`「${e.label}」の設定を保存しましたが、このサイトのほかのファイルに誤りがあり、今は開けません（${res.unserved}）。運営者に知らせてください。`, 'warn');
        else notify(`「${e.label}」の設定を保存しました。${rewrote}`);
        return;
      }
      if (res.reason === 'no-answer') {
        status(done, '答えが届きませんでした。保存できたかどうかを確かめています…');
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
          notify(`「${e.label}」の設定を保存しました（答えは届きませんでしたが、読み直して確かめました）。`);
        } else {
          status(done, outcome === 'not-done' ? '答えが届かず、設定は保存されていませんでした。もう一度「保存する」を押してください。' : '答えが届かず、保存できたかどうかを確かめられませんでした。しばらくしてから「設定」を開き直して確かめてください。', 'error');
        }
        return;
      }
      const why = settingsRefusal(res);
      if (why.field !== null && inputs[why.field]) {
        inputs[why.field].el.hidden = false;
        fieldNote(inputs[why.field].input, inputs[why.field].note, why.text);
        inputs[why.field].input.focus();
        status(done, '保存できませんでした。欄の下を見てください。', 'error');
        return;
      }
      status(done, why.text, 'error');
      // Another changed them first: read again (what was typed here is let go).
      if (res.reason === 'settings-changed') done.append(' ', h('button', { type: 'button', text: '読み直す', onclick: read }));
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
  const el = panel(`「${e.label}」を外す`);
  const typed = field(`確かめのため、アドレスに使う名前「${e.id}」を打ってください`, h('input', { autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false' }));
  const go = h('button', { type: 'submit', class: 'danger', text: '外す', disabled: true });
  const done = line();
  const f = h('form', { class: 'edition-form', novalidate: '' },
    text('p', '', '外すと一覧から消えます。このサイトのページ・画像・設定は、消さずにサーバーの退避場所へ移します。画面からは戻せません（戻すときは運営者に頼みます）。'),
    typed.el,
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: 'やめる', onclick: () => toggle('remove', e) }), done));
  typed.input.addEventListener('input', () => {
    go.disabled = typed.input.value.trim() !== e.id;
  });
  const gone = (to) => {
    notify(`「${e.label}」を外しました。データは消さずに退避しています${to ? `（退避先: サーバーのデータのフォルダの ${to}）` : ''}。戻すときは運営者に頼んでください。`);
  };
  f.addEventListener('submit', sends(async (event) => {
    event.preventDefault();
    if (typed.input.value.trim() !== e.id) return;
    go.disabled = true;
    go.textContent = '外しています…';
    status(done, '外しています…');
    const res = await call(`/editions/${e.id}/remove`, { confirm: e.id });
    go.textContent = '外す';
    if (res.ok === true) {
      open = null;
      await refresh();
      gone(typeof res.removedTo === 'string' ? res.removedTo : null);
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, '答えが届きませんでした。外せたかどうかを一覧で確かめています…');
      const outcome = await settle(async (list) => removeOutcome(list, e.id));
      if (outcome === 'done') {
        open = null;
        renderList();
        gone(null);
        return;
      }
      go.disabled = false;
      status(done, outcome === 'not-done' ? '答えが届かず、外れていませんでした。もう一度「外す」を押してください。' : '答えが届かず、外せたかどうかを確かめられませんでした。しばらくしてから一覧を読み直して確かめてください。', 'error');
      return;
    }
    go.disabled = false;
    status(done, manageRefusal(res, '外せませんでした。もう一度試してください。'), 'error');
  }));
  el.append(f);
  return { el, dirty: () => false };
}

// ------------------------------------------------------------ 見せ方 (editions.md §5.1, §5.2, §8.6)

function visibilityPanel(e) {
  const stopping = (to) => e.state === 'live' && to === 'private' && e.visibility !== 'private';
  const el = panel(`「${e.label}」の見せ方`);
  el.append(text('p', '', `今の見せ方は「${visibilityBadge(e)}」です。`));
  const name = newId('v');
  const choices = h('fieldset', { class: 'form-field form-choices' }, h('legend', { text: '見せ方を選ぶ' }));
  for (const c of visibilityChoices(e)) {
    choices.append(h('label', {},
      h('input', { type: 'radio', name, value: c.value, checked: c.value === e.visibility }),
      ` ${c.label}${c.value === e.visibility || c.own ? `（${[c.value === e.visibility && '今', c.own && 'この状態のふつう'].filter(Boolean).join('・')}）` : ''} `,
      text('span', 'choice-note', c.note)));
  }
  const chosen = () => choices.querySelector('input:checked')?.value ?? e.visibility;
  const effects = h('div', { class: 'edition-plan', 'aria-live': 'polite' });
  const typed = field(`確かめのため、公開中のサイトの名札「${e.label}」をそのまま打ってください`, h('input', { autocomplete: 'off', spellcheck: 'false' }));
  typed.el.hidden = true;
  const go = h('button', { type: 'submit', class: 'primary', text: '見せ方を変える', disabled: true });
  const why = text('p', 'posts-hint', '');
  const done = line();
  const f = h('form', { class: 'edition-form', novalidate: '' }, choices, effects, typed.el,
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: 'やめる', onclick: () => toggle('visibility', e) }), done), why);

  // What changing it does, said before it is sent; the button says what it does, and why it waits.
  function gate() {
    const to = chosen();
    const lines = visibilityEffects(e, to, view);
    effects.replaceChildren(...(lines.length === 0 ? [] : [text('p', '', '変えると、こうなります。'), h('ul', {}, lines.map((x) => text('li', '', x)))]));
    typed.el.hidden = !stopping(to);
    go.className = stopping(to) ? 'danger' : 'primary';
    go.textContent = stopping(to) ? '公開を停止する' : e.state === 'live' && e.visibility === 'private' && to !== 'private' ? '公開を再開する' : '見せ方を変える';
    const reason = to === e.visibility ? '今の見せ方と同じです。ほかの見せ方を選んでください。'
      : stopping(to) && typed.input.value.trim() !== e.label ? '名札を打つと押せます。' : '';
    // While one is sent the button is held by the send itself (sends() refuses a second one): after a
    // refusal it is ready again at once.
    go.disabled = reason !== '' || switching;
    why.textContent = switching ? '入れ替えなどが動いています。終わるまで待ってください。' : reason;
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
    go.textContent = '変えています…';
    status(done, 'ページを書き直しています。ページが多いと少し時間がかかります…');
    const res = await call(`/editions/${e.id}/visibility`, visibilityBody(to, stopping(to) ? typed.input.value.trim() : ''));
    go.textContent = was;
    if (res.ok === true) {
      const said = visibilityDone(res, e, to);
      open = null;
      await refresh();
      notify(said.words, 'ok', said.details);
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, '答えが届きませんでした。変わったかどうかを一覧で確かめています…');
      const outcome = await settle(async (list) => visibilityOutcome(list, e.id, to), () => status(done, '入れ替えなどが動いています。終わるのを待っています…'));
      if (outcome === 'done') {
        open = null;
        renderList();
        notify(visibilityDone({ changed: true }, e, to).words);
        return;
      }
      gate();
      status(done, outcome === 'not-done' ? '答えが届かず、見せ方は変わっていませんでした。もう一度押してください。' : '答えが届かず、変わったかどうかを確かめられませんでした。しばらくしてから一覧を読み直して確かめてください。', 'error');
      return;
    }
    gate();
    status(done, visibilityRefusal(res, e), 'error');
  }));
  el.append(f);

  // While it is private: what WGE left where it was served, and the cookies given before (§5.1).
  if (e.visibility === 'private') {
    const said = line();
    const ask = (body, okWords) => sends(async () => {
      status(said, '送っています…');
      const res = await call(`/editions/${e.id}/visibility`, { visibility: 'private', ...body });
      if (res.ok === true) {
        const out = okWords(res);
        open = null;
        await refresh();
        notify(out.words, 'ok', out.details);
        return;
      }
      status(said, res.reason === 'no-answer'
        ? '答えが届きませんでした。もう一度押してください（何度押しても、消すのはこの編集サーバーが残したものだけで、締め出しも同じ形になります）。'
        : manageRefusal(res, 'うまくいきませんでした。もう一度試してください。'), 'error');
    });
    el.append(h('section', { class: 'edition-private-tools' },
      text('h4', '', '非公開のあいだ'),
      h('div', { class: 'tool-row' },
        h('button', { type: 'button', 'data-kind': 'sweep', text: '片付ける', disabled: sending || switching, onclick: ask({ sweep: true }, (res) => sweepDone(res, e)) }),
        text('p', 'posts-hint', `${e.state === 'live' ? 'サイトの根' : '前に配っていた場所'}に、この編集サーバーが残したファイルを消します。消すのは、非公開にしたときにこの編集サーバーが書いていたのと同じ中身のファイルだけです。手で置かれたファイルや、書き換えられたファイルは消しません（あれば名前を知らせます）。`)),
      h('div', { class: 'tool-row' },
        h('button', { type: 'button', 'data-kind': 'revoke', text: '見られる人を締め出す', disabled: sending || switching, onclick: ask({ revoke: true }, (res) => ({ words: revokeDone(res, e), details: [] })) }),
        text('p', 'posts-hint', 'これまでに「委員に見せる」で開いた人を、見られなくします（ブラウザに残った鍵を切ります）。見るには、前段から開き直します。')),
      said));
  }
  return { el, dirty: () => chosen() !== e.visibility || typed.input.value.trim() !== '', first: choices.querySelector('input:checked') };
}

// ------------------------------------------------------------ 入れ替え (editions.md §9)

function switchPanel(e) {
  const live = liveOne();
  const el = panel(`「${e.label}」を公開中にする（入れ替え）`);
  el.append(text('p', '', `今の公開中「${live.label}」は過去のサイトになり、サイトの中のフォルダに残ります。まず下見で、何が起きるかと選ぶことを確かめます（下見では何も変わりません）。`));
  const taken = editions.filter((x) => x.state === 'past' && x.archivePath).map((x) => x.archivePath.split('/')[0]);
  const archive = field('今のサイトを残すフォルダの名前', h('input', { value: live.id, autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false' }));
  const archiveHint = () => {
    const path = archive.input.value.trim();
    return live.url ? `入れ替えたあと、今のサイトは ${live.url.replace(/\/?$/, '/')}${path}/ で見られます。` : `入れ替えたあと、今のサイトはサイトの中の ${path}/ で見られます。`;
  };
  archive.note.textContent = archiveHint();
  const again = h('button', { type: 'button', text: '下見し直す' });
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
  const body = () => switchBody({ archivePath: archive.input.value, files, posts });
  const fresh = () => preview !== null && previewedWith === JSON.stringify(body());

  // The last part: the new live one's name tag typed, then the switch.
  const confirm = field(`確かめのため、公開する年のサイトの名札「${e.label}」を打ってください`, h('input', { autocomplete: 'off' }));
  const go = h('button', { type: 'button', class: 'primary', text: '入れ替える', disabled: true });
  const why = text('p', 'posts-hint', '');
  const done = line();
  el.append(h('div', { class: 'switch-go' },
    text('h4', '', '入れ替える'),
    text('p', '', `入れ替えると、公開中のサイトがすぐに「${e.label}」になります。数分かかることがあります。あとから「この入れ替えを取り消す」で戻せます。`),
    confirm.el,
    h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: 'やめる', onclick: () => toggle('switch', e) })),
    why, done));

  // Whether the switch may be pressed, and why not.
  function gate() {
    let reason = '';
    if (running) reason = '';
    else if (archivePathProblem(archive.input.value.trim(), taken) !== null) reason = 'フォルダの名前を直すと、下見をします。';
    else if (preview === null) reason = '下見が済むと、入れ替えられます。';
    else if (!fresh()) reason = '選び直したので、下見を読み直しています…';
    else if (!preview.ready) reason = '下見の問題を直すと、入れ替えられます。';
    else if (confirm.input.value.trim() !== e.label) reason = `名札「${e.label}」を打つと押せます。`;
    go.disabled = running || reason !== '';
    why.textContent = reason;
  }
  confirm.input.addEventListener('input', gate);

  // The look, asked again a moment after the choices change (the last one asked wins).
  function ask(wait = 300) {
    clearTimeout(timer);
    gate();
    const problem = archivePathProblem(archive.input.value.trim(), taken);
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
      status(lookLine, '下見しています…');
      const res = await call(`/editions/${e.id}/switch/preview`, sent);
      if (n !== asked) return;
      look.classList.remove('loading');
      const p = readPreview(res);
      if (p === null) {
        preview = null;
        look.replaceChildren();
        status(lookLine, res.reason === 'no-answer' ? '下見の答えが届きませんでした。「下見し直す」を押してください。' : manageRefusal(res, '下見ができませんでした。'), 'error');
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

  // The look drawn again keeps the focus where it was (a choice just made).
  function drawLook() {
    const active = document.activeElement;
    const key = active?.closest?.('.switch-look') ? `${active.name}|${active.value}|${active.dataset.key ?? ''}` : null;
    look.replaceChildren(...lookParts());
    if (key !== null) {
      for (const input of look.querySelectorAll('input, button')) {
        if (`${input.name}|${input.value}|${input.dataset.key ?? ''}` === key) {
          input.focus();
          break;
        }
      }
    }
  }

  function lookParts() {
    const p = preview;
    const parts = [];
    const from = p.from?.label ?? live.label;
    parts.push(text('p', '', `「${p.to?.label ?? e.label}」を公開中にし、「${from}」を過去のフォルダ ${p.archive?.path ?? archive.input.value.trim()}/${p.archive?.url ? `（${p.archive.url}）` : ''} に残します。`));
    // How the two are shown after it (§9.3), when either is not as its state's own.
    if (p.visibilityNotes.length > 0) parts.push(h('div', { class: 'switch-part visibility-notes' }, text('h4', '', '見せ方'), h('ul', {}, p.visibilityNotes.map((x) => text('li', '', x)))));
    if (p.problems.length > 0) {
      parts.push(h('div', { class: 'switch-problems', role: 'alert' }, text('p', '', 'このままでは入れ替えられません。'), h('ul', {}, p.problems.map((x) => text('li', '', problemWords(x))))));
    } else if (p.ready) {
      parts.push(text('p', 'posts-status ok', '入れ替えられます。下の「入れ替える」で名札を打ってください。'));
    }
    if (!p.opened) return parts;

    // The files and folders the server did not write.
    const rows = fileRows(p);
    const typedRows = extra.filter((x) => !rows.some((r) => r.path === x));
    const fileList = h('ul', { class: 'switch-list' });
    for (const r of rows) fileList.append(fileRow(r, false));
    for (const x of typedRows) fileList.append(fileRow({ path: x, kind: null, exists: true, referenced: null, pages: [], inside: [] }, true));
    const fileSection = h('section', { class: 'switch-part' },
      text('h4', '', 'この編集サーバーが書いていないファイルとフォルダ'),
      text('p', 'posts-hint', 'サイトの根にある、エディタで作っていないもの（運営者が置いた画像・地図・手で置いたページなど）と、今のサイトのページが指しているものです。ページが指しているものは、過去のフォルダへ写さないと、過去のサイトのページから届かなくなります。「根から外す」は、写したうえでサイトの根から消します（取り消すと戻ります）。'),
      rows.length === 0 && typedRows.length === 0 ? text('p', 'posts-hint', 'ありません。') : fileList);
    if (p.rootOtherTruncated) {
      const typed = field('ほかに写す・外すもの（サイトの根からの道）', h('input', { autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', 'data-key': 'typed-path' }), '根のファイルとフォルダが多いため、最初の一部だけを並べています。ほかは道を打って足します（例: check.html、img/map.png）。');
      const add = h('button', { type: 'button', text: '足す', 'data-key': 'typed-add' });
      add.addEventListener('click', () => {
        const path = rootPathOf(typed.input.value);
        if (path === null) {
          fieldNote(typed.input, typed.note, 'サイトの根からの道を、英数字と . _ - / で書いてください（例: check.html）。');
          return;
        }
        if (!extra.includes(path) && !rows.some((r) => r.path === path)) extra.push(path);
        if (!files[path] || files[path] === 'none') files[path] = 'copy';
        ask(0);
      });
      fileSection.append(h('div', { class: 'switch-add' }, typed.el, add));
    }
    parts.push(fileSection);

    // The posts: the live one's go with it; the prepared one's are chosen one by one.
    const choose = postsToChoose(p);
    const deleted = p.prepared.filter((x) => x.deleted);
    const left = choose.filter((x) => posts[x.id] !== 'keep' && posts[x.id] !== 'drop').length;
    const postSection = h('section', { class: 'switch-part' },
      text('h4', '', 'ブログの記事'),
      text('p', 'posts-hint', `今のサイトの記事 ${p.move.length} 件は、そのまま新しい公開中のサイトへ移ります（記事のアドレスは変わりません）。`));
    if (choose.length > 0) {
      postSection.append(text('p', '', `「${e.label}」で書いた記事です。見た目を試しただけの記事が黙って公開されないよう、1 件ずつ「残す」（公開中のブログに入る）か「消す」かを選んでください。${left > 0 ? `あと ${left} 件です。` : ''}`));
      postSection.append(h('ul', { class: 'switch-list' }, choose.map((post) => h('li', { class: 'switch-item' },
        h('span', { class: 'switch-path' }, post.title, text('span', 'switch-note', post.published ? '（下見の場所に公開中）' : '（下書き）')),
        h('span', { class: 'switch-choices', role: 'radiogroup', 'aria-label': `記事「${post.title}」をどうするか` },
          [['keep', '残す'], ['drop', '消す（削除したものの一覧へ）']].map(([v, w]) => h('label', {},
            h('input', { type: 'radio', name: `post-${e.id}-${post.id}`, value: v, checked: posts[post.id] === v, onchange: () => { posts[post.id] = v; ask(); } }), ` ${w}`)))))));
    }
    if (deleted.length > 0) postSection.append(text('p', 'posts-hint', `「${e.label}」で削除した記事 ${deleted.length} 件は、消すものとして扱います。`));
    parts.push(postSection);

    const waits = [[p.from?.label ?? live.label, pendingWords(p.pending.from)], [p.to?.label ?? e.label, pendingWords(p.pending.to)]].filter(([, w]) => w !== '');
    if (waits.length > 0) {
      parts.push(h('section', { class: 'switch-part' },
        text('h4', '', '残っているもの（残っていても入れ替えられます）'),
        h('ul', { class: 'switch-plain' }, waits.map(([label, words]) => text('li', '', `「${label}」: ${words}`)))));
    }
    if (p.stubs.count > 0) {
      parts.push(h('section', { class: 'switch-part' },
        text('h4', '', `案内ページ ${p.stubs.count} 件`),
        text('p', 'posts-hint', '新しいサイトに無くなるページの場所には、過去のフォルダの同じページへ案内する小さなページを置きます。外から来た人や検索の結果が、行き止まりにならないためです。'),
        p.stubs.sample.length > 0 ? h('details', {}, h('summary', { text: '置く場所の例を見る' }), h('ul', { class: 'switch-plain' }, p.stubs.sample.map((s) => text('li', '', s)))) : null));
    }
    return parts;
  }

  function fileRow(r, typed) {
    const notes = [];
    if (r.kind === 'dir') notes.push('（フォルダ）');
    if (!r.exists) notes.push('（サイトに無いファイル）');
    if (r.referenced === false) notes.push('どのページも指していません');
    if (r.pages.length > 0) notes.push(`指しているページ: ${r.pages.join('、')}`);
    if (r.inside.length > 0) notes.push(`この中でページが指しているもの: ${r.inside.map((x) => x.path).join('、')}`);
    const li = h('li', { class: 'switch-item', 'data-path': r.path }, h('span', { class: 'switch-path' }, r.path, notes.map((n) => text('span', 'switch-note', n))));
    if (!r.exists) {
      li.append(text('span', 'switch-note', 'サイトに無いため、写せません。'));
      return li;
    }
    const choices = typed ? [['copy', '過去のフォルダへ写す'], ['retire', '根から外す（写してから消す）']] : [['none', '写さない'], ['copy', '過去のフォルダへ写す'], ['retire', '根から外す（写してから消す）']];
    const group = h('span', { class: 'switch-choices', role: 'radiogroup', 'aria-label': `${r.path} をどうするか` },
      choices.map(([v, w]) => h('label', {}, h('input', { type: 'radio', name: `file-${e.id}-${r.path}`, value: v, checked: (files[r.path] ?? 'none') === v, onchange: () => { files[r.path] = v; ask(); } }), ` ${w}`)));
    if (typed) {
      group.append(h('button', { type: 'button', text: '並びから除く', 'data-key': `drop-${r.path}`, onclick: () => {
        extra.splice(extra.indexOf(r.path), 1);
        delete files[r.path];
        ask(0);
      } }));
    }
    li.append(group);
    return li;
  }

  go.addEventListener('click', sends(async () => {
    if (go.disabled || !fresh()) return;
    const sent = JSON.parse(previewedWith);
    const before = lastSwitch;
    const fromLabel = preview.from?.label ?? live.label;
    const kept = preview.archive;
    running = true;
    gate();
    go.textContent = '入れ替えています…';
    status(done, '入れ替えています。サイトが大きいと数分かかることがあります。この画面を閉じても、サーバーでは最後まで続きます。');
    const said = (a) => `入れ替えました。「${e.label}」が公開中になり、「${fromLabel}」は過去のサイトとしてフォルダ ${a?.path ?? sent.archivePath}/${a?.url ? `（${a.url}）` : ''} に残りました。`;
    const res = await call(`/editions/${e.id}/switch`, sent);
    const finish = () => {
      running = false;
      go.textContent = '入れ替える';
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
      status(done, '入れ替えの準備が整っていません。下見の問題を直してください。', 'error');
      return;
    }
    if (res.reason === 'switch-failed') {
      open = null;
      await refresh();
      notify(res.recovered === true
        ? `入れ替えに失敗しました。途中まで変えたものは元に戻し、公開中は「${fromLabel}」のままです。運営者に知らせてください。`
        : '入れ替えに失敗し、元の形に戻しきれていません。すぐに運営者に知らせてください。', 'error', [typeof res.message === 'string' ? res.message : '', ...(Array.isArray(res.errors) ? res.errors.filter((x) => typeof x === 'string') : [])].filter(Boolean));
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, '答えが届きませんでした。入れ替えが終わったかを一覧で確かめています…（数分かかることがあります）');
      const outcome = await settle((list) => switchOutcome(before, list, e.id), () => status(done, '入れ替えの最中です。終わるまで待っています。この画面を閉じても、サーバーでは最後まで続きます…'));
      if (outcome === 'done') {
        open = null;
        el.remove();
        renderList();
        notify(`${said(kept)}（答えは届きませんでしたが、一覧を読み直して確かめました）`);
        return;
      }
      finish();
      status(done, outcome === 'not-done' ? '答えが届かず、入れ替えは行われていませんでした。下見し直してから、もう一度試してください。' : '答えが届かず、入れ替えが終わったかを確かめられませんでした。しばらくしてから一覧を読み直して確かめてください。', 'error');
      return;
    }
    finish();
    status(done, manageRefusal(res, '入れ替えられませんでした。もう一度試してください。'), 'error');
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
  const el = panel('入れ替えの取り消し');
  el.append(text('p', '', `取り消すと、公開中のサイトが「${from}」に戻り、「${to}」は準備中に戻ります。過去のフォルダ ${l.archivePath}/ からは、入れ替えで書いたファイルを消します。`));
  const lookLine = line();
  const look = h('div', { class: 'switch-look' });
  const go = h('button', { type: 'button', class: 'danger', text: '取り消す', disabled: true });
  const done = line();
  el.append(lookLine, look, h('div', { class: 'form-actions' }, go, h('button', { type: 'button', class: 'panel-cancel', text: 'やめる', onclick: () => toggle('undo') }), done));

  const draw = (u) => {
    look.replaceChildren(h('ul', { class: 'switch-plain' },
      text('li', '', `ブログの記事 ${u.back} 件を「${from}」へ戻します（入れ替えのあとに書いた記事も戻ります）。`),
      u.stay > 0 ? text('li', '', `準備中のサイトから残した記事 ${u.stay} 件は、「${to}」に残ります。`) : null,
      u.stubs > 0 ? text('li', '', `入れ替えで置いた案内ページ ${u.stubs} 件を消し、その前にあった案内ページは戻します。`) : null,
      u.retired.length > 0 ? text('li', '', `入れ替えで根から外したもの ${u.retired.length} 件（${u.retired.slice(0, 3).join('、')}${u.retired.length > 3 ? ' ほか' : ''}）を根に戻します。`) : null));
    if (u.problems.length > 0) look.append(h('div', { class: 'switch-problems', role: 'alert' }, text('p', '', 'このままでは取り消せません。'), h('ul', {}, u.problems.map((x) => text('li', '', problemWords(x))))));
    go.disabled = !u.ready;
  };

  (async () => {
    status(lookLine, '取り消しの下見をしています…');
    const res = await call('/editions/undo-switch', { dryRun: true });
    const u = res.ok === true ? readUndoLook(res) : null;
    if (u === null) {
      status(lookLine, res.reason === 'no-answer' ? '下見の答えが届きませんでした。閉じて開き直してください。' : manageRefusal(res, '取り消しの下見ができませんでした。'), 'error');
      return;
    }
    status(lookLine, '');
    draw(u);
  })();

  const undone = `入れ替えを取り消しました。公開中は「${from}」に戻り、「${to}」は準備中に戻りました。`;
  go.addEventListener('click', sends(async () => {
    go.disabled = true;
    go.textContent = '取り消しています…';
    status(done, '取り消しています。数分かかることがあります。この画面を閉じても、サーバーでは最後まで続きます。');
    const res = await call('/editions/undo-switch', {});
    go.textContent = '取り消す';
    if (res.ok === true) {
      open = null;
      await refresh();
      notify(undone, 'ok', undoDetails(res, l.archivePath));
      return;
    }
    if (res.reason === 'not-ready') {
      const u = readUndoLook(res);
      if (u !== null) draw(u);
      status(done, '取り消しの準備が整っていません。下の問題を直してください。', 'error');
      return;
    }
    if (res.reason === 'undo-failed') {
      open = null;
      await refresh();
      notify(res.recovered === true
        ? `取り消しに失敗しました。途中まで変えたものは入れ替えたあとの形に戻し、公開中は「${to}」のままです。運営者に知らせてください。`
        : '取り消しに失敗し、元の形に戻しきれていません。すぐに運営者に知らせてください。', 'error', [typeof res.message === 'string' ? res.message : '', ...(Array.isArray(res.errors) ? res.errors.filter((x) => typeof x === 'string') : [])].filter(Boolean));
      return;
    }
    if (res.reason === 'no-answer') {
      status(done, '答えが届きませんでした。取り消せたかどうかを一覧で確かめています…（数分かかることがあります）');
      const outcome = await settle((list) => undoOutcome(l, list), () => status(done, '取り消しの最中です。終わるまで待っています…'));
      if (outcome === 'done') {
        open = null;
        renderLastSwitch();
        notify(`${undone}（答えは届きませんでしたが、一覧を読み直して確かめました）`);
        return;
      }
      go.disabled = false;
      status(done, outcome === 'not-done' ? '答えが届かず、取り消しは行われていませんでした。もう一度試してください。' : '答えが届かず、取り消せたかどうかを確かめられませんでした。しばらくしてから一覧を読み直して確かめてください。', 'error');
      return;
    }
    go.disabled = false;
    status(done, manageRefusal(res, '取り消せませんでした。もう一度試してください。'), 'error');
  }));
  return { el, dirty: () => false };
}

$('undo-open').addEventListener('click', () => toggle('undo'));
$('reload').addEventListener('click', () => refresh());

// ------------------------------------------------------------ the form

const form = $('new-edition');
const way = () => form.querySelector('input[name="way"]:checked')?.value ?? 'copy';
const whatChosen = () => Object.fromEntries(WHAT.map((key) => [key, $(`copy-${key}`).checked]));
// The types whose things are copied: kept while the same edition is the one copied from.
let entriesChosen = new Set();
let typesOf = null;

function chosen() {
  return { way: way(), label: $('new-label').value, id: $('new-id').value.trim(), from: $('from').value, what: whatChosen(), entries: [...entriesChosen] };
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
  fieldNote(null, $('entry-types-note'), look ? null : '見た目を写さないときは、件は写せません（件の形はデータの型で決まります）。');
  $('entry-types-note').classList.remove('problem');
}

let planTimer = null;
let planAsked = 0;
// What a copy would take, asked again a moment after the choices change (the last one asked wins).
function refreshPlan() {
  clearTimeout(planTimer);
  if (way() !== 'copy' || $('from').value === '') return;
  const box = $('plan');
  planTimer = setTimeout(async () => {
    const asked = ++planAsked;
    box.classList.add('loading');
    const res = await call('/editions', createBody(chosen(), true));
    if (asked !== planAsked) return;
    box.classList.remove('loading');
    const plan = res.ok === true ? readPlan(res.plan) : null;
    // One the front does not let manage the site cannot make one either: said here, and not offered.
    $('create').disabled = res.reason === 'forbidden' || switching;
    if (plan === null) {
      box.replaceChildren(text('p', 'plan-line problem', `写すものの数を読めませんでした。${refusal(res).text}`));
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
for (const [input, note] of [['new-label', 'new-label-note'], ['new-id', 'new-id-note']]) {
  $(input).addEventListener('input', () => fieldNote($(input), $(note), null));
}

form.addEventListener('submit', async (event) => {
  event.preventDefault();
  const done = $('create-status');
  const c = chosen();
  const problems = checkNew(c.label, c.id, editions.map((e) => e.id));
  fieldNote($('new-label'), $('new-label-note'), problems.label);
  fieldNote($('new-id'), $('new-id-note'), problems.id);
  if (problems.label !== null || problems.id !== null) {
    $(problems.label !== null ? 'new-label' : 'new-id').focus();
    status(done, '');
    return;
  }
  const button = $('create');
  button.disabled = true;
  button.textContent = '作っています…';
  status(done, c.way === 'copy' ? '作っています。ページや画像が多いと、少しかかります。' : '作っています…');
  const res = await call('/editions', createBody(c));
  const made = () => {
    const openIt = text('a', '', '開いて直す');
    openIt.href = `${root}e/${c.id}/editor/posts.html`;
    $('new-label').value = '';
    $('new-id').value = '';
    return openIt;
  };
  if (res.ok === true) {
    button.disabled = false;
    button.textContent = '作る';
    await refresh();
    status(done, `「${c.label.trim()}」を作りました（準備中）。`, 'ok');
    done.append(' ', made());
    return;
  }
  // The answer may not have reached here while the server went on (editions.md §6): the list again.
  if (res.reason === 'no-answer') {
    status(done, '答えが届きませんでした。作れたかどうかを一覧で確かめています…');
    const outcome = await settle((list) => createOutcome(list, c.id));
    button.disabled = false;
    button.textContent = '作る';
    if (outcome === 'done') {
      status(done, `「${c.label.trim()}」を作りました（準備中。答えは届きませんでしたが、一覧を読み直して確かめました）。`, 'ok');
      done.append(' ', made());
    } else {
      status(done, outcome === 'not-done' ? '答えが届かず、年のサイトは作られていませんでした。もう一度「作る」を押してください。' : '答えが届かず、作れたかどうかを確かめられませんでした。しばらくしてから一覧を読み直して確かめてください。', 'error');
    }
    return;
  }
  button.disabled = false;
  button.textContent = '作る';
  const why = refusal(res);
  if (why.field === 'label' || why.field === 'id') {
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
      ? 'この編集サーバーには、まだ年のサイトがありません。最初の年のサイトは、サイトの運営者が作ります。'
      : res.reason === 'no-answer' ? 'サーバーにつながりません。しばらくしてから開き直してください。' : '年のサイトの一覧を読めませんでした。';
    status($('status'), words, res.reason === 'not-found' ? '' : 'error');
    return;
  }
  editions = list.editions;
  manage = await canManage();
  apply(list);
  if (!manage) {
    status($('status'), '年のサイトを作る・設定する・入れ替えるのは、サイトを管理する人だけです。');
    return;
  }
  $('new-section').hidden = false;
  showWay();
}

load();
