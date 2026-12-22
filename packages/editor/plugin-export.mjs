// The window 「プラグインとしてエクスポート」 of the list of pages (docs/design/nocode-plugins.md §4.3):
// the published parts the site's people made and the site's data types, chosen, taken out as a plugin
// (a zip) another site imports on its list of plugins. What it decides is plugin-export-core.mjs; the
// server checks the plugin as the site it goes to will (PluginFiles). Loaded when first opened.

import { exportRefusalWords, exportWarnings, partNote, pluginIdFor } from './plugin-export-core.mjs';
import { words, wordsLang, wordsParts } from './words.mjs';

const el = (tag, props = {}, kids = []) => {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...kids);
  return e;
};

const langHeader = { 'x-wge-lang': wordsLang() };
const headers = { 'content-type': 'application/json', 'x-wge-request': '1', ...langHeader };

/** Opens the window: `ctx` { opener (the button, focused again when it closes), status (the list's line) }. */
export async function openExportDialog(ctx) {
  let info = null;
  try {
    const res = await fetch('../api/plugin-files', { cache: 'no-store', headers: langHeader });
    info = await res.json();
  } catch {
    info = null;
  }
  if (info?.wge !== 1 || info.ok !== true) {
    ctx.status(typeof info?.message === 'string' ? info.message : words('plugin-export.unread'), 'error');
    return;
  }
  const dialog = el('dialog', { className: 'align-dialog parts-dialog plugin-export' });
  dialog.setAttribute('aria-labelledby', 'plugin-export-title');
  const close = el('button', { type: 'button', textContent: words('common.cancel') });
  close.addEventListener('click', () => dialog.close());
  dialog.addEventListener('close', () => {
    dialog.remove();
    ctx.opener?.focus?.();
  });
  const intro = el('p', { className: 'note', textContent: words('plugin-export.intro') });

  const name = el('input', { id: 'plugin-name', type: 'text', maxLength: 60, autocomplete: 'off', required: true });
  const nameField = el('div', { className: 'field' }, [el('label', { htmlFor: 'plugin-name', textContent: words('plugin-export.field.plugin-name') }), name]);
  const description = el('input', { id: 'plugin-description', type: 'text', maxLength: 300, autocomplete: 'off' });
  const descriptionField = el('div', { className: 'field' }, [el('label', { htmlFor: 'plugin-description', textContent: words('plugin-export.field.description-optional') }), description]);
  // The id and the version, made from the name: folded, as the part's English name is (§3.4).
  const idInput = el('input', { id: 'plugin-id', type: 'text', maxLength: 32, autocomplete: 'off', spellcheck: false });
  idInput.setAttribute('autocapitalize', 'off');
  const version = el('input', { id: 'plugin-version', type: 'text', maxLength: 32, autocomplete: 'off', value: '1.0.0', spellcheck: false });
  const idShown = el('code', {});
  let idTyped = false;
  const showId = () => {
    if (!idTyped) idInput.value = pluginIdFor(name.value);
    idShown.textContent = idInput.value;
  };
  name.addEventListener('input', showId);
  idInput.addEventListener('input', () => {
    idTyped = idInput.value.trim() !== '';
    idShown.textContent = idInput.value;
  });
  const more = el('details', { className: 'parts-name-more' }, [
    el('summary', {}, wordsParts('plugin-export.id.shown', { id: idShown })),
    el('div', { className: 'field' }, [el('label', { htmlFor: 'plugin-id', textContent: words('plugin-export.id.label') }), idInput]),
    el('div', { className: 'field' }, [el('label', { htmlFor: 'plugin-version', textContent: words('plugin-export.version.label') }), version]),
    el('p', { className: 'note', textContent: words('plugin-export.id.note') }),
  ]);

  // The parts: the published ones, all chosen at first; one never published cannot go (§4.3).
  const partBoxes = info.parts.map((p, i) => {
    const box = el('input', { type: 'checkbox', id: `export-part-${i}`, checked: p.published, disabled: !p.published });
    box.dataset.name = p.name;
    return el('li', {}, [box, el('label', { htmlFor: box.id, textContent: `${p.label}${partNote(p)}` })]);
  });
  const parts = el('fieldset', { className: 'form-choices' }, [el('legend', { textContent: words('plugin-export.field.parts') }), el('ul', { className: 'align-choices' }, partBoxes)]);
  // The site's data types: chosen at first where a part chosen has a list of one.
  const used = new Set(info.parts.filter((p) => p.published).flatMap((p) => p.types ?? []));
  const typeBoxes = (info.types ?? []).map((t, i) => {
    const box = el('input', { type: 'checkbox', id: `export-type-${i}`, checked: used.has(t.id) });
    box.dataset.id = t.id;
    return el('li', {}, [box, el('label', { htmlFor: box.id, textContent: t.label })]);
  });
  const types = typeBoxes.length === 0 ? null : el('fieldset', { className: 'form-choices' }, [el('legend', { textContent: words('plugin-export.field.types') }), el('ul', { className: 'align-choices' }, typeBoxes)]);
  const chosen = () => ({
    parts: [...dialog.querySelectorAll('input[data-name]')].filter((b) => b.checked).map((b) => b.dataset.name),
    types: [...dialog.querySelectorAll('input[data-id]')].filter((b) => b.checked).map((b) => b.dataset.id),
  });
  const warnings = el('ul', { className: 'plugin-export-warnings' });
  const warn = () => {
    const { parts: p, types: t } = chosen();
    warnings.replaceChildren(...exportWarnings(info, p, t).map((w) => el('li', { className: 'note', textContent: w })));
  };
  dialog.addEventListener('change', warn);
  const said = el('p', { className: 'problem' });
  said.setAttribute('aria-live', 'polite');
  const save = el('button', { type: 'submit', className: 'primary', textContent: words('plugin-export.run') });
  const form = el('form', { className: 'parts-form' }, [nameField, descriptionField, more, parts, ...(types ? [types] : []), warnings, said, el('div', { className: 'align-actions' }, [save, close])]);
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    said.textContent = '';
    const { parts: p, types: t } = chosen();
    if (name.value.trim() === '') {
      said.textContent = words('plugin-export.need-name');
      name.focus();
      return;
    }
    if (p.length === 0 && t.length === 0) {
      said.textContent = words('plugin-export.need-choice');
      return;
    }
    save.disabled = true;
    try {
      const res = await fetch('../api/plugin-files/export', { method: 'POST', cache: 'no-store', headers, body: JSON.stringify({ id: idInput.value.trim(), name: name.value.trim(), description: description.value.trim(), pluginVersion: version.value.trim(), parts: p, types: t }) });
      if (res.ok && (res.headers.get('content-type') ?? '').startsWith('application/zip')) {
        const blob = await res.blob();
        const file = /filename="([A-Za-z0-9._-]+)"/.exec(res.headers.get('content-disposition') ?? '')?.[1] ?? 'plugin.zip';
        const url = URL.createObjectURL(blob);
        const a = Object.assign(document.createElement('a'), { href: url, download: file, hidden: true });
        document.body.append(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 60_000);
        dialog.close();
        ctx.status(words('plugin-export.done', { name: name.value.trim(), file }), 'ok');
        return;
      }
      const data = await res.json().catch(() => null);
      said.textContent = (data?.wge === 1 ? exportRefusalWords(data) ?? data.message : null) ?? words('plugin-export.failed');
      if (data?.problem?.key === 'id' || data?.problem?.key === 'pluginVersion') more.open = true;
    } catch {
      said.textContent = words('plugin-export.no-server');
    } finally {
      save.disabled = false;
    }
  });
  dialog.append(el('h2', { id: 'plugin-export-title', textContent: words('plugin-export.heading') }), intro, form);
  document.body.append(dialog);
  dialog.showModal();
  name.focus();
  showId();
  warn();
}
