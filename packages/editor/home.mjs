// The admin home (docs/design/editor-ux.md §4.1.1): the ways to make a post or a page, what is left
// of setting the site up (§5), the security summary for admins, the drafts never published and what
// was saved last. What it says and lists is home-core.mjs's; the navigation is admin-nav.mjs's. It
// reads only what the person may read already (ping, GET /api/pages; for admins the settings and the
// summary the navigation read).

import { createActions, draftsOf, editorHref, firstSteps, HOME_WORDS, itemsOf, recentOf, rowKind, savedWords, securityWords } from './home-core.mjs';
import { call, enrollNeeded, firstCall, goToEnroll, goToLogin, loginNeeded, offerSignIn, showAccount, signedOut } from './session.mjs';
import { showOperations } from './operations-ui.mjs';
import { editionLine, editionOf, editionPageOf, lineShown, pinnedHref, standaloneOf } from './edition-core.mjs';
import { placeOf, roleOf, rootScreensOf } from './nav-core.mjs';
import { navReady, securitySummary } from './admin-nav.mjs';
import { applyWords, words } from './words.mjs';

applyWords();

const $ = (id) => document.getElementById(id);

function status(text, kind = '') {
  $('status').textContent = text;
  $('status').className = `posts-status ${kind}`;
}

const said = (res, fallback) => (typeof res?.message === 'string' && res.message ? res.message : fallback);

// One post or page: its title (opening it in the editor), what it is and when it was saved.
function row(item, now) {
  const li = document.createElement('li');
  if (item.published) li.classList.add('live');
  const link = Object.assign(document.createElement('a'), { href: editorHref(item.id), textContent: item.title });
  const meta = Object.assign(document.createElement('span'), { className: 'post-meta', textContent: [rowKind(item), savedWords(item.savedAt, now)].filter(Boolean).join(words('home.meta.separator')) });
  li.append(link, meta);
  return li;
}

function fill(list, items, empty, now) {
  if (items.length === 0) {
    list.replaceChildren(Object.assign(document.createElement('li'), { className: 'empty', textContent: empty }));
    return;
  }
  list.replaceChildren(...items.map((item) => row(item, now)));
}

function drawActions(ping) {
  $('home-actions').replaceChildren(...createActions(ping).map((a) => Object.assign(document.createElement('a'), { className: a.primary ? 'button-link primary' : 'button-link', href: a.href, textContent: a.label })));
}

// Each step: done ones say so in words (not by colour alone); the others are the way to do them.
function drawSteps(steps) {
  $('home-steps').hidden = steps === null;
  if (steps === null) return;
  $('step-list').replaceChildren(...steps.map((step) => {
    const li = document.createElement('li');
    li.className = step.done ? 'done' : '';
    if (step.done) {
      li.append(Object.assign(document.createElement('span'), { textContent: step.text }), Object.assign(document.createElement('span'), { className: 'home-step-done', textContent: words('home.step.done-wrap', { done: HOME_WORDS.done }) }));
    } else {
      li.append(Object.assign(document.createElement('a'), { href: step.href, textContent: step.text }));
      if (step.also) li.append(' ', Object.assign(document.createElement('a'), { className: 'home-step-also', href: step.also.href, textContent: step.also.text }));
    }
    return li;
  }));
}

async function drawSecurity() {
  const summary = securityWords(await securitySummary);
  if (summary === null) return;
  $('security-words').textContent = summary.text;
  $('security-line').className = `home-security-line ${summary.kind}`;
  $('home-security').hidden = false;
}

// The lists, read again when one signs in again in place.
async function load(ping) {
  const listed = await call('/pages');
  if (signedOut(listed)) offerSignIn(() => load(ping));
  const now = Date.now();
  if (!listed.ok) {
    status(said(listed, HOME_WORDS.listFailed), 'error');
    for (const id of ['draft-list', 'recent-list']) fill($(id), [], HOME_WORDS.listFailed, now);
    return;
  }
  status('');
  const items = itemsOf(listed, ping);
  const drafts = draftsOf(items);
  fill($('draft-list'), drafts.shown, HOME_WORDS.noDrafts, now);
  $('drafts-more').hidden = drafts.total <= drafts.shown.length;
  $('drafts-all').href = placeOf(ping) === 'site' ? 'pages.html' : 'posts.html';
  $('drafts-all').textContent = HOME_WORDS.allDrafts(drafts.total);
  fill($('recent-list'), recentOf(items), HOME_WORDS.noRecent, now);
  // The kind of site, for an admin while none is chosen: the settings say whether it is the first time.
  const admin = ping.account && roleOf(ping.account) === 'admin';
  const settings = admin && placeOf(ping) === 'plain' ? await call('/settings') : null;
  const answered = await navReady;
  drawSteps(firstSteps({ ping, listed, firstTime: settings?.ok === true && settings.firstTime === true, importOn: answered.has('import') }));
}

const ping = await firstCall();
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === false) {
  status(said(ping, HOME_WORDS.offline), 'error');
  for (const id of ['draft-list', 'recent-list']) fill($(id), [], HOME_WORDS.offline, Date.now());
} else {
  // Which edition (editions.md §6): opened without /e/<id>, the page goes to itself under it.
  const edition = editionOf(ping);
  const pinned = pinnedHref(location.href, edition);
  if (pinned !== null) {
    location.replace(pinned);
    await new Promise(() => {});
  }
  // The edition's name is beside the site's (edition-menu.mjs); the line, where it says more.
  if (lineShown(edition)) {
    $('edition-bar').textContent = editionLine(edition, standaloneOf(ping));
    $('edition-bar').hidden = false;
  }
  showAccount(ping.account);
  const name = ping.site === true ? ping.siteName : ping.blogTitle;
  if (typeof name === 'string' && name !== '') {
    $('site-name').textContent = name;
    document.title = words('home.page.site-title', { site: name, title: HOME_WORDS.title });
  }
  if (typeof ping.siteUrl === 'string' && /^https?:\/\//.test(ping.siteUrl)) {
    $('view-site').href = ping.siteUrl;
    $('view-site').hidden = false;
  }
  drawActions(ping);
  // The backups and cron: a line while cron is not running, for admins and behind a front, as the list
  // of pages has it (the way in is the navigation's); the site's, so read at the root from the live
  // edition's home and not in a preparing or a past one's. The security summary: an admin's account.
  if (roleOf(ping.account) === 'admin') showOperations(ping);
  // Not in a preparing or a past edition's editor, whose navigation has none of the site's screens
  // (nav-core.mjs rootScreensOf): the summary is the site's, read at the root.
  if (ping.account && roleOf(ping.account) === 'admin' && rootScreensOf(ping, editionPageOf(location.pathname))?.live !== false) drawSecurity();
  await load(ping);
}
