<?php
/**
 * Tests of what the plugin reads from WordPress for WGE beyond the WXR files, without WordPress: the few
 * WordPress functions called are stood in for below (docs/design/wp-plugin-data.md §10).
 *   - the post types registered (site.json postTypes): the public ones not WordPress's own, their labels,
 *     whether they have a list and the list's path from the home address (a site in a subfolder, plain
 *     permalinks, a Japanese slug, another host), POST_TYPES at most.
 *   - All in One SEO's values (plugins/aioseo.json): read through the fields it adds to the REST API, as
 *     its documents name them (aioseo_head_json, aioseo_meta_data); its title only when the post has one
 *     of its own; noindex from its robots; a canonical address only when http(s); those not read
 *     counted; written in batches. The REST API's answers are made up here: no plugin's files, and not
 *     checked against All in One SEO itself.
 *   - Both SEO plugins' data written in batches read by id (after the last one written): a post
 *     restored or deleted between two requests neither repeats nor leaves one out (the review of #207).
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

// For All in One SEO's: the REST API as WordPress answers within a request, its answers made up.
class WP_Error {
	public $code;
	public function __construct( $code = '', $message = '' ) {
		$this->code = $code;
	}
}
function is_wp_error( $v ) {
	return $v instanceof WP_Error;
}
class WP_REST_Request {
	public $method;
	public $route;
	public $params = array();
	public function __construct( $method, $route ) {
		$this->method = $method;
		$this->route  = $route;
	}
	public function set_param( $key, $value ) {
		$this->params[ $key ] = $value;
	}
}
class WGE_Test_Response {
	public $data;
	public $error;
	public function __construct( $data, $error = false ) {
		$this->data  = $data;
		$this->error = $error;
	}
	public function is_error() {
		return $this->error;
	}
}
class WGE_Test_Server {
	public function response_to_data( $response, $embed ) {
		return $response->data;
	}
}
function rest_get_route_for_post( $id ) {
	return isset( $GLOBALS['wge_test']['rest'][ $id ] ) || 999 === $id ? '/wp/v2/posts/' . $id : '';
}
function rest_do_request( $request ) {
	$GLOBALS['wge_test']['requests'][] = $request;
	$id   = (int) substr( $request->route, strlen( '/wp/v2/posts/' ) );
	$data = $GLOBALS['wge_test']['rest'][ $id ] ?? null;
	if ( 'throw' === $data ) {
		throw new RuntimeException( 'made up' );
	}
	return null === $data ? new WGE_Test_Response( array( 'code' => 'rest_post_invalid_id' ), true ) : new WGE_Test_Response( $data );
}
function rest_get_server() {
	return new WGE_Test_Server();
}
function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}
function wp_check_invalid_utf8( $s, $strip = false ) {
	return 1 === preg_match( '//u', $s ) ? $s : ( $strip ? (string) iconv( 'UTF-8', 'UTF-8//IGNORE', $s ) : '' );
}
function wp_reset_postdata() {
	++$GLOBALS['wge_test']['reset'];
}
function get_post_type( $id ) {
	return 2 === $id ? 'page' : 'post';
}
function get_posts( $args ) {
	return array_slice( $GLOBALS['wge_test']['ids'], $args['offset'], $args['posts_per_page'] );
}
// The posts' ids as the database gives them (SELECT ID … WHERE ID > %d ORDER BY ID LIMIT %d).
class WGE_Test_Db {
	public $posts = 'wp_posts';
	public $asked = array();
	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( '%d', '%d', $query ), array_map( 'intval', $args ) );
	}
	public function get_col( $query ) {
		$this->asked[] = $query;
		if ( ! preg_match( '/ AND ID > (\d+) ORDER BY ID ASC LIMIT (\d+)$/', $query, $m ) ) {
			return array();
		}
		$ids = array_values( array_filter( $GLOBALS['wge_test']['ids'], static fn ( $id ) => $id > (int) $m[1] ) );
		sort( $ids );
		return array_map( 'strval', array_slice( $ids, 0, (int) $m[2] ) );
	}
}
$GLOBALS['wpdb'] = new WGE_Test_Db();
// For Yoast SEO's (its data read without Yoast here: every value empty).
define( 'WPSEO_VERSION', '26.0' );
function get_option( $name, $default = false ) {
	// WordPress's "discourage search engines" (Settings > Reading), as a test sets it.
	if ( 'blog_public' === $name ) {
		return array_key_exists( 'blog_public', $GLOBALS['wge_test'] ) ? $GLOBALS['wge_test']['blog_public'] : $default;
	}
	return array();
}
// The job and WGE_Exporter::json and ::map, as the plugin uses them here.
class WGE_Exporter {
	public static function json( $value, $flags = 0 ) {
		return json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | $flags ) . "\n";
	}
	public static function map( $value ) {
		return (object) $value;
	}
}
class WGE_Test_File {
	public $name;
	public function __construct( $name ) {
		$this->name = $name;
	}
	public function write( $text ) {
		$GLOBALS['wge_test']['files'][ $this->name ] = ( $GLOBALS['wge_test']['files'][ $this->name ] ?? '' ) . $text;
	}
	public function close() {
		return true;
	}
}
class WGE_Test_Reader {
	public $lines;
	public function __construct( $text ) {
		$this->lines = preg_split( '/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY );
	}
	public function line() {
		return array() === $this->lines ? false : array_shift( $this->lines );
	}
	public function failed() {
		return false;
	}
	public function close() {
	}
}
class WGE_Exporter_Job {
	public function delete( $name ) {
		unset( $GLOBALS['wge_test']['files'][ $name ] );
	}
	public function open( $name, $mode ) {
		return new WGE_Test_File( $name );
	}
	public function reader( $name ) {
		return isset( $GLOBALS['wge_test']['files'][ $name ] ) ? new WGE_Test_Reader( $GLOBALS['wge_test']['files'][ $name ] ) : false;
	}
	public function write( $name, $text ) {
		$GLOBALS['wge_test']['files'][ $name ] = $text;
		return true;
	}
}

require __DIR__ . '/../includes/class-wge-exporter-site.php';
require __DIR__ . '/../includes/class-wge-exporter-plugins.php';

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
foreach ( array( 'https://example.com/shop/a/../b/', 'https://example.com/shop/./a/', 'https://example.com/shop/a/%2E%2E/' ) as $link ) {
	check( null === WGE_Exporter_Site::archive_path( $link, $home ), 'a segment "." or ".." (as WGE refuses it): ' . $link );
}
// What WGE's check of site.json refuses decoded (the review of #207) is not written: an encoded "/", "\",
// "%", "?", "#", a space or a control character, a name starting with ".", bytes that are not UTF-8.
foreach ( array( 'a%2Fb', 'a%5Cb', 'a%2525', 'a%3Fb', 'a%23b', 'a%20b', 'x%00', 'x%7F', '.htaccess', '%2Ehtaccess', '%FF' ) as $segment ) {
	check( null === WGE_Exporter_Site::archive_path( 'https://example.com/shop/' . $segment . '/', $home ), 'a segment WGE refuses: ' . $segment );
}
check( '/%E3%83%8B%E3%83%A5%E3%83%BC%E3%82%B9%E3%83%BB%E5%91%8A%E7%9F%A5/v1.2/' === WGE_Exporter_Site::archive_path( 'https://example.com/shop/ニュース・告知/v1.2/', $home ), 'a Japanese name (with "・") and a dot inside are written' );
// A label not in UTF-8 is written without what is not (site.json stays JSON WGE reads).
$GLOBALS['wge_test']['types'] = array( 'product' => type( "商品\xff\xfe", false ) );
$bad = WGE_Exporter_Site::post_types();
check( in_array( $bad[0]['label'], array( '商品', '' ), true ) && false !== json_encode( $bad ), 'a label not in UTF-8: what is not dropped (or none, as iconv gives it): ' . bin2hex( $bad[0]['label'] ) );

// POST_TYPES at most.
$GLOBALS['wge_test']['types'] = array();
for ( $i = 0; $i < WGE_Exporter_Site::POST_TYPES + 5; $i++ ) {
	$GLOBALS['wge_test']['types'][ 't' . $i ] = type( 'T' . $i, false );
}
check( WGE_Exporter_Site::POST_TYPES === count( WGE_Exporter_Site::post_types() ), 'POST_TYPES at most' );

// ------------------------------------------------------------ All in One SEO's values

$head = static function ( $title, $description, $robots = 'max-image-preview:large', $canonical = 'https://shop.example.com/hello/' ) {
	return array(
		'title'         => $title,
		'description'   => $description,
		'canonical_url' => $canonical,
		'robots'        => $robots,
	);
};
$GLOBALS['wge_test']['reset'] = 0;
$GLOBALS['wge_test']['rest']  = array(
	// A title of its own; the description its template's.
	1  => array(
		'id'               => 1,
		'aioseo_head_json' => $head( '春のセール | 合成の商店', '春のセールのご案内。' ),
		'aioseo_meta_data' => array(
			'title'       => '#post_title #separator_sa #site_title',
			'description' => '',
		),
	),
	// No title of its own: its title is the template's, not written; noindex.
	2  => array(
		'id'               => 2,
		'aioseo_head_json' => $head( '会社概要 | 合成の商店', '会社の概要。', 'noindex, nofollow' ),
		'aioseo_meta_data' => array( 'title' => '' ),
	),
	// A canonical address that is not http(s), robots naming "noindex" only inside a word.
	3  => array(
		'id'               => 3,
		'aioseo_head_json' => $head( 'x', 'y', 'max-snippet:-1, noindexx', 'javascript:alert(1)' ),
		'aioseo_meta_data' => array( 'title' => 'x' ),
	),
	// A version without the fields (before they were in the free version): not read.
	4  => array( 'id' => 4 ),
	// An error of the REST API, a throw.
	5  => 'throw',
	// Long words, cut at 10,000 bytes on a character's edge; a canonical address with a space or too long.
	7  => array(
		'id'               => 7,
		'aioseo_head_json' => $head( str_repeat( 'あ', 4000 ), str_repeat( 'い', 4000 ), '', 'https://shop.example.com/a b' ),
		'aioseo_meta_data' => array( 'title' => 'own' ),
	),
	8  => array(
		'id'               => 8,
		'aioseo_head_json' => $head( '', '', '', 'https://shop.example.com/' . str_repeat( 'a', 2048 ) ),
	),
);
$one = WGE_Exporter_Plugins::aioseo_post( 1 );
check(
	array(
		'id'          => 1,
		'type'        => 'post',
		'title'       => '春のセール | 合成の商店',
		'description' => '春のセールのご案内。',
		'noindex'     => false,
		'canonical'   => 'https://shop.example.com/hello/',
	) === $one,
	'a post with a title of its own: its values as written out: ' . json_encode( $one, JSON_UNESCAPED_UNICODE )
);
$request = end( $GLOBALS['wge_test']['requests'] );
check( 'GET' === $request->method && '/wp/v2/posts/1' === $request->route && array( '_fields' => 'id,aioseo_head_json,aioseo_meta_data' ) === $request->params, 'asked through the REST API within the request, its fields only (no content rendered)' );
$two = WGE_Exporter_Plugins::aioseo_post( 2 );
check( '' === $two['title'] && '会社の概要。' === $two['description'] && true === $two['noindex'] && 'page' === $two['type'], 'no title of its own: none written; noindex read from its robots: ' . json_encode( $two, JSON_UNESCAPED_UNICODE ) );
$three = WGE_Exporter_Plugins::aioseo_post( 3 );
check( '' === $three['canonical'] && false === $three['noindex'], 'a canonical address that is not http(s) is left out; "noindex" only as a word' );
foreach ( array( 4, 5, 6, 999 ) as $id ) {
	check( array( 'id' => $id, 'unread' => true ) === WGE_Exporter_Plugins::aioseo_post( $id ), "not read: post {$id} (no fields, a throw, no route, an error)" );
}
check( 6 <= $GLOBALS['wge_test']['reset'], 'the post data reset after each' );
$seven = WGE_Exporter_Plugins::aioseo_post( 7 );
check( 9999 === strlen( $seven['title'] ) && 1 === preg_match( '//u', $seven['title'] ) && 9999 === strlen( $seven['description'] ) && '' === $seven['canonical'], 'cut at 10,000 bytes on a character\'s edge (UTF-8 kept); a canonical address with a space left out' );
check( '' === WGE_Exporter_Plugins::aioseo_post( 8 )['canonical'] && '' === WGE_Exporter_Plugins::aioseo_post( 8 )['title'], 'a canonical address over 2,048 bytes left out; no title of its own' );

// Written in batches of AIOSEO_BATCH: the posts read, and how many were not.
$GLOBALS['wge_test']['files'] = array();
$GLOBALS['wge_test']['ids']   = array_merge( range( 1, 8 ), range( 100, 100 + WGE_Exporter_Plugins::AIOSEO_BATCH ) );
foreach ( range( 100, 100 + WGE_Exporter_Plugins::AIOSEO_BATCH ) as $id ) {
	$GLOBALS['wge_test']['rest'][ $id ] = array(
		'id'               => $id,
		'aioseo_head_json' => $head( 't', 'd' . $id ),
	);
}
$job    = new WGE_Exporter_Job();
$offset = 0;
$rounds = 0;
do {
	$offset = WGE_Exporter_Plugins::write_aioseo( $job, $offset );
	++$rounds;
} while ( null !== $offset && $rounds < 10 );
$written = json_decode( $GLOBALS['wge_test']['files']['plugins/aioseo.json'] ?? 'null', true );
check( 2 === $rounds && ! isset( $GLOBALS['wge_test']['files']['plugins/aioseo.part'] ), 'two batches, the part removed: ' . $rounds );
check( is_array( $written ) && 1 === $written['version'] && '' === $written['plugin'] && 3 === $written['unread'] && 5 + WGE_Exporter_Plugins::AIOSEO_BATCH + 1 === count( $written['posts'] ), 'aioseo.json: the posts read, and how many not (4, 5 and 6): ' . json_encode( array( $written['unread'] ?? null, count( $written['posts'] ?? array() ) ) ) );
check( is_array( $written ) && array( 1, 2, 3, 7, 8, 100 ) === array_slice( array_column( $written['posts'], 'id' ), 0, 6 ) && ! array_key_exists( 'unread', $written['posts'][0] ), 'in the order of their ids, without the mark of those not read' );

// A post restored from the trash (a lower id) or deleted between two requests (the review of #207):
// read by id after the last one written, no post is written twice, and none there from the start is
// left out. Yoast SEO's the same.
$batches = static function ( $write, $between ) {
	$GLOBALS['wge_test']['files'] = array();
	$job    = new WGE_Exporter_Job();
	$cursor = 0;
	$rounds = 0;
	do {
		$cursor = $write( $job, $cursor );
		if ( 0 === $rounds ) {
			$between();
		}
		++$rounds;
	} while ( null !== $cursor && ! is_wp_error( $cursor ) && $rounds < 10 );
	return $rounds;
};
$GLOBALS['wge_test']['ids'] = array_merge( range( 1, 8 ), range( 100, 100 + WGE_Exporter_Plugins::AIOSEO_BATCH ) );
$rounds                     = $batches(
	array( 'WGE_Exporter_Plugins', 'write_aioseo' ),
	static function () {
		$GLOBALS['wge_test']['ids'] = array_merge( array( 1, 2, 4, 5, 6, 7, 8, 9, 10 ), range( 100, 100 + WGE_Exporter_Plugins::AIOSEO_BATCH ) );
	}
);
$written = json_decode( $GLOBALS['wge_test']['files']['plugins/aioseo.json'] ?? 'null', true );
$ids     = is_array( $written ) ? array_column( $written['posts'], 'id' ) : array();
check( 2 === $rounds && count( $ids ) === count( array_unique( $ids ) ) && 56 === count( $ids ) && 3 === $written['unread'] && in_array( 142, $ids, true ), 'All in One SEO\'s: a post restored or deleted between two requests: none twice, none left out: ' . json_encode( array( $rounds, count( $ids ), array_diff_assoc( $ids, array_unique( $ids ) ) ) ) );
check( 1 === preg_match( '/ AND ID > 141 ORDER BY ID ASC LIMIT 50$/', (string) end( $GLOBALS['wpdb']->asked ) ), 'the second batch asks for the ids after the last one written: ' . end( $GLOBALS['wpdb']->asked ) );
$GLOBALS['wge_test']['ids'] = array_merge( range( 2, 200, 2 ), range( 300, 350 ) );
$rounds                     = $batches(
	array( 'WGE_Exporter_Plugins', 'write_yoast' ),
	static function () {
		$GLOBALS['wge_test']['ids'] = array_merge( array( 3 ), range( 2, 200, 2 ), range( 300, 350 ) );
	}
);
$written = json_decode( $GLOBALS['wge_test']['files']['plugins/yoast.json'] ?? 'null', true );
$ids     = is_array( $written ) ? array_column( $written['posts'], 'id' ) : array();
check( 2 === $rounds && count( $ids ) === count( array_unique( $ids ) ) && 151 === count( $ids ) && ! isset( $GLOBALS['wge_test']['files']['plugins/yoast.part'] ), 'Yoast SEO\'s: the same: ' . json_encode( array( $rounds, count( $ids ), array_diff_assoc( $ids, array_unique( $ids ) ) ) ) );

// ------------------------------------------------------------ the site's search engine visibility

// site.json's blogPublic (wp-plugin-data.md §10.1, the review of #253 I1): 0 when Settings > Reading
// discourages search engines ("0"; a privacy plugin's "-1" or "-2" too), else 1; an option not there is 1.
$visibility = array();
foreach ( array( '0' => 0, '1' => 1, '-1' => 0, '-2' => 0, 'none' => 1 ) as $stored => $want ) {
	if ( 'none' === $stored ) {
		unset( $GLOBALS['wge_test']['blog_public'] );
	} else {
		$GLOBALS['wge_test']['blog_public'] = (string) $stored;
	}
	$visibility[ $stored ] = WGE_Exporter_Site::blog_public();
	check( $want === $visibility[ $stored ], "blogPublic of {$stored}: {$want}" );
}
unset( $GLOBALS['wge_test']['blog_public'] );

// ------------------------------------------------------------ the end

echo 'php ' . PHP_VERSION . ' (the plugin\'s data): ' . $passed . ' passed, ' . count( $failures ) . " failed\n";
foreach ( $failures as $f ) {
	echo "FAIL {$f}\n";
}
exit( array() === $failures ? 0 : 1 );
