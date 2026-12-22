// A classic theme's values handed from 「WordPress からインポート」 to the theme screen 「色・スタイル」
// (docs/design/classic-theme-import.md §2.7, §8.2 の 12): the values inferred from the migration
// plugin's zip are kept in this tab's sessionStorage with the time they were put there, and the theme
// screen shows them as its WordPress import shows a theme.json (what would change, the fonts, how
// readable), to put into its draft and save. Only the values go (no page, no word of the old site
// but the fonts' names); what each changes from is worked out again against the screen's draft, and
// each value is checked again there. Taken within an hour, and let go once put into the draft.

import { validateTheme } from '../source/js/render.mjs';
import { words } from './words.mjs';

export const HAND_KEY = 'wge-classic-theme';
export const HAND_MINUTES = 60;
// What is handed at most (the theme has some 40 values, the fonts two).
const MAX_VALUES = 200;
const MAX_TEXT = 500;
// The keys of the theme the conversion sets (classic-theme-core.mjs's inferTheme), and no other: what
// is in sessionStorage can be written by any page of this origin (the review of E3a, I1). Never the
// fonts' names or where they load from, which the screen leaves to 「フォント」.
const KEYS = /^(?:color\.[a-z]+(?:-[a-z]+)*|fontSize\.(?:sm|md|lg|h[1-3])|width\.(?:narrow|normal)|radius|breakpoint|decor\.(?:header|heading2|heading3)|font\.lineHeight)$/;

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const plain = (v) => JSON.parse(JSON.stringify(v));
const text = (v) => typeof v === 'string' && v.length <= MAX_TEXT;

/** What is put in sessionStorage: the theme's changes (key, value, why) and the fonts, with the time ($now, ms). */
export function handOver(theme, now) {
  return JSON.stringify({
    at: now,
    values: (theme?.changes ?? []).map((c) => ({ key: c.key, to: c.to, basis: c.basis ?? '' })),
    fonts: (theme?.fonts ?? []).map((f) => ({
      slot: f.slot, words: f.words ?? '', candidate: f.candidate ? { id: f.candidate.id, label: f.candidate.label, kind: f.candidate.kind } : null,
      basis: f.basis ?? null, problem: f.problem ?? null, same: f.same === true, sameAsBody: f.sameAsBody === true,
    })),
  });
}

/** What was handed, if it is one and fresh enough at $now (ms): { at, values, fonts }; else null. */
export function handedTheme(raw, now) {
  let v;
  try {
    v = JSON.parse(raw ?? '');
  } catch {
    return null;
  }
  if (!isObject(v) || typeof v.at !== 'number' || !Array.isArray(v.values) || !Array.isArray(v.fonts)) return null;
  const age = now - v.at;
  if (!(age >= -60_000 && age <= HAND_MINUTES * 60_000)) return null;
  if (v.values.length > MAX_VALUES || v.fonts.length > 10) return null;
  if (!v.values.every((x) => isObject(x) && typeof x.key === 'string' && KEYS.test(x.key) && text(x.to) && text(x.basis))) return null;
  const fontOk = (f) => isObject(f) && ['body', 'heading'].includes(f.slot) && text(f.words) && (f.candidate === null || (isObject(f.candidate) && text(f.candidate.label) && text(f.candidate.kind)))
    && (f.basis === null || text(f.basis)) && (f.problem === null || text(f.problem));
  if (!v.fonts.every(fontOk)) return null;
  return { at: v.at, values: v.values.map((x) => ({ key: x.key, to: x.to, basis: x.basis })), fonts: v.fonts };
}

function setIn(t, key, value) {
  const [g, n] = key.split('.');
  if (n === undefined) t[g] = value;
  else {
    if (!isObject(t[g])) t[g] = {};
    t[g][n] = value;
  }
  return t;
}

function valueOf(t, key) {
  const [g, n] = key.split('.');
  const v = n === undefined ? t?.[g] : isObject(t?.[g]) ? t[g][n] : undefined;
  return typeof v === 'string' ? v : '';
}

/**
 * The handed values put on the theme screen's draft, as wp-theme-core.mjs's convertWpTheme answers
 * (theme-import.mjs draws it): { theme, changes: [{ key, from, to, basis, approx, swatch }], same,
 * fonts, report, refusal }. Each value is checked alone in the default theme as the screen checks a
 * field; one that does not pass is left out and said (report). A heading's look "plain" is the same as
 * none set (rendering.md §4.1).
 */
export function applyHanded(draft, handed, { schema, defaults }) {
  const theme = plain(isObject(draft) ? draft : defaults);
  const changes = [];
  const same = [];
  const report = [];
  for (const v of handed.values) {
    try {
      validateTheme(schema, setIn(plain(defaults), v.key, v.to));
    } catch (e) {
      if (typeof e?.key !== 'string') throw e;
      report.push({ group: 'other', title: words('theme-ui.handed.value', { value: v.to, key: v.key }), why: words('theme-ui.handed.why'), next: words('theme-ui.handed.next') });
      continue;
    }
    const from = valueOf(theme, v.key);
    const unset = v.key.startsWith('decor.heading') && from === '' && v.to === 'plain';
    if (unset || from.toLowerCase() === v.to.toLowerCase()) {
      same.push(v.key);
      continue;
    }
    setIn(theme, v.key, v.to);
    changes.push({ key: v.key, from, to: v.to, basis: v.basis, approx: false, swatch: v.key.startsWith('color.') ? v.to : null });
  }
  let refusal = null;
  try {
    validateTheme(schema, theme);
  } catch (e) {
    if (typeof e?.key !== 'string') throw e;
    refusal = { key: e.key, message: e.message };
  }
  return { theme, changes, same, fonts: handed.fonts, report, refusal };
}
