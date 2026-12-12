// Who else has a page open (docs/design/editor-ux.md §6.1): the editor's beat every 30 seconds while
// the page is open, and the line above the editor it answers with; the list's marks. Told only:
// nothing is locked, saving keeps its 409 (§3.3). Where the server has no such way (a front, the
// editor alone in a browser), nothing is shown and nothing more is sent.

import { newTab, presenceMark, presenceWords } from './presence-core.mjs';

const BEAT_MS = 30_000;
const LIST_MS = 60_000;
const HEADERS = { 'content-type': 'application/json', 'x-wge-request': '1' };

/**
 * Beats for page `pageId` and says in `bar` who else has it open. The tab's mark is made here, in
 * memory: a tab copied by the browser is another tab.
 */
export function startPresence(pageId, bar) {
  const tab = newTab();
  const url = `../api/pages/${encodeURIComponent(pageId)}/presence`;
  let shown = '';
  let timer = null;
  let stopped = false;

  // Written only when it changes, so that a screen reader says it once.
  function show(text) {
    if (text === shown) return;
    shown = text;
    bar.textContent = text;
    bar.hidden = text === '';
  }

  function stop() {
    stopped = true;
    clearInterval(timer);
    timer = null;
  }

  async function beat() {
    if (stopped) return;
    let res = null;
    try {
      const r = await fetch(url, { method: 'POST', cache: 'no-store', headers: HEADERS, body: JSON.stringify({ tab }) });
      // No such way here, the page gone, or signed out: say nothing, and send no more.
      if (r.status === 401 || r.status === 403 || r.status === 404) {
        stop();
        show('');
        return;
      }
      res = await r.json().catch(() => null);
    } catch {
      // Not reached this time: the line stays as it was; the next beat tries again.
      return;
    }
    if (!stopped) show(presenceWords(res));
  }

  function start() {
    stopped = false;
    clearInterval(timer);
    timer = setInterval(beat, BEAT_MS);
    beat();
  }

  // Closed (or left for another page): gone at once for the others. keepalive lets it go out as the
  // page goes (sendBeacon cannot say X-WGE-Request).
  window.addEventListener('pagehide', () => {
    if (stopped) return;
    stop();
    fetch(url, { method: 'POST', cache: 'no-store', keepalive: true, headers: HEADERS, body: JSON.stringify({ tab, leave: true }) }).catch(() => {});
  });
  // Back from the browser's cache of pages: open again.
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) start();
  });
  start();
}

/**
 * The list's marks (posts.mjs): beside each page's state, who has it open; read now and every
 * minute while the list is seen. `call` is the list's own (GET).
 */
export function listPresence(call) {
  async function mark() {
    if (document.hidden) return;
    const res = await call('/presence');
    for (const old of document.querySelectorAll('.post-presence')) old.remove();
    if (!res?.ok || res.pages === null || typeof res.pages !== 'object') return;
    for (const [page, names] of Object.entries(res.pages)) {
      const text = presenceMark(names);
      if (text === '') continue;
      for (const a of document.querySelectorAll(`#posts .post-list:not(.review-list) a[href="index.html#p=${CSS.escape(page)}"]`)) {
        const side = a.closest('li')?.querySelector(':scope > .post-side');
        if (!side) continue;
        const span = document.createElement('span');
        span.className = 'post-presence';
        span.textContent = text;
        const after = side.querySelector(':scope > .post-meta');
        if (after) after.after(span);
        else side.append(span);
      }
    }
  }
  setInterval(mark, LIST_MS);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) mark();
  });
  return mark;
}
