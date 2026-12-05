// The editions' own screen (docs/design/editions.md §6, §8; docs/design/workflow.md): the list of the
// whole sites this server keeps, each with its state and where it is seen, and making a new one: as a
// copy of another (写して作る: its pages, parts, look, design and the things of the types chosen, all as
// drafts), its look alone, or from nothing. What a copy would take is asked of the server (a dry run)
// as the choices change, so the counts are said before anything is made. A front shows the way in only
// to those it lets manage the site (posts.mjs); the server's own ways are at its root (editions-core.mjs).

import { STATE_WORDS } from './edition-core.mjs';
import { WHAT, checkNew, createBody, editionIn, planLines, readEditions, readPlan, refusal, serverRoot, stateLine } from './editions-core.mjs';

const $ = (id) => document.getElementById(id);
const root = serverRoot(location.pathname) ?? '../';
const here = editionIn(location.pathname);
const headers = { 'content-type': 'application/json', 'x-wge-request': '1' };

// The server's answer, or a refusal in the same form (network, or a page that is not the server's).
async function call(path, body) {
  try {
    const res = await fetch(`${root}api${path}`, body === undefined ? { cache: 'no-store' } : { method: 'POST', cache: 'no-store', headers, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    if (data?.wge === 1) return data;
    return { ok: false, reason: res.status === 403 ? 'forbidden' : 'blocked' };
  } catch {
    return { ok: false, reason: 'network' };
  }
}

function status(el, text, kind = '') {
  el.replaceChildren(text);
  el.className = `posts-status ${kind}`;
}

const text = (tag, className, content) => {
  const el = document.createElement(tag);
  if (className) el.className = className;
  el.textContent = content;
  return el;
};

const day = (ms) => {
  const d = new Date(ms);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

let editions = [];

function renderList() {
  const list = $('edition-list');
  list.replaceChildren();
  for (const e of editions) {
    const li = document.createElement('li');
    li.className = `edition edition-${e.state}`;
    const head = document.createElement('div');
    head.className = 'edition-head';
    head.append(text('h2', 'edition-name', e.label), text('span', 'edition-state', stateLine(e)));
    li.append(head);
    const about = [e.id, e.createdAt === null ? '' : `作った日 ${day(e.createdAt)}`, e.id === here ? '今開いているもの' : ''].filter(Boolean).join('・');
    li.append(text('p', 'edition-id', about));
    const actions = document.createElement('p');
    actions.className = 'edition-actions';
    const open = text('a', '', e.state === 'past' ? '編集の画面で見る' : '編集の画面を開く');
    open.href = `${root}e/${e.id}/editor/posts.html`;
    actions.append(open);
    if (e.url !== null) {
      const view = text('a', '', e.state === 'preparing' ? '下見の場所を見る' : 'サイトを見る');
      view.href = e.url;
      view.target = '_blank';
      view.rel = 'noopener';
      actions.append(view);
    } else if (e.state === 'preparing') {
      actions.append(text('span', 'edition-no-url', '下見の場所のアドレスは、運営者が設定すると出ます'));
    }
    li.append(actions);
    list.append(li);
  }
  // The editions to copy from, the live one first (and chosen).
  const from = $('from');
  const was = from.value;
  from.replaceChildren(...editions.map((e) => {
    const option = text('option', '', `${e.label}（${STATE_WORDS[e.state]}）`);
    option.value = e.id;
    return option;
  }));
  from.value = editions.some((e) => e.id === was) ? was : (editions.find((e) => e.state === 'live')?.id ?? editions[0]?.id ?? '');
}

// ------------------------------------------------------------ the form

const form = $('new-edition');
const way = () => form.querySelector('input[name="way"]:checked')?.value ?? 'copy';
const whatChosen = () => Object.fromEntries(WHAT.map((key) => [key, $(`copy-${key}`).checked]));
// The types whose things are copied: kept while the same edition is the one copied from.
let entriesChosen = new Set();
let typesOf = null;

function chosen() {
  return { way: way(), label: $('new-label').value, id: $('new-id').value.trim(), from: $('from').value, what: whatChosen(), entries: [...entriesChosen] };
}

// A field's note says what is wrong with it, or its hint again.
function fieldNote(input, note, problem) {
  note.dataset.hint ??= note.textContent;
  note.textContent = problem ?? note.dataset.hint;
  note.classList.toggle('problem', problem !== null);
  if (input) input.setAttribute('aria-invalid', String(problem !== null));
}

function showWay() {
  const w = way();
  $('from-field').hidden = w === 'blank';
  $('what-field').hidden = w !== 'copy';
  $('plan').hidden = w !== 'copy';
  refreshPlan();
}

// The things' types of the edition copied from, each with how many it has; none without the look.
function renderTypes(plan) {
  const field = $('entry-types-field');
  const box = $('entry-types');
  const look = $('copy-look').checked;
  const ids = plan.entries.map((e) => e.type).join(',');
  if (typesOf !== `${plan.from}:${ids}`) {
    if (typesOf === null || !typesOf.startsWith(`${plan.from}:`)) entriesChosen = new Set();
    typesOf = `${plan.from}:${ids}`;
    box.replaceChildren(...plan.entries.map((e) => {
      const label = document.createElement('label');
      const input = document.createElement('input');
      input.type = 'checkbox';
      input.value = e.type;
      input.checked = entriesChosen.has(e.type);
      input.addEventListener('change', () => {
        if (input.checked) entriesChosen.add(e.type);
        else entriesChosen.delete(e.type);
        refreshPlan();
      });
      label.append(input, ` ${e.label}（${e.items} 件）`);
      return label;
    }));
  }
  field.hidden = plan.entries.length === 0;
  for (const input of box.querySelectorAll('input')) input.disabled = !look;
  fieldNote(null, $('entry-types-note'), look ? null : '見た目を写さないときは、件は写せません（件の形はデータの型で決まります）。');
  $('entry-types-note').classList.remove('problem');
}

let planTimer = null;
let planAsked = 0;
// What a copy would take, asked again a moment after the choices change (the last one asked wins).
function refreshPlan() {
  clearTimeout(planTimer);
  if (way() !== 'copy' || $('from').value === '') return;
  const box = $('plan');
  planTimer = setTimeout(async () => {
    const asked = ++planAsked;
    box.classList.add('loading');
    const res = await call('/editions', createBody(chosen(), true));
    if (asked !== planAsked) return;
    box.classList.remove('loading');
    const plan = res.ok === true ? readPlan(res.plan) : null;
    // One the front does not let manage the site cannot make one either: said here, and not offered.
    $('create').disabled = res.reason === 'forbidden';
    if (plan === null) {
      box.replaceChildren(text('p', 'plan-line problem', `写すものの数を読めませんでした。${refusal(res).text}`));
      return;
    }
    renderTypes(plan);
    box.replaceChildren(...planLines(plan).map((line) => text('p', `plan-line plan-${line.kind}`, line.text)));
  }, 200);
}

form.addEventListener('change', (event) => {
  if (event.target.name === 'way') showWay();
  if (event.target.id === 'from') $('from-note').hidden = true;
  if (event.target.id === 'from' || WHAT.some((key) => event.target.id === `copy-${key}`)) refreshPlan();
});
for (const [input, note] of [['new-label', 'new-label-note'], ['new-id', 'new-id-note']]) {
  $(input).addEventListener('input', () => fieldNote($(input), $(note), null));
}

form.addEventListener('submit', async (event) => {
  event.preventDefault();
  const done = $('create-status');
  const c = chosen();
  const problems = checkNew(c.label, c.id, editions.map((e) => e.id));
  fieldNote($('new-label'), $('new-label-note'), problems.label);
  fieldNote($('new-id'), $('new-id-note'), problems.id);
  if (problems.label !== null || problems.id !== null) {
    $(problems.label !== null ? 'new-label' : 'new-id').focus();
    status(done, '');
    return;
  }
  const button = $('create');
  button.disabled = true;
  button.textContent = '作っています…';
  status(done, c.way === 'copy' ? '作っています。ページや画像が多いと、少しかかります。' : '作っています…');
  const res = await call('/editions', createBody(c));
  button.disabled = false;
  button.textContent = '作る';
  if (res.ok === true) {
    editions = readEditions({ wge: 1, ok: true, editions: res.editions }) ?? editions;
    renderList();
    const made = res.edition?.id ?? c.id;
    const open = text('a', '', '開いて直す');
    open.href = `${root}e/${made}/editor/posts.html`;
    status(done, `「${c.label.trim()}」を作りました（準備中）。`, 'ok');
    done.append(' ', open);
    $('new-label').value = '';
    $('new-id').value = '';
    return;
  }
  const why = refusal(res);
  if (why.field === 'label' || why.field === 'id') {
    fieldNote($(`new-${why.field}`), $(`new-${why.field}-note`), why.text);
    $(`new-${why.field}`).focus();
    status(done, '');
  } else if (why.field === 'from') {
    fieldNote(null, $('from-note'), why.text);
    $('from-note').hidden = false;
    status(done, why.text, 'error');
  } else {
    status(done, why.text, 'error');
  }
  // The answer may not have reached here while the server went on (editions.md §6): the list again.
  if (res.reason === 'network') load();
});

// ------------------------------------------------------------ start

async function load() {
  const res = await call('/editions');
  const list = readEditions(res);
  if (list === null) {
    const words = res.reason === 'not-found'
      ? 'この編集サーバーには、まだ年のサイトがありません。最初の年のサイトは、サイトの運営者が作ります。'
      : res.reason === 'network' ? 'サーバーにつながりません。しばらくしてから開き直してください。' : '年のサイトの一覧を読めませんでした。';
    status($('status'), words, res.reason === 'not-found' ? '' : 'error');
    return;
  }
  editions = list;
  renderList();
  status($('status'), res.switching === true ? '今、サイトの入れ替えが動いています。終わるまで、作ることはできません。' : '');
  $('new-section').hidden = false;
  showWay();
}

load();
