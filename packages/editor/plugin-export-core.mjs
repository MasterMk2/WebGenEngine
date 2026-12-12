// Taking the site's parts and data types out as a plugin (docs/design/nocode-plugins.md §4.3), from
// the list of pages: the plugin's id made from its name, what to know before, and why one was not
// made. Kept apart from the window (plugin-export.mjs) so that it is tested.

import { nameFromWords } from './forms-core.mjs';

/** The ids of plugins that come with WebGenEngine (Plugins::BUNDLED): never one of a plugin taken out. */
export const BUNDLED_IDS = new Set(['collection-filter', 'nav-menu']);

/** The id a plugin taken out is given, from its name (its Latin letters), else "my-parts": never one of $taken nor WebGenEngine's own. */
export function pluginIdFor(name, taken = new Set()) {
  const base = nameFromWords(name) ?? 'my-parts';
  for (let n = 1; ; n++) {
    const id = n === 1 ? base : `${base.slice(0, 32 - String(n).length - 1).replace(/-+$/, '')}-${n}`;
    if (/^[a-z][a-z0-9-]{0,31}$/.test(id) && !taken.has(id) && !BUNDLED_IDS.has(id)) return id;
  }
}

/**
 * What a part's line says after its name (§4.3): one never published cannot go; one whose draft is
 * not as published goes as published (GET /api/plugin-files changed; the review of #233, information 3).
 */
export function partNote(p) {
  if (!p?.published) return '（まだ公開していません。公開するとエクスポートできます）';
  return p.changed === true ? '（公開していない変更があります）' : '';
}

/**
 * What to know before taking out the parts $parts and the types $types (§4.3), said as one line each:
 * a part chosen with changes not published (the published one goes: publish first to take them), and
 * a part with a list of a type of the site's that is not taken with it.
 */
export function exportWarnings(info, parts, types) {
  const out = [];
  const labelOf = new Map((info?.types ?? []).map((t) => [t.id, t.label]));
  for (const p of info?.parts ?? []) {
    if (!parts.includes(p.name)) continue;
    if (p.published && p.changed === true) {
      out.push(`共通パーツ「${p.label}」には、公開していない変更があります。エクスポートされるのは公開中の内容です。変更も含めるときは、先に共通パーツを公開してからエクスポートしてください。`);
    }
    for (const type of p.types ?? []) {
      if (labelOf.has(type) && !types.includes(type)) out.push(`共通パーツ「${p.label}」には、データの種類「${labelOf.get(type)}」の一覧があります。一緒にエクスポートしないと、インポートしたサイトに同じデータの種類が無い場合、一覧は空になります。`);
    }
  }
  return out;
}

/** Why an export was not made, in words. */
export function exportRefusalWords(res) {
  if (res?.reason === 'part' || res?.reason === 'storage') return res.message ?? null;
  if (res?.reason === 'invalid') {
    const key = res.problem?.key;
    const field = { id: 'ソースでの名前', name: 'プラグインの名前', description: '説明', pluginVersion: 'バージョン', parts: '共通パーツ', types: 'データの種類' }[key];
    return field ? `${field}: ${res.problem.message}。` : `エクスポートできません（${key}）: ${res.problem?.message ?? ''}。`;
  }
  if (res?.reason === 'too-large') return 'zip ファイルが大きすぎるため、エクスポートできませんでした。共通パーツが使う画像を減らしてください。';
  return null;
}
