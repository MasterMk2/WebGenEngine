// The words of one's e-mail notices on the account page (docs/design/mail.md §17), without the page:
// what the server's answers say, as the person reads it. account-mail.mjs puts them on the page.

import { timeLabel, validAddress } from './inquiries-core.mjs';

export { validAddress };

/** Why the server cannot send now (the state's reason), as an admin reads it. */
const NOT_READY = {
  'no-from': '送信者のアドレスが決まっていません（公開サイトのアドレスがドメイン名でないため）。サーバー管理者に、送信者のアドレス（mailFrom）の設定を依頼してください。',
  'no-mail-function': 'PHP のメール送信機能（mail 関数）が無効になっています。サーバー管理者に相談してください。',
  'no-sendmail': 'メール送信プログラム（sendmail）が設定されていません。サーバー管理者に相談してください。',
  'no-sendmail-program': 'メール送信プログラム（sendmail）が見つかりません。サーバー管理者に相談してください。',
  'smtp-no-tls': 'SMTP での送信に必要な PHP の機能（openssl）がありません。サーバー管理者に相談してください。',
  'smtp-no-socket': 'SMTP での送信に必要な PHP の機能（ネットワーク接続）が無効になっています。サーバー管理者に相談してください。',
};

/** Why a notice was not sent (mail.md §15.3, §16.4). */
const NOT_SENT = {
  limit: '1 時間あたりの上限に達したため、送信しませんでした',
  'not-tried': '直前の送信でメールサーバーが応答しなかったため、送信を見送りました',
  'not-ready': 'このサーバーは現在メールを送信できない状態です',
  'mail-failed': 'サーバーのメール送信機能が受け付けませんでした',
  error: '送信の途中で停止しました',
  'smtp-connect': 'SMTP サーバーに接続できませんでした',
  'smtp-no-starttls': 'SMTP サーバーが暗号化（STARTTLS）に対応していません',
  'smtp-tls': 'SMTP サーバーとの暗号化に失敗しました（証明書を確認できません）',
  'smtp-auth': 'SMTP サーバーの認証に失敗しました（ユーザー名かパスワードが違います）',
  'smtp-rejected': 'SMTP サーバーがメールを受け付けませんでした',
  'smtp-timeout': 'SMTP サーバーから応答がありませんでした',
  'smtp-protocol': 'SMTP サーバーとの通信が途中で切れました',
  'smtp-message': 'メールの形が正しくありませんでした',
};

/** Which notice. */
const KINDS = {
  confirm: '確認コード',
  changed: '通知先の変更のお知らせ',
  'login-off': 'ログインの通知の停止のお知らせ',
  login: 'ログインの通知',
  'review-request': '公開の依頼の通知',
  'review-rejected': '差し戻しの通知',
  'review-published': '公開の通知',
  form: 'お問い合わせの通知',
};

const SECURITY = { starttls: 'STARTTLS', tls: 'TLS' };

/** Where notices go, in one line: the address confirmed, or none. */
export function addressLine(state) {
  if (state?.address) return `通知先：${state.address}（確認済み）`;
  return 'メールアドレスは未登録です。';
}

/** The address waiting for its code, and until when. */
export function pendingLine(pending) {
  if (!pending) return '';
  return `${pending.address} に確認コードを送信しました。メールに書かれた 6 桁のコードを、${timeLabel(pending.until)} までに入力してください。`;
}

/** What the page says when this server cannot send now, or '' when it can. */
export function notReadyNote(mail) {
  if (!mail || mail.ready) return '';
  return `このサーバーでは現在メールを送信できません。登録しても通知は届きません。${NOT_READY[mail.reason] ?? '管理者に連絡してください。'}`;
}

/** Why a notice was not sent, in words. */
export function notSentWhy(reason) {
  return NOT_SENT[reason] ?? NOT_SENT.error;
}

/** How this server sends, for admins (mail.md §15.4). */
export function viaLine(mail) {
  if (mail?.via === 'smtp' && mail.smtp) {
    const s = mail.smtp;
    return `SMTP（${s.host}、ポート ${s.port}、${SECURITY[s.security] ?? s.security}${s.auth ? '、認証あり' : ''}）で送信しています。SMTP は、外部のメールサーバーを経由して送信する方法です。設定はサーバー管理者がサーバーの設定ファイル（settings.php）で行います。`;
  }
  return 'このサーバーの PHP のメール送信機能（mail 関数）で送信しています。外部のメールサーバー（SMTP）を使う設定は、サーバー管理者がサーバーの設定ファイル（settings.php）で行います。';
}

/** The last notice not sent and whether one went since, for admins. */
export function lastLine(lastFailed, lastSent) {
  if (!lastFailed) return lastSent ? `送信できなかった通知はありません（最後の送信：${timeLabel(lastSent)}）。` : 'まだ通知を送信していません。';
  const base = `最後に送信できなかった通知：${timeLabel(lastFailed.at)}、${KINDS[lastFailed.kind] ?? '通知'}（${notSentWhy(lastFailed.reason)}）。`;
  return lastSent && lastSent > lastFailed.at ? `${base}その後の通知は送信できています（${timeLabel(lastSent)}）。` : base;
}

/** One person's line in the admins' list: where their notices go, and which. */
export function personLine(p) {
  const where = p.address ? p.address : p.pending ? '未登録（確認待ち）' : '未登録';
  const which = p.address ? `・${[p.login ? 'ログイン' : '', p.review ? '公開の依頼' : ''].filter(Boolean).join('と') || '通知なし'}` : '';
  return `${where}${which}${p.disabled ? '・無効のユーザー' : ''}`;
}

/** What the review notices are, for whom (writers are told of answers; editors and admins of requests). */
export function reviewChoice(can) {
  return (can ?? []).includes('publish')
    ? '公開の依頼が届いたとき（書き手からの依頼）'
    : '公開の依頼が差し戻されたとき・公開されたとき';
}

/** A code as people type it: full-width digits made plain, spaces and hyphens aside. */
export function plainCode(text) {
  return String(text ?? '').replace(/[０-９]/g, (d) => String.fromCharCode(d.charCodeAt(0) - 0xfee0)).replace(/[\s-]+/g, '');
}
