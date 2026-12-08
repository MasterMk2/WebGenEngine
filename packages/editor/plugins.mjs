// The site's plugins (docs/design/plugins.md §4): those the operator put on the server and, on its
// own, those that come with WebGenEngine (§9), each with the rights it asks for in WGE's words. An admin turns one on by allowing those rights, and off
// again; turning off loses nothing, so it is not asked twice and can be undone from the line above.

import { changedText, describePlugin, originText } from './plugins-core.mjs';
import { enrollNeeded, goToEnroll, goToLogin, loginNeeded, showAccount } from './session.mjs';

const $ = (id) => document.getElementById(id);
const headers = { 'content-type': 'application/json', 'x-wge-request': '1' };
// Which pages a script is put in (plugins.md §8).
const SCRIPT_ON = { collection: '「データ一覧」のあるページ', nav: '開閉するメニューのあるページ' };

// The API's answer, or a refusal in the same form (network, or a page that is not the API's).
async function call(path, body) {
  try {
    const res = await fetch(`../api${path}`, body === undefined ? { cache: 'no-store' } : { method: 'POST', cache: 'no-store', headers, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    return data?.wge === 1 ? data : { ok: false, reason: 'blocked' };
  } catch {
    return { ok: false, reason: 'network' };
  }
}

const said = (res, fallback) => (typeof res.message === 'string' && res.message ? res.message : fallback);

function status(text, kind = '', action = null) {
  const el = $('status');
  el.replaceChildren(text);
  el.className = `posts-status ${kind}`;
  if (action) {
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = action.label;
    button.addEventListener('click', action.run, { once: true });
    el.append(' ', button);
  }
}

const text = (tag, className, content) => {
  const el = document.createElement(tag);
  if (className) el.className = className;
  el.textContent = content;
  return el;
};

function render(plugins) {
  const list = $('plugin-list');
  list.replaceChildren();
  if (plugins.length === 0) {
    const li = text('li', 'empty', 'プラグインはまだありません。サーバー管理者がサーバーの WGE_DATA/plugins/ にプラグインのフォルダを置くと、ここに表示されます。');
    list.append(li);
    return;
  }
  for (const p of plugins) {
    const d = describePlugin(p);
    const li = document.createElement('li');
    li.className = `plugin plugin-${p.state}`;
    li.dataset.id = p.id;
    const head = document.createElement('div');
    head.className = 'plugin-head';
    head.append(text('h2', 'plugin-name', p.name));
    head.append(text('span', 'plugin-state', d.state));
    li.append(head);
    const about = [p.id, p.version ? `バージョン ${p.version}` : '', originText(p)].filter(Boolean).join('・');
    li.append(text('p', 'plugin-id', about));
    if (p.description) li.append(text('p', 'plugin-description', p.description));
    if (Array.isArray(p.types) && p.types.length > 0) {
      li.append(text('p', 'plugin-adds', `追加するもの: データの種類 ${p.types.map((t) => `「${t.label}」`).join('')}`));
    }
    if (Array.isArray(p.scripts) && p.scripts.length > 0) {
      li.append(text('p', 'plugin-adds', `追加するもの: スクリプト ${p.scripts.map((s) => `${s.file}（${SCRIPT_ON[s.on] ?? s.on}）`).join('、')}`));
    }
    if (Array.isArray(p.permissions) && p.permissions.length > 0) {
      const rights = document.createElement('div');
      rights.className = 'plugin-rights';
      const id = `rights-${p.id}`;
      rights.append(text('h3', '', '必要な権限'));
      const ul = document.createElement('ul');
      ul.id = id;
      for (const r of p.permissions) {
        const item = document.createElement('li');
        item.append(`${r.label} `, text('span', 'plugin-right-id', `（${r.id}）`));
        ul.append(item);
      }
      rights.append(ul);
      li.append(rights);
    }
    if (d.note) li.append(text('p', ['broken', 'clash', 'held'].includes(p.state) || p.sameOrigin === true ? 'plugin-note problem' : 'plugin-note', d.note));
    if (d.action) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = d.action.primary ? 'primary' : '';
      button.textContent = d.action.text;
      // Two plugins may show the same button: its name says whose it is (the words seen come first).
      button.setAttribute('aria-label', `${d.action.text}（${p.name}）`);
      if (d.action.kind === 'enable') button.setAttribute('aria-describedby', `rights-${p.id}`);
      button.addEventListener('click', async () => {
        button.disabled = true;
        await change(p, d.action.kind);
        button.disabled = false;
      });
      const actions = document.createElement('div');
      actions.className = 'plugin-actions';
      actions.append(button);
      li.append(actions);
    }
    list.append(li);
  }
}

// Turns one on with the rights it showed, or off; the list is redrawn from the answer.
async function change(p, kind, undo = false) {
  const rights = (p.permissions ?? []).map((r) => r.id);
  const res = await call(`/plugins/${p.id}/${kind}`, kind === 'enable' ? { permissions: rights } : {});
  if (res.ok) {
    render(res.plugins);
    // The button pressed is drawn again; the one that takes its place keeps the focus.
    document.querySelector(`li[data-id="${p.id}"] .plugin-actions button`)?.focus();
    const back = kind === 'disable' ? 'enable' : 'disable';
    status(changedText(p.name, kind), '', undo ? null : { label: '元に戻す', run: () => change(p, back, true) });
    return;
  }
  if (res.reason === 'permissions') {
    // It asks for other rights than those shown (a new version was put meanwhile): show them first.
    await load();
    status(`「${p.name}」が必要とする権限が変わりました。一覧を再読み込みしたので、権限を確認してからもう一度押してください。`, 'error');
    return;
  }
  if (res.reason === 'clash' || res.reason === 'invalid') {
    await load();
    status(`「${p.name}」は有効にできません。${res.problem?.message ?? ''}`, 'error');
    return;
  }
  status(said(res, kind === 'enable' ? '有効にできませんでした。もう一度押してください。' : '無効にできませんでした。もう一度押してください。'), 'error');
}

async function load() {
  const res = await call('/plugins');
  if (!res.ok) {
    status(said(res, res.reason === 'not-found' ? 'このサイトでは、プラグインを使えません。' : 'プラグイン一覧を読み込めませんでした。開き直してください。'), 'error');
    return false;
  }
  render(res.plugins);
  return true;
}

const ping = await call('/ping');
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === false) {
  status(said(ping, 'サーバーに接続できません。しばらくしてから開き直してください。'), 'error');
} else {
  showAccount(ping.account);
  if (typeof ping.siteName === 'string') {
    $('site-name').textContent = `${ping.siteName} のプラグイン`;
    document.title = `${ping.siteName} – プラグイン`;
  }
  await load();
}
