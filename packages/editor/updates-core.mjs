// What the screens say of WebGenEngine's own updates (docs/design/updates.md §9), without the DOM, so
// that node can test it (updates-core.test.mjs). The server gives facts (versions, times in ms with its
// own "now", reasons as codes); the words are made here.

import { ago, wordOf } from './operations-core.mjs';
import { words } from './words.mjs';

/** Whole sentences one after another, those with nothing to say left out (a space between them in English). */
const sentences = (...all) => all.filter((s) => s !== '').join(words('common.sentence.separator'));
/** A reason said inside brackets: without its own full stop. */
const inside = (text) => text.replace(/[。.]$/, '');

const WHO = {
  '#command-line': 'updates.who.cli',
  '#operator': 'updates.who.op',
  cron: 'updates.who.cron',
  screen: 'updates.who.screen',
  'command-line': 'updates.who.cli',
};
const REASONS = {
  'not-ready': 'updates.why.not-ready',
  off: 'updates.why.off',
  network: 'updates.why.network',
  http: 'updates.why.http',
  'no-http': 'updates.why.no-http',
  signature: 'updates.why.signature',
  'manifest-broken': 'updates.why.manifest',
  older: 'updates.why.older',
  'package-hash': 'updates.why.hash',
  transfer: 'updates.why.transfer',
  resources: 'updates.why.resources',
  'previous-changed': 'updates.why.prev-chg',
  'package-broken': 'updates.why.broken',
  php: 'updates.why.php-newer',
  htaccess: 'updates.why.htaccess',
  index: 'updates.why.index',
  template: 'updates.why.template',
  write: 'updates.why.write',
  disk: 'updates.why.disk',
  backup: 'updates.why.backup',
  'backup-changed': 'updates.why.bk-chg',
  busy: 'updates.why.busy',
  'self-check': 'updates.why.self-chk',
  error: 'updates.why.error',
  reverted: 'updates.why.reverted',
  trial: 'updates.why.trial',
  'up-to-date': 'updates.why.uptodate',
  changed: 'updates.why.changed',
  'no-previous': 'updates.why.no-prev',
  'no-trial': 'updates.why.no-trial',
};
const POLICIES = { patch: 'updates.pol.patch', all: 'updates.pol.all', manual: 'updates.pol.manual', off: 'updates.pol.off' };

/** Who did it, in words: the admins' names as they are, the command line and the operator named. */
const whoWords = (by) => wordOf(WHO, by) ?? by ?? '';

/** Why an update could not be looked for or made, in words (the reason code after the words, for a code not known). */
export function reasonWords(reason, more = {}) {
  if (reason === 'php' && more.minPhp) return words('updates.why.php-min', { min: more.minPhp });
  return wordOf(REASONS, reason) ?? words('updates.why.other', { reason });
}

/** The autoUpdate setting, in words. */
export const policyWords = (policy) => wordOf(POLICIES, policy) ?? '';

/**
 * Where the updates stand, in words, from GET /api/updates: { text, kind } (kind: ok, error, or ''),
 * and which buttons to show. The published pages not all written again yet by the version running
 * (rewrite, site.md §3.3) are said after: an error when that stopped at a file it could not write.
 */
export function statusWords(s) {
  const state = stateWords(s);
  const more = rewriteWords(s.rewrite);
  return more === '' ? state : { ...state, text: sentences(state.text, more), kind: s.rewrite.stalled ? 'error' : state.kind };
}

/**
 * The published pages not all written again yet by the version running (site.md §3.3), in words:
 * `rewrite` is { left: units left, or null when not counted yet; stalled: stopped at a file it could
 * not write }, or null ('': nothing to say). The security status's item says it too.
 */
export function rewriteWords(rewrite) {
  if (!rewrite) return '';
  const left = Number.isInteger(rewrite.left) ? words('updates.rw.left', { count: rewrite.left }) : '';
  return words(rewrite.stalled ? 'updates.rw.stalled' : 'updates.rw.pending', { left });
}

function stateWords(s) {
  const since = s.okAt ? ago(s.okAt, s.now) : '';
  // Two in Japanese: 「5 分前に確認」, 「たった今確認」.
  const checked = since === '' ? '' : words(/^\d/.test(since) ? 'updates.checked.ago' : 'updates.checked.now', { ago: since });
  const latest = s.latest?.version;
  const security = s.latest?.security ? words('updates.security') : '';
  const buttons = { check: s.ready && s.policy !== 'off', apply: false, rollback: !!s.previous, keep: false };
  const now = words('updates.st.now', { ver: s.version });
  switch (s.state) {
    case 'stuck': {
      const last = s.history?.find((h) => h.event === 'stuck');
      // A newer version is still switched to (a fix may end this): by cron when the policy takes it, else by an admin.
      const byItself = s.newer && s.auto && !s.failed?.[latest];
      const newer = !s.newer ? '' : words(byItself ? 'updates.st.applying' : 'updates.st.newer', { latest });
      return { text: sentences(now, words('updates.st.stuck'), last ? reasonWords(last.reason) : '', words('updates.st.stuck-todo'), newer), kind: 'error', buttons: { ...buttons, keep: true, apply: !!s.newer && !byItself && s.policy !== 'off' } };
    }
    case 'retrying':
      return { text: sentences(now, words('updates.st.retrying', { latest, count: s.tried?.count ?? '', why: inside(reasonWords(s.tried?.reason ?? '')) })), kind: 'error', buttons: { ...buttons, apply: true } };
    case 'not-ready':
      return { text: sentences(now, reasonWords('not-ready'), words('updates.st.by-hand')), kind: '', buttons };
    case 'off':
      return { text: sentences(now, reasonWords('off')), kind: '', buttons };
    case 'trial':
      return { text: sentences(now, words('updates.st.trial')), kind: '', buttons };
    case 'rolled-back': {
      const last = s.history?.find((h) => h.event === 'rolled-back');
      return { text: sentences(now, last ? eventWords(last) : words('updates.st.rolled')), kind: 'error', buttons };
    }
    case 'applying':
      return { text: sentences(now, words('updates.st.applying', { latest }), security), kind: '', buttons };
    case 'available':
      return { text: sentences(now, words('updates.st.avail', { latest, checked }), security), kind: s.latest?.security ? 'error' : '', buttons: { ...buttons, apply: true } };
    case 'failed': {
      const why = s.failed?.[latest]?.reason ?? '';
      // An admin's own going back is no failure: said as what it is.
      if (why === 'reverted') return { text: sentences(now, words('updates.st.fail-rev', { latest })), kind: '', buttons: { ...buttons, apply: true } };
      return { text: sentences(now, words('updates.st.fail', { latest, why: inside(reasonWords(why)) })), kind: 'error', buttons: { ...buttons, apply: true } };
    }
    case 'stale':
      return { text: sentences(now, words('updates.st.stale'), s.error ? reasonWords(s.error.reason) : ''), kind: 'error', buttons };
    default:
      return { text: sentences(now, words('updates.st.current', { checked })), kind: 'ok', buttons };
  }
}

/** One event of the history, in words. */
export function eventWords(h) {
  const by = h.by && !['cron', 'test'].includes(h.by) ? words('updates.ev.by', { who: whoWords(h.by) }) : '';
  const ver = h.version;
  switch (h.event) {
    case 'found':
      return words('updates.found', { ver });
    case 'requested':
      return words('updates.ev.requested', { ver, by });
    case 'applied':
      return sentences(words('updates.ev.applied', { from: h.from, ver }), h.selfCheck === 'skipped' ? words('updates.ev.skip') : '');
    case 'kept':
      return by ? words('updates.ev.kept-by', { ver, by }) : words('updates.ev.kept', { ver });
    case 'rolled-back':
      return sentences(words(h.reason === 'self-check' ? 'updates.ev.back-chk' : 'updates.ev.back-err', { from: h.from, ver }), h.error ? words('updates.ev.detail', { error: h.error }) : '');
    case 'reverted':
      return words('updates.ev.reverted', { from: h.from, ver, by });
    case 'refused':
      return sentences(words('updates.ev.refused', { ver }), reasonWords(h.reason, h));
    case 'stuck':
      return sentences(words('updates.ev.stuck', { ver }), reasonWords(h.reason, h));
    // The published pages written again by the new version (site.md §3.2), and those left as they were.
    case 'rewritten': {
      const failed = Array.isArray(h.failed) && h.failed.length > 0
        ? words('updates.ev.rw-fail', { pages: h.failed.map((id) => words('updates.ev.rw-page', { id })).join(words('updates.ev.rw-separator')) })
        : '';
      return sentences(words('updates.ev.rewritten', { ver, count: h.pages }), failed);
    }
    default:
      return words('updates.ev.other', { event: h.event, ver: ver ?? '' });
  }
}

/** The questions before the weighty ones (standalone.md §10.6): { title, lines, yes, danger?, impact? }. */
export function applyQuestion(s) {
  return {
    title: words('updates.q.ap-title', { ver: s.latest?.version }),
    lines: [words('updates.q.ap-l1'), words('updates.q.ap-l2'), words('updates.q.ap-l3')],
    yes: words('updates.q.ap-yes'),
  };
}

export function keepQuestion(s) {
  return {
    title: words('updates.q.kp-title', { ver: s.version }),
    lines: [words('updates.q.kp-l1'), words('updates.q.kp-l2')],
    yes: words('updates.q.kp-yes'),
  };
}

export function rollbackQuestion(s) {
  return {
    title: words('updates.q.rb-title', { ver: s.previous?.version }),
    impact: { affects: words('updates.q.rb-affects', { ver: s.previous?.version }), undo: words('updates.q.rb-undo', { ver: s.version }) },
    lines: [words('updates.q.rb-l2', { ver: s.version })],
    yes: words('updates.q.rb-yes'),
    danger: true,
  };
}
