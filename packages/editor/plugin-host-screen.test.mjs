// Tests of the frame plugin-host.mjs puts on the page (docs/design/plugin-admin-ui.md §1.2, §2.1, §7 の 1;
// the review of #286, 中-2), in node with a small document and timers of the tests' own: its attributes,
// exactly and before its address; the port with the first load; closed on another load, or with no
// answer in 10 seconds; no frame at all where the page is not a secure context.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { FRAME_ATTRS, READY_MS, WORDS, screenOf } from './plugin-host-core.mjs';
import { hostScreen } from './plugin-host.mjs';

const STALL = { id: 'stall', label: '出展', title: 'name', fields: [{ name: 'name', label: '名前', type: 'text', max: 60 }] };
const PING = { ok: true, site: true, siteName: '合成の祭', langs: ['ja'], types: [STALL], account: { role: 'admin' } };
const SCREEN = screenOf({ ok: true, screens: [{ id: 'stall-map', name: '出展の地図', label: '出展の地図', who: 'admin', types: ['stall'] }] }, 'stall-map', PING.types);

// A document that makes one kind of element, keeping in order everything done to it: each attribute
// set or taken away, each property written (the review of #286, 低-A: frame.sandbox = … or frame.srcdoc
// = … written as a property is in the log too, not kept as a plain value unseen), its address, and its
// being put in the box. The tests' own fields are read through `t`.
function page() {
  const log = [];
  const made = [];
  const doc = {
    createElement(tag) {
      const listeners = {};
      const t = { tag, attrs: {}, style: {}, removed: false, posted: [], src: undefined, fire: (type) => listeners[type]?.() };
      const methods = {
        setAttribute(name, value) {
          log.push(['attr', name, value]);
          t.attrs[name] = value;
        },
        removeAttribute(name) {
          log.push(['remove-attr', name]);
          delete t.attrs[name];
        },
        toggleAttribute(name) {
          log.push(['toggle-attr', name]);
        },
        addEventListener(type, f) {
          listeners[type] = f;
        },
        remove() {
          t.removed = true;
        },
      };
      const contentWindow = {
        postMessage(data, target, ports) {
          t.posted.push({ data, target, ports });
        },
      };
      const el = new Proxy({}, {
        get(_, key) {
          if (key === 't') return t;
          if (key === 'style') return t.style;
          if (key === 'contentWindow') return contentWindow;
          if (Object.hasOwn(methods, key)) return methods[key];
          if (key === 'src') return t.src;
          return t[`prop:${String(key)}`];
        },
        set(_, key, value) {
          if (key === 'src') {
            log.push(['src', value]);
            t.src = value;
          } else {
            log.push(['prop', String(key), value]);
            t[`prop:${String(key)}`] = value;
          }
          return true;
        },
        defineProperty(_, key) {
          log.push(['define', String(key)]);
          return false;
        },
      });
      made.push(el);
      return el;
    },
  };
  const box = { children: [], append(el) { log.push(['append']); this.children.push(el); } };
  return { doc, box, log, made };
}

function clock() {
  const due = [];
  return {
    timers: {
      setTimeout(f, ms) {
        due.push({ f, ms, cleared: false });
        return due.length - 1;
      },
      clearTimeout(i) {
        if (due[i]) due[i].cleared = true;
      },
    },
    due,
    run() {
      for (const d of due) if (!d.cleared) d.f();
    },
  };
}

function open({ secure = true } = {}) {
  const p = page();
  const c = clock();
  const said = [];
  const host = hostScreen(p.box, { screen: SCREEN, ping: PING, notify: () => {}, closed: (w) => said.push(w), fetchIt: async () => ({ json: async () => ({ wge: 1, ok: true }) }), timers: c.timers, doc: p.doc, secure });
  // el: the element as the page sees it; frame: what the tests' document kept of it.
  return { ...p, clock: c, said, host, el: p.made[0], frame: p.made[0]?.t };
}

const tick = () => new Promise((r) => setTimeout(r, 20));

test('the frame: these attributes exactly, then two plain properties, then its address, then the box; nothing else', () => {
  assert.deepEqual(FRAME_ATTRS, [['sandbox', 'allow-scripts'], ['allow', ''], ['referrerpolicy', 'no-referrer']]);
  assert.ok(Object.isFrozen(FRAME_ATTRS) && FRAME_ATTRS.every((a) => Object.isFrozen(a)));
  const t = open();
  assert.equal(t.made.length, 1);
  assert.equal(t.frame.tag, 'iframe');
  assert.deepEqual(t.frame.attrs, { sandbox: 'allow-scripts', allow: '', referrerpolicy: 'no-referrer' });
  // Everything done to the frame, in order: a property written (sandbox, srcdoc, allow, referrerPolicy,
  // allowFullscreen …) or an attribute more would be in the log, and this would not hold.
  assert.deepEqual(t.log, [
    ...FRAME_ATTRS.map(([n, v]) => ['attr', n, v]),
    ['prop', 'className', 'plugin-frame'],
    ['prop', 'title', 'プラグイン「出展の地図」の画面'],
    ['src', 'plugin-ui/stall-map/'],
    ['append'],
  ]);
  assert.equal(t.frame.style.height, '600px');
  assert.deepEqual(t.box.children, [t.el]);
  assert.deepEqual(t.said, []);
  t.host.close();
});

test('the port with the first load only; another load closes the screen', async () => {
  const t = open();
  assert.equal(t.frame.posted.length, 0, 'nothing before the load');
  t.frame.fire('load');
  assert.equal(t.frame.posted.length, 1);
  const [{ data, target, ports }] = t.frame.posted;
  assert.deepEqual([data, target, ports.length], [{ wge: 'plugin-ui', v: 1 }, '*', 1]);
  assert.equal(t.clock.due.length, 1);
  assert.equal(t.clock.due[0].ms, READY_MS);
  t.frame.fire('load');
  assert.equal(t.frame.posted.length, 1, 'no second port');
  assert.deepEqual(t.said, [WORDS.moved]);
  assert.equal(t.frame.removed, true);
  assert.equal(t.clock.due[0].cleared, true);
  t.frame.fire('load');
  assert.deepEqual(t.said, [WORDS.moved], 'once');
  ports[0].close();
});

test('no answer in 10 seconds closes the screen; the module\'s ready keeps it', async () => {
  const quiet = open();
  quiet.frame.fire('load');
  quiet.clock.run();
  assert.deepEqual(quiet.said, [WORDS.noAnswer]);
  assert.equal(quiet.frame.removed, true);
  quiet.frame.posted[0].ports[0].close();
  const t = open();
  t.frame.fire('load');
  const port = t.frame.posted[0].ports[0];
  port.postMessage({ wge: 'ready', v: 1 });
  await tick();
  assert.equal(t.clock.due[0].cleared, true, 'ready: the wait is over');
  t.clock.run();
  assert.deepEqual(t.said, []);
  assert.equal(t.frame.removed, false);
  t.host.close();
  assert.deepEqual(t.said, [null], 'closed by the page: nothing to say');
  port.close();
});

test('not a secure context: no frame at all, and why', () => {
  const t = open({ secure: false });
  assert.equal(t.host, null);
  assert.deepEqual(t.made, []);
  assert.deepEqual(t.box.children, []);
  assert.deepEqual(t.said, [WORDS.insecure]);
});
