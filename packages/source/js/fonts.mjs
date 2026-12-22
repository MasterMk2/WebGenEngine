// A site's design (docs/design/design.md): the fonts an admin may choose from ../fonts.json, laid over
// the operator's theme. Behaviour must match php/Fonts.php; both are checked against
// ../fixtures/render/design.json by their run-fixtures scripts.

import { said, told } from './messages.mjs';

// json_decode gives [] for both {} and []; a design's objects may be either when empty.
const isObject = (v) => v !== null && typeof v === 'object' && (!Array.isArray(v) || v.length === 0);
const own = (o, k) => Object.prototype.hasOwnProperty.call(o, k);

export function createFonts(list) {
  const byId = new Map(list.fonts.map((f) => [f.id, f]));
  const slots = list.slots;

  const fontOf = (id) => (typeof id === 'string' && byId.has(id) ? byId.get(id) : null);

  // The first problem of a design as it is saved, in a fixed order shared with PHP: its fonts by slot,
  // then unknown slots, then unknown keys. Null when it may be saved.
  function check(design) {
    if (!isObject(design)) return told({ key: '', words: said('source-errors.design.object') });
    if (own(design, 'fonts')) {
      const fonts = design.fonts;
      if (!isObject(fonts)) return told({ key: 'fonts', words: said('source-errors.option.object') });
      for (const slot of slots) {
        if (own(fonts, slot) && fontOf(fonts[slot]) === null) return told({ key: `fonts.${slot}`, words: said('source-errors.design.font') });
      }
      for (const k of Object.keys(fonts)) {
        if (!slots.includes(k)) return told({ key: `fonts.${k}`, words: said('source-errors.design.slot') });
      }
    }
    for (const k of Object.keys(design)) {
      if (k !== 'fonts') return told({ key: k, words: said('source-errors.option.key') });
    }
    return null;
  }

  // The slots the design sets to a candidate. A saved design whose font left the list (a new version
  // of WGE) leaves that slot to the theme, so a site never stops being written over it.
  function chosen(design) {
    const fonts = isObject(design) && isObject(design.fonts) ? design.fonts : {};
    const out = {};
    for (const slot of slots) {
      if (own(fonts, slot) && fontOf(fonts[slot]) !== null) out[slot] = fontOf(fonts[slot]);
    }
    return out;
  }

  // The one stylesheet of Google Fonts for the candidates named, in the list's order, each once
  // (css2 API, font-display: swap); null when none of them is Google's. `text` (the admins' screen
  // only) asks for just the letters of a sample.
  function google(ids, { text = null } = {}) {
    const families = list.fonts.filter((f) => f.kind === 'google' && ids.includes(f.id));
    if (families.length === 0) return null;
    const query = families.map((f) => `family=${f.family.replace(/ /g, '+')}:wght@${[...f.weights].sort((a, b) => a - b).join(';')}`);
    query.push(`display=${list.google.display}`);
    if (text !== null) query.push(`text=${encodeURIComponent(text)}`);
    return `${list.google.css}?${query.join('&')}`;
  }

  // The operator's theme with the design on it: each slot it sets gets its candidate's stack. The
  // theme's own stylesheets stay while a slot still uses the theme's own font (the body's, or the
  // headings' when the theme has one), and Google's comes after them. One stylesheet is written as
  // a string, as a theme has it; none leaves the key out.
  function apply(theme, design) {
    const set = chosen(design);
    if (Object.keys(set).length === 0) return theme;
    const font = { ...theme.font };
    for (const [slot, f] of Object.entries(set)) font[slot] = f.stack;
    const usesOwn = slots.some((slot) => !own(set, slot) && (slot === 'body' || own(theme.font, slot)));
    const sheets = [...(usesOwn ? stylesheets(theme) : []), ...[google(Object.values(set).map((f) => f.id))].filter((s) => s !== null)];
    delete font.stylesheet;
    if (sheets.length === 1) font.stylesheet = sheets[0];
    if (sheets.length > 1) font.stylesheet = sheets;
    return { ...theme, font };
  }

  return { slots, fonts: list.fonts, groups: list.groups, fontOf, check, chosen, google, apply };
}

// The stylesheets a theme loads its fonts from (rendering.md §4): none, one, or a list.
export function stylesheets(theme) {
  const s = theme?.font?.stylesheet;
  if (s === undefined) return [];
  return Array.isArray(s) ? [...s] : [s];
}
