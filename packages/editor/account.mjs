// One's own account (docs/design/standalone.md §5, §10): the second step of signing in (set up with
// an authenticator app, recovery codes), one's password, the sessions one holds, and for admins the
// users: add someone, change a role, set a new password, disable or enable, take off someone's
// second step. The server decides; this page shows its answers, its words included.

import { attestationBody, browserProblem, creationOptions, markSeen, passkeysHere } from './passkey.mjs';
import { qrCode } from './qr.mjs';
import { askBeforeLeaving } from './recovery-core.mjs';
import { afterEnroll, cronOrHome } from './setup-core.mjs';
import { call, deviceName, enrollNeeded, firstCall, goToLogin, loginNeeded, offerSignIn, ROLE_NAMES, said, showAccount, signedOut } from './session.mjs';
import { applyWords, endSentence, keepLang, langFor, words, wordsLang, wordsLocale } from './words.mjs';
import { keepLook, readLook } from './look.mjs';

applyWords();
// A user's row: who they are to the list, one word for each (admin-english.md §2.5). Here, above the
// awaits below, which draw the rows before the rest of this module is read.
const WHO = { self: 'account.users.self', off: 'account.users.disabled', on: 'account.users.enabled' };
const $ = (id) => document.getElementById(id);
const time = (ms) => new Date(ms).toLocaleString(wordsLocale(), { dateStyle: 'medium', timeStyle: 'short' });
const day = (ms) => new Date(ms).toLocaleDateString(wordsLocale(), { dateStyle: 'medium' });

function status(id, text, kind = '') {
  $(id).textContent = text;
  $(id).className = `posts-status ${kind}`;
}

// A refusal because the session is over offers to sign in again, then runs `retry`.
async function send(path, body, retry) {
  const res = await call(path, body);
  if (signedOut(res)) offerSignIn(retry);
  return res;
}

const ping = await firstCall();
if (loginNeeded(ping)) await goToLogin();
// Signed in with the password, where the second step is required and not set up yet (§10.3).
let enrolling = enrollNeeded(ping);
if (!enrolling && (ping.ok !== true || !ping.account)) {
  // Behind a front or with router.php there are no accounts here.
  document.querySelector('main').hidden = false;
  for (const id of ['password-form', 'second-factor', 'passkeys', 'sessions', 'language', 'add-user']) $(id).hidden = true;
  status('users-status', ping.ok === true ? words('account.outside') : said(ping, words('account.unreachable')), 'error');
  $('users').hidden = false;
  await new Promise(() => {});
}
const me = ping.account;
showAccount(me);
$('account').hidden = false;
$('own-name').value = me.name;
$('enroll-name').value = me.name;
$('passkey-user').value = me.name;
$('enroll-note').hidden = !enrolling;
$('list-link').hidden = enrolling;
// Another provider's account has no password, second step or passkeys here (external-login.md §6, §8).
if (me.external === true) {
  for (const id of ['password-form', 'second-factor', 'passkeys']) $(id).hidden = true;
  $('external-note').hidden = false;
  $('external-who').textContent = me.display ? words('account.external.display', { display: me.display, name: me.name }) : me.name;
  // Its password is the provider's, and who one is is confirmed there (§7).
  $('sessions-hint').textContent = words('account.external.sessions-hint');
  $('mail-address-hint').textContent = words('account.external.mail-hint');
}
if (location.hash === '#second-factor') $('second-factor').scrollIntoView();
// One's passkeys as last listed: the password's and the second step's forms say what becomes of them.
let myPasskeys = [];

// ------------------------------------------------------------ the second step (§10)

let state = null;

async function load() {
  const res = await send('/account', undefined, load);
  if (!res.ok) {
    status('second-factor-status', said(res, words('account.load-failed')), 'error');
    return;
  }
  if (me.external === true) {
    showSessions(res.sessions);
    return;
  }
  state = res.secondFactor;
  const s = state;
  const since = { since: day(s.since), count: s.codesLeft };
  $('second-factor-state').textContent = s.on
    ? (s.codesLeft <= 3 ? words('account.sf.on-few', since) : words('account.sf.on', since))
    : s.required ? words('account.sf.off-required') : words('account.sf.off-advised');
  // Wrong codes before the last right one: someone may know the password.
  if (s.on && s.missed > 0) status('second-factor-status', words('account.sf.missed', { count: s.missed }), 'error');
  $('second-factor-begin').textContent = s.on ? words('account.sf.again') : words('account.sf.begin');
  // The language chosen (auto, ja or en).
  $('lang-choice').value = ['auto', 'ja', 'en'].includes(res.lang) ? res.lang : 'auto';
  $('codes-open').hidden = !s.on;
  $('remove-open').hidden = !s.on || s.required;
  // Moving it to another phone asks for a code of the one in use too.
  for (const el of document.querySelectorAll('.when-on')) el.hidden = !s.on;
  $('enroll-current').required = s.on;
  $('own-code').required = s.on;
  showSessions(res.sessions);
  // Passkeys follow the second step (added on top of it, gone with it).
  await loadPasskeys();
}

// The QR code for the app, drawn as SVG: dark modules on white whatever the page's colours (readers need it).
function drawQr(box, text) {
  const q = qrCode(text);
  const quiet = 4;
  const n = q.size + quiet * 2;
  const ns = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(ns, 'svg');
  svg.setAttribute('viewBox', `0 0 ${n} ${n}`);
  svg.setAttribute('width', String(n * 4));
  svg.setAttribute('height', String(n * 4));
  svg.setAttribute('shape-rendering', 'crispEdges');
  svg.setAttribute('aria-hidden', 'true');
  const ground = document.createElementNS(ns, 'rect');
  ground.setAttribute('width', String(n));
  ground.setAttribute('height', String(n));
  ground.setAttribute('fill', '#fff');
  let d = '';
  for (let y = 0; y < q.size; y++) for (let x = 0; x < q.size; x++) if (q.modules[y][x]) d += `M${x + quiet} ${y + quiet}h1v1h-1z`;
  const dark = document.createElementNS(ns, 'path');
  dark.setAttribute('d', d);
  dark.setAttribute('fill', '#000');
  svg.append(ground, dark);
  box.replaceChildren(svg);
}

function closeForms() {
  for (const id of ['enroll-form', 'codes-form', 'remove-form']) {
    $(id).hidden = true;
    $(id).reset();
  }
  $('enroll-qr').replaceChildren();
  $('enroll-key').textContent = '';
  $('second-factor-actions').hidden = false;
}

$('second-factor-begin').addEventListener('click', async () => {
  closeForms();
  const res = await send('/account/second-factor/begin', {});
  if (!res.ok) {
    status('second-factor-status', said(res, words('account.sf.begin-failed')), 'error');
    return;
  }
  status('second-factor-status', '');
  drawQr($('enroll-qr'), res.uri);
  $('enroll-key').textContent = res.secret.match(/.{1,4}/g).join(' ');
  $('enroll-open').href = res.uri;
  $('second-factor-actions').hidden = true;
  $('enroll-form').hidden = false;
  $('enroll-form').scrollIntoView({ block: 'start' });
});

$('enroll-cancel').addEventListener('click', () => {
  closeForms();
  status('second-factor-status', state?.on ? words('account.enroll.cancelled-on') : words('account.enroll.cancelled'));
});

$('enroll-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  // Moved to another phone: the passkeys go too unless kept (passkey.md §2.8).
  const keep = !$('enroll-passkeys-row').hidden && $('enroll-keep-passkeys').checked;
  const res = await send('/account/second-factor/confirm', { password: $('enroll-password').value, code: $('enroll-code').value, ...(state?.on ? { current: $('enroll-current').value } : {}), ...(keep ? { keepPasskeys: true } : {}) });
  if (!res.ok) {
    // The new app's code: the server's words for a wrong code speak of backup codes too, which are made only after this.
    status('second-factor-status', res.reason === 'code-failed' ? words('account.enroll.code-failed') : said(res, words('account.enroll.failed')), 'error');
    if (res.reason === 'wrong-password') $('enroll-password').select();
    else if (res.reason === 'current-code-failed' || res.reason === 'code-locked') $('enroll-current').select();
    else $('enroll-code').select();
    return;
  }
  closeForms();
  // Set up: the line asking for it at the top goes.
  $('enroll-note').hidden = true;
  status('second-factor-status', res.passkeysRemoved ? words('account.enroll.done-passkeys', { count: res.passkeysRemoved }) : words('account.enroll.done'), 'ok');
  showCodes(res.codes);
  await load();
});

// Recovery codes, shown once: copied, saved as a file, printed or written down, then closed. Until one
// of those is done (kept), leaving the page asks first: they are never shown again (askBeforeLeaving).
let shown = [];
let kept = false;
function showCodes(codes) {
  shown = codes;
  kept = false;
  $('recovery-codes').replaceChildren(...codes.map((c) => Object.assign(document.createElement('li'), { textContent: c })));
  $('recovery-kept').checked = false;
  $('recovery-done').disabled = true;
  $('second-factor-actions').hidden = true;
  $('recovery').hidden = false;
  $('recovery').scrollIntoView({ block: 'start' });
  $('recovery-copy').focus();
}

const codesText = () => [
  words('account.codes.file-title', { host: location.host, name: me.name, day: day(Date.now()) }),
  words('account.codes.file-how'),
  '',
  ...shown,
  '',
].join('\n');

$('recovery-copy').addEventListener('click', async () => {
  try {
    await navigator.clipboard.writeText(codesText());
    kept = true;
    status('second-factor-status', words('account.codes.copied'), 'ok');
  } catch {
    status('second-factor-status', words('account.codes.copy-failed'), 'error');
  }
});

$('recovery-save').addEventListener('click', () => {
  const url = URL.createObjectURL(new Blob([codesText()], { type: 'text/plain;charset=utf-8' }));
  const a = Object.assign(document.createElement('a'), { href: url, download: `webgenengine-recovery-codes-${me.name}.txt` });
  document.body.append(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
  kept = true;
});

// Printed (standalone.md §10.4): a sheet of their own, filled only while printing and emptied after.
// Nothing goes to an address (the page's address and title, which a browser may print at the page's
// top and bottom, are this page's own, without the codes) nor to the history; the codes are never
// in a page another request could fetch (they came in the answer of a POST, never kept).
const sheet = $('recovery-sheet');
function emptySheet() {
  sheet.replaceChildren();
  document.body.classList.remove('printing-codes');
}
function fillSheet() {
  const title = document.createElement('h1');
  title.textContent = words('account.codes.sheet-title');
  const about = document.createElement('p');
  about.textContent = words('account.codes.sheet-about', { host: location.host, name: me.name, day: day(Date.now()) });
  const how = document.createElement('p');
  how.textContent = words('account.codes.sheet-how');
  const list = document.createElement('ol');
  list.append(...shown.map((c) => Object.assign(document.createElement('li'), { textContent: c })));
  sheet.replaceChildren(title, about, how, list);
  document.body.classList.add('printing-codes');
}
$('recovery-print').addEventListener('click', () => {
  fillSheet();
  kept = true;
  window.print();
});
// The browser's own print (Ctrl+P, its menu) while the codes are shown prints the same sheet.
window.addEventListener('beforeprint', () => {
  if (shown.length > 0 && sheet.childElementCount === 0) {
    fillSheet();
    kept = true;
  }
});

// Leaving while the codes are shown and not kept: the browser asks first (the review of #230, low-1).
window.addEventListener('beforeunload', (event) => {
  if (!askBeforeLeaving({ shown: shown.length, kept })) return;
  event.preventDefault();
  event.returnValue = '';
});
// Emptied when the print dialog closes (afterprint; some browsers return from print() before the page
// is printed, so not right after it), else with 閉じる or when the page is left.
window.addEventListener('afterprint', emptySheet);

// Left (another page, the browser's back): the codes go with it, so that the page kept to go back to
// (the back-forward cache) does not show them again. "Shown once" holds there too.
window.addEventListener('pagehide', () => {
  emptySheet();
  if (shown.length === 0) return;
  shown = [];
  $('recovery-codes').replaceChildren();
  $('recovery').hidden = true;
  $('second-factor-actions').hidden = false;
});

$('recovery-kept').addEventListener('change', () => {
  $('recovery-done').disabled = !$('recovery-kept').checked;
  // Ticked as kept (written down): leaving no longer asks.
  if ($('recovery-kept').checked) kept = true;
});

$('recovery-done').addEventListener('click', async () => {
  shown = [];
  emptySheet();
  $('recovery-codes').replaceChildren();
  $('recovery').hidden = true;
  $('second-factor-actions').hidden = false;
  if (enrolling) {
    // Set up now: the home opens (editor-ux.md §4.1.1); for the first admin, setting up goes on
    // first, here, until cron's first run (requirements R7, operations.md §1.3).
    enrolling = false;
    const cron = me.can?.includes('admin') ? await call('/cron') : null;
    if (afterEnroll(me, cron) === 'cron') {
      // The panel not drawn (its module not loaded): the home, as when cron's state is not read.
      await cronOrHome(setupCron, () => {
        $('setup-cron')?.remove();
        location.replace('home.html');
      });
      return;
    }
    location.replace('home.html');
  }
});

// Cron's first run awaited, as on the setup page (setup.mjs): its command, and a check every 20
// seconds until the run is recorded. The editor opens from its link, whenever the admin goes on.
async function setupCron() {
  const el = (tag, props) => Object.assign(document.createElement(tag), props);
  const box = el('section', { className: 'new-post account-section ops-setup', id: 'setup-cron' });
  box.setAttribute('aria-labelledby', 'setup-cron-title');
  box.append(
    el('h2', { id: 'setup-cron-title', textContent: words('account.setup-cron.title') }),
    el('p', { className: 'posts-hint', textContent: words('account.setup-cron.hint') }),
  );
  $('enroll-note').after(box);
  $('list-link').hidden = false;
  box.scrollIntoView({ block: 'start' });
  const { cronPanel } = await import('./operations-ui.mjs');
  await cronPanel(box, { untilRun: true });
  box.append(el('a', { className: 'link', href: 'home.html', textContent: words('account.setup-cron.next') }));
}

$('codes-open').addEventListener('click', () => {
  closeForms();
  $('codes-form').hidden = false;
  $('codes-password').focus();
});
$('remove-open').addEventListener('click', () => {
  closeForms();
  $('remove-form').hidden = false;
  $('remove-password').focus();
});
for (const button of document.querySelectorAll('[data-cancel]')) button.addEventListener('click', closeForms);

$('codes-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const res = await send('/account/second-factor/recovery-codes', { password: $('codes-password').value, current: $('codes-current').value });
  if (!res.ok) {
    status('second-factor-status', said(res, words('account.codes.renew-failed')), 'error');
    $(res.reason === 'wrong-password' ? 'codes-password' : 'codes-current').select();
    return;
  }
  closeForms();
  status('second-factor-status', words('account.codes.renewed'), 'ok');
  showCodes(res.codes);
  await load();
});

$('remove-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const res = await send('/account/second-factor/remove', { password: $('remove-password').value, current: $('remove-current').value });
  if (!res.ok) {
    status('second-factor-status', said(res, words('account.sf.remove-failed')), 'error');
    $(res.reason === 'wrong-password' ? 'remove-password' : 'remove-current').select();
    return;
  }
  closeForms();
  status('second-factor-status', words('account.sf.removed'), 'ok');
  await load();
});

// ------------------------------------------------------------ passkeys (docs/design/passkey.md §5)

// An admin's list of users shows how many passkeys each has, oneself too: drawn again when one's own change.
async function refreshUsers() {
  if (me.can.includes('admin') && !enrolling) await listUsers();
}

async function loadPasskeys() {
  const res = await send('/account/passkeys', undefined, loadPasskeys);
  if (!res.ok) {
    status('passkeys-status', said(res, words('account.pk.load-failed')), 'error');
    return;
  }
  const list = res.passkeys;
  myPasskeys = list;
  $('passkey-list').replaceChildren(...list.map(passkeyRow));
  $('passkey-list').hidden = list.length === 0;
  $('passkeys-recent').hidden = !list.some((p) => p.recent);
  // What the new password and another phone do to them (passkey.md §2.8): listed by name; both take
  // them unless kept, and only those listed here are offered to be kept.
  const names = list.map((p) => words('account.pk.quoted', { name: p.name })).join(words('account.pk.names-separator'));
  $('own-passkeys-row').hidden = list.length === 0;
  $('own-passkeys-text').textContent = words('account.pk.keep-password', { count: list.length, names });
  $('enroll-passkeys-row').hidden = list.length === 0;
  $('enroll-passkeys-text').textContent = words('account.pk.keep-enroll', { count: list.length, names });
  let note = '';
  let canAdd = false;
  if (!res.available) note = res.message ?? words('account.pk.unavailable');
  else if (!passkeysHere()) note = words('account.pk.browser');
  else if (!res.secondFactor) note = words('account.pk.needs-second-factor');
  else if (list.length >= res.limit) note = words('account.pk.limit', { limit: res.limit });
  else {
    canAdd = true;
    note = list.length === 0 ? words('account.pk.none') : words('account.pk.count', { count: list.length, limit: res.limit });
  }
  $('passkeys-state').textContent = note;
  $('passkey-form').hidden = !canAdd;
  // The device's name as a start: 「Windows の Chrome」.
  if (canAdd && $('passkey-name').value === '') $('passkey-name').value = deviceName(navigator.userAgent) || words('account.pk.this-device');
}

function passkeyRow(p) {
  const li = document.createElement('li');
  const head = document.createElement('span');
  head.className = 'post-side';
  head.append(Object.assign(document.createElement('span'), { className: 'post-title', textContent: p.name }));
  // Added within 7 days: someone else may have added it (passkey.md §2.8).
  if (p.recent) head.append(Object.assign(document.createElement('span'), { className: 'passkey-recent', textContent: words('account.pk.recent-mark') }));
  // When it was added and last used, and whether this address can use it: one sentence for each case (§2.5).
  const when = { added: time(p.createdAt), used: p.usedAt === null ? '' : time(p.usedAt) };
  const meta = p.usedAt === null ? (p.here ? words('account.pk.meta-unused', when) : words('account.pk.meta-unused-elsewhere', when)) : (p.here ? words('account.pk.meta-used', when) : words('account.pk.meta-used-elsewhere', when));
  head.append(Object.assign(document.createElement('span'), { className: 'post-meta', textContent: meta }));
  const side = document.createElement('span');
  side.className = 'post-side';
  const remove = Object.assign(document.createElement('button'), { type: 'button', className: 'danger', textContent: words('account.pk.delete') });
  remove.setAttribute('aria-label', words('account.pk.delete-label', { name: p.name }));
  remove.addEventListener('click', async () => {
    if (!window.confirm(words('account.pk.delete-ask', { name: p.name }))) return;
    const res = await weighty(`/account/passkeys/${p.id}/delete`, {});
    status('passkeys-status', res.ok ? words('account.pk.deleted', { name: p.name }) : said(res, words('account.delete-failed')), res.ok ? 'ok' : 'error');
    // The other sessions ended: the list of sessions changes too (and an admin's own row in the users).
    if (res.ok) {
      await load();
      await refreshUsers();
    }
  });
  side.append(remove);
  li.append(head, side);
  return li;
}

// The password and a code, given with each passkey added (not the ten minutes of confirming who one is,
// passkey.md §2.8); then the device makes the passkey; then the server checks and keeps it.
$('passkey-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const name = $('passkey-name').value.trim();
  $('passkey-add').disabled = true;
  try {
    status('passkeys-status', words('common.checking'));
    const begun = await send('/account/passkeys/begin', { name, password: $('passkey-password').value, current: $('passkey-current').value });
    // A code is used once: another is typed for the next try, whatever happens.
    $('passkey-current').value = '';
    if (!begun.ok) {
      status('passkeys-status', said(begun, words('account.pk.add-failed')), 'error');
      if (begun.reason === 'passkey-name') $('passkey-name').select();
      else if (begun.reason === 'wrong-password') $('passkey-password').select();
      else $('passkey-current').focus();
      return;
    }
    $('passkey-password').value = '';
    status('passkeys-status', words('account.pk.follow-browser'));
    let credential;
    try {
      credential = await navigator.credentials.create({ publicKey: creationOptions(begun.publicKey) });
    } catch (error) {
      status('passkeys-status', browserProblem(error, 'add'), 'error');
      return;
    }
    const res = await send('/account/passkeys', attestationBody(credential, name));
    if (!res.ok) {
      status('passkeys-status', said(res, words('account.pk.add-failed')), 'error');
      return;
    }
    $('passkey-name').value = '';
    // Added from this browser: not told of again here at signing in.
    markSeen([res.passkey]);
    status('passkeys-status', words('account.pk.added', { name: res.passkey?.name ?? name }), 'ok');
    await loadPasskeys();
    await refreshUsers();
  } finally {
    $('passkey-add').disabled = false;
  }
});

// ------------------------------------------------------------ one's sessions (§10.5)

function showSessions(list) {
  $('session-list').replaceChildren(...list.map(sessionRow));
  $('sessions-end-others').hidden = !list.some((s) => !s.current);
}

function sessionRow(s) {
  const li = document.createElement('li');
  const head = document.createElement('span');
  head.className = 'post-side';
  const name = Object.assign(document.createElement('span'), { className: 'post-title', textContent: deviceName(s.agent) || words('account.sessions.unknown') });
  const meta = Object.assign(document.createElement('span'), { className: 'post-meta', textContent: words('account.sessions.meta', { signed: time(s.createdAt), seen: time(s.seenAt) }) });
  head.append(name, meta);
  const side = document.createElement('span');
  side.className = 'post-side';
  if (s.current) {
    side.append(Object.assign(document.createElement('span'), { className: 'post-meta', textContent: words('account.sessions.this') }));
  } else {
    const end = Object.assign(document.createElement('button'), { type: 'button', className: 'danger', textContent: words('account.sessions.end') });
    end.setAttribute('aria-label', words('account.sessions.end-label', { device: name.textContent, signed: time(s.createdAt) }));
    end.addEventListener('click', async () => {
      const res = await send(`/account/sessions/${s.id}/end`, {});
      status('sessions-status', res.ok ? words('account.sessions.ended', { device: name.textContent }) : said(res, words('account.sessions.end-failed')), res.ok ? 'ok' : 'error');
      await load();
    });
    side.append(end);
  }
  li.append(head, side);
  return li;
}

$('sessions-end-others').addEventListener('click', async () => {
  if (!window.confirm(words('account.sessions.end-others-ask'))) return;
  const res = await send('/account/sessions/end-others', { all: true });
  status('sessions-status', res.ok ? words('account.sessions.others-ended', { count: res.ended }) : said(res, words('account.sessions.end-failed')), res.ok ? 'ok' : 'error');
  await load();
});

// ------------------------------------------------------------ the language (admin-english.md §4.1)

// Kept on the server for the person (their other devices, the mail sent them), in the cookie for this
// browser's screens; this page read again in the language it gives, when that changed.
$('lang-choice').addEventListener('change', async () => {
  const choice = $('lang-choice').value;
  $('lang-choice').disabled = true;
  const res = await send('/account/lang', { lang: choice });
  $('lang-choice').disabled = false;
  if (!res.ok) {
    status('lang-status', said(res, words('account.lang.failed')), 'error');
    return;
  }
  keepLang(choice);
  if (langFor(choice) !== wordsLang()) {
    location.reload();
    return;
  }
  status('lang-status', words('account.lang.saved'), 'ok');
});

// ------------------------------------------------------------ the look (admin-look.md)

// Kept on this browser only (look.mjs), and put on this page at once: no server, nothing to wait for.
$('look-choice').value = readLook();
$('look-choice').addEventListener('change', () => {
  const kept = keepLook($('look-choice').value);
  status('look-status', words(kept ? 'account.look.saved' : 'account.look.not-kept'), kept ? 'ok' : 'error');
});

await load();
// One's e-mail notices (docs/design/mail.md §17): a module of their own, given this page's ways.
if (!enrolling) import('./account-mail.mjs').then((m) => m.start({ me, send, weighty }));

// ------------------------------------------------------------ one's password

$('password-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  if ($('own-new').value !== $('own-again').value) {
    status('password-status', words('account.pw.mismatch'), 'error');
    return;
  }
  // One's passkeys go with it unless kept (listed beside the button; passkey.md §2.8). A page opened
  // before one was added sends nothing, and the server takes them all.
  const keepPasskeys = !$('own-passkeys-row').hidden && $('own-keep-passkeys').checked;
  const res = await send('/account/password', { current: $('own-current').value, password: $('own-new').value, ...(state?.on ? { code: $('own-code').value } : {}), ...(keepPasskeys ? { keepPasskeys: true } : {}) });
  if (!res.ok) {
    status('password-status', said(res, words('account.pw.failed')), 'error');
    return;
  }
  e.target.reset();
  status('password-status', res.passkeysRemoved ? words('account.pw.changed-passkeys', { count: res.passkeysRemoved }) : words('account.pw.changed'), 'ok');
  await load();
});

// ------------------------------------------------------------ the users (admins only)

// Making someone, making an admin, setting someone's password and taking off someone's second step
// ask the admin to confirm who they are first (403 reauth, standalone.md §10.6): a window asks for
// the password (and a code of the second step), then the change is sent again.
async function weighty(path, body) {
  const res = await send(path, body);
  if (res.reason !== 'reauth') return res;
  return (await reauth(res)) ? send(path, body) : res;
}

function reauth(refusal) {
  // Another provider's account confirms who it is there (external-login.md §7): this page is left.
  if (me.external === true) return import('./external.mjs').then((m) => m.reauthAtProvider(call, said));
  return new Promise((resolve) => {
    const d = document.createElement('dialog');
    d.className = 'signin-dialog';
    d.setAttribute('aria-labelledby', 'reauth-title');
    const form = document.createElement('form');
    form.method = 'dialog';
    const title = Object.assign(document.createElement('h2'), { id: 'reauth-title', textContent: words('reauth.title') });
    // The server's sentence (ended, should it not be: a full stop put between the two), then these.
    const note = Object.assign(document.createElement('p'), { className: 'posts-hint', textContent: words('reauth.note', { said: endSentence(said(refusal, words('reauth.ask'))) }) });
    const name = Object.assign(document.createElement('input'), { type: 'text', autocomplete: 'username', value: me.name, hidden: true });
    // "Current password" as the server says when it is wrong; "your" as it is not the other person's.
    const label = Object.assign(document.createElement('label'), { htmlFor: 'reauth-password', textContent: words('reauth.password') });
    const password = Object.assign(document.createElement('input'), { id: 'reauth-password', type: 'password', autocomplete: 'current-password', required: true });
    const parts = [title, note, name, label, password];
    let code = null;
    if (state?.on) {
      const codeLabel = Object.assign(document.createElement('label'), { htmlFor: 'reauth-code', textContent: words('common.code-or-backup') });
      code = Object.assign(document.createElement('input'), { id: 'reauth-code', inputMode: 'numeric', autocomplete: 'one-time-code', spellcheck: false, maxLength: 20, required: true });
      parts.push(codeLabel, code);
    }
    const problem = Object.assign(document.createElement('p'), { className: 'posts-status error' });
    problem.setAttribute('role', 'status');
    const buttons = document.createElement('div');
    buttons.className = 'signin-buttons';
    const ok = Object.assign(document.createElement('button'), { type: 'submit', className: 'primary', textContent: words('reauth.confirm') });
    const cancel = Object.assign(document.createElement('button'), { type: 'button', textContent: words('common.cancel') });
    buttons.append(ok, cancel);
    form.append(...parts, problem, buttons);
    d.append(form);
    let done = false;
    cancel.addEventListener('click', () => d.close());
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      ok.disabled = true;
      const res = await send('/account/reauth', { password: password.value, ...(code ? { current: code.value } : {}) });
      ok.disabled = false;
      if (!res.ok) {
        problem.textContent = said(res, words('reauth.failed'));
        (res.reason === 'wrong-password' || !code ? password : code).select();
        return;
      }
      done = true;
      d.close();
    });
    d.addEventListener('close', () => {
      d.remove();
      resolve(done);
    });
    document.body.append(d);
    d.showModal();
    password.focus();
  });
}

const admin = me.can.includes('admin');
if (admin && !enrolling) {
  $('users').hidden = false;
  await listUsers();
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

function userRow(user) {
  const li = document.createElement('li');
  const self = user.name === me.name;
  const name = document.createElement('span');
  name.className = 'post-title';
  name.textContent = user.name;
  const state = document.createElement('span');
  state.className = 'post-meta';
  // Another provider's account (external-login.md §6): that, and its display name; else the second step and the passkeys.
  const facts = [words(WHO[self ? 'self' : user.disabled ? 'off' : 'on'])];
  if (user.external) facts.push(user.display ? words('account.users.external-named', { display: user.display }) : words('account.users.external'));
  else {
    facts.push(user.secondFactor ? words('account.users.sf-on') : words('account.users.sf-off'));
    if (user.passkeys) facts.push(words('account.users.passkeys', { count: user.passkeys }));
  }
  state.textContent = facts.join(words('account.users.separator'));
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
  });
  // Another provider's account takes its role from there at every sign-in, and has no password here:
  // only disabled and enabled again (external-login.md §6).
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
      if (res.ok && res.passkeysRemoved) await listUsers();
    });
    side.append(password, reset);
    // Someone's passkeys alone, the second step staying (passkey.md §2.8).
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
      if (res.ok) await listUsers();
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
      if (res.ok) await listUsers();
    });
    side.append(toggle);
  }
  li.append(head, side);
  return li;
}

$('add-user').addEventListener('submit', async (e) => {
  e.preventDefault();
  const res = await weighty('/users', { name: $('add-name').value, role: $('add-role').value, password: $('add-password').value });
  if (!res.ok) {
    status('users-status', said(res, words('account.users.add-failed')), 'error');
    return;
  }
  e.target.reset();
  status('users-status', words('account.users.added', { name: res.user.name, role: ROLE_NAMES[res.user.role] }), 'ok');
  await listUsers();
});
