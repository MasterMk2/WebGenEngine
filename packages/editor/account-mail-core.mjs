// The words of one's e-mail notices on the account page (docs/design/mail.md §17), without the page:
// what the server's answers say, as the person reads it. account-mail.mjs puts them on the page.

import { timeLabel, validAddress } from './inquiries-core.mjs';

export { validAddress };

/**
 * Why the server cannot send now (the state's reason), as an admin reads it: the plain words, then
 * for the server's administrator the setting （設定名: …） or what PHP says （詳細: …） (wording.md
 * §3.5). As inquiries-core.mjs and FormNotices.php say them.
 */
const NOT_READY = {
  'no-from': 'このサーバーでは、現在メールを送信できません。送信者のアドレスが設定されていません（公開サイトのアドレスがドメイン名でないため）。サーバー管理者に、送信者のアドレスの設定を依頼してください（設定名: settings.php の mailFrom）',
  'no-mail-function': 'このサーバーでは、現在メールを送信できません。サーバーのメール送信機能が無効になっています。サーバー管理者に相談してください（詳細: PHP の mail 関数が無効）',
  'no-sendmail': 'このサーバーでは、現在メールを送信できません。メール送信プログラムが設定されていません。サーバー管理者に相談してください（設定名: PHP の sendmail_path）',
  'no-sendmail-program': 'このサーバーでは、現在メールを送信できません。メール送信プログラムが見つかりません。サーバー管理者に相談してください（設定名: PHP の sendmail_path）',
  'smtp-no-tls': 'このサーバーでは、現在メールを送信できません。外部のメールサーバー（SMTP）への送信に必要なサーバーの機能がありません。サーバー管理者に相談してください（詳細: PHP の openssl 拡張が無い）',
  'smtp-no-socket': 'このサーバーでは、現在メールを送信できません。外部のメールサーバー（SMTP）への接続が、このサーバーで無効になっています。サーバー管理者に相談してください（詳細: PHP の stream_socket_client が無効）',
};

/** Why a notice was not sent (mail.md §15.3, §16.4). */
const NOT_SENT = {
  limit: '1 時間あたりの上限に達したため、送信しませんでした',
  'not-tried': '直前の送信でメールサーバーが応答しなかったため、送信を見送りました',
  'not-ready': 'このサーバーは現在メールを送信できない状態です',
  'mail-failed': 'サーバーのメール送信機能が受け付けませんでした',
  error: '送信の途中で停止しました',
  'smtp-connect': '外部のメールサーバー（SMTP）に接続できませんでした',
  'smtp-no-starttls': '外部のメールサーバー（SMTP）が暗号化に対応していません',
  'smtp-tls': '外部のメールサーバー（SMTP）との暗号化に失敗しました（証明書を確認できません）',
  'smtp-auth': '外部のメールサーバー（SMTP）の認証に失敗しました（ユーザー名かパスワードが違います）',
  'smtp-rejected': '外部のメールサーバー（SMTP）がメールを受け付けませんでした',
  'smtp-timeout': '外部のメールサーバー（SMTP）から応答がありませんでした',
  'smtp-protocol': '外部のメールサーバー（SMTP）との通信が途中で切れました',
  'smtp-message': 'メールの形式が正しくありませんでした',
};

/** Which notice. */
const KINDS = {
  confirm: 'メールアドレスの確認コード',
  changed: '通知先の変更のお知らせ',
  'login-off': 'ログインの通知の停止のお知らせ',
  login: 'ログインの通知',
  'review-request': '公開の依頼の通知',
  'review-rejected': '差し戻しの通知',
  'review-published': '公開の通知',
  form: 'お問い合わせの通知',
  security: 'セキュリティのお知らせ',
  invite: '招待のメール',
  'invite-accepted': '招待の受け入れのお知らせ',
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
  return `${pending.address} にメールアドレスの確認コードを送信しました。メールに届いた確認コード（6 桁）を、${timeLabel(pending.until)} までに入力してください。`;
}

/** What the page says when this server cannot send now, or '' when it can. */
export function notReadyNote(mail) {
  if (!mail || mail.ready) return '';
  return `${NOT_READY[mail.reason] ?? 'このサーバーでは、現在メールを送信できません。管理者に連絡してください'}。登録しても通知は届きません。`;
}

/** Why a notice was not sent, in words. */
export function notSentWhy(reason) {
  return NOT_SENT[reason] ?? NOT_SENT.error;
}

/** How this server sends, for admins (mail.md §15.4). */
export function viaLine(mail) {
  if (mail?.via === 'smtp' && mail.smtp) {
    const s = mail.smtp;
    return `外部のメールサーバー（SMTP）を経由して送信しています（サーバー: ${s.host}、ポート ${s.port}、暗号化 ${SECURITY[s.security] ?? s.security}${s.auth ? '、認証あり' : ''}）。設定はサーバー管理者が行います（設定名: settings.php の smtp）。`;
  }
  return 'このサーバーのメール送信機能で送信しています。外部のメールサーバー（SMTP）を経由して送信する設定は、サーバー管理者が行います（設定名: settings.php の smtp）。';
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

/**
 * For admins: the security notices, which are not among the choices (security-status.md §13): sent
 * to every admin with an address confirmed, and not to be turned off. '' for the others.
 */
export function securityNote(can) {
  return (can ?? []).includes('admin')
    ? '管理者には、セキュリティのお知らせ（定期実行（cron）の停止、本体ファイルの書き換え、WebGenEngine の更新の失敗と、それぞれの解消）もメールで届きます。この通知は止められません。'
    : '';
}

/** Asked before the address is deleted: what will no longer come (for an admin, the security notices too). */
export function removeQuestion(address, can) {
  const what = (can ?? []).includes('admin') ? 'ログインや公開の依頼の通知と、セキュリティのお知らせ' : 'ログインや公開の依頼の通知';
  return `通知先のメールアドレス（${address}）を削除しますか？\n${what}が届かなくなります。削除したことは、このアドレスに通知します。`;
}

/** A code as people type it: full-width digits made plain, spaces and hyphens aside. */
export function plainCode(text) {
  return String(text ?? '').replace(/[０-９]/g, (d) => String.fromCharCode(d.charCodeAt(0) - 0xfee0)).replace(/[\s-]+/g, '');
}
