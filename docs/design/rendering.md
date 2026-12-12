# 公開用 HTML と CSS の書き出し（v0 試作）

- 状態: 試作。ページのツリー（`source-format.md`）から、公開ページの HTML と、テーマから CSS を作る
- 実装: `packages/source/`
  - `schema.json` の各部品の `render`: どの HTML タグとクラスにするかの対応表。JS と PHP はこの表を解釈するだけにして、対応を 1 か所にまとめる
  - `theme.default.json`: 既定のテーマ（余白、文字の大きさ、幅、色、書体）
  - `render/base.css`: 手で書く固定の CSS
  - `js/render.mjs`、`php/Renderer.php`: 書き出し器
  - `fixtures/render/`: 共通テストデータ。`default.css` は既定のテーマから作る CSS の正解
- 公開ページは静的ファイルとして書き出す想定（要件 §3.3）。サーバーでは PHP 版、エディタのプレビューでは JS 版を使う

## 1. 例

```html
<Stack align="center" gap="md">
  <Heading level="1">ようこそ</Heading>
  <Button href="/contact">お問い合わせ</Button>
</Stack>
```

は次のようになる。

```html
<div class="wge-stack wge-align-center wge-gap-md">
  <h1 class="wge-heading">ようこそ</h1>
  <a class="wge-button" href="/contact">お問い合わせ</a>
</div>
```

## 2. 対応表（`render`）

| 項目 | 意味 |
|---|---|
| `tag` | HTML のタグ。`h{level}` のように属性の値を埋め込める |
| `class` | 常に付けるクラス |
| `classes` | 属性からクラスを作る。`gap` なら `wge-gap-<値>`。`align:text-align` のように書くと、接頭辞を `text-align` にする。値の英数字以外は `-` にする（`4:3` → `wge-ratio-4-3`） |
| `attrs` | そのまま HTML の属性にする属性（`href`、`src`、`alt`） |
| `fixed` | 常に付ける属性（Image の `loading="lazy"` `decoding="async"`）。同じ名前の属性が `attrs` にあって書かれているときは、その値を書く（Image の `loading="eager"`。2026-11-30） |
| `with` | 属性があるときだけ一緒に書く属性（`target` があるときの `rel="noopener"`。2026-11-30、§7.13） |
| `tagWith` | 属性があるときだけ、`tag` の代わりに使うタグ（`ordered` があるときの `ol`。2026-12-03、§7.16） |

- クラスは、`class` の次に、`classes` に書いた順で並べる。ソースに書いた順ではない
- コメントは書き出さない。Html の中身は、既定では無害化して出す（§7）。そのまま出すのは、生の HTML を書いてよい人（管理者）が書いたものとして呼び出したときだけ
- 字下げは空白 2 つ。ブロックの部品は 1 行に 1 つ。文の中身は 1 行
- 文字は `&` `<` `>` を、属性の値はさらに `"` を文字参照にする

## 3. 要件との関係

- R4「絶対座標や根拠のない数値が出てこない」: HTML には `style` 属性を出さない。位置や余白はすべてクラスで表し、数値は CSS 変数（テーマ）にだけ現れる
- R2「PC で作ったレイアウトがスマートフォンでも崩れない」: 画面幅がテーマの `breakpoint`（既定 40rem）以下になると、Grid は 1 列になる。横並びの Stack は既定で折り返す。長い英単語や URL も `overflow-wrap: anywhere` で折り返す
- 色付きの背景（`primary`、`inverse`）の中では、文字とリンクの色を背景に合わせて変える。`primary` の背景の上の `primary` のボタンは、色を入れ替えて見えるようにする

## 4. テーマ

`theme.default.json` と同じ形にする。項目を足すことも欠かすこともできない（任意と書いた項目だけは欠かせる）。値は次の形だけを受け付け、外れたら `RenderError`（コード `E_THEME`、`key` は `space.md` など）にする。CSS に任意の文字列を差し込まれないようにするため。

| 項目 | 形 |
|---|---|
| `space`、`fontSize`、`width`、`radius` | `0`、または数と単位（`rem` `em` `px` `%`）。`calc()` などは不可 |
| `breakpoint` | 数と単位（`rem` `em` `px`） |
| `color` | `#rgb`、`#rrggbb`、`#rrggbbaa` |
| `font.body` | 英数字、空白、`,` `"` `-` だけ |
| `font.stylesheet`（任意） | 書体の読み込み先。`https://` で始まり、ホスト名のあとに `/` がある URL。引用符・空白・山かっこは不可。あれば公開ページの `<head>` で、サイトの `style.css` の前に `<link rel="stylesheet">` で読む（2026-11-26）。1〜4 本の並びも書ける。並びなら、その順に 1 本ずつ `<link>` を書く（運営者のものと画面のデザインの Google Fonts を並べるため。2026-12-03、design.md §3.3・§4） |
| `color.border`・`color.muted`・`color.notice`・`color.notice-border`・`color.alert`・`color.marker`（任意） | `color` と同じ形（§4.1。`alert`・`marker` は §7.18） |
| `font.lineHeight`（任意） | 単位の無い 1〜3.99（`1`・`1.8`・`1.75`。小数は 2 桁まで） |
| `font.buttonWeight`（任意） | `100`〜`900`（100 刻み） |
| `font.heading`（任意） | `font.body` と同じ形。見出しの書体の枠（2026-12-03、design.md §2）。`font` のグループの最後に調べる |
| `decor`（任意） | オブジェクト。`heading2` は `plain`・`rule`・`band`・`bar`、`heading3` は `plain`・`rule`・`bar`（2026-12-11。§4.1）、`shadow` は `soft`・`none`、`header` は `static`・`sticky`（どれも任意） |
| `logo`（任意） | オブジェクト。`lg`・`md`・`sm`（どれも任意）は数と単位（`rem` `em` `px`。`0` と `%` は不可） |

- 問題は決まった順番（`space` → `fontSize` → `width` → `radius` → `breakpoint` → `color` → `font` → `decor` → `logo` → 未知の項目）で探し、最初の 1 件を返す。グループの中は、必須の項目、任意の項目（表の順）、知らない項目の順
- サーバー（`trusted-front.php`・`router.php`）は、`WGE_DATA/theme.json` があればそれをテーマにする（2026-11-24）。形が違えば何も配らない（503。`--rebuild` では終了コード 1）。エディタのプレビューは `source/theme.json` を読み、サーバーが同じテーマを返す（無ければ既定のテーマ。`serve.mjs` では `theme.default.json` に戻る）
- `space` の項目は `schema.json` の `tokens.space`、`color` などの項目は `schema.json` の `theme` で決める
- 注（2026-12-05）: 前段の形では、運営者がファイルを置くほかに、`POST /api/editions/{id}/theme`（前段が `manage` の人にだけ通す）でも `theme.json` を置ける（editions.md §4・§6）。書く前にこの節の検査をし、前の版を `history/` に残し、公開したページを書き直す。ただし `font.stylesheet` は変えられない（今のファイルの値と同じでなければ 422 `theme-stylesheet`。下の行）。台帳（エディション）が無いサーバーには、この道は無い
- 注（2026-12-07）: エディタの「年のサイト」から開くテーマの画面（`theme.html`。editions.md §8.5）は、欄の名前を `schema.json` から作り、値が使えるかをこの節の `validateTheme`（JS）に聞く。書体の 3 つは出さず、読んだまま送る
- 注（2026-12-09）: その画面の上に「配色と飾り」（候補の配色・主な色・飾り・見本・読みやすさ）を足した（palettes.md）。配色はこの節の色の値の組にすぎず、テーマの形と検査は変えていない。文字と地が重なる組は `base.css` から拾い、`base.css` に新しい文字の色・地の色を足すと `packages/editor/palette-core.test.mjs` が落ちる（palettes.md §3.2）
- 注（2026-12-10）: その画面で、WordPress のブロックテーマの `theme.json` を読み込んで下書きにできる（theme-import.md）。読み込んだ値も、この節の検査を通ったテーマとして今までの「保存」で書く。テーマの形と検査は変えていない
- `font.stylesheet` は、Web フォント（例：Google Fonts の Noto Sans JP）を読むためのもの。テーマは運営者が置くファイルなので、書く人は変えられない（前段の `manage` の道でも変えられない）。閲覧者の端末がその配信元につなぐことになる。エディタのプレビューでは読まない（前段の CSP で止まりうるため。端末の書体で出る）→ 2026-12-03 からは読む。読めなければ、端末の書体で出ていることをツールバーの下に出す（design.md §7.3。役割の分からない形＝前段の後ろでは 2026-12-04 から出さない）
- 管理者は画面（`design.html`）で、本文と見出しの書体を候補から選べる（2026-12-03、design.md）。サーバーはそれを SQLite に持ち、このテーマの `font.body`・`font.heading`・`font.stylesheet` の上に重ねてから書き出す（`Renderer::withTheme`）。画面で何も設定していなければ、テーマはこのファイルのまま

### 4.1 任意のトークンと飾り（2026-11-30）

今のサイトを WGE に載せ替えるとき、そのサイトの見た目に合わせるために足した。どれも任意で、**書かなければ `:root` にも出さず、見た目は前と同じ**（前の形の `theme.json` はそのまま読める）。値はサイトのもので、WGE には入れない（`theme.default.json` は変えていない）。

| 項目 | CSS | 使う所 | 無いときの見た目（前と同じ） |
|---|---|---|---|
| `color.border` | `--wge-color-border` | 線：表の行の間、カードと上に線のカード（§7.11）の枠、一覧のカードとロゴの枠、ヘッダー・フッターの線、ブログの一覧の線・前後の記事の枠・記事の下の線、表の題の枠 | 場所ごとに前の色（表・カードの囲み・ヘッダー・フッターは `subtle`、一覧のカードとロゴは文字の色 14%、ブログは 18%） |
| `color.muted` | `--wge-color-muted` | 控えめな文字：Text の `tone="muted"`（§7.11）、一覧のカードの下の行、区分の補足（data.md §9.11）、ブログの一覧の説明文 | 文字の色 72%（背景と混ぜる） |
| `color.notice`・`color.notice-border` | `--wge-color-notice`・`--wge-color-notice-border` | お知らせ枠（`surface="notice"`）の地と左の線 | `subtle` の地、主な色の線 |
| `color.alert`（2026-12-03） | `--wge-color-alert` | 文字の色の「注意」（`<Color name="alert">`、§7.18） | 赤（`#d1242f`）に本文の色を 25% 混ぜた色 |
| `color.marker`（2026-12-03） | `--wge-color-marker` | マーカー（`<Mark>`、§7.18）の地 | 黄（`#ffd43b`）をページの地の色に 40% 混ぜた色 |
| `font.lineHeight` | `--wge-line-height` | 本文（`body`）の行間 | `1.7` |
| `font.buttonWeight` | `--wge-button-weight` | ボタンの文字の太さ | 指定なし（親から受け継ぐ） |
| `decor.shadow` | — | `none`：カード（`surface="card"`）の影を消す | `soft`（今の影） |
| `decor.header` | — | `sticky`：サイトのヘッダーを画面の上に留める（§7.13）。テーマの `breakpoint` 以下では、開閉のボタン（同梱のプラグイン「メニューの開閉」）の無いヘッダーは留めない（2026-12-12、§7.22.6） | `static`（前のまま） |
| `decor.heading2` | — | `rule`：見出し 2 を主な色の文字にし、下に 2px の主な色の線（ブログの記事の中と同じ形）。ページの地の上だけで、色付きの区画・カード・お知らせ枠・上に線のカードの中では付けない（色が背景に溶けるため）。2026-12-11（classic-theme-import.md §3.7.9）：`band`（主な色を 8% 敷いた地の帯。文字は本文の色）・`bar`（始まりの側に 4px の主な色の線）。効く場所は `rule` と同じ。ブログの記事（今の枠）では、枠の CSS の下線（詳細度が高い）を外して帯か線にする。そのため記事の中のカードの見出し 2 は、`band`・`bar` のときだけ下線も帯も無くなる（前は枠の下線が付いていた） | `plain`（飾りなし） |
| `decor.heading3`（2026-12-11） | — | `rule`：見出し 3 の下に 1px の主な色の線（文字の色は変えない）。`bar`：始まりの側に 3px の主な色の線。効く場所は `heading2` と同じ | `plain`（飾りなし） |
| `logo.lg`・`.md`・`.sm` | `--wge-logo-lg` など | 正方形のロゴの枠の 1 辺（`Collection frame="square"`、data.md §9.11） | `9rem`・`6.5rem`・`4.5rem` |
| `font.heading`（2026-12-03） | `--wge-font-heading` | すべての見出しの要素（`h1`〜`h6`）と、Heading・Text の `font="heading"`（design.md §2） | 本文の書体（`--wge-font-body`） |

- 書き方: `base.css` では `var(--wge-color-border, 前の色)` のように、使う所ごとに前の値を代わりに書く。線の色は場所ごとに前の値が違うので、1 つの既定の値にはしなかった
- 名前で選ぶ飾り（`decor`）は、`base.css` の `/* @decor <名前>=<値> */` から `/* @end */` までの塊。`stylesheet()` は、テーマがその値を選んだときだけ塊の中身を残し、印の行は消す（JS と PHP で同じ正規表現）。`/* @decor <名前>=<値> @narrow */` の塊は、選んだときだけ中身をテーマの `breakpoint` の `@media` に移す（`@narrow` の塊より前。2026-12-12、§7.22.6）。選べる値は `schema.json` の `theme.decor`、任意の色の名前は `theme.colorOptional`、ロゴの大きさの名前は `theme.logo`
- 前の版の WGE は、これらの項目のある `theme.json` を読めない（`E_THEME`。サーバーは何も配らず 503）。前の版に戻すときは、先に `theme.json` から任意の項目を外す
- 確かめたこと: 共通テストデータに、全部を入れたテーマの CSS（`fixtures/render/looks.css`）と、空のグループ・既定の値を名前で選んだテーマが `default.css` と同じになること、誤り 18 件（色の名前、CSS の差し込み、単位つきの行間、3 を超える行間、末尾の改行、太さの名前と数、知らない飾りと値、文字列・null の飾り、`%`・`0` のロゴの大きさ、知らないロゴの大きさ、検査の順 3 件）を足した。JS と PHP 8.3・8.5 で一致。前の形のテーマ（`test.php` の部 5 のテーマの差し替え）は中身を変えずに通る

## 5. ページ全体

PHP の `renderPage($doc, $title, $lang = 'ja', $stylesheetHref = 'style.css', $trustRaw = false, $head = [])`、JS の `renderPage(doc, { title, lang = 'ja', stylesheetHref = 'style.css', trustRaw = false, head = {} })` は、`<!doctype html>` から `</html>` までを返す。本文は `<main class="wge-page">` に入れる。`lang` が言語コードの形でなければ `RenderError`（`E_LANG`）。

`head`（2026-11-24）は、検索と共有のための項目で、`<title>` のすぐ後ろに決まった順で書く。`head` を渡さなければ、出力は前と 1 バイトも変わらない。

| 項目 | 値 | 書くもの |
|---|---|---|
| `description` | 文字列（空なら書かない） | `<meta name="description">`。`url` があれば `og:description` も |
| `url` | `http(s)://` の絶対 URL | `<link rel="canonical">`、`og:type`・`og:title`（ページの題名）・`og:url`、`twitter:card`。**`url` が無ければ共有用の印は 1 つも書かない**（OGP は絶対 URL が要るため） |
| `image` | `http(s)://` の絶対 URL | `og:image`。`twitter:card` を `summary_large_image` にする（無ければ `summary`） |
| `type` | `website`（既定）か `article` | `og:type` |
| `siteName` | 文字列（空なら書かない） | `og:site_name` |
| `icon`（2026-11-30） | `http(s)://` の絶対 URL か、ページから見た相対のパス（`img/icon.png`・`../img/icon.png`。`?` のあとも書ける）。2026-12-09 から、ホストの根からのパス（`/fest/img/icon.png`）も受け付ける（どの深さのアドレスでも出る見つからないときのページのため。site.md §11）。`//` で始まるもの（ほかのホスト）は不可 | `<link rel="icon" href>`。`head` の行の最後（`url` が無くても書く）。サイトのアイコン（site.md §10） |
| `alternates`（2026-11-30） | `[{lang, href}]`（空なら書かない）。`lang` は言語コードか `x-default`、`href` は `http(s)://` の絶対 URL、同じ言語は 1 つ | 項目ごとに `<link rel="alternate" hreflang href>`。canonical のすぐ後ろ（`url` が無ければ説明文の後ろ）。同じページのほかの言語の版（i18n.md §3） |
| `robots`（2026-12-04） | `noindex` だけ | `<meta name="robots" content="noindex, nofollow">`。`head` の行の最初（`<title>` のすぐ後ろ。`url` が無くても書く）。準備中のエディションのページ（editions.md §5） |
| `verification`（2026-12-09） | 英数字と `-` `_` の 43 文字 | `<meta name="google-site-verification" content="…">`。`head` の行の最後（アイコンの後ろ。`url` が無くても書く）。Search Console の所有権の確認。サーバーはサイトのトップにだけ渡す（analytics.md §3.1） |
| `analytics`（2026-12-09） | `{id, src, integrity}` だけ。`id` は `G-` と大文字の英数字 4〜20 文字、`src` は `(../)*_wge/analytics.js?v=<16 桁の 16 進>`（`../` は 4 つまで）かホストの根からサイトのフォルダを通る形（`/fest/_wge/analytics.js?v=…`。プラグインのスクリプトと同じ決まり）、`integrity` は `sha384-` と base64 の 64 文字 | `<head>` の最後（サイトの CSS とプラグインのスクリプトの後ろ）に `<script async src="https://www.googletagmanager.com/gtag/js?id=…"></script>` と `<script src="…" integrity="…" defer></script>`。ページの中にスクリプトは書かない。プラグインの CSP があれば、その `script-src` に決まった値を足す（§7.9）。Google アナリティクス（analytics.md §3.2） |
| `tagManager`（2026-12-11） | `{id, src, integrity}` だけ。`id` は `GTM-` と大文字の英数字 4〜20 文字、`src` は `(../)*_wge/tag-manager.js?v=<16 桁の 16 進>`（`../` は 4 つまで）かホストの根からサイトのフォルダを通る形、`integrity` は `analytics` と同じ。`analytics` と一緒には渡せない（`E_HEAD`、key は `head.tagManager`。ほかの項目の値と知らない項目を調べたあと） | `<head>` の上、ビューポートの meta（プラグインの CSP があればその meta）のすぐ後ろ、`<title>` の前に `<script src="…" integrity="…"></script>`（`async`・`defer` なし）と `<script async src="https://www.googletagmanager.com/gtm.js?id=…"></script>`。ページの中にスクリプトは書かない。プラグインの CSP があれば、その `script-src` に決まった値を足す（§7.9）。Google タグ マネージャー（tag-manager.md §3.2） |
| `structuredData`（2026-12-11） | `{"type": "WebSite"}` か `{"type": "BlogPosting", "datePublished", "dateModified"（任意）, "breadcrumb"（任意）}`（§5.1） | `<script type="application/ld+json">` を 1 項目 1 行。`twitter:card` のすぐ後ろ（アイコンの前）。`url` が無いとき、`robots` があるときは書かない。構造化データ（§5.1） |

値の誤りと知らない項目は `RenderError`（`E_HEAD`、key は `head.<項目>`）。調べる順は表の順、そのあと知らない項目。`null` は渡さなかったのと同じ。`scripts`（§7.9）は `head` より先に調べる（`head.analytics` があれば、その値が正しいかを見る前に、CSP に足せるかを見る。`head.tagManager` も同じ）。`head` は今までどおり本文を書いたあとに調べ、`<title>` の前に書く `head.tagManager` の行も、調べたあとで作る。

サイトの共通の部分（2026-11-24、site.md §5）: PHP は `renderPage(..., $head, ?Document $header = null, ?Document $footer = null)`、JS は `renderPage(doc, { ..., header, footer })`。渡したときだけ、`<main>` の前に `<header class="wge-site-header">`、後ろに `<footer class="wge-site-footer">` を書く。中身の書き方は `<main>` と同じ（字下げ 2 つ、空なら開きと閉じのタグだけ、Html は `trustRaw` が偽なら無害化）。渡さなければ、出力は前と 1 バイトも変わらない。

`renderFragment` も同じ `trustRaw` を受け取る（PHP は `renderFragment($doc, $indent = '', $trustRaw = false)`、JS は `renderFragment(doc, indent, { trustRaw })`）。`trustRaw` が真のときだけ Html の中身をそのまま出し、それ以外は無害化する（§7）。

JS の `renderFragment(doc, indent, { annotate: true })` は、エディタのプレビュー専用の書き出し（`editor.md` §4）。各部品に `data-wge-path` を付け、Html の中身を出さずに枠にする。PHP 版にはない。公開ページでは使わない。

## 5.1 構造化データ（JSON-LD。2026-12-11）

要件 §4 の SEO の残り。検索エンジンに、そのページが何か（サイトのトップか、ブログの記事か）を伝える。`head.structuredData`（§5 の表）を渡さなければ、出力は前と 1 バイトも変わらない。

### 5.1.1 書き出し器

`head.structuredData` には、種類と、`head` にまだ無い値（日付とパンくず）だけを渡す。題名・URL・説明文・画像・サイトの名前・言語は、書き出し器が `title`・`head`・`lang` から取る。サーバーが作った JSON の文字列は受け取らない。

| 種類 | 渡す値 | 書く JSON（鍵はこの順） |
|---|---|---|
| `WebSite` | `type` だけ | `@context`・`@type`・`name`（`head.siteName`）・`url`（`head.url`）・`inLanguage`（`lang`） |
| `BlogPosting` | `type`、`datePublished`、`dateModified`（任意）、`breadcrumb`（任意） | `@context`・`@type`・`headline`（`title`）・`description`（空でなければ）・`image`（あれば）・`datePublished`・`dateModified`（あれば）・`inLanguage`・`url` |
| （`breadcrumb` があるとき、もう 1 行） | — | `BreadcrumbList`。`itemListElement` は `breadcrumb` の各項目と、最後にそのページ自身（`title`・`url`）。各項目は `@type`（`ListItem`）・`position`（1 から）・`name`・`item` |

- 値の検査（誤りは `E_HEAD`、key は `head.structuredData`。`head` の中では `analytics` のあと（2026-12-11 から `analytics`・`tagManager` のあと）、知らない項目の前に調べる）
  - オブジェクトで、`type` が `WebSite` か `BlogPosting`。`WebSite` はほかの鍵を持たない。`BlogPosting` は表の鍵だけ（`author` なども断る）
  - `datePublished`・`dateModified` は、日付（`2026-11-24`）か、時差の付いた時刻（`2026-12-11T10:02:03+09:00`・`…Z`）。月は 01〜12、日は 01〜31。時差の無い時刻、`/` 区切り、末尾の改行は断る
  - `breadcrumb` は 1〜8 項目の並び。各項目は `name`（空でない文字列）と `url`（`http(s)://` の絶対 URL。§5 の `url` と同じ形）の 2 つだけ
  - `null` は渡さなかったのと同じ
- 書かないとき（値の検査はする）: `url` が無い（共有の印と同じ。`WGE_SITE_URL` が無いサイト）、`robots` がある（検索エンジン向けでないページ）、`WebSite` で `siteName` が無いか空
- 置く場所: `twitter:card` のすぐ後ろ。アイコン・Search Console の印・スタイルシート・スクリプトより前。§5 の「アイコンは `head` の行の最後」「Search Console の印はアイコンの後ろ」はそのまま
- JSON は書き出し器が自分で書く（`JSON.stringify`・`json_encode` は使わない）。JS と PHP で同じバイトにするため。PHP の `json_encode` は既定で `/` を `\/` にし、`JSON_UNESCAPED_UNICODE` でも U+2028・U+2029 を `\u` にする。JS の `JSON.stringify` はどちらもそのまま書く
  - 値はすべて文字列。数は `position` だけで、並びの番号から作る
  - `"` は `\"`、`\` は `\\`。U+0000〜U+001F、`<`・`>`・`&`、U+2028・U+2029 は `\u` と小文字の 16 進 4 桁（`<`）。`/` と、ほかの文字（日本語・絵文字）はそのまま
  - `<` を必ず `<` にするので、値に `</script>`・`<!--`・`<script` が入っても、スクリプトを閉じることもコメントを開くこともない。改行も `\u000a` になるので 1 行に収まる
- プラグインの CSP（§7.9）は変えない。`application/ld+json` は実行されないデータの塊で、`script-src` の対象にならない（下の「確かめたこと」）

### 5.1.2 サーバー（どのページに何を書くか）

| ページ | 書くもの |
|---|---|
| サイトのトップ: サイトの形の `index.html`、ブログだけの形の記事一覧（記事を 1 件以上公開しているとき。Search Console の印と同じ決まり、analytics.md） | `WebSite`。名前はサイトの名前（ページの言語の名前、i18n.md §1）。ブログだけの形ではブログの名前 |
| ブログの記事（ブログだけの形・サイトの中のブログ） | `BlogPosting` と `BreadcrumbList`（ブログの記事一覧 → 記事） |
| そのほか: サイトのほかのページ、英語などのトップ（`en/index.html`）、サイトの中のブログの記事一覧、カテゴリー・タグの記事一覧、見つからないときのページ、フォームの送信後のページ、ブログでもサイトでもない形のページ | 書かない |

- `WGE_SITE_URL` が無いと書かない（書き出し器が `url` の無い `head` では書かない）
- 準備中・検索避けだけ・非公開のエディション（`noindex`、editions.md §5）は書かない（`robots` があるため）。過去のエディションのフォルダのトップには `WebSite` を書かない（サイトのトップではない。Search Console の印と同じ）
- `datePublished`: 記事の日付（`page_meta.date`）。WGE は日付しか持っていないので、日付だけを書く
- `dateModified`: 公開中の版が公開された時刻（`versions.at`）を、サイトの時刻帯（`Schedules`。無ければ Asia/Tokyo）で `2026-12-13T10:00:01+09:00` の形にしたもの。その日付が記事の日付より後のときだけ書く
  - 書き出した時刻ではない。ほかの記事の公開（前後の記事が変わる）・共通の部分の公開・`--rebuild` で記事は書き直されるが、この値は変わらない
  - 公開の切り替え（editions.md）で記事が別のデータベースへ移っても変わらない。`EditionSwitch.php` は記事の `versions` の行を `at` と `id` ごと写す（読んで確かめた。試験では見ていない）
  - 記事の日付の日に公開したもの、先の日付の記事は、日付だけ
  - 題名・日付・説明文だけの変更（`meta`）では変わらない。版が増えないため
  - WordPress からインポートした記事は、インポートで公開した時刻になる（WordPress のインポートも、記事の更新日時を取り込んだ時刻にする）
- `breadcrumb`: ブログの名前と、ブログの記事一覧の URL（ブログだけの形はサイトの URL、サイトの中のブログは `<サイト>/blog/`）。記事の上の「‹ ブログの名前」のリンクと同じ
- サーバーは、書き出し器が断る値を渡さない（断られると、その記事は書き出されない）。日付が実在しない・ブログの名前が空・URL の形が違うときは、何も渡さない

### 5.1.3 決めたことと、持ち主の判断を待つこと

- **著者（`author`）は書かない。** WGE は公開用の著者名を持っていない。アカウントの名前はログイン用で、公開してよい名前とは限らない。Google の記事の構造化データでは推奨で、必須ではない。公開用の名前（記事ごとかサイトで 1 つか）を設定に足すかは、持ち主の判断
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（公開用の名前の設定は無く、`author` を書かない）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- **`publisher` と `Organization` は書かない。** サイトの名前は運営者の名前とは限らず、団体か個人かも WGE は知らない。サイトのアイコンは、ロゴに求められる大きさ（Google の説明では 112×112px 以上）を満たすとも限らない。Google の記事の構造化データの推奨の項目の表に `publisher` は無い（著者の欄に発行元の名前を入れず `publisher` を使う、という注意の中に出てくるだけ）。運営者の名前・種類（団体か個人か）・ロゴを設定に足すなら、そのとき `publisher`・`Organization` を書く（持ち主の判断）
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（運営者の名前・種類・ロゴの設定は無く、`publisher`・`Organization` を書かない）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- **`datePublished` は日付だけにした。** Google は時差（タイムゾーン）を付けることを勧めていて、無ければ Googlebot の時刻帯で読む。WGE は記事の時刻を持っていないので、作った時刻（フィードと同じサイトの時刻帯の 0 時）は書かず、記事の上の `<time datetime>` と同じ日付だけにした。0 時の時刻で書くかは持ち主の判断
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（日付だけ）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- Google の説明（記事・サイト名・組織の構造化データ）は 2026-12-11 に読み直した。記事は必須の項目が無く、推奨は `author`・`dateModified`・`datePublished`・`headline`・`image`。サイト名は `WebSite` の `name`・`url` をトップに置き、サブディレクトリでは読まない
- **パンくずは記事にだけ付ける（ブログの記事一覧 → 記事の 2 段）。** 記事の上に見えているパンくずと同じ。パソコンの検索結果では、アドレスの `20261124-a1b2` の代わりにブログの名前が出うる。カテゴリー・タグの記事一覧と、フォルダの下のサイトのページには付けていない
- **`WebSite` はサイトのトップだけ。** Google はサイトの名前をドメインかサブドメインのトップでだけ読む。英語のトップには付けない。サイトの URL がフォルダ（`https://host.example/fest/`）でも書く（読まれないだけで、害はない）
- **前の版に戻すとき**: 変えたのは書き出しの `head` だけで、データベースは変えていない。前の版で `--rebuild` すれば、JSON-LD の行が消えて前の出力に戻る

### 5.1.4 出力が変わるもの

- `WGE_SITE_URL` が無いサイト: 1 バイトも変わらない
- `WGE_SITE_URL` があるサイト: 次の公開か `--rebuild` で、サイトのトップに 1 行、ブログの記事に 2 行（どちらも `twitter:card` の後ろ）増える。ほかのページは変わらない。記事をまだ公開していないブログだけの形の記事一覧も変わらない
- エディタの画面とプレビューは変わらない（プレビューは `renderFragment` で、`head` を書かない）

### 5.1.5 確かめたこと

- 共通テストデータ 34 件（出力 10 件、断る 24 件）: サイトのトップ、英語のトップ、すべての値に `</script>`・`<!--`・`-->`・`&`・`"`・`\`・`/`・タブ・改行・U+0001・U+2028・U+2029・絵文字を入れた記事とパンくず、日付だけの記事、時差付きの時刻と `Z`、8 段のパンくず、`url` 無し・`robots` あり・名前無し・`null` で書かないこと、断る値 22 通りと調べる順 2 件。JS（Node 22）と PHP 8.3.36 で全 556 件が通過
- 出力の JSON-LD 9 個を `JSON.parse` で読み戻し、渡した値と同じになること、`<`・`>`・`&`・改行・U+2028・U+2029 がそのまま残っていないこと（一時の確かめ。リポジトリには入れていない）
- サーバー（PHP 8.3.36）: `test.php` 1354 件（部 19 に 3 件、部 24 に 14 件を足した）。部 24 は、ブログだけの形で、日付の日に公開した記事（日付だけ・題名のエスケープ・記事の枠の位置）、記事一覧の `WebSite`、前の日付の記事（`dateModified` がサイトの時刻帯）、ほかの記事を公開して書き直されても 1 本目の行が同じこと、先の日付の記事、2 日後に公開し直した記事（隣の記事の `dateModified` はそのまま）、1 日後の `--rebuild` で全ページが同じバイト、`noindex`・URL 無しで書かないこと、ブログでもサイトでもない形で書かないこと、サイトのトップの `WebSite`、過去のエディションのトップで書かないこと
- 「スクリプトが無い」を確かめていた試験は、「`application/ld+json` 以外の `<script` が無い」に直した（`test.php` の 3 か所、`test-analytics.php` の「ページの中に書いたスクリプトが無い」）。`test-wp-import.php` の Html の箱の無害化の確かめは、本文（`<body>` から後ろ）には `<script` が 1 つも無いこと、と `<head>` に構造化データ以外のスクリプトが無いことに分け、緩めていない
- 関係するサーバーの試験（PHP 8.3.36。どれも失敗 0）: `test-analytics.php` 110、`test-wp-import.php` 266、`test-taxonomy.php` 157、`test-notfound.php` 82、`test-switch.php` 259、`test-editions.php` 82、`test-editions-admin.php` 221、`test-edition-visibility.php` 289、`test-design.php` 86、`test-media.php` 82、`test-operations.php` 192、`test-standalone.php` 762、`test-site-source.php` 168
- Playwright の Chromium（一時のプロファイル）で、開発用サーバー（`WGE_SITE_URL=http://127.0.0.1:8784/site/`、サイトとブログ、開閉するメニューのプラグインを有効）の公開ページ 3 つ（トップ、題名に `</script><!-- & "引用"` を入れた記事、ブログの記事一覧）を開いた
  - 3 ページとも CSP の meta があり、`securitypolicyviolation` は 0 件、コンソールの出力は 0 件。メニューのスクリプトは動いた（開閉のボタンが各 1 つ）
  - 構造化データは `JSON.parse` で読めた（トップは `WebSite`、記事は `BlogPosting` と `BreadcrumbList`、記事一覧は無し）。題名は元のまま、記事の枠もある
  - 対照: 同じ記事のページにインラインのスクリプトを足すと、CSP に止められ、違反（`script-src-elem`）とコンソールのエラーが記録された。違反を拾う仕組みが働いていることを確かめた
- 無作為テスト（`differential/`）は `renderFragment` だけを比べ、`renderPage` を使わない。書き出した本文の R4 の検査に当たるところは無く、変えていない。回してもいない（本文の書き出しは変えていない）

### 5.1.6 確かめていないこと

- Google のリッチリザルト テストと Schema.org の検証ツール（外部のサービスにページを送るため）。公開したあと、運営者が Search Console で確かめる
- PHP 8.4・8.5、Apache の一式（CI に任せる）。`test-apache.php` は読んで、当たる確かめが無いことを見た（557 行は見つからないときのページ、1012 行は `contact.html` でトップではない）
- 実際の検索結果での見え方

## 6. 確かめていること

- 共通テストデータ（`fixtures/render/cases.json`）を、JS と PHP の両方で通す
- スキーマから作られうるクラスのすべてに、CSS の規則があることを確かめる（`base.css` の書き漏れを防ぐ）
- 無作為テスト（`differential/`）では、HTML が JS と PHP で一致することに加えて、次の 2 点を確かめる。Html の箱の中身は利用者が書いたものなので除く
  - 出る属性が `class` `href` `src` `alt` `width` `height` `loading` `decoding` `title` `scope` `aria-label` `aria-current` `target` `rel` だけであること（`width` `height` は 2026-11-24、`target` `rel` は 2026-11-30 に足した。フォームの属性は §7.15。引用の `cite`、折りたたみの `open`、動画の `allow` `allowfullscreen` `referrerpolicy` は §7.17）。`target` は `_blank` だけで `rel="noopener"` と組、`loading` は `lazy`・`eager`
  - 使ったクラスのすべてに CSS の規則があること
- Html の無害化（§7）
  - 共通テストデータで、スクリプト、イベントの属性（`on…`）、`javascript:` などの URL、`svg` や `iframe` が消えることと、許した書き方が元のまま残ることを確かめる
  - 無作為テストでは、無害化した HTML が JS と PHP で一致することに加えて、Html の箱ごとに次を確かめる。許した要素と属性だけであること、URL の属性が §7 の規則を満たすこと、要素がすべて閉じていること、`<` と `>` がすべて許したタグの一部であること、もう一度無害化しても変わらないこと

## 7. Html の無害化

要件 §3.4 では「生の HTML は管理者だけが書け、それ以外の役割では無害化する」としている。

- 実装: `js/sanitize-html.mjs`、`php/HtmlSanitizer.php`。許すものは `schema.json` の Html の `sanitize` に書き、JS と PHP はそれを読むだけにする
- 書き出し器は、Html の中身を既定で無害化する。`trustRaw` を真にしたときだけ、そのまま出す
  - `trustRaw` は管理者が書いた Html にだけ使う。ログインと役割がまだないので、いまはどこからも真にしていない。保存 API の公開（`server.md`）も無害化した HTML を書き出す
    - → ログインと役割は 2026-11-30 に入った（standalone.md）。それでも `trustRaw` はまだどこからも真にしていない（`Api.php` の `renderPage` はどれも `false`）。foundation.md §2 のとおり、Html を保存した人を版ごとに残す仕組み（下の「まだのこと」）が要るため
  - エディタのプレビュー（`annotate`）は今までどおり、中身を出さずに枠にする
- 無害化のしかた
  - 入力を先頭から 1 回だけ読み、読んだものから出力を作り直す。入力をそのまま出すのは文字の部分だけで、そこでも `<` と `>` は文字参照にする（`&` はそのまま出すので、`&nbsp;` や `&copy;` は使える）
  - 許した要素（`sanitize.elements`）は、小文字にした名前と、許した属性だけで書き直す。属性の値は必ず `"` で囲み、`&` `<` `>` `"` を文字参照にする。同じ属性が 2 つあれば、ブラウザと同じく最初のものだけを見る
  - 許していない要素は、タグだけを消して中身を残す。ただし `sanitize.dropContent` の要素（`script` `style` `iframe` `svg` `math` `template` など）は、閉じタグまで中身ごと消す。閉じタグがなければ最後まで消す
  - コメント、`<!DOCTYPE …>`、`<?…>` は消す。Html の箱の終わりで途切れたタグも消す
  - 閉じタグは、Html の中で開いた要素のものだけを出す。閉じていない要素は最後に閉じ、開いていない要素の閉じタグは消す
  - 属性の値の文字参照は、ソース形式と同じもの（`&amp;` `&lt;` `&gt;` `&quot;` `&apos;` と数値）だけを解く。残った `&` は `&amp;` にして出すので、ブラウザが読む値は確かめた値と同じになる。そのため、属性の値に書いた `&copy;` などは文字のまま表示される
  - URL の属性（`sanitize.urlAttributes`）は、前後の空白を除いたうえで、ソース形式の `url` と同じ規則で確かめ、外れたら属性ごと消す（空、空白や制御文字を含む、`urlSchemes` にない scheme）。文字参照を解いてから確かめるので、`jav&#x09;ascript:` や `&#106;avascript:` も消える
  - 意味を持つのは ASCII の文字だけにする（全角の空白はタグの中でも空白として扱わない）。JS と PHP で同じ結果にするため
- 許す要素: 文の飾り（`b` `strong` `em` `i` `u` `s` `mark` `small` `sub` `sup` `code` `kbd` `abbr` `cite` `q` `del` `ins`）、段落と見出し（`p` `h1`〜`h6` `br` `hr` `pre` `blockquote` `div` `span`）、一覧（`ul` `ol` `li` `dl` `dt` `dd`）、表（`table` `caption` `thead` `tbody` `tfoot` `tr` `th` `td`）、図（`figure` `figcaption` `img`）、リンク（`a`）
- 許す属性: すべての要素で `title`。`a` の `href`、`img` の `src` `alt` `width` `height`、`blockquote` `q` `del` `ins` の `cite`、`ol` の `start`、`td` `th` の `colspan` `rowspan`、`th` の `scope`。`class` `id` `style` と `on…` は許さない（見た目はクラスと CSS だけで決める。R4）
- まだのこと
  - 管理者が書いた Html だけを `trustRaw` で書き出す仕組み。基準は「Html の中身を書いた人」で、公開の操作をした人ではない。保存のときに、管理者でない人が `trusted` の印の付いた部品の中身を変えていないかを確かめる
  - 許す要素と属性の見直し（地図の埋め込みの `iframe` など。いまは `trustRaw` のときだけ出せる）

## 7.1 囲みと小さい注記（2026-11-25）

- Stack の `surface`（`none`・`card`・`notice`）。`card` は地の色の箱に細い枠と影、`notice` は薄い色の箱に主な色の左の線。どちらも文字とリンクはページの色に戻す（色付きの区画の中でも読めるように）。テーマの項目は足さず、今の色・余白・角丸のトークンだけを使う
- インラインの Small（`<small>`）。大きさは `--wge-font-size-sm`。表のセルや本文の中の注記に使う
- エディタ: 挿入の一覧に「カード」（見出しと文章を入れた `card` の並び）と「お知らせ枠」。プレビューの上で文を直しても Small が消えないよう、`inline-dom.mjs` に足した（スキーマのインラインの部品がすべて読み戻されることをテストで確かめる）。Small をつける操作は、まだソースだけ

## 7.1.1 ページの冒頭（2026-11-25）

- 挿入の一覧の「ページの冒頭」（いわゆるヒーロー）。主な色の区画に、見出し 1・文章・横に並べたボタン 2 つ（目立たせる・控えめ）を入れたもの。新しい部品やテーマの項目は足さず、今の部品の組み合わせだけで作る。主な色の上のボタンは、§3 の決まりで色が入れ替わる
- ページの題名（見出し 1）は 1 つにする。足したときにほかにも見出し 1 があれば、前からある方を消すか見出し 2 にするよう知らせる（editor-ux.md §3.5）
- 区画はどこにでも置けるので、ページの先頭に置くときは、先頭の区画を選んで足し、「↑」で前へ出す
- エディタのプレビューの上の余白を 44px から 48px にした。先頭の区画を選んだとき、操作の帯（高さ約 35px・6px 離す・端から 4px）がその上に収まらず、下の区画に重なっていたため

## 7.2 埋め込み（2026-11-25）

- `Embed`（`void`）：`src`（型 `embed`）・`title`（必須。読み上げ用）・`ratio`（`16:9`・`4:3`・`1:1`・`3:4`。無ければ 16:9）。`<iframe class="wge-embed …" src title loading="lazy"></iframe>` を書く。`iframe` は HTML で閉じなければならないので、スキーマの `render.close` で終了タグを付ける（JS と PHP）
- 埋め込める場所はスキーマの `embedSources` だけ：Google マップの埋め込みの URL（`https://www.google.com/maps/embed?`・`https://maps.google.com/maps?`）と、このサイトのページ（`/` で始まる。`.`・`..` の階層と `_wge` のフォルダは断る。2026-12-10、下の「編集画面を枠に入れさせない」）。接頭辞は大文字小文字も区別する。`\`・`//`・似た名前のホストは断る（`source-format.md` §5）
- サイトでは、`/` で始まる場所はページの深さから見た相対に直す（site.md §3.1。クエリは残す）
- エディタのプレビューは前段のアプリのオリジンで動くので、中身を読み込まない。スキーマの `preview: "placeholder"` の部品は、同じ大きさの枠に `title` だけを出す（JS の `annotate` だけ）。プレビューの前後に出すヘッダーとフッター（site.md §6）も同じ枠にする（`renderFragment` の `inert`：枠にするが `data-wge-path` は付けない。Html も枠）
- エディタ：挿入の一覧の「地図・埋め込み」。「埋め込む場所」に、Google マップの「地図を埋め込む」の `<iframe …>` をそのまま貼ると、`src` だけを取り出す（`posts-core.mjs` の `embedSrcFrom`）
- `sandbox` は付けていない。載せられる場所を限ったため。埋め込んだこのサイトのページ（地図の画面など）が、親のページの表示を移すことがあるため
- 無作為テストでは、`<iframe>` がすべて閉じていることと、`src` が `embedSources` の規則を満たすことを確かめる
- YouTube の動画（Cookie を使わない埋め込み）は §7.17 で足した
- **編集画面を枠に入れさせない（2026-12-10。安全性レビューの差分の外の観察から）**
  - 見つかったこと：編集画面と公開サイトが同じオリジンの置き方（standalone.md §8.1 の B。サイトが根、編集画面が `/cms/`）で、`<Embed src="/cms/editor/index.html" …>` のページを公開すると、`<iframe src="cms/editor/index.html">` が書き出され、ログイン中の管理者がそのページを開くと、枠の中に編集画面（公開・ログアウトのボタンまで）が出た。`/cms/api/ping` を指せば API の答え（名前と役割）が出た。編集画面の答えが `X-Frame-Options: SAMEORIGIN` だったため。クリックジャッキングや、管理者の操作の誘導につながりうる。`Embed` を書けるのは書き手以上、公開は編集者以上。Apache（`php:8.3-apache`）の下の B と Playwright の Chromium で再現した
  - エディタのプレビューは再現しない：プレビューは `srcdoc` の枠で、`Embed` は同じ大きさの枠に題名だけを出す（上の `preview: "placeholder"`）。読み込む `<iframe>` は 1 つも無い
  - 守りの本体は編集画面の答えの見出し：すべての答え（エディタのファイル、API、転送、断り、404）を `X-Frame-Options: DENY` と `Content-Security-Policy: frame-ancestors 'none'` にした（standalone.md §4.10）。同じオリジンのページからも枠に入らない。エディタが自分で使う枠（ページのプレビュー、まとめて修正の前後、フォントの公開中と下書き、色のパレット）はどれも `srcdoc` で、この見出しの対象にならない。4 つとも、直したあとで Chromium で中身が描けることを確かめた
  - ソースの形式は編集画面の場所（`/cms` などの前置き。運営者が決める）を知らないので、`/cms/…` を書くこと自体は断れない。書き出された枠は、ブラウザが見出しで断る（空の枠になる）
  - 形式で断るものは、置き方によらず決まるものだけにした（`source-format.md` §5。JS と PHP）
    - 道（`?` と `#` の前）の `.`・`..` の階層。`%2e` と書いたもの（`.%2e`・`%2e.`・`%2e%2e`・`%2e`。大文字小文字を問わない）も。サイトは `/` からの道をページから見た相対に直す（site.md §3.1）ので、`/../cms/editor/` は `../cms/editor/` になり、サイトがサブフォルダ（`https://example.com/fest/`）にあるとき、ブラウザが解いてサイトの外（`/cms/editor/`）へ出る。サイトの形では、これでこのサイトのページの埋め込みがサイトのフォルダの中に留まる。ブログだけの形は `/x` を相対に直さず、ホストの根からのまま書く（`Site::relink` の `$fromRoot` が偽。blog.md §8）ので、`.`・`..` が無くても `/cms/editor/` に届く。そこでの守りは上の見出しだけ
    - スキーマの `embedReserved` の最初のフォルダ（いまは `_wge`。WGE がサイトに書くプラグインのスクリプトとアクセス解析の置き場）。ASCII の大文字小文字を問わない。`_wge-map/`・`map/_wge/` のような似た名前はサイトのもの
    - 名前の中の点（`.map/`・`.../`）、`?` と `#` のあとの `..`、ほかの `%` の書き方（日本語のファイル名など）は今までどおり書ける
  - 前から保存されているページに、新しく断る値があるとき（コードを読んだ限り。試していない）：下書きを開くとエディタがソースの誤りを出す（直せば保存できる）。公開中のページは、書き直し（ほかのページの公開・`--rebuild`）で読めずにエラーログに残り、前に書き出したファイルがそのまま残る（`Api` の書き出しの決まり）。公開中のヘッダーかフッターにあると、部品を読むのが各ページの書き出しの中なので、すべてのページの書き直しが同じく止まり、前のファイルが残る。どちらも編集画面は上の見出しで枠に入らない
  - 試験：共通テストデータに断るもの 11 件と書けるもの 1 件（5 つの枠）。無作為テストの生成器に断るもの・書けるものを足し、不変条件の確かめ（書き出した `<iframe>` の `src`）も同じ規則にした（形式とは別に書いた）。`test-standalone.php` はいろいろな答え（エディタのページとファイル、`/` の転送、ログイン前後の ping、権限の足りない API、404、表に無い道の 403、ログインの 400）の見出しを見る。`test-apache.sh` の B で、`/cms/editor/login.html` を埋め込んだページを公開し、`/cms/editor/…`・`/cms/api/…`・`/cms/` の答えが、ログインの前もあとも枠を断ること
  - 結果：無作為テスト（種 7・11・23 で各 2 万件）で JS と PHP の食い違い 0 件（PHP 8.3.36・8.5.12）、不変条件の違反 0 件。壊した複製では、見出しを `SAMEORIGIN` に戻して CSP を外すと `test-standalone.php` が 1 件・Apache の試験が 14 件落ち、PHP の `%2e` の扱いを外すと共通テストデータが 4 件落ちて無作為テスト（2,000 件）に食い違い 25 件、JS の `_wge` の扱いを外すと共通テストデータが 3 件落ちて不変条件の違反 14 件
  - エディタ：「埋め込むアドレス」の欄に `/../cms/editor/` か `/_wge/analytics.js` を入れると、「「埋め込むアドレス」に「.」「..」の階層と、_wge のフォルダは使えません。…」と出る。`/map/viewer.html` に戻すと消える（Chromium）
  - ほかの入口（2026-12-10。main の WordPress の取り込み（#101）とサイト一式の zip（#102）を取り込んだあと）
    - WordPress の取り込み（`WpContent.php`）は、`Embed` を YouTube と Google マップからしか作らない。作るアドレスは `https://www.youtube-nocookie.com/embed/…` か、`https://www.google.com/maps/embed?`・`https://maps.google.com/maps?` で始まるものだけ。`<iframe>`・クラシックの `[embed]`・カスタム HTML・埋め込みのブロック・`<embed>`・`<object>` がサイトの道（`/cms/editor/…`・`/../cms/…`・`/editor/`・`/cms/api/ping`・`/_wge/…`）を指しても `Embed` にならない。カスタム HTML の箱に入った `<iframe>` はサニタイザーが落とす。どれも結果の直す所に出る（`iframe`・`embed`・`script`・`html`）。ただし埋め込みのブロックは `http(s)://` のアドレスしか読まないので、`/cms/editor/` はただの文字として残り、注記は出ない。`test-wp-import.php` の part 17（7 件）
    - サイト一式の zip（`SiteSource.php`）は、ページ・記事・部品のソースを形式で読む。`.`・`..` の階層と `_wge` は、事前チェックで「インポートできないもの」になり（行と列とパーサーの言葉つき。トップのページでもヘッダーの部品でも）、取り込んでも書かれない。`/cms/editor/…`・`/editor/` は形式が知らないので、下書きとして入る（守りは見出し）。書き出した zip の答えにも枠の見出しが付く。`test-site-source.php` の part 9（5 件）
    - データの `url` の欄はリンク（`<a href>`）にしかならず、枠にはならない（`Data.php` を読んだ）
    - 壊した複製（PHP 8.3.36）：形式（PHP）の階層と `_wge` の扱いを外し、取り込みが `<iframe>` のアドレスをそのまま埋め込むようにすると、`test-site-source.php` が 4 件、`test-wp-import.php` が 4 件落ちる
  - 確かめていないこと：Firefox と Safari（WebKit）。手元の Playwright に合う版が無い（取得はしていない）。前段の形（`Front.php`・`trusted-front.php`）のエディタのファイルには枠の見出しが無い（前段がサイトを別のオリジンに置く前提。この変更では触っていない）

## 7.3 表（2026-11-25）

- `Table`（`<table class="wge-table">`）・`Row`（`<tr>`）・`HeaderCell`（`<th>`。`scope` は `row` か `col`）・`Cell`（`<td>`）。置ける場所は source-format.md §4.1
- 行は `<tbody>` に入れて書く（スキーマの `render.inner`）。ブラウザはどのみち `<tbody>` を足すので、書いたものとページの要素を揃える（エディタのプレビューで、子の数え方がずれないように）
- 結合セル（`colspan`・`rowspan`）と `<thead>`・`<caption>` は作らない。列の見出しは `scope="col"` の見出しのセルで書く（狭い幅の形・列の見出し行の色・縞は §7.12。2026-11-30）
- 見た目：幅いっぱい、行の間に線、見出しのセルは薄い色の地。行の見出しは幅 30%。長い語は折り返すので、数列の表はスマートフォンでもページを広げない
- 色付きの区画（`background="primary"`・`inverse`）でも、見出しのセルは薄い色の地のまま、文字を本文の色にする（2026-11-30。それまでは区画の白い文字を受け継いで 1.1:1 で読めなかった）。一覧のデータの表（data.md §9.3）も同じ規則に入る
- エディタ
  - 挿入の一覧の「表」は、行の見出しと内容の 2 行で始まる。表の中では「行」だけ、行の中では「見出しのセル」「セル」だけを一覧に出す
  - 表か行を選ぶと「行を足す」「列を足す」「最後の列を消す」。新しい行は最後の行と同じ形（見出しのセルはそのまま）
  - 行やセルを選んだときの操作の帯は、表全体の上（場所が無ければ下）に出す。行は低く、上の行のセルを帯で覆ってしまうため
  - 道筋（選んだ部品の帯）は、長くても表を残す（「区画 … 表 › 行 › セル」）

## 7.4 PDF（2026-11-25）

- 申請書などの PDF は、ボタン（`Button`）のリンク先にする。新しい部品は作らない。ページの中に PDF を埋め込んで見せることもしない（スマートフォンのブラウザでは中が見えないことが多い）
- `POST /api/media` に `kind: "document"` を付けて送る。先頭が `%PDF-1.` か `%PDF-2.` で、終わりの 1024 バイトに `%%EOF` があるものだけを受け付ける（途中で切れたファイルを置かないため）。画像として送られた PDF は `not-image` で断る
- 置き場と名前は画像と同じ（`media/<中身の SHA-256 の先頭 16 桁>.pdf`、2.5MB まで）。2.5MB は base64 にすると約 3.4MB で、前に置く中継が 1 回の送信を 4MB までにしていても通る
- 送った時点で `media/` に置かれるので、ページを公開する前でも、アドレスを知っていれば誰でも開ける（画像と同じ）。エディタはそのことを「PDF を選ぶ…」の下に書く
- エディタ：ボタンを選ぶと「PDF を選ぶ…」。文字がひな形の「ボタン」のままなら、ファイルの名前から「<名前>（PDF）」にする。書き換えた文字は変えない
- 文章の中のリンクからも指せる（§7.5 のリンクの欄の「PDF を選ぶ…」）
- まだしないこと：保存するときのファイル名（`download`）、使われなくなった PDF の片付け

## 7.5 文章の中のリンク（2026-11-25）

- ソースの `Link`（`<a href>`）はもとからある。足したのはエディタの操作だけで、書き出しは変わらない
- 書いている文の文字を選んで Ctrl+K、または選んだ部品の帯の「リンク」。選んだ文字の下に「リンク先」の欄が出る
  - 入れられるのは、スキーマの `urlSchemes`（http・https・mailto・tel）と、`/` で始まるこのサイトのページ。サイトでは、ページを候補から選べる（トップは `/`、`en/index.html` は `/en/`）。公開すると、リンクする側のページからの相対に直る（site.md §3.1）
  - 「PDF を選ぶ…」で送った PDF も指せる（§7.4）
  - 欄のアドレスは、文に入れる前にソースの決まりで確かめる。断るときは欄の中に理由を出し、書いている文はそのまま残す（決まりに外れた文を確定すると、書いた分が消えるため）
- キャレットがリンクの中にあれば、同じ欄で「リンク先を変える」「リンクを外す」
- 出さないところ：ボタンの文字の中（ボタンがリンクなので、スキーマの `excludes`）、リンクを含む範囲（先にそのリンクを外す）
- 付けたあとも書き続けられる。キャレットはリンクの後ろに移る。書いた分と一緒に 1 回の変更として残るので、「元に戻す」1 回で書く前に戻る
- 欄を開いている間は、欄と帯の「リンク」を押しても書き終わらない（ほかの操作は、押すと書き終わる）。Esc で欄を閉じ、選んでいた文字に戻る
- まだしないこと：新しいタブで開くリンク（`target`）。スキーマを変えることになるので、要るときに別に決める → 2026-11-30 に §7.13 で足した（エディタでは属性の欄で選ぶ。リンク先の欄にはまだ無い）

## 7.6 メニュー（2026-11-25）

ヘッダーとフッター（site.md §5、blog.md §8）に、サイトのページへのリンクを並べるための部品。文章のリンクを並べるより押しやすく、読み上げでもメニューと分かる。

- `Nav`（メニュー）：`<nav class="wge-nav">`。中に置けるのは `NavLink` だけ（`children`）。`aria-label` で名前を付けられる（ヘッダーとフッターの 2 つのメニューを読み上げで区別するため）
- `NavLink`（メニューの項目）：`<a class="wge-nav-link" href="…">`。`Nav` の中にだけ置ける（`parents`）。中に `Link` は置けない（`excludes`）。`href` は必須で、ほかのリンクと同じ決まり（危ない方式は断る、サイトでは `/` を深さで直す）
- 今いる所の印：`aria-current="page"` だけを書ける（ほかの値は `E_INVALID_VALUE`）。共通の部分は全ページで同じなので、ブログのヘッダーなら「ブログ」の項目に付ける。印の付いた項目は主なボタンの色（主な色の区画では色を入れ替える）
- 見た目：パソコンでは横に並べて折り返す。幅 40rem 以下では 1 行のまま横にスクロールする（ヘッダーが本文を押し下げないように。項目は隠さない）。押し領域は高さ 2.75rem
- メニューのリンクの色はメニューの規則だけで決める（区画の背景やカードのリンクの色の規則から外した）
- エディタ：挿入の一覧の「メニュー」（項目 3 つのひな形）、メニューの中では「メニューの項目」だけ。項目の文字はプレビューの上で書き、リンク先と今いる所の印は右の欄で変える
- テスト：共通テストデータ（JS・PHP 8.3・8.5）に出力 1 件と誤り 6 件（置き場所・中のリンク・`href` なし・印の値・危ない方式）。無作為テスト（種 7・11・23 で各 2 万件）で JS と PHP の食い違い 0 件（PHP 8.3 と 8.5）、不変条件の違反 0 件
- まだのこと：ロゴの画像からトップへのリンク、サイトのページごとに印を自動で付けること → 画像のリンクは §7.7、印は §7.13 の `current="auto"`（2026-11-30）

## 7.7 画像のリンク（2026-11-26）

ヘッダーのロゴを押すとトップに戻れるように、画像に任意の `href`（リンク先）を足した。

- あれば、画像を `<a class="wge-image-link" href="…">` で包む。無ければ出力は前と 1 バイトも変わらない
- 決まりはほかのリンクと同じ：危ない方式は断る。サイトでは `/` を深さで直す。ブログだけのときは書き換えない
- 書き出しの仕組みは、スキーマの `render.link`（`attr` と `class`）。部品の要素（`<img>`）の外側に 1 つだけ要素を足す。JS と PHP で同じ
- リンクの名前は画像の代わりの文（`alt`）になる。ロゴなら「サイトの名前」で足りる
- 押せる範囲は画像だけ（`width: fit-content`）。列の幅いっぱいに描く画像（縦横の比を決めたもの）は列の幅
- 色の付いた区画では、キーボードの位置の枠を区画の文字の色で描く（主な色の上の主な色の枠は見えないため）。カードとお知らせ枠の中では主な色に戻す。メニューの同じ規則はこれに含めた
- エディタ：画像の欄に「押すと開く所（空なら開かない）」
- テスト
  - 共通テストデータ（JS・PHP 8.3・8.5）に、出力 1 件（リンクあり 2 つ・なし 1 つ）と、危ない方式を断る 1 件を足した
  - 無作為テスト（種 7・11・23 で各 2 万件）で、JS と PHP の食い違い 0 件（PHP 8.3 と 8.5）、不変条件の違反 0 件
  - サーバー：サイトのトップと、ブログの記事（2 段下）から、ロゴのリンク先と画像が深さで直ること

## 7.8 一覧のデータ（2026-11-30）

`Collection`（data.md §4）の `render` には `collection: true` を付ける。書き出し器（JS・PHP）は、ふだん `<div class="wge-collection"></div>` だけを書く（属性は書かない。2026-11-30 に足した `view`・`switch` も書かない。無作為テストの不変条件で確かめる）。PHP の `Renderer::withCollection($fn)` は、`$fn($props, $indent)` が返す行をその中に入れる複製を返す（サーバーが公開のときだけ使う。中身はサーバーが決まったクラスで書き、値はすべて文字参照にする）。`$fn` が null か空を返せば空のまま。JS には中身を入れる口はなく、エディタのプレビュー（`annotate`・`inert`）では枠にして、`renderFragment` の `collectionLabel(props)` が返す文字を出す（無ければ型の名前）。中身を入れない限り、出力も共通テストデータも無作為テストの検査も前と同じ決まりで通る。

## 7.9 プラグインのスクリプト（2026-11-30）

`renderPage` に任意の `scripts`（PHP は最後の引数、JS は `scripts` の項目）。`{"source": 読み込み元, "files": [{"src": 場所, "integrity": ハッシュ}]}` を渡すと、次の 2 つを書く。無い・空なら何も書かず、出力は前と同じ。

- `<meta name="viewport">` の直後に `<meta http-equiv="Content-Security-Policy" content="script-src 読み込み元; object-src 'none'; base-uri 'none'">`。スクリプトより前に置く。`style-src`・`img-src`・`frame-src` は決めない（テーマの書体、画像、埋め込みの地図を止めない）
- サイトの CSS の `<link>` のあとに、ファイルごとに `<script src="場所" integrity="ハッシュ" defer></script>`

値は書き出し器が確かめる（誤りは `E_SCRIPTS`）。

- 読み込み元は `'self'` か、`https://ホスト[:ポート]/フォルダ/`（`/` で終わる）。`;`・`,`・空白・引用符は書けないので、ほかの指示を足せない
- 場所は `(../)*_wge/plugins/<プラグインの id>/<名前>.js?v=<16 桁の 16 進>`（`../` は 4 つまで）。プラグインのフォルダの外や、ほかのサイトは書けない
  - 2026-12-09 から、ホストの根からサイトのフォルダを通る形（`/_wge/…`・`/fest/_wge/…`。フォルダは 8 段まで、`.` と `..` のフォルダは不可）も受け付ける。見つからないときのページ（site.md §11）のため。`//` で始まるものは不可。共通テストデータに 4 件（受け付ける 2 件・断る 2 件）と、アイコンの 2 件（根からを受け付ける・`//` を断る）を足した。前は根からのアイコンを断る 1 件だったので、その 1 件は受け付ける形に書き換えた
- ハッシュは `sha384-` と base64 の 64 文字（SRI）。ブラウザは中身がハッシュと違えば読み込まない
- ファイルは 1〜10 個。`src` と `integrity` のほかの項目は断る

サーバーは、有効なプラグインのスクリプトを公開のフォルダの `_wge/plugins/<id>/` に写し、それが要るページにだけ渡す（plugins.md §8）。本文（`renderFragment`）は変えないので、R4 の検査と無作為テストはそのまま。

2026-12-09（analytics.md §3.4）: `head.analytics`（§5）があるページでは、CSP の `script-src` に次の 2 つを足す。どちらも書き出し器が決まった形で作り、渡された値をそのまま書かない。

- `https://www.googletagmanager.com`（Google のタグのホスト）
- 読み込み元が `…/_wge/plugins/` なら、同じ場所の `…/_wge/analytics.js`（ファイル 1 つ）。`'self'` なら足さない（`'self'` に入る）。どちらでもない読み込み元は `E_SCRIPTS`（`scripts.source`）

例: `script-src https://site.example/fest/_wge/plugins/ https://site.example/fest/_wge/analytics.js https://www.googletagmanager.com; object-src 'none'; base-uri 'none'`。`head.analytics` が無ければ、CSP は前と 1 バイトも変わらない。

2026-12-11（tag-manager.md §3.5）: `head.tagManager` があるページも同じ作りで、`…/_wge/tag-manager.js`（`'self'` なら足さない）と `https://www.googletagmanager.com` を足す。どちらでもない読み込み元は `E_SCRIPTS`（`scripts.source`、文は「タグ マネージャーのファイル（_wge/tag-manager.js）を読み込めない読み込み元です」）。例: `script-src https://site.example/fest/_wge/plugins/ https://site.example/fest/_wge/tag-manager.js https://www.googletagmanager.com; …`。`'unsafe-inline'`・`'unsafe-eval'`・`https://tagmanager.google.com` は足さないので、この CSP のあるページではコンテナのカスタム HTML タグ・カスタム JavaScript 変数・プレビューは動かない（tag-manager.md §3.5）。

## 7.10 言語の切り替え（2026-11-30）

`LangSwitch`（i18n.md §4）は、`Collection`（§7.8）と同じ仕組み。スキーマの `render` に `langSwitch: true` を付け、書き出し器（JS・PHP）は `<div class="wge-lang-switch"></div>` だけを書く（属性は持たない）。PHP の `Renderer::withLangSwitch($fn)` は、`$fn($indent)` が返す行をその中に入れる複製を返す（サーバーがサイトのページを公開するときだけ使う）。エディタのプレビュー（`annotate`・`inert`）では枠にして、`renderFragment` の `langSwitchLabel` の文字を出す（無ければ部品の名前）。無作為テストの不変条件に「`LangSwitch` は空の箱だけを書く」を足した。

## 7.11 見た目の指定を足す（2026-11-30）

今のサイトに合わせる（持ち主の決定、2026-11-30）ために足りなかったもののうち、部品の属性で表すもの。どれも汎用の形にし、サイトの値（色・大きさ）はテーマ（§4.1）から取る。**書かなければ HTML は前と 1 バイトも変わらない**（新しい値とクラスが出るのは、その属性を書いたときだけ）。

| 部品 | 属性・値 | クラス | 見た目 |
|---|---|---|---|
| Stack | `surface="accent"` | `wge-surface-accent` | カードの枠に、上に 3px の主な色の線。影なし。中の文字・リンク・ボタン・メニュー・キーボードの位置の枠は、カードと同じくページの色に戻す |
| Text | `size="xl"` | `wge-size-xl` | 表示用の大きい文字（`clamp(1.375rem, 6vw, 2.125rem)`、太字、行間 1.35）。ページの冒頭の標語など |
| Text | `tone="muted"` | `wge-tone-muted` | 控えめな文字の色（`color.muted`）。色付きの区画では、区画の文字の色を区画の地に 15% 寄せた色。カードの中ではページの控えめな色に戻す |
| Text | `tracking="wide"`・`"wider"` | `wge-tracking-wide`・`-wider` | 字間 0.12em・0.18em |
| Text | `frame="outline"` | `wge-frame-outline` | 文字の色の 2px の枠で囲んだ小さな札（太字）。幅は文字に合わせ、区画の列の先頭側に置く（区画の幅 `narrow`・`wide`・`full` ごとに列の先頭を合わせる） |
| Button | `width="full"` | `wge-button-width-full` | 列の幅いっぱい |
| Button | `width="full-narrow"` | `wge-button-width-full-narrow` | テーマの `breakpoint` 以下の幅でだけ列の幅いっぱい（規則は `breakpoint` の `@media` の中。§7.12）。横の Stack に並べたボタンは、スマートフォンでは縦に並ぶ |
| Embed | `ratio="16:10"` | `wge-embed-ratio-16-10` | 縦横比 16:10 |

- ボタンの文字の太さはテーマの `font.buttonWeight`（§4.1）
- 箇条書きの部品（`ul`・`li` に印の形を付ける）は作っていない（§8）→ 2026-12-03 に §7.16 で作った
- エディタ：属性の欄の名前と値の名前を足した（「文字の色」「字間」「枠」「ボタンの幅」、「上に線のカード」「特大（表示用）」「控えめ」「もっと広い」「線で囲んだ札」「狭い画面だけ全幅」）。挿入の一覧は変えていない
- 確かめたこと
  - 共通テストデータ（JS、PHP 8.3.36・8.5.12）: 新しい値を使った書き出し 2 件と、知らない値の誤り 6 件
  - クラスの網羅（スキーマから作られうるクラスのすべてに CSS の規則があること）を通る
  - 無作為テスト（種 7・11・23 で各 2 万件）で、JS と PHP の食い違い 0 件（PHP 8.3.36 と 8.5.12）、不変条件の違反 0 件。新しい値を書いた件は、種ごとに各属性で数十〜数百件（`tone` 約 450、`frame` 約 900、`surface="accent"` 約 85、`ratio="16:10"` 約 25）
  - 開発用サーバーに合成の見本（今のサイトに似せた合成のテーマ値と中身）を置き、Playwright の Chromium で 1280px と 375px を今のサイトの画像と並べた（差は §7.11.1）。ui-audit で、押し領域・名前の無い操作・コントラスト不足・小さい文字・横のはみ出し・代わりの文の無い画像がどれも 0（4 ページ × 2 幅）。主な色・反転・薄い色の区画、その中のカード・お知らせ枠・上に線のカードに、控えめな文字・札・特大の文字・幅いっぱいのボタンを置いたページでも、コントラスト不足 0

### 7.11.1 今のサイトの画像と並べて見た差（2026-11-30）

- 縮んだ差: 冒頭の札（THEME）・標語の大きさと字間・スマートフォンで縦に幅いっぱいのボタン、見出し 2 の下線と主な色、上に線のカード、影の無いカード、線の色、控えめな説明文、お知らせ枠の黄の地と線、ボタンの太字、行間、地図の 16:10、表の題と日ごとの補足、ロゴの正方形の枠（大きさはテーマ）、区分の見出しとリンクを出さない協賛の一覧
- 残った差（この PR の外）: 表の狭い幅での形・列の見出し行の色・縞（W6）、スマホのメニューの開閉・ヘッダーの固定・今いるページの印（W1・W2）、区画の間の線、ヘッダーの下の太い線、区分の見出しの形（今のサイトは左に線）、カードの中の見出しの主な色
- ブレークポイント（W17）: §8

## 7.12 表の狭い幅での形・列の見出し行・縞（2026-11-30）

今のサイトの表（開催概要・連絡先は狭い幅で項目名の下に内容を積む、タイムテーブルは 1 行を 1 つの枠に、協賛の大きさの表は主な色の見出し行と縞）に合わせるため、`Table` に属性を足した。一覧の表（data.md §9.12）も同じ属性・同じクラスを使う。**書かなければ HTML は前と 1 バイトも変わらない。**

| 属性・値 | クラス | 見た目 |
|---|---|---|
| `narrow="stack"` | `wge-table-narrow-stack` | テーマの `breakpoint` 以下の幅で、行ごとにセルを縦に積む。行の見出し（`scope="row"`）の表は、見出し（小さく主な色）の下に内容、表の外に枠、行の間に線。列の見出し（`scope="col"`）のある表は、見出しの行を画面から隠し（読み上げには残す）、行ごとに枠（左に 4px の主な色の線）、各行の最初のセル（時刻・名前など）を主な色の太字に。表の題（`caption`）は表の上の帯のまま。2026-12-12 から、各セルの上にその列の見出しを小さく出す（`<span class="wge-table-label" aria-hidden="true">`。§7.22.6） |
| `head="primary"` | `wge-table-head-primary` | 列の見出しのセル（`scope="col"`）を主な色の地に、文字を `on-primary` に |
| `stripes="true"` | `wge-table-stripes-true` | 偶数番目の行のセルに、文字の色を 6% 透かした地。色付きの区画の上でも文字の色のまま読める |

- 狭い幅の規則の置き場: `base.css` の `/* @narrow */` から `/* @end */` までの規則を、`stylesheet()` がテーマの `breakpoint` の `@media` の中へ移す（字下げ 2 つ。JS と PHP で同じ正規表現）。前は `@media` の中身（Grid を 1 列にする 1 行）を書き出し器のコードに直に書いていた。Grid の行はそのまま、ボタンの `full-narrow`（§7.11）の規則もこの塊に移した
- `<thead>`・`<caption>` は部品に足していない。列の見出しは今までどおり `scope="col"` の見出しのセルで書き、CSS は `th[scope="col"]` と `:has()` で見分ける（`Table` の見出しの行も、一覧の表の `<thead>` も同じ規則に入る）。表の題が要る `Table` は、今は表の上の見出しか文章で書く
- 縞は「偶数番目の行」なので、見出しの行を `<tbody>` の 1 行目に書く `Table` では 1 つ目の内容の行が、`<thead>` のある一覧の表では 2 つ目の内容の行が塗られる
- 積んだ形は表の要素を `display: block` にするので、ブラウザによっては表として読み上げられなくなる（今のサイトと同じ）。行の見出しは各行の中に残る
- 積んだ形では、行の見出しも幅いっぱいにする。前は広い画面の `width: 30%` が残り、375px で項目名が 2〜3 行に折れていた（§7.14 で直した）
- 色付きの区画では、積んだ形の行の見出しと最初のセルの色、枠の左の線を区画の文字の色にする
- エディタ：表を選ぶと「狭い画面での形」（項目名の下に内容を積む）・「列の見出しの色」（主な色）・「1 行おきの縞」（する）。表の説明の文に、積む形を足した
- 確かめたこと
  - 共通テストデータ（JS、PHP 8.3.36・8.5.12）: 3 つの属性の書き出しと、属性を書いた一覧が空の箱のままのこと、知らない値の誤り 4 件
  - サーバーの試験: 狭い幅の規則がテーマの `breakpoint`（`56.25rem` にしたテーマ）の `@media` の中に 1 度だけ、字下げして入り、印が残らないこと
  - 無作為テスト（種 7・11・23 で各 2 万件）で JS と PHP の食い違い 0 件（PHP 8.3.36 と 8.5.12）、不変条件の違反 0 件。3 つの属性のどれかを書いた `Table` は種ごとに約 500 件
  - 開発用サーバーの合成の見本で、開催概要の表とタイムテーブルを 375px で今のサイトの画像と並べた（項目名の下に内容・行ごとの枠・時刻が 1 行で、ほぼ同じ形）。主な色・反転の区画に積んだ表と縞の表を置いたページも含め、ui-audit の問題 0

## 7.13 新しいタブ・開閉するメニュー・今いるページの印・本文へ移動・すぐ読み込む画像（2026-11-30）

今のサイトに合わせる（持ち主の決定、2026-11-30）ために足した。**書かなければ HTML は前と 1 バイトも変わらない。**

| 部品 | 属性・値 | 書き出すもの |
|---|---|---|
| Link・Button・NavLink | `target="_blank"` | `target="_blank" rel="noopener"`（新しいタブで開く） |
| Image | `target="_blank"` | リンク（`href`）があるときだけ、包む `<a class="wge-image-link">` に `target="_blank" rel="noopener"`。リンクが無ければ何も書かない |
| Image | `loading="eager"` | `loading="lazy"` の代わりに `loading="eager"`（同じ位置）。ヘッダーのロゴなど、画面の最初に出る画像に |
| Nav | `narrow="menu"` | クラス `wge-nav-narrow-menu`。テーマの `breakpoint` 以下で、メニューが 1 行を取り、項目を縦に幅いっぱいに並べる。同梱のプラグイン「メニューの開閉」（plugins.md §8.4）を有効にすると、前に「メニュー」のボタンが付いて開け閉めできる。スクリプトが無ければ全部の項目が見えたまま |
| Nav | `current="auto"` | 書き出し器は何も書かない。サーバーがサイトのページを書くとき、そのメニューの中で、今書いているページへのリンクに `aria-current="page"` を付け、ほかのリンクの印は外す（site.md §10） |
| SkipLink（新しい部品） | 中身は文字（`<SkipLink>本文へ移動</SkipLink>`） | `<a class="wge-skip-link" href="#wge-main">`。キーボードの位置が来るまで画面の外。ページ・ヘッダー・フッターのどこかにあれば、`renderPage` が `<main class="wge-page" id="wge-main">` にする（無ければ前のまま `id` なし） |

- テーマの `decor.header`（§4.1）: `sticky` でヘッダー（`.wge-site-header`）を画面の上に留める。ページの中へのリンクの着地は上から 5rem 下げる（`scroll-padding-top`）
- 書き出しの仕組み（§2 の対応表に足した）
  - `with`: 属性があるときだけ一緒に書く属性（`{"target": [["rel", "noopener"]]}`）
  - `fixed` は、同じ名前の属性が `attrs` にあって値が書かれているときは書かない（Image の `loading`）。書くときの位置は同じなので、`loading="eager"` も `lazy` と同じ場所に出る
  - `link`（画像のリンク）にも `attrs`・`with` を書ける（Image の `target` は `<img>` ではなく包む `<a>` に出る）
- `rel` は `noopener` だけにした（`noreferrer` は付けない。行き先のサイトに、どのページから来たかが伝わる今の動きのまま）
- 新しいタブにできるのは、ページのソースで書くリンクだけ。一覧のデータ（ロゴ・カードの `url`）のリンクは今のまま（同じタブ）→ 2026-11-30 に、一覧の `Collection target="_blank"` で新しいタブにできるようにした（§7.14、data.md §9.13）
- 画面の最初に出る画像を自動で `eager` にすること（ヘッダーの中の画像は遅らせない、など）はしなかった。今のヘッダーに画像のあるサイトの公開ページが、次の書き直しで変わるため。属性で選ぶ形にした
- エディタ：属性の欄の名前（「開き方」「読み込み」「狭い画面での形」「今いるページの印」）と値の名前（「新しいタブで開く」「すぐ読み込む（画面の最初に出る画像）」「開閉するメニュー（プラグイン「メニューの開閉」）」「公開のときに自動で付ける」）。挿入の一覧に「本文へ移動のリンク」。プレビューでは本文へ移動のリンクも見えるようにした。文章の中のリンクを書き直しても `target="_blank"` は残る（`inline-dom.mjs`）
- 確かめたこと
  - 共通テストデータ（JS、PHP 8.3.36・8.5.12）: 4 つの部品の `target`、画像の `target`（リンクあり・なし）と `loading`、メニューの `narrow`・`current`、本文へ移動のリンク（ヘッダーの中・ページの中）、`head.icon` 3 件と誤り 6 件、知らない値の誤り 7 件、`decor.header` の誤り 1 件
  - 無作為テストの不変条件に「`target` は `_blank` だけで、必ず `rel="noopener"` と組。`rel` は `target` のあるときだけ。`loading` は `lazy`・`eager`、`decoding` は `async`」を足した（R4 の属性の決まりを `target`・`rel` に広げた）
  - サーバーの試験と、開発用サーバーで Playwright の Chromium を使った確かめは site.md §10・plugins.md §8.5

## 7.14 載せ替えの見比べ（v2）で見つけた直し（2026-11-30）

利用者の最初のサイトを載せ替えた見本と今のサイトを並べた 2 回目の見比べで、WGE に直しの要るものが見つかった。どれも書かなければ前と同じで、**既定の公開ページの HTML は 1 バイトも変わらない**（`style.css` は下の規則のぶん変わる）。

| もの | 直し・足し |
|---|---|
| 積んだ表の行の見出し（§7.12） | 狭い幅で積んだとき、行の見出し（`th[scope="row"]`）も幅いっぱいにした。広い画面の `.wge-table th[scope="row"] { width: 30% }` のほうが、積んだ形の `.wge-table-narrow-stack :is(th, td) { width: auto }` より詳細度が高く、残っていた（375px で表の幅 341px のうち 102px になり、「お問い合わせ」が 2 行に折れた）。積んだ形の行の見出しの規則に `width: auto; min-width: 0` を足した（詳細度が同じで、あとに来るので勝つ） |
| `Nav narrow="list"`（新しい値） | クラス `wge-nav-narrow-list`。テーマの `breakpoint` 以下で、`narrow="menu"` と同じく項目を縦に幅いっぱいに並べるが、開け閉めしない。同梱のプラグイン「メニューの開閉」は `narrow="menu"` のメニューにだけ効くまま（plugins.md §8.4）で、`list` のメニューだけのページにはスクリプトも CSP の行も入らない。フッターのメニュー向け |
| `LangSwitch current="hidden"`（新しい属性） | 言語の切り替えに今の言語の名前を出さず、ほかの言語へのリンクだけにする（i18n.md §4）。書き出し器は何も書かない（空の箱のまま。サーバーが中身を入れるときに読む） |

- 共有の画像のアドレス（site.md §10.1）・言語ごとのサイトの名前（i18n.md §1）・開発用サーバーの `.xml`（site.md §10.1）は、サーバーと設定の直しなので、それぞれの文書に書いた
- 一覧のデータのリンクを新しいタブで開く `Collection target="_blank"` と、カードのボタン（型の `card.button`）は data.md §9.13。`target` は書き出し器が書かない（空の箱のまま）。カードのボタンは WGE のボタンのクラス（`wge-button wge-variant-secondary wge-button-width-full`）と新しい `wge-card-action`
- エディタ：メニューの「狭い画面での形」に「縦に並べる（開閉しない）」。言語の切り替えに「今の言語の名前」の欄（「出さない（ほかの言語へのリンクだけ）」）と、説明の文の 1 文
- 実装の担当（Claude）の判断（持ち主の決定ではない）
  - 縦に並べるだけの指定は、プラグインの設定（ヘッダーのメニューにだけ効く、など）ではなく `Nav narrow` の値にした。開け閉めはスクリプト、並べ方は CSS という今の分け方のまま、スクリプトの要らないメニューを CSS だけで決められるため
  - 属性の名前は `Nav current` と同じ `current` にした（どちらも「今いる所の扱い」）。値（`auto`・`hidden`）は部品ごとに別のもので、エディタは値の名前を属性ごとに持つ（`VALUES_OF`）
  - 前からの共通テストデータの「a language switch has no attributes」（`lang="en"` は知らない属性）は、名前も中身も変えていない（今も同じ誤りで通る）
- 確かめたこと
  - 共通テストデータ 293 件（2 つの値の書き出し 2 件と、知らない値の誤り 2 件を足した）: JS、PHP 8.3.36・8.5.12
  - 無作為テスト（種 7・11・23 で各 2 万件）で JS と PHP の食い違い 0 件（PHP 8.3.36 と 8.5.12）、不変条件の違反 0 件（`LangSwitch` は `current` があっても空の箱だけ）
  - サーバーの試験（部 21）: 積んだ表の行の見出しの規則がテーマの `breakpoint` の `@media` の中にあり、30% の規則よりあと。`list` の規則が `menu` と同じ縦並びで、ボタンで隠す規則に入らないこと。言語の切り替え・フッターのメニューを入れたサイトでの書き出し（site.md §10.4）
  - ブラウザでの確かめは site.md §10.4

## 7.15 お問い合わせフォーム（2026-12-02）

閲覧者が名前やメールアドレス、問い合わせの内容を送れるようにする部品。受け口・保存・迷惑投稿の対策・受信の一覧は forms.md。ここは部品と書き出しの決まり。**フォームを置いていないページの HTML と、フォームを公開していないサイトの `style.css` は 1 バイトも変わらない。**

| 部品 | 種類・置ける場所 | 属性 | 書き出すもの |
|---|---|---|---|
| `Form` | `container`。中は `Field`・`Submit`・`Text` だけ | `name`（必須。`ident`）・`aria-label` | `<form class="wge-form" method="post">`。サーバーが送り先を渡したときだけ `action`（下） |
| `Field`（欄） | `void`。`Form` の中だけ | `type`（必須。`text`・`email`・`tel`・`textarea`・`select`・`checkbox`）・`name`（必須。`ident`）・`label`（必須）・`required="true"`・`autocomplete`・`options`（`choices`。選択の欄の選択肢）・`hint`（補足） | 下の箱 |
| `Submit`（送信ボタン） | `text`。`Form` の中だけ。中に `Link` は置けない | なし | `<button class="wge-button" type="submit">`（色はボタンと同じ） |

欄の書き出し（`wge-<フォームの名前>_<欄の名前>` が `id`。フォームと欄の名前に `_` は使えないので、名前が違えば `id` も違う）:

```html
<div class="wge-field">
  <label class="wge-field-label" for="wge-contact_email">メールアドレス <span class="wge-field-required">必須</span></label>
  <p class="wge-field-hint" id="wge-contact_email_hint">返事はこのアドレスに送ります</p>
  <input class="wge-field-input" type="email" id="wge-contact_email" name="email" maxlength="254" required="" autocomplete="email" aria-describedby="wge-contact_email_hint">
</div>
```

- `textarea` は `rows="6"`、`select` は先頭に値の空の「選んでください」と選択肢（`value` も同じ文字）、`checkbox` は箱を先に、見出しを横に（`value="on"`、`autocomplete` は書かない）。`maxlength` はスキーマの `forms.maxLength`（1 行 200・メール 254・電話 30・複数行 4000）で、受け口の上限と同じ
- 必須の印は見出しの中の文字（「必須」）と `required=""`。色だけでは伝えない（WCAG 1.4.1）。補足は `aria-describedby` で欄に結ぶ（3.3.2）。`autocomplete` は欄の目的を伝える（1.3.5）。入力の誤りは、ブラウザが送る前に欄ごとに知らせる（必須・メールの形・長さ。JS なしで動く。3.3.1）。受け口の誤りの伝え方は forms.md §5
- 属性の値は書く前にいつもの決まりで文字参照にする。`name`・`id` は `ident` なので、そのまま書ける
- 言葉（「必須」「選んでください」と下の 2 つ）はスキーマの `forms.words` に日本語と英語。ページの言語（`renderPage` の `lang`、`renderFragment` の `lang`。既定 `ja`）で選び、無ければ言語の主な部分（`en-GB` → `en`）、それも無ければ日本語

送り先（`action`）はソースに書かない。サーバーだけが決める（設定の編集画面のアドレスから。forms.md §3）。

- **送り先があるとき**（PHP の `Renderer::withFormAction($fn)`、JS の `formAction` を渡したとき）：`<form … method="post" action="…">` の最初に、人には見えず読み上げられない隠し欄（`<div class="wge-form-trap" aria-hidden="true">` の中の `name="wge_trap"`・`tabindex="-1"`・`autocomplete="off"` の入力と、その `label`）を書く。forms.md §4
- **送り先が無いとき**（前段の形・送り先を設定していない単独の形・`renderFragment` をそのまま呼んだとき）：`action` を書かず、最初に `<p class="wge-form-closed">このフォームは、いまは送れません。</p>`、送信ボタンに `disabled=""`。`action` の無い `<form>` はページ自身へ送られ、Apache は静的なページにも POST を受けて同じページを返すので（`php:8.3-apache` の既定の設定で、200 と同じページが返ることを確かめた）、送れたように見えて入力が消える。それを止める（ボタンが押せなければ、Enter でも送られない）。前段の形では、2026-12-04 から `Api` がフォームを含むソースの保存と公開を断る（forms.md §9）ので、この形で書かれるのはそれより前に公開したフォームだけ
- ヘッダー・フッター（`renderPage` の `header`・`footer`）のフォームは、送り先を渡しても送れない形で書く。送り先はページごとのため（forms.md §2）
- エディタのプレビュー（`annotate`・`inert`）では、フォームを `<div class="wge-form">`、送信ボタンを `<span class="wge-button">` にする（スキーマの `render.editTag`）。プレビューから送られないように、またボタンの文字をその場で書けるように（`<button>` の中は空白のキーと文字の入力の扱いがブラウザで違う）。注記と隠し欄は出さない

CSS は `base.css` の `/* @forms */` から `/* @end */` までの塊。`stylesheet()` は、JS では `stylesheet({ forms: true })`、PHP では `stylesheet(true)` か `withFormStyles($fn)` の `$fn()` が真のときだけ塊を残し、ほかは印ごと消す。サーバー（単独の形の入口）は「公開中のページかヘッダー・フッターにフォームがある」ときに真にする（forms.md §6）。前の版の `default.css`（共通テストデータ）はそのまま通る。

- 入力欄は幅いっぱい、高さ 2.75rem 以上、枠は文字の色を地に 60% 混ぜた色（既定のテーマで白地に約 4.2:1。計算した値で、1.4.11 の 3:1 を超える）、地と文字はページの色（色付きの区画の中でも読める）。チェックの箱は 1.5rem（2.5.8 の 24px）
- キーボードの位置の枠は主な色の 2px。色付きの区画では区画の文字の色、カードの中では主な色に戻す（§7.7 と同じ決まり）
- 送信ボタンは `.wge-button` の色のまま、文字は太字、列の先頭に寄せる。押せないときは 60% の濃さ（押せない部品はコントラストの決まりの外）

確かめたこと:

- 共通テストデータ（JS、PHP 8.3.36・8.5.12、320 件）：送れない形・送り先のある形・英語の言葉と選択肢の無い選択と空のフォーム・ヘッダーのフォームは送らない、`forms` 付きの CSS（`fixtures/render/forms.css`）とクラスの網羅、名前と選択肢と置き場所の誤り 18 件、編集操作（欄・ボタンはフォームの中だけ、フォームの中にフォームは入らない）
- 無作為テスト（種 7・11・23 で各 2 万件。フォームの生成器を足し、送り先を渡した書き出しも JS と PHP で比べる）：食い違い 0 件（PHP 8.3.36・8.5.12）、不変条件の違反 0 件。フォームの読めたケースは種ごとに約 560 件、欄は約 430 個。足した不変条件：`<form>` は Form と同じ数・送り先はサーバーが渡したときだけで値はそのフォームのもの・隠し欄は送れるときだけ 1 つ・送れないときは注記とボタンの `disabled`・入力にはすべて対の `label`・補足の `id` がある・フォームと欄の名前が重ならないページでは `id` が重ならない・属性は決まったものと決まった値だけ
- 壊した複製（送れないのにボタンを押せる、`label` の `for` をずらす）で違反が出ることも確かめた

## 7.16 箇条書きと番号つきリスト（2026-12-03）

持ち物・手順・注意書きを、Html の箱を使わずに箇条書き（•）と番号つき（1. 2. 3.）で書けるようにした（§8 の W13）。**リストを置いていないページの HTML は 1 バイトも変わらない**（`style.css` は下の規則のぶん増える）。

| 部品 | 種類・置ける場所 | 属性 | 書き出すもの |
|---|---|---|---|
| `List`（リスト） | `container`。中は `ListItem` だけ（`children`）。`parents` は無いので、ページ・区画・並び（カード・お知らせ枠を含む）・格子に置ける | `ordered="true"`（番号をつける。値はこれだけ） | `<ul class="wge-list">`。`ordered="true"` なら `<ol class="wge-list">` |
| `ListItem`（リストの項目） | `text`。`List` の中だけ（`parents`） | なし | `<li>`（クラスなし） |

```html
<List ordered="true">
  <ListItem>受付で名前を伝える</ListItem>
  <ListItem><Strong>上履き</Strong>に履き替える</ListItem>
</List>
```

は次のようになる。

```html
<ol class="wge-list">
  <li>受付で名前を伝える</li>
  <li><strong>上履き</strong>に履き替える</li>
</ol>
```

- タグの選び方は、スキーマの `render.tagWith`（`{"ordered": "ol"}`）。その属性があれば `tag` の代わりのタグにする（§2 の対応表に足した。JS と PHP の `openTag` に 1 か所ずつ）。`tag` の `{level}` の埋め込みは、無い属性を埋められないので使わなかった
- 項目の中身は、文章（Text）と同じ文（文字・Strong・Em・Small・Link・Br）。項目の `kind` が `text` なので、パーサーはどの `text` の部品にも同じインラインの部品を通す。インラインの部品が増えても（文字の色など）、スキーマを直さずに項目の中で使える。プレビューの上で書いた文の読み戻し（`inline-dom.mjs`）も、文章と同じものを使う
- パーサー（JS・PHP）は変えていない。置き場所の決まり（`children`・`parents`）だけで足りた
- **入れ子（リストの中のリスト）は v0 では作らない**。`<li>` の中に `<ul>` を書くには、項目が「文」と「ブロック」の両方を持つ新しい種類が要り、両方のパーサー、触っていない部分を残す保存（§8 の空白の扱い）、編集操作、無作為テストの生成器、プレビューの位置（`data-wge-path`）と DOM の対応のすべてに及ぶ。作るときの候補は、①項目に「文のあとにリストを 1 つ」持てる種類を足す、②段を属性（`level`）で持つ平らな形にして、書き出し器が `ul` の入れ子に直す、の 2 つ。どちらにするかは持ち主の判断。今は段が 1 つなので、エディタの Tab は字下げをしない（editor-ux.md §3.9）
- 置けない所
  - 表のセル: セルは `text`（中身は文だけ）で、ブロックを置けない。セルの中の改行（Br）で代える
  - メニューとフォーム: `Nav` と `Form` の `children` に足していない。フォームの見た目と受け口（forms.md）に影響を出さないため。フォームの注意書きを箇条書きにしたい場合は、フォームの前後の文章とリストで書く
- 番号の始まり（`start`）・逆順・番号の種類（a. や ①）・印の形の種類（チェックなど）は作っていない。書き出す属性は増やしていない（§6 の R4 の属性の決まりはそのまま）
- Html の箱の中の `ul`・`ol`・`li` は今までどおり（無害化の決まりは変えていない。クラスが付かないので、下の見た目は当たらない）

見た目（`base.css`。どれも `.wge-list` にだけ当て、サーバーが書く一覧（`wge-cards`・`wge-logos`・`wge-posts-list`）と Html の箱のリストには当てない）:

- 印は段落の文字の頭の位置（列の端）に、項目の文字はその後ろに字下げする（箇条書き 1.5em、番号 2em）。2 けたの番号の項目も、1 けたの項目と文字の頭がそろう（実測で 9 番目と 10 番目が同じ位置）。長い項目は折り返して、項目の文字の頭にそろう
- 項目のあいだは 0.25em。リストの上下の余白は文章と同じく 0（並びの間隔で離す）。区画の外に直に置いたときは、ほかの部品と同じ余白
- 印と番号は主な色（番号は等幅の数字）。色付きの区画（`primary`・`inverse`）の中では区画の文字の色に、カード・お知らせ枠・上に線のカードの中では主な色に戻す（リンクと同じ 3 段の決まり）
- 印は `::marker` で色を付けた。`list-style: none` で印を自作すると、読み上げでリストと分からなくなるブラウザがあるため
- ブログの記事の中（blog.md §9）は、文章と同じ行間 1.9 と文字の大きさ（1rem〜1.0625rem）
- スマートフォンの幅でも同じ規則（`@narrow` の規則は足していない）

確かめたこと（2026-12-03）:

- 共通テストデータ 335 件（読み取り 1・誤り 10・編集 3・書き出し 1 を足した。CSS の正解 3 つ（`default.css`・`looks.css`・`forms.css`）は足した 12 行だけ変わる）: JS（Node 22）、PHP 8.3.36・8.5.12。前からの共通テストデータは中身を変えずに通る
  - 誤り: リストの外の項目、リストの中の文章・文字、項目の中のリストとコメント、表のセル・メニュー・フォームの中のリスト、`ordered` の知らない値、項目の属性
  - 編集: 新しい項目は隣の字下げを写し、別のリストへ動かした項目は書いたままの文字で残る。置けない所への挿入と移動（入れ子を含む）を断る。`ordered` は開始タグだけを書き直す
- 無作為テスト（種 7・11・23 で各 2 万件。リストの生成器と、挿入する部品にリストと項目を足した。読めたリストは種ごとに 700〜713 個、項目は 868〜942 個）: JS と PHP の食い違い 0 件（PHP 8.3.36・8.5.12）、不変条件の違反 0 件。足した不変条件は「`<ol>` は番号つきの List と、`<ul>` はほかの List と同じ数で、どれも `class="wge-list"`。`<li>` は項目と同じ数」。タグの選び方を壊した複製で、JS の不変条件の違反（3,000 件で 62 件）と、PHP の食い違い（2 万件で 381 件）が出ることも確かめた
- サーバーの試験（PHP 8.3.36・8.5.12）: サーバー 1102 件・単独の形 550 件・運用 192 件・フォーム 124 件（数は前と同じ。どれも通る）
- 開発用サーバー（Playwright の Chromium）で公開したページを 1280px と 375px で見た。区画・主な色・反転の区画、主な色の中のカード、反転の中のお知らせ枠、区画の外に直に置いたリスト、11 項目の番号つき、長い URL の入った項目
  - 印の色: ページとカード・お知らせ枠では主な色、主な色・反転の区画では白（区画の文字の色）
  - 横のはみ出し 0。ui-audit で押し領域・コントラスト不足・小さい文字 0（どちらの幅でも）。`style` 属性 0
- サイト（ブログと同居、日英）: 1 段下のページで、項目の中の `<Link href="/access">` が `../access` に、英語版（2 段下）で `../../access` に直る。英語版を作る `load`（元の公開中のソースを写す形）でリストがそのまま写り、元の項目を直して公開すると英語版に未訳の印（`stale`）が付き、英語版を公開し直すと消える（i18n.md §11）。どれも保存 API に直接送って確かめた。ページの一覧の「英語版を作る」のボタンは押していない（ボタンが送るのと同じ形の要求を送った）
- ブログの記事の中: 項目の文字の大きさと行間が段落と同じ（1280px で 17px／32.3px、375px で 16.14px／30.66px）、横のはみ出し 0、ui-audit の問題 0
- 一覧のデータ・フォーム: スキーマの `Collection`・`Form`・`Field`・`Submit` は変えていない。それぞれのサーバーの試験（上の件数）がそのまま通る。リストを置いたページで一覧やフォームを公開する組み合わせは試していない

まだのこと: 入れ子、番号の始まりと種類、印の形の種類、定義リスト（`dl`）、表のセルとフォームの中のリスト。実機（iPhone の Safari など）での印の表示は確かめていない。

持ち主の判断を待つこと（どれも実装の担当（Claude）の判断で決めた。持ち主の決定ではない）:

- 入れ子を作るか、作るなら上の 2 案のどちらか
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（入れ子は作らない）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- 印と番号の色を主な色にしたこと（W13 の「主な色の点」から。文字の色のままにする案もある。テーマの項目にはしていない）
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（主な色）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- フォームの中にリストを置けないこと
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（置けない）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- エディタの自動の変換（「・」「- 」「1. 」）を入れたこと、とくに「・」を空白なしで変えること（editor-ux.md §3.9）
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（自動の変換あり。「・」は空白なしで変える）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- 空のまま書き終えた項目を消すこと（ワープロは空の項目を残す）
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（消す）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）

## 7.17 区切り線・引用・折りたたみ・YouTube の動画（2026-12-03）

記事やお知らせのページでよく使う 4 つを足した。**これらを使わないページの HTML は 1 バイトも変わらない**（`style.css` は下の規則のぶん増える）。公開ページにスクリプトは出さない。

| 部品 | 種類・置ける場所 | 属性 | 書き出すもの |
|---|---|---|---|
| `Divider`（区切り線） | `void`。ブロックの置ける所ならどこでも（`children` を決めた表・行・メニュー・フォーム・引用の中は除く） | なし | `<hr class="wge-divider">` |
| `Quote`（引用） | `container`。中は `Text`・`List` | `source`（出典。だれの言葉か・どこからか。任意）・`cite`（出典のアドレス。型 `url`。任意） | 出典が無い（空を含む）とき `<blockquote class="wge-quote" cite="…">`。あるときは `<figure class="wge-quote-figure">` で包み、`</blockquote>` のあとに `<figcaption class="wge-quote-source">出典</figcaption>`。`cite` もあれば出典をそのアドレスへのリンクにする |
| `Details`（折りたたみ） | `container`。中は `Text`・`List`・`Button`・`Image`・`Embed`・`Table`・`Quote`・`Divider`・`Html` | `summary`（見出し。必須）・`open`（`true` だけ） | `<details class="wge-details">`（`open="true"` なら `open=""`）の最初の行に `<summary class="wge-details-summary">見出し</summary>`、そのあとに中身 |
| `Embed`（YouTube の動画） | 前と同じ（§7.2） | `src` に `https://www.youtube-nocookie.com/embed/<動画 ID>`、開始の時刻があれば `?start=<秒>` | 前と同じ `<iframe>` の `loading="lazy"` のあとに `allow="accelerometer; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen="" referrerpolicy="strict-origin-when-cross-origin"` |

```html
<figure class="wge-quote-figure">
  <blockquote class="wge-quote" cite="https://example.com/book">
    <p class="wge-text">引用の文</p>
  </blockquote>
  <figcaption class="wge-quote-source"><a href="https://example.com/book">作者『本』</a></figcaption>
</figure>
<details class="wge-details">
  <summary class="wge-details-summary">駐車場はありますか？</summary>
  <p class="wge-text">会場の北側に 50 台あります。</p>
</details>
```

書き出しの仕組み（スキーマの `render` に足した項目）:

- `render.caption`（引用）: `attr` の属性が空でなければ、部品の要素を `<figure class>` で包み、`captionClass` の `<figcaption>` を後ろに書く。`href` の属性があれば、出典の文字をそのリンクにする。エディタのプレビューでは `data-wge-path` を外側の `<figure>` に付ける（出典を押しても引用が選ばれる）。エディタは引用の段落を `<figure>` の中の `<blockquote>` から数える（`childBlocks`）
- `render.summary`（折りたたみ）: `attr` の属性の値を、中身の前に `<summary class>` で書く
- `render.editTag` を箱（`container`）でも読む（JS の `annotate`・`inert` だけ）: 折りたたみはプレビューでは `<div>`、見出しの行も `<div>` にする。プレビューで見出しを押しても閉じず、いつも開いた形で中身を書ける（印はプレビューの CSS で下向き）
- `render.sourceAttrs`（埋め込み）: その属性の値がスキーマの `embedRules` の接頭辞で始まれば、その決まりの `attrs` を決まった順に書く。地図とこのサイトのページには決まりが無いので、前と同じ
- スキーマの `embedRules`（`embedSources` と並ぶ）: 接頭辞ごとに、残り全体の形 `rest`（`[A-Za-z0-9_-]{11}(?:\?start=[1-9][0-9]{0,5})?`）と、`<iframe>` に足す属性 `attrs`。パーサー（JS・PHP。PHP は `/D`）・書き出し器・無作為テストが同じ決まりを読む

決めたこと（実装の担当の判断。持ち主の決定ではない）:

- 出典は `<figure>` と `<figcaption>` にした。HTML の仕様（WHATWG）は、出典を `<blockquote>` の中に書かず、外（`figure` の `figcaption` など）に書くよう求めている。出典の無い引用は `<figure>` で包まない（読み上げで中身の無い「図」と言われないように）
- `cite` の属性はブラウザが見せないので、出典もあるときは出典の文字をリンクにした。型は `url`（危ない方式は断る。サイトでは `/` の場所を深さで直す。`Site::relink` が型で見るので、サーバーは変えていない）。出典の前の「— 」は CSS（`::before`）。言葉ではないので、日英の言葉は要らない
- 折りたたみの見出しは部品（`Summary`）にせず、`Details` の必須の属性にした（source-format.md §4.1）。代わりに、見出しに太字やリンクは入れられない（`<summary>` の中のリンクは開閉と取り合うので、入れないほうがよい）。見出しはプレビューの上ではなく右の欄で書く
- 初めから開いておく `open` を入れた（よくある質問の 1 つ目を開いておく、など）。値は `true` だけ（`with` で `open=""`）
- 開閉・キーボード（Enter と Space）・読み上げは、ブラウザの `<details>` に任せた。Chromium のアクセシビリティの木では、見出しの文を名前にした「グループ」になる（Playwright の `ariaSnapshot` で確かめた）
- 印（＞、開くと下向き）は CSS の線で描き、ブラウザの三角は消した（`display: flex`・`list-style: none`・`::-webkit-details-marker`）。長い見出しが折り返しても、印は 1 行目の横
- 見出しの行は枠の端から端まで押せ、高さは 2.75rem 以上。キーボードの位置の枠は `:where()` で軽くし、色付きの区画とカードの決まりの色（§7.7）に従う
- 線の色（区切り線・折りたたみの枠）: テーマの `color.border`、無ければ文字の色の 22%。色付きの区画（`primary`・`inverse`）では区画の文字の色の 45%、カード・お知らせ枠・上に線のカードの中ではページの色に戻す。ブラウザが `<hr>` に付ける灰色は消す（`color: inherit`）。引用の左の線は主な色、色付きの区画では区画の文字の色
- 区切り線は、区画の中では列の幅、並びと格子の中では上下の余白を 0 にして間隔に任せ、格子ではすべての列にまたがる。横の並びの中では縦の線になる（ブラウザの `<hr>` の左右の `auto` の余白も消す。消さないと両隣を押し広げた）
- 引用と折りたたみを区画に直に置いても、区画の列の中央にそろう（ブラウザの余白は `:where()` で消し、`.wge-section > *` の `margin-inline: auto` を残す）
- YouTube は Cookie を使わない埋め込み（`www.youtube-nocookie.com/embed/`）だけを許す。`www.youtube.com/embed/`・`watch?v=` などのアドレスはソースでは断り、エディタが貼り付けのときに直す（editor-ux.md §3.10）
- 開始の時刻は残す（`?start=秒`。1〜999999）。ほかのパラメーター（`autoplay`・`list`・`si` など）は書けない。動画 ID は英数字と `_` `-` の 11 文字
- `<iframe>` の属性: `allow` は YouTube の埋め込みのコードの既定から `autoplay` を外したもの（自動再生のパラメーターは書けないので要らない）。`allowfullscreen` は全画面のボタンのため。`referrerpolicy="strict-origin-when-cross-origin"` は、YouTube の埋め込みが参照元（サイトのオリジン）を求めるため。サイトやサーバーが `no-referrer` などを決めていても、この `<iframe>` にはオリジンだけを送る。ただし測ったのは「参照元つきで再生できた」ことだけで、参照元が無いと断られること、`no-referrer` のサイトでこの属性が効くことは確かめていない。`sandbox` は付けない（§7.2 と同じ）
- 閲覧者の端末と YouTube: Cookie を使わない埋め込みでも、`<iframe>` が画面に近づいて読み込まれた時点で、閲覧者の端末は YouTube と Google のホストにつながる。1 回だけ実際に読み込んで測ったホストは `www.youtube-nocookie.com`・`www.google.com`・`fonts.gstatic.com`・`i.ytimg.com`・`yt3.ggpht.com`・`www.gstatic.com`・`jnn-pa.googleapis.com`、再生で `*.googlevideo.com`。埋め込みの中の `document.cookie` は空だった

確かめたこと:

- 共通テストデータ（JS、PHP 8.3.36・8.5.12、358 件）: 書き出し 4 件（動画と地図の並び、区切り線を並び・格子・色付きの区画のカード・ページに、引用の出典あり・リンクあり・空の出典・アドレスだけ・空の引用、折りたたみの開いた形・中に置けるもの・空の折りたたみ）、誤り 32 件（動画 ID の長さと文字、`../`、ID のあとの `/`、`autoplay`、`start=0`・`09`・7 桁、`#t=`、`www.youtube.com`、`watch?v=`、大文字のホスト、似た名前のホスト、`http`、`\`、改行、区切り線の中身と属性と置き場所、引用の中の見出し・引用・文字・危ないアドレス・空白、折りたたみの見出しなし・`open` の値・中の区画・折りたたみ・見出し）、読み取り 1 件（属性の並び・コメント）、編集 1 件（置ける場所・見出しは消せない・`open` の値・`cite` の方式）。CSS の正解 3 つ（`default.css`・`forms.css`・`looks.css`）は足した行だけが増えた
- 無作為テスト（種 7・11・23 で各 2 万件）: JS と PHP の食い違い 0 件（PHP 8.3.36・8.5.12）、不変条件の違反 0 件。読めたケースに、種ごとに折りたたみ約 460〜520 個、引用約 610 個（うち出典つき約 220〜250 個）、区切り線約 760〜820 個、YouTube の `<iframe>` 約 65〜77 個
  - 足した不変条件: R4 の属性に `cite`・`open`・`allow`・`allowfullscreen`・`referrerpolicy` を足し、`open` は `<details>` だけ、`cite` は `<blockquote>` だけで `url` の決まりどおり。動画の 3 つの属性は、決まりのある接頭辞の `<iframe>` にだけ、全部そろって決まった順に出る。`<details>` は `Details` と同じ数で、どれも最初が `<summary>`（`<summary>` はほかに無い）、`open=""` は開いておくものだけ。`<blockquote>` は `Quote` と同じ数、`<figure>`・`<figcaption>` は出典のある引用と同じ数、出典のリンクは `cite` もある引用だけ。`<hr>` は `Divider` と同じ数
  - 壊した複製 5 通り（地図の `<iframe>` にも動画の属性を書く、動画 ID の決まりを外す、見出しを書かない、出典の無い引用も `<figure>` で包む、`cite` の型を `string` にする）で、それぞれ違反が出ることを確かめた
- サーバーのテスト（PHP 8.3.36・8.5.12）: 1102・単独の形 550・運用 192・フォーム 124 件が、前と同じ件数で通る（サーバーは変えていない）
- 開発用サーバー（`run-dev.sh php:8.3-apache 8795 - 合成の祭`）に合成の見本を公開し、Playwright の Chromium で 1280px と 375px を確かめた
  - 公開ページにスクリプトは 0。折りたたみはクリックで開いて閉じ、Tab で見出しの行に来て Enter で開き Space で閉じる。Tab で来たときの枠（2px）は、ページの地・薄い色の区画・主な色の区画の中のカードで主な色、主な色の区画と反転の区画で白
  - 区切り線は、ページ・折りたたみ・格子・カードで文字の色の 22%、主な色と反転の区画で白の 45%。格子では格子の幅いっぱい、横の並びでは高さ 27px の縦の線
  - 区画に直に置いた折りたたみ・区切り線・引用が、区画の列と同じ左端と幅（1280px で x=128・幅 1024、375px で x=16・幅 343）
  - ui-audit で、小さすぎる押し領域・名前の無い操作・コントラスト不足・小さい文字・横のはみ出しが、どちらの幅でも 0
  - YouTube の埋め込みを 1 回だけ実際に読み込んだ: `www.youtube-nocookie.com/embed/<ID>?start=5` の枠に動画が出て、押すと 5 秒から再生が進んだ。最初の要求の参照元はサイトのオリジン（`http://127.0.0.1:8795/`）

まだのこと:

- 折りたたみの見出しと動画の題名に、空の値を書ける（属性の型 `string` は空を許す。今の `Embed` の `title` と同じ）。空なら名前の無い操作になるので、エディタで知らせるか、空を断る型を足すか
- 閲覧者が押すまで YouTube につながない形（押すと読み込む見本の画像など）。公開ページにスクリプトを出さない決まりと、サムネイルの画像も YouTube から取ることになる点をどうするか
- 再生リスト・チャンネル・終わりの時刻（`end`）・字幕の既定など、動画 ID と開始の時刻のほかのパラメーター
- Safari・Firefox と、スマートフォンの実機での開閉と印の向き。読み上げソフトの実機（NVDA・VoiceOver）での開閉の状態の読み上げ。ページ内の検索で閉じた中身の文字が見つかったときに開くか
- 印刷すると、閉じた折りたたみの中身は出ない（ブラウザの決まりのまま）

持ち主の判断を待つこと:

- 引用と折りたたみの中に置ける部品（`children`）の範囲。見出し・並び・格子を入れたいか
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（引用は文章とリストだけ。折りたたみにも見出し・並び・格子は置けない）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- YouTube の `allow` の中身（`clipboard-write`・`web-share`・`accelerometer`・`gyroscope` を残すか）
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（YouTube の既定から `autoplay` だけを外し、4 つは残す）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- 閲覧者の端末が YouTube と Google につながることを、サイトのプライバシーの説明でどう扱うか（WGE の側で注記を出すか）
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（WGE の側では注記を出さない）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）

## 7.18 文字の色・マーカー・下線（2026-12-03）

文の中の一部の文字に、テーマの色・マーカー・下線を付ける部品を足した。**使わないページの HTML は前と 1 バイトも変わらない。** `style.css` は下の規則のぶん増える。`:root` は、テーマに `color.alert`・`color.marker` を書いたときだけ増える（§4.1）。

| 部品 | ソース | 書き出すもの |
|---|---|---|
| `Color`（文字の色） | `<Color name="alert">12月10日まで</Color>`。`name` は必須で、`primary`（主な色）・`muted`（控えめ）・`alert`（注意）のどれか | `<span class="wge-color wge-color-alert">` |
| `Mark`（マーカー） | `<Mark>上履き</Mark>`。属性なし | `<mark class="wge-mark">` |
| `Underline`（下線） | `<Underline>名札</Underline>`。属性なし | `<span class="wge-underline">` |

色は自由な値（`#f00` など）にせず、テーマの色の名前から選ぶ。値は CSS 変数（テーマ）にだけ出る（§3、R4）。書き出し器（JS・PHP）とパーサーは変えていない。スキーマの `render`（`tag`・`class`・`classes`）と `excludes` だけで書いた。

### 7.18.1 要素の選び方

WHATWG の HTML Living Standard（text-level semantics）の `mark`・`u`・`span` の定義を読んで決めた。

- マーカーは `<mark>`
  - 仕様の `mark` は、ほかの文脈での関係から、参照のために目印を付けた文字。本文の中では、読む人がいましていることに関係しそうな部分に付ける。重要さの `strong`、強勢の `em` とは別のもので、関係（relevance）を表す。`u` の項にも、キーワードや語句の目印には文脈に応じて `b` か `mark` を使う、とある
  - サイトの書き手がマーカーを引くのは、締め切りや持ち物のように、読む人が探しに来た所に目印を付けるためが主で、この定義に入ると見た。重要さを伝えたいときは太字を重ねる（`<Strong><Mark>…</Mark></Strong>`）
  - 支援技術には「mark」として伝わる（Chromium のアクセシビリティツリーで役割 `mark` を確かめた）。強制カラー（Windows のハイコントラスト）では書き手の地の色が消えるが、`<mark>` には UA のマーカーの色が残る（Playwright の `forced-colors: active` で、`mark` の地が `rgb(255, 255, 0)`、`span` は透明になることを確かめた）
  - クラスで書く（`.wge-mark`）。要素の名前（`mark { … }`）では書かない。Html の箱の中の `<mark>` の見た目を変えないため
- 下線は `<u>` にせず `<span class="wge-underline">`
  - 仕様の `u` は、はっきり描かれるが言葉にしない、文字でない注記（中国語の固有名の印、つづりの誤りの印など）。強調・キーワード・書名などにはほかの要素を使うよう書かれていて、既定の描き方がリンクの下線とぶつかるので、リンクと紛れる所では使わないよう勧めている
  - 書き手が飾りで引く下線は、`u` の定義のどれにも当たらない。意味を持たない `span` にした。強調の意味が要るなら太字を重ねる
  - リンクと見分けるため、線は 2 本（`text-decoration-style: double`、文字から 0.2em 離す）。色付きの区画のリンクは区画の文字の色になる（§3）ので、そこでは下線だけがリンクの印になる。1 本の線では、色でも形でも見分けられない
- 文字の色は `<span class="wge-color wge-color-<名前>">`。色を表す要素は無いため。色だけでは意味が伝わらない（WCAG 1.4.1）ので、注意の文字には言葉か太字を添える

### 7.18.2 置ける場所と入れ子

source-format.md §4.2。要点は次のとおり。

- 文の中ならどこでも（Strong・Em と同じ）。ただし、リンク・ボタン・メニューの項目・本文へ移動のリンク・送信ボタンの中には置けない。これらは自分の色と線で押せるものと分かるようにしているため。ボタンの地の上では、色の文字もマーカーも読めなくなる
- 同じ種類の中には置けない（色の中の色など）。下線の中にリンクは置けない
- 色の中のマーカー、マーカーの中の色、太字との組み合わせ、色やマーカーの中のリンクは置ける
- エディタのリンク（Ctrl+K、§7.5）も、この決まりで確かめてから入れる（editor-ux.md §3.11）
- サイトの 1 段下のページでは、色やマーカーの中のリンクの `/` も深さで直る。`Site::relink` が部品の種類によらず子をすべてたどるため（コードで確かめた。画面では操作していない）

### 7.18.3 色付きの地の上で読めること（§3）

文字の色の値は `--wge-ink`（`.wge-color-<名前>` が決める）。地ごとの扱いは、地の側が `--wge-ink-share`（混ぜる割合）と `--wge-ink-ground`（混ぜる相手）を決め、文字がそれを受け継ぐ。入れ子のときは、いちばん近い地が決める（詳細度で争わない）。

| 地 | 色の文字 | マーカー | 下線 |
|---|---|---|---|
| ページ・薄い色の区画・カード・お知らせ枠・上に線のカード | 選んだ色のまま | 薄い黄の地に本文の色（色の中のマーカーは、その色） | 文字の色の 2 本線 |
| 主な色・反転の区画、表の主な色の列の見出し、色付きの区画の中の積んだ表の行の見出し | 区画の文字の色に、選んだ色を 2 割だけ混ぜた色 | 同じ（区画の中でも薄い黄の地に本文の色） | 同じ |
| 色付きの区画の中の表の見出しのセル（薄い色の地）・マーカーの中 | 選んだ色のまま | — | 同じ |

- 2 割は、選んだ色が地と同じでも（主な色の区画の「主な色」）、既定のテーマで 4.5:1 を超える割合。色の手がかりは淡くなるが、読めることを先にした
- 控えめの色の文字は、色付きの区画でも同じ混ぜ方（Text の `tone="muted"` の区画の規則とは少し違う色になる。どちらも 4.8:1 以上）
- マーカーは、どの地でも自分の地（薄い黄）と本文の色を持つ。カードやお知らせ枠と同じく「ページの地に戻る」扱い

### 7.18.4 テーマの任意の色

`color.alert`（注意の色）と `color.marker`（マーカーの地）。書かなければ `:root` に出さず、`base.css` が使う所で次の値に戻る。値は実装の担当（Claude）の判断で、持ち主の決定ではない。

- 注意: `color-mix(in srgb, #d1242f 75%, var(--wge-color-text))`。既定のテーマで `#a5242d` 相当（白地で 7.3:1）。暗いページのテーマでは本文の色が明るいので、赤が明るい方へ寄る
- マーカー: `color-mix(in srgb, #ffd43b 40%, var(--wge-color-background))`。既定のテーマで `#ffeeb1` 相当。本文の色との差は 13.6:1
- どちらも、明るいページ（既定のテーマと同じ向き）のための値。暗いページのテーマでは、マーカーの地が地より明るい黄土色になり、その上の色の文字・リンクが読めない（作った暗いテーマで実測 1.6〜2.6:1）。暗いページのテーマでは、この 2 つをテーマに書く

### 7.18.5 確かめたこと

- 共通テストデータ（JS、PHP 8.3.36・8.5.12。343 件）: 書き出し 1 件（主な色の区画・表の中・入れ子・リンクとの組み合わせ）、テーマの誤り 3 件（`color.alert` の色の名前、`color.marker` に CSS、検査の順）、全部の任意の項目を入れたテーマ（`looks.css`）に 2 色、読み取り・誤り・編集操作（source-format.md §4.2）。前からの書き出しの共通テストデータは中身を変えずに通る。CSS の正解（`default.css`・`looks.css`・`forms.css`）は書き出し器から作り直し、差分は足した行だけ
- クラスの網羅（スキーマから作られうるクラスのすべてに CSS の規則がある）を通る
- 無作為テスト（種 7・11・23 で各 2 万件。生成器は新しい部品を自動で文に入れ、`setInline` にも色・マーカー・下線を混ぜた）: JS と PHP の食い違い 0 件（PHP 8.3.36・8.5.12）、不変条件の違反 0 件。読めたソースのうち飾りを含むものは種ごとに 330〜350 件（色 155〜198 個、マーカー 157〜184 個、下線 166〜181 個）。飾りを含む `setInline` は種ごとに 28〜33 件が通り、848〜899 件が断られた（多くは文でない部品を指すため）
- 不変条件に「どの部品も、それを `excludes` に持つ部品の中に無い」を足した。`setInline` の入れ子の検査を外した複製で、この違反が出ることを確かめた
- コントラスト（Playwright の Chromium。書き出し器で作ったページを 1280px と 375px で、上の表の地 15 通り × 色 3 つ・マーカー・下線・入れ子・リンクの 325 か所）
  - 既定のテーマと、2 色をテーマに書いたテーマ: 4.5:1 未満は 1 か所だけ。いちばん低いのは主な色の区画の注意の色（4.53:1）。主な色の区画の主な色 4.67:1、控えめ 4.8:1、マーカーの中の注意 6.29:1、マーカーの中のリンク 5.5:1
  - 4.5:1 未満の 1 か所は、主な色の列の見出し（`Table head="primary"`）の中のリンク（1.0:1）。リンクの色（主な色）が見出しの地と同じになるためで、飾りを外しても同じ。main の `base.css` でも同じことを確かめた（前からの問題。この変更では直していない）
  - 暗いページのテーマ: §7.18.4 のとおり、マーカーの上の色とリンク、薄い色の地の注意の色が 4.5:1 未満
- 公開: 開発用サーバーで公開したページに `<span class="wge-color wge-color-alert">` と `<mark class="wge-mark">` が出て、`style` 属性は無く、`style.css` に規則があり、既定のテーマでは `:root` に 2 色が出ないこと

### 7.18.6 まだのこと・持ち主の判断を待つこと

- 色の種類（主な色・控えめ・注意の 3 つ）で足りるか。足すなら、テーマの任意の色と `Color` の `name` の値を同じ名前で足す
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（3 つ）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- 色付きの区画の上で、色の文字を 2 割だけの淡い色にすること（色の手がかりより読めることを先にした）。代わりの案は、区画の上では色の文字に小さな地（ページの色）を付ける形
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（2 割だけの淡い色）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- マーカーは 1 色だけ。色を選べるマーカー（黄・桃・水色など）は作っていない
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（1 色だけ）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- 下線を 2 本線にしたこと。1 本線を望むなら、リンクとの見分けを形以外（太さと間隔など）で付けることになる
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（2 本線）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- 太字・斜体（Ctrl+B・Ctrl+I）は、選んだ範囲を含む全体を外す前からの動きのまま。新しい 3 つは、選んだ文字だけを外す（editor-ux.md §3.11）
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（太字・斜体は前からの動き、新しい 3 つは選んだ文字だけ）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- 暗いページのテーマでのマーカー（§7.18.4）
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（既定の値は明るいページ向けのまま。暗いページのテーマでは、テーマに 2 色を書く）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- 主な色の列の見出しの中のリンクが読めないこと（前からの問題）
- PHP 8.4 は手元で回していない（CI に任せる）。実際の IME とスマートフォンの実機では確かめていない

## 7.19 ブログのカテゴリーとタグ（2026-12-09）

- 書き出し器は変えていない。記事のカテゴリーとタグのリンク、カテゴリー・タグごとの記事一覧のページは、目次と同じくサーバー（`Blog.php`）が決まったクラスで書き、値はすべて文字参照にする（taxonomy.md §5）
- `base.css` に `wge-post-categories`・`wge-post-tags`・`wge-posts-categories`（`-title`・`-list`）・`wge-posts-back`・`wge-archive-head` を足した。共通テストデータの `default.css`・`forms.css`・`looks.css` は書き出し器から作り直した。使わないサイトでも、次の書き出しで `style.css` にこの規則が増える（どのページにも使われないので見た目は変わらない）

## 7.20 共通パーツ（`Part`。2026-12-11）

ページのソースの `<Part name="…">` を、パーツの定義で置き換えてから書く（source-format.md §13、nocode-plugins.md §2.5）。

- 渡し方：JS は `renderFragment(doc, indent, { parts, partsLenient })`・`renderPage(doc, { …, parts, partsLenient })`。PHP は `withParts($parts, $lenient = false)` で作った書き出し器（ほかの `with…` と同じ形。`renderPage` の位置の引数は増やしていない）。`parts` は、名前 → 定義の文書（パーサーで読んだもの。サーバーは公開中の版を渡す）
- 渡したときだけ、書く前に展開する（`expand`。source-format.md §13.3）。`renderPage` は本文・ヘッダー・フッターの順に 1 つずつ展開して書き、次へ進む（展開を同時に 1 つしか持たない。測った値は source-format.md §13.4）。本文へ移動のリンク（§7.13）があるかは、展開したものの中で見る
- 展開できなければ `PartError`（source-format.md §13.5）。`renderPage` は `scripts` の検査のあと、`head` の検査の前に展開する。`partsLenient` は、パーツを公開したあとの書き直しのためのもの（合わない `Fill` を当てる前に戻す）
- **渡さなければ `Part` は何も書かない**（コメントと同じ）。`Part` を書かないページは、渡しても渡さなくても 1 バイトも変わらない（展開は `Part` の無いページをそのまま返す。共通テストデータの今までのケースはそのまま通る）
- HTML にパーツの跡を残さない：包む要素・クラス・属性は無く、`slot` は書かない（展開で外し、ページに書いた `slot` も `render` に無いので出ない）。CSS も変わらない（`Part`・`Fill` に `render` が無いので、`producibleClasses` も同じ）
- **パーツから来た Html は、`trustRaw` が真でも無害化して書く**（nocode-plugins.md §2.4。パーツは別の人が作り、ほかのサイトから取り込まれもするので、だれのものかを決められない）。展開が、パーツから来た Html の部品を書き出し器に渡す。今はどこからも `trustRaw` を真にしていないので、今と同じ動き
- エディタのプレビュー（`annotate`）と一緒に渡すと、ページを先に展開しない（③、nocode-plugins.md §3.4）。`data-wge-path` は、いつもページそのものの番号になる。各 `Part` は、その場でパーツの写しを描く。
  - 写しは厳格に展開し、`inert` で描く（Embed・Html は枠で、何も読み込まない）。
  - 写しの最上位の要素には、`Part` の道（`data-wge-path` と `data-wge-part-at`）を付ける。中の要素には道を付けない。
  - 差し込み口の要素には `data-wge-slot="名前"` を付ける。
  - 展開できない `Part` は、`Part` の道を付けた枠（`wge-edit-raw wge-edit-part`）にする。中の文は `partLabel(name, code)` が決める。
  - `annotate` の無い出力は前と同じ。
- 確かめたこと：source-format.md §13.7

## 7.21 レイアウト（記事・一覧・ページの枠。2026-12-11）

記事・記事一覧・ページ・トップの枠を、ソース形式の部品で書く（classic-theme-import.md §3.7。画面の名前は「レイアウト」、設計書と関数の名前は「テンプレート」）。部品と置ける所の決まりは source-format.md §14。この節は書き出し器（T1）だけ。どのページにどのレイアウトを当てるか、空の箱の中身、書き直しはサーバー（T2）が決める。

**渡し方**（`parts` と同じ形）

| | JS | PHP |
|---|---|---|
| レイアウト | `renderPage(doc, { …, template })`・`renderFragment(doc, indent, { template })` | `withTemplate(?Document $template)` で作った書き出し器 |
| ブログへのリンクの行き先 | `renderPage`・`renderFragment` の `blogHref`・`feedHref` | `withBlogLinks(?string $blogHref, ?string $feedHref)` |
| 空の箱の中身 | なし（プレビューは枠） | `withBlog(fn(string $type, array $props, string $indent): ?string)` |
| `@layout` の CSS | `stylesheet({ layout: true })` | `stylesheet($forms, $layout)`・`withLayoutStyles(fn(): bool)` |

- PHP の `renderPage` の位置の引数は増やしていない。依頼と classic-theme-import.md §3.7.3 は「`renderPage` の `template`・`blogHref`・`feedHref`」だが、PHP では `withParts`（§7.20）の前例に合わせて `with…` にした（実装側の判断。JS は `renderPage` の項目のまま）
- 順番：`template` を渡したときだけ、本文を**レイアウトに入れてから**（`expandTemplate`、source-format.md §14.3）パーツを展開し（§7.20）、書く。ヘッダー・フッターはレイアウトに入れない（パーツの展開と、ブログへのリンクの行き先は同じに効く）。本文へ移動のリンク（§7.13）は、展開したものの中で探す
- 断り：レイアウトに入れられなければ `TemplateError`（`code`・`line`・`column`。位置はレイアウトのソースの中）。`renderPage` は `scripts` の検査 → `blogHref`・`feedHref` の検査 → レイアウト → パーツ → `head` の順に見る（PHP の `blogHref` の検査は `withBlogLinks` を呼んだとき）

**部品の書き方**

| 部品 | 書くもの |
|---|---|
| `Content` | レイアウトに入れたあとは残らない（本文の最上位の部品とコメントの写しに置き換わる）。残っていれば（レイアウトを渡さない・ページに書いた）何も書かない（`Part` と同じ）。プレビュー（`annotate`・`inert`）では枠 |
| `PostTitle`・`PostDate`・`PostTerms`・`PostPager`・`ListTitle`・`PostList`・`RecentPosts`・`TermList` | 空の箱 `<div class="wge-blog-post-title"></div>` など（クラスは `wge-blog-` と部品名）。属性は書かない（`Collection` と同じ。§7.8）。PHP の `withBlog` が返す行を中に入れる（`withCollection` と同じ形）。プレビューでは枠と、`renderFragment` の `layoutLabel(type, props)` が返す文字（無ければ部品の名前） |
| `BlogLink` | 行き先があれば `<a class="wge-blog-link" href="…">文</a>`（`to` を書いたときは `wge-blog-link-index`・`wge-blog-link-feed` も）。`to="feed"` は `feedHref`、ほかは `blogHref`。行き先が無ければ文だけ（JS のプレビューでは、その場で直した文を読み戻せるよう、行き先の無い `<a class="wge-blog-link">`） |
| `Aside` | `<aside class="wge-aside" aria-label="…">`（`<main>` の中の補足の区画） |
| `Grid` の `sizes` | クラス `wge-grid-sizes-2-1` など（`columns`・`gap` のあと） |

- 箱のクラスを `wge-post-date` などにしなかった理由：`Blog.php` が今の枠で `<time class="wge-post-date">`・`<nav class="wge-post-pager">` を書いていて、箱に同じクラスを付けると、中身に今の印を書いたときに規則が二重に効くため。サーバーは今の形（`<time class="wge-post-date" datetime>` など）をそのまま箱の中に書ける
- 行き先（`blogHref`・`feedHref`）の形：`http(s)://` の絶対のアドレスか、スキームの無い場所（`../`・`./`・`feed.xml`・`/blog/`）。`//` で始まるもの、空白・制御文字・`"`・`<`・`>`・`\` を含むもの、空は `RenderError`（`E_BLOG_HREF`、key は `blogHref`・`feedHref`）。JS と PHP で同じ正規表現

**CSS（`base.css` の `/* @layout */` の塊）**

- `@forms`（§7.15）と同じく、`stylesheet` に `layout` を渡したときだけ残す。**レイアウトを使わないサイトの `style.css` は前と 1 バイトも変わらない**（共通テストデータの `default.css`・`forms.css`・`looks.css` は期待値を変えずに通る）。使っているか（公開中のレイアウトがある、公開中のページ・パーツが `Aside`・`RecentPosts`・`TermList`・`BlogLink`・`Grid` の `sizes` を使う）はサーバーが答える（T2：`Api::layoutsUsed`。`SiteAdmin`・`router.php`・`trusted-front.php` が `withLayoutStyles` に渡す。注釈に書いた名前も数える。`Forms::anyPublished` と同じ数え方）
- 中身：`.wge-aside`（縦に並べる）、`sizes` の 4 つ、空の箱は場所を取らない（`:empty { display: none }`）、`BlogLink` のクラス
- サーバー（T2、classic-theme-import.md §3.7.11）が箱の中に書く印の規則：`PostList`・`RecentPosts` の `view="cards"`（`.wge-posts-cards`。`.wge-posts-columns-2`・`-3` の格子、40rem 以下で 1 列）、`thumb`（`.wge-posts-thumb-start`・`-top`、カードの `-end`。変わるときだけ付ける。`none` は画像を書かない）、`RecentPosts view="titles"` の `.wge-recent-posts`（縦の一覧。リンクは高さ 2.25rem 以上）。行（`rows`）は今のブログの一覧の印（`.wge-posts`。§7.19 の前からの規則）のまま。どれも `@layout` の塊の中なので、使わないサイトには入らない。共通テストデータは `layout.css` を作り直した（`default.css` などは前のまま）
- `sizes` は `.wge-grid-sizes-2-1:where(.wge-columns-2)` と書いた。`:where()` で詳細度を `.wge-grid` と同じにしてあるので、あとに来るテーマの `breakpoint` の 1 列の規則が狭い画面で勝つ。`.wge-columns-2.wge-grid-sizes-2-1` と書くと、スマホ表示でも 2 列のままになる
- 部品と属性に `"css": "layout"`（スキーマ）を付けた。クラスの網羅の試験（`producibleClasses`）は、`layout` を渡したときだけそれらを数える

**R4**：新しい属性の種類は増えていない（`aria-label`・`href` は前から許していた）。HTML に出るクラスはすべて `@layout` の塊に規則がある（共通テストデータのクラスの網羅と、無作為テストで `layout` つきの CSS と照らす）。

**確かめたこと**：source-format.md §14.7。

## 7.22 公開ページのアクセシビリティの通しの確認（WCAG 2.2 AA。2026-12-12、v1 の残りの D22）

要件 §4 の「既定の出力で WCAG 2.2 AA 相当」を、公開ページの代表で通して確かめた。依頼された 10 項目（見出しの順・ランドマーク・リンクの名前・画像の代替テキスト・フォームのラベルと誤りの知らせ・フォーカスの見え方・キーボードだけでの操作・文字 200%・`prefers-reduced-motion`・色だけに頼る表示）を中心に見た。AA の全部を見たわけではないので、**この節は「AA に適合している」とは言わない**（§7.22.5）。

**結果のまとめ**

- 既定の出力（スターターで作ったサイト、テーマは既定）では、見た範囲で、はっきりした AA の違反は見つからなかった
- 違反と見るかどうかの判断が要るものはある。狭い幅で積んだ表の列の見出しが画面から消えること（§7.22.4 の (f)。スターターの料金の表がこの形）と、素の `Nav` が横に流れる帯になること（(e)）
- テーマの飾り `decor.header="sticky"` を選んだサイトには、違反になる場面がある（(a)）
- 小さく直せるもの（属性の足し忘れなど）は見つからなかったので、**直したものは無い**。判断の要るものは §7.22.4 に挙げ、どれも直していない
- **2026-12-12 の後の作業（推奨で決定）**：§7.22.4 の (a)・(e)・(f)・(h) の一部・(j)・(k)・(l)・(m)・(n) を推奨どおりに直した。同じ見本で回し直し、(a) の違反と (e)・(f) の情報の欠けが無くなったことを確かめた（§7.22.6）

### 7.22.1 見本のサイトと確かめ方

- **見本のサイト**：エディタの「サイトを作る」と同じソースで作った（`starter-core.mjs` の会社・事業所。ページ 5 つ、ヘッダーとフッター、お問い合わせのフォーム）。サイトは日本語と英語（`WGE_SITE_LANGS=ja,en`）で、ブログつき
  - ヘッダーはスターターのもの（本文へ移動・サイトの名前・`Nav narrow="menu" current="auto"`）に、言語の切り替え（`LangSwitch`）を 1 つ足した
  - ブログ：記事 23 件（一覧は 3 ページ）。カテゴリーは親子つき、タグもある。新しい記事に画像（代替テキストあり）・箇条書き・引用・表・折りたたみ。1 件にアイキャッチ画像、1 件に長い題名と長い説明文
  - そのほか：見つからないときのページ（`notFoundTemplate`）、英語のトップと「About us」と英語のヘッダー・フッター、フォームの答えのページ（`sent.html`・`error-invalid.html`・`error-links.html`）
  - スターターの仮の写真と空の地図は、エディタが公開の前に止める（patterns.md §4）。そこで、人が差し替えたとおりに、写真は代替テキストつきの画像に、地図はアドレスに替えた。サービスのページには、挿入の一覧から足したままの `Nav`（`narrow` なし）を 1 つ置いた
- **置き方**：使い捨ての単独の形（Docker の `php:8.3-apache`。作業コピーの `packages` を写し、sha256 で同じことを確かめた）。公開サイトのフォルダは、別のポートで静的なファイルとして配った。そのアドレスを `WGE_SITE_URL` にしたので、プラグインのスクリプトは CSP の下で動き、フォームもそのアドレスから送れる
- **ブラウザ**：Python の Playwright と、入っている Chromium 1255（headless shell）。一時的なプロファイルを使い、ほかのホストへの通信は止めた（止めたのは地図の埋め込みだけ）
- **幅**：1280×900 と 375×812 で、16 ページずつ（32 回）見た
- **手段**
  - アクセシビリティツリー：Playwright の `ariaSnapshot` で読んだ。名前・役割は Chromium が計算したもの
  - DOM：見出し・ランドマーク・リンク・画像・入力欄・表・`aria-current` を数えた
  - `ui-audit.js`（ui-flow-design の計測の道具）：コントラスト・押せる大きさ（24px）・名前の無い操作・ラベルの無い入力欄・横のはみ出し
  - Tab の通し：各ページで止まり所を全部たどった。キーボードの位置の枠の形と、枠の色と隣の地の比を記録した。止まった要素がほかの要素の下に隠れていないかも、要素の中の 3 点で見た
  - キーボードだけの操作：本文へ移動、フォームの送信と誤り、折りたたみ、メニューのボタン
  - 文字の 200%：ブラウザの既定の文字の大きさを 32px にした（CDP の `Page.setFontSizes`。ブラウザの「文字の大きさ」の設定と同じ働き）。ページの 200% の拡大は、幅 640px（1280px の半分）で見た。リフローは 320×256 で見た
  - 文字の間隔（1.4.12）：行の高さ 1.5・字間 0.12em・語間 0.16em・段落のあと 2em を、CSS で足して見た
  - 動き：`prefers-reduced-motion` の `reduce` と `no-preference` で、`transition`・`animation`・`scroll-behavior`・自動の再生を数えた
  - テーマの `decor.header="sticky"`：テーマを保存し、Tab と Shift+Tab で各 60 回たどった。同梱のプラグイン「メニューの開閉」は、切った形と入れた形の両方で見た
- 道具（`audit.py`・`make-sources.mjs`）は Git の外に置いた。axe-core などの新しい取得はしていない

### 7.22.2 基準ごとの結果

「確かめた」はこの節の手段で見たもの。「該当なし」は、公開ページにその仕組みが無いもの。「作り手に任される」は、出力の形は正しく、中身の良し悪しを書き手が決めるもの。

| 基準 | 結果 | 根拠 |
|---|---|---|
| 1.1.1 非テキストコンテンツ | 確かめた（作り手に任される所あり） | 画像の部品は `alt` が必須（スキーマ）。本文の画像は書いた代替テキストがツリーの名前になる。ブログの一覧の画像とアイキャッチは `alt=""`（題名のすぐ隣で同じことを言うため。`Blog.php`）。地図の埋め込みは `title` が必須。スターターの仮の写真は代替テキストが空（§7.22.4 の (b)） |
| 1.3.1 情報及び関係性 | 確かめた | 32 回とも、見出し 1 は 1 つで、見出しの段の飛びは無い。`header`・`main`・`footer` が 1 つずつで（フォームの答えのページは `main` だけ。ヘッダー・フッターを入れない forms.md §5 の決まり）、`nav` にはすべて名前がある。ランドマークの外の文字は 0。表は見出しのセルに `scope`。375px で積んだ表も、Chromium のツリーでは行と列の見出しが残る。入力欄は `label` の `for` で結ばれ、必須は「必須」の文字と `required`、補足は `aria-describedby` |
| 1.3.2・2.4.3 順序 | 確かめた | Tab の順は DOM の順で、見た目の順と同じ（トップ・記事の 1280px、お問い合わせの 375px で、止まり所の画像を順に並べて見た） |
| 1.3.5 入力目的 | 確かめた | お名前とメールアドレスに `autocomplete` |
| 1.4.1 色の使用 | 確かめた（判断が要るもの 1 つ） | 文の中のリンクは下線（ブラウザの既定。`base.css` は消していない）。記事一覧の題名のリンクは下線が無いが、見出しそのものがリンクで、文の中ではない。必須は文字。言語の切り替えは、今の言語が文字のまま（太さも変わる）、ほかの言語がリンク。今いるページの印は §7.22.4 の (c) |
| 1.4.3 コントラスト | 確かめた | `ui-audit` の不足は 0 件（32 回とメニューを開いた形）。色の組は palettes.md §3 |
| 1.4.4 テキストのサイズ変更 | 確かめた（判断が要るもの 2 つ） | 既定の文字 32px で、1280px・375px とも 16 ページで横のはみ出し 0、文字の重なりも無い（トップ・記事・一覧・お問い合わせ・サービスを目で見た）。2 行で切る記事一覧の説明文と前後の記事の題名は、拡大でさらに短く見える（(d)）。積んだ表は列の見出しが画面から消える（(f)）。積まない表は、375px で内容のセルがとても細くなる（(m)） |
| 1.4.10 リフロー | 確かめた（判断が要るもの 2 つ） | 320×256 と 640px で、16 ページとも横のはみ出し 0。素の `Nav` は帯の中で横に流れる（(e)）。積んだ表は (f) |
| 1.4.11 非テキストのコントラスト | 確かめた | キーボードの位置の枠と、その隣の地の比は最小 5.8 : 1（574 の止まり所）。入力欄の枠は §7.15 |
| 1.4.12 テキストの間隔 | 確かめた | 1280px・375px の 16 ページで横のはみ出し 0。切れるのは 1.4.4 と同じ 2 か所の 2 行の切り詰めだけ |
| 1.4.13 ホバー又はフォーカスで表示されるコンテンツ | 該当なし | 出し入れする中身が無い |
| 2.1.1 キーボード | 確かめた | 32 回とも、見えていて操作できる要素は全部 Tab で届いた（止まり所 574、届かない要素 0）。折りたたみは Enter で開き Space で閉じる。メニューのボタンは Enter と Space で開き、Esc で閉じて位置がボタンに戻る |
| 2.1.2 キーボードトラップなし | 確かめた | Tab の通しはどのページも最後まで抜けた |
| 2.2.2・2.3.1 動き・点滅 | 該当なし | `base.css` に `transition`・`animation`・`scroll-behavior` は無い。`reduce` と `no-preference` のどちらでも、動く要素 0、自動の再生 0。減らす対象が無いので、`prefers-reduced-motion` の規則も要らない |
| 2.4.1 ブロックスキップ | 確かめた | 1280px・375px とも、最初の Tab が「本文へ移動」で、画面に出る。Enter のあとの Tab は `main` の中に着く（Chromium で確かめた）。ランドマークもある |
| 2.4.2 ページタイトル | 確かめた（判断が要るもの 1 つ） | どのページにも題名がある。サイトのページの題名はページの題名だけ（(g)） |
| 2.4.4 リンクの目的 | 確かめた（作り手に任される所あり） | ツリーに名前の無いリンク・ボタン・画像は 0。同じ言葉で行き先の違うリンクも無い。代替テキストの空の画像にリンクを付けると、名前の無いリンクになる（エディタは画像を選んだときに代替テキストの入力を促すが、空のままでも公開は止めない。editor-ux.md の「案 2」の「今」） |
| 2.4.6 見出し及びラベル | 確かめた | 見出しとラベルは中身を言う |
| 2.4.7 フォーカスの可視化 | 確かめた | 32 回の止まり所はすべて枠がある（2px、外に 2px 離す。色付きの区画では区画の文字の色）。例外は地図の埋め込みで、位置は枠の中の地図へ移る。メニューの開閉のボタンはブラウザの既定の枠。止まり所の画像を目で見た（トップと記事の 1280px、お問い合わせの 375px、メニューのボタンの 375px） |
| 2.4.11 フォーカスが隠されない（最低限） | 確かめた（テーマの飾りで違反あり） | 既定（ヘッダーは留めない）では、隠れた止まり所は 0。`decor.header="sticky"` は (a) |
| 2.5.3 ラベルを含む名前 | 確かめた | 操作の名前は見えている文字と同じ |
| 2.5.8 ターゲットのサイズ（最低限） | 確かめた | 24px に足りない押し領域は 0（`ui-audit`） |
| 3.1.1 ページの言語 | 日本語が主のサイトで確かめた（英語が主のサイトは (n)） | 日本語のページは `lang="ja"`、英語の訳は `lang="en"`。ブログのページはいつも `ja`（日本語が主のサイトでは合う） |
| 3.1.2 一部分の言語 | 判断が要る | 言語の切り替えのリンクには `lang` がある。文の中の一部分に言語を書く属性が無い。訳のページに主の言語のヘッダーが入るときも `lang` が付かない（(h)） |
| 3.2.3・3.2.4・3.2.6 一貫した表示・識別・ヘルプ | 確かめた | ヘッダーとフッターは共通の部分で、どのページでも同じ順。お問い合わせへのリンクはどのページでも同じ場所 |
| 3.3.1・3.3.3 エラーの特定・提案 | 確かめた（判断が要るもの 1 つ） | 空のまま Enter：送られず、位置は最初の空の欄に留まり、ブラウザの言葉が出る。メールアドレスの形の誤り：メールアドレスの欄で止まる。正しく送ると `sent.html`、URL を 4 つ書くと `error-links.html` へ移り、「戻る」で入力が残る（Chromium）。受け口の誤りのページは、どの欄かを言わない（(i)） |
| 3.3.2 ラベル又は説明 | 確かめた | ラベル・「必須」・補足 |
| 3.3.7・3.3.8 重複入力・認証 | 該当なし | 公開ページに認証も、同じことを 2 度書かせる流れも無い |
| 4.1.2 名前・役割及び値 | 確かめた | ツリーの名前は 0 件も欠けていない。メニューのボタンは `aria-expanded`・`aria-controls`、今いるページは `aria-current="page"` |

### 7.22.3 直したこと

無い。見た範囲では、属性の足し忘れのような小さく直せるものが見つからなかった。§7.22.4 の (a)〜(n) は、どれも見た目や出力の形が変わるもの、または書き手・持ち主の判断が要るものなので、直さずに挙げた。今のままにするもの（(c)、(d) の説明文、(i)）は「推奨で決定」と書き、変えるものは「決めていない」と書いた。→ そのあと、推奨を添えたものを推奨どおりに直した（§7.22.6）。

### 7.22.4 判断が要ること（直していない）

| | 何か | 測ったこと | 推奨（案） |
|---|---|---|---|
| (a) | **テーマの `decor.header="sticky"` で、キーボードの位置がヘッダーの下に隠れる（2.4.11 の違反）。320×256 では画面の大半を覆う（1.4.10）** | 5 ページ（トップ・サービス・ブログ・記事・お問い合わせ）で Tab と Shift+Tab を 60 回ずつ押し、止まった要素が丸ごとヘッダーの下になった回数を数えた（1 ページの止まり所はのべ 113〜116）。メニューの開閉のプラグインを切った形では、狭い幅でメニューが縦に並ぶ。375px ではヘッダーが 323〜375px になり、Shift+Tab で 2〜15 回（記事のページは Tab でも 6 回）隠れた。文字 200% の 1280px ではヘッダーが 645〜749px で、Tab で 8〜20 回、Shift+Tab で 27〜39 回。320×256 ではヘッダーが画面の高さより高く、Tab・Shift+Tab とも 30〜42 回。止まった要素は、ページの中へ移るときの着地の余白（`scroll-padding-top` の 5rem）の所に出るので、それより高いヘッダーの下になる（375px の画像で確かめた）。プラグインを入れた形では、ヘッダーは 61px（375px）・121px（文字 200%）で、丸ごと隠れた回数は 0。320px のトップだけ、ヘッダーが 113px になり、Shift+Tab の 19 回で一部が隠れた（AA では違反でない） | テーマの `breakpoint` 以下では、開閉のボタンがあるヘッダーだけを留める（`.wge-site-header:not(:has(.wge-nav-toggle))` を `position: static` に）。または、狭い幅では留めない。**推奨で決定（2026-12-12）：前の案（開閉のボタンの無いヘッダーは留めない）で直した（§7.22.6）** |
| (b) | スターターの仮の写真の代替テキストが空 | 仮の写真のままでは、公開の前にエディタが止める（patterns.md §4）。写真を差し替えても、代替テキストは書き手が書くまで空のままで、空のままでも公開できる | 差し替えのときに代替テキストを書かせる形を推奨。**決めていない（2026-12-12）：patterns.md §8 の 8（owner-calls-2026-12-12.md §3）と同じ件** |
| (c) | 今いるページの印は地の塗り（主な色）と `aria-current` だけ | 塗りと地の比は 6.38 : 1（palettes.md §3 の標準の組 `primary/background`）。印の付いた項目と付いていない項目で、文字の太さと枠は同じ（計算したスタイルで比べた） | **推奨で決定（2026-12-12）：今のまま。** 明るさの差が大きく、塗りの形も見えるので 1.4.1 に当たらないと見る。印に下線か線を足すかは、見た目を変えるときに考える |
| (d) | 記事一覧の説明文と、前後の記事の題名を 2 行で切る | 100% でも同じ形。文字 200% と 320px では、見える部分がさらに短くなる。読み上げには全文が届く | **推奨で決定（2026-12-12）：説明文は今のまま**（記事を開けば全文がある）。前後の記事の題名は、切らずに折り返すほうがよい。**決めていない（2026-12-12）：見た目が変わる。持ち主に聞く** |
| (e) | 素の `Nav`（`narrow` なし）は、テーマの `breakpoint` 以下で横に流れる帯になり、スクロールバーを隠す | 挿入の一覧のひな形（editor.mjs の `TEMPLATES.Nav`）は `narrow` を書かない。320px・375px・文字 200% で、項目が右に切れて見える。Tab では全部届く | 挿入の一覧の `Nav` の既定を `narrow="list"` にする。またはスクロールバーを隠さない。**推奨で決定（2026-12-12）：両方とも行った（§7.22.6）** |
| (f) | 列の見出しのある表を `narrow="stack"` で積むと、列の見出しが画面から消える | スターターの料金の表がこの形。375px（100%）・320px・文字 200% で、各セルの横に列の名前が出ない（読み上げには残る） | 各セルの前に列の名前を出す（セルに列の名前を持たせる）。**推奨で決定（2026-12-12）：直した（§7.22.6）** |
| (g) | サイトのページの題名（`<title>`）は、ページの題名だけでサイトの名前を含まない | スターターのトップは「トップページ」。ブログのカテゴリーのページは「カテゴリー：… – ブログの名前」 | 「ページの題名 – サイトの名前」にする。**決めていない（2026-12-12）：全ページの題名と検索の見え方が変わる。持ち主に聞く** |
| (h) | 一部分の言語を書けない（3.1.2） | 英語のページの中の日本語のリンクにも `lang` が付かない。英語版のヘッダーは開くと日本語のヘッダーの写しで始まり（i18n.md §12）、「本文へ移動」も日本語のまま。訳のページは、その言語のヘッダー・フッターが公開されていなければ主の言語のものを入れる（i18n.md §5）が、`renderPage` の `<header>`・`<footer>` に `lang` は付かない（コードで読んだ。見本は英語のヘッダーを公開したので、この形は走らせていない） | `Link`・`Text` などに `lang` を足す。主の言語のヘッダーを訳のページに入れるときは、書き出し器が `<header lang="ja">` にする（どちらも JS と PHP の書き出し器と共通テストデータで縛る）。**推奨で決定（2026-12-12）：後ろ（ヘッダー・フッターの言語）を直した（§7.22.6）。前（部品に `lang`）は小さく済まない（スキーマ・エディタの欄・文の中のリンクの編集で属性を保つこと）ので、決めていない。持ち主に聞く** |
| (i) | 受け口の誤りのページは、どの欄の誤りかを言わない | forms.md §5 で決めた形（入力を返すページを作らない）。ふつうの誤りはブラウザが欄ごとに止める | **推奨で決定（2026-12-12）：今のまま**（理由は forms.md §5） |
| (j) | メニューの開閉のボタンは、文字（「メニュー」「閉じる」）と `aria-expanded` の両方が変わる | ツリーでは、開いたときに名前が「閉じる」、状態が「展開」になる。開いていることが 2 通りに伝わる（読み上げソフトでは聞いていない） | 文字を「メニュー」のままにし、`aria-expanded` だけを変える（同梱のプラグインのハッシュも変わる）。**推奨で決定（2026-12-12）：直した（版 1.0.1。§7.22.6）** |
| (k) | 前後の記事・一覧のページ送り・戻るリンクの名前に「‹」「›」が入る | ツリーの名前は「‹ 前の記事 お知らせ その 22」「‹ 古い記事 2 / 3 ページ」など。記号をどう読むかは読み上げソフトで違う（聞いていない） | 記号を `aria-hidden` の箱に入れる。**推奨で決定（2026-12-12）：直した（§7.22.6）** |
| (l) | エディタが最初に作るヘッダー（`partTemplate`）には「本文へ移動」が無い | スターターのヘッダーにはある。ランドマークがあるので 2.4.1 は満たす | 最初のヘッダーにも入れる。**推奨で決定（2026-12-12）：直した（§7.22.6）** |
| (m) | 積まない表（`narrow` なし）の行の見出しは `min-width: 6em` | 挿入の一覧のひな形（`TEMPLATES.Table`）は `narrow` を書かない。記事の表で、375px・文字 200% のとき、行の見出しが幅の半分を超え、内容のセル（「平日 9 時〜18 時」）が 1 文字ずつ折れた。内容は欠けない | 行の見出しの最小の幅を狭い幅では外す。または、表を足すときの既定を `narrow="stack"` にする。**推奨で決定（2026-12-12）：前（狭い幅では最小の幅を外す）で直した（§7.22.6）** |
| (n) | ブログのページの `<html lang>` は、いつも `ja` | ブログの書き出し（`Blog.php` の目次・一覧・カテゴリーとタグのページ、`Api.php` の記事・レイアウトの中の目次と一覧・ブログだけの形のページ）は `renderPage` に `'ja'` を直に渡す。ブログの決まった言葉（「記事の一覧へ」など）も日本語。英語が主のサイト（`WGE_SITE_LANGS=en,ja`）では、英語で書いた記事も `lang="ja"` になり、メニューの開閉のボタンも日本語の言葉になる（コードで読んだ。走らせていない） | サイトの主の言語を渡す。決まった言葉の英語も要る。**推奨で決定（2026-12-12）：直した。先に英語が主のサイトで走らせて食い違いを確かめた（§7.22.6）** |

### 7.22.5 確かめていないこと

- **読み上げソフトと実機**：NVDA・JAWS・VoiceOver・TalkBack では聞いていない。アクセシビリティツリーは Chromium が計算したもので、読み上げソフトの読み方ではない。スマートフォンの実機、ピンチでの拡大、OS の文字の大きさの設定も見ていない（拡大は §7.22.1 の模擬）
- **ブラウザ**：Chromium 1255 だけ。本文へ移動の着地、積んだ表が表として読まれるか（§7.12）、フォームの「戻る」で入力が残るかは、Safari・Firefox では違うことがある
- **見本に無いもの**：データの一覧（`Collection`）と同梱のプラグイン「一覧の絞り込み」、最近の記事のカード、レイアウト（`PostList`・`Aside`）、クラシックテーマの取り込み、Html の箱、YouTube の埋め込み、エディション、既定でないテーマの色と飾り（見出しの飾り・影）、英語が主の言語のサイト、英語のフォームの答えのページ
- **地図の埋め込みの中**：通信を止めたので見ていない
- **見つからないときのページ**：`404.html` を直に開いて見た。Web サーバーが見つからないアドレスに返す形（深いアドレスのまま中身を返す。site.md §11）では見ていない
- **文字の間隔（1.4.12）**：はみ出しと切れを計算で見ただけで、画像は見ていない
- **英語のページのメニューの開閉のボタン**（Menu・Close）：見ていない。ボタンは日本語のページの 375px でだけ通した
- **強制カラー（Windows のハイコントラスト）**：今回は見ていない（§7.18.1 でマーカーだけ見た）
- **依頼の外の AA の基準**：1.2.x（音声・動画。埋め込みの字幕は書き手の側）、1.3.4（画面の向き。固定する CSS は無い）、2.4.5（複数の到達手段）、2.5.1・2.5.2・2.5.4・2.5.7（ジェスチャ・ポインタ・動き・ドラッグ）、3.2.1・3.2.2（フォーカス・入力での変化）、4.1.3（状態メッセージ）は、仕組みが無いか少ないと見ているが、通しては確かめていない

### 7.22.6 直したこと（2026-12-12、推奨で決定）

§7.22.4 で推奨を添えたものを、持ち主の指示（「判断系は一旦お勧めで進めよう」）に沿って推奨どおりに直した。(b) は patterns.md §8 の 8 で決める。(d) の前後の記事の題名と (g) は、主担当の指示で触っていない（(g) は別の作業で入る）。(c)・(d) の説明文・(i) は今のまま。

**変わる出力**（`base.css` は全サイトの `style.css` に入る。次の書き出しで変わる）

| | 何を変えたか | 変わるもの |
|---|---|---|
| (a) | `decor.header="sticky"` の新しい塊 `/* @decor header=sticky @narrow */`：テーマの `breakpoint` 以下では、開閉のボタンの無いヘッダーを留めず（`.wge-site-header:not(:has(.wge-nav-toggle))` を `position: static`）、着地の余白も外す（`html:not(:has(.wge-nav-toggle))` の `scroll-padding-top: auto`）。書き出し器（JS と PHP）は、この形の塊を選んだときだけ `@media` に移す。同梱のプラグイン「メニューの開閉」は、開いたメニューからキーボードの位置がページのほかの所へ移ると閉じる（開いたまま留まったヘッダーが、位置の移った先を覆わないように） | `sticky` を選んだサイトの `style.css`（選んでいないサイトは変わらない）。狭い幅でプラグインの無いヘッダーは、スクロールで上に残らない |
| (e) | 狭い幅の素の `Nav` の帯は、スクロールバーを隠さない（`scrollbar-width: thin`）。エディタの挿入の一覧の `Nav` は `narrow="list"` で入る | 全サイトの `style.css` の 1 行。新しく足す `Nav` |
| (f) | 列の見出しのある表を `narrow="stack"` で積むとき、各セル（`Cell`）の頭に、その列の見出しの文字を `<span class="wge-table-label" aria-hidden="true">` で書く（見出しのセルの文字だけ。改行は空白。見出しの無い列・空の見出しには書かない。行の見出しのセルには書かない。エディタのプレビューには書かない）。広い幅では出さず（`display: none`）、狭い幅で主な色の小さな文字で出す。データの一覧の表（`Data.php`）も同じ。スキーマの `Table` の `render.cellLabels` と `Cell` の `render.label` | その表を持つページの HTML。全サイトの `style.css` に 3 行 |
| (h) | `renderPage` に `headerLang`・`footerLang`（JS と PHP。言語コードでなければ `E_LANG`）。ページの言語と違えば `<header lang="…">`・`<footer lang="…">` と書き、ヘッダー・フッターの中もその言語で書く。サーバーは、訳のページにその言語のヘッダー・フッターが公開されていないとき主の言語を渡す（`Api::partFor`）。プラグインのボタンの言葉も、メニューの祖先の `lang` で決める | 自分の言語のヘッダー・フッターを持たない訳のページの HTML |
| (j) | ボタンの文字は「メニュー」（英語は Menu）のまま、開閉は `aria-expanded` だけ。プラグインの版を 1.0.1 にし、`Plugins::BUNDLED` のハッシュを直した | プラグインを有効にしたサイトに写る `menu.js`（次の書き出しで写し直す）。運営者が前に写した 1.0.0 の写しは、同じオリジンの形では「同梱と中身が違う」として止まる（plugins.md §9.3 の前からの決まり） |
| (k) | ブログの決まったリンクの矢印を `<span aria-hidden="true">‹&nbsp;</span>`・`<span aria-hidden="true">&nbsp;›</span>` にした（記事の上の戻るリンク、前後の記事、一覧のページ送り、記事の一覧へ）。空白は矢印の側に入れ、切れない空白にした（戻るリンクは flex の箱で、矢印と言葉が別の項目になり、ふつうの空白は消えるため） | ブログのページの HTML。リンクの名前から矢印が消える。見た目は同じ |
| (l) | エディタが最初に作るヘッダー（`partTemplate`）の先頭に `<SkipLink>本文へ移動</SkipLink>`。前の形のまま何も書いていないヘッダーも、スターターは「何も書いていない」と見る（`untouchedSources`） | 新しく作るヘッダー |
| (m) | テーマの `breakpoint` 以下で、表の行の見出しの最小の幅（`6em`）を外す | 全サイトの `style.css` の 1 行 |
| (n) | ブログのページ（目次・ページ送りの先・カテゴリーとタグ・記事・レイアウトの箱）の `<html lang>` と決まった言葉を、サイトの主の言語にする（`Blog::withLang`、`Api::blogLang`）。言葉は日本語と英語（日付は `November 20, 2026`、題名の「（2 ページ目）」は ` (page 2)`、「カテゴリー：」は `Category: `）。主の言語が日本語のサイト・ブログだけの形は前のまま | 英語が主のサイトのブログのページ |

**直す前に落ちた試験**

- 共通テストデータ（JS）：15 件。積んだ表のセルの見出し（前からの 1 件と新しい 1 件）、ヘッダー・フッターの言語（新しい 4 件。誤り 2 件を含む）、CSS の正解を比べる 9 件（正解のファイルは 6 つ。全部の飾りのテーマに `header: sticky` を足した）
- サーバー（`test.php`）：13 件。部 32（データの一覧の積んだ表、訳のページのヘッダーとフッターの言語、英語が主のサイトのブログ）と、矢印の書き方の 5 件。`test-taxonomy.php`：4 件
- エディタ：`posts-core.test.mjs`・`starter-core.test.mjs` の 2 件（最初のヘッダーの本文へ移動、前の形を「何も書いていない」と見ること）
- 英語が主のサイトのブログを実際に動かして（使い捨ての単独の形、`WGE_SITE_LANGS=en,ja`）、直す前の作業コピーで `<html lang="ja">`・日本語の決まった言葉・名前の矢印・日本語のボタンを確かめた（13 項目のうち 10 件が落ちた。直したあとは 13 件とも通る）
- 同じ見本の監査を直す前の作業コピーで回すと、プラグインの版 1.0.0 で、ボタンの文字が「閉じる」に変わること・開いたメニューから Tab で出ても閉じないこと・320px でその先が開いたメニューの下になることが落ちた（6 件）

**回した試験**

- 共通テストデータ：JS 811 件、PHP 8.3.36 811 件。無作為テスト（種 7、2 万件）：JS の不変条件の違反 0、JS と PHP の食い違い 0
- サーバー（PHP 8.3.36）：`test.php` 2,089 件、`test-taxonomy.php` 182 件、`test-standalone.php` 1,011 件（`Plugins::BUNDLED` と同梱のファイルの照らし合わせを含む）、`test-plugin-tools.php` 706 件、`test-analytics.php` 112 件、`test-notfound.php` 86 件、`test-design.php` 86 件、`test-operations.php` 240 件
- エディタ：`posts-core`・`starter-core`・`placeholders-core`・`align-core`・`insert-core`・`plugins-core`・`layout-core`・`palette-core` の試験
- 同じ見本の監査（§7.22.1 の道具）を直した作業コピーで回した。`sticky` でプラグインを切った形の「丸ごとヘッダーの下」は 611 回から 0 回。積んだ料金の表は 375px で各セルに「内容」「料金（税込）」が出て、1280px では出ない（どちらも `aria-hidden`）。メニューのボタンは開いても「メニュー」、開いたメニューから Tab で出ると閉じ、`sticky` の 375px・320px でその先は隠れない。英語が主のサイトのブログは `lang="en"`、日本語の決まった言葉 0、名前に矢印 0、ボタンは Menu

**確かめていないこと（この直しの分）**

- 細いスクロールバー（`scrollbar-width: thin`）の見え方：headless の Chromium の画像には出ない。ふつうの Chrome・Safari・Firefox、スマートフォンでは見ていない
- 部品に `lang` を書くこと（(h) の前の半分）：作っていない
- 英語のブログの言葉は担当の訳で、持ち主・英語の読み手は見ていない
- 読み上げソフトと実機（§7.22.5 と同じ）

## 8. まだ決めていないこと

- 構造化データ（JSON-LD）。説明文と OGP は 2026-11-24 に §5 の `head` で入れた → 2026-12-11 に §5.1 で入れた（サイトのトップの `WebSite`、ブログの記事の `BlogPosting` とパンくず）。著者と運営者（`publisher`・`Organization`）は、公開用の名前・ロゴの設定が無いので書いていない（§5.1.3。持ち主の判断を待つ）
- 見出しの大きさのトークン（いまはブラウザの既定のまま）→ 今は `base.css` が見出し 1〜3 に決まった大きさを当てている（トークンは無い）
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（テーマにトークンは無い。2026-12-12 の時点では、見出し 1〜3 の大きさを `base.css` が決まった値で当てている）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- テーマを GUI で変える画面 → 書体（本文と見出し）だけ、2026-12-03 に design.md で入れた。色・余白などはまだ
  - → 色・余白・本文の幅・角の丸み・スマホ表示に切り替える幅も、色・スタイルの画面で変えられる（`theme-core.mjs`。エディションは 2026-12-07 の editions.md §8.5、単独の形は 2026-12-09 の site-settings.md、配色と飾りは palettes.md）。作ってあるので、持ち主の判断を待つ項目ではない（2026-12-12 に owner-calls-2026-12-12.md から外した）
- 箇条書きの部品（W13。2026-11-30 の載せ替えの棚卸し）: 今は Html の箱でだけ `ul`・`li` を書け、無害化でクラスが消えるので、印の形（主な色の点など）を付けられない。部品にするなら `List`・`ListItem`（文の中身だけ）と印の種類の属性。作るかどうかは、載せ替えで Html の箱の箇条書きを見てから決める → 2026-12-03 に §7.16 で `List`・`ListItem` を作った（印は主な色の点か番号。印の形の種類と入れ子はまだ）
- ブレークポイントを 2 段にすること（W17）: 今のサイトは 600px と 900px、WGE はテーマの `breakpoint` 1 つ。今のサイトの写し（読むだけ）と合成の見本を 700px・860px で並べた（2026-11-30）。600〜900px の間の違いは、①メニューが開閉になる幅（今のサイトは 900px 未満）、②表の縦積み（同）、③3 列の格子が今のサイトでは 700px で 2 列（`auto-fit` の最小 240px）、WGE は `breakpoint` を超えると 3 列のまま。`breakpoint` を `56.25rem`（900px）にすれば ①② は同じ幅で切り替わり、違いは ③ の 600〜900px で 2 列の格子が 1 列になることだけになる。この 1 つで近似できると見ている（案）。③ を合わせるなら、2 段目のブレークポイントより、Grid に「最小の幅で自動の列数」（`columns="auto"` など）を足すほうが汎用（まだ作らない）
  - **推奨で決定（2026-12-12、持ち主の指示「判断系は一旦お勧めで進めよう」）：ブレークポイントは 2 段にせず、テーマの `breakpoint` 1 つで近似する。③ を合わせるときは 2 段目ではなく Grid の自動の列数を足す（今の形。Grid の自動の列数はまだ作らない）**
