# MySQL・MariaDB への対応（D13）v0

- 状態: 設計 v0（2026-12-11）。持ち主の決定（2026-12-12）は §7.1。実装の進み具合は §6
- 元にした決定:
  - 要件 D13：SQLite が既定。pdo_sqlite が無いか古すぎる環境では、インストーラーが MySQL/MariaDB に切り替える。データベースの作成を必須にしない。スキーマは SQLite 3.26 で動く範囲
  - 要件 §5（依存は同梱、PHP 8.3 以上）・R6（公開側で PHP を動かさない）・R7（FTP で 1 ファイル、決まったフォルダのコピーで移設）
  - installer.md：今は MySQL を未対応として止めている（§1・§16）
  - operations.md §3（バックアップ・`Backups::KEPT/RESTORED/NOT_COPIED`）、editions.md §3、updates.md §5・§11（自己試験、形を変える版）、wording.md
- 確かめ方: `mariadb:11`（MariaDB 11.8.10）を手元の Docker で起こし、SQL を流した（§8）。MySQL 8 は手元にイメージが無い。そのため MySQL 8 についての記述は**資料による・未確認**と書き分ける

## 0. 要点

- **方式：薄い方言の層（§2）。**
  - SQL は今の SQLite の書き方のまま書く。MySQL のときだけ、PDO を継いだクラスが決まった形の SQL を読み替える
  - SQLite のときは今と同じ素の PDO で、層を通らない。依存は増やさない
- **型：SQLite の `TEXT` は MySQL では utf8mb4 の文字の型（`VARCHAR`・`LONGTEXT`）、`INTEGER` は `BIGINT`（§3.3）。**
  - 照合順序は、末尾の空白を区別する 2 進のもの：MySQL は `utf8mb4_0900_bin`（8.0.17 から）、MariaDB は `utf8mb4_nopad_bin`（10.2.2 から）。持ち主の決定（§7.1。phpMyAdmin で読みやすいため）
  - MariaDB 11.8 の `utf8mb4_nopad_bin` で、比べ方・並べ方・末尾の空白・大小の区別が SQLite と同じになることを確かめた（§8.5）。正しくない UTF-8 のバイトを入れられないことだけが違う
  - バイト列（`VARBINARY`・`LONGBLOB`）は選ばなかった案として §3.3 に残す
- **書き込みは「データベース 1 つにつき書き手 1 人」を再現する（§2.5）。**
  - 錠の行を、トランザクションの中のどの読み取りよりも前に取る
  - トランザクションの外の 1 文の書き込みも、同じ錠を取る
- **物理の表は、設置と版の更新のときにまとめて作る（§2.4）。**
  - MySQL では DDL がトランザクションを暗黙にコミットするため
  - コードの `CREATE TABLE IF NOT EXISTS` は、`sqlite_master` を写した台帳の表に 1 行足すことに読み替える
- **手で直す SQL は 14 文（§1.3）。** どれも SQLite でも同じに動く形に直せる。PHP 8.3・8.5 の SQLite で確かめたので、SQLite の側の挙動は変わらない
- **エディションは範囲の外にできる（§3.5）。**
  - `Editions` を組み立てるのは前段の形（`trusted-front.php`）だけで、Docker のイメージなので pdo_sqlite が必ずある
  - レンタルサーバーの単独の形は、1 つのサイト・1 つのデータベースだけを開く

## 1. 今の SQL の棚卸し（main 169ce53）

数え方:

- `packages/server/` の試験でない PHP を PHP のトークナイザーで読み、SQL らしい文字列のかけら（`SELECT`・`INSERT`・`CREATE` などで始まるもの）を拾った
- **776 個、37 ファイル**。多い順に `Api.php` 103・`Accounts.php` 79・`PageStore.php` 62・`Notices.php` 56・`FormNotices.php` 44・`Backups.php` 36・`WpImport.php` 36
- 文字列をつないで作る文は、かけらごとに数えている。つないだ文で漏れたものは grep で補った

### 1.1 データベースの開き方

- 開く所は `PageStore::openDatabase($dsn)` の 1 つ。中で `new PDO`・`PRAGMA foreign_keys = ON`・ページの表を作る
- これを呼ぶのは次の 4 か所。入口では、開いたあとに `PRAGMA busy_timeout = 5000`
  - `standalone-entry.php`：単独の形。`WGE_DATA/wge.sqlite` を 1 つだけ開く
  - `trusted-front.php`：前段の形。エディションごとに開く
  - `router.php`：開発用
  - `Editions.php`：エディションを作るとき
- ほかに `Backups.php` が、写しのファイルを直接 `new PDO('sqlite:…')` で 3 か所開く（SQLite のバックアップの形。§4.2）
- 試験も SQLite を直接開く
  - `new PDO`・`openDatabase` が 22 ファイルで計 205 か所
  - `sqlite_master` が 18 ファイルで 47 か所
  - php -S を起こす試験が 9 本

### 1.2 SQLite に固有の書き方（試験でない PHP）

| 種類 | 件数 | 主なファイル | MySQL での形 | 直し方 |
|---|---|---|---|---|
| `CREATE TABLE IF NOT EXISTS` | 48 表 | Accounts 7・PageStore 6・Api 4 ほか 22 ファイル | §3.3 の型で読み替える | 層（§2.3・§2.4） |
| `ALTER TABLE … ADD COLUMN`（開くたびの列の追加） | 5 | PageStore 2・Editions・Notices・WpImport | 設置・更新のときに最新の形で作る。**`page_meta.path` は `ALTER` にしか無い**ので、`CREATE` の文だけを読むと漏れる（§8.1） | 層（§2.4） |
| `TEXT` の主キー・一意・索引・参照の列 | 45 列 | ほぼ全部の表 | `VARCHAR(n)`（utf8mb4・§3.3 の照合順序）。長さと、索引に入らない 3 列の扱いは §3.4 | 層 |
| ほかの `TEXT`（本文・版・JSON など） | 95 列 | `versions.source`・`pages.draft_source` など | `LONGTEXT`（MySQL の `TEXT` は 64KB まで） | 層 |
| `INTEGER`（時刻はミリ秒） | 107 列 | 全表 | `BIGINT`（`INT` ではミリ秒があふれて誤り 1264。§8.2 P11） | 層 |
| `INTEGER PRIMARY KEY`・`AUTOINCREMENT` | 14・4 | Accounts・Design・FormNotices ほか | `BIGINT AUTO_INCREMENT`（12 表）。`CHECK (id = 1)` の 1 行だけの表（`design_draft`・`form_notify`）には付けない（付けると誤り 1901） | 層 |
| 部分索引 `… WHERE state = 'live'` | 1 | Editions（公開中は 1 行だけ） | 生成列＋一意索引（確かめた） | 層 |
| `CHECK (…)` | 7 | Editions 2・Passkeys 2 ほか | そのまま。MariaDB 10.2 以上・MySQL 8.0.16 以上で効く（MariaDB で確かめた。対象の版は §7.1 で MySQL 8.0.17 以上） | 層 |
| 列の中の `REFERENCES`・`ON DELETE CASCADE` | 文 14（制約 15）・5 | PageStore 4・Api 4・Accounts 3 ほか | 表の `FOREIGN KEY` にして出す。MySQL 8.0 は列の中の `REFERENCES` を読み捨てる、と資料にある（未確認） | 層 |
| `TEXT` の既定値 `DEFAULT ''` など | 9 列 | PageStore・Accounts・WpImport・Taxonomy ほか | `DEFAULT ('')`（式の形）。MySQL 8.0.13 以上と MariaDB で通る形で、MariaDB で確かめた | 層 |
| `CREATE INDEX IF NOT EXISTS` | 9 | Accounts 3・FormRules 2 ほか | 表を作る文の中の `KEY`。MySQL 8 には `CREATE INDEX IF NOT EXISTS` が無い、と資料にある | 層 |
| `sqlite_master`（表があるか・DDL の文） | 44 | Api 5・Editions 5・SiteSource 4 ほか 24 ファイル | 台帳の表 `{前置き}_master`（§2.4）。名前は前置きなしで持つので、`name = 'schedules'` のような文はそのまま動く | 層 |
| `PRAGMA table_info`・`foreign_keys`・`busy_timeout` ほか | 19 | Backups 10 ほか | `information_schema.COLUMNS`・`SET FOREIGN_KEY_CHECKS`・`innodb_lock_wait_timeout` | 層 |
| `BEGIN IMMEDIATE` | 23 | Api・FormNotices・Notices ほか 14 ファイル | 錠の行（§2.5） | 層 |
| `PDO::beginTransaction()`（SQLite では DEFERRED） | 19 | EditionSwitch 5・Editions 4・MovedPages 4 ほか | 同上（書き込みとして扱う） | 層 |
| `INSERT OR IGNORE` | 11 | Accounts 3・Passkeys 2 ほか | ふつうの `INSERT` と、重複の誤りを「入れなかった」とみなすこと（§2.3） | 層 |
| `INSERT OR REPLACE` | 18 | Integrity 3・Accounts 2・Api 2 ほか | `REPLACE INTO`。親の行を入れ直すと `ON DELETE CASCADE` の子が消えるのは SQLite と同じ（両方で確かめた）。対象の表に、子を持つ親は無い | 層 |
| `ON CONFLICT(…) DO UPDATE SET x = excluded.x` | 7 | Api 4・Notices 2・Schedules 1 | `ON DUPLICATE KEY UPDATE x = VALUES(x)`。MariaDB は行の別名 `AS new` を持たない（§8.2 P8） | 層 |
| `rowid` | 4 | Cron 3（`cron_runs`）・Backups 1（SQLite の写しだけ） | `cron_runs` にだけ、`rowid` という名前の `AUTO_INCREMENT` の列を足す（SQL は変えない。MariaDB で流していない。§9） | 層 |
| 列名 `"of"`（二重引用符） | 8 | Api 7・EditionCopy 1 | セッションの `sql_mode` に `ANSI_QUOTES`。無いと `"of"` は文字列になり、`WHERE "of" = ?` が**誤りなく 0 件**になる（§8.2 P5） | 接続の設定 |
| `LIKE` | 9 | Api 5・SiteFiles 2 ほか | 2 進の照合順序では大小を区別する（SQLite は ASCII の大小を区別しない）。ただ今の使い方は、どれも小文字の印（`'part-%'`・`'data-%'`・`'review-%'`）を、小文字だけの値（ページの id は `[a-z0-9-]`）に当てるので、結果は同じ | そのまま |
| `substr`・`instr`・`COALESCE`・`CASE`・`MAX`・`COUNT` | 5・3・9・1・18・47 | — | 同じ名前で動く。`substr`・`instr` は SQLite と同じく文字で数える | そのまま |
| `ATTACH DATABASE` | 2 | Backups（写しと復元） | 無い | §4.2 で別の形に |
| 無かったもの | 0 | — | `RETURNING`・`datetime()`・`strftime`・SQL の `json_*`・`COLLATE`・`GLOB`・SQL の `\|\|`・`OFFSET`・`UNION`・`WITH`・`typeof`・`CAST`・全文検索・`DROP TABLE` | — |

- **日時**：すべてミリ秒の整数（PHP で作る）。SQL の日時関数は使っていない
- **JSON**：`json_encode` した文字列を `TEXT` で持つだけ
- **全文検索**：無い。サイト内検索は v2 で、静的サイトで動く方式（要件 §4）
- **型の緩さ**：
  - PDO の `execute([...])` に `false` を渡すと、SQLite は整数の列に文字列 `''` を入れる（確かめた）。MySQL の厳しいモードでは誤り 1366 になる（確かめた）
  - 真偽を渡す所を grep で探したところ、6 か所ともすべて `? 1 : 0` で整数にしていた
  - 見落としがあっても、MariaDB で試験を回すと誤りになって見つかる
- **`rowCount()`**：
  - 読むのは `DELETE`・`UPDATE`・`INSERT OR IGNORE` のあとだけ（16 か所）
  - `REPLACE` と `ON CONFLICT` のあとでは読んでいない。MySQL はこの 2 つで 2 を返すことがある（§8.3 C1）

### 1.3 手で直す SQL（14 文。どれも SQLite でも同じに動く形）

| 書き方 | 文 | ファイル | 直した形 | 理由 |
|---|---|---|---|---|
| `… NOT IN (SELECT … ORDER BY … LIMIT n)` | 4 | PageStore（自動保存の版の整理）・Notices（ログインした端末）・Cron（記録）・WpImport（インポートの記録） | `NOT IN (SELECT id FROM (SELECT … LIMIT n) AS keep)` | MySQL・MariaDB とも誤り 1235（MariaDB で確かめた） |
| 同じ表を見る副問い合わせの `DELETE` | 8（上の 4 を含む） | FormNotices 2・Notices 2・FormRules・PageStore・Cron・WpImport | `(SELECT m FROM (SELECT MAX(id) - n AS m FROM t) AS x)` | MySQL は誤り 1093（資料による。MariaDB 11.8 は通った） |
| `GROUP BY` の外の列 | 1 | FormNotices（`t.title`） | `MAX(t.title)` | `ONLY_FULL_GROUP_BY` で誤り 1055（MariaDB で確かめた。MySQL は既定で有効） |
| `RELEASE x` | 4 | Taxonomy 2・WpImport 2 | `RELEASE SAVEPOINT x` | MySQL・MariaDB の構文は `SAVEPOINT` が要る（MariaDB で誤り 1064 を確かめた） |
| `LIMIT ?` | 2（PageStore の 1 つは上の 4 と同じ文） | PageStore・Schedules | `LIMIT ` . (int) で埋め込む（ほかの 3 か所と同じ書き方） | PDO が文字列で束縛すると `LIMIT '30'` になり誤り 1064。MySQL 8 の準備文が文字列の `LIMIT` を受けるかは未確認 |

- 文の数は、重なりを除いて 8＋1＋4＋1＝14
- 直した形は、PHP 8.3（SQLite 3.46.1）と PHP 8.5（SQLite 3.53.4）で、直す前と同じ結果になることを確かめた（§8.4）
- SQLite 3.26 では回していない。ただし派生表と `RELEASE SAVEPOINT` は 3.26 より前からある機能
- `ROLLBACK TO x`（`SAVEPOINT` の語なし）は両方で通るので、そのままにした（§8.2 P18）
- 2026-12-12 に PR1 で直した（§6）。FormNotices の 2 文は同じ文なので、`trim()` の 1 か所にまとめた。試験 `test-sql-portable.php` が、古い形と新しい形を同じ表（乱数で埋めた、上限の前後と同じ値の並びを含むもの）に流して、結果の SHA-256 が同じことと、コードが新しい形を持ち古い形を持たないことを確かめる

### 1.4 表の一覧

48 表。

- `Backups::KEPT`（32）と `RESTORED`（16）が、ちょうど全部を分けている。試験がソースの `CREATE TABLE` を読み、どちらかに入っているかを確かめている。`NOT_COPIED` は `KEPT` のうちの 13
- `SiteSource::TABLES` も表の名前を並べている
- **この「ソースの `CREATE TABLE` を全部読む試験」の形を、MySQL の表の目録の取りこぼしの検査にも使う**（§2.4・§6）
- サーバー全体の表とエディションごとの表の分け方は editions.md §3。単独の形では、1 つのデータベースに 48 表すべてが入りうる
- 機能を使うまで作らない表が多い（`Reviews`・`edition_visibility`・`schedules` など）。「機能を使わなければ表は増えない」ことを試験で確かめている（operations.md §4）

### 1.5 トランザクションと錠

- **SQLite は、データベースのファイル 1 つにつき書き手は 1 人。**
  - `BEGIN IMMEDIATE` の間は、ほかの接続の書き込みが、トランザクションの外の 1 文でも待たされる
  - 今のコードの「確かめてから書く」は、この性質に頼っている（PageStore の版の衝突の判定。server.md §2）
- 待つ時間は、入口で `busy_timeout = 5000`
- **表を作る文を、トランザクションの中で流す所がある。**
  - `Reviews::request` は、「断ったら表を残さない」ために、書き込みの錠の中で `CREATE TABLE` する
  - `Editions::setVisibility` も、呼び手のトランザクションの中で作る
  - SQLite では、取り消せば表も消える（確かめた）
  - MySQL では、DDL がその場でトランザクションをコミットするので、その前の書き込みも取り消せなくなる（確かめた。§8.2 P19）
- 1 つの要求が 2 つのデータベースを開くのは、前段の形だけ（サーバー全体とエディション）。`trusted-front.php` の `$openDatabase` は、データベースごとに接続を 1 つ持つ
- ファイルの錠（`flock`）と組み合わせる所がある：Backups・Cron・EditionAdmin・Editions・FormRules・Integrity・Plugins・PrivateView・SiteAdmin・Updates
  - 順はファイルの錠 → DB の錠
  - ファイルの錠は、MySQL になってもそのまま使える

## 2. 方式の比較と推奨

### 2.1 候補

| 案 | 中身 | 依存 | 書き換える量 | 並行の担当への影響 |
|---|---|---|---|---|
| (a) 薄い方言の層 | SQL は今の SQLite の書き方のまま。MySQL のときだけ、PDO を継いだクラスが決まった部分集合を読み替える（§2.3） | なし | 開く所 4 か所と、手で直す 14 文（§1.3）。ふつうの SQL 750 余りは変えない | 小さい。表を足す人も今の書き方で書ける |
| (b) 共通の部分集合だけで書く | 両方で動く SQL に全部書き直す | なし | 776 か所を見直す。`INSERT OR IGNORE`・`ON CONFLICT`・表の作り方・錠は共通の形が無く、結局分岐が要る | 大きい。新しい SQL を書く全員が、両方の方言を知る必要がある |
| (c) クエリビルダー・ORM | Doctrine DBAL など | 依存が増える。インストーラーが大きくなる（今 約 1.2MB・150 ファイル。R7 のファイル数） | 全部 | 最大 |

### 2.2 推奨：(a) 薄い方言の層

- **依存を増やさない。** 足すのは PHP の数ファイル
- **SQLite の側は今の素の PDO のまま**で、層を通らない。SQLite の挙動が変わらないので、今の試験はそのまま意味を持つ
- **PDO を継ぐ**（`final class MysqlDb extends PDO`）。
  - コードの 30 余りのクラスは `PDO $db` を受け取っているが、型も呼び出しも変えずに済む
  - `prepare()` が返す文は、`PDO::ATTR_STATEMENT_CLASS` で自前のクラス（`PDOStatement` を継ぐ）にする。その `execute()` で、錠と警告の確かめを挟む
  - 継いだクラスが `PDO` の型の引数に渡ること、`exec()` と文の `execute()` を横取りできることは、SQLite の PDO で確かめた（§8.4。MySQL の PDO では未確認）
- **読み替えられない書き方は、層が例外にする**（`ATTACH`、`cron_runs` 以外の `rowid` など）。手で直す 14 文は §1.3

### 2.3 層が読み替えるもの（決まった部分集合だけ）

| SQLite の書き方 | MySQL で送るもの |
|---|---|
| 表の名前（`FROM`・`JOIN`・`INTO`・`UPDATE`・`TABLE`・`REFERENCES`・索引の `ON` のあと、と `名前.列` の修飾） | 前置きを付けた名前（§3.6）。文字列の中は読み替えない。`terms` は表の名前で、`wp_import_items` の列の名前でもあるため、単語で置き換える方式は使えない（位置で見る） |
| `sqlite_master` | `{前置き}_master`（§2.4） |
| `CREATE TABLE IF NOT EXISTS …`・`CREATE INDEX IF NOT EXISTS …`・`ALTER TABLE … ADD COLUMN …` | DDL は送らない。台帳に行を足すだけ（§2.4） |
| `PRAGMA table_info(x)` | `information_schema.COLUMNS` から、`name` の列の形で返す |
| `PRAGMA foreign_keys = ON/OFF` | `SET FOREIGN_KEY_CHECKS = 1/0`（トランザクションをコミットしない。確かめた） |
| `PRAGMA busy_timeout = n` | `SET SESSION innodb_lock_wait_timeout = ⌈n/1000⌉` |
| `PRAGMA busy_timeout`（読むだけ） | `SELECT @@SESSION.innodb_lock_wait_timeout * 1000`（ミリ秒で返す。待ち時間を一時的に変えて元に戻すため。standalone.md §4.2.1、2026-12-18） |
| `BEGIN IMMEDIATE`・`BEGIN`・`beginTransaction()`／`COMMIT`・`ROLLBACK` | §2.5 |
| `INSERT OR IGNORE` | ふつうの `INSERT` にし、重複の誤り（1062）だけを「入れなかった」（`rowCount()` 0）とみなす。InnoDB は誤りになったその 1 文だけを取り消し、トランザクションは続く。ほかの誤り（長すぎる値・NULL・参照の誤り）は誤りのまま。MySQL の `INSERT IGNORE` は、長すぎる値を切り詰め、NOT NULL の列に `''` を入れ、参照の誤りを黙って飛ばすので使わない（確かめた。§8.2 P7）。2026-12-12 に PR 4 で、初めの案（`INSERT IGNORE` と `SHOW WARNINGS`）からこの形に変えた：準備文の形（`ATTR_EMULATE_PREPARES => false`）で流す `SHOW WARNINGS` が、前の文の警告を読めるかが確かでないため。SQLite の `OR IGNORE` は NOT NULL と `CHECK` の違反も黙って飛ばすが、今のコードはそれに頼っていない |
| `INSERT OR REPLACE` | `REPLACE INTO` |
| `ON CONFLICT(k) DO UPDATE SET a = excluded.a` | `ON DUPLICATE KEY UPDATE a = VALUES(a)`。表の名前の修飾（`page_meta.description`）にも前置きを付ける。対象の 7 表は一意の鍵が主キーだけなので、衝突の対象は同じ |

- 読み替えた結果は、SQL の文字列ごとに覚えておく（同じ SQL を何度も読み替えない）
- `cron_runs` には `rowid` という名前の `BIGINT AUTO_INCREMENT` の主キーを持たせ、SQL はそのまま通す

**層が断るもの（送る前に。読み替えで答えが変わる・前置きが漏れるおそれのある形。2026-12-12、層のレビューの低 1・3 と CI の MariaDB）**
- 1 つの文字列の 2 つ目の文（後ろに何かが続く `;`）
- FROM・UPDATE の並びの、読んだ表の続きでないカンマ（副問い合わせ・スキーマ付きの名前・JOIN の ON や USING のあと）
- **`LIKE` の決まり：値として受けるパターンの `LIKE` には、必ず `ESCAPE` を書く**（コードは `ESCAPE '!'`）。`ESCAPE` の無い `LIKE` は、パターンが SQL の中の決まった文字列で `\` を含まないときだけ。層は、それ以外（`LIKE ?`・`LIKE 'a' || ?`・`\` を含む決まった文字列）を `ESCAPE` が無ければ断る。理由：`ESCAPE` の無い `LIKE` の既定のエスケープが 3 つで違う。SQLite は無し。MySQL は `\` だが、`NO_BACKSLASH_ESCAPES`（§3.2）のもとでは無し。MariaDB は `NO_BACKSLASH_ESCAPES` のもとでも `\`（CI の MariaDB 10.5・10.11 で `'a_b' LIKE 'a\_b'` が真。MySQL 8.0・8.4 は偽）。文書もこれと合う：MySQL の `sql_mode` の文書は、このモードで `LIKE` の既定のエスケープを「無し」に変えると書く。MariaDB の `sql_mode` の文書は文字列の `\` のことだけを書き、`LIKE` の文書は既定のエスケープを `\` とし、モードによる違いを書かない（2026-12-12 に読んだ）。`sql_mode` で MariaDB の既定を外す方法は見当たらない。`ESCAPE ''` は、`NO_BACKSLASH_ESCAPES` のもとでは使えない（エスケープは 1 文字。MySQL の文書）。`ESCAPE` を書けば 3 つで同じに動く（試験で縛る）。`test-db.php` の第 2 部が、サーバーのコードの SQL の全文（600 余り）を層に通し、断るものが無いことを確かめる（SQLite のサイトでも同じコードが動くので、決まりはどちらにも効く）

### 2.4 表を作る時と、表の台帳

**物理の表は、設置のときと、版が変わって最初に開いたときに、まとめて作る。**

- コードの `CREATE TABLE IF NOT EXISTS` は、台帳の表 `{前置き}_master` に 1 行足すことに読み替える。列は `type`・`name`・`tbl_name`・`sql` で、`sqlite_master` と同じ形
- 台帳への書き込みは同じトランザクションの中なので、取り消せば「表はまだ無い」に戻る
- **台帳にすでにあれば、何も書かない。**
  - `openDatabase`・`Accounts` などは、要求のたびに `CREATE TABLE IF NOT EXISTS` を流す。そのたびに書けば、読むだけの要求も毎回書き込みの錠を取ることになる（SQLite では、ある表への `IF NOT EXISTS` は書き込みにならない）
  - 層は台帳を読み、無いときだけ錠を取って 1 行足す
  - 台帳の中身は接続ごとに覚えておく。トランザクションを取り消したときは、その中で足したものを捨てる
  - `PRAGMA table_info` も、毎回 `information_schema` を引かず、目録から答える。台帳に無い表は列なし（SQLite で、まだ作っていない表と同じ）。MySQL だけの列（`cron_runs` の `rowid`、ハッシュの鍵、公開中のエディションの列）は出さない。目録に無い表（試験の表）は、今までどおり `information_schema` から答える
- 理由：
  - SQLite の「機能を使うまで表を作らない」を変えずに済む（`Editions::exist()`・`Reviews` など。古い版で開けるように、機能を使わなければデータベースを変えないように）
  - そのうえで、MySQL の DDL の暗黙のコミットを避けられる
- `sqlite_master` を読む 44 か所は、台帳を読むようにするだけで動く（名前は前置きなしで持つ）
- **表の目録（`packages/server/Schema.php`、§6 の 3。2026-12-12）**：全部の表の DDL を 1 か所から引く
  - `Schema::TABLES` が、表ごとに `CREATE TABLE`、続けてその表の `CREATE INDEX` と `ALTER TABLE … ADD COLUMN` を、クラスが書いているとおりの文で持つ（空白は 1 つにまとめる）。`page_meta.path` のように `ALTER` にしか無い列も、`wp_import_forms.fields`（#167）も入る。49 表・63 文
  - **初めの案（各クラスが自分の DDL を定数で持ち、目録のクラスがそれを並べる）から変えた。** 理由：
    - レンタルサーバーの一式（`tools/build-rental.php`）に入らないクラスがある（`MovedPages`・`StoppedPages`・`SvcAuth`・`PrivateView`・`EditionSwitch`）。クラスの定数を並べると、層が開くたびに全部のクラスのファイルを読む必要があり、一式に無いファイルで止まる
    - 22 のクラスの `CREATE TABLE` の行を書き換えずに済む（表を足す並行の PR と重ならない）
    - 代わりに、文が 2 か所（クラスと目録）にある。試験が完全一致で両向きに比べるので、ずれれば落ちる
  - 試験（`test-db.php` の part 4）：ソース（試験・`MysqlDb.php`・`Schema.php` を除く）の文字列のうち、`CREATE TABLE`・`CREATE INDEX`・`ALTER TABLE` で始まるものを全部読み、目録のその表の行と完全一致で比べる
    - 目録に無ければ落ち、失敗の文が「`packages/server/Schema.php` の `Schema::TABLES['表名']` に、この文を足す」（新しい表なら「その表を足す」）と、ソースの場所を言う
    - 目録にだけある文（クラスが書かなくなった文）も落とす
    - 文字列をつないで組み立てた文（試験が読み切れない文）も落とす。名指しの許可は `Editions.php` の `edition_visibility` の `since`・`written` だけ（目録の `CREATE TABLE` に入っているので、MySQL では足すものが無い）
    - 目録の表が `Backups::KEPT`・`RESTORED`・`SiteSource::TABLES` と同じで、`NOT_COPIED` を含むこと
    - 目録の列を SQLite の `PRAGMA table_info` と比べる（全部の表。目録の文を SQLite で流して）
- **作り直しの手順（移行。`MysqlDb` が開くとき）**：
  - 目録の版（`Schema::digest()`、目録の SHA-256）を `{前置き}_lock` の `catalog` の列に持つ。開くたびに、この 1 行を読むだけ（台帳には置かない。`Backups.php` が台帳の全部の行を読むため）
  - 版が違えば（設置のあと最初、または目録を変えた版のあと最初）、目録と `information_schema` を比べ、無い表・列・索引を足す。足すだけにする（updates.md §11 の決まり）。台帳には書かない（台帳に書くのはコードの `CREATE TABLE`）
  - 版は、全部足し終えてから最後に書く。途中で止まっても、次に開いたときに続きから足す（どの手順も「無ければ作る」）
  - 試験（2026-12-12）：前の版のコードで作ったデータベースを今の版で開き、足したあとの形が、新しく作ったデータベースと同じであることを、CI の 4 つのサーバーで確かめる（`test-db-upgrade.php`。updates.md §11.1）
  - 2 つの要求が同時に始めないよう、`GET_LOCK` を取る。名前はサーバー全体で共有なので、データベースの名前と前置きの SHA-256 を入れる（`wge_catalog_` と 32 文字）。待つのは 30 秒（`MysqlDb::CATALOG_WAIT`）まで。取れなければ「あとでもう一度開く」と断る。取ったあと版を読み直す
  - DDL の待ち時間は、その間だけ `lock_wait_timeout` を 30 秒にする（MariaDB の既定は 86400 秒＝1 日。確かめた）。ほかの要求が `pages` に書いている間は、`pages` を参照する表を作るのを待つ。30 秒を過ぎれば誤りになり、版は書かれず、次に開いたときに続きから足す
- **目録に無い表（試験の表）**は、コードが作るときに作る。トランザクションの外だけ。中なら断る（「目録に入れる」と案内する文）。2 つ目の接続は使わない
- 物理の表が先にあるので、台帳に無い表を読んだときの答えが SQLite と違う：SQLite は「表が無い」誤り、MySQL は 0 件。ただ、どの読み取りも表の有無を先に確かめているので、今の流れには出ない
- 採らなかった案：DDL を、使う時に別の接続で流す
  - MariaDB 11.8 では、親の表に書いているトランザクションがあっても、別の接続から参照つきの表を作れた（§8.3 C4）
  - ただし MySQL 8 の錠の待ち方は確かめていない。それに、毎回の要求に DDL の権限が要る
- **PR 4 の形（§6 の 3 の目録で置き換えた。記録として残す）**：目録がまだ無かったので、PR 4 の層は上の「採らなかった案」で動いた
  - コードが `CREATE TABLE`・`CREATE INDEX`・`ALTER TABLE … ADD COLUMN` を流したときに、台帳に無ければ、その場で MySQL の形に読み替えて作る（§3.3・§3.4）。トランザクションの外なら同じ接続で、中なら 2 つ目の接続で（DDL の暗黙のコミットを避ける）。台帳の行は、コードのトランザクションの中に書く（取り消せば「表は無い」に戻る）
  - 索引の列が `LONGTEXT` なら、先に `VARCHAR(255)` に変える（`login_attempts.name`。作る時には、あとで索引になる列かが分からないため）
  - **この形は MySQL 8 では成り立たない**（CI、2026-12-12。§8.6）：
    - **1205（MySQL 8.0・8.4）**：外部キーの先の表に書いているトランザクションがある間は、別の接続でその表を参照する表を作れない。作る側がトランザクションの終わりを待ち、待ち時間（3 秒）で誤りになる。MariaDB 10.5・10.11・11.8 は待たずに作れた
    - **1412（MySQL 8.0・8.4、MariaDB 10.5・10.11 とも）**：もう読んだトランザクションの中で作った表を、同じトランザクションで読むと誤りになる（スナップショットが表より古い）。今のコードでは `Reviews::request` がそうする
  - だから **§6 の 3（表の目録）で、設置のあとに最初に開いたときと版の更新のときに、トランザクションの外でまとめて作る形（この節の初め）にした**。目録の表は、トランザクションの中では台帳に書くだけになり、2 つ目の接続も DDL も無い。`test-db.php` の part 5 は、`pages` を読んで書いたトランザクションの中で `review_requests` を作り、読み書きし、取り消す筋書きを、4 つの DB で分岐なしに確かめる（CI で見る。§8.7）
  - 入口は、`settings.php` の MySQL をまだ断ったまま（`Db::NOT_YET`）。試験一式を MySQL でも回す（§6 の 5）まで外さない。`test-db.php` がこの断りを縛る（形の正しい MySQL の設定で入口が断り、何も作らないこと） → 2026-12-12 に外した（§6.3）

### 2.5 書き込みの錠

**錠の表 `{前置き}_lock`（1 行）を、書き込みのトランザクションの最初、どの読み取りよりも前に `SELECT … FOR UPDATE` で取る。** トランザクションの外の 1 文の書き込み（`INSERT`・`UPDATE`・`DELETE`・`REPLACE`）も、層が「開始・錠・その文・コミット」で包む。

確かめたこと（§8.3 C2・C3）：

- 錠を持っている間、ほかの接続の錠は `innodb_lock_wait_timeout` まで待ってから誤り 1205 になる
- 錠を取らない書き込みは、待たずに通ってしまう。SQLite ではそれも待つので、トランザクションの外の書き込みも包む必要がある
- 錠を取ってから読めば、錠を取るまでにほかの接続がコミットしたものが見える。REPEATABLE READ でも、最初の読み取りで、見える時点が決まるため
- **錠より前に読むと、古いものを見続ける。**
  - MariaDB 11.8 では、その行を `FOR UPDATE` で読むと誤り 1020 になる（`innodb_snapshot_isolation` が既定で有効）
  - レンタルサーバーの MariaDB 10.5・10.11 にこの守りがあるかは確かめていない
  - **だから「錠を最初に取る」を規則にし、1020 に頼らない**
- 同じ接続で 2 つ目の `START TRANSACTION` を出すと、1 つ目がコミットされる（確かめた）。層は入れ子を例外にする（SQLite でも `BEGIN` の入れ子は誤りなので、今のコードには無いはず）

そのほか：

- `beginTransaction()`（SQLite では DEFERRED）も書き込みとして扱い、最初に錠を取る。読むだけのトランザクションでも、短く待つだけで済む
- 錠の行は、コミットでも取り消しでも外れる。`GET_LOCK` は接続ごとの錠で、取り消しでは外れないので使わない
- 待ち時間は `innodb_lock_wait_timeout = 5`（今の `busy_timeout` と同じ）
- 分離レベルは InnoDB の既定（REPEATABLE READ）のまま。錠を最初に取るので、書き手から見た結果は SQLite と同じ

## 3. 接続と設定

### 3.1 接続情報の置き場所

接続情報は `settings.php` に、`smtp` と同じ形で持つ。

- `settings.php` は WGE のフォルダにある。公開フォルダの外に置けるサーバーでは外
- インストーラーが作るときは、持ち主だけの権限 0600 にする（installer.md §7.2）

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

- `'database' => null`（既定）なら、今までどおり SQLite（`WGE_DATA/wge.sqlite`）
- パスワードは、画面・応答・変更の記録・バックアップの一覧・エラーの文に出さない
- **パスワードをファイルから読む（`passwordFile`、2026-12-12）**：`'password'` の代わりに `'passwordFile' => '/run/secrets/db-password'`（パスワードだけを 1 行で書いたファイルの絶対パス）。WGE のフォルダごと書き出す・バックアップする運用で、パスワードがその写しに入らないように。読み方と断り方は SMTP の `passwordFile`（mail.md §16.5）と同じ読み手（`SecretFile`）
  - 先頭の UTF-8 の BOM と末尾の改行 1 つを落とす。512 バイトまで、UTF-8、途中の改行・制御文字は不可。4097 バイトより先は読まない
  - `password` と同時は断る。**空の文字列の `password` も 1 つのパスワード**（MySQL は空のパスワードを受ける）なので、`passwordFile` と一緒なら断る（SMTP の `password` は空を書かないのと同じに扱うので、ここだけ違う）。`passwordFile` が空の文字列か `null` なら、書かないのと同じ
  - 入口（`standalone-entry.php`）が `database` を読んだ直後に、ファイルのパスワードに置き換える（`MysqlDb::passwordFromFile`）。そのあとの検査（`MysqlDb::problem`）・接続・cron・更新の自己試験（入口を通り直す）は、今までのまま `password` を読む
  - 起動のたびに読む。読めない・空・形が違う・公開サイトのフォルダ（`siteDir`）の中なら起動しない（Web は 503、コマンドは終了 1。理由はエラーログ、値は書かない）
  - ファイルの権限は問わない（SMTP の `passwordFile` についての持ち主の決定と同じ。mail.md §16.5）。ただし共用のレンタルサーバーでは、ほかの利用者に読まれないよう、持ち主だけが読める権限（0600 など）にするのがよい（インストーラーが `settings.php` を 0600 にするのと同じ理由。installer.md §7.2）
  - `passwordFile` を知らない前の版に戻す（`Updates::rollback`）と、その版は `database` の知らない鍵として断り、Web は 503、cron も止まる。戻すときは先に `settings.php` を `password` に書き戻す（SMTP の `passwordFile`・外のログインの `clientSecretFile` も同じ）
  - インストーラーは今までどおり `password` を書く。ファイルに移すときは、運営者が `settings.php` を書き換える
- バックアップは `settings.php` を写さない（今の `DATA_FILES` の外）
- 前段の形（Docker）は pdo_sqlite が必ずあるので、MySQL の設定は単独の形だけで読む
- **TLS（任意。2026-12-12、MySQL の層のレビューの低 5）**：`'ssl' => ['ca' => 'CA のファイル', 'verify' => true]`。サーバーの証明書を CA で確かめる（`verify` は既定で true）。サイトの接続・インストーラーの接続の確かめ（`installCheck`）・使い捨ての前置きの掃除（`dropThrowaway`）の、どの接続にも同じに効く（`MysqlDb::connectOptions`）。レンタルサーバーの DB は同じ機械の `localhost` か内部のネットワークなので、**インストーラーの画面と診断には欄を出さない**（推奨で決定）。別の機械の DB に TLS で繋ぐときは、設置のあとに `settings.php` に書き足す
- 表の名前の前置きは、`wgck` で始まるものを断る（版の更新の自己試験の使い捨ての前置き。低 7。§3.6・§4.2）

### 3.2 接続ごとの設定

| 項目 | 値 | 理由・確かめたこと |
|---|---|---|
| `sql_mode` | `ANSI_QUOTES,PIPES_AS_CONCAT,STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY` | 各社で違うので、サーバーの既定に任せない。`ANSI_QUOTES` は `"of"` と `Backups::quote()` の二重引用符のため（無いと黙って違う結果になる。P5）。`PIPES_AS_CONCAT` は `a \|\| b` を SQLite と同じ文字列の連結にするため（MySQL の既定では OR で、誤りにならず違う答えになる。2026-12-12 に足した。本体の SQL には `\|\|` が無く、試験に 1 つあった）。厳しいモードは、長すぎる値と整数の列の `''` を誤りにする（P11・§8.1） |
| 文字コード | `SET NAMES utf8mb4 COLLATE <§3.3 の照合順序>` | 接続の文字コードが utf8mb4 でないと、絵文字などの 4 バイトの文字が化けるか、誤りになる。文字の定数（`'part-%'` など）の照合順序も列と同じにする |
| `time_zone` | `'+00:00'` | 日時は PHP で作るミリ秒なので、ほぼ影響しない |
| `innodb_lock_wait_timeout` | 5 | 今の `busy_timeout` と同じ |
| `lock_wait_timeout` | 10 | 移行のときだけ流す DDL が、1 日待たないように（MariaDB の既定 86400 を確かめた） |
| PDO | `ATTR_ERRMODE => EXCEPTION`、`ATTR_EMULATE_PREPARES => false`、`MYSQL_ATTR_FOUND_ROWS => true`、`ATTR_STATEMENT_CLASS => 層の文` | `FOUND_ROWS` は、`UPDATE` の `rowCount()` を SQLite と同じ「当たった行の数」にする（値の変わらない更新が 0 でなく 1 になる。mysqli の同じ旗で確かめた。C1）。`INSERT IGNORE` の重複は、旗があっても 0 で SQLite と同じ |

- PHP 8.4 で `Pdo\Mysql::ATTR_FOUND_ROWS` ができた。`PDO::MYSQL_ATTR_*` の定数がどの版で非推奨になるかは未確認なので、`defined()` で選ぶ
- 返る値の型：PHP 8.1 から、pdo_mysql は整数を `int` で返す（資料による）。mysqli の文字列のやり取り（テキストプロトコル）では文字列で返った。PDO では未確認（§9）

### 3.3 型と照合：SQLite の `TEXT` は utf8mb4 の文字の型と、末尾の空白を区別する 2 進の照合順序（§7.1 の決定 8）

SQLite の比べ方（`BINARY`）は、バイトで比べ、末尾の空白も区別し、バイトの順に並べる。これに合わせるため、**文字の列は utf8mb4 の文字の型にし、NO PAD で 2 進の照合順序を付ける**。鍵に使う列は `VARCHAR(n)`、ほかは `LONGTEXT`。

- **照合順序の名前は製品で違う。** 層が接続したときに `VERSION()` で製品を見て選び、表を作る文と接続の `SET NAMES` に同じ名前を書く
  - MySQL 8.0.17 以上：`utf8mb4_0900_bin`（8.0.17 から。§7.1）。重みは utf8mb4 のバイト、NO PAD（資料による。手元に MySQL が無いので確かめていない）
  - MariaDB 10.5 以上：`utf8mb4_nopad_bin`（10.2.2 から。§7.1）。重みは符号位置、NO PAD。正しい UTF-8 では、符号位置の順とバイトの順は同じ
- **SQL の中で本文を比べる所がある**（EditionSwitch の `p.draft_source != (SELECT v.source …)` など）。末尾の空白を無視する照合順序（`utf8mb4_bin` など PAD SPACE のもの）では、空白だけが違う版を「同じ」とみなしてしまう
- **既定の照合順序に任せない。** MariaDB 11.8 の既定は `utf8mb4_uca1400_ai_ci`（大小と濁点を区別しない）だった。指定しなければ、主キーの `Page` と `page` が重複になる

確かめたこと（MariaDB 11.8 の `utf8mb4_nopad_bin`。§8.5。ほかの列は §8.2 P6・§8.4）：

| 比べたこと | SQLite | `utf8mb4_bin`（PAD SPACE） | **`utf8mb4_nopad_bin`（採った）** | バイト列（選ばなかった案） |
|---|---|---|---|---|
| 主キーの `'a'` と `'a '`・`'A'` | 別の行 | `'a'` と `'a '` が重複の誤り | 別の行 | 別の行 |
| `LONGTEXT` の `'x' = 'x '`・`'x' = 'X'` | 違う・違う | 同じとみなす | 違う・違う | 違う・違う |
| 並べ方（B・a・b・あ・絵文字） | B,a,b,あ,絵文字（絵文字の位置は、BINARY が memcmp で比べることからの推論） | — | B,a,b,あ,絵文字（同じ） | 同じ |
| 4 バイトの文字（絵文字） | 持てる | — | 持てる | 持てる |
| 正しくない UTF-8 のバイト | そのまま持つ | — | **誤り（入らない）** | そのまま持つ |
| `'Part-x' LIKE 'part-%'` | 真 | 偽 | 偽（§1.2 の `LIKE` の行） | 偽 |

- **SQLite と違うのは、正しくない UTF-8 を入れられないことだけ。** WGE の入力の多くは `mb_check_encoding` で UTF-8 を確かめている。確かめていない所があれば、MariaDB で試験を回すと誤りになって見つかる。SQLite から MySQL へ移すときは、そうした値があれば止める（§4.2）
  - 要求から来る値をそのまま入れそうな列を、コードで確かめた（2026-12-12）：`session_info.agent`（User-Agent）は印字できる ASCII だけにしてから入れる（`Accounts::newSession`）。`media.name` は `mb_check_encoding` で断る（`Media.php`）。`wp_imports.file` は `WpImport::line` が正しい UTF-8 に直す。`passkeys.public_key` は PEM、`user_handle` は base64url、`second_factors.secret` は base32 で、どれも ASCII。全部の列は見ていない（§9）
- **費用：**
  - 照合順序の名前を製品で分ける（層の 1 か所）
  - 索引が 1 文字 4 バイトで数えられる（§3.4。3 列は索引に入らないので、ハッシュの生成列か ASCII の列にする）
  - `LONGTEXT` の `ORDER BY` は、先頭の `max_sort_length`（既定 1,024 バイト）だけで並べる。並べている列はどれも短い
- **選ばなかった案：バイト列（`VARBINARY`・`LONGBLOB`）**（設計 v0 の推奨）
  - SQLite と同じ比べ方・並べ方になり、正しくない UTF-8 もそのまま持てる。照合順序の名前を選ぶ必要が無く、どの版でも同じ（§8.1・§8.2 で確かめた）。長さをバイトで数えるので、コードの上限（多くはバイト）とも合う
  - 選ばなかった理由：phpMyAdmin では中身が 16 進や「BLOB」と出て読みにくい（持ち主の決定。§7.1）

型の読み替えの規則（バイト列の形を試作で 48 表に当てた。§8.1。文字の型の形は 14 文の表で確かめた。§8.5）：

| SQLite | MySQL |
|---|---|
| `INTEGER` | `BIGINT` |
| `INTEGER PRIMARY KEY`（`CHECK` なし） | `BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY` |
| `INTEGER PRIMARY KEY CHECK (id = 1)` | `BIGINT NOT NULL PRIMARY KEY CHECK (id = 1)` |
| `TEXT` で鍵（主キー・一意・索引・参照）に使う列 | `VARCHAR(n)`（§3.4） |
| ほかの `TEXT` | `LONGTEXT`（既定値は `DEFAULT ('…')`） |
| 列の中の `REFERENCES t(c) [ON DELETE CASCADE]` | 表の `FOREIGN KEY (列) REFERENCES 前置きt (c) …` |
| `CREATE [UNIQUE] INDEX` | 表の中の `[UNIQUE] KEY` |
| `CREATE UNIQUE INDEX i ON t (state) WHERE state = 'live'` | 生成列 `i TINYINT AS (CASE WHEN state = 'live' THEN 1 END) STORED` と `UNIQUE KEY (i)` |
| 表の付け足し | `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=<上の照合順序>` |

- `AUTO_INCREMENT` は番号を使い回さない
  - SQLite は、取り消したトランザクションの番号も、最大の行を消したあとの番号も使い回す（どちらも確かめた。SQLite は 1,2、MariaDB は 1,4）
  - そのため、番号そのものを比べる試験は答えが変わりうる
  - 「最大の番号から n 以内を残す」整理（FormNotices など）は、番号に飛びがあると、残る件数が少し減る

### 3.4 鍵の長さ

- InnoDB の索引は、合計 3,072 バイトまで（確かめた。§8.2 P17）
- utf8mb4 の `VARCHAR(n)` は、索引では 1 文字 4 バイトで数える。1 列は 768 文字まで（`VARCHAR(768)` は通り、769 は誤り 1071。§8.5）
- 長さ `n` は文字で数える。コードの上限はバイトのものと文字のものがある

| 列 | MySQL の型 | 索引のバイト | コードの上限 |
|---|---|---|---|
| 既定（ページ・利用者・エディション・プラグイン・分類の id、トークンのハッシュ、nonce、ファイル名など） | `VARCHAR(255)` | 1,020 | ページの id 64 文字（`[a-z0-9-]`）、利用者 32、エディション 32、プラグイン 32、分類の slug 64、nonce 64、ハッシュ 64、`archive_path` 129、`media.file` 21 |
| 道：`site_files.path`・`moved_pages.path`・`moved_pages_hidden.path`・`stopped_pages.path` | `VARCHAR(768)` | 3,072 | ページの道は `Site::PATH` で 265 文字まで。ほかの道（`media/`・`blog/` の下など）の上限は数えていない（768 文字を超えれば誤り 1406 で、黙って切れない） |
| `redirects.from_path`（主キー） | `VARCHAR(1000)` と、生成列 `from_key BINARY(32) AS (UNHEX(SHA2(from_path, 256))) STORED` の `UNIQUE` | 32 | `Redirects::MAX_PATH` は 1,000 バイト（デコードした UTF-8）。ASCII だけなら 1,000 文字で、768 文字を超えうる |
| `passkeys.credential`（一意） | `VARCHAR(1400) CHARACTER SET ascii COLLATE ascii_bin` | 1,400 | 資格情報の id は 1,023 バイトまで、base64url で 1,364 文字。base64url は ASCII だけで空白を含まないので、ASCII の列でも比べ方は変わらない（`ascii_bin` は PAD SPACE だが、末尾の空白が無い） |
| `wp_import_items.source`（主キー） | `LONGTEXT` と、生成列 `source_key BINARY(32) AS (UNHEX(SHA2(source, 256))) STORED` の `UNIQUE` | 32 | WordPress の guid は 2,048 文字（`mb_strlen`）まで |

- 生成列のハッシュを鍵にする列（2 つ）：
  - MariaDB は生成列を主キーにできない（誤り 1903）ので、主キーは置かず `UNIQUE` にする
  - `REPLACE`・`INSERT IGNORE` は一意の鍵で働く（確かめた。§8.1・§8.5）。ハッシュは NO PAD の列の値からとるので、末尾の空白だけが違う値は別の鍵になる（確かめた）
  - `WHERE from_path = ?` のような読み取りは、表を順に読む。`redirects` は多くて 1 万行（`Redirects::MAX_ROWS`）、`wp_import_items` はインポートした記事の数。遅ければ、層が `WHERE from_key = UNHEX(SHA2(?, 256))` を足す（PR 4 で測る）
- 複合の鍵（`login_devices`・`terms`・`versions`・`post_terms` など）は、文字の列が 2 つまで＝合計 2,040 バイト以下
- 上限をコードで確かめていない列もある（`integrity_state.k`・`operator_files.name`・`passkey_secrets.name`・`login_attempts.name`）。どれも値は短い固定の形で、255 文字を超えれば厳しいモードで誤り 1406 になり、黙って切れない（確かめた。§8.1）

### 3.5 エディション

- `Editions` を組み立てるのは前段の形（`trusted-front.php`）だけ。単独の形（`standalone-entry.php`）は `Editions` の定数を読むだけ
- 前段の形は Docker のイメージで動き、pdo_sqlite が必ずある。**だから D13 の範囲（レンタルサーバー）にエディションは入らない**
- 単独の形にエディションを足すとき（editions.md §2 の「つもり」）のために、方針だけ決めておく：
  - エディションの「データベース」は、データのフォルダと表の前置きの組にする
  - 前置きは、エディションのデータのフォルダのファイル（例 `database.json`）に書く。フォルダを動かす操作（一覧から外す）でも、組が崩れないように
  - 前置きごとに接続を分ける（同じ接続で 2 つ目のトランザクションを始めると、1 つ目がコミットされるため。§2.5）
  - `RENAME TABLE` は複数の表を 1 文で変えられる（確かめた）が、この方針なら使わずに済む

### 3.6 表の名前の前置き

- 1 つのデータベースを WordPress などと共有する契約があるので、前置きを付ける。既定は `wge_`
- 前置きの決まり：英小文字で始まる、英小文字・数字 12 文字までに `_` を付けたもの。MySQL の表の名前は 64 文字までで、WGE の表の名前で最長のものは 19 文字
- 層の表は `{前置き}_master`（台帳）と `{前置き}_lock`（錠）の 2 つ。WGE の表の名前は英小文字で始まるので、`_` で始まるこの名前とは重ならない
- インストーラーは、その前置きの表がすでにあり、利用者かページが 1 件でもあれば止める（ほかの WGE かもしれないため）。表があっても空なら、前の設置の残り（「最初からやり直す」の前に、切り替えの前の確かめで入口が移行を流した、など）とみなし、そのまま使う（§4.1）

### 3.7 接続できないとき・各社の制限

- **編集画面と API は 503 を返す。**
  - 画面の文は、wording.md の規則 1 に合わせて技術用語を出さない：「保存先のサーバーに接続できませんでした。しばらくしてから再読み込みしてください。続くときはサーバー管理者に連絡してください（詳細: …）。」
  - 詳細は接続の誤りの番号だけにする。ホスト名・利用者名・パスワードは出さない
- **公開サイト**は静的なファイルなので影響しない（R6）
- **cron** は記録できないので、終了コードと標準エラーに理由を出して終わる
- **安全性の状態の画面**に「保存先に接続できない」の項目を足す（security-status.md）。cron の記録が無いので、次に画面を開いたときに接続を試して出す
- **実装したこと（§6 の 7、2026-12-12、`feat/mysql-diagnose-20261212`）**：
  - 入口：`Db::open` が MySQL に接続できない（`PDOException`）とき、データのフォルダの `database-unreachable.json` に書き留める（`MysqlOutage::note`。最初と最後の時刻・回数・エラーの番号だけ。サーバーの文は書かない）。そのうえで、cron（コマンド）は `wge: the database (MySQL or MariaDB) could not be reached (error N); nothing was done` を標準エラーに出して終了コード 1、編集画面と API は上の文で 503（`Retry-After: 60`。API は JSON の `reason: database-unreachable`）。データベースは届かないものなので、書き留める先はデータのフォルダにした
  - pdo_mysql の無い PHP は「届かない」ではなくサーバーの設定なので、接続の前に今までどおりの断り（「not configured」の 503、コマンドは終了コード 1）にし、書き留めない
  - 安全性の状態：項目 `database`（「保存先のサーバー」）。MySQL のときだけ出す（入口が `settings.php` の `database` があるときだけ `mysql: true` を渡す）。最初に並べる。今 `SELECT 1` が通らなければ要対応（`unreachable`。番号つき）、書き留めた最後が 1 週間以内なら確認（`was-unreachable`。最後の時刻・回数・番号）、そのほかは OK。1 週間より前の分は数えず、次に書き留めるときは 1 回目から数え直す。言葉は `security-core.mjs`（技術用語を出さず、番号は「詳細: エラー N」）
  - 書き留め（`database-unreachable.json`）は、リンクなら読み書きしない（開いたあとも `fstat` と `lstat` を比べる）。ありえない値（回数が 1 未満・最初が最後より後・最後が今より 5 分を超えて後・番号が負）は受けない（#190 のレビューの情報、`fix/mysql-small-20261212`）。エラー番号は `MysqlDb::errorNumber`（ドライバの番号、無ければ文の「[2002]」か「error: 2006」の番号。`errorNumberIn`）の 1 か所で読む
  - **今は出る道が無い**：入口は `Db::NOT_YET` で MySQL を断るので、`mysql: true` を渡すのは試験の定数（`WGE_TEST_DATABASE`）の形だけ。`test-security.php` で、SQLite では項目が無いこと、入口が `mysql` を `database` があるときだけ渡し `NOT_YET` で断っていることを縛った → 2026-12-12 に `NOT_YET` を外し、MySQL のサイトで出る（§6.3）
- 1 つの要求で 1 回だけ接続する。持続的な接続は使わない。単独の形では 1 要求 1 接続
- **各社の制限**（§3.8）：
  - 接続数の上限は、6 社とも公式の資料に書かれていなかった
  - 容量は、1 DB 5GB の目安（エックスサーバー・シン）、契約全体で 3GB（さくらのスタンダード）など

### 3.8 レンタルサーバー 6 社のデータベース（各社の公式の資料。2026-12-11 に調べた）

確度の印は docs/research/rental-servers-2026-10.md と同じ（◎ 本文を直接読んだ、○ 公式だが検索の抜粋だけ、非公式）。出典は §10。

| 社 | 種類と版 | 作れる数 | 容量 | 接続先 | 名前 | 作り方 |
|---|---|---|---|---|---|---|
| エックスサーバー | MariaDB 10.5・10.11 ◎（新規は 10.11 ○）。旧サーバーは MySQL 5.7 ◎ | 無制限 ◎ | 1 DB 5GB が目安。超えると制限の対象になりうる ◎ | MariaDB は `localhost`、旧 5.7 は別のホスト ◎ | DB 名・ユーザー名とも「サーバー ID_」で始まる ◎ | サーバーパネルの「MySQL設定」で、DB の追加・ユーザーの追加・ユーザーへの権限の付与を別々に行う ◎ |
| シン・レンタルサーバー | MariaDB 10.5・10.11 ◎ | 無制限 ◎ | 1 DB 5GB が目安 ◎ | `localhost` ◎ | 「サーバー ID_」◎ | エックスサーバーと同じ 3 つの手順 ◎ |
| ConoHa WING | MySQL。2026-04-07 以降の契約とマイグレーション済みは 8.4、それより前の契約は 5.7 ◎ | 無制限 ○ | **資料どうしが食い違う**：サポートの FAQ（データベース）は「4.5GB/1個」◎、トップページの仕様表は「5.0GB/個」○。容量は増やせない ◎ | `mysqlXXX.conoha.ne.jp` の形 ◎ | 前置きは未確認 | コントロールパネルの「サイト管理＞データベース」で DB を作り、ユーザーを作るときに接続先の DB を選ぶ ◎ |
| ロリポップ | 新しく作る DB は MySQL 8.4（2026-06-09 から）。既存の DB は作ったときの版 ◎ | ライト 50・スタンダード 100 ◎ | 1 DB の上限の記載なし。ディスク容量に合算 ◎ | `mysqlNNN.phy.lolipop.lan` の形 ◎ | DB 名にハイフンが入る（非公式） | ユーザー専用ページの「データベース」。ユーザーは DB と一緒にできる ◎ |
| さくら | MySQL 8.0（古い版の DB も残る）◎ | スタンダード 50 ◎ | 契約全体でスタンダード 3GB ◎ | `mysql80.<アカウント名>.sakura.ne.jp` の形 ◎ | 「アカウント名_」で始まり 32 文字以内。8.0 では DB 名とユーザー名が同じ ◎ | コントロールパネルの「Webサイト/データ＞データベース＞新規追加」。ユーザーは DB ごとに自動でできる ◎ |
| mixhost | MariaDB 10.5・10.11 ◎（新しいサーバーは 10.11 ○） | 無制限 ◎ | 契約のディスク容量の範囲 ◎ | `localhost` ◎ | 「cPanel のユーザー名_」（非公式） | cPanel の「MySQLデータベースウィザード」で、DB・ユーザー・権限の 3 段階 ◎ |

- **文字コード：**
  - さくらは既定が utf8mb4 ◎。エックスサーバー・シンは作るときに選べる ◎。ほかは「UTF-8」とだけある ◎
  - WGE は表を作るときに文字コードと照合順序を表ごとに書き、接続でも utf8mb4 を指定するので、DB の既定の文字コードに左右されない（§3.3）
  - さくらの MySQL 8.0 の DB が 8.0.17 以上かは、公式の資料では確かめていない（§7.1 の下限。インストーラーが接続して版を確かめる）
- 6 社とも phpMyAdmin がある ◎
- **設計に効くこと：**
  - **MySQL 8 系（ConoHa・ロリポップ・さくら）と MariaDB 10.5 以上（エックスサーバー・シン・mixhost）の両方が要る**
  - 旧サーバーと古い契約に MySQL 5.7 が残る（ConoHa の 2026-04-07 より前の契約、エックスサーバーの旧サーバー）。要件 R7 が「SQLite の記載が無い」と名指しする ConoHa の既存の契約は、ほぼ 5.7（§7 の判断 1）
  - 接続先が `localhost` でない社が 3 社ある → 画面で必ず聞く
  - DB の名前に決まった前置きが付き、推測できない → 画面で入力してもらう。WGE は DB を作らず、作られた DB に接続するだけ
  - ユーザーの作り方が 3 通りある（別々の手順・DB に紐付けて作る・DB ごとに自動）→ 案内は社ごとに書く

## 4. インストーラーと移し替え

### 4.1 インストーラーの流れ

今は「SQLite が無ければ止める」（installer.md §1・`wgi_checks` の `sqlite`）。これを次のように変える。

1. **環境の確認**：
   - SQLite が無いか古く、pdo_mysql があれば、止めずに注意を出して進む：「SQLite が使えないため、MySQL を使います。設置の途中で、サーバーの管理画面でデータベースを作成してください（手順はその段で案内します）。」
   - どちらも無ければ、今までどおり止める
2. **FTP の確認・公開サイトの場所**：今までどおり。FTP の確認を通ったブラウザだけが、次の段で接続情報を送れる
3. **設置の段に「データベースの設定」を挟む**（展開と照合のあと、設定の書き込みの前）：
   - 上に、サーバー会社ごとの作り方への案内を置く（§3.8 の 6 社と「そのほか」。リンクは各社の公式のマニュアル）。DB・ユーザー・権限の手順の違いを、社ごとに 1〜2 文で書く
   - 欄：
     - ホスト名（既定 `localhost`。説明は「サーバーの管理画面に表示されるホスト名」）
     - ポート（既定 3306。畳んでおく）
     - データベース名
     - ユーザー名
     - パスワード
     - 表の名前の前置き（既定 `wge_`。畳んでおく）
   - 「接続を確認」を押すと、サーバーが接続して次を確かめる：
     - 版（MySQL 8.0.17 以上か MariaDB 10.5 以上。§7.1）と、§3.3 の照合順序があること
     - InnoDB
     - 表を作る・変える・消す・参照を張る権限（使い捨ての表 `{前置き}_probe` を作って消す）
     - その前置きの表が無いか、あっても空であること（§3.6）
   - 失敗は「何が起きたか」と「どうするか」を 1〜2 文で示す。例：
     - 「ユーザー名かパスワードが違います。管理画面で確認してください。」
     - 「このデータベースの版（MySQL 5.7）は使えません。管理画面で MySQL 8 のデータベースを作成してください（ConoHa WING では、データベースのマイグレーションで移行できます）。」（§7.1 の決定 1：MySQL 8 への移行を案内して止める）
   - 通ったら `settings.php` の `database` に書く。**表はインストーラーでは作らない。** 入口が最初に開いたときの移行（§2.4）が作る。設置のやり直しで、インストーラーが作った表が残って自分を止めることがないように。空の表が残ったときは §3.6 のとおり使い続ける
4. あとは今までどおり（切り替え → 最初の管理者 → 2 段階認証 → サイトの種類 → cron）

- **パスワードを状態のファイルに置かない。**
  - 状態のファイル（`wge-install-<20 桁>.state.php`）は公開フォルダの中にある。HTTP では空の 404 になるが、それでも置かない
  - 接続の確認が通った要求の中で、そのまま `settings.php` に書く（WGE のフォルダ。0600 にできるサーバーでは 0600）
- **PHP の版**：インストーラーは PHP 7.0 で読める書き方なので（installer.md §4）、この段も同じ制約にする。接続は PDO の mysql で、7.0 でも動く書き方にする
- **画面の言葉**：インストーラーの段では「データベース」「MySQL」「ホスト名」を使う
  - サーバーの管理画面と説明書に、同じ言葉で出てくるため。installer.md §14 で .htaccess・SSL・FTP・cron を使うのと同じ理由で、インストーラーはすでに「データベース（SQLite）」と書いている
  - 編集画面には出さない（§3.7）
- 所要 10 分の目標を外れうることは、要件 R7 のとおり
- 実装したこと（§6 の 7）と、実装で決めたこと：§6.2

### 4.2 バックアップと復元・SQLite ⇄ MySQL の移し替え

今のバックアップは SQLite のファイルで、`ATTACH` で写している（operations.md §3.2）。MySQL の契約は pdo_sqlite が無いことが多い（それが切り替えの理由）。そのため、**MySQL のバックアップは DB に依らない形にする**：

```
WGE_DATA/backups/20261211-150000-auto/
  tables/<表>.jsonl       1 行 1 件。列の名前 → 値。正しい UTF-8 でない値（SQLite から書き出したときだけありうる）は {"b64": "…"}
  data/theme.json など     今と同じ
  manifest.json           今の中身に、形（"jsonl"）・表ごとの行数と SHA-256・目録の版
```

- **写すとき**：
  - 1 つの読み取りのトランザクション（`START TRANSACTION WITH CONSISTENT SNAPSHOT`）の中で、表ごとに読む
  - 書き手を止めない（SQLite の写しは書き手を待たせる）
  - 写す表・写さない表は、今の `NOT_COPIED` のまま
- **戻すとき**：
  - 今と同じく `RESTORED` の表だけを、1 つの書き込みのトランザクション（錠の行）の中で消して入れ直す
  - `SET FOREIGN_KEY_CHECKS = 0` は、トランザクションをコミットしない（確かめた）
  - 1 行ずつ入れるので、`max_allowed_packet`（MariaDB の既定 16MB を確かめた）は 1 件の大きさ（`MAX_SOURCE` 2MB）だけ見ればよい
- **SQLite のバックアップ**（`wge.sqlite`）は今のまま。SQLite の契約で動いているサイトの挙動は変えない
- **SQLite ⇄ MySQL の移し替え**：
  - 同じ jsonl の形で、片方で全部の表を書き出し、もう片方で**全部の表**（`KEPT` も含めて）を入れる
  - まずはコマンド（`php index.php --db-export <フォルダ>`・`--db-import <フォルダ>`）だけを作る（§7 の判断 4）
  - SQLite から書き出すときも、同じ jsonl を作れるようにする
  - MySQL の列は utf8mb4 の文字の型（§3.3）なので、正しい UTF-8 でない値は入らない。SQLite から MySQL へ入れるとき、そうした値（`b64`）があれば、表と行を挙げて止める（入れる前に全部を読んで確かめる）
- **MySQL では、R7 の「決まったフォルダのコピーだけで移設」は成り立たない。**
  - データがフォルダの外（DB）にあるため
  - operations.md §3.2 の「バックアップの `wge.sqlite` を、運営者が手で置き直して戻す」も同じく成り立たない
  - MySQL の契約では、全部の表を入れるコマンドがその代わりになる。README とサーバー管理者向けの説明に書く
- **更新の自己試験**（updates.md §5）：
  - 今は、バックアップの `wge.sqlite` を `data/updates/check-*/` に写し、新しい版をそれに当てて動かす
  - MySQL では、バックアップの jsonl を使い捨ての前置き（`wgck<16 進 8 桁>_`。下の「更新の自己試験の実装」）の表に入れて動かし、終わったら消す
  - DB の容量を一時的に 2 倍使う（さくらのスタンダードは契約全体で 3GB）
  - 入れられないとき（容量・権限）は「自己試験の準備ができない」と同じ扱いにする（版の失敗にしない。updates.md §5 の今の決まり）
  - バックアップの中身のハッシュ（`Updates::backupDigest`。updates.md §6 の N1 の守り）は、jsonl の形では `tables/*.jsonl` を対象に含める（今の `wge.sqlite` の代わり）
- **実装したこと（§6 の 6、2026-12-12、`feat/mysql-backups-20261212`）**：
  - 形：`Backups` の `format`（`sqlite`／`jsonl`）。既定は、SQLite なら今のファイルの写し（挙動は変えない）、MySQL・MariaDB なら `tables/<表>.jsonl`。`manifest.json` には `format: "jsonl"`・表ごとの行数（`tables`）・SHA-256（`sha256`）を書く。表を作る文（台帳の `sql`）は書かない（下の「行だけ、文は流さない」）。目録の版は書いていない
  - 書き出し（`Backups::writeTables`）：列は `PRAGMA table_info` のもの（MySQL だけの列＝`rowid`・ハッシュの鍵・公開中のエディションの列は書かない）、行は主キーの順（主キーの無い `cron_runs` は `rowid` の順）。同じ行なら SQLite と MySQL で同じバイトになる。正しい UTF-8 でない値は `{"b64": …}`
  - **写すときの一貫性は、層の書き込みの錠を取ったトランザクションの中で読む形にした**（書き手は、SQLite の写しのときと同じく待つ）。`START TRANSACTION WITH CONSISTENT SNAPSHOT` で書き手を止めない形は、層に読み取り専用の口が要るので、まだ入れていない
  - MySQL では、表を読むあいだだけ結果をバッファしない（`Pdo\Mysql::ATTR_USE_BUFFERED_QUERY`、8.3 では `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY` を、その表を読み終えるまで false に）。行は来た順にファイルへ書き、全部がメモリに載らない。読み終えるまで同じ接続でほかの文を流さない（安全性レビューのあと、2026-12-12）
  - 戻すとき：行の形のバックアップは、先に全部を読んで確かめる（`Backups::checkTables`：表ごとの行数と SHA-256、MySQL に入れるなら `b64` の値が無いこと。1 行は 16MB まで、問題は 100 件まで言う）。そのあと、今の SQLite の写しの戻し方と同じく、1 つの書き込みのトランザクション・外部キーを切って、`RESTORED` の表を空にして入れ直し、時刻の過ぎた予約を落とす
  - **行だけ、文は流さない**（安全性レビューの高・中、2026-12-12）：書き出しやバックアップから来た SQL は実行しない。まだ無い表は、この版が作る形（目録 `Schema.php` の文＝クラスの文。表・索引、列は無いときだけ足す）で作る。**前からある SQLite の写しの戻し方も同じにした**（写しの `sqlite_master.sql` を流していたので、データのフォルダに置かれた写しのトリガーなどが本体の DB に入った）。入れるとき（`--db-import`）は、この版が知らない表と列を断る（WGE は表も列も消さないので、知らない表・列は後の版のものか手で作ったもの）。バックアップから戻すときは、知らない列は今までどおり落とす（版の更新を戻したあと、後の版のバックアップを戻すことがあるため）
  - **SQLite の写し（`wge.sqlite`）のバックアップは、今までどおり読める**。SQLite では今の `ATTACH` の道のまま。MySQL では、その写しを pdo_sqlite の別の接続で開いて、同じ戻し方で入れる
  - `--db-export <フォルダ>`・`--db-import <フォルダ> [--replace]`（`standalone-entry.php`。安全性レビューのあと、2026-12-12）：
    - 書き出すのはサイトの表。その場限りの表（`Backups::EXPORT_SKIPPED`：セッションとその情報・サインインの試み・nonce・閲覧の券・パスキーのチャレンジとその鍵・サインインしたブラウザ・このサーバーのファイルの照合）は書かない。利用者・2 段階認証の秘密・復旧コード・パスキーは書く（移したあとも同じようにサインインできるように）。そのため書き出しは、データのフォルダと同じく守るもの（`wge.sqlite` と同じ扱いの、秘密の入れ物）。お問い合わせの中身（`form_messages`）と利用者のメールアドレス（`user_mail`）も入る（個人情報）。運用者は、移し終えたら書き出しを消す。合言葉での暗号化は案（まだ作らない）
    - 書き出し先は、新しく作るフォルダだけ（すでにあるフォルダは、空でも断る。他人のものやリンクかもしれないため）。公開サイトのフォルダの中と、その親のフォルダの下（public_html のような、ほかのサイトの公開フォルダかもしれない所）は断る。ただしデータのフォルダの中はよい（同じ秘密をもう持っているため）。サイトがさらに深い所にあるとき（`public_html/sites/main`）は、サイトより上のフォルダのうち、公開フォルダによくある名前のもの（`Backups::PUBLIC_FOLDERS`：public_html・www・htdocs・html・httpdocs・wwwroot・web・public）の下も断る（#184 の見直しの低。名前で見るので、ほかの名前の公開フォルダは外れる＝そのときの守りは推測できない名前と `.htaccess`）
    - 中に、推測できない名前のフォルダ（`wge-export-<16 進 20 桁>`）を作り、その中に `manifest.json` と `tables/` を書く。コマンドはその場所を言う（`--db-import` にはそこを渡す）。`.htaccess` を読まないサーバーでも、名前を当てて読めないように
    - umask 077 の下で作る（フォルダ 0700、ファイルは最初から 0600。表のファイルは既にあるものに書かない `x` で開く）。外側のフォルダに、すべてを拒否する `.htaccess` を置く
    - 入れるときは、全部を確かめてから 1 つのトランザクションで。入れ先の表にもう行があれば断る。`--replace` は、利用者と 2 段階認証も含めて置き換える（使い方の文に書いた）
    - 断ったとき（409）と失敗したとき（500）も、1 行の理由で終わり、監査の記録に `/command-line/db-export`・`db-import` を書く。途中の失敗はトランザクションごと巻き戻る
    - 案として残すもの：書き出しを合言葉で暗号化すること（今回は入れていない）
  - `NOT_YET` がある間、MySQL への `--db-import` は、試験の定数（`WGE_TEST_DATABASE`）のときしか通らない。SQLite では、マージした時点で動く → 2026-12-12 に `NOT_YET` を外した（§6.3）。手順は standalone.md §8.8
  - MySQL では、戻したあとの採番が続きからになる（SQLite は最大＋1）
  - **見送ったもの**：更新の自己試験を使い捨ての前置きの表で回すこと、`Updates::backupDigest` を `tables/*.jsonl` に広げること。どちらも `Updates.php` で、並行の担当がその周りを直しているため。MySQL で版の更新を動かす前の条件（`NOT_YET` を外す前に要る）→ 下で実装した
- **更新の自己試験の実装（2026-12-12、`feat/mysql-update-20261212`。#182 のあと）**：
  - **行の形のバックアップでの自己試験**：バックアップが行の形（`format: "jsonl"`。MySQL のバックアップ）なら、更新する側（動いている版の `Updates::selfCheck`）は、`wge.sqlite` の代わりに `tables/` と、マニフェストのうち行を言う所（`format`・`tables`・`sha256`。`Backups::rowsOf`）を、試験のフォルダの `rows/` に写し、試される版に `--self-check <データ> <サイト> --rows=<rows/>` で渡す。試される版の入口は、自分の DB を開いて（SQLite なら試験のデータのフォルダに新しい `wge.sqlite`、MySQL なら下の使い捨ての前置きの表）、その行を `--db-import` と同じ確かめと入れ方（`Backups::import`、`Updates::fillCheck`）で入れてから、今までどおりページを書き出す
  - **準備ができないのと、版の失敗を分ける**（上の「入れられないときは準備ができないのと同じ扱い」）：試される版は、DB を開けないか行を入れられない理由が**サーバーの事情**（接続数の上限 1040・1203・1226、届かない・切れた 2002・2003・2005・2006・2013、錠の待ちすぎ 1205、容量・メモリ 1021・1037・1038・1041・1114、SQLite の容量 13。`Updates::serverWouldNot` が誤りの文の番号で見る）のときだけ、決まった 1 行（`wge: self-check not prepared: …`、サーバーの文は出さない）と終了コード 3 で終わる（`Updates::NOT_PREPARED`）。更新する側はそれを「準備ができない」（`prepare`）と読む：切り替えの前なら `write`（1 時間後にもう一度。版を失敗にしない）、試用中なら試験なしで試用を続ける（巻き戻さない）。行が読み戻せない・知らない表や列・版自身の表の作り方の誤りは、今までどおり版の失敗。版がこの 1 行を偽って出しても、切り替わらないか、試験なしで試用が続くだけ（今の「準備ができない」と同じ）
  - **MySQL の使い捨ての前置き（持ち主の決定）**：`wgck` と 16 進 8 桁と `_`（`MysqlDb::THROWAWAY`。層の前置きの決まりに合う 12 文字。毎回ランダムで、推測できる必要の無い名前）。更新する側が作って `--db-prefix=` で渡す。試される版の入口は、`settings.php` の接続のまま前置きだけをそれに替える。**サイトの本物の表には決して触らない**：MySQL のサイトの自己試験は、その形の使い捨ての前置き（サイトの前置きと違うもの）が無ければ、何も開く前に断る（`--rows` が無いとき・前置きの形が違うとき・サイトの前置きと同じとき。SQLite で前置きが来たときも断る）
  - **消し方と掃除**：前置きは、表を作る前に更新のフォルダの `check-prefixes.json` に書き、試験のあと（成否にかかわらず、`finally`）その前置きの表を全部消してから、書いたものを消す。消すのは更新する側が、層を通らない別の接続で行う（`MysqlDb::dropThrowaway`：`THROWAWAY` の形で、サイトの前置きでないものだけ、その前置きで始まる名前の表だけ。外部キーを切って `DROP TABLE`。更新のロックの中・cron の中で動くので、待ちはすべて縛る：接続 5 秒、読み込み 10 秒（`mysqlnd.net_read_timeout`、終わったら戻す）、表の錠 10 秒（`lock_wait_timeout`・`innodb_lock_wait_timeout`）。待ち切れなければ false で、書いたものは残して次に回す）。途中で止まって表が残ったとき（cron の打ち切り・サーバーが落ちた）は、書いた前置きが残るので、次の自己試験の前と、次の cron（試験の写しを消す所と同じ、更新のロックの中）が消す（`Updates::sweepChecks`）。書いたものに無い前置きは消さない（同じ DB にほかの WGE があっても、その表は消さない）
  - **`Updates::backupDigest`**：行の形では、マニフェストの行を言う所（JSON）と `tables/` の各ファイルの SHA-256 を、今までの `wge.sqlite` の代わりに入れる（`data/` のファイルは今までどおり）。写真の一覧と大きさは入れない（写真を写し終えるとマニフェストに足されるので、切り替えのときの写しの途中と試用のときで変わらないように）
  - **`NOT_YET` のあいだ**：入口は `settings.php` の MySQL を断るので、MySQL のサイトの自己試験は、上の確かめのあとで `Db::NOT_YET` で止まる（試験で縛った）。MySQL のサイトはまだ無いので、更新が MySQL で通るところまでの通しは、`NOT_YET` を外すまで動かない → 2026-12-12 に外し、`test-update.php` の第 16 部で通しを縛った（§6.3）
  - **試験**：
    - `test-update.php` part 15（SQLite で、`Backups` の形を `jsonl` にして）：切り替えの自己試験が行から自分の DB を作って通り、試用の cron の試験も同じバックアップで通ること（`checked: after`）、試験の間に行が変わると `backup-changed` で切り替えないこと、自己試験の引数の断り（前置きだけ・SQLite に前置き・MySQL で前置きが無い・形が違う・サイトの前置き）と、正しい前置きでも今は `NOT_YET` で止まること、「準備ができない」の 1 行で、切り替えの前は `write`（失敗にしない）・試用中は `skipped`（巻き戻さない）になること、サーバーの事情と版の誤りの見分け。足した 15 件のうち、main（9823ab6）のコードで回せる 13 件を先に回し、12 件が落ちることを確かめた（行の 4 件は `write`、引数の断りの 6 件は main の使い方の断りか `NOT_YET`、準備ができない 2 件は版の失敗と巻き戻し。前置きだけの引数の 1 件は、main でも使い方の断りになるので通る）。残り 2 件（定数と `serverWouldNot`）は新しいものを読むので、直す前のコードでは回らない
    - `test-db.php` part 2（サーバーなし）：使い捨ての前置きの形、`dropThrowaway` がサイトの前置きと形の違う前置きを断り、サーバーが無ければ false（例外を出さない）、サーバーが無いときの cron の掃除が例外を出さず、書いたものを残すこと
    - `test-db.php` part 5（CI の `mysql` の組）：使い捨ての前置きの表を開いて行を入れ（`Updates::fillCheck`）、`dropThrowaway` で消え、サイトの表は変わらないこと。書いた前置きの表が残っていれば cron（`Updates::cronStep`）が消し、書いたものの中のサイトの前置きは消さないこと
    - CI の `mysql` の組に `test-update.php` は載せていない：版の更新は一式（`WGE_HOME`）の入口で動き、入口は `settings.php` の MySQL を `NOT_YET` で断るので、MySQL では通らない（試験の定数は `WGE_HOME` の無いときだけ） → 2026-12-12 に載せた（§6.3 の 2）

### 4.3 版の更新での形の変更

- updates.md §11 の決まり（足すだけ・前の版で読める形だけ）は、MySQL でも同じ
- 違いは、MySQL では、新しい版が初めて開いたときに §2.4 の移行が表と列を足すこと
- DDL はトランザクションの外で、`GET_LOCK` を取ってから流す。途中で止まっても続きから足す
- 巻き戻したあとも、足した表と列は残る（前の版は知らない表・列を読まない）

### 4.4 サーバー診断（`tools/diagnose.php`）の MySQL・MariaDB の確かめ（§6 の 7、2026-12-12、`feat/mysql-diagnose-20261212`）

- **置き場所と見られる人**：今までの診断と同じ。`ACCESS_KEY` でログインした人だけが見る報告の画面に、「MySQL・MariaDB の接続を確かめる」のフォームを足した（POST、CSRF の値つき。`form-action 'self'`）。設置の前に、FTP で置いて使う単独のファイルのまま（一式が無いので、`MysqlDb.php` は読めない）
- **入力**：ホスト名（`localhost`）・ポート（3306）・データベース名・ユーザー名・パスワード・テーブル接頭辞（`wge_`）。どれも保存しない。その要求の中で接続して、結果の行を診断の表（グループ「MySQL・MariaDB の接続」）に足す。フォームに戻すのはパスワードのほか
- **確かめること**（インストーラーの `MysqlDb::installCheck` と同じ判定。PHP 7.0 で読める書き方で書き直した）：pdo_mysql の有無 → 欄の形（インストーラーの欄の確かめと同じ決まり）→ 接続（接続まで 5 秒。接続のあとの応答は、確かめのあいだだけ `mysqlnd.net_read_timeout` を 10 秒にして縛り、終わったら戻す。PHP 7.2 より前では変えられず、そのまま。断りはエラーの番号から「ユーザー名かパスワードが違う」「データベースが無い」「サーバーに届かない」など）→ バージョン（MySQL 8.0.17・MariaDB 10.5 の下限。5.x には MySQL 8 への移行を案内）→ 照合順序（§3.3）→ InnoDB → テーブル接頭辞の表（利用者かページがあれば注意。空の表は前の設置の残りとして OK）→ 権限（使い捨ての表 `{接頭辞}_probe`・`_probe2` で、DROP・CREATE・REFERENCES・ALTER・INDEX・INSERT・UPDATE・DELETE を順に試し、消す。足りない最初のものを出す）
  - インストーラーと違い、接頭辞の表が使用中でも権限まで確かめる（診断なので止めない）
- **出さないもの**：行に出すのはバージョン・照合順序・エラーの番号・足りない権限・テーブル接頭辞だけ。ホスト名・データベース名・ユーザー名・パスワード・サーバーの文（例外の文）は出さない。どの例外もこの確かめの中で捕まえる（今までの `wge_collect_server_checks` は例外の文を出すので、そこを通さない）。共有用の結果（JSON）は今までどおり伏せる処理も通る
- **下限・照合順序・接頭辞の決まりを層とそろえる**：`diagnose.php` の定数 `MIN_MYSQL_VERSION`・`MIN_MARIADB_VERSION`・`MYSQL_COLLATION`・`MARIADB_COLLATION`・`MYSQL_PREFIX`。`test-diagnose.php` が `MysqlSql` の定数と比べ、9 つの版で `MysqlDb::serverOf` と同じものを受けることを確かめる
- `TOOL_VERSION` を 2 にした（共有用の結果に新しいグループが入りうるため）
- **試験** `test-diagnose.php`（新しい）：診断の写し（`ACCESS_KEY` を入れ、外への通信の確認先を閉じたポートにしたもの）を PHP の組み込みサーバーで動かし、ログインし、フォームを送る。CSRF の値の無い送信を断ること。サーバーなしでは、pdo_mysql が無ければ「使えない」の 1 行、あれば欄の断りと、閉じたポートで「サーバーに届かない」。`WGE_TEST_MYSQL` があれば（CI の `mysql` の組）、通るサーバー（照合順序が `MysqlDb::serverOf` の選ぶもの、表が残らない）、パスワード違い、データベースが無い、利用者のいる接頭辞、読むだけのユーザー。どの場合も、ページにパスワードが無く、行にホスト名・データベース名・ユーザー名・パスワードが無い。PHP 7.0 で読めることは `test-installer.sh --old-php`（CI の `installer-old-php`）で `php -l` する

## 5. 試験の方針

- **手元の PHP のイメージには pdo_mysql が無い。**
  - 4 つとも無かった：`php:8.3-apache`・`php:8.3-cli`・`php:8.5-cli-alpine`・`wordpress:php8.3-apache`（`PDO::getAvailableDrivers()` で確かめた）。`wordpress` のイメージには mysqli がある
  - 手元で WGE のコードを MariaDB に当てるには、pdo_mysql の入ったイメージが要る（§7 の判断 6）
  - それまでは、手元では MariaDB のクライアントと mysqli で方言を確かめ、WGE のコードは CI で回す
- **CI**：
  - `shivammathur/setup-php` の `extensions` に `pdo_mysql` を足し、`services:` で DB を起こす
  - `services:` のイメージは GitHub の側で取得するので、手元の取得の判断（判断 2）とは別に決められる
  - PHP 8.3 の 1 版だけで、DB の版を並べる（MariaDB 10.5・10.11、MySQL 8.0・8.4。6 社の版。§7.1 の決定 5）。MySQL 8.0 の組は 8.0.17 以上の版にする（照合順序 `utf8mb4_0900_bin` のため。§7.1 の決定 1）。並列に回るので、待ち時間はほぼ今のまま（1 回 1.5〜2 分）
- **新しい試験**：
  - `test-db.php`（方言の試験）：同じ筋書きを SQLite と（設定があれば）MySQL に流し、答えを比べる。比べるもの：
    - 錠（2 つの接続で、待つこと・錠の外の書き込みも待つこと）
    - `rowCount()`
    - `INSERT OR IGNORE` の重複だけが「入れなかった」になり、長すぎる値や NULL は誤りになること
    - `ON DUPLICATE KEY UPDATE`
    - 前置きの読み替え（`terms` の列は読み替えない）
    - 台帳の表の有無（取り消すと「無い」に戻る）
    - 末尾の空白と並べ方
  - 目録の試験（`test-db.php` の part 4・5。§2.4）：ソースの `CREATE TABLE`・`CREATE INDEX`・`ALTER TABLE … ADD COLUMN` を全部読み、目録に同じ文で入っていることを両向きに確かめる。目録の全部を読み替えて、MySQL で作れることも確かめる（part 5 は、開いたときに 49 表すべてを作る）
  - 今の試験を MySQL でも回す：試験が SQLite を直接開く 205 か所を、設定に従って開く小さな関数（`test-db-open.php` の `TestDb`）に寄せる。ファイルごとに寄せ、終わったものから CI の MySQL の組に足す（§6.1）
- **手元の Docker**：
  - `wsl -d Ubuntu -- flock /tmp/wge-docker.lock timeout 600 …` と `--pull never` で、1 回ずつ回し、終わったら止める
  - 今回の確かめ（§8）は、MariaDB の起動を含めて 1 回 1〜2 分だった

## 6. 実装の分け方

| 順 | PR | 中身 | SQLite の挙動 | 衝突しやすさ |
|---|---|---|---|---|
| 1 | 両方で動く SQL へ | §1.3 の 14 文 | 変わらない（確かめた形） | 低い（触る行が決まっている） |
| 2 | 開き方を 1 か所に | `Db::open($dataDir, $database, $busyMs)` と `Db::connect($dsn)`（§6.1）。SQLite のときは今の `openDatabase` と同じ。呼ぶ所は入口 3 つ・`Editions.php`・`Backups.php` の 3 か所。`settings.php` の `database` を読み、MySQL なら「まだ使えません」で止める | 変わらない | 低い |
| 3 | 表の目録 | 目録のクラス `Schema`（クラスの DDL の写し。§2.4）、取りこぼしの試験、MySQL で開くときにまとめて作る | 変わらない（SQLite では目録を読まない） | 低い（クラスは触らない。表を足す PR は、試験に言われて目録に 1 行足す） |
| 4 | MySQL の層 | `MysqlDb`・文のクラス・読み替え・台帳・錠・移行・接続の設定。`test-db.php`。CI に DB の組（まず `test-db.php` と `test.php`） | 変わらない（層を通らない） | 低い（新しいファイル） |
| 5 | 試験を両方で | 試験の開き方を寄せ、CI の MySQL の組を広げる（ファイルごと） | 変わらない | 中（試験のファイル） |
| 6 | バックアップと移し替え | jsonl の形、MySQL の写しと復元、`--db-export`・`--db-import`、自己試験の使い捨ての前置き | 変わらない（SQLite は今の形） | 中（`Backups.php`・`Updates.php`） |
| 7 | インストーラー | データベースの設定の段（§4.1）、`tools/diagnose.php`、安全性の状態の項目 | — | 中（`tools/installer.php`） |

- 1〜3 は SQLite のままで入れられ、それぞれ単独でも意味がある（1 は SQL の整理、2 は開き方の整理、3 は表の一覧）
- 表を足す PR が並行で入り続けても、3 の取りこぼしの試験が落ちるので気づける（直すのは目録に 1 行足すだけ。何をどこに足すかは失敗の文が言う）
- エディションの MySQL 対応は、単独の形にエディションを足すときに、§3.5 の方針で行う（上の 7 つには入れない）

### 6.1 進み具合

| 順 | ブランチ | 状態（2026-12-12） |
|---|---|---|
| 1 | `feat/sql-portable-20261212` | 実装した。§1.3 の 14 文を直し、試験 `test-sql-portable.php` を足した（CI と `test-docker.sh` に 1 行ずつ）。持ち主の決定（§7.1）の記録と §3.3・§3.4 の書き直しも、このブランチに入れた |
| 2 | `feat/db-open-20261212`（1 のブランチから） | 実装した。`Db`（`Db::connect` と `Db::open`）を `PageStore.php` に置き、WebGenEngine が PDO を作る所をすべてそこに寄せた：`PageStore::openDatabase`・入口 3 つ（`standalone-entry.php`・`trusted-front.php`・`router.php`）・`Editions.php`（新しいエディション）・`Backups.php`（写しの 3 か所）。`busy_timeout` は `Db::open` が入れる（今までどおり、入口 2 つは 5 秒、開発用の `router.php` と新しいエディションは入れない）。`settings.php` の `database` は、null か無いときだけ通し、MySQL を名指しすると「この版では使えません」で止める（何も作らない）。試験は `test-standalone.php` に 3 件 |
| 4 | `feat/mysql-layer-20261212`（2 の、main を取り込んだ origin のブランチから。2 がまだ main に無いため） | 目録に依らない部分を実装した（下）。表を作るのは §2.4 の「PR 4 の形」。入口は `settings.php` の MySQL を断ったまま（`Db::NOT_YET`） |
| 3 | `feat/table-catalog-20261212`（main から） | 実装した（下）。入口は `settings.php` の MySQL を断ったまま（`Db::NOT_YET`。§6 の 5 のあとで外す） |
| 5 | `feat/mysql-tests-20261212`（main から。PR #178、マージ済み）と `feat/mysql-backups-20261212` | 第 1 段・第 2 段・第 3 段（下）。CI の `mysql` の組で 11 のファイル（`test-db`・`test-db-rows` と 9 つの試験）を回す |
| 6 | `feat/mysql-backups-20261212` | バックアップの行の形、`--db-export`・`--db-import`（§4.2 の「実装したこと」）。更新の自己試験と `backupDigest` は見送り。試験 `test-db-rows.php`（新しい） |
| 7 | `feat/installer-db-20261212` | データベースの設定の段（§6.2）。入口と同じスイッチ（`Db::NOT_YET`）で、今のリリースのビルドには出ない。試験 `test-installer-db.php`（新しい）。`tools/diagnose.php` と安全性の状態の項目はまだ |

- **§6 の 5 の第 1 段で入れたもの（2026-12-12）**：
  - `test-db-open.php`（新しいファイル。名前が `test` で始まるので、ソースを読む試験は拾わない）：`TestDb::open($dsn)`・`TestDb::connect($dsn)`・`TestDb::sqliteOnly($what)`
    - SQLite のときは `PageStore::openDatabase`・`Db::connect` そのもの。何も出力しない
    - `WGE_TEST_MYSQL` があるときは MySQL で開く。`sqlite::memory:` は新しい空のデータベース（その回の前置きのうち、接続がもう無いものを空にして使い回す。無ければ新しい前置き）。`sqlite:<ファイル>` はそのファイルのデータベース（ファイルがある間は同じ前置き。SQLite と同じく空のファイルを作る）
    - 空にするのは、台帳にある表の行。採番は 1 に戻す（SQLite の `INTEGER PRIMARY KEY` は行が無くなると 1 から）。目録に無い表は消し、台帳を空にする。目録の表と版は残す
    - 終わりに、その回の前置きの表をすべて消し、「作った前置き・空にした回数・開くのにかかった秒・飛ばした SQLite に固有の確かめ」を 1 行出す
  - 載せた試験（CI の `mysql` の組。小さい順、最後に `test.php`）：`test-notfound.php`・`test-redirects.php`・`test-media.php`・`test-taxonomy.php`・`test.php`。開き方を `TestDb` に寄せた（`PageStore::openDatabase` の 79 か所と、古い版の表を手で作る 2 か所の `new PDO`）。ほかの試験の `new PDO`・`openDatabase` は、並行の作業と重ならないよう、載せるときに寄せる
  - MySQL で飛ばす確かめ（`TestDb::sqliteOnly`）：古い版の表を手で作る確かめ 2 つ（`test.php`。MySQL では目録が今の版の形で作るため）、バックアップと復元 3 つ（`test.php`・`test-taxonomy.php`・`test-media.php`。バックアップは SQLite のファイルの写しで、MySQL の形は §6 の 6）。`test-media.php` の「台帳の差は `media` とその鍵の索引」は、MySQL では `media` だけ（SQLite だけが鍵の索引を台帳に持つ）
  - 載せていない試験と理由：
    - 入口（`standalone-entry.php`）を子のプロセスで動かす試験（`test-standalone`・`test-operations`・`test-update`・`test-forms`・`test-mail`・`test-wp-import`・`test-design`・`test-analytics`・`test-tag-manager`・`test-security`・`test-passkeys` など）：入口は `settings.php` の `database` を `Db::NOT_YET` で断る。試験のために通す道（環境変数・定数）は、`NOT_YET` をどうするかの判断の一部なので入れていない。子が SQLite に書き、親が MySQL を読む食い違いにもなる（第 2 段で、持ち主の判断 (b) の定数により `test-standalone`・`test-wp-import` を載せた。下）
    - エディション（`test-editions`・`test-switch`・`test-editions-admin`・`test-edition-visibility`）：範囲の外（§3.5）
    - `test-site-source`・`test-theme-parts`：入口を読む所と、SQLite のファイルを読む所がある。第 2 段で見る
    - `test-review.php`：CI の一覧に無い（今の CI でも回っていない）ので触っていない
  - CI の `mysql` の組は 1 つのステップで全部を回し、落ちたファイルを最後にまとめて返す（1 つ落ちても残りを回す）。ファイルごとの秒を出す
  - 手元の確かめで見つけて直したもの（§8.8）：台帳の列 `sql` が予約語（層が引用符で囲む）、別名の無い派生表 2 つ（`Api.php`・`FormRules.php`。MariaDB で構文の誤り）、`Redirects::add` の同じ表の副問い合わせ（MySQL では 1093 になりうる。未確認）。どれも SQLite の答えは変わらない
- **第 1 段の CI（run 48823220277、4 つの組とも同じ）**：`test-db` 209・`test-notfound` 86・`test-media` 80（飛ばした 1）・`test.php` 1,966（飛ばした 3）が通った。MySQL 8.4 で `test.php` 29 秒（開くのに 12.4 秒、前置き 38 個）、`test-taxonomy` 12 秒。MariaDB 10.5 で 14 秒・9 秒。`test-redirects`・`test-taxonomy` は WordPress の取り込みで落ちた（下）
- **第 2 段（2026-12-12）**：
  - 取り込みの落ちた理由：`Api::inOneWrite` と `Taxonomy::locked` は、自分の `BEGIN IMMEDIATE` が SQLite に「cannot start a transaction within a transaction」で断られることで、呼び手のトランザクションの中にいると知る（そのときはその一部として動く。`Taxonomy` は SAVEPOINT）。層の断りの文が違ったので、取り込みのトランザクションの中で落ちていた。層は SQLite と同じ文で断る（開いているトランザクションはそのまま続く）。コードの文を読むのはこの 2 か所だけ（grep）
  - `TestDb::end()` は、試験が開いたまま残したトランザクションを、表を消す前に取り消し、その数を言う（落ちた試験が錠を持ったまま後片付けを待たせないため）
  - 入口：**持ち主の判断は (b)**。入口を読む前に定数 `WGE_TEST_DATABASE` を定めたときだけ、`settings.php` を使わない形（`WGE_HOME` なし）で、その MySQL の設定を `Db::NOT_YET` を通して使う。`WGE_HOME` がある形（レンタルサーバーの `index.php`）では読まない。本番では誰も定めない。環境変数（案 a）は本番の環境でも通る道になるので選ばなかった
  - `TestDb::entryArgs($dataDir)`：入口のコマンドに足す `-d auto_prepend_file=…`。その中で定数を、`$dataDir/wge.sqlite` のデータベースの前置きで定める。親の `TestDb::open('sqlite:' . $dataDir . '/wge.sqlite')` と同じ前置きになる（入口は MySQL ではファイルを作らないので、ファイルが一度もできていない間も同じ前置き）
  - 載せた試験に足したもの：`test-wp-import.php`・`test-standalone.php`。MySQL で飛ばす確かめ：バックアップと復元（`test-wp-import` 3・`test-standalone` 1）、古い版の表を手で作る確かめ（`test-wp-import` 1）。`test-wp-import` の、メモリを測るために別の PHP で動かす所は、その中で SQLite のまま。`test-standalone` の入口の `--cron` は、MySQL では `WGE_BACKUPS=0` で回していた（cron は既定で日ごとのバックアップを取るが、その MySQL の形がまだ無かった。§6 の 6 で行の形を入れ、76d3538 で外した）
  - `test-db.php`：part 2 に、定数を定めても `WGE_HOME` があれば断ること、part 5 に、定数で入口が MySQL を使い `wge.sqlite` を作らないこと
  - CI の `mysql` の組は、4 つの DB すべてで 7 つの試験を回す（第 1 段の時間から見積もって 1 つの組で数分。延びすぎたら、重いものを MariaDB 10.11 と MySQL 8.4 だけにする）
  - まだ載せていない：`test-forms.php`（`PRAGMA query_only`、`trusted-front.php` を子のプロセスで動かす所、`type || ' ' || name` の連結＝MySQL では OR、バックアップの写しを開く所の手当てが要る）、`test-operations.php`（第 8 部から後がバックアップの写し。第 6 部の `--cron` が日ごとのバックアップを取る）。第 3 段で載せた（下）
- **第 3 段（2026-12-12、`feat/mysql-backups-20261212`）**：`test-forms.php`・`test-operations.php` を載せた
  - 層の `sql_mode` に `PIPES_AS_CONCAT` を足した（§3.2）。`a || b` が SQLite と同じ文字列の連結になる。本体の SQL に `||` は無く（文字列を読んで確かめた）、試験の `type || ' ' || name` はそのまま両方で動く。`test-db.php` の part 5 に、同じ文が SQLite と同じ答えになる確かめを足した
  - MySQL で飛ばす確かめ：`PRAGMA query_only` で書き込みを断らせる所、`CREATE VIEW` で表を壊す所、`trusted-front.php`（データは SQLite。§3.5）、バックアップ（`test-forms` 1・`test-operations` の第 8 部から後）。§6 の 6 のあと（76d3538）、`test-standalone`・`test-operations` の第 6 部の入口の `--cron` は MySQL でも日ごとのバックアップを取る（行の形）。ほかのバックアップの確かめ（6 か所と第 8 部から後）は、まだ SQLite だけ。Api を通して取る・戻すことは、MySQL では CI でも確かめていない
  - `test-forms` のバックアップの確かめは、表の有無を写しのファイルではなく `manifest.json` の `tables` で見る形にした（SQLite での答えは同じ）

- **§6 の 3 で入れたもの**：
  - `Schema.php`（新しいファイル。`tools/build-rental.php` の一覧と `standalone-entry.php` に、`MysqlDb.php` と並べて足した）：`Schema::TABLES`（49 表・63 文）、`digest()`（目録の版）、`has()`（目録の文か）
  - `MysqlDb`：開くときに目録の版を見て、違えば `GET_LOCK` を取って無い表・列・索引を足し、版を書く（§2.4）。コードの `CREATE TABLE`・`CREATE INDEX`・`ADD COLUMN` は、目録の文なら台帳に書くだけ（列は何もしない）。目録に無い文は、無ければ作る（トランザクションの中なら断る）。2 つ目の接続（PR 4 の形）は消した。`PRAGMA table_info` は目録の表なら目録から答える
  - `MysqlSql::catalog()`（目録とサーバーにあるものから、流す文の一覧。純粋な関数）・`MysqlSql::sqliteColumns()`（`PRAGMA table_info` の答え）
  - 試験 `test-db.php`：part 4 に目録の試験（§2.4、§8.7）、part 5 を目録の形に（§8.7）。`--sql` は目録から出す
  - SQLite の側は変えていない（目録を読まない。「機能を使うまで表を作らない」のまま）

- **PR 4 で入れたもの**：
  - `MysqlDb.php`（新しいファイル。`tools/build-rental.php` の一覧に足し、`standalone-entry.php` が読む）：`MysqlSql`（読み替え。純粋な関数だけ）・`MysqlDb`（PDO を継ぐ）・`MysqlStatement`（PDOStatement を継ぐ）
  - 読み替え：表の名前の前置き（位置で）、`sqlite_master` → `{前置き}_master`、`INSERT OR IGNORE`（ふつうの INSERT と重複の扱い）・`INSERT OR REPLACE`・`ON CONFLICT … DO UPDATE`・`RELEASE`・`PRAGMA`（`foreign_keys`・`busy_timeout`・`table_info`）、`CREATE TABLE`・`CREATE INDEX`・`ADD COLUMN` の型（§3.3・§3.4）。`ATTACH`・`DROP`・`VACUUM`・`WITH`・ほかの `PRAGMA` は断る
  - 接続：§3.2 の設定、版と照合順序（MySQL 8.0.17 以上は `utf8mb4_0900_bin`、MariaDB 10.5 以上は `utf8mb4_nopad_bin`。古ければ断る）、錠（`{前置き}_lock` の 1 行。トランザクションの外の書き込みも錠を取る。2 つ目のトランザクションは断る）
  - `Db::open` は、`settings.php` の `database` があれば `MysqlDb` で開く。`Db::databaseProblem` は形を確かめる（キー・driver・host・name・user・password・port・prefix。パスワードを言わない）。入口は、形が正しくても `Db::NOT_YET` で断る（§6 の 3 と 5 のあとで外す）
  - `PageStore::openDatabase` を、PDO を作る所と表を作る所（`PageStore::makeTables`）に分けた
  - 試験 `test-db.php`（下）。CI の PHP の組（8.3・8.4・8.5）でサーバーなしの部分を、新しい組 `mysql`（PHP 8.3、MariaDB 10.5・10.11、MySQL 8.0・8.4 を `services:` で）でサーバーありの部分を回す。CI の DB のパスワードは、その組の中だけの仮の値

- `Db` を別のファイルにせず `PageStore.php` に置いた理由：`Reviews` と同じく、`PageStore.php` を読むすべての入口と試験がそのまま使える。別のファイルにすると、`tools/build-rental.php` の本体の一覧と、本体の一部を写して動かす試験（`test-wp-import.php`・`test-operations.php`）の一覧も変える必要があり、並行の作業と重なる。MySQL の層（PR 4）は新しいファイルにし、そのときに一覧へ足す
- まだ `new PDO` があるのは、`tools/diagnose.php` と `tools/installer.php`（PHP 7.0 で読める単独のファイル。SQLite が使えるかを調べるだけ）と、試験のファイル（PR 5 で寄せる）
- `test-sql-portable.php` は、14 文の今の文字列がコードにあることも確かめる。`WpImport.php`（3 文）・`FormRules.php`（1 文）など、その文を書き換える PR はこの試験も落とすので、試験の `now` の文字列を合わせる（書き換えた文が両方の DB で動く形のままであることを確かめてから）
- PR 2 で回していない試験：`test-update.php`（一式の `--self-check` と cron が新しい開き方を通る）、`test-switch.php`・`test-editions-admin.php`・`test-edition-visibility.php`（`trusted-front.php` の開き方を通る）、Apache・インストーラー・PHP 8.4・8.5（CI）
- PR 2 で回した試験（PHP 8.3.36）：`test-standalone.php` 906（足した 3 件のうち MySQL を断る 1 件は、直す前のコードで落ちることを先に確かめた）・`test.php` 1,723・`test-operations.php` 198・`test-site-source.php` 176・`test-security.php` 343・`test-editions.php` 82 件がすべて通った。`router.php` は構文の確かめだけ

### 6.2 §6 の 7：インストーラーのデータベースの段（2026-12-12、`feat/installer-db-20261212`）

§4.1 の 2・3 を入れた。§6 の表の 7 のうち `tools/diagnose.php` と安全性の状態の項目、§4.1 の 1 はまだ（下）。

- **スイッチは 1 つ（推奨で決定）**：
  - インストーラーが MySQL を出すのは、一式の入口が MySQL を受けるときだけ。`tools/build-installer.php` が一式の `PageStore.php` を別の PHP で読み込み、クラス `Db` があって定数 `Db::NOT_YET` が定義されていないときだけ、インストーラーの `WGE_MYSQL` を true にする（文字列では探さない。型付きの定数 `public const string NOT_YET` でも同じに読む。§6.2.1 の低 1）。読み込めない・`Db` が無いときは閉じる側（ビルドが止まる）
  - `NOT_YET` を外せば、同じビルドでインストーラーも MySQL を出す。インストーラーの側に外す所は無い
  - 試験のためのビルドだけ `--try-mysql` で開く。入口は `NOT_YET` で 503 を返すので、このビルドは切り替えの前の確かめ（`index.php` の応答）で止まり、設置を終えられない。誤って配っても、安全側に止まる → 2026-12-12 に `NOT_YET` を外したので、リリースのビルドも `--try-mysql` のビルドも MySQL を出し、切り替えまで通る（§6.3）。`--try-without-sqlite`（SQLite を無いものとみなす。試験用）も同じく、リリースのビルドでは `WGE_TRY_NO_SQLITE` が false のまま（試験で縛る）
- **`NOT_YET` のあいだの形（推奨で決定）**：段は作るが、リリースのビルドでは画面に出さない（今までの画面と同じ）。サーバーも、`site` の `database: mysql` と `configure` の MySQL の設定を「このバージョンの WebGenEngine では、MySQL・MariaDB はまだ使えません。データベースは SQLite を選んでください。」（`db-not-yet`）で断り、何も作らない
- **選ぶ所（推奨で決定）**：「公開サイトの場所」の画面に「データベース」の欄を足した（SQLite が既定、MySQL・MariaDB）。展開の前に選ぶので、SQLite の人は今までどおり 1 回の「設置を始める」で終わる。この PHP に pdo_mysql が無ければ MySQL は選べず、その理由を欄の下に書く。状態のファイルに置くのは、選んだもの（`sqlite`／`mysql`）だけ
- **データベースの設定の段**：MySQL を選んだときは、展開と照合のあと「設定を書き込み」の所で止まり、欄を出す
  - 欄：ホスト名（`localhost`）・データベース名・ユーザー名・パスワード。「詳細な設定（ポート・テーブル接頭辞）」を畳んで、ポート（3306）と前置き（`wge_`）
  - 画面の言葉（推奨で決定）：前置きの欄は「テーブル接頭辞」（§4.1 の案は「表の名前の前置き」）。wording.md の規則 1 で、WordPress の日本語の設置画面と同じ言葉にした（レンタルサーバーで WordPress を設置した人が見たことのある言葉）。権限は「テーブルの作成・変更・削除」（用語表の「作成」「削除」）、版は「バージョン」（インストーラーのほかの文と同じ）、InnoDB は「ストレージエンジン（InnoDB）」（phpMyAdmin の言葉）
  - 上の「サーバー会社ごとの作成の手順」（畳む）：§3.8 の 6 社（エックスサーバーとシンは 1 つ）と「そのほかのサーバー」を 1〜2 文ずつ。リンクは §10 の公式の資料だけ（新しいタブ、`noopener noreferrer`）
  - ボタンは「接続を確認して続ける」。通れば、そのまま切り替えに進む
  - 断りは欄の下に出し（「続きから試す」の枠ではなく）、関係する欄に戻る（ポートと前置きなら畳みを開く）。通ったらパスワードの欄を空にする
- **サーバー（`tools/installer.php`）**：
  - 「接続を確認」は、`configure` に `database` を付けて送る形にした（別の操作は作らない。§4.1 の「接続の確認が通った要求の中で、そのまま `settings.php` に書く」）
  - 展開の照合（`wgi_same`）のあと、何かを書く前に、欄を確かめる（ホスト名・ポート・データベース名・ユーザー名・パスワード・前置き。パスワードは前後の空白も含めてそのまま）。次に、展開した本体の `MysqlDb::installCheck` を読んで呼ぶ。PHP 8.3 の確かめのあとなので、インストーラー自身は PHP 7.0 で読める書き方のまま（§4.1 の「7.0 でも動く書き方」は、本体を呼ぶ形にしたので要らなくなった）
  - 通ったときだけ、`settings.php` の `'database' => null,`（ちょうど 1 つ）を設定の配列に置き換える。表は作らない
  - パスワードの入った `settings.php` は、PHP がだれとして動くか（`wgi_private()`）によらず持ち主だけにする（`wgi_write_secret`：脇に書く一時ファイルから `umask(077)`、0600 にしてから名前を変える）。0600 にできなかったとき（読めるのが持ち主だけでないとき）は、設置の完了の画面で「FTP で権限を 600 に」と言う（`settingsOpen`）。SQLite のときの `settings.php` は今までどおり（PHP が持ち主として動くときだけ 0600。§6.2.1 の低 2）
  - 断りの文は理由ごとに決まった文（`wgi_db_said`）。サーバーの文と例外の文は使わない。バージョンは数字の部分だけ（「MySQL 5.7」「MariaDB 10.4」）。番号は「（エラーコード: …）」、足りない権限は「（詳細: CREATE）」の形で文に添える（wording.md）。5.7 は「管理画面で MySQL 8 のデータベースを作成してください（ConoHa WING では、データベースのマイグレーションで移行できます）」
  - 例外は 1 つも外に出さない（`catch (Throwable)` で「接続できませんでした」に）
- **`MysqlDb::installCheck`**：接続のあとの問い合わせ（版・照合順序・InnoDB・前置きの表・権限）も try に入れ、投げたら理由 `query`（番号つき）にした。PDOException の文は利用者とホストを含むため。引数に `#[\SensitiveParameter]`。番号は `errorInfo` から取り、無ければ文の `[dddd]` から。接続は 5 秒まで、そのあとの読み込みは確かめのあいだだけ `mysqlnd.net_read_timeout` を 10 秒にして縛り、終わったら戻す（`PDO::ATTR_TIMEOUT` は接続までの上限で、受けて何も言わない相手は 86400 秒まで待つため。§6.2.1 の低 3）
- **やり直しの道（推奨で決定）**：MySQL の設定は状態のファイルに無いので、`configure` のたびに送る
  - MySQL を選んだのに `database` が無い `configure` は `db-missing` で断る。**黙って SQLite で書かない**
  - SQLite を選んだ設置に `database` が来れば断る
  - 切り替えの前の確かめが失敗して `configured` が戻ったとき、再読み込み、「続きから試す」では、画面がこの段の欄を出し直す（入力はページを開いている間だけ残る）
  - 「最初からやり直す」は、WebGenEngine のフォルダごと `settings.php` を消す（今までどおり）
- **ひな形の行**：`build-rental.php` の `settings.php` に `'database' => null,`（説明つき）。`build-installer.php` はちょうど 1 つあることと `MysqlDb.php` があることを確かめ、インストーラーの `wgi_settings` もちょうど 1 つでなければ止める（§11 の 3 か所がそろった）
- **試験**：
  - `test-installer-db.php`（新しい）：PHP の組み込みサーバーで、リリースのビルド（R）と試験のためのビルド（T）を、FTP の確認から流す（`checked` は申告を信じる）
    - R：スイッチ（`WGE_MYSQL` が入口の `Db::NOT_YET` の逆であること）、MySQL を断り何も作らないこと、知らない値を断ること、SQLite で切り替えまで（`'database' => null,`、0600）。途中で `settings.php` に形の正しい MySQL の設定を入れると、`index.php` が 503 を返し、パスワードを言わないこと（試験のためのビルドが切り替えの前で止まる理由。サーバーなしで測れる）
    - T：欄ごとの断り（22 通り）、ホスト名にポートを付けたときの文
    - T、サーバーなし：この PHP に pdo_mysql が無ければ `db-no-driver`、あれば何も待っていないポートで `db-unreachable`（環境ごとに 1 つに決める）
    - T、`WGE_TEST_MYSQL` があるとき（CI の `mysql` の組）：パスワード違い・データベースが無い・利用者のいる前置き・読むだけのユーザー（足りない権限の名前）・空の前置きの表（使う）。通ったあとの `settings.php`（入口が読む形、0600）、表が増えないこと、切り替えの前の確かめで止まること、止まったあとも `database` の無い `configure` を断ること
    - どの返事にも、状態のファイルにも、パスワードが無いこと。「最初からやり直す」で WebGenEngine のフォルダが消えること
    - CI の `php` の組（8.3・8.4・8.5）と `mysql` の組（4 つの DB）、`test-docker.sh` に足した
  - `test-installer.php`（Apache）：E に 2 件（スイッチと、MySQL を断ること）。SQLite の道は main と同じ件数（210 → 212）
- **手元で回した試験（2026-12-12）**：
  - `test-installer-db.php` 43（main を取り込んだあと、`test-docker.sh` の置き方で PHP 8.3.36・8.5.12。どちらも pdo_mysql が無いので `db-no-driver` の道）
  - 次の件数は main を取り込む前のもの
  - `test-installer.sh`：Apache 212・fileowner なし 5（PHP 8.3.36）、PHP 7.0.33 の古い PHP の画面 1
  - `test-db.php` 176（8.3.37・8.5.12）・`test-update.php` 207・`test-security.php` 343・`test-standalone.php` 913（8.3.37）
  - `php -l`：`tools/installer.php` を PHP 7.0.33 と 8.3 で
  - 画面の通し（main を取り込んだあとに 1 回。Playwright の使い捨てのプロファイル、Chromium 1255、Apache と PHP 8.3.36）：13 件。そのあと文言だけ変えた（「テーブル接頭辞」など、上の「画面の言葉」）。通しは回し直していない
    - リリースのビルドでは「データベース」の欄が出ない
    - 試験のためのビルド：欄が出て SQLite が選ばれている。pdo_mysql が無いので MySQL は選べず、その理由が出る
    - 展開のあと「設定を書き込み」で止まり、見出しに移る。既定値（localhost・3306・wge_）
    - 空の欄は画面で止め、その欄に戻る。ポートの断りはサーバーの文で、畳みが開いてポートに戻る。pdo_mysql が無いことは欄の下に出て、入力は残る
    - 状態のファイルにパスワードが無い。再読み込みでは欄が出直し、パスワードは残らない。「最初からやり直す」で WebGenEngine のフォルダが消える
    - 幅 375 でも崩れない
    - コンソールに出たのは、決まった応答の状態（404 が 2 つ、拒否の確かめの 403 が 2 つ、ポートの断りの 400、pdo_mysql が無いことの 409）だけで、スクリプトの誤りと CSP の違反は無かった
- **まだのもの・確かめていないもの**：
  - 実サーバーへの接続（パスワード違い・権限・通ったあとの `settings.php`）は、手元で一度も動かしていない。手元の PHP のイメージに pdo_mysql が無いため（§7.1 の決定 6）。CI の `mysql` の組が初めて
  - §4.1 の 1（SQLite が無く pdo_mysql があるサーバーで、止めずに MySQL で進む）：`wgi_checks` は今までどおり SQLite が無ければ止める。`NOT_YET` を外すときに入れる → 2026-12-12 に入れた（§6.3 の 5）
  - §6 の 7 の `tools/diagnose.php` と、安全性の状態の「保存先に接続できない」（§3.7）：別のブランチ（`feat/mysql-diagnose-20261212`）で実装（そちらの §3.7・§4.4）
  - WebGenEngine のフォルダを公開フォルダの中に置く形（installer.md の F・J）では、`settings.php` のパスワードを守るのは `.htaccess` と 0600 だけ（SQLite のデータと同じ扱い）
  - 試験のためのビルドの画面で MySQL を選ぶ所は、pdo_mysql が無いので画面からは選べず、`site` の段をページの要求として送って確かめた

#### 6.2.1 独立の安全性レビュー（中以上 0・低 3・情報 4）の直し（2026-12-12）

レビューでは、パスワードを `settings.php` に書く所（13 通りの値で `php -l` が通り、同じ値で読み戻り、何も実行されない）、配布するビルドで MySQL の道が閉じていること、新しい段が CSRF・FTP の確認を迂回しないことが確かめられた。直したもの：

- **低 1：MySQL を開くかを文字列の一致で決めていた**。`str_contains($pageStore, 'const NOT_YET')` は、型付きのクラス定数（`public const string NOT_YET =`）に書き換えると一致せず、開いてしまう。→ 上の「スイッチは 1 つ」のとおり、別の PHP で読み込んで `defined(Db::class . '::NOT_YET')` で決める（`entryTakesMysql`）
- **低 2：PHP がインストーラーの持ち主として動かないサーバーでは、パスワード入りの `settings.php` が 0600 にならなかった**（`wgi_private()` が偽のとき、一時ファイルも umask のまま）。→ 上の `wgi_write_secret` と `settingsOpen`
- **低 3：「5 秒まで」は接続だけで、最初の応答は待ち続けた**（受けて何も言わない相手に 20.9 秒）。→ 上の `mysqlnd.net_read_timeout`。mysqlnd（wordpress:php8.3-apache の mysqli で同じ仕組み）で、25 秒黙る相手に、そのままでは 25.0 秒、10 秒にすると 10.5 秒でエラー 2006 になることを確かめた。`tools/diagnose.php` の確かめにも同じものを入れた（§4.4。別のブランチ）
- **情報**：
  - パスワードを受ける `wgi_do_configure`（`$in`）・`wgi_database`（`$value`）・`wgi_settings`（`$database`）に `#[\SensitiveParameter]`。属性はその行だけに置く（PHP 7.0 では `#` からの注釈として読まれる。7.0 の `php -l` で確かめた）
  - `port` が数でも文字列でもない値（`1e300`・`true`・配列）は、黙って 3306 にせず `db-port` で断る
  - `do: state` は、FTP の確認の前には `mysql`（pdo_mysql の有無を含む）を返していなかった（`wgi_state_answer` の確認の前の `return` のあと）。試験で縛った（確認の前の答えに `mysql` が無いこと）
  - 前からある「そのほかのフォルダ」の見出し（「フォルダの場所」）が、選んでいなくても出ていた（`label { display: block }` が `hidden` に勝つ）。→ `[hidden] { display: none !important; }`。これで変わる所はもう 1 つあり、`button { display: inline-flex }` が勝っていた「このまま進む」（`#install-anyway`）が、どの失敗の枠にも出ていたのが、公開サイトのアドレスの確かめの注意のときだけになる（もとの意図どおり）。`hidden` を持つほかの要素（section・div・p・form・fieldset・input・progress）は CSS で display を決めていないので変わらない。ブラウザでは確かめていない
- **試験**（`test-installer-db.php`。どれも直す前に落ちることを先に確かめた。下の 2 つは pdo_mysql のある所だけで動く）：
  - 型付きの定数に書き換えた写し（`packages/`・`tools/`）のビルドが `WGE_MYSQL` を false にすること（直す前は true で落ちた）
  - `[hidden]` の規則・`#[\SensitiveParameter]` の 3 か所・`port` の 3 通り（直す前は落ちた。`port` は `db-no-driver` になっていた）
  - T の組み込みサーバーを fileowner なし（`disable_functions=fileowner`。WebGenEngine のフォルダは編集画面のフォルダの中）で動かし、`WGE_TEST_MYSQL` があるときは、通ったあとの `settings.php` が 0600 で `settingsOpen` が false であること（CI の `mysql` の組だけ。直す前に落ちることは手元では確かめられない）
  - pdo_mysql があるときは、受けて 40 秒黙る相手に、25 秒より前に `db-unreachable`（か `db-connect`）で返ること（CI の組だけ。同上）
- **回した試験（main 9b460cd・df0418d を取り込んだあと）**：`test-installer-db.php` 51（PHP 8.3.37。直す前は 45 通過・6 落ち）、`test-installer.sh` の Apache 212・fileowner なし 5・PHP 7.0.33 の画面 1、`php -l tools/installer.php`（PHP 7.0.33）。レビューの PoC（poc1〜3）を当て直し、型付きの定数のビルドが `WGE_MYSQL` false、`port` の小数が `db-port` になった。画面の通しは回していない（`[hidden]` は CSS の規則があることを試験で見た）

### 6.3 `NOT_YET` を外す前の条件（2026-12-12。持ち主に伝える一覧）

**2026-12-12、`feat/mysql-on-20261212` で外した**（下書きの PR。独立のレビューと CI のあとにマージする）。入口は `settings.php` の MySQL・MariaDB を受け、インストーラーは同じビルドで MySQL を出す（`WGE_MYSQL`。§6.2 のスイッチは、`NOT_YET` をまた置く版のために残し、試験で縛る）。以下は外す前の条件の一覧と、そのときの状態。

**済み（main に入っている）**
- §6 の 1〜6：SQL を両方で動く形に、`Db::open`、表の目録、MySQL の層、試験を両方で（CI の `mysql` の組、MariaDB 10.5・10.11、MySQL 8.0・8.4）、バックアップの行の形と `--db-export`・`--db-import`
- §6 の 7：インストーラーのデータベースの段（#186。独立のレビューの低 3・情報 4 を直した）、サーバー診断の MySQL の確かめと、安全性の状態の「保存先のサーバー」（#190。レビューは高・中・低 0、情報 5）
- メモリの件：書き出しのあいだだけ `ATTR_USE_BUFFERED_QUERY` を外す（#184）
- 版の更新の MySQL 対応（#197）：自己試験を使い捨ての前置きの表で回して消す、`Updates::backupDigest` を行の形に（§4.2 の「更新の自己試験の実装」）
- 小さな直し（#198）：保存先に接続できなかった書き留め（`MysqlOutage`）をリンク越しに読み書きしない・ありえない値を受けない、エラー番号の読み方を 1 か所に
- **MySQL の層の独立の安全性レビュー**（#197 の acfdb58 と #198 を含めて）：重大・高・中 0、低 7、情報 3。レビュー担当は `NOT_YET` を外すことに反対しない（外す前に低 1〜4 を入れることを勧めた）

- レビューの低 7 件の直しと、`Updates::serverWouldNot` を `MysqlDb::errorNumberIn` に寄せること（#205。§6.4。2 回目の見直しの低 1 件と、CI の MariaDB の `LIKE` も）

**`NOT_YET` を外す PR（`feat/mysql-on-20261212`）で入れたもの**
1. 入口の `Db::NOT_YET` を外した。インストーラーの `WGE_MYSQL` は、同じビルドで自動で開く（§6.2）。スイッチは、コピーに型付きの `NOT_YET` を置いたビルドが MySQL を出さないことで縛る（`test-installer-db.php`）
2. `test-update.php` を CI の `mysql` の組に載せた。第 16 部が、`settings.php` にそのサーバーを書いた一式を、一式の入口（cron とコマンド）で最後まで更新する：パッチの版が自己試験（使い捨ての前置きの表）のあと切り替わり、試用の試験を通って残ること、切り替えのバックアップが行の形であること、自己試験に落ちる版に切り替わらないこと、試用で落ちる版から前の版に戻ること。どの場合も、サイトの行は変わらず、使い捨ての表は残らない
3. 入口が MySQL に接続できないときの Web の 503 を通る試験（`test-installer-db.php` の R：インストーラーが置いた一式で、ページは文、API は JSON、どちらもエラーの番号だけ。pdo_mysql の無い PHP では、設定の断りの 503）。`settings.php` の MySQL を入口が読み、`WGE_HOME` のときは試験の定数を読まないことも（`test-db.php`）。CI のサーバーでは、インストーラーの T が切り替えまで通り、前置きに表が作られる
4. **移設と手での復元の手順**：standalone.md §8.8（`settings.php` の `database` と `ssl` の書き方と `chmod 600`、バックアップの行の形、`--db-export`（書き出し先はデータのフォルダの中）・`--db-import`、手での復元は `--restore-backup <名前>`）と、README の短い節
   - **独立のレビュー（a1a4d97）の中で直した**：最初の版は、手での復元を「バックアップのフォルダを `--db-import --replace` に渡す」としていた。`Backups::import` は manifest の表を `Backups::KEPT` の区別なく置き換えるので、バックアップのあとに無効にした利用者・変えたパスワード・取り消したプラグインの承認が戻った（画面の「戻す」は残す）。→ `--restore-backup <名前>` を足した（画面と同じ Api の復元を呼ぶ：戻す前のバックアップ、`RESTORED` の表だけを戻し `KEPT` は今のまま、写真、ページの書き直し、監査の記録）。`--db-import` は書き出し（manifest の `kind` が `export`）だけを受け、バックアップ（`auto`・`manual`・`restore`・`update`）は `--restore-backup` を案内して断る。`Backups::import` 自身は、版の更新の自己試験（`Updates::fillCheck`）が使うので変えていない。試験は `test-db-rows.php` の第 5 部（レビューの PoC と同じ流れ。直す前の入口で 3 件落ちた）
   - 同じレビューの低：書き出し先の例をデータのフォルダの中にした（公開フォルダは名前で見るので、`docs` などは断れない）。手で書く `settings.php` に `chmod 600` を書いた
5. インストーラーの §4.1 の 1：SQLite が無いか古く、MySQL を出せる（`WGE_MYSQL` と pdo_mysql）なら、注意（`warn`）を出して止めずに進み、SQLite は選べない（画面で選べず、選ばれても 409 `db-no-sqlite`）。どちらも無ければ今までどおり止める。試験は、SQLite を無いものとみなす試験用のビルド（`--try-without-sqlite`）で（`test-installer-db.php` の N）
6. CI の `mysql` の組に、PHP 8.4（MariaDB 10.11）と 8.5（MySQL 8.4）を足した（下の持ち主の判断の 1 つ目。8.5 で非推奨になる `PDO::MYSQL_*` の代わりに `Pdo\Mysql::*` を読む道を、試験でも通す）

**まだのもの（外す前に要る）**
1. **統合試験の MySQL での飛ばし**（§6.1）。**#218 で済んだ（2026-12-12、§6.5）。主担当の判断で、#218 を先にマージしてから、この PR をマージした。** 以下は分ける前の記述。この PR には入れず、別の PR に分ける（2026-12-12 に数えた大きさ：`TestDb::sqliteOnly` で飛ばしている所が 7 ファイルに 16 か所。組に載っていない 11 の試験（下の 8 つと `test-editions`・`test-switch`・`test-plugin-tools`）は `TestDb` を使っておらず、`PageStore::openDatabase` などで SQLite を直に開く所が 60 余り）。この PR をそれより先にマージするかは、主担当が決める：バックアップと復元を「SQLite のファイルの写し」として飛ばしている 8 か所（`test`・`test-standalone`・`test-taxonomy`・`test-media`・`test-forms`・`test-wp-import`×2・`test-operations` の第 8 部から）を、行の形のバックアップで回す。MySQL の組に載っていない試験（`test-site-source`・`test-theme-parts`・`test-mail`・`test-design`・`test-analytics`・`test-tag-manager`・`test-security`・`test-passkeys` など。エディションは範囲の外、§3.5）を載せるか、載せない理由を書く

**外す前か後か、持ち主が決めるもの（§9 の確かめていないこと。推奨を添える）**
- PHP 8.4・8.5 の pdo_mysql（CI の `mysql` の組は 8.3 だけ。`Pdo\Mysql::ATTR_FOUND_ROWS` の道は未通過）：**外す前**を推奨（CI の組を足すだけ） → `feat/mysql-on-20261212` で足した（上の 6）
- レンタルサーバーの実機（権限・接続数・接続先のホスト・容量の上限での誤り）と、cron（コマンドラインの PHP）からの接続：**外す前**を推奨（要件 R7。§3.8 の 6 社のうち少なくとも MySQL 8 と MariaDB の 1 社ずつ）
  - **持ち主の決定（2026-12-12）：実機なしで進める**（推奨と違う。実機はアカウントの費用が要るため）。`NOT_YET` を外す条件から実機を外し、CI の `mysql` の組（MariaDB 10.5・10.11、MySQL 8.0・8.4）で確かめる。cron からの接続は、CI でコマンドラインの PHP から開く試験（`test-update` など）で見る。実機での振る舞い（権限・接続数・接続先のホスト・容量の上限・大きなサイトでの目録の作り直しの時間）は、§9 の確かめていないことに残す
- 2 つの要求が同時に開いたときの `GET_LOCK`、別の接続の 1412、`INSERT OR IGNORE` の採番の飛び、`max_sort_length` で並べ方が変わる列、UTF-8 でない値が入りうる列の全数、`START TRANSACTION WITH CONSISTENT SNAPSHOT`：外したあとでよい（推奨。SQLite のサイトには影響しない）
- TLS をインストーラーの画面と診断に出すこと（§3.1）：出さない（推奨で決定。`settings.php` に書き足せる）

### 6.4 MySQL の層の独立の安全性レビュー（2026-12-12）と、低 7 件の直し（`fix/mysql-layer-lows-20261212`）

レビューは #197 の acfdb58 と #198 の 031c5e7 を見て、**重大・高・中 0、低 7、情報 3**。サーバーのコードの SQL 607 文を層の読み替えに通し、前置きの無い表の名前が表の位置に残ったもの・カンマのつなぎ・2 つの文・層が断ったものは、どれも 0 だった。直したもの（どれも直す前に落ちる試験を先に入れた。1〜3 はレビューの PoC `rewrite-cases.php` を写した）：

1. **`FROM a, b` の 2 つ目に前置きが付かなかった**（`MysqlSql::dml()` の 1 回目の読みが、FROM・JOIN・INTO・UPDATE の直後の 1 つしか見ていなかった）。→ FROM と UPDATE のあとは、カンマで続く表の並びの 1 つずつを表として読む（別名も）。並びの外のカンマ（`IN (1, 2)`・`ORDER BY a, b`・`SET a = 1, b = 2`）は表にしない。そのうえで、FROM・UPDATE の並びの同じ括弧の深さのカンマ（WHERE・GROUP・ORDER・HAVING・LIMIT・UNION・SET・`ON CONFLICT` などの手前まで）の次が、読んだ表でなければ断る（副問い合わせ・スキーマ付きの名前・JOIN の ON や USING のあとのカンマ。閉じる側。コードはカンマで表をつながない）
2. **文字列の読み方が MySQL と違った**（層は `''` だけを読み、MySQL は `\'` も読む）。→ `SQL_MODE` に `NO_BACKSLASH_ESCAPES`。MySQL でも MariaDB でも、文字列の `\` はただの文字。`ESCAPE` の無い `LIKE` は、MySQL ではエスケープ無し（SQLite と同じ）だが、**MariaDB では `\` のまま**（CI で分かった。§2.3 の `LIKE` の決まりで、値のパターンと `\` を含むパターンには `ESCAPE` を書かせる）。`PDO::quote` は `'` を `''` にする（mysqlnd は、サーバーが返す `NO_BACKSLASH_ESCAPES` の状態を見て書き方を変える）。`Editions.php` の `quote()`（1005 行・1031 行）は、どちらの DB でも `''` で書かれ、層と MySQL の読みが揃うので、答えは変わらない。コードの `LIKE` は `ESCAPE '!'` か、エスケープの要らない形だけ（`\` でエスケープする所は無い。試験の `\_` は、層を通らない試験用の接続のもの）
3. **1 つの文字列の 2 つ目の文を、前置き無しで送っていた**。→ `MysqlSql::statement()` が、文字列の外で後ろに何かが続く `;` を、送る前に断る。接続も `MYSQL_ATTR_MULTI_STATEMENTS => false`
4. **主の接続に待ちの上限が無かった**。→ 接続は 5 秒（`ATTR_TIMEOUT`、`CONNECT_SECONDS`）、読みは 1 回 120 秒（`mysqlnd.net_read_timeout` を接続を作るあいだだけ `READ_SECONDS` にし、作ったら戻す。mysqlnd は接続を作るときにこの値を取る）。上限は 1 回の読み（1 つの文の答えを待つ時間）にかかり、処理の全体にはかからない。読んで考えたこと（**計測はしていない**）：行の形のバックアップの書き出しは 1 行ずつ来るので、120 秒は 1 行の待ち。`--db-import` は 1 行ずつ入れる。要求の文は索引を使う短いもの。いちばん長くなりうるのは、版が変わったときの目録の作り直し（`makeCatalog`）の、行のある表への `ALTER TABLE … ADD COLUMN` と `CREATE INDEX`。MySQL 8 と MariaDB 10.5 以上の列の追加はふつう瞬時で、索引の作成は行の数に比例する（サイトの表は数万行の見込みで、数秒の見込み）。120 秒を超えると接続が切れ（2013）、サーバーの側の作業は続く。次の要求がもう一度作ろうとする。CI の `mysql` の組の試験で上限に当たらないことは見る。大きなサイトでの目録の作り直しの時間は、実機で確かめる（§6.3 のレンタルサーバーの実機）
5. **TLS で接続できなかった**。→ `settings.php` の `database.ssl`（§3.1）。`MysqlDb::connectOptions` が、どの接続にも同じに渡す。インストーラーと診断には出さない（推奨で決定）
6. **誤りの文（ユーザー名とホスト）が記録に入った**。→ `Db::errorShown`：MySQL・MariaDB の誤り（番号 1000 以上）は「database server error N」の番号だけ、SQLite の文はそのまま（`'…'@'…'`・名前を引く「getaddrinfo for … failed」・「connect via …」の形があれば伏せる）。通すのは、cron の報告（`update.error`・`rewrite.error`・`publish:`・`backups:`）、`--db-export`・`--db-import` の理由、版の更新の履歴（自己試験の子の出力を 1 行ずつ。子は `zend.exception_ignore_args=1` で動かし、トレースに引数＝接続の先や利用者名を出さない）。`MysqlDb` は接続を作るあいだ PHP の警告を捨てる（mysqlnd の警告はホスト名を言い、エラーの記録に行く。自己試験なら子の出力から履歴へ。投げられる例外は番号を持つ）。2 回目のレビューの低で、伏せる形を足し、番号を読むのをデータベースの誤りに限った（下）
7. **使い捨ての前置きの形が、サイトの前置きとしても通った**。→ `MysqlDb::problem()` は、`settings.php` の前置きが `wgck`（`THROWAWAY_STEM`）で始まれば断る。インストーラーの欄（`db-prefix`）と診断の入力も同じ。自己試験が開く使い捨ての前置き（`THROWAWAY` の形）は、`MysqlDb` と `Db::open` が、そのときだけ受ける（入口は、差し替える前の `settings.php` の値で確かめる）
- **あわせて**：`Updates::serverWouldNot` は、番号を `MysqlDb::errorNumberIn` で読む（§6.3 の条件）。`errorNumberIn` は、接続の「SQLSTATE[HY000] [2002]」、文の「SQLSTATE[42000]: …: 1142」（SQLSTATE の分類の言葉によらず。前は「error: 」の形だけで、「access violation: 1142」などを読めなかった）、記録の「database server error 1045」（`--db-import` の理由を、版の更新の自己試験が `serverWouldNot` で読む）の 3 つの形を 1 つの式で読む。診断の写しも同じ式（`test-diagnose.php` が縛る）
- **CI（#205 の f51ed1a）**：MySQL 8.0・8.4 は第 5 部（`\` の文字列・`quote()`・接続の設定・黙る相手での読みの上限・引けないホストへの接続で警告が出ないこと）まで通った。MariaDB 10.5・10.11 は `ESCAPE` の無い `LIKE` の 1 件だけ落ちた（上の 2 と §2.3）
- **確かめていないこと**：TLS で実際に繋ぐことは、どこでも試していない（CI の DB に CA が無い）

**2 回目のレビュー（#205、同じレビュー担当。重大・高・中 0、前の低 1〜7 は塞がった、新しい低 1・情報 3）**。レビュー担当の意見は「安全性の面では `NOT_YET` を外してよい。外す前に、この PR の CI を緑にすること（MariaDB の `LIKE`）と、§6.3 の残り」。
- **低：番号の無い行にホスト名が残る形があり、逆に、データベースの外の `[NNNN]` を番号と読んでいた**（伏せられなかった形：TLS の確かめの失敗の「Peer certificate CN=…」、「Unable to connect to tcp://…」、番号の無い「Host '…' is blocked」。逆：「the WXR file: its item[1024] has no title」が「database server error 1024」になった）。→ `Db::errorShown` は Throwable も受け、番号を読むのは `PDOException`（`MysqlDb::errorNumber`）と、PDO の形（`SQLSTATE[…]` に続く番号）の文と、記録の形だけ（`errorNumberIn` から、`SQLSTATE` の付かない「[NNNN]」を読む形を外した。診断の写しも同じ）。伏せる形に `CN=…`・`tcp://…` などの接続の先・`Host '…'` を足した。`installCheck`・`dropThrowaway` の接続も、サイトの接続と同じく PHP の警告を捨てる。`Security::cronStep` の `integrity.error` と、エディションを作れなかったときの 500 の答え（`Editions.php`）も `errorShown` を通す（エディションは MySQL の範囲の外だが、SQLite でも害は無い）
- **情報（直さない）**：
  - 引用符で囲んだ限定子（`"page_meta".id`）には前置きが付かない。MySQL では「知らない列」の誤りになる（閉じる側）。コードは使っていない
  - 目録の DDL が 120 秒の読みの上限を超えた場合：その要求は誤りになり、次に開いたとき、無いものだけを作り直して進む（レビュー担当の読み。計測していない）
  - インストーラーの `'wgck'` の直書き：`MysqlDb::THROWAWAY_STEM` と同じであることを `test-installer-db.php` で縛った

### 6.5 統合試験の MySQL での飛ばしを減らす（2026-12-12、`test/mysql-integration-20261212`。§6.3 の「外す前に要る」の残り）

**飛ばさなくしたもの**（`TestDb::sqliteOnly` の 16 か所のうち 8 か所）：
- バックアップと復元の 7 か所（`test-forms`・`test-media`・`test-standalone`・`test-taxonomy`・`test-wp-import` の 2 か所・`test`）。どれもバックアップを Api か `Backups` を通して取って戻すだけで、写しそのものを読まないので、MySQL では行の形のバックアップでそのまま回る
- `test-operations` の第 8 部から最後まで（バックアップの中身、別のプロセスが書くあいだの写し、残す数、戻すこと、ページの書き直し）。バックアップそのものを読む所は、ある形で読む：
  - 第 8 部：写しの表の一覧と行は、MySQL では manifest の `tables` と `tables/*.jsonl`（`Backups::checkTables` で読み戻し、利用者 1 人と公開中のページ 1 つ）
  - 第 9 部：書き手のプロセスは、MySQL では試験と同じ前置き（`TestDb::entryArgs` の定数）に書き、写しごとにページと版が合うかを `tables/pages.jsonl`・`versions.jsonl` から数える（書き込みの錠を取ったトランザクションで読む、§4.2 の一貫性の確かめ）
  - 第 11 部：読み戻せないバックアップは、MySQL では表の行（`tables/pages.jsonl`）を壊す。前の版のバックアップは、`page_meta` の行から新しい列を除き、manifest のハッシュを書き直して作る

**飛ばしたままのもの**（8 か所。SQLite に固有のこと。`test-wp-import` の 1 か所は、前はバックアップの名で飛ばしていたが、前の版の表を手で作るのが本体なので、その名にした）：`PRAGMA query_only` で書き込みを断る DB（`test-forms`）、表の代わりに置いた `CREATE VIEW`（`test-forms`）、前の版の表を手で作ること（`test` の 2 か所、`test-wp-import` の 2 か所。MySQL では目録が今の版の形で表を作るので、前の版の表は無い）、trusted-front.php（前段の形、データは SQLite。§3.5）の 2 か所（`test-forms`・`test-operations`）

**mysql の組に載せたもの**：`test-site-source`・`test-theme-parts`・`test-passkeys`（どれも DB を 1 か所で開いていたので `TestDb::open` にした。`test-passkeys` の第 9 部の `LockWatchingPdo` は SQLite の錠を見る試験なので、SQLite のまま）

**載せないもの（理由）**：
- `test-editions`・`test-switch`（と `test-editions-admin`・`test-edition-visibility`）：エディションは範囲の外（§3.5。エディションの DB は SQLite）
- `test-security`（DB を開く所が 23）・`test-mail`（10）・`test-analytics`（7）・`test-tag-manager`（7）・`test-design`（6）：開く所が多く、`TestDb` に替える費用が大きい。試しているのは DB の外のこと（安全性の状態の判定・メールと SMTP・ページの頭に書くタグ・テーマ）で、DB に読み書きする道（`Accounts`・`Api`・`Notices`・`Design` の保存）は、組に載っている `test`・`test-standalone`・`test-forms`・`test-operations` で MySQL を通る。`test-security` の「保存先のサーバー」の項目は、SQLite の PDO をサーバーの代わりにして試し、本物の接続は `test-db.php` の第 5 部で通る
- `test-plugin-tools`：プラグインの開発者向けの JSON Schema とサーバーの確かめを突き合わせる試験で、DB は道具として開くだけ（SQLite に固有の所は無いが、MySQL で回す意味が薄い）
- `test-sql-portable`（SQLite の版の幅を見る試験）・`test-php-serialized`・`test-zip`（DB を使わない）

## 7. 持ち主の判断

2026-12-12 にすべて決まった（§7.1）。下の表は、聞いたときの選択肢と推奨のまま残す。

| # | 論点 | 選択肢 | 推奨 |
|---|---|---|---|
| 1 | 対象の版 | A：MySQL 8.0.16 以上と MariaDB 10.5 以上。5.7 のときは、インストーラーが「新しい版のデータベースを作成してください」と案内して止める／B：MySQL 5.7 も入れる | **A**。理由は 2 つ。(1) 5.7 は MySQL 本体の保守が終わっている。(2) 入れると費用が 3 つかかる：`CHECK` が効かず 7 か所の守りが無くなる。`LONGBLOB` に既定値を置けず、9 列についてコードがいつも値を渡すかを確かめる必要がある。試験の組が 1 つ増える。新しい契約で新しく作る DB は、どの社も MySQL 8.0 以上か MariaDB 10.5 以上。ただし ConoHa の 2026-04-07 より前の契約の人には、マイグレーションの手順の案内が要る（マイグレーションの機能はある）。エックスサーバーの旧サーバーで新しい版を選べるかは未確認 |
| 2 | MySQL 8 のイメージを手元に取得してよいか | A：`mysql:8.0`・`mysql:8.4` を取得し、手元でも回す／B：手元は MariaDB だけにし、MySQL 8 は CI（`services:`）だけで回す | **B**。CI の `services:` は GitHub の側で取得するので、手元の取得は要らない。MySQL 8 の違い（同じ表の副問い合わせ、`LIMIT` の束縛、列の中の `REFERENCES`）は、§1.3 の直し方でどちらでも動く形にしてある。PR 4 で手元の繰り返しが遅ければ、A を頼む |
| 3 | 表の名前の前置きの付け方 | A：層が、SQL の中の表名を位置で読み替える（今の SQL を変えない）／B：`{pages}` のような約束で、全部の SQL を書き直す | **A**。776 のかけらを変えずに済み、表を足す人も今の書き方のまま書ける。`terms`（表と列の両方の名前）があるので、単語で置き換えず、`FROM` などのあとだけを読み替える。読み替えの誤りは、CI の MySQL の組で落ちる |
| 4 | SQLite ⇄ MySQL の移し替えを画面に出すか | A：最初はコマンド（`--db-export`・`--db-import`）だけ／B：画面にも出す | **A**。使う人が少ない。画面にすると、書き出したファイル（個人のデータ・パスワードのハッシュを含む）の扱いを画面で説明する必要が出る |
| 5 | CI に DB の組を足すか | A：PHP 8.3 の 1 版で、MariaDB 10.5・10.11・MySQL 8.0・8.4 を並べる／B：MariaDB 11 だけ／C：足さない | **A**。6 社の版そのものを回せる。並列なので、待ち時間はほぼ変わらない。足さないと、MySQL の側が壊れても気づけない |
| 6 | 手元に pdo_mysql 入りのイメージを作るか | A：作る（拡張を作るための取得が要る）／B：作らず、CI に任せる | **B**（今は）。手元でも、MariaDB のクライアントと mysqli で方言は確かめられた。PR 4 で繰り返しが遅ければ A |
| 7 | 前置きの既定と、変えられるか | A：`wge_` に固定／B：既定は `wge_` で、インストーラーで変えられる | **B**。1 つの DB に 2 つの WGE を置く人のため。前置きの決まりは §3.6 |
| 8 | 文字の列の型 | A：バイト列（`VARBINARY`・`LONGBLOB`）／B：utf8mb4 の文字の型と、末尾の空白を区別する照合順序（MySQL 8 と MariaDB で名前を変える） | **A**。SQLite と同じ比べ方・並べ方になることを確かめた。B は版ごとに照合順序の名前を選ぶ必要があり、5.7 にはその照合順序が無い。A の費用は、phpMyAdmin で読みにくいこと（§3.3） |
| 9 | 更新の自己試験を、MySQL でどう回すか | A：使い捨ての前置きの表にバックアップを入れて回す（DB を一時的に 2 倍使う）／B：MySQL では、DB を使う部分の自己試験を飛ばす | **A**。入れられないときは、今の決まりどおり飛ばす（版の失敗にしない） |

### 7.1 持ち主の決定（2026-12-12）

| # | 論点 | 決定 | 推奨との違い・補足 |
|---|---|---|---|
| 1 | 対象の版 | **MySQL 8.0.17 以上と MariaDB 10.5 以上。** MySQL 5.7 は、インストーラーが MySQL 8 への移行を案内して止める | 推奨は 8.0.16 以上だった。照合順序 `utf8mb4_0900_bin`（決定 8）が 8.0.17 からのため、8.0.16 から上げた（2026-12-12）。根拠は MySQL 公式のリリースノート「Changes in MySQL 8.0.17 (2019-07-22)」（`utf8mb4` に新しい 2 進の照合順序 `utf8mb4_0900_bin`。`utf8mb4_bin` との違いは PAD SPACE でなく NO PAD であること）。MariaDB の `utf8mb4_nopad_bin` などの NO PAD の照合順序は 10.2.2 から（MariaDB の Jira「MDEV-9711 NO PAD collations」の Fix Version）なので、10.5 にある |
| 2 | MySQL 8 のイメージを手元に取得してよいか | **B**：手元には取らず、MySQL 8 は CI の `services:` だけで回す | 推奨どおり |
| 3 | 表の名前の前置きの付け方 | **A**：層が SQL の中の表名を位置で読み替える | 推奨どおり |
| 4 | SQLite ⇄ MySQL の移し替え | **A**：最初はコマンドだけ | 推奨どおり |
| 5 | CI の DB の組 | **A**：PHP 8.3 の 1 版で、MariaDB 10.5・10.11・MySQL 8.0・8.4 を並べる（`services:` で GitHub の側が取得）。MySQL 8.0 の組は 8.0.17 以上の版で | 推奨どおり |
| 6 | 手元に pdo_mysql 入りのイメージを作るか | **B**：作らず CI に任せる | 推奨どおり |
| 7 | 前置きの既定と、変えられるか | **B**：既定は `wge_` で、インストーラーで変えられる | 推奨どおり |
| 8 | 文字の列の型 | **B**：utf8mb4 の文字の型と、末尾の空白を区別する 2 進の照合順序（MySQL は `utf8mb4_0900_bin`、MariaDB は `utf8mb4_nopad_bin`）。phpMyAdmin で読みやすいほうを選んだ | **推奨（A：バイト列）と違う。** §3.3 をこの決定で書き直し、バイト列の案は選ばなかった案として残した。MariaDB 11.8 で、この照合順序が SQLite と同じに比べ・並べることを確かめた（§8.5） |
| 9 | 更新の自己試験 | **A**：使い捨ての前置きの表で回す | 推奨どおり |

あわせて §6.3 の「レンタルサーバーの実機」は、**実機なしで進める**と決まった（2026-12-12。推奨は外す前に実機で確かめることだった。理由はアカウントの費用）。

出典：

- MySQL：[MySQL 8.0 Release Notes – Changes in MySQL 8.0.17 (2019-07-22)](https://dev.mysql.com/doc/relnotes/mysql/8.0/en/news-8-0-17.html)
- MariaDB：[MDEV-9711 NO PAD collations](https://jira.mariadb.org/browse/MDEV-9711)（Fix Version 10.2.2）

## 8. 確かめたこと（2026-12-11・12）

条件：

- 手元の Docker（`flock /tmp/wge-docker.lock`・`timeout 600`・`--pull never`）で回した
- `mariadb:11` の中身は **MariaDB 11.8.10**
- MySQL 8 と、レンタルサーバーの MariaDB 10.5・10.11 では回していない
- pdo_mysql では回していない（mysqli と MariaDB のクライアントだけ）
- 確かめに使ったスクリプトは、作業コピーに残していない
- §8.1〜§8.4 は 2026-12-11 の確かめで、文字の列はバイト列の形（設計 v0 の推奨）で流した。持ち主の決定（§7.1 の 8）の形、utf8mb4 と `utf8mb4_nopad_bin` は §8.5（2026-12-12）

### 8.1 48 表の読み替え（試作）

§3.3 の規則を試作で書き、ソースの `CREATE TABLE`（48 表）と `CREATE INDEX`（9）を読み替えて流した。

- **1 回目**：45 表がそのまま作れた（外部キー 15・`VARBINARY` 45 列・`LONGBLOB` 95 列・`BIGINT` 107 列・生成列 1）
  - 作れなかった 3 表は、規則の誤りだった。§3.3・§3.4 の規則に直した
  - `design_draft`・`form_notify`：`CHECK (id = 1)` の列に `AUTO_INCREMENT` を付けていた（誤り 1901）
  - `wp_import_items`：生成列を主キーにしていた（誤り 1903）
- **2 回目**：直した形を流した
  - `design_draft`：作れて、2 行目を `CHECK` で断った
  - `wp_import_items`：作れた。6,144 バイトの `source` で `REPLACE` が置き換わり、`source_key` の索引で引けた
  - `form_notify` は `design_draft` と同じ形だが、流していない
- **`page_meta.path` が無かった**（誤り 1054）。この列は `ALTER TABLE` にしか無い。目録は、`CREATE` と列の追加の両方を持つ必要がある（§2.4）
- 作った表で確かめたこと：
  - 利用者を消すと、セッションも消える（`ON DELETE CASCADE`）
  - 役割の `CHECK`
  - 無いページの版を断る（外部キー）
  - `page_meta.description` の既定値 `''`
  - `page_lang` の `"of"`（`ANSI_QUOTES`）
  - 公開中のエディションは 1 つだけ（2 つ目を断り、入れ替えは通る）
  - 1,364 バイトの資格情報と、1,000 バイトの道（マルチバイト）が入る
  - `terms` の `(kind, slug)` の一意
  - 256 バイトのページの id を断る（誤り 1406）

### 8.2 方言（MariaDB のクライアント）

| # | 確かめたこと | 結果 |
|---|---|---|
| P0 | サーバーの既定 | 文字コード utf8mb4、照合順序 `utf8mb4_uca1400_ai_ci`、`sql_mode` `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION`、行の形 dynamic、`max_allowed_packet` 16MB、`innodb_lock_wait_timeout` 50、`lock_wait_timeout` 86400、`max_connections` 151、分離レベル REPEATABLE-READ |
| P1 | `NOT IN (SELECT … LIMIT 3)` | 誤り 1235。派生表でくるむと通る |
| P2 | 同じ表の副問い合わせの `DELETE` | 11.8 では通る。派生表の形も通る |
| P3 | `LIMIT '1'` | 誤り 1064 |
| P4 | `GROUP BY` の外の列 | `ONLY_FULL_GROUP_BY` で誤り 1055。`MAX()` で通る |
| P5 | `"of"` | `ANSI_QUOTES` が無いと、`WHERE "of" = 'top'` が誤りなく 0 件、表を作る文は誤り 1064。あれば 1 件 |
| P6 | 末尾の空白・大小・並べ方 | §3.3 の表のとおり。`LIKE … ESCAPE '!'` は通る |
| P7 | `INSERT IGNORE` | 重複は警告 1062。長すぎる値は警告 1265 で、`abcd` に切られて入る。NULL は警告 1048 で `''` が入る。参照の誤りは警告 1452 で入らない。`IGNORE` なしの長すぎる値は誤り 1406 |
| P8 | `ON DUPLICATE KEY UPDATE … VALUES()` | 通る（警告なし）。`COALESCE(VALUES(b), b)` と表名の修飾も通る。行の別名 `AS new` は誤り 1064 |
| P9 | 親の `REPLACE` と `ON DELETE CASCADE` | 子が消える（SQLite も同じ） |
| P10 | `AUTO_INCREMENT` の番号 | 1,4。取り消しと最大の行の削除で番号が飛ぶ（SQLite は 1,2） |
| P11 | ミリ秒と `''` | `INT` は誤り 1264、`BIGINT` は通る。`BIGINT` に `''` は誤り 1366 |
| P12 | `LONGBLOB` の既定値 | `DEFAULT ''` も `DEFAULT ('')` も通る（MySQL 8 は式の形だけ、と資料にある） |
| P13 | `CREATE INDEX IF NOT EXISTS` | 通る（2 回目は注意 1061） |
| P14 | 列の中の `REFERENCES` | 11.8 では外部キーとして効く |
| P15 | `CHECK` | 効く（誤り 4025） |
| P16 | 生成列（VIRTUAL）の一意索引 | 効く |
| P17 | 鍵の長さ | `VARCHAR(1000)` utf8mb4 は誤り 1071。`VARCHAR(768)` は通る。`VARBINARY(3072)` は通る。3073 と、合計 3,100 バイトの複合は誤り 1071 |
| P18 | `RELEASE taxonomy` | 誤り 1064。`RELEASE SAVEPOINT taxonomy` と `ROLLBACK TO taxonomy` は通る |
| P19 | トランザクションの中の DDL | 表があってもなくても、`CREATE TABLE IF NOT EXISTS` のあとの `ROLLBACK` で前の行が残る。2 つ目の `START TRANSACTION` も同じ。`SET FOREIGN_KEY_CHECKS` はコミットしない |
| P20 | `RENAME TABLE a TO b, c TO d` | 通る |
| P21 | バイト列の `INSTR`・`SUBSTR` | 通る |
| E3 | 照合順序の名前・スナップショットの守り | 11.8 には `utf8mb4_0900_bin` などの名前がある。`innodb_snapshot_isolation` は有効 |
| E4 | `information_schema` | 表の有無と列の一覧が引ける |

### 8.3 2 つの接続（`wordpress:php8.3-apache` の PHP 8.3 と mysqli）

| # | 確かめたこと | 結果 |
|---|---|---|
| C1 | 行数（`CLIENT_FOUND_ROWS` の有無） | 同じ値の `UPDATE`：なし 0・あり 1。`INSERT IGNORE`：重複 0・新しい行 1。`ON DUPLICATE KEY UPDATE`：同じ値は なし 0・あり 1、変わる値 2、新しい行 1。`REPLACE`：ある行 2・新しい行 1 |
| C2 | 錠の行 | A が持つ間、B の `FOR UPDATE` は 1,000ms 待って誤り 1205。B の錠を取らない書き込みは 6ms で通り、A から見えた |
| C3 | 錠と読み取りの順 | 錠を取ってから読むと、取る前にコミットされた値（2）が見える。そのあとの錠の外のコミット（3）は見えない（スナップショット）。錠の前に読むと、古い値（3）のまま。その行の `FOR UPDATE` は誤り 1020 |
| C4 | 別の接続の DDL | A が親の表に書いている間に、B が参照つきの表を作れた（31ms）。A が読んでいる間も同じ |
| C5 | 準備文の `LIMIT ?` | 整数でも文字列でも、束縛して通る（MariaDB 11.8。MySQL 8 と PDO では未確認） |
| C6 | 同じ接続の 2 つ目の `START TRANSACTION` | 1 つ目の書き込みがコミットされる |

### 8.4 SQLite の側（PHP 8.3.37・SQLite 3.46.1 と、PHP 8.5.12・SQLite 3.53.4）

- **同じ問いへの SQLite の答え：**
  - 親の `INSERT OR REPLACE` で子が消える
  - `'a'` と `'a '` は別の行
  - `'Part-x' LIKE 'part-%'` は真
  - 同じ値の `UPDATE` の `rowCount()` は 1、`INSERT OR IGNORE` の重複は 0
  - `RELEASE taxonomy` も `IN (SELECT … LIMIT 3)` も通る
  - 番号は 1,2
  - トランザクションの中の DDL は、行も表も取り消される
  - `LIMIT ?` に `'1'` を束縛しても通る
  - `execute([false])` は、整数の列に `text:''` を入れる
  - 並べ方は `42,61,62,e38182`
- §1.3 の直した形（派生表 2 種・`ROLLBACK TO SAVEPOINT`/`RELEASE SAVEPOINT`・`MAX(t.title)`）は、直す前と同じ結果になる（PHP 8.3 と 8.5）
- PDO を継いだクラスは `PDO` の型の引数に渡り、`exec()` と、`ATTR_STATEMENT_CLASS` の文の `execute()` を横取りできる（PHP 8.3 と 8.5。SQLite の PDO で）
- 手元の PHP のイメージ 4 つに pdo_mysql が無い（§5）

### 8.5 持ち主の決定の形と PR1 の 14 文（2026-12-12、MariaDB 11.8.10 のクライアント）

| # | 確かめたこと | 結果 |
|---|---|---|
| N1 | `utf8mb4_nopad_bin` の主キーに `a`・`a `・`A`・`b`・`B`・`あ`・絵文字 | 7 行とも別の行として入る |
| N1 | `LONGTEXT`（同じ照合順序）の `= 'x'`・`= 'x '`・`= 'X'` | どれも 1 行だけに当たる（末尾の空白と大小を区別する） |
| N1 | 並べ方（16 進） | `41,42,61,6120,62,E38182,F09F9880`＝バイトの順（SQLite の BINARY と同じ） |
| N1 | `LIKE 'part-%'` | `Part-x` は偽、`part-x` は真。`ESCAPE '!'` も通る |
| N1 | 正しくない UTF-8（`FF`） | 誤り 1366（入らない） |
| N1 | `LONGTEXT` の `DEFAULT ('')`・`DEFAULT ('[]')` | 通り、値を省くと既定値が入る |
| N2 | 鍵の長さ | `VARCHAR(768)` は通り、769 は誤り 1071。`VARCHAR(255)` の 3 列の複合の鍵は通る |
| N2 | `passkeys.credential` の形（`VARCHAR(1400) CHARACTER SET ascii COLLATE ascii_bin` の一意） | 作れて、1,364 文字が入る |
| N2 | `redirects.from_path` の形（`VARCHAR(1000)` と、SHA-256 の生成列の一意） | 1,000 バイトの道で、同じ道の `REPLACE` は置き換わり、末尾の空白だけが違う道は別の行（`INSERT IGNORE` で入る） |
| M1〜M13 | PR1 で直した 14 文（§1.3）を、utf8mb4・`utf8mb4_nopad_bin` の表と `ONLY_FULL_GROUP_BY` で流す | 14 文とも誤り無く通り、残る行・読む行が期待どおり（PageStore・Cron・ログインした端末・通知・インポートの記録・FormNotices の整理と集計・FormRules・2 つの savepoint・予約） |

- MariaDB の `information_schema.COLLATIONS` には `PAD_ATTRIBUTE` の列が無かった（MySQL 8 にはある、と資料にある）。層が照合順序の有無を確かめるときは、名前だけを見る
- PHP の側（PR1 の試験。PHP 8.3.36・SQLite 3.46.1）：`test-sql-portable.php` 151 件、関係する試験 `test.php` 1,723・`test-operations.php` 198・`test-taxonomy.php` 157・`test-mail.php` 211・`test-forms.php` 506・`test-wp-import.php` 346・`test-passkeys.php` 292 件がすべて通った。`test-sql-portable.php` は、新しい形を 1 つ変えた写し（Cron の `LIMIT 100` を 99 に）と、`RELEASE taxonomy` に戻した写しで、それぞれ落ちることを確かめた（3 件と 2 件）

### 8.6 PR 4 の層（2026-12-12）

- **層が書く表を MariaDB 11.8.10 で作った**：`test-db.php --sql`（ソースのすべての `CREATE TABLE`・`CREATE INDEX`・`ADD COLUMN` を層の規則で読み替えたもの。前置き `wge_`、`utf8mb4_nopad_bin`）を MariaDB のクライアントに流した。49 表（main に表が 1 つ増えていた）が誤り無く作れ、外部キー 15・主キーでない索引 16。列の照合順序は `utf8mb4_nopad_bin` 145 列と `ascii_bin` 1 列（資格情報）、型は `varchar` 46・`longtext` 100・`bigint` 110・`binary` 2（ハッシュの鍵）・`tinyint` 1（公開中のエディション）
- **`test-db.php`（サーバーなしの部分）**：PHP 8.3.36 と 8.5.12 で 142 件が通った。ソースで文を始める 700 の SQL の文字列がすべて読み替えられ、表は `Backups::KEPT`・`RESTORED` の 49 と同じ
- **SQLite の側**（PHP 8.3.36）：`test-standalone.php` 906・`test.php` 1,958・`test-update.php` 207・`test-sql-portable.php` 151 件が通った（`PageStore::makeTables` に分けたこと、入口が `MysqlDb.php` を読むこと、`tools/build-rental.php` の一覧）
- **サーバーありの部分（part 5）は手元で回していない**（手元の PHP に pdo_mysql が無い）。CI の `mysql` の組で回す
- **CI の初回（PR #169）で直したこと**：
  - 誤り：`information_schema.TABLES` のように、スキーマで修飾した名前にも前置きを付けていた。MariaDB は誤り 1146、MySQL は 1049 になった（試験の中の文から）
  - 直し方：FROM・JOIN・INTO・UPDATE の直後の名前に `.` が続くときは、どちらの部分にも前置きを付けない。列の修飾（`表.列`）は今までどおり、その文で表として出てきた名前だけに付ける
  - 試験：`test-db.php` に 6 通りを足した（`information_schema` の `TABLES`・`COLUMNS`・`STATISTICS`、スキーマで修飾した JOIN、列の修飾 2 通り）。スキーマの 4 通りは、直す前に落ちることを確かめた
  - `PRAGMA table_info` の読み替えは、名前をすべて二重引用符で囲んだ
  - 層が書く文を、MariaDB 11.8.10 のクライアントで流した。どれも誤りなく、期待どおりの行になった：
    - 表を作る文、`table_info`、`information_schema` の 2 通り、台帳
    - `INSERT OR IGNORE`、整理の `DELETE`、`ON DUPLICATE KEY UPDATE` と表の修飾
    - スキーマの JOIN、`表.列` の `UPDATE`
- **CI の 2 回目（PR #169、c3e7a3c。PHP 8.3.37 と pdo_mysql）**：
  - 版と照合順序：MariaDB 10.5.29・10.11.20 は `utf8mb4_nopad_bin`、MySQL 8.0.46・8.4.13 は `utf8mb4_0900_bin` を選んだ。MySQL 8.4 の `caching_sha2_password` でも pdo_mysql が接続できた
  - MariaDB 10.5・10.11：175 件すべて通過。MySQL 8.0・8.4：170 件通過、1 件失敗（下の 1205）
  - 4 つとも通ったもの：
    - 49 表の読み替えと、`Db::open` で作るページの表と台帳
    - PageStore の保存・公開・自動保存の整理
    - SQLite と同じ文を流して、同じ答えになること（末尾の空白と大小を区別する鍵・バイトの順・`LIKE`・`INSERT OR IGNORE` とその件数・値の変わらない `UPDATE` の件数・`ON CONFLICT`・`OR REPLACE`）。MySQL の `utf8mb4_0900_bin` も SQLite と同じに比べ・並べた
    - 長すぎる値と NULL が `INSERT OR IGNORE` で誤りになること
    - 錠：トランザクションの外の書き込みが錠を待って 1205 で止まる、読み取りは待たない、2 つ目のトランザクションは断る
    - 列の追加、テキスト列への索引、公開中のエディションは 1 つだけ、`CHECK`
  - MySQL と MariaDB で違ったもの：
    - **1205**：外部キーの先（`pages`）に書いているトランザクションの間に、2 つ目の接続で、`pages` を参照する表を作ること。MySQL 8.0・8.4 は待って誤り、MariaDB は作れた。そのため、MariaDB で走るトランザクションの中の表の確かめ 4 件が、MySQL では走らない（175 件と 171 件の差）
    - 消した表の数：MySQL 11・MariaDB 12（MySQL では上の表が作られないため）
  - 4 つとも同じに出たもの：**1412**。もう読んだトランザクションの中で作った表を、同じトランザクションで読むと誤り
  - 直したこと（2026-12-12）：`test-db.php` で、1205 は MySQL では既知の限界として info の行に出す（その誤りであることは確かめる）。MariaDB では今の確かめのまま。1412 は 4 つとも info の行に出し、その誤りか読めたかのどちらかであることを確かめる。入口が形の正しい MySQL の設定を `Db::NOT_YET` で断り、何も作らないことも試験で縛った（§2.4）。この info の行は §6 の 3 で消した（§8.7）

### 8.7 §6 の 3 の表の目録（2026-12-12）

- **`test-db.php`（サーバーなしの部分）**：PHP 8.3.36 で 172 件が通った（8.5.12 では、`Schema::has` と版の長さの 2 件を足す前の 170 件）。目録は 49 表・63 文で、ソースの文と完全一致で両向きに合った。目録の 49 表の列を、目録の文を SQLite で流した `PRAGMA table_info` と比べて、全部同じだった
- **試験が落ちることを確かめた**（コンテナの中の写しを書き換えて。作業コピーは触っていない）：
  - 目録から `page_meta.path` の `ALTER` を消す → 「`PageStore.php:73`：`Schema::TABLES['page_meta']` にこの行を足す」で落ちる
  - クラスの `CREATE TABLE` に列を足す → 足す行と、目録にだけ残った古い行の両方で落ちる
  - クラスに新しい表を足す → 「`Schema::TABLES` にその表を足す」で落ちる（`Backups` の一覧の試験も落ちる）
  - `'ALTER TABLE svc_nonces ADD COLUMN ' . 'z TEXT'` のように文字列をつなぐ → 「1 つの文字列で書く」で落ちる
  - `tools/build-rental.php` の一覧から `Schema.php` を外す → 落ちる
- **目録を MariaDB 11.8.10 で作った**：`test-db.php --sql`（目録を空のデータベースに流す 62 文）をクライアントで流し、誤り無く 49 表、名前のある索引 9、`page_meta` に `path` ができた
- **SQLite の側**（PHP 8.3.36）：`test.php` 1,971・`test-standalone.php` 906・`test-operations.php` 198・`test-site-source.php` 176・`test-update.php` 207・`test-sql-portable.php` 151 件が通った。SQLite では目録を読まないので、挙動は変わらない
- **サーバーありの部分（part 5）は手元で回していない**（手元の PHP に pdo_mysql が無い）。CI の `mysql` の組で、4 つの DB で次を見る：
  - 開いたときに目録の 49 表・列・索引がすべてでき、台帳はページの 5 表だけであること。目録の版が書かれること
  - `PRAGMA table_info` が目録から答えること（まだ作っていない表は列なし、`cron_runs` に `rowid` が出ない）
  - 古い版（表・列・索引を 1 つずつ消し、版を書き換えたもの）を開き直すと、その 3 つだけが足され、行が残ること
  - `pages` を読んで書いたトランザクションの中で、目録の `review_requests` を作り、読み、書けること（1205 も 1412 も出ない。待たない）。取り消すと台帳から消え、行も消えること
  - 目録に無い表をトランザクションの中で作ると、案内の文で断り、トランザクションが続いていること

### 8.8 §6 の 5 の第 1 段（2026-12-12。手元。MySQL の PHP は一度も動かしていない）

- **ソースの SQL を MariaDB 11.8.10 で PREPARE した**：目録の 49 表と台帳を作ったうえで、試験でない PHP の文字列のうち 1 つで完結する文 432 と、載せる 5 つの試験の文 70 を、層で読み替えて `PREPARE` に通した（表・列の名前と構文、`ONLY_FULL_GROUP_BY` まで見る）。誤りは次だけだった：
  - `SELECT … sql FROM sqlite_master`（`Backups.php:497`・`EditionSwitch.php:1659`・`test-taxonomy.php`）：`sql` は MySQL・MariaDB の予約語。層が、台帳を読む文の `sql` を `"sql"` にする（`test-db.php` の part 3 に 2 通り）
  - `Backups.php` の SQLite の写しの文（`sqlite_version()`・`wgebk.`・`main.`）：MySQL の形は §6 の 6
  - `test.php` の古い版の表への `INSERT`（列の数が違う）：MySQL では飛ばす確かめ
- **文字列をつないだ文（上の確かめに入らない）を目で探して直し、直す前と後を MariaDB 11.8.10 で流した**（層で読み替え、`PREPARE` と値つきの `EXECUTE`）：
  - `Api::ruleDraftsByType` と `FormRules::unseenBoth`：`FROM (SELECT … LIMIT …)` に別名が無い。直す前は MariaDB で構文の誤り（1064。MySQL では 1248 のはずだが、未確認）。`AS drafts` を付けた後は、どちらも数を返した
  - `Redirects::add`：`INSERT … VALUES (…, (SELECT stub FROM redirects …))` は、書く表をその文の副問い合わせで読む。MariaDB では直す前も通った。MySQL は誤り 1093 にしうる（未確認。CI で見る）。先に `SELECT stub, stub_sha` で読み、値として渡す形にした。直した後の形で、置き換えた行に前の `stub` が残ることを MariaDB で確かめた
  - 台帳の読み取り：`sql` をそのまま書くと MariaDB で構文の誤り（1064）。層が `"sql"` にした後の形（`Backups.php` と `test-taxonomy.php` の 2 つ）は行を返した
- **後片付けの待ち**：別のセッションがトランザクションの中で書いている表の `DROP` は、錠を待つ。`TestDb` の管理用の接続と同じく `lock_wait_timeout` と `innodb_lock_wait_timeout` を 5 秒にすると、MariaDB 11.8.10 では 5 秒で誤り 1205 になって戻った（既定の 1 日を待たない）。`TestDb::end()` は、消せない表を 1 行で言い、残りを続け、最後の行を必ず出す。CI の `mysql` の組には `timeout-minutes: 30` を付けた
- **`TestDb` の空にする SQL を MariaDB 11.8.10 で流した**：台帳の表の行を消し、`AUTO_INCREMENT = 1` のあとの採番が 1 から、目録に無い表が消え、台帳が空になった。層の `information_schema` を前置きの `LIKE … ESCAPE '!'` で絞る形も、その前置きの 49 表だけを数えた
- **SQLite の側**（PHP 8.3.36。main の同じ試験と件数を並べた）：`test.php` 1,971・`test-notfound.php` 86・`test-redirects.php` 149・`test-media.php` 83・`test-taxonomy.php` 157・`test-forms.php` 506・`test-wp-import.php` 541・`test-sql-portable.php` 151 件で、main と同じ。`test-db.php` は 174 件（main は 172。足した 2 件）

## 9. 確かめていないこと

- **MySQL 8.0・8.4 と、MariaDB 10.5・10.11 で、`test-db.php` の外のもの。** 2026-12-12 の CI（§8.6）で、層の試験（`test-db.php`）は 4 つの版で回った。§6 の 5 の第 1 段（§6.1）で、5 つの試験を CI の `mysql` の組に載せた（結果はまだ）。入口を子のプロセスで動かす試験は、入口の判断待ち
- `INSERT OR IGNORE` の重複で、MySQL は採番を 1 つ使う（InnoDB の `AUTO_INCREMENT` は、入らなかった行の番号も戻さない）。SQLite は使わない。番号が続くことを確かめる試験があれば、MySQL だけで落ちうる
- 文字列をつないで組み立てる文（§8.8 の PREPARE に入らない）に、§8.8 で直した 3 つのほか、MySQL で通らない形が残っていないこと（目で探しただけ）
- `innodb_snapshot_isolation`（MariaDB 11.8 の既定）が、錠を最初に取る規則（§2.5）の外で効く所が無いこと
- **pdo_mysql の PHP 8.4・8.5**：CI の `mysql` の組は PHP 8.3 だけ。`Pdo\Mysql::ATTR_FOUND_ROWS`（8.4 から）の道は、まだ通っていない → 2026-12-12 に組を足した（8.4 は MariaDB 10.11、8.5 は MySQL 8.4。`feat/mysql-on-20261212` の CI が初回）
- レンタルサーバーの実機（接続数の上限、権限、接続先のホスト、容量の上限に達したときの誤り）
- cron（コマンドラインの PHP）からの接続。Web の PHP と版や拡張が違いうる（調査メモでは、エックスサーバーのコマンドラインの既定は 8.0）。`localhost` で使うソケットの設定が違う可能性もある
- `GET_LOCK`（§2.4 の移行）：part 5 で 1 つの要求として通る（CI で見る）。2 つの要求が同時に開いて、片方が待つことは回していない。`lock_wait_timeout` で止まり、次に開いたときに続きから足す道も回していない
- 版の更新で表を足す瞬間に、別の接続で開いていたトランザクションが、その新しい表を読むと 1412 になりうる（§6 の 3 で無くなったのは、同じ接続のトランザクションの中の DDL）。足すのは版の更新の最初の 1 回だけで、それまでの版のコードは新しい表を読まない
- `{前置き}_lock` の形を #169 から変えた（`catalog` の列）。#169 の層で作ったデータベースは無い前提（入口が MySQL を断っているため）で、古い形を直す手順は入れていない
- `START TRANSACTION WITH CONSISTENT SNAPSHOT`（§4.2 の写し）。回していない
- `cron_runs` に足す `rowid` の列（§2.3）と、Cron の 3 文をその列で流すこと
- `form_notify` の直した形（`design_draft` と同じ形）
- **持ち主の決定の形の 49 表すべてを、MySQL 8 と MariaDB 10.5・10.11 で作ること。** MariaDB 11.8 では作れた（§8.6・§8.7）。§6 の 3 から、part 5 が開くときに 49 表すべてを作るので、CI の 4 つの DB で確かめられる（まだ回っていない）
- 正しくない UTF-8 が入りうる列が、§3.3 で確かめた 6 列のほかに無いこと（全部の列は見ていない）
- WGE のコードそのものを MySQL で動かすこと（`test-db.php` の外。§6 の 5）
- （確かめた、2026-12-12）MariaDB で、別の接続の DDL が錠を待たなかったことは、MySQL 8.0・8.4 では成り立たなかった（1205。§2.4・§8.6）
- `LONGTEXT` の `ORDER BY` が `max_sort_length`（既定 1,024 バイト）で切れて、並べ方が変わる列が無いこと（並べている列は短いと見ているが、数えていない）
- **`NOT_YET` を外した PR（`feat/mysql-on-20261212`）で、CI でしか回らないもの**（手元には pdo_mysql の PHP が無い）：`test-update.php` の第 16 部（MySQL での版の更新の通し）、`test-installer-db.php` の Web の 503 の文と JSON（pdo_mysql のある PHP の道）と、T の切り替えのあと前置きに表が作られること、N の MySQL を選んで進む道、PHP 8.4・8.5 の組。手元では、pdo_mysql の無い道（設定の断りの 503・`warn` でなく `ng`）だけを回した。インストーラーの N（SQLite が無いサーバー）の画面（SQLite が選べない表示と、MySQL が選ばれていること）は、ブラウザで見ていない（試験は API の答えだけ）
- **SQLite の無いサーバーでの、エディション**：新しいエディションのデータベースは、サイトが MySQL でも SQLite（`Editions.php` の `Db::open($dir, null, null)`。エディションは §3.5 で範囲の外）。pdo_sqlite の無いサーバーでは、エディションを作れない（作るときの誤りになる）。サイトの要求と cron の道で、ほかに SQLite を無条件に開く所は無い（`Backups` の SQLite の写しの読み取りは、写しが SQLite の形のときだけ。2026-12-12 に読んだ）。`--try-without-sqlite` はインストーラーの見立てだけを変えるので、入口を pdo_sqlite の無い PHP で動かしたことは無い
- **レンタルサーバーの実機での振る舞い**（持ち主の決定で `NOT_YET` を外す条件から外した、2026-12-12。§6.3・§7.1）：権限、接続数の上限、接続先のホスト、容量の上限に達したときの誤り、cron（コマンドラインの PHP）からの接続、大きなサイトでの目録の作り直しの時間、TLS で実際に繋ぐこと
- **接続を開くときの、`PDOException` でない誤り**（独立のレビュー a1a4d97 の情報 1。残した）：版の古いサーバー（`serverOf`）、表を作る錠を待ち切れない（`GET_LOCK`、`CATALOG_WAIT`）、TLS の無い pdo_mysql で `ssl` を書いたときは `RuntimeException` で、入口の 503 と書き留め（`database-unreachable.json`）の道（`PDOException` だけを受ける）を通らず、空の 500 になる（理由はサーバーのエラーの記録に出る）。受ける例外を広げるのは小さいが、どの状態も CI で起こせず試験で縛れないので、安全性のレビューを通った道を試験なしで変えないことにした。実機で起きたときに直す
- **`--restore-backup` を MySQL で**：試験（`test-db-rows.php` の第 5 部）は SQLite のサイトで回す。MySQL では、画面の「戻す」と同じ Api の道を、統合試験（`test-operations` などの第 8 部から。別の PR）で回す

## 10. 出典（2026-12-11 に読んだ）

エックスサーバー：
- ◎ [データベース仕様一覧](https://www.xserver.ne.jp/manual/man_db_spec.php)
- ◎ [MySQLの設定](https://www.xserver.ne.jp/manual/man_db_setting.php)
- ◎ [FAQ：データベースサーバーへ接続が出来ません。](https://www.xserver.ne.jp/support/faq/service_db_expire.php)
- ◎ [FAQ：MySQLのバージョンを教えてください。](https://www.xserver.ne.jp/support/faq/service_db_version.php)

シン・レンタルサーバー：
- ◎ [データベース仕様一覧](https://www.shin-server.jp/support/manual/man_db_spec.php)
- ◎ [MySQLの設定](https://www.shin-server.jp/support/manual/man_db_setting.php)

ConoHa WING：
- ◎ [データベース｜ConoHa WINGサポート（FAQ。容量「4.5GB/1個」）](https://support.conoha.jp/wing/faq/database-q/)
- ◎ [データベースを作成する](https://support.conoha.jp/w/createdatabase/)
- ◎ [データベースユーザーを作成する](https://support.conoha.jp/w/createdatabaseuser/)
- ◎ [データベースマイグレーションについて](https://support.conoha.jp/w/databasemigration/)
- ◎ [お知らせ一覧（MySQL8.4対応のお知らせ）](https://conoha.jp/wing/news)
- ○ [トップページの仕様表（容量「5.0GB/個」）](https://www.conoha.jp/)

ロリポップ！：
- ◎ [サーバーの仕様](https://lolipop.jp/service/server-spec/)
- ◎ [料金プラン](https://lolipop.jp/service/plan/)
- ◎ [MySQL 8.4提供予定のお知らせ](https://lolipop.jp/info/news/8132/)
- ◎ [メンテナンスのお知らせ（mysql401〜404）](https://lolipop.jp/info/mainte/8260)
- ◎ [WordPressの設置方法（データベースの作成の手順を含む）](https://lolipop.jp/manual/blog/wordpress/)
- 非公式 [ロリポップの MySQL に接続する記事](https://prograshi.com/platform/server/connect-mysql-from-lolipop)

さくらのレンタルサーバ：
- ◎ [基本仕様を知りたい](https://help.sakura.ad.jp/rs/2251/)
- ◎ [データベースの作成・追加・削除・パスワード再設定をしたい](https://help.sakura.ad.jp/rs/2190/)
- ◎ [データベースの制限事項を知りたい](https://help.sakura.ad.jp/rs/2192/)
- ◎ [データベースをアップグレードしたい](https://help.sakura.ad.jp/rs/2193/)
- ◎ [移行ツールを使いたい](https://help.sakura.ad.jp/rs/2758/)
- ◎ [MySQL（機能の紹介）](https://rs.sakura.ad.jp/function/mysql/)

mixhost：
- ◎ [データベース関連の仕様一覧](https://help.mixhost.jp/articles/115003742232)
- ◎ [プラン表](https://mixhost.jp/hosting/web/)
- ◎ [WordPressのサーバー移転方法（Duplicatorを使用。データベースの作成の手順を含む）](https://help.mixhost.jp/articles/4408107175577)
- ○ [新仕様サーバーの特長・変更点について](https://mixhost.jp/news/1829)
- 非公式 [cPanel で MySQL のデータベースを作る記事](https://unlimitedchaos.net/uc/how-to-create-mysql-database-mixhost-cpanel)

## 11. 統合するときの注意（主担当へ）

- **`settings.php` のひな形**：
  - インストーラーは、ひな形の決まった行（`'editorUrl' => '',` など）がちょうど 1 つずつあることを確かめてから置き換えている（installer.md §3）
  - `'database' => null,` の行を足すときは、ひな形・`tools/build-installer.php` の確かめ・`tools/installer.php` の置き換えを合わせる
  - 値は `var_export` で書く（文字列をつなげない）
- **改ざんの照合**：`settings.php` の値は照合の外（security-status.md §4）。`database` も同じ扱いになることを確かめる
- **表を足す人への決まり**：requirements.md §5 の「SQLite 3.26 で動く範囲」に、MySQL の側では §3.3 の型の規則と §1.3 の直し方が加わる。決まり（`packages/server/Schema.php` の目録に、クラスと同じ文を 1 行足す・DDL は 1 つの文字列で書く・§1.3 の書き方を使わない）を、workflow.md か server.md に 1 行足す
- **MySQL の契約での移設と手での復元**：operations.md §3.2 の「運営者がバックアップの `wge.sqlite` を手で置き直して戻せる」と、R7 の「決まったフォルダのコピーだけで移設」は、MySQL の契約では成り立たない（§4.2）。README と operations.md に、MySQL のときの代わり（`--db-import`）を書く
