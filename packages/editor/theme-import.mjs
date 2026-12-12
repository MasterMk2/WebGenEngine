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
// on one by one without it still has this part (theme-import.md §6).

import { h, newId, status, text } from './admin-dom.mjs';
import { failureWords, readability } from './palette-core.mjs';
import { checkFiles, convertWpTheme, mergeStyle, readFile, REPORT_GROUPS, SCREEN, sortFiles } from './wp-theme-core.mjs';

// fonts.json's candidates: undefined until first needed, null when they could not be read (a front
// that does not pass the file on; theme-import.md §6).
let fontList;
async function loadFonts() {
  if (fontList !== undefined) return fontList;
  try {
    const res = await fetch('../source/fonts.json', { cache: 'no-store' });
    const data = res.ok ? await res.json() : null;
    fontList = Array.isArray(data?.fonts) ? data.fonts : null;
  } catch {
    fontList = null;
  }
  return fontList;
}

const KIND_WORDS = { system: '端末のフォント', google: 'Google Fonts' };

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
  const styleBox = h('div', { class: 'import-styles', hidden: true }, h('h3', { id: styleTitle, text: 'WordPress のスタイル' }), styleNote, styleList);

  const changesHead = text('h3', '', '');
  const changesList = h('ul', { class: 'import-changes' });
  const changesNone = text('p', 'posts-hint', '');
  const approxNote = text('p', 'posts-hint', `画面の幅で変わる大きさは、幅 ${SCREEN}px のときの値にしました。スマホ表示では WordPress と大きさが違って見えることがあります。`);
  const fontsList = h('ul', { class: 'import-fonts' });
  const fontsNote = text('p', 'posts-hint', 'フォントはこの画面では変更しません。近いフォントを「フォント」の画面で選んでください。');
  const readLine = h('div', { class: 'import-readable' });
  const apply = h('button', { type: 'button', text: 'この内容を反映' });
  const applyLine = h('p', { class: 'posts-status', role: 'status', 'aria-live': 'polite' });
  const reportSummary = h('summary', {});
  const reportBody = h('div', { class: 'import-report-body' });
  const report = h('details', { class: 'look-more import-report' }, reportSummary, reportBody);
  const result = h('div', { class: 'import-result', hidden: true },
    h('section', { class: 'import-block' }, changesHead, changesNone, changesList, approxNote),
    h('section', { class: 'import-block' }, text('h3', '', 'フォント'), fontsList, fontsNote),
    h('section', { class: 'import-block' }, text('h3', '', '読みやすさ'), readLine),
    h('div', { class: 'import-apply' }, apply, applyLine),
    report);
  // What was handed from 「WordPress からインポート」, said above its values.
  const handedHead = text('span', '', '');
  const handedWords = text('p', 'posts-hint', '');
  const handedNote = h('div', { class: 'import-handed', hidden: true },
    h('h3', {}, handedHead, ' ', text('span', 'trial-tag', '試験提供')), handedWords);
  const AFTER = '「この内容を反映」を押して見本と読みやすさを確認し、「保存」すると、サイトの色とスタイルが変わります。';
  const showHanded = (head, words) => {
    handedHead.textContent = head;
    handedWords.textContent = `${words}${AFTER}`;
    handedNote.hidden = false;
  };
  const box = h('fieldset', { class: 'import-box', disabled: readOnly },
    text('p', 'posts-hint', 'WordPress のテーマのフォルダにある theme.json を選びます。styles フォルダの .json も一緒に選ぶと、スタイルを選べます。選んだファイルはこの画面の中で読むだけで、「保存」を押すまでサイトは変わりません。'),
    h('div', { class: 'form-field import-pick' }, h('label', { for: inputId, text: 'テーマのファイル（theme.json と styles フォルダの .json）' }), input),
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

  const words = (key) => {
    const w = fieldWords(key);
    return key.startsWith('space.') ? `余白「${w}」` : w;
  };
  const valueWords = (key, v) => (v !== '' ? v : key.startsWith('color.') ? '既定（ほかの色から自動）' : '既定');
  const changeItem = (c) => h('li', {},
    text('span', 'import-what', words(c.key)),
    h('span', { class: 'import-values' },
      c.key.startsWith('color.') && c.from !== '' ? swatch(c.from) : null, text('span', '', valueWords(c.key, c.from)),
      text('span', 'import-arrow', '→'),
      c.swatch ? swatch(c.swatch) : null, h('strong', { text: valueWords(c.key, c.to) })),
    text('span', 'import-why', c.basis));

  function drawStyles() {
    const options = [...(sorted.base !== null ? [[-1, '元のテーマ（既定のスタイル）']] : []), ...sorted.styles.map((s, i) => [i, s.title])];
    styleBox.hidden = sorted.styles.length === 0;
    styleNote.textContent = sorted.base === null ? 'テーマ本体（theme.json）が選ばれていないため、スタイルの中の値だけをインポートします。' : 'WordPress のサイトエディターの「スタイル」で選べる見た目です。1 つ選んでください。';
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
        status(line, '「WordPress からインポート」の画面から渡されたテーマの色とスタイルを、変換できませんでした。「色・スタイル」の画面で theme.json を選択してください。', 'error');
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
    changesHead.textContent = isApplied ? `反映した項目（${shown.length} 項目）` : `変わるところ（${shown.length} 項目）`;
    changesList.replaceChildren(...shown.map(changeItem));
    changesNone.textContent = shown.length === 0 ? '今の色・スタイルと同じです。' : '';
    changesNone.hidden = shown.length > 0;
    approxNote.hidden = !shown.some((c) => c.approx);

    fontsList.replaceChildren(...r.fonts.map((f) => {
      const slot = f.slot === 'body' ? '本文' : '見出し';
      if (f.sameAsBody) return h('li', {}, text('span', 'import-what', slot), text('span', '', '本文と同じ'));
      const near = f.candidate === null ? (f.problem ?? '候補を決められません') : `近い候補「${f.candidate.label}」（${KIND_WORDS[f.candidate.kind] ?? f.candidate.kind}）${f.same ? '。今のフォントと同じです' : ''}`;
      return h('li', {},
        text('span', 'import-what', `${slot}: ${f.words}`),
        text('span', f.candidate === null ? 'import-bad' : '', near),
        f.basis ? text('span', 'import-why', f.basis) : null);
    }));
    fontsNote.textContent = fontList === null ? 'フォントの候補を読み込めなかったため、近いフォントを表示できません。フォントは「フォント」の画面で選んでください。'
      : r.fonts.length === 0 ? 'このテーマには、本文と見出しのフォントの指定がありません。' : 'フォントはこの画面では変更しません。近いフォントを「フォント」の画面で選んでください。';

    const target = isApplied ? draft : r.theme;
    const check = readability(target.color);
    const lead = isApplied ? '反映した色では、' : '反映すると、';
    if (check.failing.length === 0 && check.unread.length === 0) readLine.replaceChildren(text('p', 'palette-good', `${lead}どの所も目安を満たしています（${check.pairs.length} の組み合わせ）。`));
    else {
      readLine.replaceChildren(
        text('p', 'palette-bad', `${lead}読みにくい組み合わせが ${check.failing.length} か所あります。`),
        h('ul', {}, check.failing.slice(0, 3).map((p) => text('li', '', failureWords(p)))),
        text('p', 'posts-hint', `${check.failing.length > 3 ? 'ほかの所も含めて、' : ''}反映したあと、上の「配色とスタイル」の読みやすさとメインカラーの案、または詳細設定で直せます。読みにくい所があっても保存はできます。`));
    }

    // The renderer's check of the whole theme: one of the values put in refused (never expected; each is checked alone).
    const blocked = !isApplied && r.refusal !== null && r.changes.some((c) => c.key === r.refusal.key);
    apply.hidden = !isApplied && r.changes.length === 0;
    apply.textContent = isApplied ? '反映済み' : 'この内容を反映';
    apply.setAttribute('aria-disabled', String(isApplied || blocked));
    if (blocked) status(applyLine, `インポートした値に、使えない値があります（設定名: ${r.refusal.key}）。詳細設定で入力してください。`, 'error');
    else if (isApplied) status(applyLine, '反映しました。見本と読みやすさを確認して「保存」を押してください。元に戻すには「変更を取り消す」を押します。', 'ok');
    else status(applyLine, r.changes.length > 0 ? '反映しても、「保存」を押すまでサイトは変わりません。' : '');

    reportSummary.textContent = `インポートできなかった項目（${r.report.length} 件）`;
    report.hidden = r.report.length === 0;
    reportBody.replaceChildren(
      text('p', 'posts-hint', 'WebGenEngine に対応する項目が無いか、値を読み取れなかったものです。必要なら詳細設定やほかの画面で修正してください。'),
      ...REPORT_GROUPS.map((g) => {
        const items = r.report.filter((x) => x.group === g.id);
        if (items.length === 0) return null;
        return h('section', { class: 'import-group' },
          text('h4', '', `${g.words}（${items.length}）`),
          h('ul', {}, items.map((x) => h('li', {},
            h('span', { class: 'import-what' }, x.swatch ? swatch(x.swatch) : null, text('span', '', x.title)),
            text('span', 'import-why', x.next ? `${x.why}。${x.next}` : `${x.why}。`)))));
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
    status(line, 'ファイルを読み込んでいます…');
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
        refused.push({ name: files[i].name, why: `${files[i].name} を読み込めませんでした。` });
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
      status(line, got.problem ?? '読み込めるファイルがありませんでした。', 'error');
      return;
    }
    sorted = got;
    chosen = sorted.base !== null ? -1 : 0;
    const parts = [sorted.base !== null ? `テーマ本体（${sorted.base.name}）` : null, sorted.styles.length > 0 ? `スタイル ${sorted.styles.length} 個` : null].filter(Boolean);
    const skipped = sorted.blockStyles.length > 0 ? `一部のブロックだけのスタイル ${sorted.blockStyles.length} 個は読み込みません。` : '';
    status(line, `${parts.join('と')}を読み込みました。${skipped}${refused.length > 0 ? '読み込めなかったファイルがあります（下の一覧）。' : ''}`, 'ok');
    drawStyles();
    convert();
  });

  if (handed !== null && applyHanded !== null) {
    fromHand = handed;
    showHanded('移行用プラグインの zip から変換した値', '「WordPress からインポート」の画面で、従来型のテーマの表示結果から推定した色とスタイルです。');
    convert();
  } else if (handedBlock !== null) {
    // Read again as chosen files are (handed texts are anyone's of this origin to write): what was not read said.
    refusedList.replaceChildren(...handedBlock.refused.map((why) => text('li', '', why)));
    refusedList.hidden = handedBlock.refused.length === 0;
    if (handedBlock.data === null) {
      status(line, '「WordPress からインポート」の画面から渡されたテーマの色とスタイルを、読み込めませんでした（下の一覧）。', 'error');
    } else {
      fromBlock = handedBlock;
      const named = handedBlock.theme !== '' ? `（テーマ「${handedBlock.theme}」）` : '';
      showHanded('ブロックテーマから変換した値', handedBlock.base && handedBlock.user
        ? `「WordPress からインポート」の画面で選んだテーマの theme.json を、サイトエディターで変更した色・スタイル${named}で上書きした値です。`
        : handedBlock.base ? '「WordPress からインポート」の画面で選んだテーマの theme.json の値です。'
          : `サイトエディターで変更した色・スタイル${named}だけの値です。テーマの theme.json が無いため、テーマの色を指す値は読み込めないことがあります（下の「インポートできなかった項目」）。`);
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
