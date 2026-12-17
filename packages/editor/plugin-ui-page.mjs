// The page of a plugin's screen, plugin-ui.html#id=<id> (docs/design/plugin-admin-ui.md §3): who is
// signed in (ping), whether this person may open that screen (GET /api/plugin-ui gives only the screens
// one may open, §2.6), then WebGenEngine's band, the frame and the port (plugin-host.mjs), and the
// plugin's line under it. Where the page is not a secure context, no frame at all (§1.5). Everything
// the plugin gives is written as text.

import { WORDS, screenIdOf, screenOf, screenTitleParts } from './plugin-host-core.mjs';
import { hostScreen } from './plugin-host.mjs';
import { call, enrollNeeded, firstPingOf, goToEnroll, goToLogin, loginNeeded, showAccount } from './session.mjs';
import { applyWords, words } from './words.mjs';

applyWords();

const $ = (id) => document.getElementById(id);

// Segments as nodes: what the plugin wrote (its name, its line) each in a <bdi> of its own, so that its
// brackets cannot run into WGE's words around it (the review of #299, information 1).
const drawn = (segments) => segments.map((s) => (s.value ? Object.assign(document.createElement('bdi'), { textContent: s.text }) : s.text));

function say(text, kind = '') {
  $('status').textContent = text;
  $('status').className = `posts-status ${kind}`;
  $('status').hidden = text === '';
}

// Another screen chosen in the navigation (only the address's #id= changes): opened afresh.
window.addEventListener('hashchange', () => location.reload());
$('reopen').addEventListener('click', () => location.reload());

async function open() {
  const ping = await firstPingOf();
  if (loginNeeded(ping)) {
    await goToLogin();
    return;
  }
  if (enrollNeeded(ping)) {
    await goToEnroll();
    return;
  }
  if (ping?.ok !== true) {
    say(words('plugin-ui.not-read'), 'error');
    return;
  }
  showAccount(ping.account);
  const id = screenIdOf(location.hash);
  if (id === null) {
    say(words('plugin-ui.no-address'), 'error');
    return;
  }
  const listed = await call('/plugin-ui');
  if (listed.ok !== true) {
    say(listed.reason === 'forbidden' ? WORDS.forbidden : words('plugin-ui.not-read'), 'error');
    return;
  }
  const screen = screenOf(listed, id, ping.types);
  if (screen === null) {
    say(WORDS.notFound, 'error');
    return;
  }
  document.title = words('plugin-ui.page-title', { name: screen.name || screen.label });
  $('band-title').replaceChildren(...drawn(screenTitleParts(screen)));
  $('band').hidden = false;
  say('');
  hostScreen($('frame-box'), {
    screen,
    ping,
    notify: (text, parts) => {
      $('notify').replaceChildren(...(Array.isArray(parts) ? drawn(parts) : [text]));
      $('notify').hidden = false;
    },
    closed: (said) => {
      if (said === null) return;
      say(said, 'error');
      // Where it may be opened again (moved away, no answer): the way to; not where it never can (no
      // https: no frame was made, so no band over it either).
      $('reopen-box').hidden = said === WORDS.insecure;
      if (said === WORDS.insecure) $('band').hidden = true;
    },
  });
}

open();
