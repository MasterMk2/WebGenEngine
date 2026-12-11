<?php
/**
 * Synthetic content of the WordPress the migration plugin is tested in (run-wp.sh), made up by hand: a
 * shop's pages and posts, a category and a tag, a comment (from example.com, from a documentation IP),
 * a logo and a featured image, two menus, widgets of three kinds, a reusable block, two more users
 * (an editor, and a role that may export but not manage options), and, when their plugins are active,
 * a Contact Form 7 form, Yoast's title and description of a post and an ACF field group.
 *
 * Run with WP-CLI: wp eval-file seed.php <editor's password> <exporter's password> [more posts]
 * Prints the ids made, as JSON.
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
for ( $wge_i = 0; $wge_i < $wge_more; $wge_i++ ) {
	wp_insert_post(
		array(
			'post_type'     => 'post',
			'post_status'   => 'publish',
			'post_title'    => '合成の記事 ' . ( $wge_i + 1 ),
			'post_content'  => $wge_block( str_repeat( '合成の本文です。', 20 ) ),
			'post_date'     => gmdate( 'Y-m-d H:i:s', strtotime( '2020-01-01' ) + $wge_i * 3600 ),
			'post_category' => array( $wge_news ),
		)
	);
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

flush_rewrite_rules( false );
echo wp_json_encode( $wge_out ) . "\n";
