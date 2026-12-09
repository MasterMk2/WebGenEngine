// The way to the security status from the other screens (docs/design/security-status.md §2), for
// admins: in the list of pages, among the admins' links, always (「セキュリティ」, with how many need
// something done); elsewhere, before one's name in the toolbar, only while something needs it.
// session.mjs loads this for admins. Asked without call(), so that a refusal or no answer (behind a
// front, an older server) shows nothing and says nothing.

import { markWords } from './security-core.mjs';

export async function securityMark() {
  if (/(?:^|\/)security\.html$/.test(location.pathname)) return;
  let summary = null;
  try {
    const res = await fetch('../api/security/summary', { cache: 'no-store' });
    summary = await res.json().catch(() => null);
  } catch {
    return;
  }
  if (summary?.wge !== 1 || summary.ok !== true) return;
  // The list of pages has the admins' links; there it always shows, before 「サイトを見る」.
  const hub = document.getElementById('settings-link')?.parentElement ?? null;
  const words = markWords(summary, hub !== null);
  if (words === null || document.querySelector('.security-mark')) return;
  const link = Object.assign(document.createElement('a'), { className: `link needs-admin security-mark${summary.alerts > 0 ? ' alert' : ''}`, href: 'security.html', textContent: words });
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
