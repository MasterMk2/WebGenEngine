// No module of the editor listens to the window's "message" (docs/design/plugin-admin-ui.md §2.1 の 3):
// a plugin's screen talks to the editor only on the port the editor made, so a message posted to the
// editor's window by a frame or another window does nothing. Read from every module and page of the
// editor, but plugin-ui/ (what runs in the plugin's frame: api.mjs takes its port from its own window
// once, as plugin-ui-api.test.mjs holds it). A port's onmessage is allowed; nothing else.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));

function files(dir, rel = '') {
  const out = [];
  for (const entry of readdirSync(join(dir, rel), { withFileTypes: true })) {
    const path = rel ? `${rel}/${entry.name}` : entry.name;
    if (entry.isDirectory()) {
      if (path !== 'plugin-ui') out.push(...files(dir, path));
    } else if (/\.(?:mjs|js|html)$/.test(entry.name) && !entry.name.endsWith('.test.mjs')) {
      out.push(path);
    }
  }
  return out;
}

// The ports a module may set onmessage on: these names only (the review of #286, 低-2: not any name that
// ends in "port", such as report or transport).
const PORTS = /^(?:port|port1|port2)$/;

// What would hear the window's messages: addEventListener('message' …) on anything (a port uses
// onmessage here), called with ?. or with a comment before the name too; an onmessage set (=, ??=, ||=,
// &&=) on what is not a port; the window's onmessage in a page's markup. Read in the text as it is and
// with its comments taken away (a comment may stand between; "//" in an address is no comment, so the
// text as it is is read too). Not caught: window['onmessage'], Object.assign(window, …), a name kept in
// a variable (the Playwright run posts to the window and sees nothing happen).
function hearings(text) {
  const found = new Set();
  const bare = text.replace(/\/\*[\s\S]*?\*\//g, ' ').replace(/(^|[^:\\])\/\/[^\n]*/g, '$1');
  for (const t of [text, bare]) {
    for (const m of t.matchAll(/addEventListener\s*(?:\?\.)?\s*\(\s*(['"`])message\1/g)) found.add(m[0]);
    for (const m of t.matchAll(/([\w$]+)\s*\??\.\s*onmessage\s*(?:\?\?|\|\||&&)?=(?!=)/g)) {
      if (!PORTS.test(m[1])) found.add(m[0]);
    }
    for (const m of t.matchAll(/(?<![\w$.])onmessage\s*(?:\?\?|\|\||&&)?=(?!=)/g)) found.add(m[0]);
    for (const m of t.matchAll(/<[^>]*\sonmessage\s*=/gi)) found.add(m[0]);
  }
  return [...found];
}

test('the check finds what would listen', () => {
  for (const bad of ["window.addEventListener('message', f)", 'addEventListener("message", f)', 'self.addEventListener(`message`, f)', 'port.addEventListener("message", f)', 'window.onmessage = f', 'globalThis.onmessage = f', 'onmessage = f', 'frame.contentWindow.onmessage = f', '<body onmessage="x()">',
    // The review of #286, 低-2: assigning in other ways, calling with ?. or a comment, a name that ends in "port".
    'window.onmessage ??= f', 'window.onmessage ||= f', 'window.onmessage &&= f', 'onmessage ??= f', "window.addEventListener?.('message', f)", "addEventListener(/* x */ 'message', f)", "addEventListener( // x\n 'message', f)", 'report.onmessage = f', 'transport.onmessage = f', 'support.onmessage = f', "fetch('http://example.com/'); window.onmessage = f"]) {
    assert.ok(hearings(bad).length > 0, bad);
  }
  for (const fine of ['port.onmessage = (e) => receive(e.data)', 'channel.port1.onmessage = f', 'channel.port2.onmessage = f', 'p.port.onmessage = f', "addEventListener('messages', f)", '// the window\'s message is not heard', 'if (port.onmessage === f) x()', 'if (window.onmessage == null) x()']) {
    assert.deepEqual(hearings(fine), [], fine);
  }
});

test('no module nor page of the editor listens to the window\'s message', () => {
  const list = files(HERE);
  assert.ok(list.includes('plugin-host.mjs') && list.includes('index.html') && list.length > 50, `the editor's files are read (${list.length})`);
  assert.ok(!list.some((f) => f.startsWith('plugin-ui/')), 'what runs in the plugin\'s frame is apart');
  const heard = list.flatMap((f) => hearings(readFileSync(join(HERE, f), 'utf8')).map((h) => `${f}: ${h}`));
  assert.deepEqual(heard, []);
});
