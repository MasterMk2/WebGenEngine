// Invitations (docs/design/invites.md), without the page: the link's token as the address carries it,
// the checks made before sending, and the words of the admins' list. invite.mjs and account.mjs put
// them on their pages.

import { timeLabel } from './inquiries-core.mjs';
import { notSentWhy } from './account-mail-core.mjs';

const ROLES = { admin: '管理者', editor: '編集者', writer: '書き手' };
/** The shortest password the server takes (Accounts::MIN_PASSWORD), counted in characters as it counts them. */
export const MIN_PASSWORD = 12;

/**
 * The token in the link's address (#t=…, never sent to the server by the browser: invites.md §3.2),
 * or null when there is none of its form.
 */
export function tokenFrom(hash) {
  const m = /^#t=([A-Za-z0-9_-]{43})$/.exec(hash ?? '');
  return m ? m[1] : null;
}

/** The role in words. */
export function roleName(role) {
  return ROLES[role] ?? role;
}

/**
 * Why the passwords typed are not sent yet, or '' when they may be (the server checks its own rules
 * again, and says them: Accounts::passwordProblem).
 */
export function passwordNote(password, again) {
  if ([...password].length < MIN_PASSWORD) return `パスワードは ${MIN_PASSWORD} 文字以上にしてください。`;
  if (password !== again) return '確認のパスワードが一致しません。同じパスワードをもう一度入力してください。';
  return '';
}

/** What the page says of the invitation the link is for (POST /api/invites/check). */
export function inviteSummary(check) {
  return `ユーザー名 ${check.name}（${roleName(check.role)}）として、編集画面に招待されています。リンクの有効期限は ${timeLabel(check.until)} です。`;
}

/** One invitation in the admins' list: where it stands. */
export function inviteState(invite) {
  if (invite.state === 'accepted') return `受け入れ済み（${timeLabel(invite.acceptedAt)}）`;
  if (invite.state === 'expired') return `期限切れ（${timeLabel(invite.until)} まで）`;
  if (invite.mail && invite.mail !== 'sent') return `送信できませんでした（${notSentWhy(invite.mail)}）`;
  return `招待中（${timeLabel(invite.until)} まで）`;
}

/** The rest of an invitation's line: role, address, who sent it and how often. */
export function inviteMeta(invite) {
  return `${roleName(invite.role)}・${invite.address}・${invite.invitedBy} が送信${invite.sends > 1 ? `（${invite.sends} 回目）` : ''}`;
}

/** What the admin is told once an invitation was sent (POST /api/invites, …/resend). */
export function sentLine(res) {
  const who = res.invite?.name ?? '';
  if (res.sent) return `${who} に招待メールを送信しました（${res.invite?.address ?? ''}）。リンクの有効期限は ${timeLabel(res.invite?.until)} です。`;
  return `${who} の招待メールを送信できませんでした（${notSentWhy(res.reason)}）。下のリンクを本人に直接渡すこともできます。この画面を離れると、二度と表示されません。`;
}
