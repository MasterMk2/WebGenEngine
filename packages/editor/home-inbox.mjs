// "あなたの番" on the admin home (docs/design/editor-ux.md §3.21): a box above the lists with what waits
// for this person. What it lists is home-inbox-core.mjs's. It reads only what the role may read
// already, and draws nothing when nothing could be read (the rest of the home is home.mjs's).

import { INBOX_ROWS, inboxKindWord, inboxOf } from './home-inbox-core.mjs';
import { call, firstCall } from './session.mjs';
import { editionPageOf } from './edition-core.mjs';
import { roleOf, siteWaysOf } from './nav-core.mjs';
import { words } from './words.mjs';

const RANK = { edit: 0, publish: 1, admin: 2 };

function draw(box, list, more, { shown, more: left }) {
  if (shown.length === 0) {
    list.replaceChildren(Object.assign(document.createElement('li'), { className: 'empty', textContent: words('pages.inbox.none') }));
  } else {
    list.replaceChildren(...shown.map((row) => {
      const li = document.createElement('li');
      li.className = `inbox-${row.kind}`;
      const kind = Object.assign(document.createElement('span'), { className: 'inbox-kind', textContent: inboxKindWord(row.kind) });
      const link = Object.assign(document.createElement('a'), { href: row.href, textContent: row.title });
      li.append(kind, ' ', link);
      if (row.sub) li.append(Object.assign(document.createElement('span'), { className: 'post-meta', textContent: row.sub }));
      return li;
    }));
  }
  more.hidden = left === 0;
  more.textContent = left === 0 ? '' : words('pages.inbox.more', { count: left, shown: INBOX_ROWS });
  box.hidden = false;
}

async function start() {
  const status = document.getElementById('status');
  if (status === null) return;
  const ping = await firstCall();
  if (ping?.wge !== 1 || ping.ok === false) return;
  const role = roleOf(ping.account);
  const publishes = RANK[role] >= RANK.publish;
  const ask = (path, api) => call(path, undefined, api).then((res) => (res?.ok === true ? res : null), () => null);
  // The messages are the site's: the root's from the live edition's home (its screen too), none in a
  // preparing or a past one's (nav-core.mjs siteWaysOf, standalone-editions.md §2.4).
  const site = siteWaysOf(ping, editionPageOf(location.pathname));
  const [listed, reviews, schedules, inquiries] = await Promise.all([
    ask('/pages'),
    ask('/reviews'),
    publishes ? ask('/schedules') : null,
    publishes && site !== null ? ask('/inquiries/count', site.api) : null,
  ]);
  if (listed === null && reviews === null) return;
  const box = Object.assign(document.createElement('section'), { className: 'home-inbox', id: 'home-inbox', hidden: true });
  box.setAttribute('aria-labelledby', 'inbox-title');
  const title = Object.assign(document.createElement('h2'), { id: 'inbox-title', textContent: words('pages.inbox.title') });
  const list = Object.assign(document.createElement('ul'), { className: 'post-list inbox-list', id: 'inbox-list' });
  const more = Object.assign(document.createElement('p'), { className: 'posts-hint', id: 'inbox-more', hidden: true });
  box.append(title, list, more);
  status.after(box);
  const inbox = inboxOf({ role, listed, reviews, schedules, inquiries });
  draw(box, list, more, { ...inbox, shown: inbox.shown.map((row) => (row.kind === 'inquiry' && site !== null ? { ...row, href: site.page(row.href) } : row)) });
}

start();
