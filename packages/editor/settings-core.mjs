// The site's settings on its own (settings.html; docs/design/site-settings.md §3, §5): what kind of
// site it is, its names, languages, icon and share picture, as GET|POST /api/settings say them
// (SiteAdmin.php). Apart from the page, so the tests run it without a browser. The values are those
// of an edition's settings (editions.md §4), and their checks are the editions' screen's
// (editions-core.mjs settingsProblems); what the operator's settings.php gives is shown, never sent.

import { LANG_CHOICES, otherNameKey, PASTE_PROBLEMS, pastedFrom, SEARCH_KEYS, searchFormOk, settingsProblems, settingsRefusal, SETTING_KEYS } from './editions-core.mjs';
import { endSentence, words, wordsLang } from './words.mjs';

/** The kinds of site, as the server names them (SiteAdmin::KINDS but none, which is no kind chosen). */
export const KINDS = ['site', 'blog', 'site-blog'];

/** Each kind in words: what it is called and what it makes. */
export const KIND_WORDS = {
  site: { title: words('settings.kind.site.title'), hint: words('settings.kind.site.hint') },
  blog: { title: words('settings.kind.blog.title'), hint: words('settings.kind.blog.hint') },
  'site-blog': { title: words('settings.kind.site-blog.title'), hint: words('settings.kind.site-blog.hint') },
  none: { title: words('settings.kind.none.title'), hint: '' },
};

/**
 * The fields of the page, in its order: [key, label, hint, group]. The group says where it is shown
 * ("names": by the kind; "langs" and "share": a site with a name only; "search": any kind of site, Search
 * Console's token, Google Analytics and Google Tag Manager, analytics.md, tag-manager.md; "time": any
 * kind's time zone, site-settings.md §12). A setting added to the server
 * (SiteAdmin::KEYS) is shown by adding its row here (site-settings.md §8).
 */
export const FIELDS = [
  ['name', words('settings.field.name.label'), words('settings.field.name.hint'), 'names'],
  ['blogTitle', words('settings.field.blog-title.label'), words('settings.field.blog-title.hint'), 'names'],
  ['langs', words('settings.field.langs.label'), words('settings.field.langs.hint'), 'langs'],
  ['nameEn', words('settings.field.name-en.label'), words('settings.field.name-en.hint'), 'langs'],
  ['nameJa', words('settings.field.name-ja.label'), words('settings.field.name-ja.hint'), 'langs'],
  ['icon', words('settings.field.icon.label'), words('settings.field.icon.hint'), 'share'],
  ['image', words('settings.field.image.label'), words('settings.field.image.hint'), 'share'],
  ['pageType', words('settings.field.page-type.label'), words('settings.field.page-type.hint'), 'share'],
  ['verification', words('settings.field.verification.label'), words('settings.field.verification.hint'), 'search'],
  ['analytics', words('settings.field.analytics.label'), words('settings.field.analytics.hint'), 'search'],
  ['tagManager', words('settings.field.tag-manager.label'), words('settings.field.tag-manager.hint'), 'search'],
  ['timeZone', words('settings.field.time-zone.label'), words('settings.field.time-zone.hint'), 'time'],
];

/**
 * The settings of a site on its own (SiteAdmin::KEYS): an edition's (SETTING_KEYS, editions-core.mjs)
 * and its time zone, which an edition does not have (site-settings.md §12).
 */
export const SITE_KEYS = [...SETTING_KEYS, 'timeZone'];

/** The time zone when none is chosen (Schedules::DEFAULT_TIME_ZONE): chosen as "", and never kept. */
export const DEFAULT_ZONE = 'Asia/Tokyo';

/** The first part of a zone's name in words, the groups of the list (IANA's regions). */
const REGIONS = {
  Asia: words('settings.region.asia'),
  Europe: words('settings.region.europe'),
  America: words('settings.region.america'),
  Africa: words('settings.region.africa'),
  Australia: words('settings.region.australia'),
  Pacific: words('settings.region.pacific'),
  Atlantic: words('settings.region.atlantic'),
  Indian: words('settings.region.indian'),
  Antarctica: words('settings.region.antarctica'),
  Arctic: words('settings.region.arctic'),
};

/**
 * How far a zone is from UTC at $now, as "UTC+09:00" (the browser's own tables: Intl). Null where
 * the browser cannot say (a zone it does not know, or an older browser): the name is shown alone.
 */
export function zoneOffset(zone, now = new Date()) {
  try {
    const part = new Intl.DateTimeFormat('en-US', { timeZone: zone, timeZoneName: 'longOffset' }).formatToParts(now).find((p) => p.type === 'timeZoneName')?.value ?? '';
    const m = /^GMT(?:([+-])(\d{2}):(\d{2}))?$/.exec(part);
    if (m === null) return null;
    return m[1] === undefined ? 'UTC+00:00' : `UTC${m[1]}${m[2]}:${m[3]}`;
  } catch {
    return null;
  }
}

/** A zone as the list says it: its name and, where the browser can say, how far it is from UTC. */
export function zoneLabel(zone, now = new Date()) {
  const offset = zoneOffset(zone, now);
  return offset === null ? zone : words('settings.zone.label', { zone, offset });
}

/**
 * The list of time zones to choose from ($zones: the server's, GET /api/settings timeZones): first
 * Japan's (the default, chosen as "") and UTC, then the rest by region, each in the server's order.
 * A value chosen before that the list has not (a name the time zone database renamed) is kept first.
 *
 * @returns {{ top: [string, string][], groups: [string, [string, string][]][] }}
 */
export function zoneChoices(zones, current = '', now = new Date()) {
  const offset = zoneOffset(DEFAULT_ZONE, now);
  const tokyo = offset === null
    ? words('settings.zone.tokyo', { zone: DEFAULT_ZONE })
    : words('settings.zone.tokyo-offset', { zone: DEFAULT_ZONE, offset });
  const top = [['', tokyo], ['UTC', words('settings.zone.utc')]];
  const list = Array.isArray(zones) ? zones.filter((z) => typeof z === 'string') : [];
  if (current !== '' && current !== 'UTC' && !list.includes(current)) top.push([current, zoneLabel(current, now)]);
  const other = words('settings.region.other');
  const groups = new Map();
  for (const zone of list) {
    if (zone === DEFAULT_ZONE || zone === 'UTC') continue;
    const region = REGIONS[zone.split('/')[0]] ?? other;
    if (!groups.has(region)) groups.set(region, []);
    groups.get(region).push([zone, zoneLabel(zone, now)]);
  }
  const order = [...Object.values(REGIONS), other];
  return { top, groups: [...groups.entries()].sort(([a], [b]) => order.indexOf(a) - order.indexOf(b)) };
}

/** Said under Google Analytics' field, whatever its state (the owner's words; not legal advice). */
export const ANALYTICS_PRIVACY = words('settings.analytics.privacy');
/** Said under Google Tag Manager's field the same way: what the container's tags send is the admins' choice there. */
export const TAG_MANAGER_PRIVACY = words('settings.tag-manager.privacy');

/** Why Google Analytics cannot be on here (the server's refusal says the same, SiteAdmin::ANALYTICS_REFUSED). */
export const ANALYTICS_WHY = words('settings.analytics.why');
export const ANALYTICS_BLOCKED = words('settings.analytics.blocked', { why: ANALYTICS_WHY });

/**
 * The value of Search Console's, Google Analytics' or Google Tag Manager's field from what was pasted
 * or typed there: {value, picked, problem} (editions-core.mjs verificationFrom, analyticsFrom, tagManagerFrom).
 */
export const pastedValue = (key, text) => pastedFrom(key, text);

/** The fields of Google's scripts, which run on the pages only where the site's own scripts may (analytics.md §4, tag-manager.md §5). */
export const SCRIPT_KEYS = ['analytics', 'tagManager'];

/**
 * What Google Analytics' (or Google Tag Manager's, $key) field says of where the site is (GET
 * /api/settings analyticsAllowed, which says it of both): "on" (it may be set), "blocked" (not here,
 * and none is set), "held" (one is set but not written here).
 */
export function analyticsState(loaded, key = 'analytics') {
  if (loaded.analyticsAllowed) return 'on';
  return (loaded.settings[key] ?? '') === '' ? 'blocked' : 'held';
}

/** The choices of a field that is chosen, not typed: [value, words]. */
export const CHOICES = {
  langs: LANG_CHOICES,
  pageType: [['', words('settings.page-type.site')], ['article', words('settings.page-type.article')]],
};

/** The longer side each picture is made at most before it is sent (media.mjs imageForUpload). */
export const MAX_SIDES = { icon: 512, image: 1200 };

const named = (kind) => kind === 'site' || kind === 'site-blog';
const blogged = (kind) => kind === 'blog' || kind === 'site-blog';

/** The kind the values make: with a name, a site of pages; with a blog's name, a blog (in it, or alone). */
export function kindOf(s) {
  const n = (s.name ?? '').trim() !== '';
  const b = (s.blogTitle ?? '').trim() !== '';
  return n ? (b ? 'site-blog' : 'site') : (b ? 'blog' : 'none');
}

/**
 * GET or POST /api/settings read: every value a string, the keys the operator's file gives, the
 * kind and the kinds it may become now, whether the site was only just set up, the file's hash and
 * what is wrong with it. Null when it is not that answer.
 */
export function readSiteSettings(data) {
  if (data?.wge !== 1 || data.ok !== true || data.settings === null || typeof data.settings !== 'object') return null;
  const settings = Object.fromEntries(SITE_KEYS.map((k) => [k, typeof data.settings[k] === 'string' ? data.settings[k].trim() : '']));
  // Japan's is the default, chosen as "" (the server keeps none for it).
  if (settings.timeZone === DEFAULT_ZONE) settings.timeZone = '';
  const kind = [...KINDS, 'none'].includes(data.kind) ? data.kind : kindOf(settings);
  const kinds = Array.isArray(data.kinds) ? KINDS.filter((k) => data.kinds.includes(k)) : [];
  return {
    settings,
    // The time zones to choose from (the server's: PHP's names).
    zones: Array.isArray(data.timeZones) ? data.timeZones.filter((z) => typeof z === 'string') : [],
    fixed: Array.isArray(data.fixed) ? SITE_KEYS.filter((k) => data.fixed.includes(k)) : [],
    kind,
    kinds: kind === 'none' || kinds.includes(kind) ? kinds : [kind, ...kinds],
    firstTime: data.firstTime === true,
    published: data.published === true,
    hash: typeof data.hash === 'string' && /^[0-9a-f]{64}$/.test(data.hash) ? data.hash : null,
    problem: typeof data.problem === 'string' && data.problem !== '' ? data.problem : null,
    // Whether Google Analytics may be on here (the site on an origin of its own, or the operator allowed its scripts).
    analyticsAllowed: data.analyticsAllowed === true,
  };
}

/**
 * The values with the kind chosen: the name or the blog's name it has none of are let go (and what
 * only a site with a name uses), unless the operator's file gives them; one it newly has starts
 * empty, to be typed.
 */
export function withKind(s, kind, fixed = []) {
  const out = { ...s };
  const free = (k) => !fixed.includes(k);
  if (!named(kind)) {
    for (const k of ['name', 'nameEn', 'nameJa', 'langs', 'icon', 'image', 'pageType']) if (free(k)) out[k] = '';
  }
  if (!blogged(kind) && free('blogTitle')) out.blogTitle = '';
  return out;
}

/**
 * Which fields are shown for the kind and the languages: the names the kind has; the languages, the
 * other language's name (the one the languages make) and the pictures for a site with a name.
 */
export function shownFields(kind, langs) {
  const other = otherNameKey(langs ?? '');
  return FIELDS.map(([k]) => k).filter((k) => {
    // The time zone: any kind's (a blog's posts are dated too, and backups are taken of every site).
    if (k === 'timeZone') return true;
    if (k === 'name') return named(kind);
    if (k === 'blogTitle') return blogged(kind);
    if (k === 'nameEn' || k === 'nameJa') return named(kind) && other === k;
    // Search Console, Google Analytics and Google Tag Manager: any kind of site's (analytics.md).
    if (SEARCH_KEYS.includes(k)) return kind !== 'none';
    return named(kind);
  });
}

/**
 * The values to send for the kind: those of the fields it shows (with the languages chosen), the rest
 * let go, so that nothing hidden (the other language's name after the languages changed, a site's
 * pictures after a blog alone was chosen) is kept or refused unseen. The operator's are as they are.
 */
export function sentValues(s, kind, fixed = []) {
  const base = withKind(s, kind, fixed);
  const shown = shownFields(kind, base.langs);
  return Object.fromEntries(SITE_KEYS.map((k) => [k, fixed.includes(k) || shown.includes(k) ? (base[k] ?? '') : '']));
}

/**
 * What is wrong with the values for the kind, field by field: a name the kind needs and has not, and
 * then each value as the server checks it (editions-core.mjs). The operator's values are not said.
 */
export function siteProblems(s, kind, fixed = []) {
  const out = {};
  if (kind === 'none') out.kind = words('settings.problem.kind');
  if (named(kind) && (s.name ?? '').trim() === '') out.name = words('settings.problem.name');
  if (blogged(kind) && (s.blogTitle ?? '').trim() === '') out.blogTitle = words('settings.problem.blog-title');
  const all = settingsProblems({ ...Object.fromEntries(SETTING_KEYS.map((x) => [x, ''])), ...s }, null);
  // Google Analytics with Google Tag Manager the operator's file gives: said on the field that may change.
  if (all.tagManager === PASTE_PROBLEMS.tagManager.both && fixed.includes('tagManager')) {
    delete all.tagManager;
    all.analytics ??= PASTE_PROBLEMS.tagManager.both;
  }
  for (const [k, problem] of Object.entries(all)) {
    if (!fixed.includes(k) && out[k] === undefined && shownFields(kind, s.langs).includes(k)) out[k] = problem;
  }
  return out;
}

/** Whether two sets of values say the same (each trimmed, as the server keeps them). */
export const sameValues = (a, b) => SITE_KEYS.every((k) => (a[k] ?? '').trim() === (b[k] ?? '').trim());

/** The body of POST /api/settings: the values the screen sets (trimmed; the operator's are not sent) and the hash read. */
export function siteSettingsBody(s, fixed, hash) {
  return { settings: Object.fromEntries(SITE_KEYS.filter((k) => !fixed.includes(k)).map((k) => [k, (s[k] ?? '').trim()])), expectedHash: hash };
}

/**
 * Whether what the server says of a refusal is for people, to be shown as it is: in Japanese, or in
 * English on a screen in English. Not its check of a value's form, in the code's words
 * (Editions::checkSettings: "settings.icon, settings.image, …: …"), which the screen says in its own.
 */
const forPeople = (message) => typeof message === 'string'
  && (/[぀-ヿ一-鿿]/.test(message) || (wordsLang() === 'en' && message !== '' && !message.startsWith('settings.')));

/** The server's refusal on the field it names (or the kind's), in the screen's words: as an edition's settings are refused. */
export function siteRefusal(res) {
  const why = settingsRefusal(res);
  if (res?.reason === 'forbidden') return { field: null, text: words('settings.status.forbidden') };
  // The time zone is a site's own (not an edition's): its field, in the server's words or these.
  if (res?.reason === 'site-settings' && res.key === 'timeZone') return { field: 'timeZone', text: forPeople(res.message) ? res.message : words('settings.refusal.timezone') };
  return why;
}

/**
 * A picture sent with POST /api/media (its "src", ../media/<name>) as the setting keeps it: a path
 * from the site's root (Site::SHARED), where the site serves it. Null when it is not one of those.
 */
export function mediaSetting(src) {
  const m = /^\.\.\/media\/([0-9a-f]{16}\.(?:jpg|png|gif|webp))$/.exec(src ?? '');
  return m === null ? null : `/media/${m[1]}`;
}

/**
 * Where the page shows a picture of a setting: the editor's own copy of one sent here, the address of
 * one elsewhere, or one in the site's folder seen at the site's address. Null when it cannot be seen.
 */
export function previewOf(value, siteUrl = null) {
  const m = /^\/media\/([0-9a-f]{16}\.(?:jpg|png|gif|webp))$/.exec(value ?? '');
  if (m !== null) return `../media/${m[1]}`;
  if (/^https?:\/\/[^\s"<>]+$/.test(value ?? '')) return value;
  if (typeof siteUrl === 'string' && /^https?:\/\//.test(siteUrl) && /^\/(?!\/)[^\s"<>]*$/.test(value ?? '')) return siteUrl.replace(/\/?$/, '') + value;
  return null;
}

/**
 * What the page says under the kinds: why some cannot be chosen (the operator's names, or something
 * was published: the addresses of what was published follow from the kind), or that it may still
 * change.
 */
export function kindNote(loaded) {
  const byFile = loaded.fixed.includes('name') || loaded.fixed.includes('blogTitle');
  if (loaded.fixed.includes('name') && loaded.fixed.includes('blogTitle')) return words('settings.kind-note.fixed-both');
  if (loaded.published) {
    return words(loaded.kinds.includes('site-blog') && loaded.kind === 'site'
      ? 'settings.kind-note.published-add-blog'
      : 'settings.kind-note.published-fixed');
  }
  if (byFile) return words('settings.kind-note.fixed-name');
  return words('settings.kind-note.mutable');
}

// ------------------------------------------------------------ the versions before (site-settings.md §6.2.6)

/** A version's name as the server makes it (SiteFiles::SITE_VERSION). */
const SITE_VERSION = /^site-\d{8}-\d{6}(?:-\d{1,4})?\.json$/;

/**
 * GET /api/settings/history read: the versions kept before, the newest first ({ name, at, hash,
 * settings (each of SITE_KEYS, a string, "" where it has none; null when unreadable), current,
 * problem }), the hash now and how many are kept; null when not answered as such (a server without
 * the way). A version not named as the server names them is left out. What the server says of a
 * version is not checked by it: the screen shows it as text only.
 */
export function readSettingsHistory(data) {
  if (data?.ok !== true || !Array.isArray(data.versions)) return null;
  const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
  const versions = data.versions.filter((v) => isObject(v) && typeof v.name === 'string' && SITE_VERSION.test(v.name) && Number.isFinite(v.at)).map((v) => {
    let settings = null;
    if (isObject(v.settings)) {
      settings = Object.fromEntries(SITE_KEYS.map((k) => [k, typeof v.settings[k] === 'string' ? v.settings[k].trim() : '']));
      // Japan's is the default, chosen as "" (as readSiteSettings).
      if (settings.timeZone === DEFAULT_ZONE) settings.timeZone = '';
    }
    return {
      name: v.name,
      at: v.at,
      hash: typeof v.hash === 'string' && /^[0-9a-f]{64}$/.test(v.hash) ? v.hash : null,
      settings,
      current: v.current === true,
      problem: typeof v.problem === 'string' && v.problem !== '' ? v.problem : null,
    };
  });
  return { versions, hash: typeof data.hash === 'string' ? data.hash : null, kept: Number.isInteger(data.kept) ? data.kept : null };
}

/**
 * What putting $version (its settings, readSettingsHistory) back would change of $loaded (readSiteSettings):
 * { changes: the fields' names whose values differ, in the page's order ("サイトの種類" first when the
 * kind would change), held: the fields the operator's settings.php gives that the version had another
 * value of (not used: they stay as they are), values: [name, now, then] of Search Console's token and
 * Google's IDs that would change (the review of #311, 低-1: a script taken away is not put back unseen) }.
 * A value is said only when it is of the form the server takes (letters, digits, "-" and "_"); one of
 * another form (put there by hand: the server refuses it) is said as such, never shown.
 */
export function settingsChanges(version, loaded) {
  const now = loaded.settings;
  const fixed = loaded.fixed ?? [];
  const differs = (k) => (version[k] ?? '').trim() !== (now[k] ?? '').trim();
  const changes = FIELDS.filter(([k]) => !fixed.includes(k) && differs(k)).map(([, label]) => label);
  const held = FIELDS.filter(([k]) => fixed.includes(k) && (version[k] ?? '') !== '' && differs(k)).map(([, label]) => label);
  // The operator's values are the version's too, as the server saves it (SiteAdmin::merged).
  const after = Object.fromEntries(SITE_KEYS.map((k) => [k, fixed.includes(k) ? now[k] ?? '' : version[k] ?? '']));
  if (kindOf(after) !== kindOf(now)) changes.unshift(words('settings.kind-label'));
  const shown = (k, v) => (v === '' ? words('settings.history.none') : searchFormOk(k, v) ? v : words('settings.history.invalid'));
  const values = FIELDS.filter(([k]) => SEARCH_KEYS.includes(k) && !fixed.includes(k) && differs(k))
    .map(([k, label]) => [label, shown(k, (now[k] ?? '').trim()), shown(k, (version[k] ?? '').trim())]);
  return { changes, held, values };
}

/** A version's names, to tell it apart in the list: its site's name and its blog's, as it has them ('' when none). */
export function settingsVersionNames(settings) {
  if (settings === null) return '';
  return [settings.name, settings.blogTitle]
    .filter((n) => (n ?? '') !== '')
    .map((n) => words('settings.version.name-wrap', { name: n }))
    .join(words('settings.version.name-separator'));
}

/** Asked before a version is put back ($label: when, historyLabel); $unsaved: the form holds changes not saved. */
export function settingsRestoreQuestion(label, { changes, held, values = [] }, published, unsaved) {
  const sep = words('common.list.separator');
  return [
    words('settings.restore.ask-title', { label }),
    words('settings.restore.ask-changes', { changes: changes.join(sep) }),
    // What runs on the published pages, or says who owns the site: its values, now → then.
    ...values.map(([name, from, to]) => `${name}: ${from} → ${to}`),
    held.length > 0 ? words('settings.restore.ask-held', { held: held.join(sep) }) : null,
    words(published ? 'settings.restore.ask-keep-published' : 'settings.restore.ask-keep'),
    unsaved ? words('settings.restore.ask-unsaved') : null,
  ].filter((line) => line !== null).join('\n');
}

/** Said once a version is put back, with the published pages written again. */
export function settingsRestoredWords(label, rewrote) {
  return Number.isInteger(rewrote) && rewrote > 0
    ? words('settings.restore.done-rewrote', { label, count: rewrote })
    : words('settings.restore.done', { label });
}

/**
 * The server's refusal of putting a version back, in the screen's words: the list is old, another
 * changed the settings first, or the version is refused as a save would be (the server's words, said as text).
 */
export function settingsRestoreRefusal(res) {
  if (res?.reason === 'version-unknown') return words('settings.restore.unknown');
  if (res?.reason === 'version-current') return words('settings.restore.current');
  if (res?.reason === 'settings-changed') return words('settings.restore.changed');
  if (res?.reason === 'site-settings') {
    return forPeople(res.message) ? words('settings.restore.refused-why', { why: endSentence(res.message) }) : words('settings.restore.refused');
  }
  return siteRefusal(res).text;
}
