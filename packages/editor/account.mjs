// One's own account (docs/design/standalone.md §5, §10): the second step of signing in (set up with
// an authenticator app, recovery codes), one's password, the sessions one holds, and for admins the
// users: add someone, change a role, set a new password, disable or enable, take off someone's
// second step. The server decides; this page shows its answers, its words included.

import { qrCode } from './qr.mjs';
import { call, deviceName, enrollNeeded, goToLogin, loginNeeded, offerSignIn, ROLE_NAMES, said, showAccount, signedOut } from './session.mjs';

const $ = (id) => document.getElementById(id);
const time = (ms) => new Date(ms).toLocaleString('ja-JP', { dateStyle: 'medium', timeStyle: 'short' });
const day = (ms) => new Date(ms).toLocaleDateString('ja-JP', { dateStyle: 'medium' });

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
// Signed in with the password, where the second step is required and not set up yet (§10.3).
let enrolling = enrollNeeded(ping);
if (!enrolling && (ping.ok !== true || !ping.account)) {
  // Behind a front or with router.php there are no accounts here.
  document.querySelector('main').hidden = false;
  for (const id of ['password-form', 'second-factor', 'sessions', 'add-user']) $(id).hidden = true;
  status('users-status', ping.ok === true ? 'このサーバーでは、ログインと利用者は WebGenEngine の外で管理しています。' : said(ping, 'サーバーにつながりません。'), 'error');
  $('users').hidden = false;
  await new Promise(() => {});
}
const me = ping.account;
showAccount(me);
$('account').hidden = false;
$('own-name').value = me.name;
$('enroll-name').value = me.name;
$('enroll-note').hidden = !enrolling;
$('list-link').hidden = enrolling;
if (location.hash === '#second-factor') $('second-factor').scrollIntoView();

// ------------------------------------------------------------ the second step (§10)

let state = null;

async function load() {
  const res = await send('/account', undefined, load);
  if (!res.ok) {
    status('second-factor-status', said(res, 'アカウントの情報を読めませんでした。'), 'error');
    return;
  }
  state = res.secondFactor;
  const s = state;
  $('second-factor-state').textContent = s.on
    ? `設定済みです（${day(s.since)} から）。予備のコードは残り ${s.codesLeft} 個です。${s.codesLeft <= 3 ? '少なくなったので、作り直してください。' : ''}`
    : s.required ? 'まだ設定していません。このサイトでは必須です。' : 'まだ設定していません。';
  // Wrong codes before the last right one: someone may know the password.
  if (s.on && s.missed > 0) status('second-factor-status', `前回ログインするまでに、コードの間違いが ${s.missed} 回ありました。心当たりが無ければ、パスワードを変えてください。`, 'error');
  $('second-factor-begin').textContent = s.on ? '設定し直す（スマートフォンを替えたとき）' : '設定する';
  $('codes-open').hidden = !s.on;
  $('remove-open').hidden = !s.on || s.required;
  // Moving it to another phone asks for a code of the one in use too.
  for (const el of document.querySelectorAll('.when-on')) el.hidden = !s.on;
  $('enroll-current').required = s.on;
  $('own-code').required = s.on;
  showSessions(res.sessions);
}

// The QR code for the app, drawn as SVG: dark modules on white whatever the page's colours (readers need it).
function drawQr(box, text) {
  const q = qrCode(text);
  const quiet = 4;
  const n = q.size + quiet * 2;
  const ns = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(ns, 'svg');
  svg.setAttribute('viewBox', `0 0 ${n} ${n}`);
  svg.setAttribute('width', String(n * 4));
  svg.setAttribute('height', String(n * 4));
  svg.setAttribute('shape-rendering', 'crispEdges');
  svg.setAttribute('aria-hidden', 'true');
  const ground = document.createElementNS(ns, 'rect');
  ground.setAttribute('width', String(n));
  ground.setAttribute('height', String(n));
  ground.setAttribute('fill', '#fff');
  let d = '';
  for (let y = 0; y < q.size; y++) for (let x = 0; x < q.size; x++) if (q.modules[y][x]) d += `M${x + quiet} ${y + quiet}h1v1h-1z`;
  const dark = document.createElementNS(ns, 'path');
  dark.setAttribute('d', d);
  dark.setAttribute('fill', '#000');
  svg.append(ground, dark);
  box.replaceChildren(svg);
}

function closeForms() {
  for (const id of ['enroll-form', 'codes-form', 'remove-form']) {
    $(id).hidden = true;
    $(id).reset();
  }
  $('enroll-qr').replaceChildren();
  $('enroll-key').textContent = '';
  $('second-factor-actions').hidden = false;
}

$('second-factor-begin').addEventListener('click', async () => {
  closeForms();
  const res = await send('/account/second-factor/begin', {});
  if (!res.ok) {
    status('second-factor-status', said(res, '設定をはじめられませんでした。'), 'error');
    return;
  }
  status('second-factor-status', '');
  drawQr($('enroll-qr'), res.uri);
  $('enroll-key').textContent = res.secret.match(/.{1,4}/g).join(' ');
  $('enroll-open').href = res.uri;
  $('second-factor-actions').hidden = true;
  $('enroll-form').hidden = false;
  $('enroll-form').scrollIntoView({ block: 'start' });
});

$('enroll-cancel').addEventListener('click', () => {
  closeForms();
  status('second-factor-status', state?.on ? 'やめました。いままでの設定のまま使えます。' : 'やめました。');
});

$('enroll-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const res = await send('/account/second-factor/confirm', { password: $('enroll-password').value, code: $('enroll-code').value, ...(state?.on ? { current: $('enroll-current').value } : {}) });
  if (!res.ok) {
    status('second-factor-status', said(res, '有効にできませんでした。もう一度試してください。'), 'error');
    if (res.reason === 'wrong-password') $('enroll-password').select();
    else if (res.reason === 'current-code-failed' || res.reason === 'code-locked') $('enroll-current').select();
    else $('enroll-code').select();
    return;
  }
  closeForms();
  status('second-factor-status', '2 段階認証を有効にしました。ほかの画面や端末のログインは終わりました。', 'ok');
  showCodes(res.codes);
  await load();
});

// Recovery codes, shown once: copied, saved as a file, or written down, then closed.
let shown = [];
function showCodes(codes) {
  shown = codes;
  $('recovery-codes').replaceChildren(...codes.map((c) => Object.assign(document.createElement('li'), { textContent: c })));
  $('recovery-kept').checked = false;
  $('recovery-done').disabled = true;
  $('second-factor-actions').hidden = true;
  $('recovery').hidden = false;
  $('recovery').scrollIntoView({ block: 'start' });
  $('recovery-copy').focus();
}

const codesText = () => [
  `WebGenEngine の予備のコード（${location.host}、${me.name}、${day(Date.now())}）`,
  '6 桁の数字の代わりに入れます。1 つにつき 1 回だけ使えます。',
  '',
  ...shown,
  '',
].join('\n');

$('recovery-copy').addEventListener('click', async () => {
  try {
    await navigator.clipboard.writeText(codesText());
    status('second-factor-status', '予備のコードをコピーしました。安全な場所に貼り付けて保存してください。', 'ok');
  } catch {
    status('second-factor-status', 'コピーできませんでした。書き写すか、「ファイルに保存」を使ってください。', 'error');
  }
});

$('recovery-save').addEventListener('click', () => {
  const url = URL.createObjectURL(new Blob([codesText()], { type: 'text/plain;charset=utf-8' }));
  const a = Object.assign(document.createElement('a'), { href: url, download: `webgenengine-recovery-codes-${me.name}.txt` });
  document.body.append(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
});

$('recovery-kept').addEventListener('change', () => {
  $('recovery-done').disabled = !$('recovery-kept').checked;
});

$('recovery-done').addEventListener('click', () => {
  shown = [];
  $('recovery-codes').replaceChildren();
  $('recovery').hidden = true;
  $('second-factor-actions').hidden = false;
  if (enrolling) {
    // Set up now: the editor opens.
    enrolling = false;
    location.replace('index.html');
  }
});

$('codes-open').addEventListener('click', () => {
  closeForms();
  $('codes-form').hidden = false;
  $('codes-password').focus();
});
$('remove-open').addEventListener('click', () => {
  closeForms();
  $('remove-form').hidden = false;
  $('remove-password').focus();
});
for (const button of document.querySelectorAll('[data-cancel]')) button.addEventListener('click', closeForms);

$('codes-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const res = await send('/account/second-factor/recovery-codes', { password: $('codes-password').value, current: $('codes-current').value });
  if (!res.ok) {
    status('second-factor-status', said(res, '作り直せませんでした。'), 'error');
    $(res.reason === 'wrong-password' ? 'codes-password' : 'codes-current').select();
    return;
  }
  closeForms();
  status('second-factor-status', '予備のコードを作り直しました。前のコードはもう使えません。', 'ok');
  showCodes(res.codes);
  await load();
});

$('remove-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const res = await send('/account/second-factor/remove', { password: $('remove-password').value, current: $('remove-current').value });
  if (!res.ok) {
    status('second-factor-status', said(res, '外せませんでした。'), 'error');
    $(res.reason === 'wrong-password' ? 'remove-password' : 'remove-current').select();
    return;
  }
  closeForms();
  status('second-factor-status', '2 段階認証を外しました。', 'ok');
  await load();
});

// ------------------------------------------------------------ one's sessions (§10.5)

function showSessions(list) {
  $('session-list').replaceChildren(...list.map(sessionRow));
  $('sessions-end-others').hidden = !list.some((s) => !s.current);
}

function sessionRow(s) {
  const li = document.createElement('li');
  const head = document.createElement('span');
  head.className = 'post-side';
  const name = Object.assign(document.createElement('span'), { className: 'post-title', textContent: deviceName(s.agent) || '不明な端末' });
  const meta = Object.assign(document.createElement('span'), { className: 'post-meta', textContent: `ログイン ${time(s.createdAt)}・最後の操作 ${time(s.seenAt)}` });
  head.append(name, meta);
  const side = document.createElement('span');
  side.className = 'post-side';
  if (s.current) {
    side.append(Object.assign(document.createElement('span'), { className: 'post-meta', textContent: 'この画面' }));
  } else {
    const end = Object.assign(document.createElement('button'), { type: 'button', className: 'danger', textContent: 'ログアウトさせる' });
    end.setAttribute('aria-label', `${name.textContent}（${time(s.createdAt)} にログイン）をログアウトさせる`);
    end.addEventListener('click', async () => {
      const res = await send(`/account/sessions/${s.id}/end`, {});
      status('sessions-status', res.ok ? `${name.textContent} をログアウトさせました。` : said(res, 'ログアウトさせられませんでした。'), res.ok ? 'ok' : 'error');
      await load();
    });
    side.append(end);
  }
  li.append(head, side);
  return li;
}

$('sessions-end-others').addEventListener('click', async () => {
  if (!window.confirm('この画面のほかの、すべての画面と端末をログアウトさせますか？\nほかの端末で書きかけのものは、ログインし直すまで保存されません。')) return;
  const res = await send('/account/sessions/end-others', { all: true });
  status('sessions-status', res.ok ? `ほかの ${res.ended} か所をログアウトさせました。` : said(res, 'ログアウトさせられませんでした。'), res.ok ? 'ok' : 'error');
  await load();
});

await load();

// ------------------------------------------------------------ one's password

$('password-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  if ($('own-new').value !== $('own-again').value) {
    status('password-status', '新しいパスワードが 2 つで違います。同じものを入れてください。', 'error');
    return;
  }
  const res = await send('/account/password', { current: $('own-current').value, password: $('own-new').value, ...(state?.on ? { code: $('own-code').value } : {}) });
  if (!res.ok) {
    status('password-status', said(res, '変えられませんでした。もう一度試してください。'), 'error');
    return;
  }
  e.target.reset();
  status('password-status', 'パスワードを変えました。ほかの画面や端末では、ログインし直しになります。', 'ok');
  await load();
});

// ------------------------------------------------------------ the users (admins only)

// Making someone, making an admin, setting someone's password and taking off someone's second step
// ask the admin to confirm who they are first (403 reauth, standalone.md §10.6): a window asks for
// the password (and a code of the second step), then the change is sent again.
async function weighty(path, body) {
  const res = await send(path, body);
  if (res.reason !== 'reauth') return res;
  return (await reauth(res)) ? send(path, body) : res;
}

function reauth(refusal) {
  return new Promise((resolve) => {
    const d = document.createElement('dialog');
    d.className = 'signin-dialog';
    d.setAttribute('aria-labelledby', 'reauth-title');
    const form = document.createElement('form');
    form.method = 'dialog';
    const title = Object.assign(document.createElement('h2'), { id: 'reauth-title', textContent: 'あなたであることを確かめます' });
    const note = Object.assign(document.createElement('p'), { className: 'posts-hint', textContent: said(refusal, 'この操作の前に、パスワードをもう一度確かめます。') + ' 確かめてから 10 分間は、聞かずに続けられます。' });
    const name = Object.assign(document.createElement('input'), { type: 'text', autocomplete: 'username', value: me.name, hidden: true });
    const label = Object.assign(document.createElement('label'), { htmlFor: 'reauth-password', textContent: 'あなたのパスワード' });
    const password = Object.assign(document.createElement('input'), { id: 'reauth-password', type: 'password', autocomplete: 'current-password', required: true });
    const parts = [title, note, name, label, password];
    let code = null;
    if (state?.on) {
      const codeLabel = Object.assign(document.createElement('label'), { htmlFor: 'reauth-code', textContent: '2 段階認証のコード（アプリの 6 桁、または予備のコード）' });
      code = Object.assign(document.createElement('input'), { id: 'reauth-code', inputMode: 'numeric', autocomplete: 'one-time-code', spellcheck: false, maxLength: 20, required: true });
      parts.push(codeLabel, code);
    }
    const problem = Object.assign(document.createElement('p'), { className: 'posts-status error' });
    problem.setAttribute('role', 'status');
    const buttons = document.createElement('div');
    buttons.className = 'signin-buttons';
    const ok = Object.assign(document.createElement('button'), { type: 'submit', className: 'primary', textContent: '確かめる' });
    const cancel = Object.assign(document.createElement('button'), { type: 'button', textContent: 'やめる' });
    buttons.append(ok, cancel);
    form.append(...parts, problem, buttons);
    d.append(form);
    let done = false;
    cancel.addEventListener('click', () => d.close());
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      ok.disabled = true;
      const res = await send('/account/reauth', { password: password.value, ...(code ? { current: code.value } : {}) });
      ok.disabled = false;
      if (!res.ok) {
        problem.textContent = said(res, '確かめられませんでした。もう一度試してください。');
        (res.reason === 'wrong-password' || !code ? password : code).select();
        return;
      }
      done = true;
      d.close();
    });
    d.addEventListener('close', () => {
      d.remove();
      resolve(done);
    });
    document.body.append(d);
    d.showModal();
    password.focus();
  });
}

const admin = me.can.includes('admin');
if (admin && !enrolling) {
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
  state.textContent = `${self ? '自分' : user.disabled ? '無効' : '有効'}・2 段階認証${user.secondFactor ? 'あり' : 'なし'}`;
  const head = document.createElement('span');
  head.className = 'post-side';
  head.append(name, state);

  const side = document.createElement('span');
  side.className = 'post-side';
  const role = document.createElement('select');
  role.setAttribute('aria-label', `${user.name} の役割`);
  for (const [value, label] of Object.entries(ROLE_NAMES)) role.append(new Option(label, value, false, value === user.role));
  role.addEventListener('change', async () => {
    const res = await weighty(`/users/${user.name}/role`, { role: role.value });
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
      const res = await weighty(`/users/${user.name}/password`, { password: password.value });
      if (res.ok) password.value = '';
      status('users-status', res.ok ? `${user.name} のパスワードを再設定しました。本人に直接伝えてください。` : said(res, '再設定できませんでした。'), res.ok ? 'ok' : 'error');
    });
    side.append(password, reset);
    if (user.secondFactor) {
      const off = Object.assign(document.createElement('button'), { type: 'button', textContent: '2 段階認証を外す' });
      off.addEventListener('click', async () => {
        if (!window.confirm(`${user.name} の 2 段階認証を外しますか？\nスマートフォンと予備のコードを両方無くしたときに使います。本人のログインは終わり、次のログインで設定し直します。`)) return;
        const res = await weighty(`/users/${user.name}/second-factor`, { reset: true });
        status('users-status', res.ok ? `${user.name} の 2 段階認証を外しました。本人に、ログインして設定し直すよう伝えてください。` : said(res, '外せませんでした。'), res.ok ? 'ok' : 'error');
        if (res.ok) await listUsers();
      });
      side.append(off);
    }
    const toggle = Object.assign(document.createElement('button'), { type: 'button', textContent: user.disabled ? '有効にする' : '無効にする', className: user.disabled ? '' : 'danger' });
    toggle.addEventListener('click', async () => {
      if (!user.disabled && !window.confirm(`${user.name} を無効にしますか？\nログイン中の画面もすぐに使えなくなります。`)) return;
      const res = await send(`/users/${user.name}/disabled`, { disabled: !user.disabled });
      status('users-status', res.ok ? `${user.name} を${user.disabled ? '有効' : '無効'}にしました。` : said(res, '変えられませんでした。'), res.ok ? 'ok' : 'error');
      if (res.ok) await listUsers();
    });
    side.append(toggle);
  }
  li.append(head, side);
  return li;
}

$('add-user').addEventListener('submit', async (e) => {
  e.preventDefault();
  const res = await weighty('/users', { name: $('add-name').value, role: $('add-role').value, password: $('add-password').value });
  if (!res.ok) {
    status('users-status', said(res, '足せませんでした。'), 'error');
    return;
  }
  e.target.reset();
  status('users-status', `${res.user.name} を${ROLE_NAMES[res.user.role]}として足しました。最初のパスワードは本人に直接伝えてください。`, 'ok');
  await listUsers();
});
