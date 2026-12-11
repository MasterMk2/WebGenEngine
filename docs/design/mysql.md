# MySQL・MariaDB への対応（D13）v0（書きかけ）

- 状態: **書きかけ（2026-12-11、途中で中断）**。§1 の棚卸しは済み。§2〜§7 は方針の骨組みと根拠だけで、MariaDB での確かめ（§8）はまだ 1 つも回していない。再開するときは §9 から
- 元にした決定: 要件 D13（SQLite が既定。pdo_sqlite が無いか古すぎる環境ではインストーラーが MySQL/MariaDB に切り替える。データベースの作成を必須にしない。スキーマは SQLite 3.26 で動く範囲）・§5・R6（公開側で PHP を動かさない）・R7（FTP で 1 ファイル）、installer.md（MySQL は未対応として止めている。§1・§16）、operations.md §3（バックアップ・`Backups::KEPT/RESTORED/NOT_COPIED`）、editions.md §3（エディションごとの `wge.sqlite`）、updates.md §11（形を変える版と巻き戻し）
- 範囲: 設計だけ。コードは変えていない

## 1. 今の SQL の棚卸し（main 169ce53）

数え方: `packages/server/` の試験でない PHP を PHP のトークナイザーで読み、SQL らしい文字列のかけら（`SELECT`・`INSERT`・`CREATE` などで始まるもの）を拾った。**776 個、37 ファイル**（多い順に `Api.php` 103・`Accounts.php` 79・`PageStore.php` 62・`Notices.php` 56・`FormNotices.php` 44・`Backups.php` 36・`WpImport.php` 36）。文字列をつないで作る文は、かけらごとに数えている。

### 1.1 データベースの開き方

- 開く所は `PageStore::openDatabase($dsn)` が 1 つ（`new PDO`・`PRAGMA foreign_keys = ON`・ページの表を作る）。呼ぶのは `standalone-entry.php`・`trusted-front.php`（どちらもそのあと `PRAGMA busy_timeout = 5000`）・`router.php`・`Editions.php`（エディションごとの `editions/<id>/wge.sqlite`）
- ほかに `Backups.php` が写しのファイルを直接 `new PDO('sqlite:…')` で 3 か所開く
- **1 つのサイトに SQLite のファイルが複数ある**：`WGE_DATA/wge.sqlite`（最初のエディション＋サーバー全体の表）と、エディションごとの `editions/<id>/wge.sqlite`（editions.md §3）。MySQL では、これを 1 つのデータベースの中の「表の名前の前置き」で分けるしかない（§3.5）
- 試験も直接 SQLite を開く：`new PDO`・`openDatabase` が 22 ファイルで計 205 か所、`sqlite_master` が 18 ファイルで 47 か所。php -S を起こす試験が 9 本

### 1.2 SQLite に固有の書き方（試験でない PHP）

| 種類 | 件数 | 主なファイル | MySQL での形 | まとめて直せるか |
|---|---|---|---|---|
| `CREATE TABLE IF NOT EXISTS` | 48（表 47） | Accounts 7・PageStore 6・Api 4 ほか 22 ファイル | 型の読み替えが要る（下の 5 行） | 層で読み替えられる（§2.3） |
| `TEXT` の主キー・一意・索引・参照の列 | 主キー 30 ほか | ほぼ全部の表 | MySQL は `TEXT` に索引を張れない → `VARCHAR(n)` | 規則で読み替え。長さの決めが要る（§3.3） |
| `INTEGER`（時刻はミリ秒） | 全表 | — | MySQL の `INT` は 32 ビット（約 21 億）でミリ秒の時刻があふれる → `BIGINT` | 機械的 |
| `TEXT`（本文・版のソース・JSON） | 全表 | `versions.source`・`pages.draft_source` など | MySQL の `TEXT` は 64KB まで → `LONGTEXT`。送れる大きさは `max_allowed_packet` に縛られる | 機械的 |
| `INTEGER PRIMARY KEY`・`AUTOINCREMENT` | 14・4 | Accounts・Design・FormNotices ほか | `BIGINT AUTO_INCREMENT`。番号を使い回さない（SQLite は最大の行を消すと次に同じ番号を使う。取り消したトランザクションの番号も） | 機械的。番号に頼る試験だけ注意 |
| 部分索引 `… WHERE state = 'live'` | 1 | Editions（公開中は 1 行だけ） | MySQL・MariaDB には無い。生成列＋一意索引か、錠の中での確かめ | 手で 1 か所 |
| `CHECK (…)` | 7 | Editions・Passkeys・Accounts ほか | MySQL 8.0.16 以上・MariaDB 10.2 以上で効く | そのまま |
| 列の中の `REFERENCES`・`ON DELETE CASCADE` | 14・5 | Api・PageStore・Accounts | MySQL 8.0 は列の中の `REFERENCES` を読み捨てる（表の `FOREIGN KEY` にしないと効かない、と理解している。未確認）。`TEXT` の列は参照に使えない | 読み替えで表の制約にする |
| `DEFAULT ''` を `TEXT` に | 13 の一部 | PageStore・Accounts・WpImport | MySQL は `TEXT` に文字の既定値を置けない（8.0.13 以上の式 `DEFAULT ('')` なら可）。MariaDB 10.2 以上は可 | 読み替え |
| `CREATE INDEX IF NOT EXISTS` | 9 | Accounts・FormRules ほか | MySQL 8 に `IF NOT EXISTS` は無い（MariaDB にはある） | 表を作る文に入れるか、有無を見て作る |
| `PRAGMA table_info` ＋ `ALTER TABLE … ADD COLUMN`（開くたびの列の追加） | 5・5 | PageStore・Editions・Notices・WpImport | `information_schema.COLUMNS`。**DDL は MySQL では暗黙にコミットする** | §2.4 |
| `sqlite_master`（表があるか） | 44 | Api 5・Editions 5・SiteSource 4 ほか 24 ファイル | `information_schema.TABLES`。ただし「表がある＝その機能を使った」という意味で使っている所が多い（`Editions::exist()` など） | §2.4 の「表の台帳」で 1 か所に |
| `sqlite_master` の DDL の文を写す | 3 | Backups（写し・復元）・EditionSwitch（`ensureTable`） | MySQL には SQLite の DDL の文が無い | §2.4・§4.2 |
| `PRAGMA foreign_keys`・`busy_timeout`・`journal_mode`・`quick_check` | 19 | Backups 10 ほか | `SET FOREIGN_KEY_CHECKS`・錠の待ち時間・（無し）・（無し） | 層で |
| `BEGIN IMMEDIATE`（書き込みの錠を先に取る） | 23 | Api・FormNotices・Notices ほか 14 ファイル | §2.5（データベース 1 つにつき書き手 1 人を再現する） | 層で 1 か所 |
| `PDO::beginTransaction()`（SQLite では DEFERRED） | 19 | EditionSwitch 5・Editions 4・MovedPages 4 ほか | 同上 | 層で |
| `SAVEPOINT` | 2 | Taxonomy・WpImport | 同じ構文で動く見込み | そのまま |
| `INSERT OR IGNORE` | 11 | Accounts 3・Passkeys 2 ほか | `INSERT IGNORE`。**重複のほかの誤り（NOT NULL・長すぎ・参照）も警告に落ちる**。`rowCount()` で「使い済み」を見る所がある（SvcAuth の nonce・PrivateView の切符・Passkeys の challenge） | 層で読み替え＋警告の確かめ（§2.3） |
| `INSERT OR REPLACE` | 18 | Integrity 3・Accounts 2・Api 2 ほか | `REPLACE INTO`（消して入れ直す、と同じ意味）。対象の表に `ON DELETE CASCADE` の親は無かった | 機械的 |
| `ON CONFLICT(…) DO UPDATE SET x = excluded.x` | 7 | Api 4・Notices 2・Schedules 1 | `ON DUPLICATE KEY UPDATE x = VALUES(x)`（MySQL 8.0.20 からは非推奨の警告。MariaDB は行の別名を持たないので両方で動くのはこの形）。対象の表は一意の鍵が主キーだけ | 層で読み替え |
| `IN (SELECT … LIMIT …)` | 3 | PageStore（自動保存の版の整理）・Notices・Cron | MySQL・MariaDB とも不可 | 手で（派生表でくるむ） |
| 同じ表を見る副問い合わせの `DELETE` | 7 | FormNotices 2・Notices 2・Cron・FormRules・PageStore | MySQL は誤り 1093。MariaDB は 10.3.1 から可（と理解している。未確認） | 手で |
| `LIMIT ?` | 2 | PageStore・Schedules | PDO の MySQL で「準備文をまねる」設定（既定）だと `LIMIT '30'` になり誤り | 接続の設定（§3.2）で |
| `rowid` | 4 | Cron 3・Backups 1 | 無い。`cron_runs` に主キーの列を足す | 手で 1 表 |
| `ATTACH DATABASE` | 2 | Backups（写しと復元） | 無い | §4.2 で作り直し |
| 列名 `"of"`（二重引用符） | 8 | Api 7・EditionCopy 1 | `OF` は MySQL の予約語。MySQL は既定で `"of"` を**文字列**と読む（`WHERE "of" = ?` が黙って違う意味になる） | セッションの `sql_mode` に `ANSI_QUOTES`（§3.2） |
| `GROUP BY` の外の列を選ぶ | 1 | FormNotices（`t.title`） | MySQL の既定 `ONLY_FULL_GROUP_BY` で誤り | 手で（`MAX(t.title)`） |
| `LIKE` | 9 | Api 5・SiteFiles 2 ほか | SQLite は ASCII の大小を区別しない。今の使い方はどれも `'part-%'`・`'data-%'` などの小文字の印で、区別しても結果は同じ見込み | 照合順序（§3.3）と合わせて確かめる |
| `substr`・`instr`・`COALESCE`・`CASE`・`MAX`・`COUNT` | 5・3・9・1・18・47 | — | 同じ名前で動く | そのまま |
| 無かったもの | 0 | — | `RETURNING`・`datetime()`・`strftime`・SQL の `json_*`・`COLLATE`・`GLOB`・SQL の `\|\|`・`OFFSET`・`UNION`・`WITH`・`typeof`・`CAST`・全文検索 | — |

- **日時**：すべてミリ秒の整数（PHP で作る）。SQL の日時関数は使っていない。`BIGINT` にすればよい
- **JSON**：文字列として持つだけ（`json_encode` した `TEXT`）。SQL の JSON 関数は使っていない
- **全文検索**：無い（サイト内検索は v2）
- **型の緩さ**：PDO の `execute([...])` はすべて文字列で渡す。`true`/`false` を渡すと `'1'`/`''` になり、MySQL の厳しいモードでは整数の列に `''` は誤り。渡している所はまだ数えていない（§9）

### 1.3 表の一覧

47 表。`Backups::NOT_COPIED`（13）・`RESTORED`（16）・`KEPT`（32）の 3 つの定数と、`SiteSource::TABLES` がすでに表の名前を並べていて、試験がソースの `CREATE TABLE` を読んで「どれかに入っているか」を確かめている。**この「ソースの CREATE TABLE を全部読む試験」の形を、MySQL の表の定義の取りこぼしの検査にもそのまま使う**（§2.3・§6）。

エディションとの関係（editions.md §3）：サーバー全体の表は最初のエディションの `wge.sqlite` だけにあり、エディションごとの表は各ファイルにある。

### 1.4 トランザクションと錠

- 書き込みの錠：`BEGIN IMMEDIATE` 23 か所＋`beginTransaction()` 19 か所。SQLite は**データベースのファイル 1 つにつき書き手は 1 人**で、`BEGIN IMMEDIATE` の間は、ほかの接続の**ただの 1 文の書き込みも**待たされる。今のコードの「確かめてから書く」は、この性質に頼っている（PageStore の版の衝突の判定など。server.md §2）
- 待つ時間：入口で `busy_timeout = 5000`
- **表を作る文をトランザクションの中で流す所がある**（`Reviews::request` は「断ったら表を残さない」ために書き込みの錠の中で `CREATE TABLE`。`Editions::setVisibility` も「呼び手のトランザクションの中で」）。SQLite では取り消せば表も消えるが、MySQL では DDL がその場でコミットしてしまう
- ファイルの錠（`flock`）と組み合わせる所：Backups・Cron・EditionAdmin・Editions・FormRules・Integrity・Plugins・PrivateView・SiteAdmin・Updates。ファイルの錠 → DB の錠の順。MySQL になってもファイルの錠はそのまま使える

## 2. 方式の比較と推奨

### 2.1 候補

| 案 | 中身 | 依存 | 書き換える量 | 並行の担当への影響 |
|---|---|---|---|---|
| (a) 薄い方言の層 | `Db` クラス 1 つ。SQL は今の SQLite の書き方のまま書き、MySQL のときだけ層が決まった部分集合を読み替える（§2.3）。錠・表の有無・列の一覧・写しは層のメソッド | なし | `new PDO` の 4 か所、`BEGIN IMMEDIATE`/`COMMIT` の 23＋19 か所、`sqlite_master` 44 か所、`PRAGMA` 19 か所を層の呼び出しに。ふつうの SQL 700 余りは変えない | 小さい。新しい表も今の書き方で書ける |
| (b) 共通の部分集合だけで書く | 両方で動く SQL に全部書き直す | なし | 776 か所を見直す。`INSERT OR IGNORE`・`ON CONFLICT` は共通の形が無く、結局分岐が要る | 大きい。新しい SQL を書く全員が両方の方言を知る必要 |
| (c) クエリビルダー・ORM | Doctrine DBAL など | 依存が増える（配布物・インストーラーが大きくなる。要件 §5「依存は同梱」・R7 のファイル数） | 全部 | 最大 |

### 2.2 推奨：(a) 薄い方言の層

理由：

- 依存を増やさない。インストーラー（今 約 1.2MB・150 ファイル）に足すのは PHP 1〜2 ファイル
- SQLite の挙動は 1 バイトも変えない（層は SQLite のときは素通し）。今の試験はそのまま通るはず
- 並行で表を足す PR が入り続けても、書き手は今の書き方のまま。読み替えられない書き方は試験で落とす（§6）

### 2.3 読み替えの範囲（決まった部分集合だけ）

層は SQL を一般に解釈しない。§1.2 の表の「層で」の行だけを、決まった形で読み替える。

- `CREATE TABLE`：型（`INTEGER`→`BIGINT`、`INTEGER PRIMARY KEY`→`BIGINT AUTO_INCREMENT PRIMARY KEY`、`TEXT`→ 鍵に使う列は `VARCHAR(n)`・ほかは `LONGTEXT`）、列の中の `REFERENCES` → 表の `FOREIGN KEY`、`DEFAULT ''` の扱い、`ENGINE=InnoDB`・文字コードの指定を足す
- `INSERT OR IGNORE` → `INSERT IGNORE` のあとに `SHOW WARNINGS` を見て、重複（1062）以外の警告があれば例外にする（黙ってデータが欠けるのを防ぐ）
- `INSERT OR REPLACE` → `REPLACE INTO`
- `ON CONFLICT(…) DO UPDATE SET … excluded.x …` → `ON DUPLICATE KEY UPDATE … VALUES(x) …`（`page_meta.description` のような表名つきの列も前置きを付けて読み替える）
- 表の名前に前置きを付ける（§3.5）。今の SQL の表名は文字列に直に書いてあるので、読み替えで付けるか、書き方の約束（例 `{pages}`）を入れるかは §7 の判断 3
- 読み替えられない書き方（`IN (SELECT … LIMIT)` など）は層では直さず、SQL そのものを両方で動く形に直す（10 か所ほど。§1.2 の「手で」）

### 2.4 表の有無と、表を作る時

MySQL では、**物理の表は設置のときと版の更新のときにまとめて作り**、コードの `CREATE TABLE IF NOT EXISTS` は「表の台帳」（前置きごとの小さな表。名前と SQLite の DDL の文）に 1 行足すことに読み替える。台帳への書き込みは同じトランザクションの中なので、取り消せば「表はまだ無い」に戻る。`sqlite_master` を見ていた所（表があるか・DDL の文を写す）は層のメソッドにし、MySQL では台帳を見る。

- 理由：SQLite の「機能を使うまで表を作らない」（`Editions::exist()`・`Reviews` など。古い版で開けるように）を変えずに、DDL の暗黙のコミットを避ける
- 列の追加（`PRAGMA table_info` ＋ `ALTER TABLE`）は、MySQL では設置・更新のときに最新の形で作るので、開くたびの追加は何もしないで済む
- そのために、全部の表の DDL を 1 か所から引ける必要がある。案：各クラスの DDL を定数にし、`Schema` が並べる。取りこぼしは、今の `KEPT`/`RESTORED` の試験と同じく、ソースの `CREATE TABLE` を全部読む試験で落とす

### 2.5 書き込みの錠

SQLite の「データベース 1 つにつき書き手 1 人」を MySQL で再現する：前置きごとに錠の表（1 行）を置き、書き込みのトランザクションの最初に `SELECT … FOR UPDATE` でその行を取る。トランザクションの外の 1 文の書き込みも、層が同じ錠を取ってから流す（SQLite では、それも `BEGIN IMMEDIATE` を待つため）。

- 錠の行はコミット・取り消しで外れる（`GET_LOCK` は接続ごとで、取り消しでは外れない）
- 待ち時間は `innodb_lock_wait_timeout` を接続ごとに 5 秒（今の `busy_timeout` と同じ）
- 1 つの要求が 2 つのデータベース（サーバー全体とエディション）を開く所があるので、**前置きごとに接続を分ける**（1 つの接続で 2 つ目の `START TRANSACTION` を出すと、1 つ目が暗黙にコミットされる）。1 要求あたりの接続は 2〜3（§3.4 の接続数の上限）

## 3. 接続と設定（骨組み）

### 3.1 接続情報の置き場所

`settings.php`（WGE のフォルダ。公開フォルダの外に置けるサーバーでは外。インストーラーが作るときは持ち主だけの権限 0600。installer.md §7.2）に、`smtp` と同じ形で持つ：

```php
'database' => [
    'driver' => 'mysql',
    'host' => 'localhost',
    'port' => 3306,
    'name' => 'example_wge',
    'user' => 'example_wge',
    'password' => 'change-me',
    'prefix' => 'wge_',
],
```

`'database' => null`（既定）は今までどおり SQLite。パスワードは画面・応答・変更の記録・バックアップの一覧に出さない。

### 3.2 接続ごとの設定

- `utf8mb4`（4 バイトの文字・絵文字のため）
- `sql_mode` は WGE が接続ごとに決める（サーバーの既定に任せない）：`ANSI_QUOTES,STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY` を案とする。`ANSI_QUOTES` は `"of"` と `Backups::quote()` の二重引用符の識別子のため
- `time_zone = '+00:00'`（日時は PHP で作るミリ秒なので、ほぼ影響しない）
- PDO：`ATTR_EMULATE_PREPARES => false`（`LIMIT ?` のため）、`MYSQL_ATTR_FOUND_ROWS => true`（`UPDATE` の `rowCount()` を SQLite と同じ「当たった行の数」にする。値の変わらない更新が 0 にならないように）。PHP 8.5 で `PDO::MYSQL_ATTR_*` の定数が `Pdo\Mysql::ATTR_*` に移ったかは未確認
- 分離レベル：InnoDB の既定（REPEATABLE READ）のまま。錠の行を取ってから最初の読み取りをするので、書き込みのトランザクションは最新を見る（§8 で確かめる）

### 3.3 照合順序と鍵の長さ

- SQLite の比べ方（`BINARY`。バイトで比べ、末尾の空白も区別）に合わせ、すべての文字の列を「バイナリ・末尾の空白を区別する」照合順序にする。名前が製品で違う：MySQL 8 は `utf8mb4_0900_bin`、MariaDB は `utf8mb4_nopad_bin`。`utf8mb4_bin` は末尾の空白を無視する（PAD SPACE）ので、主キーの `'a'` と `'a '` が同じとみなされる（§8 で確かめる）
- 鍵に使う `VARCHAR` の長さ：InnoDB の索引は 1 列 3,072 バイト（utf8mb4 で 768 文字）まで。複合の鍵は合計で同じ上限。既定を 191 文字にし、道（`site_files.path`・`redirects.from_path`・`moved_pages.path` など）だけ長くする案。長すぎる値は厳しいモードで誤りになる（黙って切れない）ので、今の入力の検査の上限と合うかを §9 で表ごとに確かめる

### 3.4 レンタルサーバーの制限（各社の公式の資料、2026-12-11 に調べたもの。下書きの抜粋）

| 社 | 種類と版 | DB の数 | 容量 | 接続先 | 名前の前置き |
|---|---|---|---|---|---|
| エックスサーバー | MariaDB 10.5・10.11（旧サーバーは MySQL 5.7） | 無制限 | 1 DB 5GB が目安 | MariaDB は `localhost`（旧 5.7 は別のホスト） | サーバー ID_ |
| シン・レンタルサーバー | MariaDB 10.5・10.11 | 無制限 | 1 DB 5GB が目安 | `localhost` | サーバー ID_ |
| ConoHa WING | MySQL 8.4（2026-04-07 より前の契約は 5.7） | 無制限（抜粋） | 4.5GB と 5.0GB で公式どうしが食い違う | `mysqlXXX.conoha.ne.jp` 形 | 未確認 |
| ロリポップ | 新しく作る DB は MySQL 8.4（2026-06-09 から） | ライト 50・スタンダード 100 | ディスク容量に合算 | `mysqlNNN.phy.lolipop.lan` 形 | 名前にハイフンが入る（非公式） |
| さくら | MySQL 8.0（古い DB も残る） | スタンダード 50 | 契約全体でスタンダード 3GB | `mysql80.<アカウント>.sakura.ne.jp` 形 | アカウント名_（合わせて 32 文字以内） |
| mixhost | MariaDB 10.5・10.11 | 無制限 | ディスク容量の範囲 | `localhost` | cPanel のユーザー名_（非公式） |

- 接続数の上限と、照合順序を選べるかは、6 社とも公式の資料に書かれていなかった（制限が無いという意味ではない）
- 出典の URL は、再開のときに §10 に移す（下調べの報告にある）
- 設計に効くこと：**MySQL 8 系（3 社）と MariaDB 10.5 以上（3 社）の両方が要る**。旧サーバーに MySQL 5.7 が残る（下限をどうするかは §7 の判断 1）。接続先は `localhost` でない社が 3 社あるので、画面で必ず聞く。DB の名前は推測できない

### 3.5 表の名前の前置き

- 1 つのデータベースを WordPress などと共有する契約があるので、前置きを付ける（既定 `wge_`）。エディションは `wge_<id>_`（MySQL の表名は 64 文字まで）
- エディションを一覧から外す（editions.md §8.1）・入れ替える（§9）でフォルダを動かす所は、MySQL では表の名前を変える（`RENAME TABLE` は複数の表を 1 文で変えられる）か、台帳で前置きを持つ。§9 で詰める

### 3.6 接続できないとき

- 編集画面と API は 503 と「データベースに接続できませんでした。しばらくしてから再読み込みしてください（詳細: …）」。公開サイトは静的なファイルなので影響しない（R6）
- cron は記録だけ残して終わる。安全性の状態の画面に項目を足す（security-status.md）
- 1 要求で 1 回だけ接続する（持続的な接続は使わない）

## 4. インストーラーと移し替え（骨組み）

### 4.1 インストーラーの流れ

今は「SQLite が無ければ止める」（installer.md §1・`wgi_checks` の `sqlite`）。足すもの：

1. 環境の確認で SQLite が無いか古く、pdo_mysql があれば、止めずに「データベースの設定」の段を出す（どちらも無ければ今までどおり止める）
2. 画面は、サーバー会社ごとの作り方のページへの案内（社ごとに手順が違う：DB とユーザーと権限が別の手順の社、DB ごとにユーザーが自動でできる社）と、ホスト名・DB 名・ユーザー名・パスワード・前置きの欄。接続を試し、版（MySQL 8.0 以上か MariaDB 10.5 以上の案）・InnoDB・utf8mb4・表を作る権限・前置きの表がまだ無いことを確かめてから進む
3. 確かめが通ったら、`settings.php` に書き、表を作る（§2.4）
- インストーラーは PHP 7.0 で読める書き方（installer.md §4）なので、ここも同じ制約
- 所要 10 分の目標を外れうることは要件 R7 のとおり

### 4.2 バックアップと復元・SQLite ⇄ MySQL の移し替え

- 今のバックアップは SQLite のファイル（`ATTACH` で写す）。MySQL の契約は pdo_sqlite が無いことが多い（それが切り替えの理由）ので、**バックアップの形を DB に依らない形にする**必要がある。案：表ごとの JSON Lines（1 行 1 件）と、表の一覧・行数・SHA-256 を `manifest.json` に。復元は今と同じく `RESTORED` の表を 1 つの書き込みのトランザクションで入れ直す
- 同じ形を使えば、SQLite ⇄ MySQL の移し替えは「片方でバックアップを取り、もう片方で全部の表を戻す」になる（画面に出すかは §7 の判断 4）
- 今の SQLite のバックアップ（`wge.sqlite`）を読めることは残す（古いバックアップのため）。更新の試験（updates.md §5 の自己試験はバックアップの `wge.sqlite` の写しで動く）は、MySQL では写しの前置き（例 `wge_chk_`）に戻して動かす案。DB の容量を一時的に 2 倍使う

### 4.3 版の更新での形の変更

updates.md §11 の決まり（足すだけ）は MySQL でも同じ。違いは、MySQL では版を当てたあとに層が新しい表・列をまとめて作ること（§2.4）。DDL はトランザクションの外で、錠の行を取ってから流す。

## 5. 試験の方針（骨組み）

- 手元の PHP のイメージ（`php:8.3-apache`・`php:8.5-cli-alpine`・`php:8.3-cli`）には **pdo_mysql が無い**（2026-12-11 に `PDO::getAvailableDrivers()` で確かめた。`sqlite` だけ）。手元で PHP から MariaDB を試すには、pdo_mysql の入ったイメージが要る（取得・作成は §7 の判断 6）。`wordpress:php8.3-apache` には mysqli がある（行数の数え方など、接続の性質だけは試せる）
- CI：`shivammathur/setup-php` の `extensions` に `pdo_mysql` を足し、`services:` で `mariadb:11`（と、決まれば `mysql:8.4`）を起こす。全部の試験を MySQL でも回すと CI の時間がおよそ 2 倍。案：PHP 8.3 の 1 版だけで MySQL の組を回す
- 方言の差の試験：`fixtures/store.json` と同じく、決まった操作の列を両方の DB に流して答えを比べる
- 読み替えの試験：ソースの `CREATE TABLE` を全部読み、層が読み替えられること、MariaDB で作れることを確かめる（取りこぼしの検査）
- 手元の Docker は `flock /tmp/wge-docker.lock`・`timeout 600`・`--pull never`・1 回ずつ

## 6. 実装の分け方（骨組み）

1. `Db` の層（SQLite は素通し）と、`new PDO` の 4 か所・`BEGIN IMMEDIATE` などを層の呼び出しに替える PR。挙動は変えない。今の試験が通ることで確かめる
2. `sqlite_master`・`PRAGMA` を層のメソッドに替える PR（ファイルごとに分けられる）
3. 両方で動かない SQL（`IN (SELECT … LIMIT)`・同じ表の副問い合わせ・`GROUP BY`・`rowid`）を直す PR
4. MySQL の読み替え・表の台帳・錠・接続の設定と、MariaDB の CI
5. バックアップの形（§4.2）
6. インストーラーの段
7. エディションの前置き

- 1〜3 は SQLite のままで入れられ、並行の担当と衝突しにくい（触る行が決まっている）。表を足す PR が並行で入っても、4 の取りこぼしの試験が落ちて気づける

## 7. 持ち主の判断（候補。推奨は暫定）

1. **対象の版**：MySQL 8.0 以上と MariaDB 10.5 以上（推奨）か、MySQL 5.7 も入れるか。5.7 は旧サーバーに残るが、MySQL 本体の保守は終わっている
2. **MySQL 8 のイメージを取得してよいか**：ConoHa・ロリポップ・さくらが MySQL 8.0/8.4。照合順序の名前・`ONLY_FULL_GROUP_BY` の判定・同じ表の副問い合わせなど、MariaDB と違う所がある。推奨は取得して CI と手元の両方で回す
3. **表の名前の前置きの書き方**：層が SQL の中の表名を読み替える（今の SQL を変えない）か、`{pages}` のような約束で書く（全部の SQL を一度書き換える）か。推奨はまだ決めていない（§9）
4. **SQLite ⇄ MySQL の移し替えを画面に出すか**：推奨は、最初はコマンド（cron と同じく CLI）だけ
5. **CI に MariaDB を足すか**：推奨は足す（PHP 8.3 の 1 版だけ）
6. **手元で pdo_mysql 入りのイメージを作るか**：作るには拡張の取得が要る
7. **前置きの既定**：`wge_` を推奨。画面で変えられるようにするか

## 8. 確かめたこと・確かめていないこと

確かめたこと（2026-12-11）：

- §1 の件数（PHP 8.3 のトークナイザーで、main 169ce53 の `packages/server/` を読んだ）
- 手元の PHP のイメージに pdo_mysql が無いこと（§5）

確かめていないこと（MariaDB でまだ 1 つも回していない）：

- 47 表を読み替えて `mariadb:11` で作れるか（予約語・鍵の長さ・`DEFAULT`・`CHECK`・生成列での部分索引の代わり）
- `IN (SELECT … LIMIT)`・同じ表の副問い合わせの `DELETE` が MariaDB 11 で通るか
- `utf8mb4_bin` と `utf8mb4_nopad_bin` の末尾の空白、`LIKE` の大小
- `INSERT IGNORE` の警告、`REPLACE`、`ON DUPLICATE KEY UPDATE … VALUES()`、`CLIENT_FOUND_ROWS` での行数
- DDL の暗黙のコミット、錠の行の待ちと待ち時間、別の接続の DDL と参照の錠の組み合わせ
- 列の中の `REFERENCES` が MySQL 8 で効くか

## 9. 再開するときにすること

1. `mariadb:11` を起こし（`flock`・`timeout 600`・`--pull never`・1 回）、§8 の「確かめていないこと」を `mariadb` のクライアントで流す。読み替えは試作のスクリプトを標準入力で渡し、作業コピーにファイルを残さない
2. 鍵の列の長さを表ごとに、今の入力の検査の上限と照らす（§3.3）
3. `true`/`false` を `execute` に渡している所を数える（§1.2 の型の緩さ）
4. エディションの入れ替え・外すときの表の扱い（§3.5）を EditionSwitch・EditionCopy・Editions を読んで詰める
5. §3.4 の出典を §10 に移し、§7 の判断 3 の推奨を決める
6. 冒頭の状態を「設計 v0」に直す
