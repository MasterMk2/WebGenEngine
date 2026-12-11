// The part of 「WordPress からインポート」 that takes the migration plugin's zip (docs/design/classic-theme-
// import.md §3.5, E3a): the zip opened and checked in the browser, the classic theme's look inferred
// there; the posts and pages checked by the import as it is (each WXR file with the table of addresses
// and Yoast SEO's data), the drafts of the header, footer and top page by the server; then what the
// admin chose written as drafts (never published) and the theme's values handed to 「色・スタイル」.
// Read by import.mjs with import() once a zip is chosen. What is read from the zip is only ever shown
// as text, the measured pages as outlines of lines and words (never their HTML), and the preview is a
// frame of WebGenEngine's own drawing, inert. The work without the DOM is classic-import-core.mjs's.

import { createRenderer } from '../source/js/render.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { h, newId, status, text } from './admin-dom.mjs';
import { HAND_KEY, handOver } from './classic-handoff-core.mjs';
import {
  classicPlan, contentTotals, dayWords, draftChoices, openExport, PAGE_WORDS, pluginLines, previewParts, refusedLines, skeleton, sourcesOf, tooLargeWords, writePlan, wxrBody, wxrSends,
} from './classic-import-core.mjs';
import { refusalWords, sizeLabel } from './import-core.mjs';
import { base64Of } from './media.mjs';
import { call, offerSignIn, signedOut } from './session.mjs';
import { themeFields, themeGroups } from './theme-core.mjs';

const $ = (id) => document.getElementById(id);
const fetchText = (p) => fetch(p, { cache: 'no-store' }).then((r) => {
  if (!r.ok) throw new Error(`${p}: ${r.status}`);
  return r.text();
});
// The preview's own lines: the note in place of a page's body, the outline's frame.
const PREVIEW_CSS = '.wge-edit-raw { padding: 12px; border: 1px dashed currentColor; font: 12px ui-monospace, monospace; opacity: 0.7; } .wpi-preview-main { padding: 24px 16px; color: #6b6b6b; font: 14px/1.6 system-ui, sans-serif; text-align: center; border-block: 1px dashed #c8c8c8; margin: 0; }';
const WIDTH_WORDS = { 1280: 'パソコン', 375: 'スマホ表示' };
const escapeHtml = (s) => String(s).replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);

// From import.mjs: the server's limits, its check and result as elements, busy, and what to do after.
let ctx = null;
// The zip checked: { file, checked, plan, sends, tooLarge, reports, parts, partsWhy, assets }.
let cur = null;
// What is shown: the kind of page and the width.
let view = { kind: 'front', width: 1280, mark: null };
let assetsLoaded = null;

/** The schema, the default theme, the site's theme, the fonts and the stylesheet's base, read once. */
function loadAssets() {
  assetsLoaded ??= Promise.all([
    fetchText('../source/schema.json').then(JSON.parse),
    fetchText('../source/theme.default.json').then(JSON.parse),
    fetchText('../source/theme.json').then(JSON.parse).catch(() => null),
    fetchText('../source/fonts.json').then((t) => JSON.parse(t).fonts ?? null).catch(() => null),
    fetchText('../source/render/base.css'),
  ]).then(([schema, defaults, theme, fonts, baseCss]) => ({ schema, defaults, current: theme ?? defaults, fonts, baseCss, sf: createSourceFormat(schema) }));
  assetsLoaded.catch(() => {
    assetsLoaded = null;
  });
  return assetsLoaded;
}

// ------------------------------------------------------------ the check

/** Opens and checks the zip chosen (`file`), then shows what would be imported. */
export async function checkZip(file, context) {
  ctx = context;
  cur = null;
  const line = $('status');
  if (file.size === 0) {
    status(line, 'ファイルが空です。移行用プラグインでもう一度エクスポートしてください。', 'error');
    return;
  }
  ctx.busy(true);
  status(line, `「${file.name}」を開いています…`);
  const read = async (start, end) => new Uint8Array(await file.slice(start, end).arrayBuffer());
  let checked;
  try {
    checked = await openExport(read, file.size, { onProgress: (done, all) => status(line, `「${file.name}」を開いています…（${done} / ${all}）`) });
  } catch {
    checked = { ok: false, why: 'zip を読み込めませんでした。もう一度選択してください。' };
  }
  if (!checked.ok) {
    ctx.busy(false);
    status(line, checked.why, 'error');
    return;
  }
  let assets;
  try {
    assets = await loadAssets();
  } catch {
    ctx.busy(false);
    status(line, '画面に必要なファイルを読み込めませんでした。再読み込みしてから、もう一度選択してください。', 'error');
    return;
  }
  status(line, 'テーマの見た目を変換しています…');
  // Drawn first, so that the words above are shown while the work runs.
  await new Promise((resolve) => setTimeout(resolve, 0));
  let plan = null;
  try {
    plan = classicPlan(checked, { schema: assets.schema, defaults: assets.defaults, current: assets.current, fonts: assets.fonts, date: dayWords(new Date()) });
  } catch {
    plan = null;
  }
  const sends = wxrSends(checked, ctx.limits?.bytes);
  const tooLarge = tooLargeWords(sends, ctx.limits?.bytes, sizeLabel);
  const reports = [];
  if (tooLarge === null) {
    for (const [i, item] of sends.items.entries()) {
      status(line, `記事とページを事前チェックしています…（${i + 1} / ${sends.items.length}）`);
      const res = await call('/import', wxrBody(file.name, item, await base64Of(new Blob([item.bytes])), sends.extras, true));
      if (!res.ok) {
        if (signedOut(res)) offerSignIn(() => checkZip(file, context));
        reports.push({ name: item.name, why: refusalWords(res) });
        break;
      }
      reports.push({ name: item.name, report: res.report });
    }
  }
  let parts = null;
  let partsWhy = '';
  if (plan !== null && Object.values(plan.drafts).some((s) => s !== null)) {
    status(line, 'ヘッダー・フッター・トップページを事前チェックしています…');
    const res = await call('/import/theme-parts', { sources: sourcesOf(plan.drafts), dryRun: true });
    if (res.ok) parts = res.parts;
    else partsWhy = refusalWords(res);
  }
  ctx.busy(false);
  status(line, '');
  cur = { file, checked, plan, sends, tooLarge, reports, parts, partsWhy, assets };
  view = { kind: 'front', width: 1280, mark: null };
  showCheck();
}

function showCheck() {
  const { checked, plan } = cur;
  const m = checked.manifest;
  const about = [`WordPress のサイト「${checked.site?.name || m.site.url}」（${m.site.url}）、テーマ「${m.theme.name}」${m.theme.version ? `（${m.theme.version}）` : ''}${m.theme.parent ? `、親テーマ「${m.theme.parent}」` : ''}のエクスポートです。`];
  for (const w of m.warnings ?? []) about.push(`エクスポートのときの注意：${w.message}`);
  for (const why of refusedLines(checked)) about.push(why);
  $('zip-about').replaceChildren(...about.map((l) => text('li', '', l)));
  $('zip-content').replaceChildren(...contentNodes());
  $('zip-theme').replaceChildren(...(plan === null ? [text('p', 'posts-status error', 'テーマの見た目を変換できませんでした。記事とページだけをインポートできます。')] : themeNodes()));
  $('zip-plugins').replaceChildren(...pluginLines(checked).map((l) => text('li', '', l)));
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
  if (many) out.push(text('p', 'posts-hint', `WordPress のエクスポートファイルが ${sends.items.length} 個に分かれています。インポートは 1 つずつ順に行い、ほかのファイルの記事へのリンクも新しいアドレスにします。`));
  for (const r of reports) {
    if (many) out.push(text('h4', 'wpi-sub', r.name));
    if (r.why) out.push(text('p', 'posts-status error', `事前チェックできませんでした：${r.why}`));
    else out.push(...ctx.checkBlock(r.report));
  }
  return out;
}

// ------------------------------------------------------------ the theme's look

function fieldWordsOf() {
  const fields = themeFields(themeGroups(cur.assets.schema));
  return (key) => {
    const w = fields.find((f) => f.key === key)?.label ?? key;
    return key.startsWith('space.') ? `余白「${w}」` : w;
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
  const pageChoice = h('fieldset', { class: 'cti-choice' }, h('legend', { text: 'ページ' }),
    ...plan.pages.map((p) => {
      const radio = h('input', { type: 'radio', name: pageName, value: p.kind, checked: p.kind === view.kind });
      radio.addEventListener('change', () => {
        if (!radio.checked) return;
        view = { ...view, kind: p.kind, mark: null };
        drawCompare();
      });
      return h('label', { class: 'cti-option' }, radio, text('span', '', p.words));
    }));
  const widthChoice = h('fieldset', { class: 'cti-choice' }, h('legend', { text: '表示' }),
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
    h('figure', { class: 'cti-side' }, h('figcaption', { id: 'cti-new-title' }), h('div', { class: 'cti-frame-box', id: 'cti-new-box' }, h('iframe', { class: 'cti-frame', id: 'cti-frame', title: '変換したページのプレビュー', inert: true })), h('p', { class: 'wpi-detail', id: 'cti-new-note' }))));
  out.push(h('p', { class: 'posts-status', id: 'cti-mark-line', role: 'status', 'aria-live': 'polite' }));

  // What changes in the colours and styles.
  const words = fieldWordsOf();
  const valueWords = (key, v) => (v !== '' ? v : key.startsWith('color.') ? '既定（ほかの色から自動）' : '既定');
  out.push(text('h4', 'wpi-sub', plan.changes.length > 0 ? `変わるところ：色とスタイル（${plan.changes.length} 項目）` : '変わるところ：色とスタイル'));
  if (plan.changes.length === 0) out.push(text('p', 'posts-hint', '今の色・スタイルと同じです。'));
  else {
    out.push(h('ul', { class: 'import-changes' }, plan.changes.map((c) => h('li', {},
      text('span', 'import-what', words(c.key)),
      h('span', { class: 'import-values' },
        c.key.startsWith('color.') && c.from !== '' ? swatch(c.from) : null, text('span', '', valueWords(c.key, c.from)),
        text('span', 'import-arrow', '→'),
        c.swatch ? swatch(c.swatch) : null, h('strong', { text: valueWords(c.key, c.to) })),
      text('span', 'import-why', c.basis)))));
    out.push(text('p', 'posts-hint', '色とスタイルは「色・スタイル」の画面に渡します。その画面で「この内容を反映」を押して「保存」するまで、サイトは変わりません。'));
  }
  if (plan.fonts.length > 0) {
    out.push(text('h4', 'wpi-sub', 'フォント'));
    out.push(h('ul', { class: 'import-fonts' }, plan.fonts.map((f) => {
      const slot = f.slot === 'body' ? '本文' : '見出し';
      const near = f.candidate === null ? (f.problem ?? '候補を決められません') : `近い候補「${f.candidate.label}」${f.same ? '。今のフォントと同じです' : ''}`;
      return h('li', {}, text('span', 'import-what', `${slot}: ${f.words}`), text('span', f.candidate === null ? 'import-bad' : '', near));
    })));
    out.push(text('p', 'posts-hint', 'フォントは変更しません。近いフォントを「フォント」の画面で選んでください。'));
  }

  // What could not be converted, by area: what this version writes first, the layouts' after.
  out.push(...reportNodes(plan, 'h5', true));
  if (plan.images.length > 0) {
    out.push(h('details', { class: 'wpi-more' }, text('summary', '', `仮の写真（${plan.images.length} 枚）`),
      text('p', 'posts-hint', 'ヘッダー・フッター・トップページの画像は仮の写真になります。WebGenEngine は旧サイトから画像を取得しません。旧サイトやお手元から画像を用意して、エディタで差し替えてください。'),
      table(['旧サイトの画像', '代替テキスト', '場所'], plan.images.map((r) => [r.url || '（アドレスなし）', r.alt || '（なし）', `${r.where}${r.logo ? '（ロゴ）' : ''}`]), 'cti-images')));
  }
  return out;
}

/**
 * The report as two lists: what could not be converted in what this version writes (open), and what
 * the sidebar and the layouts' conversion said, which a later version writes (closed). `places`: each
 * line with a button to show its place on the outline (the check; not the result).
 */
function reportNodes(plan, level, places) {
  const now = plan.groups.filter((g) => !g.later);
  const later = plan.groups.filter((g) => g.later);
  const count = (gs) => gs.reduce((n, g) => n + g.lines.length, 0);
  const group = (g) => h('section', { class: 'cti-group' }, text(level, 'cti-group-title', g.words),
    h('ul', { class: 'wpi-notes cti-lines' }, g.lines.map((l) => reportLine(l, places))));
  const out = [h('details', { class: 'wpi-more', open: places }, text('summary', '', `変換できなかった箇所（${count(now)} 件）`),
    ...(places ? [text('p', 'posts-hint', '「場所」を押すと、上の元のページにその場所の枠を表示します。')] : []),
    ...(now.length > 0 ? now.map(group) : [text('p', 'posts-hint', 'ありません。')]))];
  if (later.length > 0) {
    out.push(h('details', { class: 'wpi-more' }, text('summary', '', `サイドバーとレイアウトの変換の結果（次の版で反映・${count(later)} 件）`),
      text('p', 'posts-hint', 'サイドバーと、記事・記事一覧・ページ・トップページのレイアウトは、次の版で反映します。この版ではインポートしません。'),
      ...later.map(group)));
  }
  return out;
}

/** One line of the report: its kind, what, why, what to do, and (places) a button to show its place. */
function reportLine(l, places = true) {
  const place = places && l.rect && l.page && /^(front|single|page|list)-(1280|375)$/.test(l.page)
    ? h('button', { type: 'button', class: 'cti-place', text: '場所', 'aria-label': `「${l.title}」の場所を元のページに表示`, onclick: () => showPlace(l) }) : null;
  return h('li', {},
    text('span', `cti-tag cti-${l.kind}`, l.tag), ' ',
    text('strong', '', l.title), l.many, `：${l.why}${/[。）]$/.test(l.why) ? '' : '。'}${l.next ? l.next : ''}`, place ? ' ' : null, place);
}

function showPlace(l) {
  const [kind, width] = l.page.split('-');
  view = { kind, width: Number(width), mark: l.rect };
  for (const input of document.querySelectorAll('#zip-theme .cti-choice input')) input.checked = input.value === kind || input.value === width;
  drawCompare();
  status($('cti-mark-line'), `${PAGE_WORDS[kind]}（${WIDTH_WORDS[width]}）の元のページに、「${l.title}」の場所を枠で表示しました。`);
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
  $('cti-old-title').textContent = `元のページ（${page.words}・${WIDTH_WORDS[view.width]}）`;
  $('cti-new-title').textContent = `変換後のプレビュー（${WIDTH_WORDS[view.width]}）`;
  drawOutline($('cti-old'), one.box, page.words);
  const url = one.box?.url;
  const link = typeof url === 'string' && /^https?:\/\//i.test(url) ? h('a', { href: url, target: '_blank', rel: 'noopener noreferrer', text: '元のサイトでこのページを開く（新しいタブ）' }) : null;
  $('cti-old-note').replaceChildren(...(one.box === null ? [one.note] : ['測った結果を線と文字で表示しています。', ...(link ? [' ', link] : [])]));
  drawPreview(view.kind, view.width);
}

/** A measured page as lines and words (the zip's words as text only; nothing of its HTML is drawn). */
function drawOutline(host, box, words) {
  if (box === null) {
    host.replaceChildren(text('p', 'cti-none', 'このページは測っていません。'));
    host.style.height = '';
    return;
  }
  const s = skeleton(box);
  const inner = h('div', { class: 'cti-outline', role: 'img', 'aria-label': `元のページ（${words}）の骨組み` });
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
  if (s.more > 0) host.append(text('p', 'cti-none', `ほかに ${s.more} 個の要素があります（表示を省きました）。`));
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
    const block = (tag, cls, src) => (src === null ? '' : `<${tag} class="${cls}">\n${renderer.renderFragment(sf.parse(src), '  ', { inert: true })}</${tag}>`);
    const main = parts.main !== null ? `<main class="wge-page">\n${renderer.renderFragment(sf.parse(parts.main), '  ', { inert: true })}</main>` : `<main class="wge-page"><p class="wpi-preview-main">${escapeHtml(parts.note)}</p></main>`;
    frame.srcdoc = [
      '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">',
      `<style>${renderer.stylesheet({ forms: true })}${PREVIEW_CSS}</style></head><body>`,
      block('header', 'wge-site-header', parts.header),
      main,
      block('footer', 'wge-site-footer', parts.footer),
      '</body></html>',
    ].join('\n');
  } catch {
    frame.srcdoc = '<!doctype html><html lang="ja"><body style="font: 14px/1.6 system-ui, sans-serif; padding: 12px">プレビューを表示できませんでした。インポートしたあと、エディタで確認してください。</body></html>';
  }
  frame.dataset.width = String(width);
  const notes = [];
  if (kind !== 'front') notes.push('ヘッダーとフッターだけを変換しています。');
  else if (parts.main === null) notes.push(parts.note);
  if (width === 375) notes.push('スマホ表示のメニューは、プレビューでは開いた状態で表示します。');
  $('cti-new-note').textContent = notes.join('');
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
    drawOutline($('cti-old'), page.widths[view.width].box, page.words);
  }
});

// ------------------------------------------------------------ what to import

function drawChoices() {
  const { plan, reports, tooLarge, parts, partsWhy } = cur;
  const rows = [];
  const totals = contentTotals(reports.filter((r) => r.report).map((r) => r.report));
  const failed = reports.some((r) => r.why);
  const contentCan = tooLarge === null && !failed && totals.create > 0;
  const made = [];
  if (totals.posts > 0) made.push(`記事 ${totals.posts} 件`);
  if (totals.pages > 0) made.push(`ページ ${totals.pages} 件`);
  rows.push(choice('content', '記事とページ', contentCan, contentCan,
    contentCan ? `${made.join('と') || `${totals.create} 件`}を下書きで作成します（公開はしません）。` : tooLarge !== null ? '大きすぎるファイルがあるため、インポートできません（上の「記事とページ」）。' : failed ? '事前チェックできなかったファイルがあるため、インポートできません（上の「記事とページ」）。' : '作成するものはありません。'));
  if (plan !== null) {
    const choices = draftChoices(parts ?? [], plan.drafts, partsWhy);
    for (const c of choices) {
      rows.push(choice(c.area, c.confirm ? `${c.words}（今の下書きを置き換える）` : c.words, c.can, c.checked, c.reason, c.line));
    }
    const refusal = plan.result.theme?.refusal ?? null;
    const themeCan = plan.changes.length > 0 && refusal === null;
    rows.push(choice('theme', '色とスタイル', themeCan, themeCan,
      themeCan ? `${plan.changes.length} 項目を「色・スタイル」の画面に渡します。その画面で反映して保存します。` : refusal !== null ? `変換した値に、使えない値があります（設定名: ${refusal.key}）。` : '今の色・スタイルと同じです。'));
  }
  $('zip-choices').replaceChildren(h('fieldset', { class: 'wpi-part cti-apply' }, h('legend', { text: 'インポートするものを選択してください' }), ...rows));
  updateRun();
}

function choice(id, words, can, checked, reason, line = '') {
  const box = h('input', { type: 'checkbox', id: `zip-take-${id}`, value: id, checked: can && checked, disabled: !can, 'aria-describedby': `zip-take-${id}-why` });
  box.addEventListener('change', updateRun);
  return h('div', { class: 'cti-take' },
    h('label', { class: 'wpi-confirm', for: box.id }, box, words),
    h('p', { class: 'wpi-detail', id: `zip-take-${id}-why` }, ...(line ? [line, ' '] : []), reason));
}

const chosen = () => new Set([...document.querySelectorAll('#zip-choices input[type="checkbox"]:checked')].map((b) => b.value));

function updateRun() {
  const any = chosen().size > 0;
  $('zip-run').setAttribute('aria-disabled', String(!any));
  status($('zip-run-status'), any ? '' : 'インポートするものを 1 つ以上選択してください。');
}

$('zip-run').addEventListener('click', () => run());

// ------------------------------------------------------------ the import

let running = false;

async function run() {
  if (cur === null || running) return;
  const take = chosen();
  if (take.size === 0) {
    status($('zip-run-status'), 'インポートするものを 1 つ以上選択してください。', 'error');
    return;
  }
  const { file, sends, plan } = cur;
  running = true;
  ctx.busy(true);
  $('zip-run').textContent = 'インポートしています…';
  $('zip-run').setAttribute('aria-disabled', 'true');
  for (const b of document.querySelectorAll('#zip-choices input')) b.disabled = true;
  const done = { content: [], contentWhy: '', drafts: null, draftsWhy: '', handed: false };
  if (take.has('content')) {
    for (const [i, item] of sends.items.entries()) {
      status($('zip-run-status'), `記事とページをインポートしています…（${i + 1} / ${sends.items.length}）`);
      const res = await call('/import', wxrBody(file.name, item, await base64Of(new Blob([item.bytes])), sends.extras, false));
      if (!res.ok) {
        done.contentWhy = `${item.name} をインポートできませんでした：${refusalWords(res)}`;
        break;
      }
      done.content.push({ name: item.name, report: res.report });
    }
  }
  const areas = new Set(['header', 'footer', 'top'].filter((a) => take.has(a)));
  if (done.contentWhy === '' && areas.size > 0) {
    status($('zip-run-status'), 'ヘッダー・フッター・トップページの下書きを作成しています…');
    const fresh = await call('/import/theme-parts', { sources: sourcesOf(plan.drafts), dryRun: true });
    if (!fresh.ok) done.draftsWhy = refusalWords(fresh);
    else {
      const wp = writePlan(cur.parts, fresh.parts, plan.drafts, areas, contentTotals(done.content.map((c) => c.report)).top);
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
  $('zip-run').textContent = '下書きとしてインポート';
  status($('zip-run-status'), '');
  showResult(done, take);
  ctx.done();
}

// ------------------------------------------------------------ the result

const DRAFT_HREF = { header: 'part-header', footer: 'part-footer', top: 'top' };
const OPEN_WORDS = { header: 'ヘッダーをエディタで開く', footer: 'フッターをエディタで開く', top: 'トップページをエディタで開く' };
const NAME_WORDS = { header: 'ヘッダー', footer: 'フッター', top: 'トップページ' };

function showResult(done, take) {
  const out = [];
  const lines = [];
  if (done.contentWhy) {
    lines.push(h('li', { class: 'problem' }, done.contentWhy));
    if (done.content.length > 0) lines.push(text('li', '', `${done.content.map((c) => c.name).join('・')} はインポートしました。`));
    lines.push(text('li', '', 'テーマの見た目はインポートしていません。もう一度 zip を選択すると、インポート済みの記事とページは作成せずに、残りをインポートできます。'));
  }
  out.push(h('ul', { class: 'wpi-summary' }, lines));

  // The theme's look.
  if (done.drafts !== null || done.draftsWhy || done.handed) {
    out.push(h('h3', { class: 'wpi-sub' }, 'テーマの見た目 ', text('span', 'trial-tag', '試験提供')));
    out.push(text('p', 'posts-hint', '試験提供の変換です。エディタで元のページと見比べ、修正してから公開してください。'));
    const theme = [];
    const madeTop = contentTotals(done.content.map((c) => c.report)).top;
    for (const w of done.drafts ?? []) {
      if (w.area === 'top' && madeTop) theme.push(text('li', '', 'トップページは、記事とページのインポートで WordPress のトップページから作成したあと、テーマの見た目から変換した本文に置き換えました（記事とページのインポートで作成した下書きは、エディタの公開履歴に「インポート前の下書き」として残っています）。公開はしていません。'));
      else theme.push(text('li', '', `${NAME_WORDS[w.area]}の下書きを${w.replaced ? '置き換えました（置き換える前の下書きは、エディタの公開履歴に「インポート前の下書き」として残っています）' : '作成しました'}。公開はしていません。`));
    }
    if (done.drafts !== null && done.drafts.length === 0) theme.push(text('li', '', 'ヘッダー・フッター・トップページは、今の下書きと同じ内容のため変更していません。'));
    if (done.draftsWhy) theme.push(h('li', { class: 'problem' }, `ヘッダー・フッター・トップページの下書きを作成できませんでした：${done.draftsWhy}`));
    out.push(h('ul', { class: 'wpi-summary' }, theme));
    const opens = (done.drafts ?? []).map((w) => h('a', { class: 'link', href: `index.html#p=${encodeURIComponent(DRAFT_HREF[w.area])}`, text: OPEN_WORDS[w.area] }));
    if (opens.length > 0) out.push(h('div', { class: 'wpi-actions wpi-open' }, opens));
    if (done.handed) {
      out.push(text('p', 'posts-hint', '色とスタイルは、「色・スタイル」の画面で「この内容を反映」を押して「保存」すると、サイトに反映されます（1 時間以内に開いてください）。フォントは「フォント」の画面で選んでください。'));
      out.push(h('div', { class: 'wpi-actions' }, h('a', { class: 'button-link primary', href: 'theme.html', text: '「色・スタイル」の画面で反映する' }), h('a', { class: 'link', href: 'design.html', text: 'フォントを開く' })));
    } else if (take.has('theme') && !done.contentWhy) {
      out.push(text('p', 'posts-status error', '色とスタイルを「色・スタイル」の画面に渡せませんでした（このブラウザで一時的な保存が使えません）。'));
    }
    if (cur.plan) out.push(...reportNodes(cur.plan, 'h4', false));
  }

  // The posts and pages, each file as the import of one file says it. Where the header was made from
  // the menus of the export, its menu items are not "left out" (as the import of a WXR file says).
  if (done.content.length > 0) {
    const menus = (done.drafts ?? []).some((w) => w.area === 'header') || cur.parts?.some((p) => p.area === 'header' && p.action === 'same');
    const many = cur.sends.items.length > 1;
    out.push(text('h3', 'wpi-sub', '記事とページ'));
    for (const c of done.content) {
      if (many) out.push(text('h4', 'wpi-sub', c.name));
      const report = menus && c.report.others ? { ...c.report, others: { ...c.report.others, menus: 0 } } : c.report;
      out.push(...ctx.resultBlock(report, many ? 'h5' : 'h4'));
    }
  }
  out.push(text('p', 'posts-hint', 'zip はお使いのパソコンに残っています。コメントを書いた人のメールアドレスや IP アドレスが含まれるので、インポートが終わったら削除してください。'));
  $('zip-result-body').replaceChildren(...out);
  $('zip-check').hidden = true;
  $('zip-result').hidden = false;
  $('zip-result-title').focus();
  cur = null;
}
