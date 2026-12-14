// The words and the grouping of the screen for the site's source as a zip (source.html,
// docs/design/site-export.md §7): what the server's check says of each file, in the admin's words,
// and why a zip or a download was refused. No DOM here, so node tests it (source-core.test.mjs).

import { sizeLabel } from './operations-core.mjs';
import { addressShown } from './posts-core.mjs';
import { words } from './words.mjs';

export { sizeLabel };

/** What each part's id is called. */
const PARTS = { 'part-header': words('source.part.header'), 'part-footer': words('source.part.footer'), 'part-404': words('source.part.not-found') };
const LANGS = { en: words('source.lang.en'), ja: words('source.lang.ja') };
const KINDS = { page: words('source.kind.page'), other: words('source.kind.page'), part: words('source.kind.part'), post: words('source.kind.post'), entry: words('source.kind.entry'), media: words('source.kind.media'), settings: words('source.kind.settings') };

/** The groups of the check, in the order the screen shows them, each with its heading. */
export const GROUPS = [
  { key: 'problem', title: words('source.group.problem'), states: ['error', 'conflict', 'refused'] },
  { key: 'change', title: words('source.group.change'), states: ['change'] },
  { key: 'new', title: words('source.group.new'), states: ['new'] },
  { key: 'kept', title: words('source.group.kept'), states: ['kept'] },
  { key: 'missing', title: words('source.group.missing'), states: ['missing'] },
  { key: 'unread', title: words('source.group.unread'), states: ['unread'] },
  { key: 'same', title: words('source.group.same'), states: ['same'] },
];

/** The check's items by group, the empty groups left out; each group's items as they came. */
export function groupItems(items) {
  return GROUPS.map((g) => ({ ...g, items: (items ?? []).filter((it) => g.states.includes(it?.state)) })).filter((g) => g.items.length > 0);
}

/** How many files putting the zip back would write. */
export const importable = (items) => (items ?? []).filter((it) => it?.state === 'change' || it?.state === 'new').length;

/** One line of counts: 「変更 3 件・新規 2 件・インポートできない 1 件・変更なし 10 件」. */
export function summaryLine(items) {
  const count = (states) => (items ?? []).filter((it) => states.includes(it?.state)).length;
  const parts = [
    [words('source.summary.change'), count(['change'])],
    [words('source.summary.new'), count(['new'])],
    [words('source.summary.problem'), count(['error', 'conflict', 'refused'])],
    [words('source.summary.kept'), count(['kept'])],
    [words('source.summary.missing'), count(['missing'])],
    [words('source.summary.unread'), count(['unread'])],
    [words('source.summary.same'), count(['same'])],
  ].filter(([, n]) => n > 0);
  return parts.length === 0 ? words('source.summary.empty') : parts.map(([w, n]) => words('source.summary.item', { what: w, count: n })).join(words('source.summary.separator'));
}

/**
 * What a file is, as the list names it: the page it goes to as the site has it (its title, and a
 * page's address: the server says them, never the manifest; review 2026-12-10), else what it is.
 */
export function itemLabel(item) {
  const kind = item?.kind === 'media' && /\.pdf$/.test(item.file ?? '') ? 'PDF' : KINDS[item?.kind] ?? words('source.kind.file');
  if (item?.kind === 'part') {
    const lang = /^part-(header|footer)-([a-z]{2})$/.exec(item.id ?? '');
    const name = PARTS[item.id] ?? (lang ? words('source.part.lang', { part: PARTS[`part-${lang[1]}`], lang: LANGS[lang[2]] ?? lang[2] }) : item.id ?? item.file);
    return words('source.item.kind-name', { kind, name });
  }
  const where = (item?.kind === 'page' || item?.kind === 'other') && typeof item.path === 'string' ? words('source.item.where', { path: addressShown(item.path) }) : '';
  if (typeof item?.title === 'string' && item.title !== '') return words('source.item.labeled', { kind, title: item.title, where });
  if (item?.kind === 'settings') return words('source.item.kind-name', { kind, name: item.file });
  return item?.kind in KINDS ? words('source.item.kind-name', { kind, name: item.file }) : item?.file ?? '';
}

/** Words for what the server's parser said of a page, as the editor says them: 「3 行 1 列: …」. */
function sourceWords(error) {
  if (error?.code === 'too-large') return words('source.error.too-large');
  if (Number.isInteger(error?.line)) return words('source.error.at', { line: error.line, column: error.column, message: error.message ?? error.code });
  if (error?.code === 'E_DATA_JSON') return words('source.error.data-json');
  if (error?.code === 'E_DATA_FIELD') return words('source.error.data-field', { field: error.field });
  if (error?.code === 'E_DATA_VALUE') return words('source.error.data-value', { field: error.field });
  if (error?.code === 'no-type') return words('source.error.no-type', { field: error.field });
  return words('source.error.generic');
}

/** Why a file is refused or not read, or what is said of it, in words; '' for nothing to say. */
export function itemNote(item) {
  const reason = item?.reason;
  switch (item?.state) {
    case 'error':
      return sourceWords(item.error);
    case 'conflict':
      return words('source.note.conflict');
    case 'missing':
      return words(item.kind === 'settings' || item.kind === 'media' ? 'source.note.missing-keep' : 'source.note.missing');
    case 'kept':
      if (reason === 'unused') return words('source.note.kept-unused');
      return words('source.note.kept');
    case 'same':
      return reason === 'already' ? words('source.note.same-already') : '';
    case 'change':
    case 'new':
      return newWords(item);
    default:
      return refusalWords(item);
  }
}

function newWords(item) {
  const notes = [];
  if (item.state === 'new' && item.kind === 'post' && item.date) notes.push(words('source.note.new-date', { date: item.date }));
  if (item.state === 'new' && item.kind === 'media') notes.push(words('source.note.new-media'));
  if (Array.isArray(item.meta) && item.meta.length > 0) notes.push(metaWords(item.meta));
  if (Array.isArray(item.missingMedia) && item.missingMedia.length > 0) notes.push(words('source.note.missing-media', { files: item.missingMedia.join(words('common.list.separator')) }));
  return notes.join(words('source.note.sentences-separator'));
}

const META = {
  title: words('source.meta.title'),
  description: words('source.meta.description'),
  date: words('source.meta.date'),
  path: words('source.meta.path'),
  featured: words('source.meta.featured'),
  seoTitle: words('source.meta.seo-title'),
  noindex: words('source.meta.noindex'),
};

/** The titles and such the manifest says otherwise than the site: never put back. */
export function metaWords(keys) {
  return words('source.meta.kept', { names: keys.map((k) => META[k] ?? k).join(words('source.meta.separator')) });
}

function refusalWords(item) {
  const forPost = item?.kind === 'post';
  return {
    deleted: words('source.refusal.deleted'),
    moved: words('source.refusal.moved', { fileAddress: addressShown(item?.fileAddress ?? ''), path: addressShown(item?.path ?? '') }),
    'too-many-new': words('source.refusal.too-many-new'),
    gone: words('source.refusal.gone'),
    kind: words('source.refusal.kind'),
    translation: words('source.refusal.translation'),
    path: words('source.refusal.path'),
    'path-taken': words('source.refusal.path-taken'),
    'not-site': words('source.refusal.not-site'),
    'not-blog': words('source.refusal.not-blog'),
    id: words(forPost ? 'source.refusal.id-post' : 'source.refusal.id-entry'),
    exists: words('source.refusal.exists'),
    part: words('source.refusal.part'),
    'no-type': words('source.refusal.no-type'),
    'manifest-item': words('source.refusal.manifest-item'),
    unknown: words('source.refusal.unknown'),
    name: words('source.refusal.name'),
    'too-large': words('source.refusal.too-large'),
    encoding: words('source.refusal.encoding'),
    media: words('source.refusal.media'),
  }[item?.reason] ?? '';
}

/** Why the server refused a zip as a whole, in words. `limit` is the server's limit in bytes. */
export function zipRefusal(res, limit) {
  const which = typeof res?.entry === 'string' && res.entry !== '' ? words('source.zip.entry', { entry: res.entry }) : '';
  if (res?.reason === 'too-large') return words('source.zip.too-large', { limit: sizeLabel(res.limit ?? limit) });
  if (res?.reason === 'manifest') {
    return {
      missing: words('source.zip.manifest.missing'),
      names: words('source.zip.manifest.names'),
      json: words('source.zip.manifest.bad-json'),
      format: words('source.zip.manifest.format'),
      version: words('source.zip.manifest.version'),
      files: words('source.zip.manifest.bad-json'),
    }[res.problem] ?? words('source.zip.manifest.fallback');
  }
  if (res?.reason === 'failed') return words('source.zip.failed');
  if (res?.reason !== 'zip') return null;
  const remake = words('source.zip.remake');
  const reasons = {
    'too-large': words('source.zip.entry-too-large-limit', { limit: sizeLabel(limit) }),
    'not-zip': words('source.zip.not-zip'),
    backslash: words('source.zip.backslash', { remake }),
    zip64: words('source.zip.zip64', { remake }),
    'multi-disk': words('source.zip.multi-disk', { remake }),
    encrypted: words('source.zip.encrypted'),
    flags: words('source.zip.flags', { remake }),
    method: words('source.zip.method', { remake }),
    'no-zlib': words('source.zip.no-zlib'),
    name: words('source.zip.name'),
    symlink: words('source.zip.symlink'),
    duplicate: words('source.zip.duplicate'),
    'too-many': words('source.zip.too-many'),
    'entry-too-large': words('source.zip.entry-too-large'),
    'total-too-large': words('source.zip.total-too-large'),
    layout: words('source.zip.corrupt-layout', { remake }),
    mismatch: words('source.zip.corrupt-layout', { remake }),
    overlap: words('source.zip.overlap'),
    corrupt: words('source.zip.corrupt'),
    crc: words('source.zip.crc'),
  };
  return which + (reasons[res.zip] ?? words('source.zip.unreadable'));
}

/** Why a file is not sent at all: larger than the server takes. Null when it may be sent. */
export function fileRefusal(size, limit) {
  if (!Number.isFinite(size) || !Number.isFinite(limit) || size <= limit) return null;
  return words('source.file.too-large', { size: sizeLabel(size), limit: sizeLabel(limit) });
}

/** Why the download was not made, in words (what was too large: the sources, the pictures, the zip). */
export function exportRefusal(res) {
  if (res?.reason !== 'too-large') return res?.reason === 'failed' ? words('source.export.failed') : null;
  if (res.what === 'sources') return sourcesTooLarge(res.bytes, res.limit);
  if (res.what === 'zip') return words('source.export.zip-too-large', { bytes: sizeLabel(res.bytes), limit: sizeLabel(res.limit) });
  return words('source.export.media-too-large', { bytes: sizeLabel(res.bytes), limit: sizeLabel(res.limit) });
}

/** The sources of a choice larger than an export of this server can hold: why it cannot be had, or null. */
export function sourcesTooLarge(bytes, limit) {
  if (!Number.isFinite(bytes) || !Number.isFinite(limit) || bytes <= limit) return null;
  return words('source.export.sources-too-large', { bytes: sizeLabel(bytes), limit: sizeLabel(limit) });
}

/** What is said after a download whose zip left pages out (two pages with one file's name). */
export function skippedNote(count) {
  const n = Number.parseInt(String(count ?? '0'), 10);
  return n > 0 ? words('source.export.skipped', { count: n }) : '';
}

/** The line about the pictures' choice: how large they make the zip, and whether it can be. */
export function mediaNote(media, limit) {
  if (!media || media.count === 0) return { text: words('source.media.none'), disabled: true };
  const text = words('source.media.size', { count: media.count, size: sizeLabel(media.bytes) });
  if (Number.isFinite(limit) && media.bytes > limit) return { text: words('source.media.over-limit', { text, limit: sizeLabel(limit) }), disabled: true };
  return { text, disabled: false };
}

/** What putting back did, in a line, and what failed with why. */
export function resultLine(res) {
  const done = res?.done ?? 0;
  const failed = res?.failed ?? 0;
  if (done === 0 && failed === 0) return words('source.result.none');
  if (done > 0 && failed === 0) return words('source.result.done', { count: done });
  if (done === 0) return words('source.result.failed', { count: failed });
  return words('source.result.mixed', { done, failed });
}

/** Why one file failed while being put back. */
export function failedWords(result) {
  return {
    conflict: words('source.failed.conflict'),
    'path-taken': words('source.failed.path-taken'),
    exists: words('source.failed.exists'),
    invalid: result?.error ? sourceWords(result.error) : words('source.error.generic'),
    'invalid-path': words('source.failed.invalid-path'),
    'invalid-title': words('source.failed.invalid-title'),
    'not-loaded': words('source.failed.not-loaded'),
    deleted: words('source.failed.deleted'),
    changed: words('source.failed.changed'),
    'not-used': words('source.failed.not-used'),
  }[result?.reason] ?? words('source.failed.generic');
}

/** The file name a download says (Content-Disposition), or a plain one. */
export function filenameOf(disposition) {
  const m = /filename="([A-Za-z0-9._-]+)"/.exec(String(disposition ?? ''));
  return m ? m[1] : 'webgenengine-source.zip';
}
