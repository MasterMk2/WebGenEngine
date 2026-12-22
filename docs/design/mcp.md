# AI エージェントからの操作（MCP）v0

- 状態: 設計と実装。2026-12-18。発行のメールと、管理者がほかの人のキーを見て消すことを足した（2026-12-22、§2.1・§3.2・§6.1）
- 実装: `packages/server/AccessKeys.php`（アクセスキー）・`Mcp.php`（MCP の入口）、`Standalone.php`（道と権限の表・キーの道・判定の 1 か所 `gated()`）、`Accounts.php`（表 `access_keys` と、セッションと一緒にキーを消すこと）、`Api.php`・`PageStore.php`（下書きを読むだけの道）、エディタの `account.html`・`access-keys.mjs`・`access-keys-core.mjs`、管理者の側は `users.html`・`users.mjs`、発行のメールは `Notices.php`（`accessKeyIssued`）。試験は `test-mcp.php`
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
| 失効 | — | **本人がいつでも削除できる。セッションを消すときに、その人のキーもすべて消す**（パスワードの変更（自分でも管理者の再設定でも）、無効化、2 段階認証を外したとき（管理者・運営者のファイル・`--reset-2fa`）。実装で 2 つ足した（下）） | 乗っ取りに気づいた管理者がパスワードを再設定・無効化すれば、乗っ取った人が作ったキーも止まる。代わりに、自分でパスワードを変えた人はキーを発行し直す（まれなので、安全な側を取った）。ログアウトと「ほかの端末からログアウト」ではキーは消さない（キーは端末ではないため） |
| 失効（実装で足した。推奨で決定（2026-12-18）） | — | **2 段階認証を設定したとき・設定し直したとき（`confirmSecondFactor`）、外のアカウントで発行元が役割を外したとき（`endExternal`）、管理者がその人のパスキーを外したとき（`Passkeys::removeFor`）も消す** | どれもその人のセッションをすべて消す所で、上の決まり（セッションを消すときにキーも）に合わせた。1 つ目は、パスワードだけを知る人が 2 段階認証の無いうちに作ったキーが、本人が 2 段階認証を設定したあとも残らないように。2 つ目は、ここの `users.role` と無効の印を変えずにセッションだけを消すので、キーが古い役割のまま最長 1 年動き続けないように。3 つ目は、他人が足したパスキーを外す後始末（passkey.md §2.8）で、その人が作ったキーも残らないように。消すのは `Accounts`（`endKeys`）で、パスワード・無効化・2 段階認証ではセッションを消すのと同じ書き込みの錠の中（`Standalone` を通らない `--reset-2fa` でも消える）。自分のパスキーの削除（ほかの端末をログアウトさせる）では消さない（「ほかの端末からログアウト」と同じ） |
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

### 2.1 足した決定（推奨で決定（2026-12-22））

§9 の「まだのこと」のうち、発行をメールで知らせることと、管理者がほかの人のキーを見て消すことを作った。どちらも、いちばん無難な案を選んだ。

| 決めること | 選択肢 | 推奨（決定） | 理由 |
|---|---|---|---|
| 発行の知らせの形 | ① パスキーの追加と同じ、本人のアカウントの知らせ（`Notices::toOwner`、mail.md §14.1） ② 受ける・受けないを選べる、新しい種類の知らせ | **①**。確認済みのアドレスがある本人にだけ、答えのあとに送る。止める設定は無い。1 人 1 時間 5 通の区分（`changed`） | キーはパスワードも 2 段階認証も通らない、長く持つ資格。止める設定を作ると、セッションを奪った人が先に止めてから発行できる |
| 知らせに書くもの | ① 決まった文だけ（パスキーの追加と同じ） ② キーの名前・できること・有効期限も | **②**。キーそのもの・先頭の文字（`hint`）・id・ハッシュは書かない | どのキーのことか、いつまで使えるかが分からないと、本人が見分けて消せない。名前は発行した人が付けた文なので、「」でくくり、発行した人が付けた名前だと添える（ページの題名と同じ扱い。mail.md のレビュー H）。40 文字・1 行の決まり（§3.1）は発行のときに確かめてあり、知らせの側でも 1 行にする |
| 知らせの言葉 | 日本語／本人の言語 | **日本語** | ほかの本人のアカウントの知らせと同じ |
| 外のアカウントの人への知らせ | 送らない／同じ文／合わない文を外して送る | **送る。「パスワードを変更すると、アクセスキーはすべて削除されます。」の 1 文だけ外す** | ここにパスワードが無いため。締めの共通の文（`toOwner`。パスワードの変更をすすめる）は、ほかの知らせと共通なので変えていない |
| 管理者の一覧に出すもの | キーの先頭の 4 文字（`hint`）を出す／出さない | **出さない**（名前・できること・作成・有効期限・最終使用だけ） | 先頭の文字は、キーを手元に持つ本人が見分けるためのもの。管理者は手元にキーが無いので役に立たず、キーの一部をほかの人に見せる理由が無い |
| 管理者の削除 | ① 1 つずつ ② その人のキーをまとめて | **①** | まとめて消すのは、今あるパスワードの再設定・無効化で足りる。1 つずつなら、ほかのキーで動いているエージェントと、本人のセッションを止めない |
| 削除の前の本人確認 | 要る／要らない | **要る**（10 分以内。standalone.md §10.6）。一覧を見るだけなら要らない | その人のエージェントの接続を止める操作。パスキーを外すのと同じ重さに揃えた |
| 自分のキー | 同じ道で消せる／断る | **断る（409 `key-self`）**。「アカウント」の画面へ案内する | パスキー（409 `passkey-self`）と同じ。自分のキーを扱う所を 1 か所にする |
| ほかの人のキーの発行 | — | **できないまま**（道を作らない） | キーはその人として振る舞う資格。管理者が作ると、記録の `actor` がその人のまま管理者が動ける |
| 管理者が消したことを本人に知らせる | 知らせる／知らせない | **知らせない** | 管理者がパスキーを外す・パスワードを再設定するときと同じ。だれが消したかは変更の記録に残る |
| 削除の変更の記録 | — | **行に `user`（だれの）と `key`（キーの id）を足す**。名前（`label`）とキーの中身は書かない | 発行の行の `key`・道具の行の `via: mcp:<id>` と同じ id で引ける |

## 3. 道と権限の表に足す行（standalone.md §3）

| メソッド | 道 | 要るもの |
|---|---|---|
| POST | `/api/mcp` | だれでも（ここでは Cookie を読まない。キーで持ち主を決め、道具ごとの道を表で引き直す。§4） |
| GET・DELETE | `/api/mcp` | だれでも（405。SSE とセッションを持たない） |
| GET | `/api/account/access-keys` | ログインしていれば（自分のキーの一覧） |
| POST | `/api/account/access-keys` | ログインしていれば（発行。10 分以内の本人確認が要る） |
| POST | `/api/account/access-keys/{16 桁}/delete` | ログインしていれば（自分のキーだけ） |
| GET | `/api/users/{名前}/access-keys` | `admin`（その人のキーの一覧。§3.2。2026-12-22） |
| POST | `/api/users/{名前}/access-keys/{16 桁}/delete` | `admin`（その人のキーを 1 つ削除。10 分以内の本人確認が要る。自分には使えない。§3.2。2026-12-22） |
| GET | `/api/pages/{id}/draft` | `edit`（下書きと題名などを読むだけ。無いページを作らない。`load` は無ければ作るので、読み取りのみのキーに使えない） |

### 3.1 キーの道の答え

- `GET /api/account/access-keys` → `{ok, keys: [{id, label, scope, hint, createdAt, expiresAt, lastUsedAt}], scopes: [この人が選べる範囲], endpoint: "<編集画面のオリジン><base>/api/mcp", max: 20}`。時刻はミリ秒。`lastUsedAt` は使っていなければ `null`。期限を過ぎたキーは一覧に出さない。一覧は読むだけで、期限を過ぎた行を消すのは次の発行（その書き込みの錠の中）。一覧がほかの書き込みの錠を待たないように（レビューの低 2 の直し。前は一覧のたびに行を消していて、錠の間は 5 秒待って例外になった）
- `POST /api/account/access-keys` `{label, scope, days}` → `{ok, key: {…一覧の 1 件}, secret: "wge_…"}`
  - `days` は 30・90・365 のどれか（整数）。`scope` は `read`・`edit`・`publish` のうち `scopes` にあるもの
  - 断り：本人確認が 10 分を過ぎた 403 `reauth`、設定待ち 403 `enroll`、名前が空・長い・制御文字 400 `invalid-label`、範囲・日数が違う 400 `bad-request`、20 個を超える 409 `too-many-keys`
  - 確かめる順（実装で決めた）：設定待ち（403 `enroll`）→ 本文の形・名前・範囲・日数（400）→ 本人確認（403 `reauth`）→ 数（409。数えることと書くことを 1 つの書き込みの錠の中で）。打ち間違いを、パスワードを聞き直す前に言うため。本文の誤りは何も明かさないので、本人確認の前でよい
  - **書き込みの錠の中で、セッションをもう一度読む**（レビューの中 1 の直し）：`AccessKeys::issue()` はセッションのトークンを受け、`BEGIN IMMEDIATE` の中で `Accounts::standing()` に、そのセッションの行がまだあり、その人のもので、期限内で、その人が無効でなく（2 段階目を通ったセッションか、も `session()` と同じに見る）、本人確認が 10 分以内かを聞く。外れれば何も作らず、401 `unauthenticated` か 403 `reauth`。前は、道の判定と本人確認を錠の外で読み、そのあいだにパスワードの再設定や無効化がセッションとキーを消して commit したあとで INSERT が通り、キーが残った（レビューの PoC で 4 プロセスのとき 20 回中 20 回）。セッションとキーを消す操作は同じ錠を取るので、いまは発行の前に来れば作られず、後に来ればそのキーも消す
  - 名前は前後の空白（全角の空白・ノーブレークスペースなど、Unicode の空白 `\p{Z}` すべて）を取ってから 1〜40 文字。制御文字（C0・C1）、見えない文字（書式文字 `\p{Cf}` すべて：幅の無い空白と結合子、ソフトハイフン、文字の向きを変える文字）、行と段落の区切り（U+2028・U+2029）は断る（一覧にそのまま出すため。見えない名前を作らせない。レビューの低 5 の直し。画面の `labelProblem` も同じ決まり）。前後の空白を取った名前を持つ
  - 発行の変更の記録の行に、キーの id・範囲・日数（`key`・`scope`・`days`）を足す（キーそのものは書かない。レビューの低 3）
  - 発行できたら、本人の確認済みのアドレスに知らせる（`Notices::accessKeyIssued`、種類 `access-key-issued`。2026-12-22、§2.1）。件名は「アクセスキーが発行されました」、本文はキーの名前・できること・有効期限・日時と、心当たりが無いときにすること（「アカウント」の画面で削除、パスワードの変更）。答えのあとに送り、送れなくても発行の答えは変わらない。断った発行では送らない
- `POST /api/account/access-keys/{id}/delete` → `{ok}`。自分のキーでなければ 404 `no-key`（他人のキーの有無を言わない）

### 3.2 管理者の道の答え（2026-12-22）

- `GET /api/users/{名前}/access-keys` → `{ok, keys: [{id, label, scope, createdAt, expiresAt, lastUsedAt}]}`。`hint`・キー・ハッシュは出さない（`AccessKeys::listForAdmin`）。期限を過ぎたキーは出さない。いない人は 404 `no-user`。自分の名前でも読める
- `POST /api/users/{名前}/access-keys/{id}/delete` → `{ok}`。本文は要らない（`{}`）
  - 確かめる順：自分の名前は 409 `key-self` → 本人確認が 10 分を過ぎた 403 `reauth` → いない人 404 `no-user` → その人にその id のキーが無い 404 `no-key`（ほかの人のキーの id を渡しても同じ）
  - 消したキーは、次の要求から 401 `bad-key`（キーは要求のたびに表を引く）。その人のほかのキーとセッションは残る
  - 変更の記録の行に `user` と `key`（キーの id）を足す
- `GET /api/users` の行に、期限内のキーを持つ人だけ `accessKeys`（数）を足す（持たない人の行は前と同じ。`passkeys` と同じ形）
- `/api/users/{名前}/access-keys` への POST（発行）は道が無い（403）
- アクセスキーからは届かない：表の `admin` はどの範囲のキーでも通さず（`AccessKeys::lets`）、道具の許可リスト（`Standalone::MCP_WAYS`）にも無い。キーの見出しだけを付けて直に呼んでも、Cookie のセッションが無いので 401
- エディションの編集画面（`/e/<id>/`）からは 404 `not-in-edition`（ほかの利用者の道と同じく根だけ）

## 4. MCP の入口（`POST /api/mcp`）

### 4.1 要求の確かめの順

1. `Host` は編集画面のどれか（ほかの道と同じ。違えば 403）
2. `Origin` があれば、編集画面のオリジンのどれか（違えば 403。本文は `id` の無い JSON-RPC の誤り）
3. `Content-Type` が `application/json`（違えば 415）
4. キー（`Authorization: Bearer` か `X-API-Key`）。無ければ 401 `no-key`、合わない・期限切れ・削除済み・持ち主が無効なら、どれも同じ 401 `bad-key`（見分けられないように）。401 には `WWW-Authenticate: Bearer realm="WebGenEngine"`
   - `Authorization` は `Bearer <キー>` か、`wge_` で始まる空白の無い値だけ（キーそのもの）をキーとみなす。ほかの値（`Basic …`。編集画面の前に Basic 認証を置いたサーバー。値の無い `Bearer`。ほかのサービスの印）はキーではないとして無視し、`X-API-Key` を横に送れるようにした（実装で決めた。`wge_` の条件はレビューの低 6 の直し。前は値の無い `Bearer` に `X-API-Key` を添えると 400 `key-mismatch` になった）。両方からキーが取れて違えば 400 `key-mismatch`
   - JSON の大きさは、ほかの道と同じく先に数える（`Api::jsonFits`。超えれば 413）
5. 持ち主が 2 段階認証の設定待ちなら 403 `enroll`
6. 本文が 1 つの JSON-RPC 2.0 のメッセージ（配列のまとめ送りは 2025-06-18 で仕様から外れたので断る。-32600。JSON でなければ -32700。どちらも 400）。`id` は文字列か整数
7. `MCP-Protocol-Version` の見出しがあれば、対応する版（`2025-11-25`・`2025-06-18`・`2025-03-26`）のどれか（違えば 400）

Cookie は読まない・出さない（GET・DELETE の 405 でも、切れたセッションの Cookie を消す `Set-Cookie` を付けない。そのため、3 つのメソッドとも表を引いたらすぐ、Cookie を読む前に分ける）。2〜7 の断りの答えも JSON（JSON-RPC の誤り。`id` は付けない。誤りの `data.reason` に理由）で、`wge: 1` は付けない（MCP のクライアントが読む形にする）。キーを照合する前の断りの言葉は要求の言語（`x-wge-lang` か `Accept-Language`。言語の Cookie `wge_lang` も読まない）、道具の答えの言葉は持ち主が選んだ言語。

### 4.2 メソッド

| メソッド | 答え |
|---|---|
| `initialize` | `protocolVersion`（求められた版に対応していればその版、無ければ `2025-11-25`）、`capabilities: {tools: {listChanged: false}}`、`serverInfo: {name: "WebGenEngine", version}`、`instructions`（使い方の短い説明。英語） |
| `notifications/initialized` ほかの通知 | 202、本文なし |
| `ping` | `{}` |
| `tools/list` | このキーで使える道具だけ（範囲と持ち主の権限で絞る）。ページ分けはしない |
| `tools/call` | §5。知らない道具・使えない道具は -32602 |
| ほか | -32601 |

`params` は JSON のオブジェクト（並びなら -32602）。空のオブジェクトは `{}` で返す（`ping` の結果、引数の無い道具の `inputSchema.properties`、API の答えの中の空のオブジェクト）。道具には `title` も付ける。

道具の結果は、`structuredContent`（API の答えの JSON）と、同じ JSON の文字列の `text` の 2 つ（仕様の後方互換の SHOULD）。API が断ったとき（4xx）は `isError: true` にし、API の答え（`reason`・`message`・行と列・相手の下書き）をそのまま返す。エージェントが読んで直せるように。

### 4.3 実行の仕方

道具は、決まった (メソッド, 道, 本文) を 1 つか 2 つ呼ぶ。1 つずつ、Cookie の道と同じ判定を通す（`Standalone` の中で切り出した 1 か所。Cookie の道もそこを通る）：

1. `routeOf(メソッド, 道)`（表に無ければ 403）。そのうえで、道具が呼ぶ (メソッド, 道) の許可リスト（`Standalone::MCP_WAYS`）に無ければ 403（レビューの情報 a で足した多重の守り。範囲と役割が通しても、道具が呼ばない道（お問い合わせ・下書きを見せるリンク・画像の削除・ほかの人が開いているページ・依頼の差し戻しなど）にはキーで届かない。道具を足すときは、その道もここに足す）
2. 要るもの：表の 3 つ目、公開中のページなら 4 つ目の値
3. キーで許すもの：`read` は GET だけ・`edit` のみ、`edit` は `edit`、`publish` は `edit` と `publish`。持ち主の `can` との共通部分で判定する。`open`・`signed-in` の道（アカウント）は道具の一覧に無い
   - 実装（`AccessKeys::lets`）：閉じる側に倒した。`signed-in`（自分のアカウント）と `admin` は、どの範囲でも、持ち主がだれでも通さない。表に将来足される知らない値も通さない。`open` は GET だけを読み取りとして通す（`site_info` が呼ぶ `GET /api/ping` は表では `open`）。役割で断るときは今までどおりの 403 `forbidden`（`need`）、役割は足りてキーの範囲で断るときは 403 `forbidden` に `need` と `scope`（キーの範囲）と、その旨の `message`（`auth.key-scope`）
4. `answer()`（`x-svc-actor` は持ち主の名前）
5. POST なら変更の記録（`via: mcp:<id>`）

1〜5 は `Standalone::gated()` の 1 か所にあり、Cookie の道（`respond()`）も同じ所を通る。道具の要求ごとに、記録の名前（`actor`）・設定待ちの印・記録に足す値をはじめに戻す（`create_page`・`unpublish_page` は 2 回呼ぶ）。道具の要求の見出しは、確かめた `Host`、`x-wge-request: 1`、`content-type: application/json`、持ち主が言語を選んでいれば `x-wge-lang` だけ。Cookie と本人確認の印は無い（`identityConfirmed` は偽のまま）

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

実装で決めたこと（2026-12-18）：

- 道具の一覧に出すかは、道具ごとの「要るもの」と GET か POST か（読む道具は `edit` の GET、書く道具は `edit` の POST、公開の道具は `publish`）を、キーの範囲（`AccessKeys::lets`）と持ち主のその時の役割に当てて決める。`tools/call` は一覧に出るものだけを受け、ほかは -32602。道具が呼ぶ要求は、そのうえで 1 つずつ §4.3 の判定を通る
- 引数は道具の `inputSchema`（`additionalProperties: false`）で確かめ、合わなければ道具の誤り（`isError`、`reason: invalid-arguments`）。ページの id は Api の形（`^[a-z0-9][a-z0-9-]{0,63}$`）を確かめてから道に入れる。API に渡す本文は道具ごとに決めた項目だけで組む（素通ししない）
- `create_page`：`GET …/draft` がちょうど 404 `not-loaded` のときだけ `load` を呼ぶ（200 なら `exists`、`deleted` ならそのまま。`restore_page` を勧める言葉を添える）。`load` のあと、下書きが渡したソースで版 0 かを確かめ、違えば `exists`（間に別の人が作ったページを、`load` が黙って開いたため）。`data-<種類>-<キー>` は `create: true` で作り、`meta` は断る
- `publish_page` は `revision` だけを渡す（`request` は通さない。依頼の公開は人が画面で行う）
- `save_draft`・`create_page` で 422 `invalid` が返ったときは、ソースを読み直してパーサーの言葉（エディタが出すのと同じ文）を `message` に足す
- `site_info` は ping の答えに `key: {id, label, scope, expiresAt}` を足したもの。`account.secondFactor`（`suggested`。画面が持ち主に 2 段階認証を勧める印）は外す（持ち主のサインインのことはエージェントに渡さない。レビューの情報 b）
- `source_guide` は `schema.json` の部品（名前・種類・属性（型・必須・値・最小最大・`maxLength`）・`children`・`parents`・`excludes`・レイアウトだけの部品の `layout`）、`Html` が残す要素の名前、余白の値、アドレスの種類、埋め込み先、上限、テーマの色の名前、決まり（manual/21-source-format.md の要点を英語で 17 項目）、短い例。JSON で約 13 KB（答えには `structuredContent` と `text` の 2 つで入るので約 26 KB。`tools/list` は約 15 KB。2026-12-18 に測った）

## 6. 画面（アカウント）

「アカウント」の画面に「AI エージェントの接続（MCP）」の区画を足す（文言は wording.md）。

- 接続先の URL（コピーのボタン）と、キーの一覧（名前・できること・作成日・有効期限・最終使用日時・［削除］）
- 「アクセスキーを発行」：名前・できること（読み取りのみ／下書きの編集まで／公開まで）・有効期限（30 日／90 日／1 年）。本人確認の窓は、ほかの重い操作と同じもの
- 発行のあと、キーを 1 回だけ出す（「このキーは今しか表示されません」）。Claude Code の設定の例（`claude mcp add --transport http wge <URL> --header "Authorization: Bearer <キー>"`）と、claude.ai のコネクタの設定の仕方を添える

### 6.1 画面（ユーザー管理、2026-12-22）

- 「ユーザー管理」の各行の説明に「アクセスキー 2 個」を足す（持つ人だけ。自分の行は数だけで、一覧は「アカウント」の画面）
- ほかの人の行に、キーがあれば「アクセスキーの一覧」（閉じた折りたたみ）。開いたときに読み、名前・できること・作成・有効期限・最終使用と［削除］を並べる。行に並べず折りたたみにしたのは、1 人 20 個まで持てて、ふだんの操作（役割・パスワード）の列を押し下げるため
- ［削除］→ 何が起きるかの確認（「このキーを設定した AI エージェントは、接続できなくなります。」）→ 本人確認の窓（10 分以内なら出ない）→ 一覧だけを読み直す（折りたたみは開いたまま、数も直す）。焦点は次の［削除］、無くなれば「アクセスキーの一覧」へ。間に本人が消していたとき（404 `no-key`）も一覧を読み直す
- パスワードの再設定のあと、キーを持っていた人の一覧も読み直す（キーが消えて数が古くなるため。前はパスキーを消したときだけ読み直していた）
- 画面の下の説明に、パスワードの再設定・無効化・2 段階認証を外す・パスキーを外すと、アクセスキーも消えることを足した（消えること自体は前から。§2）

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
- 表を作るのは `Accounts`（コンストラクタ。セッションの表の隣）。`AccessKeys` は作らない（実装で決めた）：パスワードの変更などでセッションを消すとき、同じ書き込みの錠の中でキーも消すため、`Accounts` だけが読み込まれる所（`--reset-2fa` など）でも表が要る。`user` には索引 `access_keys_user`。`user` は `users(name)` を参照する（`ON DELETE CASCADE`。利用者は消さないので、念のため）
- バックアップに入れず（`Backups::NOT_COPIED`）、書き出しにも入れず（`EXPORT_SKIPPED`）、復元では今のまま（`KEPT`）。セッションと同じ。サイトのソースの zip にも入れない（`SiteSource::TABLES` で `left`）
- `--db-import --replace`（人と 2 段階認証も取り込んだ表で置き換える）では、取り込みと同じトランザクションの中で `access_keys` を空にする（取り込みの前に作られたキーが、置き換えた人のもとで残らないように。レビューの低 4）。セッションは今までどおり（範囲の外）
- MySQL の表の目録（`Schema.php`）にも足す

## 8. 残るリスク

- **WAF**：レンタルサーバーの WAF は、HTML やスクリプトを含む本文を止めうる（server.md §2.3）。止められた答えは JSON-RPC の形でないので、クライアントには「つながらない」と見える。画面からの保存と同じく、避ける手段は無い
- **キーの漏れ**：キーを持つ人は、範囲の中で持ち主として振る舞える。期限・範囲・一覧の最終使用日時・削除（本人と、2026-12-22 から管理者も）・変更の記録の `via`・発行を知らせるメール（2026-12-22）で抑える
- **発行の知らせが届かないとき**（2026-12-22）：確認済みのアドレスが無い人、メールを送れないサイトの人には届かない。1 人 1 時間 5 通の区分は、通知先の変更やパスキーの追加と共通なので、続けて発行したり、先にほかの変更で使い切ったりすると、その 1 時間の残りは届かない（使い切るまでの 5 通は届く）。発行の行は、どの場合も変更の記録に残る
- **知らせに載るキーの名前**（2026-12-22）：発行した人が付けた 40 文字までの 1 行がメールに載る。セッションを奪った人が、人を誘う文やアドレスを名前にすることはできる。「」でくくり、発行した人が付けた名前だと書いて見分けられるようにした（ページの題名と同じ）
- **エージェントの誤り**：エージェントが意図しない書き換えをしうる。既定の範囲を `edit`（公開しない）にし、下書きの版は残るので「この版に戻す」で戻せる
- **`edit` のキーで公開サイトの転送が止まる**（レビューの情報 c）：`edit` のキーでも、下書きだけのページに `path` を付ける（`create_page` の `meta`、`set_page_meta`）と、その道の古いアドレスの 301 が止まりうる（`syncRedirects`。新しいページを先にするため。redirects.md §2）。画面の書き手と同じ性質で、キーだけの穴ではない
- **指示の埋め込み**（レビューの情報 c）：お問い合わせの受信の一覧は道具に入れなかったが、フォームのルールがお問い合わせから作るデータの件（rules.md §3.3）には、外の人が書いた文が入る。`list_pages`・`get_page` で読むと、それがエージェントの文脈に入る（「これまでの指示を無視して…」のような文）。エージェントの側で、ページの中身を指示として扱わないこと。範囲を `read` や `edit` にしておけば、従っても公開はされない
- **キーの平文**（レビューの情報 c）：`claude mcp add --header "Authorization: Bearer wge_…"` のキーは、シェルの履歴と Claude Code の設定ファイルに平文で残る。マニュアル 15 章に、変数に入れてから渡す書き方（履歴に残さない）と、設定ファイルには残る旨を書いた。漏れたと思ったら削除して発行し直す
- **外のアカウントの役割**（実装のときに気づいた）：外のアカウント（external-login.md）の役割は、ログインのたびに発行元から書き直すだけで、発行元で役割を下げても、その人がログインし直すまで `users.role` は古いまま。キーはその古い役割で動く（範囲の内側で）。発行元で役割を外された人がログインを試みれば、セッションと一緒にキーも消える（`endExternal`）が、試みなければ残る。キーの期限（最長 1 年）と、管理者の無効化で抑える
- **入口の前の断り**（実装のときに気づいた）：エディションを持つサーバーでは、入口（`standalone-entry.php`）が POST ごとにエディションの共有の錠を取るので、`POST /api/mcp` は読むだけの道具でも錠を取り、切り替えの最中は 409 `edition-switching` になる。MySQL に届かないときの 503 も同じく入口が返す。どちらも JSON-RPC の形ではない（`wge` の形でもない JSON）ので、クライアントには道具の誤りでなく通信の誤りに見える。まれで、待てば戻るので、そのままにした
- **401 と OAuth**：MCP の認可の仕様（OAuth）では、401 の `WWW-Authenticate` に保護資源のメタデータの場所を書く。WGE は OAuth を持たない（§9）ので書かない。キーが違うとき、クライアントによっては OAuth の発見（`/.well-known/oauth-protected-resource`）を試み、表に無い道として 403（フォルダの下に置いたときは 404）になる（「つながらない」と見える）。キーを正しく貼れば起きない

## 9. まだのこと

- OAuth 2.1（claude.ai などで、キーを手で貼らずにログインでつなぐ）
- `.htaccess` の編集画面の区画で `Authorization` を PHP に渡す行（`RewriteRule ^ - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]` など）。区画を変えると、セキュリティの状態の照合と、更新で既にある設置の区画が書き換わるかを見直すことになる。それまでは `X-API-Key` で足りる
- 画像のアップロード、エディション（`/e/<id>/`）の道、管理者の道（サイトの設定など）
- ~~キーの発行をメールで知らせる~~（済み。2026-12-22、§2.1・§3.1）
- ~~管理者がほかの人のキーを見て消す~~（済み。2026-12-22、§2.1・§3.2・§6.1）
- ユーザー管理の確認の窓（無効にする・2 段階認証を無効にする・パスキーを削除）の文は、アクセスキーも消えることをまだ言っていない（画面の下の説明には足した）
- stdio だけのクライアント向けの WGE 専用の橋（今は汎用の橋で足りる）

## 10. 確かめたこと

### 10.1 サーバー側（2026-12-18）

回したのは `php:8.3-apache`（PHP 8.3.36）の 1 版だけ（Docker。PHP 8.5・MySQL と MariaDB の組・Apache の下は CI に任せた）。

| 試験 | 件数 | 変更前 |
|---|---|---|
| `test-mcp.php`（新規） | 137 件が通過 | — |
| `test-standalone.php` | 1511 件 | 1505 件（増えた 6 件は、表に足した 6 行がそれぞれ「5 つの要るもののどれか」を満たすこと。ほかは中身を変えずに通過＝Cookie の道の動きは変わらない） |
| `test-security.php` | 532 件 | 532 件（「見本が表の全行に届く」に新しい 7 行の見本を足した。どの答えも `no-store`） |
| `test-db.php` | 267 件 | 265 件（目録の表 `access_keys` とその文） |
| `test-passkeys.php` | 292 件 | 292 件 |
| `test.php` | 2448 件 | — （画面の側が足した画面の名前「AI エージェントの接続（MCP）」を、`Plugins::SCREEN_NAMES` に足して通過） |
| `test-plugin-tools.php` | 831 件 | — （プラグインの JSON Schema の画面の名前に、上の 2 つを足して） |
| `test-update.php` | 255 件 | — （`tools/build-rental.php` の一式に `AccessKeys.php`・`Mcp.php` を足して、一式の入口が動く） |
| `test-words.php`・`test-site-source.php`・`test-external-login.php`・`test-editor-files.php`・`test-operations.php`・`test-db-rows.php`・`test-standalone-editions.php` | 138・186・203・2287・343・40・305 件 | — |

`test-mcp.php` の中身：

- part 1：キーで許すもの（`AccessKeys::lets`。`signed-in`・`admin`・open の POST・知らない値は、どの範囲でも通さない）、選べる範囲、名前、キーの見出し（Bearer・値だけ・`X-API-Key`・両方同じ・違えば断る・Basic は無視）、`REDIRECT_HTTP_AUTHORIZATION`
- part 2：キーの道。一覧（`scopes`・`endpoint`・`max`）、ログイン前は 401、本人確認の前は 403 `reauth`、名前・範囲・日数の誤り（本人確認より先）、書き手の `publish`、発行の答えにだけキー、表にはハッシュだけ、一覧にキーもハッシュも無い、変更の記録、20 個まで、他人のキーの削除は 404、削除してから 404、期限を過ぎると一覧から消える、設定待ちは発行できない、キーの無い `Standalone` は 404
- part 3：入口。キー無し 401（`WWW-Authenticate`、`id` の無い JSON-RPC の誤り、`wge` 無し、見出し）、作っていない・形の違う・期限切れ・削除済み・持ち主が無効のキーがどれも同じ 401 `bad-key`（答えが 1 バイトも違わない）、無効を戻すと使える、`Origin`（よそ・`null` は 403、編集画面は通る）、よその `Host` は 403、有効なセッションの Cookie だけでは 401 `no-key`、切れたセッションの Cookie を付けても `Set-Cookie` が無い、GET・DELETE は 405（`Allow: POST`）、JSON でない 415、まとめ送り -32600、壊れた JSON -32700、JSON-RPC でない・id が小数は -32600、知らないメソッド -32601、通知と応答は 202 で本文なし、`MCP-Protocol-Version`、`initialize` の版の交渉と答えの形（生の JSON で）、`ping` は `{}`、`params` の並びは -32602、断りの言葉は言語の Cookie では変わらず `x-wge-lang` で変わる、フォルダの下（`/cms/api/mcp`、一覧の `endpoint` も）、設定待ちは 403 `enroll`
- part 4：道具の一覧が範囲と役割で絞られる（読み取りのみ 11・下書きの編集まで 17・公開まで 24。管理者のキーでも増えない）、注記と `inputSchema`、範囲の外の道具と無い道具は -32602、役割を下げると公開の道具が消えて呼べず、戻すと戻る
- part 5：道具の動き。`site_info`、`source_guide`（部品の数・属性・置ける所・色・大きさ）、`get_page` はページを作らない、`create_page`（作る・既にあれば `exists`・間に作られたら `exists`・読めないソースは 422 と行と列とパーサーの言葉・データ）、`save_draft`（版・変更の記録の `actor` と `via: mcp:<id>`・409 `conflict` と相手の下書き・422）、読むだけでは記録しない、`publish_page`、公開中のページの `set_page_meta` は `edit` のキーで 403（`need: publish`・`scope: edit`）、書き手のキーでは役割の 403、`publish` のキーで通る、`stale`、`revision` が要る、`delete_page`（公開中は断る）・`unpublish_page`（2 回目は `not-live`）・削除済みの `get_page` と `create_page`・`list_deleted_pages`・`restore_page`、`request_review`・`list_reviews`・`withdraw_review`、`set_post_terms`・`list_terms`、ほかの読む道具（`text` が `structuredContent` と同じ JSON）、`get_version`、`schedule_page`・`unschedule_page`、引数の誤り 7 通り、使った時刻は 1 分に 1 回
- part 6：`GET …/draft` が無いページを作らない（行の数が変わらない）、7 種類（題名の無いトップ・対訳・サイトのページ・記事・ヘッダー・作成した共通パーツ・データ）で `POST …/load` と答えが同じ、削除済みは 404 `deleted`、表の行
- part 7：ログアウトとほかの端末のログアウトではキーが残り、自分のパスワードの変更・管理者のパスワードの再設定・無効化・2 段階認証を外す（管理者・運営者のファイル・`resetSecondFactor`）・管理者がパスキーを外す・2 段階認証の設定・外のアカウントの役割が外されたときに消える
- part 8：表の分類（`NOT_COPIED`・`KEPT`・`EXPORT_SKIPPED`、`RESTORED` に無い、目録）、どの答えにも `Set-Cookie` が無い

規則を 1 つずつ壊した複製 20 通り（キーの範囲の判定、パスワード・無効化・2 段階認証の設定・`endExternal` でキーを消すこと、`Origin`、`Host`、期限、持ち主の無効、`GET …/draft` が作らない、発行の本人確認、20 個、`create_page` の 2 つの確かめ、役割による道具の絞り込み、記録の `via`、まとめ送り、版の見出し、設定待ち、入口を Cookie の後ろへ移す）を当てた。19 通りで `test-mcp.php` が落ちた。まとめ送りの 1 通り（先頭の `[` を見る行）は、`jsonrpc` の確かめが同じものを断るので落ちず、同じ働きの行と分かったので消した（いまは「並び・`jsonrpc` が無い」で断る 1 つ）。`create_page` の間に作られた場合は、はじめ試験が無く残ったので、要求の答えを差し替えた試験を足して落ちることを確かめた。

確かめていないこと：

- MySQL・MariaDB の上での `test-mcp.php`（CI の mysql の組に足した。手元では SQLite だけ）。PHP 8.5
- Apache の下（CGI・FastCGI で `Authorization` が届かないこと、`REDIRECT_HTTP_AUTHORIZATION` が入る設定。`headersFrom` の単体の確かめだけ）
- 本物の MCP のクライアント（Claude Code の `claude mcp add --transport http`、claude.ai のカスタムコネクタ、`mcp-remote`）でつなぐこと。仕様（2025-11-25 の Streamable HTTP）は主担当が読んで確かめた範囲で実装した → 公式の SDK のクライアントでは §10.2 で確かめた
- 同時の要求（20 個の数えの錠、使った時刻の書き込みが錠を待たないこと）は、1 つの処理の中で順に呼ぶ試験だけ

### 10.2 本物のクライアントと画面（2026-12-18、主担当）

開発用のサーバー（`run-dev-standalone.sh`、`php:8.3-apache` の組み込みサーバー、サイトの形）に、MCP の公式の TypeScript SDK（`@modelcontextprotocol/sdk` 1.32.3）の `Client` と `StreamableHTTPClientTransport` でつないだ。台本は手元だけ（リポジトリに入れていない）。21 項目がすべて通った：

- 画面と同じ道でログイン → 本人確認の前の発行は 403 `reauth` → 本人確認 → `edit` と `publish` のキーを 1 つずつ発行。一覧は 2 件で、どちらのキーの文字も含まない。`endpoint` は `http://127.0.0.1:8771/api/mcp`
- `Authorization: Bearer` の `edit` のキーで `connect`（SDK が `initialize` と版の交渉を行う。`serverInfo` は `WebGenEngine` と `0.6.0`）。道具は 17 個で、公開の道具は無い
- `site_info`、`source_guide`（12957 文字）、`create_page`（版 0）、同じ id の `create_page` は `exists`、`get_page`、`save_draft`（版 1）、`<heading>` を含むソースは 422 `E_UNKNOWN_COMPONENT`（2 行 3 列とパーサーの言葉）、古い `baseRevision` は 409 `conflict`、`request_review`、`edit` のキーの `publish_page` は -32602（一覧に無い道具）
- `X-API-Key` の `publish` のキーで `publish_page`、`unpublish_page`
- 違うキーは `connect` の時点で 401（JSON-RPC の誤り -32001 と言葉）
- 変更の記録の行に `actor: admin` と、キーごとに `via: mcp:<id>`（下書き・依頼は `edit` のキー、公開・取り消しは `publish` のキー）

画面は Python の Playwright（一時のプロファイル、headless の Chromium）で同じサーバーを開いた（ブラウザの言語が英語なので英語の画面）：アカウントの画面に区画が出る、キーの一覧、発行 → 本人確認の窓 → キーを 1 回だけ出す窓（キー・接続先・`claude mcp add` のコマンド・コネクタの値）、幅 1280 と 375 で横のはみ出し 0、ページのエラー 0。日本語の画面、外のアカウントの本人確認、claude.ai のコネクタからの接続（インターネットから開けるサーバーが要る）は確かめていない

### 10.3 レビューの指摘の直し（2026-12-18。中 1・低 5・情報 3）

指摘ごとに、直す前に落ちる試験を `test-mcp.php` の part 9（と part 2 の記録の行）と `access-keys-core.test.mjs` に足し、直す前のコードで落ちることを確かめてから直した。直す前は `test-mcp.php` が 141 件通過・19 件失敗、`access-keys-core.test.mjs` が 7 通過・1 失敗。直したあとは 160 件と 8 件がすべて通過。

| 指摘 | 直す前に落ちた試験 | 直し |
|---|---|---|
| 中 1：発行とキーを消す操作の競合 | パスワードの再設定・無効化（と有効化）・無効の印（行を直に書く）・本人確認から 10 分・他人のセッション・空のトークンのあとの `issue()` で、キーが作られた（5 件） | `AccessKeys::issue()` にセッションのトークンを渡し、`BEGIN IMMEDIATE` の中で `Accounts::standing()` に読み直させる（§3.1）。外れれば 401 `unauthenticated` か 403 `reauth` で何も作らない |
| 低 2：一覧が錠で 5 秒待って例外 | ほかの接続が `BEGIN IMMEDIATE` の間の一覧が、5006 ms 待って `database is locked` | 一覧は `expires_at > 今` の SELECT だけ。期限を過ぎた行は次の発行が錠の中で消す |
| 低 3：発行の記録に中身が無い | 行に `key`・`scope`・`days` が無い | `auditMore` で足す |
| 低 4：`--db-import --replace` のあともキーが残る | 取り込みの前に作ったキーが、取り込みのあとも照合に通る | replace のとき、同じトランザクションの中で `access_keys` を空にする（§7） |
| 低 5：見えない名前 | 全角の空白・ノーブレークスペースだけの名前、幅の無い空白・結合子・BOM・ソフトハイフン・単語結合子を含む名前が通る（サーバー 7 件、道 1 件、画面の試験 1 件） | 前後の `\p{Z}` を取ってから空を断り、`\p{Cc}`・`\p{Cf}`・U+2028・U+2029 を断る。画面の `labelProblem` も同じ |
| 低 6：値だけの `Authorization` | 値の無い `Bearer`・`wge_` でない値に `X-API-Key` を添えると `key-mismatch` | 値だけのときは `wge_` で始まるものだけをキーとみなす（§4.1） |
| 情報 a：道の許可リスト | 管理者の `publish` のキーで `GET /api/presence`・`GET /api/year-check/2026` が 200 など | `Standalone::MCP_WAYS`（§4.3 の 1）。道具の道は 200 のまま |
| 情報 b：`site_info` | `account.secondFactor: "suggested"` が出る | 外す（§5） |
| 情報 c：残るリスク | — | §8 に 3 つ足した。マニュアル 15 章に、キーを変数で渡す書き方と注意を足した |

レビュー担当の PoC を、直したあとの作業コピーに当て直した（`php:8.3-apache`、1 つのコンテナの中の複数のプロセス）：

- `race-issue`（パスワードの再設定が書き込みの錠を 3 秒持つ間に発行）：`[B] answer 401 unauthenticated`、`check: alice keys in the table: []`、`check: the raced key verifies after the password change: NO (refused)`、`check: POST /api/mcp tools/list with it: 401, 0 tools`。記録の行は `{"actor":"alice","path":"/api/account/access-keys","status":401}`
- `race-real`（sleep なし、4 プロセスが発行を続ける間に 1 回）：`=== password: trials where a key issued in the race still verifies afterwards: 0 / 20`、`=== disable: trials where a key issued in the race still verifies afterwards: 0 / 20`（直す前はどちらも 20 / 20）
- `race-real.php` の準備（キーを 20 個先に作る所）だけ、`issue()` にトークンを渡す形に 1 行直して当てた（直した写しは作業コピーの外）

ほかに回した試験（直したあと、`php:8.3-apache`）：`test-standalone.php` 1511、`test-passkeys.php` 292、`test-security.php` 532、`test-db-rows.php` 40（どれも失敗 0）

### 10.4 発行の知らせと、管理者の一覧・削除（2026-12-22）

試験を先に書き、直す前のコードで落ちることを確かめてから実装した。直す前は `test-mcp.php` が `Notices::accessKeyIssued` の無い所で止まり、そこまでで 163 件通過・22 件失敗。`access-keys-core.test.mjs` は 9 通過・1 失敗。

- `test-mcp.php`（PHP 8.3.36、SQLite）：193 件通過。足したもの
  - part 10：一覧の中身（`hint`・キー・ハッシュが無い、期限切れは出ない）、`GET /api/users` の数、役割ごとの断り（書き手・編集者 403、ログイン前 401、2 段階認証の設定待ち）、発行の道が無い（403）、自分は 409、本人確認の前は 403 で消えない、ほかの人のキーの id は 404、消したキーは次の要求から 401・ほかのキーとセッションは残る、記録の行の `user` と `key`、外のアカウント、キーを渡さない入口は 404
  - part 9 の許可リストの試験に 2 本を足した：管理者の「公開まで」のキーでも、この 2 本は 403（`MCP_WAYS`）
  - part 11：発行すると確認済みのアドレスに 1 通、答えのあとに出る、キー・先頭の文字・ハッシュ・id が無い、名前・できること・有効期限がある（できることの言葉は画面の表 `access-keys.scope.*` と照らす）、アドレスの無い人・断った発行では出ない、外のアカウントではパスワードの 1 文が無い
- ほかの PHP の試験（同じ環境、どれも失敗 0）：`test-standalone.php` 1549、`test-security.php` 536、`test-mail.php` 299、`test-passkeys.php` 292、`test-sql-portable.php` 150、`test-words.php` 138、`test-external-login.php` 203、`test-db.php` 267、`test.php` 2450
- エディタの `node --test`（Node 22.19、Windows）：1499 件通過（`plugin-host-screen.test.mjs` の 4 件は別に回した）
- 画面：Playwright の一時プロファイル（Chromium、日本語の 1280px と 375px、英語の 1280px）で、発行 → 受け止めたメールの本文、数と一覧、キーボードで開く、本人確認の窓 → 削除 → 数と一覧の更新と焦点、消したキーが `/api/mcp` で 401・ほかのキーは 200、本人が先に消していたとき、パスワードの再設定のあとの数、読み込みの失敗と開き直し、横のはみ出し 0、押せる所の高さ 24px 以上を確かめた（28 項目）

**確かめていないこと**：MySQL・MariaDB の実物（足した SQL は `SELECT user, COUNT(*) … GROUP BY user` の 1 本）、PHP 8.5、Apache の下、外のアカウントの人の画面での操作（サーバー側の試験だけ）、本物のメールの送信。
