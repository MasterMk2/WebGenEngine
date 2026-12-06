// What the pages that change one edition's files share (theme.html, types.html; docs/design/editions.md
// §8.5): opened from a row of the editions' screen, beside it (#e=<id> names the edition: one whose
// files are wrong cannot serve its own editor, and these pages are where they are put right), they call
// the server's own ways at its root (/api/editions/<id>/…, editions-core.mjs's serverRoot) and read the
// edition's own under /e/<id>/api/. A write may take long and its answer may not come (§6): then the
// list is read again until it tells whether the server is still at it, and the page reads what it wrote.

import { status, text } from './admin-dom.mjs';
import { STATE_WORDS } from './edition-core.mjs';
import { answerOf, editionAbout, manageRefusal, readList, serverRoot } from './editions-core.mjs';

export const root = serverRoot(location.pathname) ?? '../';
const headers = { 'content-type': 'application/json', 'x-wge-request': '1' };

async function ask(url, body) {
  let code = 0;
  let data = null;
  try {
    const res = await fetch(url, body === undefined ? { cache: 'no-store' } : { method: 'POST', cache: 'no-store', headers, body: JSON.stringify(body) });
    code = res.status;
    data = await res.json().catch(() => null);
  } catch {
    code = 0;
  }
  return answerOf(code, data);
}

/** The server's own way (<root>/api…): its answer, or a refusal in the same form ("no-answer" when none came). */
export const call = (path, body) => ask(`${root}api${path}`, body);

/** An edition's own way (<root>/e/<id>/api…), read only. */
export const callEdition = (id, path) => ask(`${root}e/${id}/api${path}`);

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * When no answer came to a write, the list is read again until $check tells what happened ("done",
 * "not-done", "running", or null when it could not tell); about five minutes, then "unknown".
 */
export async function settle(check, onRunning) {
  for (let i = 0; i < 100; i++) {
    const res = await call('/editions');
    if (res.ok !== true && ['forbidden', 'blocked', 'unauthenticated'].includes(res.reason)) return 'unknown';
    const outcome = await check(readList(res));
    if (outcome === 'done' || outcome === 'not-done') return outcome;
    if (outcome === 'running') onRunning?.();
    await sleep(3000);
  }
  return 'unknown';
}

/**
 * The edition this page is about, from the list: { id, label, state }; null when it cannot be had (said
 * on $line). The one named by #e=<id>, else the one of the page's address, else the live one.
 */
export async function thisEdition(line, what) {
  const res = await call('/editions');
  const list = readList(res);
  if (list === null) {
    status(line, res.reason === 'not-found' ? 'この編集サーバーには、年のサイトがありません。' : manageRefusal(res, '年のサイトの一覧を読めませんでした。'), 'error');
    return null;
  }
  const id = editionAbout(location.hash, location.pathname) ?? list.editions.find((x) => x.state === 'live')?.id;
  const e = list.editions.find((x) => x.id === id) ?? null;
  if (e === null) {
    status(line, `この年のサイトは見つかりません（外されたかもしれません）。「年のサイト」の一覧から開き直してください。`, 'error');
    return null;
  }
  document.title = `${e.label}の${what} – WebGenEngine`;
  return e;
}

/** The line under the heading: which edition, and what saving does to it. */
export function editionNote(e, what) {
  if (e.state === 'past') return text('p', 'edition-note', `${STATE_WORDS.past}のサイトは直せません。${what}を見るだけです。`);
  if (e.state === 'live') return text('p', 'edition-note', '公開中のサイトです。保存すると、公開中のすべてのページがすぐに書き直されます。');
  return text('p', 'edition-note', `${STATE_WORDS.preparing}のサイトです。保存すると、下見の場所の公開したページを書き直します。`);
}

// Another edition named after # (the address changed in place): the page is opened anew for it.
window.addEventListener('hashchange', () => location.reload());

/** Leaving the page (or reloading it) with changes not saved asks first. */
export function holdWhile(dirty) {
  window.addEventListener('beforeunload', (event) => {
    if (!dirty()) return;
    event.preventDefault();
    event.returnValue = '';
  });
}
