// The uploaded pictures and PDFs (docs/design/media.md §4): the window to choose one again from the
// fields that take one (「メディアから選択…」), and the media page (media.html) to see where each is
// used and delete those nothing uses. What is shown is decided in media-library-core.mjs.
// Loaded with import() by the editor, the list of pages and the site's settings, so that a front which
// passes the editor's files one by one, and not this one yet, leaves them as they were (no button).

import { h, status, text } from './admin-dom.mjs';
import { base64Of, IMAGE_MAX, imageForUpload, uploadName } from './media.mjs';
import {
  cannotDelete, chosenValue, countWords, dateWords, deleteQuestion, deleteRefusal, dimensionWords, emptyWords, filterFiles, isValueOf,
  listRefusal, PAGE_SIZE, readFiles, shareNote, shownName, sizeWords, tileLabel, uploadRefusal, usageLines, usageSummary,
} from './media-library-core.mjs';
import { editionHeaders } from './edition-core.mjs';
import { editionGone } from './session.mjs';
import { words, wordsLang } from './words.mjs';

// The screen's language goes with every request, for the server's words (admin-english.md §4.3).
const lang = { 'x-wge-lang': wordsLang() };
const headers = { 'content-type': 'application/json', 'x-wge-request': '1', ...lang };

/** The save API's answer, or a refusal in its form (network, or a page that is not the API's). */
export async function call(path, body) {
  try {
    const res = await fetch(`../api${path}`, body === undefined ? { cache: 'no-store', headers: lang } : { method: 'POST', cache: 'no-store', headers: { ...headers, ...editionHeaders(`../api${path}`) }, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    // The edition is not at this address any more (session.mjs editionGone): said above the page.
    editionGone(data);
    return data?.wge === 1 ? data : { ok: false, reason: 'blocked' };
  } catch {
    return { ok: false, reason: 'network' };
  }
}

const IMAGE_TYPES = 'image/jpeg,image/png,image/webp,image/gif';
const PDF_TYPES = 'application/pdf,.pdf';
const isPdf = (file) => file.type === 'application/pdf' || /\.pdf$/i.test(file.name);

/**
 * Uploads `file` as the fields do: a picture made smaller first (blog.md §11, to `maxSide`), a PDF as it
 * is, each with its own name (media.md §2.2). With `share` (a picture for sharing), made a JPEG or a PNG,
 * never a WebP (media.md §10.2 の 3). The server's answer, or { ok: false, words } saying why not.
 */
export async function upload(file, { kind = isPdf(file) ? 'document' : 'image', maxSide, share = false } = {}) {
  let blob = file;
  if (kind === 'document') {
    if (!isPdf(file)) return { ok: false, words: words('media.upload.not-pdf') };
    if (file.size > IMAGE_MAX) return { ok: false, words: words('media.upload.pdf-too-large-here') };
  } else {
    try {
      blob = await imageForUpload(file, maxSide, { webp: !share });
    } catch {
      return { ok: false, words: words('media.upload.not-image') };
    }
    if (blob.size > IMAGE_MAX) return { ok: false, words: words('media.upload.too-large-here') };
  }
  const res = await call('/media', { data: await base64Of(blob), ...(kind === 'document' ? { kind } : {}), name: uploadName(file) });
  if (res.ok === true && typeof res.src === 'string') return res;
  const why = typeof res.message === 'string' && res.message !== '' ? res.message : uploadRefusal(res, kind) ?? words(res.reason === 'network' ? 'media.upload.network' : 'media.upload.failed');
  return { ...res, ok: false, words: why };
}

// ------------------------------------------------------------ the tiles

/** A tile: the picture as it is, shown small (no smaller copies are made, media.md §2.5), or a PDF's mark; its name. */
function tile(f, current, onPick) {
  const thumb = f.kind === 'image'
    ? h('img', { src: f.src, alt: '', loading: 'lazy', decoding: 'async', ...(f.width && f.height ? { width: String(f.width), height: String(f.height) } : {}) })
    : text('span', 'media-pdf', 'PDF');
  const button = h('button', { type: 'button', class: 'media-tile', title: shownName(f), onclick: () => onPick(f) },
    h('span', { class: 'media-thumb' }, thumb),
    text('span', 'media-name', shownName(f)),
    text('span', 'media-meta', f.kind === 'document' ? sizeWords(f.bytes) : dimensionWords(f) || sizeWords(f.bytes)));
  button.setAttribute('aria-label', tileLabel(f, current));
  if (isValueOf(current, f)) {
    button.setAttribute('aria-current', 'true');
    button.prepend(text('span', 'media-current', words('media.current')));
  }
  return h('li', {}, button);
}

/**
 * A grid of tiles PAGE_SIZE at a time, with 「さらに表示」, the count and what is said when none is
 * shown; draw() again with new files or words keeps nothing of before.
 */
function grid({ onPick, current = '' }) {
  const count = h('p', { class: 'media-count', 'aria-live': 'polite' });
  const list = h('ul', { class: 'media-grid' });
  const empty = h('p', { class: 'media-empty', hidden: true });
  const more = h('button', { type: 'button', class: 'media-more', hidden: true });
  let shown = [];
  let upTo = PAGE_SIZE;
  const fill = () => {
    list.replaceChildren(...shown.slice(0, upTo).map((f) => tile(f, current, onPick)));
    const left = shown.length - Math.min(upTo, shown.length);
    more.hidden = left <= 0;
    more.textContent = words('media.more', { count: left });
  };
  more.addEventListener('click', () => {
    const first = upTo;
    upTo += PAGE_SIZE;
    fill();
    // The keyboard goes on to the first tile added.
    list.children[first]?.querySelector('button')?.focus();
  });
  return {
    el: h('div', { class: 'media-list' }, count, list, empty, more),
    draw(files, { query, kind, all }) {
      shown = files;
      upTo = PAGE_SIZE;
      count.textContent = all === 0 ? '' : countWords(files.length, all);
      empty.hidden = files.length > 0;
      empty.textContent = files.length > 0 ? '' : emptyWords({ all, query, kind });
      fill();
    },
    firstTile: () => list.querySelector('button'),
  };
}

// ------------------------------------------------------------ the window to choose one

/**
 * Opens the window to choose an uploaded picture (`kind` 'image') or PDF ('document'), or to upload a
 * new one there (to `maxSide`). `current` is the field's value now, marked 「選択中」. Resolves with what
 * was chosen ({ file, src, width?, height?, name } as an upload's answer, media-library-core.mjs
 * chosenValue) or null when closed; the keyboard goes back to `opener`. With `share` (a picture for
 * sharing), no WebP is shown, one uploaded there is not made one, and the window says so (media.md §10).
 */
export function chooseMedia({ kind = 'image', current = '', maxSide, opener = document.activeElement, target = kind, share = false } = {}) {
  return new Promise((resolve) => {
    const titleId = `media-title-${Math.random().toString(36).slice(2)}`;
    const title = h('h2', { id: titleId, tabindex: '-1', text: words(kind === 'document' ? 'media.choose.document' : 'media.choose.image') });
    const filter = h('input', { type: 'search', autocomplete: 'off', spellcheck: 'false' });
    const filterId = `${titleId}-filter`;
    filter.id = filterId;
    const file = h('input', { type: 'file', accept: kind === 'document' ? PDF_TYPES : IMAGE_TYPES, hidden: true, tabindex: '-1' });
    const add = h('button', { type: 'button', text: words('media.add'), onclick: () => file.click() });
    const line = h('p', { class: 'posts-status', role: 'status', 'aria-live': 'polite' });
    const cancel = h('button', { type: 'button', text: words('common.cancel'), onclick: () => close(null) });
    let files = [];
    let done = false;
    const close = (value) => {
      if (done) return;
      done = true;
      dialog.close();
      dialog.remove();
      opener?.focus?.();
      resolve(value);
    };
    const pick = (f) => close(chosenValue(f, target));
    const tiles = grid({ onPick: pick, current });
    const draw = () => {
      const all = filterFiles(files, { kind, share });
      tiles.draw(filterFiles(all, { query: filter.value, kind }), { query: filter.value, kind, all: all.length });
    };
    // data-keeps-editing: in the editor, a click here leaves the link box open and the words being edited (editor.mjs).
    const dialog = h('dialog', { class: 'media-dialog', 'aria-labelledby': titleId, 'data-keeps-editing': '' },
      h('div', { class: 'media-dialog-head' }, title, cancel),
      h('div', { class: 'media-tools' },
        h('div', { class: 'media-filter' }, h('label', { for: filterId, text: words('media.filter') }), filter),
        h('div', { class: 'media-add' }, add, file)),
      ...(share ? [h('p', { class: 'media-share-note', text: shareNote() })] : []),
      line,
      tiles.el);
    dialog.addEventListener('cancel', (e) => {
      e.preventDefault();
      close(null);
    });
    filter.addEventListener('input', draw);
    file.addEventListener('change', async () => {
      const chosen = file.files?.[0];
      file.value = '';
      if (!chosen) return;
      add.disabled = true;
      status(line, words(kind === 'document' ? 'media.uploading-document' : 'media.uploading-image'));
      const res = await upload(chosen, { kind, maxSide, share });
      add.disabled = false;
      if (!res.ok) {
        status(line, res.words, 'error');
        return;
      }
      // Uploaded here, it is what was chosen (as 「画像を選択…」 does).
      const uploaded = readFiles({ ok: true, files: [{ file: res.src.slice('../media/'.length), src: res.src, name: uploadName(chosen), width: res.width, height: res.height }] })?.[0];
      if (uploaded) pick(uploaded);
      else status(line, words('media.upload.failed'), 'error');
    });
    document.body.append(dialog);
    dialog.showModal();
    // The keyboard in the words to look for, but where a finger types (the screen's keyboard would cover the tiles).
    if (matchMedia('(pointer: fine)').matches) filter.focus();
    else title.focus();
    status(line, words('media.loading'));
    call('/media').then((res) => {
      if (done) return;
      const read = readFiles(res);
      if (read === null) {
        status(line, listRefusal(res), 'error');
        tiles.draw([], { query: '', kind, all: 0 });
        return;
      }
      files = read;
      status(line, '');
      draw();
    });
  });
}

// ------------------------------------------------------------ the media page (media.html)

/**
 * The media page: every uploaded file, to look for by name and kind, upload more, and see one's
 * details, where it is used, and delete it when nothing uses it (editors and admins; media.md §4.3).
 * `canDelete` says whether the one signed in may (null: no accounts here, the server decides).
 */
export async function mediaPage({ root, line, canDelete = null }) {
  let files = [];
  let deletable = true;
  const filter = h('input', { type: 'search', id: 'media-filter', autocomplete: 'off', spellcheck: 'false' });
  const kind = h('select', { id: 'media-kind' }, h('option', { value: 'all', text: words('media.kind.all') }), h('option', { value: 'image', text: words('media.kind.image') }), h('option', { value: 'document', text: 'PDF' }));
  const file = h('input', { type: 'file', accept: `${IMAGE_TYPES},${PDF_TYPES}`, multiple: true, hidden: true, tabindex: '-1' });
  const add = h('button', { type: 'button', class: 'primary', text: words('media.add'), onclick: () => file.click() });
  const tiles = grid({ onPick: (f) => details(f) });
  const draw = () => tiles.draw(filterFiles(files, { query: filter.value, kind: kind.value }), { query: filter.value, kind: kind.value, all: files.filter((f) => kind.value === 'all' || f.kind === kind.value).length });
  root.replaceChildren(
    h('div', { class: 'media-tools' },
      h('div', { class: 'media-filter' }, h('label', { for: 'media-filter', text: words('media.filter') }), filter),
      h('div', { class: 'media-kind' }, h('label', { for: 'media-kind', text: words('media.kind.label') }), kind),
      h('div', { class: 'media-add' }, add, file)),
    tiles.el);
  filter.addEventListener('input', draw);
  kind.addEventListener('change', draw);

  async function load() {
    const res = await call('/media');
    const read = readFiles(res);
    if (read === null) {
      status(line, listRefusal(res), 'error');
      return false;
    }
    files = read;
    deletable = res.deletable !== false;
    draw();
    return true;
  }

  file.addEventListener('change', async () => {
    const chosen = [...(file.files ?? [])];
    file.value = '';
    if (chosen.length === 0) return;
    add.disabled = true;
    const failed = [];
    for (const [i, one] of chosen.entries()) {
      status(line, chosen.length === 1 ? words('media.uploading-one', { name: uploadName(one) }) : words('media.uploading-many', { count: chosen.length, nth: i + 1 }));
      const res = await upload(one);
      if (!res.ok) failed.push(words('media.upload.failed-one', { name: uploadName(one), why: res.words }));
    }
    add.disabled = false;
    await load();
    const ok = chosen.length - failed.length;
    const done = words('media.uploaded', { count: ok });
    if (failed.length === 0) status(line, done, 'ok');
    else status(line, [ok > 0 ? done : '', words('media.not-uploaded', { count: failed.length, files: failed.join(' ') })].filter(Boolean).join(words('common.sentence.separator')), 'error');
  });

  // One file's details in a window: what it is, where it is used, and deleting it.
  function details(f) {
    const opener = document.activeElement;
    const titleId = 'media-detail-title';
    const preview = f.kind === 'image' ? h('img', { src: f.src, alt: '', ...(f.width && f.height ? { width: String(f.width), height: String(f.height) } : {}) }) : text('span', 'media-pdf', 'PDF');
    const facts = h('dl', { class: 'media-facts' },
      ...[
        [words('media.fact.name'), shownName(f)],
        [words('media.kind.label'), f.kind === 'document' ? 'PDF' : words('media.kind.image')],
        [words('media.fact.size'), sizeWords(f.bytes)],
        ...(dimensionWords(f) ? [[words('media.fact.dimensions'), words('media.fact.pixels', { size: dimensionWords(f) })]] : []),
        [words('media.fact.date'), dateWords(f.at)],
        [words('media.fact.usage'), usageSummary(f)],
      ].map(([k, v]) => h('div', {}, text('dt', '', k), text('dd', '', v))));
    const lines = usageLines(f);
    const uses = lines.length > 0 ? h('ul', { class: 'media-uses' }, ...lines.map((l) => text('li', '', l))) : null;
    const said = h('p', { class: 'posts-status', role: 'status', 'aria-live': 'polite' });
    const close = h('button', { type: 'button', text: words('common.close') });
    const actions = h('div', { class: 'media-actions' });
    const why = cannotDelete(f);
    const mayDelete = deletable && canDelete !== false;
    const remove = h('button', { type: 'button', class: 'danger needs-publish', text: words('media.delete.button'), disabled: why !== null });
    if (why !== null) remove.setAttribute('aria-describedby', 'media-cannot');
    if (mayDelete) actions.append(remove);
    actions.append(close);
    const dialog = h('dialog', { class: 'media-dialog media-detail', 'aria-labelledby': titleId },
      h('h2', { id: titleId, text: shownName(f) }),
      h('div', { class: 'media-preview' }, preview),
      facts,
      uses,
      mayDelete && why !== null ? h('p', { class: 'posts-hint', id: 'media-cannot', text: why }) : null,
      // A writer sees no button: said why, so it is not looked for.
      deletable && canDelete === false ? h('p', { class: 'posts-hint', text: words('media.delete.who') }) : null,
      said,
      actions);
    const shut = () => {
      dialog.close();
      dialog.remove();
      opener?.focus?.();
    };
    close.addEventListener('click', shut);
    dialog.addEventListener('cancel', (e) => {
      e.preventDefault();
      shut();
    });
    // Asked in place (no second window): the question, then 「完全に削除」 or 「キャンセル」.
    remove.addEventListener('click', () => {
      const yes = h('button', { type: 'button', class: 'danger', text: words('media.delete.button') });
      const no = h('button', { type: 'button', text: words('common.cancel') });
      const question = text('p', 'media-question', deleteQuestion(f));
      actions.replaceChildren(yes, no);
      actions.before(question);
      no.addEventListener('click', () => {
        question.remove();
        actions.replaceChildren(remove, close);
        remove.focus();
      });
      yes.addEventListener('click', async () => {
        yes.disabled = true;
        no.disabled = true;
        const res = await call(`/media/${f.file}/delete`, {});
        if (res.ok === true) {
          shut();
          await load();
          status(line, words('media.delete.done', { name: shownName(f) }), 'ok');
          tiles.firstTile()?.focus();
          return;
        }
        const refused = deleteRefusal(res);
        if (refused !== null) {
          shut();
          await load();
          status(line, refused, 'error');
          return;
        }
        yes.disabled = false;
        no.disabled = false;
        status(said, typeof res.message === 'string' && res.message !== '' ? res.message : words('media.delete.failed'), 'error');
      });
      no.focus();
    });
    document.body.append(dialog);
    dialog.showModal();
    close.focus();
  }

  status(line, words('media.loading'));
  if (await load()) status(line, '');
}
