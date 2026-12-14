// The editor's screens for the site's own parts (nocode-plugins.md §3): the window that saves a chosen
// block as a part, and the settings of a Part chosen in a page. What they decide is parts-core.mjs;
// the editor gives what they act with (`ctx`), so that this module is loaded on its own and an editor
// without it stays as it was.

import { blockProblem, blockWord, definitionFrom, fillIndex, fillUsed, headOf, isUserPartId, labelOk, nameFor, nameOk, partIdOf, partNode, slotCandidates, SLOT_IDS, slotLabels, SLOT_MAX, slotsOf, SLOT_WORDS, wordsOf } from './parts-core.mjs';
import { words, wordsParts } from './words.mjs';

// What a slot's switch calls its block, inside a sentence ("this heading").
const SLOT_NOUNS = { Heading: words('parts.noun.heading'), Text: words('parts.noun.text'), Button: words('parts.noun.button'), Image: words('parts.noun.image') };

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
  const title = el('h2', { id: 'parts-dialog-title', textContent: words('parts.dialog.title') });
  const problem = blockProblem(node);
  const close = el('button', { type: 'button', textContent: words('common.cancel') });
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
  const intro = el('p', { className: 'note', textContent: words('parts.dialog.intro') });

  // The name, first: what the list and the insert menu call it.
  const label = el('input', { id: 'part-label', type: 'text', maxLength: 40, autocomplete: 'off', required: true });
  const labelField = el('div', { className: 'field' }, [el('label', { htmlFor: 'part-label', textContent: words('parts.dialog.label') }), label]);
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
    el('summary', {}, wordsParts('parts.dialog.name-shown', { name: nameShown })),
    el('div', { className: 'field' }, [el('label', { htmlFor: 'part-name', textContent: words('parts.dialog.name') }), nameInput]),
    el('p', { className: 'note', textContent: words('parts.dialog.name-note') }),
  ]);

  // The slots: what may change on each page. All at first; one left out is the same on every page.
  const candidates = slotCandidates(node);
  const labels = slotLabels(candidates);
  const boxes = candidates.map((c, i) => {
    const box = el('input', { type: 'checkbox', checked: true, id: `part-slot-${i}` });
    const text = c.now === '' ? labels[i] : words('parts.dialog.slot-now', { label: labels[i], now: c.now });
    return { c, label: labels[i], box, row: el('li', {}, [box, el('label', { htmlFor: box.id, textContent: text })]) };
  });
  const slotsHead = el('p', { className: 'parts-slots-head', textContent: candidates.length > 0 ? words('parts.dialog.slots') : '' });
  const slotsNote = el('p', { className: 'note', textContent: candidates.length > 0
    ? words('parts.dialog.slots-note')
    : words('parts.dialog.no-slots') });
  const list = el('ul', { className: 'align-choices parts-slots' }, boxes.map((b) => b.row));
  const said = el('p', { className: 'problem' });
  said.setAttribute('aria-live', 'polite');
  const publishing = ctx.canPublish();
  const save = el('button', { type: 'submit', className: 'primary', textContent: publishing ? words('parts.dialog.save-publish') : words('parts.dialog.save-draft') });
  const after = el('p', { className: 'note', textContent: publishing
    ? words('parts.dialog.publish-note')
    : words('parts.dialog.draft-note') });
  const form = el('form', { className: 'parts-form' }, [labelField, nameMore, slotsHead, slotsNote, list, after, said, el('div', { className: 'align-actions' }, [save, close])]);
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    said.textContent = '';
    const name = nameInput.value.trim();
    if (!labelOk(label.value)) {
      said.textContent = words('parts.dialog.label-bad');
      label.focus();
      return;
    }
    if (!nameOk(name) || !isUserPartId(partIdOf(name)) || taken.has(name)) {
      said.textContent = taken.has(name) ? words('parts.dialog.name-taken', { name }) : words('parts.dialog.name-bad');
      nameMore.open = true;
      nameInput.focus();
      return;
    }
    save.disabled = true;
    let done;
    try {
      done = await saveAsPart(ctx, { label: label.value.trim(), name, chosen: boxes.filter((b) => b.box.checked), publishing });
    } catch (err) {
      done = { ok: false, words: words('parts.save.failed', { why: err?.message ?? err }) };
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
  if (misfit) return { ok: false, words: words('parts.save.misfit', { why: misfit }) };
  const id = partIdOf(name);
  const made = await ctx.postJson(`../api/pages/${id}/load`, { initialSource: source, meta });
  // A part of that name made meanwhile (or in the bin) answers with its own draft: never written over.
  if (!made.ok || made.draft?.revision !== 0 || made.draft?.source !== source) {
    return { ok: false, words: made.ok ? words('parts.save.name-taken', { name }) : (made.message || words('parts.save.retry')) };
  }
  if (!publishing) {
    await ctx.reload();
    ctx.status(words('parts.save.draft', { label }), 'ok');
    return { ok: true };
  }
  const published = await ctx.postJson(`../api/pages/${id}/publish`, { revision: 0 });
  await ctx.reload();
  if (!published.ok) {
    ctx.status(words('parts.save.not-published', { label, why: published.message || words('parts.save.try-again') }), 'error');
    return { ok: true };
  }
  const at = ctx.path;
  const parent = at.slice(0, -1);
  const put = ctx.apply((doc) => {
    sf.edit.remove(doc, at);
    sf.edit.insert(doc, parent, at.at(-1), partNode(name, meta.slots));
  }, at);
  if (put) ctx.status(words('parts.save.done', { label }), 'ok', { label: words('parts.save.undo'), run: ctx.undo });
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
  const what = SLOT_NOUNS[node.type] ?? words('parts.noun.block');
  const box = el('input', { type: 'checkbox', id: 'slot-switch', checked: name !== null, disabled: name === null && ctx.full });
  box.addEventListener('change', () => (box.checked ? ctx.onAdd() : ctx.onRemove()));
  const row = el('div', { className: 'slot-switch-row' }, [box, el('label', { htmlFor: 'slot-switch', textContent: words('parts.slot-switch.label') })]);
  const out = el('div', { className: 'slot-switch' }, [row]);
  if (name === null) {
    out.append(el('p', { className: 'note', textContent: ctx.full
      ? words('parts.slot-switch.full', { count: SLOT_MAX })
      : words('parts.slot-switch.off', { what }) }));
    return [out];
  }
  const said = el('p', { className: 'slot-switch-name' }, [words('parts.slot-switch.name', { name: ctx.label ?? name })]);
  if (ctx.sourceShown) said.append(' ', el('code', { textContent: `slot="${name}"` }));
  out.append(said);
  if (ctx.twice) {
    out.append(el('p', { className: 'problem', textContent: words('parts.slot-switch.twice', { name: ctx.label ?? name }) }));
  }
  out.append(el('p', { className: 'note', textContent: ctx.live
    ? words('parts.slot-switch.live', { what })
    : words('parts.slot-switch.draft', { what }) }));
  return [out];
}

/**
 * On a page (not a part's own), a block that marks a slot (written in its source, or brought from a part's
 * page): a page may not (the server refuses it, part-slot), so the way to take it off. `ctx`: { node,
 * sourceShown, onRemove, button }.
 */
export function pageSlotNote(ctx) {
  const name = ctx.node.props.slot;
  const note = el('p', { className: 'problem', textContent: words('parts.page-slot.note') });
  if (ctx.sourceShown) note.append(' ', el('code', { textContent: `slot="${name}"` }));
  const off = ctx.button(words('parts.page-slot.remove'), ctx.onRemove);
  return [el('div', { className: 'slot-switch' }, [note, el('div', {}, [off])])];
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
  const state = !row ? words('parts.settings.missing')
    : row.plugin ? words('parts.settings.plugin', { name: row.plugin.name })
      : !row.published ? words('parts.settings.unpublished')
        : words('parts.settings.shared');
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
    box.append(el('p', { className: 'part-slot-head' }, [el('strong', { textContent: slotLabel(s) }), el('span', { className: 'note', textContent: changed ? words('parts.settings.changed') : words('parts.settings.unchanged') })]));
    if (shown) box.append(el('p', { className: 'part-slot-now', textContent: shown }));
    if (s.type === 'Image') {
      box.append(ctx.button(words('parts.settings.choose-image'), (e) => ctx.chooseImage(s.name, fill?.props?.src ?? own.props.src ?? '', e.currentTarget)));
      const alt = el('input', { type: 'text', value: fill?.props?.alt ?? own.props.alt ?? '', autocomplete: 'off', id: `slot-alt-${s.name}` });
      alt.addEventListener('change', () => ctx.setFill(s.name, 'alt', alt.value));
      box.append(ctx.field(words('parts.settings.alt'), `slot-alt-${s.name}`, alt));
    } else if (s.type === 'Button') {
      const picker = ctx.linkPicker({ id: `slot-href-${s.name}`, value: fill?.props?.href ?? own.props.href ?? '', onChange: (v) => ctx.setFill(s.name, 'href', v) });
      if (picker) box.append(picker);
      box.append(el('p', { className: 'note', textContent: words('parts.settings.button-note') }));
    } else {
      box.append(el('p', { className: 'note', textContent: words('parts.settings.text-note') }));
    }
    if (changed) box.append(ctx.button(words('parts.settings.revert'), () => ctx.revertFill(s.name)));
    out.push(box);
  }
  // A Fill whose slot the part no longer has: shown nowhere (§2.5), so it may go.
  node.children.forEach((c, i) => {
    if (c.type !== 'Fill' || slots.some((s) => s.name === c.props.slot) || !def) return;
    out.push(el('div', { className: 'part-slot' }, [
      el('p', { className: 'note', textContent: words('parts.settings.no-slot', { slot: c.props.slot }) }),
      ctx.button(words('parts.settings.delete'), () => ctx.removeFill(i), 'danger'),
    ]));
  });
  if (def && slots.length === 0) out.push(el('p', { className: 'note', textContent: words('parts.settings.no-slots') }));
  const actions = el('div', { className: 'table-actions' });
  if (row && !row.plugin) actions.append(ctx.button(words('parts.settings.edit'), ctx.openPart));
  if (def) {
    const off = ctx.button(words('parts.settings.detach'), ctx.detach);
    off.title = words('parts.settings.detach-title');
    actions.append(off);
  }
  out.push(actions);
  out.push(el('p', { className: 'note', textContent: row?.plugin
    ? words('parts.settings.plugin-note')
    : words('parts.settings.note') }));
  return out;
}
