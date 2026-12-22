// The part of 「WordPress からインポート」 that takes the migration plugin's zip (docs/design/classic-theme-
// import.md §3.5, E3a, E3b): the zip opened and checked in the browser, the classic theme's look
// inferred there; the posts and pages checked by the import as it is (each WXR file with the table of
// addresses and Yoast SEO's data), the drafts of the header, the footer, the layouts and their sidebars
// by the server; then what the admin chose written as drafts (never published) and the theme's values
// handed to 「色・スタイル」. The top page's body is WordPress's front page's (the import of the posts and
// pages), never the theme's (§2.9.6 の 1).
// Read by import.mjs with import() once a zip is chosen. What is read from the zip is only ever shown
// as text, the measured pages as outlines of lines and words (never their HTML), and the preview is a
// frame of WebGenEngine's own drawing: inert, sandboxed (no script) and under a CSP of its own. The work
// without the DOM is classic-import-core.mjs's; the zip is opened and converted in a module Worker
// (classic-worker.mjs, classic-work-core.mjs: §3.8, B15), or on the page where no Worker can be had.

import { createRenderer } from '../source/js/render.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { acfBytes, acfData, acfEmpty, acfPlan, acfReports, acfSource, dataMade, fileWants, newChoices, probeData, sectionName, summariesOf, withoutDataTypes } from './acf-import-core.mjs';
import * as acfUi from './acf-import.mjs';
import { h, newId, status, text } from './admin-dom.mjs';
import { cf7Of, FORMS_REFUSAL, isFormsRefusal } from './cf7-import-core.mjs';
import * as cf7Ui from './cf7-import.mjs';
import { HAND_KEY, handOver } from './classic-handoff-core.mjs';
import {
  anyDraft, checkedItems, contentTotals, dayWords, DRAFT_AREAS, draftChoices, frameWords, frontPageOf, frontPageWords, PAGE_WORDS, pluginLines, PREVIEW_FAILED,
  PREVIEW_SANDBOX, previewDocument, previewParts, refusedLines, RENAME_ROUNDS, renameSidebars, restWords, sourcesOf, tooLargeOf, tooLargeWords, writePlan, wxrBody, wxrSends,
} from './classic-import-core.mjs';
import { listed, quotable, sentences } from './classic-theme-core.mjs';
import { startWork } from './classic-work-core.mjs';
import { inSteps, refusalWords, sizeLabel, stepWords } from './import-core.mjs';
import { base64Of } from './media.mjs';
import { call, offerSignIn, signedOut } from './session.mjs';
import { keyWords, themeFields, themeGroups } from './theme-core.mjs';
import { endSentence, fontNames, words, wordsLang } from './words.mjs';

const $ = (id) => document.getElementById(id);
const fetchText = (p) => fetch(p, { cache: 'no-store' }).then((r) => {
  if (!r.ok) throw new Error(`${p}: ${r.status}`);
  return r.text();
});
const WIDTH_WORDS = { 1280: words('classic.show.desktop'), 375: words('classic.show.phone') };

// From import.mjs: the server's limits, its check and result as elements, busy, and what to do after.
let ctx = null;
// The zip checked: { file, checked, plan, sends, tooLarge, reports, parts, partsWhy, assets, front, cf7,
// site, acf (ACF's state: acfCheck) }. checked and plan as classic-work-core.mjs's forScreen gives them
// (no measured pages; each page's outline instead).
let cur = null;
// The zip being opened and converted ({ cancelled, task: startWork's }), until the server is asked.
let work = null;
// What is shown: the kind of page and the width.
let view = { kind: 'front', width: 1280, mark: null };
let assetsLoaded = null;

/** The schema, the default theme, the site's theme, the fonts and the stylesheet's base, read once. */
function loadAssets() {
  assetsLoaded ??= Promise.all([
    fetchText('../source/schema.json').then(JSON.parse),
    fetchText('../source/theme.default.json').then(JSON.parse),
    fetchText('../source/theme.json').then(JSON.parse).catch(() => null),
    fetchText('../source/fonts.json').then((t) => fontNames(JSON.parse(t)).fonts ?? null).catch(() => null),
    fetchText('../source/render/base.css'),
  ]).then(([schema, defaults, theme, fonts, baseCss]) => ({ schema, defaults, current: theme ?? defaults, fonts, baseCss, sf: createSourceFormat(schema) }));
  assetsLoaded.catch(() => {
    assetsLoaded = null;
  });
  return assetsLoaded;
}

// ------------------------------------------------------------ the check

// (Named by the screen's language: the Worker has no cookie to read it from, words.mjs.)
const newWorker = () => (typeof Worker === 'function' ? new Worker(new URL('./classic-worker.mjs', import.meta.url), { type: 'module', name: wordsLang() }) : null);

/**
 * The zip being opened and converted stopped (another file chosen, or none, or the page left): its
 * Worker ended, the file can be chosen again and the words of its progress go. What the server is
 * asked after (the check of the posts and pages) is not stopped: the file cannot be chosen then.
 */
export function cancelCheck() {
  if (work === null) return;
  work.cancelled = true;
  work.task?.cancel();
  work = null;
  ctx?.busy(false);
  status($('status'), '');
}
// The page left for good (not kept to come back to, where its Worker waits with it): the work is ended.
window.addEventListener('pagehide', (event) => {
  if (!event.persisted) cancelCheck();
});

/** Opens and checks the zip chosen (`file`), then shows what would be imported. */
export async function checkZip(file, context) {
  cancelCheck();
  ctx = context;
  cur = null;
  const line = $('status');
  if (file.size === 0) {
    status(line, words('classic.open.empty'), 'error');
    return;
  }
  const mine = { cancelled: false, task: null };
  work = mine;
  // Another file may be chosen while the zip is opened and converted: that stops it (cancelCheck).
  ctx.busy(true, { canChoose: true });
  const fileName = quotable(file.name);
  status(line, words('classic.open.opening', { file: fileName }));
  let assets;
  try {
    assets = await loadAssets();
  } catch {
    if (mine.cancelled) return;
    work = null;
    ctx.busy(false);
    status(line, words('classic.open.no-assets'), 'error');
    return;
  }
  if (mine.cancelled) return;
  // How far, in tenths (the words change, and are read out, ten times at most).
  let said = '';
  const progress = (fraction, stage) => {
    const percent = Math.floor(fraction * 10) * 10;
    const now = stage === 'open' ? words('classic.open.opening-percent', { file: fileName, percent }) : words('classic.open.converting', { percent });
    if (now === said || mine.cancelled) return;
    said = now;
    status(line, now);
  };
  const opts = { schema: assets.schema, defaults: assets.defaults, current: assets.current, fonts: assets.fonts, date: dayWords(new Date()) };
  mine.task = startWork({ file, opts, makeWorker: newWorker, onProgress: progress });
  const got = await mine.task.result;
  if (got === null || mine.cancelled) return;
  work = null;
  const { checked } = got;
  if (!checked.ok) {
    ctx.busy(false);
    status(line, checked.why, 'error');
    return;
  }
  // From here the server is asked: the file is not chosen again until it is done.
  ctx.busy(true);
  let plan = got.plan;
  // Contact Form 7's forms (wp-plugin-data.md D2c): sent with the WXR files that name them. ACF's
  // fields (D3c): each file checked first with an empty "acf", which brings its summary. A site without
  // ACF whose export lists post types registered for the public: the same, of no field groups (§10.5).
  const cf7 = cf7Of(checked, assets.schema);
  const source = acfSource(checked);
  const acf = source?.acf ?? null;
  // The fixed pages' width as the theme's measured pages say it (B14), with each file.
  const sends = wxrSends(checked, ctx.limits?.bytes, cf7?.ok ? cf7.send : null, acf ? acfBytes(acfEmpty()) : 0, plan?.result?.pageWidth ?? null);
  const tooLarge = tooLargeWords(sends, ctx.limits?.bytes, sizeLabel);
  const reports = [];
  // The first CHECK_FILES files are checked; the rest only when they are imported (the review of E3a, L2).
  const { check, rest } = checkedItems(sends);
  if (tooLarge === null) {
    for (const [i, item] of check.entries()) {
      status(line, words('classic.check.content', { at: i + 1, total: check.length }));
      // Where the server's time limit is short, in steps (wp-import.md §13): how far it is, said meanwhile.
      const res = await inSteps(call, wxrBody(file.name, item, await base64Of(new Blob([item.bytes])), sends.extras, true, acf ? acfEmpty() : null),
        (s) => status(line, words('classic.check.content-steps', { at: i + 1, total: check.length, steps: stepWords(s) })));
      if (!res.ok) {
        if (signedOut(res)) offerSignIn(() => checkZip(file, context));
        reports.push({ name: item.name, why: isFormsRefusal(res) ? FORMS_REFUSAL : refusalWords(res) });
        break;
      }
      reports.push({ name: item.name, report: res.report });
    }
  }
  let parts = null;
  let partsWhy = '';
  if (plan !== null && anyDraft(plan.drafts)) {
    status(line, words('classic.check.look'));
    // A sidebar whose name the site has (someone's part, or a plugin's) is given the next name, and
    // checked again (classic-theme-import.md §2.9.7).
    const tried = new Set();
    for (let round = 0; ; round += 1) {
      const res = await call('/import/theme-parts', { sources: sourcesOf(plan.drafts), dryRun: true });
      if (!res.ok) {
        parts = null;
        partsWhy = refusalWords(res);
        break;
      }
      parts = res.parts;
      if (round === RENAME_ROUNDS) break;
      const renamed = renameSidebars(plan.drafts, parts, tried);
      if (renamed.renamed === 0) break;
      plan = { ...plan, drafts: renamed.drafts };
    }
  }
  // ACF's fields: the plan of the summaries, and the files that have anything for it checked again.
  const acfState = acf === null ? null : await acfCheck(acf, reports, sends, check, file, line, checked.site?.postTypes ?? null, source.noAcf);
  const front = frontPageOf(reports.filter((r) => r.report).map((r) => r.report));
  // The rules there and the notices' settings, for the rules and the recipients offered.
  const site = cf7?.ok ? await cf7Ui.readSite() : null;
  ctx.busy(false);
  status(line, '');
  cur = { file, checked, plan, sends, tooLarge, reports, rest, parts, partsWhy, assets, front, cf7, site, acf: acfState };
  view = { kind: 'front', width: 1280, mark: null };
  showCheck();
}

/**
 * ACF's part of the check (wp-plugin-data.md §4, D3c): the site's data types read, the plan made of the
 * files' summaries, then each file checked had anything for it checked again with every candidate
 * chosen (probeData: how many each makes, a site that cannot have data types, the pages of data- ids).
 * That check's report of the file is the one the posts and pages are shown from (its tables' notes).
 * noAcf (acfSource's): a site without ACF, kept in the state as it is (§10.6).
 */
async function acfCheck(acf, reports, sends, check, file, line, postTypes = null, noAcf = false) {
  const site = await acfUi.readTypes();
  // With the post types the export says are registered: their names and lists (wp-plugin-data.md §10.1);
  // without ACF, those alone (§10.5).
  const summaries = summariesOf(reports.filter((r) => r.report).map((r) => r.report), postTypes, noAcf);
  const choices = newChoices();
  const state = { acf, noAcf, summaries, site, choices, plan: acfPlan(acf, summaries, site, choices), facts: null, factsWhy: '', tooLarge: [], open: new Set() };
  const probe = probeData(acf, summaries, site, choices);
  const again = [];
  for (const [i, item] of check.entries()) {
    const r = reports[i];
    if (probe === null || !r?.report || !fileWants(r.report.acf?.summary, probe)) continue;
    status(line, words('classic.check.section', { section: sectionName(noAcf), at: i + 1, total: check.length }));
    const res = await inSteps(call, wxrBody(file.name, item, await base64Of(new Blob([item.bytes])), sends.extras, true, probe),
      (s) => status(line, words('classic.check.section-steps', { section: sectionName(noAcf), at: i + 1, total: check.length, steps: stepWords(s) })));
    if (!res.ok) {
      state.factsWhy = isFormsRefusal(res) ? FORMS_REFUSAL : refusalWords(res);
      break;
    }
    r.report = res.report;
    again.push(res.report);
  }
  if (probe !== null && state.factsWhy === '') state.facts = acfReports(again);
  state.tooLarge = tooLargeOf(sends.items, sends.extraBytes, ctx.limits?.bytes, acfBytes(acfData(state.plan)));
  return state;
}

/** The ACF section drawn again (a choice changed: planned again), the focus kept on the control changed. */
function drawAcf(focus = null) {
  const el = $('zip-acf');
  const s = cur?.acf ?? null;
  if (s === null) {
    el.replaceChildren();
    el.hidden = true;
    return;
  }
  el.replaceChildren(...acfUi.checkNodes(s, (choices, id) => {
    s.choices = choices;
    s.plan = acfPlan(s.acf, s.summaries, s.site, choices);
    s.tooLarge = tooLargeOf(cur.sends.items, cur.sends.extraBytes, ctx.limits?.bytes, acfBytes(acfData(s.plan)));
    drawAcf(id);
    // The posts and pages as shown (the post types made data are not "other post types"), their lists kept open.
    const open = [...$('zip-content').querySelectorAll('details')].map((d) => d.open);
    $('zip-content').replaceChildren(...contentNodes());
    $('zip-content').querySelectorAll('details').forEach((d, i) => {
      d.open = open[i] ?? d.open;
    });
    updateContent();
  }));
  el.hidden = false;
  if (focus !== null) document.getElementById(focus)?.focus();
}

/** What the zip is: the site, its address, its theme (its version and its parent's name, where there are). */
function aboutWords(site, url, t) {
  const theme = quotable(t.name);
  const { version } = t;
  if (t.parent) {
    const parent = quotable(t.parent);
    return version ? words('classic.about.version-parent', { site, url, theme, version, parent }) : words('classic.about.parent', { site, url, theme, parent });
  }
  return version ? words('classic.about.version', { site, url, theme, version }) : words('classic.about.site', { site, url, theme });
}

function showCheck() {
  const { checked, plan } = cur;
  const m = checked.manifest;
  const about = [aboutWords(quotable(checked.site?.name || m.site.url), m.site.url, m.theme)];
  for (const w of m.warnings ?? []) about.push(words('classic.about.warning', { message: w.message }));
  for (const why of refusedLines(checked)) about.push(why);
  $('zip-about').replaceChildren(...about.map((l) => text('li', '', l)));
  $('zip-content').replaceChildren(...contentNodes());
  $('zip-theme').replaceChildren(...(plan === null ? [text('p', 'posts-status error', words('classic.check.no-look'))] : themeNodes()));
  $('zip-plugins').replaceChildren(...pluginLines(checked).map((l) => text('li', '', l)));
  const forms = cf7Ui.checkNodes(cur.cf7, cur.reports.filter((r) => r.report).map((r) => r.report), cur.site);
  $('zip-forms').replaceChildren(...(forms ?? []));
  $('zip-forms').hidden = forms === null;
  drawAcf();
  drawChoices();
  $('zip-check').hidden = false;
  $('zip-check-title').focus();
  if (plan !== null) drawCompare();
}

/** The posts and pages: each WXR file's check, as the import of one file says it. */
function contentNodes() {
  const { tooLarge, reports, sends } = cur;
  if (tooLarge !== null) return [text('p', 'posts-status error', tooLarge)];
  const out = [];
  const many = sends.items.length > 1;
  if (many) out.push(text('p', 'posts-hint', words('classic.content.many', { count: sends.items.length })));
  // (The post types ACF's data types are made of are not among the other post types not taken in.)
  const cpts = new Set((cur.acf?.plan.types ?? []).filter((t) => t.use).map((t) => t.cpt));
  for (const r of reports) {
    if (many) out.push(text('h4', 'wpi-sub', r.name));
    if (r.why) out.push(text('p', 'posts-status error', words('classic.content.unchecked', { why: r.why })));
    else out.push(...ctx.checkBlock(withoutDataTypes(r.report, cpts)));
  }
  if (cur.rest > 0) out.push(text('p', 'posts-hint', restWords(cur.rest)));
  return out;
}

// ------------------------------------------------------------ the theme's look

function fieldWordsOf() {
  const fields = themeFields(themeGroups(cur.assets.schema));
  return (key) => {
    const w = keyWords(fields, key);
    return key.startsWith('space.') ? words('classic.change.space', { size: w }) : w;
  };
}

function swatch(color) {
  const el = h('span', { class: 'palette-swatch import-swatch', 'aria-hidden': 'true' });
  el.style.background = color;
  return el;
}

function themeNodes() {
  const { plan } = cur;
  const out = [];
  // The pages side by side: the measured page's outline, and the converted parts as drawn here.
  const pageName = newId('cti');
  const widthName = newId('cti');
  const pageChoice = h('fieldset', { class: 'cti-choice' }, h('legend', { text: words('classic.show.page') }),
    ...plan.pages.map((p) => {
      const radio = h('input', { type: 'radio', name: pageName, value: p.kind, checked: p.kind === view.kind });
      radio.addEventListener('change', () => {
        if (!radio.checked) return;
        view = { ...view, kind: p.kind, mark: null };
        drawCompare();
      });
      return h('label', { class: 'cti-option' }, radio, text('span', '', p.words));
    }));
  const widthChoice = h('fieldset', { class: 'cti-choice' }, h('legend', { text: words('classic.show.width') }),
    ...[1280, 375].map((w) => {
      const radio = h('input', { type: 'radio', name: widthName, value: String(w), checked: w === view.width });
      radio.addEventListener('change', () => {
        if (!radio.checked) return;
        view = { ...view, width: w, mark: null };
        drawCompare();
      });
      return h('label', { class: 'cti-option' }, radio, text('span', '', WIDTH_WORDS[w]));
    }));
  out.push(h('div', { class: 'cti-choices' }, pageChoice, widthChoice));
  out.push(h('div', { class: 'cti-compare', id: 'cti-compare' },
    h('figure', { class: 'cti-side' }, h('figcaption', { id: 'cti-old-title' }), h('div', { class: 'cti-old-box', id: 'cti-old' }), h('p', { class: 'wpi-detail', id: 'cti-old-note' })),
    h('figure', { class: 'cti-side' }, h('figcaption', { id: 'cti-new-title' }), h('div', { class: 'cti-frame-box', id: 'cti-new-box' }, h('iframe', { class: 'cti-frame', id: 'cti-frame', title: words('classic.preview.frame'), sandbox: PREVIEW_SANDBOX, inert: true })), h('p', { class: 'wpi-detail', id: 'cti-new-note' }))));
  out.push(h('p', { class: 'posts-status', id: 'cti-mark-line', role: 'status', 'aria-live': 'polite' }));

  // What changes in the colours and styles.
  const fieldWords = fieldWordsOf();
  const valueWords = (key, v) => (v !== '' ? v : key.startsWith('color.') ? words('classic.change.default-auto') : words('classic.change.default'));
  out.push(text('h4', 'wpi-sub', plan.changes.length > 0 ? words('classic.change.heading-count', { count: plan.changes.length }) : words('classic.change.heading')));
  if (plan.changes.length === 0) out.push(text('p', 'posts-hint', words('classic.change.none')));
  else {
    out.push(h('ul', { class: 'import-changes' }, plan.changes.map((c) => h('li', {},
      text('span', 'import-what', fieldWords(c.key)),
      h('span', { class: 'import-values' },
        c.key.startsWith('color.') && c.from !== '' ? swatch(c.from) : null, text('span', '', valueWords(c.key, c.from)),
        text('span', 'import-arrow', '→'),
        c.swatch ? swatch(c.swatch) : null, h('strong', { text: valueWords(c.key, c.to) })),
      text('span', 'import-why', c.basis)))));
    out.push(text('p', 'posts-hint', words('classic.change.next')));
  }
  if (plan.fonts.length > 0) {
    out.push(text('h4', 'wpi-sub', words('classic.fonts.heading')));
    out.push(h('ul', { class: 'import-fonts' }, plan.fonts.map((f) => {
      const slot = f.slot === 'body' ? words('classic.fonts.body') : words('classic.fonts.headings');
      const near = f.candidate === null ? (f.problem ?? words('classic.fonts.no-candidate')) : f.same ? words('classic.fonts.near-same', { font: f.candidate.label }) : words('classic.fonts.near', { font: f.candidate.label });
      return h('li', {}, text('span', 'import-what', `${slot}: ${f.words}`), text('span', f.candidate === null ? 'import-bad' : '', near));
    })));
    out.push(text('p', 'posts-hint', words('classic.fonts.next')));
  }

  // What could not be converted, by area; the top page's body made from the measured page apart (not written).
  out.push(...reportNodes(plan, 'h5', true));
  if (plan.images.length > 0) {
    out.push(h('details', { class: 'wpi-more' }, text('summary', '', words('classic.images.heading', { count: plan.images.length })),
      text('p', 'posts-hint', words('classic.images.about')),
      table([words('classic.images.old'), words('classic.images.alt'), words('classic.images.where')], plan.images.map((r) => [r.url || words('classic.images.no-url'), r.alt || words('classic.images.no-alt'), r.logo ? words('classic.images.logo', { where: r.where }) : r.where]), 'cti-images')));
  }
  return out;
}

/**
 * The report as two lists: what could not be converted in what is written (open), and what the
 * conversion of the top page's body said, which is not written (closed: the body is WordPress's front
 * page's). `places`: each line with a button to show its place on the outline (the check; not the result).
 */
function reportNodes(plan, level, places) {
  const now = plan.groups.filter((g) => !g.unused);
  const unused = plan.groups.filter((g) => g.unused);
  const count = (gs) => gs.reduce((n, g) => n + g.lines.length, 0);
  const group = (g) => h('section', { class: 'cti-group' }, text(level, 'cti-group-title', g.words),
    h('ul', { class: 'wpi-notes cti-lines' }, g.lines.map((l) => reportLine(l, places))));
  const out = [h('details', { class: 'wpi-more', open: places }, text('summary', '', words('classic.report.heading', { count: count(now) })),
    ...(places ? [text('p', 'posts-hint', words('classic.report.about'))] : []),
    ...(now.length > 0 ? now.map(group) : [text('p', 'posts-hint', words('classic.report.none'))]))];
  if (unused.length > 0) {
    out.push(h('details', { class: 'wpi-more' }, text('summary', '', words('classic.report.top-heading', { count: count(unused) })),
      text('p', 'posts-hint', words('classic.report.top-about')),
      ...unused.map(group)));
  }
  return out;
}

/** One line of the report: its kind, what, why, what to do, and (places) a button to show its place. */
function reportLine(l, places = true) {
  const place = places && l.rect && l.page && /^(front|single|page|list)-(1280|375)$/.test(l.page)
    ? h('button', { type: 'button', class: 'cti-place', text: words('classic.report.place'), 'aria-label': words('classic.report.place-label', { line: quotable(l.title) }), onclick: () => showPlace(l) }) : null;
  const why = /[。）]$/.test(l.why) ? l.why : endSentence(l.why);
  return h('li', {},
    text('span', `cti-tag cti-${l.kind}`, l.tag), ' ',
    text('strong', '', l.title), l.many, words('classic.report.line', { text: sentences(why, l.next ? l.next : '') }), place ? ' ' : null, place);
}

function showPlace(l) {
  const [kind, width] = l.page.split('-');
  view = { kind, width: Number(width), mark: l.rect };
  for (const input of document.querySelectorAll('#zip-theme .cti-choice input')) input.checked = input.value === kind || input.value === width;
  drawCompare();
  status($('cti-mark-line'), words('classic.report.shown', { page: PAGE_WORDS[kind], width: WIDTH_WORDS[width], line: quotable(l.title) }));
  $('cti-compare').scrollIntoView({ block: 'nearest' });
}

function table(heads, rows, kind) {
  return h('div', { class: 'wpi-scroll' }, h('table', { class: `wpi-table ${kind}` },
    h('thead', {}, h('tr', {}, heads.map((t) => h('th', { scope: 'col', text: t })))),
    h('tbody', {}, rows.map((row) => h('tr', {}, row.map((cell, i) => h('td', { 'data-label': heads[i], text: cell })))))));
}

/** The measured page's outline and the converted page's preview, for the kind and width chosen. */
function drawCompare() {
  const page = cur.plan.pages.find((p) => p.kind === view.kind);
  const one = page.widths[view.width];
  $('cti-old-title').textContent = words('classic.compare.old', { page: page.words, width: WIDTH_WORDS[view.width] });
  $('cti-new-title').textContent = words('classic.compare.new', { width: WIDTH_WORDS[view.width] });
  drawOutline($('cti-old'), one.outline, page.words);
  const url = one.url;
  const link = typeof url === 'string' && /^https?:\/\//i.test(url) ? h('a', { href: url, target: '_blank', rel: 'noopener noreferrer', text: words('classic.compare.open-old') }) : null;
  $('cti-old-note').replaceChildren(...(one.outline === null ? [one.note] : [words('classic.compare.about'), ...(link ? [' ', link] : [])]));
  drawPreview(view.kind, view.width);
}

/**
 * A measured page as lines and words (the zip's words as text only; nothing of its HTML is drawn):
 * `s` its outline (classic-import-core.mjs's skeleton, made with the conversion), or null.
 */
function drawOutline(host, s, name) {
  if (s === null) {
    host.replaceChildren(text('p', 'cti-none', words('classic.outline.none')));
    host.style.height = '';
    return;
  }
  const inner = h('div', { class: 'cti-outline', role: 'img', 'aria-label': words('classic.outline.label', { page: name }) });
  const scale = Math.min(1, (host.clientWidth || 360) / s.width);
  inner.style.width = `${s.width * scale}px`;
  inner.style.height = `${s.height * scale}px`;
  for (const b of s.boxes) {
    const el = h('div', { class: `cti-box cti-${b.kind}` });
    el.style.left = `${b.x * scale}px`;
    el.style.top = `${b.y * scale}px`;
    el.style.width = `${b.w * scale}px`;
    el.style.height = `${b.h * scale}px`;
    if (b.words) el.textContent = b.words;
    inner.append(el);
  }
  if (view.mark) {
    const r = view.mark;
    const mark = h('div', { class: 'cti-mark' });
    mark.style.left = `${r.x * scale - 2}px`;
    mark.style.top = `${r.y * scale - 2}px`;
    mark.style.width = `${Math.max(4, r.w * scale + 4)}px`;
    mark.style.height = `${Math.max(4, r.h * scale + 4)}px`;
    inner.append(mark);
    // The place in sight, inside the outline's own scrolling.
    queueMicrotask(() => {
      host.scrollTop = Math.max(0, r.y * scale - 40);
    });
  }
  host.replaceChildren(inner);
  if (s.more > 0) host.append(text('p', 'cti-none', words('classic.outline.more', { count: s.more })));
}

let renderers = null;
/** The converted page drawn by WebGenEngine's own renderer with the converted theme, inert. */
function drawPreview(kind, width) {
  const frame = $('cti-frame');
  const parts = previewParts(cur.plan, kind);
  const { schema, baseCss, sf, current } = cur.assets;
  try {
    const theme = cur.plan.result.theme?.refusal === null && cur.plan.result.theme?.theme ? cur.plan.result.theme.theme : current;
    renderers ??= new WeakMap();
    let renderer = renderers.get(cur.plan);
    if (!renderer) {
      renderer = createRenderer(schema, theme, baseCss);
      renderers.set(cur.plan, renderer);
    }
    // The layout as the server puts a page in it (classic-theme-import.md §2.9.7): its sidebars in
    // place of their Parts, the page's body (not known here) as a band where its Content is, and each
    // box the server fills (the date, the list of posts…) as a frame with sample words.
    const defs = Object.fromEntries(parts.sidebars.map((s) => [s.name, sf.parse(s.source)]));
    const options = { inert: true, parts: defs, partsLenient: true, layoutLabel: frameWords, contentHtml: `<p class="wpi-preview-main">${parts.content}</p>` };
    const fragment = (src) => renderer.renderFragment(sf.parse(src), '  ', options);
    frame.srcdoc = previewDocument(parts, { fragment, stylesheet: renderer.stylesheet({ forms: true, layout: true }) });
  } catch {
    frame.srcdoc = PREVIEW_FAILED;
  }
  frame.dataset.width = String(width);
  const notes = [];
  if (parts.main === null) notes.push(parts.explain);
  else notes.push(parts.explain, words('classic.preview.frames'));
  if (width === 375) notes.push(words('classic.preview.menu-open'));
  $('cti-new-note').textContent = sentences(...notes);
  fitFrame();
}

/** The preview laid out at the width shown (1280px or 375px) and scaled down to the column. */
function fitFrame() {
  const frame = $('cti-frame');
  const box = $('cti-new-box');
  if (!frame || !box) return;
  const width = Number(frame.dataset.width) || 1280;
  const scale = Math.min(1, (box.clientWidth || width) / width);
  const doc = frame.contentDocument;
  const height = Math.min(4000, Math.max(120, doc?.documentElement?.scrollHeight ?? 320));
  frame.style.width = `${width}px`;
  frame.style.height = `${height}px`;
  frame.style.transform = `scale(${scale})`;
  box.style.height = `${height * scale}px`;
}

document.addEventListener('load', (event) => {
  if (event.target?.id !== 'cti-frame') return;
  const doc = event.target.contentDocument;
  if (!doc) return;
  doc.addEventListener('click', (e) => e.preventDefault());
  fitFrame();
  for (const img of doc.images) if (!img.complete) img.addEventListener('load', fitFrame, { once: true });
}, true);
window.addEventListener('resize', () => {
  if (cur?.plan && !$('zip-check').hidden) {
    fitFrame();
    const page = cur.plan.pages.find((p) => p.kind === view.kind);
    drawOutline($('cti-old'), page.widths[view.width].outline, page.words);
  }
});

// ------------------------------------------------------------ what to import

/**
 * The posts and pages: whether they can be imported, and what that makes (with ACF's data, made with
 * them: wp-plugin-data.md D3c). Said again when ACF's choices change (updateContent).
 */
function contentChoice() {
  const { reports, tooLarge } = cur;
  const totals = contentTotals(reports.filter((r) => r.report).map((r) => r.report));
  const failed = reports.some((r) => r.why);
  const data = cur.acf ? dataMade(cur.acf.plan, cur.acf.facts) : { count: 0 };
  // Files not checked (past CHECK_FILES) may have something to make: what they make is said after.
  const can = tooLarge === null && !failed && (totals.create > 0 || cur.rest > 0 || data.count > 0);
  const made = [];
  if (totals.posts > 0) made.push(words('classic.made.posts', { count: totals.posts }));
  if (totals.pages > 0) made.push(words('classic.made.pages', { count: totals.pages }));
  if (totals.create > 0 && made.length === 0) made.push(words('classic.made.items', { count: totals.create }));
  if (data.count > 0) made.push(words('classic.made.entries', { count: data.count }));
  const madeWords = made.length > 0 ? words('classic.made.drafts', { items: made.join(words('classic.made.separator')) }) : '';
  const restMade = cur.rest > 0 ? words('classic.made.rest', { count: cur.rest }) : '';
  return {
    can,
    reason: can ? sentences(madeWords, restMade) : tooLarge !== null ? words('classic.take.too-large') : failed ? words('classic.take.unchecked') : words('classic.take.nothing'),
  };
}

/** The posts and pages' choice said again (ACF's choices changed what is made): the other choices kept as they are. */
function updateContent() {
  const box = $('zip-take-content');
  if (box === null) return;
  const c = contentChoice();
  if (c.can && box.disabled) box.checked = true;
  if (!c.can) box.checked = false;
  box.disabled = !c.can;
  $('zip-take-content-why').replaceChildren(c.reason);
  updateRun();
}

function drawChoices() {
  const { plan, parts, partsWhy } = cur;
  const rows = [];
  const content = contentChoice();
  rows.push(choice('content', words('classic.take.content'), content.can, content.can, content.reason));
  // What becomes of WordPress's front page (the top page's body is never the theme's).
  const frontWords = frontPageWords(cur.front);
  if (plan !== null) {
    const choices = draftChoices(parts ?? [], plan.drafts, partsWhy, plan.notMade);
    for (const c of choices) {
      rows.push(choice(c.area, c.confirm ? words('classic.take.replacing', { area: c.words }) : c.words, c.can, c.checked, c.reason, c.line));
    }
    const refusal = plan.result.theme?.refusal ?? null;
    const themeCan = plan.changes.length > 0 && refusal === null;
    rows.push(choice('theme', words('classic.area.theme'), themeCan, themeCan,
      themeCan ? words('classic.take.theme', { count: plan.changes.length }) : refusal !== null ? words('classic.take.theme-refused', { key: refusal.key }) : words('classic.change.none')));
  }
  const notes = [];
  if (frontWords) notes.push(text('p', 'posts-hint', frontWords));
  if (plan !== null && DRAFT_AREAS.some(([a]) => a !== 'header' && a !== 'footer' && (plan.drafts[a] ?? null) !== null)) {
    notes.push(text('p', 'posts-hint', words('classic.take.layouts-note')));
  }
  $('zip-choices').replaceChildren(h('fieldset', { class: 'wpi-part cti-apply' }, h('legend', { text: words('classic.take.legend') }), ...rows, ...notes));
  updateRun();
}

function choice(id, label, can, checked, reason, line = '') {
  const box = h('input', { type: 'checkbox', id: `zip-take-${id}`, value: id, checked: can && checked, disabled: !can, 'aria-describedby': `zip-take-${id}-why` });
  box.addEventListener('change', updateRun);
  return h('div', { class: 'cti-take' },
    h('label', { class: 'wpi-confirm', for: box.id }, box, label),
    h('p', { class: 'wpi-detail', id: `zip-take-${id}-why` }, ...(line ? [line, ' '] : []), reason));
}

const chosen = () => new Set([...document.querySelectorAll('#zip-choices input[type="checkbox"]:checked')].map((b) => b.value));

function updateRun() {
  const any = chosen().size > 0;
  $('zip-run').setAttribute('aria-disabled', String(!any));
  status($('zip-run-status'), any ? '' : words('classic.take.choose-one'));
}

$('zip-run').addEventListener('click', () => run());

// ------------------------------------------------------------ the import

let running = false;

async function run() {
  if (cur === null || running) return;
  const take = chosen();
  if (take.size === 0) {
    status($('zip-run-status'), words('classic.take.choose-one'), 'error');
    return;
  }
  const { file, sends, plan } = cur;
  running = true;
  ctx.busy(true);
  $('zip-run').textContent = words('classic.run.running');
  $('zip-run').setAttribute('aria-disabled', 'true');
  // Contact Form 7's rules and recipients chosen, read before the section is shut.
  const pick = cf7Ui.chosen($('zip-forms'));
  for (const b of document.querySelectorAll('#zip-choices input, #zip-forms input, #zip-acf input, #zip-acf select')) b.disabled = true;
  const done = { content: [], contentWhy: '', drafts: null, draftsWhy: '', handed: false, forms: null, acf: null };
  // ACF's data types saved before the WXR files (wp-plugin-data.md §4 の 3 の 1), when the posts and
  // pages are imported: their items are made with them. A failure is said; the posts and pages go on.
  if (take.has('content') && cur.acf) {
    status($('zip-run-status'), words('classic.run.types'));
    done.acf = await acfUi.beforeImport(cur.acf);
  }
  if (take.has('content')) {
    for (const [i, item] of sends.items.entries()) {
      status($('zip-run-status'), words('classic.run.content', { at: i + 1, total: sends.items.length }));
      const res = await inSteps(call, wxrBody(file.name, item, await base64Of(new Blob([item.bytes])), sends.extras, false, done.acf?.data ?? null),
        (s) => status($('zip-run-status'), words('classic.run.content-steps', { at: i + 1, total: sends.items.length, steps: stepWords(s) })));
      if (!res.ok) {
        done.contentWhy = words('classic.run.file-failed', { file: item.name, why: isFormsRefusal(res) ? FORMS_REFUSAL : refusalWords(res) });
        break;
      }
      done.content.push({ name: item.name, report: res.report });
    }
  }
  // The rules for the forms put, then the recipients (wp-plugin-data.md §4 の 3・4): each failure said alone.
  if (done.contentWhy === '' && cur.cf7?.ok && (pick.rules.size > 0 || pick.to.length > 0 || done.content.length > 0)) {
    status($('zip-run-status'), words('classic.run.forms'));
    done.forms = await cf7Ui.afterImport(cur.cf7, done.content.map((c) => c.report), pick);
  }
  const areas = new Set(DRAFT_AREAS.map(([a]) => a).filter((a) => take.has(a)));
  if (done.contentWhy === '' && areas.size > 0) {
    status($('zip-run-status'), words('classic.run.look'));
    const fresh = await call('/import/theme-parts', { sources: sourcesOf(plan.drafts), dryRun: true });
    if (!fresh.ok) done.draftsWhy = refusalWords(fresh);
    else {
      const wp = writePlan(cur.parts, fresh.parts, plan.drafts, areas);
      if (!wp.ok) done.draftsWhy = wp.why;
      else if (wp.count === 0) done.drafts = [];
      else {
        const res = await call('/import/theme-parts', { sources: wp.sources, dryRun: false, expected: wp.expected, confirm: wp.confirm });
        if (res.ok) done.drafts = res.written ?? [];
        else done.draftsWhy = refusalWords(res);
      }
    }
  }
  if (done.contentWhy === '' && take.has('theme') && plan !== null) {
    try {
      sessionStorage.setItem(HAND_KEY, handOver(plan.result.theme, Date.now()));
      done.handed = true;
    } catch {
      done.handed = false;
    }
  }
  ctx.busy(false);
  running = false;
  $('zip-run').textContent = words('classic.run.start');
  status($('zip-run-status'), '');
  showResult(done, take);
  ctx.done();
}

// ------------------------------------------------------------ the result

const NAME_WORDS = Object.fromEntries(DRAFT_AREAS);
const editorHref = (id) => `index.html#p=${encodeURIComponent(id)}`;

/** What one draft written is called (a sidebar: its name to show), from what was sent. */
function writtenWords(w) {
  if (w.area !== 'part') return NAME_WORDS[w.area] ?? w.area;
  const s = (cur.plan?.drafts.sidebars ?? []).find((x) => `part-${x.name}` === w.id);
  return words('classic.names.shared-part', { label: quotable(s?.label ?? w.id.slice(5)) });
}

function showResult(done, take) {
  const out = [];
  const lines = [];
  if (done.contentWhy) {
    lines.push(h('li', { class: 'problem' }, done.contentWhy));
    if (done.content.length > 0) lines.push(text('li', '', words('classic.done.files', { files: listed(done.content.map((c) => c.name)) })));
    lines.push(text('li', '', words('classic.done.stopped')));
  }
  out.push(h('ul', { class: 'wpi-summary' }, lines));

  // The theme's look.
  if (done.drafts !== null || done.draftsWhy || done.handed) {
    out.push(h('h3', { class: 'wpi-sub' }, words('classic.done.look'), ' ', text('span', 'trial-tag', words('classic.done.trial'))));
    out.push(text('p', 'posts-hint', words('classic.done.look-about')));
    const theme = [];
    // The sidebars first: they are published before the layouts that use them.
    const written = [...(done.drafts ?? [])].sort((a, b) => (a.area === 'part' ? 0 : 1) - (b.area === 'part' ? 0 : 1));
    for (const w of written) {
      theme.push(text('li', '', w.replaced ? words('classic.done.replaced', { part: writtenWords(w) }) : words('classic.done.created', { part: writtenWords(w) })));
    }
    if (done.drafts !== null && done.drafts.length === 0) theme.push(text('li', '', words('classic.done.unchanged')));
    if (done.draftsWhy) theme.push(h('li', { class: 'problem' }, words('classic.done.look-failed', { why: done.draftsWhy })));
    out.push(h('ul', { class: 'wpi-summary' }, theme));
    if (written.some((w) => w.area === 'part') && written.some((w) => w.area !== 'part' && w.area !== 'header' && w.area !== 'footer')) {
      out.push(text('p', 'posts-hint', words('classic.done.order')));
    }
    const opens = written.map((w) => h('a', { class: 'link', href: editorHref(w.id), text: words('classic.done.open', { part: writtenWords(w) }) }));
    if (opens.length > 0) out.push(h('div', { class: 'wpi-actions wpi-open' }, opens));
    if (done.handed) {
      out.push(text('p', 'posts-hint', words('classic.done.theme-next')));
      out.push(h('div', { class: 'wpi-actions' }, h('a', { class: 'button-link primary', href: 'theme.html', text: words('classic.done.theme-open') }), h('a', { class: 'link', href: 'design.html', text: words('classic.done.fonts-open') })));
    } else if (take.has('theme') && !done.contentWhy) {
      out.push(text('p', 'posts-status error', words('classic.done.theme-failed')));
    }
    if (cur.plan) out.push(...reportNodes(cur.plan, 'h4', false));
  }

  // Contact Form 7's forms: where they were put, the rules made, the recipients added (D2c).
  if (done.forms !== null) out.push(...cf7Ui.resultNodes(cur.cf7, done.forms));
  // ACF's data types, their data and the tables (D3c).
  if (done.acf !== null) out.push(...acfUi.resultNodes(done.acf, done.content.map((c) => c.report), cur.acf?.noAcf === true));

  // The posts and pages, each file as the import of one file says it. Where the header was made from
  // the menus of the export, its menu items are not "left out" (as the import of a WXR file says).
  if (done.content.length > 0) {
    const menus = (done.drafts ?? []).some((w) => w.area === 'header') || cur.parts?.some((p) => p.area === 'header' && p.action === 'same');
    const many = cur.sends.items.length > 1;
    out.push(text('h3', 'wpi-sub', words('classic.take.content')));
    // WordPress's front page: the site's top page, or a page of its own to copy into the top page.
    const front = frontPageOf(done.content.map((c) => c.report));
    if (front !== null) {
      out.push(text('p', 'posts-hint', frontPageWords(front, true)));
      out.push(h('div', { class: 'wpi-actions wpi-open' }, front.kind === 'page'
        ? [h('a', { class: 'link', href: editorHref(front.id), text: words('classic.done.open-page', { page: quotable(front.title) }) }), h('a', { class: 'link', href: editorHref('top'), text: words('classic.done.open-top') })]
        : [h('a', { class: 'link', href: editorHref('top'), text: words('classic.done.open-top') })]));
    }
    const cpts = new Set((done.acf?.data?.types ?? []).map((t) => t.cpt));
    for (const c of done.content) {
      if (many) out.push(text('h4', 'wpi-sub', c.name));
      const shown = withoutDataTypes(c.report, cpts);
      const report = menus && shown.others ? { ...shown, others: { ...shown.others, menus: 0 } } : shown;
      out.push(...ctx.resultBlock(report, many ? 'h5' : 'h4'));
    }
  }
  out.push(text('p', 'posts-hint', words('classic.done.delete-zip')));
  $('zip-result-body').replaceChildren(...out);
  $('zip-check').hidden = true;
  $('zip-result').hidden = false;
  $('zip-result-title').focus();
  cur = null;
}
