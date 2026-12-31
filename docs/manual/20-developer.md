# 開発環境・構成・テスト・配布物の作り方

この章では、WebGenEngine（以下 WGE）のリポジトリを手元で動かす方法、試験の回し方、配布物（レンタルサーバー向けの一式・インストーラー・署名つきの更新・移行用の WordPress プラグイン）の作り方を説明します。
読者は WGE の開発者と、配布物を自分で作るサーバー管理者です。サイトを運営するだけなら、この章は読まなくてかまいません。
コマンドはリポジトリのいちばん上のフォルダで実行します。

## リポジトリの構成

| 場所 | 中身 |
|---|---|
| `packages/source/` | ページのソースの読み書きと、HTML・CSS の書き出し。JS（`js/`）と PHP（`php/`）の 2 つの実装があり、どちらも `schema.json`（部品の定義）を読みます。`fixtures/` は両方の実装に通す共通テストデータ、`differential/` は無作為のソースで両者を比べる試験です |
| `packages/editor/` | ブラウザで動く管理画面とエディタ（ES モジュール。ビルドの手順はありません）。画面の言葉は `words/ja/*.json`・`words/en/*.json`、試験は `*.test.mjs` |
| `packages/server/` | PHP の保存先・公開・ログイン・予約・バックアップ・フォーム・インポート・自動更新など。入口は `standalone-entry.php`（単独の形）。`test*.php` がサーバーの試験です |
| `packages/plugins/` | WGE に同梱のプラグイン（`collection-filter`「一覧の絞り込み」、`nav-menu`「メニューの開閉」） |
| `packages/wp-exporter/` | WordPress に入れる移行用プラグイン（WebGenEngine Exporter）。テーマの見た目と主要なプラグインのデータをエクスポートします |
| `packages/pqcrypto-compat/` | ML-DSA（耐量子の署名）を確認するための、paragonie/pqcrypto_compat の一部（中身は手を加えていません。更新の署名・パスキー・外部ログインで使います。[post-quantum.md](../design/post-quantum.md)） |
| `tools/` | 配布物を作る道具（`build-rental.php`・`build-installer.php`・`build-update.php`・`build-wp-exporter.mjs`）、インストーラーのひな形（`installer.php`）、サーバー診断（`diagnose.php`）、プラグインの道具（`new-plugin.php`・`check-plugin.php`・`plugin-dev.php`・`schemas/`） |
| `docs/` | 要件（`requirements.md`）、設計（`design/`）、調査（`research/`）、このマニュアル（`manual/`） |
| `.github/workflows/test.yml` | CI の定義 |

ファイルの改行はすべて LF です（`.gitattributes` の `eol=lf`）。共通テストデータがバイト単位で比べるためです。

> **ヒント**：ルートの `Dockerfile` は、ポータル（ログインと中継を受け持つ手前のアプリ）の後ろで動かす形のイメージです。このマニュアルが扱う単独の形（レンタルサーバーに置く形）では使いません。

## 公開の仕組み

WGE のページは、画面で編集した内容も「読めるソース」（`<Section>`・`<Heading>` のような形。[21-source-format.md](21-source-format.md)）として保存されます。公開すると、サーバーがソースを静的な HTML として公開サイトのフォルダに書き出します。閲覧者がページを開くときに PHP は動きません。

1. エディタがソースを読み（`packages/source/js/source-format.mjs`）、プレビューを JS の書き出し器（`render.mjs`）で描きます。
2. 保存すると、サーバーが同じソースを PHP の実装（`php/SourceFormat.php`）で読み直して確認します。
3. 公開すると、PHP の書き出し器（`php/Renderer.php`）が HTML を書き、テーマから `style.css` を作ります。共通パーツ（ヘッダー・フッターなど）は、このときに展開されます。

JS と PHP の実装が同じ結果を返すことは、共通テストデータ（`packages/source/fixtures/*.json`）と、無作為のソースで比べる試験（`packages/source/differential/`）で確認しています。部品や属性を追加するときは `schema.json` を直し、両方の実装と共通テストデータをそろえて直します。

詳しくは [source-format.md](../design/source-format.md)（ソースの形式）と [rendering.md](../design/rendering.md)（書き出し）を見てください。

## 必要なもの

| もの | 版・条件 | 使う所 |
|---|---|---|
| Node.js | 22（CI と同じ） | エディタの試験、共通テストデータ（JS）、`serve.mjs`、`build-wp-exporter.mjs` |
| PHP | 8.3 以上。拡張 `mbstring`・`pdo_sqlite` | サーバーの試験、共通テストデータ（PHP）、`tools/` の PHP の道具 |
| PHP の拡張（試験をすべて回すとき） | `dom`・`xmlreader`・`openssl`・`sodium`・`curl` | WordPress のインポート、メール、パスキー、更新の試験。`build-update.php` で 0.10.0 までの版のための署名（Ed25519）を足すときにも `sodium` が要ります |
| Docker | `php:8.3-apache` などのイメージ | ログインつきの開発用サーバー、複数の PHP の版での試験、Apache の試験 |
| Python | 3 と Playwright（Chromium つき）。マニュアルの PDF には `markdown-it-py` も | マニュアルの PDF（`build-manual-pdf.py`）、移行用プラグインの試験 |

Docker を使うスクリプトは、どれも `--pull never` でイメージを動かします。足りないイメージは取りに行かずにエラーになるので、先に `docker pull php:8.3-apache` のように取得しておきます。

> **注意**：Windows では、Docker を使うスクリプト（`*.sh`）を WSL の中で動かします。PowerShell からは `wsl -d Ubuntu -- sh packages/server/run-dev-standalone.sh` のように、`wsl -d <ディストリビューション名> --` を前に付けます。

## 開発で動かす

### エディタだけを動かす

サーバーを使わず、エディタだけをブラウザで試せます。保存先はブラウザの中（`localStorage`）です。

```sh
node packages/editor/serve.mjs
```

`http://127.0.0.1:8765/editor/` を開きます。ポートを変えるときは `node packages/editor/serve.mjs 8800` のように引数で渡します。

### ログインつきで動かす（単独の形）

レンタルサーバーに置いたときと同じ入口（`standalone-entry.php`）を、Docker の PHP の組み込みサーバーで動かします。ログイン・役割・予約・バックアップなどを試せます。

1. イメージを取得します：`docker pull php:8.3-apache`
2. 開発用サーバーを起動します（前面で動き続けます）：

   ```sh
   sh packages/server/run-dev-standalone.sh
   ```

3. 別の端末で、最初の管理者を作ります。パスワードは画面に表示されない形で 2 回聞かれます。

   ```sh
   docker exec -it wge-standalone-8770 php packages/server/standalone-entry.php --add-admin admin
   ```

4. `http://127.0.0.1:8770/editor/` を開き、作った管理者でログインします。
5. サイトの種類（「ホームページ」「ブログ」「ホームページとブログ」）と名前を画面で決めます。

- ユーザー名は英小文字・数字・`-`・`_` の 32 文字まで、パスワードは 12 文字以上・72 バイトまでです。
- 最初の管理者は画面からも作れます。データのフォルダ（下の表）に `first-admin.txt` を作り、20 文字以上のセットアップ用パスフレーズを 1 行で書いてから、ログインの画面の「最初の管理者を作成」を開きます。
- 開発用のこの入口だけは、2 段階認証が任意（`optional`）です。本番と同じく必須にするときは、`WGE_SECOND_FACTOR=required` を付けて起動します（例：`env WGE_SECOND_FACTOR=required sh packages/server/run-dev-standalone.sh`）。
- メールは送信されません。PHP の `mail()` に渡されたものは、データのフォルダの `mail/` に残ります。お問い合わせフォームとその通知を試すときは、`WGE_SITE_URL`（公開サイトのアドレス）と `WGE_MAIL_FROM`（差出人）を環境変数で渡します。
- 公開したページはデータのフォルダの `site/` に書き出されますが、この開発用サーバーは公開サイトを配りません。公開サイトをブラウザで見るときは、下の「Apache の下で試す」を使います。
- 止めるときは Ctrl+C です。コンテナが残ったときは `docker rm -f wge-standalone-8770` で消します。

引数は `sh packages/server/run-dev-standalone.sh [イメージ] [ポート] [ブログの名前] [サイトの名前]` です（既定は `php:8.3-apache`・`8770`）。ブログの名前に `-` を渡すとブログなしになります。データのフォルダは引数で変わります（どれも Git の対象外です）。

| 起動のしかた | データのフォルダ |
|---|---|
| 引数なし（サイトの種類は画面で決める） | `packages/server/data/standalone/` |
| サイトの名前だけ | `packages/server/data/standalone-pages/` |
| ブログの名前だけ | `packages/server/data/standalone-blog/` |
| 両方 | `packages/server/data/standalone-site-blog/` |

ポートは `127.0.0.1` だけに公開されます。コマンド行の道具（`--rebuild`・`--cron`・`--reset-2fa <ユーザー名>` など）も、`--add-admin` と同じく `docker exec` で `standalone-entry.php` に渡せます。使える道具の一覧は `packages/server/standalone-entry.php` の冒頭の注釈にあります。

### ログインの無い開発用サーバー

```sh
sh packages/server/run-dev.sh
```

`http://127.0.0.1:8766/editor/` で開きます（公開サイトは `/site/`）。アカウントが無く、開いた人はだれでも保存・公開できます。`127.0.0.1` の外に出さないでください。ポータルの後ろの形と同じ読み方をするため、プラグインの共通パーツやルールは読みません。

### Apache の下で試す

```sh
sh packages/server/test-apache.sh --serve
```

`tools/build-rental.php` で作った一式を、レンタルサーバーと同じいくつかの置き方で Apache の下に並べ、`127.0.0.1:8081`〜`8087`・`8101`〜`8102` で開けるようにします。セットアップ用パスフレーズは、コンテナの中のデータのフォルダの `first-admin.txt` にあります。止めるときは `docker rm -f wge-rental-dev` です。それぞれのポートの置き方は、スクリプトの冒頭の注釈にあります。

### プラグインの開発用サーバー

`php tools/plugin-dev.php <プラグインのフォルダ>` で、保存するとすぐ反映される開発用サーバーが動きます。[22-plugin-development.md](22-plugin-development.md) を見てください。

## 試験

### よく回すもの

```sh
node packages/source/js/run-fixtures.mjs
php packages/source/php/run-fixtures.php
node --test packages/editor/*.test.mjs
php packages/server/test.php
```

| コマンド | 中身 |
|---|---|
| `node packages/source/js/run-fixtures.mjs` | 共通テストデータを JS の実装に通す |
| `php packages/source/php/run-fixtures.php` | 同じ共通テストデータを PHP の実装に通す |
| `node --test packages/editor/*.test.mjs` | エディタの試験（DOM を使わない判断の部分） |
| `php packages/server/test.php` | 保存の API の試験（ほかの試験ファイルからも読まれる、いちばん大きな試験） |
| `php packages/server/test-<名前>.php` | 機能ごとのサーバーの試験（例：`test-standalone.php`・`test-forms.php`・`test-update.php`） |

CI と同じく、PHP の試験は `php -d error_reporting=-1 -d display_errors=1 packages/server/test.php` のように、警告もすべて出して回すことを勧めます。

> **ヒント**：`test-passkey-authenticator.php` と `test-db-open.php` は試験の部品で、単独では回しません。`test-review.php`・`test-titles.php` は `test.php` から、`test-plugin-styles.php`・`test-raw-html.php` は `test-standalone.php` から読まれます。

### 複数の PHP の版で回す

```sh
sh packages/server/test-docker.sh
sh packages/source/php/run-docker.sh php:8.3-apache php:8.5-cli-alpine
```

`test-docker.sh` は、サーバーの試験の多くを Docker の `php:8.3-apache` と `php:8.5-cli-alpine` で続けて回します（イメージは引数で変えられます）。`run-docker.sh` は共通テストデータ（PHP）を、渡したイメージで回します。

> **注意**：`test-docker.sh` は、CI で回している試験のうち `test-standalone-editions.php`・`test-words.php`・`test-plugin-tools.php`・`test-preview-links.php`・`test-busy-writes.php`・`test-publish-together.php`・`test-year-check.php`・`test-db-upgrade.php` を含みません。これらは個別に回します。`test-db-upgrade.php` は、前の版のツリーを環境変数 `WGE_UPGRADE_FROM` で渡したときに動きます（CI は `packages/server/fixtures/upgrade-from.txt` のコミットを `git archive` で取り出しています）。

### Apache とインストーラー

```sh
sh packages/server/test-apache.sh
sh packages/server/test-installer.sh
```

`test-apache.sh` は、一式をレンタルサーバーの置き方で Apache の下に並べ、配るべきものと断るべきもの（WGE のフォルダ・設定・データ）をブラウザと同じように取りに行って確認します。`mod_headers`・`mod_rewrite` を止めたときも確認します。`test-installer.sh` は 1 ファイルのインストーラーを同じように通しで使います。どちらも WSL の中で `php:8.3-apache` を使います。

### JS と PHP の食い違いを探す

```sh
sh packages/source/differential/run.sh 2000 1
```

無作為に作ったソースと編集を、JS と PHP の両方に通して結果を比べます。引数は件数・乱数の種・イメージ・`small` です。`small` を付けると部品の数と入れ子の上限を下げ、上限に当たったときの一致も確認します。Node.js と Docker が要ります。

### CI で回しているもの

CI（`.github/workflows/test.yml`）は、main へのプッシュとプルリクエストで次を回します。Markdown のファイル（`*.md`）だけを変えたときは回りません。

| ジョブ | 環境 | 中身 |
|---|---|---|
| `js` | Node.js 22 | 共通テストデータ（JS）、エディタの試験 |
| `php` | PHP 8.3・8.4・8.5 | 共通テストデータ（PHP）、サーバーの試験の各ファイル、前の版のデータベースを開く試験、入口と配布物の道具の構文の確認（`php -l`） |
| `mysql` | MariaDB 10.5・10.11、MySQL 8.0・8.4（PHP 8.3）。ほかに MariaDB 10.11 と PHP 8.4、MySQL 8.4 と PHP 8.5 の組み合わせ | MySQL の層の試験と、両方のデータベースで回す試験。データベースは環境変数 `WGE_TEST_MYSQL` で渡します |
| `apache` | `php:8.3-apache` のコンテナ | `test-apache.sh --here`・`test-installer.sh --here` |
| `installer-old-php` | `php:7.0-cli-alpine` | PHP 8.3 で作ったインストーラーを PHP 7.0 で開き、版が足りないことを知らせるページになることを確認する |

PHP の拡張は、`mbstring`・`pdo_sqlite`・`dom`・`xmlreader`・`openssl`・`sodium`・`curl`（`mysql` ジョブはさらに `pdo_mysql`）を入れ、OPcache の JIT は切っています。

### 移行用プラグインの試験

`packages/wp-exporter/tests/run-wp.sh` は、Docker で WordPress を立てて移行用プラグインを通しで試す、手元専用の試験です（CI では回していません）。引数 `latest`（WordPress の最新と PHP 8.3）と `min`（WordPress 6.0 と PHP 7.4）があります。使い方はスクリプトの冒頭の注釈にあります。

## 配布物を作る

### レンタルサーバー向けの一式

```sh
php tools/build-rental.php <出力先>
```

出力先は、無いフォルダか空のフォルダにします。次のものができます。

| 出力 | 中身 |
|---|---|
| `public/` | 編集画面の公開フォルダに置く `index.php` と `.htaccess` |
| `wge-<乱数>/` | WGE の本体・`settings.php`（設定のひな形）・`data/`。配ったファイルの一覧 `checksums.json` も入ります（管理画面の「セキュリティ」がこれと照らします） |
| `README.txt` | 置き方の説明（FTP で置くとき用） |

- 既定では `wge-<乱数>/` を公開フォルダの外（1 つ上）に置く前提です。公開フォルダの外に置けないサーバーでは `--inside` を付けると、`public/` の中に入ります（どちらでも、そのフォルダの `.htaccess` がブラウザからの取得をすべて断ります）。
- 本体の置き場所を自分で決めるときは、公開フォルダから本体までの相対パスを `--home=<相対パス>` で指定します（例：`--home=../../private/wge`。`public/index.php` の `$home` に書かれます。`--inside` とは同時に使えません）。
- 更新の署名を確かめる公開鍵が `packages/server/Updates.php` の `KEYS` にまだ無い間は、作らずに止まります（インストーラーも同じです）。手元で試すときは `--update-keys=packages/server/fixtures/update-keys-tests.txt` を付けると作れます（秘密鍵を捨てた試験用の鍵なので、できた一式は更新を受け取れません。配らないでください）。
- 入るのは動かすファイルだけです。試験・共通テストデータ・開発用の `router.php`・スクリプト（`*.sh`）は入りません。
- `settings.php` の設定項目は [23-settings-php.md](23-settings-php.md) を見てください。置き方は [01-install.md](01-install.md) と [standalone.md](../design/standalone.md) §8 にあります。

### インストーラー

```sh
php tools/build-installer.php
```

1 ファイルのインストーラー `wge-install.php` を作ります（出力先は引数で変えられます：`php tools/build-installer.php <出力先>/wge-install.php`）。`tools/installer.php` に、`build-rental.php` が作るファイル一式とサーバー診断（`tools/diagnose.php`）を詰めたものです。FTP で文字として送られて改行が変わっても壊れない形にしてあります。リポジトリのいちばん上に作った `wge-install.php` は Git の対象外です。

- 一式の `index.php` は、`tools/index-templates/` にあるひな形のどれかと同じでなければ作りません（下の「署名つきの更新」の `index-templates` を参照）。
- `--try-mysql`・`--try-without-sqlite` は試験のためだけの引数です。配る版には使いません。
- インストーラーの仕組みは [installer.md](../design/installer.md) にあります。

### 署名つきの更新

レンタルサーバーに置いた WGE は、配布元（GitHub のリリース）の署名を確認してから自分を更新します。リリース 1 つにつき、資産を 2 つ置きます。

| 資産 | 中身 |
|---|---|
| `wge-update.json` | 署名つきの目録（版・パッケージの SHA-256 と大きさ・求める PHP の版・セキュリティ修正かどうか）。ML-DSA-87（耐量子）で署名し、0.10.0 までの版のために Ed25519 の署名も並べます |
| `wge-update-<版>.zip` | パッケージ。本体のフォルダ（`settings.php` と `data/` を除いたもの）と、公開フォルダの `index.php`・`.htaccess` |

新規の設置用には、同じ版のインストーラー `wge-install.php` も一緒に配ります。

鍵の組を作る（最初の 1 回、または鍵を入れ替えるとき）：

```sh
php tools/build-update.php --make-key=<秘密鍵のファイル> --name=<鍵の名前>
```

秘密鍵はファイル（持ち主だけが読める権限）に書かれ、公開鍵の行（`<鍵の名前> <base64>`。3,456 文字）が表示されます。公開鍵を `packages/server/Updates.php` の `KEYS`（1 行で書きます）に入れます。秘密鍵はリポジトリの外に置き、CI にも置きません。

更新の資産を作る：

```sh
php tools/build-update.php <出力先> --version=<x.y.z> --key=<ML-DSA-87 の秘密鍵のファイル> --key=<Ed25519 の秘密鍵のファイル>
```

- 中で `build-rental.php --version=<版>` を呼んで一式を作り、パッケージと署名つきの目録を `<出力先>` に書きます。出力先は無いフォルダか空のフォルダにします。
- 新しい版の `Updates::KEYS` にある ML-DSA-87 の鍵が 1 つは要ります。Ed25519 の鍵は、0.10.0 までの版のサイトが更新を受け取るためのものです（付けないと、そのサイトは更新できません。いつまで付けるかは [updates.md](../design/updates.md) §10）。
- ML-DSA-87 の鍵を入れ替えるときは、古い鍵と新しい鍵の両方を `--key=` で渡します。
- セキュリティ修正の版は `--security` を付けます。求める PHP の版は `--min-php=`（既定 `8.3.0`）で変えます。
- 一式の `index.php` は、`tools/index-templates/` のひな形のどれかと同じでなければ作りません。`build-rental.php` が書く `index.php` を変えたときは、作った `public/index.php` の `$home` の行を `$home = '';` にしたものを、新しいファイルとして `tools/index-templates/` に追加します（前のものは消しません）。
- Ed25519 の署名を付けるときだけ、手元の PHP の `sodium` 拡張が要ります。

リリースの流れの概要：

1. `packages/server/Updates.php` の `VERSION` を新しい版に上げ、main に入れて CI が通ることを確認します。
2. 手元の秘密鍵で `build-update.php` を実行し、`wge-update.json` と `wge-update-<版>.zip` を作ります。必要なら `build-installer.php` で `wge-install.php` も作ります。
3. タグ `v<版>` の GitHub リリースを作り、資産を添付して公開します。

鍵の入れ替え・外し方の決まり、データベースの形を変える版の決まり、巻き戻しの仕組みは [updates.md](../design/updates.md) の §2・§6・§10・§11 にあります。

> **注意**：外への接続ができないサーバーでは、サーバー管理者が 2 つの資産をデータのフォルダの `updates/inbox/` に置くと、同じ署名の確認をしてから使います（[11-operations.md](11-operations.md)）。

### 移行用 WordPress プラグインの zip

```sh
node tools/build-wp-exporter.mjs
```

`dist/wge-exporter-<版>.zip` を作ります（`dist/` は Git の対象外）。中身は `wge-exporter/` のフォルダに `packages/wp-exporter/` を入れたもので、`tests/` は入りません。同じファイルからはいつも同じ zip ができます。WordPress の「プラグインのアップロード」でそのまま入れられます。

- プラグインの版は、`wge-exporter.php` の見出しの `Version:`、定数 `WGE_EXPORTER_VERSION`、`readme.txt` の `Stable tag:` の 3 か所で同じでなければ作りません。
- `packages/wp-exporter/assets/classic-measure.js` は、`packages/editor/classic-measure.mjs` とバイト単位で同じでなければ作りません。エディタの側を直したら、同じ内容をコピーします。
- 使い方は [12-wordpress.md](12-wordpress.md)、仕組みは [classic-theme-import.md](../design/classic-theme-import.md) にあります。

### マニュアルの PDF

```sh
python -B -P tools/build-manual-pdf.py
```

このマニュアル（`docs/manual`）を、読む人ごとに 2 冊の PDF にして `dist/manual/` に書きます。版は README の「対象の版」です。出力先のフォルダは引数で変えられます。

| ファイル | 中身 |
|---|---|
| `WebGenEngine-manual-operators-<版>.pdf` | 運営者向け：README と 01〜14 章 |
| `WebGenEngine-manual-developers-<版>.pdf` | 開発者向け：README と 20〜23 章 |

- どちらも表紙・README（目次と用語）・各章の順です。ページ数を抑えるため文字を小さめに組み、章は前の章に続けて始めます。見出しはしおりになり、ページ番号が付きます。
- 同じ冊の中のリンクは、PDF の中で飛べるようにします。もう 1 冊の章や、`docs/design` などマニュアルの外のファイルへのリンクは、GitHub のページへのリンクにします。画像は PDF の中に埋め込みます。
- 無いファイル・見出し・画像へのリンクがあると、PDF を作らずに止まります。
- `pip install markdown-it-py playwright` と `python -m playwright install chromium` で準備します。別の Chromium を使うときは、移行用プラグインの試験と同じく `WGE_TEST_CHROMIUM` にその実行ファイルを指定します。
- 文字は Windows のフォント（游ゴシック・Consolas）で組みます。ほかの OS では、ブラウザの既定のフォントになります。

## そのほかの道具

| 道具 | 使い方 |
|---|---|
| `tools/diagnose.php` | レンタルサーバーが WGE の要件を満たすかを調べる 1 ファイルの診断。ファイルの中の `ACCESS_KEY` を 16 文字以上の文字列に書き換えてから、公開フォルダに置いてブラウザで開きます。手順はファイルの冒頭にあります。画面は日本語と英語で、右上で切り替えられます。終わったら画面の「後片付け」で削除します |
| `tools/new-plugin.php`・`check-plugin.php`・`plugin-dev.php`・`schemas/` | プラグインのひな形・確認・開発用サーバー・JSON Schema。[22-plugin-development.md](22-plugin-development.md) |
| `tools/wp-export-fixture.mjs` | 移行用プラグインの見本のエクスポート（`packages/source/fixtures/wp-export/`）の一覧を作り直す |

## 設計書

開発の決まりと理由は `docs/design/` にあります。主なものは次のとおりです。

| 設計書 | 中身 |
|---|---|
| [foundation.md](../design/foundation.md) | 単独の形とプラグインの土台（信じるコードの範囲、道と役割の表） |
| [standalone.md](../design/standalone.md) | 単独の形のログイン・役割・レンタルサーバーへの置き方 |
| [server.md](../design/server.md) | 保存の API と、ポータルの後ろの形 |
| [source-format.md](../design/source-format.md)・[rendering.md](../design/rendering.md) | ソースの形式と書き出し |
| [plugins.md](../design/plugins.md)・[nocode-plugins.md](../design/nocode-plugins.md)・[plugin-admin-ui.md](../design/plugin-admin-ui.md) | プラグイン |
| [updates.md](../design/updates.md)・[installer.md](../design/installer.md) | 自動更新とインストーラー |
