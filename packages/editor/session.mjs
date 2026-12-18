// Signing in, when the server keeps accounts of its own (packages/server/Standalone.php,
// docs/design/standalone.md §5). Behind a front, or with router.php, /api/ping says nothing of
// this and none of it shows: the pages work as before.

import { editionHeaders, rememberEdition, renamedHref, rootPageHref } from './edition-core.mjs';
import { firstPing } from './first-ping.mjs';
import { addedWords, markSeen, unseenPasskeys } from './passkey.mjs';
import { keepLang, langOf, words, wordsLang, wordsParts } from './words.mjs';

export const ROLE_NAMES = { admin: words('session.role.admin'), editor: words('session.role.editor'), writer: words('session.role.writer') };
// Where the sign-in page may go after: the editor's own pages only, never another site.
const PAGES = /^(?:index|home|posts|pages|data|parts|users|account|operations|inquiries|rules|design|settings|theme|types|terms|media|security|import|source|redirects|plugin-ui|editions)\.html(?:#[A-Za-z0-9=._%-]*)?$/;
// The screen's language goes with every request, for the server's words (admin-english.md §4.3).
const lang = { 'x-wge-lang': wordsLang() };
const headers = { 'content-type': 'application/json', 'x-wge-request': '1', ...lang };

// The account signed in, once ping has said who (null: no accounts here, or not yet known).
let account = null;

/**
 * The save API's answer, or a refusal in the same form (network, or a page that is not the API's:
 * "blocked", with its status, so that a 5xx — a request stopped at its time limit — is told from a
 * WAF's refusal; the review of #319). `api`: where the API is, beside the page unless said (the site's
 * own ways from the live edition's editor are the root's, nav-core.mjs siteWaysOf). A write to the
 * page's own edition carries what tells that edition apart, and the page's first ping is where it is
 * read from (edition-core.mjs editionHeaders, edition-rename.md §3.4); a refusal because the edition
 * is not at this address any more is said above the page (editionGone).
 */
export async function call(path, body, api = '../api') {
  const url = `${api}${path}`;
  try {
    const res = await fetch(url, body === undefined ? { cache: 'no-store', headers: lang } : { method: 'POST', cache: 'no-store', headers: { ...headers, ...editionHeaders(url) }, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    if (path === '/ping' && api === '../api') rememberEdition(data);
    editionGone(data);
    return data?.wge === 1 ? data : { ok: false, reason: 'blocked', status: res.status };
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
    res = await fetchIt('../api/ping', { cache: 'no-store', headers: lang });
  } catch {
    return null;
  }
  return pingFrom(res.status, await res.json().catch(() => undefined));
}

/** pingOf() from the page's first ping (first-ping.mjs), asked once with the navigation's (#386). */
export async function firstPingOf() {
  return pingOfFirst(await firstPing());
}

/** pingOf()'s answer from the first ping's as it came ({status, data}, or null: no answer). */
export function pingOfFirst(raw) {
  return raw === null ? null : pingFrom(raw.status, copyOf(raw.data));
}

function pingFrom(status, data) {
  // What tells the edition this page is for apart, kept from now on (edition-core.mjs editionHeaders).
  rememberEdition(data);
  if (data !== undefined && (status < 500 || data?.wge === 1)) return data;
  if (status >= 500) return { wge: 1, ok: false, reason: 'server', message: words('session.server-error', { status }) };
  return null;
}

/**
 * call('/ping') from the page's first ping (first-ping.mjs): what a screen reads as it loads, asked once
 * with the navigation's and the other readers' of the page (#386, editor-ux.md §4.1.4). Every later
 * reading is call('/ping'), a new request.
 */
export async function firstCall() {
  return callOfFirst(await firstPing());
}

/** call('/ping')'s answer from the first ping's as it came ({status, data}, or null: no answer). */
export function callOfFirst(raw) {
  if (raw === null) return { ok: false, reason: 'network' };
  const data = raw.data === undefined ? null : copyOf(raw.data);
  rememberEdition(data);
  editionGone(data);
  return data?.wge === 1 ? data : { ok: false, reason: 'blocked', status: raw.status };
}

// Each reader its own (one may change what it was given).
const copyOf = (data) => (data === undefined || data === null ? data : structuredClone(data));

/** The words for a refusal: the server's own, else a fallback. */
export function said(res, fallback) {
  if (typeof res?.message === 'string' && res.message !== '') return res.message;
  if (res?.reason === 'network') return words('session.network');
  if (res?.reason === 'blocked') return words('session.blocked');
  return fallback;
}

/**
 * The screens in the language the person chose (ping's or the sign-in's account.lang; none while it
 * is auto): kept in the cookie, and this page read again in it, once (another device changed it, the
 * cookie went; admin-english.md §2.6). True when the page is being read again.
 */
export function followLang(chosen, win = globalThis) {
  if (langOf(chosen) === null || chosen === wordsLang()) return false;
  keepLang(chosen);
  try {
    // Read again once for it: a browser that keeps no cookie would else read it again and again.
    if (win.sessionStorage.getItem('wge-lang-read') === chosen) return false;
    win.sessionStorage.setItem('wge-lang-read', chosen);
  } catch {
    return false;
  }
  win.location.reload();
  return true;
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
  location.replace(rootPageHref('account.html#second-factor', globalThis.location?.pathname));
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
  if (os && browser) return words('session.device', { os, browser });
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
 * `ping`, the screen's: which edition the page is in, for where the security mark reads (security-ui.mjs).
 */
export function showAccount(a, { beforeSignOut, ping = null } = {}) {
  if (!a || typeof a.name !== 'string' || !Array.isArray(a.can)) return;
  // In the language they chose (read again in it, once, when this page is not).
  if (followLang(a.lang)) return;
  account = a;
  document.body.dataset.wgeCan = a.can.join(' ');
  const box = document.createElement('span');
  box.className = 'account';
  const who = document.createElement('a');
  who.className = 'link';
  who.href = rootPageHref('account.html', globalThis.location?.pathname);
  // Another provider's account shows its display name, where it has one (external-login.md §8).
  who.textContent = words('session.who', { name: typeof a.display === 'string' && a.display !== '' ? a.display : a.name, role: ROLE_NAMES[a.role] ?? a.role });
  who.title = a.can.includes('admin') ? words('session.who.admin') : words('session.who.own');
  const out = document.createElement('button');
  out.type = 'button';
  out.textContent = words('session.sign-out');
  out.addEventListener('click', async () => {
    out.disabled = true;
    await beforeSignOut?.();
    await call('/logout', {});
    location.replace(rootPageHref('login.html', globalThis.location?.pathname));
  });
  // Where the second step is each one's choice and this person has not set it up (ping's account says
  // "suggested"): advised, with the way to it; not on the account page, which says it in its section
  // (standalone.md §10.3).
  if (a.secondFactor === 'suggested' && !/(?:^|\/)account\.html$/.test(globalThis.location?.pathname ?? '')) {
    const nudge = document.createElement('a');
    nudge.className = 'link second-factor-nudge';
    nudge.href = rootPageHref('account.html#second-factor', globalThis.location?.pathname);
    nudge.textContent = words('session.nudge');
    nudge.title = words('session.nudge.title');
    box.append(nudge);
  }
  box.append(who, out);
  document.querySelector('.toolbar')?.append(box);
  // The way to the security status, with a mark while something needs doing (security-status.md §2).
  if (a.can.includes('admin')) import('./security-ui.mjs').then((m) => m.securityMark(ping)).catch(() => {});
  // Back from confirming who one is at another provider (#reauth=…, external-login.md §7): said here.
  if ((globalThis.location?.hash ?? '').startsWith('#reauth=')) import('./external.mjs').then((m) => m.showReauthResult()).catch(() => {});
}

/** The account signed in, or null. */
export const currentAccount = () => account;

/** Whether a refusal is a session that is over, here where people sign in. */
export function signedOut(res) {
  return account !== null && res?.reason === 'unauthenticated';
}

let goneBanner = null;

/**
 * Whether the server refused because the edition this page was opened for is not at its address any
 * more (edition-rename.md §3.3, §3.4): edition-renamed (renamed, its old id sent on; the new id said),
 * edition-changed (another edition has the id now). Said once, above the page, with a link: the page at
 * the new id, or the editions' list (the home for those who do not manage the site). The caller stops:
 * sent again it would be refused again.
 */
export function editionGone(res) {
  const reason = res?.reason;
  if (reason !== 'edition-renamed' && reason !== 'edition-changed') return false;
  if (goneBanner !== null || typeof document === 'undefined') return true;
  const admin = (account?.can ?? []).includes('admin');
  const href = reason === 'edition-renamed' ? renamedHref(globalThis.location?.href, res.id) : rootPageHref(admin ? 'editions.html' : 'home.html', globalThis.location?.pathname);
  goneBanner = document.createElement('p');
  goneBanner.className = 'signin-banner edition-gone';
  goneBanner.setAttribute('role', 'alert');
  goneBanner.append(words(reason === 'edition-renamed' ? 'session.edition-renamed' : 'session.edition-changed'));
  if (href !== null) {
    const link = Object.assign(document.createElement('a'), { className: 'link', href });
    link.textContent = words(reason === 'edition-renamed' ? 'session.edition-renamed.open' : admin ? 'session.edition-changed.editions' : 'session.edition-changed.home');
    goneBanner.append(' ', link);
  }
  (document.querySelector('.toolbar') ?? document.body).append(goneBanner);
  return true;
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
  again.textContent = words('session.expired.again');
  again.addEventListener('click', () => signInAgain());
  banner.append(words('session.expired'), again);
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
  title.textContent = words('session.again.title', { name: account.name });
  const name = Object.assign(document.createElement('input'), { type: 'text', autocomplete: 'username', value: account.name, hidden: true });
  const label = Object.assign(document.createElement('label'), { htmlFor: 'signin-again-password', textContent: words('common.password') });
  const password = Object.assign(document.createElement('input'), { id: 'signin-again-password', type: 'password', autocomplete: 'current-password', required: true });
  // The second step (standalone.md §10.2): asked for once the password is right.
  const codeLabel = Object.assign(document.createElement('label'), { htmlFor: 'signin-again-code', textContent: words('common.code-or-backup'), hidden: true });
  const code = Object.assign(document.createElement('input'), { id: 'signin-again-code', type: 'text', inputMode: 'numeric', autocomplete: 'one-time-code', spellcheck: false, maxLength: 20, hidden: true });
  const problem = Object.assign(document.createElement('p'), { className: 'posts-status error' });
  problem.setAttribute('role', 'status');
  const buttons = document.createElement('div');
  buttons.className = 'signin-buttons';
  const ok = Object.assign(document.createElement('button'), { type: 'submit', className: 'primary', textContent: words('common.sign-in') });
  const cancel = Object.assign(document.createElement('button'), { type: 'button', textContent: words('common.cancel') });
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
      problem.textContent = said(res, words('session.sign-in-failed'));
      if (code.hidden) password.select();
      else code.select();
      return;
    }
    if (res.enroll === true) {
      // Signed in, but the second step must be set up first: on one's own page, in another tab, so this one keeps what was written.
      problem.replaceChildren(...wordsParts('session.enroll-needed', { link: Object.assign(document.createElement('a'), { href: rootPageHref('account.html#second-factor', globalThis.location?.pathname), target: '_blank', className: 'link', textContent: words('session.enroll-needed.link') }) }));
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
    title.textContent = words('passkey.notice.title');
    const list = Object.assign(document.createElement('ul'), { className: 'passkey-notice-list' });
    list.append(...unseen.map((p) => Object.assign(document.createElement('li'), { textContent: addedWords(p) })));
    const go = Object.assign(document.createElement('button'), { type: 'button', className: 'primary', textContent: words('common.continue') });
    const look = Object.assign(document.createElement('a'), { href: rootPageHref('account.html#passkeys', globalThis.location?.pathname), target: '_blank', className: 'link', textContent: words('session.account-tab') });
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
      Object.assign(document.createElement('p'), { textContent: words('passkey.notice.lead') }),
      list,
      Object.assign(document.createElement('p'), { className: 'enroll-note', textContent: words('passkey.notice.note') }),
      notice,
    );
    go.focus();
  });
  d.addEventListener('close', () => d.remove());
  document.body.append(d);
  d.showModal();
  password.focus();
}
