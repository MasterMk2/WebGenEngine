// Who else has a page open (docs/design/editor-ux.md §6.1): the editor's beat every 30 seconds while
// the page is open, and the line above the editor it answers with; the list's marks. Told only:
// nothing is locked, saving keeps its 409 (§3.3). Where the server has no such way (a front, the
// editor alone in a browser), nothing is shown and nothing more is sent.

import { newTab, presenceMark, presenceStep, presenceWords } from './presence-core.mjs';
import { editionHeaders } from './edition-core.mjs';
import { wordsLang } from './words.mjs';

const BEAT_MS = 30_000;
const LIST_MS = 60_000;
const langHeader = { 'x-wge-lang': wordsLang() };
const HEADERS = { 'content-type': 'application/json', 'x-wge-request': '1', ...langHeader };

/**
 * Beats for page `pageId` and says in `bar` who else has it open. The tab's mark is made here, in
 * memory: a tab copied by the browser is another tab. `api`: where the way is (the root's from the
 * live edition's editor, whose pages are the root's: nav-core.mjs siteWaysOf).
 */
export function startPresence(pageId, bar, api = '../api') {
  const tab = newTab();
  const url = `${api}/pages/${encodeURIComponent(pageId)}/presence`;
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
    let status = 0;
    let res = null;
    try {
      const r = await fetch(url, { method: 'POST', cache: 'no-store', headers: { ...HEADERS, ...editionHeaders(url) }, body: JSON.stringify({ tab }) });
      status = r.status;
      res = await r.json().catch(() => null);
    } catch {
      // Not reached this time: kept as it was (presenceStep); the next beat tries again.
    }
    if (stopped) return;
    const step = presenceStep(status, res);
    // No such way here, the page gone, signed out: say nothing, and send no more.
    if (step === 'stop') {
      stop();
      show('');
    } else if (step === 'show') {
      show(presenceWords(res));
    }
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
    fetch(url, { method: 'POST', cache: 'no-store', keepalive: true, headers: { ...HEADERS, ...editionHeaders(url) }, body: JSON.stringify({ tab, leave: true }) }).catch(() => {});
  });
  // Back from the browser's cache of pages: open again.
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) start();
  });
  start();
}

/**
 * The list's marks (posts.mjs): beside each page's state, who has it open; read now and every
 * minute while the list is seen. Where the server has no such way, or one is signed out, it is read
 * no more; on the server's error for a while, the marks stay as they were. `api` as startPresence's.
 */
export function listPresence(api = '../api') {
  let timer = null;
  let stopped = false;
  async function mark() {
    if (stopped || document.hidden) return;
    let status = 0;
    let res = null;
    try {
      const r = await fetch(`${api}/presence`, { cache: 'no-store', headers: langHeader });
      status = r.status;
      res = await r.json().catch(() => null);
    } catch {
      // Not reached: the marks as they were.
    }
    const step = presenceStep(status, res);
    if (step === 'stop') {
      stopped = true;
      clearInterval(timer);
      for (const old of document.querySelectorAll('.post-presence')) old.remove();
      return;
    }
    if (step !== 'show' || res.pages === null || typeof res.pages !== 'object') return;
    for (const old of document.querySelectorAll('.post-presence')) old.remove();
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
  timer = setInterval(mark, LIST_MS);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) mark();
  });
  return mark;
}
