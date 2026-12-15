// What the design's screen (design.html) and the editor say about the site's fonts (docs/design/
// design.md): each slot's choice in words, what the draft changes from what is live, the samples.
// Kept apart from the pages so that it is tested.

import { stylesheets } from '../source/js/fonts.mjs';
import { words } from './words.mjs';

export const SLOT_WORDS = { body: words('design.slot.body'), heading: words('design.slot.heading') };
export const KIND_WORDS = { system: words('design.kind.system'), google: words('design.kind.google') };

// The words of the samples, the same in the list and the preview; the list loads only their letters.
export const SAMPLE = {
  body: words('design.sample.body'),
  heading: words('design.sample.heading'),
};

// The theme's own font of a slot in words: the candidate it is, or the theme's. The headings' falls
// back to the body's while the theme has none.
export function themeFontWords(fonts, theme, slot) {
  const stack = theme.font[slot];
  if (stack === undefined) return slot === 'body' ? words('design.theme-font') : words('design.theme-font.same-as-body', { font: themeFontWords(fonts, theme, 'body') });
  const f = fonts.fonts.find((c) => c.stack === stack);
  return f ? fontWords(f) : words('design.theme-font');
}

// A candidate's name, and where it comes from.
const fontWords = (f) => words('design.font.label', { label: f.label, kind: words(f.kind === 'system' ? 'design.font.system-suffix' : 'design.font.google-suffix') });

// A design's choice for a slot in words. A font the list no longer has is said so; it is the theme's.
export function choiceWords(fonts, theme, design, slot) {
  const id = design?.fonts?.[slot];
  if (id === undefined) return words('design.choice.theme', { font: themeFontWords(fonts, theme, slot) });
  const f = fonts.fontOf(id);
  return f ? fontWords(f) : words('design.choice.gone', { id });
}

const same = (a, b) => (a?.fonts?.body ?? null) === (b?.fonts?.body ?? null) && (a?.fonts?.heading ?? null) === (b?.fonts?.heading ?? null);

/** Whether the draft would change anything if published (an empty design is the theme alone). */
export function draftDiffers(draft, live) {
  return !same(draft, live ?? { fonts: {} });
}

/**
 * Each slot as live now and as drafted, and whether it changes: what the screen lists above the two
 * previews.
 *
 * @returns {{slot: string, label: string, live: string, draft: string, changed: boolean}[]}
 */
export function compareSlots(fonts, theme, live, draft) {
  return fonts.slots.map((slot) => {
    const was = live?.fonts?.[slot] ?? null;
    const now = draft?.fonts?.[slot] ?? null;
    return { slot, label: SLOT_WORDS[slot] ?? slot, live: choiceWords(fonts, theme, live ?? { fonts: {} }, slot), draft: choiceWords(fonts, theme, draft, slot), changed: was !== now };
  });
}

/** The ids a design names that the list no longer has (a newer WGE took them out). */
export function goneIds(fonts, design) {
  return Object.values(design?.fonts ?? {}).filter((id) => fonts.fontOf(id) === null);
}

/** The draft with a slot set to a candidate, or back to the theme's (null). */
export function withChoice(design, slot, id) {
  const next = { ...(design?.fonts ?? {}) };
  if (id === null) delete next[slot];
  else next[slot] = id;
  return { fonts: next };
}

/** The one stylesheet the list's samples need: every Google candidate, the samples' letters only. */
export function sampleStylesheet(fonts) {
  const letters = [...new Set([...Object.values(SAMPLE).join('')])].filter((c) => c.trim() !== '').join('');
  return fonts.google(fonts.fonts.filter((f) => f.kind === 'google').map((f) => f.id), { text: letters });
}

const escapeAttr = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

/** The <link> elements of a theme's fonts for a preview's <head>, marked to be checked once loaded. */
export function fontLinks(theme) {
  return stylesheets(theme).map((href) => `<link rel="stylesheet" href="${escapeAttr(href)}" data-wge-font="">`).join('');
}

/**
 * Whether a preview's fonts came, asked once it has loaded: false when a stylesheet of the theme's
 * fonts did not load (a front's CSP, no network) or a font file it names did not. The text is then in
 * the device's fonts, the fallbacks of the stacks.
 */
export async function fontsLoaded(doc, wait = 5000) {
  const hrefs = [...doc.querySelectorAll('link[data-wge-font]')].map((l) => l.getAttribute('href'));
  if (hrefs.length === 0) return true;
  if ((await Promise.all(hrefs.map((href) => stylesheetLoads(href)))).includes(false)) return false;
  await Promise.race([doc.fonts.ready, new Promise((done) => setTimeout(done, wait))]);
  return ![...doc.fonts].some((f) => f.status === 'error');
}

// Whether a stylesheet loads, asked once for each address on this page: a preview's own <link> tells
// nothing (the preview runs no script, and Chromium gives a sheet that failed an empty one), so the
// page loads it too, for no medium, and hears its load or error.
const probes = new Map();
function stylesheetLoads(href) {
  if (!probes.has(href)) {
    probes.set(href, new Promise((done) => {
      const link = Object.assign(document.createElement('link'), { rel: 'stylesheet', media: 'not all', href });
      link.addEventListener('load', () => done(true));
      link.addEventListener('error', () => done(false));
      document.head.append(link);
    }));
  }
  return probes.get(href);
}

export const FONTS_FAILED = words('design.fonts-failed');

/**
 * Whether the editor may say FONTS_FAILED under its toolbar, from the answer of /api/ping. Not where
 * the API answers without an account, where the roles are not known (behind a front, and router.php):
 * a front's own policy (its CSP) decides there what the preview may load, nobody writing can change
 * it, and the line would stand on every page for every writer (design.md §7.3). The preview still
 * loads the fonts, so a front that allows them shows them. On a server with accounts of its own, and
 * for the editor alone (no answer of the API), as before.
 */
export function fontsLineWanted(ping) {
  return !(ping?.wge === 1 && ping.ok === true && ping.account == null);
}

/** The line after publishing or taking back. */
export function publishedWords(kind, written) {
  if (typeof written === 'number') {
    return words(kind === 'publish' ? 'design.published.publish-pages' : 'design.published.undo-pages', { count: written });
  }
  return words(kind === 'publish' ? 'design.published.publish' : 'design.published.undo');
}

/** The words of the editor's "フォント" field, with the fonts the theme gives each slot now. */
export function fontValueWords(fonts, theme) {
  return {
    body: words('design.value.body', { font: themeFontWords(fonts, theme, 'body') }),
    heading: words('design.value.heading', { font: themeFontWords(fonts, theme, 'heading') }),
  };
}
