// "AI からの確認待ち" on the admin home (docs/design/mcp.md §5.2): the changes this admin's AI agents ask
// them to make. Each is shown with the values now and after, and nothing changes until it is pressed; the
// press sends the screen's own way, as this person (proposals-core.mjs). Drawn only when one waits.

import { editionPageOf } from './edition-core.mjs';
import { roleOf, siteWaysOf } from './nav-core.mjs';
import { call, firstCall, offerSignIn, signedOut } from './session.mjs';
import { words, wordsLang } from './words.mjs';

const el = (tag, props = {}, ...children) => {
  const made = Object.assign(document.createElement(tag), props);
  made.append(...children.filter((c) => c !== null));
  return made;
};

let core = null;
let schema = null;
let api = '../api';
let box = null;
let sending = false;

function rowsTable(rows) {
  const cell = (value, color) => {
    const td = el('td');
    if (color && /^#[0-9a-fA-F]{3,8}$/.test(value)) {
      const swatch = el('span', { className: 'proposal-swatch' });
      swatch.style.background = value;
      swatch.setAttribute('aria-hidden', 'true');
      td.append(swatch, ' ');
    }
    td.append(value);
    return td;
  };
  const head = el('tr', {}, ...[words('proposals.table.label'), words('proposals.table.now'), words('proposals.table.after')].map((t) => el('th', { scope: 'col', textContent: t })));
  return el('table', { className: 'proposal-table' }, el('thead', {}, head), el('tbody', {}, ...rows.map((r) => el('tr', {}, el('th', { scope: 'row', textContent: r.label }), cell(r.now, r.color), cell(r.after, r.color)))));
}

function item(proposal, answers) {
  const look = core.lookOf(proposal, answers, schema);
  const li = el('li', { className: 'proposal' });
  const title = el('h3', { id: `proposal-${proposal.id}`, textContent: look.title });
  const from = el('p', { className: 'post-meta', textContent: [words('proposals.from', { key: proposal.key }), proposal.at === null ? '' : words('proposals.at', { when: whenWords(proposal.at) })].filter(Boolean).join(words('home.meta.separator')) });
  const line = el('p', { className: 'posts-status' });
  line.setAttribute('role', 'status');
  const act = (button, run) => button.addEventListener('click', async () => {
    if (sending) return;
    sending = true;
    for (const b of box.querySelectorAll('button')) b.disabled = true;
    await run(line);
    sending = false;
  });
  const go = look.send === null ? null : el('button', { type: 'button', className: 'primary', textContent: look.button });
  if (go !== null) act(go, () => press(proposal, look, line));
  const drop = el('button', { type: 'button', textContent: words('proposals.dismiss') });
  act(drop, () => dismiss(proposal, line));
  for (const b of [go, drop]) b?.setAttribute('aria-describedby', title.id);
  li.append(...[
    title,
    from,
    proposal.note === '' ? null : el('p', { className: 'proposal-note', textContent: words('proposals.note', { note: proposal.note }) }),
    look.rows.length === 0 ? null : rowsTable(look.rows),
    look.lines.length === 0 ? null : el('ul', { className: 'proposal-lines' }, ...look.lines.map((l) => el('li', { textContent: l }))),
    look.warn ? el('p', { textContent: look.warn }) : null,
    look.problem === '' ? null : el('p', { textContent: look.problem }),
    el('div', { className: 'proposal-actions' }, go, drop),
    line,
  ].filter((x) => x !== null));
  return li;
}

/** When it was asked for, in the screen's language and the browser's time: 1/1 4:05. */
const whenWords = (at) => new Intl.DateTimeFormat(wordsLang(), { month: 'numeric', day: 'numeric', hour: 'numeric', minute: '2-digit' }).format(new Date(at));

const say = (line, text, kind = '') => {
  line.textContent = text;
  line.className = `posts-status ${kind}`;
};

async function press(proposal, look, line) {
  say(line, words('proposals.progress'));
  const res = await call(look.send.path, look.send.body, api);
  if (res.ok !== true) {
    if (signedOut(res)) offerSignIn(() => load());
    // Asked again of the values as they are now: another may have changed them, or the answer was lost.
    await load({ id: proposal.id, text: core.refusalWords(proposal, res, schema), kind: 'error' });
    return;
  }
  await call(`/agent-proposals/${proposal.id}/done`, {}, api);
  await load({ id: null, text: core.doneWords(proposal, res), kind: 'ok' });
}

async function dismiss(proposal, line) {
  const res = await call(`/agent-proposals/${proposal.id}/dismiss`, {}, api);
  if (res.ok !== true && signedOut(res)) offerSignIn(() => load());
  if (res.ok !== true && res.reason !== 'not-found') {
    say(line, words('proposals.refused.failed'), 'error');
    for (const b of box.querySelectorAll('button')) b.disabled = false;
    return;
  }
  await load({ id: null, text: words('proposals.dismissed'), kind: 'ok' });
}

/** Reads what waits and draws it; $said is what the last press came to, on its own or on one that stayed. */
async function load(said = null) {
  const data = await call('/agent-proposals', undefined, api);
  // Asked with nothing else read: most homes have none waiting, and read nothing more.
  if (data?.ok !== true || !Array.isArray(data.proposals) || (data.proposals.length === 0 && box === null)) return;
  core ??= await import('./proposals-core.mjs');
  const waiting = core.readProposals(data);
  if (waiting.length === 0 && box === null) return;
  const answers = Object.fromEntries(await Promise.all(core.readsOf(waiting).map(async (path) => [path, await call(path, undefined, api)])));
  if (schema === null && waiting.some((p) => p.kind === 'theme')) {
    schema = await fetch('../source/schema.json').then((res) => (res.ok ? res.json() : null), () => null);
  }
  if (box === null) {
    box = el('section', { className: 'home-proposals', id: 'home-proposals' });
    box.setAttribute('aria-labelledby', 'proposals-title');
    document.getElementById('status').after(box);
  }
  const title = el('h2', { id: 'proposals-title', textContent: words('proposals.title'), tabIndex: -1 });
  const line = el('p', { className: 'posts-status' });
  line.setAttribute('role', 'status');
  box.replaceChildren(
    title,
    line,
    el('p', { className: 'posts-hint', textContent: words(waiting.length === 0 ? 'proposals.none' : 'proposals.lead') }),
    el('ul', { className: 'proposal-list' }, ...waiting.map((p) => item(p, answers))),
  );
  if (said === null) return;
  const at = said.id === null ? null : document.getElementById(`proposal-${said.id}`)?.closest('li')?.querySelector('.posts-status');
  say(at ?? line, said.text, said.kind);
  title.focus();
}

async function start() {
  if (document.getElementById('status') === null) return;
  const ping = await firstCall();
  if (ping?.wge !== 1 || ping.ok === false || !ping.account || roleOf(ping.account) !== 'admin') return;
  // The site's, as its settings: at the root from the live edition's home, none in a preparing or past one's.
  const site = siteWaysOf(ping, editionPageOf(location.pathname));
  if (site === null) return;
  api = site.api;
  await load();
}

start();
