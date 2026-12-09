# ページのソース形式（v0 試作）

- 状態: 試作。要件定義 R4（可読ソース・双方向。D2）と §3.4（パーサーを JS と PHP の両方に持つ）を確かめるためのもの
- 実装: `packages/source/`
  - `schema.json`: 部品の定義。JS と PHP の両方がこれを読む。部品や属性を足すときはここだけを直す
  - `js/source-format.mjs`、`php/SourceFormat.php`: パーサー、シリアライザー、編集操作
  - `fixtures/*.json`: 両方の実装で同じ結果になることを確かめる共通のテストデータ
  - `differential/`: 無作為に作ったソースと編集を JS と PHP の両方に通し、結果の食い違いを探す
- 対象外（後で作る）: ドラッグ位置からの意図の推定と、ずれの検出（R5）。HTML への書き出しは `rendering.md`

動かし方（`packages/source` で実行する）:

```bash
node js/run-fixtures.mjs
```

```bash
sh php/run-docker.sh php:8.3-apache php:8.5-cli-alpine
```

食い違いの検査は、`node differential/gen.mjs <出力.json> <件数> <乱数の種>` でケースを作り、`php differential/check.php <出力.json>` で照合する。Docker と node が同じ環境にあれば `sh differential/run.sh` で両方を続けて実行できる。

## 1. 例

```html
<Section padding="lg">
  <Stack align="center" gap="md">
    <Heading level="1">ようこそ</Heading>
    <Text>小さなお店の<Strong>公式サイト</Strong>です。</Text>
    <Button href="/contact">お問い合わせ</Button>
  </Stack>
</Section>
```

## 2. 文字と行

- 文字コードは UTF-8。先頭の BOM は読み飛ばす。正規形の出力には付けない
- 改行は `\n` と `\r\n` のどちらも 1 つの改行として数える。単独の `\r` はエラー（`E_LONE_CR`）
- エラーの位置は 1 始まりの行と列で示す。列はコードポイント単位で数える（`𠮷` も絵文字も 1 列）

## 3. 書き方

- 部品は `<名前 属性="値">…</名前>` または `<名前 属性="値" />` と書く。名前は大文字小文字を区別する。`<section>` のような小文字の HTML は使えない（`E_UNKNOWN_COMPONENT`）
- 属性の値は必ず `"` で囲む。値のない属性や、`'` で囲んだ値は書けない（`E_UNQUOTED_ATTRIBUTE`）。`=` の前後に空白は置けない
- 同じ属性を 2 回書けない（`E_DUPLICATE_ATTRIBUTE`）。スキーマにない属性は書けない（`E_UNKNOWN_ATTRIBUTE`）
- 文字参照は `&amp;` `&lt;` `&gt;` `&quot;` `&apos;` と、`&#10進;` `&#x16進;` だけを使える。それ以外の `&` はエラー（`E_BAD_ENTITY`）
- コメント `<!-- … -->` は、ブロックを並べる場所にだけ書ける。文の途中には書けない（`E_COMMENT_IN_INLINE`）

## 4. 部品の種類

| 種類 | 部品 | 中身 |
|---|---|---|
| `container` | Section、Stack、Grid、Table、Row、Nav、Form、List、Quote、Details | ブロックの部品とコメント。空白以外の文字は書けない（`E_TEXT_IN_BLOCK`） |
| `text` | Heading、Text、Button、HeaderCell、Cell、NavLink、SkipLink、Submit、ListItem | 文（文字とインラインの部品） |
| `void` | Image、Embed、Collection、LangSwitch、Field、Divider | なし。必ず `/>` で閉じる（`E_VOID_NOT_SELF_CLOSED`）。Collection は一覧のデータ（data.md §4）、LangSwitch は言語の切り替え（属性なし。i18n.md §4）、Field はフォームの欄（rendering.md §7.15）、Divider は区切り線（属性なし。rendering.md §7.17） |
| `raw` | Html | `</Html>` までの文字をそのまま持つ。中身は解釈しない（R4 の「GUI では中身を編集しない箱」）。スキーマで `trusted` を付けてあり、将来は管理者だけが書けるようにする（§3.4） |
| `inline` | Link、Strong、Em、Small、Color、Mark、Underline | 文。Color は文字の色、Mark はマーカー、Underline は下線（§4.2、rendering.md §7.18） |
| `inline-void` | Br | なし |

- ページの最上位は `container` と同じ規則で、ブロックの部品を並べる
- ブロックの場所にインラインの部品を、文の中にブロックの部品を置くとエラー（`E_NOT_ALLOWED_HERE`）。スキーマの `excludes` に挙げた部品も中に置けない（Link の中の Link、Button の中の Link。文字の飾りは §4.2）
- 中身のない部品は `/>` で閉じてもよい（`<Stack gap="md" />`）

### 4.1 置ける場所の決まり（2026-11-25）

- スキーマの部品に `children`（中に置ける部品の名前）と `parents`（置ける親の名前。ページは `document`）を書ける。どちらも無い部品は、今までどおりブロックの場所ならどこにでも置ける
- 表：`Table` の中には `Row` だけ、`Row` の中には `HeaderCell` と `Cell` だけ。`Row` は `Table` の中だけ、セルは `Row` の中だけに置ける。コメントはどこにでも書ける
- フォーム（2026-12-02。forms.md）：`Form` の中には `Field`・`Submit`・`Text` だけ。`Field` と `Submit` は `Form` の中だけに置ける。`Form` の中に `Form` は置けない（`Form` の `children` に無い。箱（Stack など）も中に置けないので、入れ子にはならない）
- リスト（2026-12-03。rendering.md §7.16）：`List` の中には `ListItem` だけ、`ListItem` は `List` の中だけに置ける。`List` には `parents` が無いので、ページ・区画・並び・格子には置ける。表の行・メニュー・フォームの中には、それぞれの `children` に無いので置けない。項目は `text` なので中身は文だけで、リストの中にリストは置けない（入れ子は v0 では作らない）
- 引用と折りたたみ（2026-12-03。rendering.md §7.17）：`Quote` の中には `Text`・`List`。`Details` の中には `Text`・`List`・`Button`・`Image`・`Embed`・`Table`・`Quote`・`Divider`・`Html` だけ（見出し・箱・フォーム・一覧・`Details` は入らない）。どちらもブロックの場所ならどこにでも置ける（`parents` は無い）。`Divider` にも `parents` は無く、`children` を決めた箱（表・行・メニュー・フォーム・引用）の中には入らない
  - 折りたたみの見出し（HTML の `<summary>`）は部品ではなく、`Details` の必須の属性 `summary` にした。`<summary>` は `<details>` の最初に 1 つだけと決まっているが、`children`・`parents` では数と順番を書けないため。属性なら、必須の属性の決まりだけで「必ず 1 つ、必ず先頭」になる
  - 箇条書き（`List`）も、引用と折りたたみの中に置ける（2026-12-03 の統合で `children` に足した）
- 外れたら `E_NOT_ALLOWED_HERE`（位置は部品の `<`）。編集操作の `insert`・`move` も同じ決まりで断る（足す部品の中の子も確かめる）
- パーサー（JS・PHP）、編集操作、無作為テストの生成器、エディタの挿入の一覧とドラッグの行き先が、同じスキーマの定義を読む

### 4.2 文字の飾りの置き場所と入れ子（2026-12-03）

Color（文字の色）・Mark（マーカー）・Underline（下線）の決まり。どれもスキーマの `excludes` だけで書いていて、パーサーと編集操作は変えていない。

- 置ける所: 種類が `text` の部品の文（Heading・Text・HeaderCell・Cell など）と、その中のインラインの部品（Strong・Em・Small と、ほかの種類の飾り）の中。これから足す `text` の部品も、`excludes` に挙げなければそのまま置ける
- 置けない所
  - 同じ種類の中（`Color`・`Mark`・`Underline` はそれぞれ自分を `excludes` に持つ）。`<Color name="primary">a<Strong><Color name="alert">b</Color></Strong></Color>` のように間に別の部品があっても断る（`excludes` は子孫に受け継がれる）
  - リンクの見た目の部品の中：Link・Button・NavLink・SkipLink・Submit の `excludes` に 3 つを足した。リンクとボタンは自分の色と線で押せるものと分かるようにしているため（rendering.md §7.18.2）
  - 下線の中のリンク（Underline の `excludes` に Link）。線が重なって、どちらか分からなくなるため
- 置けるものの例: 色の中のマーカー、マーカーの中の色、太字の中の色、色の中の太字、色やマーカーの中のリンク
- Color の `name` は必須の `enum`（`primary`・`muted`・`alert`）。ほかの値は `E_INVALID_VALUE`、無ければ `E_MISSING_ATTRIBUTE`。Mark と Underline は属性を持たない
- 確かめたこと: 共通テストデータに、読み取りと正規形 1 件、誤り 16 件（名前なし・テーマの名前でない名前 2 件・同じ種類の入れ子 3 件・リンクとの入れ子 4 件・ボタン・メニューの項目・本文へ移動のリンク・送信ボタン・ブロックの場所・属性）、編集操作 2 件（GUI から付けて変わるのはその行だけ、断るもの 7 通りで何も変わらない）。JS と PHP 8.3.36・8.5.12 で一致

## 5. 属性の値

| 型 | 規則 |
|---|---|
| `space` | `tokens.space` のどれか（`none` `xs` `sm` `md` `lg` `xl` `2xl`） |
| `enum` | `values` のどれか |
| `int` | 先頭に 0 を付けない 10 進数で、`min` 以上 `max` 以下。ツリーには文字列のまま持つ |
| `url` | 空でない。空白と制御文字を含まない。スキーム（`xxx:`）があるなら `urlSchemes` のどれか。`javascript:` などは `E_UNSAFE_URL` |
| `embed` | 空でない。空白・制御文字・`\` を含まない（`E_INVALID_VALUE`。ブラウザは `\` を `/` と読むため）。スキーマの `embedSources` のどれかで始まる。`/` はこのサイトのページの意味で、`//` は断る。このサイトのページは、道（`?` か `#` の前まで）を `/` で分けたどれかが `.`・`..`（`%2e` と書いたもの、`.%2e`・`%2e.`・`%2e%2e` も。大文字小文字を問わない）なら断り、最初のフォルダがスキーマの `embedReserved`（いまは `_wge`。ASCII の大文字小文字を問わない）なら断る（2026-12-10。rendering.md §7.2）。スキーマの `embedRules` に決まりのある接頭辞では、そのあとの残り全体が決まりの形（`rest`。YouTube なら 11 文字の動画 ID と任意の `?start=秒`）でなければならない。外れたら `E_UNSAFE_URL`（2026-11-25。`embedRules` は 2026-12-03、rendering.md §7.17） |
| `ident` | 英小文字で始まり、英小文字・数字と、間の `-` だけ。32 文字まで（`contact`・`kind-2`）。フォームと欄の名前で、送り先のアドレスと HTML の `id` に入る（2026-12-02、forms.md） |
| `choices` | `\|` で区切った選択肢。空・前後の空白・制御文字（改行を含む）は不可、同じものは 1 度だけ。個数（`max`）と 1 つの長さ（`maxLength`、コードポイントで数える）は属性の定義に書く（選択の欄は 30 個・各 100 文字まで。2026-12-02） |
| `string` | 何でもよい |

- 型に合わない値は `E_INVALID_VALUE`。必須の属性がないと `E_MISSING_ATTRIBUTE`

## 6. 文の中の空白

日本語の文を途中で折り返して書いても、変な空白が入らないようにする。

1. 空白（空白、タブ、改行）の並びは、次のように 1 つにまとめる
   - 改行を含み、すぐ前かすぐ後の文字が全角の文字（漢字、かな、全角の記号など）なら、何も残さない
   - それ以外は空白 1 つにする
2. `text` の部品（Heading、Text、Button）の中身は、最初と最後の空白を取り除く。Strong などインラインの部品の中では取り除かない
3. 文字参照で書いた空白（`&#32;` `&#10;` など）も、そのまま書いた空白と同じに扱う。改行を残したいときは `<Br />` を使う
4. 「すぐ前・すぐ後の文字」は同じ文字のかたまりの中だけで見る。部品の境目をまたいでは見ない
5. GUI から渡された文字（§9 の `setInline`）にも同じ規則を当てる。こうしておくと、正規形を読み直しても同じツリーに戻る

```html
<Text>
  日本語の文は
  ここで折り返しても続けて読まれる。
</Text>
```

は「日本語の文はここで折り返しても続けて読まれる。」になる。

## 7. 正規形

GUI で作った部品や、変更した部品は、この形で書き出す。同じツリーなら常に同じ文字列になる（R4 の「出力は決定的」）。

- 字下げは空白 2 つ。改行は `\n`。最上位の部品は 1 行ずつ並べ、最後に改行を 1 つ付ける
- 属性はスキーマに書いた順に並べ、`name="値"` を空白 1 つで区切る
- `container` は子を 1 つずつ行に分ける。子がなければ `<Stack gap="md" />`
- `text` と `inline` は中身を 1 行に書く。中身がなければ `/>` で閉じる
- 文字は `&` `<` `>` を、属性の値はさらに `"` を文字参照にする

## 8. 触っていない部分を変えずに保存する

R4 の「手で書き換えたソースを GUI で開いて保存しても、触っていない部分に差分が出ない」を満たすため、パーサーは各ノードに元のソースの範囲と、直前の空白を持たせる。保存では次のようにする。

- どこも変えていなければ、元のソースをそのまま返す
- 変えていない部品は、元のソースの文字列をそのまま使う（正規形でなくても直さない）
- 属性を変えた部品は、開始タグだけを正規形で書き直す。中身と終了タグは元のまま
- 子を足した・消した・動かした部品は、変えていない子をそれぞれ元の文字列と元の直前の空白で出す。新しく入った子の直前の空白は、隣の子の空白を写して字下げを合わせる
- 文の中身を変えた部品は、中身だけを正規形で書き直す。文の中の Link や Strong を変えた場合も、それを含む Heading・Text・Button の中身を書き直す
- 新しく書く部分の改行は、元のソースで最初に現れた改行（`\n` か `\r\n`）に合わせる

## 9. 編集操作

GUI からの変更は、次の操作だけで行う。操作はスキーマで検査し、違反は `EditError`（コードは §3〜§5 と同じ）にする。

| 操作 | 内容 |
|---|---|
| `setProp(path, name, value)` | 属性を変える。`value` が `null` なら消す（必須の属性は消せない） |
| `insert(parentPath, index, node)` | ページか `container` に子を足す |
| `remove(path)` | ページか `container` から子を消す |
| `move(fromPath, parentPath, index)` | 子を動かす。`parentPath` と `index` は、取り外した後のツリーで数える |
| `setInline(path, children)` | `text` または `inline` の部品の中身を差し替える |
| `setRaw(path, raw)` | Html の中身を差し替える。`</Html>` は含められない |

- `path` は、ページから子の番号（0 始まり）をたどった配列。コメントも子として数える
- 属性の値、Html の中身、コメントに単独の `\r` があれば `E_LONE_CR`。書き出したソースを読み直せなくなるため
- コメントは `-->` を含められず、`-` で終われない（`<!--…--->` は読み直すと末尾の `-` が消える）
- `node` と `children` は §10 のツリーの JSON で渡す

## 10. ツリーの JSON

```json
{ "type": "document", "children": [
  { "type": "Stack", "props": { "gap": "md" }, "children": [
    { "type": "Heading", "props": { "level": "1" }, "children": [ { "type": "text", "value": "ようこそ" } ] },
    { "type": "Image", "props": { "src": "/a.jpg", "alt": "" } },
    { "type": "Html", "raw": "<iframe src=\"…\"></iframe>" },
    { "type": "comment", "value": " メモ " }
  ] }
] }
```

- `void` と `inline-void` には `children` がない。Html は `children` の代わりに `raw` を持つ
- Html の `raw` とコメントの `value` では、`\r\n` を `\n` にして持つ

## 11. エラーの位置

| コード | 位置 |
|---|---|
| `E_UNKNOWN_COMPONENT`、`E_NOT_ALLOWED_HERE`、`E_MISSING_ATTRIBUTE`、`E_VOID_NOT_SELF_CLOSED`、`E_UNCLOSED_TAG`、`E_EOF_IN_TAG`、`E_UNCLOSED_RAW` | 部品の `<` |
| `E_UNKNOWN_ATTRIBUTE`、`E_DUPLICATE_ATTRIBUTE` | 属性名の先頭 |
| `E_UNQUOTED_ATTRIBUTE` | `=` の次の文字。`=` がなければ属性名の次の文字 |
| `E_INVALID_VALUE`、`E_UNSAFE_URL` | 値を囲む最初の `"` |
| `E_MISMATCHED_CLOSE`、`E_UNEXPECTED_CLOSE` | 終了タグの `<` |
| `E_UNCLOSED_COMMENT`、`E_COMMENT_IN_INLINE` | コメントの `<` |
| `E_TEXT_IN_BLOCK` | 空白以外の最初の文字 |
| `E_BAD_ENTITY` | `&` |
| `E_LONE_CR` | `\r` |
| `E_UNEXPECTED_CHAR` | その文字 |

- 最初のエラーで止め、1 件だけ返す
