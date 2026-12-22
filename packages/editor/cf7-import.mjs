// The section 「お問い合わせフォーム（Contact Form 7）」 of the screen of the migration plugin's zip
// (docs/design/wp-plugin-data.md §4, D2c), with the DOM: what the check says of each form (where it is
// put, its fields, what is not moved), the rules proposed for the forms put and the recipients offered
// (none chosen at first: §7.1 の 2); after the import, the rules chosen saved (POST /api/rules) and the
// recipients chosen added (POST /api/inquiries/notify/add), then what was done. Every word read from the
// export (titles, labels, the report's words) is set as text. The work without the DOM is
// cf7-import-core.mjs's.

import { h, newId, text } from './admin-dom.mjs';
import { fieldRows, formsAcross, formsSummary, notifyAfter, notifyOff, placeOf, recipientChoices, rulePlans, rulesThere, rulesToSave } from './cf7-import-core.mjs';
import { quotable } from './classic-theme-core.mjs';
import { KIND_LABELS, refusalWords } from './import-core.mjs';
import { call } from './session.mjs';
import { words, wordsParts } from './words.mjs';

/** Sentences put one after another (the empty ones left out). */
const sentences = (...list) => list.filter((s) => s !== '').join(words('common.sentence.separator'));
/** Names (pages', forms') as the screen quotes them, one after another. */
const quoted = (list) => list.map((name) => words('cf7.names.quoted', { text: quotable(name) })).join(words('cf7.names.separator'));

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
  const out = [text('h4', 'wpi-sub', words('cf7.heading'))];
  if (!cf7.ok) {
    out.push(text('p', 'posts-status error', sentences(cf7.why, words('cf7.export.no-forms'))));
    return out;
  }
  const across = formsAcross(reports);
  out.push(text('p', 'posts-hint', formsSummary(cf7, across)));
  out.push(text('p', 'posts-hint', words('cf7.check.about')));
  for (const f of cf7.forms) out.push(formDetails(f, across.get(f.id) ?? null));
  if (cf7.skipped.length > 0) out.push(text('p', 'posts-hint', words('cf7.check.skipped', { count: cf7.skipped.length })));
  out.push(rulesNodes(cf7, across, site));
  out.push(recipientNodes(cf7, site));
  return out;
}

/** One form: where it is put, its fields from → to, the report (what was not moved), the auto-reply's words. */
function formDetails(f, m) {
  const title = f.shown;
  const pages = m?.pages ?? [];
  const place = placeOf(m);
  const where = f.source === null ? words('cf7.form.cannot') : place === 'put' ? words('cf7.form.on-pages', { count: pages.length }) : place === 'before' ? words('cf7.form.before') : words('cf7.form.nowhere');
  const body = [];
  if (f.source === null) body.push(text('p', 'posts-status error', words('cf7.form.cannot-why')));
  else if (place === 'put') body.push(text('p', 'wpi-detail', words('cf7.form.pages', { pages: quoted(pages.map((p) => p.title)), id: m.name })));
  else if (place === 'before') body.push(text('p', 'wpi-detail', words('cf7.form.before-why', { id: m.name })));
  else body.push(text('p', 'wpi-detail', words('cf7.form.nowhere-why', { id: m?.name ?? f.name })));
  if (m?.before) body.push(text('p', 'wpi-detail', words('cf7.form.new-id', { id: m.before })));
  for (const p of m?.notPlacedPages ?? []) body.push(text('p', 'wpi-detail', words('cf7.form.not-placed', { page: p.title, why: labelOf(p.kind) })));
  if (f.members) body.push(text('p', 'posts-status warn', words('cf7.form.members')));
  const rows = fieldRows(f);
  if (rows.length > 0) {
    body.push(h('div', { class: 'wpi-scroll' }, h('table', { class: 'wpi-table cf7-fields' },
      h('thead', {}, h('tr', {}, h('th', { scope: 'col', text: words('cf7.form.from') }), h('th', { scope: 'col', text: words('cf7.form.to') }))),
      h('tbody', {}, rows.map((r) => h('tr', {}, h('td', { 'data-label': words('cf7.form.from'), text: r.from }), h('td', { 'data-label': words('cf7.form.to'), text: r.to })))))));
  }
  if (f.report.length > 0) {
    body.push(h('ul', { class: 'wpi-notes' }, f.report.map((r) => h('li', { class: r.strong ? 'problem' : '' }, text('span', '', r.text), r.label ? text('span', 'wpi-detail', words('cf7.form.label-gone', { label: r.label })) : null))));
  }
  if (f.mail2) body.push(text('p', 'wpi-detail', words('cf7.form.mail2', { subject: f.mail2.subject })));
  if (f.sentOk) body.push(text('p', 'wpi-detail', words('cf7.form.sent-ok', { text: f.sentOk })));
  return h('details', { class: 'wpi-more cf7-form' }, h('summary', {}, text('span', '', title), text('span', 'wpi-detail', words('cf7.form.where', { where }))), ...body);
}

/**
 * The rules proposed, for the forms put (each a check box; those whose subject keeps fixed words chosen
 * at first, unless it has an address in it: said why).
 */
function rulesNodes(cf7, across, site) {
  const box = h('fieldset', { class: 'wpi-part cf7-rules' }, h('legend', { text: words('cf7.rules.heading') }));
  if (!site?.rules?.ok) {
    box.append(text('p', 'posts-hint', site?.rules?.why ? `${site.rules.why}` : words('cf7.rules.unread')));
    return box;
  }
  const plans = rulePlans(cf7, across, site.rules.rules);
  if (plans.length === 0) {
    box.append(text('p', 'posts-hint', words('cf7.rules.none')));
    return box;
  }
  box.append(text('p', 'posts-hint', words('cf7.rules.about')));
  for (const p of plans) {
    const id = newId('cf7-rule');
    const subject = p.rule ? p.rule.do[0].subject : '';
    const input = h('input', { type: 'checkbox', id, value: String(p.formId), checked: p.state === 'new' && p.checked, disabled: p.state !== 'new', 'data-cf7-rule': String(p.formId), 'aria-describedby': `${id}-why` });
    const says = p.state === 'new' ? words('cf7.rules.create', { form: p.title, subject: quotable(subject) }) : quoted([p.title]);
    const why = p.state === 'new' ? sentences(words('cf7.rules.label', { label: quotable(p.rule.label) }), p.note) : p.why;
    box.append(h('div', { class: 'cti-take' }, h('label', { class: 'wpi-confirm', for: id }, input, text('span', '', says)), h('p', { class: 'wpi-detail', id: `${id}-why`, text: why })));
  }
  return box;
}

/** The recipients offered: none chosen at first; the WordPress administrator's address typed in. */
function recipientNodes(cf7, site) {
  const box = h('fieldset', { class: 'wpi-part cf7-recipients' }, h('legend', { text: words('cf7.to.heading') }));
  const notify = site?.notify ?? null;
  // Without the site's address no recipient can be added: said, none offered.
  if (site?.notifyOff) {
    box.append(text('p', 'posts-hint', site.notifyOff));
    return box;
  }
  const choices = recipientChoices(cf7, notify);
  if (notify !== null) {
    const onOff = (on) => (on ? words('cf7.now.on') : words('cf7.now.off'));
    const link = h('a', { class: 'link', href: 'inquiries.html', text: words('cf7.now.open') });
    box.append(h('p', { class: 'posts-hint' }, ...wordsParts('cf7.now.state', { state: onOff(notify.on), details: onOff(notify.content), count: notify.to.length, link })));
  }
  if (choices.length === 0) {
    box.append(text('p', 'posts-hint', words('cf7.to.none')));
    return box;
  }
  // (The core's note speaks of one address; here it is said of those chosen.)
  box.append(text('p', 'posts-hint', words('cf7.to.about')));
  for (const r of choices) {
    const id = newId('cf7-to');
    // Cc or Bcc in WordPress (the extra headers) said so: a hidden copy is not taken for a recipient.
    const forms = r.via === '' ? words('cf7.to.forms', { forms: quoted(r.forms) }) : words('cf7.to.forms-via', { forms: quoted(r.forms), via: r.via });
    const via = r.via === '' ? '' : words('cf7.to.via', { via: r.via });
    if (r.kind === 'admin') {
      const input = h('input', { type: 'email', id, autocomplete: 'off', 'data-cf7-to-typed': '1', 'aria-describedby': `${id}-why` });
      box.append(h('div', { class: 'form-field cf7-admin' }, h('label', { for: id, text: words('cf7.to.admin-label', { forms }) }), input, h('p', { class: 'wpi-detail', id: `${id}-why`, text: sentences(via, r.note, words('cf7.to.admin-empty')) })));
      continue;
    }
    const input = h('input', { type: 'checkbox', id, value: r.address, checked: false, disabled: r.state !== 'new', 'data-cf7-to': '1', 'aria-describedby': `${id}-why` });
    box.append(h('div', { class: 'cti-take' }, h('label', { class: 'wpi-confirm', for: id }, input, text('span', '', words('cf7.to.of-forms', { address: r.address, forms }))), h('p', { class: 'wpi-detail', id: `${id}-why`, text: r.state === 'new' ? via : r.note })));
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
    if (!now.ok) done.rules.why = res0.ok || res0.reason === 'no-site-url' ? now.why : words('cf7.rules.unreadable-why', { why: refusalWords(res0) });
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
      if (unplaced.length > 0 && done.rules.why === '') done.rules.why = sentences(...unplaced.map((p) => words('cf7.rules.not-made', { form: p.title, why: p.why })));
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
  const out = [text('h3', 'wpi-sub', words('cf7.heading'))];
  const lines = [];
  // (Only where the posts and pages were imported this time: their reports are the forms'.)
  for (const f of done.across.size > 0 ? cf7.forms : []) {
    const m = done.across.get(f.id);
    if (f.source === null) continue;
    const title = f.shown;
    const place = placeOf(m);
    lines.push(text('li', '', place === 'put' ? words('cf7.done.placed', { form: title, count: m.pages.length, id: m.name, pages: quoted(m.pages.map((p) => p.title)) })
      : place === 'before' ? words('cf7.done.before', { form: title, id: m.name }) : words('cf7.done.nowhere', { form: title })));
  }
  for (const r of done.rules.added) lines.push(text('li', '', words('cf7.done.rule', { label: quotable(r.label) })));
  if (done.rules.why) lines.push(h('li', { class: 'problem', text: done.rules.why }));
  if (done.recipients.added.length > 0) lines.push(text('li', '', words('cf7.done.added', { addresses: done.recipients.added.join(words('cf7.names.separator')) })));
  if ((done.recipients.there ?? []).length > 0) lines.push(text('li', '', words('cf7.done.there', { addresses: done.recipients.there.join(words('cf7.names.separator')) })));
  if (done.recipients.why) lines.push(h('li', { class: 'problem', text: words('cf7.done.not-added', { why: done.recipients.why }) }));
  out.push(h('ul', { class: 'wpi-summary' }, lines));
  const links = [];
  if (done.rules.added.length > 0 || done.rules.why) links.push(h('a', { class: 'link', href: 'rules.html', text: words('cf7.done.open-rules') }));
  if (done.recipients.added.length > 0 || done.recipients.why) links.push(h('a', { class: 'link', href: 'inquiries.html', text: words('cf7.now.open') }));
  if (links.length > 0) out.push(h('div', { class: 'wpi-actions wpi-open' }, links));
  out.push(text('p', 'posts-hint', words('cf7.done.drafts')));
  return out;
}
