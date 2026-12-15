// What the list of messages from the site's forms shows (inquiries.html, docs/design/forms.md §7),
// apart from the DOM so that node can test it. Everything shown here was typed by anyone on the
// published site: the page puts it in with textContent only, never as HTML.

import { words } from './words.mjs';

/** The message the address asks for (#i=<number>), or null for the list. */
export function idInAddress(hash) {
  const m = /^#i=([1-9][0-9]{0,11})$/.exec(hash);
  return m ? Number(m[1]) : null;
}

const pad = (n) => String(n).padStart(2, '0');

/** When it came, in the browser's own time: 2026年12月2日 14:05. */
export function timeLabel(ms) {
  const d = new Date(ms);
  return words('inquiry.time', {
    year: d.getFullYear(),
    month: d.getMonth() + 1,
    day: d.getDate(),
    hour: d.getHours(),
    minute: pad(d.getMinutes()),
  });
}

/** A field's value as words: a check box's as checked or not, an empty one as such. */
export function valueText(field) {
  if (field.type === 'checkbox') return words(field.value === 'on' ? 'inquiry.value.checked' : 'inquiry.value.unchecked');
  return field.value === '' ? words('inquiry.value.empty') : field.value;
}

// An e-mail address plain enough to put in a mailto: link as it is (the server took it as the
// browser does; this is narrower, so an address with other signs gets no link rather than a wrong one).
// No "%": in a mailto: link "%2C" is another address and "%0A" a new line (RFC 6068).
const PLAIN_EMAIL = /^[A-Za-z0-9._+-]{1,64}@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+$/;

/** A mailto: link to the first e-mail address written, or null. */
export function replyHref(fields) {
  const email = fields.find((f) => f.type === 'email' && PLAIN_EMAIL.test(f.value ?? ''));
  return email ? `mailto:${email.value}` : null;
}

/** The line a message has in the list: who (or that no name was written) and where it came from. */
export function listLine(item) {
  return {
    who: item.who !== '' ? item.who : words('inquiry.list.no-who'),
    where: words('inquiry.list.where', { time: timeLabel(item.at), page: item.pageTitle, form: item.form }),
    summary: item.summary,
  };
}

/** The name a message is shown under: the first line or e-mail address written, else the form's. */
export function titleOf(fields) {
  const first = fields.find((f) => (f.type === 'text' || f.type === 'email') && f.value !== '');
  return first ? first.value : words('inquiry.heading');
}

/** What is said of how many are kept: and, near the limit, that new ones will be refused. */
export function keptNote(kept, limit) {
  const base = words('inquiry.kept.base', { count: kept, limit });
  if (kept >= limit) return words('inquiry.kept.full', { base });
  if (kept >= limit * 0.9) return words('inquiry.kept.near', { base });
  return base;
}

// ------------------------------------------------------------ the e-mail notices (docs/design/mail.md §4)

/** Recipients at most, as the server (FormNotices::MAX_RECIPIENTS). */
export const MAX_RECIPIENTS = 5;
// An address a notice may go to, as the server's Mail::validAddress: plain letters, digits and
// . _ + - before the @, a domain name with a dot (the same cases: server/fixtures/mail-addresses.json).
const ADDRESS = /^(?=.{3,254}$)[A-Za-z0-9_+-]+(?:\.[A-Za-z0-9_+-]+)*@(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+(?:[A-Za-z][A-Za-z0-9-]{0,61}[A-Za-z0-9]|xn--[A-Za-z0-9-]{1,59})$/;

/** Whether an address is one the server sends to. */
export function validAddress(address) {
  return ADDRESS.test(address) && !/\.\.|^\.|\.@|@-|-\./.test(address);
}

/**
 * The addresses typed in the box: one a line, or separated by commas or spaces; wide letters read
 * as narrow ones (ｉｎｆｏ＠ → info@). With the first problem the server would find, in its words.
 */
export function readRecipients(text) {
  const to = String(text).normalize('NFKC').split(/[\s,;、，；]+/).filter((a) => a !== '');
  if (to.length > MAX_RECIPIENTS) return { to, problem: 'too-many', message: words('inquiry.to.too-many', { max: MAX_RECIPIENTS }) };
  const seen = new Set();
  for (const address of to) {
    if (!validAddress(address)) {
      return { to, problem: 'invalid-address', address, message: words('inquiry.to.invalid', { address }) };
    }
    if (seen.has(address.toLowerCase())) return { to, problem: 'address-twice', address, message: words('inquiry.to.twice', { address }) };
    seen.add(address.toLowerCase());
  }
  return { to, problem: null, message: '' };
}

/** The line everyone who sees the list reads: whether people are told by e-mail, and how much. */
export function notifyLine(notify) {
  if (!notify?.on) return words('inquiry.notify.line-off');
  return words(notify.content ? 'inquiry.notify.line-full' : 'inquiry.notify.line-brief');
}

const FAILED_WHY = {
  'mail-failed': 'inquiry.why.mail-failed',
  'not-ready': 'inquiry.why.not-ready',
  // Through SMTP (docs/design/mail.md §16.4).
  'smtp-connect': 'inquiry.why.smtp-connect',
  'smtp-no-starttls': 'inquiry.why.smtp-starttls',
  'smtp-tls': 'inquiry.why.smtp-tls',
  'smtp-auth': 'inquiry.why.smtp-auth',
  'smtp-rejected': 'inquiry.why.smtp-reject',
  'smtp-timeout': 'inquiry.why.smtp-timeout',
  'smtp-protocol': 'inquiry.why.smtp-proto',
  'smtp-message': 'inquiry.why.smtp-message',
};

/** Why a notice was not sent, in words. */
export function failedWhy(reason) {
  return words(FAILED_WHY[reason] ?? 'inquiry.why.default');
}

/** The words over the list when the last notice could not be sent; admins are told where to look. */
export function failedNote(failed, isAdmin) {
  if (!failed) return '';
  const base = words('inquiry.failed.base', { time: timeLabel(failed.at), reason: failedWhy(failed.reason) });
  return words(isAdmin ? 'inquiry.failed.admin' : 'inquiry.failed.other', { base });
}

/** A message's mark in the list: its notice not sent, or waiting for the hour's to have room. */
export function noticeLabel(state) {
  if (state === 'failed') return words('inquiry.notice.failed');
  if (state === 'held') return words('inquiry.notice.held');
  return '';
}

// The server's own words for the same reasons (FormNotices.php's MESSAGES), which the test button
// shows in the same panel: the plain words, then for the server's administrator the setting
// （設定名: …） or what PHP says （詳細: …） (wording.md, after §3.5).
const NOT_READY = {
  'no-from': 'inquiry.ready.no-from',
  'no-mail-function': 'inquiry.ready.no-mail',
  'no-sendmail': 'inquiry.ready.no-sm',
  'no-sendmail-program': 'inquiry.ready.no-sm-prog',
  'smtp-no-tls': 'inquiry.ready.smtp-tls',
  'smtp-no-socket': 'inquiry.ready.smtp-sock',
};

/** What the settings say when this server cannot send now, or '' when it can. */
export function mailStateNote(mail) {
  if (!mail || mail.ready) return '';
  return words('inquiry.ready.note', { message: words(NOT_READY[mail.reason] ?? NOT_READY['no-sendmail']) });
}

// ------------------------------------------------------------ the CSV of them all (forms.md §7.2)

/** The CSV's file name as the server says it (Content-Disposition), else a plain one. */
export function csvName(disposition) {
  const m = /filename="([A-Za-z0-9._-]+\.csv)"/.exec(String(disposition ?? ''));
  return m ? m[1] : 'inquiries.csv';
}

/** What the list says once the CSV is saved: how many, and that it holds personal data. */
export function csvDone(name, count) {
  const countPart = Number.isInteger(count) && count >= 0 ? words('inquiry.export.count', { count }) : '';
  return words('inquiry.export.done', { name, countPart });
}

/** How the last notice went, for the settings. */
export function lastNote(last) {
  if (!last) return words('inquiry.last.none');
  const what = words('inquiry.last.what', { time: timeLabel(last.at), count: last.count });
  if (last.state === 'sent') return words('inquiry.last.sent', { what });
  if (last.state === 'sending') return words('inquiry.last.sending', { what });
  return words('inquiry.last.failed', { what, reason: failedWhy(last.reason) });
}
