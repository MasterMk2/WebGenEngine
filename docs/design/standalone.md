# 単独で動かす形：ログインと役割、レンタルサーバーへの置き方 v0

- 状態: 試作。2026-11-30
- 実装: `packages/server/Accounts.php`・`Standalone.php`・`standalone-entry.php`・`Htaccess.php`、`tools/build-rental.php`、エディタの `session.mjs`・`login.html`・`account.html`・`setup.html`
- 元にした決定: foundation.md §1・§2・§4（道と役割の表、`Api` は役割を持たない、変えないもの）、server.md §2.2（CSRF）、要件 R6・R7・§3.3・§3.4
- §1〜§7・§9 はログインと役割（2026-11-30、PR #33）、§8 はレンタルサーバーへの置き方（2026-11-30、foundation.md の 2）、§10 は 2 段階認証とログイン中の端末（2026-12-02）
- サイトの形・名前・言語・アイコン・共有の画像・テーマ・データの型は、`settings.php` が決めていなければ管理者が画面で決める（2026-12-09）: site-settings.md

## 1. 何をするか

前段のアプリ（server.md §6）なしで、WGE だけで編集画面を人に使わせる。WGE が利用者・パスワード・役割・セッションを持ち、単独用の入口（`Standalone`）が `Api` の前に立って、道ごとに要る権限を確かめる。

```
ブラウザ ──(Cookie のセッション)──▶ Standalone（道 → 権限の表）──▶ Api（役割を持たない）
                                        │                         │ 公開で書き出す
                                        └ Accounts（SQLite）       └▶ 公開用のフォルダ（ここでは配らない）
```

## 2. 作り

| ファイル | 役目 |
|---|---|
| `Accounts.php` | 利用者（名前・ハッシュ・役割・無効の印）、セッション、ログインの試行の記録。同じ SQLite に表を足す（`users`・`sessions`・`login_attempts`。既存の表は変えない） |
| `Standalone.php` | 単独用の入口。`ROUTES`（道 → 要る権限の表）を持ち、表に無い道は 403。ログイン・ログアウト・自分のパスワード・利用者の管理の道は自分で答え、ほかは `Api` に渡す。`handle()` は要求を値で受け、`[状態, 見出し, 本文]` を返す（`Front.php` と同じ形） |
| `standalone-entry.php` | 入口。PHP の組み込みサーバーからも、レンタルサーバーの `index.php` からも（§8）。`--add-admin <名前>` で管理者を作り、`--rebuild` で公開中のページを書き直す。名前を `standalone.php` にしないのは、Windows と macOS では `Standalone.php` と同じファイルになるため |
| `Htaccess.php` | レンタルサーバーの `.htaccess` の 3 つの区画（§8.2）と、目印の区画だけを書き換える処理 |
| `tools/build-rental.php` | レンタルサーバーに置くファイル一式を作る（§8.5） |
| `run-dev-standalone.sh` | 開発用。Docker で起こし、127.0.0.1:8770 だけに出す。`.claude/launch.json` の `editor-standalone` |
| `test-standalone.php` | テスト（§9・§8.6）。`test-docker.sh` と CI で `test.php` と並べて回す |
| `test-apache.sh`・`test-apache.php` | 一式を `php:8.3-apache` の Apache の下に 3 通りに置き、配るもの・断るものを HTTP で取りに行く（§8.6）。CI にも足した |
| `editor/session.mjs` | エディタの各画面で共通：ログイン画面へ送る、ツールバーの名前とログアウト、役割に無いボタンを隠す、期限切れのときに画面を残したままログインし直す |
| `editor/login.html`・`login.mjs` | ログイン画面 |
| `editor/account.html`・`account.mjs` | 自分のパスワードを変える。管理者には利用者の管理 |
| `editor/setup.html`・`setup.mjs` | 画面からの最初の管理者（合言葉。§8.4） |
| `Forms.php`・`test-forms.php` | お問い合わせフォームの受け口・保存・受信の一覧の API（2026-12-02。forms.md） |
| `Mail.php`・`FormNotices.php` | メールの送り手と、お問い合わせが届いたことのメールの通知（2026-12-09。mail.md） |
| `Notices.php`・`Smtp.php` | 利用者のメールアドレス、新しい端末からのログインと公開の依頼の知らせ、SMTP で送る設定（2026-12-09。mail.md §12〜§17） |
| `Outbox.php` | 知らせを答えのあとで送る列と、答えを先に終える手順（2026-12-10。mail.md §22） |

### 2.1 設定（環境変数。レンタルサーバーでは `settings.php`、§8.5）

| 変数 | 内容 |
|---|---|
| `WGE_ORIGIN` | 編集画面を開くアドレス（`https://cms.example.com`。カンマで複数）。ここから受け付ける `Host` と、Cookie に `Secure` を付けるかが決まる。`http://` は `127.0.0.1`・`localhost`・`[::1]` だけ（ほかでは起動しない。パスワードが暗号化されずに流れるため。R7 の「HTTPS でない間はログインさせない」） |
| `WGE_BASE` | 編集画面がホストの中のフォルダにあるとき、その道（`/cms`）。無ければ根（§8.1） |
| `WGE_DATA` | `wge.sqlite` と `audit.jsonl` の置き場所 |
| `WGE_SITE_DIR`・`WGE_SITE_URL`・`WGE_BLOG_TITLE`・`WGE_SITE_NAME`・`WGE_SITE_LANGS`・`WGE_SITE_NAME_EN`・`WGE_SITE_NAME_JA` | `trusted-front.php` と同じ（server.md §6.2。`WGE_SITE_LANGS`・`WGE_SITE_NAME_EN`・`WGE_SITE_NAME_JA` は i18n.md §1） |
| `WGE_SAME_ORIGIN_SCRIPTS` | `1` で、公開サイトが編集画面と同じオリジンでもプラグインのスクリプトを有効にできる（§8.3。既定は断る） |
| `WGE_SAME_ORIGIN_PASSKEYS` | `1` で、公開サイトが編集画面と同じオリジンでもパスキーを使える（既定は使えない。2026-12-10、passkey.md §2.4）。`settings.php` では `sameOriginPasskeys` |
| `WGE_SITE_HTACCESS` | 公開サイトのフォルダの `.htaccess` の区画：`auto`（既定）・`always`・`never`（§8.2） |
| `WGE_TRUSTED_PROXIES` | ログインの試行をアクセス元ごとに数えるとき、`X-Forwarded-For` を信じる前段（IP か CIDR、カンマ区切り）。既定は空（`REMOTE_ADDR` だけ）。`settings.php` では `trustedProxies`（並びか文字列）。誤った値は起動で断る（§4.4.1） |
| `WGE_SECOND_FACTOR` | 2 段階認証：`required`（既定。全員が設定してから使う）・`optional`（各人が選ぶ）。`settings.php` では `secondFactor`（§10.3） |
| `WGE_MAIL_FROM` | メールの送り元のアドレス（お問い合わせの通知）。無ければ `noreply@<公開サイトのドメイン>`。`settings.php` では `mailFrom`（2026-12-09。mail.md §3） |
| `WGE_SMTP_FILE` | SMTP で送るときの設定（`settings.php` の `smtp` と同じ形の配列を返す PHP のファイル）。無ければ `mail()`。`settings.php` では `smtp`（2026-12-09。mail.md §16）。パスワードは、`password` の代わりに `passwordFile`（パスワードだけを書いたファイルの絶対パス）でも書ける（2026-12-12。mail.md §16.5） |
| `WGE_EXTERNAL_LOGIN_FILE` | 外のアカウントでログイン（OpenID Connect）の設定（`settings.php` の `externalLogin` と同じ形の配列を返す PHP のファイル）。無ければ使わない。クライアントの秘密はさらに別のファイル（`clientSecretFile`）から読む（2026-12-12。external-login.md §2） |

`theme.json`・`types.json`・`plugins/` も `trusted-front.php` と同じく `WGE_DATA` に置く。最初の管理者の合言葉は `WGE_DATA/first-admin.txt`（§8.4）。

サイトの名前などの 8 つ（`WGE_SITE_NAME`・`WGE_BLOG_TITLE`・`WGE_SITE_LANGS`・`WGE_SITE_NAME_EN`・`WGE_SITE_NAME_JA`・`WGE_SITE_ICON`・`WGE_SITE_IMAGE`・`WGE_SITE_PAGE_TYPE`。`settings.php` では `siteName` など）は、空なら管理者が画面で決め、`WGE_DATA/site.json` に入る。2026-12-09 から `WGE_SITE_VERIFICATION`・`WGE_SITE_ANALYTICS`（`siteVerification`・`siteAnalytics`。Search Console の確認の文字列と Google アナリティクスの測定 ID、analytics.md）も同じ。測定 ID は、プラグインのスクリプトと同じく、サイトが別のオリジンにあるか `WGE_SAME_ORIGIN_SCRIPTS` のときだけ書く（§8.3）。2026-12-11 から `WGE_SITE_TAG_MANAGER`（`siteTagManager`。Google タグ マネージャーのコンテナ ID、tag-manager.md）も同じで、書く置き方も測定 ID と同じ。測定 ID と一緒には決められない。`theme.json`・`types.json` も画面から書ける。空でない設定の値が先（2026-12-09。site-settings.md §2）。

## 3. 道と権限の表

権限は foundation.md §2 のとおり（`edit`・`publish`・`admin`。管理者＝3 つ、編集者＝`edit`・`publish`、書き手＝`edit`）。それに「だれでも（ログイン前も）」と「ログインしていれば」を足した 5 段。**表に無い道（`HEAD`・`OPTIONS`、`/site/`、`Api` が 404・405 を返す組み合わせを含む）は 403。** 新しい道は `Standalone::ROUTES` に 1 行足すまで使えない。

| メソッド | 道 | 要るもの |
|---|---|---|
| GET | `/` | だれでも（`/editor/` へ送る） |
| GET | `/editor/plugin-ui/{id}/` | `edit`（プラグインの画面の殻。`who` の役割と Fetch Metadata は道の中で見る。2 段階認証が必須で未設定の人は断る。plugin-admin-ui.md §1.3） |
| GET | `/editor/plugin-ui/…`（殻のほか） | だれでも（プラグインのファイルは署名つきの印で、WGE の 2 つのファイルは Fetch Metadata で。ほかは 404。この道の下の答えは、どれもエディタの見出しではなく道の見出しだけ。plugin-admin-ui.md §1.3・§1.5） |
| GET | `/editor/…` | だれでも（エディタのファイル。リポジトリにあるものと同じ。ログイン画面もここ。`/editor/plugin-ui/` の下は上の 2 行） |
| GET | `/source/theme.json` | `edit` |
| GET | `/source/…`（ほか） | だれでも |
| GET | `/media/<16 桁>.(jpg\|png\|gif\|webp)` | `edit`（下書きの画像もあるため。SVG と PDF は配らない＝`Front.php` と同じ） |
| GET | `/api/ping` | だれでも（ログイン前は §4.6 の最小の答え） |
| POST | `/api/login` | だれでも |
| POST | `/api/logout` | だれでも |
| GET | `/api/setup` | だれでも（画面から最初の管理者を作れるかだけ。§8.4） |
| POST | `/api/setup/check`、`/api/setup` | だれでも（合言葉が要る。だれかいれば 409） |
| POST | `/api/account/password` | ログインしていれば |
| GET | `/api/pages`、`/api/deleted-pages` | `edit` |
| POST | `/api/media` | `edit` |
| POST | `/api/pages/{id}/load`、`/draft` | `edit` |
| POST | `/api/pages/{id}/meta` | `edit`。**ただし公開中のページは `publish`**（§4.7） |
| GET | `/api/pages/{id}/versions`、`/versions/{n}` | `edit` |
| POST | `/api/pages/{id}/presence` | `edit`（エディタの心拍。変更の記録に残さず、セッションの放置の時刻を延ばさない。editor-ux.md §6.1） |
| GET | `/api/presence` | `edit`（一覧の「編集中」の印。セッションの放置の時刻を延ばさない） |
| GET・POST | `/api/pages/{id}/preview-links`、POST `/api/pages/{id}/preview-links/{番号}/revoke` | `publish`（ログインなしで下書きを見せる期限つきのリンク。editor-ux.md §3.15） |
| GET | `/preview/{印}/…` | だれでも（印が使えるうちだけ。そのページと決まった種類のファイルだけを、sandbox の CSP と noindex つきで返す。ほかは 404。editor-ux.md §3.15） |
| POST | `/api/pages/{id}/publish`、`/undo-publish`、`/delete`、`/restore` | `publish` |
| GET | `/api/plugins` | `admin`（plugins.md §5） |
| POST | `/api/plugins/{id}/enable`、`/disable` | `admin` |
| GET | `/api/plugin-ui` | `edit`（呼んだ人が開けるプラグインの画面だけ。plugin-admin-ui.md §2.6） |
| GET・POST | プラグインの zip（GET `/api/plugin-files`、POST `/api/plugin-files/export`・`/check`・`/import`・`/{id}/delete`） | `admin`（2026-12-11。作成した共通パーツのエクスポートと、スクリプトの無いプラグインのインポート・削除。nocode-plugins.md §4.7） |
| GET | `/api/users` | `admin` |
| POST | `/api/users` | `admin`（作る） |
| POST | `/api/users/{名前}/role`、`/password`、`/disabled` | `admin` |
| POST | `/api/forms/{ページ}/{フォーム}` | だれでも。公開サイトのフォームの送り先。§4.8 の例外（2026-12-02。forms.md §3.2） |
| GET | `/api/inquiries`、`/api/inquiries/count`、`/api/inquiries/{番号}` | `publish`（フォームに届いたもの。個人情報なので書き手には見せない。forms.md §7） |
| POST | `/api/inquiries/{番号}/read`、`/delete`、`/api/inquiries/delete`（まとめて） | `publish` |
| GET・POST | `/api/inquiries/notify`、POST `/api/inquiries/notify/test`・`/api/inquiries/notify/add` | `admin`（届いたことのメールの通知の設定と、試しに送る。2026-12-09。宛先を足すだけの道は 2026-12-12。mail.md §4.7） |
| GET・POST | `/api/rules`、POST `/api/rules/test` | `admin`（フォームのルール。テストは何も送らず作らない。2026-12-11。rules.md §6） |
| GET | `/api/year-check/{西暦}` | `edit`（その年・令和の年・「第◯回」が残っているページの一覧。読むだけ。editor-ux.md §3.18） |
| GET | `/api/unpublished` | `publish`（サイトに出ていない下書きの一覧。まとめて公開する箱が読む。editor-ux.md §3.17） |
| GET・POST | 予約（`/api/schedules`・`/api/pages/{id}/schedule`・`/unschedule`）、cron の状態（`/api/cron`）、バックアップ（`/api/backups`・`/api/backups/{id}/restore`） | operations.md §2・§3 の表（予約は `edit`／`publish`、ほかは `admin`） |
| POST | `/api/users/{名前}/second-factor` | `admin`（その人の 2 段階認証を外す。§10.6） |
| GET | `/api/account` | ログインしていれば（自分の 2 段階認証の状態とセッションの一覧、表示する言語。§10、admin-english.md §4.1） |
| POST | `/api/account/lang` | ログインしていれば（自分の表示する言語：`auto`・`ja`・`en`。2 段階認証の設定待ちでも。言葉を選ぶだけで、権限にかかわらない。admin-english.md §4.1） |
| POST | `/api/account/second-factor/begin`・`/confirm`・`/recovery-codes`・`/remove` | ログインしていれば（`begin` 以外はパスワードも要る。§10.4） |
| POST | `/api/account/reauth` | ログインしていれば（パスワードと、あればコードで、重い操作を 10 分開く。§10.6） |
| POST | `/api/account/sessions/{16 桁}/end`、`/api/account/sessions/end-others` | ログインしていれば（自分のセッションだけ。§10.5） |
| GET・POST | サイトのデザイン（`/api/design`・`/api/design/draft`・`/publish`・`/undo-publish`） | `admin`（書体を選んで公開する。2026-12-03、design.md §5.3） |
| GET・POST | サイトの設定・テーマ・データの型（`/api/settings`・`/api/theme`・`/api/types`） | `admin`（2026-12-09、site-settings.md §3） |
| GET・POST | 色・スタイル・データの種類・サイト設定の変更履歴（GET `/api/theme/history`・`/api/types/history`・`/api/settings/history`、POST `/api/theme/restore`・`/api/types/restore`・`/api/settings/restore`） | `admin`（本人確認はし直さない。戻したら監査の記録の行に戻した版の名前 `restored`。テーマは 2026-12-12、データの種類・サイト設定は 2026-12-13。site-settings.md §6.1・§6.2.5・§6.2.10） |
| GET | セキュリティの状態（`/api/security`・`/api/security/summary`） | `admin`（2026-12-10、security-status.md §6） |
| POST | 本体ファイルの隔離と復元（`/api/security/quarantine`・`/{16 桁}/restore`） | `admin`。10 分以内の本人確認も要る（§10.6 と同じ。security-status.md §5） |
| POST | `.htaccess` の区画の外の行・公開サイトのフォルダの下の設定ファイルの変更を確認済みにする（`/api/security/htaccess/accept`） | `admin`。10 分以内の本人確認も要る。画面にすべて出せる変更だけ（2026-12-11、security-status.md §4.8） |
| GET・POST | ブログのカテゴリーとタグ（GET `/api/terms` は `edit`、POST `/api/terms`・`/api/terms/{id}`・`…/delete` は `publish`、POST `/api/pages/{id}/terms` は `edit`。公開中・予約中の記事は `publish`） | 2026-12-09、taxonomy.md §2.7 |
| GET・POST | 自分のメールアドレスと知らせ（`/api/notices`、POST `/api/notices/address`・`/confirm`・`/choices`） | `edit`（アドレスの変更などは §10.6 の再確認も。2026-12-09、mail.md §12.2） |
| GET | メールの送り方と、人ごとの通知先（`/api/notices/mail`） | `admin`（mail.md §15.4） |
| POST | パスキーでのログイン（`/api/login/passkey/begin`・`/api/login/passkey`） | だれでも（2026-12-09、passkey.md §3） |
| GET・POST | 自分のパスキー（`/api/account/passkeys`・`…/begin`・`…/{番号}/delete`） | ログインしていれば（追加はパスワードとコード、削除は本人確認も要る。passkey.md §3） |
| POST | `/api/users/{名前}/passkeys` | `admin`（その人のパスキーだけを外す。本人確認が要る。2026-12-10、passkey.md §2.8） |
| POST | `/api/login/external/begin` | だれでも（外のアカウントでログインを始める。2026-12-12、external-login.md §3） |
| GET | `/api/login/external/callback?…` | だれでも（発行元からの戻り。クエリのある唯一の道で、平らな道の検査の前に分ける） |
| POST | `/api/account/reauth/external` | ログインしていれば（外のアカウントだけ。発行元で本人確認し直す。external-login.md §7） |
| GET | `/api/pages/{id}/draft` | `edit`（下書きと題名などを読むだけ。`load` と同じ答えで、無いページを作らない。2026-12-18、mcp.md §3） |
| GET・POST | 自分のアクセスキー（GET `/api/account/access-keys`、POST `/api/account/access-keys`・`…/{16 桁}/delete`） | ログインしていれば（発行は 10 分以内の本人確認が要り、2 段階認証の設定待ちでは断る。削除は自分のキーだけ。2026-12-18、mcp.md §3.1） |
| GET・POST | ほかの人のアクセスキー（GET `/api/users/{名前}/access-keys`、POST `…/{16 桁}/delete`） | `admin`（一覧と、1 つずつの削除。削除は 10 分以内の本人確認が要り、自分には使えない。発行の道は無い。アクセスキーからは届かない。2026-12-22、mcp.md §3.2） |
| POST | `/api/mcp` | だれでも。AI エージェントの入口（MCP）。§4.8 の例外：`FORM_POST` と同じく表を引いたらすぐ分け、Cookie を読まず出さない。だれかはアクセスキーで決め、道具ごとの要求を、キーの持ち主として、ふつうの道と同じ判定（`Standalone::gated()`）に通す（2026-12-18、mcp.md §4） |
| GET・DELETE | `/api/mcp` | だれでも（405。SSE とセッションを持たない。Cookie を読まず出さない。mcp.md §2） |

- 道の形は先に `Front.php` と同じ規則で弾く（クエリ・`%`・`..`・`//` は 404）
- 断るときの答え：ログインしていない＝401 `unauthenticated`。権限が足りない＝403 `forbidden` に `need`（足りない権限）と `message`。エディタは `message` をそのまま出す（server.md §6.3 と同じ扱い）
- 編集画面がフォルダ（`/cms`）にあるときは、その下だけを読み、前置きを外してから表を引く（§8.1）
- `Api` が答える道がすべて表にあることを、テストが `Api.php` を読んで確かめる（§9）。プラグインの道のように、`Api` に道が足されて表に無ければテストが落ちる
- 公開の依頼の道（2026-12-02）：`GET /api/reviews` と `POST …/request`・`…/withdraw` は `edit`、`POST …/reject` は `publish`。依頼の公開は `…/publish` の行のまま。だれかは `Api` に `x-svc-actor` で渡す（review.md §3・§4.4）

## 4. 決めたこと

### 4.1 Cookie

- `HttpOnly`・`SameSite=Strict`・`Path=/`。`https://` のときは `Secure` と名前の `__Host-` を付ける（`__Host-wge-session`。ほかのサブドメインから上書きされない）
- **Strict にした理由：** よそのサイトのページからの要求には Cookie が付かない。それで困ることがない。エディタの HTML と JS は Cookie なしで配り、ログインの確かめはそのページが自分のオリジンに送る fetch で行うため、よそのリンク（メールなど）から来ても、開いたページの fetch には Cookie が付く
- `Max-Age` は付けない（ブラウザを閉じると消える。共用の PC を考えた）。期限はサーバーの側で切る
- **言語の Cookie `wge_lang`（2026-12-12、admin-english.md §4.2）：** セッションの Cookie とは別。値は `ja`・`en` だけで、秘密を持たない。画面（`words.mjs` の `keepLang`）が書き、サーバーは書かない。`SameSite=Lax`、期限 1 年、パスはエディタの場所（`/editor/` の 1 つ上。`/api/` にも付く）、`https://` のときは `Secure`。`HttpOnly` にしないのは、画面を描く前のスクリプト（`words-boot.js`）と `words.mjs` が読むため。サーバーは、見出し `x-wge-lang` が無いときにだけ読み、`ja`・`en` 以外は無視する（言葉を選ぶだけで、権限にもファイル名にもかかわらない）

### 4.2 セッション

- PHP 標準のセッション（共有の `/tmp`）は使わない。SQLite の `sessions` に、トークン（`random_bytes(32)` の base64url）の **SHA-256 だけ**を持つ。データベースの写しが漏れてもセッションは使えない
- 期限は 2 つ。**操作しないまま 2 時間**、**ログインから 12 時間**。どちらかを過ぎたら消し、Cookie も消す答えを返す。使った時刻の書き込みは 1 分に 1 回まで（自動保存のたびに書き込みの錠を取らないため）
- ログインのたびに新しく作り、ブラウザが持ってきた古いセッションは消す。ログアウト・パスワードの変更（自分の変更でも管理者の再設定でも）・無効化で、その人のセッションを消す。自分で変えたときは、変えた画面にだけ新しいセッションを渡す
- 役割と無効の印はセッションに写さず、要求のたびに `users` から読む。役割の変更はすぐ効く

#### 4.2.1 使った時刻の書き込みは長く待たない（2026-12-18、#383。推奨で決定（2026-12-18））

- **使った時刻（`UPDATE sessions SET seen_at`）は、ほかの接続が錠を 100 ms（`Accounts::TOUCH_WAIT_MS`）より長く持っていれば、あきらめる。** 次の要求がまた試す（1 分たった要求は毎回試すので、錠の空いた要求が 1 回あれば書ける）。`Accounts::writeUnlessBusy`
  - その 1 文の間だけ接続の待ち時間（`busy_timeout`）を 100 ms にし、成否にかかわらず元の値に戻す（`PRAGMA busy_timeout` で読んだ値。入口の 5000 も、待たない接続の 0 も、そのまま戻る）。100 ms は SQLite が眠る長さの合計で、混んだ機械では実際の時間は延びる（負荷をかけて最大 186 ms。レビューの計測）
  - 待ち時間を 0 でなく 100 ms にした理由（レビューの指摘で 0 から変えた。推奨で決定（2026-12-18））：既定の DELETE ジャーナルでは、書き込みのコミットは、ほかの要求の読み（読みの錠 SHARED）がすべて終わるのを待つ。0 では、書き手がいなくても、ほかの要求の読みと重なっただけであきらめていた。4 プロセスが読み続けるだけの間に 1 分ずつ進めて 300 回試すと、待ち時間 0 では 107 回（2 回とも）あきらめ、25・50・100 ms と直す前（5 秒）では 0 回だった。読みは数 ms で終わり、長い書き込みは秒単位で錠を持つので、その間に収まる 100 ms にした（25 ms でも足りたが、大きなページの読みの分の余裕をとった）
  - 終わらない読み（100 ms を超えて読みのトランザクションを開いたままの要求）と重なったときは、書き込みと同じくあきらめる（試験で確かめた）。WAL では読みは書き込みを止めないので、この待ちは起きないはず（仕組みからの見立て。測っていない）
  - 見逃すのは錠の誤りだけ。SQLite の `SQLITE_BUSY`（5）・`SQLITE_LOCKED`（6）とその拡張コード、MySQL の 1205（錠の待ち切れ）・1213（デッドロック）。ほかの誤りは今までどおり投げる
  - 呼び手のトランザクションの中（PDO が知っているもの：`beginTransaction()`、MySQL の層の `BEGIN`）では、ふつうの書き込みとして書き、錠の誤りも呼び手に投げる。MySQL のデッドロック（1213）はトランザクション全体を巻き戻すので、呼び手が気づかずに続けないため。試験で固定した（SQLite は `beginTransaction()` の中で相手が書き込みの錠を持つとき、MySQL は層の `BEGIN` の中で、層を通さない接続が `sessions` の行をつかむとき。どちらも、この分岐を外すと落ちる）。SQLite の `exec('BEGIN IMMEDIATE')` は PHP 8.3 の PDO からはトランザクションに見えない（`inTransaction()` が偽。試験で確かめた）。PHP 8.5（8.5.12）では真に見える（レビューで確かめた。こちらでは回していない）。どちらの側を通っても、呼び手が錠を持っているので断られない（`Notices::knowIfStill`）
  - MySQL の層では、`PRAGMA busy_timeout = 100` は `innodb_lock_wait_timeout = 1`（MySQL の下限）になる。待つのは錠の行（`_lock`、mysql.md §2.5）で、最大 1 秒待ってあきらめる。InnoDB では読みが書き込みを止めないので、読みと重なってあきらめることはないはず（仕組みからの見立て。測っていない）。読み出しの形 `PRAGMA busy_timeout` を層に足した（mysql.md §2.3）
- **時間の期限（無操作 2 時間・ログインから 12 時間）を過ぎた行の削除も長く待たない。** 断ることは変わらない（時刻は増えるだけなので、残った行は次の要求でもまた断られ、錠の空いた要求が消す。ログインのたびの掃除 `clearSessions` も消す）。無効の人・2 段階目を通っていないセッションの削除は、今までどおり待つ（状態が戻りうるので、行を残さない）
- 無操作の期限への影響：使った時刻が書けないのは、ほかの書き込みが 100 ms を超えて錠を持っている間か、100 ms を超えて開いたままの読みと重なった間に届いた要求だけ。2 時間の間、そうでない要求が 1 回もなければ切れるが、それは書き込み（か読み）が 2 時間続くことで、今は起こらない。書けなかった分は最大でその要求の間隔だけ古く残る（1 分おきの一覧の読み込みでは、ほぼ 1 分）
- 試験（`test-standalone.php` の part 5）：ファイルの DB に 2 本の接続。ほかの接続が `BEGIN IMMEDIATE` の間に `session()` がすぐ答える（SQLite 0.5 秒未満、MySQL 2.5 秒未満。直す前のコードに同じ試験を当てると `database is locked` の例外で止まった）・時刻はそのまま・待ち時間が 5000 に戻る、錠が空けば書く、そのあとは 1 分に 1 回まで、トランザクションの中で書く、期限切れはすぐ断って行を残し、錠が空けば消す、ほかの誤り（`PRAGMA query_only` による `SQLITE_READONLY`）は投げて待ち時間を戻す。SQLite だけ：ほかの接続の読みが開いたままなら 50 ms 以上待ってあきらめ、読みが終われば次で書く、待ちの間に終わる別のプロセスの読み（20 ms）は待って書く（この 2 つは待ち時間 0 では落ちた）。両方：呼び手のトランザクションの中では錠の誤りが呼び手に届く、錠の誤りとそうでない誤りの見分け（`lockedOut` に 5・6・261・262・1205・1213 と 8・19・1062 を渡す）
- 測った値と、まだ待つものは operations.md §8

### 4.3 パスワード

- `password_hash(…, PASSWORD_DEFAULT)`（argon2 の無いサーバーがあるため既定のまま）。ログインのときに `password_needs_rehash` なら作り直す
- **12 文字以上、72 バイトまで。** 既定の bcrypt は 72 バイトより先を読まずに切るので、長いものは黙って切らずに断る。全角はおよそ 24 文字まで。改行などの制御文字と壊れた UTF-8 も断る
- 最初の管理者は CLI で作る。パスワードは標準入力から読み、引数や環境変数では受けない（同じサーバーのほかの利用者に見えうるため）。端末なら打った文字を出さず、2 回聞く

### 4.4 ログインの試行の制限

- 失敗を `login_attempts` に記録し、15 分の窓で数える。**名前ごとに 5 回、全体で 100 回**を超えたら、その名前（全体なら全員）を窓が過ぎるまで断る（429 `throttled`）。制限中は正しいパスワードでも通さない（2026-12-12 に、アクセス元ごとの数え方を足し、全体の制限を改めた：§4.4.1）
- 名前の有無に関係なく数える（無い名前でも同じ答え）。使えない形の名前はまとめて 1 つに数える
- 同時に送られた試行もすべて数えるよう、数えることと記録することを書き込みの錠の中で行い、パスワードの照合は錠の外で行う。成功すればその名前の失敗を消す
- 自分のパスワードの変更でも、いまのパスワードの照合を同じく数える（開いたままの画面からの総当たりを防ぐ）
- ~~**IP では数えない。** 前段のプロキシ（レンタルサーバーの前のキャッシュなど）があると、全員が同じ IP に見えるか、偽りの見出しを信じることになるため~~ → 2026-12-12 に、この 2 つの心配を避ける形で IP ごとにも数えるようにした（§4.4.1）
- 代わりに負うもの：他人の名前で失敗を重ねると、その人を 15 分締め出せる。~~全体の制限は、全員を締め出す手段にもなる~~（§4.4.1 で、失敗の無いアクセス元は全体の制限で断らないようにした）。開いているセッションは制限で切れない。締め出されたら窓が過ぎるのを待つか、CLI で別の管理者を作る（`--add-admin`。§6）

### 4.4.1 アクセス元（IP）ごとにも数える（2026-12-12、v1 の残りの C22。推奨で決定（2026-12-12、推奨は主担当の依頼で担当が書いた））

それまでは名前ごとと全体だけを数えていたので、だれでも全体の 100 回を使い切って、全員を締め出せた（§4.4 の「代わりに負うもの」）。IP を数えなかった理由は 2 つ：前段のプロキシがあると全員が同じ IP に見える、偽りの見出しを信じることになる。この 2 つを避ける形で、アクセス元ごとに数える。

| 決めること | 選択肢 | 推奨（決定） | 理由 |
|---|---|---|---|
| どの値をアクセス元とするか | ① `REMOTE_ADDR` だけ ② いつも `X-Forwarded-For` を信じる ③ `REMOTE_ADDR`、運営者が前段を名指ししたときだけ `X-Forwarded-For` | **③** | ②は、だれでも見出しを書いて別人になれる（偽りの見出しを信じる）。①は、前段があると全員が同じ IP になる（下の「同じ IP に見えるとき」で、今より悪くはならない）。③は、名指しされた前段から来た要求のときだけ、`X-Forwarded-For` を右から読み、名指しされていない最初のアドレスを取る（前段は右端に足すので、その左は信じない）。読めない値なら `REMOTE_ADDR` のまま |
| 前段の名指しの仕方 | 設定 `trustedProxies`（IP か CIDR の並び。環境変数は `WGE_TRUSTED_PROXIES`、カンマ区切り） | 既定は空（だれも信じない） | 誤った値は起動で断る（ほかの設定と同じ）。断れるのは形の誤りだけで、正しい形の広すぎる範囲は断れない。名指しは前段のアドレスだけにする：広いが全部ではない範囲（`0.0.0.0/1` など）を名指しすると、その範囲から来た攻め手は、範囲の外のアドレスを `X-Forwarded-For` に書いて別のアクセス元になれる（効かなくなるのはアクセス元ごとと全体の上限で、名前ごとの 5 回は残る。全部の範囲 `0.0.0.0/0` なら、全部が名指しに入るので最後は `REMOTE_ADDR` に戻る）。どの値が来ているかは `tools/diagnose.php` の「HTTPS とアクセス元の判定」で見られる。会社ごとの見出し（`X-Sakura-Forwarded-For`、`CF-Connecting-IP` など）は読まない（前段が `X-Forwarded-For` も付けるのが普通で、読む見出しを増やすほど偽りを信じる道が増える。要るなら §7） |
| IP のまとめ方 | IPv6 を 1 つずつ／/64／/56・/48 | **IPv4 は 1 つ、IPv6 は /64** | IPv6 は 1 つの契約に /64 以上が配られるのが普通で、1 つずつでは、攻め手がアドレスを変えるだけで数えから逃げられる。/56・/48 にすると、同じ回線の別の人を巻き込む。`::ffff:a.b.c.d` は IPv4 として数える。読めない・無いアクセス元（コマンドラインなど）は 1 つにまとめる |
| 上限の値 | — | **名前ごと 5（今のまま）、アクセス元ごと 100、全体 1000** | アクセス元ごとの 100 は、これまでの全体と同じ値。前段の後ろで全員が同じ IP に見えるときは、その 1 つのアクセス元に今と同じ 100 回がかかるだけで、今より早く締め出されない。前段が無ければ、攻め手が使い切るのは自分のアクセス元の 100 回だけ |
| 全体の上限 | ① 今のまま 100（全員を断る） ② 外す ③ 上げて、失敗のあるアクセス元だけ断る | **③（1000、窓の中で失敗の記録があるアクセス元だけ断る）** | ①は全員を締め出す手段のまま。②は、多くのアクセス元からの試行（分散した総当たり）と、`login_attempts` の行の数に上限が無くなる。③は、全体が 1000 に達したあと、失敗の無いアクセス元（正しい利用者）は通し、失敗したことのあるアクセス元は窓が過ぎるまで断る。新しいアクセス元は 1 回ずつしか試せない。行の数は 1000 と、新しいアクセス元の数まで |
| 同じ IP に見えるとき | — | 上の値で、今より悪くならない | 全員が 1 つのアクセス元になると、アクセス元ごとの 100 回が、これまでの全体の 100 回と同じに働く。運営者が `trustedProxies` で前段を名指しすれば、人ごとに数えられる |
| 記録の置き場所 | 表を足す／`login_attempts` に列を足す | **`login_attempts` に `source`（文字列、既定は空＝不明）を足す。索引は張らない** | 名前の数えと同じ行・同じ窓・同じ錠で数えられる。古い表には、開いたときに列を足す（`login_devices.session` と同じ）。MySQL の表の目録（`Schema.php`）に CREATE TABLE・ALTER TABLE を足した。索引を張らないのは、MySQL では索引のために列を VARCHAR に変える文（`MysqlSql::indexStatements`）が既定値を落とし、`source` を書かない行（前の版に戻したとき、updates.md）が断られるため（CI の mysql の組で、試験が書く行がそうなった）。行は 1 つの窓の分だけなので、索引が無くても数えるのは軽い。`login_attempts` は今も `NOT_COPIED`・`KEPT`・`EXPORT_SKIPPED`（バックアップにも書き出しにも入らず、復元で今のまま）。窓を過ぎた行（IP を含む）は、次の試行のときに消す（試行が無ければ残る。cron では消していない） |
| ほかの試行 | パスキーのログイン・2 段階認証の確認コード・予備コード・自分のパスワードの照合・最初の管理者の合言葉 | **同じに数える** | どれも同じ `beginAttempt` を通るので、名前と同じくアクセス元も記録して数える。パスキーは、これまでどおり失敗だけを数え、正しい署名は、名前・アクセス元・全体のどの上限に達していても通す（推測できないため。passkey.md §2.7。`test-passkeys.php` 第 8 部の「全体の上限を過ぎても、パスキーは入れる」は、同じアクセス元の 1000 件で確かめているので、アクセス元の上限も過ぎている）。確認コードの連続失敗（`CODE_FAILURES`、人ごと）はそのまま |

- 成功で消すのは、これまでどおりその名前の失敗だけ。アクセス元の失敗は消さない（同じ IP の別の人が、自分のアカウントでログインして数えを戻せないように）
- 代わりに負うもの：
  - **名前ごとの 5 回はアクセス元を見ない。** 名前を知っている攻め手は、今もその人を 15 分ずつ締め出せる（名前ごとの制限を、どのアクセス元からでも使い切れる）。なくしたのは、名前を知らなくても全員を締め出せる道（全体の制限）
  - 全体が 1000 に達しているあいだは、1 回でも打ち間違えたアクセス元は窓が過ぎるまで断られる（今は全員が断られる）。名前を知らない攻め手でも、アクセス元を 10 個（IPv4 なら 10 個のアドレス、IPv6 なら /64 を 10 個）持てば、15 分ごとに 1000 回を埋めて、この状態を続けられる。打ち間違えた人の逃げ道は、パスキー（上限に関係なく通る）、窓が過ぎるのを待つ、別の回線から入る（失敗の無いアクセス元は通る）、CLI（`--add-admin`）の 4 つ（推奨で決定（2026-12-12、独立レビューの低）：直さずに書いておく。案は、全体の上限で断るのを「そのアクセス元の失敗が N 回以上」に限る、正しいパスワードを通す、の 2 つ。前者は新しいアクセス元ごとの試行が N 回に増え、後者は全体の上限が総当たりを止めなくなるので、どちらも全体の上限の働きを弱める）
  - 前段を名指ししないまま前段の後ろに置くと（事業者の前段で `REMOTE_ADDR` が全員同じになるサーバーなど）、全員が 1 つのアクセス元になり、今と同じ（改善は無い）。実機では確かめていない
  - 全体が 1000 に達したあとも、新しいアクセス元の 1 回目は記録する。行の数は、攻め手が持つアクセス元（IPv6 の /64 など）の数しだい
- フォームの速さの制限（forms.md §4）は、まだ IP で数えていない。同じ設定（`trustedProxies`）と同じまとめ方で足せる
- 試験：`test-standalone.php` の第 4 部の続き（1 つのアクセス元の攻め手は自分の分を使い切るだけで、別のアクセス元の正しい利用者は入れる。多くのアクセス元で全体に達しても、失敗の無いアクセス元は入れ、失敗のあるアクセス元は断られる。既定の値では 1 つのアクセス元が 100 回目まで試せて、それより早くは断られない。IPv6 の /64、IPv4 に写した IPv6、前段の名指しと `X-Forwarded-For` の読み方、名指しの無い `X-Forwarded-For` は読まない、設定の誤り、古い表に列が足されること、`source` を書かない行が通ること）

### 4.5 失敗の答え

- 名前が無い・パスワードが違う・無効にされている、のどれも同じ状態と本文（401 `login-failed`「名前かパスワードが違います」）
- 時間でも見分けられないよう、名前が無いときや無効のときも `password_verify` を 1 回行う（最初の利用者のハッシュに当てる）。トークンの照合は `hash_equals`

### 4.6 ping

- ログイン前は `{wge: 1, ok: false, reason: "unauthenticated", login: true, message}`（401）だけ。サイトの名前・型・URL は出さない
- `login: true` は単独の形の印。前段が断るときの答えには無いので、前段の後ろのエディタの動きは変わらない（ログイン画面へは飛ばず、今までどおり止まる）
- ログイン後は `Api` の ping に `account`（名前・役割・権限）を足す

### 4.7 公開中のページの題名

`Api` の `meta` は、公開中のページなら題名と日付をすぐ公開のファイルに書き直す。書き手が変えられると公開しているのと同じになるので、**公開中なら `publish` を求める**。下書きだけのページなら書き手も題名を直せる。公開中かどうかは入口が `PageStore` で読むだけで、`Api` は役割を持たないまま。確かめてから書くまでの間に別の人が公開すると、書き手の題名がそのまま出る（窓はごく短い。§7）

### 4.8 よその画面からの書き込み（CSRF）

server.md §2.2 の `X-WGE-Request: 1` と `application/json` を、`Api` の道だけでなくすべての POST（ログイン・ログアウト・利用者の管理を含む）で入口が求める。さらに、ブラウザが付ける `Origin` があれば `WGE_ORIGIN` のどれかと一致すること、`Sec-Fetch-Site` があれば `same-origin` であることを求める（同じサイトの別のサブドメインからも断る）。`Host` も `WGE_ORIGIN` から決めた値だけを受け、`Api` にも同じ値を `hosts` として渡す。要求の `Host` は信じない

**例外（2026-12-18）：AI エージェントの入口 `POST /api/mcp`**（mcp.md §4）。`X-WGE-Request` を求めず（MCP のクライアントは付けない）、Cookie を読まない・出さない。だれかはアクセスキーの見出しで決める（ブラウザは勝手に付けないので、よそのページからは送れない）。`Origin` があれば編集画面のオリジンだけ（違えば 403）、`application/json` だけ（違えば 415）。`Host` の照合はほかと同じ。道具が行う変更は、ふつうの道と同じ判定と記録（`via: mcp:<キーの id>`）を通る

**例外（2026-12-02）：お問い合わせフォームの送り先 `POST /api/forms/{ページ}/{フォーム}`**（`Standalone::FORM_POST`。forms.md §3.2）。公開サイトのふつうの HTML のフォームが JS なしで送るので、`X-WGE-Request` と JSON を求めず、`application/x-www-form-urlencoded` だけを受ける。`Origin` は公開サイトか編集画面のオリジンであること（無ければ `Referer`、どちらも無ければ通す）。`Host` の照合はほかと同じ。この道は表を引いたらすぐに分けて答え、**Cookie を読まず、出さず、変更の記録にも残さない**。できるのは、公開中のフォームに宣言された欄を 1 件保存することだけ

### 4.9 変更の記録

`WGE_DATA/audit.jsonl` に、`Front.php` と同じ形（`at`・`actor`・`path`・`status`）で 1 行ずつ。

- ログインしている人の POST はすべて（権限が足りずに断ったものも）
- ログインは、パスワードを照合したものだけ。成功は名前、失敗は空の `actor`（打った名前は残さない。パスワードを名前の欄に打つことがあるため）
- 制限・CSRF・ログイン前で断ったものは残さない（だれでも記録を膨らませられないように）
- 読み出し（GET）は残さない
- 色・スタイル・データの種類・サイト設定を変更履歴の版に戻したときは、その行に戻した版の名前 `restored` を足す（下見 `dryRun` の行には足さない。2026-12-13、site-settings.md §6.2.5）
- AI エージェントがアクセスキーで行った変更（道具の POST）は、キーの持ち主の名前で、行に `via: mcp:<キーの id>` を足す。入口の `POST /api/mcp` そのものは残さない（キーの照合で断ったものも。2026-12-18、mcp.md §2）
- アクセスキーの発行の行には `key`（キーの id）・`scope`・`days`（管理者の画面を読むキーなら `manage: true` も。mcp.md §2.2）、管理者がほかの人のキーを削除した行には `user`（だれの）・`key` を足す（キーそのものは書かない。2026-12-18・2026-12-22、mcp.md §3.1・§3.2）

### 4.10 そのほか

- すべての答えに `Cache-Control: no-store, private`（R6。2026-12-18 から、だれにも同じ編集画面のコードだけは `no-cache, private` と `ETag`。§7.2）、`X-Content-Type-Options: nosniff`、`X-Frame-Options: DENY`、`Content-Security-Policy: frame-ancestors 'none'`、`Referrer-Policy: same-origin`
  - 枠は 2026-12-10 まで `SAMEORIGIN` だった。同じオリジンの置き方（§8.1 の B）では、公開ページの `Embed`（`/cms/editor/…`）が、ログイン中の人の編集画面を枠に入れて見せられたため、同じオリジンのページからも断る（rendering.md §7.2）。エディタが使う枠（プレビューなど）はどれも `srcdoc` なので、この見出しでは止まらない（Chromium で確かめた）
  - 2026-12-10：PHP が自分で返す 500（何も捕まえない誤り）には付いていなかった。入口の先頭と一式の `index.php` で、何かが失敗しうる前に `Cache-Control` を送るようにした（security-status.md §7）
- 入口は PHP のエラーを答えに出さない（`display_errors=0`。ファイルの場所や設定が出るため）
- 利用者の名前は英小文字・数字・`-`・`_` の 32 文字まで。打つときの大文字は小文字にする
- 管理者は自分を無効にできず、自分のパスワードを管理者の道で変えられない（いまのパスワードが要る道を使う）。**有効な管理者が 0 人になる変更は断る**（役割の変更も無効化も。数えることと書くことを 1 つの書き込みの錠の中で行う）
- 利用者は消さない（無効にするだけ）

## 5. エディタ

- 起動時に ping が `login: true` を返したら、`login.html#next=<いまのページ>` へ。戻り先は `index.html`・`posts.html`・`account.html` だけ（よそのサイトへは飛ばない）
- ログイン画面のフォームは `method="post"`。スクリプトが動かなくても、パスワードがアドレスに載らない
- ツールバーの右端に「名前（役割）」と「ログアウト」。名前は `account.html` へ。ログアウトの前に書きかけを保存する
- **書き手には、公開・公開の取り消し・非公開に戻す・削除・元に戻す のボタンを出さない**（エディタ・記事の一覧・一覧のデータの 1 件）。`body` の `data-wge-can` と CSS の `.needs-publish` で隠す。ログインの無い形（前段の後ろ、`router.php`）では `data-wge-can` が無いので、今までどおり出る。サーバーでも断る
- プラグインの入口（記事の一覧の「プラグイン」）は管理者にだけ出す（`.needs-admin`。plugins.md の「まだのこと」の 1 つ）
- 記事の一覧は、管理者だけの入口（プラグイン・フォント・サイト設定など・WordPress からインポート・バックアップと定期実行）を出すかをサーバーに問い合わせて決める。問い合わせるのは、ping の `account.can` に `admin` があるときだけ（`posts-core.mjs` の `mayBeAdmin`）。書き手と編集者の一覧は問い合わせないので、コンソールに 403 が並ばない。前段の形では ping にだれも出ない（役割を WGE が知らない）ので、今までどおり問い合わせ、答えたときだけ出す（2026-12-11、3 回目の見直しの L6。前は書き手と編集者で 403 が 5 本出ていた）
- **編集中に期限が切れたとき（`unauthenticated`）は画面を置き換えない。** 書いた内容は画面に残し、ツールバーに「ログインの期限が切れました。［ログインし直す］」を出す。押すと画面の上の窓で同じ人のパスワードを聞き、通れば保存を送り直す。ログイン画面へ飛ばすのは起動時だけ
- `forbidden` の出し方は今のまま（サーバーの `message` を出す）
- `account.html`：自分のパスワードを変える（いまの・新しい・もう一度）。管理者には利用者の一覧（役割の選択、パスワードの再設定、無効・有効）と利用者を足すフォーム
- `setup.html`：だれもいなくて合言葉のファイルがあるとき、ログイン画面に「最初の管理者を作る」が出る。合言葉 → ブラウザからの取得の確かめ → 名前とパスワード（§8.4）

## 6. 動かし方

```
wsl -d Ubuntu -- sh packages/server/run-dev-standalone.sh
wsl -d Ubuntu -- docker exec -it wge-standalone-8770 php packages/server/standalone-entry.php --add-admin <名前>
```

`http://127.0.0.1:8770/editor/` を開く。アプリ内のブラウザでは `.claude/launch.json` の `editor-standalone`。データは `packages/server/data/standalone/`（Git の対象外）。止めても残ったときは `wsl -d Ubuntu -- docker rm -f wge-standalone-8770`。開発用のこの入口だけは 2 段階認証が `optional`（§10.3）。本番と同じく必須にするときは `wsl -d Ubuntu -- env WGE_SECOND_FACTOR=required sh packages/server/run-dev-standalone.sh`。2 段階認証を外すときは `--add-admin` と同じく `docker exec` で `--reset-2fa <名前>`（§10.6）。

レンタルサーバーに置く一式は `php tools/build-rental.php <出力先>` で作る（§8.5）。Apache の下で試すときは `wsl -d Ubuntu -- sh packages/server/test-apache.sh --serve`（`php:8.3-apache` で §8.6 の 3 通りを並べ、127.0.0.1:8081〜8085 だけに出す。合言葉はコンテナの中のデータのフォルダの `first-admin.txt`。止めるのは `docker rm -f wge-rental-dev`）。WSL では `docker run -d` で切り離すと、WSL が止まってコンテナも消えるので、前に置いたまま起こす。

本番に近い形では、HTTPS の逆プロキシの後ろで `php -S 127.0.0.1:<port> packages/server/standalone-entry.php` を動かし、`WGE_ORIGIN=https://<編集画面のホスト>` を渡す。逆プロキシは `Host` を書き換えずに渡すこと（nginx の `proxy_pass` の既定は上流の名前に変えるので、`proxy_set_header Host $host;` が要る。書き換わるとすべて 403 になる）。管理者のパスワードを忘れたら、CLI で別の管理者を作り、その人が画面から再設定する。

`Dockerfile`（前段の形のイメージ）は `packages/editor/` をフォルダごと入れるので `session.mjs` なども入るが、単独の形の PHP（`Accounts.php`・`Standalone.php`・`standalone-entry.php`）は入れていない。単独の形は、イメージでなくレンタルサーバーに置くファイル一式にした（§8.5）。前段のアプリが `/editor/` の中継をファイルごとに絞っているなら、`session.mjs` を足す必要がある（WGE の外）。

## 7. まだのこと

- 置き方（公開サイトの配り方、画面からの最初の管理者、Apache の下の入口、フォルダに置く場合）は §8 で入れた。残りは §8.7。入口は今も `/site/` を配らない（公開サイトは Web サーバーがフォルダをそのまま配る）。`WGE_SITE_URL`（`siteUrl`）が無いと、エディタの「サイトを見る」は `../site/` を指して 403 になる
- **生の Html（`trustRaw`）。** この PR では入れていない。公開はいまのとおり全員分を無害化する。入れるときは foundation.md §2 のとおり「その Html を保存した人の権限」で決め、版ごとに保存した人を残す（`versions` の横に表を足すことになる。`Api`・`Renderer` に波及するので別の PR にした）
  - → 2026-12-12 に入れた（rendering.md §7.23）。運営者の設定 `rawHtml`（`settings.php` の `'rawHtml' => true`、または `WGE_RAW_HTML=1`）。既定は使えない。サイトがエディタと別のオリジンにあるとき（`viewerScripts` と同じ条件）だけ効く。切ったあと、公開中のページにすぐ効かせるには `--rebuild` を流す
- ~~**passkey**（R6）。2 段階認証（認証アプリ）は §10 で入れた~~ → 2026-12-09 にパスキーを入れた（passkey.md。2 段階認証の上に置く）
- ~~書き手の下書きを公開に回す流れ（承認。foundation.md §5）。いまは編集者か管理者が開いて公開する~~ → 2026-12-02 に公開の依頼を入れた（review.md）。知らせは画面の印だけ
- 書き手が公開中のページの題名や日付を変えると、打ったあとで断られる（欄を前もって止めてはいない）
- §4.7 の短い窓（公開中かを確かめてから題名を書くまで）
- ~~自分のセッションの一覧と「ほかの端末をすべてログアウト」~~ → §10.5 で入れた
- 利用者を消すこと（いまは無効にするだけ）
- ~~エディタの画面の CSP（いまは `frame-ancestors 'none'` と `X-Frame-Options: DENY` だけ。2026-12-10）~~ → 2026-12-12 に入れた（§7.1）
- ~~全体の制限が、だれでも全員を締め出せる手段になること（§4.4）。IP を信じられる置き方が決まれば、IP ごとの制限を足せる~~ → 2026-12-12（C22）に、アクセス元ごとにも数え、全体の制限は失敗のあるアクセス元だけを断るようにした（§4.4.1）
- 前段の会社ごとの見出し（`X-Sakura-Forwarded-For`、`CF-Connecting-IP` など）を、アクセス元として読むこと（§4.4.1。いまは名指しした前段の `X-Forwarded-For` だけ）

### 7.1 エディタの画面の CSP（2026-12-12、v1 の残りの C21。要件 R6）

`Standalone.php` の `HEADERS`（すべての答えに付ける見出し）の `Content-Security-Policy` を、次にした。

```
default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https:; img-src 'self' blob: https:;
font-src 'self' https:; connect-src 'self'; frame-src 'self'; object-src 'none'; base-uri 'none';
form-action 'self'; frame-ancestors 'none'
```

**洗い出し**（`packages/editor/` の画面 20 とモジュールすべて）

- 文書の中に書いたスクリプト、属性の `on…=`、`javascript:`、`eval`・`new Function`・文字列を渡すタイマーは、どれも 0 件。スクリプトはすべて `<script type="module" src="….mjs">` と、同じオリジンのモジュールの `import()` だけ。
- プラグインのスクリプト（`viewerScripts`）は公開サイトで動くもので、エディタは読み込まない。Google のタグもエディタには出ない。
- インラインのスタイルが要るのは、プレビューだけ。
  - プレビューは `srcdoc` の枠（`sandbox="allow-same-origin"`。スクリプトは動かない）で、親の画面の CSP を引き継ぐ。
  - 中身は、書き出し器のスタイルシートを `<style>` で入れたもの（エディタ・フォント・色とスタイル・インポートの画面）と、描けなかったときの `<body style>`。
  - 画面の部品が JS で付ける見た目（`el.style.…`）は CSSOM なので、CSP は止めない。
- 外から読むものは次の 3 つ。
  - テーマの書体の stylesheet と書体のファイル：Google Fonts、または運営者の `theme.json` の `font.stylesheet`。プレビューの枠と、読めたかを確かめる親の画面の `<link>`。
  - ページが示す https の画像。
  - アップロードの前に見せる画像（`blob:`）。
- `fetch` は、すべて同じオリジン（API・`../source/`・セキュリティとセットアップの確かめ）。

**推奨で決定（2026-12-12、持ち主の指示「判断系は一旦お勧めで進めよう」）**

1. **スクリプトは `'self'` だけ。** nonce もハッシュも使わない。外せないインラインのスクリプトが無いため。これからも足さないよう、`editor-csp.test.mjs` が画面とモジュールを調べる。
2. **スタイルは `'unsafe-inline'` を残す（スタイルだけ）。** プレビューのスタイルシートは、テーマ・デザイン・レイアウトで中身が変わるので、ハッシュにできない。nonce は、`srcdoc` を作る JS に毎回渡す道が要る。スタイルの注入でできることは見た目と、属性の値を外へ送る程度で、スクリプトは `'self'` が止める。
3. **書体の stylesheet と書体のファイル、画像は `https:` を許す。** 運営者の `font.stylesheet` は任意のアドレスになりうるので、Google Fonts の 2 つのホストに絞らなかった。画像も、ページが https の画像を示せるため。
   - → 2026-12-12、#238 のレビューで、書体の stylesheet と書体のファイルは使うホストだけにした（§7.1.1）。画像は `https:` のまま。
4. **`connect-src`・`frame-src`・`form-action` は `'self'`、`object-src` と `base-uri` は `'none'`。** エディタの通信と枠は、どれも同じオリジン（`srcdoc` を含む）。
5. **API の JSON や画像の答えにも同じ見出しを付ける。** 見出しは 1 つの定数にまとめているため。害は無い。

**前段の形**：エディタのファイルは前段のアプリが中継する（`Front.php` は見出しを付けない）。CSP は前段のアプリが出す（今の前段は `style-src 'self' 'unsafe-inline'`・`font-src 'self'` など。design.md §7）。WebGenEngine の側は変えていない。前段で同じ形にするなら、上の値をそのまま使える。

**プラグインの画面（設計、2026-12-12、v1 の残りの A15。plugin-admin-ui.md §1）**：管理画面に加えるプラグインの画面は、同じホストの `/editor/plugin-ui/<id>/` から配り、枠の `sandbox` 属性と、その道だけの別の CSP（`sandbox allow-scripts`・`connect-src 'none'` など）で隔離する。上のエディタの CSP は、枠を置く画面 `plugin-ui.html` の答えの `frame-src` だけを、この道に絞る（枠がほかのアドレスへ移るのを止めるため）。この道の答えには `HEADERS` の `X-Frame-Options: DENY` と CSP を付けず、別の定数を付ける。`handle()` は今すべての答えにエディタの CSP を付けるが、`/editor/plugin-ui/` の下への答え（404 と、道の検査で断ったものを含む）にだけは、エディタの CSP の代わりにこの道の定数を付ける。殻とファイルは、ブラウザが付ける Fetch Metadata（`Sec-Fetch-Site`・`Sec-Fetch-Dest`）が合うときだけ配り、無ければ断る（POST の §4.8 の「あれば確かめる」とは違う。plugin-admin-ui.md §1.5）。この道の下では 3xx を返さない。管理者でない人が開ける画面の一覧は、狭い道 `GET /api/plugin-ui`（役割 `edit`。呼んだ人が開けるものだけを返す。plugin-admin-ui.md §2.6）で読む。

**開発用の入口**（`router.php`・`serve.mjs`）は変えていない。

試験：

- `test-standalone.php`：エディタの答えの `script-src` が `'self'` だけで、ほかの決まりもそろっていること。ログインの画面・API の答えも同じ見出しであること。直す前は落ちた。
- `editor-csp.test.mjs`（node）：画面とモジュールに、インラインのスクリプト・属性のハンドラ・`javascript:`・`eval` などが無いこと。
- `frame-ancestors 'none'` を完全一致で見ていた `test-site-source.php`・`test-apache.php` は、値の 1 つとして含むかを見るようにした。
- 画面の通し（2026-12-12、Python の Playwright・一時プロファイル・Chromium 1255、単独の形のサイトとブログ）：134 項目すべて通った。
  - ログイン前のログインとセットアップの画面。
  - 管理者・編集者・書き手 × 幅 1280・375 で 20 画面：ホーム、一覧、エディタ 2 ページ、メディア、お問い合わせ、フォームのルール、カテゴリー・タグ、色・スタイル、フォント、プラグイン、セキュリティ、サイト設定、データの種類、エディション、アドレスの転送、バックアップと定期実行、エクスポート・インポート、WordPress からインポート、アカウント。
  - どれも、コンソールの CSP の違反と、ページの `securitypolicyviolation` が 0 件。
  - エディタのプレビューはスタイルつきで描かれた。フォントの画面では、Google Fonts の見本の stylesheet が許された。
  - 確かめ方が違反を拾えることは、ログインの画面にインラインのスクリプトと http の画像を足して見た（どちらも止まり、2 件拾った）。
- 確かめていないこと：
  - 前段の形。
  - インポートの画面のプレビュー（ファイルを選んだあと）。
  - 運営者の `font.stylesheet` が Google Fonts 以外のとき。
  - http（https でない）の画像は止まる。ページが http の画像を示していると、エディタのプレビューに出ない。https のサイトでは、ブラウザがもとから混在として止める。

#### 7.1.1 書体の stylesheet と書体のファイルを、使うホストだけにする（2026-12-12、#238 のレビュー）

レビューの指摘（情報）：`style-src`・`font-src` の `https:` は広い。エディタに HTML を差し込めたとき、外へ合図を送る道が残る（`<link rel=stylesheet>`、閉じていない属性）。差し込める道そのものは見つかっていないので、守りを重ねる意味での強化。

**推奨で決定（2026-12-12、主担当の判断）**
- `style-src` と `font-src` は、次の 3 つだけにする。
  - `'self'`
  - Google Fonts（`fonts.googleapis.com`・`fonts.gstatic.com`）
  - 運営者の `font.stylesheet` のホスト
- 見出しは設定（テーマ）から作る。
- `img-src` は、プレビューで外の画像を出すため `https:` のまま。

```
既定（運営者の font.stylesheet が無いか、Google Fonts だけ）
style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com

運営者の font.stylesheet が https://use.typekit.net/abc.css のとき
style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://use.typekit.net; font-src 'self' https:
```

**運営者の `font.stylesheet` が読む書体のファイルのホスト**
- 問題：書体のファイルのホストは stylesheet の中で決まるので、前もって分からない。
- 選択肢
  - (a) Google Fonts 以外の stylesheet があるときだけ、`font-src` に `https:` を残す
  - (b) stylesheet と同じホストだけを許す
  - (c) サーバーが stylesheet を取りに行き、`@font-face` のホストを読む
- 推奨：(a)
- 理由
  - (b) では、stylesheet と書体のファイルの配信元が分かれる書体が止まる。止まると書体は端末の書体に代わるので、気づきにくい。
  - (c) は、テーマを変えるたびにサーバーから外へ取りに行くことになる。取れないときの扱い、取ったあとで stylesheet の中身が変わる場合の扱いも要る。
  - (a) なら、外のスタイルシートを読む道（`<link>`・`@import`）は、どの場合も運営者のホストに絞れる。広がるのは書体の読み込みだけで、運営者が Google Fonts 以外を選んだときだけ。
- **推奨で決定（2026-12-12、推奨は主担当の依頼で担当が書いた）：(a)**

**作り方**
- 方針は `Standalone::policy()` が作る。すべての答えに付けるのは `handle()` の 1 か所で、`HEADERS` のほかの見出しはこれまでどおり。
- `HEADERS` の `POLICY` には、書体のホストの無い、いちばん狭い方針を残す。`handle()` を通らない答えができても、見出しが無くなるのでなく、狭い方針が出る。
- 方針を作るときに見るテーマは 2 つ。
  - 渡すテーマ：デザインが公開中なら、それを当てたもの
  - `theme.json` そのもの（`fontThemes`）
  - 理由：デザインで全部の書体を Google にすると、当てたテーマから運営者の stylesheet が消える。それでも、フォントの画面はテーマの書体を見本として読むため。
- アドレスから取るのは、`https://` とホスト（とポート）だけ。パスには `;` や `,` が入りうる（書き出し器の決まりで許している）ので、そのままでは方針の書き換えになる。`https://<英小文字・数字・.・->[:<数字>]/` の形でないものは捨てる。
- テーマは要求ごとに読むので、運営者が `theme.json` を置き換えると、次の要求から効く。色・スタイルの画面では `font.stylesheet` を変えられない（`theme-stylesheet` で断る）。
- 前段の形：今までどおり前段が CSP を出す。WebGenEngine の側は変えていない。

**閉じた道と、残る道**
- 閉じた：ほかのホストのスタイルシート（`<link rel=stylesheet>`・`@import`）の読み込み。運営者の stylesheet が無いときは、ほかのホストの書体の読み込みも。
- 残る：
  - `'unsafe-inline'` のスタイル（プレビューに要る）
  - `img-src https:`。差し込んだ `<style>` の `background: url(https://…)` や `<img>` で、外へ合図を送れる。
  - 運営者が Google Fonts 以外の stylesheet を置いたときの `font-src https:`
- どれも、差し込める道が見つかったときに効く、守りの重ね。

**試験**
- `test-standalone.php`
  - 既定のテーマで、`style-src`・`font-src`・`img-src` が上のとおりであること
  - fonts.json の Google の stylesheet のオリジンが入っていること
  - ログイン・API・ほかの `Host`（403）・見つからない（404）・`/`（302）の答えが同じ方針であること
  - `Standalone::policy()`：
    - 運営者のホストが順に 1 回ずつ入ること（ポートも）
    - そのときの `font-src` が `https:` になること
    - 形の違うもの（`http:`、大文字、`*`、改行、パスなし、空白、`;` のあとのホスト、文字列でないもの）を捨てること
  - 運営者の stylesheet のあるサイトで、デザインを公開する前と、全部の書体を Google にしたデザインを公開したあとで、運営者のホストが入ること（`fontThemes`）
- `test-apache.php`：B の答えが既定の方針であること。
- 画面の通し（2026-12-12、Python の Playwright・一時プロファイル・Chromium 1255、単独の形のサイトとブログ）
  - Google の書体のデザイン（本文 Noto Sans JP、見出し Zen Maru Gothic）を公開したサイト：137 項目すべて通った。
    - ログイン前のログインとセットアップの画面。
    - 管理者・編集者・書き手 × 幅 1280・375 で、C21 と同じ 20 画面。どれも CSP の違反（コンソールと `securitypolicyviolation`）が 0 件で、方針の `style-src`・`font-src` が上の既定のとおり。
    - エディタのプレビューは、`fonts.googleapis.com` の stylesheet と `fonts.gstatic.com` の書体を読み、書体が読めないときの帯（`#font-bar`）は空だった。フォントの画面では、管理者で候補の見本の stylesheet を読んだ。
    - 対照：ログインの画面に、ほかのホストの stylesheet（`<link>`）と書体（`@font-face`）を足すと、`style-src` と `font-src` の違反として記録された。
  - 運営者の `theme.json` に名前の引けないホストの `font.stylesheet` を置いたサイト：管理者・1280 でエディタ・フォント・色とスタイル・ホームの画面。6 項目すべて通った。stylesheet は止められずに要求され（名前が引けずに失敗）、違反は 0 件、方針は運営者のホストと `font-src 'self' https:`。
- 確かめていないこと：前段の形、Google 以外の書体の配信元で実際に書体が出ること（通しでは名前の引けないホストを使った）、PHP 8.4・8.5。

#### 7.1.2 http:// の公開サイトのオリジンを画像に許す（2026-12-12、夜の通し。e2e-checks.md §1.4 の 3）

- 起きていたこと：セキュリティの画面の「公開サイトでの PHP の実行」の確かめは、公開サイトの `wge-check-<16 桁>.gif`・`.php` を画像として読む（`security.mjs`）。公開サイトのアドレス（`siteUrl`）が `http://` のとき、エディタの `img-src 'self' blob: https:` がそれを止め、画面は「接続できなかったため、確認できませんでした」と言っていた
- 選択肢：(a) `img-src` に、`http://` の公開サイトのオリジンを 1 つだけ加える、(b) 確かめを画像の読み込みでない形にする（`fetch` は `connect-src 'self'` で止まるので、サーバーから読む形になり、編集画面のサーバーから公開サイトへ届くかという別のことを確かめることになる）
- **推奨で決定（2026-12-12。主担当が挙げた 2 案から、担当が推奨を選んだ）：(a)**。理由：確かめたいのは「閲覧者のブラウザから公開フォルダの中が読めないこと」なので、ブラウザから読む今の形を保つ。広げるのは運営者が決めたアドレスのオリジン 1 つだけで、`https:` の公開サイトでは何も変わらない
- 作り方：`Standalone::policy($themes, $siteUrl)`。`Standalone::originOf` が返すオリジン（スキーム・小文字のホスト・既定でないポート）のうち、`http://<英小文字・数字・.・->[:<数字>]` の形のものだけを `img-src` の最後に加える。パス・`;`・空白・IPv6 の書き方などは加えない（#238 と同じく、方針のほかの部分を変えられない形だけ）。入口（`standalone-entry.php`）は `siteUrl` を渡す
- 閉じていないこと：編集画面が `https://` で公開サイトが `http://` のときは、ブラウザが混在の画像として止めうる（方針の外の理由）。前段の形は前段の方針のまま
- 試験：`test-standalone.php`（`http://` の公開サイトのオリジンが 1 つだけ加わること、`https://` と無しでは前のまま、形の違うアドレスでは加えないか、元のオリジンだけ）。直す前は 1 件落ちた。画面の通し：`http://` の公開サイトのアドレスで、セキュリティの画面の確かめに CSP の違反が出ないこと（1280px・375px。公開サイトへの要求には Playwright の route が答えた。本物の Apache と `.htaccess` では見ていない）

### 7.2 編集画面のコードを先に返す（2026-12-18、#382・#384）

**起きていたこと（計測。php:8.3-apache、`php -S`、OPcache なし）**：編集画面の 1 枚は 40〜90 本の静的ファイル（`.mjs`・`.css`・言葉の表・スキーマ）を読む。そのどれもが入口（`standalone-entry.php`）で約 50 本の PHP を読み、データベースを開き、Cookie があればセッションを読んで、60 秒ごとに `UPDATE sessions` まで行っていた。1 本 約 52〜61ms のほとんどが PHP の読み込みとコンパイルで、答えは毎回 `no-store` なので、ブラウザは画面を開くたびに全部を取り直していた。

**決めたこと（推奨で決定（2026-12-18）。主担当の方針のまま）**

1. **公開のコードは、大きいファイルを読む前に返す。** 判断と答えは `EditorFiles.php` の 1 か所。入口は設定を 1 回だけ読んだあと（大きい `require` の前）に `EditorFiles::early()` を、`Standalone::respond()` は Host・フォルダ・道の形を確かめたあとに `EditorFiles::answer()` を呼ぶ。同じ関数なので答えは食い違わない（`test-editor-files.php` が、同じ表の道を両方に投げて、状態・見出し・本文が一致することを確かめる）
   - 入口が設定から編集画面の場所を決めるのに要る小さな関数（`origins`・`base`・`editorAt`・`hostOf`・`headersFrom`・`kitOf` と、版のフォルダの名前の定数）は `EditorPlace.php` に移した。`Standalone`・`Updates`・`Integrity` の同名のものは、そこへ渡すだけ（写しは作らない）。インストーラーは `Standalone.php` だけを読むので、`Standalone.php` が `EditorPlace.php` と `EditorFiles.php` を `require_once` する
2. **対象**：GET の `/editor/…` と `/source/…` のうち、`StaticFiles::TYPES` の拡張子（`html` を除く）のファイル。次は短絡せず、今までの道に落とす（答えは変わらない）
   - ページ（`*.html`）とフォルダ（`…/` は `index.html`）：CSP にテーマのフォントのホストが要り、それにはデータベースが要るため
   - `/editor/plugin-ui/…`（大文字小文字を問わず）：プラグインの画面の道で、見出しが別（plugin-admin-ui.md §1.3）
   - `/source/theme.json`（大文字小文字を問わず）：サイトのテーマ。ログインが要る
   - Host が設定の名前でない、フォルダ（base）の外（`/cms` のとき、`/editor/…`・同じ長さの別の接頭辞 `/xyz/…`・区切りの無い `/cmsx/…` も。試験で固定）、クエリ・エスケープ・`..`・`//`・`/.`（ドットで始まる部分）を含む、`.php` など表に無い拡張子、無いファイル。シンボリックリンクの扱いは `StaticFiles::read` のまま
   - HEAD・POST など GET でないもの（今までどおり 403）
3. **見出し**：`Content-Type`、`Cache-Control: no-cache, private`、`ETag`（中身の SHA-256 を `"…"` で囲んだもの）、`X-Content-Type-Options: nosniff`、`X-Frame-Options: DENY`、`Referrer-Policy: same-origin`、`Content-Security-Policy` はテーマのフォントのホストを足さない既定のもの（`EditorFiles::POLICY`。§7.1 の `POLICY` と同じ）。スクリプトやスタイルシートの答えの CSP はページの方針に関わらず、Worker（`classic-worker.mjs`）は外から何も読まないため。`Standalone::handle()` はこの答えの CSP を書き換えない（入口と同じ答えにするため）。`X-Powered-By` は出さない。`Set-Cookie` は決して付けない
4. **ETag と 304**：`If-None-Match` が、並び（`,`）のどれか・`W/` つき・`*`・前段が書き換えた形（mod_deflate の `-gzip`、mod_brotli の `-br`、`;gzip`）で、この ETag を指すときは 304。本文は無く、200 と同じ `Content-Type`・ETag・`Cache-Control`・守りの見出しを付ける（`Content-Type` を付けないと PHP が既定の `text/html` を足し、304 の見出しで保存済みの見出しを書き換えるキャッシュでは、モジュールの型が変わりうる。2026-12-18 のレビューで直した。`test-editor-files.php` が 304 の型を 200 と比べる）。`max-age` は付けない：更新のあと、開いた画面が新しいモジュールと古いモジュールを混ぜて読むことを避けるため（毎回確かめる。変わっていなければ本文は送らない）
   - 要件 §3.3 の「PHP の応答にはすべて `no-store, private`」を、意図して書き換えた：**公開のコードだけは `no-cache, private`＋`ETag`、それ以外（ページ・API・メディア・`theme.json`・エラー）はすべて `no-store, private`**。`private` なので前段の共有キャッシュには残らない。中身はだれにも同じで、配る一式に入っているものと同じ
   - 入口の先頭の `header('Cache-Control: no-store, private')`（捕まえられない致命的なエラーのため）は残した。短絡の答えは `header()` で置き換える
   - 試験で固定した：`test-security.php`（表のすべての道を 4 人で：コードだけ `no-cache`＋`ETag`、ほかは `no-store` で `ETag` なし）、`test-apache.php`（Apache と `index.php` の下で、ページと API は `no-store`、`editor.mjs`・言葉の表は `no-cache`。mod_deflate が `-gzip` を付けた ETag で聞き直して 304）、`test-editor-files.php`
   - 画面の側に、編集画面の答えの `Cache-Control` を見て警告する確かめは無かった（`fetch` に `cache: 'no-store'` を付けているものはあるが、これは要求の側の指定で、答えを確かめてはいない）
5. **セッション**：コードの答えは Cookie を読まない（セッションを使ったことにもしない）。開いたままの画面のページ（`GET /editor/…`・`/source/…`。ページと `theme.json`）も、セッションの最後の使用（`seen_at`）を更新しない。開いた画面は ping と API で使っていることを示す。期限の切れた Cookie を消す動き（`Set-Cookie: wge-session=; …`）はページでは残す。以前はコードの答えにも付いていた（下の「前との違い」）
6. **`/e/<id>/editor/…` と `/e/<id>/source/…`**：エディションを持つサイトの編集画面は、相対の `import` でこの道から全部のモジュールを読む。中身は `/editor/…` と同じ公開のコードなので、上の対象（ページと `theme.json` を除く）は、ログインを見ずに、どの id でも同じものを返す（エディションの有無・名前の変更が答えから分からない）。standalone-editions.md §2.3 の「`/e/<id>/editor/…` は今の表のとおり」と edition-rename.md §3.3 の「古い id の GET は 302」は、ページについての決まりとして残る（コードは対象外になった。両方の節に書いた）
   - 「エディションを持つ」は、データのフォルダに `editions/` があり、データベースが SQLite のとき（`EditorFiles::editionsAt`）。入口はデータベースを開く前にこれで決め、`Standalone` にも同じ値（`editionCode`）を渡すので、両方の答えはいつも同じ。台帳（`editions` の表）の有無とは、最初のエディションを作りかけて失敗したとき（`editions/` だけが残る）に食い違い、そのときは `/e/<id>/` のコードだけが返り、ほかの道は今までどおり 403（試験 `editions-folder-only`）。MySQL・MariaDB ではエディションを持たないので、フォルダがあっても今までどおり
   - エディションを持たないサーバーでは今までどおり（`/e/…` は 403）。`EditorFiles::editionsAt` の「SQLite のときだけ」は単体の試験で固定した（CI の MySQL の列では `test-editor-files.php` を回していないため）
7. **設定**：短絡するのは、それまでに読んだ設定（`settings.php` の形、`editorUrl`・`WGE_ORIGIN`・`WGE_BASE`、`siteDir`、`siteHtaccess`、`secondFactor`、サイトのフォルダが編集画面や WGE のフォルダと重ならないこと）が正しいときだけ。どれかが誤りなら今の 503（`not configured`）になる（試験）。**大きいファイルやデータベースが要る設定（`trustedProxies`、`database`、データベースに届かない、`siteUrl`・`editionUrl`、時刻帯、メール、外部のログイン、`backups`、`autoUpdate`、画面で決めたサイトの設定）は確かめずに短絡する**：そのときもページと API は今までどおり 503 で、画面は開かないが、公開のコードのファイルだけは 200 になる。中身は配る一式と同じなので漏れるものは無い。これらを先へ移すと、毎回大きいファイルを読むことになるため。依頼の「設定が壊れているときは短絡せず 503」からは外れる（2026-12-18 のレビューで指摘。推奨で決定のまま、依頼との差は持ち主に報告した。503 にそろえるなら、大きいクラスの要らない確かめ（`trustedProxies` の形、時刻帯の名前、`mailFrom` の形）を `EditorPlace` へ移す）
8. **前段の形（`Front.php`・`trusted-front.php`）は短絡しない**：すべての要求に署名を確かめ、nonce を記録する（server.md §6.1）。それにはデータベースと `SvcAuth` が要り、短絡すると署名の無い要求にも答えることになる。`Cache-Control` も今までどおり `no-store`。言葉の表のまとめ（`/editor/words/<言語>.json`、admin-english.md §2.7）だけは `StaticFiles::read` が答えるので、前段の形でも使える（前段がその道を通さないときは、画面がまとまりごとの読み方に戻る）。Dockerfile は `StaticFiles.php` を写しており、新しいファイルは要らない
9. **配る一式**：`tools/build-rental.php` の `$server` に `EditorPlace.php`・`EditorFiles.php` を足した。`checksums.json` に入り、`Integrity` は WGE のファイルとして照合する（`test-apache.php` の D：キットのとおりで、見つかったものは 0 件）。インストーラーの必須のファイルの並び（`tools/installer.php`・`tools/build-installer.php`）にも足した。更新の一式（`build-update.php`）はキットから作るので、そのまま入る

**前との違い（意図したもの）**。同じ表の道（3 つの形 × Cookie なし・有効・期限切れ、568 件）を、変える前と後の入口に投げて比べた（`php -S`、php:8.3-apache）：

- 460 件は同じ（ページ、`theme.json`、プラグインの画面、落とす道のすべて）
- コードの答え：`Cache-Control`・`ETag`・CSP（フォントのホストが無い）だけが違う。期限の切れた Cookie を付けた要求では、`Set-Cookie`（Cookie を消す）が付かなくなった（Cookie はページを開いたときに消える）
- `/editor/words/ja.json`・`en.json`：404 → 200（admin-english.md §2.7）。`words.mjs` は中身を変えた
- `/e/<id>/` のコード：ログイン前の 302（ログインの画面へ）と 401、知らない id の 404 → 200
- `If-None-Match: *`：200 → 304

**計測（2026-12-18。php:8.3-apache、`php -S`、OPcache なし、手元の WSL。変える前と後を続けて同じ条件で）**

| | 前 | 後 |
| --- | --- | --- |
| 1 本（`editor.mjs`・`editor.css`・`words.mjs`・言葉のまとまり 1 つ、中央値） | 52〜62ms | 2.2〜3.6ms |
| 言葉のまとめ 1 本（`words/ja.json`、372 KB） | （無い） | 5.2〜5.8ms |
| 同じ ETag で聞き直す（304） | 52〜54ms（200） | 2.6〜5.9ms |
| ページ（`home.html`）・`ping` | 52〜54ms | 52〜58ms（変わらない） |
| 画面 1 枚ぶん（ページ 1＋モジュール 18＋言葉のまとまり 22＋API 4、6 並列）、1 ワーカー | 2,510ms | 362ms |
| 同、4 ワーカー | 637ms | 136ms |
| そのうち静的ファイルだけ（40 本）、1 ワーカー／4 ワーカー | 2,103ms／580ms | 90ms／31ms |
| 静的ファイル＋言葉のまとめ 1 本（19 本）、1 ワーカー／4 ワーカー | （404 を含む）982ms／326ms | 48ms／18ms |

ブラウザ（Python の Playwright、一時プロファイル、Chromium 1255）で、ログインのあと ホーム → 記事一覧 → エディタ を 2 回まわした（`php -S`、OPcache なし。数えたのは `/editor/` と `/source/` の要求。`fetch()` の聞き直しはブラウザが 200 として見せるので、要求に `If-None-Match` があり本文が 0 バイトのものを 304 と数えた）：

| | 前 ja | 後 ja | 前 en | 後 en |
| --- | --- | --- | --- | --- |
| 1 回目：要求の数（うちページ以外） | 197（194、すべて 200） | 126（123：200 が 45、304 が 78） | 271（268、すべて 200） | 129（126：200 が 45、304 が 81） |
| 1 回目：本文のバイト数 | 2,781 KB | 922 KB | 3,327 KB | 922 KB |
| 2 回目：要求の数 | 197（すべて 200） | 126（200 は `theme.json` の 1 本だけ、ほかは 304） | 271（すべて 200） | 129（200 は `theme.json` の 1 本だけ） |
| 2 回目：本文のバイト数 | 2,781 KB | 25 KB | 3,327 KB | 25 KB |
| 言葉の表の要求（1 回ぶん） | 30 | 1 | 60 | 2 |

- 後の 1 回目は、ログインの画面で読んだもの（言葉のまとめを含む）がすでに 304 になっている
- どちらもコンソールのエラーは 0 件（ログインの画面の、ログイン前の ping の 401 は数えていない。前から同じ）
- 2 回目にも 200 で読むのは `theme.json`（`no-store`）だけ
- エディションの道（エディションを 1 つ作り、`/e/2027/editor/` の ホーム → 記事一覧 → エディタ を 2 回）：コンソールのエラーは 0 件。2 回目はコードがすべて 304 で、200 はページ・API・`theme.json` だけ

**確かめていないこと**

- 本物のレンタルサーバー（LiteSpeed、前段のキャッシュ）の下での 304 と、前段が ETag を書き換える形（Apache の mod_deflate の `-gzip` は `test-apache.php` で確かめた）
- OPcache ありでの差（手元のイメージは OPcache が有効。1 本 約 2ms の中での差は測っていない）
- `classic-worker.mjs`（WordPress からインポートの Worker）：変える前も後も、Chromium で `new Worker(…, {type: 'module'})` が `node:fs` の読み込みで止まる（`words.mjs` が Worker の中を node と見なすため）。CSP とは関係なく、この変更の前からのこと（同じ確かめを変える前の入口でもして、同じ止まり方だった）。そのとき画面が Worker の無いときの道に戻るかは見ていない（→ 2026-12-22、段 4b で見た：`error` で主スレッドの道に落ち、変換は終わる。Worker でも言葉の表を読むようにする直しは admin-english.md §28.3）
- 前段の形で、前段のアプリが `/editor/words/<言語>.json` を通すか（通さなければ、画面はまとまりごとの読み方に戻る。`words-load.test.mjs`）

## 8. レンタルサーバーに置く（2026-11-30）

### 8.1 置き方

編集画面と公開サイトを**別のオリジンに分ける形（A）を勧める**。分けられない契約では、同じオリジンのフォルダに編集画面を置く（B）。

```
A（勧める）  https://cms.example.com/   編集画面の公開フォルダ：index.php と .htaccess だけ
             https://example.com/       公開サイトの公開フォルダ（WGE が書き出す）
             wge-<乱数>/                どちらの公開フォルダの外（例：public_html と同じ階層）

B            https://example.com/       公開サイトの公開フォルダ（WGE が書き出す）
             https://example.com/cms/   編集画面：index.php・.htaccess・wge-<乱数>/
```

- A を勧める理由：公開ページで動くもの（プラグインのスクリプト、無害化をすり抜けた何か）が、編集画面のオリジンに届かない（foundation.md §1）。Cookie はそのホストだけのもの（`__Host-`）で、公開サイトのページからの要求には付かない。CSRF の検査（§4.8）は、同じサイトの別のサブドメインからの POST も断る。サブドメインを足せる契約はこちら
- サブドメインの公開フォルダが、本体の公開フォルダの下にできる契約もある（`example.com/cms/` という道でも同じファイルが開ける）。そのときも、編集画面は `Host` を設定の値で確かめ、Cookie はホストだけのものなので、その道からは使えない（403）
- B は 1 契約 1 ドメインで分けられないとき。編集画面は `/cms` の下の道だけを読み、前置きを外してから表（§3）を引く。`/cms` と `/cms/` は `/cms/editor/` へ送る
- B ではパスキーを既定で使えない（2026-12-10、passkey.md §2.4）。公開サイトのページで動くスクリプトが、管理者の端末にパスキーで署名させ、セッションを別のブラウザに持ち出せるため。運営者が `sameOriginPasskeys` で許したときだけ使える。B では兄弟のサブドメインが `__Secure-wge-passkey` を植えられる。同じ名前の Cookie は 16 個まで照らすので、15 個までなら本人のログインは止まらないが、16 個以上植えられると止められる（乗っ取りにはならない。passkey.md §2.5）。A なら名前が `__Host-` で、どちらも起きない
- フォルダに置くときの Cookie は `Path=/cms/` で、名前は `__Secure-wge-session`（`__Host-` は `Path=/` が条件のため）。根に置くときは今までどおり `__Host-wge-session`
- **Cookie の Path は守りの境界ではない。** 同じオリジンのページは、`iframe` などを使えば Path の違う Cookie の付く要求も出せる。B で守りになるのは、公開ページでスクリプトを動かさないこと（§8.3）と、無害化（rendering.md §7）
- **B では、公開ページの枠に編集画面を入れさせない（2026-12-10）。** `Embed` の「このサイトのページ」は `/cms/editor/…` も書ける（形式は編集画面の場所を知らない）。編集画面のすべての答えが、同じオリジンのページの枠にも入らないと言う（§4.10）。形式は `.`・`..` の階層と `_wge` を断り、サイトの形では、サイトがサブフォルダにあっても埋め込みがサイトの外へ出ないようにした。ブログだけの形の `/x` はホストの根からのままなので、守りは見出しだけ（rendering.md §7.2）
- `siteDir` を編集画面の公開フォルダ（または WGE のフォルダ）と同じにすると、起動しない（503。理由はエラーログ）。公開サイトの区画が編集画面の区画に置き換わり、`index.php` が拒否されて画面から直せなくなるため。1 ドメインの契約で編集画面を根に置き、`siteDir` も同じ `public_html` にする間違いを止める
- WGE のフォルダ（本体・設定・データ）は、公開フォルダの外を既定にする。**名前は外に置くときも乱数（`wge-` と 16 桁）にし、フォルダと `data/` の両方に `.htaccess` の拒否を必ず入れる**（R7：置き場所にかかわらず。ロリポップでは外が別のドメインの公開領域になりうる）
- 外に置けない契約では、`--inside` で作った一式で WGE のフォルダを編集画面の公開フォルダの中に置く。そのときも中身は配られない（§8.2、§8.6）
- B で、編集画面と同じ場所を指すページ（サイトの形で書き出し先 `cms/index.html`）は公開できてしまう（`Api` は変えていない）。書かれるだけで、編集画面の `.htaccess` がすべてを `index.php` へ回すので見えず、編集画面も止まらない（§8.6）。サイトの形は WGE が書いていないファイルを上書きしない（site.md §4）ので、`index.php` と `.htaccess` は残る

### 8.2 .htaccess の 3 つの区画

`Htaccess.php` が書く。要件 §3.3 の決まり（ASCII だけ、Apache 2.4 の書き方、`php_value`・`php_flag` なし、`Options` は `-Indexes` だけ、目印 `# BEGIN WebGenEngine`〜`# END WebGenEngine` の区画だけを書き換える）に従い、テストで文字列を検査する。

| 区画 | 置く場所 | 中身 |
|---|---|---|
| 編集画面 | 編集画面の公開フォルダ | すべての要求を `index.php` へ（mod_rewrite）。`index.php` のほかの `.php`・`.phtml`・`.phar` など（大文字小文字を問わない）と、`.` で始まるファイルは拒否。`Options -Indexes` |
| 拒否 | WGE のフォルダと `data/` | `Require all denied`。さらに `<Files "*">` の中でも拒否 |
| 公開サイト | 公開サイトのフォルダ | スクリプトの拡張子と `.` で始まるファイルを拒否。`Options -Indexes`。見つからないときのページを公開しているあいだは `ErrorDocument 404 <サイトのパス>/404.html`（2026-12-09、site.md §11）。旧アドレスからの転送が働いているあいだは `RedirectMatch 301 ^<旧アドレス>/?$ <新しいアドレス>`（2026-12-11、redirects.md §4。ASCII のアドレスだけ、1,000 行まで）。mod_headers があれば、すべての答えに `X-Content-Type-Options: nosniff`（2026-12-10、下の項目） |

- 拒否の区画の `<Files "*">`：Apache は `<Files>` を、フォルダの行より後に当てる。そのため、上のフォルダの `<Files "index.php">` の許可が、下のフォルダの素の `Require all denied` に勝ってしまう（WGE のフォルダの中に `index.php` という名前のファイルがあれば動く）。下のフォルダ自身の `<Files>` は後から読まれるので勝つ。Apache で確かめ、外すとテストが落ちることも確かめた（§8.6）
- 公開サイトの区画は WGE が書く。同梱して手で置く方式にはしなかった（置き忘れると `.php` が動く）
  - 書く時：画面で最初の管理者を作ったとき、`--add-admin` と `--rebuild` を流したとき、公開・公開の取り消しのたび。管理者をどう作っても、何か公開すれば区画が入る
  - 設定 `siteHtaccess`（環境変数 `WGE_SITE_HTACCESS`）で決める。**既定の `'auto'` は、公開サイトのフォルダ（とその下）にスクリプトが 1 つも無いときだけ書く。** すでにある問い合わせフォームの PHP や、同じ `public_html` の下のほかのアプリを、知らせずに止めないため。スクリプトがあれば書かず、設置の画面と CLI がそのファイル（5 つまで）を挙げて知らせる。`true` はあっても書く（それらは止まる）、`false` は書かない
  - 探すときは、WGE のフォルダ・データのフォルダ・編集画面の公開フォルダ（入れ子の配置ではサイトのフォルダの中にある）を除く。リンクはたどらず、5,000 項目を超えたら「分からない」として書かない
  - 区画がすでにあれば、中身に関係なく書き直す（ずっと止めてきたものを、新たに止めるわけではない）
  - すでにある行は残し、区画だけを足すか書き換える。書きかけで 500 にならないよう、別名で書いてから名前を変える。書けなければ画面がそう言う
- B では、公開サイトの区画（`.php` の拒否）が編集画面のフォルダにも及ぶ。編集画面の区画の `<Files "index.php">` が後から読まれ、`index.php` だけを許す（§8.6）
- `ErrorDocument 404`（2026-12-09、site.md §11）：見つからないときのページを公開しているあいだだけ、区画に入れる。値はサイトの URL のパスからの根のアドレス（`/404.html`、`/fest/404.html`。ASCII だけ）。非公開に戻すと消える。書くのは区画を書くときと同じ（公開・公開の取り消し・最初の管理者・`--rebuild`・cron の公開）と、バックアップの復元のあと。`--add-admin` はページを知らないので、区画にある行を保つ
  - `siteHtaccess` が `false` のとき、`'auto'` で書かなかったとき（サイトにスクリプトがある）は書かない。404.html はあるが、Apache の 404 のまま
  - 区画の外に運営者自身の `ErrorDocument 404` があれば、それを勝たせ、WGE は書かない（公開の答えの `htaccess.notFound` が `operator`）
  - B では、サイトの `ErrorDocument` が `/cms/` にも効く。編集画面の答えは PHP が返すので、API の 404 は JSON のまま、エディタのファイルの 404 も編集画面のもの（Apache の試験で確かめた）
- `X-Content-Type-Options: nosniff`（2026-12-10、安全性レビューの指摘）：公開サイトのファイルは Apache がそのまま配るので、WGE の PHP の見出し（§4.10）は付かない。アップロードした画像・PDF の中身の検査は先頭の印と PDF の末尾だけなので、`GIF89a<?php…<html><script>…` のような多言語のファイル（polyglot）も `media/` に置ける。PHP は動かない（拒否の区画）が、nosniff が無いと、古いブラウザや一部の場面で HTML やスクリプトとして読まれうる。区画の最後に次の 4 行を入れた

  ```
  <IfModule mod_headers.c>
  Header unset X-Content-Type-Options
  Header always set X-Content-Type-Options nosniff
  </IfModule>
  ```

  - `<IfModule>`：mod_headers の無いサーバーでは読み飛ばされ、500 にならない（Apache の試験で mod_headers を外して確かめた。§8.6）。そのときは nosniff が付かないだけで、前と同じに配る
  - `always`：Apache 自身の答え（拒否の 403、`ErrorDocument` の 404 のページ）にも付ける
  - `Header unset`：B と C では編集画面のフォルダがサイトのフォルダの中にあり、この区画が編集画面にも効く。mod_php では PHP の見出し（`Standalone::HEADERS`）が `always` とは別の表に入るので、そのままだと `nosniff` が 2 本になる（試験では `nosniff, nosniff`）。既定の表から PHP の分を消し、1 本にする。外すと B と C の編集画面の試験が落ちることを確かめた。CGI・FastCGI（PHP-FPM）では、Apache の説明のとおりならスクリプトの見出しは `always` の表に入り、`set` が置き換えるので 1 本になる見込み（未確認）
  - 行の順序：Apache では 2 つの表は別々に処理されるので、順序は結果を変えない（入れ替えても試験は同じ結果）。`unset` を先にしたのは、2 行を上から 1 つの並びとして読むサーバー（LiteSpeed など。未確認）でも「消してから付ける」になり、1 本になるようにするため。逆の順序だと、そういうサーバーでは公開サイトに付かず、B と C では編集画面の PHP の分まで消える
  - **`Header` は `.htaccess` に `AllowOverride FileInfo` が要る。** `<IfModule>` はこれを守らないので、FileInfo が許されていないフォルダでは区画ごと 500 になる。同じ条件の `ErrorDocument`（site.md §11.5）や編集画面の `RewriteRule` が動く契約なら通る見込み。インストーラーは本物を書く前に同じ区画を使い捨てのフォルダで試すので、そこで止まる（installer.md §6、文言に `Header` を足した）。実機では未確認
  - 既にあるサイトの区画は、次に区画を確かめるとき（公開・公開の取り消し・最初の管理者・`--add-admin`・`--rebuild`・cron の公開・復元）に新しい中身に書き換わる（「区画がすでにあれば書き直す」の決まりのとおり。`'auto'` でサイトにスクリプトがあっても書き直す。運営者の行と `ErrorDocument` は残る）。それまでは古い区画のままで、nosniff は付かない。セキュリティの状態（security-status.md）は、古い区画もバイトどおりなら WGE のものとして「区画がある」と読む（`Htaccess::SITE_NOSNIFF` を除いた形。一部だけ欠けた区画は「書き換えられている」）
  - `'auto'` でサイトにスクリプトがあって区画を書かないとき（`skipped`）と、`siteHtaccess` が `false` のときは付かない。要るときは、運営者が区画の外に同じ 4 行を書く
  - 編集画面の区画には入れていない。編集画面の答えはすべて `index.php` を通る PHP の答えで、`Standalone::HEADERS` が付ける（エディタのファイルも同じ。A の `/editor/editor.mjs` で確かめた）。mod_rewrite が無いときの Apache の 403・404 には付かないが、中身は Apache の決まった文だけ
  - 画像・PDF の種類はサーバーの `mime.types` が拡張子で決める。`php:8.3-apache` では `jpg`・`png`・`gif`・`webp`・`pdf` のどれも拡張子どおりだった（§8.6）。`.svg` は置けない決まり（Media::FILE）
  - 前段の形では WGE は公開サイトを配らないので、静的配信の側で付ける（server.md §6.3）
- mod_rewrite が無いと編集画面は開かない（404）。そのときも、WGE のフォルダの中身は拒否の区画で配られない（§8.6）。対象の 6 社は `.htaccess` の書き換えが使える（調査メモ §2.2）が、実機では未確認（`tools/diagnose.php` で確かめる）

### 8.3 同じオリジンでのプラグインのスクリプト（foundation.md §5 の決定）

公開サイトが編集画面と同じオリジン（B）のとき、閲覧者のブラウザで動くスクリプト（`viewer-script`）を持つプラグインをどこまで許すか。

| 案 | 内容 | 良いところ | 困るところ |
|---|---|---|---|
| 1. 断る | 同じオリジンでは有効にできない | 初期設定のままで安全（R6） | 1 ドメインの契約では、一覧の絞り込みなどが使えない |
| 2. 運営者が設定で明示したときだけ許す | `settings.php` の `sameOriginScripts`（環境変数なら `WGE_SAME_ORIGIN_SCRIPTS=1`）。既定は 1 と同じ | 既定は安全。許すかどうかは、プラグインを置ける人（運営者）がファイルで決めるので、信頼の範囲が広がらない。画面に安全性を下げる設定を出さない（R6） | 許したサイトでは、スクリプトが管理画面と同じ権限で動く |
| 3. 警告だけ | 有効にするときに注意を出す | 手間が少ない | プラグインの不具合（書き手の書いた件の中身を危なく扱うなど）が、書き手から管理者への昇格になる。押せば通る警告は守りにならない |

**2 を選んだ**（既定は 1 と同じ）。

- 同じオリジンかどうかは、`siteUrl` のオリジンが編集画面のオリジンのどれかと同じかで決める。**`siteUrl` が無いときは、分かれていないとして扱う**
- **http と https の違い、前の `www.` の有無、ホスト名の末尾の `.` の有無だけの違いは、同じとして扱う（2026-12-09、安全性レビューの指摘）。** 1 つのホストがどちらも同じように配ることが多く、そのときサイトのページは編集画面のオリジンでも開けるため（例：編集画面 `https://example.com/cms/` とサイト `https://www.example.com/`）。ほかのサブドメイン（`cms.example.com`）・ポート・ドメインの違いは今までどおり別のオリジン。この置き方で同梱でないプラグインのスクリプトとアクセス解析を使うには、運営者が `sameOriginScripts` で許す。すでに有効なものは上の決まりのまま止めない（アクセス解析の値は残し、書かない）
- 判定は入口（`Standalone`）が、`POST /api/plugins/{id}/enable` の本文の `permissions` で行う。`Plugins::enable` は宣言とちょうど同じ権限を求めるので、`viewer-script` を持つプラグインを有効にする要求は、必ずそれを含む。断るときは 409 `same-origin` と理由。`Api` と `Plugins` は変えていない。無効にする道は断らない
  - 2026-12-12：すべてのページのスクリプト（`on: "all"`）の権限 `viewer-script-all-pages` は、`viewer-script` に**加えて**求める（plugins.md §8.6）。だから `viewer-script` で見るこの判定と `tools/plugin-dev.php` の判定は、そのまま `all` のプラグインにも効く
- **すでに有効なものが、設定の変更で同じオリジンになった場合は止めない**（有効にする瞬間だけを見る）。運営者が設定を変えるときは、管理者がプラグインの画面で無効にする。ページを書き直すときにスクリプトを外す形は、`Api`・`Plugins` に手を入れることになるので見送った（§8.7）
- 前段の形（server.md §6）は公開サイトを別のオリジンで配る前提なので、この決まりは単独の形の入口だけにある
- パスキーも同じ考えで、同じオリジンでは運営者が `sameOriginPasskeys` で許したときだけ使える（2026-12-10、passkey.md §2.4。判断は同じ `siteApart`）

**2026-12-09 の持ち主の決定**：同じオリジンの形でも、WGE に同梱され、中身のハッシュが同梱のものと一致するプラグインだけは有効にできる。第三者のプラグインは上のまま。

- 入口は、有効にする要求で `viewer-script` を求めるプラグインでも、`Plugins::isBundled` が真なら通す（`Standalone` に `Api` と同じ `Plugins` を渡す）。断るときの答えは前と同じ（409 `same-origin`）
- 書き出すとき（`_wge/plugins/<id>/` に写すとき）も、読むときに確かめたバイトだけを写す。同梱の id で中身が違うものは `held` にして何も出さない
- 上の「すでに有効なものは止めない」は、第三者のプラグインについては変えていない（止めるかは持ち主の判断を待つ。plugins.md §9.7）
- 詳しくは plugins.md §9

**Google アナリティクス（2026-12-09、analytics.md §4）**: Google のスクリプトも閲覧者のブラウザで動くので、同じ決まりにした。同じオリジンで `sameOriginScripts` が無ければ、画面から測定 ID を新しく決めると 422（`site-settings`、`key: analytics`）。前から決まっていた値（置き方が変わった、`settings.php` の値）は残すが書かない（同梱のプラグインの `held` と同じ考え方）。判断は同じ `$viewerScripts`。Search Console の確認の文字列はスクリプトではないので、どの置き方でも書く

**Google タグ マネージャー（2026-12-11、tag-manager.md §5）**: 同じ決まり（422 の `key: tagManager`、止めている値は残すが書かない）。コンテナを公開できる人は任意のスクリプトを入れられるので、断る理由はアナリティクスより強い。答えの `analyticsAllowed` を両方の欄に使う

### 8.4 画面からの最初の管理者

- 運営者が WGE のデータのフォルダに `first-admin.txt` を置き、合言葉（**20 文字以上**）を 1 行で書く。WGE は読むだけで、作らない
- `GET /api/setup` は、だれもいなくて合言葉のファイルがあるときだけ `open: true` を返す。ほかのことは言わない（ログイン前の ping は変えていない）
- 合言葉は `hash_equals` で比べる。BOM・改行（CRLF）・前後の空白は落とす（メモ帳で書かれることが多いため）。試行はログインと同じ制限に乗せる（鍵は `#setup`。利用者の名前になりえない）
- 「だれもいない」の確認と作成は、1 つの書き込みの錠（`BEGIN IMMEDIATE`）の中で行う。**合言葉を使えなくする本体は「だれかいる」こと**で、作ったあとはファイルが戻っても、だれも作れない。ファイルは消し、消せなければ画面がそう言う
- 作った人はそのままログインする（Cookie を渡す）
- URL を先に見つけた人は、合言葉を知らない限り何もできない。当てようとしても、ログインと同じ制限で止まる
- 手順は 2 段。まず合言葉だけを送ると、WGE のファイルが公開フォルダの中にあるときは、そのアドレスを返す（データのフォルダの `probe.txt`、`settings.php`、本体の PHP。`DOCUMENT_ROOT` から求める）。画面はそれらを**ブラウザから**取りに行き（Cookie なし・一意のクエリ付き）、どれも 403 か 404 のときだけ管理者の欄を出す（R7「利用者のブラウザから実際に試す」）。アドレスはフォルダの名前を明かすので、合言葉が合ったときだけ返す
- CLI の `--add-admin` は今までどおり使える（SSH のある契約、復旧用）

### 8.5 一式の作り方と設定

- **イメージではなく、ファイル一式にした**（`tools/build-rental.php`）。主な置き先は国内のレンタルサーバー（D1・R7）で、FTP で置くファイルが要るため。VPS や Docker には、同じ一式を Apache の下に置くか、`standalone-entry.php` を `php -S` で動かせば足りる
- `php tools/build-rental.php <出力先> [--inside] [--home=<公開フォルダからの道>]`。出力は `public/`（`index.php` と `.htaccess`）、`wge-<乱数>/`（`--inside` では `public/` の中）、`README.txt`。zip は作らない（拡張が要るため。フォルダのまま FTP で置ける）
- 入れるものは並べて決める（`Dockerfile` と同じ考え）。サーバーの PHP 11 個、ソースの部品（schema・既定のテーマ・CSS・JS 3 つ・PHP 3 つ）、エディタ（テストと `serve.mjs` を除く）、同梱のプラグインで、合わせて 55 ファイル（2026-12-02 にお問い合わせフォームの 5 つ（`Forms.php`、エディタの `forms-core.mjs`・`inquiries.html`・`inquiries.mjs`・`inquiries-core.mjs`）を足して 60。forms.md）
  - 2026-12-02：cron・予約・バックアップ（operations.md）の PHP 3 つ（`Schedules.php`・`Cron.php`・`Backups.php`）とエディタの 4 つを足した。サーバーの PHP は 14 個、一式は 65 ファイル（`README.txt` を含む。足す前の main では 58）。`settings.php` に `timeZone` と `backups`、`README.txt` に cron の登録の手順
  - 2026-12-09：サイトの設定・テーマ・型の画面（site-settings.md）のために、サーバーの PHP 3 つ（`Editions.php`・`SiteFiles.php`・`SiteAdmin.php`）を足した（エディタの `settings.html`・`settings.mjs`・`settings-core.mjs` はエディタのフォルダごと入る）。`settings.php` のひな形に「`siteName` から `sitePageType` までは空のままでよく、最初の管理者のあとに画面で決める」と書いた
  - 2026-12-09（analytics.md）：`settings.php` のひな形に `siteVerification`・`siteAnalytics`（空のままでよく、画面で決める。測定 ID は別のオリジンか `sameOriginScripts` のときだけ書く）、`README.txt` にその 2 行。足したファイルは無い（`Site.php` などの中）ので、`$server` と `Dockerfile` は変えていない
  - 2026-12-11（tag-manager.md）：`settings.php` のひな形に `siteTagManager`（空のままでよく、画面で決める。`siteAnalytics` と一緒には書けない）、`README.txt` にその 2 行。足したファイルは無い
  - 2026-12-11（updates.md）：`Updates.php` と、署名の検証の純 PHP 実装 `packages/sodium-compat/`（13 ファイル。2026-12-31 に、ML-DSA-87 の `packages/pqcrypto-compat/` 21 ファイルと `MlDsa.php` に入れ替えた）を足した。`index.php` のひな形に、試用中の版が致命的なエラーで止まったときに前の版へ戻す見張り、`settings.php` に `autoUpdate`、`README.txt` に更新の説明。更新のあとは `index.php` の `$home` が `wge-<乱数>/versions/<版>-<乱数>` を指し、`settings.php` とデータは `wge-<乱数>/` のまま（updates.md §4）
  - 2026-12-10（security-status.md）：サーバーの PHP 2 つ（`Integrity.php`・`Security.php`）を足した。一式を書き終えたあとで、WGE のフォルダに配ったファイルの SHA-256 の一覧 `checksums.json` を書く（形は security-status.md §4.1。インストーラーもこれを使う）。`README.txt` にその説明。`index.php` は最初に `Cache-Control` を送る。前段の形は使わないので `Dockerfile` は変えていない
- **入れないもの：`router.php`（だれでも保存・公開できる開発用）、`trusted-front.php` などの前段の形、テスト、fixtures、`run-*.sh`**
- `index.php` は最初に `display_errors` を切り、本体が無ければ素の 503 を返す（`require` の失敗の表示で、フォルダの名前やアカウントのパスが出ないように）。本体があれば `WGE_HOME` を決めて `standalone-entry.php` を読む
- 設定は `wge-<乱数>/settings.php`（配列を返す PHP。万一配られても中身は出ない）
  - `editorUrl`（`https://cms.example.com/` か `https://example.com/cms/`。オリジンとフォルダはここから決める）、`siteUrl`、`siteDir`、`siteName`、`blogTitle`、`siteLangs`（i18n.md §1。2026-11-30）、`siteNameEn`・`siteNameJa`（同じく i18n.md §1）、`sameOriginScripts`、`siteHtaccess`（§8.2）、`data`（既定は `wge-<乱数>/data`）
  - 足りなければ 503 で、理由はサーバーのエラーログに出る
  - 書き換えてから効くまで、数秒かかることがある（OPcache が `settings.php` を読み直すのは、既定で 2 秒ごと。`php:8.3-apache` で見た）
- CGI・FastCGI などで `getallheaders()` が無いサーバーでは、`$_SERVER` の `HTTP_*` と `CONTENT_TYPE` から見出しを組み立てる（`Standalone::headersFrom`）。無いままだと `Host` が空で、全部 403 になる
- SSH のある契約では `php <公開フォルダ>/index.php --rebuild` と `--add-admin` も使える（`index.php` 経由で同じ設定を読む）

### 8.6 確かめたこと（2026-11-30）

- `test-apache.sh`：一式を `php:8.3-apache`（Apache 2.4、mod_php）の中に 3 通りに置き、HTTP で取りに行った。rewrite ありで 68 件、mod_rewrite を切って 27 件が通過
  - **A**（編集画面 `localhost:8081`、公開サイト `localhost:8082`、WGE のフォルダは両方の公開フォルダの外）
    - `/` が `/editor/` へ。エディタと API が `index.php` 越しに `no-store, private` 付きで答える
    - 合言葉で管理者を作る（外にあるので、試すアドレスは無い）。Cookie は `Path=/`
    - 公開サイトのフォルダに前からある問い合わせフォーム（`contact.php`）：`'auto'` では区画を書かず、そのファイルを挙げて知らせ、フォームは動き続ける。公開しても止まらない
    - 運営者が `siteHtaccess` を `true` にし、`php <公開フォルダ>/index.php --rebuild` を Web サーバーの利用者で流す → 区画が書かれ、フォームは 403。`index.php --add-admin` も標準入力のパスワードで通り、その人がログインできる
    - 公開して、公開サイトのオリジンから取れる。`.htaccess`・フォルダの一覧は拒否。`index.php` を名指しすると 403
    - プラグインのスクリプトは有効にでき、公開サイトから配られる
  - **B**（1 つのオリジン `localhost:8083`、サイトが根、編集画面が `/cms/`、WGE のフォルダはその中）
    - `/cms` → `/cms/` → `/cms/editor/`
    - WGE のフォルダの sqlite・監査ログ・合言葉・プラグイン・設定・PHP・フォルダそのものは 403 か 404
    - 合言葉（BOM と CRLF 付きで置いた）で試すアドレスが返り、どれも拒否。Cookie は `Path=/cms/`
    - 公開サイトの区画が書かれたあとも `cms/index.php` だけは動く。サイトと `/cms/` の `.php`・`.phtml`・`.PHP`、WGE のフォルダの `index.php` は動かない
    - 根で公開ページが取れる。プラグインのスクリプトは 409 `same-origin`。運営者が `sameOriginScripts` を `true` にすると有効にでき、スクリプトが配られる
    - 設置のあとに公開サイトの根に置かれた `.php`・`.phtml` は動かない（設置のときは、編集画面のフォルダを除けばスクリプトが無かったので区画を書いた）
    - `cms/index.html` を書き出し先にしたページを公開しても、`/cms/` は編集画面へ送り、ページは見えない
    - （2026-12-10）`/cms/editor/login.html` を埋め込んだページを公開でき、`<iframe src="cms/editor/login.html">` が書き出される。`/cms/editor/…`・`/cms/api/…`・`/cms/` の答えは、ログインの前もあとも `X-Frame-Options: DENY` と `frame-ancestors 'none'`。同じ形（ポート 8651、2 段階認証は任意）を Playwright の Chromium で開き、直す前はログイン中の管理者の編集画面と ping の答えが枠に出ること、直したあとは 4 つの枠がどれも断られて空になること（コンソールに `frame-ancestors` の違反）を見た
  - **C**（編集画面 `localhost:8085` の公開フォルダが、公開サイト `localhost:8084` の公開フォルダの中の `cms/`。WGE のフォルダはその隣＝サイトの公開フォルダの中。サブドメインがこうなる契約の形）
    - サイトのアドレスから WGE のフォルダ（sqlite・合言葉・設定・PHP・フォルダそのもの）は 403 か 404。そこに置いた `index.php` も動かない
    - サイトのアドレスで `/cms/`・`/cms/editor/`・`/cms/api/ping` を開いても、編集画面としては答えない（`Host` が違う）
    - 設置：編集画面の公開フォルダの外なので試すアドレスは無い。サイトの区画は書かれる（編集画面と WGE のフォルダはサイトのスクリプトとして数えない）。その下でも編集画面は動き、公開ページがサイトのアドレスに出る
    - `siteDir` を編集画面の公開フォルダにすると 503 になり、編集画面の区画は残る。戻すと開く
  - **mod_rewrite なし**：編集画面は 404。B と C の WGE のフォルダの中身（sqlite・`probe.txt`・プラグイン・設定・PHP・`.htaccess`）は 403。どこの `.php` も動かない（A のフォームは区画を書いたあとなので 403）。公開サイトはそのまま配られる
- `.htaccess` の規則を弱めた複製（拒否を許可に、サイトの区画のスクリプト拒否を外す、編集画面の区画の拒否を外す、拒否の区画の `<Files "*">` を外す）で、それぞれテストが落ちることを確かめた。最後のもので §8.2 の「`<Files>` が勝つ」穴を見つけて直した。これは配置を 3 通りにして `siteHtaccess` を足す前の試験で回した
- `test-standalone.php`：359 件（PHP 8.3.36・8.5.12）。§9 のものに加えて次を確かめた
  - フォルダと編集画面のアドレスの読み方、`siteUrl` が同じオリジンか、`$_SERVER` からの見出し
  - `.htaccess` の区画の規則と書き換え。`siteHtaccess` の 3 つの値（`'auto'` はサイトのスクリプトを大文字の拡張子も見つけて書かない・除くフォルダ・区画があれば書き直す）。最初の管理者のあとで区画を消しても、公開で戻る。編集画面のフォルダには書かない
  - フォルダの下だけを読むこと、転送、Cookie の名前と Path
  - 合言葉：ファイルが無い・短い・BOM と CRLF・違う・合う・作ったあとはファイルを戻しても作れない・制限
  - 同じオリジンでのスクリプトの拒否と、分かれているときの許可
- 前からの `test.php`：677 件（main の #36 を取り込んだあと。PHP 8.3.36・8.5.12）が中身を変えずに通過。JS：エディタ 128 件、共通テストデータ 210 件
- アプリ内のブラウザで B を開いた
  - `/cms/` → ログイン画面に「まだ管理者がいません。最初の管理者を作る」
  - 違う合言葉で「合言葉が違います」。正しい合言葉で「WebGenEngine のファイル（3 つ）が、ブラウザから読めないことを確かめました」
  - 名前とパスワードを入れて「できました」（管理者・合言葉のファイルを消した・公開サイトの `.htaccess` を書いた）
  - エディタで見出しを書き換えて公開 → `http://localhost:8083/` に出る
  - プラグインの画面で有効にしようとすると理由が出て、無効のまま
  - ログアウト
- 最後の変更（`siteHtaccess`・取得の 2xx の判定・文言）のあとで、もう一度ブラウザで設置の画面を開いた
  - A：合言葉のあとに「WebGenEngine のフォルダは、この編集画面の公開フォルダの外にあります（…）」、作ったあとに「公開サイトのフォルダにスクリプトがある（contact.php）ため、止めないよう .htaccess の区画を書きませんでした…」
  - B：合言葉のあとに「公開フォルダの中に置いた WebGenEngine のファイル（3 つ）が、ブラウザから読めないことを確かめました」
- 確かめていないこと
  - レンタルサーバーの実機（6 社とも）、LiteSpeed（ConoHa・mixhost）
  - FastCGI・CGI の下（`getallheaders()` の無い経路は、テストで値を渡しただけ）
  - 前段のキャッシュ・WAF。HTTPS（`Secure`・`__Secure-` はテストで属性を見ただけ）
  - `DOCUMENT_ROOT` が公開の道と合わない置き方（ユーザーごとのフォルダ・別名など）。試すアドレスがずれると、読めても 404 に見えうる
  - C をブラウザで開くこと、A でエディタを使うこと（設置の画面だけ開いた。ほかは HTTP の試験）
- CI（GitHub Actions）：`apache` の段（`php:8.3-apache` のコンテナ）を含め、JS・PHP 8.3・8.4・8.5 がすべて通過（PR #35）
- **nosniff（2026-12-10、§8.2）**：`test-apache.sh` を 3 段にした。`php:8.3-apache` は mod_headers が既定で無効なので、それまでの試験は「mod_headers なし」で回っていた
  - 件数は main（#95 のセキュリティの状態）を取り込んだあとのもの
  - mod_rewrite と mod_headers あり（243 件）
    - A：区画を書かない間（サイトのフォーム）は、サイトに nosniff が付かない。`siteHtaccess` を `true` にして `--rebuild` すると、ページとフォームの拒否（403）に付く
    - A：`media/` に直に置いた多言語のファイル 5 つ（各形式の先頭の印のあとに `<?php…?><html><script>…`）が、拡張子どおりの種類（`image/jpeg`・`image/png`・`image/gif`・`image/webp`・`application/pdf`）・nosniff で、中身のまま配られる（PHP は動かない）
    - A：編集画面の `/editor/`・`/editor/editor.mjs`・`/api/ping` は nosniff が 1 本で、`Cache-Control: no-store, private` のまま
    - B：サイトのページ・`style.css`・拒否した `evil.php`（403）、サイトの区画の下にある `/cms/editor/`・`/cms/editor/editor.mjs`・`/cms/api/ping` が、どれも nosniff を 1 本だけ付ける（編集画面は `no-store, private` のまま）。見つからないときのページ（404）とアップロードした画像（`image/png`）にも付く
    - C：サイトと、その中の編集画面に 1 本
    - D：アップロードした PDF（`application/pdf`）と画像（`image/png`）、サイトのページに付く
    - 試験の `http()` は、同じ名前の見出しが 2 本あれば `nosniff, nosniff` と読む（それまでは後の値で上書きしていた）。区画から `Header unset` を外した複製で、B と C の編集画面の 4 件が `nosniff, nosniff` で落ちることを確かめた
  - mod_headers を外す（mod_rewrite あり。19 件）：A〜D のサイト・`style.css`・404 のページ・多言語のファイルが 500 にならずに配られ、Apache の nosniff は無い。スクリプトは拒否のまま。編集画面（A・B・C・D）は PHP が付ける nosniff が 1 本
  - mod_rewrite も外す（50 件）：前と同じ
  - 区画の 2 行の順序（`unset` が先か後か）を入れ替えても、3 段の結果は同じだった
  - `test-notfound.php`（82 件）：区画のバイト列、2026-12-10 より前の区画（`ErrorDocument` と運営者の行つき）が、`'auto'` でサイトにスクリプトがあっても書き直され、両方が残ること、`false` では古いまま。`test-standalone.php`（686 件）：`Header` の行が `<IfModule mod_headers.c>` の中にしか無いこと。`test-security.php`（200 件）：古い区画（404 のページの行の有無とも）は「区画がある」、nosniff の行が 1 つ欠けた区画は「書き換えられている」（受け入れる処理を外すと落ちることを確かめた）。`test-installer.sh`：192 件と古い PHP の 1 件が通過（PHP 8.3.36）
  - 確かめていないこと：PHP-FPM・CGI の下で 1 本になるか、LiteSpeed の読み方、`AllowOverride` に FileInfo の無いサーバー、レンタルサーバーの実機

### 8.7 まだのこと（置き方）

- 実機での確かめ（`tools/diagnose.php` の結果と合わせる）。LiteSpeed の `.htaccess` の読み方
- R7 のインストーラー（FTP でファイルを 1 つ置き、画面の指示に従う。本体の取得と診断）。いまは一式を FTP で置き、`settings.php` を書き、合言葉を置く
  - 2026-12-09：`tools/build-installer.php` が、この一式を埋め込んだ 1 ファイル `wge-install.php` を作る（installer.md）。FTP での確認（名前の変更）・診断・置き場所・ブラウザからの確かめ・展開と照合・`settings.php` と `first-admin.txt` を書き、§8.4 の画面に渡す。一式を FTP で置くこの節の手順は、インストーラーが使えないときの代わりの手順として残す
- cron（予約投稿・自動更新・自動バックアップ）。MySQL・MariaDB（SQLite が使えない契約）
  - 2026-12-02：cron（`index.php --cron`）・予約投稿・自動バックアップと復元を入れた（operations.md）。残りは自動更新
  - 2026-12-11：自動更新を入れた（updates.md、#129。本番の鍵が無いので、今は取りに行かない）。2026-12-12：MySQL・MariaDB の層・表の目録・バックアップの形を入れた（mysql.md、#169・#177・#184）。同じ日に、入口が `settings.php` の MySQL・MariaDB を受けるようにし（`Db::NOT_YET` を外した）、インストーラーも MySQL を選べるようにした（§8.8）。レンタルサーバーの実機では確かめていない（持ち主の決定、mysql.md §7.1）
- 設定の変更で同じオリジンになったとき、有効なスクリプトを止めること（§8.3）。2026-12-09 に、同梱の id で中身が違うものだけは止めるようにした（`held`、plugins.md §9）。第三者のものは持ち主の判断を待つ
- `settings.php` を画面から書くこと（いまは運営者がファイルを書く）
- ブラウザからの取得の確かめ（§8.4）は、WGE のフォルダが編集画面の公開フォルダの中にあるときだけ働く。入れ子の契約で既定の `../wge-…` が本体の `public_html` の中に入るとき（C）は試すアドレスが無く、守りは拒否の区画だけ（Apache の試験の C で確かめた）
- ~~`'auto'` で区画を書かなかったことを、設置のあとにも画面で知らせる道~~ → 2026-12-10 に管理者の画面「セキュリティ」の項目にした（security-status.md §3 の `site-scripts`）

### 8.8 MySQL・MariaDB に保存する（2026-12-12。mysql.md）

SQLite が使えない契約や、データをデータベースのサーバーに置きたいときに使う。対応する版は MySQL 8.0.17 以上と MariaDB 10.5 以上（mysql.md §7.1）。レンタルサーバーの実機ではまだ確かめていない（CI の MySQL 8.0・8.4、MariaDB 10.5・10.11 で確かめている）。

**設定**：インストーラーで MySQL・MariaDB を選ぶと、接続を確かめてから `settings.php` に書く（SQLite が使えないサーバーでは、MySQL・MariaDB だけを選べる）。手で書くときは、データベースとユーザーをサーバーの管理画面で作ってから、`wge-<乱数>/settings.php` に次を足す（値は例）。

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

- パスワードが入るので、書いたら `chmod 600 settings.php` で持ち主だけが読めるようにする（同じ機械のほかの利用者から読まれないため。インストーラーも 600 で書く）
- `prefix`（表の名前の前置き）は、英小文字で始まる英小文字と数字（12 文字まで）のあとに `_`。`wgck` で始まるものは使えない（版の更新の確かめが使う）。同じデータベースにほかの WebGenEngine があるときは、別の前置きにする
- 表は、最初に開いたときに作る。版が変わったときも、足りない表と列を足す
- **TLS**：データベースが別の機械にあり、TLS で繋ぐときは、`'ssl' => ['ca' => '/path/to/ca.pem', 'verify' => true]` を足す（`ca` はサーバーの証明書を確かめる CA のファイル。`verify` は既定で true）。インストーラーの画面には欄が無いので、設置のあとに書き足す
- つながらないとき、画面と API は 503 で「保存先のサーバーに接続できませんでした」とエラーの番号だけを返し、cron はエラーで終わる。管理者の画面「セキュリティ」に、最後につながらなかった時刻と番号が出る（security-status.md）

**バックアップ**：MySQL・MariaDB では、バックアップは表ごとの行（`data/backups/<id>/tables/<表>.jsonl` と `manifest.json`）になる。戻すのは今までどおり管理者の画面「バックアップ」から。

**移設と手での復元**：MySQL・MariaDB では、データがフォルダの外にあるので、フォルダの写しだけでは移せない（R7 の「フォルダのコピーで移設」は SQLite のときだけ）。代わりに、コマンドで表の行を書き出して入れる（SSH のある契約で。`index.php` は公開フォルダのもの）。

1. 移す元で `php index.php --db-export <書き出し先>`。書き出し先には、**データのフォルダの中**に新しく作るフォルダの場所を渡す（例：`<WGE のフォルダ>/data/export`。データのフォルダは公開されず、書き出すものと同じ秘密をもう持っているので、そこに置いても守りは変わらない）。すでにあるフォルダ・公開サイトの中とその上の公開フォルダらしい名前（public_html など）の下は断るが、名前で見るので、ほかの名前の公開フォルダ（`docs` など）の中は断れない。中に `wge-export-<乱数>/` を作り、その場所を言う。利用者・2 段階認証の秘密・お問い合わせの中身を含むので、データのフォルダと同じく守り、移し終えたら消す
2. 移す先に WebGenEngine を置き（インストーラーか §8.5 の一式）、`settings.php` を書く。SQLite から MySQL へ、MySQL から SQLite へ、サーバーからサーバーへのどれも同じ手順
3. 移す先で `php index.php --db-import <wge-export-…のフォルダ>`。表にもう行があれば断る。置き換えるときは `--replace`（利用者と 2 段階認証も置き換える）。入れるのは表の行だけなので、写真などのファイルとサイトのフォルダは別に写す。入れたあと `php index.php --rebuild` でページを書き出し直す。`--db-import` が受けるのは書き出し（`--db-export` が作ったもの）だけで、バックアップのフォルダを渡すと断る（2026-12-12、独立のレビューの中：バックアップを `--replace` で入れると、そのあと無効にした利用者・変えたパスワード・取り消したプラグインの承認まで戻ってしまうため）

**画面が開けないときの手での復元**：`php index.php --restore-backup <バックアップの名前>`（名前は `data/backups/` のフォルダの名前。例：`20261212-030000-auto`）。画面「バックアップ」の「戻す」と同じことをする：戻す前の状態をバックアップに取り、ページなどの表を戻し、利用者・ログイン中の端末・2 段階認証・プラグインの承認などは今のまま残し（`Backups::KEPT`）、時刻の過ぎた予約を落とし、公開フォルダの `media/` から無くなった写真を戻し、ページを書き出し直す。SQLite でも MySQL でも同じ。結果は監査の記録（`/command-line/restore-backup`）に残る。コマンドラインで戻すと、作られるファイル（戻す前のバックアップ、書き出し直したページ）の持ち主は、コマンドを動かした利用者になる。コマンドラインと Web サーバーで利用者が違うサーバーでは、あとで画面から書き換えられないことがあるので、Web サーバーと同じ利用者で動かす（cron と同じ。見直しの情報、2026-12-12）。

SQLite のときは、今までどおりバックアップの `wge.sqlite` を手で置き直すこともできる（operations.md §3.2）。

## 9. 確かめたこと（ログインと役割、2026-11-30）

- `test-standalone.php`：PHP 8.3.36 と 8.5.12 で 298 件が通過。内訳は、`WGE_ORIGIN` の読み方、パスワードの規則（72 バイト・全角 24 文字）、利用者を作る・重ねない・一覧にハッシュを出さない、ログインの成功と失敗（無い名前・無効でも同じ答え）、Cookie の属性、保存するのはトークンのハッシュだけ、作り直し、名前ごと・全体の制限と窓、長すぎるパスワード、無操作 2 時間・絶対 12 時間・使った時刻の間引き、CSRF（見出し・型・Origin・Sec-Fetch-Site・Host）、**表の全行を 4 つの立場（ログイン前・書き手・編集者・管理者）で**（期待値は表から作らず手で書いた）、表に無い道 19 通りの 403、道の形の 404、`Api` の道がすべて表にあること、役割ごとの編集と公開、プラグインの道、利用者の管理（役割の即時反映・再設定と無効化でセッションが消える・自分には使えない・最後の管理者）、自分のパスワード、ログアウト、変更の記録、CLI（`--add-admin`・引数のパスワードを受けない・`--rebuild`）
- 規則を 1 つずつ壊した複製（公開を `edit` に、題名の行の公開中の扱いを外す、利用者の管理を `publish` に、Origin の照合を外す、作り直しを外す、最後の管理者の検査を外す、名前ごとの制限を外す、無操作の期限を外す）で、それぞれテストが落ちることを確かめた
- 前からの `test.php`：584 件（PHP 8.3.36・8.5.12）が中身を変えずに通過。JS：エディタ 103 件（`session.test.mjs` 4 件を含む）、共通テストデータ 207 件
- アプリ内のブラウザ（Chromium）で `run-dev-standalone.sh` の入口を開いた
  - `/editor/` を開くと `login.html#next=index.html` へ。違うパスワードで「名前かパスワードが違います」、パスワードの欄が空になる
  - 管理者でログイン → エディタに戻り、ツールバーに「admin（管理者）」「ログアウト」。見出しを書き換えて自動保存 → 公開 →「公開しました」。書き出された `site/index.html` に書き換えた見出しがあり、`audit.jsonl` にログインの失敗（`actor` 空）・成功・load・draft・publish が並ぶ
  - `account.html` で書き手を足す（`Writer` と打って `writer` になる）。自分を編集者にしようとすると「管理者が 1 人もいなくなるため…」が出て、選択が管理者に戻る
  - ログアウト → ログイン画面。ping は 401
  - 書き手でログイン（Enter で送る）→「公開」のボタンが出ない。下書きは保存される。履歴の「非公開に戻す」が出ない。直接 `publish` を送ると 403 `need: publish`。公開のファイルは変わらない。記事の一覧の「非公開に戻す」と「プラグイン」も出ない。`account.html` に利用者の管理が出ない。短いパスワード・違ういまのパスワードの言葉が出る
  - 書き手のセッションを裏で切ってから書き換える →「サーバーが保存を受け付けませんでした」とツールバーの「ログインの期限が切れました。［ログインし直す］」。書いた内容は画面に残る。押して窓でパスワードを入れる →「ログインし直しました」「保存しました」
  - `account.html` を 375px で開き、横スクロールが出ないこと
- ログインの無い形が変わらないこと：`run-dev.sh`（`router.php`）の入口をアプリ内のブラウザで開き、ログイン画面へ飛ばない・ツールバーに名前とログアウトが出ない・「公開」が出て公開できる・履歴と記事の一覧の「非公開に戻す」が出ることを確かめた
- 確かめていないこと
  - 実際の HTTPS の逆プロキシの後ろ（`Secure` と `__Host-` はテストで属性を見ただけ）
  - `--add-admin` を端末から打つとき（文字を出さない・2 回聞く。テストは標準入力を流し込む形だけ）
  - 管理者の画面からの再設定・無効化・自分のパスワードの変更の成功（サーバーのテストでは確かめた。画面では断られるときの言葉だけ）
  - エディタの画面からのログアウト（画面で押したのは `account.html` のログアウトだけ）
  - 期限の 2 時間・12 時間を実時間で待つこと（テストは時計を差し替えた。画面の期限切れは、セッションを裏で切って確かめた）
  - `.claude/launch.json` の `editor-standalone` からの起動（Bash から同じスクリプトで起こした）、`localhost:8770` で開くこと
  - ブログ・サイト・プラグインのある形での単独の画面（サーバーのテストではプラグインの道を確かめた）
  - 前段の後ろ（`trusted-front.php`）での画面（ログインの無い形は `router.php` で見た。エディタの JS は同じ）
- CI（GitHub Actions）：JS と PHP 8.3・8.4・8.5 の段がすべて通過（PR #33）

## 10. 2 段階認証とログイン中の端末（2026-12-02）

要件 R6「管理画面のログインは passkey または 2 段階認証を既定にする」のうち、2 段階認証（スマートフォンの認証アプリに出る 6 桁の数字。TOTP）を入れ、既定で必須にした。passkey はまだ。あわせて、§7 の「自分のセッションの一覧と、ほかの端末をすべてログアウト」も入れた。

### 10.1 作り

| ファイル | 役目 |
|---|---|
| `Accounts.php` | 表を 4 つ足した。`second_factors`（使っている鍵・最後に通った時間の刻み・続けて間違えた数・前回の正しいコードまでの間違いの数・設定の途中の鍵）、`recovery_codes`（予備のコードのハッシュと使った時刻）、`session_info`（セッションを開いたブラウザ、開くときに 2 段階目を通ったか、本人であることを確かめ直した時刻）、`operator_files`（運営者が置いたファイルを処理した記録）。既存の表は変えていない |
| `Standalone.php` | 道（§3 の表に足した）、必須のときの門、ログインのコード、自分の設定と端末、管理者による取り外し、運営者のファイル |
| `standalone-entry.php` | 設定 `secondFactor`（`WGE_SECOND_FACTOR`）、`--reset-2fa <名前>`、`reset-second-factor.txt` |
| `editor/qr.mjs` | QR コードを作る（バイトの形式、誤り訂正 M、版 1〜10 で 213 バイトまで）。利用者のブラウザの中で作るので、鍵をほかのサーバー（QR の画像を作るサービスなど）に渡さない |
| `editor/login.*`・`session.mjs`・`account.*`・`setup.mjs` | ログインのコードの欄、ログインし直す窓のコード、設定の画面と予備のコード、端末の一覧、利用者の管理の「2 段階認証を外す」 |

### 10.2 ログイン

- TOTP（RFC 6238、HMAC-SHA-1、6 桁、30 秒）。認証アプリの既定に合わせた。前後 1 つずつの刻み（±30 秒）まで受ける
- **1 度通った刻みと、それより前の刻みのコードは受けない**（肩越しに見たコードの使い回しを防ぐ）。予備のコードは 1 回だけ。どちらも書き込みの錠の中で確かめて書くので、同じコードを同時に送っても通るのは 1 つ
- 流れ：名前とパスワード → 正しく、その人が 2 段階認証を設定していれば 401 `code-needed`（セッションは作らない）→ 画面がコードの欄を出し、名前・パスワード・コードをもう一度送る。途中の状態をサーバーに残さない
- `code-needed` はパスワードが正しいときだけ。間違いなら、コードの有無にかかわらず今までどおり `login-failed`
- **試行の数え方。** コードの間違い（`code-failed`）は、パスワードの間違いと同じく名前ごと 5 回・全体 100 回／15 分に数える（§4.4）。パスワードが正しいだけでは、その名前の失敗を消さない（消すと、コードを当てに行くたびに数え直しになる）。コードまで正しくて初めて消す。パスワードが正しくコードの無い要求（`code-needed`）は数えない（送った人が知っていること以上は何も分からない）
- **セッションごとの印。** セッションを開くときに 2 段階目を通ったかを `session_info.second` に残す。2 段階認証を設定している人のセッションで、印の無いものはセッションとして扱わない（消す）。設定の有効化と同時に送られたパスワードだけのログイン（有効化の前に「設定していない」と読み、後でセッションを書いたもの）が、コードなしで全権になるのを防ぐ（独立レビューの指摘）。自分のパスワードの変更で作り直すセッションは、呼んだセッションの印を引き継ぐ（それより強くしない）
- **続けて間違えたら止める。** 試行の制限は総当たりを遅くするだけで止めない（名前ごと 15 分に 5 回なら、1 年で当たる見込みは約 4 割）。コードを続けて 10 回間違えたら、認証アプリのコードは受け付けず（正しくても 423 `code-locked`）、予備のコードだけを受ける。正しいコードで数を 0 に戻す。管理者・CLI・運営者のファイルで外せば消える。代わりに負うもの：パスワードを知る人は、本人のアプリのコードを止められる（本人は予備のコードでログインする）。止まったときの言葉は、パスワードが知られているおそれと、ログイン後にパスワードを変えることも伝える。ログイン画面はコードの欄のまま（予備のコードを入れる）
- 正しいコードが通ったとき、その前に続いた間違いの数を `missed` に残す。自分のアカウントの画面に「前回ログインするまでに、コードの間違いが N 回ありました。心当たりが無ければ、パスワードを変えてください」と出す（9 回で止めて本人のログインを待つ、慎重な当て方に本人が気付けるように。独立の再レビューの指摘）
- 変更の記録（§4.9）：パスワードが違うときは今までどおり空の `actor`。パスワードが正しい後（`code-needed`・`code-failed`・`code-locked`）は名前で残す（名前の欄がパスワードである恐れが無いため。漏れたパスワードの試しが記録で分かる）

### 10.3 必須（既定）

- 設定 `secondFactor`（`settings.php`）・`WGE_SECOND_FACTOR`：`required`（既定）か `optional`。開発用の `run-dev-standalone.sh` だけは、テストがパスワードだけでログインできるよう `optional` にした（`env WGE_SECOND_FACTOR=required` で必須にできる）
- `required` で 2 段階認証を設定していない人は、パスワードでログインできるが、使えるのは「だれでも」と「ログインしていれば」の道（自分のアカウント・自分のパスワード・2 段階認証の設定・自分の端末・ログアウト）だけ。ほかは 403 `enroll`。ping も 403 `enroll`（名前と役割だけで、サイトのことは返さない）
- エディタの各画面は、ping が `enroll` なら `account.html#second-factor` へ送る。ログイン画面も、ログインの答えの `enroll: true` で同じ所へ送る
- 画面からの最初の管理者（§8.4）も同じ。作った直後の画面のリンクが「2 段階認証を設定する」に変わる。`--add-admin` も、次に設定が要ることを出す
- `optional` では各人が選ぶ。設定した人は、`optional` でもコードが要る。外すにはパスワードが要る。`required` では本人は外せない（設定し直しはできる）
- **`optional` で設定していない人への勧め**（2026-12-12。推奨で決定）
  - ping の答えの `account` に `secondFactor: "suggested"` を足す。`optional` で、その人が 2 段階認証を設定していないときだけ。`required` では足さない（`enroll` で求めるため）。ログインの答えや、前段の形の ping には足さない
  - エディタの各画面は、ツールバーの名前の前に「2 段階認証を設定する」のリンクを出す（`account.html#second-factor` へ。`session.mjs` の `showAccount`）。リンクの説明（`title`）は「2 段階認証が未設定です。設定すると、パスワードが知られてもログインされにくくなります。」。閉じる操作は無い。設定すれば消える
  - アカウントの画面はツールバーに出さず、2 段階認証の欄の状態を「未設定です。パスワードが知られてもログインされにくくなるよう、設定をおすすめします。」にする

### 10.4 設定と予備のコード

- 「設定する」で新しい鍵（20 バイト＝160 ビット。base32 で 32 文字）を作り、「設定の途中」として持つ。画面に QR コード（`otpauth://totp/WebGenEngine (編集画面のホスト):名前?secret=…&issuer=…`。長いホスト名でアドレスが QR コードに入らない 213 バイトを超えるときは、ホストを外して `WebGenEngine` だけにする）と、手で入れるキー（4 文字ずつ）と、スマートフォンで開いているとき用の `otpauth://` のリンクを出す。QR コードは白地に黒で描く（画面の色に関係なく読めるように）
- 有効にするには、アプリのコードと**いまのパスワード**の両方が要る（開いたままの画面を使った人に、その人のアプリを登録されないため）。パスワードの照合はログインと同じく数える。パスワードが正しくコードが違うときは数えない（鍵はその人が受け取ったばかりのもので、当てる意味が無い）
- **すでに設定している人が変えるとき**（別のスマートフォンへの設定し直し・予備のコードの作り直し・`optional` での取り外し）は、パスワードに加えて**いまの 2 段階認証のコード**（アプリの 6 桁か予備のコード）も要る（409 `current-code-failed`）。パスワードと開いたままの画面だけで、乗っ取りを長引かせられないように（独立レビューの指摘）。スマートフォンを無くした人は予備のコードで設定し直す
- 設定の途中の鍵は 15 分で使えなくなる（`no-pending`。はじめからやり直す）
- 有効にするときは、新しいコードと期限を先に確かめ、いまのコードを使うのはそのあと（同じ書き込みの錠の中）。新しいアプリの 6 桁を打ち間違えても、いまのコードに入れた予備のコードは減らない
- 2 段階認証を設定している人は、**自分のパスワードの変更にもコード**が要る（開いた画面とパスワードだけで、本人を締め出せないように）
- 有効になるまで、前の鍵（あれば）はそのまま使える。途中でやめても締め出されない。サーバーの時計が大きくずれていれば、ここで通らずに止まる（ログインできなくなる前に分かる）
- 有効にすると、その人のほかのセッションをすべて終える（2 段階認証なしで開いたものだから）。この画面には新しいセッションを渡す
- 予備のコード：10 個。英小文字と数字の 10 文字（`xxxxx-xxxxx`、50 ビット）。SHA-256 のハッシュだけを持つ。表示は 1 回だけで、画面に「コピー」「ファイルに保存」「印刷」（2026-12-12 に足した。下）があり、「控えました」を選ぶまで閉じられない。作り直す（パスワードが要る）と、前のものはすべて使えなくなる。残りが 3 個以下になると画面が知らせる
- **予備のコードの印刷**（2026-12-12。推奨で決定）：予備のコードを出した画面（作った直後の 1 回だけ。今までどおり）の「コピー」「ファイルに保存」の隣に「印刷」を置く
  - 印刷用の紙面は、ページの最後の印刷専用の欄（`#recovery-sheet`）。画面には一度も出さず（`display: none`）、印刷のときはこの欄だけを出す（`@media print`）。中身は「WebGenEngine のバックアップコード」の見出し、編集画面のホスト・名前・発行日、使い方、コード 10 個
  - 欄を埋めるのは「印刷」を押したときと、コードが出ている間にブラウザの印刷（Ctrl+P・メニュー）を使ったとき（`beforeprint`。同じ紙面になる）だけ。印刷の窓が閉じたら空にする（`afterprint`。`print()` から印刷の前に戻るブラウザがあるので、その直後には空にしない）。「閉じる」とページを離れるとき（`pagehide`）も空にする
  - 新しいページやアドレスを作らない（別の窓・`blob:`・アドレスの `#` を使わない）ので、ブラウザの履歴に残らない。ブラウザが紙の上下に印字するタイトルとアドレスは、アカウントの画面のもの（「アカウント – WebGenEngine」、`account.html#second-factor`）で、コードを含まない
  - コードは POST の答えでだけ届き（`Cache-Control: no-store, private`）、GET で取り直せるページにはならない
  - ページを離れるとき（`pagehide`）は、画面のコードの一覧も消す。前に戻る操作のためにブラウザが残すページ（back-forward cache）に、コードが残って再び出ないように（「表示は 1 回だけ」をそこでも守る）
  - **離れる前に確かめる**（#230 のレビューの低 1 の直し、推奨で決定）：コードを出していて、まだ控えていないあいだは、ページを離れる前にブラウザが確かめる（`beforeunload`。勧めのリンク・ツールバー・ブラウザの「戻る」・閉じる）。サーバーには新しいコードがもう登録されているので、控えずに離れると、手元に控えが無いまま前のコードも使えなくなるため
    - 控えた印：「コピー」が通った・「ファイルに保存」を押した・「印刷」を押した（ブラウザの印刷で紙面を出した）・「バックアップコードを安全な場所に保存しました」にチェックした、のどれか。判断は DOM の無い関数（`recovery-core.mjs` の `askBeforeLeaving`）
    - 欄の文も「この欄を閉じたり、このページを離れたりすると、二度と表示されません。」にした
- 鍵そのものは SQLite にそのまま持つ（アプリと同じ鍵でコードを作るので、ハッシュにできない）。データベースの写しが漏れると、パスワードのハッシュを破られたうえでコードも作られうる。暗号化して持つ案は、暗号の鍵の置き場所が同じデータのフォルダになり、守りが増えないので見送った

### 10.5 ログイン中の端末

- `account.html` の「ログインしている端末」：ログインした時刻・最後に使った時刻（書くのは 1 分に 1 回。§4.2）・開いたブラウザ（User-Agent を「Windows の Chrome」のようにまとめて出す。サーバーは印字できる ASCII で 300 文字まで持つ）。1 つずつの印はトークンのハッシュの先頭 16 桁（トークンでも、ハッシュ全体でもない）
- 1 つずつ「ログアウトさせる」と「ほかの端末をすべてログアウト」（本文に `all: true` が要る。うっかり送った要求で終わらないように）。いまの画面は「ログアウト」で終える（一覧からは終えられない）

### 10.6 スマートフォンも予備のコードも無くしたとき

- 管理者が「利用者の管理」の「2 段階認証を外す」で外す（本文 `reset: true`。自分には使えない）。その人のセッションは終わり、`required` なら次のログインで設定し直す
- 管理者がいない、または管理者自身が無くしたとき
  - コマンドが使えるサーバー：`php packages/server/standalone-entry.php --reset-2fa <名前>`（レンタルサーバーでは公開フォルダの `index.php --reset-2fa <名前>`）
  - コマンドが使えないサーバー：データのフォルダに `reset-second-factor.txt` を置き、外す人の名前を 1 行に 1 人書く。書いてから 5 秒より後の要求で外し、ファイルを消す（書きかけの「chief2」を「chief」と読まないため）。消せなかったときも、同じ中身と時刻のファイルでは 2 回目は外さない（`operator_files`）。4096 バイトを超えるファイルは読まない。メモ帳の BOM と CRLF のままでよい
  - どちらも `audit.jsonl` に `#command-line`・`#operator` として残す
- データのフォルダにファイルを置ける人は、もともとサイトのすべてを変えられる（`first-admin.txt` と同じ考え）。この道は新しい権限を生まない
- **管理者の重い操作の前の再確認。** 人を作る・人を管理者にする・人のパスワードを設定する・人の 2 段階認証を外す、の 4 つは、操作する管理者が 10 分以内に「本人であることの確かめ直し」（`POST /api/account/reauth`。パスワードと、設定していればコード）をしていないと 403 `reauth`。開いたままの管理者の画面だけで、パスワードの分かる管理者を作って居座られないため（独立の再レビューの指摘）。画面は 403 `reauth` で窓を開いてパスワードとコードを聞き、通れば同じ操作を送り直す。確かめ直しはそのセッションに付き、10 分のあいだは聞かない。役割を管理者以外にする・無効にする・有効にするは、今までどおり聞かない

### 10.7 前段の形

前段の形（server.md §6）はログインを前段が持つので、ここで足した道は関係しない（`Front.php`・`trusted-front.php` は変えていない）。

### 10.8 確かめたこと（2026-12-02）

- `test-standalone.php`：PHP 8.3.36 と 8.5.12 で 537 件が通過（前は 363 件）。足したのは次のとおり
  - RFC 6238 付録 B の SHA-1 のベクトル（8 桁と、アプリが出す 6 桁）、RFC 4648 の base32
  - 必須のときの門（ping と 7 つの道が 403 `enroll`、自分のアカウントは読める）
  - 設定（パスワードが要る、時刻の違うコードでは有効にならない、有効にするとほかのセッションが終わり、この画面は続く、予備のコードはハッシュだけ）
  - ログイン（`code-needed`、パスワードが違えば `login-failed`、有効にしたときのコードと前の刻みは受けない、次の刻み・空白入り、予備のコードは大文字でも 1 回だけ）
  - 試行の数え方（`code-needed` は数えない、正しいパスワードを挟んでも消えない、5 回で 429、窓が過ぎれば通る、記録に残る）
  - 予備のコードの作り直し、`required` で本人は外せない、設定し直しで鍵が切り替わる時点
  - 端末の一覧（印は 16 桁、いまの画面は一覧から終えられない、1 つ・ほか全部の終え方、`all: true`）
  - 管理者の取り外し（`reset: true`、自分には使えない、セッションが終わる、無い名前）、運営者のファイル（BOM と CRLF、同じファイルは 2 回目なし）、`optional`、画面からの最初の管理者、CLI（`--add-admin` の文、`--reset-2fa`、設定の誤り）
  - part 7 の表に新しい道 9 つ（4 つの立場）と、表に無い道 6 つ
  - 独立の再レビューのあとに足したもの：管理者の重い操作の再確認（確かめる前は 403 `reauth`・パスワードの間違い・コードの要る人・10 分で閉じる・管理者以外への役割は聞かない）、自分のパスワードの変更のコード、新しいコードの打ち間違いで予備のコードが減らない、`missed` の数と次の正しいコードで 0 に戻ること
  - 独立レビューのあとに足したもの：表の全行を、必須で未設定の人で（「だれでも」と「ログインしていれば」だけが通る）、前後 2 刻みのコードは受けない、ほかの人のセッションは一覧に出ず終えられない、`no-pending`（何も始めていない・15 分を過ぎた）、`no-second-factor`、予備のコードの形では有効にならない、64 文字を超える・文字列でないコードは 400、有効にするときのパスワードの間違いも数える、印の無いセッション（競合を、セッションの行を後から書いて作った）は使えず、そこからのパスワードの変更でも印は付かない、10 回続けた間違いで止まり予備のコードで戻る、変えるときのいまのコード、運営者のファイル（書きたて・4096 バイト超・名前の無い行）、QR のアドレスの長さ
- 規則を 1 つずつ壊した複製 14 通りで、どれもテストが落ちることを確かめた（使い回し・正しいパスワードで失敗を消す・必須の門・予備のコードの使用済み・有効にしてもほかのセッションを残す・セッションの印を見ない・パスワードの変更で印を付ける・10 回の上限・いまのコード・設定の途中の期限・運営者のファイルの待ち・QR のアドレスの長さ・前後 2 刻み・ほかの人のセッション）。12 通りは該当の検査が落ち、2 通り（セッションの印、設定の途中の期限）は後の検査が前提を失って途中で止まった
- 前からの `test.php`：1019 件（PHP 8.3.36・8.5.12）が中身を変えずに通過。エディタ 239 件（`qr.test.mjs` 6 件、`session.test.mjs` 2 件を足した）、共通テストデータ 295 件
- `qr.mjs` の読み取り：OpenCV 5.0 の 2 つの読み取り器で、62 の文（版 1〜10 それぞれの最短と最長、`otpauth://` のアドレス）× 8 つのマスク＝496 枚。Aruco の読み取り器で 496 枚、従来の読み取り器で 485 枚を正しく読めた。従来のほうで読めなかった 11 枚は、同じ符号を倍率を変えると読めた（符号の誤りではなく、読み取り器の揺れと見ている）
- Apache の下（`test-apache.sh`）：既定の設定（`required`）で、最初の管理者は設定するまで何もできない（403 `enroll`）、A・B（フォルダ）・C の 3 通りで設定、その後はパスワードにコードが要り、予備のコードでログインできる。74 件と 27 件（mod_rewrite なし）が通過
- 開発用サーバー（`env WGE_SECOND_FACTOR=required`、サイト、127.0.0.1:8774）を Playwright の Chromium で 32 項目
  - `/editor/` → ログイン → パスワードだけで `account.html#second-factor` へ、必須の知らせ、利用者の管理と一覧へのリンクは出ない。`posts.html` を開いても戻される
  - 設定する → QR とキー（4 文字ずつ）、違うコードでサーバーの言葉、正しいコードで予備のコード 10 個、コピーとファイルに保存、「控えました」まで閉じられない、閉じるとエディタが開く
  - ログアウト → パスワード → コードの欄に移りフォーカス、違うコードの言葉、予備のコード（大文字）でログイン
  - 375px のスマートフォンの文脈（iPhone の User-Agent）でアプリのコードでログイン、`account.html` が横にはみ出さない。1280px の側の一覧に「iPhone の Safari」と「この画面」、残り 9 個。一覧から終えると、スマートフォンの ping が 401
  - 書いている途中に別の端末から「ほかの端末をすべてログアウト」→ 保存で「ログインし直す」の帯 → 窓でパスワード → コードの欄が出る → コードで帯が消える
  - 設定し直す：いままでのコードの欄が出る、空ではブラウザが送らない、違えばサーバーの言葉とその欄へのフォーカス、予備のコードを入れると新しいスマートフォンで設定でき、予備のコードが 10 個出る。予備のコードの作り直し（パスワードと予備のコード）
  - 管理者が利用者を足す → パスワードとコードを聞く窓 → 確かめると足せる → 10 分以内の次の 1 人は聞かれない
  - コンソールの誤り 0（ページが受け取る 401・403 の読み込みの失敗の記録を除く）
  - 画面に描いた QR コードのスクリーンショットを OpenCV の 2 つの読み取り器で読み、`otpauth://` のアドレスと一致した
- 独立レビュー（別のエージェント。私の見立ては渡さずに差分だけを渡した）：そのまま突ける迂回は無し。指摘 11 件のうち 9 件を直した（上の「セッションごとの印」「続けて間違えたら止める」「変えるときのいまのコード」「設定の途中の期限」「運営者のファイルの書きかけ」「QR のアドレスの長さ」「記録の名前」、`own()` の最後の分かれ道を明示して当たらなければ 404、本人の取り外しを書き込みの錠の中へ）。残り 2 件は情報（設定前の人は先に設定した人が勝つ、予備のコードは塩なしの SHA-256）で、§10.9 に書いた
- 独立の再レビュー（同じ担当に、直したコミットだけを見てもらった）：前の 9 件はすべて直っていて、新しい穴は無し。残りの指摘 6 件のうち 5 件を直した（管理者の重い操作と自分のパスワードの変更の再確認、有効にするときの確かめの順、セッションの行を書く順（印が別の要求の掃除で消えないよう `sessions` を先に）、止まったときの言葉と `missed`、ログイン画面が止まったときもコードの欄のまま）。残り 1 件（`code-needed` が記録を増やす）は情報で、§10.9 に書いた
- 開発中に作った DB（この PR の前のコミットで作った `second_factors`）には新しい列が無い。`CREATE TABLE IF NOT EXISTS` は列を足さないので、開発用のデータだけ手で列を足した（main に入っていない表なので、利用者のデータには無い）
- 前からの穴を 1 つ直した：ログイン画面のスクリプトが ping の答えを待つ間に Enter を押すと（パスワード管理ソフトの自動送信も）、フォームがそのままページに送られて 403 の画面になった。送信の受け手を ping より先に付けた（モジュールの読み込み前の Enter は防げない）

### 10.9 まだのこと

- ~~passkey（WebAuthn）~~ → 2026-12-09 に入れた（passkey.md）。パスキーは 2 段階認証を設定した人だけが登録でき、2 段階認証を外すと一緒に消える（管理者・`--reset-2fa`・`reset-second-factor.txt` も同じ）
- 実際の認証アプリ（Google Authenticator・Microsoft Authenticator など）とスマートフォンのカメラでの読み取りは未確認（OpenCV の読み取り器で確かめただけ）
- ~~新しい端末からのログインを知らせること（メールの仕組みがまだ無い）~~ → 2026-12-09 に入れた（メールアドレスを登録した人だけ。端末の印の Cookie で決める。mail.md §13）
- ~~`optional` のときに、設定していない人へ設定を勧める表示~~ → 2026-12-12 に入れた（§10.3）
- ~~予備のコードの印刷用の画面~~ → 2026-12-12 に入れた（§10.4）
  - 確かめたこと：使い捨ての単独の形（`optional`）で、Python の Playwright（Chromium の headless、一時のプロファイル）が 22 項目すべて通過
    - 勧めのリンク：一覧・エディタ・インポートの画面の 1280px と 375px。アカウントの画面には出ず、欄に「おすすめ」。設定したあとは出ない
    - 印刷：`print()` を差し替えて、呼ばれたときの紙面（コード 10 個）・タイトルとアドレス（コード無し）を見た。印刷の見た目は `emulate_media` で、紙面だけが出ることを見た。`beforeprint`・`afterprint`・`pagehide` は手で送って、欄が埋まる・空になる・画面のコードが消えることを見た。再発行 → 印刷 → 閉じるで欄が空になる。履歴が増えない
  - 確かめていないこと：本物の印刷の窓と `afterprint` の時機（どのブラウザでも）、実際のプリンター、iOS でアプリを切り替えたときの `pagehide`（出ると、控える前のコードが画面から消える。`beforeunload` はそのときは出ない）
  - （#230 のレビューの情報 1、直さない）勧めは閉じられず、未設定のあいだは出続ける（使い勝手の判断。設定すれば消える）
  - （#230 のレビューの情報 2、直さない）印刷用の欄には、編集画面のホスト名・利用者名・発行日が入る（紙を見た人に、どのサイトのだれのコードか分かる。ファイルに保存の文と同じ中身）
- 設定する前の人は、パスワードを知る人が先に設定すると締め出される（`required` の既定で、更新の直後・取り外しの後）。管理者の一覧に「2 段階認証なし」と出るだけ。未設定のまま日数がたった人のパスワードだけのログインを止める案がある
- 予備のコードは塩なしの SHA-256（50 ビット）。同じデータベースに鍵がそのまま入っているので、強くしても守りは増えない
- パスワードを知る人は、`code-needed` で `audit.jsonl` を増やせる（2 段階認証の無い人の成功したログインと同じ性質）。同じ名前の短い間の記録をまとめる案がある
- 同じコードを同時に送ったときに通るのが 1 つだけであることは、書き込みの錠で作ったが、テストでは同時に送っていない（PHP のテストは 1 つの処理の中で順に呼ぶため）
