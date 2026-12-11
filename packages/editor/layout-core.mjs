// The layouts' screens (classic-theme-import.md §3.7.5, T3): what the list of pages, the editor of a
// layout and the editor of a page in its layout decide, apart from the DOM so that node can test it.
// A layout is the frame of a kind of page written with the source's parts, kept as the page
// part-post (posts), part-posts (the blog's lists), part-page (pages) or part-front (the top page),
// and with languages part-page-en, part-front-en (§3.7.11).

export const LAYOUT_KINDS = ['post', 'posts', 'page', 'front'];
/** What the screens call each kind (wording.md §3.7: 「レイアウト（記事）」). */
export const KIND_WORDS = { post: '記事', posts: '記事一覧', page: 'ページ', front: 'トップ' };
const LAYOUT_ID = /^part-(post|posts|page|front)(?:-([a-z]{2}))?$/;

/** The id of the layout of `kind` (in `lang` for another language's pages and top). */
export const layoutId = (kind, lang = null) => `part-${kind}${lang ? `-${lang}` : ''}`;

/** {kind, lang} of a layout's id (lang null for the main language's), or null for any other id. */
export function layoutOf(id) {
  const m = typeof id === 'string' ? LAYOUT_ID.exec(id) : null;
  if (!m) return null;
  // The blog is in the main language only: its layouts have no other language's.
  if (m[2] && (m[1] === 'post' || m[1] === 'posts')) return null;
  return { kind: m[1], lang: m[2] ?? null };
}

/** A layout's name: レイアウト（記事）, レイアウト（ページ・英語）. */
export function layoutTitle(kind, langWords = null) {
  return `レイアウト（${KIND_WORDS[kind]}${langWords ? `・${langWords}` : ''}）`;
}

/**
 * Whether this site has layouts (§3.7.11): a site served on its own (it makes parts, as ping's site
 * and account say; not behind a front, nor a blog alone).
 */
export const layoutsOffered = (ping) => ping?.wge === 1 && ping.ok === true && ping.site === true && ping.account != null;

/**
 * The rows of the list's group 「レイアウト」, in its order: the blog's post and list (with a blog),
 * the pages and the top, then each other language's pages and top. Each says whether it is made and
 * published (GET …/api/pages "layouts"), and its published source.
 */
export function layoutRows(ping, listed, langWords = {}) {
  if (!layoutsOffered(ping)) return [];
  const made = new Map((Array.isArray(listed?.layouts) ? listed.layouts : []).filter((l) => l && typeof l.id === 'string').map((l) => [l.id, l]));
  const langs = Array.isArray(ping.langs) ? ping.langs.slice(1).filter((l) => typeof l === 'string' && /^[a-z]{2}$/.test(l)) : [];
  const ids = [...(ping.blog === true ? ['post', 'posts'] : []), 'page', 'front'].map((k) => [k, null]);
  for (const lang of langs) ids.push(['page', lang], ['front', lang]);
  return ids.map(([kind, lang]) => {
    const id = layoutId(kind, lang);
    const row = made.get(id);
    return {
      id, kind, lang,
      title: layoutTitle(kind, lang ? langWords[lang] ?? lang : null),
      made: row !== undefined,
      published: row?.published === true,
      source: typeof row?.source === 'string' ? row.source : null,
    };
  });
}

/** What each row says of its state, and what its button does. */
export function layoutStateWords(row) {
  if (!row.made) {
    return row.kind === 'front' ? 'まだありません（無いときは、トップにもページのレイアウトを使います）' : 'まだありません（今の決まった見た目で表示しています）';
  }
  return row.published ? '公開中' : '下書き（まだ使われていません）';
}

/**
 * The published layout a page is drawn in (§3.7.4), or null: a blog's post in part-post; a site's page
 * in part-page, its top in part-front else part-page; another language's in that language's only.
 * Never the page for addresses not found, a part, a layout, a thing of a data type, nor a page set to
 * use none. `published` is the set of ids of the published layouts.
 */
export function layoutFor({ id, post = false, lang = null, top = false, none = false }, published) {
  if (none || typeof id !== 'string' || id.startsWith('part-') || id.startsWith('data-')) return null;
  const has = (x) => (published.has(x) ? x : null);
  if (post) return lang ? null : has('part-post');
  if (top) return has(layoutId('front', lang)) ?? has(layoutId('page', lang));
  return has(layoutId('page', lang));
}

// ------------------------------------------------------------ a post's title

const wordsIn = (node) => (node.type === 'text' ? node.value : (node.children ?? []).map(wordsIn).join(''));
/** Words as the server compares them (Api::wordsIn): runs of spaces as one, none at the ends. */
export const sameWords = (a, b) => a.replace(/\s+/g, ' ').trim() === b.replace(/\s+/g, ' ').trim();

/**
 * The path of a post's title in its words (Api::titleAt): its first heading 1, first in the page or
 * first in its first section or group (three levels at most), comments passed over; null when there is
 * none. With `title`, only when its words are the title's.
 */
export function titleAt(doc, title = null) {
  const path = [];
  let node = doc;
  for (let level = 0; level < 3; level++) {
    const i = (node.children ?? []).findIndex((c) => c.type !== 'comment');
    if (i < 0) return null;
    const child = node.children[i];
    path.push(i);
    if (child.type === 'Heading' && child.props?.level === '1') return title === null || sameWords(wordsIn(child), title) ? path : null;
    if (child.type !== 'Section' && child.type !== 'Stack') return null;
    node = child;
  }
  return null;
}

/**
 * What a post's layout shows for its title (PostTitle), as the server writes it: the post's title, and
 * its first heading 1 left out of the words, when that heading says the title; nothing when the post
 * starts with another heading 1 (it stays in the words); the title when it has none.
 */
export function postTitleShown(doc, title) {
  const at = titleAt(doc);
  if (at === null) return { words: title, hidden: null };
  return titleAt(doc, title) ? { words: title, hidden: at } : { words: '', hidden: null };
}

// ------------------------------------------------------------ the editor's words

/**
 * The parts of a layout of `kind` offered in its insert menu, in their order (schema.json's "layout").
 * One the layout holds once (its Content, a post's title, a list's posts) is offered only while `doc`
 * (the layout's tree) has none: taken out, it can be put back; a second is never offered.
 */
export function layoutMenu(schema, kind, doc = null) {
  const anywhere = ['RecentPosts', 'TermList', 'Aside'];
  const has = (type, node = doc) => Boolean(node) && (node.children ?? []).some((c) => c.type === type || has(type, c));
  return schema.components
    .filter((c) => (c.layout?.kinds ?? []).includes(kind) || (anywhere.includes(c.name) && kind !== null))
    .filter((c) => !(c.layout?.once && has(c.name)))
    .flatMap((c) => (c.name === 'PostTerms' || c.name === 'TermList'
      ? [['categories', 'カテゴリー'], ['tags', 'タグ']].map(([k, w]) => ({ name: c.name, props: { kind: k }, label: `${PART_NAMES[c.name]}（${w}）` }))
      : [{ name: c.name, props: c.name === 'Aside' ? { 'aria-label': 'サイドバー' } : {}, label: PART_NAMES[c.name] ?? c.name }]));
}

/** The layouts' parts as the screens name them (wording.md §3.7). */
export const PART_NAMES = {
  Content: '本文', PostTitle: '記事のタイトル', PostDate: '日付', PostTerms: '記事のカテゴリー・タグ', PostPager: '前後の記事',
  ListTitle: '一覧の見出し', PostList: '記事の一覧', RecentPosts: '最近の記事', TermList: 'カテゴリー・タグの一覧', Aside: 'サイドバー', BlogLink: 'ブログへのリンク',
};

/**
 * The words in a layout's frames in the preview (rendering.md §7.21 layoutLabel): what goes in each,
 * with sample values where the page's own are not known. `ctx`: { kind, title, date, blogTitle }.
 */
export function frameWords(type, props, { kind = 'post', title = null, date = null, blogTitle = '' } = {}) {
  switch (type) {
    case 'Content': return kind === 'post' ? '（ここに記事の本文が入ります）' : '（ここにページの内容が入ります）';
    case 'PostTitle': return title ?? '記事のタイトル（見本）';
    case 'PostDate': return date ?? '2026年12月11日（見本の日付）';
    case 'PostTerms': return props?.kind === 'tags' ? 'タグ：見本のタグ' : 'カテゴリー：見本のカテゴリー';
    case 'PostPager': return '‹ 前の記事（見本）　次の記事 ›（見本）';
    case 'ListTitle': return `${blogTitle || 'ブログの名前'}（一覧の見出し。カテゴリーのページでは、その名前と説明）`;
    case 'PostList': return '（ここに記事の一覧が入ります。公開中の記事が新しい順に並びます）';
    case 'RecentPosts': return `最近の記事（新しい ${props?.count ?? 5} 件）`;
    case 'TermList': return props?.kind === 'tags' ? 'タグの一覧' : 'カテゴリーの一覧';
    default: return PART_NAMES[type] ?? type;
  }
}

/**
 * The first source of a layout (§8.3 の 7): as the fixed frame the server writes without one looks
 * (Blog::framePost, Blog::contentsList), so that publishing it at once changes little. A page and the
 * top have no frame: their layout is their words alone, to put a sidebar or the like around.
 */
export function layoutSource(kind, { blogTitle = 'ブログ' } = {}) {
  const name = String(blogTitle).replace(/[<>&]/g, '');
  if (kind === 'post') {
    return [
      '<Section padding="sm" width="narrow">',
      '  <Stack gap="sm">',
      `    <Text size="sm"><BlogLink>‹ ${name}</BlogLink></Text>`,
      '    <PostDate />',
      '    <PostTerms kind="categories" />',
      // The title where a post shows it now: its heading 1, first in its words, under the date.
      '    <PostTitle />',
      '  </Stack>',
      '</Section>',
      '<Content />',
      '<Section padding="sm" width="narrow">',
      '  <Stack gap="sm">',
      '    <PostTerms kind="tags" />',
      '    <PostPager />',
      '    <Text size="sm"><BlogLink>‹ 記事の一覧へ</BlogLink></Text>',
      '  </Stack>',
      '</Section>',
      '',
    ].join('\n');
  }
  if (kind === 'posts') {
    return [
      '<Section padding="lg" width="narrow">',
      '  <Stack gap="md">',
      '    <ListTitle />',
      '    <PostList />',
      '    <TermList kind="categories" />',
      '  </Stack>',
      '</Section>',
      '',
    ].join('\n');
  }
  return '<Content />\n';
}

/**
 * The question before a layout is published (§3.7.4): which pages on the site change, with their number
 * where it is known; null when none does. `listed` is GET …/api/pages; pages set to use no layout are
 * among those counted (the list does not say which).
 */
export function layoutImpactWords(layout, listed, mainLang = null) {
  const rows = [...(Array.isArray(listed?.pages) ? listed.pages : []), ...(Array.isArray(listed?.sitePages) ? listed.sitePages : [])].filter((p) => p?.published === true);
  if (layout.kind === 'posts') return '公開すると、ブログの記事一覧と、カテゴリー・タグのページの見た目がすぐに変わります。公開しますか？';
  if (layout.kind === 'post') {
    const n = rows.filter((p) => p.kind === 'post').length;
    return n === 0 ? null : `公開すると、公開中の記事 ${n} 件の見た目がすぐに変わります（「レイアウトを使わない」にしたものを除く）。公開しますか？`;
  }
  // A site's pages of the layout's language (the main one's: those with no language or the main one).
  const own = (p) => (layout.lang === null ? (p.lang ?? mainLang) === mainLang : p.lang === layout.lang);
  const pages = rows.filter((p) => p.kind !== 'post' && typeof p.path === 'string' && p.path !== '404.html' && own(p));
  const isTop = (p) => p.id === 'top' || p.path === 'index.html' || p.path === `${layout.lang}/index.html`;
  if (layout.kind === 'front') return pages.some(isTop) ? '公開すると、トップの見た目がすぐに変わります。公開しますか？' : null;
  const frontLive = (listed?.layouts ?? []).some((l) => l?.id === layoutId('front', layout.lang) && l.published === true);
  const n = pages.filter((p) => !(frontLive && isTop(p))).length;
  return n === 0 ? null : `公開すると、公開中のページ ${n} 件の見た目がすぐに変わります（「レイアウトを使わない」にしたものを除く）。公開しますか？`;
}
