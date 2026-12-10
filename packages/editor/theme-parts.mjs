// The part of 「WordPress からインポート」 that makes a block theme's header and footer the site's
// drafts (docs/design/theme-import.md §11): the theme's parts and patterns are chosen, converted by the
// server at once (nothing written), shown with what each site's part is now, what would happen to it,
// what could not be converted and a preview; then written as drafts. The server decides who may
// (admins) and writes; words read from the files are only ever shown as text, and the preview is a
// frame of the page's own drawing, inert.

import { createRenderer } from '../source/js/render.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { h, status, text } from './admin-dom.mjs';
import { groupNotes, refusalWords } from './import-core.mjs';
import { call, offerSignIn, signedOut } from './session.mjs';
import {
  actionWords, AREA_WORDS, canImport, confirmNeeded, ignoredLines, importBody, nowWords, partFiles, partHref, previewSources, resultLines, themeFilesProblem, themeSummary,
} from './theme-parts-core.mjs';

const $ = (id) => document.getElementById(id);
const fetchText = (p) => fetch(p, { cache: 'no-store' }).then((r) => {
  if (!r.ok) throw new Error(`${p}: ${r.status}`);
  return r.text();
});
// The preview shows the parts as published, inert: Html and embeds as frames, nothing else loaded.
const PREVIEW_CSS = '.wge-edit-raw { padding: 12px; border: 1px dashed currentColor; font: 12px ui-monospace, monospace; opacity: 0.7; } .wpi-preview-main { padding: 24px 16px; color: #6b6b6b; font: 14px/1.6 system-ui, sans-serif; text-align: center; border-block: 1px dashed #c8c8c8; }';

let limits;
// The files as sent (name and text), the check's report, the parts confirmed, and whether a request is out.
let files = null;
let report = null;
const confirmed = new Set();
let busy = false;
let drawing = null;

/** Shows the section when the server answers for it (an admin, the site on its own); else leaves it hidden. */
export async function setUpThemeParts() {
  const state = await call('/import/theme-parts');
  if (!state.ok) return;
  limits = state.limits;
  $('theme').hidden = false;
  if (state.refused) {
    status($('theme-status'), state.refused, 'error');
    $('theme-files').disabled = true;
    return;
  }
  if (!state.available) {
    // As the server refuses one (WpThemeParts: import-unavailable).
    status($('theme-status'), 'このサーバーの PHP には、テーマのファイルを読む機能が無いため、インポートできません。サーバー管理者に相談してください（詳細: PHP の拡張 DOM）。', 'error');
    $('theme-files').disabled = true;
    return;
  }
  $('theme-files').addEventListener('change', () => chosen());
  $('theme-run').addEventListener('click', () => run());
}

// ------------------------------------------------------------ the check

async function chosen() {
  const list = [...$('theme-files').files];
  files = null;
  report = null;
  confirmed.clear();
  $('theme-check').hidden = true;
  $('theme-result').hidden = true;
  if (list.length === 0) return;
  const problem = themeFilesProblem(list, limits);
  noteFiles(problem);
  if (problem) return;
  try {
    files = await Promise.all(list.map(async (f) => ({ name: f.name, text: await f.text() })));
  } catch {
    status($('theme-status'), 'ファイルを読めませんでした。もう一度選択してください。', 'error');
    return;
  }
  await check(undefined);
}

/** Asks the server to convert the files (assign: which file is the header and the footer; undefined lets it tell by their names). */
async function check(assign) {
  if (files === null) return;
  busy = true;
  $('theme-files').disabled = true;
  status($('theme-status'), 'ヘッダー・フッターを変換して、事前チェックしています…');
  const res = await call('/import/theme-parts', { files, dryRun: true, ...(assign === undefined ? {} : { assign }) });
  busy = false;
  $('theme-files').disabled = false;
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(() => check(assign));
    status($('theme-status'), refusalWords(res), 'error');
    $('theme-check').hidden = true;
    return;
  }
  status($('theme-status'), '');
  report = res;
  for (const id of [...confirmed]) if (!confirmNeeded(report).some((p) => p.id === id)) confirmed.delete(id);
  showCheck(assign === undefined);
}

function noteFiles(problem) {
  $('theme-files-note').textContent = problem ?? '選択すると、変換した結果を事前チェックします（まだ下書きは作成しません）。';
  $('theme-files-note').classList.toggle('problem', problem !== null);
  $('theme-files').setAttribute('aria-invalid', String(problem !== null));
}

function showCheck(first) {
  $('theme-summary').replaceChildren(...themeSummary(report).map((line) => text('li', '', line)));
  $('theme-parts').replaceChildren(...report.parts.map(partBlock));
  const ignored = ignoredLines(report);
  $('theme-ignored').replaceChildren(...(ignored.length > 0 ? [h('details', { class: 'wpi-more' }, text('summary', '', `読み込まなかったファイル（${ignored.length} 個）`), h('ul', { class: 'wpi-summary' }, ignored.map((line) => text('li', '', line))))] : []));
  drawPreview();
  $('theme-run').textContent = '下書きとしてインポート';
  updateRun();
  $('theme-check').hidden = false;
  if (first) $('theme-check-title').focus();
}

/** One site's part: which file it is made from, what it is now, what would happen, what was not converted. */
function partBlock(part) {
  const name = AREA_WORDS[part.area];
  const select = h('select', { id: `theme-${part.area}-file` },
    h('option', { value: '', text: `${name}は変更しない` }),
    partFiles(report).map((file) => h('option', { value: file, text: file })));
  select.value = part.file ?? '';
  select.addEventListener('change', () => {
    const assign = { ...report.assign, [part.area]: select.value === '' ? null : select.value };
    check(assign);
  });
  const children = [
    h('div', { class: 'form-field' }, h('label', { for: select.id, text: `${name}にするファイル` }), select),
    text('p', 'wpi-detail', nowWords(part.area, part.now)),
    text('p', part.action === 'refused' ? 'wpi-action problem' : 'wpi-action', actionWords(part)),
  ];
  if (part.action === 'replace' && part.confirm) {
    const box = h('input', { type: 'checkbox', id: `theme-${part.area}-replace`, checked: confirmed.has(part.id) });
    box.addEventListener('change', () => {
      if (box.checked) confirmed.add(part.id);
      else confirmed.delete(part.id);
      updateRun();
    });
    children.push(h('label', { class: 'wpi-confirm', for: box.id }, box, `今の${name}の下書きを置き換える`));
  }
  const notes = groupNotes(part.notes ?? []);
  const images = part.imageCount ?? 0;
  if (notes.length > 0 || images > 0) {
    const items = notes.map((g) => h('li', {}, text('strong', '', g.label), `（${g.count} か所）：${g.message}`, ...(g.details.length > 0 ? [text('span', 'wpi-detail', g.details.join(' ／ '))] : [])));
    if (images > 0) items.unshift(h('li', {}, text('strong', '', '仮の写真'), `（${images} 枚）：公開する前に、本物の画像に差し替えてください。`));
    const count = (part.notes ?? []).length + images;
    children.push(h('details', { class: 'wpi-more', open: part.action === 'refused' }, text('summary', '', `変換できなかった箇所（${count} か所）`), h('ul', { class: 'wpi-notes' }, items)));
  }
  return h('fieldset', { class: 'wpi-part' }, h('legend', { text: name }), ...children);
}

function updateRun() {
  const can = canImport(report, confirmed);
  // Not "disabled": the button keeps its place in the order of Tab, and says why when pressed.
  $('theme-run').setAttribute('aria-disabled', String(!can.ok));
  status($('theme-run-status'), can.reason);
}

// ------------------------------------------------------------ the preview

async function drawPreview() {
  const sources = previewSources(report);
  const frame = $('theme-preview');
  try {
    drawing ??= Promise.all([
      fetchText('../source/schema.json').then(JSON.parse),
      fetchText('../source/theme.json').catch(() => fetchText('../source/theme.default.json')).then(JSON.parse),
      fetchText('../source/render/base.css'),
    ]).then(([schema, theme, baseCss]) => ({ sf: createSourceFormat(schema), renderer: createRenderer(schema, theme, baseCss) }));
    const { sf, renderer } = await drawing;
    const part = (tag, cls, source) => (source === null ? '' : `<${tag} class="${cls}">\n${renderer.renderFragment(sf.parse(source), '  ', { inert: true })}</${tag}>`);
    frame.srcdoc = [
      '<!doctype html><html lang="ja"><head><meta charset="utf-8">',
      `<style>${renderer.stylesheet({ forms: true })}${PREVIEW_CSS}</style></head><body>`,
      part('header', 'wge-site-header', sources.header),
      '<main class="wge-page"><p class="wpi-preview-main">ページの本文</p></main>',
      part('footer', 'wge-site-footer', sources.footer),
      '</body></html>',
    ].join('\n');
  } catch {
    drawing = null;
    frame.srcdoc = '<!doctype html><html lang="ja"><body style="font: 14px/1.6 system-ui, sans-serif; padding: 12px">プレビューを表示できませんでした。下書きとしてインポートしたあと、エディタで確認してください。</body></html>';
  }
}

// The preview is inert (its links are neither pressed nor stops of Tab: it shows how the parts look),
// and as tall as what it shows, so that nothing in it needs scrolling.
$('theme-preview').addEventListener('load', (event) => {
  const frame = event.target;
  const doc = frame.contentDocument;
  if (!doc) return;
  doc.addEventListener('click', (e) => e.preventDefault());
  const fit = () => {
    frame.style.height = `${Math.min(3000, Math.max(120, doc.documentElement.scrollHeight))}px`;
  };
  fit();
  // A picture drawn later, and the frame's own width changing (a phone turned), change its height.
  for (const img of doc.images) if (!img.complete) img.addEventListener('load', fit, { once: true });
  new ResizeObserver(fit).observe(doc.body);
});

// ------------------------------------------------------------ the import

async function run() {
  if (busy || report === null) return;
  const can = canImport(report, confirmed);
  if (!can.ok) {
    status($('theme-run-status'), can.reason, 'error');
    return;
  }
  busy = true;
  $('theme-files').disabled = true;
  $('theme-run').setAttribute('aria-disabled', 'true');
  $('theme-run').textContent = 'インポートしています…';
  status($('theme-run-status'), '');
  const res = await call('/import/theme-parts', importBody(files, report, confirmed));
  busy = false;
  $('theme-files').disabled = false;
  $('theme-run').textContent = '下書きとしてインポート';
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(run);
    updateRun();
    status($('theme-run-status'), refusalWords(res), 'error');
    return;
  }
  files = null;
  report = null;
  confirmed.clear();
  $('theme-files').value = '';
  noteFiles(null);
  $('theme-check').hidden = true;
  $('theme-result-lines').replaceChildren(...resultLines(res).map((line) => text('li', '', line)));
  $('theme-result-open').replaceChildren(...(res.written ?? []).map((w) => h('a', { class: 'link', href: partHref(w.id), text: `${AREA_WORDS[w.area]}をエディタで開く` })));
  $('theme-result').hidden = false;
  $('theme-result-title').focus();
}
