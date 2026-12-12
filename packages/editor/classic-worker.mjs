// The module Worker of 「WordPress からインポート」's migration plugin zip (docs/design/classic-theme-
// import.md §3.8, B15): the zip opened and checked and the classic theme's look inferred off the page's
// main thread, so that the page goes on answering. Started by classic-import.mjs with
// new Worker(new URL('./classic-worker.mjs', import.meta.url), { type: 'module' }) and nowhere else (no
// module nor page imports this file): it runs only in the Worker, whose global scope (self) has no
// window, so its "message" is what that page's Worker is sent. That is why no-window-message.test.mjs
// leaves this file out of what it reads, and holds that it is referred to only so. The answering is
// classic-work-core.mjs's (answerRequest).

import { answerRequest } from './classic-work-core.mjs';

self.addEventListener('message', (event) => answerRequest(event.data, (message, transfer = []) => self.postMessage(message, transfer)));
