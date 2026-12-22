// The words of one's e-mail notices on the account page (docs/design/mail.md §17), without the page:
// what the server's answers say, as the person reads it. account-mail.mjs puts them on the page.

import { timeLabel, validAddress } from './inquiries-core.mjs';
import { words } from './words.mjs';

export { validAddress };

/**
 * Why the server cannot send now (the state's reason), as an admin reads it: the plain words, then
 * for the server's administrator the setting （設定名: …） or what PHP says （詳細: …） (wording.md
 * §3.5). As inquiries-core.mjs and FormNotices.php say them.
 */
const NOT_READY = {
  'no-from': 'account-mail.ready.no-from',
  'no-mail-function': 'account-mail.ready.no-mail',
  'no-sendmail': 'account-mail.ready.no-sm',
  'no-sendmail-program': 'account-mail.ready.no-prog',
  'smtp-no-tls': 'account-mail.ready.no-tls',
  'smtp-no-socket': 'account-mail.ready.no-sock',
};

/** Why a notice was not sent (mail.md §15.3, §16.4), by the server's own names of the reasons (Mail::send, Smtp, Notices::send). */
const NOT_SENT = {
  limit: 'account-mail.why.limit',
  'not-tried': 'account-mail.why.not-tried',
  'not-ready': 'account-mail.why.not-ready',
  'mail-failed': 'account-mail.why.mail-fail',
  error: 'account-mail.why.error',
  'smtp-connect': 'account-mail.why.smtp-conn',
  'smtp-no-starttls': 'account-mail.why.smtp-tls0',
  'smtp-tls': 'account-mail.why.smtp-tls',
  'smtp-auth': 'account-mail.why.smtp-auth',
  'smtp-rejected': 'account-mail.why.smtp-rej',
  'smtp-timeout': 'account-mail.why.smtp-time',
  'smtp-protocol': 'account-mail.why.smtp-prot',
  'smtp-message': 'account-mail.why.smtp-msg',
};

/** Which notice. */
const KINDS = {
  confirm: 'account-mail.kind.confirm',
  changed: 'account-mail.kind.changed',
  'login-off': 'account-mail.kind.login-off',
  login: 'account-mail.kind.login',
  'review-request': 'account-mail.kind.rev-req',
  'review-rejected': 'account-mail.kind.rev-rej',
  'review-published': 'account-mail.kind.rev-pub',
  form: 'account-mail.kind.form',
  security: 'account-mail.kind.security',
};

const SECURITY = { starttls: 'STARTTLS', tls: 'TLS' };

/** Where notices go, in one line: the address confirmed, or none. */
export function addressLine(state) {
  if (state?.address) return words('account-mail.addr.set', { address: state.address });
  return words('account-mail.addr.none');
}

/** The address waiting for its code, and until when. */
export function pendingLine(pending) {
  if (!pending) return '';
  return words('account-mail.pending', { address: pending.address, until: timeLabel(pending.until) });
}

/** What the page says when this server cannot send now, or '' when it can. */
export function notReadyNote(mail) {
  if (!mail || mail.ready) return '';
  return words('account-mail.ready.note', { message: words(NOT_READY[mail.reason] ?? 'account-mail.ready.other') });
}

/** Why a notice was not sent, in words. */
export function notSentWhy(reason) {
  return words(NOT_SENT[reason] ?? NOT_SENT.error);
}

/** How this server sends, for admins (mail.md §15.4). */
export function viaLine(mail) {
  if (mail?.via === 'smtp' && mail.smtp) {
    const s = mail.smtp;
    return words('account-mail.via.smtp', {
      host: s.host,
      port: s.port,
      security: SECURITY[s.security] ?? s.security,
      auth: s.auth ? words('account-mail.via.auth') : '',
    });
  }
  return words('account-mail.via.local');
}

/** The last notice not sent and whether one went since, for admins. */
export function lastLine(lastFailed, lastSent) {
  if (!lastFailed) return lastSent ? words('account-mail.last.ok', { time: timeLabel(lastSent) }) : words('account-mail.last.none');
  const base = words('account-mail.last.failed', {
    time: timeLabel(lastFailed.at),
    kind: words(KINDS[lastFailed.kind] ?? 'account-mail.kind.default'),
    why: notSentWhy(lastFailed.reason),
  });
  return lastSent && lastSent > lastFailed.at ? words('account-mail.last.after', { base, time: timeLabel(lastSent) }) : base;
}

/** One person's line in the admins' list: where their notices go, and which. */
export function personLine(p) {
  const where = p.address ? p.address : words(p.pending ? 'account-mail.person.pend' : 'account-mail.person.none');
  const items = [p.login ? words('account-mail.person.login') : '', p.review ? words('account-mail.person.review') : ''].filter(Boolean).join(words('account-mail.person.and')) || words('account-mail.person.quiet');
  const which = p.address ? words('account-mail.person.which', { items }) : '';
  const off = p.disabled ? words('account-mail.person.off') : '';
  return `${where}${which}${off}`;
}

/** What the review notices are, for whom (writers are told of answers; editors and admins of requests). */
export function reviewChoice(can) {
  return words((can ?? []).includes('publish') ? 'account-mail.rev.publish' : 'account-mail.rev.writer');
}

/**
 * For admins: the security notices, which are not among the choices (security-status.md §13): sent
 * to every admin with an address confirmed, and not to be turned off. '' for the others.
 */
export function securityNote(can) {
  return (can ?? []).includes('admin') ? words('account-mail.sec-note') : '';
}

/** Asked before the address is deleted: what will no longer come (for an admin, the security notices too). */
export function removeQuestion(address, can) {
  const what = words((can ?? []).includes('admin') ? 'account-mail.rem.admin' : 'account-mail.rem.user');
  return words('account-mail.rem.ask', { address, what });
}

/** A code as people type it: full-width digits made plain, spaces and hyphens aside. */
export function plainCode(text) {
  return String(text ?? '').replace(/[０-９]/g, (d) => String.fromCharCode(d.charCodeAt(0) - 0xfee0)).replace(/[\s-]+/g, '');
}
