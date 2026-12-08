// The first admin, made from the screen with the passphrase the operator put on the server
// (docs/design/standalone.md §8.4). Before the admin is made, the page fetches WebGenEngine's own
// files where they are in the public folder and goes on only when every one is refused
// (requirements R7: tried from the browser, the way a visitor would).

import { call, said } from './session.mjs';
import { cronPanel } from './operations-ui.mjs';

const $ = (id) => document.getElementById(id);
let passphrase = '';

function status(text, kind = '') {
  $('setup-status').textContent = text;
  $('setup-status').className = `posts-status ${kind}`;
}

// Whether a browser can read the address: only an answer with the file (2xx) is. Refusals, and
// the other errors a server's WAF may send (406, 500), are not reading it.
async function readable(path) {
  try {
    const res = await fetch(`${path}?wge-probe=${Date.now().toString(36)}${Math.random().toString(36).slice(2)}`, { cache: 'no-store', redirect: 'manual', credentials: 'omit' });
    return res.ok;
  } catch {
    return false;
  }
}

const state = await call('/setup');
if (state.ok === true && state.open === true) {
  status('');
  $('check-form').hidden = false;
  $('setup-passphrase').focus();
} else if (state.reason === 'done') {
  status('管理者はもういます。');
  const login = Object.assign(document.createElement('a'), { className: 'link', href: 'login.html', textContent: 'ログインする' });
  $('setup-status').append(' ', login);
} else {
  status(said(state, 'このサーバーでは、画面から管理者を作れません。'), 'error');
}

$('check-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  status('確かめています…');
  const res = await call('/setup/check', { passphrase: $('setup-passphrase').value });
  if (!res.ok) {
    status(said(res, '合言葉を確かめられませんでした。'), 'error');
    $('setup-passphrase').select();
    return;
  }
  // WebGenEngine's files inside the public folder must not reach a browser.
  const open = [];
  for (const path of res.probes ?? []) {
    if (await readable(path)) open.push(path);
  }
  if (open.length > 0) {
    status(`WebGenEngine のフォルダの中身がブラウザから読めます（${open.join('、')}）。.htaccess が効いていないか、置き場所が違います。サイトの運営者が直すまで、管理者は作れません。`, 'error');
    return;
  }
  passphrase = $('setup-passphrase').value;
  $('check-form').hidden = true;
  $('admin-form').hidden = false;
  $('probe-note').textContent = (res.probes ?? []).length > 0
    ? `公開フォルダの中に置いた WebGenEngine のファイル（${res.probes.length} つ）が、ブラウザから読めないことを確かめました。`
    : 'WebGenEngine のフォルダは、この編集画面の公開フォルダの外にあります（ほかのサイトの公開フォルダの中に置いたときは、そちらでも .htaccess が読ませないことを運営者が確かめてください）。';
  status('');
  $('setup-name').focus();
});

$('admin-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  if ($('setup-password').value !== $('setup-again').value) {
    status('パスワードが 2 つで違います。同じものを入れてください。', 'error');
    return;
  }
  const res = await call('/setup', { passphrase, name: $('setup-name').value, password: $('setup-password').value });
  if (!res.ok) {
    status(said(res, '管理者を作れませんでした。'), 'error');
    return;
  }
  passphrase = '';
  $('admin-form').hidden = true;
  const notes = [`${res.account.name} を管理者にして、ログインしました。ほかの人は「アカウント」から足せます。`];
  notes.push(res.passphraseRemoved ? '合言葉のファイルは消しました。もう使えません。' : '合言葉はもう使えませんが、ファイルを消せませんでした。サーバーの first-admin.txt を消してください。');
  notes.push({
    written: '公開サイトのフォルダに .htaccess の区画（スクリプトを動かさない設定）を書きました。',
    kept: '公開サイトのフォルダの .htaccess は、すでに WebGenEngine の区画を持っていました。',
    skipped: `公開サイトのフォルダにスクリプトがある${(res.siteScripts ?? []).length > 0 ? `（${res.siteScripts.join('、')}）` : ''}ため、止めないよう .htaccess の区画を書きませんでした。そのフォルダでは今までどおりスクリプトが動きます。区画を書くかどうかは、サイトの運営者が settings.php の siteHtaccess で決めます。`,
    off: '公開サイトのフォルダの .htaccess は、設定（siteHtaccess）のとおり書きませんでした。',
  }[res.siteHtaccess] ?? '公開サイトのフォルダに .htaccess を書けませんでした。サイトの運営者が、区画（docs/design/standalone.md §8.2）を置いてください。');
  if (res.enroll === true) {
    // Where the second step is required, it is set up before the editor opens (standalone.md §10.3).
    notes.push('このサイトでは、ログインに 2 段階認証が必須です。次の画面で、スマートフォンの認証アプリを設定してください。');
    $('done-next').href = 'account.html#second-factor';
    $('done-next').textContent = '2 段階認証を設定する';
  } else if ((await call('/settings')).firstTime === true) {
    // The kind of site and its name are chosen next, when settings.php left them to the screen (site-settings.md §5).
    // (With the second step required, the editor sends there once it is set up.)
    notes.push('次に、サイトの形（ホームページ・ブログ）と名前を決めます。');
    $('done-next').href = 'settings.html';
    $('done-next').textContent = 'サイトの形と名前を決める';
  }
  $('done-notes').replaceChildren(...notes.map((text) => Object.assign(document.createElement('li'), { textContent: text })));
  $('done').hidden = false;
  status('');
  // Setting up is over once cron has run (requirements R7, operations.md §1): the command, and a
  // check every 20 seconds until the first run is recorded.
  const cron = Object.assign(document.createElement('section'), { className: 'ops-setup' });
  cron.setAttribute('aria-labelledby', 'setup-cron-title');
  cron.append(Object.assign(document.createElement('h2'), { id: 'setup-cron-title', textContent: '最後に：cron を登録する' }));
  $('done').querySelector('a.link')?.before(cron);
  await cronPanel(cron, { untilRun: true });
});
