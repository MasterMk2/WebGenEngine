// One's own account (docs/design/standalone.md §5, §10): the second step of signing in (set up with
// an authenticator app, recovery codes), one's password, the sessions one holds, and for admins the
// users: add someone, change a role, set a new password, disable or enable, take off someone's
// second step. The server decides; this page shows its answers, its words included.

import { attestationBody, browserProblem, creationOptions, markSeen, passkeysHere } from './passkey.mjs';
import { qrCode } from './qr.mjs';
import { askBeforeLeaving } from './recovery-core.mjs';
import { inviteMeta, inviteState, sentLine } from './invite-core.mjs';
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
  for (const id of ['password-form', 'second-factor', 'passkeys', 'sessions', 'add-user', 'invite-user', 'invite-result', 'invites', 'add-user-more']) $(id).hidden = true;
  status('users-status', ping.ok === true ? 'このサーバーでは、ログインとユーザーを WebGenEngine の外で管理しています。' : said(ping, 'サーバーに接続できません。'), 'error');
  $('users').hidden = false;
  await new Promise(() => {});
}
const me = ping.account;
showAccount(me);
$('account').hidden = false;
$('own-name').value = me.name;
$('enroll-name').value = me.name;
$('passkey-user').value = me.name;
$('enroll-note').hidden = !enrolling;
$('list-link').hidden = enrolling;
// Just accepted an invitation (docs/design/invites.md §3.3): what comes next, in place of the note above.
if (location.hash === '#welcome') {
  $('welcome-note').textContent = enrolling
    ? 'パスワードを設定しました。このサイトでは 2 段階認証が必須です。下の「2 段階認証」を設定すると、編集画面を使えるようになります。設定が済んだら、パスキーも追加できます（任意）。'
    : 'パスワードを設定しました。パスワードが知られてもログインされにくくなるよう、下の「2 段階認証」の設定をおすすめします。設定が済んだら、パスキーも追加できます（任意）。';
  $('welcome-note').hidden = false;
  $('enroll-note').hidden = true;
}
if (location.hash === '#second-factor' || location.hash === '#welcome') $('second-factor').scrollIntoView();
// One's passkeys as last listed: the password's and the second step's forms say what becomes of them.
let myPasskeys = [];

// ------------------------------------------------------------ the second step (§10)

let state = null;

async function load() {
  const res = await send('/account', undefined, load);
  if (!res.ok) {
    status('second-factor-status', said(res, 'アカウント情報を読み込めませんでした。'), 'error');
    return;
  }
  state = res.secondFactor;
  const s = state;
  $('second-factor-state').textContent = s.on
    ? `設定済みです（${day(s.since)} から）。バックアップコードの残りは ${s.codesLeft} 個です。${s.codesLeft <= 3 ? '残りが少ないため、再発行してください。' : ''}`
    : s.required ? '未設定です。このサイトでは必須です。' : '未設定です。パスワードが知られてもログインされにくくなるよう、設定をおすすめします。';
  // Wrong codes before the last right one: someone may know the password.
  if (s.on && s.missed > 0) status('second-factor-status', `前回のログインまでに、誤った確認コードの入力が ${s.missed} 回ありました。心当たりがなければ、パスワードを変更してください。`, 'error');
  $('second-factor-begin').textContent = s.on ? '再設定（機種変更したとき）' : '設定する';
  $('codes-open').hidden = !s.on;
  $('remove-open').hidden = !s.on || s.required;
  // Moving it to another phone asks for a code of the one in use too.
  for (const el of document.querySelectorAll('.when-on')) el.hidden = !s.on;
  $('enroll-current').required = s.on;
  $('own-code').required = s.on;
  showSessions(res.sessions);
  // Passkeys follow the second step (added on top of it, gone with it).
  await loadPasskeys();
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
    status('second-factor-status', said(res, '設定を開始できませんでした。'), 'error');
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
  status('second-factor-status', state?.on ? 'キャンセルしました。これまでの設定のまま使えます。' : 'キャンセルしました。');
});

$('enroll-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  // Moved to another phone: the passkeys go too unless kept (passkey.md §2.8).
  const keep = !$('enroll-passkeys-row').hidden && $('enroll-keep-passkeys').checked;
  const res = await send('/account/second-factor/confirm', { password: $('enroll-password').value, code: $('enroll-code').value, ...(state?.on ? { current: $('enroll-current').value } : {}), ...(keep ? { keepPasskeys: true } : {}) });
  if (!res.ok) {
    // The new app's code: the server's words for a wrong code speak of backup codes too, which are made only after this.
    status('second-factor-status', res.reason === 'code-failed' ? '確認コードが違います。確認コードは 30 秒ごとに変わるため、アプリにいま表示されている確認コードを入力してください。' : said(res, '有効にできませんでした。もう一度試してください。'), 'error');
    if (res.reason === 'wrong-password') $('enroll-password').select();
    else if (res.reason === 'current-code-failed' || res.reason === 'code-locked') $('enroll-current').select();
    else $('enroll-code').select();
    return;
  }
  closeForms();
  // Set up: the line asking for it at the top goes.
  $('enroll-note').hidden = true;
  status('second-factor-status', `2 段階認証を有効にしました。ほかの画面や端末はログアウトされました。${res.passkeysRemoved ? `登録していたパスキー（${res.passkeysRemoved} 個）も削除しました。` : ''}`, 'ok');
  showCodes(res.codes);
  await load();
});

// Recovery codes, shown once: copied, saved as a file, printed or written down, then closed. Until one
// of those is done (kept), leaving the page asks first: they are never shown again (askBeforeLeaving).
let shown = [];
let kept = false;
function showCodes(codes) {
  shown = codes;
  kept = false;
  $('recovery-codes').replaceChildren(...codes.map((c) => Object.assign(document.createElement('li'), { textContent: c })));
  $('recovery-kept').checked = false;
  $('recovery-done').disabled = true;
  $('second-factor-actions').hidden = true;
  $('recovery').hidden = false;
  $('recovery').scrollIntoView({ block: 'start' });
  $('recovery-copy').focus();
}

const codesText = () => [
  `WebGenEngine のバックアップコード（${location.host}、${me.name}、${day(Date.now())}）`,
  '6 桁の確認コードの代わりに入力します。各コードは 1 回だけ使えます。',
  '',
  ...shown,
  '',
].join('\n');

$('recovery-copy').addEventListener('click', async () => {
  try {
    await navigator.clipboard.writeText(codesText());
    kept = true;
    status('second-factor-status', 'バックアップコードをコピーしました。安全な場所に貼り付けて保存してください。', 'ok');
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
  kept = true;
});

// Printed (standalone.md §10.4): a sheet of their own, filled only while printing and emptied after.
// Nothing goes to an address (the page's address and title, which a browser may print at the page's
// top and bottom, are this page's own, without the codes) nor to the history; the codes are never
// in a page another request could fetch (they came in the answer of a POST, never kept).
const sheet = $('recovery-sheet');
function emptySheet() {
  sheet.replaceChildren();
  document.body.classList.remove('printing-codes');
}
function fillSheet() {
  const title = document.createElement('h1');
  title.textContent = 'WebGenEngine のバックアップコード';
  const about = document.createElement('p');
  about.textContent = `${location.host}、${me.name}、${day(Date.now())} に発行`;
  const how = document.createElement('p');
  how.textContent = '6 桁の確認コードの代わりに入力します。各コードは 1 回だけ使えます。人に見られない場所に保管してください。';
  const list = document.createElement('ol');
  list.append(...shown.map((c) => Object.assign(document.createElement('li'), { textContent: c })));
  sheet.replaceChildren(title, about, how, list);
  document.body.classList.add('printing-codes');
}
$('recovery-print').addEventListener('click', () => {
  fillSheet();
  kept = true;
  window.print();
});
// The browser's own print (Ctrl+P, its menu) while the codes are shown prints the same sheet.
window.addEventListener('beforeprint', () => {
  if (shown.length > 0 && sheet.childElementCount === 0) {
    fillSheet();
    kept = true;
  }
});

// Leaving while the codes are shown and not kept: the browser asks first (the review of #230, low-1).
window.addEventListener('beforeunload', (event) => {
  if (!askBeforeLeaving({ shown: shown.length, kept })) return;
  event.preventDefault();
  event.returnValue = '';
});
// Emptied when the print dialog closes (afterprint; some browsers return from print() before the page
// is printed, so not right after it), else with 閉じる or when the page is left.
window.addEventListener('afterprint', emptySheet);

// Left (another page, the browser's back): the codes go with it, so that the page kept to go back to
// (the back-forward cache) does not show them again. "Shown once" holds there too.
window.addEventListener('pagehide', () => {
  emptySheet();
  if (shown.length === 0) return;
  shown = [];
  $('recovery-codes').replaceChildren();
  $('recovery').hidden = true;
  $('second-factor-actions').hidden = false;
});

$('recovery-kept').addEventListener('change', () => {
  $('recovery-done').disabled = !$('recovery-kept').checked;
  // Ticked as kept (written down): leaving no longer asks.
  if ($('recovery-kept').checked) kept = true;
});

$('recovery-done').addEventListener('click', () => {
  shown = [];
  emptySheet();
  $('recovery-codes').replaceChildren();
  $('recovery').hidden = true;
  $('second-factor-actions').hidden = false;
  if (enrolling) {
    // Set up now: the home opens (editor-ux.md §4.1.1).
    enrolling = false;
    location.replace('home.html');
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
    status('second-factor-status', said(res, '再発行できませんでした。'), 'error');
    $(res.reason === 'wrong-password' ? 'codes-password' : 'codes-current').select();
    return;
  }
  closeForms();
  status('second-factor-status', 'バックアップコードを再発行しました。以前のコードは使えなくなりました。', 'ok');
  showCodes(res.codes);
  await load();
});

$('remove-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const res = await send('/account/second-factor/remove', { password: $('remove-password').value, current: $('remove-current').value });
  if (!res.ok) {
    status('second-factor-status', said(res, '無効にできませんでした。'), 'error');
    $(res.reason === 'wrong-password' ? 'remove-password' : 'remove-current').select();
    return;
  }
  closeForms();
  status('second-factor-status', '2 段階認証を無効にしました。登録したパスキーも削除しました。', 'ok');
  await load();
});

// ------------------------------------------------------------ passkeys (docs/design/passkey.md §5)

// An admin's list of users shows how many passkeys each has, oneself too: drawn again when one's own change.
async function refreshUsers() {
  if (me.can.includes('admin') && !enrolling) await listUsers();
}

async function loadPasskeys() {
  const res = await send('/account/passkeys', undefined, loadPasskeys);
  if (!res.ok) {
    status('passkeys-status', said(res, 'パスキーの一覧を読み込めませんでした。'), 'error');
    return;
  }
  const list = res.passkeys;
  myPasskeys = list;
  $('passkey-list').replaceChildren(...list.map(passkeyRow));
  $('passkey-list').hidden = list.length === 0;
  $('passkeys-recent').hidden = !list.some((p) => p.recent);
  // What the new password and another phone do to them (passkey.md §2.8): listed by name; both take
  // them unless kept, and only those listed here are offered to be kept.
  const names = list.map((p) => `「${p.name}」`).join('');
  $('own-passkeys-row').hidden = list.length === 0;
  $('own-passkeys-text').textContent = `登録済みのパスキー（${list.length} 個：${names}）を残す（残さなければ、パスワードの変更と同時に削除されます）`;
  $('enroll-passkeys-row').hidden = list.length === 0;
  $('enroll-passkeys-text').textContent = `登録済みのパスキー（${list.length} 個：${names}）を残す（残さなければ、再設定と同時に削除されます）`;
  let note = '';
  let canAdd = false;
  if (!res.available) note = res.message ?? 'このサーバーではパスキーを使えません。';
  else if (!passkeysHere()) note = 'このブラウザはパスキーに対応していません。パスキーを使えるブラウザで開いてください。';
  else if (!res.secondFactor) note = '先に 2 段階認証を設定すると、パスキーを追加できます。';
  else if (list.length >= res.limit) note = `上限の ${res.limit} 個に達しています。追加するには、使っていないものを削除してください。`;
  else {
    canAdd = true;
    note = list.length === 0 ? 'まだ登録していません。' : `${list.length} 個登録しています（${res.limit} 個まで）。`;
  }
  $('passkeys-state').textContent = note;
  $('passkey-form').hidden = !canAdd;
  // The device's name as a start: 「Windows の Chrome」.
  if (canAdd && $('passkey-name').value === '') $('passkey-name').value = deviceName(navigator.userAgent) || 'この端末';
}

function passkeyRow(p) {
  const li = document.createElement('li');
  const head = document.createElement('span');
  head.className = 'post-side';
  const used = p.usedAt === null ? '未使用' : `最終使用 ${time(p.usedAt)}`;
  head.append(Object.assign(document.createElement('span'), { className: 'post-title', textContent: p.name }));
  // Added within 7 days: someone else may have added it (passkey.md §2.8).
  if (p.recent) head.append(Object.assign(document.createElement('span'), { className: 'passkey-recent', textContent: '最近追加' }));
  head.append(Object.assign(document.createElement('span'), { className: 'post-meta', textContent: `追加 ${time(p.createdAt)}・${used}${p.here ? '' : '・このアドレスでは使えません'}` }));
  const side = document.createElement('span');
  side.className = 'post-side';
  const remove = Object.assign(document.createElement('button'), { type: 'button', className: 'danger', textContent: '削除' });
  remove.setAttribute('aria-label', `パスキー「${p.name}」を削除`);
  remove.addEventListener('click', async () => {
    if (!window.confirm(`パスキー「${p.name}」を削除しますか？\nこのパスキーではログインできなくなり、ほかの画面や端末はログアウトされます。`)) return;
    const res = await weighty(`/account/passkeys/${p.id}/delete`, {});
    status('passkeys-status', res.ok ? `「${p.name}」を削除しました。端末やパスワード管理ソフトに残ったパスキーも、その設定から削除してください。` : said(res, '削除できませんでした。'), res.ok ? 'ok' : 'error');
    // The other sessions ended: the list of sessions changes too (and an admin's own row in the users).
    if (res.ok) {
      await load();
      await refreshUsers();
    }
  });
  side.append(remove);
  li.append(head, side);
  return li;
}

// The password and a code, given with each passkey added (not the ten minutes of confirming who one is,
// passkey.md §2.8); then the device makes the passkey; then the server checks and keeps it.
$('passkey-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const name = $('passkey-name').value.trim();
  $('passkey-add').disabled = true;
  try {
    status('passkeys-status', '確認しています…');
    const begun = await send('/account/passkeys/begin', { name, password: $('passkey-password').value, current: $('passkey-current').value });
    // A code is used once: another is typed for the next try, whatever happens.
    $('passkey-current').value = '';
    if (!begun.ok) {
      status('passkeys-status', said(begun, 'パスキーを追加できませんでした。'), 'error');
      if (begun.reason === 'passkey-name') $('passkey-name').select();
      else if (begun.reason === 'wrong-password') $('passkey-password').select();
      else $('passkey-current').focus();
      return;
    }
    $('passkey-password').value = '';
    status('passkeys-status', 'ブラウザに表示される案内に従って、指紋認証・顔認証・PIN で確認してください。');
    let credential;
    try {
      credential = await navigator.credentials.create({ publicKey: creationOptions(begun.publicKey) });
    } catch (error) {
      status('passkeys-status', browserProblem(error, 'add'), 'error');
      return;
    }
    const res = await send('/account/passkeys', attestationBody(credential, name));
    if (!res.ok) {
      status('passkeys-status', said(res, 'パスキーを追加できませんでした。'), 'error');
      return;
    }
    $('passkey-name').value = '';
    // Added from this browser: not told of again here at signing in.
    markSeen([res.passkey]);
    status('passkeys-status', `「${res.passkey?.name ?? name}」を追加しました。次からは、ログイン画面の「パスキーでログイン」でログインできます。`, 'ok');
    await loadPasskeys();
    await refreshUsers();
  } finally {
    $('passkey-add').disabled = false;
  }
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
    const end = Object.assign(document.createElement('button'), { type: 'button', className: 'danger', textContent: 'この端末をログアウト' });
    end.setAttribute('aria-label', `${name.textContent}（${time(s.createdAt)} にログイン）をログアウト`);
    end.addEventListener('click', async () => {
      const res = await send(`/account/sessions/${s.id}/end`, {});
      status('sessions-status', res.ok ? `${name.textContent} をログアウトしました。` : said(res, 'ログアウトできませんでした。'), res.ok ? 'ok' : 'error');
      await load();
    });
    side.append(end);
  }
  li.append(head, side);
  return li;
}

$('sessions-end-others').addEventListener('click', async () => {
  if (!window.confirm('この画面以外の、すべての画面と端末をログアウトしますか？\nほかの端末で編集中の内容は、ログインし直すまで保存されません。')) return;
  const res = await send('/account/sessions/end-others', { all: true });
  status('sessions-status', res.ok ? `ほかの ${res.ended} 件をログアウトしました。` : said(res, 'ログアウトできませんでした。'), res.ok ? 'ok' : 'error');
  await load();
});

await load();
// One's e-mail notices (docs/design/mail.md §17): a module of their own, given this page's ways.
if (!enrolling) import('./account-mail.mjs').then((m) => m.start({ me, send, weighty }));

// ------------------------------------------------------------ one's password

$('password-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  if ($('own-new').value !== $('own-again').value) {
    status('password-status', '新しいパスワードが一致しません。同じパスワードを入力してください。', 'error');
    return;
  }
  // One's passkeys go with it unless kept (listed beside the button; passkey.md §2.8). A page opened
  // before one was added sends nothing, and the server takes them all.
  const keepPasskeys = !$('own-passkeys-row').hidden && $('own-keep-passkeys').checked;
  const res = await send('/account/password', { current: $('own-current').value, password: $('own-new').value, ...(state?.on ? { code: $('own-code').value } : {}), ...(keepPasskeys ? { keepPasskeys: true } : {}) });
  if (!res.ok) {
    status('password-status', said(res, '変更できませんでした。もう一度試してください。'), 'error');
    return;
  }
  e.target.reset();
  status('password-status', `パスワードを変更しました。ほかの画面や端末はログアウトされました。${res.passkeysRemoved ? `登録していたパスキー（${res.passkeysRemoved} 個）も削除しました。` : ''}`, 'ok');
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
    const title = Object.assign(document.createElement('h2'), { id: 'reauth-title', textContent: '本人確認' });
    // The server's words end without "。" (as all its messages): one is put between the two sentences.
    const note = Object.assign(document.createElement('p'), { className: 'posts-hint', textContent: `${said(refusal, 'この操作の前に、パスワードをもう一度入力してください。').replace(/。?$/, '。')}確認後 10 分間は、再入力せずに続けられます。` });
    const name = Object.assign(document.createElement('input'), { type: 'text', autocomplete: 'username', value: me.name, hidden: true });
    // "現在のパスワード" as the server says when it is wrong; "あなたの" as it is not the other person's.
    const label = Object.assign(document.createElement('label'), { htmlFor: 'reauth-password', textContent: 'あなたの現在のパスワード' });
    const password = Object.assign(document.createElement('input'), { id: 'reauth-password', type: 'password', autocomplete: 'current-password', required: true });
    const parts = [title, note, name, label, password];
    let code = null;
    if (state?.on) {
      const codeLabel = Object.assign(document.createElement('label'), { htmlFor: 'reauth-code', textContent: '確認コード（認証アプリの 6 桁、またはバックアップコード）' });
      code = Object.assign(document.createElement('input'), { id: 'reauth-code', inputMode: 'numeric', autocomplete: 'one-time-code', spellcheck: false, maxLength: 20, required: true });
      parts.push(codeLabel, code);
    }
    const problem = Object.assign(document.createElement('p'), { className: 'posts-status error' });
    problem.setAttribute('role', 'status');
    const buttons = document.createElement('div');
    buttons.className = 'signin-buttons';
    const ok = Object.assign(document.createElement('button'), { type: 'submit', className: 'primary', textContent: '確認' });
    const cancel = Object.assign(document.createElement('button'), { type: 'button', textContent: 'キャンセル' });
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
        problem.textContent = said(res, '確認できませんでした。もう一度試してください。');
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
  await listInvites();
}

async function listUsers() {
  const res = await send('/users', undefined, listUsers);
  const list = $('user-list');
  if (!res.ok) {
    status('users-status', said(res, 'ユーザー一覧を読み込めませんでした。'), 'error');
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
  state.textContent = `${self ? '自分' : user.disabled ? '無効' : '有効'}・2 段階認証${user.secondFactor ? 'あり' : 'なし'}${user.passkeys ? `・パスキー ${user.passkeys} 個` : ''}`;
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
    status('users-status', res.ok ? `${user.name} を${ROLE_NAMES[user.role]}にしました。` : said(res, '役割を変更できませんでした。'), res.ok ? 'ok' : 'error');
  });
  side.append(role);
  if (!self) {
    const password = Object.assign(document.createElement('input'), { type: 'password', autocomplete: 'new-password', placeholder: '新しいパスワード', minLength: 12 });
    password.setAttribute('aria-label', `${user.name} の新しいパスワード`);
    const reset = Object.assign(document.createElement('button'), { type: 'button', textContent: '再設定' });
    reset.addEventListener('click', async () => {
      const res = await weighty(`/users/${user.name}/password`, { password: password.value });
      if (res.ok) password.value = '';
      status('users-status', res.ok ? `${user.name} のパスワードを再設定しました。本人に直接伝えてください。${res.passkeysRemoved ? `登録されていたパスキー（${res.passkeysRemoved} 個）も削除しました。` : ''}` : said(res, '再設定できませんでした。'), res.ok ? 'ok' : 'error');
      if (res.ok && res.passkeysRemoved) await listUsers();
    });
    side.append(password, reset);
    // Someone's passkeys alone, the second step staying (passkey.md §2.8).
    if (user.passkeys) {
      const keys = Object.assign(document.createElement('button'), { type: 'button', className: 'danger', textContent: 'パスキーを削除' });
      keys.addEventListener('click', async () => {
        if (!window.confirm(`${user.name} のパスキー（${user.passkeys} 個）をすべて削除しますか？\n本人はログアウトされます。パスワードと 2 段階認証でのログインは、そのまま使えます。`)) return;
        const res = await weighty(`/users/${user.name}/passkeys`, { remove: true });
        status('users-status', res.ok ? `${user.name} のパスキー（${res.removed} 個）を削除しました。` : said(res, '削除できませんでした。'), res.ok ? 'ok' : 'error');
        if (res.ok) await listUsers();
      });
      side.append(keys);
    }
    if (user.secondFactor) {
      const off = Object.assign(document.createElement('button'), { type: 'button', textContent: '2 段階認証を無効にする' });
      off.addEventListener('click', async () => {
        if (!window.confirm(`${user.name} の 2 段階認証を無効にしますか？\nスマートフォンとバックアップコードを両方なくしたときに使います。本人はログアウトされ、次のログイン時に設定し直します。登録したパスキーも削除されます。`)) return;
        const res = await weighty(`/users/${user.name}/second-factor`, { reset: true });
        status('users-status', res.ok ? `${user.name} の 2 段階認証を無効にしました。ログインして設定し直すよう、本人に伝えてください。` : said(res, '無効にできませんでした。'), res.ok ? 'ok' : 'error');
        if (res.ok) await listUsers();
      });
      side.append(off);
    }
    const toggle = Object.assign(document.createElement('button'), { type: 'button', textContent: user.disabled ? 'アカウントを有効にする' : 'アカウントを無効にする', className: user.disabled ? '' : 'danger' });
    toggle.addEventListener('click', async () => {
      if (!user.disabled && !window.confirm(`${user.name} を無効にしますか？\nログイン中の画面もすぐに使えなくなります。${user.passkeys ? '登録したパスキーも削除されます。' : ''}`)) return;
      const res = await send(`/users/${user.name}/disabled`, { disabled: !user.disabled });
      status('users-status', res.ok ? `${user.name} を${user.disabled ? '有効' : '無効'}にしました。` : said(res, '変更できませんでした。'), res.ok ? 'ok' : 'error');
      if (res.ok) await listUsers();
    });
    side.append(toggle);
  }
  li.append(head, side);
  return li;
}

// ------------------------------------------------------------ invitations (admins only, docs/design/invites.md §7.1)

async function listInvites() {
  const res = await send('/invites', undefined, listInvites);
  if (!res.ok) {
    status('invite-status', said(res, '招待の一覧を読み込めませんでした。'), 'error');
    return;
  }
  $('invites').hidden = res.invites.length === 0;
  $('invite-list').replaceChildren(...res.invites.map(inviteRow));
}

function inviteRow(invite) {
  const li = document.createElement('li');
  const head = document.createElement('span');
  head.className = 'post-side';
  head.append(
    Object.assign(document.createElement('span'), { className: 'post-title', textContent: invite.name }),
    Object.assign(document.createElement('span'), { className: 'post-meta', textContent: inviteState(invite) }),
    Object.assign(document.createElement('span'), { className: 'post-meta', textContent: inviteMeta(invite) }),
  );
  li.append(head);
  if (invite.state === 'accepted') return li;
  const side = document.createElement('span');
  side.className = 'post-side';
  const again = Object.assign(document.createElement('button'), { type: 'button', textContent: '招待メールを再送信' });
  again.addEventListener('click', async () => {
    again.disabled = true;
    hideLink();
    status('invite-status', '送信しています…');
    showSent(await weighty(`/invites/${invite.name}/resend`, {}), '再送信できませんでした。');
    await listInvites();
  });
  // Taken back: its link stops working at once (a destructive change, apart from the other).
  const back = Object.assign(document.createElement('button'), { type: 'button', className: 'danger', textContent: '招待を取り消す' });
  back.addEventListener('click', async () => {
    if (!window.confirm(`${invite.name} への招待を取り消しますか？\n送信したリンクは、すぐに使えなくなります。`)) return;
    const res = await send(`/invites/${invite.name}/revoke`, {});
    hideLink();
    status('invite-status', res.ok ? `${invite.name} への招待を取り消しました。` : said(res, '取り消せませんでした。'), res.ok ? 'ok' : 'error');
    await listInvites();
  });
  side.append(again, back);
  li.append(side);
  return li;
}

// What sending did: sent, or why not with the link to hand over, shown this once (invites.md §3.5).
function showSent(res, fallback) {
  if (!res.ok) {
    hideLink();
    status('invite-status', said(res, fallback), 'error');
    return false;
  }
  status('invite-status', sentLine(res), res.sent ? 'ok' : 'error');
  if (res.sent || !res.link) {
    hideLink();
  } else {
    $('invite-link').value = res.link;
    $('invite-link-box').hidden = false;
    $('invite-link').focus();
    $('invite-link').select();
  }
  return true;
}

function hideLink() {
  $('invite-link').value = '';
  $('invite-link-box').hidden = true;
}

$('invite-user').addEventListener('submit', async (e) => {
  e.preventDefault();
  // Sending may take seconds (the mail server's answer): said, and not sent twice meanwhile.
  const button = e.target.querySelector('button[type="submit"]');
  button.disabled = true;
  hideLink();
  status('invite-status', '送信しています…');
  const res = await weighty('/invites', { name: $('invite-user-name').value, role: $('invite-user-role').value, address: $('invite-user-address').value });
  button.disabled = false;
  // What was typed stays when it was refused (a name in use, an address of another form).
  if (showSent(res, '招待メールを送信できませんでした。')) e.target.reset();
  await listInvites();
});

$('invite-link-copy').addEventListener('click', async () => {
  try {
    await navigator.clipboard.writeText($('invite-link').value);
    status('invite-status', 'リンクをコピーしました。本人だけに渡してください。この画面を離れると、二度と表示されません。', 'ok');
  } catch {
    $('invite-link').select();
    status('invite-status', 'コピーできませんでした。リンクの欄を選択してコピーしてください。', 'error');
  }
});

// Not kept for the browser's back button either (back-forward cache): the link is shown once.
window.addEventListener('pagehide', hideLink);

$('add-user').addEventListener('submit', async (e) => {
  e.preventDefault();
  const res = await weighty('/users', { name: $('add-name').value, role: $('add-role').value, password: $('add-password').value });
  if (!res.ok) {
    status('users-status', said(res, '追加できませんでした。'), 'error');
    return;
  }
  e.target.reset();
  status('users-status', `${res.user.name} を${ROLE_NAMES[res.user.role]}として追加しました。初期パスワードは本人に直接伝えてください。`, 'ok');
  await listUsers();
});
