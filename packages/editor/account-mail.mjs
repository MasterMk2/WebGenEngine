// One's e-mail notices on the account page (docs/design/mail.md §17): the address notices go to,
// confirmed with a code sent to it; which notices; and for admins, how this server sends and where
// each person's notices go. account.mjs starts it, giving its way of sending (a session that ran out
// offers to sign in again) and of asking who one is before a weighty change (403 reauth).

import { addressLine, lastLine, notReadyNote, pendingLine, personLine, plainCode, removeQuestion, reviewChoice, securityNote, validAddress, viaLine } from './account-mail-core.mjs';
import { ROLE_NAMES, said } from './session.mjs';
import { words } from './words.mjs';

const $ = (id) => document.getElementById(id);

/** @param {{ me: { name: string, can: string[] }, send: Function, weighty: Function }} page */
export async function start({ me, send, weighty }) {
  let state = null;
  // The address the last code went to: given back to the field when that code is gone, to send again.
  let sentTo = '';

  const status = (text, kind = '') => {
    $('mail-status').textContent = text;
    $('mail-status').className = `posts-status ${kind}`;
  };
  const problem = (input, error, text) => {
    $(error).textContent = text;
    $(input).setAttribute('aria-invalid', text ? 'true' : 'false');
  };

  function show(s) {
    state = s;
    $('mail-address-line').textContent = addressLine(s);
    const note = notReadyNote(s.mail);
    $('mail-not-ready').textContent = note;
    $('mail-not-ready').hidden = note === '';
    $('mail-from').textContent = s.mail?.from ?? words('account-mail.from-unset');
    $('mail-address-label').textContent = words(s.address ? 'account-mail.new-label' : 'account-mail.label');
    $('mail-remove').hidden = !s.address;
    $('mail-code-form').hidden = !s.pending;
    $('mail-pending').textContent = pendingLine(s.pending);
    if (s.pending) sentTo = s.pending.address;
    // The choices are for an address confirmed: said so rather than left unexplained.
    // Unchecked while there is no address: none of them is sent then.
    for (const id of ['mail-login', 'mail-review']) $(id).disabled = !s.address;
    $('mail-login').checked = Boolean(s.address) && s.login;
    $('mail-review').checked = Boolean(s.address) && s.review;
    $('mail-choices-hint').textContent = words(s.address ? 'account-mail.choices.on' : 'account-mail.choices.off');
  }

  async function load() {
    const res = await send('/notices', undefined, load);
    if (!res.ok) {
      status(said(res, words('account-mail.load-err')), 'error');
      return;
    }
    show(res);
  }

  $('mail-review-label').textContent = reviewChoice(me.can);
  // Admins get the security notices too, not among the choices (security-status.md §13).
  $('mail-security-note').textContent = securityNote(me.can);
  $('mail-security-note').hidden = $('mail-security-note').textContent === '';
  $('mail-notices').hidden = false;
  await load();

  $('mail-address-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const address = $('mail-address').value.trim();
    if (!validAddress(address)) {
      problem('mail-address', 'mail-address-error', address === '' ? words('account-mail.err.empty') : words('account-mail.err.invalid', { address }));
      $('mail-address').focus();
      return;
    }
    problem('mail-address', 'mail-address-error', '');
    status(words('account-mail.sending'));
    const res = await weighty('/notices/address', { address });
    if (!res.ok) {
      if (res.reason === 'notice-invalid') {
        problem('mail-address', 'mail-address-error', said(res, words('account-mail.send.bad')));
        $('mail-address').focus();
        status('');
      } else if (res.reason === 'mail-not-ready') {
        // Why is said once, above the form (#mail-not-ready), shown now if this page did not know yet.
        await load();
        status(words('account-mail.send.not-ready'), 'error');
      } else {
        status(said(res, words('account-mail.send.failed')), 'error');
      }
      return;
    }
    sentTo = res.sent;
    $('mail-address').value = '';
    show(res);
    status(words('account-mail.send.done'), 'ok');
    $('mail-code').value = '';
    $('mail-code').focus();
  });

  $('mail-code-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const code = plainCode($('mail-code').value);
    if (!/^\d{6}$/.test(code)) {
      problem('mail-code', 'mail-code-error', words('account-mail.code.empty'));
      $('mail-code').focus();
      return;
    }
    const res = await send('/notices/confirm', { code });
    if (!res.ok) {
      if (res.reason === 'code-failed' && res.left > 0) {
        problem('mail-code', 'mail-code-error', said(res, words('account-mail.code.wrong')));
        $('mail-code').select();
      } else {
        // Gone (too many wrong codes, or past its time): back to the address, which is kept on the page.
        problem('mail-code', 'mail-code-error', '');
        status(said(res, words('account-mail.code.expired')), 'error');
        await load();
        $('mail-address').value = sentTo;
        $('mail-address').focus();
      }
      return;
    }
    problem('mail-code', 'mail-code-error', '');
    show(res);
    status(words('account-mail.confirmed', { address: res.address }), 'ok');
    await admins();
  });

  $('mail-code-cancel').addEventListener('click', async () => {
    // Keeping the address confirmed (if any): the one waiting goes, without asking who one is.
    const res = await send('/notices/address', { address: state?.address ?? '' });
    if (res.ok) show(res);
    problem('mail-code', 'mail-code-error', '');
    status(res.ok ? words('account-mail.canceled') : said(res, words('account-mail.cancel-err')), res.ok ? '' : 'error');
    $('mail-address').focus();
  });

  $('mail-remove').addEventListener('click', async () => {
    if (state?.address && !window.confirm(removeQuestion(state.address, me.can))) return;
    const res = await weighty('/notices/address', { address: '' });
    if (res.ok) show(res);
    status(res.ok ? words('account-mail.removed') : said(res, words('account-mail.remove-err')), res.ok ? 'ok' : 'error');
    if (res.ok) await admins();
  });

  for (const id of ['mail-login', 'mail-review']) {
    $(id).addEventListener('change', async () => {
      const res = await weighty('/notices/choices', { login: $('mail-login').checked, review: $('mail-review').checked });
      if (!res.ok) {
        // As it was: the server did not change it.
        $('mail-login').checked = state.login;
        $('mail-review').checked = state.review;
        status(said(res, words('account-mail.save-err')), 'error');
        return;
      }
      show(res);
      status(words('account-mail.saved'), 'ok');
      await admins();
    });
  }

  // Admins: how this server sends, the last notice not sent, and where each person's go.
  async function admins() {
    if (!me.can.includes('admin')) return;
    const res = await send('/notices/mail');
    if (!res.ok) return;
    $('mail-admin').hidden = false;
    $('mail-via').textContent = viaLine(res.mail);
    // That the server cannot send now is said once, above the form (#mail-not-ready), to admins too.
    $('mail-last').textContent = lastLine(res.lastFailed, res.lastSent);
    $('mail-last').className = res.lastFailed && !(res.lastSent > res.lastFailed.at) ? 'notify-error' : '';
    $('mail-people').replaceChildren(...res.people.map((p) => {
      const li = document.createElement('li');
      const head = Object.assign(document.createElement('span'), { className: 'post-side' });
      head.append(
        Object.assign(document.createElement('span'), { className: 'post-title', textContent: p.name }),
        Object.assign(document.createElement('span'), { className: 'post-meta', textContent: words('account-mail.person.row', { role: ROLE_NAMES[p.role] ?? p.role, detail: personLine(p) }) }),
      );
      li.append(head);
      return li;
    }));
  }
  await admins();
}
