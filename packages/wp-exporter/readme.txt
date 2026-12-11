=== WebGenEngine Exporter ===
Contributors: webgenengine
Tags: export, migration, webgenengine
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: MIT
License URI: https://opensource.org/licenses/MIT

WordPress のサイトを WebGenEngine に移すための zip ファイルをエクスポートします。

== Description ==

「ツール → WebGenEngine へエクスポート」で、次のものを 1 つの zip ファイルにまとめます。

* 本文: WordPress のエクスポートファイル（WXR）。記事が多いサイトでは複数に分けます
* テーマの見た目: 代表的なページ（トップページ・投稿・固定ページ・一覧ページ）を管理画面の中で開き、幅 1280px と 375px で測った結果
* サイトの設定・メニュー・ウィジェット
* 主要プラグインのデータ（有効なときだけ）: Yoast SEO・All in One SEO・Contact Form 7・Advanced Custom Fields

作成した zip は、WebGenEngine の「WordPress からインポート」で読み込みます。

このプラグインは、どこにもデータを送信しません。zip はダウンロードするだけです。

= 個人情報 =

zip には、WordPress の「ツール → エクスポート」と同じく、コメントを書いた人のメールアドレスと IP アドレス、作成者のメールアドレスが含まれます。Contact Form 7 の通知の宛先と差出人も含まれます。取り扱いに注意し、インポートが終わったら削除してください。WebGenEngine は、コメントと、メールアドレス・IP アドレスをインポートしません。

画像などのメディアのファイルは zip に含まれません。テーマの設定とウィジェットの設定は、見た目に使う WordPress 本体の項目だけを含めます。

測定するページは、ログインしていない人が見る形で表示して測ります。ただし、ログインしている人に合わせて表示を変えるプラグインがあると、管理者向けの表示が混じることがあります（ブラウザはログインの Cookie を送るため、それを直接読むプラグインからは隠せません）。

= 一時ファイル =

エクスポートの途中のファイルは、WordPress の一時フォルダに、Web から読めない形（先頭で止まる .php）で、暗号化して置きます（PHP の sodium。無ければ WordPress に入っている sodium_compat）。鍵はデータベースに置き、一時フォルダには置きません。zip ファイルはサーバーに置かず、ダウンロードのときに作ります。途中のファイルは、ダウンロードしたとき、エクスポートが失敗したとき・画面を閉じたとき、1 時間たったとき、プラグインを無効にしたとき・削除したときに削除します。

WordPress の一時フォルダがサイトの公開フォルダ（wp-content など）の中にあるときは、wp-config.php の WP_TEMP_DIR で、公開されない場所を指定することをお勧めします。

== Installation ==

1. GitHub のリリースから zip ファイルをダウンロードします
2. WordPress の「プラグイン → 新規追加 → プラグインのアップロード」でアップロードし、有効にします
3. 「ツール → WebGenEngine へエクスポート」を開きます

管理者（「エクスポート」と「設定の管理」の権限があるユーザー）だけが使えます。

== Changelog ==

= 0.1.0 =
* 最初の版（試験提供）
