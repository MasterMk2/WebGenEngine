// The way to the security status from the other screens (docs/design/security-status.md §2), for
// admins: in the list of pages, among the admins' links, always (「セキュリティ」, with how many need
// something done); elsewhere, before one's name in the toolbar, only while something needs it. When
// the server cannot say (an error, no answer), 「セキュリティ（確認できません）」 everywhere: a check
// that stops must not take the mark away. session.mjs loads this for admins. Asked without call(), so
// that signing in again is not offered from here. The status is the site's: from the live edition's
// editor it is read at the root and its page is the root's; from a preparing or a past one's, no mark
// (nav-core.mjs siteWaysOf, standalone-editions.md §2.4; `ping`, the screen's, says which).

import { editionPageOf } from './edition-core.mjs';
import { siteWaysOf } from './nav-core.mjs';
import { markWords } from './security-core.mjs';

export async function securityMark(ping = null) {
  if (/(?:^|\/)security\.html$/.test(location.pathname)) return;
  // A screen with the navigation on the left: its item says it (admin-nav.mjs, editor-ux.md §4.1.1).
  if (document.getElementById('admin-nav')) return;
  const ways = siteWaysOf(ping, editionPageOf(location.pathname));
  if (ways === null) return;
  let summary = null;
  try {
    const res = await fetch(`${ways.api}/security/summary`, { cache: 'no-store' });
    summary = await res.json().catch(() => null);
  } catch {
    summary = null;
  }
  // Not for this person (no longer signed in, not an admin, the second step to set up): nothing.
  if (summary?.wge === 1 && summary.ok !== true && ['unauthenticated', 'forbidden', 'enroll'].includes(summary.reason)) return;
  const failed = summary?.wge !== 1 || summary.ok !== true;
  // The list of pages has the admins' links; there it always shows, before 「サイトを見る」.
  const hub = document.getElementById('settings-link')?.parentElement ?? null;
  const words = markWords(failed ? null : summary, hub !== null);
  if (words === null || document.querySelector('.security-mark')) return;
  const link = Object.assign(document.createElement('a'), { className: `link needs-admin security-mark${failed || summary.alerts > 0 ? ' alert' : ''}`, href: ways.page('security.html'), textContent: words });
  if (hub) {
    const last = hub.querySelector('#view-site');
    if (last) last.before(link);
    else hub.append(link);
    return;
  }
  const account = document.querySelector('.toolbar .account');
  if (account) account.before(link);
  else document.querySelector('.toolbar')?.append(link);
}
