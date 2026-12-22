// 「テンプレートからサイトを作成」 in the list of a site's pages (docs/design/patterns.md §3): choose the kind of
// business, see what would be made and what is left as it is, and make the pages, header and footer as
// drafts with the list's own API (load; draft only for what nobody has written in). Nothing is
// published. What is made is starter-core.mjs; posts.mjs gives the lists each time it reads them.

import { almostEmpty, footerSource, formsCanSend, headerSource, KINDS, kindWords, linksOf, MAKE_ORDER, pageSource, partNoun, planStarter, startable, untouchedSources } from './starter-core.mjs';
import { addressShown, FOOTER, HEADER, pageIdFor, siteZone, today } from './posts-core.mjs';
import { words } from './words.mjs';

const ACTION_WORDS = { create: words('starter.action.create'), replace: words('starter.action.replace'), skip: words('starter.action.skip') };
// What became of each: made, put in place of a first source, left as it was, or not made for an error.
const OUTCOME_WORDS = { made: words('starter.outcome.made'), replaced: words('starter.outcome.replaced'), kept: words('starter.outcome.kept'), failed: words('starter.outcome.failed') };

function el(tag, props = {}, children = []) {
  const node = Object.assign(document.createElement(tag), props);
  node.append(...children);
  return node;
}

/**
 * The panel, or null where a site is not started here (a blog alone, a site whose main language is not
 * Japanese). `deps`: call (the list's API), refresh (reads the lists again), ping, taken (ids in use).
 */
export function starterPanel({ call, refresh, ping, taken }) {
  if (!startable(ping)) return null;
  const siteName = typeof ping.siteName === 'string' ? ping.siteName : '';
  const base = { siteName, forms: formsCanSend(ping), blog: ping.blog === true, year: today(new Date(), siteZone(ping)).slice(0, 4) };
  let listed = null;
  // Once made here, the panel stays where it is and open with what was made, until the list is opened again.
  let ran = false;
  let busy = false;

  const summary = el('summary', {}, [el('span', { className: 'starter-title', textContent: words('starter.heading') })]);
  const intro = el('p', { className: 'posts-hint', textContent: words('starter.intro') });
  const kinds = el('fieldset', { className: 'starter-kinds' }, [el('legend', { textContent: words('starter.kind.legend') })]);
  for (const [i, kind] of KINDS.entries()) {
    const shown = kindWords(kind.id);
    const radio = el('input', { type: 'radio', name: 'starter-kind', value: kind.id, checked: i === 0 });
    radio.addEventListener('change', drawPlan);
    kinds.append(el('label', { className: 'starter-kind' }, [radio, el('span', {}, [el('strong', { textContent: shown.label }), el('span', { className: 'starter-kind-hint', textContent: shown.hint })])]));
  }
  const planTitle = el('h3', { id: 'starter-plan-title', textContent: words('starter.plan.heading') });
  const plan = el('ul', { className: 'starter-plan' });
  plan.setAttribute('aria-labelledby', 'starter-plan-title');
  const make = el('button', { type: 'button', className: 'primary', textContent: words('starter.make') });
  const line = el('p', { className: 'posts-status starter-status', role: 'status' });
  line.setAttribute('aria-live', 'polite');
  const resultTitle = el('h3', { textContent: words('starter.result.heading'), tabIndex: -1 });
  const results = el('ul', { className: 'starter-plan' });
  const next = el('ol', { className: 'starter-next' }, [
    el('li', { textContent: words('starter.next.header') }),
    el('li', { textContent: words('starter.next.footer') }),
    el('li', { textContent: words('starter.next.pages') }),
    el('li', { textContent: words('starter.next.menu') }),
  ]);
  const result = el('div', { className: 'starter-result', hidden: true }, [resultTitle, results, el('p', { className: 'posts-hint', textContent: words('starter.next.heading') }), next]);
  const panel = el('details', { className: 'starter', id: 'starter' }, [summary, el('div', { className: 'starter-body' }, [intro, kinds, planTitle, plan, el('div', { className: 'starter-actions' }, [make]), line, result])]);
  make.addEventListener('click', run);

  const kindChosen = () => kinds.querySelector('input:checked')?.value ?? KINDS[0].id;
  // The addresses as the list's rows have them (/about.html): the site's own address is long in an edition.
  const where = (step) => (step.kind === 'part' ? words('starter.where.every-page') : addressShown(step.path));

  // Open and first in the list while the site is all but empty; closed after the common parts otherwise.
  function place(prominent) {
    const list = document.getElementById('posts');
    const before = prominent ? (document.getElementById('list-controls') ?? document.getElementById('status')) : document.getElementById('trash');
    if (before && before.parentNode === list) list.insertBefore(panel, before);
    else list.append(panel);
    panel.classList.toggle('prominent', prominent);
    panel.open = prominent;
  }

  // `outcome`: what is planned or was done (a name of ACTION_WORDS or OUTCOME_WORDS), `shown` its word.
  function stepRow(step, outcome, shown, reason, id = null) {
    const li = el('li', { className: `starter-step ${outcome}` });
    const name = id ? el('a', { href: `index.html#p=${id}`, textContent: step.title }) : el('span', { className: 'starter-step-title', textContent: step.title });
    li.append(el('span', { className: 'starter-step-name' }, [name, el('code', { className: 'post-path', textContent: where(step) })]));
    li.append(el('span', { className: 'starter-step-action', textContent: shown }));
    if (reason) li.append(el('span', { className: 'starter-step-reason', textContent: reason }));
    return li;
  }

  function drawPlan() {
    if (!listed) return;
    const steps = planStarter(kindChosen(), listed);
    plan.replaceChildren(...steps.map((s) => stepRow(s, s.action, ACTION_WORDS[s.action], s.reason)));
    const none = steps.every((s) => s.action === 'skip');
    make.disabled = busy || none;
    // After making, the line keeps what was made.
    if (ran || busy) return;
    line.textContent = none ? words('starter.plan.none') : '';
  }

  // ------------------------------------------------------------------ making

  const said = (res, fallback) => (typeof res?.message === 'string' && res.message ? res.message : fallback);

  // A page at its path. The id comes from the path; "exists" (made a moment ago by someone) takes the next.
  async function makePage(step, ctx, ids) {
    let source = pageSource(ctx, step);
    let id = pageIdFor(step.path, ids);
    const load = () => call(`/pages/${id}/load`, { initialSource: source, meta: { title: step.title, path: step.path } });
    let res = await load();
    if (!res.ok && res.reason === 'exists') {
      ids.add(id);
      id = pageIdFor(step.path, ids);
      res = await load();
    }
    // Where a contact form is not kept (behind a front, forms.md §8): the page with the phone and e-mail.
    if (!res.ok && res.reason === 'form-closed' && ctx.forms) {
      source = pageSource({ ...ctx, forms: false }, step);
      res = await load();
    }
    if (res.ok) {
      ids.add(id);
      return res.draft?.source === source ? { outcome: 'made', id } : { outcome: 'kept', reason: words('starter.kept.made-elsewhere'), id };
    }
    if (res.reason === 'path-taken') return { outcome: 'kept', reason: words('starter.kept.in-trash') };
    return { outcome: 'failed', reason: said(res, words('starter.failed.server')), failed: true };
  }

  // The top page, header or footer: made when it is not there; put in place of the first source the
  // editor gave it when nobody has written in it (checked here, on the draft itself), else left.
  // `there`: listed as there before (the plan's "replace"), so the same source back is not one made now.
  async function makeOrReplace(id, source, there) {
    const part = partNoun(id);
    const res = await call(`/pages/${id}/load`, { initialSource: source });
    if (!res.ok) return { outcome: 'failed', reason: said(res, words('starter.failed.server')), failed: true };
    if (res.draft?.source === source) return there ? { outcome: 'kept', reason: words('starter.kept.as-made', { part }), id } : { outcome: 'made', id };
    if (res.published || !untouchedSources(siteName)[id]?.includes(res.draft?.source)) return { outcome: 'kept', reason: words('starter.kept.written', { part }), id };
    const saved = await call(`/pages/${id}/draft`, { source, baseRevision: res.draft.revision });
    if (saved.ok) return { outcome: 'replaced', id };
    if (saved.reason === 'conflict') return { outcome: 'kept', reason: words('starter.kept.edited-elsewhere', { part }), id };
    return { outcome: 'failed', reason: said(saved, words('starter.failed.server')), failed: true };
  }

  // Whatever happens on the way, the button can be pressed again afterwards (it makes what is left).
  async function run() {
    if (busy) return;
    busy = true;
    make.disabled = true;
    line.textContent = words('starter.running');
    let problem = null;
    try {
      problem = await making();
    } catch {
      problem = words('starter.failed.stopped');
    } finally {
      busy = false;
      drawPlan();
      if (problem) line.textContent = problem;
    }
  }

  // Makes the kind chosen; the words to show when it could not start, else null.
  async function making() {
    const kind = kindChosen();
    // Read again: another person may have made pages since the list was drawn.
    const fresh = await call('/pages');
    if (!fresh.ok) return said(fresh, words('starter.failed.unread'));
    const steps = planStarter(kind, fresh);
    const byKey = Object.fromEntries(steps.map((s) => [s.key, s]));
    const ids = new Set(taken());
    // A page there already is linked to; one made here is linked to by those made after it.
    const available = new Set(steps.filter((s) => s.kind === 'page' && s.action === 'skip').map((s) => s.key));
    const done = [];
    const pages = Array.isArray(fresh.sitePages) ? fresh.sitePages : fresh.pages ?? [];
    for (const key of MAKE_ORDER) {
      const step = byKey[key];
      if (step.action === 'skip') {
        const there = key === 'top' ? 'top' : pages.find((p) => p.path === step.path || p.livePath === step.path)?.id;
        done.push([step, 'kept', step.reason, there]);
        continue;
      }
      const ctx = { ...base, kind, links: linksOf(kind, available) };
      const r = key === 'top' ? await makeOrReplace('top', pageSource(ctx, step), step.action === 'replace') : await makePage(step, ctx, ids);
      // Made, or there already: the pages after it link to it.
      if (r.id && !r.failed) available.add(key);
      done.push([step, r.outcome, r.reason ?? '', r.id]);
    }
    const ctx = { ...base, kind, links: linksOf(kind, available) };
    for (const [id, source] of [[HEADER, headerSource(ctx)], [FOOTER, footerSource(ctx)]]) {
      const step = byKey[id];
      if (step.action === 'skip') {
        done.push([step, 'kept', words('starter.reason.add-links', { reason: step.reason, part: partNoun(id) }), id]);
        continue;
      }
      const r = await makeOrReplace(id, source, step.action === 'replace');
      done.push([step, r.outcome, r.reason ?? '', r.id]);
    }
    ran = true;
    // What is shown above the button now is what pressing it again would do, not what was just made.
    planTitle.textContent = words('starter.plan.again');
    results.replaceChildren(...done.map(([step, outcome, reason, id]) => stepRow(step, outcome, OUTCOME_WORDS[outcome], reason, id)));
    result.hidden = false;
    const made = done.filter(([, o]) => o === 'made' || o === 'replaced').length;
    const failed = done.some(([, o]) => o === 'failed');
    line.textContent = failed ? words('starter.result.some', { count: made }) : words('starter.result.all', { count: made });
    await refresh();
    resultTitle.focus();
    return null;
  }

  return {
    /** The lists as posts.mjs read them (GET /api/pages). */
    update(newListed) {
      listed = newListed;
      if (!panel.isConnected || !ran) place(!ran && almostEmpty(listed));
      drawPlan();
    },
  };
}
