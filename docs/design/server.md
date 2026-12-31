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

（2026-12-12 の注：ログインと役割は 2026-11-30 に単独の形に入り、そこでは同じ 2 つに加えて `Origin` と `Sec-Fetch-Site` も確かめる（standalone.md §4.8）。開発用の `router.php` は今もログインを持たないので、この節の守りのまま、127.0.0.1 から出さない）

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

- 手元では、変えたところに関係するテストのファイルだけを `php:8.3-apache` の 1 版で回す。`test-docker.sh` の一式と全 PHP 版は CI（`.github/workflows/test.yml`）で確かめる（2026-12-10。RESUME.md の「検証環境のメモ」）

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
  - → 2026-12-12 に入れた（rendering.md §7.23）。版ごとに保存した人を残す代わりに、管理者が内容ごとに許可する
- ~~レンタルサーバーでの置き方~~ 2026-11-30 に、単独の形の一式（`tools/build-rental.php`：公開フォルダには `index.php` と `.htaccess` だけ、データは外か拒否の区画の中、公開サイトの `.php` を拒否する区画）を作り、`php:8.3-apache` で確かめた（standalone.md §8）。実機・LiteSpeed・インストーラーはまだ（§8.7）→ インストーラーは 2026-12-09 に入った（installer.md、#94）。実機と LiteSpeed はまだ。いまの `router.php` は開発用で、本番には使わない。一式にも入れない
- 実際の WAF での確認（mixhost など。アカウントが要る）
- ~~ページの題名。ソース形式に題名がまだないので、`top` は「トップページ」、ほかは id を題名にしている~~ → 題名は表 `page_meta` の `title` に持つ（site.md）
- ~~画像の置き場所。公開ページの `sample/` の画像は、開発用サーバーがエディタのサンプルから返しているだけ~~ → アップロードした画像はサイトの根の `media/` に置く（blog.md・media.md）。`sample/` は開発用サーバーがエディタの見本の画像を返すときだけ
- ~~予約投稿と cron（要件 §3.3）~~ → 2026-12-02 に入った（operations.md、#54）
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
| `PrivateView.php` | 非公開のエディションを見せる道（§6.5。2026-12-07）。署名を求めず、前段の切符と WGE の Cookie で通す。`WGE_VIEW_ORIGIN` があるときだけ、`/_view/` で始まる道に答える |
| `Dockerfile` | `php:8.3-cli-alpine` に、上と必要な部品だけを入れる。利用者は `www-data`。組み込みサーバーは OPcache の JIT を切って起こす（`CMD` の `-d opcache.jit=disable -d opcache.jit_buffer_size=0`。2026-12-05）。JIT つきの PHP 8.3 の組み込みサーバーが、エディションの入れ替えの最中に時々 SIGSEGV で落ちたため（editions.md §13）。PHP の既定も JIT なしだが、既定に頼らず明示する。OPcache そのものが組み込みサーバーで効いていることを、ビルドの中で確かめる（§6.6、2026-12-18） |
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
| `WGE_VIEW_ORIGIN` | 非公開のエディションを見せるオリジン（`https://` とホスト、ポートまで）。無ければ見せる道は無い（§6.5、2026-12-07） |
| `WGE_VIEW_LINK` | 前段の「委員に見せる」入口の型。`{id}` をエディションの id に置き換える（例 `https://front.example/site-editor/view/{id}`）。http(s) のアドレスで `{id}` は 1 つ（違えば起動しない）。画面「年のサイト」が非公開の版の行にリンクを出す（editions.md §8.6、2026-12-07） |

テーマは環境変数でなく `WGE_DATA/theme.json` に置く（rendering.md §4。2026-11-24）。テーマや WGE の版を変えたら、同じ環境変数で `php packages/server/trusted-front.php --rebuild` を流し、公開中のページを書き直す（blog.md §7）。

鍵かクライアント ID が無い・読めないときは、何も配らずに 503 を返す。`router.php` の開いた動きに落ちることはない。

### 6.3 決めたこと

- **公開サイトを前段のオリジンで配らない。** 利用者が書いた HTML が、前段の画面（ログインやほかの機能）と同じオリジンに載らないようにするため。公開サイトは別のオリジンの静的配信が配り、エディタはその URL を `/api/ping` で知る
- **`X-Content-Type-Options: nosniff`（2026-12-10）。** 公開サイトは WGE が配らないので、静的配信の側で付ける（Caddy は `header X-Content-Type-Options nosniff`、nginx は `add_header X-Content-Type-Options nosniff always;`、Apache は単独の形の区画と同じ行。standalone.md §8.2）。アップロードした画像・PDF（`media/`）は中身の検査が先頭の印と PDF の末尾だけなので、HTML やスクリプトとして読まれないようにするため。WGE の入口（`trusted-front.php`）は、エディタのファイル・ソースの部品・API の JSON・署名の無い要求への断りを含め、すべての答えに付ける（それまでは `/media/` の画像と、非公開の版を見せる道だけ。見せる道の答えは自分でも付け、`header()` が置き換えるので 1 本。`test-edition-visibility.php` で確かめた）
- **編集画面のコードを先に返す形（2026-12-18、standalone.md §7.2）は、この形には入れない。** すべての要求に署名と nonce の記録が要り（§6.1）、それにはデータベースと `SvcAuth` が要るため。答えの `Cache-Control` も今までどおり `no-store`。言葉の表を言語ごとに 1 本にしたもの（`/editor/words/<言語>.json`、admin-english.md §2.7）は `StaticFiles::read` が答えるので、この形でも使える。前段がその道を通さないときは、画面がまとまりごとの読み方に戻る
- **権限は前段が決める。** 前段は、編集（`load`・`draft`・版の読み出し）と公開（`publish`・`undo-publish`）を分けて許す。WGE は署名を確かめるだけで、役割は持たない
- **断られたときの表示。** 前段が断るときは `wge: 1` と `ok: false`・`reason`（`forbidden`・`unauthenticated`・`unavailable` など）・`message` を返す。エディタは `message` をそのまま出し、`forbidden`・`unauthenticated` では保存を再試行しない。起動時の `/api/ping` が `ok: false` なら、ブラウザの中への保存に切り替えずに止まる
  - ページのエディタ（2026-11-30 に直した）: 起動時の `load` が断られたとき（前段の `forbidden`・`unauthenticated`・`unavailable` など、削除済み、答えが無い・WGE の形でない答え）も、ブラウザの中への保存に切り替えずに止まる。`message` があればそのまま、無ければエディタの文を出し、ページとソースを出さず（書けない）、ボタンを押せなくし、一覧へのリンクだけを残す。それまでは削除済みのとき以外「サーバーの保存先を開けなかったため、このブラウザの中に保存します（forbidden）」に切り替わり、断られた人が書けて、保存されたように見えていた。ブラウザの中への保存は、API の無いとき（`serve.mjs` で開いた、`/api/ping` が API の答えでない）だけ。保存が `unavailable` などで断られたときも `message` を出す（再試行は今までどおり続ける）
- **Html の箱は、これまでどおり公開で無害化する。** 生の HTML をそのまま出す経路（`trustRaw`）は、まだ使わない
  - → 2026-12-12：運営者が設定 `rawHtml` で許したサイトでは、管理者が許可した内容だけをそのまま出す（rendering.md §7.23）
- **画面の言語の見出し `x-wge-lang`（2026-12-12、admin-english.md §4.3）。** エディタは、API の要求に今の言語（`ja`・`en`）を付ける。前段はこの見出しも WGE へ中継する（WGE の外の変更）。WGE は `ja`・`en` 以外を無視し、言葉を選ぶだけに使う（権限にはかかわらない）。前段が断るときの `message` も、この見出しの言語で書くとよい

### 6.4 確かめたこと（2026-11-23）

- `test.php`：前段の署名の値との一致（3 件）、鍵の読み方、本文・パス・メソッド・actor の改ざん、別のクライアント、30 秒を超えるずれ（前後）、nonce の使い回し、署名の誤りで nonce を使い切らないこと、署名のない要求と `/site/`・`.php`・`..`・`%`・クエリの拒否、公開とサンプル画像の複製、変更の記録。PHP 8.3.36 と 8.5.12 で 83 件が通過
- `Dockerfile`：`php:8.5-cli-alpine` で組み立て、`pdo_sqlite`・`mbstring` があり、`www-data` で動くこと

### 6.5 非公開のエディションを見せる道と切符（2026-12-07）

エディションの見せ方を「非公開」にすると（editions.md §5.1）、その書き出しはどのウェブサーバーも配らない場所（`<データ>/private-site/`）に置かれる。前段が「見てよい」と認めた人（持ち主の決定: 前段にログインした人全員）にだけ、それを見せる道を WGE が持つ。

```
ブラウザ ──(前段のログイン)──▶ 前段 ── 切符を作る（svc-auth の鍵で署名）
   │                               │ 303 Location: https://<試しの場所>/_view/<id>/_ticket/<切符>
   ▼                               ▼
https://<試しの場所>/_view/<id>/…  ──(入口の Web サーバーは /_view/ だけを通す。Host はそのまま)──▶ WGE（trusted-front.php → PrivateView.php）
                                                                                          切符を確かめ、Cookie を置き、/_view/<id>/ へ 303
```

**設定**: `WGE_VIEW_ORIGIN`（例 `https://view.example.org`）。`https://`・ホスト・ポートまでで、道は付けない（違えば起動しない＝503・コマンドラインは 1）。**`/_view/` のほかは何も配らない専用のホストにする**（2026-12-07、安全性のレビューの指摘）。`WGE_SITE_URL` か `WGE_PREVIEW_URL` と同じホストなら（スキームは見ず、80・443 のポートは省いて比べる。`http://a.example` と `https://a.example` は同じ）、見せる道を有効にしない（そのオリジンのページのスクリプトが、見る人の Cookie つきで `/_view/<id>/` を `fetch` や `iframe` で読めるため。Cookie の作りでは防げない）。そのときも編集サーバーは止めず、理由を記録に出す（組み込みサーバーでは要求ごとに見るので、同じ理由は 10 分に 1 回。コマンドラインは標準エラーに毎回）。無ければ見せる道は無く、`/_view/…` は今までどおり前段の道として署名を求められる（署名が無ければ 403。答えは今と 1 バイトも同じ）。見せる道の URL は `WGE_VIEW_ORIGIN/_view/<id>/`（一覧の `viewUrl`）。`_view` はエディションの id になれない（id は英小文字か数字で始まる）ので、同じオリジンで `WGE_PREVIEW_DIR` を配っていてもぶつからない。

**前段がすること**:

- 入口（`WGE_VIEW_LINK` の型。例 `GET https://front.example/site-editor/view/{id}`）を作る。WGE の画面「年のサイト」は、非公開の版の行の「委員に見せる」をここへ別のタブで出す（editions.md §8.6）。ログインした人がそれを開いたら、切符を作り、`303` で `WGE_VIEW_ORIGIN/_view/<id>/_ticket/<切符>` へ送る（切符の `c` は `GET /api/editions` の `createdAt`、`o` は `viewUrl` のオリジン）。ログインしていなければ、ログインの画面へ送り、戻ってきたら同じ入口へ。リンクそのものは前段の URL にする（チャットに貼られても、開くにはログインが要り、切符はその場で作られて転送の中にしか出ない）
- 切符: `<payload>.<署名>`。`payload` は `{"v":1,"e":"<id>","c":<そのエディションの createdAt>,"o":"<WGE_VIEW_ORIGIN>","exp":<期限・ミリ秒>,"actor":"<誰か>","nonce":"<16〜64 文字の A-Za-z0-9_->"}` の JSON を base64url（`=` なし）にしたもの。項目はこの 7 つだけ。`c`（一覧の `createdAt`）と `o`（一覧の `viewUrl` のオリジン）で、同じ id で作り直した版と、ほかのオリジンへの流用を断る（2026-12-07）。署名は HMAC-SHA256（鍵は svc-auth と同じ `WGE_SVC_KEY_FILE` の鍵）で、`"wge-view/v1\n" + クライアント ID + "\n" + payload` にかけた 16 進。先頭の文字列が svc-auth の正規文字列（`svc-auth/v1\n…`）と違うので、要求の署名と取り違えない
- 期限は短く（例 60 秒）。WGE は今より 5 分（`PrivateView::TICKET_MS`）＋30 秒より先の期限を断る
- 値の例は `packages/server/fixtures/view-ticket.json`（WGE のコードと、別に書いた Python の両方で作って同じになることを試験で確かめた）。前段は自分の実装をこれで確かめる

**入口の Web サーバー（試しの場所のドメインを配るもの）がすること**: `/_view/` で始まる道だけを、WGE のポートへ、`Host` を変えずに通す（Caddy の `reverse_proxy` は既定で `Host` を保つ）。ほかの道は WGE へ通さない（WGE は署名の無い要求を断るが、通さないのが先）。前段のオリジンでは `/_view/` を通さない。証明書の鍵と耐量子の鍵交換については post-quantum.md §4（Caddy なら全体の設定の `key_type p384`）。

**WGE がすること**（`PrivateView::handle`。GET と HEAD だけ。ほかは 405）:

0. 見せる道は、入口（`trusted-front.php`）で、鍵の確かめと最初のデータベースを開いた直後に振り分ける。公開中のエディションを開く（テーマ・書体・プラグインを読む）前なので、外からの要求に重い初期化を通らせない（公開中のエディションが配れない間も、見せる道は答える）
1. `x-svc-` で始まる見出しがあれば断る（403。前段が中継したもの＝前段のオリジンで開かれたものは見せない）
2. `Host` が `WGE_VIEW_ORIGIN` のホスト（とポート）でなければ 404（オリジンの取り違え）
3. 道は `/_view/<id>/<道>`。道の文字は `A-Za-z0-9._/-` だけで、`//`・`.` で始まる段（`..` と隠しファイル）・`%` は 404。クエリは `A-Za-z0-9=&._-` だけで、読まない（プラグインのスクリプトの `?v=`）。`/_view/<id>` は `/_view/<id>/` へ 301
4. エディションが無いか、非公開でなければ 404
5. `/_view/<id>/_ticket/<切符>`: 形・署名（`hash_equals`）・`v`・`e` がこの id か・`c` がこの版を作った時刻か・`o` がこのオリジンか・期限（今より後で、先すぎない）・`actor` の形・`nonce` の形を見て、最後に `nonce` を表 `view_tickets` に入れる（期限まで残す。入らなければ使い回しで断る）。通れば Cookie を置いて `/_view/<id>/` へ 303。変更の記録（`audit.jsonl`）に `actor`・道・303 を 1 行残す。断るときは下の「閉じた答え」（理由は記録だけ）
6. ほかの道: Cookie `__Secure-wge-view-<id>` を確かめる。中身は `{"e":<id>,"c":<エディションを作った時刻>,"g":<非公開にした時刻>,"exp":<期限>,"actor":…}` の base64url と、鍵から作った別の鍵（`HMAC(鍵, "wge-view-cookie/v1")`）による HMAC。`e`・`c`・`g` がこのエディションの今と同じで、期限の前なら通す
   - `g`（世代）: 表 `edition_visibility` の `since`（非公開にした時刻。前より必ず大きい）。非公開にしたとき、または `revoke: true` を送ったときに新しくなり、それまでの Cookie はすべて効かなくなる（取り消しの道。editions.md §5.1）
   - **閉じた答え**（2026-12-07、確かめ直しの指摘）: 版が無い・非公開でない・切符が通らない・Cookie が無い・Cookie が通らない・前段の署名の見出しがある、のどれでも、**どの id でも同じ答え**（404、同じ見出し、同じ本文）。本文は短いページで「このページは見られません。非公開のサイトを見るには、編集の画面のリンクから開き直してください（リンクと見られる時間には期限があります）」。Cookie の期限が切れた人にも、この案内が出る。外から id の有無は分からない（道の形の誤り・ほかのホストは、id を見る前に素の 404）
7. ファイル: `<データ>/private-site/` の中から。途中の段や最後がシンボリックリンクなら 404、`realpath` がその中でなければ 404、知らない拡張子（`.php` を含む）は 404。フォルダに `/` が無ければ 301、`/` で終われば `index.html`

**Cookie**: `__Secure-wge-view-<id>=…; Path=/_view/<id>/; Max-Age=3600; Secure; HttpOnly; SameSite=Lax`。`Domain` を付けないので、そのオリジンのホストだけに送られる。`SameSite=Strict` にしないのは、前段からの移動に続く転送（303）では Strict の Cookie が送られず、最初のページが断られるため。`__Host-` は `Path=/` しか使えないので、エディションの道に絞れる `__Secure-` にした。

**どの答えにも**: `X-Robots-Tag: noindex, nofollow`、`Cache-Control: no-store, private`、`X-Content-Type-Options: nosniff`、`Referrer-Policy: same-origin`、`Content-Security-Policy: frame-ancestors 'none'`（枠に入れさせない）、`Cross-Origin-Opener-Policy: same-origin`、`Cross-Origin-Resource-Policy: same-origin`（ほかのオリジンのページから読ませない。2026-12-07）。HEAD は本文なし。**`frame-ancestors 'none'` と COOP のため、見せる道は `iframe` に入れられない。前段や WGE の画面から見せるときは、別のタブ（`target="_blank"`・`rel="noopener"`）で開く**（次の画面の PR で）。

**記録**: 断った理由（切符の形・署名・期限・版・オリジン、Cookie、前段の署名の見出し、ほかのホスト）は、同じ理由を 10 分に 1 回だけ記録に出し、その間の数を次に添える（`WGE_DATA/.view-log.json` に数える。外からの要求で記録を溢れさせないため）。イメージ（Dockerfile）は `-d display_errors=0 -d log_errors=1 -d zend.exception_ignore_args=1` で動かす（誤りを答えに出さず、引数の値を記録に残さない）。

**脅威と対策**:

| 脅威 | 対策 | 残るもの |
|---|---|---|
| 切符の漏れ（アクセスログ・ブラウザの履歴・画面の共有） | 期限が短い（前段は 60 秒ほど、WGE は 5 分半より先を断る）。1 回だけ（`view_tickets`）。そのエディション・その作った時刻・そのオリジンだけ（`e`・`c`・`o`）。転送の中にしか出ない（リンクは前段の URL）。303 の先は切符の無い道なので、そのあとのページの Referer に出ない | 期限内で、まだ使っていない切符を盗まれれば、その人が先に使える（1 時間見られる）。入口のアクセスログは運営者が守る |
| 切符の偽造・書き換え | HMAC-SHA256（svc-auth と同じ鍵）。先頭の文字列で要求の署名と分ける。payload の項目を 5 つに限る | 鍵が漏れれば作れる（svc-auth と同じ。鍵の扱いは §6.2） |
| Cookie の盗み | HttpOnly（ページのスクリプトから読めない）・Secure（https だけ）・そのオリジンのホストだけ・そのエディションの道だけ・1 時間・中身に署名 | 見る人の端末が乗っ取られれば盗める。取り消すには、`revoke: true` を送る（世代 `g` が変わり、それまでの Cookie はすべて効かない）か、非公開でなくす（毎回「今も非公開か」を見る） |
| オリジンの取り違え（前段のオリジンで開かれて、前段のログインやメール・パスワード帳と同じオリジンでサイトのスクリプトが動く） | 見せる道は `WGE_VIEW_ORIGIN` の `Host` にだけ答える。前段の署名の見出しがある要求は断る。前段は `/_view/` を中継しない。Cookie に `Domain` を付けない。`WGE_VIEW_ORIGIN` が公開サイトか試しの場所と同じオリジンなら、見せる道を有効にしない。枠に入れさせず、ほかのオリジンから読ませない（CSP `frame-ancestors`・COOP・CORP） | 入口の Web サーバーの設定を誤って前段のオリジンで `/_view/` を通し、`Host` も書き換えると防げない（設定の確認は運営者） |
| ほかの版の読み出し | Cookie の名前と道と中身（`e`・`c`）がそのエディションに縛られる。道の外し（`..`・`%`・隠しファイル・リンク・`realpath` の外）を断る。非公開でないエディションは 404 | **見せる道のオリジンで動くスクリプト（非公開の版のページのプラグイン）は、見る人が Cookie を持つほかの非公開の版も読める**（Path は境界にならない。同じオリジンの `fetch` には、道の合う Cookie が付く）。プラグインは運営者だけが置き、Html の箱は公開で無害化する（foundation.md §1）ので、スクリプトを書けるのは運営者だけ。公開サイトと試しの場所のページのスクリプトからは、オリジンが違うので読めない（同じオリジンなら見せる道を有効にしない） |
| 検索エンジン・キャッシュに残る | ページの `robots` と `X-Robots-Tag`、`no-store, private` | — |
| 署名の無い今の道（編集の API）が開く | 見せる道は `/_view/` だけ。ほかの道は今までどおり署名を求める（`WGE_VIEW_ORIGIN` があっても）。見せる道は GET と HEAD だけで、何も書かない（切符の `nonce`・変更の記録・断った理由の数を除く） | — |
| エディションがあるかの読み取り・外からの重い要求・記録の溢れ | 切符・Cookie のどの失敗も、版があってもなくても同じ答え（閉じた答え）。公開中を開く前に振り分ける。断った理由は同じものを 10 分に 1 回だけ記録する | 切符の検査は HMAC 1 回と表への書き込み 1 回（使い回しの表）。数の上限は入口の Web サーバーで（例: 要求の数の制限） |

**確かめたこと**: `test-edition-visibility.php`（editions.md §13）。イメージの組み込みサーバーでの切符・Cookie・見出し。手元のブラウザでの確認（Cookie の扱い・転送・枠の断り）と、入口の Web サーバー（Caddy）を挟んだ確認は、画面を作る次の PR で行う（この PR ではまだ）。

### 6.6 OPcache とワーカーの数（2026-12-18、#387。推奨で決定（2026-12-18））

- **OPcache は公式のイメージでもう効いている。** 手元の `php:8.5-cli-alpine`（OPcache は PHP 8.5 から PHP の一部）、`php:8.3-cli-alpine` から作った WebGenEngine のイメージ（`docker-php-ext-opcache.ini` で `zend_extension=opcache`）、`php:8.3-cli` のどれでも、`php -S` の中で `opcache_enabled` が真だった。#387 の「有効化されていない」は手元では再現しない。古い公式のイメージは opcache を入れていなかったので、それを指していた見込み（確かめていない）
- **ビルドで確かめる。** `Dockerfile` に、`CMD` と同じ JIT の設定で `php -S` を立て、`opcache_get_status()` で OPcache が効き、JIT が切れていることを確かめる手順を足した。そうでなければビルドが失敗する。ベースのイメージ（`PHP_IMAGE`）を替えて OPcache の無いものにしたとき、黙って 1 要求 約 60ms に戻らないため。足さない案（注釈だけ）より、気づかずに遅くなるほうが困るので足した
  - 確かめたこと：`--build-arg PHP_IMAGE=php:8.5-cli-alpine --pull=false` で組み立てられる（`wge-perf-check`。確かめたあと消した）。同じ手順を `www-data` で、8.5（作ったイメージ）と 8.3（手元の WebGenEngine のイメージ）の中で回し、そのままなら通り、`-d opcache.enable=0` と JIT を入れたとき（`-d opcache.jit=tracing -d opcache.jit_buffer_size=16M`）は失敗した
  - 確かめていないこと：既定の `php:8.3-cli-alpine` でのビルド（手元に無く、取得はしなかった。同じ 8.3 の alpine から作ったイメージの中で、同じ手順を手で回した）
  - 書いたばかりのファイルは OPcache が 2 秒入れない（`opcache.file_update_protection`）。手順は「効いているか」だけを見るので、この影響は受けない
- **ワーカーは OPcache の共有メモリを分け合う。** `PHP_CLI_SERVER_WORKERS=4` で 40 本を並べて送ると、答えた 4〜5 のプロセス（親も答える）のどれでも、キャッシュの外れ（misses）は同じ 3 のまま、当たり（hits）は通しで 37 まで増え、キャッシュしたスクリプトは 1 つだった（8.5 と 8.3 の alpine）。ワーカーごとに別のキャッシュなら、外れがワーカーごとに数えられる
- **ワーカーの数は今も `-e PHP_CLI_SERVER_WORKERS=8` で変えられる**（`ENV` の既定 4 を `docker run -e` が上書きする。イメージの中で確かめた）。`Dockerfile` の注釈にも書いた
- **既定の 4 は変えない。** OPcache ありで、画面 1 枚ぶんの 45 本（ホームの画面・その部品と言葉のファイル・API 4 本）を送った（`php:8.3-apache`、単独の形、ソースはコンテナの中、各 15 回の中央値）：

| ワーカー | 6 並列 | 12 並列 | 1 本の最大 | プロセスのメモリ（負荷のあと、PSS の合計） |
|---|---|---|---|---|
| 4 | 40ms | 26ms | 14〜43ms | 約 37MB（5 プロセス） |
| 8 | 25ms | 20ms | 10〜19ms | 約 49MB（9 プロセス） |

  - OPcache なしの 633ms（4 ワーカー）に比べ、4 のままで十分短い。本番の例（`--memory 256m`、`--pids-limit 64`、editions.md）にはどちらも収まるが、足りているので既定は 4 のまま
  - RSS の合計は 4 で約 133MB、8 で約 228MB だが、共有のページ（OPcache の共有メモリなど）を重ねて数えた値。cgroup の数え方に近いのは PSS
- **PHP-FPM には今回は移らない。** 遅さの原因だった再コンパイルは OPcache で消え（1 要求 約 2ms）、残る待ちは SQLite の錠（operations.md §8）で、FPM にしても変わらない。FPM には FastCGI を話す前段（nginx・Caddy など）がイメージの中か外に要り、イメージの作り・前段の設定・利用者の手順がまとめて変わる

