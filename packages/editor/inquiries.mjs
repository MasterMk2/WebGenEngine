// The messages the site's contact forms took (docs/design/forms.md §7): newest first, one opened
// on the same page (#i=<number>) and so marked read, marked unread again, or deleted for good. For
// those who publish (editors and admins); the server refuses anyone else. Every word of a message
// was typed by anyone on the published site, so it goes in as text (textContent), never as HTML.
// Admins also turn on the e-mail notices here (docs/design/mail.md §4); all who see the list are
// told whether they are on, and when the last one could not be sent.

import { failedNote, idInAddress, keptNote, lastNote, listLine, mailStateNote, noticeLabel, notifyLine, readRecipients, replyHref, timeLabel, titleOf, valueText } from './inquiries-core.mjs';
import { call, currentAccount, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';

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
    showNotify(undefined);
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
    // Its e-mail notice, when it was not sent or waits for the hour's to have room.
    if (noticeLabel(item.notice) !== '') li.append(text('p', `inquiry-notice ${item.notice}`, noticeLabel(item.notice)));
    list.append(li);
  }
  picked();
  showNotify(res.notify);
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

// ------------------------------------------------------------ the e-mail notices (mail.md §4)

// A declaration: the list is shown (and asks this) before the module's last lines have run.
function isAdmin() {
  return currentAccount()?.can?.includes('admin') === true;
}

// The line over the list (for all), and the last notice that could not be sent; none without notices here.
function showNotify(notify) {
  $('notify-line').hidden = notify === undefined;
  if (notify !== undefined) $('notify-state').textContent = notifyLine(notify);
  const failed = notify?.failed ? failedNote(notify.failed, isAdmin()) : '';
  $('notify-failed').textContent = failed;
  $('notify-failed').hidden = failed === '';
}

function notifyStatus(words, kind = '') {
  const el = $('notify-status');
  el.textContent = words;
  el.className = `posts-status ${kind}`;
}

// A problem with the addresses, beside the box (and cleared once they are typed again).
function toProblem(words) {
  $('notify-to-error').textContent = words;
  if (words === '') $('notify-to').removeAttribute('aria-invalid');
  else $('notify-to').setAttribute('aria-invalid', 'true');
}

const TO_PROBLEMS = new Set(['too-many', 'invalid-address', 'address-twice', 'no-recipients']);

// The settings as the server has them, into the panel.
function fillNotify(res) {
  $('notify-on').checked = res.on;
  $('notify-to').value = res.to.join('\n');
  $('notify-content').checked = res.content;
  const note = mailStateNote(res.mail);
  $('notify-ready').textContent = note;
  $('notify-ready').hidden = note === '';
  $('notify-from').textContent = res.mail?.from ?? '（決まっていません）';
  $('notify-per-hour').textContent = String(res.perHour);
  $('notify-last').textContent = lastNote(res.last);
  toProblem('');
}

async function openNotify() {
  const open = $('notify-panel').hidden;
  $('notify-panel').hidden = !open;
  $('notify-open').setAttribute('aria-expanded', String(open));
  $('notify-open').textContent = open ? '通知の設定を閉じる' : '通知を設定する';
  if (!open) return;
  notifyStatus('読み込んでいます…');
  $('notify-title').focus();
  const res = await call('/inquiries/notify');
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(() => { $('notify-panel').hidden = true; openNotify(); });
    notifyStatus(said(res, '通知の設定を読み込めませんでした。開き直してください。'), 'error');
    return;
  }
  fillNotify(res);
  notifyStatus('');
}

// The addresses in the box, or null with the problem said beside it.
function recipients(needOne) {
  const read = readRecipients($('notify-to').value);
  if (read.problem === null && needOne && read.to.length === 0) {
    toProblem('宛先を 1 件以上入れてください');
    return null;
  }
  toProblem(read.message);
  if (read.problem !== null) {
    $('notify-to').focus();
    return null;
  }
  return read.to;
}

$('notify-open').addEventListener('click', openNotify);
$('notify-to').addEventListener('input', () => toProblem(''));

$('notify-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  const on = $('notify-on').checked;
  const to = recipients(on);
  if (to === null) return;
  const button = event.submitter ?? $('notify-form').querySelector('button[type="submit"]');
  button.disabled = true;
  notifyStatus('保存しています…');
  const res = await call('/inquiries/notify', { on, to, content: $('notify-content').checked });
  button.disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    if (TO_PROBLEMS.has(res.problem)) {
      toProblem(res.message);
      notifyStatus('');
      $('notify-to').focus();
    } else {
      notifyStatus(said(res, '保存できませんでした。もう一度押してください。'), 'error');
    }
    return;
  }
  fillNotify(res);
  $('notify-state').textContent = notifyLine(res);
  notifyStatus(res.on
    ? `保存しました。お問い合わせが届くと、${res.to.length} 件の宛先に${res.content ? '中身も載せて' : ''}知らせます。`
    : '保存しました。メールの通知はオフです。', 'ok');
});

$('notify-test').addEventListener('click', async () => {
  const to = recipients(true);
  if (to === null) return;
  $('notify-test').disabled = true;
  notifyStatus('送っています…');
  const res = await call('/inquiries/notify/test', { to });
  $('notify-test').disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    if (TO_PROBLEMS.has(res.problem)) {
      toProblem(res.message);
      notifyStatus('');
    } else {
      notifyStatus(said(res, '送れませんでした。しばらくしてから、もう一度押してください。'), 'error');
    }
    return;
  }
  // Taken by the server's mail, which is not yet that it arrived (mail.md §5).
  notifyStatus(`${res.to.join('、')} あてに送りました（サーバーのメールの仕組みが受け取りました）。数分たっても届かないときは、迷惑メールのフォルダを見てください。届いたら、宛先を保存してください。`, 'ok');
});
