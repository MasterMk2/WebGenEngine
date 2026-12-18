# AI エージェントからの操作（MCP）v0

- 状態: 設計と実装。2026-12-18
- 実装: `packages/server/AccessKeys.php`（アクセスキー）・`Mcp.php`（MCP の入口）、`Standalone.php`（道と権限の表・キーの道）、`Api.php`（下書きを読むだけの道）、エディタの `account.html`・`access-keys.mjs`・`access-keys-core.mjs`
- 元にした決定: 要件 §4 の「AI エージェントからの操作（MCP など）」（未定だった）、standalone.md §3（道と権限の表）・§4.2（セッション）・§4.8（CSRF）・§4.9（変更の記録）・§10.6（本人確認）、foundation.md §2（`Api` は役割を持たない）
- 持ち主の指示（2026-12-18）：「ユーザーの AI エージェントが画面経由でなくても WGE を操作できるような MCP を実装しましょう」。判断はすべて推奨で決めた（owner-calls の決まり。§2 の表の「推奨（決定）」）

## 1. 何をするか

利用者が使う AI エージェント（Claude Code、claude.ai のコネクタ、Claude Desktop、そのほかの MCP のクライアント）が、管理画面を通さずに WGE のページを読み、下書きを書き、公開の依頼や公開をできるようにする。

WGE 本体の中に、MCP（Model Context Protocol）の Streamable HTTP の入口を 1 本置く。エージェントは、利用者が自分のアカウントで発行した「アクセスキー」を見出しに付けてつなぐ。エージェントにできることは、キーの持ち主にできることと、キーを発行したときに選んだ範囲の、両方に入ることだけ。

```
AI エージェント ──(POST /api/mcp、Authorization: Bearer wge_…)──▶ Standalone
                                                                  │ キー → 持ち主（AccessKeys）
                                                                  │ 道具 → 決まった (メソッド, 道, 本文)
                                                                  ▼
                                               道と権限の表（ROUTES）→ answer() → Api
```

## 2. 決めたこと（推奨で決定（2026-12-18、持ち主の指示））

| 決めること | 選択肢 | 推奨（決定） | 理由 |
|---|---|---|---|
| 置き場所 | ① WGE 本体（PHP）の中の HTTP の入口 ② 利用者の PC で動く stdio のサーバー（Node など） ③ 両方 | **①** | レンタルサーバーに Node は無い。claude.ai のコネクタは Anthropic のクラウドからつなぐので、利用者の PC の stdio では使えない。stdio だけのクライアントは、HTTP の MCP につなぐ汎用の橋（`mcp-remote` など）で使える |
| 通信の形 | Streamable HTTP の ① SSE とセッションを持つ形 ② 状態を持たない最小の形 | **②** | 1 回の POST に 1 つの JSON（`Content-Type: application/json`）で答える。GET と DELETE は 405（仕様が許す）。`MCP-Session-Id` は出さない（仕様の MAY）。PHP の 1 要求 1 プロセスに合い、レンタルサーバーで長くつなぎっぱなしにしない。サーバーからの通知（`listChanged` など）は使わない |
| 道 | `/mcp`・`/api/mcp` | **`{編集画面の場所}/api/mcp`**（例 `https://cms.example.com/api/mcp`、フォルダなら `https://example.com/cms/api/mcp`） | ほかの API と同じ `/api/` の下に置く。単独の形の `index.php` が今のまま受け取る |
| 認証 | ① 人ごとのアクセスキー（固定の値を見出しで送る） ② OAuth 2.1（認可サーバーと同意の画面） ③ パスワード | **①**。② は次の段（§9） | Claude Code（`claude mcp add --header`）も claude.ai のコネクタ（「API key」の接続方法。Free〜Enterprise のカスタムコネクタ。2026-12-18 に公式の文書 claude.com/docs/connectors/building/authentication の `static_headers` で確かめた）も、固定の値を見出しで送れる。OAuth は認可サーバー・クライアントの登録（DCR・CIMD）・同意の画面を作ることになり、大きい。③ は 2 段階認証を素通りする |
| キーを送る見出し | `Authorization: Bearer <キー>` だけ／独自の見出しも | **`Authorization: Bearer <キー>` と `X-API-Key: <キー>` の両方**。両方あって値が違えば断る（400） | CGI・FastCGI で PHP を動かすレンタルサーバーでは、`Authorization` が PHP に届かないことが多い（`.htaccess` の手当ては §9）。`X-API-Key` は claude.ai のコネクタが標準で送れる見出しの 1 つで、どのサーバーでも PHP に届く。`Authorization` は `Bearer ` の付かない値も受ける（コネクタの欄に値だけを入れた場合） |
| キーの範囲 | — | **「読み取りのみ」（`read`）・「下書きの編集まで」（`edit`、既定）・「公開まで」（`publish`）** | 実際にできることは「持ち主のその時の権限 ∩ 範囲」。既定を `edit` にしたのは、エージェントが書いたものを人が見てから公開する流れを既定にするため。`publish` は発行のときに明示して選ぶ。書き手（`edit` だけの役割）は `publish` を選べない |
| 管理者の権限 | — | **どの範囲にも入れない** | サイトの設定・テーマ・プラグイン・利用者・バックアップ・更新・セキュリティは、v1 の道具に無い。管理者が発行したキーでも、管理者だけの道は呼べない |
| 本人確認の要る操作（standalone.md §10.6） | — | **キーでは開かない** | 本人確認は Cookie のセッションに結び付いていて、キーには無い（`identityConfirmed('')` は偽）。v1 の道具にも入れない |
| キーの形 | — | **`wge_` ＋ `random_bytes(32)` の base64url（43 文字）**。持つのは SHA-256 だけ | セッション（standalone.md §4.2）と同じ。データベースの写しが漏れてもキーは使えない。`wge_` は、漏れたキーを秘密の検出（GitHub など）が見つけやすくするため。一覧で見分けるために、`wge_` のあとの 4 文字（`hint`）だけを別に持つ |
| 発行 | — | **本人だけが自分のキーを発行する。10 分以内の本人確認（`reauth`、standalone.md §10.6）が要る。値は発行したその 1 回だけ見せる** | キーはパスワードと 2 段階認証を通らずに使える、長く持つ資格。開いたままの画面から作られないように、重い操作と同じに扱う。外のアカウント（external-login.md）は発行元での本人確認（`/api/account/reauth/external`）で通る |
| 名前 | — | **必須。1〜40 文字**（制御文字は不可） | どのエージェントに渡したキーかを、一覧で見分けるため |
| 数 | — | **1 人 20 個まで** | 表が際限なく増えないように |
| 期限 | 無期限あり／なし | **30 日・90 日（既定）・1 年。無期限は無い** | 忘れられたキーが残り続けないように |
| 失効 | — | **本人がいつでも削除できる。セッションを消すときに、その人のキーもすべて消す**（パスワードの変更（自分でも管理者の再設定でも）、無効化、2 段階認証を外したとき（管理者・運営者のファイル）） | 乗っ取りに気づいた管理者がパスワードを再設定・無効化すれば、乗っ取った人が作ったキーも止まる。代わりに、自分でパスワードを変えた人はキーを発行し直す（まれなので、安全な側を取った）。ログアウトと「ほかの端末からログアウト」ではキーは消さない（キーは端末ではないため） |
| 役割と無効の印 | — | **要求のたびに `users` から読む**（セッションと同じ） | 役割を下げればすぐ効く |
| 2 段階認証の設定待ち（standalone.md §10.3） | — | **発行できず、持っているキーも使えない（403 `enroll`）** | 画面で設定を済ませるまで、ほかに何もできないのと同じ |
| 照合の失敗の数え | 数える／数えない | **数えない** | キーは 256 ビットの乱数で、推測できない（パスキーの正しい署名を上限で止めないのと同じ理由。passkey.md §2.7）。照合はハッシュで行を引くだけなので、失敗を重ねても重くない |
| 使った時刻 | — | **1 分に 1 回まで書く。錠が混んでいればあきらめる**（`Accounts::writeUnlessBusy`、standalone.md §4.2.1） | 自動保存のたびに書き込みの錠を取らないため |
| CSRF・よそのページ | — | **Cookie を読まず、出さない。`Origin` があり、編集画面のオリジンでなければ 403**（MCP の仕様の MUST）。`Host` の照合はほかの道と同じ | キーはブラウザが勝手に付けないので、よそのページからは送れない。DNS rebinding は `Host` の照合で防ぐ |
| 変更の記録（standalone.md §4.9） | — | **道具が行った変更（POST）を、ふつうの道と同じ 1 行に残す。`actor` はキーの持ち主、`via` は `mcp:<キーの id>`**。キーの発行・削除も、`/api/account/…` の POST として残る | だれのどのキーが何をしたかを後から追える |
| 道具の実行 | ① `Api` を直接呼ぶ ② 画面の道と同じ判定を通す | **②** | `respond()` の判定（道と権限の表、公開中のページなら 4 つ目の値、2 段階認証の設定待ち）と `answer()` の後処理（お問い合わせフォームの確かめ、`.htaccess` の区画、フォームの答えのページ、公開の依頼のメール、301 の行）を、画面からの保存とまったく同じに通す。① では後処理が抜ける |
| 道具の形 | ① 決まった道具の一覧 ② 任意の API を呼べる素通しの道具 | **①** | 道具ごとに呼ぶ (メソッド, 道, 本文) を決めておく。素通しでは、範囲の外の道（アカウント・利用者）を呼べてしまう |
| エディション | — | **v1 は根（公開中のエディション）だけ**。`/e/<id>/` の道は呼ばない | §9 |
| 前段の形（`trusted-front.php`）・`router.php` | — | **入れない** | 前段の形は、権限を前段が決める（server.md §6.3）。前段が自分で MCP を持てばよい。`router.php` はログインの無い開発用 |
| 道具の説明文 | 日本語／英語 | **英語**（コードと同じ扱い） | どのクライアントのモデルも読める。答えの中の `message` は、キーの持ち主が選んだ画面の言語（admin-english.md §4.1。自動なら日本語） |
| お問い合わせ（受信の一覧） | 入れる／入れない | **入れない** | 個人情報。外の人が書いた文がエージェントの文脈に入る（指示の埋め込み） |
| 画像のアップロード | 入れる／入れない | **v1 は入れない**（§9） | 画像を base64 で道具の引数に載せるのは重く、ブラウザで縮める段（media.md §2.5）も通らない。URL から取る形はサーバーが外へ取りに行く（SSRF）ので作らない。アップロード済みの画像は一覧から使える |
| `raw-html` の許可・公開を見せるリンク | — | **入れない** | `raw-html` の許可は管理者の判断（rendering.md §7.23）。エージェントが自分の書いた HTML を信頼できてしまう。公開を見せるリンクは、下書きをログインなしで見せる |

## 3. 道と権限の表に足す行（standalone.md §3）

| メソッド | 道 | 要るもの |
|---|---|---|
| POST | `/api/mcp` | だれでも（ここでは Cookie を読まない。キーで持ち主を決め、道具ごとの道を表で引き直す。§4） |
| GET・DELETE | `/api/mcp` | だれでも（405。SSE とセッションを持たない） |
| GET | `/api/account/access-keys` | ログインしていれば（自分のキーの一覧） |
| POST | `/api/account/access-keys` | ログインしていれば（発行。10 分以内の本人確認が要る） |
| POST | `/api/account/access-keys/{16 桁}/delete` | ログインしていれば（自分のキーだけ） |
| GET | `/api/pages/{id}/draft` | `edit`（下書きと題名などを読むだけ。無いページを作らない。`load` は無ければ作るので、読み取りのみのキーに使えない） |

### 3.1 キーの道の答え

- `GET /api/account/access-keys` → `{ok, keys: [{id, label, scope, hint, createdAt, expiresAt, lastUsedAt}], scopes: [この人が選べる範囲], endpoint: "<編集画面のオリジン><base>/api/mcp", max: 20}`。時刻はミリ秒。`lastUsedAt` は使っていなければ `null`。期限を過ぎたキーは一覧から消す（行も消す）
- `POST /api/account/access-keys` `{label, scope, days}` → `{ok, key: {…一覧の 1 件}, secret: "wge_…"}`
  - `days` は 30・90・365 のどれか。`scope` は `read`・`edit`・`publish` のうち `scopes` にあるもの
  - 断り：本人確認が 10 分を過ぎた 403 `reauth`、設定待ち 403 `enroll`、名前が空・長い・制御文字 400 `invalid-label`、範囲・日数が違う 400 `bad-request`、20 個を超える 409 `too-many-keys`
- `POST /api/account/access-keys/{id}/delete` → `{ok}`。自分のキーでなければ 404 `no-key`（他人のキーの有無を言わない）

## 4. MCP の入口（`POST /api/mcp`）

### 4.1 要求の確かめの順

1. `Host` は編集画面のどれか（ほかの道と同じ。違えば 403）
2. `Origin` があれば、編集画面のオリジンのどれか（違えば 403。本文は `id` の無い JSON-RPC の誤り）
3. `Content-Type` が `application/json`（違えば 415）
4. キー（`Authorization: Bearer` か `X-API-Key`）。無ければ 401 `no-key`、合わない・期限切れ・削除済み・持ち主が無効なら、どれも同じ 401 `bad-key`（見分けられないように）。401 には `WWW-Authenticate: Bearer realm="WebGenEngine"`
5. 持ち主が 2 段階認証の設定待ちなら 403 `enroll`
6. 本文が 1 つの JSON-RPC 2.0 のメッセージ（配列のまとめ送りは 2025-06-18 で仕様から外れたので断る。-32600）
7. `MCP-Protocol-Version` の見出しがあれば、対応する版（`2025-11-25`・`2025-06-18`・`2025-03-26`）のどれか（違えば 400）

Cookie は読まない・出さない。2〜7 の断りの答えも JSON（JSON-RPC の誤り）で、`wge: 1` は付けない（MCP のクライアントが読む形にする）。

### 4.2 メソッド

| メソッド | 答え |
|---|---|
| `initialize` | `protocolVersion`（求められた版に対応していればその版、無ければ `2025-11-25`）、`capabilities: {tools: {listChanged: false}}`、`serverInfo: {name: "WebGenEngine", version}`、`instructions`（使い方の短い説明。英語） |
| `notifications/initialized` ほかの通知 | 202、本文なし |
| `ping` | `{}` |
| `tools/list` | このキーで使える道具だけ（範囲と持ち主の権限で絞る）。ページ分けはしない |
| `tools/call` | §5。知らない道具・使えない道具は -32602 |
| ほか | -32601 |

道具の結果は、`structuredContent`（API の答えの JSON）と、同じ JSON の文字列の `text` の 2 つ（仕様の後方互換の SHOULD）。API が断ったとき（4xx）は `isError: true` にし、API の答え（`reason`・`message`・行と列・相手の下書き）をそのまま返す。エージェントが読んで直せるように。

### 4.3 実行の仕方

道具は、決まった (メソッド, 道, 本文) を 1 つか 2 つ呼ぶ。1 つずつ、Cookie の道と同じ判定を通す（`Standalone` の中で切り出した 1 か所。Cookie の道もそこを通る）：

1. `routeOf(メソッド, 道)`（表に無ければ 403）
2. 要るもの：表の 3 つ目、公開中のページなら 4 つ目の値
3. キーで許すもの：`read` は GET だけ・`edit` のみ、`edit` は `edit`、`publish` は `edit` と `publish`。持ち主の `can` との共通部分で判定する。`open`・`signed-in` の道（アカウント）は道具の一覧に無い
4. `answer()`（`x-svc-actor` は持ち主の名前）
5. POST なら変更の記録（`via: mcp:<id>`）

## 5. 道具（v1）

| 道具 | 範囲 | 呼ぶ道 | 中身 |
|---|---|---|---|
| `site_info` | read | GET `/api/ping` | サイトの名前・形・言語・公開サイトの URL・時間帯・データの種類と、キーの持ち主・範囲 |
| `source_guide` | read | なし | ページのソースの書き方：部品の一覧（種類・属性・値・置ける場所）を `schema.json` から作り、決まり（manual/21-source-format.md の要点）を添える。テーマの色の名前も |
| `list_pages` | read | GET `/api/pages` | ページ・記事・共通パーツ・データの一覧 |
| `get_page` | read | GET `/api/pages/{id}/draft` | 下書きのソースと版の番号（`revision`）、公開中の版、題名など |
| `list_versions` | read | GET `/api/pages/{id}/versions` | 版の一覧 |
| `get_version` | read | GET `/api/pages/{id}/versions/{n}` | その版のソース |
| `list_deleted_pages` | read | GET `/api/deleted-pages` | 削除したページ |
| `list_media` | read | GET `/api/media` | アップロード済みの画像と PDF（ソースに書くアドレス） |
| `list_terms` | read | GET `/api/terms` | カテゴリーとタグ |
| `list_schedules` | read | GET `/api/schedules` | 予約の一覧 |
| `list_reviews` | read | GET `/api/reviews` | 公開の依頼 |
| `create_page` | edit | GET `/draft`（あれば断る）→ POST `/api/pages/{id}/load` | 新しいページ（id・ソース・題名・パスなど）。`load` は既にあるページをそのまま開くので、先に有無を確かめ、あれば `exists` で断る |
| `save_draft` | edit | POST `/api/pages/{id}/draft` | 下書きの保存（`baseRevision` が今の版でなければ 409 `conflict` と相手の下書き。読めないソースは 422 と行と列） |
| `set_page_meta` | edit（公開中は publish） | POST `/api/pages/{id}/meta` | 題名・日付・説明・パスなど |
| `set_post_terms` | edit（公開中・予約中は publish） | POST `/api/pages/{id}/terms` | 記事のカテゴリーとタグ |
| `request_review` | edit | POST `/api/pages/{id}/request` | 公開の依頼（review.md） |
| `withdraw_review` | edit | POST `/api/pages/{id}/withdraw` | 依頼の取り下げ |
| `publish_page` | publish | POST `/api/pages/{id}/publish` | 下書きの版（`revision`）を公開 |
| `unpublish_page` | publish | GET `/draft` → POST `/api/pages/{id}/undo-publish`（`unpublish: true`） | 公開をやめる（下書きと版は残る） |
| `schedule_page`・`unschedule_page` | publish | POST `/api/pages/{id}/schedule`・`/unschedule` | 予約の公開と取り消し |
| `delete_page`・`restore_page` | publish | POST `/api/pages/{id}/delete`・`/restore` | 削除（公開中は断られる）と元に戻す |
| `list_unpublished` | publish | GET `/api/unpublished` | サイトに出ていない下書き |

道具には MCP の注記（`readOnlyHint`・`destructiveHint`・`idempotentHint`・`openWorldHint: false`）を付ける。`delete_page`・`unpublish_page` は `destructiveHint: true`。

## 6. 画面（アカウント）

「アカウント」の画面に「AI エージェントの接続（MCP）」の区画を足す（文言は wording.md）。

- 接続先の URL（コピーのボタン）と、キーの一覧（名前・できること・作成日・有効期限・最終使用日時・［削除］）
- 「アクセスキーを発行」：名前・できること（読み取りのみ／下書きの編集まで／公開まで）・有効期限（30 日／90 日／1 年）。本人確認の窓は、ほかの重い操作と同じもの
- 発行のあと、キーを 1 回だけ出す（「このキーは今しか表示されません」）。Claude Code の設定の例（`claude mcp add --transport http wge <URL> --header "Authorization: Bearer <キー>"`）と、claude.ai のコネクタの設定の仕方を添える

## 7. 表（`access_keys`）

| 列 | 内容 |
|---|---|
| `id` | 16 桁の 16 進（一覧と削除の道に使う） |
| `user` | 持ち主の名前 |
| `label` | 名前 |
| `scope` | `read`・`edit`・`publish` |
| `key_hash` | キーの SHA-256（16 進。一意） |
| `hint` | `wge_` のあとの 4 文字 |
| `created_at`・`expires_at`・`last_used_at` | ミリ秒（`last_used_at` は NULL 可） |

- 人とセッションのデータベース（エディションの切り替えのあとも最初のもの。standalone-editions.md §2.4）に置く
- バックアップに入れず（`Backups::NOT_COPIED`）、書き出しにも入れず（`EXPORT_SKIPPED`）、復元では今のまま（`KEPT`）。セッションと同じ
- MySQL の表の目録（`Schema.php`）にも足す

## 8. 残るリスク

- **WAF**：レンタルサーバーの WAF は、HTML やスクリプトを含む本文を止めうる（server.md §2.3）。止められた答えは JSON-RPC の形でないので、クライアントには「つながらない」と見える。画面からの保存と同じく、避ける手段は無い
- **キーの漏れ**：キーを持つ人は、範囲の中で持ち主として振る舞える。期限・範囲・一覧の最終使用日時・削除・変更の記録の `via` で抑える
- **エージェントの誤り**：エージェントが意図しない書き換えをしうる。既定の範囲を `edit`（公開しない）にし、下書きの版は残るので「この版に戻す」で戻せる

## 9. まだのこと

- OAuth 2.1（claude.ai などで、キーを手で貼らずにログインでつなぐ）
- `.htaccess` の編集画面の区画で `Authorization` を PHP に渡す行（`RewriteRule ^ - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]` など）。区画を変えると、セキュリティの状態の照合と、更新で既にある設置の区画が書き換わるかを見直すことになる。それまでは `X-API-Key` で足りる
- 画像のアップロード、エディション（`/e/<id>/`）の道、管理者の道（サイトの設定など）
- キーの発行をメールで知らせる（新しい端末からのログインの知らせと同じ形。mail.md §12）
- 管理者が他人のキーを見て消す（今は無効化かパスワードの再設定で、すべて消える）
- stdio だけのクライアント向けの WGE 専用の橋（今は汎用の橋で足りる）

## 10. 確かめたこと

（実装のあとに書く）
