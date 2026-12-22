// The theme screen's part that reads a WordPress block theme's theme.json (docs/design/theme-import.md
// §5): the files chosen, one of their styles, what would change and why, the candidates near the
// theme's fonts, how readable the result is, and what could not be read. "この内容を反映" changes
// theme.mjs's draft only (through setDraft); saving is the screen's own button, as for every other
// change there. The reading is wp-theme-core.mjs's; nothing here is sent anywhere.
//
// A classic theme's values handed from 「WordPress からインポート」 (the migration plugin's zip,
// classic-theme-import.md §2.7; classic-handoff-core.mjs) are shown the same way, in place of a file's:
// what would change from the draft as it is, the fonts, how readable; let go once put into the draft.
// A block theme's theme.json and its site editor's styles handed from there (theme-import.md §13) are
// read again here as chosen files are, laid, and converted as a chosen theme.json is.
// theme.mjs reads that module apart and hands it here, so that a front that passes the editor's files
// on one by one without it still has this part (theme-import.md §6). The words are wp-theme.json's.

import { h, newId, status, text } from './admin-dom.mjs';
import { failureWords, readability } from './palette-core.mjs';
import { fontNames, words } from './words.mjs';
import { checkFiles, convertWpTheme, mergeStyle, readFile, REPORT_GROUPS, SCREEN, sortFiles } from './wp-theme-core.mjs';

// fonts.json's candidates: undefined until first needed, null when they could not be read (a front
// that does not pass the file on; theme-import.md §6).
let fontList;
async function loadFonts() {
  if (fontList !== undefined) return fontList;
  try {
    const res = await fetch('../source/fonts.json', { cache: 'no-store' });
    const data = res.ok ? await res.json() : null;
    fontList = Array.isArray(data?.fonts) ? fontNames(data).fonts : null;
  } catch {
    fontList = null;
  }
  return fontList;
}

const KIND_WORDS = { system: words('wp-theme.font.system'), google: 'Google Fonts' };

/** A square of a colour (set through the style object, not an attribute). */
function swatch(color) {
  const el = h('span', { class: 'palette-swatch import-swatch', 'aria-hidden': 'true' });
  el.style.background = color;
  return el;
}

/**
 * Draws the part in $host. $getDraft() is the screen's draft, $setDraft(theme) gives it a new one (the
 * screen then fills its fields and calls update). $fieldWords(key) is a field's name on the screen.
 * $handed: a classic theme's values handed over (classic-handoff-core.mjs's handedTheme), shown first,
 * with $applyHanded (its applyHanded); $handedBlock: a block theme's handed instead (wp-global-styles-
 * core.mjs's readHandedBlock: its theme.json and site editor's styles, read and laid; theme-import.md §13),
 * converted as a chosen file is; $letGo() is called once either is put into the draft. Returns
 * { update(draft, { sending }) }.
 */
export function mountImport({ host, schema, defaults, readOnly, getDraft, setDraft, fieldWords, handed = null, applyHanded = null, handedBlock = null, letGo = () => {} }) {
  const inputId = newId('wi');
  const input = h('input', { type: 'file', id: inputId, accept: '.json,application/json', multiple: true, disabled: readOnly });
  const line = h('p', { class: 'posts-status', role: 'status', 'aria-live': 'polite' });
  const refusedList = h('ul', { class: 'import-refused', hidden: true });
  const styleTitle = newId('ws');
  const styleList = h('div', { class: 'import-style-list', role: 'radiogroup', 'aria-labelledby': styleTitle });
  const styleNote = text('p', 'posts-hint', '');
  const styleBox = h('div', { class: 'import-styles', hidden: true }, h('h3', { id: styleTitle, text: words('wp-theme.style.heading') }), styleNote, styleList);

  const changesHead = text('h3', '', '');
  const changesList = h('ul', { class: 'import-changes' });
  const changesNone = text('p', 'posts-hint', '');
  const approxNote = text('p', 'posts-hint', words('wp-theme.change.approx', { width: SCREEN }));
  const fontsList = h('ul', { class: 'import-fonts' });
  const fontsNote = text('p', 'posts-hint', words('wp-theme.font.hint'));
  const readLine = h('div', { class: 'import-readable' });
  const apply = h('button', { type: 'button', text: words('wp-theme.apply.button') });
  const applyLine = h('p', { class: 'posts-status', role: 'status', 'aria-live': 'polite' });
  const reportSummary = h('summary', {});
  const reportBody = h('div', { class: 'import-report-body' });
  const report = h('details', { class: 'look-more import-report' }, reportSummary, reportBody);
  const result = h('div', { class: 'import-result', hidden: true },
    h('section', { class: 'import-block' }, changesHead, changesNone, changesList, approxNote),
    h('section', { class: 'import-block' }, text('h3', '', words('wp-theme.font.heading')), fontsList, fontsNote),
    h('section', { class: 'import-block' }, text('h3', '', words('wp-theme.readable.heading')), readLine),
    h('div', { class: 'import-apply' }, apply, applyLine),
    report);
  // What was handed from 「WordPress からインポート」, said above its values.
  const handedHead = text('span', '', '');
  const handedWords = text('p', 'posts-hint', '');
  const handedNote = h('div', { class: 'import-handed', hidden: true },
    h('h3', {}, handedHead, ' ', text('span', 'trial-tag', words('wp-theme.handed.beta'))), handedWords);
  const showHanded = (head, about) => {
    handedHead.textContent = head;
    handedWords.textContent = [about, words('wp-theme.handed.after')].join(words('common.sentence.separator'));
    handedNote.hidden = false;
  };
  const box = h('fieldset', { class: 'import-box', disabled: readOnly },
    text('p', 'posts-hint', words('wp-theme.pick.hint')),
    h('div', { class: 'form-field import-pick' }, h('label', { for: inputId, text: words('wp-theme.pick.label') }), input),
    line, refusedList, styleBox, handedNote, result);
  host.replaceChildren(box);

  // The values handed over (classic-handoff-core.mjs), while they are what is shown.
  let fromHand = null;
  // A block theme's theme.json and site editor's styles handed over, read and laid (wp-global-styles-core.mjs's readHandedBlock), while they are what is shown.
  let fromBlock = null;
  let sorted = null;
  // The style chosen: its index in sorted.styles, -1 for the theme as it is.
  let chosen = -1;
  let converted = null;
  let drawnFor = null;
  // What was put into the draft last: { json, changes }.
  let applied = null;

  const labelOf = (key) => {
    const label = fieldWords(key);
    return key.startsWith('space.') ? words('wp-theme.change.space', { size: label }) : label;
  };
  const valueWords = (key, v) => (v !== '' ? v : key.startsWith('color.') ? words('wp-theme.change.default-auto') : words('wp-theme.change.default'));
  const changeItem = (c) => h('li', {},
    text('span', 'import-what', labelOf(c.key)),
    h('span', { class: 'import-values' },
      c.key.startsWith('color.') && c.from !== '' ? swatch(c.from) : null, text('span', '', valueWords(c.key, c.from)),
      text('span', 'import-arrow', '→'),
      c.swatch ? swatch(c.swatch) : null, h('strong', { text: valueWords(c.key, c.to) })),
    text('span', 'import-why', c.basis));

  function drawStyles() {
    const options = [...(sorted.base !== null ? [[-1, words('wp-theme.style.theme-itself')]] : []), ...sorted.styles.map((s, i) => [i, s.title])];
    styleBox.hidden = sorted.styles.length === 0;
    styleNote.textContent = sorted.base === null ? words('wp-theme.style.no-theme') : words('wp-theme.style.hint');
    styleList.replaceChildren(...options.map(([i, title]) => {
      const radio = h('input', { type: 'radio', name: `${styleTitle}-r`, value: String(i) });
      radio.checked = i === chosen;
      radio.addEventListener('change', () => {
        if (!radio.checked) return;
        chosen = i;
        applied = null;
        convert();
      });
      return h('label', { class: 'palette-option import-style' }, radio, text('span', 'palette-name', title));
    }));
  }

  /** Reads the chosen files again with the draft as it is now, and draws the result. */
  function convert() {
    const draft = getDraft();
    if (fromHand !== null) converted = applyHanded(draft, fromHand, { schema, defaults });
    else if (fromBlock !== null) {
      // As a chosen theme.json is converted; what the laying did not use said first. One that cannot be
      // converted is said and let go: kept, it would be offered again on each visit within the hour.
      let r;
      try {
        r = convertWpTheme(fromBlock.data, { schema, defaults, current: draft, fonts: fontList ?? null });
      } catch {
        fromBlock = null;
        converted = null;
        handedNote.hidden = true;
        result.hidden = true;
        letGo();
        status(line, words('wp-theme.handed.unconverted'), 'error');
        return;
      }
      converted = { ...r, report: [...fromBlock.report, ...r.report] };
    } else {
      const style = chosen >= 0 ? sorted.styles[chosen] : null;
      const merged = mergeStyle(sorted.base?.data ?? null, style?.data ?? null);
      converted = convertWpTheme(merged, { schema, defaults, current: draft, fonts: fontList ?? null });
    }
    drawnFor = JSON.stringify(draft);
    draw(draft);
  }

  function draw(draft) {
    const r = converted;
    const isApplied = applied !== null && applied.json === JSON.stringify(draft);
    // What changes now, or, just after it was put into the draft, what was put.
    const shown = isApplied ? applied.changes : r.changes;
    changesHead.textContent = isApplied ? words('wp-theme.change.applied', { count: shown.length }) : words('wp-theme.change.heading', { count: shown.length });
    changesList.replaceChildren(...shown.map(changeItem));
    changesNone.textContent = shown.length === 0 ? words('wp-theme.change.none') : '';
    changesNone.hidden = shown.length > 0;
    approxNote.hidden = !shown.some((c) => c.approx);

    fontsList.replaceChildren(...r.fonts.map((f) => {
      const slot = f.slot === 'body' ? words('wp-theme.font.body') : words('wp-theme.font.headings');
      if (f.sameAsBody) return h('li', {}, text('span', 'import-what', slot), text('span', '', words('wp-theme.font.same-as-body')));
      const font = f.candidate === null ? null : { font: f.candidate.label, kind: KIND_WORDS[f.candidate.kind] ?? f.candidate.kind };
      const near = font === null ? (f.problem ?? words('wp-theme.font.undecided')) : f.same ? words('wp-theme.font.near-same', font) : words('wp-theme.font.near', font);
      return h('li', {},
        text('span', 'import-what', words('wp-theme.font.slot', { slot, font: f.words })),
        text('span', f.candidate === null ? 'import-bad' : '', near),
        f.basis ? text('span', 'import-why', f.basis) : null);
    }));
    fontsNote.textContent = fontList === null ? words('wp-theme.font.no-list')
      : r.fonts.length === 0 ? words('wp-theme.font.no-fonts') : words('wp-theme.font.hint');

    const target = isApplied ? draft : r.theme;
    const check = readability(target.color);
    if (check.failing.length === 0 && check.unread.length === 0) readLine.replaceChildren(text('p', 'palette-good', isApplied ? words('wp-theme.readable.good-applied', { count: check.pairs.length }) : words('wp-theme.readable.good', { count: check.pairs.length })));
    else {
      readLine.replaceChildren(
        text('p', 'palette-bad', isApplied ? words('wp-theme.readable.bad-applied', { count: check.failing.length }) : words('wp-theme.readable.bad', { count: check.failing.length })),
        h('ul', {}, check.failing.slice(0, 3).map((p) => text('li', '', failureWords(p)))),
        text('p', 'posts-hint', check.failing.length > 3 ? words('wp-theme.readable.fix-more') : words('wp-theme.readable.fix')));
    }

    // The renderer's check of the whole theme: one of the values put in refused (never expected; each is checked alone).
    const blocked = !isApplied && r.refusal !== null && r.changes.some((c) => c.key === r.refusal.key);
    apply.hidden = !isApplied && r.changes.length === 0;
    apply.textContent = isApplied ? words('wp-theme.apply.done') : words('wp-theme.apply.button');
    apply.setAttribute('aria-disabled', String(isApplied || blocked));
    if (blocked) status(applyLine, words('wp-theme.apply.blocked', { key: r.refusal.key }), 'error');
    else if (isApplied) status(applyLine, words('wp-theme.apply.applied'), 'ok');
    else status(applyLine, r.changes.length > 0 ? words('wp-theme.apply.hint') : '');

    reportSummary.textContent = words('wp-theme.report.heading', { count: r.report.length });
    report.hidden = r.report.length === 0;
    reportBody.replaceChildren(
      text('p', 'posts-hint', words('wp-theme.report.hint')),
      ...REPORT_GROUPS.map((g) => {
        const items = r.report.filter((x) => x.group === g.id);
        if (items.length === 0) return null;
        return h('section', { class: 'import-group' },
          text('h4', '', words('wp-theme.report.group', { group: g.words, count: items.length })),
          h('ul', {}, items.map((x) => h('li', {},
            h('span', { class: 'import-what' }, x.swatch ? swatch(x.swatch) : null, text('span', '', x.title)),
            text('span', 'import-why', x.next ? words('wp-theme.report.why-next', { why: x.why, next: x.next }) : words('wp-theme.report.why', { why: x.why }))))));
      // A group with nothing in it is left out (replaceChildren would write a null as the word "null").
      }).filter((group) => group !== null));
    result.hidden = false;
  }

  apply.addEventListener('click', () => {
    if (apply.getAttribute('aria-disabled') === 'true' || converted === null) return;
    const theme = converted.theme;
    applied = { json: JSON.stringify(theme), changes: converted.changes };
    // Handed values are let go once in the draft: kept, they would be offered again on the next visit.
    if (fromHand !== null || fromBlock !== null) letGo();
    // The screen fills its fields from it and calls update, which draws this part again.
    setDraft(JSON.parse(applied.json));
  });

  input.addEventListener('change', async () => {
    const files = [...(input.files ?? [])];
    if (files.length === 0) return;
    status(line, words('wp-theme.pick.reading'));
    result.hidden = true;
    styleBox.hidden = true;
    handedNote.hidden = true;
    fromHand = null;
    fromBlock = null;
    applied = null;
    const { take, refused } = checkFiles(files.map((f) => ({ name: f.name, size: f.size })));
    const read = [];
    for (const i of take) {
      let content;
      try {
        content = await files[i].text();
      } catch {
        refused.push({ name: files[i].name, why: words('wp-theme.pick.unread', { name: files[i].name }) });
        continue;
      }
      const one = readFile(files[i].name, content);
      if (one.why) refused.push(one);
      else read.push(one);
    }
    await loadFonts();
    refusedList.replaceChildren(...refused.map((x) => text('li', '', x.why)));
    refusedList.hidden = refused.length === 0;
    const got = sortFiles(read);
    if (got.problem !== null || (got.base === null && got.styles.length === 0)) {
      sorted = null;
      converted = null;
      status(line, got.problem ?? words('wp-theme.pick.none'), 'error');
      return;
    }
    sorted = got;
    chosen = sorted.base !== null ? -1 : 0;
    const count = sorted.styles.length;
    const said = [sorted.base === null ? words('wp-theme.pick.read-styles', { count })
      : count > 0 ? words('wp-theme.pick.read-both', { file: sorted.base.name, count }) : words('wp-theme.pick.read-theme', { file: sorted.base.name })];
    if (sorted.blockStyles.length > 0) said.push(words('wp-theme.pick.block-styles', { count: sorted.blockStyles.length }));
    if (refused.length > 0) said.push(words('wp-theme.pick.some-unread'));
    status(line, said.join(words('common.sentence.separator')), 'ok');
    drawStyles();
    convert();
  });

  if (handed !== null && applyHanded !== null) {
    fromHand = handed;
    showHanded(words('wp-theme.handed.classic'), words('wp-theme.handed.classic-hint'));
    convert();
  } else if (handedBlock !== null) {
    // Read again as chosen files are (handed texts are anyone's of this origin to write): what was not read said.
    refusedList.replaceChildren(...handedBlock.refused.map((why) => text('li', '', why)));
    refusedList.hidden = handedBlock.refused.length === 0;
    if (handedBlock.data === null) {
      status(line, words('wp-theme.handed.unread'), 'error');
    } else {
      fromBlock = handedBlock;
      const { theme } = handedBlock;
      showHanded(words('wp-theme.handed.block'), handedBlock.base && handedBlock.user
        ? (theme !== '' ? words('wp-theme.handed.both-theme', { theme }) : words('wp-theme.handed.both'))
        : handedBlock.base ? words('wp-theme.handed.theme')
          : theme !== '' ? words('wp-theme.handed.site-theme', { theme }) : words('wp-theme.handed.site'));
      loadFonts().then(() => convert());
    }
  }

  return {
    update(draft, { sending = false } = {}) {
      box.inert = sending;
      if (converted === null || (sorted === null && fromHand === null && fromBlock === null)) return;
      // The draft changed elsewhere (a field, a scheme, applying): what would change is read again.
      if (JSON.stringify(draft) !== drawnFor) convert();
    },
  };
}
