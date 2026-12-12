// One's e-mail notices on the account page (docs/design/mail.md §17): the address notices go to,
// confirmed with a code sent to it; which notices; and for admins, how this server sends and where
// each person's notices go. account.mjs starts it, giving its way of sending (a session that ran out
// offers to sign in again) and of asking who one is before a weighty change (403 reauth).

import { addressLine, lastLine, notReadyNote, pendingLine, personLine, plainCode, removeQuestion, reviewChoice, securityNote, validAddress, viaLine } from './account-mail-core.mjs';
import { ROLE_NAMES, said } from './session.mjs';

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
    $('mail-from').textContent = s.mail?.from ?? '未設定';
    $('mail-address-label').textContent = s.address ? '新しいメールアドレス' : 'メールアドレス';
    $('mail-remove').hidden = !s.address;
    $('mail-code-form').hidden = !s.pending;
    $('mail-pending').textContent = pendingLine(s.pending);
    if (s.pending) sentTo = s.pending.address;
    // The choices are for an address confirmed: said so rather than left unexplained.
    // Unchecked while there is no address: none of them is sent then.
    for (const id of ['mail-login', 'mail-review']) $(id).disabled = !s.address;
    $('mail-login').checked = Boolean(s.address) && s.login;
    $('mail-review').checked = Boolean(s.address) && s.review;
    $('mail-choices-hint').textContent = s.address ? '変更はすぐに保存されます。ログインの通知を止めるときは、パスワードをもう一度確認します。' : 'メールアドレスを登録して確認すると選べます。';
  }

  async function load() {
    const res = await send('/notices', undefined, load);
    if (!res.ok) {
      status(said(res, 'メール通知の設定を読み込めませんでした。'), 'error');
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
      problem('mail-address', 'mail-address-error', address === '' ? 'メールアドレスを入力してください。' : `「${address}」は通知先にできません。英数字と . _ + - の名前、@、ドメイン名（example.jp など）の形で入力してください。`);
      $('mail-address').focus();
      return;
    }
    problem('mail-address', 'mail-address-error', '');
    status('送信しています…');
    const res = await weighty('/notices/address', { address });
    if (!res.ok) {
      if (res.reason === 'notice-invalid') {
        problem('mail-address', 'mail-address-error', said(res, '通知先にできないアドレスです。'));
        $('mail-address').focus();
        status('');
      } else if (res.reason === 'mail-not-ready') {
        // Why is said once, above the form (#mail-not-ready), shown now if this page did not know yet.
        await load();
        status('メールアドレスの確認コードを送信できませんでした。理由は、上に表示しています。', 'error');
      } else {
        status(said(res, 'メールアドレスの確認コードを送信できませんでした。'), 'error');
      }
      return;
    }
    sentTo = res.sent;
    $('mail-address').value = '';
    show(res);
    status('メールアドレスの確認コードを送信しました。', 'ok');
    $('mail-code').value = '';
    $('mail-code').focus();
  });

  $('mail-code-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const code = plainCode($('mail-code').value);
    if (!/^\d{6}$/.test(code)) {
      problem('mail-code', 'mail-code-error', 'メールに届いた確認コード（6 桁の数字）を入力してください。');
      $('mail-code').focus();
      return;
    }
    const res = await send('/notices/confirm', { code });
    if (!res.ok) {
      if (res.reason === 'code-failed' && res.left > 0) {
        problem('mail-code', 'mail-code-error', said(res, 'メールに届いた確認コードと違います。'));
        $('mail-code').select();
      } else {
        // Gone (too many wrong codes, or past its time): back to the address, which is kept on the page.
        problem('mail-code', 'mail-code-error', '');
        status(said(res, 'もう一度、メールアドレスの確認コードを送信してください。'), 'error');
        await load();
        $('mail-address').value = sentTo;
        $('mail-address').focus();
      }
      return;
    }
    problem('mail-code', 'mail-code-error', '');
    show(res);
    status(`${res.address} を通知先にしました。この端末からのログインは通知しません。`, 'ok');
    await admins();
  });

  $('mail-code-cancel').addEventListener('click', async () => {
    // Keeping the address confirmed (if any): the one waiting goes, without asking who one is.
    const res = await send('/notices/address', { address: state?.address ?? '' });
    if (res.ok) show(res);
    problem('mail-code', 'mail-code-error', '');
    status(res.ok ? 'キャンセルしました。' : said(res, 'キャンセルできませんでした。'), res.ok ? '' : 'error');
    $('mail-address').focus();
  });

  $('mail-remove').addEventListener('click', async () => {
    if (state?.address && !window.confirm(removeQuestion(state.address, me.can))) return;
    const res = await weighty('/notices/address', { address: '' });
    if (res.ok) show(res);
    status(res.ok ? 'メールアドレスを削除しました。' : said(res, '削除できませんでした。'), res.ok ? 'ok' : 'error');
    if (res.ok) await admins();
  });

  for (const id of ['mail-login', 'mail-review']) {
    $(id).addEventListener('change', async () => {
      const res = await weighty('/notices/choices', { login: $('mail-login').checked, review: $('mail-review').checked });
      if (!res.ok) {
        // As it was: the server did not change it.
        $('mail-login').checked = state.login;
        $('mail-review').checked = state.review;
        status(said(res, '変更できませんでした。'), 'error');
        return;
      }
      show(res);
      status('通知の設定を保存しました。', 'ok');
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
        Object.assign(document.createElement('span'), { className: 'post-meta', textContent: `${ROLE_NAMES[p.role] ?? p.role}・${personLine(p)}` }),
      );
      li.append(head);
      return li;
    }));
  }
  await admins();
}
