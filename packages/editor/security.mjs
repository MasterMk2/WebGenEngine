// The admins' page of the security status (docs/design/security-status.md): the items by what they
// need (対応が必要・確認をおすすめ・問題なし), WebGenEngine's own files found under theirs with 「隔離」
// and the files moved aside with 「復元」, both asked first and after confirming who one is. It also
// fetches WebGenEngine's files in the public folder from this browser and says if any is read (§3).
// The server decides who may (admins); this page shows its answers.

import { call, enrollNeeded, goToEnroll, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';
import { acceptQuestion, acceptRefusal, acceptReloads, findingWords, itemWords, LEVEL_WORDS, linesWords, movedWords, moveRefusal, PLACE_WORDS, placeWords, quarantineQuestion, refusalReloads, restoreQuestion, sinceWords, summaryWords } from './security-core.mjs';
import { weighty } from './reauth.mjs';

const $ = (id) => document.getElementById(id);
const LEVELS = ['alert', 'notice', 'ok'];

function el(tag, props = {}, ...children) {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...children);
  return e;
}

function status(text, kind = '') {
  $('summary').textContent = text;
  $('summary').className = `posts-status sec-summary ${kind}`;
}

const ping = await call('/ping');
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === true) showAccount(ping.account);

let report = null;
let browser = null;
// What was last moved aside or back, or taken as checked, said under the item it was done in (the
// files, or the site's folder) until the next action.
let moved = { text: '', kind: '', where: 'files' };

// Whether a browser reads the address: only an answer with the file (2xx) is reading it (as setup.mjs).
async function readable(path) {
  try {
    const res = await fetch(`${path}?wge-probe=${Date.now().toString(36)}${Math.random().toString(36).slice(2)}`, { cache: 'no-store', redirect: 'manual', credentials: 'omit' });
    return res.ok;
  } catch {
    return false;
  }
}

async function load() {
  $('recheck').disabled = true;
  status('確認しています…');
  const res = await call('/security');
  $('recheck').disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(load);
    // An answer that is not the server's (an error page): say so, not only that a WAF may have stopped it.
    status(res.reason === 'forbidden' ? 'この画面は管理者だけが利用できます。'
      : res.reason === 'blocked' ? 'セキュリティの状態を確認できませんでした。サーバーが正しい応答を返しませんでした（サーバー内のエラーか、サーバーの防御機能（WAF）が止めた可能性があります）。サーバー管理者に、サーバーのエラーログを確認してもらってください。'
        : said(res, 'このサーバーでは、この画面を利用できません。'), 'error');
    return;
  }
  report = res;
  const open = [];
  for (const path of res.probes ?? []) {
    if (await readable(path)) open.push(path);
  }
  browser = (res.probes ?? []).length > 0 ? { id: 'browser', level: open.length > 0 ? 'alert' : 'ok', probes: res.probes.length, open } : null;
  draw();
}

function draw() {
  const thisYear = new Date(report.now).getFullYear();
  const items = [...report.items, ...(browser ? [browser] : [])];
  const counts = { alert: 0, notice: 0, ok: 0 };
  for (const level of LEVELS) {
    const mine = items.filter((i) => i.level === level);
    counts[level] = mine.length;
    $(`group-${level}`).querySelector('.sec-list').replaceChildren(...mine.map((i) => row(i, thisYear)));
    $(`group-${level}`).hidden = mine.length === 0;
  }
  const at = new Date(report.now);
  status(`${summaryWords(counts)}（${at.getHours()}:${String(at.getMinutes()).padStart(2, '0')} に確認）`, counts.alert > 0 ? 'alert' : '');
  $('recheck').hidden = false;
  $('security-hint').hidden = false;
}

function row(item, thisYear) {
  const words = itemWords(item, report.now, thisYear);
  const body = el('div', { className: 'sec-body' }, el('h3', { textContent: words.title }), el('p', { textContent: words.text }));
  if (words.link) body.append(el('p', {}, el('a', { className: 'link', href: words.link.href, textContent: words.link.text })));
  if (item.id === 'files' && item.state === 'checked') body.append(...filesDetail(item, thisYear));
  // The site's .htaccess: its lines outside the block that changed, to be taken as checked (§4.8).
  if (item.id === 'site-scripts') {
    if (item.lines) {
      const file = { scope: 'site', path: '.htaccess' };
      body.append(el('div', { className: 'sec-finding' }, where(file), ...linesDetail(item.lines, thisYear)), acceptButton(file, item.lines));
    }
    if (moved.where === 'site-scripts') body.append(statusLine());
  }
  return el('li', { className: `sec-item ${item.level}` }, el('span', { className: 'sec-level', textContent: LEVEL_WORDS[item.level] }), body);
}

// What was last done, said where it was done; the focus goes there after it (after()).
function statusLine() {
  const message = el('p', { className: `posts-status sec-move-status ${moved.kind}`, id: 'move-status', tabIndex: -1, textContent: moved.text });
  message.setAttribute('role', 'status');
  return message;
}

// The lines outside a .htaccess's block that changed: what they are compared with, the lines added
// and taken away (as they are written in the file), and whether only their order changed.
function linesDetail(lines, thisYear) {
  const w = linesWords(lines, thisYear);
  const parts = [el('span', { className: 'posts-hint', textContent: w.against })];
  for (const said of [w.many, w.moved]) {
    if (said) parts.push(el('span', { className: 'posts-hint', textContent: said }));
  }
  for (const [title, list, more] of [[w.added, lines.added, w.addedMore], [w.removed, lines.removed, w.removedMore]]) {
    if (!title) continue;
    parts.push(el('span', { className: 'sec-what', textContent: title }));
    parts.push(el('ul', { className: 'sec-lines' }, ...list.map((line) => el('li', {}, el('code', { textContent: line })))));
    if (more) parts.push(el('span', { className: 'posts-hint', textContent: more }));
  }
  return parts;
}

function acceptButton(file, lines) {
  const b = el('button', { type: 'button', textContent: '確認済みにする' });
  b.setAttribute('aria-label', `${placeWords(file)} の内容を確認済みにする`);
  b.addEventListener('click', () => accept(file, lines, b));
  return b;
}

// Where a file is: the place in words, then its path as it is written on the server.
function where(f) {
  const place = PLACE_WORDS[f.scope] ?? f.scope;
  return el('span', { className: 'sec-where' }, f.path ? `${place} / ` : place, ...(f.path ? [el('code', { className: 'sec-path', textContent: f.path })] : []));
}

// The files found, each with what to do (「隔離」 for a stranger), then those moved aside (「復元」).
function filesDetail(item, thisYear) {
  const parts = [];
  if (item.findings.length > 0) {
    parts.push(el('ul', { className: 'sec-findings', id: 'findings' }, ...item.findings.map((f) => {
      const w = findingWords(f);
      const text = el('div', { className: 'sec-finding' },
        where(f),
        el('span', { className: 'sec-what', textContent: w.what }),
        el('span', { className: 'posts-hint', textContent: [w.todo, f.since ? `${sinceWords(f.since, thisYear)}。` : ''].filter(Boolean).join(' ') }));
      const li = el('li', {}, text);
      if (f.kind === 'unknown') {
        const b = el('button', { type: 'button', className: 'danger', textContent: '隔離' });
        b.setAttribute('aria-label', `${placeWords(f)} を隔離`);
        b.addEventListener('click', () => quarantine(f, b));
        li.append(b);
      }
      if (f.kind === 'outside-changed' && f.lines) {
        text.append(...linesDetail(f.lines, thisYear));
        li.append(acceptButton(f, f.lines));
      }
      return li;
    })));
    if (item.total > item.findings.length) parts.push(el('p', { className: 'posts-hint', textContent: `ほかに ${item.total - item.findings.length} 件あります（先頭の ${item.findings.length} 件を表示しています）。` }));
  }
  if (moved.where !== 'site-scripts') parts.push(statusLine());
  if ((item.quarantined ?? []).length > 0) {
    parts.push(el('h4', { id: 'quarantined-title', textContent: '隔離したファイル' }));
    const list = el('ul', { className: 'sec-findings', id: 'quarantined' }, ...item.quarantined.map((q) => {
      const b = el('button', { type: 'button', textContent: '復元' });
      b.setAttribute('aria-label', `${placeWords(q)} を元の場所に復元`);
      b.addEventListener('click', () => restore(q, b));
      return el('li', {}, el('div', { className: 'sec-finding' },
        where(q),
        el('span', { className: 'posts-hint', textContent: movedWords(q, thisYear) })), b);
    }));
    list.setAttribute('aria-labelledby', 'quarantined-title');
    parts.push(list);
  }
  return parts;
}

// Asked in a window of its own, 「キャンセル」 with the focus (Enter does nothing harmful).
function ask(question, yesText, file) {
  return new Promise((resolve) => {
    const d = el('dialog', { className: 'signin-dialog restore-dialog' });
    d.setAttribute('aria-labelledby', 'move-title');
    d.setAttribute('aria-describedby', 'move-lines');
    const yes = el('button', { type: 'button', className: 'danger', textContent: yesText });
    const no = el('button', { type: 'button', textContent: 'キャンセル' });
    let answer = false;
    yes.addEventListener('click', () => {
      answer = true;
      d.close();
    });
    no.addEventListener('click', () => d.close());
    // The first line is where the file is (placeWords); shown as the list shows it.
    const lines = question.lines.slice(1);
    d.append(el('form', { method: 'dialog' },
      el('h2', { id: 'move-title', textContent: question.title }),
      el('p', {}, where(file)),
      el('ul', { id: 'move-lines', className: 'restore-lines' }, ...lines.map((t) => el('li', { textContent: t }))),
      el('div', { className: 'signin-buttons' }, yes, no)));
    d.addEventListener('close', () => {
      d.remove();
      resolve(answer);
    });
    document.body.append(d);
    d.showModal();
    no.focus();
  });
}

async function quarantine(f, from) {
  if (!(await ask(quarantineQuestion(f), '隔離', f))) {
    from.focus();
    return;
  }
  const res = await weighty('/security/quarantine', { id: f.id });
  await after(res, `${placeWords(f)} を隔離しました。`, '隔離できませんでした。', from, moveRefusal(res.reason, f, false), refusalReloads(res.reason, false), 'files');
}

async function restore(q, from) {
  if (!(await ask(restoreQuestion(q), '復元', q))) {
    from.focus();
    return;
  }
  const res = await weighty(`/security/quarantine/${q.id}/restore`, {});
  await after(res, `${placeWords(q)} を元の場所に復元しました。`, '復元できませんでした。', from, moveRefusal(res.reason, q, true), refusalReloads(res.reason, true), 'files');
}

// The lines shown are sent back by their hash: lines changed since are refused, and read again (§4.8).
async function accept(f, lines, from) {
  if (!(await ask(acceptQuestion(f), '確認済みにする', f))) {
    from.focus();
    return;
  }
  const res = await weighty('/security/htaccess/accept', { scope: f.scope, sha256: lines.sha256 });
  await after(res, `${placeWords(f)} の内容を確認済みにしました。`, '確認済みにできませんでした。', from, acceptRefusal(res.reason), acceptReloads(res.reason), f.scope === 'site' ? 'site-scripts' : 'files');
}

// The page is read again either way; what happened is said under the item it was done in, and the
// focus goes there.
async function after(res, done, fallback, from, refusal, reloads, where) {
  if (!res.ok && signedOut(res)) offerSignIn();
  moved = res.ok ? { text: done, kind: 'ok', where } : { text: refusal ?? said(res, fallback), kind: 'error', where };
  if (res.ok || reloads) await load();
  else draw();
  const message = $('move-status');
  if (message) message.focus();
  else if (from.isConnected) from.focus();
}

$('recheck').addEventListener('click', async () => {
  moved = { text: '', kind: '', where: 'files' };
  await load();
  $('recheck').focus();
});

await load();
