// The screens' parts for publishing at a set time, cron and the backups (docs/design/operations.md):
// the editor's 「日時を指定して公開」 and the line under its toolbar, the marks in the list of pages,
// the admins' way to the backups' page (with a line while cron is not running), and cron's panel
// (the backups' page and the setup page). Each asks the server first and shows nothing where the
// server has none of it (with router.php, or behind a front that does not relay these ways).

import { call, offerSignIn, said, signedOut } from './session.mjs';
import { commandNotes, cronWords, fieldValue, localLabel, nextHour, scheduleMark, scheduleRefusal, scheduleWords, zoneWords } from './operations-core.mjs';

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

// ------------------------------------------------------------ the editor (index.html)

/**
 * 「日時を指定して公開」 after 「公開」, and a line under the toolbar while the page waits for its
 * time. Writers do not see the button (.needs-publish); they see the line. `ready()` saves what is
 * written and says why it cannot be scheduled (or null); `revision()` is the draft's revision saved;
 * `status(text, tone, actions)` is the editor's line at the bottom. Returns { afterPublish } or
 * null where the server has no schedules.
 */
export async function scheduleInEditor({ pageId, revision, ready, status }) {
  let info = await call('/schedules');
  if (info.ok !== true) return null;
  const open = el('button', { type: 'button', id: 'schedule-open', className: 'needs-publish', textContent: '日時を指定して公開', title: 'いまの内容を、決めた日時に公開する' });
  open.addEventListener('click', () => openDialog());
  document.getElementById('publish')?.after(open);
  const bar = el('p', { className: 'schedule-bar', hidden: true });
  bar.setAttribute('aria-live', 'polite');
  document.querySelector('.toolbar')?.append(bar);
  const mine = () => info.schedules.find((s) => s.id === pageId) ?? null;

  async function reload() {
    const next = await call('/schedules');
    if (next.ok === true) info = next;
    draw();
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
    const words = scheduleWords({ ...s, newer: s.newer || s.revision < revision() }, yearOf(info.now));
    const key = `${s.id} ${s.revision} ${words.kind} ${words.text}`;
    if (key === drawn) return;
    drawn = key;
    bar.className = `schedule-bar ${words.kind}`;
    const actions = [];
    if (words.kind === 'newer') actions.push(button('いまの下書きで予約し直す', () => schedule(s.local), 'needs-publish'));
    if (words.kind === 'failed') actions.push(button('日時を指定し直す', () => openDialog(), 'needs-publish'));
    actions.push(button('予約を取り消す', cancel, 'needs-publish'));
    // When it does change, a button that had the focus hands it to the new one of the same name.
    const focused = bar.contains(document.activeElement) ? document.activeElement.textContent : null;
    bar.replaceChildren(el('strong', { textContent: '予約' }), ' ', words.text, ' ', ...actions);
    actions.find((b) => b.textContent === focused)?.focus();
  }

  async function cancel() {
    const res = await call(`/pages/${pageId}/unschedule`, {});
    if (signedOut(res)) offerSignIn(cancel);
    await reload();
    if (res.ok) status('予約を取り消しました。下書きはそのままです', 'ok');
    else status(scheduleRefusal(res) ?? said(res, '予約を取り消せませんでした。もう一度押してください'), res.reason === 'not-scheduled' ? '' : 'error');
  }

  // Saves first, then schedules the draft saved: null when done, else the words why not.
  async function schedule(at) {
    const why = await ready();
    if (why) return why;
    const res = await call(`/pages/${pageId}/schedule`, { revision: revision(), at });
    if (!res.ok) {
      if (signedOut(res)) offerSignIn();
      return scheduleRefusal(res) ?? said(res, '予約できませんでした。もう一度押してください');
    }
    await reload();
    status(`${localLabel(at, yearOf(info.now))} に公開する予約をしました。それまでの書き換えは、予約した内容に入りません`, 'ok', { label: '予約を取り消す', run: cancel });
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
    const ok = el('button', { type: 'submit', className: 'primary', textContent: '予約する' });
    const quit = el('button', { type: 'button', textContent: 'やめる' });
    quit.addEventListener('click', () => d.close());
    const notes = [el('p', { className: 'note', id: 'schedule-note', textContent: 'いまの内容（保存した下書き）を、この日時に公開します。あとで書き換えても、時刻に出るのは予約した内容です。サーバーが 5 分ごとに確かめるので、数分遅れることがあります。' })];
    if (info.cron && info.cron !== 'ok') notes.push(el('p', { className: 'note warn', textContent: 'いまサーバーの cron（自動の処理）が動いていないため、時刻を過ぎても、だれかが編集画面を開くまで公開されません。' }));
    form.append(
      el('h2', { id: 'schedule-title', textContent: '日時を指定して公開' }),
      el('label', { htmlFor: 'schedule-at', textContent: `公開する日時（${zoneWords(info.timeZone)}）` }),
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
        problem.textContent = '日付と時刻を入れてください。';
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

  // Each save changes the line in the header; the schedule's line follows it.
  const saveState = document.getElementById('save-state');
  if (saveState) new MutationObserver(draw).observe(saveState, { childList: true, characterData: true, subtree: true });
  draw();
  return {
    // Published by hand: a schedule of this draft or an older one has nothing left to do.
    async afterPublish() {
      const s = mine();
      if (s && !s.failed && s.revision <= revision()) {
        const res = await call(`/pages/${pageId}/unschedule`, {});
        await reload();
        if (res.ok) bar.hidden = true;
        return res.ok ? `${localLabel(s.local, yearOf(info.now))} の予約は、いま公開したので取り消しました` : null;
      }
      return null;
    },
  };
}

// ------------------------------------------------------------ the list of pages (posts.html)

/**
 * A mark with the time on each page waiting for it, with 「予約を取り消す」 (not for writers).
 * `refresh` reads the lists again after a cancel. Nothing where the server has no schedules.
 */
export async function markScheduled(refresh) {
  const info = await call('/schedules');
  if (info.ok !== true) return;
  for (const s of info.schedules) {
    for (const a of document.querySelectorAll(`a[href="index.html#p=${s.id}"]`)) {
      const li = a.closest('li');
      if (!li || li.querySelector(':scope > .post-scheduled, :scope > .post-side > .post-scheduled')) continue;
      const side = li.querySelector(':scope > .post-side') ?? li;
      const title = a.getAttribute('aria-label') ?? a.textContent;
      const mark = el('span', { className: `post-scheduled${s.failed ? ' failed' : ''}`, textContent: scheduleMark(s, yearOf(info.now)) });
      const cancel = button('予約を取り消す', async () => {
        const res = await call(`/pages/${s.id}/unschedule`, {});
        if (signedOut(res)) offerSignIn(refresh);
        await refresh();
      }, 'needs-publish', `「${title}」の予約を取り消す`);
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
 * over until cron has run once).
 */
export async function showOperations() {
  const status = await call('/cron');
  if (status.ok !== true) return;
  const link = el('a', { className: 'link needs-admin', href: 'operations.html', textContent: 'バックアップと cron' });
  const end = document.querySelector('.toolbar .group.end');
  if (end) end.prepend(link);
  const words = cronWords(status);
  if (words.kind === 'ok') return;
  const line = el('p', { className: `ops-banner ${words.kind}` }, words.kind === 'never' ? '設置が終わっていません。サーバーの cron がまだ一度も動いていません。' : 'サーバーの cron が止まっています。毎日のバックアップが取られていません。', ' ', el('a', { href: 'operations.html', textContent: words.kind === 'never' ? 'cron を登録する' : 'cron の状態を見る' }));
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
  const copy = button('コピー', async () => {
    try {
      await navigator.clipboard.writeText(code.textContent);
      copied.textContent = 'コピーしました。';
    } catch {
      getSelection()?.selectAllChildren(code);
      copied.textContent = 'コピーできませんでした。選んだコマンドを Ctrl+C でコピーしてください。';
    }
  }, '', 'コマンドをコピー');
  const copied = el('span', { className: 'posts-hint' });
  copied.setAttribute('aria-live', 'polite');
  const check = button('動いたか確かめる', () => load());
  const commandBox = el('div', { className: 'ops-command-box' },
    el(heading, { textContent: '登録するコマンド' }),
    el('p', { className: 'posts-hint', textContent: 'サーバーの管理画面の「cron」で、5 分ごと（*/5 * * * *）に次のコマンドを 1 件登録します。' }),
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
      state.textContent = said(status, 'cron の状態を読めませんでした。');
      state.className = 'ops-state error';
      return status;
    }
    const words = cronWords(status);
    state.textContent = untilRun && words.kind !== 'never' ? `${words.text} 設置が終わりました。` : untilRun ? '設置はまだ終わっていません。下のコマンドをサーバーの cron に登録してください。cron が最初に動いたことを、ここで確かめます（20 秒ごと）。' : words.text;
    state.className = `ops-state ${words.kind}`;
    code.textContent = status.command?.command ?? '（このサーバーでは分かりません）';
    notes.replaceChildren(...[...words.notes, ...commandNotes(status.command)].map((t) => el('li', { textContent: t })));
    if (untilRun) {
      clearTimeout(timer);
      if (words.kind === 'never') timer = setTimeout(load, 20_000);
    }
    return status;
  }
  return { load, first: await load() };
}
