// The media page (media.html, docs/design/media.md §4.3): signs in as the other pages do, then shows
// the uploaded files (media-library.mjs). Those who may not publish see no 「完全に削除」 (the server
// refuses them anyway). Its words are in the tables (words/<language>/media.json).

import { status } from './admin-dom.mjs';
import { rememberEdition } from './edition-core.mjs';
import { call, mediaPage } from './media-library.mjs';
import { enrollNeeded, firstCall, goToEnroll, goToLogin, loginNeeded, said, showAccount } from './session.mjs';
import { applyWords, words } from './words.mjs';

applyWords();

const line = document.getElementById('status');
const ping = await firstCall();
// What tells the edition this page is for apart, kept from its first ping (edition-core.mjs).
rememberEdition(ping);
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok !== true) {
  status(line, said(ping, words('media.unreachable')), 'error');
} else {
  showAccount(ping.account);
  const can = Array.isArray(ping.account?.can) ? ping.account.can.includes('publish') : null;
  await mediaPage({ root: document.getElementById('media'), line, canDelete: can });
}
