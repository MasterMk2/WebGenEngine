// One's own password, and for admins the users (docs/design/standalone.md §5): add someone,
// change a role, set a new password, disable or enable. The server decides; this page shows its
// answers, its words included.

import { call, goToLogin, loginNeeded, offerSignIn, ROLE_NAMES, said, showAccount, signedOut } from './session.mjs';

const $ = (id) => document.getElementById(id);

function status(id, text, kind = '') {
  $(id).textContent = text;
  $(id).className = `posts-status ${kind}`;
}

// A refusal because the session is over offers to sign in again, then runs `retry`.
async function send(path, body, retry) {
  const res = await call(path, body);
  if (signedOut(res)) offerSignIn(retry);
  return res;
}

const ping = await call('/ping');
if (loginNeeded(ping)) await goToLogin();
if (ping.ok !== true || !ping.account) {
  // Behind a front or with router.php there are no accounts here.
  document.querySelector('main').hidden = false;
  $('password-form').hidden = true;
  status('users-status', ping.ok === true ? 'このサーバーでは、ログインと利用者は WebGenEngine の外で管理しています。' : said(ping, 'サーバーにつながりません。'), 'error');
  $('users').hidden = false;
  $('add-user').hidden = true;
  await new Promise(() => {});
}
const me = ping.account;
showAccount(me);
$('account').hidden = false;
$('own-name').value = me.name;

$('password-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  if ($('own-new').value !== $('own-again').value) {
    status('password-status', '新しいパスワードが 2 つで違います。同じものを入れてください。', 'error');
    return;
  }
  const res = await send('/account/password', { current: $('own-current').value, password: $('own-new').value });
  if (!res.ok) {
    status('password-status', said(res, '変えられませんでした。もう一度試してください。'), 'error');
    return;
  }
  e.target.reset();
  status('password-status', 'パスワードを変えました。ほかの画面や端末では、ログインし直しになります。', 'ok');
});

// ------------------------------------------------------------ the users (admins only)

const admin = me.can.includes('admin');
if (admin) {
  $('users').hidden = false;
  await listUsers();
}

async function listUsers() {
  const res = await send('/users', undefined, listUsers);
  const list = $('user-list');
  if (!res.ok) {
    status('users-status', said(res, '利用者の一覧を読めませんでした。'), 'error');
    return;
  }
  list.replaceChildren(...res.users.map(userRow));
}

function userRow(user) {
  const li = document.createElement('li');
  const self = user.name === me.name;
  const name = document.createElement('span');
  name.className = 'post-title';
  name.textContent = user.name;
  const state = document.createElement('span');
  state.className = 'post-meta';
  state.textContent = self ? '自分' : user.disabled ? '無効' : '有効';
  const head = document.createElement('span');
  head.className = 'post-side';
  head.append(name, state);

  const side = document.createElement('span');
  side.className = 'post-side';
  const role = document.createElement('select');
  role.setAttribute('aria-label', `${user.name} の役割`);
  for (const [value, label] of Object.entries(ROLE_NAMES)) role.append(new Option(label, value, false, value === user.role));
  role.addEventListener('change', async () => {
    const res = await send(`/users/${user.name}/role`, { role: role.value });
    if (!res.ok) role.value = user.role;
    else user.role = role.value;
    status('users-status', res.ok ? `${user.name} を${ROLE_NAMES[user.role]}にしました。` : said(res, '役割を変えられませんでした。'), res.ok ? 'ok' : 'error');
  });
  side.append(role);
  if (!self) {
    const password = Object.assign(document.createElement('input'), { type: 'password', autocomplete: 'new-password', placeholder: '新しいパスワード', minLength: 12 });
    password.setAttribute('aria-label', `${user.name} の新しいパスワード`);
    const reset = Object.assign(document.createElement('button'), { type: 'button', textContent: '再設定' });
    reset.addEventListener('click', async () => {
      const res = await send(`/users/${user.name}/password`, { password: password.value });
      if (res.ok) password.value = '';
      status('users-status', res.ok ? `${user.name} のパスワードを再設定しました。本人に直接伝えてください。` : said(res, '再設定できませんでした。'), res.ok ? 'ok' : 'error');
    });
    const toggle = Object.assign(document.createElement('button'), { type: 'button', textContent: user.disabled ? '有効にする' : '無効にする', className: user.disabled ? '' : 'danger' });
    toggle.addEventListener('click', async () => {
      if (!user.disabled && !window.confirm(`${user.name} を無効にしますか？\nログイン中の画面もすぐに使えなくなります。`)) return;
      const res = await send(`/users/${user.name}/disabled`, { disabled: !user.disabled });
      status('users-status', res.ok ? `${user.name} を${user.disabled ? '有効' : '無効'}にしました。` : said(res, '変えられませんでした。'), res.ok ? 'ok' : 'error');
      if (res.ok) await listUsers();
    });
    side.append(password, reset, toggle);
  }
  li.append(head, side);
  return li;
}

$('add-user').addEventListener('submit', async (e) => {
  e.preventDefault();
  const res = await send('/users', { name: $('add-name').value, role: $('add-role').value, password: $('add-password').value });
  if (!res.ok) {
    status('users-status', said(res, '足せませんでした。'), 'error');
    return;
  }
  e.target.reset();
  status('users-status', `${res.user.name} を${ROLE_NAMES[res.user.role]}として足しました。最初のパスワードは本人に直接伝えてください。`, 'ok');
  await listUsers();
});
