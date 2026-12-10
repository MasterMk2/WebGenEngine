// The updates' part of the admins' page 「バックアップと定期実行」 (docs/design/updates.md §9): the
// version running and the newest known, 「今すぐ確認」, 「今すぐ更新」 (cron switches at its next run)
// and 「前のバージョンに戻す」 (at once), each weighty change asked in a window first and confirmed
// with the password (reauth.mjs), and the history. Shown only where the server has the updates (a
// rental server's kit); elsewhere the section stays hidden.

import { call, offerSignIn, said, signedOut } from './session.mjs';
import { weighty } from './reauth.mjs';
import { applyQuestion, eventWords, keepQuestion, policyWords, reasonWords, rollbackQuestion, statusWords } from './updates-core.mjs';

const $ = (id) => document.getElementById(id);
const POLL_MS = 20_000;
let current = null;
let polling = null;

/** Fills the section and shows it; nothing where the server has no updates. */
export async function updatesPanel(section) {
  const res = await call('/updates');
  if (!res.ok) {
    // not-found: not a rental server's kit (php -S, behind a front): nothing to show.
    if (res.reason !== 'not-found') {
      section.hidden = false;
      show('updates-state', said(res, '更新の状態を読み込めませんでした。'), 'error');
    }
    return;
  }
  section.hidden = false;
  render(res);
  // Opened from the security status's link (operations.html#updates): the section was hidden at first.
  if (location.hash === '#updates') section.scrollIntoView();
  $('update-check').addEventListener('click', check);
  $('update-apply').addEventListener('click', () => ask(applyQuestion(current), $('update-apply'), apply));
  $('update-rollback').addEventListener('click', () => ask(rollbackQuestion(current), $('update-rollback'), rollback));
  $('update-keep').addEventListener('click', () => ask(keepQuestion(current), $('update-keep'), keep));
}

function show(id, text, kind = '') {
  $(id).textContent = text;
  $(id).className = `posts-status ${kind}`;
}

function render(s) {
  current = s;
  const words = statusWords(s);
  show('updates-state', words.text, words.kind);
  $('update-check').hidden = !words.buttons.check;
  $('update-apply').hidden = !words.buttons.apply;
  $('update-apply').textContent = s.latest?.version ? `${s.latest.version} に今すぐ更新` : '今すぐ更新';
  $('update-rollback').hidden = !words.buttons.rollback;
  $('update-keep').hidden = !words.buttons.keep;
  if (s.previous) $('update-rollback').textContent = `前のバージョン（${s.previous.version}）に戻す`;
  $('updates-policy').textContent = policyWords(s.policy);
  const list = $('update-list');
  const rows = (s.history ?? []).slice(0, 10).map((h) => {
    const li = document.createElement('li');
    const when = Object.assign(document.createElement('span'), { className: 'post-meta', textContent: whenWords(h.at) });
    const what = Object.assign(document.createElement('span'), { className: 'post-title', textContent: eventWords(h) });
    li.append(what, when);
    return li;
  });
  list.replaceChildren(...(rows.length > 0 ? rows : [Object.assign(document.createElement('li'), { className: 'empty', textContent: 'まだ更新の履歴はありません。' })]));
  // While cron is to switch, or the new version is on trial: look again now and then.
  clearTimeout(polling);
  if (s.state === 'applying' || s.state === 'trial') polling = setTimeout(reload, POLL_MS);
}

// The browser's local time: 12月11日 9:05.
function whenWords(ms) {
  const d = new Date(ms);
  return `${d.getMonth() + 1}月${d.getDate()}日 ${d.getHours()}:${String(d.getMinutes()).padStart(2, '0')}`;
}

async function reload() {
  const res = await call('/updates');
  if (res.ok) render(res);
}

async function check() {
  $('update-check').disabled = true;
  show('updates-status', '配布元を確認しています…');
  const res = await call('/updates/check', {});
  $('update-check').disabled = false;
  if (res.state) render(res);
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(check);
    show('updates-status', res.reason ? reasonWords(res.reason, res) : said(res, '確認できませんでした。'), 'error');
    return;
  }
  show('updates-status', res.newer ? `新しいバージョン ${res.latest.version} を確認しました。` : '確認しました。最新のバージョンです。', 'ok');
}

async function apply() {
  const res = await weighty('/updates/apply', { version: current.latest?.version });
  if (res.state) render(res);
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    show('updates-status', res.reason && res.reason !== 'reauth' ? reasonWords(res.reason, res) : said(res, '更新を予約できませんでした。'), 'error');
    return;
  }
  show('updates-status', `バージョン ${current.latest?.version} への更新を予約しました。次の定期実行（cron、5 分以内）で更新します。`, 'ok');
}

async function rollback() {
  const res = await weighty('/updates/rollback', { version: current.version });
  if (!res.ok) {
    if (res.state) render(res);
    if (signedOut(res)) offerSignIn();
    show('updates-status', res.reason && res.reason !== 'reauth' ? reasonWords(res.reason, res) : said(res, '前のバージョンに戻せませんでした。'), 'error');
    return;
  }
  // The next request is the version before's own: read again from it.
  await reload();
  show('updates-status', `バージョン ${res.to} に戻しました。`, 'ok');
}

// A version stuck on trial (failed its check, may not go back) kept by the admin's choice.
async function keep() {
  const res = await weighty('/updates/keep', { version: current.version });
  if (res.state) render(res);
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    show('updates-status', res.reason && res.reason !== 'reauth' ? reasonWords(res.reason, res) : said(res, '確認済みにできませんでした。'), 'error');
    return;
  }
  show('updates-status', `バージョン ${current.version} を使い続けることにしました。`, 'ok');
}

// Asked in a window of its own; 「キャンセル」 has the focus, so Enter does nothing weighty.
function ask(q, from, run) {
  const d = document.createElement('dialog');
  d.className = 'signin-dialog restore-dialog';
  d.setAttribute('aria-labelledby', 'update-question-title');
  d.setAttribute('aria-describedby', 'update-question-lines');
  const form = document.createElement('form');
  form.method = 'dialog';
  const title = Object.assign(document.createElement('h2'), { id: 'update-question-title', textContent: q.title });
  const lines = Object.assign(document.createElement('ul'), { id: 'update-question-lines', className: 'restore-lines' });
  lines.append(...q.lines.map((t) => Object.assign(document.createElement('li'), { textContent: t })));
  const buttons = Object.assign(document.createElement('div'), { className: 'signin-buttons' });
  const yes = Object.assign(document.createElement('button'), { type: 'button', className: q.yes === '戻す' ? 'danger' : 'primary', textContent: q.yes });
  const no = Object.assign(document.createElement('button'), { type: 'button', textContent: 'キャンセル' });
  no.addEventListener('click', () => d.close());
  yes.addEventListener('click', async () => {
    d.close();
    from.disabled = true;
    await run();
    from.disabled = false;
  });
  buttons.append(yes, no);
  form.append(title, lines, buttons);
  d.append(form);
  d.addEventListener('close', () => {
    d.remove();
    if (from.isConnected && !from.hidden) from.focus();
  });
  document.body.append(d);
  d.showModal();
  no.focus();
}
