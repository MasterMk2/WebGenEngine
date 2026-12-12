// The messages the site's contact forms took (docs/design/forms.md §7): newest first, one opened
// on the same page (#i=<number>) and so marked read, marked unread again, or deleted for good. For
// those who publish (editors and admins); the server refuses anyone else. Every word of a message
// was typed by anyone on the published site, so it goes in as text (textContent), never as HTML.
// Admins also turn on the e-mail notices here (docs/design/mail.md §4); all who see the list are
// told whether they are on, and when the last one could not be sent.

import { csvDone, csvName, failedNote, idInAddress, keptNote, lastNote, listLine, mailStateNote, noticeLabel, notifyLine, readRecipients, replyHref, timeLabel, titleOf, valueText } from './inquiries-core.mjs';
import { call, currentAccount, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';

const $ = (id) => document.getElementById(id);
const TITLE = 'お問い合わせ – WebGenEngine';
// The hash of the notices' settings read: a save made with it is refused (409) when they were changed
// meanwhile (another admin's save, or recipients added by the import of WordPress's forms). (Here, before
// the module's first await: the panel may be opened from the address, #notify, before the rest is read.)
let notifyHash = null;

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
  if (res.reason === 'forbidden') return 'お問い合わせは個人情報のため、編集者と管理者だけが閲覧できます。';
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
      ? 'このサーバーの構成では、公開サイトのフォームからのお問い合わせを受け付けていません（WebGenEngine 単独で動かし、公開サイトのアドレスを設定した場合に受け付けます）。'
      : refusal(res, 'お問い合わせを読み込めませんでした。しばらくしてから開き直してください。'), 'error');
    return;
  }
  list.replaceChildren();
  if (res.inquiries.length === 0) list.append(text('li', 'empty', 'お問い合わせはまだありません。公開サイトのフォームから送信されると、ここに新しい順に表示されます。'));
  $('bulk').hidden = res.inquiries.length === 0;
  $('delete-all').textContent = `すべて削除（${res.inquiries.length} 件）`;
  shownUpTo = res.inquiries.reduce((most, item) => Math.max(most, item.id), 0);
  for (const item of res.inquiries) {
    const line = listLine(item);
    const li = document.createElement('li');
    li.className = item.read ? 'inquiry' : 'inquiry unread';
    const pick = Object.assign(document.createElement('input'), { type: 'checkbox', className: 'inquiry-pick', value: String(item.id) });
    pick.setAttribute('aria-label', `${line.who}（${timeLabel(item.at)}）を選択`);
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
    status('one-status', res.reason === 'not-found' ? 'このお問い合わせは見つかりません（削除された可能性があります）。' : refusal(res, '読み込めませんでした。しばらくしてから開き直してください。'), 'error');
    return;
  }
  const m = res.inquiry;
  lastOpened = m.id;
  const title = titleOf(m.fields);
  $('one-title').textContent = title;
  // Not the sender's name or address: the title stays in the browser's history.
  document.title = `#${m.id} – ${TITLE}`;
  $('one-state').textContent = `${timeLabel(m.at)} に、ページ「${m.pageTitle}」のフォーム「${m.form}」から届きました。`;
  for (const f of m.fields) {
    // Many lines kept as they are: a long answer's, and a group of check boxes' choices (one to a line).
    $('one-fields').append(text('dt', '', f.label), text('dd', f.type === 'textarea' || f.type === 'checkboxes' ? 'inquiry-long' : '', valueText(f)));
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
  button.textContent = read ? '未読にする' : '既読にする';
  button.onclick = async () => {
    button.disabled = true;
    const res = await call(`/inquiries/${id}/read`, { read: !read });
    button.disabled = false;
    if (!res.ok) {
      if (signedOut(res)) offerSignIn();
      status('one-status', refusal(res, '変更できませんでした。もう一度押してください。'), 'error');
      return;
    }
    status('one-status', res.read ? '既読にしました。' : '未読にしました。', 'ok');
    showRead(id, res.read, title);
  };
  $('one-delete').onclick = async () => {
    // Someone's personal data, gone for good: asked once.
    if (!window.confirm(`「${title}」のお問い合わせを削除しますか？\n削除すると元に戻せません。`)) return;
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

async function route() {
  const id = idInAddress(location.hash);
  if (id !== null) return showOne(id);
  await showList();
  // Come from the forms' rules (rules.html): the notices' settings, opened.
  if (location.hash === '#notify' && isAdmin() && $('notify-panel').hidden && !$('notify-line').hidden) await openNotify();
}

const ping = await call('/ping');
if (loginNeeded(ping)) await goToLogin();
if (ping.ok === false) {
  status('status', said(ping, 'サーバーに接続できません。しばらくしてから開き直してください。'), 'error');
} else {
  showAccount(ping.account);
  window.addEventListener('hashchange', route);
  await route();
}

// ------------------------------------------------------------ many at once (forms.md §4)

function picked() {
  const n = document.querySelectorAll('.inquiry-pick:checked').length;
  $('delete-selected').disabled = n === 0;
  $('delete-selected').textContent = n === 0 ? '選択した項目を削除' : `選択した ${n} 件を削除`;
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
    ? `${res.deleted} 件を削除しました。一覧を開いた後に届いた ${res.kept} 件は削除していません。`
    : `${res.deleted} 件を削除しました。`;
  await showList();
}

$('delete-selected').addEventListener('click', () => {
  const ids = [...document.querySelectorAll('.inquiry-pick:checked')].map((c) => Number(c.value));
  if (ids.length > 0) deleteMany({ ids }, `選択した ${ids.length} 件を削除しますか？\n削除すると元に戻せません。`);
});

$('delete-all').addEventListener('click', () => {
  const n = document.querySelectorAll('.inquiry-pick').length;
  deleteMany({ all: true, upTo: shownUpTo }, `未読を含むすべてのお問い合わせ（${n} 件）を削除しますか？\n削除すると元に戻せません。`);
});

// ------------------------------------------------------------ all of them as a CSV file (forms.md §7.2)

// A POST with the editor's header (so it is in the record of changes), the file saved as the server names it.
async function exportCsv() {
  $('export-csv').disabled = true;
  status('status', 'CSV ファイルを作成しています…');
  try {
    const res = await fetch('../api/inquiries/export', { method: 'POST', cache: 'no-store', headers: { 'content-type': 'application/json', 'x-wge-request': '1' }, body: '{}' });
    if (res.ok && (res.headers.get('content-type') ?? '').startsWith('text/csv')) {
      const blob = await res.blob();
      const name = csvName(res.headers.get('content-disposition'));
      const url = URL.createObjectURL(blob);
      const a = Object.assign(document.createElement('a'), { href: url, download: name, hidden: true });
      document.body.append(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 60_000);
      status('status', csvDone(name, Number.parseInt(res.headers.get('x-wge-count') ?? '', 10)), 'ok');
      return;
    }
    const data = await res.json().catch(() => null);
    const answer = data?.wge === 1 ? data : { ok: false, reason: 'blocked' };
    if (signedOut(answer)) {
      offerSignIn(exportCsv);
      status('status', 'ログインし直すと、ダウンロードを続けます。', 'error');
      return;
    }
    status('status', refusal(answer, 'ダウンロードできませんでした。もう一度試してください。'), 'error');
  } catch {
    status('status', said({ reason: 'network' }, ''), 'error');
  } finally {
    $('export-csv').disabled = false;
  }
}

$('export-csv').addEventListener('click', exportCsv);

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

// The settings as the server has them, into the panel (and their hash: notifyHash).
function fillNotify(res) {
  notifyHash = typeof res.hash === 'string' ? res.hash : null;
  $('notify-on').checked = res.on;
  $('notify-to').value = res.to.join('\n');
  $('notify-content').checked = res.content;
  const note = mailStateNote(res.mail);
  $('notify-ready').textContent = note;
  $('notify-ready').hidden = note === '';
  $('notify-from').textContent = res.mail?.from ?? '（未設定）';
  $('notify-per-hour').textContent = String(res.perHour);
  $('notify-last').textContent = lastNote(res.last);
  toProblem('');
}

async function openNotify() {
  const open = $('notify-panel').hidden;
  $('notify-panel').hidden = !open;
  $('notify-open').setAttribute('aria-expanded', String(open));
  $('notify-open').textContent = open ? '通知の設定を閉じる' : '通知の設定';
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
    toProblem('宛先を 1 件以上入力してください');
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
  const res = await call('/inquiries/notify', { on, to, content: $('notify-content').checked, ...(notifyHash === null ? {} : { expectedHash: notifyHash }) });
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
    ? `保存しました。お問い合わせが届くと、${res.to.length} 件の宛先に${res.content ? '内容を含めて' : ''}通知します。`
    : '保存しました。メール通知はオフです。', 'ok');
});

$('notify-test').addEventListener('click', async () => {
  const to = recipients(true);
  if (to === null) return;
  $('notify-test').disabled = true;
  notifyStatus('送信しています…');
  const res = await call('/inquiries/notify/test', { to });
  $('notify-test').disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    if (TO_PROBLEMS.has(res.problem)) {
      toProblem(res.message);
      notifyStatus('');
    } else {
      notifyStatus(said(res, '送信できませんでした。しばらくしてから、もう一度押してください。'), 'error');
    }
    return;
  }
  // Taken by the server's mail, which is not yet that it arrived (mail.md §5).
  notifyStatus(`${res.to.join('、')} 宛てのテストメールを、サーバーのメール送信機能に渡しました。数分たっても届かないときは、迷惑メールフォルダを確認してください。届いたら、設定を保存してください。`, 'ok');
});
