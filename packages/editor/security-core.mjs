// What the security screen says (docs/design/security-status.md §3, §4.3, §5), without the DOM, so
// that node can test it (security-core.test.mjs). The server gives each item's level and facts;
// the words are made here. Times come as the site's local time ("2026-12-09T03:00") or as
// milliseconds with the server's "now", so the words do not depend on the browser's clock.

import { ago, localLabel } from './operations-core.mjs';
import { rewriteWords } from './updates-core.mjs';
import { words } from './words.mjs';

export const LEVEL_WORDS = { alert: '要対応', notice: '確認', ok: 'OK' };
export const PLACE_WORDS = { home: 'WebGenEngine のフォルダ', public: '編集画面の公開フォルダ', data: 'データのフォルダ', site: '公開サイトのフォルダ', above: '編集画面と公開サイトのフォルダの上のフォルダ', 'public-path': '編集画面の公開フォルダ（リンクをたどる前の場所）', 'site-path': '公開サイトのフォルダ（settings.php の siteDir に書かれた、リンクをたどる前の場所）' };

const list = (names, count) => `${names.join('、')}${count > names.length ? ` ほか ${count - names.length} 人` : ''}`;
const day = (ymd) => {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(ymd ?? '');
  return m ? `${Number(m[1])}年${Number(m[2])}月${Number(m[3])}日` : '';
};
const asOf = (ym) => {
  const m = /^(\d{4})-(\d{2})$/.exec(ym ?? '');
  return m ? `${Number(m[1])}年${Number(m[2])}月時点の情報` : '';
};
// Milliseconds as the browser's local time (the screen is opened where the admin is).
const when = (ms, thisYear) => {
  const d = new Date(ms);
  const p = (n) => String(n).padStart(2, '0');
  return localLabel(`${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`, thisYear);
};
const agoWords = (at, now) => {
  const words = ago(at, now);
  return /^\d/.test(words) ? ` ${words}` : words;
};

const TITLES = {
  cron: '定期実行（cron）', backups: 'バックアップ', 'second-factor': '2 段階認証', php: 'PHP のバージョン', https: 'HTTPS',
  'site-scripts': '公開サイトのフォルダ', 'same-origin': '編集画面と公開サイトのアドレス', passphrase: 'セットアップ用パスフレーズ', files: '本体ファイル',
  updates: 'WebGenEngine の更新', database: '保存先のサーバー', 'unused-settings': '使われていない設定',
};

/** What to do about lines outside WebGenEngine's block that changed (§4.8). */
const LINES_TODO = 'サーバーの管理画面で PHP のバージョンなどを変更したときにも書き込まれます。内容に心当たりがあれば「確認済みにする」を押してください。心当たりが無ければ、サーバー管理者に確認してもらってください。';

/** The lines of a .htaccess told of: 「SetHandler（4 行目）、php_value（7 行目）」. */
export const detailWords = (detail) => (detail ?? []).map((d) => `${d.what}（${d.line} 行目）`).join('、');

/**
 * One item in words: { title, text, link?: { href, text } }. `now` is the server's time (ms);
 * `thisYear` leaves the year out of dates in it.
 */
export function itemWords(item, now, thisYear = null) {
  // An item the server could not make (the check stopped): an alert that says so, whatever it is.
  if (item.state === 'error') {
    // The files: when they were last checked (§13.1), if ever.
    const last = item.id === 'files' && item.lastChecked ? `最後に確認できたのは ${when(item.lastChecked, thisYear)} です。` : '';
    return { title: TITLES[item.id] ?? item.id, text: item.id === 'files'
      ? `本体ファイルを確認できませんでした（確認の途中で止まりました）。${last}サーバー管理者に、サーバーのエラーログを確認してもらってください。`
      : 'この項目を確認できませんでした。サーバー管理者に、サーバーのエラーログを確認してもらってください。' };
  }
  switch (item.id) {
    case 'database': {
      // MySQL or MariaDB (mysql.md §3.7): no technical words on the editor's screens, the error number as 詳細.
      const title = '保存先のサーバー';
      const detail = item.code > 0 ? `（詳細: エラー ${item.code}）` : '';
      if (item.state === 'unreachable') return { title, text: `保存先のサーバーに接続できません${detail}。しばらくしてから再読み込みしてください。続くときはサーバー管理者に連絡してください。` };
      if (item.state === 'was-unreachable') return { title, text: `保存先のサーバーに接続できなかったことがあります（最後は${agoWords(item.last, item.now ?? now)}、計 ${item.count} 回${item.code > 0 ? `、詳細: エラー ${item.code}` : ''}）。その間は編集画面が使えず、定期実行（cron）の作業も行われていません。続くときはサーバー管理者に連絡してください。` };
      return { title, text: '保存先のサーバーに接続できています。' };
    }
    case 'cron': {
      if (item.state === 'stopping') return { title: '定期実行（cron）', text: `cron は動いていますが、途中で止まった実行があります（この 1 日で ${item.stopped} 回）。止まった回の作業（バックアップなど）は終わっていない可能性があります。サーバー管理者に、cron の出力やエラーログを確認してもらってください。`, link: { href: 'operations.html', text: 'cron の状態を確認' } };
      if (item.state === 'never') return { title: '定期実行（cron）', text: 'cron がまだ一度も実行されていません。実行されるまで、毎日のバックアップは行われず、予約公開はだれかが編集画面を開いたときに行われます。', link: { href: 'operations.html', text: 'cron を登録' } };
      if (item.state === 'stale') return { title: '定期実行（cron）', text: `cron が停止しています（最後の実行は${agoWords(item.lastRun, item.now ?? now)}）。毎日のバックアップが行われていません。サーバーの cron の設定を確認してください。`, link: { href: 'operations.html', text: 'cron の状態を確認' } };
      return { title: '定期実行（cron）', text: `cron は動作しています（最後の実行は${agoWords(item.lastRun, item.now ?? now)}）。` };
    }
    case 'backups': {
      const latest = item.latest ? `最後のバックアップは ${localLabel(item.latest.local, thisYear)} です。` : '';
      // Given up on opening the editor, the tries cut off day after day (operations.md §3.2).
      const cutOff = Number.isInteger(item.cutOff) && item.cutOff > 0
        ? `cron が止まっているあいだ、画面を開いたときにバックアップを取っていましたが、${item.cutOff} 日続けてサーバーに途中で止められたため、停止しています（データベースが大きく、1 回の処理の時間内にコピーしきれない可能性があります）。cron を動かしてください。cron か手動でバックアップが取れると、また画面を開いたときに取るようになります。`
        : '';
      if (item.state === 'none') return { title: 'バックアップ', text: `バックアップがまだありません。${cutOff || 'cron が動いていれば毎日 1 回自動でバックアップします。今すぐバックアップすることもできます。'}`, link: { href: 'operations.html', text: 'バックアップを開く' } };
      if (item.state === 'old') return { title: 'バックアップ', text: `${latest}2 日以上、新しいバックアップがありません。${cutOff || 'cron が動いているか確認してください。'}`, link: { href: 'operations.html', text: 'バックアップを開く' } };
      if (item.state === 'off') return { title: 'バックアップ', text: `サーバー管理者の設定（settings.php の backups: false）で、毎日の自動バックアップが止まっています。${latest || 'バックアップはまだありません。'}手動のバックアップはできます。`, link: { href: 'operations.html', text: 'バックアップを開く' } };
      return { title: 'バックアップ', text: `毎日自動でバックアップしています。${latest}` };
    }
    case 'second-factor': {
      const who = item.withoutCount > 0 ? list(item.without, item.withoutCount) : '';
      const link = { href: 'account.html', text: 'ユーザー管理を開く' };
      if (item.required && item.withoutCount === 0) return { title: '2 段階認証', text: 'ログインには 2 段階認証が必須です。有効なユーザー全員が設定済みです。' };
      if (item.required) return { title: '2 段階認証', text: `ログインには 2 段階認証が必須ですが、まだ設定していないユーザーがいます：${who}。次のログインで設定を求められます。パスワードを知っている人が先に設定してしまうおそれがあるため、早めに設定するよう伝えてください。`, link };
      return { title: '2 段階認証', text: `サーバー管理者の設定（settings.php の secondFactor: optional）で、2 段階認証は任意になっています。${item.withoutCount > 0 ? `設定していないユーザー：${who}。` : '有効なユーザーは全員が設定済みです。'}`, link };
    }
    case 'php': {
      const note = asOf(item.asOf);
      if (item.state === 'ended') return { title: 'PHP のバージョン', text: `PHP ${item.version} のセキュリティ更新は${item.securityUntil ? ` ${day(item.securityUntil)}で` : ''}終了しています。サーバーの管理画面で、新しいバージョンの PHP に切り替えてください（${note}）。` };
      if (item.state === 'ending') return { title: 'PHP のバージョン', text: `PHP ${item.version} のセキュリティ更新は ${day(item.securityUntil)}で終了します。それまでに、サーバーの管理画面で新しいバージョンの PHP に切り替えてください（${note}）。` };
      if (item.state === 'newer') return { title: 'PHP のバージョン', text: `PHP ${item.version} です（この画面が持っているサポート期限の表より新しいバージョンです。${note}）。` };
      return { title: 'PHP のバージョン', text: `PHP ${item.version} です。セキュリティ更新は ${day(item.securityUntil)}まで提供されます（${note}）。` };
    }
    case 'https': {
      if (item.site === 'http') return { title: 'HTTPS', text: '公開サイトのアドレスが http:// です（HTTPS が無効です）。サーバーの管理画面で無料 SSL を有効にしてから、サーバー管理者に settings.php の siteUrl を https:// に変更してもらってください。' };
      if (item.editor === 'local' || item.site === 'local') return { title: 'HTTPS', text: 'この PC の中だけで使うアドレス（http://127.0.0.1 など）です。インターネットに公開するときは HTTPS のアドレスにしてください。' };
      if (item.site === 'none') return { title: 'HTTPS', text: '編集画面のアドレスは HTTPS です。公開サイトのアドレスは設定されていません。' };
      return { title: 'HTTPS', text: '編集画面と公開サイトのアドレスは HTTPS（https://）です。' };
    }
    case 'site-scripts': {
      const title = '公開サイトのフォルダ';
      // The block was there once and is gone (§4.8): taken away, not kept out for the site's own scripts.
      if (item.state === 'removed') return { title, text: `公開サイトのフォルダの .htaccess から、スクリプトを実行しない WebGenEngine の設定が削除されています${item.scripts?.length > 0 ? `（フォルダにあるスクリプト: ${item.scripts.join('、')}${item.many ? ' など' : ''}）` : ''}。次に何かを公開すると書き直されます。心当たりが無ければ、サーバー管理者に確認してください。スクリプトを動かす必要があるときは、サーバー管理者に設定を変更してもらってください（設定名: settings.php の siteHtaccess）。` };
      if (item.state === 'off') return { title, text: 'サーバー管理者の設定（settings.php の siteHtaccess: false）で、公開サイトのフォルダの .htaccess に、スクリプトを実行しない設定を書き込んでいません。そのフォルダに置かれた PHP などは実行されます。' };
      if (item.state === 'missing') return { title, text: '公開サイトのフォルダの .htaccess に、スクリプトを実行しない設定がありません。次に何かを公開すると書き込まれます。' };
      if (item.state === 'changed') return { title, text: '公開サイトのフォルダの .htaccess にある WebGenEngine の設定が書き換えられているか、読み取れません。次に何かを公開すると書き直されます。心当たりが無ければ、サーバー管理者に確認してください。' };
      if (item.state === 'outside') return { title, text: `公開サイトのフォルダの .htaccess に、WebGenEngine の設定の外で、ファイルを PHP などとして実行させる行があります（${detailWords(item.detail)}）。そのフォルダに置かれたファイルが実行されるおそれがあります。心当たりが無ければ、サーバー管理者に削除してもらってください。` };
      if (item.state === 'skipped') return { title, text: `公開サイトのフォルダにスクリプト${item.scripts?.length > 0 ? `（${item.scripts.join('、')}${item.many ? ' など' : ''}）` : '（多数）'}があるため、それを止めないよう、スクリプトを実行しない設定を書き込んでいません。そのフォルダでは PHP などが実行されます。不要なスクリプトなら、サーバー管理者に削除してもらってください。` };
      if (item.state === 'no-folder') return { title, text: '公開サイトのフォルダはまだありません（最初の公開で作成されます）。' };
      return { title, text: '公開サイトのフォルダでは、PHP などのスクリプトが実行されない設定（.htaccess）になっています。' };
    }
    case 'same-origin': {
      const title = '編集画面と公開サイトのアドレス';
      // Passkeys let in anyway by the operator where the site is not apart (passkey.md §2.4).
      const passkeys = item.passkeys ? 'サーバー管理者の設定で、同じアドレスでもパスキーでログインできるようになっています（設定名: settings.php の sameOriginPasskeys）。公開サイトで動くスクリプトが、ログインする人のブラウザにパスキーの確認を出させてログインし、そのログインを別の場所に持ち出すおそれがあります。' : '';
      const apart = '公開サイトを別のサブドメインに分けることをおすすめします。';
      if (item.state === 'allowed') return { title, text: `編集画面と公開サイトが同じアドレスにあり、サーバー管理者の設定（settings.php の sameOriginScripts: true）で、プラグインのスクリプトとアクセス解析（Google アナリティクス・Google タグ マネージャー）を使えるようになっています。公開サイトで動くスクリプトが、編集画面と同じ権限で動きます。${passkeys}${apart}` };
      if (item.state === 'same') return { title, text: item.passkeys ? `編集画面と公開サイトが同じアドレスにあります。安全のため、WebGenEngine 以外のプラグインのスクリプトとアクセス解析（Google アナリティクス・Google タグ マネージャー）は使えません。${passkeys}${apart}` : '編集画面と公開サイトが同じアドレスにあります。安全のため、WebGenEngine 以外のプラグインのスクリプトとアクセス解析（Google アナリティクス・Google タグ マネージャー）、パスキーでのログインは使えません。' };
      if (item.state === 'no-site') return { title, text: item.passkeys ? `公開サイトのアドレスが設定されていないため、編集画面と同じアドレスにあるものとして扱います。${passkeys}` : '公開サイトのアドレスが設定されていません。' };
      return { title, text: '編集画面と公開サイトは別のアドレスです（おすすめの置き方です）。' };
    }
    case 'passphrase':
      return { title: 'セットアップ用パスフレーズ', text: 'セットアップ用パスフレーズのファイル（first-admin.txt）がサーバーに残っています。もう使えませんが、サーバー管理者に削除してもらってください。' };
    case 'files': {
      const title = '本体ファイル';
      if (item.state !== 'checked') return { title, text: 'このサーバーでは、本体ファイルの確認は行いません（照らし合わせるファイルの一覧がありません）。' };
      const checked = item.checkedAt ? `（${when(item.checkedAt, thisYear)} に確認）` : '';
      // The kit's time is UTC ("2026-12-09T15:00:00Z"): its day as here.
      const madeAt = item.made ? new Date(item.made) : null;
      const made = madeAt && !Number.isNaN(madeAt.getTime()) ? `この WebGenEngine の一式は ${madeAt.getFullYear()}年${madeAt.getMonth() + 1}月${madeAt.getDate()}日に作成されたものです。` : '';
      // A result that could not be written, or was too large to be (§13.1): cron and the e-mail go on with the last one kept.
      const after = 'このままでは、定期実行（cron）での確認とメールでのお知らせが、前の結果のままになります。';
      const unkept = item.unkept === 'large' ? `見つかったものが多すぎて、確認の結果を保存できませんでした。${after}`
        : item.unkept ? `ただし、確認の結果を保存できませんでした。${after}サーバー管理者に、データのフォルダの空き容量と書き込みの権限を確認してもらってください。` : '';
      // Cron's check stopped by its time limit (Security::CHECK_LIMIT_MS) since its last one that ended (§13.2).
      const late = item.cronUnfinished ? `ただし、定期実行（cron）での確認が、${when(item.cronUnfinished, thisYear)} に時間の上限（3 分）までに終わりませんでした。終わらなかった部分は確認できていません。大量のファイルや大きなファイルが置かれていないか、サーバー管理者に確認してもらってください。` : '';
      if (item.total === 0) return { title, text: `本体ファイル ${item.known} 個に、書き換えや見覚えのないファイルはありません${checked}。${made}${unkept}${late}` };
      return { title, text: `本体ファイルに、書き換えられたファイルや見覚えのないファイルが ${item.total} 件あります${checked}。下の一覧を確認してください。${unkept}${late}` };
    }
    case 'site-php':
      return siteScriptWords(item);
    case 'browser':
      return browserWords(item);
    case 'updates': {
      // The published pages not all written again yet by the version running (site.md §3.3), after.
      const words = updatesWords(item, now);
      return { ...words, text: words.text + rewriteWords(item.rewrite) };
    }
    case 'unused-settings': {
      // The keys this version does not use, by file (updates.md §11): names from the files, cut by the server.
      const FILE_WORDS = { 'theme.json': '色・スタイル（theme.json）', 'site.json': 'サイト設定（site.json）' };
      const files = (Array.isArray(item.files) ? item.files : []).filter((f) => Object.hasOwn(FILE_WORDS, f?.file) && Array.isArray(f.names));
      const listed = files.map((f) => {
        const more = Number.isInteger(f.count) && f.count > f.names.length ? ` ほか ${f.count - f.names.length} 件` : '';
        return `${FILE_WORDS[f.file]}の設定名: ${f.names.map(String).join('、')}${more}`;
      }).join('。');
      return { title: '使われていない設定', text: `このバージョンの WebGenEngine では使わない設定があります（${listed}）。新しいバージョンで保存された設定なら、そのバージョンに更新すると使われます。それまでは、これらの設定が無いものとして、既定値で表示しています。ファイルからは消していません。` };
    }
    default:
      return { title: item.id, text: '' };
  }
}

/** The updates' item (docs/design/updates.md §8): the version running, the newest known, why they stopped. */
function updatesWords(item, now) {
  const title = 'WebGenEngine の更新';
  const link = { href: 'operations.html#updates', text: '更新を開く' };
  const checked = item.okAt ? `（最後の確認は${agoWords(item.okAt, item.now ?? now)}）` : '';
  switch (item.state) {
    case 'not-ready':
      return { title, text: `自動更新はまだ使えません（配布元の準備中です）。現在のバージョンは ${item.version} です。新しいバージョンは、配布された一式で手動で置き換えてください。` };
    case 'off':
      return { title, text: `サーバー管理者の設定（settings.php の autoUpdate: off）で、WebGenEngine の更新の確認が停止しています。現在のバージョンは ${item.version} です。`, link };
    case 'rolled-back':
      return { title, text: `新しいバージョンでエラーが発生したため、前のバージョン（${item.version}）に戻しました。更新の履歴を確認してください。`, link };
    case 'available':
      return { title, text: `新しいバージョン ${item.latest} があります（現在 ${item.version}）${checked}。${item.level === 'alert' ? 'セキュリティの修正を含むため、早めに更新してください。' : '更新の画面で更新してください。'}`, link };
    case 'failed':
      if (item.reason === 'reverted') return { title, text: `バージョン ${item.latest} から前のバージョン（${item.version}）に戻しているため、${item.latest} には自動では更新しません。更新するときは、更新の画面で更新してください。`, link };
      return { title, text: `新しいバージョン ${item.latest} に更新できませんでした（現在 ${item.version}）。更新の履歴を確認してください。`, link };
    case 'stale':
      return { title, text: `7 日以上、新しいバージョンを確認できていません${checked}。配布元に接続できないおそれがあります。`, link };
    case 'applying':
      return { title, text: `新しいバージョン ${item.latest} に、次の定期実行（cron）で更新します（現在 ${item.version}）。` };
    case 'trial':
      return { title, text: `バージョン ${item.version} に更新し、動作を確認しています。` };
    case 'stuck':
      return { title, text: `バージョン ${item.version} の動作確認に失敗しましたが、前のバージョンに戻せませんでした。サーバー管理者に確認してもらい、更新の画面で、このバージョンを使い続けるか前のバージョンに戻すかを選んでください。`, link };
    case 'retrying':
      return { title, text: `新しいバージョン ${item.latest} への更新を何度か試しましたが、できていません（現在 ${item.version}）。間隔を空けて試し続けます。続くときは、サーバー管理者に確認してもらってください。`, link };
    default:
      return { title, text: `最新のバージョン（${item.version}）です${checked}。` };
  }
}

/**
 * The browser's own check (§3): WebGenEngine's files in the public folder fetched from here.
 * `item`: { probes: number tried, open: list of those read }.
 */
export function browserWords(item) {
  const title = 'ブラウザからの確認';
  if (item.open.length > 0) return { title, text: `WebGenEngine のファイルがブラウザから読み取れる状態です（${item.open.join('、')}）。.htaccess が有効になっていないおそれがあります。すぐにサーバー管理者に連絡してください。` };
  return { title, text: `公開フォルダ内の WebGenEngine のファイル（${item.probes} 件）が、ブラウザから読み取れないことを確認しました。` };
}

/**
 * The look that the published site's folder refuses scripts (security-status.md §3.2), from what the
 * two pictures did and the mark the script leaves when run ($ran, told by the server): the script
 * answered as a picture, or its mark there (it ran, whatever it answered: a php.ini's prepend that
 * prints), "runs", whatever the picture beside it did; the picture alone, "refused" (no run seen: a
 * run that answered what is not a picture and could not leave its mark is not seen); neither,
 * "unchecked" (the site not reached from this browser, its address wrong, or the browser refusing the
 * pictures): never taken for refused.
 */
export function siteScriptResult(pictureLoaded, scriptLoaded, ran = false) {
  if (scriptLoaded || ran) return 'runs';
  return pictureLoaded ? 'refused' : 'unchecked';
}

/** The item for the screen's list: "runs" an alert, "refused" ok, not known ("unchecked", or the server could not put the files: "failed") a notice. */
export function siteScriptItem(result) {
  return { id: 'site-php', level: result === 'runs' ? 'alert' : result === 'refused' ? 'ok' : 'notice', result };
}

export function siteScriptWords(item) {
  const title = '公開サイトでの PHP の実行';
  switch (item.result) {
    case 'runs':
      return { title, text: '公開サイトのフォルダに置いた PHP のファイルが、ブラウザから開くと実行される状態です。公開サイトの .htaccess の設定が効いていないおそれがあります。すぐにサーバー管理者に連絡してください。' };
    case 'refused':
      return { title, text: '公開サイトのフォルダに確認用の PHP のファイル（.php）を置き、このブラウザから開いて確認しました。PHP の実行は見つかりませんでした。' };
    case 'failed':
      return { title, text: '確認用のファイルを公開サイトのフォルダに置けなかったため、確認できませんでした。フォルダに書き込めるかを、サーバー管理者に確認してもらってください。' };
    default:
      return { title, text: '公開サイトに、このブラウザから接続できなかったため、確認できませんでした（公開サイトのアドレスが違う、公開サイトがまだ無い、または接続が止められた可能性があります）。公開サイトのアドレスを確認してください。' };
  }
}

/** One finding of the files: { what, todo } (what it is, and what to do). */
export function findingWords(f) {
  const reupload = '配布された一式から、同じファイルをアップロードし直してください。';
  switch (f.kind) {
    case 'changed':
      // A version's before.json not as the update wrote it (updates.md §7): going back from that version is refused.
      if (f.what === 'before') return { what: '前のバージョンに戻すための情報が、更新したときと違います', todo: 'このバージョンからは前のバージョンに戻せません。書き換えられたおそれがあるため、サーバー管理者に確認してもらってください。' };
      // A trial.json in the version running that no switch wrote (updates.md §7): the version is taken for one being checked.
      if (f.what === 'trial') return { what: '更新後の動作確認中であることを示すファイル（trial.json）が、更新したときに書かれたものではありません', todo: 'このバージョンは動作確認中として扱われ、自動では確認済みになりません。WebGenEngine のフォルダが書き換えられたおそれがあるため、サーバー管理者に確認してもらってください。' };
      return { what: '内容が配布時と違います', todo: f.scope === 'public' && f.path === 'index.php' ? '配布された一式の index.php をアップロードし直し、WebGenEngine のフォルダの場所の行を元のとおりに直してください。' : reupload };
    case 'missing':
      return { what: 'ファイルがありません', todo: reupload };
    case 'unknown':
      return {
        what: {
          script: '見覚えのないスクリプト',
          config: '見覚えのない設定ファイル（PHP やサーバーの動きを変えます）',
          served: '見覚えのないファイル（編集画面のアドレスから表示されることがあります）',
          quarantine: '隔離用のフォルダにある見覚えのないファイル',
        }[f.what] ?? '見覚えのないファイル',
        todo: '心当たりが無ければ「隔離」してください。サーバー管理者が置いたものなら、そのままでかまいません。',
      };
    case 'link':
      return { what: 'リンク（別の場所を指すファイル）', todo: 'この画面からは隔離できません。心当たりが無ければ、サーバー管理者に削除してもらってください。' };
    case 'special':
      return { what: 'ふつうのファイルではないもの（名前付きパイプなど）', todo: 'この画面からは隔離できません。心当たりが無ければ、サーバー管理者に削除してもらってください。' };
    case 'unreadable':
      return { what: '読み取れません（権限が変えられています）', todo: 'このフォルダやファイルの中は確認できていません。サーバー管理者に、権限を元に戻すか、心当たりが無ければ削除してもらってください。' };
    case 'outside':
      return { what: `WebGenEngine の設定の外に、ほかのファイルを実行させたり、設定を効かなくしたりする行があります（${detailWords(f.detail)}）`, todo: 'サーバーの管理画面で PHP の設定を変えたときに書かれることもあります。心当たりが無ければ、サーバー管理者にその行を削除してもらってください。' };
    case 'outside-changed':
      return {
        what: f.lines?.otherFolder
          ? '公開サイトのフォルダの場所が、確認済みの内容を記録したときと違います'
          : 'WebGenEngine の設定の外の行が、確認済みの内容から変更されています',
        todo: f.lines?.otherFolder
          ? 'サーバー管理者が公開サイトのフォルダを移したのであれば、内容を確認してから「確認済みにする」を押してください。心当たりが無ければ、サーバー管理者に settings.php の siteDir を確認してもらってください。'
          : LINES_TODO,
      };
    case 'configs-changed':
      return { what: '公開サイトのフォルダの中の設定ファイル（.htaccess・.user.ini・php.ini）が、確認済みの内容から変更されています', todo: 'ファイルを PHP などとして実行させたり、見えるようにしたりできるファイルです。内容に心当たりがあれば「確認済みにする」を押してください。心当たりが無ければ、サーバー管理者に確認してもらってください。' };
    case 'above-changed':
      return { what: '編集画面の公開フォルダか公開サイトのフォルダの上のフォルダの .htaccess が、確認済みの内容から変更されています', todo: '上のフォルダの .htaccess は、その下のすべてのフォルダに効き、ファイルを PHP などとして実行させたり、ほかのファイルを先に実行させたりできます。内容に心当たりがあれば「確認済みにする」を押してください。心当たりが無ければ、サーバー管理者に確認してもらってください。' };
    case 'above-unseen':
      return { what: 'PHP の設定（open_basedir）により、上のフォルダの一部の .htaccess を確認できません', todo: '確認できないフォルダの .htaccess も、その下の編集画面と公開サイトに効きます。サーバー管理者に、上のフォルダの .htaccess に心当たりの無い行が無いか確認してもらってください。' };
    case 'outside-unchecked':
      return { what: '確認済みの内容を読み取れない（または記録できない）ため、変更を確認できませんでした', todo: 'サーバー管理者に、データのフォルダのデータベースの書き込み権限を確認してもらってください。' };
    case 'site-missing':
      return { what: '公開サイトのフォルダが見つかりません（確認済みの内容は、別の場所のフォルダについて記録したものです）', todo: 'この状態では、公開サイトのフォルダの .htaccess は確認していません。サーバー管理者に settings.php の siteDir を確認してもらってください。' };
    case 'unchecked':
      return { what: '編集画面の公開フォルダを確認できません', todo: 'このサーバーでは、編集画面の公開フォルダの場所が分かりませんでした。そのフォルダの確認は行っていません。' };
    case 'settings':
      return { what: '設定の値のほかに処理が書かれています', todo: 'サーバー管理者が書いたものでなければ、配布時の settings.php の形に戻してもらってください。' };
    case 'list-missing':
      return { what: 'ファイルの一覧がありません', todo: '一覧が無いと確認できません。配布された一式の checksums.json をアップロードし直してください。' };
    case 'list-broken':
      // An update's list that is not the one its signed manifest names (updates.md §7).
      if (f.what === 'signature') return { what: 'ファイルの一覧が、配布元の署名と一致しません', todo: '一覧（checksums.json）が書き換えられたおそれがあります。本体ファイルも書き換えられている可能性があるため、サーバー管理者に確認してもらってください。' };
      return { what: 'ファイルの一覧が読み取れません', todo: '配布された一式の checksums.json をアップロードし直してください。' };
    case 'incomplete':
      // Stopped by its time limit (cron's, §13.2): what it found before is told of above.
      if (f.what === 'time') return { what: '時間の上限までに、最後まで確認できませんでした', todo: '確認できていない部分に何があるかは分かりません。大量のファイルや大きなファイルが置かれていないか、サーバー管理者に確認してもらってください。' };
      // A version folder past those whose lists are read (Integrity::VERSIONS_READ; the second review of #301, low 4).
      if (f.what === 'version') return { what: 'バージョンのフォルダが多すぎるため、このフォルダの中は確認していません', todo: '更新で残るのは、動いているバージョンとその前のバージョンのフォルダだけです。心当たりが無ければ、サーバー管理者にこのフォルダを削除してもらってください。' };
      return { what: 'ファイルが多すぎるため、一部を確認できませんでした', todo: '確認できていない部分に何があるかは分かりません。不要なファイルが大量に置かれていないか、サーバー管理者に確認してもらってください。' };
    default:
      return { what: f.kind, todo: '' };
  }
}

/** Where a finding or a file moved aside is: 「WebGenEngine のフォルダ / packages/server/x.php」. */
export function placeWords(f) {
  return f.path ? `${PLACE_WORDS[f.scope] ?? f.scope} / ${f.path}` : PLACE_WORDS[f.scope] ?? f.scope;
}

/** The line at the top: how many need something done, how many to look at. */
export function summaryWords(levels) {
  if (levels.alert > 0) return `対応が必要な項目が ${levels.alert} 件あります。${levels.notice > 0 ? `確認をおすすめする項目も ${levels.notice} 件あります。` : ''}`;
  if (levels.notice > 0) return `対応が必要な項目はありません。確認をおすすめする項目が ${levels.notice} 件あります。`;
  return '問題は見つかりませんでした。';
}

/**
 * The mark on the other screens' toolbars, or null when it is not shown there. `summary` null: the
 * server could not say (an error, no answer): shown everywhere, as something to look at.
 */
export function markWords(summary, hub) {
  // The navigation's words (admin-english.md, stage 0): the rest of this file's are moved in stage 3.
  if (summary === null) return words('nav.security.unknown');
  if (summary.alerts > 0) return words('nav.security.alerts', { count: summary.alerts });
  return hub ? words('nav.item.security') : null;
}

/** What the windows ask before moving a file aside and putting it back. */
export function quarantineQuestion(f) {
  return {
    title: 'このファイルを隔離しますか？',
    lines: [
      placeWords(f),
      'ファイルを、ブラウザから開けないデータのフォルダ内に移します。スクリプトは実行されなくなります。',
      'このファイルを使っているプログラムがあれば、動かなくなります。',
      '隔離したファイルは、この画面の「復元」で元の場所に戻せます。',
    ],
  };
}

/** Whether a file's name is one that changes how PHP or the web server works there. */
const settingName = (path) => /(?:^|\/)(?:\.htaccess|\.user\.ini|php\.ini)$/i.test(path ?? '');

export function restoreQuestion(q) {
  return {
    title: 'このファイルを元の場所に戻しますか？',
    lines: [
      placeWords(q),
      '元の場所に戻します。スクリプトなら、また実行できる状態になります。',
      ...(settingName(q.path) ? ['このファイルは、PHP やサーバーの動きを変える設定ファイルです。戻すと、そのフォルダのファイルが実行されたり、見えたりするようになることがあります。サーバー管理者が置いたものだと確かめてから戻してください。'] : []),
      '戻したファイルは、次の確認でも見覚えのないファイルとして表示されます。',
    ],
  };
}

/**
 * Why moving aside (restoring false) or back was refused, in words, with what to do next; q (the
 * finding, or the file moved aside) names the file and its folder. Null when the server's own words
 * should be used.
 */
export function moveRefusal(reason, q = null, restoring = false) {
  const at = q ? `（${placeWords(q)}）` : '';
  const cut = q?.path ? q.path.lastIndexOf('/') : -1;
  const folder = cut > 0 ? `${PLACE_WORDS[q.scope] ?? q.scope} / ${q.path.slice(0, cut)}` : null;
  return {
    'no-finding': 'このファイルは、いまの確認では見つかりません（すでに隔離されたか、削除された可能性があります）。一覧を再読み込みしました。',
    'no-quarantine': 'この隔離はすでにありません（復元済みの可能性があります）。一覧を再読み込みしました。',
    link: 'リンク（別の場所を指すファイル）を含むため、移動できませんでした。サーバー管理者に確認してもらってください。',
    occupied: `元の場所${at}に同じ名前のファイルがあるため、復元できませんでした。何も変更していません。隔離したファイルを戻すには、いまあるファイルを先に隔離するか削除してから、もう一度「復元」を押してください。`,
    'no-folder': restoring
      ? `元の場所のフォルダ${folder ? `（${folder}）` : ''}がないため、復元できませんでした。何も変更していません。${folder ? 'そのフォルダを作成してから、もう一度「復元」を押してください。' : 'サーバー管理者に、WebGenEngine のフォルダの場所を確認してもらってください。'}`
      : 'このファイルのあるフォルダが見つからないため、隔離できませんでした（移動されたか、削除された可能性があります）。一覧を再読み込みしました。',
    changed: '隔離したあとにファイルの内容が変わっているため、復元できませんでした。何も変更していません。このファイルは復元せず、データのフォルダが書き換えられていないか、サーバー管理者に確認してもらってください。',
    'move-failed': 'ファイルを移動できませんでした。サーバーのフォルダの書き込み権限を確認してください。何も変更していません。',
    busy: 'ほかの隔離か復元を実行中です。少し待ってから、もう一度押してください。',
    unreadable: 'このファイルは読み取れないため、隔離できませんでした（読み取れないと元に戻せません）。サーバー管理者に、権限を確認するか削除してもらってください。',
    'no-list': 'このサーバーでは、隔離はできません。',
    // The window that asks who one is was closed without confirming.
    reauth: '本人確認が完了しなかったため、何も変更していません。',
  }[reason] ?? null;
}

/**
 * Whether a refusal means the list shown is out of date, so it is read again: a file in the way of
 * one put back is listed then, to be moved aside first.
 */
export const refusalReloads = (reason, restoring = false) => ['no-finding', 'no-quarantine', 'occupied'].includes(reason) || (reason === 'no-folder' && !restoring);

/** What they are compared with: the first check, or who took them as checked and when. */
const againstWords = (accepted, thisYear) => {
  if (accepted?.at == null) return '確認済みの内容を読み取れなかったため、いまの内容をすべて変更として表示しています。';
  return accepted.by ? `${when(accepted.at, thisYear)} に ${accepted.by} が確認済みにした内容と比べています。` : `${when(accepted.at, thisYear)} の最初の確認のときの内容と比べています。`;
};

/**
 * When the change cannot be taken as checked here (not all of it is shown): what to do, with the
 * command for the server administrator. `scope`: public, site or site-configs.
 */
export const notShownWords = (scope) => `変更が多いか長いため、この画面ではすべてを表示できず、確認済みにできません。サーバー管理者に内容を確認してもらい、問題が無ければ確認済みにしてもらってください（詳細: php index.php --accept-htaccess ${scope}）。`;

/** Where a line added or taken away is: 「12 行目（WebGenEngine の設定の後ろ）」「WebGenEngine の設定の前の 3 行目にあった行」. */
export function lineAtWords(c, added) {
  const side = c.side === 'before' ? '前' : '後ろ';
  return added ? `${c.line} 行目（WebGenEngine の設定の${side}）` : `WebGenEngine の設定の${side}の ${c.line} 行目にあった行`;
}

/**
 * The lines outside the block that changed (§4.8), for the list under the finding: what they are
 * compared with, the headings of the lines added and taken away, how many are not shown, and what
 * to do when not all is shown. `lines`: the server's { added: [{ side, line, text }], addedCount,
 * removed, removedCount, acceptable, otherFolder?, accepted: { at, by } }, or, for too many lines to
 * compare one by one, { many, lineCount, acceptedLineCount, acceptable: false, accepted }.
 */
export function linesWords(lines, scope, thisYear = null) {
  const more = (count, shown) => (count > shown ? `ほかに ${count - shown} 行あります（表示していません）。` : '');
  return {
    against: againstWords(lines.accepted, thisYear),
    many: lines.many ? `行が多いため（いま ${lines.lineCount} 行、確認済みの内容は ${lines.acceptedLineCount} 行）、追加・削除された行は表示していません。` : null,
    folder: lines.otherFolder ? (lines.addedCount === 0 && lines.removedCount === 0 ? '行は確認済みの内容と同じです。' : null) : null,
    added: lines.addedCount > 0 ? `追加された行（${lines.addedCount} 行）` : null,
    addedMore: more(lines.addedCount ?? 0, lines.added?.length ?? 0),
    removed: lines.removedCount > 0 ? `削除された行（${lines.removedCount} 行）` : null,
    removedMore: more(lines.removedCount ?? 0, lines.removed?.length ?? 0),
    notShown: lines.acceptable === false ? notShownWords(scope) : null,
  };
}

/**
 * The site's other .htaccess, .user.ini, php.ini and links, or the .htaccess above (scope "above"),
 * that changed (§4.8): what they are compared
 * with, the headings of the files added, changed and taken away, what a file not shown is, and what
 * to do when not all is shown. `configs`: the server's { added: [{ path, lines? , state? }],
 * addedCount, changed, changedCount, removed: [{ path }], removedCount, acceptable, accepted }.
 */
export function configsWords(configs, scope = 'site-configs', thisYear = null) {
  return {
    against: againstWords(configs.accepted, thisYear),
    added: configs.addedCount > 0 ? `追加されたファイル（${configs.addedCount} 個）` : null,
    changed: configs.changedCount > 0 ? `変更されたファイル（${configs.changedCount} 個。いまの内容）` : null,
    removed: configs.removedCount > 0 ? `削除されたファイル（${configs.removedCount} 個）` : null,
    state: (s) => ({ link: 'リンク（別の場所のファイルかフォルダを指すもの）のため、内容は表示できません。', special: 'ふつうのファイルではないため、内容は表示できません。', unreadable: '読み取れないため、内容は表示できません。', 'other-owner': 'このサーバーで PHP を実行している利用者のファイルではない（サーバー会社やほかのアカウントのもの）ため、内容は表示しません。' })[s] ?? '',
    notShown: configs.acceptable !== false ? null
      : [...(configs.added ?? []), ...(configs.changed ?? [])].some((f) => f.state === 'other-owner')
        ? `ほかの利用者のファイルを含むため、この画面では内容を表示せず、確認済みにできません。サーバー管理者に内容を確認してもらい、問題が無ければ確認済みにしてもらってください（詳細: php index.php --accept-htaccess ${scope}）。`
        : notShownWords(scope),
  };
}

/** What the window asks before a change is taken as checked (§4.8): all of it is on the screen. */
export function acceptQuestion(f) {
  return {
    title: 'この変更を確認済みにしますか？',
    lines: [
      f.path ? placeWords(f) : `${PLACE_WORDS[f.scope] ?? f.scope}の中の設定ファイル`,
      '画面に表示しているすべての変更を、確認済みとして記録します。以後は、いまの内容から変更されたときに表示されます。',
      'サーバー管理者が書いたものか、サーバーの管理画面が書き込んだものであることを確認してから押してください。',
      'ファイルを PHP などとして実行させる行は、確認済みにしても引き続き表示されます。',
    ],
  };
}

/** Why taking a change as checked was refused, in words; null when the server's own words should be used. */
export function acceptRefusal(reason, scope = 'site') {
  return {
    stale: '表示したあとで内容が変更されたため、確認済みにできませんでした。何も変更していません。一覧を再読み込みしました。内容を確認してから、もう一度押してください。',
    'not-shown': `何も変更していません。${notShownWords(scope)}`,
    'no-folder': '公開サイトのフォルダが見つからないため、確認済みにできませんでした。何も変更していません。サーバー管理者に settings.php の siteDir を確認してもらってください。',
    unreadable: 'ファイルを読み取れないため、確認済みにできませんでした。サーバー管理者に、ファイルの権限と大きさを確認してもらってください。',
    'save-failed': '確認済みの内容を保存できませんでした。何も変更していません。サーバー管理者に、データのフォルダの書き込み権限を確認してもらってください。',
    'no-list': 'このサーバーでは、確認済みにする操作はできません。',
    reauth: '本人確認が完了しなかったため、何も変更していません。',
  }[reason] ?? null;
}
/** Whether a refusal of taking the lines as checked means they are out of date (read again). */
export const acceptReloads = (reason) => reason === 'stale';

/** When a finding was first found, and a file moved aside: 「12月9日（水）18:02 に検出」. */
export const sinceWords = (ms, thisYear = null) => `${when(ms, thisYear)} に検出`;
export const movedWords = (q, thisYear = null) => `${when(q.at, thisYear)} に ${q.by} が隔離`;
