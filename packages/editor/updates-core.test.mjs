// node --test packages/editor/updates-core.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { applyQuestion, eventWords, keepQuestion, policyWords, reasonWords, rollbackQuestion, statusWords } from './updates-core.mjs';
import { findingWords, itemWords } from './security-core.mjs';

const now = Date.UTC(2026, 11, 11, 3, 0);
const base = { ready: true, policy: 'patch', version: '1.2.3', latest: null, okAt: now - 5 * 60_000, now, previous: null, history: [], failed: {} };

test('the state in words, and which buttons are shown', () => {
  assert.deepEqual(statusWords({ ...base, state: 'current' }), { text: '現在のバージョンは 1.2.3 です。最新のバージョンです（5 分前に確認）。', kind: 'ok', buttons: { check: true, apply: false, rollback: false, keep: false } });
  assert.equal(statusWords({ ...base, state: 'current', okAt: now }).text, '現在のバージョンは 1.2.3 です。最新のバージョンです（たった今確認）。');
  // The published pages not yet written again by the version running (site.md §3.3), after the state's words.
  assert.equal(statusWords({ ...base, state: 'current', okAt: now, rewrite: { left: 40, stalled: false } }).text, '現在のバージョンは 1.2.3 です。最新のバージョンです（たった今確認）。公開中のページの書き直しが済んでいません（残り 40）。cron が動いていれば、数分で終わります。動いていないときは、管理画面を開くたびに少しずつ進みます。');
  assert.equal(statusWords({ ...base, state: 'current', okAt: now, rewrite: { left: 2, stalled: true } }).kind, 'error');
  const available = statusWords({ ...base, state: 'available', latest: { version: '1.3.0', security: false } });
  assert.equal(available.text, '現在のバージョンは 1.2.3 です。新しいバージョン 1.3.0 があります（5 分前に確認）。');
  assert.equal(available.buttons.apply, true);
  assert.equal(statusWords({ ...base, state: 'available', latest: { version: '1.3.0', security: true } }).kind, 'error');
  assert.match(statusWords({ ...base, state: 'applying', latest: { version: '1.2.4' } }).text, /1\.2\.4 に、次の定期実行（cron、5 分以内）で更新します/);
  assert.equal(statusWords({ ...base, state: 'applying', latest: { version: '1.2.4' } }).buttons.apply, false);
  assert.match(statusWords({ ...base, state: 'trial', previous: { version: '1.2.2' } }).text, /動作を確認しています/);
  assert.equal(statusWords({ ...base, state: 'trial', previous: { version: '1.2.2' } }).buttons.rollback, true);
  assert.match(statusWords({ ...base, state: 'not-ready', ready: false }).text, /まだ使えません（配布元の準備中です）/);
  assert.equal(statusWords({ ...base, state: 'not-ready', ready: false }).buttons.check, false);
  assert.equal(statusWords({ ...base, state: 'off', policy: 'off' }).buttons.check, false);
  assert.equal(statusWords({ ...base, state: 'failed', latest: { version: '1.2.4' }, failed: { '1.2.4': { reason: 'self-check' } } }).text, '現在のバージョンは 1.2.3 です。新しいバージョン 1.2.4 に更新できませんでした（新しいバージョンの動作確認に失敗しました）。もう一度試すときは「1.2.4 に今すぐ更新」を押してください。');
  const reverted = statusWords({ ...base, state: 'failed', latest: { version: '1.2.4' }, failed: { '1.2.4': { reason: 'reverted' } } });
  assert.equal(reverted.text, '現在のバージョンは 1.2.3 です。バージョン 1.2.4 から前のバージョンに戻したため、1.2.4 には自動では更新しません。もう一度更新するときは「1.2.4 に今すぐ更新」を押してください。');
  assert.equal(reverted.kind, '');
  assert.match(statusWords({ ...base, state: 'stale', error: { reason: 'network' } }).text, /7 日以上.*配布元に接続できませんでした/);
  const back = statusWords({ ...base, state: 'rolled-back', history: [{ event: 'rolled-back', version: '1.2.3', from: '1.2.4', reason: 'error', error: 'syntax error (Blog.php, line 2)' }] });
  assert.equal(back.kind, 'error');
  assert.match(back.text, /1\.2\.4 でエラーが発生したため、1\.2\.3 に戻しました。（詳細: syntax error \(Blog\.php, line 2\)）/);
  // Stuck (the second review of 2026-12-11): an error, and the admin chooses; the button to keep it shown.
  const stuck = statusWords({ ...base, state: 'stuck', trial: { version: '1.2.3', stuck: true }, history: [{ event: 'stuck', version: '1.2.3', reason: 'previous-changed' }] });
  assert.equal(stuck.kind, 'error');
  assert.match(stuck.text, /^現在のバージョンは 1\.2\.3 です。更新後の動作確認に失敗しましたが、前のバージョンに戻せませんでした。前のバージョンのファイルか.*使い続けるか、前のバージョンに戻してください/);
  assert.deepEqual(stuck.buttons, { check: true, apply: false, rollback: false, keep: true });
  // Retrying: tried again and again, each failing as may pass.
  const retrying = statusWords({ ...base, state: 'retrying', latest: { version: '1.2.4' }, tried: { version: '1.2.4', count: 3, reason: 'transfer' } });
  assert.equal(retrying.kind, 'error');
  assert.match(retrying.text, /1\.2\.4 への更新を 3 回試しましたが、できていません（.+）。間隔を空けて試し続けます。/);
  assert.doesNotMatch(retrying.text, /。）/);
  assert.match(retrying.text, /すぐに試し直すときは「1\.2\.4 に今すぐ更新」を押してください。$/);
  assert.equal(retrying.buttons.apply, true);
});

test('each event of the history', () => {
  assert.equal(eventWords({ event: 'found', version: '1.2.4' }), '新しいバージョン 1.2.4 を確認しました。');
  assert.equal(eventWords({ event: 'requested', version: '1.3.0', by: 'chief' }), 'バージョン 1.3.0 への更新を予約しました（chief）。');
  assert.equal(eventWords({ event: 'applied', version: '1.2.4', from: '1.2.3' }), 'バージョン 1.2.3 から 1.2.4 に更新しました。');
  assert.match(eventWords({ event: 'applied', version: '1.2.4', from: '1.2.3', selfCheck: 'skipped' }), /更新前の動作確認ができませんでした/);
  assert.equal(eventWords({ event: 'kept', version: '1.2.4' }), 'バージョン 1.2.4 の動作を確認しました。');
  assert.equal(eventWords({ event: 'kept', version: '1.2.4', by: 'chief' }), 'バージョン 1.2.4 を使い続けることにしました（chief）。');
  assert.equal(eventWords({ event: 'rolled-back', version: '1.2.3', from: '1.2.4', reason: 'self-check' }), 'バージョン 1.2.4 で動作確認に失敗したため、1.2.3 に戻しました。');
  assert.equal(eventWords({ event: 'reverted', version: '1.2.3', from: '1.2.4', by: '#command-line' }), 'バージョン 1.2.4 から 1.2.3 に戻しました（コマンドライン）。');
  assert.equal(eventWords({ event: 'reverted', version: '1.2.3', from: '1.2.4', by: '#operator' }), 'バージョン 1.2.4 から 1.2.3 に戻しました（サーバー管理者）。');
  assert.equal(eventWords({ event: 'refused', version: '1.2.4', reason: 'php', minPhp: '8.4.0' }), 'バージョン 1.2.4 に更新できませんでした。このバージョンには PHP 8.4.0 以上が必要です。サーバーの管理画面で PHP のバージョンを切り替えてください。');
  // The published pages written again by the new version (site.md §3.2), and those left as they were.
  assert.equal(eventWords({ event: 'rewritten', version: '1.2.4', pages: 12 }), 'バージョン 1.2.4 で、公開中のページ 12 件を書き直しました。');
  assert.equal(eventWords({ event: 'rewritten', version: '1.2.4', pages: 12, failed: ['about', 'news'] }), 'バージョン 1.2.4 で、公開中のページ 12 件を書き直しました。ページ「about」「news」は、ソースを読めないため書き直せず、前のファイルのままです。エディタで開いて直し、公開し直してください。');
});

test('every reason the server gives has words, and a code not known is shown as one', () => {
  for (const r of ['not-ready', 'off', 'network', 'http', 'no-http', 'signature', 'manifest-broken', 'older', 'package-hash', 'package-broken', 'php', 'htaccess', 'index', 'write', 'disk', 'backup', 'busy', 'self-check', 'error', 'reverted', 'trial', 'up-to-date', 'changed', 'no-previous', 'transfer', 'resources', 'previous-changed', 'no-trial']) {
    assert.doesNotMatch(reasonWords(r), /エラーコード/, r);
    assert.match(reasonWords(r), /。$/, r);
  }
  assert.equal(reasonWords('php'), 'このバージョンには、より新しい PHP が必要です。サーバーの管理画面で PHP のバージョンを切り替えてください。');
  assert.equal(reasonWords('something-new'), '更新できませんでした（エラーコード: something-new）。');
});

test('the policy, and the two questions', () => {
  assert.match(policyWords('patch'), /修正版/);
  assert.match(policyWords('manual'), /自動では更新しません/);
  assert.equal(policyWords('nothing'), '');
  const a = applyQuestion({ latest: { version: '1.3.0' } });
  assert.equal(a.title, 'バージョン 1.3.0 に更新しますか？');
  assert.equal(a.yes, '更新');
  assert.ok(a.lines.some((l) => l.includes('バックアップ')));
  const r = rollbackQuestion({ version: '1.3.0', previous: { version: '1.2.4' } });
  assert.equal(r.title, 'バージョン 1.2.4 に戻しますか？');
  assert.equal(r.yes, '戻す');
  assert.match(r.impact.affects, /WebGenEngine 全体.*1\.2\.4/);
  assert.match(r.impact.undo, /今すぐ更新.*1\.3\.0/);
  assert.equal(a.impact, undefined, 'the update itself: a backup, and back by itself when it fails');
  const k = keepQuestion({ version: '1.2.4' });
  assert.equal(k.title, 'バージョン 1.2.4 を使い続けますか？');
  assert.equal(k.yes, '使い続ける');
  assert.ok(k.lines.some((l) => l.includes('サーバー管理者')));
});

test('the security status: the updates\' item and a list not signed', () => {
  const item = (more) => itemWords({ id: 'updates', level: 'ok', state: 'current', version: '1.2.3', policy: 'patch', latest: '1.2.3', okAt: now - 3_600_000, reason: null, now, ...more }, now);
  assert.deepEqual(item({}), { title: 'WebGenEngine の更新', text: '最新のバージョン（1.2.3）です（最後の確認は 1 時間前）。' });
  assert.match(item({ state: 'not-ready', level: 'notice' }).text, /配布元の準備中/);
  assert.equal(item({ state: 'available', level: 'notice', latest: '1.3.0' }).link.href, 'operations.html#updates');
  assert.match(item({ state: 'available', level: 'alert', latest: '1.3.0' }).text, /セキュリティの修正を含むため/);
  assert.match(item({ state: 'rolled-back', level: 'alert' }).text, /前のバージョン（1\.2\.3）に戻しました/);
  assert.match(item({ state: 'off', level: 'notice' }).text, /autoUpdate: off/);
  assert.match(item({ state: 'failed', level: 'notice', latest: '1.3.0', reason: 'self-check' }).text, /1\.3\.0 に更新できませんでした/);
  assert.match(item({ state: 'failed', level: 'notice', latest: '1.3.0', reason: 'reverted' }).text, /1\.3\.0 から前のバージョン（1\.2\.3）に戻しているため/);
  assert.match(item({ state: 'stuck', level: 'alert' }).text, /1\.2\.3 の動作確認に失敗しましたが、前のバージョンに戻せませんでした/);
  assert.equal(item({ state: 'stuck', level: 'alert' }).link.href, 'operations.html#updates');
  assert.match(item({ state: 'retrying', level: 'notice', latest: '1.2.4', reason: 'transfer' }).text, /1\.2\.4 への更新を何度か試しましたが/);
  assert.equal(itemWords({ id: 'updates', state: 'error', level: 'alert' }, now).title, 'WebGenEngine の更新');
  // The published pages not yet written again by the version running (site.md §3.3): said after its state.
  assert.equal(item({ level: 'notice', rewrite: { left: 12, stalled: false } }).text, '最新のバージョン（1.2.3）です（最後の確認は 1 時間前）。公開中のページの書き直しが済んでいません（残り 12）。cron が動いていれば、数分で終わります。動いていないときは、管理画面を開くたびに少しずつ進みます。');
  assert.match(item({ level: 'notice', rewrite: { left: null, stalled: false } }).text, /公開中のページの書き直しが済んでいません。cron が動いていれば/);
  assert.match(item({ level: 'notice', rewrite: { left: 3, stalled: true } }).text, /書き直しが止まっています（残り 3）。サーバーの空き容量/);
  assert.equal(findingWords({ kind: 'list-broken', what: 'signature', scope: 'home', path: 'versions/1.2.4-0a1b2c3d/checksums.json' }).what, 'ファイルの一覧が、配布元の署名と一致しません');
  assert.equal(findingWords({ kind: 'list-broken', scope: 'home', path: 'checksums.json' }).what, 'ファイルの一覧が読み取れません');
  assert.equal(findingWords({ kind: 'changed', what: 'before', scope: 'home', path: 'versions/1.2.4-0a1b2c3d/before.json' }).what, '前のバージョンに戻すための情報が、更新したときと違います');
  assert.equal(findingWords({ kind: 'changed', scope: 'home', path: 'packages/server/Api.php' }).what, '内容が配布時と違います');
  assert.match(eventWords({ event: 'stuck', version: '1.2.4', reason: 'previous-changed' }), /1\.2\.4 の動作確認に失敗しましたが、前のバージョンに戻せませんでした。前のバージョンのファイルか/);
});

test('the third review of 2026-12-11: a backup changed meanwhile, a template not known, a newer version while stuck, a trial.json not the switch\'s', () => {
  assert.match(reasonWords('backup-changed'), /バックアップ.*変わ.*1 時間後にもう一度試します。$/);
  assert.match(reasonWords('template'), /index\.php.*知らない.*。$/);
  assert.doesNotMatch(reasonWords('template'), /変更されている/);
  const stuck = { ...base, state: 'stuck', trial: { version: '1.2.3', stuck: true }, history: [{ event: 'stuck', version: '1.2.3', reason: 'previous-changed' }] };
  const newer = statusWords({ ...stuck, latest: { version: '1.2.4' }, newer: true, auto: false });
  assert.match(newer.text, /新しいバージョン 1\.2\.4 に更新することもできます。/);
  assert.deepEqual(newer.buttons, { check: true, apply: true, rollback: false, keep: true });
  const auto = statusWords({ ...stuck, latest: { version: '1.2.4' }, newer: true, auto: true });
  assert.match(auto.text, /新しいバージョン 1\.2\.4 に、次の定期実行（cron、5 分以内）で更新します。/);
  assert.equal(auto.buttons.apply, false);
  const trial = findingWords({ kind: 'changed', what: 'trial', scope: 'home', path: 'versions/1.2.4-0a1b2c3d/trial.json' });
  assert.match(trial.what, /動作確認中であることを示すファイル（trial\.json）/);
  assert.match(trial.todo, /サーバー管理者/);
});
