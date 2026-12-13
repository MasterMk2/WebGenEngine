// Things of the site's data types (docs/design/data.md §5): a list for each type in the list of
// pages (posts.html), and the form that edits one thing (posts.html#e=<id>). A thing is saved,
// published and taken back as a page is, through the same API; its content is checked here by the
// rules the server checks it by (data-core.mjs). The front in front of the server passes only
// index.html and posts.html, so the form is a view of posts.html.

import { asFormReads, checkEntry, decode, decodeTr, encode, entryId, firstMissing, keyExample, maxSideOf, mergeFields, randomKey, readKey, readValue, unknownFields } from './data-core.mjs';
import { base64Of, IMAGE_MAX, imageForUpload, uploadName } from './media.mjs';
import { LANG_NAMES, LANG_WORDS } from './posts-core.mjs';

const $ = (id) => document.getElementById(id);
const SAVE_DELAY = 800;
const INT_MAX = 1_000_000_000;
const length = (s) => [...s].length;
const NO_TITLE = '（タイトルなし）';

/**
 * @param {object} deps from posts.mjs
 * @param {(path: string, body?: object) => Promise<object>} deps.call the API
 * @param {(res: object, fallback: string) => string} deps.said the server's words, or the fallback
 * @param {(text: string, label: string, className: string, run: () => Promise<void>) => HTMLButtonElement} deps.rowButton
 * @param {() => Promise<boolean>} deps.refresh reads the lists again
 * @param {(text: string, kind?: string, action?: object) => void} deps.status the line under the form
 * @param {() => Set<string>} deps.taken the ids in use
 * @param {string[]} [deps.langs] the site's languages, the main one first (i18n.md §6); none for a
 *   site in one language, whose things have no translations
 * @param {object|null} [deps.media] media-library.mjs, to choose a picture uploaded before (media.md);
 *   none where it could not be loaded
 * @param {object|null} [deps.schedules] operations-ui.mjs scheduleInEntries(): 「日時を指定して公開」 for
 *   the thing shown (operations.md §2.3): show(thing or null), draw(), afterPublish(); none where the
 *   screen has none
 * @param {object|null} [deps.reviews] review.mjs entryReview(): a writer's 「公開を依頼」 for the thing
 *   shown and the line about its request (review.md §5): show(thing or null), saved(), published(),
 *   refused(res); none where review.mjs could not be loaded
 */
export function createEntries(types, deps) {
  const byId = new Map(types.map((t) => [t.id, t]));
  // The languages a thing's translated fields are written in besides the main one.
  const others = (deps.langs ?? []).slice(1);
  const translated = (type) => (others.length > 0 ? type.fields.filter((f) => f.translate === true) : []);
  const typeOf = (id) => {
    const m = /^data-([a-z][a-z0-9]{0,15})-(.+)$/.exec(id);
    const type = m ? byId.get(m[1]) : undefined;
    return type && entryId(type.id, m[2]) === id ? { type, key: m[2] } : null;
  };

  // ---------------------------------------------------------------- the lists

  // Each type's part of the list is made once. Drawing the lists again (after any change, and as
  // they are read again) replaces its count and its things only: the form for a new thing is never
  // made again, so what is being typed into it stays, and so does the keyboard's place in it.
  const sections = new Map();

  function renderLists(entries) {
    const box = $('types');
    box.hidden = false;
    for (const type of types) {
      if (!sections.has(type.id)) {
        sections.set(type.id, typeSection(type));
        box.append(sections.get(type.id).section);
      }
      fillSection(sections.get(type.id), type, entries.filter((e) => e.type === type.id));
    }
  }

  function typeSection(type) {
    const section = document.createElement('section');
    section.className = 'type-section';
    section.setAttribute('aria-labelledby', `type-${type.id}-title`);
    const heading = document.createElement('h2');
    heading.id = `type-${type.id}-title`;
    const list = document.createElement('ul');
    list.className = 'post-list';
    const hint = document.createElement('p');
    hint.className = 'posts-hint';
    hint.textContent = `データは 1 件ずつ公開します。公開した${type.label}は、「データ一覧」を置いたページに表示されます。下書きは「削除」でゴミ箱に移せます。公開中のものは、「非公開にする」で下書きにしてから削除します。`;
    const { form, showKey } = newForm(type);
    section.append(heading, form, list, hint);
    return { section, heading, list, showKey };
  }

  function fillSection({ heading, list, showKey }, type, entries) {
    // The names in use may have changed: the example and what is being typed are read again.
    showKey();
    heading.textContent = `${type.label}（${entries.length} 件）`;
    list.replaceChildren();
    if (entries.length === 0) {
      const li = document.createElement('li');
      li.className = 'empty';
      li.textContent = `まだ${type.label}はありません。上で${titleField(type).label}を入力して追加してください。`;
      list.append(li);
    }
    for (const e of entries) list.append(entryRow(type, e));
  }

  function entryRow(type, e) {
    const li = document.createElement('li');
    const a = document.createElement('a');
    a.href = `#e=${e.id}`;
    a.textContent = e.title || NO_TITLE;
    const side = document.createElement('span');
    side.className = 'post-side';
    const key = document.createElement('code');
    key.className = 'post-path';
    key.textContent = `#${e.key}`;
    const meta = document.createElement('span');
    meta.className = 'post-meta';
    meta.textContent = e.published ? '公開中' : '下書き';
    side.append(key, meta);
    // A translated field written in the main language and not in another (i18n.md §6), in words.
    for (const lang of others) {
      if (!Array.isArray(e.untranslated) || !e.untranslated.includes(lang)) continue;
      const mark = document.createElement('span');
      mark.className = 'post-stale';
      mark.textContent = missingWords(lang);
      side.append(mark);
    }
    const name = e.title || NO_TITLE;
    if (!e.published) side.append(deps.rowButton('削除', `「${name}」を削除`, 'danger needs-publish', () => remove(type, e)));
    else side.append(deps.rowButton('非公開にする', `「${name}」を非公開にする`, 'needs-publish', () => unpublish(type, e)));
    li.append(a, side);
    if (e.published) li.classList.add('live');
    return li;
  }

  const titleField = (type) => type.fields.find((f) => f.name === type.title);

  // A new thing: its title, and the name it is found by on the page (its anchor), or four hex digits.
  // The line under the form says, as the name is typed, what it will be or what is wrong with it
  // (data.md §5); its example is made from the type, so it fits every type of every site.
  function newForm(type) {
    const form = document.createElement('form');
    form.className = 'new-post new-entry';
    const tf = titleField(type);
    const row = document.createElement('div');
    row.className = 'new-post-row';
    const titleId = `new-${type.id}-title`;
    const keyId = `new-${type.id}-key`;
    const hintId = `new-${type.id}-hint`;
    row.append(label(titleId, tf.label), input(titleId, 'text'), label(keyId, 'ページ内リンク名（任意）'));
    const keyInput = input(keyId, 'text');
    keyInput.spellcheck = false;
    keyInput.autocapitalize = 'off';
    keyInput.setAttribute('aria-describedby', hintId);
    const add = document.createElement('button');
    add.type = 'submit';
    add.className = 'primary';
    add.textContent = '追加';
    row.append(keyInput, add);
    const hint = document.createElement('p');
    hint.className = 'posts-hint address-check';
    hint.id = hintId;
    hint.setAttribute('aria-live', 'polite');
    form.append(row, hint);
    const showKey = () => {
      const taken = deps.taken();
      const example = keyExample(type.id, taken);
      keyInput.placeholder = `例: ${example}`;
      const { key, problem } = readKey(type.id, keyInput.value, taken);
      hint.classList.toggle('problem', problem !== null);
      keyInput.setAttribute('aria-invalid', String(problem !== null));
      if (problem !== null) hint.textContent = problem;
      else if (key !== null) hint.textContent = `ページ内では「#${key}」でこのデータを指します。あとから変更できません。`;
      else hint.textContent = 'ページ内でこのデータへリンクするときの名前（アドレスの「#」のあとの部分）です。英小文字・数字・ハイフンで入力します。空欄のときは自動で付けます。あとから変更できません。';
    };
    keyInput.addEventListener('input', showKey);
    showKey();
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      add.disabled = true;
      try {
        await create(type, $(titleId).value, keyInput.value, keyInput);
      } finally {
        add.disabled = false;
        showKey();
      }
    });
    return { form, showKey };
  }

  async function create(type, titleText, keyText, keyInput) {
    const title = String(titleText ?? '').trim();
    const tf = titleField(type);
    const read = readKey(type.id, keyText, deps.taken());
    const key = read.problem === null && read.key === null ? randomKey() : read.key;
    if (title === '') {
      deps.status(`${tf.label}を入力してください。`, 'error');
      return;
    }
    if (read.problem !== null) {
      deps.status(`ページ内リンク名：${read.problem}`, 'error');
      keyInput.focus();
      return;
    }
    const id = entryId(type.id, key);
    const source = encode(type, { [type.title]: title });
    const problem = checkEntry(type, source);
    if (problem) {
      deps.status(`${tf.label}は 1 行、${tf.max} 文字以内にしてください。`, 'error');
      return;
    }
    if (deps.taken().has(id)) {
      deps.status(`「${key}」はすでに使われています（ゴミ箱のデータを含む）。別のページ内リンク名にしてください。`, 'error');
      keyInput.focus();
      return;
    }
    const res = await deps.call(`/pages/${id}/load`, { initialSource: source, create: true });
    if (!res.ok) {
      deps.status(res.reason === 'exists' ? `「${key}」はすでに使われています（ゴミ箱のデータを含む）。別のページ内リンク名にしてください。` : deps.said(res, '作成できませんでした。もう一度押してください。'), 'error');
      return;
    }
    // Made: the form is kept across the lists' redrawing, so it is emptied here for the next one.
    $(`new-${type.id}-title`).value = '';
    keyInput.value = '';
    location.hash = `#e=${id}`;
  }

  // Deleting can be undone from the list of deleted things, so it asks nothing first.
  async function remove(type, e) {
    const name = e.title || NO_TITLE;
    const res = await deps.call(`/pages/${e.id}/delete`, {});
    await deps.refresh();
    if (res.ok) deps.status(`「${name}」を削除しました。`, '', { label: '元に戻す', run: () => restore(e) });
    else deps.status(res.reason === 'published' ? `公開中の${type.label}は削除できません。「非公開にする」を押してから削除してください。` : deps.said(res, '削除できませんでした。もう一度押してください。'), 'error');
  }

  async function restore(e) {
    const res = await deps.call(`/pages/${e.id}/restore`, {});
    await deps.refresh();
    deps.status(res.ok ? `「${e.title || NO_TITLE}」を復元しました。下書きとして一覧にあります。` : deps.said(res, '復元できませんでした。もう一度押してください。'), res.ok ? '' : 'error');
  }

  // It leaves the pages at once, so it asks first. The draft stays.
  async function unpublish(type, e) {
    const name = e.title || NO_TITLE;
    if (!window.confirm(`「${name}」を非公開にしますか？\nページの${type.label}一覧に表示されなくなります。内容は下書きに残り、もう一度公開すれば元に戻ります。`)) return false;
    const versions = await deps.call(`/pages/${e.id}/versions`);
    const live = versions.ok ? versions.versions.find((v) => v.live) : undefined;
    if (!live) {
      await deps.refresh();
      deps.status(versions.ok ? 'すでに公開されていません。' : deps.said(versions, '非公開にできませんでした。もう一度押してください。'), versions.ok ? '' : 'error');
      return false;
    }
    const res = await deps.call(`/pages/${e.id}/undo-publish`, { versionId: live.id, unpublish: true });
    await deps.refresh();
    if (res.ok) deps.status(`「${name}」を非公開にしました。下書きとして一覧にあります。`);
    else deps.status(res.reason === 'not-live' ? 'ほかの人が公開し直したため、非公開にできませんでした。もう一度押してください。' : deps.said(res, '非公開にできませんでした。もう一度押してください。'), 'error');
    return res.ok;
  }

  // ---------------------------------------------------------------- the form of one thing

  const form = {
    id: null,
    type: null,
    key: null,
    revision: 0,
    live: false,
    changed: false,
    timer: null,
    // The save running now, so the next waits for it (and publishing waits for both).
    chain: Promise.resolve(),
    savedSource: null,
    // The list's own title, given back when the form closes.
    listTitle: null,
    // The things a ref may point to (GET /api/pages' entries), or null when they could not be read.
    targets: [],
    // Whether the form holds the thing `id` as read: only then is anything of it saved or published.
    ready: false,
    // Whether this form has saved the thing: what the save line says when nothing waits.
    savedHere: false,
  };
  // Counts the opening of things: a thing read after another was opened leaves the form alone.
  let opening = 0;

  // The line under the form, with a button when there is something to do next (予約を取り消す).
  function entryStatus(text, kind = '', action = null) {
    const el = $('entry-status');
    el.textContent = text;
    el.className = `posts-status ${kind}`;
    if (action) {
      const button = document.createElement('button');
      button.type = 'button';
      button.textContent = action.label;
      button.addEventListener('click', action.run, { once: true });
      el.append(' ', button);
    }
  }

  function saveState(text, kind = '') {
    const el = $('entry-save');
    el.textContent = text;
    el.className = `save-state ${kind}`;
  }

  function showState() {
    $('entry-state').textContent = !form.live ? '下書き（まだ公開していません）' : form.changed ? '公開中（変更はまだ公開していません）' : '公開中';
    $('entry-state').classList.toggle('live', form.live);
    $('entry-unpublish').hidden = !form.live;
    $('entry-publish').textContent = form.live ? '変更を公開' : '公開';
    $('entry-publish').disabled = form.live && !form.changed;
  }

  async function open(id) {
    const ticket = ++opening;
    const of = typeOf(id);
    // A change of the last thing not saved yet goes to that thing first: another thing may be opened
    // from the address with no list between (close() does the same on the way to the list).
    await flushAll(ticket);
    if (ticket !== opening) return;
    // Until this thing is read, the form holds nothing of it nor of the last one: no fields to write
    // in, no buttons, no version to save by. (It used to show the last thing's fields, and what was
    // written there was sent to this thing with the last one's content and version.)
    clearTimeout(form.timer);
    Object.assign(form, { id: null, ready: false, timer: null, revision: 0, savedSource: null, live: false, changed: false, savedHere: false });
    deps.schedules?.show(null);
    deps.reviews?.show(null);
    form.listTitle ??= document.title;
    $('posts').hidden = true;
    $('entry').hidden = false;
    $('entry-fields').replaceChildren();
    $('entry-actions').hidden = true;
    $('entry-key').textContent = '';
    entryStatus('');
    saveState('');
    if (!of) {
      $('entry-title').textContent = 'データが見つかりません';
      entryStatus('このデータは見つかりません。一覧から開き直してください。', 'error');
      return;
    }
    $('entry-title').textContent = of.type.label;
    entryStatus('読み込んでいます…');
    // Read as it is: without "create" the server makes nothing, so the content given is never kept.
    const res = await deps.call(`/pages/${id}/load`, { initialSource: encode(of.type, {}) });
    if (ticket !== opening) return;
    if (!res.ok) {
      const why = {
        deleted: 'このデータは削除されています。一覧の「ゴミ箱」から復元できます。',
        'not-loaded': 'このデータは見つかりません。一覧から開き直してください。',
      }[res.reason];
      entryStatus(why ?? deps.said(res, '読み込めませんでした。開き直してください。'), 'error');
      return;
    }
    // What its refs may point to, as they are now (another person may have just added one).
    let targets = [];
    if (of.type.fields.some((f) => f.type === 'ref')) {
      const listed = await deps.call('/pages');
      if (ticket !== opening) return;
      targets = listed.ok && Array.isArray(listed.entries) ? listed.entries : null;
    }
    Object.assign(form, { id, type: of.type, key: of.key, targets, revision: res.draft.revision, savedSource: res.draft.source, live: res.published !== null, changed: res.unpublishedChanges });
    fill(decode(res.draft.source) ?? {}, decodeTr(res.draft.source));
    form.ready = true;
    entryStatus('');
    $('entry-actions').hidden = false;
    showState();
    document.title = `${of.type.label}：${titleNow()} – WebGenEngine`;
    // Publishing at a set time (operations.md §2.3), as the editor's: the draft saved, at its revision.
    deps.schedules?.show({ id, revision: () => form.revision, ready: () => scheduleReady(id), status: entryStatus });
    // A writer's request to publish it (review.md §5): asked for as saved, with the fields 「公開」 needs.
    deps.reviews?.show({ id, source: () => form.savedSource, ready: () => askReady(id), status: entryStatus, missing: (name) => missingField(name, '依頼') });
  }

  // Before a request to publish is sent: what is written saved, and checked as 「公開」 checks it, its
  // required fields too (the server checks them again, review.md §4.7). The draft's revision, or null
  // when it may not be asked for, said under the form; a required field empty is only named ({ missing }):
  // the request's window is still open, so a field behind it cannot take the focus, and the window has it
  // said and focused once closed (missing()), as when the server finds it empty.
  async function askReady(id) {
    await flush();
    if (!form.ready || form.id !== id) return null;
    const source = check();
    if (source === null) {
      entryStatus('修正するまで依頼できません。赤字の欄を修正してください。', 'error');
      return null;
    }
    // Compared by what the form shows, as before scheduling: the version asked for is what is seen.
    if (source !== form.savedSource && source !== asFormReads(form.type, form.savedSource, others)) {
      entryStatus('保存できていないため、依頼できません。しばらくしてから、もう一度押してください。', 'error');
      return null;
    }
    const missing = firstMissing(form.type, form.savedSource);
    if (missing !== null) return { missing };
    return form.revision;
  }

  // Before 「日時を指定して公開」 sends: what is written saved, and checked as 「公開」 checks it. Null
  // when it may be scheduled, else why not (said in the dialog).
  async function scheduleReady(id) {
    await flush();
    if (!form.ready || form.id !== id) return '開いている内容が変わったため、予約しませんでした。';
    const source = check();
    if (source === null) return '修正するまで予約できません。赤字の欄を修正してください。';
    // Compared by what the form shows: one made through the API may be written otherwise than the form
    // writes it, and is scheduled as it is saved (「公開」 does not compare them at all).
    if (source !== form.savedSource && source !== asFormReads(form.type, form.savedSource, others)) return '保存できていないため、予約できません。しばらくしてから、もう一度押してください。';
    const missing = firstMissing(form.type, form.savedSource);
    if (missing !== null) {
      const field = form.type.fields.find((f) => f.name === missing);
      return `「${field?.label ?? missing}」を入力してから予約してください。下書きは保存されています。`;
    }
    return null;
  }

  const titleNow = () => {
    const v = valueOf(form.type.fields.find((f) => f.name === form.type.title));
    return typeof v === 'string' && v !== '' ? v : NO_TITLE;
  };

  // `tr` is the thing's translations by language (i18n.md §6), each under its field.
  function fill(values, tr = {}) {
    const box = $('entry-fields');
    box.replaceChildren();
    $('entry-title').textContent = `${form.type.label}：${values[form.type.title] || NO_TITLE}`;
    $('entry-key').textContent = `#${form.key}`;
    if (translated(form.type).length > 0) {
      const note = document.createElement('p');
      note.className = 'posts-hint';
      const main = LANG_WORDS[deps.langs[0]] ?? deps.langs[0];
      note.textContent = others.map((l) => `「${LANG_NAMES[l] ?? l}」の欄は${LANG_WORDS[l] ?? l}のページに表示されます。`).join('') + `空欄のときは${main}の内容が表示されます。`;
      box.append(note);
    }
    // Values of fields the type no longer has (site-settings.md §6.2.2): named, never shown; nothing is sent.
    const unknown = unknownFields(form.type, form.savedSource ?? '');
    if (unknown.length > 0) {
      const note = document.createElement('p');
      note.className = 'posts-hint entry-unknown';
      note.textContent = `今のデータの種類に無い項目の値があります（${unknown.join('、')}）。保存すると、この値は下書きから外れます。公開中の版と履歴には残るので、データの種類を元に戻せば使えます。`;
      box.append(note);
    }
    for (const field of form.type.fields) box.append(fieldRow(field, values[field.name], tr));
    for (const field of form.type.fields) if (field.type === 'ref') showTarget(field);
  }

  const fieldId = (field) => `f-${field.name}`;
  const trId = (field, lang) => `f-${field.name}-tr-${lang}`;

  function fieldRow(field, value, tr = {}) {
    const row = document.createElement('div');
    row.className = 'entry-field';
    const id = fieldId(field);
    const l = field.type === 'image' ? groupLabel(`${id}-label`, field.label) : label(id, field.label);
    if (field.required || field.name === form.type.title) {
      const req = document.createElement('span');
      req.className = 'entry-required';
      req.textContent = '公開に必須';
      l.append(' ', req);
    }
    row.append(l);
    const described = [];
    let control;
    if (field.type === 'image') {
      control = imageControl(field, typeof value === 'string' ? value : '');
      control.setAttribute('role', 'group');
      control.setAttribute('aria-labelledby', `${id}-label`);
    } else if (field.type === 'choice') {
      control = document.createElement('select');
      control.id = id;
      const none = document.createElement('option');
      none.value = '';
      none.textContent = '（選ばない）';
      control.append(none);
      for (const v of field.values) {
        const o = document.createElement('option');
        o.value = v;
        o.textContent = v;
        control.append(o);
      }
      control.value = typeof value === 'string' ? value : '';
      control.addEventListener('change', changed);
    } else if (field.type === 'ref') {
      control = refControl(field, typeof value === 'string' ? value : '');
    } else {
      control = field.type === 'longtext' ? document.createElement('textarea') : input(id, 'text');
      control.id = id;
      if (field.type === 'longtext') control.rows = 4;
      if (field.type === 'url' || field.type === 'int') control.spellcheck = false;
      if (field.type === 'url') control.inputMode = 'url';
      if (field.type === 'int') control.inputMode = 'numeric';
      control.value = value === undefined || value === null ? '' : String(value);
      control.addEventListener('input', changed);
    }
    row.append(control);
    if (field.hint) {
      const hint = document.createElement('p');
      hint.className = 'posts-hint';
      hint.id = `${id}-hint`;
      hint.textContent = field.hint;
      described.push(hint.id);
      row.append(hint);
    }
    // What the thing chosen is: a draft, or not there (filled in by showTarget).
    if (field.type === 'ref') {
      const note = document.createElement('p');
      note.className = 'posts-hint';
      note.id = `${id}-target`;
      note.hidden = true;
      described.push(note.id);
      row.append(note);
    }
    if (field.type === 'text' || field.type === 'longtext') {
      const count = document.createElement('p');
      count.className = 'entry-count';
      count.id = `${id}-count`;
      row.append(count);
    }
    const problem = document.createElement('p');
    problem.className = 'entry-problem';
    problem.id = `${id}-problem`;
    problem.hidden = true;
    described.push(problem.id);
    row.append(problem);
    const target = field.type === 'image' ? row.querySelector('button') : control;
    target?.setAttribute('aria-describedby', described.join(' '));
    showCount(field);
    if (field.translate === true) for (const lang of others) row.append(trRow(field, lang, tr[lang]?.[field.name]));
    return row;
  }

  // A translated field's value in another language, under the field (i18n.md §6): written as the
  // field is, with its own count and problem. Its name says the field's (the label shows only the
  // language), so each is told from the others by a screen reader.
  function trRow(field, lang, value) {
    const box = document.createElement('div');
    box.className = 'entry-tr';
    const id = trId(field, lang);
    const name = LANG_NAMES[lang] ?? lang;
    const control = field.type === 'longtext' ? document.createElement('textarea') : input(id, 'text');
    control.id = id;
    control.lang = lang;
    if (field.type === 'longtext') control.rows = 4;
    control.value = typeof value === 'string' ? value : '';
    control.setAttribute('aria-label', `${field.label}（${name}）`);
    control.setAttribute('aria-describedby', `${id}-count ${id}-problem`);
    control.addEventListener('input', changed);
    const count = document.createElement('p');
    count.className = 'entry-count';
    count.id = `${id}-count`;
    const problem = document.createElement('p');
    problem.className = 'entry-problem';
    problem.id = `${id}-problem`;
    problem.hidden = true;
    const l = label(id, name);
    l.lang = lang;
    box.append(l, control, count, problem);
    return box;
  }

  const typeLabel = (id) => byId.get(id)?.label ?? id;
  // The things a ref may point to: none while the plugin type it points to is not on the site
  // ("absent", data.md §9.15), never those of another type of the same id.
  const targetsOf = (field) => (field.absent === true ? [] : (form.targets ?? []).filter((e) => e.type === field.to));

  // A ref (data.md §9.1): one of the things of the type it points to, by its title (with its name
  // when two have the same title), a draft marked so; or none. A name that is not among them (one
  // deleted, or never made) stays chosen, so that opening and saving the form never drops it.
  function refControl(field, value) {
    const select = document.createElement('select');
    select.id = fieldId(field);
    select.append(new Option('（選ばない）', ''));
    const things = targetsOf(field);
    const titles = things.map((e) => e.title || NO_TITLE);
    const twice = new Set(titles.filter((t, i) => titles.indexOf(t) !== i));
    things.forEach((e, i) => {
      select.append(new Option(`${titles[i]}${twice.has(titles[i]) ? ` #${e.key}` : ''}${e.published ? '' : '（下書き）'}`, e.key));
    });
    if (value !== '' && !things.some((e) => e.key === value)) {
      select.append(new Option(form.targets === null || field.absent === true ? `#${value}` : `#${value}（見つかりません）`, value));
    }
    select.value = value;
    select.addEventListener('change', () => {
      showTarget(field);
      changed();
    });
    return select;
  }

  // Under a ref: why what it points to is not linked on the site yet, or how to have one to choose.
  function showTarget(field) {
    const el = $(`${fieldId(field)}-target`);
    if (!el) return;
    const label = typeLabel(field.to);
    const key = valueOf(field);
    const thing = targetsOf(field).find((e) => e.key === key);
    let words = '';
    if (field.absent === true) words = `参照先のデータの種類（${field.to}）は、プラグイン「${field.plugin ?? ''}」が無効か、サイトにないため、今は選べません。選んだ値は残りますが、公開ページには表示されません。`;
    else if (form.targets === null) words = `${label}の一覧を読み込めませんでした。開き直すと選択できます。`;
    else if (key !== '' && !thing) words = `この${label}（#${key}）は見つかりません。削除されたか、まだ作成されていません。公開ページではリンクになりません。`;
    else if (thing && !thing.published) words = `「${thing.title || NO_TITLE}」はまだ下書きです。公開するまで、公開ページではリンクになりません。`;
    else if (!form.targets.some((e) => e.type === field.to)) words = `まだ${label}がありません。一覧の「${label}」で追加してから選んでください。`;
    el.textContent = words;
    el.hidden = words === '';
  }

  // A picture: shown, chosen (made smaller and sent first, to the field's own longer side) or taken off.
  function imageControl(field, value) {
    const wrap = document.createElement('div');
    wrap.className = 'entry-image';
    wrap.dataset.value = value;
    const img = document.createElement('img');
    img.alt = '';
    img.hidden = value === '';
    if (value) img.src = value;
    const file = document.createElement('input');
    file.type = 'file';
    file.accept = 'image/jpeg,image/png,image/webp,image/gif';
    file.hidden = true;
    const choose = document.createElement('button');
    choose.type = 'button';
    choose.id = fieldId(field);
    choose.textContent = value ? '画像を変更…' : '画像を選択…';
    const clear = document.createElement('button');
    clear.type = 'button';
    clear.textContent = '削除';
    clear.hidden = value === '';
    const set = (v) => {
      wrap.dataset.value = v;
      img.hidden = v === '';
      if (v) img.src = v;
      else img.removeAttribute('src');
      choose.textContent = v ? '画像を変更…' : '画像を選択…';
      clear.hidden = v === '';
      changed();
    };
    choose.addEventListener('click', () => file.click());
    clear.addEventListener('click', () => set(''));
    file.addEventListener('change', async () => {
      const picked = file.files?.[0];
      file.value = '';
      if (!picked) return;
      entryStatus('画像をアップロードしています…');
      let blob;
      try {
        blob = await imageForUpload(picked, maxSideOf(field));
      } catch {
        entryStatus('この画像は使えません。JPEG・PNG・WebP・GIF の画像を選んでください。', 'error');
        return;
      }
      if (blob.size > IMAGE_MAX) {
        entryStatus('画像が大きすぎます（2.5MB まで）。小さくしてから選んでください。', 'error');
        return;
      }
      const res = await deps.call('/media', { data: await base64Of(blob), name: uploadName(picked) });
      if (!res.ok) {
        const why = { 'not-image': 'この画像は使えません。JPEG・PNG・WebP・GIF の画像を選んでください。', 'too-large': '画像が大きすぎます（2.5MB まで）。', 'too-many-pixels': '画像の縦横が大きすぎます（4,000 万画素、1 辺 20,000px まで）。小さくしてから選んでください。' }[res.reason];
        entryStatus(deps.said(res, why ?? '画像をアップロードできませんでした。もう一度選択してください。'), 'error');
        return;
      }
      // Chosen in a form since closed (another thing opened while it was sent): nothing to set.
      if (!wrap.isConnected) return;
      entryStatus('');
      set(res.src);
    });
    const buttons = document.createElement('div');
    buttons.className = 'entry-image-buttons';
    buttons.append(choose);
    // One uploaded before (media.md §4.2), where the list's module could be loaded.
    if (deps.media) {
      const pick = document.createElement('button');
      pick.type = 'button';
      pick.textContent = 'メディアから選択…';
      pick.addEventListener('click', async () => {
        const chosen = await deps.media.chooseMedia({ kind: 'image', current: wrap.dataset.value ?? '', maxSide: maxSideOf(field), opener: pick });
        if (chosen && wrap.isConnected) set(chosen.src);
      });
      buttons.append(pick);
    }
    buttons.append(clear, file);
    wrap.append(img, buttons);
    return wrap;
  }

  // The value in a field's control: "" for empty, a number for an int written as one, else the
  // text as written (an int that is not one stays a string, which the check refuses).
  // With `lang`, the field's value in that language (a translated field's, i18n.md §6).
  function valueOf(field, lang = null) {
    const el = $(lang === null ? fieldId(field) : trId(field, lang));
    if (!el) return '';
    if (field.type === 'image') return el.closest('.entry-image').dataset.value ?? '';
    // As data-core reads a saved thing back for the comparison before scheduling (asFormReads).
    return readValue(field, el.value);
  }

  function values() {
    return Object.fromEntries(form.type.fields.map((f) => [f.name, valueOf(f)]));
  }

  // The translations in the form, by language: { en: { name: "…" } }.
  function trValues() {
    const fields = translated(form.type);
    return Object.fromEntries(others.map((lang) => [lang, Object.fromEntries(fields.map((f) => [f.name, valueOf(f, lang)]))]));
  }

  // Why a field's value is refused, in words for the person writing it.
  function problemWith(field, value) {
    if (value === '') return '';
    if (field.type === 'int') {
      if (typeof value !== 'number') return '整数で入力してください（例: 3）。';
      return Math.abs(value) <= INT_MAX ? '' : '-1000000000〜1000000000 の整数にしてください。';
    }
    if ((field.type === 'text' || field.type === 'longtext') && length(value) > field.max) return `${field.max} 文字以内にしてください（現在 ${length(value)} 文字）。`;
    if (field.type === 'text' && /[\n\r\t]/.test(value)) return '1 行で入力してください。';
    if (field.type === 'url') return '「https://」か「http://」で始まる URL、または「/」で始まるサイト内の場所を入力してください（空白は使えません）。';
    return '使えない文字が入っています。';
  }

  function showCount(field, lang = null) {
    const el = $(`${lang === null ? fieldId(field) : trId(field, lang)}-count`);
    if (!el) return;
    const v = valueOf(field, lang);
    el.textContent = `${length(String(v))} / ${field.max} 文字`;
    el.classList.toggle('over', length(String(v)) > field.max);
  }

  // A field's problem under it (problem: as checkEntry gives it; the field's own name, or
  // tr.<lang>.<name> for its value in another language).
  function showProblem(field, lang, problem, value) {
    const id = lang === null ? fieldId(field) : trId(field, lang);
    const el = $(`${id}-problem`);
    const words = problem?.field === (lang === null ? field.name : `tr.${lang}.${field.name}`) ? problemWith(field, value) || '使えない値です。' : '';
    el.textContent = words;
    el.hidden = words === '';
    $(id)?.setAttribute('aria-invalid', words === '' ? 'false' : 'true');
    showCount(field, lang);
  }

  // Shows each field's problem; true when the content may be saved.
  function check() {
    const v = values();
    const t = trValues();
    const source = encode(form.type, v, t);
    const problem = checkEntry(form.type, source, others);
    for (const field of form.type.fields) {
      showProblem(field, null, problem, v[field.name]);
      if (field.translate === true) for (const lang of others) showProblem(field, lang, problem, t[lang][field.name]);
    }
    return problem === null ? source : null;
  }

  function changed() {
    if (!form.ready) return;
    clearTimeout(form.timer);
    $('entry-title').textContent = `${form.type.label}：${titleNow()}`;
    const source = check();
    if (source === null) {
      saveState('修正するまで保存されません', 'error');
      return;
    }
    // Back to what is saved: nothing waits, and what was said of the change is over.
    if (source === form.savedSource) {
      form.timer = null;
      saveState(...savedLine());
      return;
    }
    saveState('未保存の変更があります');
    form.timer = setTimeout(() => queueSave(), SAVE_DELAY);
  }

  // The save line when what is written is saved: nothing until this form saves.
  const savedLine = () => (form.savedHere ? ['保存しました', 'ok'] : ['', '']);

  function queueSave() {
    clearTimeout(form.timer);
    form.timer = null;
    form.chain = form.chain.then(save);
    return form.chain;
  }

  async function save() {
    if (!form.ready) return true;
    const id = form.id;
    const source = check();
    if (source === null || source === form.savedSource) return true;
    saveState('保存中…');
    const res = await deps.call(`/pages/${id}/draft`, { source, baseRevision: form.revision });
    // The form holds another thing now: this answer is of a thing it no longer shows.
    if (!form.ready || form.id !== id) return res.ok === true;
    if (res.ok) {
      Object.assign(form, { revision: res.revision, savedSource: source, changed: res.unpublishedChanges ?? true });
      form.savedHere = true;
      saveState(...savedLine());
      showState();
      // A schedule of an older revision: its line says the draft has moved on.
      deps.schedules?.draw();
      // So does a request's line, and its button becomes 「依頼し直す」.
      deps.reviews?.saved();
      return true;
    }
    if (res.reason === 'conflict') {
      // Another person saved first. Field by field: what only one of us changed is kept; where we
      // both changed a field differently, theirs is kept and named, so nothing of theirs is lost.
      const { merged, clashes } = mergeFields(form.type, decode(form.savedSource) ?? {}, decode(source) ?? {}, decode(res.draft.source) ?? {});
      // The translations the same way, each language's fields named with the language.
      const mergedTr = {};
      for (const lang of others) {
        const fields = translated(form.type).map((f) => ({ ...f, label: `${f.label}（${LANG_NAMES[lang] ?? lang}）` }));
        const one = mergeFields({ fields }, decodeTr(form.savedSource)[lang] ?? {}, decodeTr(source)[lang] ?? {}, decodeTr(res.draft.source)[lang] ?? {});
        mergedTr[lang] = one.merged;
        clashes.push(...one.clashes);
      }
      Object.assign(form, { revision: res.draft.revision, savedSource: res.draft.source });
      deps.schedules?.draw();
      deps.reviews?.saved();
      fill(merged, mergedTr);
      saveState('');
      entryStatus(clashes.length > 0
        ? `ほかの人が先に同じ欄（${clashes.join('、')}）を編集していたため、その欄はその人の内容にしました。ほかの欄は、あなたの編集内容を残しています。`
        : 'ほかの人が先にこのデータを保存していました。その人の編集とあなたの編集を合わせて保存します。', clashes.length > 0 ? 'error' : '');
      // What is left of ours goes on top of theirs.
      if (check() !== res.draft.source) return save();
      return false;
    }
    saveState(res.reason === 'invalid' ? '保存できない値があります' : '保存できませんでした。入力した内容はこの画面に残っています。しばらくしてから編集すると、もう一度保存します。', 'error');
    return false;
  }

  async function flush() {
    if (form.timer !== null) await queueSave();
    else await form.chain;
  }

  // Before the form leaves its thing: every change of it saved, also those written while a save was
  // on its way (its fields are there until then), unless another thing is opened meanwhile.
  async function flushAll(ticket = opening) {
    if (!form.ready) return;
    let chain;
    do {
      chain = form.chain;
      await flush();
    } while (ticket === opening && (form.timer !== null || form.chain !== chain));
  }

  async function publish() {
    const id = form.id;
    $('entry-publish').disabled = true;
    try {
      await flush();
      if (!form.ready || form.id !== id) return;
      if (check() === null) {
        entryStatus('修正するまで公開できません。赤字の欄を修正してください。', 'error');
        return;
      }
      const missing = firstMissing(form.type, form.savedSource);
      if (missing !== null) {
        missingField(missing);
        return;
      }
      const res = await deps.call(`/pages/${id}/publish`, { revision: form.revision });
      // Another thing opened meanwhile: what is said here is of this one, which the form no longer is.
      if (form.id !== id) return;
      if (res.ok) {
        Object.assign(form, { live: true, changed: false });
        const done = `公開しました。${form.type.label}の一覧を置いたページに表示されます。`;
        entryStatus(done, 'ok');
        // A schedule of this draft or an older one has nothing left to do (operations.md §2.2).
        const note = await deps.schedules?.afterPublish();
        if (note && form.id === id) entryStatus(`${done}${note}。`, 'ok');
        // A request of this thing is answered by publishing it (review.md §4.3).
        if (form.id === id) deps.reviews?.published();
      } else if (res.reason === 'incomplete') {
        missingField(res.field);
      } else if (res.reason === 'stale') {
        await open(form.id);
        entryStatus('ほかの人がこのデータを編集していたため、公開しませんでした。再読み込みした内容を確認して、もう一度押してください。', 'error');
      } else {
        entryStatus(deps.said(res, '公開できませんでした。もう一度押してください。'), 'error');
        // Refused the right to publish (behind a front that lets this person edit only): ask instead.
        deps.reviews?.refused(res);
      }
    } finally {
      showState();
    }
  }

  // A required field empty, named and focused; `doing` is what it stops (公開, or 依頼 of a request).
  function missingField(name, doing = '公開') {
    const field = form.type.fields.find((f) => f.name === name);
    entryStatus(`「${field?.label ?? name}」を入力してから${doing}してください。下書きは保存されています。`, 'error');
    $(fieldId(field ?? { name }))?.focus();
  }

  async function takeBack() {
    const id = form.id;
    await flush();
    if (!form.ready || form.id !== id) return;
    const ok = await unpublish(form.type, { id, title: titleNow() === NO_TITLE ? '' : titleNow() });
    if (ok && form.id === id) {
      form.live = false;
      form.changed = true;
      entryStatus('非公開にしました。ページに表示されなくなりました。内容は下書きに残っています。', 'ok');
      showState();
    }
  }

  $('entry-publish').addEventListener('click', publish);
  $('entry-unpublish').addEventListener('click', takeBack);
  // A save started while the page closes: sent with keepalive so it may finish.
  window.addEventListener('pagehide', () => {
    if (form.timer === null || !form.ready) return;
    const source = check();
    if (source === null || source === form.savedSource) return;
    fetch(`../api/pages/${form.id}/draft`, { method: 'POST', keepalive: true, headers: { 'content-type': 'application/json', 'x-wge-request': '1' }, body: JSON.stringify({ source, baseRevision: form.revision }) }).catch(() => {});
  });

  return {
    renderLists,
    open,
    // Before leaving the form for the list: the last change saved.
    async close() {
      const ticket = ++opening;
      await flushAll(ticket);
      if (ticket !== opening) return;
      Object.assign(form, { id: null, ready: false });
      deps.schedules?.show(null);
      deps.reviews?.show(null);
      if (form.listTitle !== null) document.title = form.listTitle;
      $('entry').hidden = true;
      $('posts').hidden = false;
    },
    typeOf,
  };
}

// The list's mark for a thing not translated into a language: 英訳なし for English.
const missingWords = (lang) => (lang === 'en' ? '英訳なし' : `${LANG_WORDS[lang] ?? lang}訳なし`);

function label(forId, text) {
  const l = document.createElement('label');
  l.htmlFor = forId;
  l.textContent = text;
  return l;
}

// The name of a group of controls (a picture's buttons), drawn as a field's label.
function groupLabel(id, text) {
  const l = document.createElement('span');
  l.id = id;
  l.className = 'entry-label';
  l.textContent = text;
  return l;
}

function input(id, type) {
  const el = document.createElement('input');
  el.id = id;
  el.type = type;
  el.autocomplete = 'off';
  return el;
}
