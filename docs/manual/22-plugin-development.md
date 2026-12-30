# プラグインの作り方

WGE のプラグインは、サイトに追加するもの（データの種類・共通パーツ・フォームのルール・データ一覧の表示の形・公開サイトのスクリプトとスタイル・管理画面の画面）を宣言したフォルダです。この章では、プラグインの形式と、ひな形・開発用サーバー・確認の道具の使い方を説明します。
プラグインを書くのは開発者です。サーバーにフォルダを置くのはサーバー管理者、画面からインポートして有効にするのは管理者です（[13-editions-data-plugins.md](13-editions-data-plugins.md)）。
プラグインは、サイトの種類が「ホームページ」か「ホームページとブログ」のときだけ使えます。「ブログ」だけのサイトでは使えません。

## できること・できないこと

プラグインは「宣言」だけです。サーバーはプラグインの PHP を動かしません。読むのは `plugin.json` と、そこに書いた決まった種類のファイル（ソースの `.wge`、画像、スクリプト、CSS）だけです。

| 追加するもの | `plugin.json` の項目 | 求める権限 | 画面からのインポート |
|---|---|---|---|
| データの種類 | `types` | `data-types` | できる |
| 共通パーツ | `parts` | `parts` | できる |
| データ一覧の表示の形 | `displays` | `displays` | できる |
| フォームのルール | `rules` | `rule-mail`・`rule-entries` | できる |
| 公開サイトのスクリプト | `scripts` | `viewer-script`（すべてのページなら `viewer-script-all-pages` も） | できない（サーバーに置く） |
| 公開サイトのスタイル（CSS） | `styles` | `styles` | できない（サーバーに置く） |
| 管理画面の画面 | `adminUi` | `admin-ui` など | できない（サーバーに置く） |

できないこと：

- PHP など、サーバーで動くコードは持てません。
- 宣言した権限の外には触れません。権限は「使うものにちょうど同じ」でなければ読み込めません（足りなくても、使わない権限があっても断られます）。
- 管理者が権限を読んで有効にするまで、何もしません。新しい版が別の権限を求めると、承認し直すまで止まります。
- 権限の説明の文は WGE が持ちます。プラグインが自分の権限を軽く書くことはできません。
- スクリプトを持つプラグインは、サーバーのファイルを置ける人（サーバー管理者）だけが入れられます。編集画面と公開サイトが同じアドレス（オリジン）にあるときは、サーバーの設定で許さない限り、公開サイトのスクリプトを持つプラグインは有効にできません（WGE に同梱のものを除く）。

> **注意**：ポータル経由で使う形では、共通パーツ・ルール・表示の形・スタイルを持つプラグインは読めず、管理画面の画面も開けません。

## 最小のプラグインを作る

ひな形から始めて、開発用サーバーで見ながら直し、確認の道具で確認します。PHP 8.3 以上が要ります。

1. ひな形を作ります。`hello` はプラグインの id で、フォルダの名前にもなります。

   ```sh
   php tools/new-plugin.php hello ../my-plugins
   ```

2. 開発用サーバーを起動します。

   ```sh
   php tools/plugin-dev.php ../my-plugins/hello
   ```

3. ブラウザで `http://127.0.0.1:8790/` を開きます。初めて起動したときは、プラグインの共通パーツを置いたトップページが作られ、公開されています。
4. `hello.wge` を編集して保存します。開いているサイトのページが、自動で読み直されます。
5. 仕上げに、サーバーと同じ検査で確認します。

   ```sh
   php tools/check-plugin.php ../my-plugins/hello
   ```

6. サーバーのデータのフォルダの `plugins/` に `hello/` を置くか、フォルダごと zip にして、管理メニューの「プラグイン」の「プラグインをインポート」から入れます。

ひな形は 2 つのファイルです。

`plugin.json`：

```json
{
  "version": 1,
  "id": "hello",
  "name": "あいさつ",
  "permissions": ["parts"],
  "parts": [
    { "name": "hello", "label": "あいさつ", "file": "hello.wge",
      "slots": [{ "name": "message", "label": "あいさつの文" }] }
  ]
}
```

`hello.wge`（共通パーツの定義。書き方は [21-source-format.md](21-source-format.md)）：

```html
<Section padding="lg">
  <Heading level="2">こんにちは</Heading>
  <Text slot="message">ようこそ、私たちのサイトへ。</Text>
</Section>
```

`slot="message"` を付けた文章が、ページごとに変えられる所（差し込み口）です。`plugin.json` の `slots` には、定義の `slot` とちょうど同じ名前を、画面に表示する順に並べます。

> **ヒント**：画面で作った共通パーツやデータの種類から始めることもできます。管理メニューの「パーツ・レイアウト」の画面にある「プラグインとしてエクスポート…」で zip を作り、中の `plugin.json` と `.wge` を手で直します（管理者だけ）。

## フォルダの構成

```
<id>/
  plugin.json        宣言（必須）
  <名前>.wge         共通パーツ・表示の形の定義
  <名前>.js          公開サイトのスクリプト
  <名前>.css         公開サイトのスタイル
  <名前>.mjs         管理画面の画面のモジュール
  media/             共通パーツ・表示の形・管理画面の画面が使う画像
```

- フォルダの名前は `plugin.json` の `id` と同じにします。id は英小文字で始まる英小文字・数字・`-` の 32 文字までです。WGE に同梱のプラグインの id（`collection-filter`・`nav-menu`）は、ひな形と画面からのインポートでは使えません（サーバーに同じ id のフォルダを置くと、同梱のものの代わりに使われます）。
- `plugin.json` は UTF-8 で 64 KB まで。形式に無い項目があると、書き間違いとして断られます。
- `plugin.json` に書いたファイルだけを読みます。ファイルはフォルダの直下に置きます（`media/` を除き、下のフォルダは使えません）。名前は英小文字・数字・`_`・`-` で 64 文字までです。
- 名前が `.` で始まるフォルダとファイルは無視します。シンボリックリンクは読みません。
- サーバーに置けるプラグインは 50 個までです。
- 共通パーツと表示の形が使う `media/` の画像の名前は、中身の SHA-256 の先頭 16 桁に拡張子を付けたものです（例：`1a2b3c4d5e6f7a8b.png`）。JPEG・PNG・GIF・WebP と PDF が使え、1 つ 2.5 MB まで、50 個までです。定義からは `../media/<名前>` で指します。有効にすると、サイトの画像に追加されます。

## plugin.json

| 項目 | 必須 | 決まり |
|---|---|---|
| `$schema` | | エディタが補完に使う JSON Schema の場所（例：`tools/schemas/plugin.schema.json` への相対パス）。WGE は中身を読みません |
| `version` | 必須 | 形式の版。`1` |
| `id` | 必須 | フォルダの名前と同じ |
| `name` | 必須 | 画面に表示する名前。1 行 60 文字まで |
| `description` | | 説明。1 行 300 文字まで |
| `pluginVersion` | | プラグインの版。英数字と `.`・`+`・`-` で 32 文字まで（例：`1.0.0`） |
| `permissions` | 必須 | 求める権限の並び（下の表）。重ねない |
| `types`・`parts`・`displays`・`rules`・`scripts`・`styles`・`adminUi` | どれか 1 つ以上 | 追加するもの（後述） |

承認の前に管理者が読む言葉（`name`・`description`、共通パーツや項目の表示名など）には、書字方向を変える制御文字・改行・表示されない文字（ゼロ幅の文字など）は使えません。

### 権限

`permissions` には、使うものに要る権限を、ちょうど同じだけ並べます。

| 使うもの | 要る権限 |
|---|---|
| `types` | `data-types` |
| `parts` | `parts` |
| `displays` | `displays` |
| `rules` に動作 `notify`（メールで知らせる）がある | `rule-mail` |
| `rules` に動作 `entry`（データの下書きを作成する）がある | `rule-entries` |
| `scripts` | `viewer-script` |
| `scripts` に `"on": "all"` のものがある | `viewer-script-all-pages`（`viewer-script` に加えて） |
| `styles` | `styles` |
| `adminUi` | `admin-ui` |
| `adminUi` の `drafts` が `true` | `admin-ui-drafts` |
| `adminUi` の `who` が `publish` / `edit` | `admin-ui-publish` / `admin-ui-edit` |

管理者に表示される権限の説明の文は、`packages/server/Plugins.php` の `RIGHTS` にあります。

`name` と `description` は、管理画面を英語で使っている人にも、書いたとおりに表示されます。WGE に同梱の 2 つだけは別で、画面には `plugin.json` の文ではなく、WGE が持っている日本語と英語の文が表示されます（下の例の `description` も、画面の文とは違います）。

例：WGE に同梱の「メニューの開閉」（`packages/plugins/nav-menu/plugin.json`）

```json
{
  "version": 1,
  "id": "nav-menu",
  "name": "メニューの開閉",
  "description": "「狭い画面での形」を「開閉するメニュー」にしたメニューを、スマートフォンの幅では「メニュー」のボタンで開け閉めできるようにします。ほかのメニューには何もしません。スクリプトが動かないときは、項目が縦に並んだまま見えます",
  "pluginVersion": "1.0.2",
  "permissions": ["viewer-script"],
  "scripts": [{"file": "menu.js", "on": "nav"}]
}
```

## 追加できるもの

### データの種類（`types`）

サイトの「データの種類」の画面や `types.json` と同じ形で、1〜20 個書きます。1 つのデータの種類に入力項目は 1〜30 個で、入力形式は `text`・`longtext`・`choice`・`image`・`url`・`int`・`ref` です。次はサーバーの試験の見本（`packages/server/fixtures/data.json`）の宣言です。

```json
{
  "id": "event", "label": "企画", "title": "name",
  "fields": [
    { "name": "name", "label": "企画名", "type": "text", "required": true, "max": 10 },
    { "name": "kind", "label": "区分", "type": "choice", "values": ["ステージ", "屋内"] },
    { "name": "photo", "label": "写真", "type": "image" },
    { "name": "when", "label": "日時", "type": "longtext", "max": 20, "hint": "改行できます" },
    { "name": "site", "label": "サイト", "type": "url" },
    { "name": "order", "label": "並び順", "type": "int", "required": true }
  ],
  "sort": ["kind", "order"],
  "card": { "image": "photo", "badge": "kind", "meta": ["when", "site"] }
}
```

- データの種類の id は、サイトの `types.json` や、先に有効にしたプラグインと重ねられません。重なると、後のものは有効になりません。
- プラグインの `ref` は、同じプラグインのデータの種類だけを指せます。
- 無効にしても、入力したデータは削除されません（表示されなくなるだけで、有効に戻すと戻ります）。
- 項目の一覧は `tools/schemas/types.schema.json` にあります。

### 共通パーツ（`parts`）

ページに置ける部品の組み合わせを 1〜20 個書きます。有効にすると、エディタの「部品を追加」の「共通パーツ」に表示されます。

| 項目 | 決まり |
|---|---|
| `name` | ページのソースの `<Part name="…">` の名前。英小文字で始まり、英小文字・数字をハイフンでつないだ 32 文字まで。`header`・`footer`・`post`・`posts`・`page`・`front` と、`header-`・`footer-` で始まる名前は使えません |
| `label` | 画面に表示する名前。1 行 40 文字まで |
| `file` | 定義の `.wge`。256 KB まで |
| `slots` | 差し込み口（`name` と `label`）の並び。定義の `slot` とちょうど同じ名前を、画面に表示する順に。50 個まで |

定義の決まり（部品が 1 つ以上・同じ `slot` を 2 回使わない・中に共通パーツ・フォーム・見出し 1 を置かない）と、差し込み口にできる部品（見出し・文章・ボタン・画像）は [21-source-format.md](21-source-format.md) の「共通パーツの定義」のとおりです。名前がサイトの共通パーツや先に有効にしたプラグインと重なると、有効になりません。

### データ一覧の表示の形（`displays`）

データの一覧（`Collection`）の 1 件ごとの出し方を、共通パーツと同じソースで書きます。ページでは `<Collection type="…" display="<名前>" />` で選びます。

| 項目 | 決まり |
|---|---|
| `name` | 表示の形の名前（英小文字で始まる英小文字・数字・ハイフン 32 文字まで） |
| `label` | 画面に表示する名前。1 行 40 文字まで |
| `type` | 当てるデータの種類の id |
| `file` | 定義の `.wge`。256 KB まで |
| `fields` | 差し込み口の名前 → 当てる項目の名前。定義の `slot` とちょうど同じ名前を並べる |

- 見出し・文章の差し込み口には `text`・`choice`・`int`・`longtext` の項目、画像には `image`、ボタンには `url` の項目を当てられます。
- 値の無い項目の差し込み口は、その部品ごと表示しません。
- 置ける部品は決まっています（`Stack`・`Grid`・`Heading`（見出し 1 を除く）・`Text`・`Button`・`Image`・`Divider`・`Quote`・`List`・`ListItem` と文の中の部品）。画像はプラグインの `media/` のものだけです。
- 表示の形が使えないとき（プラグインを無効にした・項目が合わないなど）は、`display` を書かないときと同じ形（`view` のとおり）で表示され、「パーツ・レイアウト」の画面で知らせます。

詳しくは [display-templates.md](../design/display-templates.md) を見てください。

### フォームのルール（`rules`）

サイトのお問い合わせフォームが送信されたときの「〜したら〜する」を、1〜10 個書きます。形は、管理メニューの「お問い合わせ」の「フォームのルール」タブの画面で作るサイトのルール（`rules.json`）の `rules` と同じです。次はサーバーの試験の見本（`packages/server/fixtures/rules.json`）のルールです。

```json
{
  "id": "apply-to-stall",
  "label": "出展の申し込みをデータにする",
  "enabled": true,
  "on": { "form": "apply" },
  "if": { "all": [{ "field": "kind", "is": "equals", "value": "模擬店" }] },
  "do": [
    { "action": "notify", "subject": "出展の申し込み", "fields": ["name", "kind"] },
    { "action": "entry", "type": "stall", "map": { "name": "name", "category": "kind", "about": "message" } }
  ]
}
```

- `on.form` はフォームの名前（`<Form name="…">`）です。
- `if` は `all`（すべてに合う）か `any`（どれかに合う）のどちらか 1 つで、条件は「欄（`field`）・比べ方（`equals`・`contains`・`filled`・`empty`）・値」です。書かなければ、すべての送信が対象です。
- `do` の動作は 1〜3 個です。`notify` は、管理者が決めた宛先（お問い合わせの通知の宛先）にメールで知らせます。宛先はプラグインでは決められません。`entry` は、送信内容からデータの下書きを作成します（公開はしません。メールアドレスと電話番号の入力形式の欄はコピーしません）。
- 1 回の送信で送るメールは 1 通までです。サイトのルールが先に動きます。
- ルールは、フォームを受け付けるサイト（公開サイトのアドレスが設定されているサイト）でだけ動きます。
- 項目の一覧は `tools/schemas/rules.schema.json` にあります。

### 公開サイトのスクリプト（`scripts`）

閲覧者のブラウザで動くスクリプトを 1〜5 個書きます。サーバーに置くプラグインだけが持てます。

```json
"permissions": ["viewer-script"],
"scripts": [{ "file": "menu.js", "on": "nav" }]
```

- `file` はフォルダの直下の `.js`。1 つ 256 KB までです。
- `on` は入れるページです。`collection`（データの一覧のあるページ）、`nav`（開閉するメニューのあるページ）、`all`（サイトのすべてのページ。権限 `viewer-script-all-pages` も要ります）。
- 有効にすると、サーバーがファイルを公開サイトの `_wge/plugins/<id>/` にコピーし、そのページの `<head>` に読み込み元を絞る指定（CSP）と、中身のハッシュ（SRI）つきの `<script defer>` を書きます。コピーしたあとで書き換えられたファイルは、ブラウザが読み込みません。
- スクリプトは、WGE が書き出す HTML のクラスと `id` だけを手がかりに動かします。スクリプトが動かなくても、ページはそのまま読めるように作ります。
- 公開サイトのアドレス（`settings.php` の `siteUrl`）と違うホスト名（`www.` の有無など）でページを開くと、読み込み元の指定に合わずスクリプトは止まります。
- 例は同梱の `packages/plugins/nav-menu/menu.js` と `packages/plugins/collection-filter/filter.js` です。

### スタイル（`styles`）

公開サイトのすべてのページの `style.css` の最後に追加する CSS を 1〜3 個書きます（`[{ "file": "<名前>.css" }]`）。サーバーに置くプラグインだけが持てます。

- 1 つ 64 KB まで、規則 500 個までです。
- WGE が検査して書き直してから追加します。`@` で始まる規則は `@media` だけです（`@import`・`@font-face` は使えません）。`url()` など、ほかの場所から読み込む関数は使えません。使える関数は色・計算・グラデーション・グリッド・変形・フィルターなどです。バックスラッシュ（`\`）も使えません。
- 検査で断られると、その理由（「@ で始まる規則は @media だけです…」など）が確認の道具と画面に表示されます。

### 管理画面の画面（`adminUi`）

管理画面に、プラグイン自身の画面を 1 つ追加します。サーバーに置くプラグインだけが持てます。画面は WGE の画面と切り離した枠（どのオリジンでもない iframe）の中で動き、ログインの情報やほかの画面には触れません。WGE とは決まった API でだけやり取りします。

| 項目 | 決まり |
|---|---|
| `label` | 管理メニューの「プラグイン」のグループと、画面の見出しに表示する名前。1 行 20 文字まで。WGE の画面の名前（「セキュリティ」「サイト設定」など）と同じ名前は使えません |
| `who` | 開ける人。`admin`（既定。管理者だけ）・`publish`（編集者も）・`edit`（書き手も） |
| `scripts` | 画面の ES モジュール（フォルダの直下の `.mjs` か `.js`）。1〜5 個、1 つ 256 KB まで |
| `styles` | 画面の中だけに読む `.css`。0〜3 個、1 つ 64 KB まで |
| `drafts` | `true` なら、画面から自分のデータの種類のデータを下書きとして作成・保存できます（`types` が要ります） |

画面のモジュールは、最初に WGE の API を静的な `import` で読みます。

```js
import { wge } from '/editor/plugin-ui/_wge/api.mjs';

const { site, user, types } = await wge.context();
const list = await wge.entries.list('stall');
const one = await wge.entries.get(list[0].id);
await wge.entries.saveDraft(one.id, { ...one.values, name: '合成の店' }, one.revision);
wge.notify('保存しました');
```

| 操作 | 中身 |
|---|---|
| `wge.context()` | プラグインとサイトの名前・言語・種類、開いている人の役割、このプラグインのデータの種類 |
| `wge.entries.list(type)` | 自分のデータの種類のデータの一覧（1 種類 2,000 件まで） |
| `wge.entries.get(id)` | データ 1 件（項目の値と下書きの版） |
| `wge.entries.saveDraft(id, values, revision)` | 下書きを保存（`drafts` が要る）。公開はしません |
| `wge.entries.create(type, values)` | 新しいデータを下書きで作成（`drafts` が要る） |
| `wge.notify(text)` | 枠の下に 1 行の知らせを表示（200 文字まで） |
| `wge.resize(height)` | 枠の高さを頼む（120〜4,000 px） |

- 読めるのは、このプラグインのデータの種類のデータだけです。操作は、画面を開いた人の権限を超えません。断られた操作は `WgeError`（`reason` と `message`）で返ります。
- 1 つの要求の中で、同じオブジェクトや配列を 2 か所に使わないでください（コピーを渡します）。
- 画面で使える画像は、`media/` の直下のラスター画像（`.png`・`.jpg`・`.jpeg`・`.gif`・`.webp`。名前は英小文字か数字で始まる英小文字・数字・`_`・`-` の 64 文字まで）だけです。スクリプトからは `new URL('media/…', import.meta.url)` で指します。`crossorigin` を付けたスタイルや画像、CSS モジュール・JSON モジュール（`with {type: …}`）、`type="module"` でない `<script>` は読み込めません。
- 編集画面が `https://` でない（`localhost` などを除く）ときは、画面を開けません。

詳しくは [plugin-admin-ui.md](../design/plugin-admin-ui.md) を見てください。

> **注意**：v0.10.0 の `tools/check-plugin.php` は、管理画面の画面のファイル（`adminUi` の `scripts`・`styles` と、その画像）も「plugin.json に書かれていないため読み込まないファイル」として注意に出します。サーバーは読むので、この注意は気にしなくてかまいません。

> **注意**：v0.10.0 の `tools/plugin-dev.php`（開発用のサーバー）は、管理画面の画面を扱いません。画面を試すときは、開発用の単独の形（[開発環境・構成・テスト・配布物の作り方](20-developer.md)）にプラグインを置いて確かめてください。

## 開発の道具

### ひな形（`tools/new-plugin.php`）

```sh
php tools/new-plugin.php <id> [<作る場所>]
```

`<作る場所>/<id>/` に `plugin.json` と共通パーツの定義 1 つを作ります（作る場所を省くと、今のフォルダ）。同じ名前のフォルダがあれば何も書きません。

### 開発用サーバー（`tools/plugin-dev.php`）

```sh
php tools/plugin-dev.php <プラグインのフォルダ> [--port=8790] [--data=<フォルダ>]
```

- 手元に WGE のエディタと、ページのサイト（名前は「プラグインの開発」）を開きます。開発用のページは `http://127.0.0.1:8790/`、エディタは `/editor/`、サイトは `/site/` です。止めるときは Ctrl+C です。
- プラグインは、宣言した権限で自動で有効になります。ただし、公開サイトのスクリプトを持つプラグインは自動では有効にしません。エディタの「プラグイン」で権限を確認して有効にします。
- フォルダのファイルを保存すると、次の問い合わせ（1 秒ごと）でプラグインを読み直し、サイトのページを書き直します。サイトのページと開発用のページは自動で読み直されます。エディタは編集中の内容を失わないよう、「プラグインのファイルが変わりました」と「再読み込み」のボタンを表示します。
- プラグインが読めないときは、確認の道具と同じ文（`plugin.json の <場所>: <理由>`）を、開発用のページと各ページの下に表示します。
- データ（データベースとサイトのファイル）は `packages/server/data/plugin-dev/<id>/`（Git の対象外）か `--data` のフォルダに置きます。プラグインのフォルダの中には置けません。
- アカウントはありません。開ける人はだれでも保存・公開できるので、`127.0.0.1` の外に出さないでください（ほかのアドレスで待ち受ける `--listen-unsafe` は、ポートを `127.0.0.1` だけに公開したコンテナの中だけで使います）。

### 確認の道具（`tools/check-plugin.php`）

```sh
php tools/check-plugin.php <プラグインのフォルダ> [--json] [--preview=<フォルダ>] [--try=<送信内容の JSON>]
```

- サーバーと同じ読み方（同じコード）でフォルダを読み、読めるかどうかと、最初に見つけた問題を 1 つ表示します。直して、もう一度実行します。
- 読めたときは、画面からインポートできるか、追加するもの、管理者に表示される権限の言葉、注意（`plugin.json` に書いていないため読まないファイル、共通パーツが表示するほかのサイトのホスト名など）を表示します。
- 終わりの状態は、0 が読める、1 が読めない、2 が確認できない（フォルダが無い・引数の誤りなど）です。`--json` は同じ内容を JSON で出します（CI などで使えます）。
- `--preview=<フォルダ>`：共通パーツをページに置いたときの見本（`index.html`・`style.css`・画像）を、新しいか空のフォルダに書きます。ブラウザで開いて見ます。
- `--try=<ファイル>`：ルールを、フォームの送信内容で試します。メールは送らず、データも作りません。ファイルの形は `{"form": "<フォームの名前>", "values": {"<欄>": "<値>"}, "fieldTypes": {"<欄>": "email"}}` です（`fieldTypes` は省略できます）。

### JSON Schema（`tools/schemas/`）

`plugin.schema.json`・`types.schema.json`・`rules.schema.json` の 3 つがあります（Draft 7）。VS Code などのエディタで補完と確認に使えます。`plugin.json` には `$schema` を書けます。

```json
{
  "$schema": "../WebGenEngine/tools/schemas/plugin.schema.json",
  "version": 1,
  "id": "hello"
}
```

（上は `$schema` の書き方だけを示した断片です。`types.json` と `rules.json` には `$schema` を書けないので、エディタの設定で結び付けます。）

JSON Schema では確認できないもの（id とフォルダの名前が同じか、名前の重なり、`slots` と `.wge` の `slot` の対応など）があります。最後は必ず `check-plugin.php` で確認します。

## 入れ方と承認

入れ方は 2 通りです。画面の操作は [13-editions-data-plugins.md](13-editions-data-plugins.md) を見てください。

| 入れ方 | 置き場所 | 入れられるもの |
|---|---|---|
| サーバー管理者がサーバーに置く | データのフォルダの `plugins/<id>/`（レンタルサーバーでは `wge-<乱数>/data/plugins/<id>/`） | すべて |
| 管理者が管理メニューの「プラグイン」の「プラグインをインポート」で zip を選ぶ | データのフォルダの `plugins-added/<id>/` | スクリプト・スタイル・管理画面の画面を持たないものだけ。zip は 8 MB・200 ファイルまで、画面から入れられるのは 20 個まで |

- zip は、`plugin.json` のあるフォルダごと圧縮します。サーバーに置いたプラグインや WGE に同梱のプラグインと同じ id のものは、インポートできません。
- どちらも、管理者が「プラグイン」で権限を読み、「上の権限を許可して有効にする」を押すまで動きません。
- 有効・無効を切り替えると、公開中のページがすべて書き直されます。
- 同じ id の新しい版は、求める権限が同じならそのまま使われ、違えば承認し直すまで止まります（「上の権限を許可し直して有効にする」）。画面からのインポートでは、同じ id の zip を入れると更新になります。
- サーバーに置いたファイルを書き換えたときは、`php <公開フォルダ>/index.php --rebuild` で公開中のページを書き直し、スクリプトをコピーし直します。

## 設計書

| 設計書 | 中身 |
|---|---|
| [plugins.md](../design/plugins.md) | `plugin.json`・権限・有効にする流れ・状態・同梱のプラグイン・スクリプト・スタイル |
| [nocode-plugins.md](../design/nocode-plugins.md) | 共通パーツ・ルール・画面からのエクスポートとインポート・開発者の道具（§4.8） |
| [display-templates.md](../design/display-templates.md) | データ一覧の表示の形 |
| [plugin-admin-ui.md](../design/plugin-admin-ui.md) | 管理画面の画面と API |
| [rules.md](../design/rules.md)・[data.md](../design/data.md) | フォームのルールとデータの種類 |
