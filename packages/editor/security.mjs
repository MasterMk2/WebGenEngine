// The admins' page of the security status (docs/design/security-status.md): the items by what they
// need (対応が必要・確認をおすすめ・問題なし), WebGenEngine's own files found under theirs with 「隔離」
// and the files moved aside with 「復元」, both asked first and after confirming who one is. It also
// fetches WebGenEngine's files in the public folder from this browser and says if any is read (§3).
// The server decides who may (admins); this page shows its answers.

import { call, enrollNeeded, firstCall, goToEnroll, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';
import { acceptQuestion, acceptRefusal, acceptReloads, configsWords, findingWords, itemWords, LEVEL_WORDS, lineAtWords, linesWords, movedWords, moveRefusal, PLACE_WORDS, placeWords, quarantineQuestion, refusalReloads, restoreQuestion, siteScriptItem, siteScriptResult, sinceWords, summaryWords } from './security-core.mjs';
import { weighty } from './reauth.mjs';
import { applyWords, endSentence, words } from './words.mjs';

applyWords();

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

const ping = await firstCall();
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === true) showAccount(ping.account);

let report = null;
let browser = null;
// The published site's folder refusing scripts, seen from here (security-status.md §3.2).
let siteScripts = null;
// What was last moved aside or back, or taken as checked, said under the files until the next action.
let moved = { text: '', kind: '' };

// Whether an address loads as a picture, within its time: another origin's pictures load without CORS.
function loads(url, ms = 8000) {
  return new Promise((resolve) => {
    const img = new Image();
    let timer = null;
    const done = (ok) => {
      clearTimeout(timer);
      img.onload = null;
      img.onerror = null;
      resolve(ok);
    };
    timer = setTimeout(() => done(false), ms);
    img.onload = () => done(img.naturalWidth > 0);
    img.onerror = () => done(false);
    img.referrerPolicy = 'no-referrer';
    img.src = `${url}?wge-probe=${Date.now().toString(36)}${Math.random().toString(36).slice(2)}`;
  });
}

// Whether the published site's folder refuses scripts (security-status.md §3.2): the server puts a
// picture and a script that, run, leaves a mark beside it and answers the same picture there; both
// loaded as pictures, then the server says whether the mark is there and takes them away. Not known
// (neither loaded) is said so, never as refused.
async function lookAtSiteScripts() {
  const made = await call('/security/site-probe', {});
  if (!made.ok || typeof made.image !== 'string' || typeof made.script !== 'string') return siteScriptItem('failed');
  const [picture, script] = await Promise.all([loads(made.image), loads(made.script)]);
  const done = await call('/security/site-probe/done', {});
  return siteScriptItem(siteScriptResult(picture, script, done?.ran === true));
}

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
  status(words('security.checking'));
  const res = await call('/security');
  $('recheck').disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(load);
    // An answer that is not the server's (an error page): say so, not only that a WAF may have stopped it.
    status(res.reason === 'forbidden' ? words('security.err.forbidden')
      : res.reason === 'blocked' ? words('security.err.blocked')
        : said(res, words('security.err.unavail')), 'error');
    return;
  }
  report = res;
  const open = [];
  for (const path of res.probes ?? []) {
    if (await readable(path)) open.push(path);
  }
  browser = (res.probes ?? []).length > 0 ? { id: 'browser', level: open.length > 0 ? 'alert' : 'ok', probes: res.probes.length, open } : null;
  siteScripts = res.siteProbe === true ? await lookAtSiteScripts() : null;
  draw();
}

function draw() {
  const thisYear = new Date(report.now).getFullYear();
  const items = [...report.items, ...(browser ? [browser] : []), ...(siteScripts ? [siteScripts] : [])];
  const counts = { alert: 0, notice: 0, ok: 0 };
  for (const level of LEVELS) {
    const mine = items.filter((i) => i.level === level);
    counts[level] = mine.length;
    $(`group-${level}`).querySelector('.sec-list').replaceChildren(...mine.map((i) => row(i, thisYear)));
    $(`group-${level}`).hidden = mine.length === 0;
  }
  const at = new Date(report.now);
  status(words('security.status.line', { summary: summaryWords(counts), hour: at.getHours(), minute: String(at.getMinutes()).padStart(2, '0') }), counts.alert > 0 ? 'alert' : '');
  $('recheck').hidden = false;
  $('security-hint').hidden = false;
}

function row(item, thisYear) {
  const itemText = itemWords(item, report.now, thisYear);
  const body = el('div', { className: 'sec-body' }, el('h3', { textContent: itemText.title }), el('p', { textContent: itemText.text }));
  if (itemText.link) body.append(el('p', {}, el('a', { className: 'link', href: itemText.link.href, textContent: itemText.link.text })));
  if (item.id === 'files' && item.state === 'checked') body.append(...filesDetail(item, thisYear));
  return el('li', { className: `sec-item ${item.level}` }, el('span', { className: 'sec-level', textContent: LEVEL_WORDS[item.level] }), body);
}

// What was last done, said under the files; the focus goes there after it (after()).
function statusLine() {
  const message = el('p', { className: `posts-status sec-move-status ${moved.kind}`, id: 'move-status', tabIndex: -1, textContent: moved.text });
  message.setAttribute('role', 'status');
  return message;
}

// A list of lines as they are written in the file, each with where it is when given.
function lineList(entries) {
  return el('ul', { className: 'sec-lines' }, ...entries.map(([at, text]) => el('li', {}, ...(at ? [el('span', { className: 'sec-line-at', textContent: at })] : []), el('code', { textContent: text }))));
}

// The lines outside a .htaccess's block that changed: what they are compared with, every line added
// and taken away with where it is (all of them, whole, when the change may be taken as checked here).
function linesDetail(lines, scope, thisYear) {
  const w = linesWords(lines, scope, thisYear);
  const parts = [el('span', { className: 'posts-hint', textContent: w.against })];
  for (const said of [w.many, w.folder]) {
    if (said) parts.push(el('span', { className: 'posts-hint', textContent: said }));
  }
  for (const [title, list, more, added] of [[w.added, lines.added, w.addedMore, true], [w.removed, lines.removed, w.removedMore, false]]) {
    if (!title) continue;
    parts.push(el('span', { className: 'sec-what', textContent: title }));
    parts.push(lineList(list.map((c) => [lineAtWords(c, added), c.text])));
    if (more) parts.push(el('span', { className: 'posts-hint', textContent: more }));
  }
  if (w.notShown) parts.push(el('span', { className: 'posts-hint', textContent: w.notShown }));
  return parts;
}

// The site's other .htaccess, .user.ini and php.ini that changed: each file with its lines.
function configsDetail(configs, scope, thisYear) {
  const w = configsWords(configs, scope, thisYear);
  const parts = [el('span', { className: 'posts-hint', textContent: w.against })];
  for (const [title, list] of [[w.added, configs.added], [w.changed, configs.changed], [w.removed, configs.removed]]) {
    if (!title) continue;
    parts.push(el('span', { className: 'sec-what', textContent: title }));
    for (const file of list) {
      parts.push(where({ scope: file.scope ?? 'site', path: file.path }));
      if (file.lines) parts.push(lineList(file.lines.map((text) => [null, text])));
      else if (file.state) parts.push(el('span', { className: 'posts-hint', textContent: w.state(file.state) }));
    }
  }
  if (w.notShown) parts.push(el('span', { className: 'posts-hint', textContent: w.notShown }));
  return parts;
}

// Shown only when every line of the change is on the screen (the server refuses it otherwise too).
function acceptButton(f, change, scope) {
  const b = el('button', { type: 'button', textContent: words('security.btn.accept') });
  b.setAttribute('aria-label', words('security.btn.accept-label', { where: f.path ? placeWords(f) : PLACE_WORDS[f.scope] }));
  b.addEventListener('click', () => accept(f, change, scope, b));
  return b;
}

// Where a file is: the place in words, then its path as it is written on the server.
function where(f) {
  const place = PLACE_WORDS[f.scope] ?? f.scope;
  return el('span', { className: 'sec-where' }, f.path ? `${place} / ` : place, ...(f.path ? [el('code', { className: 'sec-path', textContent: f.path })] : []));
}

// The files found, each with what to do (「隔離」 for a stranger, 「確認済みにする」 for a change shown
// whole), then those moved aside (「復元」).
function filesDetail(item, thisYear) {
  const parts = [];
  if (item.findings.length > 0) {
    parts.push(el('ul', { className: 'sec-findings', id: 'findings' }, ...item.findings.map((f) => {
      const w = findingWords(f);
      const text = el('div', { className: 'sec-finding' },
        where(f),
        el('span', { className: 'sec-what', textContent: w.what }),
        el('span', { className: 'posts-hint', textContent: [w.todo, f.since ? endSentence(sinceWords(f.since, thisYear)) : ''].filter(Boolean).join(' ') }));
      const li = el('li', {}, text);
      if (f.kind === 'unknown') {
        const b = el('button', { type: 'button', className: 'danger', textContent: words('security.btn.quarantine') });
        b.setAttribute('aria-label', words('security.btn.quar-label', { place: placeWords(f) }));
        b.addEventListener('click', () => quarantine(f, b));
        li.append(b);
      }
      const sets = { 'configs-changed': 'site-configs', 'above-changed': 'above' };
      const change = f.kind === 'outside-changed' ? f.lines : sets[f.kind] ? f.configs : null;
      if (change) {
        const scope = sets[f.kind] ?? f.scope;
        text.append(...(sets[f.kind] ? configsDetail(change, scope, thisYear) : linesDetail(change, scope, thisYear)));
        if (change.acceptable) li.append(acceptButton(f, change, scope));
      }
      return li;
    })));
    if (item.total > item.findings.length) parts.push(el('p', { className: 'posts-hint', textContent: words('security.find.more', { count: item.total - item.findings.length, shown: item.findings.length }) }));
  }
  parts.push(statusLine());
  if ((item.quarantined ?? []).length > 0) {
    parts.push(el('h4', { id: 'quarantined-title', textContent: words('security.quar.title') }));
    const list = el('ul', { className: 'sec-findings', id: 'quarantined' }, ...item.quarantined.map((q) => {
      const b = el('button', { type: 'button', textContent: words('security.btn.restore') });
      b.setAttribute('aria-label', words('security.btn.rest-label', { place: placeWords(q) }));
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
    const no = el('button', { type: 'button', textContent: words('common.cancel') });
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
  if (!(await ask(quarantineQuestion(f), words('security.btn.quarantine'), f))) {
    from.focus();
    return;
  }
  const res = await weighty('/security/quarantine', { id: f.id });
  await after(res, words('security.quar.done', { place: placeWords(f) }), words('security.quar.fail'), from, moveRefusal(res.reason, f, false), refusalReloads(res.reason, false));
}

async function restore(q, from) {
  if (!(await ask(restoreQuestion(q), words('security.btn.restore'), q))) {
    from.focus();
    return;
  }
  const res = await weighty(`/security/quarantine/${q.id}/restore`, {});
  await after(res, words('security.rest.done', { place: placeWords(q) }), words('security.rest.fail'), from, moveRefusal(res.reason, q, true), refusalReloads(res.reason, true));
}

// The change shown is sent back by its hashes (what is there, and what it was compared with): either
// changed since, it is refused and read again; the server takes only a change shown whole (§4.8).
async function accept(f, change, scope, from) {
  if (!(await ask(acceptQuestion(f), words('security.btn.accept'), f))) {
    from.focus();
    return;
  }
  const res = await weighty('/security/htaccess/accept', { scope, sha256: change.sha256, base: change.base ?? '' });
  const whereText = f.path ? placeWords(f) : words('security.acc.cfg-place', { scope: PLACE_WORDS[f.scope] });
  await after(res, words('security.acc.done', { where: whereText }), words('security.acc.fail'), from, acceptRefusal(res.reason, scope), acceptReloads(res.reason));
}

// The page is read again either way; what happened is said under the files, and the focus goes there.
async function after(res, done, fallback, from, refusal, reloads) {
  if (!res.ok && signedOut(res)) offerSignIn();
  moved = res.ok ? { text: done, kind: 'ok' } : { text: refusal ?? said(res, fallback), kind: 'error' };
  if (res.ok || reloads) await load();
  else draw();
  const message = $('move-status');
  if (message) message.focus();
  else if (from.isConnected) from.focus();
}

$('recheck').addEventListener('click', async () => {
  moved = { text: '', kind: '' };
  await load();
  $('recheck').focus();
});

await load();
