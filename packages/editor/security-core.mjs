// What the security screen says (docs/design/security-status.md §3, §4.3, §5), without the DOM, so
// that node can test it (security-core.test.mjs). The server gives each item's level and facts;
// the words are made here. Times come as the site's local time ("2026-12-09T03:00") or as
// milliseconds with the server's "now", so the words do not depend on the browser's clock.

import { ago, localLabel } from './operations-core.mjs';
import { rewriteWords } from './updates-core.mjs';
import { words, wordsLang } from './words.mjs';

export const LEVEL_WORDS = { alert: words('security.level.alert'), notice: words('security.level.notice'), ok: words('security.level.ok') };
export const PLACE_WORDS = {
  home: words('security.place.home'),
  public: words('security.place.public'),
  data: words('security.place.data'),
  site: words('security.place.site'),
  above: words('security.place.above'),
  'public-path': words('security.place.pub-path'),
  'site-path': words('security.place.site-path'),
};

const list = (names, count) => {
  const sep = words('security.sep');
  const more = count > names.length ? words('security.list.more', { count: count - names.length }) : '';
  return `${names.join(sep)}${more}`;
};
const day = (ymd) => {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(ymd ?? '');
  return m ? words('security.day', { year: Number(m[1]), month: Number(m[2]), day: Number(m[3]) }) : '';
};
const asOf = (ym) => {
  const m = /^(\d{4})-(\d{2})$/.exec(ym ?? '');
  return m ? words('security.as-of', { year: Number(m[1]), month: Number(m[2]) }) : '';
};
// Milliseconds as the browser's local time (the screen is opened where the admin is).
const when = (ms, thisYear) => {
  const d = new Date(ms);
  const p = (n) => String(n).padStart(2, '0');
  return localLabel(`${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`, thisYear);
};
const agoWords = (at, now) => {
  const text = ago(at, now);
  return wordsLang() === 'ja' && /^\d/.test(text) ? ` ${text}` : text;
};

const TITLES = {
  cron: 'security.title.cron', backups: 'security.title.backups', 'second-factor': 'security.title.sf',
  php: 'security.title.php-ver', https: 'security.title.https', 'site-scripts': 'security.title.scripts',
  'same-origin': 'security.title.origin', passphrase: 'security.title.passphrase', files: 'security.title.files',
  updates: 'security.title.updates', database: 'security.title.db', 'unused-settings': 'security.title.unused',
};

/** The lines of a .htaccess told of: 「SetHandler（4 行目）、php_value（7 行目）」. */
export const detailWords = (detail) => (detail ?? []).map((d) => words('security.detail.item', { what: d.what, line: d.line })).join(words('security.sep'));

/**
 * One item in words: { title, text, link?: { href, text } }. `now` is the server's time (ms);
 * `thisYear` leaves the year out of dates in it.
 */
export function itemWords(item, now, thisYear = null) {
  // An item the server could not make (the check stopped): an alert that says so, whatever it is.
  if (item.state === 'error') {
    // The files: when they were last checked (§13.1), if ever.
    const last = item.id === 'files' && item.lastChecked ? words('security.err.files-last', { when: when(item.lastChecked, thisYear) }) : '';
    return {
      title: TITLES[item.id] ? words(TITLES[item.id]) : item.id,
      text: item.id === 'files' ? words('security.err.files', { last }) : words('security.err.item'),
    };
  }
  switch (item.id) {
    case 'database': {
      // MySQL or MariaDB (mysql.md §3.7): no technical words on the editor's screens, the error number as detail.
      const title = words('security.title.db');
      const detail = item.code > 0 ? words('security.db.code', { code: item.code }) : '';
      if (item.state === 'unreachable') return { title, text: words('security.db.unreach', { detail }) };
      if (item.state === 'was-unreachable') {
        const comma = item.code > 0 ? words('security.db.code-comma', { code: item.code }) : '';
        return { title, text: words('security.db.was-unreach', { ago: agoWords(item.last, item.now ?? now), count: item.count, detail: comma }) };
      }
      return { title, text: words('security.db.ok') };
    }
    case 'cron': {
      const title = words('security.title.cron');
      if (item.state === 'stopping') return { title, text: words('security.cron.stopping', { count: item.stopped }), link: { href: 'operations.html', text: words('security.cron.check') } };
      if (item.state === 'never') return { title, text: words('security.cron.never'), link: { href: 'operations.html', text: words('security.cron.reg') } };
      if (item.state === 'stale') return { title, text: words('security.cron.stale', { ago: agoWords(item.lastRun, item.now ?? now) }), link: { href: 'operations.html', text: words('security.cron.check') } };
      return { title, text: words('security.cron.ok', { ago: agoWords(item.lastRun, item.now ?? now) }) };
    }
    case 'backups': {
      const title = words('security.title.backups');
      const link = { href: 'operations.html', text: words('security.bk.open') };
      const latest = item.latest ? words('security.bk.latest', { when: localLabel(item.latest.local, thisYear) }) : '';
      // Given up on opening the editor, the tries cut off day after day (operations.md §3.2).
      const cutOff = Number.isInteger(item.cutOff) && item.cutOff > 0 ? words('security.bk.cutoff', { count: item.cutOff }) : '';
      if (item.state === 'none') return { title, text: words('security.bk.none', { note: cutOff || words('security.bk.none-def') }), link };
      if (item.state === 'old') return { title, text: words('security.bk.old', { latest, note: cutOff || words('security.bk.old-def') }), link };
      if (item.state === 'off') return { title, text: words('security.bk.off', { latest: latest || words('security.bk.off-none') }), link };
      return { title, text: words('security.bk.ok', { latest }) };
    }
    case 'second-factor': {
      const title = words('security.title.sf');
      const who = item.withoutCount > 0 ? list(item.without, item.withoutCount) : '';
      const link = { href: 'account.html', text: words('security.sf.open') };
      if (item.required && item.withoutCount === 0) return { title, text: words('security.sf.req-all') };
      if (item.required) return { title, text: words('security.sf.req-miss', { who }), link };
      return { title, text: words('security.sf.opt', { detail: item.withoutCount > 0 ? words('security.sf.opt-miss', { who }) : words('security.sf.opt-all') }), link };
    }
    case 'php': {
      const title = words('security.title.php-ver');
      const note = asOf(item.asOf);
      if (item.state === 'ended') return { title, text: words('security.php.ended', { ver: item.version, until: item.securityUntil ? words('security.php.ended-at', { day: day(item.securityUntil) }) : '', asOf: note }) };
      if (item.state === 'ending') return { title, text: words('security.php.ending', { ver: item.version, day: day(item.securityUntil), asOf: note }) };
      if (item.state === 'newer') return { title, text: words('security.php.newer', { ver: item.version, asOf: note }) };
      return { title, text: words('security.php.ok', { ver: item.version, day: day(item.securityUntil), asOf: note }) };
    }
    case 'https': {
      const title = words('security.title.https');
      if (item.site === 'http') return { title, text: words('security.https.http') };
      if (item.editor === 'local' || item.site === 'local') return { title, text: words('security.https.local') };
      if (item.site === 'none') return { title, text: words('security.https.none') };
      return { title, text: words('security.https.ok') };
    }
    case 'site-scripts': {
      const title = words('security.title.scripts');
      const sep = words('security.sep');
      // The block was there once and is gone (§4.8): taken away, not kept out for the site's own scripts.
      if (item.state === 'removed') {
        const scripts = item.scripts?.length > 0 ? words('security.scr.found', { list: item.scripts.join(sep), many: item.many ? words('security.scr.many') : '' }) : '';
        return { title, text: words('security.scr.removed', { scripts }) };
      }
      if (item.state === 'off') return { title, text: words('security.scr.off') };
      if (item.state === 'missing') return { title, text: words('security.scr.missing') };
      if (item.state === 'changed') return { title, text: words('security.scr.changed') };
      if (item.state === 'outside') return { title, text: words('security.scr.outside', { detail: detailWords(item.detail) }) };
      if (item.state === 'skipped') {
        const scripts = item.scripts?.length > 0 ? words('security.scr.skp-list', { list: item.scripts.join(sep), many: item.many ? words('security.scr.many') : '' }) : words('security.scr.skp-many');
        return { title, text: words('security.scr.skipped', { scripts }) };
      }
      if (item.state === 'no-folder') return { title, text: words('security.scr.no-dir') };
      return { title, text: words('security.scr.ok') };
    }
    case 'same-origin': {
      const title = words('security.title.origin');
      // Passkeys let in anyway by the operator where the site is not apart (passkey.md §2.4).
      const pk = item.passkeys ? words('security.orig.pk') : '';
      const apart = words('security.orig.apart');
      if (item.state === 'allowed') return { title, text: words('security.orig.allow', { pk, apart }) };
      if (item.state === 'same') return { title, text: item.passkeys ? words('security.orig.same-pk', { pk, apart }) : words('security.orig.same') };
      if (item.state === 'no-site') return { title, text: item.passkeys ? words('security.orig.no-pk', { pk }) : words('security.orig.none') };
      return { title, text: words('security.orig.ok') };
    }
    case 'passphrase':
      return { title: words('security.title.passphrase'), text: words('security.passphrase') };
    case 'files': {
      const title = words('security.title.files');
      if (item.state !== 'checked') return { title, text: words('security.files.off') };
      const at = item.checkedAt ? words('security.files.at', { when: when(item.checkedAt, thisYear) }) : '';
      // The kit's time is UTC ("2026-12-09T15:00:00Z"): its day as here.
      const madeAt = item.made ? new Date(item.made) : null;
      const date = madeAt && !Number.isNaN(madeAt.getTime()) ? words('security.day', { year: madeAt.getFullYear(), month: madeAt.getMonth() + 1, day: madeAt.getDate() }) : '';
      const made = date ? words('security.files.made', { date }) : '';
      // A result that could not be written, or was too large to be (§13.1): cron and the e-mail go on with the last one kept.
      const after = words('security.files.after');
      const unkept = item.unkept === 'large' ? words('security.files.large', { after }) : item.unkept ? words('security.files.unkept', { after }) : '';
      // Cron's check stopped by its time limit (Security::CHECK_LIMIT_MS) since its last one that ended (§13.2).
      const late = item.cronUnfinished ? words('security.files.late', { when: when(item.cronUnfinished, thisYear) }) : '';
      if (item.total === 0) return { title, text: words('security.files.ok', { count: item.known, at, made, unkept, late }) };
      return { title, text: words('security.files.bad', { count: item.total, at, unkept, late }) };
    }
    case 'site-php':
      return siteScriptWords(item);
    case 'browser':
      return browserWords(item);
    case 'updates': {
      // The published pages not all written again yet by the version running (site.md §3.3), after.
      const itemText = updatesWords(item, now);
      return { ...itemText, text: [itemText.text, rewriteWords(item.rewrite)].filter((t) => t !== '').join(words('common.sentence.separator')) };
    }
    case 'unused-settings': {
      // The keys this version does not use, by file (updates.md §11): names from the files, cut by the server.
      const FILE_WORDS = { 'theme.json': words('security.unused.theme'), 'site.json': words('security.unused.site') };
      const files = (Array.isArray(item.files) ? item.files : []).filter((f) => Object.hasOwn(FILE_WORDS, f?.file) && Array.isArray(f.names));
      const sep = words('security.sep');
      const listed = files.map((f) => {
        const more = Number.isInteger(f.count) && f.count > f.names.length ? words('security.unused.more', { count: f.count - f.names.length }) : '';
        return words('security.unused.entry', { file: FILE_WORDS[f.file], names: f.names.map(String).join(sep), more });
      }).join(words('security.unused.sep'));
      return { title: words('security.title.unused'), text: words('security.unused.text', { list: listed }) };
    }
    default:
      return { title: item.id, text: '' };
  }
}

/** The updates' item (docs/design/updates.md §8): the version running, the newest known, why they stopped. */
function updatesWords(item, now) {
  const title = words('security.title.updates');
  const link = { href: 'operations.html#updates', text: words('security.upd.link') };
  const at = item.okAt ? words('security.upd.at', { ago: agoWords(item.okAt, item.now ?? now) }) : '';
  switch (item.state) {
    case 'not-ready':
      return { title, text: words('security.upd.unready', { ver: item.version }) };
    case 'off':
      return { title, text: words('security.upd.off', { ver: item.version }), link };
    case 'rolled-back':
      return { title, text: words('security.upd.back', { ver: item.version }), link };
    case 'available':
      return { title, text: words('security.upd.avail', { latest: item.latest, ver: item.version, at, note: words(item.level === 'alert' ? 'security.upd.av-sec' : 'security.upd.av-nor') }), link };
    case 'failed':
      if (item.reason === 'reverted') return { title, text: words('security.upd.rev', { latest: item.latest, ver: item.version }), link };
      return { title, text: words('security.upd.fail', { latest: item.latest, ver: item.version }), link };
    case 'stale':
      return { title, text: words('security.upd.stale', { at }), link };
    case 'applying':
      return { title, text: words('security.upd.apply', { latest: item.latest, ver: item.version }) };
    case 'trial':
      return { title, text: words('security.upd.trial', { ver: item.version }) };
    case 'stuck':
      return { title, text: words('security.upd.stuck', { ver: item.version }), link };
    case 'retrying':
      return { title, text: words('security.upd.retry', { latest: item.latest, ver: item.version }), link };
    default:
      return { title, text: words('security.upd.ok', { ver: item.version, at }) };
  }
}

/**
 * The browser's own check (§3): WebGenEngine's files in the public folder fetched from here.
 * `item`: { probes: number tried, open: list of those read }.
 */
export function browserWords(item) {
  const title = words('security.br.title');
  if (item.open.length > 0) return { title, text: words('security.br.open', { open: item.open.join(words('security.sep')) }) };
  return { title, text: words('security.br.ok', { count: item.probes }) };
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
  const title = words('security.sp.title');
  switch (item.result) {
    case 'runs':
      return { title, text: words('security.sp.runs') };
    case 'refused':
      return { title, text: words('security.sp.refused') };
    case 'failed':
      return { title, text: words('security.sp.failed') };
    default:
      return { title, text: words('security.sp.unk') };
  }
}

/** One finding of the files: { what, todo } (what it is, and what to do). */
export function findingWords(f) {
  const reupload = words('security.f.reup');
  switch (f.kind) {
    case 'changed':
      // A version's before.json not as the update wrote it (updates.md §7): going back from that version is refused.
      if (f.what === 'before') return { what: words('security.f.bef-w'), todo: words('security.f.bef-t') };
      // A trial.json in the version running that no switch wrote (updates.md §7): the version is taken for one being checked.
      if (f.what === 'trial') return { what: words('security.f.tri-w'), todo: words('security.f.tri-t') };
      return { what: words('security.f.chg-w'), todo: f.scope === 'public' && f.path === 'index.php' ? words('security.f.chg-idx') : reupload };
    case 'missing':
      return { what: words('security.f.mis-w'), todo: reupload };
    case 'unknown':
      return {
        what: words({
          script: 'security.f.unk-scr',
          config: 'security.f.unk-cfg',
          served: 'security.f.unk-srv',
          quarantine: 'security.f.unk-q',
        }[f.what] ?? 'security.f.unk-def'),
        todo: words('security.f.unk-t'),
      };
    case 'link':
      return { what: words('security.f.lnk-w'), todo: words('security.f.lnk-t') };
    case 'special':
      return { what: words('security.f.spc-w'), todo: words('security.f.lnk-t') };
    case 'unreadable':
      return { what: words('security.f.unr-w'), todo: words('security.f.unr-t') };
    case 'outside':
      return { what: words('security.f.out-w', { detail: detailWords(f.detail) }), todo: words('security.f.out-t') };
    case 'outside-changed':
      return {
        what: words(f.lines?.otherFolder ? 'security.f.oc-oth-w' : 'security.f.oc-w'),
        todo: words(f.lines?.otherFolder ? 'security.f.oc-oth-t' : 'security.lines.todo'),
      };
    case 'configs-changed':
      return { what: words('security.f.cfg-w'), todo: words('security.f.cfg-t') };
    case 'above-changed':
      return { what: words('security.f.abv-w'), todo: words('security.f.abv-t') };
    case 'above-unseen':
      return { what: words('security.f.abvu-w'), todo: words('security.f.abvu-t') };
    case 'outside-unchecked':
      return { what: words('security.f.ouc-w'), todo: words('security.f.ouc-t') };
    case 'site-missing':
      return { what: words('security.f.sm-w'), todo: words('security.f.sm-t') };
    case 'unchecked':
      return { what: words('security.f.uch-w'), todo: words('security.f.uch-t') };
    case 'settings':
      return { what: words('security.f.set-w'), todo: words('security.f.set-t') };
    case 'list-missing':
      return { what: words('security.f.lm-w'), todo: words('security.f.lm-t') };
    case 'list-broken':
      // An update's list that is not the one its signed manifest names (updates.md §7).
      if (f.what === 'signature') return { what: words('security.f.lbs-w'), todo: words('security.f.lbs-t') };
      return { what: words('security.f.lb-w'), todo: words('security.f.lm-t') };
    case 'incomplete':
      // Stopped by its time limit (cron's, §13.2): what it found before is told of above.
      if (f.what === 'time') return { what: words('security.f.inc-time'), todo: words('security.f.inc-t') };
      // A version folder past those whose lists are read (Integrity::VERSIONS_READ; the second review of #301, low 4).
      if (f.what === 'version') return { what: words('security.f.inc-ver'), todo: words('security.f.inc-vert') };
      return { what: words('security.f.inc-w'), todo: words('security.f.inc-f') };
    default:
      return { what: f.kind, todo: '' };
  }
}

/** Where a finding or a file moved aside is: 「WebGenEngine のフォルダ / packages/server/x.php」. */
export function placeWords(f) {
  const scope = PLACE_WORDS[f.scope] ?? f.scope;
  return f.path ? words('security.place.with-path', { scope, path: f.path }) : scope;
}

/** The line at the top: how many need something done, how many to look at. */
export function summaryWords(levels) {
  if (levels.alert > 0) {
    const more = levels.notice > 0 ? words('security.sum.al-more', { count: levels.notice }) : '';
    const noticePart = more ? (wordsLang() === 'en' ? ` ${more}` : more) : '';
    return words('security.sum.al-no', { count: levels.alert, noticePart });
  }
  if (levels.notice > 0) return words('security.sum.notice', { count: levels.notice });
  return words('security.sum.ok');
}

/**
 * The mark on the other screens' toolbars, or null when it is not shown there. `summary` null: the
 * server could not say (an error, no answer): shown everywhere, as something to look at. `checking`
 * (the files' check under way, none kept yet): said where the mark always shows (the navigation).
 */
export function markWords(summary, hub) {
  // The navigation's words (admin-english.md, stage 0): the rest of this file's are moved in stage 3.
  if (summary === null) return words('nav.security.unknown');
  if (summary.alerts > 0) return words('nav.security.alerts', { count: summary.alerts });
  // WebGenEngine's own files not checked yet for the list there now (security-status.md §4.5.1): never
  // shown as if nothing were to do; where the mark shows only for something to do, nothing.
  if (summary.checking === true) return hub ? words('nav.security.checking') : null;
  return hub ? words('nav.item.security') : null;
}

/** What the windows ask before moving a file aside and putting it back. */
export function quarantineQuestion(f) {
  return {
    title: words('security.q.title'),
    lines: [
      placeWords(f),
      words('security.q.l1'),
      words('security.q.l2'),
      words('security.q.l3'),
    ],
  };
}

/** Whether a file's name is one that changes how PHP or the web server works there. */
const settingName = (path) => /(?:^|\/)(?:\.htaccess|\.user\.ini|php\.ini)$/i.test(path ?? '');

export function restoreQuestion(q) {
  return {
    title: words('security.r.title'),
    lines: [
      placeWords(q),
      words('security.r.l1'),
      ...(settingName(q.path) ? [words('security.r.cfg')] : []),
      words('security.r.l2'),
    ],
  };
}

/**
 * Why moving aside (restoring false) or back was refused, in words, with what to do next; q (the
 * finding, or the file moved aside) names the file and its folder. Null when the server's own words
 * should be used.
 */
export function moveRefusal(reason, q = null, restoring = false) {
  const at = q ? words('security.m.at', { place: placeWords(q) }) : '';
  const cut = q?.path ? q.path.lastIndexOf('/') : -1;
  const folderPath = cut > 0 ? words('security.place.with-path', { scope: PLACE_WORDS[q.scope] ?? q.scope, path: q.path.slice(0, cut) }) : null;
  const folder = folderPath ? words('security.m.at', { place: folderPath }) : '';
  const KEYS = {
    'no-finding': 'security.m.no-find',
    'no-quarantine': 'security.m.no-quar',
    link: 'security.m.link',
    changed: 'security.m.changed',
    'move-failed': 'security.m.move',
    busy: 'security.m.busy',
    unreadable: 'security.m.unr',
    'no-list': 'security.m.no-list',
    reauth: 'security.m.reauth',
  };
  if (reason === 'occupied') return words('security.m.occ', { at });
  if (reason === 'no-folder') {
    return restoring
      ? words('security.m.nf-rest', { folder, todo: words(folderPath ? 'security.m.nf-mk' : 'security.m.nf-chk') })
      : words('security.m.nf-quar');
  }
  return KEYS[reason] ? words(KEYS[reason]) : null;
}

/**
 * Whether a refusal means the list shown is out of date, so it is read again: a file in the way of
 * one put back is listed then, to be moved aside first.
 */
export const refusalReloads = (reason, restoring = false) => ['no-finding', 'no-quarantine', 'occupied'].includes(reason) || (reason === 'no-folder' && !restoring);

/** What they are compared with: the first check, or who took them as checked and when. */
const againstWords = (accepted, thisYear) => {
  if (accepted?.at == null) return words('security.ag.none');
  return accepted.by
    ? words('security.ag.by', { when: when(accepted.at, thisYear), by: accepted.by })
    : words('security.ag.first', { when: when(accepted.at, thisYear) });
};

/**
 * When the change cannot be taken as checked here (not all of it is shown): what to do, with the
 * command for the server administrator. `scope`: public, site or site-configs.
 */
export const notShownWords = (scope) => words('security.not-shown', { scope });

/** Where a line added or taken away is: 「12 行目（WebGenEngine の設定の後ろ）」「WebGenEngine の設定の前の 3 行目にあった行」. */
export function lineAtWords(c, added) {
  const side = words(c.side === 'before' ? 'security.lat.before' : 'security.lat.after');
  return words(added ? 'security.lat.add' : 'security.lat.rem', { line: c.line, side });
}

/**
 * The lines outside the block that changed (§4.8), for the list under the finding: what they are
 * compared with, the headings of the lines added and taken away, how many are not shown, and what
 * to do when not all is shown. `lines`: the server's { added: [{ side, line, text }], addedCount,
 * removed, removedCount, acceptable, otherFolder?, accepted: { at, by } }, or, for too many lines to
 * compare one by one, { many, lineCount, acceptedLineCount, acceptable: false, accepted }.
 */
export function linesWords(lines, scope, thisYear = null) {
  const more = (count, shown) => (count > shown ? words('security.ln.more', { count: count - shown }) : '');
  return {
    against: againstWords(lines.accepted, thisYear),
    many: lines.many ? words('security.ln.many', { now: lines.lineCount, acc: lines.acceptedLineCount }) : null,
    folder: lines.otherFolder ? (lines.addedCount === 0 && lines.removedCount === 0 ? words('security.ln.same') : null) : null,
    added: lines.addedCount > 0 ? words('security.ln.added', { count: lines.addedCount }) : null,
    addedMore: more(lines.addedCount ?? 0, lines.added?.length ?? 0),
    removed: lines.removedCount > 0 ? words('security.ln.removed', { count: lines.removedCount }) : null,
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
  const STATE_KEYS = { link: 'security.cfg.link', special: 'security.cfg.special', unreadable: 'security.cfg.unr', 'other-owner': 'security.cfg.other' };
  return {
    against: againstWords(configs.accepted, thisYear),
    added: configs.addedCount > 0 ? words('security.cfg.added', { count: configs.addedCount }) : null,
    changed: configs.changedCount > 0 ? words('security.cfg.changed', { count: configs.changedCount }) : null,
    removed: configs.removedCount > 0 ? words('security.cfg.removed', { count: configs.removedCount }) : null,
    state: (s) => (STATE_KEYS[s] ? words(STATE_KEYS[s]) : ''),
    notShown: configs.acceptable !== false ? null
      : [...(configs.added ?? []), ...(configs.changed ?? [])].some((f) => f.state === 'other-owner')
        ? words('security.cfg.o-not', { scope })
        : notShownWords(scope),
  };
}

/** What the window asks before a change is taken as checked (§4.8): all of it is on the screen. */
export function acceptQuestion(f) {
  return {
    title: words('security.aq.title'),
    lines: [
      f.path ? placeWords(f) : words('security.acc.cfg-place', { scope: PLACE_WORDS[f.scope] ?? f.scope }),
      words('security.aq.l1'),
      words('security.aq.l2'),
      words('security.aq.l3'),
    ],
  };
}

/** Why taking a change as checked was refused, in words; null when the server's own words should be used. */
export function acceptRefusal(reason, scope = 'site') {
  if (reason === 'not-shown') return words('security.ar.ns', { note: notShownWords(scope) });
  const KEYS = {
    stale: 'security.ar.stale',
    'no-folder': 'security.ar.no-dir',
    unreadable: 'security.ar.unr',
    'save-failed': 'security.ar.save',
    'no-list': 'security.ar.no-list',
    reauth: 'security.m.reauth',
  };
  return KEYS[reason] ? words(KEYS[reason]) : null;
}
/** Whether a refusal of taking the lines as checked means they are out of date (read again). */
export const acceptReloads = (reason) => reason === 'stale';

/** When a finding was first found, and a file moved aside: 「12月9日（水）18:02 に検出」. */
export const sinceWords = (ms, thisYear = null) => words('security.since', { when: when(ms, thisYear) });
export const movedWords = (q, thisYear = null) => words('security.moved', { when: when(q.at, thisYear), by: q.by });
