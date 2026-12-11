// What the screens say of WebGenEngine's own updates (docs/design/updates.md §9), without the DOM, so
// that node can test it (updates-core.test.mjs). The server gives facts (versions, times in ms with its
// own "now", reasons as codes); the words are made here.

import { ago } from './operations-core.mjs';

/** Who did it, in words: the admins' names as they are, the command line and the operator named. */
const whoWords = (by) => ({ '#command-line': 'コマンドライン', '#operator': 'サーバー管理者', cron: '定期実行（cron）', screen: '管理画面', 'command-line': 'コマンドライン' }[by] ?? by ?? '');

/** Why an update could not be looked for or made, in words (the reason code after the words, for a code not known). */
export function reasonWords(reason, more = {}) {
  return {
    'not-ready': '自動更新はまだ使えません（配布元の準備中です）。',
    off: 'サーバー管理者の設定で、更新の確認は停止しています（設定名: settings.php の autoUpdate）。',
    network: '配布元に接続できませんでした。',
    http: '配布元から更新情報を取得できませんでした。',
    'no-http': 'このサーバーは外部に接続できません。サーバー管理者に、リリースのファイルを data/updates/inbox に置くよう依頼してください。',
    signature: '配布元の署名を確認できなかったため、更新しませんでした。',
    'manifest-broken': '配布元の更新情報を読み取れませんでした。',
    older: '以前に確認したものより古いバージョンが配布元から届いたため、更新しませんでした。',
    'package-hash': '更新ファイルが配布元の情報と一致しなかったため、更新しませんでした。',
    transfer: '更新ファイルを正しく受け取れませんでした（途中で切れたなど）。1 時間後にもう一度試します。',
    resources: '新しいバージョンの動作確認が、サーバーの上限（メモリや時間）で止まりました。1 時間後にもう一度試します。',
    'previous-changed': '前のバージョンのファイルか、戻すための情報が書き換えられているため、戻せません。サーバー管理者に確認してもらってください。',
    'package-broken': '更新ファイルが壊れていたため、更新しませんでした。',
    php: `このバージョンには${more.minPhp ? ` PHP ${more.minPhp} 以上` : '、より新しい PHP '}が必要です。サーバーの管理画面で PHP のバージョンを切り替えてください。`,
    htaccess: 'このバージョンは編集画面の .htaccess の変更が必要なため、自動では更新できません。サーバー管理者に手動での更新を依頼してください。',
    index: '編集画面の index.php が変更されているため、自動では更新できません。サーバー管理者に確認してもらってください。',
    template: 'この WebGenEngine を入れたときの編集画面の index.php を、新しいバージョンが知らないため、自動では更新できません。index.php は変更されていません。配布元に知らせてください。',
    write: 'サーバーにファイルを書き込めませんでした。1 時間後にもう一度試します。',
    disk: 'サーバーの空き容量が足りません。1 時間後にもう一度試します。',
    backup: '更新前のバックアップを作成できませんでした。1 時間後にもう一度試します。',
    'backup-changed': '更新前のバックアップが、動作確認の間に変わりました。書き換えられたおそれがあります。1 時間後にもう一度試します。',
    busy: 'ほかの処理の途中です。しばらくしてから、もう一度試してください。',
    'self-check': '新しいバージョンの動作確認に失敗しました。',
    error: '新しいバージョンでエラーが発生しました。',
    reverted: '前のバージョンに戻しました。',
    trial: '新しいバージョンの動作を確認中です。確認が終わるまでお待ちください。',
    'up-to-date': 'すでに最新のバージョンです。',
    changed: '画面を開いてから状況が変わりました。最新の状態を表示しています。',
    'no-previous': '戻せる前のバージョンがありません。',
    'no-trial': 'このバージョンは、すでに確認済みです。',
  }[reason] ?? `更新できませんでした（エラーコード: ${reason}）。`;
}

/** The autoUpdate setting, in words. */
export function policyWords(policy) {
  return {
    patch: '修正版（バージョンの 3 つ目の数字だけが変わるもの）は、定期実行（cron）で自動的に更新します。それ以外は、管理者が「今すぐ更新」で更新します。',
    all: '新しいバージョンは、定期実行（cron）で自動的に更新します。',
    manual: '新しいバージョンは、管理者が「今すぐ更新」で更新します（自動では更新しません）。',
    off: 'サーバー管理者の設定で、更新の確認は停止しています。',
  }[policy] ?? '';
}

/**
 * Where the updates stand, in words, from GET /api/updates: { text, kind } (kind: ok, error, or ''),
 * and which buttons to show. The published pages not all written again yet by the version running
 * (rewrite, site.md §3.3) are said after: an error when that stopped at a file it could not write.
 */
export function statusWords(s) {
  const words = stateWords(s);
  const more = rewriteWords(s.rewrite);
  return more === '' ? words : { ...words, text: words.text + more, kind: s.rewrite.stalled ? 'error' : words.kind };
}

/**
 * The published pages not all written again yet by the version running (site.md §3.3), in words:
 * `rewrite` is { left: units left, or null when not counted yet; stalled: stopped at a file it could
 * not write }, or null ('': nothing to say). The security status's item says it too.
 */
export function rewriteWords(rewrite) {
  if (!rewrite) return '';
  const left = Number.isInteger(rewrite.left) ? `（残り ${rewrite.left}）` : '';
  if (rewrite.stalled) return `公開中のページの書き直しが止まっています${left}。サーバーの空き容量と、公開フォルダに書き込めるかを確認してください。書き込めるようになれば、続きから書き直します。`;
  return `公開中のページの書き直しが済んでいません${left}。cron が動いていれば、数分で終わります。動いていないときは、管理画面を開くたびに少しずつ進みます。`;
}

function stateWords(s) {
  const since = s.okAt ? ago(s.okAt, s.now) : '';
  const checked = since === '' ? '' : `（${since}${/^\d/.test(since) ? 'に' : ''}確認）`;
  const latest = s.latest?.version;
  const security = s.latest?.security ? 'セキュリティの修正を含みます。' : '';
  const buttons = { check: s.ready && s.policy !== 'off', apply: false, rollback: !!s.previous, keep: false };
  const now = `現在のバージョンは ${s.version} です。`;
  switch (s.state) {
    case 'stuck': {
      const last = s.history?.find((h) => h.event === 'stuck');
      // A newer version is still switched to (a fix may end this): by cron when the policy takes it, else by an admin.
      const byItself = s.newer && s.auto && !s.failed?.[latest];
      const newer = !s.newer ? '' : byItself ? `新しいバージョン ${latest} に、次の定期実行（cron、5 分以内）で更新します。` : `新しいバージョン ${latest} に更新することもできます。`;
      return { text: `${now}更新後の動作確認に失敗しましたが、前のバージョンに戻せませんでした。${last ? reasonWords(last.reason) : ''}サーバー管理者に確認してもらい、このバージョンを使い続けるか、前のバージョンに戻してください（戻せるようになったら「前のバージョンに戻す」が表示されます）。${newer}`, kind: 'error', buttons: { ...buttons, keep: true, apply: !!s.newer && !byItself && s.policy !== 'off' } };
    }
    case 'retrying':
      return { text: `${now}新しいバージョン ${latest} への更新を ${s.tried?.count ?? ''} 回試しましたが、できていません（${reasonWords(s.tried?.reason ?? '').replace(/。$/, '')}）。間隔を空けて試し続けます。続くときは、サーバー管理者に確認してもらってください。すぐに試し直すときは「${latest} に今すぐ更新」を押してください。`, kind: 'error', buttons: { ...buttons, apply: true } };
    case 'not-ready':
      return { text: `${now}${reasonWords('not-ready')}新しいバージョンは、配布された一式で手動で置き換えてください。`, kind: '', buttons };
    case 'off':
      return { text: `${now}${reasonWords('off')}`, kind: '', buttons };
    case 'trial':
      return { text: `${now}更新したばかりのため、動作を確認しています（エラーが起きると、自動的に前のバージョンに戻ります）。`, kind: '', buttons };
    case 'rolled-back': {
      const last = s.history?.find((h) => h.event === 'rolled-back');
      return { text: `${now}${last ? eventWords(last) : '新しいバージョンでエラーが発生したため、前のバージョンに戻しました。'}`, kind: 'error', buttons };
    }
    case 'applying':
      return { text: `${now}新しいバージョン ${latest} に、次の定期実行（cron、5 分以内）で更新します。${security}`, kind: '', buttons };
    case 'available':
      return { text: `${now}新しいバージョン ${latest} があります${checked}。${security}`, kind: s.latest?.security ? 'error' : '', buttons: { ...buttons, apply: true } };
    case 'failed': {
      const why = s.failed?.[latest]?.reason ?? '';
      // An admin's own going back is no failure: said as what it is.
      if (why === 'reverted') return { text: `${now}バージョン ${latest} から前のバージョンに戻したため、${latest} には自動では更新しません。もう一度更新するときは「${latest} に今すぐ更新」を押してください。`, kind: '', buttons: { ...buttons, apply: true } };
      return { text: `${now}新しいバージョン ${latest} に更新できませんでした（${reasonWords(why).replace(/。$/, '')}）。もう一度試すときは「${latest} に今すぐ更新」を押してください。`, kind: 'error', buttons: { ...buttons, apply: true } };
    }
    case 'stale':
      return { text: `${now}7 日以上、新しいバージョンを確認できていません。${s.error ? reasonWords(s.error.reason) : ''}`, kind: 'error', buttons };
    default:
      return { text: `${now}最新のバージョンです${checked}。`, kind: 'ok', buttons };
  }
}

/** One event of the history, in words. */
export function eventWords(h) {
  const by = h.by && !['cron', 'test'].includes(h.by) ? `（${whoWords(h.by)}）` : '';
  switch (h.event) {
    case 'found':
      return `新しいバージョン ${h.version} を確認しました。`;
    case 'requested':
      return `バージョン ${h.version} への更新を予約しました${by}。`;
    case 'applied':
      return `バージョン ${h.from} から ${h.version} に更新しました。${h.selfCheck === 'skipped' ? '（このサーバーでは、更新前の動作確認ができませんでした）' : ''}`;
    case 'kept':
      return by ? `バージョン ${h.version} を使い続けることにしました${by}。` : `バージョン ${h.version} の動作を確認しました。`;
    case 'rolled-back':
      return `バージョン ${h.from} で${h.reason === 'self-check' ? '動作確認に失敗した' : 'エラーが発生した'}ため、${h.version} に戻しました。${h.error ? `（詳細: ${h.error}）` : ''}`;
    case 'reverted':
      return `バージョン ${h.from} から ${h.version} に戻しました${by}。`;
    case 'refused':
      return `バージョン ${h.version} に更新できませんでした。${reasonWords(h.reason, h)}`;
    case 'stuck':
      return `バージョン ${h.version} の動作確認に失敗しましたが、前のバージョンに戻せませんでした。${reasonWords(h.reason, h)}`;
    // The published pages written again by the new version (site.md §3.2), and those left as they were.
    case 'rewritten': {
      const failed = Array.isArray(h.failed) && h.failed.length > 0
        ? `ページ${h.failed.map((id) => `「${id}」`).join('')}は、ソースを読めないため書き直せず、前のファイルのままです。エディタで開いて直し、公開し直してください。`
        : '';
      return `バージョン ${h.version} で、公開中のページ ${h.pages} 件を書き直しました。${failed}`;
    }
    default:
      return `${h.event}（${h.version ?? ''}）`;
  }
}

/** The questions before the weighty two (standalone.md §10.6): { title, lines, yes }. */
export function applyQuestion(s) {
  return {
    title: `バージョン ${s.latest?.version} に更新しますか？`,
    lines: [
      '次の定期実行（cron、5 分以内）で、配布元の署名を確認してから更新します。',
      '更新の前に、自動的にバックアップを作成します。',
      '更新後にエラーが起きたときは、自動的に前のバージョンに戻ります。',
    ],
    yes: '更新',
  };
}

export function keepQuestion(s) {
  return {
    title: `バージョン ${s.version} を使い続けますか？`,
    lines: [
      '更新後の動作確認に失敗したバージョンです。サーバー管理者の確認が済んでから選んでください。',
      'このバージョンを確認済みにし、自動では前のバージョンに戻さなくなります。',
    ],
    yes: '使い続ける',
  };
}

export function rollbackQuestion(s) {
  return {
    title: `バージョン ${s.previous?.version} に戻しますか？`,
    lines: [
      `すぐに、前のバージョン ${s.previous?.version} に切り替えます。ページやデータはそのままです。`,
      `バージョン ${s.version} には、自動では更新しなくなります（さらに新しいバージョンには更新します）。`,
    ],
    yes: '戻す',
  };
}
