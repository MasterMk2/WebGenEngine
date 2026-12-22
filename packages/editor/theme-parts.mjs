// The part of 「WordPress からインポート」 that makes a block theme's header, footer and layouts the
// site's drafts (docs/design/theme-import.md §11, §12): the theme's folder (or its parts and patterns)
// is chosen, with the site editor's templates and parts and the menus (wp_navigation, §14) read from an export here, converted by the
// server at once (nothing written), shown with what each site's part or layout is now, what would
// happen to it, what could not be converted and a preview; then written as drafts. The server decides
// who may (admins) and writes; words read from the files are only ever shown as text, and the preview
// is a frame of the page's own drawing: inert, sandboxed (no script) and under a CSP of its own, as the
// classic theme's (preview-core.mjs; import.html gives the frame its sandbox).

import { createRenderer } from '../source/js/render.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { h, status, text } from './admin-dom.mjs';
import { frameWords, previewParts } from './classic-import-core.mjs';
import { groupNotes, refusalWords } from './import-core.mjs';
import { previewDocument, previewFailed } from './preview-core.mjs';
import { call, offerSignIn, signedOut } from './session.mjs';
import {
  actionWords, AREA_WORDS, canImport, confirmNeeded, folderFiles, hasLayouts, ignoredLines, importBody, LAYOUT_AREAS, navigationBytes, navigationPosts, navigationsSent, navigationWords,
  nowWords, partFiles, partHref, partWords, previewPlan, previewSources, resultLines, sentences, siteEditorFiles, siteEditorWords, templateFiles, themeFilesProblem, themeSummary,
} from './theme-parts-core.mjs';
import { words, wordsParts } from './words.mjs';
import { BLOCK_HAND_KEY, GS_LIMITS, globalStylesOf, globalStylesWords, handOverBlock } from './wp-global-styles-core.mjs';

const $ = (id) => document.getElementById(id);
const fetchText = (p) => fetch(p, { cache: 'no-store' }).then((r) => {
  if (!r.ok) throw new Error(`${p}: ${r.status}`);
  return r.text();
});
/** An export read here at most (it is read whole in the browser; only its templates, parts and navigations are sent). */
const MAX_EXPORT = 100_000_000;
const INPUTS = ['theme-folder', 'theme-files', 'theme-wxr'];

let limits;
// The theme's files (name and text) and the site editor's, the check's report, the parts confirmed,
// and whether a request is out.
let themeFiles = null;
let editedFiles = [];
let report = null;
const confirmed = new Set();
let busy = false;
let drawing = null;
const files = () => (themeFiles === null ? null : [...themeFiles, ...editedFiles]);
// The export's menus (navigationPosts; theme-import.md §14), and those sent with the files chosen.
let navigations = null;
const navigationsNow = () => navigationsSent(navigations, files());
// The theme's colours and styles (theme-import.md §13), read here and handed to 「色・スタイル」, never
// sent: the folder's own theme.json ({ name, text }) or why not, the folder's name, and the export's posts.
let themeJson = null;
let themeJsonWhy = '';
let folderName = '';
let exportItems = null;
let siteTheme = '';
const disable = (yes) => {
  for (const id of INPUTS) $(id).disabled = yes;
};

/** Shows the section when the server answers for it (an admin, the site on its own); else leaves it hidden. */
export async function setUpThemeParts() {
  const state = await call('/import/theme-parts');
  if (!state.ok) return;
  limits = state.limits;
  $('theme').hidden = false;
  if (state.refused) {
    status($('theme-status'), state.refused, 'error');
    disable(true);
    return;
  }
  if (!state.available) {
    // As the server refuses one (WpThemeParts: import-unavailable).
    status($('theme-status'), words('theme-parts.unavailable'), 'error');
    disable(true);
    return;
  }
  $('theme-folder').addEventListener('change', () => chosen('theme-folder'));
  $('theme-files').addEventListener('change', () => chosen('theme-files'));
  $('theme-wxr').addEventListener('change', () => exportChosen());
  $('theme-preview-kind').addEventListener('change', () => drawPreview());
  $('theme-run').addEventListener('click', () => run());
  $('theme-colors-open').addEventListener('click', handColors);
}

// ------------------------------------------------------------ the colours and styles (theme-import.md §13)

/** The site editor's colours and styles of the theme, of the export chosen (globalStylesOf's). */
const colorsFound = () => globalStylesOf(exportItems ?? [], { folder: folderName, siteTheme });

/** What will be handed to 「色・スタイル」, said; the block shown once a folder or an export is chosen. */
function drawColors() {
  const found = colorsFound();
  const lines = [];
  if (themeJson !== null) lines.push(words('theme-parts.colors.from-folder'));
  else if (themeJsonWhy !== '') lines.push(themeJsonWhy);
  else if (folderName !== '') lines.push(words('theme-parts.colors.none-in-folder'));
  if (exportItems !== null) lines.push(globalStylesWords(found, themeJson !== null));
  const ready = themeJson !== null || found.item !== null;
  if (ready) lines.push(words('theme-parts.colors.how'));
  $('theme-colors').hidden = lines.length === 0;
  $('theme-colors-note').textContent = sentences(lines);
  $('theme-colors-open').setAttribute('aria-disabled', String(!ready));
  status($('theme-colors-status'), '');
}

/** The link to 「色・スタイル」: the texts put in this tab's sessionStorage first (theme.mjs reads and checks them again). */
function handColors(event) {
  const found = colorsFound();
  if (themeJson === null && found.item === null) {
    event.preventDefault();
    return;
  }
  try {
    sessionStorage.setItem(BLOCK_HAND_KEY, handOverBlock({ theme: themeJson, user: found.item === null ? null : { theme: found.theme, text: found.item.text } }, Date.now()));
  } catch {
    event.preventDefault();
    status($('theme-colors-status'), words('theme-parts.colors.no-hand-over'), 'error');
  }
}

/** The folder's own theme.json read (a theme file's size at most), or why not. */
async function readThemeJson(file) {
  themeJson = null;
  themeJsonWhy = '';
  if (file === null) return;
  if (!(file.size <= GS_LIMITS.bytes)) {
    themeJsonWhy = words('theme-parts.colors.too-large');
    return;
  }
  try {
    themeJson = { name: 'theme.json', text: await file.text() };
  } catch {
    themeJsonWhy = words('theme-parts.colors.unread');
  }
}

// ------------------------------------------------------------ the check

/** The theme's files chosen: a folder whole (its parts, templates and patterns), or files (parts and patterns). */
async function chosen(from) {
  const input = $(from);
  const other = from === 'theme-folder' ? 'theme-files' : 'theme-folder';
  $(other).value = '';
  themeFiles = null;
  report = null;
  confirmed.clear();
  $('theme-check').hidden = true;
  $('theme-result').hidden = true;
  const all = [...input.files];
  // The colours of a folder chosen before are not this choice's.
  themeJson = null;
  themeJsonWhy = '';
  folderName = '';
  if (all.length === 0) {
    drawColors();
    return;
  }
  // A folder: only what the server reads of a theme, named with its folder; its own theme.json read here apart.
  const folder = from === 'theme-folder' ? folderFiles(all.map((f) => ({ name: f.name, path: f.webkitRelativePath, size: f.size, file: f }))) : null;
  if (folder !== null) {
    folderName = folder.folder;
    await readThemeJson(folder.theme === null ? null : folder.theme.file);
  }
  drawColors();
  const list = folder !== null
    ? folder.picked.map((p) => ({ name: p.name, size: p.file.size, file: p.file.file }))
    : all.map((f) => ({ name: f.name, size: f.size, file: f }));
  const problem = list.length === 0
    ? words('theme-parts.problem.no-folders')
    : themeFilesProblem([...list, ...editedFiles.map((f) => ({ name: f.name, size: new TextEncoder().encode(f.text).length }))], limits);
  noteFiles(problem);
  if (problem) return;
  try {
    themeFiles = await Promise.all(list.map(async (f) => ({ name: f.name, text: await f.file.text() })));
  } catch {
    status($('theme-status'), words('import.file.unread'), 'error');
    return;
  }
  if (!sendable()) return;
  await check(undefined);
}

/** An export chosen: its site editor's templates and parts, read here, used before the theme's files. */
async function exportChosen() {
  const file = $('theme-wxr').files[0];
  editedFiles = [];
  exportItems = null;
  siteTheme = '';
  navigations = null;
  if (file === undefined) {
    noteExport(null);
  } else if (file.size > MAX_EXPORT) {
    noteExport(words('theme-parts.wxr-too-large'), true);
  } else {
    let read = null;
    try {
      read = siteEditorItems(await file.text());
    } catch {
      read = null;
    }
    if (read === null) {
      noteExport(words('theme-parts.wxr-unread'), true);
    } else {
      const taken = siteEditorFiles(read.items, limits);
      editedFiles = taken.files;
      exportItems = read.items;
      siteTheme = taken.theme ?? '';
      // Its menus (theme-import.md §14): sent with the files, those they name and the newest.
      navigations = navigationPosts(read.items, read.site, limits);
      noteExport(sentences([siteEditorWords(taken), navigationWords(navigations)]));
    }
  }
  drawColors();
  // Chosen again by their names: a template the site editor made (none in the theme) is then used.
  if (themeFiles !== null && sendable()) await check(undefined);
}

/**
 * Whether the files and the export's menus they take may be sent together (their bytes within the limit,
 * as the server weighs them); else why not, said under the files.
 */
function sendable() {
  const all = files() ?? [];
  const problem = themeFilesProblem(all.map((f) => ({ name: f.name, size: new TextEncoder().encode(f.text).length })), limits, navigationBytes(navigationsNow()));
  if (problem) noteFiles(problem);
  return problem === null;
}

/**
 * An export's posts as the site editor's templates, parts and styles and its menus are read of them (type,
 * slug, status, theme: its wp_theme's slug, themeName: its name, which WordPress looks the styles up by;
 * id, title, date, text), and the site's addresses (blog: wp:base_blog_url, link: the channel's, site:
 * wp:base_site_url; theme-import.md §14.3); null where it is not XML.
 */
function siteEditorItems(xml) {
  const doc = new DOMParser().parseFromString(xml, 'application/xml');
  if (doc.getElementsByTagName('parsererror').length > 0) return null;
  const one = (el, tag) => el.getElementsByTagName(tag)[0]?.textContent ?? '';
  const channel = doc.getElementsByTagName('channel')[0];
  const own = (tag) => [...(channel?.children ?? [])].find((el) => el.tagName === tag)?.textContent.trim() ?? '';
  const items = [...doc.getElementsByTagName('item')].map((item) => {
    const theme = [...item.getElementsByTagName('category')].find((c) => c.getAttribute('domain') === 'wp_theme');
    return {
      type: one(item, 'wp:post_type'), slug: one(item, 'wp:post_name'), status: one(item, 'wp:status'), theme: theme ? theme.getAttribute('nicename') || theme.textContent : '', themeName: theme ? theme.textContent : '',
      id: one(item, 'wp:post_id').trim(), title: one(item, 'title'), date: one(item, 'wp:post_date'), text: one(item, 'content:encoded'),
    };
  });
  return { items, site: { blog: own('wp:base_blog_url'), link: own('link'), site: own('wp:base_site_url') } };
}

function noteExport(line, problem = false) {
  $('theme-wxr-note').textContent = line ?? words('theme-parts.wxr-hint');
  $('theme-wxr-note').classList.toggle('problem', problem);
  $('theme-wxr').setAttribute('aria-invalid', String(problem));
}

/** Asks the server to convert the files (assign: which file is the header, the footer, each layout; undefined lets it tell by their names). */
async function check(assign) {
  const sent = files();
  if (sent === null) return;
  busy = true;
  disable(true);
  status($('theme-status'), words('theme-parts.checking'));
  const navs = navigationsNow();
  const res = await call('/import/theme-parts', { files: sent, dryRun: true, ...(assign === undefined ? {} : { assign }), ...(navs === undefined ? {} : { navigations: navs }) });
  busy = false;
  disable(false);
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
  $('theme-files-note').textContent = problem ?? words('theme-parts.files-hint');
  $('theme-files-note').classList.toggle('problem', problem !== null);
  for (const id of ['theme-folder', 'theme-files']) $(id).setAttribute('aria-invalid', String(problem !== null));
}

function showCheck(first) {
  $('theme-summary').replaceChildren(...themeSummary(report).map((line) => text('li', '', line)));
  $('theme-parts').replaceChildren(...report.parts.map(partBlock));
  const ignored = ignoredLines(report);
  $('theme-ignored').replaceChildren(...(ignored.length > 0 ? [h('details', { class: 'wpi-more' }, text('summary', '', words('theme-parts.ignored.list', { count: ignored.length })), h('ul', { class: 'wpi-summary' }, ignored.map((line) => text('li', '', line))))] : []));
  $('theme-preview-pick').hidden = !hasLayouts(report);
  drawPreview();
  $('theme-run').textContent = words('import.start');
  updateRun();
  $('theme-check').hidden = false;
  if (first) $('theme-check-title').focus();
}

/** One site's part, layout or sidebar: which file it is made from, what it is now, what would happen, what was not converted. */
function partBlock(part) {
  const name = partWords(part);
  const key = part.area === 'part' ? `part-${part.name}` : part.area;
  const children = [];
  if (part.area === 'part') {
    children.push(text('p', 'wpi-detail', words('theme-parts.part.sidebar', { file: part.file ?? '' })));
  } else {
    const layout = LAYOUT_AREAS.includes(part.area);
    const select = h('select', { id: `theme-${key}-file` },
      h('option', { value: '', text: words('theme-parts.part.keep', { part: name }) }),
      (layout ? templateFiles(report) : partFiles(report)).map((file) => h('option', { value: file, text: file })));
    select.value = part.file ?? '';
    select.addEventListener('change', () => {
      const assign = { ...report.assign, [part.area]: select.value === '' ? null : select.value };
      check(assign);
    });
    children.push(h('div', { class: 'form-field' }, h('label', { for: select.id, text: words(layout ? 'theme-parts.part.from-template' : 'theme-parts.part.from-file', { part: name }) }), select));
  }
  children.push(text('p', 'wpi-detail', nowWords(part.area, part.now, name)));
  children.push(text('p', part.action === 'refused' ? 'wpi-action problem' : 'wpi-action', actionWords(part)));
  if (part.action === 'replace' && part.confirm) {
    const box = h('input', { type: 'checkbox', id: `theme-${key}-replace`, checked: confirmed.has(part.id) });
    box.addEventListener('change', () => {
      if (box.checked) confirmed.add(part.id);
      else confirmed.delete(part.id);
      updateRun();
    });
    children.push(h('label', { class: 'wpi-confirm', for: box.id }, box, words('theme-parts.part.replace', { part: name })));
  }
  const notes = groupNotes(part.notes ?? []);
  const images = part.imageCount ?? 0;
  if (notes.length > 0 || images > 0) {
    const items = notes.map((g) => h('li', {}, wordsParts('import.fix.line', { label: text('strong', '', g.label), count: g.count, message: g.message }),
      ...(g.details.length > 0 ? [text('span', 'wpi-detail', g.details.join(words('import.fix.detail-separator')))] : [])));
    if (images > 0) items.unshift(h('li', {}, wordsParts('theme-parts.part.placeholder-line', { label: text('strong', '', words('import.fix.placeholder')), count: images })));
    const count = (part.notes ?? []).length + images;
    children.push(h('details', { class: 'wpi-more', open: part.action === 'refused' }, text('summary', '', words('theme-parts.part.unconverted', { count })), h('ul', { class: 'wpi-notes' }, items)));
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
  const frame = $('theme-preview');
  try {
    drawing ??= Promise.all([
      fetchText('../source/schema.json').then(JSON.parse),
      fetchText('../source/theme.json').catch(() => fetchText('../source/theme.default.json')).then(JSON.parse),
      fetchText('../source/render/base.css'),
    ]).then(([schema, theme, baseCss]) => ({ sf: createSourceFormat(schema), renderer: createRenderer(schema, theme, baseCss) }));
    const { sf, renderer } = await drawing;
    const layouts = hasLayouts(report);
    let parts;
    let options = { inert: true };
    if (!layouts) {
      // The parts as published, inert: Html and embeds as frames (placeholders), nothing else loaded.
      const sources = previewSources(report);
      parts = { header: sources.header, main: null, note: words('theme-parts.preview.body'), footer: sources.footer };
      $('theme-preview-note').textContent = words('theme-parts.preview.note');
    } else {
      // A layout as the server puts a page in it (as the classic theme's preview, classic-theme-import.md
      // §2.9.7): its sidebars in place of their Parts, the page's body as a band where its Content is,
      // and each box the server fills as a frame with sample words.
      parts = previewParts(previewPlan(report), $('theme-preview-kind').value);
      const defs = Object.fromEntries(parts.sidebars.map((s) => [s.name, sf.parse(s.source)]));
      options = { inert: true, parts: defs, partsLenient: true, layoutLabel: frameWords, contentHtml: `<p class="wpi-preview-main">${parts.content}</p>` };
      $('theme-preview-note').textContent = parts.main === null ? parts.explain : sentences([parts.explain, words('theme-parts.preview.layout-note')]);
    }
    frame.srcdoc = previewDocument(parts, { fragment: (source) => renderer.renderFragment(sf.parse(source), '  ', options), stylesheet: renderer.stylesheet({ forms: true, layout: layouts }) });
  } catch {
    drawing = null;
    frame.srcdoc = previewFailed(words('theme-parts.preview.failed'));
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
  disable(true);
  $('theme-run').setAttribute('aria-disabled', 'true');
  $('theme-run').textContent = words('import.running');
  status($('theme-run-status'), '');
  const res = await call('/import/theme-parts', importBody(files(), report, confirmed, navigationsNow()));
  busy = false;
  disable(false);
  $('theme-run').textContent = words('import.start');
  if (!res.ok) {
    if (signedOut(res)) offerSignIn(run);
    updateRun();
    status($('theme-run-status'), refusalWords(res), 'error');
    return;
  }
  themeFiles = null;
  editedFiles = [];
  navigations = null;
  report = null;
  confirmed.clear();
  for (const id of INPUTS) $(id).value = '';
  noteFiles(null);
  noteExport(null);
  $('theme-check').hidden = true;
  const byId = new Map((res.parts ?? []).map((p) => [p.id, p]));
  $('theme-result-lines').replaceChildren(...resultLines(res).map((line) => text('li', '', line)));
  $('theme-result-open').replaceChildren(...(res.written ?? []).map((w) => h('a', { class: 'link', href: partHref(w.id), text: words('theme-parts.open', { part: byId.has(w.id) ? partWords(byId.get(w.id)) : AREA_WORDS[w.area] }) })));
  $('theme-result').hidden = false;
  $('theme-result-title').focus();
}
