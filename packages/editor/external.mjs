// Another provider's account in the editor's pages (docs/design/external-login.md §7, §8): confirming
// who one is at the provider before a weighty change (in place of the password's window), what came of
// it on the page it comes back to, and signing in again after the session ran out without leaving the
// page (in another tab). The words are in the tables (words/<language>/external.json; admin-english.md).

import { fragmentValue, reauthWords } from './external-core.mjs';
import { words, wordsParts } from './words.mjs';

/** The page one is on, as the server takes it to come back to (ExternalLogin::PAGES). */
function here() {
  return (location.pathname.split('/').pop() || 'home.html') + (location.hash.startsWith('#reauth=') ? '' : location.hash);
}

/**
 * Asks to confirm who one is at the provider (§7): a window says so; going on leaves this page for the
 * provider's, which sends one back here. Resolves false when not gone (cancelled, or refused: `call`'s
 * answer is said in the window).
 */
export function reauthAtProvider(call, said) {
  return new Promise((resolve) => {
    const d = document.createElement('dialog');
    d.className = 'signin-dialog';
    d.setAttribute('aria-labelledby', 'reauth-title');
    const form = document.createElement('form');
    form.method = 'dialog';
    const title = Object.assign(document.createElement('h2'), { id: 'reauth-title', textContent: words('reauth.title') });
    const note = Object.assign(document.createElement('p'), { className: 'posts-hint', textContent: words('external.reauth.note') });
    const problem = Object.assign(document.createElement('p'), { className: 'posts-status error' });
    problem.setAttribute('role', 'status');
    const buttons = Object.assign(document.createElement('div'), { className: 'signin-buttons' });
    const ok = Object.assign(document.createElement('button'), { type: 'submit', className: 'primary', textContent: words('external.reauth.go') });
    const cancel = Object.assign(document.createElement('button'), { type: 'button', textContent: words('common.cancel') });
    buttons.append(ok, cancel);
    form.append(title, note, problem, buttons);
    d.append(form);
    cancel.addEventListener('click', () => d.close());
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      ok.disabled = true;
      const res = await call('/account/reauth/external', { next: here() });
      if (res.ok === true && typeof res.url === 'string') {
        location.assign(res.url);
        return;
      }
      ok.disabled = false;
      problem.textContent = said(res, words('external.reauth.begin-failed'));
    });
    d.addEventListener('close', () => {
      d.remove();
      resolve(false);
    });
    document.body.append(d);
    d.showModal();
    ok.focus();
  });
}

/**
 * What came of confirming who one is at the provider, said at the top of the page it came back to
 * (#reauth=…), and the fragment taken away so that a reload does not say it again.
 */
export function showReauthResult() {
  const said = reauthWords(fragmentValue(location.hash, 'reauth'));
  if (said === null) return;
  history.replaceState(null, '', location.pathname + location.search);
  const line = Object.assign(document.createElement('p'), { className: `posts-status reauth-result ${said[1] ? 'ok' : 'error'}`, textContent: said[0] });
  line.setAttribute('role', 'status');
  const main = document.querySelector('main');
  if (main) main.prepend(line);
  else document.body.prepend(line);
}

/**
 * Signing in again after the session ran out, for another provider's account: the sign-in page in
 * another tab (this one keeps what was written), then 続ける checks that the same person is signed in
 * and runs what waited. `done()` is called once signed in again.
 */
export function signInAgainAtProvider(call, account, done) {
  const d = document.createElement('dialog');
  d.className = 'signin-dialog';
  d.setAttribute('aria-labelledby', 'signin-again-title');
  const form = document.createElement('form');
  form.method = 'dialog';
  const title = Object.assign(document.createElement('h2'), { id: 'signin-again-title', textContent: words('session.expired.again') });
  const note = Object.assign(document.createElement('p'), { className: 'posts-hint' });
  note.append(...wordsParts('external.again.note', { link: Object.assign(document.createElement('a'), { href: 'login.html', target: '_blank', rel: 'noopener', className: 'link', textContent: words('external.again.link') }) }));
  const problem = Object.assign(document.createElement('p'), { className: 'posts-status error' });
  problem.setAttribute('role', 'status');
  const buttons = Object.assign(document.createElement('div'), { className: 'signin-buttons' });
  const ok = Object.assign(document.createElement('button'), { type: 'submit', className: 'primary', textContent: words('common.continue') });
  const cancel = Object.assign(document.createElement('button'), { type: 'button', textContent: words('common.cancel') });
  cancel.addEventListener('click', () => d.close());
  buttons.append(ok, cancel);
  form.append(title, note, problem, buttons);
  d.append(form);
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const ping = await call('/ping');
    if (ping.ok !== true || ping.account?.name !== account.name) {
      problem.textContent = ping.ok === true ? words('external.again.other') : words('external.again.not-yet');
      return;
    }
    d.close();
    done();
  });
  d.addEventListener('close', () => d.remove());
  document.body.append(d);
  d.showModal();
}
