// The work on the migration plugin's zip that would hold the page up (docs/design/classic-theme-
// import.md §3.8, B15): the zip opened and checked (openExport: taking the files out, their SHA-256,
// reading the JSON) and the classic theme's look inferred (classicPlan). It runs in a module Worker
// (classic-worker.mjs), so that the page goes on answering, and on the page itself where no Worker can
// be made or it fails (the page then stops for the while, but the zip is still converted).
//
// Without the DOM: the Worker is made by the caller (makeWorker), so that the tests drive the exchange
// with a stand-in. The Worker is this server's own file, but what it answers is still looked over
// (answerOf) before it is used; an answer not of the shape is a failure, and the page does the work.
//
// Both ways give the screen the same: the checked export without its measured pages (their trees are
// large, and copying them out of the Worker would hold the page up again), and the plan with each
// measured page's outline (skeleton) and address in place of its tree (forScreen).

import { classicPlan, openExport, skeleton } from './classic-import-core.mjs';
import { words } from './words.mjs';

/**
 * Where each part of the work ends, as a share of the whole (0 to 1), for the progress shown:
 * the files taken out, the check, the inference. Measured on 8 pages of 20,000 boxes (§3.8: about
 * 0.2 s, 0.75 s and 1.4 s).
 */
export const SHARES = { open: 0.1, check: 0.4, plan: 0.97 };

/** The refusal when the zip could not be read at all (as the screen said it before B15). */
export const UNREADABLE = { ok: false, code: 'unreadable', why: words('classic.refused.unreadable') };

// The answers of a Worker that mean the Worker could not do it, not that the zip is wrong: the page
// does the work again (a browser whose Worker has no DecompressionStream; anything thrown in it).
const WORKER_CODES = new Set(['no-stream', 'unreadable']);

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);

/** read(start, end) → Uint8Array of a File (or any Blob), a slice at a time. */
export const readerOf = (file) => async (start, end) => new Uint8Array(await file.slice(start, end).arrayBuffer());

/**
 * What the screen keeps of a checked export and its plan: the export without its measured pages
 * (`pages`), and in the plan each page's width as { name, note, url (the measured page's address, or
 * ''), outline (skeleton of the measured page, or null when it was not measured) } in place of its box.
 */
export function forScreen(checked, plan) {
  if (!isObject(checked) || checked.ok !== true) return { checked, plan: null };
  const { pages, ...rest } = checked;
  if (plan === null) return { checked: rest, plan: null };
  const widths = (ws) => Object.fromEntries(Object.entries(ws).map(([w, one]) => [w, {
    name: one.name,
    note: one.note,
    url: typeof one.box?.url === 'string' ? one.box.url : '',
    outline: one.box ? skeleton(one.box) : null,
  }]));
  return { checked: rest, plan: { ...plan, pages: plan.pages.map((p) => ({ ...p, widths: widths(p.widths) })) } };
}

// Thrown through openExport and classicPlan from their progress, to stop the work on the page.
const STOP = Symbol('stop');

/**
 * The work itself, on whichever side it runs: the zip read through read(start, end) (size bytes)
 * opened and checked, then the look inferred with opts (classicPlan's: schema, defaults, current,
 * fonts, date). { checked, plan } as forScreen gives them; checked a refusal ({ ok: false, code, why })
 * when the zip is refused or cannot be read, plan null when the inference failed. onProgress(fraction,
 * stage): stage 'open' (the files and the check) or 'plan' (the inference). stopped() → true stops the
 * work at its next step (the page's own way), and the answer is then null.
 */
export async function prepare(read, size, opts, { onProgress = null, stopped = () => false } = {}) {
  const tell = (fraction, stage) => {
    if (stopped()) throw STOP;
    onProgress?.(Math.max(0, Math.min(1, fraction)), stage);
  };
  let checked;
  try {
    tell(0, 'open');
    checked = await openExport(read, size, {
      onProgress: (done, all) => tell((SHARES.open * done) / (all || 1), 'open'),
      onCheck: (f) => tell(SHARES.open + (SHARES.check - SHARES.open) * f, 'open'),
    });
  } catch (e) {
    if (e === STOP) return null;
    checked = UNREADABLE;
  }
  if (stopped()) return null;
  if (!checked.ok) return { checked, plan: null };
  let plan = null;
  try {
    tell(SHARES.check, 'plan');
    plan = classicPlan(checked, { ...opts, onProgress: (f) => tell(SHARES.check + (SHARES.plan - SHARES.check) * f, 'plan') });
  } catch (e) {
    if (e === STOP) return null;
    plan = null;
  }
  if (stopped()) return null;
  const got = forScreen(checked, plan);
  onProgress?.(1, 'plan');
  return got;
}

/**
 * The Worker's side: one request answered, with post(message, transfer) to answer on. data: { file,
 * opts } (file a Blob), answered with { type: 'progress', value, stage } as it goes, then { type: 'done',
 * checked, plan } (the WXR files' bytes handed over, not copied) or { type: 'failed' }.
 */
export async function answerRequest(data, post) {
  const { file, opts } = isObject(data) ? data : {};
  try {
    if (!file || typeof file.slice !== 'function' || !Number.isFinite(file.size) || !isObject(opts)) throw new Error('bad request');
    const got = await prepare(readerOf(file), file.size, opts, { onProgress: (value, stage) => post({ type: 'progress', value, stage }) });
    post({ type: 'done', checked: got.checked, plan: got.plan }, transferOf(got.checked));
  } catch {
    post({ type: 'failed' });
  }
}

/**
 * The Worker's side as classic-worker.mjs (the Worker's entry) uses it: each message it hears is a
 * request with the port to answer on (data.port: port2 of the page's MessageChannel, handed over with
 * it), answered on that port (answerRequest). The listening stays in that file, which stops before it
 * listens anywhere but in a dedicated Worker (no-window-message.test.mjs). A request without a port
 * cannot be answered, and is left (the page's own Worker always hands one).
 */
export function answerOnPort(data) {
  const port = isObject(data) ? data.port : null;
  if (!isObject(port) || typeof port.postMessage !== 'function') return Promise.resolve();
  return answerRequest(data, (message, transfer = []) => port.postMessage(message, transfer));
}

/** The buffers of the WXR files' bytes, each once (handed over with the answer). */
function transferOf(checked) {
  const out = new Set();
  if (checked?.files instanceof Map) for (const b of checked.files.values()) if (b?.buffer instanceof ArrayBuffer) out.add(b.buffer);
  return [...out];
}

/**
 * A Worker's last answer looked over: { checked, plan } when it is of the shape the screen uses, else
 * null (taken as the Worker's failure). Light: the Worker is this server's own file.
 */
export function answerOf(message) {
  if (!isObject(message) || message.type !== 'done') return null;
  const { checked, plan } = message;
  if (!isObject(checked) || typeof checked.ok !== 'boolean') return null;
  if (!checked.ok) return typeof checked.why === 'string' && typeof checked.code === 'string' ? { checked, plan: null } : null;
  if (!isObject(checked.manifest) || !Array.isArray(checked.wxr) || !(checked.files instanceof Map)) return null;
  if (!checked.wxr.every((n) => checked.files.get(n) instanceof Uint8Array)) return null;
  if (plan === null) return { checked, plan };
  if (!isObject(plan) || !isObject(plan.result) || !isObject(plan.drafts) || !Array.isArray(plan.pages) || !Array.isArray(plan.groups)) return null;
  if (!Array.isArray(plan.images) || !Array.isArray(plan.changes) || !isObject(plan.notMade)) return null;
  const outline = (o) => o === null || (isObject(o) && Array.isArray(o.boxes) && Number.isFinite(o.width) && Number.isFinite(o.height));
  if (!plan.pages.every((p) => isObject(p) && isObject(p.widths) && Object.values(p.widths).every((w) => isObject(w) && typeof w.url === 'string' && outline(w.outline)))) return null;
  return { checked, plan };
}

const isProgress = (m) => isObject(m) && m.type === 'progress' && Number.isFinite(m.value) && (m.stage === 'open' || m.stage === 'plan');

/**
 * The work started for a File: in a Worker (makeWorker() → a Worker, or null / a throw where none can be
 * had), else on the page. { result, cancel }: result resolves to { via: 'worker' | 'page', checked,
 * plan } (prepare's), or null once cancelled; cancel() stops the Worker (or the page's work at its next
 * step). onProgress(fraction, stage) as prepare's, from whichever side does the work (the page's starts
 * again from 0 when the Worker fails). The Worker's answers come on a MessageChannel made for it: port2
 * is handed to the Worker with the request, and port1 is heard here (closed when the Worker is stopped).
 */
export function startWork({ file, opts, makeWorker = null, onProgress = null }) {
  let settle;
  const result = new Promise((resolve) => {
    settle = resolve;
  });
  let over = false;
  let current = null;
  let channel = null;
  const end = (value) => {
    if (over) return;
    over = true;
    settle(value);
  };
  const stopWorker = () => {
    const w = current;
    current = null;
    try {
      channel?.port1.close();
    } catch {
      // Closed already.
    }
    channel = null;
    try {
      w?.terminate();
    } catch {
      // Gone already.
    }
  };
  const onPage = () => {
    prepare(readerOf(file), file.size, opts, { onProgress: (f, s) => !over && onProgress?.(f, s), stopped: () => over })
      .then((got) => end(got === null ? null : { via: 'page', ...got }), () => end({ via: 'page', checked: UNREADABLE, plan: null }));
  };
  const fallBack = () => {
    if (over || current === null) return;
    stopWorker();
    onPage();
  };
  try {
    current = typeof makeWorker === 'function' ? makeWorker() ?? null : null;
  } catch {
    current = null;
  }
  if (current === null) onPage();
  else {
    // Its own dedicated Worker's answers, on a port made for them (MessageChannel): port1 heard here,
    // port2 handed to the Worker with the request. No listener on "message", nor onmessage on anything
    // but a port, anywhere in the editor (no-window-message.test.mjs; the review of B15, 低-5).
    const worker = current;
    worker.addEventListener('error', () => current === worker && fallBack());
    try {
      channel = new MessageChannel();
      const { port1, port2 } = channel;
      port1.onmessage = (event) => {
        if (over || current !== worker) return;
        const m = event.data;
        // Progress is only shown: one out of shape is left unsaid, and the work goes on.
        if (isObject(m) && m.type === 'progress') {
          if (isProgress(m)) onProgress?.(Math.max(0, Math.min(1, m.value)), m.stage);
          return;
        }
        const got = answerOf(m);
        if (got === null || (!got.checked.ok && WORKER_CODES.has(got.checked.code))) {
          fallBack();
          return;
        }
        stopWorker();
        end({ via: 'worker', ...got });
      };
      port1.onmessageerror = () => current === worker && fallBack();
      worker.postMessage({ file, opts, port: port2 }, [port2]);
    } catch {
      // No MessageChannel, or the request could not be sent: the page does the work.
      fallBack();
    }
  }
  return {
    result,
    cancel: () => {
      stopWorker();
      end(null);
    },
  };
}
