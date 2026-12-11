// The section 「お問い合わせフォーム（Contact Form 7）」 of the screen of the migration plugin's zip
// (docs/design/wp-plugin-data.md §4, D2c), with the DOM: what the check says of each form (where it is
// put, its fields, what is not moved), the rules proposed for the forms put and the recipients offered
// (none chosen at first: §7.1 の 2); after the import, the rules chosen saved (POST /api/rules) and the
// recipients chosen added (POST /api/inquiries/notify/add), then what was done. Every word read from the
// export (titles, labels, the report's words) is set as text. The work without the DOM is
// cf7-import-core.mjs's.

import { h, newId, text } from './admin-dom.mjs';
import { fieldRows, formsAcross, formsSummary, notifyAfter, notifyOff, placeOf, RECIPIENT_NOTE, recipientChoices, rulePlans, rulesThere, rulesToSave } from './cf7-import-core.mjs';
import { KIND_LABELS, refusalWords } from './import-core.mjs';
import { call } from './session.mjs';

/**
 * What the section needs read before it is drawn: the rules there (rulesThere), the notices' settings
 * (null where not read) and why recipients cannot be added ('' where they can: notifyOff).
 */
export async function readSite() {
  const [rules, notify] = await Promise.all([call('/rules'), call('/inquiries/notify')]);
  return { rules: rulesThere(rules), notify: notify.ok ? notify : null, notifyOff: notifyOff(notify) };
}

// A note's label by the server's kind (own keys only: the kind is the server's word).
const labelOf = (kind) => (Object.hasOwn(KIND_LABELS, kind) ? KIND_LABELS[kind] : kind);

/**
 * The section's nodes at the check: `cf7` (cf7Of), `reports` (the WXR files' checks), `site`
 * (readSite). Null when the export has no Contact Form 7.
 */
export function checkNodes(cf7, reports, site) {
  if (cf7 === null) return null;
  const out = [text('h4', 'wpi-sub', 'お問い合わせフォーム（Contact Form 7）')];
  if (!cf7.ok) {
    out.push(text('p', 'posts-status error', `${cf7.why}フォームは作成しません。記事とページはインポートできます。`));
    return out;
  }
  const across = formsAcross(reports);
  out.push(text('p', 'posts-hint', formsSummary(cf7, across)));
  out.push(text('p', 'posts-hint', 'フォームは、ショートコードやブロックがあった場所に、下書きのページの部品として置きます。差出人は WebGenEngine の設定のアドレスになり、送信完了などの文は WebGenEngine の決まった文になります。送信者への自動返信メールと、WordPress に保存されていた問い合わせ（Flamingo）は移せません。'));
  for (const f of cf7.forms) out.push(formDetails(f, across.get(f.id) ?? null));
  if (cf7.skipped.length > 0) out.push(text('p', 'posts-hint', `ほかに ${cf7.skipped.length} 件のフォームがあります（変換できるのは 200 件までです）。`));
  out.push(rulesNodes(cf7, across, site));
  out.push(recipientNodes(cf7, site));
  return out;
}

/** One form: where it is put, its fields from → to, the report (what was not moved), the auto-reply's words. */
function formDetails(f, m) {
  const title = f.shown;
  const pages = m?.pages ?? [];
  const place = placeOf(m);
  const where = f.source === null ? '作成できません' : place === 'put' ? `${pages.length} ページに置きます` : place === 'before' ? '前のインポートで置いています' : 'どのページにも置きません';
  const body = [];
  if (f.source === null) body.push(text('p', 'posts-status error', 'このフォームは作成できません（理由は下の報告にあります）。'));
  else if (place === 'put') body.push(text('p', 'wpi-detail', `置くページ：${pages.map((p) => `「${p.title}」`).join('・')}（識別名 ${m.name}）`));
  else if (place === 'before') body.push(text('p', 'wpi-detail', `前のインポートでページに置いています（識別名 ${m.name}）。インポート済みのページは作成し直さないため、今回は置きません。`));
  else body.push(text('p', 'wpi-detail', `どのページにも置きません（WordPress のページに、このフォームのショートコードやブロックがありません）。フォームを使うときは、エディタでお問い合わせフォームの部品を置いてください（識別名 ${m?.name ?? f.name}）。`));
  if (m?.before) body.push(text('p', 'wpi-detail', `前のインポートでは識別名「${m.before}」でしたが、ほかのページがその名前を使っているため、新しい名前にしました。前の名前のフォームのルールがあれば、フォームのルールの画面で確認してください。`));
  for (const p of m?.notPlacedPages ?? []) body.push(text('p', 'wpi-detail', `置かなかった所：「${p.title}」（${labelOf(p.kind)}）`));
  if (f.members) body.push(text('p', 'posts-status warn', 'WordPress ではログインした人だけが送れるフォームでした。WebGenEngine では誰でも送れます。'));
  const rows = fieldRows(f);
  if (rows.length > 0) {
    body.push(h('div', { class: 'wpi-scroll' }, h('table', { class: 'wpi-table cf7-fields' },
      h('thead', {}, h('tr', {}, h('th', { scope: 'col', text: 'Contact Form 7 の欄' }), h('th', { scope: 'col', text: 'WebGenEngine の欄' }))),
      h('tbody', {}, rows.map((r) => h('tr', {}, h('td', { 'data-label': 'Contact Form 7 の欄', text: r.from }), h('td', { 'data-label': 'WebGenEngine の欄', text: r.to })))))));
  }
  if (f.report.length > 0) {
    body.push(h('ul', { class: 'wpi-notes' }, f.report.map((r) => h('li', { class: r.strong ? 'problem' : '' }, text('span', '', r.text), r.label ? text('span', 'wpi-detail', `（一緒に外した見出し：${r.label}）`) : null))));
  }
  if (f.mail2) body.push(text('p', 'wpi-detail', `送信者への自動返信メール（移せません）：件名「${f.mail2.subject}」`));
  if (f.sentOk) body.push(text('p', 'wpi-detail', `元の送信完了の文：「${f.sentOk}」`));
  return h('details', { class: 'wpi-more cf7-form' }, h('summary', {}, text('span', '', title), text('span', 'wpi-detail', `（${where}）`)), ...body);
}

/**
 * The rules proposed, for the forms put (each a check box; those whose subject keeps fixed words chosen
 * at first, unless it has an address in it: said why).
 */
function rulesNodes(cf7, across, site) {
  const box = h('fieldset', { class: 'wpi-part cf7-rules' }, h('legend', { text: '通知のルール' }));
  if (!site?.rules?.ok) {
    box.append(text('p', 'posts-hint', site?.rules?.why ? `${site.rules.why}` : 'フォームのルールを読めなかったため、ルールは作成しません。'));
    return box;
  }
  const plans = rulePlans(cf7, across, site.rules.rules);
  if (plans.length === 0) {
    box.append(text('p', 'posts-hint', 'メールで通知していたフォームはありません。'));
    return box;
  }
  box.append(text('p', 'posts-hint', '選択したフォームに、問い合わせが届いたら通知するルールを作成します（インポートのあとに作成します。フォームのページを公開するまでは動きません）。通知に内容を含めるかは、通知の設定のとおりです。'));
  for (const p of plans) {
    const id = newId('cf7-rule');
    const subject = p.rule ? p.rule.do[0].subject : '';
    const input = h('input', { type: 'checkbox', id, value: String(p.formId), checked: p.state === 'new' && p.checked, disabled: p.state !== 'new', 'data-cf7-rule': String(p.formId), 'aria-describedby': `${id}-why` });
    const words = p.state === 'new' ? `「${p.title}」：件名「${subject}」で通知するルールを作成` : `「${p.title}」`;
    const why = p.state === 'new' ? `ルールの名前「${p.rule.label}」。${p.note}` : p.why;
    box.append(h('div', { class: 'cti-take' }, h('label', { class: 'wpi-confirm', for: id }, input, text('span', '', words)), h('p', { class: 'wpi-detail', id: `${id}-why`, text: why })));
  }
  return box;
}

/** The recipients offered: none chosen at first; the WordPress administrator's address typed in. */
function recipientNodes(cf7, site) {
  const box = h('fieldset', { class: 'wpi-part cf7-recipients' }, h('legend', { text: '通知の宛先に追加するアドレス' }));
  const notify = site?.notify ?? null;
  // Without the site's address no recipient can be added: said, none offered.
  if (site?.notifyOff) {
    box.append(text('p', 'posts-hint', site.notifyOff));
    return box;
  }
  const choices = recipientChoices(cf7, notify);
  if (notify !== null) {
    box.append(h('p', { class: 'posts-hint' }, `今の通知：${notify.on ? 'オン' : 'オフ'}（内容を含める：${notify.content ? 'オン' : 'オフ'}）。宛先 ${notify.to.length} 件。`, h('a', { class: 'link', href: 'inquiries.html', text: 'お問い合わせの通知の設定を開く' })));
  }
  if (choices.length === 0) {
    box.append(text('p', 'posts-hint', '追加できる宛先はありません（決まったアドレスの宛先が無いか、送信者の入力で宛先が決まる設定でした）。'));
    return box;
  }
  // (The core's note speaks of one address; here it is said of those chosen.)
  box.append(text('p', 'posts-hint', `選択したアドレスだけを追加します。${RECIPIENT_NOTE.replace(/^このアドレスは/u, '追加したアドレスは')}Contact Form 7 の宛先はフォームごとでしたが、WebGenEngine の通知の宛先はサイトで 1 つです。`));
  for (const r of choices) {
    const id = newId('cf7-to');
    // Cc or Bcc in WordPress (the extra headers) said so: a hidden copy is not taken for a recipient.
    const forms = `（${r.forms.map((t) => `「${t}」`).join('・')}の${r.via === '' ? '宛先' : ` ${r.via}`}）`;
    const via = r.via === '' ? '' : `WordPress では ${r.via} の宛先でした（メールの追加のヘッダー）。`;
    if (r.kind === 'admin') {
      const input = h('input', { type: 'email', id, autocomplete: 'off', 'data-cf7-to-typed': '1', 'aria-describedby': `${id}-why` });
      box.append(h('div', { class: 'form-field cf7-admin' }, h('label', { for: id, text: `WordPress の管理者のメールアドレス${forms}` }), input, h('p', { class: 'wpi-detail', id: `${id}-why`, text: `${via}${r.note}空のままなら追加しません。` })));
      continue;
    }
    const input = h('input', { type: 'checkbox', id, value: r.address, checked: false, disabled: r.state !== 'new', 'data-cf7-to': '1', 'aria-describedby': `${id}-why` });
    box.append(h('div', { class: 'cti-take' }, h('label', { class: 'wpi-confirm', for: id }, input, text('span', '', `${r.address}${forms}`)), h('p', { class: 'wpi-detail', id: `${id}-why`, text: r.state === 'new' ? via : r.note })));
  }
  return box;
}

/** What the admin chose: the forms whose rules are made (by id), the addresses to add (ticked and typed). */
export function chosen(root) {
  const rules = new Set([...root.querySelectorAll('input[data-cf7-rule]:checked:not(:disabled)')].map((b) => Number(b.value)));
  const to = [...root.querySelectorAll('input[data-cf7-to]:checked:not(:disabled)')].map((b) => b.value);
  for (const t of root.querySelectorAll('input[data-cf7-to-typed]')) if (t.value.trim() !== '') to.push(t.value.trim());
  return { rules, to };
}

/**
 * After the posts and pages: the rules chosen saved for the forms put (made again from the import's
 * reports, the rules read again), then the addresses chosen added. Each step's failure is said alone.
 * Returns { across, rules: { added, why }, recipients: { added, there (already recipients), why } }.
 */
export async function afterImport(cf7, reports, pick) {
  const across = formsAcross(reports);
  const done = { across, rules: { added: [], why: '' }, recipients: { added: [], there: [], why: '' } };
  if (pick.rules.size > 0) {
    const res0 = await call('/rules');
    // (rules.json that cannot be read is never written over from here: rulesThere.)
    const now = rulesThere(res0);
    if (!now.ok) done.rules.why = res0.ok || res0.reason === 'no-site-url' ? now.why : `フォームのルールを読めませんでした：${refusalWords(res0)}`;
    else {
      const plans = rulePlans(cf7, across, now.rules);
      const save = rulesToSave(now.rules, plans, pick.rules);
      if (!save.ok) done.rules.why = save.why;
      else if (save.doc !== null) {
        const res = await call('/rules', { rules: save.doc, expectedHash: now.hash });
        if (res.ok) done.rules.added = save.added;
        else done.rules.why = typeof res.message === 'string' ? res.message : refusalWords(res);
      }
      const unplaced = plans.filter((p) => pick.rules.has(p.formId) && p.state !== 'new');
      if (unplaced.length > 0 && done.rules.why === '') done.rules.why = unplaced.map((p) => `「${p.title}」：${p.why}`).join('');
    }
  }
  if (pick.to.length > 0) {
    // Only the addresses to add go; the server adds them to the recipients as they are when it writes
    // (the review of D2c, low-1: never the settings read before, written over another admin's change).
    const after = notifyAfter(null, pick.to);
    if (!after.ok) done.recipients.why = after.why;
    else if (after.body !== null) {
      const res = await call('/inquiries/notify/add', after.body);
      if (res.ok) {
        const added = Array.isArray(res.added) ? res.added.filter((a) => typeof a === 'string') : [];
        const have = new Set(added.map((a) => a.toLowerCase()));
        done.recipients.added = added;
        done.recipients.there = after.body.to.filter((a) => !have.has(a.toLowerCase()));
      } else done.recipients.why = typeof res.message === 'string' ? res.message : refusalWords(res);
    }
  }
  return done;
}

/** What was done, for the result: the forms and their pages, the rules made, the recipients added. */
export function resultNodes(cf7, done) {
  if (cf7 === null || !cf7.ok) return [];
  const out = [text('h3', 'wpi-sub', 'お問い合わせフォーム（Contact Form 7）')];
  const lines = [];
  // (Only where the posts and pages were imported this time: their reports are the forms'.)
  for (const f of done.across.size > 0 ? cf7.forms : []) {
    const m = done.across.get(f.id);
    if (f.source === null) continue;
    const title = f.shown;
    const place = placeOf(m);
    lines.push(text('li', '', place === 'put' ? `「${title}」を ${m.pages.length} ページに置きました（識別名 ${m.name}）：${m.pages.map((p) => `「${p.title}」`).join('・')}`
      : place === 'before' ? `「${title}」は、前のインポートでページに置いたものです（識別名 ${m.name}）。` : `「${title}」は、どのページにも置いていません。`));
  }
  for (const r of done.rules.added) lines.push(text('li', '', `通知のルール「${r.label}」を作成しました。`));
  if (done.rules.why) lines.push(h('li', { class: 'problem', text: done.rules.why }));
  if (done.recipients.added.length > 0) lines.push(text('li', '', `通知の宛先に ${done.recipients.added.join('・')} を追加しました。サイトのすべてのお問い合わせフォームの通知が届きます。`));
  if ((done.recipients.there ?? []).length > 0) lines.push(text('li', '', `${done.recipients.there.join('・')} は、すでに通知の宛先にあったため、追加していません。`));
  if (done.recipients.why) lines.push(h('li', { class: 'problem', text: `通知の宛先を追加できませんでした：${done.recipients.why}` }));
  out.push(h('ul', { class: 'wpi-summary' }, lines));
  const links = [];
  if (done.rules.added.length > 0 || done.rules.why) links.push(h('a', { class: 'link', href: 'rules.html', text: 'フォームのルールを開く' }));
  if (done.recipients.added.length > 0 || done.recipients.why) links.push(h('a', { class: 'link', href: 'inquiries.html', text: 'お問い合わせの通知の設定を開く' }));
  if (links.length > 0) out.push(h('div', { class: 'wpi-actions wpi-open' }, links));
  out.push(text('p', 'posts-hint', 'フォームは下書きのページの中にあります。ページを公開すると、フォームから送信できるようになります。'));
  return out;
}
