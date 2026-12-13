// What the screens say of publishing at a set time, cron and the backups (docs/design/operations.md),
// without the DOM, so that node can test it (operations-core.test.mjs). Times come from the server
// as the site's local time ("2026-12-03T10:00") or as milliseconds with the server's "now", so the
// words do not depend on the browser's clock or zone.

const WEEKDAYS = ['日', '月', '火', '水', '木', '金', '土'];
const LOCAL = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/;

export const KIND_WORDS = { auto: '自動（毎日）', manual: '手動', restore: '復元前', update: '更新前' };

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
  if (minutes < 1) return 'たった今';
  if (minutes < 60) return `${minutes} 分前`;
  const hours = Math.floor(minutes / 60);
  if (hours < 48) return `${hours} 時間前`;
  return `${Math.floor(hours / 24)} 日前`;
}

/** Why a schedule was refused, in words; null when the server's own words should be used. */
export function scheduleRefusal(res) {
  return {
    past: `その日時は過ぎています（サイトの現在時刻：${localLabel(res?.now ?? '')}）。これより後の日時を指定してください。`,
    'too-far': '5 年より先の日時は予約できません。',
    'invalid-time': 'その日時は存在しません。日付と時刻を確認してください。',
    stale: 'ほかの画面で下書きが保存されました。開き直して内容を確認してから、もう一度予約してください。',
    incomplete: '公開に必須の欄が空のため、予約できません。',
    'path-occupied': `アドレス（/${res?.path ?? ''}）に、WebGenEngine 以外で置かれたファイルがあるため予約できません。アドレスを変更するか、サーバー管理者にファイルの削除か移動を依頼してください。`,
    'not-scheduled': 'この予約はもうありません（公開されたか、ほかの人が取り消しました）。',
  }[res?.reason] ?? null;
}

/** Why a scheduled publish could not happen at its time, in words. */
export const failedWords = (reason) => ({
  'path-occupied': 'アドレスに、WebGenEngine 以外で置かれたファイルがありました',
  incomplete: '公開に必須の欄が空でした',
  'not-found': 'このページはもう公開できません',
  // Behind a front, a page with a contact form is not published (forms.md §9).
  'form-closed': 'お問い合わせフォームがありました（このサイトでは使えません）',
}[reason] ?? `公開できませんでした（エラーコード: ${reason}）`);

/**
 * One schedule as the editor's line and the list say it. `kind`: wait, newer (the draft moved on
 * since), superseded (published by hand since: nothing happens at its time) or failed.
 */
export function scheduleWords(s, thisYear = null) {
  const when = localLabel(s.local, thisYear);
  if (s.failed) return { kind: 'failed', text: `${when} の予約公開ができませんでした（${failedWords(s.failed)}）。` };
  if (s.superseded) return { kind: 'superseded', text: `${when} の予約より新しい版を公開済みのため、予約時刻には何も公開されません。` };
  if (s.newer) return { kind: 'newer', text: `${when} に公開します。予約した版より新しい下書きがあります（公開されるのは予約した版です）。` };
  return { kind: 'wait', text: `${when} に公開します。` };
}

/** The short mark in the list. */
export function scheduleMark(s, thisYear = null) {
  const when = localLabel(s.local, thisYear);
  if (s.failed) return `予約公開に失敗（${when}）`;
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
    notes.push(`cron で実行された PHP は ${last.phpVersion}、Web の PHP は ${status.webPhpVersion} です。バージョン付きの PHP のパス（下のコマンド）で登録し直してください。`);
  }
  if (last && Array.isArray(last.errors) && last.errors.length > 0) notes.push(`前回の cron で問題がありました：${last.errors.join(' / ')}`);
  if (!last || status.state === 'never') {
    return { kind: 'never', text: 'cron がまだ一度も実行されていません。下のコマンドを、サーバーの cron に 5 分ごとの実行で登録してください。実行されるまで、毎日のバックアップは行われず、予約公開はだれかが編集画面を開いたときに行われます。', notes };
  }
  // A space before a number only, as elsewhere (「15 分」, 「たったいま」).
  const ago_ = ago(last.at, status.now);
  const when = /^\d/.test(ago_) ? ` ${ago_}` : ago_;
  if (status.state === 'stale') {
    return { kind: 'stale', text: `cron が停止しています。最後の実行は${when}です（${status.staleMinutes ?? 15} 分以上実行されていません）。サーバーの cron の設定を確認してください。停止中は毎日のバックアップが行われず、予約公開は編集画面を開いたときに行われます。`, notes };
  }
  return { kind: 'ok', text: `cron は動作しています（最後の実行は${when}）。`, notes };
}

/** The notes under the command: whether the PHP was found, has its version in its name, needs the environment. */
export function commandNotes(command) {
  const notes = [];
  if (!command) return notes;
  if (!command.checked) notes.push(`PHP のパス（${command.php}）は推測です。サーバー会社のマニュアルや管理画面で、PHP のコマンドラインのパスを確認してください。`);
  else if (!command.versioned) notes.push(`PHP のパス（${command.php}）にバージョンが含まれていません。サーバーによっては古い PHP が実行されます。バージョン付きのパス（例：php8.3）があれば、そちらを使ってください。`);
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
  busy: 'ほかのバックアップか復元を実行中です。少し待ってから、もう一度押してください。',
  'not-complete': 'このバックアップは、画像のコピーが完了していないため（または削除されたため）復元できません。一覧を再読み込みしました。',
  'backup-failed': 'バックアップできませんでした。サーバーのディスクの空き容量と、データフォルダへの書き込み権限を確認してください。何も変更していません。',
  'restore-failed': 'このバックアップは読み込めないため、復元できませんでした。何も変更していません。別のバックアップを選んでください。',
}[reason] ?? null);

/** What the restore dialog says before anything is done. */
export function restoreQuestion(backup, thisYear = null) {
  return {
    title: `${localLabel(backup.local, thisYear)} の時点に復元しますか？`,
    lines: [
      'この操作は取り消せません。公開中のページは、その時点の内容とフォントに置き換わります。',
      '現在の状態は「復元前」のバックアップとして保存します。それを復元すれば、現在の状態に戻せます。',
      'ユーザー・パスワード・プラグインの有効／無効は変わりません。色・スタイル・データの種類・プラグインのファイルも復元しません（戻し方は、一覧の下の「…を戻すには」にあります）。',
      'その時点より後に予約時刻を過ぎた予約は、復元しません。',
    ],
  };
}

/** A backup's folder under data/backups/, as the list shows it (for putting its files back by hand). */
export function backupFolderWords(backup) {
  return `フォルダ名 ${backup.id}`;
}

/**
 * How to put back by hand what a restore leaves as it is (operations.md §3.2, §5): the operator's
 * files a backup holds under data/ in its folder (they are the operator's to decide, so the screen's
 * restore never writes them).
 */
export function operatorFilesSteps() {
  return {
    summary: '色・スタイル・データの種類・フォームのルール・サイトの設定・プラグインのファイルを戻すには',
    lines: [
      'これらはバックアップに保存されていますが、「この時点に復元」では戻しません（サーバーのファイルを置ける人が決めるものだからです）。戻すときは、サーバーのファイルを置き直します。',
      'サーバーの WebGenEngine のフォルダの data/backups/ に、バックアップごとのフォルダがあります。フォルダの名前は、一覧の各行の「フォルダ名」です。',
      'そのフォルダの中の data/ から、戻したいファイルを FTP などで WebGenEngine のデータフォルダ（data/）に上書きします。色・スタイル・フォントは theme.json、データの種類は types.json、フォームのルールは rules.json、サイトの設定は site.json、プラグインは plugins/ と plugins-added/ のフォルダです。',
      '画面から追加したプラグイン（plugins-added/）の画像は、バックアップのフォルダの data/ には入っていません。ほかのバックアップと共有の data/backups/media/ にあります。どれをどこへ戻すかは、バックアップのフォルダの manifest.json の pluginMedia に「plugins-added/（プラグイン）/media/（ファイル名）」の形で書いてあります。同じファイル名のものを data/backups/media/ から、その場所に置きます。',
      '公開中のページに反映するには、ファイルを置き直したあとで、サーバーで php index.php --rebuild を実行します（公開フォルダの index.php）。',
      'プラグインのファイルを戻しても、プラグインの承認（有効／無効）は今のままです。「プラグイン」の画面で確認してください。',
      'サーバーのファイルを置ける人がいないときは、サーバーの管理者に依頼してください。',
    ],
  };
}

/** The line under the backups: when they are taken (by cron each day; while cron has stopped, on opening the editor). */
export function backupsHint(daily) {
  const kept = '保存されるのは直近 7 日分と、その前の 4 週間は週 1 つずつです。手動のバックアップと「復元前」「更新前」は、それぞれ最新の 3 つです。対象はページと下書き・履歴・予約・画像・フォント・色・スタイル・データの種類・プラグインのファイルです。保存先はサーバーの WebGenEngine のデータフォルダ内の backups です。各行の「ダウンロード」で zip として取り出せます（パスワードの確認のあと。取り出したことは管理者全員にメールでお知らせします）。';
  return daily
    ? `毎日 1 回、cron で自動的にバックアップします。cron が止まっているあいだは、編集画面や管理画面を開いたときに、その日の分を取ります。${kept}`
    : `サーバー管理者の設定（backups: false）により、毎日の自動バックアップは停止しています。手動のバックアップと復元はできます。${kept}`;
}

/** What the backups' screen says as a backup is taken out (operations.md §3.3), or for why it was not. */
export function downloadWords(reason) {
  return {
    started: 'ダウンロードを始めました。ページや下書きなどサイトの中身が入っています（ユーザーのパスワードのハッシュ、2 段階認証の秘密、パスキー、ユーザーとフォームの通知先のメールアドレスは入れていません）。他人に渡さず、使い終わったら削除してください。ダウンロードしたことは、管理者全員にメールでお知らせします。',
    reauth: 'パスワードの確認が済まなかったため、ダウンロードしませんでした。',
    busy: '別のバックアップまたは復元を実行中です。少し待ってから、もう一度押してください。',
    'not-complete': 'このバックアップは画像のコピーが完了していないため、まだダウンロードできません（復元できないものと同じです）。',
  }[reason] ?? null;
}

const majorMinor = (v) => String(v).split('.').slice(0, 2).join('.');

/**
 * The PHP's limits as the server measured them (GET /api/limits' record; installer.md §16.1): one
 * line each, the time they were measured, and what a short limit that cannot be extended means.
 */
export function limitsLines(record) {
  if (!record) return ['まだ測っていません。「上限を測り直す」を押すと測ります。'];
  const { time, memory } = record;
  const mb = (bytes) => `${Math.round(bytes / (1024 * 1024))} MB`;
  const lines = [
    `処理時間の上限：${time.limit === 0 ? 'なし' : `${time.limit} 秒`}${time.limit === 0 || time.extend === null ? '' : time.extend ? '（延ばせます）' : '（延ばせません）'}`,
    `メモリの上限：${memory.limit === null ? '不明' : memory.limit === -1 ? 'なし' : mb(memory.limit)}${memory.raise === null ? '' : memory.raise ? '（256 MB まで上げられます）' : '（上げられません）'}`,
  ];
  if (record.at > 0) lines.push(`測った日時：${new Date(record.at).toLocaleString('ja-JP')}`);
  if (typeof record.short === 'number') lines.push(`処理時間を ${record.short} 秒より延ばせないため、大きなインポートやバックアップのダウンロード、公開中のページが多いときの保存のあとの書き直しが、途中で止まることがあります。止まるときは、サーバー会社に相談してください。`);
  return lines;
}
