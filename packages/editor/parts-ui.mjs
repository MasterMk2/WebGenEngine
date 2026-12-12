// The editor's screens for the site's own parts (nocode-plugins.md §3): the window that saves a chosen
// block as a part, and the settings of a Part chosen in a page. What they decide is parts-core.mjs;
// the editor gives what they act with (`ctx`), so that this module is loaded on its own and an editor
// without it stays as it was.

import { blockProblem, blockWord, definitionFrom, fillIndex, fillUsed, headOf, isUserPartId, labelOk, nameFor, nameOk, partIdOf, partNode, slotCandidates, SLOT_IDS, slotLabels, SLOT_MAX, slotsOf, SLOT_WORDS, wordsOf } from './parts-core.mjs';

const el = (tag, props = {}, kids = []) => {
  const e = Object.assign(document.createElement(tag), props);
  e.append(...kids);
  return e;
};

/**
 * The window 「共通パーツとして保存」 (§3.1): the slots chosen among the block's headings, paragraphs,
 * buttons and pictures (all at first), its name, and the English name made from it (changed under
 * 「ソースでの名前を変更」). Saving makes the part, publishes it where one may publish, and puts it in
 * the page in place of the block. `ctx`: { sf, parts, node, path, rows, canPublish, postJson, apply,
 * status, reload, opener }.
 */
export function openSaveDialog(ctx) {
  const { sf, node } = ctx;
  const dialog = el('dialog', { className: 'align-dialog parts-dialog' });
  dialog.setAttribute('aria-labelledby', 'parts-dialog-title');
  const title = el('h2', { id: 'parts-dialog-title', textContent: '共通パーツとして保存' });
  const problem = blockProblem(node);
  const close = el('button', { type: 'button', textContent: 'キャンセル' });
  close.addEventListener('click', () => dialog.close());
  dialog.addEventListener('close', () => {
    dialog.remove();
    ctx.opener?.focus?.();
  });
  if (problem) {
    dialog.append(title, el('p', { className: 'problem', textContent: problem.words }), el('div', { className: 'align-actions' }, [close]));
    document.body.append(dialog);
    dialog.showModal();
    close.focus();
    return;
  }
  const intro = el('p', { className: 'note', textContent: '選んだまとまりを、ほかのページにも置ける共通パーツにします。共通パーツを直すと、置いたすべてのページに反映されます。' });

  // The name, first: what the list and the insert menu call it.
  const label = el('input', { id: 'part-label', type: 'text', maxLength: 40, autocomplete: 'off', required: true });
  const labelField = el('div', { className: 'field' }, [el('label', { htmlFor: 'part-label', textContent: '共通パーツの名前' }), label]);
  const taken = new Set([...ctx.rows.keys()]);
  const nameInput = el('input', { id: 'part-name', type: 'text', maxLength: 32, autocomplete: 'off', spellcheck: false });
  nameInput.setAttribute('autocapitalize', 'off');
  const nameShown = el('code', {});
  let nameTyped = false;
  const showName = () => {
    if (!nameTyped) nameInput.value = nameFor(label.value, taken, blockWord(node), { part: true });
    nameShown.textContent = nameInput.value;
  };
  label.addEventListener('input', showName);
  nameInput.addEventListener('input', () => {
    nameTyped = nameInput.value.trim() !== '';
    nameShown.textContent = nameInput.value;
  });
  const nameMore = el('details', { className: 'parts-name-more' }, [
    el('summary', {}, ['ソースでの名前：', nameShown, '（変更する）']),
    el('div', { className: 'field' }, [el('label', { htmlFor: 'part-name', textContent: 'ソースでの名前（英小文字・数字・ハイフン、32 文字まで）' }), nameInput]),
    el('p', { className: 'note', textContent: 'ページのソースに <Part name="…"> と書かれる名前です。名前から作るので、ふつうは変更しなくてかまいません。' }),
  ]);

  // The slots: what may change on each page. All at first; one left out is the same on every page.
  const candidates = slotCandidates(node);
  const labels = slotLabels(candidates);
  const boxes = candidates.map((c, i) => {
    const box = el('input', { type: 'checkbox', checked: true, id: `part-slot-${i}` });
    const now = c.now === '' ? '' : `：${c.now}`;
    return { c, label: labels[i], box, row: el('li', {}, [box, el('label', { htmlFor: box.id, textContent: `${labels[i]}${now}` })]) };
  });
  const slotsHead = el('p', { className: 'parts-slots-head', textContent: candidates.length > 0 ? 'ページごとに変えられるところ（差し込み口）' : '' });
  const slotsNote = el('p', { className: 'note', textContent: candidates.length > 0
    ? '印を付けたところは、置いたページごとに文字や画像を変えられます。外したところは、どのページでも同じ内容になります。'
    : 'このまとまりには、ページごとに変えられる見出し・文章・ボタン・画像がありません。どのページでも同じ内容になります。' });
  const list = el('ul', { className: 'align-choices parts-slots' }, boxes.map((b) => b.row));
  const said = el('p', { className: 'problem' });
  said.setAttribute('aria-live', 'polite');
  const publishing = ctx.canPublish();
  const save = el('button', { type: 'submit', className: 'primary', textContent: publishing ? '保存して公開' : '下書きとして保存' });
  const after = el('p', { className: 'note', textContent: publishing
    ? '保存すると共通パーツを公開し、このページの選んだまとまりを共通パーツに置き換えます（このページは、公開するまで公開中のページに反映されません）。'
    : '公開する権限が無いため、共通パーツを下書きとして保存します。公開する権限のある人が公開すると、ページに置けるようになります。このページは変わりません。' });
  const form = el('form', { className: 'parts-form' }, [labelField, nameMore, slotsHead, slotsNote, list, after, said, el('div', { className: 'align-actions' }, [save, close])]);
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    said.textContent = '';
    const name = nameInput.value.trim();
    if (!labelOk(label.value)) {
      said.textContent = '共通パーツの名前を、1 行・40 文字以内で入力してください。書字方向を変える文字や表示されない文字は使えません。';
      label.focus();
      return;
    }
    if (!nameOk(name) || !isUserPartId(partIdOf(name)) || taken.has(name)) {
      said.textContent = taken.has(name) ? `ソースでの名前「${name}」は、ほかの共通パーツが使っています。別の名前にしてください。` : 'ソースでの名前は、英小文字で始まる英小文字・数字・ハイフンにしてください（header・footer・page などは使えません）。';
      nameMore.open = true;
      nameInput.focus();
      return;
    }
    save.disabled = true;
    let done;
    try {
      done = await saveAsPart(ctx, { label: label.value.trim(), name, chosen: boxes.filter((b) => b.box.checked), publishing });
    } catch (err) {
      done = { ok: false, words: `保存できませんでした（${err?.message ?? err}）。` };
    }
    save.disabled = false;
    if (done.ok) dialog.close();
    else said.textContent = done.words;
  });
  dialog.append(title, intro, form);
  document.body.append(dialog);
  dialog.showModal();
  label.focus();
  showName();
}

// Makes the part (its definition, its names), publishes it, and puts it in the page.
async function saveAsPart(ctx, { label, name, chosen, publishing }) {
  const { sf, parts } = ctx;
  const used = new Set();
  const slots = chosen.map((b) => {
    const slotName = nameFor(SLOT_IDS[b.c.type], used, 'item');
    used.add(slotName);
    return { path: b.c.path, name: slotName, label: b.label };
  });
  const def = definitionFrom(ctx.node, slots);
  const source = sf.serializeCanonical({ type: 'document', children: [def] });
  const bad = parts.definitionProblem(sf.parse(source));
  if (bad) return { ok: false, words: bad.message };
  const meta = { label, slots: slots.map((s) => ({ name: s.name, label: s.label })) };
  // The page must take the Part where the block is, before the part is made and published.
  const misfit = publishing ? ctx.canReplace(partNode(name, meta.slots)) : null;
  if (misfit) return { ok: false, words: `ここには共通パーツを置けないため、保存しませんでした（${misfit}）。` };
  const id = partIdOf(name);
  const made = await ctx.postJson(`../api/pages/${id}/load`, { initialSource: source, meta });
  // A part of that name made meanwhile (or in the bin) answers with its own draft: never written over.
  if (!made.ok || made.draft?.revision !== 0 || made.draft?.source !== source) {
    return { ok: false, words: made.ok ? `ソースでの名前「${name}」は、ほかの共通パーツ（ゴミ箱のものを含む）が使っています。別の名前にしてください。` : (made.message || '共通パーツを保存できませんでした。もう一度押してください。') };
  }
  if (!publishing) {
    await ctx.reload();
    ctx.status(`共通パーツ「${label}」を下書きとして保存しました。公開する権限のある人が「ページ一覧」の「共通パーツ」から公開すると、ページに置けるようになります`, 'ok');
    return { ok: true };
  }
  const published = await ctx.postJson(`../api/pages/${id}/publish`, { revision: 0 });
  await ctx.reload();
  if (!published.ok) {
    ctx.status(`共通パーツ「${label}」を下書きとして保存しましたが、公開できませんでした（${published.message || 'もう一度お試しください'}）。このページは変わっていません。「ページ一覧」の「共通パーツ」から公開できます`, 'error');
    return { ok: true };
  }
  const at = ctx.path;
  const parent = at.slice(0, -1);
  const put = ctx.apply((doc) => {
    sf.edit.remove(doc, at);
    sf.edit.insert(doc, parent, at.at(-1), partNode(name, meta.slots));
  }, at);
  if (put) ctx.status(`共通パーツ「${label}」を保存して公開し、このまとまりを共通パーツに置き換えました。ほかのページには、＋ の「共通パーツ」から置けます`, 'ok', { label: '元に戻す（置き換えだけ）', run: ctx.undo });
  return { ok: true };
}

/**
 * On a part's own page (v1's A6), a heading's, words', button's or picture's switch 「ページごとに変えられ
 * るようにする（差し込み口）」: on, it is a slot (its name to show; the source's under it for those who
 * read the source); off, it is the same on every page. `ctx`: { node, label (its name to show, when a
 * slot), sourceShown, live (a slot of the version published), twice (its name marks another block too),
 * full (no slot may be added: SLOT_MAX), onAdd, onRemove }.
 */
export function slotSwitch(ctx) {
  const { node } = ctx;
  const name = typeof node.props?.slot === 'string' ? node.props.slot : null;
  const what = SLOT_WORDS[node.type] ?? '部品';
  const box = el('input', { type: 'checkbox', id: 'slot-switch', checked: name !== null, disabled: name === null && ctx.full });
  box.addEventListener('change', () => (box.checked ? ctx.onAdd() : ctx.onRemove()));
  const row = el('div', { className: 'slot-switch-row' }, [box, el('label', { htmlFor: 'slot-switch', textContent: 'ページごとに変えられるようにする（差し込み口）' })]);
  const out = el('div', { className: 'slot-switch' }, [row]);
  if (name === null) {
    out.append(el('p', { className: 'note', textContent: ctx.full
      ? `差し込み口は 1 つの共通パーツに ${SLOT_MAX} 個までです。ほかの差し込み口を解除してから、チェックを付けてください。`
      : `チェックを付けると、この共通パーツを置いたページごとに、この${what}の内容を変えられるようになります。公開するまで、置いたページは変わりません。` }));
    return [out];
  }
  const said = el('p', { className: 'slot-switch-name' }, [`差し込み口の名前：${ctx.label ?? name}`]);
  if (ctx.sourceShown) said.append(' ', el('code', { textContent: `slot="${name}"` }));
  out.append(said);
  if (ctx.twice) {
    out.append(el('p', { className: 'problem', textContent: `ほかの部品にも同じ差し込み口「${ctx.label ?? name}」が付いています。このままでは保存できません。どちらかの差し込み口を解除してください。` }));
  }
  out.append(el('p', { className: 'note', textContent: ctx.live
    ? `置いたページごとに、この${what}の内容を変えられます。チェックを外して公開すると、各ページでこの差し込み口に入れた内容は表示されなくなります（ページのソースには残ります）。公開の前に、影響するページを確認できます。`
    : `置いたページごとに、この${what}の内容を変えられます（公開すると、置いたページで変えられるようになります）。` }));
  return [out];
}

/**
 * On a page (not a part's own), a block that marks a slot (written in its source, or brought from a part's
 * page): a page may not (the server refuses it, part-slot), so the way to take it off. `ctx`: { node,
 * sourceShown, onRemove, button }.
 */
export function pageSlotNote(ctx) {
  const name = ctx.node.props.slot;
  const words = el('p', { className: 'problem', textContent: 'この部品には差し込み口が付いています。差し込み口は共通パーツの中でだけ使えるため、このままではページを保存できません。' });
  if (ctx.sourceShown) words.append(' ', el('code', { textContent: `slot="${name}"` }));
  const off = ctx.button('差し込み口を解除', ctx.onRemove);
  return [el('div', { className: 'slot-switch' }, [words, el('div', {}, [off])])];
}

/**
 * The settings of a Part chosen in a page (§3.1): its name and state, each slot (what it holds here, a
 * picture's or a button's own fields, 元の内容に戻す), Fills its part does not have, and the ways to
 * the part and out of it. `ctx`: { sf, node, path, row, def, field, button, linkPicker, chooseImage,
 * setFill, revertFill, removeFill, detach, openPart }.
 */
export function partPanel(ctx) {
  const { node, row, def } = ctx;
  const out = [];
  const label = row?.label ?? node.props.name;
  // A plugin's part (nocode-plugins.md §4.1): the plugin decides its content; it is not opened here.
  const state = !row ? 'この名前の共通パーツはありません（削除されたか、名前が違います）。このままでは公開できません。'
    : row.plugin ? `プラグイン「${row.plugin.name}」の共通パーツです。内容はプラグインで決まっていて、ここでは編集できません。ページごとに変えられるのは、下の差し込み口だけです。`
      : !row.published ? 'この共通パーツはまだ公開されていません。公開するまで、このページを公開できません。'
        : '共通パーツの内容は、すべてのページで共通です。ページごとに変えられるのは、下の差し込み口だけです。';
  out.push(el('p', { className: 'part-name' }, [el('strong', { textContent: `「${label}」` }), el('span', { className: 'note', textContent: ` ${state}` })]));
  const slots = def ? slotsOf(ctx.sf.toJSON(def).children) : [];
  const slotLabel = (s) => row?.slots.find((m) => m.name === s.name)?.label ?? SLOT_WORDS[s.type] ?? s.name;
  for (const s of slots) {
    const i = fillIndex(node, s.name);
    const fill = i >= 0 ? node.children[i] : null;
    const box = el('div', { className: 'part-slot' });
    const changed = fillUsed(fill);
    const own = s.path.reduce((n, k) => n.children[k], ctx.sf.toJSON(def));
    const shown = s.type === 'Image' ? String(fill?.props?.src ?? own.props.src ?? '').split('/').pop() : headOf(wordsOf(fill && fill.children.length > 0 ? fill : own), 30);
    box.append(el('p', { className: 'part-slot-head' }, [el('strong', { textContent: slotLabel(s) }), el('span', { className: 'note', textContent: changed ? '（このページ用に変更）' : '（共通パーツの内容のまま）' })]));
    if (shown) box.append(el('p', { className: 'part-slot-now', textContent: shown }));
    if (s.type === 'Image') {
      box.append(ctx.button('画像を選択…', (e) => ctx.chooseImage(s.name, fill?.props?.src ?? own.props.src ?? '', e.currentTarget)));
      const alt = el('input', { type: 'text', value: fill?.props?.alt ?? own.props.alt ?? '', autocomplete: 'off', id: `slot-alt-${s.name}` });
      alt.addEventListener('change', () => ctx.setFill(s.name, 'alt', alt.value));
      box.append(ctx.field('代替テキスト（読み上げ用）', `slot-alt-${s.name}`, alt));
    } else if (s.type === 'Button') {
      const picker = ctx.linkPicker({ id: `slot-href-${s.name}`, value: fill?.props?.href ?? own.props.href ?? '', onChange: (v) => ctx.setFill(s.name, 'href', v) });
      if (picker) box.append(picker);
      box.append(el('p', { className: 'note', textContent: 'ボタンの文字は、プレビューのボタンをクリックしてそのまま入力できます。' }));
    } else {
      box.append(el('p', { className: 'note', textContent: 'プレビューの文字をクリックして、そのまま書き換えられます。' }));
    }
    if (changed) box.append(ctx.button('元の内容に戻す', () => ctx.revertFill(s.name)));
    out.push(box);
  }
  // A Fill whose slot the part no longer has: shown nowhere (§2.5), so it may go.
  node.children.forEach((c, i) => {
    if (c.type !== 'Fill' || slots.some((s) => s.name === c.props.slot) || !def) return;
    out.push(el('div', { className: 'part-slot' }, [
      el('p', { className: 'note', textContent: `「${c.props.slot}」は、この共通パーツにありません（入れた内容は表示されません）。` }),
      ctx.button('削除', () => ctx.removeFill(i), 'danger'),
    ]));
  });
  if (def && slots.length === 0) out.push(el('p', { className: 'note', textContent: 'この共通パーツには、ページごとに変えられるところがありません。' }));
  const actions = el('div', { className: 'table-actions' });
  if (row && !row.plugin) actions.append(ctx.button('共通パーツを編集', ctx.openPart));
  if (def) {
    const off = ctx.button('切り離す', ctx.detach);
    off.title = 'このページの分だけ、ふつうの部品に戻します。共通パーツを直しても、このページには反映されなくなります';
    actions.append(off);
  }
  out.push(actions);
  out.push(el('p', { className: 'note', textContent: row?.plugin
    ? 'プラグインを新しいバージョンに更新すると、置いたすべてのページに反映されます。「切り離す」と、このページの分だけ、ふつうの部品（見出し・文章など）に戻り、自由に変えられるようになります。'
    : '「共通パーツを編集」で開いて直し、公開すると、置いたすべてのページに反映されます。「切り離す」と、このページの分だけ、ふつうの部品（見出し・文章など）に戻り、自由に変えられるようになります。' }));
  return out;
}
