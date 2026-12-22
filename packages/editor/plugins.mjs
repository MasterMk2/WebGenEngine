// The site's plugins (docs/design/plugins.md §4): those the operator put on the server and, on its
// own, those that come with WebGenEngine (§9) and those added here from a zip (nocode-plugins.md
// §4.4), each with the rights it asks for in WGE's words. An admin turns one on by allowing those
// rights, and off again; turning off loses nothing, so it is not asked twice and can be undone from
// the line above, unless pages use its parts: then what that does is said first, with the way to
// copy them to the site (§4.5). A plugin without scripts is added from a zip: checked first, then
// added, off until it is turned on here.

import { adoptedText, adoptLines, adoptWrites, changedText, checkLines, copiedText, deletable, deleteWords, describePlugin, disableCheck, importRefusal, offTooText, originText, partsLine, rulesLines, rulesOffNote, stylesLine, typesLine } from './plugins-core.mjs';
import { enrollNeeded, firstCall, goToEnroll, goToLogin, loginNeeded, showAccount } from './session.mjs';
import { readerLinesOf, rulesInto, rulesIntoWords, screenRow } from './plugin-host-core.mjs';
import { applyWords, words, wordsLang } from './words.mjs';

applyWords();

// The plugins' screens on and approved (GET /api/plugin-ui) and the site's own form rules (GET
// /api/rules), for the lines of plugin-admin-ui.md §2.4 の 2 and §6; read with the list, none where
// those ways do not answer.
let screens = [];
let siteRules = [];
async function readAround() {
  // The site's rules only where its forms work (a site's address set: nav-core.mjs asks the same of the
  // messages' screen); elsewhere that way answers 404, and nothing copies into a type.
  // The screens where WebGenEngine runs on its own (an account in ping): behind a front that way is not
  // there, and each screen's row says it cannot be opened in that setup.
  const [ui, rules] = await Promise.all([ping?.account ? call('/plugin-ui') : Promise.resolve({ ok: false }), typeof ping?.siteUrl === 'string' ? call('/rules') : Promise.resolve({ ok: false })]);
  screens = ui.ok === true && Array.isArray(ui.screens) ? ui.screens : [];
  siteRules = rules.ok === true && Array.isArray(rules.rules?.rules) ? rules.rules.rules : [];
}

const $ = (id) => document.getElementById(id);
const langHeader = { 'x-wge-lang': wordsLang() };
const headers = { 'content-type': 'application/json', 'x-wge-request': '1', ...langHeader };
// Which pages a script is put in (plugins.md §8).
const SCRIPT_ON = { collection: words('plugins.script-on.collection'), nav: words('plugins.script-on.nav'), all: words('plugins.script-on.all') };
// Sentences one after another, those there are (English puts a space between them).
const sentences = (...list) => list.filter((s) => s !== '').join(words('common.sentence.separator'));
// A plugin's id and version, and what else is said of it: "a · b".
const aboutLine = (p, ...more) => [p.id, p.version ? words('plugins.about.version', { version: p.version }) : '', ...more].filter(Boolean).join(words('plugins.about.separator'));
// A button's name said with whose it is: 「削除（名前）」.
const ariaOf = (action, name) => words('plugins.row.aria', { action, plugin: name });

// The API's answer, or a refusal in the same form (network, or a page that is not the API's).
async function call(path, body) {
  try {
    const res = await fetch(`../api${path}`, body === undefined ? { cache: 'no-store', headers: langHeader } : { method: 'POST', cache: 'no-store', headers, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    return data?.wge === 1 ? data : { ok: false, reason: 'blocked' };
  } catch {
    return { ok: false, reason: 'network' };
  }
}

const said = (res, fallback) => (typeof res.message === 'string' && res.message ? res.message : fallback);

function status(text, kind = '', action = null, where = 'status') {
  const el = $(where);
  el.replaceChildren(text);
  el.className = `posts-status ${kind}`;
  if (action) {
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = action.label;
    button.addEventListener('click', action.run, { once: true });
    el.append(' ', button);
  }
}

const text = (tag, className, content) => {
  const el = document.createElement(tag);
  if (className) el.className = className;
  el.textContent = content;
  return el;
};

// A line of the list or of the check: words, or segments (plugins-core.mjs's ruleLine, partsLine, typesLine;
// the reviews of ⑤b, 低-1・低-b): what the plugin wrote each in a <bdi> of its own, a rule's state as a mark
// before it.
const segmented = (tag, className, content) => {
  if (!Array.isArray(content)) return text(tag, className, content);
  const el = document.createElement(tag);
  if (className) el.className = className;
  for (const s of content) {
    if (s.state) el.append(text('span', `rule-state rule-state-${s.state}`, s.text));
    else if (s.value) el.append(text('bdi', 'rule-value', s.text));
    else el.append(s.text);
  }
  return el;
};
const line = (content) => segmented('li', '', content);

// A button of a plugin's row: its name says whose it is (two rows may show the same words).
const actionButton = (label, aria, className, run) => {
  const button = text('button', className, label);
  button.type = 'button';
  button.setAttribute('aria-label', aria);
  button.addEventListener('click', async () => {
    button.disabled = true;
    await run(button);
    button.disabled = false;
  });
  return button;
};

function render(plugins) {
  const allPlugins = plugins;
  const list = $('plugin-list');
  list.replaceChildren();
  if (plugins.length === 0) {
    const li = text('li', 'empty', words('plugins.list.empty'));
    list.append(li);
    return;
  }
  for (const p of plugins) {
    const d = describePlugin(p);
    const li = document.createElement('li');
    li.className = `plugin plugin-${p.state}`;
    li.dataset.id = p.id;
    const head = document.createElement('div');
    head.className = 'plugin-head';
    head.append(text('h2', 'plugin-name', p.name));
    head.append(text('span', 'plugin-state', d.state));
    li.append(head);
    li.append(text('p', 'plugin-id', aboutLine(p, originText(p))));
    if (p.description) li.append(text('p', 'plugin-description', p.description));
    if (typesLine(p).length > 0) li.append(segmented('p', 'plugin-adds', typesLine(p)));
    if (partsLine(p).length > 0) li.append(segmented('p', 'plugin-adds', partsLine(p)));
    if (stylesLine(p).length > 0) li.append(segmented('p', 'plugin-adds', stylesLine(p)));
    // Its screen in the admin screens (plugin-admin-ui.md §6): who opens it, the drafts it writes, the
    // mark that it runs scripts, and the form rules (the site's, the plugins') copying into its types.
    const screen = screenRow(p, { listed: screens.map((s) => s.id), secure: globalThis.isSecureContext === true });
    if (screen !== null) {
      const adds = segmented('p', 'plugin-adds', screen.line);
      adds.append(' ', text('span', 'plugin-screen-mark', screen.mark));
      li.append(adds);
      if (screen.drafts !== null) li.append(text('p', 'plugin-adds', screen.drafts));
      const into = rulesIntoWords(rulesInto(p, siteRules, allPlugins), allPlugins);
      if (into !== null) li.append(segmented('p', 'plugin-adds plugin-readers', into));
      // On, but not here (a front; no https): why it cannot be opened (§4.1, §1.5).
      if (screen.cannot !== null) li.append(text('p', 'plugin-note', screen.cannot));
    }
    // Its rules (nocode-plugins.md §5.9), each as declared, above the rights they need; a rule copying into
    // a type a plugin's screen reads says so after it (§2.4 の 2).
    const rules = rulesLines(p, { listed: true });
    if (rules.length > 0) {
      li.append(text('p', 'plugin-adds', words('plugins.adds.rules', { count: rules.length })));
      const ul = document.createElement('ul');
      ul.className = 'plugin-import-lines';
      (p.rules ?? []).forEach((rule, k) => {
        ul.append(line(rules[k]));
        for (const readers of readerLinesOf([rule], screens)) ul.append(segmented('li', 'plugin-readers', readers));
      });
      li.append(ul);
      // Those an admin turned off are turned back on where they were turned off (the rules' screen).
      const note = rulesOffNote(p);
      if (note !== null) {
        const hint = text('p', 'posts-hint', `${note} `);
        hint.append(Object.assign(document.createElement('a'), { className: 'link', href: 'rules.html#plugin-rules', textContent: words('plugins.rules.open') }));
        li.append(hint);
      }
    }
    if (Array.isArray(p.scripts) && p.scripts.length > 0) {
      li.append(text('p', 'plugin-adds', words('plugins.adds.scripts', { list: p.scripts.map((s) => words('plugins.adds.script', { file: s.file, pages: SCRIPT_ON[s.on] ?? s.on })).join(words('common.list.separator')) })));
    }
    if (Array.isArray(p.permissions) && p.permissions.length > 0) {
      const rights = document.createElement('div');
      rights.className = 'plugin-rights';
      const id = `rights-${p.id}`;
      rights.append(text('h3', '', words('plugins.rights.heading')));
      const ul = document.createElement('ul');
      ul.id = id;
      for (const r of p.permissions) {
        const item = document.createElement('li');
        item.append(`${r.label} `, text('span', 'plugin-right-id', words('plugins.rights.id', { id: r.id })));
        ul.append(item);
      }
      rights.append(ul);
      li.append(rights);
    }
    if (d.note) li.append(text('p', ['broken', 'clash', 'held'].includes(p.state) || p.sameOrigin === true ? 'plugin-note problem' : 'plugin-note', d.note));
    const actions = document.createElement('div');
    actions.className = 'plugin-actions';
    if (d.action) {
      const button = actionButton(d.action.text, ariaOf(d.action.text, p.name), d.action.primary ? 'primary' : '', () => (d.action.kind === 'disable' && disableCheck(p) ? askBeforeDisable(p, li) : change(p, d.action.kind)));
      if (d.action.kind === 'enable') button.setAttribute('aria-describedby', `rights-${p.id}`);
      actions.append(button);
    }
    if (deletable(p)) actions.append(actionButton(words('plugins.delete.run'), ariaOf(words('plugins.delete.run'), p.name), 'danger', () => remove(p)));
    // Its screen, where it is on (plugin-ui.html#id=<id>; §3.1).
    if (screen?.open) {
      const link = Object.assign(document.createElement('a'), { className: 'link', href: screen.open.href, textContent: screen.open.text });
      link.setAttribute('aria-label', screen.open.aria);
      actions.append(link);
    }
    if (actions.childElementCount > 0) li.append(actions);
    list.append(li);
  }
}

// Turns one on with the rights it showed, or off; the list is redrawn from the answer.
async function change(p, kind, undo = false) {
  const rights = (p.permissions ?? []).map((r) => r.id);
  const res = await call(`/plugins/${p.id}/${kind}`, kind === 'enable' ? { permissions: rights } : {});
  if (res.ok) {
    // A screen turned on or off: the screens read again, for the lines of the rules copying into its types.
    await readAround();
    render(res.plugins);
    // The button pressed is drawn again; the one that takes its place keeps the focus.
    document.querySelector(`li[data-id="${p.id}"] .plugin-actions button`)?.focus();
    const back = kind === 'disable' ? 'enable' : 'disable';
    // Turned on again with pages placing its parts, it is turned off by its row (with the check before it).
    const again = res.plugins.find((q) => q.id === p.id);
    status(sentences(changedText(p.name, kind), offTooText(res.offToo)), '', undo || (back === 'disable' && disableCheck(again)) ? null : { label: words('plugins.change.undo'), run: () => change(p, back, true) });
    return;
  }
  if (res.reason === 'permissions') {
    // It asks for other rights than those shown (a new version was put meanwhile): show them first.
    await load();
    status(words('plugins.change.rights-changed', { name: p.name }), 'error');
    return;
  }
  if (res.reason === 'clash' || res.reason === 'invalid' || res.reason === 'scripts-many') {
    await load();
    status(sentences(words('plugins.change.refused', { name: p.name }), res.problem?.message ?? ''), 'error');
    return;
  }
  status(said(res, kind === 'enable' ? words('plugins.change.enable-failed') : words('plugins.change.disable-failed')), 'error');
}

/**
 * Before turning off one whose parts pages use (nocode-plugins.md §4.5), or whose types hold drafts the
 * rules made (§5.9): what it does, under the plugin's row, with the way that keeps the pages as they are
 * first when pages use its parts.
 */
function askBeforeDisable(p, li) {
  li.querySelector('.plugin-check')?.remove();
  const check = disableCheck(p);
  const box = document.createElement('div');
  box.className = 'plugin-check';
  box.setAttribute('role', 'group');
  box.setAttribute('aria-label', words('plugins.disable.check-label', { name: p.name }));
  for (const [note, className] of [[check.words, 'plugin-note problem'], [check.copy, 'plugin-note'], [check.plain, 'plugin-note'], [check.drafts, 'plugin-note problem']]) {
    if (note) box.append(text('p', className, note));
  }
  const actions = document.createElement('div');
  actions.className = 'plugin-actions';
  const plain = actionButton(words('plugins.disable.plain'), ariaOf(words('plugins.disable.plain'), p.name), check.copy ? '' : 'primary', () => change(p, 'disable', true));
  const cancel = actionButton(words('common.cancel'), ariaOf(words('common.cancel'), p.name), '', () => {
    box.remove();
    li.querySelector('.plugin-actions button')?.focus();
  });
  if (!check.copy) {
    // No page uses its parts: turned off as it is, or not.
    actions.append(plain, cancel);
    box.append(actions);
    li.append(box);
    plain.focus();
    return;
  }
  const copy = actionButton(words('plugins.disable.copy'), ariaOf(words('plugins.disable.copy'), p.name), 'primary', async () => {
    const res = await call(`/plugins/${p.id}/disable`, { copy: true });
    if (!res.ok) {
      status(res.reason === 'part-exists' ? words('plugins.disable.part-exists', { parts: (res.parts ?? []).join(words('common.list.separator')) }) : said(res, words('plugins.change.disable-failed')), 'error');
      return;
    }
    // Turned off: its screen is no longer given (the review of #299, information 3).
    await readAround();
    render(res.plugins);
    document.querySelector(`li[data-id="${p.id}"] .plugin-actions button`)?.focus();
    status(sentences(copiedText(p.name, res.copied), offTooText(res.offToo)), 'ok');
  });
  actions.append(copy, plain, cancel);
  box.append(actions);
  li.append(box);
  copy.focus();
}

// Deleting one added here cannot be undone (its files go from the server): asked first.
async function remove(p) {
  if (!window.confirm(deleteWords(p))) return;
  const res = await call(`/plugin-files/${p.id}/delete`, {});
  if (!res.ok) {
    status(importRefusal(res) ?? said(res, words('plugins.delete.failed')), 'error');
    return;
  }
  await readAround();
  render(res.plugins);
  status(words('plugins.delete.done', { name: p.name }));
}

async function load() {
  const [res] = await Promise.all([call('/plugins'), readAround()]);
  if (!res.ok) {
    status(said(res, res.reason === 'not-found' ? words('plugins.list.not-here') : words('plugins.list.unread')), 'error');
    return false;
  }
  render(res.plugins);
  return true;
}

// ------------------------------------------------------------ adding one from a zip (nocode-plugins.md §4.4)

/** The zip's limit (GET /api/plugin-files), and the zip chosen (base64) with the check's plan; null before. */
let importInfo = null;
let chosen = null;
// The words of a zip's sizes and refusals (source-core.mjs), loaded with the section: a front that
// passes the editor's files one by one, and not that one, leaves this page as it was.
let zipCore = null;

// Shown only where the server adds plugins from the screen (on its own; never behind a front).
async function showImport() {
  const res = await call('/plugin-files');
  if (!res.ok || res.adds !== true) return;
  zipCore = await import('./source-core.mjs').catch(() => null);
  if (zipCore === null) return;
  importInfo = res;
  $('import').hidden = false;
  $('import-choose').addEventListener('click', () => $('import-file').click());
  $('import-file').addEventListener('change', chooseFile);
  $('import-run').addEventListener('click', runImport);
  $('adopt-check').addEventListener('click', checkAdopt);
  $('adopt-run').addEventListener('click', runAdopt);
  $('adopt-cancel').addEventListener('click', () => {
    $('adopt-report').hidden = true;
    $('adopt-check').focus();
  });
}

// ------------------------------------------------------------ a zip imported into the site (nocode-plugins.md §4.9)

// The judgement shown: what importing the zip into the site does to each thing.
function showAdopt(res) {
  chosen.adoptPlan = res.plan;
  $('adopt-lines').replaceChildren(...adoptLines(res).map(line));
  $('adopt-run').hidden = !adoptWrites(res);
  $('adopt-report').hidden = false;
}

async function checkAdopt() {
  if (!chosen?.zip) return;
  $('adopt-check').disabled = true;
  status(words('common.checking'), '', null, 'import-status');
  const res = await call('/plugin-files/adopt', { zip: chosen.zip });
  $('adopt-check').disabled = false;
  if (!res.ok) {
    status(zipWords(res), 'error', null, 'import-status');
    return;
  }
  status('', '', null, 'import-status');
  showAdopt(res);
  ($('adopt-run').hidden ? $('adopt-cancel') : $('adopt-run')).focus();
}

async function runAdopt() {
  if (!chosen?.adoptPlan) return;
  $('adopt-run').disabled = true;
  status(words('plugins.adopt.running'), '', null, 'import-status');
  const res = await call('/plugin-files/adopt', { zip: chosen.zip, plan: chosen.adoptPlan });
  $('adopt-run').disabled = false;
  if (res.reason === 'plan-changed') {
    showAdopt(res);
    status(words('plugins.adopt.plan-changed'), 'error', null, 'import-status');
    return;
  }
  if (!res.ok) {
    status(zipWords(res), 'error', null, 'import-status');
    return;
  }
  chosen = null;
  $('adopt-report').hidden = true;
  $('import-report').hidden = true;
  $('import-name').textContent = '';
  $('import-choose').textContent = words('plugins.import.choose');
  status(adoptedText(res), res.complete === true ? 'ok' : 'error', null, 'import-status');
  $('import-choose').focus();
}

function base64Of(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result).replace(/^data:[^,]*,/, ''));
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(file);
  });
}

// The words of a refusal of a zip as a whole, or of the plugin in it.
const zipWords = (res) => importRefusal(res) ?? (res.reason === 'zip' && res.zip === 'not-zip' ? words('plugins.import.not-zip') : zipCore.zipRefusal(res, importInfo.limit))
  ?? said(res, words('plugins.import.check-failed'));

async function chooseFile() {
  const file = $('import-file').files?.[0];
  // The same file may be chosen again (after fixing it).
  $('import-file').value = '';
  if (!file) return;
  chosen = null;
  $('import-report').hidden = true;
  $('adopt-report').hidden = true;
  $('import-name').textContent = words('plugins.import.file', { file: file.name, size: zipCore.sizeLabel(file.size) });
  const tooLarge = zipCore.fileRefusal(file.size, importInfo.limit);
  if (tooLarge) {
    status(tooLarge, 'error', null, 'import-status');
    return;
  }
  status(words('common.checking'), '', null, 'import-status');
  $('import-choose').disabled = true;
  try {
    chosen = { zip: await base64Of(file), plan: null };
    const res = await call('/plugin-files/check', { zip: chosen.zip });
    if (res.ok) {
      showCheck(res);
      status('', '', null, 'import-status');
    } else {
      status(zipWords(res), 'error', null, 'import-status');
    }
  } catch {
    status(words('plugins.import.unreadable'), 'error', null, 'import-status');
  } finally {
    $('import-choose').disabled = false;
    $('import-choose').textContent = words('plugins.import.choose-other');
  }
}

function showCheck(res) {
  chosen.plan = res.plan;
  const p = res.plugin;
  $('import-plugin').textContent = words('plugins.import.plugin', { name: p.name, about: aboutLine(p) });
  $('import-description').textContent = p.description ?? '';
  $('import-description').hidden = !p.description;
  $('import-rights').replaceChildren(...p.permissions.map((r) => {
    const item = document.createElement('li');
    item.append(`${r.label} `, text('span', 'plugin-right-id', words('plugins.rights.id', { id: r.id })));
    return item;
  }));
  // With them, the rules copying into a type a plugin's screen reads, each said (§2.4 の 2).
  $('import-lines').replaceChildren(...checkLines(res).map(line), ...readerLinesOf(res?.plugin?.rules, screens).map(line));
  $('import-run').textContent = res.update ? words('plugins.import.run-update') : words('plugins.import.run');
  $('import-report').hidden = false;
}

async function runImport() {
  if (!chosen?.plan) return;
  $('import-run').disabled = true;
  status(words('plugins.import.running'), '', null, 'import-status');
  const res = await call('/plugin-files/import', { zip: chosen.zip, plan: chosen.plan });
  $('import-run').disabled = false;
  if (res.reason === 'plan-changed') {
    showCheck(res);
    status(words('plugins.import.plan-changed'), 'error', null, 'import-status');
    return;
  }
  if (!res.ok) {
    status(zipWords(res), 'error', null, 'import-status');
    return;
  }
  const row = res.plugins.find((q) => q.id === res.id);
  chosen = null;
  $('import-report').hidden = true;
  $('adopt-report').hidden = true;
  $('import-name').textContent = '';
  $('import-choose').textContent = words('plugins.import.choose');
  status('', '', null, 'import-status');
  // Its rules may copy into a type a screen reads: the screens and the site's rules read again first
  // (the review of #299, information 3).
  await readAround();
  render(res.plugins);
  // On to turning it on: the button is next to its rights, in its row.
  document.querySelector(`li[data-id="${res.id}"] .plugin-actions button`)?.focus();
  // A time limit the server cannot extend (installer.md §16.1): the pages' rewrite may stop halfway.
  const cut = typeof res.timeLimit?.note === 'string' ? res.timeLimit.note : '';
  status(sentences(row?.state === 'off' ? words('plugins.import.done', { name: row.name }) : words('plugins.import.updated', { name: row?.name ?? res.id }), cut), 'ok');
}

const ping = await firstCall();
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === false) {
  status(said(ping, words('plugins.page.no-server')), 'error');
} else {
  showAccount(ping.account);
  if (typeof ping.siteName === 'string') {
    $('site-name').textContent = words('plugins.page.site-heading', { site: ping.siteName });
    document.title = words('plugins.page.site-title', { site: ping.siteName });
  }
  if (await load()) await showImport();
}
