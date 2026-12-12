<?php
/**
 * Synthetic content of the WordPress the migration plugin is tested in (run-wp.sh), made up by hand: a
 * shop's pages and posts, a category and a tag, a comment (from example.com, from a documentation IP),
 * a logo and a featured image, two menus, widgets of three kinds, a reusable block, two more users
 * (an editor, and a role that may export but not manage options), and, when their plugins are active:
 * Contact Form 7's forms (one in the page 連絡先 by its shortcode; one of every core tag, its second mail on,
 * for the page お問い合わせフォーム), Yoast's title and description of a post, an ACF field group on the
 * posts, and ACF's own post type (product) and taxonomy (product_cat) with a group of the free version's
 * kinds on it and two items with their values (WGE's import is tried with them: wge-import.sh).
 *
 * Run with WP-CLI: wp eval-file seed.php <editor's password> <exporter's password> [more posts] [bases]
 * Prints the ids made, as JSON. "bases" (run-wp.sh's WGE_TEST_BASES=1): the categories at /topics/ and the
 * tags at /label/, as the permalink screen sets them (docs/design/redirects.md §2.2).
 *
 * @package WGE_Exporter
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited

$wge_args  = isset( $args ) && is_array( $args ) ? $args : array();
$wge_out   = array();
$wge_block = static function ( $text ) {
	return "<!-- wp:paragraph -->\n<p>" . $text . "</p>\n<!-- /wp:paragraph -->";
};

global $wp_rewrite;
$wp_rewrite->set_permalink_structure( '/%year%/%monthnum%/%postname%/' );
if ( 'bases' === ( $wge_args[3] ?? '' ) ) {
	// As the permalink screen saves them (wp-admin/options-permalink.php: a leading "/").
	$wp_rewrite->set_category_base( '/topics' );
	$wp_rewrite->set_tag_base( '/label' );
	$wge_out['bases'] = array( 'category' => '/topics/', 'tag' => '/label/' );
}
update_option( 'blogdescription', '町の小さなお店です' );
update_option( 'timezone_string', 'Asia/Tokyo' );
update_option( 'posts_per_page', 6 );

// Users.
add_role( 'exporter', 'Exporter', array( 'read' => true, 'export' => true ) );
$wge_out['editor']   = wp_insert_user( array( 'user_login' => 'editor', 'user_pass' => (string) $wge_args[0], 'user_email' => 'editor@example.com', 'role' => 'editor', 'display_name' => '編集者' ) );
$wge_out['exporter'] = wp_insert_user( array( 'user_login' => 'exporter', 'user_pass' => (string) $wge_args[1], 'user_email' => 'exporter@example.com', 'role' => 'exporter' ) );
wp_update_user( array( 'ID' => 1, 'display_name' => '店主' ) );

// Terms.
$wge_news = wp_insert_term( 'お知らせ', 'category', array( 'slug' => 'news' ) );
$wge_news = is_wp_error( $wge_news ) ? (int) $wge_news->get_error_data() : (int) $wge_news['term_id'];
wp_insert_term( '冬', 'post_tag', array( 'slug' => 'winter' ) );

// An image, attached (no image library needed: its size is said).
$wge_image = static function ( $name, $parent ) {
	$png  = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	$file = wp_upload_bits( $name, null, $png );
	$id   = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/png',
			'post_title'     => preg_replace( '/\.png$/', '', $name ),
			'post_status'    => 'inherit',
		),
		$file['file'],
		$parent
	);
	wp_update_attachment_metadata( $id, array( 'width' => 1, 'height' => 1, 'file' => _wp_relative_upload_path( $file['file'] ) ) );
	update_post_meta( $id, '_wp_attachment_image_alt', '合成の画像' );
	return $id;
};

// Pages.
$wge_page = static function ( $title, $name, $content, $parent = 0 ) {
	return wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => $title,
			'post_name'    => $name,
			'post_content' => $content,
			'post_parent'  => $parent,
		)
	);
};
$wge_out['top']     = $wge_page( 'トップ', 'top', "<!-- wp:heading {\"textAlign\":\"center\"} -->\n<h2 class=\"wp-block-heading has-text-align-center\">ようこそ</h2>\n<!-- /wp:heading -->\n\n" . $wge_block( '合成の商店は、町の小さなお店です。季節の品をそろえています。' ) );
$wge_out['company'] = $wge_page( '会社概要', 'company', $wge_block( '合成の商店は 2016 年に開いた、町の小さなお店です。' ) );
$wge_out['access']  = $wge_page( 'アクセス', 'access', $wge_block( '駅から歩いて 5 分です。' ), $wge_out['company'] );
$wge_out['blog']    = $wge_page( 'ブログ', 'blog', '' );
$wge_out['contact'] = $wge_page( '連絡先', 'contact', $wge_block( 'お問い合わせはこちらから。' ) );
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $wge_out['top'] );
update_option( 'page_for_posts', $wge_out['blog'] );

// A reusable block.
$wge_out['block'] = wp_insert_post( array( 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => '営業時間', 'post_content' => $wge_block( '営業時間は 10 時から 18 時です。' ) ) );

// Posts: the newest links to the oldest (which the split puts in another file).
$wge_posts = array( 'はじめての記事', '2 つ目の記事', '3 つ目の記事', '4 つ目の記事', '5 つ目の記事', '6 つ目の記事' );
$wge_ids   = array();
foreach ( $wge_posts as $wge_i => $wge_title ) {
	$wge_content = $wge_block( $wge_title . 'の本文です。' ) . "\n\n<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">季節の品</h2>\n<!-- /wp:heading -->\n\n" . $wge_block( '冬は温かい飲み物をそろえています。' );
	if ( $wge_i > 0 ) {
		$wge_content .= "\n\n" . $wge_block( '<a href="' . esc_url( get_permalink( $wge_ids[0] ) ) . '">はじめての記事</a>もご覧ください。' );
	}
	$wge_content    .= "\n\n<!-- wp:block {\"ref\":" . (int) $wge_out['block'] . '} /-->';
	$wge_ids[]       = wp_insert_post(
		array(
			'post_type'     => 'post',
			'post_status'   => 'publish',
			'post_title'    => $wge_title,
			'post_content'  => $wge_content,
			'post_excerpt'  => $wge_title . 'の抜粋です。',
			'post_date'     => sprintf( '2026-12-%02d 10:00:00', $wge_i + 1 ),
			'post_category' => array( $wge_news ),
			'tags_input'    => array( 'winter' ),
		)
	);
}
$wge_out['posts'] = $wge_ids;
$wge_more         = isset( $wge_args[2] ) ? (int) $wge_args[2] : 0;
$wge_out['more']  = $wge_more;
// The large site's posts, put in the tables directly, 250 rows a statement (wp_insert_post() one by one
// takes most of the run's 600 seconds for 5,000): the same columns wp_insert_post() writes for a plain
// published post of the category, with its address made unique by its number.
global $wpdb;
$wge_rows = array();
$wge_flush = static function () use ( &$wge_rows, $wpdb, $wge_news ) {
	if ( array() === $wge_rows ) {
		return;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- each row prepared below.
	$wpdb->query( "INSERT INTO {$wpdb->posts} (post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type, post_mime_type, comment_count) VALUES " . implode( ',', $wge_rows ) );
	$first = (int) $wpdb->insert_id;
	$pairs = array();
	for ( $i = 0; $i < count( $wge_rows ); $i++ ) {
		$pairs[] = $wpdb->prepare( '(%d, %d, 0)', $first + $i, (int) get_term( $wge_news, 'category' )->term_taxonomy_id );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
	$wpdb->query( "INSERT INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id, term_order) VALUES " . implode( ',', $pairs ) );
	$wge_rows = array();
};
for ( $wge_i = 0; $wge_i < $wge_more; $wge_i++ ) {
	$wge_date   = gmdate( 'Y-m-d H:i:s', strtotime( '2020-01-01' ) + $wge_i * 3600 );
	$wge_rows[] = $wpdb->prepare( '(1, %s, %s, %s, %s, \'\', \'publish\', \'open\', \'open\', %s, \'\', \'\', %s, %s, \'\', 0, \'\', 0, \'post\', \'\', 0)', $wge_date, $wge_date, $wge_block( str_repeat( '合成の本文です。', 20 ) ), '合成の記事 ' . ( $wge_i + 1 ), 'wge-more-' . ( $wge_i + 1 ), $wge_date, $wge_date );
	if ( count( $wge_rows ) >= 250 ) {
		$wge_flush();
	}
}
$wge_flush();
if ( $wge_more > 0 ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the addresses WordPress gives, once the ids are known.
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET guid = CONCAT(%s, ID) WHERE guid = '' AND post_name LIKE 'wge-more-%'", home_url( '/?p=' ) ) );
	wp_update_term_count_now( array( (int) get_term( $wge_news, 'category' )->term_taxonomy_id ), 'category' );
	wp_cache_flush();
}
$wge_out['thumbnail'] = $wge_image( 'photo-1.png', $wge_ids[0] );
set_post_thumbnail( $wge_ids[0], $wge_out['thumbnail'] );
$wge_out['logo'] = $wge_image( 'logo.png', 0 );
set_theme_mod( 'custom_logo', $wge_out['logo'] );

// A comment, with the address and IP WordPress's export writes.
$wge_out['comment'] = wp_insert_comment(
	array(
		'comment_post_ID'      => $wge_ids[0],
		'comment_author'       => 'お客さん',
		'comment_author_email' => 'visitor@example.com',
		'comment_author_IP'    => '192.0.2.10',
		'comment_content'      => 'おめでとうございます。',
		'comment_approved'     => 1,
	)
);

// Menus.
$wge_main = wp_create_nav_menu( 'メイン' );
wp_update_nav_menu_item( $wge_main, 0, array( 'menu-item-title' => 'ホーム', 'menu-item-url' => home_url( '/' ), 'menu-item-status' => 'publish', 'menu-item-type' => 'custom' ) );
$wge_item = wp_update_nav_menu_item( $wge_main, 0, array( 'menu-item-object-id' => $wge_out['company'], 'menu-item-object' => 'page', 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish' ) );
wp_update_nav_menu_item( $wge_main, 0, array( 'menu-item-object-id' => $wge_out['access'], 'menu-item-object' => 'page', 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish', 'menu-item-parent-id' => $wge_item ) );
wp_update_nav_menu_item( $wge_main, 0, array( 'menu-item-object-id' => $wge_out['blog'], 'menu-item-object' => 'page', 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish' ) );
wp_update_nav_menu_item( $wge_main, 0, array( 'menu-item-object-id' => $wge_out['contact'], 'menu-item-object' => 'page', 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish' ) );
$wge_footer = wp_create_nav_menu( 'フッター' );
wp_update_nav_menu_item( $wge_footer, 0, array( 'menu-item-object-id' => $wge_out['contact'], 'menu-item-object' => 'page', 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish' ) );
// A custom link of javascript: (WordPress's own screen takes the scheme out when it saves; one written
// by a plugin or an old import is kept): the export writes the item without its address.
$wge_js = wp_update_nav_menu_item( $wge_footer, 0, array( 'menu-item-title' => 'スクリプト', 'menu-item-url' => home_url( '/' ), 'menu-item-status' => 'publish', 'menu-item-type' => 'custom' ) );
update_post_meta( $wge_js, '_menu_item_url', 'javascript:void(0)' );
set_theme_mod( 'nav_menu_locations', array( 'primary' => $wge_main, 'footer' => $wge_footer ) );
$wge_out['menus'] = array( $wge_main, $wge_footer );

// Widgets: a text, the recent posts, a block.
update_option( 'widget_text', array( 2 => array( 'title' => 'お知らせ', 'text' => '年末年始は 12 月 29 日から休みます。', 'filter' => true, 'visual' => true ), '_multiwidget' => 1 ) );
update_option( 'widget_recent-posts', array( 2 => array( 'title' => '最近の投稿', 'number' => 5, 'show_date' => false ), '_multiwidget' => 1 ) );
update_option( 'widget_block', array( 3 => array( 'content' => $wge_block( '営業時間は 10 時から 18 時です。' ) ), '_multiwidget' => 1 ) );
wp_set_sidebars_widgets(
	array(
		'wp_inactive_widgets' => array(),
		'sidebar-1'           => array( 'text-2', 'recent-posts-2' ),
		'footer-1'            => array( 'block-3' ),
	)
);

// Settings a theme or a widget may keep that are not for showing (made-up values): the export must not
// carry them (the review of 2026-12-11).
set_theme_mod( 'wge_test_maps_api_key', 'WGE-TEST-THEME-MOD-SECRET' );
$wge_text                 = get_option( 'widget_text' );
$wge_text[2]['api_token'] = 'WGE-TEST-WIDGET-SECRET';
update_option( 'widget_text', $wge_text );

// The plugins' data, when they are active.
if ( class_exists( 'WPCF7_ContactForm' ) ) {
	$wge_form = WPCF7_ContactForm::get_template( array( 'title' => 'お問い合わせ' ) );
	$wge_form->save();
	$wge_out['form'] = $wge_form->id();
	// Read again: the hash save() makes is in the form's meta, not in the object it saved from.
	$wge_form = wpcf7_contact_form( $wge_out['form'] );
	// Its shortcode, as Contact Form 7 writes it, in the page 連絡先 (a shortcode block).
	wp_update_post(
		array(
			'ID'           => $wge_out['contact'],
			'post_content' => $wge_block( 'お問い合わせはこちらから。' ) . "\n\n<!-- wp:shortcode -->\n" . $wge_form->shortcode() . "\n<!-- /wp:shortcode -->",
		)
	);
	// A form of every core tag (pipes too), its second mail on, shown to signed-in people only. e2e.py
	// --phase wge puts it in the page お問い合わせフォーム with the block editor (its block as the editor
	// saves it).
	$wge_all = WPCF7_ContactForm::get_template( array( 'title' => '全部の欄のフォーム' ) );
	$wge_all->set_properties(
		array(
			'form'                => implode(
				"\n",
				array(
					'<label> お名前（必須）[text* your-name placeholder "山田 太郎"] </label>',
					'<label> メールアドレス（必須）[email* your-email] </label>',
					'<label> 電話番号 [tel your-tel] </label>',
					'<label> ホームページ [url your-url] </label>',
					'<label> 人数 [number your-count min:1 max:10] </label>',
					'<label> 希望日 [date your-date] </label>',
					'<label> ご用件 [select your-subject "見積もり|sales@example.com" "その他|info@example.com"] </label>',
					'興味のある品 [checkbox your-items use_label_element "飲み物" "お菓子"]',
					'連絡方法 [radio your-reply default:1 "メール" "電話"]',
					'<label> 本文 [textarea* your-message] </label>',
					'[acceptance your-consent] 個人情報の取り扱いに同意します [/acceptance]',
					'[quiz your-quiz "1 + 1 は？|2"]',
					'<label> 添付 [file your-file limit:1mb filetypes:pdf] </label>',
					'[submit "送信"]',
				)
			),
			'mail'                => array(
				'active'             => true,
				'subject'            => '[_site_title] お問い合わせ: [your-subject]',
				'sender'             => '[_site_title] <wordpress@example.com>',
				'recipient'          => '[your-subject], team@example.com',
				'body'               => "[your-name] さんから\n[your-message]",
				'additional_headers' => 'Reply-To: [your-email]',
				'attachments'        => '[your-file]',
				'use_html'           => false,
				'exclude_blank'      => false,
			),
			'mail_2'              => array(
				'active'             => true,
				'subject'            => '[_site_title] お問い合わせを受け付けました',
				'sender'             => '[_site_title] <wordpress@example.com>',
				'recipient'          => '[your-email]',
				'body'               => "[your-name] 様\nお問い合わせありがとうございます。",
				'additional_headers' => '',
				'attachments'        => '',
				'use_html'           => false,
				'exclude_blank'      => false,
			),
			'additional_settings' => 'subscribers_only: true',
		)
	);
	$wge_all->save();
	$wge_out['formAll']     = $wge_all->id();
	$wge_all                = wpcf7_contact_form( $wge_out['formAll'] );
	$wge_out['formAllHash'] = method_exists( $wge_all, 'hash' ) ? $wge_all->hash() : '';
	$wge_out['inquiry']     = $wge_page( 'お問い合わせフォーム', 'inquiry', $wge_block( 'ご用件をお書きください。' ) );
}
if ( defined( 'WPSEO_VERSION' ) ) {
	update_post_meta( $wge_ids[0], '_yoast_wpseo_title', '%%title%% %%sep%% お知らせ' );
	update_post_meta( $wge_ids[0], '_yoast_wpseo_metadesc', '%%title%% のお知らせです。' );
}
if ( function_exists( 'acf_import_field_group' ) ) {
	acf_import_field_group(
		array(
			'key'      => 'group_wgetest00001',
			'title'    => '商品の情報',
			'fields'   => array(
				array( 'key' => 'field_wgetest00001', 'label' => '価格', 'name' => 'price', 'type' => 'number' ),
				array(
					'key'        => 'field_wgetest00002',
					'label'      => '仕様',
					'name'       => 'specs',
					'type'       => 'group',
					'sub_fields' => array(
						array( 'key' => 'field_wgetest00003', 'label' => '大きさ', 'name' => 'size', 'type' => 'text' ),
					),
				),
			),
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'post' ) ) ),
		)
	);
	update_post_meta( $wge_ids[0], 'price', '500' );
	update_post_meta( $wge_ids[0], '_price', 'field_wgetest00001' );
	$wge_out['acf'] = true;
}
// ACF's own post type and taxonomy (ACF 6.1 and later), a group of the free version's kinds on it, and two
// items with values through update_field() (e2e.py --phase wge saves the first again through its edit
// screen, so that its values are as the screen writes them).
if ( function_exists( 'acf_import_post_type' ) && function_exists( 'acf_import_taxonomy' ) && function_exists( 'update_field' ) ) {
	acf_import_post_type(
		array(
			'key'              => 'post_type_wgetest001',
			'title'            => '商品',
			'post_type'        => 'product',
			'labels'           => array( 'name' => '商品', 'singular_name' => '商品' ),
			'public'           => true,
			'has_archive'      => true,
			'has_archive_slug' => 'products',
			'taxonomies'       => array( 'product_cat' ),
			'supports'         => array( 'title', 'editor', 'thumbnail', 'custom-fields' ),
			'active'           => true,
		)
	);
	acf_import_taxonomy(
		array(
			'key'          => 'taxonomy_wgetest001',
			'title'        => '商品の分類',
			'taxonomy'     => 'product_cat',
			'object_type'  => array( 'product' ),
			'labels'       => array( 'name' => '商品の分類', 'singular_name' => '商品の分類' ),
			'hierarchical' => true,
			'active'       => true,
		)
	);
	// ACF registers them on init, after this: the same here, to put the items and the terms in.
	register_post_type( 'product', array( 'public' => true, 'has_archive' => 'products', 'supports' => array( 'title', 'editor', 'thumbnail', 'custom-fields' ) ) );
	register_taxonomy( 'product_cat', 'product', array( 'hierarchical' => true, 'public' => true ) );
	$wge_cat = wp_insert_term( '飲み物', 'product_cat', array( 'slug' => 'drinks' ) );
	$wge_cat = is_wp_error( $wge_cat ) ? 0 : (int) $wge_cat['term_id'];
	$wge_f   = static function ( $n, $label, $type, $more = array() ) {
		return array_merge( array( 'key' => 'field_wgeprod' . $n, 'label' => $label, 'name' => $type . '_v', 'type' => $type ), $more );
	};
	acf_import_field_group(
		array(
			'key'      => 'group_wgetest00002',
			'title'    => '商品の詳細',
			'fields'   => array(
				$wge_f( '01', 'キャッチコピー', 'text' ),
				$wge_f( '02', '説明', 'textarea' ),
				$wge_f( '03', '価格', 'number', array( 'step' => '' ) ),
				$wge_f( '04', 'おすすめ度', 'range', array( 'min' => 0, 'max' => 100 ) ),
				$wge_f( '05', '問い合わせ先', 'email' ),
				$wge_f( '06', '紹介ページ', 'url' ),
				$wge_f( '07', '合言葉', 'password' ),
				$wge_f( '08', '大きさ', 'select', array( 'choices' => array( 's' => '小', 'm' => '中', 'l' => '大' ) ) ),
				$wge_f( '09', '色', 'checkbox', array( 'choices' => array( 'red' => '赤', 'green' => '緑' ) ) ),
				$wge_f( '10', '温度', 'radio', array( 'choices' => array( 'hot' => '温かい', 'cold' => '冷たい' ) ) ),
				$wge_f( '11', '容量', 'button_group', array( 'choices' => array( '250' => '250ml', '500' => '500ml' ) ) ),
				$wge_f( '12', '在庫あり', 'true_false' ),
				$wge_f( '13', '発売日', 'date_picker', array( 'return_format' => 'Y年n月j日' ) ),
				$wge_f( '14', '入荷日時', 'date_time_picker' ),
				$wge_f( '15', '開店時刻', 'time_picker' ),
				$wge_f( '16', 'テーマの色', 'color_picker' ),
				$wge_f( '17', 'リンク', 'link' ),
				$wge_f( '18', '本文', 'wysiwyg' ),
				$wge_f( '19', '関連の記事', 'post_object', array( 'post_type' => array( 'post' ) ) ),
				$wge_f( '20', '一覧へのリンク', 'page_link', array( 'post_type' => array( 'product' ), 'allow_archives' => 1 ) ),
				$wge_f( '21', '分類', 'taxonomy', array( 'taxonomy' => 'product_cat', 'field_type' => 'select' ) ),
				$wge_f( '22', '写真', 'image' ),
				$wge_f(
					'23',
					'産地',
					'group',
					array( 'sub_fields' => array( array( 'key' => 'field_wgeprod24', 'label' => '国', 'name' => 'country', 'type' => 'text' ) ) )
				),
			),
			'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => 'product' ) ) ),
		)
	);
	$wge_out['products'] = array();
	foreach ( array( array( 'ホットココア', 'cocoa', 'hot', true ), array( '麦茶', 'barley-tea', 'cold', false ) ) as $wge_p ) {
		$wge_pid = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => $wge_p[0], 'post_name' => $wge_p[1], 'post_content' => $wge_block( $wge_p[0] . 'の紹介です。' ) ) );
		wp_set_object_terms( $wge_pid, $wge_cat, 'product_cat' );
		$wge_values = array(
			'01' => $wge_p[0] . 'はいかが',
			'02' => "一行目\n二行目",
			'03' => '480',
			'04' => 80,
			'05' => 'shop@example.com',
			'06' => 'https://www.example.com/' . $wge_p[1] . '/',
			'07' => 'secret-pass',
			'08' => 'm',
			'09' => array( 'red', 'green' ),
			'10' => $wge_p[2],
			'11' => '500',
			'12' => $wge_p[3],
			'13' => '20261212',
			'14' => '2026-12-12 09:30:00',
			'15' => '10:00:00',
			'16' => '#c0392b',
			'17' => array( 'title' => '詳しく', 'url' => 'https://www.example.com/more/', 'target' => '_blank' ),
			'18' => '<p><strong>' . $wge_p[0] . '</strong>の説明です。</p>',
			'19' => $wge_ids[0],
			'20' => get_post_type_archive_link( 'product' ),
			'21' => array( $wge_cat ),
			'22' => $wge_out['thumbnail'],
			'23' => array( 'field_wgeprod24' => '日本' ),
		);
		foreach ( $wge_values as $wge_n => $wge_v ) {
			update_field( 'field_wgeprod' . $wge_n, $wge_v, $wge_pid );
		}
		$wge_out['products'][] = $wge_pid;
	}
	// The values as stored (the postmeta's own strings, as the WXR file carries them).
	$wge_out['productMeta'] = array();
	foreach ( get_post_meta( $wge_out['products'][0] ) as $wge_k => $wge_v ) {
		if ( '_' !== $wge_k[0] ) {
			$wge_out['productMeta'][ $wge_k ] = $wge_v[0];
		}
	}
}

flush_rewrite_rules( false );
echo wp_json_encode( $wge_out ) . "\n";
