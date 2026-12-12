// Who else has a page open (docs/design/editor-ux.md §6.1): the words above the editor and the mark
// in the list of pages, from what the server answered. Pure functions, for presence.mjs and posts.mjs.

// A name as the server keeps them (Accounts::NAME): anything else is not shown.
const NAME = /^[a-z0-9][a-z0-9_-]{0,31}$/;
// Names shown at most; the rest are counted.
const MOST = 3;
// What saving does when both save (§3.3: the one who saves later chooses which to keep).
const SAVE_NOTE = '相手が先に保存した場合は、あなたが保存するときに、どちらの内容を残すか選べます。';
const ELSEWHERE = 'このページを別のタブ（または別の端末）でも開いています。';

/** The names in an answer, each once, in its order; what is not a name is left out. */
export function namesOf(res) {
  const names = Array.isArray(res?.others) ? res.others : Array.isArray(res) ? res : [];
  return [...new Set(names.filter((n) => typeof n === 'string' && NAME.test(n)))];
}

// "hanako さん、taro さん", and "ほか N 人" past three.
function nameList(names) {
  const shown = names.slice(0, MOST).map((n) => `${n} さん`).join('、');
  return names.length > MOST ? `${shown}ほか ${names.length - MOST} 人` : shown;
}

/**
 * The line above the editor: who else has this page open, then whether one has it open elsewhere
 * too. '' when there is nothing to say (no one, or an answer that is not the server's).
 */
export function presenceWords(res) {
  if (res === null || typeof res !== 'object' || res.ok !== true) return '';
  const names = Array.isArray(res.others) ? namesOf(res) : [];
  const parts = [];
  if (names.length > 0) parts.push(`${nameList(names)}がこのページを編集中です。${SAVE_NOTE}`);
  if (res.elsewhere === true) parts.push(ELSEWHERE);
  return parts.join('');
}

/**
 * What an answer does (status, and its JSON or null): "show" (the server's own answer: written from
 * it), "stop" (no such way here, signed out, not allowed: nothing more is sent, the line taken away),
 * "keep" (the server's error for a while, an answer not the API's, not reached: the line as it was,
 * so that a screen reader does not say it again).
 */
export function presenceStep(status, res) {
  if ([401, 403, 404, 405].includes(status)) return 'stop';
  if (status === 200 && res !== null && typeof res === 'object' && res.ok === true) return 'show';
  return 'keep';
}

/** The mark beside a page in the list: "編集中：hanako さん"; '' for none. */
export function presenceMark(names) {
  const list = namesOf(names);
  return list.length === 0 ? '' : `編集中：${nameList(list)}`;
}

/** A tab's own mark: 16 random bytes in base64url, made in memory (never kept: a copied tab is another). */
export function newTab() {
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  return btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}
