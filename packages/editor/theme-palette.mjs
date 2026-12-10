// The theme screen's part for those who are not designers (docs/design/palettes.md §4): a colour scheme
// chosen from a few, one main colour, the headings' looks to choose and the other looks as ticks, a sample page drawn with the draft, and
// how readable the words are. It changes the theme theme.mjs holds through setDraft and is drawn again
// from it through update(); the detailed fields keep every value, so choosing here changes them too.
// The computing is palette-core.mjs's.

import { h, newId, text } from './admin-dom.mjs';
import { createRenderer } from '../source/js/render.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import {
  DECOR_CHOICES, DECOR_TICKS, decorChoice, decorTicked, failureWords, mainColorSuggestion, PAIRS, paletteColors, paletteOf, PALETTES, parseColor, ratioWords, readability, toHex, withDecorChoice, withDecorTick, withMainColor, withPalette,
} from './palette-core.mjs';

// The sample page: a header that may stay at the top, a heading, words, a link, the two buttons, a
// second-level heading (its look), a card (its shadow), a notice, a third-level heading (its look), a
// section of the main colour and a dark one. Made up, so that every colour of the scheme shows.
const SAMPLE_HEADER = `<Section padding="sm">
  <Stack direction="horizontal" justify="between" align="center">
    <Text><Strong>みどり町公民館</Strong></Text>
    <Nav aria-label="メニュー">
      <NavLink href="/" aria-current="page">ホーム</NavLink>
      <NavLink href="/events">催し</NavLink>
      <NavLink href="/contact">お問い合わせ</NavLink>
    </Nav>
  </Stack>
</Section>
`;
const SAMPLE_PAGE = `<Section padding="lg">
  <Stack gap="md">
    <Heading level="1">ようこそ、みどり町公民館へ</Heading>
    <Text>催しの案内や部屋の予約は、このサイトからどうぞ。くわしくは<Link href="/guide">利用の案内</Link>をご覧ください。</Text>
    <Stack direction="horizontal" gap="sm">
      <Button href="/reserve">部屋を予約する</Button>
      <Button href="/events" variant="secondary">催しを見る</Button>
    </Stack>
    <Heading level="2">今月の催し</Heading>
    <Stack surface="card">
      <Heading level="3">春の写真展</Heading>
      <Text tone="muted">3月10日〜24日・1階の展示室</Text>
      <Text>町の人が撮った春の写真を並べます。<Link href="/photo">出品の案内</Link></Text>
    </Stack>
    <Stack surface="notice">
      <Text><Strong>お知らせ</Strong>　3月20日は、館内の点検のため休館します。</Text>
    </Stack>
    <Heading level="3">部屋の予約</Heading>
    <Text>予約は、利用する日の 2 か月前から受け付けます。</Text>
  </Stack>
</Section>
<Section padding="lg" background="primary">
  <Stack gap="sm">
    <Heading level="2">会員を募集しています</Heading>
    <Text>年会費は 1,000 円です。会員は部屋を 1 か月前から予約できます。</Text>
    <Stack direction="horizontal" gap="sm">
      <Button href="/join">申し込む</Button>
      <Button href="/member" variant="secondary">会員の案内</Button>
    </Stack>
  </Stack>
</Section>
<Section padding="lg" background="inverse">
  <Text>みどり町公民館　開館 9:00〜21:00（月曜休館）　<Link href="/access">交通の案内</Link></Text>
</Section>
`;

// The swatches of a scheme, beside its name (no words on them).
const SWATCHES = [['primary', 'メインカラー'], ['subtle', '薄い色'], ['inverse', '濃い色']];
const MAIN_HINT = '選ぶと、メインカラーの上の文字色（白か黒に近い色）が自動で決まります。文字色・薄い色・線の色・濃い色もメインカラーに合わせて変わります（詳細設定で選んだ色はそのままです）。';

/** A square of a colour (its colour set through the style object, not an attribute). */
function swatch(color, className = 'palette-swatch', title = null) {
  const el = h('span', { class: className, title, 'aria-hidden': 'true' });
  el.style.background = color;
  return el;
}

let baseCss = null;
const baseCssLoaded = fetch('../source/render/base.css', { cache: 'no-store' })
  .then((r) => (r.ok ? r.text() : null))
  .catch(() => null)
  .then((css) => {
    baseCss = css;
  });

/**
 * Draws the part in $host. $setDraft(theme) gives theme.mjs a new draft (it then fills the detailed
 * fields and calls update). $colorWord(key) is a colour's name on the screen. $note is the line by the
 * save button that says how many pairs read poorly. Returns { update(draft, { sending }) }.
 */
export function mountPalette({ host, note, schema, readOnly, setDraft, colorWord }) {
  const sf = createSourceFormat(schema);
  const docs = { header: sf.parse(SAMPLE_HEADER), page: sf.parse(SAMPLE_PAGE) };
  let draft = null;
  // The scheme chosen last on this screen: the one named when the main colour was changed after it.
  let basedOn = null;

  // ---- the schemes
  const now = text('p', 'palette-now', '');
  const list = h('div', { class: 'palette-list' });
  const radios = PALETTES.map((p) => {
    const colors = paletteColors(p);
    const radio = h('input', { type: 'radio', name: 'palette', value: p.id });
    radio.addEventListener('change', () => {
      if (!radio.checked) return;
      basedOn = p;
      setDraft(withPalette(draft, p));
    });
    list.append(h('label', { class: 'palette-option' },
      radio,
      h('span', { class: 'palette-swatches', 'aria-hidden': 'true' }, SWATCHES.map(([k, w]) => swatch(colors[k], 'palette-swatch', w))),
      h('span', { class: 'palette-name' }, text('span', '', p.name), p.note ? text('span', 'palette-note', p.note) : null)));
    return { p, radio };
  });
  const listTitle = newId('pl');
  list.setAttribute('role', 'radiogroup');
  list.setAttribute('aria-labelledby', listTitle);

  // ---- the main colour
  const mainId = newId('pm');
  const mainSwatch = h('input', { type: 'color', 'aria-label': 'メインカラーを選ぶ' });
  const mainText = h('input', { id: mainId, autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', 'aria-describedby': `${mainId}-note` });
  const mainNote = text('p', 'posts-hint', '');
  mainNote.id = `${mainId}-note`;
  const suggestion = h('div', { class: 'palette-suggest', role: 'status', 'aria-live': 'polite' });
  const chooseMain = (hex) => {
    const c = parseColor(hex);
    if (c === null || !/^#[0-9a-fA-F]{6}$/.test(hex)) return false;
    setDraft(withMainColor(draft, toHex(c)));
    return true;
  };
  mainSwatch.addEventListener('input', () => {
    mainText.value = mainSwatch.value;
    chooseMain(mainSwatch.value);
  });
  mainText.addEventListener('input', () => {
    const ok = chooseMain(mainText.value.trim());
    mainNote.textContent = ok || mainText.value.trim() === '' ? MAIN_HINT : '#rrggbb の形で入力します（# と 0〜9・a〜f の 6 文字）。例: #0b57d0';
    mainNote.classList.toggle('problem', !ok && mainText.value.trim() !== '');
  });
  mainText.addEventListener('change', () => {
    // Left with a value that is not a colour: it shows the main colour again.
    if (!/^#[0-9a-fA-F]{6}$/.test(mainText.value.trim())) mainText.value = draft.color?.primary ?? '';
    mainNote.textContent = MAIN_HINT;
    mainNote.classList.remove('problem');
  });

  // ---- the looks: the headings' chosen from their values, the others ticked
  const choices = DECOR_CHOICES.filter((c) => Array.isArray(schema?.theme?.decor?.[c.key])).map((c) => {
    const id = newId('pd');
    // Only the values the schema gives (a schema older than this list leaves the rest out).
    const known = c.choices.filter(([v]) => schema.theme.decor[c.key].includes(v));
    const select = h('select', { id, 'aria-describedby': `${id}-note` }, known.map(([v, w]) => h('option', { value: v, text: w })));
    select.addEventListener('change', () => setDraft(withDecorChoice(draft, c, select.value)));
    const el = h('div', { class: 'palette-choice form-field' }, h('label', { for: id, text: c.words }), select, h('p', { class: 'posts-hint', id: `${id}-note`, text: c.hint }));
    return { c, select, el };
  });
  const ticks = DECOR_TICKS.filter((t) => Array.isArray(schema?.theme?.decor?.[t.key])).map((t) => {
    const id = newId('pd');
    const box = h('input', { type: 'checkbox', id, 'aria-describedby': `${id}-note` });
    box.addEventListener('change', () => setDraft(withDecorTick(draft, t, box.checked)));
    const el = h('div', { class: 'palette-tick' }, box, h('label', { for: id, text: t.words }), h('p', { class: 'posts-hint', id: `${id}-note`, text: t.hint }));
    return { t, box, el };
  });

  // ---- the sample and how readable it is
  const frame = h('iframe', { class: 'palette-frame', title: 'プレビュー（選択中の色とスタイル）', sandbox: 'allow-same-origin' });
  const frameNote = text('p', 'design-note', '');
  frameNote.hidden = true;
  const readTitle = newId('pr');
  const readList = h('div', { class: 'palette-readable', role: 'status', 'aria-live': 'polite' });

  const controls = h('fieldset', { class: 'palette-controls', disabled: readOnly },
    h('legend', { class: 'sr-only', text: '配色とスタイルを選ぶ' }),
    h('div', { class: 'palette-block' },
      h('h3', { id: listTitle, text: '配色' }),
      text('p', 'posts-hint', '色の組み合わせを選びます。どれも文字が読みやすいことを確認済みです。'),
      now,
      list),
    h('div', { class: 'palette-block form-field' },
      h('h3', {}, h('label', { for: mainId, text: 'メインカラー' })),
      text('p', 'posts-hint', 'ボタン・リンク・見出しの線などの色です。左の四角を押して選ぶか、右の欄にカラーコード（例: #0b57d0）を入力します。'),
      h('span', { class: 'color-row' }, mainSwatch, mainText),
      mainNote,
      suggestion),
    h('div', { class: 'palette-block' },
      h('h3', { text: 'スタイル' }),
      choices.map((x) => x.el),
      ticks.map((x) => x.el)));
  const check = h('section', { class: 'palette-check', 'aria-labelledby': readTitle },
    h('h3', { id: readTitle, text: '読みやすさ' }),
    text('p', 'posts-hint', '公開ページの文字と背景の組み合わせごとに、コントラスト比（色の明るさの差）を確認しています。目安は 4.5 : 1 以上（入力欄の枠は 3 : 1 以上）です。読みにくい箇所があっても保存できますが、修正をおすすめします。'),
    readList);
  const body = h('div', { class: 'palette-body' },
    controls,
    h('div', { class: 'palette-side' },
      h('figure', { class: 'palette-sample' }, h('figcaption', { text: 'プレビュー（架空のページ）' }), frame, frameNote),
      check));
  host.replaceChildren(
    h('div', { class: 'palette-head' },
      h('h2', { text: '配色とスタイル' }),
      text('p', 'posts-hint', 'ここで選ぶと、下の「詳細設定」の値も変わります。「保存」を押すまで、サイトには反映されません。')),
    body);
  mainNote.textContent = MAIN_HINT;

  // ---- the sample page, made once; only its stylesheet changes as the draft does (choosing a colour
  // sends many changes, and making the page again would reload it and lose where it is scrolled to).
  let drawnCss = null;
  let style = null;
  let made = false;
  function drawSample() {
    if (baseCss === null) return;
    let renderer;
    try {
      renderer = createRenderer(schema, draft, baseCss);
    } catch {
      frameNote.textContent = made ? '詳細設定に誤りがあるため、プレビューは変更前の色のままです。' : 'このテーマには使えない値があるため、プレビューを表示できません。詳細設定の赤字か、上のメッセージを確認してください。';
      frameNote.hidden = false;
      return;
    }
    frameNote.hidden = true;
    drawnCss = renderer.stylesheet({});
    if (style !== null && style.isConnected) style.textContent = drawnCss;
    if (made) return;
    // The page itself does not depend on the theme: made once, its stylesheet put in when it has loaded.
    made = true;
    frame.srcdoc = [
      '<!doctype html><html lang="ja"><head><meta charset="utf-8"><style id="theme"></style></head><body>',
      `<header class="wge-site-header">\n${renderer.renderFragment(docs.header, '  ', { inert: true })}</header>`,
      `<main class="wge-page">\n${renderer.renderFragment(docs.page, '  ', { inert: true })}</main>`,
      '</body></html>',
    ].join('\n');
  }
  frame.addEventListener('load', () => {
    const doc = frame.contentDocument;
    if (!doc) return;
    // A link in the sample goes nowhere: it shows how the page looks. Nor does the keyboard stop at
    // each: the sample is one stop (its page scrolls with the arrow keys), then the detailed settings.
    doc.addEventListener('click', (e) => e.preventDefault());
    for (const el of doc.querySelectorAll('a, button, input, select, textarea, summary')) el.tabIndex = -1;
    style = doc.getElementById('theme');
    if (style !== null) style.textContent = drawnCss ?? '';
  });
  baseCssLoaded.then(() => {
    if (baseCss === null) {
      frameNote.textContent = 'プレビューを読み込めませんでした。色とスタイルは選べます。';
      frameNote.hidden = false;
      return;
    }
    if (draft !== null) drawSample();
  });

  // ---- drawn again from the draft (a line that says the same is left as it is, so that a screen
  // reader does not say it again while a colour is being chosen)
  let saidReadable = null;
  let saidSuggestion; // undefined until drawn once
  const readTitleEl = check.querySelector('h3');
  readTitleEl.tabIndex = -1;
  function drawReadable(suggested) {
    const r = readability(draft?.color);
    const key = JSON.stringify([r.unread, r.failing.map((p) => [p.id, ratioWords(p.ratio)]), suggested !== null]);
    if (key === saidReadable) return;
    saidReadable = key;
    const items = [];
    if (r.unread.length > 0) items.push(text('p', 'palette-unread', `形式が正しくない色があるため、その色を使う箇所は確認していません: ${r.unread.map(colorWord).join('、')}`));
    if (r.failing.length > 0) {
      items.push(text('p', 'palette-bad', `読みにくい箇所が ${r.failing.length} か所あります。`));
      items.push(h('ul', {}, r.failing.map((p) => text('li', '', failureWords(p)))));
      if (suggested !== null) items.push(text('p', 'posts-hint', 'メインカラーが関係する箇所は、「メインカラー」の下の提案で修正できます。'));
      else if (!readOnly) items.push(text('p', 'posts-hint', '配色の候補から選び直すと、すべて読みやすくなります。'));
    } else if (r.unread.length === 0) {
      items.push(text('p', 'palette-good', `すべての箇所が目安を満たしています（${PAIRS.length} の組み合わせ）。`));
    }
    readList.replaceChildren(...items);
    note.hidden = r.failing.length === 0;
    note.replaceChildren(`読みにくい色の組み合わせが ${r.failing.length} か所あります（保存はできます）。`, ' ', h('button', {
      type: 'button',
      text: '見る',
      onclick: () => {
        check.scrollIntoView({ block: 'center' });
        readTitleEl.focus({ preventScroll: true });
      },
    }));
  }

  function drawSuggestion(s) {
    // The buttons make it from the draft when pressed, so that a change since (a look ticked) stays.
    const key = s === null ? null : JSON.stringify([s.color, s.sameColor, s.failing.map((p) => p.id), s.theme.color['on-primary']]);
    if (key === saidSuggestion) return;
    saidSuggestion = key;
    if (s === null) {
      suggestion.replaceChildren();
      suggestion.hidden = true;
      return;
    }
    const first = s.failing[0];
    const more = s.failing.length > 1 ? `など ${s.failing.length} か所` : '';
    const why = `この色では、${first.words}${more}が読みにくくなります。`;
    if (s.sameColor) {
      const words = s.theme.color['on-primary'] === '#ffffff' ? '白' : '黒に近い色';
      suggestion.replaceChildren(text('p', '', `${why}メインカラーの上の文字色を${words}にすると、すべて読みやすくなります。`),
        h('button', { type: 'button', text: `メインカラー上の文字を${words}にする`, onclick: () => setDraft(withMainColor(draft, s.color)) }));
    } else {
      suggestion.replaceChildren(text('p', '', `${why}同じ色合いで${s.darker ? '少し濃く' : '少し明るく'}した色なら、すべて読みやすくなります。`),
        h('div', { class: 'palette-suggest-row' },
          swatch(s.color, 'palette-swatch big'),
          h('code', { text: s.color }),
          h('button', { type: 'button', text: 'この色にする', onclick: () => setDraft(withMainColor(draft, s.color)) })));
    }
    suggestion.hidden = false;
  }

  function update(next, { sending = false } = {}) {
    draft = next;
    body.inert = sending;
    const of = paletteOf(draft);
    for (const { p, radio } of radios) radio.checked = of?.palette === p;
    if (of === null) now.textContent = '現在の配色: 候補にない色（詳細設定で選んだ色）';
    else if (!of.mainChanged) now.textContent = `現在の配色: ${of.palette.name}`;
    else {
      const named = of.from.includes(basedOn) ? basedOn : of.from.length === 1 ? of.from[0] : null;
      now.textContent = named !== null ? `現在の配色: ${named.name}（メインカラーを変更）` : '現在の配色: 候補の配色のメインカラーを変更したもの';
    }
    const primary = typeof draft?.color?.primary === 'string' ? draft.color.primary : '';
    const solid = parseColor(primary);
    mainSwatch.value = solid === null ? '#ffffff' : toHex(solid);
    mainSwatch.classList.toggle('unset', solid === null);
    if (document.activeElement !== mainText) mainText.value = primary;
    for (const { c, select } of choices) select.value = decorChoice(draft, c);
    for (const { t, box } of ticks) box.checked = decorTicked(draft, t);
    const suggested = readOnly ? null : mainColorSuggestion(draft);
    drawSuggestion(suggested);
    drawReadable(suggested);
    drawSample();
  }

  return { update };
}
