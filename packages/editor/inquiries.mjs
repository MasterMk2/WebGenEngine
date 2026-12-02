// The messages the site's contact forms took (docs/design/forms.md §7): newest first, one opened
// on the same page (#i=<number>) and so marked read, marked unread again, or deleted for good. For
// those who publish (editors and admins); the server refuses anyone else. Every word of a message
// was typed by anyone on the published site, so it goes in as text (textContent), never as HTML.

import { idInAddress, keptNote, listLine, replyHref, timeLabel, titleOf, valueText } from './inquiries-core.mjs';
import { call, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';

const $ = (id) => document.getElementById(id);
const TITLE = 'お問い合わせ – WebGenEngine';

function text(tag, className, content) {
  const el = document.createElement(tag);
  if (className) el.className = className;
  el.textContent = content;
  return el;
}

function status(id, words, kind = '') {
  const el = $(id);
  el.textContent = words;
  el.className = `posts-status ${kind}`;
}

// The words for a refusal of the list or of one message.
function refusal(res, fallback) {
  if (res.reason === 'forbidden') return 'お問い合わせは、編集者と管理者だけが見られます（個人情報のため）。';
  return said(res, fallback);
}

// The message last opened, to come back to in the list; and what the list says once back (a deletion).
let lastOpened = null;
let backWith = null;
// The newest number the list shows: "delete all" goes no further (a message that came after the
// list was read is not deleted unread).
let shownUpTo = 0;

async function showList() {
  $('list-view').hidden = false;
  $('one-view').hidden = true;
  document.title = TITLE;
  const res = await call('/inquiries');
  const list = $('inquiry-list');
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(showList);
    list.replaceChildren();
    $('kept').textContent = '';
    status('status', res.reason === 'not-found'
      ? 'この置き方では、公開サイトのフォームから送られたものを受け付けていません（送り先は、単独で動かす形で公開サイトのアドレスを設定したときにできます）。'
      : refusal(res, 'お問い合わせを読み込めませんでした。しばらくしてから開き直してください。'), 'error');
    return;
  }
  list.replaceChildren();
  if (res.inquiries.length === 0) list.append(text('li', 'empty', 'まだ届いていません。公開サイトのフォームから送られると、ここに新しい順に並びます。'));
  $('bulk').hidden = res.inquiries.length === 0;
  $('delete-all').textContent = `すべて削除（${res.inquiries.length} 件）`;
  shownUpTo = res.inquiries.reduce((most, item) => Math.max(most, item.id), 0);
  for (const item of res.inquiries) {
    const line = listLine(item);
    const li = document.createElement('li');
    li.className = item.read ? 'inquiry' : 'inquiry unread';
    const pick = Object.assign(document.createElement('input'), { type: 'checkbox', className: 'inquiry-pick', value: String(item.id) });
    pick.setAttribute('aria-label', `${line.who}（${timeLabel(item.at)}）を選ぶ`);
    pick.addEventListener('change', picked);
    li.append(pick);
    const open = document.createElement('a');
    open.className = 'inquiry-open';
    open.href = `#i=${item.id}`;
    if (!item.read) open.append(text('span', 'inquiry-mark', '未読'));
    open.append(text('span', 'inquiry-who', line.who));
    li.append(open, text('span', 'post-meta', line.where));
    if (line.summary !== '') li.append(text('p', 'inquiry-summary', line.summary));
    list.append(li);
  }
  picked();
  $('kept').textContent = keptNote(res.kept, res.limit);
  if (backWith) {
    status('status', backWith, 'ok');
    backWith = null;
  } else {
    status('status', res.unread > 0 ? `未読が ${res.unread} 件あります。` : '');
  }
  // Back from one: the keyboard is where it was, on that message's line.
  const again = lastOpened === null ? null : list.querySelector(`a[href="#i=${lastOpened}"]`);
  if (again) again.focus();
}

async function showOne(id) {
  $('list-view').hidden = true;
  $('one-view').hidden = false;
  $('one-title').textContent = '読み込んでいます…';
  $('one-state').textContent = '';
  $('one-fields').replaceChildren();
  $('one-actions').hidden = true;
  status('one-status', '');
  const res = await call(`/inquiries/${id}`);
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(() => showOne(id));
    $('one-title').textContent = 'お問い合わせ';
    status('one-status', res.reason === 'not-found' ? 'このお問い合わせはありません（削除されたかもしれません）。' : refusal(res, '読み込めませんでした。しばらくしてから開き直してください。'), 'error');
    return;
  }
  const m = res.inquiry;
  lastOpened = m.id;
  const title = titleOf(m.fields);
  $('one-title').textContent = title;
  // Not the sender's name or address: the title stays in the browser's history.
  document.title = `#${m.id} – ${TITLE}`;
  $('one-state').textContent = `${timeLabel(m.at)} に、ページ「${m.pageTitle}」のフォーム ${m.form} から届きました。`;
  for (const f of m.fields) {
    $('one-fields').append(text('dt', '', f.label), text('dd', f.type === 'textarea' ? 'inquiry-long' : '', valueText(f)));
  }
  const reply = replyHref(m.fields);
  $('one-reply').hidden = reply === null;
  if (reply !== null) $('one-reply').href = reply;
  $('one-actions').hidden = false;
  $('one-title').focus();
  // Opened is read; marked so on the server, which the list and its count then show.
  let read = m.read;
  if (!read) {
    const marked = await call(`/inquiries/${m.id}/read`, { read: true });
    read = marked.ok === true;
  }
  showRead(m.id, read, title);
}

// The button that marks it unread, or read again.
function showRead(id, read, title) {
  const button = $('one-read');
  button.textContent = read ? '未読に戻す' : '既読にする';
  button.onclick = async () => {
    button.disabled = true;
    const res = await call(`/inquiries/${id}/read`, { read: !read });
    button.disabled = false;
    if (!res.ok) {
      if (signedOut(res)) offerSignIn();
      status('one-status', refusal(res, '変えられませんでした。もう一度押してください。'), 'error');
      return;
    }
    status('one-status', res.read ? '既読にしました。' : '未読に戻しました。', 'ok');
    showRead(id, res.read, title);
  };
  $('one-delete').onclick = async () => {
    // Someone's personal data, gone for good: asked once.
    if (!window.confirm(`「${title}」のお問い合わせを削除します。元に戻せません。削除しますか？`)) return;
    const res = await call(`/inquiries/${id}/delete`, {});
    if (!res.ok) {
      if (signedOut(res)) offerSignIn();
      status('one-status', refusal(res, '削除できませんでした。もう一度押してください。'), 'error');
      return;
    }
    lastOpened = null;
    backWith = `「${title}」のお問い合わせを削除しました。`;
    location.hash = '';
  };
}

function route() {
  const id = idInAddress(location.hash);
  return id === null ? showList() : showOne(id);
}

const ping = await call('/ping');
if (loginNeeded(ping)) await goToLogin();
if (ping.ok === false) {
  status('status', said(ping, 'サーバーにつながりません。しばらくしてから開き直してください。'), 'error');
} else {
  showAccount(ping.account);
  window.addEventListener('hashchange', route);
  await route();
}

// ------------------------------------------------------------ many at once (forms.md §4)

function picked() {
  const n = document.querySelectorAll('.inquiry-pick:checked').length;
  $('delete-selected').disabled = n === 0;
  $('delete-selected').textContent = n === 0 ? '選んだものを削除' : `選んだ ${n} 件を削除`;
}

async function deleteMany(body, question) {
  if (!window.confirm(question)) return;
  const res = await call('/inquiries/delete', body);
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    status('status', refusal(res, '削除できませんでした。'), 'error');
    return;
  }
  backWith = body.all && res.kept > 0
    ? `${res.deleted} 件を削除しました。一覧を開いたあとに届いた ${res.kept} 件は残しています。`
    : `${res.deleted} 件を削除しました。`;
  await showList();
}

$('delete-selected').addEventListener('click', () => {
  const ids = [...document.querySelectorAll('.inquiry-pick:checked')].map((c) => Number(c.value));
  if (ids.length > 0) deleteMany({ ids }, `選んだ ${ids.length} 件を削除しますか？\n個人情報なので、元に戻せません。`);
});

$('delete-all').addEventListener('click', () => {
  const n = document.querySelectorAll('.inquiry-pick').length;
  deleteMany({ all: true, upTo: shownUpTo }, `お問い合わせを、未読のものも含めてすべて（${n} 件）削除しますか？\n迷惑な送信が続いたあとなどに使います。元に戻せません。`);
});
