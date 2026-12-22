// Someone's access keys for AI agents under their row on the users' screen (users.mjs), for admins
// (docs/design/mcp.md §3.2, §6.1): listed, and deleted one at a time. Made nowhere here: a key is its
// owner's to make. users.mjs gives its way of sending (a session that ran out offers to sign in again)
// and of asking who one is before a weighty change.

import { keyMeta, quotedName, sortKeys } from './access-keys-core.mjs';
import { said } from './session.mjs';
import { words } from './words.mjs';

/**
 * The question asked before what ends someone's sessions (disabling them, taking off the second step or
 * the passkeys): their access keys go with them (mcp.md §2), said when they have any.
 */
export const askWithKeys = (ask, count) => (count ? words('account.users.ask-with-keys', { ask, count }) : ask);

/**
 * $user's access keys, under their row: read each time they are opened, and deleted one at a time, having
 * confirmed who one is. The server tells nothing of a key itself, not even its first characters.
 * `changed`: called when how many there are was learnt anew (user.accessKeys).
 *
 * @param {{ name: string, accessKeys?: number }} user
 * @param {{ send: Function, weighty: Function, changed: Function }} page
 */
export function accessKeysOf(user, { send, weighty, changed }) {
  const path = `/users/${user.name}/access-keys`;
  const box = Object.assign(document.createElement('details'), { className: 'user-keys' });
  const summary = Object.assign(document.createElement('summary'), { textContent: words('account.users.access-keys-list') });
  summary.setAttribute('aria-label', words('account.users.access-keys-list-of', { name: user.name }));
  const list = document.createElement('ul');
  const line = Object.assign(document.createElement('p'), { className: 'posts-status' });
  line.setAttribute('role', 'status');
  let keys = [];
  // The keys being deleted: their buttons are not pressed again, also when the list is read meanwhile.
  const going = new Set();
  // How many times the list was asked for: only the last answer is shown.
  let asked = 0;
  // Whether the line speaks of reading the list. What it says of a key deleted stays when the list is read
  // after it, whether it can be or not.
  let ofReading = false;

  const say = (text, kind = '', reading = false) => {
    line.textContent = text;
    line.className = `posts-status ${kind}`;
    ofReading = reading;
  };
  const buttons = () => [...list.querySelectorAll('button')];
  const buttonOf = (id) => buttons().find((b) => b.dataset.key === id);

  /** The list as it is now; whoever was on a key's button stays on it. */
  function show(now) {
    const on = list.contains(document.activeElement) ? document.activeElement.dataset.key : undefined;
    keys = sortKeys(now);
    list.replaceChildren(...keys.map((key) => row(key, Date.now())));
    if (on !== undefined) buttonOf(on)?.focus();
    user.accessKeys = keys.length;
    changed();
  }

  async function load() {
    const mine = ++asked;
    const res = await send(path, undefined, load);
    // Asked for again since: this one may be of before a key was deleted.
    if (mine !== asked) return;
    if (!res.ok) {
      if (ofReading) say(said(res, words('account.users.access-keys-load-failed')), 'error', true);
      return;
    }
    show(res.keys);
    if (ofReading) say(keys.length === 0 ? words('account.users.access-keys-none') : '');
  }

  function row(key, now) {
    const li = document.createElement('li');
    const head = Object.assign(document.createElement('span'), { className: 'access-key-head' });
    head.append(
      Object.assign(document.createElement('span'), { className: 'post-title', textContent: key.label }),
      Object.assign(document.createElement('span'), { className: 'post-meta', textContent: keyMeta(key, now) }),
    );
    const named = { user: user.name, name: quotedName(key.label) };
    const remove = Object.assign(document.createElement('button'), { type: 'button', className: 'danger', textContent: words('access-keys.delete'), disabled: going.has(key.id) });
    remove.dataset.key = key.id;
    remove.setAttribute('aria-label', words('account.users.access-keys-delete-of', named));
    remove.addEventListener('click', async () => {
      if (!window.confirm(words('account.users.access-keys-ask', named))) return;
      going.add(key.id);
      remove.disabled = true;
      const res = await weighty(`${path}/${encodeURIComponent(key.id)}/delete`, {});
      going.delete(key.id);
      const at = buttons().findIndex((b) => b.dataset.key === key.id);
      // Whoever went on to something else meanwhile is left there.
      const here = [null, document.body, buttons()[at]].includes(document.activeElement);
      say(res.ok ? words('account.users.access-keys-deleted', named) : said(res, words('access-keys.delete-failed')), res.ok ? 'ok' : 'error');
      if (!res.ok && res.reason !== 'no-key') {
        const again = buttons()[at];
        if (again) again.disabled = false;
        if (here) again?.focus();
        return;
      }
      // Gone (or gone already: its owner deleted it, or its end came): off the list at once, then the list as
      // the server has it. The focus where the row was: the next key's button, else what opens the list.
      show(keys.filter((k) => k.id !== key.id));
      const left = buttons();
      if (here) (left[Math.min(Math.max(at, 0), left.length - 1)] ?? summary).focus();
      await load();
    });
    li.append(head, remove);
    return li;
  }

  // Read each time it is opened: a key may have been made or deleted since.
  box.addEventListener('toggle', () => {
    if (!box.open) return;
    say(words('account.users.access-keys-loading'), '', true);
    load();
  });
  box.append(summary, list, line);
  return box;
}
