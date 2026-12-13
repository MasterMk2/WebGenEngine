// The module Worker of 「WordPress からインポート」's migration plugin zip (docs/design/classic-theme-
// import.md §3.8, B15): the zip opened and checked and the classic theme's look inferred off the page's
// main thread, so that the page goes on answering. Started by classic-import.mjs with
// new Worker(new URL('./classic-worker.mjs', import.meta.url), { type: 'module' }) and nowhere else (no
// module nor page imports this file). Its first statement stops it wherever it is not run as a dedicated
// Worker: loaded in a window however (an import, a page's script), it throws before it listens, so the
// window's "message" is never heard (docs/design/plugin-admin-ui.md §2.1 の 3). After it, the one
// listening no-window-message.test.mjs lets it have: its own global scope's, whose messages are what the
// page that made it sends. Each one hands a port (port2 of the page's MessageChannel), and is answered
// on that port (classic-work-core.mjs's answerOnPort).

import { answerOnPort } from './classic-work-core.mjs';

if (typeof DedicatedWorkerGlobalScope !== 'function' || !(self instanceof DedicatedWorkerGlobalScope)) throw new Error('This module runs only in a dedicated Worker.');

self.addEventListener('message', (event) => answerOnPort(event.data));
