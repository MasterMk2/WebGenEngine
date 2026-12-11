# WordPress から取り込む主要プラグインの調査（2026-12-12）

要件定義（`docs/requirements.md`）の「主要プラグインのデータ移行」の行にある「対象の選定は利用状況を調べて決める」に答えるための調査メモ（v1 の残りの表の B12）。

- 今、データを取り込めるのは Yoast SEO・Contact Form 7・ACF の 3 つ（wp-plugin-data.md）
- ほかのプラグインの値（投稿のカスタムフィールド）は、インポートの報告で「カスタムフィールド」として名前と数を出すだけになる（`report.others.customFields`）
- この文書の推奨は**推奨**で、決めたことではない。何を実装するかは持ち主が決める

## 0. 調べ方と確度

- 調べた日：2026-12-12（日本時間）。WordPress.org の数は、Plugin Directory の公開の API（`plugin_information`）で 2026-12-12 04:38（日本時間）に取った
- 有効インストール数は、WordPress.org が丸めた**世界全体**の数（「200 万以上」の形）。国ごとの内訳は公開されていない
- 国内の手がかりは 4 つ
  - WPカタログ：国内の WordPress サイト約 34.7 万件のトップページと REST API の一覧から数えた、プラグインごとの「使われていることを確認できたサイトの数」（下限。2026 年 10 月のデータ）
  - WP-Search：国内のサイト（発表では 8 万以上）から集計したプラグインの国内シェア。記事の公開は 2026-01-14 だが、表の注は「2025年1月」で、どちらの時点の数かははっきりしない。分母と数え方の詳細は公開されていない
  - 開発元が国内か（作者・説明が日本語か）
  - 国内のレンタルサーバー・制作会社の記事
- **観測の限界：** トップページと REST API から数える方法では、管理画面だけで動くもの（ACF・CPT UI・Smart Custom Fields など）は数えられない。フォームのプラグインも、フォームを置いたページにしか痕跡が出ないので少なく出る。これらは WordPress.org の数と国内の手がかりで判断した
- データの持ち方は、開発元の文書と公開の記事によった。**プラグインのファイル（zip・ソース）は取得していない。** WordPress を動かしての確認もしていない
- 国内の実測は、ほぼ WPカタログ 1 つに依っている（WP-Search は分母と時点が分からず、Nurevo は制作会社のサイトだけ）

| 印 | 確度 |
|---|---|
| ◎ | WordPress.org の公開の API・開発元の文書。本文を取得して読んだ |
| ○ | 方法を書いた第三者の調査（WPカタログ・WP-Search・Nurevo）。WPカタログの SEO の記事は 181 行のうち 120 行、WP-Search の記事は 385 行のうち 160 行（上位 30 の表まで）を読んだ |
| △ | 第三者の記事。**多くは検索結果の抜粋だけで、本文を読んでいない**（ラッコサーバーの記事だけは本文の一部を読んだ） |
| 推測 | 上から読み取ったもので、明記はない |

## 1. 結論（推奨の要約）

次に足すべき順の**推奨**。理由は §3。

1. **All in One SEO**（タイトル・説明文・noindex・canonical）：国内で最も多い SEO プラグイン（SEO プラグインを確認できたサイトの 60.5%）○。受け皿は Yoast SEO と同じ。データは独自の表で WXR に入らないため、移行用プラグインに書き出しを足す
2. **SEO SIMPLE PACK**：国内の SEO プラグインの 3 位（16.3%）で、SWELL のサイトの 72.6% が使う ○。投稿ごとの値は投稿のカスタムフィールド（`ssp_meta_*`）△。受け皿は 1 と同じ
3. **登録済みの投稿タイプの定義の書き出し**（CPT UI を含む）：CPT UI だけで 100 万以上 ◎。カスタム投稿タイプの名前・一覧の有無・アドレスを、WordPress 自身から読んで書き出し、今の ACF の取り込み（データの種類の名前と一覧のページの場所）に渡す。CPT UI の設定を読むのではなく、どのプラグインやコードで作った型も同じ扱いにする。小さい
4. **MW WP Form**：国産、20 万以上 ◎。2023 年に開発が終わり、今は脆弱性の修正だけが続いている ◎。乗り換えが必要なサイトが多く、移行先として WGE を選ぶ理由になる。ショートコードの形なので、Contact Form 7 の当て方（D2）を流用できる見込み（推測）
5. **Smart Custom Fields**：国産、5 万以上 ◎。値は投稿のカスタムフィールド、定義は投稿 △。受け皿は ACF と同じ（データの種類・記事の表）
6. **Snow Monkey Forms**：国産、3 万以上 ◎。MW WP Form の保守を引き継いだ会社が、MW WP Form の作者の後継プラグインとして乗り換え先に挙げている ◎。フォームはブロックで作る
7. **Redirection**（転送の一覧）：200 万以上 ◎、国内シェア 2.2% ○。WGE の転送にそのまま入る。データは独自の表 ◎
8. **TablePress**（表）と **Polylang**（多言語）：どちらも WXR に入る形で持つ（推測）。WGE の表・対訳に当てられるが、国内の手がかりが弱い

取り込まない（報告だけ）とするもの：ページビルダー（Elementor など）、会員制のプラグイン、ほかのフォーム（WPForms など）、送信内容を保存するもの、ほかの SEO（Rank Math など）、EC（WooCommerce・Welcart）、表示や運用だけのプラグイン（§4）。本文にショートコードを残すもの（Rinker・目次など）は B10 に引き継ぐ（§4）。

## 2. 一覧表

有効インストール数は 2026-12-12 の WordPress.org の値 ◎。国内の数は WPカタログ（2026 年 10 月、確認できたサイト数）または WP-Search（2026 年 1 月、国内シェア）○。

### 2.1 SEO

| プラグイン（slug） | 有効インストール数 | 国内の手がかり | データの持ち方 | WGE で |
|---|---|---|---|---|
| Yoast SEO（`wordpress-seo`） | 1,000 万以上 | 確認できたサイト 36,412（SEO プラグインのうち 21.1%）○ | 投稿のカスタムフィールド（`_yoast_wpseo_*`）と独自の表 | **取り込み済み**（`plugins/yoast.json`） |
| All in One SEO（`all-in-one-seo-pack`） | 200 万以上 | 確認できたサイト 104,278（60.5%）○。国内シェア 4.6%（全プラグインで 2 位）○ | 投稿と分類の値は独自の表 `aioseo_posts`・`aioseo_terms` ◎。REST API に、計算済みの値を `aioseo_head_json` で出す ◎ | 推奨 1 |
| SEO SIMPLE PACK（`seo-simple-pack`、国産） | 10 万以上 | 確認できたサイト 28,081（16.3%）。SWELL のサイトでは 72.6% ○ | 投稿のカスタムフィールド `ssp_meta_title`・`ssp_meta_description`・`ssp_meta_robots`・`ssp_meta_canonical`・`ssp_meta_image`・`ssp_meta_keyword` △ | 推奨 2 |
| Rank Math SEO（`seo-by-rank-math`） | 400 万以上 | 確認できたサイト 3,907（2.3%）○ | 投稿のカスタムフィールド（推測） | あと |
| SEOPress（`wp-seopress`） | 30 万以上 | 365（0.2%）○ | — | 報告だけ |
| The SEO Framework（`autodescription`） | 20 万以上 | 204（0.1%）○ | — | 報告だけ |

### 2.2 フォーム

| プラグイン（slug） | 有効インストール数 | 国内の手がかり | データの持ち方 | WGE で |
|---|---|---|---|---|
| Contact Form 7（`contact-form-7`、国産） | 1,000 万以上 | 国内シェア 8.2%（全プラグインで 1 位）○ | フォームは投稿、設定は投稿のカスタムフィールド | **取り込み済み**（`plugins/cf7.json`） |
| MW WP Form（`mw-wp-form`、国産） | 20 万以上 | 国産。2023 年に開発終了、同年から別の会社が脆弱性の修正だけを続け、乗り換えを勧めている ◎ | ショートコード（`[mwform_text]` など）でフォームを作る ◎。フォームは投稿（推測）。問い合わせを保存する設定では、フォームごとの投稿タイプ（`mwf_<番号>`）に入る △ | 推奨 4 |
| Snow Monkey Forms（`snow-monkey-forms`、国産） | 3 万以上 | MW WP Form の保守元が、作者の後継プラグインとして案内 ◎ | ブロックエディターで作るフォーム ◎。設定は投稿のカスタムフィールド（公式フォーラムの回答の抜粋）△ | 推奨 6 |
| WPForms（`wpforms-lite`） | 500 万以上 | 国内シェア 0.6% ○ | — | 報告だけ |
| Fluent Forms（`fluentform`） | 80 万以上 | 上位 30 に無い ○ | — | 報告だけ |
| Forminator（`forminator`） | 60 万以上 | 同上 | — | 報告だけ |
| Ninja Forms（`ninja-forms`） | 50 万以上 | 同上 | — | 報告だけ |
| Formidable Forms（`formidable`） | 30 万以上 | 同上 | — | 報告だけ |
| Flamingo（`flamingo`）・CFDB7（`contact-form-cfdb7`） | 80 万以上・60 万以上 | — | 送信された内容の保存 | 移さない（個人情報） |

### 2.3 カスタムフィールドと投稿タイプ

トップページからは数えられない（管理画面だけで動く）。

| プラグイン（slug） | 有効インストール数 | 国内の手がかり | データの持ち方 | WGE で |
|---|---|---|---|---|
| Advanced Custom Fields（`advanced-custom-fields`） | 200 万以上（作者は WP Engine）◎ | 国内のレンタルサーバーの記事でも定番 △ | 値は投稿のカスタムフィールド、定義は投稿 | **取り込み済み**（`plugins/acf.json`） |
| Secure Custom Fields（`secure-custom-fields`） | 10 万以上（作者は WordPress.org）◎ | 国内の記事で ACF と並べて紹介 △ | ACF から分かれたもの（推測：ACF と同じ形） | 今の ACF の道で動くかを確かめる（推測） |
| Custom Post Type UI（`custom-post-type-ui`） | 100 万以上 | — | 型と分類の定義は設定（`cptui_post_types`・`cptui_taxonomies`）△で、WordPress に登録される。投稿そのものはふつうの投稿で WXR に入る | 推奨 3（登録済みの投稿タイプとして） |
| Custom Field Template（`custom-field-template`、国産） | 3 万以上 | 国産の古い定番 | — | 報告だけ（投稿のカスタムフィールドとして名前と数は出る） |
| Smart Custom Fields（`smart-custom-fields`、国産） | 5 万以上 | 国内の記事で国産の選択肢として紹介。2026 年 7 月にも保守が続いている △ | 定義は投稿タイプ `smart-custom-fields` の投稿と、その投稿のカスタムフィールド `smart-cf-setting` △。値は投稿のカスタムフィールド（チェックボックスなどは同じ鍵の複数の行）△ | 推奨 5 |
| Meta Box（`meta-box`） | 50 万以上 | — | — | あと |
| Pods（`pods`） | 10 万以上 | — | — | 報告だけ |
| Custom Post Type Permalinks（`custom-post-type-permalinks`、国産） | 20 万以上 | 国産 | アドレスの形だけ | 何もしない（WXR の `link` で元のアドレスは分かる） |
| Intuitive Custom Post Order（`intuitive-custom-post-order`、国産） | 40 万以上 | 国産 | 並び順を投稿の `menu_order` に書く（推測） | 何もしない（`menu_order` は WXR に入る） |

### 2.4 ページビルダー・ブロック集

| プラグイン（slug） | 有効インストール数 | 国内の手がかり | データの持ち方 | WGE で |
|---|---|---|---|---|
| Elementor（`elementor`） | 1,000 万以上 | 国内シェア 0.9% ○ | ページの形は投稿のカスタムフィールド `_elementor_data`（JSON）△ | 報告だけ（B9） |
| Spectra（`ultimate-addons-for-gutenberg`） | 100 万以上 | — | ブロック（本文） | 報告だけ |
| Kadence Blocks（`kadence-blocks`） | 60 万以上 | — | ブロック | 報告だけ |
| Page Builder by SiteOrigin（`siteorigin-panels`） | 40 万以上 | — | — | 報告だけ |
| VK Blocks（`vk-blocks`、国産） | 10 万以上 | 国内シェア 0.9% ○ | ブロック | 報告だけ（ブロックの変換で扱う） |
| VK All in One Expansion Unit（`vk-all-in-one-expansion-unit`、国産） | 10 万以上 | 国内シェア 0.9% ○ | — | 報告だけ |
| Snow Monkey Blocks（`snow-monkey-blocks`、国産） | 3 万以上 | — | ブロック | 報告だけ |
| GenerateBlocks・Stackable・Beaver Builder | 20 万・10 万・10 万以上 | — | — | 報告だけ |

### 2.5 多言語

| プラグイン（slug） | 有効インストール数 | 国内の手がかり | データの持ち方 | WGE で |
|---|---|---|---|---|
| Polylang（`polylang`） | 90 万以上 | — | 言語と対訳の組は WordPress の分類（`language`・`post_translations`）で持つ（第三者の記事の抜粋）△ | 推奨 8（WXR に入る見込み。推測） |
| TranslatePress（`translatepress-multilingual`） | 40 万以上 | — | — | 報告だけ |
| Weglot（`weglot`） | 5 万以上 | — | 翻訳は外部のサービス | 報告だけ |
| Bogo（`bogo`、国産） | 1 万以上 | Contact Form 7 と同じ開発元 | — | 報告だけ |
| WPML | WordPress.org に無い | — | — | 報告だけ |

### 2.6 会員・その他

| プラグイン（slug） | 有効インストール数 | 国内の手がかり | データの持ち方 | WGE で |
|---|---|---|---|---|
| Redirection（`redirection`） | 200 万以上 | 国内シェア 2.2% ○ | 独自の表 `redirection_items` など 4 つ ◎ | 推奨 7 |
| TablePress（`tablepress`） | 60 万以上 | — | 表は投稿タイプ `tablepress_table` の投稿で、本文が行の JSON △ | 推奨 8 |
| Ultimate Member・Members・WP-Members・Simple Membership | 20 万・30 万・5 万・4 万以上 | — | 利用者と見せる範囲の設定 | 報告だけ（§4） |
| Table of Contents Plus・Easy Table of Contents | 20 万・60 万以上 | TOC+ は国内シェア 1.1% ○ | 設定とショートコード | 報告だけ |
| Rinker（国産、WordPress.org に無い） | —（WordPress.org に無いので数が無い） | 国内シェア 0.6%（上位 30 の 30 位）○ | 商品の情報を持ち、本文にショートコードで置く（推測） | 報告だけ（B10 へ。§4） |
| Pochipp（`pochipp`、国産） | 3 万以上 | — | 同じく商品のリンク（推測） | 報告だけ（B10 へ） |
| WooCommerce（`woocommerce`） | 700 万以上 | — | 商品・注文・顧客（独自の表を含む） | 報告だけ（WGE に EC は無い） |
| Welcart（`usc-e-shop`、国産） | 1 万以上 | 国産の EC | 同上 | 報告だけ |
| XML Sitemap Generator for Google・Site Kit・Akismet・SiteGuard（国産）・WP Multibyte Patch（国産）など | 100 万以上など | 国内シェアの上位 ○ | 内容のデータは持たない | 何もしない |

## 3. 取り込む対象の推奨（順番と理由）

推奨の物差し：国内で使われている数、WGE に受け皿があるか（新しい部品を作らずに済むか）、移さないと失うもの、手間。

1. **All in One SEO**
   - 国内の SEO プラグインで最も多い（確認できたサイト 104,278 件。Yoast SEO の約 2.9 倍）○。制作会社の自社サイト 2,295 件でも 35.2% で 1 位 ○
   - 受け皿は Yoast SEO と同じ（ページの説明文・検索結果の題名・noindex・canonical）。移行用プラグインが今 Yoast で書く `plugins/yoast.json` と同じ形で書けば、サーバーの読み方はほとんど変えずに済む見込み（推測）
   - データは独自の表で WXR に入らない ◎。計算済みの値は REST API の `aioseo_head_json` で取れる ◎ので、移行用プラグインはそれと同じ値を書き出す
2. **SEO SIMPLE PACK**
   - 国内 3 位、SWELL のサイトの 72.6% ○（SWELL は WP-Search の 2026 年の国内テーマのシェアで 1 位 ○。開発元はどちらも LOOS）。国内に偏ったプラグイン
   - WPカタログ自身が、SEO SIMPLE PACK は HTML のコメントでしか数えられず少なめに出ると書いている ○。WP-Search の国内シェアでは Yoast SEO より上（1.9% と 1.5%）○
   - 投稿ごとの値は投稿のカスタムフィールドで、WXR に入る（推測）。ただし空の項目はサイトの設定（題名の形など）から作られるので、出力どおりの値にするには移行用プラグインで計算して書くほうが確実（推測）。受け皿は 1 と同じ
3. **登録済みの投稿タイプの定義の書き出し**（CPT UI を含む）
   - CPT UI だけで 100 万以上 ◎。ACF を使わずに CPT UI やテーマ・コードでカスタム投稿タイプを作るサイトは多い（推測）
   - 今の様子（このリポジトリで確かめた）：移行用プラグインは、書き出す投稿タイプを `get_post_types( array( 'can_export' => true ) )` で選ぶが、型の名前や一覧の有無は書き出していない。名前と一覧のアドレスを書き出すのは、ACF で作った投稿タイプ（`plugins/acf.json` の `postTypes`）だけ。サーバーの要約（`ImportData::summary`）の `label` は空で、`archive` は無い。核（`acf-core.mjs` の `readSummary`）には `label`・`archive` の受け口がある
   - そのため、ACF で作っていない投稿タイプは、データの種類の名前が投稿タイプの英字の名前から作られ、一覧のページの場所も `/<スラッグ>/` の推測（`known: false`）になる（wp-plugin-data.md §9）
   - 推奨：CPT UI の設定（`cptui_post_types`）を読むのではなく、移行用プラグインが WordPress に登録済みの投稿タイプの定義（`get_post_type_object` の名前・`has_archive`・`rewrite` のスラッグ）を書き出し、要約の `label`・`archive` に入れる。CPT UI・テーマ・コード・Pods などで作った型が同じ扱いになる。小さい（推測）
4. **MW WP Form**
   - 国産で 20 万以上 ◎、作者が国内の人。2023 年に開発が終わり、今の保守元も乗り換えを勧めている ◎。「MW WP Form をやめたい」サイトが WGE へ移る理由になる
   - ショートコードでフォームを作る形 ◎は Contact Form 7 と同じなので、D2 の「タグ → WGE のフォームの部品」の当て方と報告を流用できる見込み（推測）。確認画面・問い合わせ番号など、WGE のフォームに無いものは報告
   - 保存された問い合わせ（`mwf_<番号>` の投稿 △）は個人情報なので移さない。WXR に入っていたら、件数だけを報告する（推奨）
5. **Smart Custom Fields**
   - 国産で 5 万以上 ◎。CPT UI と組んで使う形が国内の記事に多い △
   - 値は投稿のカスタムフィールドで WXR に入る。定義も投稿（`smart-custom-fields`）とそのカスタムフィールド（`smart-cf-setting`）△なので、WXR に入る見込み（推測）。受け皿は ACF と同じ（データの種類・記事の表）で、核の当て方（`acf-core.mjs`）を流用できる見込み（推測）
6. **Snow Monkey Forms**
   - 国産で 3 万以上 ◎。MW WP Form の保守を引き継いだ会社が、作者の後継プラグインとして乗り換え先に挙げる ◎ので、これから増える見込み（推測）
   - ブロックで作るフォーム ◎。ブロックの変換（WpContent）とフォームの受け皿（D2）の両方に関わる
7. **Redirection**
   - 世界で 200 万以上 ◎、国内シェア 2.2%（全プラグインで 6 位）○。転送を移さないと、検索結果や外からのリンクが 404 になる
   - 受け皿は WGE の転送（Redirects）。データは独自の表 ◎で WXR に入らないので、移行用プラグインで書き出す
8. **TablePress と Polylang**
   - TablePress（60 万以上）：表は投稿の JSON △で、WGE の表（Table）に当てられる。本文の `[table id=… /]` の置き換えに、表の番号と投稿の対応（設定）が要る（推測）
   - Polylang（90 万以上）：言語と対訳の組は分類 △なので WXR に入る見込み（推測）。WGE の対訳（i18n）は言語が 2 つまでなので、その縛りと合わせて考える
   - どちらも国内の手がかりが弱いので、上の 7 つのあとに、利用者の声で決める（推奨）

**Secure Custom Fields（ACF から分かれたもの）** は、今の ACF の道（`acf_get_field_groups` があれば `plugins/acf.json` を書く）で動く見込み（推測）。新しい対象ではなく、確かめるだけでよい（推奨）。

## 4. 取り込まない（報告だけ）とするもの

報告の形は今の「カスタムフィールド」「ほかの投稿タイプ」の一覧と同じでよい（推奨）。下の 2 つは、移さないと困ることを報告で強く言う。

- **会員制のプラグイン**（Ultimate Member・Members・WP-Members・Simple Membership など）：WGE には会員の機能が無い。会員だけに見せていたページが、WGE ではだれにでも見えるページになりうる。**見せる範囲を絞っていたページがあれば、インポートの報告で警告する**（推奨）
- **ページビルダー**（Elementor・SiteOrigin・Beaver Builder など）：ページの形はビルダー独自のデータ（Elementor は `_elementor_data` の JSON △）。WGE は本文（`post_content`）を変換するので、見た目は再現できない。検出して報告する（v1 の残りの表の B9）
- **ほかのフォーム**（WPForms・Fluent Forms・Ninja Forms・Formidable・Forminator）：世界では多いが国内では少ない（WPForms で国内シェア 0.6% ○）。フォームを置いたページに「移せないフォームがあった」と報告
- **送信内容の保存**（Flamingo・CFDB7・MW WP Form のデータベース保存）：個人情報。移さない
- **ほかの SEO**（Rank Math・SEOPress・The SEO Framework）：国内で少ない（Rank Math で 2.3% ○）。Rank Math は、要望があれば 1・2 と同じ受け皿で足せる（推測）
- **ブロック集**（Spectra・Kadence Blocks・VK Blocks・Snow Monkey Blocks・GenerateBlocks など）：本文のブロックとして、今のブロックの変換で扱えるものは扱い、ほかは報告（今の動きのまま）
- **多言語のうち Polylang 以外**（TranslatePress・Weglot・Bogo・WPML）：翻訳を独自の表や外部のサービスに持つもの、利用の少ないもの
- **目次**（Table of Contents Plus・Easy Table of Contents）：本文のショートコード（`[toc]` など）は報告
- **内容を持たないもの**（サイトマップ・キャッシュ・セキュリティ・アクセス解析・スパム対策・WP Multibyte Patch・Classic Editor など）：WGE に同じ働きがあるか、要らない。報告も要らない（推奨）
- **EC**（WooCommerce・Welcart）：WGE に EC は無い。商品のページは投稿として入るが、カートと注文は移らないことを報告する

**B10（国内のテーマ・プラグインのショートコード）への引き継ぎ：** 本文にショートコードを残すプラグインは、データを移さなくても、変換で本文に残る記号の扱いが要る。この調査で見つかったものは次のとおり。どれも国内シェアの上位か国産（○・◎）

- 商品のリンク：Rinker（国内シェア 0.6% ○、WordPress.org に無い）、Pochipp（3 万以上 ◎）
- 目次：Table of Contents Plus（国内シェア 1.1% ○）、Easy Table of Contents
- 表とフォーム：TablePress（`[table id=… /]`）、MW WP Form（`[mwform_formkey key="…"]`）。Contact Form 7 のショートコードは取り込み済み
- 書き方の正確な形は調べていない（推測を含む）

## 5. 確かめられなかったこと

- **国内の実数：** 管理画面だけで動くもの（ACF・Secure Custom Fields・CPT UI・Smart Custom Fields・Meta Box）と、フォームのページにしか出ないもの（MW WP Form・Snow Monkey Forms など）は、公開の調査では数えられていない。順番は WordPress.org の数・国産かどうか・国内の記事で付けた
- **WP-Search の数え方：** 「国内シェア」の分母と、どのページを見たかは公開されていない。時点も、記事の公開（2026-01-14）と表の注（2025 年 1 月）で食い違う
- **サイトの種類の別：** 依頼は企業サイト・ブログ・小規模メディアを挙げたが、種類ごとには分けていない（公開の調査に種類の別が無い）。テーマ別の傾向（SWELL のサイトでは SEO SIMPLE PACK が多い）だけを使った
- **国内の実測の偏り：** 国内の実測は、ほぼ WPカタログ 1 つに依る
- **データの持ち方：** 開発元の文書と公開の記事によった。プラグインのファイルは取得しておらず、WordPress を動かしての確認もしていない。特に次は推測
  - MW WP Form のフォームが投稿（投稿タイプ `mw-wp-form`）であること（公式マニュアルのフックの名前からの推測）
  - Smart Custom Fields・MW WP Form・Snow Monkey Forms・TablePress の投稿タイプが、WordPress の標準のエクスポート（WXR）に入るか（投稿タイプの `can_export` による）
  - SEO SIMPLE PACK の空の項目が、出力でどう作られるか
- **All in One SEO の古い版（v3）：** 投稿のカスタムフィールドに持っていた値（`_aioseop_*`）が、今のサイトに残っているかは見ていない
- **Secure Custom Fields：** 今の ACF の取り込みで動くかは試していない
- **会員制のプラグイン：** 見せる範囲の設定をどこに持つかは調べていない

## 6. 出典

WordPress.org（2026-12-12 に取得）

- Plugin Directory の API：`https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=<slug>`（§2 の有効インストール数・作者）
- SEO SIMPLE PACK：https://wordpress.org/plugins/seo-simple-pack/
- Snow Monkey Forms：https://ja.wordpress.org/plugins/snow-monkey-forms/
- Smart Custom Fields：https://wordpress.org/plugins/smart-custom-fields/
- Custom Post Type UI：https://wordpress.org/plugins/custom-post-type-ui/

開発元の文書

- All in One SEO の独自の表（`aioseo_posts`・`aioseo_terms`）：https://aioseo.com/docs/localizing-aioseo-data-via-the-translations-api
- All in One SEO の REST API（`aioseo_head_json`）：https://aioseo.com/docs/fetching-updating-aioseo-data-via-the-wordpress-rest-api/
- MW WP Form のマニュアル（開発停止の告知、データベース機能、ショートコード）：https://mw-wp-form.web-soudan.co.jp/manual/database 、https://mw-wp-form.web-soudan.co.jp/manual/shortcode/
- MW WP Form の保守の引き継ぎ（2023-09）：https://web-soudan.co.jp/topics/4230
- MW WP Form の PHP の対応と乗り換えの勧め（Snow Monkey Forms を例示）：https://web-soudan.co.jp/topics/4722/
- Redirection の表：https://redirection.me/developer/database/

国内の調査（○）

- WPカタログ「国内の WordPress SEO プラグイン シェアランキング」（2026 年 10 月のデータ）：https://wpcatalog.jp/reports/plugin-seo-share/
- WPカタログ「記事の一覧」（調べ方の説明、国内の利用数の数え方）：https://wpcatalog.jp/reports/ 、https://wpcatalog.jp/vulnerabilities/
- WP-Search「WordPress プラグイン人気シェアランキング【日本/海外】」（2026 年 1 月）：https://wp-search.org/ja/blog/wordpress-plugin-share-ranking/
- 同じ調査の発表（PR TIMES）：https://prtimes.jp/main/html/rd/p/000000006.000154347.html
- Nurevo「SEO プラグイン別の AI 検索対応調査」（制作会社のサイト）：https://nurevo.jp/ja/guide/research-wordpress-seo-plugins-2026

記事（△）

- SEO SIMPLE PACK のカスタムフィールドの鍵：https://amanaut.co.jp/blog/seo-simple-pack/ 、https://motoki-design.co.jp/wordpress/seo-simple-pack-rest-api
- CPT UI の設定の名前：https://wp-masquerade.com/features/camouflaged-plugins/custom-post-type-ui
- MW WP Form の開発終了の経緯：https://cubrick.co.jp/tech_blog/mw-wp-form-end-of-development/
- MW WP Form の保存先の投稿タイプ（`mwf_<番号>`）：https://securavita.net/mw-wp-form-data-order-name
- Snow Monkey Forms の設定の保存先（公式フォーラムの回答の抜粋）：https://snow-monkey.2inc.org/forums/topic/snow-monkey-forms-%E3%83%95%E3%82%A9%E3%83%BC%E3%83%A0%E8%A8%AD%E5%AE%9A%E3%81%8C%E4%BF%9D%E5%AD%98%E3%81%95%E3%82%8C%E3%81%AA%E3%81%84/
- Smart Custom Fields の定義の保存先：https://teratail.com/questions/126420 。値の持ち方：https://b-risk.jp/blog/2020/10/smart-custom-fields/
- カスタムフィールドのプラグインの比較（ラッコサーバー、2026 年 7 月時点の保守の状況）：https://rakkoserver.com/plus/wordpress-custom-field-plugin-recommend/
- Elementor の `_elementor_data`：https://datacram.com/wordpress-to-nextjs/elementor-to-nextjs
- Polylang の対訳の持ち方：https://epicwpsolutions.com/how-polylang-stores-translations-in-database
- TablePress の保存先：https://metabox.io/use-tablepress-meta-box-page-templates 、https://lightscend.co.jp/wordpress/tablepress-guide/
