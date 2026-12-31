// One's access keys for AI agents on the account page (docs/design/mcp.md §6): where agents connect,
// the keys one holds (deleted from their rows), and a new one made with its name, what it may do and
// how long it lasts, after confirming who one is (403 reauth). A new key is shown once, in a window
// with the settings to paste, and is gone from the page when the window closes or the page is left.
// account.mjs starts it, giving its way of sending (a session that ran out offers to sign in again)
// and of asking who one is before a weighty change.

import { bearerValue, canIssue, claudeCodeCommand, DEFAULT_MAX, defaultScope, hintText, keyMeta, keysAbsent, labelProblem, limitNote, quotedName, SCOPES, scopeChoices, shownAbout, sortKeys, stateLine } from './access-keys-core.mjs';
import { askBeforeLeaving } from './recovery-core.mjs';
import { said } from './session.mjs';
import { words } from './words.mjs';

const $ = (id) => document.getElementById(id);
/** The elements the window fills with the key, emptied when it closes. */
const SHOWN = ['access-key-shown-about', 'access-key-secret', 'access-key-shown-endpoint', 'access-key-command', 'access-key-bearer', 'access-key-copied'];

/** @param {{ send: Function, weighty: Function }} page */
export async function start({ send, weighty }) {
  let keys = [];
  let offered = [];
  let max = DEFAULT_MAX;
  let endpoint = '';
  let busy = false;
  // The key in the window, and whether it was copied from there (closing before asks first).
  let shown = false;
  let copied = false;

  const status = (text, kind = '') => {
    $('access-keys-status').textContent = text;
    $('access-keys-status').className = `posts-status ${kind}`;
  };
  const problem = (text) => {
    $('access-key-label-error').textContent = text;
    $('access-key-label').setAttribute('aria-invalid', text ? 'true' : 'false');
  };
  const chosenScope = () => document.querySelector('input[name="access-key-scope"]:checked')?.value ?? null;

  function showIssue() {
    $('access-key-issue').disabled = busy || !canIssue(keys.length, max);
    $('access-key-limit').textContent = limitNote(keys.length, max);
  }

  function show(res) {
    keys = Array.isArray(res.keys) ? res.keys : [];
    offered = scopeChoices(res.scopes);
    max = Number.isInteger(res.max) && res.max > 0 ? res.max : DEFAULT_MAX;
    endpoint = typeof res.endpoint === 'string' ? res.endpoint : '';
    $('access-key-endpoint').textContent = endpoint;
    $('access-key-endpoint-row').hidden = endpoint === '';
    $('access-keys-state').textContent = stateLine(keys.length, max);
    const now = Date.now();
    $('access-key-list').replaceChildren(...sortKeys(keys).map((k) => row(k, now)));
    $('access-key-list').hidden = keys.length === 0;
    // Only the scopes this person may choose (a writer has no "publish"); the one chosen kept if it still is.
    const keep = offered.includes(chosenScope()) ? chosenScope() : defaultScope(res.scopes);
    for (const scope of SCOPES) {
      const choice = $(`access-key-scope-${scope}`);
      const input = choice.querySelector('input');
      choice.hidden = !offered.includes(scope);
      input.disabled = choice.hidden;
      input.checked = scope === keep;
    }
    // Reading the admins' screens too: only where the server says this person may let a key do it.
    const manage = $('access-key-manage');
    $('access-key-manage-choice').hidden = res.mayManage !== true;
    manage.disabled = res.mayManage !== true;
    if (manage.disabled) manage.checked = false;
    $('access-key-form').hidden = offered.length === 0;
    showIssue();
  }

  async function load() {
    const res = await send('/account/access-keys', undefined, load);
    $('access-keys').hidden = keysAbsent(res);
    if (res.ok !== true) {
      if (keysAbsent(res)) return false;
      status(said(res, words('access-keys.load-failed')), 'error');
      return false;
    }
    show(res);
    return true;
  }

  function row(key, now) {
    const li = document.createElement('li');
    // The name and the key's start on one line, the rest under them; the button stays beside both.
    const head = document.createElement('span');
    head.className = 'access-key-head';
    const name = document.createElement('span');
    name.append(
      Object.assign(document.createElement('span'), { className: 'post-title', textContent: key.label }),
      Object.assign(document.createElement('code'), { className: 'access-key-hint', textContent: hintText(key.hint) }),
    );
    head.append(name, Object.assign(document.createElement('span'), { className: 'post-meta', textContent: keyMeta(key, now) }));
    const side = document.createElement('span');
    side.className = 'post-side';
    const remove = Object.assign(document.createElement('button'), { type: 'button', className: 'danger', textContent: words('access-keys.delete') });
    remove.setAttribute('aria-label', words('access-keys.delete-label', { name: quotedName(key.label) }));
    remove.addEventListener('click', async () => {
      if (!window.confirm(words('access-keys.delete-ask', { name: quotedName(key.label) }))) return;
      const at = [...$('access-key-list').querySelectorAll('button')].indexOf(remove);
      remove.disabled = true;
      const res = await weighty(`/account/access-keys/${encodeURIComponent(key.id)}/delete`, {});
      remove.disabled = false;
      status(res.ok ? words('access-keys.deleted', { name: quotedName(key.label) }) : said(res, words('access-keys.delete-failed')), res.ok ? 'ok' : 'error');
      // Gone (or someone else's, which the server does not tell apart: no-key): the list as it is now.
      if (res.ok || res.reason === 'no-key') {
        await load();
        // The focus where the row was: the next row's button, else the form.
        const left = [...$('access-key-list').querySelectorAll('button')];
        (left[Math.min(at, left.length - 1)] ?? $('access-key-label')).focus();
      }
    });
    side.append(remove);
    li.append(head, side);
    return li;
  }

  $('access-key-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    if (busy) return;
    const label = $('access-key-label').value.trim();
    const wrong = labelProblem(label);
    problem(wrong);
    if (wrong) {
      $('access-key-label').focus();
      return;
    }
    // Pressed once, whatever comes between (the window that confirms who one is): pressed twice, two keys.
    busy = true;
    showIssue();
    status(words('access-keys.issuing'));
    const scope = chosenScope();
    const manage = $('access-key-manage').checked;
    try {
      const res = await weighty('/account/access-keys', { label, scope, days: Number($('access-key-days').value), ...(manage ? { manage } : {}) });
      if (res.ok !== true || typeof res.secret !== 'string' || res.secret === '') {
        if (res.reason === 'invalid-label') {
          problem(said(res, words('access-keys.err.invalid')));
          status('');
          $('access-key-label').select();
        } else {
          status(said(res, words('access-keys.issue-failed')), 'error');
          // Twenty already (made from another screen): the list says so, and the button is not pressed.
          if (res.reason === 'too-many-keys') await load();
        }
        return;
      }
      // The next key starts from the defaults again ("up to editing drafts", 90 days, no admins' screens), never from this
      // one's choice: the reset leaves no scope chosen, and load() chooses the default.
      $('access-key-form').reset();
      status(words('access-keys.issued', { name: res.key?.label ?? label }), 'ok');
      await load();
      showSecret(res.secret, res.key ?? { label, scope, manage });
    } finally {
      busy = false;
      showIssue();
    }
  });

  // ------------------------------------------------------------ the key, shown once

  const dialog = $('access-key-shown');

  function showSecret(secret, key) {
    $('access-key-shown-about').textContent = Number.isFinite(key.expiresAt) ? shownAbout(key, Date.now()) : key.label;
    $('access-key-secret').textContent = secret;
    $('access-key-shown-endpoint').textContent = endpoint;
    $('access-key-command').textContent = claudeCodeCommand(endpoint, secret);
    $('access-key-bearer').textContent = bearerValue(secret);
    $('access-key-copied').textContent = '';
    shown = true;
    copied = false;
    dialog.showModal();
    dialog.querySelector('[data-copy="access-key-secret"]').focus();
  }

  // Closed without copying anything from it: asked first, as the key is never shown again.
  const mayClose = () => copied || window.confirm(words('access-keys.shown.close-ask'));
  $('access-key-shown-close').addEventListener('click', () => {
    if (mayClose()) dialog.close();
  });
  dialog.addEventListener('cancel', (e) => {
    if (!mayClose()) e.preventDefault();
  });
  dialog.addEventListener('close', () => {
    forget();
    $('access-key-label').focus();
  });

  /** The key off the page: nothing of it is kept here (nor in storage, the address or the console). */
  function forget() {
    shown = false;
    copied = false;
    for (const id of SHOWN) $(id).textContent = '';
  }

  // Left (another page, the browser's back): the key goes with it, so that the page kept to go back to
  // (the back-forward cache) does not show it again. Leaving before it was copied asks first.
  window.addEventListener('pagehide', () => {
    if (!shown) return;
    forget();
    dialog.close();
  });
  window.addEventListener('beforeunload', (event) => {
    if (!askBeforeLeaving({ shown: shown ? 1 : 0, kept: copied })) return;
    event.preventDefault();
    event.returnValue = '';
  });

  // The copy buttons, in the section and in the window: the text beside each. Where the browser does not
  // let the page write to the clipboard (an address without https), the text is selected for Ctrl+C.
  for (const button of document.querySelectorAll('[data-copy^="access-key"]')) {
    button.addEventListener('click', async () => {
      const code = $(button.dataset.copy);
      const inWindow = dialog.contains(button);
      // Said under the box copied from: the window's line, or the one under the URL in the section.
      const line = $(inWindow ? 'access-key-copied' : 'access-key-endpoint-copied');
      const say = (text, kind) => {
        line.textContent = text;
        line.className = `posts-status ${kind}`;
      };
      try {
        await navigator.clipboard.writeText(code.textContent);
        // The key itself, the command or the header's value: each holds the key (the address does not).
        if (inWindow && button.dataset.copy !== 'access-key-shown-endpoint') copied = true;
        say(words('access-keys.copied'), 'ok');
      } catch {
        getSelection()?.selectAllChildren(code);
        say(words('access-keys.copy-failed'), 'error');
      }
    });
  }

  await load();
}
