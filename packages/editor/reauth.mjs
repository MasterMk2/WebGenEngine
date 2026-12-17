// Confirming who one is again before a weighty change (docs/design/standalone.md §10.6): the server
// answers 403 reauth, a window asks for the password (and a code of the second step when one is set
// up), and the change is sent again. The same window as account.mjs's own, for the pages that are not
// it (the security status's moving files aside and back, security-status.md §5).

import { rootApiOf } from './edition-core.mjs';
import { call, currentAccount, said } from './session.mjs';
import { endSentence, words } from './words.mjs';

// Who one is is the site's, asked at the root's API also from an edition's page (/e/<id>/editor/: the
// editions' screen opened there), whose own API answers the account's ways 404 not-in-edition.
const atRoot = (path, body) => call(path, body, rootApiOf(globalThis.location?.pathname));

/** Sends a change; when the server asks who one is first, asks, and sends it once more. */
export async function weighty(path, body) {
  const res = await call(path, body);
  if (res.reason !== 'reauth') return res;
  return (await confirmWho(res)) ? call(path, body) : res;
}

/** Asks who one is (the password, and a code where one is set up); true once the server took it. */
export async function confirmWho(refusal) {
  // Another provider's account confirms who it is there (external-login.md §7): this page is left.
  if (currentAccount()?.external === true) return (await import('./external.mjs')).reauthAtProvider(atRoot, said);
  const own = await atRoot('/account');
  // A page that never showed the account (the editions' screen) learns it here: never a password asked of
  // one who has none.
  if (own.ok === true && own.account?.external === true) return (await import('./external.mjs')).reauthAtProvider(atRoot, said);
  const withCode = own.ok === true && own.secondFactor?.on === true;
  return new Promise((resolve) => {
    const d = document.createElement('dialog');
    d.className = 'signin-dialog';
    d.setAttribute('aria-labelledby', 'reauth-title');
    const form = document.createElement('form');
    form.method = 'dialog';
    const title = Object.assign(document.createElement('h2'), { id: 'reauth-title', textContent: words('reauth.title') });
    // The words of account.mjs's own window: the server's sentence (ended, should it not be), then these.
    const note = Object.assign(document.createElement('p'), { className: 'posts-hint', textContent: words('reauth.note', { said: endSentence(said(refusal, words('reauth.ask'))) }) });
    const name = Object.assign(document.createElement('input'), { type: 'text', autocomplete: 'username', value: currentAccount()?.name ?? '', hidden: true });
    const label = Object.assign(document.createElement('label'), { htmlFor: 'reauth-password', textContent: words('reauth.password') });
    const password = Object.assign(document.createElement('input'), { id: 'reauth-password', type: 'password', autocomplete: 'current-password', required: true });
    const parts = [title, note, name, label, password];
    let code = null;
    if (withCode) {
      const codeLabel = Object.assign(document.createElement('label'), { htmlFor: 'reauth-code', textContent: words('common.code-or-backup') });
      code = Object.assign(document.createElement('input'), { id: 'reauth-code', inputMode: 'numeric', autocomplete: 'one-time-code', spellcheck: false, maxLength: 20, required: true });
      parts.push(codeLabel, code);
    }
    const problem = Object.assign(document.createElement('p'), { className: 'posts-status error' });
    problem.setAttribute('role', 'status');
    const buttons = Object.assign(document.createElement('div'), { className: 'signin-buttons' });
    const ok = Object.assign(document.createElement('button'), { type: 'submit', className: 'primary', textContent: words('reauth.confirm') });
    const cancel = Object.assign(document.createElement('button'), { type: 'button', textContent: words('common.cancel') });
    buttons.append(ok, cancel);
    form.append(...parts, problem, buttons);
    d.append(form);
    let done = false;
    cancel.addEventListener('click', () => d.close());
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      ok.disabled = true;
      const res = await atRoot('/account/reauth', { password: password.value, ...(code ? { current: code.value } : {}) });
      ok.disabled = false;
      if (!res.ok) {
        problem.textContent = said(res, words('reauth.failed'));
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
