// A blog's categories and tags (docs/design/taxonomy.md §6.3): each kind made from a short form, and
// listed with its address and how many posts have it; a row is changed in place or deleted. Editors
// and admins change them (the server refuses a writer, who sees the lists only).

import { addressShown, cleanDescription, cleanName, countLabel, parentChoices, termProblem } from './terms-core.mjs';
import { enrollNeeded, goToEnroll, goToLogin, loginNeeded, offerSignIn, showAccount, signedOut } from './session.mjs';

const $ = (id) => document.getElementById(id);
const headers = { 'content-type': 'application/json', 'x-wge-request': '1' };
const KIND = { category: { list: 'cat-list', word: 'カテゴリー' }, tag: { list: 'tag-list', word: 'タグ' } };

// The API's answer, or a refusal in the same form (network, or a page that is not the API's).
async function call(path, body) {
  try {
    const res = await fetch(`../api${path}`, body === undefined ? { cache: 'no-store' } : { method: 'POST', cache: 'no-store', headers, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    if (signedOut(data)) offerSignIn(load);
    return data?.wge === 1 ? data : { ok: false, reason: 'blocked' };
  } catch {
    return { ok: false, reason: 'network' };
  }
}

// `kind`: the kind made, changed or deleted, so that a name taken is said in its words.
const said = (res, fallback, kind) => termProblem(res.reason, kind) ?? (typeof res.message === 'string' && res.message ? res.message : fallback);

function status(text, kind = '') {
  $('status').textContent = text;
  $('status').className = `posts-status ${kind}`;
}

const el = (tag, props = {}, ...children) => {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...children);
  return e;
};

// Where the site is seen (for a link to a page of one), and whether the blog is a site's (blog/).
let siteUrl = null;
let inSite = false;
let lists = { categories: [], tags: [] };

// Both lists, read again after each change (another person may have changed them too).
async function load() {
  const res = await call('/terms');
  if (!res.ok) {
    status(res.reason === 'not-found' ? 'このサイトでは、カテゴリーとタグは使えません（ブログのあるサイトだけで使えます）。' : said(res, 'カテゴリーとタグを読み込めませんでした。再読み込みしてください。'), 'error');
    return false;
  }
  lists = { categories: res.categories, tags: res.tags };
  $('categories').hidden = false;
  $('tags').hidden = false;
  const parent = $('cat-parent');
  const chosen = parent.value;
  parent.replaceChildren(...parentChoices(lists.categories).map((c) => new Option(c.label, c.value)));
  parent.value = [...parent.options].some((o) => o.value === chosen) ? chosen : '';
  draw('category', lists.categories);
  draw('tag', lists.tags);
  return true;
}

function draw(kind, terms) {
  const list = $(KIND[kind].list);
  list.replaceChildren();
  if (terms.length === 0) {
    list.append(el('li', { className: 'empty', textContent: kind === 'category' ? 'カテゴリーはまだありません。上の欄に名前を入力して追加してください。' : 'タグはまだありません。上の欄で追加するか、記事の編集画面で追加してください。' }));
    return;
  }
  for (const t of terms) list.append(row(kind, t));
}

// One row: its name (a category indented under its parent), its address, its count, and its buttons.
function row(kind, t) {
  const li = el('li', { className: 'term-row' });
  li.dataset.id = String(t.id);
  const name = el('span', { className: 'term-name', textContent: t.name });
  // A category under another: the whole row in by its depth, its address and buttons too (editor.css).
  if (kind === 'category' && (t.depth ?? 0) > 0) {
    li.classList.add('term-child');
    li.style.setProperty('--depth', String(Math.min(t.depth, 6)));
  }
  const address = addressShown(t, inSite);
  const where = t.published > 0 && siteUrl
    ? el('a', { className: 'post-path', href: new URL(address.slice(1), siteUrl).href, target: '_blank', rel: 'noopener', textContent: address })
    : el('code', { className: 'post-path', textContent: address });
  if (t.published > 0 && siteUrl) where.title = 'サイトで表示（新しいタブ）';
  const side = el('span', { className: 'post-side' }, where, el('span', { className: 'post-meta', textContent: countLabel(t) }));
  const edit = el('button', { type: 'button', className: 'needs-publish', textContent: '編集' });
  edit.setAttribute('aria-label', `${KIND[kind].word}「${t.name}」を編集`);
  edit.addEventListener('click', () => openEdit(kind, t, li));
  const remove = el('button', { type: 'button', className: 'danger needs-publish', textContent: '削除' });
  remove.setAttribute('aria-label', `${KIND[kind].word}「${t.name}」を削除`);
  remove.addEventListener('click', () => removeTerm(kind, t, remove));
  // Together, so that on a phone they keep a line of their own in every row.
  side.append(el('span', { className: 'term-actions' }, edit, remove));
  li.append(name, side);
  if (t.description) li.append(el('p', { className: 'term-description', textContent: t.description }));
  return li;
}

// The row becomes its form: name, a category's parent, the description. Esc or キャンセル puts it back.
function openEdit(kind, t, li) {
  const id = `edit-${t.id}`;
  const form = el('form', { className: 'term-edit', noValidate: true });
  const name = el('input', { id: `${id}-name`, value: t.name, maxLength: 80, autocomplete: 'off' });
  const description = el('input', { id: `${id}-description`, value: t.description ?? '', maxLength: 300, autocomplete: 'off', placeholder: 'カテゴリー・タグの記事一覧のページに表示されます（任意）' });
  const problem = el('p', { className: 'posts-hint problem', id: `${id}-problem` });
  problem.setAttribute('aria-live', 'polite');
  name.setAttribute('aria-describedby', problem.id);
  form.append(el('label', { htmlFor: name.id, textContent: '名前' }), name);
  let parent = null;
  if (kind === 'category') {
    parent = el('select', { id: `${id}-parent` });
    parent.append(...parentChoices(lists.categories, t.id).map((c) => new Option(c.label, c.value)));
    parent.value = t.parent === null ? '' : String(t.parent);
    form.append(el('label', { htmlFor: parent.id, textContent: '親カテゴリー' }), parent);
  }
  form.append(el('label', { htmlFor: description.id, textContent: '説明' }), description);
  const save = el('button', { type: 'submit', className: 'primary', textContent: '保存' });
  const cancel = el('button', { type: 'button', textContent: 'キャンセル' });
  form.append(el('div', { className: 'term-edit-actions' }, save, cancel), problem);
  const close = () => {
    li.replaceWith(row(kind, t));
    document.querySelector(`li[data-id="${t.id}"] button`)?.focus();
  };
  cancel.addEventListener('click', close);
  form.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      e.preventDefault();
      close();
    }
  });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const n = cleanName(name.value);
    const d = cleanDescription(description.value);
    if (n === null || d === null) {
      problem.textContent = termProblem(n === null ? 'invalid-name' : 'invalid-description');
      (n === null ? name : description).focus();
      return;
    }
    save.disabled = true;
    const res = await call(`/terms/${t.id}`, { name: n, description: d, ...(parent ? { parent: parent.value === '' ? null : Number(parent.value) } : {}) });
    save.disabled = false;
    if (!res.ok) {
      status('');
      problem.textContent = said(res, '保存できませんでした。もう一度押してください。', kind);
      if (res.reason === 'not-found') await load();
      return;
    }
    await load();
    status(t.published > 0 ? `「${n}」を保存しました。公開中のページにも反映されています。` : `「${n}」を保存しました。`, 'ok');
    document.querySelector(`li[data-id="${t.id}"] button`)?.focus();
  });
  li.replaceChildren(form);
  name.focus();
}

// Asks in a window of the page's own, as the other screens do (not the browser's confirm()): what
// changes, then 「削除」 or 「キャンセル」, the latter first under the keyboard. True when 削除 was pressed.
function askDelete(title, lines) {
  return new Promise((resolve) => {
    const d = el('dialog', { className: 'signin-dialog' });
    d.setAttribute('aria-labelledby', 'term-delete-title');
    const yes = el('button', { type: 'button', className: 'danger', textContent: '削除' });
    const no = el('button', { type: 'button', textContent: 'キャンセル' });
    d.append(el('h2', { id: 'term-delete-title', textContent: title }), ...lines.map((l) => el('p', { textContent: l })), el('div', { className: 'signin-buttons' }, yes, no));
    let answer = false;
    yes.addEventListener('click', () => {
      answer = true;
      d.close();
    });
    no.addEventListener('click', () => d.close());
    d.addEventListener('close', () => {
      d.remove();
      resolve(answer);
    });
    document.body.append(d);
    d.showModal();
    no.focus();
  });
}

// Deleting cannot be undone (no trash): it says what changes, and asks first.
async function removeTerm(kind, t, button) {
  const children = kind === 'category' && lists.categories.some((c) => c.parent === t.id);
  const lines = [];
  if (t.posts > 0) lines.push(`記事 ${t.posts} 件に付いている、この${KIND[kind].word}も解除されます。`);
  if (children) lines.push('この下のカテゴリーは、1 つ上の階層に移ります。');
  lines.push('削除は元に戻せません。');
  const sure = await askDelete(`${KIND[kind].word}「${t.name}」を削除しますか？`, lines);
  if (!sure) {
    button.focus();
    return;
  }
  button.disabled = true;
  const res = await call(`/terms/${t.id}/delete`, {});
  await load();
  if (res.ok) status(`${KIND[kind].word}「${t.name}」を削除しました。`, 'ok');
  else status(said(res, '削除できませんでした。もう一度押してください。', kind), 'error');
}

// The forms that make one: the name (and a category's parent); what is wrong is said under it.
function maker(kind, form, input, problem, extra) {
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const name = cleanName(input.value);
    if (name === null) {
      problem.textContent = termProblem('invalid-name');
      input.setAttribute('aria-invalid', 'true');
      input.focus();
      return;
    }
    const button = form.querySelector('button[type="submit"]');
    button.disabled = true;
    const res = await call('/terms', { kind, name, ...extra() });
    button.disabled = false;
    if (!res.ok) {
      status('');
      problem.textContent = said(res, '追加できませんでした。もう一度押してください。', kind);
      input.setAttribute('aria-invalid', 'true');
      input.focus();
      return;
    }
    problem.textContent = '';
    input.removeAttribute('aria-invalid');
    input.value = '';
    await load();
    status(`${KIND[kind].word}「${res.term.name}」を追加しました（アドレス ${addressShown(res.term, inSite)}）。記事に付けて公開すると、サイトに表示されます。`, 'ok');
    input.focus();
  });
  input.addEventListener('input', () => {
    problem.textContent = '';
    input.removeAttribute('aria-invalid');
  });
}

maker('category', $('new-category'), $('cat-name'), $('cat-problem'), () => ($('cat-parent').value === '' ? {} : { parent: Number($('cat-parent').value) }));
maker('tag', $('new-tag'), $('tag-name'), $('tag-problem'), () => ({}));

const ping = await call('/ping');
if (loginNeeded(ping)) await goToLogin();
if (enrollNeeded(ping)) await goToEnroll();
if (ping.ok === false) {
  status(said(ping, 'サーバーに接続できません。しばらくしてから開き直してください。'), 'error');
} else {
  showAccount(ping.account);
  // A writer sees the lists only (.needs-publish): said why, so the missing buttons are not looked for.
  $('read-only').hidden = !(Array.isArray(ping.account?.can) && !ping.account.can.includes('publish'));
  inSite = ping.site === true;
  if (typeof ping.siteUrl === 'string' && /^https?:\/\//.test(ping.siteUrl)) siteUrl = ping.siteUrl.replace(/\/?$/, '/');
  const name = typeof ping.blogTitle === 'string' ? ping.blogTitle : '';
  if (name) document.title = `カテゴリー・タグ – ${name}`;
  await load();
}
