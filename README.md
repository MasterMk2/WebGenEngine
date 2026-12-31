# WebGenEngine

PHP で動く CMS です。ブラウザの画面でページを作ると、人が読めるソースとして保存され、公開するページは静的な HTML として書き出されます。国内のレンタルサーバー（PHP 8.3 以上と、SQLite か MySQL・MariaDB）に置けることを前提に作っています。

**開発中です。** 配布する版は [GitHub の Releases](https://github.com/MasterMk2/WebGenEngine/releases) にあります。設置にはインストーラー（`wge-install.php`）を使います（手順は [マニュアルの「設置する」](docs/manual/01-install.md)）。設置したあとの更新は配布元の署名を確かめてから当たり、修正版は自動で当たります（[マニュアルの「WebGenEngine の更新」](docs/manual/11-operations.md#webgenengine-の更新)）。国内のレンタルサーバーの実機での確認はまだで、MySQL・MariaDB への保存は CI のサーバーで確かめています。

## 特徴

- **読めるソース**：画面で置いた部品も、`<Section>`・`<Heading>` のような短いソースになります。ソースを直すと画面に戻ります（[source-format.md](docs/design/source-format.md)）。
- **静的な公開ページ**：公開のたびに HTML を書き出します。閲覧者のアクセスでは PHP を動かしません（[rendering.md](docs/design/rendering.md)）。
- **PHP を動かさないプラグイン**：プラグインは、部品・データの種類・簡単なルールを宣言する形だけです。画面から作れて、宣言した範囲の外には触れません（[nocode-plugins.md](docs/design/nocode-plugins.md)）。
- **レンタルサーバー向け**：1 ファイルのインストーラーを FTP で置いて、ブラウザで開くと設置できます（[installer.md](docs/design/installer.md)）。

## できること

| 分野 | 内容 |
|---|---|
| 編集 | プレビューの上で書く・部品を動かす、揃え先のガイド、ずれの一覧と 1 クリックでの修正、下書き・公開・版の履歴、ソースの画面 |
| サイト | ページ、記事（ブログ）、カテゴリーとタグ、メディア、テーマ（色・書体・余白）、データの種類と一覧、日本語と英語の 2 言語、年ごとのサイト（エディション）、転送、サイトマップとフィード |
| 運用 | ログイン（パスキー、2 段階認証）、役割（管理者・編集者・書き手）、承認の流れ、予約公開、バックアップと復元、お問い合わせフォームとメールの知らせ、安全性の状態の画面、改ざんの検知、Google アナリティクスとタグ マネージャー |
| 取り込み | WordPress の書き出し（WXR）から記事・固定ページ・カテゴリー・タグと、元の URL からの転送。Yoast SEO・Contact Form 7・ACF のデータ。テーマの見た目（従来型テーマは移行用プラグインで測って推定、ブロックテーマはヘッダーとフッター） |

使い方（設置・ページの作成と公開・運用・WordPress からの移行・開発）は [マニュアル](docs/manual/README.md) にあります。設計と決めたことは [docs/design/](docs/design/) に、要件は [docs/requirements.md](docs/requirements.md) にあります。

## 構成

| 場所 | 内容 |
|---|---|
| `packages/source/` | ページのソースの読み書きと、HTML・CSS の書き出し。JS と PHP の 2 つの実装があり、同じ結果を返すことを試験で確かめています |
| `packages/editor/` | ブラウザで動く管理画面とエディタ |
| `packages/server/` | PHP の保存先と公開。ログイン、予約、バックアップ、フォーム、取り込み、自動更新など |
| `packages/plugins/` | 同梱のプラグイン（ナビゲーションのメニュー、一覧の絞り込み） |
| `packages/wp-exporter/` | WordPress に入れる移行用プラグイン。テーマの見た目と、主要なプラグインのデータを書き出します |
| `tools/` | レンタルサーバー向けの一式とインストーラーを作る道具、サーバー診断（`diagnose.php`）、プラグインのひな形（`new-plugin.php`） |
| `docs/` | 要件、設計、調査 |

## 動かし方（開発）

エディタだけ（保存はブラウザの中）。Node.js 22 で確かめています。

```sh
node packages/editor/serve.mjs
```

`http://127.0.0.1:8765/editor/` を開きます。

ログインつきで動かすには、Docker と `php:8.3-apache` のイメージが要ります。Windows では WSL の中で動かします。

```sh
sh packages/server/run-dev-standalone.sh
docker exec -it wge-standalone-8770 php packages/server/standalone-entry.php --add-admin <名前>
```

2 行目で最初の管理者を作り（パスワードは画面に出ない形で聞かれます）、`http://127.0.0.1:8770/editor/` を開きます。データは `packages/server/data/`（Git の対象外）に置かれます。

`packages/server/run-dev.sh` はログインの無い開発用です。開いた人は誰でも保存・公開できるので、`127.0.0.1` の外に出さないでください。

レンタルサーバーに置く一式は `php tools/build-rental.php <出力先>`、インストーラーは `php tools/build-installer.php` で作れます（更新の署名の公開鍵がまだ登録されていない間は、試すための `--update-keys=packages/server/fixtures/update-keys-tests.txt` が要ります。[20-developer.md](docs/manual/20-developer.md)）。置き方は [standalone.md](docs/design/standalone.md) §8 と [installer.md](docs/design/installer.md) にあります。

### MySQL・MariaDB に保存する

データは既定で SQLite（データのフォルダの `wge.sqlite`）に置きます。MySQL 8.0.17 以上か MariaDB 10.5 以上に置くときは、インストーラーで選ぶか、`settings.php` に `database`（ホスト・ポート・データベース名・ユーザー名・パスワード・表の名前の前置き。TLS で繋ぐときは `ssl`）を書き、`chmod 600 settings.php` で持ち主だけが読めるようにします。書き方は [standalone.md](docs/design/standalone.md) §8.8 にあります。

MySQL・MariaDB では、データがフォルダの外にあるので、フォルダの写しだけでは移設できません。移す元で `php index.php --db-export <データのフォルダの中の新しいフォルダ>` で表の行を書き出し、移す先で `php index.php --db-import <書き出したフォルダ> [--replace]` で入れます（SQLite と MySQL のあいだでも同じです）。書き出しには利用者とその秘密が入るので、移し終えたら消してください。画面が開けないときにバックアップを戻すのは `php index.php --restore-backup <バックアップの名前>` で、画面の「戻す」と同じく、利用者やプラグインの承認は今のまま残します（`--db-import` はバックアップを受けません）。

## テスト

```sh
node packages/source/js/run-fixtures.mjs
node --test packages/editor/*.test.mjs
php packages/source/php/run-fixtures.php
php packages/server/test.php
```

PHP は 8.3 以上（`mbstring` と `pdo_sqlite` が要ります）。サーバーの試験は `packages/server/test-*.php` に分かれていて、`sh packages/server/test-docker.sh` で Docker の PHP 8.3・8.5 でまとめて回せます。レンタルサーバーと同じ置き方を Apache で確かめる試験は `sh packages/server/test-apache.sh` です。

CI では PHP 8.3・8.4・8.5 と、MariaDB 10.5・10.11、MySQL 8.0・8.4 で回しています。

## ライセンス

[MIT](LICENSE)

脆弱性の知らせ方は [SECURITY.md](SECURITY.md) にあります。
