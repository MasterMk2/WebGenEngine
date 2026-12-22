// The site's design (docs/design/design.md §7): admins choose the body's and the headings' fonts from
// the candidates (fonts.json), see the draft beside what is live, and publish it to every page. A
// choice is saved as the draft at once; publishing and taking back write the site again on the server.

import { createFonts, stylesheets } from '../source/js/fonts.mjs';
import { createRenderer } from '../source/js/render.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import { compareSlots, choiceWords, draftDiffers, fontLinks, fontsLoaded, FONTS_FAILED, goneIds, KIND_WORDS, publishedWords, SAMPLE, sampleStylesheet, SLOT_WORDS, themeFontWords, withChoice } from './design-core.mjs';
import { call, enrollNeeded, firstCall, goToEnroll, goToLogin, loginNeeded, offerSignIn, said, showAccount, signedOut } from './session.mjs';
import { applyWords, fontNames, words, wordsLang, wordsLocale } from './words.mjs';

applyWords();

const $ = (id) => document.getElementById(id);
const fetchText = (p) => fetch(p, { cache: 'no-store' }).then((r) => {
  if (!r.ok) throw new Error(`${p}: ${r.status}`);
  return r.text();
});

// The page shown in the two previews while no published page is chosen.
const sampleLeadStrong = '<Strong>' + words('design.sample-page.lead-strong') + '</Strong>';
const sampleLead = words('design.sample-page.lead', { sample: SAMPLE.body, strong: sampleLeadStrong });
const SAMPLE_SOURCE = [
  '<Section padding="lg">',
  '  <Heading level="1">' + words('design.sample-page.heading') + '</Heading>',
  '  <Text>' + sampleLead + '</Text>',
  '  <Heading level="2">' + words('design.sample-page.program') + '</Heading>',
  '  <Text>' + words('design.sample-page.program-body') + '</Text>',
  '  <Button href="/">' + words('design.sample-page.button') + '</Button>',
  '</Section>',
  '',
].join('\n');
const THEME_REFUSED = words('design.error.theme-refused');
// The previews show what is published, inert: Html and embeds as frames, nothing loaded but the fonts.
const PREVIEW_CSS = `
.wge-edit-raw { padding: 12px; border: 1px dashed currentColor; font: 12px ui-monospace, monospace; opacity: 0.7; }
`;

let fonts;
let schema;
let baseCss;
let sf;
// The server's state: the operator's theme, the draft, what is live, the versions.
let state = null;
// The slot whose candidates are listed.
let slot = 'body';
// What the previews show: the sample, or a published page with the site's header and footer.
let shown = null;
let partSources = {};
// Saves one after another; publishing waits for the last.
let saving = Promise.resolve();
// Whether the draft on the screen is not the one on the server yet (a save failed): publishing saves
// it first, and does not publish the server's older one.
let unsaved = false;

function el(tag, props = {}, ...children) {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...children);
  return e;
}

function status(id, text, kind = '', action = null) {
  const line = $(id);
  line.replaceChildren(text);
  line.className = `posts-status ${kind}`;
  if (action) {
    const b = el('button', { type: 'button', textContent: action.label });
    b.addEventListener('click', action.run, { once: true });
    line.append(' ', b);
  }
}

function note(id, text) {
  $(id).textContent = text ?? '';
  $(id).hidden = !text;
}

const themeOf = (design) => fonts.apply(state.theme, design);
const draftDesign = () => state.draft.design;
const liveDesign = () => state.live?.design ?? { fonts: {} };

// ------------------------------------------------------------ the candidates

function option(value, name, tag, stack, sampleNote) {
  const input = el('input', { type: 'radio', name: 'font', value });
  const current = draftDesign().fonts?.[slot];
  input.checked = value === '' ? current === undefined : current === value;
  input.addEventListener('change', () => choose(value === '' ? null : value));
  const sample = el('span', { className: `font-sample font-sample-${slot}`, textContent: SAMPLE[slot] });
  sample.style.fontFamily = stack;
  const head = el('span', { className: 'font-name' }, name);
  if (tag) head.append(' ', el('span', { className: 'font-tag', textContent: tag }));
  return el('label', { className: 'font-option' }, input, el('span', { className: 'font-text' }, head, sample, ...(sampleNote ? [el('span', { className: 'font-note', textContent: sampleNote })] : [])));
}

function drawList() {
  const list = $('font-list');
  list.setAttribute('aria-labelledby', `slot-${slot}`);
  const own = state.theme.font[slot] ?? state.theme.font.body;
  const groups = [
    el('div', { className: 'font-group' }, option('', words('design.option.theme'), '', own, themeFontWords(fonts, state.theme, slot))),
  ];
  for (const kind of ['system', 'google']) {
    const [groupTitle, groupHint] = kind === 'system'
      ? [KIND_WORDS.system, words('design.group.system-hint')]
      : [words('design.group.google-title', { kind: KIND_WORDS.google }), words('design.group.google-hint')];
    const id = `group-${kind}`;
    const group = el('div', { className: `font-group font-group-${kind}`, role: 'group' }, el('h3', { id, textContent: groupTitle }), el('p', { className: 'posts-hint', textContent: groupHint }));
    group.setAttribute('aria-labelledby', id);
    for (const f of fonts.fonts.filter((c) => c.kind === kind)) group.append(option(f.id, f.label, fonts.groups[f.group], f.stack, f.note));
    groups.push(group);
  }
  // A font the list no longer has (a newer WGE): said, and the theme's is checked.
  const gone = draftDesign().fonts?.[slot];
  if (gone !== undefined && fonts.fontOf(gone) === null) {
    groups.unshift(el('p', { className: 'design-note problem', textContent: words('design.list.gone', { slot: SLOT_WORDS[slot], id: gone }) }));
  }
  list.replaceChildren(...groups);
}

function drawSlots() {
  for (const s of fonts.slots) {
    $(`slot-${s}`).setAttribute('aria-pressed', String(s === slot));
    $(`now-${s}`).textContent = choiceWords(fonts, state.theme, draftDesign(), s);
  }
}

// ------------------------------------------------------------ the previews

function previewHtml(theme) {
  const renderer = createRenderer(schema, theme, baseCss);
  const part = (tag, cls, doc) => (doc ? `<${tag} class="${cls}">\n${renderer.renderFragment(doc, '  ', { inert: true })}</${tag}>` : '');
  return [
    `<!doctype html><html lang="${wordsLang()}"><head><meta charset="utf-8">`,
    fontLinks(theme),
    `<style>${renderer.stylesheet({ forms: true })}${PREVIEW_CSS}</style></head><body>`,
    part('header', 'wge-site-header', shown.header),
    '<main class="wge-page">',
    renderer.renderFragment(shown.doc, '  ', { inert: true }),
    '</main>',
    part('footer', 'wge-site-footer', shown.footer),
    '</body></html>',
  ].join('\n');
}

// Each preview is drawn again only when what it shows changes, so choosing does not reload the other.
const drawn = { live: '', draft: '' };
function drawPreview(which, design) {
  let html;
  try {
    html = previewHtml(themeOf(design));
  } catch (e) {
    // With the operator's theme it is no theme (theme.json loads four stylesheets already): said in
    // the frame, and publishing it is refused by the server too.
    const msg = words('design.preview.theme-error', { message: THEME_REFUSED, detail: String(e.key ?? e.message).replace(/[<&]/g, '') });
    html = `<!doctype html><html lang="${wordsLang()}"><body style="font: 14px/1.6 system-ui, sans-serif; padding: 12px">${msg}</body></html>`;
  }
  if (drawn[which] === html) return;
  drawn[which] = html;
  $(`preview-${which}`).srcdoc = html;
}

const failed = { live: false, draft: false };
for (const which of ['live', 'draft']) {
  $(`preview-${which}`).addEventListener('load', async (event) => {
    const doc = event.target.contentDocument;
    if (!doc) return;
    // A link in the preview goes nowhere: it shows how the page looks, not where it leads.
    doc.addEventListener('click', (e) => e.preventDefault());
    failed[which] = !(await fontsLoaded(doc));
    note('preview-note', failed.live || failed.draft ? FONTS_FAILED : '');
  });
}

function drawDiff() {
  const rows = compareSlots(fonts, state.theme, liveDesign(), draftDesign());
  $('diff').replaceChildren(...rows.map((r) => el('li', { className: r.changed ? 'changed' : '' },
    el('strong', { textContent: r.label }), ' ',
    r.changed ? `${r.live} → ${r.draft}` : words('design.diff.unchanged', { draft: r.draft }))));
}

function drawActions() {
  const differs = draftDiffers(draftDesign(), liveDesign());
  $('publish').disabled = !differs;
  $('publish-why').textContent = differs ? '' : words('design.publish.same-as-live');
}

function drawHistory() {
  const list = $('history-list');
  if (state.history.length === 0) {
    list.replaceChildren(el('li', { className: 'empty', textContent: words('design.history.empty') }));
    return;
  }
  list.replaceChildren(...state.history.map((v) => {
    const when = new Date(v.at).toLocaleString(wordsLocale(), { dateStyle: 'medium', timeStyle: 'short' });
    const summary = fonts.slots.map((s) => words('design.history.slot', { slot: SLOT_WORDS[s], choice: choiceWords(fonts, state.theme, v.design, s) })).join(words('common.list.separator'));
    const live = state.live?.n === v.n;
    const head = words('design.history.head', { n: v.n, when })
      + (v.actor ? words('design.history.actor', { actor: v.actor }) : '')
      + (live ? words('design.history.live') : v.undoneAt !== null ? words('design.history.undone') : '');
    const li = el('li', { className: 'design-version' },
      el('span', { className: 'design-version-head', textContent: head }),
      el('span', { className: 'design-version-fonts', textContent: summary }));
    if (live) {
      const b = el('button', { type: 'button', textContent: words('design.history.undo') });
      b.setAttribute('aria-label', words('design.history.undo-aria', { n: v.n }));
      b.addEventListener('click', () => undo(v.n, b));
      li.append(b);
    }
    return li;
  }));
}

function drawAll() {
  drawSlots();
  drawList();
  drawDiff();
  drawActions();
  drawHistory();
  drawPreview('live', liveDesign());
  drawPreview('draft', draftDesign());
}

// ------------------------------------------------------------ choosing, publishing, taking back

function choose(id) {
  state.draft = { ...state.draft, design: withChoice(draftDesign(), slot, id) };
  drawSlots();
  drawDiff();
  drawActions();
  drawPreview('draft', draftDesign());
  save();
}

function save() {
  const design = draftDesign();
  unsaved = true;
  $('save-state').textContent = words('design.save.saving');
  saving = saving.then(async () => {
    const res = await call('/design/draft', { design, baseRevision: state.draft.revision });
    if (res.ok) {
      // A later choice made while this was on its way stays the draft on the screen.
      state.draft = { ...res.draft, design: draftDesign() };
      unsaved = JSON.stringify(draftDesign()) !== JSON.stringify(design);
      $('save-state').textContent = words('design.save.saved');
      return;
    }
    $('save-state').textContent = '';
    if (res.reason === 'conflict') unsaved = false;
    if (res.reason === 'conflict') {
      state.draft = res.draft;
      drawAll();
      status('publish-status', words('design.save.conflict'), 'error');
    } else if (signedOut(res)) {
      offerSignIn(() => save());
    } else {
      status('publish-status', said(res, words('design.save.failed')), 'error');
    }
  });
  return saving;
}

async function publish() {
  $('publish').disabled = true;
  await saving;
  // What is on the screen is what goes out: a draft whose save failed is saved again first.
  if (unsaved) await save();
  if (unsaved) {
    drawActions();
    status('publish-status', words('design.publish.unsaved'), 'error');
    return;
  }
  const res = await call('/design/publish', { revision: state.draft.revision });
  if (res.ok) {
    await load();
    const n = res.live.n;
    status('publish-status', publishedWords('publish', res.written), 'ok', { label: words('design.history.undo'), run: () => undo(n) });
    return;
  }
  if (res.reason === 'stale' || res.reason === 'same') await load();
  else drawActions();
  status('publish-status', res.reason === 'stale' ? words('design.publish.stale')
    : res.reason === 'same' ? words('design.publish.same')
      : res.reason === 'theme' ? (res.problem?.key ? words('design.publish.theme-error-key', { message: THEME_REFUSED, key: res.problem.key }) : words('design.publish.theme-error', { message: THEME_REFUSED }))
        : said(res, words('design.publish.failed')), 'error');
}

async function undo(n, button = null) {
  if (button) button.disabled = true;
  const res = await call('/design/undo-publish', { n });
  if (res.ok) {
    await load();
    status('publish-status', publishedWords('undo', res.written), 'ok');
    return;
  }
  if (button) button.disabled = false;
  if (res.reason === 'not-live') await load();
  status('publish-status', res.reason === 'not-live' ? words('design.undo.not-live') : said(res, words('design.undo.failed')), 'error');
}

// ------------------------------------------------------------ what the previews show

const samplePage = () => ({ doc: sf.parse(SAMPLE_SOURCE), header: null, footer: null });

async function listPages() {
  const res = await call('/pages');
  if (!res.ok) return;
  const pages = [...(Array.isArray(res.pages) ? res.pages : []), ...(Array.isArray(res.sitePages) ? res.sitePages : [])].filter((p) => p.published === true);
  for (const p of res.parts ?? []) if (typeof p.source === 'string') partSources[p.id] = p.source;
  $('sample-page').append(...pages.map((p) => el('option', { value: p.id, textContent: p.path ? words('design.pages.option-path', { title: p.title, path: p.path }) : p.title })));
}

async function showPage(id) {
  if (id === '') {
    shown = samplePage();
  } else {
    const versions = await call(`/pages/${id}/versions`);
    const live = versions.ok ? versions.versions.find((v) => v.live) : null;
    const version = live ? await call(`/pages/${id}/versions/${live.id}`) : null;
    try {
      if (!version?.ok) throw new Error('no published version');
      const part = (pid) => (typeof partSources[pid] === 'string' ? sf.parse(partSources[pid]) : null);
      shown = { doc: sf.parse(version.source), header: part('part-header'), footer: part('part-footer') };
    } catch {
      shown = samplePage();
      $('sample-page').value = '';
      status('publish-status', words('design.pages.read-failed'), 'error');
    }
  }
  drawPreview('live', liveDesign());
  drawPreview('draft', draftDesign());
}

// ------------------------------------------------------------ the samples' fonts

// The list's samples in each candidate: Google's letters only (one stylesheet), and the theme's own.
function loadSampleFonts() {
  const hrefs = [...stylesheets(state.theme), sampleStylesheet(fonts)].filter((h) => h !== null);
  let failures = 0;
  const say = () => note('sample-note', failures > 0 ? words('design.sample.load-failed') : '');
  for (const href of hrefs) {
    const link = el('link', { rel: 'stylesheet', href });
    link.addEventListener('error', () => {
      failures++;
      say();
    });
    link.addEventListener('load', async () => {
      await document.fonts.ready;
      if ([...document.fonts].some((f) => f.status === 'error')) {
        failures++;
        say();
      }
    });
    document.head.append(link);
  }
}

// ------------------------------------------------------------ start

async function load() {
  const res = await call('/design');
  if (!res.ok) {
    status('status', said(res, res.reason === 'not-found' ? words('design.load.not-found') : words('design.load.failed')), 'error');
    $('design-body').hidden = true;
    return false;
  }
  state = { theme: res.theme, draft: res.draft, live: res.live, history: res.history };
  const gone = [...goneIds(fonts, liveDesign())];
  status('status', gone.length > 0 ? words('design.load.gone', { ids: gone.join(words('common.list.separator')) }) : '', gone.length > 0 ? 'error' : '');
  $('design-body').hidden = false;
  drawAll();
  return true;
}

for (const s of ['body', 'heading']) {
  $(`slot-${s}`).addEventListener('click', () => {
    slot = s;
    drawSlots();
    drawList();
  });
}
$('publish').addEventListener('click', publish);
$('sample-page').addEventListener('change', () => showPage($('sample-page').value));

const ping = await firstCall();
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === false) {
  status('status', said(ping, words('design.error.ping')), 'error');
} else {
  showAccount(ping.account);
  const name = ping.siteName ?? ping.blogTitle;
  if (typeof name === 'string') {
    $('site-name').textContent = words('design.site-name', { name });
    document.title = words('design.site-page-title', { name });
  }
  let list;
  [list, schema, baseCss] = await Promise.all([
    fetchText('../source/fonts.json').then(JSON.parse),
    fetchText('../source/schema.json').then(JSON.parse),
    fetchText('../source/render/base.css'),
  ]);
  fonts = createFonts(fontNames(list));
  sf = createSourceFormat(schema);
  shown = samplePage();
  if (await load()) {
    loadSampleFonts();
    listPages();
  }
}
