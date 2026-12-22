// What the list of plugins shows for each one (docs/design/plugins.md §4): its state in words, the
// button that changes it, and a note under it. Kept apart from the page so that it is tested. And the
// words of a plugin added from a zip on this list (nocode-plugins.md §4.4), the check before one
// whose parts pages use is turned off (§4.5), and a plugin's rules (§5.9). Taking one out is
// plugin-export-core.mjs. The words are the table's (words/<language>/plugins.json, admin-english.md
// §26); what a plugin wrote (its names, a rule's words) goes in as it is.

import { words, wordsParts } from './words.mjs';

const STATES = {
  on: words('plugins.state.on'),
  off: words('plugins.state.off'),
  changed: words('plugins.state.changed'),
  clash: words('plugins.state.clash'),
  broken: words('plugins.state.broken'),
  held: words('plugins.state.held'),
};

// Where the site shares the editor's address, only WebGenEngine's own scripts run (standalone.md §8.3).
const SAME_ORIGIN = words('plugins.note.same-origin');

// Sentences one after another, those there are (English puts a space between them).
const sentences = (...list) => list.filter((s) => s !== '').join(words('common.sentence.separator'));

// Names as one string: 「A」「B」.
const quotedNames = (names) => names.map((name) => words('plugins.quoted', { name })).join(words('plugins.quoted.separator'));

// A line in segments (ruleLine says what they are): what the plugin wrote as a segment of its own (value),
// the table's word cut at its {name}s with the segments given in their places, and lists of them.
const value = (text) => ({ text: String(text ?? ''), value: true });
const segments = (key, values = {}) => wordsParts(key, values).flat().map((p) => (typeof p === 'string' ? { text: p } : p));
const listed = (items, separator) => items.flatMap((item, i) => [...(i > 0 && separator !== '' ? [{ text: separator }] : []), ...item]);

/**
 * Where a plugin comes from, after its id and version (plugins.md §9): WebGenEngine's own (its bytes
 * are the ones WGE ships), and whether the operator put the copy that is used; one an admin added
 * from this screen (nocode-plugins.md §4.4). Nothing for another plugin the operator put, as before.
 *
 * @param {{bundled?: boolean, from?: string}} plugin
 */
export function originText(plugin) {
  if (plugin.from === 'added') return words('plugins.origin.added');
  if (plugin.bundled === true) return plugin.from === 'wge' ? words('plugins.origin.bundled') : words('plugins.origin.bundled-copy');
  if (plugin.bundled === false) return plugin.from === 'wge' ? words('plugins.origin.differs') : words('plugins.origin.same-id');
  return '';
}

/**
 * @param {{state: string, problem?: {key: string, message: string}, approved?: string[], permissions?: {id: string, label: string}[], id?: string, bundled?: boolean, sameOrigin?: boolean, from?: string}} plugin
 * @returns {{state: string, action: null | {kind: 'enable' | 'disable', text: string, primary: boolean}, note: string}}
 */
export function describePlugin(plugin) {
  // A new version whose scripts would be past what a page loads waits as one with new rights does (plugins.md §8.6.1 の 5).
  const scriptsMany = plugin.state === 'changed' && plugin.reason === 'scripts-many';
  const state = plugin.state === 'clash' && plugin.problem?.key === 'parts' ? words('plugins.state.clash-parts') : scriptsMany ? words('plugins.state.scripts-many') : (STATES[plugin.state] ?? plugin.state);
  const problem = plugin.problem ? `${plugin.problem.key}: ${plugin.problem.message}` : '';
  // One added from this screen is fixed by whoever made it, and added again (or deleted) here.
  const fixer = plugin.from === 'added' ? words('plugins.fix.added') : null;
  // Not WebGenEngine's own bytes, where only those may run: why, and no button that would be refused.
  if (plugin.sameOrigin === true && (plugin.state === 'off' || plugin.state === 'changed')) {
    return { state, action: null, note: plugin.bundled === false ? sentences(SAME_ORIGIN, words('plugins.note.same-origin-differs')) : SAME_ORIGIN };
  }
  switch (plugin.state) {
    case 'on':
      return { state, action: { kind: 'disable', text: words('plugins.action.disable'), primary: false }, note: '' };
    case 'off':
      return { state, action: { kind: 'enable', text: words('plugins.action.enable'), primary: true }, note: '' };
    case 'changed': {
      if (scriptsMany) {
        return { state, action: { kind: 'enable', text: words('plugins.action.enable-again'), primary: true }, note: words('plugins.note.scripts-many', { problem: plugin.problem?.message ?? '' }) };
      }
      const was = (plugin.approved ?? []).join(words('plugins.note.changed-separator')) || words('plugins.note.changed-none');
      return { state, action: { kind: 'enable', text: words('plugins.action.allow-again'), primary: true }, note: words('plugins.note.changed', { permissions: was }) };
    }
    case 'held':
      return {
        state,
        action: { kind: 'disable', text: words('plugins.action.disable'), primary: false },
        note: words('plugins.note.held', { id: plugin.id ?? '' }),
      };
    case 'clash':
      return { state, action: null, note: words('plugins.note.problem', { problem, fix: fixer ?? (plugin.problem?.key === 'parts' ? words('plugins.fix.clash-parts') : words('plugins.fix.clash-types')) }) };
    case 'broken':
      return { state, action: null, note: words('plugins.note.problem', { problem, fix: fixer ?? words('plugins.fix.broken') }) };
    default:
      return { state, action: null, note: problem };
  }
}

/** The line after a change, and whether it can be undone from there. */
export function changedText(name, kind) {
  return kind === 'enable' ? words('plugins.change.enabled', { name }) : words('plugins.change.disabled', { name });
}

/**
 * After turning one off: the plugins left off by a name it had whose approvals it forgot (offToo, the
 * review of #150), so they do not come on by themselves; "" when there are none.
 */
export function offTooText(offToo) {
  if (!Array.isArray(offToo) || offToo.length === 0) return '';
  return words('plugins.change.off-too', { names: quotedNames(offToo.map((o) => o.name)) });
}

/** Whether a plugin may be deleted here: one added from this screen that is not on (nocode-plugins.md §4.4). */
export const deletable = (plugin) => plugin?.from === 'added' && plugin.state !== 'on';

// "追加するもの: <kind> 「a」「b」" in segments (as ruleLine's), `key` the word of its kind: each name the
// plugin wrote apart, to be shown isolated (the second review of ⑤b, 低-b); none without any.
const addsLine = (key, labels) => (labels.length === 0 ? [] : segments(key, { names: listed(labels.map((l) => segments('plugins.quoted', { name: value(l) })), words('plugins.quoted.separator')) }));

/** What a plugin adds besides types and scripts: its parts, as one line in segments (none without them). */
export function partsLine(plugin) {
  return addsLine('plugins.adds.parts', (Array.isArray(plugin?.parts) ? plugin.parts : []).map((p) => p.label));
}

/** Its data types, as one line in segments (none without them). */
export function typesLine(plugin) {
  return addsLine('plugins.adds.types', (Array.isArray(plugin?.types) ? plugin.types : []).map((t) => t.label));
}

/** Its stylesheets (plugins.md §12.3), by their files' names, as one line in segments (none without them). */
export function stylesLine(plugin) {
  return addsLine('plugins.adds.styles', (Array.isArray(plugin?.styles) ? plugin.styles : []).filter((f) => typeof f === 'string'));
}

// ------------------------------------------------------------ a plugin's rules (nocode-plugins.md §5.9)

// A condition in words, by the field's name (the plugin's list knows no form's labels). As rules-core.mjs
// says them, kept here so that this page needs no other file.
const OPS = { equals: 'plugins.rule.equals', contains: 'plugins.rule.contains', filled: 'plugins.rule.filled', empty: 'plugins.rule.empty' };

/**
 * What one of a plugin's rules does, as it is declared (the admin reads it before allowing its rights),
 * in segments (the review of ⑤b, 低-1): WGE's words ({text}), what the plugin wrote ({text, value: true}:
 * its label, form, fields, subject, a condition's value, a data type's name — the page shows each apart,
 * isolated in <bdi>, so that it can never pass for WGE's words), and first the rule's state as WGE says
 * it ({text, state}). The form it is on, its conditions, and each action: the subject and the fields put in
 * (all of them when it names none), the data type and whose it is, and which field goes in which item.
 *
 * `listed`: the line of the list of plugins, where `off` is a rule an admin turned off on the rules' screen
 * (said as that screen says the plugin's own: 「無効（プラグインで設定）」). Elsewhere (the check of an
 * update) `off` is one that comes in off, said 「無効」.
 *
 * @param {{label: string, enabled?: boolean, off?: boolean, on: {form: string}, if?: {all?: object[], any?: object[]}, do: object[]}} rule
 * @param {{listed?: boolean}} [options]
 * @returns {{text: string, value?: boolean, state?: 'on'|'off'}[]}
 */
export function ruleLine(rule, { listed: inList = false } = {}) {
  const off = rule.enabled === false;
  // In the check of an update, one an admin turned off, or that comes in off (`off`, the review of #216);
  // in the list, one an admin turned off (A18's finding).
  const state = off ? words('plugins.rule.off-plugin') : rule.off === true ? (inList ? ADMIN_OFF : words('plugins.rule.off')) : words('plugins.rule.on');
  const rows = rule.if?.all ?? rule.if?.any ?? [];
  const conditions = rows.map((c) => segments(OPS[c.is] ?? 'plugins.rule.field', { field: value(c.field), value: value(c.value) }));
  return [
    { text: state, state: off || rule.off === true ? 'off' : 'on' },
    { text: ' ' },
    ...segments('plugins.rule.when', {
      label: value(rule.label),
      form: value(rule.on?.form),
      conditions: rows.length === 0 ? [] : segments('plugins.rule.conditions', { list: listed(conditions, words(rule.if?.all ? 'plugins.rule.and' : 'plugins.rule.or')) }),
    }),
    ...(rule.do ?? []).flatMap((a) => [{ text: words('common.list.separator') }, ...(a.action === 'notify' ? notifyLine(a) : entryLine(a))]),
  ];
}

// What a rule sends: the subject, and the fields put in (all of them when it names none).
function notifyLine(a) {
  const subject = value(a.subject);
  if (!Array.isArray(a.fields)) return segments('plugins.rule.notify-all', { subject });
  if (a.fields.length === 0) return segments('plugins.rule.notify-none', { subject });
  return segments('plugins.rule.notify-fields', { subject, fields: listed(a.fields.map((f) => [value(f)]), words('plugins.rule.notify-fields.separator')) });
}

// The draft a rule makes: the data type and whose it is, and which field goes in which item.
function entryLine(a) {
  const from = a.typeFrom === 'site' ? segments('plugins.rule.type-site')
    : a.typeFrom === 'self' ? segments('plugins.rule.type-self')
      : a.typeFrom?.plugin ? segments('plugins.rule.type-plugin', { plugin: value(a.typeFrom.plugin) })
        : segments('plugins.rule.type-none');
  const copies = Object.entries(a.map ?? {}).map(([item, field]) => segments('plugins.rule.copy', { field: value(field), item: value(item) }));
  return segments('plugins.rule.entry', { type: value(a.typeLabel ?? a.type), from, copies: listed(copies, words('common.list.separator')) });
}

/** Segments as plain words (the tests, and what a screen reader of the whole line reads). */
export const segmentsText = (segments) => (Array.isArray(segments) ? segments.map((s) => s.text).join('') : String(segments ?? ''));

/** A plugin's rules, a line each (none without rules); `options` as ruleLine's. */
export function rulesLines(plugin, options = {}) {
  return (Array.isArray(plugin?.rules) ? plugin.rules : []).map((rule) => ruleLine(rule, options));
}

/** A rule an admin turned off on the rules' screen, as the list of plugins says it (A18's finding). */
export const ADMIN_OFF = words('plugins.rule.off-admin');

/** Where to turn back on what an admin turned off, under a plugin's rules in the list; null when none is. */
export function rulesOffNote(plugin) {
  return (Array.isArray(plugin?.rules) ? plugin.rules : []).some((r) => r?.off === true) ? words('plugins.rules.off-note') : null;
}

/**
 * What an update does to the rules an admin turned off (the check's `ruleOffs`, A9; the review of #216,
 * 中-1), a line each, the rule's label apart: those that stay off, those this version has not, and the new
 * ones (and those the plugin had off, now on), which come in off where any of its rules is turned off.
 */
export function ruleOffsLines(ruleOffs) {
  const list = (key) => (Array.isArray(ruleOffs?.[key]) ? ruleOffs[key] : []);
  const named = (key, r) => segments(key, { label: value(r?.label) });
  return [
    ...list('kept').map((r) => named('plugins.rules.kept', r)),
    ...list('gone').map((r) => named('plugins.rules.gone', r)),
    // A rule the plugin had off in the version before, on in this one (wasOff; the second review of #216, 低-1).
    ...list('new').map((r) => named(r?.wasOff === true ? 'plugins.rules.woken' : 'plugins.rules.new', r)),
  ];
}

/**
 * Who sees what a plugin's rules copy into data, and where it stays: the facts the rules screen says
 * (rules-core.mjs's PRIVACY_NOTE; the review of ⑤b, 低-4), without what only the site's own rule's
 * author can do (choose the fields).
 */
export const RULES_PRIVACY = words('plugins.rules.privacy');

/** What stays of the drafts the rules made in a plugin's types, said before it is turned off (中-1). */
const draftsWords = (n) => words('plugins.disable.drafts', { count: n });

/** The question before deleting one added from the screen, with what stays of its types' drafts. */
export function deleteWords(plugin) {
  const n = Number.isInteger(plugin?.ruleDrafts) ? plugin.ruleDrafts : 0;
  return [words('plugins.delete.ask', { name: plugin?.name ?? '' }), ...(n > 0 ? [words('plugins.delete.ask-drafts', { count: n })] : [])].join('\n');
}

/** Pages as one line: 「A」「B」ほか 2 ページ (the first $max by their titles). */
export function pagesLine(pages, max = 3) {
  const titles = (Array.isArray(pages) ? pages : []).map((p) => p.title || p.id);
  return titles.length > max ? words('plugins.pages.more', { list: quotedNames(titles.slice(0, max)), count: titles.length - max }) : quotedNames(titles);
}

/**
 * The check before turning off a plugin whose parts pages use (nocode-plugins.md §4.5, §8 の 6 A), or
 * whose types hold drafts the rules made not looked at yet (§5.9; the review of ⑤b, 中-1): what it does
 * to them, said in words, or null when there is neither (turned off at once, as before). "copy" (the way
 * that keeps the pages) only when pages use its parts; "drafts" only when there are such drafts.
 */
export function disableCheck(plugin) {
  const pages = Array.isArray(plugin?.pages) ? plugin.pages : [];
  const drafts = Number.isInteger(plugin?.ruleDrafts) ? plugin.ruleDrafts : 0;
  if (plugin?.state !== 'on' || (pages.length === 0 && drafts === 0)) return null;
  if (pages.length === 0) return { pages, words: '', copy: null, plain: '', drafts: draftsWords(drafts) };
  const live = pages.filter((p) => p.live);
  const where = live.length > 0 ? words('plugins.disable.live', { count: live.length, pages: pagesLine(live) }) : words('plugins.disable.draft', { count: pages.length, pages: pagesLine(pages) });
  // Its data types go with it either way (only the parts are copied): their lists on the pages empty.
  const types = Array.isArray(plugin.types) ? plugin.types : [];
  const typesWords = types.length === 0 ? '' : words('plugins.disable.types', { names: quotedNames(types.map((t) => t.label)) });
  return {
    pages,
    words: words('plugins.disable.used', { name: plugin.name, where }),
    copy: sentences(words('plugins.disable.copy-note'), typesWords),
    plain: words('plugins.disable.plain-note'),
    drafts: drafts > 0 ? draftsWords(drafts) : '',
  };
}

/** The line after turning one off with its parts copied to the site. */
export function copiedText(name, copied) {
  const parts = Array.isArray(copied) ? copied.length : 0;
  return words('plugins.change.copied', { name, count: parts });
}

// ------------------------------------------------------------ adding one from a zip (§4.4)

/** What the check says of what adding it does: off until turned on, kept on, or waiting for new rights. */
export function afterWords(after) {
  return {
    off: words('plugins.check.after-off'),
    on: words('plugins.check.after-on'),
    changed: words('plugins.check.after-changed'),
    // Approved before but left off now, a name taken (the lines below say which): it stays so.
    clash: words('plugins.check.after-clash'),
  }[after] ?? '';
}

/** The check's result as lines: the plugin, what it adds, what becomes of the one before, what stops. */
export function checkLines(res) {
  const p = res?.plugin ?? {};
  const lines = [];
  // What it adds, each name it wrote apart (segments, shown isolated; the second review of ⑤b, 低-b).
  const what = [
    ...(p.parts ?? []).map((x) => segments('plugins.check.part', { label: value(x.label) })),
    ...(p.types ?? []).map((x) => segments('plugins.check.type', { label: value(x.label) })),
  ];
  if (what.length > 0) {
    lines.push(segments('plugins.check.adds', { list: listed(what, words('common.list.separator')), images: p.media > 0 ? segments('plugins.check.images', { count: p.media }) : [] }));
  }
  // Its rules (§5.9): each as declared, what copying into data means, and what this site makes of them.
  lines.push(...rulesLines(p));
  if ((p.rules ?? []).some((r) => (r.do ?? []).some((a) => a.action === 'entry'))) lines.push(RULES_PRIVACY);
  lines.push(...(Array.isArray(res?.ruleNotes) ? res.ruleNotes : []));
  lines.push(...ruleOffsLines(res?.ruleOffs));
  if (res?.update) lines.push(words('plugins.check.replaces', { name: res.previous?.name ?? p.name, version: res.previous?.version ? words('plugins.check.replaces-version', { version: res.previous.version }) : '' }));
  lines.push(afterWords(res?.after));
  // Kept on with the same rights, a new version's rules run as they are now, not approved again (§5.9);
  // those said off above do not (the plugin's, and those an admin turned off or that come in off; the
  // review of #216), and where none would run, nothing is said of running.
  const all = p.rules ?? [];
  const running = all.filter((r) => r.enabled !== false && r.off !== true);
  if (res?.update && res.after === 'on' && running.length > 0) {
    lines.push(words(running.length < all.length ? 'plugins.check.rules-run-some' : 'plugins.check.rules-run'));
  }
  if (Array.isArray(res?.stops) && res.stops.length > 0) lines.push(words('plugins.check.stops', { count: res.stops.length, pages: pagesLine(res.stops) }));
  // The server says which one stops (this one: the one on first keeps the name); the way out is a version renamed.
  for (const clash of res?.clashes ?? []) lines.push(sentences(clash, words('plugins.check.clash')));
  // Those left off by a name this one frees are not turned on by it (the review of 2026-12-11): they are turned off.
  for (const o of res?.offToo ?? []) lines.push(words('plugins.check.off-too', { name: o.name }));
  // The other sites its parts show or link to (the review of 2026-12-11): those past 30 and those whose
  // names cannot be shown are counted, never left out.
  const hosts = Array.isArray(p.external) ? p.external : [];
  const others = Number.isInteger(p.externalOthers) && p.externalOthers > 0 ? p.externalOthers : 0;
  if (hosts.length + others > 0) lines.push(words('plugins.check.external', { hosts: [...hosts, ...(others > 0 ? [words('plugins.check.external-others', { count: others })] : [])].join(words('common.list.separator')) }));
  if (Array.isArray(res?.ignored) && res.ignored.length > 0) lines.push(words('plugins.check.ignored', { files: res.ignored.join(words('common.list.separator')) }));
  return lines.filter((l) => l !== '');
}

// ------------------------------------------------------------ a zip imported into the site (nocode-plugins.md §4.9, v1's A5)

const WHAT = { parts: 'plugins.adopt.part', types: 'plugins.adopt.type', rules: 'plugins.adopt.rule' };

/**
 * What importing a zip into the site does to each thing (POST /api/plugin-files/adopt's judgement), a
 * line each, its label apart (what the zip wrote): what it makes or replaces, what it leaves (as it is,
 * changed on the site since the export), what it may not, and the site's references it points at the
 * types it brings. The way back of R1: no plugin is added.
 */
export function adoptLines(res) {
  const lines = [];
  const said = (kind, item) => {
    const line = (key, values = {}) => segments(key, { what: segments(WHAT[kind], { label: value(item.label) }), ...values });
    switch (item.state) {
      case 'new':
        return line(kind === 'parts' ? 'plugins.adopt.new-part' : kind === 'types' ? 'plugins.adopt.new-type' : 'plugins.adopt.new-rule');
      case 'change':
        return line(kind === 'parts' ? 'plugins.adopt.change-part' : 'plugins.adopt.change');
      case 'same':
        return line('plugins.adopt.same');
      case 'already':
        return line('plugins.adopt.already');
      case 'conflict':
        // Rules are not exported: one of the same id is the site's own, whatever the zip says.
        return line(kind === 'rules' ? 'plugins.adopt.conflict-rule' : res?.exported === true ? 'plugins.adopt.conflict' : 'plugins.adopt.conflict-unknown');
      default:
        return item.why === 'plugin' ? line('plugins.adopt.refused-plugin', { plugin: value(item.plugin?.name) })
          : item.why === 'deleted' ? line('plugins.adopt.refused-deleted')
            : item.why === 'no-forms' ? line('plugins.adopt.refused-no-forms')
              : item.why === 'too-many' ? line('plugins.adopt.refused-too-many')
                : line('plugins.adopt.refused-parts');
    }
  };
  for (const kind of ['parts', 'types', 'rules']) {
    for (const item of Array.isArray(res?.[kind]) ? res[kind] : []) lines.push(said(kind, item));
  }
  for (const r of Array.isArray(res?.refs) ? res.refs : []) {
    lines.push(segments('plugins.adopt.ref', { type: value(r.typeLabel), field: value(r.field) }));
  }
  if (lines.length === 0) lines.push(words('plugins.adopt.nothing'));
  return lines;
}

/** Whether a judgement writes anything (else the button that imports is not offered). */
export const adoptWrites = (res) => ['parts', 'types', 'rules'].some((k) => (Array.isArray(res?.[k]) ? res[k] : []).some((i) => i.state === 'new' || i.state === 'change'));

/**
 * What importing into the site did (the answer's "taken"): a sentence, each thing that did not go in
 * said with why (another's change meanwhile, a refusal of the screen's own check).
 */
export function adoptedText(res) {
  const t = res?.taken ?? {};
  const failed = [];
  const why = (r) => (r?.status === 409 ? words('plugins.adopted.why-changed') : r?.message ?? words('plugins.adopted.why-not-saved'));
  if (t.types && t.types.ok !== true) failed.push(words('plugins.adopted.types', { why: why(t.types) }));
  if (t.rules && t.rules.ok !== true) failed.push(words('plugins.adopted.rules', { why: why(t.rules) }));
  for (const [name, p] of Object.entries(t.parts ?? {})) {
    if (p?.ok !== true) failed.push(words('plugins.adopted.part', { name, why: why(p) }));
  }
  const parts = Object.values(t.parts ?? {}).some((p) => p?.ok === true);
  const done = sentences(words('plugins.adopted.done'), parts ? words('plugins.adopted.parts-draft') : '');
  return failed.length === 0 ? done : sentences(done, words('plugins.adopted.failed', { list: failed.join(words('common.list.separator')) }));
}

/** Why a zip was not checked or added, in words; null when the reason is not one of these (said as the server says it). */
export function importRefusal(res) {
  if (['scripts', 'styles', 'reserved-id', 'manifest', 'storage', 'on', 'too-many', 'too-large', 'clash'].includes(res?.reason) && typeof res.message === 'string') return res.message;
  if (res?.reason === 'invalid') {
    return words('plugins.import.invalid', { key: res.problem?.key ?? '', message: res.problem?.message ?? '' });
  }
  return null;
}
