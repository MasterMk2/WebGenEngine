// The theme screen's part for those who are not designers (docs/design/palettes.md §4): a colour scheme
// chosen from a few, one main colour, the headings' looks to choose and the other looks as ticks, a sample page drawn with the draft, and
// how readable the words are. It changes the theme theme.mjs holds through setDraft and is drawn again
// from it through update(); the detailed fields keep every value, so choosing here changes them too.
// The computing is palette-core.mjs's.

import { h, newId, text } from './admin-dom.mjs';
import { createRenderer } from '../source/js/render.mjs';
import { createSourceFormat } from '../source/js/source-format.mjs';
import {
  DECOR_CHOICES, DECOR_TICKS, decorChoice, decorTicked, failureWords, KINDS, mainColorSuggestion, PAIRS, paletteColors, paletteOf, PALETTES, parseColor, ratioWords, readability, toHex, withDecorChoice, withDecorTick, withMainColor, withPalette,
} from './palette-core.mjs';
import { words, wordsLang } from './words.mjs';

// The sample page: a header that may stay at the top, a heading, words, a link, the two buttons, a
// second-level heading (its look), a card (its shadow), a notice, a third-level heading (its look), a
// section of the main colour and a dark one. Made up, so that every colour of the scheme shows.
const sampleLeadLink = '<Link href="/guide">' + words('palette.sample.lead-link') + '</Link>';
const sampleCardLink = '<Link href="/photo">' + words('palette.sample.card-link') + '</Link>';
const sampleNoticeStrong = '<Strong>' + words('palette.sample.notice-strong') + '</Strong>';
const sampleFooterLink = '<Link href="/access">' + words('palette.sample.footer-link') + '</Link>';

const SAMPLE_HEADER = [
  '<Section padding="sm">',
  '  <Stack direction="horizontal" justify="between" align="center">',
  '    <Text><Strong>' + words('palette.sample.site-name') + '</Strong></Text>',
  '    <Nav aria-label="' + words('palette.sample.nav-aria') + '">',
  '      <NavLink href="/" aria-current="page">' + words('palette.sample.nav-home') + '</NavLink>',
  '      <NavLink href="/events">' + words('palette.sample.nav-events') + '</NavLink>',
  '      <NavLink href="/contact">' + words('palette.sample.nav-contact') + '</NavLink>',
  '    </Nav>',
  '  </Stack>',
  '</Section>',
  '',
].join('\n');

const SAMPLE_PAGE = [
  '<Section padding="lg">',
  '  <Stack gap="md">',
  '    <Heading level="1">' + words('palette.sample.welcome') + '</Heading>',
  '    <Text>' + words('palette.sample.lead', { link: sampleLeadLink }) + '</Text>',
  '    <Stack direction="horizontal" gap="sm">',
  '      <Button href="/reserve">' + words('palette.sample.reserve-btn') + '</Button>',
  '      <Button href="/events" variant="secondary">' + words('palette.sample.events-btn') + '</Button>',
  '    </Stack>',
  '    <Heading level="2">' + words('palette.sample.events-h2') + '</Heading>',
  '    <Stack surface="card">',
  '      <Heading level="3">' + words('palette.sample.card-h3') + '</Heading>',
  '      <Text tone="muted">' + words('palette.sample.card-meta') + '</Text>',
  '      <Text>' + words('palette.sample.card-body', { link: sampleCardLink }) + '</Text>',
  '    </Stack>',
  '    <Stack surface="notice">',
  '      <Text>' + words('palette.sample.notice-text', { strong: sampleNoticeStrong }) + '</Text>',
  '    </Stack>',
  '    <Heading level="3">' + words('palette.sample.reserve-h3') + '</Heading>',
  '    <Text>' + words('palette.sample.reserve-body') + '</Text>',
  '  </Stack>',
  '</Section>',
  '<Section padding="lg" background="primary">',
  '  <Stack gap="sm">',
  '    <Heading level="2">' + words('palette.sample.member-h2') + '</Heading>',
  '    <Text>' + words('palette.sample.member-body') + '</Text>',
  '    <Stack direction="horizontal" gap="sm">',
  '      <Button href="/join">' + words('palette.sample.join-btn') + '</Button>',
  '      <Button href="/member" variant="secondary">' + words('palette.sample.member-btn') + '</Button>',
  '    </Stack>',
  '  </Stack>',
  '</Section>',
  '<Section padding="lg" background="inverse">',
  '  <Text>' + words('palette.sample.footer', { link: sampleFooterLink }) + '</Text>',
  '</Section>',
  '',
].join('\n');

// The swatches of a scheme, under its name (no words on them): the page's ground first, as the kinds
// of schemes differ in it.
const SWATCHES = [['background', words('palette.swatch.background')], ['primary', words('palette.swatch.primary')], ['subtle', words('palette.swatch.subtle')], ['inverse', words('palette.swatch.inverse')]];
const MAIN_HINT = words('palette.main.hint');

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

  // ---- the schemes, under their kinds (a white page, a pale one, a dark one): one radio group each,
  // named by the list's title and the kind's. The radios share one name, so the arrow keys go on from
  // one kind to the next.
  const now = text('p', 'palette-now', '');
  const listTitle = newId('pl');
  const list = h('div', { class: 'palette-list' });
  const radios = [];
  for (const kind of KINDS) {
    const kindTitle = newId('pk');
    const options = h('div', { class: 'palette-options', role: 'radiogroup', 'aria-labelledby': `${listTitle} ${kindTitle}` });
    for (const p of PALETTES.filter((x) => x.kind === kind.id)) {
      const colors = paletteColors(p);
      const radio = h('input', { type: 'radio', name: 'palette', value: p.id });
      radio.addEventListener('change', () => {
        if (!radio.checked) return;
        basedOn = p;
        setDraft(withPalette(draft, p));
      });
      options.append(h('label', { class: 'palette-option' },
        radio,
        h('span', { class: 'palette-name' },
          text('span', '', p.name),
          p.note ? text('span', 'palette-note', p.note) : null,
          h('span', { class: 'palette-swatches', 'aria-hidden': 'true' }, SWATCHES.map(([k, w]) => swatch(colors[k], 'palette-swatch', w))))));
      radios.push({ p, radio });
    }
    list.append(h('div', { class: 'palette-kind' }, h('p', { class: 'palette-kind-title', id: kindTitle, text: kind.name }), options));
  }

  // ---- the main colour
  const mainId = newId('pm');
  const mainSwatch = h('input', { type: 'color', 'aria-label': words('palette.main.aria') });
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
    mainNote.textContent = ok || mainText.value.trim() === '' ? MAIN_HINT : words('palette.main.invalid');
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
  const frame = h('iframe', { class: 'palette-frame', title: words('palette.frame.title'), sandbox: 'allow-same-origin' });
  const frameNote = text('p', 'design-note', '');
  frameNote.hidden = true;
  const readTitle = newId('pr');
  const readList = h('div', { class: 'palette-readable', role: 'status', 'aria-live': 'polite' });

  const controls = h('fieldset', { class: 'palette-controls', disabled: readOnly },
    h('legend', { class: 'sr-only', text: words('palette.controls.legend') }),
    h('div', { class: 'palette-block' },
      h('h3', { id: listTitle, text: words('palette.schemes.title') }),
      text('p', 'posts-hint', words('palette.schemes.hint')),
      now,
      list),
    h('div', { class: 'palette-block form-field' },
      h('h3', {}, h('label', { for: mainId, text: words('palette.main.title') })),
      text('p', 'posts-hint', words('palette.main.intro')),
      h('span', { class: 'color-row' }, mainSwatch, mainText),
      mainNote,
      suggestion),
    h('div', { class: 'palette-block' },
      h('h3', { text: words('palette.style.title') }),
      choices.map((x) => x.el),
      ticks.map((x) => x.el)));
  const check = h('section', { class: 'palette-check', 'aria-labelledby': readTitle },
    h('h3', { id: readTitle, text: words('palette.check.title') }),
    text('p', 'posts-hint', words('palette.check.hint')),
    readList);
  const body = h('div', { class: 'palette-body' },
    controls,
    h('div', { class: 'palette-side' },
      h('figure', { class: 'palette-sample' }, h('figcaption', { text: words('palette.frame.caption') }), frame, frameNote),
      check));
  host.replaceChildren(
    h('div', { class: 'palette-head' },
      h('h2', { text: words('palette.head.title') }),
      text('p', 'posts-hint', words('palette.head.hint'))),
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
      frameNote.textContent = words(made ? 'palette.preview.error-after' : 'palette.preview.error-initial');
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
      `<!doctype html><html lang="${wordsLang()}"><head><meta charset="utf-8"><style id="theme"></style></head><body>`,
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
      frameNote.textContent = words('palette.preview.load-failed');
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
    if (r.unread.length > 0) items.push(text('p', 'palette-unread', words('palette.unread', { fields: r.unread.map(colorWord).join(words('common.list.separator')) })));
    if (r.failing.length > 0) {
      items.push(text('p', 'palette-bad', words('palette.failing', { count: r.failing.length })));
      items.push(h('ul', {}, r.failing.map((p) => text('li', '', failureWords(p)))));
      if (suggested !== null) items.push(text('p', 'posts-hint', words('palette.failing.suggest')));
      else if (!readOnly) items.push(text('p', 'posts-hint', words('palette.failing.choose-scheme')));
    } else if (r.unread.length === 0) {
      items.push(text('p', 'palette-good', words('palette.readable.all-good', { count: PAIRS.length })));
    }
    readList.replaceChildren(...items);
    note.hidden = r.failing.length === 0;
    note.replaceChildren(words('palette.note.failing', { count: r.failing.length }), ' ', h('button', {
      type: 'button',
      text: words('palette.note.view'),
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
    const why = s.failing.length > 1
      ? words('palette.suggest.why-more', { first: first.words, count: s.failing.length })
      : words('palette.suggest.why', { first: first.words });
    if (s.sameColor) {
      const inkLabel = words(s.theme.color['on-primary'] === '#ffffff' ? 'palette.suggest.on-white' : 'palette.suggest.on-dark');
      suggestion.replaceChildren(text('p', '', words('palette.suggest.fix-on', { why, color: inkLabel })),
        h('button', { type: 'button', text: words('palette.suggest.use-on', { color: inkLabel }), onclick: () => setDraft(withMainColor(draft, s.color)) }));
    } else {
      suggestion.replaceChildren(text('p', '', words('palette.suggest.fix-shade', { why, tone: words(s.darker ? 'palette.suggest.tone-darker' : 'palette.suggest.tone-lighter') })),
        h('div', { class: 'palette-suggest-row' },
          swatch(s.color, 'palette-swatch big'),
          h('code', { text: s.color }),
          h('button', { type: 'button', text: words('palette.suggest.use-color'), onclick: () => setDraft(withMainColor(draft, s.color)) })));
    }
    suggestion.hidden = false;
  }

  function update(next, { sending = false } = {}) {
    draft = next;
    body.inert = sending;
    const of = paletteOf(draft);
    for (const { p, radio } of radios) radio.checked = of?.palette === p;
    if (of === null) now.textContent = words('palette.now.custom');
    else if (!of.mainChanged) now.textContent = words('palette.now.scheme', { name: of.palette.name });
    else {
      const named = of.from.includes(basedOn) ? basedOn : of.from.length === 1 ? of.from[0] : null;
      now.textContent = named !== null ? words('palette.now.modified', { name: named.name }) : words('palette.now.modified-unnamed');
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
