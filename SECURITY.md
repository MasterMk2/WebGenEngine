# セキュリティ

## 脆弱性の知らせ方

脆弱性を見つけたときは、**公開の Issue や Pull Request に書かないでください。**
このリポジトリの「Security」タブから「Report a vulnerability」を選び、非公開で報告してください（private vulnerability reporting）。

書いてほしいこと：

- どの部品か（`packages/source/`・`packages/editor/`・`packages/server/`・`packages/wp-exporter/`・`tools/` と、ファイルや API の名前）
- 再現の手順
- 起こりうる影響

## 対応

- 開発中の段階で、個人が保守しています。返事が遅れることがあります。
- 直すのは `main` ブランチの最新の版だけです。

## 報告の前に

次のことは、いまの版では意図した動きです。

- 開発用のサーバー（`packages/server/router.php`、`run-dev.sh` で起動するもの）にはログインがありません。誰でも保存・公開できるので、`127.0.0.1` の外に出さない前提です（[docs/design/server.md](docs/design/server.md) §5）。`Host` が `127.0.0.1` か `localhost` のときだけ答えます。ログインと役割があるのは、単独の形（`packages/server/standalone-entry.php`、レンタルサーバーに置く一式。[docs/design/standalone.md](docs/design/standalone.md)）です。前段の後ろに置く形（`packages/server/trusted-front.php`）は、ログインを前段が受け持ち、前段が署名して中継した要求だけを受けます（[docs/design/server.md](docs/design/server.md) §6）。
- 管理者が書いた HTML をそのまま出す経路（`trustRaw`）は、どこからも使っていません。その HTML を保存した人を版ごとに残す仕組みができるまで、公開する HTML の中身は書いた人の役割にかかわらず無害化します（[docs/design/rendering.md](docs/design/rendering.md) §7、[docs/design/foundation.md](docs/design/foundation.md) §2）。
- MySQL・MariaDB への保存は作りかけで、入口が断ります（[docs/design/mysql.md](docs/design/mysql.md)）。

ログインの無い道から書き込める、役割を越えて操作できる、公開したページでスクリプトを動かせる、といった報告を歓迎します。
