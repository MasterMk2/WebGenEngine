# 英語の画面の言葉（用語表）v0

管理の画面とエディタの英語の言葉の決まり（admin-english.md §7）。日本語の決まり（[wording.md](wording.md)）の言葉ごとに、英語の言葉を 1 つ決める。表の文（`packages/editor/words/en/`・`packages/server/words/en/`）はこの表に合わせる。

- 版：v0（2026-12-12、段 0）。案は担当（Claude）が書いた。**WGE に独自の概念の英語（§3.3）と、英語を母語にする人の見直しは、持ち主に聞く項目**（admin-english.md §12）。案のままで作り始め、決まったら表を直す
- `wording.md` の言葉が変わったら、この表の同じ行も見直す

## 1. 規則

1. **基準は英語の一般的な管理画面。** WordPress・Google・Microsoft の英語の画面で同じ概念を何と呼ぶかに合わせる。`wording.md` の規則 1 と同じ考え方。
2. **ボタンは動詞で始める。** 「Save」「Publish」「Add passkey」「Turn off two-step verification」。見出し・ナビ・欄の名前は名詞（「Change password」のような動作の見出しは可）。
3. **大文字は文の頭だけ（Sentence case）。** 「Two-step verification」「Signed-in devices」。固有名詞（WebGenEngine、WordPress、Google Authenticator）と、言語の名前（English）はそのまま。
4. **結果は過去形、失敗は「Could not …」と次にすること。** 「Saved.」「Deleted “{name}”.」「Could not sign in. Try again.」。`wording.md` の規則 3 に当たる。
5. **日本語の「」は “ ” にする。** 画面のボタンや欄の名前を指すときも “Add passkey” のように。日本語の（）は ( ) に、・で並べた状態は「 · 」（前後に空白）にする。
6. **文は「.」で終える。** サーバーが返す文（`message`）は、画面がそのうしろに自分の文を続けるので、必ず「.」で終える（試験で縛る）。
7. **数で形が変わる言葉は、表の値を `{"one": …, "other": …}` にする**（admin-english.md §2.3）。
8. **内部の仕組みを説明しない・技術用語を出さない**（`wording.md` の規則 4、要件 R2）は英語でも同じ。ただし、サーバー管理者に向けた文の設定名（`settings.php`・`siteHtaccess`・`first-admin.txt`）は、日本語の文と同じくそのまま書く。

## 2. ログインとアカウント（段 0）

| 日本語 | 英語 | 注 |
|---|---|---|
| ログイン（動作・ボタン・見出し） | Sign in | 名詞でも「Sign in」。「Login」「Log in」は使わない |
| ログアウト | Sign out | 端末を指すときは「Sign out this device」 |
| ログインし直す | Sign in again | |
| ログイン中の端末 | Signed-in devices | |
| アカウント（画面名） | Account | |
| アカウント設定 | Account settings | |
| ユーザー管理 | Users | 見出しとツールチップ |
| ユーザー名 | Username | |
| パスワード／現在のパスワード／新しいパスワード | Password / Current password / New password | |
| 初期パスワード | Initial password | |
| 2 段階認証 | Two-step verification | 「2FA」は出さない |
| 確認コード | Verification code | |
| 認証アプリ | Authenticator app | |
| バックアップコード | Backup code | |
| 再発行（バックアップコード） | Get new backup codes | |
| 再設定（2 段階認証・機種変更） | Set up again | |
| 再設定（パスワード、管理者が） | Reset | |
| 無効にする（2 段階認証） | Turn off | wording.md §3.1 |
| 有効にする／無効にする（アカウント） | Enable / Disable account | |
| パスキー | Passkey | |
| パスキーを追加 | Add passkey | |
| 最近追加 | Recently added | |
| 本人確認 | Confirm it’s you | 窓の見出し |
| セットアップ用パスフレーズ | Setup passphrase | |
| 管理者／編集者／書き手 | Administrator / Editor / Writer | 役割の名前。文の中でも頭は大文字 |
| 表示する言語 | Display language | |
| 自動（ブラウザの設定に合わせる） | Automatic (follow the browser's setting) | |
| サーバー管理者 | Server administrator | wording.md §3.2 |
| 一覧（ツールバーのリンク） | List | |

## 3. 画面の名前と概念（案）

### 3.1 ナビ（段 0 で表へ移した）

| 日本語 | 英語 | 注 |
|---|---|---|
| ホーム | Home | |
| 記事一覧／ページ一覧／記事・ページ一覧 | Posts / Pages / Posts & pages | |
| メディア | Media | |
| お問い合わせ | Inquiries | 「Messages」と迷った。フォームの答えの一覧。持ち主に見てもらう |
| デザイン（ナビのまとまり） | Design | |
| 色・スタイル | Colors & style | |
| フォント | Fonts | |
| 管理（ナビのまとまり） | Administration | |
| プラグイン | Plugins | |
| セキュリティ | Security | |
| サイト設定 | Site settings | |
| データの種類 | Data types | |
| エディション | Editions | wording.md §3.3（持ち主の決定）の英語。持ち主に見てもらう |
| アドレスの転送 | Redirects | |
| バックアップと定期実行 | Backups & scheduled tasks | 「cron」は括弧の中でだけ |
| エクスポート・インポート | Export & import | |
| WordPress からインポート | Import from WordPress | |
| 管理メニュー／メニュー | Admin menu / Menu | |

### 3.2 これからの段で使う言葉（案。段ごとに確かめる）

| 日本語 | 英語 | 注 |
|---|---|---|
| 公開／公開の取り消し | Publish / Unpublish | |
| 下書き | Draft | |
| 共通パーツ | Shared parts | ヘッダーとフッター |
| 事前チェック | Preview check | wording.md §3.3 |
| 確認用サイト | Preview site | |
| 公開範囲 | Visibility | 値は Public / Hidden from search engines / Private |
| 表示名 | Display name | |
| データ（件） | Entry | 「データ 3 件」→「3 entries」 |
| ゴミ箱 | Trash | |
| 復元 | Restore | |
| 完全に削除 | Delete permanently | |
| サイトの種類／ホームページ／ブログ／ホームページとブログ | Site kind / Website / Blog / Website & blog | 段 2a（`settings`） |
| 変更履歴／変更を取り消す | Change history / Discard changes | 段 2a（`settings`） |
| 検索結果のタイトル | Search result title | 段 2a（`seo`） |
| 端末のフォント／テーマのまま | System fonts / Theme default | 段 2a（`design`） |
| 案内ページ／サーバーの設定／転送中／停止中 | Redirect page / Server config / Active / Stopped | 段 2a（`redirects`） |
| レイアウト／記事一覧／トップ | Layout / Posts list / Top page | 段 2a（`layout`） |

## 4. 試験と見直し

- 表の照合（`packages/editor/words.test.mjs`）：英語の表に日本語の字が残っていないこと（言語の名前「日本語」だけ例外）、`{name}` が日本語の表とそろうこと、数の形に `one` と `other` があること、サーバーの文が「.」で終わること
- 英語を母語にする人の見直し：**決めていない**（admin-english.md §12。人と費用が要るので持ち主に聞く）
