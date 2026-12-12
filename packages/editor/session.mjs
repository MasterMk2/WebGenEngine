// Signing in, when the server keeps accounts of its own (packages/server/Standalone.php,
// docs/design/standalone.md §5). Behind a front, or with router.php, /api/ping says nothing of
// this and none of it shows: the pages work as before.

import { addedWords, markSeen, unseenPasskeys } from './passkey.mjs';

export const ROLE_NAMES = { admin: '管理者', editor: '編集者', writer: '書き手' };
// Where the sign-in page may go after: the editor's own pages only, never another site.
const PAGES = /^(?:index|home|posts|account|operations|inquiries|rules|design|settings|theme|types|terms|media|security|import|source|redirects)\.html(?:#[A-Za-z0-9=._%-]*)?$/;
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

/**
 * The editor's first look at the server (GET /api/ping): the answer as it came (JSON), or null where
 * there is no API (not found, not JSON, no network: the pages then live in this browser). The
 * server's own error in its place (5xx not the API's: a request stopped at its time limit, a gateway
 * that gave up, its page or its JSON) is a refusal in the API's form instead (reason "server"), never
 * taken for no API, so that the editor says so and does not keep the pages in this browser (the
 * review of #223).
 */
export async function pingOf(fetchIt = fetch) {
  let res;
  try {
    res = await fetchIt('../api/ping', { cache: 'no-store' });
  } catch {
    return null;
  }
  const data = await res.json().catch(() => undefined);
  if (data !== undefined && (res.status < 500 || data?.wge === 1)) return data;
  if (res.status >= 500) return { wge: 1, ok: false, reason: 'server', message: `サーバーでエラーが起きました（応答 ${res.status}）。しばらくしてから再読み込みしてください。続くときはサーバー管理者に連絡してください。` };
  return null;
}

/** The words for a refusal: the server's own, else a fallback. */
export function said(res, fallback) {
  if (typeof res?.message === 'string' && res.message !== '') return res.message;
  if (res?.reason === 'network') return 'サーバーに接続できませんでした。接続を確認して、もう一度試してください。';
  if (res?.reason === 'blocked') return 'サーバーに拒否されました。サーバーの防御機能（WAF）が止めた可能性があります。';
  return fallback;
}

/** Whether /api/ping asks to sign in first (Standalone.php's answer before signing in). */
export function loginNeeded(ping) {
  return ping?.wge === 1 && ping.ok === false && ping.reason === 'unauthenticated' && ping.login === true;
}

/**
 * Whether ping says the second step of signing in must be set up before anything else: signed in
 * with the password, where the site requires it (Standalone.php, standalone.md §10.3).
 */
export function enrollNeeded(ping) {
  return ping?.wge === 1 && ping.ok === false && ping.reason === 'enroll' && ping.enroll === true;
}

/** Goes to one's own page, where the second step is set up. Never resolves. */
export function goToEnroll() {
  location.replace('account.html#second-factor');
  return new Promise(() => {});
}

/**
 * What a session was opened from, in a few words (「Windows の Chrome」), from the browser's
 * User-Agent the server kept; '' when it says nothing known.
 */
export function deviceName(agent) {
  if (typeof agent !== 'string' || agent === '') return '';
  const os = [
    [/iPhone/, 'iPhone'], [/iPad/, 'iPad'], [/Android/, 'Android'], [/CrOS/, 'Chromebook'],
    [/Windows/, 'Windows'], [/Macintosh|Mac OS X/, 'Mac'], [/Linux/, 'Linux'],
  ].find(([re]) => re.test(agent))?.[1];
  const browser = [
    [/Edg(?:e|A|iOS)?\//, 'Edge'], [/OPR\//, 'Opera'], [/Firefox\/|FxiOS\//, 'Firefox'], [/Chrome\/|CriOS\//, 'Chrome'], [/Safari\//, 'Safari'],
  ].find(([re]) => re.test(agent))?.[1];
  if (os && browser) return `${os} の ${browser}`;
  return os ?? browser ?? '';
}

/** Goes to the sign-in page, which comes back to this page after. Never resolves. */
export function goToLogin() {
  const here = (location.pathname.split('/').pop() || 'index.html') + location.hash;
  location.replace(`login.html#next=${encodeURIComponent(here)}`);
  return new Promise(() => {});
}

/**
 * Where to go once signed in, from the sign-in page's #next=; else the home (editor-ux.md §4.1.1, §5).
 * The editor without a page named (index.html: /editor/ itself, where the server sends its root) is
 * the home too; one of its pages (index.html#p=…) is that page.
 */
export function nextPage(hash) {
  let next = '';
  try {
    next = decodeURIComponent(/^#next=(.*)$/.exec(hash)?.[1] ?? '');
  } catch {
    // A broken escape: the home.
  }
  return PAGES.test(next) && next !== 'index.html' ? next : 'home.html';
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
  // Another provider's account shows its display name, where it has one (external-login.md §8).
  who.textContent = `${typeof a.display === 'string' && a.display !== '' ? a.display : a.name}（${ROLE_NAMES[a.role] ?? a.role}）`;
  who.title = a.can.includes('admin') ? 'アカウント設定・ユーザー管理' : 'アカウント設定';
  const out = document.createElement('button');
  out.type = 'button';
  out.textContent = 'ログアウト';
  out.addEventListener('click', async () => {
    out.disabled = true;
    await beforeSignOut?.();
    await call('/logout', {});
    location.replace('login.html');
  });
  // Where the second step is each one's choice and this person has not set it up (ping's account says
  // "suggested"): advised, with the way to it; not on the account page, which says it in its section
  // (standalone.md §10.3).
  if (a.secondFactor === 'suggested' && !/(?:^|\/)account\.html$/.test(globalThis.location?.pathname ?? '')) {
    const nudge = document.createElement('a');
    nudge.className = 'link second-factor-nudge';
    nudge.href = 'account.html#second-factor';
    nudge.textContent = '2 段階認証を設定する';
    nudge.title = '2 段階認証が未設定です。設定すると、パスワードが知られてもログインされにくくなります。';
    box.append(nudge);
  }
  box.append(who, out);
  document.querySelector('.toolbar')?.append(box);
  // The way to the security status, with a mark while something needs doing (security-status.md §2).
  if (a.can.includes('admin')) import('./security-ui.mjs').then((m) => m.securityMark()).catch(() => {});
  // Back from confirming who one is at another provider (#reauth=…, external-login.md §7): said here.
  if ((globalThis.location?.hash ?? '').startsWith('#reauth=')) import('./external.mjs').then((m) => m.showReauthResult()).catch(() => {});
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
  banner.append('ログインの期限が切れました。編集中の内容はこの画面に残っています。', again);
  document.querySelector('.toolbar')?.append(banner);
}

// The same person signs in again (another person signs out first, then in).
function signInAgain() {
  // Another provider's account has no password here: signed in again in another tab (external-login.md §8).
  if (account.external === true) {
    import('./external.mjs').then((m) => m.signInAgainAtProvider(call, account, () => {
      banner?.remove();
      banner = null;
      const retries = [...waiting];
      waiting.clear();
      for (const retry of retries) retry();
    }));
    return;
  }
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
  // The second step (standalone.md §10.2): asked for once the password is right.
  const codeLabel = Object.assign(document.createElement('label'), { htmlFor: 'signin-again-code', textContent: '確認コード（認証アプリの 6 桁、またはバックアップコード）', hidden: true });
  const code = Object.assign(document.createElement('input'), { id: 'signin-again-code', type: 'text', inputMode: 'numeric', autocomplete: 'one-time-code', spellcheck: false, maxLength: 20, hidden: true });
  const problem = Object.assign(document.createElement('p'), { className: 'posts-status error' });
  problem.setAttribute('role', 'status');
  const buttons = document.createElement('div');
  buttons.className = 'signin-buttons';
  const ok = Object.assign(document.createElement('button'), { type: 'submit', className: 'primary', textContent: 'ログイン' });
  const cancel = Object.assign(document.createElement('button'), { type: 'button', textContent: 'キャンセル' });
  cancel.addEventListener('click', () => d.close());
  buttons.append(ok, cancel);
  form.append(title, name, label, password, codeLabel, code, problem, buttons);
  d.append(form);
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    ok.disabled = true;
    const res = await call('/login', { name: account.name, password: password.value, ...(code.hidden ? {} : { code: code.value }) });
    ok.disabled = false;
    if (!res.ok && res.reason === 'code-needed') {
      codeLabel.hidden = false;
      code.hidden = false;
      code.required = true;
      // The field's name says what to type; the server's words in red under it would say it again, as a mistake.
      problem.textContent = '';
      code.focus();
      return;
    }
    if (!res.ok) {
      problem.textContent = said(res, 'ログインできませんでした。もう一度試してください。');
      if (code.hidden) password.select();
      else code.select();
      return;
    }
    if (res.enroll === true) {
      // Signed in, but the second step must be set up first: on one's own page, in another tab, so this one keeps what was written.
      problem.replaceChildren('続けるには、2 段階認証の設定が必要です。', Object.assign(document.createElement('a'), { href: 'account.html#second-factor', target: '_blank', className: 'link', textContent: 'アカウント画面を新しいタブで開く' }), '。設定が終わったら、もう一度ログインしてください。');
      code.hidden = true;
      codeLabel.hidden = true;
      return;
    }
    banner?.remove();
    banner = null;
    const retries = [...waiting];
    waiting.clear();
    for (const retry of retries) retry();
    // Passkeys added lately that this browser has not seen are told of here too, as on the sign-in
    // page, until 続ける (passkey.md §2.8, the re-review's I1). The account page opens in another tab,
    // so this one keeps what was written.
    const unseen = unseenPasskeys(res.newPasskeys);
    if (unseen.length === 0) {
      d.close();
      return;
    }
    title.textContent = '最近追加されたパスキー';
    const list = Object.assign(document.createElement('ul'), { className: 'passkey-notice-list' });
    list.append(...unseen.map((p) => Object.assign(document.createElement('li'), { textContent: addedWords(p) })));
    const go = Object.assign(document.createElement('button'), { type: 'button', className: 'primary', textContent: '続ける' });
    const look = Object.assign(document.createElement('a'), { href: 'account.html#passkeys', target: '_blank', className: 'link', textContent: 'アカウントの画面を新しいタブで開く' });
    go.addEventListener('click', () => {
      markSeen(unseen);
      d.close();
    });
    look.addEventListener('click', () => markSeen(unseen));
    const notice = document.createElement('div');
    notice.className = 'signin-buttons';
    notice.append(go, look);
    form.replaceChildren(
      title,
      Object.assign(document.createElement('p'), { textContent: 'このアカウントに、最近 7 日以内に次のパスキーが追加されました。' }),
      list,
      Object.assign(document.createElement('p'), { className: 'enroll-note', textContent: '心当たりがなければ、アカウントの画面でそのパスキーを削除し、パスワードを変更してください。' }),
      notice,
    );
    go.focus();
  });
  d.addEventListener('close', () => d.remove());
  document.body.append(d);
  d.showModal();
  password.focus();
}
