// The updates' part of the admins' page 「バックアップと定期実行」 (docs/design/updates.md §9): the
// version running and the newest known, 「今すぐ確認」, 「今すぐ更新」 (cron switches at its next run)
// and 「前のバージョンに戻す」 (at once), each weighty change asked in a window first and confirmed
// with the password (reauth.mjs), and the history. Shown only where the server has the updates (a
// rental server's kit); elsewhere the section stays hidden.

import { impactNote } from './admin-dom.mjs';
import { call, offerSignIn, said, signedOut } from './session.mjs';
import { weighty } from './reauth.mjs';
import { monthWords } from './operations-core.mjs';
import { applyQuestion, eventWords, keepQuestion, policyWords, reasonWords, rollbackQuestion, statusWords } from './updates-core.mjs';
import { words } from './words.mjs';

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
      show('updates-state', said(res, words('updates.load-err')), 'error');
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
  const state = statusWords(s);
  show('updates-state', state.text, state.kind);
  $('update-check').hidden = !state.buttons.check;
  $('update-apply').hidden = !state.buttons.apply;
  $('update-apply').textContent = s.latest?.version ? words('updates.apply-ver', { ver: s.latest.version }) : words('updates.apply');
  $('update-rollback').hidden = !state.buttons.rollback;
  $('update-keep').hidden = !state.buttons.keep;
  if (s.previous) $('update-rollback').textContent = words('updates.rollback-ver', { ver: s.previous.version });
  $('updates-policy').textContent = policyWords(s.policy);
  const list = $('update-list');
  const rows = (s.history ?? []).slice(0, 10).map((h) => {
    const li = document.createElement('li');
    const when = Object.assign(document.createElement('span'), { className: 'post-meta', textContent: whenWords(h.at) });
    const what = Object.assign(document.createElement('span'), { className: 'post-title', textContent: eventWords(h) });
    li.append(what, when);
    return li;
  });
  list.replaceChildren(...(rows.length > 0 ? rows : [Object.assign(document.createElement('li'), { className: 'empty', textContent: words('updates.history.empty') })]));
  // While cron is to switch, or the new version is on trial: look again now and then.
  clearTimeout(polling);
  if (s.state === 'applying' || s.state === 'trial') polling = setTimeout(reload, POLL_MS);
}

// The browser's local time: 12月11日 9:05 (Dec 11, 9:05).
function whenWords(ms) {
  const d = new Date(ms);
  return words('updates.hist.when', { month: monthWords(d.getMonth() + 1), day: d.getDate(), hour: d.getHours(), minute: String(d.getMinutes()).padStart(2, '0') });
}

async function reload() {
  const res = await call('/updates');
  if (res.ok) render(res);
}

async function check() {
  $('update-check').disabled = true;
  show('updates-status', words('updates.checking'));
  const res = await call('/updates/check', {});
  $('update-check').disabled = false;
  if (res.state) render(res);
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(check);
    show('updates-status', res.reason ? reasonWords(res.reason, res) : said(res, words('updates.check-err')), 'error');
    return;
  }
  show('updates-status', res.newer ? words('updates.found', { ver: res.latest.version }) : words('updates.check-ok'), 'ok');
}

async function apply() {
  const res = await weighty('/updates/apply', { version: current.latest?.version });
  if (res.state) render(res);
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    show('updates-status', res.reason && res.reason !== 'reauth' ? reasonWords(res.reason, res) : said(res, words('updates.apply-err')), 'error');
    return;
  }
  show('updates-status', words('updates.apply-ok', { ver: current.latest?.version }), 'ok');
}

async function rollback() {
  const res = await weighty('/updates/rollback', { version: current.version });
  if (!res.ok) {
    if (res.state) render(res);
    if (signedOut(res)) offerSignIn();
    show('updates-status', res.reason && res.reason !== 'reauth' ? reasonWords(res.reason, res) : said(res, words('updates.rb-err')), 'error');
    return;
  }
  // The next request is the version before's own: read again from it.
  await reload();
  show('updates-status', words('updates.rb-ok', { ver: res.to }), 'ok');
}

// A version stuck on trial (failed its check, may not go back) kept by the admin's choice.
async function keep() {
  const res = await weighty('/updates/keep', { version: current.version });
  if (res.state) render(res);
  if (!res.ok) {
    if (signedOut(res)) offerSignIn();
    show('updates-status', res.reason && res.reason !== 'reauth' ? reasonWords(res.reason, res) : said(res, words('updates.keep-err')), 'error');
    return;
  }
  show('updates-status', words('updates.keep-ok', { ver: current.version }), 'ok');
}

// Asked in a window of its own; 「キャンセル」 has the focus, so Enter does nothing weighty.
function ask(q, from, run) {
  const d = document.createElement('dialog');
  d.className = 'signin-dialog restore-dialog';
  d.setAttribute('aria-labelledby', 'update-question-title');
  d.setAttribute('aria-describedby', q.impact ? 'update-question-impact update-question-lines' : 'update-question-lines');
  const form = document.createElement('form');
  form.method = 'dialog';
  const title = Object.assign(document.createElement('h2'), { id: 'update-question-title', textContent: q.title });
  const lines = Object.assign(document.createElement('ul'), { id: 'update-question-lines', className: 'restore-lines' });
  lines.append(...q.lines.map((t) => Object.assign(document.createElement('li'), { textContent: t })));
  const buttons = Object.assign(document.createElement('div'), { className: 'signin-buttons' });
  const yes = Object.assign(document.createElement('button'), { type: 'button', className: q.danger ? 'danger' : 'primary', textContent: q.yes });
  const no = Object.assign(document.createElement('button'), { type: 'button', textContent: words('common.cancel') });
  no.addEventListener('click', () => d.close());
  yes.addEventListener('click', async () => {
    d.close();
    from.disabled = true;
    await run();
    from.disabled = false;
  });
  buttons.append(yes, no);
  form.append(title, ...(q.impact ? [impactNote(q.impact, 'update-question-impact')] : []), lines, buttons);
  d.append(form);
  d.addEventListener('close', () => {
    d.remove();
    if (from.isConnected && !from.hidden) from.focus();
  });
  document.body.append(d);
  d.showModal();
  no.focus();
}
