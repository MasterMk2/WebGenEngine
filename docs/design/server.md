# 保存 API（サーバー側）v0

- 状態: 試作。2026-10-29
- 実装: `packages/server/`（PHP）と、エディタ側の `packages/editor/http-store.mjs`
- 元にした決定: editor-ux.md §3.3（自動保存・下書き・公開・版）、D13（SQLite が既定）、R6（公開側で PHP を動かさない）、要件 §3.3（WAF の誤検知）

## 1. 何をするか

エディタの保存先を、ブラウザの localStorage からサーバーに移す。エディタから見た形は `store.mjs` と同じで、エディタは起動時にどちらを使うかを決める。

- `/api/ping` が API の答え（後述の `wge` の印）を返せばサーバー
- 返さなければ、今までどおりブラウザの中（Node の `serve.mjs` で開いたとき）

公開すると、公開用の HTML と CSS をファイルに書き出す。公開されたページの表示に PHP は関わらない（R6）。

## 2. 作り

| ファイル | 役目 |
|---|---|
| `PageStore.php` | ページごとの下書き 1 つ、公開中の版、版の一覧を SQLite に持つ。規則は `store.mjs` と同じ |
| `Api.php` | HTTP の要求を受けて PageStore を呼び、公開時に HTML を書き出す。`handle()` は要求を値で受けて `[状態コード, 本文]` を返すので、テストは Web サーバーなしで呼べる |
| `router.php` | PHP 組み込みサーバー用の振り分け。開発専用 |
| `run-dev.sh` | Docker で開発用サーバーを起動する。127.0.0.1:8766 だけに出す |
| `test.php`、`test-docker.sh` | テスト。PHP 8.3 と 8.5 で回す |
| `fixtures/store.json` | 保存の規則の筋書き。JS（`store.test.mjs`）と PHP（`test.php`）の両方で回し、2 つの実装の食い違いを防ぐ |

### 2.1 API

すべて JSON。応答には必ず `"wge": 1` を付ける。

| 要求 | 本文 | 成功 | 失敗 |
|---|---|---|---|
| `GET /api/ping` | — | 200 | — |
| `POST /api/pages/{id}/load` | `initialSource` | 200。なければ作る | 422（読めないソース） |
| `POST /api/pages/{id}/draft` | `source`、`baseRevision` | 200 | 409 `conflict`（相手の下書きを返す）、422 `invalid`（行と列を返す）、404 `not-loaded` |
| `POST /api/pages/{id}/publish` | `revision` | 200。公開用の HTML を書く | 409 `stale` |
| `POST /api/pages/{id}/undo-publish` | `versionId`、`unpublish`（省略可・真偽値） | 200。前の版の HTML に書き戻す。前がなければ消す。`unpublish: true` なら前の版があっても消し、何も公開していない状態にする（非公開に戻す。下書きと版は残る） | 409 `not-live`、400（`unpublish` が真偽値でない） |
| `GET /api/pages/{id}/versions` | — | 200。新しい順。ソースは含めない | — |
| `GET /api/pages/{id}/versions/{n}` | — | 200。その版のソース | 404 |

- ページの id は英小文字・数字・ハイフンで 64 文字まで。`top` は `site/index.html`、それ以外は `site/{id}/index.html` に書く
- 下書きは、保存のたびにソースとして読めるかを確かめる。読めない下書きは保存しないので、公開する版はいつも HTML に書き出せる
- 書き出しは一時ファイルに書いてから名前を変える。公開中のページを読んでいる人に、書きかけのファイルが見えない
- 保存の衝突の判定は、SQLite の `BEGIN IMMEDIATE` で書き込みの錠を先に取ってから行う。2 つの保存が同時に判定を通ることはない

### 2.2 よその画面からの書き込みを防ぐ（CSRF）

POST は、`X-WGE-Request: 1` の見出しと `application/json` の型がないと断る（403）。よそのサイトのページからこの 2 つを付けて送るには、ブラウザの事前確認（CORS のプリフライト）が要る。この API は事前確認に答えないので、よそのオリジンのページからは送れない。

ただし、よそのサイトが自分のドメイン名を 127.0.0.1 に向け直すと（DNS rebinding）、そのページはこの API と同じオリジンになり、2 つとも付けて送れてしまう。これを防ぐため、`router.php` は `Host` が `127.0.0.1:{ポート}` か `localhost:{ポート}` のときだけ API に答える（ほかは 403。`Api` の `hosts` 引数）。ポートは `run-dev.sh` が `WGE_PORT` で渡す。

ログインがまだないので、これは仮の守り。ログインを作るときに見直す。

### 2.3 WAF に止められたことの見分け

レンタルサーバーの WAF は、HTML やスクリプトを含む保存を誤って止めうる（要件 §3.3）。止めたときの応答は WAF やサーバーのページで、この API の JSON ではない。

- `http-store.mjs` は、`wge` の印のない応答を `blocked` として扱う
- 応答がまったくないときは `network` として扱う
- エディタは `blocked` のとき、自動の再試行をせずに「サーバーの防御機能（WAF）が保存を止めた可能性があります」と対処を出す。同じ内容は何度送っても止められるため。次に書き換えたときに、もう一度送る
- `network` のときは、5 秒ごとに再試行する

## 3. 動かし方

```
wsl -d Ubuntu -- sh packages/server/run-dev.sh
```

`http://127.0.0.1:8766/editor/` を開く。アプリ内のブラウザでは `.claude/launch.json` の `editor-php`。

- 保存したものは `packages/server/data/`（Git の対象外）に置く。中身は `wge.sqlite` と、公開用の `site/`
- 公開したページは `http://127.0.0.1:8766/site/`
- ブログとして試すときは、3 つ目の引数にブログの名前を渡す（`sh packages/server/run-dev.sh php:8.3-apache 8767 合成のブログ`）。データは `packages/server/data/blog/` に分けて置く。アプリ内のブラウザでは `editor-blog`（2026-11-24）
- 止めても残ったときは `wsl -d Ubuntu -- docker rm -f wge-dev`
- 既定のイメージは `php:8.3-apache`（中の CLI の組み込みサーバーを使う）。`--pull never` を付けているので、手元にないイメージを勝手に取りに行かない

テスト:

```
wsl -d Ubuntu -- sh packages/server/test-docker.sh
node --test packages/editor/store.test.mjs packages/editor/http-store.test.mjs
```

## 4. 確かめたこと（2026-10-29）

- `test.php`: PHP 8.3.36 と 8.5.12 で 45 件が通過。内訳は、共通の筋書き 7 つの中の検査 21 件と、API の検査 24 件（`Host` の検査 3 件を含む）
- JS: `store.test.mjs` 9 件（共通の筋書き 7 つを含む）、`http-store.test.mjs` 6 件が通過
- アプリ内のブラウザ（Chromium）で `editor-php` を開いて操作した
  - 起動時にサーバーの下書きを読み込む。このとき、ブラウザの localStorage には何も書かない
  - 見出しに書き足すと、約 2 秒後にサーバーに保存され、版の一覧に自動保存の版が 1 つ増える
  - 書いている途中に「公開」を押すと、`site/index.html` と `style.css` が書き出される。書き出した HTML にはエディタ用の属性（`data-wge-path`）がない。公開したページを開くと、書き足した見出しと 3 枚の画像が出る
  - 公開の直後の知らせに「公開を取り消す」と「サイトを見る」が出る。取り消すと `site/index.html` が消え、`/site/` は 404 になる
  - 見出しに書き足し、Esc の直後（自動保存の 1.5 秒を待たず）に再読み込みしても、書き足した文字が残る。`pagehide` での `keepalive` 付きの送信がサーバーに届いている
  - 公開してから再読み込みすると、ボタンは「公開済み」のまま押せず、「サイトを見る」が出る（公開中の版を HTTP で読み直す道）
  - 履歴の「この版に戻す」で、HTTP から読んだ古い版が下書きになり、サーバーに保存される。公開ボタンは「公開」に戻る
  - 見出しのない POST と、フォーム形式の POST は 403
  - `..` を含む道や `.php` のファイルは 404。SQLite のファイルは URL から読めない
  - ポートは `127.0.0.1:8766` だけに出ている（`docker port`）
  - Node の `serve.mjs` で開くと、今までどおりブラウザの中に保存する

## 5. まだのこと

- ~~**ログインと役割。**~~ 2026-11-30 に、WGE だけで動かす形（`standalone-entry.php`）にログインと役割を入れた（standalone.md）。`router.php` は今までどおり誰でも保存・公開できるので、127.0.0.1 から出してはいけない。利用者のログインと権限を持つアプリの後ろに置く形（§6）は 2026-11-23 から
- **管理者だけが Html の中身をそのまま公開できること。** 公開では Html の中身を無害化して書き出す（rendering.md §7）。そのまま出す（`trustRaw`）経路はまだない。役割はできた（standalone.md）が、foundation.md §2 のとおり「その Html を保存した人の権限」で決めるため、版ごとに保存した人を残す仕組みと一緒に入れる（standalone.md §7）
- ~~レンタルサーバーでの置き方~~ 2026-11-30 に、単独の形の一式（`tools/build-rental.php`：公開フォルダには `index.php` と `.htaccess` だけ、データは外か拒否の区画の中、公開サイトの `.php` を拒否する区画）を作り、`php:8.3-apache` で確かめた（standalone.md §8）。実機・LiteSpeed・インストーラーはまだ（§8.7）。いまの `router.php` は開発用で、本番には使わない。一式にも入れない
- 実際の WAF での確認（mixhost など。アカウントが要る）
- ページの題名。ソース形式に題名がまだないので、`top` は「トップページ」、ほかは id を題名にしている
- 画像の置き場所。公開ページの `sample/` の画像は、開発用サーバーがエディタのサンプルから返しているだけ
- 予約投稿と cron（要件 §3.3）
- 版の一覧の長さの上限（自動保存の版は 30 件まで。公開の版は消さない）
- 閉じる直前の保存の取りこぼし。保存の要求がまだ返っていない間にタブを閉じると、`pagehide` の保存はその後ろに並ぶため、送られる前にページが消えうる（ブラウザ内に保存するときは同期で書くので起きない）

## 6. 前段のアプリの後ろで動かす（署名付き。2026-11-23）

WGE にまだログインがない間も、利用者のログインと権限を持つアプリ（以下「前段」）の後ろに置けば使える。前段が「誰か」「何をしてよいか」を確かめ、許した要求だけを署名して WGE へ中継する。

```
ブラウザ ──(前段のログイン)──▶ 前段のアプリ ──(svc-auth/v1 の署名)──▶ WGE（trusted-front.php）
                                                                         │ 公開で書き出す
公開サイトの閲覧者 ◀──── 別のオリジンの静的配信 ◀──────────────── 公開用のフォルダ
```

### 6.1 作り

| ファイル | 役目 |
|---|---|
| `SvcAuth.php` | 署名を確かめる。正規文字列は `svc-auth/v1`・クライアント ID・メソッド・パス（クエリ込み、受け取ったまま）・時刻（ミリ秒）・nonce・actor・本文の SHA-256 を改行でつないだもの。HMAC-SHA256。時刻のずれは前後 30 秒まで、nonce は 1 回だけ（SQLite の `svc_nonces`）。ヘッダーは `x-svc-client`・`x-svc-timestamp`・`x-svc-nonce`・`x-svc-actor`（空なら付けない）・`x-svc-signature` |
| `Front.php` | すべての要求に署名を求め、エディタ（`/editor/`）・ソースの部品（`/source/`）・保存 API（`/api/`）だけに答える。公開サイト（`/site/`）は配らない。変更（POST）は、誰が・どの道を・結果を `audit.jsonl` に 1 行ずつ残す |
| `trusted-front.php` | PHP の組み込みサーバー用の入口。設定は環境変数 |
| `Dockerfile` | `php:8.3-cli-alpine` に、上と必要な部品だけを入れる。利用者は `www-data`。組み込みサーバーは OPcache の JIT を切って起こす（`CMD` の `-d opcache.jit=disable -d opcache.jit_buffer_size=0`。2026-12-05）。JIT つきの PHP 8.3 の組み込みサーバーが、エディションの入れ替えの最中に時々 SIGSEGV で落ちたため（editions.md §13）。PHP の既定も JIT なしだが、既定に頼らず明示する |
| `fixtures/svc-auth.json` | 前段（統合アプリ）の署名のコードそのもので作った値。正規文字列と署名が一致することをテストで確かめる |

### 6.2 設定（環境変数）

| 変数 | 内容 |
|---|---|
| `WGE_SVC_KEY_FILE` | 前段と共有する鍵のファイル（32 バイト以上のランダム値の 16 進か base64） |
| `WGE_SVC_CLIENT` | 前段が名乗るクライアント ID |
| `WGE_DATA` | `wge.sqlite` と `audit.jsonl` の置き場所（既定 `/data`） |
| `WGE_SITE_DIR` | 公開で書き出す先（既定 `/site`）。別のオリジンの静的配信がここを配る |
| `WGE_SITE_URL` | 公開サイトの URL。エディタの「サイトを見る」がここを開く（`/api/ping` の `siteUrl`） |
| `WGE_SITE_LANGS` | サイト（`WGE_SITE_NAME`）の言語。`ja,en` か `en,ja`（1 つ目が主の言語）。対訳ページ（i18n.md、2026-11-30） |
| `WGE_SITE_NAME_EN`・`WGE_SITE_NAME_JA` | 主でない言語でのサイトの名前（その言語のページの `og:site_name`。i18n.md §1、2026-11-30） |

テーマは環境変数でなく `WGE_DATA/theme.json` に置く（rendering.md §4。2026-11-24）。テーマや WGE の版を変えたら、同じ環境変数で `php packages/server/trusted-front.php --rebuild` を流し、公開中のページを書き直す（blog.md §7）。

鍵かクライアント ID が無い・読めないときは、何も配らずに 503 を返す。`router.php` の開いた動きに落ちることはない。

### 6.3 決めたこと

- **公開サイトを前段のオリジンで配らない。** 利用者が書いた HTML が、前段の画面（ログインやほかの機能）と同じオリジンに載らないようにするため。公開サイトは別のオリジンの静的配信が配り、エディタはその URL を `/api/ping` で知る
- **権限は前段が決める。** 前段は、編集（`load`・`draft`・版の読み出し）と公開（`publish`・`undo-publish`）を分けて許す。WGE は署名を確かめるだけで、役割は持たない
- **断られたときの表示。** 前段が断るときは `wge: 1` と `ok: false`・`reason`（`forbidden`・`unauthenticated`・`unavailable` など）・`message` を返す。エディタは `message` をそのまま出し、`forbidden`・`unauthenticated` では保存を再試行しない。起動時の `/api/ping` が `ok: false` なら、ブラウザの中への保存に切り替えずに止まる
  - ページのエディタ（2026-11-30 に直した）: 起動時の `load` が断られたとき（前段の `forbidden`・`unauthenticated`・`unavailable` など、削除済み、答えが無い・WGE の形でない答え）も、ブラウザの中への保存に切り替えずに止まる。`message` があればそのまま、無ければエディタの文を出し、ページとソースを出さず（書けない）、ボタンを押せなくし、一覧へのリンクだけを残す。それまでは削除済みのとき以外「サーバーの保存先を開けなかったため、このブラウザの中に保存します（forbidden）」に切り替わり、断られた人が書けて、保存されたように見えていた。ブラウザの中への保存は、API の無いとき（`serve.mjs` で開いた、`/api/ping` が API の答えでない）だけ。保存が `unavailable` などで断られたときも `message` を出す（再試行は今までどおり続ける）
- **Html の箱は、これまでどおり公開で無害化する。** 生の HTML をそのまま出す経路（`trustRaw`）は、まだ使わない

### 6.4 確かめたこと（2026-11-23）

- `test.php`：前段の署名の値との一致（3 件）、鍵の読み方、本文・パス・メソッド・actor の改ざん、別のクライアント、30 秒を超えるずれ（前後）、nonce の使い回し、署名の誤りで nonce を使い切らないこと、署名のない要求と `/site/`・`.php`・`..`・`%`・クエリの拒否、公開とサンプル画像の複製、変更の記録。PHP 8.3.36 と 8.5.12 で 83 件が通過
- `Dockerfile`：`php:8.5-cli-alpine` で組み立て、`pdo_sqlite`・`mbstring` があり、`www-data` で動くこと
