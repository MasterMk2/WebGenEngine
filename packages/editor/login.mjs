// The sign-in page (docs/design/standalone.md §5). It comes back to the page that sent people here
// (#next=), one of the editor's own pages only.

import { call, loginNeeded, nextPage, said } from './session.mjs';

const $ = (id) => document.getElementById(id);
const next = nextPage(location.hash);
const form = $('login-form');

function status(text, kind = '') {
  $('login-status').textContent = text;
  $('login-status').className = `posts-status ${kind}`;
}

const ping = await call('/ping');
if (ping.ok === true) {
  // Signed in already, or a server without accounts (behind a front, or router.php): nothing to do here.
  location.replace(next);
} else if (!loginNeeded(ping)) {
  status(said(ping, 'サーバーにつながりません。しばらくしてから開き直してください。'), 'error');
} else {
  $('login-name').focus();
}

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  $('login-submit').disabled = true;
  status('確かめています…');
  const res = await call('/login', { name: $('login-name').value, password: $('login-password').value });
  if (res.ok) {
    status('ログインしました', 'ok');
    location.replace(next);
    return;
  }
  $('login-submit').disabled = false;
  status(said(res, 'ログインできませんでした。もう一度試してください。'), 'error');
  $('login-password').value = '';
  $('login-password').focus();
});
