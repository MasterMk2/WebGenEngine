// Which edition the editor is working on (docs/design/editions.md §6): the line under the toolbar,
// and the editor's own address kept to that edition. Without editions, ping says nothing of them
// and none of this shows.

export const STATE_WORDS = { live: '公開中', preparing: '準備中', past: '過去' };
const ID = /^[a-z0-9][a-z0-9-]{0,31}$/;

/** The edition ping names, or null (none, or not in the form the server writes). */
export function editionOf(ping) {
  const e = ping?.wge === 1 ? ping.edition : null;
  if (e === null || typeof e !== 'object' || Array.isArray(e)) return null;
  if (typeof e.id !== 'string' || !ID.test(e.id) || typeof e.label !== 'string' || !Object.hasOwn(STATE_WORDS, e.state)) return null;
  // How it is shown, said only when it is not its state's own (editions.md §8.6).
  const visibility = ['public', 'noindex', 'private'].includes(e.visibility) ? e.visibility : null;
  return visibility === null ? { id: e.id, label: e.label, state: e.state } : { id: e.id, label: e.label, state: e.state, visibility };
}

/** The line under the toolbar: which edition, and what publishing in it does. */
export function editionLine(edition) {
  const name = `${edition.label}（${STATE_WORDS[edition.state]}）`;
  // Shown other than its state's own (editions.md §8.6): where publishing puts a page then.
  const v = edition.visibility ?? null;
  if (edition.state !== 'past' && v === 'private') {
    return edition.state === 'live'
      ? `${edition.label}（公開中・停止中）を直しています。公開すると非公開の置き場に出ます。サイトには「公開を停止しています」のページが出たままです。`
      : `${name}を直しています。公開すると非公開の置き場に出て、委員に見せるリンクでだけ見られます。`;
  }
  if (edition.state === 'live' && v === 'noindex') return `${name}を直しています。公開するとサイトに出ます（検索エンジンには出しません）。`;
  if (edition.state === 'preparing' && v === 'public') return `${name}を直しています。公開すると、下見の場所に出ます（検索エンジンにも出ます）。`;
  if (edition.state === 'preparing') return `${name}を直しています。公開すると、検索には出ない試しの場所に出ます。`;
  if (edition.state === 'past') return `${name}です。読むだけで、直せません。`;
  return `${name}を直しています。`;
}

/**
 * The editor's page at /e/<id>/editor/… when it was opened without /e/<id> (editions.md §6): kept to
 * the edition it opened, it never saves into another one made live meanwhile. Null when it is
 * there already, or the address is not an editor's page.
 */
export function pinnedHref(href, edition) {
  if (edition === null) return null;
  const url = new URL(href);
  const m = /^(.*\/)editor\/([^/]*)$/.exec(url.pathname);
  if (m === null || /\/e\/[a-z0-9][a-z0-9-]{0,31}\/$/.test(m[1])) return null;
  url.pathname = `${m[1]}e/${edition.id}/editor/${m[2]}`;
  return url.href;
}
