// Dedicated admin screen for managing users and viewing mail delivery & users' notification
// addresses (separated from account.html; docs/design/admin-ia-redesign.md). Each person's access keys
// for AI agents are listed under their row, and deleted from there one at a time (docs/design/mcp.md §3.2).

import { keyMeta, sortKeys } from './access-keys-core.mjs';
import { lastLine, personLine, viaLine } from './account-mail-core.mjs';
import { weighty } from './reauth.mjs';
import { call, enrollNeeded, firstCall, goToEnroll, goToLogin, loginNeeded, offerSignIn, ROLE_NAMES, said, showAccount, signedOut } from './session.mjs';
import { applyWords, words } from './words.mjs';

applyWords();

const WHO = { self: 'account.users.self', off: 'account.users.disabled', on: 'account.users.enabled' };
const $ = (id) => document.getElementById(id);

function status(id, text, kind = '') {
  $(id).textContent = text;
  $(id).className = `posts-status ${kind}`;
}

async function send(path, body, retry) {
  const res = await call(path, body);
  if (signedOut(res)) offerSignIn(retry);
  return res;
}

const ping = await firstCall();
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();

$('users-main').hidden = false;
if (ping.ok !== true || !ping.account) {
  $('users').hidden = true;
  $('open-add-user').hidden = true;
  status('users-status', ping.ok === true ? words('account.outside') : said(ping, words('account.unreachable')), 'error');
  await new Promise(() => {});
}

const me = ping.account;
showAccount(me);

if (!Array.isArray(me.can) || !me.can.includes('admin')) {
  $('users').hidden = true;
  $('open-add-user').hidden = true;
  status('users-status', words('account.users.admin-only'), 'error');
  await new Promise(() => {});
}

async function listUsers() {
  const res = await send('/users', undefined, listUsers);
  const list = $('user-list');
  if (!res.ok) {
    status('users-status', said(res, words('account.users.load-failed')), 'error');
    return;
  }
  list.replaceChildren(...res.users.map(userRow));
}

async function loadMailAdmin() {
  const res = await send('/notices/mail');
  if (!res.ok) return;
  $('mail-admin').hidden = false;
  $('mail-via').textContent = viaLine(res.mail);
  $('mail-last').textContent = lastLine(res.lastFailed, res.lastSent);
  $('mail-last').className = res.lastFailed && !(res.lastSent > res.lastFailed.at) ? 'notify-error' : '';
  $('mail-people').replaceChildren(...res.people.map((p) => {
    const li = document.createElement('li');
    const head = Object.assign(document.createElement('span'), { className: 'post-side' });
    head.append(
      Object.assign(document.createElement('span'), { className: 'post-title', textContent: p.name }),
      Object.assign(document.createElement('span'), { className: 'post-meta', textContent: words('account-mail.person.row', { role: ROLE_NAMES[p.role] ?? p.role, detail: personLine(p) }) }),
    );
    li.append(head);
    return li;
  }));
}

/** What a person's row says of them: whether they can sign in, the second step, how many passkeys and access keys. */
function factsOf(user) {
  const facts = [words(WHO[user.name === me.name ? 'self' : user.disabled ? 'off' : 'on'])];
  if (user.external) facts.push(user.display ? words('account.users.external-named', { display: user.display }) : words('account.users.external'));
  else {
    facts.push(user.secondFactor ? words('account.users.sf-on') : words('account.users.sf-off'));
    if (user.passkeys) facts.push(words('account.users.passkeys', { count: user.passkeys }));
  }
  if (user.accessKeys) facts.push(words('account.users.access-keys', { count: user.accessKeys }));
  return facts.join(words('account.users.separator'));
}

/**
 * Someone's access keys for AI agents, under their row (mcp.md §3.2): read when it is first opened, and
 * deleted one at a time, having confirmed who one is. The server tells nothing of a key itself, not
 * even its first characters. $changed: called when how many there are was learnt anew.
 */
function accessKeysOf(user, changed) {
  const box = Object.assign(document.createElement('details'), { className: 'user-keys' });
  const summary = Object.assign(document.createElement('summary'), { textContent: words('account.users.access-keys-list') });
  summary.setAttribute('aria-label', words('account.users.access-keys-list-of', { name: user.name }));
  const list = document.createElement('ul');
  const line = Object.assign(document.createElement('p'), { className: 'posts-status' });
  line.setAttribute('role', 'status');
  const say = (text, kind = '') => {
    line.textContent = text;
    line.className = `posts-status ${kind}`;
  };
  let read = false;

  async function load(retry = load) {
    const res = await send(`/users/${user.name}/access-keys`, undefined, retry);
    if (!res.ok) {
      say(said(res, words('access-keys.load-failed')), 'error');
      return false;
    }
    read = true;
    const now = Date.now();
    list.replaceChildren(...sortKeys(res.keys).map((key) => row(key, now)));
    user.accessKeys = res.keys.length;
    changed();
    return true;
  }

  function row(key, now) {
    const li = document.createElement('li');
    const head = Object.assign(document.createElement('span'), { className: 'access-key-head' });
    head.append(
      Object.assign(document.createElement('span'), { className: 'post-title', textContent: key.label }),
      Object.assign(document.createElement('span'), { className: 'post-meta', textContent: keyMeta(key, now) }),
    );
    const remove = Object.assign(document.createElement('button'), { type: 'button', className: 'danger', textContent: words('access-keys.delete') });
    remove.setAttribute('aria-label', words('account.users.access-keys-delete-of', { user: user.name, name: key.label }));
    remove.addEventListener('click', async () => {
      if (!window.confirm(words('account.users.access-keys-ask', { user: user.name, name: key.label }))) return;
      const at = [...list.querySelectorAll('button')].indexOf(remove);
      remove.disabled = true;
      const res = await weighty(`/users/${user.name}/access-keys/${encodeURIComponent(key.id)}/delete`, {});
      remove.disabled = false;
      say(res.ok ? words('account.users.access-keys-deleted', { user: user.name, name: key.label }) : said(res, words('access-keys.delete-failed')), res.ok ? 'ok' : 'error');
      // Gone already (its owner deleted it, or its end came): the list as it is now.
      if ((res.ok || res.reason === 'no-key') && await load()) {
        const left = [...list.querySelectorAll('button')];
        (left[Math.min(at, left.length - 1)] ?? summary).focus();
      } else remove.focus();
    });
    li.append(head, remove);
    return li;
  }

  async function open() {
    say(words('account.users.access-keys-loading'));
    if (await load(open)) say(user.accessKeys === 0 ? words('account.users.access-keys-none') : '');
  }
  // Read once; one that could not be read is asked for again the next time it is opened.
  box.addEventListener('toggle', () => {
    if (box.open && !read) open();
  });
  box.append(summary, list, line);
  return box;
}

function userRow(user) {
  const li = document.createElement('li');
  const self = user.name === me.name;
  const name = document.createElement('span');
  name.className = 'post-title';
  name.textContent = user.name;
  const state = document.createElement('span');
  state.className = 'post-meta';
  const showFacts = () => {
    state.textContent = factsOf(user);
  };
  showFacts();
  const head = document.createElement('span');
  head.className = 'post-side';
  head.append(name, state);

  const side = document.createElement('span');
  side.className = 'post-side';
  const role = document.createElement('select');
  role.setAttribute('aria-label', words('account.users.role-of', { name: user.name }));
  for (const [value, label] of Object.entries(ROLE_NAMES)) role.append(new Option(label, value, false, value === user.role));
  role.addEventListener('change', async () => {
    const res = await weighty(`/users/${user.name}/role`, { role: role.value });
    if (!res.ok) role.value = user.role;
    else user.role = role.value;
    status('users-status', res.ok ? words('account.users.role-set', { name: user.name, role: ROLE_NAMES[user.role] }) : said(res, words('account.users.role-failed')), res.ok ? 'ok' : 'error');
    if (res.ok) await loadMailAdmin();
  });
  if (user.external) {
    role.disabled = true;
    role.title = words('account.users.external-role');
  }
  side.append(role);
  if (!self && !user.external) {
    const password = Object.assign(document.createElement('input'), { type: 'password', autocomplete: 'new-password', placeholder: words('account.pw.new'), minLength: 12 });
    password.setAttribute('aria-label', words('account.users.password-of', { name: user.name }));
    const reset = Object.assign(document.createElement('button'), { type: 'button', textContent: words('account.users.reset') });
    reset.addEventListener('click', async () => {
      const res = await weighty(`/users/${user.name}/password`, { password: password.value });
      if (res.ok) password.value = '';
      const done = res.passkeysRemoved ? words('account.users.reset-done-passkeys', { name: user.name, count: res.passkeysRemoved }) : words('account.users.reset-done', { name: user.name });
      status('users-status', res.ok ? done : said(res, words('account.users.reset-failed')), res.ok ? 'ok' : 'error');
      // Their passkeys and access keys went with the old password: the rows as they are now.
      if (res.ok && (res.passkeysRemoved || user.accessKeys)) await listUsers();
    });
    side.append(password, reset);
    if (user.passkeys) {
      const keys = Object.assign(document.createElement('button'), { type: 'button', className: 'danger', textContent: words('account.users.passkeys-delete') });
      keys.addEventListener('click', async () => {
        if (!window.confirm(words('account.users.passkeys-ask', { name: user.name, count: user.passkeys }))) return;
        const res = await weighty(`/users/${user.name}/passkeys`, { remove: true });
        status('users-status', res.ok ? words('account.users.passkeys-deleted', { name: user.name, count: res.removed }) : said(res, words('account.delete-failed')), res.ok ? 'ok' : 'error');
        if (res.ok) await listUsers();
      });
      side.append(keys);
    }
    if (user.secondFactor) {
      const off = Object.assign(document.createElement('button'), { type: 'button', textContent: words('account.sf.off') });
      off.addEventListener('click', async () => {
        if (!window.confirm(words('account.users.sf-off-ask', { name: user.name }))) return;
        const res = await weighty(`/users/${user.name}/second-factor`, { reset: true });
        status('users-status', res.ok ? words('account.users.sf-off-done', { name: user.name }) : said(res, words('account.sf.remove-failed')), res.ok ? 'ok' : 'error');
        if (res.ok) await listUsers();
      });
      side.append(off);
    }
    const toggle = Object.assign(document.createElement('button'), { type: 'button', textContent: user.disabled ? words('account.users.enable') : words('account.users.disable'), className: user.disabled ? '' : 'danger' });
    toggle.addEventListener('click', async () => {
      if (!user.disabled && !window.confirm(user.passkeys ? words('account.users.disable-ask-passkeys', { name: user.name }) : words('account.users.disable-ask', { name: user.name }))) return;
      const res = await send(`/users/${user.name}/disabled`, { disabled: !user.disabled });
      status('users-status', res.ok ? (user.disabled ? words('account.users.enabled-done', { name: user.name }) : words('account.users.disabled-done', { name: user.name })) : said(res, words('account.users.change-failed')), res.ok ? 'ok' : 'error');
      if (res.ok) {
        await listUsers();
        await loadMailAdmin();
      }
    });
    side.append(toggle);
  }
  if (!self && user.external) {
    const toggle = Object.assign(document.createElement('button'), { type: 'button', textContent: user.disabled ? words('account.users.enable') : words('account.users.disable'), className: user.disabled ? '' : 'danger' });
    toggle.addEventListener('click', async () => {
      const who = user.display || user.name;
      if (!user.disabled && !window.confirm(words('account.users.disable-ask-external', { name: who }))) return;
      const res = await send(`/users/${user.name}/disabled`, { disabled: !user.disabled });
      status('users-status', res.ok ? (user.disabled ? words('account.users.enabled-done', { name: who }) : words('account.users.disabled-done', { name: who })) : said(res, words('account.users.change-failed')), res.ok ? 'ok' : 'error');
      if (res.ok) {
        await listUsers();
        await loadMailAdmin();
      }
    });
    side.append(toggle);
  }
  li.append(head, side);
  // One's own are on the account's screen, where they are made.
  if (!self && user.accessKeys) li.append(accessKeysOf(user, showFacts));
  return li;
}

const dialog = $('add-user-dialog');
$('open-add-user').addEventListener('click', () => {
  status('add-user-status', '');
  dialog.showModal();
  $('add-name').focus();
});
$('cancel-add-user').addEventListener('click', () => dialog.close());

$('add-user').addEventListener('submit', async (e) => {
  e.preventDefault();
  const res = await weighty('/users', { name: $('add-name').value, role: $('add-role').value, password: $('add-password').value });
  if (!res.ok) {
    status('add-user-status', said(res, words('account.users.add-failed')), 'error');
    return;
  }
  e.target.reset();
  dialog.close();
  status('users-status', words('account.users.added', { name: res.user.name, role: ROLE_NAMES[res.user.role] }), 'ok');
  await listUsers();
  await loadMailAdmin();
});

await Promise.all([listUsers(), loadMailAdmin()]);
