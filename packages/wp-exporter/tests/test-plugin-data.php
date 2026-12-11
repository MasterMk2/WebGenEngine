<?php
/**
 * Tests of what the plugin reads from WordPress for WGE beyond the WXR files, without WordPress: the few
 * WordPress functions called are stood in for below (docs/design/wp-plugin-data.md §10).
 *   - the post types registered (site.json postTypes): the public ones not WordPress's own, their labels,
 *     whether they have a list and the list's path from the home address (a site in a subfolder, plain
 *     permalinks, a Japanese slug, another host), POST_TYPES at most.
 *
 * Run with PHP 7.4 and 8.3: php test-plugin-data.php. Not run by run-wp.sh.
 *
 * @package WGE_Exporter
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['wge_test'] = array(
	'home'  => 'https://shop.example.com/',
	'types' => array(),
	'links' => array(),
	'asked' => null,
);

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function home_url( $path = '' ) {
	return rtrim( $GLOBALS['wge_test']['home'], '/' ) . '/' . ltrim( $path, '/' );
}
function untrailingslashit( $s ) {
	return rtrim( $s, '/\\' );
}
function trailingslashit( $s ) {
	return untrailingslashit( $s ) . '/';
}
function get_post_types( $args = array(), $output = 'names' ) {
	$GLOBALS['wge_test']['asked'] = array( $args, $output );
	return $GLOBALS['wge_test']['types'];
}
function get_post_type_archive_link( $name ) {
	return $GLOBALS['wge_test']['links'][ $name ] ?? false;
}

require __DIR__ . '/../includes/class-wge-exporter-site.php';

$failures = array();
$passed   = 0;
function check( $ok, $what ) {
	global $failures, $passed;
	if ( $ok ) {
		++$passed;
	} else {
		$failures[] = $what;
	}
}
function type( $label, $archive, $name = null ) {
	$t              = new stdClass();
	$t->label       = $label;
	$t->labels      = (object) array( 'name' => null === $name ? $label : $name );
	$t->has_archive = $archive;
	return $t;
}

// ------------------------------------------------------------ the post types registered

$GLOBALS['wge_test']['types'] = array(
	'product'  => type( '商品', true ),
	'event'    => type( 'Events', 'events', 'イベント &amp; 講座' ),
	'staff'    => type( 'スタッフ', false ),
	'news'     => type( 'お知らせ', true ),
	'Bad Name' => type( 'x', true ),
	'odd'      => 'not an object',
	'long'     => type( str_repeat( 'あ', 400 ), false ),
);
$GLOBALS['wge_test']['links'] = array(
	'product' => 'https://shop.example.com/product/',
	'event'   => 'https://shop.example.com/events/',
	'news'    => 'https://shop.example.com/%E3%81%8A%E7%9F%A5%E3%82%89%E3%81%9B/',
);
$types = WGE_Exporter_Site::post_types();
check( array( array( 'public' => true, '_builtin' => false ), 'objects' ) === $GLOBALS['wge_test']['asked'], 'the public post types, not WordPress\'s own, as objects' );
check( array( 'product', 'event', 'staff', 'news', 'long' ) === array_column( $types, 'name' ), 'a name WordPress would not register, and a type that is not an object, are left out: ' . json_encode( array_column( $types, 'name' ) ) );
check( array( 'name' => 'product', 'label' => '商品', 'hasArchive' => true, 'archive' => '/product/' ) === $types[0], 'a list at the root: ' . json_encode( $types[0], JSON_UNESCAPED_UNICODE ) );
check( 'イベント & 講座' === $types[1]['label'] && '/events/' === $types[1]['archive'], 'the plural name, its references read; has_archive as a slug: ' . json_encode( $types[1], JSON_UNESCAPED_UNICODE ) );
check( false === $types[2]['hasArchive'] && null === $types[2]['archive'], 'no list: no path' );
check( '/%E3%81%8A%E7%9F%A5%E3%82%89%E3%81%9B/' === $types[3]['archive'], 'a Japanese slug, percent-encoded as it was: ' . $types[3]['archive'] );
check( '' === $types[4]['label'], 'a label over 1,000 bytes is left empty' );
$json = json_encode( $types );
check( false !== $json && false === strpos( $json, '"archive":"/<' ), 'the list is JSON' );

// A site in a subfolder: the path from the home address.
$GLOBALS['wge_test']['home']  = 'https://example.com/shop/';
$GLOBALS['wge_test']['types'] = array( 'product' => type( '商品', true ) );
$GLOBALS['wge_test']['links'] = array( 'product' => 'https://example.com/shop/product/' );
check( '/product/' === WGE_Exporter_Site::post_types()[0]['archive'], 'a site in a subfolder: the path from its home' );

// Plain permalinks (?post_type=), another host, outside the home's folder, the home itself: no path.
$home = '/shop/';
foreach (
	array(
		'https://example.com/shop/?post_type=product' => 'plain permalinks',
		'https://other.example.com/shop/product/'     => 'another host',
		'https://example.com/product/'                => 'outside the home\'s folder',
		'https://example.com/shop/'                   => 'the home itself',
		''                                            => 'none',
		'https://example.com/shop/' . str_repeat( 'a', 200 ) . '/' => 'longer than 200 characters',
	) as $link => $what
) {
	check( null === WGE_Exporter_Site::archive_path( $link, $home ), $what );
}
check( null === WGE_Exporter_Site::archive_path( false, $home ), 'false (no list)' );
check( '/a/b/' === WGE_Exporter_Site::archive_path( 'https://EXAMPLE.com/shop/a//b', $home ), 'the host in any case; empty segments left out; a trailing slash added' );
check( '/%3Cb%3E/%22q%22/%7E/' === WGE_Exporter_Site::archive_path( 'https://example.com/shop/<b>/"q"/~/', $home ), 'every other character percent-encoded (no markup, no quote)' );
$path = WGE_Exporter_Site::archive_path( 'https://example.com/shop/a%2Fb/', $home );
check( '/a%2Fb/' === $path, 'an encoded "/" stays one segment: ' . $path );

// POST_TYPES at most.
$GLOBALS['wge_test']['types'] = array();
for ( $i = 0; $i < WGE_Exporter_Site::POST_TYPES + 5; $i++ ) {
	$GLOBALS['wge_test']['types'][ 't' . $i ] = type( 'T' . $i, false );
}
check( WGE_Exporter_Site::POST_TYPES === count( WGE_Exporter_Site::post_types() ), 'POST_TYPES at most' );

// ------------------------------------------------------------ the end

echo 'php ' . PHP_VERSION . ' (the plugin\'s data): ' . $passed . ' passed, ' . count( $failures ) . " failed\n";
foreach ( $failures as $f ) {
	echo "FAIL {$f}\n";
}
exit( array() === $failures ? 0 : 1 );
