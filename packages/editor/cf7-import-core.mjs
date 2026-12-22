// Contact Form 7 on the screen 「WordPress からインポート」 (docs/design/wp-plugin-data.md §4, D2c), without
// the DOM: plugins/cf7.json converted (cf7-core.mjs convertCf7), sent with the WXR files that name it
// (toImport: the forms only; never the recipients, the mail's settings or the report), the server's
// report of where each form was put taken together across the files, the rules proposed for the forms
// put (their on.form the name the server gave), and the recipients chosen added to the site's one list.
// Everything read from the export (titles, labels, the report's words) is the old site's: the screen
// shows it as text only.

import { ADMIN_NOTE, convertCf7, RECIPIENT_NOTE, toImport } from './cf7-core.mjs';
import { shownLabel } from './classic-theme-core.mjs';
import { FORM_VALUES, NAME_MAX, nameAmong } from './forms-core.mjs';
import { MAX_RECIPIENTS, validAddress } from './inquiries-core.mjs';
import { checkRules, MAX_RULES } from './rules-core.mjs';
import { words } from './words.mjs';

export { ADMIN_NOTE, RECIPIENT_NOTE };

/**
 * plugins/cf7.json of a checked export converted: null without one; { ok: false, why } when it cannot be
 * read; else convertCf7's result with `send` (toImport: what goes to the server) and, on each form,
 * `shown`: its title as the screen says it, nothing in it that turns or hides the words around it and
 * none of the screens' brackets (shownLabel; the rules' label and subject, plainLabel: cf7-core.mjs
 * ruleOf; the review of D2c, low-2), its name when nothing is left. What goes to the server (toImport)
 * is as it was.
 */
export function cf7Of(checked, schema) {
  const cf7 = checked?.plugins?.cf7 ?? null;
  if (cf7 === null) return null;
  let conv;
  try {
    conv = convertCf7(cf7, { schema });
  } catch {
    return { ok: false, why: words('cf7.export.not-converted') };
  }
  if (!conv.ok) return { ok: false, why: conv.why };
  const forms = conv.forms.map((f) => ({ ...f, shown: shownLabel(f.title) || f.name }));
  return { ...conv, forms, send: toImport(conv) };
}

// An address in a subject (a URL, www., an e-mail address): the export's words a notice would carry.
const ADDRESS = /:\/\/|\bwww\.|[^\s@]+@[^\s@]+\.[^\s@]+/iu;

// The words a WXR file names a form of Contact Form 7 with (a shortcode or a block: §2.5), in ASCII.
const NEEDLE = [...'contact-form-7'].map((c) => c.charCodeAt(0));

/** Whether a WXR file (its bytes) names Contact Form 7 anywhere: only those are sent the forms (§2.10's hand-over). */
export function mentionsCf7(bytes) {
  const n = NEEDLE.length;
  const first = NEEDLE[0];
  for (let i = bytes.indexOf(first); i !== -1 && i <= bytes.length - n; i = bytes.indexOf(first, i + 1)) {
    let k = 1;
    while (k < n && bytes[i + k] === NEEDLE[k]) k += 1;
    if (k === n) return true;
  }
  return false;
}

/** The forms' size as sent (JSON, UTF-8), counted against the server's limit with the file. */
export const formsBytes = (forms) => (forms && forms.length > 0 ? new TextEncoder().encode(JSON.stringify(forms)).length : 0);

/**
 * The server's report of the forms (each file's `forms.items`) taken together: by the form's id, its
 * name as the server gave it last, known (named before), before (a name it could not keep), the pages
 * it was put on (each once, across the files) and the places it was found but not put. Map id → item.
 */
export function formsAcross(reports) {
  const out = new Map();
  for (const r of reports ?? []) {
    for (const i of r?.forms?.items ?? []) {
      if (!Number.isSafeInteger(i?.id)) continue;
      const m = out.get(i.id) ?? { id: i.id, title: '', name: '', known: false, before: null, pages: [], notPlaced: 0, notPlacedPages: [] };
      m.title = typeof i.title === 'string' ? i.title : m.title;
      m.name = typeof i.name === 'string' ? i.name : m.name;
      m.known = i.known === true || m.known;
      if (typeof i.before === 'string') m.before = i.before;
      for (const p of Array.isArray(i.pages) ? i.pages : []) if (!m.pages.some((x) => x.id === p.id)) m.pages.push({ id: String(p.id), title: String(p.title ?? ''), name: String(p.name ?? '') });
      m.notPlaced += Number.isSafeInteger(i.notPlaced) ? i.notPlaced : 0;
      for (const p of Array.isArray(i.notPlacedPages) ? i.notPlacedPages : []) m.notPlacedPages.push({ id: String(p.id), title: String(p.title ?? ''), kind: String(p.kind ?? '') });
      out.set(i.id, m);
    }
  }
  return out;
}

/**
 * Where a form is, by the report taken together: 'put' (on pages this time), 'before' (put by an
 * import before: the pages are in already, so not converted again, and the server answers it with no
 * page and known: §2.10), or 'none'.
 */
export function placeOf(m) {
  if ((m?.pages.length ?? 0) > 0) return 'put';
  return m?.known ? 'before' : 'none';
}

/** The section's first line: how many forms, how many are put on pages (on how many), put before, on none. */
export function formsSummary(cf7, across) {
  if (cf7 === null) return '';
  if (!cf7.ok) return cf7.why;
  const total = cf7.forms.length + cf7.skipped.length;
  const made = cf7.forms.filter((f) => f.source !== null);
  const put = made.filter((f) => placeOf(across.get(f.id)) === 'put');
  const before = made.filter((f) => placeOf(across.get(f.id)) === 'before');
  const pages = new Set(put.flatMap((f) => across.get(f.id).pages.map((p) => p.id)));
  const parts = [words('cf7.summary.total', { count: total })];
  if (put.length > 0) parts.push(words('cf7.summary.placed', { count: put.length, pages: pages.size }));
  if (before.length > 0) parts.push(words('cf7.summary.placed-before', { count: before.length }));
  if (made.length - put.length - before.length > 0) parts.push(words('cf7.summary.not-placed', { count: made.length - put.length - before.length }));
  if (total - made.length > 0) parts.push(words('cf7.summary.not-made', { count: total - made.length }));
  return parts.join(words('common.sentence.separator'));
}

const toOf = (label, kind, required) => (required ? words('cf7.field.to-required', { label, kind }) : words('cf7.field.to', { label, kind }));

/** The words of a form's field: the old one (Contact Form 7's kind and name) and WebGenEngine's. */
export function fieldRows(form) {
  return (form.fields ?? []).map((f) => ({
    from: `${f.tag ?? ''}${f.from ? ` ${f.from}` : ''}`.trim() || words('cf7.field.none'),
    to: toOf(f.label ?? '', FORM_VALUES.type[f.type] ?? f.type, f.required),
  }));
}

/**
 * The rules proposed (§2.6), for the forms put on a page only, this time or by an import before (placeOf;
 * D2b's hand-over: the import avoids a rule's on.form, so a rule made for a form not put yet would push
 * it to another name). Each: { formId, title (as shown), state, checked, rule?, why, note }. A subject
 * with an address in it is not chosen at first; `note` says why. state: 'new' (offered: on.form the server's name, the id
 * wp-<name>, -2… past the rules there and those proposed before it), 'same' (a rule for that form with
 * that subject is there: not made again), 'unplaced', 'full' (past MAX_RULES with those there).
 * `current`: the rules there (GET /api/rules' rules.rules, [] for none).
 */
export function rulePlans(cf7, across, current = []) {
  if (!cf7?.ok) return [];
  const ids = new Set(current.map((r) => r.id));
  let count = current.length;
  const out = [];
  for (const f of cf7.forms) {
    if (f.rule === null || f.source === null) continue;
    const m = across.get(f.id);
    const shown = f.shown ?? (shownLabel(f.title) || f.name);
    const base = { formId: f.id, title: shown, checked: false, note: '' };
    if (placeOf(m) === 'none') {
      out.push({ ...base, state: 'unplaced', why: words('cf7.rule.unplaced') });
      continue;
    }
    const subject = f.rule.rule.do[0]?.subject;
    // A subject with an address (a URL, www., an e-mail address) is not chosen at first (the review of
    // D2c, low-3): an export's words in the site's notices are the admin's to choose, not the default.
    const addressed = ADDRESS.test(subject ?? '');
    if (current.some((r) => r?.on?.form === m.name && r?.do?.some((d) => d?.action === 'notify' && d.subject === subject))) {
      out.push({ ...base, state: 'same', why: words('cf7.rule.same') });
      continue;
    }
    if (count >= MAX_RULES) {
      out.push({ ...base, state: 'full', why: words('cf7.rule.full', { max: MAX_RULES }) });
      continue;
    }
    const id = nameAmong(`wp-${m.name}`.slice(0, NAME_MAX).replace(/-+$/, ''), ids);
    ids.add(id);
    count += 1;
    const rule = { ...f.rule.rule, id, on: { form: m.name } };
    if (checkRules({ version: 1, rules: [rule] }) !== null) {
      out.push({ ...base, state: 'full', why: words('cf7.rule.not-made') });
      continue;
    }
    const note = addressed ? words('cf7.rule.address-note') : '';
    out.push({ ...base, state: 'new', checked: f.rule.checked && !addressed, rule, why: '', note });
  }
  return out;
}

/**
 * Why the recipients cannot be added, from GET /api/inquiries/notify ('' when they can, or when the reason
 * is not known): the forms are off for want of the site's address (the server's 404 says "no-site-url").
 */
export function notifyOff(res) {
  return res?.ok === false && res.reason === 'no-site-url' ? words('cf7.no-site-url.recipients') : '';
}

/**
 * The rules there, from GET /api/rules: { ok: true, rules, hash } or { ok: false, why } when rules.json
 * cannot be read (its `problem`): the import never writes over it (the rules' screen would replace it,
 * and says so; the admin mends it there first).
 */
export function rulesThere(res) {
  // Without the site's address the forms, their rules and notices are off (standalone; the server says
  // so: classic-theme-import.md §3.12, 5).
  if (res?.ok === false && res.reason === 'no-site-url') return { ok: false, why: words('cf7.no-site-url.rules') };
  if (!res?.ok) return { ok: false, why: words('cf7.rules.unreadable') };
  if (res.problem) return { ok: false, why: words('cf7.rules.broken') };
  return { ok: true, rules: Array.isArray(res.rules?.rules) ? res.rules.rules : [], hash: res.hash ?? null };
}

/**
 * What POST /api/rules saves: the rules there, then the new ones chosen (by the form's id), in order;
 * { ok: true, doc, added } or { ok: false, why }. `plans` are made again from the import's reports.
 */
export function rulesToSave(current, plans, chosen) {
  const added = plans.filter((p) => p.state === 'new' && chosen.has(p.formId)).map((p) => p.rule);
  if (added.length === 0) return { ok: true, doc: null, added: [] };
  const doc = { version: 1, rules: [...current, ...added] };
  const problem = checkRules(doc);
  if (problem !== null) return { ok: false, why: words('cf7.rules.conflict') };
  return { ok: true, doc, added };
}

/**
 * The recipients offered (§2.6, the owner's decision 2: fixed addresses only, none chosen at first):
 * [{ key, kind: 'address' | 'admin', address, forms: [titles], via, state: 'new' | 'already', note }].
 * The administrator's address of WordPress is not in the export: typed in (ADMIN_NOTE). `via`: '' when
 * it was a recipient (To) of a form, else where it was in the extra headers ('Cc', 'Bcc', 'Cc・Bcc':
 * the review of D2c, information; a hidden copy is said so). `notify`: GET /api/inquiries/notify's
 * settings (null when not read).
 */
export function recipientChoices(cf7, notify) {
  if (!cf7?.ok) return [];
  const have = new Set((notify?.to ?? []).map((a) => String(a).toLowerCase()));
  const titleOf = new Map(cf7.forms.map((f) => [f.id, f.shown ?? (f.title || f.name)]));
  const keyOf = (r) => (r.kind === 'admin' ? '\n' : String(r.address).toLowerCase());
  const vias = new Map();
  for (const f of cf7.forms) {
    for (const r of f.recipients ?? []) vias.set(keyOf(r), (vias.get(keyOf(r)) ?? new Set()).add(r.via));
  }
  const viaOf = (r) => {
    const v = vias.get(keyOf(r)) ?? new Set(['to']);
    return v.has('to') ? '' : [v.has('cc') ? 'Cc' : '', v.has('bcc') ? 'Bcc' : ''].filter(Boolean).join(words('cf7.names.separator'));
  };
  return cf7.recipients.map((r, i) => {
    const forms = r.forms.map((id) => titleOf.get(id) ?? String(id));
    const via = viaOf(r);
    if (r.kind === 'admin') return { key: `admin-${i}`, kind: 'admin', address: null, forms, via, state: 'new', note: ADMIN_NOTE };
    const already = have.has(r.address.toLowerCase());
    return { key: `address-${i}`, kind: 'address', address: r.address, forms, via, state: already ? 'already' : 'new', note: already ? words('cf7.to.already') : RECIPIENT_NOTE };
  });
}

/**
 * What to add of the addresses chosen (typed or ticked), for POST /api/inquiries/notify/add: { ok:
 * true, body: { to } (null for none), added } or { ok: false, why }. Only the addresses to add are
 * sent, never the whole settings: the server adds them to the recipients as they are when it writes,
 * on and content as they are (§2.6; the review of D2c, low-1: a change another admin made meanwhile is
 * kept). Each address is checked as the server checks one; none twice, nor one in `notify`'s (the
 * settings read, null for none; letter case aside); MAX_RECIPIENTS at most with those.
 */
export function notifyAfter(notify, chosen) {
  const there = notify?.to ?? [];
  const have = new Set(there.map((a) => String(a).toLowerCase()));
  const added = [];
  for (const raw of chosen) {
    const a = String(raw).trim();
    if (a === '') continue;
    if (!validAddress(a)) return { ok: false, why: words('cf7.to.not-address', { address: a }) };
    if (have.has(a.toLowerCase())) continue;
    have.add(a.toLowerCase());
    added.push(a);
  }
  if (added.length === 0) return { ok: true, body: null, added };
  if (there.length + added.length > MAX_RECIPIENTS) return { ok: false, why: words('cf7.to.too-many', { max: MAX_RECIPIENTS, count: there.length }) };
  return { ok: true, body: { to: added }, added };
}

/** What the server says when the forms sent do not match the converter's (422 code forms): the screen's own mistake. */
export const isFormsRefusal = (res) => res?.reason === 'import-invalid' && res?.code === 'forms';
export const FORMS_REFUSAL = words('cf7.export.refused');
