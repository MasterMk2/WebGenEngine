// A blog post's featured picture in the editor's right panel, while no block is selected, after its
// categories and tags (docs/design/blog.md §15; editor-ux.md §5, "記事の設定"). Chosen as an Image block's
// picture is (「画像を選択…」 sends one, 「メディアから選択…」 takes one sent before) and saved at once with
// the post's title, date and description (POST …/meta), as they are. Loaded by editor.mjs only for a post:
// a front that does not pass this file, or the media's, leaves the editor as it was.

import { featuredHint, featuredName, featuredRefusal, featuredSaved, featuredSrc } from './featured-core.mjs';
import { editionHeaders } from './edition-core.mjs';
import { editionGone } from './session.mjs';
import { words, wordsLang } from './words.mjs';

const headers = { 'content-type': 'application/json', 'x-wge-request': '1', 'x-wge-lang': wordsLang() };

// The API's answer, or a refusal in the same form (network, or a page that is not the API's).
async function call(path, body) {
  try {
    const res = await fetch(`../api${path}`, { method: 'POST', cache: 'no-store', headers: { ...headers, ...editionHeaders(`../api${path}`) }, body: JSON.stringify(body) });
    const data = await res.json().catch(() => null);
    // The edition is not at this address any more (session.mjs editionGone): said above the page.
    editionGone(data);
    return data?.wge === 1 ? data : { ok: false, reason: 'blocked' };
  } catch {
    return { ok: false, reason: 'network' };
  }
}

const el = (tag, props = {}, ...children) => {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...children);
  return e;
};

/**
 * The field for the post `pageId`, whose featured picture's name is `initial` ('' for none), or null
 * where the media's module cannot be read. `metaBody()` is the post's title, date and description as
 * the toolbar has them (null when they cannot be saved); `published()` and `canPublish()` are asked each
 * time it is drawn (a writer may not change a published post's: the server refuses it too).
 * `status(text, kind)` is the editor's line at the bottom.
 */
export async function featuredPanel({ pageId, initial, metaBody, status, published, canPublish }) {
  const media = await import('./media-library.mjs').catch(() => null);
  if (media === null) return null;
  let saved = featuredSrc(initial) === '' ? '' : initial;
  let busy = false;

  const preview = el('img', { alt: '', hidden: true, className: 'post-featured-img' });
  const none = el('p', { className: 'note post-featured-none', textContent: words('editor-aux.featured.none') });
  const choose = el('button', { type: 'button' });
  const pick = el('button', { type: 'button', textContent: words('editor-aux.featured.pick-media') });
  const clear = el('button', { type: 'button', textContent: words('editor-aux.featured.delete') });
  const file = el('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp,image/gif', hidden: true, tabIndex: -1 });
  const hint = el('p', { className: 'note', id: 'post-featured-hint' });
  hint.setAttribute('aria-live', 'polite');
  for (const b of [choose, pick]) b.setAttribute('aria-describedby', 'post-featured-hint');
  const root = el('fieldset', { className: 'term-group post-featured' }, el('legend', { textContent: words('editor-aux.featured.legend') }),
    el('div', { className: 'post-featured-box' }, preview, none), el('div', { className: 'entry-image-buttons' }, choose, pick, clear, file), hint);
  // A picture that does not come: its name instead.
  preview.addEventListener('error', () => {
    preview.hidden = true;
    none.hidden = false;
    none.textContent = saved;
  });

  const locked = () => published() && !canPublish();
  let drawnState = '';

  function draw() {
    const off = locked();
    drawnState = `${off}|${published()}`;
    const src = featuredSrc(saved);
    if (src !== '' && preview.getAttribute('src') !== src) preview.src = src;
    preview.hidden = src === '';
    none.hidden = src !== '';
    none.textContent = words('editor-aux.featured.none');
    choose.textContent = words(saved === '' ? 'editor-aux.featured.choose' : 'editor-aux.featured.change');
    clear.hidden = saved === '';
    for (const b of [choose, pick, clear]) b.disabled = off || busy;
    hint.textContent = off ? words('editor-aux.featured.locked-hint') : featuredHint(saved);
  }

  // Saved with the title, date and description the toolbar has (the server keeps them as they are).
  async function save(name) {
    const body = metaBody();
    if (body === null) {
      status(featuredRefusal({ reason: 'invalid-title' }), 'error');
      return;
    }
    busy = true;
    draw();
    const res = await call(`/pages/${encodeURIComponent(pageId)}/meta`, { ...body, featured: name });
    busy = false;
    if (res.ok === true) {
      saved = typeof res.meta?.featured === 'string' ? res.meta.featured : '';
      status(featuredSaved(saved, published()), 'ok');
    } else {
      status(featuredRefusal(res), 'error');
    }
    draw();
  }

  choose.addEventListener('click', () => file.click());
  file.addEventListener('change', async () => {
    const picked = file.files?.[0];
    file.value = '';
    if (!picked) return;
    status(words('editor-aux.featured.uploading'));
    // Shared as the post's picture (og:image), so a JPEG or a PNG, never a WebP (media.md §10.2 の 3).
    const res = await media.upload(picked, { kind: 'image', share: true });
    const name = res.ok === true ? featuredName(res.src) : null;
    if (name === null) {
      status(res.words ?? featuredRefusal(res), 'error');
      return;
    }
    await save(name);
  });
  pick.addEventListener('click', async () => {
    const chosen = await media.chooseMedia({ kind: 'image', current: featuredSrc(saved), opener: pick, share: true });
    if (!chosen) return;
    const name = featuredName(chosen.src);
    if (name === null) {
      status(featuredRefusal({ reason: 'invalid-featured' }), 'error');
      return;
    }
    if (name !== saved) await save(name);
  });
  clear.addEventListener('click', async () => {
    // Its button goes with it: the focus stays in the field.
    choose.focus();
    await save('');
  });
  draw();
  return {
    element: root,
    /** Drawn again when whether it is published has changed (publishing, taking it back); else left. */
    update: () => {
      if (`${locked()}|${published()}` !== drawnState) draw();
    },
  };
}
