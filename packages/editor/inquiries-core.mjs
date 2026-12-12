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
  return field.value === '' ? '（未入力）' : field.value;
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
    where: `${timeLabel(item.at)}・ページ「${item.pageTitle}」のフォーム「${item.form}」`,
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
  if (kept >= limit) return `${base}上限に達したため、新しいお問い合わせを受け付けていません。対応済みのものを削除してください。`;
  if (kept >= limit * 0.9) return `${base}もうすぐ上限に達します。対応済みのものを削除してください。`;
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
  if (!notify?.on) return 'メール通知：オフ（お問い合わせはこの一覧で確認します）';
  return notify.content ? 'メール通知：オン（お問い合わせの内容を含めて通知します）' : 'メール通知：オン（届いたことだけを通知します。内容はこの一覧で確認します）';
}

const FAILED_WHY = {
  'mail-failed': 'サーバーのメール送信機能が受け付けませんでした',
  'not-ready': 'このサーバーは現在メールを送信できない状態です',
  // Through SMTP (docs/design/mail.md §16.4).
  'smtp-connect': '外部のメールサーバー（SMTP）に接続できませんでした',
  'smtp-no-starttls': '外部のメールサーバー（SMTP）が暗号化に対応していません',
  'smtp-tls': '外部のメールサーバー（SMTP）との暗号化に失敗しました（証明書を確認できません）',
  'smtp-auth': '外部のメールサーバー（SMTP）の認証に失敗しました',
  'smtp-rejected': '外部のメールサーバー（SMTP）がメールを受け付けませんでした',
  'smtp-timeout': '外部のメールサーバー（SMTP）から応答がありませんでした',
  'smtp-protocol': '外部のメールサーバー（SMTP）との通信が途中で切れました',
  'smtp-message': 'メールの形式が正しくありませんでした',
};

/** Why a notice was not sent, in words. */
export function failedWhy(reason) {
  return FAILED_WHY[reason] ?? '送信の途中で停止しました';
}

/** The words over the list when the last notice could not be sent; admins are told where to look. */
export function failedNote(failed, isAdmin) {
  if (!failed) return '';
  const base = `最後のメール通知を送信できませんでした（${timeLabel(failed.at)}。${failedWhy(failed.reason)}）。お問い合わせはこの一覧で確認してください。`;
  return isAdmin ? `${base}「メール通知」の「テストメールを送信」で、メールを送信できるか確認できます。` : `${base}続くときは管理者に連絡してください。`;
}

/** A message's mark in the list: its notice not sent, or waiting for the hour's to have room. */
export function noticeLabel(state) {
  if (state === 'failed') return '通知を送信できませんでした';
  if (state === 'held') return '通知待ち（1 時間の上限のため、あとでまとめて送信）';
  return '';
}

// The server's own words for the same reasons (FormNotices.php's MESSAGES), which the test button
// shows in the same panel: the plain words, then for the server's administrator the setting
// （設定名: …） or what PHP says （詳細: …） (wording.md, after §3.5).
const NOT_READY = {
  'no-from': 'このサーバーでは、現在メールを送信できません。送信者のアドレスが設定されていません（公開サイトのアドレスがドメイン名でないため）。サーバー管理者に、送信者のアドレスの設定を依頼してください（設定名: settings.php の mailFrom）',
  'no-mail-function': 'このサーバーでは、現在メールを送信できません。サーバーのメール送信機能が無効になっています。サーバー管理者に相談してください（詳細: PHP の mail 関数が無効）',
  'no-sendmail': 'このサーバーでは、現在メールを送信できません。メール送信プログラムが設定されていません。サーバー管理者に相談してください（設定名: PHP の sendmail_path）',
  'no-sendmail-program': 'このサーバーでは、現在メールを送信できません。メール送信プログラムが見つかりません。サーバー管理者に相談してください（設定名: PHP の sendmail_path）',
  'smtp-no-tls': 'このサーバーでは、現在メールを送信できません。外部のメールサーバー（SMTP）への送信に必要なサーバーの機能がありません。サーバー管理者に相談してください（詳細: PHP の openssl 拡張が無い）',
  'smtp-no-socket': 'このサーバーでは、現在メールを送信できません。外部のメールサーバー（SMTP）への接続が、このサーバーで無効になっています。サーバー管理者に相談してください（詳細: PHP の stream_socket_client が無効）',
};

/** What the settings say when this server cannot send now, or '' when it can. */
export function mailStateNote(mail) {
  if (!mail || mail.ready) return '';
  return `${NOT_READY[mail.reason] ?? NOT_READY['no-sendmail']}。通知をオンにしても届きません。`;
}

// ------------------------------------------------------------ the CSV of them all (forms.md §7.2)

/** The CSV's file name as the server says it (Content-Disposition), else a plain one. */
export function csvName(disposition) {
  const m = /filename="([A-Za-z0-9._-]+\.csv)"/.exec(String(disposition ?? ''));
  return m ? m[1] : 'inquiries.csv';
}

/** What the list says once the CSV is saved: how many, and that it holds personal data. */
export function csvDone(name, count) {
  const n = Number.isInteger(count) && count >= 0 ? `・${count} 件` : '';
  return `ダウンロードしました（${name}${n}）。個人情報を含むファイルのため、使い終わったら削除してください。`;
}

/** How the last notice went, for the settings. */
export function lastNote(last) {
  if (!last) return 'まだ通知を送信していません。';
  const what = `${timeLabel(last.at)}（${last.count} 件分）`;
  if (last.state === 'sent') return `最後の通知：${what}、サーバーのメール送信機能に渡しました。`;
  if (last.state === 'sending') return `最後の通知：${what}、送信中です。`;
  return `最後の通知：${what}、送信できませんでした（${failedWhy(last.reason)}）。`;
}
