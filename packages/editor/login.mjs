// The sign-in page (docs/design/standalone.md §5). It comes back to the page that sent people here
// (#next=), one of the editor's own pages only. Opened by a link "#external=start" (with "&next="),
// it begins signing in with the provider by itself (external-login.md §8.1).

import { fragmentValue, linkMayStart, loginWords, startLink, whenShown } from './external-core.mjs';
import { addedWords, markSeen, passkeysHere, signInWithPasskey, unseenPasskeys } from './passkey.mjs';
import { call, enrollNeeded, loginNeeded, nextPage, said } from './session.mjs';
import { applyWords, keepLang, langButtons, langOf, words, wordsParts } from './words.mjs';

applyWords();
langButtons();
const $ = (id) => document.getElementById(id);
// A link that begins at once: its page checked as every #next= is, and the mark taken away now, so
// that reloading this page, or coming back to it, never begins again (§8.1).
const start = startLink(location.hash);
const next = start === null ? nextPage(location.hash) : nextPage(`#next=${encodeURIComponent(start.next)}`);
if (start !== null) history.replaceState(null, '', `#next=${encodeURIComponent(next)}`);
// The link followed on this page already open: only its fragment changes, and nothing runs again. Read afresh.
addEventListener('hashchange', () => {
  if (startLink(location.hash) !== null) location.reload();
});
const form = $('login-form');
// Shown once ping says this server signs people in, where this browser and address can use passkeys.
let passkeys = false;

function status(text, kind = '') {
  $('login-status').textContent = text;
  $('login-status').className = `posts-status ${kind}`;
}

// The second step (standalone.md §10.2): after a right password, the code from the app.
function codeStep(on) {
  $('password-step').hidden = on;
  $('code-step').hidden = !on;
  $('code-back').hidden = !on;
  $('passkey-step').hidden = on || !passkeys;
  $('login-code').required = on;
  for (const id of ['login-name', 'login-password']) $(id).required = !on;
  if (!on) $('login-code').value = '';
  (on ? $('login-code') : $('login-password')).focus();
}

// Signed in: where to go, after telling of passkeys added lately that this browser has not seen
// (passkey.md §2.8). They are told of at every sign-in for 7 days, until seen in this browser: one
// added by someone else cannot be hidden by their signing in first.
function signedIn(res) {
  status(words('login.done'), 'ok');
  // The language they chose, for the screens to come (none while it is auto: this one's goes on).
  if (langOf(res.account?.lang) !== null) keepLang(res.account.lang);
  const to = res.enroll === true ? 'account.html#second-factor' : next;
  const unseen = unseenPasskeys(res.newPasskeys);
  if (unseen.length === 0) {
    location.replace(to);
    return;
  }
  $('passkey-notice-list').replaceChildren(...unseen.map((p) => Object.assign(document.createElement('li'), { textContent: addedWords(p) })));
  form.hidden = true;
  $('passkey-notice').hidden = false;
  const go = (where) => {
    markSeen(unseen);
    location.replace(where);
  };
  $('notice-continue').addEventListener('click', () => go(to));
  $('notice-account').addEventListener('click', () => go('account.html#passkeys'));
  $('notice-continue').focus();
}

// Listened to before anything is asked of the server: a form sent while the page was still
// starting (a quick Enter, a password manager) would otherwise go to the page itself and be refused.
form.addEventListener('submit', async (e) => {
  e.preventDefault();
  $('login-submit').disabled = true;
  status(words('common.checking'));
  const withCode = !$('code-step').hidden;
  const res = await call('/login', { name: $('login-name').value, password: $('login-password').value, ...(withCode ? { code: $('login-code').value } : {}) });
  if (res.ok) {
    // Where the second step is required and not set up yet, that comes first.
    signedIn(res);
    return;
  }
  $('login-submit').disabled = false;
  if (res.reason === 'code-needed') {
    // The field's label and the words under it say what to type; the server's words would say it twice.
    status('');
    codeStep(true);
    return;
  }
  status(said(res, words('session.sign-in-failed')), 'error');
  // Still the code step: a wrong code, or the app's codes stopped (a recovery code is taken then).
  if (withCode && (res.reason === 'code-failed' || res.reason === 'code-locked')) {
    $('login-code').select();
    return;
  }
  if (withCode) codeStep(false);
  $('login-password').value = '';
  $('login-password').focus();
});

$('code-back').addEventListener('click', () => {
  status('');
  codeStep(false);
});

// A passkey instead of the name, the password and the code (passkey.md §5).
$('passkey-signin').addEventListener('click', async () => {
  $('passkey-signin').disabled = true;
  status(words('login.passkey.checking'));
  const res = await signInWithPasskey(call);
  $('passkey-signin').disabled = false;
  if (res.ok) {
    signedIn(res);
    return;
  }
  status(said(res, words('login.passkey.failed')), 'error');
});

// Another provider's account (external-login.md §8): the server gives the provider's address, and the
// browser goes there; it comes back to the page asked for (#next=), or here with why not (#external=).
// Begun by a link (§8.1), the server is told so: it counts those apart from the button's.
async function beginExternal(link) {
  $('external-signin').disabled = true;
  status(words('login.external.going'));
  const res = await call('/login/external/begin', link ? { next, link: true } : { next });
  if (res.ok === true && typeof res.url === 'string') {
    location.assign(res.url);
    return;
  }
  $('external-signin').disabled = false;
  // The link's limit is a direction, not a fault (the re-review's low 1).
  status(res.reason === 'link-limit' ? loginWords('link-limit') : said(res, words('login.external.failed')), res.reason === 'link-limit' ? '' : 'error');
  $('external-signin').focus();
}
$('external-signin').addEventListener('click', () => beginExternal(false));

// Back from the provider's page to this page as it was kept (the browser's back-forward cache): the
// button as it was before it was pressed, and nothing begun again (the link's review, low 1).
addEventListener('pageshow', (e) => {
  if (!e.persisted) return;
  $('external-signin').disabled = false;
  status('');
});

// This site's own accounts, folded under the provider's button (the operator's admin, for when the provider is down).
$('local-open').addEventListener('click', () => {
  const open = $('local-step').hidden;
  $('local-step').hidden = !open;
  $('local-open').setAttribute('aria-expanded', String(open));
  if (open) $('login-name').focus();
});

const refused = loginWords(fragmentValue(location.hash, 'external'));
const ping = await call('/ping');
if (enrollNeeded(ping)) {
  // Signed in already, but the second step must be set up first.
  location.replace('account.html#second-factor');
} else if (ping.ok === true) {
  // Signed in already, or a server without accounts (behind a front, or router.php): nothing to do here.
  location.replace(next);
} else if (!loginNeeded(ping)) {
  status(said(ping, words('login.unreachable')), 'error');
} else {
  passkeys = passkeysHere();
  $('passkey-step').hidden = !passkeys || !$('code-step').hidden;
  if (typeof ping.external === 'string' && ping.external !== '') {
    $('external-signin').textContent = ping.external;
    $('external-step').hidden = false;
    // Unless something is typed already (the page was quick to type into).
    if (document.activeElement === document.body) {
      $('local-step').hidden = true;
      $('external-signin').focus();
    } else {
      $('local-open').setAttribute('aria-expanded', 'true');
    }
  }
  if (refused) status(refused, 'error');
  // Opened by a link that begins at once (§8.1), where this server has a provider: as if its button
  // were pressed, once this page is in front (a tab opened behind begins when it is shown). Without
  // a provider, the page stays as it is.
  if (start !== null && !$('external-step').hidden) {
    await whenShown(document);
    // At most once in LINK_GAP_MS in this browser (a site opening the link again and again): else the
    // button waits to be pressed (the link's review, medium 1).
    let last = null;
    try {
      last = localStorage.getItem('wge-external-link-at');
      localStorage.setItem('wge-external-link-at', String(Date.now()));
    } catch {
      // No storage (a private window that refuses it): the server's count still holds.
    }
    if (linkMayStart(last, Date.now())) {
      await beginExternal(true);
    } else {
      status(loginWords('link-limit'));
      $('external-signin').focus();
    }
  }
  // Not when something is typed already (the page was quick to type into).
  if (document.activeElement === document.body && !$('local-step').hidden) $('login-name').focus();
  // No one yet, and the operator put a passphrase on the server: the first admin is made there (§8.4).
  const setup = await call('/setup');
  if (setup.ok === true && setup.open === true) {
    const link = Object.assign(document.createElement('a'), { className: 'link', href: 'setup.html', textContent: words('login.setup.link') });
    status('');
    $('login-status').append(...wordsParts('login.setup', { link }));
  }
}
