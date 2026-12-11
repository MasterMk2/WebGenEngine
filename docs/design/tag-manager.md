# Google タグ マネージャー（v0）

- 状態: 実装（2026-12-11、ブランチ `feat/tag-manager-20261211`）
- 実装
  - 書き出し器: `packages/source/js/render.mjs`・`packages/source/php/Renderer.php`（`head.tagManager` と CSP。rendering.md §5・§7.9）
  - サーバー: `Site.php`（値の検査・設定のファイルの中身）、`Editions.php`（`SETTINGS`・`checkSettings`。Google アナリティクスと両方は断る）、`Api.php`（どのページに書くか・`_wge/tag-manager.js` を書く・消す）、`Forms.php`（フォームの返事のページ）、`SiteAdmin.php`（`KEYS`・同じオリジンの断り）、`standalone-entry.php`・`trusted-front.php`（読み方）
  - 画面: `packages/editor/settings-core.mjs`・`settings.mjs`（サイトの設定）、`editions-core.mjs`（貼り付けから取り出す・検査）、`editions.mjs`（前段の画面「年のサイト」の設定のパネル）、`security-core.mjs`（セキュリティの画面の文）
  - 一式: `tools/build-rental.php`（`settings.php` のひな形と `README.txt`）
  - 試験: `test-tag-manager.php`（新しい試験）、`test-editions-admin.php`・`test-apache.php`・`test-standalone.php`・`test-analytics.php`（鍵の数）、共通テストデータ `fixtures/render/cases.json`、`editions-core.test.mjs`・`settings-core.test.mjs`
- 利用者の依頼（2026-12-11）: WGE で書き出している自分のサイトに Google タグ マネージャー（GTM）を入れたい。サイト固有の ID はエンジンに入れない（WGE は汎用の公開エンジン。試験と例は Google の案内の仮の値 `GTM-XXXXXXX` などを使う）
- 持ち主の決定（2026-12-11）: GTM を足す（analytics.md §10 の 8 への答え）。コンテナに入れるのは Google アナリティクス 4（GA4）だけの予定
- 出典（2026-12-11 に読んだ）
  - 設置のコード: Google のヘルプ「Install a web container」（https://support.google.com/tagmanager/answer/14847097 ）。今の形は `<script async src="https://www.googletagmanager.com/gtm.js?id=GTM-…"></script>` と、`dataLayer` を作って `gtag('js', new Date())` を積む小さなインラインのスクリプト。`<noscript>` の iframe は無い。置き場所は「`<head>` のできるだけ上」。前の形（インラインで `gtm.js` を差し込む `(function(w,d,s,l,i){…})(…,'GTM-…')` と、`<body>` の `<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-…">`）を入れたサイトは入れ直さなくてよい、とある。新しい形になった時期は依頼文による（2026 年 10 月）。ヘルプのページに日付は無かった
  - CSP: Google の案内（https://developers.google.com/tag-platform/security/guides/csp ）。`gtm.js` は `script-src`（`script-src-elem`）に `https://www.googletagmanager.com`。コンテナのコードのインラインの部分には nonce か `'unsafe-inline'`、カスタム JavaScript 変数には `'unsafe-eval'`、プレビューには `https://tagmanager.google.com` も要る。Google アナリティクスの `script-src-elem` は `https://www.googletagmanager.com`

## 1. 何をするか・しないか

する:

- サイトの設定に 1 項目足す。GTM のウェブコンテナの ID（`GTM-…`）
- 画面では、Google が出す設置のコードをそのまま貼り付けてよい。新しい形でも前の形でも、ID だけを取り出す（R2: 形式を手で打たせない）
- 公開ページの `<head>` のできるだけ上に、WGE が書くファイル `_wge/tag-manager.js`（`dataLayer` の用意）と、コンテナ（`gtm.js`）を読むタグを書く

しない:

- `<noscript>` の iframe（`ns.html`）。新しい形に無く、`<body>` に Google のものを書く仕組みも増やさない
- GTM の「環境」（`gtm_auth`・`gtm_preview` の付いたコード）。公開中のコンテナだけを読む。画面は環境のコードを貼られたら理由を言う（§6.2）
- `dataLayer` の名前を変えること（`&l=`）、2 つ以上のコンテナ、サーバー側のタグ付け（ほかのホストから `gtm.js` を読むこと）
- Google アナリティクスの測定 ID と両方（§4）
- プラグインの CSP のあるページで、コンテナのインラインのタグやカスタム JavaScript 変数を動かすための nonce・`'unsafe-inline'`・`'unsafe-eval'`（§3.5）
- 閲覧者の同意を取る窓と Consent Mode（analytics.md §1 と同じ。画面はプライバシーポリシーなどで知らせることを勧める一文だけ）

## 2. 設定の持ち方

| `site.json` の鍵 | 環境変数 | `settings.php` | 値 |
|---|---|---|---|
| `tagManager` | `WGE_SITE_TAG_MANAGER` | `siteTagManager` | コンテナ ID。`GTM-` と、大文字の英字か数字の 4〜20 文字 |

- 幅の理由: Google のヘルプは長さを決めていない。ヘルプの例の ID は、`GTM-` の後ろが英大文字と数字の 8 文字。古いコンテナには 6 文字のものがあると言われる（確かめていない）。だから測定 ID（analytics.md §2）と同じ 4〜20 文字の幅にした。小文字は断る（画面が大文字に直して送る）
- 文字の種類を絞ったので、HTML の属性・URL・CSP に別の指示を差し込めない（`&gtm_auth=…` のような続きも断る）
- `Editions::SETTINGS`・`SiteAdmin::KEYS`・`editions-core.mjs` の `SETTING_KEYS` に足した。だから単独の形（画面・`settings.php`・環境変数）と前段の形（エディションの `site.json`・最初のエディションの環境変数）の両方で読める。検査は `Editions::checkSettings` で、どの種類のサイトでも読む（ブログだけ・種類なしも）。答えの `google` に `tagManager`
- **運営者への注意**: `settings.php`・環境変数（前段の形では最初のエディションの環境変数、ほかのエディションは `site.json`）に測定 ID とコンテナ ID の両方を書くと、そのサイト（エディション）は配られない（§4）。GA4 からタグ マネージャーに移るときは、測定 ID を外すのとコンテナ ID を書くのを同じ変更で行い、`--rebuild` を流す
- 単独の形: 画面の値はデータのフォルダの `site.json`。`settings.php`（環境変数）の空でない値が先で、画面では読むだけ（site-settings.md §2 のまま）
- 前の版の WGE に戻すとき: エディションの `site.json` に `tagManager` の鍵があると、前の版は知らない鍵として読めない（そのエディションが 503）。戻す前に、その鍵を消す（editions.md §11 に書いた）。単独の形の `site.json` は前の版も知らない鍵を読み飛ばすので、そのまま戻せる（前の版は書かないだけ。公開フォルダの `_wge/tag-manager.js` は台帳に載ったまま残り、前の版の書き直しでページからは外れる）

## 3. 書き出し

### 3.1 書くページ

Google アナリティクス（analytics.md §3.2）と同じ。サイトのページ、見つからないときのページ（ファイルの道はサイトの根から）、ブログの記事と一覧（一覧は記事が 1 つでも公開されているときだけ）、カテゴリーとタグのページ、種類なしの `top`、フォームの返事のページ（`_wge/forms/`）。停止中のページ・案内ページ（前段の形）と、みんなに見せないページ（§3.4）には書かない。どのページかは `Api::googleHead` の 1 か所で決まり、Google アナリティクスと同じ道を通る。

### 3.2 書くもの・位置・順

```html
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
（プラグインの CSP の meta があるページは、ここに CSP）
<script src="_wge/tag-manager.js?v=0123456789abcdef" integrity="sha384-…"></script>
<script async src="https://www.googletagmanager.com/gtm.js?id=GTM-XXXXXXX"></script>
<title>…</title>
```

- **ページの中にスクリプトを書かない**。Google のコードのインラインの部分は、サーバーが書く小さなファイル `_wge/tag-manager.js` にした:

```js
// WebGenEngine: Google Tag Manager, from the site's settings (written by WebGenEngine; do not edit).
window.dataLayer = window.dataLayer || [];
function gtag() { dataLayer.push(arguments); }
gtag('js', new Date());
```

- 中身は Google のコードのインラインの部分と同じ。ASCII だけ。ID は入らない（`gtm.js` のアドレスにある）ので、どのコンテナでも同じバイト
- 順: **WGE のファイルを `async`・`defer` なしで、`gtm.js` のタグより前に置く**。Google のコードでは、インラインの部分が `gtm.js` より必ず先に走る（`gtag('js', …)` が積む時刻が、コンテナの始まりの時刻として使われると見られる。Google の文書では確かめていない）。`async`・`defer` の無い外のスクリプトは、読み終えて動くまでパーサーを止めるので、`gtm.js` の要素はそのあとでしか作られず、必ずあとに動く。ブラウザの先読みで `gtm.js` の取得が先に始まっても、動くのは要素が作られてから
  - 順を変えたときの GTM の動き（`gtm.js` が先に動いて、あとから `js` が積まれる）は確かめていない。だから Google の形と同じ順にした
  - Google アナリティクスのファイル（analytics.md §3.2）は `defer` で `<head>` の最後にある。`gtag.js` は `dataLayer` をいつ読んでもよい作りだから。GTM はそれと違う置き方にした
- 位置: **ビューポートの meta（あればプラグインの CSP の meta）のすぐ後ろ、`<title>` の前**
  - Google の案内が「`<head>` のできるだけ上」と言う
  - プラグインの CSP の meta より前には置けない。meta の CSP は、それより後ろで読むものにしか効かない
  - スタイルシート（サイトの CSS・Google Fonts）より前なので、WGE のファイルは CSS の読み込みを待たずに動く（スタイルシートの後ろにある同期のスクリプトは、その CSS を待つ）
  - 代わりに、`<head>` の頭にパーサーを止める要求が 1 つ増える。中身は 200 バイトほどの同じオリジンのファイルで、`?v=` があるのでキャッシュが効く。初めて開くページでは、その往復のぶん本文の表示が遅れる
  - Google アナリティクスと同じく `<head>` の最後に置く案は、CSS とフォントを読み終えるまでコンテナが始まらず、「できるだけ上」にならないのでやめた
- `integrity` に中身の SHA-384 を入れる。書いたあとで書き換えられたファイルは、ブラウザが動かさない（そのときコンテナは `js` の無い列で始まる）。`?v=` は中身の SHA-256 の頭 16 桁
- `gtm.js` には `integrity` を付けられない（中身を Google が変える）

### 3.3 ファイルの置き方

Google アナリティクスのファイル（analytics.md §3.2）と同じ作りで、`Api` の同じ関数（`writeGoogleFile`・`syncGoogleFiles`）が両方を扱う。

- ページのサイト: 書いたファイルの台帳（`site_files`、ページは `''`）に載せる。WGE が書いていない `_wge/tag-manager.js` があれば上書きせず、そのときはページにもコンテナのタグを書かない
- ブログだけ・種類なし: 台帳が無いので直に書く。WGE の 1 行目（上のコメント）で始まらないファイルは上書きも削除もしない
- いつ書くか: そのファイルを読むページを書くとき（要求ごとに 1 回）。何も公開していないサイトには書かない
- 消すとき: 全ページの書き直し（`rebuildSite`）で、コンテナ ID が無い・みんなに見せないなら消す
- Google アナリティクスからタグ マネージャーに乗り換えて保存すると、全ページの書き直しで `_wge/analytics.js` が消え、`_wge/tag-manager.js` が書かれる（試験で確かめた）

### 3.4 みんなに見せないページ（前段の形のエディション）

analytics.md §3.3 と同じ。準備中・検索避けだけ・非公開のエディションには書かず、前に書いた `_wge/tag-manager.js` は書き直しで消す。過去のエディションには書く（そのエディションの `site.json` の値）。

### 3.5 プラグインの CSP のあるページ

プラグインのスクリプトを読むページには CSP の meta（`script-src 読み込み元; object-src 'none'; base-uri 'none'`）がある。書き出し器は、`head.tagManager` があるときだけ、`script-src` に**決まった値だけ**を足す（analytics.md §3.4 と同じ作り）。

- `https://www.googletagmanager.com`（`gtm.js` のホスト。パスは絞らない。GA4 のタグ（Google タグ）も同じホストの `gtag/js` から読まれるため）
- サイトのファイル: 読み込み元がサイトの URL の `…/_wge/plugins/` なら、同じ場所の `…/_wge/tag-manager.js`（ファイル 1 つだけ）。読み込み元が `'self'` なら足さない
- 読み込み元が `…/_wge/plugins/` でも `'self'` でもないときは `E_SCRIPTS`（`scripts.source`）
- `connect-src`・`img-src` は足さない。この meta はそれらを決めていない（`default-src` が無い）ので止まらない

**この CSP のあるページで動かないもの**（Google の CSP の案内による。どれも本物では確かめていない）:

- カスタム HTML タグ（インラインのスクリプト。nonce か `'unsafe-inline'` が要る）
- カスタム JavaScript 変数（`'unsafe-eval'` が要る。CSP があると `undefined` になると案内にある）
- プレビュー（Tag Assistant。`https://tagmanager.google.com` が要る）
- ほかのホストからスクリプトを読むタグ（広告やほかの解析のタグなど）

CSP の無いページ（プラグインのスクリプトを読まないページ。今はほとんど）では、どれも動く。だから**同じコンテナでも、ページによって動くタグが違う**ことがある。持ち主の予定（コンテナに GA4 だけ）なら、GA4 のタグは `www.googletagmanager.com` から読まれるので、どのページでも動く見込み（§10）。nonce は静的な書き出しでは作れない。`'unsafe-inline'`・`'unsafe-eval'` を足すと、プラグインのために絞った CSP の意味がなくなるので足さない（§11 の 2）。

## 4. Google アナリティクスと両方を設定されたとき（AI の判断）

**どちらか一方だけにした。両方は断る。**

- 理由
  - 両方を書くと、1 つの `dataLayer` に `gtag('js')` が 2 回積まれる
  - 持ち主の予定どおりコンテナに GA4 を入れると、WGE の測定 ID と合わせて GA4 が 2 回読まれ、ページビューを二重に数える。1 つにまとめる案（`_wge/` のファイルを 1 つにして `js` を 1 回にする）でも、この二重は防げない
  - GA4 をコンテナで設定するのが GTM のふつうの使い方。WGE の測定 ID の欄は、GTM を使わない人のためのもの
- どこで断るか
  - `Editions::checkSettings`（どの形でも通る 1 か所）: 両方に値があれば誤り。鍵は `tagManager`、文は両方の設定の名前を言う（例 `siteTagManager (WGE_SITE_TAG_MANAGER) and siteAnalytics (WGE_SITE_ANALYTICS) cannot both be set: …`）。だから:
    - 画面（`POST /api/settings`）: 422 `site-settings`、`key: tagManager`。運営者が `settings.php` で片方を決め、画面がもう片方を足すときも同じ（重ねた値で調べるため）
    - 前段の画面（`POST /api/editions/{id}/settings`）: 同じく 422
    - `settings.php`・環境変数・エディションの `site.json` に両方: サイト（エディション）を配らない（ほかの誤った値と同じ。`--rebuild` は止まって設定の名前を言う）
  - 書き出し器: `head.analytics` と `head.tagManager` の両方は `E_HEAD`（`head.tagManager`）。サーバーが渡すことは無いが、念のため
- 画面の文: 保存の前に欄の下に「Google アナリティクスの測定 ID と一緒には使えません。Google アナリティクスはタグ マネージャーのコンテナの中で設定し、「Google アナリティクスの測定 ID」の欄を空にしてください。」（タグ マネージャーの欄。タグ マネージャーが `settings.php` で決まっているときは測定 ID の欄）。サーバーの 422 が来たときも、文に `analytics` があればこの文を出す（`settingsRefusal`）
- 乗り換え: 1 回の保存で測定 ID を空にしてコンテナ ID を入れれば通る（試験で確かめた）。画面は空の測定 ID も送る（送らない鍵は空と同じ）
- 同じオリジンの形で測定 ID が「止めている値」（analytics.md §4）として残っているときも両方とみなす。先に測定 ID を「削除」して保存してから入れる

## 5. 同じオリジンの形（単独の形）

analytics.md §4 と同じ断り。理由はアナリティクスより強い: **GTM のコンテナを公開できる人は、WGE に触らずに、任意のスクリプトを全公開ページで動かせる**（カスタム HTML タグ）。同じオリジンでは、そのスクリプトが公開ページを開いた管理者のブラウザで、管理画面と同じ権限で動く。

- サーバー: `POST /api/settings` で新しいコンテナ ID は 422 `site-settings`（`key: tagManager`、`SiteAdmin::TAG_MANAGER_REFUSED`「Google タグ マネージャーは、ここでは有効にできません。編集画面と公開サイトが同じアドレス（オリジン）にあるため、タグ マネージャーで公開したスクリプトが管理画面と同じ権限で動いてしまいます。…」）
- 答えの `analyticsAllowed` を、タグ マネージャーの欄にも使う（「Google のスクリプトが動いてよい置き方か」の意味。鍵は増やさない）
- 設定したあとで置き方が変わったとき: 値は残し、公開ページには書かない（`SiteAdmin::open` が Api と Forms に渡さない）。画面は値を読むだけで出し、横に「削除」。同じ値のまま送ればほかの項目を保存でき、違う値は 422、空はよい。`settings.php` の値も同じ（読むだけで、書かない）
- 判断は入口の `$viewerScripts`（プラグイン・アナリティクスと同じ）。コマンドライン（`--rebuild`・`--cron`）で編集画面のアドレスが分からないときは同じオリジンとして扱う（書かない）
- セキュリティの画面の文（`security-core.mjs`）の「アクセス解析」を「アクセス解析（Google アナリティクス・Google タグ マネージャー）」にした

## 6. 画面

### 6.1 設計メモ（既存の画面「サイトの設定」の「検索とアクセス解析」に足した）

- 種類・利用者・頻度は analytics.md §5.1 と同じ（管理の画面、サイトの管理者、設置のあと 1 回）
- 主要タスク: コンテナの設置のコードか ID を貼って保存（1 回）、外す（まれ）、GA4 から乗り換える（まれ）
- 動線: 一覧 →「サイトの設定」→ 欄に貼る →「保存」。貼った瞬間に ID を取り出して欄を書き換え、「貼り付けたものから「GTM-…」を取り出しました。」と言う
- 構造: 「検索とアクセス解析」のまとまりの最後（測定 ID の欄の下）に「Google タグ マネージャー」の欄。どの種類のサイトでも出す
- 説明: 「「GTM-」で始まるコンテナ ID か、タグ マネージャーの管理画面に表示される設置用のコードをそのまま貼り付けてください（以前の形のコードでもかまいません）。ID だけを取り出して、公開するすべてのページに書き込みます。Google アナリティクスとはどちらか一方だけです。タグ マネージャーを使うときは、Google アナリティクスをコンテナの中で設定し、上の測定 ID の欄は空にしてください。」
- 欄の下には、状態によらず「公開したページを開くと、閲覧者の端末が Google に接続し、コンテナに入れたタグ（Google アナリティクスなど）が閲覧の記録を Google やタグの送り先に送ります。プライバシーポリシーなどで、サイトを見る人に知らせることをおすすめします。」（測定 ID の欄の一文にならった。送り先はコンテナで決まるので「タグの送り先」とした）
- 状態: 空・入力・取り出した・保存した・使えない値（保存を押すと欄の下に赤字）・置き方で使えない（押せず理由）・止めている値（読むだけと「削除」。「「保存」を押すと、コンテナ ID を削除します。」）・設定ファイルで決まっている（読むだけ）
- 測定 ID の欄に `GTM-…` を貼ったときの文を、「使えない」から「これは Google タグ マネージャーのコンテナ ID（GTM- で始まるもの）です。「Google タグ マネージャー」の欄に貼り付けてください。」に変えた
- 見た目: 既存の部品と色のまま

### 6.2 貼り付けから取り出す（`editions-core.mjs` の `tagManagerFrom`）

- `GTM-…` だけ（大文字小文字を問わない）なら、送る値は大文字（手で打っているあいだは欄を書き換えない。測定 ID と同じ）
- 設置のコードからは、前後が英数字でない `GTM-` と英大文字か数字の 4〜20 文字を探す。新しい形の `gtm.js?id=GTM-…`、前の形の `'GTM-…'`（スクリプト）と `ns.html?id=GTM-…`（`<noscript>`）のどれでもよく、同じ ID が何回出ても 1 つ。取り出したら欄を書き換え、そう言う。1 行の欄に貼ると改行は消えるが、取り出しは変わらない
- 取り出さないもの（それぞれ理由を言う）: 違う ID が 2 つ（`several`）、`gtm_auth=`・`gtm_preview=` のある環境のコード（`env`。`&amp;` で書かれていても）、`G-`（Google アナリティクスの欄へ案内する）・`UA-`・`AW-`
- 送る値・検査は、測定 ID と同じ `searchValue`・`searchProblem`（鍵ごとの表 `PASTED` にした。前は「`verification` でなければ測定 ID」の二択だった）

### 6.3 前段の画面「年のサイト」の設定のパネル（`editions.mjs`）

- 同じ欄を測定 ID の下に足した。貼り付けから取り出すのも同じ。説明に「公開範囲が「公開」のあいだ書く」ことと、Google アナリティクスとどちらか一方だけ、閲覧者のデータの一文を入れた
- `SETTING_KEYS` に足したので、パネルの保存で鍵が消えない

## 7. 前段の形（`trusted-front.php`）

analytics.md §6 と同じく両方の形で読む。最初のエディションは環境変数 `WGE_SITE_TAG_MANAGER`、ほかはエディションの `site.json` の `tagManager`。見せ方が「公開」のエディションにだけ書く。写して作ったエディションは写し元の値を引き継ぐ。

## 8. 設定しないとき（main と同じであること）

- 書き出し器: `head.tagManager` が無ければ、ページは 1 バイトも変わらない。共通テストデータの前からの 756 件が、JS と PHP 8.3.36 でそのまま通った（足したのは 35 件）
- サーバー: 前からの試験（`test-analytics.php`・`test-standalone.php`・`test-editions-admin.php`・Apache）は、設定の答えの鍵の数（10 → 11）と最初のエディションの設定の並びを直しただけで通った。`test-tag-manager.php` で、設定して外すと、サイトのすべてのファイルと台帳が設定する前と 1 バイトも同じになることを確かめた
- 答えが変わるのは、設定の答え（`GET|POST /api/settings`・`GET /api/editions/{id}/settings`）に鍵 `tagManager`（空）が増えることだけ
- analytics.md §7 のような、main と筋書きを流して公開フォルダを比べることはしていない

## 9. 確かめたこと（2026-12-11）

- 共通テストデータ: 35 件を足した（書く 9 件・断る 26 件。位置（CSP の後ろ・`<title>` の前）、CSP（`'self'`・サイトのフォルダ・ポート付き）、根からの道、4 段下、`null` は無いのと同じ、ID の形（測定 ID・小文字・属性を閉じる・短い・長い・環境の続き）、ファイル（Google アナリティクスのファイル・プラグインのフォルダ・ほかのホスト・アドレス・版なし・5 段下・`.` のフォルダ・sha256）、項目の多い・少ない・ID だけ・空の並び、Google アナリティクスと両方、検査の順（`analytics` → `tagManager` → `structuredData`・知らない項目。両方の断りは知らない項目のあと。`scripts` が `head` より先））。JS（Node 22）と PHP 8.3.36 で 791 件が通った
- PHP（WSL の Docker、`--pull never`、php:8.3-apache 8.3.36）
  - `test-tag-manager.php` 97 件（新しい試験）: 値の検査（鍵と名前、どの種類でも、幅、断る 10 通り、断りの文が設定の名前を言う、両方は鍵 `tagManager` で両方の名前、誤った値が先）、ファイルの中身（ID が無い・ASCII）と `integrity`、ブログ・開閉するメニュー・フォーム・見つからないときのページのあるサイトで、何も公開していなければ何も書かないこと、位置（ビューポートの後ろ・`<title>` の前、CSP の後ろ）、深さ 0・1・2 と根からの道、CSP、すべてのページでファイルがコンテナより前に 1 回・ページの中にスクリプトが無い・`<noscript>` が無い、サイトマップに入らない、コンテナを変えるとページだけ変わる、Google アナリティクスとの乗り換えで互いのファイルが入れ替わる、外すと 1 バイトも前と同じ、WGE が書いていないファイル、1 ページの公開でファイルが書かれる、エディションの 3 つの扱い、ブログだけ・種類なし、画面（同じオリジンで 422、形の違う ID、両方を 1 回で送ると 422、測定 ID のあるところに足すと 422、1 回の保存での乗り換え、止めている値と「削除」、`settings.php` の値と画面のもう片方で 422（両向き））、入口のコマンドライン（別のオリジン・アドレスが分からない・同じオリジン・`WGE_SAME_ORIGIN_SCRIPTS`・誤った ID・両方）
  - `test-editions-admin.php` 231 件（10 件足した）: エディションの `site.json` に、形の違う ID と両方は 422、準備中は書かない、公開にすると書く、検索避けに戻すと消える、最初のエディションの環境変数で `--rebuild` が書く・両方で止まる・外す
  - `test-analytics.php` 110・`test-standalone.php` 906（鍵の数を直しただけ）
- Apache（`test-apache.sh`、php:8.3-apache）: 書き換えあり 323・ヘッダーなし 19・書き換えなし 51、失敗 0。足したのは 3 件: B（同じオリジン）でコンテナ ID が 422、D（別のオリジン）でファイルとコンテナのタグが `<title>` の前に書かれ、Apache が `_wge/tag-manager.js` をスクリプトとして配り、その SHA-384 がページの `integrity` と同じこと、外すと何も残らないこと
- JS: エディタ 1008 → 1011（`editions-core.test.mjs` 2・`settings-core.test.mjs` 1。前からの 4 件は鍵の並びと数を直した）
- 壊した複製で試験が落ちること（14 通り。結果は §9.1）
- ブラウザ（Node の Playwright 1.62.1、Chromium（headless shell 1255）。PHP の試験と同じ作りで書いたサイトを手元の静的なサーバーで配った。`https://www.googletagmanager.com/**` は手元の小さなスクリプトで返し、そのスクリプトが動いた時点の `dataLayer` を記録した。ほかの外への要求はすべて止めた）。19 件が通った
  - トップ（CSP なし、1280px）・開閉するメニューのページ（CSP あり、375px・タッチ）・見つからないときのページ（`/a/b/nowhere.html` に 404 で出る）のどれでも: `_wge/tag-manager.js` → `gtm.js` の順に要求が出る、コンテナ（の代わり）が 1 回動き、**動いた時点で `dataLayer` に `js` がすでにある**、`gtag` が関数、CSP の違反 0、コンソールの誤り 0（見つからないときのページの 404 の 1 行を除く）、ページの中のスクリプト 0、外への要求はほかに無い
  - メニューのページ: CSP が `script-src http://127.0.0.1:8861/_wge/plugins/ http://127.0.0.1:8861/_wge/tag-manager.js https://www.googletagmanager.com; …`、メニューのボタンをタップすると開く（プラグインのスクリプトも同じ CSP で動く）
  - 対照: 書き出し器の CSP にタグ マネージャーを足さない壊した複製で書いたサイト（127.0.0.1:8862）のメニューのページでは、`_wge/tag-manager.js` と `gtm.js` の両方が `securitypolicyviolation` になり、コンテナは動かなかった。確かめ方が CSP の止めを見分けられる
- ブラウザで画面「サイトの設定」（同じ Playwright と Chromium。編集画面を Docker の PHP の組み込みサーバー（127.0.0.1:8871、二段階認証は任意）で動かし、サイトのアドレスは別のオリジン（127.0.0.1:8872）とした。外への要求はすべて止めた）。1280px と 375px（タッチ）で 25 件が通った
  - 答えに `tagManager` があり、`analyticsAllowed` が真。「検索とアクセス解析」に「Google タグ マネージャー」の欄（ラベルで引ける）、説明に「どちらか一方」、閲覧者のデータの一文
  - 前の形の設置のコードを 1 行にして貼ると、欄が `GTM-XXXXXXX` になり「貼り付けたものから「GTM-XXXXXXX」を取り出しました。」
  - 測定 ID も入れて「保存」を押すと、タグ マネージャーの欄の下に赤字で「Google アナリティクスの測定 ID と一緒には使えません。…」、下に「入力内容に誤りがあります。…」、サーバーの設定は変わらない（`hash` が同じ）
  - 測定 ID を空にして保存すると「サイト設定を保存しました。まだ公開したページが無いため、Search Console とアクセス解析・タグ マネージャーのタグは、ページを公開したときに書き込みます…」、読み直しても ID がある
  - 測定 ID の欄にコンテナのコードを貼って保存すると、その欄の下に「これは Google タグ マネージャーのコンテナ ID（GTM- で始まるもの）です。「Google タグ マネージャー」の欄に貼り付けてください。」
  - 横のはみ出し 0、コンソールの誤り 0。画面写しを目で見て、欄・赤字・説明の並びが測定 ID の欄と同じ作りであることを確かめた
  - 置き方で使えない（同じオリジン）・止めている値・設定ファイルで決まっている状態は、ブラウザでは開いていない（部品の試験 `settings-core.test.mjs` とサーバーの試験だけ）

### 9.1 壊した複製

壊した複製（`packages/` を写して 1 か所だけ変えたもの）で、関係する試験を流した。どれも落ちた（php:8.3-apache 8.3.36、Node 22）。

| 壊したところ | 落ちた試験 |
|---|---|
| PHP の書き出し器の CSP にタグ マネージャーを足さない | 共通テストデータ 7 件、`test-tag-manager.php` 3 件 |
| JS の書き出し器の CSP に足さない | 共通テストデータ 7 件 |
| JS で WGE のファイルに `defer` を付ける（コンテナが先に動きうる） | 共通テストデータ 8 件 |
| PHP で `<title>` の前の 2 行（WGE のファイルとコンテナ）を書かない | 共通テストデータ 8 件、`test-tag-manager.php` 30 件 |
| PHP の書き出し器が両方を受ける | 共通テストデータ 2 件 |
| `checkSettings` が両方を受ける | `test-tag-manager.php` 6 件、`test-editions-admin.php` 2 件（このときは書き出し器の断り「`E_HEAD head.tagManager`」でページが書けなくなった。書き出し器の断りが二重の守りとして働く） |
| 同じオリジンの断りを外す | `test-tag-manager.php` 5 件 |
| 止めている値を書く | `test-tag-manager.php` 3 件 |
| みんなに見せないページにも書く | `test-tag-manager.php` 1 件、`test-editions-admin.php` 2 件 |
| 外してもファイルを消さない | `test-tag-manager.php` 10 件 |
| フォームの返事のページに書かない | `test-tag-manager.php` 8 件 |
| 画面: 小文字の `gtm-` を大文字にしない | `editions-core.test.mjs`・`settings-core.test.mjs` で 2 件 |
| 画面: 両方を通す | 同じく 2 件 |
| 画面: ブログだけのサイトで欄を出さない | `settings-core.test.mjs` 2 件 |

## 10. 確かめていないこと

- 実際の Google: 本物の `gtm.js` が動くか、コンテナに入れた GA4 のタグ（Google タグ）が `www.googletagmanager.com` から読まれて送信できるか（CSP のあるページでも）、GA4 のレポートに数が出るか、ページビューが 1 回だけ数えられるか
- Google の新しい設置のコードになった時期（依頼文の「2026 年 10 月」。ヘルプのページに日付は無かった）と、インラインの部分を外のファイルにしても GTM の「Container Loaded」などの引き金が同じに動くか（順は Google の形に合わせたので、同じ見込み）
- プラグインの CSP のあるページで、カスタム HTML タグ・カスタム JavaScript 変数・プレビューが止まること（Google の案内を読んだだけ）
- 前段の画面「年のサイト」の設定のパネルをブラウザで開くこと（部品の試験と、前段の道の試験だけ）。画面「サイトの設定」の、同じオリジン・止めている値・設定ファイルで決まっている状態
- Chromium 以外のブラウザ（Safari の CSP の meta と SRI）、スマートフォンの実機
- レンタルサーバーの実機（Apache の下の `php:8.3-apache` の B・D まで）
- PHP 8.4・8.5 と全体の試験（`test-docker.sh` の一式）は手元では回していない（RESUME の 2026-12-10 の決まり。CI で回る）
- 前段の形の非公開（`/_view/` の見せる道）・停止中・入れ替え（analytics.md §9 と同じ。コードは同じ道を通る）
- フォームの返事のページ（`Forms`）は、WGE が書いていない `_wge/tag-manager.js` があっても、そのファイルを指したまま書く（analytics.md §9 と同じ。`integrity` が合わないのでブラウザは動かさず、コンテナだけが読まれる）

## 11. 持ち主の判断を待つこと

1. **Google アナリティクスと両方は断る**ことにした（§4。AI の判断）。両方に値があるサイトは配られない（画面は保存の前に断る）。1 つにまとめて両方を許す（`js` を 1 回にする）か
   - **推奨で決定（2026-12-12、持ち主の指示「判断系は一旦お勧めで進めよう」）：Google アナリティクスと両方は断る（今の形。§4 で、まとめる案でもページビューの二重は防げないとした）**
2. **プラグインの CSP のあるページでは、コンテナのカスタム HTML タグ・カスタム JavaScript 変数・プレビューが動かない**（§3.5）。GA4 だけなら困らない見込み。ほかのタグを入れることになったら、そのページだけ動かないことを画面で言うか、CSP の扱いを考え直すか
   - **決めていない（2026-12-12）：推奨が書かれていない**（§3.5 は `'unsafe-inline'`・`'unsafe-eval'` を足さないとしたが、画面で言うかは書いていない）。今の形（CSP は広げず、画面でも言わない）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
3. **GTM のコンテナを公開できる人は、WGE の管理者でなくても、全公開ページに任意のスクリプトを入れられる**。foundation.md §1 の「公開ページで動くスクリプトは運営者が置いたものだけ」の例外が、Google アナリティクス（決まったタグ）より大きく広がる。だれが GTM のアカウント（コンテナの公開の権限）を持つかは WGE の外で決まる。管理者のアカウントが奪われると、別のコンテナ ID にされて任意のスクリプトを入れられる（運営者は `settings.php` に値を書けば画面から変えられなくできる）。運営者が GTM そのものを禁じる設定を足すか（analytics.md §10 の 2 と一緒に）
   - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（禁じる設定は無い。運営者は `settings.php` に値を書けば画面から変えられなくできる）のまま。持ち主に聞く（analytics.md §10 の 2 と一緒に。owner-calls-2026-12-12.md §3）
4. 書く位置を `<head>` の頭にした（§3.2）。パーサーを止める小さな要求が 1 つ増える。`<head>` の最後（Google アナリティクスと同じ）にするか
   - **推奨で決定（2026-12-12、持ち主の指示「判断系は一旦お勧めで進めよう」）：ビューポートの meta（あればプラグインの CSP の meta）のすぐ後ろ、`<title>` の前に書く（今の形。§3.2 で `<head>` の最後に置く案はやめたとした）**
5. `<noscript>` の iframe は書かない（§1。新しい形に無い）。スクリプトの動かない閲覧者の数を GTM で取りたいか
   - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（`<noscript>` の iframe は書かない）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
6. 環境（`gtm_auth`・`gtm_preview`）のコードは断る（§6.2）。準備中のエディションに GTM の環境を使いたいか（今は準備中には何も書かない）
   - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（環境のコードは断り、準備中のエディションには何も書かない）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
7. 閲覧者の同意の窓・Consent Mode は無い（analytics.md §10 の 3 と同じ）
   - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（同意の窓・Consent Mode は無い）のまま。持ち主に聞く（analytics.md §10 の 3 と同じ。owner-calls-2026-12-12.md §3）
