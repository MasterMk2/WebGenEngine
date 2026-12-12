// A blog post's featured picture in the editor (docs/design/blog.md §15; editor-ux.md §5, "記事の設定"):
// what is decided without the DOM. The server keeps the picture's name only (an upload's, in media/);
// the editor shows and chooses it by its address as an Image block has one (../media/<name>).

/** The name the server keeps, of an address chosen or uploaded (../media/<name>), or null when it is no upload's picture. */
export function featuredName(src) {
  const m = /^\.\.\/media\/([0-9a-f]{16}\.(?:jpg|png|gif|webp))$/.exec(String(src ?? ''));
  return m === null ? null : m[1];
}

/** The address the editor shows a kept name at (its page is one folder down, as a post's). */
export const featuredSrc = (name) => (typeof name === 'string' && featuredName(`../media/${name}`) !== null ? `../media/${name}` : '');

/** The line under the field: what the picture is used for, and what is used without one. */
export function featuredHint(name) {
  return name
    ? '記事の一覧・ブログの目次・SNS などで共有するときの画像に使います。'
    : '選択していないときは、本文の最初の画像を使います（記事の一覧・ブログの目次・SNS などで共有するときの画像）。共有するときは、WebP でない画像を先に使い、無ければサイト設定の共有の画像を使います。';
}

/** The words after a save: the site changes at once where the post is published, as its title does. */
export function featuredSaved(name, published) {
  const what = name ? 'アイキャッチ画像を保存しました' : 'アイキャッチ画像を削除しました';
  return published ? `${what}。公開中のページにも反映されています` : what;
}

/** Why a save was refused, in the screen's words (the server's own words first, as the editor says them). */
export function featuredRefusal(res) {
  if (res?.reason === 'invalid-featured') return 'この画像は使えません。アップロードした画像（JPEG・PNG・WebP・GIF）を選択してください';
  if (res?.reason === 'forbidden') return '公開中の記事のアイキャッチ画像は、公開できる人（編集者・管理者）だけが変更できます';
  if (res?.reason === 'invalid-title' || res?.reason === 'invalid-date') return 'タイトルは 1 行・120 文字以内で、日付は必ず入力してください';
  if (res?.reason === 'network') return 'サーバーに接続できませんでした。接続を確認して、もう一度選択してください';
  if (typeof res?.message === 'string' && res.message !== '') return res.message;
  return 'アイキャッチ画像を保存できませんでした。もう一度選択してください';
}
