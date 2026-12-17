// The messages the site's contact forms took (docs/design/forms.md §7): newest first, one opened
// on the same page (#i=<number>) and so marked read, marked unread again, or deleted for good. For
// those who publish (editors and admins); the server refuses anyone else. Every word of a message
// was typed by anyone on the published site, so it goes in as text (textContent), never as HTML.
// Admins also turn on the e-mail notices here (docs/design/mail.md §4); all who see the list are
// told whether they are on, and when the last one could not be sent.

import { csvDone, csvName, failedNote, idInAddress, keptNote, lastNote, listLine, mailStateNote, noticeLabel, notifyLine, readRecipients, replyHref, timeLabel, titleOf, valueText } from './inquiries-core.mjs';
import { call, currentAccount, firstCall, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';
import { applyWords, words, wordsLang } from './words.mjs';

applyWords();
const $ = (id) => document.getElementById(id);
const TITLE = words('inquiry.page.title');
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

function status(id, textWords, kind = '') {
  const el = $(id);
  el.textContent = textWords;
  el.className = `posts-status ${kind}`;
}

// The words for a refusal of the list or of one message.
function refusal(res, fallback) {
  if (res.reason === 'forbidden') return words('inquiry.err.forbidden');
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
      ? words('inquiry.err.not-found')
      : refusal(res, words('inquiry.err.load')), 'error');
    return;
  }
  list.replaceChildren();
  if (res.inquiries.length === 0) list.append(text('li', 'empty', words('inquiry.empty')));
  $('bulk').hidden = res.inquiries.length === 0;
  $('delete-all').textContent = words('inquiry.delete-all.count', { count: res.inquiries.length });
  shownUpTo = res.inquiries.reduce((most, item) => Math.max(most, item.id), 0);
  for (const item of res.inquiries) {
    const line = listLine(item);
    const li = document.createElement('li');
    li.className = item.read ? 'inquiry' : 'inquiry unread';
    const pick = Object.assign(document.createElement('input'), { type: 'checkbox', className: 'inquiry-pick', value: String(item.id) });
    pick.setAttribute('aria-label', words('inquiry.list.pick-label', { who: line.who, time: timeLabel(item.at) }));
    pick.addEventListener('change', picked);
    li.append(pick);
    const open = document.createElement('a');
    open.className = 'inquiry-open';
    open.href = `#i=${item.id}`;
    if (!item.read) open.append(text('span', 'inquiry-mark', words('inquiry.list.unread-badge')));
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
    status('status', res.unread > 0 ? words('inquiry.list.unread-count', { count: res.unread }) : '');
  }
  // Back from one: the keyboard is where it was, on that message's line.
  const again = lastOpened === null ? null : list.querySelector(`a[href="#i=${lastOpened}"]`);
  if (again) again.focus();
}

async function showOne(id) {
  $('list-view').hidden = true;
  $('one-view').hidden = false;
  $('one-title').textContent = words('inquiry.loading');
  $('one-state').textContent = '';
  $('one-fields').replaceChildren();
  $('one-actions').hidden = true;
  status('one-status', '');
  const res = await call(`/inquiries/${id}`);
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(() => showOne(id));
    $('one-title').textContent = words('inquiry.heading');
    status('one-status', res.reason === 'not-found' ? words('inquiry.one.not-found') : refusal(res, words('inquiry.one.load-err')), 'error');
    return;
  }
  const m = res.inquiry;
  lastOpened = m.id;
  const title = titleOf(m.fields);
  $('one-title').textContent = title;
  // Not the sender's name or address: the title stays in the browser's history.
  document.title = words('inquiry.page.one-title', { id: m.id, title: TITLE });
  $('one-state').textContent = words('inquiry.one.from', { time: timeLabel(m.at), page: m.pageTitle, form: m.form });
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
  button.textContent = words(read ? 'inquiry.one.mark-unread' : 'inquiry.one.mark-read');
  button.onclick = async () => {
    button.disabled = true;
    const res = await call(`/inquiries/${id}/read`, { read: !read });
    button.disabled = false;
    if (!res.ok) {
      if (signedOut(res)) offerSignIn();
      status('one-status', refusal(res, words('inquiry.one.read-err')), 'error');
      return;
    }
    status('one-status', words(res.read ? 'inquiry.one.marked-read' : 'inquiry.one.marked-unread'), 'ok');
    showRead(id, res.read, title);
  };
  $('one-delete').onclick = async () => {
    // Someone's personal data, gone for good: asked once.
    if (!window.confirm(words('inquiry.one.delete-confirm', { title }))) return;
    const res = await call(`/inquiries/${id}/delete`, {});
    if (!res.ok) {
      if (signedOut(res)) offerSignIn();
      status('one-status', refusal(res, words('inquiry.one.delete-err')), 'error');
      return;
    }
    lastOpened = null;
    backWith = words('inquiry.one.deleted', { title });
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

const ping = await firstCall();
if (loginNeeded(ping)) await goToLogin();
if (ping.ok === false) {
  status('status', said(ping, words('inquiry.err.ping')), 'error');
} else {
  showAccount(ping.account);
  window.addEventListener('hashchange', route);
  await route();
}

// ------------------------------------------------------------ many at once (forms.md §4)

function picked() {
  const n = document.querySelectorAll('.inquiry-pick:checked').length;
  $('delete-selected').disabled = n === 0;
  $('delete-selected').textContent = n === 0 ? words('inquiry.delete-sel.none') : words('inquiry.delete-sel.count', { count: n });
}

async function deleteMany(body, question) {
  if (!window.confirm(question)) return;
  const res = await call('/inquiries/delete', body);
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    status('status', refusal(res, words('inquiry.delete.err')), 'error');
    return;
  }
  backWith = body.all && res.kept > 0
    ? words('inquiry.delete.done-kept', { count: res.kept, deleted: res.deleted })
    : words('inquiry.delete.done', { count: res.deleted });
  await showList();
}

$('delete-selected').addEventListener('click', () => {
  const ids = [...document.querySelectorAll('.inquiry-pick:checked')].map((c) => Number(c.value));
  if (ids.length > 0) deleteMany({ ids }, words('inquiry.delete.sel-confirm', { count: ids.length }));
});

$('delete-all').addEventListener('click', () => {
  const n = document.querySelectorAll('.inquiry-pick').length;
  deleteMany({ all: true, upTo: shownUpTo }, words('inquiry.delete.all-confirm', { count: n }));
});

// ------------------------------------------------------------ all of them as a CSV file (forms.md §7.2)

// A POST with the editor's header (so it is in the record of changes), the file saved as the server names it.
async function exportCsv() {
  $('export-csv').disabled = true;
  status('status', words('inquiry.export.creating'));
  try {
    const res = await fetch('../api/inquiries/export', { method: 'POST', cache: 'no-store', headers: { 'content-type': 'application/json', 'x-wge-request': '1', 'x-wge-lang': wordsLang() }, body: '{}' });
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
      status('status', words('inquiry.export.reauth'), 'error');
      return;
    }
    status('status', refusal(answer, words('inquiry.export.err')), 'error');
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

function notifyStatus(textWords, kind = '') {
  const el = $('notify-status');
  el.textContent = textWords;
  el.className = `posts-status ${kind}`;
}

// A problem with the addresses, beside the box (and cleared once they are typed again).
function toProblem(textWords) {
  $('notify-to-error').textContent = textWords;
  if (textWords === '') $('notify-to').removeAttribute('aria-invalid');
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
  $('notify-from').textContent = res.mail?.from ?? words('inquiry.notify.from-unset');
  $('notify-per-hour').textContent = String(res.perHour);
  $('notify-last').textContent = lastNote(res.last);
  toProblem('');
}

async function openNotify() {
  const open = $('notify-panel').hidden;
  $('notify-panel').hidden = !open;
  $('notify-open').setAttribute('aria-expanded', String(open));
  $('notify-open').textContent = words(open ? 'inquiry.notify.close' : 'inquiry.notify.open');
  if (!open) return;
  notifyStatus(words('inquiry.loading'));
  $('notify-title').focus();
  const res = await call('/inquiries/notify');
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(() => { $('notify-panel').hidden = true; openNotify(); });
    notifyStatus(said(res, words('inquiry.notify.load-err')), 'error');
    return;
  }
  fillNotify(res);
  notifyStatus('');
}

// The addresses in the box, or null with the problem said beside it.
function recipients(needOne) {
  const read = readRecipients($('notify-to').value);
  if (read.problem === null && needOne && read.to.length === 0) {
    toProblem(words('inquiry.notify.need-to'));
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
  notifyStatus(words('inquiry.notify.saving'));
  const res = await call('/inquiries/notify', { on, to, content: $('notify-content').checked, ...(notifyHash === null ? {} : { expectedHash: notifyHash }) });
  button.disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    if (TO_PROBLEMS.has(res.problem)) {
      toProblem(res.message);
      notifyStatus('');
      $('notify-to').focus();
    } else {
      notifyStatus(said(res, words('inquiry.notify.save-err')), 'error');
    }
    return;
  }
  fillNotify(res);
  $('notify-state').textContent = notifyLine(res);
  notifyStatus(res.on
    ? words(res.content ? 'inquiry.notify.saved-body' : 'inquiry.notify.saved-on', { count: res.to.length })
    : words('inquiry.notify.saved-off'), 'ok');
});

$('notify-test').addEventListener('click', async () => {
  const to = recipients(true);
  if (to === null) return;
  $('notify-test').disabled = true;
  notifyStatus(words('inquiry.notify.sending'));
  const res = await call('/inquiries/notify/test', { to });
  $('notify-test').disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    if (TO_PROBLEMS.has(res.problem)) {
      toProblem(res.message);
      notifyStatus('');
    } else {
      notifyStatus(said(res, words('inquiry.notify.send-err')), 'error');
    }
    return;
  }
  // Taken by the server's mail, which is not yet that it arrived (mail.md §5).
  notifyStatus(words('inquiry.notify.test-sent', { to: res.to.join(words('common.list.separator')) }), 'ok');
});
