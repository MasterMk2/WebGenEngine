// The admins' page 「WordPress からインポート」 (docs/design/wp-import.md §7; a block theme's header and
// footer are its own part, theme-parts.mjs, theme-import.md §11): a WordPress export is
// chosen, checked at once (nothing written), then taken in as drafts; the report says, page by page,
// what to fix by hand, with the pictures' old addresses, the old and new addresses, and what was not
// taken in. Past imports' reports open again. The server decides who may (admins) and writes; words
// read from the export are only ever shown as text. The migration plugin's zip (classic-theme-import.md
// E3a) is the part classic-import.mjs, read with import() once a zip is chosen.

import { base64Of } from './media.mjs';
import { h, status, text } from './admin-dom.mjs';
import { call, enrollNeeded, firstCall, goToEnroll, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';
import {
  addressHint, addressRows, checkListLabel, editorHref, fileProblem, groupNotes, hasWork, imageRows, imagesOf, inSteps, itemMeta, madeItems, nextSteps, noPagesWords, otherItems, othersLines,
  redirectLines, refusalWords, runLabel, stepWords, summaryLines, termLines,
} from './import-core.mjs';

const $ = (id) => document.getElementById(id);
const fileNote = $('file-note').textContent;
// The file checked, its bytes as sent, and the check's report (null: none yet).
let checked = null;
let busy = false;
// The zip's part (classic-import.mjs), once read.
let zip = null;

const ping = await firstCall();
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === true) showAccount(ping.account);
// A block theme's header and footer (theme-parts.mjs): shown where the server answers for it.
import('./theme-parts.mjs').then((m) => m.setUpThemeParts()).catch(() => {});

const state = await call('/import');
if (!state.ok) {
  if (signedOut(state)) offerSignIn(() => location.reload());
  status($('status'), state.reason === 'forbidden' ? 'この画面は管理者だけが利用できます。' : said(state, 'このサーバーでは、WordPress からのインポートを利用できません。'), 'error');
  await new Promise(() => {});
}
if (!state.available) {
  // As the server refuses one (WpImport: import-unavailable).
  status($('status'), 'このサーバーの PHP には、エクスポートファイルを読む機能が無いため、インポートできません。サーバー管理者に相談してください（詳細: PHP の拡張 XMLReader と DOM）。', 'error');
} else if (state.refused) {
  $('status').replaceChildren(state.refused, ' ', h('a', { class: 'link', href: 'settings.html', text: 'サイト設定を開く' }));
  $('status').className = 'posts-status error';
} else {
  status($('status'), '');
  $('choose').hidden = false;
  // A time limit the server cannot extend (installer.md §16.1): said before a file is chosen.
  if (typeof state.timeLimit?.note === 'string') {
    $('time-note').textContent = state.timeLimit.note;
    $('time-note').hidden = false;
  }
  // A memory_limit the server cannot raise and small (installer.md §16.1, 2026-12-13): said the same way.
  if (typeof state.memoryLimit?.note === 'string') {
    $('memory-note').textContent = state.memoryLimit.note;
    $('memory-note').hidden = false;
  }
}
showRuns(state.runs);

$('file').addEventListener('change', () => check());
$('run').addEventListener('click', () => run());

// ------------------------------------------------------------ the check

async function check() {
  const file = $('file').files[0] ?? null;
  // A zip still being opened and converted is stopped (classic-theme-import.md §3.8, B15).
  zip?.cancelCheck();
  checked = null;
  $('check').hidden = true;
  $('result').hidden = true;
  $('zip-check').hidden = true;
  $('zip-result').hidden = true;
  if (!file) return;
  if (/\.zip$/i.test(file.name)) {
    checkZip(file);
    return;
  }
  const problem = fileProblem(file, state.limits?.bytes);
  noteFile(problem);
  if (problem) return;
  busy = true;
  $('file').disabled = true;
  status($('status'), `「${file.name}」を事前チェックしています…`);
  let data = '';
  try {
    data = await base64Of(file);
  } catch {
    finish();
    status($('status'), 'ファイルを読めませんでした。もう一度選択してください。', 'error');
    return;
  }
  // Where the server's time limit is short, in steps (wp-import.md §13): how far it is, said meanwhile.
  const res = await inSteps(call, { name: file.name, data, dryRun: true }, (s) => status($('status'), `「${file.name}」を事前チェックしています…（${stepWords(s)}）`));
  finish();
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(check);
    status($('status'), refusalWords(res), 'error');
    return;
  }
  status($('status'), '');
  checked = { name: file.name, data, report: res.report };
  showCheck(res.report);
}

function finish() {
  busy = false;
  $('file').disabled = false;
}

function noteFile(problem) {
  $('file-note').textContent = problem ?? fileNote;
  $('file-note').classList.toggle('problem', problem !== null);
  $('file').setAttribute('aria-invalid', String(problem !== null));
}

function showCheck(report) {
  fillCheck({ summary: $('check-summary'), label: $('check-more-label'), items: $('check-items') }, report);
  const work = hasWork(report);
  $('run').disabled = !work;
  $('run').textContent = '下書きとしてインポート';
  status($('run-status'), work ? '' : '作成するものが無いため、インポートできません。');
  $('check').hidden = false;
  $('check-title').focus();
}

/** A check's summary and its list of what is (and is not) made, in the elements given. */
function fillCheck(t, report) {
  t.summary.replaceChildren(...[...summaryLines(report, false), ...termLines(report.terms, false), ...redirectLines(report.redirects, false)].map((line) => text('li', '', line)));
  t.label.textContent = checkListLabel(report);
  // Pages to make but none listed (a report too large): said, as the result says it.
  const made = madeItems(report);
  t.items.replaceChildren(...(made.length === 0 && hasWork(report) ? [text('li', 'empty', noPagesWords(report))] : made.map((item) => pageLine(item, false))), ...otherItems(report).map(otherLine));
}

/** A check as new elements (each WXR file of the migration plugin's zip). */
function checkBlock(report) {
  const t = { summary: h('ul', { class: 'wpi-summary' }), label: h('summary', {}), items: h('ul', { class: 'post-list wpi-pages' }) };
  fillCheck(t, report);
  return [t.summary, h('details', { class: 'wpi-more' }, t.label, t.items)];
}

// ------------------------------------------------------------ the migration plugin's zip

/** The zip's part (classic-import.mjs), read the first time a zip is chosen; what it needs of this page is handed to it. */
async function checkZip(file) {
  try {
    zip ??= await import('./classic-import.mjs');
  } catch {
    status($('status'), '画面の一部を読み込めませんでした。再読み込みしてから、もう一度選択してください。', 'error');
    return;
  }
  noteFile(null);
  zip.checkZip(file, {
    limits: state.limits,
    checkBlock,
    resultBlock,
    // canChoose: another file may be chosen meanwhile (the zip opened and converted: choosing stops it).
    busy: (on, { canChoose = false } = {}) => {
      busy = on;
      $('file').disabled = on && !canChoose;
    },
    done: async () => {
      $('file').value = '';
      const again = await call('/import');
      if (again.ok) showRuns(again.runs);
    },
  });
}

// ------------------------------------------------------------ the import

async function run() {
  if (busy || checked === null) return;
  busy = true;
  $('run').disabled = true;
  $('file').disabled = true;
  $('run').textContent = 'インポートしています…';
  status($('run-status'), '');
  const res = await inSteps(call, { name: checked.name, data: checked.data, dryRun: false }, (s) => status($('run-status'), `インポートしています…（${stepWords(s)}）`));
  busy = false;
  $('file').disabled = false;
  if (!res.ok) {
    $('run').disabled = false;
    $('run').textContent = '下書きとしてインポート';
    if (signedOut(res)) offerSignIn(run);
    status($('run-status'), refusalWords(res), 'error');
    return;
  }
  checked = null;
  $('file').value = '';
  noteFile(null);
  $('check').hidden = true;
  showResult(res.report, true);
  const again = await call('/import');
  if (again.ok) showRuns(again.runs);
}

// ------------------------------------------------------------ the report

function showResult(report, justNow) {
  $('result-title').textContent = justNow ? 'インポートの結果' : `インポートの結果（${runLabel({ at: report.at, by: report.by, file: report.file.name, created: report.counts.create, already: report.counts.exists })}）`;
  fillResult({ summary: $('result-summary'), next: $('result-next'), pages: $('result-pages'), more: $('result-more') }, report);
  $('result').hidden = false;
  $('result-title').focus();
}

/** A result as new elements (each WXR file of the migration plugin's zip), its headings at `level`. */
function resultBlock(report, level = 'h4') {
  const t = { summary: h('ul', { class: 'wpi-summary' }), next: h('ol', { class: 'wpi-summary' }), pages: h('ul', { class: 'post-list wpi-pages' }), more: h('div', {}) };
  fillResult(t, report);
  return [t.summary, text(level, 'wpi-sub', '次にすること'), t.next, text(level, 'wpi-sub', '作成したページと修正が必要な箇所'), t.pages, t.more];
}

/** A result's summary, what to do next, the pages made and the rest, in the elements given. */
function fillResult(t, report) {
  t.summary.replaceChildren(...[...summaryLines(report, true), ...redirectLines(report.redirects, true)].map((line) => text('li', '', line)));
  t.next.replaceChildren(...nextSteps(report).map((line) => text('li', '', line)));
  const made = madeItems(report);
  t.pages.replaceChildren(...(made.length > 0 ? made.map((item) => pageLine(item, true)) : [text('li', 'empty', noPagesWords(report))]));
  const more = [];
  const others = otherItems(report);
  if (others.length > 0) {
    more.push(details(`作成しなかったもの（${others.length} 件）`, h('ul', { class: 'post-list wpi-pages' }, others.map(otherLine))));
  }
  const images = imageRows(report);
  if (images.length > 0) {
    more.push(details(`画像の一覧（${images.length} 枚）`, h('p', { class: 'posts-hint', text: '旧サイトの画像のアドレスです。WebGenEngine は旧サイトから画像を取得しません。旧サイトやお手元から画像を用意して、各ページの仮の写真を差し替えてください。' }),
      table(['ページ', '旧サイトの画像', '代替テキスト', '場所'], images.map((r) => [r.page, r.url || '（アドレスなし）', r.alt || '（なし）', r.where]), 'wpi-images')));
  }
  const addresses = addressRows(report);
  if (addresses.length > 0) {
    const changed = addresses.filter((r) => !r.same).length;
    // With the redirects made, the way to their list (redirects.html), where each can be deleted.
    const hint = h('p', { class: 'posts-hint' }, addressHint(report), ...(report.redirects ? [' ', h('a', { href: 'redirects.html', text: 'アドレスの転送を開く' })] : []));
    more.push(details(`アドレスの対応表（変わるもの ${changed} 件）`, hint,
      table(['ページ', 'WordPress のアドレス', '新しいアドレス', '変更'], addresses.map((r) => [r.title, r.old, r.address, r.same ? '同じ' : '変わる']), 'wpi-addresses')));
  }
  const left = othersLines(report.others);
  if (left.length > 0) more.push(details('インポートしなかったもの', h('ul', { class: 'wpi-summary' }, left.map((line) => text('li', '', line)))));
  const terms = termLines(report.terms, true);
  if (terms.length > 0) {
    more.push(details('カテゴリーとタグ', h('ul', { class: 'wpi-summary' }, terms.map((line) => text('li', '', line))),
      h('p', { class: 'posts-hint' }, '名前の変更や削除は「', h('a', { href: 'terms.html', text: 'カテゴリー・タグを管理' }), '」でできます。')));
  }
  t.more.replaceChildren(...more);
}

/** A page made (or to be made): its title (a link in the editor once made), its line, what to fix. */
function pageLine(item, made) {
  const gone = made && item.here === false;
  const title = made && !gone ? h('a', { href: editorHref(item), text: item.title }) : text('strong', '', item.title);
  const head = h('div', { class: 'wpi-page-head' }, title, text('span', 'wpi-meta', itemMeta(item)));
  const fixes = groupNotes(item.notes).map((g) => h('li', {},
    text('strong', '', g.label), `（${g.count} か所）：${g.message}`,
    ...(g.details.length > 0 ? [text('span', 'wpi-detail', g.details.join(' ／ '))] : [])));
  if (imagesOf(item) > 0) fixes.unshift(h('li', {}, text('strong', '', '仮の写真'), `（${imagesOf(item)} 枚）：公開する前に、本物の写真に差し替えてください。`));
  const body = fixes.length > 0 ? h('ul', { class: 'wpi-notes' }, fixes) : text('p', 'wpi-detail', '修正が必要な箇所はありません（公開する前に内容を確認してください）。');
  const state = gone ? text('p', 'wpi-detail problem', 'このページは今はありません（バックアップから復元したなど）。') : (made && item.trash ? text('p', 'wpi-detail', 'ゴミ箱にあります。') : null);
  return h('li', {}, head, state, body);
}

/** One not made: its title and why. */
function otherLine(item) {
  return h('li', {}, h('div', { class: 'wpi-page-head' }, text('strong', '', item.title), text('span', 'wpi-meta', itemMeta(item))), text('p', 'wpi-detail', item.message ?? ''));
}

function details(label, ...children) {
  return h('details', { class: 'wpi-more' }, text('summary', '', label), ...children);
}

/** A table (on a narrow screen each row stands as a block, each value after its column's name: editor.css). */
function table(heads, rows, kind) {
  return h('div', { class: 'wpi-scroll' }, h('table', { class: `wpi-table ${kind}` },
    h('thead', {}, h('tr', {}, heads.map((t) => h('th', { scope: 'col', text: t })))),
    h('tbody', {}, rows.map((row) => h('tr', {}, row.map((cell, i) => h('td', { 'data-label': heads[i], text: cell })))))));
}

// ------------------------------------------------------------ past imports

function showRuns(runs) {
  if (!Array.isArray(runs) || runs.length === 0) {
    $('history').hidden = true;
    return;
  }
  $('runs').replaceChildren(...runs.map((r) => {
    const open = h('button', { type: 'button', text: '結果を表示', onclick: () => openRun(r.run, open) });
    return h('li', {}, text('span', '', runLabel(r)), open);
  }));
  $('history').hidden = false;
}

async function openRun(n, button) {
  button.disabled = true;
  const res = await call(`/import/runs/${n}`);
  button.disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(() => openRun(n, button));
    status($('status'), said(res, 'このインポートの結果を読み込めませんでした。'), 'error');
    return;
  }
  $('check').hidden = true;
  showResult(res.report, false);
  $('result').scrollIntoView({ block: 'start' });
}
