// 「ひな形からサイトを作る」 in the list of a site's pages (docs/design/patterns.md §3): choose the kind of
// business, see what would be made and what is left as it is, and make the pages, header and footer as
// drafts with the list's own API (load; draft only for what nobody has written in). Nothing is
// published. What is made is starter-core.mjs; posts.mjs gives the lists each time it reads them.

import { almostEmpty, footerSource, formsCanSend, headerSource, KINDS, linksOf, MAKE_ORDER, pageSource, planStarter, startable, untouchedSources } from './starter-core.mjs';
import { addressShown, FOOTER, HEADER, pageIdFor, today } from './posts-core.mjs';

const ACTION_WORDS = { create: '作る', replace: '置き換える', skip: '作らない' };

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
  const base = { siteName, forms: formsCanSend(ping), blog: ping.blog === true, year: today().slice(0, 4) };
  let listed = null;
  // Once made here, the panel stays where it is and open with what was made, until the list is opened again.
  let ran = false;
  let busy = false;

  const summary = el('summary', {}, [el('span', { className: 'starter-title', textContent: 'ひな形からサイトを作る' })]);
  const intro = el('p', { className: 'posts-hint', textContent: '業種を選ぶと、よくあるページ（トップ・紹介・サービス・アクセス・お問い合わせ）と、ヘッダー・フッターを下書きで作ります。公開はしません。仮の文と写真を直してから、ページごとに公開します。' });
  const kinds = el('fieldset', { className: 'starter-kinds' }, [el('legend', { textContent: '業種' })]);
  for (const [i, kind] of KINDS.entries()) {
    const radio = el('input', { type: 'radio', name: 'starter-kind', value: kind.id, checked: i === 0 });
    radio.addEventListener('change', drawPlan);
    kinds.append(el('label', { className: 'starter-kind' }, [radio, el('span', {}, [el('strong', { textContent: kind.label }), el('span', { className: 'starter-kind-hint', textContent: kind.hint })])]));
  }
  const planTitle = el('h3', { id: 'starter-plan-title', textContent: '作るもの' });
  const plan = el('ul', { className: 'starter-plan' });
  plan.setAttribute('aria-labelledby', 'starter-plan-title');
  const make = el('button', { type: 'button', className: 'primary', textContent: '下書きを作る' });
  const line = el('p', { className: 'posts-status starter-status', role: 'status' });
  line.setAttribute('aria-live', 'polite');
  const resultTitle = el('h3', { textContent: 'できたもの', tabIndex: -1 });
  const results = el('ul', { className: 'starter-plan' });
  const next = el('ol', { className: 'starter-next' }, [
    el('li', { textContent: 'ヘッダーを開いて、サイトの名前とメニューを確かめてから公開します。ヘッダーとフッターは、公開するまでどのページにも出ません。' }),
    el('li', { textContent: 'フッターも同じように確かめて公開します。' }),
    el('li', { textContent: '各ページの仮の文を書き換え、写真と地図を入れてから公開します。仮の写真や場所の入っていない地図が残っていると、公開できません。' }),
    el('li', { textContent: 'スマートフォンでメニューを開け閉めさせるときは、管理者がプラグイン「メニューの開閉」を有効にします（無いときは、メニューの項目が縦に並んだまま出ます）。' }),
  ]);
  const result = el('div', { className: 'starter-result', hidden: true }, [resultTitle, results, el('p', { className: 'posts-hint', textContent: '次にすること' }), next]);
  const panel = el('details', { className: 'starter', id: 'starter' }, [summary, el('div', { className: 'starter-body' }, [intro, kinds, planTitle, plan, el('div', { className: 'starter-actions' }, [make]), line, result])]);
  make.addEventListener('click', run);

  const kindChosen = () => kinds.querySelector('input:checked')?.value ?? KINDS[0].id;
  // The addresses as the list's rows have them (/about.html): the site's own address is long in an edition.
  const where = (step) => (step.kind === 'part' ? '全ページ共通' : addressShown(step.path));

  // Open and first in the list while the site is all but empty; closed after the common parts otherwise.
  function place(prominent) {
    const list = document.getElementById('posts');
    if (prominent) list.insertBefore(panel, document.getElementById('new-post'));
    else list.insertBefore(panel, document.getElementById('trash'));
    panel.classList.toggle('prominent', prominent);
    panel.open = prominent;
  }

  function stepRow(step, outcome, reason, id = null) {
    const li = el('li', { className: `starter-step ${outcome}` });
    const name = id ? el('a', { href: `index.html#p=${id}`, textContent: step.title }) : el('span', { className: 'starter-step-title', textContent: step.title });
    li.append(el('span', { className: 'starter-step-name' }, [name, el('code', { className: 'post-path', textContent: where(step) })]));
    li.append(el('span', { className: 'starter-step-action', textContent: outcome }));
    if (reason) li.append(el('span', { className: 'starter-step-reason', textContent: reason }));
    return li;
  }

  function drawPlan() {
    if (!listed) return;
    const steps = planStarter(kindChosen(), listed);
    plan.replaceChildren(...steps.map((s) => stepRow(s, ACTION_WORDS[s.action], s.reason)));
    const none = steps.every((s) => s.action === 'skip');
    make.disabled = busy || none;
    // After making, the line keeps what was made.
    if (ran || busy) return;
    line.textContent = none ? 'この業種で作るものはありません（どれも、もうあります）。' : '';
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
      return res.draft?.source === source ? { outcome: '作りました', id } : { outcome: '作りませんでした', reason: 'ほかの画面で同じページが作られていたので、そのままにしました', id };
    }
    if (res.reason === 'path-taken') return { outcome: '作りませんでした', reason: `削除したページが同じアドレスを使っているため作れません。メニューにも入れていません。使うときは「削除したページ」から元に戻してください` };
    return { outcome: 'できませんでした', reason: said(res, 'サーバーが受け付けませんでした。もう一度押すと、残りを作ります'), failed: true };
  }

  // The top page, header or footer: made when it is not there; put in place of the first source the
  // editor gave it when nobody has written in it (checked here, on the draft itself), else left.
  // `there`: listed as there before (the plan's "replace"), so the same source back is not one made now.
  async function makeOrReplace(id, source, words, there) {
    const res = await call(`/pages/${id}/load`, { initialSource: source });
    if (!res.ok) return { outcome: 'できませんでした', reason: said(res, 'サーバーが受け付けませんでした。もう一度押すと、残りを作ります'), failed: true };
    if (res.draft?.source === source) return there ? { outcome: '作りませんでした', reason: `${words}は、このひな形で作ったままの中身なので、そのままにしました`, id } : { outcome: '作りました', id };
    if (res.published || !untouchedSources(siteName)[id]?.includes(res.draft?.source)) return { outcome: '作りませんでした', reason: `${words}にはもう中身があるので、そのままにしました`, id };
    const saved = await call(`/pages/${id}/draft`, { source, baseRevision: res.draft.revision });
    if (saved.ok) return { outcome: '置き換えました', id };
    if (saved.reason === 'conflict') return { outcome: '作りませんでした', reason: `ほかの画面で${words}が書き始められたので、そのままにしました`, id };
    return { outcome: 'できませんでした', reason: said(saved, 'サーバーが受け付けませんでした。もう一度押すと、残りを作ります'), failed: true };
  }

  // Whatever happens on the way, the button can be pressed again afterwards (it makes what is left).
  async function run() {
    if (busy) return;
    busy = true;
    make.disabled = true;
    line.textContent = '作っています…';
    let problem = null;
    try {
      problem = await making();
    } catch {
      problem = '途中で止まりました。もう一度押すと、残りを作ります。';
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
    if (!fresh.ok) return said(fresh, '一覧を読み込めませんでした。もう一度押してください。');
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
        done.push([step, '作りませんでした', step.reason, there]);
        continue;
      }
      const ctx = { ...base, kind, links: linksOf(kind, available) };
      const r = key === 'top' ? await makeOrReplace('top', pageSource(ctx, step), 'トップページ', step.action === 'replace') : await makePage(step, ctx, ids);
      // Made, or there already: the pages after it link to it.
      if (r.id && !r.failed) available.add(key);
      done.push([step, r.outcome, r.reason ?? '', r.id]);
    }
    const ctx = { ...base, kind, links: linksOf(kind, available) };
    for (const [id, words, source] of [[HEADER, 'ヘッダー', headerSource(ctx)], [FOOTER, 'フッター', footerSource(ctx)]]) {
      const step = byKey[id];
      if (step.action === 'skip') {
        done.push([step, '作りませんでした', `${step.reason}。新しいページへのリンクは、${words}を開いてメニューに足してください`, id]);
        continue;
      }
      const r = await makeOrReplace(id, source, words, step.action === 'replace');
      done.push([step, r.outcome, r.reason ?? '', r.id]);
    }
    ran = true;
    // What is shown above the button now is what pressing it again would do, not what was just made.
    planTitle.textContent = 'もう一度押したときに作るもの';
    results.replaceChildren(...done.map(([step, outcome, reason, id]) => stepRow(step, outcome, reason, id)));
    result.hidden = false;
    const made = done.filter(([, o]) => o === '作りました' || o === '置き換えました').length;
    const failed = done.some(([, o]) => o === 'できませんでした');
    line.textContent = failed ? `${made} 件を作りました。作れなかったものがあります（下の一覧）。もう一度押すと、残りを作ります。` : `${made} 件を下書きで作りました。まだ公開していません。`;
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
