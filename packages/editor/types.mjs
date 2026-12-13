// An edition's data types (docs/design/editions.md §8.5; data.md §2, §9; i18n.md §6, §13): the kinds of
// things its pages list (出展, 協賛, …), each with its fields and how its list is shown, as a form.
// Every part of the declaration is set here; the ids follow the names until a person types one, and
// are fixed once saved. Whether the declaration is right is asked of the server as the form changes
// (dryRun), with what saving would do to the things, and said on the part of the form it is about.
// Opened from a row of the editions' screen; only those a front lets manage the site get the types.
//
// The form is drawn again only when its shape changes (a button, a choice): a text being typed is put
// into the declaration as it is typed and never drawn over (an input method's text stays), and what
// shows it elsewhere (the list of types, the ids, the names in the lists to choose from) is changed in
// place. The handlers find what they change by its place, read when they run.

import { field, fieldNote, h, newId, status, text } from './admin-dom.mjs';
import { call, callEdition, editionNote, holdWhile, settle, thisEdition } from './edition-page.mjs';
import { MAX_SIDE } from './media-core.mjs';
import { editable, manageRefusal } from './editions-core.mjs';
import {
  addField, addType, addValue, affectedWords, CARD_PLACES, changed, fieldNameTyped, fieldsFor, fieldWords, formOf, KIND_WORDS, KINDS, LIMITS, moveField, moveType, moveValue, otherLangs,
  pageAddress, pageChoices, pagePathOf, placeOf, PLACES, pluginTargets, pointing, readAffected, readTypes, refusalWords, removeField, removeType, removeValue, sameDecl, setCard, setField,
  setKind, setLink, setLogo, setNote, setRefTo, setTypeKey, setValue, setWords, splitAffected, stopAuto, typeIdTyped, typesBody, typeWords,
  dataPagesWords, labelsOf, listsLostWords, readRestoreLook, readTypesHistory, restoreClosing, rulesLostWords, uncheckedWords, restoredWords, restoreQuestion, restoreRefusal, summaryWords, versionChanges,
} from './types-core.mjs';
import { historyLabel, themeUnsavedWords } from './theme-core.mjs';

const $ = (id) => document.getElementById(id);

let edition = null;
// GET …/types as read ({ types, hash, plugins, problem }), and the form.
let loaded = null;
let form = null;
// The site's languages but its main one ({ lang, words }); its pages (undefined while read, null when they cannot be).
let langs = [];
let pages;
// The type shown.
let sel = 0;
let readOnly = false;
let sending = false;
// The last answer of dryRun: for which body, and what it said; and its answer for the declaration read
// (the things that do not fit already, which a change leaves as they are).
let checked = { body: null, state: 'none' };
let already = [];
let checkTimer = null;
let asked = 0;
// The notes of the parts drawn, by key ("t0.f2.values"): { input, note }.
let notes = new Map();
// An address being typed for "ほかのアドレス…", by type (kept while the form is drawn again).
const pageTyped = new Map();
// GET …/types/history as read (site-settings.md §6.2), or null (not read, or a front without the way).
let history = null;
// The version whose putting back is being asked about (its name), or null.
let restoring = null;

const dirty = () => form !== null && changed(form);
holdWhile(dirty);
const type = () => form.decl.types[sel] ?? null;
const OTHER = 'other';

// ------------------------------------------------------------ changing the form

/** The form after a change: drawn again when its shape changed, else what shows the text is changed in place. */
function apply(next, { draw: redraw = true, focus = null } = {}) {
  if (sending || readOnly || next === form) return;
  form = next;
  if (sel >= form.decl.types.length) sel = Math.max(0, form.decl.types.length - 1);
  hideConfirm();
  status($('save-status'), '');
  if (redraw) draw(focus);
  else live();
  askSoon();
}

/** A handler of a text field: the change put into the form as it is typed. */
const typing = (fn) => (event) => apply(fn(event.target.value), { draw: false });

/**
 * The handlers of a text that carries what names it (a choice's value, an id typed): each change made
 * from the form as it was when the field was entered, so that a text passing through another's (the
 * value "屋内" on the way to "屋内2") never leaves what named it behind.
 */
function fromEntry(fn) {
  let was = null;
  return {
    onfocus: () => {
      was = form;
    },
    oninput: (event) => apply(fn(was ?? form, event.target.value), { draw: false }),
    onblur: () => {
      was = null;
    },
  };
}

// ------------------------------------------------------------ drawing

function draw(focus = null) {
  const active = document.activeElement;
  const key = focus ?? active?.dataset?.k ?? null;
  let range = null;
  try {
    if (focus === null && typeof active?.selectionStart === 'number') range = [active.selectionStart, active.selectionEnd];
  } catch {
    range = null;
  }
  const open = new Set([...document.querySelectorAll('details[data-k][open]')].map((d) => d.dataset.k));
  drawNav();
  drawEditor(open);
  buttons();
  showCheck();
  if (key === null) return;
  const el = document.querySelector(`[data-k="${CSS.escape(key)}"]`);
  if (el === null) return;
  el.closest('details')?.setAttribute('open', '');
  if (el !== document.activeElement) el.focus({ preventScroll: focus === null });
  if (range !== null) {
    try {
      el.setSelectionRange(...range);
    } catch {
      // Not a field with a caret.
    }
  }
}

/** What shows a text typed elsewhere: the list of types, the ids that follow the names, the names offered in the lists. */
function live() {
  drawNav();
  const t = type();
  if (t !== null) {
    for (const el of document.querySelectorAll('[data-id-of]')) {
      const [, j] = /^f(\d+)$/.exec(el.dataset.idOf) ?? [];
      el.textContent = j === undefined ? t.id : (t.fields[Number(j)]?.name ?? '');
    }
    for (const el of document.querySelectorAll('[data-field-word]')) {
      const f = t.fields[Number(el.dataset.fieldWord)];
      if (f !== undefined) el.textContent = fieldWords(f);
    }
    for (const el of document.querySelectorAll('[data-type-word]')) {
      const x = form.decl.types[Number(el.dataset.typeWord)];
      if (x !== undefined) el.textContent = typeWords(x);
    }
    for (const el of document.querySelectorAll('[data-value-word]')) {
      const [j, k] = el.dataset.valueWord.split('.').map(Number);
      el.textContent = t.fields[j]?.values?.[k] || '（空の選択肢）';
    }
  }
  buttons();
}

function buttons() {
  const d = dirty();
  // While a save is sent, the form waits (what is typed then would not be what was sent).
  $('editor').inert = sending;
  $('type-list').inert = sending;
  $('undo').hidden = !d;
  // While what saving would do is asked about, the answer is there and the line under it waits.
  const asking = !$('confirm').hidden;
  $('save').disabled = sending || asking;
  $('check').hidden = asking;
  $('undo').disabled = sending;
  $('add-type').disabled = sending || readOnly || form.decl.types.length >= LIMITS.types;
  $('add-type-note').hidden = form.decl.types.length < LIMITS.types;
  $('add-type-note').textContent = `データの種類は ${LIMITS.types} 個までです。`;
}

function drawNav() {
  const problemIn = checked.state === 'problem' ? checked.place.type : null;
  $('type-list').replaceChildren(...form.decl.types.map((t, i) => h('li', {},
    h('button', { type: 'button', class: 'types-item', 'aria-current': i === sel ? 'true' : null, 'data-k': `nav.${i}`, onclick: () => choose(i) },
      h('span', { class: 'types-item-name', text: typeWords(t) }),
      h('span', { class: 'types-item-id', text: t.id }),
      i === problemIn ? text('span', 'types-item-problem', '修正が必要です') : null))));
}

function choose(i, focus = `nav.${i}`) {
  sel = i;
  draw(focus);
}

/** A part of the form: a fieldset with its legend, its hint, and a note for what is wrong with it as a whole. */
function part(key, legend, hint, ...children) {
  const note = h('p', { class: 'posts-hint', text: hint });
  note.dataset.hint = hint;
  notes.set(key, { input: null, note });
  return h('fieldset', { class: 'look-group type-part', disabled: readOnly }, h('legend', { text: legend }), note, ...children);
}

/** A field of the form with its note kept under $key (a problem said there). */
function noted(key, label, input, hint = '') {
  const one = field(label, input, hint);
  notes.set(key, { input, note: one.note });
  return one.el;
}

/** The options of a list of the type's fields that may be put somewhere: by their place (the handler reads the name when it runs). */
function fieldOptions(t, place, chosen, none) {
  return [
    none === null ? null : h('option', { value: '', text: none }),
    ...t.fields.map((f, j) => (PLACES[place].kinds.includes(f.type) ? h('option', { value: String(j), selected: f.name === chosen, 'data-field-word': String(j) }, fieldWords(f)) : null)),
  ].filter(Boolean);
}

const nameAt = (j) => type()?.fields[Number(j)]?.name ?? '';

function drawEditor(open) {
  notes = new Map();
  const box = $('editor');
  const t = type();
  if (t === null) {
    const had = loaded.types !== null && Array.isArray(loaded.types.types) && loaded.types.types.length > 0;
    box.replaceChildren(text('p', 'types-empty', had
      ? 'データの種類をすべて削除しました。保存すると、データ自体は残りますが、ページに表示されなくなります。保存前なら「変更を取り消す」で元に戻せます。'
      : 'データの種類はまだありません。「＋ データの種類を追加」から作成します。'));
    return;
  }
  const i = sel;
  const m = form.marks[i];
  const k = (s) => `t${i}.${s}`;
  const parts = [];

  // ------------------------------------------------ its names
  parts.push(part(k('type'), '名前', '',
    noted(k('label'), 'データの種類の名前', h('input', { value: t.label ?? '', autocomplete: 'off', 'data-k': k('label'), oninput: typing((v) => setTypeKey(form, sel, 'label', v)) }), '例: 出展。ページ一覧と、データの入力画面に表示されます。'),
    ...langs.map(({ lang, words }) => noted(k(`word.${lang}`), `${words}での名前`, h('input', { value: t.i18n?.[lang]?.label ?? '', lang, autocomplete: 'off', 'data-k': k(`word.${lang}`), oninput: typing((v) => setWords(form, sel, ['i18n', lang, 'label'], v)) }), `${words}のページに表示されます。空欄のときは上の名前が表示されます。`)),
    idField(k('id'), '識別名（英字）', t.id, m, 'type', {
      onunlock: () => apply(stopAuto(form, sel), { focus: k('id') }),
      ontype: (was, v) => typeIdTyped(was, sel, v.trim()),
    })));
  notes.set(k('words'), notes.get(k('type')));

  // ------------------------------------------------ its fields
  const fieldList = h('ol', { class: 'type-fields' }, t.fields.map((f, j) => fieldRow(t, f, j)));
  const add = h('button', { type: 'button', 'data-k': k('add-field'), disabled: t.fields.length >= LIMITS.fields, onclick: () => apply(addField(form, sel), { focus: k(`f${t.fields.length}.label`) }) }, '＋ 項目を追加');
  parts.push(part(k('fields'), '項目', 'データの入力画面の入力欄です。上から順に表示されます。', fieldList, h('p', { class: 'edition-tools' }, add),
    t.fields.length >= LIMITS.fields ? text('p', 'posts-hint', `項目は ${LIMITS.fields} 個までです。`) : null));

  // ------------------------------------------------ how its list is shown
  const title = h('select', { 'data-k': k('title'), onchange: (e) => apply(setTypeKey(form, sel, 'title', e.target.value === '' ? null : nameAt(e.target.value))) }, fieldOptions(t, 'title', t.title, '選択してください'));
  parts.push(part(k('list'), '一覧での表示', '',
    noted(k('title'), 'タイトルにする項目', title, 'カード・表・ロゴに表示する名前です。「1 行テキスト」の項目から選びます。'),
    ordered(k('sort'), '並び順', t, 'sort', t.sort ?? [], (list) => setTypeKey(form, sel, 'sort', list.length > 0 ? list : null),
      `上の項目から優先して並べます（${PLACES.sort.max} つまで）。選択肢は選択肢の順、整数は数の順、テキストは文字の順です。指定しないとタイトルの順です。`),
    pagePicker(t, k)));
  notes.set(k('words'), notes.get(k('type')));

  // ------------------------------------------------ the card
  const card = t.card ?? {};
  parts.push(part(k('card'), 'カードで表示するとき', 'データ一覧を「カード」で表示するときの、項目の配置です。何も選ばないと、タイトルだけのカードになります。',
    h('div', { class: 'look-grid' }, CARD_PLACES.map(([place, words]) => (place === 'meta'
      ? ordered(k('card.meta'), words, t, 'card.meta', Array.isArray(card.meta) ? card.meta : [], (list) => setCard(form, sel, 'meta', list), '項目名と値を組にして表示します。')
      : field(words, h('select', { 'data-k': k(`card.${place}`), onchange: (e) => apply(setCard(form, sel, place, e.target.value === '' ? '' : nameAt(e.target.value))) }, fieldOptions(t, `card.${place}`, card[place], '表示しない'))).el)))));

  // ------------------------------------------------ the table and the logo
  parts.push(part(k('table'), '表で表示するとき', '',
    ordered(k('table.cols'), '表の列', t, 'table', Array.isArray(t.table) ? t.table : [], (list) => setTypeKey(form, sel, 'table', list.length > 0 ? list : null),
      `左から順に表示されます（${PLACES.table.max} 個まで）。列の見出しは項目名です。列を選ぶまで、このデータの種類は表で表示できません。`)));
  notes.set(k('table'), notes.get(k('table')) ?? notes.get(k('table.cols')));
  const logo = t.logo ?? {};
  const logoUrl = typeof logo.url === 'string' ? logo.url : '';
  parts.push(part(k('logo'), 'ロゴで表示するとき', 'ロゴの名前にはタイトルの項目を使います。画像を選ぶまで、このデータの種類はロゴで表示できません。',
    h('div', { class: 'look-grid' },
      field('ロゴ画像（画像の項目）', h('select', { 'data-k': k('logo.image'), onchange: (e) => apply(setLogo(form, sel, e.target.value === '' ? '' : nameAt(e.target.value), logoUrl)) }, fieldOptions(t, 'logo.image', logo.image, '表示しない'))).el,
      field('リンク先（アドレスの項目）', h('select', { 'data-k': k('logo.url'), disabled: typeof logo.image !== 'string', onchange: (e) => apply(setLogo(form, sel, logo.image, e.target.value === '' ? '' : nameAt(e.target.value))) }, fieldOptions(t, 'logo.url', logo.url, 'なし（リンクしない）'))).el)));

  // ------------------------------------------------ links to the things of other types
  const refs = t.fields.map((f, j) => [f, j]).filter(([f]) => f.type === 'ref');
  const shown = t.fields.map((f, j) => [f, j]).filter(([f]) => PLACES['links.shown'].kinds.includes(f.type));
  const links = t.links ?? {};
  parts.push(part(k('links'), 'ほかのデータへのリンク', refs.length === 0 ? '入力形式が「データの参照」の項目があると、カードのタイトルや表の列を、参照先のデータへのリンクにできます。' : 'カードのタイトルや表の列を、参照先のデータへのリンクにします。',
    ...refs.map(([r, rj]) => {
      const target = form.decl.types.find((x) => x.id === r.to);
      return h('fieldset', { class: 'form-field form-choices type-links' },
        h('legend', {}, '「', h('span', { 'data-field-word': String(rj) }, fieldWords(r)), '」の参照先へのリンクにする項目'),
        shown.length === 0 ? text('p', 'posts-hint', '使える項目（1 行テキスト・選択肢）がありません。') : null,
        ...shown.map(([f, fj]) => h('label', {}, h('input', { type: 'checkbox', checked: links[f.name] === r.name, 'data-k': k(`link.${rj}.${fj}`), onchange: (e) => apply(setLink(form, sel, nameAt(fj), e.target.checked ? nameAt(rj) : null)) }), ' ', h('span', { 'data-field-word': String(fj) }, fieldWords(f)))),
        target !== undefined && target.page === undefined ? text('p', 'posts-hint', `データの種類「${typeWords(target)}」に「データを表示するページ」が設定されていないため、リンクにならず文字だけが表示されます。`) : null);
    })));

  // ------------------------------------------------ the type itself
  const where = h('p', { class: 'edition-tools type-tools' },
    h('button', { type: 'button', 'data-k': k('up'), disabled: i === 0, onclick: () => moved(sel - 1) }, '前へ移動'),
    h('button', { type: 'button', 'data-k': k('down'), disabled: i === form.decl.types.length - 1, onclick: () => moved(sel + 1) }, '後ろへ移動'),
    h('button', { type: 'button', class: 'danger type-remove', 'data-k': k('remove'), onclick: () => removeThis() }, 'このデータの種類を削除'));
  box.replaceChildren(h('h2', { class: 'type-heading' }, h('span', { 'data-type-word': String(i) }, typeWords(t))), ...parts, readOnly ? null : where);
  for (const d of box.querySelectorAll('details[data-k]')) if (open.has(d.dataset.k)) d.open = true;
}

/** A type's or a field's id: fixed once saved; one made here follows its names until "変更", then is typed. */
function idField(key, label, value, mark, kind, { onunlock, ontype }) {
  const rule = kind === 'type' ? '英小文字で始まる、英小文字・数字の 16 文字以内' : '英小文字で始まる、英小文字・数字・_ の 32 文字以内';
  if (!mark.isNew) {
    const code = h('code', { class: 'type-code', text: value });
    const one = h('div', { class: 'form-field' }, text('span', 'form-label', label), code, h('p', { class: 'posts-hint', text: 'データがこの識別名で保存されているため、変更できません。' }));
    notes.set(key, { input: null, note: one.lastChild });
    one.lastChild.dataset.hint = one.lastChild.textContent;
    return one;
  }
  if (mark.auto) {
    const one = h('div', { class: 'form-field' }, text('span', 'form-label', label),
      h('span', { class: 'type-id' }, h('code', { class: 'type-code', 'data-id-of': kind === 'type' ? 't' : key.replace(/^t\d+\.(f\d+)\.name$/, '$1') }, value),
        h('button', { type: 'button', 'data-k': `${key}-change`, onclick: onunlock }, '変更')),
      h('p', { class: 'posts-hint', text: `名前から自動で作成します（名前に英字が無いときは仮の識別名になります）。保存後は変更できません。` }));
    notes.set(key, { input: null, note: one.lastChild });
    one.lastChild.dataset.hint = one.lastChild.textContent;
    return one;
  }
  return noted(key, label, h('input', { value, autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', 'data-k': key, ...fromEntry(ontype) }), `${rule}。保存後は変更できません。`);
}

/** The fields chosen for a place in an order of their own (the order things are sorted by, a table's columns, the card's pairs). */
function ordered(key, label, t, place, chosen, set, hint) {
  const max = PLACES[place].max;
  const index = (name) => t.fields.findIndex((f) => f.name === name);
  const id = newId('o');
  const list = h('ol', { class: 'type-chips', 'aria-labelledby': id }, chosen.map((name, n) => {
    const j = index(name);
    const words = j < 0 ? name : fieldWords(t.fields[j]);
    return h('li', { class: 'type-chip' },
      h('span', j < 0 ? {} : { 'data-field-word': String(j) }, words),
      n > 0 ? h('button', { type: 'button', 'data-k': `${key}.${n}.up`, 'aria-label': `${label}で「${words}」を前へ移動`, onclick: () => apply(set(chosen.map((x, q) => (q === n - 1 ? chosen[n] : q === n ? chosen[n - 1] : x))), { focus: n - 1 > 0 ? `${key}.${n - 1}.up` : `${key}.${n - 1}.out` }) }, '↑') : null,
      h('button', { type: 'button', 'data-k': `${key}.${n}.out`, 'aria-label': `${label}から「${words}」を削除`, onclick: () => apply(set(chosen.filter((_, q) => q !== n)), { focus: `${key}.add` }) }, '×'));
  }));
  const left = t.fields.map((f, j) => [f, j]).filter(([f]) => PLACES[place].kinds.includes(f.type) && !chosen.includes(f.name));
  const add = chosen.length < max && left.length > 0
    ? h('select', { 'data-k': `${key}.add`, 'aria-label': `${label}に追加する項目`, onchange: (e) => e.target.value !== '' && apply(set([...chosen, nameAt(e.target.value)]), { focus: `${key}.add` }) },
      h('option', { value: '', text: '追加…' }), left.map(([f, j]) => h('option', { value: String(j), 'data-field-word': String(j) }, fieldWords(f))))
    : null;
  const note = h('p', { class: 'posts-hint', text: chosen.length >= max ? `${hint}上限の ${max} つに達しています。` : left.length === 0 && chosen.length === 0 ? `${hint}（使える項目がありません）` : hint });
  note.dataset.hint = note.textContent;
  notes.set(key, { input: null, note });
  return h('div', { class: 'form-field type-ordered' }, h('span', { class: 'form-label', id }, label), chosen.length > 0 ? list : null, add, note);
}

/** What the page chosen does (null: none). */
function pageHint(page) {
  if (page === null) return '指定しないと、ほかのデータからの参照はリンクにならず、文字だけが表示されます。';
  const listed = Array.isArray(pages) && pages.some((p) => p.path === page);
  return `ほかのデータからのリンクは、このページ（${pageAddress(page)}）の該当するデータの位置に移動します。${Array.isArray(pages) && !listed ? 'このアドレスのページはまだありません（作成すると使えます）。' : ''}`;
}

/** The page the type's things are listed on: one of the edition's pages, or an address typed ("ほかのアドレス…"). */
function pagePicker(t, k) {
  const page = typeof t.page === 'string' ? t.page : null;
  const listed = page !== null && Array.isArray(pages) && pages.some((p) => p.path === page);
  const typed = pageTyped.get(sel);
  const other = typed !== undefined || pages === null || (page !== null && Array.isArray(pages) && !listed);
  const select = h('select', { 'data-k': k('page'), disabled: pages === undefined, onchange: (e) => {
    const v = e.target.value;
    if (v === OTHER) {
      pageTyped.set(sel, page === null ? '' : pageAddress(page));
      draw(k('page-other'));
      return;
    }
    pageTyped.delete(sel);
    apply(setTypeKey(form, sel, 'page', v === '' ? null : v));
  } },
  h('option', { value: '', text: '（指定しない）' }),
  ...(Array.isArray(pages) ? pages : page !== null ? [{ path: page, label: pageAddress(page) }] : []).map((p) => h('option', { value: p.path, text: p.label })),
  h('option', { value: OTHER, text: 'ほかのアドレスを入力…' }));
  select.value = other ? OTHER : page ?? '';
  const out = [pages !== null ? noted(k('page'), 'データを表示するページ', select, pages === undefined ? 'ページ一覧を読み込んでいます…' : pageHint(page)) : null];
  if (other) {
    const input = h('input', { value: typed ?? (page === null ? '' : pageAddress(page)), autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', inputmode: 'url', 'data-k': k('page-other'), oninput: (e) => {
      pageTyped.set(sel, e.target.value);
      const path = pagePathOf(e.target.value);
      apply(setTypeKey(form, sel, 'page', path ?? (e.target.value.trim() === '' ? null : e.target.value.trim())), { draw: false });
      // What the address typed does, said under the list (drawn again only when the form's shape changes).
      const at = notes.get(k('page'));
      if (at !== undefined && !at.note.classList.contains('problem')) at.note.textContent = at.note.dataset.hint = `${pages === null ? lost : ''}${pageHint(path)}`;
    } });
    const lost = 'ページ一覧を読み込めなかったため、アドレスを入力してください（例: /exhibitors）。';
    out.push(pages === null
      ? noted(k('page'), 'データを表示するページのアドレス', input, `${lost}${pageHint(page)}`)
      : field('アドレス（例: /exhibitors）', input, '「/」から始まるサイト内の場所です。まだ作成していないページでもかまいません。').el);
  }
  return h('div', { class: 'type-page' }, ...out.filter(Boolean));
}

// ------------------------------------------------------------ a field

function fieldRow(t, f, j) {
  const i = sel;
  const m = form.marks[i].fields[j] ?? { isNew: false, auto: false };
  const k = (s) => `t${i}.f${j}.${s}`;
  const known = KINDS.includes(f.type);
  const name = fieldWords(f);
  const head = h('div', { class: 'type-field-head' },
    noted(k('label'), '項目名', h('input', { value: f.label ?? '', autocomplete: 'off', 'data-k': k('label'), oninput: typing((v) => setField(form, sel, j, { label: v })) })),
    noted(k('kind'), '入力形式', h('select', { 'data-k': k('kind'), disabled: !known, onchange: (e) => apply(setKind(form, sel, j, e.target.value)) },
      KINDS.map((kind) => h('option', { value: kind, selected: kind === f.type, text: KIND_WORDS[kind] })), known ? null : h('option', { value: f.type, selected: true, text: String(f.type) }))),
    h('label', { class: 'type-check' }, h('input', { type: 'checkbox', checked: f.required === true, 'data-k': k('required'), onchange: (e) => apply(setField(form, sel, j, { required: e.target.checked })) }), ' 必須'),
    h('span', { class: 'type-field-tools' },
      h('button', { type: 'button', 'data-k': k('up'), disabled: j === 0, 'aria-label': `「${name}」を上へ移動`, onclick: () => apply(moveField(form, sel, j, j - 1), { focus: `t${i}.f${j - 1}.${j - 1 === 0 ? 'down' : 'up'}` }) }, '↑'),
      h('button', { type: 'button', 'data-k': k('down'), disabled: j === t.fields.length - 1, 'aria-label': `「${name}」を下へ移動`, onclick: () => apply(moveField(form, sel, j, j + 1), { focus: `t${i}.f${j + 1}.${j + 1 === t.fields.length - 1 ? 'up' : 'down'}` }) }, '↓'),
      h('button', { type: 'button', class: 'danger', 'data-k': k('remove'), 'aria-label': `「${name}」を削除`, onclick: () => apply(removeField(form, sel, j), { focus: t.fields.length > 1 ? `t${i}.f${Math.min(j, t.fields.length - 2)}.label` : `t${i}.add-field` }) }, '削除')));
  const body = [head];
  if (f.type === 'choice') body.push(valuesPart(f, j, k));
  if (f.type === 'ref') {
    const others = form.decl.types.map((x, n) => [x, n]).filter(([, n]) => n !== i);
    // The plugins' types too (data.md §9.15): "p<n>"; the one pointed to kept when its plugin is off.
    const outside = pluginTargets(form, f);
    const outward = typeof f.plugin === 'string';
    const to = h('select', {
      'data-k': k('to'),
      onchange: (e) => {
        const v = e.target.value;
        apply(v.startsWith('p') ? setRefTo(form, sel, j, outside[Number(v.slice(1))]) : setRefTo(form, sel, j, v === '' ? '' : (form.decl.types[Number(v)]?.id ?? '')));
      },
    },
    !outward && !others.some(([x]) => x.id === f.to) ? h('option', { value: '', selected: true, text: f.to ? `${f.to}（存在しないデータの種類）` : '選択してください' }) : null,
    others.length > 0 ? h('optgroup', { label: 'このサイトのデータの種類' }, others.map(([x, n]) => h('option', { value: String(n), selected: !outward && x.id === f.to, 'data-type-word': String(n) }, typeWords(x)))) : null,
    outside.length > 0 ? h('optgroup', { label: 'プラグインのデータの種類' }, outside.map((p, n) => h('option', { value: `p${n}`, selected: outward && p.id === f.to && p.plugin === f.plugin, text: p.off ? `${p.label}（プラグイン「${p.plugin}」・今は無効）` : `${p.label}（プラグイン「${p.plugin}」）` }))) : null);
    const hint = others.length === 0 && outside.length === 0 ? 'ほかのデータの種類がありません。先にデータの種類を追加してください。'
      : outward ? 'プラグインのデータの種類を参照しています。プラグインを無効にすると、そのあいだは選べず、公開ページにも表示されません（入力した値は残ります）。'
        : 'データの入力画面で、ここで選んだデータの種類から、データを 1 つ選べます。';
    body.push(noted(k('to'), '参照するデータの種類', to, hint));
  }
  body.push(moreOf(t, f, j, m, k));
  const note = h('p', { class: 'posts-hint type-field-note', text: '' });
  note.dataset.hint = '';
  notes.set(k('field'), { input: null, note });
  body.push(note);
  return h('li', { class: 'type-field', 'data-field': String(j) }, ...body);
}

/** A choice's values, one input each (typed over, its note and words go with it). */
function valuesPart(f, j, k) {
  const values = Array.isArray(f.values) ? f.values : [];
  const id = newId('v');
  const list = h('ol', { class: 'type-values', 'aria-labelledby': id }, values.map((v, n) => h('li', {},
    h('input', { value: v, autocomplete: 'off', 'aria-label': `選択肢 ${n + 1}`, 'data-k': k(`v${n}`), ...fromEntry((was, x) => setValue(was, sel, j, n, x)) }),
    h('button', { type: 'button', 'data-k': k(`v${n}.up`), disabled: n === 0, 'aria-label': `選択肢 ${n + 1} を上へ移動`, onclick: () => apply(moveValue(form, sel, j, n, n - 1), { focus: k(`v${n - 1}`) }) }, '↑'),
    h('button', { type: 'button', 'data-k': k(`v${n}.out`), 'aria-label': `選択肢 ${n + 1} を削除`, onclick: () => apply(removeValue(form, sel, j, n), { focus: values.length > 1 ? k(`v${Math.min(n, values.length - 2)}`) : k('add-value') }) }, '×'))));
  const add = h('button', { type: 'button', 'data-k': k('add-value'), disabled: values.length >= LIMITS.values, onclick: () => apply(addValue(form, sel, j), { focus: k(`v${values.length}`) }) }, '＋ 選択肢を追加');
  const note = h('p', { class: 'posts-hint', text: `この順に表示されます（${LIMITS.values} 個まで）。選択肢の文字を変更すると、その選択肢を選んでいたデータは項目に合わなくなります。` });
  note.dataset.hint = note.textContent;
  notes.set(k('values'), { input: null, note });
  values.forEach((_, n) => notes.set(k(`v${n}`), { input: list.children[n]?.firstChild ?? null, note }));
  return h('div', { class: 'form-field type-values-part' }, h('span', { class: 'form-label', id }, '選択肢'), list, h('p', { class: 'edition-tools' }, add), note);
}

/** What is set less often, folded under the field: what is set is said on its line, so it is seen folded. */
function moreOf(t, f, j, m, k) {
  const words = (lang, ...rest) => ['i18n', lang, 'fields', f.name, ...rest];
  const fw = (lang) => t.i18n?.[lang]?.fields?.[f.name] ?? {};
  const translatable = LIMITS.translate.includes(f.type);
  const said = [
    `識別名 ${f.name}`,
    ...langs.flatMap(({ lang, words: w }) => (fw(lang).label ? [`${w}あり`] : [])),
    typeof f.hint === 'string' ? '説明あり' : null,
    translatable && Number.isInteger(f.max) ? `${f.max} 文字まで` : null,
    f.translate === true ? '翻訳を入力できる' : null,
    f.type === 'image' && f.maxSide !== undefined ? `長辺 ${f.maxSide}px` : null,
    f.type === 'choice' && f.notes && Object.keys(f.notes).length > 0 ? `補足 ${Object.keys(f.notes).length} 件` : null,
  ].filter(Boolean);
  const inside = [
    idField(k('name'), '識別名（英字）', f.name, m, 'field', {
      onunlock: () => apply(stopAuto(form, sel, j), { focus: k('name') }),
      ontype: (was, v) => fieldNameTyped(was, sel, j, v.trim()),
    }),
    ...langs.map(({ lang, words: w }) => noted(k(`word.${lang}`), `${w}での名前`, h('input', { value: fw(lang).label ?? '', lang, autocomplete: 'off', 'data-k': k(`word.${lang}`), oninput: typing((v) => setWords(form, sel, words(lang, 'label'), v)) }), `${w}のページに表示されます。`)),
    noted(k('hint'), '入力欄の説明', h('input', { value: typeof f.hint === 'string' ? f.hint : '', autocomplete: 'off', 'data-k': k('hint'), oninput: typing((v) => setField(form, sel, j, { hint: v })) }), `データの入力画面で、この欄の下に表示されます（${LIMITS.hint} 文字まで）。`),
  ];
  if (translatable) {
    inside.push(noted(k('max'), '文字数の上限', h('input', { type: 'number', min: '1', max: String(LIMITS.max[f.type]), value: Number.isInteger(f.max) ? String(f.max) : '', 'data-k': k('max'), oninput: typing((v) => setField(form, sel, j, { max: v.trim() === '' ? null : Number(v) })) }),
      `1〜${LIMITS.max[f.type]}。空欄のときは ${LIMITS.maxDefault[f.type]} です。`));
    if (langs.length > 0 || f.translate !== undefined) {
      const box = h('input', { type: 'checkbox', checked: f.translate === true, 'data-k': k('translate'), onchange: (e) => apply(setField(form, sel, j, { translate: e.target.checked })) });
      const one = h('div', { class: 'form-field' }, h('label', { class: 'type-check' }, box, langs.length > 0 ? ` ${langs.map((l) => l.words).join('・')}の翻訳も入力できるようにする` : ' 翻訳も入力できるようにする（このサイトは言語が 1 つなので、今は使われません）'),
        h('p', { class: 'posts-hint', text: 'データの入力画面に、翻訳の入力欄が表示されます。' }));
      notes.set(k('translate'), { input: box, note: one.lastChild });
      one.lastChild.dataset.hint = one.lastChild.textContent;
      inside.push(one);
    }
  }
  if (f.type === 'image') {
    inside.push(noted(k('maxSide'), '画像の長辺の上限（px）', h('input', { type: 'number', min: String(LIMITS.maxSide.min), max: String(LIMITS.maxSide.max), value: Number.isInteger(f.maxSide) ? String(f.maxSide) : '', 'data-k': k('maxSide'), oninput: typing((v) => setField(form, sel, j, { maxSide: v.trim() === '' ? null : Number(v) })) }),
      `${LIMITS.maxSide.min}〜${LIMITS.maxSide.max}。空欄のときは ${MAX_SIDE} です。長辺がこれより大きい画像は、アップロード時に縮小します。ロゴのように小さく表示する画像は、表示幅の 2 倍ほど（例: 600）にします。`));
  }
  if (f.type === 'choice' && Array.isArray(f.values) && f.values.length > 0) {
    const rows = f.values.map((v, n) => h('li', { class: 'type-value-words' },
      h('span', { class: 'type-value-name', 'data-value-word': `${j}.${n}` }, v || '（空の選択肢）'),
      h('input', { value: f.notes?.[v] ?? '', autocomplete: 'off', 'aria-label': `選択肢 ${n + 1} の補足`, placeholder: '補足', 'data-k': k(`note.${n}`), oninput: typing((x) => setNote(form, sel, j, form.decl.types[sel].fields[j].values[n], x)) }),
      ...langs.flatMap(({ lang, words: w }) => [
        h('input', { value: fw(lang).values?.[v] ?? '', lang, autocomplete: 'off', 'aria-label': `選択肢 ${n + 1} の${w}`, placeholder: w, 'data-k': k(`vword.${lang}.${n}`), oninput: typing((x) => setWords(form, sel, words(lang, 'values', form.decl.types[sel].fields[j].values[n]), x)) }),
        h('input', { value: fw(lang).notes?.[v] ?? '', lang, autocomplete: 'off', 'aria-label': `選択肢 ${n + 1} の${w}の補足`, placeholder: `${w}の補足`, 'data-k': k(`vnote.${lang}.${n}`), oninput: typing((x) => setWords(form, sel, words(lang, 'notes', form.decl.types[sel].fields[j].values[n]), x)) }),
      ])));
    const note = h('p', { class: 'posts-hint', text: `補足は、この項目で分類した一覧で、分類の見出しの下に表示されます（${LIMITS.note} 文字まで）。どれも任意です。` });
    note.dataset.hint = note.textContent;
    notes.set(k('notes'), { input: null, note });
    inside.push(h('div', { class: 'form-field' }, text('span', 'form-label', langs.length > 0 ? `選択肢ごとの補足と${langs.map((l) => l.words).join('・')}` : '選択肢ごとの補足'), h('ul', { class: 'type-value-list' }, rows), note));
  }
  const wordsNote = h('p', { class: 'posts-hint', text: '' });
  wordsNote.dataset.hint = '';
  notes.set(k('words'), { input: null, note: wordsNote });
  inside.push(wordsNote);
  return h('details', { class: 'type-more', 'data-k': k('more') }, h('summary', {}, '詳細設定', h('span', { class: 'type-more-said' }, `（${said.join('・')}）`)), h('div', { class: 'type-more-body' }, inside));
}

/** The type shown moved to $to, still shown, the focus on the button that moved it (or the other one at an end). */
function moved(to) {
  const down = to > sel;
  pageTyped.clear();
  apply(moveType(form, sel, to), { draw: false });
  const last = form.decl.types.length - 1;
  choose(to, `t${to}.${(down && to < last) || to === 0 ? 'down' : 'up'}`);
}

function removeThis() {
  const t = type();
  const from = pointing(form, sel).map(([x, j]) => `「${typeWords(form.decl.types[x])}」の「${fieldWords(form.decl.types[x].fields[j])}」`);
  const was = sel;
  pageTyped.clear();
  apply(removeType(form, sel), { draw: false });
  sel = Math.max(0, Math.min(was, form.decl.types.length - 1));
  draw(form.decl.types.length > 0 ? `nav.${sel}` : 'add-type');
  status($('save-status'), `「${typeWords(t)}」を削除しました${from.length > 0 ? `（このデータの種類を参照していた${from.join('・')}も削除しました）` : ''}。保存前なら「変更を取り消す」で元に戻せます。`);
}

// ------------------------------------------------------------ asking the server (dryRun)

/** The last answer's problem on its part of the form (and the list of types), the rest of what it said under the buttons. */
function showProblem() {
  for (const { input, note } of notes.values()) fieldNote(input, note, null);
  if (checked.state !== 'problem' || checked.place.type !== sel) return;
  const at = noteFor(checked.place);
  if (at === null) return;
  fieldNote(at.input, at.note, checked.words);
  at.note.closest('details')?.setAttribute('open', '');
}

/** The note a problem is said in: its own part's, else its field's, else its type's. */
function noteFor(place) {
  const keys = keysOf(place);
  for (const key of keys) if (notes.has(key)) return notes.get(key);
  return null;
}

function keysOf(place) {
  const i = place.type;
  if (i === null) return [];
  const t = form.decl.types[i];
  if (place.field !== null) {
    const own = { name: 'name', label: 'label', type: 'kind', hint: 'hint', max: 'max', maxSide: 'maxSide', to: 'to', translate: 'translate', notes: 'notes', values: place.index !== undefined ? `v${place.index}` : 'values' }[place.part];
    return [own && `t${i}.f${place.field}.${own}`, `t${i}.f${place.field}.field`, `t${i}.type`].filter(Boolean);
  }
  if (place.part === 'words') {
    const j = place.fieldName !== undefined ? (t?.fields ?? []).findIndex((f) => f.name === place.fieldName) : -1;
    return j >= 0 ? [`t${i}.f${j}.words`, `t${i}.f${j}.field`] : [`t${i}.type`];
  }
  const own = { id: 'id', label: 'label', fields: 'fields', title: 'title', sort: 'sort', page: 'page', card: place.place ? `card.${place.place}` : 'card', table: 'table.cols', links: 'links', logo: 'logo' }[place.part];
  return [own && `t${i}.${own}`, place.part === 'card' ? `t${i}.card` : null, `t${i}.type`].filter(Boolean);
}

/** The part of the form a problem is about: its type shown, the focus on its field (or on its note's part, or the type in the list). */
function goTo(place) {
  if (place.type === null) return;
  if (place.type !== sel) choose(place.type);
  const at = noteFor(place);
  at?.note.closest('details')?.setAttribute('open', '');
  const target = at?.input ?? at?.note.closest('.form-field, fieldset')?.querySelector('input, select, button') ?? document.querySelector(`[data-k="nav.${place.type}"]`);
  target?.focus();
  target?.scrollIntoView({ block: 'center' });
}

/** Where a problem is, in words: the type, and the field. */
function whereWords(place) {
  const t = place.type !== null ? form.decl.types[place.type] : null;
  if (t === null || t === undefined) return '';
  const f = place.field !== null ? t.fields[place.field] : place.fieldName ? t.fields.find((x) => x.name === place.fieldName) : null;
  return f ? `「${typeWords(t)}」の「${fieldWords(f)}」` : `「${typeWords(t)}」`;
}

function showCheck() {
  const line = $('check');
  line.className = 'types-check';
  line.replaceChildren();
  showProblem();
  if (!dirty()) return;
  if (checked.body !== JSON.stringify(typesBody(form, loaded.hash, true)) || checked.state === 'asking') {
    line.textContent = '確認しています…';
    return;
  }
  if (checked.state === 'problem') {
    line.classList.add('problem');
    line.append(`このままでは保存できません。${whereWords(checked.place)}: ${checked.words}`);
    if (checked.place.type !== null && checked.place.type !== sel) {
      line.append(' ', h('button', { type: 'button', onclick: () => goTo(checked.place) }, 'そのデータの種類を開く'));
    }
    return;
  }
  if (checked.state === 'refused') {
    line.classList.add('problem');
    line.textContent = checked.words;
    return;
  }
  const { fresh, old } = splitAffected(checked.affected, already);
  // What could not be counted (the things set to be published, say: the review of #312) is said too.
  const notAll = checked.notAll ?? '';
  if (fresh.length === 0) {
    line.textContent = `保存できます。既存のデータへの影響はありません。${oldWords(old)}${notAll}`;
    return;
  }
  line.classList.add('warn');
  line.append('保存すると次のようになります: ', h('ul', {}, fresh.map((a) => text('li', '', affectedWords(a)))), oldWords(old), notAll);
}

/** The things that do not fit already (the change leaves them as they are), in words; "" for none. */
function oldWords(old) {
  // A draft not filled in yet is ordinary: the server says only the things a change empties (incomplete).
  old = old.filter((a) => a.reason !== 'incomplete');
  if (old.length === 0) return '';
  return `（以前から項目に合っていないデータが、${old.map((a) => `「${a.label}」に ${a.items} 件`).join('・')}あります。この保存では変わりません。）`;
}

/** dryRun for the declaration read: the things that do not fit it already. */
async function baseline() {
  already = [];
  if (loaded.types === null || readOnly) return;
  const res = await call(`/editions/${edition.id}/types`, typesBody(formOf(loaded.types, loaded.plugins), loaded.hash, true));
  if (res.ok === true) already = readAffected(res.affected);
  showCheck();
}

/** The look asked again a moment after the form changes (the last one asked wins). */
function askSoon(wait = 500) {
  clearTimeout(checkTimer);
  showCheck();
  if (!dirty()) return;
  checkTimer = setTimeout(() => ask(), wait);
}

/** dryRun for the form as it is now; resolves with what it said. */
async function ask() {
  clearTimeout(checkTimer);
  const n = ++asked;
  const body = typesBody(form, loaded.hash, true);
  checked = { body: JSON.stringify(body), state: 'asking' };
  showCheck();
  const res = await call(`/editions/${edition.id}/types`, body);
  if (n !== asked) return checked;
  if (res.ok === true) checked = { body: JSON.stringify(body), state: 'ok', affected: readAffected(res.affected), notAll: uncheckedWords(res.unchecked) };
  else if (res.reason === 'types-invalid') {
    const place = placeOf(res.key);
    checked = { body: JSON.stringify(body), state: 'problem', place, words: refusalWords(place, res, form) };
  } else {
    checked = { body: JSON.stringify(body), state: 'refused', reason: res.reason, words: res.reason === 'no-answer' ? 'サーバーから応答がありませんでした。しばらくしてから、もう一度編集するか「保存」を押してください。' : manageRefusal(res, '確認できませんでした。') };
  }
  drawNav();
  showCheck();
  return checked;
}

// ------------------------------------------------------------ saving

function hideConfirm() {
  $('confirm').hidden = true;
  $('confirm').replaceChildren();
  buttons();
}

async function saveClicked() {
  if (sending) return;
  hideConfirm();
  closeRestore(false);
  if (!dirty()) {
    status($('save-status'), '変更はありません。');
    return;
  }
  sending = true;
  buttons();
  $('save').textContent = '確認しています…';
  const fresh = checked.body === JSON.stringify(typesBody(form, loaded.hash, true)) && checked.state !== 'asking' && checked.state !== 'refused' ? checked : await ask();
  sending = false;
  $('save').textContent = '保存';
  buttons();
  if (fresh.state === 'problem') {
    goTo(fresh.place);
    status($('save-status'), '修正が必要な箇所があります。赤字の箇所を確認してください。', 'error');
    return;
  }
  if (fresh.state !== 'ok') {
    status($('save-status'), fresh.words ?? '確認できませんでした。', 'error');
    return;
  }
  const { fresh: things, old } = splitAffected(fresh.affected, already);
  if (things.length === 0) {
    await save();
    return;
  }
  // Things would leave the pages or no longer fit: said, and saved only when asked again.
  const box = $('confirm');
  box.replaceChildren(
    text('p', '', `保存すると、既存のデータが次のようになります。${oldWords(old)}`),
    h('ul', {}, things.map((a) => h('li', {}, affectedWords(a), a.ids.length > 0 ? text('span', 'switch-note', `（${a.ids.slice(0, 5).map((x) => x.replace(/^data-[a-z0-9]+-/, '')).join('、')}${a.ids.length > 5 ? ' ほか' : ''}）`) : null))),
    h('p', { class: 'form-actions' },
      h('button', { type: 'button', class: 'primary', id: 'confirm-save', onclick: () => save() }, 'それでも保存'),
      h('button', { type: 'button', onclick: () => { hideConfirm(); $('save').focus(); } }, 'キャンセル')));
  box.hidden = false;
  buttons();
  $('confirm-save').focus();
}

function saved(types, hash, words, tone = 'ok') {
  loaded = { ...loaded, types, hash, problem: null };
  form = formOf(types, loaded.plugins);
  pageTyped.clear();
  checked = { body: null, state: 'none' };
  sel = Math.min(sel, Math.max(0, form.decl.types.length - 1));
  drawNotes();
  draw();
  status($('save-status'), words, tone);
  baseline();
}

async function save() {
  if (sending) return;
  hideConfirm();
  const sent = typesBody(form, loaded.hash);
  sending = true;
  buttons();
  $('save').textContent = '保存しています…';
  status($('save-status'), edition.state === 'live' ? '保存して、公開中のページを更新しています…' : '保存しています…');
  const res = await call(`/editions/${edition.id}/types`, sent);
  sending = false;
  $('save').textContent = '保存';
  buttons();
  if (res.ok === true) {
    const rewrote = Number.isInteger(res.rewrote) && res.rewrote > 0 ? `公開中のページ ${res.rewrote} 件を更新しました。` : '';
    const types = res.types !== null && typeof res.types === 'object' ? res.types : null;
    // A file of the site not written (the server's folder full): said in red, the site looking as before.
    const unsaved = themeUnsavedWords('データの種類を保存しました', res.unsaved, res.later === true);
    if (typeof res.unserved === 'string') saved(types, res.hash ?? null, `データの種類を保存しましたが、このサイトのほかのファイルに誤りがあるため、今はエディタでこのサイトを開けません（詳細: ${res.unserved}）。サーバー管理者に連絡してください。`, 'warn');
    else if (unsaved !== '') saved(types, res.hash ?? null, unsaved, 'error');
    else saved(types, res.hash ?? null, `データの種類を保存しました。${rewrote}`);
    // The types before are now one of the versions kept (site-settings.md §6.2).
    status($('history-status'), '');
    readVersions();
    return;
  }
  if (res.reason === 'no-answer') {
    sending = true;
    buttons();
    status($('save-status'), 'サーバーから応答がありませんでした。保存されたかどうかを確認しています…');
    let again = null;
    const outcome = await settle(async (list) => {
      if (list === null) return null;
      if (list.switching) return 'running';
      again = readTypes(await call(`/editions/${edition.id}/types`));
      return again === null ? null : sameDecl(again.types, sent.types) ? 'done' : 'not-done';
    }, () => status($('save-status'), '公開の切り替えなどの処理が実行中です。終わるのを待って確認します…'));
    sending = false;
    buttons();
    if (outcome === 'done') {
      saved(again.types, again.hash, 'データの種類を保存しました（応答はありませんでしたが、再読み込みして確認しました）。');
      readVersions();
      return;
    }
    status($('save-status'), outcome === 'not-done' ? 'サーバーから応答がなく、データの種類は保存されていませんでした。もう一度「保存」を押してください。' : 'サーバーから応答がなく、保存されたかどうかを確認できませんでした。しばらくしてから開き直して確認してください。', 'error');
    return;
  }
  if (res.reason === 'types-invalid') {
    const place = placeOf(res.key);
    checked = { body: JSON.stringify(typesBody(form, loaded.hash, true)), state: 'problem', place, words: refusalWords(place, res, form) };
    drawNav();
    showCheck();
    status($('save-status'), '保存できませんでした。赤字の箇所を確認してください。', 'error');
    return;
  }
  if (res.reason === 'types-changed') {
    status($('save-status'), 'ほかの人が先にこのサイトのデータの種類を変更しました。「再読み込み」を押してから、もう一度編集してください。', 'error');
    $('save-status').append(' ', h('button', { type: 'button', onclick: () => read() }, '再読み込み'));
    return;
  }
  status($('save-status'), manageRefusal(res, '保存できませんでした。もう一度試してください。'), 'error');
}

$('save').addEventListener('click', saveClicked);
$('undo').addEventListener('click', () => {
  form = formOf(loaded.types, loaded.plugins);
  pageTyped.clear();
  checked = { body: null, state: 'none' };
  sel = Math.min(sel, Math.max(0, form.decl.types.length - 1));
  hideConfirm();
  draw();
  status($('save-status'), '変更を取り消しました。');
});
$('add-type').addEventListener('click', () => {
  const next = addType(form);
  sel = next.decl.types.length - 1;
  apply(next, { focus: `t${sel}.label` });
});

// ------------------------------------------------------------ the versions before (site-settings.md §6.2)
// A version's summary and a refusal's message are of a file not checked: put as text alone, and no id
// of a type is made an element's id or a selector (§6.2.9). A version's row is found by its place.

/** The types' versions kept before, read again and shown; the part stays hidden where the way is not there. */
async function readVersions() {
  history = readTypesHistory(await call(`/editions/${edition.id}/types/history`));
  drawVersions();
}

function drawVersions() {
  if (history === null) {
    $('history').hidden = true;
    return;
  }
  $('history').hidden = false;
  $('history-hint').textContent = history.versions.length === 0
    ? '保存すると、それまでのデータの種類がここに残ります。'
    : `保存するたびに、それまでのデータの種類が新しい順に${history.kept === null ? '' : ` ${history.kept} 件まで`}残ります。復元しても今のデータの種類は残るので、元に戻せます。`;
  $('history-list').replaceChildren(...history.versions.map((v) => {
    const label = historyLabel(v.at);
    const tag = v.current ? text('span', 'look-history-tag', '今のデータの種類と同じ') : v.summary === null ? text('span', 'look-history-tag', '読み込めない版です') : null;
    // A past edition: the list alone (its types are not changed).
    const restore = readOnly ? null : h('button', { type: 'button', text: 'この版を復元', disabled: sending || v.current || v.summary === null, 'aria-label': `この版を復元（${label}）`, onclick: () => askRestore(v, label) });
    return h('li', {}, text('span', 'look-history-when', label), text('span', 'look-history-what', summaryWords(v.summary)), tag, restore);
  }));
}

/** The button of the version named, found by its place in the list (focus goes back to it), if it can take focus. */
function focusVersion(name) {
  const i = history?.versions.findIndex((x) => x.name === name) ?? -1;
  const button = i < 0 ? null : $('history-list').children[i]?.querySelector('button');
  if (button && !button.disabled) button.focus();
}

/** The box asking before putting a version back, closed; $back: focus goes back to the version's button. */
function closeRestore(back) {
  const name = restoring;
  restoring = null;
  $('history-confirm').hidden = true;
  $('history-confirm').replaceChildren();
  if (back && name !== null) focusVersion(name);
}

function busy(on) {
  sending = on;
  buttons();
  drawVersions();
}

/** Asked first (dryRun): what putting the version back changes, said in a box before it is done. */
async function askRestore(v, label) {
  if (sending) return;
  closeRestore(false);
  busy(true);
  status($('history-status'), 'この版に戻すと何が変わるかを確認しています…');
  const res = await call(`/editions/${edition.id}/types/restore`, { name: v.name, expectedHash: loaded.hash, dryRun: true });
  busy(false);
  if (res.ok !== true || res.types === null || typeof res.types !== 'object') {
    refused(res, v);
    return;
  }
  status($('history-status'), '');
  const changes = versionChanges(loaded.types, res.types);
  const things = readAffected(res.affected);
  const pagesWords = dataPagesWords(res.dataPages);
  const look = readRestoreLook(res);
  const lists = listsLostWords(look.collections, labelsOf(loaded.types, res.types), look.collectionsTotal);
  const rules = rulesLostWords(look.rules);
  const notAll = uncheckedWords(look.unchecked);
  const box = $('history-confirm');
  // Only the parts there are (replaceChildren would put a null as the words "null").
  box.replaceChildren(...[
    h('h3', { id: 'history-confirm-title', tabindex: '-1' }, restoreQuestion(label)),
    text('p', '', changes.length > 0 ? '今のデータの種類から、次のように変わります。' : '今のデータの種類と変わる点はありません。'),
    changes.length > 0 ? h('ul', {}, changes.map((c) => text('li', '', c))) : null,
    things.length > 0 ? text('p', '', '既存のデータは次のようになります。') : null,
    things.length > 0 ? h('ul', {}, things.map((a) => h('li', {}, affectedWords(a), a.ids.length > 0 ? text('span', 'switch-note', `（${a.ids.slice(0, 5).map((x) => x.replace(/^data-[a-z0-9]+-/, '')).join('、')}${a.ids.length > 5 ? ' ほか' : ''}）`) : null))) : null,
    pagesWords !== '' ? text('p', '', pagesWords) : null,
    lists !== null ? text('p', '', lists.lead) : null,
    lists !== null ? h('ul', {}, lists.items.map((x) => text('li', '', x))) : null,
    rules !== null ? text('p', '', rules.lead) : null,
    rules !== null ? h('ul', {}, rules.items.map((x) => text('li', '', x))) : null,
    notAll !== '' ? text('p', '', notAll) : null,
    text('p', '', restoreClosing(dirty())),
    h('p', { class: 'form-actions' },
      h('button', { type: 'button', class: 'primary', onclick: () => restore(v, label, res.types) }, '復元する'),
      h('button', { type: 'button', onclick: () => closeRestore(true) }, 'キャンセル')),
  ].filter((part) => part !== null));
  restoring = v.name;
  box.hidden = false;
  $('history-confirm-title').focus();
}

/** Put back, once asked: the form becomes the version's, the list is read again. */
async function restore(v, label, types) {
  if (sending) return;
  closeRestore(false);
  busy(true);
  status($('history-status'), edition.state === 'live' ? '復元して、公開中のページを更新しています…' : '復元しています…');
  const res = await call(`/editions/${edition.id}/types/restore`, { name: v.name, expectedHash: loaded.hash });
  busy(false);
  if (res.ok === true && res.types !== null && typeof res.types === 'object') {
    saved(res.types, res.hash ?? null, '');
    // A file of the site not written (the server's folder full): said in red, the site looking as before.
    const unsaved = themeUnsavedWords(restoredWords(label, 0).replace(/。$/, ''), res.unsaved, res.later === true);
    if (typeof res.unserved === 'string') status($('history-status'), `${restoredWords(label, 0)}ただし、このサイトのほかのファイルに誤りがあるため、今はエディタでこのサイトを開けません（詳細: ${res.unserved}）。サーバー管理者に連絡してください。`, 'warn');
    else if (unsaved !== '') status($('history-status'), unsaved, 'error');
    else status($('history-status'), restoredWords(label, res.rewrote), 'ok');
    $('history-status').focus();
    await readVersions();
    return;
  }
  if (res.reason === 'no-answer') {
    await settleRestore(v, label, types);
    return;
  }
  refused(res, v);
}

/** No answer came: the types read again tell whether the version was put back (as a save's settle). */
async function settleRestore(v, label, types) {
  busy(true);
  status($('history-status'), 'サーバーから応答がありませんでした。復元されたかどうかを確認しています…');
  let again = null;
  const outcome = await settle(async (list) => {
    if (list === null) return null;
    if (list.switching) return 'running';
    again = readTypes(await call(`/editions/${edition.id}/types`));
    if (again === null) return null;
    return (again.hash !== null && again.hash === v.hash) || sameDecl(again.types, types) ? 'done' : 'not-done';
  }, () => status($('history-status'), '公開の切り替えなどの処理が実行中です。終わるのを待って確認します…'));
  busy(false);
  if (outcome === 'done') {
    saved(again.types, again.hash, '');
    status($('history-status'), `${restoredWords(label, 0)}（応答はありませんでしたが、再読み込みして確認しました）`, 'ok');
    $('history-status').focus();
    await readVersions();
    return;
  }
  status($('history-status'), outcome === 'not-done' ? 'サーバーから応答がなく、データの種類は復元されていませんでした。「再読み込み」を押してから、もう一度試してください。' : 'サーバーから応答がなく、復元されたかどうかを確認できませんでした。しばらくしてから「再読み込み」を押して確認してください。', 'error');
  $('history-status').append(' ', h('button', { type: 'button', text: '再読み込み', onclick: read }));
}

/** A refusal of the dry run or of putting back, said under the list; focus back on the version's button. */
function refused(res, v) {
  status($('history-status'), res.reason === 'no-answer' ? 'サーバーから応答がありませんでした。「再読み込み」を押してから、もう一度試してください。' : restoreRefusal(res, manageRefusal), 'error');
  // Another changed it first, or the list is old: read again (what was typed here is let go).
  if (['types-changed', 'version-unknown', 'bad-request', 'no-answer'].includes(res.reason)) $('history-status').append(' ', h('button', { type: 'button', text: '再読み込み', onclick: read }));
  focusVersion(v.name);
}

// ------------------------------------------------------------ start

function drawNotes() {
  const list = [editionNote(edition, 'データの種類')];
  if (loaded.problem !== null) list.push(text('p', 'edition-note problem', `このサイトのデータの種類の設定ファイルにエラーがあるため、現在このサイトを開けません（詳細: ${loaded.problem}）。修正して保存すると、設定ファイルを置き換えます。`));
  $('notes').replaceChildren(...list);
  $('plugins').hidden = loaded.plugins.length === 0;
  $('plugins').textContent = `プラグインのデータの種類（ここでは編集できません）: ${loaded.plugins.map((p) => p.label).join('、')}`;
}

async function read() {
  status($('status'), 'データの種類を読み込んでいます…');
  status($('history-status'), '');
  closeRestore(false);
  const res = await call(`/editions/${edition.id}/types`);
  const got = readTypes(res);
  if (got === null) {
    const words = res.reason === 'not-a-site' ? 'データの種類は、サイト名が設定されたサイトでのみ使えます。このエディションでは使えません。' : manageRefusal(res, 'データの種類を読み込めませんでした。');
    status($('status'), words, res.reason === 'not-a-site' ? '' : 'error');
    if (res.reason !== 'not-a-site' && res.reason !== 'forbidden') $('status').append(' ', h('button', { type: 'button', text: '再読み込み', onclick: read }));
    return;
  }
  loaded = got;
  form = formOf(loaded.types, loaded.plugins);
  checked = { body: null, state: 'none' };
  pageTyped.clear();
  status($('status'), '');
  drawNotes();
  $('actions').hidden = readOnly;
  $('add-type').hidden = readOnly;
  $('body').hidden = false;
  draw();
  baseline();
  await readVersions();
}

async function start() {
  edition = await thisEdition($('status'), 'データの種類');
  if (edition === null) return;
  readOnly = !editable(edition);
  $('title').textContent = `「${edition.label}」のデータの種類`;
  // The site's languages (the words in another one are asked only then) and its pages: neither stops the form.
  const [ping, list] = await Promise.all([callEdition(edition.id, '/ping'), callEdition(edition.id, '/pages')]);
  langs = otherLangs(ping);
  pages = pageChoices(list, Array.isArray(ping?.langs) ? ping.langs : []);
  await read();
}

start();
