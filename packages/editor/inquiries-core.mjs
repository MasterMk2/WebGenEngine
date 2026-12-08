// What the list of messages from the site's forms shows (inquiries.html, docs/design/forms.md §7),
// apart from the DOM so that node can test it. Everything shown here was typed by anyone on the
// published site: the page puts it in with textContent only, never as HTML.

/** The message the address asks for (#i=<number>), or null for the list. */
export function idInAddress(hash) {
  const m = /^#i=([1-9][0-9]{0,11})$/.exec(hash);
  return m ? Number(m[1]) : null;
}

const pad = (n) => String(n).padStart(2, '0');

/** When it came, in the browser's own time: 2026年12月2日 14:05. */
export function timeLabel(ms) {
  const d = new Date(ms);
  return `${d.getFullYear()}年${d.getMonth() + 1}月${d.getDate()}日 ${d.getHours()}:${pad(d.getMinutes())}`;
}

/** A field's value as words: a check box's as checked or not, an empty one as such. */
export function valueText(field) {
  if (field.type === 'checkbox') return field.value === 'on' ? 'チェックあり' : 'チェックなし';
  return field.value === '' ? '（書かれていません）' : field.value;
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
    who: item.who !== '' ? item.who : '（名前やメールアドレスの欄なし）',
    where: `${timeLabel(item.at)}・ページ「${item.pageTitle}」のフォーム ${item.form}`,
    summary: item.summary,
  };
}

/** The name a message is shown under: the first line or e-mail address written, else the form's. */
export function titleOf(fields) {
  const first = fields.find((f) => (f.type === 'text' || f.type === 'email') && f.value !== '');
  return first ? first.value : 'お問い合わせ';
}

/** What is said of how many are kept: and, near the limit, that new ones will be refused. */
export function keptNote(kept, limit) {
  const base = `${kept} 件（未読を含む）。保存できるのは ${limit} 件までです。`;
  if (kept >= limit) return `${base}いっぱいのため、新しいお問い合わせを受け付けていません。済んだものを削除してください。`;
  if (kept >= limit * 0.9) return `${base}もうすぐいっぱいになります。済んだものを削除してください。`;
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
  if (to.length > MAX_RECIPIENTS) return { to, problem: 'too-many', message: `宛先は ${MAX_RECIPIENTS} 件までです` };
  const seen = new Set();
  for (const address of to) {
    if (!validAddress(address)) {
      return { to, problem: 'invalid-address', address, message: `「${address}」は宛先にできません。英数字と . _ + - の名前、@、ドメイン名（example.jp など）の形にしてください` };
    }
    if (seen.has(address.toLowerCase())) return { to, problem: 'address-twice', address, message: `「${address}」が 2 回入っています` };
    seen.add(address.toLowerCase());
  }
  return { to, problem: null, message: '' };
}

/** The line everyone who sees the list reads: whether people are told by e-mail, and how much. */
export function notifyLine(notify) {
  if (!notify?.on) return 'メールの通知：オフ（届いたことは、この一覧で確かめます）';
  return notify.content ? 'メールの通知：オン（お問い合わせの中身も載せて知らせます）' : 'メールの通知：オン（届いたことだけを知らせます。中身はこの一覧で読みます）';
}

const FAILED_WHY = {
  'mail-failed': 'サーバーのメールの仕組みが受け取りませんでした',
  'not-ready': 'このサーバーは、いまメールを送れない状態です',
};

/** Why a notice was not sent, in words. */
export function failedWhy(reason) {
  return FAILED_WHY[reason] ?? '送る途中で止まりました';
}

/** The words over the list when the last notice could not be sent; admins are told where to look. */
export function failedNote(failed, isAdmin) {
  if (!failed) return '';
  const base = `最後のメールの通知を送れませんでした（${timeLabel(failed.at)}。${failedWhy(failed.reason)}）。届いたものは、この一覧で確かめてください。`;
  return isAdmin ? `${base}「メールの通知」の「試しに送る」で、いまメールを送れるか確かめられます。` : `${base}続くときは管理者に知らせてください。`;
}

/** A message's mark in the list: its notice not sent, or waiting for the hour's to have room. */
export function noticeLabel(state) {
  if (state === 'failed') return '通知を送れませんでした';
  if (state === 'held') return '通知待ち（1 時間の上限のため、あとでまとめて）';
  return '';
}

const NOT_READY = {
  'no-from': '送り元のアドレスが決まっていません（公開サイトのアドレスがドメイン名でないため）。運営者が設定（mailFrom）で送り元を決めてください。',
  'no-mail-function': 'このサーバーでは、PHP のメールを送る機能（mail 関数）が止められています。サーバーの運営者に相談してください。',
  'no-sendmail': 'メールを送るプログラム（sendmail）の設定がありません。サーバーの運営者に相談してください。',
  'no-sendmail-program': 'メールを送るプログラム（sendmail）が見つかりません。サーバーの運営者に相談してください。',
};

/** What the settings say when this server cannot send now, or '' when it can. */
export function mailStateNote(mail) {
  if (!mail || mail.ready) return '';
  return `このサーバーでは、いまメールを送れません。${NOT_READY[mail.reason] ?? NOT_READY['no-sendmail']}通知をオンにしても届きません。`;
}

/** How the last notice went, for the settings. */
export function lastNote(last) {
  if (!last) return 'まだ通知を送っていません。';
  const what = `${timeLabel(last.at)}（${last.count} 件分）`;
  if (last.state === 'sent') return `最後の通知：${what}、サーバーのメールの仕組みに渡しました。`;
  if (last.state === 'sending') return `最後の通知：${what}、送っているところです。`;
  return `最後の通知：${what}、送れませんでした（${failedWhy(last.reason)}）。`;
}
