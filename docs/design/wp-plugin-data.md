# WordPress の主要プラグインのデータの移し方（Contact Form 7・ACF）v0

- 状態: 設計だけ。コードは変えていない。試作もしていない（§8）
- 範囲: classic-theme-import.md §7 の **D2**（Contact Form 7 → WGE のフォーム）と **D3**（ACF → データの種類）。Yoast（D1）と分けた WXR の対応表（D0）は wp-import.md §12 で入っている
- 元にした要件: 要件 §1 の 3（主要プラグインのデータ：カスタムフィールド・フォーム定義）、§4 の表（主要プラグインのデータ移行は必須。お問い合わせフォームは初期版）、§3.5（変換できなかった箇所は必ず一覧で報告）、R2・R6
- 元にした決定
  - classic-theme-import.md §1.5（持ち主の決定 §8.2 の 6）：Contact Form 7 と ACF は、移行用プラグインの書き出し（`plugins/cf7.json`・`plugins/acf.json`）だけで扱う。WGE は PHP の直列化を読まない
  - 同 §1.4.2（§8.2 の 4）：書き出しは WordPress の標準と同じく個人情報も入れる。Contact Form 7 の通知の宛先・差出人も入る。WGE はメールアドレスを取り込まない
  - rules.md（フォームのルール。ルールは宛先を持たない・送った人への控えは作らない §3.2）、mail.md §4（通知は 1 時間 10 通、既定は中身を載せない）、forms.md（欄の種類・公開の決まり）、data.md（データの種類の宣言・1 件）、wp-import.md（下書きだけ・報告・2 回入れても重ならない）
- 関係する実装: `packages/editor/wp-export-core.mjs`（P0。書き出しの形と検査）、見本 `packages/source/fixtures/wp-export/plugins/`、移行用プラグイン（PR #138、ブランチ `feat/wp-exporter-20261211`）の `class-wge-exporter-plugins.php`・`class-wge-exporter-content.php`
- 画面の言葉は wording.md に合わせる（インポート・事前チェック・データの種類・入力形式・作成・追加）

## 0. 要点

1. **フォームの変換はブラウザで 1 回だけ行う。** Contact Form 7 のタグを読むのは JS の核（`cf7-core.mjs`）だけにする。核は WGE の `Form` のソースを作り、サーバーはそのソースをパーサーで確かめて、本文のショートコードの場所に置く。サーバーは Contact Form 7 の書き方を読まない（§2.1）
2. **欄の種類は、WGE にある 6 種類に寄せる。** ラジオは選択、数・日付・URL は 1 行、複数のチェックは選択肢ごとのチェックにする。ファイル・クイズ・CAPTCHA は移さない。どれも報告する（§2.2〜§2.4。判断 1）
3. **宛先は勝手に写さない。** 決まったアドレスだけを候補として画面に出し、管理者がチェックしたものを通知の宛先に追加する。送った人の入力で決まる宛先は、候補にも出さない。WGE にはルールの宛先も控えのメールも無いので、閲覧者が WGE に任意のアドレスへ送らせる道はできない（§2.6。判断 2）
4. **件名と本文の欄は、フォームごとのルールにする。** 件名に送信内容は入らないので、固定の文だけを残す。控えのメール（mail_2）・フォームごとのメッセージは移さず、報告する（§2.6・§2.7。判断 3・4）
5. **ACF の芯の食い違い**：ACF は「投稿に付く項目」、WGE のデータの種類は「独立の一覧」。そこで、独自の投稿タイプ（CPT）に付くグループはデータの種類にし、CPT の件をデータの 1 件の下書きにする。記事・固定ページに付く値は、データの種類にはしない（§3.1。判断 7・8）
6. **ACF の値は WXR の postmeta にしか無い。** チェックボックス・複数選択・関連・リンクなどは PHP の直列化で入っている。決定（直列化を読まない）を守るため、移行用プラグインに値を JSON で書かせる案を推奨する（§3.3。判断 6）
7. **データの種類の入力形式は 7 つだけ**（文字・複数行・選択肢・画像・URL・整数・参照）。真偽・日付・複数選択・入れ子は近い形式に寄せるか、移さない（§3.4。判断 9・10）
8. **作るものは下書き。** ページ・記事・データの件は下書き。データの種類の宣言（`types.json`）には下書きが無いので、事前チェックで中身を見せてから保存する（§4）
9. **実装は 7 本に分ける**：W4（プラグインの追加）・D2a・D2b・D3a・D3b と、画面の D2c・D3c（E3a のあと）。手元の Docker の WordPress で通しの試験をする（§6）

## 1. 前提

### 1.1 書き出しに入るもの

移行用プラグイン（PR #138。2026-12-11 の版を読んだ）は次を書く。

| ファイル | 中身 | 作り方 |
|---|---|---|
| `plugins/cf7.json` | フォームごとに `id`・`title`・`slug`・`locale`・`hash`・`shortcode`・`properties` | `WPCF7_ContactForm::find()` の各フォームの `get_properties()`。直列化を解いた JSON |
| `plugins/acf.json` | `groups`（フィールドグループ。`fields` に入れ子のフィールド）・`postTypes`・`taxonomies` | `acf_get_field_groups()`・`acf_get_fields()` を `acf_prepare_field_group_for_export()` で ACF の書き出しと同じ形に。ACF で作った投稿タイプとタクソノミー（6.1 から） |
| `content/wxr-*.xml` | 記事・ページ・**CPT の件**・添付ファイルと、その postmeta | `export_wp( array( 'content' => 'all' ) )`。投稿タイプは `get_post_types( array( 'can_export' => true ) )` で選ぶ |

- `get_properties()` の鍵は `form`・`mail`・`mail_2`・`messages`・`additional_settings`。Brevo の連携が有効なときだけ `sendinblue` が足される（中身は一覧の番号などで、秘密は無い）。reCAPTCHA・Turnstile・Brevo・Stripe の鍵は、オプション `wpcf7` に入り、プロパティには入らない（出典 §8.3 の C1・C7）。プラグインはオプション `wpcf7` を書き出さない。PR #138 のレビューでも、Contact Form 7 はメールの設定、ACF はフィールドグループだけで、秘密は写さないことが確かめられている
- **ACF の値は acf.json に入らない。** 値は WXR の postmeta だけにある（鍵はフィールドの名前、`_名前` にフィールドキー）。WordPress の書き出しは `_edit_lock` だけを外し、値は DB の文字列のまま CDATA で書く。配列の値は直列化（`a:2:{…}`）のまま入る（A2・W1）
- ACF のオプションページの値は `wp_options`（`options_名前`）にあり、WXR にも書き出しにも入らない（A5）
- Flamingo に保存された問い合わせは、書き出しに入らない。Contact Form 7 の本体は送信内容を保存しない（C9）
- P0 の検査（`wp-export-core.mjs`）は、外側（版・一覧・id・名前）だけを厳密に見る。`properties` と ACF のフィールドの中は、上限つきの JSON として通す。`hash` の形も見ていない。だから D2・D3 の核は、中身をもう一度、信頼しない入力として読む（§5）

### 1.2 WGE の受け皿の縛り

| 受け皿 | 縛り | 出典 |
|---|---|---|
| フォームの部品 | `Form` の中は `Field`・`Submit`・`Text` だけ。欄の種類は `text`・`email`・`tel`・`textarea`・`select`・`checkbox`（1 つのチェック）の 6 つ。欄ごとの文字数の上限は種類で決まる（200・254・30・4,000）。選択肢は 30 個・各 100 文字、`|` は使えない。名前は `ident`（英小文字で始まる 32 文字まで） | schema.json、source-format.md §4・§5 |
| フォームを置ける所 | ページ・記事の本文。共通パーツ（ヘッダー・フッター・サイドバー）は公開で断る（`form-in-part`）。レイアウトには置けない（`template-form`） | forms.md §2、source-format.md §14 |
| 公開の決まり | 1 ページに 5 つまで、欄は 30 個まで、名前の重なり、見出しが空、選択肢が無い、欄の上限の合計が 10,000 文字を超える（複数行 3 つで超える） | forms.md §2 |
| 通知 | サイトで 1 つの設定（オン・宛先 1〜5 件・中身を載せるか）。差出人は運営者の `mailFrom`。件名は固定の文だけ。`Reply-To` は最初のメールの欄から作る（中身を載せるときだけ） | mail.md §3・§4 |
| ルール | 20 個まで。宛先を持たない。件名は 1〜60 文字の固定の文。本文に載せる欄を選べる。送った人への控えは作らない | rules.md §2・§3.2 |
| 受信と答えのページ | 答えのページはサイト共通の固定の文（`_wge/forms/sent.html` など）。ファイルの添付は断る | forms.md §5・§12 |
| データの種類 | サイトの形（ページのあるサイト）のときだけ。20 種類まで、1 種類 30 項目まで。id は英小文字と数字の 16 文字、項目の名前は英小文字・数字・`_` の 32 文字。入力形式は `text`（500 字まで）・`longtext`（5,000 字まで）・`choice`（50 個・各 40 字）・`image`（WGE のメディアにある画像だけ）・`url`・`int`（整数）・`ref`（同じ宣言の別の種類の 1 件）。題名の項目（`text`）が要る | data.md §2・§9.1 |
| データの 1 件 | 独立のページ（`data-<種類>-<名前>`）。下書き・公開・版がある。記事やページには付かない。ページの `Collection` で一覧になる | data.md §3・§4 |
| 宣言の書き方 | `POST /api/types`（管理者。`expectedHash`・`dryRun`）。形の違う `types.json` は配信を止める（503）ので、直接ファイルを書かない | site-settings.md §3・§4 |

### 1.3 調べ方

- Contact Form 7 は、公式のソース（GitHub の `rocklobster-in/contact-form-7`、既定のブランチ `trunk`、6.2.6）を読んだ。公式の文書（contactform7.com）は 403 で読めず、検索の抜粋だけを見た。抜粋だけのことは「抜粋」と書く
- ACF は、公式のソース（`AdvancedCustomFields/acf` の `master`、6.8.13）と公式の文書を読んだ。PRO の種類（repeater・flexible_content・gallery・clone）は公式のリポジトリに無いので、WordPress.org の派生 Secure Custom Fields で確かめた。ACF PRO そのものでは確かめていない
- どちらも、読んだのは 2026-12-11 の版。移行元のサイトの版では違いうる。ソースは調査の担当が Web の取得で読んだもの（要約を通した所がある）。出典の一覧は §8.3

## 2. D2 Contact Form 7 → WGE のフォーム

### 2.1 流れ（どこで何を変換するか）

```
zip（ブラウザ）── checkExport ── plugins/cf7.json
   │
   ├─ cf7-core.mjs（ブラウザ。DOM なし）
   │    フォームごとに：Form のソース・報告・ルールの案・宛先の候補
   │    （宛先と本文の設定はブラウザの中だけ。サーバーへ送らない）
   │
   ├─ POST /api/import（WXR のファイルごと）に forms: [{id, hash, title, name, source}]
   │    サーバー：source をパーサーで確かめる → 本文のショートコード・ブロックの場所に置く
   │    → 下書き。報告に「置いた所」「置けなかった所」
   │
   └─ インポートのあと（管理者がチェックしたものだけ）
        POST /api/rules（ルールの案） ・ POST /api/inquiries/notify（宛先の追加）
```

- Contact Form 7 の書き方を読むのは `cf7-core.mjs` だけ。PHP に同じ読み手を作らない（JS と PHP の食い違いが起きない）。名前の付け方は今の `forms-core.mjs`（`fieldNameBase`・`nameAmong`）を使う
- サーバーが受けるのは WGE のソースだけ。サーバーは今のパーサーと公開の決まりで確かめる（§5）。送り手は管理者の画面だが、要求は書き換えられるので、サーバーの検査を守りにする
- 宛先・差出人・本文の設定は、管理者がチェックしたもののほかはサーバーに送らない。インポートの記録（`wp_imports`）にもメールアドレスが残らない
- 採らなかった案：T5（`POST /api/import/blocks`）と同じく、サーバーの PHP が cf7.json を変換する。変換は 1 か所になるが、名前の付け方が JS にしか無く、宛先もサーバーを通ることになる
- コマンドライン（`--import-wxr`）は D2 を受けない（v1）。画面だけ

### 2.2 フォームのタグの当て方

タグの一般の形は `[種類 名前 オプション… "値"…]`。種類の後ろの `*` で必須（`radio` は `*` が無く、いつも必須として検査される）。`[textarea x]既定の文[/textarea]` のように囲む形もある。`[[x]]` は文字（C1）。

| Contact Form 7 | WGE | 報告 |
|---|---|---|
| `text` | `Field type="text"`（`*` なら `required="true"`） | — |
| `email` | `email` | — |
| `tel` | `tel` | — |
| `textarea` | `textarea` | — |
| `url` | `text` | 「アドレスの形を確かめなくなります」 |
| `number`・`range` | `text` | 「数の欄ではなくなります（最小・最大は効きません）」 |
| `date` | `text`（補足に「例：2026-12-11」） | 「日付の入力欄ではなくなります」 |
| `select` | `select`（選択肢は `|` の左側） | `multiple` は「1 つだけ選べる形になります」。`first_as_label` は最初の値を外す（見出しの役なので）。`include_blank` は WGE の「選んでください」と同じなので報告しない |
| `radio` | `select`（判断 1 の A） | 「ラジオボタンは選択（プルダウン）になります」 |
| `checkbox`（選択肢 1 つ） | `checkbox`（見出しは選択肢の文） | — |
| `checkbox`（選択肢 2 つ以上） | 選択肢ごとの `checkbox`（名前は `<名前>-1`…。判断 1 の A）。`exclusive` は `select` | 「選択肢ごとのチェックに分けました」。欄が 30 個を超えるなら `select` にして「1 つだけ選べる形になります」 |
| `acceptance` | `checkbox required="true"`（`optional` なら必須にしない）。見出しは囲んだ文。文にリンクがあれば、欄の直前に `Text`（リンクつき）を置く | `invert` は「意味が逆の同意の欄でした」 |
| `submit` | `Submit`（値の文。無ければ「送信」） | 2 つ目からは外す |
| `file` | 外す | 「ファイルの添付は受け付けられません」。必須だったら、目立つ注意にする |
| `quiz`・`captchac`・`captchar`・`turnstile`・reCAPTCHA | 外す | 「迷惑投稿の対策は WebGenEngine のもの（隠し欄・件数の上限）に替わります」（forms.md §4） |
| `hidden` | 外す | 「隠し欄（値 …）は移せません」 |
| `count`・`response`・`reflection`・`output` | 外す | 報告しない（表示のためのもの） |
| `stripe` | 外す | 「支払いの欄は移せません」 |
| 知らないタグ（第三者のプラグイン） | 外す。囲む形（`[group …]…[/group]` など）は中身を残す | タグの名前。`group` は「条件つきの表示は移せません。すべての欄がいつも表示されます」 |

オプション:

- `autocomplete:` は、WGE の 11 個（`name`・`email`・`tel`・`postal-code` など）に当たるものだけ写す
- `placeholder` は、見出しがあれば補足（`hint`）に、無ければ見出しにする
- `default:`・`class:`・`id:`・`size`・`maxlength:`・`minlength:` は写さない。文字数の上限は WGE の種類ごとの値になる（1 行 200 字。Contact Form 7 の既定は 400 字）。`maxlength:` が 200 を超えて書かれていたら、「1 行の欄は 200 文字までになります」と報告する
- パイプ（`"左|右"`）: ブラウザに出るのは左（HTML の値も左）、右はメールに入る値（C1）。WGE の選択肢は左だけにする。右（宛先の振り分けのメールアドレスなど）は公開ページに出さない
- 選択肢は前後の空白を除き、制御文字を外し、同じものは 1 度にする。30 個を超える、100 文字を超えるものがあるときは `text` にして報告する

### 2.3 見出し・文・名前の決め方

**見出し**（`label`。空は公開で断られる）は、次の順で最初に決まったもの。

1. タグを囲む `<label>` の中の文（タグを除く）
2. 同じ段落（`<p>`・空行・`<br>` の区切り）の、タグの前の文
3. `placeholder`
4. 名前（報告「見出しが見つからないため、名前を見出しにしました」）

- 見出しの末尾の「（必須）」「(必須)」「(required)」「*」は、必須の欄なら外す（WGE が「必須」を出すため）。「（任意）」はそのまま
- 200 文字で切る

**フォームの中の文**：見出しに使わなかった文は、段落ごとに `Text` にする。`<a href>` は `Link` にする（スキーマの `url` に合うものだけ。合わなければ文字だけ）。ほかの書式は外す。HTML は信頼しない入力として、核の中の小さな読み手で文字だけを取り出す（HTML として描かない）。

**名前**

- 欄：Contact Form 7 の名前（`your-name`）を `ident` に直す。英大文字は小文字、`_`・`.`・`:` は `-`、ほかの文字は除き、英字で始まらなければ `f-` を前に付け、32 文字で切る。空になれば `forms-core.mjs` の決め方（見出し・自動入力の種類・欄の種類・番号）。重なれば `-2`…
- フォーム：Contact Form 7 の `slug`（`contact-form-1`）を同じく直す。空なら `contact`
- 名前の対応（Contact Form 7 の名前 → WGE の名前）を核が持ち、メール本文のタグの解決に使う（§2.6）
- サイトの中の重なりはサーバーが直す（§2.5）。ルールの `on.form` は、どのページのその名前のフォームにも効く（rules.md §2）ので、ほかのページの別のフォームと名前を共有させない

**ソースの作り方**：部品の木（JSON）を作り、今の書き出し（`serializeCanonical`）で書く。手で文字列をつながない（属性のエスケープを書き出しに任せる）。書いたあとパースして同じになることを確かめる（wp-import.md §4.1 の 7 と同じ）。`Form` の `aria-label` はフォームの題名。

見本（fixtures の `cf7.json` の「お問い合わせ」）から作るソース（案）:

```html
<Form name="contact" aria-label="お問い合わせ">
  <Field type="text" name="your-name" label="お名前" required="true" autocomplete="name" />
  <Field type="email" name="your-email" label="メールアドレス" required="true" autocomplete="email" />
  <Field type="text" name="your-subject" label="題名" required="true" />
  <Field type="textarea" name="your-message" label="メッセージ本文 (任意)" />
  <Submit>送信</Submit>
</Form>
```

### 2.4 当てられないものと報告

報告はフォームごとに、種類・中身（タグの名前と名前）・説明を出す。種類（案）:

| 種類 | いつ |
|---|---|
| `cf7-kind` | 欄の種類を寄せた（ラジオ → 選択など） |
| `cf7-dropped` | 欄を外した（ファイル・隠し欄・知らないタグなど） |
| `cf7-file` | ファイルの欄があった（必須なら目立つ注意） |
| `cf7-spam` | クイズ・CAPTCHA を外した |
| `cf7-condition` | 条件つきの表示（`group` など）があった |
| `cf7-label` | 見出しが見つからなかった |
| `cf7-publish` | このままでは公開で断られる（§2.8） |
| `cf7-mail` | メールの設定で移せないものがあった（§2.6） |
| `cf7-mail2` | 送った人への控えのメールが有効だった |
| `cf7-messages` | メッセージを変えていた |
| `cf7-members` | `subscribers_only`（ログインした人だけ）だった |
| `cf7-unread` | フォームが大きすぎて変換しなかった（§5） |

### 2.5 本文の中のフォームを置き換える（WpContent）

置き換える形（`forms` を受けたときだけ。受けなければ今と同じ）:

| 本文の形 | 扱い |
|---|---|
| ブロック `contact-form-7/contact-form-selector`（属性 `id`・`hash`・`title`。中は `<div>` の中のショートコードの文字。C5） | その場所に `Form` を置く |
| ブロック `core/shortcode` の中身が Contact Form 7 のショートコードだけ | 同じ |
| 旧エディタ・段落で、ショートコードだけの段落（行） | 同じ |
| 文の途中のショートコード | 置き換えず、文字のまま。報告 `cf7-inline` |
| 古い `[contact-form …]` | 置き換えず報告（Contact Form 7 も旧版の番号でしか探さない。C5） |

- フォームの探し方は Contact Form 7 と同じ順：`id` が 7 文字以上の 16 進なら `hash` の前方一致 → 数なら `id` → 無ければ `title`（C5）。見つからなければ文字のまま、報告 `cf7-missing`
- 置き方は、wp-import.md §4.1 の印（`data-wge-<乱数>`）で場所を取り、部品の木を作るときに `forms` のソースをパースした `Form` を入れる。`Form` は箱（`Stack` など）の中に置ける（`parents` の縛りが無い）
- 1 ページの 6 つ目からは文字のまま、報告 `cf7-limit`。同じフォームが 1 ページに 2 回あれば、2 回目の名前に `-2` を付ける（公開の `form-name-twice` を避ける。ルールは 1 回目にだけ効くので報告する）
- 共通パーツになる所（ウィジェット・ヘッダー・フッター。T5 の道 `POST /api/import/blocks`）は置き換えない。報告 `cf7-in-part`（「共通パーツのフォームは送れません。ページに置いてください」）
- **名前の重なり**：フォームの名前が、このインポートより前からあるページ（下書きを含む）のフォームの名前と同じなら、`-2`… を付ける。同じ Contact Form 7 のフォームは、WXR のファイルをまたいでも、もう一度インポートしても同じ名前にしたいので、表 `wp_import_forms`（移行元のサイト・Contact Form 7 の id → WGE の名前）に覚える。最初に置いたときに作る（使わないサイトの DB は今と同じ）。バックアップの扱いは `wp_import_items` と同じ（戻す）
- 報告の `forms`：Contact Form 7 の id ごとに、決めた名前・置いたページ（件の id と題名）・置けなかった所。事前チェックでも同じものを返す（何も書かない）。画面はこれで「どのページにも置かれていないフォーム」を知る（判断 5）
- 大きさ：`forms` を JSON にした大きさを、WXR・`links`・`yoast` と合わせて画面の上限（`limits.bytes`）と比べる（wp-import.md §12.1 と同じ考え）。画面は、そのファイルの本文に `contact-form-7` の文字があるときだけ `forms` を添える

### 2.6 メールの設定

Contact Form 7 の Mail の項目は `recipient`・`sender`・`subject`・`body`・`additional_headers`・`attachments`・`use_html`・`exclude_blank`（mail_2 は `active` も）。既定は宛先 `[_site_admin_email]`、追加のヘッダー `Reply-To: [your-email]`（C2）。

| 項目 | WGE での扱い |
|---|---|
| 宛先（`recipient`） | 写さない。候補にする（下） |
| 差出人（`sender`） | 写さない。WGE の差出人は運営者の `mailFrom`（mail.md §3）。画面に「差出人は WebGenEngine の設定のアドレスになります」 |
| 件名（`subject`） | ルールの件名に（下）。送信内容のタグは外す |
| 本文（`body`） | 本文で使っていた欄を、ルールの「本文に含める欄」に（下）。本文の文そのものは移さない |
| `Reply-To:` | WGE は最初のメールの欄から自動で作る（中身を載せるときだけ）。Contact Form 7 が別のメールの欄を名指していたら報告する |
| `Cc:`・`Bcc:` | 決まったアドレスなら宛先の候補に。タグなら写さない |
| 添付（`attachments`） | 移さない（WGE は添付を受けない）。報告 |
| `use_html` | 移さない（WGE は文字のメール）。報告 |
| `exclude_blank` | 移さない（WGE は空の欄を「（書かれていません）」と書く）。報告しない |

**宛先の候補**（判断 2 の A）

- `recipient` と `Cc:`・`Bcc:` をカンマで分け、1 つずつ分ける
  - 決まったアドレスで、WGE のアドレスの決まり（`Mail::validAddress`。mail.md §2）に合うもの → 候補
  - `[_site_admin_email]` → 候補にするが、アドレスは書き出しに無い。「WordPress の管理者のメールアドレス宛てでした」と出し、管理者が打って足す形にする
  - 送った人の入力のタグ（`[your-email]` など。選択のパイプで宛先を振り分ける形も） → **候補にも出さない**。「送信者の入力で宛先が決まる設定でした。WebGenEngine には移しません」
  - そのほかの特別なタグ（`[_post_author_email]` など） → 候補にしない。報告
- 候補はチェックボックスで出し、**既定はチェックなし**。チェックしたものだけ、インポートのあとに `POST /api/inquiries/notify` で今の宛先に足す（合わせて 5 件まで。大文字小文字だけの違いは同じとみなす）
- 通知のオン・オフと「内容を含める」は変えない。今の状態を出し、「通知の設定を開く」へのリンクを添える。組み込みの通知がオフでも、宛先があればルールの通知は送られる（rules.md §3.2）ことを書く

**送信の踏み台にならないこと**

- WGE の通知は、管理者が決めた 1〜5 件の宛先にだけ送る。ルールは宛先を持たない。控えのメール（送った人への自動の返事）は無い。`Reply-To` は形を検めたメールの欄からだけ作る（mail.md §2・§4.4、rules.md §3.2）
- だから、閲覧者が入力で WGE に任意のアドレスへ送らせる道は無い。D2 は、入力で決まる宛先を候補にも出さないことで、この形を崩さない
- Contact Form 7 自身も、宛先（To・Cc・Bcc）にメールの欄のタグがあり、reCAPTCHA・Turnstile・`subscribers_only` のどれも無いと、設定の検査で警告する（`unsafe_email_without_protection`。C3）

**ルールの案**（判断 3）

- Mail が有効なフォームごとに 1 つ。`id` は `wp-<フォームの名前>`（32 文字に切る。重なれば `-2`）、`label` は「<フォームの題名>の通知」（40 文字で切る）、`on.form` はサーバーが決めた名前（§2.5。インポートのあとに作るので、決まった名前を使える）、条件なし
- `notify.subject`: Contact Form 7 の件名から `[_site_title]` を外し（WGE が先頭に【サイト名】を付ける）、ほかのタグも外し、空白と引用符の残りを整える。空か、記号だけになったら「フォーム「<フォームの題名>」の送信」。60 文字で切る。送信内容が件名に入らなくなることを報告する（見本の件名 `[_site_title] "[your-subject]"` は固定の文が残らないので、「フォーム「お問い合わせ」の送信」になる）
- `notify.fields`: 本文に出てくるタグ（`[x]`・`[_raw_x]`）を名前の対応で WGE の名前にしたもの（フォームの順）。全部なら省く（全部の欄）
- 中身を載せるかは通知の設定（既定は載せない）が勝つ（rules.md §3.2）。載せない設定のままなら、件名だけがルールのものになる。画面にこのことを書く
- ルールは有効で作る（フォームのページを公開するまで動かない。動かないことは `no-form` の知らせで一覧に出る）
- 今のルールと合わせて 20 個を超える分は作らず、報告する。作るのは `POST /api/rules`（今の検査と `expectedHash`）。作る前にもう一度 GET し、今のルールの後ろに足す

### 2.7 送った人への控え（mail_2）・メッセージ・追加設定

- **mail_2**：移さない（rules.md の決定。控えのメールは v1 に入れない）。有効だったフォームは報告 `cf7-mail2`（「送信者への自動返信メールは移せません」）。件名と本文は画面にだけ出す（管理者が手で案内を作るときのため）
- **メッセージ**（`messages`。送信完了・送信失敗・入力の誤りなど、中核の 8 つと種類ごとの 18 個。C4）：移さない（判断 4 の A）。WGE の答えのページはサイト共通の固定の文。画面に「送信完了などの文は、WebGenEngine の決まった文になります」と、元の `mail_sent_ok` の文を出す
- **追加設定**（`additional_settings`。`名前: 値` の行）
  - `subscribers_only: on` → 報告 `cf7-members`（目立つ注意）。「WordPress ではログインした人だけが送れました。WebGenEngine では誰でも送れます」。フォームは下書きで作る（公開するかを管理者が決める）
  - `demo_mode`・`skip_mail` → 報告「WordPress ではメールを送らない設定でした」
  - ほかの鍵（`acceptance_as_validation`・`do_not_store`・`flamingo_*`・廃止の `on_sent_ok` など）→ 写さない。報告しない
- **Flamingo の受信データ**は書き出しに入らないので移らない。画面の説明に書く

### 2.8 公開の決まりを事前チェックで言う

フォームは下書きなら保存できるが、公開で断られるもの（forms.md §2）は、事前チェックの時点で言う。核とサーバーの両方が同じ数え方をする。

- 欄が 31 個以上 → 31 個目から外して報告（`cf7-publish`）
- 欄の上限の合計が 10,000 文字を超える（複数行の欄 3 つで 12,000）→ 作るが報告「複数行の欄を減らすまで公開できません」
- 見出しが空になる欄 → §2.3 の 4 で必ず埋める
- 1 ページに 6 つ以上・同じ名前が 2 つ → §2.5
- 送信ボタンが無い → `Submit`（「送信」）を最後に足して報告
- 送り先が作れない置き方（公開サイトのアドレスが無い。forms.md §3.1）→ 「この設定では、フォームは「いまは送れません」と表示されます」

## 3. D3 ACF → データの種類

### 3.1 ACF と WGE の違い

- ACF のフィールドグループは「どの投稿に付くか」を表示の条件（`location`）で決める。値は投稿ごとの postmeta
- WGE のデータの種類は、記事やページから独立した一覧。1 件は独自のページ（`data-<種類>-<名前>`）で、ページに `Collection` を置いて並べる
- WordPress で「一覧のデータ」に当たるのは、独自の投稿タイプ（CPT。商品・スタッフ・お知らせの種類など）と、それに付く ACF のグループ。そこで:
  - **CPT に付くグループ → データの種類。CPT の件 → データの 1 件の下書き**（§3.5）
  - **記事・固定ページに付くグループ → データの種類にしない**（WGE の記事・ページには独自の項目が無い。§3.6。判断 8）
- 見本の `acf.json` のグループは `post_type == post`（記事に付く）。記事に付く使い方も多いと見込む（未確認）

### 3.2 グループの行き先（表示の条件ごと）

`location` は「ルールの組」の配列で、組の中は AND、組どうしは OR。ルールは `{param, operator, value}`、`operator` は `==` か `!=`（A3）。

| 表示の条件 | 行き先 |
|---|---|
| `post_type == <CPT>`（`post`・`page`・`attachment` 以外） | その CPT のデータの種類の項目に（§3.5） |
| `post_type == post`・`post_category`・`post_format`・`post_taxonomy`・`post_template` | 記事に付く値（§3.6） |
| `post_type == page`・`page_template`・`page_type`・`page_parent`・`page` | 固定ページに付く値（§3.6） |
| `post`（特定の 1 件）・`post_status` | その件の種類に付く値として扱う |
| `taxonomy`・`user_form`・`user_role`・`attachment`・`comment`・`widget`・`nav_menu`・`nav_menu_item`・`block`・`options_page`・`current_user`・`current_user_role` | 移さない。グループの名前と理由を報告 |

- 組が複数あるとき（例：商品 OR 記事）は、それぞれの行き先に同じフィールドを付ける
- `!=` だけの組（「記事以外すべて」など）は、行き先を決めない。報告 `acf-location`
- 1 つの CPT に複数のグループが付くときは、グループの `menu_order` の順、グループの中はフィールドの順に並べ、1 つのデータの種類にまとめる

### 3.3 値の取り方（判断 6）

値は WXR の postmeta にしかない（§1.1）。直列化で入る種類と、素の文字列で入る種類がある（A2）。

- 直列化で入る：チェックボックス、複数選択の `select`、関連（`relationship`）、複数の `post_object`・`page_link`・`user`・`taxonomy`、`link`、`google_map`、`icon_picker`、`gallery`、`flexible_content` のレイアウトの並び
- 素の文字列で入る：文字・複数行・数・メール・URL・単一の選択・ラジオ・真偽（`1`/`0`。推測）・日付（`Ymd`）・日時（`Y-m-d H:i:s`）・時刻・色・画像とファイル（添付ファイルの id）・単一の関連の id。`group` は `名前_子`、`repeater` は `名前` に行の数・`名前_0_子` に各行

案（判断 6）:

- **A. 移行用プラグインが値を JSON で書く【推奨】**：新しいファイル `plugins/acf-values.json`（§3.8）。プラグインは WordPress の中で ACF の関数を使い、直列化を解いた値を書く。WGE は JSON を検査するだけで、WXR の ACF の postmeta を読まない。すべての種類を同じ道で読める。費用は、移行用プラグインと P0 の追加（W4）。P0 の名前の一覧は閉じているので、W4 より前の WGE はこのファイルを含む zip を丸ごと断る（どちらもまだ公開していないので、今なら影響は無い）
- B. WXR の素の文字列だけを読む：W4 が要らない。直列化の値（上の一覧）は移らず、報告になる。チェックボックスと関連は多く使われる（推測）ので、移らないものが目立つ
- C. 配列・文字列・数だけを読む小さな直列化の読み手を作る：classic-theme-import.md §1.5 の決定（直列化の読み手は作らない）を変える。信頼しない入力の直列化を読む守り（深さ・大きさ・オブジェクトを作らない）を自前で持つことになる

どの案でも、`password` の種類の値は読まない・書かない・送らない。

### 3.4 フィールドの種類の当て方

ACF の種類は 36 個（A1）。WGE の入力形式（データの種類の項目の「入力形式」）へは次のように当てる。「B で読めるか」は判断 6 で B を選んだときに読めるか。

| ACF | WGE の入力形式 | B で読めるか | 報告 |
|---|---|---|---|
| `text` | `text`（`max` は値のいちばん長いものに合わせ 200〜500。500 を超える値があれば `longtext`） | 読める | — |
| `textarea` | `longtext`（5,000 字まで。超えた値は切る） | 読める | 切ったら件ごとに |
| `wysiwyg` | `longtext`（HTML を文字に。段落は空行） | 読める | 「書式は移りません」 |
| `number`・`range` | すべての値が整数で範囲の内なら `int`、ほかは `text` | 読める | `text` にしたら |
| `email` | `text` | 読める | 「公開すると、ページに表示されることがあります」 |
| `url`・`oembed` | `url`（`http(s)` の絶対アドレスか `/` で始まるもの。合わない値は空） | 読める | 空にしたら |
| `password` | 移さない | — | 「パスワードの項目は移しません」 |
| `image` | `image`（値は空。元のアドレスを報告） | 読める（添付の id。アドレスは WXR の添付から） | 画像の一覧（wp-import.md §5.2 と同じ形） |
| `file` | `url`（旧サイトのファイルのアドレス） | 読める | 「旧サイトのファイルを指しています」 |
| `gallery`（PRO） | 移さない | 直列化 | 判断 9 |
| `select`（1 つ）・`radio`・`button_group` | `choice`（値は ACF の `choices` のラベルの側。保存されているのは値の側なので、ラベルに直す）。50 個・40 字を超えるなら `text` | 読める | `text` にしたら |
| `select`（複数）・`checkbox` | `text`（ラベルを「、」でつなぐ。判断 10） | 直列化 | 「複数選択は文字になります」 |
| `true_false` | `choice`（「はい」「いいえ」。ACF の `ui_on_text`・`ui_off_text` があればそれ。判断 10） | 読める | — |
| `date_picker` | `text`（`2026-12-11`。0 埋めなので文字の順で並ぶ） | 読める（`Ymd`） | 「日付は文字になります」 |
| `date_time_picker` | `text`（`2026-12-11 10:00`） | 読める | 同上 |
| `time_picker` | `text`（`10:00`） | 読める（推測） | 同上 |
| `color_picker` | `text` | 読める | — |
| `link` | `url`（アドレスだけ） | 直列化 | 「リンクの文字は移りません」 |
| `post_object`・`page_link`（1 つ） | 指す先が移す CPT の件なら `ref`（data.md §9.1）。ほかは `text`（題名） | 読める（id） | `text` にしたら |
| `post_object`・`page_link`・`relationship`（複数） | `text`（題名を「、」でつなぐ） | 直列化 | 「関連は文字になります」 |
| `taxonomy` | `text`（タームの名前。1 つなら `choice` にもできる） | 1 つなら読める | — |
| `user` | 移さない（WGE は WordPress のユーザーを作らない。wp-import.md §5.2） | — | 報告 |
| `google_map` | `text`（住所だけ） | 直列化 | 「地図は住所の文字になります」 |
| `icon_picker` | 移さない | 直列化 | 報告 |
| `message`・`accordion`・`tab` | 何もしない（値が無い） | — | — |
| `group` | 子を平らにする（名前 `グループ_子`、見出し「グループ：子」） | 子による | — |
| `repeater`・`flexible_content`・`clone`（PRO） | 移さない（判断 9） | 行の数は読める・並びは直列化 | 「繰り返しの項目は移せません」 |

- 項目の名前：ACF の名前を `^[a-z][a-z0-9_]{0,31}$` に直す（英大文字は小文字、`-` は `_`、ほかの文字は除く、英字で始まらなければ `f_` を前に、32 文字で切る、重なれば `_2`）
- 見出し：ACF の `label`（40 文字で切る）。説明（`instructions`）は `hint`（200 文字で切る）
- 必須（`required`）は写す。公開のときに確かめられる（data.md §3。下書きは空でもよい）
- `conditional_logic`（条件つきの表示）は写さない。報告
- 書き出しの癖：プラグインの `plain()` は、0 から続く鍵の配列を JSON の配列にする。`choices`（`{"jp": "国内"}`）と `layouts` は、配列でもオブジェクトでも読む。実物の書き出しで確かめる（§6）

### 3.5 CPT の件 → データの 1 件

**データの種類の形**

- `id`：CPT のスラッグ（`product`）を `^[a-z][a-z0-9]{0,15}$` に直す（`-`・`_` を除く。重なれば数字を足す。今の `types.json` とプラグインの型の id を避ける）
- `label`：ACF で作った CPT なら `acf.json` の `postTypes` のラベル、W4 の `site.json` の `postTypes` があればそのラベル、無ければスラッグ
- 項目は次の順（30 個まで。超える分は画面で選ばせる）
  1. `title`（`text`。見出し「タイトル」。CPT の件の題名。宣言の `title`）
  2. `body`（`longtext`。見出し「本文」。件の本文を文字にしたもの。全件が空なら作らない。5,000 字を超えたら切って報告）
  3. `image`（`image`。見出し「アイキャッチ画像」。アイキャッチのある件があるときだけ。値は空で、元のアドレスを報告）
  4. ACF のフィールド（§3.4）
  5. CPT の独自のタクソノミー（WXR の `category domain="…"`）が 1 つあり、どの件もタームが 1 つ以下で、タームが 50 個以下なら `choice`。ほかは `text`（「、」でつなぐ）
- `card`：最小（題名だけ）。画像があれば `card.image`。あとで「データの種類」の画面で直せる

**どの CPT を移すか**（判断 7）：ACF のグループが付く CPT と、ACF で作った CPT（`acf.json` の `postTypes`）。WordPress やプラグインが中で使う種類（`wpcf7_contact_form`・`acf-field-group`・`acf-field`・`wp_navigation`・`nav_menu_item`・`wp_template` など）は、グループが付いていても移さない。ほかのプラグインの CPT（たとえば EC の注文）は個人情報を含みうるので、ACF と関係なく全部を移す形は推奨しない

**件の作り方**

- WXR の件（`wp:post_type` がその CPT）ごとに、データの 1 件の下書きを作る。状態が公開・下書き・承認待ち・非公開・予約のどれでも下書き。ゴミ箱・自動の下書き・版は作らない（wp-import.md §2.1 と同じ）
- 名前：`wp:post_name` が英小文字・数字・`-` の形で、`data-<種類>-<名前>` が 64 文字に収まればそれ。ほかは 4 桁の 16 進（data.md §3）。重なれば選び直す
- 値は §3.4 で直し、データの 1 件の検査（`Data::checkEntry`）を通す。合わない値は空にして、件と項目を報告する
- 2 回入れても重ならない：`wp_import_items` に覚える（種類 `entry`）。今の記事・ページと同じ（wp-import.md §2.5）
- 作るのは `POST /api/import` の中（記事・ページと同じトランザクション）。今の `Api::createEntry`（rules.md §3.3）と同じ検査
- サイトの形がブログだけのとき（データの種類を持てない）は作らない。事前チェックで「サイトの設定で、ホームページにブログを足す形にすると使えます」と出す
- **元の一覧のアドレス**（判断 11）：CPT の一覧のアドレス（`/product/`）が空いていれば、`<Collection type="product" />` を置いたページを下書きで作る。各件のアドレス（`/product/foo/`）からの転送は作らない（行き先がページの中の位置なので。報告に旧アドレスの一覧）

### 3.6 記事・固定ページに付いた値（判断 8）

WGE の記事・ページには、独自の項目が無い。案:

- A. 報告だけ：件ごとに、項目の名前と数。値は WordPress の画面で見てもらう
- **B. 本文の最後に表として足す【推奨】**：下書きの本文の最後に、`<!-- WordPress のカスタムフィールド（ACF） -->` のコメントと、表（`Table`。行ごとに `HeaderCell scope="row"` に見出し、`Cell` に値）を置く。値は §3.4 と同じ直し方で文字にする（画像・ファイルは表に入れず、画像の一覧に元のアドレスを出す）。どの項目を足すかは画面で選ぶ（既定は、メール・URL・ファイル・移さない種類を外したもの）。下書きなので、公開の前に直せる。報告 `acf-table`
  - 利点：WordPress ではテーマが表示していた値が、移したあとも見える形で残る
  - 欠点：WordPress で表示していなかった項目（社内のメモなど）も、選べば本文に入る。表の見た目はテーマと違う
- C. 記事・ページに独自の項目を持たせる機能を作り、レイアウトの部品で出す（v2 以降）：WordPress に近いが、ページの情報・エディタ・レイアウトの書き出し・サイト一式の zip に手が入る

### 3.7 `types.json` の縛りと書き方

- 書くのは今の `POST /api/types` だけ（`dryRun` で事前チェック、`expectedHash` で保存）。形の違う `types.json` はサイトの配信を止める（503）ので、ファイルを直接書かない
- 新しい種類を今の宣言の後ろに足す。今の種類と合わせて 20 個を超えるなら、超える分は作れないと事前チェックで出す
- 初めて宣言を置くサイトでは、`data-` で始まる id のページ・記事が開けなくなる（data.md §7）。事前チェックで、その数とページを出す（`dryRun` の答えに無ければ D3b で足す）
- 宣言に下書きは無い。保存すると、公開中のページは書き直される（site-settings.md §3.1）。ただし新しい種類は、`Collection` を置くまで公開ページに出ない
- 検査は今の `Data.php`（サーバー）と、画面の写し（`types-core.mjs`・`fixtures/declarations.json`）。核は `types-core.mjs` で先に確かめ、最後はサーバーの `dryRun` に聞く

### 3.8 移行用プラグインへの追加（W4。判断 6 で A のとき）

- `plugins/acf-values.json`：`{version: 1, plugin, posts: [{id, type, values: {<フィールドキー>: 値}}]}`
  - 対象は、グループの表示の条件に当たる投稿タイプの件（ゴミ箱と自動の下書きを除く）
  - 値は ACF の書式を当てない値（`get_field( キー, id, false )`）を、プラグインの `plain()` で JSON にしたもの。`repeater` は行の配列になる（PRO。判断 9 で使うときのため）
  - `password` の種類は書かない。`message`・`accordion`・`tab` は値が無いので書かない
  - Yoast と同じく 100 件ずつ進める。ファイルの上限は 64 MiB（P0 の `LIMITS` に足す）。超えたら書いた所まで、`manifest.json` の `warnings` に書く
- `site.json` に `postTypes`：WordPress の組み込みでない、書き出しの対象の投稿タイプの `name`・`label`・一覧のアドレス・件数。ACF 以外（コードや CPT UI）で登録した CPT のラベルと一覧のアドレスを得るため（`acf_get_acf_post_types()` は ACF で作ったものしか返さない。A7）
- P0（`wp-export-core.mjs`）：名前の一覧に `plugins/acf-values.json`、`LIMITS`・`CHECKS`、見本（`fixtures/wp-export/plugins/acf-values.json`）と目録
- `cf7.json` には足さない（`[_site_admin_email]` のアドレスを書き足す案もあるが、管理者が打てば足り、運ぶ個人情報を増やさない）

## 4. 画面の流れ（E3a の中）

「WordPress からインポート」で移行用プラグインの zip を選んだときの、事前チェックの区画「主要プラグインのデータ」（classic-theme-import.md §2.7・§3.5）。WXR だけを選んだときは今のまま（Contact Form 7 と ACF は名前と数の報告）。

**1. ファイルを選択** → zip を開いて検査（`checkExport`）。`cf7.json`・`acf.json`（と `acf-values.json`）を核に通す。WXR のファイルごとの事前チェック（今の道）に、`forms` と `data` を添えて呼ぶ（何も書かない）

**2. 事前チェック**

- 区画の先頭に 1 行ずつ：「お問い合わせフォーム（Contact Form 7）：3 件。2 件はページに置かれています（4 ページ）。1 件はどのページにも置かれていません」「データの種類（ACF）：作成 1 件（商品、12 件を下書きで）。記事の追加の項目：2 つ」
- **お問い合わせフォーム**（フォームごとに開ける）
  - 置かれているページ（題名とリンク）。どのページにも無いものはその旨（判断 5）
  - 欄の表：元の欄 → WebGenEngine の欄・注意（§2.2〜§2.4）。公開で断られるものは目立たせる（§2.8）
  - 通知：「件名「…」で通知するルールを作成」のチェック（判断 3）。宛先の候補（§2.6。既定はチェックなし。`[_site_admin_email]` は打つ欄）。移さないもの（差出人・控えのメール・添付・メッセージ）の 1 行ずつ。今の通知の状態（オン・オフ、内容を含めるか）と「通知の設定を開く」
  - 注意：ログインした人だけのフォーム・ファイルの欄・条件つきの表示
- **データの種類**（CPT ごと）
  - 「データの種類「商品」を作成し、12 件を下書きとしてインポート」のチェック（既定はチェックあり）
  - 項目の表：ACF のフィールド → 入力形式・注意（§3.4）。30 個を超えるときは、使う項目をチェックで選ぶ
  - 「元の一覧のアドレス（/product/）に、データの一覧のページを下書きで作成」のチェック（判断 11）
  - 作れないとき（ブログだけのサイト・20 種類を超える）は理由
  - `data-` で始まるページが開けなくなるときは、その一覧（§3.7）
- **記事・固定ページの追加の項目**（判断 8 が B のとき）：グループごとに、本文の最後の表に足す項目のチェック（既定は §3.6）
- **移さないもの**：表示の条件が対象外のグループ、オプションページ、ユーザー・パスワードの項目、Flamingo の受信データ

**3. インポート**（今の［インポート］を 1 回押す。中で順に）

1. データの種類を保存（`POST /api/types`。事前チェックの `dryRun` と同じ中身、`expectedHash`）
2. WXR のファイルを 001 から順に（`POST /api/import`。`links`・`yoast`・`forms`・`data` を添える）。記事・ページ・データの件・フォームは下書き
3. ルール（`POST /api/rules`。チェックしたものだけ。今のルールを読み直して後ろに足す）
4. 宛先（`POST /api/inquiries/notify`。チェックしたものだけ）

- 1 が失敗したら（409・422）、データの件は作らず、2〜4 は進める。結果に理由と「もう一度インポート」を出す。もう一度押しても、作った件・ページは「インポート済み」で重ならず、種類・ルールは同じ id があれば足さない
- 3・4 の失敗は、それだけを結果に出す（下書きは作れている）

**4. 結果**：作った下書き（今の一覧）、フォームとそのページ、作ったルール（「フォームのルール」の画面へ）、足した宛先、作ったデータの種類（「データの種類」の画面へ）と件、移せなかったものの報告

- 作るものはすべて下書きか、公開ページを変えないもの。例外は 2 つで、どちらも画面に書く：データの種類の宣言（保存すると公開中のページが書き直されるが、見た目は変わらない）、通知の宛先（チェックしたときだけ）
- 細かい見せ方（区画の開き方・375px の並べ方・キーボード）は、ui-flow-design の手順で D2c・D3c の実装のときに詰める

## 5. 上限と安全性

zip は管理者のものでも信頼しない（だれでも作れる。元のサイトの設定は第三者が書いたものでもありうる）。核は上限つきで読み、作ったものは今のパーサーと検査を通す。サーバーは画面の答えを信じず、検査し直す。

| 入力 | 上限（案） | 超えたとき |
|---|---|---|
| `cf7.json` のフォーム | 200 個まで変換する | 残りは名前と数だけ報告 |
| 1 つのフォームの `form` | 65,536 文字、タグ 200 個 | そのフォームは変換せず `cf7-unread` |
| 選択肢 | 30 個・各 100 文字（WGE の上限） | 1 行の欄にして報告 |
| 見出し・文 | 見出し 200 文字、文 1 段落 2,000 文字 | 切って報告 |
| 作るソース | 1 フォーム 64 KB | 変換せず報告 |
| サーバーの `forms` | 200 個、1 つ 64 KB。パースして `Form` 1 つだけ（中は `Field`・`Submit`・`Text`）、欄 30 個まで、`id` は 1 以上、`hash` は 16 進 7〜40 文字 | 422 `import-invalid`（`code: forms`） |
| 宛先 | 決まったアドレスで `Mail::validAddress` に合うもの。今の宛先と合わせて 5 件 | 足せない分は理由 |
| ルール | 今のルールと合わせて 20 個 | 作らず報告 |
| `acf.json` のグループ | 200 個、1 グループのフィールド（入れ子を含む）500 個 | 残りは名前と数だけ報告 |
| データの種類 | 今のものと合わせて 20 個、1 種類 30 項目 | 作れない分を出す、項目は選ばせる |
| `acf-values.json` | 64 MiB、件 20,000、文字列 200,000 字 | P0 で断る（そのファイルだけ） |
| 1 件の値 | data.md の上限（`text` 500・`longtext` 5,000 など） | 切るか空にして報告 |
| 1 回の要求 | `forms`・`data` を JSON にした大きさを、WXR・`links`・`yoast` と合わせて `limits.bytes` まで | 413（今と同じ文） |

- **読み方**：タグと HTML の読み手は、正規表現の後戻りが入力の長さの 2 乗にならない形にする（前から 1 回走る読み手）。`__proto__` などの鍵は P0 が断る
- **HTML を描かない**：フォームの中の HTML・ACF の `wysiwyg` は文字として取り出すだけ。画面の表示は `textContent`。ソースは書き出し器がエスケープし、公開のときもいつもの書き出しを通る
- **踏み台にならない**：§2.6。入力で決まる宛先は候補にも出さない。ルールに宛先は無い。控えのメールは無い
- **個人情報**
  - 宛先・差出人・本文の設定は、管理者がチェックした宛先のほかはサーバーに送らない。インポートの記録に残らない
  - `password` は読まない・送らない。`user` は移さない
  - メールアドレスの項目は、公開すると表示されうることを事前チェックで言う
  - Flamingo の受信データは書き出しに無い
- **外へ取りに行かない**：画像・ファイルは取りに行かない（wp-import.md §2.6）。元のアドレスは報告にだけ
- **公開しない**：ページ・記事・データの件は下書き。ルールはフォームを公開するまで動かない
- **権限**：インポート・ルール・通知の設定・データの種類は、どれも今どおり管理者だけ

## 6. 実装の分け方と試験の方針

| PR | 中身 | 前に要るもの | 試験 |
|---|---|---|---|
| W4 移行用プラグインの追加 | `plugins/acf-values.json`、`site.json` の `postTypes`、P0 の名前の一覧・上限・検査・見本（§3.8） | #138。判断 6 が A のとき | node の `wp-export-core.test.mjs`。手元の `run-wp.sh`（latest）で、ACF の無料版の全種類のグループを付けた CPT と記事を作り、書き出しが検査を通ること |
| D2a フォームの核 | `packages/editor/cf7-core.mjs`（DOM なし）：タグの読み手、見出し・文・名前、部品の木とソース、報告、公開の決まりの数え方、メールの設定からルールの案と宛先の候補 | P0（main にある） | node の `cf7-core.test.mjs`：見本の `cf7.json` と、合成のフォームの見本（中核のタグを全部・パイプ・囲む形・知らないタグ・`[[x]]`・旧形式・ラベルの無い形）。作ったソースがパーサーを通り正規形であること、宛先の分け方（決まったアドレス・管理者・入力のタグ・パイプ）、壊した複製で落ちること |
| D2b フォームのサーバー | `POST /api/import` の `forms`、`WpContent` の置き換え（ブロック・ショートコードのブロック・段落）、`wp_import_forms`、報告の種類、T5 の道の `cf7-in-part` | D2a（`forms` の形を決める） | `test-wp-import.php` に部を 1 つ：置き換えの 3 つの形、探す順（hash・id・title）、見つからない・文の途中・6 つ目・同じフォーム 2 回・ファイルをまたぐ名前、`forms` の誤りの 422、大きさの 413、`forms` なしで今と同じ答え |
| D3a データの核 | `packages/editor/acf-core.mjs`：グループの行き先、種類の当て方、宣言の案、値の直し方、報告 | P0。値の分は W4 | node の `acf-core.test.mjs`：見本の `acf.json` と合成の見本（36 種類・入れ子・表示の条件の組・`choices` と `layouts` の配列とオブジェクトの両方）。宣言の案が `types-core.mjs` を通ること |
| D3b データのサーバー | `POST /api/import` の `data`（CPT の件 → 件の下書き、記事・ページの表）、`wp_import_items` の `entry`、`data-` のページの事前チェック、一覧のページの下書き | D3a、W4 | `test-wp-import.php` に部を 1 つ：件の作成と検査、重ならないこと、ブログだけのサイトで断る、表の追加、値の上限 |
| D2c・D3c 画面 | E3a の区画（§4） | E3a、D2b、D3b | node（画面の DOM の無い部分）。手元の Playwright（一時のプロファイル）で 1280px・375px、ui-audit、キーボード |

```
P0（main）─┬─ D2a ── D2b ─┐
           ├─ D3a ─┐      ├─ D2c・D3c（E3a のあと）── 通しの試験
#138 ── W4 ┴───────┴ D3b ─┘
```

- すぐ始められるもの：D2a・D3a（どちらも main の P0 の上で、node だけで試せる）。W4 は #138 が入ってから
- D2 は W4 を待たない。D2 だけを先に出せる
- 判断 6 が B なら W4 は要らず、D3b が WXR の postmeta の素の値を読む（`Wxr.php` に、対象の鍵の値を持たせる）

**試験の方針**

- CI に足すのは、今の段で回るもの（node の `*.test.mjs`、PHP の試験）だけ
- 手元の試験は、変えたファイルに関係するものだけ（`node --test` の該当のファイル、その PHP の試験、Playwright の筋書き）。全部の試験と全部の PHP の版は CI に任せる（担当への依頼文にも書く）
- **WordPress の実物の試験**は、移行用プラグインの担当の手元の Docker の道具（`packages/wp-exporter/tests/run-wp.sh`）を使う。`seed.php` に、Contact Form 7 のフォーム（中核のタグを全部・パイプ・`subscribers_only`・mail_2 が有効）を置いたページと記事、ACF の無料版のグループ（記事に付くもの・CPT に付くもの）と値を足し、書き出した zip を核で変換し、WGE のインポートの事前チェックと本番（`php:8.3-apache`）に通す。Docker は `wsl -d Ubuntu -- flock /tmp/wge-docker.lock docker run --rm --pull never …` の錠を通す（担当全員で同時に 1 本）。イメージは取得しない（許可された取得は classic-theme-import.md §8.2 の 11 のものだけ）
- 確かめたいこと：ブロック `contact-form-7/contact-form-selector` の保存の形（§8.2）、`choices`・`layouts` の JSON の形、真偽と時刻の保存の形、CPT の件と postmeta が WXR に入ること
- ACF PRO の種類は手元に無い（無料版だけ）。PRO は合成の見本だけで確かめる
- 担当（サブエージェント）には、アプリ内のブラウザを使わせず、Playwright の一時のプロファイルだけを使うよう依頼文に書く。実在の WordPress のサイトに当てない

## 7. 持ち主の判断を待つこと

どれも推奨の側で設計した（§2〜§4）。主担当がそのまま質問にできる形で並べる。

1. **Contact Form 7 の欄の種類のうち、WGE に無いもの**（ラジオ・複数のチェック・数・日付・URL・複数選択。§2.2）
   - A. 今ある 6 種類に寄せて報告する【推奨】：ラジオ → 選択、複数のチェック → 選択肢ごとのチェック、数・日付・URL → 1 行、複数選択 → 1 つだけの選択。利点：D2 だけで出せる。フォームの部品・受け口・書き出し器を変えない。欠点：見た目と入力の確かめ方が変わる（日付の入力欄・数の範囲が効かない）
   - B. 先に WGE のフォームに欄の種類を足す（forms.md §12 の「まだのこと」：チェックの群・ラジオ・日付・数）：利点：元に近い。WGE で作るフォームにも効く。欠点：スキーマ・書き出し器（JS と PHP）・受け口の検査・エディタ・ルールの比べ方・共通テストデータに手が入り、D2 が遅れる
   - C. その欄を移さず報告する：利点：いちばん小さい。欠点：問い合わせの内容が欠ける
2. **通知の宛先**（§2.6）
   - A. 自動では写さない。決まったアドレスだけを候補に出し、管理者がチェックしたものを通知の宛先に追加する（既定はチェックなし）。通知のオン・オフは変えない【推奨】：利点：知らない宛先にメールが行かない。アドレスがサーバーに残るのは選んだときだけ。欠点：チェックの手間が 1 つ増える
   - B. 決まったアドレスを自動で宛先に追加する（オンにはしない）：利点：手間が無い。欠点：WordPress の時代の古い宛先・ほかの人の宛先が、確かめないまま入る
   - C. 宛先は扱わず、報告に出すだけ（設定は手で）：利点：いちばん安全。欠点：打ち直しの手間と打ち間違い
   - どの案でも、送った人の入力で決まる宛先（`[your-email]`・選択の振り分け）は移さない
3. **件名と本文の欄をフォームごとのルールにするか**（§2.6）
   - A. フォームごとにルールの案を出し、管理者がチェックしたものを有効で作る（件名に固定の文が残るときだけ既定でチェック）【推奨】：利点：どのフォームの通知かが件名で分かる。欠点：ルールが増える（合わせて 20 個まで）
   - B. メールが有効なフォームには必ず作る：利点：手間が無い。欠点：件名が題名だけのルールも増える
   - C. 作らない（組み込みの通知のまま。報告だけ）：利点：ルールが増えない。欠点：件名がどのフォームも同じになる
4. **フォームごとのメッセージ**（送信完了・失敗などの文。§2.7）
   - A. 移さず報告する【推奨】：利点：今の答えのページ（サイト共通）のまま。欠点：フォームごとに変えていた文が消える
   - B. 先に「フォームごとの答えのページ」（forms.md §12 の「まだのこと」）を作る：利点：元に近い。欠点：受け口と答えのページの書き方を変える大きな作業
5. **どのページにも置かれていないフォーム**（§2.5）
   - A. 報告だけ【推奨】：利点：使っていない古いフォーム（WordPress の最初の「コンタクトフォーム 1」など）を作らない。欠点：あとで使いたいときは手で作る
   - B. フォームだけを置いたページを下書きで作る：利点：失われない。欠点：要らない下書きが増える
6. **ACF の値の取り方**（§3.3）
   - A. 移行用プラグインが値を JSON で書く（`plugins/acf-values.json`。W4）【推奨】：利点：すべての種類の値を、直列化を読まずに移せる。欠点：移行用プラグインと P0 に追加の作業（#138 のあと）
   - B. WXR の postmeta の素の文字列だけを読む：利点：W4 が要らない。欠点：チェックボックス・複数選択・関連・リンク・地図の値が移らない
   - C. 配列・文字列・数だけを読む小さな直列化の読み手を作る：利点：プラグインを変えずに全部読める。欠点：決まった方針（直列化を読まない。classic-theme-import.md §8.2 の 6）を変え、信頼しない直列化を読む守りを自前で持つ
7. **データの種類にする CPT の範囲**（§3.5）
   - A. ACF のグループが付く CPT と、ACF で作った CPT【推奨】：利点：ACF の作業の範囲に収まる。WordPress やプラグインが中で使う種類を移さない。欠点：ACF を使わない CPT（CPT UI だけ）は今のとおり名前と数の報告
   - B. WXR にあるすべての CPT（題名と本文で）：利点：取りこぼしが少ない。欠点：EC の注文など、個人情報を含むプラグインの種類まで候補になる。除外の一覧を保つ必要
8. **記事・固定ページに付いた ACF の値**（§3.6）
   - A. 報告だけ：利点：本文を変えない。欠点：値は手で移す
   - B. 下書きの本文の最後に表として足す（項目ごとに画面で選ぶ）【推奨】：利点：値が見える形で残る。下書きなので公開の前に直せる。欠点：WordPress で表示していなかった項目も、選べば入る
   - C. 記事・ページに独自の項目を持たせる機能を作る（v2 以降）：利点：WordPress に近い。欠点：ページの情報・エディタ・レイアウト・サイト一式の zip に手が入る大きな作業
9. **入れ子と複数の値**（`repeater`・`flexible_content`・`clone`・`gallery`。§3.4）
   - A. 移さず報告する（`group` は平らにする）【推奨（v1）】：利点：小さい。欠点：繰り返しの項目（よくある質問の一覧など）は手で移す
   - B. `repeater` の行を別のデータの種類にし、参照（`ref`）で元の件とつなぐ：利点：形が残る。欠点：種類が増え（20 個まで）、表示は手で組む。PRO の実物で確かめられない
   - C. 行を複数行の文字にまとめる：利点：中身は残る。欠点：あとで項目として扱えない
10. **データの入力形式に無いもの**（真偽・日付・複数選択・メール・小数。§3.4）
    - A. 近い形式に寄せる（真偽 → 選択肢「はい・いいえ」、日付 → `2026-12-11` の文字、複数選択 → 「、」でつないだ文字、メール・小数 → 文字）【推奨】：利点：D3 だけで出せる。日付は 0 埋めなので文字の順で並ぶ。欠点：日付の入力欄・複数の選択の欄にならない
    - B. 先にデータの入力形式を足す（真偽・日付・複数選択）：利点：元に近い。欠点：宣言・検査（JS と PHP）・入力の画面・カードと表の書き出しに手が入る（nocode-plugins.md §5.2 は、日付の入力形式が無いことを理由に、日付で動くルールを v2 にしている）
11. **CPT の一覧のアドレス**（`/product/` など。§3.5）
    - A. 報告だけ：利点：ページを増やさない。欠点：一覧のアドレスが切れる
    - B. 空いていれば、データの一覧（`Collection`）を置いたページを下書きで作る【推奨】：利点：一覧のアドレスが残り、すぐ見た目を確かめられる。欠点：下書きが 1 つ増える
    - どちらも、各件のアドレス（`/product/foo/`）からの転送は作らず、旧アドレスを報告する
12. **データの種類を保存する画面**（§4）
    - A. インポートの画面で事前チェック（`dryRun`）の中身を見せ、そのまま保存して件を作る【推奨】：利点：1 つの画面で終わる。件を作る前に種類が要る順を守れる。欠点：項目の細かい直し（カードの並べ方など）は、あとで「データの種類」の画面で行う
    - B. 「データの種類」の画面に渡し、そこで保存してから、インポートの画面に戻って件を作る（テーマの値を「色・スタイル」の画面に渡すのと同じ形）：利点：保存の前に細かく直せる。欠点：画面を行き来し、戻り忘れると件が作られない

## 8. 確かめたこと・確かめていないこと・出典

### 8.1 確かめたこと（2026-12-11）

- 読んだ設計：要件 §1・§3.5・§4、classic-theme-import.md §1.4・§1.5・§2.7・§3.5・§7・§8、wp-import.md、forms.md、mail.md §1〜§4、rules.md、data.md §1〜§9.1、site-settings.md §3・§4、nocode-plugins.md の関係する所、source-format.md の `Form`・`ident`・`choices`、wording.md
- 読んだコード：`schema.json` の `Form`・`Field`・`Submit`・`forms`、`wp-export-core.mjs` の `cf7`・`acf` の検査、見本の `cf7.json`・`acf.json`・`site.json`・WXR、`WpContent.php` のショートコードの扱い、`Forms.php` の公開の決まり、移行用プラグイン（#138 の `4a19dce`）の `class-wge-exporter-plugins.php`（Contact Form 7・ACF の書き出し）・`class-wge-exporter-content.php`（`export_wp( 'all' )` と `can_export` の投稿タイプ）・`class-wge-exporter.php` の `plain()`
- Contact Form 7・ACF の事実は §1.3 のとおりソースで（出典 §8.3）

### 8.2 確かめていないこと

- 試作は作っていない（核の読み手も、サーバーの置き換えも）。§2.3 のソースの見本は、手で書いた案
- 実物の書き出し（Contact Form 7 と ACF のデータを持つ WordPress から、プラグインで書いた zip）。D2a・D3a・W4 の試験で確かめる（§6）
- Contact Form 7
  - 公式の文書（contactform7.com のタグの書き方・メールの設定・特別なメールタグ・設定の検査・追加設定・メッセージ）は 403 で読めなかった。§2 の事実はソース（trunk 6.2.6）による
  - 「差出人にはサイトのドメインのアドレスを使い、送った人のアドレスは Reply-To に入れる」という公式の説明、5.8 からの 7 文字の hash の id、`unsafe_email_without_protection` が 5.8.1 から入ったことは、検索の抜粋だけ
  - ブロックの中の `<div>` の class の名前、既定の値の属性（`output`）を区切りのコメントで省くことは、WordPress の慣習からの推測。5.8 より前のブロックの保存の形は見ていない
  - フォーラムに、メールの欄でないタグで `unsafe_email_without_protection` が出たという報告が検索の結果にあり、読んだソースの判定と合わない（版の違いかもしれない）
  - 追加設定の鍵とプロパティを足すフィルターは、読んだファイルの範囲の一覧（全体の検索ではない）
  - 条件つきの表示のプラグイン（Conditional Fields for Contact Form 7）が条件をどこに持つか
- ACF
  - PRO の 4 種類（`repeater`・`flexible_content`・`gallery`・`clone`）の保存の形と、表示の条件の `options_page`・`block` は、派生の Secure Custom Fields で確かめたもの
  - `true_false` の `1`/`0`、`time_picker` の `H:i:s`、`password`・`wysiwyg`・`text` などが入力のまま入ることは推測
  - 表示の条件の 21 種類のうち 17 種類の `param` の名前は、ファイルの名前からの推定
  - `flexible_content` の `layouts` が、書き出しで配列かキーつきのオブジェクトか
  - PRO の Datastore（6.8.1 から、試験的で任意）を有効にしたサイトでは、`名前`・`_名前` の組が残るか
  - 国内のサイトで ACF をどう使っているか（CPT に付けるか記事に付けるか）の割合
- WGE
  - `POST /api/types` の `dryRun` の答えに、`data-` で始まる今のページの数が入るか（§3.7）
  - 大きなサイト（フォーム 100 個・CPT の件 5,000 件）での、事前チェックの時間とメモリ

### 8.3 出典（2026-12-11 に読んだ）

Contact Form 7（R = `https://raw.githubusercontent.com/rocklobster-in/contact-form-7/trunk/`）

- C1 タグ：R/includes/form-tags-manager.php、R/includes/form-tag.php、R/modules/text.php・select.php・checkbox.php・acceptance.php・file.php・quiz.php、R/includes/pipe.php、R/modules/recaptcha/service.php、R/modules/turnstile/service.php、R/load.php
- C2 メール：R/includes/contact-form-template.php、R/includes/mail.php、R/includes/special-mail-tags.php、R/includes/mail-tag.php
- C3 設定の検査：R/includes/config-validator/mail.php、R/includes/config-validator/validator.php、R/includes/validation-functions.php
- C4 メッセージ：R/includes/contact-form-template.php、R/modules/number.php・date.php、R/includes/file.php
- C5 ショートコードとブロック：R/includes/contact-form-functions.php、R/includes/block-editor/block.json・block-editor.php・src/index.js
- C6 追加設定：R/includes/contact-form.php、R/includes/submission.php、R/modules/doi-helper.php
- C7 プロパティ：R/includes/contact-form.php、R/modules/sendinblue/contact-form-properties.php・service.php
- C8 条件つきの表示：https://wordpress.org/plugins/cf7-conditional-fields/
- C9 保存：R/modules/flamingo.php
- 抜粋だけ：https://contactform7.com/2023/08/06/contact-form-7-58/ ほか contactform7.com の各ページ

ACF（M = `https://raw.githubusercontent.com/AdvancedCustomFields/acf/master/`、S = `https://raw.githubusercontent.com/WordPress/secure-custom-fields/trunk/`）

- A1 種類：M/readme.txt、https://api.github.com/repos/AdvancedCustomFields/acf/contents/schemas/fields/v1?ref=master、https://www.advancedcustomfields.com/pro/
- A2 値の保存：M/includes/acf-value-functions.php、M/src/Meta/MetaLocation.php、M/includes/fields/class-acf-field-*.php、S/includes/fields/class-acf-field-repeater.php・flexible-content.php・gallery.php・clone.php、https://www.advancedcustomfields.com/resources/clone/、https://developer.wordpress.org/reference/functions/update_metadata/
- A3 表示の条件：M/includes/acf-field-group-functions.php、M/includes/locations/、S/includes/locations/class-acf-location-options-page.php・block.php、https://www.advancedcustomfields.com/resources/register-fields-via-php/
- A4 書き出し：M/includes/post-types/class-acf-field-group.php、M/includes/class-acf-internal-post-type.php、M/includes/admin/tools/class-acf-admin-tool-export.php、M/includes/acf-field-functions.php、M/schemas/fields/v1/、M/includes/post-types/class-acf-post-type.php・class-acf-taxonomy.php
- A5 オプションページ：M/src/Meta/Option.php、M/includes/acf-meta-functions.php、M/includes/api/api-helpers.php、https://www.advancedcustomfields.com/resources/options-page/
- A6 Datastore：https://www.advancedcustomfields.com/resources/using-the-acf-datastore/
- A7 投稿タイプ：M/includes/acf-post-type-functions.php、M/includes/acf-internal-post-type-functions.php、M/includes/local-fields.php

WordPress

- W1 書き出し：https://raw.githubusercontent.com/WordPress/wordpress-develop/trunk/src/wp-admin/includes/export.php、https://developer.wordpress.org/reference/functions/register_post_type/
