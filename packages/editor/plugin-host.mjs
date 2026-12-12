// A plugin's screen on the editor's page (docs/design/plugin-admin-ui.md §1.2, §2.1): the frame, sandboxed
// as WGE decides (the plugin cannot change it), the port handed to it, and each request the plugin's
// module sends on the port, read, limited, planned and answered by plugin-host-core.mjs. The editor
// never listens to the window's "message" (§2.1 の 3; a test reads every module for it): only to the
// port it made.

import { HEIGHT, OPS, READY_MS, WORDS, answerOf, contextOf, fetchOf, frameLoads, isReady, limits, planOf, readRequest, replyOf, screenTitle } from './plugin-host-core.mjs';

// The frame's height before the plugin asks for one (§2.3: 120–4000 px).
const FIRST_HEIGHT = 600;

/**
 * Puts the screen `screen` (screenOf()) in `box`. `ping` is the editor's GET /api/ping (the context and
 * the languages); `notify(text)` shows the plugin's line outside the frame; `closed(words)` is called
 * when the screen is closed (moved away, or no answer in READY_MS), with what to say. Gives { frame,
 * close } or null where the page is not a secure context (no screen there: §1.5), after saying so.
 */
export function hostScreen(box, { screen, ping, notify, closed, fetchIt = (...a) => fetch(...a), now = () => Date.now(), timers = globalThis }) {
  if (globalThis.isSecureContext !== true) {
    closed(WORDS.insecure, false);
    return null;
  }
  const frame = document.createElement('iframe');
  frame.setAttribute('sandbox', 'allow-scripts');
  frame.setAttribute('allow', '');
  frame.setAttribute('referrerpolicy', 'no-referrer');
  frame.className = 'plugin-frame';
  frame.title = screenTitle(screen);
  frame.style.height = `${Math.min(HEIGHT.max, Math.max(HEIGHT.min, FIRST_HEIGHT))}px`;
  const langs = Array.isArray(ping?.langs) ? ping.langs : [];
  const loads = frameLoads();
  const limit = limits();
  let port = null;
  let ready = false;
  let timer = null;
  let over = false;

  function close(words) {
    if (over) return;
    over = true;
    timers.clearTimeout(timer);
    port?.close();
    frame.remove();
    closed(words, true);
  }

  frame.addEventListener('load', () => {
    if (over) return;
    if (loads.load() === 'close') {
      close(WORDS.moved);
      return;
    }
    const channel = new MessageChannel();
    port = channel.port1;
    port.onmessage = (event) => receive(event.data, event.ports.length);
    frame.contentWindow.postMessage({ wge: 'plugin-ui', v: 1 }, '*', [channel.port2]);
    timer = timers.setTimeout(() => {
      if (!ready) close(WORDS.noAnswer);
    }, READY_MS);
  });

  async function receive(data, ports) {
    if (over) return;
    // Nothing is done before the plugin's module says it is there (its first message).
    if (!ready) {
      if (isReady(data) && ports === 0) {
        ready = true;
        timers.clearTimeout(timer);
      }
      return;
    }
    const req = readRequest(data, ports);
    if (!req.ok) {
      if (req.id !== null) port.postMessage(replyOf(req.id, req));
      return;
    }
    const busy = limit.begin(req.op, now());
    if (busy) {
      port.postMessage(replyOf(req.id, busy));
      return;
    }
    let result;
    try {
      result = await run(req);
    } catch {
      result = { ok: false, reason: 'failed', message: '処理できませんでした。' };
    } finally {
      if (OPS[req.op] !== 'local') limit.end();
    }
    if (!over) port.postMessage(replyOf(req.id, result));
  }

  async function run(req) {
    const plan = planOf(req.op, req.args, screen, langs);
    if (!plan.ok) return plan;
    if (plan.do === 'context') return { ok: true, value: contextOf(ping, screen) };
    if (plan.do === 'notify') {
      notify(plan.text);
      return { ok: true, value: null };
    }
    if (plan.do === 'resize') {
      frame.style.height = `${plan.height}px`;
      return { ok: true, value: plan.height };
    }
    const [url, init] = fetchOf(plan, screen);
    let res;
    try {
      const answer = await fetchIt(url, init);
      res = await answer.json().catch(() => null);
      if (res?.wge !== 1) res = { ok: false, reason: 'blocked' };
    } catch {
      res = { ok: false, reason: 'network' };
    }
    return answerOf(req.op, plan, res);
  }

  // The plugin's own folder, under the path the editor's policy lets frames go to (§1.2). No query (§0.1).
  frame.src = `plugin-ui/${screen.id}/`;
  box.append(frame);
  // Closed by the page itself (leaving it): nothing to say.
  return { frame, close: () => close(null) };
}
