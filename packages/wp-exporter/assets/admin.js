// The export screen of the migration plugin (docs/design/classic-theme-import.md §1.4.1, §1.4.3):
// measures the chosen pages in a same-origin iframe at 1280px and 375px (classic-measure.js, a copy of
// WebGenEngine's measuring), sends each result to the server, then asks the server to go through its
// steps (the WXR files, the site, the plugins, the manifest) until the zip is ready to download. A job
// that fails, or that the screen leaves before downloading it, is removed at once.
//
// The page measured runs the site's scripts: its document is read only through what this window has
// (the getters of this window's prototypes), never through the page's own names. That keeps what is
// measured right; it does not keep the site's scripts out of this screen (the iframe is of the same
// origin, so they can read this screen: classic-theme-import.md §1.4.7). So the iframe is opened at an
// address the server gives just before (a mark for one request, its cookie HttpOnly), with no nonce in
// it; a page is taken only when the server says it wrote it in measuring from its head to its end; and
// the screen's own nonce, which a script can still copy, is searched for in the page (clean.js).

import { measure } from './classic-measure.js';
import { clean } from './clean.js';

const config = JSON.parse(document.getElementById('wge-exporter-config').textContent);
const $ = (id) => document.getElementById(id);
const startButton = $('wge-start');
const cancelButton = $('wge-cancel');
const progress = $('wge-progress');
const frames = $('wge-frames');
const result = $('wge-result');
const resultText = $('wge-result-text');
const resultNotes = $('wge-result-notes');
const download = $('wge-download');

const KINDS = ['front', 'single', 'page', 'list'];
const PAGE_NAMES = { front: 'トップページ', single: '投稿', page: '固定ページ', list: '一覧ページ' };
const REASONS = {
  'frame-refused': 'この画面の中で開けませんでした',
  timeout: '時間内に読み込めませんでした',
  'too-large': '測定した結果が大きすぎました',
  error: '測定できませんでした',
  skipped: '測定しない設定です',
  'no-page': '該当するページがありません',
};
const MEASURE_TIMEOUT = 45000;

const contentDocumentOf = Object.getOwnPropertyDescriptor(HTMLIFrameElement.prototype, 'contentDocument').get;
const fontsOf = Object.getOwnPropertyDescriptor(Document.prototype, 'fonts')?.get ?? null;
const readyOf = typeof FontFaceSet === 'function' ? Object.getOwnPropertyDescriptor(FontFaceSet.prototype, 'ready')?.get ?? null : null;
const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

let job = null;
let stopped = false;

const say = (text) => { progress.textContent = text; };

/** A request of the screen (admin-ajax.php, POST with the nonce): its data, or an Error to show. */
async function post(fields) {
  const body = new FormData();
  body.append('action', 'wge_exporter');
  body.append('nonce', config.nonce);
  for (const [k, v] of Object.entries(fields)) body.append(k, v);
  let response;
  try {
    response = await fetch(config.ajax, { method: 'POST', body, credentials: 'same-origin' });
  } catch {
    throw new Error('サーバーに接続できません。接続を確認してから、もう一度お試しください。');
  }
  let answer = null;
  try {
    answer = await response.json();
  } catch {
    answer = null;
  }
  if (answer === null || answer.success !== true) {
    const message = typeof answer?.data?.message === 'string' ? answer.data.message : `サーバーから応答がありませんでした（詳細: HTTP ${response.status}）。`;
    throw new Error(message);
  }
  return answer.data;
}

// What never leaves this screen in a measured page (clean.js, the second line: the frame's address holds
// no nonce, and the server writes the page as a visitor sees it without the measuring's arguments; what
// is left is a site's script that copies what it can read of this screen, such as this screen's nonce):
// searched in every string of the page, within a bounded amount of work.
const WHERE = {
  origin: window.location.origin,
  admin: new URL('./', config.ajax).pathname,
  login: new URL('./', config.ajax).pathname.replace(/wp-admin\/$/, 'wp-login.php'),
};
const metaOf = Document.prototype.querySelector;
const headOf = Object.getOwnPropertyDescriptor(Document.prototype, 'head').get;
const bodyOf = Object.getOwnPropertyDescriptor(Document.prototype, 'body').get;
const parentOf = Object.getOwnPropertyDescriptor(Node.prototype, 'parentNode').get;
const containsOf = Node.prototype.contains;
const HEX = /^[0-9a-f]{16,64}$/;

/**
 * Whether the server wrote the page in measuring, from its head to its end: its two metas carry the
 * values this screen was given with the frame (a meta a post or a script wrote cannot know them), the
 * first in the head, the second in the body. Read with this window's own functions.
 */
function writtenInMeasuring(doc, given) {
  if (!HEX.test(String(given.head ?? '')) || !HEX.test(String(given.end ?? ''))) return false;
  const start = metaOf.call(doc, `meta[name="wge-measure"][content="${given.head}"]`);
  const end = metaOf.call(doc, `meta[name="wge-measure-end"][content="${given.end}"]`);
  const head = headOf.call(doc);
  const body = bodyOf.call(doc);
  return start !== null && end !== null && head !== null && body !== null
    && parentOf.call(start) === head && containsOf.call(body, end);
}

/** Asks the server to remove the job, even when this page is going away. */
function cancelJob() {
  if (job === null) return;
  const body = new FormData();
  body.append('action', 'wge_exporter');
  body.append('nonce', config.nonce);
  body.append('do', 'cancel');
  body.append('job', job);
  job = null;
  if (!navigator.sendBeacon(config.ajax, body)) {
    fetch(config.ajax, { method: 'POST', body, credentials: 'same-origin', keepalive: true }).catch(() => {});
  }
}

/**
 * One page measured at one width: { data } (the boxes' JSON) or { failed } (why not). The frame's address
 * is the server's, asked for just before (a mark for one request, and an HttpOnly cookie for it in the
 * answer): this screen never holds an address with a nonce in it.
 */
async function measureOne(target) {
  const given = await post({ do: 'frame', job, page: target.page });
  return measureAt(target, given);
}

/** One page measured at one width, in the frame given (its address, its metas' values). */
function measureAt(target, given) {
  return new Promise((resolve) => {
    const frame = document.createElement('iframe');
    frame.title = `${PAGE_NAMES[target.page]}（${target.width}px）`;
    frame.tabIndex = -1;
    frame.style.width = `${target.width}px`;
    frame.style.height = `${target.height}px`;
    let finished = false;
    let timer = 0;
    const done = (value) => {
      if (finished) return;
      finished = true;
      clearTimeout(timer);
      frame.remove();
      resolve(value);
    };
    timer = setTimeout(() => done({ failed: 'timeout' }), MEASURE_TIMEOUT);
    frame.addEventListener('load', async () => {
      let doc = null;
      try {
        doc = contentDocumentOf.call(frame);
      } catch {
        doc = null;
      }
      // Another origin, or a page that refuses to be framed: nothing can be read.
      if (doc === null) {
        done({ failed: 'frame-refused' });
        return;
      }
      // A page the server did not write in measuring from its head to its end (a refusal; a page whose
      // user another plugin set on the way, even with metas a post carries): not measured.
      if (!writtenInMeasuring(doc, given)) {
        done({ failed: 'error' });
        return;
      }
      try {
        if (fontsOf !== null && readyOf !== null) await Promise.race([readyOf.call(fontsOf.call(doc)), wait(10000)]);
        await wait(500);
        const box = clean(measure(doc, { page: target.page, url: target.url, viewport: target.width, height: target.height }), { needles: [config.nonce], ...WHERE });
        const data = JSON.stringify(box);
        if (new TextEncoder().encode(data).length > config.pageBytes) done({ failed: 'too-large' });
        else done({ data });
      } catch {
        done({ failed: 'error' });
      }
    }, { once: true });
    frame.src = given.url;
    frames.replaceChildren(frame);
  });
}

function reset() {
  startButton.disabled = false;
  cancelButton.hidden = true;
  frames.replaceChildren();
}

function fail(message) {
  reset();
  startButton.textContent = 'もう一度エクスポート';
  say(`エクスポートできませんでした。${message}`);
  // What was written so far is of no use: removed now, not an hour later.
  cancelJob();
}

function finish(step) {
  reset();
  startButton.textContent = 'もう一度エクスポート';
  say('');
  result.hidden = false;
  resultText.textContent = `zip ファイル（${step.name}）の準備ができました。「ダウンロード」を押すと保存されます。ダウンロードすると、サーバーの一時ファイルは削除されます。この画面を閉じたときも削除されます。`;
  const notes = [];
  for (const kind of KINDS) {
    for (const width of Object.keys(config.sizes)) {
      const m = step.measured?.[`${kind}-${width}`];
      if (m && m.ok !== true && m.reason !== 'skipped') notes.push(`${PAGE_NAMES[kind]}（${width}px）: ${REASONS[m.reason] ?? REASONS.error}`);
    }
  }
  for (const w of step.warnings ?? []) notes.push(w.message);
  resultNotes.replaceChildren(...notes.map((n) => {
    const li = document.createElement('li');
    li.textContent = n;
    return li;
  }));
  download.elements.job.value = job;
  download.querySelector('button').disabled = false;
}

async function run() {
  stopped = false;
  job = null;
  startButton.disabled = true;
  cancelButton.hidden = false;
  result.hidden = true;
  const pages = {};
  for (const kind of KINDS) pages[kind] = $(`wge-page-${kind}`).value;
  try {
    say('エクスポートを開始しています…');
    const started = await post({ do: 'start', pages: JSON.stringify(pages) });
    job = started.job;
    for (const [i, target] of started.targets.entries()) {
      if (stopped) return;
      say(`ページを測定しています（${PAGE_NAMES[target.page]}・${target.width}px。${i + 1} / ${started.targets.length}）…`);
      const got = await measureOne(target);
      if (stopped) return;
      await post({ do: 'page', job, page: target.page, width: String(target.width), ...(got.data !== undefined ? { data: got.data } : { failed: got.failed }) });
    }
    let step = null;
    do {
      if (stopped) return;
      step = await post({ do: 'step', job });
      if (!step.done) say(step.label);
    } while (!step.done);
    finish(step);
  } catch (e) {
    if (!stopped) fail(e.message);
  }
}

startButton.addEventListener('click', () => { run(); });
cancelButton.addEventListener('click', async () => {
  stopped = true;
  reset();
  say('キャンセルしました。');
  if (job !== null) {
    try {
      await post({ do: 'cancel', job });
    } catch {
      // The temporary files are removed within the hour anyway.
    }
    job = null;
  }
});
// The screen left (the tab closed, another page opened) with a job not yet downloaded: it is removed.
window.addEventListener('pagehide', () => { cancelJob(); });
download.addEventListener('submit', () => {
  // The server hands the zip over once, then removes it: nothing is left to cancel.
  job = null;
  setTimeout(() => {
    download.querySelector('button').disabled = true;
    say('ダウンロードを開始しました。サーバーの一時ファイルは削除されます。');
  }, 0);
});
