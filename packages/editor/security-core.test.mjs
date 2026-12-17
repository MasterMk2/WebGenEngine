// What the security screen says (security-core.mjs, docs/design/security-status.md).
// Run: node --test packages/editor/security-core.test.mjs

process.env.TZ = 'Asia/Tokyo';

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { acceptQuestion, acceptRefusal, acceptReloads, browserWords, configsWords, findingWords, itemWords, lineAtWords, linesWords, markWords, moveRefusal, movedWords, placeWords, quarantineQuestion, refusalReloads, restoreQuestion, sinceWords, summaryWords } from './security-core.mjs';
import * as core from './security-core.mjs';

test('the published site refusing scripts, seen from the browser (C15, §3.2): what the two pictures say', () => {
  assert.equal(typeof core.siteScriptResult, 'function');
  // The script answered as a picture: it ran (whatever the picture beside it did).
  assert.equal(core.siteScriptResult(true, true), 'runs');
  assert.equal(core.siteScriptResult(false, true), 'runs');
  // The picture alone: the site's folder is reached, and refuses the script.
  assert.equal(core.siteScriptResult(true, false), 'refused');
  // Neither: not known (the site not reached from here, its address wrong, the browser refusing): never "refused".
  assert.equal(core.siteScriptResult(false, false), 'unchecked');
  // The mark the script leaves when run (told by the server's "done"): it ran, even when what it
  // answered was not a picture (a php.ini's prepend that prints; the review of #232, low 1).
  assert.equal(core.siteScriptResult(true, false, true), 'runs');
  assert.equal(core.siteScriptResult(false, false, true), 'runs');
  assert.equal(core.siteScriptResult(true, false, false), 'refused');
  const item = (result) => core.siteScriptItem(result);
  assert.equal(item('runs').level, 'alert');
  assert.equal(item('refused').level, 'ok');
  assert.equal(item('unchecked').level, 'notice');
  assert.equal(item('failed').level, 'notice');
  assert.match(core.siteScriptWords(item('runs')).text, /PHP.*実行される/);
  // What was looked at is a .php file, and a run that answered what is not a picture and left no mark
  // is not seen: "not found", never "confirmed not to run", nor of scripts other than PHP.
  assert.match(core.siteScriptWords(item('refused')).text, /PHP の実行は見つかりませんでした/);
  assert.doesNotMatch(core.siteScriptWords(item('refused')).text, /実行されないこと|スクリプト/);
  assert.match(core.siteScriptWords(item('unchecked')).text, /確認できませんでした/);
  assert.doesNotMatch(core.siteScriptWords(item('unchecked')).text, /実行されないこと|見つかりませんでした/);
  assert.match(core.siteScriptWords(item('failed')).text, /確認できませんでした/);
});

const now = Date.UTC(2026, 11, 9, 9, 0); // 18:00 in Tokyo
const min = 60_000;

test('cron: never, stopped, running', () => {
  assert.match(itemWords({ id: 'cron', state: 'never', lastRun: null, now }, now).text, /まだ一度も実行されていません/);
  assert.equal(itemWords({ id: 'cron', state: 'never', lastRun: null, now }, now).link.href, 'operations.html');
  const stale = itemWords({ id: 'cron', state: 'stale', lastRun: now - 3 * 24 * 60 * min, now }, now);
  assert.match(stale.text, /停止しています（最後の実行は 3 日前）/);
  assert.equal(stale.link.text, 'cron の状態を確認');
  const ok = itemWords({ id: 'cron', state: 'ok', lastRun: now - 2 * min, now }, now);
  assert.match(ok.text, /動作しています（最後の実行は 2 分前）/);
  assert.equal(ok.link, undefined);
});

test('backups: none, old, off, fine', () => {
  assert.match(itemWords({ id: 'backups', state: 'none', latest: null }, now).text, /まだありません/);
  const latest = { at: now - 3 * 24 * 60 * min, local: '2026-12-06T03:00' };
  assert.match(itemWords({ id: 'backups', state: 'old', latest }, now, 2026).text, /^最後のバックアップは 12月6日（日）3:00 です。2 日以上/);
  const off = itemWords({ id: 'backups', state: 'off', latest: null }, now).text;
  assert.match(off, /backups: false/);
  assert.match(off, /バックアップはまだありません/);
  assert.match(itemWords({ id: 'backups', state: 'ok', latest: { at: now, local: '2026-12-09T03:00' } }, now, 2026).text, /12月9日（水）3:00/);
  // Given up on opening the editor after tries cut off three days in a row (the review of #223): said, with what to do.
  const cut = itemWords({ id: 'backups', state: 'old', latest, cutOff: 3 }, now, 2026).text;
  assert.match(cut, /^最後のバックアップは 12月6日（日）3:00 です。/);
  assert.match(cut, /3 日続けて.*止められ/);
  assert.match(cut, /cron/);
  assert.match(itemWords({ id: 'backups', state: 'none', latest: null, cutOff: 3 }, now).text, /3 日続けて/);
  assert.doesNotMatch(itemWords({ id: 'backups', state: 'old', latest }, now, 2026).text, /日続けて/);
});

test('the second step: names, at most five and how many more', () => {
  assert.match(itemWords({ id: 'second-factor', required: true, without: [], withoutCount: 0 }, now).text, /全員が設定済み/);
  const some = itemWords({ id: 'second-factor', required: true, without: ['a', 'b', 'c', 'd', 'e'], withoutCount: 7 }, now);
  assert.match(some.text, /まだ設定していないユーザーがいます：a、b、c、d、e ほか 2 人/);
  assert.equal(some.link.href, 'account.html');
  assert.match(itemWords({ id: 'second-factor', required: false, without: ['writer'], withoutCount: 1 }, now).text, /secondFactor: optional.*設定していないユーザー：writer。/);
  assert.match(itemWords({ id: 'second-factor', required: false, without: [], withoutCount: 0 }, now).text, /任意.*全員が設定済み/);
});

test('settings this version does not use (updates.md §11): by file, the names given and how many more', () => {
  const words = itemWords({ id: 'unused-settings', level: 'notice', files: [
    { file: 'theme.json', names: ['fontSize.h9', 'shadow'], count: 2 },
    { file: 'site.json', names: ['timeZone'], count: 3 },
    { file: 'other.json', names: ['x'], count: 1 },
  ] }, now);
  assert.equal(words.title, '使われていない設定');
  assert.equal(words.text, 'このバージョンの WebGenEngine では使わない設定があります（色・スタイル（theme.json）の設定名: fontSize.h9、shadow。サイト設定（site.json）の設定名: timeZone ほか 2 件）。新しいバージョンで保存された設定なら、そのバージョンに更新すると使われます。それまでは、これらの設定が無いものとして、既定値で表示しています。ファイルからは消していません。');
});

test('PHP: its version, the day its fixes end, and when the table was written', () => {
  assert.equal(itemWords({ id: 'php', state: 'security', version: '8.3.36', securityUntil: '2027-12-31', asOf: '2026-12' }, now).text, 'PHP 8.3.36 です。セキュリティ更新は 2027年12月31日まで提供されます（2026年12月時点の情報）。');
  assert.match(itemWords({ id: 'php', state: 'ending', version: '8.2.30', securityUntil: '2026-12-31', asOf: '2026-12' }, now).text, /2026年12月31日で終了します。それまでに/);
  assert.match(itemWords({ id: 'php', state: 'ended', version: '8.1.33', securityUntil: '2025-12-31', asOf: '2026-12' }, now).text, /2025年12月31日で終了しています/);
  assert.match(itemWords({ id: 'php', state: 'ended', version: '8.0.30', asOf: '2026-12' }, now).text, /8\.0\.30 のセキュリティ更新は終了しています/);
  assert.match(itemWords({ id: 'php', state: 'newer', version: '8.6.0', asOf: '2026-12' }, now).text, /表より新しい/);
});

test('HTTPS, the site\'s folder, the origins, the passphrase', () => {
  assert.match(itemWords({ id: 'https', editor: 'https', site: 'http' }, now).text, /http:\/\/ です（HTTPS が無効です）/);
  assert.match(itemWords({ id: 'https', editor: 'local', site: 'local' }, now).text, /この PC の中だけ/);
  assert.match(itemWords({ id: 'https', editor: 'https', site: 'none' }, now).text, /設定されていません/);
  assert.match(itemWords({ id: 'https', editor: 'https', site: 'https' }, now).text, /HTTPS（https:\/\/）です/);
  assert.match(itemWords({ id: 'site-scripts', state: 'skipped', scripts: ['contact.php'], many: false }, now).text, /スクリプト（contact\.php）がある/);
  assert.match(itemWords({ id: 'site-scripts', state: 'skipped', scripts: [], many: true }, now).text, /スクリプト（多数）/);
  for (const state of ['off', 'missing', 'changed', 'no-folder', 'ok']) assert.notEqual(itemWords({ id: 'site-scripts', state }, now).text, '');
  assert.match(itemWords({ id: 'same-origin', state: 'allowed' }, now).text, /sameOriginScripts: true/);
  assert.match(itemWords({ id: 'same-origin', state: 'apart' }, now).text, /おすすめ/);
  // Passkeys on one origin (passkey.md §2.4): said only where the operator let them in, its setting's name at the end.
  assert.match(itemWords({ id: 'same-origin', state: 'same' }, now).text, /パスキーでのログインは使えません。$/);
  for (const state of ['same', 'allowed', 'no-site']) {
    const text = itemWords({ id: 'same-origin', state, passkeys: true }, now).text;
    assert.match(text, /パスキーでログインできるようになっています（設定名: settings\.php の sameOriginPasskeys）。/, state);
    assert.match(text, /持ち出すおそれがあります。/, state);
    assert.doesNotMatch(text, /使えません。$/, state);
  }
  assert.match(itemWords({ id: 'same-origin', state: 'allowed', passkeys: true }, now).text, /sameOriginScripts: true.*sameOriginPasskeys.*分けることをおすすめします。$/);
  assert.doesNotMatch(itemWords({ id: 'same-origin', state: 'allowed' }, now).text, /パスキー/);
  assert.doesNotMatch(itemWords({ id: 'same-origin', state: 'apart', passkeys: true }, now).text, /パスキー/);
  assert.match(itemWords({ id: 'passphrase' }, now).text, /first-admin\.txt/);
});

test('the files: not checked, fine, found', () => {
  assert.match(itemWords({ id: 'files', state: 'none' }, now).text, /確認は行いません/);
  const fine = itemWords({ id: 'files', state: 'checked', known: 132, total: 0, checkedAt: now, made: '2026-12-09T08:00:00Z' }, now, 2026);
  assert.equal(fine.text, '本体ファイル 132 個に、書き換えや見覚えのないファイルはありません（12月9日（水）18:00 に確認）。この WebGenEngine の一式は 2026年12月9日に作成されたものです。');
  assert.match(itemWords({ id: 'files', state: 'checked', known: 1, total: 0, checkedAt: now, made: '2026-12-09T16:00:00Z' }, now).text, /2026年12月10日に作成/, 'the kit\'s day as in Japan, not UTC\'s');
  assert.doesNotMatch(itemWords({ id: 'files', state: 'checked', known: 1, total: 0, checkedAt: now, made: 'not a time' }, now).text, /作成/);
  assert.equal(itemWords({ id: 'files', state: 'checked', known: 132, total: 3, checkedAt: now }, now, 2026).text, '本体ファイルに、書き換えられたファイルや見覚えのないファイルが 3 件あります（12月9日（水）18:00 に確認）。下の一覧を確認してください。');
});

test('findings: what each is and what to do', () => {
  assert.deepEqual(findingWords({ kind: 'unknown', what: 'script' }).what, '見覚えのないスクリプト');
  assert.match(findingWords({ kind: 'unknown', what: 'script' }).todo, /「隔離」/);
  assert.match(findingWords({ kind: 'unknown', what: 'served' }).what, /編集画面のアドレスから表示/);
  assert.match(findingWords({ kind: 'unknown', what: 'config' }).what, /設定ファイル/);
  assert.equal(findingWords({ kind: 'unknown', what: 'other' }).what, '見覚えのないファイル');
  assert.match(findingWords({ kind: 'changed', scope: 'home', path: 'packages/server/Api.php' }).todo, /アップロードし直して/);
  assert.match(findingWords({ kind: 'changed', scope: 'public', path: 'index.php' }).todo, /場所の行/);
  assert.match(findingWords({ kind: 'link' }).todo, /隔離できません/);
  for (const kind of ['missing', 'settings', 'list-missing', 'list-broken', 'incomplete']) assert.notEqual(findingWords({ kind }).what, kind);
  assert.equal(placeWords({ scope: 'home', path: 'packages/server/x.php' }), 'WebGenEngine のフォルダ / packages/server/x.php');
  assert.equal(placeWords({ scope: 'public', path: 'evil.php' }), '編集画面の公開フォルダ / evil.php');
  assert.equal(placeWords({ scope: 'home', path: '' }), 'WebGenEngine のフォルダ');
  assert.equal(sinceWords(now, 2026), '12月9日（水）18:00 に検出');
  assert.equal(movedWords({ at: now, by: 'chief' }, 2026), '12月9日（水）18:00 に chief が隔離');
});

test('the summary line, the mark, the browser\'s check', () => {
  assert.equal(summaryWords({ alert: 2, notice: 0 }), '対応が必要な項目が 2 件あります。');
  assert.equal(summaryWords({ alert: 1, notice: 3 }), '対応が必要な項目が 1 件あります。確認をおすすめする項目も 3 件あります。');
  assert.equal(summaryWords({ alert: 0, notice: 1 }), '対応が必要な項目はありません。確認をおすすめする項目が 1 件あります。');
  assert.equal(summaryWords({ alert: 0, notice: 0 }), '問題は見つかりませんでした。');
  assert.equal(markWords({ alerts: 2, notices: 1 }, false), 'セキュリティ（要対応 2）');
  assert.equal(markWords({ alerts: 0, notices: 1 }, true), 'セキュリティ');
  assert.equal(markWords({ alerts: 0, notices: 1 }, false), null);
  // The files not checked yet (§4.5.1, #385): the navigation says so, never the plain name; elsewhere no mark.
  assert.equal(markWords({ alerts: 0, notices: 0, checking: true }, true), 'セキュリティ（確認中）');
  assert.equal(markWords({ alerts: 0, notices: 0, checking: true }, false), null);
  assert.equal(markWords({ alerts: 1, notices: 0, checking: true }, false), 'セキュリティ（要対応 1）');
  assert.match(browserWords({ probes: 3, open: [] }).text, /（3 件）が、ブラウザから読み取れない/);
  assert.match(browserWords({ probes: 3, open: ['/wge-x/settings.php'] }).text, /読み取れる状態です（\/wge-x\/settings\.php）/);
});

test('the files\' checks not completed (§13.1): when they last were, a result not kept', () => {
  const last = new Date(2026, 11, 10, 18, 5).getTime();
  assert.equal(itemWords({ id: 'files', level: 'alert', state: 'error', lastChecked: last }, now, 2026).text,
    '本体ファイルを確認できませんでした（確認の途中で止まりました）。最後に確認できたのは 12月10日（木）18:05 です。サーバー管理者に、サーバーのエラーログを確認してもらってください。');
  assert.doesNotMatch(itemWords({ id: 'files', level: 'alert', state: 'error' }, now).text, /最後に確認できた/);
  const unkept = itemWords({ id: 'files', level: 'alert', state: 'checked', total: 0, known: 120, checkedAt: last, unkept: 'write' }, now, 2026).text;
  assert.match(unkept, /^本体ファイル 120 個に、書き換えや見覚えのないファイルはありません（12月10日（木）18:05 に確認）。/);
  assert.match(unkept, /ただし、確認の結果を保存できませんでした。.*サーバー管理者に、データのフォルダの空き容量と書き込みの権限を確認してもらってください。$/);
  assert.doesNotMatch(itemWords({ id: 'files', level: 'ok', state: 'checked', total: 0, known: 120, checkedAt: last }, now, 2026).text, /保存できませんでした/);
  // Too large to be kept (findings with long paths, in their thousands): the list below is what to look at.
  assert.equal(itemWords({ id: 'files', level: 'alert', state: 'checked', total: 1000, known: 120, checkedAt: last, unkept: 'large' }, now, 2026).text,
    '本体ファイルに、書き換えられたファイルや見覚えのないファイルが 1000 件あります（12月10日（木）18:05 に確認）。下の一覧を確認してください。見つかったものが多すぎて、確認の結果を保存できませんでした。このままでは、定期実行（cron）での確認とメールでのお知らせが、前の結果のままになります。');
});

test('cron\'s check stopped by its time limit (§13.2, the review of #301): said with the files, and where it stopped', () => {
  const last = new Date(2026, 11, 10, 18, 5).getTime();
  const late = new Date(2026, 11, 11, 3, 0).getTime();
  assert.equal(itemWords({ id: 'files', level: 'alert', state: 'checked', total: 0, known: 120, checkedAt: last, cronUnfinished: late }, now, 2026).text,
    '本体ファイル 120 個に、書き換えや見覚えのないファイルはありません（12月10日（木）18:05 に確認）。ただし、定期実行（cron）での確認が、12月11日（金）3:00 に時間の上限（3 分）までに終わりませんでした。終わらなかった部分は確認できていません。大量のファイルや大きなファイルが置かれていないか、サーバー管理者に確認してもらってください。');
  assert.doesNotMatch(itemWords({ id: 'files', level: 'ok', state: 'checked', total: 0, known: 120, checkedAt: last }, now, 2026).text, /時間の上限/);
  const time = findingWords({ kind: 'incomplete', what: 'time' });
  assert.equal(time.what, '時間の上限までに、最後まで確認できませんでした');
  assert.match(time.todo, /確認できていない部分に何があるかは分かりません。/);
  assert.equal(findingWords({ kind: 'incomplete' }).what, 'ファイルが多すぎるため、一部を確認できませんでした');
});

test('a version folder not looked into (the second review of #301, low 4): which, and what to do', () => {
  const version = { scope: 'home', path: 'versions/0.0.9-00000000', kind: 'incomplete', what: 'version' };
  assert.equal(findingWords(version).what, 'バージョンのフォルダが多すぎるため、このフォルダの中は確認していません');
  assert.equal(findingWords(version).todo, '更新で残るのは、動いているバージョンとその前のバージョンのフォルダだけです。心当たりが無ければ、サーバー管理者にこのフォルダを削除してもらってください。');
  assert.equal(placeWords(version), 'WebGenEngine のフォルダ / versions/0.0.9-00000000');
});

test('the security review of 2026-12-10: a check that stops, what is told of besides, the mark when the server cannot say', () => {
  // An item the server could not make is an alert that says so (the files, and any other).
  assert.match(itemWords({ id: 'files', level: 'alert', state: 'error' }, now).text, /確認できませんでした.*エラーログ/);
  assert.equal(itemWords({ id: 'backups', level: 'alert', state: 'error' }, now).title, 'バックアップ');
  assert.match(itemWords({ id: 'backups', level: 'alert', state: 'error' }, now).text, /この項目を確認できませんでした/);
  assert.match(itemWords({ id: 'cron', state: 'stopping', stopped: 2, lastRun: now - min, now }, now).text, /途中で止まった実行があります（この 1 日で 2 回）/);
  // Lines outside WebGenEngine's block, in the site's folder and the editor's public folder.
  const detail = [{ what: 'SetHandler', line: 4 }, { what: 'php_value', line: 7 }];
  assert.match(itemWords({ id: 'site-scripts', state: 'outside', detail }, now).text, /実行させる行があります（SetHandler（4 行目）、php_value（7 行目））/);
  assert.match(findingWords({ kind: 'outside', detail }).what, /SetHandler（4 行目）、php_value（7 行目）/);
  assert.match(findingWords({ kind: 'special' }).what, /名前付きパイプ/);
  assert.match(findingWords({ kind: 'unreadable' }).what, /読み取れません/);
  assert.match(findingWords({ kind: 'unchecked' }).what, /公開フォルダを確認できません/);
  assert.match(findingWords({ kind: 'unknown', what: 'quarantine' }).what, /隔離用のフォルダ/);
  assert.match(findingWords({ kind: 'incomplete' }).todo, /確認できていない部分/);
  // The mark when the server could not say: shown everywhere.
  assert.equal(markWords(null, false), 'セキュリティ（確認できません）');
  assert.equal(markWords(null, true), 'セキュリティ（確認できません）');
  // Putting back a file that changes how PHP or the server works is asked more plainly.
  assert.ok(restoreQuestion({ scope: 'public', path: 'sub/.user.ini' }).lines.some((l) => /設定ファイル.*サーバー管理者が置いたもの/.test(l)));
  assert.ok(restoreQuestion({ scope: 'public', path: '.htaccess' }).lines.some((l) => /設定ファイル/.test(l)));
  assert.ok(!restoreQuestion({ scope: 'public', path: 'evil.php' }).lines.some((l) => /設定ファイル/.test(l)));
  assert.match(moveRefusal('unreadable'), /読み取れないため、隔離できませんでした/);
});

test('the windows and the refusals', () => {
  const q = quarantineQuestion({ scope: 'home', path: 'packages/server/x.php' });
  assert.equal(q.title, 'このファイルを隔離しますか？');
  assert.equal(q.lines[0], 'WebGenEngine のフォルダ / packages/server/x.php');
  assert.ok(q.lines.some((l) => /「復元」で元の場所に戻せます/.test(l)));
  const r = restoreQuestion({ scope: 'data', path: 'plugins/x.php' });
  assert.equal(r.lines[0], 'データのフォルダ / plugins/x.php');
  assert.ok(r.lines.some((l) => /また実行できる状態/.test(l)));
  for (const reason of ['no-finding', 'no-quarantine', 'link', 'occupied', 'no-folder', 'changed', 'move-failed', 'busy', 'no-list', 'reauth']) assert.ok(moveRefusal(reason), reason);
  assert.match(moveRefusal('reauth'), /何も変更していません/);
  assert.equal(moveRefusal('forbidden'), null);
});

test('the lines outside a .htaccess\'s block changed from those accepted (§4.8)', () => {
  // A finding in the editor's public folder or the site's, compared by the check of the files.
  const f = findingWords({ kind: 'outside-changed', scope: 'public', path: '.htaccess' });
  assert.equal(f.what, 'WebGenEngine の設定の外の行が、確認済みの内容から変更されています');
  assert.match(f.todo, /PHP のバージョンなどを変更したときにも.*「確認済みにする」を押してください。心当たりが無ければ、サーバー管理者に/);
  assert.match(findingWords({ kind: 'outside-changed', scope: 'site', path: '.htaccess', lines: { otherFolder: true } }).what, /フォルダの場所が、確認済みの内容を記録したときと違います/);
  assert.equal(itemWords({ id: 'site-scripts', state: 'ok' }, now).text, '公開サイトのフォルダでは、PHP などのスクリプトが実行されない設定（.htaccess）になっています。');
  assert.equal(placeWords({ scope: 'site', path: '.htaccess' }), '公開サイトのフォルダ / .htaccess');
  const lines = { sha256: 'a'.repeat(64), base: 'b'.repeat(64), added: [{ side: 'after', line: 12, text: 'SetEnv PHP_VALUE x' }], addedCount: 1, removed: [], removedCount: 0, acceptable: true, accepted: { at: now, by: '' } };
  // What they are compared with, the headings, where each line is.
  assert.equal(linesWords(lines, 'public', 2026).against, '12月9日（水）18:00 の最初の確認のときの内容と比べています。');
  assert.equal(linesWords({ ...lines, accepted: { at: now, by: 'chief' } }, 'public', 2026).against, '12月9日（水）18:00 に chief が確認済みにした内容と比べています。');
  assert.match(linesWords({ ...lines, accepted: { at: null, by: null } }, 'public').against, /読み取れなかったため、いまの内容をすべて変更として表示しています/);
  assert.deepEqual([linesWords(lines, 'public').added, linesWords(lines, 'public').removed, linesWords(lines, 'public').addedMore, linesWords(lines, 'public').notShown], ['追加された行（1 行）', null, '', null]);
  assert.equal(lineAtWords({ side: 'after', line: 12 }, true), '12 行目（WebGenEngine の設定の後ろ）');
  assert.equal(lineAtWords({ side: 'before', line: 3 }, false), 'WebGenEngine の設定の前の 3 行目にあった行');
  // Not all shown: how many are not, and that only the server administrator may take it as checked.
  const part = linesWords({ ...lines, added: Array(20).fill(lines.added[0]), addedCount: 101, acceptable: false }, 'site');
  assert.equal(part.addedMore, 'ほかに 81 行あります（表示していません）。');
  assert.match(part.notShown, /この画面ではすべてを表示できず、確認済みにできません。.*（詳細: php index\.php --accept-htaccess site）。$/);
  const tooMany = linesWords({ sha256: 'a'.repeat(64), many: true, lineCount: 120000, acceptedLineCount: 3, acceptable: false, accepted: { at: now, by: '' } }, 'public');
  assert.match(tooMany.many, /^行が多いため（いま 120000 行、確認済みの内容は 3 行）、追加・削除された行は表示していません。$/);
  assert.deepEqual([tooMany.added, tooMany.removed], [null, null]);
  assert.match(tooMany.notShown, /--accept-htaccess public/);
  assert.equal(linesWords({ ...lines, added: [], addedCount: 0, otherFolder: true }, 'site').folder, '行は確認済みの内容と同じです。');
  // The site's other .htaccess, .user.ini and php.ini; the site's block taken away; what cannot be compared.
  const configs = { added: [{ path: 'sub2/.htaccess', lines: ['AddHandler x .jpg'] }], addedCount: 1, changed: [], changedCount: 0, removed: [{ path: 'old/.user.ini' }], removedCount: 1, acceptable: true, accepted: { at: now, by: '' } };
  const cw = configsWords(configs, 'site-configs', 2026);
  assert.deepEqual([cw.added, cw.changed, cw.removed, cw.notShown], ['追加されたファイル（1 個）', null, '削除されたファイル（1 個）', null]);
  assert.match(cw.state('link'), /リンク/);
  assert.match(configsWords({ ...configs, acceptable: false }).notShown, /--accept-htaccess site-configs/);
  assert.match(findingWords({ kind: 'configs-changed', scope: 'site', path: '' }).what, /設定ファイル（\.htaccess・\.user\.ini・php\.ini）が、確認済みの内容から変更されています/);
  assert.match(findingWords({ kind: 'outside-unchecked', scope: 'site', path: '.htaccess' }).what, /確認できませんでした/);
  assert.match(findingWords({ kind: 'site-missing', scope: 'site', path: '' }).todo, /siteDir/);
  // The .htaccess above the editor's and the site's folders, and a link below the site's (the second review).
  assert.match(findingWords({ kind: 'above-changed', scope: 'above', path: '' }).what, /上のフォルダの \.htaccess が、確認済みの内容から変更されています/);
  assert.equal(placeWords({ scope: 'above', path: '' }), '編集画面と公開サイトのフォルダの上のフォルダ');
  assert.match(configsWords({ ...configs, acceptable: false }, 'above').notShown, /--accept-htaccess above/);
  assert.match(cw.state('link'), /ファイルかフォルダ/);
  assert.equal(acceptQuestion({ scope: 'above', path: '' }).lines[0], '編集画面と公開サイトのフォルダの上のフォルダの中の設定ファイル');
  assert.match(itemWords({ id: 'site-scripts', state: 'removed', level: 'alert', scripts: ['shell.php'], many: false }, now).text, /^公開サイトのフォルダの \.htaccess から、スクリプトを実行しない WebGenEngine の設定が削除されています（フォルダにあるスクリプト: shell\.php）。次に何かを公開すると書き直されます。/);
  // The window, and the refusals.
  const q = acceptQuestion({ scope: 'site', path: '.htaccess' });
  assert.equal(q.title, 'この変更を確認済みにしますか？');
  assert.equal(q.lines[0], '公開サイトのフォルダ / .htaccess');
  assert.ok(q.lines.some((l) => /画面に表示しているすべての変更を、確認済みとして記録します/.test(l)));
  assert.ok(q.lines.some((l) => /実行させる行は、確認済みにしても引き続き表示されます/.test(l)));
  assert.equal(acceptQuestion({ scope: 'site', path: '' }).lines[0], '公開サイトのフォルダの中の設定ファイル');
  assert.match(acceptRefusal('stale'), /表示したあとで内容が変更されたため.*一覧を再読み込みしました。/);
  assert.match(acceptRefusal('not-shown', 'site-configs'), /--accept-htaccess site-configs/);
  for (const reason of ['stale', 'not-shown', 'no-folder', 'unreadable', 'save-failed', 'no-list', 'reauth']) assert.match(acceptRefusal(reason), /ください。|ません。|）。$/, reason);
  assert.equal(acceptRefusal('bad-request'), null);
  assert.equal(acceptReloads('stale'), true);
  assert.equal(acceptReloads('unreadable'), false);
});

test('the short look at the follow-ups (2026-12-11): the ways through a link, another\'s .htaccess above, folders not looked at', () => {
  // L1: a .htaccess above the folders as Apache reaches them.
  assert.equal(placeWords({ scope: 'public-path', path: '../.htaccess' }), '編集画面の公開フォルダ（リンクをたどる前の場所） / ../.htaccess');
  assert.equal(placeWords({ scope: 'site-path', path: '../.htaccess' }), '公開サイトのフォルダ（settings.php の siteDir に書かれた、リンクをたどる前の場所） / ../.htaccess');
  // L2: another's: its path only, and why it cannot be taken as checked here.
  const theirs = { added: [{ scope: 'public', path: '../.htaccess', state: 'other-owner' }], addedCount: 1, changed: [], changedCount: 0, removed: [], removedCount: 0, acceptable: false, accepted: { at: Date.UTC(2026, 11, 11), by: '' } };
  const w = configsWords(theirs, 'above');
  assert.match(w.state('other-owner'), /^このサーバーで PHP を実行している利用者のファイルではない（サーバー会社やほかのアカウントのもの）ため、内容は表示しません。$/);
  assert.match(w.notShown, /^ほかの利用者のファイルを含むため、この画面では内容を表示せず、確認済みにできません。.*--accept-htaccess above/);
  assert.match(configsWords({ ...theirs, added: [{ path: '../.htaccess', lines: ['x'] }] }, 'above').notShown, /^変更が多いか長いため/);
  // L4: folders above not looked at (open_basedir): a notice, with what to do.
  const unseen = findingWords({ kind: 'above-unseen', scope: 'above', path: '' });
  assert.match(unseen.what, /open_basedir/);
  assert.match(unseen.todo, /サーバー管理者に/);
});

test('a refused restore says which file or folder, and what to do next', () => {
  const q = { scope: 'public', path: 'sub/evil.php' };
  const occupied = moveRefusal('occupied', q, true);
  assert.match(occupied, /元の場所（編集画面の公開フォルダ \/ sub\/evil\.php）に同じ名前のファイルがあるため、復元できませんでした。/);
  assert.match(occupied, /いまあるファイルを先に隔離するか削除してから、もう一度「復元」を押してください。/);
  assert.match(moveRefusal('no-folder', q, true), /（編集画面の公開フォルダ \/ sub）がないため、復元できませんでした。.*そのフォルダを作成してから、もう一度「復元」を押してください。/);
  assert.match(moveRefusal('no-folder', { scope: 'public', path: 'evil.php' }, true), /サーバー管理者に/);
  assert.match(moveRefusal('changed', q, true), /復元せず、.*サーバー管理者に確認してもらってください。/);
  // Every refusal says what to do: press again, ask, or that the list was read again.
  for (const reason of ['no-finding', 'no-quarantine', 'link', 'occupied', 'no-folder', 'changed', 'move-failed', 'busy', 'unreadable']) {
    for (const restoring of [false, true]) assert.match(moveRefusal(reason, q, restoring), /ください。|再読み込みしました。/, `${reason} ${restoring}`);
  }
  // Moving aside, a folder gone means the list is out of date: it is read again, and said so.
  assert.match(moveRefusal('no-folder', q, false), /隔離できませんでした.*一覧を再読み込みしました。/);
  assert.equal(refusalReloads('no-folder', false), true);
  assert.equal(refusalReloads('no-folder', true), false);
  // A file in the way is listed, to be moved aside first.
  assert.equal(refusalReloads('occupied', true), true);
  assert.equal(refusalReloads('changed', true), false);
});

test('the database (MySQL or MariaDB, mysql.md §3.7): reached, not reached before, not reached now; the error number as 詳細, no technical words', () => {
  const ok = itemWords({ id: 'database', level: 'ok', state: 'ok' }, now);
  assert.equal(ok.title, '保存先のサーバー');
  assert.equal(ok.text, '保存先のサーバーに接続できています。');
  const was = itemWords({ id: 'database', level: 'notice', state: 'was-unreachable', last: now - 3 * 60 * min, count: 4, code: 2002, now }, now).text;
  assert.match(was, /^保存先のサーバーに接続できなかったことがあります（最後は 3 時間前、計 4 回、詳細: エラー 2002）。その間は編集画面が使えず/);
  assert.doesNotMatch(itemWords({ id: 'database', state: 'was-unreachable', last: now - min, count: 1, code: 0, now }, now).text, /詳細/);
  assert.match(itemWords({ id: 'database', level: 'alert', state: 'unreachable', code: 2006, now }, now).text, /^保存先のサーバーに接続できません（詳細: エラー 2006）。/);
  assert.match(itemWords({ id: 'database', level: 'alert', state: 'error' }, now).text, /この項目を確認できませんでした/);
  for (const text of [ok.text, was]) assert.doesNotMatch(text, /MySQL|MariaDB|データベース/);
});
