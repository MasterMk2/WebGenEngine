// The window 「プラグインとしてエクスポート」 of the list of pages (docs/design/nocode-plugins.md §4.3):
// the published parts the site's people made and the site's data types, chosen, taken out as a plugin
// (a zip) another site imports on its list of plugins. What it decides is plugin-export-core.mjs; the
// server checks the plugin as the site it goes to will (PluginFiles). Loaded when first opened.

import { exportRefusalWords, exportWarnings, pluginIdFor } from './plugin-export-core.mjs';

const el = (tag, props = {}, kids = []) => {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...kids);
  return e;
};

const headers = { 'content-type': 'application/json', 'x-wge-request': '1' };

/** Opens the window: `ctx` { opener (the button, focused again when it closes), status (the list's line) }. */
export async function openExportDialog(ctx) {
  let info = null;
  try {
    const res = await fetch('../api/plugin-files', { cache: 'no-store' });
    info = await res.json();
  } catch {
    info = null;
  }
  if (info?.wge !== 1 || info.ok !== true) {
    ctx.status(typeof info?.message === 'string' ? info.message : 'エクスポートできるものを読み込めませんでした。開き直してください。', 'error');
    return;
  }
  const dialog = el('dialog', { className: 'align-dialog parts-dialog plugin-export' });
  dialog.setAttribute('aria-labelledby', 'plugin-export-title');
  const close = el('button', { type: 'button', textContent: 'キャンセル' });
  close.addEventListener('click', () => dialog.close());
  dialog.addEventListener('close', () => {
    dialog.remove();
    ctx.opener?.focus?.();
  });
  const intro = el('p', { className: 'note', textContent: '選んだ共通パーツとデータの種類を、ほかのサイトの「プラグイン」でインポートできる zip ファイルにします。共通パーツは公開中の内容が入り、使っている画像も含まれます。' });

  const name = el('input', { id: 'plugin-name', type: 'text', maxLength: 60, autocomplete: 'off', required: true });
  const nameField = el('div', { className: 'field' }, [el('label', { htmlFor: 'plugin-name', textContent: 'プラグインの名前' }), name]);
  const description = el('input', { id: 'plugin-description', type: 'text', maxLength: 300, autocomplete: 'off' });
  const descriptionField = el('div', { className: 'field' }, [el('label', { htmlFor: 'plugin-description', textContent: '説明（省略可）' }), description]);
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
    el('summary', {}, ['ソースでの名前：', idShown, '（変更する）']),
    el('div', { className: 'field' }, [el('label', { htmlFor: 'plugin-id', textContent: 'ソースでの名前（英小文字で始まる英小文字・数字・ハイフン、32 文字まで）' }), idInput]),
    el('div', { className: 'field' }, [el('label', { htmlFor: 'plugin-version', textContent: 'バージョン（同じ名前でもう一度エクスポートするときは数字を上げます）' }), version]),
    el('p', { className: 'note', textContent: 'インポートしたサイトで、プラグインを見分ける名前です。同じ名前のプラグインをもう一度インポートすると、新しいバージョンに置き換わります。' }),
  ]);

  // The parts: the published ones, all chosen at first; one never published cannot go (§4.3).
  const partBoxes = info.parts.map((p, i) => {
    const box = el('input', { type: 'checkbox', id: `export-part-${i}`, checked: p.published, disabled: !p.published });
    box.dataset.name = p.name;
    const note = p.published ? '' : '（まだ公開していません。公開するとエクスポートできます）';
    return el('li', {}, [box, el('label', { htmlFor: box.id, textContent: `${p.label}${note}` })]);
  });
  const parts = el('fieldset', { className: 'form-choices' }, [el('legend', { textContent: '共通パーツ' }), el('ul', { className: 'align-choices' }, partBoxes)]);
  // The site's data types: chosen at first where a part chosen has a list of one.
  const used = new Set(info.parts.filter((p) => p.published).flatMap((p) => p.types ?? []));
  const typeBoxes = (info.types ?? []).map((t, i) => {
    const box = el('input', { type: 'checkbox', id: `export-type-${i}`, checked: used.has(t.id) });
    box.dataset.id = t.id;
    return el('li', {}, [box, el('label', { htmlFor: box.id, textContent: t.label })]);
  });
  const types = typeBoxes.length === 0 ? null : el('fieldset', { className: 'form-choices' }, [el('legend', { textContent: 'データの種類' }), el('ul', { className: 'align-choices' }, typeBoxes)]);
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
  const save = el('button', { type: 'submit', className: 'primary', textContent: 'エクスポート' });
  const form = el('form', { className: 'parts-form' }, [nameField, descriptionField, more, parts, ...(types ? [types] : []), warnings, said, el('div', { className: 'align-actions' }, [save, close])]);
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    said.textContent = '';
    const { parts: p, types: t } = chosen();
    if (name.value.trim() === '') {
      said.textContent = 'プラグインの名前を入力してください。';
      name.focus();
      return;
    }
    if (p.length === 0 && t.length === 0) {
      said.textContent = 'エクスポートする共通パーツかデータの種類を 1 つ以上選んでください。';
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
        ctx.status(`プラグイン「${name.value.trim()}」をダウンロードしました（${file}）。別のサイトの「プラグイン」→「プラグインをインポート」で、この zip ファイルを選択します。`, 'ok');
        return;
      }
      const data = await res.json().catch(() => null);
      said.textContent = (data?.wge === 1 ? exportRefusalWords(data) ?? data.message : null) ?? 'エクスポートできませんでした。もう一度押してください。';
      if (data?.problem?.key === 'id' || data?.problem?.key === 'pluginVersion') more.open = true;
    } catch {
      said.textContent = 'サーバーに接続できませんでした。もう一度押してください。';
    } finally {
      save.disabled = false;
    }
  });
  dialog.append(el('h2', { id: 'plugin-export-title', textContent: 'プラグインとしてエクスポート' }), intro, form);
  document.body.append(dialog);
  dialog.showModal();
  name.focus();
  showId();
  warn();
}
