# エディション：1 つの編集サーバーで、サイト一式を年ごとなどに持つ（v0）

- 状態: 段 1 を実装（2026-12-04、ブランチ `feat/editions-1-20261204`）。段 3（入れ替え・過去のエディション・記事の移動・取り消し）を実装（2026-12-05、ブランチ `feat/editions-3-20261205`）。段 2 のうち前段の道（一覧の足し・設定・外す・テーマ・型・入れ替えの `retire` と案内ページ・時間切れ対策。§6）を実装（2026-12-05、ブランチ `feat/editions-2-20261205`）。写して作る（§8.2）と、WGE の画面「年のサイト」の最初の形（一覧と作る。§8.3）を実装（2026-12-05、ブランチ `feat/edition-copy-20261205`）。設定・外す・入れ替え（下見つき）・取り消しの画面を「年のサイト」に足した（§8.4。2026-12-06、ブランチ `feat/editions-manage-ui-20261206`）。テーマとデータの型の画面を「年のサイト」の行から開くページとして足した（§8.5。2026-12-07、ブランチ `feat/editions-theme-types-ui-20261207`。前段のアプリの画面は、これで WGE へ移せる）
- フォルダ式（2026-12-12、ブランチ `feat/edition-folders-20261212`。§14）: どの年もフォルダ（`2026/`）に置き、サイトのトップ（根の `index.html`）から選んだ年へ転送する置き方。段 A（フォルダへ移す・トップの転送先・フォルダ式の切り替え・編集できる過去・画面）。年ごとの別アドレス（`2026.hoge.com`）は段 B
- 実装（見せ方。2026-12-07、ブランチ `feat/edition-visibility-20261207`。§5.1・§5.2）: `packages/server/EditionVisibility.php`（見せ方を変える・場所を移す・失敗したときの戻し）、`StoppedPages.php`（公開中を止めたときの「公開を停止しています」のページと表 `stopped_pages`）、`PrivateView.php`（非公開の版を見せる道と切符・server.md §6.5）、`Editions.php`（表 `edition_visibility`・置き場と URL・一覧の `visibility`）、`MovedPages.php`（非公開の過去の版の案内ページを外して控える `moved_pages_hidden`）、`EditionSwitch.php`（入れ替えとの組み合わせ）、`trusted-front.php`（`--edition-visibility`・`WGE_VIEW_ORIGIN`・見せる道の入口）。画面はまだ（「年のサイト」に足すのは次の PR）→ 同じ日に次の PR で足した（下の行、#74。§8.6）
- 実装（見せ方の画面。2026-12-07、ブランチ `feat/edition-visibility-ui-20261207`。§8.6）: エディタの `editions.mjs`（各行の札・「委員に見せる」・残りの知らせ・パネル「見せ方」と「片付ける」「見られる人を締め出す」）・`editions-core.mjs`（読み方・選べるもの・変えると起きること・断りと結果の文）・`edition-core.mjs`（エディタの札）・`editor.css`。サーバーは `trusted-front.php`（`WGE_VIEW_LINK`・一覧の `viewLink`／`viewOff`・ping の `visibility`）と `Editions.php`（人が頼んだ変更は錠を少し待つ）
- 実装（テーマと型の画面）: エディタの `theme.html`・`theme.mjs`・`theme-core.mjs`（テーマ。規則は書き出し器の `validateTheme` と `schema.json` を読む）、`types.html`・`types.mjs`・`types-core.mjs`（データの型）、`edition-page.mjs`（2 つのページが分け合う道と読み直し）、`admin-dom.mjs`（`editions.mjs` と分け合う DOM の小物）、`editions.mjs`（行のリンク）。共有の試験データ `packages/server/fixtures/declarations.json`（`test.php` と `types-core.test.mjs`）。サーバーは変えていない
- 単独の形の 1 つのサイト（2026-12-09、site-settings.md）: テーマと型を書く部分（§4 の検査・履歴・`expectedHash`・書き直しと戻し）は `SiteFiles.php` に出し、`EditionAdmin.php` と単独の形の `SiteAdmin.php` が使う。`theme.html`・`types.html` は、`#e=` が無く単独の形のとき（ping がログインした人を言う）、`edition-page.mjs` が道を `/api/theme`・`/api/types` に読み替える。前段の形の答え・ファイルは変えていない
- 実装（管理の画面）: エディタの `editions.html`・`editions.mjs`（設定・外す・入れ替え・取り消しのパネル、答えが届かないときの読み直し）・`editions-core.mjs`（答えの読み方・判定・文）、`EditionAdmin.php`（設定の `hash` と `expectedHash`。§4）
- 実装（写して作る）: `packages/server/EditionCopy.php`（写すものの読み方・下見・写す・読み直し・つながらないリンク）、`Editions.php`（`copy` と `dryRun`、作るの順番と失敗したときの片付け）、`Api.php`（`forCopy`：このエディションがページをどう見分けるか）、`Design.php`（`forCopy`・`startWith`）、`Site.php`（`urlAttributesOf`）、`trusted-front.php`（`--copy-from`・`--copy-items`・`--copy-entries`・`--dry-run`）、エディタの `editions.html`・`editions.mjs`・`editions-core.mjs`（画面）と `posts.mjs`（入口）
- 実装（段 2 の道）: `packages/server/EditionAdmin.php`（一覧の足し・設定・テーマ・型・外す）、`MovedPages.php`（案内ページと表 `moved_pages`）、`EditionSwitch.php`（`retire`・案内ページ・その戻し）、`Editions.php`（共有の錠・入れ替えの番号・`switchedAt`）、`Api.php`（記録のままの案内ページの上に書ける）、`Front.php`・`trusted-front.php`（道・番人の例外・時間切れ対策・`--retire`・`--no-stubs`）、`Backups.php`（`moved_pages` は復元で残す）
- 実装（段 1）: `packages/server/Editions.php`（台帳・置き場・設定の読み方と検査・作る）、`trusted-front.php`（エディションごとに開く・`--edition-create`・`--rebuild --edition`・cron）、`Front.php`（`/e/<id>` と `/api/editions`）、`Api.php`・`Blog.php`（ping の `edition`・検索除け）、`Cron.php`（エディションの誤りを記録に合わせる）、`Backups.php`（台帳は復元で残す）、書き出し器の `head.robots`（rendering.md §5）、エディタの `edition-core.mjs`（札と、開いたエディションへの固定）
- 実装（段 3）: `packages/server/EditionSwitch.php`（下見・入れ替え・失敗したときの戻し・取り消し）、`Editions.php`（錠・過去の場所の名前・入れ替えの記録 `edition_switches`）、`Site.php`（`withOuter`：過去のエディションの中から根へ向かうリンク）、`Api.php`（`past`：ブログを書かない・`reserved`：過去のフォルダへの道を断る・`postIds`）、`trusted-front.php`（`--edition-switch`・`--edition-switch-undo`・過去の開き方・入れ替えの最中の書き込みを断る）、`Front.php`（入れ替えの道）、`Backups.php`（入れ替えの記録は復元で残す）
- 持ち主の決定（2026-12-07、見せ方）
  - エディションごとに、見せ方を **公開／検索避けだけ／非公開** から選べるようにする（§5.1）
  - 非公開の版を見られるのは「前段にログインした人全員」。WGE の言葉では「前段が見てよいと認めた人」で、誰を認めるかは前段が決める（前段が切符を出す。server.md §6.5）
  - 既定は今のまま: 公開中は公開、準備中は検索避けだけ、過去は公開。**既定のままなら、この版を入れても公開物は 1 バイトも変わらない**
  - 公開中も非公開にできる（同じ日の 2 回目の決定）。非公開にしても根を空にせず、「ただいま公開を停止しています」のページを置く（§5.2）。非公開にするときは名札を打って確かめる
- 持ち主の決定（2026-12-05 夜、3 回目）
  - サイトの一生（作る→用意→確かめる→公開→入れ替え→過去）は、WGE が管理の画面ごと受け持つ。前段はログイン・権限・中継だけで、画面を作らず WGE の画面を中継する（書体・プラグインの画面と同じ形。workflow.md）
  - 最初に作るのは「写して作る」（§8.2）
- 持ち主の決定（2026-12-05、2 回目）: エディションの操作を、サーバーのファイルやコマンドラインに頼らず、前段のアプリの画面だけで済むようにする
  - 作る・外す・入れ替え・取り消しを押せるのは、前段が `manage` を許す人（プラグインの有効化と同じ人）
  - テーマ（色・大きさ・飾り）と一覧のデータの型は、画面から直せるようにする（WGE は前段の `manage` の道で受け、検査・履歴・書き直しをする。§4・foundation.md §1）。プラグイン（公開ページで動くスクリプト）は今どおりサーバーに置く人だけ
  - 入れ替えでサイトの根から消える道には、WGE が「過去のフォルダの同じページへ移る案内ページ」を置く（§9.2）。配るウェブサーバーの転送の設定には頼らない
- 持ち主の決定（2026-12-05）
  - 来年の前に、委員の練習として「お礼版」を作り、**公開する**。順番は「今のサイト（公開中）→ お礼版（公開中）→ 来年のサイト（公開中）」。お礼版を公開するとき今のサイトは過去として `2026/` に、来年のサイトを公開するときお礼版も過去として別のフォルダ（例 `2026-thanks/`。名前は入れ替えのときに運営者が決める）に残す
  - お礼版は見た目（テーマ・型・プラグイン）だけ今のサイトから写し、ページは白紙から作る（`--files-from`。§8）
  - だから入れ替え（段 3）を段 2 より先に作る。過去のエディションはいくつあってもよい
- 持ち主の決定（2026-12-04）
  - 来年のサイトは、今のサイトとは別の「サイト一式」として作る。ページの下書きではなく、ヘッダー・フッター・テーマ・データの型まで含めて作り直す
  - 別の編集サーバーを立てる形ではなく、**WGE に、サイト一式を複数持つ機能を作る**
  - 入れ替えたあと、前のサイトは「過去の年」として、サイトの中のフォルダ（例: `2026/`）に残す
  - 作っている間のサイトは、URL を知っていれば見られる。検索エンジンには出さない（合言葉は付けない）
  - 前段の形では、前段のアプリの画面から、どのエディションを直すかを選べるようにする
  - **ブログはエディションをまたいで 1 本**（読む人から見て `/blog/` が年をまたいで続く。§9.1）
  - 準備中のエディションに公開できる人は、公開中と同じ人（前段の形では前段が決める）
  - すぐ作り始める（段 1 を先に進める）
- 未決は §12

## 1. 言葉

WGE では「版」はもう使っている（ページの版 `versions`、デザインの版 `design_versions`）。サイト一式の単位には別の言葉を使う。

| 言葉 | 意味 |
|---|---|
| エディション | サイト一式。ページ・共通の部分（ヘッダー・フッター）・一覧のデータ・画像・デザイン（書体）・テーマ・型の宣言・プラグイン・サイトの設定（名前・言語・アイコンなど）を持つ。id は小文字の英数字とハイフン（例: `2027`）。画面には名札（例: 「2027 年のサイト」）を出す |
| 公開中のエディション | サイトの根（`WGE_SITE_DIR`・`WGE_SITE_URL`）に書き出すもの。いつも 1 つ |
| 準備中のエディション | 試しの場所に書き出すもの。検索除けを付ける（§5）。いくつあってもよい |
| 過去のエディション | 入れ替えで公開中から外れたもの。サイトの中のフォルダ（例: `2026/`）に書き出したまま、読むだけになる |
| 入れ替え | 準備中のエディションを公開中にし、それまでの公開中を過去にする操作（§9） |
| 見せ方 | エディションを誰に見せるか（§5.1）。公開（だれにでも）・検索避けだけ（だれにでも。ただし検索エンジンには出さない）・非公開（前段が認めた人だけ、見せる道で）。状態とは別に持つ |
| 停止中 | 公開中のエディションを非公開にしたときの、サイトの根の形（§5.2） |

## 2. 何をするか・しないか

する:

- 1 つの編集サーバーの中で、エディションを作り、選んで直し、準備中の場所に公開して見て、時が来たら入れ替える
- 前段の形（server.md §6）で使えるようにする。単独の形（standalone.md）にも同じ道（§6）を足すつもりだが、ログインの画面・Cookie の範囲・`base` との関係はまだ読んでいない（§12）

しない:

- ページ単位で、エディションをまたいで行き来させること（あるエディションのページを別のエディションへ「移す」操作）。写して作る（§8）だけ
- 公開中のサイトの一部だけを先に新しいエディションに切り替えること。入れ替えはいつもサイト一式
- 準備中のサイトに合言葉を付けること（必要なら、配るウェブサーバーの側で付ける）

**エディションを作らなければ、答え・書き出すファイル・データベースの表は今と 1 バイトも変わらない。** 台帳の表（§3）は最初のエディションを作るときに作る。`ping` の答えに足す項目（§6）も、台帳があるときだけ出す。例外は作る道 `POST /api/editions` だけ（台帳が無くても答える。エディタの見出しが無い要求は、前の 404 ではなく 403）。単独の形では一覧 `GET /api/editions` も台帳が無いときに答える（`editions: []` と、今のサイトの既定の名前 `current`。何も書かない。standalone-editions.md §2.3・§0.8）。

## 3. 持ち方

最初のエディションは、今の `WGE_DATA` そのものとする。**今のデータを移さない。**

```
WGE_DATA/
  wge.sqlite          最初のエディションの表＋サーバー全体の表（今のまま）
  theme.json types.json plugins/ backups/   最初のエディションのもの（今のまま）
  history/            最初のエディションのテーマと型の前の版（画面から直したとき。§4）
  private-site/       最初のエディションが非公開のときの書き出し先（§5.1）
  audit.jsonl         変更の記録。全部のエディションの分をここに 1 つ（道に /e/<id> が入るので区別できる）
  editions/
    2027/
      wge.sqlite      このエディションの表だけ
      site.json       このエディションのサイトの設定（§4）
      theme.json types.json plugins/   運営者のファイル（無くてよい。テーマと型は画面からも置ける。§4）
      history/        テーマと型の前の版（§4）
      backups/        このエディションのバックアップ（operations.md §3 と同じ形）
      site/           準備中の書き出し先（既定。§5）
      private-site/   非公開のときの書き出し先（§5.1。どのウェブサーバーも配らない）
  editions-removed/
    2028-20261205-101500/   外したエディション（§8.1）。data/（editions/2028/ だったもの）と site/（WGE_PREVIEW_DIR/2028/ だったもの）
  switch-retired/
    3/                入れ替え 3 で根から外したファイルの元のバイト（§9。取り消しで根に戻す）
  switch-removed/
    4/                フォルダへ移す 4 の途中で根から消したファイルの元のバイト（§14.14。終われば消える）
```

表の仕分け:

| どこ | 表 |
|---|---|
| サーバー全体（`WGE_DATA/wge.sqlite` だけ） | `users`・`sessions`・`session_info`・`login_attempts`・`second_factors`・`recovery_codes`・`operator_files`（利用者とログイン）、`svc_nonces`（前段の署名）、`cron_runs`（cron の動き）、**`editions`（台帳。新しい表）**・`edition_switches`（入れ替えの記録。§9）・`moved_pages`（根に置いた案内ページ。§9.2）・`edition_visibility`（選んだ見せ方。§5.1）・`stopped_pages`（停止中のページ。§5.2）・`moved_pages_hidden`（非公開の過去の版の案内ページの控え。§5.1）・`view_tickets`（使った切符。server.md §6.5） |
| エディションごと（それぞれの `wge.sqlite`） | `pages`・`versions`・`page_meta`・`deleted_pages`・`page_lang`・`schedules`・`review_requests`・`design_draft`・`design_versions`・`plugin_state`・`site_files`・フォームが受けたもの |

- 最初のエディションの `wge.sqlite` には両方が入る（今のまま）。2 つ目からのファイルには、エディションごとの表だけを作る
- `editions` の 1 行: `id`・`label`（名札）・`state`（`live`・`preparing`・`past`）・`dir`（データの置き場。最初のエディションは `.`）・`archive_path`（過去のときのフォルダ。例 `2026`）・`created_at`・`switched_at`。公開中はいつも 1 行だけ（データベースで保証する）
- 台帳を作るとき、最初のエディションに id と名札を付ける（運営者が CLI で付けるか、画面で最初のエディションを作るときに聞く）。単独の形では既定の名前がある（サイトの時間帯の今年の西暦と「2026 年度」。台帳は今までどおり 2 つ目を作るときに書き、それまでは一覧の答えの `current` と画面の 1 行で今のサイトを最初のエディションとして見せる。standalone-editions.md §0.8）
- バックアップ（operations.md §3）はエディションごと。戻すのはそのエディションの表と画像だけ。サーバー全体の表は戻さない（今の `Backups::RESTORED` の考えのまま）

**画像の一次データは公開フォルダの `media/` にある**（`Api` が `siteDir/media/` に書き、バックアップは `backups/media/` に写す）。だから、準備中の書き出し先も、運営者のバックアップの対象に入れなければならない。既定の書き出し先を `editions/<id>/site/`（`WGE_DATA` の中）にするのはこのため。

## 4. エディションの設定

今は環境変数（`WGE_SITE_NAME`・`WGE_SITE_NAME_EN`・`WGE_SITE_LANGS`・`WGE_SITE_ICON`・`WGE_SITE_IMAGE`・`WGE_SITE_PAGE_TYPE`・`WGE_BLOG_TITLE`）で、サーバーに 1 組。

- 最初のエディションは、今のまま環境変数を使う
- 2 つ目からは `editions/<id>/site.json` に同じ項目を、どれも文字列で持つ: `name`（`WGE_SITE_NAME`）・`nameEn`・`nameJa`（`WGE_SITE_NAME_EN`・`_JA`）・`langs`（`ja,en` の形）・`icon`・`image`・`pageType`・`blogTitle`。2026-12-09 から `verification`（`WGE_SITE_VERIFICATION`、Search Console の確認の文字列）・`analytics`（`WGE_SITE_ANALYTICS`、Google アナリティクスの測定 ID）も。この 2 つは見せ方が「公開」のエディションにだけ書く（analytics.md §3.3）。2026-12-11 から `tagManager`（`WGE_SITE_TAG_MANAGER`、Google タグ マネージャーのコンテナ ID。同じく「公開」のエディションにだけ書き、`analytics` と一緒には持てない。tag-manager.md）も。知らない項目と文字列でない値は誤り。読み方と断り方は環境変数と同じ（`Editions::checkSettings` を両方で使う。中身は `Site::validName`・`parseLangs`・`parseShare`・`parseNames`）。誤りがあれば、そのエディションだけが 503（`not configured`。ほかのエディションは動く）
- `site.json` は作るときに書く（作る人が名札と名前を入れ、残りは写し元のエディションから写す）。あとから前段の `manage` の道で丸ごと置き換えられる（`POST /api/editions/{id}/settings`。§6）。サイトの名前やアイコンは、公開ページに出る文字と画像の道で、スクリプトを出す経路ではないので、foundation.md §1 の「運営者が置くもの」には当たらない
  - 楽観の錠（2026-12-06、画面「年のサイト」のため）: GET の答えの `hash` は `site.json` の SHA-256（ファイルが無ければ null。最初のエディションも null）。POST の本文に `expectedHash` があれば、エディションごとの錠の中で今のファイルと比べ、違えば 409 `settings-changed`（今の `hash` つき。何も書かない）。形の違う `expectedHash` は 400。`expectedHash` が無ければ前と同じく比べずに書く（前段の古い画面のため）。答えの `hash` は書いたバイトの SHA-256 で、次の GET と同じ
  - 置き換えの検査は環境変数と同じ `Editions::checkSettings`。最初のエディションは環境変数なので、道では変えない（409 `edition-first-settings`。読むのは `fromEnvironment: true`）
  - サイトの種類は道では変えない: 名前（`name`）とブログ名（`blogTitle`）の、空と空でないの入れ替わりは 422 `site-settings`（`key` つき）。種類が変わると、書いたページの道と記事の見分け方が変わり、台帳と合わなくなるため（取り決めの外で足した断り）。ただし、サイトにブログ名を空から付けるのは、道の無いページ（付けると記事になるもの）が 1 つも無いときだけ許す（入れ替えの下見の `blog-needed` を画面から直せるように）
  - `site.json` が読めない（手で壊した）ときも、GET は 200 で項目を "" にして `problem` を付け、POST で置き換えれば直る。そのときの種類は、書いたものから見る（台帳 `site_files` に行があればサイト、書き出し先に `blog/` があればブログつき。どちらも無ければ何でも通す）。種類が変わる置き換えは同じく 422
  - 置き換えたら、そのエディションの公開したページを書き直す（`--rebuild --edition` と同じ。開き直せないときの扱いは下のテーマと同じ）
- `plugins/` は、今のとおり運営者がサーバーに置くファイル（foundation.md §1）。画面からは置けない
- `theme.json`・`types.json` は、運営者がサーバーに置くほかに、前段の `manage` の道でも置ける（2026-12-05。`GET|POST /api/editions/{id}/theme`・`…/types`。§6）。作るときに写し元から写せる（§8）
  - 書く前に、読むときと同じ検査をする（テーマは書き出し器の `validateTheme`、rendering.md §4。型は `Data::fromDeclaration` と、新しい宣言で読み直したプラグインの型との合わせ `Plugins::resolve`、plugins.md §3）。通らなければ何も書かない
  - **`font.stylesheet`（書体の読み込み先）は道では変えない。** 新しいテーマの値が今のファイルの値と同じでなければ 422 `theme-stylesheet`（今のファイルに無ければ書けない）。閲覧者のブラウザを別のサーバーにつながせる値は、運営者のファイルとデザインの画面（候補から選ぶ。design.md）だけで決める。null（ファイルを消して既定のテーマ）はよい
  - 楽観の錠: 本文の `expectedHash` は、読んだときのファイルの SHA-256（無ければ null）。今のファイルと違えば 409 `theme-changed`・`types-changed`。答えの `hash` は書いたバイトの SHA-256 で、次の GET の `hash` と同じ。ハッシュを確かめてから書き直し終えるまで、エディションごとの錠（そのデータの `.admin.lock`）を排他で持つ。同じエディションに 2 つが同時に来たら、後のほうは前のが終わるまで待ち、ハッシュが変わっているので 409 になる（黙って上書きしない）
  - 前のファイルを、そのエディションのデータの `history/theme-<UTC の時刻>.json`・`history/types-<UTC の時刻>.json` に残す（種類ごとに新しい 20 個。同じ秒なら `-2` から）。前のファイルが無ければ残すものは無い
  - JSON の空のオブジェクト（`"decor": {}`）は、オブジェクトのまま書き、そのまま答える（配列 `[]` にしない）
  - 型の `affected`（`dryRun` の答えと、書いたときの答え）: `[{type, label, reason, items, ids}]`。数えるのは削除していない件（`data-<型>-…`）。`reason` は 2 つ
    - `removed`: 今の型（`types.json` と有効なプラグインの型）にあって新しい型に無い。その型の件は、ページの一覧にも編集サーバーの一覧にも出なくなり、開けない（data.md §7。件は消えない。型を戻せば戻る）
    - `invalid`: 型は残るが、件の下書きか公開中の版が新しい型の検査（`Data::checkEntry`）に通らない。**公開中の版はページの一覧に出たまま**（`Data::render` は件を検査しない。宣言から消えた項目の値は出ず、選べなくなった値はそのまま出る）だが、そのままでは保存も公開もし直せない
    - 型が消えるか、合わなくなる件が無ければ、その型は並びに入れない
  - 書いたら、そのエディションを開き直して公開したページを書き直す。書く前は開けたのに、書いたあと開けなければ、前のファイルに戻して 500 `storage`。書く前から開けなかった（ほかのファイルの誤り）なら、書いたまま 200 で `rewrote: 0`・`unserved`（開けない理由）を返す。書き直しの途中で止まったら（書けないなど）、前のファイルに戻して書き直し直し、500 `storage`（`restored`: 戻して書き直せたか）を JSON で返す
  - 種類・`font.stylesheet`・プラグインの型との合わせのように今のファイルを見る確かめは、錠の中で行う（下の §6）
- サイトの種類（素・ブログだけ・サイト・サイト＋ブログ）はエディションごとに決まる。ただし、前段の形の前段が使う道（`/api/pages` など）は同じ

## 5. 書き出し先と URL

| 状態 | 書き出し先 | URL | 検索除け |
|---|---|---|---|
| 公開中 | `WGE_SITE_DIR` | `WGE_SITE_URL` | 無し（今のまま） |
| 準備中 | `WGE_PREVIEW_DIR/<id>/`。無ければ `WGE_DATA/editions/<id>/site/`。`WGE_PREVIEW_DIR` が `WGE_SITE_DIR` と同じかその中なら起動しない（外すが根のフォルダを移しうるため。2026-12-05） | `WGE_PREVIEW_URL` ＋ `<id>/`。無ければ無し（「サイトを見る」を出さない） | 有り |
| 過去 | `WGE_SITE_DIR/<archive_path>/` | `WGE_SITE_URL` ＋ `<archive_path>/` | 無し。ブログは書かない（§9.1） |

上の表は、それぞれの状態の**既定の見せ方**のときのもの（2026-12-07 から、見せ方を版ごとに選べる。§5.1）。見せ方を入れた表:

| 状態 | 公開 | 検索避けだけ | 非公開 |
|---|---|---|---|
| 公開中 | **既定**。上の表のとおり | 根に書く。全ページに検索除け、`sitemap.xml`・RSS なし | 根には停止中のページ（§5.2）。本物は `WGE_DATA/private-site/`（2 つ目からは `editions/<id>/private-site/`）、見せる道で |
| 準備中 | `WGE_PREVIEW_DIR/<id>/` に、検索除けなしで（`sitemap.xml`・RSS も書く） | **既定**。上の表のとおり | 自分のデータの `private-site/`。見せる道で |
| 過去 | **既定**。上の表のとおり | 過去のフォルダに書く。検索除けあり・`sitemap.xml` なし | 自分のデータの `private-site/`（過去のフォルダに書かない）。案内ページも根から外す（§5.1）。見せる道で |

- WGE はページの中の「サイトの根からの道」（`/x`）を、ページの深さに合わせた相対の道に直して書く（site.md §3.1）。サイトの形（サイト＋ブログを含む）では、ブログのページも同じ直し方（`Site::relink` の `$fromRoot` が true）。だから、エディションのページ・画像・共通の部分・ブログは、どのフォルダに書き出しても互いに届く見込み（コードで確かめた。別のフォルダへの書き出しはまだ試していない＝段 1 の試験で確かめる）。ブログだけの形は根からの道を直さない（blog.md §8）ので、ブログだけのエディションを別のフォルダに書き出すと、根からの道は根を指したままになる
- 絶対の URL になるもの（`canonical`・`og:url`・サイトマップ・RSS・プラグインのスクリプトの CSP）は、そのエディションの URL から作る
- 検索除けは、準備中のエディションのすべてのページ（サイトのページ・記事・ブログの目次）に `<meta name="robots" content="noindex, nofollow">` を書き（書き出し器の `head.robots`、rendering.md §5。`<title>` のすぐ後ろ）、`sitemap.xml` と RSS（`blog/feed.xml`）を書き出さないこと。前に書いたものは消す。ブログの目次の「RSS フィード」のリンクも出さない。配るウェブサーバーで `X-Robots-Tag` を付けるのは運営者に勧める（WGE はヘッダーを出せないため）
- **公開中と準備中のエディションは、過去のエディションのフォルダに書けない。** 過去のエディションの `archive_path` の最初のフォルダを `Api` の `reserved` に渡し、その道のページを作る・その道へ移す（`load`・`meta`）と 409 `path-reserved`、前に付けた道のまま公開しても 409 `path-reserved`（`path` つき）。入れ替えの下見（§9）でも、新しい公開中のページの道がぶつからないかを見る
- **過去のエディションの中から根へ向かうリンク**（`Site::withOuter`）: 過去のエディションのページは、根からの道（`/x`）をそのフォルダの中への相対の道に直す（`/info/a.html` → `2026/info/a.html` を指す）。ただし最初のフォルダが `blog`（ブログは根の 1 本、§9.1）か、ほかの過去のエディションの `archive_path` の最初のフォルダのものは、サイトの根を指すように直す（`2026/index.html` の `/blog/` → `../blog/`、`2026-thanks/index.html` の `/2026/` → `../2026/`）。サイトの形でない（`$fromRoot` が false の）リンクは今のまま
- WGE の台帳（`site_files`）の外のファイル（運営者が置いた画像・地図など）を、ページが「サイトの根からの道」で指していると、別のフォルダに書き出したときに届かなくなる。入れ替えの下見で数えて知らせ（`outside`）、運営者が `copy` で名指したものを過去のフォルダへ写す（§9）

### 5.1 見せ方（2026-12-07）

エディションごとに、見せ方を 3 つから選ぶ。前段からは `POST /api/editions/{id}/visibility`（§6、`manage` の人だけ）、コマンドラインでは `php packages/server/trusted-front.php --edition-visibility <id> --visibility <public|noindex|private> [--confirm <名札>]`（答えは JSON、`ok` なら終わりのコード 0）。

| 見せ方 | 意味 | 書き出し |
|---|---|---|
| `public`（公開） | だれにでも見せる | 状態の場所に、検索除けなしで。`sitemap.xml`・RSS（`blog/feed.xml`）・ブログの目次の RSS のリンクを書く |
| `noindex`（検索避けだけ） | だれにでも見せるが、検索エンジンには出さない | 状態の場所に、今の準備中と同じ形で: 全ページ（サイトのページ・記事・ブログの目次）に `<meta name="robots" content="noindex, nofollow">`、`sitemap.xml` と RSS を書かず前のものを消す、ブログの目次に RSS のリンクを出さない（どれも書き出し器の `noindex` で、前からあるもの） |
| `private`（非公開） | 前段が認めた人だけに、見せる道（server.md §6.5）で見せる | 配られない場所 `<そのエディションのデータ>/private-site/` に、検索除けつきで（`noindex` と同じ書き方）。前に配っていた場所からは WGE が書いたものを消す |

**持ち方**: サーバー全体の表 `edition_visibility`（`id`・`visibility`）に、**状態の既定と違う見せ方を選んだときだけ**行を置く。表は最初に既定でない見せ方を選んだときに作る（選ばなければ、データベースは今と 1 バイトも変わらない）。既定と同じ見せ方を選ぶと行を消す（`changed: false` で、何も書かない）。`site.json` に持たないのは、最初のエディションには `site.json` が無い（環境変数）こと、前の版の `readSettings` が知らない項目を誤りにして、その版が配れなくなること、設定の置き換え（§4）が丸ごとで見せ方を消してしまうことのため。台帳 `editions` の列にしないのは、前の版に戻しても表の形が変わらないようにするため（§11）。

- 見せ方は**版に付いたまま**: 行は状態が変わっても残り、新しい状態で読む（行が無ければ新しい状態の既定）。例外は入れ替えで公開中になる版（§9）
- 一覧（`GET /api/editions`）の各エディションに `visibility`（今の見せ方。行が無ければ状態の既定）を足した。非公開なら `url` は null で、見せる道の URL を `viewUrl` に出す（`WGE_VIEW_ORIGIN` が無ければ null）。`url` を null にするのは、画面が「サイトを見る」で見せる道を切符なしに開いて断られないため
- 非公開にできるのはページのサイト（サイトの名前があるもの）だけ（409 `not-a-site`）。移すものが台帳 `site_files` で分かるのはサイトだけのため。検索避けだけは、どの種類でもできる
- 非公開の置き場が配られるフォルダ（`WGE_SITE_DIR`・`WGE_PREVIEW_DIR`）の中にあれば、非公開にしない（409 `private-place`）。起動のときには見ない（今の構成を止めないため）
- 非公開のエディションの Api の `siteUrl` は見せる道の URL（`WGE_VIEW_ORIGIN/_view/<id>/`）。プラグインのスクリプトの CSP（`script-src`）・`canonical`・エディタの「サイトを見る」（`ping` の `siteUrl`）はこれを使う。`WGE_VIEW_ORIGIN` が無ければ null（CSP は `'self'`）
- 書き出し器・予約の公開・cron・`--rebuild`・バックアップ・写して作る（§8.2）・エディタの画像の下見は、どれもエディションの書き出し先を見るので、非公開の版では `private-site/` を読み書きする。**画像の一次データ（`media/`）も `private-site/media/` に移る**。`WGE_DATA` の中なので、`WGE_DATA` を丸ごと取る運営者のバックアップ（§7）に入る（本番の毎時の書き出しが `private-site/` を拾うかは確かめていない）
- 非公開の版の中から根へ向かうリンク（ブログ・ほかの過去のフォルダ。§5 の `withOuter`）と、サイトの根からの道で指す台帳の外のファイルは、見せる道（`/_view/<id>/` の下）では届かない（見せる道は、その版の `private-site/` の中だけを配る）

**変えるとき**（サーバー全体の錠を排他で持つ。入れ替え・外すと同じ。持っている間の前段の書き込みは 409 `edition-switching`）:

- 公開 ⇔ 検索避けだけ: 行を変えて、そのエディションを同じ場所に書き直す（`--rebuild` と同じ）。失敗したら行を戻して書き直す（500 `storage`・`restored`）
- 非公開へ・非公開から（場所が変わる）:
  1. 新しい場所のフォルダを作り、前の場所の `media/` を新しい場所へ写す（写してから SHA-256 を比べ、名前を変える）
  2. 行を変え、新しい場所に書き直す（`rebuildSite`。ページ・共通の部分・ブログ・`style.css`・プラグインのスクリプト）
  3. 前の場所から、WGE が書いたものだけを消す: 台帳のファイル（書き直す前に控えたものと、書き直したあとの台帳の両方。錠の前に始まった公開が足したページも消すため）、ブログ（目次・`feed.xml`・`style.css`・`blog/<id>/index.html`）、新しい場所に同じバイトがある画像。空になったフォルダも消す（根では消したファイルの上だけ）。運営者が置いたファイルは残し、答えの `leftBehind` に出す（根のときは出さない）
  4. 過去の版を非公開にしたら、その版を指す案内ページ（§9.2 の `moved_pages` の行のうち、`archive_path` が同じで記録のままのもの）を根から外し、行とバイトを `moved_pages_hidden` に控える。公開・検索避けに戻したら、道が空いているものだけ根に戻し（行を `moved_pages` に戻す）、ふさがっていれば控えを捨てる（答えの `stubsShown`・`stubsDropped`）
  5. 途中で失敗したら（例外・書けない・試験の `.test-fail-visibility-written`・`.test-fail-visibility-cleared`）、行・台帳・画像・停止中のページ・案内ページを控えに戻し、前の場所に書き直し、新しい場所に**この回が書いたものだけ**を消す（この回が作ったフォルダなら丸ごと）。書く前に、書く道（台帳の道・ブログのページと `style.css`・公開なら `feed.xml` と `sitemap.xml`）のファイルの SHA-256 を控え、無かったものと、バイトが変わったもの（上書きした停止中のページや案内ページ。そのあと控えから戻す）だけを消す。500 `storage`・`restored`・`errors`
- **戻す先のふさがり**（2026-12-07、安全性のレビューの指摘）: 非公開から公開・検索避けだけに戻すとき、書く前に、戻す先（根・試しの場所・過去のフォルダ）の書く道を、入れ替えの `occupied()` と同じ考えで見る。WGE が書いた覚えの無いファイル（またはフォルダの道にファイル・リンク）があれば、何も変えずに 409 `path-occupied`（`path`・`paths`。文は「戻す先に、WGE が書いた覚えの無いファイルがあります」）。WGE のものとして数えるのは、根の停止中のページと記録のままの案内ページ、それと**非公開にしたときに WGE がそこに書いていたバイト（下の `written`）と同じファイル**（同じ版の WGE の取り残しで止まらないように。2026-12-07 の確かめ直し）。`sitemap.xml` は数えない（書き出し器が WGE の書いていない `sitemap.xml` を上書きしないため）。台帳の道は書き出し器（`Api::mayWrite`）が置き場の実物を見ずに上書きするので、ここで止める（例: 公開中を停止中に公開したページの道に、運営者が根へ手でファイルを置いた）
  - 残る隙（確かめていない）: この確かめから書き終わるまでの間に、人が戻す先にファイルを置くと上書きしうる（錠は WGE の書き込みだけを止める）。失敗したときの戻しは、書く前に控えたバイトと違うものを消すので、その間に置かれたファイルも消しうる
- **非公開の版への頼みごと**（2026-12-07。確かめ直しで分けた）: 非公開の版に `visibility: "private"` を送るだけでは何もしない（`changed: false`）。本文の項目で頼む（どちらも真偽。`private` 以外と一緒なら 400。コマンドラインは `--revoke`・`--sweep`）
  - `revoke: true`: 非公開にした時刻（世代）を新しくし、それまでの見せる道の Cookie をすべて効かなくする（答え `revoked: true`。server.md §6.5）
  - `sweep: true`: 配っていた場所に WGE が残したものを片付ける（答え `swept`: 数）。片付けるのは、**非公開にしたとき WGE がそこに書いていたバイトと同じファイル**だけ（表 `edition_visibility` の列 `written` に、道ごとの SHA-256 を控える。台帳のファイル・ブログのページと `style.css`・`feed.xml`）と、非公開の置き場と同じバイトの画像。根では `.html` を停止中のページに書き直し、ほかは消す。根でない場所では消す
  - それ以外のファイル（運営者が停止のお知らせに書き換えた `index.html`、停止中に公開したページの道に手で置いたファイルなど）は**触らず**、答えの `foreign`（`{count, sample}`。`sample` は 20 まで）で知らせる
  - 一覧（`GET /api/editions`）の非公開の版に、WGE の残したものがあれば `leftPublic`（数）、ほかの物があれば `foreign`（数）を出す。根の停止中のページと案内ページは、どちらにも数えない
  - 画面からの頼み方（2026-12-07 に実装担当が決めた。§8.6）: どちらも行のパネル「見せ方」の中の「非公開のあいだ」に、「片付ける」「見られる人を締め出す」のボタンで置く（非公開の版だけ）。どちらも確かめの窓を出さない（片付けは WGE が書いたものしか消さず、締め出しは開き直せば戻るため）
- **錠と busy の文**（2026-12-07）: 入れ替え・取り消し・外す・見せ方の変更が錠を取れないときの 409 `busy` の文は「ほかの操作（入れ替え・見せ方の変更・外す、または保存・予約の公開・書き直し）が動いています。終わってからもう一度」（`Editions::BUSY`）。**運用の注意**: `--cron`（予約の公開・バックアップ）と `--rebuild` は終わるまで錠を共有で持つので、cron が固まる（止まらない）と、見せ方の変更・入れ替え・外すが `busy` で断られ続ける。続くときは、動いている `trusted-front.php --cron` のプロセスを運営者が確かめて止める
  - 人が頼んだ変更（見せ方・入れ替え・取り消し・外す）は、錠が取れないとき 2 秒まで 50 ミリ秒ごとに取り直してから `busy` にする（`Editions::LOCK_WAIT_MS`。2026-12-07、画面の試しで見つけた）。一覧の読み取り（`switching()` が錠を一瞬だけ共有で持って確かめる）や短い保存と重なっただけで断られないように。入れ替えなどが長く動いているときは、2 秒のあと今までどおり `busy`
- **書き込みと錠**（2026-12-07）: 台帳があるサーバーでは、前段からの書き込み（POST。設定・テーマ・型・外す・見せ方・入れ替え・取り消しを除く）と `--cron`・`--rebuild` が、終わるまでサーバー全体の錠を**共有**で持つ。だから、見せ方の変更・入れ替え・外す（排他）は書き込みの最中に始まらず（409 `busy`）、書き込みは見せ方の変更などの最中に始まらない（409 `edition-switching`）。入れ替えの同じ穴（錠の前に始まった公開が根に書き終わるのが入れ替えの途中になる）も塞がる。台帳が無いサーバーでは今までどおり（錠のファイルも作らない）
- 過去の版のフォルダ（`archive_path`）は、非公開にしても台帳に残る。公開中・準備中のページの道は、今までどおりそのフォルダを使えない（`reserved`）。公開に戻すと同じフォルダに書く
- 錠を持たない書き込み（台帳が無かったときに始まったもの）が WGE のバイトで残したものは `sweep` で片付く。前の版の WGE が書いたもの（バイトが `written` と違う）は `foreign` に出る（運営者が見て消す）
- 前段の書き込みは、変えている間 409 `edition-switching`（文は「入れ替えの最中です」のまま）

**組み合わせ**:

- 外す（§8.1）: 非公開の置き場はデータの中なので、データと一緒に `editions-removed/<…>/data/private-site/` へ移る。`WGE_PREVIEW_DIR/<id>/` に運営者のファイルが残っていれば、それも `site/` へ移す。表の行も消す
- 写して作る（§8.2）: 写し元が非公開なら、新しい版も非公開で始める（画像を、配られる試しの場所に写さないため）
- 入れ替え（§9）と取り消し: §9 の「見せ方との組み合わせ」

### 5.2 公開中の停止（2026-12-07）

公開中のエディションを非公開にすると、サイトの根を空にせず、WGE が「ただいま公開を停止しています」のページ（停止中のページ）を置く。

- **確かめ**: `confirm` に公開中のエディションの**名札**を入れる（外す §8.1 の id と同じ考え方。名札にしたのは、id が年の数字のように打ち間違いやすいため）。違えば 422 `confirm-needed`
- **置く道**: 根の `index.html`（何も無ければ）と、公開中の版が根に書いていた道のうち `.html` のもの（台帳のページ・記事 `blog/<id>/index.html`・ブログの目次 `blog/index.html`）。どれも同じバイトの 1 枚（`StoppedPages::page`）。WGE が書いていないファイルの上には置かない
- **中身**（スクリプトなし。案内ページ `MovedPages::page` と同じ作り）: `<meta name="robots" content="noindex, nofollow">`、題名「<サイトの名前>（公開を停止しています）」、本文「<サイトの名前>は、ただいま公開を停止しています。」。言語に英語のあるサイトでは英語の 1 行（`lang="en"`、英語の名前）も。リンクは無い（同じ 1 枚をどの深さにも置くため）。文はサイトの設定（名前）から作る既定の文だけ（画面で変えられるようにするかは §12）
- **消すもの**: 公開中の版が根に書いた残りのファイル（`style.css`・`sitemap.xml`・プラグインのスクリプト・`blog/feed.xml`・`blog/style.css`）と、根の `media/` の画像（非公開の置き場へ写してから）。WGE が書いていないファイル（台帳の外）・過去のエディションのフォルダ・案内ページ（`moved_pages`）には触らない
- **表** `stopped_pages`（サーバー全体。`path`・`sha256`）: 置いたページ。どのエディションの台帳にも入れない（`--rebuild` は触らない）。**記録のままのもの**（SHA-256 が同じ）だけが WGE のもの
- 停止中の公開中の Api は根を見ない（書き出し先は `private-site/`。案内ページの表も渡さない）。停止中に公開したページは非公開の置き場にだけ書かれ、根には停止中のページを足さない
- 停止中に設定（サイトの名前）を変えても、停止中のページは書き直さない（戻すときに消える）
- **戻すとき**（公開か検索避けだけに）: 画像を根へ写し、根に書き直し（停止中のページの上に本物のページが書かれる）、残った停止中のページ（記録のままのもの）を消し、表の行を消し、非公開の置き場から WGE が書いたものを消す。公開に戻せば、ページ・ブログ・`sitemap.xml`・RSS・画像が停止の前と 1 バイトも同じになる（試験で確かめた）
- 入れ替えでは、停止中の根のページは新しい公開中に置き換わる（§9）

## 6. 道

エディションを選ぶのは、道の前に付ける `/e/<id>` とする。

- `/e/<id>/editor/…`・`/e/<id>/source/…`・`/e/<id>/media/…`・`/e/<id>/api/…` は、そのエディションのエディタ・部品・画像・API
- `/e/<id>` を付けない道は、公開中のエディションのもの（今のまま。古い前段がそのまま動く）
- エディタは API を `../api` で呼んでいる。`/e/<id>/editor/` から開けば、何も変えずに `/e/<id>/api/` を呼ぶ
- 前段の形では、署名は `/e/<id>` を含む道全体にかかる（SvcAuth の正規形のまま）。単独の形の道と権限の表（`Standalone::ROUTES`・foundation.md §2）には、`/e/<id>` を付けた道を同じ権限で足すつもり（ログインの画面と Cookie は §12）
- 過去のエディションへの書き込み（下書き・公開・画像・削除）は 409 `edition-past`。読むだけの道は通す

サーバー全体の道（新しい）:

| 道 | 権限 | 答え |
|---|---|---|
| `GET /api/editions` | `edit` | `editions`（`id`・`label`・`state`・`url`・`createdAt`・`switchedAt`（入れ替え・取り消しで状態が変わった時。無ければ null）・`archivePath`（過去のときだけ）・`visibility`（見せ方。2026-12-07、§5.1）・`viewUrl`（非公開のときだけ。そのとき `url` は null）・`leftPublic`（非公開で、配っていた場所に WGE の残したものがあるときだけ。その数）・`foreign`（同じく、ほかの物があるときだけ。その数）。一覧の答えそのものに、非公開の版があるか、見せる道の設定（`WGE_VIEW_ORIGIN`・`WGE_VIEW_LINK`）があるときだけ、`viewLink`（前段の入口の型。`{id}` 入り）か `viewOff`（無い理由: `origin-missing`・`link-missing`・`same-host`）（§8.6。2026-12-07）。公開中が先、あとは作った順）、`switching`（入れ替え・取り消し・外す・見せ方の変更が動いている間 true）、`lastSwitch`（最後の入れ替え。無ければ null。`n`・`from`・`to`・`archivePath`・`at`・`undone`・`undoneAt`）。前段は、入れ替えなどの答えが届かなかったとき（時間切れ・回線）、これを読み直して結果を出す。台帳が無ければ、前と同じく API に無い道の 404 |
| `POST /api/editions` | `manage` | 作る（§8）。本文は `id`・`label`、台帳が無いときは `first`（`{id, label}`＝今のサイトの id と名札）、任意で `site`（§4 の項目）と、`filesFrom`（運営者のファイルを写すエディション）か `copy`（写して作る。§8.2）のどちらか。`copy` には `dryRun: true` を添えられる（何も作らず、写すものの数だけ答える。`id`・`label` は要らない）。200 で `edition` と `editions`（`copy` のときは `copied` も。`dryRun` は `dryRun: true` と `plan`）。409 `edition-exists`・`edition-folder`（前のフォルダが残っている）・`copy-source`（写し元を開けない）・`busy`（写す間に入れ替え・外すが動いている）、422 `edition-id`・`edition-label`・`first-needed`・`site-settings`・`edition-copy`（`key` と `message`。§8.2）、404 `edition-unknown`（`filesFrom`。`copy.from` のときは `key: "copy.from"`）、400（`dryRun` が真偽でない）、403（エディタの見出しが無い）、500 `storage`（何も残さない） |
| `GET /api/editions/{id}/settings` | `manage` | `settings`（§4 の 8 項目。どれも文字列、無いものは ""）・`fromEnvironment`（最初のエディションは true＝環境変数の値で、読むだけ）・`hash`（`site.json` の SHA-256。無ければ null。2026-12-06）。`site.json` が読めなければ `problem`（何が違うか）も |
| `POST /api/editions/{id}/settings` | `manage` | 本文 `{settings: {…8 項目のうち要るもの。どれも文字列}, expectedHash?: string\|null}` で `site.json` を置き換え（§4）、そのエディションの公開したページを書き直す。200 `edition`・`settings`・`hash`（書いたバイトの SHA-256）・`rewrote`（書き直したページの数）。409 `edition-first-settings`・`edition-past`・`busy`・`settings-changed`（`expectedHash` が今のファイルと違う。`hash` つき）、422 `site-settings`（`key`・`message`）、400、500 `storage` |
| `GET /api/editions/{id}/theme` | `manage` | `theme`（そのエディションの `theme.json`。無ければ null。読めなければ null と `problem`）・`hash`（ファイルの SHA-256。無ければ null）・`default`（`theme.default.json`） |
| `POST /api/editions/{id}/theme` | `manage` | 本文 `{theme: object\|null, expectedHash: string\|null}`（§4）。200 `theme`・`hash`・`rewrote`。422 `theme-invalid`（`key`・`message`）・`theme-stylesheet`、409 `theme-changed`・`edition-past`・`busy`、400、500 `storage` |
| `GET /api/editions/{id}/types` | `manage` | `types`（`types.json`。無ければ null。読めなければ null と `problem`、形が違えば中身と `problem`）・`hash`・`pluginTypes`（有効なプラグインの型 `{id, label, plugin}`。画面で同じ id を使わないため）。サイトでないエディションは 409 `not-a-site` |
| `POST /api/editions/{id}/types` | `manage` | 本文 `{types: object\|null, expectedHash, dryRun?: bool}`（§4）。`dryRun` は何も変えず 200 `affected`。200 `types`・`hash`・`rewrote`・`affected`。422 `types-invalid`（`message`・`key`）、409 `types-changed`・`not-a-site`・`edition-past`・`busy`、400、500 `storage` |
| `GET /api/editions/{id}/settings/history` | `manage` | 設定（`site.json`）の、残っている前の版（新しい順。site-settings.md §6.2.12）。`versions`（各版 `name`・`at`・`hash`・`current`・`settings`（鍵の順、空の値を除く）。読めない・大きすぎる版は `settings: null` と `problem`）・`hash`・`kept`（20）。最初のエディションは `versions: []`・`hash: null`。POST は 405 |
| `POST /api/editions/{id}/settings/restore` | `manage` | 残った版に戻す（site-settings.md §6.2.12）。本文 `{name, expectedHash, dryRun?: bool}`。保存（`POST …/settings`）と同じ検査で、200 は保存と同じ答えに `restored`（下見は書かずに `settings`・`hash`）。400、404 `version-unknown`、409 `settings-changed`・`version-current`（今と同じ版）・`edition-first-settings`・`edition-past`・`busy`、422 `site-settings`（`key`・`message`。書く中身が 64 KB を超えるときも。保存も同じ）、500 `storage`。GET は 405 |
| `GET /api/editions/{id}/theme/history`・`GET /api/editions/{id}/types/history` | `manage` | 色・スタイルとデータの種類の、残っている前の版（新しい順。site-settings.md §6.1・§6.2.1）。`versions`（各版 `name`・`at`・`hash`・`current`。テーマは中身 `theme`、データの種類はあらまし `summary`（種類ごとの `{id, label, fields}`）。読めない・大きすぎる版は null と `problem`）・`hash`（今のファイル。無ければ null）・`kept`（20）。過去のエディションも読める。データの種類は、サイトでないエディションは 409 `not-a-site`。POST は 405 |
| `POST /api/editions/{id}/theme/restore`・`POST /api/editions/{id}/types/restore` | `manage` | 残った版に戻す（site-settings.md §6.1・§6.2.1）。本文 `{name, expectedHash}`、データの種類は `dryRun?: bool` も（何も変えず 200 `types`（その版の宣言）・`affected`）。200 は保存と同じ答えに、戻した版の名前 `restored`。400（名前の形・`expectedHash` が無い・`dryRun` が真偽でない）、404 `version-unknown`、409 `theme-changed`・`types-changed`・`not-a-site`・`edition-past`・`busy`、422 `theme-invalid`・`theme-stylesheet`・`types-invalid`（`key`・`message`。大きすぎる・読めない・今の決まりに合わない・有効なプラグインの型とぶつかる）、500 `storage`。GET は 405 |
| `POST /api/editions/{id}/remove` | `manage` | 準備中のエディションを外す（§8.1）。本文 `{confirm: "<id>"}`。200 `editions`・`removedTo`。409 `edition-first`・`edition-not-preparing`・`busy`、422 `confirm-needed`、500 `storage` |
| `POST /api/editions/{id}/visibility` | `manage` | 見せ方を変える（§5.1、2026-12-07）。本文 `{visibility: "public"\|"noindex"\|"private", confirm?: string, revoke?: bool, sweep?: bool}`。公開中を非公開にするときは `confirm` に名札（§5.2）。`revoke`・`sweep` は非公開の版に（§5.1）。200 `changed`（同じ見せ方なら false で何もしない）・`visibility`・`rewrote`（書き直したページの数）・`edition`（一覧の 1 行と同じ形）、場合により `stopped`（置いた停止中のページの数）・`stubsHidden`・`stubsShown`・`stubsDropped`・`leftBehind`（前の場所に残した運営者のファイル）・`revoked`・`swept`（片付けた数）・`foreign`（触らなかったほかの物 `{count, sample}`）。400（知らない見せ方・本文の形）、404 `edition-unknown`、409 `busy`・`edition-unserved`・`not-a-site`・`private-place`・`path-occupied`（戻す先に WGE が書いた覚えの無いファイル。`path`・`paths`）、422 `confirm-needed`、500 `storage`（`restored`・`errors`）。GET は 405 |
| `POST /api/editions/{id}/switch/preview` | `manage` | 入れ替えの下見（§9）。本文は `archivePath`・`copy`・`retire`・`keepPosts`・`dropPosts`・`stubs`。200 で下見の答え（`ready` が true なら入れ替えられる）。404 `edition-unknown`、400（並び・真偽でない）、422 `retire-path`（`path`・`message`） |
| `POST /api/editions/{id}/switch` | `manage` | 入れ替え（§9）。本文は下見と同じ。200 で `editions` と、移した記事・写したもの・根から外したもの・案内ページ・バックアップの id。409 `not-ready`（下見の答えつき）・`busy`（ほかの入れ替え・バックアップ・外す・テーマなどの最中）、422 `retire-path`、500 `switch-failed`（戻した。`recovered`・`errors`・`backups`） |
| `POST /api/editions/undo-switch` | `manage` | 直前の入れ替えの取り消し（§9）。本文 `{"dryRun": true}` で下見だけ。200 / 409 `nothing-to-undo`・`switch-changed`・`not-ready`・`busy` / 500 `undo-failed` |

- 台帳が無ければ、`POST /api/editions` を除くこれらの道は、API に無い道と同じ 404 で答える（見出しの有無も見ない）。台帳にない id は 404 `edition-unknown`
- 入れ替えの最中（サーバー全体の錠 `WGE_DATA/.editions.lock` を入れ替え・取り消し・外すが排他で持っている間）は、前段からの書き込み（POST）をすべて 409 `edition-switching` で断る。ただし設定・テーマ・型・外す・見せ方の 5 つの道（と、テーマ・データの種類・設定を変更履歴の版に戻す `…/theme/restore`・`…/types/restore`・`…/settings/restore`）はこの番人を通らず、自分で錠を取りにいって 409 `busy` で断る（取り決め §3 の答え）。`--cron` は何もせず 0 で、`--rebuild` は 1 で終わる
- 設定・テーマ・型は、書き直しの間に入れ替えが始まらないよう、同じ錠を**共有**で持つ（外すと入れ替えは排他）。共有なので、その間も編集者の保存は断られない（ページの保存は前からエディションの錠を持たずに書く。プラグインの有効化・デザインの公開の書き直しと同じ）。同じエディションの 2 つが同時に来たときは、エディションごとの排他の錠と `expectedHash` で後のほうが断られる（§4）
- **錠を取ったら、エディションの行を読み直す**（2026-12-05、点検の指摘）。錠を取る前に読んだ行のまま書くと、そのあいだに入れ替えが終わったとき、過去になったエディションを公開中のつもりで根に書き直し、新しい公開中を上書きしうるため。読み直して、無ければ 404 `edition-unknown`、過去なら 409 `edition-past`、状態が変わっていれば 409 `busy`（外すと同じ形）
- **時間切れ対策**（2026-12-05）: 書き込みの道（作る・設定・外す・テーマ・型・入れ替えと下見・取り消し）は `ignore_user_abort(true)` と `set_time_limit(0)` で動く。前段との接続が切れても途中で止まらず、最後まで流す（前段はこれらの道だけ待ち時間を 300 秒にする。答えが届かなければ `GET /api/editions` の `switching`・`lastSwitch` と各エディションの状態を読み直す）
  - 前段の形のイメージ（Dockerfile。php.ini なし）では、組み込みサーバー（`php -S`）の `max_execution_time` は既定の 30 秒（CLI は 0）。`set_time_limit(0)` が無いと、30 秒を超えた入れ替えは致命的なエラーで途中で止まり、戻し（§9）も走らない
  - 同じ扱い（`ignore_user_abort(true)`・`set_time_limit(0)`）を、前段から来る、公開中の全ページを書き直しうる道にも広げた（`trusted-front.php`。単独の形は変えない）: デザインの公開と取り消し（`/api/design/publish|undo-publish`）、プラグインの有効・無効、バックアップの復元、ページの公開・公開の取り消し・`meta`・削除・元に戻す（共通の部分・一覧の件・記事のときは全ページか全記事を書き直す）。`/e/<id>` の付いた道も。入れ替えの下見は、エディションの道として前から入っている
  - 測った値（2026-12-05、手元の docker。本番と同じ指定＝`PHP_CLI_SERVER_WORKERS=4`・`--read-only`・`/tmp` 16m・`--memory 256m`・`--pids-limit 64`・uid 1002・権限なし、PHP 8.3.37 の Alpine）: 合成のサイト（公開のフォルダのファイル 184・27MB。うち手で置いた画像 23MB と地図 0.6MB、日英 16 ページ、記事 3、エディション 3 つ）で、前段の道の入れ替え 1.5〜2.6 秒・取り消し 1.5〜2.6 秒（16 回ずつ、すべて成功）。コンテナのメモリの最大 87MiB（うち PHP の処理の分 anon 17MiB、残りはページのキャッシュ）、プロセスは 5（親 1＋ワーカー 4）、OOM 0。入れ替えの最中も、ほかのワーカーが `GET /api/editions` に答える（0.2 秒ごとに 58 回、うち 23 回が `switching: true`、最も遅い答え 1 秒）
  - 組み込みサーバーのワーカーが落ちても、ほかのワーカー（と親）は答え続けるが、落ちたワーカーは作り直されない。落ちたワーカーで動いていた入れ替えは、その場で止まり、戻しは走らない（コマンドラインの入れ替えのプロセスが殺されたときと同じ）
  - 試したこと: 前段の道の入れ替えの約 0.7 秒あと（§9 の段 3 の途中）にコンテナを殺して起こし直すと、台帳は元のまま（`switching: false`・`lastSwitch: null`）、根の公開中のページも残ったが、書きかけの過去のフォルダと、準備中のエディションへ写した記事が残り、次の下見は `archive-taken`・`post-decision`・`post-conflict` で入れ替えられなかった。戻すのは手作業（過去のフォルダを消し、準備中のエディションを入れ替えの前に取ったバックアップから戻す）。段 4 より後で止まると、根から今の公開中のページが消えたままになる（`--rebuild --edition <今の公開中>` で書き戻せる見込み。試していない）

- 台帳があるとき、`GET …/api/ping` の答えに `edition`（id・label・state）を足す。エディタ（`index.html`・`posts.html`）はこれで、ツールバーの下に札を出す（「2027 年のサイト（準備中）を直しています。公開すると、検索には出ない試しの場所に出ます。」）
  - → 2026-12-18 から、ナビのある全画面とページの編集画面のツールバーに、表示名と状態とエディションを選ぶメニューを出す。下の行は、公開範囲「公開」の公開中では出さない（edition-switcher.md）
- **エディタは、自分のエディションの id を知ったら、以後の要求に必ず `/e/<id>` を付ける。** 付けない道は「その時の公開中」を指すので、入れ替えの最中に開いていたエディタが、別のエディションに保存してしまうのを防ぐため。段 1 では、`/e/<id>` の無い道で開いたエディタの画面を、同じ画面の `/e/<id>/editor/…` へ移す（`location.replace`。`#` のあとは残す）。そのあとの要求は、相対の道のまま `/e/<id>/api/…` に行く
- **そのため、前段は、最初のエディションを作る前に、エディタの道を `/e/<id>` 付きでも通すようにしておく。** 通さない前段のまま台帳を作ると、前段から開いたエディタは移った先で止まる（反映の順番: WGE → 前段 → エディションを作る）

## 7. 全部のエディションを回るもの

- `--cron`: 予約の公開とバックアップを、公開中と準備中のエディションごとに回す。1 つが開けなくても、ほかは回す。動作記録（`cron_runs`）は 1 回に 1 行のまま、`report` の `editions` にエディションごとの結果（`published`・バックアップ）を入れ、開けなかったものは `errors` に `edition <id>: …` で足す（そのときの終わりのコードは 1）。過去のエディションは回さない（読むだけで、予約も毎日のバックアップも要らない。入れ替えの前に取ったものが残る）
- `--rebuild`: 台帳があれば全部のエディション（過去も含む）を書き直し、1 行ずつ `wge: edition <id>: wrote …` と言う。`--edition <id>` で 1 つだけ。開けないものは標準エラーに出し、ほかを書いてから 1 で終わる。台帳が無ければ前と同じ 1 行
- 運営者のバックアップ（サーバーの外への写し）は、`WGE_DATA` を丸ごと（`editions/` を含めて）取る。SQLite は、どのエディションの `wge.sqlite` もデータベースとして整合した写しを取る（`VACUUM INTO` か `.backup`）
- 新しい PHP のファイル（`Editions.php` など）は、Dockerfile の COPY にも足す（server の PHP は 1 つずつ写している）

## 8. 作る

- 白紙から: 空の `wge.sqlite` と `site.json` を作る。テーマ・型・プラグインは「写し元から写す」（`filesFrom`。`theme.json`・`types.json`・`plugins/` のうち、写し元にあるもの）か「持たない（既定のテーマ）」を選ぶ。プラグインの有効・無効（`plugin_state`）は写さない（新しいエディションで管理者がもう一度有効にする）
- コマンドラインでは `php packages/server/trusted-front.php --edition-create <id> --label <名札> [--first <id> --first-label <名札>] [--site-name <名前>] [--files-from <id>]`（運営者の環境変数のまま流す）。写して作るときは `--copy-from <id>` ほか（§8.2）。途中で失敗したら、作ったフォルダを消し、台帳は変えない
- 写して作る（2026-12-05 実装。§8.2）: 写し元のエディションの、サイトにあるページを、公開中の版（無ければ下書き）で新しいエディションの下書きとして写す。共通の部分・対訳・見た目・書体・選んだ型の件・それらが使う画像も写す。履歴（`versions` の過去の版）と、削除したページ・予約・依頼・フォームが受けたもの・ブログの記事は写さない
- 作ったばかりのエディションは準備中。何も公開しないので、書き出し先は空（写して作ったときは、写した画像だけがある）
- 前段からは `POST /api/editions`（§6）。作るのは書き込みの道なので、時間切れ対策（§6）の下で動く
- 作るのは 1 つずつ（`WGE_DATA/.editions-create.lock` を排他で持つ。コマンドラインと前段のどちらも）。同じ id の 2 つが同時に来ても、後のほうは 409 `edition-exists` になり、先のほうのフォルダを消さない。フォルダは再帰なしの `mkdir` で作り、作れたときだけ自分のものとして、失敗したときに消す（2026-12-05、点検の指摘）

### 8.1 外す（段 2・2026-12-05 実装）

作った準備中のエディションを、台帳から外す（`POST /api/editions/{id}/remove`、本文 `{confirm: "<id>"}`）。**消さずに退避する。**

- 外せるのは準備中のもので、最初のエディションでないものだけ（409 `edition-first`・`edition-not-preparing`）。`confirm` が id と同じでなければ 422 `confirm-needed`（打ち間違いで別のものを外さないため）。サーバー全体の錠を排他で持って行う（409 `busy`）
- `WGE_DATA/editions/<id>/`（データベース・`site.json`・運営者のファイル・履歴・バックアップ）を `WGE_DATA/editions-removed/<id>-<UTC の時刻>/data/` へ、準備中の書き出し先 `WGE_PREVIEW_DIR/<id>/`（画像の一次データ `media/` がある）を同じフォルダの `site/` へ移し、台帳の行を消す。`WGE_PREVIEW_DIR` が無いときの書き出し先は `editions/<id>/site/` で、`data/site/` として一緒に移る（`site/` は作らない）。同じ秒に 2 つなら `-2` から
- 移すのは、まず `rename()`。前段の形では `WGE_PREVIEW_DIR` と `WGE_DATA` が別のマウント（別のファイルシステム）のことがあり、そのときはフォルダの `rename()` が失敗するので、写してから元を消す。途中で失敗したら、移したものを元へ戻し、台帳は変えない（500 `storage`）
- 答えは 200 `editions`（外したあとの一覧）・`removedTo`（`WGE_DATA` からの道。例 `editions-removed/2028-20261205-101500`）
- 戻すのは運営者（フォルダを `editions/<id>/` などへ戻し、台帳に行を入れる）。画面「年のサイト」から外せる（§8.4。2026-12-06）が、戻すのは今も運営者
- 非公開のエディション（§5.1）: 非公開の置き場 `private-site/` はデータの中なので `data/private-site/` として一緒に移る。`WGE_PREVIEW_DIR/<id>/` に運営者のファイルが残っていれば（非公開にしたとき WGE が書いたものだけ消すため）、それも `site/` へ移す。表 `edition_visibility` の行も消す（2026-12-07）

### 8.2 写して作る（2026-12-05 実装）

新しいエディションを、ほかのエディション（写し元。公開中・準備中・過去のどれでもよい）の写しとして作る。次の年のサイトを、今の年のサイトから始めるため。

**何を写すか**（`copy` の項目。どれも真偽で、書かなければ写す。件だけは型の id の並びで、書かなければ写さない）:

| 項目 | 写すもの |
|---|---|
| `pages` | サイトのページ（トップ・対訳を含む）。題名・日付・説明・アドレス（`page_meta`）と、対訳の言語と元のページ（`page_lang`）も |
| `parts` | 共通の部分（ヘッダー・フッター、言語ごとのもの） |
| `look` | 見た目: `theme.json`・`types.json`・`plugins/` のうち写し元にあるもの（`filesFrom` と同じ写し方） |
| `design` | 書体（デザイン）: 写し元の公開中のデザインを、新しいエディションの公開中の版 1 にする。公開中が無く下書きがあれば、下書きとして写す |
| `entries` | 一覧のデータの件。型の id の並び（例 `["event"]`）。並べた型の件だけ写す |

- 写すのは、削除していないページと件の**公開中の版（公開していなければ下書き）**。新しいエディションでは、それが下書きになる（`PageStore::load` と同じ形: 改訂 0・未公開・版なし）。だから新しいエディションの書き出し先には、写した画像のほかは何も無い
- 写さないもの: 履歴（`versions` の過去の版。公開の依頼のために残した版も）、削除したページと件、予約（`schedules`）、公開の依頼（`review_requests`）、フォームが受けたもの、書き出しの台帳（`site_files`）、プラグインの有効・無効（`plugin_state`。§8 の白紙からと同じく、新しいエディションで管理者が有効にし直す。公開ページで動くスクリプトを、写すだけで動かさないため）
- **ブログの記事は写さない**（記事は年をまたいで 1 本。§9.1）。下見の答えの `posts` に数だけ出す
- 写し元が非公開（§5.1）なら、新しいエディションも非公開で始める（写す画像を、配られる試しの場所に置かないため。答えの `edition` に `visibility: "private"`）。2026-12-07
- 元のページを削除した対訳は写さない（元のページが無いと対訳にならない）。`skipped` に `{id, reason: "original"}` で出す
- 画像: 写すページ・件の中の `../media/<名前>`（画像と PDF）を、写し元の書き出し先の `media/` から、新しいエディションの書き出し先の `media/` へ写す。名前が中身から付くので、写し先に同じ名前があれば写さない（§9 の「写すだけで、消さない」と同じ）。写し元に無いものは写さず、`mediaMissing` に数える。どこにも使っていない画像は写さない
- **件は既定で写さない**（主担当の判断。持ち主の決定ではない）。一覧のデータの件は年ごとに入れ替わることが多く、前の年の件が新しい年のサイトに下書きで並ぶと、消す手間のほうが大きいため。要る型だけ選ぶ
- 件を写すなら見た目（`look`）も写す。件の形はデータの型で決まり、型の無いエディションでは件を開けない（data.md §7）。`look` が false で `entries` があれば 422 `edition-copy`（`key: "copy.entries"`）
- プラグインの型の件も写せる。新しいエディションでそのプラグインを有効にし直すまでは、一覧に出ない（消えてはいない。data.md §7）
- 型を写さなかったエディションで「データの一覧」のあるページを公開すると、一覧は空になる（書き出し器は、一覧を書く手段が無ければ空にする。試験で確かめた）

**設定とサイトの種類**:

- 新しいエディションの設定（`site.json`）は、**写し元の設定**から始め、`site` で上書きする（白紙からと `filesFrom` は、今のとおり公開中の設定から）
- 写すときは、サイトの種類（ページのサイトか・ブログがあるか・言語）を写し元と同じにする。違えば 422 `edition-copy`（`key: "site"`）。同じ行が、種類によって別のもの（記事・対訳・言語ごとの部分）に読まれるため
- 写し元を開けなければ（設定・テーマ・型の誤り）409 `copy-source`

**リンク**: ページの中のリンクは、サイトの根からの道（`/info/a.html`）で書いてある（site.md §3.1）。写したページは同じアドレスに書き出すので、写したページどうしのリンクは新しいエディションの中でもつながる（すべて公開して、すべてのリンクが新しいエディションのフォルダの中のファイルに届くことを試験で確かめた）。

- つながらないのは、写さなかったページ（選ばなかった・削除してある）と、写さなかった件を指すリンク。**書き換えない**（実装のときの判断。持ち主の決定ではない）。新しいエディションで同じアドレスのページを作ればつながり、入れ替えたあとも同じ道で届くため。下見と作った答えの `links`（`{count, sample}`。`sample` は 20 まで `{from, to}`）で数と例を知らせる。件の `ref` が写さなかった件を指していれば、`to` はその件の id。指す先の無い ref は、一覧に何も出さない（data.md §9.4）
- ブログへのリンク（`/blog/…`）は数えない（記事は入れ替えで新しい公開中へ移る。§9.1）。WGE の台帳の外のファイル（運営者が置いた画像など）へのリンクも数えない（どのエディションの下見でも同じ。§5）

**道と答え**:

- `POST /api/editions` の本文に `copy`: `{from, pages?, parts?, look?, design?, entries?}`。知らない項目・真偽でない値・型の id の並びでない `entries` は 422 `edition-copy`（`key` で場所を言う。打ち間違いで黙って白紙から作らないため）。`filesFrom` と一緒なら 422（`key: "filesFrom"`）。写し元が無ければ 404 `edition-unknown`（`key: "copy.from"`）。写し元に無い型を `entries` に書けば 422（`key: "copy.entries"`）
- `dryRun: true`: 何も作らず、写すものの数を答える（200 `{dryRun: true, plan}`）。`id`・`label` は見ない（画面が名前を入れる前に数を出すため）。`dryRun` は `copy` と一緒のときだけ（ほかは 422 `edition-copy`、`key: "dryRun"`）。サーバー全体の錠は取らない（読むだけ）が、作るの錠は通るので、ほかの作るが動いている間は待つ。前段の形では、ほかの `POST` の道と同じく変更の記録（`audit.jsonl`）に 1 行残る（型の `dryRun`・入れ替えの下見と同じ扱い。画面は選ぶたびに送るので行が増える）
- `plan`（作った答えでは `copied`）: `from`・`pages`（写すページの数。対訳を含む）・`translations`・`parts`・`entries`（写し元の型ごとに `{type, label, items, copied}`。`items` は削除していない件の数）・`posts`（写さない記事の数）・`media`・`mediaMissing`・`look`（写すファイル。`theme.json`・`types.json`・`plugins/` のうちあるもの）・`design`（写すか）・`plugins`（写し元で有効なプラグイン `{id, name}`。プラグインを写すときだけ。新しいエディションで有効にし直す）・`skipped`・`links`
- コマンドライン: `--edition-create <id> --label <名札> --copy-from <写し元> [--copy-items pages,parts,look,design] [--copy-entries <型,…>] [--dry-run]`。`--copy-items` を書くと、書いたものだけ写す（書かなければ 4 つとも）。知らない語は終わりのコード 1。`--dry-run` は `plan` を JSON で出す。作ったときは、今の 1 行のあとに `copied` を JSON で出す。入れ替えの `--copy`（§9）とは別の名前にした

**手順と失敗したとき**（作るの錠 `.editions-create.lock` の中で）:

1. 写すものを読む（`EditionCopy::spec`）。設定は写し元から作り、確かめる
2. サーバー全体の錠（`.editions.lock`）を**共有**で取る（取れなければ 409 `busy`）。写す間に入れ替え・取り消し・外すが始まって、写し元の書き出し先が動かないように。取ったら写し元の行を読み直す（§6 の決まり）
3. 写し元を開き、そのデータベースの **1 つの読み取りのトランザクション**で、ページの見分け（`Api::forCopy`）・ページと件の公開中の版と下書き・`page_meta`・書き出しの台帳の道・デザインを読む。種類と型を確かめ、写すものを決める（下見はここで答える）
4. フォルダ・`site.json`・見た目のファイル・データベースを作る（白紙からと同じ）
5. 書き出し先のフォルダが無ければ作る（`WGE_PREVIEW_DIR` があればそこ。`WGE_DATA` の外になりうる）。新しいエディションを**台帳に無い行のまま**開き（その Api が種類に要る表 `page_lang` を作る）、ページを `PageStore::load` で入れ、`page_meta`・`page_lang`・デザインを書く（1 つのトランザクション）。画像を写す（一時の名前に写してから名前を変える）
6. 新しいエディションを、配るときと同じに開いて読み直す（`Api::forCopy`）。写したページが、それぞれ同じもの（ページ・部分・件、対訳の言語）に読めなければ失敗とする
7. 台帳に行を入れる（最後）

途中で失敗したら（例外・書けない・試験の `.test-fail-copy`）、この回が作った書き出し先のフォルダを丸ごと消し（前からあったフォルダなら、この回が写した画像と作った `media/` だけを消す）、`editions/<id>/` を消し、台帳は変えない。答えは 500 `storage`（`message` つき）。写し元は読むだけで、1 バイトも変えない（試験で、写し元のすべての表の行と、データと書き出し先のすべてのファイルを比べた）。

- 同時に 2 つ: 作るの錠で 1 つずつ。後のほうは前のが終わるまで待つ。写している間は共有の錠を持つので、外す・入れ替えは 409 `busy`
- 時間切れ対策（§6）の下で動く（`POST /api/editions` は前から入っている）

### 8.3 画面「年のサイト」（2026-12-05 実装。最初の形）

WGE のエディタの画面（`packages/editor/editions.html`・`editions.mjs`、判定は `editions-core.mjs`）。workflow.md の方針で、エディションを扱う画面は WGE が持ち、前段は中継する。

- 入口: 記事の一覧（`posts.html`）の上の「年のサイト」。プラグイン・デザインと同じく、前段が `manage` の人にだけ通す GET の道が答えたときだけ出す。見るのは今のエディションの `GET /api/editions/<id>/settings`（サーバーの根の道。台帳が無ければ出ない）
- **道はサーバーの根**: エディタは `/e/<id>/editor/` に固定される（§6）が、エディションの道（`/api/editions…`）はエディションの道ではない。`/e/<id>/api/editions` はそのエディションの Api に行き 404 になる。画面は自分のアドレスから根を求めて（`serverRoot`）`<根>/api/editions` を呼ぶ
- 一覧: 名札・状態（公開中・準備中・過去と、過去のフォルダ）・id・作った日・今開いているもの、「編集の画面を開く」（`<根>/e/<id>/editor/posts.html`）、「サイトを見る」「下見の場所を見る」（`url` があるとき）
- 作る（1 列の形）: 名札、アドレスに使う名前（id）、作り方（写して作る［既定］・見た目だけ写す＝`filesFrom`・白紙から）、写し元（既定は公開中）、写すもの（ページ・ヘッダーとフッター・見た目・書体は既定で入、件は型ごとに既定で切）。選ぶたびに下見（`dryRun`）を送り、写すものの数・写さない記事・有効にし直すプラグイン・つながらないリンクを文で出す。見た目を切ると件は選べず、その理由を出す。名札と id は画面でも確かめ（`checkNew`）、断りは欄の下に出す。作ったら「開いて直す」を出して一覧を新しくする。答えが届かなかったら一覧を読み直す。下見が 403 なら「作る」を押せなくして理由を出す
- 前段が通す道: エディタのファイル（`/e/<id>/editor/editions.html`・`editions.mjs`・`editions-core.mjs`）、`GET /api/editions`、`GET /api/editions/<id>/settings` と `POST /api/editions`（どちらも `manage` の人だけ。`POST` は待ち時間 300 秒）。エディタのファイルを名前の形で通し、段 2 の道（§10）をすでに通している前段なら、足すものは無い
- 記事の一覧は `editions-core.mjs` を入口を出すときだけ読む（読めなければ入口を出さないだけ）。前段がファイルを 1 つずつ通す形でも、反映の順（WGE → 前段）の間に記事の一覧が開かなくなることはない（`review.mjs` と同じ形）
- 台帳が無いときは「まだ年のサイトがありません」とだけ出す（最初のエディションに名前を付ける画面は、まだ無い。コマンドラインか前段から）
- この版で作らなかったもの: 設定・外す・入れ替え・取り消し（§8.4 で足した）、テーマ・型（§8.5 で足した）

### 8.4 画面「年のサイト」の管理（2026-12-06 実装）

§8.3 の画面に、設定・外す・入れ替え（下見つき）・取り消しを足した。道は §6 のとおりで、サーバーに足したのは設定の `hash` と `expectedHash` だけ（§4）。答えの読み方・判定・文は `editions-core.mjs`（試験は `editions-core.test.mjs`）、画面は `editions.mjs`。前段のアプリの今の画面（同じ道を使う）の言葉・確かめ方・答えの読み方を、WGE の言葉と作りに移した。

- 誰に出すか: 前段が `manage` の人にだけ答える `GET /api/editions/<id>/settings`（開いたエディションか公開中のもの）が答えたときだけ、行のボタン・「書体」のリンク・直前の入れ替え・作るの欄を出す。答えなければ、一覧と「編集の画面を開く」「サイトを見る」だけにして「サイトを管理する人だけです」と出す（§8.3 の版は、作るの欄を出して下見の 403 で押せなくしていた）
- 行: 「編集の画面を開く」・「書体」（過去でないもの。`<根>/e/<id>/editor/design.html`）・「サイトを見る」か「下見の場所を見る」のリンクと、「設定」（どれも）・「入れ替える」「外す」（準備中のものだけ。「外す」は行の右端に離し、赤い字）のボタン。作った日のほかに、入れ替えた日（`switchedAt`）も出す
- パネル: ボタンを押すと、その行の下に開く。開くのは 1 つだけ。一覧を描き直しても（読み直し・入れ替えの最中の見張り）開いたままで、打ったものと選んだもの、キーボードの位置と打っている欄のカーソルも残る。書き込みを送っている間（答えが届かずに一覧を読み直している間も）は、行のボタン・「この入れ替えを取り消す」・パネルの「やめる」を押せなくする（答えの処理が、あとで開いたパネルを閉じないように）。直しかけの設定や、入れ替えで選んだものがあるまま別のパネルを開く・閉じるときは、先に聞く。終わったら、何が起きたかを一覧の上に出して、そこへキーボードの位置を移す
- 設定: 8 項目を、サイトの名前・言語（日本語だけ／日本語と英語／英語と日本語）・もう一方の言語の名前（言語に合わせて英語か日本語の一方）・ブログの名前・アイコン・共有の画像・ページの種類（サイト／記事）の欄で出す。サイトの名前の無い種類（ブログだけ）では、その種類が使わない欄を出さない。最初のエディション（`fromEnvironment`）と過去のものは読むだけ。`site.json` が読めないときは `problem` を出し、置き換えで直せることを書く
  - 保存の前に、サーバーと同じ検査（`Editions::checkSettings` と §4 の種類の決まり）を欄ごとに出す。ブログの名前を空から付けるときは、断られうることを欄の下に書く（道の無いページの有無はサーバーだけが分かる）
  - 公開中のものは「保存すると、公開中のすべてのページをすぐに書き直します」と書くだけで、確かめの窓は出さない（設定は戻せる操作のため）
  - 保存は `expectedHash` つき。409 `settings-changed` なら「読み直す」を出す（打ったものは捨てる）。422 `site-settings` は `key` の欄に出す（サーバーの文が英語のときは画面の文で）。`unserved` は注意として出す
- 外す: アドレスに使う名前（id）をそのまま打つまで「外す」を押せない。外したら退避先（`removedTo`）を出す。今開いているエディションを外したら、画面のアドレスを公開中のものの `/e/<id>/editor/editions.html` に変える（`history.replaceState`。「一覧へ戻る」と読み直しが、無いエディションを指さないように）
- 入れ替え: パネルを開くと、今のサイトを残すフォルダの名前（既定は公開中の id）で下見を送る。フォルダの名前を変える・ファイルや記事を選ぶたびに、少し待ってから下見を送り直す（作るの下見と同じく、最後に送ったものだけを使う）。フォルダの名前は送る前に画面でも確かめる（`Editions::ARCHIVE` と、ほかの過去のフォルダ）
  - 下見の答え: 問題を理由ごとの文で（何をすれば直るか）。台帳の外のファイルとフォルダ（`rootOther` と `outside` を 1 つの道に 1 行。フォルダの中でページが指すものは、そのフォルダの行に書く）ごとに「写さない・過去のフォルダへ写す・根から外す」。公開中のページからたどり着くものは、最初から「写す」を選んでおき（2026-12-29。`firstChoice`）、その選び方で下見を送り直してから見せる。`broken` があれば、切れるリンクの数・道・指しているファイルを出す（ボタンは止めない）。準備中の記事を 1 件ずつ「残す・消す」（削除したものは数だけ）。移る記事の数、残っているもの（予約・依頼・公開したことのないページ・書き換えた下書き）、案内ページの数と例（20 まで）。`rootOtherTruncated` のときだけ、道を打って足す欄を出す（`EditionSwitch::COPY_PATH` で確かめる）
  - 選ぶたびに描き直すが、キーボードの位置（選んだ選択肢）は残す
  - 「入れ替える」は、最後の下見が今の選択と同じ本文で `ready` で、公開する年のサイトの名札を打ったときだけ押せる。押せない理由はボタンの下に出す。入れ替えは、最後の下見と同じ本文で送る。409 `not-ready` は答えの下見を出し直す。500 `switch-failed` は `recovered` で文を分け、`errors` を添える
- 取り消し: 直前の入れ替え（`lastSwitch` のうち取り消していないもの）を一覧の下に出す。「この入れ替えを取り消す」で `dryRun` の下見（戻る記事・残る記事・消す案内ページ・根に戻すもの・問題）を出してから「取り消す」。取り消しは打って確かめない（入れ替えの前の形に戻すだけで、下見で中身を見せるため）
- 答えが届かないとき（§6 の時間切れ対策）: 接続の失敗、前段の 502・503・504（本文が何でも）、WGE の答えでない 5xx と 2xx（途中で切れた本文）は「届かなかった」とする（`answerOf`）。そのときは `GET /api/editions` を 3 秒ごとに読み直して（約 5 分まで）判定する。入れ替えは押す前の `lastSwitch` より新しい番号でその id への入れ替えがあるか、取り消しは同じ番号が `undone` か、外すは一覧に無いか、作るは一覧にあるか、設定は `switching` でなければ設定を読み直して送った値と同じか。`switching` の間は「最中です」と出して待つ。判定できなければそう書き、一覧の読み直しを勧める
- 入れ替えなどの最中（一覧の `switching`）: 一覧の上に出し、「入れ替える」「外す」「この入れ替えを取り消す」「作る」を押せなくし、5 秒ごとに一覧を読み直して終わりを待つ
- 言葉: エディタと §8.3 の画面にそろえる（「アドレスに使う名前」「名札」「下見の場所」「運営者」「サイトを管理する人」）。時刻は見る人の時刻で出す
- 前段が通す道（§10 の段 2 の道を通している前段なら、足すものは無い）: `GET /api/editions/<id>/settings`・`POST /api/editions/<id>/(settings|remove|switch/preview|switch)`・`POST /api/editions/undo-switch`（どれも `manage` の人だけ。POST は待ち時間 300 秒）と、書体の画面（`/e/<id>/editor/design.html` と design.md の道）。エディタのファイルは増やしていない

- **影響の大きい操作の見せ方**（2026-12-30）: 入れ替え・フォルダに移す・外す・転送先の変更・取り消しのボタンを赤い枠と「⚠」にし、パネルの先頭に「影響する範囲」「元に戻すには」を出す（wording.md §3.15）。置き場所と、名札の入力などの確かめは変えていない
- **ログインしていないときに直に開いたとき**（2026-12-30）: 一覧の 401 を「エディションの一覧を読み込めませんでした。」と出していた（ほかの画面はログインの画面へ送る）。ping がログインを求めるとき（単独の形）はログインの画面へ送り、ログインするとこの画面に戻る。2 段階認証の設定が要るときは、その画面へ送る。管理者でない人が開いたときは、管理者だけの画面だと出す（`listRefusal`）。前段の後ろでは ping がログインを求めないので、送らない

### 8.5 テーマとデータの型の画面（2026-12-07 実装）

「年のサイト」の行から開く 2 つのページ（`theme.html`・`types.html`）。道は §6 のとおり（`GET|POST /api/editions/<id>/theme`・`…/types`）で、サーバーには何も足していない。持ち主の決定（2026-12-05）「型を変えたいときにワンオフでなく汎用に」に合わせ、型の宣言（data.md §2・§9、i18n.md §6・§13）は全部の項目をこの画面で直せる。

- 入口: 行の「テーマ」「データの型」（「書体」と並べる。管理する人だけ・過去でないもの）。開く先は「年のサイト」と同じフォルダの `theme.html#e=<id>`・`types.html#e=<id>`。`#e=` が無ければ、ページのアドレスの `/e/<id>/`、それも無ければ公開中のもの（`editions-core.mjs` の `editionAbout`）
  - そのエディションの `/e/<id>/editor/` で開かないのは、テーマや型のファイルが壊れたエディションは自分のエディタを配れない（503）ため。直す場所がそのページなので、配れるエディションのフォルダから開く（試験で、手で壊したテーマのエディションをこの形で開けることを確かめた）
  - 開いたまま `#e=` だけが変わったら、ページを読み直す（前のエディションのまま保存しないため）
  - 2 つのページは、サーバーの根の道（`/api/editions/<id>/…`）と、そのエディションの読むだけの道（`/e/<id>/api/ping`・`/e/<id>/api/pages`。言語とページの一覧）を呼ぶ。ファイルの壊れたエディションでは後の 2 つが答えない（503）。そのときは言語の欄を出さず（読んだ `i18n` はそのまま残す）、ページは打って決める
- 過去のものは読むだけ（欄を押せず、保存のボタンを出さない）。公開中のものは「保存すると、公開中のすべてのページがすぐに書き直されます」と書くだけで、確かめの窓は出さない（設定と同じ。テーマも型も直し直せるため）。保存は `expectedHash` つき。409 `theme-changed`・`types-changed` は「読み直す」（打ったものは捨てる）。答えが届かないときは、一覧の `switching` を見ながら同じ道を読み直し、送ったものと同じかで「保存した」「されていない」を言う（§6）。保存している間は、欄を押せない（`inert`）
- 書いていない値は読んだまま残す: どちらのページも読んだオブジェクトから始め、画面が触った場所だけを変えて丸ごと送る。画面の知らない鍵はそのまま送る（サーバーが断れば、そのまま断りを出す）。ページを離れる・読み直すときは、直しかけがあれば聞く（`beforeunload`）

テーマ（`theme.mjs`・`theme-core.mjs`）

- 2026-12-09: 画面の上に初心者向けの「配色と飾り」（配色の候補・主な色・読みやすさの一覧・飾り）を足し、下の欄は「詳しい設定」として畳んだ（palettes.md）。単独の形でも同じページを 1 つのサイトに使う（site-settings.md）

- 欄: 色（主な色など 7 つと任意の 6 つ。色を選ぶ四角と `#rrggbb` の欄）・文字の大きさと行間とボタンの文字の太さ・余白・幅とスマートフォンの形に変える幅と角の丸み・飾り（見出し 2・カードの影・ヘッダー）・ロゴの大きさ。どの名前があるかは `schema.json`（`tokens.space`・`theme.color`・`colorOptional`・`fontSize`・`width`・`decor`・`logo`）から作り、画面が持つのは日本語の名前だけ（`schema.json` が新しい名前を足すと、その名前のまま欄が出る）
- 書体（`font.body`・`font.heading`・`font.stylesheet`）は出さない（書体の画面のもの。`font.stylesheet` は道でも変えられない）。読んだまま送る
- 規則を写していない: 値が使えるかは、書き出し器の `validateTheme`（`packages/source/js/render.mjs`。PHP の `Renderer::validateTheme` と共通の試験データで同じ）に聞く。欄ごとの知らせは、既定のテーマ（GET の `default`）にその欄の値だけを入れて `validateTheme` に通し、その欄の鍵で断られたら出す。打っている間は、すでに赤字の欄だけ確かめ（直ればすぐ消える）、欄を離れたら確かめる。欄の外のもの（画面の知らない鍵・手で書いた書体）で断られるときは、欄の上に出して保存しない
- 任意の欄を空にすると鍵ごと外す（飾り・ロゴの大きさは、空になったらグループごと外す）。「既定の値にする」は欄を既定のテーマの値にするだけ（保存は「保存する」。ファイルを消す `theme: null` は画面からは送らない）
- 422 `theme-invalid` は `key` の欄に、画面の言葉（その欄に何を書くか）で出す。`theme-stylesheet` は書体の画面へ案内する

データの型（`types.mjs`・`types-core.mjs`）

- 形: 左に型の並び（選ぶ・「＋ 型を足す」）、右に選んだ型。狭い幅では 1 列。型ごとに次の部分
  - 名前: 型の名前、サイトのもう一方の言語での名前（言語の設定があるときだけ。`i18n.<言語>.label`）、英字の名前（型 id）
  - 項目: 1 項目 1 行（項目の名前・種類・必須・上へ・下へ・消す）。種類が選択肢なら選択肢を 1 つずつの欄で（足す・上へ・消す）、ほかの型の件なら指す型。「ほかの設定」に畳むもの: 英字の名前（項目名）、もう一方の言語での名前、入力欄の下の説明（`hint`）、文字数の上限（`max`）、訳も書けるようにする（`translate`。言語の設定があるか、読んだ宣言にあるときだけ）、送る前に縮める長い辺（`maxSide`）、選択肢ごとの補足（`notes`）ともう一方の言語の訳と補足。畳んだ行に、何が決まっているかを書く
  - 一覧での出し方: 題名にする項目（`title`）、並べる順（`sort`）、この型の件を並べるページ（`page`。そのエディションのページの一覧から選ぶ。訳のページとヘッダー・フッターは出さない。「ほかのアドレス…」で打てる。打ったものは `posts-core.mjs` の `cleanPath` で書き出し先にする）
  - カードで並べるとき（`card` の 6 か所）、表で並べるとき（`table`）、ロゴで並べるとき（`logo`）、ほかの型の件へのリンク（`links`。ほかの型の件の項目ごとに、リンクにする項目を選ぶ）
  - 前へ移す・後ろへ移す・この型を消す
- 英字の名前（型 id・項目名）: 読んだものは変えられない（件の中身がその名前で保存されているため。今の決まりのまま）。画面で作ったものは名前から作る: もう一方の言語での名前、なければ名前の英字と数字（`Sponsors` → `sponsors`、`Official Website` → 型は `officialwebsite`・項目は `official_website`）。日本語だけの名前からは作れないので、作ったときの仮の名前（`type`・`field` に番号）のまま。読んだ型・項目の名前、プラグインの型の名前とは重ねない（番号を足す）。「変える」を押すと打てるようになり、以後は名前に付いていかない。名前が変わると、それを指す所（題名・並べる順・カード・表・リンク・ロゴ・訳、型ならほかの型の項目の `to`）も付いていく
- 項目を消す・種類を変えると、合わなくなった場所から外す（題名・並べる順・カード・表・リンク・ロゴ、訳の値と補足、選択肢の補足。画面に出していない言語の `i18n` も）。種類を変えると、その種類だけのもの（文字数の上限・長い辺・選択肢と補足・指す型・訳）を外し、新しい種類に要るもの（選択肢は空、指す型はほかの最初の型）を入れる。選択肢を打ち直すと、補足と訳が付いていく（選択肢と、打って決める英字の名前は、欄に入ったときの宣言から打つたびに作り直す。打つ途中でほかの選択肢やほかの項目と同じ文字を通っても、補足・訳・指す所が抜け落ちない）。型を消すと、ほかの型でその型を指していた項目も消す（何を消したかを知らせ、保存までは「直す前に戻す」で戻せる）。消す・種類を変えるのは保存までは戻せるので、確かめの窓は出さない（件への影響は保存の前に見せる）
- 正しいかはサーバーに聞く: 直すたびに少し待って（0.5 秒）`dryRun` を送り、最後に送ったものの答えだけを使う。422 `types-invalid` の `key` を、その場所（型・項目・欄。選択肢の値に `.` があっても読めるよう、前から読む。`placeOf`）に画面の言葉で出す。ほかの型の場所なら、ボタンの下の行に「その型を開く」を出す。保存の前にもう一度聞き、答えが断りなら、その欄へ移る
- 件への影響: `dryRun` の `affected` は、新しい宣言に合わない件をすべて数える（前から合わない件も）。そこで、読んだ宣言のままの `dryRun` も読み込んだときに 1 度送り、その件を除いて「この保存で」出なくなる件・合わなくなる件をボタンの下に出す（`splitAffected`。前からの件は、変わらないことを書き添える）。この保存で影響がある件があれば、「保存する」で中身（件の名前 5 つまで）を見せ、「それでも保存する」で保存する
- 型が 0 個になったら、宣言を外す（`types: null`）ことを書く
- 画面の描き直し: 形が変わる操作（ボタン・選ぶ欄）で描き直し、キーボードの位置・畳んだ部分の開き・カーソルを残す。文字を打っている欄は描き直さない（入力の途中の文字（IME）を壊さないため）。打った文字が出る所（型の並び・英字の名前・選ぶ欄の項目の名前）はその場で直す。選ぶ欄の値は項目の並びの位置で、押したときに名前を読む
- 規則の写し: 画面が自分で持つ規則は 2 つだけにした。どの種類の項目がどこに置けて何個までか（`PLACES`）と数と長さ（`LIMITS`。画像の長い辺だけは、前からある `media-core.mjs` の値を使う。`data.json` の `maxSides` で照らしてある）、英字の名前の形（`TYPE_ID`・`FIELD_NAME`）。選べる項目を絞ることと、合わない場所から外すこと、名前から作る id がサーバーに通ることに使う。どれも `fixtures/declarations.json` に書き、`test.php` が `Data::fromDeclaration` に 1 つずつ聞いて確かめ、`types-core.test.mjs` が同じ値かを確かめる。宣言の正しさそのもの（`fromDeclaration` の検査）は JS に写していない
- 前段が通す道（足すものは無い）: エディタのファイル（名前の形で通している）、`GET|POST /api/editions/<id>/(theme|types)`（`manage` の人だけ。POST は待ち時間 300 秒）、`GET /e/<id>/api/(ping|pages)`。`schema.json` と書き出し器の `render.mjs` は `../source/` から読む（エディタと同じ）
- 言葉: エディタと「年のサイト」にそろえる（「名札」「下見の場所」「公開中」「準備中」「件」「項目」）。英字の鍵の名前（`page`・`i18n` など）は出さない。サーバーの文に英字の鍵が入るときは、場所ごとの画面の言葉にする（画面の知らない鍵の断りだけ、運営者のために鍵を添える）

### 8.6 画面「年のサイト」の見せ方（2026-12-07 実装）

§5.1・§5.2 の見せ方を、画面「年のサイト」から選んで変える。道は `POST /api/editions/{id}/visibility`（§6）で、前段が `manage` の人にだけ通す（中継に足すのは §10 のとおり。待ち時間 300 秒）。

- **札**: 一覧の各行の状態の横に、見せ方を 1 語で出す（「公開」「検索避け」「非公開」、公開中の非公開は「停止中」）。色は添えるだけで、意味は語で言う。状態の 1 行も見せ方に合わせる（例「公開中（公開を停止しています）」「準備中（非公開。委員に見せるリンクでだけ見られます）」。既定の見せ方では今までの文のまま）
- **パネル「見せ方」**（行のボタン。どの状態の版にも。入れ替えなどの最中は押せない）: 今の見せ方、3 つの選択肢（状態ごとの意味の文と、「今」「この状態のふつう」の印）。選ぶと、押す前に「変えると、こうなります」を箇条書きで出す（書き直し・置き場の移動・案内ページを外す・停止中のページ・戻す先に手で置かれたファイルがあると止まること・委員に見せるリンクの有無）。今と同じなら押せず、理由をボタンの下に出す
  - 公開中を非公開にするときは、名札を打つ欄を出し、名札をそのまま打つまで押せない。ボタンは赤の「公開を停止する」。停止中から戻すときのボタンは「公開を再開する」
  - 開くと、キーボードの位置は今の見せ方の選択肢に置く（矢印で隣へ移る）
  - 答え: 一覧の上に何が起きたか（書き直した数・停止中のページの数・外した／置き直した案内ページの数・前の場所に残った手で置かれたファイル）。断り（`path-occupied` はファイルの名前と「何も変えていません」、名札の違い、`storage` の `restored` で文を分ける）はボタンの横に出し、ボタンはすぐ押せる形に戻す
  - 答えが届かないとき（§6）: 一覧を読み直し、その版の見せ方が選んだものになっていれば「変えた」、入れ替えなどの最中なら待つ、そうでなければ「変わっていません」
- **非公開のあいだ**（非公開の版のパネルの下）: 「片付ける」（`sweep`。WGE が書いたときと同じ中身のファイルだけを消し、手で置かれたもの・書き換えられたものは消さずに名前を知らせる、と横に書く）と「見られる人を締め出す」（`revoke`。これまで開いた人を見られなくし、見るには前段から開き直す、と書く）。どちらも確かめの窓は出さない
- **残りの知らせ**（行の下。管理する人だけ）: `leftPublic` を「〈下見の場所〉に、この編集サーバーが残したファイルが n 個あります。「見せ方」の「片付ける」で消せます」、`foreign` を「〈…〉に、手で置かれたファイル（または書き換えられたファイル）が n 個あります。この編集サーバーは触りません」
- **委員に見せる**: 非公開の版の行に、前段の入口へのリンク（`WGE_VIEW_LINK` の `{id}` をエディションの id にしたもの）を、別のタブで開く形で出す（見せる道は枠に入れられない。server.md §6.5）。出せないときは理由を行の下に出す: `link-missing`（運営者が前段の入口を設定すると出ます）、`origin-missing`（見せる道が設定されていないので、今はだれも見られません）、`same-host`（公開中のサイトか下見の場所と同じホストなので、安全のため使えません）、一覧が何も言わない古いサーバー（運営者が設定すると出ます）。非公開の版では「サイトを見る」「下見の場所を見る」は出さない（`url` が null）
- **入れ替えの下見**: 答えの `visibility.notes`（§9.3）を「見せ方」の見出しで箇条書きに出す。入れ替えの答えの `stubsHidden` も結果の行に出す
- **エディタの札**（ping の `edition`。2026-12-07 に実装担当が決めた）: 見せ方が状態の既定と違うときだけ、ping の `edition` に `visibility` が付き、札の文を変える
  - 公開中・停止中「〈名札〉（公開中・停止中）を直しています。公開すると非公開の置き場に出ます。サイトには「公開を停止しています」のページが出たままです。」
  - 非公開の準備中「〈名札〉（準備中）を直しています。公開すると非公開の置き場に出て、委員に見せるリンクでだけ見られます。」
  - 検索避けだけの公開中「…公開するとサイトに出ます（検索エンジンには出しません）。」、公開の準備中「…公開すると、下見の場所に出ます（検索エンジンにも出ます）。」
  - 過去は今までどおり（読むだけ）。既定の見せ方では ping も札も今までと同じ
- **前段がすること**（`WGE_VIEW_LINK`。server.md §6.5）: 前段の入口（例 `https://front.example/site-editor/view/{id}`）を作り、ログインした人なら切符を作って `WGE_VIEW_ORIGIN/_view/<id>/_ticket/<切符>` へ 303 で送る。`WGE_VIEW_LINK` には、その入口の型を `{id}` 入りで入れる（http(s) のアドレスで `{id}` は 1 つ。違えば起動しない）

## 9. 入れ替え（段 3・2026-12-05 実装）

入れ替えられるのは、ページのサイト（サイトの名前があるもの）どうしで、準備中のエディションを公開中にするときだけ。運営者は、まず下見を流し、答えを見てから同じ指定で入れ替える。

```
php packages/server/trusted-front.php --edition-switch <id> --archive-path <folder> \
  [--copy <path,…>] [--retire <path,…>] [--keep-posts <id,…>] [--drop-posts <id,…>] [--no-stubs] [--dry-run]
php packages/server/trusted-front.php --edition-switch-undo [--dry-run]
```

答えは JSON で標準出力に出る。終わりのコードは、下見なら `ready` のとき 0、入れ替えと取り消しなら `ok` のとき 0（ほかは 1）。

**下見**（何も変えない。`ready` が true でなければ入れ替えない）:

- `archivePath`（今の公開中を残すフォルダ）: 英小文字・数字・ハイフンの名前 1 つか 2 つ（`2026`、`archive/2026`）。`media`・`blog`・`_wge` で始まらない（`archive-path`）。ほかの過去のエディションの最初のフォルダと同じでない・サイトの根に空でないフォルダやファイルが無い（`archive-taken`）
- 新しい公開中のページの道（その台帳の道）が、サイトの根の台帳の外のファイルとぶつからない（`path-occupied`。今の公開中が書いたファイルは消すので構わない）・過去のフォルダの中でない（`path-reserved`）
- `outside`: 今の公開中のページ（台帳の `.html`）が相対の道とサイトの URL で指す先のうち、台帳の外のもの（ブログ・`media/`・`_wge/`・ほかの過去のフォルダを除く）。道・根にあるか・指すページ（5 つまで）。共有の画像（`og:image` の `WGE_SITE_IMAGE`）とアイコンもここに出る。過去のフォルダに書き出すと、これらはそのフォルダの中を指すので、運営者が `copy` で写すものを選ぶ
  - **手で置いたページが使うもの**（2026-12-29）: ページが指す先が、手で置いたページ（`.html`・`.htm`）かスタイルシート（`.css`）なら、その中も読んで、そこから相対の道で指すもの（`href`・`src`・`poster`・`srcset`・`url()`・`@import`）を足す。足したものも同じように読む。コメントとスクリプトの中身は読まない（スクリプトが組み立てるアドレスは分からない）。`/` で始まる道とサイトの URL は根を指したままなので拾わない。根に無いもの・WGE のもの・ブログと過去のフォルダも拾わない（写したページからブログへの相対のリンクが切れることは、知らせない）
  - 根の外へのリンク（シンボリックリンク）は読まない。読むのは 1 回の下見で 2,000 ファイル（`EditionSwitch::HAND_READ_MAX`）、1 ファイル 4MB（`HAND_READ_BYTES`）まで。下見は選ぶたびに走るので、手で置いた大きな古いサイトがあっても終わるようにするため。読まなかった数を `unread` で返し、画面に出す
  - 各要素の `pages` は、指しているファイル（手で置いたものも含む。5 つまで）。`linked` は、公開中のページからたどり着くか（`copy`・`retire` に選んだものだけが使うものは false）。`copyable` は、`copy` に書けるか（日本語の名前などは false）
- `broken`（2026-12-29）: 今の選び方のまま進めると切れるリンク。フォルダに入るもの（公開中のページと、`copy`・`retire` に選んだもの）が指していて、根にあるのに `copy`・`retire` に無いもの。`{count, items}`（`items` は 20 まで。`{path, pages, copyable}`）。**`ready` は変えない**（切れると分かったうえで残すこともできる）
  - きっかけ: 2026-12-18 に実際のサイトを「フォルダに移す」で移したとき、根に手で置いた会場の地図などを写さないまま進み、移したページからのリンクが 4 つ切れた。画面の最初の選択は「コピーしない」で、注意は説明の文にしか無かった
- `rootOther`（段 2・2026-12-05）: サイトの根にあって `copy`・`retire` に名指せるものの一覧。`outside` は今の公開中のページが指すものだけなので、どのページも指していない手で置いたページ・css・js・資料などは出ない。それを画面で選べるようにするため。各要素は `{path, kind, referenced}`
  - `kind` は `"file"` か `"dir"`。`referenced` は、今の公開中のページからそれ（フォルダならその中）にたどり着くか（`outside` の `linked` が true の道と同じ見方）
  - 拾い方: 根の直下から。台帳のファイルと、記録のままの案内ページ（§9.2）は出さない。フォルダは、中に台帳のファイルか案内ページがあれば中を見て（`en/old.html` のように 1 つずつ）、無ければフォルダ 1 つで出す。`media/`・`blog/`・`_wge/`・過去のエディションのフォルダ・この入れ替えの `archivePath` の最初のフォルダは出さない。`copy` の道に書けない名前（`.htaccess` のように `.` で始まるもの、空白や日本語を含むもの）とリンクは出さない
  - 並びは道の順（バイトの順）。多くても 200 件（`EditionSwitch::ROOT_OTHER_MAX`）で、それより多ければ `rootOtherTruncated` が true（画面は道を打つ欄も残す）
  - 下見の答えにだけ入れる（入れ替えの答えには入れない）。何も変えない
- **リンクを通らない**（2026-12-05、点検の指摘）: `copy`・`retire` の道、`archivePath`（2 段のときの途中も）、案内ページを置く道、取り消しで `retire` を戻す道のどれかの段がシンボリックリンクなら、サイトの外に写す・消す・書くことになりうるので使わない（`copy-path`・422 `retire-path`・`archive-taken`、案内ページは置かない、取り消しの下見は `path-occupied`）。フォルダの中のリンクは、前から写さない
- `copy`: サイトの根からの道（ファイルかフォルダ）。根にあり、台帳のファイル（とそれを含むフォルダ）でなく、`media/`・`blog/`・`_wge/`・過去のフォルダでなく、記録のままの案内ページ（§9.2）でないもの（`copy-path`）。フォルダの中の案内ページは写さない
- `retire`（段 2・2026-12-05）: `copy` と同じ条件の道のうち、**根から外す**もの。過去のフォルダへ写したうえで根から消し（`copy` に書かなくても写す）、元のバイトを `WGE_DATA/switch-retired/<入れ替えの番号>/` に残し、入れ替えの記録に入れる（取り消しで根に戻す）。手で置いた古いページ（例 `logo-check.html`）を、過去のエディションと一緒に片付けるため。条件に合わない道は、下見でも入れ替えでも 422 `retire-path`（`path`・`message`。`problems` には入れない＝取り決め §3.6 の文面どおり）。`retire` の道は根から消えるので、新しい公開中のページの道とぶつかっても `path-occupied` に数えない
- `stubs`（段 2。真偽、既定 true）: 根から消える道に案内ページを置くか（§9.2）。答えの `stubs` は `{count, sample}`（置く数と、最大 20 の道）。false なら `count` は 0
- 記事（§9.1）: 移す記事（今の公開中の記事すべて。削除したもの・公開していないものも）の一覧、準備中の記事の一覧と残す・消すの指定。消していない準備中の記事に指定が無い・両方にある（`post-decision`）、知らない id（`post-unknown`）、移す記事と同じ id のページが新しい公開中に残る（`post-conflict`）、記事を移す先にブログが無い（`blog-needed`）
- `pending`: 両方の予約・開いている依頼・公開したことのないページ・公開したあと書き換えた下書きの数（残っていても入れ替えられる）

**入れ替え**（サーバー全体の錠の中で。失敗の試験のための段の名前を括弧に）:

1. 両方のエディションのバックアップを取る（`Backups::take('manual')`、それぞれの錠の中で。管理者が取ったものと同じく新しい 3 つが残る）。取れなければ何も変えずに 409
2. （`posts`）準備中の記事のうち消すものを「削除」の印にし（`deleted_pages`。削除したものの一覧から戻せる）、移す記事を履歴ごと新しい公開中のデータベースへ写す（`pages`・`versions`・`page_meta`・`deleted_pages`・`schedules`・`review_requests`。依頼の番号は写した先で振り直す）。今の公開中には、終わりまで残す
3. （`archive`）根の `media/` を過去のフォルダへ写し、`copy` と `retire` のものを写し、今の公開中を過去として過去のフォルダに書き直す（`--rebuild` と同じ書き方。ブログは書かない）
4. （`root`）今の公開中が根に書いたファイル（入れ替えの前の台帳の分）を根から消す。`retire` のファイルを `switch-retired/<n>/` に写してから根から消す（`n` は錠の中で、記録を入れる前に決める入れ替えの番号。前の失敗の残りのフォルダがあれば `<n>-old-<UTC の時刻>` に名前を変えてから使う）
5. （`live`）準備中の書き出し先の `media/` を根へ写し、新しい公開中を根に書き直す（ブログはすべての記事で）。根の `blog/` の中の、新しい公開中が公開していない記事のフォルダを消す。そのあと案内ページを置く（§9.2）
6. （`preview`）新しい公開中が準備中の書き出し先に書いたファイル（入れ替えの前の台帳の分）と `blog/` を消す。画像は残す（写しただけで、動かさない）
7. （`ledger`）移した記事を今の公開中のデータベースから消し、エディションの台帳（状態・`archive_path`・`switched_at`）と入れ替えの記録（`edition_switches`：移した・残した・消した・写したもの（SHA-256 つき）・根から外したもの（SHA-256 つき）・置いた案内ページ・上書きした前の案内ページ・バックアップの id）と案内ページの表 `moved_pages` の行を 1 つのトランザクションで直す

- 画像は「写すだけで、消さない」。名前が中身から付く（同じ名前は同じ中身）ので、写した先にあれば写さない
- 書き出しの台帳（`site_files`）はエディションの中の道で持つので、どこに書き出しても同じ行のまま使う。ただ、準備中として書き直すと共有のファイル（`sitemap.xml`）の行が消えるなど、書いた場所で行が変わる。だから、どこから何を消すかは、入れ替えの前に控えた台帳で決める
- **途中で失敗したら**（例外・書けない・`WGE_TEST_SWITCH_FAIL` の段）、そこまでを逆にたどって戻す: 移した記事を消し（今の公開中から消したあとなら写し戻してから）、消した印を外し、ID がぶつかって取り除いた準備中の記事は控えた行から入れ直す。過去のフォルダは丸ごと消す（下見で無かった・空だったことを見ている）。この入れ替えが置いた案内ページを消し、根からは新しい公開中が書いたものを消し、今の公開中の台帳を控えに戻して根に書き直す。入れ替えの前に控えた案内ページ（表の行とバイト）を戻し（新しい公開中が上書きしたものも）、`retire` のファイルを控えから根に戻す。準備中の書き出し先も、台帳を控えに戻して書き直す。台帳は変えない。答えは 500 `switch-failed` と `recovered`（すべて戻せたか）・`errors`・`backups`
- **取り消し**（直前の入れ替えだけ。`undo-switch`）: 入れ替えの記録のとおりに逆へ。記事は、新しい公開中にある記事のうち、準備中から残したもの（`kept`）と、入れ替えで消した印を付けたものを除いて、過去のエディションへ戻す（入れ替えのあとに書いた記事も戻る）。新しい公開中は準備中の書き出し先に書き直し、この入れ替えが置いた案内ページ（記録のままのもの。変えられていたら行だけ消してファイルは残す）を消し、新しい公開中を根から消し、**この入れ替えで新しい公開中が上書きした前の案内ページを戻し**（その道が空いていれば。記録に中身を持っている）、過去のエディションを根に書き直し、`retire` のファイルを `switch-retired/<n>/` から根に戻す（控えのフォルダは残す）。過去のフォルダからは、その台帳のファイル・入れ替えで写したファイル（SHA-256 が同じもの。`retire` の写しを含む）・根にもある画像の写しだけを消し、空になったフォルダを消す（運営者が足したものは残り、`leftInArchive` で知らせる）。途中で失敗したら入れ替えたあとの形に戻す（案内ページは取り消しの前の行とバイトに戻す。500 `undo-failed`）
  - 取り消しの下見（`dryRun`）は、消す案内ページ（`stubs: {count, sample}`）と根に戻すファイル（`retired`）も出す。戻す道に WGE の書いていないファイルがあれば `path-occupied`、控えにファイルが無ければ `retired-missing`（取り決めの外で足した理由）で、取り消さない
- 入れ替えの記録の表 `edition_switches` はサーバー全体の表（最初のエディションの `wge.sqlite`）。バックアップの復元では残す（`Backups::KEPT`）

### 9.1 ブログ（エディションをまたいで 1 本）

- **記事はいつも公開中のエディションが持つ。** 入れ替えのとき、前の公開中の記事（書き出し先の無いページ。削除したもの・公開していないものも）を、履歴ごと新しい公開中へ移す: `pages`・`versions`・`page_meta`・`deleted_pages`・予約・依頼のうち記事の行。記事が使う画像は、前の公開中の画像と一緒に根の `media/` に残る。移したあと、新しい公開中の見た目（共通の部分・テーマ・デザイン）で `/blog/` を書き直す
- 読む人に届ける記事は、公開中のエディションで書く。準備中のエディションでも WGE のエディタからは記事を作れる（新しい見た目を確かめるため）が、前段は案内しなくてよい（前段のアプリは、準備中では「新しい記事を書く」を出さない。2026-12-04 の結合の確認から）
- 入れ替えの下見で、準備中のエディションにある記事を一覧にし、1 件ずつ「残す」（`keepPosts`）か「消す」（`dropPosts`）かを選ばせる（選ばないと入れ替えない。準備中で削除してあるものは消すとみなす）。見た目を試しただけの記事が、入れ替えで黙って公開されないため。残すものの id が移してくる記事とぶつかれば、下見で知らせて入れ替えを止める
- 「消す」は「削除」と同じ印を付ける（削除したものの一覧に出て、戻せる）。ただし移してくる記事と同じ id のものは、その id を空けるために行ごと取り除く（入れ替えの前のバックアップに残る。答えの `removed`）
- 過去のエディションの書き出しには、ブログを入れない（`<archive_path>/blog/` は作らない。`Api` の `past`）。過去のエディションは記事を持たないが、ブログの名前（設定）はそのままなので、`/api/pages` の答えの形は公開中と同じ（`pages` は空・`sitePages`）。過去のページの中のブログへのリンクは、サイトの根の `/blog/` を指すように書く（§5 の `withOuter`）
- 記事の URL（`blog/<id>/`）は入れ替えで変わらない
- 準備中のエディションのブログは、試しの場所に書き出す（検索除け・RSS なし。§5）
- 入れ替えの前に記事を移す試験：移す前と後で、`/blog/` の記事のページの本文が同じであること（共通の部分とテーマの違いだけ）

### 9.2 案内ページ（段 2・2026-12-05）

入れ替えで、前の公開中のページはサイトの根から消え、過去のフォルダ（例 `2026/`）へ移る。外から来た人や検索の結果が古い道（`/info/a.html`）で 404 にならないよう、WGE が小さな案内ページを置く。配るウェブサーバーの転送の設定には頼らない（`stubs: false` で置かない）。

- **置く道**: 入れ替えで根から消える道（出ていく公開中が根に書いた `.html`＝入れ替えの前の台帳の分と、`retire` の `.html`）のうち、新しい公開中が書かない道（その台帳に無い道）
- **中身**（スクリプトなし。`MovedPages::page`）: `<meta name="robots" content="noindex">`、`<link rel="canonical" href="<サイトの URL><archive>/<道>">`（サイトの URL が無ければ書かない）、`<meta http-equiv="refresh" content="0; url=<相対の道>">`、本文「このページは「<名札>」（<archive>/）へ移りました。」と、移った先へのリンク。`en/` の下の道では英語の 1 行（`lang="en"`）も足す。名札は出ていく公開中のエディションのもの。`x/index.html` は `<archive>/x/`（フォルダ）を指す（canonical・refresh・リンクとも）。相対の道は案内ページの深さから（`info/a.html` → `../2026/info/a.html`）
- **表** `moved_pages`（サーバー全体。最初のエディションの `wge.sqlite`）: `path`（根からの道。主キー）・`archive_path`・`switch_n`（置いた入れ替えの番号）・`sha256`（書いたバイト）。どのエディションの台帳（`site_files`）にも入れない＝`--rebuild` は触らず、サイトマップにも出ない。表は最初の案内ページを置く入れ替えで作る（台帳があるときだけ）
- **記録のままの案内ページ**＝表に行があり、ファイルの SHA-256 が行と同じもの。運営者が手で書き換えたら、もう WGE のものではない（WGE の書いていないファイルとして扱う）
- **公開中のエディションがその道にページを書くとき**（公開・書き直し・入れ替え・復元のあとの書き直し）: 記録のままの案内ページなら上書きしてよく、表の行を消す。判定は `Api::mayWrite` の 1 か所で、入口が最初のエディションのデータベースを見る `MovedPages` を、**根に書く Api（公開中として開いたもの）にだけ**渡す。準備中・過去の Api には渡さない（別のフォルダの同じ道に当たるため）
- 入れ替えの下見の `path-occupied`・取り消しの下見の `path-occupied` は、記録のままの案内ページを数えない。`copy`・`retire` に案内ページは書けず（`copy-path`・`retire-path`）、`outside` にも出さない
- **前の入れ替えの案内ページは、次の入れ替えでも残す。** 新しい公開中が書く道のものだけが上書きで消える（その行とバイトは入れ替えの記録 `stubsReplaced` に残し、取り消しで戻す。取り決めに無かったので決めた: 取り消しは入れ替えの前の形に戻すものなので、前の案内ページも戻す）
- **取り消し**は、その入れ替えが置いた案内ページ（記録のままのもの）を消し、`retire` を根に戻す
- 入れ替えと取り消しは、始める前に表の行と記録のままの案内ページのバイトを控え、途中で失敗したらその形に戻す（`live` の段で新しい公開中が前の案内ページを上書きして行を消したあとでも戻せるように）
- 答え: 下見・入れ替えの `stubs: {count, sample}`、入れ替えの `retired`（根から外したファイル）、取り消しの `stubsRemoved`（消した案内ページの数）・`retiredBack`（根に戻したファイル）
- 復元（operations.md §3）では、`moved_pages` は戻さない（`Backups::KEPT`）。根のファイルに従う表なので、戻すと根に残る案内ページの記録が消える（`site_files` と同じ考え）

### 9.3 見せ方との組み合わせ（2026-12-07）

見せ方（§5.1）は版に付いたまま、という決まりのうえで、入れ替えでは次のようにする（下見の答えの `visibility` で知らせる。どちらも状態の既定のときは `visibility` を出さない＝答えは今と同じ）。

- **公開中になる版（準備中だったもの）は、いつも公開になる。** 入れ替えは公開すること、という考えから。準備中のときに選んでいた見せ方（公開・非公開）の行は、入れ替えの台帳のトランザクションで消し、入れ替えの記録に `visibilityTo` として残す（取り消しで戻す）。非公開で準備していた版も入れ替えられる（`private-site/` から画像を根へ写し、そこから書いたものを消す。画像は残る）
- **過去になる版（公開中だったもの）は、見せ方をそのまま持つ。** 公開なら過去の既定（公開）、検索避けだけなら過去のフォルダに検索除けつきで書く
- 停止中の公開中から入れ替えるとき、根へ写す画像は、根に書いたページ（移った記事の公開中の版・ブログの目次・新しい公開中のページ）が使うものだけ（2026-12-07、安全性のレビューと確かめ直しの指摘）。下書きにしか無い画像や、ほかの画像は非公開の置き場に残る。**残り**: 移った記事の下書きが非公開の置き場にしか無い画像を使っていると、その記事をあとで公開したとき、根にその画像が無く欠ける（公開のときに写す仕組みは作っていない。過去の版を公開に戻せば過去のフォルダには出るが、根の記事からは届かない。画像を入れ直して公開する）
- `blog/` は WGE のもの: 停止中の公開中の入れ替えでは、過去として書き直した非公開の置き場の `blog/` と、失敗したときの根の `blog/` を丸ごと消す。運営者が `blog/` の中に置いたファイルも消える（今までの入れ替えも、準備中の書き出し先の `blog/` を丸ごと消していた）
- 取り消しのあと、入れ替えで根へ写した画像は根に残る（今までどおり「写すだけで消さない」）。非公開で準備した版を入れ替えて取り消すと、その版の画像の写しが根に残り、名前（中身から付く）を知っていれば読める。片付けるのは運営者（記録に名前は無い。根の `media/` のうち、今の公開中のどのページも使わないもの）
- **停止中（非公開）の公開中を入れ替えたら、過去になった版は非公開のまま**（調整役の「迷ったら版に付いたまま」に沿って決めた）。過去のフォルダ（`archivePath`）には書かず、`private-site/` のまま過去として書き直す（ブログは消す）。根の停止中のページを消し（記録のままのもの）、新しい公開中を根に書く。移る記事の画像は `private-site/media/` から根へ写す。案内ページは根に置かず `moved_pages_hidden` に控える（過去のフォルダが配られていないため。見せ方を公開にすると、過去のフォルダに書き、案内ページを置く）。`copy`・`retire` は今までどおり過去のフォルダへ写す（運営者のファイルは台帳の外なので、非公開でも過去のフォルダにある、という §5.1 の扱いと同じ）。下見の答えの `archive.url` は見せる道の URL
- 停止中の根のページは WGE のもの: 下見の `path-occupied`・`rootOther`・`copy` の断りは、案内ページと同じく、停止中のページ（記録のままのもの）を WGE のものとして扱う
- 入れ替えが途中で失敗したら、今までの戻しに加えて、停止中のページ（行とバイト）を控えに戻し、非公開の公開中を `private-site/` に書き直し、根へ写した画像（この回が写したもの）を消す
- **非公開の版がかかわる入れ替えは取り消さない**: 取り消しの下見で、過去の版か公開中の版が非公開なら `edition-private`（`problems`）で、`ready` が false。取り消すなら、先に見せ方を公開か検索避けに戻す。非公開で準備していた版を入れ替えたあと、その入れ替えを取り消すと（両方とも非公開でなければ取り消せる）、`visibilityTo` に従って非公開に戻り、`private-site/` に書き直す
- **取り消しは、両方の見せ方も入れ替えの前に戻す**: 公開中だった版が入れ替えの前に選んでいた見せ方を記録に `visibilityFrom` として残し（選んでいなければ残さない＝既定）、取り消しで戻す。入れ替えのあとで過去の版に選んだ見せ方（例: 検索避けだけ）は、取り消しで消える（取り消した公開中が、黙って検索避けにならないため）
- **停止中から入れ替えた入れ替えは、見せ方を戻しても取り消さない**: `visibilityFrom` が `private` なら、過去の版を公開に戻していても `edition-private` で断る。取り消すと停止中でなく公開中に戻るため（停止中に戻す取り消しは作っていない）
- 停止中の公開中のファイルは根に無いので、下見の `path-occupied` は、その版の台帳の道でも根のファイルを数える（停止中に公開したページの道に運営者のファイルがあれば、新しい公開中が上書きしないよう断る。停止中のページは WGE のものなので数えない）
- 端の場合: 過去の版を非公開にしたとき控えるのは `moved_pages` の行だけで、そのあとの入れ替えで上書きされた案内ページ（入れ替えの記録 `stubsReplaced`）は控えに無い。その入れ替えを取り消すと、それが根に戻るので、取り消しの最後に、非公開の過去の版を指す案内ページを控えへ移す（`MovedPages::hide`。失敗しても取り消しは成り立ったままで、記録に残す。この端の場合は試験していない）

## 10. 段

| 段 | 中身 |
|---|---|
| 1（実装済み） | 台帳・`/e/<id>` の道・準備中の書き出しと検索除け・白紙から作る（CLI と API）・エディタの札と固定・cron／`--rebuild`／バックアップが全部を回る・試験。過去のエディションへの書き込みの断り（409）も入れた（状態を `past` にする操作は段 3） |
| 2（道は実装済み・2026-12-05） | 前段の `manage` の道: 一覧の足し（`switching`・`lastSwitch`・`switchedAt`）・設定（§4）・外す（§8.1）・テーマと型（§4）・入れ替えの `retire` と案内ページ（§9・§9.2）・時間切れ対策（§6）。2026-12-05 夜に、写して作る（§8.2）と WGE の画面「年のサイト」の一覧と作る（§8.3）。画面は WGE が持つ方針に変えた（workflow.md）ので、前段のアプリの画面（設定・テーマ・型・入れ替え・取り消し・外す）は WGE の画面へ移すまでのもの。2026-12-06 に、設定・外す・入れ替え・取り消しの画面を「年のサイト」に足した（§8.4）。2026-12-07 に、テーマとデータの型の画面（§8.5）。残り: 外した版を画面で戻す、過去のエディションの検索除け（§12）、単独の形での `/e/<id>`（§12） |
| 3（実装済み・2026-12-05） | 入れ替えと過去のエディション（下見・入れ替え・失敗したときの戻し・取り消し・記事の移動・過去のフォルダへの道の断り・過去の中から根へのリンク）。コマンドラインと前段の道。画面は 2026-12-06 に「年のサイト」に足した（§8.4） |

前段のアプリの側（エディションを選ぶ画面と、中継が通す道に `/e/<id>` を足すこと）は、段 1 のあとにアプリの側で行う。入れ替えの道（`/api/editions/{id}/switch…`・`/api/editions/undo-switch`）を前段から使うなら、前段が `manage` の人にだけ通す（段 3 では運営者がコマンドラインで流す前提）。

見せ方（2026-12-07。§5.1）: 前段の中継に `POST /api/editions/{id}/visibility`（`manage` の人だけ・待ち時間 300 秒）を足す。非公開の版を見せるには、前段の切符と、入口の Web サーバーが試しの場所のオリジンで `/_view/` を WGE へ通す設定が要る（server.md §6.5。前段の中継には足さない）。画面（「年のサイト」の設定に見せ方・「委員に見せるリンク」）は次の PR。

変更履歴（テーマは 2026-12-12、データの種類は 2026-12-13。site-settings.md §6.1・§6.2.4）: 前段の中継に `GET /api/editions/{id}/(theme|types)/history`・`POST /api/editions/{id}/(theme|types)/restore`（`manage` の人だけ。戻しは書き込みなので待ち時間 300 秒）を足す。データの種類の変更履歴の画面は次の PR（site-settings.md §6.2.7 の PR 2）。

段 2 の道（2026-12-05）は、前段が `manage` の人（権限管理者）にだけ通す。前段の中継に足す道: `POST /api/editions`・`GET|POST /api/editions/{id}/(settings|theme|types)`・`POST /api/editions/{id}/remove`・`POST /api/editions/{id}/switch/preview`・`POST /api/editions/{id}/switch`・`POST /api/editions/undo-switch`、デザイン（書体）の `GET /e/<id>/api/design`・`POST /e/<id>/api/design/(draft|publish|undo-publish)`（design.md。WGE は前からある）。書き込みの道は待ち時間を 300 秒にする（§6 の時間切れ対策）。

## 11. 前の版の WGE に戻すとき

- **Search Console の確認の文字列と Google アナリティクス（analytics.md、2026-12-09）より前の WGE に戻すとき**: 表もファイルの形も変えていない。ただし、エディションの `site.json` に `verification`・`analytics` の鍵があると、前の版は知らない鍵として読めず、そのエディションが 503 になる。戻す前に、その鍵を消す（画面「年のサイト」の設定で空にして保存すれば、鍵ごと消える）。最初のエディションの環境変数 `WGE_SITE_VERIFICATION`・`WGE_SITE_ANALYTICS` は、前の版は読まないだけ。公開フォルダの `_wge/analytics.js` は台帳に載ったまま残り、前の版の書き直しではページから外れる（ファイルは残る）
- **Google タグ マネージャー（tag-manager.md、2026-12-11）より前の WGE に戻すとき**: 同じく、エディションの `site.json` に `tagManager` の鍵があると、そのエディションが 503 になる。戻す前に、画面「年のサイト」の設定で空にして保存する。最初のエディションの環境変数 `WGE_SITE_TAG_MANAGER` は、前の版は読まないだけ。公開フォルダの `_wge/tag-manager.js` は台帳に載ったまま残り、前の版の書き直しではページから外れる（ファイルは残る）

- 入れ替えの前なら、戻してよい。前の版は `editions/` と `editions` の表を読まないので、公開中のサイトは今のまま動く。準備中のエディションのデータはディスクに残り、版を上げ直せばまた使える
- **入れ替えのあとは、エディションを知らない WGE に戻さない。** 前の版は `WGE_DATA/wge.sqlite`（最初のエディション＝過去になったもの）を公開中と見て、次の公開でサイトの根に書き戻してしまう
- **入れ替えのあとは、段 3 より前の WGE（段 1）にも戻さない。** 段 1 は過去のエディションをブログつきで開き（`past` を知らない）、`--rebuild` で過去のフォルダに空のブログを書く。また過去のフォルダへの道を断らない。戻すなら、先に取り消し（`--edition-switch-undo`）で入れ替えの前に戻してから
- **段 2 の道より前の WGE（段 3、8043c0d）に戻すとき**: 前の版は `moved_pages`・`history/`・`editions-removed/`・`switch-retired/` を読まない。根に置いた案内ページは、前の版には「WGE の書いていないファイル」なので、その道にページを公開すると 409 `path-occupied` になる（運営者が案内ページを消せば書ける）。案内ページや `retire` のある入れ替えを前の版で取り消すと、案内ページは根に残り、`retire` のファイルは根に戻らない（`switch-retired/<n>/` から手で戻す）。テーマと型は普通のファイルなので、そのまま読める。戻すなら、先にこの版で取り消してから

- **テーマとデータの型の画面（§8.5）より前の WGE（main c1adaf8）に戻すとき**: サーバーも、表もファイルの形も変えていない（道の答えも同じ）。前の版にはページ `theme.html`・`types.html` が無いので、行のリンクから開いた画面は 404 になる。戻したら、テーマと型は前段の画面か運営者のファイルで直す。この画面で保存したテーマと型は普通の `theme.json`・`types.json` なので、前の版もそのまま読む

- **年のサイトの管理の画面（§8.4）より前の WGE（main 60ba07f）に戻すとき**: 表もファイルの形も変えていない。前の版の設定の GET は `hash` を返さず、POST は `expectedHash` を読まずに（断らずに）比べないで置き換える。前の版の「年のサイト」には管理の欄が無いので、戻したら設定・外す・入れ替え・取り消しは前段の画面かコマンドラインで行う

- **写して作る（§8.2）より前の WGE（main e8d4af9）に戻すとき**: 表もファイルの形も変えていない（写したエディションのデータベースは、作ったばかりのページが並んだものと同じ形。書体は版 1 が 1 行。`site.json` も同じ形）。写して作ったエディションは、前の版でも普通の準備中のエディションとして開ける。気をつけるのは道だけ: 前の版は `copy`・`dryRun` を知らず、知らない項目を読まずに通すので、`copy` 付きの作るは**白紙から作り**（答えに `copied` が無い）、`dryRun` は `id` が無いので 422 `edition-id` になる。コマンドラインの `--copy-from` なども読まれず、白紙で作る。戻したら前段から `copy` を送らない（答えの `copied` の有無で見分けられる）。エディタの `editions.html` は前の版には無く、記事の一覧に入口も出ない

- **見せ方の画面（§8.6）より前の WGE（main aca3990）に戻すとき**: 表もファイルの形も変えていない。前の版は `WGE_VIEW_LINK` を読まず（あっても起動する）、一覧に `viewLink`・`viewOff` を出さず、ping の `edition` に `visibility` を付けない。前の版の画面「年のサイト」には見せ方の札もパネルも無いので、見せ方を変えるのは前段の画面かコマンドライン（`--edition-visibility`）。人が頼んだ変更の錠の待ちも無くなる（一覧の読み取りと重なると `busy` になりうる）
- **見せ方（§5.1・§5.2）より前の WGE（main de0d431）に戻すとき**: 前の版は表 `edition_visibility`・`stopped_pages`・`moved_pages_hidden`・`view_tickets` を読まず、`private-site/` を知らない。**既定でない見せ方を 1 つも選んでいなければ（表が無いか空なら）、そのまま戻してよい**（表もファイルも今と同じ）。選んでいるときは、**戻す前に、すべてのエディションを状態の既定の見せ方に戻す**（`--edition-visibility <id> --visibility <公開中と過去は public、準備中は noindex>`）。戻さずに前の版にすると:
  - 非公開の版は、前の版では公開の場所（準備中なら試しの場所、過去なら過去のフォルダ、公開中なら根）のものとして開かれ、次の公開・`--rebuild`・予約の公開で、**その場所に書き出される**（非公開でなくなる）。画像は `private-site/media/` にあるので、前の版の書き出しでは欠ける
  - 停止中の公開中は、根に停止中のページが残ったまま。前の版はそれを「WGE の書いていないファイル」と見るので、台帳の道は上書きできるが、`index.html`（台帳に無いとき）とブログの道のページは残る
  - 検索避けだけの公開中・過去は、前の版の次の書き直しで検索除けが外れ、`sitemap.xml`・RSS が書かれる
  - 非公開の過去の版の案内ページは `moved_pages_hidden` にあり、前の版は根に戻さない
  - 見せる道（`/_view/`）は無くなり、`WGE_VIEW_ORIGIN` は読まれない（前段の署名の無い要求として 403）
- 戻したあとで版を上げ直すと、表が残っていれば見せ方も戻る。ただし前の版が書き出したファイルは、見せ方を一度変えるまで公開の場所に残る（非公開なら、同じ「非公開」をもう一度送れば片付く。§5.1）
- **確かめのコマンド**（2026-12-07）: `php packages/server/trusted-front.php --edition-visibility-check`。既定でない見せ方のエディション（`editions`: id・状態・見せ方・状態の既定）、停止中のページの数（`stoppedPages`）、控えた案内ページの数（`stubsKeptApart`）、残っている非公開の置き場（`privateFolders`。`WGE_DATA` からの道）を JSON で出し、どれかがあれば終わりのコード 1（無ければ 0）。台帳が無ければ 0。反映キットの戻し（undo）は、前の版に戻す前にこれを流し、1 なら戻さずに止まる（主担当がキットに入れる）

## 12. 未決

- ~~ブログはエディションごとか、またいで 1 つか~~ → 2026-12-04 持ち主: またいで 1 本（§9.1）
- ~~準備中のエディションに公開できる人~~ → 2026-12-04 持ち主: 公開中と同じ人。WGE は役割を持たない（foundation.md §2）ので、前段の形では前段が、単独の形では `publish` の権限が決める
- ~~過去のエディションに検索除けを付けるか~~ → 2026-12-07 持ち主: エディションごとに見せ方を選ぶ（公開・検索避けだけ・非公開）。過去の既定は公開（§5.1）
- 停止中のページ（§5.2）の文を画面で変えられるようにするか。今は、サイトの設定（名前）から作る既定の文だけ（2026-12-07、持ち主の決定で「あとで決める」）
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（サイトの設定から作る既定の文だけ）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- 見せ方を変えている間の前段の書き込みの断りの文（今は入れ替えと同じ「入れ替えの最中です」）を分けるか
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（入れ替えと同じ文）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- 前の版に戻されたときの守り（2026-12-07、安全性のレビューの案。今回は入れず、確かめのコマンド §11 だけ）: `site.json` に目印を置いて前の版が開けないようにする案（最初の版は `site.json` が無いので効かない）と、`private-site/` に目印を置いて表と食い違えば開かない案（前の版はどちらも読まないので、前の版の中では効かない。上げ直したときの食い違いを見つけるだけ）。どちらも手間のわりに守れる範囲が狭いので見送った。戻すときは反映キットの undo が確かめのコマンドを流す
  - **推奨で決定（2026-12-12、持ち主の指示「判断系は一旦お勧めで進めよう」）：目印の守りは入れず、確かめのコマンド（§11）だけにする（今の形）**
- ~~見せる道の Cookie の取り消し（`revoke`）と残りの片付け（`sweep`）を、画面のどこから頼むか~~ → 2026-12-07 決めた（実装担当の判断。主担当のレビュー待ち）: パネル「見せ方」の「非公開のあいだ」のボタン（§8.6）
- ~~エディタの札（`ping` の `edition`）に見せ方を出すか~~ → 2026-12-07 決めた（実装担当の判断。主担当のレビュー待ち）: 見せ方が状態の既定と違うときだけ ping に `visibility` を足し、札の文を変える（§8.6）
- 準備中のページに「準備中のサイトです」の帯を出すか
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（帯は出さない）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- 単独の形で `/e/<id>` をどう通すか（ログインの画面・Cookie の範囲・`base` との関係。`Standalone.php`・`standalone-entry.php`・`router.php` を読んでから決める）。段 1 では単独の形の入口は台帳を読まない（台帳があっても、最初のエディションを今のまま配る）
  - 2026-12-09: 単独の形の 1 つのサイトは、設定・テーマ・型を画面で直せるようになった（site-settings.md。`/e/<id>` は持ち込まず、道は `/api/settings`・`/api/theme`・`/api/types`）。設定はデータのフォルダの `site.json` で、このエディションの `site.json` と同じ形と検査。テーマと型を書く部分は `EditionAdmin` から `SiteFiles` に出して両方で使う（前段の答え・ファイルは前と同じ）。単独の形に `/e/<id>` を通すときは、最初のエディションの設定をこの `site.json` にできる
  - **決めていない（2026-12-12）：推奨が書かれていない**（設計もまだ）。今の形（単独の形の入口は台帳を読まず、最初のエディションを配る）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
  - → 2026-12-15 持ち主（同日の別のセッションで聞き直して確かめた。範囲はフォルダ式・別アドレスまで全部）: 単独の形でも使えるようにする。非公開のエディションを見られるのは、この WGE にアカウントを持つ人だけ。設計は standalone-editions.md（段 1 は SQLite の根に置く形、フォルダ式・非公開は段 2、MySQL は段 3）
- 公開中でないエディションのサイトの URL が無い（`WGE_PREVIEW_URL` が無い）とき、エディタの「サイトを見る」は前段の形の既定（`../site/`）のまま。出さないようにするかは段 2 で決める
  - **決めていない（2026-12-12）：推奨が書かれていない。** 今の形（`../site/` のまま出す）のまま。持ち主に聞く（owner-calls-2026-12-12.md §3）
- **入れ替えの最中にプロセスが死んだときの、記録からの自動の戻し**（2026-12-05、持ち主の判断で今回は作らない）
  - 今: 入れ替え・取り消しは、途中の段で例外が起きれば戻す（§9）が、プロセスそのものが死ぬと（コンテナの再起動・入れ替え・電源断・組み込みサーバーのワーカーが落ちる）、止まった所から先は戻らない。コマンドラインの入れ替えも同じ
  - 実測（手元の docker、本番と同じ指定、§6）: 前段の道の入れ替えの約 0.7 秒あと（段 3＝過去のフォルダに書いている最中）にコンテナを殺して起こし直すと、台帳は元のまま（`switching: false`・`lastSwitch: null`、今の公開中のまま）、根の公開中のページも残った。残ったのは、書きかけの過去のフォルダ（`2026/`）と、準備中のエディションへ写した記事、`WGE_DATA` の SQLite の `-journal`（次に開くときに SQLite が戻す）。次の下見は `archive-taken`・`post-decision`・`post-conflict` を返し、入れ替えられない
  - 手で戻す手順（段 3 までで止まったとき）: ① 書きかけの過去のフォルダ（根の `<archivePath>/`）を消す（中身は写しだけ） ② 準備中のエディションを、入れ替えの段 1 で取ったバックアップ（`editions/<id>/backups/` の新しい `manual`）から戻す（写した記事が消える） ③ `switch-retired/<n>/` に写しがあれば根に戻す ④ 下見が `ready` になることを見てから入れ替え直す。段 4（根から今の公開中を消す）より後で止まったときは、さらに `--rebuild --edition <今の公開中>` で根に書き戻し、新しい公開中が根に書いたファイルと置いた案内ページを消す（この場合は試していない）
  - 作るなら: 入れ替えの始めに記録（段・控えた台帳・案内ページの控え・外したファイル・写した記事）を `WGE_DATA` に書き、段ごとに直す。次に起きたとき（最初の要求か `--cron`）、錠が空いているのに記録が残っていれば途中で止まったとみなし、今の失敗時の戻し（`putBack`・`putForward`）を記録から流す。`GET /api/editions` に `interrupted` を出す。コマンドラインの入れ替えも守れる。試験は各段で止めて（プロセスを殺して）戻ること

- フォルダ式（§14）で見送ったもの（2026-12-12）: 準備中の版をはじめから自分のフォルダに置く、根の `sitemap.xml` の索引と `blog/feed.xml` を残す、根の英語のトップとブログの目次の案内ページを「トップの転送先に従う」ようにする、フォルダ式の過去のページの「最新のサイトへ」の帯、単独の形でのフォルダ式（§14.10）
  - **決めていない（2026-12-12）**: 持ち主に聞く

## 13. 試験

### 見せ方の画面（2026-12-07）

- エディタ: `editions-core.test.mjs`・`edition-core.test.mjs` に 9 件（一覧の見せ方・残り・`viewLink`／`viewOff` の読み方、札と状態の 1 行、状態ごとの選択肢、変えると起きることの文、委員に見せるリンクと出せない理由、答えが届かないときの判定、断りの文、結果・片付け・締め出しの文、入れ替えの下見の知らせ、エディタの札の文）。エディタの試験は全部で 433 → 442
- `test-edition-visibility.php`（274 → 286 件。PHP 8.3.37・8.5.13）: 見せる道が有効で `WGE_VIEW_LINK` が無いとき一覧が `viewOff: link-missing`、有効で有るとき `viewLink`、同じホストで `same-host`、`WGE_VIEW_ORIGIN` が無いとき `origin-missing`、非公開も設定も無いときは何も足さない。ping の `edition` は非公開の版で `visibility`、既定の版では今までと同じ。形の違う `WGE_VIEW_LINK`（`{id}` が無い・2 つ・http(s) でない・空白）は断る。錠を半秒だけ共有で持っても、見せ方の変更は待って成り立つ
- 壊した複製 12 通り（エディタ 8: 停止中の札を「非公開」にする・リンクに id を入れない・`{id}` の無い入口を通す・戻す先で止まることを言わない・答えが届かないのを「変えた」と見る・エディタの札に停止中を出さない・手で置かれたファイルの名前を出さない・何も言わない一覧を状態の既定と読まない、PHP 4: ping にいつも `visibility`・`same-host` を言わない・`WGE_VIEW_LINK` を確かめない・錠を待たない）で、どれも落ちる
- 既存の試験はそのまま通る（PHP 8.3・8.5 の全部、Apache 116＋35、共通テストデータ）
- 手元のブラウザ（Playwright の Chromium。署名する小さな前段の後ろ。WGE は手元の docker の PHP 8.3 の組み込みサーバー、見せる道のオリジンは `localhost` の別のポートで、入口の Web サーバーの代わりに `/_view/` だけを通す小さな中継）で 30 項目を通した（錠の待ちを入れてから 5 回続けて全部通った）: 札（公開・検索避け→非公開→停止中）、同じ見せ方では押せず理由が出る、非公開にする前に起きることが出る、非公開にすると下見の場所が空になり「委員に見せる」が出る（別のタブ・前段の入口）、それを開くと切符を経て見せる道で非公開の版が見える、締め出すと開いていたタブが「開き直して」のページになる、WGE の残したファイルと手で置いたファイルが行に分けて出て「片付ける」は WGE のものだけ消す、公開中の停止は名札（id では押せない）で「公開を停止する」、根が停止中のページになり手で置いたファイルは残る、手で置いたファイルがある道へ戻すと断られてファイルの名前と「何も変えていません」が出てすぐ押し直せる、片付けてから「公開を再開する」、前段が答えを落とすと一覧を読み直して「検索避けだけにしました」、キーボードでパネルを開くと今の見せ方の選択肢にいて矢印で次を選べる、375px で横にはみ出さない、ui-audit の指摘 0（1280px・375px。小さすぎる押し領域・名前の無い操作・ラベルの無い欄・コントラスト・横はみ出し）。コンソールのエラーは、試験でわざと起こした 409（手で置いたファイル）と 502（落とした答え）だけ
  - 途中で見つけて直したもの: 断りのあとボタンが押せないままになる（送っている印を見ていた）、選択肢にキーボードの位置が来ない、箇条書きの印が行の飾りに消される、見せ方の変更が一覧の読み取りと重なると `busy` になる（錠を少し待つようにした。§5.1）
- 確かめていないこと: 実際の前段（アプリ）と Caddy を挟んだ通し、https の見せる道での `Secure` の Cookie（手元は `localhost` の http）、スクリーンリーダーでの読み上げ

### 見せ方と見せる道（2026-12-07）

- `packages/server/test-edition-visibility.php`（新しい。CI の php ジョブと `test-docker.sh` に足した。274 件（安全性のレビューの直しで 229 → 261、確かめ直しの直しで 274）。組み込みサーバーはイメージと同じく `display_errors=0`・`log_errors=1`・`zend.exception_ignore_args=1` で動かす。PHP 8.3.37・8.5.13 で通過。準備中の書き出し先は、使えれば `/dev/shm`＝別のファイルシステム）。`trusted-front.php` を組み込みサーバーで動かし、前段と同じ署名で呼び、見せる道はブラウザと同じに `Host` と Cookie を付けて呼ぶ。合成のサイト（日英・サイト＋ブログ・画像・根に手で置いたファイル）で:
  - 切符の形: `fixtures/view-ticket.json`（WGE とは別に Python で作った値）と WGE のコードの作る切符が一致し、その時刻に 1 回だけ通り、期限で断られる。`WGE_VIEW_ORIGIN` の形
  - 台帳が無いとき: 見せ方の道は API に無い道と同じ答え、コマンドラインは 1、見せる道は 404、表を作らない
  - 既定: 一覧の `visibility`（公開中 `public`・準備中 `noindex`）と `url` が前のまま。同じ見せ方を選んでも何も変わらない（根・試しの場所のすべてのファイルのバイト、表の一覧。`edition_visibility` も作らない）。知らない見せ方は 400、無い版は 404、GET は 405、見出しの無い POST は 403
  - 公開中を検索避けだけ: 全ページ・記事・ブログの目次に `noindex, nofollow`、`sitemap.xml`・`blog/feed.xml` が消え、目次に RSS のリンクが無い。運営者のファイルは残る。コマンドラインで公開に戻すと、根が 1 バイトも同じに戻る
  - 準備中を公開: 検索除けなし、`sitemap.xml`（試しの場所の URL）と RSS。検索避けだけに戻すと 1 バイトも同じ
  - 準備中を非公開: 試しの場所に WGE のものが残らない（運営者のファイルは残り、`leftBehind` に出る）、`private-site/` にページ・ブログ・画像（同じバイト）、検索除けつきで `sitemap.xml`・RSS なし、一覧の `url` が null で `viewUrl`、エディタの画像の下見が出る。非公開の間に公開したページは `private-site/` にだけ書かれる。検索避けだけに戻すと、試しの場所が 1 バイトも同じ（その間に公開したページを除く）で、`private-site/` が消え、Cookie では何も見えなくなる
  - 見せる道: 切符なしは 403（検索除けのページ）。切符で 303 と Cookie（名前・Path・HttpOnly・Secure・SameSite=Lax・Max-Age）、Cookie でページ・画像・`style.css?v=`・フォルダの 301・HEAD。POST は 405。切符の使い回し・期限切れ・先すぎる期限・別の鍵・payload の書き換え・署名の書き換え・別のエディションの切符、Cookie の書き換え・期限切れ・同じ id で作り直した版・別の名前、を断る。`..`・`%2e%2e`・隠しファイル・`//`・`.php`・リンク（ファイルとフォルダ）は 404。別の `Host` は 404、前段の署名の見出しつきは 403、非公開でない版は 404。署名の無い編集の道は今までどおり 403。切符の使用が変更の記録に残る
  - 写して作る・外す: 非公開の写し元からは非公開で作られ、画像は配られる場所に写らない。ほかの版の Cookie では開かない。外すと `private-site/` がデータと一緒に退避し、表の行も消える
  - 途中の失敗（`.test-fail-visibility-written`・`.test-fail-visibility-cleared`）: 準備中を非公開にする・公開中を止める・止めた公開中を戻す、のどれも 500 `restored: true` で、根・試しの場所・非公開の置き場・停止中のページの表が 1 バイトも元のまま
  - 入れ替え: 非公開で準備した版の入れ替えの下見が `visibility` と知らせ（2 つ）を出す。6 つの段のそれぞれで失敗させると、根・非公開の置き場・試しの場所・台帳と表が 1 バイトも元のまま（根へ写した画像も残らない）。入れ替えると公開中は公開・根に検索除けなしで書かれる。そのあと過去の版を検索避けだけにしてから取り消すと、非公開に戻り（`private-site/`、試しの場所は空）、公開中は入れ替えの前の公開（`sitemap.xml` あり）で、根は元のまま（画像を除く）
  - 過去を検索避けだけ・非公開: 過去のフォルダに検索除け・`sitemap.xml` なし、戻すと根が 1 バイトも同じ。非公開にすると過去のフォルダから WGE のものが消え（入れ替えで写した運営者のファイルは残り `leftBehind` に出る）、案内ページが根から外れて控えに移り、見せる道で見える。取り消しの下見が `edition-private` で断る。公開に戻すと、過去のフォルダと案内ページが 1 バイトも同じに戻る
  - 公開中の停止: 名札なし・id を打った確かめは 422 で何も変わらない。名札で止めると、停止中のページ（`noindex, nofollow`・スクリプトなし・英語の 1 行・サイトの名前）が根の `index.html`・台帳のページ・記事・ブログの目次に同じバイトで置かれ、`sitemap.xml`・`feed.xml`・`style.css`・根の `media/` が無くなる。運営者のファイル・過去のフォルダ・案内ページ（2027 にページの無い道のものも）は変わらない。本物は `private-site/` にあり、見せる道で見える。公開に戻すと根が停止の前と 1 バイトも同じ（ページ・記事・`sitemap.xml`・RSS・画像）で、停止中のページの行も非公開の置き場も残らない。止めてから検索避けだけに戻すと、本物のページが検索除けつきで出る。止めている間に公開したページは `private-site/` にだけ書かれ、根は変わらない
  - 停止中の公開中の入れ替え: 下見が「非公開のまま過去になる」と知らせ、停止中のページを邪魔と数えない。停止中に公開したページの道に運営者のファイルがあり、新しい公開中もそこに書くなら `path-occupied`。6 つの段のそれぞれで失敗させると、根（停止中のまま）・止めた版の `private-site/`・台帳と 4 つの表が 1 バイトも元のまま。入れ替えると、止めた版は過去で非公開のまま（根に過去のフォルダを作らない、ブログを消す）、根は新しい公開中と移した記事とその画像で、停止中のページは無い。案内ページは根に置かず控える。前の過去のフォルダとその案内ページは変わらない。取り消しは `edition-private` で断る。止めた版を公開にすると、過去のフォルダに書かれ、案内ページが根に出る。それでも取り消しは断る（入れ替えの前は停止中だったため）
  - `WGE_VIEW_ORIGIN` の無いサーバーでは、`/_view/` は署名の無い要求として今と同じ 403（答えのバイトが同じ）。一覧の `visibility` は出る。`http://` の `WGE_VIEW_ORIGIN` は断る
  - 安全性のレビューの直し（2026-12-07）:
    - 戻す先のふさがり: 非公開の準備中を戻す先（試しの場所）の台帳の道に運営者のファイル、停止中に公開したページの道に根の運営者のファイルがあると、409 `path-occupied`（`path`）で何も変わらない（非公開の置き場も根も 1 バイトも同じ）
    - 錠: 保存を書く途中で止めている間（試験の仕掛け `.test-wait-writing`）、見せ方の変更は 409 `busy`、保存は終わり、何も動かない
    - 同じ「非公開」をもう一度: それまでの Cookie は 403、新しい切符で入れる。試しの場所に残したファイルが一覧の `leftPublic` に出て、もう一度で片付き（`swept`）、運営者のファイルは残る。停止中の根の道に残ったページは、停止中のページに戻る（根が停止の形と 1 バイトも同じ）
    - 停止中からの入れ替え: 止めた版の画像のうち、移る記事が使う 1 つだけが根へ写り、ほかは非公開のまま
    - 見せる道: 切符も Cookie も無ければ、無い版と同じ答え（404・見出しも本文も同じ）、通らない Cookie は 403 のページ。どの答えにも `frame-ancestors 'none'`・COOP・CORP。切符の `c`（作った時刻）と `o`（オリジン）の違いを断る（試験の中の値と、別に作った `fixtures/view-ticket.json` で）。同じ理由の断りは 2 回来ても記録に 1 行で、残りは数える
    - `WGE_VIEW_ORIGIN` が試しの場所と同じオリジン: 見せる道は無く（前段の道として 403）、記録に理由、編集サーバーは答える。公開サイトと同じオリジンでも、コマンドラインは標準エラーに言って続ける
    - 公開中の版を開けない間（テーマを壊した）も、見せる道は答える（404）。前段の道は 503
    - 確かめのコマンド: 台帳の無いとき・既定のとき・最後に 0、非公開があるとき 1（その版と非公開の置き場を言う）
  - 確かめ直しの直し（2026-12-07）:
    - 非公開の版への頼みごと: `private` だけでは何も変わらない（Cookie はそのまま通る・片付けない）。`revoke` でそれまでの Cookie が通らなくなり、新しい切符で入れる。`revoke`・`sweep` が真偽でない・`private` 以外と一緒なら 400
    - 片付け: 試しの場所に、非公開にする前に WGE が書いたバイトのままの `index.html` と、運営者の `info/a.html` を置くと、一覧に `leftPublic: 1`・`foreign: 1`。`sweep` で WGE のものだけが消え、運営者のものは `foreign`（`{count: 1, sample: ["info/a.html"]}`）で知らされて残る。停止中の根でも、本物のページのバイトの `info/a.html` は停止中のページに戻り、運営者が書き換えた `index.html`（自分のお知らせ）は触られない
    - 戻す先: WGE が書いたバイトのままの取り残しは邪魔と数えず（上書きされる）、運営者のファイルだけが `paths` に出る
    - 見せる道の閉じた答え: 切符の道に何を付けても、でたらめの Cookie を付けても、版がある id と無い id で、状態コード・見出し（日付を除く）・本文が同じ
    - 古い形の表（`since`・`written` の無い `edition_visibility`）を読むと 500 にならず、列が足される
    - 停止中から入れ替え: 下書きにしかない画像は根へ写らない
    - 停止中に、案内ページの道へページを公開してから戻すのが失敗すると、案内ページのファイルと行が戻る（2 つの失敗の点で）
    - スキームの違う同じホスト（`http://` の試しの場所と `https://` の見せる道）でも、見せる道は無効
    - 保存を止めている間の見せ方の変更の `busy` の文が `Editions::BUSY`
- 確かめ直しの直しの壊した複製 11 通り（同じ「非公開」で片付ける・同じ「非公開」で Cookie を取り消す・ほかの物を WGE のものと見る・無い版への切符に別の答えを返す・無い版への Cookie に別の答えを返す・表の列を足さない・スキームも比べる・戻すのが失敗したときに案内ページを戻さない・WGE の取り残しを邪魔と数える・失敗の戻しで見せ方の時刻と控えを捨てる・下書きの画像も根へ写す）で、どれも落ちる（PHP 8.3。結果は下の行）
- 安全性のレビューの直しの壊した複製 15 通り（戻す先のふさがりを見ない・もう一度の非公開で片付けない・一覧に `leftPublic` を出さない・書き込みが錠を持たない・停止中の版の画像を全部根へ写す・Cookie の世代を見ない・Cookie が無いときに 403 を返す・切符のオリジンを見ない・切符の作った時刻を見ない・`frame-ancestors` を外す・CORP を外す・試しの場所と同じオリジンでも有効にする・確かめのコマンドがいつも 0・断りを毎回記録する・公開中を開いてから見せる道に振り分ける）で、どれも `test-edition-visibility.php` が落ちる（PHP 8.3）。「この回が書いたものだけ消す」は、戻す先のふさがりの確かめがあるので、試験の中では運営者のファイルが書く道に来ない（確かめの前に置かれたものは 409 で止まる）。その確かめと、確かめのあとに置かれるものとの競り合いは試していない
- 壊した複製 23 通り（切符の使い回しを通す・別のエディションの切符を通す・先すぎる期限を通す・`Host` を見ない・リンクの 2 つの守りをどちらも外す・Cookie をエディションに縛らない・前段の署名の見出しを通す・画像を先に写さない・ブログを前の場所に残す・名札の確かめを外す・停止中のページを戻さない・案内ページを外さない・非公開の置き場を使わない・検索除けを状態だけで決める・過去の既定を検索避けにする・入れ替えで準備中の見せ方を残す・非公開がかかわる取り消しを通す・入れ替えの失敗で停止中のページを戻さない・取り消しで見せ方を戻さない・非公開の写し元から公開で作る・停止中の公開中の台帳の道で根のファイルを数えない・取り消しで過去のときの見せ方を残す・停止中から入れ替えた入れ替えを取り消す）で、どれも `test-edition-visibility.php` が落ちる（PHP 8.3）。リンクの守りの片方（最後の `realpath` の確かめ）だけを外したものは、もう片方（道の段ごとの `is_link`）が止めるので落ちない（守りが 2 重であることの確かめ）
- 既定の比べ方（リポジトリの外の道具で 1 回。§13 の段 1 と同じやり方）: 見せ方を選ばない同じ筋書き（ping・一覧・画像・ヘッダー・ページ・対訳・記事・作る・準備中のページと記事・設定の読み書き・写して作るの下見と作る・外す・入れ替えの下見・入れ替え・取り消しの下見・取り消し・入れ替え直し・`--rebuild`・`--cron`）を main（de0d431）とこの版で流し、すべての答え（34。うちコマンドライン 3）・書いたファイル（根・試しの場所・データの 22。`backups/`・`editions-removed/`・`audit.jsonl`・錠のファイルは除く）・データベースのすべての表と索引の定義（35）、表の行（`svc_nonces`・`cron_runs`・`sessions`・`login_attempts` の行は除く）を、時刻をならして比べた。違いは一覧（と一覧を含む答え）の各エディションの `visibility` だけ（ほかにバックアップの id の同じ秒の `-2` が、流した速さで付いたり付かなかったりした）。PHP 8.3.37・8.5.13
- 既存の試験はそのまま通る（`test.php` 1335・`test-standalone.php` 552・`test-operations.php` 192（新しい 4 つの表も復元の仕分けに入った）・`test-forms.php` 147・`test-design.php` 86・`test-editions.php` 82・`test-switch.php` 257・`test-editions-admin.php` 210、共通テストデータ PHP 437・JS 437、エディタ 433。PHP 8.3.37・8.5.13）
- イメージ（Dockerfile。PHP 8.5 の Alpine）に `EditionVisibility.php`・`StoppedPages.php`・`PrivateView.php` が入り、`--edition-create`・`--edition-visibility … private`・`--rebuild` が終了 0。CMD が `display_errors=0`・`log_errors=1`・`zend.exception_ignore_args=1` を持ち、その指定の組み込みサーバーで、署名した ping が 200、見せる道の切符が 303 と Cookie、見せる道の答えに検索除けと COOP・CORP、署名の無い前段の道が 403。`--edition-visibility-check` が 台帳なし 0・既定 0・非公開 1
- まだのこと: 実際のブラウザでの見せる道（Cookie と転送。画面の PR で）、入口の Web サーバー（Caddy）を挟んだ確かめ、非公開の版でプラグインのスクリプトが CSP の下で動くこと、時間の測り（大きなサイトを非公開にするのにかかる時間）、錠の前に始まった公開との競り合い

### テーマとデータの型の画面（2026-12-07）

- 共有の試験データ `packages/server/fixtures/declarations.json`: 画面が持つ規則（種類 7 つ、置ける場所 13 か所の種類と数、数と長さ、英字の名前の形の例 26）と、断られる宣言 34（`key` と、画面の場所）、画面の操作 19（操作の列のあとに送る宣言）。`test.php`（部 11 に 233 件を足した。1102 → 1335 件、PHP 8.3.37・8.5.13 で通過）は、場所ごと・種類ごとに宣言を作って `Data::fromDeclaration` が通すか断るか、数の上限ちょうどと 1 つ多いもの、断られる宣言の `key`、操作の前と後の宣言が通ることを確かめる。`types-core.test.mjs` は、同じ値を持っていること、`key` から画面の場所を読めること、操作のあとの宣言が同じことを確かめる
- エディタの試験: `theme-core.test.mjs`（14。ボタンの文字の太さの候補 9 つがどれも書き出し器に通ること、欄が `schema.json` の名前と同じで日本語の名前があること、値ごとの知らせが `validateTheme` の断りと同じこと（36 欄 × 値の候補で 250 通りほど）、ほかの値と書体を残すこと、既定の値、画面の外の断り、答えの読み方、断りの欄）、`types-core.test.mjs`（69。上の共有データと、名前から作る id、選択肢がほかの選択肢と同じ文字を通るときの補足、読んだ id を変えないこと、型を消すと指す項目も消えること、読んだ名前を新しい項目に使わないこと、送るもの、答えの読み方、件への影響の分け方、ページの一覧、言語、断りの文に英字の鍵を出さないこと）、`editions-core.test.mjs`（23 → 24。`#e=` の読み方）。エディタの試験は全部で 349 → 433
- 壊した複製: エディタの 13 通り（カードの札に文字の項目を置けない・消した項目が表に残る・選択肢の打ち直しで補足が付いていかない・`key` を `.` で割る・もう一方の言語の名前から id を作らない・プラグインの型の id を使う・前から合わない件を数え直す・型を消しても指す項目が残る・テーマの値を書き出し器に聞かない・任意の空の値を残す・書体の欄を出す・`#e=` を読まない・型の名前の断りをサーバーの文のまま出す）で `types-core.test.mjs`・`theme-core.test.mjs`・`editions-core.test.mjs` が落ち、`Data.php` の 4 通り（札に文字を置けない・表の列 9・長い辺 5000・型 id 17 文字）と、試験データの 1 通り（並べる順を 6 つまで）で `test.php` が落ちる（試験データの 1 通りは `types-core.test.mjs` も落ちる）
- 手元のブラウザ（Playwright の Chromium）: 署名する小さな前段（答えを 502 にする仕掛けつき）の後ろで、合成のサイト（日英・ブログ・型 2 つと件 4 つ・有効なプラグインの型 1 つ・ブログだけのエディション）で。最後のコミットで、作り直したサーバーに 2 回通した（1 回目: テーマ 1280px・公開中の型 1280px・準備中の型 375px・入れ替えのあと 1280px、2 回目: テーマ 375px・公開中の型 375px・準備中の型 1280px）
  - 「年のサイト」の行のパネル（DOM の小物を `admin-dom.mjs` へ移したもの）: 設定を直して保存すると一覧の上に知らせ、「外す」は名前を打ち終えるまで押せず、「やめる」で閉じる
  - テーマ: 一覧の行から開く（`theme.html#e=<id>` に着く）。準備中のものは「今は既定のテーマです」。主な色を打つと四角の色が変わり、余白に `1 rem` と打って離れると欄の下に赤字、保存を押すとその欄へ移る。直すと赤字が消える。飾りを選んで保存。公開中のものは公開したページ 5 件を書き直したと出る。ほかの人の保存のあとは `theme-changed` と「読み直す」、読み直すとほかの人の値。答えが届かないとき（前段が 502、サーバーでは保存済み）は「保存しました（読み直して確かめました）」。手で書いた知らない鍵のあるテーマ（そのエディションは開けない）を、一覧のフォルダから `#e=` で開き、欄の上に断りが出て保存しない。過去のものは欄を押せず、保存のボタンが無い
  - データの型（公開中・日英）: 一覧の行から開く（`types.html#e=<id>`）。型を足すと名前の欄に移り、日本語の名前では仮の id のまま、英語の名前で `sponsors`、「変える」で打った `sponsor` になる。項目を足して画像にし、英語の名前で `logo`、長い辺 600。カードの写真・ロゴの絵と行き先・ほかのアドレスに `/Sponsors`（`sponsors.html` になり、まだ無いページだと出る）。タイムテーブルでリンク（時刻を企画へ）と並べる順。出展の選択肢を打ち直すと補足と英語が付いていき、件 1 つが合わなくなると出る。保存を押すとその件の名前を見せて聞き、「それでも保存する」で保存（公開したページ 5 件）。サーバーの宣言が送ったとおり。読み直すと新しい型の id は変えられない。ほかの人の保存のあとは `types-changed` と「読み直す」。答えが届かないときは読み直して確かめる
  - データの型（準備中）: プラグインの型が並ぶ。プラグインの型と同じ名前（Stall）の id は `stall2`。選択肢を足す・消す・上へ（キーボードの位置が残る）、項目の上へ、並べる順・カードの札。出展から新しい型を指す項目を作ってその型を消すと、指す項目も消えて知らせが出る。型の並びはキーボード（Tab・Enter）で選べる。ほかの型の欄の誤りは、ボタンの下の行の「その型を開く」でその型を開き、その欄に移る。保存を押したときも同じ。「直す前に戻す」。開いたまま `#e=` を変えると、そのエディションの型で開き直す。ブログだけのエディションは「データの型はありません」
  - 入れ替えのあと、過去のものは読むだけ（行にリンクが出ず、ページを開いても欄を押せない）
  - 375px で横にはみ出さない。ui-audit の指摘 0（1280px・375px）。コンソールのエラーは、試験でわざと起こした 409・422・502・503 の読み込みの失敗だけ

### 年のサイトの管理の画面（2026-12-06）

- `packages/server/test-editions-admin.php`（201 件 → 210 件。PHP 8.3.37・8.5.13 で通過）: 設定の GET の `hash` が `site.json` の SHA-256（最初のエディションは null、読めない `site.json` でもそのバイトの SHA-256）。違う `expectedHash` は 409 `settings-changed`（今の `hash` つき、何も書かない）、形の違うものは 400。読んだ `hash` なら書けて、答えの `hash` が次の GET と同じ。その前に読んだ `hash` は断られる。`expectedHash` が無ければ前のとおり書ける
- エディタ: `editions-core.test.mjs`（7 → 23。届かなかった答えの見分け・一覧の読み直し・入れ替え／取り消し／作る／外すの「終わったか」・時刻・断りの文・設定の読み方と検査と本文と断りの欄・フォルダの名前と打った道・下見の読み方・ファイルの行・選ぶ記事・本文・問題の文・残っているもの・入れ替えと取り消しの結果の文）。エディタの試験は全部で 333 → 349
- 壊した複製: エディタの判定 8 通り（502 を届かなかったと見ない・前からある入れ替えを終わったと見る・サイトの名前を空にできる・本文を並べない・フォルダの中の道に行を作る・断りの答えで取り消しを押せる・設定の本文に hash を付けない・media で始まるフォルダの名前を通す）で `editions-core.test.mjs` が落ち、サーバー 2 通り（比べない・GET が hash を返さない）で `test-editions-admin.php` が落ちる
- 手元のブラウザ（Playwright の Chromium、1280px と 375px）: 署名する小さな前段（前段の 502 を返す仕掛けつき）の後ろで、合成のサイト（日英・ブログ・根に手で置いた `check.html`・`docs/`・`img/`）で、作る→設定→下見→入れ替え→取り消し→外す、を通した
  - 設定: 最初のエディションは読むだけ。打った値の断り（アイコン）が欄の下に出て、その欄に移る。保存すると一覧の上に結果が出る。ほかの人の保存のあとの保存は `settings-changed` と「読み直す」。直しかけのまま別のパネルを開くと聞く
  - 入れ替え: 開くと下見が出る（記事の選び残し・ファイルとフォルダ・記事・残っているもの・案内ページ）。選ぶたびに下見し直し、問題が消えると「入れ替えられます」。名札を打つまで押せず、違う名札でも押せない。入れ替えると結果（移した記事・残した記事・写したもの・根から外したもの・案内ページ）が出て、一覧と直前の入れ替えが新しくなる。フォルダの名前に `blog` を打つと、送らずに欄の下で断る
  - 取り消し: 下見（戻る記事・残る記事・案内ページ・根に戻すもの）のあと取り消せる
  - 答えが届かないとき（前段が 502 を返す）: 入れ替え（サーバーでは終わっている）は「終わった」、取り消し（サーバーに届いていない）は「行われていない」、設定（終わっている）は「保存した」、外す（届いていない）は「外れていない」、作る（終わっている）は「作った」と出る
  - 外す: 名前を打つまで・違う名前では押せない。外すと退避先が出る。今開いているエディションを外すと、アドレスが公開中のものの画面に変わり、読み直しても開ける
  - 入れ替えの最中（一覧の `switching` を true にした答え）: 一覧の上に出て、入れ替える・外す・作るが押せず、終わると次の読み直しで戻る
  - キーボード: 記事の選択を矢印で変えると、下見し直したあとも、その選択肢にキーボードの位置が残る
  - `manage` を通さない前段: 一覧とリンクだけで、ボタン・書体・作るの欄が出ない
  - 答えをブラウザで差し替えて（サーバーが自分では返さない形）: 根のものが多い（`rootOtherTruncated`）ときの道を打つ欄（断り・足す・並びから除く。下見の本文の `copy` に入り、抜ける）。入れ替えの 409 `not-ready`（答えの下見を出し直し、押せなくなる）。500 `switch-failed`・`undo-failed`（`recovered` の true と false で文が分かれ、`errors` が出る）。送っている間は、行のボタンと「やめる」が押せない。入れ替えの最中の読み直しで、打っている設定の値・キーボードの位置・カーソルが残る
  - 375px で横にはみ出さない（一覧・入れ替えのパネル・設定）。ui-audit の指摘 0（1280px・375px）。コンソールのエラーは、試験でわざと起こした 409・502・403 の読み込みの失敗だけ

### 写して作る（2026-12-05 夜）

- `packages/server/test-editions-admin.php` に足したもの（129 件 → 201 件。PHP 8.3.37・8.5.13 で通過。準備中の書き出し先は、使えれば `/dev/shm`＝別のファイルシステム）。写し元は、日英・ブログつき・テーマ・型 2 つと有効なプラグインの型・公開した書体・画像 3 つ（ページ用・件用・どこにも使わないもの）・公開したあと書きかけたページ・下書きだけのページ・対訳・削除したページ・元を削除した対訳・ヘッダーとフッターと英語のヘッダー・記事・3 つの型の件（1 つは削除）・予約・公開の依頼を持つ合成のサイト
  - 下見: 既定（ページ 5・対訳 1・部分 3・記事 1 は写さない・型ごとの件の数・画像 1・見た目のファイル・書体・有効にし直すプラグイン・元を削除した対訳を飛ばす・リンク 0）。件の型を選ぶと件の画像も数え、写さない件を指す ref を `links` に出す。部分だけのとき、ヘッダーのリンク 4 つを数える。下見は何も変えない（写し元の行とファイル・台帳）
  - 断り: 知らない項目・真偽でない値・`from` が無い・無い写し元（404）・見た目なしの件・無い型・並びでない `entries`・`filesFrom` と一緒・ブログなしや 1 言語への種類の変更・`copy` の無い `dryRun`・真偽でない `dryRun`（400）。種類の同じ `site` の上書きは通り、設定は写し元から始まる
  - 作る: 答えの `copied`。写し元は行もファイルも 1 バイトも変わらず、公開中のサイトも同じ。写したページはすべて下書き・同じアドレス・対訳は元つき、部分 3 つ、件は選んだ型だけ（削除した件・選ばない型の件・記事・削除したページ・元を削除した対訳は無い）。公開したあと書きかけたページは公開中の版が下書きになり、下書きだけのページは下書き。版・削除したもの・予約・依頼・書き出しの台帳は無い。見た目のファイルは同じバイト、プラグインは有効でない、書体は公開中の版 1。書き出し先には使う画像 2 つだけ（使わない画像は写さない）、エディタがその画像を出す
  - 写したものを全部公開すると、5 つのページのすべてのリンクが新しいエディションのフォルダの中のファイルに届き、一覧に件が出て、テーマが効く。プラグインを有効にし直すと、その型の件が一覧に出る
  - 部分だけ（見た目・書体なし）: ページ 0・部分 3・見た目も書体も無い・`links` 4。ページだけ（見た目なし）: 一覧のあるページを公開でき、一覧は空
  - 途中の失敗（`WGE_TEST_ADMIN` の `.test-fail-copy`＝画像を写したあと）: 500 `storage`、`editions/<id>/` も書き出し先も無く、台帳は同じ。前からあった書き出し先のフォルダは、前からのファイルだけが残る。写し元は同じ
  - 同時に 2 つ: 前段の写しを作るの錠の中で止めている間、外すは 409 `busy`、コマンドラインの写しは待ち、放すと両方できる（それぞれ頼んだとおり）
- `packages/server/test-editions.php` に足したもの（73 件 → 82 件）: 台帳の無いうちのコマンドラインの下見（今のサイトを `--first` の id で写し元にする。台帳もフォルダも作らず、サイトも変えない）、最初のエディション（`WGE_DATA` そのもの）を写し元にしたコマンドラインの作る（最初のエディションの行と公開中のサイトが変わらない、ページは下書き、記事は写さない、公開するとすべてのリンクが届く）
- エディタ: `editions-core.test.mjs`（根の道・一覧の読み方・状態の文・名札と id の確かめ・作り方ごとの本文・下見の文・断りの文と欄）
- 壊した複製 17 通り（公開中の版でなく下書きを写す・削除したページも写す・記事も写す・選ばない型の件も写す・画像を写さない・失敗で書き出し先を残す・前からあったフォルダに写した画像を残す・`editions/<id>/` を残す・共有の錠を取らない・種類の違いを通す・元の無い対訳を飛ばさない・書体を下書きで写す・下見で作ってしまう・設定を公開中から始める・題名とアドレスを写さない・見た目なしの件を通す・写したページへのリンクも数える）で、PHP の試験がどれも落ちることを確かめた（PHP 8.3）。エディタの判定も 4 通り（根を欲張って取る・見た目なしで件を送る・大文字の id を通す・下見で名札を送る）で `editions-core.test.mjs` が落ちる
- 手元のブラウザ（Playwright の Chromium、1280px と 375px）: 署名する小さな前段の後ろで確かめた（§13 の段 1 と同じやり方）。記事の一覧に入口が出る（`manage` を通さない前段では出ない）。画面の一覧・下見の文・型の選択・見た目を切ったときの断り・空の欄の断り・キーボードでの作る・同じ id の断り・見た目だけ・白紙から、作ったエディションのページが下書きで並ぶこと。375px で横にはみ出さない。コンソールのエラー 0 件。`editions*.mjs`・`editions.html` を通さない前段でも、記事の一覧はそのまま開き、入口だけが出ない（コンソールには通さなかったファイルの 404 が 1 件）
- イメージ（Dockerfile。PHP 8.3 の Alpine）に `EditionCopy.php` が入り、`--edition-create … --first … --copy-from … --dry-run` と写して作るが終了 0

### 段 2 の道（2026-12-05）

- `packages/server/test-editions-admin.php`（CI の php ジョブに足した。114 件。PHP 8.3.37・8.5.12 で通過）: `trusted-front.php` を組み込みサーバーで動かし、前段と同じ署名で呼ぶ。準備中の書き出し先 `WGE_PREVIEW_DIR` は、使えれば `/dev/shm`（`WGE_DATA` と別のファイルシステム）に置き、外すの「写してから消す」分岐を通す
  - 台帳が無いとき、新しい道はすべて API に無い道と同じ答え
  - 一覧: `switching`・`lastSwitch`・`switchedAt`。外すの錠を持つ間は `switching` が true
  - 設定: 最初のエディションは環境変数の値で `fromEnvironment`、置き換えは 409 `edition-first-settings`。誤りの値・知らない項目・文字列でない値・種類の入れ替わりを 422 `site-settings` と `key` で断り、何も書かない。置き換えると `site.json` が変わり、公開したページが新しい名前で書き直される
  - テーマ: GET（ファイルが無いとき・あるとき・既定）、検査の断り（`key`）、`font.stylesheet` の足し・変え・外しの断りと、同じ値・null のときの通り、`theme-changed`、書いたバイトの SHA-256 と GET の一致、`{}` がオブジェクトのまま、`history/` に前の版（新しい 20 個）、`style.css` の書き直し、null で既定に戻ること
  - 型: サイトでないエディションの 409 `not-a-site`、検査の断り、有効なプラグインの型と同じ id の断り、`pluginTypes`、`dryRun` の `affected`（`removed`・`invalid` の件数と id。削除した件は数えない）と何も変えないこと、書いたあとの一覧の書き直し、`types-changed`、履歴
  - 手で壊したファイル: 読めない `theme.json`（配らない・GET は `problem`・テーマを置くと直って配る）、形の違う `types.json`（プラグインのあるエディションで GET が `problem` と有効なプラグインの型を返す・型を置くと直る）、ほかのファイルが壊れている間に置いたテーマは書いたまま `rewrote: 0` と `unserved`、読めない `site.json`（GET が `problem`・置き換えで直る）
  - ブログ名を空から付ける: 道の無いページが無いサイトには付けられ、あるサイトは 422
  - 過去のエディション: 設定・テーマ・型の書き込みは 409 `edition-past`
  - 外す: 無い id・最初・過去・`confirm` の違いの断り、退避先の `data/` と `site/`（別のファイルシステムから写して消す）、台帳と一覧から消えること、`/e/<id>` が 404 になること
  - 錠: 排他で持たれている間、新しい道は `busy`（番人の `edition-switching` ではない）。共有で持たれている間は、テーマの書き込みも編集者の保存も通り、入れ替えは `busy`
- `packages/server/test-switch.php` に足したもの（段 3 の流れの中で。178 件 → 253 件。PHP 8.3.37・8.5.12 で通過）。段 3 の試験のうち「入れ替えたあと、最初のエディションのページ `info/a.html` が根に無い」の 1 件は、案内ページが置かれることを確かめる形に直した（`stubs` の既定が true なので、入れ替えが根に書くファイルが段 3 と変わる）
  - 案内ページ: 置かれる道と置かれない道、中身（noindex・canonical・相対の道・スクリプトなし・名札）、`en/index.html` の英語の 1 行と `../2026-thanks/en/` を指すこと、サイトマップに出ないこと、`--rebuild` が触らないこと、取り消しで消えること、失敗した入れ替え・取り消しのすべての段で根が 1 バイトも変わらないこと（**前の入れ替えの案内ページが根にある 2 回目・3 回目の入れ替えでも**）、次の入れ替えで残ること、新しい公開中が同じ道に書くと上書きされて行が消え、取り消すと戻ること、下見の `path-occupied` に数えないこと、書き換えた案内ページは WGE のものでなくなること、公開中のページの公開で上書きされ行が消えること
  - `rootOther`: 根の手で置いたもの（ページが指すフォルダ `img`・`map` は `referenced: true`、どのページも指さない `logo-check.html` は false）、台帳のページを含むフォルダの中の手で置いたファイル（`en/old.html`）、出さないもの（台帳のファイル・`.htaccess`・`media/`・`blog/`・`_wge/`・過去のフォルダ・案内ページとそれだけのフォルダの中）、200 件の上限と `rootOtherTruncated`
  - `retire`: 下見の 422 `retire-path`（台帳のファイル・無い道・`media/`・案内ページ）、`retire` で空く道を `path-occupied` に数えないこと、根から消えて過去のフォルダと `switch-retired/<n>/` に元のバイトがあること、案内ページが置かれること、取り消しで元のバイトが根に戻ること
  - 一覧の `lastSwitch`・`switchedAt`
  - 接続が切れたとき: 前段の道の入れ替えを送ってすぐ接続を切り、一覧を読み直すと終わっていること。PHP は出力するまで切断に気づかないので、この試験は `ignore_user_abort` の有無を見分けない（「切っても最後まで流れる」ことだけを見る）
- CI の php ジョブは OPcache の JIT を切って流す（2026-12-05）。setup-php は JIT を入れ（`opcache.jit=1235`・`opcache.jit_buffer_size=256M`）、OPcache は `opcache.enable_cli` に関わらず組み込みサーバーで動く。JIT つきの PHP 8.3 では、組み込みサーバーが前段の道の入れ替え・取り消しの最中に時々 SIGSEGV（シグナル 11）で落ちた（落ちた時点のプロセスの終わり方を試験が出す: `signaled: true`・`termsig: 11`）。CI の 8.3 で JIT ありは 7 回中 2 回落ち（main でも 2 回）、JIT なしは 12 回とも通過。手元の公式イメージ（Debian、本番の php.ini）でも JIT ありは 9 回中 1 回落ち、JIT なしは 15 回とも通過。本番と同じ PHP 8.3.37 の Alpine で作ったイメージでも、JIT なしは 15 回とも通過し、JIT ありにすると 2 回目で同じ形で落ちた（そのイメージの組み込みサーバーの中では `opcache_get_status()['jit']['enabled']` が false）。イメージは JIT なし（PHP の既定）なので、試験もそれに合わせた。JIT のある PHP の組み込みサーバーで前段の形を動かさないこと
- 点検の指摘の直し（2026-12-05）の試験（`test-editions-admin.php` 129 件・`test-switch.php` 257 件）。順番を試験で決めるため、試験のときだけ `WGE_TEST_ADMIN=1` で、`WGE_DATA/.test-wait-<lock|write|create>` がある間その点で待ち、`.test-fail-rebuild` があれば書き直しで失敗する（本番では効かない）。試験のサーバーはワーカー 2 つ
  - その点に着いた要求は、待つファイルに 1 行足す（ファイルが無ければ作らない）。試験は、決め打ちの時間ではなくその行を待ってから先に進む（2026-12-10）。錠で待つ 2 本目の要求はその点まで来ないので、その待ちだけは時間で決める
  - 古い行: 公開中のテーマの保存を錠の前で止め、その間に入れ替えを流すと 409 `edition-past`（根は新しい公開中のまま）。公開中になった版の設定の保存を止め、その間に取り消すと 409 `busy`（何も書かない）
  - 同時の 2 つ: 同じハッシュの 2 つのテーマの保存の、先のほうを書く手前で止めると、後のほうは待ってから 409 `theme-changed`
  - 書き直しの失敗: 500 `storage`・`restored: true`、テーマは前のバイト、ページも前のテーマで書き直し
  - 作るの競合: 前段の作るを止めている間に、コマンドラインで同じ id を作ると、後のほうが 409 `edition-exists`、先のほうのフォルダはそのまま
  - 読めない `site.json`: 台帳と `blog/` から種類を見て、名前・ブログ名を空にする置き換えを断る
  - リンク: 根の外を指すリンク（とそれを通る道）の `retire`・`copy`・2 段の `archivePath` を断り、外のファイルは変わらない
  - `WGE_PREVIEW_DIR` が `WGE_SITE_DIR` かその中: `--rebuild` が 1 で終わる
  - 外した複製 7 通り（読み直しをしない・エディションの錠を持たない・書き直しの失敗を受けない・作るの錠を持たない・読めない `site.json` で種類を見ない・`WGE_PREVIEW_DIR` を確かめない・リンクを見ない）で、どれも試験が落ちる
- 壊した複製 11 通りで、試験が落ちることを確かめた: 失敗した入れ替えで前の案内ページを戻さない・失敗した取り消しで案内ページを戻さない・取り消しで上書きした前の案内ページを戻さない・`mayWrite` が案内ページの上に書かない・下見が案内ページを `path-occupied` に数える・取り消しで `retire` を戻さない・`font.stylesheet` の断りを外す・プラグインの型とのぶつかりを通す・型の道で今の `types.json` を先に検査しない（形の違うファイルで 500 になっていた。直した）・ブログ名を付けるときに道の無いページを見ない・`rootOther` が台帳のページを含むフォルダの中を見ない
- イメージ（Dockerfile。PHP 8.5 で作った）に `EditionAdmin.php`・`MovedPages.php` が入り、`--rebuild`・`--edition-create`・`--edition-switch --dry-run` が終了 0

### 段 3（2026-12-05）

- `packages/server/test-switch.php`（CI の php ジョブ、178 件。PHP 8.3.37・8.5.12 で通過）: 日英・サイト＋ブログ・一覧のデータの型・メニューのプラグイン・台帳の外のファイル（アイコン・共有の画像・地図）のある合成のサイトで、最初のエディション → お礼版（最初のものを `2026/` に）→ 取り消し → 前段の道で入れ替え直し → 来年のエディション（お礼版を `2026-thanks/` に）→ 取り消し、を流す。段ごとに次を見る
  - 台帳が無いとき、入れ替えの道は API に無い道と同じ答えで、何も書かない
  - 下見: 足りない指定・使えない・ある名前・台帳のファイルや外の道の `copy`・記事の指定の抜けと重なりと ID のぶつかり・根の手で置いたファイルを、それぞれ断る。`outside` にアイコン・共有の画像・地図が出て、ブログと手で置いたページは出ない。下見は何も変えない
  - 入れ替えの最中: 書き込みは 409、2 つ目の入れ替えは `busy`、cron は何もしない
  - 6 つの段（`posts`・`archive`・`root`・`live`・`preview`・`ledger`）のそれぞれで失敗させ、`recovered` が true・根が 1 バイトも変わらない（足した画像を除く）・過去のフォルダが無い・準備中の書き出し先が元のまま・台帳と記事が元のまま
  - 入れ替えたあと: 台帳・根の中身（お礼版のページ・移した記事と残した記事・消した記事は出ない・手で置いたファイルはそのまま・サイトマップと RSS は公開中のもの）・`2026/` の中身（ページ・画像・写したもの・プラグインのスクリプトと CSP・一覧・ブログなし・ブログへのリンクは根へ・canonical と共有の画像は `2026/`）。根と `2026/` のすべてのページのすべてのリンクが、サイトのファイルに届く。準備中の書き出し先に HTML が残らない。過去への書き込みは 409、公開中のページを過去のフォルダの道に作る・移すのは 409 `path-reserved`。`--rebuild` が全部を同じバイトに書き、`--cron` は過去に触らない
  - 取り消し: 下見（戻る記事・残る記事。入れ替えのあとに書いた記事も戻る）、5 つの段のそれぞれで失敗させて入れ替えたあとの形に戻ること、取り消したあと根が最初のエディションに 1 バイトも違わない（ブログ・サイトマップ・画像を除く）・`2026/` が消える・お礼版が準備中の書き出し先に戻る（検索除けつき）・記事が戻る・2 回目は 409
  - 過去が 2 つ: `2026-thanks/` の中から `2026/` とブログへのリンクが根へ向き、すべて届く。来年のエディションが全部の記事を持つ。`--rebuild` が同じバイトを書く。取り消すとお礼版が公開中に戻り、`2026/` は残る
- 既存の試験（`test.php`・`test-standalone.php`・`test-operations.php`・`test-forms.php`・`test-design.php`・`test-editions.php`）はそのまま通る（表の仕分けの試験に `edition_switches` が入る）

### 段 1

- `packages/server/test-editions.php`（CI の php ジョブ、73 件）: `trusted-front.php` を PHP の組み込みサーバーで動かし、前段と同じ署名で呼ぶ。コマンドラインも運営者と同じに流す。下の箇条をすべて見る。PHP 8.3.37・8.5.13 で通過
- 共通テストデータ（JS・PHP）: `head.robots` の 3 件（最初に書く・`url` が無くても書く・`noindex` 以外は誤り）
- エディタ: `edition-core.test.mjs`（ping の読み方・札の文・`/e/<id>` への移り先）
- 台帳が無いときの比べ方（リポジトリの外の道具で 1 回）: 素・ブログだけ・サイト・サイト＋ブログ＋日英＋一覧のデータの型の 4 つの形で、同じ筋書き（ping・`/api/editions`・`/e/2027/…`・画像・ページ・共通の部分・記事・非公開に戻す・対訳・件・一覧・版・削除の一覧、そのあと `--rebuild` と `--cron`）を main（52332a3）とこの版で流し、95 の答え・書いたファイル 29（`--rebuild` の前後）・コマンドラインの出力・データベースのすべての表と行（時刻だけ "T" にならす）を比べた。違いは `POST /api/editions` に見出しの無い要求を送ったときの 404 → 403 だけ（§2）。PHP 8.3.37・8.5.13
- 手元のブラウザ（Chromium）: 署名する小さな前段の後ろで、台帳が無いときは札が出ず道も変わらないこと、作ったあとは `/site-editor/editor/posts.html` と `index.html#p=top` が `/site-editor/e/2026/editor/…` へ移って「2026 年のサイト（公開中）」の札が出ること、`/e/2027/editor/` の一覧とエディタが 2027 のページを開き準備中の札が出ること、コンソールのエラーが 0 件であること

書いた当初の箇条:

- 台帳が無いとき、答え・書き出すファイル・表が前と 1 バイトも違わない（素・ブログだけ・サイト・サイト＋ブログの 4 つの形と、対訳・一覧のデータの件）
- 準備中のエディションに公開したページ・画像・共通の部分・ブログが、準備中の書き出し先にだけ書かれ、公開中の書き出し先が 1 バイトも変わらない
- 準備中のページに `noindex` があり、`sitemap.xml` と RSS が無い
- `/e/<id>` の道が、そのエディションのデータベースだけを読み書きする。無い id は 404。過去のエディションへの書き込みは 409
- 署名が `/e/<id>` を含めて検証される（付け替えた道は 403）
- `--cron` と `--rebuild` が全部のエディションを回り、1 つの設定の誤りがほかを止めない

## 14. フォルダ式：どの年もフォルダに置き、サイトのトップから転送する（2026-12-12）

- 状態: 段 A（フォルダ式・トップの転送・フォルダへ移す・フォルダ式の切り替え・画面）を実装（2026-12-13、ブランチ `feat/edition-folders-20261212`。試験 `test-edition-folders.php`）。前段（ポータル）が `POST /api/editions/folders`・`POST /api/editions/top` を中継するまで、前段の形では画面の操作が 403 になる（workflow.md §5）。段 B（年ごとの別アドレス `2026.hoge.com`）は §14.11 のとおり実装（2026-12-13、ブランチ `feat/edition-hosts-20261213`。試験 `test-edition-hosts.php`）
- 依頼（利用者、2026-12-12）: 「毎年違うページを使うイベントなど向けに、現行の物とは別バージョンの HP を作れるように。`hoge.com/2026/~`・`hoge.com/2025/~` または `2026.hoge.com/~`・`2025.hoge.com/~` を両方管理できるようにして、`hoge.com` にアクセスが来たときは自動的に設定されたものに飛ぶ」
- 今の形（§5・§9。以下「根に置く形」）との違い: 根に置く形では、公開中のエディションがサイトの根そのもので、過去になると `2026/` へ移る（URL が変わる）。フォルダ式では、どのエディションも自分のフォルダ（`2026/`）に置き、切り替えても URL が変わらない。サイトのトップ（根の `index.html`）は、どのエディションのページでもなく、選んだエディションへ転送する 1 枚になる
- 設計の反証（2026-12-12、3 観点・約 30 件）を受けて、最初の案（フォルダ式へは切り替えでだけ入る・過去は読むだけ・転送先は公開中に固定・記事の判断なし）を組み直した。指摘のうち入れたものは各節に、入れなかったものは §14.10 に書く

### 14.1 持ち主の判断（推奨で決定。2026-12-12、持ち主の指示「判断系は一旦お勧めで進めよう」）

1. **対象は前段の形だけ。** エディションがあるのは前段の形だけで、単独の形の `/e/<id>` は §12 の未決（設計もまだ）のまま。単独の形でのフォルダ式は、§12 が決まってからの別の仕事にする
2. **フォルダ式に入るのは「フォルダへ移す」操作**（§14.4）。今の公開中を、その場で `<フォルダ>/` に移し、トップに転送の 1 枚を置く。次の年の版ができるのを待たずに `hoge.com` → `hoge.com/2026/` にできる
3. **フォルダ式のエディションは、過去になっても編集できる。** URL が動かず、書き出しは公開中と同じなので、読むだけにする理由が無い。イベント後の報告・誤記の直し・削除の依頼に応えられる（「両方管理できる」）。予約の公開・毎日のバックアップも回す
4. **トップの転送先は選べる。** 既定は公開中（切り替えで新しい公開中に付け替える）。公開範囲が「公開」か「検索エンジンに表示しない」のフォルダ式のエディションなら、過去でも選べる（例: 切り替えのあとも当面は前の年の結果報告へ向ける）
5. **ブログはエディションごと（フォルダ式のときだけ）。** 自分のフォルダの `blog/` に書き、過去になっても書く。切り替えで記事を移さない（§9.1 の「またいで 1 本」は根に置く形の決まりのまま）。根に 1 本だと、フォルダのページとブログのページの間のリンクを双方向に直す仕組みが要り、段 B（別アドレス）ではブログに届かなくなるため
6. **根の転送は WGE が置く 1 枚**（meta refresh）。配るウェブサーバーの転送設定には頼らない（§9.2 と同じ考え）。ウェブサーバーで転送したい運営者向けの 302 の例を §14.8 に書く
7. **フォルダ式から根に置く形へ戻す操作は作らない。** 戻すのは、直前の操作が「フォルダへ移す」のときの取り消しだけ
8. **非公開との組み合わせ**: フォルダ式のエディションは（転送先も含めて）非公開にでき、自分のフォルダ ⇔ `private-site/` を、今の過去のエディションと同じ扱いで移る。非公開で準備した版も、フォルダ式の切り替えで公開できる（§9.3 と同じく、切り替えで公開になる）。**トップの転送先を非公開にすると、トップの 1 枚は転送をやめて停止中の文（§5.2 の停止中のページと同じ中身）に替わる**（エディションが 1 つだけのときもサイトを止められるように。§5.2 の緊急停止の代わり）。公開範囲を戻すと転送に戻る

### 14.2 持ち方

- **サーバー全体の表 `edition_folders`**（`WGE_DATA/wge.sqlite`）: `id TEXT PRIMARY KEY`・`folder TEXT NOT NULL UNIQUE`・`since INTEGER NOT NULL`（ミリ秒）。フォルダ式のエディションにだけ行がある。台帳 `editions` の列にしないのは、見せ方（§5.1）と同じく前の版に戻しても表の形が変わらないようにするため
  - 表は最初の「フォルダへ移す」で作る。**フォルダ式を使わなければ、データベース・答え・書き出すファイルは今と 1 バイトも変わらない**
  - 公開中の行に `edition_folders` の行があれば「フォルダ式」。無ければ根に置く形（今のまま）
  - 過去のフォルダ式のエディションは、台帳の `archive_path` も同じフォルダにする（`archiveFirsts`・`reserved` がそのまま効く）。公開中は今のとおり `archive_path` が NULL
- **サーバー全体の表 `top_page`**: `path TEXT PRIMARY KEY`（いつも `index.html`）・`id TEXT NOT NULL`（転送先のエディション）・`sha256 TEXT NOT NULL`。根に置いた転送の 1 枚。`stopped_pages`・`moved_pages` と同じく、**記録のままのもの（SHA-256 が同じ）だけが WGE のもの**。どのエディションの台帳にも入れない（`--rebuild` は触らない）
- どちらの表も `Backups::KEPT`（サーバー全体の表。エディションの復元で戻さない）に入れる
- **行の上書き**: エディションの行の配列に `folder` の鍵（文字列か null）があれば、表より先にそれを見る（`visibility_set` と同じ形）。操作の途中で「フォルダ式として開く／根に置く形として開く」を、表を書く前に決めるため（表は台帳と同じ最後のトランザクションで書く）。`Editions::find`・`all` は表を読んで `folder` を入れて返す
- **フォルダ名**: `^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$`（英小文字・数字・ハイフン、1 つの名前、端にハイフンなし）。`xn--` で始まるもの、`media`・`blog`（`Editions::ARCHIVE_RESERVED`）は使えない（`_wge`・`_view` は形で通らない）。既定はエディションの id。次のどれかと同じなら使えない（`folder-taken`）:
  - ほかのエディションのフォルダ・過去のフォルダの最初の名前
  - サイトの根にある物（ファイル・フォルダ・リンク。中身を問わない）。ただし「フォルダへ移す」で今の公開中が書いた物（台帳のファイル）を除く例外は**作らない**（今の公開中の最初のフォルダ `info`・`en` などと重ねない）
  - 根の案内ページ（`moved_pages`・`moved_pages_hidden`）の道の最初の名前
  - ページを書き直すエディション（今の公開中・フォルダ式の過去・準備中）の台帳の道の最初の名前（`by: "page"`。「フォルダへ移す」では公開中自身も。レビューで足した。§14.14）

### 14.3 書き出し先と URL

| | 書き出し先 | URL | ブログ | 根へ向かうリンク（`withOuter`） | 書き込み |
|---|---|---|---|---|---|
| フォルダ式（公開中・過去とも） | `WGE_SITE_DIR/<folder>/` | `WGE_SITE_URL` ＋ `<folder>/` | 自分のフォルダの `blog/` | 深さ 1、根を指すのはほかのエディションのフォルダ・過去のフォルダの最初の名前（`blog` は入れない） | できる |
| 準備中 | 今のまま | 今のまま | 今のまま | 今のまま | 今のまま |
| 根に置く形の過去（フォルダへ移す前に過去になったもの） | 今のまま | 今のまま | 今のまま（書かない） | 今のまま（`blog` は根。根の `blog/` は §14.4 の案内ページが受ける） | 今のまま（読むだけ） |
| 非公開のフォルダ式 | 自分のデータの `private-site/`（今の非公開と同じ） | 見せる道 | 同じ | 同じ | できる |

- `Editions::siteDirOf`・`siteUrlOf`: フォルダ式の行（非公開でないもの）は上の表のとおり。`state` には依らない
- `trusted-front.php` の `$openEdition`: フォルダ式のエディションは、状態にかかわらず `outer = {depth: 1, first: ほかのエディションのフォルダと過去のフォルダの最初の名前}`、Api に `past: false`（ブログ・構造化データ・確認の文字列を書く）、`reserved` にほかのエディションのフォルダと過去のフォルダ、`moved` は渡さない（根に書かないため）
  - 確認の文字列（`verification`）: フォルダ式のエディションのトップページに出るのは今のとおり公開範囲が「公開」のときだけ。根のトップの 1 枚にも、転送先のものを入れる（§14.6）
- `Front` の `edition-past`（過去への書き込みの 409）と `EditionAdmin` の 5 か所の `edition-past`: フォルダ式の過去では断らない。根に置く形の過去は今のまま
- `--cron`（予約の公開・毎日のバックアップ）: フォルダ式の過去も回す。`--rebuild`: 今のとおり全部
- エディタの札（`edition-core.mjs`）: フォルダ式の過去は「過去のエディション（編集できます。<URL> に公開されています）」の形にする（文は画面の担当が wording.md に合わせて決める）

### 14.4 フォルダへ移す（`POST /api/editions/folders`、`--edition-folders`）

今の公開中（根に置く形）を、その場で `<folder>/` に移す。権限は `manage`。本文 `{folder: string, confirm: string, dryRun?: bool, copy?: [...], retire?: [...]}`。`confirm` は公開中の**表示名**（§5.2 の停止と同じ考え: サイトのトップが変わるため）。`dryRun: true` は何も変えず事前チェックだけ（`confirm` は要らない）。コマンドラインは `--edition-folders --folder <name> [--copy …] [--retire …] [--dry-run]`。

**事前チェック**（`ready` が true でなければ何もしない）:

- 台帳がある・公開中がある・公開中が根にいる（フォルダ式でない。違えば `already-folders`）
- 公開中がページのサイト（サイトの名前がある。違えば `not-a-site`）・非公開（停止中）でない（`folder-private`）
- `folder` の形と空き（§14.2。`folder-name`・`folder-taken`。`<folder>` までにリンクがあれば `folder-taken`）
- 根の `index.html` が、公開中の台帳のもの・記録のままの案内ページ・記録のままのトップの 1 枚のどれか、または無い（違えば `top-occupied`。運営者のファイルを上書きしない）
- 根の運営者のファイルを公開中のページが指していれば `outside` に出し（今の切り替えの `outside` と同じ見方）、`copy`（フォルダへ写す）・`retire`（写して根から外す）で名指せる（今の切り替えと同じ規則・`rootOther` も同じ）
- 答え: `ready`・`problems`・`folder: {name, url}`・`top: {url, target}`・`stubs`（根に置く案内ページの道の並び。§14.5 の行き先つき）・`outside`・`broken`・`unread`・`rootOther`・`rootOtherTruncated`・`notes`（「`sitemap.xml` と `blog/feed.xml` はサイトのトップから無くなります。Search Console に送ったサイトマップは `<folder>/sitemap.xml` に送り直してください」など）

**する**（サーバー全体の錠を排他で持つ。切り替えと同じ）:

1. 公開中のバックアップ（管理者の手動と同じ）
2. 公開中を `['folder' => $folder]` で開き、`<folder>/` に書き直す（`rebuildSite`。ページ・共通の部分・ブログ・`style.css`・`sitemap.xml`・RSS・プラグインのスクリプト）。画像は根の `media/` から `<folder>/media/` へ写す（写してから SHA-256 を比べる）。`copy`・`retire` で名指したものを写す
3. 根から、公開中が書いたものを消す: 台帳のファイル、ブログ（目次・記事・`feed.xml`・`style.css`）、`sitemap.xml`、根の画像のうち `<folder>/media/` に同じバイトがあるもの、`retire` のもの（バイトを `switch-retired/<n>/` に控える）。空になったフォルダも消す
4. 根に案内ページを置く（§14.5）。根の `index.html` にはトップの 1 枚（§14.6）
5. 台帳と同じトランザクションで: `edition_folders` に行、`top_page` に行、`moved_pages` に案内ページの行（`archive_path` = フォルダ、`switch_n` = この操作の番号）、`edition_switches` に記録（`from_id` = `to_id` = 公開中の id、`archive_path` = フォルダ、`record.kind = "folders"`）

**取り消し**（`POST /api/editions/undo-switch`。直前の操作がこれのときだけ）: 逆にたどる。`<folder>/media/` の画像を根へ写し、公開中を `['folder' => null]` で開いて根に書き直し、案内ページ（記録のままのもの）とトップの 1 枚（記録のまま）を消し（根の `index.html` は書き直した公開中のトップページになる）、`<folder>/` から WGE が書いたものを消し（この操作が作ったフォルダなので、画像を写したあと、記録にない物が無ければ丸ごと。あれば残して `leftInFolder` に出す）、`retire` のものを根に戻し、表の行を消す。取り消しの事前チェック: 根の `index.html` が記録のままのトップの 1 枚でなければ `top-changed`、ほかは今の取り消しと同じ（`switch-changed` など）

**失敗したとき**: 段ごとの控えで戻す（今の切り替えの `putBack` と同じ考え）。`<folder>/` はこの操作が作ったものなので丸ごと消し、根に消したもの（台帳のファイル・ブログ・`sitemap.xml`・画像・`retire`）を控えから戻し、置いた案内ページとトップの 1 枚を消して前のバイト（あれば）に戻す。表は最後のトランザクションでしか書かないので触らない。500 `folders-failed`（`recovered`・`errors`・`backups`）

### 14.5 フォルダへ移すときの根の案内ページ

- 置く道: 公開中が根に書いていた `.html`（台帳のページ）・ブログの目次と記事（`blog/index.html`・`blog/<id>/index.html`）のうち、`index.html` 以外のすべて。行き先は `<folder>/` の同じ道（`MovedPages::page($path, $folder, …)`。文は「このページは「<サイトの名前>」（<folder>/）へ移転しました」の形）
- **`404.html` は案内ページにしない**（消すだけ）。ウェブサーバーが `/404.html` をエラーページにしていると、無いアドレスがすべて前の年へ転送されるため
- 置かない道: 運営者のファイルがある道（今の切り替えと同じく、何かあれば置かない）
- この案内ページは**その年のフォルダに固定**（以後のフォルダ式の切り替えでは付け替えない）。たとえば根の `/access/` は、2028 年になっても `2026/access/` へ飛ぶ。事前チェックの `stubs` にこの並びを出し、画面で「これらのアドレスは <folder>/ のページへ案内します（以後の切り替えでも変わりません）」と知らせる。英語のトップ（`en/index.html`）とブログの目次（`blog/index.html`）を「トップの転送先に従う」ようにするかは §12 に送る
- フォルダ式のエディションを非公開にすると、そのフォルダへ向かう案内ページは今の過去と同じく控えに移る（`moved_pages_hidden`、§5.1。`archive_path` = フォルダで引く）
- 根に置く形の過去のエディション（`withOuter` で `blog` を根に向ける）のブログへのリンクは、根の `blog/` の案内ページを経て、移したエディションのブログに届く

### 14.6 トップの 1 枚（`TopPage`）とトップの転送先

- 置く道: 根の `index.html` だけ。中身（スクリプトなし。`MovedPages::page` と同じ作り。値はすべて `htmlspecialchars(…, ENT_QUOTES)`）:
  - `<meta name="robots" content="noindex">`、`<meta http-equiv="refresh" content="0; url=<フォルダ>/">`（相対）。`canonical` は**付けない**（行き先が年ごとに変わるのに、恒久の移転と読ませないため）
  - 題名「<サイトの名前>」、本文「<サイトの名前>は <フォルダ>/ にあります。」とそのリンク。**表示名は出さない**（管理の画面向けの名前のため）。サイトの名前は転送先のエディションの設定から（無ければフォルダ名だけ）。言語に英語があれば英語の 1 行も（停止中のページと同じ）
  - 転送先の公開範囲が「公開」で、Search Console の確認の文字列（`verification`）があれば `<meta name="google-site-verification">`（URL プレフィックスのプロパティを根で確かめられるように。値は `Editions::checkSettings` を通ったものだけ）
- 書くとき: 根の `index.html` が無いか、WGE のもの（記録のままのトップの 1 枚・記録のままの案内ページ・「フォルダへ移す」のときは公開中の台帳のもの）のときだけ。記録のままでないとき（運営者が書き換えた）は書かず、一覧の `top.state` を `changed` にし、トップの転送先の変更は 409 `top-changed`（切り替えそのものは止めない: 切り替えの事前チェックでは `notes` に出すだけ）
- 書き直すとき: フォルダへ移す・その取り消し・フォルダ式の切り替えとその取り消し・トップの転送先の変更・転送先のエディションの設定の置き換え（名前・確認の文字列）・転送先の公開範囲の変更（公開 ⇔ 検索エンジンに表示しない）
- **トップの転送先の変更**（`POST /api/editions/top`、`--edition-top <id>`）: 権限は `manage`。本文 `{id}`。フォルダ式で、公開範囲が非公開でないエディションだけ（違えば 409 `top-target`）。フォルダ式でないサーバーは 409 `not-folders`。同じなら `changed: false`。錠は排他（切り替えと同じ。`busy`）
- トップの転送先のエディションを非公開にしたとき: トップの 1 枚を停止中の文（`StoppedPages::page` と同じバイト。転送しない）に書き換える（記録のままのときだけ）。`top_page` の行は残し、一覧の `top` に `stopped: true`。公開か検索エンジンに表示しないに戻したら転送の 1 枚に戻す。停止中の文のときも、トップの転送先の変更はできる（転送先を公開のものに変えれば転送に戻る）
- 切り替えは、トップの転送先がどこを向いていても、新しい公開中へ付け替える（事前チェックの `top: {now, after}` と、`now` が今の公開中でなければ `notes` で知らせる）

### 14.7 フォルダ式の公開の切り替え（`POST /api/editions/{id}/switch` と事前チェック）

公開中がフォルダ式のとき、切り替えはこの形になる（本文の `folder` が要る。根に置く形へは戻らない）。

- 本文: `folder`（新しい公開中のフォルダ。既定は画面が id を入れる。無ければ事前チェックの問題 `folder-needed`）・`keepPosts`・`dropPosts`（**準備中のエディションの記事の判断**。今と同じく、準備中で公開した記事は 1 件ずつ残すか削除かを選ぶ。`post-decision`。移す記事は無い）。`archivePath`・`copy`・`retire`・`stubs` は使わない（空でなければ 422 `folder-switch`）
- 事前チェック: `folder` の形と空き（§14.2）、準備中の記事の判断（`post-decision`・`blog-needed` は今と同じ）、両方ページのサイト（`not-a-site`）。根の `index.html` が記録のままのトップの 1 枚でなければ、止めずに `notes` で「トップの転送は書き換えられています。切り替えてもトップの転送先は変わりません」。答えに `folder: {name, url}`・`top: {now, after}`（転送先の id と URL）・`pending`（今の公開中の予約・依頼の数。フォルダ式の過去も cron が回すので、注意は出さない）
- する:
  1. 両方のバックアップ
  2. 準備中の記事のうち削除と決めたものを削除の扱いに（今の `dropPosts` と同じ）
  3. 新しい公開中を `['folder' => $folder, 'visibility_set' => null] + placed($to, 'live')` で開き、`<folder>/` に書く（画像は準備中の書き出し先＝非公開なら `private-site/` から写す）
  4. 準備中の書き出し先から、新しい公開中が書いたものを消す（今の段 6）
  5. トップの 1 枚を新しい公開中へ書き直す（記録のままのときだけ）
  6. 台帳と同じトランザクションで: 状態（今の公開中は過去、`archive_path` = そのフォルダ。ファイルは動かさず、書き直しもしない）、`edition_folders` に新しい行、`top_page`、`edition_switches` の記録（`record.kind = "folder-switch"`、`folder`・`top`（前の行とバイト）・`dropped`）
- 非公開が関わるフォルダ式の切り替え（非公開の準備中から）は、今の切り替えと同じく、そのままでは取り消せない（§9.3）
- 取り消し（直前の操作のときだけ）: 新しい公開中の `<folder>/media/` の画像を準備中の書き出し先へ写し、準備中として開き直して書き直し、`<folder>/` を消す（この操作が作ったので、記録にない物が無ければ丸ごと）、トップの 1 枚を前の転送先に書き直し（記録のままのときだけ）、状態を戻し、`edition_folders` の新しい行を消す。**記事は移さない**（記録に `kind` があれば、今の取り消しの「戻す記事」の計算をしない）。削除と決めた記事は、今の取り消しと同じく戻さない（削除の印が付いたまま準備中に戻る）。前の公開中のフォルダには触らない
- 失敗したとき: `<folder>/`（この操作が作った）を消し、準備中の書き出し先を書き直し、トップの 1 枚を前のバイトに戻す。表は触らない
- 公開中が根に置く形のときの切り替えは、`folder` を送らなければ今のまま。`folder` を送ると 422 `folder-switch`（「先にフォルダへ移してください」）

### 14.8 ウェブサーバーで転送したいとき（運営者向けの例。WGE は書かない）

- nginx: `location = / { return 302 /2027/; }`、Caddy: `redir / /2027/ 302`、Apache: `RedirectMatch 302 ^/$ /2027/`
- ウェブサーバーの転送は WGE の 1 枚より先に効くので、転送先を変えるたびに書き換える必要がある。書き換えなければ前の年へ飛び続ける。301 は勧めない（ブラウザが覚えるため）

### 14.9 前の版の WGE に戻すとき

- **フォルダへ移したあとは、この PR より前の WGE に戻さない。** 前の版は `edition_folders`・`top_page` を読まず、フォルダ式の公開中を根の公開中と見て、次の公開・`--rebuild` で根に書き出す（運営者の根のファイルを台帳の道で上書きし、トップの 1 枚の上に書く。フォルダの中は古いまま配られ続ける。非公開にしても根だけが片付き、フォルダは配られ続ける）。戻すなら、直前の操作が「フォルダへ移す」のうちに取り消してから。**フォルダ式の切り替えを一度でもしたら、前の版には戻せない**（取り消しは直前の 1 つだけのため）
- 確かめのコマンド `--edition-visibility-check` の答えに `folders`（フォルダ式のエディションの id とフォルダ）と `topPage`（トップの 1 枚があるか）を足し、どちらかがあれば 1 で終わる

### 14.10 反証の指摘で入れなかったもの（2026-12-12）

- 準備中の版をはじめから自分のフォルダに「検索エンジンに表示しない」で置く（切り替えは状態とトップの付け替えだけになる）: 公開前に外から見える置き場が増え、`WGE_PREVIEW_DIR` を公開サイトの外に置く決まり（§5）とぶつかる。需要を見てから §12
- 根の `sitemap.xml` に、公開のフォルダ式のエディションのサイトマップの索引を WGE が書く・根の `blog/feed.xml` を残す: Search Console と RSS の送り直しを `notes` と運営者向けの文で知らせるに留める。§12
- 根の英語のトップ・ブログの目次の案内ページを「トップの転送先に従う」ようにする: §14.5 のとおり §12
- 前の版の WGE でも止まる目印（`site.json` に鍵を足す）: §11 と同じ理由で見送り（最初の版は `site.json` が無い）。確かめのコマンドだけ
- フォルダ式の過去のページに「最新のサイトへ」の帯: §12（準備中の帯と同じ論点）

### 14.11 段 B: 年ごとの別アドレス（2026-12-13）

- 環境変数 `WGE_EDITION_URL`（`https://{folder}.hoge.com/` の形。`{folder}` をちょうど 1 つ）で、フォルダ式のエディションの URL を別アドレスにする。書き出し先は段 A と同じ `WGE_SITE_DIR/<folder>/`（運営者は、そのフォルダを別アドレスのドキュメントルートにする）
- フォルダ式のエディションはブログも自分の中なので、ページの中のリンクは別アドレスでもそのまま届く。ほかの年へのリンク（`withOuter` で根へ向けたもの）は別アドレスでは届かないので、絶対の URL に直す。絶対の URL（`canonical`・`og:url`・サイトマップ・RSS・CSP）とトップの 1 枚の行き先も別アドレスになる
- 出す前に要る守り: フォルダ名から作るホストが `WGE_VIEW_ORIGIN`・`WGE_SITE_URL`・`WGE_PREVIEW_URL` のホストと同じなら、フォルダ名を断る（`folder-host`。起動時でなく、フォルダを決める操作ごとに）。同じファイルが `hoge.com/2026/` でも開ける（二重のアドレス）ことを運営者向けに書き、`canonical` は別アドレスに向ける

**`WGE_EDITION_URL` を設定しないサーバーでは、何も変わらない**（データベース・答え・書き出すファイル・画面。試験は段 A の `test-edition-folders.php` を 1 行も変えずに通すことと、`test-edition-hosts.php` の比べ合わせで確かめる）。空の値は設定しないのと同じ。

#### 14.11.1 持ち主の判断（推奨で決定。2026-12-13、持ち主の指示「判断系は一旦お勧めで進めよう」）

1. **型は狭くする。** `http(s)://{folder}.<ホスト>[:<ポート>]/` だけ。`{folder}` はホストの最初の名前（ラベル）そのもので、ちょうど 1 つ。道は `/` だけ（`https://{folder}.hoge.com/fest/` のような道つきは受けない）。ホストは英小文字・数字・ハイフンのラベルを `.` でつないだもので、最後のラベルは数字だけでない（IP アドレスにならない）。利用者情報（`@`）・クエリ・`#`・大文字・空白・末尾の `.` は受けない。型に合わなければ**起動しない**（`trusted-front.php` の `$refuse`）。フォルダ名の形（§14.2。英小文字・数字・ハイフンの 1 つの名前、63 字まで、`xn--` なし）はもともと DNS のラベルとして通るように決めてあるので、型とフォルダ名だけからホストが作れる
2. **`WGE_SITE_URL` が要る。** `WGE_EDITION_URL` があって `WGE_SITE_URL` が無ければ起動しない。根に置く形の過去へのリンクと、トップの 1 枚の行き先の比べ合わせに根の URL が要るため
3. **ディスクの置き方は段 A のまま。** 別アドレスにしても `WGE_SITE_DIR/<folder>/` に書く（`siteDirOf` は変えない）。だから設定を入れても外しても、ファイルは動かない（ページの中の絶対の URL だけが変わる）。運営者は、そのフォルダを別アドレスのドキュメントルートにする（§14.11.6）
4. **別アドレスの年が正のアドレス。** `hoge.com/2026/` でも同じファイルが開ける（二重のアドレス）が、`canonical`・サイトマップ・RSS・`og:url` は別アドレスを指す。運営者には、`hoge.com/<folder>/` から別アドレスへの 301 を勧める（§14.11.6）。404 のページ（`404.html` と `.htaccess`）は、エディションでは段 A までと同じく書かない（`Api::notFoundRoot` はエディションの無いサイトだけ。試験で確かめた）ので、別アドレスの 404 は運営者の Web サーバーの既定のまま
5. **ぶつかるフォルダは段 A の形のまま。** フォルダ名から作るホストが、`WGE_SITE_URL`（と、その `www.` を付けた・外した名前。Web サーバーが両方を配ることが多く、`www` のフォルダがトップから自分へ転送し続けるため。レビューで足した）・`WGE_PREVIEW_URL`・`WGE_VIEW_ORIGIN`・`WGE_VIEW_LINK`（前段のアドレス）のどれかのホストと同じ（小文字・末尾の `.` を外し、ポートを見ずに比べる。Cookie はポートを問わないため）、またはホストが 253 字を超えるときは、そのフォルダだけ別アドレスにしない（URL は段 A の `WGE_SITE_URL` ＋ `<folder>/`）。起動は止めない（今の `WGE_VIEW_ORIGIN` の same-host と同じく、構成を止めない）。新しくフォルダを決める操作（フォルダへ移す §14.4・フォルダ式の切り替え §14.7）では、事前チェックの問題 `folder-host`（`host` つき）で断る。`--rebuild` はぶつかるフォルダを標準エラーに 1 行ずつ出す
6. **移った後の書き直しは `--rebuild` 1 回。** 設定を入れた・外した・型を変えたあと、運営者は `--rebuild` を回す（各エディションのページの URL を書き直す）。`--rebuild` は、書き直しの前に、トップの 1 枚が記録のまま・転送（`redirect`）のときだけ、**行き先**（`meta refresh` の URL）が今の設定の行き先（`TopPage::destination`）と違えば書き直す（`EditionSwitch::changeTop` を同じ転送先で呼ぶ。排他の錠を取ってから放し、そのあと今までどおり共有の錠で書き直す。錠が取れなければ 1 行出して書き直しだけ続ける）。`changeTop` は、同じ転送先でも行き先が違えば書き直して `changed: true`。行き先が同じなら、文（サイトの名前・確認の文字列）が違っても、設定が一時的に読めなくても書き直さない（段 A と同じく `changed: false`。レビューで、バイトで比べると設定なしのサーバーでも書き直しが起きると分かったため）。運営者が書き換えたトップ（記録のままでない）・手で消したトップは今までどおり `--rebuild` で上書きも置き直しもしない
7. **「フォルダへ移す」の案内ページ（§14.5）は、移すときの設定で作る。** 設定があるときに移せば、根の案内ページの行き先（`meta refresh`・リンク・`canonical`）は別アドレスの絶対の URL（`https://2026.hoge.com/access/`）。設定の前に置いた案内ページは書き直さない（バイトの記録だけで、作ったときの表示名を持たないため。相対の行き先 `2026/access/` は二重のアドレスで届き、301 を入れればそのまま別アドレスへ寄る）
8. **前段の Host の検査は足さない。** 別アドレスの要求は WGE にも前段にも届かない（入口の Web サーバーが静的なファイルとして配る）ので、WGE が見る `Host` は増えない。見せる道（server.md §6.5）は今までどおり `WGE_VIEW_ORIGIN` の `Host` にだけ答える。守りは、(a) 前段・見せる道・サイト・試しの場所のホストになるフォルダ名を断る（5）、(b) 運営者向けに「別アドレスのホストを前段・WGE へ通さない」「前段は自分のホストにだけ答える」と書く（§14.11.6）、の 2 つ
9. **新しい道（API）は足さない。** 前段の中継（workflow.md §5）は変えなくてよい。一覧の答えに足す鍵は、設定があるときだけ出す（`top.rootUrl`）

#### 14.11.2 URL（`Editions`）

- `Editions` のコンストラクタに `editionUrl`（`WGE_EDITION_URL`。起動時に `Editions::validEditionUrl` で確かめたもの）と `otherHosts`（`WGE_SITE_URL`・`WGE_PREVIEW_URL`・`WGE_VIEW_ORIGIN`・`WGE_VIEW_LINK` のホスト。`WGE_VIEW_ORIGIN` は same-host で切る前の値）を足す。どちらも無ければ段 A と同じ
- `hostUrlOf(string $folder): ?string`: 型の `{folder}` をフォルダ名に替えた URL。型が無い、フォルダ名が §14.2 の形でない、`folderHostTaken` がぶつかりを返すときは null
- `folderHostTaken(string $folder): ?string`: ぶつかる相手の環境変数の名前（`WGE_SITE_URL` など）、ホストが長すぎれば `length`、無ければ null。型が無ければいつも null
- `siteUrlOf`: フォルダ式（非公開でない）のエディションは `hostUrlOf($folder) ?? <段 A の URL>`。非公開は今までどおり見せる道。根に置く形の過去・準備中・根の公開中は変えない
- 転送先の URL を作るのは「起動時に確かめた型」と「`validFolder` を通ったフォルダ名」だけ（要求の値を混ぜない）。だからトップの 1 枚と案内ページは、運営者の決めたホストの外へ人を送らない（開いたリダイレクトにならない）

#### 14.11.3 ほかの年へのリンク（`Site::withOuter`）

- `withOuter($depth, $first, $absolute = [])`: `$absolute` は「最初のフォルダ名 → 置き換える絶対の URL（末尾の `/` なし）」。根からの道 `/<first>…` の `/<first>` を置き換える（`/2025/access/` → `https://2025.hoge.com/access/`、`/2019/a.html` → `https://hoge.com/2019/a.html`）。クエリと `#` はそのまま残す。`$absolute` に無い名前は今までどおり相対（`../`）。深さを文字列で渡す `relink`（エディションの無いサイトの 404 のページ）でも同じ形（`outerUp` を通らない）
- `trusted-front.php` の `$openEdition` が `$absolute` を作る（`Editions::outerUrls($row)`）:
  - ほかのフォルダ式のエディションで `hostUrlOf` があるもの → その URL（非公開でも公開のときの URL。見せる道ではない）
  - そのエディション自身が別アドレスにいるとき、残りの外向きの名前（ぶつかって段 A の形のフォルダ、根に置く形の過去の最初のフォルダ）→ `WGE_SITE_URL` ＋ その名前
  - 根に置く形の過去（`hoge.com/2019/` に置くもの）も、フォルダ式の年へのリンクは別アドレスにする（`blog` とほかの過去は相対のまま）
- 準備中・根の公開中は今までどおり外向きのリンクを持たない
- **残した低い隙**（見直しのレビューで分かった。推奨で決定: 文書に書くだけ）: ホストは小文字と末尾の `.` だけそろえて比べ、IDN（Unicode のホスト名）は正規化しない（`WGE_SITE_URL` などは ASCII の形で書く）。行き先が変わるときの書き直し（設定を入れた直後の `--rebuild` など）で転送先の設定がちょうど読めないと、トップの 1 枚は名前と確認の文字列の無い形になる（設定の保存か転送先の変更で書き直る）
- **制約**（レビューで分かった。推奨で決定: 文書に書くだけ）: ほかの年を指す埋め込み（Embed）も絶対の URL になり、書き出し器は許可先（`embedSources`）にない絶対の URL の埋め込みを書かないので、別アドレスでは表示されなくなる。年をまたぐ埋め込みは使わない（使うなら、その年の別アドレスを埋め込みの許可先に足す）

#### 14.11.4 トップの 1 枚・案内ページ・一覧・画面

- `TopPage::pageFor($kind, $folder, $checked, $public, $url = null)`・`redirect(…, $url = null)`: `$url`（`hostUrlOf`）があれば、`meta refresh`・リンク・本文の行き先をその絶対の URL にする（無ければ段 A の相対の `<folder>/`）。呼ぶところ（`pageOf`・`EditionSwitch` のフォルダへ移す・`topBytes`）はどれも `hostUrlOf` を渡す
- `MovedPages::page($path, $archivePath, $label, $siteUrl, $base = null)`: `$base` があれば、行き先・リンク・`canonical` を `$base` ＋ そのページのアドレスにし、文の「（2026/）」を「（https://2026.hoge.com/）」にする。「フォルダへ移す」だけが渡す（根に置く形の切り替えの案内ページは変えない）
- 「フォルダへ移す」の事前チェック: `stubs.sample[].to` を絶対の URL に、`notes` のサイトマップの送り直し先を `https://2026.hoge.com/sitemap.xml`（「別アドレスは Search Console に新しいプロパティとして追加します」）にする
- 一覧の `top` に `rootUrl`（`WGE_SITE_URL`）を、設定があるときだけ足す。画面の `topRootUrl` はそれを先に使い、`topLine` の転送先の括弧は、転送先の URL がフォルダの道で終わらないとき（別アドレス）は URL を出す
- 新しい理由 `folder-host` は `editions-core.mjs` の `problemWords` と `REFUSED` に足す。文: 「このフォルダ名から作るアドレス（<host>）は、サイトのトップ・確認用サイト・管理画面のどれかと同じになるため使えません。別の名前にしてください。」

#### 14.11.5 運営の注意

- `--cron` と `--rebuild` も、前段の WGE と同じ環境変数で動かす（`WGE_EDITION_URL` が片方にだけあると、書き直すたびに `canonical` などが行き来する）
- 別アドレスと前段・見せる道が同じ登録ドメイン（`hoge.com`）の下にあると、別アドレスのページのスクリプトから見て前段が「同じサイト」（same-site）になり、`SameSite` の Cookie の守りが効かない。前段・見せる道は別の登録ドメインに置くのを勧める（今の `WGE_SITE_URL` と同じ注意）。サイトのページにスクリプト（プラグイン）を入れるサーバーでは特に
- 別アドレスごとに TLS の証明書が要る（ワイルドカードか、ホストごと）

#### 14.11.6 Web サーバーの設定の例（運営者向け。WGE は書かない）

ホストごとに 1 つずつ書く（ワイルドカードで `{ラベル}.hoge.com` → `<WGE_SITE_DIR>/{ラベル}` にしない。`media.hoge.com`・`blog.hoge.com`・運営者のフォルダ・根に置く形の過去がホストとして配られてしまうため）。どれも静的なファイルだけを配り、WGE（`/_view/`・`/api/`）にも前段にも通さない。

- nginx:
  ```
  server { listen 443 ssl; server_name 2026.hoge.com; root /srv/wge-site/2026; }
  # hoge.com の server の中に: 二重のアドレスを別アドレスへ寄せる
  location ^~ /2026/ { rewrite ^/2026/(.*)$ https://2026.hoge.com/$1 permanent; }
  ```
- Caddy:
  ```
  2026.hoge.com {
      root * /srv/wge-site/2026
      file_server
  }
  # hoge.com { … } の中に（handle_path が /2026 を外してから {uri} を作る）
  handle_path /2026/* {
      redir https://2026.hoge.com{uri} 301
  }
  ```
- Apache:
  ```
  <VirtualHost *:443>
      ServerName 2026.hoge.com
      DocumentRoot /srv/wge-site/2026
  </VirtualHost>
  # hoge.com の VirtualHost の中に
  RedirectMatch 301 ^/2026/(.*)$ https://2026.hoge.com/$1
  ```
- 前段（ポータル）は自分のホストにだけ答える（`Host` が違えば断る）。ワイルドカードの DNS を使うときは、前段の Web サーバーの既定のサイト（`default_server` など）が別アドレスの要求を前段に渡さないようにする

#### 14.11.7 試験（`test-edition-hosts.php`、新しいファイル）

- 型の確かめ（通るもの・断るもの）と、`hostUrlOf`・`folderHostTaken`・`siteUrlOf`（ぶつかるフォルダは段 A の形）
- 起動の断り（型に合わない・`WGE_SITE_URL` が無い）。空の `WGE_EDITION_URL=` は設定なしと同じ
- 設定なしのサーバーと、設定はあるがフォルダ式を使わないサーバーで、書き出すファイルと一覧の答えが段 A と同じ
- 段 A の形で作ったフォルダ式のサイトに設定を入れて `--rebuild`: 各年のページの `canonical`・`og:url`・サイトマップ・RSS が別アドレス、ほかの年へのリンクが絶対の URL（`../<ほかのフォルダ>/` が残らない）、根に置く形の過去へのリンクは `WGE_SITE_URL` の下（クエリと `#` を残す）、エディションは 404 のページを書かない（段 A のまま）、絶対の URL のホストが決めた集合の中、トップの 1 枚が別アドレスへ転送。設定を外して `--rebuild` で段 A のバイトに戻る
- 設定があるときの「フォルダへ移す」と、フォルダ式の切り替え: 案内ページ・トップの 1 枚・事前チェックの `stubs`・`notes` が別アドレス、`folder-host` で断る名前（`www` が `WGE_SITE_URL` のホスト、`preview`・`view`・前段のホスト）
- トップの 1 枚が書き換えられているとき・手で消したとき、`--rebuild` は上書きも置き直しもしない。転送先の設定が読めないとき、同じ転送先の `changeTop` は書き直さない
- `WGE_SITE_URL` が `https://fest.example/` のとき、`www` は `folder-host`

### 14.12 画面（「エディション」の画面に足す）

- 一覧の上に「サイトのトップ」の 1 行: 「サイトのトップ（https://hoge.com/）は 2026/ へ転送しています」と、ボタン「転送先を変更」（フォルダ式のときだけ）。`top.state` が `changed`・`missing` のときは理由と、サーバー管理者に確かめる旨
- 根に置く形のとき、公開中の行のボタンに「フォルダに移す」。パネル: フォルダ名（既定は id）・事前チェック（`stubs`・`outside`・`notes`）・表示名の入力・ボタン「フォルダに移して転送を開始」。「この操作のあとは、サイトのトップに置く形には戻せません（この操作の取り消しを除く）」
- フォルダ式のとき、切り替えのパネルは「公開するフォルダ名」（既定は id）と、準備中の記事の判断だけ。過去のフォルダ名の欄は出さない
- 各行の状態の 1 行にフォルダの URL。フォルダ式の過去は「過去のエディション（編集できます）」
- 文言は wording.md（「サイトのトップ」「転送先」「フォルダ」「事前チェック」）。「サブドメイン」は使わない。答えの新しい理由の文は `editions-core.mjs` の `problemWords` に足す

### 14.13 試験（`test-edition-folders.php`、新しいファイル。CI の php ジョブと `test-docker.sh` に足す）

- フォルダ式を使わないサーバーでは、表が作られず、答えも書き出しも変わらない
- フォルダへ移す: 事前チェックの各問題（`folder-name`・`folder-taken`（根の物・ほかのフォルダ・案内ページの道・リンク）・`top-occupied`・`folder-private`・`not-a-site`・`already-folders`・表示名の違い）、移したあとのフォルダの中身（リンクがフォルダの中とほかの年のフォルダに届く、ブログ・サイトマップ・RSS）、根の中身（案内ページ・トップの 1 枚・`404.html` が無い・運営者のファイルが残る）、表の行、`--rebuild` で変わらない
- フォルダ式の過去が編集できる（ページの公開・設定）。根に置く形の過去は今のまま 409
- トップの転送先の変更（過去を選ぶ・非公開は断る・書き換えられたトップは 409 `top-changed`）。転送先を非公開にするとトップが停止中の文になり、戻すと転送に戻る。転送先でないフォルダ式の公開中を非公開にしてもトップは変わらない。フォルダ式の公開中を非公開にすると、フォルダが配られなくなり、根の案内ページが控えに移り、戻すと元どおり。途中の失敗（`visibility-written`・`visibility-cleared`）でトップが元のバイトに戻る
- 「フォルダへ移す」の取り消しが通る道、取り消しで根の運営者のファイルを上書きしないこと、新しい 2 本の道が `busy` にならず `Front` から届くこと、取り消しが途中で失敗したときの戻し
- フォルダ式の切り替え: 準備中の記事の判断、非公開の準備中からの切り替え、前の公開中のフォルダのバイトが変わらない、トップの付け替え、取り消しで記事が動かない・フォルダが消える・トップが戻る
- 失敗の段（`WGE_TEST_SWITCH_FAIL` に足す点）で戻ること、取り消しの各断り
- 根に置く形の過去がある状態でフォルダへ移したとき、その過去のブログへのリンクが案内ページで届く
- `--edition-visibility-check` が 1 で終わる

### 14.14 実装の決まり（2026-12-12、2 回目の反証から）

**公開範囲（`EditionVisibility`）の振り分け**。`state` ではなく次で分ける:

```php
$folder   = $row['folder'] ?? null;                         // Editions::find が edition_folders から入れる
$atRoot   = $row['state'] === 'live' && $folder === null;   // 根に置く公開中だけが「根を止める」（stop・takeAway）
$likePast = $row['state'] === 'past' || $folder !== null;   // 過去と同じ道（自分のフォルダ ⇔ private-site/）
$stubKey  = $folder ?? ($row['state'] === 'past' ? (string) $row['archive_path'] : null); // moved->hide/show の鍵
$isTop    = $folder !== null && <top_page の id> === $row['id'];
```

- 非公開にするときの確認（表示名）は `$atRoot || $isTop || state === 'live'` で求める。文は `$isTop` なら「サイトのトップが停止中の表示に替わります」、転送先でないフォルダ式なら「このフォルダの公開をやめます（フォルダの中のアドレスは表示されなくなります）」
- `stop()`・`takeAway()` は `$atRoot` のときだけ。フォルダ式は `clearPlace($oldDir, $paths, $newDir, $oldDir !== $root)`（ブログも消し、空のフォルダも消す）
- 案内ページの `hide`/`show` は `$likePast && $stubKey !== null` のとき、鍵は `$stubKey`。`EditionSwitch` の取り消しのあとの `hide` も同じ鍵
- `$isTop` なら、非公開にしたときトップの 1 枚を停止中の文に、戻したとき転送に（どちらも記録のままのときだけ）。公開 ⇔ 検索エンジンに表示しない（`inPlace`）でも書き直す（確認の文字列）。控え（`top_page` の行と根の `index.html` のバイト）を `$snap` に入れ、`putBack` で戻す
- フォルダ式の中のアドレスは、非公開のあいだ 404（停止中の文はトップだけ）。`copy` でフォルダに写した運営者のファイルは非公開にしても残る（`leftBehind` に出る。今の過去と同じ）

**`top_page`** は `path`・`id`・`kind`（`redirect`／`stopped`）・`sha256`（今置いているバイト）。`stopped_pages` には記録しない（`takeAway` の対象外）。確かめのコマンドは `topPage` に出す。設定の置き換え（`EditionAdmin::putSettings`）で、転送先ならトップを今の `kind` のまま書き直す。`TopPage` は `EditionVisibility`・`EditionAdmin`・`EditionSwitch` にコンストラクタで渡す

**編集できる過去**: `EditionAdmin` の `edition-past` 5 か所（putSettings・putTheme・restoreTheme・putTypes・locked の読み直し）と `Front` の `edition-past` は「`past` かつ `folder === null`」で断る。`$openEdition` は `outer` と Api の `past` を分ける（Api の `past` は「根に置く形の過去」だけ）。`moved` を Api に渡すのは「公開中・非公開でない・フォルダ式でない」とき。`archiveFirsts` は公開中のフォルダも含める。cron はフォルダ式の過去も回す

**記録と取り消し**:

- `edition_switches.record.kind`: 無し（今の切り替え）・`folders`（フォルダへ移す。`from_id` = `to_id` = 公開中、`archive_path` 列 = フォルダ）・`folder-switch`（`archive_path` 列 = 前の公開中のフォルダ）。記録を書く関数は kind ごとに分ける（`recordSwitch`・`recordUndo` は from = to に使えない）。`recordUndo` には、表の行（`edition_folders`・`top_page`）を同じトランザクションで書く引数を足す
- `undo()` は判定より前に `kind` で分ける（知らない kind は断る）。`folders`: 公開中が記録の id・`edition_folders` のフォルダが記録どおり・トップが記録のまま（違えば `top-changed`）・非公開でない（`edition-private`）・根の書き戻し先の空き（今の台帳とブログ・`sitemap.xml`・`feed.xml` の全部の道を根の `occupied()` で見る。この操作の案内ページと記録のままのトップの 1 枚は WGE のもの）。`folder-switch`: 前の公開中が過去で `archive_path` がそのフォルダ・新しい公開中が公開中で `edition_folders` が記録どおり・準備中の書き出し先の空き。記事は移さない
- `folder-switch` の取り消しでトップを戻すのは、今の転送先が新しい公開中のときだけ。前の転送先がその後に非公開になっていれば停止中の文で
- 記録の鍵は、今の切り替えの鍵（`moved`・`kept`・`dropped`・`removed`・`copied`・`retired`・`stubs`・`stubsReplaced`・`backups`・`visibilityTo`・`visibilityFrom`）に `kind`・`folder`・`top`（前の `top_page` の行と根の `index.html` のバイト、無ければ null）・`rootMedia`（根から消した画像の名前と SHA-256。`folders` のとき）を足したもの
- 失敗時の戻し: 「フォルダへ移す」は、根の画像を `<folder>/media/` から戻して**から** `<folder>/` を消す（画像の一次データを失わないため）。根の画像を消すのは最後の段。台帳 `site_files` と `moved_pages` も控えて戻す（今の `putBack` の `setLedger` と同じ）。根の `index.html` が記録のままの案内ページだったなら、その行とバイトを記録に残す。取り消しの失敗も同じ考え（今の `putForward`）。フォルダ式の切り替えの失敗では `dropPosts` の印と台帳も戻す

**道と錠と中継**:

- `Front` の道の正規表現と `trusted-front.php` の振り分け（`ignore_user_abort`・`set_time_limit(0)`）に `POST /api/editions/folders`・`POST /api/editions/top` を足す。どちらも錠の番人の `$exclusive`（排他の錠を自分で取る道）に入れる。`Editions::BUSY` の文に「フォルダへの移動・トップの転送先の変更」を足す
- 一覧の答え: 各エディションに `folder`（フォルダ式のときだけ）、答えそのものに `top`（`{id, url, kind, state}`。`state` は `ok`・`changed`・`missing`。`top_page` に行があるときだけ）、`lastSwitch` に `kind`・`folder`
- 前段（ポータル）は道を 1 本ずつ権限つきで中継する決まり（workflow.md §5）。足すのは `POST /api/editions/folders`（`manage`、待ち時間 300 秒）と `POST /api/editions/top`（`manage`）。反映の順番は WGE → 前段 → 使う。前段が通さないうちは、画面の事前チェックが 403 になる（画面は「この操作はポータルがまだ中継していません」と分けて出す）

**実装で決めたこと（2026-12-12・段 1: 持ち方・書き出し先・TopPage の部品・編集できる過去・一覧）**:

- `--edition-visibility-check` の答えには `folders`（無ければ `[]`）と `topPage`（無ければ `false`）を常に出す（`stoppedPages: 0` と同じ形）。フォルダ式を使わないサーバーで変わるのはこの 2 つの鍵と、`Editions::BUSY` の文（「フォルダへの移動・トップの転送先の変更」を足した）だけ。一覧の `folder`・`top`・`lastSwitch.kind`/`folder` は、あるときだけ出す
- `Editions::folderTaken()` は理由を `edition`・`root`・`stub` で返す（答えの `folder-taken` に添える用）。表は `Schema`・`SiteSource`（`left`）・`Backups::KEPT` に足した。トップの 1 枚にサイトの名前が無いとき（ページのサイトでない）は本文を「このサイトは <フォルダ>/ にあります。」、題名をフォルダ名にする。英語の行の名前は停止中のページと同じ決め方（`StoppedPages::namesFor`）
- 段 1 の試験（`test-edition-folders.php`）は、「フォルダへ移す」の道がまだ無いので、`edition_folders`・`top_page`・`edition_switches` の行を SQLite に直接入れて状態を作る。段 2 以降で本物の操作に置き換える

**実装で決めたこと（2026-12-12・段 2: フォルダへ移す・案内ページ・記録と取り消し・道と錠）**:

- 表示名の確認（`confirm`）は前段からの道だけで求める（違えば 422 `confirm-needed`）。コマンドライン `--edition-folders` は運営者が動かすので求めない（`--confirm` は無い）。事前チェックの `stubs` は切り替えと同じ `{count, sample}`（sample は 20 件まで、各 `{path, to}`）。`retire` で外した `.html` にも案内ページを置く（今の切り替えと同じ）
- 失敗時に根へ戻すファイル（台帳・ブログ・`sitemap.xml`）は、消す前のバイトを控えてそのまま書き戻す（書き直さない）。失敗の段の名前は `archive`・`root`・`live`・`media`（新しい点。根の画像を消した直後）・`ledger`、取り消しは `media`・`live`・`archive`・`ledger`。知らない `kind` の取り消しは 409 `switch-unknown`。取り消しの答えにも `postsBack: []` を出す（画面の読み方を揃えるため）
- フォルダ式の切り替え（§14.7）ができるまで、公開中がフォルダにあるときの今の切り替えは事前チェックの問題 `folder-needed` で断る

**実装で決めたこと（2026-12-12・段 3: トップの転送先の変更・公開範囲の振り分け）**:

- `POST /api/editions/top` は `EditionSwitch::changeTop`。答えは `{ok, changed, top}`（`top` は一覧と同じ形）。本文の `id` が ID の形でなければ 400、無いエディションは 404 `edition-unknown`。根の `index.html` が記録のままでない別のファイルなら、同じ転送先でも 409 `top-changed` を先に返す。何も無い（手で消した）ときは、この明示の操作でだけ置き直す（公開範囲・設定の変更による自動の書き直しは記録のままのときだけ。`TopPage::mayRewrite`）
- トップの中身は `TopPage::pageOf`（転送先の今の設定から。読めなければフォルダ名だけ）。停止中の文の記録は `top_page.kind = 'stopped'` だけで、`stopped_pages` には入れない。転送先でないフォルダ式の公開中を非公開にするときも表示名を求める（`state === 'live'`）
- 設定の置き換え（`putSettings`）でトップの書き直しが失敗しても、設定はそのまま通す（トップは前のバイトに戻し、ログに書くだけ。答えは変えない）。トップが古い名前のままなら、転送先の変更か設定の保存をもう一度すれば書き直る

**実装で決めたこと（2026-12-12・段 4: フォルダ式の切り替えと取り消し）**:

- 本文の「空でなければ 422 `folder-switch`」は、`archivePath` が null・空でない、`copy`・`retire` が空の並びでない、`stubs` が `true`（既定）でない、のどれか（コマンドラインはいつも `stubs: true` と空の並びを送るため）。事前チェックの答えは `kind: "folder-switch"` と、`archive`・`outside`・`stubs`・`rootOther` を出さない。`--edition-switch <id> --folder <name>` を足した。段 2 の暫定の `folder-needed`（フォルダを送らない切り替えを断る）はこの事前チェックの問題に置き換わった。記事を移さないので `blog-needed` は起きない。準備中のページの最初の名前がほかのエディションのフォルダと同じなら `path-reserved`
- 取り消しで断るのは、新しい公開中が今非公開のとき（`edition-private`）だけ。前の公開中は書き直さないので、非公開でも取り消せ、公開範囲は今のまま公開中に戻る（`visibilityFrom` で戻さない。記録には残す。`Editions::recordFolderSwitchUndo` は準備中の公開範囲だけ戻す）。トップの行が新しい公開中を指しているのに記録のままでなければ `top-changed` で断る（行だけ前の転送先に戻すと、行とファイルが食い違うため）。戻す先は記録の前の転送先（無い・フォルダ式でなければ前の公開中）で、今の設定から作り、非公開なら停止中の文。準備中の書き出し先の空きは、新しい公開中の台帳とブログの道に何かあれば `path-occupied`
- 失敗の段の名前は、切り替えが `posts`・`live`・`preview`・`root`（トップを書いた直後）・`ledger`、取り消しが `media`・`preview`・`root`・`archive`・`ledger`（どれも今の `STEPS` の名前）

**実装で決めたこと（2026-12-12・段 5: 画面）**:

- エディタの札がフォルダ式の過去を見分けられるよう、ping の `edition` にフォルダ式のときだけ `folder` を足した（`trusted-front.php`。フォルダ式を使わないサーバーの答えは変わらない）。札の URL は ping の `siteUrl`。編集できるかの判定 `editable`（`edition-core.mjs`）を、エディションの画面・設定・色・スタイル（`theme.mjs`）・データの種類（`types.mjs`）で共通に使う
- 根の URL は一覧の答えに無いので、トップの 1 行の括弧は転送先の URL から `<folder>/` を外して作る（作れなければ括弧を出さない）。転送先を非公開にできる表示名の確認は、公開中に加えて転送先の過去にも出す（サーバーと同じ条件）。`folders`・`top` の道の 403 は、管理できる人だけが押すので「ポータルがまだ中継していません」と出す（押したときの断りも同じ）
- 「フォルダに移す」は、公開中が根にあり、非公開でないときだけ行に出す。答えが届かないときは、一覧の公開中の `folder` が送った名前なら済み、トップの転送先は `top.id` が送った id で `kind` が `redirect`・`state` が `ok` なら済み

**画面**: `lastSwitch` の `kind` で、直前の切り替えの文・取り消しのパネルの説明・見出し・ボタンを分ける（`folders`: 「サイトのトップを転送に変えました」「取り消すと、<表示名> はサイトのトップに戻ります」、`folder-switch`: 「<folder>/ のページを削除し、準備中に戻します。<前の年>/ には触りません」）。取り消しの答えの `leftInFolder` も読む。新しい理由は `problemWords` と `REFUSED` の両方に足す


**レビューで決めたこと（2026-12-12・「フォルダへ移す」・フォルダ式の切り替えとそれぞれの取り消しのレビュー）**:

- 「フォルダへ移す」の取り消しでは、根に書き直したあと `pruneBlog` を呼ばない。この時点の根の `blog/` は公開中のものではなく、残っているのは運営者の物か手で変えた案内ページだけ（この操作の案内ページは先に消し、空になったフォルダも消える）。ブログ名の無いサイトで根の `blog/` を丸ごと消すこともしない。根に置く形の切り替え・取り消しの `pruneBlog` は今のまま
- フォルダ式の 4 つの道（フォルダへ移す・その取り消し・フォルダ式の切り替え・その取り消し）の書き直しは、`rebuildSite` ではなく `rebuildUnits` を 1 つずつ回し、描画できないページ（`failed`）か書けなかったファイル（`unsaved`）が 1 つでもあれば例外にして戻す（`folders-failed`・`switch-failed`・`undo-failed`。`message` にページの id かファイルの道）。ほかの場所のバイトを消す前に止めるため。失敗時の戻しの中の書き直しは今までどおり
- `folder-taken` に `by: "page"`（`id`・`path` つき）を足す。新しいフォルダ名が、ページを書き直すエディション（今の公開中・フォルダ式の過去・準備中）の台帳の道の最初の名前と同じなら断る。「フォルダへ移す」では公開中自身の台帳も見る（根のファイルが手で消されていても重ねない）。フォルダ式の切り替えの準備中自身の台帳は見ない（自分のフォルダの中に書くので重ならない）。根に置く形の過去は読み取り専用なので見ない。開けないエディションも見ない（開けないあいだは書き直されない）
- 根の `media/` がリンクなら、「フォルダへ移す」の段 5（根の画像を消す）を飛ばす（リンク先の画像は消さない。`EditionVisibility` と同じ扱い）。事前チェックの `notes` で知らせる
- 「フォルダへ移す」の段 3 で根から消すファイルのバイトは、メモリに持たず `WGE_DATA/switch-removed/<n>/` に移してから消す（移し方は下の `move()` の行）。成功したとき・戻し終えたときに消し、戻せなかったときは残す（`errors` に出る）。前の失敗の残りがあれば `<n>-old-<UTC の時刻>` に名前を変えてから使う
- 失敗時の戻しで `redirects` の `stub`・`stub_sha` は戻さない。エディションを使うサーバーでは転送を出さず（redirects.md §6、状態 `edition`）、根でもフォルダでも案内ページを書かないので、記録とバイトが食い違わない（フォルダ式はエディションを使うサーバーにしか無い）
- フォルダ式の切り替えで、トップの 1 枚が無い（`state` が `missing`）ときは、事前チェックの `notes` と切り替えのあとの画面の文を「書き換えられています」ではなく「index.html がありません。『転送先を変更』で置き直せます」にする（置かない動きは今のまま）
- 「フォルダへ移す」で、書き直してもフォルダに無い台帳とブログの道（エディションになる前に書いたブログのカテゴリー・タグのページと一覧の 2 ページ目以降。エディションでは書かない）は、止めずに根へそのまま残す（推奨で決定。止めると運営者に打つ手が無いため）。根から消さず、案内ページも置かず、台帳の行を外してフォルダの `sitemap.xml` に載せない（記録の `left` に道・`page`・SHA-256）。事前チェックは `Api::filesNotWritten()` で `stubs` から外し `notes` で知らせる。取り消しでは、バイトが記録のままのものだけ台帳の行を戻してから根に書き直す（取り消しの失敗時の戻しでも根から消さない）
- ディスクの空きが少ないとき（ENOSPC）も壊さないよう、「フォルダへ移す」の段 3 で根から消すファイル（台帳・ブログ・`sitemap.xml`・`retire`）と、失敗時の戻しで根へ戻すファイル（それと `<folder>/media/` から根へ戻す画像）は、`move()` で移す: まずハードリンクを作って元を消す（同じファイルシステムなら空きが要らず、バイトを写さない）。リンクできないときだけ、写して SHA-256 で確かめてから元を消す。PHP の `rename()` は使わない（別のファイルシステムのあいだでは確かめずに写すため）。`keep()` は写しか確かめに失敗したら写し先を消してから例外にする（半端な控えも、根の半端なページも残さない）。戻しの書き戻しは 1 件の失敗で止めずに残りを続け、戻せなかったものがあれば、画像を根へ戻し終えたうえで `<folder>/` を消して空きを作ってから、もう一度だけ試す（画像が戻らなければ今までどおりフォルダを残し、試し直さない）。同じ考えで、取り消しの失敗時の戻しのフォルダの書き直しは根のファイルを消したあとに、フォルダ式の切り替えの失敗時の戻しの準備中の書き直しは新しいフォルダを消したあとに、失敗していればもう一度試す。試験の差し込みは環境変数 `WGE_TEST_SWITCH_IO`（`link`: ハードリンクを断る、`copy:<k>`: k 回目の写しを半分書いて失敗させる）
