// Requests to publish (docs/design/review.md), on the pages: in the list (posts.html) the requests
// waiting for an editor, each opened to see what changed and to publish or send it back, a writer's
// own requests, and a mark on each page's row; in the editor (index.html) a writer's button to ask
// and a line saying where the request is; the same button and line in the form of one thing of a
// data type (posts.html#e=…). Loaded with import() by posts.mjs and editor.mjs, so a front that does
// not pass this file (or review-core.mjs) leaves those pages as they were.
// Everything here is made by this file: posts.html and index.html are not changed for it (but for
// naming the group of words it reads, words/<language>/review.json, docs/design/admin-english.md).

import { askButton, askSearchNote, barWords, cleanText, countChanges, entryLines, entrySummary, foldDiff, incompleteWords, lineDiff, markOf, MAX_TEXT, offersAsk, ownToSee, rawHtmlWords, REFUSED, reviewsAnswered, settingsLines, waiting } from './review-core.mjs';
import { call, said } from './session.mjs';
import { addressShown, LANG_NAMES, shownLater } from './posts-core.mjs';
import { words, wordsLocale, wordsParts } from './words.mjs';

const clock = new Intl.DateTimeFormat(wordsLocale(), { month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit' });
const when = (at) => (typeof at === 'number' ? clock.format(at) : '');
const PART_NAMES = { 'part-header': words('review.part.header'), 'part-footer': words('review.part.footer') };

/** Whether the one signed in may publish; with no accounts here (behind a front), not known: yes. */
function canPublish() {
  const can = document.body.dataset.wgeCan;
  return can === undefined || can.split(' ').includes('publish');
}

// `thing`: of a thing of a data type, which is a データ, not a page, in the words.
const refusal = (res, fallback, thing = false) => (thing && res?.reason === 'deleted' ? words('review.refused.deleted-thing') : REFUSED[res?.reason] ?? said(res, fallback));
const NO_TITLE = words('review.no-title');

function el(tag, props = {}, ...children) {
  const node = Object.assign(document.createElement(tag), props);
  node.append(...children.filter((c) => c !== null && c !== undefined && c !== ''));
  return node;
}

function button(text, run, className = '') {
  const b = el('button', { type: 'button', className, textContent: text });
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

// A modal window, closed with Esc or its buttons, removed when closed.
function dialog(labelId) {
  const d = el('dialog', { className: 'review-dialog' });
  d.setAttribute('aria-labelledby', labelId);
  d.addEventListener('close', () => d.remove());
  document.body.append(d);
  return d;
}

// ------------------------------------------------------------------ the list (posts.html)

/**
 * @param {object} deps from posts.mjs
 * @param {(path: string, body?: object) => Promise<object>} deps.call the API
 * @param {() => Promise<boolean>} deps.refresh reads the lists again (and calls show again)
 * @param {(text: string, kind?: string, action?: object) => void} deps.status the line under the form
 * @param {object[]} [deps.types] the site's data types (GET /api/ping): a request of one of their
 *   things is named "<type>：<title>", opened in its form (#e=…) and shown field by field
 */
export function reviewList(deps) {
  let section = null;
  let rows = new Map();
  const types = new Map((deps.types ?? []).map((t) => [t.id, t]));
  // The things of the types (GET /api/pages' entries) by id, all of them for the titles of references.
  let things = new Map();
  let allThings = [];

  // The section above the lists: what waits for an editor, or a writer's own requests.
  function sectionFor() {
    if (section) return section;
    section = el('section', { id: 'reviews', className: 'reviews', hidden: true });
    section.setAttribute('aria-labelledby', 'reviews-title');
    document.getElementById('status').after(section);
    return section;
  }

  /** Draws the requests with the lists just drawn from `listed` (GET /api/pages). */
  async function show(listed) {
    const res = await deps.call('/reviews');
    for (const old of document.querySelectorAll('.post-review')) old.remove();
    if (!res.ok || !Array.isArray(res.reviews)) {
      if (section) section.hidden = true;
      return;
    }
    readThings(listed);
    const titles = titlesOf(listed);
    // Each page's and post's row, for the settings the window shows (settingsLines; parts have none).
    rows = new Map([...(listed?.pages ?? []), ...(listed?.sitePages ?? [])].map((p) => [p.id, p]));
    for (const review of res.reviews) markRow(review);
    const publisher = canPublish();
    const items = publisher ? waiting(res.reviews) : ownToSee(res.reviews);
    const box = sectionFor();
    box.hidden = items.length === 0;
    if (items.length === 0) return;
    const heading = el('h2', { id: 'reviews-title', textContent: publisher ? words('review.waiting.title', { count: items.length }) : words('review.own.title') });
    const list = el('ul', { className: 'post-list review-list' });
    for (const review of items) list.append(publisher ? waitingRow(review, titles) : ownRow(review, titles));
    const hint = el('p', {
      className: 'posts-hint',
      textContent: publisher
        ? words('review.waiting.hint')
        : words('review.own.hint'),
    });
    box.replaceChildren(heading, list, hint);
  }

  // The things of the declared types, as the list just read has them.
  function readThings(listed) {
    allThings = Array.isArray(listed?.entries) ? listed.entries : [];
    things = new Map(allThings.filter((e) => types.has(e.type)).map((e) => [e.id, e]));
  }

  function titlesOf(listed) {
    const titles = new Map();
    for (const p of [...(listed?.pages ?? []), ...(listed?.sitePages ?? [])]) titles.set(p.id, p.title || NO_TITLE);
    // A thing with its type's name, as its form and the mail name it (企画：合成の夕べ).
    for (const p of listed?.entries ?? []) titles.set(p.id, types.has(p.type) ? words('review.thing-title', { type: types.get(p.type).label, title: p.title || NO_TITLE }) : p.title || NO_TITLE);
    for (const p of listed?.parts ?? []) {
      const lang = /-([a-z]{2})$/.exec(p.id)?.[1];
      const base = lang ? p.id.slice(0, -3) : p.id;
      titles.set(p.id, lang ? words('review.part.in-lang', { name: PART_NAMES[base] ?? p.id, lang }) : PART_NAMES[base] ?? p.id);
    }
    return titles;
  }

  // Where a request's page is edited: a thing in its form in this list (#e=…), anything else in the editor.
  const hrefOf = (page) => (things.has(page) ? `#e=${page}` : `index.html#p=${page}`);

  // A mark beside the page's state in its row (and in its translation's row), and in a thing's.
  function markRow(review) {
    const mark = markOf(review);
    if (!mark) return;
    for (const a of document.querySelectorAll(`#posts .post-list:not(.review-list) a[href="${hrefOf(review.page)}"]`)) {
      const li = a.closest('li');
      const side = li?.querySelector(':scope > .post-side') ?? li;
      const after = side?.querySelector(':scope > .post-meta');
      const span = el('span', { className: `post-review review-${mark.tone}`, textContent: mark.text });
      if (after) after.after(span);
      else side?.append(span);
    }
  }

  function titleLink(review, titles) {
    return el('a', { href: hrefOf(review.page), textContent: titles.get(review.page) ?? review.page });
  }

  function waitingRow(review, titles) {
    const title = titles.get(review.page) ?? review.page;
    const look = button(words('review.look'), () => openReview(review, title), 'primary');
    look.setAttribute('aria-label', words('review.look-label', { title }));
    // One's own may be taken back here too (behind a front, where a writer's role is not known).
    const back = review.mine ? button(words('review.withdraw'), () => withdraw(review, title)) : null;
    back?.setAttribute('aria-label', words('review.withdraw-label', { title }));
    const side = el('span', { className: 'post-side' },
      el('span', { className: 'post-meta', textContent: words('review.who-when', { who: whoOf(review.by), when: when(review.at) }) }),
      review.changed ? el('span', { className: 'post-stale', textContent: words('review.changed-mark') }) : null,
      look,
      back);
    const li = el('li', {}, titleLink(review, titles), side);
    if (review.note) li.append(el('p', { className: 'review-note', textContent: words('review.note', { note: review.note }) }));
    return li;
  }

  function ownRow(review, titles) {
    const title = titles.get(review.page) ?? review.page;
    const mark = markOf(review);
    const side = el('span', { className: 'post-side' }, el('span', { className: `post-review review-${mark.tone}`, textContent: mark.text }));
    const li = el('li', {}, titleLink(review, titles), side);
    if (review.state === 'open') {
      side.prepend(el('span', { className: 'post-meta', textContent: words('review.asked-at', { when: when(review.at) }) }));
      const back = button(words('review.withdraw'), () => withdraw(review, title));
      back.setAttribute('aria-label', words('review.withdraw-label', { title }));
      side.append(back);
    } else {
      li.append(el('p', { className: 'review-note review-reason', textContent: words('review.rejected-line', { who: whoOf(review.decidedBy), when: when(review.decidedAt), reason: review.reason }) }));
    }
    return li;
  }

  async function withdraw(review, title) {
    const res = await deps.call(`/pages/${review.page}/withdraw`, { request: review.id });
    await deps.refresh();
    deps.status(res.ok ? words('review.withdrawn-title', { title }) : refusal(res, words('review.withdraw-failed'), things.has(review.page)), res.ok ? '' : 'error');
  }

  // The request opened: who and why, what changed against the version on the site, and the answers.
  async function openReview(review, title) {
    // A thing of a data type is shown field by field, not as the lines of its content (review.md §5).
    const thing = things.get(review.page) ?? null;
    const type = thing ? types.get(thing.type) : null;
    const d = dialog('review-title');
    const problem = el('p', { className: 'posts-status error' });
    problem.setAttribute('role', 'status');
    // The page's settings, from the list as it was read, then as they are now (below).
    const settingsBox = el('div', { className: 'review-settings-box' }, ...settingsOf(review));
    const diffBox = el('div', { className: type ? 'review-fields' : 'review-diff', textContent: words('review.loading') });
    diffBox.setAttribute('role', 'region');
    diffBox.setAttribute('aria-label', words('review.changes'));
    diffBox.tabIndex = 0;
    // A thing's form is in this list: the window closes as it opens (a page's editor is another page).
    const openLink = el('a', { href: hrefOf(review.page), textContent: words('review.open-editor') });
    if (type) openLink.addEventListener('click', () => d.close());
    const publish = el('button', { type: 'button', className: 'primary', textContent: words('review.publish') });
    const reasonId = `review-reason-${review.id}`;
    const reason = el('input', { id: reasonId, maxLength: MAX_TEXT, autocomplete: 'off' });
    const reject = el('button', { type: 'button', textContent: words('review.reject') });
    const close = el('button', { type: 'button', textContent: words('common.close') });
    close.addEventListener('click', () => d.close());
    d.append(...[
      el('h2', { id: 'review-title', textContent: words('review.dialog.title', { title }) }),
      el('p', { className: 'review-who', textContent: words('review.who-asked-at', { who: whoOf(review.by), when: when(review.at) }) }),
      review.note ? el('p', { className: 'review-note', textContent: words('review.note', { note: review.note }) }) : null,
      review.changed ? el('p', { className: 'review-warn', textContent: REFUSED.changed }) : null,
      // Html of the version asked for that goes out as written (rendering.md §7.23.5): only admins allow it.
      Number.isInteger(review.rawHtml) && review.rawHtml > 0 ? el('p', { className: 'review-warn', textContent: rawHtmlWords(review.rawHtml) }) : null,
      settingsBox,
      el('h3', { textContent: words(review.live === null ? 'review.first' : 'review.diff') }),
      diffBox,
      el('p', { className: 'review-open' }, ...(review.changed ? wordsParts('review.open-draft', { link: openLink }) : [openLink])),
      el('div', { className: 'review-answer' }, publish),
      el('div', { className: 'review-reject' }, el('label', { htmlFor: reasonId, textContent: words('review.reason') }), reason, reject),
      problem,
      el('div', { className: 'signin-buttons' }, close),
    ].filter(Boolean));
    publish.disabled = review.changed;
    d.showModal();
    (review.changed ? reason : publish).focus();

    publish.addEventListener('click', async () => {
      publish.disabled = true;
      const res = await deps.call(`/pages/${review.page}/publish`, { revision: review.revision, request: review.id });
      if (!res.ok) {
        // A thing's field made required after it was asked for (review.md §4.7): named, as its form names it.
        const missing = res.reason === 'incomplete' && type ? type.fields.find((f) => f.name === res.field) : null;
        problem.textContent = missing ? incompleteWords(missing.label) : refusal(res, words('review.publish-failed'), type !== null);
        publish.disabled = res.reason !== 'network' && res.reason !== 'blocked';
        await deps.refresh();
        return;
      }
      d.close();
      await deps.refresh();
      // The site may show it only some minutes later (a cache in front, requirements §3.3).
      deps.status(shownLater(words('review.published', { title })), 'ok', { label: words('review.undo'), run: () => undoPublish(review.page, title, res.version.id) });
    });
    const send = async () => {
      const text = cleanText(reason.value, true);
      if (text === null) {
        problem.textContent = words('review.reason-needed', { max: MAX_TEXT });
        reason.focus();
        return;
      }
      reject.disabled = true;
      const res = await deps.call(`/pages/${review.page}/reject`, { request: review.id, reason: text });
      reject.disabled = false;
      if (!res.ok) {
        problem.textContent = refusal(res, words('review.reject-failed'), type !== null);
        await deps.refresh();
        return;
      }
      d.close();
      await deps.refresh();
      deps.status(words('review.rejected', { title }), 'ok');
    };
    reject.addEventListener('click', send);
    reason.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' && !e.isComposing) {
        e.preventDefault();
        send();
      }
    });

    const [asked, live, listed] = await Promise.all([
      deps.call(`/pages/${review.page}/versions/${review.version}`),
      review.live === null ? null : deps.call(`/pages/${review.page}/versions/${review.live}`),
      deps.call('/pages'),
    ]);
    // The settings as they are now, not as the list was read: saving them does not move the draft on, so
    // one changed after the request is neither "changed since" nor refused when published (review.md §5).
    if (listed?.ok) {
      for (const p of [...(listed.pages ?? []), ...(listed.sitePages ?? [])]) rows.set(p.id, p);
      settingsBox.replaceChildren(...settingsOf(review));
      // The titles the references point to, as they are now.
      if (Array.isArray(listed.entries)) allThings = listed.entries;
    }
    if (!asked.ok || (live && !live.ok)) {
      diffBox.textContent = said(asked.ok ? live : asked, words('review.load-failed'));
      return;
    }
    if (type) drawFields(diffBox, type, live ? live.source : null, asked.source);
    else drawDiff(diffBox, lineDiff(live ? live.source : '', asked.source), live === null);
  }

  // A thing's fields as asked for, each changed one marked in words beside its value (review-core.mjs
  // entryLines), in the same list as a page's settings.
  function drawFields(box, type, liveSource, askedSource) {
    const refTitle = (to, key) => {
      const target = allThings.find((e) => e.type === to && e.key === key);
      return target ? target.title || NO_TITLE : null;
    };
    const lines = entryLines(type, liveSource, askedSource, { langName: (lang) => LANG_NAMES[lang] ?? lang, refTitle });
    const summary = entrySummary(lines, liveSource === null);
    const list = el('dl', { className: 'review-settings' });
    for (const line of lines) {
      list.append(
        el('dt', { textContent: line.label }),
        el('dd', { className: line.tone ? `review-${line.tone}` : '' },
          el('span', { className: 'review-value', textContent: line.value }),
          line.image ? el('img', { className: 'review-image', src: line.image, alt: '' }) : null,
          line.note ? el('span', { className: 'review-setting-note', textContent: line.note }) : null),
      );
    }
    box.replaceChildren(...[summary ? el('p', { className: 'review-summary', textContent: summary }) : null, list].filter(Boolean));
  }

  // The page's settings that go out with it (review.md §5): its title, address, description, title for
  // search results and whether search engines show it; what differs from the site, and "not shown", said
  // in words beside the value. Nothing for a page not in the lists (a part, the page for addresses not found).
  function settingsOf(review) {
    const lines = settingsLines(rows.get(review.page), { first: review.live === null, address: (path) => addressShown(path) });
    if (lines.length === 0) return [];
    const list = el('dl', { className: 'review-settings' });
    for (const line of lines) {
      list.append(
        el('dt', { textContent: line.label }),
        el('dd', { className: line.tone ? `review-${line.tone}` : '' }, el('span', { textContent: line.value }), line.note ? el('span', { className: 'review-setting-note', textContent: line.note }) : null),
      );
    }
    return [el('h3', { textContent: words(review.live === null ? 'review.settings.first' : 'review.settings.title') }), list];
  }

  async function undoPublish(page, title, versionId) {
    // A thing's form has no history to restore from.
    const thing = things.has(page);
    const res = await deps.call(`/pages/${page}/undo-publish`, { versionId });
    await deps.refresh();
    deps.status(res.ok ? shownLater(words('review.undone', { title })) : said(res, words(thing ? 'review.undo-failed-thing' : 'review.undo-failed')), res.ok ? '' : 'error');
  }

  return { show };
}

const whoOf = (name) => (name ? name : words('review.no-name'));

// The lines, with a mark and words for what changed (not by colour alone), and the unchanged lines
// far from a change folded behind a button.
function drawDiff(box, lines, whole) {
  const { del, add } = countChanges(lines);
  const summary = el('p', { className: 'review-summary', textContent: whole ? words('review.diff.lines', { count: add }) : del + add === 0 ? words('review.no-change') : words('review.diff.summary', { del, add }) });
  const body = el('div', { className: 'review-lines' });
  const line = (l) => {
    const row = el('div', { className: `review-line review-${l.kind}` });
    const sign = { same: ' ', del: '−', add: '+' }[l.kind];
    const label = { same: '', del: words('review.line.del'), add: words('review.line.add') }[l.kind];
    const mark = el('span', { className: 'review-sign', textContent: whole ? ' ' : sign });
    mark.setAttribute('aria-hidden', 'true');
    row.append(mark);
    if (!whole && label) row.append(el('span', { className: 'sr-only', textContent: label }));
    row.append(el('span', { className: 'review-text', textContent: l.text === '' ? ' ' : l.text }));
    return row;
  };
  for (const item of whole ? lines : foldDiff(lines)) {
    if (item.kind !== 'fold') {
      body.append(line(item));
      continue;
    }
    const more = el('button', { type: 'button', className: 'review-fold', textContent: words('review.fold', { count: item.lines.length }) });
    more.addEventListener('click', () => {
      more.replaceWith(...item.lines.map(line));
    });
    body.append(more);
  }
  box.replaceChildren(summary, body);
}

// ------------------------------------------------------------------ the editor (index.html)

/**
 * @param {object} deps from editor.mjs
 * @param {string} deps.pageId the page open
 * @param {(message: string, tone?: string, actions?: object[]) => void} deps.status the status bar
 * @param {() => Promise<number|null>} deps.ready saves what is written; the draft's revision, or null (said why)
 * @param {() => string} deps.source the source in the editor now
 * @param {() => ({noindex: boolean, seoTitle?: string}|null)} [deps.search] the page's two for search engines, as its panel has them
 */
export async function editorReview(deps) {
  let review = null;
  let askedSource = null;
  // Whether the server answers requests: behind a front that does not relay their ways (review.md §6),
  // neither the button nor the offer after a refused publish shows, as before requests.
  let answered = false;
  const ask = el('button', { type: 'button', className: 'primary review-ask', textContent: words('review.ask.button') });
  ask.title = words('review.ask.title-attr');
  ask.addEventListener('click', () => openAsk());
  document.getElementById('publish')?.after(ask);
  const bar = el('p', { className: 'review-bar', hidden: true });
  bar.setAttribute('role', 'status');
  // A line of its own at the end of the toolbar, after the name and 「ログアウト」.
  document.querySelector('.toolbar')?.append(bar);

  // The page's latest request, and the version it asked for (to tell whether the draft moved on).
  async function read() {
    const res = await call('/reviews');
    answered = reviewsAnswered(res);
    review = answered ? res.reviews.find((r) => r.page === deps.pageId) ?? null : null;
    askedSource = null;
    if (review?.state === 'open') {
      const asked = await call(`/pages/${deps.pageId}/versions/${review.version}`);
      askedSource = asked.ok ? asked.source : null;
    }
    draw();
  }

  function draw() {
    if (review?.state === 'open' && askedSource !== null) review.changed = deps.source() !== askedSource;
    const label = askButton(review);
    ask.textContent = label.text;
    ask.disabled = label.disabled;
    ask.hidden = !answered;
    // One's own request is told as the writer's, also where the role is not known (behind a front).
    const line = barWords(review, { canPublish: canPublish(), when });
    bar.hidden = line === null;
    if (!line) return;
    bar.className = `review-bar review-${line.tone}`;
    bar.replaceChildren(line.text);
    if (review.state === 'open' && review.mine) bar.append(' ', button(words('review.ask.withdraw'), withdraw));
    if (review.state === 'open' && canPublish() && !review.mine) bar.append(' ', el('a', { href: 'posts.html', textContent: words('review.ask.see-list') }));
  }

  async function withdraw() {
    const res = await call(`/pages/${deps.pageId}/withdraw`, { request: review.id });
    await read();
    if (res.ok) deps.status(words('review.editor.withdrawn'), 'ok');
    else deps.status(refusal(res, words('review.editor.withdraw-failed')), 'error');
  }

  // Asks what to say with it, then saves what is written and asks for that.
  function openAsk() {
    const d = dialog('review-ask-title');
    const form = el('form', { method: 'dialog' });
    const note = el('input', { id: 'review-ask-note', maxLength: MAX_TEXT, autocomplete: 'off', value: review?.state === 'open' && review.mine ? review.note : '' });
    const problem = el('p', { className: 'posts-status error' });
    problem.setAttribute('role', 'status');
    const send = el('button', { type: 'submit', className: 'primary', textContent: words('review.ask.send') });
    const cancel = el('button', { type: 'button', textContent: words('common.cancel') });
    cancel.addEventListener('click', () => d.close());
    // The two for search engines, where set: the editor sees them in the window that publishes it too.
    const search = askSearchNote(deps.search?.() ?? null);
    form.append(...[
      el('h2', { id: 'review-ask-title', textContent: words('review.ask.title') }),
      el('p', { textContent: words('review.ask.text') }),
      search ? el('p', { className: 'review-search', textContent: search }) : null,
      el('label', { htmlFor: 'review-ask-note', textContent: words('review.ask.note') }),
      note,
      problem,
      el('div', { className: 'signin-buttons' }, send, cancel),
    ].filter(Boolean));
    d.append(form);
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const text = cleanText(note.value);
      if (text === null) {
        problem.textContent = words('review.ask.note-too-long', { max: MAX_TEXT });
        note.focus();
        return;
      }
      send.disabled = true;
      const revision = await deps.ready();
      if (revision === null) {
        d.close();
        return;
      }
      const res = await call(`/pages/${deps.pageId}/request`, { revision, note: text });
      send.disabled = false;
      if (!res.ok) {
        problem.textContent = refusal(res, words('review.ask.failed'));
        return;
      }
      d.close();
      deps.status(words('review.editor.sent'), 'ok');
      await read();
    });
    d.showModal();
    note.focus();
  }

  await read();
  return {
    /** After a save: whether the draft is still what was asked for. */
    saved: () => draw(),
    /** After a publish: the request may be answered now. */
    published: () => read(),
    /** Publishing was refused (a front that lets this person edit only): offer to ask instead. */
    refused(res) {
      if (!offersAsk(res, answered)) return;
      deps.status(said(res, words('review.editor.no-right')), 'error', [{ label: words('review.ask.title'), run: openAsk }]);
    },
  };
}

// ------------------------------------------------------------------ a thing's form (posts.html#e=…)

/**
 * The writer's button and the line about the request in the form of one thing of a data type (data.md
 * §5, review.md §5), as the editor has them: made once, beside the form's 「公開」, and shown for the
 * thing the form holds. entries.mjs gives the thing with show(), and says when it saved and published it.
 *
 * @param {object} deps from posts.mjs
 * @param {(path: string, body?: object) => Promise<object>} deps.call the API
 */
export function entryReview(deps) {
  // The thing the form holds, as entries.mjs gives it: { id, source() (its draft as saved), ready() (saves
  // what is written and checks it: the draft's revision, null when it may not be asked for, said under
  // the form, or { missing } for a required field empty), status(text, tone, action) (the line under the
  // form), missing(name) (a required field empty, named there and focused) }; null while none is held.
  let shown = null;
  let showing = 0;
  let review = null;
  let askedSource = null;
  // Whether the server answers requests: behind a front that does not relay their ways (review.md §6),
  // neither the button nor the offer after a refused publish shows, as in the editor.
  let answered = false;
  const ask = el('button', { type: 'button', className: 'primary review-ask', textContent: words('review.ask.button'), hidden: true });
  ask.title = words('review.ask.title-attr');
  ask.addEventListener('click', () => openAsk());
  document.getElementById('entry-publish')?.after(ask);
  const bar = el('p', { className: 'review-bar', hidden: true });
  bar.setAttribute('role', 'status');
  // A line of its own under the form's buttons.
  document.getElementById('entry-actions')?.append(bar);

  // The thing's latest request, and the version it asked for (to tell whether the draft moved on).
  // Nothing is kept of an answer read for a thing no longer shown.
  async function read(ticket = showing) {
    const thing = shown;
    if (thing === null) return;
    const res = await deps.call('/reviews');
    if (ticket !== showing) return;
    const found = reviewsAnswered(res) ? res.reviews.find((r) => r.page === thing.id) ?? null : null;
    let source = null;
    if (found?.state === 'open') {
      const asked = await deps.call(`/pages/${thing.id}/versions/${found.version}`);
      if (ticket !== showing) return;
      source = asked.ok ? asked.source : null;
    }
    answered = reviewsAnswered(res);
    review = found;
    askedSource = source;
    draw();
  }

  function draw() {
    if (shown === null) {
      ask.hidden = true;
      bar.hidden = true;
      return;
    }
    if (review?.state === 'open' && askedSource !== null) review.changed = shown.source() !== askedSource;
    const label = askButton(review);
    ask.textContent = label.text;
    ask.disabled = label.disabled;
    ask.hidden = !answered;
    // One's own request is told as the writer's, also where the role is not known (behind a front).
    const line = barWords(review, { canPublish: canPublish(), when });
    bar.hidden = line === null;
    if (!line) return;
    bar.className = `review-bar review-${line.tone}`;
    bar.replaceChildren(line.text);
    if (review.state === 'open' && review.mine) bar.append(' ', button(words('review.ask.withdraw'), withdraw));
    // The list is this page without the thing's form.
    if (review.state === 'open' && canPublish() && !review.mine) bar.append(' ', el('a', { href: 'posts.html', textContent: words('review.ask.see-list') }));
  }

  async function withdraw() {
    const thing = shown;
    const res = await deps.call(`/pages/${thing.id}/withdraw`, { request: review.id });
    if (thing !== shown) return;
    await read();
    if (thing !== shown) return;
    thing.status(res.ok ? words('review.withdrawn') : refusal(res, words('review.withdraw-failed'), true), res.ok ? 'ok' : 'error');
  }

  // Asks what to say with it, then saves what is written, checks the fields 「公開」 needs, and asks for that.
  function openAsk() {
    const thing = shown;
    if (thing === null) return;
    const d = dialog('review-ask-title');
    const form = el('form', { method: 'dialog' });
    const note = el('input', { id: 'review-ask-note', maxLength: MAX_TEXT, autocomplete: 'off', value: review?.state === 'open' && review.mine ? review.note : '' });
    const problem = el('p', { className: 'posts-status error' });
    problem.setAttribute('role', 'status');
    const send = el('button', { type: 'submit', className: 'primary', textContent: words('review.ask.send') });
    const cancel = el('button', { type: 'button', textContent: words('common.cancel') });
    cancel.addEventListener('click', () => d.close());
    form.append(
      el('h2', { id: 'review-ask-title', textContent: words('review.ask.title') }),
      el('p', { textContent: words('review.ask.text') }),
      el('label', { htmlFor: 'review-ask-note', textContent: words('review.ask.note') }),
      note,
      problem,
      el('div', { className: 'signin-buttons' }, send, cancel),
    );
    d.append(form);
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const text = cleanText(note.value);
      if (text === null) {
        problem.textContent = words('review.ask.note-too-long', { max: MAX_TEXT });
        note.focus();
        return;
      }
      send.disabled = true;
      // Why not, where it may not be asked for, is said under the form, by the field to write in. That field
      // is focused once the window is closed: behind the open window it cannot take the focus, and closing
      // gives the focus back to the button.
      const revision = await thing.ready();
      if (revision === null || thing !== shown) {
        d.close();
        return;
      }
      if (typeof revision === 'object') {
        d.close();
        thing.missing(revision.missing);
        return;
      }
      const res = await deps.call(`/pages/${thing.id}/request`, { revision, note: text });
      send.disabled = false;
      if (thing !== shown) {
        d.close();
        return;
      }
      if (!res.ok && res.reason === 'incomplete') {
        d.close();
        thing.missing(res.field);
        return;
      }
      if (!res.ok) {
        problem.textContent = refusal(res, words('review.ask.failed'), true);
        return;
      }
      d.close();
      thing.status(words('review.ask.sent'), 'ok');
      await read();
    });
    d.showModal();
    note.focus();
  }

  return {
    /** The thing the form now holds, or null (none, or another being read). */
    async show(thing) {
      const ticket = ++showing;
      shown = thing;
      review = null;
      askedSource = null;
      draw();
      if (thing !== null) await read(ticket);
    },
    /** After a save: whether the draft is still what was asked for. */
    saved: () => draw(),
    /** After a publish: the request may be answered now. */
    published: () => read(),
    /** Publishing was refused (a front that lets this person edit only): offer to ask instead. */
    refused(res) {
      const thing = shown;
      if (thing === null || !offersAsk(res, answered)) return;
      thing.status(said(res, words('review.no-right')), 'error', { label: words('review.ask.title'), run: () => openAsk() });
    },
  };
}
