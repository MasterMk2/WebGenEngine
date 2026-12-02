// Signing in, when the server keeps accounts of its own (packages/server/Standalone.php,
// docs/design/standalone.md §5). Behind a front, or with router.php, /api/ping says nothing of
// this and none of it shows: the pages work as before.

export const ROLE_NAMES = { admin: '管理者', editor: '編集者', writer: '書き手' };
// Where the sign-in page may go after: the editor's own pages only, never another site.
const PAGES = /^(?:index|posts|account|inquiries)\.html(?:#[A-Za-z0-9=._%-]*)?$/;
const headers = { 'content-type': 'application/json', 'x-wge-request': '1' };

// The account signed in, once ping has said who (null: no accounts here, or not yet known).
let account = null;

/** The save API's answer, or a refusal in the same form (network, or a page that is not the API's). */
export async function call(path, body) {
  try {
    const res = await fetch(`../api${path}`, body === undefined ? { cache: 'no-store' } : { method: 'POST', cache: 'no-store', headers, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    return data?.wge === 1 ? data : { ok: false, reason: 'blocked' };
  } catch {
    return { ok: false, reason: 'network' };
  }
}

/** The words for a refusal: the server's own, else a fallback. */
export function said(res, fallback) {
  if (typeof res?.message === 'string' && res.message !== '') return res.message;
  if (res?.reason === 'network') return 'サーバーにつながりませんでした。つながってから、もう一度試してください。';
  if (res?.reason === 'blocked') return 'サーバーが受け付けませんでした。サーバーの防御機能（WAF）が止めた可能性があります。';
  return fallback;
}

/** Whether /api/ping asks to sign in first (Standalone.php's answer before signing in). */
export function loginNeeded(ping) {
  return ping?.wge === 1 && ping.ok === false && ping.reason === 'unauthenticated' && ping.login === true;
}

/** Goes to the sign-in page, which comes back to this page after. Never resolves. */
export function goToLogin() {
  const here = (location.pathname.split('/').pop() || 'index.html') + location.hash;
  location.replace(`login.html#next=${encodeURIComponent(here)}`);
  return new Promise(() => {});
}

/** Where to go once signed in, from the sign-in page's #next=. */
export function nextPage(hash) {
  let next = '';
  try {
    next = decodeURIComponent(/^#next=(.*)$/.exec(hash)?.[1] ?? '');
  } catch {
    // A broken escape: the editor's first page.
  }
  return PAGES.test(next) ? next : 'index.html';
}

/**
 * The account from ping, shown at the end of the toolbar with 「ログアウト」. What it may not do is
 * hidden (editor.css: .needs-publish); the server refuses it anyway. `beforeSignOut` saves first.
 */
export function showAccount(a, { beforeSignOut } = {}) {
  if (!a || typeof a.name !== 'string' || !Array.isArray(a.can)) return;
  account = a;
  document.body.dataset.wgeCan = a.can.join(' ');
  const box = document.createElement('span');
  box.className = 'account';
  const who = document.createElement('a');
  who.className = 'link';
  who.href = 'account.html';
  who.textContent = `${a.name}（${ROLE_NAMES[a.role] ?? a.role}）`;
  who.title = a.can.includes('admin') ? '自分のパスワード・利用者の管理' : '自分のパスワード';
  const out = document.createElement('button');
  out.type = 'button';
  out.textContent = 'ログアウト';
  out.addEventListener('click', async () => {
    out.disabled = true;
    await beforeSignOut?.();
    await call('/logout', {});
    location.replace('login.html');
  });
  box.append(who, out);
  document.querySelector('.toolbar')?.append(box);
}

/** The account signed in, or null. */
export const currentAccount = () => account;

/** Whether a refusal is a session that is over, here where people sign in. */
export function signedOut(res) {
  return account !== null && res?.reason === 'unauthenticated';
}

let banner = null;
const waiting = new Set();

/**
 * The session ended while the page was open (left unused, or ended elsewhere). The page stays as it
 * is, with what was written, and a line in the toolbar offers to sign in again in place; then
 * `retry` runs (a save, the list again). Never a jump to the sign-in page, which would lose it.
 */
export function offerSignIn(retry) {
  if (retry) waiting.add(retry);
  if (banner) return;
  banner = document.createElement('p');
  banner.className = 'signin-banner';
  banner.setAttribute('role', 'alert');
  const again = document.createElement('button');
  again.type = 'button';
  again.className = 'primary';
  again.textContent = 'ログインし直す';
  again.addEventListener('click', () => signInAgain());
  banner.append('ログインの期限が切れました。書いた内容はこの画面に残っています。', again);
  document.querySelector('.toolbar')?.append(banner);
}

// The same person signs in again (another person signs out first, then in).
function signInAgain() {
  const d = document.createElement('dialog');
  d.className = 'signin-dialog';
  d.setAttribute('aria-labelledby', 'signin-again-title');
  const form = document.createElement('form');
  form.method = 'dialog';
  const title = document.createElement('h2');
  title.id = 'signin-again-title';
  title.textContent = `${account.name} としてログインし直す`;
  const name = Object.assign(document.createElement('input'), { type: 'text', autocomplete: 'username', value: account.name, hidden: true });
  const label = Object.assign(document.createElement('label'), { htmlFor: 'signin-again-password', textContent: 'パスワード' });
  const password = Object.assign(document.createElement('input'), { id: 'signin-again-password', type: 'password', autocomplete: 'current-password', required: true });
  const problem = Object.assign(document.createElement('p'), { className: 'posts-status error' });
  problem.setAttribute('role', 'status');
  const buttons = document.createElement('div');
  buttons.className = 'signin-buttons';
  const ok = Object.assign(document.createElement('button'), { type: 'submit', className: 'primary', textContent: 'ログイン' });
  const cancel = Object.assign(document.createElement('button'), { type: 'button', textContent: 'やめる' });
  cancel.addEventListener('click', () => d.close());
  buttons.append(ok, cancel);
  form.append(title, name, label, password, problem, buttons);
  d.append(form);
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    ok.disabled = true;
    const res = await call('/login', { name: account.name, password: password.value });
    ok.disabled = false;
    if (!res.ok) {
      problem.textContent = said(res, 'ログインできませんでした。もう一度試してください。');
      password.select();
      return;
    }
    d.close();
    banner?.remove();
    banner = null;
    const retries = [...waiting];
    waiting.clear();
    for (const retry of retries) retry();
  });
  d.addEventListener('close', () => d.remove());
  document.body.append(d);
  d.showModal();
  password.focus();
}
