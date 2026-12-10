// The export screen of the migration plugin (docs/design/classic-theme-import.md §1.4.1, §1.4.3):
// measures the chosen pages in a same-origin iframe at 1280px and 375px (classic-measure.js, a copy of
// WebGenEngine's measuring), sends each result to the server, then asks the server to go through its
// steps (the WXR files, the site, the plugins, the zip) until the zip is ready to download.
//
// The page measured runs the site's scripts: its document is read only through what this window has
// (the getters of this window's prototypes), never through the page's own names.

import { measure } from './classic-measure.js';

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

function sizeLabel(bytes) {
  if (bytes >= 1024 * 1024) return `${Math.round((bytes / (1024 * 1024)) * 10) / 10} MB`;
  if (bytes >= 1024) return `${Math.round(bytes / 1024)} KB`;
  return `${bytes} バイト`;
}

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

// The query arguments never written into the export: the measuring's own, and any nonce of the signed-in
// administrator. A page's links can carry them (page links keep the address's query; a "Log out" link
// has a nonce), so they are taken out of the site's own addresses before the result leaves this screen.
const DROP = ['wge_measure', '_wpnonce'];

/** A measured page with DROP taken out of its links and pictures of this origin. */
function clean(box) {
  const stack = [box.body];
  while (stack.length > 0) {
    const n = stack.pop();
    for (const name of ['href', 'src']) {
      const value = n.attrs?.[name];
      if (typeof value !== 'string' || value.startsWith('#')) continue;
      try {
        const u = new URL(value);
        if (u.origin === window.location.origin && DROP.some((k) => u.searchParams.has(k))) {
          for (const k of DROP) u.searchParams.delete(k);
          n.attrs[name] = u.href;
        }
      } catch {
        // Not an address: left as it is.
      }
    }
    for (const k of n.kids ?? []) stack.push(k);
  }
  return box;
}

/** One page measured at one width: { data } (the boxes' JSON) or { failed } (why not). */
function measureOne(target) {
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
      try {
        if (fontsOf !== null && readyOf !== null) await Promise.race([readyOf.call(fontsOf.call(doc)), wait(10000)]);
        await wait(500);
        const box = clean(measure(doc, { page: target.page, url: target.url, viewport: target.width, height: target.height }));
        const data = JSON.stringify(box);
        if (new TextEncoder().encode(data).length > config.pageBytes) done({ failed: 'too-large' });
        else done({ data });
      } catch {
        done({ failed: 'error' });
      }
    }, { once: true });
    frame.src = target.measure;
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
}

function finish(step) {
  reset();
  startButton.textContent = 'もう一度エクスポート';
  say('');
  result.hidden = false;
  resultText.textContent = `zip ファイル（${step.name}、${sizeLabel(step.size)}）を作成しました。「ダウンロード」を押すと保存されます。ダウンロードすると、サーバーの一時ファイルは削除されます。`;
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
download.addEventListener('submit', () => {
  // The server hands the zip over once, then removes it.
  setTimeout(() => {
    download.querySelector('button').disabled = true;
    say('ダウンロードを開始しました。サーバーの一時ファイルは削除されます。');
  }, 0);
});
