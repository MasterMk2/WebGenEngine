// Accepting an invitation (docs/design/invites.md §3.3, §7.2): the link's token, read from the
// address and taken out of it at once, says who the invitation is for; the person chooses their
// password, and is signed in. Opening the page uses nothing: only sending the password does.

import { inviteSummary, passwordNote, tokenFrom } from './invite-core.mjs';
import { call, said } from './session.mjs';

const $ = (id) => document.getElementById(id);
const form = $('invite-form');
// Read once, then gone from the address bar and the history (§3.2): a reload asks for the link again.
const token = tokenFrom(location.hash);
if (location.hash !== '') history.replaceState(null, '', location.pathname);
// A link opened in this same tab changes only the part after "#": read the page again for it.
window.addEventListener('hashchange', () => location.reload());

function status(text, kind = '') {
  $('invite-status').textContent = text;
  $('invite-status').className = `posts-status ${kind}`;
}

function cannot(text) {
  $('invite-summary').textContent = text;
  $('invite-fields').hidden = true;
  $('invite-login').hidden = false;
}

// Before anything is asked of the server: a form sent meanwhile would otherwise go to the page itself.
let ready = false;
form.addEventListener('submit', async (e) => {
  e.preventDefault();
  if (!ready) return;
  const password = $('invite-password').value;
  const note = passwordNote(password, $('invite-again').value);
  if (note !== '') {
    error(note, [...password].length < 12 ? 'invite-password' : 'invite-again');
    return;
  }
  error('', null);
  $('invite-submit').disabled = true;
  status('設定しています…');
  const res = await call('/invites/accept', { token, password });
  if (res.ok) {
    status('パスワードを設定しました。アカウントの画面に移ります。', 'ok');
    location.replace('account.html#welcome');
    return;
  }
  $('invite-submit').disabled = false;
  status('');
  if (/^password-/.test(res.reason ?? '')) {
    error(said(res, 'このパスワードは使えません。'), 'invite-password');
    return;
  }
  if (res.reason === 'invite-invalid' || res.reason === 'invite-expired' || res.reason === 'exists') {
    cannot(said(res, 'この招待のリンクは使えません。'));
    return;
  }
  status(said(res, 'パスワードを設定できませんでした。もう一度試してください。'), 'error');
});

// The mistake under the fields, the field marked and focused; what was typed stays.
function error(text, id) {
  $('invite-error').textContent = text;
  for (const f of ['invite-password', 'invite-again']) $(f).toggleAttribute('aria-invalid', f === id);
  if (id) $(id).focus();
}

if (token === null) {
  cannot('招待のリンクが正しくありません。招待メールのリンクをもう一度開いてください（このページを再読み込みしたときも同じです）。');
} else {
  const check = await call('/invites/check', { token });
  if (!check.ok) {
    cannot(said(check, '招待を確認できませんでした。しばらくしてから、招待メールのリンクをもう一度開いてください。'));
  } else {
    $('invite-summary').textContent = inviteSummary(check);
    $('invite-name').value = check.name;
    $('invite-second').hidden = check.secondFactor !== 'required';
    $('invite-fields').hidden = false;
    ready = true;
    $('invite-password').focus();
  }
}
