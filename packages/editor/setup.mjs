// The first admin, made from the screen with the passphrase the operator put on the server
// (docs/design/standalone.md §8.4). Before the admin is made, the page fetches WebGenEngine's own
// files where they are in the public folder and goes on only when every one is refused
// (requirements R7: tried from the browser, the way a visitor would).

import { call, said } from './session.mjs';
import { cronPanel } from './operations-ui.mjs';
import { HAND_OVER_KEY, handedPassphrase } from './setup-handoff.mjs';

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
  status('管理者はすでに登録されています。');
  const login = Object.assign(document.createElement('a'), { className: 'link', href: 'login.html', textContent: 'ログイン' });
  $('setup-status').append(' ', login);
} else {
  status(said(state, 'このサーバーでは、画面から管理者を作成できません。'), 'error');
}

$('check-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  status('確認しています…');
  const res = await call('/setup/check', { passphrase: $('setup-passphrase').value });
  if (!res.ok) {
    status(said(res, 'セットアップ用パスフレーズを確認できませんでした。'), 'error');
    $('setup-passphrase').select();
    return;
  }
  // WebGenEngine's files inside the public folder must not reach a browser.
  const open = [];
  for (const path of res.probes ?? []) {
    if (await readable(path)) open.push(path);
  }
  if (open.length > 0) {
    status(`WebGenEngine のフォルダの内容がブラウザから読み取れる状態です（${open.join('、')}）。.htaccess が有効になっていないか、配置場所が誤っています。サーバー管理者が修正するまで、管理者は作成できません。`, 'error');
    return;
  }
  passphrase = $('setup-passphrase').value;
  $('check-form').hidden = true;
  $('admin-form').hidden = false;
  $('probe-note').textContent = (res.probes ?? []).length > 0
    ? `公開フォルダ内の WebGenEngine のファイル（${res.probes.length} 件）がブラウザから読み取れないことを確認しました。`
    : 'WebGenEngine のフォルダは、この編集画面の公開フォルダの外にあります（ほかのサイトの公開フォルダ内に置いた場合は、そちらでも .htaccess で読み取りが禁止されていることをサーバー管理者が確認してください）。';
  status('');
  $('setup-name').focus();
});

$('admin-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  if ($('setup-password').value !== $('setup-again').value) {
    status('パスワードが一致しません。同じパスワードを入力してください。', 'error');
    return;
  }
  const res = await call('/setup', { passphrase, name: $('setup-name').value, password: $('setup-password').value });
  if (!res.ok) {
    status(said(res, '管理者を作成できませんでした。'), 'error');
    return;
  }
  passphrase = '';
  $('admin-form').hidden = true;
  const notes = [`${res.account.name} を管理者として作成し、ログインしました。ほかのユーザーは、画面右上の自分の名前から開く「アカウント」画面で追加できます。`];
  notes.push(res.passphraseRemoved ? 'セットアップ用パスフレーズのファイルを削除しました。このパスフレーズはもう使えません。' : 'セットアップ用パスフレーズはもう使えませんが、ファイルを削除できませんでした。サーバーの first-admin.txt を削除してください。');
  notes.push({
    written: '公開サイトのフォルダの .htaccess に、スクリプトを実行しない設定を書き込みました。',
    kept: '公開サイトのフォルダの .htaccess には、すでに WebGenEngine の設定がありました。',
    skipped: `公開サイトのフォルダにスクリプトがある${(res.siteScripts ?? []).length > 0 ? `（${res.siteScripts.join('、')}）` : ''}ため、それを止めないよう .htaccess に設定を書き込みませんでした。そのフォルダでは今までどおりスクリプトが動きます。書き込むかどうかは、サーバー管理者が settings.php の siteHtaccess で設定します。`,
    off: '設定（siteHtaccess）に従い、公開サイトのフォルダの .htaccess には書き込みませんでした。',
  }[res.siteHtaccess] ?? '公開サイトのフォルダの .htaccess に書き込めませんでした。サーバー管理者が、設置の手順書（README.txt の 6.）に従って設定を追加してください。');
  if (res.enroll === true) {
    // Where the second step is required, it is set up before the editor opens (standalone.md §10.3).
    notes.push('このサイトでは、ログインに 2 段階認証が必須です。次の画面で、スマートフォンの認証アプリを設定してください。');
    $('done-next').href = 'account.html#second-factor';
    $('done-next').textContent = '2 段階認証を設定する';
  } else if ((await call('/settings')).firstTime === true) {
    // The kind of site and its name are chosen next, when settings.php left them to the screen (site-settings.md §5).
    // (With the second step required, the editor sends there once it is set up.)
    notes.push('次に、サイトの種類（ホームページ・ブログ）と名前を設定します。');
    $('done-next').href = 'settings.html';
    $('done-next').textContent = 'サイトの種類と名前を設定';
  }
  $('done-notes').replaceChildren(...notes.map((text) => Object.assign(document.createElement('li'), { textContent: text })));
  $('done').hidden = false;
  status('');
  // Setting up is over once cron has run (requirements R7, operations.md §1): the command, and a
  // check every 20 seconds until the first run is recorded.
  const cron = Object.assign(document.createElement('section'), { className: 'ops-setup' });
  cron.setAttribute('aria-labelledby', 'setup-cron-title');
  cron.append(Object.assign(document.createElement('h2'), { id: 'setup-cron-title', textContent: '最後に：定期実行（cron）を登録' }));
  $('done').querySelector('a.link')?.before(cron);
  if (res.enroll === true) {
    // Until the second step is set up, the server answers nothing else (403 enroll): cron's state and
    // command are read after it, on the admins' page and in the lists' line (operations-ui.mjs).
    cron.append(Object.assign(document.createElement('p'), { className: 'posts-hint', textContent: '2 段階認証を設定したあとに登録します。登録するコマンドは「バックアップと定期実行」の画面に表示されます（登録するまでは、一覧の画面の上にも案内が表示されます）。' }));
    return;
  }
  await cronPanel(cron, { untilRun: true });
});

// The passphrase the installer made, handed over in this tab only and within minutes
// (docs/design/installer.md §10): put in, and on to the check of WebGenEngine's files, as if typed.
let handed = null;
try {
  handed = handedPassphrase(sessionStorage.getItem(HAND_OVER_KEY), Date.now());
  sessionStorage.removeItem(HAND_OVER_KEY);
} catch {
  handed = null;
}
if (handed && !$('check-form').hidden) {
  $('setup-passphrase').value = handed;
  $('check-form').requestSubmit();
}
