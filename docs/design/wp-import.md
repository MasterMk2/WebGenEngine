# WordPress の書き出しファイル（WXR）からの取り込み v0

- 状態: 試作。2026-12-09。ブランチ `feat/wp-import-20261209`
- 元にした要件: §1 の 3（WordPress から記事・固定ページ・画像・カテゴリ・タグ・ユーザー・URL を取り込める。D3）、§3.5（入力の 3 経路のうち WXR。本文の変換、変換できなかった箇所は必ず一覧で報告し、どこを手で直せばよいかが分かる）、§4（WXR 形式の取り込み、URL の維持とリダイレクト）
- 主担当の決定（変えない）
  - 旧サイトへ画像を取りに行かない。画像は「仮の写真」（patterns.md §4）にして、元のアドレスを報告に残す
  - WordPress のユーザーは WGE の利用者として作らない。書いた人の名前は報告に残すだけ
  - 取り込んだものは下書き（公開しない）
  - カテゴリとタグは中間の形に持つだけ。付ける処理は、ブログのカテゴリとタグが main に入ったあとで足す（§8）
- 実装
  - `packages/server/Wxr.php`: WXR を XMLReader で頭から 1 回読み、中間の形にする（§3）
  - `packages/server/WpContent.php`: 本文（ブロックエディタのマークアップ・旧エディタの本文）を WGE の部品に変える（§4）
  - `packages/server/WpImport.php`: 事前チェックと取り込み、記録の表、画面の道とコマンドライン（§2・§5・§6）
  - `packages/editor/import.html`・`import.mjs`・`import-core.mjs`: 管理者の画面（§7）
  - 試験: `packages/server/test-wp-import.php`、手書きの合成の WXR `packages/server/fixtures/wxr/`、`packages/editor/import-core.test.mjs`

## 1. 何をするか

WordPress の「ツール → エクスポート」で書き出したファイル（WXR。拡張子 `.xml`）を、管理者が画面で送る。WGE は中を読んで、記事をブログの記事の下書きに、固定ページをサイトのページの下書きにする。

```
WXR（.xml）──▶ 事前チェック（何件・変換できない所・画像の数。何も書かない）
            └─▶ 取り込む（1 つのトランザクションで下書きを作る）──▶ 結果の報告（手で直す所・画像・アドレスの対応表）
```

- 入口は単独の形（standalone.md）の管理者の画面と、コマンドライン（`standalone-entry.php --import-wxr <ファイル> [--dry-run]`）。前段の形（server.md §6）では作らない（§9）
- 取り込むのは記事（`post`）と固定ページ（`page`）だけ。画像の情報（添付ファイル `attachment`）と再利用ブロック（`wp_block`）は変換に使う。ほかは数と名前を報告する（§5.4）
- 公開はしない。サイトのファイルは 1 つも書かない（下書きだけなので、公開フォルダ・台帳・サイトマップ・フィードは変わらない）

## 2. 決めたこと

### 2.1 どこへ入れるか

| WordPress | WGE のサイトの形 | 入れ先 |
|---|---|---|
| 記事（`post`） | ブログだけ・サイトとブログ | ブログの記事の下書き。id は日付と 4 桁の 16 進（blog.md §2）。アドレスは `blog/<id>/`（同居）か `<id>/`（ブログだけ） |
| 固定ページ（`page`） | サイトだけ・サイトとブログ | サイトのページの下書き。書き出し先は WordPress のアドレスから作る（§2.2） |
| 記事 | サイトだけ | 取り込まない。報告に「このサイトにはブログが無いため」 |
| 固定ページ | ブログだけ | 取り込まない。報告に「このサイトにはページが無いため」 |
| どちらも | サイトでもブログでもない・エディションの形 | 何もしない（事前チェックで断る） |

- 状態は公開・下書き・承認待ち・非公開・予約のどれでも、下書きで作る。非公開・パスワードの保護・予約だったものは、報告に書く（公開すると誰でも読めるため）
- ゴミ箱（`trash`）・自動の下書き（`auto-draft`）・版（`revision`）は取り込まない（数だけ報告）
- 日本語のサイトで言語が 2 つのとき（i18n.md）は、主な言語のページとして作る。訳は作らない

### 2.2 固定ページの書き出し先（アドレス）

同じドメインに WGE を置いたときにアドレスが変わらないよう、WordPress のアドレスのパスを書き出し先にする。

- `https://example.com/company/history/` → `company/history/index.html`（公開すると `/company/history/`）。パスは `wp:base_blog_url` のパスを除いて読む（WordPress がフォルダに置かれていても）
- アドレスにパスが無い（`?page_id=12` の形の設定）ときは、スラッグ（`wp:post_name`）と親（`wp:post_parent`）のスラッグをつないで作る
- 各段は WGE の名前の形（英小文字・数字・ハイフン、64 文字まで。site.md §3）であること。WordPress の名前の `_` は `-` に、大文字は小文字にして読み、変わったことを報告する
- 次のときは `page-<WordPress の id>/index.html` にして、アドレスが変わることを報告する
  - 日本語などのスラッグ（WXR では `%e4%bc%9a…` の形）
  - 4 段以上（WGE はフォルダ 3 段まで）
  - 最初の段が `media`・`blog`（WGE が使う名前）
- 同じアドレスのページが WGE にもうあるとき（ゴミ箱のものを含む。`Api::checkPathFree` と同じ数え方）は、上書きしない。名前の後ろに `-2`・`-3`… を付けたアドレスにして報告する
- WordPress のトップページ（アドレスがサイトのアドレスそのもの）は、WGE のトップ（`top`・`/`）がまだ無いときだけトップにする。あれば ふつうのページ（スラッグのアドレス）にして「WordPress ではトップページでした」と報告する。`top` は上書きしない
- ページの id は、エディタの `pageIdFor`（posts-core.mjs）と同じ決まりで書き出し先から作る（`company/history/index.html` → `company-history-index`、`index.html` → `top`、`part-`・`data-` で始まれば `page-` を前に付ける、使われていれば `-2`…）

### 2.3 記事の id とアドレス

- id は `<WordPress の日付の年月日>-<4 桁>`。4 桁は WordPress の識別（§2.5）から決め、使われていれば 1 ずつ進める
- 日付は `wp:post_date`（サイトの時刻）の日付。`0000-00-00` のとき（日付の無い下書き）は取り込んだ日（サイトの時間帯）にして報告する
- 記事のアドレスは必ず変わる。旧アドレス（`<link>`）と新しいアドレスの対応表を報告に出す（§5.3）

### 2.4 題名・説明文・本文の形

- 題名: `title` の文字参照を解き、タグを外し、空白を 1 つにまとめる。空なら「（タイトルなし）」、121 文字以上は 120 文字に切る。どちらも報告する（`Api` の題名の検査：1〜120 文字・制御文字なし）
- 説明文（`page_meta.description`）: Yoast SEO の説明（`_yoast_wpseo_metadesc`）、無ければ抜粋（`excerpt:encoded`）。1 行にして 300 文字まで（切ったら報告）。Yoast の変数（`%%title%%` など）があれば報告する（そのままでは文字として出るため）
- 本文の形は、エディタが作る新しい記事（`postTemplate`。blog.md §7）に合わせる。先頭に題名の見出し 1 を置く（WGE の記事は本文の見出し 1 が題名。置かないと公開した記事に題名が出ない）

```html
<Section padding="lg" width="narrow">
  <Stack gap="md">
    <Heading level="1">題名</Heading>
    <!-- WordPress の画像（アイキャッチ）: https://old.example.com/wp-content/uploads/2024/05/a.jpg -->
    <Image src="sample/photo.svg" alt="代替テキスト" />
    …本文の部品…
  </Stack>
</Section>
```

- 固定ページは区画の幅を `normal` にする（列や表が多いため）。記事は `narrow`（エディタと同じ）
- アイキャッチ画像（`_thumbnail_id`）は、題名の次に仮の写真で置く（WGE は記事の最初の画像を一覧の小さい画像と共有の画像に使うため）
- 本文の見出し 1 は見出し 2 にする（題名の見出し 1 と重ならないように。報告する）

### 2.5 同じファイルを 2 回取り込んでも重複しない

- WordPress の 1 件を `guid`（無ければ `wp:base_blog_url` と `wp:post_id`）で見分け、作ったページの id と一緒に表 `wp_import_items` に覚える
- 次に取り込むとき、覚えている件のページが WGE にあれば（ゴミ箱を含む）作らない（「取り込み済み」と報告する）。ページが無ければ（バックアップから取り込みの前に戻したとき）もう一度作る
- 同じファイルの中に同じ件が 2 度あれば、2 度目は作らない

### 2.6 安全性（この入口は信頼できない XML と HTML を読む）

| 心配 | 対策 |
|---|---|
| 外部実体（XXE）・ネットワーク | XMLReader に `LIBXML_NONET` だけを渡す（`LIBXML_NOENT`・`LIBXML_DTDLOAD`・`LIBXML_DTDATTR`・`LIBXML_PARSEHUGE` は付けない）。読む間は `libxml_set_external_entity_loader` で外の資源を何も返さない |
| 実体の展開（billion laughs） | `<!DOCTYPE` があるファイルは読まない。XMLReader を通す前に、先頭（XML 宣言・コメント・処理命令のあと）を見て断り、読んでいる間も `DOC_TYPE` の節が出たら断る。WXR は DOCTYPE を持たない |
| 大きさ | ファイルは画面から 8 MiB、コマンドラインから 64 MiB まで。どちらも `memory_limit` の 1/20 を超えない（測ったら約 15 倍のメモリを使った。§10）。`<item>` は 5,000 件まで。1 件の本文は 1,000,000 バイトまで。作ったソースは `Api` と同じ 2,000,000 バイトまで（超えた件は作らず報告） |
| 入れ子の深さ | XML は 16 段まで（WXR は 6 段ほど）。本文の HTML は 40 段まで（深い所は文字だけにして報告）。libxml の HTML の読み手は 256 段で読むのをやめ、そのあとを黙って捨てる（致命的なエラー）ので、それが起きたら本文全体を文字だけの段落にして報告する。再利用ブロックの展開は 3 段まで（自分を指すものは展開しない） |
| 壊れた XML | 読めたところまでも使わず、全体を断る（どこが壊れているかの行を出す） |
| 本文の HTML | `DOMDocument::loadHTML` に `LIBXML_NONET`（HTML の構文解析は外を読まない）。Html の箱にする所は、取り込むときに `HtmlSanitizer`（rendering.md §7）を通した結果を入れる。公開のときにもう一度無害化される |
| 途中の失敗 | 作るものを全部決めてから、1 つの `BEGIN IMMEDIATE` の中で書く。どこかで失敗すれば ROLLBACK し、ページも記録も 1 行も残らない。サイトのファイルは書かない。答えは 500 `import-failed`（「何も作成していません」）で、何が起きたかはサーバーのログにだけ書く |
| UTF-8 でない文字 | `%xx` を解いた名前（旧サイトの EUC-JP・Shift_JIS のスラッグやファイル名）が UTF-8 でなければ、解く前の形で出す。報告のすべての文字列とソースは UTF-8 であることを確かめる（違えばその件を作らない） |
| 旧サイトへの通信 | サーバーからは何も取りに行かない（画像も oEmbed も）。仮の写真の `src` には元のアドレスを入れない（エディタのプレビューが管理者のブラウザから取りに行くため）。元のアドレスはコメントと報告にだけ書く |
| 事前チェックと取り込みの間の変化 | 取り込むときは、トランザクションの中でアドレス・id の空きを数え直す。事前チェックの答えは信じない |

- XMLReader・DOM の拡張が無いサーバーでは、入口ごと止めず、取り込みの道だけ「このサーバーでは使えません」と答える（GET の `available: false`）

## 3. WXR の読み方（`Wxr.php`）

WXR は RSS 2.0 に WordPress の名前空間を足したもの。公式の仕様の文書は無いので、次の資料と、WordPress の書き出しの処理（`export_wp()`、`wp-admin/includes/export.php`）の説明から読んだ要素だけを使う。**実物の WordPress の書き出しでは確かめていない**（試験の見本は手書きの合成）。

- 資料: [export_wp()](https://developer.wordpress.org/reference/functions/export_wp/)、[WXR の要素の解説（devtidbits、2013 年の改訂）](https://devtidbits.com/2011/03/16/the-wordpress-extended-rss-wxr-exportimport-xml-document-format-decoded-and-explained/)、ブロックの区切りは [Markup representation of a block](https://developer.wordpress.org/block-editor/getting-started/fundamentals/markup-representation-block/) と [block-serialization-default-parser](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-block-serialization-default-parser/)
- 名前空間は版で URI が違う（`http://wordpress.org/export/1.0/`〜`1.2/`）。`wp:` は `http://wordpress.org/export/1.` で始まるもの、`excerpt:` は `…/excerpt/` で終わるもの、`content:` は `http://purl.org/rss/1.0/modules/content/`、`dc:` は `http://purl.org/dc/elements/1.1/` とみなす
- `channel` から読むもの: `title`・`link`・`language`・`wp:wxr_version`・`wp:base_site_url`・`wp:base_blog_url`・`wp:author`（`author_login`・`author_display_name`。メールアドレスは読まない）・`wp:category`（`category_nicename`・`category_parent`・`cat_name`・`category_description`）・`wp:tag`（`tag_slug`・`tag_name`・`tag_description`）・`wp:term`（`term_taxonomy`・`term_slug`・`term_parent`・`term_name`・`term_description`）
- `item` から読むもの: `title`・`link`・`guid`・`dc:creator`・`content:encoded`・`excerpt:encoded`・`wp:post_id`・`wp:post_date`・`wp:post_name`・`wp:status`・`wp:post_parent`・`wp:post_type`・`wp:post_password`・`wp:attachment_url`・`category`（属性 `domain`・`nicename`）・`wp:postmeta`（`meta_key`・`meta_value`）・`wp:comment` の数
- `wp:postmeta` で使うのは `_yoast_wpseo_metadesc`・`_thumbnail_id`・`_wp_attachment_image_alt`。`_` で始まらない鍵（カスタムフィールド）は名前と数だけ数えて報告する
- 中間の形（PHP の配列）

```
site:     title, link, language, version, baseSiteUrl, baseBlogUrl
authors:  login → 表示名
terms:    category・post_tag・ほかの分類 → slug → {name, slug, parent, description}
items:    id, type, status, title, link, guid, creator, date, name, parent, password,
          content, excerpt, terms [{taxonomy, slug, name}], meta {鍵 → 値（使うものだけ）},
          customFields [鍵], comments（数）, attachmentUrl
```

## 4. 本文の変換（`WpContent.php`）

### 4.1 流れ

1. 改行をそろえる（`\r\n`・`\r` → `\n`。XML の `&#13;` で届く単独の `\r` も）
2. ブロックの区切り（`<!-- wp:名前 {属性} -->`・`<!-- /wp:名前 -->`・`<!-- wp:名前 /-->`）を WordPress の既定の構文解析と同じ正規表現で読み、ブロックの木にする
   - 区切りが 1 つも無ければ旧エディタの本文とみなし、WordPress の `wpautop` の要点（空行で段落、段落の中の単独の改行は改行 `<Br />`、ブロックの要素の前後は段落にしない、`<pre>` の中は触らない）で HTML にする。ブロックエディタの HTML の中の改行は空白として読む
   - 区切りのある本文の、区切りの外の HTML（旧エディタのブロック）はそのまま HTML として読む
3. ブロックの木を 1 つの HTML にする。そのまま HTML として読めないブロックは、取り込みのたびに作る印（`data-wge-<乱数>`）の付いた `<div>` に置き換える：カスタム HTML（`core/html`）、ショートコード（`core/shortcode`）、保存された HTML の無いブロック（最新の投稿など）、プラグインのブロック（中身は HTML として読み、ブロックの名前を報告に使う）
4. 旧エディタの `[caption]` を `<figure>` と `<figcaption>` に、`[embed]URL[/embed]` を URL の行にしてから、HTML を `DOMDocument::loadHTML` で読む（`<meta charset="utf-8">` を付けて日本語を UTF-8 のまま読む）
5. HTML の木をたどり、部品の JSON の木（source-format.md §10）を作る。文字やインラインの要素は段落にため、ブロックの要素で区切る
6. 本文の形（§2.4）を `SourceFormat::parse` で作り、部品を 1 つずつ `insert` で入れる。`insert` はスキーマのすべての決まり（置ける場所・属性の型・`excludes`・空白）を確かめる。断られた部品（`EditError`）は、箱なら中の部品を 1 つずつ入れ直し、それ以外は文字だけの文章にして報告する（種類 `invalid`。変換の側で決まりに合わせているので、見本では起きていない）
7. `serializeCanonical` で書き、読み直して同じ文字列になることを確かめる（正規形。ならなければその件を作らず報告）

### 4.2 対応したブロックと HTML

| WordPress | WGE |
|---|---|
| 段落 `core/paragraph`・`<p>`・旧エディタの段落 | 文章 `Text`（太字・斜体・リンク・改行・小さい文字・マーカー・下線を残す） |
| 見出し `core/heading`・`<h2>`〜`<h6>` | 見出し `Heading`（`<h1>` は見出し 2 にして報告） |
| リスト `core/list`・`core/list-item`・`<ul>`・`<ol>` | リスト `List`（`<ol>` は `ordered="true"`）と項目 `ListItem` |
| 引用 `core/quote`・`core/pullquote`・`<blockquote>` | 引用 `Quote`（`<cite>` は出典 `source`）。中の見出しは太字の文章に |
| 区切り `core/separator`・`<hr>` | 区切り線 `Divider` |
| 改ページ `core/nextpage` | 区切り線 `Divider`（報告する） |
| 表 `core/table`・`<table>` | 表 `Table`・`Row`・`HeaderCell`（`<thead>` の中は `scope="col"`、行の先頭の見出しは `scope="row"`）・`Cell`。セルの中の段落は改行でつなぐ。表の題（`<figcaption>`・`<caption>`）は表のあとの小さい控えめな文章 |
| 画像 `core/image`・`<img>`・`[caption]` | 仮の写真 `Image src="sample/photo.svg"`（代替テキストは `alt`、無ければ添付ファイルの代替テキスト）。直前に元のアドレスのコメント。キャプションは画像のあとの小さい控えめな文章。画像のリンクがほかのページへのものなら `href` に残す（画像のファイルへのリンクは捨てる） |
| ギャラリー `core/gallery`・`[gallery ids="…"]` | グリッド `Grid`（列はギャラリーの列の数、無ければ 3。6 まで）に仮の写真 |
| ボタン `core/buttons`・`core/button` | 横並びの `Stack` にボタン `Button`（輪郭のスタイルは `variant="secondary"`。リンク先の無いものは文章） |
| カラム `core/columns`・`core/column` | グリッド `Grid`（列の数。6 まで）の各列に縦並びの `Stack` |
| メディアと文章 `core/media-text` | 2 列のグリッドに仮の写真と文章（右に画像の形なら順を入れ替える） |
| 詳細 `core/details`・`<details>` | 折りたたみ `Details`（見出しは `<summary>` の文字）。中に置けない部品（見出しは太字の文章、並びは中身） |
| グループ `core/group`・`<div>` など | 中身だけを取り込む（背景の色などは取り込まない） |
| カバー `core/cover` | 背景の画像を仮の写真で前に置き、中身を続ける（報告する） |
| 埋め込み `core/embed`（YouTube）・YouTube の `<iframe>`・旧エディタの URL だけの行 | 埋め込み `Embed`（`https://www.youtube-nocookie.com/embed/<ID>`。開始の時刻は `?start=秒`） |
| Google マップの `<iframe>` | 埋め込み `Embed`（スキーマの `embedSources` に合うものだけ） |
| ほかの埋め込み（X・Instagram・Vimeo など） | URL へのリンクの文章（報告する） |
| ファイル `core/file` | ボタン（旧サイトのアドレスのまま。報告する） |
| 音声・動画 `core/audio`・`core/video`・`<audio>`・`<video>` | ファイルへのリンクの文章（報告する） |
| 詩 `core/verse` | 文章（行ごとに改行） |
| コード `core/code`・整形済み `core/preformatted`・`<pre>` | Html の箱の `<pre>`（報告する） |
| カスタム HTML `core/html` | Html の箱（無害化した中身。報告する） |
| 再利用ブロック `core/block` | 同じファイルの `wp_block` の中身を展開する（報告する）。無ければ報告だけ |
| 続きを読む `core/more`・空白 `core/spacer` | 何も置かない |
| 保存された HTML の無いブロック（最新の投稿・アーカイブ・カテゴリ・検索・ナビゲーション・クエリ・テーマのブロックなど） | 何も置かず、ブロックの名前を報告する |
| プラグインのブロック（`vk-blocks/…`・`loos/…` など） | 中の HTML を上の表で取り込み、ブロックの名前を報告する（見た目は変わる） |

インラインの要素: `<strong>`・`<b>` → `Strong`、`<em>`・`<i>` → `Em`、`<a href>` → `Link`（`target="_blank"` は残す）、`<br>` → `Br`、`<small>` → `Small`、`<mark>` → `Mark`、`<u>`・`<ins>` → `Underline`（中にリンクがあれば下線を外す）。`<span>`・`<code>`・`<s>`・`<sub>` などは文字だけ残す。スキーマの `excludes` で置けない所（リンクの中のリンクなど）は、内側の要素を外して文字を残す。

### 4.3 変換できないものの扱い（どれも報告に載る）

| もの | 扱い |
|---|---|
| ショートコード（`[contact-form-7 id="1"]` など） | 文字のまま残す。名前と位置を報告する。名前が英小文字で始まるものだけを数える（`[PR]` などの普通の文字を数えないため）。`[[…]]` は WordPress と同じく文字の `[…]` にする |
| 入れ子のリスト・結合したセル（`colspan`・`rowspan`）・セルの中のリストや画像・定義リスト（`<dl>`） | Html の箱（無害化した HTML。公開ページでは見た目が近い形で出るが、エディタでは中を直せない） |
| `<script>`・`<style>`・フォーム・その他の `<iframe>`・`<object>` | 取り込まない（Html の箱の無害化でも消える）。報告する |
| Html の箱の中の `<img>` | 箱から外し、箱のすぐ後ろに仮の写真で置く（箱の中に旧サイトの画像を残すと、公開ページが旧サイトから画像を読むため） |
| 旧サイトの中へのリンクで、取り込んだ件でないもの（カテゴリの一覧・添付ファイルのページなど） | 旧サイトの絶対のアドレスにして残し、報告する。`/wp-content/uploads/` のファイル（PDF など）も同じ |
| スキーマの `url` に合わないリンク（`javascript:` など） | リンクを外して文字だけ残し、報告する |
| 入れ子の深い HTML（40 段より深い所） | その部分は文字だけの文章にして報告する |
| 見た目の指定（色・文字の大きさ・揃え・余白・クラス） | 取り込まない（WGE の見た目はテーマで決める。1 つずつは報告しない） |

- 旧サイトの中のリンクで、取り込んだ件を指すものは、新しいアドレスに書き換える（固定ページは `/company/history/`、記事は `/blog/<id>/`。サイトでは公開のときにページの深さで相対に直る。site.md §3.1）。`?p=12`・`?page_id=12` の形も同じ
- 中身の無い段落（`<p>&nbsp;</p>` など、空白と改行の無い空白だけのもの）は置かない

## 5. 報告

### 5.1 事前チェック（何も書かない）

- 件数: 作る記事・作るページ・取り込み済み・取り込めないもの（理由ごと）・取り込まない状態（ゴミ箱など）
- 画像の数（仮の写真で入る数）・手で直す所の数（種類ごと）
- 件ごとの一覧: 題名・種類・WordPress の状態・書いた人・新しいアドレス・旧アドレス・直す所の数
- 断るとき: サイトの形が合わない・ファイルが大きすぎる・DOCTYPE がある・壊れた XML（行と列）・WXR でない（`rss` の中の `channel` が無い）・件が多すぎる

### 5.2 結果（取り込んだあと。表 `wp_imports` に残し、あとから画面で開ける）

- 作った下書きの一覧（エディタで開くリンク）と、件ごとの「手で直す所」：種類・説明・本文の中の位置（直前の見出し）・中身（ショートコードの文字・ブロックの名前・アドレス）
- 画像の一覧：元のアドレス・代替テキスト・どの件のどこ（アイキャッチ・本文）
- 取り込まなかったもの：コメントの数（WGE にコメントの機能はまだ無い。要件 Q5b）、カスタムフィールドの名前と数、フォームの定義（Contact Form 7 の `wpcf7_contact_form` の題名）、メニュー（`nav_menu_item` の数）、ほかの投稿の種類（名前と数）、テーマ・設定のデータ（`wp_template` など）
- カテゴリとタグ（§8）：名前・スラッグ・親・説明と、記事ごとの付いている分類
- 書いた人：件ごとの表示名（利用者は作らない）

### 5.3 アドレスの対応表（転送は作らない）

- 件ごとに `旧アドレス（パス）→ 新しいアドレス` と、同じかどうか。固定ページは多くが同じ、記事は必ず変わる
- v0 は表を出すだけ。転送の方法は持ち主の判断（§11 の 1）

## 6. 道・コマンドライン・表

### 6.1 道（単独の形。`Standalone::ROUTES` に `admin` で足す）

| 要求 | 本文 | 答え |
|---|---|---|
| `GET /api/import` | — | `available`（拡張があるか）、`site`（`blog`・`pages`）、取り込めないサイトなら `refused`（理由の文）、`limits`、`runs`（過去の取り込みの一覧：番号・時刻・だれ・ファイルの名前・作った数。新しい順に 20 件） |
| `GET /api/import/runs/{番号}` | — | その回の報告（作ったページがまだあるかを付ける） |
| `POST /api/import` | `name`（ファイルの名前）、`data`（base64）、`dryRun`（真なら事前チェックだけ） | 事前チェック：報告。取り込み：報告と回の番号 |

- 答えるのは `Standalone`（サイトの設定の道と同じ形）。`Api` は変えない（前段の形の答えは前と同じ）。`Api` に足したのは、取り込みが要るサイトの形とページの id・書き出し先を返す `forImport()` だけ（`checkPathFree` と同じ数え方を 1 か所に保つため）
- 画面の上限（GET の `limits.bytes`）は、8 MiB・サーバーの `post_max_size` から base64 の分を引いた大きさ（既定の 8M なら約 6 MiB）・`memory_limit` の 1/20（128M なら 6.4 MiB）のいちばん小さいもの。画面は送る前に断り、サーバーも同じ値で断る（メモリが尽きると PHP が途中で止まり、何も書かないが答えも返らないため）
- 断る答え: 422 `import-invalid`（`code` と `message`。WXR でない・壊れている・DOCTYPE・件が多すぎるなど）、500 `import-failed`（途中のエラー。何も作成していない）、413 `import-too-large`（8 MiB を超える。サーバーの `post_max_size` を超えて本文が空で届いたときも同じ答えにし、WordPress で期間や種類を分けて書き出すか、コマンドラインを使うよう案内する）、409 `import-site`（サイトの形が合わない・エディション）、409 `import-busy`（取り込みの間にほかの画面がアドレスや id を使った。もう一度）、503 `import-unavailable`（拡張が無い）
- 取り込みはページを多く書くので、入口は `ignore_user_abort` と `set_time_limit(0)` にする（サイトの設定の道と同じ）

### 6.2 コマンドライン

```
php packages/server/standalone-entry.php --import-wxr <ファイル> [--dry-run]
```

- 64 MiB まで（`memory_limit` の 1/20 を超えない。`php -d memory_limit=…` で増やせる）。結果を数行で出し、手で直す所の数を出す（詳しくは画面の「過去の取り込み」で開く）。断れば終了コード 1
- 記録の「だれ」は `#command-line`

### 6.3 表

| 表 | 中身 | バックアップの復元 |
|---|---|---|
| `wp_import_items` | WordPress の件の識別（`source`）・作ったページの id・回の番号・WordPress の id・種類・分類（JSON） | **戻す**（`Backups::RESTORED`） |
| `wp_imports` | 回の番号・時刻・だれ・ファイルの名前・SHA-256・報告（JSON） | **戻さない**（`Backups::KEPT`） |

- どちらも、最初に取り込んだとき（事前チェックでは作らない）に作る。取り込みを使わないサイトのデータベースは main と同じ
- `wp_import_items` を戻す理由: 取り込みの前のバックアップに戻すと、作ったページは消える。記録だけが残ると、もう一度取り込んだときに全部が「取り込み済み」として飛ばされる。ページと一緒に戻せば、記録とページが合う（§2.5 の「ページがあるか」の確かめも重ねてある）
- `wp_imports` を戻さない理由: 何をいつ取り込んだかの記録で、変更の記録（`audit.jsonl`）や cron の記録と同じく、起きたことの記録だから。戻したあとに開くと、作ったページが無いことを画面で言う

## 7. 画面（`import.html`）

- 入口: 記事一覧の上のリンク「WordPress から取り込み」。`GET /api/import` が答えたとき（管理者・単独の形）だけ出す（前段の形ではエディタのフォルダが丸ごと入るが、道が無いので出ない）
- 手順は 3 つ。1 つの画面の上から下へ進む
  1. ファイルを選択（WordPress の「ツール → エクスポート」で「すべてのコンテンツ」を書き出す、の案内）。選ぶとすぐ事前チェック
  2. 事前チェック：作るもの・取り込めないもの・仮の写真の数・手で直す所の数と、件の一覧。［取り込む］（作るものが無ければ押せない）
  3. 結果：作った数と、件ごとの手で直す所（エディタで開くリンク）、画像の一覧、アドレスの対応表、取り込まなかったもの、カテゴリとタグ
- 下に「過去の取り込み」（開くと結果をもう一度出す）
- 言葉は wording.md に合わせる（「取り込む」は WordPress の「インポート」と同じ意味の和語として、画面名は「WordPress から取り込み」）

## 8. カテゴリとタグを付ける処理を足す場所

- 中間の形は 2 か所にある
  - 回の報告の `terms`（`category`・`post_tag` ごとに、スラッグ → 名前・親のスラッグ・説明）
  - `wp_import_items.terms`（記事ごとの `[{taxonomy, slug}]`）
- 付ける処理は `WpImport` のコンストラクタの `attachTerms`（今は null）。取り込みのトランザクションの中で、取り込んだ記事ごとに `attachTerms($db, $pageId, $terms, $taxonomies)` を呼ぶ。**取り込み済みで作らなかった記事にも呼ぶ**ので、付ける処理を足したあとで同じファイルをもう一度取り込めば、前に取り込んだ記事にも付く
- 例外を投げれば取り込み全体が戻る（半端に付けない）
- 入口（`standalone-entry.php`）で `WpImport` を作る所に、ブログのカテゴリの処理を渡す 1 行を足せばよい

## 9. 前段の形・ほかの機能とのかかわり

- 前段の形（`trusted-front.php`）には道もコマンドラインも足していない。`Dockerfile` にも入れていない
- エディション（editions.md）の形では断る（どのエディションに入れるかを決めていないため）
- 仮の写真は、エディタの公開・予約・依頼で止まる（patterns.md §4）。サーバーは断らない
- 生の Html（`trustRaw`、foundation.md §2）が入っても、取り込んだ Html の箱は取り込みのときに無害化した中身なので、旧サイトのスクリプトや `on…` の属性は出ない。版ごとに保存した人を残す仕組みを入れるときは、取り込みで作った版を管理者が書いた Html として扱わないこと（`wp_import_items` で見分けられる）
- 仮の写真を写真に替えるのは、今のエディタの「画像を選択…」で 1 枚ずつ。送った画像の一覧から選ぶ画面（並行で作っている）が入ったら、取り込みの結果からそこへつなぐ（§11 の 6）

## 10. 確かめたこと（2026-12-10）

試験の見本は手書きの合成の WXR（`packages/server/fixtures/wxr/`）だけ。実物の WordPress の書き出しでは確かめていない。

- `test-wp-import.php`（新しい試験。`test-docker.sh` と CI に足した）: PHP 8.3.36・8.5.12 で 183 件（単独で回した。全部の試験を一緒に回したときは、この直しの前の 174 件）
  - 読み取り：チャンネル・作成者（メールアドレスは持たない）・カテゴリ（親と説明）・タグ・ほかの分類・各件の欄・投稿メタ・カスタムフィールドの名前・コメントの数（中身は持たない）・パスワードは「あった」だけ（値はどこにも残らない）・添付ファイル・WXR 1.1 の名前空間・ファイルから読んでも同じ・読んだあとに外部実体の読み込みの関数が元に戻ること
  - 断るもの：途中で切れたファイル（行と列を言う）、外部実体の DOCTYPE、展開で膨らむ実体の DOCTYPE（コメントの後ろでも）、UTF-16 で先頭の確かめをすり抜ける DOCTYPE（読み手の側で断る）、RSS のフィード、HTML、空、根のあとのごみ、5,001 件、17 段の入れ子。1,000,000 バイトを超える本文はその件だけ外し、次の件は読む
  - 変換：§4.2 のブロックと旧エディタの本文（各部品の書き出しの形を行ごとに照らした）、§4.3 の扱い、`[caption]`・`[gallery ids]`・`[[gallery]]`・URL だけの行・`<!--nextpage-->`、題名と抜粋の文字参照・切り詰め・日本語の改行
  - 書き込み：12 件が下書き（版 0・公開なし・版の一覧なし）、どのソースも正規形で読み直せて先頭が見出し 1、サイトのファイルを 1 つも書かない、記録の表、`GET` の一覧と報告、`Api` の一覧・開く・保存・公開（公開すると `<script>` も `onclick` も無い）
  - 同じファイル 2 回（作らない・ゴミ箱のものはそう言う）、アドレスと id がふさがっているとき（`-2`・次の id・トップは置き換えない）、途中の失敗で 1 行も残らない、事前チェックと取り込みの間にアドレスが取られたら 409、サイトの形 4 通りとエディション、バックアップから取り込みの前に戻す → もう一度取り込むと全部作る、分類を付ける口（作った記事にも前に取り込んだ記事にも呼ぶ・例外で全体が戻る）、単独の形の道（管理者だけ・編集者 403・ログイン前 401・CSRF・空の本文と大きすぎる本文 413・base64 でない 400）、コマンドライン（`--dry-run`・本番・断るファイル・無いファイル・使い方の誤り・変更の記録）、300 件を 1 回で（数秒）、取り込みを使わない（見るだけ・事前チェックだけの）サイトの表は前のまま
  - 画面の言葉の表（`import-core.mjs` の `KIND_LABELS`）が、サーバーの言うすべての種類を持つこと
  - 改行の文字参照（`&#13;`）と、カスタム HTML の中の `</Html>`：ソースに入らず、読み直せる
  - 旧サイトの EUC-JP・Shift_JIS の名前（`%a4%a2…`・`%83e%83X.mp3`）：ページは `page-<id>` に作り、報告とソースは UTF-8（名前は `%xx` のまま出す）
  - 深い HTML：100 段（WGE の 40 段を超える）・300 段・3,000 段（libxml の 256 段を超える）で、前・深い所・後ろの文がどれも残り、`deep` と報告する（直す前は、libxml が止まった後ろの文が黙って消えていた）
  - 途中の失敗は 500 `import-failed`（何も作成していないと言い、何が起きたかは答えに入れない）。画面とコマンドラインの上限の計算（`post_max_size`・`memory_limit`）
- 壊した複製で落ちること（4 通り、PHP 8.3.36）：DOCTYPE の確かめを 2 つとも外す → 6 件、Html の箱を無害化しない → 4 件、書き込みをトランザクションに入れない → 4 件、画像の `src` に旧サイトのアドレスを入れる → 6 件
  - DOCTYPE の確かめを 2 つとも外した複製でも、外部実体は置き換わらず（中身は空、`/etc/passwd` は読まれない）、膨らむ実体は libxml の「実体の参照の輪」で止まった。守りは 3 重（先頭の確かめ・読み手の確かめ・`LIBXML_NOENT` を付けないこと）
- `test-apache.php`（A の置き方：`build-rental.php` の一式を Apache の下、`index.php` を通す）に 6 件：道が答える（XMLReader と DOM がある）、事前チェック、取り込み、WordPress のアドレスの下書き、公開サイトには何も出ない、`index.php --import-wxr --dry-run`。rewrite あり 174 件・なし 43 件
- エディタ：`import-core.test.mjs` 9 件と `session.test.mjs` に 1 件。エディタ全体 517 件、共通テストデータ 486 件（変えていない）
- 全部の PHP の試験（`test-docker.sh`、PHP 8.3.36・8.5.12、上の直しの前に 1 回）：test 1335・standalone 667・operations 192・forms 287・design 86・editions 82・switch 257・editions admin 221・edition visibility 286・not found 79・analytics 110・WordPress import 174。どれも 0 件の失敗
- 大きさとメモリ（Docker の PHP 8.3、合成の書き出しを画面と同じ形で送った。測ったのは本文の 1 回ずつ）：7.8 MiB（記事 1,706 件）は 3.8 秒・ピーク 116 MiB（送る前の文字列 21.5 MiB を含む）で、`memory_limit=128M` では途中で止まった。6.2 MiB（1,346 件）は 128M で 4.0 秒・ピーク 93 MiB で取り込めた。上限を `memory_limit` の 1/20 にして、128M で 7.8 MiB を 413 で断ることを確かめた。コマンドラインの 64 MiB は測っていない
- 画面（開発用の単独の形、サイトとブログ、127.0.0.1:8911、Playwright の Chromium）：一覧のツールバーに入口・上限（この開発用サーバーでは `post_max_size=8M` から 6 MB）を超えるファイルは送らずに欄の下で言う・DOCTYPE のあるファイルはサーバーの理由を出す・事前チェックの要約・見出しへフォーカス・Tab で［取り込む］・Enter で取り込み・結果の 12 ページと直す所・画像の一覧・アドレスの対応表（日本語のアドレスは読める形で）・過去の取り込みから結果を開く・同じファイルでは押せない理由・エディタで開くと仮の写真のため公開が止まる。1280px と 375px で ui-audit の問題 0（押し領域・名前・ラベル・コントラスト・小さい文字・横のはみ出し）。375px では表を行ごとの塊にした。コンソールの誤りは、ログイン前の 401 と、断ったファイルの 422 だけ

### 10.1 確かめていないこと

- 実物の WordPress の書き出し（版ごとの違い・プラグインの多いサイト・数千件の大きなファイル）。国内で多いテーマ・プラグイン（SWELL・Cocoon・VK Blocks・Snow Monkey など）のブロックとショートコード
- レンタルサーバーの実機の `post_max_size`・`memory_limit`・実行時間での大きなファイル（手元の Docker で測った値だけ）。PHP 8.4（CI に任せる）。XMLReader・DOM の無いサーバーでの答え（試せる PHP が無い）
- CI（`.github/workflows/test.yml` に足したが、push していないので回っていない）。setup-php の Ubuntu の既定の拡張に dom があることは setup-php の wiki で見たが、xmlreader は確かめず、`extensions:` に dom・xmlreader を書き足した
- 前段の形、エディション、言語が 2 つのサイトでの取り込み（断る・主な言語として作る、の試験だけ）
- 取り込んだページを本物の写真に差し替える通しの操作（エディタの「画像を選択…」は前からの機能）。Chromium 以外・実機・読み上げ

## 11. まだ決めていないこと（持ち主の判断）

1. **旧アドレスからの転送**：v0 は対応表を出すだけ。選択肢は、(a) 今のまま（持ち主がサーバーで設定する）、(b) WGE が書く `.htaccess` の区画に `Redirect 301` を書く（単独の形・Apache。記事の数だけ行が増える）、(c) 旧アドレスに小さな案内のページ（`meta refresh` と canonical）を置く（エディションの切り替えの `MovedPages` と同じ考え。どの Web サーバーでも動くが 301 ではない）、(d) 転送の表を持ち、404 のページで案内する
2. **同じアドレスのページがあるとき**：今は `-2` を付けて作る。ほかに、作らない（報告だけ）・置き換える（開いただけのものだけ）がある
3. **ファイルの大きさの上限**（画面 8 MiB、コマンドライン 64 MiB。どちらも `memory_limit` の 1/20 まで、画面は `post_max_size` にも合わせる）と件の上限（5,000）。メモリを減らす作り（件ごとに書く・報告を分けて持つ）にするか。レンタルサーバーの `post_max_size`・`memory_limit`・実行時間は会社ごとに違い、確かめていない
4. **非公開・パスワードの保護・予約の件も下書きで取り込むこと**（今は取り込んで報告する。取り込まない選択肢もある）
5. **アイキャッチ画像を本文の先頭に置くこと**、固定ページの区画の幅（`normal`）
6. **仮の写真の差し替え**：画像ファイルをまとめて送って名前で当てる形は v0 では作っていない（主担当の指示。送った画像の一覧の画面と統合するときに決める）
7. **コメント**：数だけ報告する。コメントの機能（Q5b）が決まったら取り込むか
8. **カスタムフィールド（ACF）・Yoast のほかの値・フォームの定義**：名前と数だけ。取り込み先（データの種類・フォームの部品）を決める必要がある
9. **報告の残し方**：回ごとの報告を表に残し、消す操作は無い。件数が多いサイトでは大きくなる
10. **画面の言葉「取り込み」と「インポート」**：WordPress の日本語の管理画面は「インポート」。今は「WordPress から取り込み」「取り込む」にした（wording.md の規則 1 で「インポート」を使う案もある）。用語表に足すかどうか
11. **プラグインのブロックとショートコードの個別の変換**（国内で多いテーマ・プラグインの上位）：v0 は中の HTML を一般の決まりで読むだけ
