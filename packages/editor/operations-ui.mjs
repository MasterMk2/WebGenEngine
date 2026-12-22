// The screens' parts for publishing at a set time, cron and the backups (docs/design/operations.md):
// the editor's 「日時を指定して公開」 and the line under its toolbar (and the same in the form of a
// thing of a data type), the marks in the list of pages, the admins' way to the backups' page (with a
// line while cron is not running), and cron's panel (the backups' page and the setup page). Each asks
// the server first and shows nothing where the server has none of it (with router.php, or behind a
// front that does not relay these ways).

import { call, offerSignIn, said, signedOut } from './session.mjs';
import { commandNotes, cronWords, fieldValue, localLabel, nextHour, scheduleMark, scheduleRefusal, scheduleWords, zoneWords } from './operations-core.mjs';
import { editionPageOf } from './edition-core.mjs';
import { siteWaysOf } from './nav-core.mjs';
import { endSentence, words } from './words.mjs';

function el(tag, props = {}, ...children) {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...children);
  return e;
}

function button(text, run, className = '', label = '') {
  const b = el('button', { type: 'button', textContent: text, className });
  if (label) b.setAttribute('aria-label', label);
  b.addEventListener('click', async () => {
    b.disabled = true;
    try {
      await run();
    } finally {
      b.disabled = false;
    }
  });
  return b;
}

const yearOf = (local) => Number(String(local ?? '').slice(0, 4)) || null;

// ------------------------------------------------------------ one page's schedule

/**
 * The schedule of the page a screen shows (the editor's, or a thing's form): the line under its
 * buttons, the dialog of 「日時を指定して公開」, cancelling, and what publishing by hand leaves of it.
 * `pageId()` is the page shown (null: none); `revision()` its draft's revision saved; `ready()` saves
 * what is written and says why it cannot be scheduled (or null); `status(text, tone, action)` is the
 * screen's line for what was done; `open` is the button that opens the dialog (the focus goes back
 * to it), `bar` the line. `info` is GET /api/schedules' answer, or null until it is read (nothing is
 * shown then).
 */
function scheduler({ info: first, pageId, revision, ready, status, open, bar }) {
  let info = first;
  const mine = () => info?.schedules.find((s) => s.id === pageId()) ?? null;

  // Whether the server answered with its schedules (read again each time).
  async function reload() {
    const next = await call('/schedules');
    if (next.ok === true) info = next;
    draw();
    return next.ok === true;
  }

  // The draft moves on as it is saved: the line says so from the editor's own revision. Drawn again
  // only when what it says changes, so typing does not take away the focus on its buttons, nor
  // have the line read out again.
  let drawn = '';
  function draw() {
    const s = mine();
    bar.hidden = s === null;
    if (!s) {
      drawn = '';
      return;
    }
    const state = scheduleWords({ ...s, newer: s.newer || s.revision < revision() }, yearOf(info.now));
    const key = `${s.id} ${s.revision} ${state.kind} ${state.text}`;
    if (key === drawn) return;
    drawn = key;
    bar.className = `schedule-bar ${state.kind}`;
    const actions = [];
    if (state.kind === 'newer') actions.push(button(words('operations.sched.requeue'), () => schedule(s.local), 'needs-publish'));
    if (state.kind === 'failed') actions.push(button(words('operations.sched.reschedule'), () => openDialog(), 'needs-publish'));
    actions.push(button(words('operations.sched.cancel'), cancel, 'needs-publish'));
    // When it does change, a button that had the focus hands it to the new one of the same name.
    const focused = bar.contains(document.activeElement) ? document.activeElement.textContent : null;
    bar.replaceChildren(el('strong', { textContent: words('operations.sched.badge') }), ' ', state.text, ' ', ...actions);
    actions.find((b) => b.textContent === focused)?.focus();
  }

  async function cancel() {
    const id = pageId();
    if (id === null) return;
    const res = await call(`/pages/${id}/unschedule`, {});
    if (signedOut(res)) offerSignIn(cancel);
    await reload();
    // Another page shown meanwhile (a thing's form): what is said here is of this one.
    if (pageId() !== id) return;
    if (res.ok) status(words('operations.sched.canceled'), 'ok');
    else status(scheduleRefusal(res) ?? said(res, words('operations.sched.cancel-err')), res.reason === 'not-scheduled' ? '' : 'error');
  }

  // Saves first, then schedules the draft saved: null when done, else the words why not.
  async function schedule(at) {
    const id = pageId();
    const why = await ready();
    if (why) return why;
    if (id === null || pageId() !== id) return words('operations.sched.changed');
    const res = await call(`/pages/${id}/schedule`, { revision: revision(), at });
    if (!res.ok) {
      if (signedOut(res)) offerSignIn();
      return scheduleRefusal(res) ?? said(res, words('operations.sched.err'));
    }
    await reload();
    status(words('operations.sched.done', { when: localLabel(at, yearOf(info.now)) }), 'ok', { label: words('operations.sched.cancel'), run: cancel });
    return null;
  }

  function openDialog() {
    const d = el('dialog', { className: 'signin-dialog schedule-dialog' });
    d.setAttribute('aria-labelledby', 'schedule-title');
    // The browser's own check of "min" would say it in its own words, gone in a moment: the
    // dialog says it next to the field, with the site's time now.
    const form = el('form', { method: 'dialog', noValidate: true });
    const s = mine();
    const start = s && !s.failed && s.local > info.now ? s.local : nextHour(info.now);
    const input = el('input', { id: 'schedule-at', type: 'datetime-local', required: true, step: 60, min: info.now, value: start });
    input.setAttribute('aria-describedby', 'schedule-note');
    const problem = el('p', { className: 'posts-status error' });
    problem.setAttribute('role', 'status');
    const ok = el('button', { type: 'submit', className: 'primary', textContent: words('operations.sched.submit') });
    const quit = el('button', { type: 'button', textContent: words('common.cancel') });
    quit.addEventListener('click', () => d.close());
    const notes = [el('p', { className: 'note', id: 'schedule-note', textContent: words('operations.sched.note') })];
    if (info.cron && info.cron !== 'ok') notes.push(el('p', { className: 'note warn', textContent: words('operations.sched.cron-off') }));
    form.append(
      el('h2', { id: 'schedule-title', textContent: words('operations.sched.dialog-title') }),
      el('label', { htmlFor: 'schedule-at', textContent: words('operations.sched.label', { zone: zoneWords(info.timeZone) }) }),
      input,
      ...notes,
      problem,
      el('div', { className: 'signin-buttons' }, ok, quit),
    );
    d.append(form);
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const at = fieldValue(input.value);
      if (!at) {
        problem.textContent = words('operations.sched.empty');
        input.focus();
        return;
      }
      if (at <= info.now) {
        problem.textContent = scheduleRefusal({ reason: 'past', now: info.now });
        input.focus();
        return;
      }
      ok.disabled = true;
      const why = await schedule(at);
      ok.disabled = false;
      if (why) {
        problem.textContent = why;
        return;
      }
      d.close();
    });
    d.addEventListener('close', () => {
      d.remove();
      open.focus();
    });
    document.body.append(d);
    d.showModal();
    input.focus();
  }

  return {
    reload,
    draw,
    openDialog,
    // Whether the server's schedules were read (the button is offered only then).
    known: () => info !== null,
    // Published by hand: a schedule of this draft or an older one has nothing left to do.
    async afterPublish() {
      const s = mine();
      if (s && !s.failed && s.revision <= revision()) {
        const res = await call(`/pages/${s.id}/unschedule`, {});
        await reload();
        if (res.ok) bar.hidden = true;
        return res.ok ? words('operations.sched.published', { when: localLabel(s.local, yearOf(info.now)) }) : null;
      }
      return null;
    },
  };
}

// ------------------------------------------------------------ the editor (index.html)

/**
 * 「日時を指定して公開」 after 「公開」, and a line under the toolbar while the page waits for its
 * time. Writers do not see the button (.needs-publish); they see the line. `ready()` saves what is
 * written and says why it cannot be scheduled (or null); `revision()` is the draft's revision saved;
 * `status(text, tone, actions)` is the editor's line at the bottom. Returns { afterPublish } or
 * null where the server has no schedules.
 */
export async function scheduleInEditor({ pageId, revision, ready, status }) {
  const info = await call('/schedules');
  if (info.ok !== true) return null;
  const open = el('button', { type: 'button', id: 'schedule-open', className: 'needs-publish', textContent: words('operations.sched.open'), title: words('operations.sched.btn-title') });
  document.getElementById('publish')?.after(open);
  const bar = el('p', { className: 'schedule-bar', hidden: true });
  bar.setAttribute('aria-live', 'polite');
  document.querySelector('.toolbar')?.append(bar);
  const s = scheduler({ info, pageId: () => pageId, revision, ready, status, open, bar });
  open.addEventListener('click', () => s.openDialog());
  // Each save changes the line in the header; the schedule's line follows it.
  const saveState = document.getElementById('save-state');
  if (saveState) new MutationObserver(s.draw).observe(saveState, { childList: true, characterData: true, subtree: true });
  s.draw();
  return { afterPublish: s.afterPublish };
}

// ------------------------------------------------------------ a thing's form (posts.html#e=…)

/**
 * The same for the form of one thing of a data type (entries.mjs, data.md §5): 「日時を指定して公開」
 * after its 「公開」, and the line under its buttons while the thing waits for its time. Made at once;
 * the server is asked each time a thing is shown, and nothing is shown where it has no schedules.
 * `show({ id, revision, ready, status })` when the form holds a thing (as scheduleInEditor's),
 * `show(null)` when it leaves it; `draw()` after each save; `afterPublish()` after publishing by hand.
 */
export function scheduleInEntries() {
  const open = el('button', { type: 'button', id: 'entry-schedule', className: 'needs-publish', textContent: words('operations.sched.open'), title: words('operations.sched.btn-title'), hidden: true });
  document.getElementById('entry-publish')?.after(open);
  const bar = el('p', { className: 'schedule-bar', hidden: true });
  bar.setAttribute('aria-live', 'polite');
  document.getElementById('entry-actions')?.append(bar);
  let shown = null;
  let showing = 0;
  // The form's lines end with the language's full stop.
  const s = scheduler({
    info: null,
    pageId: () => shown?.id ?? null,
    revision: () => shown?.revision() ?? 0,
    ready: () => shown?.ready() ?? Promise.resolve(words('operations.sched.changed')),
    status: (text, tone, action) => shown?.status(endSentence(text), tone, action),
    open,
    bar,
  });
  open.addEventListener('click', () => s.openDialog());
  return {
    async show(thing) {
      const ticket = ++showing;
      shown = thing;
      open.hidden = true;
      s.draw();
      if (thing === null) return;
      await s.reload();
      if (ticket === showing) open.hidden = !s.known();
    },
    draw: () => s.draw(),
    afterPublish: () => s.afterPublish(),
  };
}

// ------------------------------------------------------------ the list of pages (posts.html)

/**
 * A mark with the time on each page waiting for it, with 「予約を取り消す」 (not for writers): the
 * pages' rows and the things' (data types' lists, #e=…). `refresh` reads the lists again after a
 * cancel. Nothing where the server has no schedules.
 */
export async function markScheduled(refresh) {
  const info = await call('/schedules');
  if (info.ok !== true) return;
  for (const s of info.schedules) {
    for (const a of document.querySelectorAll(`a[href="index.html#p=${s.id}"], a[href="#e=${s.id}"]`)) {
      const li = a.closest('li');
      if (!li || li.querySelector(':scope > .post-scheduled, :scope > .post-side > .post-scheduled')) continue;
      const side = li.querySelector(':scope > .post-side') ?? li;
      const title = a.getAttribute('aria-label') ?? a.textContent;
      const mark = el('span', { className: `post-scheduled${s.failed ? ' failed' : ''}`, textContent: scheduleMark(s, yearOf(info.now)) });
      const cancel = button(words('operations.sched.cancel'), async () => {
        const res = await call(`/pages/${s.id}/unschedule`, {});
        if (signedOut(res)) offerSignIn(refresh);
        await refresh();
      }, 'needs-publish', words('operations.sched.cancel-label', { title }));
      // After the page's state (下書き・公開中), before the row's other buttons.
      const meta = side.querySelector(':scope > .post-meta');
      if (meta) meta.after(mark, cancel);
      else side.prepend(mark, cancel);
    }
  }
}

/**
 * For admins (GET /api/cron answers them only): the way to the backups' page in the toolbar, and a
 * line at the top of the list while cron is not running (requirements R6, R7: setting up is not
 * over until cron has run once). Cron is the site's: from the live edition's editor it is read at the
 * root and its page is the root's; from a preparing or a past one's, none of it (`ping`, the screen's;
 * nav-core.mjs siteWaysOf, standalone-editions.md §2.4).
 */
export async function showOperations(ping = null) {
  const ways = siteWaysOf(ping, editionPageOf(location.pathname));
  if (ways === null) return;
  const status = await call('/cron', undefined, ways.api);
  if (status.ok !== true) return;
  const page = ways.page('operations.html');
  const link = el('a', { className: 'link needs-admin', href: page, textContent: words('nav.item.operations') });
  // A screen with the navigation on the left has the way in there (admin-nav.mjs); only the line below.
  const end = document.querySelector('.toolbar .group.end');
  if (end && !document.getElementById('admin-nav')) end.prepend(link);
  const cron = cronWords(status);
  if (cron.kind === 'ok') return;
  const never = cron.kind === 'never';
  const line = el('p', { className: `ops-banner ${cron.kind}` }, words(never ? 'operations.banner.never' : 'operations.banner.stale'), ' ', el('a', { href: page, textContent: words(never ? 'operations.banner.reg' : 'operations.banner.check') }));
  line.setAttribute('role', 'status');
  document.querySelector('main')?.prepend(line);
}

// ------------------------------------------------------------ cron's panel (operations.html, setup.html)

/**
 * Cron's state and the command to register, in `box`. With `untilRun`, it asks again every 20
 * seconds until cron has run once, and then says setting up is over (requirements R7). `heading`
 * is the level of the command's heading, one below the box's own.
 */
export async function cronPanel(box, { untilRun = false, heading = 'h3' } = {}) {
  const state = el('p', { className: 'ops-state' });
  state.setAttribute('role', 'status');
  const notes = el('ul', { className: 'ops-notes' });
  const code = el('code', { className: 'ops-command', id: 'cron-command' });
  const copy = button(words('operations.panel.copy'), async () => {
    try {
      await navigator.clipboard.writeText(code.textContent);
      copied.textContent = words('operations.panel.copied');
    } catch {
      getSelection()?.selectAllChildren(code);
      copied.textContent = words('operations.panel.copy-err');
    }
  }, '', words('operations.panel.copy-label'));
  const copied = el('span', { className: 'posts-hint' });
  copied.setAttribute('aria-live', 'polite');
  const check = button(words('operations.panel.check'), () => load());
  const commandBox = el('div', { className: 'ops-command-box' },
    el(heading, { textContent: words('operations.panel.cmd-title') }),
    el('p', { className: 'posts-hint', textContent: words('operations.panel.cmd-hint') }),
    el('div', { className: 'ops-command-row' }, code, copy),
    copied,
    notes,
  );
  box.append(state, commandBox, check);
  let timer = null;

  async function load() {
    const status = await call('/cron');
    if (status.ok !== true) {
      if (signedOut(status)) offerSignIn(load);
      state.textContent = said(status, words('operations.panel.load-err'));
      state.className = 'ops-state error';
      return status;
    }
    const cronState = cronWords(status);
    state.textContent = untilRun && cronState.kind !== 'never'
      ? words('operations.panel.setup-done', { state: cronState.text })
      : untilRun ? words('operations.panel.setup-wait') : cronState.text;
    state.className = `ops-state ${cronState.kind}`;
    code.textContent = status.command?.command ?? words('operations.panel.cmd-none');
    notes.replaceChildren(...[...cronState.notes, ...commandNotes(status.command)].map((t) => el('li', { textContent: t })));
    if (untilRun) {
      clearTimeout(timer);
      if (cronState.kind === 'never') timer = setTimeout(load, 20_000);
    }
    return status;
  }
  return { load, first: await load() };
}
