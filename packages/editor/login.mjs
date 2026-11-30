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
  // No one yet, and the operator put a passphrase on the server: the first admin is made there (§8.4).
  const setup = await call('/setup');
  if (setup.ok === true && setup.open === true) {
    const link = Object.assign(document.createElement('a'), { className: 'link', href: 'setup.html', textContent: '最初の管理者を作る' });
    status('まだ管理者がいません。');
    $('login-status').append(' ', link);
  }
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
