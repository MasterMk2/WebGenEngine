// The changes an AI agent asks an admin to make (docs/design/mcp.md §5.2; packages/server/Proposals.php):
// what each would change, from the values as they are now, and what the press sends. Apart from the page,
// so the tests run it without a browser; proposals.mjs draws it on the home screen.
//
// What is shown and what is sent are made here from the same change: the press sends the screen's own way
// (POST /api/settings, …) the values as read with the change put in, and the hash they were read with, so
// that a change made meanwhile by another is refused, never written over.

import { CHOICES, FIELDS, readSiteSettings, siteRefusal, siteSettingsBody } from './settings-core.mjs';
import { keyWords, readTheme, themeBody, themeFields, themeGroups, themeRefusal, themeValue, withThemeValue } from './theme-core.mjs';
import { manageRefusal } from './editions-core.mjs';
import { words } from './words.mjs';

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const strings = (v) => isObject(v) && Object.values(v).every((x) => typeof x === 'string');

/** Each kind: where its values are read (null: nothing to read), and whether its change is of the form it has. */
const KINDS = {
  settings: { read: '/settings', fits: (w) => strings(w) && Object.keys(w).length > 0 },
  theme: { read: '/theme', fits: (w) => strings(w) && Object.keys(w).length > 0 },
  backup: { read: null, fits: isObject },
  'redirects-delete': { read: null, fits: (w) => isObject(w) && Array.isArray(w.from) && w.from.length > 0 && w.from.every((f) => typeof f === 'string') },
};

/** GET /api/agent-proposals read: those of a kind and form known here; [] for anything else (an older server, not an admin). */
export function readProposals(data) {
  if (data?.ok !== true || !Array.isArray(data.proposals)) return [];
  return data.proposals.filter((p) => Number.isInteger(p?.id) && Object.hasOwn(KINDS, p.kind) && KINDS[p.kind].fits(p.wanted)).map((p) => ({
    id: p.id,
    kind: p.kind,
    wanted: p.wanted,
    note: typeof p.note === 'string' ? p.note : '',
    key: typeof p.key === 'string' ? p.key : '',
    at: Number.isInteger(p.at) ? p.at : null,
  }));
}

/** The ways to read before $proposals can be drawn, each once. */
export const readsOf = (proposals) => [...new Set(proposals.map((p) => KINDS[p.kind].read).filter((r) => r !== null))];

/** A value as the kind's own screen says it, where it is one of its choices ($choices: [value, words]); else as it is, or $none. */
const shown = (value, choices, none = words('proposals.value.none')) => choices?.find(([v]) => v === value)?.[1] ?? (value === '' ? none : value);

/**
 * What $proposal does, from what was read (answers by way: { '/settings': …, '/theme': … }; $schema:
 * schema.json, for the theme's names): its title, the rows (label, now, after) or lines, the button's
 * words, and what the press sends ({ path, body }); send is null where there is nothing to press
 * (problem says why: the values are so already, or could not be read).
 */
export function lookOf(proposal, answers, schema = null) {
  const { kind, wanted } = proposal;
  if (kind === 'backup') {
    return { title: words('proposals.kind.backup'), rows: [], lines: [], button: words('proposals.press.backup'), send: { path: '/backups', body: {} }, problem: '' };
  }
  if (kind === 'redirects-delete') {
    return {
      title: words('proposals.kind.redirects-delete'),
      rows: [],
      lines: [...wanted.from],
      warn: words('proposals.redirects.warn'),
      button: words('proposals.press.redirects-delete', { count: wanted.from.length }),
      send: { path: '/redirects/delete', body: { from: [...wanted.from] } },
      problem: '',
    };
  }
  const title = words(kind === 'settings' ? 'proposals.kind.settings' : 'proposals.kind.theme');
  const button = words('proposals.press.change');
  const read = kind === 'settings' ? readSiteSettings(answers[KINDS.settings.read]) : readTheme(answers[KINDS.theme.read]);
  // (A file that could not be read is put right on its own screen, never written over from here.)
  if (read === null || read.problem !== null || (kind === 'theme' && schema === null)) return { title, rows: [], lines: [], button, send: null, problem: words('proposals.problem.unread') };
  const { rows, body } = kind === 'settings' ? settingsLook(wanted, read) : themeLook(wanted, read, schema);
  return rows.length === 0
    ? { title, rows, lines: [], button, send: null, problem: words('proposals.problem.unchanged') }
    : { title, rows, lines: [], button, send: { path: KINDS[kind].read, body }, problem: '' };
}

function settingsLook(wanted, read) {
  const label = new Map(FIELDS.map(([k, name]) => [k, name]));
  // (The time zone's default is chosen as "", as the settings' screen has it: readSiteSettings.)
  const keys = Object.keys(wanted).filter((k) => !read.fixed.includes(k) && wanted[k].trim() !== (read.settings[k] ?? ''));
  const after = { ...read.settings, ...Object.fromEntries(keys.map((k) => [k, wanted[k].trim()])) };
  return {
    rows: keys.map((k) => ({ label: label.get(k) ?? k, now: shown(read.settings[k] ?? '', CHOICES[k]), after: shown(after[k], CHOICES[k]) })),
    body: siteSettingsBody(after, read.fixed, read.hash),
  };
}

function themeLook(wanted, read, schema) {
  const fields = themeFields(themeGroups(schema));
  const base = read.theme ?? read.defaults;
  const pathOf = (key) => key.split('.');
  const keys = Object.keys(wanted).filter((k) => wanted[k] !== themeValue(base, pathOf(k)));
  const after = keys.reduce((t, k) => withThemeValue(t, { path: pathOf(k), optional: true }, wanted[k]), base);
  const say = (k, v) => shown(v, fields.find((f) => f.key === k)?.choices, words('proposals.value.default'));
  return {
    rows: keys.map((k) => ({ label: labelOf(k, fields), now: say(k, themeValue(base, pathOf(k))), after: say(k, wanted[k]), color: k.startsWith('color.') })),
    body: themeBody(after, read.hash),
  };
}

/** A theme value's name with its group's, as two groups have fields of one name ("小": the text's size, a space). */
function labelOf(key, fields) {
  const group = { fontSize: words('proposals.theme.font-size'), space: words('proposals.theme.space'), width: words('proposals.theme.width'), logo: words('proposals.theme.logo') }[key.split('.')[0]];
  const name = keyWords(fields, key);
  return group === undefined || name === key ? name : words('proposals.theme.in-group', { group, name });
}

/** Said once it is done. */
export function doneWords(proposal, res) {
  if (proposal.kind === 'backup') return words('proposals.done.backup');
  if (proposal.kind === 'redirects-delete') return words('proposals.done.redirects-delete');
  return Number.isInteger(res?.rewrote) && res.rewrote > 0 ? words('proposals.done.rewrote', { count: res.rewrote }) : words('proposals.done.changed');
}

/** The server's refusal, in the words of the kind's own screen. */
export function refusalWords(proposal, res, schema = null) {
  if (res?.reason === 'network' || res?.reason === 'blocked') return words('proposals.refused.no-answer');
  if (res?.reason === 'settings-changed' || res?.reason === 'theme-changed') return words('proposals.refused.changed');
  if (proposal.kind === 'settings') return siteRefusal(res)?.text ?? words('proposals.refused.failed');
  if (proposal.kind === 'theme') return themeRefusal(res, themeFields(themeGroups(schema)), manageRefusal).text;
  return manageRefusal(res, words('proposals.refused.failed'));
}
