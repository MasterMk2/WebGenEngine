// The admins' page for the site's source as a zip (docs/design/site-export.md §7): download it
// (drafts or what is published, with the pictures or not), and choose one changed by hand to see at
// once what putting it back would do, then put it back as drafts. The server decides who may
// (admins) and what each file does; this page shows its answers (source-core.mjs has the words).

import { call, enrollNeeded, firstCall, goToEnroll, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';
import { exportRefusal, failedWords, fileRefusal, filenameOf, groupItems, importable, itemLabel, itemNote, mediaNote, resultLine, sizeLabel, skippedNote, sourcesTooLarge, summaryLine, zipRefusal } from './source-core.mjs';
import { applyWords, words, wordsLang } from './words.mjs';

applyWords();

const $ = (id) => document.getElementById(id);
const langHeader = { 'x-wge-lang': wordsLang() };
let info = null;
/** The zip chosen (base64), its name, and the check's plan; null before one is chosen. */
let chosen = null;

function status(id, text, kind = '') {
  $(id).textContent = text;
  $(id).className = `posts-status ${kind}`.trim();
}

const of = () => document.querySelector('input[name="of"]:checked')?.value ?? 'draft';

const ping = await firstCall();
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === true) showAccount(ping.account);

info = await call('/site-source');
if (info.ok !== true) {
  status('page-status', info.reason === 'forbidden' ? words('source.admin-only') : said(info, words('source.unavailable')), 'error');
  await new Promise(() => {});
}
status('page-status', '');
$('export').hidden = false;
$('import').hidden = false;
showMedia();
for (const radio of document.querySelectorAll('input[name="of"]')) radio.addEventListener('change', showMedia);
// A choice changed: what was said of the last download is said no more.
$('media').addEventListener('change', showMedia);
$('download').addEventListener('click', download);
$('choose').addEventListener('click', () => $('file').click());
$('file').addEventListener('change', chooseFile);
$('run').addEventListener('click', run);

// How large the pictures make it for what is chosen; past the server's limit they cannot be had.
// Pages larger than an export can hold are said before the button is pressed, which then cannot be.
function showMedia() {
  const note = mediaNote(info.media?.[of()], info.limit);
  $('media-note').textContent = note.text;
  $('media').disabled = note.disabled;
  if (note.disabled) $('media').checked = false;
  const tooLarge = sourcesTooLarge(info.bytes?.[of()], info.sourceLimit);
  $('download').disabled = tooLarge !== null;
  status('export-status', tooLarge ?? '', tooLarge ? 'error' : '');
}

const tooLargeNow = () => sourcesTooLarge(info.bytes?.[of()], info.sourceLimit) !== null;

// ------------------------------------------------------------ taking it out

async function download() {
  $('download').disabled = true;
  status('export-status', words('source.export.working'));
  try {
    const res = await fetch('../api/site-source/export', { method: 'POST', cache: 'no-store', headers: { 'content-type': 'application/json', 'x-wge-request': '1', ...langHeader }, body: JSON.stringify({ of: of(), media: $('media').checked }) });
    if (res.ok && (res.headers.get('content-type') ?? '').startsWith('application/zip')) {
      const blob = await res.blob();
      const name = filenameOf(res.headers.get('content-disposition'));
      const url = URL.createObjectURL(blob);
      const a = Object.assign(document.createElement('a'), { href: url, download: name, hidden: true });
      document.body.append(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 60_000);
      const skipped = skippedNote(res.headers.get('x-wge-skipped'));
      status('export-status', skipped
        ? words('source.export.downloaded-skipped', { name, size: sizeLabel(blob.size), skipped })
        : words('source.export.downloaded', { name, size: sizeLabel(blob.size) }), skipped ? 'error' : 'ok');
      return;
    }
    const data = await res.json().catch(() => null);
    const answer = data?.wge === 1 ? data : { ok: false, reason: 'blocked' };
    if (signedOut(answer)) {
      offerSignIn(download);
      status('export-status', words('source.export.reauth'), 'error');
      return;
    }
    status('export-status', exportRefusal(answer) ?? said(answer, words('source.export.download-failed')), 'error');
  } catch {
    status('export-status', said({ reason: 'network' }, ''), 'error');
  } finally {
    $('download').disabled = tooLargeNow();
  }
}

// ------------------------------------------------------------ the check, as soon as a file is chosen

async function chooseFile() {
  const file = $('file').files?.[0];
  // The same file may be chosen again (after fixing it).
  $('file').value = '';
  if (!file) return;
  // On to putting back: the line about the last download is put away (it said nothing of this file).
  showMedia();
  chosen = null;
  $('report').hidden = true;
  $('file-name').textContent = words('source.import.file-size', { name: file.name, size: sizeLabel(file.size) });
  const tooLarge = fileRefusal(file.size, info.limit);
  if (tooLarge) {
    status('import-status', tooLarge, 'error');
    return;
  }
  status('import-status', words('source.import.checking'));
  $('choose').disabled = true;
  try {
    const zip = await base64Of(file);
    chosen = { zip, name: file.name, plan: null };
    await check();
  } catch {
    status('import-status', words('source.import.read-failed'), 'error');
  } finally {
    $('choose').disabled = false;
    $('choose').textContent = words('source.import.choose-another');
  }
}

async function check() {
  const res = await call('/site-source/check', { zip: chosen.zip });
  if (!res.ok) {
    if (signedOut(res)) {
      offerSignIn(check);
      status('import-status', words('source.import.reauth-check'), 'error');
      return;
    }
    status('import-status', zipRefusal(res, info.limit) ?? said(res, words('source.import.check-failed')), 'error');
    return;
  }
  showReport(res);
  status('import-status', '');
}

function base64Of(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result).replace(/^data:[^,]*,/, ''));
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(file);
  });
}

function showReport(res) {
  chosen.plan = res.plan;
  $('report-title').textContent = words('source.import.report-title');
  $('summary').textContent = summaryLine(res.items);
  $('groups').replaceChildren(...groupItems(res.items).map(groupBlock));
  const n = importable(res.items);
  $('run').hidden = false;
  $('run').disabled = n === 0;
  $('run').textContent = n > 0 ? words('source.import.run-count', { count: n }) : words('source.import.run');
  const pictures = (res.items ?? []).some((it) => it.kind === 'media' && it.state === 'new');
  $('run-note').textContent = words(n === 0 ? 'source.import.run-note.none' : pictures ? 'source.import.run-note.media' : 'source.import.run-note');
  $('report').hidden = false;
}

// One group of the check: a heading and its files. The unchanged ones are folded (there may be hundreds).
function groupBlock(group) {
  const list = document.createElement('ul');
  list.className = 'post-list';
  list.append(...group.items.map((item) => itemRow(item)));
  const title = words('source.import.group-title', { title: group.title, count: group.items.length });
  if (group.key === 'same') {
    const details = document.createElement('details');
    details.className = 'source-group';
    const summary = document.createElement('summary');
    summary.textContent = title;
    details.append(summary, list);
    return details;
  }
  const box = document.createElement('section');
  box.className = `source-group${group.key === 'problem' ? ' problem' : ''}`;
  const heading = document.createElement('h4');
  heading.textContent = title;
  box.append(heading, list);
  return box;
}

function itemRow(item, note = itemNote(item)) {
  const li = document.createElement('li');
  const head = document.createElement('span');
  head.className = 'post-side';
  const name = document.createElement('span');
  name.className = 'post-title';
  name.textContent = itemLabel(item);
  head.append(name);
  li.append(head);
  if (item.file && itemLabel(item) !== item.file && !itemLabel(item).endsWith(item.file)) {
    const file = document.createElement('span');
    file.className = 'source-file';
    file.textContent = item.file;
    li.append(file);
  }
  if (note) {
    const p = document.createElement('p');
    p.className = `source-note${['error', 'conflict', 'refused', 'failed'].includes(item.state) ? ' problem' : ''}`;
    p.textContent = note;
    li.append(p);
  }
  return li;
}

// ------------------------------------------------------------ putting it back

async function run() {
  if (!chosen?.plan) return;
  $('run').disabled = true;
  $('choose').disabled = true;
  status('import-status', words('source.import.running'));
  const res = await call('/site-source/import', { zip: chosen.zip, plan: chosen.plan });
  $('choose').disabled = false;
  if (res.ok) {
    showResult(res);
    return;
  }
  if (res.reason === 'plan-changed') {
    showReport(res);
    status('import-status', words('source.import.plan-changed'), 'error');
    return;
  }
  $('run').disabled = false;
  if (signedOut(res)) {
    offerSignIn(run);
    status('import-status', words('source.import.reauth-run'), 'error');
    return;
  }
  status('import-status', zipRefusal(res, info.limit) ?? said(res, words('source.import.failed')), 'error');
}

function showResult(res) {
  chosen = null;
  $('report-title').textContent = words('source.import.result-title');
  $('summary').textContent = resultLine(res);
  const failed = (res.results ?? []).filter((r) => r.state === 'failed');
  const done = (res.results ?? []).filter((r) => r.state === 'done');
  const blocks = [];
  if (failed.length > 0) blocks.push(resultBlock(words('source.import.result-group-failed'), failed, true));
  if (done.length > 0) blocks.push(resultBlock(words('source.import.result-group-done'), done, false));
  const back = document.createElement('p');
  const link = Object.assign(document.createElement('a'), { className: 'link', href: 'posts.html', textContent: words('source.import.back-to-posts') });
  back.append(link);
  blocks.push(back);
  $('groups').replaceChildren(...blocks);
  $('run').hidden = true;
  $('run-note').textContent = '';
  // A time limit the server cannot extend (installer.md §16.1): the pages' rewrite may stop halfway.
  const cut = typeof res.timeLimit?.note === 'string' ? res.timeLimit.note : '';
  const statusText = failed.length > 0
    ? words(cut ? 'source.import.status-failed-note' : 'source.import.status-failed', { count: failed.length, ...(cut ? { note: cut } : {}) })
    : words(cut ? 'source.import.status-done-note' : 'source.import.status-done', cut ? { note: cut } : {});
  status('import-status', statusText, failed.length > 0 ? 'error' : 'ok');
}

function resultBlock(title, results, problem) {
  const box = document.createElement('section');
  box.className = `source-group${problem ? ' problem' : ''}`;
  const heading = document.createElement('h4');
  heading.textContent = words('source.import.group-title', { title, count: results.length });
  const list = document.createElement('ul');
  list.className = 'post-list';
  list.append(...results.map((r) => itemRow(r, problem ? failedWords(r) : '')));
  box.append(heading, list);
  return box;
}
