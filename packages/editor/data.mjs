// Dedicated screen for structured data entries (docs/design/admin-ia-redesign.md): type tabs,
// search/state filter, create dialog, single-entry editor (#e=<id>), and entries-only trash.

import { FOOTER, HEADER, madeOr, mayBeAdmin, NOT_FOUND, siteZone } from './posts-core.mjs';
import { createEntries } from './entries.mjs';
import { editionPageOf } from './edition-core.mjs';
import { rootScreensOf } from './nav-core.mjs';
import { markScheduled, scheduleInEntries, showOperations } from './operations-ui.mjs';
import { applyWords, words } from './words.mjs';
import { bootScreen, createCaller, renderTrash, rowButton, said, showStatus } from './list-shared.mjs';

applyWords();

const $ = (id) => document.getElementById(id);

let zone = 'Asia/Tokyo';
let siteLangs = [];
let taken = new Set([HEADER, FOOTER]);
let entries = null;
let reviews = null;

const langParts = () => siteLangs.slice(1).flatMap((lang) => [`${HEADER}-${lang}`, `${FOOTER}-${lang}`]);
const status = (text, kind = '', action = null) => showStatus($('status'), text, kind, action);
const call = createCaller(() => refresh());

function entryInAddress() {
  return /^#e=([a-z0-9-]{1,64})$/.exec(location.hash)?.[1] ?? null;
}

async function route() {
  if (!entries) return;
  const id = entryInAddress();
  if (id) {
    await entries.open(id);
    return;
  }
  await entries.close();
  await refresh();
}

$('entry-back').addEventListener('click', (event) => {
  event.preventDefault();
  const typeId = entries?.activeType?.() ?? null;
  history.pushState(null, '', `${location.pathname}${location.search}${typeId ? `#t=${typeId}` : ''}`);
  route();
});

async function restore(page) {
  const res = await call(`/pages/${page.id}/restore`, {});
  await refresh();
  if (res.ok) status(words('entry.restore.done', { name: page.title || words('entry.no-title') }));
  else status(said(res, words('entry.restore.failed')), 'error');
}

async function refresh() {
  const [listed, deleted] = await Promise.all([call('/pages'), call('/deleted-pages')]);
  const allDeleted = [...(deleted.pages ?? []), ...(deleted.sitePages ?? []), ...(deleted.entries ?? [])];
  taken = new Set([HEADER, FOOTER, NOT_FOUND, ...langParts(), ...(listed.userParts ?? []).map((p) => p.id), ...(listed.pages ?? []).map((p) => p.id), ...(listed.sitePages ?? []).map((p) => p.id), ...(listed.entries ?? []).map((p) => p.id), ...allDeleted.map((p) => p.id)]);
  if (listed.ok) {
    if (entries && Array.isArray(listed.entries)) entries.renderLists(listed.entries);
  } else {
    status(said(listed, words('posts.unread.site')), 'error');
  }
  if (deleted.ok) {
    const goneEntries = (deleted.entries ?? []).sort((a, b) => b.deletedAt - a.deletedAt);
    renderTrash(goneEntries, { trashEl: $('trash'), countEl: $('trash-count'), listEl: $('trash-list'), zone, onRestore: restore });
  }
  if (listed.ok) await markScheduled(refresh);
  if (listed.ok) await reviews?.show(listed);
  return listed.ok;
}

const ping = await bootScreen(call, $('status'));
if (ping) {
  zone = siteZone(ping);
  if (Array.isArray(ping.langs) && ping.langs.length > 1 && ping.langs.every((l) => typeof l === 'string')) siteLangs = ping.langs;
  if (typeof ping.siteName === 'string' && ping.siteName !== '') {
    $('site-name').textContent = ping.siteName;
    document.title = [ping.siteName, words('entry.page.heading')].join(' – ');
  }
  const admin = mayBeAdmin(ping.account);
  if (admin) showOperations(ping);
  const hasTypes = ping.site === true && Array.isArray(ping.types) && ping.types.length > 0;
  if (!hasTypes) {
    $('data-empty').hidden = false;
    const rooted = rootScreensOf(ping, editionPageOf(location.pathname));
    if (admin && (!rooted || rooted.live)) {
      const link = $('setup-types-link');
      link.href = rooted ? `${rooted.root}editor/types.html` : 'types.html';
      link.hidden = false;
    }
  } else {
    const mediaUi = await import('./media-library.mjs').catch(() => null);
    const reviewUi = await import('./review.mjs').catch(() => null);
    entries = createEntries(ping.types, {
      call,
      said,
      rowButton,
      refresh,
      status,
      taken: () => taken,
      langs: siteLangs,
      media: mediaUi,
      schedules: scheduleInEntries(),
      reviews: madeOr(() => reviewUi?.entryReview({ call })),
    });
    reviews = madeOr(() => reviewUi?.reviewList({ call, refresh, status, types: ping.types }));
    window.addEventListener('hashchange', route);
    await refresh();
    if (entryInAddress()) await route();
  }
}
