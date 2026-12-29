// The admins' page for cron and the backups (docs/design/operations.md §1, §3): whether cron runs and
// the command to register, the backups with 「今すぐ取る」, and a restore that asks first, saying what
// it replaces and how to come back from it. The server decides who may (admins); this page shows its answers.

import { impactNote } from './admin-dom.mjs';
import { call, enrollNeeded, firstCall, goToEnroll, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';
import { backupFolderWords, backupRefusal, backupsHint, downloadWords, KIND_WORDS, limitsLines, localLabel, operatorFilesSteps, restoreQuestion, sizeLabel } from './operations-core.mjs';
import { editionOf } from './edition-core.mjs';
import { LANG_WORDS, siteZone, today } from './posts-core.mjs';
import { cronPanel } from './operations-ui.mjs';
import { weighty } from './reauth.mjs';
import { updatesPanel } from './updates-ui.mjs';
import { applyWords, words } from './words.mjs';

applyWords();

const $ = (id) => document.getElementById(id);
let thisYear = null;

// When the backups are taken, and how to put back by hand what a restore leaves (operations.md §5).
$('backups-hint').textContent = backupsHint(true);
const steps = operatorFilesSteps();
$('operator-files-title').textContent = steps.summary;
$('operator-files-steps').replaceChildren(...steps.lines.map((line) => Object.assign(document.createElement('li'), { textContent: line })));

function status(id, text, kind = '') {
  $(id).textContent = text;
  $(id).className = `posts-status ${kind}`;
}

const ping = await firstCall();
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === true) showAccount(ping.account);

// Only admins are answered; others (and a server without it) see why.
const panel = await cronPanel($('cron'), { heading: 'h2' });
if (panel.first.ok !== true) {
  $('cron').replaceChildren();
  status('page-status', panel.first.reason === 'forbidden' ? words('operations.err.forbidden') : said(panel.first, words('operations.err.unavail')), 'error');
  await new Promise(() => {});
}
thisYear = new Date(panel.first.now).getFullYear();
$('cron').hidden = false;
$('backups').hidden = false;
await listBackups();
// WebGenEngine's own updates (updates.md §9): only where the server has them, as the ping says
// (elsewhere the section stays hidden, and nothing is asked: no 404 in the console).
if (ping.updates === true) await updatesPanel($('updates'));
// The PHP's limits as measured, and measured again here (installer.md §16.1): only where the server
// has them (elsewhere the section stays hidden).
await showLimits();
// Annual year-notation check (moved from the daily list toolbar into System & tools).
if (ping.site === true) {
  $('site-checks').hidden = false;
  $('find-years').addEventListener('click', async () => {
    const ui = await import('./year-check.mjs').catch(() => null);
    if (ui === null) {
      status('checks-status', words('operations.checks.load-err'), 'error');
      return;
    }
    ui.openYears({ call, said, langNames: LANG_WORDS, edition: editionOf(ping), today: today(new Date(), siteZone(ping)) });
  });
}

async function showLimits(res) {
  const got = res ?? (await call('/limits'));
  if (!got.ok) return got;
  $('limits-lines').replaceChildren(...limitsLines(got.record).map((line) => Object.assign(document.createElement('li'), { textContent: line })));
  $('limits-hint').textContent = words('operations.lim.hint');
  $('limits').hidden = false;
  return got;
}

$('limits-measure').addEventListener('click', async () => {
  $('limits-measure').disabled = true;
  status('limits-status', words('operations.lim.measuring'));
  const res = await call('/limits/measure', {});
  $('limits-measure').disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    status('limits-status', said(res, words('operations.lim.fail')), 'error');
    return;
  }
  await showLimits(res);
  status('limits-status', words('operations.lim.done'), 'ok');
});

async function listBackups() {
  const res = await call('/backups');
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(listBackups);
    status('backups-status', said(res, words('operations.bk.load-err')), 'error');
    return;
  }
  const list = $('backup-list');
  list.replaceChildren(...(res.backups.length > 0 ? res.backups.map(backupRow) : [emptyRow(res.daily)]));
  $('usage').textContent = words('operations.usage', {
    backups: words('operations.usage.cnt', { count: res.backups.length }),
    size: sizeLabel(res.usage.bytes),
    files: words('operations.usage.files', { count: res.usage.files }),
  });
  $('backups-hint').textContent = backupsHint(res.daily);
}

function emptyRow(daily) {
  const li = document.createElement('li');
  li.className = 'empty';
  li.textContent = words(daily ? 'operations.bk.none-daily' : 'operations.bk.none');
  return li;
}

function backupRow(b) {
  const li = document.createElement('li');
  const head = document.createElement('span');
  head.className = 'post-side';
  const when = document.createElement('span');
  when.className = 'post-title';
  when.textContent = localLabel(b.local, thisYear);
  const kind = document.createElement('span');
  kind.className = 'post-meta';
  kind.textContent = KIND_WORDS[b.kind] ?? b.kind;
  head.append(when, kind);
  const side = document.createElement('span');
  side.className = 'post-side';
  const meta = document.createElement('span');
  meta.className = 'post-meta';
  if (b.broken) meta.textContent = words('operations.bk.broken');
  else if (!b.complete) meta.textContent = words('operations.bk.copying', { pages: b.pages });
  else meta.textContent = words('operations.bk.meta', { pages: b.pages, published: b.published, media: b.media, size: sizeLabel(b.bytes), folder: backupFolderWords(b) });
  side.append(meta);
  if (b.complete) {
    const labelWhen = localLabel(b.local, thisYear);
    const labelKind = KIND_WORDS[b.kind] ?? b.kind;
    const restore = document.createElement('button');
    restore.type = 'button';
    restore.className = 'danger';
    restore.textContent = words('operations.bk.restore');
    restore.setAttribute('aria-label', words('operations.bk.rest-label', { when: labelWhen, kind: labelKind }));
    restore.addEventListener('click', () => askRestore(b, restore));
    const download = document.createElement('button');
    download.type = 'button';
    download.textContent = words('operations.bk.download');
    download.setAttribute('aria-label', words('operations.bk.dl-label', { when: labelWhen, kind: labelKind }));
    download.addEventListener('click', () => downloadBackup(b, download));
    side.append(download, restore);
  }
  li.append(head, side);
  return li;
}

// A backup taken out (operations.md §3.3): its ticket asked for (the password confirmed again where
// the server asks), then the zip opened with it, which the browser saves as a file.
async function downloadBackup(backup, button) {
  button.disabled = true;
  status('backups-status', words('operations.bk.dl-prep'));
  const res = await weighty(`/backups/${backup.id}/download`, {});
  button.disabled = false;
  if (!res.ok || typeof res.ticket !== 'string') {
    if (signedOut(res)) offerSignIn();
    status('backups-status', downloadWords(res.reason) ?? said(res, words('operations.bk.dl-fail')), 'error');
    return;
  }
  location.assign(`../api/backups/download/${encodeURIComponent(res.ticket)}`);
  // A time limit the server cannot extend (installer.md §16.1): a large zip may be cut off.
  const cut = typeof res.timeLimit?.note === 'string' ? ` ${res.timeLimit.note}` : '';
  status('backups-status', `${downloadWords('started')}${cut}`, 'ok');
}

$('take').addEventListener('click', async () => {
  $('take').disabled = true;
  status('backups-status', words('operations.bk.taking'));
  const res = await call('/backups', {});
  $('take').disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    status('backups-status', backupRefusal(res.reason) ?? said(res, words('operations.bk.take-fail')), 'error');
    return;
  }
  await listBackups();
  status('backups-status', words(res.backup.complete ? 'operations.bk.took' : 'operations.bk.took-copy'), 'ok');
});

// Asked in a window of its own: what happens, how to come back from it, and what stays as it is.
// 「やめる」 has the focus, so Enter does nothing harmful.
function askRestore(backup, from) {
  const q = restoreQuestion(backup, thisYear);
  const d = document.createElement('dialog');
  d.className = 'signin-dialog restore-dialog';
  d.setAttribute('aria-labelledby', 'restore-title');
  d.setAttribute('aria-describedby', 'restore-impact restore-lines');
  const form = document.createElement('form');
  form.method = 'dialog';
  const title = Object.assign(document.createElement('h2'), { id: 'restore-title', textContent: q.title });
  const lines = Object.assign(document.createElement('ul'), { id: 'restore-lines', className: 'restore-lines' });
  lines.append(...q.lines.map((t) => Object.assign(document.createElement('li'), { textContent: t })));
  const buttons = Object.assign(document.createElement('div'), { className: 'signin-buttons' });
  const yes = Object.assign(document.createElement('button'), { type: 'button', className: 'danger', textContent: words('operations.rst.yes') });
  const no = Object.assign(document.createElement('button'), { type: 'button', textContent: words('common.cancel') });
  no.addEventListener('click', () => d.close());
  yes.addEventListener('click', async () => {
    yes.disabled = true;
    no.disabled = true;
    yes.textContent = words('operations.rst.running');
    const res = await call(`/backups/${backup.id}/restore`, {});
    d.close();
    await listBackups();
    if (!res.ok) {
      if (signedOut(res)) offerSignIn();
      status('backups-status', backupRefusal(res.reason) ?? said(res, words('operations.rst.fail')), 'error');
      return;
    }
    const notes = [words('operations.rst.done', { when: localLabel(backup.local, thisYear) })];
    if (res.beforeComplete === false) notes.push(words('operations.rst.bef-copy'));
    if (res.droppedSchedules?.length > 0) notes.push(words('operations.rst.dropped', { count: res.droppedSchedules.length }));
    if (res.unwritten?.length > 0) notes.push(words('operations.rst.unwritten', { paths: res.unwritten.map((u) => u.path).join(words('common.list.separator')) }));
    status('backups-status', notes.join(words('common.sentence.separator')), res.unwritten?.length > 0 ? 'error' : 'ok');
  });
  buttons.append(yes, no);
  form.append(title, impactNote(q.impact, 'restore-impact'), lines, buttons);
  d.append(form);
  d.addEventListener('close', () => {
    d.remove();
    if (from.isConnected) from.focus();
    else $('take').focus();
  });
  document.body.append(d);
  d.showModal();
  no.focus();
}
