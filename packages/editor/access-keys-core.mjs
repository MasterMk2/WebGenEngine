// One's access keys for AI agents on the account page (docs/design/mcp.md §3.1, §6), without the
// page: what the server's answers say as the person reads them, the choices the form offers, and the
// settings shown once a key is made. access-keys.mjs puts them on the page.

import { timeLabel } from './inquiries-core.mjs';
import { words, wordsLang } from './words.mjs';

/** What a key may do, from the least (mcp.md §2): the server's `scopes` say which one may choose. */
export const SCOPES = ['read', 'edit', 'publish'];
/** How long a key lasts, in days (30, 90 by default, a year); none lasts for ever. */
export const DAYS = [30, 90, 365];
export const DEFAULT_DAYS = 90;
/** A key's name, in characters (the server says the same: 1 to 40, no control character). */
export const LABEL_MAX = 40;
/** How many keys one may hold, should the server's answer not say (mcp.md §2: 20). */
export const DEFAULT_MAX = 20;
/** A key that ends within this many days says how many are left. */
export const SOON_DAYS = 7;

const DAY_MS = 86_400_000;
/**
 * Not in a name (AccessKeys::labelOk): control characters (C0, C1), the invisible ones (format, Cf: zero-width
 * spaces and joiners, the soft hyphen, the marks that turn the writing's direction), the line and paragraph
 * separators.
 */
const REFUSED = /[\p{Cc}\p{Cf}\u2028\u2029]/u;
/** The spaces of any kind around a name, trimmed as the server trims them (AccessKeys::labelOf). */
const AROUND = /^[\p{Z}\s]+|[\p{Z}\s]+$/gu;
const SCOPE_NAMES = {
  read: 'access-keys.scope.read',
  edit: 'access-keys.scope.edit',
  publish: 'access-keys.scope.publish',
};

/** A scope as the person reads it; one this page does not know, as the server gave it. */
export function scopeName(scope) {
  return Object.hasOwn(SCOPE_NAMES, scope) ? words(SCOPE_NAMES[scope]) : String(scope ?? '');
}

/** All a key may do, as the person reads it: its scope and, of a key that reads the admins' screens too (mcp.md §2.2), that. */
export function mayName(key) {
  const scope = scopeName(key.scope);
  return key.manage === true ? words('access-keys.scope.with-manage', { scope }) : scope;
}

/**
 * Whether this server has no access keys (its ways answer 404: the server is not given them, or a
 * front does not pass the way): then the section stays hidden, rather than say it could not read them.
 */
export function keysAbsent(res) {
  return res?.reason === 'not-found' || (res?.reason === 'blocked' && res.status === 404);
}

/** The scopes the form offers: those the server lets this person choose, in their order from the least. */
export function scopeChoices(scopes) {
  const given = Array.isArray(scopes) ? scopes : [];
  return SCOPES.filter((s) => given.includes(s));
}

/**
 * The scope chosen at first: "up to editing drafts" (what an agent writes is read by someone before it
 * is published, mcp.md §2), else the least of those offered; null when none is.
 */
export function defaultScope(scopes) {
  const offered = scopeChoices(scopes);
  return offered.includes('edit') ? 'edit' : offered[0] ?? null;
}

/** A day, in the browser's own time: 2026年12月18日. */
export function dayLabel(ms) {
  const d = new Date(ms);
  return words('pages.date', { year: d.getFullYear(), month: d.getMonth() + 1, day: d.getDate() });
}

/** Whole days left until $expiresAt (a part of one counts as one); 0 once it has passed. */
export function daysLeft(expiresAt, now) {
  return Math.max(0, Math.ceil((expiresAt - now) / DAY_MS));
}

/** When a key ends: its day, with the days left when few are, or said to be past. */
export function expiresLabel(expiresAt, now) {
  const date = dayLabel(expiresAt);
  const left = daysLeft(expiresAt, now);
  if (left === 0) return words('access-keys.expired', { date });
  return left <= SOON_DAYS ? words('access-keys.expires-soon', { date, count: left }) : date;
}

/** A key's line under its name: what it may do, when it was made, when it ends, when it was last used. */
export function keyMeta(key, now) {
  const values = { scope: mayName(key), created: dayLabel(key.createdAt), expires: expiresLabel(key.expiresAt, now) };
  if (key.lastUsedAt === null || key.lastUsedAt === undefined) return words('access-keys.meta-unused', values);
  return words('access-keys.meta-used', { ...values, used: timeLabel(key.lastUsedAt) });
}

/** The start of a key, to tell it from the others (the server keeps the four characters after wge_). */
export function hintText(hint) {
  return `wge_${typeof hint === 'string' ? hint : ''}…`;
}

/** The keys as listed: the newest first, then by name. */
export function sortKeys(keys) {
  return [...(Array.isArray(keys) ? keys : [])].sort((a, b) => (b.createdAt ?? 0) - (a.createdAt ?? 0) || String(a.label ?? '').localeCompare(String(b.label ?? '')));
}

/** The line above the list: none yet, or how many of how many. */
export function stateLine(count, max) {
  return count === 0 ? words('access-keys.none') : words('access-keys.count', { count, max });
}

/** Whether another key may be made. */
export const canIssue = (count, max) => count < max;

/** Why the button is not pressed (the limit reached), or ''. */
export function limitNote(count, max) {
  return canIssue(count, max) ? '' : words('access-keys.limit', { max });
}

/** The marks a name is said in, in each language's words, and what they are within one: 「…『…』…」, “…‘…’…”. */
const WITHIN = {
  ja: { '「': '『', '」': '』', '｢': '『', '｣': '』' },
  en: { '“': '‘', '”': '’', '„': '‚', '‟': '‛', '"': '\'', '\uff02': '\uff07' },
};

/**
 * A key's name as put between the quotation marks of a question or an answer: whoever made the key named
 * it, and a name that closes the marks and goes on (PC」（管理者のキー。消さないでください）「) would else be
 * read as the screen's own words. The lists show it as written.
 */
export function quotedName(name, language = wordsLang()) {
  return [...String(name ?? '')].map((c) => WITHIN[language]?.[c] ?? c).join('');
}

/**
 * What is wrong with a name before it is sent, or '': the server's rule (AccessKeys::labelOk: the spaces
 * of any kind around it trimmed, then not empty, 40 characters at most, no control, invisible, line or
 * paragraph separator character), which says it again. A name of spaces or invisible characters alone
 * would show as nothing in the list.
 */
export function labelProblem(label) {
  const text = String(label ?? '').replace(AROUND, '');
  if (text === '') return words('access-keys.err.empty');
  if ([...text].length > LABEL_MAX) return words('access-keys.err.long', { max: LABEL_MAX });
  if (REFUSED.test(text)) return words('access-keys.err.control');
  return '';
}

/** The value of the Authorization header: the scheme, then the key. */
export const bearerValue = (secret) => `Bearer ${secret}`;

/**
 * Claude Code's command that adds this site (mcp.md §6), as the person pastes it into a terminal: the
 * address bare when a shell reads it as one word, else in double quotes. The key is wge_ and base64url.
 */
export function claudeCodeCommand(endpoint, secret) {
  const url = /^[A-Za-z0-9:/._~%@+-]+$/.test(endpoint) ? endpoint : `"${endpoint}"`;
  return `claude mcp add --transport http wge ${url} --header "Authorization: ${bearerValue(secret)}"`;
}

/** The one line of the window that shows a new key: its name, what it may do, until when. */
export function shownAbout(key, now) {
  return words('access-keys.shown.about', { name: quotedName(key.label), scope: mayName(key), expires: expiresLabel(key.expiresAt, now) });
}
