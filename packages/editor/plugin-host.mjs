// A plugin's screen on the editor's page (docs/design/plugin-admin-ui.md §1.2, §2.1): the frame, sandboxed
// as WGE decides (the plugin cannot change it), the port handed to it with the frame's first load, and
// the talk on the port (hostSession() in plugin-host-core.mjs, where it is tested). The editor never
// listens to the window's "message" (§2.1 の 3; no-window-message.test.mjs reads every module for it):
// only to the port it made.

import { editionHeaders } from './edition-core.mjs';
import { FRAME_ATTRS, HEIGHT, READY_MS, WORDS, frameLoads, hostSession, screenTitle } from './plugin-host-core.mjs';

// The frame's height before the plugin asks for one (§2.3: 120–4000 px).
const FIRST_HEIGHT = 600;

/**
 * Puts the screen `screen` (screenOf()) in `box`. `ping` is the editor's GET /api/ping (the context and
 * the languages); `notify(text)` shows the plugin's line outside the frame; `closed(words)` is called
 * when the screen is closed (moved away, or no answer in READY_MS; null words when the page closed it).
 * Gives { frame, close } or null where the page is not a secure context (no screen there: §1.5), after
 * saying so. `doc`, `secure`, `timers`, `fetchIt` and `now` are the page's (the tests give their own:
 * plugin-host-screen.test.mjs).
 */
export function hostScreen(box, { screen, ping, notify, closed, fetchIt = (url, init = {}) => fetch(url, init.method === 'POST' ? { ...init, headers: { ...init.headers, ...editionHeaders(url) } } : init), now = () => Date.now(), timers = globalThis, doc = globalThis.document, secure = globalThis.isSecureContext }) {
  if (secure !== true) {
    closed(WORDS.insecure);
    return null;
  }
  const frame = doc.createElement('iframe');
  // Each attribute before the address, so the first document is already in the sandbox (§1.2).
  for (const [name, value] of FRAME_ATTRS) frame.setAttribute(name, value);
  frame.className = 'plugin-frame';
  frame.title = screenTitle(screen);
  frame.style.height = `${Math.min(HEIGHT.max, Math.max(HEIGHT.min, FIRST_HEIGHT))}px`;
  const loads = frameLoads();
  let port = null;
  let session = null;
  let timer = null;
  let over = false;

  function close(words) {
    if (over) return;
    over = true;
    timers.clearTimeout(timer);
    session?.close();
    port?.close();
    frame.remove();
    closed(words);
  }

  frame.addEventListener('load', () => {
    if (over) return;
    if (loads.load() === 'close') {
      close(WORDS.moved);
      return;
    }
    const channel = new MessageChannel();
    port = channel.port1;
    session = hostSession({
      post: (message) => port.postMessage(message),
      fetchIt,
      now,
      notify,
      resize: (height) => {
        frame.style.height = `${height}px`;
      },
      onReady: () => timers.clearTimeout(timer),
      ping,
      screen,
      langs: Array.isArray(ping?.langs) ? ping.langs : [],
    });
    port.onmessage = (event) => session.receive(event.data, event.ports.length);
    frame.contentWindow.postMessage({ wge: 'plugin-ui', v: 1 }, '*', [channel.port2]);
    timer = timers.setTimeout(() => {
      if (!session.ready) close(WORDS.noAnswer);
    }, READY_MS);
  });

  // The plugin's own folder, under the path the editor's policy lets frames go to (§1.2). No query (§0.1).
  frame.src = `plugin-ui/${screen.id}/`;
  box.append(frame);
  return { frame, close: () => close(null) };
}
