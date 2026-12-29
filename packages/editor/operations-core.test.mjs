// node --test packages/editor/operations-core.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import * as core from './operations-core.mjs';
import { ago, backupRefusal, commandNotes, cronWords, fieldValue, localLabel, nextHour, restoreQuestion, scheduleMark, scheduleRefusal, scheduleWords, sizeLabel, zoneWords } from './operations-core.mjs';

test('the operator\'s files a restore leaves: how to put them back by hand, on the backups\' screen (operations.md §5, C20)', () => {
  assert.equal(typeof core.operatorFilesSteps, 'function');
  const s = core.operatorFilesSteps();
  assert.match(s.summary, /戻すには$/);
  // Where they are, by the backup's folder name (shown in the list), and what is in it.
  assert.ok(s.lines.some((l) => l.includes('data/backups/') && l.includes('フォルダ名')));
  assert.ok(s.lines.some((l) => ['theme.json', 'types.json', 'site.json', 'plugins/', 'plugins-added/'].every((f) => l.includes(f))));
  // Every file a backup keeps and a restore leaves (Backups::DATA_FILES: the forms' rules too; the review of #223).
  assert.ok(s.lines.some((l) => l.includes('rules.json')));
  // The pictures of the plugins added from the screen are not in the backup's data/: in the shared
  // data/backups/media/, by the names its manifest.json lists (pluginMedia).
  assert.ok(s.lines.some((l) => l.includes('data/backups/media/') && l.includes('manifest.json') && l.includes('pluginMedia')));
  // Written again with what was put back (--rebuild), the plugins' approvals as they are, and whom to ask.
  assert.ok(s.lines.some((l) => l.includes('--rebuild')));
  assert.ok(s.lines.some((l) => l.includes('プラグイン') && l.includes('承認')));
  assert.equal(core.backupFolderWords({ id: '20261212-030000-auto' }), 'フォルダ名 20261212-030000-auto');
  // The restore's question says where the steps are.
  assert.match(restoreQuestion({ local: '2026-12-01T00:00' }, 2026).lines[0], /戻すには/);
});

test('the backups\' hint: taken each day by cron, or on opening this screen while cron has stopped (C17)', () => {
  assert.equal(typeof core.backupsHint, 'function');
  assert.match(core.backupsHint(true), /cron/);
  assert.match(core.backupsHint(true), /止まっているあいだは.*開いたとき/);
  assert.match(core.backupsHint(false), /backups: false/);
  assert.doesNotMatch(core.backupsHint(false), /開いたとき/);
});

test('a backup taken out from the screen (C19): the hint says how, and what it holds', () => {
  assert.doesNotMatch(core.backupsHint(true), /ダウンロードできません/);
  assert.match(core.backupsHint(true), /「ダウンロード」/);
  assert.equal(typeof core.downloadWords, 'function');
  assert.match(core.downloadWords('started'), /他人に渡さず/);
  assert.match(core.downloadWords('started'), /メール/);
  // The zip holds no secret to sign in with any more (the review of #229): said so, not that it does.
  assert.match(core.downloadWords('started'), /ユーザーとフォームの通知先のメールアドレスは入れていません/);
  assert.doesNotMatch(core.downloadWords('started'), /メールアドレスが入っています/);
  assert.match(core.downloadWords('reauth'), /パスワード/);
  assert.match(core.downloadWords('busy'), /少し待って/);
  assert.match(core.downloadWords('not-complete'), /復元できない|完了/);
});

test('local times read as people read them, the weekday from the date itself', () => {
  assert.equal(localLabel('2026-12-03T10:00'), '12月3日（木）10:00');
  assert.equal(localLabel('2026-12-03T09:05', 2026), '12月3日（木）9:05');
  assert.equal(localLabel('2027-01-04T00:00', 2026), '2027年1月4日（月）0:00');
  assert.equal(localLabel('nonsense'), '');
  assert.equal(localLabel(undefined), '');
});

test('the field starts at the next full hour of the site\'s time, across days and years', () => {
  assert.equal(nextHour('2026-12-02T12:34'), '2026-12-02T13:00');
  assert.equal(nextHour('2026-12-31T23:10'), '2027-01-01T00:00');
  assert.equal(nextHour('2026-02-28T23:59'), '2026-03-01T00:00');
  assert.equal(nextHour(''), '');
});

test('a field\'s value is sent without seconds; anything else is no value', () => {
  assert.equal(fieldValue('2026-12-03T10:00'), '2026-12-03T10:00');
  assert.equal(fieldValue('2026-12-03T10:00:30'), '2026-12-03T10:00');
  assert.equal(fieldValue('2026-12-03T10:00:30.500'), '2026-12-03T10:00');
  assert.equal(fieldValue(''), null);
  assert.equal(fieldValue('2026-12-03'), null);
});

test('how long ago, from the server\'s time', () => {
  const now = 1_000_000_000_000;
  assert.equal(ago(now - 20_000, now), 'たった今');
  assert.equal(ago(now - 3 * 60_000, now), '3 分前');
  assert.equal(ago(now - 5 * 3_600_000, now), '5 時間前');
  assert.equal(ago(now - 3 * 86_400_000, now), '3 日前');
});

test('a schedule\'s words: waiting, a newer draft, published since, failed', () => {
  const s = { local: '2026-12-03T10:00', revision: 2 };
  assert.deepEqual(scheduleWords(s), { kind: 'wait', text: '12月3日（木）10:00 に公開します。' });
  assert.equal(scheduleWords({ ...s, newer: true }).kind, 'newer');
  assert.match(scheduleWords({ ...s, newer: true }).text, /予約した版より新しい下書き/);
  assert.equal(scheduleWords({ ...s, newer: true, superseded: true }).kind, 'superseded');
  assert.match(scheduleWords({ ...s, failed: 'path-occupied' }).text, /WebGenEngine 以外で置かれたファイル/);
  assert.match(scheduleWords({ ...s, failed: 'form-closed' }).text, /お問い合わせフォームがありました/);
  assert.equal(scheduleMark(s), '予約 12月3日（木）10:00');
  assert.match(scheduleMark({ ...s, failed: 'incomplete' }), /失敗/);
});

test('refusals of a schedule in words, the past with the site\'s time now', () => {
  assert.match(scheduleRefusal({ reason: 'past', now: '2026-12-02T12:00' }), /現在時刻：12月2日（水）12:00/);
  assert.match(scheduleRefusal({ reason: 'path-occupied', path: 'x.html' }), /x\.html/);
  assert.equal(scheduleRefusal({ reason: 'network' }), null);
  assert.equal(zoneWords('Asia/Tokyo'), '日本時間');
  assert.equal(zoneWords('UTC'), 'UTC');
});

test('cron\'s state: never, stale, ok, with an older PHP and last time\'s problem noted', () => {
  const now = 1_000_000_000_000;
  assert.equal(cronWords({ state: 'never', lastRun: null, now }).kind, 'never');
  const stale = cronWords({ state: 'stale', now, staleMinutes: 15, lastRun: { at: now - 40 * 60_000, phpVersion: '8.3.1', errors: [] }, webPhpVersion: '8.3.9' });
  assert.equal(stale.kind, 'stale');
  assert.match(stale.text, /最後の実行は 40 分前です/);
  assert.deepEqual(stale.notes, []);
  const old = cronWords({ state: 'ok', now, lastRun: { at: now - 60_000, phpVersion: '8.0.30', errors: ['publish: x'] }, webPhpVersion: '8.3.9' });
  assert.equal(old.kind, 'ok');
  assert.match(old.text, /最後の実行は 1 分前）/);
  assert.match(cronWords({ state: 'ok', now, lastRun: { at: now, phpVersion: '8.3.9', errors: [] }, webPhpVersion: '8.3.9' }).text, /最後の実行はたった今）/);
  assert.equal(old.notes.length, 2);
  assert.match(old.notes[0], /8\.0\.30/);
});

test('notes under the command', () => {
  assert.deepEqual(commandNotes({ php: '/usr/bin/php8.3', checked: true, versioned: true, env: false }), []);
  assert.match(commandNotes({ php: '/usr/local/bin/php', checked: true, versioned: false, env: false })[0], /バージョンが含まれていません/);
  assert.match(commandNotes({ php: '/opt/php/bin/php8.3', checked: false, versioned: true, env: false })[0], /推測/);
  assert.match(commandNotes({ php: 'x', checked: true, versioned: true, env: true })[0], /環境変数/);
  assert.deepEqual(commandNotes(undefined), []);
});

test('sizes, refusals of a backup and the restore question', () => {
  assert.equal(sizeLabel(512), '512 B');
  assert.equal(sizeLabel(2048), '2.0 KB');
  assert.equal(sizeLabel(5 * 1024 * 1024), '5.0 MB');
  assert.match(backupRefusal('busy'), /少し待って/);
  assert.equal(backupRefusal('other'), null);
  const q = restoreQuestion({ local: '2026-12-01T00:00' }, 2026);
  assert.equal(q.title, '12月1日（火）0:00 の時点に復元しますか？');
  // What it replaces, and how to come back from it: said once, never that it cannot be undone.
  assert.match(q.impact.affects, /公開中のページ/);
  assert.match(q.impact.undo, /「復元前」のバックアップ/);
  assert.ok(![q.impact.affects, q.impact.undo, ...q.lines].some((l) => l.includes('取り消せません')));
});

// The PHP's limits as measured (installer.md §16.1, 2026-12-13): what the operations screen says.
test('limitsLines says the record, and what it means', () => {
  assert.deepEqual(core.limitsLines(null), ['まだ測っていません。「上限を測り直す」を押すと測ります。']);
  const short = core.limitsLines({ at: Date.UTC(2026, 11, 13, 3, 0), time: { limit: 30, extend: false }, memory: { limit: 64 * 1024 * 1024, raise: false }, short: 30 });
  assert.equal(short[0], '処理時間の上限：30 秒（延ばせません）');
  assert.equal(short[1], 'メモリの上限：64 MB（上げられません）');
  assert.match(short[2], /^測った日時：2026/);
  assert.match(short[3], /30 秒より延ばせない/);
  const free = core.limitsLines({ at: 0, time: { limit: 0, extend: null }, memory: { limit: -1, raise: null }, short: null });
  assert.deepEqual(free.slice(0, 2), ['処理時間の上限：なし', 'メモリの上限：なし']);
  assert.equal(free.length, 2);
  const raised = core.limitsLines({ at: 0, time: { limit: 30, extend: true }, memory: { limit: 128 * 1024 * 1024, raise: true }, short: null });
  assert.deepEqual(raised.slice(0, 2), ['処理時間の上限：30 秒（延ばせます）', 'メモリの上限：128 MB（256 MB まで上げられます）']);
});
