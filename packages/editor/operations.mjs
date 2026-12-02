// The admins' page for cron and the backups (docs/design/operations.md §1, §3): whether cron runs and
// the command to register, the backups with 「今すぐ取る」, and a restore that asks first, saying it
// cannot be undone. The server decides who may (admins); this page shows its answers.

import { call, enrollNeeded, goToEnroll, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';
import { backupRefusal, KIND_WORDS, localLabel, restoreQuestion, sizeLabel } from './operations-core.mjs';
import { cronPanel } from './operations-ui.mjs';

const $ = (id) => document.getElementById(id);
let thisYear = null;

function status(id, text, kind = '') {
  $(id).textContent = text;
  $(id).className = `posts-status ${kind}`;
}

const ping = await call('/ping');
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === true) showAccount(ping.account);

// Only admins are answered; others (and a server without it) see why.
const panel = await cronPanel($('cron'), { heading: 'h2' });
if (panel.first.ok !== true) {
  $('cron').replaceChildren();
  status('page-status', panel.first.reason === 'forbidden' ? '管理者だけが開ける画面です。' : said(panel.first, 'このサーバーでは、cron とバックアップをこの画面で扱えません。'), 'error');
  await new Promise(() => {});
}
thisYear = new Date(panel.first.now).getFullYear();
$('cron').hidden = false;
$('backups').hidden = false;
await listBackups();

async function listBackups() {
  const res = await call('/backups');
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(listBackups);
    status('backups-status', said(res, 'バックアップの一覧を読めませんでした。'), 'error');
    return;
  }
  const list = $('backup-list');
  list.replaceChildren(...(res.backups.length > 0 ? res.backups.map(backupRow) : [emptyRow(res.daily)]));
  $('usage').textContent = `${res.backups.length} 個・${sizeLabel(res.usage.bytes)}・${res.usage.files} ファイル（画像は全部のバックアップで 1 つずつ）`;
  if (!res.daily) $('backups-hint').textContent = `サイトの運営者の設定（backups: false）で、毎日の自動のバックアップを止めています。手で取ることと復元はできます。${$('backups-hint').textContent.replace(/^毎日 1 回、cron が自動で取ります。/, '')}`;
}

function emptyRow(daily) {
  const li = document.createElement('li');
  li.className = 'empty';
  li.textContent = daily ? 'まだバックアップはありません。cron が動けば毎日 1 つ取ります。いますぐ取るときは「今すぐ取る」を押します。' : 'まだバックアップはありません。';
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
  if (b.broken) meta.textContent = '取りかけで止まったもの（戻せません。1 日たつと消えます）';
  else if (!b.complete) meta.textContent = `画像を写している途中（次の cron で終わります）・ページ ${b.pages}`;
  else meta.textContent = `ページ ${b.pages}（公開 ${b.published}）・画像 ${b.media}・${sizeLabel(b.bytes)}`;
  side.append(meta);
  if (b.complete) {
    const restore = document.createElement('button');
    restore.type = 'button';
    restore.className = 'danger';
    restore.textContent = 'この時点に戻す';
    restore.setAttribute('aria-label', `${localLabel(b.local, thisYear)}（${KIND_WORDS[b.kind] ?? b.kind}）の時点に戻す`);
    restore.addEventListener('click', () => askRestore(b, restore));
    side.append(restore);
  }
  li.append(head, side);
  return li;
}

$('take').addEventListener('click', async () => {
  $('take').disabled = true;
  status('backups-status', '取っています…');
  const res = await call('/backups', {});
  $('take').disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    status('backups-status', backupRefusal(res.reason) ?? said(res, 'バックアップを取れませんでした。もう一度押してください。'), 'error');
    return;
  }
  await listBackups();
  status('backups-status', res.backup.complete ? 'バックアップを取りました。' : 'バックアップを取りました。画像の写しは、次の cron の回で終わります（それまでは戻せません）。', 'ok');
});

// Asked in a window of its own: what happens, that it cannot be undone, and what stays as it is.
// 「やめる」 has the focus, so Enter does nothing harmful.
function askRestore(backup, from) {
  const q = restoreQuestion(backup, thisYear);
  const d = document.createElement('dialog');
  d.className = 'signin-dialog restore-dialog';
  d.setAttribute('aria-labelledby', 'restore-title');
  d.setAttribute('aria-describedby', 'restore-lines');
  const form = document.createElement('form');
  form.method = 'dialog';
  const title = Object.assign(document.createElement('h2'), { id: 'restore-title', textContent: q.title });
  const lines = Object.assign(document.createElement('ul'), { id: 'restore-lines', className: 'restore-lines' });
  lines.append(...q.lines.map((t) => Object.assign(document.createElement('li'), { textContent: t })));
  const buttons = Object.assign(document.createElement('div'), { className: 'signin-buttons' });
  const yes = Object.assign(document.createElement('button'), { type: 'button', className: 'danger', textContent: '戻す' });
  const no = Object.assign(document.createElement('button'), { type: 'button', textContent: 'やめる' });
  no.addEventListener('click', () => d.close());
  yes.addEventListener('click', async () => {
    yes.disabled = true;
    no.disabled = true;
    yes.textContent = '戻しています…';
    const res = await call(`/backups/${backup.id}/restore`, {});
    d.close();
    await listBackups();
    if (!res.ok) {
      if (signedOut(res)) offerSignIn();
      status('backups-status', backupRefusal(res.reason) ?? said(res, '戻せませんでした。'), 'error');
      return;
    }
    const notes = [`${localLabel(backup.local, thisYear)} の時点に戻し、公開中のページを書き直しました。戻す前の状態は「復元の前」のバックアップに残しています。`];
    if (res.beforeComplete === false) notes.push('ただし「復元の前」は画像を写している途中のため、次の cron の回が終わるまでは戻せません。');
    if (res.droppedSchedules?.length > 0) notes.push(`時刻の過ぎた予約（${res.droppedSchedules.length} 件）は戻していません。`);
    if (res.unwritten?.length > 0) notes.push(`次のページは、その場所に WebGenEngine の書いていないファイルがあるため書けませんでした：${res.unwritten.map((u) => u.path).join('、')}。書き出し先を変えて公開し直してください。`);
    status('backups-status', notes.join(''), res.unwritten?.length > 0 ? 'error' : 'ok');
  });
  buttons.append(yes, no);
  form.append(title, lines, buttons);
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
