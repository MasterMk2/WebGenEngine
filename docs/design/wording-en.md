# 英語の画面の言葉（用語表）v0

管理の画面とエディタの英語の言葉の決まり（admin-english.md §7）。日本語の決まり（[wording.md](wording.md)）の言葉ごとに、英語の言葉を 1 つ決める。表の文（`packages/editor/words/en/`・`packages/server/words/en/`）はこの表に合わせる。

- 版：v0（2026-12-12、段 0）。案は担当（Claude）が書いた。**WGE に独自の概念の英語（§3.3）と、英語を母語にする人の見直しは、持ち主に聞く項目**（admin-english.md §12）。案のままで作り始め、決まったら表を直す
- `wording.md` の言葉が変わったら、この表の同じ行も見直す

## 1. 規則

1. **基準は英語の一般的な管理画面。** WordPress・Google・Microsoft の英語の画面で同じ概念を何と呼ぶかに合わせる。`wording.md` の規則 1 と同じ考え方。
2. **ボタンは動詞で始める。** 「Save」「Publish」「Add passkey」「Turn off two-step verification」。見出し・ナビ・欄の名前は名詞（「Change password」のような動作の見出しは可）。
3. **大文字は文の頭だけ（Sentence case）。** 「Two-step verification」「Signed-in devices」。固有名詞（WebGenEngine、WordPress、Google Authenticator）と、言語の名前（English）はそのまま。
4. **結果は過去形、失敗は「Could not …」と次にすること。** 「Saved.」「Deleted “{name}”.」「Could not sign in. Try again.」。`wording.md` の規則 3 に当たる。
5. **日本語の「」は “ ” にする。** 画面のボタンや欄の名前を指すときも “Add passkey” のように。だれかが付けた名前をくくるときは、名前の中の “ ” と " を ‘ ’ と ' にする（日本語の「」→『』と同じ。`quotedName`）。日本語の（）は ( ) に、・で並べた状態は「 · 」（前後に空白）にする。アポストロフィも ’ にそろえる（`site’s`・`can’t`。試験で縛る）。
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
| コンテンツ（ナビのまとまり） | Content | 2026-12-15（editor-ux.md §4.1.2） |
| デザイン（ナビのまとまり） | Design | |
| 色・スタイル | Colors & style | |
| フォント | Fonts | |
| 設定（ナビのまとまり） | Settings | 2026-12-15。前の「管理（Administration）」を分けた |
| ツール（ナビのまとまり） | Tools | 2026-12-15 |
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
| 名前を変更（エディション）／転送を削除 | Rename / Remove redirect | 2026-12-17（edition-rename.md）。エディションの画面は段 3c で英語にした（§3.x 段 3c）。断りの文（`auth.edition-renamed`・`auth.edition-changed`）とツールバーの下の行（`session.edition-*`）は英語もある |
| データ（件） | Entry | 「データ 3 件」→「3 entries」 |
| ゴミ箱 | Trash | |
| 復元 | Restore | |
| 完全に削除 | Delete permanently | |
| 切り離す | Detach | 共通パーツをページの中身に戻す |
| 差し込み口 | Slot | ページごとに変えられる所 |
| 元の内容に戻す | Restore original content | 差し込み口の中身 |
| ページ内リンク名 | Anchor name | |
| 表示の形（データ一覧の） | Display | 「data list display」 |
| データ一覧 | Data list | |
| 公開に必須 | Required to publish | |
| 見つからないときのページ | Not-found page | |
| 非公開にする | Unpublish | |
| 元に戻す | Undo | |
| 予約する | Schedule | |
| 英語版を作成 | Create English version | 「{lang}版」→「{lang} version」 |
| レイアウト | Layouts | |
| アイキャッチ画像 | Featured image | |
| カテゴリー／タグ | Categories / Tags | |
| 記事の設定 | Post settings | |
| 変更なし（エクスポート・インポート） | Unchanged | |
| 配置のチェック | Layout check | |
| まとめて修正 | Fix all | |
| ソース | Source | |
| プレビュー | Preview | |
| 検索結果のタイトル | Search result title | |
| 検索エンジンに表示しない | Hide from search engines | |
| 選択／選択する（部品を） | Select | |
| 複製 | Duplicate | |

### 3.3 段 1a で使った言葉（案。2026-12-13）

メディア・公開の依頼（確認待ち）・部品の追加・配置のチェックの表（`media`・`review`・`insert`・`align`）で使った。

| 日本語 | 英語 | 注 |
|---|---|---|
| 確認待ち | Awaiting review | 一覧の見出し。「確認待ち（3 件）」→「Awaiting review (3)」 |
| 公開を依頼／公開を依頼する | Request publishing | ボタンと窓の見出し |
| 依頼し直す／依頼済み | Request again / Requested | |
| 公開依頼中 | Publish requested | 一覧の印 |
| あなたの公開依頼 | Your publish requests | |
| 差し戻す／差し戻し | Send back / Sent back | 「Reject」は使わない（書き手に戻して直してもらう意味なので） |
| 取り下げる | Withdraw | |
| ひとこと（依頼に添える文） | Note | |
| 確認する（依頼を） | Review | |
| 公開を取り消す（公開した直後の「元に戻す」） | Undo publishing | §3.2 の「公開の取り消し（Unpublish）」とは別の操作 |
| 新しくアップロード… | Upload new… | |
| メディアから選択… | Choose from media… | 窓の見出しは「Choose an image from media」「Choose a PDF from media」 |
| 未使用／使用中 | Not used / In use | 「3 ページで使用中」→「Used on 3 pages」 |
| 選択中 | Selected | |
| 共有用の画像 | Share image | サイト設定の欄の名前 |
| 予約（公開の予約） | Scheduled | |
| 履歴 | History | |
| さらに表示 | Show more | |
| 部品（エディタのブロック） | Block | 「部品を追加」→「Add block」 |
| 絞り込み | Filter | 「ファイル名で絞り込み」→「Filter by file name」 |
| 修正（配置のチェック） | Fix | 「修正すると…」→「Fixing it …」 |
| 件（数え方） | 数える物の名前 | 「12 件」→「12 files」「3 blocks」（数の形で）。「12 件中 3 件」→「3 of 12」 |
| サイトの種類／ホームページ／ブログ／ホームページとブログ | Site kind / Website / Blog / Website & blog | 段 2a（`settings`） |
| 変更履歴／変更を取り消す | Change history / Discard changes | 段 2a・2b |
| 検索結果のタイトル | Search result title | 段 2a（`seo`） |
| 端末のフォント／テーマのまま | System fonts / Theme default | 段 2a（`design`） |
| ゴシック／丸ゴシック／明朝 | Gothic (sans-serif) / Rounded Gothic / Mincho (serif) | 日本語の書体の呼び名に、一般の呼び名を添える（`fonts.json` の `en`） |
| 案内ページ／サーバーの設定／転送中／停止中 | Redirect page / Server config / Active / Stopped | 段 2a（`redirects`） |
| レイアウト／記事一覧／トップ | Layout / Posts list / Top page | 段 2a（`layout`） |
| 既定値／既定値に戻す | Default / Reset to defaults | 段 2b（`theme-ui`） |
| 配色／メインカラー／読みやすさ | Color scheme / Primary color / Readability | 段 2b（`palette`） |
| 表示モード（自動・ライト・ダーク） | Appearance (Automatic / Light / Dark) | 管理画面の明るさ（admin-look.md。2026-12-15） |
| 詳細設定 | Advanced settings | 段 2b（`theme-ui`） |
| はじめにすること／未公開の下書き／最近の編集 | Getting started / Unpublished drafts / Recent edits | 段 3a（`home`） |
| メール通知／メールアドレスの確認コード／メールに届いた確認コード | Email notifications / Email verification code / Verification code sent to your email | 段 3a（`account-mail`） |
| セキュリティの状態／再チェック／対応が必要／確認をおすすめ／問題なし | Security status / Check again / Action required / Recommended checks / OK | 段 3a（`security`） |
| 隔離／復元／確認済みにする | Quarantine / Restore / Mark as reviewed | 段 3a（`security`） |

### 3.x 段 2c で使った言葉（案。2026-12-15）

お問い合わせ・フォームのブロック・フォームのルールの表（`inquiry`・`forms`・`rules`）で使った。

| 日本語 | 英語 | 注 |
|---|---|---|
| フォームのルール | Form rules | 画面名・見出し |
| プラグインのルール | Plugin rules | 一覧内の見出し |
| 通知の設定 | Notification settings | |
| 識別名（フォーム・欄） | Identifier | 技術用語 slug は避ける |
| 見出し（欄の） | Label | |
| 補足説明 | Help text | |
| 自動入力の種類 | Autofill | |
| 送信後に表示するページ | Page shown after sending | |
| テストメールを送信 | Send test email | |
| データの下書きを作成 | Create draft entry | ルールの動作 |
| 送信者（メール通知の） | Sender | |

### 3.x 段 2d で使った言葉（案。2026-12-15）

データの種類の表（`types`）で使った。

| 日本語 | 英語 | 注 |
|---|---|---|
| 1 行テキスト / 複数行テキスト | Single-line text / Multi-line text | 入力形式 |
| 整数 / データの参照 | Whole number / Data reference | |
| 変更を取り消す | Discard changes | データの種類の未保存取り消し |
| それでも保存 | Save anyway | 影響確認後の続行 |
| 識別名（英字） | Identifier (letters/digits) | |
| タイトルにする項目 | Title field | |
| 並び順（データの種類） | Sort order | |
| 項目名と値の組 | Label-and-value pairs | カードの `meta` |
| 詳細設定（項目の） | Advanced | |

### 3.x 段 4b で使った言葉（案。2026-12-22）

移行用プラグインの zip の表（`classic`・`acf`・`cf7`）で使った。WordPress・Contact Form 7・ACF の画面の名前は、それぞれの英語版の表記にする。

| 日本語 | 英語 | 注 |
|---|---|---|
| 変換できなかった箇所 | Could not be converted | 見出し。数は `(12)` |
| 推定／近い値／未変換 | Estimated / Nearest value / Not converted | 報告の行の札 |
| 旧サイトのアドレス／アドレスの対応表 | URL / the table of old and new URLs | 「アドレス」は、メールアドレスと区別して URL |
| 仮の写真 | Placeholder photo | |
| 今の下書きを置き換える | Replace the current draft | |
| フィールドグループ／繰り返し／柔軟コンテンツ／クローン／ギャラリー | Field group / Repeater / Flexible content / Clone / Gallery | ACF の英語版 |
| 表示の条件／条件つきの表示／オプションページ | Location rules / Conditional logic / Options page | ACF の英語版 |
| 投稿タイプ／ショートコード | Post type / Shortcode | WordPress の英語版 |
| フォームのルール（通知の） | Notification rule | Contact Form 7 のメールから作るもの |

### 3.x 段 3b で使った言葉（案。2026-12-22）

バックアップと定期実行・更新の表（`operations`・`updates`）で使った。

| 日本語 | 英語 | 注 |
|---|---|---|
| 日時を指定して公開 | Schedule / Schedule publishing | ボタン / 窓の見出し |
| 予約を取り消す | Cancel schedule | |
| 今すぐバックアップ | Back up now | |
| この時点に復元 | Restore to this point | |
| 復元前 / 更新前（バックアップの種類） | Before restore / Before update | |
| PHP の上限 / 上限を測り直す | PHP limits / Measure limits again | |
| サイト点検 | Site checks | |
| 今すぐ確認 / 今すぐ更新 | Check now / Update now | |
| 前のバージョンに戻す | Roll back to the previous version | |
| 配布元（更新の） | Update server | |

### 3.x 段 3d で使った言葉（案。2026-12-22）

プラグイン・スターターの表（`plugins`・`plugin-export`・`starter`）で使った。

| 日本語 | 英語 | 注 |
|---|---|---|
| 必要な権限 | Required permissions | 「Requested」にしない（許可しないと動かない） |
| 上の権限を許可して有効にする | Allow the permissions above and enable | |
| 同梱 | Included with WebGenEngine | 「Built-in」にしない（無効にできる） |
| サイトにコピーしてから無効にする／そのまま無効にする | Copy to site, then disable / Disable as is | |
| サイトにインポート | Import into site | プラグインとしてではなく取り込む |
| テンプレートからサイトを作成 | Create site from a template | |
| 業種 | Type of business | |
| メニューの開閉（同梱のプラグイン） | Menu toggle | |
| 一覧の絞り込み（同梱のプラグイン） | List filter | |

### 3.x 段 3c で使った言葉（案。2026-12-22）

エディションの画面の表（`edition`・`editions`）で使った。状態の言葉（Live / Preparing / Past / Stopped）は `nav.edition.*` のまま。

| 日本語 | 英語 | 注 |
|---|---|---|
| 公開を切り替える（エディションの） | Switch the live edition | ボタンは「Switch live edition」 |
| 直前の切り替え／この切り替えを取り消す | Last switch / Undo this switch | |
| 公開を停止／公開を再開 | Stop publishing / Resume publishing | |
| 「公開を停止しています」のページ | “Not available at the moment” page | 訪問者に出るページ |
| 一覧から外す | Remove from list | データは消さない |
| フォルダに移す | Move to folder | |
| アドレスに使う名前 | Address name | |
| 公開フォルダの名前 | Public folder name | |
| サイトのトップ | The top of the site | 「トップページ」（Top page）とは別 |
| 転送先を変更 | Change redirect target | 「案内ページ」は Redirect page のまま |
| 関係者に見せる | Show to your team | 閲覧の取り消しは「Revoke viewing access」 |
| 非公開の保管場所 | Private storage | |
| 残ったファイルを削除 | Delete leftover files | |
| WebGenEngine 以外で置かれたファイル | Files not placed by WebGenEngine | |
| サーバー管理者 | Server administrator | |
| 見た目 | The look | 色・スタイル、データの種類、プラグイン |

### 3.x 段 4a で使った言葉（案。2026-12-22）

「WordPress からインポート」の画面とブロックテーマの取り込みの表（`import`・`theme-parts`・`wp-theme`・`wp-export`）で使った。WordPress の画面の名前は、英語の WordPress の表記にする（Tools → Export、All content、Site Editor、Additional CSS）。

| 日本語 | 英語 | 注 |
|---|---|---|
| WordPress からインポート | Import from WordPress | 画面の題名 |
| 事前チェック | Preview check | まだ何も作らない確認 |
| 下書きとしてインポート | Import as drafts | ボタン |
| 仮の写真 | Placeholder photo | |
| 移行用プラグイン | Migration plugin | 名前は WebGenEngine Exporter |
| 試験提供 | Beta | |
| 共通パーツ | Shared part | |
| インポート前の下書き | Draft before import | 「履歴」（History）の行 |
| 近い候補 | Closest match | フォント |
| 端末のフォント | System font | |
| 余白の段階（WordPress の） | Spacing size | |
| この内容を反映 | Apply this content | 「保存」（Save）までサイトは変わらない |
| インポートできなかった項目 | Items that could not be imported | |

### 3.x 段 5b で使った言葉（案。2026-12-22）

サーバーが返すプラグインの文の表（`packages/server/words/<言語>/plugins.json`・`plugin-files.json`）で使った。`plugin.json` の項目の名前（`types`・`parts`・`slots` など）は訳さず、そのまま書く。

| 日本語 | 英語 | 注 |
|---|---|---|
| 〜にしてください（値の形） | Must be … / Use … / List … | 欄の名前のうしろに続く文なので、主語を置かない |
| この置き方では | in this setup | WGE の置き方（前段の後ろなど） |
| 画面から追加・インポート | from the admin screens | |
| 1〜5 個、[ ] で囲んで並べてください | List 1 to 5 …, enclosed in [ ] | |
| 重なる（名前が） | has the same name as … / clash | |
| 止まる（プラグインが） | stop | 「有効だが動いていない」は is not running |
| 先に有効な | enabled first | |
| 動作していません | is not running | |
| 定義（共通パーツの） | definition | `*.wge` の中身 |
| 注釈（CSS の） | comment | |
| 規則／宣言（CSS の） | rule / declaration | フォームのルールは form rule |
| 版 | version | |
### 3.x 段 5c で使った言葉（案。2026-12-22）

サーバーが返す、データの種類・フォームのルール・サイト設定・履歴の文（`packages/server/words/` の `data`・`rules`・`forms`・`site`・`api`・`backups`）で使った。画面の表（`packages/editor/words/en/`）に同じ文があるものは、その言い方にそろえた。

| 日本語 | 英語 | 注 |
|---|---|---|
| 処理時間（の上限） | Execution time | PHP の max_execution_time |
| サーバー会社 | Hosting provider | 「サーバー管理者」（Server administrator）とは別 |
| データの種類の id | Data type ID | |
| 使えない項目です（JSON の） | Unknown key | ファイルの中の名前。画面の「項目」（Field）とは別 |
| （履歴の）版 | Version | |
| この時点に復元 | Restore to this point | バックアップの画面のボタン |
| ページの書き直し | Rewriting the pages | 公開中のページを作り直して書くこと |
| 共通パーツ（ソースの `<Part>`） | Shared part (`<Part>` in the source) | |
| レイアウト（ページ・英語） | Layout (Page · English) | |
| 番号／受信日時（CSV の見出し） | Number / Received | |
| 既読／未読 | Read / Unread | |
| チェックあり／チェックなし | Checked / Not checked | |
| サイトのソース一式 | The whole source of a site | zip の README |
### 3.x 段 5d で使った言葉（案。2026-12-22）

エディションのサーバーの文（`packages/server/words/<言語>/editions.json`）で使った。画面の言葉は段 3c の表のまま。API の項目名（`archivePath`・`confirm` など）は訳さない。

| 日本語 | 英語 | 注 |
|---|---|---|
| 準備中のエディション | An edition being prepared | 状態の札は「Preparing」のまま |
| 過去のエディションになる | Becomes a past edition | |
| 現在のサイトを残すフォルダ | The folder to keep the current site in | |
| コピー元のエディション | The edition to copy from | |
| サイトの種類 | Site kind | サイト名・ブログ・言語の有無 |
| 検索エンジンに表示しない | Hidden from search engines | 公開範囲 |
| リンク（ファイルの） | Symbolic link | ページのリンク（Link）と分ける |
| 移動したファイルの控え | The copy kept of a file moved … | |
| 元に戻す（記事・ファイル） | Move back / put back | 切り替えそのものは「Undo」 |
| （アドレスが）リンク切れになる | Stops working | |
| ドキュメントルート | Document root | ウェブサーバーの設定 |
### 3.x 段 5e で使った言葉（案。2026-12-22）

インポートの報告（サーバーが返す文）で使った。画面の側（段 4a・4b）と同じ言葉は載せない。

| 日本語 | 英語 | 注 |
|---|---|---|
| アドレスの対応表 | Table of old and new URLs | `content/links.json` |
| 部品（ページに置くもの） | Block | 「HTML」の部品は “HTML” block |
| 再利用ブロック | Reusable block | WordPress の名前 |
| 仮の名前 | Placeholder name | サイト名が無いとき |
| 検索結果のタイトル | Search result title | エディタの欄の名前 |
| エディタの右の欄 | Settings panel on the right of the editor | |
| お問い合わせフォームの部品 | “Contact form” block | |
| 識別名（フォームの） | Identifier | |
| 番号 5（WordPress の） | ID 5 | |
| （名前なし） | (no name) | ファイルの名前が無いとき |
| 〜から後はインポートしていません | Nothing from here on was imported | |
| 移せない値 | Values that could not be imported | |
| ヘッダーは作成しません（区画が主語の文） | Header: not created, because … | 「{area}: …」の形。冠詞と数を文の中で決めない |
### 3.x 段 5f で使った言葉（案。2026-12-22）

利用者へのメールの表（`mail`・`mail-forms`）と、断りの文の表（`notices`）で使った。画面とボタンの名前は、エディタの表の言葉に合わせた。

| 日本語 | 英語 | 注 |
|---|---|---|
| 【サイト名】… | [Site name] … | 件名の始まり |
| ―― | -- | 本文の区切り |
| 編集画面 | admin interface | メールの中で。画面の名前は “Account” page のように書く |
| 新しい端末からのログイン | Sign-in from a new device | |
| 心当たりがない | If this was not you | 自分の操作の知らせ。アクセスキーは do not recognize |
| メールアドレスの確認コード | Email verification code | 2 段階認証の確認コードと分ける |
| 公開の依頼が届きました | New publish request | |
| 差し戻されました | was sent back | |
| セキュリティの確認が必要です | Security needs attention | 件名 |
| セキュリティの問題が解消しました | Security problem resolved | 件名 |
| 本体ファイルの照合 | Core file verification | |
| お問い合わせが届きました | New inquiry | 件名 |
| 通知のテスト | Test notification | 件名 |
| 宛先 | Recipient | |
| サーバー管理者 | Server administrator | WGE の管理者（administrator）と分ける |
| 2026年12月3日 10:00 | Thu, Dec 3, 2026, 10:00 | いつも年を付ける |
### 3.x 段 5g で使った言葉（案。2026-12-22）

ソースのパーサーと書き出し器の誤りの文の表（`packages/source/words/en/source-errors.json`）で使った。部品の名前（`<Section>`）と属性の名前（`src`）は、そのまま書く。

| 日本語 | 英語 | 注 |
|---|---|---|
| ページのソース | Page source | |
| 部品 | Block | 段 1a と同じ。「<Txt> という部品はありません」→「There is no block named <Txt>」 |
| 属性 | Attribute | 誤りの文は属性の名前で始める（「src can only …」）。画面が欄の名前に置き換えるため |
| 終了タグ | Closing tag | |
| 閉じられていません | is not closed | |
| ここには置けません | cannot be placed here | |
| 〜までにしてください（上限） | Keep it to at most … | |
| 差し込み口 | Slot | |
| 表示の形の「項目」 | Field | データの種類の項目 |
| 入力形式 | Field type | データの種類の画面と同じ |
| 仮の画像 | Placeholder image | |
| 見出し 1 | Heading 1 | |
| {種類}のレイアウト | this layout ({kind}) | 種類は Post / Posts list / Page / Top page |
| 折りたたみ | Collapsible | |
| 言語切り替え | Language switcher | |
| 読み込み元（スクリプトの） | Source | |

### 3.x 段 6 で使った言葉（案。2026-12-23）

`tools/installer.php` の `wgi_table()` と `tools/diagnose.php` の `wge_table()` で使った。

| 日本語 | 英語 | 注 |
|---|---|---|
| インストーラー | Installer | |
| インストール（画面の名前） | Install | |
| 設置・設置する | Installation / Install | 「設置を始める」→ “Start installation” |
| 環境の確認 | Server check | 診断（サーバー診断）も “server check” |
| 診断スクリプト | Check script | |
| 要対応 | To fix | |
| 注意（確認・診断の結果） | Warning | |
| NG（診断の結果） | Failed | |
| 参考（診断の結果） | Info | |
| 公開フォルダ・公開ディレクトリ | Public folder | |
| サーバー会社 | Hosting provider | |
| サーバーの管理画面 | Hosting control panel | |
| ファイルマネージャー | File manager | |
| テーブル接頭辞 | Table prefix | |
| 照合順序 | Collation | |
| 後片付け | Clean up | |
| 最初からやり直す | Start over | |
| 代わりの方法 | Another way | |

## 4. 試験と見直し

- 表の照合（`packages/editor/words.test.mjs`）：英語の表に日本語の字が残っていないこと（例外は、言語の名前「日本語」と、インストーラーの、サーバー会社の管理画面の項目名に括弧で添える日本語の名前だけ）、`{name}` が日本語の表とそろうこと、数の形に `one` と `other` があること、サーバーの文が「.」で終わること
- 英語を母語にする人の見直し：**決めていない**（admin-english.md §12。人と費用が要るので持ち主に聞く）
