// The first admin, made from the screen with the passphrase the operator put on the server
// (docs/design/standalone.md §8.4). Before the admin is made, the page fetches WebGenEngine's own
// files where they are in the public folder and goes on only when every one is refused
// (requirements R7: tried from the browser, the way a visitor would).

import { call, said } from './session.mjs';
import { cronPanel } from './operations-ui.mjs';
import { HAND_OVER_KEY, handedPassphrase } from './setup-handoff.mjs';
import { applyWords, langButtons, words, wordsParts } from './words.mjs';

applyWords();
langButtons();
const $ = (id) => document.getElementById(id);
const list = (items) => items.join(words('common.list.separator'));
let passphrase = '';

function status(text, kind = '') {
  $('setup-status').textContent = text;
  $('setup-status').className = `posts-status ${kind}`;
}

// Whether a browser can read the address: only an answer with the file (2xx) is. Refusals, and
// the other errors a server's WAF may send (406, 500), are not reading it.
async function readable(path) {
  try {
    const res = await fetch(`${path}?wge-probe=${Date.now().toString(36)}${Math.random().toString(36).slice(2)}`, { cache: 'no-store', redirect: 'manual', credentials: 'omit' });
    return res.ok;
  } catch {
    return false;
  }
}

const state = await call('/setup');
if (state.ok === true && state.open === true) {
  status('');
  $('check-form').hidden = false;
  $('setup-passphrase').focus();
} else if (state.reason === 'done') {
  status('');
  const login = Object.assign(document.createElement('a'), { className: 'link', href: 'login.html', textContent: words('common.sign-in') });
  $('setup-status').append(...wordsParts('setup.done-already', { link: login }));
} else {
  status(said(state, words('setup.closed')), 'error');
}

$('check-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  status(words('common.checking'));
  const res = await call('/setup/check', { passphrase: $('setup-passphrase').value });
  if (!res.ok) {
    status(said(res, words('setup.passphrase.failed')), 'error');
    $('setup-passphrase').select();
    return;
  }
  // WebGenEngine's files inside the public folder must not reach a browser.
  const open = [];
  for (const path of res.probes ?? []) {
    if (await readable(path)) open.push(path);
  }
  if (open.length > 0) {
    status(words('setup.probe.open', { list: list(open) }), 'error');
    return;
  }
  passphrase = $('setup-passphrase').value;
  $('check-form').hidden = true;
  $('admin-form').hidden = false;
  $('probe-note').textContent = (res.probes ?? []).length > 0 ? words('setup.probe.closed', { count: res.probes.length }) : words('setup.probe.outside');
  status('');
  $('setup-name').focus();
});

// What became of the published site's .htaccess (standalone.md §8.2), as the server said.
const SITE_BLOCK = {
  written: 'setup.site.written',
  kept: 'setup.site.kept',
  off: 'setup.site.off',
};

$('admin-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  if ($('setup-password').value !== $('setup-again').value) {
    status(words('setup.password.mismatch'), 'error');
    return;
  }
  const res = await call('/setup', { passphrase, name: $('setup-name').value, password: $('setup-password').value });
  if (!res.ok) {
    status(said(res, words('setup.failed')), 'error');
    return;
  }
  passphrase = '';
  $('admin-form').hidden = true;
  const notes = [words('setup.made', { name: res.account.name })];
  notes.push(res.passphraseRemoved ? words('setup.passphrase.removed') : words('setup.passphrase.left'));
  const scripts = res.siteScripts ?? [];
  if (res.siteHtaccess === 'skipped') notes.push(scripts.length > 0 ? words('setup.site.skipped-list', { list: list(scripts) }) : words('setup.site.skipped'));
  else notes.push(words(SITE_BLOCK[res.siteHtaccess] ?? 'setup.site.failed'));
  if (res.enroll === true) {
    // Where the second step is required, it is set up before the editor opens (standalone.md §10.3).
    notes.push(words('setup.enroll'));
    $('done-next').href = 'account.html#second-factor';
    $('done-next').textContent = words('session.nudge');
  } else if ((await call('/settings')).firstTime === true) {
    // The kind of site and its name are chosen next, when settings.php left them to the screen (site-settings.md §5).
    // (With the second step required, the editor sends there once it is set up.)
    notes.push(words('setup.settings'));
    $('done-next').href = 'settings.html';
    $('done-next').textContent = words('setup.settings.link');
  }
  $('done-notes').replaceChildren(...notes.map((text) => Object.assign(document.createElement('li'), { textContent: text })));
  $('done').hidden = false;
  status('');
  // Setting up is over once cron has run (requirements R7, operations.md §1): the command, and a
  // check every 20 seconds until the first run is recorded.
  const cron = Object.assign(document.createElement('section'), { className: 'ops-setup' });
  cron.setAttribute('aria-labelledby', 'setup-cron-title');
  cron.append(Object.assign(document.createElement('h2'), { id: 'setup-cron-title', textContent: words('setup.cron.title') }));
  $('done').querySelector('a.link')?.before(cron);
  if (res.enroll === true) {
    // Until the second step is set up, the server answers nothing else (403 enroll): cron's state and
    // command are read after it, where it is set up (account.mjs, setupCron; operations.md §1.3).
    cron.append(Object.assign(document.createElement('p'), { className: 'posts-hint', textContent: words('setup.cron.later') }));
    return;
  }
  await cronPanel(cron, { untilRun: true });
});

// The passphrase the installer made, handed over in this tab only and within minutes
// (docs/design/installer.md §10): put in, and on to the check of WebGenEngine's files, as if typed.
let handed = null;
try {
  handed = handedPassphrase(sessionStorage.getItem(HAND_OVER_KEY), Date.now());
  sessionStorage.removeItem(HAND_OVER_KEY);
} catch {
  handed = null;
}
if (handed && !$('check-form').hidden) {
  $('setup-passphrase').value = handed;
  $('check-form').requestSubmit();
}
