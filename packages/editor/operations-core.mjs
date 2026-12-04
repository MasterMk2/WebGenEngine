// What the screens say of publishing at a set time, cron and the backups (docs/design/operations.md),
// without the DOM, so that node can test it (operations-core.test.mjs). Times come from the server
// as the site's local time ("2026-12-03T10:00") or as milliseconds with the server's "now", so the
// words do not depend on the browser's clock or zone.

const WEEKDAYS = ['日', '月', '火', '水', '木', '金', '土'];
const LOCAL = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/;

export const KIND_WORDS = { auto: '毎日の自動', manual: '手で取ったもの', restore: '復元の前' };

/** The zone in words: 日本時間 for Asia/Tokyo, else its name. */
export const zoneWords = (zone) => (zone === 'Asia/Tokyo' ? '日本時間' : zone);

/** A local time as people read it: 12月3日（木）10:00, with the year when asked or when not `thisYear`. */
export function localLabel(local, thisYear = null) {
  const m = LOCAL.exec(local ?? '');
  if (!m) return '';
  const [, y, mo, d, h, mi] = m.map(Number);
  const day = WEEKDAYS[new Date(Date.UTC(y, mo - 1, d)).getUTCDay()];
  return `${thisYear !== null && thisYear !== y ? `${y}年` : ''}${mo}月${d}日（${day}）${h}:${String(mi).padStart(2, '0')}`;
}

/** The next full hour after the site's time now, as a datetime-local value (the field's first value). */
export function nextHour(now) {
  const m = LOCAL.exec(now ?? '');
  if (!m) return '';
  const [, y, mo, d, h] = m.map(Number);
  const t = new Date(Date.UTC(y, mo - 1, d, h + 1, 0));
  const p = (n) => String(n).padStart(2, '0');
  return `${t.getUTCFullYear()}-${p(t.getUTCMonth() + 1)}-${p(t.getUTCDate())}T${p(t.getUTCHours())}:00`;
}

/** A datetime-local field's value as the server takes it (seconds cut), or null. */
export function fieldValue(value) {
  const m = /^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2})(?::\d{2}(?:\.\d+)?)?$/.exec(value ?? '');
  return m ? m[1] : null;
}

/** How long ago, in words, from the server's time now. */
export function ago(at, now) {
  const minutes = Math.floor((now - at) / 60_000);
  if (minutes < 1) return 'たったいま';
  if (minutes < 60) return `${minutes} 分前`;
  const hours = Math.floor(minutes / 60);
  if (hours < 48) return `${hours} 時間前`;
  return `${Math.floor(hours / 24)} 日前`;
}

/** Why a schedule was refused, in words; null when the server's own words should be used. */
export function scheduleRefusal(res) {
  return {
    past: `その日時は過ぎています（サイトの時刻はいま ${localLabel(res?.now ?? '')}）。これから先の日時にしてください。`,
    'too-far': '5 年より先の日時は予約できません。',
    'invalid-time': 'その日時はありません。日付と時刻を確かめてください。',
    stale: 'ほかの画面で下書きが保存されました。開き直して内容を確かめてから、もう一度予約してください。',
    incomplete: '公開に必須の欄が空のため、予約できません。',
    'path-occupied': `アドレス（/${res?.path ?? ''}）の場所に、このエディタで書いていないファイルがあるため、予約できません。アドレスを変えるか、サイトの管理者に相談してください。`,
    'not-scheduled': 'この予約はもうありません（公開されたか、ほかの人が取り消しました）。',
  }[res?.reason] ?? null;
}

/** Why a scheduled publish could not happen at its time, in words. */
export const failedWords = (reason) => ({
  'path-occupied': 'アドレスの場所に、このエディタで書いていないファイルがありました',
  incomplete: '公開に必須の欄が空でした',
  'not-found': 'このページはもう公開できません',
  // Behind a front, a page with a contact form is not published (forms.md §9).
  'form-closed': 'お問い合わせフォームがありました（このサイトでは使えません）',
}[reason] ?? `公開できませんでした（${reason}）`);

/**
 * One schedule as the editor's line and the list say it. `kind`: wait, newer (the draft moved on
 * since), superseded (published by hand since: nothing happens at its time) or failed.
 */
export function scheduleWords(s, thisYear = null) {
  const when = localLabel(s.local, thisYear);
  if (s.failed) return { kind: 'failed', text: `${when} の予約した公開ができませんでした（${failedWords(s.failed)}）。` };
  if (s.superseded) return { kind: 'superseded', text: `${when} の予約より新しい版を公開済みです。予約の時刻には何も起きません。` };
  if (s.newer) return { kind: 'newer', text: `${when} に公開します。予約した版より新しい下書きがあります（時刻に出るのは予約した版です）。` };
  return { kind: 'wait', text: `${when} に公開します。` };
}

/** The short mark in the list. */
export function scheduleMark(s, thisYear = null) {
  const when = localLabel(s.local, thisYear);
  if (s.failed) return `予約の公開に失敗（${when}）`;
  if (s.superseded) return `予約は不要（${when}）`;
  return `予約 ${when}`;
}

/**
 * Cron's state for the admins' screens, from GET /api/cron: `kind` ok, stale or never, the line,
 * and notes (an older PHP than the web's, what went wrong last time).
 */
export function cronWords(status) {
  const last = status?.lastRun ?? null;
  const notes = [];
  if (last && status.webPhpVersion && last.phpVersion && majorMinor(last.phpVersion) !== majorMinor(status.webPhpVersion)) {
    notes.push(`cron を動かした PHP は ${last.phpVersion}、Web の PHP は ${status.webPhpVersion} です。版の付いた PHP のパス（下のコマンド）で登録し直してください。`);
  }
  if (last && Array.isArray(last.errors) && last.errors.length > 0) notes.push(`前回の cron で問題がありました：${last.errors.join(' / ')}`);
  if (!last || status.state === 'never') {
    return { kind: 'never', text: 'cron はまだ一度も動いていません。下のコマンドを、サーバーの cron に 5 分ごとで登録してください。動くまで、予約した公開と毎日のバックアップは行われません（予約は、だれかが編集画面を開いたときに公開します）。', notes };
  }
  // A space before a number only, as elsewhere (「15 分」, 「たったいま」).
  const ago_ = ago(last.at, status.now);
  const when = /^\d/.test(ago_) ? ` ${ago_}` : ago_;
  if (status.state === 'stale') {
    return { kind: 'stale', text: `cron が止まっています。最後に動いたのは${when}です（${status.staleMinutes ?? 15} 分以上動いていません）。サーバーの cron の設定を確かめてください。止まっている間、毎日のバックアップは取られず、予約は編集画面を開いたときに公開されます。`, notes };
  }
  return { kind: 'ok', text: `cron は動いています（最後に動いたのは${when}）。`, notes };
}

/** The notes under the command: whether the PHP was found, has its version in its name, needs the environment. */
export function commandNotes(command) {
  const notes = [];
  if (!command) return notes;
  if (!command.checked) notes.push(`PHP のパス（${command.php}）は推測です。サーバーの説明書や管理画面で、PHP のコマンドラインのパスを確かめてください。`);
  else if (!command.versioned) notes.push(`PHP のパス（${command.php}）に版が付いていません。サーバーによっては古い PHP が動きます。版の付いたパス（例：php8.3）があればそちらにしてください。`);
  if (command.env) notes.push('設定を環境変数で渡しているため、cron にも Web と同じ環境変数（WGE_DATA など）を渡してください。');
  return notes;
}

/** Bytes in words. */
export function sizeLabel(bytes) {
  if (!Number.isFinite(bytes) || bytes < 1024) return `${Math.max(0, bytes | 0)} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  if (bytes < 1024 ** 3) return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
  return `${(bytes / 1024 ** 3).toFixed(2)} GB`;
}

/** Why taking or putting back a backup was refused, in words. */
export const backupRefusal = (reason) => ({
  busy: 'ほかのバックアップか復元が動いています。少し待ってから、もう一度押してください。',
  'not-complete': 'このバックアップは、画像を写し終えていないため（または、もう無いため）戻せません。一覧を読み直しました。',
  'backup-failed': 'バックアップを取れませんでした。サーバーのディスクの空きと、データのフォルダに書けるかを確かめてください。何も変えていません。',
  'restore-failed': 'このバックアップは読めないため戻せませんでした。何も変えていません。別のバックアップを選んでください。',
}[reason] ?? null);

/** What the restore dialog says before anything is done. */
export function restoreQuestion(backup, thisYear = null) {
  return {
    title: `${localLabel(backup.local, thisYear)} の状態に戻しますか？`,
    lines: [
      'この操作は取り消せません。公開中のページは、その時点の内容とデザイン（書体）に書き直されます。',
      '戻す前のいまの状態は「復元の前」のバックアップとして残します。それを復元すれば、いまの状態に戻せます。',
      '利用者・パスワード・プラグインの有効と無効は、いまのままです。テーマ・型・プラグインのファイルも戻しません。',
      'その時点のあとで時刻が過ぎた予約は、戻しません。',
    ],
  };
}

const majorMinor = (v) => String(v).split('.').slice(0, 2).join('.');
