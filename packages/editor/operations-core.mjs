// What the screens say of publishing at a set time, cron and the backups (docs/design/operations.md),
// without the DOM, so that node can test it (operations-core.test.mjs). Times come from the server
// as the site's local time ("2026-12-03T10:00") or as milliseconds with the server's "now", so the
// words do not depend on the browser's clock or zone.

import { words, wordsLang, wordsLocale } from './words.mjs';

const WEEKDAYS = ['operations.day.0', 'operations.day.1', 'operations.day.2', 'operations.day.3', 'operations.day.4', 'operations.day.5', 'operations.day.6'];
const MONTHS = [
  'operations.month.1', 'operations.month.2', 'operations.month.3', 'operations.month.4', 'operations.month.5', 'operations.month.6',
  'operations.month.7', 'operations.month.8', 'operations.month.9', 'operations.month.10', 'operations.month.11', 'operations.month.12',
];
const LOCAL = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/;

export const KIND_WORDS = {
  auto: words('operations.kind.auto'),
  manual: words('operations.kind.manual'),
  restore: words('operations.kind.restore'),
  update: words('operations.kind.update'),
};

/** The word $keys has for $id (its own only: a name such as "constructor" has none), or null. */
export const wordOf = (keys, id) => (Object.hasOwn(keys, id) ? words(keys[id]) : null);

/** The zone in words: 日本時間 for Asia/Tokyo, else its name. */
export const zoneWords = (zone) => (zone === 'Asia/Tokyo' ? words('operations.zone.tokyo') : zone);

/** A month's name (1 to 12): 12月, Dec. */
export const monthWords = (month) => (MONTHS[month - 1] ? words(MONTHS[month - 1]) : String(month));

/** A local time as people read it: 12月3日（木）10:00 (Thu, Dec 3, 10:00), with the year when asked or when not `thisYear`. */
export function localLabel(local, thisYear = null) {
  const m = LOCAL.exec(local ?? '');
  if (!m) return '';
  const [, y, mo, d, h, mi] = m.map(Number);
  const parts = { month: monthWords(mo), day: d, weekday: words(WEEKDAYS[new Date(Date.UTC(y, mo - 1, d)).getUTCDay()]), hour: h, minute: String(mi).padStart(2, '0') };
  return thisYear !== null && thisYear !== y ? words('operations.date.local-year', { ...parts, year: y }) : words('operations.date.local', parts);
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
  if (minutes < 1) return words('operations.ago.now');
  if (minutes < 60) return words('operations.ago.min', { count: minutes });
  const hours = Math.floor(minutes / 60);
  if (hours < 48) return words('operations.ago.hour', { count: hours });
  return words('operations.ago.day', { count: Math.floor(hours / 24) });
}

/** Why a schedule was refused, in words; null when the server's own words should be used. */
export function scheduleRefusal(res) {
  if (res?.reason === 'past') return words('operations.ref.past', { now: localLabel(res.now ?? '') });
  if (res?.reason === 'path-occupied') return words('operations.ref.occ', { path: res.path ?? '' });
  return wordOf({
    'too-far': 'operations.ref.too-far',
    'invalid-time': 'operations.ref.invalid',
    stale: 'operations.ref.stale',
    incomplete: 'operations.ref.inc',
    'not-scheduled': 'operations.ref.none',
  }, res?.reason);
}

/** Why a scheduled publish could not happen at its time, in words. */
export const failedWords = (reason) => wordOf({
  'path-occupied': 'operations.fail.occ',
  incomplete: 'operations.fail.inc',
  'not-found': 'operations.fail.not-found',
  // Behind a front, a page with a contact form is not published (forms.md §9).
  'form-closed': 'operations.fail.form',
}, reason) ?? words('operations.fail.other', { reason });

/**
 * One schedule as the editor's line and the list say it. `kind`: wait, newer (the draft moved on
 * since), superseded (published by hand since: nothing happens at its time) or failed.
 */
export function scheduleWords(s, thisYear = null) {
  const when = localLabel(s.local, thisYear);
  if (s.failed) return { kind: 'failed', text: words('operations.sched.failed', { when, why: failedWords(s.failed) }) };
  if (s.superseded) return { kind: 'superseded', text: words('operations.sched.sup', { when }) };
  if (s.newer) return { kind: 'newer', text: words('operations.sched.newer', { when }) };
  return { kind: 'wait', text: words('operations.sched.wait', { when }) };
}

/** The short mark in the list. */
export function scheduleMark(s, thisYear = null) {
  const when = localLabel(s.local, thisYear);
  if (s.failed) return words('operations.mark.failed', { when });
  if (s.superseded) return words('operations.mark.sup', { when });
  return words('operations.mark.wait', { when });
}

/**
 * Cron's state for the admins' screens, from GET /api/cron: `kind` ok, stale or never, the line,
 * and notes (an older PHP than the web's, what went wrong last time).
 */
export function cronWords(status) {
  const last = status?.lastRun ?? null;
  const notes = [];
  if (last && status.webPhpVersion && last.phpVersion && majorMinor(last.phpVersion) !== majorMinor(status.webPhpVersion)) {
    notes.push(words('operations.cron.php-diff', { cronVer: last.phpVersion, webVer: status.webPhpVersion }));
  }
  if (last && Array.isArray(last.errors) && last.errors.length > 0) {
    notes.push(words('operations.cron.last-err', { errors: last.errors.join(words('operations.cron.err-sep')) }));
  }
  if (!last || status.state === 'never') {
    return { kind: 'never', text: words('operations.cron.never'), notes };
  }
  // A space before a number only, as elsewhere (「15 分」, 「たったいま」); English has its own.
  const ago_ = ago(last.at, status.now);
  const when = wordsLang() === 'ja' && /^\d/.test(ago_) ? ` ${ago_}` : ago_;
  if (status.state === 'stale') {
    return { kind: 'stale', text: words('operations.cron.stale', { when, minutes: status.staleMinutes ?? 15 }), notes };
  }
  return { kind: 'ok', text: words('operations.cron.ok', { when }), notes };
}

/** The notes under the command: whether the PHP was found, has its version in its name, needs the environment. */
export function commandNotes(command) {
  const notes = [];
  if (!command) return notes;
  if (!command.checked) notes.push(words('operations.cmd.guessed', { php: command.php }));
  else if (!command.versioned) notes.push(words('operations.cmd.unver', { php: command.php }));
  if (command.env) notes.push(words('operations.cmd.env'));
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
export const backupRefusal = (reason) => wordOf({
  busy: 'operations.bref.busy',
  'not-complete': 'operations.bref.no-cmp',
  'backup-failed': 'operations.bref.bk-fail',
  'restore-failed': 'operations.bref.rst-fail',
}, reason);

/** What the restore dialog says before anything is done. */
export function restoreQuestion(backup, thisYear = null) {
  return {
    title: words('operations.rq.heading', { when: localLabel(backup.local, thisYear) }),
    impact: { affects: words('operations.rq.affects'), undo: words('operations.rq.undo') },
    lines: [
      words('operations.rq.l3'),
      words('operations.rq.l4'),
    ],
  };
}

/** A backup's folder under data/backups/, as the list shows it (for putting its files back by hand). */
export function backupFolderWords(backup) {
  return words('operations.folder', { id: backup.id });
}

/**
 * How to put back by hand what a restore leaves as it is (operations.md §3.2, §5): the operator's
 * files a backup holds under data/ in its folder (they are the operator's to decide, so the screen's
 * restore never writes them).
 */
export function operatorFilesSteps() {
  return {
    summary: words('operations.ops.summary'),
    lines: [
      words('operations.ops.l1'),
      words('operations.ops.l2'),
      words('operations.ops.l3'),
      words('operations.ops.l4'),
      words('operations.ops.l5'),
      words('operations.ops.l6'),
      words('operations.ops.l7'),
    ],
  };
}

/** The line under the backups: when they are taken (by cron each day; while cron has stopped, on opening the editor). */
export function backupsHint(daily) {
  return [words(daily ? 'operations.hint.daily' : 'operations.hint.off'), words('operations.hint.kept')].join(words('common.sentence.separator'));
}

/** What the backups' screen says as a backup is taken out (operations.md §3.3), or for why it was not. */
export function downloadWords(reason) {
  return wordOf({
    started: 'operations.dl.started',
    reauth: 'operations.dl.reauth',
    busy: 'operations.dl.busy',
    'not-complete': 'operations.dl.no-cmp',
  }, reason);
}

const majorMinor = (v) => String(v).split('.').slice(0, 2).join('.');

/**
 * The PHP's limits as the server measured them (GET /api/limits' record; installer.md §16.1): one
 * line each, the time they were measured, and what a short limit that cannot be extended means.
 */
export function limitsLines(record) {
  if (!record) return [words('operations.lim.empty')];
  const { time, memory } = record;
  const timeLimit = time.limit === 0 ? words('operations.lim.none') : words('operations.lim.sec', { count: time.limit });
  const timeExtend = time.limit === 0 || time.extend === null ? '' : words(time.extend ? 'operations.lim.ext-yes' : 'operations.lim.ext-no');
  const memLimit = memory.limit === null ? words('operations.lim.unk') : memory.limit === -1 ? words('operations.lim.none') : `${Math.round(memory.limit / (1024 * 1024))} MB`;
  const memRaise = memory.raise === null ? '' : words(memory.raise ? 'operations.lim.raise-yes' : 'operations.lim.raise-no');
  const lines = [
    words('operations.lim.time', { limit: timeLimit, extend: timeExtend }),
    words('operations.lim.mem', { limit: memLimit, raise: memRaise }),
  ];
  if (record.at > 0) lines.push(words('operations.lim.at', { at: new Date(record.at).toLocaleString(wordsLocale()) }));
  if (typeof record.short === 'number') lines.push(words('operations.lim.short', { count: record.short }));
  return lines;
}
