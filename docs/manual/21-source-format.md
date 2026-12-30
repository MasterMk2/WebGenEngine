# ページのソースの書き方

WGE のページ・記事・共通パーツは、画面で編集したものも「ソース」と呼ぶ短いテキストとして保存されます。この章では、ソースの書き方・部品と属性の一覧・エラーの読み方を説明します。
ソースは、エディタのツールバーの「その他」にある「ソース」（Ctrl+/）で表示して直接編集できます。ページを編集できる人（書き手・編集者・管理者）が使えます。管理メニューの「システム・ツール」の「エクスポート・インポート」（管理者だけ）でダウンロードする zip の中の `.wge` のファイルも、同じ形です。
部品と属性の定義は `packages/source/schema.json` が正です。この章の表は v0.10.0 の `schema.json` から作りました。

## ソースの基本

ソースは HTML に似た形で、部品を `<名前 属性="値">…</名前>` と書きます。次は共通テストデータ（`packages/source/fixtures/parse.json`）の最初の例です。

```html
<Section padding="lg">
  <Stack align="center" gap="md">
    <Heading level="1">ようこそ</Heading>
    <Text>小さなお店の<Strong>公式サイト</Strong>です。</Text>
    <Button href="/contact">お問い合わせ</Button>
  </Stack>
</Section>
```

公開すると、この部品が決まった HTML とクラスに書き出されます（例：`<Stack>` は `<div class="wge-stack …">`、`<Heading level="1">` は `<h1 class="wge-heading">`）。どの部品をどの HTML にするかは `schema.json` の `render` に書いてあります。

書き方の決まり：

- 部品の名前は大文字で始まり、大文字・小文字を区別します。`<section>` のような小文字の HTML のタグはそのままでは使えません。
- 属性の値は必ず `"` で囲みます。値の無い属性、`'` で囲んだ値、`=` の前後の空白は書けません。
- 同じ属性を 2 回書けません。部品に無い属性も書けません。
- 中身の無い部品は `<Stack gap="md" />` のように `/>` で閉じられます。画像のように中身を持たない部品は、必ず `/>` で閉じます。
- 文字参照は `&amp;`・`&lt;`・`&gt;`・`&quot;`・`&apos;` と、`&#10 進数;`・`&#x16 進数;` だけが使えます。文字の `&` は `&amp;` と書きます。
- コメント `<!-- … -->` は、部品を並べる場所にだけ書けます。文の途中には書けません。
- 文字コードは UTF-8 です。先頭の BOM は読み飛ばします。改行は `\n` と `\r\n` のどちらでもかまいませんが、`\r` だけの改行はエラーになります。

## 部品の種類

部品は、中に何を置けるかで 6 種類に分かれます。

| 種類 | 中に置けるもの | 部品 |
|---|---|---|
| 箱（`container`） | ほかの部品とコメント。空白以外の文字は直接書けません | `Section`・`Stack`・`Grid`・`Table`・`Row`・`Nav`・`Form`・`List`・`Quote`・`Details`・`Part`・`Aside` |
| 文（`text`） | 文字と、文の中の部品 | `Heading`・`Text`・`Button`・`HeaderCell`・`Cell`・`NavLink`・`SkipLink`・`Submit`・`ListItem`・`Fill` |
| 中身なし（`void`） | なし。必ず `/>` で閉じます | `Image`・`Embed`・`Divider`・`Collection`・`LangSwitch`・`Field`・`Content`・`PostTitle`・`PostDate`・`PostTerms`・`PostPager`・`ListTitle`・`PostList`・`RecentPosts`・`TermList` |
| そのままの HTML（`raw`） | `</Html>` までの文字をそのまま持ちます | `Html` |
| 文の中の部品（`inline`） | 文字と、文の中の部品 | `Link`・`BlogLink`・`Strong`・`Em`・`Small`・`Color`・`Mark`・`Underline` |
| 文の中の中身なし（`inline-void`） | なし | `Br` |

- ページのいちばん上は、箱と同じく部品を並べる場所です。
- 部品を並べる場所に文の中の部品を置いたり、文の中に箱を置いたりするとエラーです。
- 置ける場所が決まっている部品があります（下の表の「置ける所」）。決まりの無い部品は、部品を並べる場所ならどこにでも置けます。

## 部品と属性の一覧

属性の「型」は、次の節「属性の値の型」を見てください。必須の属性には「必須」と書きました。属性は、正規形（後述）ではこの表の順に並びます。

### 箱と並べ方

| 部品 | 属性 | 置ける所・中身 |
|---|---|---|
| `Section`（セクション） | `padding`（余白）・`background`（`none`・`subtle`・`primary`・`inverse`）・`width`（`narrow`・`normal`・`wide`・`full`） | どこでも |
| `Stack`（グループ） | `direction`（`vertical`・`horizontal`）・`align`（`start`・`center`・`end`・`stretch`）・`justify`（`start`・`center`・`end`・`between`）・`gap`（余白）・`wrap`（`true`・`false`）・`surface`（`none`・`card`・`notice`・`accent`） | どこでも |
| `Grid`（グリッド） | `columns`（整数 1〜6、必須）・`gap`（余白）・`sizes`（`2-1`・`1-2`・`3-1`・`1-3`） | どこでも |
| `Aside`（サイドバー） | `aria-label`（文字） | どこでも |

### 文と画像

| 部品 | 属性 | 置ける所・中身 |
|---|---|---|
| `Heading`（見出し） | `level`（整数 1〜6、必須）・`align`（`start`・`center`・`end`）・`font`（`body`・`heading`）・`slot` | 中身は文 |
| `Text`（文章） | `size`（`sm`・`md`・`lg`・`xl`）・`align`・`tone`（`muted`）・`tracking`（`wide`・`wider`）・`frame`（`outline`）・`font`・`slot` | 中身は文 |
| `Button`（ボタン） | `href`（アドレス、必須）・`variant`（`primary`・`secondary`）・`width`（`full`・`full-narrow`）・`target`（`_blank`）・`slot` | 中身は文。リンク・文字の色・マーカー・下線は置けません |
| `Image`（画像） | `src`（アドレス、必須）・`alt`（文字、必須）・`ratio`（`auto`・`1:1`・`4:3`・`16:9`）・`width`・`height`（整数 1〜20000）・`href`（アドレス）・`target`（`_blank`）・`loading`（`eager`）・`slot` | 中身なし |
| `Embed`（埋め込み） | `src`（埋め込み先、必須）・`title`（文字、必須）・`ratio`（`16:9`・`16:10`・`4:3`・`1:1`・`3:4`） | 中身なし |
| `Divider`（区切り線） | なし | 中身なし |
| `Html` | なし | `</Html>` までをそのまま持ちます（下の「Html の箱」） |

### リスト・表・引用・折りたたみ

| 部品 | 属性 | 置ける所・中身 |
|---|---|---|
| `List`（リスト） | `ordered`（`true` で番号つき） | 中には `ListItem` だけ |
| `ListItem` | なし | `List` の中だけ。中身は文（リストの入れ子はできません） |
| `Table`（表） | `narrow`（`stack`）・`head`（`primary`）・`stripes`（`true`） | 中には `Row` だけ |
| `Row` | なし | `Table` の中だけ。中には `HeaderCell`・`Cell` だけ |
| `HeaderCell` | `scope`（`row`・`col`） | `Row` の中だけ。中身は文 |
| `Cell` | なし | `Row` の中だけ。中身は文 |
| `Quote`（引用） | `source`（文字）・`cite`（アドレス） | 中には `Text`・`List` だけ |
| `Details`（折りたたみ） | `summary`（文字、必須）・`open`（`true`） | 中には `Text`・`List`・`Button`・`Image`・`Embed`・`Table`・`Quote`・`Divider`・`Html` だけ |

### メニュー・データ・言語

| 部品 | 属性 | 置ける所・中身 |
|---|---|---|
| `Nav`（メニュー） | `aria-label`（文字）・`narrow`（`menu`・`list`）・`current`（`auto`） | 中には `NavLink` だけ |
| `NavLink` | `href`（アドレス、必須）・`aria-current`（`page`）・`target`（`_blank`） | `Nav` の中だけ。中身は文 |
| `SkipLink`（本文へ移動のリンク） | なし | 中身は文 |
| `Collection`（データの一覧） | `type`（文字、必須。データの種類の id）・`group`・`level`（整数 2〜5）・`view`（`cards`・`table`・`logos`）・`switch`（`links`・`filter`・`tabs`・`none`）・`titles`（`hidden`）・`frame`（`square`）・`caption`・`narrow`（`stack`）・`head`（`primary`）・`stripes`（`true`）・`target`（`_blank`）・`display`（名前。プラグインの表示の形） | 中身なし |
| `LangSwitch`（言語の切り替え） | `current`（`hidden`） | 中身なし |

### フォーム

| 部品 | 属性 | 置ける所・中身 |
|---|---|---|
| `Form` | `name`（名前、必須）・`aria-label`（文字）・`thanks`（文字。送信を受け付けたあとに開くサイトのページの id） | 中には `Field`・`Submit`・`Text` だけ。`Form` の中に `Form` は置けません |
| `Field`（入力欄） | `type`（`text`・`email`・`tel`・`textarea`・`select`・`checkbox`・`radio`・`checkboxes`・`date`・`number`、必須）・`name`（名前、必須）・`label`（文字、必須）・`required`（`true`）・`autocomplete`（`name`・`family-name`・`given-name`・`organization`・`email`・`tel`・`postal-code`・`address-level1`・`address-level2`・`address-line1`・`address-line2`）・`options`（選択肢）・`hint`（文字）・`min`・`max`・`step`（文字） | `Form` の中だけ。中身なし |
| `Submit`（送信ボタン） | なし | `Form` の中だけ。中身は文 |

### 共通パーツ

| 部品 | 属性 | 置ける所・中身 |
|---|---|---|
| `Part` | `name`（名前、必須） | 中には `Fill` だけ（コメントも書けます）。表・メニュー・フォーム・リスト・引用・折りたたみの中には置けません |
| `Fill` | `slot`（名前、必須）・`src`（アドレス）・`alt`（文字）・`href`（アドレス） | `Part` の中だけ。中身は文。空なら `/>` で閉じます |

`Heading`・`Text`・`Button`・`Image` の属性 `slot` は、共通パーツの定義の中で「ページごとに変える所」（差し込み口）の印です。ページ・記事・ヘッダー・フッターには書けません（後述の「共通パーツの定義」）。

### ブログとレイアウト

| 部品 | 属性 | 置ける所 |
|---|---|---|
| `RecentPosts`（最近の記事） | `view`（`titles`・`rows`・`cards`）・`columns`（整数 2〜3）・`thumb`（`start`・`end`・`top`・`none`）・`count`（整数 1〜20） | どこでも |
| `TermList`（カテゴリー・タグの一覧） | `kind`（`categories`・`tags`、必須） | どこでも |
| `Content`（本文） | なし | 記事・ページ・トップのレイアウトに 1 つ |
| `PostTitle`（記事のタイトル） | なし | 記事のレイアウトに 1 つ |
| `PostDate`（日付）・`PostPager`（前後の記事） | なし | 記事のレイアウト |
| `PostTerms`（記事のカテゴリー・タグ） | `kind`（`categories`・`tags`、必須） | 記事のレイアウト |
| `ListTitle`（一覧の見出し） | なし | 記事一覧のレイアウト |
| `PostList`（記事一覧） | `view`（`rows`・`cards`）・`columns`（整数 2〜3）・`thumb` | 記事一覧のレイアウトに 1 つ |

`Content` から `PostList` までは「レイアウト」（記事・記事一覧・ページ・トップの枠）の中だけで使える部品です。ふつうのページに書くと、保存のときに断られます。

### 文の中の部品

| 部品 | 属性 | 決まり |
|---|---|---|
| `Strong`（太字）・`Em`（強調）・`Small`（小さい文字） | なし | |
| `Link`（リンク） | `href`（アドレス、必須）・`target`（`_blank`） | 中にリンク・文字の色・マーカー・下線は置けません |
| `BlogLink`（ブログへのリンク） | `to`（`index`・`feed`） | `Link` と同じ |
| `Color`（文字の色） | `name`（`primary`・`muted`・`alert`、必須） | 中に `Color` は置けません |
| `Mark`（マーカー） | なし | 中に `Mark` は置けません |
| `Underline`（下線） | なし | 中に下線・リンクは置けません |
| `Br`（改行） | なし | `<Br />` と書きます |

## 属性の値の型

| 型 | 書ける値 |
|---|---|
| 余白（`space`） | `none`・`xs`・`sm`・`md`・`lg`・`xl`・`2xl` のどれか |
| 選択（`enum`） | 上の表に挙げた値のどれか |
| 整数（`int`） | 先頭に 0 を付けない 10 進数で、表の範囲の中 |
| アドレス（`url`） | 空でなく、空白と制御文字を含まないもの。`http:`・`https:`・`mailto:`・`tel:` のほかのスキーム（`javascript:` など）は書けません。`/contact` のようなサイトの中のアドレスや `#` で始まるアドレスは書けます |
| 埋め込み先（`embed`） | `https://www.google.com/maps/embed?`・`https://maps.google.com/maps?`・`https://www.youtube-nocookie.com/embed/`、または `/` で始まるこのサイトのページ。YouTube は 11 文字の動画 ID と、任意の `?start=秒` だけ |
| 名前（`ident`） | 英小文字で始まり、英小文字・数字と、間の `-` だけ。32 文字まで（例：`contact`・`kind-2`） |
| 選択肢（`choices`） | `\|` で区切った選択肢。空・前後の空白・改行は不可、同じものは 1 度だけ |
| 文字（`string`） | 何でも |

## 文の中の強調・リンク・改行

文（`Text`・`Heading` など）の中では、文字と文の中の部品を混ぜて書きます。共通テストデータの例です。

```html
<Text align="center">詳しくは<Link href="https://example.com/about"><Em>こちら</Em></Link><Br />電話: <Link href="tel:0312345678">03-1234-5678</Link></Text>
```

- 文字の色・マーカー・下線は、太字の中や互いの中に置けます（例：色の中のマーカー）。同じ種類を入れ子にはできません。
- リンク・ボタン・メニューの項目・本文へ移動のリンク・送信ボタンの中には、文字の色・マーカー・下線を置けません。
- 文の中の空白・タブ・改行の並びは 1 つにまとめます。改行の前か後ろが全角の文字なら、何も残しません。そのため、日本語の文は途中で折り返して書いてもつながって読まれます。
- 見出し・文章などの中身の最初と最後の空白は取り除きます。改行を残したいときは `<Br />` を使います。

```html
<Text>
  日本語の文は
  ここで折り返しても続けて読まれる。
</Text>
```

は「日本語の文はここで折り返しても続けて読まれる。」になります。

## Html の箱

`<Html>…</Html>` の中身はソースとしては解釈せず、そのまま持ちます。中身に `</Html>` は書けません。エディタのプレビューでは、Html の中身を実行しません。

- 公開するときは、決まった要素と属性だけを残して無害化します（スクリプトなどは書き出されません）。
- サーバーの設定（`settings.php` の `rawHtml`）で許し、公開サイトが編集画面と別のアドレスにあるときだけ、管理者がその Html を選んだときの設定の欄の「書いたとおりに公開することを許可…」で許可した内容を、書いたとおりに公開できます。内容を変えると許可が解除され、無害化に戻ります。設定は [23-settings-php.md](23-settings-php.md) を見てください。

## 正規形と、触っていない部分の扱い

画面で作った部品や、画面で変えた部品は、決まった形（正規形）で書き出されます。

- 字下げは空白 2 つ、改行は `\n`。ページのいちばん上の部品は 1 行ずつ並べ、最後に改行を 1 つ付けます。
- 属性は `schema.json` の順に並べ、空白 1 つで区切ります。
- 箱の中の部品は 1 つずつ行に分けます。文と文の中の部品は 1 行に書きます。中身が無ければ `/>` で閉じます。

次は共通テストデータの例です。上のように書いたソースの正規形は、下になります。

```html
<Stack
    gap="md"   align="center">
<Heading level="2"
>見出し</Heading  >
      <Text size="sm">
        説明
      </Text></Stack>
```

```html
<Stack align="center" gap="md">
  <Heading level="2">見出し</Heading>
  <Text size="sm">説明</Text>
</Stack>
```

ただし、手で書いたソースを画面で開いて保存しても、触っていない部分は書き換えません。

- どこも変えていなければ、元のソースのまま保存します。
- 属性を変えた部品は開始タグだけ、文を変えた部品はその中身だけを書き直します。
- 部品を追加したときは、隣の部品の字下げに合わせます。字下げは、そのファイルでいちばん多く使われている幅（タブなら 1 つ）に合わせます。
- 新しく書く部分の改行は、元のソースで最初に現れた改行（`\n` か `\r\n`）に合わせます。

## 上限

1 つのソースには上限があります（`schema.json` の `limits`）。共通パーツを展開したあとのページにも、同じ上限がかかります。

| 上限 | 値 |
|---|---|
| 大きさ（UTF-8 のバイト数） | 2,000,000 バイト |
| 部品とコメントの数 | 20,000 個 |
| 入れ子の深さ | 64 段（ページの直下の部品が 1 段目。文の中の部品も 1 段と数えます） |

## エラーの読み方

ソースに誤りがあると、エディタは最初の 1 か所だけを、行と列（1 から数えます。列は文字の数で、絵文字も 1 列）と一緒に表示します。例えばソースの画面で誤りのあるまま編集すると、次のように表示され、プレビューは最後に正しく読めた内容のままになります。

> `ソースのエラー（1 行 9 列: & は &amp; と書いてください）。プレビューは最後に正しく読めた内容のままです`

ソースにエラーがあるあいだは、公開・予約・承認の依頼ができません（「ソースにエラーがあります。修正してから公開してください」など）。

エラーにはそれぞれコード（`E_` で始まる名前）があります。画面にはコードは出ず、文だけが出ます。コードは試験や共通テストデータで使います。

| コード | 主な原因と画面の文 | 位置 | 例（共通テストデータから） |
|---|---|---|---|
| `E_UNKNOWN_COMPONENT` | 無い部品。「`<section> という部品はありません（HTML のタグはそのままでは使えません。部品の名前は大文字で始まります）`」 | 部品の `<` | `<section>` |
| `E_UNKNOWN_ATTRIBUTE` | 部品に無い属性。「`<Stack> に gapp という属性はありません`」 | 属性の名前 | `<Stack gapp="md" />` |
| `E_DUPLICATE_ATTRIBUTE` | 同じ属性を 2 回。「gap が 2 回書かれています」 | 属性の名前 | `<Stack gap="md" gap="lg" />` |
| `E_UNQUOTED_ATTRIBUTE` | 値を `"` で囲んでいない。「`値は " で囲んでください`」 | `=` の次の文字 | `<Stack gap=md />` |
| `E_UNEXPECTED_CHAR` | タグの書き方の誤り（属性のあいだの空白が無いなど）。「タグの書き方が正しくありません」 | その文字 | `<Stack gap="md"align="center" />` |
| `E_INVALID_VALUE` | 型に合わない値。「gap には none / xs / sm / md / lg / xl / 2xl のどれかを指定してください」 | 値の最初の `"` | `<Stack gap="13px" />` |
| `E_UNSAFE_URL` | 使えないアドレス。「href に javascript: は使えません」 | 値の最初の `"` | `<Button href="javascript:alert(1)">x</Button>` |
| `E_MISSING_ATTRIBUTE` | 必須の属性が無い。「`<Embed> には title が必要です`」 | 部品の `<` | `<Embed src="/map/viewer.html" />` |
| `E_VOID_NOT_SELF_CLOSED` | 中身なしの部品を `/>` で閉じていない | 部品の `<` | `<Embed src="/map/viewer.html" title="t"></Embed>` |
| `E_NOT_ALLOWED_HERE` | 置けない場所。「`<Divider> は <Row> の中には置けません`」 | 部品の `<` | 表の行の中の `<Divider />` |
| `E_TEXT_IN_BLOCK` | 箱に直接書いた文字。「文字は Text などの部品の中に書いてください」 | 最初の文字 | `<Quote>引用</Quote>` |
| `E_MISMATCHED_CLOSE` | 閉じるタグが合わない。「`</Text> が来るはずの場所に </Stack> があります`」 | 閉じるタグの `<` | `<Text>a</Stack>` |
| `E_UNEXPECTED_CLOSE` | 開いていない部品を閉じた。「`対応する <Stack> がありません`」 | 閉じるタグの `<` | `<Stack />` の後の `</Stack>` |
| `E_UNCLOSED_TAG` | 閉じていない部品。「`<Stack> が閉じられていません`」 | 部品の `<` | `<Section>` の中の閉じない `<Stack>` |
| `E_EOF_IN_TAG` | タグの途中でソースが終わった | 部品の `<` | `<Stack gap="md"` |
| `E_BAD_ENTITY` | 使えない文字参照。「`& は &amp; と書いてください`」 | `&` | `<Text>A & B</Text>` |
| `E_LONE_CR` | `\r` だけの改行。「`改行は \n か \r\n で書いてください`」 | その `\r` | `<Stack>`・`\r`・`</Stack>` と続くソース |
| `E_COMMENT_IN_INLINE` | 文の途中のコメント。「文の途中にはコメントを書けません」 | コメントの `<` | `<Text>a<!-- x --></Text>` |
| `E_UNCLOSED_COMMENT` | 閉じていないコメント | コメントの `<` | `<!-- x` |
| `E_UNCLOSED_RAW` | `</Html>` が無い | 部品の `<` | `<Html><b>x</b>` |
| `E_TOO_LARGE`・`E_TOO_MANY`・`E_TOO_DEEP` | 上限を超えた。「部品が多すぎます。コメントを含めて 20,000 個までにしてください」など | 超えた所 | |

> **ヒント**：`E_LONE_CR` は、改行が `\r` だけのファイルを貼り付けたときなどに出ます。テキストエディタで改行を LF（`\n`）か CRLF（`\r\n`）にして保存し直します。

## 共通パーツの定義

共通パーツ（ページに置ける、名前の付いた部品の組み合わせ）は、ページの側に参照を、定義の側に差し込み口を書きます。次は共通テストデータの例です。上の `Grid` がページの側、下の 4 行が定義の差し込み口の書き方です（書き方を見せるために 1 つにまとめた例で、実際のページと定義は別のソースです）。

```html
<Grid columns="2">
  <Part name="staff-card">
    <!-- 山田 -->
    <Fill slot="photo" src="../media/1a2b3c4d5e6f7a8b.jpg" alt="山田の写真" />
    <Fill slot="name"><Strong>山田</Strong> 花子</Fill>
    <Fill slot="link" href="/staff/yamada" />
  </Part>
  <Part name="staff-card" />
</Grid>
<Heading level="3" slot="name">お名前</Heading>
<Text slot="role">役割</Text>
<Button href="/x" slot="link">詳しく</Button>
<Image src="sample/photo.svg" alt="" slot="photo" />
```

- 公開のときに、`Part` の所へ定義をコピーし、`Fill` の内容を同じ名前の差し込み口に当てます。公開した HTML に `Part` の跡は残りません。
- `Fill` が無い差し込み口は、定義のまま表示されます（2 つ目の `Part`）。
- `Fill` の `src`・`alt` は画像の差し込み口、`href` はボタンと画像の差し込み口にだけ使えます。中身の文は見出し・文章・ボタンの差し込み口に入ります。
- 定義の決まり（保存と公開のときに確認します）：部品が 1 つ以上あること、同じ `slot` の名前を 2 回使わないこと、中に `Part`・フォーム（`Form`・`Field`・`Submit`）・見出し 1 を置かないこと。`Html` は置けますが、いつも無害化して書き出します。
- 誤りの文の例：「共通パーツ「staff-card」がありません。名前を確認してください」「共通パーツの中にフォームは置けません」「共通パーツに見出し 1 は置けません。見出し 2〜6 を使ってください」。

プラグインで共通パーツを配る方法は [22-plugin-development.md](22-plugin-development.md)、画面での作り方は [07-design.md](07-design.md) を見てください。

## 詳しい決まり

この章に書いていない細かい決まり（編集操作、ツリーの JSON、エラーの位置の数え方、レイアウトの展開）は、設計書 [source-format.md](../design/source-format.md) にあります。部品ごとの HTML とクラスは [rendering.md](../design/rendering.md) にあります。
